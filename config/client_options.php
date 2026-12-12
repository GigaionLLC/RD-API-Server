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
 *   3. classify each of those keys here — `tier`, `label`, `value` (and `choices` for a choice).
 *
 * Fields per key:
 *   - 'label' (required): the admin-facing name. Reused verbatim from config/strategy_options.php
 *     where the key is offered there, so the editor and the catalog never disagree.
 *   - 'tier' (required): settings | local | display | builtin | other (see above).
 *   - 'value' (required): bool | number | text | choice — how a builder should render it.
 *     'choice' always carries 'choices' (value => human label).
 *   - 'sensitive' (optional): the value is a credential. Never pre-fill it, never log it.
 *   - 'deny_listed_since' (optional): first client version that drops the key from a strategy
 *     push (`BLOCKED_CONFIG_OPTIONS`); set for every key in that list and nothing else.
 *   - 'min_client' (optional): the client release that introduced the key.
 *   - 'note' (optional): short, factual.
 */

return [
    'options' => [
        // -------------------------------------------------------------------------------------
        // settings — KEYS_SETTINGS: Config2.options, RustDesk2.toml [options].
        // Strategy-pushable unless deny-listed; `rustdesk --option` always reaches it.
        // -------------------------------------------------------------------------------------
        'access-mode' => ['label' => 'Permissions preset', 'tier' => 'settings', 'value' => 'choice', 'choices' => [
            '' => 'Custom (default)', 'full' => 'Full access', 'view' => 'View only',
        ]],
        'enable-keyboard' => ['label' => 'Enable keyboard/mouse', 'tier' => 'settings', 'value' => 'bool'],
        'enable-clipboard' => ['label' => 'Enable clipboard', 'tier' => 'settings', 'value' => 'bool'],
        'enable-file-transfer' => ['label' => 'Enable file transfer', 'tier' => 'settings', 'value' => 'bool'],
        'enable-camera' => ['label' => 'Enable camera', 'tier' => 'settings', 'value' => 'bool'],
        'enable-terminal' => ['label' => 'Enable terminal', 'tier' => 'settings', 'value' => 'bool'],
        'enable-remote-printer' => ['label' => 'Enable remote printer', 'tier' => 'settings', 'value' => 'bool'],
        'enable-audio' => ['label' => 'Enable audio', 'tier' => 'settings', 'value' => 'bool'],
        'enable-tunnel' => ['label' => 'Enable TCP tunneling', 'tier' => 'settings', 'value' => 'bool'],
        'enable-remote-restart' => ['label' => 'Enable remote restart', 'tier' => 'settings', 'value' => 'bool'],
        'enable-record-session' => ['label' => 'Enable recording session', 'tier' => 'settings', 'value' => 'bool'],
        'enable-block-input' => ['label' => 'Enable blocking user input', 'tier' => 'settings', 'value' => 'bool'],
        'enable-privacy-mode' => ['label' => 'Enable privacy mode', 'tier' => 'settings', 'value' => 'bool'],
        'allow-scope-violation-close' => ['label' => 'Allow closing on scope violation', 'tier' => 'settings', 'value' => 'bool'],
        'allow-scope-violation-alarm' => ['label' => 'Alarm on scope violation', 'tier' => 'settings', 'value' => 'bool'],
        'allow-remote-config-modification' => ['label' => 'Enable remote configuration modification', 'tier' => 'settings', 'value' => 'bool'],
        'allow-numeric-one-time-password' => ['label' => 'Numeric one-time password', 'tier' => 'settings', 'value' => 'bool'],
        'enable-lan-discovery' => ['label' => 'LAN discovery', 'tier' => 'settings', 'value' => 'bool'],
        'direct-server' => ['label' => 'Enable direct IP access', 'tier' => 'settings', 'value' => 'bool'],
        'direct-access-port' => ['label' => 'Direct access port', 'tier' => 'settings', 'value' => 'number'],
        'whitelist' => ['label' => 'IP whitelist (comma/space separated)', 'tier' => 'settings', 'value' => 'text'],
        'id-whitelist' => [
            'label' => 'Client-ID whitelist (comma separated)', 'tier' => 'settings', 'value' => 'text',
            'min_client' => '1.5.0',
        ],
        'allow-auto-disconnect' => ['label' => 'Auto-close on user inactivity', 'tier' => 'settings', 'value' => 'bool'],
        'auto-disconnect-timeout' => ['label' => 'Inactivity timeout (minutes)', 'tier' => 'settings', 'value' => 'number'],
        'allow-only-conn-window-open' => ['label' => 'Only allow connection if window open', 'tier' => 'settings', 'value' => 'bool'],
        'allow-auto-record-incoming' => ['label' => 'Automatically record incoming sessions', 'tier' => 'settings', 'value' => 'bool'],
        'windows-service-video-save-directory' => [
            'label' => 'Recording folder for the service (Windows)', 'tier' => 'settings', 'value' => 'text',
            'deny_listed_since' => '1.5.3',
        ],
        'enable-abr' => ['label' => 'Adaptive bitrate', 'tier' => 'settings', 'value' => 'bool'],
        'allow-remove-wallpaper' => ['label' => 'Remove wallpaper during session', 'tier' => 'settings', 'value' => 'bool'],
        'allow-always-software-render' => ['label' => 'Always software render', 'tier' => 'settings', 'value' => 'bool'],
        'enable-hwcodec' => ['label' => 'Hardware codec', 'tier' => 'settings', 'value' => 'bool'],
        'approve-mode' => ['label' => 'Approve mode', 'tier' => 'settings', 'value' => 'choice', 'choices' => [
            '' => 'Client default', 'password-click' => 'Password or click', 'password' => 'Password only', 'click' => 'Accept manually only',
        ]],
        'verification-method' => ['label' => 'Accept sessions via', 'tier' => 'settings', 'value' => 'choice', 'choices' => [
            '' => 'Client default', 'use-both-passwords' => 'Both passwords', 'use-temporary-password' => 'One-time password only', 'use-permanent-password' => 'Permanent password only',
        ]],
        'temporary-password-length' => ['label' => 'One-time password length', 'tier' => 'settings', 'value' => 'choice', 'choices' => [
            '' => 'Default (6)', '6' => '6', '8' => '8', '10' => '10',
        ]],
        'proxy-url' => ['label' => 'Proxy URL', 'tier' => 'settings', 'value' => 'text'],
        'proxy-username' => ['label' => 'Proxy username', 'tier' => 'settings', 'value' => 'text'],
        'proxy-password' => ['label' => 'Proxy password', 'tier' => 'settings', 'value' => 'text', 'sensitive' => true],
        'custom-rendezvous-server' => [
            'label' => 'Custom rendezvous (ID) server', 'tier' => 'settings', 'value' => 'text',
            'deny_listed_since' => '1.5.3',
        ],
        'api-server' => ['label' => 'API server', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3'],
        'api-idle-heartbeat-interval-seconds' => [
            'label' => 'Idle API heartbeat interval (seconds)', 'tier' => 'settings', 'value' => 'number',
            'min_client' => '1.5.4',
        ],
        'key' => ['label' => 'Server public key', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3'],
        'allow-websocket' => ['label' => 'Use WebSocket', 'tier' => 'settings', 'value' => 'bool', 'deny_listed_since' => '1.5.3'],
        'websocket-port' => ['label' => 'WebSocket port', 'tier' => 'settings', 'value' => 'number', 'deny_listed_since' => '1.5.3'],
        'preset-address-book-name' => ['label' => 'Preset address book name', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3'],
        'preset-address-book-tag' => ['label' => 'Preset address book tag', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3'],
        'preset-address-book-alias' => ['label' => 'Preset address book alias', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3'],
        'preset-address-book-password' => [
            'label' => 'Preset address book password', 'tier' => 'settings', 'value' => 'text',
            'sensitive' => true, 'deny_listed_since' => '1.5.3',
        ],
        'preset-address-book-note' => ['label' => 'Preset address book note', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3'],
        'preset-device-username' => ['label' => 'Preset device username', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3'],
        'preset-device-name' => ['label' => 'Preset device name', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3'],
        'preset-note' => ['label' => 'Preset device note', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3'],
        'enable-directx-capture' => ['label' => 'DirectX capture (Windows)', 'tier' => 'settings', 'value' => 'bool'],
        'enable-android-software-encoding-half-scale' => ['label' => 'Android half-scale software encoding', 'tier' => 'settings', 'value' => 'bool'],
        'enable-trusted-devices' => [
            'label' => 'Trusted devices (2FA)', 'tier' => 'settings', 'value' => 'bool',
            'deny_listed_since' => '1.5.3',
        ],
        'trusted-device-expiration-days' => [
            'label' => 'Trusted-device expiry (days)', 'tier' => 'settings', 'value' => 'number',
            'deny_listed_since' => '1.5.3',
        ],
        'relay-server' => ['label' => 'Relay server', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3'],
        'ice-servers' => ['label' => 'ICE servers (JSON)', 'tier' => 'settings', 'value' => 'text', 'deny_listed_since' => '1.5.3'],
        'disable-udp' => ['label' => 'Disable UDP', 'tier' => 'settings', 'value' => 'bool'],
        'allow-insecure-tls-fallback' => [
            'label' => 'Allow insecure TLS fallback', 'tier' => 'settings', 'value' => 'bool',
            'deny_listed_since' => '1.5.3',
        ],
        'keep-awake-during-incoming-sessions' => ['label' => 'Keep screen awake during incoming sessions', 'tier' => 'settings', 'value' => 'bool'],
        'allow-auto-update' => ['label' => 'Auto update', 'tier' => 'settings', 'value' => 'bool'],
        'allow-kcp-congestion-control' => ['label' => 'KCP congestion control', 'tier' => 'settings', 'value' => 'bool'],
        'allow-webrtc-congestion-control' => ['label' => 'WebRTC congestion control', 'tier' => 'settings', 'value' => 'bool'],
        'allow-drm-capture' => [
            'label' => 'DRM screen capture (Linux)', 'tier' => 'settings', 'value' => 'bool',
            'min_client' => '1.5.4',
        ],

        // -------------------------------------------------------------------------------------
        // local — KEYS_LOCAL_SETTINGS: LocalConfig.options, RustDesk_local.toml [options].
        // Per user (the controlling side); the client rewrites the whole file on any change.
        // -------------------------------------------------------------------------------------
        'theme' => ['label' => 'Theme', 'tier' => 'local', 'value' => 'text'],
        'lang' => [
            'label' => 'Language', 'tier' => 'local', 'value' => 'text',
            'note' => 'Locale code; `default` follows the system language.',
        ],
        'enable-confirm-closing-tabs' => ['label' => 'Confirm before closing tabs', 'tier' => 'local', 'value' => 'bool'],
        'allow-close-other-connections-on-remote-desktop-window-close' => [
            'label' => 'Close other connections when a session window closes', 'tier' => 'local', 'value' => 'bool',
            'min_client' => '1.5.5',
        ],
        'enable-open-new-connections-in-tabs' => ['label' => 'Open new connections in tabs', 'tier' => 'local', 'value' => 'bool'],
        'use-texture-render' => ['label' => 'Texture render', 'tier' => 'local', 'value' => 'bool'],
        'allow-d3d-render' => ['label' => 'Allow Direct3D render', 'tier' => 'local', 'value' => 'bool'],
        'sync-ab-with-recent-sessions' => ['label' => 'Sync address book with recent sessions', 'tier' => 'local', 'value' => 'bool'],
        'sync-ab-tags' => ['label' => 'Sync address book tags', 'tier' => 'local', 'value' => 'bool'],
        'filter-ab-by-intersection' => ['label' => 'Filter address book by intersection', 'tier' => 'local', 'value' => 'bool'],
        'remote-menubar-drag-left' => [
            'label' => 'Remote toolbar position on the left edge', 'tier' => 'local', 'value' => 'number',
            'note' => 'Fraction of the edge travel, 0 to 1.',
        ],
        'remote-menubar-drag-right' => [
            'label' => 'Remote toolbar position on the right edge', 'tier' => 'local', 'value' => 'number',
            'note' => 'Fraction of the edge travel, 0 to 1.',
        ],
        'hideAbTagsPanel' => ['label' => 'Hide the address-book tags panel', 'tier' => 'local', 'value' => 'bool'],
        'remoteMenubarState' => ['label' => 'Remote menubar state', 'tier' => 'local', 'value' => 'text'],
        'peer-sorting' => ['label' => 'Peer list sorting', 'tier' => 'local', 'value' => 'text'],
        'peer-tab-index' => ['label' => 'Selected peer tab', 'tier' => 'local', 'value' => 'number'],
        'peer-tab-order' => ['label' => 'Peer tab order', 'tier' => 'local', 'value' => 'text'],
        'peer-tab-visible' => ['label' => 'Visible peer tabs', 'tier' => 'local', 'value' => 'text'],
        'peer-card-ui-type' => ['label' => 'Peer card layout', 'tier' => 'local', 'value' => 'text'],
        'current-ab-name' => ['label' => 'Current address book', 'tier' => 'local', 'value' => 'text'],
        'disable-floating-window' => ['label' => 'Disable the floating window (Android)', 'tier' => 'local', 'value' => 'bool'],
        'floating-window-size' => [
            'label' => 'Floating window size (Android)', 'tier' => 'local', 'value' => 'number',
            'note' => 'Edge length in pixels.',
        ],
        'floating-window-untouchable' => ['label' => 'Floating window ignores touch (Android)', 'tier' => 'local', 'value' => 'bool'],
        'floating-window-transparency' => [
            'label' => 'Floating window transparency (Android)', 'tier' => 'local', 'value' => 'number',
            'note' => '0 to 10; the client divides it by 10.',
        ],
        'floating-window-svg' => ['label' => 'Floating window icon (Android)', 'tier' => 'local', 'value' => 'text'],
        'keep-screen-on' => ['label' => 'Keep the screen on', 'tier' => 'local', 'value' => 'bool'],
        'keep-awake-during-outgoing-sessions' => ['label' => 'Keep screen awake during outgoing sessions', 'tier' => 'local', 'value' => 'bool'],
        'disable-group-panel' => ['label' => 'Hide the group panel', 'tier' => 'local', 'value' => 'bool'],
        'disable-discovery-panel' => ['label' => 'Hide the discovery panel', 'tier' => 'local', 'value' => 'bool'],
        'pre-elevate-service' => ['label' => 'Pre-elevate the service', 'tier' => 'local', 'value' => 'bool'],
        'allow-remote-cm-modification' => ['label' => 'Allow modifying connection-manager', 'tier' => 'local', 'value' => 'bool'],
        'allow-sync-clipboard-between-sessions' => ['label' => 'Sync clipboard between sessions', 'tier' => 'local', 'value' => 'bool'],
        'enable-check-update' => ['label' => 'Check for software update on startup', 'tier' => 'local', 'value' => 'bool'],
        'printer-incomming-job-action' => ['label' => 'Incoming print job action', 'tier' => 'local', 'value' => 'text'],
        'allow-printer-auto-print' => ['label' => 'Print incoming jobs automatically', 'tier' => 'local', 'value' => 'bool'],
        'printer-selected-name' => ['label' => 'Selected printer', 'tier' => 'local', 'value' => 'text'],
        'allow-auto-record-outgoing' => ['label' => 'Automatically record outgoing sessions', 'tier' => 'local', 'value' => 'bool'],
        'hide-recording-button' => ['label' => 'Hide the recording button', 'tier' => 'local', 'value' => 'bool'],
        'video-save-directory' => ['label' => 'Recording folder (viewer)', 'tier' => 'local', 'value' => 'text'],
        'enable-tcp-punch' => ['label' => 'TCP hole punching', 'tier' => 'local', 'value' => 'bool'],
        'enable-udp-punch' => ['label' => 'UDP hole punching', 'tier' => 'local', 'value' => 'bool'],
        'enable-ipv6-punch' => ['label' => 'IPv6 hole punching', 'tier' => 'local', 'value' => 'bool'],
        'enable-port-forward-mux' => ['label' => 'Port-forward multiplexing', 'tier' => 'local', 'value' => 'bool'],
        'enable-webrtc' => ['label' => 'WebRTC', 'tier' => 'local', 'value' => 'bool'],
        'relay-fallback-delay' => [
            'label' => 'Relay fallback delay (seconds)', 'tier' => 'local', 'value' => 'number',
            'note' => 'How long an established relay connection waits for a direct WebRTC connection; the client default is 2.5.',
        ],
        'touch-mode' => [
            'label' => 'Touch mode', 'tier' => 'local', 'value' => 'bool',
            'note' => 'Also a display default (it is in KEYS_DISPLAY_SETTINGS too); the local value wins when both are set.',
        ],
        'show-virtual-mouse' => ['label' => 'Show the virtual mouse', 'tier' => 'local', 'value' => 'bool'],
        'show-virtual-joystick' => ['label' => 'Show the virtual joystick', 'tier' => 'local', 'value' => 'bool'],
        'enable-flutter-http-on-rust' => ['label' => 'Route Flutter HTTP through Rust', 'tier' => 'local', 'value' => 'bool'],
        'allow-ask-for-note' => ['label' => 'Allow asking for a note', 'tier' => 'local', 'value' => 'bool'],

        // -------------------------------------------------------------------------------------
        // display — KEYS_DISPLAY_SETTINGS: UserDefaultConfig.options, RustDesk_default.toml
        // [options]. Defaults for new sessions (the viewer side); peers with their own
        // peers/<id>.toml keep their value. `touch-mode` is listed once, under local.
        // -------------------------------------------------------------------------------------
        'view_only' => ['label' => 'View only', 'tier' => 'display', 'value' => 'bool'],
        'show_monitors_toolbar' => ['label' => 'Show the monitors toolbar', 'tier' => 'display', 'value' => 'bool'],
        'collapse_toolbar' => ['label' => 'Collapse the toolbar', 'tier' => 'display', 'value' => 'bool'],
        'show_remote_cursor' => ['label' => 'Show the remote cursor', 'tier' => 'display', 'value' => 'bool'],
        'follow_remote_cursor' => ['label' => 'Follow the remote cursor', 'tier' => 'display', 'value' => 'bool'],
        'follow_remote_window' => ['label' => 'Follow the remote window', 'tier' => 'display', 'value' => 'bool'],
        'zoom-cursor' => ['label' => 'Zoom the remote cursor', 'tier' => 'display', 'value' => 'bool'],
        'show_quality_monitor' => ['label' => 'Show the quality monitor', 'tier' => 'display', 'value' => 'bool'],
        'disable_audio' => ['label' => 'Mute remote audio', 'tier' => 'display', 'value' => 'bool'],
        'enable-file-copy-paste' => ['label' => 'Enable file copy & paste', 'tier' => 'display', 'value' => 'bool'],
        'disable_clipboard' => ['label' => 'Disable clipboard sync', 'tier' => 'display', 'value' => 'bool'],
        'lock_after_session_end' => ['label' => 'Lock the remote host after the session', 'tier' => 'display', 'value' => 'bool'],
        'privacy_mode' => ['label' => 'Privacy mode', 'tier' => 'display', 'value' => 'bool'],
        'i444' => ['label' => 'I444 colour (4:4:4)', 'tier' => 'display', 'value' => 'bool'],
        'reverse_mouse_wheel' => ['label' => 'Reverse mouse wheel', 'tier' => 'display', 'value' => 'bool'],
        'swap-left-right-mouse' => ['label' => 'Swap left and right mouse buttons', 'tier' => 'display', 'value' => 'bool'],
        'displays_as_individual_windows' => ['label' => 'Show each remote display in its own window', 'tier' => 'display', 'value' => 'bool'],
        'use_all_my_displays_for_the_remote_session' => ['label' => 'Use all my displays for the remote session', 'tier' => 'display', 'value' => 'bool'],
        'view_style' => [
            'label' => 'View style', 'tier' => 'display', 'value' => 'text',
            'note' => '`original` or `adaptive`.',
        ],
        'terminal-persistent' => ['label' => 'Keep terminal sessions open', 'tier' => 'display', 'value' => 'bool'],
        'keyboard_mode' => [
            'label' => 'Keyboard mode', 'tier' => 'display', 'value' => 'text',
            'note' => '`map`, `legacy` or `translate`.',
        ],
        'scroll_style' => [
            'label' => 'Scroll style', 'tier' => 'display', 'value' => 'text',
            'note' => '`scrollauto`, `scrolledge` or `scrollbar`.',
        ],
        'edge-scroll-edge-thickness' => [
            'label' => 'Edge-scroll thickness', 'tier' => 'display', 'value' => 'number',
            'note' => '20 to 150 pixels; the client clamps anything else to its default.',
        ],
        'image_quality' => [
            'label' => 'Image quality', 'tier' => 'display', 'value' => 'text',
            'note' => '`balanced`, `best`, `low` or `custom`.',
        ],
        'custom_image_quality' => [
            'label' => 'Custom image quality', 'tier' => 'display', 'value' => 'number',
            'note' => '10 to 4095; used when the image quality is `custom`.',
        ],
        'custom-fps' => [
            'label' => 'Custom frame rate', 'tier' => 'display', 'value' => 'number',
            'note' => '5 to 120 frames per second.',
        ],
        'codec-preference' => [
            'label' => 'Codec preference', 'tier' => 'display', 'value' => 'text',
            'note' => '`auto`, `vp8`, `vp9`, `av1`, `h264` or `h265`.',
        ],
        'sync-init-clipboard' => ['label' => 'Sync clipboard on connect', 'tier' => 'display', 'value' => 'bool'],
        'trackpad-speed' => [
            'label' => 'Trackpad speed', 'tier' => 'display', 'value' => 'number',
            'note' => '10 to 1000; 100 is the client default.',
        ],

        // -------------------------------------------------------------------------------------
        // builtin — KEYS_BUILDIN_SETTINGS: BUILTIN_SETTINGS, in memory only. Filled from a custom
        // client's signed custom.txt; a strategy push and `--option` never reach it.
        // -------------------------------------------------------------------------------------
        'display-name' => ['label' => 'Display name', 'tier' => 'builtin', 'value' => 'text'],
        'avatar' => ['label' => 'Avatar', 'tier' => 'builtin', 'value' => 'text'],
        'preset-device-group-name' => ['label' => 'Preset device group', 'tier' => 'builtin', 'value' => 'text'],
        'preset-user-name' => ['label' => 'Preset username', 'tier' => 'builtin', 'value' => 'text'],
        'preset-strategy-name' => ['label' => 'Preset strategy name', 'tier' => 'builtin', 'value' => 'text'],
        'remove-preset-password-warning' => ['label' => 'Remove preset-password warning', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-general-settings' => ['label' => 'Hide general settings', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-security-settings' => ['label' => 'Hide security settings', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-network-settings' => ['label' => 'Hide network settings', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-server-settings' => ['label' => 'Hide server settings', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-proxy-settings' => ['label' => 'Hide proxy settings', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-remote-printer-settings' => ['label' => 'Hide remote-printer settings', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-websocket-settings' => ['label' => 'Hide WebSocket settings', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-stop-service' => ['label' => 'Hide "stop service"', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-account-password-login' => ['label' => 'Hide account/password login', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-view-camera-menu' => [
            'label' => 'Hide the "view camera" menu entry', 'tier' => 'builtin', 'value' => 'bool',
            'min_client' => '1.5.5',
        ],
        'hide-terminal-menu' => [
            'label' => 'Hide the "terminal" menu entry', 'tier' => 'builtin', 'value' => 'bool',
            'min_client' => '1.5.5',
        ],
        'hide-tcp-tunneling-menu' => [
            'label' => 'Hide the "TCP tunneling" menu entry', 'tier' => 'builtin', 'value' => 'bool',
            'min_client' => '1.5.5',
        ],
        'hide-toolbar-os-password' => ['label' => 'Hide the "OS password" toolbar entry', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-toolbar-send-clipboard-keystrokes' => ['label' => 'Hide "send clipboard as keystrokes"', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-toolbar-view-camera' => ['label' => 'Hide the "view camera" toolbar entry', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-toolbar-terminal' => ['label' => 'Hide the "terminal" toolbar entry', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-toolbar-tcp-tunneling' => ['label' => 'Hide the "TCP tunneling" toolbar entry', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-toolbar-switch-sides' => ['label' => 'Hide the "switch sides" toolbar entry', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-toolbar-screenshot' => ['label' => 'Hide the "screenshot" toolbar entry', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-toolbar-voice-call' => ['label' => 'Hide the "voice call" toolbar entry', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-toolbar-display-settings' => ['label' => 'Hide the "display settings" toolbar entry', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-toolbar-keyboard-settings' => ['label' => 'Hide the "keyboard settings" toolbar entry', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-username-on-card' => ['label' => 'Hide username on peer card', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-help-cards' => ['label' => 'Hide help cards', 'tier' => 'builtin', 'value' => 'bool'],
        'default-connect-password' => [
            'label' => 'Default connect password (pre-set)', 'tier' => 'builtin', 'value' => 'text',
            'sensitive' => true,
        ],
        'hide-tray' => ['label' => 'Hide tray icon', 'tier' => 'builtin', 'value' => 'bool'],
        'one-way-clipboard-redirection' => ['label' => 'One-way clipboard (remote → local only)', 'tier' => 'builtin', 'value' => 'bool'],
        'allow-logon-screen-password' => ['label' => 'Allow logon-screen password', 'tier' => 'builtin', 'value' => 'bool'],
        'allow-deep-link-password' => ['label' => 'Allow password via deep link', 'tier' => 'builtin', 'value' => 'bool'],
        'allow-deep-link-server-settings' => ['label' => 'Allow server settings via deep link', 'tier' => 'builtin', 'value' => 'bool'],
        'one-way-file-transfer' => ['label' => 'One-way file transfer (receive only)', 'tier' => 'builtin', 'value' => 'bool'],
        'allow-https-21114' => ['label' => 'Allow HTTPS on port 21114', 'tier' => 'builtin', 'value' => 'bool'],
        'allow-hostname-as-id' => ['label' => 'Allow hostname as ID', 'tier' => 'builtin', 'value' => 'bool'],
        'register-device' => ['label' => 'Register device with the server', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-powered-by-me' => ['label' => 'Hide "powered by"', 'tier' => 'builtin', 'value' => 'bool'],
        'main-window-always-on-top' => ['label' => 'Main window always on top', 'tier' => 'builtin', 'value' => 'bool'],
        'file-transfer-max-files' => [
            'label' => 'Max files per transfer (0 = unlimited)', 'tier' => 'builtin', 'value' => 'number',
            'note' => 'A positive number caps one transfer request; 0 uses the client\'s own safe limit, and leaving the key out applies no explicit limit.',
        ],
        'disable-change-permanent-password' => ['label' => 'Disable changing permanent password', 'tier' => 'builtin', 'value' => 'bool'],
        'disable-change-id' => ['label' => 'Disable changing ID', 'tier' => 'builtin', 'value' => 'bool'],
        'disable-unlock-pin' => ['label' => 'Disable the unlock PIN', 'tier' => 'builtin', 'value' => 'bool'],
        'use-raw-tcp-for-api' => ['label' => 'Use raw TCP for the API', 'tier' => 'builtin', 'value' => 'bool'],
        'enable-perm-change-in-accept-window' => ['label' => 'Allow choosing permissions in the accept dialog', 'tier' => 'builtin', 'value' => 'bool'],
        'hide-elevate-button-in-accept-window' => ['label' => 'Hide the "elevate" button in the accept window', 'tier' => 'builtin', 'value' => 'bool'],
        'allow-command-line-settings-when-settings-disabled' => ['label' => 'Allow CLI settings even when settings are hidden', 'tier' => 'builtin', 'value' => 'bool'],
        'quit-button-text' => ['label' => 'Quit button label', 'tier' => 'builtin', 'value' => 'text'],

        // -------------------------------------------------------------------------------------
        // other — not in any 1.5.5 key list, only in the 1.5.3+ deny-list
        // (BLOCKED_CONFIG_OPTIONS). No route below applies them; they are listed so an operator
        // is told why a value they set does nothing, and so the deny-list stays complete.
        // -------------------------------------------------------------------------------------
        'rendezvous-servers' => ['label' => 'Rendezvous servers', 'tier' => 'other', 'value' => 'text', 'deny_listed_since' => '1.5.3'],
        '2fa' => [
            'label' => 'Two-factor authentication secret (TOTP)', 'tier' => 'other', 'value' => 'text',
            'sensitive' => true, 'deny_listed_since' => '1.5.3',
        ],
        'bot' => [
            'label' => 'Bot token', 'tier' => 'other', 'value' => 'text',
            'sensitive' => true, 'deny_listed_since' => '1.5.3',
        ],
        'stop-service' => [
            'label' => 'Stop the service', 'tier' => 'other', 'value' => 'bool',
            'deny_listed_since' => '1.5.3',
            'note' => 'The client writes `Y` to stop the service and clears the value to start it again.',
        ],
        'reg_recovery' => ['label' => 'Windows registry recovery state', 'tier' => 'other', 'value' => 'text', 'deny_listed_since' => '1.5.3'],
    ],
];
