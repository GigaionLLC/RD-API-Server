<?php

namespace App\Support;

use App\Services\ServerKeyService;

/**
 * The settings screen's read-only rows: server behaviour that is configured through the
 * environment, shown with its effective value and where that value comes from.
 *
 * These are not editable in the console on purpose. They are read once into Laravel's config
 * (and cached in production), several are security boundaries, and an operator who pinned one
 * in the environment must be able to trust that the console cannot quietly undo it.
 *
 * Each row: `label`, `help` (one plain sentence), `env` (variable names, first one is the
 * documented spelling), `config` (dotted config path) or `value` (a closure), `type` (text,
 * bool, int, minutes, days, secret, list), and `default` (the built-in value, used to tell a
 * default apart from a configured value when the environment is not readable, e.g. under a
 * cached config).
 */
class SettingsCatalog
{
    public function __construct(
        private EnvironmentSource $env,
        private ServerKeyService $keys,
    ) {}

    /**
     * Tabs in display order. `rows` are resolved, ready to render.
     *
     * @return array<string, array{label: string, icon: string, intro: string, rows: array<int, array<string, mixed>>}>
     */
    public function tabs(): array
    {
        return [
            'general' => [
                'label' => 'General',
                'icon' => 'ri-settings-3-line',
                'intro' => 'What clients are told to connect to, and how this server identifies itself.',
                'rows' => $this->resolve($this->general()),
            ],
            'email' => [
                'label' => 'E-mail',
                'icon' => 'ri-mail-settings-line',
                'intro' => 'The SMTP server used for sign-in codes, invitations, alarms and password resets.',
                'rows' => $this->resolve($this->mail()),
            ],
            'security' => [
                'label' => 'Security',
                'icon' => 'ri-shield-keyhole-line',
                'intro' => 'Sign-in limits, token lifetimes and the network boundaries for outbound calls.',
                'rows' => $this->resolve($this->security()),
            ],
            'retention' => [
                'label' => 'Data retention',
                'icon' => 'ri-history-line',
                'intro' => 'How long logs and enrolment tokens are kept.',
                'rows' => $this->resolve($this->retention()),
            ],
            'advanced' => [
                'label' => 'Advanced',
                'icon' => 'ri-code-s-slash-line',
                'intro' => 'Raw key/value pairs stored in the database, for keys that have no field of their own.',
                'rows' => [],
            ],
        ];
    }

    /**
     * The effective RustDesk connection values, shown at the top of the General tab.
     *
     * @return array<int, array<string, mixed>>
     */
    public function connection(): array
    {
        $keySource = $this->firstSet(['RUSTDESK_PUBLIC_KEY', 'RUSTDESK_KEY'])
            ?? $this->firstSet(['RUSTDESK_PUBLIC_KEY_FILE', 'RUSTDESK_KEY_FILE']);

        $keyState = match (true) {
            $this->keys->isMalformed() => ['Set, but not a valid key', 'danger'],
            $this->keys->isPrivate() => ['Set (private key given; only the public half is used)', 'warning'],
            $this->keys->isConfigured() => ['Set', 'success'],
            default => ['Not set', 'warning'],
        };

        return $this->resolve([
            [
                'label' => 'ID server',
                'help' => 'The rendezvous server (hbbs) clients register with and look up other devices on.',
                'env' => ['RUSTDESK_ID_SERVER'],
                'config' => 'rustdesk.id_server',
                'default' => '127.0.0.1:21116',
                'type' => 'text',
            ],
            [
                'label' => 'Relay server',
                'help' => 'The relay (hbbr) that carries a session when two devices cannot connect directly.',
                'env' => ['RUSTDESK_RELAY_SERVER'],
                'config' => 'rustdesk.relay_server',
                'default' => '127.0.0.1:21117',
                'type' => 'text',
            ],
            [
                'label' => 'API server',
                'help' => 'This server\'s address as clients reach it, for sign-in, address books and device policies.',
                'env' => ['RUSTDESK_API_SERVER'],
                'config' => 'rustdesk.api_server',
                'default' => 'http://127.0.0.1:8080',
                'type' => 'text',
            ],
            [
                'label' => 'Public key',
                'help' => 'Lets clients check they are talking to your ID server. Only its presence is shown here.',
                'env' => ['RUSTDESK_PUBLIC_KEY', 'RUSTDESK_KEY', 'RUSTDESK_PUBLIC_KEY_FILE', 'RUSTDESK_KEY_FILE'],
                'display' => $keyState[0],
                'tone' => $keyState[1],
                'source_env' => $keySource,
                'type' => 'status',
            ],
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function general(): array
    {
        return [
            ['label' => 'Application name', 'help' => 'Shown in e-mail subjects and page titles.', 'env' => ['APP_NAME'], 'config' => 'app.name', 'default' => 'Laravel', 'type' => 'text'],
            ['label' => 'Console address', 'help' => 'The public address of this console; links in e-mails point here.', 'env' => ['APP_URL'], 'config' => 'app.url', 'default' => 'http://localhost', 'type' => 'text'],
            ['label' => 'Offline after', 'help' => 'Seconds without a heartbeat before a device is shown offline.', 'env' => ['RUSTDESK_OFFLINE_AFTER'], 'config' => 'rustdesk.heartbeat.offline_after', 'default' => 120, 'type' => 'int'],
            ['label' => 'Require approval for new devices', 'help' => 'Unknown devices wait in "Waiting for approval" until an administrator lets them in.', 'env' => ['RUSTDESK_REQUIRE_DEPLOYMENT'], 'config' => 'rustdesk.devices.require_deployment', 'default' => true, 'type' => 'bool'],
            ['label' => 'Open self-registration', 'help' => 'Lets any client register itself without a deploy token. Keep off unless you need it.', 'env' => ['RUSTDESK_AUTO_REGISTER'], 'config' => 'rustdesk.devices.auto_register', 'default' => false, 'type' => 'bool'],
            ['label' => 'Put new devices in a default group', 'help' => 'New devices join the default device group instead of staying ungrouped.', 'env' => ['RUSTDESK_AUTO_DEFAULT_GROUP'], 'config' => 'rustdesk.devices.auto_default_group', 'default' => true, 'type' => 'bool'],
            ['label' => 'Personal address books', 'help' => 'Each user gets a private address book in the RustDesk client.', 'env' => ['RUSTDESK_PERSONAL_AB'], 'config' => 'rustdesk.personal_address_book', 'default' => true, 'type' => 'bool'],
            ['label' => 'Peers per address book', 'help' => 'The most entries one address book may hold (0 means no limit).', 'env' => ['RUSTDESK_AB_MAX_PEERS'], 'config' => 'rustdesk.ab_max_peers', 'default' => 0, 'type' => 'int'],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function mail(): array
    {
        return [
            ['label' => 'Mail transport', 'help' => 'How mail leaves this server. "log" writes mail to the log instead of sending it.', 'env' => ['MAIL_MAILER'], 'config' => 'mail.default', 'default' => 'log', 'type' => 'text'],
            ['label' => 'Sender name', 'help' => 'The display name on outgoing mail.', 'env' => ['MAIL_FROM_NAME'], 'config' => 'mail.from.name', 'default' => 'Laravel', 'type' => 'text'],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function security(): array
    {
        return [
            ['label' => 'Client sign-in lifetime', 'help' => 'Days a RustDesk client stays signed in before it must sign in again.', 'env' => ['RUSTDESK_TOKEN_TTL_DAYS'], 'config' => 'rustdesk.token_ttl_days', 'default' => 90, 'type' => 'days'],
            ['label' => 'Console session lifetime', 'help' => 'Minutes of inactivity before a console session ends.', 'env' => ['SESSION_LIFETIME'], 'config' => 'session.lifetime', 'default' => 120, 'type' => 'minutes'],
            ['label' => 'Failed sign-ins per account', 'help' => 'Failed attempts on one account, from any address, before it is locked for the window below (0 turns this off).', 'env' => ['RUSTDESK_LOGIN_ACCOUNT_MAX_FAILURES'], 'config' => 'rustdesk.login.account_max_failures', 'default' => 20, 'type' => 'int'],
            ['label' => 'Sign-in lock window', 'help' => 'Minutes an account stays locked after too many failed attempts.', 'env' => ['RUSTDESK_LOGIN_ACCOUNT_DECAY_MINUTES'], 'config' => 'rustdesk.login.account_decay_minutes', 'default' => 15, 'type' => 'minutes'],
            ['label' => 'Metrics endpoint', 'help' => 'The Prometheus /metrics endpoint is on only when a bearer token is set.', 'env' => ['RUSTDESK_METRICS_TOKEN'], 'config' => 'rustdesk.metrics_token', 'default' => '', 'type' => 'secret'],
            ['label' => 'Identity providers on private networks', 'help' => 'Allows single sign-on providers on LAN or VPN addresses.', 'env' => ['RUSTDESK_OIDC_ALLOW_PRIVATE_NETWORKS'], 'config' => 'rustdesk.oidc.allow_private_networks', 'default' => false, 'type' => 'bool'],
            ['label' => 'Webhook ports', 'help' => 'Ports outgoing webhooks may use.', 'env' => ['RUSTDESK_WEBHOOK_ALLOWED_PORTS'], 'config' => 'rustdesk.webhooks.allowed_ports', 'default' => [80, 443], 'type' => 'list'],
            ['label' => 'Global roles from single sign-on', 'help' => 'Whether an identity-provider group may grant a role with every permission.', 'env' => ['SSO_ROLE_MAPPING_ALLOW_GLOBAL'], 'config' => 'rustdesk.sso_role_mapping.allow_global_roles', 'default' => false, 'type' => 'bool'],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function retention(): array
    {
        return [
            ['label' => 'Audit log retention', 'help' => 'Connection, file-transfer and sign-in logs and alarms older than this are deleted nightly (0 keeps them forever).', 'env' => ['RUSTDESK_AUDIT_RETENTION_DAYS'], 'config' => 'rustdesk.audit_retention_days', 'default' => 0, 'type' => 'days'],
            ['label' => 'Deploy token lifetime', 'help' => 'Default expiry for new deploy tokens when none is chosen (0 means they never expire).', 'env' => ['RUSTDESK_DEPLOY_TOKEN_TTL_DAYS'], 'config' => 'rustdesk.devices.deploy_token_ttl_days', 'default' => 365, 'type' => 'days'],
            ['label' => 'Session recording uploads', 'help' => 'Whether clients may upload session recordings to this server.', 'env' => ['RUSTDESK_RECORDING_UPLOAD_ENABLED'], 'config' => 'recordings.upload.enabled', 'default' => false, 'type' => 'bool'],
        ];
    }

    /**
     * Attach `display`, `tone` and `source` to each row.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function resolve(array $rows): array
    {
        return array_map(function (array $row): array {
            /** @var array<int, string> $envNames */
            $envNames = $row['env'];
            $setBy = array_key_exists('source_env', $row) ? $row['source_env'] : $this->firstSet($envNames);

            if (! array_key_exists('display', $row)) {
                $value = config((string) $row['config']);
                $row['display'] = $this->format($value, (string) $row['type']);
                $row['tone'] = null;
                // An empty value is never "configured": `VAR=` in a .env file reads as ''.
                $differs = $this->normalise($value) !== ''
                    && $this->normalise($value) !== $this->normalise($row['default'] ?? null);
            } else {
                $differs = $setBy !== null;
            }

            $row['source'] = match (true) {
                $setBy !== null => ['kind' => 'env', 'var' => $setBy],
                // The variable is not visible (cached config) but the value is not the
                // built-in one, so it was configured somewhere outside the console.
                $differs => ['kind' => 'config', 'var' => $envNames[0]],
                default => ['kind' => 'default', 'var' => $envNames[0]],
            };

            return $row;
        }, $rows);
    }

    /**
     * @param  array<int, string>  $names
     */
    private function firstSet(array $names): ?string
    {
        foreach ($names as $name) {
            if ($this->env->isSet($name)) {
                return $name;
            }
        }

        return null;
    }

    private function format(mixed $value, string $type): string
    {
        return match ($type) {
            'bool' => $value ? 'On' : 'Off',
            'secret' => (string) $value !== '' ? 'Set' : 'Not set',
            'days' => ((int) $value).' '.((int) $value === 1 ? 'day' : 'days'),
            'minutes' => ((int) $value).' '.((int) $value === 1 ? 'minute' : 'minutes'),
            'int' => (string) (int) $value,
            'list' => is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value,
            default => is_scalar($value) ? (string) $value : '',
        };
    }

    private function normalise(mixed $value): string
    {
        if (is_array($value)) {
            return implode(',', array_map('strval', $value));
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return is_scalar($value) ? (string) $value : '';
    }
}
