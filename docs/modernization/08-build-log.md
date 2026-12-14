# 08 - Build Log (PHP rewrite)

Chronological record of what was built and its verification state. Newest at top.

## 2026-12-13 - 1.10.0-beta.6 strategy push correctness, strategy secrets, installer name (verified)

- **Stale options after a strategy change.** The client merges `config_options` into its settings
  and leaves an omitted key untouched, so a device moved off a strategy (or whose strategy set a
  key back to "Default") kept the old value. Verified in the client at every supported tag
  1.4.9-1.5.5 (`handle_config_options`, `src/hbbs_http/sync.rs:360-378`): a key pushed as `""` is
  removed (built-in default) or set empty (where the client ships a `DEFAULT_SETTINGS` value);
  every other key is left alone. Each device now records the keys earlier pushes set
  (`devices.strategy_managed_keys`) and receives `""` for each of them the effective strategy no
  longer sets, including when no strategy applies any more. A key in the client's
  `BLOCKED_CONFIG_OPTIONS` is never cleared. See
  [02-client-api-contract.md](02-client-api-contract.md) §1 "Clearing and versioning".
- **Push versioning.** The wire `modified_at` was `time()`, so two saves within a second, or a
  switch between two strategies saved in the same second, produced no push. The client only
  compares it for equality (`sync.rs:287-293`) and stores it as `strategy_timestamp`, so the value
  is now `StrategyService::pushVersion()`: the first 52 bits of a SHA-256 over the sorted
  `config_options` + `extra` maps, still a JSON integer the client reads as `i64`, never 0.
- **Strategy secrets at rest.** `strategies.options` holds credentials (`proxy-password`,
  `default-connect-password`, TURN credentials in `ice-servers`, any custom secret), so the column
  is encrypted with the application key (`encrypted:array` cast +
  `2026_12_13_300002_encrypt_strategy_options`, reversible and idempotent). The whole map is
  encrypted rather than a "sensitive keys" list, because custom keys are free-form and such a list
  would always lag behind; nothing queries inside the column. `ice-servers` is now marked
  `sensitive` in `config/client_options.php`. The editor never echoes a stored credential: the
  field renders empty ("Stored — leave blank to keep"), blank keeps it, and "Clear the stored
  value" removes it. See [Wiki/core/15-security.md](../../Wiki/core/15-security.md) §Credential
  Storage Boundary.
- **Renamed installer.** `rustdesk-host=…,key=…,.exe` cannot carry the API server (a file name
  cannot hold `:` or `/`, and the client takes `lic.api` verbatim with no scheme) and breaks on a
  base64 key containing `/`. The client also parses `rustdesk-licensed-<reversed base64url
  json>.exe` — at every tag 1.4.9-1.5.5 (`src/custom_server.rs:93-112`) — which carries host, relay,
  API server and key as `[A-Za-z0-9_-]` only. The generator emits that form, retrying with JSON
  leading whitespace until the payload avoids the parser's traps (`--`, a leading `-`, a trailing
  `exe`). `installerFilenameProblems()` now only refuses a missing ID server or a name over 255
  characters. See [11-client-feature-opportunities.md](11-client-feature-opportunities.md) §6.
- Verified in the toolchain: Pint (365 files), PHPStan (`--memory-limit=512M`), full PHPUnit
  (`--profile test`: 1044 passed, 7 skipped), ESLint, and Playwright (`--profile e2e`: 89 passed,
  31 skipped).
## 2026-12-13 - Connection rules: enforced access decisions, tester, control roles

- **Rules (new layer):** `access_rules` (one subject: user or user group; at most one target:
  device, device group, or all devices; action, priority, enabled) + `control_roles`. Evaluated by
  `AccessRuleService` in `priority, id` order; the first enabled match decides, otherwise the
  configurable default action (allow when unset, so an upgrade changes nothing).
- **Enforcement is after the fact:** `/api/audit/conn` reports a session that is already up, so a
  denied session is queued on the existing `rd:disconnect:<peer>` force-disconnect channel and the
  device closes it on its next heartbeat, with an `access_rule_denied` alarm. Attribution comes from
  the controller's peer id → enrolled device owner; an unattributed session is recorded, not closed.
  A pre-connect refusal needs `hbbs` to consult the rules (Pro capability).
- **Console:** People → Connection rules (list, CRUD, default action) plus a tester that runs the
  same evaluator; People → Connection rules → Control roles. Permissions
  `access_rules.view` / `access_rules.edit`; writes are full-admin-only.
- **Control roles are recorded, not enforced:** no client 1.4.9–1.5.5 channel accepts a per-session
  permission set and a device strategy cannot be scoped to the rule's subject.
- Verified in the toolchain: Pint, PHPStan (level 5), full PHPUnit, ESLint, Playwright E2E.
  Details: [docs/access-rules.md](../access-rules.md).

## 2026-09-28 - v1.7.0 security hardening from the adversarial review (verified)

- **Presets (F1):** `/api/sysinfo` presets apply on the first accepted upload only
  (`devices.presets_applied_at`), fill blanks, never overwrite admin assignments, and match
  existing strategies/device groups only (no group creation). Legitimate first-contact filing kept.
- **Scope (F3):** strategy scope includes direct `devices.strategy_id` references; delegated deploy
  tokens are scope-bounded on `/api/devices/cli` and `/api/devices/deploy`; redirect/proxy option
  keys are full-admin-only (`ClientConfigService::FULL_ADMIN_ONLY_OPTION_KEYS`).
- **OIDC (F2):** callback renders an approval page; `POST /api/oidc/confirm` (nonce + SameSite=Strict
  cookie) issues the token. Client polling unchanged. `/api/oidc/auth` throttled; Nginx access log
  redacts the poll/callback query strings.
- **At rest (F5):** `auth_tokens`/`deploy_tokens` → `token_hash` (existing rows hashed in place,
  still valid); `oauth_sessions` keyed by digest with encrypted `auth_body`; peer `password`/`hash`
  encrypted; new deploy tokens default to a 365-day expiry.
- **Viewer (F4):** runtime Nginx 404s the standalone `viewer.html`; standalone mode requires
  encryption and takes no host/key from the URL; RD_CONFIG hex-escaped.
- **Login (F6–F9):** per-account failure ceiling (before LDAP), IPv6 /64 limiter buckets,
  post-password state messages with timing parity, console email verification, single-use TOTP.
- **Headers (F10):** `SecurityHeaders` middleware on the web group (nosniff, referrer policy,
  frame-ancestors 'self', HSTS on HTTPS only).
- Verified in the toolchain (`docker compose -f docker/compose.toolchain.yml`): Pint, PHPStan,
  full PHPUnit (`--profile test`), web-client `node --test` + `vendor.mjs --check`, Playwright E2E
  (`--profile e2e`, `docker/e2e.sh`), and `nginx -t` plus a functional 404/log-redaction check of
  the rendered runtime template.

## 2026-07-24 - Opt-in trusted private networks for OIDC egress (verified)

- Added `App\Support\TrustedPrivateNetworks`, the parser and matcher behind
  `RUSTDESK_OIDC_ALLOWED_NETWORKS` and `RUSTDESK_OIDC_ALLOW_PRIVATE_NETWORKS`. Both default to
  closed, so a deployment that does not set them keeps the previous globally-routable-only
  boundary exactly. Reported in [issue #1](https://github.com/GigaionLLC/RD-API-Server/issues/1)
  by an operator whose Authentik instance resolved to `10.169.169.253`.
- Trusting a range is deliberately narrow. A permanently blocked set (loopback, link-local,
  multicast, IPv4-mapped IPv6, NAT64/6to4/Teredo, cloud instance metadata) is evaluated before
  the allowlist and cannot be overridden; entries that fall wholly inside it, carry host bits,
  use a catch-all or sub-`/8`/`/7` prefix, or fail to parse are discarded and named; and a
  private address is accepted only for the issuer's own host, so a hostile discovery document
  cannot aim a token POST at another internal service. The opt-ins do not apply to webhooks.
- Replaced the silent `catch (\Throwable) { return null; }` in `OauthService::discoverOidc()`
  with a reported failure carrying the reason, issuer, offending address, rejected endpoint,
  HTTP status, and allowlist state. Both the issuer and any transport message are reduced to a
  form that cannot carry userinfo or a query string, and the sign-in screen keeps a generic
  message because the SSO routes precede authentication.
- Split the console SSO callback's single null branch, which previously reported every failed
  code exchange as an unlinked account and sent operators hunting through linked identities for
  a wrong client secret. `OauthService::webResolveUser()` now returns which of the two occurred.
- Fixed two resolver defects shared by `OidcDnsResolver` and `WebhookDnsResolver`: a combined
  `dns_get_record()` bitmask discards every record already collected when any single record type
  hard-fails (internal and split-horizon resolvers routinely SERVFAIL on `CNAME`/`AAAA`), and it
  never enters the name service switch, so `/etc/hosts` publications were invisible to
  validation. Both sources are now unioned, which can only widen the answer set the guards must
  approve.
- Name resolution is IPv4-only for the name-service half, because PHP has no IPv6 form of that
  lookup. An identity provider published solely as an IPv6 hosts entry still needs an `AAAA`
  record; this is stated in the resolver, the security wiki, and QUICKSTART rather than pulling
  `ext-sockets` into the runtime image for it.
- **Verified in Docker:** Pint across 281 files, PHPStan across 179 files, and the isolated
  MariaDB PHPUnit suite at 590 tests / 3,176 assertions (up from 586 / 3,163).
  `OidcDestinationSecurityTest` grew from 15 to 29 methods and all 18 pre-existing
  deny-by-default data sets still pass untouched, alongside new `OidcDiscoveryDiagnosticsTest`
  and `Tests\Unit\OidcDnsResolverTest` files, two `AdminSsoLoginTest` cases for the split
  callback message, and a `WebhookDestinationSecurityTest` case proving the OIDC opt-ins never
  widen webhook egress.

## 2026-07-18 - v1.1.0 stable release

- Advanced the source-controlled application version and exact API assertion to `1.1.0`, promoted
  the Nginx/PHP-FPM runtime and wildcard trusted-proxy behavior into the public changelog, and
  added upgrade, rollback, capacity-scope, and proxy-security release notes. No schema, storage,
  route, or RustDesk response-shape change is included.
- The pre-release main candidate passed
  [CI run 29670381387](https://github.com/GigaionLLC/RD-API-Server/actions/runs/29670381387):
  540 PHPUnit tests / 3,054 assertions, Pint across 278 files, PHPStan across 178 files,
  JavaScript/vendor checks, 69 Playwright tests with 15 intentional skips, native AMD64/ARM64
  build and live-runtime smoke, and final multi-architecture manifest/provenance verification.
- **Exact v1.1.0 metadata verification:** the isolated MariaDB suite again passed 540 tests / 3,054
  assertions; Playwright passed 69 tests with 15 intentional skips; Pint, PHPStan, ESLint, the
  20-file vendor check, strict Composer validation, Composer/npm audits, Actionlint, ShellCheck,
  changed-document links, and diff checks passed. A cached source build completed in 35.4 seconds
  including the production smoke, which passed HTTP, proxy, FastCGI, security, managed-process
  failure, graceful shutdown, and the `1.1.0` version assertion.
- The full 10,000-device capacity matrix and public 1Panel canary were not completed. The user
  explicitly authorized stable v1.1.0 promotion with that limitation documented; the immutable
  v1.0.1 image remains the one-service rollback path for operators that need more canary time.
- Release-preparation commit `3755425` passed
  [main CI run 29671761606](https://github.com/GigaionLLC/RD-API-Server/actions/runs/29671761606).
  Annotated tag `v1.1.0` then passed
  [release run 29671977593](https://github.com/GigaionLLC/RD-API-Server/actions/runs/29671977593)
  and published `1.1.0`, `1.1`, `1`, `latest`, and the full-SHA tag for AMD64 and ARM64 at
  `sha256:7ed0b357f2ab3d27a793f851cfc5458f2a16b0f1c00693b5eb6da373aafe90a0`.
  The first ARM64 attempt hit a log-visibility race while checking the wildcard startup warning;
  its failure diagnostics already contained the expected warning, and the failed-job retry passed
  the unchanged image before the final manifest was promoted.
- Published the [v1.1.0 GitHub Release](https://github.com/GigaionLLC/RD-API-Server/releases/tag/v1.1.0)
  as a stable release. Every public alias was independently inspected after publication and
  resolved to the recorded manifest digest.

## 2026-07-18 - Nginx/PHP-FPM runtime candidate (capacity and canary pending)

- Added explicit `TRUSTED_PROXIES=*` support and made it the bundled Compose default when the
  variable is unset, as a convenience for isolated LAN/reverse-proxy deployments. Startup emits a
  warning because wildcard mode trusts forwarded client IP and scheme values from every immediate
  caller. Exact proxy IPs/CIDRs remain the recommended restriction when direct port access is
  possible; `**`, `REMOTE_ADDR`, and `/0` equivalents remain rejected.
- **Wildcard proxy verification:** all 540 PHPUnit tests passed with 3,054 assertions, including
  the wildcard client-IP boundary and the existing forwarded-host/port/prefix rejection coverage.
  Pint passed across 278 files, PHPStan passed across 178 files, Actionlint and ShellCheck passed,
  all three bundled Compose files rendered the wildcard default and exact override correctly, and
  the production runtime smoke passed its HTTP, HTTPS-proxy, FastCGI, failure, shutdown, and
  wildcard-warning checks. PHPUnit explicitly clears proxy trust so deployment defaults from a
  copied `.env.example` cannot weaken tests that exercise the untrusted-caller baseline.
- Reworked the production-image source into a single-container Nginx + PHP-FPM candidate while
  preserving container port `80`, `/var/www/html/storage`, the existing environment contract,
  MariaDB initialization, and reverse-proxy topology. FastCGI uses only the
  permission-restricted `/run/php/rustdesk-api.sock`; no TCP `9000` listener is configured or
  published.
- Added startup-rendered, range-checked Nginx and FPM tuning. The request-body ceiling is derived
  from the configured recording chunk plus 1 MiB, never below 5 MiB; request buffering protects
  FPM workers while response buffering stays off for streamed exports/downloads. Nginx owns one
  stdout access log controlled by `NGINX_ACCESS_LOG_ENABLED`, with duplicate FPM access logging
  disabled.
- Added a `tini`-backed peer supervisor that treats an unexpected Nginx or FPM exit as container
  failure and translates both the declared `SIGQUIT` and explicit `SIGTERM` paths into a bounded
  graceful drain. The image default is eight seconds for compatibility with an unchanged
  Compose ten-second timeout; bundled Compose files pair a 30-second drain with
  `stop_grace_period: 35s`.
- Retained the compile-once extension/dependency layering on the digest-pinned official PHP-FPM
  base, then removed the C/C++ compiler drivers, `make`, and Linux kernel headers from every
  downstream stage. The runtime-only Nginx/tini branch can build in parallel with Composer
  assembly. **Local implementation evidence:** one Docker Desktop run rebuilt the invalidated
  extension layer and assembled the image in 74.3 seconds; a warm application/source rebuild
  measured 5.9 seconds and a fully unchanged build measured 0.84 seconds. Those figures validate
  cache reuse for that machine; they are not CI-duration or request-capacity evidence.
- Extended each native AMD64/ARM64 digest smoke gate to boot the real image with disposable
  MariaDB and verify Nginx/FPM syntax, socket permissions and TCP isolation, migrations,
  health/version/static/API behavior, trusted HTTPS proxy and client-IP recovery, secure cookies,
  body-size and protected-path boundaries, hidden runtime versions, build-tool/bootstrap-secret
  removal, managed-child failure, and in-flight shutdown for both stop signals.
- Added an isolated, fixed-resource Apache-versus-Nginx heartbeat harness for keep-alive and
  no-reuse profiles with deterministic data, per-profile disposable stacks, application-payload
  parity fingerprints, and machine-readable output. A short post-fix 300-RPS local tuning run gave
  all four runtime/profile cases zero failures, drops, and wire mismatches at about 7 ms p95;
  Nginx sampled 17.7%-84.2% less app memory across the two profiles. This is not the required
  three-trial fleet-capacity or public 1Panel canary result. Stable `latest` therefore remains the
  published Apache-based v1.0.1 manifest; main candidates use full-commit SHA discovery tags paired
  with content digests and cannot move stable channels.
- A same-database Trivy scan after removing the compiler drivers and Linux header package reported
  no fixable high/critical issue in the candidate. The candidate had 49 high and 16 critical
  unfixed Debian findings versus 181 high, 17 critical, and four fixable findings in the published
  v1.0.1 control. These time-sensitive counts are baseline evidence, not an exploitability
  assessment.

## 2026-07-17 - v1.0.1 patch release (published)

- Synchronized source-controlled version `1.0.1`, its exact API assertion, public changelog,
  README stable-release guidance, release notes, version history, and upgrade instructions. The
  patch introduces no schema or RustDesk wire-contract change.
- **Full Docker verification:** PHPUnit passed 538 tests / 3,051 assertions; Playwright passed 69
  tests with 15 intentional screenshot/project skips; Pint passed 275 files; PHPStan passed 177
  files; ESLint, 20-file vendor integrity, strict Composer validation, Composer/npm audits,
  Compose rendering, Bash syntax, workflow/ShellCheck lint, action-pin auditing, changed-document
  links, and diff checks passed.
- Rebuilt the current runtime from warm layers in 7.3 seconds. Composer platform requirements
  passed, and a fresh container migrated a disposable MariaDB/InnoDB database, answered `/up`,
  served the themed admin login, and reported `1.0.1` from `/api/version`.
- Published verified commit `8a3f708` as annotated tag `v1.0.1` and the
  [GitHub Release](https://github.com/GigaionLLC/RD-API-Server/releases/tag/v1.0.1). Main CI run
  [`29627965974`](https://github.com/GigaionLLC/RD-API-Server/actions/runs/29627965974)
  completed in 7 minutes 11 seconds, including native AMD64 and ARM64 image jobs in 1 minute 55
  seconds and 2 minutes 31 seconds. The cache-warm tag run
  [`29628204395`](https://github.com/GigaionLLC/RD-API-Server/actions/runs/29628204395)
  completed in 5 minutes 49 seconds, with the native jobs finishing in 35 and 49 seconds.
- Both publication paths passed digest pull-back smoke tests and final provenance/platform checks.
  GHCR tags `1.0.1`, `1.0`, and `1` contain AMD64 and ARM64 runtime images plus their expected
  attestations at manifest digest
  `sha256:65fdd380ab101ef8fcf40e8281aa303257559f3da4008dfb00782138e71268e2`.

## 2026-07-17 - v1.0.1 native image publication graph (verified on GitHub)

- Consolidated quality gates and runtime publication into one exact-commit GitHub Actions graph.
  Public image jobs remain unreachable from pull requests and receive package-write permission
  only after the PHP, JavaScript, vendor-integrity, and browser jobs pass.
- Replaced the emulated combined build with concurrent native `linux/amd64` and `linux/arm64`
  jobs. Each pushes and smoke-tests an untagged digest; the final job validates both artifacts,
  assembles the manifest, retains provenance, and verifies every generated tag before success.
- Added architecture-scoped GitHub caches, main-owned GHCR cache fallbacks, stale-main and release
  tag guards, serialized final promotion, documentation-only push filtering, and exact SHA pins
  for the Node 24 artifact actions. The independent publisher was removed, so no path can publish
  a runtime tag before the exact source revision passes the main CI graph.
- **Workflow verification:** actionlint 1.7.12 passed the consolidated workflow, all `uses:`
  entries retain full commit pins, and GitHub main and tag runs passed native PHP/module/Apache
  smoke tests, digest pull-back checks, artifact handoff, provenance retention, and final-manifest
  verification. The release-tag run demonstrated cache-warm AMD64 and ARM64 jobs in 35 and 49
  seconds respectively.

## 2026-07-17 - v1.0.1 runtime image layering (verified locally)

- Replaced separate PHP CLI and Apache extension builds with one digest-pinned PHP-Apache base
  shared by Composer assembly and the final runtime. The final image retains the same production
  extension set and excludes Composer and the extension installer.
- Split locked Composer dependency installation from the application source copy, followed by an
  optimized script-free autoload dump and explicit production platform-requirement check.
- **Local AMD64 verification:** a cold extension/dependency build completed in 78.3 seconds; an
  unchanged warm rebuild completed in 0.95 seconds. PHP 8.5.8, required modules, Apache syntax,
  Composer platform requirements, and final-image build-tool exclusions passed.

## 2026-07-17 - v1.0.1 dark-default theme behavior (targeted verification passed)

- Changed the no-preference theme path on the sign-in, two-factor, and shared administration
  shells from operating-system detection to a stable dark default. Removed live OS theme
  following while preserving explicit saved light/dark selection and accessible toggle behavior.
- Made the Playwright light project seed a real persisted light preference so light-mode UI and
  accessibility coverage remain meaningful after dark became the default.
- Added browser coverage proving an OS-light first visit remains dark across authentication,
  later OS preference changes do not flip it, and a user-selected theme survives navigation and
  reload.
- **Targeted verification:** ESLint, 20-file vendor integrity, Blade compilation, Playwright test
  discovery, and 5 theme browser checks passed with 3 intentional project skips.

## 2026-07-17 - v1.0.0 first stable release (published)

- Centralized the source-controlled application version as `config('app.version')`, removed
  duplicated controller fallbacks, and asserted the exact public `/api/version` response. The
  version is deliberately not operator-configurable, so retained deployment environments cannot
  report a stale release after an image upgrade.
- Added the public changelog and complete v1.0.0 release notes, changed the README status from
  beta to stable, documented versioned image use with digest pinning, and replaced the stale padded-number
  release policy with standard Semantic Versioning and annotated `vMAJOR.MINOR.PATCH` tags.
- Expanded the 1Panel/OpenResty setup guide with local and routed-LAN proxy topologies, source-IP
  discovery, header verification, container recreation, and the distinction between interface
  binding and source-address firewalling.
- **Verified in Docker:** PHPUnit passed 538 tests / 3,051 assertions; Playwright passed 68 tests
  with 12 intentional screenshot-mode skips; Pint passed 275 files; PHPStan passed 177 files;
  ESLint, 20-file vendor integrity, strict Composer validation, Compose rendering, Bash syntax,
  local documentation links, and diff checks passed. A fresh runtime image built successfully
  and reported application version `1.0.0`.
- **Published from verified commit `026b841`:** GitHub CI run `29626539704` and main-image run
  `29626539712` passed before the annotated `v1.0.0` tag was pushed. Tag-image run `29626681147`
  then published `1.0.0`, `1.0`, and `1` for AMD64 and ARM64 at manifest digest
  `sha256:512c1fb8b40ff72cb71fe1a66c872198741f1ac6d08a4c0c0f00ee5877949705`.
- **Release:** <https://github.com/GigaionLLC/RD-API-Server/releases/tag/v1.0.0>

## 2026-07-17 - HTTPS reverse-proxy hardening and production recovery (resolved)

- Confirmed the public mixed-content outage is an inbound proxy-trust failure: the HTTPS admin
  request redirects to an HTTP login URL, and the login HTML emits HTTP stylesheets/scripts even
  though the same assets are reachable over HTTPS. This also prevents request-derived `Secure`
  cookies and leaves the application with the proxy address instead of the client address.
- Preserved explicit IP/CIDR proxy trust while reducing accepted forwarded input to
  `X-Forwarded-For` and `X-Forwarded-Proto`. Forwarded host, port, and path-prefix values are now
  ignored; hostile URL-poisoning and sanitized nonstandard-port cases have regression coverage.
- Added HTTPS asset, guest-redirect, secure-session/CSRF-cookie, untrusted-scheme, and hostile
  forwarded-header tests. The runtime image now warns when an HTTPS `APP_URL` has no valid parsed
  proxy allowlist, and production examples expose the secure-cookie setting without changing the
  local HTTP default.
- Added safe isolated-network, loopback, and firewall topology guidance plus a fail-closed
  `scripts/check-https-proxy.sh` edge probe. The probe checks the exact HTTPS redirect, insecure
  asset URLs, session/CSRF cookie attributes, and a 2xx CSS asset without printing cookies.
- **Verified in Docker:** the focused suite passed 10 tests / 48 assertions; the full suite passed
  538 tests / 3,051 assertions; Pint passed 275 files; PHPStan reported no errors; ESLint and the
  20-file vendor-integrity check passed; both Compose examples rendered; Bash syntax passed; and
  the runtime image built successfully. Empty and wildcard proxy trust produced the intended
  warning, while an exact IP did not.
- **Delivered 2026-07-17:** commits `52410f9` and `4c28f08` were pushed to `origin/main`.
  GitHub CI run `29623089296` passed JavaScript/vendor, PHP/Pint/PHPStan/PHPUnit/InnoDB, and
  Playwright jobs. Docker Publish run `29623089305` completed successfully for the published
  multi-architecture image.
- **Production resolved 2026-07-17:** the API container log identified the immediate 1Panel peer,
  the deployment added that exact address to `TRUSTED_PROXIES` plus
  `SESSION_SECURE_COOKIE=true`, and the container was recreated. The public edge checker now
  passes the HTTPS admin redirect, login asset URLs, secure session/CSRF cookies, and stylesheet
  reachability. The private deployment repository was updated to bind the backend listener to its
  intended LAN interface and documents the still-required source firewall rule; live firewall
  enforcement remains an operator verification item.

## 2026-07-15 - GitHub Actions Node 24 runtime migration (verified)

- Replaced every immutable `actions/checkout` and `actions/setup-node` reference in CI and image
  publishing with the official v7.0.0 commits. Both exact action manifests declare Node 24; the
  application's explicit Node 24.18.0 selection and npm cache configuration are unchanged.
- Kept all workflow triggers, permissions, jobs, and release behavior intact. Also replaced the
  readiness loop's unused counter with the shell-lint-safe placeholder without changing retries.
- Local actionlint 1.7.12, exact-pin audit, ESLint, 20-file vendor integrity, and diff checks
  passed. GitHub CI run `29470504915` passed PHP, JavaScript/vendor, and Playwright jobs, and
  Docker Publish run `29470504901` published both architectures successfully in 39m36s. Complete
  logs for both runs contain no Node 20 deprecation text.
- Cancelled obsolete older publish run `29470043683` so it could not finish after the newer build
  and overwrite the `latest` tag with stale content.

## 2026-07-15 - WebUI review and security hardening complete (verified)

- Completed the post-redesign functional, responsive, accessibility, authorization, hostile-input,
  secret-handling, outbound-request, dependency, and release-integrity review. The remediation
  preserves the server-rendered Blade + jQuery + Bootstrap architecture and the warm-mineral
  dark/light design system.
- Closed the reviewed privilege, XSS, command/PIN, webhook, destructive-permission, TOTP,
  recovery-code, email-verification, and supply-chain boundaries in independently revertible
  commits. No RustDesk client route, JSON key, or response shape changed.
- Browser QA also exposed identity races in address-book setup. A nullable personal marker plus a
  one-per-owner unique index now supplies durable personal-book identity, and a separate unique
  `(address_book_id, rustdesk_id)` index supplies durable per-book peer identity. Late-collision
  tests cover each established response mapping; they do not claim multi-transaction quota
  coverage, and the separate `max_peers` check remains outside this invariant.
- **Verified in Docker:** PHPUnit passed 532 tests / 3,018 assertions; Pint passed 275 files;
  PHPStan reported no errors; and the 80-case Playwright matrix passed 68 tests with 12 intentional
  screenshot-mode skips across desktop dark/light, tablet dark, and mobile dark. ESLint, the
  20-file checked-in vendor integrity check, Blade compilation, all four Compose renders, strict
  Composer validation, Composer audit, and npm audit also passed with no advisories.

## 2026-07-15 - Per-book peer identity invariant (verified)

- Added a named MariaDB unique index on `(address_book_id, rustdesk_id)`. Its read-only preflight
  rejects legacy duplicate pairs before DDL and reports a bounded list instead of guessing which
  peer credentials, tags, or metadata to delete. Exact index-definition checks make interrupted
  migrations and schema-name collisions fail closed; rollback drops only the index.
- Kept the existing friendly duplicate checks, then mapped a database-lost insert race back to
  each surface's established response: HTTP-200 RustDesk error JSON, API-v1 422, the admin peer
  modal/error bag with non-secret input, or a skipped CSV row. Winner confirmation reads from the
  writer so replication lag cannot misclassify the uniqueness exception.
- Wrapped legacy full-book replacement in a transaction and collapse duplicate payload IDs with
  update-or-create, while deployment and system preset writers already use the same race-safe
  primitive. No client route, key, success acknowledgement, or error shape changed. Focused Docker
  suites passed 58 tests / 278 assertions; targeted Pint and PHPStan checks were clean.

## 2026-07-15 - Personal address-book singleton invariant (verified)

- Replaced the default book's name-based identity with an explicit nullable `is_personal` marker.
  A named MariaDB CHECK permits only `NULL` for ordinary books or `1` for an owned personal book;
  a named unique index permits unlimited ordinary books while enforcing one personal book per
  owner. Eloquent's create-or-first retry now makes simultaneous first-use requests converge.
- The migration preserves every legacy collection and its peers/tags. For each owner without a
  marker, only the lowest-ID collation-equivalent `My address book` row is marked; other duplicate
  names remain ordinary books. Existence guards and marker preflights make interrupted MariaDB DDL
  safely retryable. Rollback removes only enforcement when the former name resolver would preserve
  identity; ambiguous names or a custom marked name make its read-only preflight fail before DDL.
- Personal client endpoints no longer mistake an ordinary same-named collection for the default,
  and the showcase seeder uses the same durable identity. No RustDesk path, JSON key, or response
  shape changed. Focused Docker suites passed 33 tests / 134 assertions; targeted Pint and PHPStan
  checks were clean.

## 2026-07-15 - Email-verification address invariant (verified)

- Required a valid address when admin user creation/editing selects email verification and
  prevented partial API v1 updates from clearing the address of an existing email-policy account.
  The CLI rejects an explicit empty address before any account mutation. Console forms now explain
  the conditional requirement.
- Made LDAP attribute synchronization validate the required address, fail closed, and roll back the
  complete refresh when a linked email-policy account receives a blank or malformed directory
  value; no stale destination, undeliverable replacement, or silent policy downgrade is accepted.
- Added a read-only, fail-before-DDL MariaDB preflight that reports up to 20 affected user IDs.
  Operators must explicitly repair the address or policy. A named CHECK uses byte-exact policy
  comparison and POSIX whitespace detection, and rollback removes only enforcement.
- No RustDesk client path, JSON key, or wire shape changed. Focused Docker suites passed 37 tests /
  285 assertions; targeted Pint/PHPStan, Blade compilation, and diff checks were clean. Complete
  quality-gate results are recorded in the final hardening wrap-up.

## 2026-07-15 - Canonical TOTP state and console self-service ownership (verified)

- Removed TOTP selection and factor-state writes from generic user creation/editing. Console
  account owners enroll and remove authenticator apps only through the protected personal flow;
  generic editors can still choose `off` or `email` for an inactive account, while an active
  factor is rendered read-only and preserved under a user-row lock.
- Required factor fields to be absent from generic requests and defensively strip them before
  persistence. Crafted empty strings, nulls, and empty arrays therefore cannot replace an
  encrypted seed, erase recovery codes, or turn an active factor into a partial state.
- Added a fail-before-write MariaDB migration that validates every encrypted seed using the
  current or configured previous application keys, then normalizes split historical rows by the
  strongest usable TOTP intent. Unusable and orphaned state is cleared; unknown policy becomes
  `off`; a named CHECK uses byte-exact policy comparisons so case-insensitive database collation
  cannot admit values the application interprets differently. It keeps active and inactive state
  structurally consistent; rollback removes only enforcement and keeps the repaired data.
- No table/column, client API, or RustDesk wire-contract change was introduced. Focused Docker
  suites passed 23 tests / 157 assertions; targeted Pint/PHPStan, Blade compilation, and diff
  checks were clean. Complete quality-gate results are recorded in the final hardening wrap-up.

## 2026-07-15 - Recent completed-sign-in boundary for 2FA management (verified)

- Added an encrypted five-minute management marker after the configured console sign-in flow
  completes. It is bound to the account, credential version, current password hash, regenerated
  browser-session ID, issue/expiry times, and a random nonce; malformed, replayed, future-dated,
  cross-account, changed-credential, expired, and missing markers fail closed. Session blocking
  serializes every competing management/challenge request so consumed state cannot be restored by
  a concurrent request snapshot.
- Applied the boundary to the entire enrollment lifecycle and removal. Pending setup state is now
  encrypted with its account, credential version, recent-auth nonce, and expiry, disappears from
  stale read-only sessions, and cannot overwrite a factor enabled by another request.
- Replaced the local-password-only removal path (which federated accounts could not satisfy) with
  a current authenticator or unused recovery code after a recent local, LDAP, or SSO sign-in. A
  factor just proved during local/LDAP application sign-in carries narrowly scoped assurance for
  that exact enrollment, allowing even the final recovery code to authorize removal; replacement
  invalidates that assurance and SSO still requires a factor code. Removal attempts are
  rate-limited, recovery consumption remains serialized, and successful setup/removal consumes
  the recent marker.
- Added a real cancel action and a sign-out/re-entry path that preserves the intended settings
  destination. Updated the UI to distinguish password-based sign-ins from SSO, whose MFA and
  reauthentication interaction policy remain the responsibility of the identity provider.
- Exposed `AUTH_TWO_FACTOR_MANAGEMENT_TIMEOUT` with a 300-second default and a server-enforced
  60-900 second range in the example and bundled Compose environments. No schema, `/api/*`, JSON
  key, or RustDesk client response change was introduced.
- **Verified in Docker:** focused two-factor, SSO, LDAP, and password-policy suites passed 50 tests
  / 534 assertions. Targeted Pint and PHPStan, Blade compilation, route discovery, Playwright test
  discovery, and diff checks were clean. The complete-suite rerun is recorded by the final
  hardening wrap-up after the separately revertible follow-on fixes.

## 2026-07-14 - MariaDB-only database boundary (verified)

- Standardized runtime, development, PHPUnit, CI, browser, and screenshot paths on
  MariaDB/InnoDB. `DB_CONNECTION=mariadb` is now the application contract; existing MariaDB
  installations using the former `mysql` connection name change only that setting after a backup
  and a clean read-only InnoDB table-engine audit.
- Removed the SQLite runtime/test compatibility target. Unsupported drivers are rejected before
  migrations instead of receiving a best-effort execution path.
- Added a cached-configuration and live-connection boundary inside Laravel as well as the
  container preflight. Stale unsupported connection definitions and database-backed cache,
  queue, or session selectors fail closed. The first query and every reconnect verify the exact
  schema, MariaDB server identity, InnoDB default, and InnoDB-only existing table set; recovery
  commands remain usable so operators can clear an obsolete cache.
- Isolated destructive verification from developer data: PHPUnit uses guarded service `test`
  with tmpfs-backed `test-db` and exact database `rustdesk_api_testing`; the full local Playwright
  matrix uses `e2e`, tmpfs-backed `e2e-db`, and `rustdesk_api_e2e`; screenshot capture uses
  `screenshots`, tmpfs-backed `screenshot-db`, and `rustdesk_api_screenshots`. Browser runners
  reject any other target before installing missing locked dependencies.
- Left `DB_HOST` unset in the example environment so bundled Compose selects its internal `db`
  service while preserving conventional `DB_HOST` / `DB_PORT` overrides for external MariaDB.
  Runtime TCP, mounted Unix-socket, connection-timeout, and CA-certificate settings share the
  same readiness and migration checks. URL-only database configuration is rejected in favor of
  explicit fields; external-only Compose topologies must replace the bundled `db` service and app
  dependency as well as selecting the external host.
- Required pre-upgrade audits to prove the live server is MariaDB, its default engine is InnoDB,
  and every existing base table uses InnoDB before the connection-name boundary is crossed.
- Documented the breaking boundary for existing SQLite installations. Conversion must be
  completed manually on the last compatible release before upgrading; the project does not ship
  an automated converter.
- **Verified in Docker:** runtime and toolchain images built; a fresh production-style runtime
  booted on MariaDB 11.8.8 with InnoDB and served `/api/version`; stale-cache recovery before key
  generation passed; and unsupported connection names, `DB_URL`, invalid timeout values, and a
  native Artisan target containing a MyISAM table all failed closed. PHPUnit passed 466 tests /
  2,464 assertions; Pint passed 262 files; PHPStan passed 172 files with no errors; Composer and
  production npm audits reported no advisories; JavaScript lint, 20-file vendor integrity, Blade
  compilation, shell syntax, and all Compose renders passed. The Playwright matrix passed 68
  tests with 12 intentional screenshot-mode skips, and the isolated screenshot workflow passed
  its desktop-dark capture test against 14 devices, 5 users, and 63 connection records.

## 2026-07-14 - Generic OIDC outbound boundary (verified)

- Added an OIDC-specific destination guard for issuer discovery and discovered authorization,
  token, and userinfo endpoints. Generic OIDC now requires HTTPS and public DNS, rejects mixed
  public/private answers, validates the discovery document's issuer, and supports intentional
  public custom ports through `RUSTDESK_OIDC_ALLOWED_PORTS`.
- Discovery, token, and userinfo requests disable redirects and inherited proxies, open fresh
  connections, and pin the address validated immediately before each request. Token and
  userinfo endpoints are re-resolved after discovery so DNS rebinding cannot redirect an
  authorization code, client secret, or bearer token to an internal service.
- Public cross-host provider topologies remain supported. Existing device-login PKCE and admin
  SSO behavior are unchanged, and authorization endpoints with an existing query string now
  receive OAuth parameters correctly.
- **Verified in Docker:** focused OIDC, PKCE, and admin-SSO coverage passed 47 tests / 117
  assertions; the full Pint and PHPStan gates passed with no findings.

## 2026-07-13 - Full admin WebUI modernization (verified)

- Reworked the full admin and authentication surface into one responsive design system using
  server-rendered Blade, jQuery, Bootstrap 5, Remix Icon, and original `rd-*` CSS. No SPA
  framework or API/wire-contract change was introduced.
- Replaced the generic blue-dark dashboard palette with a dual-theme warm-mineral system:
  charcoal/olive dark surfaces, warm paper light surfaces, copper primary actions, and
  sea-glass/moss/ochre/fired-clay semantic accents. Theme choice follows a saved preference or
  the operating-system preference and is applied before first paint.
- Rebuilt the shared application shell with permission-aware grouped navigation, a responsive
  off-canvas sidebar, backdrop and Escape handling, a skip link, consistent page headers,
  cards, toolbars, table scrollers, forms, pagination, empty states, and themed Bootstrap
  overlays.
- Migrated list, form, authentication, dashboard, device, strategy-editor, address-book, and
  client-configuration views away from local style blocks and one-off visual patterns. Wide
  data remains reachable inside local table scrollers without introducing page-level
  horizontal scrolling.
- Expanded the shared jQuery behavior with accessible dismissible/pausable toasts, a
  Bootstrap confirmation dialog (`RD.confirm()` / `data-confirm`), a keyboard-operable
  searchable combobox, theme-aware charts, responsive shell state, and clipboard feedback.
- Pinned Bootstrap, jQuery, Remix Icon, ApexCharts, and axe Playwright integration through npm.
  `npm run build:vendor` copies runtime files into `public/assets/vendor/`; the UI has no
  runtime CDN dependency, and ApexCharts is loaded only by the dashboard.
- Expanded Playwright to four projects: desktop dark, desktop light, tablet dark with touch,
  and mobile dark with touch/mobile behavior. GUI coverage now includes theme persistence,
  responsive overflow, strategy keyboard tabs, bulk device actions, and modal dismissal;
  axe scans login plus representative authenticated pages in both desktop themes.
- Screenshot capture is opt-in through `CAPTURE_SCREENSHOTS=1`, keeping normal quality-gate
  runs from overwriting the checked-in gallery.
- **Verified in Docker:** the Laravel suite completed 557 assertions without a failure (the
  disposable container reports warnings where tests intentionally inspect a missing local
  `.env`); Pint passed 196 files; PHPStan reported zero errors; ESLint, JavaScript syntax, and
  `npm run build:vendor` passed; Blade view caching passed. The final Playwright matrix passed
  46 tests with 6 intentional screenshot-capture skips across desktop dark/light, tablet dark,
  and mobile dark, and an additional 320px flagship reflow check passed. The guarded 13-page
  desktop-dark screenshot gallery was regenerated and visually reviewed.
- The local runtime vendor set is six pinned files totaling 1,258,545 bytes. ApexCharts remains
  dashboard-only and no admin page depends on a public CDN. A meaningful LCP/CLS baseline was
  deliberately deferred because the Windows bind-mounted development server is not a stable
  performance environment.

## 2026-06-18 - Admin shell renders (first visible milestone)

- Built the initial dark dashboard frontend: `public/assets/css/theme-dark.css`,
  `public/assets/js/app.js` (jQuery live-save state machine, toasts, AJAX+bearer, ApexCharts
  wrapper), Blade `layouts/admin` + `admin/partials/{sidebar,navbar}` + `admin/dashboard` +
  `admin/login`; routes in `routes/web.php`.
- **Verified in Docker:** `php artisan serve` -> `/admin/login` and `/admin` both HTTP 200;
  all compiled Blade views lint-clean (`php -l`); Playwright screenshots captured to
  `docs/modernization/_screens/`.
- Caught and fixed a Blade gotcha: inline array literals inside `@json()` break the directive
  argument parser - defaults must be computed in an `@php` block.
- Client research agents delivered: `10-client-config-keys.md` (161 option keys) and
  `11-client-feature-opportunities.md` (12 ranked opportunities).

## 2026-06-18 - Foundation

- Decisions locked: PHP backend rewrite; HTML/jQuery/CSS (Blade, no Vue) dark dashboard; full
  English (including identifiers); Docker build/test with Playwright and linters.
- Added `docker/Dockerfile.toolchain` (PHP 8.5 + Composer + Node 20 + Playwright + linters'
  system dependencies) and `docker/compose.toolchain.yml` (app + MariaDB + Mailpit).
- Built the toolchain image (`rustdesk-api-php-toolchain`).
- Master plan: [07-rewrite-plan-php.md](07-rewrite-plan-php.md).

> Convention: each entry notes the command(s) used to verify build, lint, tests, and E2E so a
> reader can reproduce them. "Verified" means the checks ran green in the toolchain image.
