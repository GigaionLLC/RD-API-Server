<?php

namespace App\Services;

use App\Support\ClientCompatibility;

/**
 * Everything a person needs to install RustDesk and point it at this server, assembled once so
 * the signed-in page (`/me/install`) and the public share page (`/s/<token>`) cannot drift.
 *
 * The content is deliberately the same for everybody: this server's four connection values, the
 * official download link, and the exact client steps. It carries no administrator data — no
 * usernames, no device or user lists, no counts, no other links — because the share page hands it
 * to people who have no account here.
 *
 * The values themselves come from the same helpers the admin console uses: the four connection
 * values from `ServerConnectionDefaults`, the config string and QR payload from
 * `ClientConfigService`, and the per-OS command from that class's own CLI table and quoting
 * rules.
 *
 * The client steps are read off the RustDesk client itself (1.5.x): the desktop dialog lives under
 * **Settings → Network → ID/Relay Server**, where the paste button is called *Import server
 * config*; the mobile app has the same dialog under **Settings → ID/Relay Server** and imports a
 * QR code from the scanner in its settings header. A QR payload is the config string with a
 * `config=` prefix, which is exactly what `ClientConfigService::qrPayload()` produces.
 */
final class InstallGuideService
{
    /**
     * The operating systems a visitor can pick, in tab order, and the label the page uses.
     *
     * @var array<string, string>
     */
    public const OPERATING_SYSTEMS = [
        'windows' => 'Windows',
        'macos' => 'macOS',
        'linux' => 'Linux',
        'android' => 'Android',
        'ios' => 'iOS',
    ];

    /** Systems whose only import path is the QR scanner. */
    public const MOBILE_SYSTEMS = ['android', 'ios'];

    /** Shown when the user agent names nothing this page recognises. */
    public const DEFAULT_SYSTEM = 'windows';

    /**
     * The per-OS key in `ClientConfigService::CLI_INVOCATIONS` for a system, and the shell its
     * arguments are quoted for. Mobile systems have no command line.
     *
     * @var array<string, array{invocation: string, shell: 'PowerShell'|'sh'}>
     */
    private const CLI_SYSTEMS = [
        'windows' => ['invocation' => 'Windows', 'shell' => 'PowerShell'],
        'macos' => ['invocation' => 'macOS', 'shell' => 'sh'],
        'linux' => ['invocation' => 'Linux', 'shell' => 'sh'],
    ];

    public function __construct(private readonly ClientConfigService $config) {}

    /**
     * The operating system a user agent names, or the default when it names none.
     *
     * The order of the checks is the whole trick: an Android browser also says "Linux", an iPad
     * says "Macintosh", and ChromeOS says "Linux" too. The most specific token therefore wins.
     */
    public function detectOperatingSystem(?string $userAgent): string
    {
        $userAgent = (string) $userAgent;

        $patterns = [
            'android' => '/android/i',
            'ios' => '/iphone|ipad|ipod/i',
            'windows' => '/windows/i',
            'macos' => '/macintosh|mac os x/i',
            'linux' => '/linux|x11|cros/i',
        ];

        foreach ($patterns as $system => $pattern) {
            if (preg_match($pattern, $userAgent) === 1) {
                return $system;
            }
        }

        return self::DEFAULT_SYSTEM;
    }

    /**
     * The whole guide, with one system selected.
     *
     * @param  array{host: string, relay: string, api: string, key: string}  $server  ServerConnectionDefaults::for()
     * @param  string|null  $operatingSystem  a key of OPERATING_SYSTEMS, or null to detect one
     * @param  string|null  $userAgent  the visitor's user agent, used when no system was requested
     * @return array{
     *     server: array{host: string, relay: string, api: string, key: string},
     *     configured: bool,
     *     missing: list<string>,
     *     config_string: string,
     *     qr_svg: string|null,
     *     commands: array<string, array{label: string, shell: string, command: string}>,
     *     download: array{version: string, url: string, releases_url: string},
     *     systems: list<array{key: string, label: string, mobile: bool, selected: bool}>,
     *     selected: string,
     *     selected_label: string,
     *     selected_mobile: bool,
     *     menu_path: string,
     *     qr_hint: string,
     *     explanations: list<array{key: string, label: string, value: string, explanation: string}>
     * }
     */
    public function guide(array $server, ?string $operatingSystem = null, ?string $userAgent = null): array
    {
        $host = trim($server['host']);
        $relay = trim($server['relay']);
        $api = trim($server['api']);
        $key = trim($server['key']);

        $selected = is_string($operatingSystem) && array_key_exists($operatingSystem, self::OPERATING_SYSTEMS)
            ? $operatingSystem
            : $this->detectOperatingSystem($userAgent);

        $mobile = in_array($selected, self::MOBILE_SYSTEMS, true);

        $missing = [];
        foreach (['ID server' => $host, 'Public key' => $key] as $label => $value) {
            if ($value === '') {
                $missing[] = $label;
            }
        }

        // Without an ID server there is nothing to configure a client with: a config string or a
        // command carrying an empty host would be worse than no instruction at all.
        $configString = $host === '' ? '' : $this->config->configString($host, $relay, $api, $key);

        $systems = [];
        foreach (self::OPERATING_SYSTEMS as $system => $label) {
            $systems[] = [
                'key' => $system,
                'label' => $label,
                'mobile' => in_array($system, self::MOBILE_SYSTEMS, true),
                'selected' => $system === $selected,
            ];
        }

        return [
            'server' => ['host' => $host, 'relay' => $relay, 'api' => $api, 'key' => $key],
            'configured' => $missing === [],
            'missing' => $missing,
            'config_string' => $configString,
            'qr_svg' => $host === '' ? null : $this->config->qrSvg($this->config->qrPayload($host, $relay, $api, $key)),
            'commands' => $configString === '' ? [] : $this->commands($configString),
            'download' => [
                'version' => ClientCompatibility::RECOMMENDED_CLIENT_VERSION,
                'url' => ClientCompatibility::downloadUrl(),
                'releases_url' => ClientCompatibility::releasesUrl(),
            ],
            'systems' => $systems,
            'selected' => $selected,
            'selected_label' => self::OPERATING_SYSTEMS[$selected],
            'selected_mobile' => $mobile,
            'menu_path' => $mobile ? 'Settings → ID/Relay Server' : 'Settings → Network → ID/Relay Server',
            'qr_hint' => 'Settings → QR scanner, in the top right of the Settings screen',
            'explanations' => $this->explanations($host, $relay, $api, $key),
        ];
    }

    /**
     * One command per desktop system that applies this server configuration to an installed
     * client: `rustdesk --config <string>`.
     *
     * The binary path and the quoting rules are `ClientConfigService`'s, not copies of them, so a
     * path change there reaches this page too. The config string is url-safe base64 reversed, so it
     * holds no shell metacharacter; quoting it is still what the POSIX/PowerShell helpers are for.
     *
     * @return array<string, array{label: string, shell: string, command: string}>
     */
    private function commands(string $configString): array
    {
        $commands = [];

        foreach (self::CLI_SYSTEMS as $system => $target) {
            $binary = ClientConfigService::CLI_INVOCATIONS[$target['invocation']];
            $quote = $binary['shell'] === 'powershell'
                ? ClientConfigService::quotePowerShellArgument(...)
                : ClientConfigService::quotePosixArgument(...);

            $commands[$system] = [
                'label' => self::OPERATING_SYSTEMS[$system],
                'shell' => $target['shell'],
                'command' => $binary['command'].' --config '.$quote($configString),
            ];
        }

        return $commands;
    }

    /**
     * The four connection values with one plain sentence each, for a reader who has never heard of
     * a rendezvous server.
     *
     * @return list<array{key: string, label: string, value: string, explanation: string}>
     */
    private function explanations(string $host, string $relay, string $api, string $key): array
    {
        return [
            [
                'key' => 'host',
                'label' => 'ID server',
                'value' => $host,
                'explanation' => 'The first address a client contacts: it turns a RustDesk ID into a connection and introduces the two sides.',
            ],
            [
                'key' => 'relay',
                'label' => 'Relay server',
                'value' => $relay,
                'explanation' => 'Carries the session when two peers cannot reach each other directly, so remote control still works behind NAT.',
            ],
            [
                'key' => 'key',
                'label' => 'Public key',
                'value' => $key,
                'explanation' => 'Lets a client verify it is talking to this deployment, so a look-alike server cannot impersonate it.',
            ],
            [
                'key' => 'api',
                'label' => 'API server',
                'value' => $api,
                'explanation' => 'This web application: where clients sign in, sync their address book, and collect device policies.',
            ],
        ];
    }
}
