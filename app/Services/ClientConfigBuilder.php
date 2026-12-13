<?php

namespace App\Services;

use App\Support\ClientOptionCatalog;
use InvalidArgumentException;

/**
 * The Client Config builder's generator: catalog keys and values in, the commands and file edits
 * a RustDesk user can apply by hand out — per operating system, grouped by the config layer each
 * key lives in (docs/modernization/18-client-option-apply-routes.md).
 *
 * Pure: no database, no request, no logging. Every value goes through the same quoting helpers
 * `ClientConfigService::installScript()` uses, or through the TOML basic-string escaper, and
 * every key is checked against the catalog and `ClientConfigService::isValidOptionKey()` again
 * before a character of it is rendered.
 *
 * The per-user blocks are not hand-written here: they are the tested scripts in
 * `resources/client-config/`, with only the file name, the path, the `key = "value"` lines and
 * the key-removal list substituted.
 */
final class ClientConfigBuilder
{
    /** Operating systems, in the order the page shows them. */
    public const OPERATING_SYSTEMS = [
        'windows' => 'Windows',
        'linux' => 'Linux',
        'macos' => 'macOS',
    ];

    /** Shown whenever the generated output carries a value the catalog marks as a secret. */
    public const SECRET_WARNING = 'Contains a secret value: do not paste this into tickets or chat.';

    /** The value cell of a secret-bearing key: never the value itself, only that it is there. */
    public const MASKED_SET = '••••• (set)';

    /** The value cell of a secret-bearing key that is absent, or that the output removes. */
    public const MASKED_UNSET = '(not set)';

    /** The value cell of a key the pasted file does not carry at all. */
    public const ABSENT_VALUE = '—';

    /** The value cell of a non-secret key that is present with an empty value. */
    public const EMPTY_VALUE = '(empty)';

    /** What the builder would do to one key of the pasted file. */
    public const CHANGE_ADD = 'add';

    public const CHANGE_CHANGE = 'change';

    public const CHANGE_REMOVE = 'remove';

    public const CHANGE_UNCHANGED = 'unchanged';

    public const CHANGE_NOT_SET = 'not set';

    /** Tier => the per-user file its keys belong in (the only two files a builder may edit). */
    public const TOML_FILES = [
        'local' => 'RustDesk_local.toml',
        'display' => 'RustDesk_default.toml',
    ];

    /**
     * Tier => the file (or the client build) its keys live in, for the keys of a pasted file that
     * a comparison must send somewhere else (doc 18 §1).
     *
     * @var array<string, string>
     */
    private const TIER_FILES = [
        'settings' => 'RustDesk2.toml',
        'local' => 'RustDesk_local.toml',
        'display' => 'RustDesk_default.toml',
        'builtin' => 'a custom-built client',
        'other' => 'no RustDesk 1.5.5 key list',
    ];

    /**
     * The file each block writes, per OS (docs/modernization/18-client-option-apply-routes.md §3).
     *
     * @var array<string, array<string, string>>
     */
    private const CONFIG_PATHS = [
        'windows' => [
            'settings' => 'C:\Windows\ServiceProfiles\LocalService\AppData\Roaming\RustDesk\config\RustDesk2.toml',
            'local' => '%APPDATA%\RustDesk\config\RustDesk_local.toml',
            'display' => '%APPDATA%\RustDesk\config\RustDesk_default.toml',
        ],
        'linux' => [
            'settings' => '/root/.config/rustdesk/RustDesk2.toml',
            'local' => '${XDG_CONFIG_HOME:-$HOME/.config}/rustdesk/RustDesk_local.toml',
            'display' => '${XDG_CONFIG_HOME:-$HOME/.config}/rustdesk/RustDesk_default.toml',
        ],
        'macos' => [
            'settings' => '/var/root/Library/Preferences/com.carriez.RustDesk/RustDesk2.toml',
            'local' => '$HOME/Library/Preferences/com.carriez.RustDesk/RustDesk_local.toml',
            'display' => '$HOME/Library/Preferences/com.carriez.RustDesk/RustDesk_default.toml',
        ],
    ];

    /** Above both per-user blocks: the client holds these files in memory and rewrites them. */
    private const TOML_INTRO = 'Quit RustDesk (all windows and the tray icon), run this as the user who uses RustDesk — not as administrator/root — then start RustDesk again. A backup %s.bak-<time> is made first.';

    private const SETTINGS_INTRO = 'Run each line once, as administrator or root, on a device that already has RustDesk installed. It writes the service\'s Config2 options (RustDesk2.toml), the same layer a strategy push writes. An empty value removes the key, so the client falls back to its own default.';

    private const SETTINGS_TITLE = 'Device settings — run as administrator or root on an installed client';

    /**
     * The commands and file edits for one selection, keyed by OS (`windows`, `linux`, `macos`).
     *
     * Blocks are omitted when their tier has no value, so a selection that only touches
     * RustDesk_local.toml never carries a `--option` line and vice versa.
     *
     * @param  array<string, string>  $values  catalog key => value; '' removes the key so the client falls back to its default
     * @param  bool  $hasSensitive  whether a non-empty secret-bearing value is in $values
     * @return array<string, array{
     *     label: string,
     *     paths: list<string>,
     *     secret_warning: string|null,
     *     blocks: list<array{tier: string, title: string, intro: string, body: string, notes: list<string>}>
     * }>
     *
     * @throws InvalidArgumentException when a key is not in the catalog, has no route on an installed client, or a value carries control characters
     */
    public function build(array $values, bool $hasSensitive): array
    {
        $buckets = $this->groupByTier($values);

        $result = [];
        foreach (self::OPERATING_SYSTEMS as $os => $label) {
            $blocks = [];

            $settings = $this->settingsBlock($buckets['settings'], $os);
            if ($settings !== null) {
                $blocks[] = $settings;
            }

            foreach (self::TOML_FILES as $tier => $fileName) {
                $block = $this->tomlBlock($buckets[$tier], $os, $tier, $fileName);
                if ($block !== null) {
                    $blocks[] = $block;
                }
            }

            $paths = [];
            foreach ($blocks as $block) {
                $paths[] = $block['file'].' — '.self::CONFIG_PATHS[$os][$block['tier']];
            }

            $result[$os] = [
                'label' => $label,
                'paths' => $paths,
                'secret_warning' => $hasSensitive ? self::SECRET_WARNING : null,
                'blocks' => array_map(static function (array $block): array {
                    unset($block['file']);

                    return $block;
                }, $blocks),
            ];
        }

        return $result;
    }

    /**
     * What the generated output would change in one file the administrator pasted: one row per
     * selected key that lives in that file's tier, then the pasted keys that belong to another
     * tier or to no catalog entry at all.
     *
     * Nothing the administrator did not select is reported, and a secret-bearing value is only
     * ever described as set or not set — never as the characters the file holds.
     *
     * @param  array<string, string>  $values  the validated selection, catalog key => value
     * @param  array<string, string>  $current  the pasted `[options]` table, catalog key => value
     * @return array{
     *     tier: string,
     *     file: string,
     *     rows: list<array{key: string, label: string, sensitive: bool, current: string, new: string, change: string}>,
     *     unknown: list<string>,
     *     unknown_hidden: int,
     *     foreign: list<array{key: string, file: string}>,
     *     unparsed: int
     * }
     *
     * @throws InvalidArgumentException when the tier is not one a client config file holds
     */
    public function compare(array $values, string $tier, array $current, int $unparsed): array
    {
        $file = in_array($tier, ['settings', 'local', 'display'], true) ? self::TIER_FILES[$tier] : null;
        if ($file === null) {
            throw new InvalidArgumentException('Only RustDesk2.toml, RustDesk_local.toml and RustDesk_default.toml can be compared.');
        }

        $rows = [];
        $keys = array_map(static fn (int|string $key): string => (string) $key, array_keys($values));
        sort($keys, SORT_STRING);

        foreach ($keys as $key) {
            $option = ClientOptionCatalog::get($key);
            if ($option === null || (string) ($option['tier'] ?? '') !== $tier) {
                continue;
            }

            $sensitive = (bool) ($option['sensitive'] ?? false);
            $new = (string) $values[$key];
            $present = array_key_exists($key, $current);
            $currentValue = $present ? (string) $current[$key] : null;

            $rows[] = [
                'key' => $key,
                'label' => (string) ($option['label'] ?? $key),
                'sensitive' => $sensitive,
                'current' => self::cell($currentValue, $sensitive),
                'new' => self::cell($new, $sensitive),
                'change' => self::change($present, $currentValue, $new),
            ];
        }

        $unknown = [];
        $unknownHidden = 0;
        $foreign = [];

        foreach ($current as $key => $value) {
            $key = (string) $key;
            $option = ClientOptionCatalog::get($key);

            if ($option === null) {
                // A name is shown only when it is a shape an option key could have; anything
                // else is counted, so a pasted line can never become page text.
                if (ClientConfigService::isValidOptionKey($key)) {
                    $unknown[$key] = true;
                } else {
                    $unknownHidden++;
                }

                continue;
            }

            $other = (string) ($option['tier'] ?? '');
            if ($other !== $tier) {
                $foreign[$key] = ['key' => $key, 'file' => self::TIER_FILES[$other] ?? self::TIER_FILES['other']];
            }
        }

        $unknownKeys = array_keys($unknown);
        sort($unknownKeys, SORT_STRING);
        ksort($foreign, SORT_STRING);

        return [
            'tier' => $tier,
            'file' => $file,
            'rows' => $rows,
            'unknown' => $unknownKeys,
            'unknown_hidden' => $unknownHidden,
            'foreign' => array_values($foreign),
            'unparsed' => $unparsed,
        ];
    }

    /**
     * How one selected key changes: absent-and-removed is "not set", absent-and-set is "add",
     * present-and-removed is "remove", and a present key is either "unchanged" or a "change".
     */
    private static function change(bool $present, ?string $current, string $new): string
    {
        if ($new === '') {
            return $present ? self::CHANGE_REMOVE : self::CHANGE_NOT_SET;
        }
        if (! $present) {
            return self::CHANGE_ADD;
        }

        return $current === $new ? self::CHANGE_UNCHANGED : self::CHANGE_CHANGE;
    }

    /**
     * One cell of the diff table: the value for a normal key, and set/not set for a secret one.
     */
    private static function cell(?string $value, bool $sensitive): string
    {
        if ($sensitive) {
            return $value === null || $value === '' ? self::MASKED_UNSET : self::MASKED_SET;
        }
        if ($value === null) {
            return self::ABSENT_VALUE;
        }

        return $value === '' ? self::EMPTY_VALUE : $value;
    }

    /**
     * Split the selection into the three tiers that can actually be applied, in key order, and
     * refuse everything else. A built-in or "other" key has no route on an installed client, so
     * there is nothing to emit for it; a key outside the catalog could reach a command line.
     *
     * @param  array<string, string>  $values
     * @return array{settings: array<string, string>, local: array<string, string>, display: array<string, string>}
     */
    private function groupByTier(array $values): array
    {
        $buckets = ['settings' => [], 'local' => [], 'display' => []];
        $keys = array_map(static fn (int|string $key): string => (string) $key, array_keys($values));
        sort($keys, SORT_STRING);

        foreach ($keys as $key) {
            $value = (string) $values[$key];
            $option = ClientOptionCatalog::get($key);

            if ($option === null || ! ClientConfigService::isValidOptionKey($key)) {
                throw new InvalidArgumentException('The client option catalog does not define a builder output for this key.');
            }
            if (ClientConfigService::containsControlCharacters($value)) {
                throw new InvalidArgumentException('A client option value contains unsupported control characters.');
            }

            $tier = (string) ($option['tier'] ?? '');
            if (! array_key_exists($tier, $buckets)) {
                throw new InvalidArgumentException('No command and no config file can set this client option, so there is nothing to emit for it.');
            }

            $buckets[$tier][$key] = $value;
        }

        return $buckets;
    }

    /**
     * One `rustdesk --option <key> <value>` line per settings-tier key, with the per-OS binary and
     * the quoting rules of that shell. An empty value is emitted as `''`, which removes the key.
     *
     * @param  array<string, string>  $values
     * @return array{tier: string, title: string, intro: string, body: string, notes: list<string>, file: string}|null
     */
    private function settingsBlock(array $values, string $os): ?array
    {
        if ($values === []) {
            return null;
        }

        $binary = ClientConfigService::CLI_INVOCATIONS[self::OPERATING_SYSTEMS[$os]];
        $quote = $binary['shell'] === 'powershell'
            ? ClientConfigService::quotePowerShellArgument(...)
            : ClientConfigService::quotePosixArgument(...);

        $lines = [];
        foreach ($values as $key => $value) {
            $lines[] = $binary['command'].' --option '.$quote($key).' '.$quote($value);
        }

        $notes = [];

        // Which of these a strategy could push instead, so an operator does not paste commands
        // for what the server already reaches on its own.
        $pushable = array_values(array_filter(
            array_keys($values),
            static fn (string $key): bool => in_array(ClientOptionCatalog::ROUTE_STRATEGY, ClientOptionCatalog::routes($key), true),
        ));
        if ($pushable !== []) {
            $notes[] = 'A strategy can push '.implode(', ', $pushable).' to these devices instead, which is usually easier than running this command.';
        }

        // Deny-listed keys are dropped from a 1.5.3+ push, so this line has to be run.
        $warning = ClientConfigService::strategyIgnoredWarning(array_keys($values));
        if ($warning !== null) {
            $notes[] = $warning;
        }

        return [
            'tier' => 'settings',
            'title' => self::SETTINGS_TITLE,
            'intro' => self::SETTINGS_INTRO,
            'body' => implode("\n", $lines),
            'notes' => $notes,
            'file' => 'RustDesk2.toml',
        ];
    }

    /**
     * The per-user `RustDesk_local.toml` / `RustDesk_default.toml` merge script for one OS: the
     * tested template with the file name, the per-OS path, the `key = "value"` lines and the
     * removals substituted in.
     *
     * @param  array<string, string>  $values
     * @return array{tier: string, title: string, intro: string, body: string, notes: list<string>, file: string}|null
     */
    private function tomlBlock(array $values, string $os, string $tier, string $fileName): ?array
    {
        if ($values === []) {
            return null;
        }

        $addLines = [];
        $removeKeys = [];
        foreach ($values as $key => $value) {
            if ($value === '') {
                $removeKeys[] = $key;

                continue;
            }
            $addLines[] = self::tomlKey($key).' = "'.self::tomlString($value).'"';
        }

        $replacements = [
            '@@FILE_NAME@@' => $fileName,
            '@@ADD_LINES@@' => implode("\n", $addLines),
        ];

        if ($os === 'windows') {
            $template = $this->template('merge-windows.ps1.tmpl');
            // Single-quoted PowerShell strings: keys are allow-listed, so no quote can occur.
            $replacements['@@REMOVE_KEYS_PS@@'] = implode(',', array_map(
                static fn (string $key): string => "'".$key."'",
                $removeKeys,
            ));
        } else {
            $template = $this->template('merge-posix.sh.tmpl');
            $replacements['@@FILE_EXPR@@'] = $this->posixFileExpression($os, $fileName);
            $replacements['@@REMOVE_KEYS@@'] = "'".implode(' ', $removeKeys)."'";
        }

        $notes = [];
        if ($tier === 'display') {
            $notes[] = 'These are defaults for new sessions: a peer that already stored its own peers/<id>.toml keeps that value.';
        }

        return [
            'tier' => $tier,
            'title' => 'This user\'s '.$fileName,
            'intro' => sprintf(self::TOML_INTRO, $fileName),
            'body' => strtr($template, $replacements),
            'notes' => $notes,
            'file' => $fileName,
        ];
    }

    /**
     * The POSIX path to one per-user file, double-quoted exactly as doc 18 §3 spells it so the
     * shell expands `$HOME` / `${XDG_CONFIG_HOME:-…}` and nothing else.
     */
    private function posixFileExpression(string $os, string $fileName): string
    {
        return $os === 'macos'
            ? '"$HOME/Library/Preferences/com.carriez.RustDesk/'.$fileName.'"'
            : '"${XDG_CONFIG_HOME:-$HOME/.config}/rustdesk/'.$fileName.'"';
    }

    /**
     * One of the tested merge scripts, verbatim.
     */
    private function template(string $name): string
    {
        $path = resource_path('client-config/'.$name);
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new InvalidArgumentException('The client config merge script template is missing.');
        }

        return $contents;
    }

    /**
     * A TOML key. Catalog keys are bare-key safe; anything else (a period, should the catalog
     * ever gain one) would change meaning as a bare key, so it is quoted instead.
     */
    private static function tomlKey(string $key): string
    {
        return preg_match('/\A[A-Za-z0-9_-]+\z/D', $key) === 1 ? $key : '"'.self::tomlString($key).'"';
    }

    /**
     * A TOML basic string body. Control characters are rejected before rendering, so only the
     * backslash and the double quote need escaping.
     */
    private static function tomlString(string $value): string
    {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    }
}
