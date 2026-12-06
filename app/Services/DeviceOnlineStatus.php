<?php

namespace App\Services;

use App\Models\Device;
use App\Models\Strategy;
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
 */
final class DeviceOnlineStatus
{
    public const IDLE_HEARTBEAT_OPTION = 'api-idle-heartbeat-interval-seconds';

    public const CLIENT_IDLE_MIN_SECONDS = 15;

    public const CLIENT_IDLE_MAX_SECONDS = 300;

    public const GRACE_SECONDS = 30;

    public const THROTTLE_SECONDS = 15;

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
}
