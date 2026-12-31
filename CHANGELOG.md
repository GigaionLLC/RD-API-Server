# Changelog

Notable changes to RD-API-Server are recorded here. Release tags follow Semantic Versioning;
operational agent records remain in `DevOps/logs/` and are not a substitute for public release
notes.

## [Unreleased]

## [1.12.0] - 2026-12-31

Stable release. Docker image `ghcr.io/gigaionllc/rustdesk-api-server:1.12.0` (also `1.12` and `latest`).

**Compatibility:** RustDesk client 1.4.9 – 1.5.5; rustdesk-server 1.1.16

**Upgrade notes (from 1.11.0) — read before deploying:**
- **Passkey configuration:** `WEBAUTHN_RP_NAME` has been removed with `web-auth/webauthn-lib` 6
  and no longer has any effect; the browser prompt shows the console host name. `WEBAUTHN_RP_ID`
  defaults to the `APP_URL` host. Existing passkeys from 1.10.0 and 1.11.0 keep working. An
  explicitly empty `WEBAUTHN_ALLOWED_ORIGINS` (empty `webauthn.allowed_origins`) now refuses
  every passkey ceremony instead of falling back to the request host: leave it unset to derive
  `APP_URL`'s origin, or set the external HTTPS origin(s) explicitly.
- **No schema or database change** in this release. To return to 1.11.0 set
  `RUSTDESK_API_IMAGE=ghcr.io/gigaionllc/rustdesk-api-server:1.11.0` (or pin
  `ghcr.io/gigaionllc/rustdesk-api-server:1.11.0@sha256:417bf3a997f78341c0d7266b5798b7a6615239ca0dcc6fa9f3335c0e9399c05e`)
  and restart the API container (or restore your pre-upgrade backup per
  [docs/backup-restore.md](docs/backup-restore.md)).
- **Static assets:** `/assets/` now sends `Cache-Control: no-cache` so browsers revalidate the
  upgraded jQuery/ApexCharts files on the next request instead of relying on heuristic freshness.

### Changed
- **PHPUnit 13.5.7** (from 12.5.52) for the test suite; PHPUnit 13 requires PHP >=8.4.1 (the
  project is on 8.6) and needed no test changes. `nunomaduro/collision` moves to 8.10.0; licence
  unchanged (BSD-3-Clause).
- **ESLint 10.17.0** (from 9.39.5), `@eslint/js` 10.0.1 and `globals` 17.15.1 (all MIT) for the
  JavaScript lint gate; ESLint 10 requires Node `^20.19 || ^22.13 || >=24` (CI runs Node
  24.24.0). No rule is removed or relaxed; two `no-useless-assignment` findings in
  `public/assets/js/app.js` are dropped with no behavior change.
- **web-auth/webauthn-lib 6.0.1** (from 5.4.4, MIT licence unchanged) for passkey verification;
  6.0.1 has no source change in the split library package (the fix is in the Symfony bundle),
  and 6.0.0 is a backwards-incompatible release with no new features. The relying party now
  takes the RP ID alone, so `WEBAUTHN_RP_NAME` no longer has any effect and the browser prompt
  shows the console host name instead. Existing passkeys registered by 5.4.4 and 5.3.19 (release
  1.10.0) keep working, and a credential used on 6.0.0 was verified accepted by the old 5.4.4 and
  5.3.19 validators for rollback. No database change. An empty `webauthn.allowed_origins` now
  fails closed instead of falling back to the request host.
- **Admin browser libraries:** jQuery 4.1.0 (from 3.8.0, MIT; the removed `$.isArray` and
  `$.trim` calls are replaced with standard JavaScript, and Bootstrap 5.3.9 needs no change) and
  ApexCharts 4.7.0 (from 3.54.1, MIT). ApexCharts remains on 4.7.0 because 5.0.0 and later are
  under a dual licence with a $2M revenue/budget threshold and paid commercial/OEM terms rather
  than a permissive open-source licence.
- **Static asset revalidation:** 1.11.0 sent no `Cache-Control` header for `/assets/`, so
  browsers used heuristic freshness. Production Nginx now serves `/assets/` with
  `Cache-Control: no-cache` and ETag/Last-Modified revalidation, so a browser revalidates and
  receives an upgraded vendor file on its next request without changing the stable asset URLs;
  the dotfile and PHP deny rules still apply beneath it (runtime smoke test).

### Security
- **CBOR denial-of-service advisory (GHSA-g5f9-xc77-6mhq):** `spomky-labs/cbor-php`
  3.5.1 -> 3.5.2. Denial of service only (no confidentiality or integrity impact):
  decoding a crafted CBOR map nested through its keys could take seconds or exhaust
  memory. Reaching the decoder requires a signed-in operator (registration) or
  knowledge of a registered credential id (sign-in); an unknown credential id is
  refused before CBOR decoding. Releases 1.10.0 (cbor-php 3.5.0) and 1.11.0
  (3.5.1) are affected; 3.5.2 (and 3.4.5 on the 3.4 line) is fixed.

### Fixed
- **Passkey sign-in fixed: prompts are no longer blocked by `Permissions-Policy`.** The console sent
  `publickey-credentials-get=()`, so Chromium refused passkey sign-in, second-factor and
  confirmation prompts with `NotAllowedError` in 1.10.0 and 1.11.0; registering a passkey still
  worked because `publickey-credentials-create` was never listed and kept its `self` default.
  Both `publickey-credentials-get` and `publickey-credentials-create` are now explicitly allowed
  for `self` only (`create=(self)` states that default explicitly); the other feature denials are
  unchanged. Covered by the Playwright virtual-authenticator spec.
- **Confirmation dialogs no longer get stuck if you cancel or confirm during their opening
  animation.** Cancel or the close button resolves the dialog as cancelled once and restores
  focus; Confirm closes the dialog and runs the action exactly once; a confirmation opened from
  another modal that is still opening appears after that modal closes and cancels back to it;
  and an earlier close request cannot close a later dialog. Dragging a selection from inside a
  modal to the backdrop no longer dismisses it; a static backdrop configured on the Bootstrap
  instance is respected; and a confirmation opened from a confirmation callback stays open for
  its own answer. The same transition-safe close applies to the console's other dismissible
  modals, and the dialog race is covered by deterministic Playwright tests.

## [1.11.0] - 2026-12-31

Stable release. Docker image `ghcr.io/gigaionllc/rustdesk-api-server:1.11.0` (also `1.11` and `latest`).

**Compatibility:** RustDesk client 1.4.9 – 1.5.5; rustdesk-server 1.1.16

**Upgrade notes (from 1.10.0) — read before deploying:**
- **Source installs require PHP 8.6** (`composer.json` requires `^8.6`); **the container image
  moves from Debian 12 to Debian 13 (trixie)**.
- **LDAP now links OpenSSL 3.5 instead of GnuTLS**, and PHP mail TLS uses the same OpenSSL 3.5.10.
  OpenSSL 3.5's default TLS client sends key shares `X25519MLKEM768` and `X25519`, and FFDHE
  groups larger than 3072 bits are no longer enabled by default
  (<https://github.com/openssl/openssl/blob/openssl-3.5/CHANGES.md>). Very old LDAPS or SMTP
  servers or middleboxes that do not accept these defaults may fail the TLS handshake — test
  LDAP and mail after upgrading.
- **Rollback:** no schema migration is added; to return to 1.10.0 set
  `RUSTDESK_API_IMAGE=ghcr.io/gigaionllc/rustdesk-api-server:1.10.0` (or pin
  `ghcr.io/gigaionllc/rustdesk-api-server:1.10.0@sha256:73739b1c64ef0eadffffd4c80f7e05764f5dff16d18674a5aeccf4158d397f00`)
  and restart the API container (or restore your pre-upgrade backup per
  [docs/backup-restore.md](docs/backup-restore.md)).

### Changed
- **PHP 8.6.1** (from 8.5.13) in the runtime and toolchain images, GitHub Actions, and
  `composer.json` (`require.php ^8.6`, platform 8.6.1). PHP 8.6.1 includes the 8.6.1 security
  fixes (CVE-2024-8928; the two Apache-module CVEs do not apply to the FPM runtime) and the
  8.6.0 security fixes: <https://www.php.net/ChangeLog-8.php#8.6.1>. The official
  `php:8.6.1-fpm-trixie` image is ZTS and the `nts` image ships no `php-fpm`, so the runtime
  uses the official FPM image. No PHP 8.6 deprecations or removed APIs are used.
- **Debian 13 (trixie) base images** for the PHP FPM runtime, PHP CLI toolchain and Node
  toolchain (from Debian 12 Bookworm, which is LTS-only since 2026-07-11). The runtime now ships
  nginx-light 1.26.3, OpenSSL 3.5.10, ICU 76.1 and current trixie security updates. The compiler
  purge no longer hard-codes `gcc-12`: it derives the compiler/dev-header package set from the
  installed packages on both amd64 and arm64, keeping runtime libraries such as `libgcc-s1`,
  `libstdc++6` and `libc6`.
- **Build images and tools:** Composer 2.11.4, Node.js 24.24.0, Mailpit 1.35.1, setup-php 2.41.0,
  the current MariaDB 11.8.10 multi-architecture index, Playwright 1.66.1 (Chromium revision
  1260), Vite 8.4.6 and refreshed npm dependencies.
- **PHP dependencies:** Laravel 13.50.0, Symfony 8.2.3, Guzzle 8.9.1, phpseclib 4.0.5, Carbon
  3.17.0, web-auth/webauthn-lib 5.4.4 and other lock updates; `composer audit` reports no
  advisories, resolving the 56 advisories that had failed the 1.10.0 audit gate, and the
  reviewed baseline is now empty.

### Fixed
- The protected-administrator migration no longer logs a warning on an empty fresh install
  before the first-run seeder creates the administrator.
- The monitoring quick-start now writes the token with `sudo tee`, then sets it to
  `65534:65534` mode `0400` (Prometheus's uid) on first run and rotation, while the secrets
  directory stays `0700` for host users. The previous token-permission steps either over-exposed
  the token or left the scrape target failing with `permission denied`.

### Monitoring and load-testing
- **Pins updated:** Prometheus 3.5.0 -> 3.17.0, Grafana 12.2.0 -> 13.4.1,
  blackbox_exporter 0.27.0 -> 0.30.0 and k6 1.8.3 -> 2.4.0 (including the CI k6 validation pin),
  all multi-architecture digests. Breaking changes reviewed: Grafana 13's unified-storage
  migration keeps provisioned dashboards/datasources and a Grafana 12 volume upgrades cleanly;
  k6 2 removes deprecated CLI commands and the `externally-controlled` executor, neither used by
  `tests/Performance/heartbeat.js`. Monitoring targets, rules, blackbox probe, Grafana datasource
  and dashboard provisioning were exercised against throwaway volumes.

### Security
- **Advisories fixed:** the dependency lock refresh resolves all 56 Composer advisories that
  had failed the 1.10.0 audit gate (including Guzzle, phpseclib, Symfony, Laravel framework,
  Carbon and league/commonmark) and empties `scripts/audit-baseline.json`. PHP 8.6.1 includes
  its 8.6.1 security fixes (CVE-2024-8928; the two Apache-module CVEs do not apply to the FPM
  runtime) and the 8.6.0 security fixes, and `npm audit` reports 0 vulnerabilities (production
  and full dependency tree).
- Base-image, PHP 8.6.1 and dependency updates pick up Debian Trixie security fixes and the
  ecosystem advisories above. Trivy HIGH/CRITICAL OS findings fall from 135 (4 critical) on the
  published 1.10.0 image to 82 (1 critical) on the Trixie image; every remaining finding has no
  fixed version in Debian Trixie.

## [1.10.0] - 2026-12-14

Stable release. Docker image `ghcr.io/gigaionllc/rustdesk-api-server:1.10.0` (also `1.10` and `latest`).
Everything below shipped and was tested in pre-releases 1.10.0-beta.1 – beta.8; their sections follow with
the detail.

**Compatibility:** RustDesk client 1.4.9 – 1.5.5; rustdesk-server 1.1.16

**Upgrade notes (from 1.9.x) — read before deploying:**
- **Back up the database and `APP_KEY` together.** OAuth client secrets, webhook secrets, the SMTP password
  and device-policy options are now encrypted with `APP_KEY` (idempotent, reversible migrations). A database
  restored without its key cannot read them. Rolling back below 1.10.0 needs `php artisan migrate:rollback`
  of the encryption migrations first, with the same key.
- **Audit retention now defaults to 180 days** (was: keep forever); admin actions 365, mail log 90. Set
  `RUSTDESK_AUDIT_RETENTION_DAYS=0` to keep everything.
- **Webhooks** sign `"<timestamp>.<body>"` (`X-RD-Timestamp`, `X-RD-Signature`); the old body-only header is
  still sent and deprecated (`docs/webhooks.md`).
- **Minimum client version** `RUSTDESK_MIN_CLIENT_VERSION` (default 1.4.9): older clients keep working and are
  flagged; legacy endpoints for older clients are not implemented.
- Non-administrator accounts can sign in to the web console and land in their own **My account** area.
- Sensitive console actions ask you to confirm with your password, authenticator code or passkey.
- Optional features that talk to the RustDesk server (hbbs online status, relay probe) and public install
  links are **off by default**.

### Highlights

- **Client configuration builder**: pick client options and get per-OS commands and safe settings-file edits,
  compare against a device's current config; every option shows the RustDesk version it needs.
- **Guided setup** after login, a **reorganised task-based menu** with search, and plain wording throughout.
- **Device policy editor**: settings a server cannot push sit in their own *Custom-built client* (with export)
  and *Set on the device* (with builder hand-off) tabs; policy pushes clear settings a policy stops managing.
- **Security**: sign-in history recorded for every path, secrets encrypted at rest, lockout-abuse and
  second-factor race protections, replay-safe webhooks, device endpoint flood ceilings, security headers,
  `/healthz` and a container health check, dependency audits in CI.
- **My account** for every user (profile, 2FA, sessions, devices, address books), **install page and install
  links**, **passkeys** and console password reset, **connection rules** with an access tester, device and
  session controls, **monitoring** (metrics, Prometheus alerts, Grafana dashboard), live updates, server log
  viewer, Discord/ntfy webhooks, backup & restore runbook.
- The encrypted notes vault was removed from the public repository.

## [1.10.0-beta.8] - 2026-12-14

Pre-release for testing. Docker image `ghcr.io/gigaionllc/rustdesk-api-server:1.10.0-beta.8`
(also `next`); `latest` stays on 1.9.0.

**Compatibility:** RustDesk client 1.4.9 – 1.5.5; rustdesk-server 1.1.16

### Changed

- **Device policy editor: settings a server cannot push now have their own tabs.**
  - **Custom-built client**: the *Client UI* settings and the other built-in options (hide settings pages,
    tray icon, pre-set connect password, …). They only work in a custom-built RustDesk client, where they are
    compiled in; public RustDesk releases ignore them and a server cannot push them. **Export for custom
    client** downloads the values set in the policy as JSON for whoever builds the client (secret values are
    left out).
  - **Set on the device**: settings public clients support only in each user's own settings files
    (auto-record outgoing sessions, update check, UDP/IPv6 punch, file copy & paste, …). A button opens the
    Client settings builder with them pre-selected, which generates the per-OS commands.
  - Values already saved in a policy are kept, but these settings are no longer sent in the strategy push.
    Verified against the client source: no supported client (1.4.9 – 1.5.5) ever applied them from a push,
    so devices see no change.
- The editor no longer suggests locking a setting with a *Hide…* option: hiding settings pages is a
  custom-built-client feature.

## [1.10.0-beta.7] - 2026-12-14

Pre-release for testing. Docker image `ghcr.io/gigaionllc/rustdesk-api-server:1.10.0-beta.7`
(also `next`); `latest` stays on 1.9.0.

**Compatibility:** RustDesk client 1.4.9 – 1.5.5; rustdesk-server 1.1.16

**Upgrade notes:**
- **Minimum client version** is now stated and configurable: `RUSTDESK_MIN_CLIENT_VERSION` (default 1.4.9).
  Older clients keep working but are flagged "Client too old"; legacy endpoints for older clients are not
  implemented.
- Non-administrator accounts can now sign in to the web console; they land in their own **My account**
  area and never see console pages.
- Sensitive console actions (API keys, roles, other users' passwords/2FA, SSO/LDAP settings, deletes, install
  links) now ask you to confirm with your password, authenticator code or passkey (valid 10 minutes).
- New features that talk to the RustDesk server — online status from hbbs (`RUSTDESK_HBBS_PRESENCE`) and the
  relay probe — are **off by default**.

### Added

- **My account** (`/me`) for every user: profile and password, two-factor, sessions (console and RustDesk
  client sign-ins, sign out one or all), my devices (rename), and my address books (personal and shared, with
  the same read/write rules the RustDesk client uses).
- **Install the client** page that picks your operating system, with the official download, the exact steps
  and a QR code; and **install links** (`/s/…`) to share those instructions with people who have no account —
  expiring, view-limited, revocable, audited, rate-limited and off by default.
- **Passkeys** for console sign-in (no password needed; the passkey's own PIN or biometric is required) and as a
  second factor; **forgot password** for the console by email (single-use, 30-minute links).
- **Connection rules**: allow/deny rules by user or user group and device or device group, in priority order,
  with a "can this user reach this device?" tester. Sessions that break a rule are disconnected on the device's
  next heartbeat (after-the-fact; a hard pre-connect block needs RustDesk server support). **Control roles**
  (keyboard, clipboard, file transfer, …) are recorded but not enforced yet — the RustDesk client does not let a
  server restrict them per session.
- **Device and session controls**: disconnect a device, bulk disconnect/delete, reset a device's identity after
  an OS reinstall; on a user's page, sign out their sessions, reset their 2FA, unlink their SSO.
- **Dashboard** failed-sign-in and server-health tiles and an announcement; **About** page (version, migrations,
  runtime); user pages list their devices and address books; filter counts on device and user lists.
- **Monitoring**: more `/metrics` (requests and errors, sign-ins, heartbeats, webhook failures, scheduler
  heartbeat, build info) plus ready-made Prometheus alert rules and a Grafana dashboard (`deploy/monitoring/`).
- **Live updates** on the dashboard, device list and sessions (polling, pauses in background tabs).
- **Server logs** viewer with secret redaction; **Discord** and **ntfy** webhook formats.
- **ICE/TURN** presets and validation in the device-policy editor; how many devices ignore each setting the
  client no longer accepts from a server; backup & restore runbook (`docs/backup-restore.md`).
- **Online status from hbbs** (optional) and an end-to-end **relay check** in diagnostics.

### Security

- Every new sign-in path (passkey, password reset, self-service area) records the attempt and uses the same
  lockout and second-factor budget as the existing ones.
- Password hashing is capped in concurrency so a login burst cannot exhaust memory; logs redact tokens,
  passwords and authorization headers.
- A device that changes its uuid is re-bound only when unowned or when its owner's token is presented.

### Fixed

- Documentation no longer claims RustDesk server commands are implemented (they need the server's local admin
  port).

## [1.10.0-beta.6] - 2026-12-13

Pre-release for testing. Docker image `ghcr.io/gigaionllc/rustdesk-api-server:1.10.0-beta.6`
(also `next`); `latest` stays on 1.9.0.

**Compatibility:** RustDesk client 1.4.9 – 1.5.5; rustdesk-server 1.1.16

**Upgrade notes — read before deploying:**
- **Back up the database and `APP_KEY` together.** OAuth client secrets, webhook secrets, the SMTP
  password and device-policy (strategy) options are now encrypted with `APP_KEY` by idempotent,
  reversible migrations. A database restored without its key cannot read them.
- **Audit retention now defaults to 180 days** (was: keep forever); admin actions 365 days, the mail
  log 90 days. Set `RUSTDESK_AUDIT_RETENTION_DAYS=0` to keep the old behaviour.
- **Webhooks** now sign `"<timestamp>.<body>"` (`X-RD-Timestamp`, `X-RD-Signature`); the old body-only
  `X-RustDesk-Signature` header is still sent for this release and is deprecated. See `docs/webhooks.md`.
- A webhook update with a blank secret now keeps the stored secret (send `clear_secret=1` to remove it).

### Security

- **Sign-in history is recorded.** Every console (password, LDAP, SSO, two-factor challenge) and
  client `/api/login` attempt writes one row with result, method, reason, address and device; the
  password never reaches the table and recording cannot be used to tell whether an account exists.
- **Secrets at rest encrypted**: OAuth/OIDC client secrets, webhook secrets, the SMTP password and
  device-policy options (which can carry proxy passwords and TURN credentials). Forms never show a
  stored secret again.
- **Account lockout can no longer be abused** to lock an administrator out: networks an account
  recently signed in from are exempt from the per-account lock; everyone else still hits it.
- **Second-factor attempts are counted before the code is checked**, with one budget per user shared
  by the console and the client API, so parallel guesses cannot exceed it.
- **Webhook signatures cover a timestamp**, so a captured delivery cannot be replayed.
- **Flood ceilings on the unauthenticated device endpoints** (`RUSTDESK_DEVICE_API_PER_MINUTE`,
  default 6000 per minute per IPv4 address / IPv6 /64, sized for large fleets behind one NAT address;
  `0` disables) and a separate outer ceiling on audit ingestion.
- Extra browser security headers (`Cross-Origin-Opener-Policy`, `Permissions-Policy` and related), a
  `/healthz` endpoint that checks the database, a container `HEALTHCHECK`, and dependency audits in CI.
- Expired credentials (client tokens, verification codes, share links, unused deploy tokens, OIDC
  states) are deleted daily by `rd:prune-expired`.

### Fixed

- **Device policies now clear settings they stop managing.** Moving a device to another policy, or
  removing its policy, sends an empty value for each setting the old policy had pushed, so the device
  returns to its default instead of keeping the old value. Settings the server never pushed are left
  alone. Verified against the RustDesk client source for 1.4.9 – 1.5.5.
- **Policy pushes can no longer be skipped**: the version sent to clients is a hash of the pushed
  settings, not the save second, so two saves in the same second or a switch between policies always
  reaches the device.
- **Renamed Windows installers now carry the API server**, and work when the public key contains `/`.
- Deleting a device group, user group, user, device or policy now does what its dialog says
  (members ungrouped, assignments and grants removed) instead of leaving orphaned references.

### Changed

- **Settings page rebuilt** as tabs (General, E-mail, Security, Data retention, Advanced). Values set by
  the environment are shown read-only with where they come from, the effective RustDesk connection
  values are visible, changes are saved together from an unsaved-changes bar, and the raw key/value
  list moved to Advanced.
- **Clearer wording** across the console: each page says plainly what it shows, one term ("device
  policy") is used throughout, and short plain-language explanations of ID server, relay server,
  public key, API server, device policy and address book appear where those terms are used.
- **Empty states explain what to do next**; delete confirmations list their side effects, and
  irreversible or bulk deletes ask you to type to confirm.
- **Device list**: filters for owner, group, OS, client version and last seen (kept in the URL), `/`
  to jump to search, RustDesk IDs grouped for reading with a copy button, an "inherited (default)"
  policy hint, and a count badge on "Waiting for approval".
- Sign-in and SSO failures show a plain next step instead of a provider's raw error; email templates
  name the server, the inviter and the requesting address.

### Removed

- The encrypted notes vault (`DevOps/vault/`, `scripts/vault.mjs`). Its notes moved to the maintainers'
  private knowledge base; this public repository no longer carries private notes in any form.

## [1.10.0-beta.5] - 2026-12-13

Pre-release for testing. Docker image `ghcr.io/gigaionllc/rustdesk-api-server:1.10.0-beta.5`
(also `next`); `latest` stays on 1.9.0.

**Compatibility:** RustDesk client 1.4.9 – 1.5.5; rustdesk-server 1.1.16

### Changed

- **Reorganised admin menu.** The sidebar is now eight task-based, collapsible groups (Home, Devices,
  Deploy & configure clients, People, Sign-in & identity, Activity & audit, Integrations, System) with
  plain page names, e.g. Strategies → **Device policies**, Client config → **Install & connect**,
  Available options → **Client settings builder**, Deploy tokens → **Install tokens**. Each renamed page
  keeps its previous/RustDesk name as a hint. The group holding the current page opens automatically,
  other groups remember being opened or closed, and a **Find a page** box filters by new or old names.
  Page titles and breadcrumbs use the same names (one menu definition, `App\Support\AdminMenu`). URLs,
  routes and permissions are unchanged. See `docs/admin-navigation.md` for the old → new map.

## [1.10.0-beta.4] - 2026-12-13

Pre-release for testing. Docker image `ghcr.io/gigaionllc/rustdesk-api-server:1.10.0-beta.4`
(also `next`); `latest` stays on 1.9.0.

**Compatibility:** RustDesk client 1.4.9 – 1.5.5; rustdesk-server 1.1.16

### Added

- **Setup guide.** A new **Setup guide** page (sidebar, under Dashboard) walks a new administrator
  through configuring the server in order: connection details, two-factor sign-in, getting clients
  connected, a default device group, a default strategy, then optional strategy assignments, users and
  groups, single sign-on, shared address books and per-device settings. Each step says why it matters,
  shows whether it is already done (read live from the current configuration) and links to the page
  where it is done; those pages offer a "Back to setup guide" link. While a required step is open the
  dashboard shows a "Finish setting up" card. The guide is read-only and only lists steps the signed-in
  administrator may open.

## [1.10.0-beta.3] - 2026-12-13

Pre-release for testing. Docker image `ghcr.io/gigaionllc/rustdesk-api-server:1.10.0-beta.3`
(also `next`); `latest` stays on 1.9.0.

**Compatibility:** RustDesk client 1.4.9 – 1.5.5; rustdesk-server 1.1.16

### Added

- **RustDesk version badges on settings.** The Strategy editor and Client Config → Available options
  now show a **RustDesk X+** badge on every setting that needs a client newer than the oldest
  supported one (1.4.9), and an **Ignored in pushes since X** badge on settings RustDesk 1.5.3+ no
  longer accepts from a server. The version each setting first appeared in is derived from the
  RustDesk source history (`scripts/rustdesk-key-history.sh`, pinned in
  `tests/Fixtures/rustdesk/key-history-1.5.5.tsv`) and recorded for every catalog option.

## [1.10.0-beta.2] - 2026-12-13

Pre-release for testing. Docker image `ghcr.io/gigaionllc/rustdesk-api-server:1.10.0-beta.2`
(also `next`); `latest` stays on 1.9.0.

**Compatibility:** RustDesk client 1.4.9 – 1.5.5; rustdesk-server 1.1.16

### Added

- **Client config builder.** Client Config → Available options is now a builder: tick the options you
  want, set values (each control is pre-filled with the client's own default and shows an example),
  and **Generate commands** returns, for Windows (PowerShell), Linux and macOS:
  - `rustdesk --option` lines for device settings (run as administrator/root on an installed client),
    noting which ones a strategy could push instead;
  - a script that edits the user's `RustDesk_local.toml` / `RustDesk_default.toml` in place — the
    settings no server can push — backing the file up first and changing only the chosen keys inside
    `[options]` (run as that user with RustDesk closed).
  Values are quoted per shell and TOML-escaped; secrets are never filled back into the form; the
  response is `no-store`. Built-in (custom-client-only) options get no commands.
- **Compare with a device's current config.** Optionally paste a client's `RustDesk2.toml`,
  `RustDesk_local.toml` or `RustDesk_default.toml` and see, per selected option, whether the output
  would add, change, remove or leave it. The paste is read once, never stored or logged, secrets are
  masked, and `RustDesk.toml` (ID, password, keys) is refused.
- **Verified defaults and examples** for all 199 catalog options, each with the RustDesk 1.5.5 source
  line it was read from; a test re-checks every citation against a RustDesk checkout
  (`RUSTDESK_SOURCE`).

## [1.10.0-beta.1] - 2026-12-13

Pre-release for testing. Docker image `ghcr.io/gigaionllc/rustdesk-api-server:1.10.0-beta.1`
(also `next`); `latest` stays on 1.9.0.

**Compatibility:** RustDesk client 1.4.9 – 1.5.5; rustdesk-server 1.1.16

Verified against RustDesk 1.5.5: 1.5.5 changes no endpoint, request body or strategy-settable option,
so 1.9.0 already works with it; this pre-release carries that statement.

### Added

- **Client Config → Available options**: a read-only, filterable list of every option the RustDesk
  1.5.5 client defines (199 keys) and the route that can actually apply each one — a strategy push,
  `rustdesk --option`, the per-user `RustDesk_local.toml` / `RustDesk_default.toml`, or only a
  custom-built client. Backed by a new catalog (`config/client_options.php`) and a drift guard: a
  snapshot of the client's `keys.rs` lists (`tests/Fixtures/rustdesk/keys-1.5.5.tsv`, regenerated by
  `scripts/rustdesk-keys-snapshot.php`) that a test checks every key against. See
  `docs/modernization/18-client-option-apply-routes.md`.

### Fixed

- **Strategy editor: 35 controls that a 1.5.x client ignores when a strategy pushes them** (built-in
  keys such as the whole *Client UI* tab, and per-user local/display keys) now say so. Nothing that is
  saved or pushed changes.
- The `file-transfer-max-files` label no longer claims `0` means unlimited (the client treats `0` as
  its own safe default).
- Light theme: darker warning/danger/info status colours so badges and codes meet WCAG AA contrast.

### Changed

- **Compatibility statement and client contract verified against RustDesk 1.5.5** (`c8fcee54`).
  The 1.5.4 → 1.5.5 diff leaves `src/hbbs_http/`, the account/OIDC code and `hbb_common` untouched.
  Its new options are not things a strategy can set: the controller-menu switches
  `hide-view-camera-menu`, `hide-terminal-menu` and `hide-tcp-tunneling-menu` (#17442) are
  custom-client (builtin) options, and `allow-close-other-connections-on-remote-desktop-window-close`
  (#17447) is a local viewer preference. Both kinds are ignored when a strategy pushes them, so they
  are documented in `docs/modernization/10-client-config-keys.md` and left out of the Strategy editor.

## [1.9.0] - 2026-12-06

**Compatibility:** RustDesk client 1.4.9 – 1.5.4; rustdesk-server 1.1.16

RustDesk 1.5.4 support, and devices finally go offline. A strategy can now set the 1.5.4 client's
idle heartbeat interval, and the device list, dashboard, `/api/peers` and metrics stop showing
every device that ever checked in as online. **Upgrade:** pull the new image
(`docker compose pull`). One migration runs on start (a nullable `devices.online_until` column and
an index); nobody is signed out. On the first status read after the upgrade, devices that have not
sent a heartbeat within `RUSTDESK_OFFLINE_AFTER` (default 120 s) switch to offline. That is the
correct state; they were shown as online by mistake.

### Added

- **Idle API heartbeat interval (RustDesk 1.5.4+).** Strategy editor → Network →
  *Idle API heartbeat interval (seconds)* sets `api-idle-heartbeat-interval-seconds`
  (rustdesk #17256). The client accepts 15 to 300 seconds and uses 15 for anything else. Longer
  intervals reduce API traffic from large fleets, but policy changes, remote disconnects and
  offline detection then take up to that long. Older clients ignore it.
- **`docs/compatibility.md`**: the single statement of which RustDesk client and rustdesk-server
  versions this release is verified against. Every release now carries its **Compatibility** line,
  and `tests/Unit/CompatibilityDocTest.php` keeps the line in step with the client contract table,
  the full-stack example's rustdesk-server pin and the newest CHANGELOG section.
- **`php artisan devices:sweep-offline`**, scheduled every minute for installs that run the
  scheduler cron. Installs without the cron are covered too, because the same sweep runs
  (throttled to once per 15 s) whenever a heartbeat arrives or a page or API shows device status.

### Fixed

- **Devices never went offline.** The heartbeat set a device online and nothing ever cleared it.
  Each heartbeat now keeps a device online for `RUSTDESK_OFFLINE_AFTER` seconds, or for two of
  its strategy's idle heartbeat intervals plus 30 s if that is longer, so a stretched interval
  never makes a device flicker offline between heartbeats.

### Changed

- The client contract and config-key docs are verified against RustDesk 1.5.4 (`244a2dc3`).
  There is no endpoint or request-body change. 1.5.4's new `hide-toolbar-*`,
  `hide-account-password-login` and `quit-button-text` keys work only in a custom-built client
  and have no effect when pushed by a strategy, so they are documented but not offered.
- The *DRM screen capture* note now says RustDesk 1.5.4 or newer (it said "newer than 1.5.3").

## [1.8.3] - 2026-12-06

A security and dependency release. Laravel moves to 13.44.1, which fixes
[GHSA-c25c-x5r7-2v5m](https://github.com/advisories/GHSA-c25c-x5r7-2v5m) (high): numeric
validation could be made to use excessive resources with extreme-exponent input. Every pinned
container image is refreshed. **Upgrade:** pull the new image (`docker compose pull`); there is
nothing to migrate and nobody is signed out. If you run the bundled MariaDB from this repo's
compose file, it moves from 11.8.9 to 11.8.10 (a patch release, same data directory).

### Security

- **laravel/framework 13.43.0 → 13.44.1** (GHSA-c25c-x5r7-2v5m), with the Symfony components it
  pulls in (8.1 → 8.2).

### Changed

- **Container pins:** Composer 2.11.3, PHP extension installer 2.13.4, refreshed PHP 8.5.13 CLI/FPM
  Bookworm digests, and MariaDB 11.8.10 across both compose files, the toolchain, the performance
  harness, `examples/full-stack`, CI and the runtime smoke script. `docker/README.md`'s pin table
  is updated to match.
- **Front-end build tooling:** vite 8.4.0 and @axe-core/playwright 4.14.1 (development and test
  only); the shipped third-party notices are regenerated.
- The address-book id list parser now treats the request body as untrusted input regardless of
  the framework's declared type; behaviour is unchanged.

## [1.8.2] - 2026-11-26

A follow-up fix release: a `null` option value in the v1 Strategy API now means *Default*
instead of clearing the client's setting, and OIDC/webhook destinations with both A and AAAA
records are reached over IPv4. **Upgrade:** pull the new image (`docker compose pull`); there is
nothing to migrate and nobody is signed out.

### Added

- **A test now keeps the container pin table honest.** Every third-party image this project builds
  and tests with is pinned to a multi-architecture digest, and `docker/README.md`'s "Current pins"
  table is where an operator reads them — but nothing compared the two, so a digest bump (one line
  in a Dockerfile or a compose file) left the table describing an image nothing uses or a tag the
  pinned digest no longer matches. `tests/Unit/DockerPinTableTest.php` parses every
  `name:tag@sha256:…` reference out of the Dockerfiles, compose files, workflows and CI scripts
  (no network, no Docker daemon) and fails naming the file and line against the exact README row,
  in both directions. The table is currently accurate; no pins changed.

### Fixed

- **A `null` option value in the v1 Strategy API now means *Default*.** `PUT`/`POST
  /api/v1/strategies` stored the `null` verbatim, `Strategy::pushableOptions()` cast it to `""` on
  the heartbeat, and a RustDesk client reads an empty value as "delete this key" — so an
  administrator asking for the default actively cleared the client's own setting. The key now
  leaves the stored map, so nothing is pushed for it and the client keeps its value. An empty
  string is a value of its own and is still stored and pushed as `""`, and a delegated caller who
  sends `null` for a full-administrator-only key is still removing it, so the guard still rejects
  it.
- **OIDC and webhook destinations that publish both an A and an AAAA record now pin the IPv4
  address.** The pinned address was chosen by string order, and `"2606:…"` sorts before
  `"93.184…"`, so the IPv6 answer usually won — and on a host or container without IPv6 egress,
  which is the Docker default, the pinned request then failed outright: sign-in, or every webhook
  delivery, broke for a destination that was reachable over IPv4 the whole time. Validation is
  unchanged: every resolved address must still be public, one non-public answer in either family
  still rejects the destination, and an IPv6-only host is still pinned over IPv6.
- **The web-client test stub no longer leaks into the next test run.** `WebClientTest` deleted the
  two stub files it wrote but left the empty `public/assets/webclient/src/ui` directory behind, and
  `WebClientAssetsTest` skips only when that tree is absent — so in a checkout without the published
  viewer (the normal source checkout) the second run tested the stub instead of skipping and failed
  on its missing vendors. The stub now records and removes every directory it had to create, and
  the assets test recognises a stub tree and skips it.

## [1.8.1] - 2026-11-25

A data-integrity release for the Strategy editor: a value an administrator stored in a strategy
always wins. **Upgrade:** pull the new image (`docker compose pull`); there is nothing to migrate
and nobody is signed out.

### Changed

- **Strategy: a stored option value the editor's control does not offer stays visible and stays
  put.** A value outside a control's vocabulary — `allow-drm-capture` holding `true`, a select
  holding a value that is not one of its choices, a non-numeric value in a number field — used to
  render as *Default*. It now renders as an extra `Custom: <value>` choice, already selected, with
  the note "Not a value this control offers; kept exactly as set." (number fields switch to a text
  input so the browser cannot blank the value), and it stays until an administrator picks another
  choice. For the `allow-` keys the editor also states that RustDesk treats anything other than
  `Y` as off. A free-form custom row that names a key the editor also offers as a built-in control
  still wins and now answers with `` `<key>` is also a built-in control; your custom value was
  saved and takes precedence. ``, appended to the existing 1.5.3+ ignore notice in the same single
  `warning` field (`{}` when there is nothing to say). Options added to the catalog carry
  `added_in`/`added_on`; a strategy that stored such a key before that date shows a one-time
  "Added as a built-in control in RD-API 1.8.0 …" note next to the control.
- **Strategy: full-administrator-only controls are read-only for a delegated editor.** They render
  disabled with "Only a full administrator can change this.", the section's *All on / All off /
  All default* buttons skip them, and the save carries their stored value through server-side, so
  a stray click or a bulk button no longer turns a delegated editor's save into a guard
  rejection. The guard itself is unchanged.
- **Strategy: the precedence rule is now stated in the docs.** A value stored in a strategy always
  wins; the server never adds, rewrites or drops an option value by itself — documented in
  `docs/modernization/10-client-config-keys.md` §1c, the README and the security wiki.

### Fixed

- **Strategy: saving an unrelated field silently deleted any stored option value the editor's
  control could not represent.** The editor rendered such a value as *Default*, so the next save
  — even a name change — dropped it straight out of the pushed `config_options` map
  (`allow-drm-capture=true`, set by hand as a custom option before the control existed, was the
  realistic case). For a full-administrator-only key the same gap also made a delegated editor's
  unrelated save fail with "Only a full administrator can set or change: …". Such values are now
  preserved verbatim: rendered as-is in the editor, re-merged from the stored map server-side when
  a request does not mention them at all, and pushed unchanged. A delegated editor's unrelated
  save therefore keeps a full-admin-only value intact, while setting, changing or removing one is
  still refused.


### Dependencies

- Actions group: `docker/login-action` 4.8.0 (#75).

## [1.8.0] - 2026-11-24

Matches the RustDesk 1.5.x client: the new Linux DRM login-screen capture option, retried audit
events stored once, and the project relicensed to MIT. **Upgrade:** pull the new image
(`docker compose pull`); the container runs the migration on start (`php artisan migrate` if you
run it yourself). Nobody is signed out and no configuration changes.

### Added

- **Strategy: DRM screen capture for Linux.** The editor's *Performance & display* section can now
  push `allow-drm-capture`, which lets the RustDesk service capture the Linux login screen and
  Wayland sessions directly through DRM/KMS instead of prompting through the portal. It is a
  Linux-only toggle, off by default, and only a **full administrator** may change it: on the device
  it makes the *root* service read the framebuffer, so a delegated editor cannot turn it on. The
  client build must be newer than RustDesk `1.5.3`.
- **Strategy: `id-whitelist` (client-ID allow-list) and `allow-kcp-congestion-control`.** Two more
  policy keys that a client really honours when pushed by a server (`KEYS_SETTINGS` at rustdesk
  `a0c0963c`). The ID whitelist is enforced in addition to the IP whitelist and accepts `*`
  wildcards.

### Changed

- **Strategy: options a RustDesk 1.5.3+ client refuses to take from a server are flagged instead of
  silently ignored.** `allow-insecure-tls-fallback`, `allow-websocket` and
  `enable-trusted-devices` stay settable — older clients still apply them and an install-time
  `--option` still works — but the editor now says "RustDesk 1.5.3+ ignores this when pushed by a
  server; set it at install time with `--option` or the config string", and a free-form custom
  option that names any of the 24 client-blocked keys makes the save respond with a warning
  (the admin UI shows it as a toast, `PUT /api/v1/strategies/{id}` as a `warning` field) instead of
  pretending the policy now applies.
- **Strategy: `allow-linux-headless` is retired, not deleted from your data.** RustDesk removed the
  option in `1.5.0` (#15866), so no client reads it. Existing strategies that still carry it keep
  loading, the editor lists it read-only under *Removed upstream*, the stored value is preserved on
  every save until an administrator ticks it for removal, and the heartbeat and the install-script
  generator stop sending it.
- **Licence: the project is now under the MIT License (previously AGPL-3.0-or-later).** `LICENSE`
  is the standard MIT text (`Copyright (c) 2026 Gigaion LLC`), and `composer.json`,
  `web-client/package.json` and the published image metadata declare `MIT`. The AGPL's
  network-use copyleft (section 13) no longer applies: running a modified copy as a hosted service
  carries no obligation to publish the modification. The contributor assignment agreement and its
  CLA check are removed; contributions are accepted under MIT. Releases up to and including
  `1.7.4` remain available under the AGPL-3.0-or-later they were published with.

### Fixed

- **Audit events from RustDesk 1.5.0 and later were stored up to three times, and every record
  triggered its alarm, mail, and webhook again.** Since client 1.5.0 (#15759) the three audit
  feeds are retried, deduplicated requests: every body carries a per-record UUID `nonce`, success
  is a 2xx whose body is **empty**, and the client re-posts the record (10 s, then 30 s, deadline
  120 s) on any non-empty 2xx body — including the `{}` we returned, so each event was sent three
  times and nothing deduplicated it. `/api/audit/conn`, `/api/audit/file` and `/api/audit/alarm`
  now acknowledge a stored event with `200` and no body, persist the nonce in a new nullable
  `client_nonce` column, and treat a repeated nonce from the same device as already stored: one
  row, no second alarm, mail, or webhook, and the same empty 200. The uniqueness is a database
  fact scoped to the reporting device (`unique(peer_id, client_nonce)` on `audit_conns`/`alarms`,
  `unique(from_peer, client_nonce)` on `audit_files`), so it holds under concurrent retries and one
  device cannot suppress another's record. A write that fails rolls back and answers 200 with
  `{"error":"Audit record could not be stored"}`, which the client retries, so a transient database
  failure cannot silently lose an audit record. Clients at 1.4.9 and older are unaffected —
  they discard the response body — and their nonce-less requests behave exactly as before.
  Also: alarm type 10 (`ID whitelist blocked connection`, `AlarmAuditType::IdWhitelist`) is now
  labelled instead of rendering as "Security alarm (type 10)", and `/api/audit/alarm` accepts and
  stores the optional `conn_audit_ref` the IP- and ID-whitelist alarms carry. **Upgrade:** run
  `php artisan migrate` (adds `client_nonce` to `audit_conns`, `audit_files`, and `alarms`, plus
  `conn_audit_ref` on `alarms`); no data backfill and no configuration change.


### Dependencies

- jQuery 3.8.0 with the committed vendor bundle rebuilt (#78); Composer group: `laravel/pao`
  1.1.6, `phpunit/phpunit` 12.5.45 (#73). Dependabot now offers only patch updates of the PHP base
  image, so pre-release and minor/major PHP bumps no longer open pull requests (#79).

## [1.7.4] - 2026-11-24

A correctness release for outbound single-sign-on and webhook traffic. **Upgrade:** pull the new
image (`docker compose pull`); there is nothing to migrate and nobody is signed out.

### Fixed

- **Single sign-on and webhook delivery could still fail on hosts whose DNS search domain has a
  wildcard record.** The outbound request guards resolved hosts with names that were not fully
  qualified, so when a record type had no answer (CNAME usually, AAAA often) the system resolver
  retried `<host>.<search domain from /etc/resolv.conf>` and, where that search domain publishes a
  wildcard, answered with a real-looking address record for our own infrastructure. That address
  was unioned into the validated set and could be the one pinned into the request, so TLS then
  failed with "unrecognized name". Every lookup is now fully qualified (the trailing root dot
  switches the search list off) and an answer is ignored unless its owner name is the host that
  was asked for. The protections themselves are unchanged: every resolved address still has to be
  globally routable, the pinned address, the disabled redirects and the dropped proxy inheritance
  all work as before.

## [1.7.3] - 2026-11-24

A maintenance release: the sign-in and webhook breakage introduced with Guzzle 8.2 is fixed, and the
runtime image moves to PHP 8.5.13. **Upgrade:** pull the new image (`docker compose pull`); there is
nothing to migrate and nobody is signed out.

### Security

- **Runtime image moved to PHP 8.5.13** (PHP security release 2026-11-19): CVE-2026-129474
  (use-after-free in magic-method backtraces, leading to remote code execution) and CVE-2026-129182
  (use-after-free via repopulation of the `last_fatal_error_backtrace` global after shutdown). See
  the [PHP 8 changelog](https://www.php.net/ChangeLog-8.php).
- The rebuilt image also carries Debian's nginx security update (DSA-6642-1): `nginx-light`
  1.22.1-9+deb12u11.

### Fixed

- **Single sign-on and webhook delivery work again.** Since 1.7.0 (Guzzle 8.2) the outbound request
  guards passed cURL options Guzzle 8.2 rejects, so every OIDC discovery and every webhook delivery
  threw before connecting — sign-in failed with "Could not start SSO". The same SSRF protections
  (scheme/port allow-list, pinned resolved address, no redirects, no proxy) are now expressed as
  Guzzle request options. Thanks `jb2barrels`.
- **The Client Config page no longer offers a "renamed installer" Windows cannot create** (#51).
  The `api=` value carried a scheme, and `:`/`/` are invalid in file names. The generated name now
  omits `api=` (the client derives `http://<host>:21114`), ends with the terminator the client's
  parser expects, and the page explains — with the config-string/`--config` alternatives — when a
  value cannot live in a file name. `QUICKSTART.md` documents client rollout and device enrolment.

### Dependencies

- Composer group (#65): `laravel/framework` 13.43.0, `guzzlehttp/guzzle` 8.5.2 and friends; Actions
  group (#55); base images, Composer 2.11.2, Node and MariaDB digest pins (#70); development-only
  npm bumps (vite, shell-quote/concurrently). The CLA check now records signatures on a branch of
  this repository (#68).

## [1.7.2] - 2026-10-21

### Security

- **Runtime image moved to PHP 8.5.12**, which fixes two critical, unauthenticated remote code execution
  vulnerabilities in PHP itself: CVE-2026-109618 (out-of-memory handling corrupts request state) and
  CVE-2026-109619 (stale request state survives into the next request on the same worker). Every PHP-FPM
  installation serving web requests was affected; **update now**. See the
  [PHP security advisory](https://www.php.net/archive/2026.php).
- Defense in depth from the advisory: `fatal_error_backtraces = 0` (next to `session.upload_progress.enabled = Off`
  from 1.7.1) in the runtime image.

## [1.7.1] - 2026-10-21

### Security

- **PHP `session.upload_progress` turned off in the runtime image.** The server never uses upload
  progress tracking; turning it off removes the entry point of the PHP session upload-progress
  use-after-free (CVE-2026-109618 / CVE-2026-109619, PHP security release 2026-10-21 14:00 UTC).
  Still upgrade to the image built on the patched PHP once it is published.

## [1.7.0] - 2026-09-28

Security hardening from an adversarial review. The RustDesk client wire protocol is unchanged;
deployed clients keep working and nobody is signed out. **Read the
[upgrade notes](docs/releases/v1.7.0.md)**: back up the database together with the application key.

### Security

- **Device presets are enrollment-only.** `/api/sysinfo` `OPTION_PRESET_*` values apply on a
  device's first accepted upload, only fill blanks (never override an admin's strategy, group,
  name or note), and match existing strategies/groups only — a device can no longer move itself
  into another strategy (and read its options) or create device groups.
- **Delegated-admin scope.** Strategies directly assigned to out-of-scope devices are out of scope;
  deploy tokens of delegated admins are bounded by their scope on `/api/devices/cli` and
  `/api/devices/deploy`; server-redirect and proxy-credential strategy options
  (`custom-rendezvous-server`, `relay-server`, `api-server`, `key`, `proxy-*`) are full-admin-only.
- **OIDC device sign-in approval.** The callback page shows the requesting device (name, OS,
  RustDesk ID, source IP, time) and issues no token until the account holder approves;
  `/api/oidc/auth` is rate-limited; the runtime access log redacts OIDC poll/callback query strings.
- **Credentials at rest.** Client bearer tokens and deploy tokens are stored as SHA-256 digests
  (existing tokens migrated in place and still valid); pending OIDC results and address-book peer
  `password`/`hash` are encrypted with the application key (API output unchanged).
- **Standalone web viewer** is no longer served by the runtime image (404); the standalone page
  requires encryption and takes no server host/key from the URL. Stricter escaping of the injected
  viewer configuration.
- **Login hardening.** Per-account failure ceiling across all sources (checked before LDAP binds),
  IPv6 /64 rate-limit buckets, no account-state disclosure or timing difference before a correct
  password, console email login verification, single-use TOTP codes.
- **Browser headers** on the console: `nosniff`, `Referrer-Policy`, `frame-ancestors 'self'` /
  `X-Frame-Options: SAMEORIGIN`, and HSTS on HTTPS requests.

### Changed

- New deploy tokens created without an expiry date expire after `RUSTDESK_DEPLOY_TOKEN_TTL_DAYS`
  (default 365; `0` = never). Existing tokens are unchanged.
- New settings `RUSTDESK_LOGIN_ACCOUNT_MAX_FAILURES` (default 20) and
  `RUSTDESK_LOGIN_ACCOUNT_DECAY_MINUTES` (default 15).
- Five database migrations run automatically at start-up; the token-hashing migration cannot be
  reversed (a downgrade signs every client out).

## [1.6.3] - 2026-09-28

### Security

- **Dependencies patched.** `league/commonmark` 2.8.2 → 2.10.3 (published advisories including
  an `AttributesExtension` unsafe-link / event-handler filter bypass and several parser
  denial-of-service issues), `guzzlehttp/guzzle` 7.12.1 → 7.15.5 and `guzzlehttp/psr7`
  2.12.1 → 2.13.1 (host-check bypass via non-canonical hosts, among others), and
  `laravel/framework` 13.16.1 → 13.33.0. `composer audit` and `npm audit` report no advisories.
- **Base images patched.** PHP 8.5.8 → 8.5.11 (runtime and toolchain), MariaDB 11.8.8 → 11.8.9
  (bundled Compose, examples, CI), Node.js 24.18.0 → 24.21.0 (toolchain, CI). All still pinned by
  multi-architecture digest.

### Changed

- **Dependabot** now proposes weekly Composer, npm, GitHub Actions, Dockerfile and Compose updates;
  every proposal still has to pass the full CI gate set.

No API, database or UI changes.

## [1.6.2] - 2026-08-17

### Fixed

- **A click now lands where the remote pointer is drawn.** Two code paths derived the same
  relationship independently: the cursor layer mapped the peer's pointer onto the video by the
  measured ratio between the video and the display's reported size, while input mapped a click back
  by dividing by `DisplayInfo.scale`. Those agree only when `scale` happens to equal
  `display.width / video.width`; when they differ, the pointer appears in one place and the click
  arrives in another, with nothing on screen to explain the gap.

  Input is now derived as the exact inverse of the drawing, so the two cannot disagree — wherever
  the remote pointer sits under yours, a click there arrives there. It also needs no assumption
  about what `scale` means on a given platform, and collapses to a plain offset when the video and
  the display report the same size, which is the common case.

### Added

- **A "remote cursor" toggle** in the session toolbar, so the peer's own pointer can be drawn
  alongside yours and the two compared. They should sit on top of each other.

- **The pointer mapping is shown in the statistics overlay** — the video coordinate, the peer
  coordinate it maps to, the display's reported geometry and the video size. "My clicks do not land
  where I am pointing" is otherwise impossible to report usefully; this turns it into two
  coordinate pairs and the ratio between them.

## [1.6.1] - 2026-08-17

### Fixed

- **You can see your pointer again.** The viewer hid the local cursor unconditionally, expecting the
  peer's to replace it — but the peer suppresses cursor-position updates toward whoever is sending
  input, so while controlling, the remote pointer lags or stops entirely and there was nothing left
  to aim with. The local pointer is now hidden only while *watching*, and only once a remote pointer
  is actually being drawn. The viewer also asks the peer for its cursor at login, which it otherwise
  has no reason to send.

- **A connection in progress can be cancelled.** Connecting to a machine that asks its user to
  accept left the viewer waiting with no way out: Disconnect lives in the toolbar, which is only
  rendered once a session is established. A Cancel button now appears during negotiation, and a
  deliberate cancel is not retried as a dropped session.

- **A configured WebSocket endpoint is validated.** `RUSTDESK_WS_ID_URL=rustdesk-hbbs:21118` — an
  upstream pasted into the browser-facing setting — reached the browser, which refused it with an
  error naming nothing useful, while the diagnostics page reported a healthy deployment because it
  only checked the value was non-empty. Unusable values are now reported with the fix, and are not
  handed to the browser at all, so a deployment whose upstreams are correct keeps working.

- A `peer_info` re-delivered on a monitor change carries a display list without the identity fields,
  and it was overwriting the session header — turning a working session into `peer@undefined` some
  minutes in, which reads like a fault rather than a monitor being plugged in.

### Documentation

- **The two WebSocket variable pairs**, which are the most common setup mistake:
  `_UPSTREAM` is where *this container* dials and takes container names; `_URL` is where *the
  browser* dials and takes public `wss://` URLs. Explained with a table in the README, at length in
  `.env.example`, and inline where the settings appear in the examples.

- **[examples/simple.docker-compose.yml](examples/simple.docker-compose.yml)** — the whole stack in
  one file with no `.env` and nothing optional: change four passwords and two hostnames. The
  existing full-stack example keeps the pinned digests and hardening notes, and `.env.example`
  remains the complete reference.

## [1.6.0] - 2026-08-17

### Added

- **The version is shown in the console**, in the sidebar footer on every page. It is the first
  question on every support thread and should be answerable from wherever the operator already is,
  not from a settings screen they have to find.

- **A support report** at **System → Support report**, for attaching to a GitHub issue. It answers
  the questions a maintainer otherwise has to ask one at a time — version, PHP, environment,
  configuration, remote-desktop diagnostics, database, and the last 400 log lines — in one paste.

  **Identifying material is replaced before it leaves the machine.** Addresses, hostnames, URLs,
  email addresses, MAC addresses, key material, RustDesk peer ids and any value whose name suggests
  a secret become placeholders. The same value always becomes the same placeholder, so a reader can
  still follow one machine through a log; `<ip-1>` twice is evidence, `[redacted]` twice is not.

  Values that are secret by name are never read in order to be hidden — the report says whether a
  key is set and which half of the pair it is, never what it contains.

  The report is shown in full before it can be downloaded, and says so: redaction is a large
  reduction in what escapes, not a guarantee, and the last check has to be a person who knows their
  own deployment.

## [1.5.0] - 2026-08-17

### Changed

- **Every picker whose list grows with the deployment now searches instead of listing.** A fleet is
  thousands of devices and, on a directory-synced deployment, thousands of groups. Rendering those
  into a `<select>` built every row into the DOM on page load — so the page was slowest for exactly
  the deployments with the most to manage, and an operator could only scroll it, never search.

  Device and user pickers already worked this way. This brings the rest into line: the remote
  control peer picker, the three user-group pickers, and the three multi-value group pickers. The
  searchable combobox gained multi-value support to make the last of those possible — selections
  become removable chips, and the component emits whichever shape the form already posted, so no
  controller or validation rule changed.

  `CLAUDE.md` records the rule: never render a database-backed list into a `<select>`, but keep
  plain selects for fixed lists, because a combobox for four options is worse.

### Fixed

- **The admin-role scope picker listed every group in the deployment, unscoped.** A delegate
  confined to one group could read the names of all of them from the role form. It now goes through
  `AdminScopeService` like every other group query.

- Every device-index page load fetched every in-scope user, sorted them, and rendered none of them.
  The owner picker had been converted to a combobox and the query was left behind; on a large
  deployment it was the biggest unbounded fetch on the page.

## [1.4.6] - 2026-08-17

### Changed

- **The shipped Compose files and `.env.example` now describe the browser remote desktop and the
  server key properly.** They were the last place still teaching `RUSTDESK_KEY` without saying
  which half of the pair belongs there — and since they are what operators copy, they were the most
  likely source of the mistake. They now name `RUSTDESK_PUBLIC_KEY`, say plainly that
  `id_ed25519.pub` is wanted and `id_ed25519` is not, and explain the consequence of getting it
  wrong. An existing `.env` needs no edit: the Compose files read `RUSTDESK_PUBLIC_KEY` and fall
  back to `RUSTDESK_KEY`.

- `.env.example` gained the RustDesk server settings it never had. It documented enrollment and
  WebSocket options while omitting the ID server, relay, API server and key entirely, so an
  operator working from it had nothing to correct their guess against.

- The shipped Compose files pass the four WebSocket settings through, so the browser remote desktop
  can be configured from them at all. It previously could not.

- The full-stack example wires the container-carried transport, since everything in it already
  shares a network, and comments out the 21118/21119 publications that are then unnecessary.

## [1.4.5] - 2026-08-16

### Security

- **This server can no longer hand out a private key, however it is configured.** It never signs
  anything — the key exists here only to be given to clients and to the viewer, which use it to
  *verify* — so the private half has no use and no code path wants it. It was nonetheless possible
  to configure: an Ed25519 signing key is 64 bytes (a seed followed by the 32-byte public key) and
  RustDesk writes the halves side by side as `id_ed25519` and `id_ed25519.pub`. Pointing
  `RUSTDESK_KEY` or `RUSTDESK_KEY_FILE` at the first published, to every client that requested a
  configuration, the key whose whole purpose is to prove the server's identity.

  Both distribution paths — the client-config generator and the browser viewer — now go through a
  single service that yields only the public half, deriving it when a private key is supplied. A
  deployment that made this mistake keeps working and is told about it, rather than breaking with a
  puzzle; `hbbs` refuses a client presenting a private key anyway, so passing it through helped
  nobody. A value that is neither half is dropped rather than distributed, because a malformed key
  breaks every client with an error none of them can diagnose.

  **If your configuration holds the private key, rotate the pair.** It has been distributed.

### Added

- `RUSTDESK_PUBLIC_KEY` and `RUSTDESK_PUBLIC_KEY_FILE`, which say which half belongs there.
  `RUSTDESK_KEY` and `RUSTDESK_KEY_FILE` are the conventional spelling across the RustDesk
  ecosystem and keep working indefinitely — breaking them would fail silently, since an unset key
  disables peer verification rather than raising anything.

## [1.4.4] - 2026-08-16

### Fixed

- **The viewer's scripts could not load, so the remote desktop never started.** Its HTML is served
  from an application route rather than from the directory the file lives in, and relative URLs
  resolve against the document's address — so `src="./viewer.js"` asked for
  `/admin/remote/viewer.js`, which does not exist. One 404 stops the entire module graph, and the
  page rendered as bare HTML: a manual connection form asking for an ID server and a key that had
  been injected correctly a line above. The document now carries a `<base>` pointing at the
  published assets.

  This was the last of three separate faults with one symptom. Together with the layout fix in
  1.4.3, the browser remote desktop now runs: **verified end to end against a live peer** —
  rendezvous, relay, encrypted handshake, login, H.265 decode and 41 frames painted, with all four
  of the peer's monitors enumerated.

### Added

- **The diagnostics page now checks which half of the server key pair is configured.** An Ed25519
  signing key is 64 bytes — a seed followed by the 32-byte public key — and RustDesk writes both to
  disk with confusingly similar names. Configuring the private half is not a typo: this value is
  handed to every client, so the key that exists to prove the server's identity is published to
  anyone who asks, and `hbbs` refuses connections that present it. The check reports the mistake,
  prints the correct public key, and says to rotate the pair.

## [1.4.3] - 2026-08-16

### Fixed

- **The browser remote desktop never ran.** The published copy of the viewer flattened `src/*` to
  the document root while leaving `vendor/` beside it, which moved every vendored import — zstd for
  cursors, NaCl for the session handshake — one directory up and out of the tree. The browser 404ed
  on the first one, the entire module graph failed to evaluate, and the viewer rendered as bare
  HTML: its manual connection form, asking the operator for an ID server and a base64 key that the
  server had already injected two lines above.

  There is no build step, so nothing rewrote those paths; the published layout simply had to match
  the source, and did not. It now does, and the publisher clears the whole target first so a
  previous layout cannot leave files behind at a path nothing serves. The viewer is served from
  `/assets/webclient/src/ui/viewer.html`.

  Nothing caught this because every test loaded the viewer from `web-client/`, where the layout is
  correct. A test now resolves every import in the published tree the way a browser resolves it,
  and asserts the published copy is byte-identical to the source.

- The feature test suite deleted the published viewer. Its stub checked a path that had moved, so
  it believed the assets were absent on every run, and its teardown removed the whole tree rather
  than the two files it had created.

## [1.4.2] - 2026-08-16

### Added

- **A Remote control screen.** Connect to any machine by its RustDesk ID, with the server details
  filled in from this deployment's own configuration — an operator never types an ID server, a key
  or an endpoint. An ID that is not in the device list is accepted from an operator whose device
  permission is unrestricted, which is what a support desk needs when an ID arrives over the phone;
  anyone scoped to a group keeps that boundary, because otherwise typing an ID by hand would be a
  way around it.

### Changed

- **Nothing connects on its own, and there is no longer any way to make it.** A remote desktop
  session is visible on the other machine and interrupts whoever is sitting at it, so starting one
  must be a decision rather than a side effect of opening a page. **Connect** on a device now opens
  the Remote control screen with that ID filled in and waits. The viewer's auto-connect handling was
  removed outright rather than defaulted off, so no configuration value and no URL can bring it
  back; a browser test asserts that no socket is opened without a click.

### Fixed

- **The viewer rendered as a 300×150 thumbnail** with its toolbar wrapped into a column. Its
  stylesheet was pushed to a Blade stack the layout does not render, so every rule was silently
  discarded and the iframe fell back to its intrinsic size. This affected the diagnostics page too.
- Configuration injection into the viewer document is now verified. When it silently found nothing
  to replace, the viewer fell back to its manual connection form and asked the operator for server
  details they should never have to know; that now raises an error naming the cause.
- Compiled Blade views are cleared before they are rebuilt at start-up. `storage/` is a persistent
  volume, so views compiled by a previous image survive an upgrade, and `view:cache` does not remove
  what it finds there.

## [1.4.1] - 2026-08-16

### Added

- **The browser remote desktop can now be stood up without touching a reverse proxy.** Setting
  `RUSTDESK_WS_ID_UPSTREAM` and `RUSTDESK_WS_RELAY_UPSTREAM` — `host:port` as reachable from the
  container, so on a Compose network the service names — makes this runtime serve `/ws/id` and
  `/ws/relay` on the console's own hostname and certificate and forward them to `hbbs` and `hbbr`.
  The viewer derives its endpoints from `APP_URL`, so nothing else needs configuring: no second
  certificate, no extra public ports, and no hand-written WebSocket vhost.

  The trade-off is stated wherever the option is offered: this container joins the media path,
  which the direct arrangement exists to avoid. Explicit `RUSTDESK_WS_*_URL` values still win, so
  moving between the two is a configuration change rather than a redeployment.

  This also removes the easiest way to break the feature by hand. `hbbs` overwrites a connection's
  address with `X-Real-IP` — falling back to `X-Forwarded-For`, unvalidated — and keys its
  pending-response map on the result, so a proxy that forwards those headers makes concurrent
  operators behind one address take each other's connections. The runtime blanks them.

- **A Remote desktop page** under System reports every condition that would otherwise present as
  "cannot connect" against a server that is running perfectly well: viewer assets, ID server,
  server key, secure context, whether a forwarded HTTPS header is actually trusted, which transport
  is configured, and whether the upstreams answer from inside the container. It also probes the
  endpoint from the operator's own browser — the check that matters, and the only one the server
  cannot make on their behalf.

### Fixed

- An HTTPS console with no WebSocket endpoints configured rendered a viewer that looked ready and
  then failed to connect, which reads as an unreachable server rather than a missing setting. The
  device page now says which values are missing.

- Server-side tests for the viewer routes, which shipped in 1.4.0 without any: both routes re-run
  the operator's device scope, the iframe document is gated exactly like the page that embeds it,
  and no peer password appears in the injected configuration.

## [1.4.0] - 2026-08-16

### Added

- **Browser remote desktop.** A **Connect** action on each device opens a full remote desktop in
  the browser — screen, sound, mouse, keyboard, clipboard and chat — with no plugin, no download
  and no client install. The page speaks the RustDesk protocol directly to `hbbs` and `hbbr` over
  WebSocket, so this server is never in the media path and the feature adds no long-running process
  to operate.

  Working today: video over VP8, VP9, AV1, H.264 and H.265; switching between the peer's monitors;
  the remote cursor; Opus audio; mouse, keyboard, wheel and drag, with Ctrl+W and Escape reaching
  the remote machine in fullscreen; clipboard text and HTML in both directions; and chat with
  whoever is at the far end.

  Not yet implemented: **file transfer** and **terminal**. Direct peer-to-peer is not possible from
  a browser, so **every session is relayed** — budget relay bandwidth before offering this widely.

  Requires **Chrome or Chromium on desktop**, and a **secure context**: an HTTPS console needs a
  TLS terminator in front of ports 21118 and 21119, configured through `RUSTDESK_WS_ID_URL` and
  `RUSTDESK_WS_RELAY_URL`. The peer's own connection password is entered in the viewer; this server
  neither holds nor transmits it. See **[docs/web-client-deployment.md](docs/web-client-deployment.md)**
  for nginx and Caddy configuration and two traps worth reading before deploying.

  The session survives a dropped connection: a relayed link is not a reliable one, so the viewer
  reconnects with exponential backoff and full jitter. What it will **not** retry is the point —
  a wrong password would spend the peer's remaining attempts toward a lockout, and a refused
  encryption downgrade would invite whatever stripped it to keep asking.

  What the peer says is shown. Its message boxes — "waiting for the user to accept", a locked-out
  account, an elevation refusal — appear as notices instead of being dropped, and so do permission
  denials, which are signalled only as negatives and previously made a peer with keyboard control
  switched off indistinguishable from a broken client.

  **Windows elevation** is handled. A UAC prompt runs on the secure desktop, where the operating
  system discards injected input by design, and an elevated foreground window ignores input from a
  lower-integrity session — both of which look like a frozen screen. The viewer names the state and
  offers either a consent prompt at the remote machine or administrator credentials.

  The viewer is a standalone package under `web-client/` with no build step. The Docker image
  publishes it during the build; a source deployment runs
  `node web-client/scripts/install-assets.mjs` after upgrading.

- **A contributor assignment agreement** ([CLA.md](CLA.md)) and
  [CONTRIBUTING.md](CONTRIBUTING.md). Both are drafts pending legal review, and no contribution so
  far is affected.

- **An encrypted notes vault** (`scripts/vault.mjs`) keeps commercially sensitive working notes in
  the repository and its history without exposing them publicly. `DevOps/vault/vault.enc` is
  committed; the decrypted working copy and the passphrase are not.

## [1.3.0] - 2026-07-25

### Added

- A break-glass administrator. The first account is designated as protected and can no longer be
  demoted, disabled, deleted, forced to SSO-only sign-in, or demoted by a directory, so a wrong or
  unreachable identity provider can never remove the last way into the console. Manage the
  designation with `php artisan rustdesk:admin:protect`.
- `php artisan rustdesk:admin:reset <username>` recovers an account from a shell, with opt-in
  `--unlink-federated-identities`, `--clear-force-sso` and `--clear-2fa`. The last of these is the
  only path out of a lost second factor with no recovery codes remaining.
- `ADMIN_PASS` is now optional. When it is unset the initial administrator receives a generated
  password, printed once at first boot and written to `storage/app/.initial-admin-password` until
  that account signs in, after which the file is deleted. Setting `ADMIN_PASS` keeps today's
  behaviour and validation exactly.

### Changed

- Release candidates can now be published. A tag suffixed `-alpha.N`, `-beta.N` or `-rc.N`
  publishes its exact version and moves a new `:next` alias, while `:latest`, `:1` and `:1.3` stay
  on the last stable release, so an unpinned deployment never receives a candidate. Promotion is a
  stable tag on the same commit.

### Fixed

- The production runtime smoke read `docker logs` once immediately after container readiness, which
  could miss a line that had already been written. It now polls, so a slow log flush no longer fails
  the release gate.
- An LDAP directory could silently demote a local administrator on every sign-in. With
  `LDAP_SYNC=true`, attribute synchronization wrote `is_admin` from group membership, and that
  membership test returns false whenever `LDAP_ADMIN_GROUP` is unset, which is its default. The
  break-glass account is now exempt from directory-driven demotion.

- Identity-provider groups can grant console admin roles. A new **SSO role mappings** screen
  declares "membership of this LDAP/FreeIPA or OIDC group grants this role", and membership is
  reconciled at every sign-in across all four login paths. Role assignments now carry provenance,
  so federated grants are revoked when a user leaves a group while hand-assigned roles are left
  alone. A mapping never writes the legacy full-administrator flag, and mapping a group to a
  `global` role requires `SSO_ROLE_MAPPING_ALLOW_GLOBAL=true` on the server.
- OIDC providers gained a configurable group claim, read from the userinfo response, with dot
  notation for nested claims. Providers that emit groups only in the ID token (Entra ID) or not
  at all (Google) are not supported, because no ID token is parsed anywhere in this application.

### Fixed

- Active Directory truncating an oversized `memberOf` into `memberOf;range=` chunks is now
  detected and reported as an unreadable group list rather than as an empty one, so a truncated
  answer can never look like a removal.

## [1.2.0] - 2026-07-24

### Added

- Generic OIDC egress can now reach a self-hosted identity provider on a private network.
  `RUSTDESK_OIDC_ALLOWED_NETWORKS` trusts specific CIDR ranges (or a bare address for one host)
  and `RUSTDESK_OIDC_ALLOW_PRIVATE_NETWORKS` is a shorthand for the RFC 1918 ranges plus
  `fd00::/8`. Both are empty/false by default, so existing deployments are unchanged.

### Fixed

- OIDC discovery failures are now logged with the reason, the offending address, which discovered
  endpoint was rejected, the issuer, and the state of the trusted-network allowlist. Previously
  every exception was discarded and the sign-in screen reported a misconfigured provider
  regardless of the real cause, which made a correctly configured identity provider look
  broken ([#1]).
- The console SSO callback no longer reports a failed code exchange as an unlinked account. A
  wrong client secret or a rejected token endpoint now says the exchange failed and points at
  the log, instead of sending operators to look at linked identities and auto-registration.
- Host resolution no longer discards answers it had already collected when one DNS record type
  returns a server failure, which internal and split-horizon resolvers routinely do for `CNAME`
  or `AAAA`. Hosts published only through `/etc/hosts` (Compose `extra_hosts`, Kubernetes
  `hostAliases`) are now visible to destination validation instead of failing to resolve.

### Security

- Loopback, link-local, multicast, IPv4-mapped IPv6, NAT64/6to4/Teredo translation prefixes, and
  cloud instance-metadata addresses are refused for OIDC egress even when an operator lists
  them, and a trusted private address is accepted only for the issuer's own host. Unusable
  allowlist entries are discarded and named rather than silently widening or closing the
  boundary. Outbound webhooks are deliberately unaffected by the OIDC opt-ins.

## [1.1.0] - 2026-07-18

### Changed

- Replaced the production Apache runtime with Nginx and PHP-FPM in one supervised
  container. It preserves container port `80`, `/var/www/html/storage`, all existing application
  environment settings, the MariaDB startup/migration path, and reverse-proxy behavior as a
  drop-in replacement for the Apache runtime.
- Added validated, optional controls for Nginx connections and access logging, PHP-FPM pool size,
  spare workers, request recycling and slow logging, and graceful-drain duration. Request-body
  limits are derived from the configured recording chunk with upload headroom, and the one Nginx
  access log can be disabled without creating a duplicate PHP-FPM access log.
- Nginx now derives its default worker-process count from the tighter visible CPU count or Docker
  cgroup quota instead of over-provisioning from host CPUs. All runtime tuning and generated server
  configuration are rejected before migrations or first-run seeding can change persistent state.
- The image keeps an eight-second shutdown default for compatibility with unchanged Compose files.
  Bundled Compose examples pair a 30-second runtime drain with a 35-second
  `stop_grace_period` so in-flight work has more time to complete.
- Explicit `TRUSTED_PROXIES=*` is supported, and bundled Compose files use it when the variable is
  unset for convenient LAN/reverse-proxy deployment. Runtime logs warn that wildcard mode trusts
  forwarded client IP and scheme values from every immediate caller. Exact proxy IPs/CIDRs remain
  the recommended setting whenever direct application-port access is possible.

### Security

- FastCGI is restricted to a permission-controlled Unix socket; PHP-FPM does not listen on or
  publish TCP port `9000`. Nginx executes only Laravel's exact front controller, denies dotfiles
  and other PHP paths, hides runtime versions, preserves the restricted trusted-proxy header
  surface, and keeps streamed response buffering disabled.
- Native AMD64 and ARM64 image gates start each exact release digest with disposable
  MariaDB and verify runtime syntax, socket isolation, HTTPS proxy recovery, secure cookies,
  static assets and API behavior, request-size and protected-path boundaries, secret/build-tool
  removal, managed-process failure, and graceful `SIGQUIT`/`SIGTERM` handling.
- Removed the C/C++ compiler drivers, `make`, and Linux header package after extension compilation.
  A same-database Trivy scan on 2026-07-18 found no fixable high/critical vulnerability in the
  final release candidate; vulnerability databases and unfixed vendor findings remain time-sensitive.

### Performance

- The digest-pinned PHP-FPM extension layer is shared by dependency assembly and the final image,
  so extensions compile once, after which the C/C++ compiler drivers, `make`, and Linux kernel
  headers are removed. Nginx/tini installation and Composer assembly use independent BuildKit
  branches, while source-only changes continue to reuse locked dependencies. One local Docker
  Desktop implementation run rebuilt the invalidated extension layer in 74.3 seconds; a warm
  source rebuild measured 5.9 seconds and a fully cached verification took 0.84 seconds. These are
  cache observations, not CI or capacity guarantees.
- Added a reproducible Apache-versus-Nginx heartbeat harness with isolated MariaDB datasets,
  keep-alive and no-reuse profiles, fixed resource limits, payload-fingerprint parity checks, and
  machine-readable output. A short post-fix 300-RPS local run completed without failures, drops, or
  wire mismatches at about 7 ms p95 for both runtimes while the candidate used less sampled CPU and
  app memory. This is useful tuning evidence, not certification for a 10,000-device fleet; large
  operators should canary their own workload and retain the documented v1.0.1 rollback pin.

See the [complete v1.1.0 release notes](docs/releases/v1.1.0.md) for upgrade, proxy-security,
capacity, rollback, and verification details.

## [1.0.1] - 2026-07-17

### Changed

- Dark mode is now the first-visit default on authentication and administration pages, regardless
  of the operating-system color preference. An explicit saved light or dark choice remains
  persistent and is never overridden by later operating-system theme changes.

### Performance

- The production image now compiles its PHP extensions once per architecture and shares that
  pinned PHP-Apache layer between dependency assembly and the final runtime. Composer downloads
  are cached independently of application source changes, while the final image still excludes
  Composer and the extension installer.
- Release images now build concurrently on native AMD64 and ARM64 GitHub runners instead of
  compiling ARM dependencies through QEMU. Each architecture is published by digest and
  smoke-tested before a CI-gated final manifest moves public image tags; architecture-specific
  GitHub and registry caches preserve fast repeat builds.

See the [complete v1.0.1 release notes](docs/releases/v1.0.1.md) for upgrade and verification
details.

## [1.0.0] - 2026-07-17

First stable release of the independent RD-API-Server application.

### Highlights

- RustDesk-compatible client API and a server-rendered administration console built with PHP
  8.5, Laravel 13, Blade, jQuery, and Bootstrap 5.
- Device, user, group, strategy, address-book, session, recording, alarm, and audit management.
- Strategy/settings push, deployment tokens, device approval, preset auto-registration, API keys,
  webhooks, OIDC/OAuth, LDAP/AD, email, and TOTP two-factor authentication.
- MariaDB with InnoDB as the sole supported database and multi-architecture Docker images for
  AMD64 and ARM64.
- Explicit reverse-proxy trust, secure HTTPS session-cookie support, login throttling, scoped
  administration permissions, and hardened credential and request boundaries.
- Modern dark and light WebUI with responsive layouts and accessibility coverage.

### Deployment requirements

- Existing SQLite installations must complete the documented manual migration to MariaDB before
  upgrading. No automated SQLite converter is included.
- HTTPS deployments must configure the public origin, explicitly trust only the proxy address or
  isolated proxy-network CIDR seen by the application, enable secure session cookies, and prevent
  direct access around the proxy. Wildcard proxy trust is intentionally unsupported.
- Production installation requires a unique first-run administrator password and stable
  application-key storage.

See the [complete v1.0.0 release notes](docs/releases/v1.0.0.md) for installation, upgrade,
security, and verification details.

[Unreleased]: https://github.com/GigaionLLC/RD-API-Server/compare/v1.12.0...HEAD
[1.12.0]: https://github.com/GigaionLLC/RD-API-Server/compare/v1.11.0...v1.12.0
[1.11.0]: https://github.com/GigaionLLC/RD-API-Server/compare/v1.10.0...v1.11.0
[1.10.0]: https://github.com/GigaionLLC/RD-API-Server/compare/v1.9.0...v1.10.0
[1.10.0-beta.8]: https://github.com/GigaionLLC/RD-API-Server/compare/v1.10.0-beta.7...v1.10.0-beta.8
[1.10.0-beta.7]: https://github.com/GigaionLLC/RD-API-Server/compare/v1.10.0-beta.6...v1.10.0-beta.7
[1.10.0-beta.6]: https://github.com/GigaionLLC/RD-API-Server/compare/v1.10.0-beta.5...v1.10.0-beta.6
[1.10.0-beta.5]: https://github.com/GigaionLLC/RD-API-Server/compare/v1.10.0-beta.4...v1.10.0-beta.5
[1.10.0-beta.4]: https://github.com/GigaionLLC/RD-API-Server/compare/v1.10.0-beta.3...v1.10.0-beta.4
[1.10.0-beta.3]: https://github.com/GigaionLLC/RD-API-Server/compare/v1.10.0-beta.2...v1.10.0-beta.3
[1.10.0-beta.2]: https://github.com/GigaionLLC/RD-API-Server/compare/v1.10.0-beta.1...v1.10.0-beta.2
[1.10.0-beta.1]: https://github.com/GigaionLLC/RD-API-Server/compare/v1.9.0...v1.10.0-beta.1
[1.6.2]: docs/releases/v1.6.2.md
[1.6.1]: docs/releases/v1.6.1.md
[1.6.0]: docs/releases/v1.6.0.md
[1.5.0]: docs/releases/v1.5.0.md
[1.4.6]: docs/releases/v1.4.6.md
[1.4.5]: docs/releases/v1.4.5.md
[1.4.4]: docs/releases/v1.4.4.md
[1.4.3]: docs/releases/v1.4.3.md
[1.4.2]: docs/releases/v1.4.2.md
[1.4.1]: docs/releases/v1.4.1.md
[1.4.0]: docs/releases/v1.4.0.md
[1.3.0]: docs/releases/v1.3.0.md
[1.2.0]: docs/releases/v1.2.0.md
[#1]: https://github.com/GigaionLLC/RD-API-Server/issues/1
[1.1.0]: docs/releases/v1.1.0.md
[1.0.1]: docs/releases/v1.0.1.md
[1.0.0]: docs/releases/v1.0.0.md
