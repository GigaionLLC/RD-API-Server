<?php

namespace App\Console\Commands;

use App\Models\Alarm;
use App\Models\AuditConn;
use App\Models\AuditFile;
use App\Models\ConsoleAudit;
use App\Models\InstallShareEvent;
use App\Models\LoginLog;
use App\Models\MailLog;
use App\Models\SsoRoleSyncLog;
use App\Models\SwitchGrant;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * Delete audit history older than its retention window. Scheduled daily; also runnable on
 * demand:
 *   php artisan audit:prune --days=90
 *
 * Windows (0 = keep forever):
 *   - RUSTDESK_AUDIT_RETENTION_DAYS (default 180): connection / file / sign-in logs, alarms and
 *     the SSO role-sync log. `--days` overrides this window only.
 *   - RUSTDESK_CONSOLE_AUDIT_RETENTION_DAYS (default 365): admin console action audit.
 *   - RUSTDESK_MAIL_LOG_RETENTION_DAYS (default 90): outgoing mail log.
 *
 * A connection "new" row whose session has no matching "close" row is still open and is never
 * deleted, however old it is.
 */
class PruneAudit extends Command
{
    protected $signature = 'audit:prune {--days= : Override the audit retention window (days)}';

    protected $description = 'Delete audit logs, alarms, console audit and mail logs older than their retention windows';

    /** Rows deleted per statement, so a large first prune never holds a long table lock. */
    private const BATCH = 5000;

    public function handle(): int
    {
        $days = $this->option('days') !== null
            ? (int) $this->option('days')
            : (int) config('rustdesk.audit_retention_days', 180);

        $total = 0;

        if ($days > 0) {
            $cutoff = now()->subDays($days);
            $total += $this->pruneConnections($cutoff);
            // Role synchronization writes a row per effective change or diagnosable skip, at login
            // rate, so it grows with the same shape as the audit feeds and prunes on the same window.
            // Public install link events do too: one row per created, revoked and viewed link, and
            // so do switch grants: one row per grant the client asked us to verify.
            foreach ([AuditFile::class, LoginLog::class, Alarm::class, SsoRoleSyncLog::class, InstallShareEvent::class, SwitchGrant::class] as $model) {
                $total += $this->pruneOlderThan($model, $cutoff);
            }
        } else {
            $this->info('Audit retention is disabled (keep forever).');
        }

        $total += $this->pruneWindow(ConsoleAudit::class, (int) config('rustdesk.console_audit_retention_days', 365));
        $total += $this->pruneWindow(MailLog::class, (int) config('rustdesk.mail_log_retention_days', 90));

        $this->info("Pruned {$total} audit rows.");

        return self::SUCCESS;
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function pruneWindow(string $model, int $days): int
    {
        if ($days <= 0) {
            return 0;
        }

        return $this->pruneOlderThan($model, now()->subDays($days));
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function pruneOlderThan(string $model, Carbon $cutoff): int
    {
        return $this->deleteInBatches($model::query()->where('created_at', '<', $cutoff));
    }

    /**
     * Old connection rows, except a "new" row whose session never closed. MariaDB cannot delete
     * from a table it also reads in a subquery, so ids are selected first and deleted by key.
     */
    private function pruneConnections(Carbon $cutoff): int
    {
        $deleted = 0;
        $lastId = 0;

        do {
            $ids = AuditConn::query()
                ->where('id', '>', $lastId)
                ->where('created_at', '<', $cutoff)
                ->where(fn (Builder $q) => $q
                    ->where('action', '!=', AuditConn::ACTION_NEW)
                    ->orWhereExists(fn (QueryBuilder $close) => $close
                        ->selectRaw('1')
                        ->from('audit_conns as closing')
                        ->whereColumn('closing.peer_id', 'audit_conns.peer_id')
                        ->whereColumn('closing.session_id', 'audit_conns.session_id')
                        ->whereColumn('closing.conn_id', 'audit_conns.conn_id')
                        ->where('closing.action', AuditConn::ACTION_CLOSE)))
                ->orderBy('id')
                ->limit(self::BATCH)
                ->pluck('id');

            if ($ids->isNotEmpty()) {
                $deleted += AuditConn::query()->whereKey($ids->all())->delete();
                $lastId = (int) $ids->last();
            }
        } while ($ids->count() === self::BATCH);

        return $deleted;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    private function deleteInBatches(Builder $query): int
    {
        $deleted = 0;
        do {
            $count = (clone $query)->limit(self::BATCH)->delete();
            $deleted += $count;
        } while ($count === self::BATCH);

        return $deleted;
    }
}
