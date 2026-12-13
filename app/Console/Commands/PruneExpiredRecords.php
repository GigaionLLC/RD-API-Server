<?php

namespace App\Console\Commands;

use App\Models\AuthToken;
use App\Models\DeployToken;
use App\Models\OauthSession;
use App\Models\ShareRecord;
use App\Models\VerifyCode;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Delete credentials and one-time records that can no longer be used, once they have been dead
 * for RUSTDESK_EXPIRED_RECORD_GRACE_DAYS (default 7):
 *   - client bearer tokens that expired or were revoked;
 *   - email/TOTP login challenges (verify codes) that expired or were consumed/retired;
 *   - share links past their expiry;
 *   - deploy tokens that expired without ever being used (a used one stays until the audit
 *     window, RUSTDESK_AUDIT_RETENTION_DAYS, has also passed, so rollouts remain traceable);
 *   - OIDC sign-in states (`oauth_sessions`) past their expiry.
 * Scheduled daily; also runnable on demand: php artisan rd:prune-expired
 */
class PruneExpiredRecords extends Command
{
    protected $signature = 'rd:prune-expired {--grace= : Override the grace period after expiry (days)}';

    protected $description = 'Delete expired or revoked tokens, verification codes, share links, deploy tokens and OIDC states';

    private const BATCH = 5000;

    public function handle(): int
    {
        $grace = $this->option('grace') !== null
            ? max(0, (int) $this->option('grace'))
            : max(0, (int) config('rustdesk.expired_record_grace_days', 7));
        $deadBefore = now()->subDays($grace);

        $counts = [
            'auth tokens' => $this->deleteInBatches(AuthToken::query()->where(fn (Builder $q) => $q
                ->where('expires_at', '<', $deadBefore)
                ->orWhere(fn (Builder $revoked) => $revoked
                    ->where('status', AuthToken::STATUS_REVOKED)
                    ->where('updated_at', '<', $deadBefore)))),

            'verification codes' => $this->deleteInBatches(VerifyCode::query()->where(fn (Builder $q) => $q
                ->where('expires_at', '<', $deadBefore)
                ->orWhere(fn (Builder $retired) => $retired
                    ->where('status', VerifyCode::STATUS_INACTIVE)
                    ->where('updated_at', '<', $deadBefore)))),

            'share links' => $this->deleteInBatches(ShareRecord::query()
                ->whereNotNull('expires_at')
                ->where('expires_at', '<', $deadBefore)),

            'deploy tokens' => $this->deleteInBatches($this->deadDeployTokens($deadBefore)),

            'oidc states' => $this->deleteInBatches(OauthSession::query()->where('expires_at', '<', $deadBefore)),
        ];

        foreach ($counts as $label => $count) {
            $this->line("{$label}: {$count}");
        }
        $this->info('Pruned '.array_sum($counts).' expired records (grace '.$grace.' days).');

        return self::SUCCESS;
    }

    /**
     * @return Builder<DeployToken>
     */
    private function deadDeployTokens(\DateTimeInterface $deadBefore): Builder
    {
        $auditDays = (int) config('rustdesk.audit_retention_days', 180);

        return DeployToken::query()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', $deadBefore)
            ->where(function (Builder $q) use ($auditDays): void {
                $q->whereNull('last_used_at');
                if ($auditDays > 0) {
                    $q->orWhere('expires_at', '<', now()->subDays($auditDays));
                }
            });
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
