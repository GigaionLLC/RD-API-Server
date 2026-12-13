<?php

namespace App\Services;

use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use InvalidArgumentException;

/**
 * Generates a RustDesk client "server config" so admins can pre-configure clients without
 * hand-editing each one. The same encoding is accepted by every client import path:
 *   - desktop "Import Server Config" (paste) and `rustdesk --config <string>`,
 *   - the renamed Windows installer (`rustdesk-licensed-<payload>.exe`),
 *   - the mobile QR scanner (payload prefixed `config=`).
 *
 * Encoding (mirrors the client's ServerConfig.encode / custom_server.rs):
 *   reverse( url-safe-base64-no-pad( json{host,relay,api,key} ) )
 * The client reverses, base64-decodes (padding-tolerant) and JSON-parses it — no signing
 * needed, since the plain-JSON branch is accepted before signature verification.
 */
class ClientConfigService
{
    public const UNLOCK_PIN_MIN_LENGTH = 4;

    public const UNLOCK_PIN_MAX_LENGTH = 128;

    /**
     * The prefix a renamed installer carries before its encoded config (`custom_server.rs:94-98`
     * rewrites it back to the `--` separator the parser splits on).
     */
    public const INSTALLER_PREFIX = 'rustdesk-licensed-';

    /** The longest file name ext4 and NTFS both accept, in bytes/chars (the name is ASCII). */
    public const FILENAME_MAX_LENGTH = 255;

    /**
     * Strategy option keys that redirect a client to other infrastructure (rendezvous, relay,
     * API server, server key), route it through a proxy with credentials, or make the root
     * service read the framebuffer directly (`allow-drm-capture`). Whoever sets them controls
     * every later policy push to the device, so only unrestricted administrators may add, change
     * or remove them; delegated administrators keep whatever value is stored.
     *
     * @var list<string>
     */
    public const FULL_ADMIN_ONLY_OPTION_KEYS = [
        'custom-rendezvous-server',
        'relay-server',
        'api-server',
        'key',
        'allow-drm-capture',
        'proxy-url',
        'proxy-username',
        'proxy-password',
    ];

    /**
     * Option keys a RustDesk 1.5.3+ client strips out of a heartbeat strategy push
     * (`BLOCKED_CONFIG_OPTIONS`, `src/hbbs_http/sync.rs:297-342` at rustdesk a0c0963c — added by
     * #16696, extended by #17130). The value is the first client version that ignores the key
     * when a server pushes it.
     *
     * None of these are removed from the catalog or from stored strategies: clients older than
     * that version still apply them, and an install-time `rustdesk --option <key> <value>` (or the
     * config string) still sets them. The editor and the Strategy API warn instead of pretending
     * the push works.
     *
     * @var array<string, string>
     */
    public const STRATEGY_IGNORED_SINCE = [
        // Server endpoints and trust.
        'custom-rendezvous-server' => '1.5.3',
        'rendezvous-servers' => '1.5.3',
        'api-server' => '1.5.3',
        'relay-server' => '1.5.3',
        'key' => '1.5.3',
        'ice-servers' => '1.5.3',
        // Transport security.
        'allow-insecure-tls-fallback' => '1.5.3',
        'allow-websocket' => '1.5.3',
        'websocket-port' => '1.5.3',
        // Authentication and credentials.
        '2fa' => '1.5.3',
        'bot' => '1.5.3',
        'preset-address-book-password' => '1.5.3',
        'enable-trusted-devices' => '1.5.3',
        'trusted-device-expiration-days' => '1.5.3',
        // Deployment and address-book metadata.
        'preset-address-book-name' => '1.5.3',
        'preset-address-book-tag' => '1.5.3',
        'preset-address-book-alias' => '1.5.3',
        'preset-address-book-note' => '1.5.3',
        'preset-device-name' => '1.5.3',
        'preset-device-username' => '1.5.3',
        'preset-note' => '1.5.3',
        // Recording location and service state.
        'windows-service-video-save-directory' => '1.5.3',
        'stop-service' => '1.5.3',
        'reg_recovery' => '1.5.3',
    ];

    /**
     * The command that reaches the service's `Config2.options` on an installed client
     * (`rustdesk --option <key> <value>`), per OS, and the shell whose quoting rules its
     * arguments follow. installScript() and the Client Config builder both read it, so the two
     * outputs cannot drift.
     *
     * @var array<string, array{command: string, shell: 'posix'|'powershell'}>
     */
    public const CLI_INVOCATIONS = [
        'Linux' => ['command' => 'sudo rustdesk', 'shell' => 'posix'],
        'macOS' => ['command' => 'sudo /Applications/RustDesk.app/Contents/MacOS/rustdesk', 'shell' => 'posix'],
        // Generate PowerShell rather than cmd.exe syntax. PowerShell single-quoted
        // arguments do not expand %, !, $, subexpressions, or backticks.
        'Windows' => ['command' => '& "$env:ProgramFiles\\RustDesk\\rustdesk.exe"', 'shell' => 'powershell'],
    ];

    /**
     * The reversed url-safe-base64 config string (no padding).
     */
    public function configString(string $host, string $relay, string $api, string $key): string
    {
        return $this->encodeConfig([
            'host' => trim($host),
            'relay' => trim($relay),
            'api' => trim($api),
            'key' => trim($key),
        ]);
    }

    /**
     * The payload the mobile QR scanner expects (it requires a leading "config=").
     */
    public function qrPayload(string $host, string $relay, string $api, string $key): string
    {
        return 'config='.$this->configString($host, $relay, $api, $key);
    }

    /**
     * The Windows renamed-installer filename: `rustdesk-licensed-<payload>.exe`, where the
     * payload is the same reversed url-safe-base64 JSON the config string uses.
     *
     * The client has two filename formats (`custom_server.rs::get_custom_server_from_string` at
     * every tag 1.4.9-1.5.5):
     *   1. `host=...,key=...,api=...,relay=...` — comma-separated parts, values taken verbatim;
     *   2. `-licensed-<reversed base64url json>` — the encoded config string, split on `--`.
     * Format 1 cannot carry anything Windows forbids in a file name: a base64 key may contain
     * `/`, and an API URL always contains `:` and `/`. It cannot be worked around either — the
     * client uses `lic.api` verbatim and adds no scheme (`get_api_server_`, `common.rs:1296`), so
     * a bare `api=host:21114` would only produce a URL the HTTP client rejects. Format 2 is pure
     * `[A-Za-z0-9_-]`, so it carries host, relay, API server and key unchanged on 1.4.9+.
     *
     * Format 2 has one trap: before splitting on `--`, the client rewrites `-licensed-` to `--`
     * (`custom_server.rs:94-98`), so a payload that contains `--`, starts with `-`, or ends in
     * `exe` (Windows' duplicate-download handling strips a trailing `.exe.exe`) would be cut in
     * the wrong place and silently ignored. installerPayload() shifts the base64 alignment with
     * JSON's own leading whitespace until the payload is clean.
     *
     * @throws InvalidArgumentException when no clean payload could be built (unreachable in
     *                                  practice; see installerPayload())
     */
    public function installerFilename(string $host, string $relay, string $api, string $key): string
    {
        return self::INSTALLER_PREFIX.$this->installerPayload($host, $relay, $api, $key).'.exe';
    }

    /**
     * Reasons the renamed installer cannot carry this configuration, keyed by field. An empty
     * array means the generated filename is usable.
     *
     * The encoded format has no forbidden characters at all, so only two things can stop it: no
     * ID server (the client needs `host` to connect to anything) and a name longer than a
     * filesystem accepts.
     *
     * @return array<string, string>
     */
    public function installerFilenameProblems(string $host, string $relay, string $api, string $key): array
    {
        if (trim($host) === '') {
            return ['host' => 'An ID/rendezvous server host is required for a renamed installer.'];
        }

        try {
            $name = $this->installerFilename($host, $relay, $api, $key);
        } catch (InvalidArgumentException $exception) {
            return ['name' => $exception->getMessage()];
        }

        if (strlen($name) > self::FILENAME_MAX_LENGTH) {
            return ['name' => 'The encoded file name would be '.strlen($name).' characters, but a file name may '
                .'hold at most '.self::FILENAME_MAX_LENGTH.'. Shorten the API server or relay value, or use the '
                .'config string instead.'];
        }

        return [];
    }

    /**
     * The encoded config as the client's filename parser reads it: everything after the prefix
     * and before `.exe`.
     *
     * @throws InvalidArgumentException
     */
    private function installerPayload(string $host, string $relay, string $api, string $key): string
    {
        // An empty optional value is left out entirely: CustomServer defaults every field, and
        // the client only overrides the ones that are non-empty.
        $config = ['host' => trim($host)];
        foreach (['relay' => $relay, 'api' => $api, 'key' => $key] as $field => $value) {
            if (trim($value) !== '') {
                $config[$field] = trim($value);
            }
        }

        $json = (string) json_encode($config, JSON_UNESCAPED_SLASHES);

        // Each extra leading space is JSON whitespace the client's serde parser skips, and it
        // shifts the 3-byte grouping base64 works on, so every attempt is a different string. A
        // real configuration's payload is ~200 characters, which has a ~4% chance of containing
        // `--`; 64 independent attempts leave that at about 10^-88.
        for ($padding = 0; $padding <= 64; $padding++) {
            $payload = $this->encodeConfigJson(str_repeat(' ', $padding).$json);
            if ($this->isParseableInstallerPayload($payload)) {
                return $payload;
            }
        }

        throw new InvalidArgumentException('The encoded installer name could not be built without a character '
            .'sequence the client misparses. Use the config string or the --config command instead.');
    }

    /**
     * Whether the client's `-licensed-` branch hands this payload to the base64 decoder unchanged.
     */
    private function isParseableInstallerPayload(string $payload): bool
    {
        return $payload !== ''
            && ! str_starts_with($payload, '-')
            && ! str_contains($payload, '--')
            && ! str_ends_with(strtolower($payload), 'exe');
    }

    /**
     * @param  array<string, string>  $config
     */
    private function encodeConfig(array $config): string
    {
        return $this->encodeConfigJson((string) json_encode($config, JSON_UNESCAPED_SLASHES));
    }

    /**
     * reverse( url-safe-base64-no-pad( json ) ), exactly what the client reverses back.
     */
    private function encodeConfigJson(string $json): string
    {
        $b64 = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        return strrev($b64);
    }

    /**
     * Inline SVG QR code for arbitrary data (no GD required).
     */
    public function qrSvg(string $data): string
    {
        return (new SvgWriter)->write(new QrCode($data))->getString();
    }

    /**
     * Build a per-OS deploy-time install script that applies a strategy's options via the
     * client CLI (`rustdesk --option <key> <value>`), optionally prefixed with
     * `--set-unlock-pin`. This is the install-time equivalent of the heartbeat strategy push,
     * for baking defaults into an installer/MDM script.
     *
     * @param  array<string, mixed>  $options  config_options map (key => value), empty values skipped
     * @return array<string, string> OS label => newline-joined command block
     */
    public function installScript(array $options, string $unlockPin = ''): array
    {
        if ($unlockPin !== '' && ! self::isValidUnlockPin($unlockPin)) {
            throw new InvalidArgumentException('The unlock PIN contains unsupported characters or has an invalid length.');
        }

        $normalizedOptions = [];
        foreach ($options as $key => $value) {
            $key = (string) $key;
            $value = (string) $value;

            if (! self::isValidOptionKey($key)) {
                throw new InvalidArgumentException('A strategy option key contains unsupported characters.');
            }
            if (self::containsControlCharacters($value)) {
                throw new InvalidArgumentException('A strategy option value contains unsupported control characters.');
            }
            if ($value !== '') {
                $normalizedOptions[$key] = $value;
            }
        }

        $scripts = [];
        foreach (self::CLI_INVOCATIONS as $os => $binary) {
            $quote = $binary['shell'] === 'powershell'
                ? self::quotePowerShellArgument(...)
                : self::quotePosixArgument(...);
            $lines = [];
            if ($unlockPin !== '') {
                $lines[] = $binary['command'].' --set-unlock-pin '.$quote($unlockPin);
            }
            foreach ($normalizedOptions as $key => $value) {
                $lines[] = $binary['command'].' --option '.$quote($key).' '.$quote($value);
            }
            $scripts[$os] = implode("\n", $lines);
        }

        return $scripts;
    }

    /**
     * Strategy option names become command-line arguments in deployment output. Keep the
     * accepted syntax aligned with RustDesk's hyphenated option vocabulary while excluding
     * whitespace, shell metacharacters, quotes, and control characters.
     */
    public static function isValidOptionKey(string $key): bool
    {
        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,254}\z/D', $key) === 1;
    }

    /**
     * RustDesk requires 4-128 characters. The generator intentionally accepts only an
     * unreserved, portable subset so a PIN stays safe across POSIX shells and PowerShell.
     */
    public static function isValidUnlockPin(string $pin): bool
    {
        // The allow-list below is ASCII-only, so byte length and character length match.
        $length = strlen($pin);

        return $length >= self::UNLOCK_PIN_MIN_LENGTH
            && $length <= self::UNLOCK_PIN_MAX_LENGTH
            && preg_match('/\A[A-Za-z0-9._~-]+\z/D', $pin) === 1;
    }

    /**
     * Full-admin-only option keys whose presence or value differs between two option maps.
     * Keys are compared case-insensitively so a case variant cannot slip past the check.
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @return list<string>
     */
    public static function changedFullAdminOnlyKeys(array $before, array $after): array
    {
        $protected = static function (array $options): array {
            $result = [];
            foreach ($options as $key => $value) {
                $normalized = strtolower(trim((string) $key));
                if (in_array($normalized, self::FULL_ADMIN_ONLY_OPTION_KEYS, true)) {
                    $result[$normalized] = (string) $value;
                }
            }

            return $result;
        };

        $old = $protected($before);
        $new = $protected($after);
        $changed = [];
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $key) {
            if (($old[$key] ?? null) !== ($new[$key] ?? null)) {
                $changed[] = $key;
            }
        }

        sort($changed);

        return $changed;
    }

    public static function containsControlCharacters(string $value): bool
    {
        return preg_match('/[\x00-\x1F\x7F]/', $value) === 1;
    }

    /**
     * One-line warning for the option keys in $keys that a 1.5.3+ client ignores when a server
     * pushes them. Null when nothing in $keys is affected.
     *
     * @param  array<array-key, mixed>  $keys
     */
    public static function strategyIgnoredWarning(array $keys): ?string
    {
        $ignored = [];
        foreach ($keys as $key) {
            $key = (string) $key;
            if (isset(self::STRATEGY_IGNORED_SINCE[$key])) {
                $ignored[$key] = true;
            }
        }

        if ($ignored === []) {
            return null;
        }

        $list = array_keys($ignored);
        sort($list);

        return 'RustDesk '.self::STRATEGY_IGNORED_SINCE[$list[0]].'+ ignores '
            .implode(', ', $list)
            .' when pushed by a server; set '
            .(count($list) === 1 ? 'it' : 'them')
            .' at install time with --option or the config string.';
    }

    /**
     * One-line warning for the free-form custom rows in $keys that name a key the editor also
     * offers as a built-in control (or that repeat a posted control). The custom value still
     * wins — a value an administrator stored always wins — so this only says which of the two
     * places took precedence. Null when no row duplicates a control.
     *
     * @param  array<array-key, mixed>  $keys
     */
    public static function customOverridesBuiltInWarning(array $keys): ?string
    {
        $duplicates = [];
        foreach ($keys as $key) {
            $key = (string) $key;
            if ($key !== '' && ! in_array($key, $duplicates, true)) {
                $duplicates[] = $key;
            }
        }

        if ($duplicates === []) {
            return null;
        }

        $list = '`'.implode('`, `', $duplicates).'`';

        return count($duplicates) === 1
            ? $list.' is also a built-in control; your custom value was saved and takes precedence.'
            : $list.' are also built-in controls; your custom values were saved and take precedence.';
    }

    /**
     * Single-quote a value for a POSIX shell. Single quotes cannot contain a single quote, so an
     * embedded one is closed, escaped and reopened ('\''). Nothing inside is expanded: no $,
     * backtick, %, !, or backslash.
     */
    public static function quotePosixArgument(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }

    /**
     * Single-quote a value for PowerShell. Everything is literal except a single quote, which is
     * doubled — no $expansion, no backtick escape, no subexpression.
     */
    public static function quotePowerShellArgument(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }
}
