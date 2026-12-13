<?php

namespace Tests\Feature;

use App\Support\ClientOptionCatalog;
use App\Support\StrategyOptionCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Drift guard between the RustDesk client's own key lists and config/client_options.php.
 *
 * The snapshot in tests/Fixtures/rustdesk/ was generated from a RustDesk checkout by
 * scripts/rustdesk-keys-snapshot.php, so it is the client's word, not ours. When a new release
 * is snapshotted (docs/modernization/18-client-option-apply-routes.md §6) these tests name every
 * key that is new, that moved to another list, that was removed, or that was newly deny-listed —
 * all at once, in one failure — so a review can classify the whole batch in a single pass.
 */
class ClientOptionCatalogTest extends TestCase
{
    /** Fixture lists that name a client config store, and the catalog tier each one maps to. */
    private const TIER_BY_LIST = [
        'KEYS_SETTINGS' => 'settings',
        'KEYS_LOCAL_SETTINGS' => 'local',
        'KEYS_DISPLAY_SETTINGS' => 'display',
        'KEYS_BUILDIN_SETTINGS' => 'builtin',
    ];

    /** The 1.5.3+ deny-list (`BLOCKED_CONFIG_OPTIONS`). */
    private const DENY_LIST = 'BLOCKED_CONFIG_OPTIONS';

    /** @var list<string> */
    private const VALUE_TYPES = ['bool', 'number', 'text', 'choice'];

    public function test_every_key_in_the_four_client_lists_is_classified(): void
    {
        $fixture = $this->fixture();
        $catalog = ClientOptionCatalog::all();

        $listsByKey = [];
        foreach (self::TIER_BY_LIST as $list => $tier) {
            foreach ($fixture['lists'][$list] ?? [] as $key) {
                $listsByKey[$key][] = $list;
            }
        }

        $problems = [];
        foreach ($listsByKey as $key => $lists) {
            $option = $catalog[$key] ?? null;
            if (! is_array($option)) {
                $problems[] = sprintf('`%s` (%s) is missing from config/client_options.php', $key, implode(', ', $lists));

                continue;
            }

            $expected = array_map(static fn (string $list): string => self::TIER_BY_LIST[$list], $lists);
            $tier = (string) ($option['tier'] ?? '');
            if (! in_array($tier, $expected, true)) {
                $problems[] = sprintf(
                    '`%s` is in %s but its tier is "%s" (expected %s)',
                    $key,
                    implode(' and ', $lists),
                    $tier,
                    implode(' or ', array_map(static fn (string $t): string => '"'.$t.'"', $expected)),
                );
            }
        }

        $this->assertSame([], $problems, $this->report(
            'config/client_options.php does not classify every key of RustDesk '.$fixture['version'].':',
            $problems,
        ));
    }

    public function test_every_catalog_key_still_exists_in_the_snapshot(): void
    {
        $fixture = $this->fixture();

        $present = [];
        foreach ($fixture['lists'] as $keys) {
            foreach ($keys as $key) {
                $present[$key] = true;
            }
        }

        $problems = [];
        foreach (array_keys(ClientOptionCatalog::all()) as $key) {
            if (! isset($present[$key])) {
                $problems[] = sprintf('`%s` is in the catalog but no RustDesk %s key list contains it', $key, $fixture['version']);
            }
        }

        $this->assertSame([], $problems, $this->report(
            'config/client_options.php still offers keys RustDesk '.$fixture['version'].' does not define:',
            $problems,
        ));
    }

    public function test_deny_listed_since_is_set_exactly_for_the_deny_listed_keys(): void
    {
        $fixture = $this->fixture();

        $expected = array_values(array_unique($fixture['lists'][self::DENY_LIST] ?? []));
        sort($expected);

        $actual = [];
        foreach (ClientOptionCatalog::all() as $key => $option) {
            if (array_key_exists('deny_listed_since', $option)) {
                $actual[(string) $key] = (string) $option['deny_listed_since'];
            }
        }
        $actualKeys = array_keys($actual);
        sort($actualKeys);

        $problems = [];
        foreach (array_diff($expected, $actualKeys) as $key) {
            $problems[] = sprintf('`%s` is deny-listed in RustDesk %s but carries no deny_listed_since', $key, $fixture['version']);
        }
        foreach (array_diff($actualKeys, $expected) as $key) {
            $problems[] = sprintf('`%s` carries a deny_listed_since but is not in %s', $key, self::DENY_LIST);
        }
        foreach ($actual as $key => $since) {
            if ($since !== '1.5.3') {
                $problems[] = sprintf('`%s` has deny_listed_since "%s"; the deny-list starts at 1.5.3', $key, $since);
            }
        }

        $this->assertSame([], $problems, $this->report(
            'deny_listed_since does not match '.self::DENY_LIST.' of RustDesk '.$fixture['version'].':',
            $problems,
        ));
    }

    public function test_strategy_editor_keys_agree_with_the_catalog(): void
    {
        $problems = [];
        foreach (StrategyOptionCatalog::definitions() as $key => $definition) {
            $option = ClientOptionCatalog::get((string) $key);
            if ($option === null) {
                $problems[] = sprintf('`%s` is offered by config/strategy_options.php but is missing from the catalog', $key);

                continue;
            }

            $ignored = isset($definition['strategy_ignored_since']) ? (string) $definition['strategy_ignored_since'] : null;
            $denied = isset($option['deny_listed_since']) ? (string) $option['deny_listed_since'] : null;
            if ($ignored !== $denied) {
                $problems[] = sprintf(
                    '`%s` says strategy_ignored_since %s but the catalog says deny_listed_since %s',
                    $key,
                    $ignored === null ? 'nothing' : '"'.$ignored.'"',
                    $denied === null ? 'nothing' : '"'.$denied.'"',
                );
            }
        }

        $this->assertSame([], $problems, $this->report(
            'config/strategy_options.php and config/client_options.php disagree:',
            $problems,
        ));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function routeCases(): array
    {
        return [
            'settings key' => ['enable-keyboard', [ClientOptionCatalog::ROUTE_STRATEGY, ClientOptionCatalog::ROUTE_OPTION_CLI]],
            'deny-listed settings key' => ['key', [ClientOptionCatalog::ROUTE_OPTION_CLI]],
            'local key' => ['theme', [ClientOptionCatalog::ROUTE_LOCAL_TOML]],
            'display key' => ['view_only', [ClientOptionCatalog::ROUTE_DEFAULT_TOML]],
            'builtin key' => ['hide-tray', [ClientOptionCatalog::ROUTE_CUSTOM_CLIENT]],
            'deny-listed key outside the four lists' => ['2fa', []],
            'unknown key' => ['not-a-rustdesk-key', []],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('routeCases')]
    public function test_routes_follow_the_tier(string $key, array $expected): void
    {
        $this->assertSame($expected, ClientOptionCatalog::routes($key), 'Wrong apply routes for `'.$key.'`');
    }

    public function test_every_entry_is_well_formed(): void
    {
        $tiers = ClientOptionCatalog::tiers();

        $problems = [];
        foreach (ClientOptionCatalog::all() as $key => $option) {
            $label = is_string($option['label'] ?? null) ? trim($option['label']) : '';
            if ($label === '') {
                $problems[] = sprintf('`%s` has no label', $key);
            }

            $tier = (string) ($option['tier'] ?? '');
            if (! in_array($tier, $tiers, true)) {
                $problems[] = sprintf('`%s` has tier "%s"; expected one of %s', $key, $tier, implode(', ', $tiers));
            }

            $value = (string) ($option['value'] ?? '');
            if (! in_array($value, self::VALUE_TYPES, true)) {
                $problems[] = sprintf('`%s` has value "%s"; expected one of %s', $key, $value, implode(', ', self::VALUE_TYPES));
            }

            $hasChoices = array_key_exists('choices', $option);
            if ($value === 'choice' && ! $hasChoices) {
                $problems[] = sprintf('`%s` is a choice without choices', $key);
            } elseif ($value !== 'choice' && $hasChoices) {
                $problems[] = sprintf('`%s` has choices but is not a choice', $key);
            } elseif ($hasChoices && ! is_array($option['choices'])) {
                $problems[] = sprintf('`%s` has non-array choices', $key);
            }
        }

        $this->assertSame([], $problems, $this->report('config/client_options.php has malformed entries:', $problems));
    }

    /**
     * The newest snapshot by file name, so a newly added keys-<version>.tsv takes over without
     * editing this test.
     *
     * @return array{version: string, file: string, lists: array<string, list<string>>}
     */
    private function fixture(): array
    {
        $files = glob(base_path('tests/Fixtures/rustdesk').'/keys-*.tsv') ?: [];
        $this->assertNotSame([], $files, 'No key snapshot in tests/Fixtures/rustdesk; run scripts/rustdesk-keys-snapshot.php.');

        $newest = '';
        $version = '';
        foreach ($files as $file) {
            $candidate = substr(basename($file), strlen('keys-'), -strlen('.tsv'));
            if ($newest === '' || version_compare($candidate, $version, '>')) {
                $newest = $file;
                $version = $candidate;
            }
        }

        $lines = file($newest, FILE_IGNORE_NEW_LINES) ?: [];
        $lists = [];
        foreach ($lines as $number => $line) {
            if ($line === '' || str_starts_with($line, '# ')) {
                continue;
            }

            $parts = explode("\t", $line);
            $this->assertCount(2, $parts, sprintf('Malformed line %d in %s: %s', $number + 1, basename($newest), $line));
            $lists[$parts[0]][] = $parts[1];
        }

        foreach (array_merge(array_keys(self::TIER_BY_LIST), [self::DENY_LIST]) as $list) {
            $this->assertArrayHasKey($list, $lists, sprintf('%s has no %s list; regenerate it.', basename($newest), $list));
        }

        return ['version' => $version, 'file' => $newest, 'lists' => $lists];
    }

    /**
     * @param  list<string>  $problems
     */
    private function report(string $headline, array $problems): string
    {
        if ($problems === []) {
            return $headline;
        }

        return $headline."\n  - ".implode("\n  - ", $problems);
    }
}
