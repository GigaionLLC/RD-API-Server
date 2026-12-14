<?php

namespace App\Services;

use App\Models\Device;
use App\Models\Strategy;
use App\Models\StrategyAssignment;
use App\Support\StrategyEditorTabs;

/**
 * Resolves the effective Strategy for a device and produces the heartbeat payload the
 * RustDesk client consumes (docs/modernization/02-client-api-contract.md §1).
 *
 * Priority (highest first), matching RustDesk Server Pro:
 *   Device  >  User  >  Device Group
 * A direct devices.strategy_id acts as the device-level assignment shortcut.
 */
class StrategyService
{
    public function resolveForDevice(Device $device): ?Strategy
    {
        // Device-level direct assignment wins.
        if ($device->strategy_id) {
            $strategy = Strategy::where('id', $device->strategy_id)->where('enabled', true)->first();
            if ($strategy) {
                return $strategy;
            }
        }

        $tiers = [
            ['device', $device->id],
            ['user', $device->user_id],
            ['device_group', $device->device_group_id],
        ];

        foreach ($tiers as [$type, $targetId]) {
            if (! $targetId) {
                continue;
            }

            $assignment = StrategyAssignment::where('target_type', $type)
                ->where('target_id', $targetId)
                ->first();

            if ($assignment) {
                $strategy = Strategy::where('id', $assignment->strategy_id)
                    ->where('enabled', true)
                    ->first();
                if ($strategy) {
                    return $strategy;
                }
            }
        }

        // Lowest-priority fallback: the designated default strategy, so devices with no
        // device/user/group assignment still receive a policy instead of nothing.
        return Strategy::default();
    }

    /**
     * Build the heartbeat response fragment for a device. Returns an empty array when there
     * is nothing to push, or when the client's known version already matches the server's.
     *
     * @return array<string, mixed>
     */
    public function heartbeatPayload(Device $device, int $clientModifiedAt): array
    {
        return $this->heartbeatPayloadFor($device, $this->resolveForDevice($device), $clientModifiedAt);
    }

    /**
     * The heartbeat fragment for a device whose strategy is already resolved (null = none
     * applies). docs/modernization/02-client-api-contract.md §1 "Clearing and versioning".
     *
     * The client MERGES `config_options` into its settings: a key the push leaves out keeps
     * whatever value it had, and only an empty-string value removes it (`handle_config_options`,
     * src/hbbs_http/sync.rs). So a device moved off a strategy, or a key set back to "Default",
     * would keep the old value forever unless the server sends `""` for it. The device remembers
     * which keys earlier pushes set (`strategy_managed_keys`); every one the effective strategy no
     * longer sets is sent as `""` until the client confirms that version. Keys a 1.5.3+ client
     * refuses from a push (ClientConfigService::STRATEGY_IGNORED_SINCE) are never cleared: on an
     * older client, clearing `api-server` or `key` would cut the device off this server.
     *
     * The wire `modified_at` is a version of the pushed content (pushVersion()), not a save time:
     * the client only compares it for equality, so two saves within one second, or a switch to
     * another strategy saved in the same second, still produce a new value.
     *
     * @return array<string, mixed>
     */
    public function heartbeatPayloadFor(Device $device, ?Strategy $strategy, int $clientModifiedAt): array
    {
        // Settings no strategy push can reach on any supported client (built-in, per-user local and
        // display keys) are kept in the strategy but never sent: the client drops them anyway, and
        // leaving them out keeps the managed-key bookkeeping to keys that actually apply.
        $options = array_filter(
            $strategy?->pushableOptions() ?? [],
            static fn (string $key): bool => ! StrategyEditorTabs::isInert($key),
            ARRAY_FILTER_USE_KEY,
        );
        $strategyExtra = $strategy?->extra;
        $extra = $this->stringMap((array) $strategyExtra);
        $version = self::pushVersion($options, $extra);

        $managed = $this->managedKeys($device, $clientModifiedAt);

        if ($clientModifiedAt === $version) {
            // The client applied this version, so every key it no longer carries is cleared:
            // only the keys it still sets stay managed.
            $this->rememberManagedKeys($device, array_keys($options));

            return [];
        }

        $clears = [];
        foreach ($managed as $key) {
            if (! array_key_exists($key, $options) && ! isset(ClientConfigService::STRATEGY_IGNORED_SINCE[$key])) {
                $clears[$key] = '';
            }
        }

        if ($options === [] && $extra === [] && $clears === []) {
            // Nothing applies and nothing is left to clear: stay silent, exactly as before.
            $this->rememberManagedKeys($device, []);

            return [];
        }

        // Grow, never shrink, before the response leaves: if it is lost, the next heartbeat still
        // carries the old version and the clears are sent again.
        $this->rememberManagedKeys($device, array_merge($managed, array_keys($options)));

        return [
            'modified_at' => $version,
            'strategy' => [
                // Both MUST serialize as JSON objects: the client deserializes them into
                // HashMap<String,String> (sync.rs StrategyOptions). An empty PHP array encodes
                // as "[]", which fails serde (expects a map) and silently drops the whole
                // strategy — the client keeps modified_at but never applies config_options.
                // Cast to object so empty becomes "{}".
                'config_options' => (object) ($options + $clears),
                'extra' => (object) $extra,
            ],
        ];
    }

    /**
     * The version a push of this content carries as `modified_at`: a positive integer below 2^53
     * (exact in every JSON parser; the client reads it as i64) derived from a SHA-256 of the
     * sorted options and extra maps. Identical content gives the identical version on every
     * device and every server, so it never needs storing; any change gives a new one.
     *
     * @param  array<string, string>  $options
     * @param  array<string, string>  $extra
     */
    public static function pushVersion(array $options, array $extra): int
    {
        ksort($options, SORT_STRING);
        ksort($extra, SORT_STRING);

        $hash = hash('sha256', json_encode(
            ['config_options' => (object) $options, 'extra' => (object) $extra],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));

        // 13 hex digits = 52 bits; 0 is the client's "never received a strategy" value.
        return max(1, (int) hexdec(substr($hash, 0, 13)));
    }

    /**
     * The keys earlier pushes set on this device. A device that predates the column (null) is
     * seeded from the strategy whose old save-time version the client still reports, because
     * that is the content it last applied; a client that reports 0 never applied anything.
     *
     * @return list<string>
     */
    private function managedKeys(Device $device, int $clientModifiedAt): array
    {
        $stored = $device->strategy_managed_keys;
        if (is_array($stored)) {
            return array_map(strval(...), $stored);
        }

        if ($clientModifiedAt <= 0) {
            return [];
        }

        $keys = [];
        foreach (Strategy::where('modified_at', $clientModifiedAt)->get() as $legacy) {
            $keys = array_merge($keys, array_keys($legacy->pushableOptions()));
        }

        return array_values(array_unique($keys));
    }

    /**
     * @param  array<int, string>  $keys
     */
    private function rememberManagedKeys(Device $device, array $keys): void
    {
        // sort() reindexes, so the stored column is always a JSON array.
        $keys = array_unique(array_map(strval(...), $keys));
        sort($keys, SORT_STRING);

        if ($device->strategy_managed_keys === $keys) {
            return;
        }

        $device->forceFill(['strategy_managed_keys' => $keys]);
        if ($device->exists) {
            $device->save();
        }
    }

    /**
     * The client reads `extra` as HashMap<String,String>, so every value goes out as a string.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<string, string>
     */
    private function stringMap(array $values): array
    {
        $map = [];
        foreach ($values as $key => $value) {
            $map[(string) $key] = match (true) {
                $value === null => '',
                is_bool($value) => $value ? 'true' : 'false',
                is_scalar($value) => (string) $value,
                default => (string) json_encode($value, JSON_UNESCAPED_SLASHES),
            };
        }

        return $map;
    }
}
