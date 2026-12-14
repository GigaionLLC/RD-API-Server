<?php

namespace App\Console\Commands;

use App\Services\InstanceIdentity;
use Illuminate\Console\Command;

/**
 * Rotate the `/api/sysinfo_ver` nonce, which makes every client upload its sysinfo again on its
 * next heartbeat.
 *
 * A restart or a restored database rotates it automatically (App\Services\InstanceIdentity). This
 * command is the manual equivalent: run it after importing devices, after restoring a database by
 * hand, or whenever the fleet's cached sysinfo has to be refreshed immediately.
 */
class RotateInstanceNonce extends Command
{
    protected $signature = 'rustdesk:instance:rotate';

    protected $description = 'Rotate the sysinfo version nonce so every client re-uploads its sysinfo';

    public function handle(InstanceIdentity $instance): int
    {
        $nonce = $instance->forceRotation();

        $this->info('Rotated the sysinfo nonce to '.$nonce.'.');
        $this->line('Clients re-upload their sysinfo on their next heartbeat.');

        return self::SUCCESS;
    }
}
