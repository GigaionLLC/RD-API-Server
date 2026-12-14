<?php

namespace App\Support;

/**
 * The RustDesk client this server recommends a new installation uses, and where an operator
 * downloads it.
 *
 * `docs/compatibility.md` is the source of truth for the verified client range; the recommended
 * version is the newest client in it, because that is the tag whose source was diffed against
 * every endpoint and option this server implements. `InstallGuidePageTest` asserts the constant
 * below still equals that line, so a client release that moves the doc cannot leave the install
 * page pointing at an older build.
 *
 * Only links are published. Binaries are RustDesk's to distribute under their own licence, so
 * this server never mirrors, proxies or re-hosts one.
 */
final class ClientCompatibility
{
    /** The newest verified RustDesk client (`docs/compatibility.md`). */
    public const RECOMMENDED_CLIENT_VERSION = '1.5.5';

    /** The official download index — every release, for every operating system RustDesk ships. */
    public static function releasesUrl(): string
    {
        return 'https://github.com/rustdesk/rustdesk/releases';
    }

    /** The official release page for the recommended version. */
    public static function downloadUrl(): string
    {
        return self::releasesUrl().'/tag/'.self::RECOMMENDED_CLIENT_VERSION;
    }
}
