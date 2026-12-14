<?php

use App\Support\ClientOptionCatalog;

/*
 * RustDesk server settings consumed by the client API layer.
 * All values are overridable via environment variables so deployments need no code change.
 * These map to what the RustDesk client expects from its API server (see
 * docs/modernization/02-client-api-contract.md).
 */

return [

    // Public-facing server endpoints handed to clients (web client config, deploy helper).
    'id_server' => env('RUSTDESK_ID_SERVER', '127.0.0.1:21116'),
    'relay_server' => env('RUSTDESK_RELAY_SERVER', '127.0.0.1:21117'),
    'api_server' => env('RUSTDESK_API_SERVER', 'http://127.0.0.1:8080'),

    // The RustDesk PUBLIC key — the contents of `id_ed25519.pub`, not `id_ed25519`.
    //
    // `RUSTDESK_PUBLIC_KEY` says which half belongs here, because the two files sit beside
    // each other with near-identical names and the wrong one is easy to grab. It is not a
    // rename: `RUSTDESK_KEY` is the conventional spelling across the RustDesk ecosystem and
    // keeps working indefinitely. Breaking it would fail silently — an unset key disables
    // peer verification rather than raising anything — which is the worst way for an
    // upgrade to go wrong.
    //
    // Either half is accepted and only the public one is ever used or distributed; see
    // App\Services\ServerKeyService.
    'key' => env('RUSTDESK_PUBLIC_KEY', env('RUSTDESK_KEY', '')),
    'key_file' => env('RUSTDESK_PUBLIC_KEY_FILE', env('RUSTDESK_KEY_FILE', '')),

    /*
     * WebSocket endpoints for the browser remote-desktop viewer.
     *
     * hbbs binds rendezvous+2 (21118) and hbbr binds relay+2 (21119) unconditionally, but
     * both speak plain ws only. An https console therefore CANNOT reach them directly:
     * the browser blocks ws:// from a secure page. Put a TLS terminator in front and set
     * these to its wss URLs — see docs/web-client-deployment.md for nginx and Caddy.
     *
     * Leave empty to derive ws://<id_server host>:21118 and :21119, which only works when
     * the console itself is served over http (localhost during development).
     */
    'web_client' => [
        // Explicit wss endpoints, for a deployment that terminates TLS in front of hbbs
        // and hbbr itself. These always win.
        'ws_id_url' => env('RUSTDESK_WS_ID_URL', ''),
        'ws_relay_url' => env('RUSTDESK_WS_RELAY_URL', ''),

        // Or let this container carry the WebSocket. Set both to the hbbs and hbbr
        // WebSocket ports as reachable from here — on a Compose network that is the
        // service name, e.g. `hbbs:21118` and `hbbr:21119` — and the runtime proxies
        // /ws/id and /ws/relay to them on the console's own hostname and certificate.
        // Nothing else needs configuring: the endpoints are derived from APP_URL.
        //
        // The trade-off is that relayed session video then passes through this container,
        // which is otherwise never in the media path. See docs/web-client-deployment.md.
        'ws_id_upstream' => trim((string) env('RUSTDESK_WS_ID_UPSTREAM', '')),
        'ws_relay_upstream' => trim((string) env('RUSTDESK_WS_RELAY_UPSTREAM', '')),
    ],

    // Server-command targets (ports the API talks to on hbbs/hbbr).
    'id_server_port' => (int) env('RUSTDESK_ID_SERVER_PORT', 21116),
    'relay_server_port' => (int) env('RUSTDESK_RELAY_SERVER_PORT', 21117),

    // Heartbeat / Strategy push.
    'heartbeat' => [
        // Seconds without a heartbeat before a device is shown offline. A strategy that stretches the
        // client's idle heartbeat (`api-idle-heartbeat-interval-seconds`, RustDesk 1.5.4+) widens
        // this per device to two intervals plus 30 s (App\Services\DeviceOnlineStatus).
        'offline_after' => (int) env('RUSTDESK_OFFLINE_AFTER', 120),
    ],

    // The oldest RustDesk client this deployment supports. Advisory only: a device below it still
    // heartbeats, signs in and receives its strategy (blocking them would lock out a fleet
    // mid-upgrade), but the console badges it, filters it, and the Setup guide step completes only
    // when no device reports an older version.
    //
    // The default is ClientOptionCatalog::SUPPORTED_FLOOR, the single source of truth shared with
    // the "needs a newer client" badges on the Strategy editor, so the floor cannot drift from
    // docs/compatibility.md. There are no legacy endpoints for pre-floor clients (for example
    // `GET /api/ab`); see docs/compatibility.md, "Minimum supported client".
    'min_client_version' => env('RUSTDESK_MIN_CLIENT_VERSION', ClientOptionCatalog::SUPPORTED_FLOOR),

    /*
     * Ask hbbs which peers it has registered, and combine that with the heartbeat
     * (App\Support\Rendezvous\HbbsPresence, App\Services\DeviceOnlineStatus).
     *
     * Off by default. The query travels to `RUSTDESK_ID_SERVER` port − 1 — 21115 for the
     * stock 21116 — and runs while a device page renders, so it is only worth turning on
     * when this container can actually reach the ID server, and only if the extra evidence
     * matters: a device that hbbs still has registered is online even when it has not
     * heartbeated here.
     *
     * Every timeout is short on purpose and the budget is the whole call, not one chunk: a
     * page waits at most this long for presence before the heartbeat answers alone.
     */
    'hbbs_presence' => [
        'enabled' => (bool) env('RUSTDESK_HBBS_PRESENCE', false),
        // How long an answer — or a failure — is reused before hbbs is asked again.
        'ttl_seconds' => max(1, (int) env('RUSTDESK_HBBS_PRESENCE_TTL_SECONDS', 30)),
        // Peers per request; each one costs 1 bit in the response bitmap.
        'chunk_size' => max(1, (int) env('RUSTDESK_HBBS_PRESENCE_CHUNK_SIZE', 128)),
        'connect_timeout' => (float) env('RUSTDESK_HBBS_PRESENCE_CONNECT_TIMEOUT', 0.4),
        'read_timeout' => (float) env('RUSTDESK_HBBS_PRESENCE_READ_TIMEOUT', 0.5),
        'budget_seconds' => (float) env('RUSTDESK_HBBS_PRESENCE_BUDGET_SECONDS', 1.0),
    ],

    /*
     * The end-to-end relay check on the diagnostics page
     * (App\Services\RelayProbeService): pair two connections through hbbr with a fresh uuid
     * and prove bytes cross. Triggered by an administrator, never by a page render.
     */
    'relay_probe' => [
        // Loopback relays are refused. hbbs and hbbr treat a non-WebSocket loopback TCP
        // connection as their unauthenticated command console (docs/web-client-deployment.md
        // §7), so probing one is a thing to opt into deliberately, not a default.
        'allow_loopback' => (bool) env('RUSTDESK_RELAY_PROBE_ALLOW_LOOPBACK', false),
        'connect_timeout' => (float) env('RUSTDESK_RELAY_PROBE_CONNECT_TIMEOUT', 1.0),
        'pair_timeout' => (float) env('RUSTDESK_RELAY_PROBE_PAIR_TIMEOUT', 1.5),
        // Checks allowed per administrator per minute. Each one opens two TCP connections
        // to the relay and waits for a round trip.
        'per_minute' => max(1, (int) env('RUSTDESK_RELAY_PROBE_PER_MINUTE', 6)),
    ],

    // Device onboarding.
    'devices' => [
        // When true, unknown devices get ID_NOT_FOUND from /api/sysinfo until deployed/approved.
        'require_deployment' => (bool) env('RUSTDESK_REQUIRE_DEPLOYMENT', true),
        // Legacy unauthenticated registration is an explicit opt-in and remains bounded below.
        'auto_register' => (bool) env('RUSTDESK_AUTO_REGISTER', false),
        'auto_registration' => [
            'per_ip_per_minute' => (int) env('RUSTDESK_AUTO_REGISTER_PER_IP_PER_MINUTE', 30),
            'global_per_minute' => (int) env('RUSTDESK_AUTO_REGISTER_GLOBAL_PER_MINUTE', 100),
            'max_devices' => (int) env('RUSTDESK_AUTO_REGISTER_MAX_DEVICES', 5000),
        ],
        // When true, new/ungrouped devices auto-join a default device group (promoting the
        // oldest group, or creating a "Default" one) so they never sit in "None".
        'auto_default_group' => (bool) env('RUSTDESK_AUTO_DEFAULT_GROUP', true),
        // Lifetime of a newly created deploy token when the creator leaves "Expires at" empty
        // (0 = never expires). Existing tokens keep the expiry they were created with.
        'deploy_token_ttl_days' => max(0, (int) env('RUSTDESK_DEPLOY_TOKEN_TTL_DAYS', 365)),
    ],

    // Whether the personal (non-shared) address book API is enabled.
    'personal_address_book' => (bool) env('RUSTDESK_PERSONAL_AB', true),

    // Max peers allowed per address book (0 = unlimited). Enforced on peer-add across the
    // client API, the admin manager and /api/v1, and surfaced to the client as max_peer_one_ab.
    'ab_max_peers' => (int) env('RUSTDESK_AB_MAX_PEERS', 0),

    // Bearer token lifetime for the client API (account login tokens).
    'token_ttl_days' => (int) env('RUSTDESK_TOKEN_TTL_DAYS', 90),

    // Brute-force ceiling per account name, across all source addresses, shared by the client
    // login and the admin console login (App\Support\LoginThrottle). Failed first-factor attempts
    // beyond the limit within the window are refused before any password or LDAP check.
    // 0 disables the per-account ceiling (the per-address limits still apply).
    // trusted_network_days: a network (IPv4 /24, IPv6 /64) the account fully signed in from within
    // this many days is exempt from the per-account ceiling, so a stranger cannot lock the real
    // user out; per-address limits still apply there. 0 = no exemption.
    // second_factor_*: one per-user budget for 2FA codes (TOTP, recovery, emailed login code),
    // shared by the console challenge and the client API; counted before the code is checked.
    // 0 disables the budget (per-challenge and per-address limits still apply).
    'login' => [
        'account_max_failures' => (int) env('RUSTDESK_LOGIN_ACCOUNT_MAX_FAILURES', 20),
        'account_decay_minutes' => (int) env('RUSTDESK_LOGIN_ACCOUNT_DECAY_MINUTES', 15),
        'trusted_network_days' => (int) env('RUSTDESK_LOGIN_TRUSTED_NETWORK_DAYS', 30),
        'second_factor_max_attempts' => (int) env('RUSTDESK_LOGIN_2FA_MAX_ATTEMPTS', 10),
        'second_factor_decay_minutes' => (int) env('RUSTDESK_LOGIN_2FA_DECAY_MINUTES', 15),
    ],

    // Per-address limit for the unauthenticated device endpoints (heartbeat, sysinfo, audit
    // ingestion, deploy/cli enrolment). Clients heartbeat every few seconds and many can share
    // one NAT address, so the default is generous. Requests per minute per IPv4 address / IPv6
    // /64; 0 disables the limiter.
    'device_api_per_minute' => (int) env('RUSTDESK_DEVICE_API_PER_MINUTE', 6000),

    // Outer per-address flood ceiling for /api/audit/* (requests per minute). It sits above the
    // fine-grained audit_ingestion limits below, which stay the normal path; 0 disables.
    'audit_api_per_minute' => (int) env('RUSTDESK_AUDIT_API_PER_MINUTE', 15000),

    // Prometheus /metrics endpoint. Empty = disabled (404). When set, scrapers must send
    // `Authorization: Bearer <token>`.
    'metrics_token' => env('RUSTDESK_METRICS_TOKEN', ''),

    // Delete audit rows (connection / file / sign-in logs, alarms, SSO role-sync log) older than
    // this many days. 0 = keep forever. A connection whose session is still open is never pruned.
    // Pruned daily by the scheduled `audit:prune` command.
    'audit_retention_days' => (int) env('RUSTDESK_AUDIT_RETENTION_DAYS', 180),

    // Admin console action audit (who opened/changed what in the console). 0 = keep forever.
    'console_audit_retention_days' => (int) env('RUSTDESK_CONSOLE_AUDIT_RETENTION_DAYS', 365),

    // Outgoing mail log (may hold message bodies). 0 = keep forever.
    'mail_log_retention_days' => (int) env('RUSTDESK_MAIL_LOG_RETENTION_DAYS', 90),

    // Dead credentials and one-time records (expired/revoked client tokens, used or expired
    // verification codes, expired share links, expired never-used deploy tokens, stale OIDC
    // sign-in states) are deleted this many days after they stopped working. Pruned daily by
    // `rd:prune-expired`. Kept for a short while so an admin can still inspect recent activity.
    'expired_record_grace_days' => max(0, (int) env('RUSTDESK_EXPIRED_RECORD_GRACE_DAYS', 7)),

    // Outbound webhooks are restricted to standard web ports by default. Add a public custom
    // HTTP(S) port here only when a deployment intentionally needs it.
    'webhooks' => [
        'allowed_ports' => array_map(
            'intval',
            explode(',', (string) env('RUSTDESK_WEBHOOK_ALLOWED_PORTS', '80,443'))
        ),
    ],

    // Generic OIDC discovery/token/userinfo calls require HTTPS and, by default, a globally
    // routable address. Standard TLS port 443 is allowed by default; list an additional public
    // port only when an IdP needs it.
    //
    // A self-hosted identity provider on a LAN, VPN, or container network is supported through
    // the two opt-ins below, both off by default so the boundary stays closed unless an
    // operator deliberately relaxes it. Every trusted address is an address a compromised or
    // spoofed provider could aim this server at, and the token endpoint receives the client
    // secret, so list the narrowest range that covers the provider. Loopback, link-local,
    // multicast, NAT64/6to4/Teredo, and cloud instance-metadata addresses are refused in every
    // mode and cannot be overridden.
    'oidc' => [
        'allowed_ports' => array_map(
            'intval',
            explode(',', (string) env('RUSTDESK_OIDC_ALLOWED_PORTS', '443'))
        ),

        // Comma-separated CIDR ranges, or bare addresses for a single host. Empty means only
        // globally routable addresses are accepted.
        'allowed_networks' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('RUSTDESK_OIDC_ALLOWED_NETWORKS', ''))
        ))),

        // Shorthand for the RFC 1918 ranges plus IPv6 unique-local space. An explicit
        // allowed_networks entry is narrower and preferred.
        'allow_private_networks' => (bool) env('RUSTDESK_OIDC_ALLOW_PRIVATE_NETWORKS', false),
    ],

    // Identity-provider group membership can grant console admin roles (see the SSO role
    // mappings screen). A mapping never touches the legacy `is_admin` column, so a full
    // administrator always remains the way back into a console whose provider is broken.
    'sso_role_mapping' => [
        // A `global` role grants every permission, including ones absent from the permission
        // catalogue, so letting an identity-provider group confer one is equivalent to handing
        // out full console authority. It therefore requires host-level access to enable, not
        // merely a console session.
        'allow_global_roles' => (bool) env('SSO_ROLE_MAPPING_ALLOW_GLOBAL', false),

        // Ceiling on how many asserted group values are considered per sign-in. A compromised or
        // misconfigured provider can return an unbounded list.
        'max_groups' => (int) env('SSO_ROLE_MAPPING_MAX_GROUPS', 200),
    ],

    // Audit feeds are unauthenticated at the HTTP layer because the upstream RustDesk client
    // does not send an account bearer. The controller instead binds each write to an existing
    // approved device's id + UUID and applies both aggregate-IP and per-device burst limits.
    'audit' => [
        'rate_limits' => [
            'invalid_per_ip' => (int) env('RUSTDESK_AUDIT_INVALID_PER_IP', 300),
            'valid_per_ip' => (int) env('RUSTDESK_AUDIT_VALID_PER_IP', 12000),
            'per_device' => [
                'conn' => (int) env('RUSTDESK_AUDIT_CONN_PER_DEVICE', 240),
                'file' => (int) env('RUSTDESK_AUDIT_FILE_PER_DEVICE', 1200),
                'alarm' => (int) env('RUSTDESK_AUDIT_ALARM_PER_DEVICE', 60),
            ],
        ],
    ],
];
