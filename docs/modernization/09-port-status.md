# 09 · Port Status — Parity Checklist (Go ➜ PHP)

> ## ✅ Port complete — this checklist is historical
> The Go server has been **retired**; the repo is single‑stack PHP. The entire client API
> (`/api/*`), the admin console, and the Pro‑parity feature set have shipped and are verified
> green (Pint, PHPStan L5, PHPUnit + Playwright). The ⬜/🟦 marks in the **PHP** columns below
> are from the in‑progress rewrite and are **out of date** — for the accurate current feature
> status and remaining roadmap, see **[04-gap-analysis.md](04-gap-analysis.md)** (top section).
> This file is kept for history only.

## Current production runtime (v1.2.0, 2026-07-24)

`v1.2.0` is an application-only minor release over `v1.1.0`; the runtime, image contract, client
paths, JSON keys, and response shapes below are unchanged by it. It adds a deny-by-default
trusted-network opt-in so a self-hosted OIDC provider on a private network can be reached
(`RUSTDESK_OIDC_ALLOWED_NETWORKS`, `RUSTDESK_OIDC_ALLOW_PRIVATE_NETWORKS`), reports the real
reason an OIDC sign-in was rejected, and fixes two host-resolution defects shared by the OIDC and
webhook destination guards. No schema migration and no required configuration change.

The v1.1.0 application uses an Nginx + PHP-FPM container runtime. It is
a drop-in runtime change rather than a RustDesk API port change: container port `80`, persistent
`/var/www/html/storage`, MariaDB initialization, client paths, JSON keys, and response shapes
remain unchanged.

Stable release `v1.1.0` is published from commit `3755425`. Container aliases `1.1.0`, `1.1`,
`1`, `latest`, and the full-SHA tag resolve to the verified AMD64/ARM64 manifest digest
`sha256:7ed0b357f2ab3d27a793f851cfc5458f2a16b0f1c00693b5eb6da373aafe90a0`.

The proxy configuration now accepts an explicit `*`, and bundled Compose files default an unset
value to that convenience mode. Startup warns that wildcard mode trusts forwarded client IP and
scheme values from every immediate caller. Exact application-observed proxy IPs/CIDRs remain the
recommended production restriction whenever another caller can reach the application HTTP port.

Nginx talks to PHP-FPM only through the permission-restricted
`/run/php/rustdesk-api.sock`; there is no live or published TCP FastCGI port. Startup rejects
invalid optional worker, connection, access-log, body-limit, slow-log, and drain values before
database migrations. Nginx derives its process count from the tighter visible-CPU/cgroup quota by
default. The body ceiling follows the recording chunk plus headroom, Nginx owns the single
toggleable access log, and a peer supervisor fails the container if either server dies. The image keeps an eight-second
drain for unchanged Compose compatibility, while bundled Compose files pair a 30-second drain with
a 35-second orchestrator stop grace.

Native AMD64/ARM64 publication jobs require a real MariaDB-backed runtime smoke covering
syntax, socket/TCP isolation, HTTP/API/proxy parity, secure cookies, request and path boundaries,
secret/build-tool removal, child-process failure, and graceful in-flight shutdown. A separate
fixed-resource Apache/Nginx harness supplies capacity evidence. The full fleet-capacity trials and
public reverse-proxy canary were not completed before the user-authorized v1.1.0 promotion, so the
release does not claim 10,000-device certification. Large deployments should canary their own
traffic and retain the documented immutable v1.0.1 rollback reference.

A short local, payload-matched 300-heartbeat-RPS tuning run passed both keep-alive and no-reuse
profiles for both runtimes with zero failures, drops, or wire mismatches and roughly 7 ms p95
latency. The quota-aware Nginx runtime used less sampled CPU and app memory in that run. This
supports the web-tier change but does not replace the outstanding steady, recovery,
background-route, or public 1Panel qualification work.

## Current database support (2026-07-14)

The current PHP application supports **MariaDB with InnoDB only**. Runtime, development,
PHPUnit, CI, browser tests, and screenshot fixtures use MariaDB; destructive fixtures have
dedicated tmpfs-backed schemas and cannot reuse the persistent development database. Other
database engines are rejected before migrations.

This is a breaking deployment boundary. Existing MariaDB operators with an explicit
`DB_CONNECTION=mysql` setting first back up and pass the read-only
[InnoDB engine audit](../../Wiki/database/database-index.md#upgrade-boundary), then rename it to
`DB_CONNECTION=mariadb` without moving or rewriting compliant InnoDB data.
An installation using the retired SQLite path must complete the
[manual SQLite-to-MariaDB migration boundary](../sqlite-to-mariadb.md) on the last compatible
release before upgrading, or remain on that release. No automated converter is included. The
parity tables below describe the historical Go-to-PHP rewrite and are intentionally unchanged.

## Current admin two-factor status (2026-07-15)

Personal authenticator setup and removal now require a completed console sign-in from the last
five minutes. The encrypted proof is account-, credential-, and regenerated-session-ID-bound;
stale sessions can review status but cannot reveal a pending setup secret or change two-factor
state, and competing management requests are session-serialized. This works for local, LDAP, and
SSO administrators through their normal application sign-in path. Removal requires the current
authenticator or an unused recovery code unless that exact enrollment was just verified during
local/LDAP sign-in; the carried proof cannot survive factor replacement. Console SSO neither
layers local TOTP onto the callback nor guarantees that the provider prompts again, so provider
MFA/step-up policy remains the operator's responsibility and an SSO removal still requires a
factor code.

TOTP enrollment is available only to accounts with console access through their protected
personal settings. Generic user create/edit screens and requests can select only `off` or `email`
for inactive accounts; an active authenticator is read-only and its seed, confirmation time, and
recovery list are preserved. A MariaDB repair migration validates all encrypted seeds before
writing, normalizes historical partial states, and enforces the canonical active/inactive
invariant with a named CHECK whose byte-exact policy comparisons cannot be weakened by MariaDB's
case-insensitive text collation. This changes no RustDesk client keys or paths.

Email verification now has the same durable state discipline: its exact policy requires a
nonblank challenge destination in admin, API v1, CLI, and LDAP synchronization paths, backed by a
named MariaDB CHECK. The migration aborts before DDL and reports affected account IDs instead of
silently changing configured second-factor intent to password-only. Operators explicitly repair
the address or policy before retrying with legacy writers quiesced.

## Current address-book integrity status (2026-07-15)

Personal address books now have an explicit nullable marker backed by a one-per-owner MariaDB
unique index. Migration backfill preserves ordinary same-named books and dependent data, while
read-only preflights reject ambiguous or incompatible historical state before DDL. A separate
unique index on `(address_book_id, rustdesk_id)` prevents duplicate peer identity within one book;
its preflight reports historical duplicate pairs instead of silently choosing between their
credentials or metadata. Existing RustDesk routes, keys, status codes, and response shapes are
unchanged. These constraints protect identity only; the separate `max_peers` quota check is not
claimed as concurrency-durable.

## Current admin UI status (2026-07-15)

The historical table below predates the completed full-surface WebUI modernization. The
current admin console is a server-rendered Blade + jQuery + Bootstrap 5 application with a
warm-mineral dark/light theme, locally vendored frontend assets, a responsive grouped
navigation shell, and shared accessible confirmation, toast, combobox, and chart behavior.
Playwright now covers desktop dark, desktop light, tablet dark, and mobile dark projects, with
axe scans for login and representative authenticated pages. This visual refresh does not
change the client API or RustDesk wire contract. The final Docker gates passed 532 PHPUnit tests /
3,018 assertions, Pint across 275 files, PHPStan with no errors, JavaScript/vendor/Blade/Compose
checks, and dependency audits with no advisories. The 80-case four-project Playwright matrix
passed 68 tests with 12 intentional screenshot-mode skips.

Tracks parity of the PHP rewrite against the legacy Go implementation and the client
contract. Status: ⬜ not started · 🟦 in progress · ✅ done+verified.

## Client API (`/api/*` — doc 02) — wire‑compatible, do not rename JSON keys/paths
| Endpoint | Go | PHP | Notes |
|----------|:--:|:---:|------|
| `GET /api/` · `/api/version` | ✅ | ⬜ | |
| `POST /api/login` (+2FA) | ✅(no 2FA) | ⬜ | add TOTP/email per doc 02 §3–4 |
| `GET /api/login-options` | ✅ | ⬜ | |
| `POST /api/oidc/auth` · `GET /api/oidc/auth-query` | ✅ | ⬜ | |
| `POST /api/logout` · `currentUser` · `user/info` | ✅ | ⬜ | |
| `POST /api/heartbeat` | ⚠️ stub | ✅ | strategy-push + change-detection verified |
| `POST /api/sysinfo` · `sysinfo_ver` | ⚠️ | ✅ | presets (enrollment-only since v1.7.0) + ID_NOT_FOUND gating verified |
| `GET/POST /api/ab*` (personal+shared) | ✅ | ⬜ | |
| `POST /api/audit/conn` · `audit/file` | ✅ | ⬜ | |
| `POST /api/record` | ❌ | ⬜ | new (recording upload) |
| `POST /api/devices/deploy` · `devices/cli` | ❌ | ⬜ | new (deployment) |

## Admin console
| Area | Go | PHP | Notes |
|------|:--:|:---:|------|
| Auth/login + captcha | ✅ | 🟦 | login page renders (dark theme); auth logic next |
| Dashboard (stats/charts) | ⚠️ | 🟦 | shell + ApexCharts render w/ demo data; wire real stats |
| Users | ✅ | ⬜ | |
| Devices/Peers | ✅ | ⬜ | + live online/sessions |
| Address books (+collections/rules) | ✅ | ⬜ | |
| Tags · Groups · Device groups | ✅ | ⬜ | |
| OAuth providers | ✅ | ⬜ | |
| LDAP/AD | ✅ | ⬜ | |
| Audit logs (conn/file) | ✅ | ⬜ | + alarm, console-op |
| Login logs | ✅ | ⬜ | |
| Share records (guest) | ✅ | ⬜ | |
| Server commands (hbbs/hbbr) | ✅ | ❌ | **not implemented** — `ServerCmd` is unused. Both servers take commands only on a non-WebSocket loopback TCP connection (their admin console), which this container can never legitimately be; see [web-client-deployment.md §7](../web-client-deployment.md#7-never-tcp-proxy-21115-or-21117-from-localhost) |
| Tokens / API keys | ⚠️ session | ⬜ | scoped keys |

## New / borrowed features (doc 04/06)
| Feature | PHP | Notes |
|---------|:---:|------|
| Mail/SMTP (templates + logs) | ⬜ | ref: lantongxue |
| 2FA TOTP + email verification | ⬜ | ref: lantongxue |
| Session management | ⬜ | auth-token rotation |
| Version-capability gating | ⬜ | ref: lantongxue |
| Strategy settings-push | ✅ | heartbeat config_options push, priority device>user>group, verified |
| Preset auto-registration | ✅ | sysinfo OPTION_PRESET_* → strategy/device-group/address-book on first upload only, fill-blanks, existing groups only (v1.7.0), verified |
| Online status from hbbs (opt-in) | ✅ | `RUSTDESK_HBBS_PRESENCE` — `OnlineRequest`/`OnlineResponse` on rendezvous port − 1 (21115), chunked, 30 s cache, ≤1 s budget; folded into `DeviceOnlineStatus` with the heartbeat, source shown on the device list |
| Relay end-to-end check | ✅ | Diagnostics → "Check the relay": pairs two connections through hbbr with a fresh uuid + the server key and requires bytes to round-trip; admin-only, rate-limited, refuses a loopback relay |
| Access control / roles | ⬜ | teams/MSP |
| Connection rules (allow/deny, default action, tester) | ✅ | ordered rules per user/group → device/group/all, one evaluator shared by tester and enforcement, deny queued on the force-disconnect channel (`rd:disconnect:*`) after the audit report, alarm `access_rule_denied`; after-the-fact by design — see [../access-rules.md](../access-rules.md) |
| Control roles (per-session permissions) | ⬜ | model + console shipped; **not enforced**: no RustDesk 1.4.9–1.5.5 channel accepts a per-session set, and a device strategy cannot be scoped to the rule's subject |

## Cross-cutting
| Item | Status |
|------|:------:|
| English: identifiers/comments | ⬜ |
| English: docs/README | ⬜ |
| Docker dev stack green | ✅ |
| Admin shell renders (login+dashboard, verified) | ✅ |
| Playwright E2E | ⬜ |
| Pint/PHPStan/ESLint gates | ⬜ |
