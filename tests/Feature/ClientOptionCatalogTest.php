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

    /** The shape of a `source` value: one file and line in the RustDesk checkout. */
    private const SOURCE_PATTERN = '/\A[\w.\/-]+\.(rs|dart):\d+\z/';

    /**
     * The shape of a `min_client` value: the release the client first had the key in, or the
     * marker scripts/rustdesk-key-history.sh prints for a key the oldest searched tag already has.
     */
    private const MIN_CLIENT_PATTERN = '/\A(<=1\.2\.0|1\.[2-5]\.\d+)\z/';

    /** Every catalog key that carries this `default_note` was left unverified on purpose. */
    private const NOT_VERIFIED = 'Not verified';

    /** Hostnames an example may use (RFC 2606). */
    private const EXAMPLE_HOSTS = ['example.com', 'example.org', 'example.net'];

    /** The three address blocks RFC 5737 reserves for documentation. */
    private const DOCUMENTATION_PREFIXES = ['192.0.2.', '198.51.100.', '203.0.113.'];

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

    public function test_every_key_records_the_client_release_that_introduced_it(): void
    {
        $problems = [];
        foreach (ClientOptionCatalog::all() as $key => $option) {
            $minClient = $option['min_client'] ?? null;
            if (! is_string($minClient) || preg_match(self::MIN_CLIENT_PATTERN, $minClient) !== 1) {
                $problems[] = sprintf(
                    '`%s` has min_client %s; expected <=1.2.0 or a 1.2.0-1.5.5 release',
                    $key,
                    is_string($minClient) ? '"'.$minClient.'"' : 'nothing',
                );
            }
        }

        $this->assertSame([], $problems, $this->report(
            'config/client_options.php does not record which release introduced:',
            $problems,
        ));
    }

    /**
     * The release numbers are historical facts, so they are checked against the client's own git
     * history (scripts/rustdesk-key-history.sh), not against each other.
     */
    public function test_min_client_matches_the_key_history_fixture(): void
    {
        $history = $this->keyHistory();

        $problems = [];
        foreach (ClientOptionCatalog::all() as $key => $option) {
            $record = $history['keys'][$key] ?? null;
            if ($record === null) {
                $problems[] = sprintf('`%s` is in the catalog but not in %s; regenerate the fixture', $key, $history['file']);

                continue;
            }

            $actual = (string) ($option['min_client'] ?? '');
            if ($actual !== $record['first']) {
                $problems[] = sprintf(
                    '`%s` says min_client "%s" but the client first had the key in %s',
                    $key,
                    $actual,
                    $record['first'],
                );
            }

            if ($record['last'] === '-') {
                $problems[] = sprintf('`%s` is in the catalog but no searched release has it', $key);
            }
        }

        $this->assertSame([], $problems, $this->report(
            'config/client_options.php disagrees with '.$history['file'].':',
            $problems,
        ));
    }

    public function test_a_removed_strategy_key_left_the_client_after_the_fixture_says_it_did(): void
    {
        $history = $this->keyHistory();
        $removed = (array) config('strategy_options.removed', []);
        $this->assertNotSame([], $removed, 'config/strategy_options.php has no removed keys to check.');

        $problems = [];
        foreach ($removed as $key => $definition) {
            $record = $history['keys'][(string) $key] ?? null;
            if ($record === null) {
                $problems[] = sprintf('`%s` is not in %s; regenerate the fixture', $key, $history['file']);

                continue;
            }

            $removedIn = (string) ($definition['removed_in'] ?? '');
            if ($record['last'] === '-') {
                $problems[] = sprintf('`%s` is in no searched release, so it was never added — not removed in %s', $key, $removedIn);

                continue;
            }

            if (version_compare($removedIn, $record['last'], '<=')) {
                $problems[] = sprintf(
                    '`%s` says removed_in "%s" but the client still had the key in %s',
                    $key,
                    $removedIn,
                    $record['last'],
                );
            }
        }

        $this->assertSame([], $problems, $this->report(
            'config/strategy_options.php removed_in disagrees with '.$history['file'].':',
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

    public function test_every_entry_records_a_default_and_a_source(): void
    {
        $problems = [];
        foreach (ClientOptionCatalog::all() as $key => $option) {
            $default = $option['default'] ?? null;
            if (! is_string($default)) {
                $problems[] = sprintf('`%s` has no string default', $key);
            }

            $source = $option['source'] ?? null;
            if (! is_string($source) || preg_match(self::SOURCE_PATTERN, $source) !== 1) {
                $problems[] = sprintf(
                    '`%s` has source %s; expected one path:line in the RustDesk tree, like src/client.rs:644',
                    $key,
                    is_string($source) ? '"'.$source.'"' : 'nothing',
                );
            }
        }

        $this->assertSame([], $problems, $this->report('config/client_options.php records no verifiable default for:', $problems));
    }

    public function test_examples_fit_the_value_type(): void
    {
        $problems = [];
        foreach (ClientOptionCatalog::all() as $key => $option) {
            $value = (string) ($option['value'] ?? '');
            $default = (string) ($option['default'] ?? '');
            $example = $option['example'] ?? null;
            $unverified = $default === '' && ($option['default_note'] ?? '') === self::NOT_VERIFIED;

            if (! is_string($example) || $example === '') {
                $problems[] = sprintf('`%s` has no example', $key);

                continue;
            }

            if ($value === 'bool') {
                if ($default !== '' && ! in_array($default, ['Y', 'N'], true)) {
                    $problems[] = sprintf('`%s` is a bool with default "%s"; expected Y or N', $key, $default);
                }
                if (! in_array($example, ['Y', 'N'], true)) {
                    $problems[] = sprintf('`%s` is a bool with example "%s"; expected Y or N', $key, $example);
                } elseif (in_array($default, ['Y', 'N'], true) && $example === $default) {
                    $problems[] = sprintf('`%s` is a bool whose example repeats the default "%s"', $key, $default);
                }
            } elseif ($value === 'number') {
                if ($default !== '' && ! is_numeric($default)) {
                    $problems[] = sprintf('`%s` is a number with non-numeric default "%s"', $key, $default);
                }
                if (! is_numeric($example)) {
                    $problems[] = sprintf('`%s` is a number with non-numeric example "%s"', $key, $example);
                }
            } elseif ($value === 'choice') {
                $choices = is_array($option['choices'] ?? null) ? $option['choices'] : [];
                if ($default !== '' && ! array_key_exists($default, $choices)) {
                    $problems[] = sprintf('`%s` has default "%s", which is not one of its choices', $key, $default);
                }
                if (! array_key_exists($example, $choices)) {
                    $problems[] = sprintf('`%s` has example "%s", which is not one of its choices', $key, $example);
                } elseif ($example === $default) {
                    $problems[] = sprintf('`%s` is a choice whose example repeats the default "%s"', $key, $default);
                }
            }

            if ($unverified && $default === '' && $value === 'bool' && ! in_array($example, ['Y', 'N'], true)) {
                $problems[] = sprintf('`%s` is a bool with example "%s"; expected Y or N', $key, $example);
            }
        }

        $this->assertSame([], $problems, $this->report('config/client_options.php has examples that do not fit their value:', $problems));
    }

    public function test_examples_name_only_documentation_hosts_and_addresses(): void
    {
        // File names in an example ("icon.svg") are not host names; everything else with a dotted
        // tail is treated as one and must be example.com/.org/.net.
        $fileExtensions = [
            'svg', 'png', 'jpg', 'jpeg', 'gif', 'txt', 'json', 'toml', 'yaml', 'yml', 'xml', 'md',
            'rs', 'dart', 'php', 'pem', 'crt', 'der', 'key', 'sh', 'ps1', 'bat', 'exe', 'msi', 'zip',
        ];

        $problems = [];
        foreach (ClientOptionCatalog::all() as $key => $option) {
            $example = is_string($option['example'] ?? null) ? $option['example'] : '';

            if (preg_match_all('/\b\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b/', $example, $ips) !== 0) {
                foreach ($ips[0] as $ip) {
                    $documentation = false;
                    foreach (self::DOCUMENTATION_PREFIXES as $prefix) {
                        if (str_starts_with($ip, $prefix)) {
                            $documentation = true;
                        }
                    }
                    if (! $documentation) {
                        $problems[] = sprintf('`%s` uses %s; only the RFC 5737 blocks are allowed', $key, $ip);
                    }
                }
            }

            if (preg_match_all('#(?<![/\w.])(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}#i', $example, $hosts) !== 0) {
                foreach ($hosts[0] as $host) {
                    if (in_array(strtolower(substr($host, strrpos($host, '.') + 1)), $fileExtensions, true)) {
                        continue;
                    }

                    $documentation = false;
                    foreach (self::EXAMPLE_HOSTS as $allowed) {
                        if (strtolower($host) === $allowed || str_ends_with(strtolower($host), '.'.$allowed)) {
                            $documentation = true;
                        }
                    }
                    if (! $documentation) {
                        $problems[] = sprintf('`%s` uses the host %s; only example.com/.org/.net are allowed', $key, $host);
                    }
                }
            }
        }

        $this->assertSame([], $problems, $this->report('config/client_options.php has examples that look like real infrastructure:', $problems));
    }

    /**
     * The `source` of every key, re-read from the RustDesk checkout. Skipped unless
     * `RUSTDESK_SOURCE` points at one, so the suite stays runnable without the tree:
     *
     *     RUSTDESK_SOURCE=/rustdesk php artisan test --filter=test_cited_source_lines_read_their_key
     */
    public function test_cited_source_lines_read_their_key(): void
    {
        $root = is_string(env('RUSTDESK_SOURCE')) ? (string) env('RUSTDESK_SOURCE') : '';
        if ($root === '') {
            $this->markTestSkipped('Set RUSTDESK_SOURCE to a RustDesk checkout to re-read the cited source lines.');
        }
        $this->assertDirectoryExists($root, 'RUSTDESK_SOURCE does not point at a directory.');

        $constants = $this->dartAndRustConstants($root);

        $problems = [];
        foreach (ClientOptionCatalog::all() as $key => $option) {
            $source = (string) ($option['source'] ?? '');
            $parts = explode(':', $source);
            if (count($parts) !== 2) {
                $problems[] = sprintf('`%s` has source "%s", which is not path:line', $key, $source);

                continue;
            }

            [$file, $line] = $parts;
            $path = rtrim($root, '/').'/'.$file;
            if (! is_file($path)) {
                $problems[] = sprintf('`%s` cites %s, which is not in the checkout', $key, $file);

                continue;
            }

            $lines = file($path, FILE_IGNORE_NEW_LINES) ?: [];
            // The cited line, or the 15 lines after it: an option is often read a few lines below
            // the call that names it.
            $window = array_slice($lines, max(0, (int) $line - 1), 16);
            $needles = array_merge(
                ['"'.$key.'"', "'".$key."'"],
                $constants[$key] ?? [],
                $this->derivedConstants((string) $key),
            );

            $found = false;
            foreach ($window as $text) {
                foreach ($needles as $needle) {
                    if ($needle !== '' && str_contains($text, $needle)) {
                        $found = true;

                        break 2;
                    }
                }
            }

            if (! $found) {
                $problems[] = sprintf('`%s` cites %s, but neither the key nor a constant for it appears there', $key, $source);
            }
        }

        $this->assertSame([], $problems, $this->report('config/client_options.php cites lines that do not read their key:', $problems));
    }

    /**
     * Every `OPTION_*` (Rust) and `k*` (Dart) constant the checkout declares, by the key it holds.
     *
     * @return array<string, list<string>>
     */
    private function dartAndRustConstants(string $root): array
    {
        $sources = [
            'libs/base/src/config/keys.rs' => '/pub const ([A-Z0-9_]+): &str = "([^"]+)";/',
            'libs/hbb_common/src/config.rs' => '/pub const ([A-Z0-9_]+): &str = "([^"]+)";/',
            // Dart constants use both quote styles and sometimes no type.
            'flutter/lib/consts.dart' => "/const (?:String )?([A-Za-z0-9_]+) = [\"']([^\"']+)[\"'];/",
        ];

        $byKey = [];
        foreach ($sources as $file => $pattern) {
            $path = rtrim($root, '/').'/'.$file;
            if (! is_file($path)) {
                continue;
            }
            foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $text) {
                if (preg_match($pattern, $text, $match) === 1) {
                    $byKey[$match[2]][] = $match[1];
                }
            }
        }

        return $byKey;
    }

    /**
     * The constant names a key would have if the checkout spelled them the usual way. Used when the
     * constant is declared outside the three files above.
     *
     * @return list<string>
     */
    private function derivedConstants(string $key): array
    {
        $parts = preg_split('/[-_]/', $key) ?: [$key];
        $camel = '';
        foreach ($parts as $part) {
            $camel .= ucfirst($part);
        }

        return ['OPTION_'.strtoupper(str_replace('-', '_', $key)), 'kOption'.$camel, 'k'.$camel];
    }

    /**
     * The newest key-history snapshot by file name, so a regenerated
     * key-history-<version>.tsv takes over without editing this test.
     *
     * @return array{file: string, keys: array<string, array{first: string, last: string}>}
     */
    private function keyHistory(): array
    {
        $files = glob(base_path('tests/Fixtures/rustdesk').'/key-history-*.tsv') ?: [];
        $this->assertNotSame([], $files, 'No key history in tests/Fixtures/rustdesk; run scripts/rustdesk-key-history.sh.');

        $newest = '';
        $version = '';
        foreach ($files as $file) {
            $candidate = substr(basename($file), strlen('key-history-'), -strlen('.tsv'));
            if ($newest === '' || version_compare($candidate, $version, '>')) {
                $newest = $file;
                $version = $candidate;
            }
        }

        $keys = [];
        foreach (file($newest, FILE_IGNORE_NEW_LINES) ?: [] as $number => $line) {
            if ($line === '' || str_starts_with($line, '# ')) {
                continue;
            }

            $parts = explode("\t", $line);
            $this->assertCount(3, $parts, sprintf('Malformed line %d in %s: %s', $number + 1, basename($newest), $line));
            $keys[$parts[0]] = ['first' => $parts[1], 'last' => $parts[2]];
        }

        $this->assertNotSame([], $keys, basename($newest).' lists no key.');

        return ['file' => basename($newest), 'keys' => $keys];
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
