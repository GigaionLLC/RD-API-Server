<?php

namespace App\Support;

/**
 * The Strategy editor's tabs, regrouped by what a server push can actually reach.
 *
 * `config/strategy_options.php` lays the options out the way the RustDesk client's own Settings
 * screen does. Some of those options are never applied by a strategy push on any supported client
 * (verified for 1.4.9 and 1.5.x in docs/modernization/18-client-option-apply-routes.md §4):
 *
 * - built-in settings (`KEYS_BUILDIN_SETTINGS`) are read only from a custom-built client's own
 *   configuration, so they move to a "Custom-built client" tab;
 * - per-user local and display settings are read only from the settings files on the device, so
 *   they move to a "Set on the device" tab that hands them to the Client settings builder.
 *
 * The split comes from {@see ClientOptionCatalog::routes()}, so a catalog change re-sorts the
 * editor without touching this class. Section labels are kept and prefixed with the tab they came
 * from, so "Client UI · Hide settings" still reads like the client.
 */
final class StrategyEditorTabs
{
    public const CUSTOM_CLIENT = 'custom-client';

    public const ON_DEVICE = 'on-device';

    /**
     * @param  list<array<string, mixed>>  $tabs  the configured tabs (config('strategy_options.tabs'))
     * @return list<array<string, mixed>> the pushable tabs, then the two inert tabs when non-empty
     */
    public static function arrange(array $tabs): array
    {
        $pushable = [];
        $inert = [self::CUSTOM_CLIENT => [], self::ON_DEVICE => []];

        foreach ($tabs as $tab) {
            $keptSections = [];
            foreach ((array) ($tab['sections'] ?? []) as $section) {
                $kept = [];
                $moved = [self::CUSTOM_CLIENT => [], self::ON_DEVICE => []];
                foreach ((array) ($section['options'] ?? []) as $option) {
                    $bucket = self::bucketFor((string) ($option['key'] ?? ''));
                    if ($bucket === null) {
                        $kept[] = $option;
                    } else {
                        $moved[$bucket][] = $option;
                    }
                }

                if ($kept !== []) {
                    $keptSections[] = ['options' => $kept] + $section;
                }
                foreach ($moved as $bucket => $options) {
                    if ($options !== []) {
                        $inert[$bucket][] = [
                            'label' => trim(($tab['label'] ?? '').' · '.($section['label'] ?? ''), ' ·'),
                            'options' => $options,
                        ];
                    }
                }
            }

            if ($keptSections !== []) {
                $pushable[] = ['sections' => $keptSections] + $tab;
            }
        }

        if ($inert[self::CUSTOM_CLIENT] !== []) {
            $pushable[] = [
                'key' => self::CUSTOM_CLIENT,
                'label' => 'Custom-built client',
                'icon' => 'ri-hammer-line',
                'kind' => self::CUSTOM_CLIENT,
                'sections' => $inert[self::CUSTOM_CLIENT],
            ];
        }
        if ($inert[self::ON_DEVICE] !== []) {
            $pushable[] = [
                'key' => self::ON_DEVICE,
                'label' => 'Set on the device',
                'icon' => 'ri-computer-line',
                'kind' => self::ON_DEVICE,
                'sections' => $inert[self::ON_DEVICE],
            ];
        }

        return $pushable;
    }

    /**
     * Which inert tab a key belongs to, or null when a strategy push can apply it (or the catalog
     * does not know the key, in which case the editor keeps it where the config put it).
     */
    public static function bucketFor(string $key): ?string
    {
        $routes = ClientOptionCatalog::routes($key);
        if ($routes === [] || in_array(ClientOptionCatalog::ROUTE_STRATEGY, $routes, true)) {
            return null;
        }
        if (in_array(ClientOptionCatalog::ROUTE_CUSTOM_CLIENT, $routes, true)) {
            return self::CUSTOM_CLIENT;
        }
        if (in_array(ClientOptionCatalog::ROUTE_LOCAL_TOML, $routes, true)
            || in_array(ClientOptionCatalog::ROUTE_DEFAULT_TOML, $routes, true)) {
            return self::ON_DEVICE;
        }

        return null;
    }

    /**
     * True for a catalog key that no strategy push can apply on any supported client. Deny-listed
     * `settings` keys are not included: older clients (below 1.5.3) still apply them, so they keep
     * being pushed and keep their "Ignored in pushes since" badge.
     */
    public static function isInert(string $key): bool
    {
        return self::bucketFor($key) !== null;
    }
}
