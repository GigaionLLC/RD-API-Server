<?php

/*
 * Catalog of every client configuration option RustDesk 1.5.5 defines, and the route that can
 * actually apply it.
 *
 * Keys are the exact wire keys the client reads — never rename them. `tier` says which of the
 * client's own key lists the key lives in (see
 * docs/modernization/18-client-option-apply-routes.md), and that is what decides the route:
 *
 *   settings -> a strategy push (heartbeat `config_options`) and `rustdesk --option`;
 *               a deny-listed key only through `--option` (1.5.3+ drops it from a push)
 *   local    -> the `[options]` table of RustDesk_local.toml
 *   display  -> the `[options]` table of RustDesk_default.toml (defaults for new sessions)
 *   builtin  -> only a signed custom client; this server cannot emit one
 *   other    -> in no key list of 1.5.5, only in the 1.5.3+ deny-list; no route applies it
 *
 * Routes are derived from `tier` by `App\Support\ClientOptionCatalog::routes()` and never
 * stored here, so there is one rule to keep right instead of one per key.
 *
 * Verified against RustDesk 1.5.5 (`c8fcee54`, `libs/hbb_common` @ `4aa4ed26`). Every key below
 * appears in tests/Fixtures/rustdesk/keys-1.5.5.tsv, which
 * tests/Feature/ClientOptionCatalogTest.php re-checks on every run.
 *
 * To update it for a new RustDesk release (docs/modernization/18-client-option-apply-routes.md §6):
 *   1. php scripts/rustdesk-keys-snapshot.php <rustdesk-checkout> \
 *        > tests/Fixtures/rustdesk/keys-<version>.tsv
 *   2. run ClientOptionCatalogTest: it lists every key that is new, that moved between lists,
 *      that was removed, and every one newly deny-listed;
 *   3. classify each of those keys here — `tier`, `label`, `value` (and `choices` for a choice);
 *   4. re-check `default` and `source` (see "Defaults" below) and re-run the suite with
 *      `RUSTDESK_SOURCE=<rustdesk-checkout>` so the cited source lines are re-read.
 *
 * Fields per key:
 *   - 'label' (required): the admin-facing name. Reused verbatim from config/strategy_options.php
 *     where the key is offered there, so the editor and the catalog never disagree.
 *   - 'tier' (required): settings | local | display | builtin | other (see above).
 *   - 'value' (required): bool | number | text | choice — how a builder should render it.
 *     'choice' always carries 'choices' (value => human label).
 *   - 'default' (required): what the stock client behaves as when the key is absent, in the
 *     client's own vocabulary. For a bool, `Y` means the feature is on when the key is unset and
 *     `N` means it is off. For a number or text, an empty string means "unset does nothing":
 *     no proxy, no whitelist, no extra ICE server, the client's own folder, and so on — the
 *     `default_note` says which. Where the client's default depends on the platform (or, for
 *     `enable-udp-punch`, on the server being public), the value is the desktop/self-hosted one
 *     and `default_note` names the difference. `''` with `default_note` "Not verified" is the
 *     only honest answer for a key whose reader could not be found in a `.rs`/`.dart` file.
 *   - 'source' (required): one `path:line` in the RustDesk tree where the key is read together
 *     with its default (the read, not the constant definition), relative to that tree's root.
 *     `ClientOptionCatalogTest` opens the file and asserts the key, or its `OPTION_*`/`kOption*`
 *     constant, appears on that line or within the 15 lines after it.
 *   - 'example' (required): a value an admin could plausibly use. For a bool it is the opposite
 *     of `default`; for a choice it is one of `choices` and not the default. Hostnames are
 *     `example.com`/`.org`/`.net`, addresses are RFC 5737 (`192.0.2.x`, `198.51.100.x`,
 *     `203.0.113.x`), IDs are 9 digits, and credentials are `change-me`; the catalog test
 *     enforces the hostname and address rules.
 *   - 'default_note' (optional): one short sentence, only when the default needs it.
 *   - 'sensitive' (optional): the value is a credential. Never pre-fill it, never log it.
 *   - 'deny_listed_since' (optional): first client version that drops the key from a strategy
 *     push (`BLOCKED_CONFIG_OPTIONS`); set for every key in that list and nothing else.
 *   - 'min_client' (required): the first RustDesk release whose source contains the key, or
 *     '<=1.2.0' for a key the oldest searched release already had. Derived from the client's own
 *     git history by scripts/rustdesk-key-history.sh and pinned in
 *     tests/Fixtures/rustdesk/key-history-1.5.5.tsv, which ClientOptionCatalogTest compares every
 *     value against. Shown as a "RustDesk X+" badge once it is newer than
 *     `ClientOptionCatalog::SUPPORTED_FLOOR`, on the Strategy editor and the Available options page.
 *   - 'note' (optional): short, factual.
 */

return [
    'options' => [
        // -------------------------------------------------------------------------------------
        // settings — KEYS_SETTINGS: Config2.options, RustDesk2.toml [options].
        // Strategy-pushable unless deny-listed; `rustdesk --option` always reaches it.
        // -------------------------------------------------------------------------------------
        'access-mode' => [
            'label' => 'Permissions preset', 'tier' => 'settings', 'value' => 'choice',
            'min_client' => '<=1.2.0',
            'choices' => ['' => 'Custom (default)', 'full' => 'Full access', 'view' => 'View only'],
            'default' => '', 'default_note' => 'Empty means every permission follows its own enable-* key.',
            'source' => 'src/server/connection.rs:2844', 'example' => 'full',
        ],
        'enable-keyboard' => ['label' => 'Enable keyboard/mouse', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'Y', 'source' => 'src/server/connection.rs:648', 'example' => 'N'],
        'enable-clipboard' => ['label' => 'Enable clipboard', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'Y', 'source' => 'src/server/connection.rs:649', 'example' => 'N'],
        'enable-file-transfer' => ['label' => 'Enable file transfer', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'Y', 'source' => 'src/server/connection.rs:652', 'example' => 'N'],
        'enable-camera' => ['label' => 'Enable camera', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '1.3.8', 'default' => 'Y', 'source' => 'src/server/connection.rs:3083', 'example' => 'N'],
        'enable-terminal' => ['label' => 'Enable terminal', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '1.4.1', 'default' => 'Y', 'source' => 'src/server/connection.rs:3092', 'example' => 'N'],
        'enable-remote-printer' => ['label' => 'Enable remote printer', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '1.3.9', 'default' => 'Y', 'source' => 'src/server/connection.rs:1244', 'example' => 'N'],
        'enable-audio' => ['label' => 'Enable audio', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'Y', 'source' => 'src/server/connection.rs:650', 'example' => 'N'],
        'enable-tunnel' => ['label' => 'Enable TCP tunneling', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'Y', 'source' => 'src/server/connection.rs:3113', 'example' => 'N'],
        'enable-remote-restart' => ['label' => 'Enable remote restart', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'Y', 'source' => 'src/server/connection.rs:653', 'example' => 'N'],
        'enable-record-session' => ['label' => 'Enable recording session', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'Y', 'source' => 'src/server/connection.rs:654', 'example' => 'N'],
        'enable-block-input' => ['label' => 'Enable blocking user input', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '1.2.4', 'default' => 'Y', 'source' => 'src/server/connection.rs:655', 'example' => 'N'],
        'enable-privacy-mode' => ['label' => 'Enable privacy mode', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '1.4.7', 'default' => 'Y', 'source' => 'src/server/connection.rs:656', 'example' => 'N'],
        'allow-scope-violation-close' => ['label' => 'Allow closing on scope violation', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '1.4.9', 'default' => 'N', 'source' => 'src/server/connection.rs:6119', 'example' => 'Y'],
        'allow-scope-violation-alarm' => ['label' => 'Alarm on scope violation', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '1.4.9', 'default' => 'N', 'source' => 'src/server/connection.rs:6116', 'example' => 'Y'],
        'allow-remote-config-modification' => [
            'label' => 'Enable remote configuration modification', 'tier' => 'settings', 'value' => 'bool',
            'min_client' => '<=1.2.0',
            'default' => 'N', 'source' => 'flutter/lib/common.dart:3196', 'example' => 'Y',
        ],
        'allow-numeric-one-time-password' => [
            'label' => 'Numeric one-time password', 'tier' => 'settings', 'value' => 'bool',
            'min_client' => '1.4.1',
            'default' => 'N', 'source' => 'libs/hbb_common/src/password_security.rs:25', 'example' => 'Y',
        ],
        'enable-lan-discovery' => ['label' => 'LAN discovery', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'Y', 'source' => 'src/lan.rs:41', 'example' => 'N'],
        'direct-server' => ['label' => 'Enable direct IP access', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'N', 'source' => 'src/rendezvous_mediator.rs:1417', 'example' => 'Y'],
        'direct-access-port' => [
            'label' => 'Direct access port', 'tier' => 'settings', 'value' => 'number',
            'min_client' => '<=1.2.0',
            'default' => '21118', 'default_note' => 'An absent or non-positive port means the rendezvous port + 2.',
            'source' => 'src/rendezvous_mediator.rs:1402', 'example' => '21120',
        ],
        'whitelist' => [
            'label' => 'IP whitelist (comma/space separated)', 'tier' => 'settings', 'value' => 'text',
            'min_client' => '<=1.2.0',
            'default' => '', 'default_note' => 'Empty means every address is accepted.',
            'source' => 'src/server/connection.rs:1517', 'example' => '192.0.2.0/24',
        ],
        'id-whitelist' => [
            'label' => 'Client-ID whitelist (comma separated)', 'tier' => 'settings', 'value' => 'text',
            'min_client' => '1.5.0',
            'default' => '', 'default_note' => 'Empty means every client ID is accepted.',
            'source' => 'src/server/connection.rs:1542', 'example' => '123456789',
        ],
        'allow-auto-disconnect' => ['label' => 'Auto-close on user inactivity', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '1.2.3', 'default' => 'N', 'source' => 'src/server/connection.rs:5976', 'example' => 'Y'],
        'auto-disconnect-timeout' => [
            'label' => 'Inactivity timeout (minutes)', 'tier' => 'settings', 'value' => 'number',
            'min_client' => '1.2.3',
            'default' => '10', 'default_note' => 'Read as minutes; an absent or zero value means 10.',
            'source' => 'src/server/connection.rs:5977', 'example' => '30',
        ],
        'allow-only-conn-window-open' => ['label' => 'Only allow connection if window open', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '1.2.4', 'default' => 'N', 'source' => 'src/server/connection.rs:1607', 'example' => 'Y'],
        'allow-auto-record-incoming' => ['label' => 'Automatically record incoming sessions', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'N', 'source' => 'src/server/video_service.rs:657', 'example' => 'Y'],
        'windows-service-video-save-directory' => [
            'label' => 'Recording folder for the service (Windows)', 'tier' => 'settings', 'value' => 'text',
            'min_client' => '1.5.0',
            'deny_listed_since' => '1.5.3',
            'default' => '', 'default_note' => 'Empty means the client uses ProgramData\<app>\recording; a relative path is ignored.',
            'source' => 'src/ui_interface.rs:1013', 'example' => 'C:\ProgramData\Recordings',
        ],
        'enable-abr' => ['label' => 'Adaptive bitrate', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'Y', 'source' => 'src/server/video_qos.rs:402', 'example' => 'N'],
        'allow-remove-wallpaper' => ['label' => 'Remove wallpaper during session', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '1.2.4', 'default' => 'N', 'source' => 'src/server/connection.rs:2453', 'example' => 'Y'],
        'allow-always-software-render' => ['label' => 'Always software render', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'N', 'source' => 'src/core_main.rs:133', 'example' => 'Y'],
        'enable-hwcodec' => ['label' => 'Hardware codec', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'Y', 'source' => 'libs/scrap/src/common/codec.rs:856', 'example' => 'N'],
        'approve-mode' => [
            'label' => 'Approve mode', 'tier' => 'settings', 'value' => 'choice',
            'min_client' => '<=1.2.0',
            'choices' => [
                '' => 'Client default', 'password-click' => 'Password or click', 'password' => 'Password only', 'click' => 'Accept manually only',
            ],
            'default' => 'password-click', 'default_note' => 'Anything other than password or click behaves as password or click.',
            'source' => 'libs/hbb_common/src/password_security.rs:78', 'example' => 'password',
        ],
        'verification-method' => [
            'label' => 'Accept sessions via', 'tier' => 'settings', 'value' => 'choice',
            'min_client' => '<=1.2.0',
            'choices' => [
                '' => 'Client default', 'use-both-passwords' => 'Both passwords', 'use-temporary-password' => 'One-time password only', 'use-permanent-password' => 'Permanent password only',
            ],
            'default' => 'use-both-passwords', 'default_note' => 'Anything other than the two single-password values behaves as both passwords.',
            'source' => 'libs/hbb_common/src/password_security.rs:43', 'example' => 'use-permanent-password',
        ],
        'temporary-password-length' => [
            'label' => 'One-time password length', 'tier' => 'settings', 'value' => 'choice',
            'min_client' => '<=1.2.0',
            'choices' => ['' => 'Default (6)', '6' => '6', '8' => '8', '10' => '10'],
            'default' => '6', 'source' => 'libs/hbb_common/src/password_security.rs:54', 'example' => '10',
        ],
        'proxy-url' => [
            'label' => 'Proxy URL', 'tier' => 'settings', 'value' => 'text',
            'min_client' => '1.2.5',
            'default' => '', 'default_note' => 'Empty means no proxy at all.',
            'source' => 'libs/hbb_common/src/config.rs:1670', 'example' => 'socks5://proxy.example.com:1080',
        ],
        'proxy-username' => [
            'label' => 'Proxy username', 'tier' => 'settings', 'value' => 'text',
            'min_client' => '1.2.5',
            'default' => '', 'default_note' => 'Only read together with proxy-url.',
            'source' => 'libs/hbb_common/src/config.rs:1677', 'example' => 'proxyuser',
        ],
        'proxy-password' => [
            'label' => 'Proxy password', 'tier' => 'settings', 'value' => 'text',
            'sensitive' => true,
            'min_client' => '1.2.5',
            'default' => '', 'default_note' => 'Only read together with proxy-url; empty means no password.',
            'source' => 'libs/hbb_common/src/config.rs:1681', 'example' => 'change-me',
        ],
        'custom-rendezvous-server' => [
            'label' => 'Custom rendezvous (ID) server', 'tier' => 'settings', 'value' => 'text',
            'min_client' => '<=1.2.0',
            'deny_listed_since' => '1.5.3',
            'default' => '', 'default_note' => 'Empty means the public rendezvous servers.',
            'source' => 'libs/hbb_common/src/config.rs:1074', 'example' => 'rd.example.com',
        ],
        'api-server' => [
            'label' => 'API server', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3',
            'min_client' => '<=1.2.0',
            'default' => '', 'default_note' => 'Empty disables every server-side feature that needs the API.',
            'source' => 'src/ipc.rs:841', 'example' => 'https://api.example.com',
        ],
        'api-idle-heartbeat-interval-seconds' => [
            'label' => 'Idle API heartbeat interval (seconds)', 'tier' => 'settings', 'value' => 'number',
            'min_client' => '1.5.4',
            'default' => '15', 'default_note' => 'The client clamps this to 15-300.',
            'source' => 'src/hbbs_http/sync.rs:25', 'example' => '60',
        ],
        'key' => [
            'label' => 'Server public key', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3',
            'min_client' => '<=1.2.0',
            'default' => '', 'default_note' => 'Empty means the key the client was built against.',
            'source' => 'src/common.rs:2175', 'example' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        ],
        'allow-websocket' => ['label' => 'Use WebSocket', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '1.4.0', 'deny_listed_since' => '1.5.3', 'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:2989', 'example' => 'Y'],
        'websocket-port' => [
            'label' => 'WebSocket port', 'tier' => 'settings', 'value' => 'number', 'deny_listed_since' => '1.5.3',
            'min_client' => '1.5.1',
            'default' => '', 'default_note' => 'Empty means the client keeps the scheme default.',
            'source' => 'libs/hbb_common/src/websocket.rs:541', 'example' => '21119',
        ],
        'preset-address-book-name' => [
            'label' => 'Preset address book name', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3',
            'min_client' => '1.2.5',
            'default' => '', 'default_note' => 'Empty means no preset address book name.',
            'source' => 'src/hbbs_http/sync.rs:151', 'example' => 'My fleet',
        ],
        'preset-address-book-tag' => [
            'label' => 'Preset address book tag', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3',
            'min_client' => '1.2.5',
            'default' => '', 'default_note' => 'Empty means no preset tag.', 'source' => 'src/hbbs_http/sync.rs:155',
            'example' => 'office',
        ],
        'preset-address-book-alias' => [
            'label' => 'Preset address book alias', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3',
            'min_client' => '1.4.3',
            'default' => '', 'default_note' => 'Empty means no preset alias.', 'source' => 'src/hbbs_http/sync.rs:159',
            'example' => 'desk-01',
        ],
        'preset-address-book-password' => [
            'label' => 'Preset address book password', 'tier' => 'settings', 'value' => 'text',
            'sensitive' => true, 'deny_listed_since' => '1.5.3',
            'min_client' => '1.4.3',
            'default' => '', 'default_note' => 'Not verified', 'source' => 'libs/base/src/config/keys.rs:86',
            'example' => 'change-me',
        ],
        'preset-address-book-note' => [
            'label' => 'Preset address book note', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3',
            'min_client' => '1.4.3',
            'default' => '', 'default_note' => 'Empty means no preset note.', 'source' => 'src/hbbs_http/sync.rs:163',
            'example' => 'Registered by IT',
        ],
        'preset-device-username' => [
            'label' => 'Preset device username', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3',
            'min_client' => '1.4.3',
            'default' => '', 'default_note' => 'Empty means no preset username.', 'source' => 'src/hbbs_http/sync.rs:179',
            'example' => 'jdoe',
        ],
        'preset-device-name' => [
            'label' => 'Preset device name', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3',
            'min_client' => '1.4.3',
            'default' => '', 'default_note' => 'Empty means no preset device name.', 'source' => 'src/hbbs_http/sync.rs:183',
            'example' => 'desk-01',
        ],
        'preset-note' => [
            'label' => 'Preset device note', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3',
            'min_client' => '1.4.3',
            'default' => '', 'default_note' => 'Empty means no preset note.', 'source' => 'src/hbbs_http/sync.rs:187',
            'example' => 'Second floor',
        ],
        'enable-directx-capture' => ['label' => 'DirectX capture (Windows)', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '1.2.6', 'default' => 'Y', 'source' => 'libs/scrap/src/common/codec.rs:883', 'example' => 'N'],
        'enable-android-software-encoding-half-scale' => [
            'label' => 'Android half-scale software encoding', 'tier' => 'settings', 'value' => 'bool',
            'min_client' => '1.2.6',
            'default' => 'Y', 'source' => 'src/server/video_service.rs:1213', 'example' => 'N',
        ],
        'enable-trusted-devices' => [
            'label' => 'Trusted devices (2FA)', 'tier' => 'settings', 'value' => 'bool',
            'min_client' => '1.3.0',
            'deny_listed_since' => '1.5.3',
            'default' => 'Y', 'source' => 'flutter/lib/desktop/pages/desktop_setting_page.dart:1167', 'example' => 'N',
        ],
        'trusted-device-expiration-days' => [
            'label' => 'Trusted-device expiry (days)', 'tier' => 'settings', 'value' => 'number',
            'min_client' => '1.5.1',
            'deny_listed_since' => '1.5.3',
            'default' => '90', 'default_note' => 'Accepted values are 1, 7, 30, 90 and 0 (never expires).',
            'source' => 'src/trusted_devices/policy.rs:26', 'example' => '30',
        ],
        'relay-server' => [
            'label' => 'Relay server', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3',
            'min_client' => '<=1.2.0',
            'default' => '', 'default_note' => 'Empty means the relay server the rendezvous server reports.',
            'source' => 'libs/hbb_common/src/websocket.rs:490', 'example' => 'relay.example.com',
        ],
        'ice-servers' => [
            'label' => 'ICE servers (JSON)', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3',
            // TURN entries carry a username and credential.
            'sensitive' => true,
            'min_client' => '1.4.5',
            'default' => '', 'default_note' => 'Empty means the built-in STUN servers only.',
            'source' => 'libs/hbb_common/src/webrtc.rs:510', 'example' => 'stun:stun.example.com:3478',
        ],
        'disable-udp' => ['label' => 'Disable UDP', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '1.2.7', 'default' => 'N', 'source' => 'src/common.rs:2751', 'example' => 'Y'],
        'allow-insecure-tls-fallback' => [
            'label' => 'Allow insecure TLS fallback', 'tier' => 'settings', 'value' => 'bool',
            'min_client' => '1.4.4',
            'deny_listed_since' => '1.5.3',
            'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:2994', 'example' => 'Y',
        ],
        'keep-awake-during-incoming-sessions' => [
            'label' => 'Keep screen awake during incoming sessions', 'tier' => 'settings', 'value' => 'bool',
            'min_client' => '1.4.6',
            'default' => 'Y', 'source' => 'src/server/connection.rs:7226', 'example' => 'N',
        ],
        'allow-auto-update' => ['label' => 'Auto update', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '1.4.0', 'default' => 'N', 'source' => 'src/updater.rs:200', 'example' => 'Y'],
        'allow-kcp-congestion-control' => ['label' => 'KCP congestion control', 'tier' => 'settings', 'value' => 'bool', 'min_client' => '1.5.0', 'default' => 'N', 'source' => 'src/common.rs:2761', 'example' => 'Y'],
        'allow-webrtc-congestion-control' => [
            'label' => 'WebRTC congestion control', 'tier' => 'settings', 'value' => 'bool',
            'min_client' => '1.5.0',
            'default' => 'N', 'source' => 'libs/hbb_common/src/webrtc.rs:503', 'example' => 'Y',
        ],
        'allow-drm-capture' => [
            'label' => 'DRM screen capture (Linux)', 'tier' => 'settings', 'value' => 'bool',
            'min_client' => '1.5.4',
            'default' => 'N', 'source' => 'src/platform/linux.rs:524', 'example' => 'Y',
        ],

        // -------------------------------------------------------------------------------------
        // local — KEYS_LOCAL_SETTINGS: LocalConfig.options, RustDesk_local.toml [options].
        // Per user (the controlling side); the client rewrites the whole file on any change.
        // -------------------------------------------------------------------------------------
        'theme' => [
            'label' => 'Theme', 'tier' => 'local', 'value' => 'text',
            'min_client' => '<=1.2.0',
            'default' => '', 'default_note' => 'Not verified', 'source' => 'libs/base/src/config/keys.rs:22',
            'example' => 'dark',
        ],
        'lang' => [
            'label' => 'Language', 'tier' => 'local', 'value' => 'text',
            'min_client' => '<=1.2.0',
            'note' => 'Locale code; `default` follows the system language.',
            'default' => '', 'default_note' => 'Empty follows the system locale.',
            'source' => 'src/lang.rs:207', 'example' => 'de',
        ],
        'enable-confirm-closing-tabs' => [
            'label' => 'Confirm before closing tabs', 'tier' => 'local', 'value' => 'bool',
            'min_client' => '<=1.2.0',
            'default' => 'Y', 'source' => 'flutter/lib/desktop/pages/server_page.dart:346', 'example' => 'N',
        ],
        'allow-close-other-connections-on-remote-desktop-window-close' => [
            'label' => 'Close other connections when a session window closes', 'tier' => 'local', 'value' => 'bool',
            'min_client' => '1.5.5',
            'default' => 'N', 'source' => 'src/flutter.rs:2117', 'example' => 'Y',
        ],
        'enable-open-new-connections-in-tabs' => [
            'label' => 'Open new connections in tabs', 'tier' => 'local', 'value' => 'bool',
            'min_client' => '1.2.2',
            'default' => 'Y', 'source' => 'flutter/lib/common/widgets/peer_card.dart:841', 'example' => 'N',
        ],
        'use-texture-render' => [
            'label' => 'Texture render', 'tier' => 'local', 'value' => 'bool',
            'min_client' => '1.2.5',
            'default' => 'Y', 'default_note' => 'On by default on Windows 10+ and Linux; off on macOS and mobile.',
            'source' => 'src/ui_interface.rs:202', 'example' => 'N',
        ],
        'allow-d3d-render' => ['label' => 'Allow Direct3D render', 'tier' => 'local', 'value' => 'bool', 'min_client' => '1.3.9', 'default' => 'N', 'source' => 'libs/scrap/src/common/codec.rs:889', 'example' => 'Y'],
        'sync-ab-with-recent-sessions' => [
            'label' => 'Sync address book with recent sessions', 'tier' => 'local', 'value' => 'bool',
            'min_client' => '1.2.2',
            'default' => 'N', 'source' => 'flutter/lib/models/ab_model.dart:17', 'example' => 'Y',
        ],
        'sync-ab-tags' => ['label' => 'Sync address book tags', 'tier' => 'local', 'value' => 'bool', 'min_client' => '1.2.2', 'default' => 'N', 'source' => 'flutter/lib/models/ab_model.dart:22', 'example' => 'Y'],
        'filter-ab-by-intersection' => [
            'label' => 'Filter address book by intersection', 'tier' => 'local', 'value' => 'bool',
            'min_client' => '1.2.3',
            'default' => 'N', 'source' => 'flutter/lib/models/ab_model.dart:27', 'example' => 'Y',
        ],
        'remote-menubar-drag-left' => [
            'label' => 'Remote toolbar position on the left edge', 'tier' => 'local', 'value' => 'number',
            'min_client' => '<=1.2.0',
            'note' => 'Fraction of the edge travel, 0 to 1.',
            'default' => '0', 'source' => 'flutter/lib/desktop/widgets/remote_toolbar.dart:568', 'example' => '0.25',
        ],
        'remote-menubar-drag-right' => [
            'label' => 'Remote toolbar position on the right edge', 'tier' => 'local', 'value' => 'number',
            'min_client' => '<=1.2.0',
            'note' => 'Fraction of the edge travel, 0 to 1.',
            'default' => '1', 'source' => 'flutter/lib/desktop/widgets/remote_toolbar.dart:571', 'example' => '0.75',
        ],
        'hideAbTagsPanel' => ['label' => 'Hide the address-book tags panel', 'tier' => 'local', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'N', 'source' => 'flutter/lib/common/widgets/peer_tab_page.dart:89', 'example' => 'Y'],
        'remoteMenubarState' => [
            'label' => 'Remote menubar state', 'tier' => 'local', 'value' => 'text',
            'min_client' => '<=1.2.0',
            'default' => '', 'default_note' => 'A JSON object; empty means the toolbar keeps its own initial state.',
            'source' => 'flutter/lib/desktop/widgets/remote_toolbar.dart:255', 'example' => '{"pin":true}',
        ],
        'peer-sorting' => [
            'label' => 'Peer list sorting', 'tier' => 'local', 'value' => 'choice',
            'min_client' => '<=1.2.0',
            'choices' => [
                'Remote ID' => 'Remote ID', 'Remote Host' => 'Remote Host', 'Username' => 'Username', 'Status' => 'Status',
            ],
            'default' => 'Remote ID', 'default_note' => 'Any other value is replaced by Remote ID.',
            'source' => 'flutter/lib/common/widgets/peers_view.dart:60', 'example' => 'Username',
        ],
        'peer-tab-index' => [
            'label' => 'Selected peer tab', 'tier' => 'local', 'value' => 'number',
            'min_client' => '<=1.2.0',
            'default' => '0', 'default_note' => 'An unparseable or out-of-range index means the first tab.',
            'source' => 'flutter/lib/models/peer_tab_model.dart:113', 'example' => '1',
        ],
        'peer-tab-order' => [
            'label' => 'Peer tab order', 'tier' => 'local', 'value' => 'text',
            'min_client' => '1.2.4',
            'default' => '[0,1,2,3,4]', 'default_note' => 'JSON list of the five tab indexes; anything else is ignored.',
            'source' => 'flutter/lib/models/peer_tab_model.dart:89', 'example' => '[1,0,2,3,4]',
        ],
        'peer-tab-visible' => [
            'label' => 'Visible peer tabs', 'tier' => 'local', 'value' => 'text',
            'min_client' => '1.2.3',
            'default' => '[true,true,true,true,true]', 'default_note' => 'JSON list of five booleans; anything else is ignored.',
            'source' => 'flutter/lib/models/peer_tab_model.dart:73', 'example' => '[false,true,true,true,true]',
        ],
        'peer-card-ui-type' => [
            'label' => 'Peer card layout', 'tier' => 'local', 'value' => 'choice',
            'min_client' => '<=1.2.0',
            'choices' => ['0' => 'Grid', '1' => 'Tile', '2' => 'List'],
            'default' => '0', 'default_note' => 'Any other value means list.',
            'source' => 'flutter/lib/common/widgets/peer_tab_page.dart:80', 'example' => '2',
        ],
        'current-ab-name' => [
            'label' => 'Current address book', 'tier' => 'local', 'value' => 'text',
            'min_client' => '1.2.4',
            'default' => '', 'default_note' => 'Empty means the client picks its first address book.',
            'source' => 'flutter/lib/models/ab_model.dart:635', 'example' => 'My address book',
        ],
        'disable-floating-window' => ['label' => 'Disable the floating window (Android)', 'tier' => 'local', 'value' => 'bool', 'min_client' => '1.2.6', 'default' => 'N', 'source' => 'flutter/lib/models/server_model.dart:413', 'example' => 'Y'],
        'floating-window-size' => [
            'label' => 'Floating window size (Android)', 'tier' => 'local', 'value' => 'number',
            'min_client' => '1.2.6',
            'note' => 'Edge length in pixels.',
            'default' => '', 'default_note' => 'Not verified', 'source' => 'libs/base/src/config/keys.rs:192',
            'example' => '160',
        ],
        'floating-window-untouchable' => [
            'label' => 'Floating window ignores touch (Android)', 'tier' => 'local', 'value' => 'bool',
            'min_client' => '1.2.6',
            'default' => '', 'default_note' => 'Not verified', 'source' => 'libs/base/src/config/keys.rs:193',
            'example' => 'Y',
        ],
        'floating-window-transparency' => [
            'label' => 'Floating window transparency (Android)', 'tier' => 'local', 'value' => 'number',
            'min_client' => '1.2.6',
            'note' => '0 to 10; the client divides it by 10.',
            'default' => '', 'default_note' => 'Not verified', 'source' => 'libs/base/src/config/keys.rs:194',
            'example' => '5',
        ],
        'floating-window-svg' => [
            'label' => 'Floating window icon (Android)', 'tier' => 'local', 'value' => 'text',
            'min_client' => '1.2.6',
            'default' => '', 'default_note' => 'Not verified', 'source' => 'libs/base/src/config/keys.rs:195',
            'example' => '/sdcard/Download/icon.svg',
        ],
        'keep-screen-on' => [
            'label' => 'Keep the screen on', 'tier' => 'local', 'value' => 'choice',
            'min_client' => '1.2.6',
            'choices' => [
                'during-controlled' => 'During a controlled session (default)', 'never' => 'Never', 'service-on' => 'While the service is on',
            ],
            'default' => 'during-controlled', 'default_note' => 'Any other value behaves as during-controlled.',
            'source' => 'flutter/lib/mobile/pages/settings_page.dart:717', 'example' => 'never',
        ],
        'keep-awake-during-outgoing-sessions' => [
            'label' => 'Keep screen awake during outgoing sessions', 'tier' => 'local', 'value' => 'bool',
            'min_client' => '1.4.6',
            'default' => 'Y', 'source' => 'flutter/lib/common.dart:2802', 'example' => 'N',
        ],
        'disable-group-panel' => ['label' => 'Hide the group panel', 'tier' => 'local', 'value' => 'bool', 'min_client' => '1.2.5', 'default' => 'N', 'source' => 'src/flutter_ffi.rs:2583', 'example' => 'Y'],
        'disable-discovery-panel' => ['label' => 'Hide the discovery panel', 'tier' => 'local', 'value' => 'bool', 'min_client' => '1.4.2', 'default' => 'N', 'source' => 'flutter/lib/models/peer_tab_model.dart:43', 'example' => 'Y'],
        'pre-elevate-service' => ['label' => 'Pre-elevate the service', 'tier' => 'local', 'value' => 'bool', 'min_client' => '1.2.5', 'default' => 'N', 'source' => 'src/core_main.rs:177', 'example' => 'Y'],
        'allow-remote-cm-modification' => [
            'label' => 'Allow modifying connection-manager', 'tier' => 'local', 'value' => 'bool',
            'min_client' => '1.2.7',
            'default' => 'N', 'source' => 'flutter/lib/desktop/pages/server_page.dart:1246', 'example' => 'Y',
        ],
        'allow-sync-clipboard-between-sessions' => [
            'label' => 'Sync clipboard between sessions', 'tier' => 'local', 'value' => 'bool',
            'min_client' => '1.5.0',
            'default' => 'N', 'source' => 'src/clipboard.rs:23', 'example' => 'Y',
        ],
        'enable-check-update' => ['label' => 'Check for software update on startup', 'tier' => 'local', 'value' => 'bool', 'min_client' => '1.2.3', 'default' => 'Y', 'source' => 'src/common.rs:1074', 'example' => 'N'],
        'printer-incomming-job-action' => [
            'label' => 'Incoming print job action', 'tier' => 'local', 'value' => 'choice',
            'min_client' => '1.3.9',
            'choices' => ['' => 'Ask the operator (default)', 'dismiss' => 'Dismiss the job'],
            'default' => '', 'default_note' => 'Empty shows the job request to the user.',
            'source' => 'src/client/io_loop.rs:2517', 'example' => 'dismiss',
        ],
        'allow-printer-auto-print' => ['label' => 'Print incoming jobs automatically', 'tier' => 'local', 'value' => 'bool', 'min_client' => '1.3.9', 'default' => 'N', 'source' => 'src/client/io_loop.rs:2526', 'example' => 'Y'],
        'printer-selected-name' => [
            'label' => 'Selected printer', 'tier' => 'local', 'value' => 'text',
            'min_client' => '1.3.9',
            'default' => '', 'default_note' => 'Empty means the system default printer.',
            'source' => 'src/client/io_loop.rs:2534', 'example' => 'Microsoft Print to PDF',
        ],
        'allow-auto-record-outgoing' => ['label' => 'Automatically record outgoing sessions', 'tier' => 'local', 'value' => 'bool', 'min_client' => '1.3.2', 'default' => 'N', 'source' => 'src/client/io_loop.rs:2949', 'example' => 'Y'],
        'hide-recording-button' => ['label' => 'Hide the recording button', 'tier' => 'local', 'value' => 'bool', 'min_client' => '1.5.0', 'default' => 'N', 'source' => 'flutter/lib/common/widgets/toolbar.dart:731', 'example' => 'Y'],
        'video-save-directory' => [
            'label' => 'Recording folder (viewer)', 'tier' => 'local', 'value' => 'text',
            'min_client' => '<=1.2.0',
            'default' => '', 'default_note' => 'Empty means the client folder under the user data directory.',
            'source' => 'src/ui_interface.rs:1033', 'example' => '/srv/recordings',
        ],
        'enable-tcp-punch' => ['label' => 'TCP hole punching', 'tier' => 'local', 'value' => 'bool', 'min_client' => '1.5.0', 'default' => 'Y', 'source' => 'src/common.rs:1338', 'example' => 'N'],
        'enable-udp-punch' => [
            'label' => 'UDP hole punching', 'tier' => 'local', 'value' => 'bool',
            'min_client' => '1.4.1',
            'default' => 'N', 'default_note' => 'On by default only against the public server; with a self-hosted server an empty value behaves as N.',
            'source' => 'src/common.rs:1366', 'example' => 'Y',
        ],
        'enable-ipv6-punch' => [
            'label' => 'IPv6 hole punching', 'tier' => 'local', 'value' => 'bool',
            'min_client' => '1.4.1',
            'default' => 'N', 'default_note' => 'On by default only against the public server; with a self-hosted server an empty value behaves as N.',
            'source' => 'src/common.rs:1367', 'example' => 'Y',
        ],
        'enable-port-forward-mux' => ['label' => 'Port-forward multiplexing', 'tier' => 'local', 'value' => 'bool', 'min_client' => '1.5.0', 'default' => 'Y', 'source' => 'src/port_forward.rs:585', 'example' => 'N'],
        'enable-webrtc' => [
            'label' => 'WebRTC', 'tier' => 'local', 'value' => 'bool',
            'min_client' => '1.5.0',
            'default' => 'N', 'default_note' => 'On by default only against the public server; with a self-hosted server an empty value behaves as N.',
            'source' => 'src/common.rs:1368', 'example' => 'Y',
        ],
        'relay-fallback-delay' => [
            'label' => 'Relay fallback delay (seconds)', 'tier' => 'local', 'value' => 'number',
            'min_client' => '1.5.0',
            'note' => 'How long an established relay connection waits for a direct WebRTC connection; the client default is 2.5.',
            'default' => '2.5', 'default_note' => 'Seconds; unparseable, zero or negative values mean 2.5.',
            'source' => 'src/client.rs:644', 'example' => '5',
        ],
        'touch-mode' => [
            'label' => 'Touch mode', 'tier' => 'local', 'value' => 'bool',
            'min_client' => '<=1.2.0',
            'note' => 'Also a display default (it is in KEYS_DISPLAY_SETTINGS too); the local value wins when both are set.',
            'default' => 'N', 'default_note' => 'Empty means the per-session value, which is off unless set.',
            'source' => 'flutter/lib/models/model.dart:1406', 'example' => 'Y',
        ],
        'show-virtual-mouse' => ['label' => 'Show the virtual mouse', 'tier' => 'local', 'value' => 'bool', 'min_client' => '1.4.3', 'default' => 'N', 'source' => 'flutter/lib/models/model.dart:1905', 'example' => 'Y'],
        'show-virtual-joystick' => ['label' => 'Show the virtual joystick', 'tier' => 'local', 'value' => 'bool', 'min_client' => '1.4.3', 'default' => 'N', 'source' => 'flutter/lib/models/model.dart:1910', 'example' => 'Y'],
        'enable-flutter-http-on-rust' => [
            'label' => 'Route Flutter HTTP through Rust', 'tier' => 'local', 'value' => 'bool',
            'min_client' => '1.4.4',
            'default' => 'Y', 'source' => 'flutter/lib/utils/http_service.dart:24', 'example' => 'N',
        ],
        'allow-ask-for-note' => ['label' => 'Allow asking for a note', 'tier' => 'local', 'value' => 'bool', 'min_client' => '1.4.4', 'default' => 'N', 'source' => 'flutter/lib/common/widgets/dialog.dart:1606', 'example' => 'Y'],

        // -------------------------------------------------------------------------------------
        // display — KEYS_DISPLAY_SETTINGS: UserDefaultConfig.options, RustDesk_default.toml
        // [options]. Defaults for new sessions (the viewer side); peers with their own
        // peers/<id>.toml keep their value. `touch-mode` is listed once, under local.
        // -------------------------------------------------------------------------------------
        'view_only' => ['label' => 'View only', 'tier' => 'display', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:2266', 'example' => 'Y'],
        'show_monitors_toolbar' => [
            'label' => 'Show the monitors toolbar', 'tier' => 'display', 'value' => 'bool',
            'min_client' => '<=1.2.0',
            'default' => 'N', 'source' => 'flutter/lib/desktop/widgets/remote_toolbar.dart:1079', 'example' => 'Y',
        ],
        'collapse_toolbar' => ['label' => 'Collapse the toolbar', 'tier' => 'display', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'N', 'source' => 'flutter/lib/desktop/widgets/remote_toolbar.dart:282', 'example' => 'Y'],
        'show_remote_cursor' => ['label' => 'Show the remote cursor', 'tier' => 'display', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:2197', 'example' => 'Y'],
        'follow_remote_cursor' => ['label' => 'Follow the remote cursor', 'tier' => 'display', 'value' => 'bool', 'min_client' => '1.2.4', 'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:2203', 'example' => 'Y'],
        'follow_remote_window' => ['label' => 'Follow the remote window', 'tier' => 'display', 'value' => 'bool', 'min_client' => '1.2.4', 'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:2210', 'example' => 'Y'],
        'zoom-cursor' => ['label' => 'Zoom the remote cursor', 'tier' => 'display', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'N', 'source' => 'flutter/lib/common/shared_state.dart:351', 'example' => 'Y'],
        'show_quality_monitor' => ['label' => 'Show the quality monitor', 'tier' => 'display', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:2216', 'example' => 'Y'],
        'disable_audio' => ['label' => 'Mute remote audio', 'tier' => 'display', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:2222', 'example' => 'Y'],
        'enable-file-copy-paste' => [
            'label' => 'Enable file copy & paste', 'tier' => 'display', 'value' => 'bool',
            'min_client' => '1.2.5',
            'default' => 'Y', 'default_note' => 'The only display bool that is on when unset.',
            'source' => 'libs/hbb_common/src/config.rs:2541', 'example' => 'N',
        ],
        'disable_clipboard' => ['label' => 'Disable clipboard sync', 'tier' => 'display', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:2234', 'example' => 'Y'],
        'lock_after_session_end' => ['label' => 'Lock the remote host after the session', 'tier' => 'display', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:2240', 'example' => 'Y'],
        'privacy_mode' => ['label' => 'Privacy mode', 'tier' => 'display', 'value' => 'bool', 'min_client' => '<=1.2.0', 'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:2252', 'example' => 'Y'],
        'i444' => [
            'label' => 'I444 colour (4:4:4)', 'tier' => 'display', 'value' => 'bool',
            'min_client' => '1.2.4',
            'default' => 'N', 'default_note' => 'Read as `== "Y"`, so only an explicit Y turns it on.',
            'source' => 'libs/scrap/src/common/codec.rs:841', 'example' => 'Y',
        ],
        'reverse_mouse_wheel' => [
            'label' => 'Reverse mouse wheel', 'tier' => 'display', 'value' => 'bool',
            'min_client' => '1.2.3',
            'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:2110', 'example' => 'Y',
        ],
        'swap-left-right-mouse' => [
            'label' => 'Swap left and right mouse buttons', 'tier' => 'display', 'value' => 'bool',
            'min_client' => '1.2.4',
            'default' => 'N', 'default_note' => 'Read as an empty-or-not toggle, so only a stored value turns it on.',
            'source' => 'libs/hbb_common/src/config.rs:2149', 'example' => 'Y',
        ],
        'displays_as_individual_windows' => [
            'label' => 'Show each remote display in its own window', 'tier' => 'display', 'value' => 'bool',
            'min_client' => '1.2.4',
            'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:2115', 'example' => 'Y',
        ],
        'use_all_my_displays_for_the_remote_session' => [
            'label' => 'Use all my displays for the remote session', 'tier' => 'display', 'value' => 'bool',
            'min_client' => '1.2.4',
            'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:2120', 'example' => 'Y',
        ],
        'view_style' => [
            'label' => 'View style', 'tier' => 'display', 'value' => 'choice',
            'min_client' => '<=1.2.0',
            'choices' => ['original' => 'Original', 'adaptive' => 'Adaptive'],
            'default' => 'original', 'default_note' => 'Mobile controllers default to adaptive.',
            'source' => 'libs/hbb_common/src/config.rs:2526', 'example' => 'adaptive',
        ],
        'terminal-persistent' => ['label' => 'Keep terminal sessions open', 'tier' => 'display', 'value' => 'bool', 'min_client' => '1.4.1', 'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:2246', 'example' => 'Y'],
        'keyboard_mode' => [
            'label' => 'Keyboard mode', 'tier' => 'display', 'value' => 'choice',
            'min_client' => '1.2.4',
            'choices' => ['map' => 'Map', 'legacy' => 'Legacy', 'translate' => 'Translate'],
            'default' => 'map', 'source' => 'libs/hbb_common/src/config.rs:2527', 'example' => 'translate',
        ],
        'scroll_style' => [
            'label' => 'Scroll style', 'tier' => 'display', 'value' => 'choice',
            'min_client' => '<=1.2.0',
            'choices' => ['scrollauto' => 'Auto', 'scrolledge' => 'Edge', 'scrollbar' => 'Scrollbar'],
            'default' => 'scrollauto', 'source' => 'libs/hbb_common/src/config.rs:2530', 'example' => 'scrollbar',
        ],
        'edge-scroll-edge-thickness' => [
            'label' => 'Edge-scroll thickness', 'tier' => 'display', 'value' => 'number',
            'min_client' => '1.4.4',
            'note' => '20 to 150 pixels; the client clamps anything else to its default.',
            'default' => '100', 'default_note' => '20 to 150; anything else is replaced by 100.',
            'source' => 'libs/hbb_common/src/config.rs:2542', 'example' => '120',
        ],
        'image_quality' => [
            'label' => 'Image quality', 'tier' => 'display', 'value' => 'choice',
            'min_client' => '<=1.2.0',
            'choices' => ['balanced' => 'Balanced', 'best' => 'Best', 'low' => 'Low', 'custom' => 'Custom'],
            'default' => 'balanced', 'source' => 'libs/hbb_common/src/config.rs:2533', 'example' => 'best',
        ],
        'custom_image_quality' => [
            'label' => 'Custom image quality', 'tier' => 'display', 'value' => 'number',
            'min_client' => '<=1.2.0',
            'note' => '10 to 4095; used when the image quality is `custom`.',
            'default' => '50', 'default_note' => '10 to 4095; anything else is replaced by 50.',
            'source' => 'libs/hbb_common/src/config.rs:2539', 'example' => '100',
        ],
        'custom-fps' => [
            'label' => 'Custom frame rate', 'tier' => 'display', 'value' => 'number',
            'min_client' => '<=1.2.0',
            'note' => '5 to 120 frames per second.',
            'default' => '30', 'default_note' => '5 to 120; anything else is replaced by 30.',
            'source' => 'libs/hbb_common/src/config.rs:2540', 'example' => '60',
        ],
        'codec-preference' => [
            'label' => 'Codec preference', 'tier' => 'display', 'value' => 'choice',
            'min_client' => '<=1.2.0',
            'choices' => [
                'auto' => 'Auto', 'vp8' => 'VP8', 'vp9' => 'VP9', 'av1' => 'AV1', 'h264' => 'H.264', 'h265' => 'H.265',
            ],
            'default' => 'auto', 'default_note' => 'Anything else is replaced by auto.',
            'source' => 'libs/hbb_common/src/config.rs:2536', 'example' => 'h264',
        ],
        'sync-init-clipboard' => ['label' => 'Sync clipboard on connect', 'tier' => 'display', 'value' => 'bool', 'min_client' => '1.3.1', 'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:2280', 'example' => 'Y'],
        'trackpad-speed' => [
            'label' => 'Trackpad speed', 'tier' => 'display', 'value' => 'number',
            'min_client' => '1.4.0',
            'note' => '10 to 1000; 100 is the client default.',
            'default' => '100', 'default_note' => '10 to 1000; anything else is replaced by 100.',
            'source' => 'libs/hbb_common/src/config.rs:2543', 'example' => '150',
        ],

        // -------------------------------------------------------------------------------------
        // builtin — KEYS_BUILDIN_SETTINGS: BUILTIN_SETTINGS, in memory only. Filled from a custom
        // client's signed custom.txt; a strategy push and `--option` never reach it.
        // -------------------------------------------------------------------------------------
        'display-name' => [
            'label' => 'Display name', 'tier' => 'builtin', 'value' => 'text',
            'min_client' => '1.2.7',
            'default' => '', 'default_note' => 'Empty means the host name or the ID the client generates.',
            'source' => 'src/client.rs:3809', 'example' => 'Front desk PC',
        ],
        'avatar' => [
            'label' => 'Avatar', 'tier' => 'builtin', 'value' => 'text',
            'min_client' => '1.4.6',
            'default' => '', 'default_note' => 'Empty shows no avatar.',
            'source' => 'src/client.rs:3795', 'example' => 'https://example.com/avatar.png',
        ],
        'preset-device-group-name' => [
            'label' => 'Preset device group', 'tier' => 'builtin', 'value' => 'text',
            'min_client' => '1.3.8',
            'default' => '', 'default_note' => 'Empty means no preset group.',
            'source' => 'src/hbbs_http/sync.rs:175', 'example' => 'Reception',
        ],
        'preset-user-name' => [
            'label' => 'Preset username', 'tier' => 'builtin', 'value' => 'text',
            'min_client' => '1.2.7',
            'default' => '', 'default_note' => 'Empty means no preset username.',
            'source' => 'src/hbbs_http/sync.rs:167', 'example' => 'jdoe',
        ],
        'preset-strategy-name' => [
            'label' => 'Preset strategy name', 'tier' => 'builtin', 'value' => 'text',
            'min_client' => '1.2.7',
            'default' => '', 'default_note' => 'Empty means no preset strategy name.',
            'source' => 'src/hbbs_http/sync.rs:171', 'example' => 'Default strategy',
        ],
        'remove-preset-password-warning' => [
            'label' => 'Remove preset-password warning', 'tier' => 'builtin', 'value' => 'bool',
            'min_client' => '1.2.7',
            'default' => 'N', 'source' => 'flutter/lib/common.dart:3893', 'example' => 'Y',
        ],
        'hide-general-settings' => ['label' => 'Hide general settings', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.5.0', 'default' => 'N', 'source' => 'flutter/lib/desktop/pages/desktop_setting_page.dart:67', 'example' => 'Y'],
        'hide-security-settings' => ['label' => 'Hide security settings', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.2.7', 'default' => 'N', 'source' => 'flutter/lib/desktop/pages/desktop_setting_page.dart:72', 'example' => 'Y'],
        'hide-network-settings' => ['label' => 'Hide network settings', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.2.7', 'default' => 'N', 'source' => 'flutter/lib/desktop/pages/desktop_setting_page.dart:75', 'example' => 'Y'],
        'hide-server-settings' => ['label' => 'Hide server settings', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.2.7', 'default' => 'N', 'source' => 'flutter/lib/desktop/pages/desktop_setting_page.dart:1842', 'example' => 'Y'],
        'hide-proxy-settings' => ['label' => 'Hide proxy settings', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.2.7', 'default' => 'N', 'source' => 'flutter/lib/desktop/pages/desktop_setting_page.dart:1844', 'example' => 'Y'],
        'hide-remote-printer-settings' => ['label' => 'Hide remote-printer settings', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.4.0', 'default' => 'N', 'source' => 'flutter/lib/desktop/pages/desktop_setting_page.dart:81', 'example' => 'Y'],
        'hide-websocket-settings' => ['label' => 'Hide WebSocket settings', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.4.0', 'default' => 'N', 'source' => 'flutter/lib/desktop/pages/desktop_setting_page.dart:1846', 'example' => 'Y'],
        'hide-stop-service' => ['label' => 'Hide "stop service"', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.4.7', 'default' => 'N', 'source' => 'flutter/lib/desktop/pages/desktop_setting_page.dart:502', 'example' => 'Y'],
        'hide-account-password-login' => ['label' => 'Hide account/password login', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.5.4', 'default' => 'N', 'source' => 'flutter/lib/common/widgets/login.dart:725', 'example' => 'Y'],
        'hide-view-camera-menu' => [
            'label' => 'Hide the "view camera" menu entry', 'tier' => 'builtin', 'value' => 'bool',
            'min_client' => '1.5.5',
            'default' => 'N', 'source' => 'flutter/lib/common.dart:4012', 'example' => 'Y',
        ],
        'hide-terminal-menu' => [
            'label' => 'Hide the "terminal" menu entry', 'tier' => 'builtin', 'value' => 'bool',
            'min_client' => '1.5.5',
            'default' => 'N', 'source' => 'flutter/lib/common.dart:4015', 'example' => 'Y',
        ],
        'hide-tcp-tunneling-menu' => [
            'label' => 'Hide the "TCP tunneling" menu entry', 'tier' => 'builtin', 'value' => 'bool',
            'min_client' => '1.5.5',
            'default' => 'N', 'source' => 'flutter/lib/common.dart:4018', 'example' => 'Y',
        ],
        'hide-toolbar-os-password' => ['label' => 'Hide the "OS password" toolbar entry', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.5.4', 'default' => 'N', 'source' => 'flutter/lib/common/widgets/toolbar.dart:481', 'example' => 'Y'],
        'hide-toolbar-send-clipboard-keystrokes' => ['label' => 'Hide "send clipboard as keystrokes"', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.5.4', 'default' => 'N', 'source' => 'flutter/lib/common/widgets/toolbar.dart:507', 'example' => 'Y'],
        'hide-toolbar-view-camera' => ['label' => 'Hide the "view camera" toolbar entry', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.5.4', 'default' => 'N', 'source' => 'flutter/lib/common/widgets/toolbar.dart:602', 'example' => 'Y'],
        'hide-toolbar-terminal' => ['label' => 'Hide the "terminal" toolbar entry', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.5.4', 'default' => 'N', 'source' => 'flutter/lib/common/widgets/toolbar.dart:610', 'example' => 'Y'],
        'hide-toolbar-tcp-tunneling' => ['label' => 'Hide the "TCP tunneling" toolbar entry', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.5.4', 'default' => 'N', 'source' => 'flutter/lib/common/widgets/toolbar.dart:618', 'example' => 'Y'],
        'hide-toolbar-switch-sides' => ['label' => 'Hide the "switch sides" toolbar entry', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.5.4', 'default' => 'N', 'source' => 'flutter/lib/common/widgets/toolbar.dart:713', 'example' => 'Y'],
        'hide-toolbar-screenshot' => ['label' => 'Hide the "screenshot" toolbar entry', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.5.4', 'default' => 'N', 'source' => 'flutter/lib/common/widgets/toolbar.dart:758', 'example' => 'Y'],
        'hide-toolbar-voice-call' => ['label' => 'Hide the "voice call" toolbar entry', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.5.4', 'default' => 'N', 'source' => 'flutter/lib/models/shortcut_model.dart:486', 'example' => 'Y'],
        'hide-toolbar-display-settings' => ['label' => 'Hide the "display settings" toolbar entry', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.5.4', 'default' => 'N', 'source' => 'flutter/lib/desktop/widgets/remote_toolbar.dart:839', 'example' => 'Y'],
        'hide-toolbar-keyboard-settings' => ['label' => 'Hide the "keyboard settings" toolbar entry', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.5.4', 'default' => 'N', 'source' => 'flutter/lib/desktop/widgets/remote_toolbar.dart:850', 'example' => 'Y'],
        'hide-username-on-card' => ['label' => 'Hide username on peer card', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.2.7', 'default' => 'N', 'source' => 'flutter/lib/common/widgets/peer_card.dart:253', 'example' => 'Y'],
        'hide-help-cards' => ['label' => 'Hide help cards', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.2.7', 'default' => 'N', 'source' => 'flutter/lib/desktop/pages/desktop_home_page.dart:602', 'example' => 'Y'],
        'default-connect-password' => [
            'label' => 'Default connect password (pre-set)', 'tier' => 'builtin', 'value' => 'text',
            'sensitive' => true,
            'min_client' => '1.2.7',
            'default' => '', 'default_note' => 'Empty means the client has no pre-set password.',
            'source' => 'src/client.rs:4739', 'example' => 'change-me',
        ],
        'hide-tray' => ['label' => 'Hide tray icon', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.3.0', 'default' => 'N', 'source' => 'src/tray.rs:13', 'example' => 'Y'],
        'one-way-clipboard-redirection' => ['label' => 'One-way clipboard (remote → local only)', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.3.1', 'default' => 'N', 'source' => 'src/server/connection.rs:2482', 'example' => 'Y'],
        'allow-logon-screen-password' => ['label' => 'Allow logon-screen password', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.3.1', 'default' => 'N', 'source' => 'src/server/connection.rs:3185', 'example' => 'Y'],
        'allow-deep-link-password' => ['label' => 'Allow password via deep link', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.4.7', 'default' => 'N', 'source' => 'flutter/lib/common.dart:2449', 'example' => 'Y'],
        'allow-deep-link-server-settings' => ['label' => 'Allow server settings via deep link', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.4.7', 'default' => 'N', 'source' => 'flutter/lib/common.dart:2427', 'example' => 'Y'],
        'one-way-file-transfer' => ['label' => 'One-way file transfer (receive only)', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.3.1', 'default' => 'N', 'source' => 'src/server/connection.rs:2498', 'example' => 'Y'],
        'allow-https-21114' => ['label' => 'Allow HTTPS on port 21114', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.3.9', 'default' => 'N', 'source' => 'src/common.rs:1289', 'example' => 'Y'],
        'allow-hostname-as-id' => ['label' => 'Allow hostname as ID', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.4.0', 'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:1192', 'example' => 'Y'],
        'register-device' => [
            'label' => 'Register device with the server', 'tier' => 'builtin', 'value' => 'bool',
            'min_client' => '1.4.1',
            'default' => 'Y', 'default_note' => 'Only the literal N turns registration off.',
            'source' => 'libs/hbb_common/src/config.rs:1329', 'example' => 'N',
        ],
        'hide-powered-by-me' => ['label' => 'Hide "powered by"', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.4.1', 'default' => 'N', 'source' => 'flutter/lib/common.dart:3774', 'example' => 'Y'],
        'main-window-always-on-top' => ['label' => 'Main window always on top', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.4.2', 'default' => 'N', 'source' => 'flutter/lib/main.dart:149', 'example' => 'Y'],
        'file-transfer-max-files' => [
            'label' => 'Max files per transfer request', 'tier' => 'builtin', 'value' => 'number',
            'min_client' => '1.4.5',
            'note' => 'A positive number caps one transfer request; 0 uses the client\'s own safe limit, and leaving the key out applies no explicit limit.',
            'default' => '', 'default_note' => 'Empty means no explicit limit.',
            'source' => 'src/ui_cm_interface.rs:88', 'example' => '100',
        ],
        'disable-change-permanent-password' => ['label' => 'Disable changing permanent password', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.4.5', 'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:1338', 'example' => 'Y'],
        'disable-change-id' => ['label' => 'Disable changing ID', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.4.5', 'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:1347', 'example' => 'Y'],
        'disable-unlock-pin' => ['label' => 'Disable the unlock PIN', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.4.5', 'default' => 'N', 'source' => 'libs/hbb_common/src/config.rs:1356', 'example' => 'Y'],
        'use-raw-tcp-for-api' => ['label' => 'Use raw TCP for the API', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.4.7', 'default' => 'N', 'source' => 'src/common.rs:1395', 'example' => 'Y'],
        'enable-perm-change-in-accept-window' => [
            'label' => 'Allow choosing permissions in the accept dialog', 'tier' => 'builtin', 'value' => 'bool',
            'min_client' => '1.4.7',
            'default' => 'Y', 'default_note' => 'Read through option2bool, so only an explicit N blocks it.',
            'source' => 'src/ui_cm_interface.rs:415', 'example' => 'N',
        ],
        'hide-elevate-button-in-accept-window' => ['label' => 'Hide the "elevate" button in the accept window', 'tier' => 'builtin', 'value' => 'bool', 'min_client' => '1.5.0', 'default' => 'N', 'source' => 'flutter/lib/desktop/pages/server_page.dart:1078', 'example' => 'Y'],
        'allow-command-line-settings-when-settings-disabled' => [
            'label' => 'Allow CLI settings even when settings are hidden', 'tier' => 'builtin', 'value' => 'bool',
            'min_client' => '1.4.7',
            'default' => 'N', 'source' => 'src/core_main.rs:898', 'example' => 'Y',
        ],
        'quit-button-text' => [
            'label' => 'Quit button label', 'tier' => 'builtin', 'value' => 'text',
            'min_client' => '1.5.4',
            'default' => '', 'default_note' => 'Empty keeps the translated default label.',
            'source' => 'flutter/lib/desktop/pages/desktop_home_page.dart:577', 'example' => 'Close',
        ],

        // -------------------------------------------------------------------------------------
        // other — not in any 1.5.5 key list, only in the 1.5.3+ deny-list
        // (BLOCKED_CONFIG_OPTIONS). No route below applies them; they are listed so an operator
        // is told why a value they set does nothing, and so the deny-list stays complete.
        // -------------------------------------------------------------------------------------
        'rendezvous-servers' => [
            'label' => 'Rendezvous servers', 'tier' => 'other', 'value' => 'text', 'deny_listed_since' => '1.5.3',
            'min_client' => '<=1.2.0',
            'default' => '', 'default_note' => 'Empty means the built-in public servers.',
            'source' => 'libs/hbb_common/src/config.rs:1109', 'example' => 'rd.example.com',
        ],
        '2fa' => [
            'label' => 'Two-factor authentication secret (TOTP)', 'tier' => 'other', 'value' => 'text',
            'sensitive' => true, 'deny_listed_since' => '1.5.3',
            'min_client' => '1.2.4',
            'default' => '', 'default_note' => 'Empty means two-factor authentication is off.',
            'source' => 'src/ui_interface.rs:1696', 'example' => 'change-me',
        ],
        'bot' => [
            'label' => 'Bot token', 'tier' => 'other', 'value' => 'text',
            'sensitive' => true, 'deny_listed_since' => '1.5.3',
            'min_client' => '1.2.7',
            'default' => '', 'default_note' => 'Empty means no bot.',
            'source' => 'src/auth_2fa.rs:154', 'example' => 'change-me',
        ],
        'stop-service' => [
            'label' => 'Stop the service', 'tier' => 'other', 'value' => 'bool',
            'deny_listed_since' => '1.5.3',
            'min_client' => '<=1.2.0',
            'note' => 'The client writes `Y` to stop the service and clears the value to start it again.',
            'default' => 'N', 'source' => 'src/rendezvous_mediator.rs:329', 'example' => 'Y',
        ],
        'reg_recovery' => [
            'label' => 'Windows registry recovery state', 'tier' => 'other', 'value' => 'text',
            'deny_listed_since' => '1.5.3',
            'min_client' => '1.2.4',
            'default' => '', 'default_note' => 'Not verified', 'source' => 'libs/base/src/config/keys.rs:19',
            'example' => 'connectivity',
        ],
    ],
];
