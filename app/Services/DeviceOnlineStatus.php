<?php

namespace App\Services;

use App\Models\Device;
use App\Models\Strategy;
use App\Support\Rendezvous\HbbsPresence;
use Illuminate\Support\Facades\Cache;

/**
 * Decides how long a heartbeat keeps a device "online" and flips devices whose window has
 * passed back to offline.
 *
 * The RustDesk client sends a full heartbeat every 15 s while idle. From 1.5.4 a strategy may
 * stretch that with `api-idle-heartbeat-interval-seconds` (rustdesk 244a2dc3,
 * src/hbbs_http/sync.rs `idle_heartbeat_interval()`: trimmed, parsed as u64, anything
 * unparseable is 15, then clamped to 15..300). The window is the larger of the operator's
 * `RUSTDESK_OFFLINE_AFTER` and two of those intervals plus a grace period, so one lost
 * heartbeat never flaps a device offline. Clients older than 1.5.4 ignore the option and keep
 * the 15 s cadence; for them a longer window only delays offline detection.
 *
 * There is no required scheduler in the runtime image, so the sweep runs from the request paths
 * that read online status (throttled to once per THROTTLE_SECONDS) as well as from the
 * `devices:sweep-offline` command for installs that run `schedule:run`.
 *
 * A heartbeat is not the only evidence of liveness, and it is the weaker of the two: it says
 * a device has talked to *this* application recently, which is nothing at all about a device
 * that has not been configured with this API server, or one that is registered with hbbs and
 * has not sent its first heartbeat yet. `RUSTDESK_HBBS_PRESENCE` adds the rendezvous
 * server's own view (`App\Support\Rendezvous\HbbsPresence`) and `statuses()` reports both,
 * so a page can say which source called a device online instead of presenting one
 * measurement as the truth. Off by default: it costs a network round trip while a page
 * renders, and most deployments need no more than the heartbeat they already have.
 */
final class DeviceOnlineStatus
{
    public const IDLE_HEARTBEAT_OPTION = 'api-idle-heartbeat-interval-seconds';

    public const CLIENT_IDLE_MIN_SECONDS = 15;

    public const CLIENT_IDLE_MAX_SECONDS = 300;

    public const GRACE_SECONDS = 30;

    public const THROTTLE_SECONDS = 15;

    /** Only the heartbeat says online. */
    public const SOURCE_HEARTBEAT = 'heartbeat';

    /** Only the rendezvous server says online. */
    public const SOURCE_HBBS = 'hbbs';

    /** Both agree. */
    public const SOURCE_BOTH = 'hbbs+heartbeat';

    /** Neither says online, or neither was consulted. */
    public const SOURCE_NONE = 'none';

    private const SWEEP_LOCK = 'rd:devices:offline-sweep';

    /**
     * The idle heartbeat interval a 1.5.4+ client derives from the strategy it was pushed.
     */
    public static function idleHeartbeatSeconds(?Strategy $strategy): int
    {
        $raw = trim((string) (($strategy?->pushableOptions() ?? [])[self::IDLE_HEARTBEAT_OPTION] ?? ''));

        // Rust's u64::from_str: optional '+', ASCII digits only, must fit in u64.
        if (preg_match('/\A\+?([0-9]+)\z/', $raw, $m) !== 1) {
            return self::CLIENT_IDLE_MIN_SECONDS;
        }
        $digits = ltrim($m[1], '0');
        if ($digits === '') {
            return self::CLIENT_IDLE_MIN_SECONDS; // 0 clamps up to the minimum
        }
        $u64Max = '18446744073709551615';
        if (strlen($digits) > strlen($u64Max) || (strlen($digits) === strlen($u64Max) && strcmp($digits, $u64Max) > 0)) {
            return self::CLIENT_IDLE_MIN_SECONDS; // overflow fails the parse
        }
        if (strlen($digits) > 3) {
            return self::CLIENT_IDLE_MAX_SECONDS;
        }

        return max(self::CLIENT_IDLE_MIN_SECONDS, min(self::CLIENT_IDLE_MAX_SECONDS, (int) $digits));
    }

    /**
     * Seconds a heartbeat keeps a device online.
     */
    public static function onlineWindowSeconds(?Strategy $strategy): int
    {
        $configured = max(1, (int) config('rustdesk.heartbeat.offline_after', 120));

        return max($configured, 2 * self::idleHeartbeatSeconds($strategy) + self::GRACE_SECONDS);
    }

    /**
     * Mark every device whose window has passed as offline. Returns the number of devices
     * changed (0 when a recent sweep already ran and $force is false).
     */
    public static function sweep(bool $force = false): int
    {
        if (! $force && ! Cache::add(self::SWEEP_LOCK, 1, self::THROTTLE_SECONDS)) {
            return 0;
        }

        return Device::query()
            ->where('is_online', true)
            ->where(fn ($q) => $q->whereNull('online_until')->orWhere('online_until', '<', now()))
            ->update(['is_online' => false]);
    }

    /**
     * The combined online state of a page of devices, and which source says so.
     *
     * Everything is decided from the in-memory page's `is_online` plus one batched presence
     * query; nothing is written. Presence is an enhancement to the heartbeat, so a device is
     * online when either says it is — the interesting case being a device hbbs still has
     * registered that has not heartbeated here, which is exactly the state that used to be
     * shown as offline — and `source` names the evidence so the page does not have to.
     *
     * Keys are peer ids. PHP turns a numeric id into an integer key, so `$statuses[(int) $id]`
     * and `$statuses[$id]` are the same entry; callers index by the device's id either way.
     *
     * @param  iterable<Device>  $devices
     * @return array<int|string, array{online: bool, heartbeat: bool, presence: bool|null, source: string, label: string, help: string}>
     */
    public static function statuses(iterable $devices): array
    {
        $heartbeats = [];
        foreach ($devices as $device) {
            $id = (string) $device->rustdesk_id;
            if ($id !== '') {
                $heartbeats[$id] = (bool) $device->is_online;
            }
        }

        if ($heartbeats === []) {
            return [];
        }

        $presence = app(HbbsPresence::class);
        $reported = $presence->presenceFor(array_keys($heartbeats));

        // With presence off there is nothing to compare against, so the page is left exactly
        // as it was: a source label on every row would be noise about a measurement nobody
        // asked for.
        $consulted = $presence->enabled();

        $statuses = [];

        foreach ($heartbeats as $id => $heartbeat) {
            $says = $reported[$id] ?? null;
            $source = match (true) {
                $heartbeat && $says === true => self::SOURCE_BOTH,
                $says === true => self::SOURCE_HBBS,
                $heartbeat => self::SOURCE_HEARTBEAT,
                default => self::SOURCE_NONE,
            };

            $statuses[$id] = [
                'online' => $heartbeat || $says === true,
                'heartbeat' => $heartbeat,
                'presence' => $says,
                'source' => $source,
                'label' => $consulted ? self::sourceLabel($source) : '',
                'help' => $consulted ? self::sourceHelp($source) : '',
            ];
        }

        return $statuses;
    }

    /** How to name a source in the console. */
    public static function sourceLabel(string $source): string
    {
        return match ($source) {
            self::SOURCE_HBBS => 'hbbs',
            self::SOURCE_HEARTBEAT => 'heartbeat',
            self::SOURCE_BOTH => 'hbbs + heartbeat',
            default => '',
        };
    }

    /** Why that source says what it says, for a tooltip. Empty when there is nothing to add. */
    public static function sourceHelp(string $source): string
    {
        return match ($source) {
            self::SOURCE_HBBS => 'hbbs still has this peer registered, but no heartbeat reached this server inside the offline window.',
            self::SOURCE_HEARTBEAT => 'This server was heartbeated inside the offline window; hbbs does not report the peer as registered (or the presence check could not ask).',
            self::SOURCE_BOTH => 'Both this server (heartbeat) and hbbs (presence) report the peer online.',
            default => '',
        };
    }
}
