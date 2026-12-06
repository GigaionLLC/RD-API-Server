<?php

namespace App\Console\Commands;

use App\Services\DeviceOnlineStatus;
use Illuminate\Console\Command;

/**
 * Mark devices whose heartbeat window has passed as offline. Scheduled every minute; the same
 * sweep also runs, throttled, from the request paths that show online status, so installs
 * without the scheduler cron stay correct.
 */
class SweepOfflineDevices extends Command
{
    protected $signature = 'devices:sweep-offline';

    protected $description = 'Mark devices with no recent heartbeat as offline';

    public function handle(): int
    {
        $changed = DeviceOnlineStatus::sweep(force: true);
        $this->info("Marked {$changed} device(s) offline.");

        return self::SUCCESS;
    }
}
