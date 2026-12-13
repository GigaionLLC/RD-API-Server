<?php

namespace App\Support;

/**
 * The minimum RustDesk client version this deployment supports, and how a device's reported
 * version compares with it.
 *
 * The floor exists so the server never has to grow endpoints only pre-1.5 clients call (the
 * `/api/ab` blob transport, for example): a version below it is *reported*, never enforced — an
 * administrator upgrading a fleet must not have devices stop checking in mid-upgrade. Nothing in
 * the client API path reads this class; the console does (device list badge + filter, the Setup
 * guide step, the Install & connect page).
 *
 * The default comes from ClientOptionCatalog::SUPPORTED_FLOOR, which is also the oldest client
 * verified in docs/compatibility.md, so one constant decides both the "needs a newer client"
 * badges on the Strategy editor and the supported floor shown to administrators.
 */
final class ClientVersion
{
    /** Where the device row keeps its sortable form (see the devices table migration). */
    public const SORT_COLUMN = 'version_sort';

    /**
     * The configured floor, or the catalog floor when the configuration is unusable.
     *
     * A malformed value falls back rather than refusing to start: a typo in an environment
     * variable must not take the console down, and the catalog value is always a real version.
     */
    public static function floor(): string
    {
        $configured = trim((string) config('rustdesk.min_client_version', ''));
        $floor = self::sortKey($configured);

        return $floor === null ? ClientOptionCatalog::SUPPORTED_FLOOR : $configured;
    }

    /**
     * The floor as a sortable integer (see sortKey()).
     */
    public static function floorKey(): int
    {
        return self::sortKey(self::floor()) ?? 0;
    }

    /**
     * A version string reduced to a comparable integer: `major * 1000000 + minor * 1000 + patch`.
     *
     * The RustDesk client reports `crate::VERSION` ("1.5.5"), and the console only ever compares
     * the three numeric parts. Anything that does not start with `major.minor` is unknown — a
     * blank field, a pre-release label without digits, a hand-edited value — and returns null so
     * it is never silently treated as ancient or as current.
     */
    public static function sortKey(?string $version): ?int
    {
        if ($version === null) {
            return null;
        }

        if (preg_match('/^(\d{1,4})\.(\d{1,4})(?:\.(\d{1,4}))?/', trim($version), $matches) !== 1) {
            return null;
        }

        $major = (int) $matches[1];
        $minor = (int) $matches[2];
        $patch = isset($matches[3]) ? (int) $matches[3] : 0;

        return $major * 1_000_000 + $minor * 1_000 + $patch;
    }

    /**
     * Whether a reported version is older than the floor.
     *
     * An unknown version is *not* older: it is unmeasured. Reporting it as "too old" would mark
     * every device that has not uploaded its sysinfo yet, and the Setup guide step would never
     * complete on a fresh deployment.
     */
    public static function isBelowFloor(?string $version, ?string $floor = null): bool
    {
        $key = self::sortKey($version);
        if ($key === null) {
            return false;
        }

        $floorKey = $floor === null ? self::floorKey() : (self::sortKey($floor) ?? 0);

        return $key < $floorKey;
    }
}
