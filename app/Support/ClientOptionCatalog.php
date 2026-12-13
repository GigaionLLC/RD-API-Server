<?php

namespace App\Support;

/**
 * Read access to the client option catalog (config/client_options.php) and the apply routes
 * derived from it.
 *
 * A key's route is not something an administrator can choose, and not something worth storing
 * per key: it follows from the list the client keeps the key in (docs/modernization/
 * 18-client-option-apply-routes.md §1–§2). A strategy push only reaches `KEYS_SETTINGS`, and
 * only the part of it that is not deny-listed; `rustdesk --option` reaches all of `KEYS_SETTINGS`
 * including the deny-listed keys; `RustDesk_local.toml` and `RustDesk_default.toml` are the only
 * files that reach the local and display lists; the builtin list comes from a signed custom
 * client, which this server cannot produce. So one rule per tier, here, and no per-key drift.
 */
final class ClientOptionCatalog
{
    /** A strategy (heartbeat `config_options`) can push the key. */
    public const ROUTE_STRATEGY = 'strategy';

    /** `rustdesk --option <key> <value>` can set the key on an installed client. */
    public const ROUTE_OPTION_CLI = 'option_cli';

    /** The key belongs in the `[options]` table of RustDesk_local.toml. */
    public const ROUTE_LOCAL_TOML = 'local_toml';

    /** The key belongs in the `[options]` table of RustDesk_default.toml. */
    public const ROUTE_DEFAULT_TOML = 'default_toml';

    /** Only a signed custom client can carry the key; never emit a command or a file for it. */
    public const ROUTE_CUSTOM_CLIENT = 'custom_client';

    /**
     * Every tier, in the order the client's own config layers are read.
     *
     * @var list<string>
     */
    public const TIERS = ['settings', 'local', 'display', 'builtin', 'other'];

    /**
     * The oldest RustDesk client this server is built and verified against, from the
     * "Compatibility" line of docs/compatibility.md. A catalog key whose `min_client` is newer
     * than this is worth telling an administrator about: the rest of the supported fleet does not
     * read that key at all.
     */
    public const SUPPORTED_FLOOR = '1.4.9';

    /**
     * Every catalog option keyed by its wire key, in catalog order.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        $options = config('client_options.options', []);

        return is_array($options) ? $options : [];
    }

    /**
     * One option, or null for a key the catalog does not cover.
     *
     * @return array<string, mixed>|null
     */
    public static function get(string $key): ?array
    {
        $options = self::all();
        $option = $options[$key] ?? null;

        return is_array($option) ? $option : null;
    }

    /**
     * @return list<string>
     */
    public static function tiers(): array
    {
        return self::TIERS;
    }

    /**
     * The client release this key needs, but only when that is newer than the supported floor
     * (self::SUPPORTED_FLOOR): null for a key the floor already has, for a key introduced before
     * the oldest version the history script searches (`<=1.2.0`), and for a key the catalog does
     * not cover. The Strategy editor and the Available options page both read this, so the two
     * pages cannot disagree about which settings need a newer client.
     *
     * `min_client` records the first RustDesk tag whose source contains the key
     * (tests/Fixtures/rustdesk/key-history-1.5.5.tsv, scripts/rustdesk-key-history.sh).
     */
    public static function needsNewerThanFloor(string $key): ?string
    {
        $option = self::get($key);
        $minClient = $option['min_client'] ?? null;

        if (! is_string($minClient) || $minClient === '' || str_starts_with($minClient, '<=')) {
            return null;
        }

        return version_compare($minClient, self::SUPPORTED_FLOOR, '>') ? $minClient : null;
    }

    /**
     * The routes that can apply this key, in the order a builder should offer them. An unknown
     * key gets an empty list: it must never be emitted anywhere.
     *
     * @return list<string>
     */
    public static function routes(string $key): array
    {
        $option = self::get($key);
        if ($option === null) {
            return [];
        }

        $denyListed = isset($option['deny_listed_since']);

        return match ((string) ($option['tier'] ?? '')) {
            'settings' => $denyListed
                ? [self::ROUTE_OPTION_CLI]
                : [self::ROUTE_STRATEGY, self::ROUTE_OPTION_CLI],
            'local' => [self::ROUTE_LOCAL_TOML],
            'display' => [self::ROUTE_DEFAULT_TOML],
            'builtin' => [self::ROUTE_CUSTOM_CLIENT],
            default => [],
        };
    }
}
