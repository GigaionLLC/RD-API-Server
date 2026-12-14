<?php

use App\Support\SchedulerHeartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Re-drive failed webhook deliveries (exponential backoff) and prune old history. Requires the
// scheduler cron (`* * * * * php artisan schedule:run`); harmless if not run — manual "Resend"
// from the console still works.
Schedule::command('webhooks:retry')->everyFiveMinutes()->withoutOverlapping();

// Enforce the audit, console-audit and mail-log retention windows (0 = keep forever for each).
Schedule::command('audit:prune')->daily()->withoutOverlapping();

// Delete expired/revoked tokens, used verification codes, expired share links, unused expired
// deploy tokens and stale OIDC sign-in states (RUSTDESK_EXPIRED_RECORD_GRACE_DAYS after expiry).
Schedule::command('rd:prune-expired')->daily()->withoutOverlapping();

// Mark devices with no recent heartbeat as offline. The same sweep also runs (throttled) from the
// request paths that show online status, so installs without the scheduler cron stay correct.
Schedule::command('devices:sweep-offline')->everyMinute()->withoutOverlapping();

// Proof that the cron entry is installed and firing. Laravel records nothing when schedule:run
// executes, so without this a machine whose cron was never set up looks exactly like an idle one;
// the dashboard's server-health card reads the stamp (App\Support\SchedulerHeartbeat).
Schedule::call(fn () => app(SchedulerHeartbeat::class)->record())
    ->everyMinute()
    ->name('scheduler-heartbeat');

// Sample the database gauges /metrics exposes, and publish the timestamp the "scheduler not
// running" alert watches. Every minute keeps the gauges at most a minute stale; a dead cron is
// then visible within two scrape intervals instead of never.
Schedule::command('metrics:snapshot')->everyMinute()->withoutOverlapping();
