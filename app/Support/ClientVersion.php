<?php

namespace App\Support;

/**
 * Reading a RustDesk client version.
 *
 * A device stores whatever the client put in its `/api/sysinfo` `version` field. That is usually
 * a plain `1.5.3`, but a nightly build or a distro package can send a suffix, and an old client
 * can send nothing at all. Comparing those strings with the raw value is how "which devices
 * ignore this policy key?" ends up answering zero for a fleet that is actually affected, so
 * every comparison here goes through the same normalisation.
 */
final class ClientVersion
{
    /**
     * Reduce a reported version to its numeric `major.minor.patch` core, or null when the value
     * carries no version at all (`nightly`, an empty column, a commit hash).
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
     * Whether a reported version is at least $floor. An unknown version is never "at least":
     * claiming a device runs a client new enough to ignore a key, without evidence, would make
     * the impact count lie in the direction that hides a problem.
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
