<?php

namespace App\Services;

use App\Models\AddressBookPeer;
use App\Models\Alarm;
use App\Models\Device;
use App\Models\Strategy;
use App\Models\User;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Cache;

/**
 * The database-backed gauges, sampled instead of counted per scrape.
 *
 * `/metrics` used to run seven COUNT queries (and a device sweep) for every scrape. A scrape
 * interval is five or fifteen seconds, so that is a steady query load on the database that
 * grows with the fleet exactly when the fleet is large, and the endpoint could not be scraped
 * during a database incident without adding to it. Nothing here is real-time data: "how many
 * devices exist" does not need to be second-accurate, and an operator reading a dashboard
 * cannot act on the difference.
 *
 * So the counts are taken once a minute by `php artisan metrics:snapshot`, written to the
 * cache, and the exposition only reads the cache. Two consequences, both deliberate:
 *
 *  - A gauge is up to one minute old. That is why the HELP/docs say "sampled".
 *  - The snapshot writes `rustdesk_scheduler_last_run_timestamp_seconds`, which makes a dead
 *    cron visible: no snapshots, no fresh timestamp, and the scheduler alert fires. The very
 *    same signal is what an operator needs when the fleet stops being counted.
 *
 * The snapshot key holds every gauge in one cache entry, so one scrape is one cache read.
 */
final class MetricsSnapshot
{
    /** Single cache entry holding `gauge name => value`. */
    public const SNAPSHOT_KEY = 'rd:metrics:snapshot';

    /** Unix time of the last completed snapshot; written last, so it is never optimistic. */
    public const SCHEDULER_KEY = 'rd:metrics:scheduler-last-run';

    /**
     * The gauges the snapshot is responsible for, with their HELP text.
     *
     * @var array<string, string>
     */
    public const GAUGES = [
        'rustdesk_devices_total' => 'Total registered devices',
        'rustdesk_devices_online' => 'Devices currently online',
        'rustdesk_users_total' => 'Total user accounts',
        'rustdesk_strategies_total' => 'Configured strategies',
        'rustdesk_alarms_total' => 'Recorded alarms',
        'rustdesk_address_book_peers_total' => 'Address-book peers',
        'rustdesk_webhook_deliveries_failed' => 'Webhook deliveries currently failed',
    ];

    /**
     * Take the counts. Runs on the scheduler, one query per gauge.
     *
     * @return array<string, int>
     */
    public function capture(): array
    {
        return [
            'rustdesk_devices_total' => Device::count(),
            'rustdesk_devices_online' => Device::where('is_online', true)->count(),
            'rustdesk_users_total' => User::count(),
            'rustdesk_strategies_total' => Strategy::count(),
            'rustdesk_alarms_total' => Alarm::count(),
            'rustdesk_address_book_peers_total' => AddressBookPeer::count(),
            'rustdesk_webhook_deliveries_failed' => WebhookDelivery::where('status', WebhookDelivery::STATUS_FAILED)->count(),
        ];
    }

    /**
     * Sample the gauges and publish the snapshot timestamp.
     *
     * @return array<string, int> the values that were stored
     */
    public function store(): array
    {
        $values = $this->capture();

        // No expiry: a stopped scheduler must leave the last known values in place rather
        // than emptying every gauge, which would look like a fleet that vanished.
        Cache::forever(self::SNAPSHOT_KEY, $values);
        Cache::forever(self::SCHEDULER_KEY, now()->getTimestamp());

        return $values;
    }

    /**
     * The last sampled values, or null when the scheduler has never run.
     *
     * @return array<string, int>|null
     */
    public function values(): ?array
    {
        $cached = Cache::get(self::SNAPSHOT_KEY);

        if (! is_array($cached)) {
            return null;
        }

        $values = [];
        foreach (array_keys(self::GAUGES) as $name) {
            if (isset($cached[$name]) && is_numeric($cached[$name])) {
                $values[$name] = (int) $cached[$name];
            }
        }

        return $values === [] ? null : $values;
    }

    /** Unix time of the last completed snapshot, or 0 when it has never run. */
    public function lastRunTimestamp(): int
    {
        $cached = Cache::get(self::SCHEDULER_KEY);

        return is_numeric($cached) ? (int) $cached : 0;
    }
}
