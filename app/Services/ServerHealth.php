<?php

namespace App\Services;

use App\Support\SchedulerHeartbeat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The "is this server healthy?" card on the dashboard.
 *
 * Every check here is something an operator would otherwise discover from a user complaint:
 * the database is unreachable, the scheduler cron was never installed, the queue is backing up,
 * mail is set to the `log` driver so password resets go nowhere, or the server has no RustDesk
 * public key so every client silently fails peer verification.
 *
 * Two rules shape the implementation. Nothing here may be slow — the card renders on every
 * dashboard load, so each check is a single cheap query at most, and a failing check is a
 * result, not an exception. And nothing here may leak a secret: mail credentials, the SMTP
 * password and the RustDesk private key are reported as "set" or "not set", never as a value.
 */
class ServerHealth
{
    /**
     * A scheduler stamp older than this is reported as stale. The tick is every minute; three
     * missed minutes is a stopped cron rather than one slow request.
     */
    private const SCHEDULER_STALE_MINUTES = 3;

    public function __construct(
        private readonly ServerKeyService $serverKeys,
        private readonly SchedulerHeartbeat $heartbeat,
    ) {}

    /**
     * One entry per card row: a status (`ok` / `warn` / `fail` / `unknown`), a short detail and
     * an optional next step. The view renders them without further logic.
     *
     * @return list<array{key: string, label: string, status: string, detail: string, hint: ?string}>
     */
    public function checks(): array
    {
        return [
            $this->database(),
            $this->scheduler(),
            $this->queue(),
            $this->mail(),
            $this->rustDeskConnection(),
        ];
    }

    /**
     * The worst status across all checks, so a single glance answers "is anything wrong?".
     */
    public function overallStatus(): string
    {
        $statuses = array_column($this->checks(), 'status');

        return match (true) {
            in_array('fail', $statuses, true) => 'fail',
            in_array('warn', $statuses, true) => 'warn',
            in_array('unknown', $statuses, true) => 'unknown',
            default => 'ok',
        };
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, hint: ?string}
     */
    private function database(): array
    {
        $start = microtime(true);

        try {
            $version = (string) DB::selectOne('select version() as v')?->v;
        } catch (Throwable $e) {
            // The exception message is a driver error, not a credential; it is the whole point
            // of the check, and the dashboard is admin-only.
            return $this->row('database', 'Database', 'fail', 'Unreachable: '.$e->getMessage(),
                'Check DB_HOST / DB_PORT / credentials and that the database container is running.');
        }

        $millis = (int) round((microtime(true) - $start) * 1000);

        return $this->row('database', 'Database', $millis > 500 ? 'warn' : 'ok',
            $version !== '' ? $version.' · '.$millis.' ms' : $millis.' ms',
            $millis > 500 ? 'Queries are slow; check database load and connection pooling.' : null);
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, hint: ?string}
     */
    private function scheduler(): array
    {
        $last = $this->heartbeat->lastRunAt();

        if ($last === null) {
            return $this->row('scheduler', 'Scheduler', 'warn', 'No run recorded',
                'Install the cron entry `* * * * * cd /path/to/app && php artisan schedule:run`. '
                .'Until then offline detection, webhook retries and audit pruning only run on request paths.');
        }

        $minutes = (int) $last->diffInMinutes(Carbon::now());

        return $this->row(
            'scheduler',
            'Scheduler',
            $minutes >= self::SCHEDULER_STALE_MINUTES ? 'warn' : 'ok',
            'Last run '.$last->diffForHumans().' ('.$last->toIso8601String().')',
            $minutes >= self::SCHEDULER_STALE_MINUTES ? 'The cron entry stopped firing; check it on the host.' : null,
        );
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, hint: ?string}
     */
    private function queue(): array
    {
        $connection = (string) config('queue.default');

        if ($connection === 'sync') {
            return $this->row('queue', 'Queue', 'ok', 'sync (jobs run inline)');
        }

        if ($connection !== 'database') {
            return $this->row('queue', 'Queue', 'ok', $connection);
        }

        try {
            $pending = Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0;
            $failed = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;
        } catch (Throwable $e) {
            return $this->row('queue', 'Queue', 'unknown', 'Could not read the queue tables',
                'Check the jobs / failed_jobs tables.');
        }

        if ($failed > 0) {
            return $this->row('queue', 'Queue', 'warn',
                $pending.' pending · '.$failed.' failed',
                'Review failed jobs (`php artisan queue:failed`) and make sure a worker is running.');
        }

        // A job waiting longer than the scheduler's retry cadence means nothing is draining it.
        return $this->row('queue', 'Queue', $pending > 100 ? 'warn' : 'ok',
            $pending.' pending · 0 failed',
            $pending > 100 ? 'A backlog this size usually means no queue worker is running.' : null);
    }

    /**
     * Whether mail can actually leave the server. Nothing is sent: a transport of `log` or
     * `array` is reported as such, because that is exactly the failure mode where an operator
     * wonders why password-reset links never arrive.
     *
     * @return array{key: string, label: string, status: string, detail: string, hint: ?string}
     */
    private function mail(): array
    {
        $transport = (string) config('mail.default');
        $from = (string) config('mail.from.address');

        if (in_array($transport, ['log', 'array'], true)) {
            return $this->row('mail', 'Mail', 'warn', $transport.' (nothing is delivered)',
                'Set MAIL_MAILER and the SMTP settings (Settings → SMTP / Email) so verification and reset mail is delivered.');
        }

        if ($from === '') {
            return $this->row('mail', 'Mail', 'warn', $transport.' · no from address',
                'Set MAIL_FROM_ADDRESS so receivers accept the message.');
        }

        $smtpHost = $transport === 'smtp' ? (string) config('mail.mailers.smtp.host') : '';
        if ($transport === 'smtp' && $smtpHost === '') {
            return $this->row('mail', 'Mail', 'warn', 'smtp · no host',
                'Set the SMTP host under Settings → SMTP / Email.');
        }

        return $this->row('mail', 'Mail', 'ok', $transport.($smtpHost !== '' ? ' · '.$smtpHost : '').' · '.$from);
    }

    /**
     * The RustDesk connection values a client receives from this server. The key is the one that
     * fails silently when wrong, so it gets an explicit verdict rather than "set".
     *
     * @return array{key: string, label: string, status: string, detail: string, hint: ?string}
     */
    private function rustDeskConnection(): array
    {
        $id = (string) config('rustdesk.id_server');
        $relay = (string) config('rustdesk.relay_server');
        $api = (string) config('rustdesk.api_server');
        $key = $this->serverKeys;

        $missing = [];
        foreach (['ID server' => $id, 'Relay server' => $relay, 'API server' => $api] as $label => $value) {
            if (trim($value) === '') {
                $missing[] = $label;
            }
        }

        if ($missing !== []) {
            return $this->row('rustdesk', 'RustDesk connection', 'warn', 'Missing: '.implode(', ', $missing),
                'Set RUSTDESK_ID_SERVER, RUSTDESK_RELAY_SERVER and RUSTDESK_API_SERVER in .env.');
        }

        $keyStatus = match (true) {
            ! $key->isConfigured() => ['fail', 'public key not set'],
            $key->isMalformed() => ['fail', 'public key malformed'],
            $key->isPrivate() => ['fail', 'private key configured — use the public half'],
            default => null,
        };

        if ($keyStatus !== null) {
            return $this->row('rustdesk', 'RustDesk connection', $keyStatus[0],
                $id.' · '.$keyStatus[1],
                'Set RUSTDESK_PUBLIC_KEY to the contents of id_ed25519.pub so clients can verify the server.');
        }

        return $this->row('rustdesk', 'RustDesk connection', 'ok', $id.' · relay '.$relay.' · key set');
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, hint: ?string}
     */
    private function row(string $key, string $label, string $status, string $detail, ?string $hint = null): array
    {
        return compact('key', 'label', 'status', 'detail', 'hint');
    }
}
