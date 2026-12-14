<?php

namespace App\Console\Commands;

use App\Services\MetricsSnapshot;
use Illuminate\Console\Command;

/**
 * Sample the database gauges that `/metrics` exposes.
 *
 * Scheduled every minute. `/metrics` reads only the cache, so a scrape costs no queries; this
 * command is where the queries are paid for, once a minute regardless of how many scrapers or
 * dashboards are watching. It also publishes
 * `rustdesk_scheduler_last_run_timestamp_seconds`, which is how a dead cron shows up.
 *
 * `devices:sweep-offline` (also every minute) owns the online/offline state this counts, so
 * the snapshot does not sweep as well.
 */
class SnapshotMetrics extends Command
{
    protected $signature = 'metrics:snapshot';

    protected $description = 'Sample the database gauges served by the metrics endpoint';

    public function handle(MetricsSnapshot $snapshot): int
    {
        $values = $snapshot->store();

        foreach ($values as $name => $value) {
            $this->line("{$name} {$value}");
        }

        return self::SUCCESS;
    }
}
