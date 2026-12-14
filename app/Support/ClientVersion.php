<?php

namespace App\Support;

/**
 * Reading a RustDesk client version.
 *
 * A device stores whatever the client put in its `/api/sysinfo` `version` field. That is usually a
 * plain `1.5.3`, but a nightly build or a distro package can send a suffix (`1.5.3-37-gabcdef`,
 * `v1.6.0`), and an old client can send nothing at all. Comparing those strings raw is how
 * "which devices ignore this policy key?" ends up answering zero for a fleet that is affected, and
 * how a device list filter silently matches nothing, so every comparison goes through
 * {@see normalize()}.
 *
 * Two questions are answered here, and they are deliberately different:
 *
 * - {@see atLeast()} — "is this device's client new enough to honour key X?", asked by the strategy
 *   editor. An unknown version is never "at least": claiming a device runs a client that ignores a
 *   key, without evidence, would make the impact count lie in the direction that hides a problem.
 * - {@see isBelowFloor()} / {@see floor()} — "is this client older than the version this server
 *   supports?", asked by the device list badge and filter, the Setup guide step and the Install &
 *   connect page. The floor is *reported*, never enforced: an administrator upgrading a fleet must
 *   not have devices stop checking in mid-upgrade, and nothing in the client API path reads it.
 *
 * The default floor comes from ClientOptionCatalog::SUPPORTED_FLOOR, which is also the oldest
 * client verified in docs/compatibility.md, so one constant decides both the "needs a newer client"
 * badges on the strategy editor and the supported floor shown to administrators.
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
     * Reduce a reported version to its numeric `major.minor[.patch[.build]]` core, or null when
     * the value carries no version at all (`nightly`, an empty column, a commit hash).
     */
    public static function normalize(?string $version): ?string
    {
        $version = trim((string) $version);

        if ($version === '') {
            return null;
        }

        // A leading `v` is common in build strings; `1.5.3-37-gabcdef` is the client's own form.
        $version = (string) preg_replace('/\A[vV]\s*/', '', $version);

        if (preg_match('/\A(\d+(?:\.\d+){0,3})/', $version, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * A version string reduced to a comparable integer: `major * 1000000 + minor * 1000 + patch`.
     *
     * The console only ever compares the numeric parts, and a value without at least
     * `major.minor` is unknown — a blank field, a pre-release label without digits, a hand-edited
     * value — so it returns null rather than being silently treated as ancient or as current.
     */
    public static function sortKey(?string $version): ?int
    {
        $normalized = self::normalize($version);

        if ($normalized === null) {
            return null;
        }

        $parts = explode('.', $normalized);

        // A single number is not a client version: keep it unmeasured instead of guessing.
        if (count($parts) < 2) {
            return null;
        }

        $major = (int) $parts[0];
        $minor = (int) $parts[1];
        $patch = (int) ($parts[2] ?? 0);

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

    /**
     * Whether a reported version is at least $floor — an arbitrary floor, such as the version a
     * policy key started being ignored since.
     *
     * An unknown version is never "at least", for the reason in the class docblock.
     */
    public static function atLeast(?string $version, string $floor): bool
    {
        $normalized = self::normalize($version);

        if ($normalized === null) {
            return false;
        }

        return version_compare($normalized, $floor, '>=');
    }
}
