# 📝 Agent Changelog

All changes made by AI agents are tracked chronologically below (newest first).
Format defined in [AGENT.md](../../AGENT.md) → Mandatory wrap-up protocol.

## [2026-12-31 19:50] - Follow-up: modal backdrop drag and chained confirmation safety
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `public/assets/js/app.js` (backdrop dismissal remembers the mousedown and only closes when mousedown and click both land on the `.modal` content box, excluding scrollbars, and respects `static`/`false` from the Bootstrap instance config; confirmation accept marks confirmed and starts closing before resolving so a chained confirmation opened from `.done` is not closed by the previous request)
- `e2e/dialog-race.spec.ts` (real-mouse tests: drag inside modal to backdrop keeps it open and preserves input, press/release on backdrop closes settled and opening modals, drag on confirmation stays unresolved, instance-configured static backdrop respected, chained confirmation stays open and resolves by its own button)
- `CHANGELOG.md`
- `Wiki/core/06-design-system.md`
**Database/API Changes:** None
**Summary:** Addresses review regressions on PR #140: a text selection drag from inside a modal to the backdrop no longer dismisses it, instance-level static backdrops are honoured, and a confirmation opened synchronously from an accept callback stays open for its own answer.

## [2026-12-31 19:46] - Make CBOR DoS timing regression test robust
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `tests/Feature/PasskeyCborDosTest.php` (~160 kB nested-key document, 1.0 s bound)
**Database/API Changes:** None
**Summary:** Enlarges the GHSA-g5f9-xc77-6mhq timing payload from ~14 kB to ~160 kB so cbor-php 3.5.1 takes 4.31 s (registration) and 4.82 s (known credential sign-in), over 3x the 1.0 s bound, while 3.5.2 takes 0.046 s / 0.028 s (well under 0.1 s) and stays under the 512 MB test memory limit.

## [2026-12-31 19:18] - Fix confirmation dialogs dismissed or accepted while opening
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `public/assets/js/app.js` (shared transition-safe `closeModal`/`showModal` helpers; Escape, `data-bs-dismiss` clicks, backdrop and confirm accept use them; persistent confirmation dialog handlers with owner/pending request state and tokenised one-shot transition handlers)
- `resources/views/admin/devices/index.blade.php` (bulk delete modal uses `RD.showModal`/`RD.closeModal`)
- `e2e/dialog-race.spec.ts` (new deterministic race tests: early Cancel/X, early accept, cancel-never-true, nested opening parent, stale handler reuse, request while closing, other `data-bs-dismiss` modal)
- `CHANGELOG.md`
**Database/API Changes:** None (browser interaction fix only)
**Summary:** Bootstrap 5.3 Modal.hide()/show() return early while transitioning, so clicks during the opening animation left confirmation dialogs stuck or allowed a cancelled dialog to resolve true; one shared event-driven close/show path now queues the action for `shown`/`hidden`, tokenises requests so stale handlers cannot affect a later dialog, settles early cancel once as false, and keeps focus restore, type-to-confirm, reduced-motion and Escape behaviour; all new race tests failed on main and pass with the fix.

## [2026-12-31 02:25] - Upgrade web-auth/webauthn-lib to 6.0.1
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `composer.json`, `composer.lock` (web-auth/webauthn-lib 5.4.4 -> 6.0.1; 6.0.1 has no source change in the split library package)
- `app/Services/PasskeyService.php` (RP entity takes RP ID only; fail closed when allowed origins is empty), `config/webauthn.php` (remove rp_name)
- `tests/Feature/AdminPasskeyTest.php` (wrong origin/RP ID, expired challenges, three signature cases, backwards counter, empty allowed origins), `tests/Feature/PasskeyLegacyCompatibilityTest.php` (new), `tests/Fixtures/SoftwareAuthenticator.php`, `tests/Fixtures/webauthn/` (fixtures from 5.4.4 and 5.3.19)
- `CHANGELOG.md`
**Database/API Changes:** None (no schema or stored format change)
**Summary:** Upgrades passkey verification to web-auth/webauthn-lib 6.0.1 (no source change in the split library package from 6.0.0); existing 5.4.4 and 5.3.19 passkeys keep signing in and rollback was verified with both old validators; drops the removed RP name and fails closed on an empty origin allowlist.

## [2026-12-31 19:12] - Fix CBOR denial-of-service advisory (cbor-php 3.5.2)
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `composer.lock` (spomky-labs/cbor-php 3.5.1 -> 3.5.2 only)
- `tests/Feature/PasskeyCborDosTest.php` (new: nested-key maps in registration and known-credential sign-in refused quickly; unknown credential id refused before CBOR decoding)
- `Wiki/core/15-security.md`, `CHANGELOG.md`
**Database/API Changes:** None
**Summary:** Upgrades spomky-labs/cbor-php to 3.5.2 for GHSA-g5f9-xc77-6mhq (denial of service only; signed-in registration or a known registered credential id required), with timing regression tests (0.44-0.48 s before, 0.01-0.03 s after).

## [2026-12-31 02:15] - Fix Permissions-Policy blocking passkey prompts
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Http/Middleware/SecurityHeaders.php` (allow `publickey-credentials-get`/`publickey-credentials-create` for self; keep other denials), `tests/Feature/SecurityHeadersTest.php`
- `e2e/passkey.spec.ts` (new Playwright virtual-authenticator coverage for passwordless, confirm-it-is-you and second-factor passkey prompts), `docker/compose.toolchain.yml`, `docker/e2e.sh`, `playwright.config.ts`, `.github/workflows/ci.yml` (E2E uses localhost:8088 because Chromium refuses an IP RP ID)
- `Wiki/core/15-security.md`, `CHANGELOG.md`
**Database/API Changes:** None (response header only)
**Summary:** Removes the `publickey-credentials-get=()` denial that made Chromium refuse passkey sign-in, second-factor and confirmation prompts since 1.10.0 (registration still worked because `publickey-credentials-create` was never listed and kept its `self` default; `create=(self)` now states it explicitly), while keeping WebAuthn same-origin only; proven by the E2E spec failing on main and passing with the fix.

## [2026-12-31 02:08] - Upgrade PHPUnit to 13
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `composer.json`, `composer.lock` (phpunit/phpunit ^13.5.7 / 13.5.7; transitive sebastian/* and nunomaduro/collision 8.10.0)
- `CHANGELOG.md`
**Database/API Changes:** None
**Summary:** Upgrades the test runner from PHPUnit 12.5.52 to 13.5.7 with no test changes; 1553 passed, 7 skipped and 12118 assertions before and after.

## [2026-12-31 01:55] - ApexCharts 4.7.0 (last MIT release) after licence gate
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `package.json`, `package-lock.json` (apexcharts 3.54.1 -> 4.7.0, MIT)
- `scripts/copy-admin-vendor.mjs` (ApexCharts copied as raw bytes; bundled dependency licences now the 4.x `@svgdotjs/*` packages)
- `public/assets/vendor/apexcharts/apexcharts.min.js`, `public/assets/vendor/THIRD_PARTY_NOTICES.txt`, `public/assets/vendor/licenses/svg-*.txt` (regenerated; apexcharts.min.js byte-identical to npm dist, sha256 `c46de876c375aab3fbc23d82418f7d77251403335808983d2b832d4a38481948`; removed unused svg-easing/svg-pathmorphing notices)
- `Wiki/core/06-design-system.md` (licence-gate pin note), `e2e/interactions.spec.ts` (dashboard chart render + theme-toggle test)
**Database/API Changes:** None
**Summary:** Latest ApexCharts 8.10.2 (and every 5.x+ release) fails the public-repo licence gate (dual licence with $2M revenue/budget cap, paid commercial/OEM terms and redistribution limits), so this stays on the newest permissively licensed release, 4.7.0 (MIT, 3.54.1 -> 4.7.0); no OSV advisories affect 4.7.0 (CVE-2021-23327 affects only <3.24.0); OSS alternatives noted: Apache ECharts (Apache-2.0), Chart.js (MIT).

## [2026-12-31 01:50] - jQuery 4.1.0 with revalidation cache policy
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `package.json`, `package-lock.json` (jquery 3.8.0 -> 4.1.0, MIT)
- `public/assets/js/app.js` (`$.isArray` -> `Array.isArray`, `$.trim` -> `String.prototype.trim`; the only removed jQuery 4 APIs in our code)
- `scripts/copy-admin-vendor.mjs` (jQuery copied as raw bytes so the vendor check enforces byte-for-byte npm equality)
- `public/assets/vendor/jquery/jquery.min.js`, `public/assets/vendor/THIRD_PARTY_NOTICES.txt` (generated; byte-identical to npm dist, sha256 `86346f3e414b3b52466453171abcdda46e9396c1c3ca3a783d07aa2d645c3339`)
- `docker/nginx.conf.template` (`/assets/` sends `Cache-Control: no-cache` with ETag/Last-Modified exact revalidation; URLs stay unhashed because existing PHP feature tests pin the exact login-page asset URLs)
- `Wiki/core/06-design-system.md`, `docs/modernization/07-rewrite-plan-php.md` (cache revalidation policy, jQuery 4 stack line)
- `e2e/interactions.spec.ts` (new interactive-path tests and console-error crawl of every admin page)
**Database/API Changes:** None
**Summary:** Upgrades the full jQuery build from 3.8.0 to 4.1.0 after auditing removed APIs (only `$.isArray`/`$.trim` in app.js; Bootstrap 5.3.9 has no jQuery dependency or version check), replaces them, serves a byte-identical npm jQuery and makes browsers revalidate `/assets/` (no stale cached file after an upgrade) without changing the URLs pinned by PHP tests, and confirms via a scratch-copy jQuery Migrate 4 run that the UI raises no JQMIGRATE warnings (migrate is not shipped).

## [2026-12-31 01:45] - ESLint 10 with current companion packages
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `package.json`, `package-lock.json` (eslint ^9.0.0 -> ^10.17.0, @eslint/js ^9.39.5 -> ^10.0.1, globals ^15.0.0 -> ^17.15.1)
- `public/assets/js/app.js` (two `no-useless-assignment` initialisers removed for the newly enabled recommended rule; no behavior change)
**Database/API Changes:** None
**Summary:** Moves the JS linter to ESLint 10.17.0 and its companion packages; `eslint --print-config` before/after shows no rule removed or relaxed, three new `eslint:recommended` rules (`no-unassigned-vars`, `no-useless-assignment`, `preserve-caught-error`) and stricter `no-shadow-restricted-names` defaults; `npm run lint:js`, `npm run check:vendor` and `npm ci` pass.

## [2026-12-30 21:15] - PHP 8.6.1 upgrade with dependency and security refresh
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `composer.json`, `composer.lock`, `package.json`, `package-lock.json`, `scripts/audit-baseline.json` (PHP ^8.6/platform 8.6.1, web-auth 5.4.4, Playwright 1.66.1/Vite 8.4.6, full lock refresh; audit 56 -> 0)
- `docker/Dockerfile.runtime`, `docker/Dockerfile.toolchain`, `docker/compose.toolchain.yml`, `docker-compose.yml`, `docker-compose.dev.yml`, `docker/compose.performance.yml`, `examples/full-stack.docker-compose.yml`, `scripts/ci-runtime-smoke.sh`, `.github/workflows/ci.yml`, `docker/README.md` (PHP 8.6.1, Composer 2.11.4, Node 24.24.0, Mailpit 1.35.1, current MariaDB 11.8.10 index, setup-php 2.41.0, PHP 8.6 runtime check and pin docs)
- `README.md`, `QUICKSTART.md`, `AGENT.md`, `AGENTS.md`, `CLAUDE.md`, `docs/DEVELOPMENT.md`, `docs/modernization/{01-architecture-and-current-state,07-rewrite-plan-php,README}.md` (PHP 8.6 stack lines)
- `database/migrations/2026_07_25_100001_add_protected_admin_to_users_table.php` (skip fresh-install warning when no users exist)
- `CHANGELOG.md`, `DevOps/backlog/php-8.6-upgrade.md`, `DevOps/backlog/backlog-index.md`
**Database/API Changes:** None (no schema or client wire-contract change)
**Summary:** Moves the project to PHP 8.6.1 with all pending dependency and security updates, fixes the red Composer-audit CI gate (stale lock/audit baseline), and verifies all gates, the production image smoke test and the upgrade from published 1.10.0.

## [2026-12-14 03:40] - Policy editor: custom-built-client and on-device tabs
**Agent:** rustdesk-api (Claude Opus 5.5)
**Files Modified:**
- `app/Support/StrategyEditorTabs.php` (new: regroups the configured tabs by catalog route; `isInert()`)
- `app/Http/Controllers/Admin/StrategyController.php` (`edit` uses the arranged tabs; new `exportCustomClient`), `routes/web.php` (`admin.strategies.custom-client-export`, `strategies.view`)
- `app/Services/StrategyService.php` (push leaves out inert keys), `app/Http/Controllers/Admin/ClientConfigController.php` (`?include[]=` key pre-selection)
- `resources/views/admin/strategies/edit.blade.php` (tab banners, export + builder hand-offs, per-control inert lines and the misleading lock-down tip removed)
- Tests: `tests/Feature/StrategyInertTabsTest.php` (new), `StrategyCatalogTest` updated; docs `docs/modernization/18-client-option-apply-routes.md` §4
**Database/API Changes:** None (push payload omits keys no client applied)
**Summary:** The 35 controls a push cannot reach moved to "Custom-built client" and "Set on the device" tabs with export / builder hand-offs, and are no longer pushed.

## [2026-12-14 00:35] - Online status from hbbs, and an end-to-end relay check (beta.7 lane hbbs)
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Support/Rendezvous/` (new: `FrameCodec`, `RendezvousMessage`, `RendezvousConnection`, `Connector`, `TcpConnector`, `Endpoint`, `HbbsPresence`, `RelayPairing`)
- `app/Services/DeviceOnlineStatus.php` (heartbeat + hbbs presence, source), `app/Services/RelayProbeService.php` (new)
- `app/Http/Controllers/Admin/DeviceController.php`, `app/Http/Controllers/Admin/WebClientController.php`, `app/Providers/AppServiceProvider.php`, `routes/web.php`, `config/rustdesk.php`, `.env.example`
- `resources/views/admin/devices/index.blade.php`, `resources/views/admin/web_client/diagnostics.blade.php`
- `tests/Unit/{RendezvousProtocolTest,HbbsPresenceTest,RelayPairingTest}.php`, `tests/Feature/{RelayProbeTest,DevicePresenceTest}.php`, `tests/Support/` (recorded-frame connector + fake hbbs/hbbr servers)
- `docs/modernization/{04-gap-analysis,05-roadmap-and-implementation,09-port-status}.md`, `docs/web-client-deployment.md`
**Database/API Changes:** None. No migration; no client-facing route or JSON key changed. New admin POST route `admin.web-client.diagnostics.relay-probe`; new env `RUSTDESK_HBBS_PRESENCE*` (off by default) and `RUSTDESK_RELAY_PROBE_*`.
**Summary:** Device status can now be corroborated by the rendezvous server's own peer map (`OnlineRequest`/`OnlineResponse`, chunked, 30 s cache, ≤1 s budget, silent heartbeat fallback) with the source shown per row; the diagnostics page can prove a relay actually relays by pairing two connections through hbbr; and the docs that claimed hbbs/hbbr server commands were implemented now say they are not, and why.

## [2026-12-13 19:55] - Retire the encrypted notes vault
**Agent:** rustdesk-api (Claude Opus 5.5)
**Files Modified:**
- Removed `DevOps/vault/` (README + `vault.enc`) and `scripts/vault.mjs`; notes moved to the maintainers' private knowledge base
- `AGENT.md` §5 now says private notes never live in this public repo; vault rows removed from the task lookup, wrap-up and build sections; `CLAUDE.md` row removed
- `.gitignore` ignores `/DevOps/vault/` so a decrypted leftover in an old clone cannot be committed
- `DevOps/plans/web-client-implementation.md` references updated; `CHANGELOG.md` Unreleased → Removed
**Database/API Changes:** None
**Summary:** The public repository no longer carries private notes in any form (the old ciphertext stays in history).
## [2026-12-13 20:10] - Sign-in attempt log, integration secrets at rest, retention (beta.6 lane sec1)
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Services/LoginAttemptRecorder.php` (new), `app/Models/LoginLog.php`, `app/Http/Controllers/Admin/{Auth,TwoFactor,Audit}Controller.php`, `app/Http/Controllers/Api/LoginController.php`, `resources/views/admin/audit/logins.blade.php`, `database/migrations/2026_12_13_210001_add_attempt_details_to_login_logs_table.php`
- `app/Models/{OauthProvider,Webhook}.php`, `app/Http/Controllers/Admin/WebhookController.php`, `database/migrations/2026_12_13_210002_encrypt_oauth_and_webhook_secrets.php`
- `app/Console/Commands/PruneAudit.php`, `app/Console/Commands/PruneExpiredRecords.php` (new), `routes/console.php`, `config/rustdesk.php`
- Tests: `tests/Feature/{LoginAttemptLog,IntegrationSecretEncryption,IntegrationSecretMigration,PruneExpiredRecords}Test.php` (new), `tests/Feature/AuditPruneTest.php`
- Docs: `.env.example`, `QUICKSTART.md` (§4 key backup + retention default change, §5 retention settings), `Wiki/core/15-security.md`
**Database/API Changes:** `login_logs` gains `status`, `method`, `username`, `failure_reason`, `user_agent` (+ indexes). `oauth_providers.client_secret` and `webhooks.secret` become TEXT holding APP_KEY ciphertext (existing rows encrypted in place). `RUSTDESK_AUDIT_RETENTION_DAYS` default 0 -> 180; new `RUSTDESK_CONSOLE_AUDIT_RETENTION_DAYS` (365), `RUSTDESK_MAIL_LOG_RETENTION_DAYS` (90), `RUSTDESK_EXPIRED_RECORD_GRACE_DAYS` (7); new scheduled `rd:prune-expired`. Webhook update: blank secret now keeps the stored value (`clear_secret=1` removes it). No client-API wire change.
**Summary:** Every console and client sign-in attempt is now recorded with result, method and reason; OAuth client secrets and webhook secrets are encrypted at rest; and audit, console-audit, mail-log and dead-credential data now expire on finite, configurable windows without ever deleting an open session's audit row.
## [2026-12-13 20:15] - Request hardening: replay-proof webhooks, lockout abuse, 2FA budget, device ceilings, probes
**Agent:** rustdesk-api (Mistral Vibe lane sub-agent)
**Files Modified:**
- `app/Services/WebhookService.php` (generic deliveries with a secret now send `X-RD-Timestamp` and `X-RD-Signature: sha256=HMAC(secret, "<ts>.<body>")`; the body-only `X-RustDesk-Signature` is still sent and deprecated), `resources/views/admin/webhooks/index.blade.php` (help text), `docs/webhooks.md` (new: 5-minute window, constant-time compare, PHP + Python verify examples), `docs/api/README.md`
- `app/Support/LoginThrottle.php` (`networkBucket()` IPv4 /24 + IPv6 /64, `rememberSuccessfulSignIn()` in the cache under hashed keys, `accountLocked($name, $ip)` exempts a network the account fully signed in from within `RUSTDESK_LOGIN_TRUSTED_NETWORK_DAYS`), `app/Http/Controllers/Api/LoginController.php`, `app/Http/Controllers/Admin/AuthController.php`, `app/Http/Controllers/Admin/TwoFactorController.php` (record only after every factor)
- `app/Support/SecondFactorBudget.php` (new: one per-user `RateLimiter::hit` counted before the code is checked, cleared on success), `app/Services/TwoFactorService.php`, `app/Http/Controllers/Admin/TwoFactorController.php`, `app/Http/Controllers/Api/LoginController.php`
- `app/Providers/AppServiceProvider.php` (`device-api` and `audit-api` per-source limiters; 429 + `Retry-After`), `routes/api.php` (heartbeat/sysinfo/sysinfo_ver/deploy/cli and `/api/audit/*`), `config/rustdesk.php`, `.env.example`
- `app/Http/Middleware/SecurityHeaders.php` (`Cross-Origin-Opener-Policy`, `Permissions-Policy`, keeping fullscreen/autoplay/clipboard for the viewer), `app/Http/Controllers/HealthController.php` (new: `GET /healthz`, `select 1`, 200/503, no detail), `routes/web.php`, `docker/healthcheck.php` (new), `docker/Dockerfile.runtime` (`HEALTHCHECK`), `scripts/ci-runtime-smoke.sh` (asserts `/healthz`)
- `scripts/dependency-audit.php` + `scripts/audit-baseline.json` (new: `composer audit` gate with a reviewed baseline), `.github/workflows/ci.yml` (that gate plus `npm audit --omit=dev --audit-level=high`)
- Tests: `tests/Feature/WebhookTest.php`, `tests/Feature/LoginAbuseResistanceTest.php` (new), `tests/Feature/DeviceApiRateLimitTest.php` (new), `tests/Feature/SecurityHeadersTest.php`, `tests/Feature/HealthEndpointTest.php` (new)
- Docs: `Wiki/core/15-security.md`, `docker/README.md` (container health + audit gates), `QUICKSTART.md`
**Database/API Changes:** No schema change. New response headers (`Cross-Origin-Opener-Policy`, `Permissions-Policy`) and `GET /healthz`. New webhook request headers `X-RD-Timestamp`/`X-RD-Signature` alongside the deprecated body-only one. `429` + `Retry-After` on the unauthenticated device and audit routes past their per-source ceilings; TOTP/recovery verification now counts attempts before checking the code and answers `429` when the per-user budget is spent.
**Summary:** Six hardening items from the beta.6 request review: webhook signatures now cover a timestamp so a delivery cannot be replayed, a stranger can no longer lock an administrator out of their usual network, parallel 2FA guesses cannot exceed one shared budget, the unauthenticated client routes have a generous per-source flood ceiling instead of none, the console sends COOP/Permissions-Policy, `/healthz` plus the image `HEALTHCHECK` report real database readiness, and CI fails on a new advisory in either ecosystem.
## [2026-12-13 20:20] - Strategy push clears stale keys and versions by content; strategy secrets at rest; encoded installer name
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Services/StrategyService.php` (`heartbeatPayloadFor(Device, ?Strategy, int)` sends `""` for every key an earlier push set that the effective strategy no longer sets, also when no strategy applies — never for a deny-listed key; `pushVersion()` is the first 52 bits of a SHA-256 over the sorted `config_options` + `extra`, so same-second saves and strategy switches still push; legacy devices seed their managed-key list from the strategy whose save time the client still reports)
- `app/Models/Device.php` (+`strategy_managed_keys` cast), `database/migrations/2026_12_13_300001_add_strategy_managed_keys_to_devices_table.php` (new, nullable column)
- `app/Models/Strategy.php` (`options` → `encrypted:array`), `database/migrations/2026_12_13_300002_encrypt_strategy_options.php` (new: LONGTEXT column, idempotent plaintext → ciphertext rewrite, reversible `down()`), `tests/Performance/seed.php` (writes the fixture ciphertext, pins the fixture's push version)
- `app/Http/Controllers/Admin/StrategyController.php` (a sensitive option renders empty and an empty submission keeps the stored value unless `clear_secret[]` names it; the "added as a built-in control" notice says "a value" instead of echoing a credential), `app/Support/StrategyOptionCatalog.php` (`isSensitive()`), `resources/views/admin/strategies/edit.blade.php` (password field, "Stored — leave blank to keep", "Clear the stored value"), `config/client_options.php` (`ice-servers` is sensitive — TURN credentials)
- `app/Services/ClientConfigService.php` (`installerFilename()` emits `rustdesk-licensed-<reversed base64url json>.exe`, carrying host/relay/api/key; `installerFilenameProblems()` only refuses a missing ID server or a name over 255 characters; `configString()`/`qrPayload()` unchanged byte for byte), `app/Http/Controllers/Admin/ClientConfigController.php`, `resources/views/admin/client_config/index.blade.php` (what the name carries)
- Tests: `tests/Feature/HeartbeatStrategyTest.php` (switch, lost push, removed assignment, key back to Default, two saves in one second, upgrade seeding, version stability), `tests/Feature/StrategyOptionsEncryptionMigrationTest.php` (new), `tests/Feature/StrategySecretOptionsTest.php` (new), `tests/Feature/ClientConfigTest.php` (encoded-name round trip incl. the client's own fixture, `(1)`/`(1) (2)` suffixes, 250 generated configs against the parser's traps, the full client parse on both branches), `tests/Feature/DefaultStrategyAndBulkAllTest.php`
- `docs/modernization/02-client-api-contract.md` §1 "Clearing and versioning", `docs/modernization/11-client-feature-opportunities.md` §6, `docs/modernization/08-build-log.md`, `Wiki/core/15-security.md`, `QUICKSTART.md` §3
**Database/API Changes:** `devices.strategy_managed_keys` (nullable json, additive); `strategies.options` becomes encrypted LONGTEXT (data migrated in place, reversible; a database copy without `APP_KEY` no longer exposes proxy/TURN/2FA credentials). Wire changes: heartbeat `modified_at` is a content version instead of a save time, and the strategy push may now carry `""` values to clear keys. No route added or removed.
**Summary:** A device moved off a strategy is now actually cleared instead of keeping the old policy values, the push version changes on every real content change instead of once per second, strategy credentials are encrypted at rest and never echoed back by the editor, and the renamed Windows installer carries the API server and any base64 key by using the client's encoded file-name format.
## [2026-12-13 21:25] - Wording, empty states, confirmations and the messages people read
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Support/RustDeskTerms.php` (new: the six words a deployment is configured with — ID server, relay server, public key, API server, device policy, address book — one plain sentence each), `resources/views/admin/partials/glossary.blade.php` (new: the card that renders them), included at the foot of `setup/index.blade.php` and `client_config/index.blade.php`
- `app/Support/LoginFailureMessage.php` (new: turns the sign-in error the controller put in the session into a headline, one sentence of what happened and one of what to do next; the framework's own "field is required" messages are told apart and left inline; every account-specific reason — disabled, unverified, SSO-only, not an administrator — collapses into the same generic sentence so the page cannot be used to learn which accounts exist), `resources/views/admin/login.blade.php` (the callout uses it and the raw reason is no longer rendered next to the fields), `resources/views/admin/two_factor/challenge.blade.php` (recovery-code next step under a failed verification)
- `app/Services/AlarmService.php` (the alarm mail now fills `{$ip}`, and says "an unknown address" rather than printing nothing when the alarm carries none), `app/Services/MailService.php` (`renderSubject()` + `withBaseVars()`: every subject can use `{$app}`/`{$app_url}`, substituted values lose CR/LF so a display name cannot inject a header), `database/seeders/MailTemplateSeeder.php` (server name in all four subjects, who invited them, the requesting IP on the security and reset mails, what happens after a reset, all still idempotent)
- Delete handlers made to perform what their dialog promises: `UserController` (new `deleteAccounts()` used by single and bulk delete — revoke tokens, drop verify codes, deploy tokens and user assignments, unassign devices, then delete), `DeviceGroupController` (ungroup devices, drop device-group access and group assignments), `GroupController` (ungroup members, drop access grants in both directions), `StrategyController` (release devices onto the inherited policy), `DeviceController` (drop the device's own assignment), each in a transaction
- `resources/views/admin/{users,groups,device_groups,strategies,devices,address_books,api_keys,webhooks,deploy_tokens,oauth_providers,admin_roles,sso_role_mappings,alarms,recordings,sessions}/index.blade.php`, `deploy_tokens/pending.blade.php` (every delete names the object, lists the verified side effects through `data-confirm-effects`, and the irreversible ones require typing the name or `DELETE` through `data-confirm-require`), `users/index.blade.php` + `UserController` (device count per row), `strategies/index.blade.php` + `StrategyController` (devices-on-this-policy column and a proper empty state)
- Wording pass on the intro sentence of the remaining admin pages (`dashboard`, `audit/*`, `console_audit`, `ldap`, `devices/edit`, `strategies/create|edit`, `admin_roles`, `client_config`, `api_keys`, `setup`)
- `tests/Feature/AdminDeleteCascadeTest.php` (new, 7 tests: what each delete really removes and what the flash message says), `tests/Feature/AdminWordingTest.php` (new, 12 tests: generic sign-in failure, no account-existence leak, throttle and SSO next steps, no provider error text, the glossary, the seeded subjects, CRLF in a subject, the alarm IP)
- `docs/admin-navigation.md` (new "Page text" and "Confirmations" sections)
**Database/API Changes:** None. No route, schema, wire or stored-value change: the delete handlers clean up columns that never had a foreign key, and the mail templates are seed data that is rewritten in place on the next seed.
**Summary:** Each page now says in one sentence what it shows, the empty state says how to get rows into it and differs from "your filters matched nothing", every delete dialog names what it removes and the handler actually removes it, and the sign-in page gives a next step without telling anyone which usernames exist.

## [2026-12-13 20:45] - Devices list: filters in the URL, the policy in force, a count on approval
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Http/Controllers/Admin/DeviceController.php` (owner/group/OS/version/last-seen filters, every one validated server-side and reflected in the query string; OS and version are whitelisted against the values the toolbar can actually offer, so a hand-written URL cannot filter by something invisible)
- `app/Support/DevicePolicyOrigin.php` (new: which policy applies to each device on the page — its own, its owner's, its group's or the default — resolved in bulk through `StrategyService`), `app/Support/PeerId.php` (new: the ID grouped in threes for reading, unbroken for copying), `app/Support/NavBadges.php` (new: the cheap pending-approval count), `resources/views/admin/partials/peer-id.blade.php` (new: the grouped ID with its copy button)
- `resources/views/admin/devices/index.blade.php` (filter row, policy column with an "Inherited (default)" badge, grouped ID + copy, `/` quick search, filtered-empty vs truly-empty state with links to Install & connect and the setup guide), `resources/views/admin/partials/sidebar.blade.php` (count badge on Waiting for approval, only with the permission to open it), `public/assets/js/app.js` (quick search, copy buttons, the dialog's effects/type-to-confirm), `public/assets/css/theme-dark.css`
- `tests/Feature/DeviceListFiltersTest.php` (new, 12 tests), `e2e/gui.spec.ts`, `e2e/accessibility.spec.ts`
**Database/API Changes:** None. Read-only admin GET; no schema, wire or stored-value change (the count is one indexed `COUNT(*)`).
**Summary:** An operator can narrow the device list by owner, group, OS, client version and when the device was last seen, share that view as a URL, see at a glance whether a device runs its own policy or inherits the default, read and copy its RustDesk ID the way the client shows it, and be told from the menu when approvals are waiting.

## [2026-12-13 20:30] - Settings screen: tabs, where each value comes from, and one save bar
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Services/SystemSettings.php` (new: reads `system_settings` once, encrypted values transparently decrypted), `app/Support/EnvironmentSource.php` (new: tells an environment-pinned value from a default and from a stored one, by name), `app/Support/SettingsCatalog.php` (new: the five tabs, the typed field of each value and its one-sentence help)
- `app/Http/Controllers/Admin/SettingController.php`, `resources/views/admin/settings/{index,_rows,_source}.blade.php` (tabs with arrow-key navigation, read-only rows carrying a "Set by environment (`VAR_NAME`)" / "Default (`VAR_NAME`)" badge, the raw key/value grid moved to Advanced, a sticky "N unsaved changes · Save · Discard" bar over vanilla JS)
- `database/migrations/2026_12_13_100050_encrypt_smtp_password_setting.php` (new: idempotent, reversible, encrypts an SMTP password already stored in clear), `app/Providers/AppServiceProvider.php` (the mail manager takes the stored password only where the environment does not), `resources/views/admin/settings/index.blade.php` (the effective RustDesk connection values with their source; the SMTP password is never rendered back)
- `public/assets/js/app.js`, `public/assets/css/theme-dark.css`, `tests/Feature/SettingsPageTest.php` (new, 9 tests), `e2e/gui.spec.ts`, `e2e/accessibility.spec.ts`
- `docs/admin-navigation.md`, `Wiki/core/15-security.md`, `QUICKSTART.md` (§3)
**Database/API Changes:** One new migration (idempotent and reversible): an SMTP password already stored in `system_settings` is encrypted with the application key in place. No route change; the settings PUT accepts the same raw grid plus the SMTP fields.
**Summary:** The settings page now says where each value comes from and refuses to let the browser silently override the environment, saves everything changed across its tabs in one action, and keeps the SMTP password encrypted and unreadable back.
## [2026-12-13 20:35] - Self-service "My account" area at `/me`
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Support/PostLoginDestination.php` (new: the one place that decides where a signed-in account goes), `app/Http/Controllers/Admin/AuthController.php` (non-admin sign-in redirects instead of being rejected; admin path unchanged)
- `app/Http/Middleware/EnsureActiveAccount.php` (new, alias `me.account`), `bootstrap/app.php`, `app/Support/MeMenu.php` (new), `routes/web.php` (`/me` group: index, password update, two-factor, sessions, devices, address books, logout)
- `app/Http/Controllers/Me/{Profile,Session,Device,AddressBook}Controller.php` (new, every query scoped to the signed-in user), `app/Http/Controllers/Admin/TwoFactorController.php` (area-aware: renders `/admin/2fa` and `/me/two-factor` from one implementation)
- `app/Services/{AddressBookPeerService,AddressBookTagService}.php`, `app/Support/TagColor.php` (new, extracted from the admin controller so `/me` and `/admin` share one validation path), `app/Http/Controllers/Admin/AddressBookController.php`
- `resources/views/layouts/me.blade.php`, `resources/views/me/**`, `resources/views/partials/two_factor/panel.blade.php` (new; admin 2FA page now includes the same panel), `resources/views/admin/two_factor/show.blade.php`
- `tests/Feature/{MeAccess,MeProfileSecurity,MeSessionsDevices,MeAddressBook}.php` (new), `tests/Feature/{AdminSsoLogin,AdminTwoFactor,LdapIdentitySecurity,Smoke}Test.php`, `e2e/me.spec.ts` (new), `e2e/accessibility.spec.ts`
- `Wiki/core/{06-design-system,15-security}.md`, `docs/admin-navigation.md`, `QUICKSTART.md`
**Database/API Changes:** None. New web routes only; no schema, client-API or stored-setting change, and address-book data stays in the shape the RustDesk client syncs.
**Summary:** Regular RustDesk accounts (and admins) get their own small web area — profile and password, their own 2FA, their sessions and client tokens, the devices they own, and their address books with the existing collaborator rules — while the console stays behind the same admin gate.
## [2026-12-13 20:47] - Install page (`/me/install`) and public install links (`/s/<token>`)
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Services/InstallGuideService.php` (new: one guide for both surfaces — OS detection from the user agent with a `?os=` override, the config string and QR from `ClientConfigService`, per-OS `--config` commands from its own `CLI_INVOCATIONS` + quoting helpers, the download link from `ClientCompatibility`, and one plain sentence per connection value)
- `app/Support/ServerConnectionDefaults.php` (new: the four connection values, derived once — standard ports stripped, loopback placeholders dropped, API falling back to the browsed host), `app/Http/Controllers/Admin/ClientConfigController.php` (its private `serverDefaults()` now delegates there, so the console and both install pages cannot disagree)
- `app/Support/ClientCompatibility.php` (new: recommended client version + the two official release links; binaries are never mirrored)
- `app/Http/Controllers/InstallPageController.php` (new: `/me/install`, `auth` only, `no-store`), `app/Http/Controllers/PublicInstallShareController.php` (new: `/s/<token>`, claims a view then renders, one generic 404, `no-store`/`noindex`/`no-referrer`)
- `app/Models/InstallShareLink.php`, `app/Models/InstallShareEvent.php`, `app/Services/InstallShareService.php` (new: SHA-256 token storage with the plaintext on the issuing instance only, presets 1h–30d or a date, an atomic conditional `UPDATE` that is the view gate, and the create/revoke/view audit writes)
- `database/migrations/2026_12_13_100001_create_install_share_links_table.php`, `database/migrations/2026_12_13_100002_create_install_share_events_table.php` (new, reversible; `token_hash` unique, `expires_at` not nullable), `app/Console/Commands/PruneAudit.php` (`install_share_events` prunes on the same window)
- `app/Http/Controllers/Admin/InstallShareController.php` (new: list, create, revoke, server-wide switch), `routes/web.php` (public `GET /s/{token}` behind `throttle:install-share`; `GET /me/install` behind `auth`; `admin.install-shares.*` behind `deploy.view` for reading and `deploy.share` for every mutation), `app/Providers/AppServiceProvider.php` (`install-share` limiter, 30/min per IP bucket), `app/Http/Middleware/CheckPermission.php` (`deploy.share` is an unrestricted mutation), `app/Models/AdminRole.php` (`deploy.share` in the Deploy group), `app/Support/AdminMenu.php` (Install links under Deploy & configure clients)
- `resources/views/layouts/plain.blade.php`, `resources/views/install/{show,public,unavailable}.blade.php`, `resources/views/install/partials/guide.blade.php`, `resources/views/admin/install_shares/index.blade.php` (new), `resources/views/admin/client_config/index.blade.php` (link to the installer page)
- `tests/Feature/InstallGuidePageTest.php`, `tests/Feature/InstallShareLinkTest.php`, `tests/Feature/InstallSharePermissionTest.php` (new)
- `docs/install-links.md` (new), `docs/admin-navigation.md`, `README.md`, `QUICKSTART.md`
**Database/API Changes:** Two new tables (`install_share_links`, `install_share_events`) and one `system_settings` key (`install_share.enabled`, default off). New web routes only — no client-API (`/api/*`) change, no wire change.
**Summary:** Any signed-in account can now open `/me/install` for this server's download link, config string, QR and per-OS command, and an administrator can publish the same content as an expiring, view-capped, revocable `/s/<token>` link (off by default) that never carries console data.
## [2026-12-13 22:06] - Admin controls for devices' sessions and one account's ways in
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Services/ForceDisconnect.php` (new: the force-disconnect queue in one place — queue per controlled device, its `rd:disconnect:<id>` cache key, 5-minute TTL, 200-id cap, and the live connection ids derived from the audit stream)
- `app/Services/UserSecurity.php` (new: one account's console sessions/tokens/LDAP+SSO identities, revoke one/all sessions and tokens, and the "why this unlink is refused" rule), `app/Support/DeviceFilter.php` (new: the device list's search + status filter, shared by the list, the CSV export and the bulk actions so "select all matching this filter" means the same set)
- `app/Http/Controllers/Admin/UserSecurityController.php` (new: `revokeSession`, `revokeSessions`, `revokeToken`, `revokeTokens`, `resetTwoFactor`, `unlinkIdentity`), `app/Http/Controllers/Admin/SessionController.php` (per-device + bulk disconnect), `app/Http/Controllers/Admin/DeviceController.php` (bulk delete behind a typed `DELETE`), `app/Http/Controllers/Admin/UserController.php` (security data for the edit page), `app/Services/AdminScopeService.php` (`authorizePrivilegedAccount` — one rule for "only a full administrator may manage a privileged account", now shared with the user editor)
- `routes/web.php` (3 device routes, 6 account-security routes), `resources/views/admin/devices/index.blade.php` (row Disconnect, bulk Disconnect, bulk Delete with a type-to-confirm dialog), `resources/views/admin/users/edit.blade.php` + `resources/views/admin/users/partials/security.blade.php` (new security card), `e2e/gui.spec.ts`
- `tests/Feature/AdminDeviceSessionControlsTest.php`, `tests/Feature/AdminUserSecurityTest.php` (new), `docs/admin-navigation.md`, `docs/modernization/12-access-control-design.md`
**Database/API Changes:** None. New admin-only routes; no client-API, wire or schema change. Disconnect still rides the existing `disconnect: [ids]` heartbeat field.
**Summary:** An operator can now end every open connection of one device (or a whole filtered selection) without leaving the device list, delete a filtered selection only after typing `DELETE`, and on one account end a console session or all of them, revoke one or all client tokens, reset a lost authenticator (the break-glass account excepted, it keeps its factor and points at the shell command), and unlink an LDAP/SSO identity — with the last unlink of an SSO-only account refused and the last unlink of any other account warning that a local password has to follow. Every action re-checks `users.edit`/`sessions.edit`, the actor's scope, and the full-administrator rule for privileged accounts, and lands in the console audit log.

## [2026-12-13 22:04] - Attribute browser-viewer connections to the panel user who started them
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Services/WebClientSessions.php` (new: mint a `wc-` id per served viewer document, remember the panel user + target peer + source for 24 h), `app/Models/WebClientSession.php` (new)
- `app/Http/Controllers/Admin/WebClientController.php` (per-document id instead of the hard-coded `web-client`), `app/Http/Controllers/Api/AuditController.php` (resolve the reported controller id back onto the row), `app/Models/AuditConn.php` (`webClientSession` relation + `browserOperator()`), `app/Http/Controllers/Admin/{Audit,Session}Controller.php` (eager load)
- `resources/views/admin/audit/connections.blade.php`, `resources/views/admin/sessions/index.blade.php` (`Browser · <username>` badge), migrations `2026_12_13_100005_create_web_client_sessions_table.php` + `2026_12_13_100006_add_web_client_session_id_to_audit_conns_table.php`
- `tests/Feature/WebClientSessionAttributionTest.php` (new), `tests/Feature/WebClientTest.php`, `docs/web-client-deployment.md` (§10)
**Database/API Changes:** Two additive tables/columns. No route or wire change: the viewer id the browser already sends is now unique per served document.
**Summary:** A connection started from the browser viewer used to be indistinguishable from any other browser session because every viewer sent the same controller id. Each document now gets its own id tied to the signed-in panel user, so the connection audit and the Live sessions page answer "who was driving" — and an id no session minted attributes nobody.

## [2026-12-13 22:02] - Implement /api/switch-grant as a verified, audited acknowledgement
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Services/SwitchGrantVerifier.php` (new: ed25519 detached-signature check over `"switch-grant\0" + id + "\0" + verifier + "\0" + timestamp` against the key the device sent to `/api/devices/deploy`, ±5-minute clock tolerance), `app/Models/SwitchGrant.php` (new), `app/Http/Controllers/Api/SwitchGrantController.php` (new)
- `routes/api.php` (`POST /api/switch-grant`, `throttle:switch-grant` 60/min), `app/Providers/AppServiceProvider.php`, `app/Services/DeploymentService.php` (store the validated device public key at deploy), `app/Models/Device.php`, `app/Console/Commands/PruneAudit.php`, migration `2026_12_13_100003_create_switch_grants_table.php`
- `tests/Feature/SwitchGrantTest.php` (new), `docs/modernization/02-client-api-contract.md` (§9.1 + endpoint summary)
**Database/API Changes:** New client endpoint + two columns/one table. Answers `{accepted:true}` when the signature verifies, `{accepted:false, server_time}` when it is stale or unverifiable, so a client retries with the server clock exactly as `sync.rs` expects.
**Summary:** RustDesk 1.5.0+ asks the server to confirm a "switch" grant with a device-signed payload. The endpoint verifies that signature whenever the deploy record holds the device key (and audits every outcome either way), because a switch controls a connection; it never grants anything itself — it acknowledges what the client already decided.

## [2026-12-13 22:00] - Let a reinstalled device re-bind its identity instead of vanishing
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Services/DeviceIdentity.php` (new: rebind only when the device has no owner, the request carries the owner's valid token, or an administrator reset it within 60 minutes; every refusal raises a throttled alarm), `app/Models/DeviceIdentityChange.php` (new), migration `2026_12_13_100002_create_device_identity_changes_table.php`
- `app/Http/Controllers/Api/SystemController.php` (heartbeat/sysinfo apply the rule: 403, `ID_NOT_FOUND` for sysinfo, silence for a blank uuid), `app/Http/Controllers/Admin/DeviceController.php` + `routes/web.php` (admin "Reset device identity"), `resources/views/admin/devices/edit.blade.php` (identity card)
- `app/Models/Webhook.php` + `app/Services/WebhookService.php` (`device.rebound` event), `tests/Feature/DeviceIdentityRebindTest.php` (new), `tests/Feature/Device{Telemetry,AutoRegistration}SecurityTest.php`, `docs/modernization/02-client-api-contract.md` (§1/§2)
**Database/API Changes:** One additive log table. A heartbeat/sysinfo whose uuid differs from the known one is now accepted under the conditions above and refused with 403 otherwise; a blank uuid still writes nothing.
**Summary:** A reinstall keeps the RustDesk id but changes the uuid, and the old behaviour dropped every such heartbeat on the floor — the device looked dead forever. Re-binding is now an explicit, logged decision: free for an unowned device, token-proved for an owned one, administrator-approved after a reset, and an alarm otherwise.

## [2026-12-13 21:58] - Show and enforce-by-warning a minimum supported client version
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `config/rustdesk.php` (`min_client_version`, defaulting to `ClientOptionCatalog::SUPPORTED_FLOOR` so the floor has one source of truth), `app/Support/ClientVersion.php` (new: parse/compare + floor), `app/Models/Device.php` (`clientVersionBelowFloor()`, `version_sort` kept on save), migration `2026_12_13_100001_add_client_identity_columns_to_devices_table.php` (version_sort + backfill)
- `app/Http/Controllers/Admin/DeviceController.php` (filter `client_old`, CSV column, outdated count), `resources/views/admin/devices/index.blade.php` ("Client too old" badge + filter + summary), `app/Http/Controllers/Admin/ClientConfigController.php` + `resources/views/admin/client_config/index.blade.php`, `app/Services/SetupGuide.php` (step "Clients are 1.4.9 or newer")
- `README.md`, `QUICKSTART.md`, `.env.example`, `docs/compatibility.md`, `tests/Feature/MinimumClientVersionTest.php` (new), `tests/Feature/SetupGuideTest.php`
**Database/API Changes:** One column. Nothing is refused: heartbeats, sysinfo and logins from older clients keep working, the server only reports them.
**Summary:** A floor of 1.4.9 is stated in the docs, required by a setup-guide step, and visible as a badge, filter and count on the device list. The point is to stop implementing legacy endpoints without locking out a fleet mid-upgrade, so the older client is warned about, never blocked — and endpoint surface below the floor (e.g. `GET /api/ab`) is documented as unsupported.

## [2026-12-13 21:56] - Rotate the sysinfo version when the server restarts or a database is restored
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Services/InstanceIdentity.php` (new: `sysinfo_ver` = app version + instance nonce, rotated on boot and on restore), `app/Models/InstanceState.php` (new), `app/Console/Commands/RotateInstanceNonce.php` (new), `docker/entrypoint.sh` (writes a boot marker on each start), migration `2026_12_13_100004_create_instance_states_table.php`
- `app/Http/Controllers/Api/SystemController.php` (`sysinfoVer` reads the service), `tests/Feature/SysinfoVersionTest.php` (new), `docs/modernization/02-client-api-contract.md` (§2), `docs/modernization/16-response-contract.md`
**Database/API Changes:** One key/value table. `/api/sysinfo_ver` still answers a single opaque string — the client only compares it for equality — but that string now changes when the process identity or the database behind it does.
**Summary:** A restored backup used to leave clients believing the server already had their sysinfo, so they never re-sent it. The value now carries a boot/instance nonce: a restart or a restore makes it different, and the client's `==` comparison does the rest.
## [2026-12-13 22:26] - Admin polish and operability (dashboard, About, ICE servers, hashing cap, log redaction)
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Support/SignInFailures.php` (new: failed sign-ins in the last 24 h from `login_logs`, reading whichever failure marker the table actually has — a `success` column, a `status`/`result` column, else the `type` — so it reads 0 today and stays correct when the failure half starts being written), `app/Http/Controllers/Admin/DashboardController.php` + `resources/views/admin/dashboard.blade.php` (fifth tile, `rd-summary--five`)
- `app/Services/ServerHealth.php` (new: database + latency, scheduler last run, queue backlog/failures, mail transport/from/host, RustDesk id/relay/api/key — presence only, never a secret), `app/Support/SchedulerHeartbeat.php` (new: cache stamp) + `routes/console.php` (one scheduled closure per minute so a missing cron is visible)
- `app/Support/DashboardAnnouncement.php` (new: `system_settings` text + tone, Markdown via `Str::markdown` with raw HTML stripped and unsafe links refused), `app/Http/Controllers/Admin/SettingController.php` + `resources/views/admin/settings/index.blade.php` + `routes/web.php` (`PUT /admin/settings/announcement`; the two keys are reserved so the generic key/value editor cannot delete them)
- `app/Http/Controllers/Admin/UserController.php` + `resources/views/admin/users/edit.blade.php` (owned devices and address books with counts, links and an 8-row preview, scoped by the operator's own permissions)
- `app/Http/Controllers/Admin/DeviceController.php` + `resources/views/admin/devices/index.blade.php` (one grouped `is_online` count beside the status filter), `app/Http/Controllers/Admin/UserController.php::index` + `resources/views/admin/users/index.blade.php` (status filter with the same grouped count)
- `app/Services/SystemInfo.php`, `app/Http/Controllers/Admin/AboutController.php`, `resources/views/admin/about.blade.php` (new `GET /admin/about`: versions, build shape, migration count/last migration/pending count from the files against `migrations`), `app/Support/AdminMenu.php` (About in System)
- `app/Support/IceServers.php` (new: `stun`/`stuns`/`turn`/`turns` parsing to the client's own rules — TURN needs `turn://user:pass@host:port`, bracketed IPv6, port range, entry/ length caps — returning messages that never echo the value), `app/Services/IceProbe.php` (new: RFC 5389 binding request, 1 s timeout, 3 entries), `app/Http/Controllers/Admin/StrategyController.php` (refuse a *changed* invalid value before the save; `POST /admin/strategies/{strategy}/ice-probe`, throttled, hosts only from the stored value), `config/strategy_options.php` + `app/Support/StrategyOptionCatalog.php` (`ice-servers` control with presets, `acceptsValue` for the new `ice` type), `resources/views/admin/strategies/edit.blade.php` (preset select, list field, "Test STUN")
- `app/Services/DenyListedKeyImpact.php` + `app/Support/ClientVersion.php` (new: one grouped `devices.version` query → per deny-listed key, "N of M devices report RustDesk X or newer and ignore this")
- `app/Support/HashingConcurrency.php`, `HashingBusyException.php`, `ConcurrencyLimitedHasher.php`, `app/Providers/HashingServiceProvider.php`, `config/hashing.php`, `.env.example`, `bootstrap/providers.php`, `bootstrap/app.php` (cache-lock semaphore over argon2id; the `hash` service is decorated so every password path is capped; a request that cannot take a slot waits, then answers 429 with "try again in a moment")
- `app/Logging/RedactSecrets.php`, `RedactSecretsProcessor.php`, `RedactingLogManager.php`, `app/Providers/LoggingServiceProvider.php` (new: Monolog processor on every channel — headers, bearer/basic, named credentials in text/query/JSON, `?key=`; the `log` binding is a manager subclass because `single`/`daily` ignore a channel's `processors` list)
- `public/assets/css/theme-dark.css` (`rd-summary--five`, `rd-announcement__body`, `.rd-break`, `.rd-list-plain`, `.rd-deflist`, `.rd-ice`), `docs/backup-restore.md` (new) + `README.md` link
- Tests: `tests/Feature/DashboardTest.php`, `DashboardAnnouncementTest.php`, `UserOwnedRecordsTest.php`, `AdminFilterCountsTest.php`, `AboutPageTest.php`, `IceServersTest.php`, `HashingConcurrencyTest.php`, `LogRedactionTest.php`, `tests/Unit/ClientVersionTest.php` (all new)
**Database/API Changes:** No migration, no change to any client-facing route or JSON key. Three new admin routes: `GET /admin/about`, `PUT /admin/settings/announcement`, `POST /admin/strategies/{strategy}/ice-probe` (permission + throttle). New env knobs `HASH_CONCURRENCY_ENABLED` / `_MAX` / `_WAIT_SECONDS` / `_STORE`.
**Summary:** The dashboard now shows failed sign-ins, a health card that notices a dead cron or an undeliverable mail setup, and an operator announcement; the About page answers "what am I running and is the schema current?"; the device-policy editor validates and probes ICE servers and says how many devices ignore a deny-listed key; and two failure modes are closed off — an argon2id burst exhausting memory, and credentials reaching the log.
## [2026-12-13 19:46] - Connection rules: enforced access, control roles, and a tester
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `database/migrations/2026_12_13_100001_create_control_roles_table.php`, `2026_12_13_100002_create_access_rules_table.php` (new: named in-session permission sets; ordered allow/deny rules with one subject (user|group), at most one target (device|device group|all), priority, enabled flag, optional control role; subject/target FKs cascade so a rule can never degrade into "all devices")
- `app/Models/AccessRule.php`, `app/Models/ControlRole.php` (new: evaluation-order scope, labels, the eight capability keys with their client option keys, `allows()`, strict `permissionMap()`, `ENFORCED = false` + `enforcementNotice()`), `app/Support/AccessDecision.php` (new: the evaluator's result, shared by the tester and enforcement)
- `app/Services/AccessRuleService.php` (new: single evaluator — SQL subject/target predicates, `priority, id` ordering, configurable default action in `system_settings`, labels for the tester), `app/Services/SessionAccessEnforcer.php` (new: resolves the controller by peer id, queues `rd:disconnect:<peer>` for a denied session, raises the `access_rule_denied` alarm, never throws into audit ingestion)
- `app/Http/Controllers/Admin/AccessRuleController.php`, `ControlRoleController.php` (new: CRUD, default action, and the tester endpoint; writes require an unrestricted administrator, the tester stays inside a delegate's scope), `app/Http/Controllers/Api/AuditController.php` (+ enforcer call on a new-connection report), `routes/web.php`, `app/Http/Controllers/Admin/DeviceGroupController.php` (+ `search` for the combobox pickers)
- `app/Models/AdminRole.php` (`access_rules.view` / `.edit`), `app/Support/AdminMenu.php` (People → Connection rules), `resources/views/admin/access_rules/*`, `resources/views/admin/control_roles/*` (new)
- `tests/Feature/AccessRuleTest.php` (new: ordering, group/device-group matching, disabled rules, default action, deny → queued disconnect + alarm + heartbeat delivery, unattributed sessions, tester/enforcement parity, scoped-tester boundary, permissions, validation, cascade deletes), `e2e/gui.spec.ts`
- `docs/access-rules.md` (new: model, evaluation, after-the-fact enforcement and its limits, attribution, tester, control-role status, rollout), `docs/modernization/12-access-control-design.md` (rules layer + revised Layer 2 status), `README.md`
**Database/API Changes:** Two new tables (`access_rules`, `control_roles`) and the `access_rules.view` / `access_rules.edit` permissions; one stored setting (`access_rules.default_action`, absent = allow). `/api/audit/conn` keeps its wire shape and now queues a force-disconnect + alarm when a deny rule decides; `/api/heartbeat` is unchanged (`disconnect` was already part of the contract).
**Summary:** Access control grows an enforced layer: ordered allow/deny rules per user or group against a device, a device group, or the whole fleet, evaluated by one service that both the admin tester and the audit-driven enforcement call, so a denied session is queued on the existing force-disconnect channel and closed within one heartbeat — after the fact, which the docs say plainly; control roles are recorded and labelled "not enforced yet" because no supported client accepts a per-session permission set.
## [2026-12-13 23:16] - Console passkeys, a confirmation step for risky changes, and password recovery by email
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `composer.json`, `composer.lock` (pin `web-auth/webauthn-lib` 5.3.19 — MIT — for the WebAuthn ceremonies)
- `config/webauthn.php` (new: relying-party id and accepted origins from `APP_URL`, `WEBAUTHN_RP_ID` / `WEBAUTHN_ALLOWED_ORIGINS` overrides, ceremony lifetime), `.env.example` (the two optional overrides)
- `database/migrations/2026_12_13_100001_create_webauthn_credentials_table.php` (new: credential id, public key, sign count, transports, name, last used, AAGUID, backup flags, opaque user handle; reversible), `app/Models/WebAuthnCredential.php` (new), `app/Models/User.php` (`passkeys()`, `hasPasskeys()`)
- `app/Services/PasskeyService.php` (new: registration/assertion ceremonies with attestation none and user verification preferred, single-use session-bound challenge, owner-scoped credential resolution), `app/Support/ConsoleSignIn.php` (new: one funnel for password, second-factor and passkey console sign-ins — session id regeneration, credential-version marker, login-log row, initial-password retirement)
- `app/Http/Controllers/Admin/PasskeyController.php` (new: passwordless login, registration/rename/delete behind the recent-sign-in window, ten per account), `app/Http/Controllers/Admin/AuthController.php`, `app/Http/Controllers/Admin/TwoFactorController.php` (both use the funnel; the challenge offers a passkey)
- `app/Support/SensitiveActionConfirmation.php` (new: encrypted marker bound to account and credential version, ten minutes), `app/Http/Middleware/EnsureSensitiveActionConfirmed.php` (new: redirect for pages, `423` + confirmation URL for scripted callers), `app/Http/Controllers/Admin/ConfirmController.php` (new: password/code/passkey confirmation, throttled), `bootstrap/app.php` (`sensitive.confirm` alias)
- `app/Services/PasswordResetService.php` (new: signed 30-minute single-use link, SHA-256 token hash keyed by mailbox, reset through the credential boundary), `app/Support/MailAvailability.php` (new: only a delivering transport offers recovery), `app/Http/Controllers/Admin/PasswordResetController.php` (new: generic request answer, form behind the signature, rate limits), `app/Services/AccountCredentialService.php` (`supportsLocalPassword()`)
- `routes/web.php` (passkey login/management, confirmation, password recovery routes; `sensitive.confirm` on API-key, role, user, SSO and address-book-sharing writes)
- `resources/views/admin/two_factor/show.blade.php` (passkey card: list, rename, remove, register), `resources/views/admin/two_factor/challenge.blade.php` ("Use a passkey instead"), `resources/views/admin/login.blade.php` (passkey button, forgot-password link), `resources/views/admin/confirm/show.blade.php`, `resources/views/admin/password/forgot.blade.php`, `resources/views/admin/password/reset.blade.php` (new), `public/assets/js/app.js` (`RD.webauthn`, `RD.webauthnCeremony`, `RD.reauthRedirect`)
- `tests/Feature/AdminPasskeyTest.php`, `tests/Feature/SensitiveActionConfirmationTest.php`, `tests/Feature/ConsolePasswordResetTest.php`, `tests/Fixtures/SoftwareAuthenticator.php` (new: ES256 software authenticator, CBOR attestation), `tests/TestCase.php` (`confirmSensitiveAction()`), existing console tests updated for the confirmation gate
- `Wiki/core/15-security.md` (three new boundaries), `QUICKSTART.md`, `docs/admin-navigation.md`
**Database/API Changes:** One new table `webauthn_credentials` (additive, reversible). No client `/api/*` change. New console routes: `GET/POST /admin/passkey/*` (login and options), `GET/POST /admin/confirm` plus `/admin/confirm/passkey`, `GET /admin/password/forgot`, `POST /admin/password/email`, `GET/POST /admin/password/reset`; `POST/PUT/DELETE` console writes listed above now answer `423` with a confirmation URL until the operator proves a factor again.
**Summary:** An operator can sign in to the console with a passkey or use one as a second factor, must prove a factor again before minting API keys, changing permissions, resetting another password, deleting an account or changing sign-in wiring, and can recover a forgotten password from a mailed single-use link when mail is configured.
## [2026-12-13 23:51] - Operations: cache-backed metrics, monitoring assets, live console status, log viewer
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Support/HttpMetrics.php` (new: route-path bucketing for a fixed route-group label, the counter catalogue, `unknown` folding), `app/Services/MetricsCollector.php` (new: one cache read-modify-write per counter, bounded label sets, every series rendered from 0), `app/Services/MetricsSnapshot.php` + `app/Console/Commands/SnapshotMetrics.php` (new: DB gauges sampled, never scraped), `app/Listeners/RecordRequestMetrics.php` (new: auto-discovered `RequestHandled` listener — registering it by hand double-counts)
- `app/Http/Controllers/MetricsController.php` (rewritten: counters + sampled gauges + `rustdesk_build_info{version}`, still token-gated, **zero queries** — the response is a pure cache read, pinned by test), `app/Http/Controllers/HealthController.php` (new `/healthz`: 200/503, database only, no version/hostname/exception text), `routes/web.php`, `routes/console.php` (`metrics:snapshot` every minute)
- `app/Services/WebhookService.php` (delivery failure counter; `MetricsCollector` injected)
- `deploy/monitoring/` (new: `prometheus/alerts.yml` with API down, DB down, 5xx rate, sign-in failure spike, no heartbeats, scheduler not running, webhook failures; `prometheus/tests/alerts.test.yml` promtool fixtures, one firing and one silent case per rule; `prometheus/prometheus.example.yml` with a blackbox_exporter job — `/healthz` is JSON, so `up` alone cannot see it; `blackbox/blackbox.example.yml`; `grafana/dashboard.json` + provisioning; `docker-compose.monitoring.yml`; `secrets/.gitignore`; README), `docker/README.md` (three pin rows), `tests/Unit/DockerPinTableTest.php` (also pins `deploy/*/*compose*.yml`)
- `app/Http/Controllers/Admin/DashboardController.php`, `Admin/DeviceController.php`, `Admin/SessionController.php` (per-page JSON endpoints, same permission and query builder as the page), `app/Models/AuditConn.php` (`CONNECTION_TYPES`), `resources/views/admin/{dashboard,devices/index,sessions/index}.blade.php`, `public/assets/js/app.js` (`RD.livePoll`: 15 s, pauses on hidden tab, backoff + "Reconnecting", stops on 401/403, updates cells only so bulk selection survives), `public/assets/css/theme-dark.css`
- `app/Support/LogSecretRedactor.php` (new: credentials only — `Authorization`/`Cookie`, bearers, URL query strings, named values, Telegram bot tokens, long key material), `app/Services/ServerLogReader.php` (new: tail + level filter, name resolved inside `storage/logs`, symlinks refused), `app/Http/Controllers/Admin/LogViewerController.php` (new), `resources/views/admin/logs/index.blade.php` (new), `app/Support/AdminMenu.php` (System → Server logs, `settings.view`), `routes/web.php`
- `tests/Feature/MetricsTest.php`, `tests/Feature/HealthTest.php`, `tests/Unit/HttpMetricsTest.php`, `tests/Feature/MonitoringAssetsTest.php`, `tests/Feature/LiveStatusTest.php`, `tests/Feature/AdminLogViewerTest.php`, `tests/Unit/LogSecretRedactorTest.php` (all new)
- `docs/monitoring/metrics.md`, `docs/monitoring/README.md` (new), `docs/admin-navigation.md`, `README.md`, `QUICKSTART.md`, `Wiki/core/00-system-index.md`
**Database/API Changes:** No schema change and no client-API change. `/metrics` gains counters, sampled gauges and `rustdesk_build_info{version}`; `GET /healthz` is new and unauthenticated; three admin JSON GETs (`/admin/dashboard/live`, `/admin/devices/live`, `/admin/sessions/live`) and `GET /admin/logs`, `GET /admin/logs/download` are new and permission-checked.
**Summary:** The server can now be watched instead of guessed at: `/metrics` renders counters incremented where the event happens plus gauges sampled once a minute by the scheduler (so a dead cron is visible as a flat `rustdesk_scheduler_last_run_timestamp_seconds`), with shipped Prometheus rules proven by promtool fixtures and a Grafana dashboard; the console's devices, dashboard and session pages poll their own permission-checked JSON every 15 seconds without reloading the page or losing a selection; and System → Server logs tails the application log with a level filter, download, and credential redaction that keeps hosts and peer ids readable.

## [2026-12-13 19:32] - Webhooks: Discord and ntfy payload formats, auto-detected from the URL
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Models/Webhook.php` (`TYPE_CHOICES` + host-based `detectType()`, `auto` resolved before save), `app/Services/WebhookService.php` (Discord embeds with `allowed_mentions: {parse: []}` so a hostname cannot ping a channel; ntfy plain-text body with `Title`/`Priority`/`Tags` headers and the stored secret as a bearer token), `app/Http/Controllers/Admin/WebhookController.php` (type choice resolved from the URL unless explicitly overridden), `app/Support/WebhookUrlRedactor.php`
- `resources/views/admin/webhooks/index.blade.php` ("Detect from URL" plus explicit formats), `tests/Feature/WebhookFormatTest.php` (new), `README.md`, `QUICKSTART.md`
**Database/API Changes:** None. `type` accepts two new values (`discord`, `ntfy`) plus `auto`, which the controller resolves before the row is written; existing hooks keep working unchanged.
**Summary:** A webhook pointed at `discord.com/api/webhooks/…` or an ntfy topic now gets that service's native payload without the operator choosing a format, any explicit choice still wins for self-hosted or compatible endpoints, and Discord mentions are suppressed so a device name cannot notify a whole channel.
## [2026-12-13 11:46] - Setup guide: a guided order for configuring a new server
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Services/SetupGuide.php` (new: the ten steps in recommended order — required first — each with one plain-sentence "why", a lazily evaluated `done` from an `exists()`/config read, and the route + permission of the page that does it; steps whose target page the signed-in user may not view are dropped, and progress counts only visible required steps)
- `app/Http/Controllers/Admin/SetupGuideController.php` (new: read-only `index`), `routes/web.php` (`GET /admin/setup`, name `admin.setup`, in the existing `['auth','admin','console.audit']` group behind `permission:dashboard.view`)
- `resources/views/admin/setup/index.blade.php` (new: ordered list of step cards, status as text + badge, one link per step), `resources/views/admin/partials/sidebar.blade.php` (Setup guide entry under Dashboard), `resources/views/admin/partials/navbar.blade.php` ("Back to setup guide" when a page is opened with `?from=setup`)
- `app/Http/Controllers/Admin/DashboardController.php` + `resources/views/admin/dashboard.blade.php` (compact "Finish setting up: N of M required steps done" card while a required step is open; four `exists()` queries, nothing once complete)
- `tests/Feature/SetupGuideTest.php` (new: fresh install, completed install, disabled default strategy, permission filtering, route middleware, 403/redirect, sidebar, dashboard card, the `?from=setup` back link, and that the server key never reaches the page), `e2e/gui.spec.ts`, `e2e/accessibility.spec.ts` (`/admin/setup` in the a11y sweep)
- `QUICKSTART.md` (§2 "The setup guide in the console")
**Database/API Changes:** None. One new read-only admin GET route; no schema, stored setting, write endpoint or client-API change.
**Summary:** A new administrator now gets one page that says which server settings still need doing, in the order a RustDesk deployment actually needs them, with a link to the existing page for each and a dashboard card that disappears once the required steps are done.

## [2026-12-13 07:05] - RustDesk version info for every client option (strategy editor + catalog)
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `scripts/rustdesk-key-history.sh` (new: first/last release that carries each option key, grepped out of the client's own tags 1.2.0–1.5.5, submodule-aware, two quote styles)
- `tests/Fixtures/rustdesk/key-history-1.5.5.tsv` (new: `key<TAB>first_tag<TAB>last_tag` for all 200 keys, generated by the script)
- `config/client_options.php` (every key now records `min_client`; docblock documents the field and how to re-derive it)
- `app/Support/ClientOptionCatalog.php` (`SUPPORTED_FLOOR = '1.4.9'` and `needsNewerThanFloor()` — one comparison for both pages)
- `resources/views/admin/strategies/edit.blade.php` ("RustDesk X+" and "Ignored in pushes since X" badges per option, the legend sentence above the option area, the ignored-since help line folded into the badge's tooltip + visually-hidden text), `resources/views/admin/client_config/options.blade.php` (same badge, from the same helper)
- `tests/Feature/ClientOptionCatalogTest.php` (`min_client` shape, fixture equality, `removed_in` after `last_tag`), `tests/Feature/StrategyCatalogTest.php`, `tests/Feature/ClientConfigOptionsPageTest.php` (badges), `tests/Unit/ClientOptionCatalogVersionTest.php` (new), `tests/Unit/CompatibilityDocTest.php` (floor equals the Compatibility line)
- `docs/modernization/18-client-option-apply-routes.md` (§6 "When each key arrived — and when it left"), `docs/compatibility.md` (release step)
**Database/API Changes:** None. No route, schema, wire or stored-value change; `min_client` is catalog metadata and the badges are read-only.
**Summary:** Every client option now states the first RustDesk release that has it, taken from the client's git history and pinned in a fixture the suite compares against; the Strategy editor and Available options page badge a setting "RustDesk X+" when that release is newer than the supported 1.4.9 floor, and the ignored-in-pushes help line became a badge that keeps the full sentence accessible.

## [2026-12-13 05:05] - Client Config builder: compare a pasted client config (client config builder P3)
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Support/RustDeskTomlOptions.php` (new: the untrusted `[options]` reader, its 64 KiB / 2,000-line / control-character / RustDesk.toml refusals, and the unreadable-line count)
- `app/Services/ClientConfigBuilder.php` (`compare()`: per-key `add`/`change`/`remove`/`unchanged`/`not set`, secret masking, unknown and other-tier key lists)
- `app/Http/Controllers/Admin/ClientConfigController.php` (`build()` reads `current_config` / `current_config_file`, validates the paste, adds the diff to the view data; only the chosen file is flashed)
- `resources/views/admin/client_config/options.blade.php` (collapsible compare section + diff table + "not compared" card), `public/assets/css/theme-dark.css` (`.rd-compare*`, `.rd-key-list`, `.rd-compare-list`)
- `tests/Unit/RustDeskTomlOptionsTest.php` (new), `tests/Feature/ClientConfigCompareTest.php` (new), `e2e/accessibility.spec.ts`
- `docs/modernization/18-client-option-apply-routes.md` (§7, "Comparing with a device")
**Database/API Changes:** None. No route, schema or wire change; the existing builder POST gains two optional form fields, and its response gains the diff.
**Summary:** The builder form can now take one pasted `RustDesk2.toml` / `RustDesk_local.toml` / `RustDesk_default.toml` and show, per selected key of that file's tier, the value the file holds and the value the generated output would set — with secrets masked, unknown and other-tier keys named only, and nothing of the paste stored, logged or echoed back.

## [2026-12-13 05:00] - Client Config builder: per-OS commands and file edits (client config builder P2)
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Services/ClientConfigBuilder.php` (new: per-OS `--option` lines, TOML merge-script rendering, TOML escaping), `app/Services/ClientConfigService.php` (`CLI_INVOCATIONS` shared with `installScript()`, quoting helpers public)
- `app/Http/Controllers/Admin/ClientConfigController.php` (`build()` + per-key validation, safe flash, no-store), `routes/web.php` (`POST /admin/client-config/options`, `permission:deploy.view`)
- `resources/client-config/merge-posix.sh.tmpl`, `resources/client-config/merge-windows.ps1.tmpl` (new, coordinator-tested scripts), `resources/views/admin/client_config/options.blade.php` (the page becomes the builder form + output panel), `public/assets/css/theme-dark.css` (`.rd-builder-bar`, `.rd-builder-control`, `.rd-path-list`)
- `tests/Unit/ClientConfigBuilderTest.php` (new), `tests/Feature/ClientConfigBuilderTest.php` (new, executes the POSIX merge script), `e2e/accessibility.spec.ts`
- `docs/modernization/18-client-option-apply-routes.md` (§7 "The builder")
**Database/API Changes:** None. One new admin POST route (`admin.client-config.build`, `deploy.view`, `no-store`); the client API, the heartbeat push and every stored value are unchanged.
**Summary:** Turned "Available options" into the builder: tick Include (or edit a value), get `rustdesk --option` lines for the settings layer and a RustDesk_local.toml / RustDesk_default.toml merge script per OS, with the same quoting the install script uses, per-OS paths, strategy/deny-list notes and a do-not-paste warning for secret values.

## [2026-12-12 21:00] - Client Config "Available options" page, Strategy editor labels, docs (client config builder P1.3–P1.5)
**Agent:** rustdesk-api (DeepSeek V4.1 Flash)
**Files Modified:**
- `app/Http/Controllers/Admin/ClientConfigController.php` (`options()` + the routes/tiers/rows it derives from `ClientOptionCatalog`), `routes/web.php` (`GET /admin/client-config/options`, `permission:deploy.view`)
- `resources/views/admin/client_config/options.blade.php` (new), `resources/views/admin/client_config/subnav.blade.php` (new), `resources/views/admin/client_config/index.blade.php` (sub-nav)
- `resources/views/admin/strategies/edit.blade.php` (one "no effect via strategy" line per inert control), `config/strategy_options.php`, `config/client_options.php` (`file-transfer-max-files` label corrected to "Max files per transfer request")
- `public/assets/css/theme-dark.css` (`.rd-subnav`, `.rd-legend`, `.rd-option-flags`, hidden table rows), `Wiki/core/06-design-system.md` (component vocabulary), `e2e/accessibility.spec.ts`
- `tests/Feature/ClientConfigOptionsPageTest.php` (new), `tests/Feature/StrategyCatalogTest.php`
- `docs/modernization/10-client-config-keys.md` (the editor does offer the builtin/local keys, labelled), `docs/compatibility.md` (key-snapshot step)
**Database/API Changes:** None. One new read-only GET admin route (`admin.client-config.options`); the client API, the heartbeat `config_options` push and every stored value are unchanged.
**Summary:** Added the read-only "Available options" page (199 catalog keys, tier then key, apply routes, deny-list/secret/min-client badges, client-side filters, no strategy value or secret rendered), labelled the 35 Strategy-editor controls a 1.5.x strategy push cannot apply, and corrected the docs that claimed those keys were absent from the editor.

## [2026-12-10 12:00] - RustDesk 1.5.5 compatibility (docs only, unreleased)
**Agent:** dev-ai-brain session (Claude Opus 5.5, ai-dev1)
**Files Modified:**
- `docs/compatibility.md`, `docs/modernization/02-client-api-contract.md`, `docs/modernization/10-client-config-keys.md`, `README.md`, `CHANGELOG.md`
- `tests/Unit/CompatibilityDocTest.php` (an `[Unreleased]` Compatibility line counts until the next release)
**Database/API Changes:** None
**Summary:** Diffed RustDesk 1.5.4...1.5.5 (18 commits). There was no protocol change, and the four new option keys are builtin or local, so a strategy push has no effect on them. Moved the Compatibility line to 1.4.9 – 1.5.5.

## [2026-12-06 15:00] - Release v1.9.0 (RustDesk 1.5.4, device offline status, compatibility statement)
**Agent:** rustdesk-api (Claude Opus 5.5, coordinator, ai-dev1)
**Files Modified:**
- `app/Services/DeviceOnlineStatus.php`, `app/Console/Commands/SweepOfflineDevices.php`, `routes/console.php` (new: offline window + sweep)
- `database/migrations/2026_12_06_100001_add_online_until_to_devices_table.php`, `app/Models/Device.php`
- `app/Http/Controllers/Api/SystemController.php`, `app/Services/StrategyService.php` (heartbeat sets `online_until`, strategy resolved once)
- `app/Http/Controllers/{Admin/DashboardController,Admin/DeviceController,Admin/WebClientController,Api/GroupController,Api/V1/DeviceController,MetricsController}.php` (throttled sweep before reading status)
- `config/strategy_options.php`, `config/rustdesk.php` (idle heartbeat option; offline_after comment)
- `docs/compatibility.md` (new), `docs/modernization/02-client-api-contract.md`, `docs/modernization/10-client-config-keys.md`, `README.md`, `CHANGELOG.md`
- `tests/Feature/DeviceOnlineStatusTest.php`, `tests/Unit/CompatibilityDocTest.php` (new), `tests/Feature/{StrategyCatalogTest,StrategyOptionLifecycleTest,MetricsTest,SmokeTest}.php`
- `config/app.php` (1.9.0), `DevOps/plans/rustdesk-1.5.4-v1.9.0.md`
**Database/API Changes:** `devices.online_until` (nullable timestamp) + index `(is_online, online_until)`; no API shape change.
**Summary:** Added the RustDesk 1.5.4 idle-heartbeat strategy option, fixed devices never being marked offline (per-device window that follows the interval), and introduced the enforced Compatibility statement.

## [2026-12-06 12:00] - Release v1.8.3 (dependency + security roll-up)
**Agent:** rustdesk-api (Claude Opus 5.5, coordinator, ai-dev1)
**Files Modified:**
- `composer.lock` (laravel/framework 13.44.1, Symfony 8.2), `package.json`, `package-lock.json` (vite 8.4.0, @axe-core/playwright 4.14.1)
- `docker/Dockerfile.runtime`, `docker/Dockerfile.toolchain`, `docker-compose.yml`, `docker-compose.dev.yml`, `docker/compose.toolchain.yml`, `docker/compose.performance.yml`, `examples/full-stack.docker-compose.yml`, `.github/workflows/ci.yml`, `scripts/ci-runtime-smoke.sh`, `README.md`, `docker/README.md`, `tests/Performance/README.md` (image pins)
- `app/Http/Controllers/Api/AddressBookController.php`, `phpstan-baseline.neon` (PHPStan on Laravel 13.44)
- `public/assets/vendor/THIRD_PARTY_NOTICES.txt` (regenerated)
- `config/app.php`, `tests/Feature/SmokeTest.php`, `CHANGELOG.md` (1.8.3)
**Database/API Changes:** None
**Summary:** Rolled Dependabot PRs #88-#94 into one change (they could not pass alone: the pin-table test, split MariaDB pins, PHPStan and vendor-notice drift), fixing the high Laravel advisory GHSA-c25c-x5r7-2v5m; local gates: Pint, PHPStan, 804 tests passed on MariaDB 11.8.10.

## [2026-11-26 07:30] - Release v1.8.2
**Agent:** rustdesk-api (Claude Opus 5.5, coordinator, ai-dev1 handoff session)
**Files Modified:**
- `config/app.php`, `tests/Feature/SmokeTest.php` (1.8.1 -> 1.8.2)
- `README.md` (stable-release link and the `RUSTDESK_API_IMAGE` example)
- `CHANGELOG.md` (`[Unreleased]` becomes `[1.8.2] - 2026-11-26` with the upgrade note)
- this log entry
**Database/API Changes:** None.
**Summary:** Release preparation only. v1.8.2 ships #85: a JSON `null` option value in the v1 Strategy API means *Default*, IPv4-preferred egress pin for OIDC and webhook destinations, web-client test stub cleanup, and the Docker pin-table test.

## [2026-11-26 06:20] - v1.8.2 follow-ups: null option values, IPv4 pin, viewer stub, pin-table test
**Agent:** rustdesk-api (Mistral Vibe, sub-agent `followups`)
**Files Modified:**
- `app/Http/Controllers/Api/V1/StrategyController.php` (new `storedOptions()` drops `null` option keys for `store()` and `update()` and feeds the full-admin-only guard; `postedOptions()` reads the option map out of the raw body because `ConvertEmptyStringsToNull` rewrites `""` before the controller; the update writes the map through `fill()`)
- `app/Support/PinnedAddress.php` (NEW — `preferIpv4()`: first IPv4 in sorted order, else the first IPv6)
- `app/Services/OidcDestinationGuard.php`, `app/Services/WebhookDestinationGuard.php` (the pin is chosen by `PinnedAddress::preferIpv4()` instead of `sort()` + `[0]`; validation loop untouched)
- `tests/Feature/ApiStrategyOptionDefaultTest.php` (NEW — 4 tests), `tests/Unit/DestinationGuardPinTest.php` (NEW — 14 tests over both guards), `tests/Unit/DockerPinTableTest.php` (NEW — 3 tests)
- `tests/Feature/WebClientTest.php` (`makeDirectory()` records every directory level the stub creates; `tearDown()` removes exactly those while empty), `tests/Feature/WebClientAssetsTest.php` (`isStub()` skips a stub tree instead of failing on it)
- `docker/README.md` (the pin table now names the test that checks it), `docs/modernization/10-client-config-keys.md` (§1c: a `null` option value is *Default*), `docs/api/README.md`, `docs/api/openapi.yaml` (`StrategyWrite.options`), `CHANGELOG.md`, this log entry
**Database/API Changes:** No migration and no route change. `PUT`/`POST /api/v1/strategies` now treat an `options` value of JSON `null` as *Default*: the key is dropped from the stored map and pushed as nothing, where it used to be stored as `null` and pushed as `""` (which a RustDesk client reads as "delete this key"). `""` keeps being stored and pushed as `""`. OIDC and webhook requests to a host with both A and AAAA records now pin the IPv4 address; every resolved address is still validated.
**Summary:** Four independent v1.8.2 fixes — the v1 Strategy API's `null` option value now means *Default* instead of clearing the client's key, outbound OIDC and webhook requests pin the IPv4 address so a container without IPv6 egress can reach a dual-stack destination, the web-client test stub removes the directories it created and the assets test skips a stub tree, and a new PHPUnit test keeps `docker/README.md`'s pin table in step with the files.

## [2026-11-25 05:00] - Release v1.8.1
**Agent:** rustdesk-api (Claude Opus 5.5, coordinator)
**Files Modified:**
- `config/app.php`, `tests/Feature/SmokeTest.php` (1.8.0 -> 1.8.1)
- `README.md` (stable-release link and the `RUSTDESK_API_IMAGE` example)
- `CHANGELOG.md` (`[Unreleased]` becomes `[1.8.1] - 2026-11-25` with the upgrade note; `### Dependencies` for #75)
- this log entry
**Database/API Changes:** None.
**Summary:** Release preparation only. v1.8.1 ships the stored-value precedence fix (#83: values the editor cannot express are kept, custom-row duplicate warning, one-time "added as a built-in control" notice, full-admin-only controls locked for delegated editors) and #75.

## [2026-11-25 20:10] - Strategy value precedence: stored values are never silently dropped
**Agent:** rustdesk-api (Mistral Vibe, sub-agent `precedence`)
**Files Modified:**
- `app/Support/StrategyOptionCatalog.php` (NEW — `definitions()`/`keys()` over `config('strategy_options.tabs')`, `acceptsValue()` for toggle/select/number/text, and `onlyYMeansOn()` mirroring `option2bool()`'s "on only for exactly `Y`" branch)
- `app/Http/Controllers/Admin/StrategyController.php` (`edit()` builds a per-option `optionStates` map — `custom`, `only_y_means_on`, `kept_notice` — instead of the removed `catalogKeys()` helper; `update()` records custom rows that duplicate a built-in control, re-merges any stored catalog value the control cannot express when the request never mentions the key, and returns both warnings joined in one `warning` field)
- `app/Services/ClientConfigService.php` (`customOverridesBuiltInWarning()`)
- `config/strategy_options.php` (header documents `added_in`/`added_on` plus the precedence rule; the three 1.8.0 options — `allow-drm-capture`, `id-whitelist`, `allow-kcp-congestion-control` — carry `'added_in' => '1.8.0', 'added_on' => '2026-11-24'`)
- `resources/views/admin/strategies/edit.blade.php` (`Custom: <value>` option for an unrecognised toggle/select value, text input for an unrecognised number value, the "Not a value this control offers" and `option2bool` help lines, and the one-time "Added as a built-in control" notice)
- `app/Http/Controllers/Api/V1/StrategyController.php` (docblock only — the v1 `options` map has no duplicate case and is stored verbatim; no behaviour change)
- `tests/Feature/StrategyValuePrecedenceTest.php` (NEW — 6 tests), `tests/Feature/StrategyOptionLifecycleTest.php` (a custom row naming `enable-audio` now also returns the precedence warning — intentional behaviour change)
- `docs/modernization/10-client-config-keys.md` (new §1c with the verbatim precedence rule and the Custom/notice behaviour), `README.md` (Strategies bullet), `Wiki/core/15-security.md` (delegated-admin boundary), `CHANGELOG.md` (`[Unreleased]` → `### Changed` / `### Fixed`), this log entry
**Database/API Changes:** No migration, no new routes, no wire change to the RustDesk client API. The admin save `PUT /admin/strategies/{id}` may now answer `{"warning": "..."}` where it answered `{}` (a custom row naming a built-in control); the JSON shape is unchanged. `PUT /api/v1/strategies/{id}` is untouched.
**Summary:** A value an administrator stored in a strategy always wins — including one a later release turned into a built-in control — so the editor now renders a value its control cannot express as a selected `Custom: <value>` choice (text input for numbers) and the save path re-merges it from the stored map instead of dropping it, which also stops an unrecognised full-admin-only value from making a delegated editor's unrelated save fail, while setting, changing or removing such a value is still rejected.

## [2026-11-24 23:59] - Release v1.8.0
**Agent:** rustdesk-api (Claude Opus 5.5, coordinator)
**Files Modified:**
- `config/app.php`, `tests/Feature/SmokeTest.php` (1.7.4 -> 1.8.0)
- `README.md` (stable-release link and the `RUSTDESK_API_IMAGE` example)
- `CHANGELOG.md` (`[Unreleased]` becomes `[1.8.0] - 2026-11-24` with the upgrade note; new `### Dependencies` for #73/#78/#79)
- this log entry
**Database/API Changes:** None in this commit; the release carries migration `2026_11_24_100001` (#80), run by the container entrypoint on start.
**Summary:** Release preparation only. v1.8.0 ships the MIT relicense (#77), the audit empty-body/nonce dedupe (#80), the RustDesk 1.5.x option surface incl. `allow-drm-capture` (#81) and the dependency updates (#73, #78, #79).

## [2026-11-24 22:30] - Strategy options: RustDesk 1.5.x client changes
**Agent:** rustdesk-api (Mistral Vibe, sub-agent `options`)
**Files Modified:**
- `config/strategy_options.php` (header re-pinned to rustdesk `libs/base/src/config/keys.rs` @ `a0c0963c`; new per-option `note` / `strategy_ignored_since` fields; new top-level `removed` map; `allow-drm-capture` replaces the deleted `allow-linux-headless`; `id-whitelist` + `allow-kcp-congestion-control` added; the three 1.5.3 deny-listed keys flagged)
- `app/Services/ClientConfigService.php` (`STRATEGY_IGNORED_SINCE` mirror of the client's 24-key `BLOCKED_CONFIG_OPTIONS`, `strategyIgnoredWarning()`, `allow-drm-capture` added to `FULL_ADMIN_ONLY_OPTION_KEYS`)
- `app/Models/Strategy.php` (`pushableOptions()` — stored options minus client-removed keys), `app/Services/StrategyService.php` (heartbeat pushes `pushableOptions()`), `app/Http/Controllers/Admin/ClientConfigController.php` (install script uses the same filter)
- `app/Http/Controllers/Admin/StrategyController.php` (notes/retired options to the view, `drop_retired[]` handling, `catalogKeys()` helper, `warning` in the save response), `app/Http/Controllers/Api/V1/StrategyController.php` (`warning` on update), `resources/views/admin/strategies/edit.blade.php` (option notes, "Removed upstream" block), `public/assets/js/app.js` (live form shows a server `warning` toast)
- `tests/Feature/StrategyOptionLifecycleTest.php` (new, 9 tests), `tests/Feature/StrategyCatalogTest.php` (new keys)
- `docs/modernization/10-client-config-keys.md` (re-pinned, new §1b deny-list, `allow-drm-capture` / `id-whitelist` / `allow-kcp-congestion-control` rows, `allow-linux-headless` marked removed, preset/sysinfo + builtin/local explanations), `docs/modernization/02-client-api-contract.md` (client-version table, `apiDomain`, §9.1 `/api/switch-grant`), `docs/modernization/14-deepscan-management.md` (plugin/`plugin-sign` plan dropped, #15854), `QUICKSTART.md` (1.5.1+ plain-HTTP warning sentence), `CHANGELOG.md` ([Unreleased] Added/Changed), this log entry
**Database/API Changes:** No migration. Additive API change only: `PUT /api/v1/strategies/{id}` may now include a `warning` string beside `data` when the saved options contain a key a RustDesk 1.5.3+ client strips from a server push; the admin save endpoint returns `{"warning": "..."}` instead of `{}` in the same situation.
**Summary:** The Strategy surface now matches the RustDesk 1.5.x client: `allow-drm-capture` (Linux DRM/KMS capture, full-admin only) is offered with its caveats, the two genuinely server-pushable new policy keys (`id-whitelist`, `allow-kcp-congestion-control`) are added, the three catalog keys a 1.5.3+ client refuses from a push are flagged and warn on custom entry, and the dead `allow-linux-headless` toggle is retired without touching stored data or the heartbeat payload.

## [2026-11-24 22:20] - Audit ingest: empty-body 200 + client-nonce dedupe (RustDesk 1.5.0 #15759), alarm type 10
**Agent:** rustdesk-api (Mistral Vibe, sub-agent `audit`)
**Files Modified:**
- `app/Http/Controllers/Api/AuditController.php` (`conn`/`file`/`alarm` now answer a stored event with `200` and an empty body via `stored()`; `acknowledge()` still returns the unchanged `{}` no-op for failed device binding, invalid fields, and rate limits, and remains the success shape of `PUT /api/audit`; optional `nonce` accepted on all three feeds through `NONCE_RULES` (`[A-Za-z0-9._-]{8,64}`); writes go through `storeOnce()`, which wraps the insert in a transaction and treats a `UniqueConstraintViolationException` on the nonce index as already-stored — no second row, no alarm, no webhook; a failed write returns `writeFailed()` → 200 `{"error":"Audit record could not be stored"}` after the rollback releases the nonce; `ALARM_TYPES` gains `10 => 'ID whitelist blocked connection'`; the alarm feed accepts and stores `conn_audit_ref`)
- `app/Services/AlarmService.php` (`raise()` split into `create()` — row only, so the alarm feed can dedupe it in its own transaction — and `notify()` — webhook + opt-in mail, which must not run inside that transaction; `raise()` is now create + notify for existing callers)
- `app/Models/AuditConn.php`, `app/Models/AuditFile.php`, `app/Models/Alarm.php` (`client_nonce` fillable; `conn_audit_ref` fillable on `Alarm`)
- `database/migrations/2026_11_24_100001_add_client_nonce_to_audit_tables.php` (NEW — nullable `client_nonce` varchar(64) plus `unique(peer_id, client_nonce)` on `audit_conns` and `alarms`, `unique(from_peer, client_nonce)` on `audit_files`; `alarms.conn_audit_ref` nullable; explicit index names; `down()` drops index then column)
- `tests/Feature/AuditNonceDedupTest.php` (NEW — 11 tests: empty-body 200 on all three feeds with `Content-Length: 0`; nonce persisted per table; retried conn/file/alarm nonce stores one row and repeats no alarm, `mail_logs` row, or `webhook_deliveries` row; same nonce from another device is its own record; no-nonce path unchanged; failed write answers the retryable error and releases the nonce, verified by throwing from `AuditConn::created()` so the INSERT ran and was rolled back; garbage nonce dropped; alarm type 10 label; `conn_audit_ref` stored)
- `tests/Feature/AuditIngestionSecurityTest.php`, `tests/Feature/ApiResponseTest.php` (the success paths now assert an empty body — the rate-limit test distinguishes the stored first event from the `{}`-no-op second; `test_audit_endpoints_return_objects` renamed to `..._acknowledge_with_an_empty_body`)
- `docs/modernization/02-client-api-contract.md` (new §8.2: 1.5.0 retry/nonce contract with upstream `connection.rs` line references, upstream `1.4.9` proof that the body is ignored, the response table, uniqueness-scope and rate-limit-headroom reasoning; §8 trust-boundary paragraph now points at it), `docs/modernization/16-response-contract.md` (rows 25–27), `Wiki/core/15-security.md` (Audit Ingestion Boundary), `CHANGELOG.md` (`[Unreleased]` → `### Fixed`), this log entry
**Database/API Changes:** Migration `2026_11_24_100001` (additive, nullable columns + two unique indexes; no backfill). Wire change: `/api/audit/conn`, `/api/audit/file`, `/api/audit/alarm` answer a stored event with `200` and an empty body (was `{}`), and accept the optional `nonce` / alarm `conn_audit_ref`. Rejection shapes and `PUT /api/audit` are unchanged.
**Summary:** RustDesk 1.5.0 (#15759) turned audit ingestion into a retried, deduplicated protocol — a per-record `nonce` in every body, success defined as a 2xx with an empty body, retries at 10 s/30 s inside a 120 s deadline — so our `{}` acknowledgement made every record post three times and stored up to three rows, each repeating its alarm, mail, and webhook. The three feeds now acknowledge stored events with an empty 200, persist the nonce in a nullable `client_nonce` guarded by a unique index scoped to the reporting device, treat a repeated nonce as already stored (one row, no second side effect), release the nonce when the write fails and tell the client to retry with 200 `{"error":…}`, and label `AlarmAuditType::IdWhitelist = 10` while storing the `conn_audit_ref` its whitelist alarms carry. Identity binding and the rate limits still run before the dedupe write, so a duplicate cannot be probed across devices.

## [2026-11-24 22:15] - Dependabot: hold the PHP minor line
**Agent:** rustdesk-api (Mistral Vibe, sub-agent `deps2`)
**Files Modified:**
- `.github/dependabot.yml` (docker entry: `php` ignore for `version-update:semver-minor` **and** `semver-major`, plus a header note), this log entry
**Database/API Changes:** None.
**Summary:** Dependabot opened #76 for `php:8.6.0RC7-cli-bookworm` because the docker ecosystem only ignored semver-major, so a release candidate of a new minor passed the filter. The `php` dependency now holds its minor line as well (a new minor needs the extension set, `php.ini` and the image tag suffix re-validated by hand) while patch releases on `8.5.x` still arrive; pre-releases of a *patch* release cannot be filtered in this ecosystem (dependabot-core#15154: only Bundler-style `versions` operators are accepted and the pre-release suffix is discarded) and are closed by hand. The file parses as `version: 2` with 5 update entries and no `versions` glob anywhere.

## [2026-11-24 22:20] - jQuery 3.8.0 and the admin vendor assets
**Agent:** rustdesk-api (Mistral Vibe, sub-agent `deps2`)
**Files Modified:**
- `package.json`, `package-lock.json` (jquery `3.7.1` -> `3.8.0`; the dependabot bump from #74)
- `public/assets/vendor/jquery/jquery.min.js`, `public/assets/vendor/THIRD_PARTY_NOTICES.txt` (`npm run build:vendor` output — #74 changed the lockfile but not the checked-in copies, which is what turned `JS lint + vendor integrity` red), this log entry
**Database/API Changes:** None.
**Summary:** Completes the jQuery 3.8.0 bump: the admin UI loads the copy of `node_modules/jquery/dist/jquery.min.js` under `public/assets/vendor/`, so the lockfile change alone leaves the served file (and the third-party notice) at 3.7.1. The regenerated copies pass `check:vendor` (`Verified 20 checked-in admin vendor files`) and `lint:js`, and the container e2e profile (Blade + jQuery admin) is green with them: **71 passed / 21 skipped / 0 failed**. 3.8.0's behaviour changes were checked against our code first: we only toggle `hidden` with `.prop()` (never `.attr()`), use no `jQuery.expr[":"]`/`expr.filters`, no jQuery-object `push`/`sort`/`splice`, and `jquery/jquery.min.js` is the only jQuery file we serve.

## [2026-11-24 19:30] - Licence: relicense to MIT and remove the CLA
**Agent:** rustdesk-api (Mistral Vibe, sub-agent `mit`)
**Files Modified:**
- `LICENSE` (AGPL-3.0 text replaced with the standard MIT License text, `Copyright (c) 2026 Gigaion LLC`)
- `composer.json`, `web-client/package.json` (`"license"` → `MIT`), `.github/workflows/ci.yml` (`org.opencontainers.image.licenses=MIT` in the `docker/metadata-action` labels)
- `README.md` (License section: MIT + plain-language note; Trademark section's last sentence now says MIT), `CONTRIBUTING.md` (CLA section replaced by an inbound = outbound statement), `web-client/README.md` (licence line), `DevOps/plans/web-client-implementation.md` (licence decision line)
- `.github/workflows/cla.yml`, `CLA.md` (deleted), `CHANGELOG.md` (new `[Unreleased]` → Changed entry), this log entry
**Database/API Changes:** None. No migration, no wire-protocol change, no version bump.
**Summary:** Per the maintainer decision of 2026-11-24 the project moves from AGPL-3.0-or-later to MIT: the licence text is the stock MIT text, repository and npm metadata plus the published image metadata declare MIT, the contributor assignment agreement and its workflow are removed (the signature record on the `cla-signatures` branch is kept as the historical record of the one outside contribution, #67, and is not touched by this change), and `CONTRIBUTING.md` now states the inbound = outbound rule in one sentence. Historical records (`CHANGELOG.md` release entries, `DevOps/logs/version-history.md`, older entries in this log, `docs/releases/*`) still describe the licences those releases shipped under and were deliberately left unchanged.

## [2026-11-24 07:10] - v1.7.4 release commit (fully qualified DNS lookups for OIDC/webhook egress)
**Agent:** rustdesk-api (Mistral Vibe, sub-agent `dnsfix`)
**Files Modified:**
- `CHANGELOG.md` (new `[1.7.4]` entry: Fixed), `README.md` (stable-release link, `RUSTDESK_API_IMAGE` example), `config/app.php` and `tests/Feature/SmokeTest.php` (`1.7.3` → `1.7.4`), this log entry
**Database/API Changes:** None. No migration between v1.7.3 and this commit; `/api/version` reports `1.7.4`.
**Summary:** Prepares the v1.7.4 tag the same way 1.7.1–1.7.3 were prepared (version strings + CHANGELOG only, no behaviour change) on top of the DNS search-domain fix described in the entry below. Gates re-checked in the toolchain after the bump: `pint --test` clean, PHPStan L5 clean, `Tests\Feature\SmokeTest` green with `/api/version` = `1.7.4`.

## [2026-11-24 07:05] - OIDC/webhook DNS lookups were not fully qualified (search-domain expansion pinned)
**Agent:** rustdesk-api (Mistral Vibe, sub-agent `dnsfix`)
**Files Modified:**
- `app/Services/OidcDnsResolver.php`, `app/Services/WebhookDnsResolver.php` (look up `rtrim($name, '.').'.'` for `dns_get_record()` and `gethostbynamel()`; ignore an answer whose own owner name is not the queried name; `records()`/`switchAddresses()` protected seams; comments explaining the trailing dot)
- `tests/Unit/DnsResolverSearchDomainTest.php` (new: qualification, dropped search-domain expansion, genuine CNAME chain followed, A/AAAA/switch union; both resolvers, no network)
**Database/API Changes:** None.
**Summary:** v1.7.3's guards resolved `accounts.google.com` unqualified, so with `search pve.gigaion.com` and `options ndots:0` the CNAME query retried as `accounts.google.com.pve.gigaion.com`, matched the `*.gigaion.com` wildcard, and returned a CNAME to our own WAN address; the resolver unioned that address, `sort(..., SORT_STRING)` picked it as `[0]`, and TLS failed with "unrecognized name" — every OIDC discovery and webhook delivery to a host without a CNAME was broken. Lookups are now absolute (trailing root dot), and an answer whose owner name differs from the queried host is dropped, so a search-domain expansion can neither contribute an address nor be followed as a CNAME. Verified in the toolchain (`pint --test` 330 files clean, PHPStan L5 207 files clean, PHPUnit 760 tests / 4178 assertions green) and on ai-dev1: `resolve('www')` (a name only the search domain can answer) returned `["172.67.215.71","104.21.24.10", …]` from origin/main and `[]` after the fix, while `accounts.google.com`, `github.com`, `www.github.com`, `www.php.net` and `localhost` resolve identically before and after. Sign-in and webhook tests unchanged and green.

## [2026-11-24 06:26] - v1.7.3 release commit (OIDC/webhook Guzzle 8.2 fix, PHP 8.5.13 runtime)
**Agent:** rustdesk-api (Mistral Vibe, sub-agent `release`)
**Files Modified:**
- `CHANGELOG.md` (new `[1.7.3]` entry: Security / Fixed / Dependencies), `README.md` (stable-release link, `RUSTDESK_API_IMAGE` example), `config/app.php` and `tests/Feature/SmokeTest.php` (`1.7.2` → `1.7.3`), this log entry
**Database/API Changes:** None. No migration between v1.7.2 and this commit; `/api/version` reports `1.7.3`.
**Summary:** Prepares the v1.7.3 tag the same way 1.7.1/1.7.2 were prepared (version strings + CHANGELOG only, no behaviour change): the release ships #67 (OIDC sign-in and webhook delivery no longer rejected by Guzzle 8.2 since the SSRF guards now use Guzzle request options), #69/#51 (client-config renamed-installer fix + enrolment docs), the PHP 8.5.13 security release with the nginx DSA-6642-1 rebuild, and the November dependency refresh (#65, #55, #70, #68). Gates in the toolchain: `pint --test` clean (329 files), PHPStan L5 clean (207 files), PHPUnit green; runtime image built and checked (`php -v` 8.5.13, `nginx-light` 1.22.1-9+deb12u11).

## [2026-11-24 05:44] - Dependency refresh: base images, Composer/Node/Playwright pins, npm group
**Agent:** rustdesk-api (Mistral Vibe, sub-agent `maint`)
**Files Modified:**
- `docker/Dockerfile.toolchain`, `docker/Dockerfile.runtime` (PHP 8.5.13 CLI + FPM, Composer 2.11.2, php-extension-installer 2.13.3, Node 24.22.3, playwright@1.65.1)
- `docker-compose.yml`, `docker-compose.dev.yml`, `docker/compose.toolchain.yml`, `docker/compose.performance.yml`, `examples/full-stack.docker-compose.yml`, `.github/workflows/ci.yml`, `scripts/ci-runtime-smoke.sh`, `README.md` (mariadb:11.8.9 index digest)
- `docker/compose.toolchain.yml` (Mailpit v1.34.0), `docker/compose.performance.yml`, `.github/workflows/ci.yml`, `tests/Performance/README.md` (k6 1.8.3)
- `package.json`, `package-lock.json`, `public/assets/vendor/{THIRD_PARTY_NOTICES.txt,licenses/bootstrap.txt,bootstrap/bootstrap.min.css,bootstrap/bootstrap.bundle.min.js}`
- `docker/README.md` ("Current pins" table rewritten from the Dockerfiles/Compose files, "Updating a pin" examples re-pinned)
**Database/API Changes:** None. No app version bump: the release decision stays with the maintainer.
**Summary:** Replaced the open Dependabot PRs (#25, #27, #31, #39, #40, #54, #62, #63, #64, #66) with one branch of digest-pinned bumps; the npm group also gets the regenerated admin vendor assets and the matching `playwright@1.65.1` toolchain pin, so `check:vendor` and the documented `--profile e2e` container path both work again.

## [2026-11-24 05:24] - Fix #51: renamed installer emitted a filename Windows cannot create
**Agent:** rustdesk-api (Mistral Vibe)
**Files Modified:**
- `app/Services/ClientConfigService.php` (installerFilename: drop `api=`, add the `,` terminator; new `installerFilenameProblems()`)
- `app/Http/Controllers/Admin/ClientConfigController.php`, `resources/views/admin/client_config/index.blade.php` (refuse + explain an impossible filename; honest About-vs-Network help text)
- `tests/Feature/ClientConfigTest.php` (format assertion updated; Windows-name validity, duplicate-suffix, problem-reporting and page-warning tests; local reimplementation of the client's comma parser)
- `QUICKSTART.md` (client rollout + "devices do not appear" enrolment section), `docs/modernization/11-client-feature-opportunities.md` (filename caveat note)
**Database/API Changes:** None. The generated installer filename changes shape (`rustdesk-host=…,key=…,relay=…,.exe`) — it is admin-UI output, not part of the client wire protocol.
**Summary:** Issue #51 reported that a renamed installer shows its values in the client's About box but leaves Settings → Network empty, and that devices never appear in the dashboard. Upstream (`rustdesk/rustdesk` master `51f9439`, tags 1.4.9/1.5.3) shows the About-vs-Network split is client design (`get_license()` vs `ServerConfig.fromOptions`; options are only written by `install_me()`), but our generator had a real bug: it embedded `api=https://…` in the filename, and `:`/`/` are invalid in Windows file names, so the name the panel offered could not be created. The generator now omits the API server (the client derives `http://<host>:21114`), always ends with the comma terminator the client's parser documents, and refuses to emit a filename when a value (e.g. a base64 key containing `/`) cannot live in one — replacing it with a warning plus the config-string/`--config` alternatives. Device visibility was traced to the shipped enrolment defaults (`RUSTDESK_REQUIRE_DEPLOYMENT=true` + `RUSTDESK_AUTO_REGISTER=false` reject unknown devices without creating a row, so neither Devices nor Pending Devices can show them) and is now documented with the `--deploy`/`--assign` commands. Verified in the toolchain: `pint --test` clean (329 files), PHPStan L5 clean, PHPUnit 36 tests / 282 assertions green (ClientConfig + device-enrolment/telemetry/strategy suites).

## [2026-11-23 22:10] - CLA bot: store signatures on a `cla-signatures` branch
**Agent:** rustdesk-api (Claude Opus 5.5)
**Files Modified:**
- `.github/workflows/cla.yml` (signatures now go to `signatures/rd-api-server.json` on the unprotected `cla-signatures` branch of this repo via the workflow token; no separate repo or PAT; action pinned to the v2.6.1 commit; owner allowlisted)
- `CONTRIBUTING.md` (how signing works: one reply with the sign phrase)
**Database/API Changes:** None.
**Summary:** The `cla` check failed on every pull request: the workflow pointed at a separate signatures repository and a PAT that were never created, so the bot accepted a contributor's sign comment but could not save it ("Resource not accessible by integration"), and nothing was recorded. The workflow now writes to a dedicated branch of this repository with `contents: write`, which is the stock CLA Assistant Lite setup. The record holds only data already public on the pull request (login, user id, comment id, time, PR number). The branch was seeded with the signature jb2barrels posted on #67 (comment 7117406916). The workflow never checks out pull request code, so the write token is not exposed to it.

## [2026-09-28 22:30] - v1.7.0 security hardening (adversarial review fixes F1–F10)
**Agent:** rustdesk-api (Claude Opus 5.5)
**Files Modified:**
- F1 presets: `app/Http/Controllers/Api/SystemController.php`, `app/Models/Device.php`, `database/migrations/2026_09_28_100001_add_presets_applied_at_to_devices_table.php`
- F3 scope: `app/Services/{AdminScopeService,DeploymentService,ClientConfigService}.php`, `app/Http/Controllers/Admin/StrategyController.php`, `app/Http/Controllers/Api/V1/StrategyController.php`
- F2 OIDC approval: `app/Services/OauthService.php`, `app/Http/Controllers/Api/OauthController.php`, `app/Models/OauthSession.php`, `resources/views/oidc/confirm.blade.php`, `routes/api.php`, `app/Providers/AppServiceProvider.php`, `docker/nginx.conf.template`, `database/migrations/2026_09_28_100002_add_approval_to_oauth_sessions_table.php`
- F5 at rest: `app/Models/{AuthToken,DeployToken,AddressBookPeer}.php`, `app/Http/Middleware/RustAuth.php`, `app/Http/Controllers/Admin/DeployTokenController.php`, `resources/views/admin/deploy_tokens/index.blade.php`, `config/rustdesk.php`, `.env.example`, `docker-compose{,.dev}.yml`, migrations `2026_09_28_100003_hash_client_and_deploy_tokens.php`, `2026_09_28_100004_encrypt_address_book_peer_secrets.php`
- F4 viewer: `web-client/src/ui/viewer.js`, `app/Http/Controllers/Admin/WebClientController.php`, `resources/views/admin/web_client/remote.blade.php`, `docker/nginx.conf.template`
- F6/F8 login: `app/Support/LoginThrottle.php`, `app/Http/Controllers/Api/LoginController.php`, `app/Http/Controllers/Admin/AuthController.php`
- F7 console email: `app/Http/Controllers/Admin/TwoFactorController.php`, `resources/views/admin/two_factor/challenge.blade.php`
- F9 TOTP replay: `app/Services/TwoFactorService.php`, `app/Models/User.php`, `database/migrations/2026_09_28_100005_add_two_factor_last_counter_to_users_table.php`
- F10 headers: `app/Http/Middleware/SecurityHeaders.php`, `bootstrap/app.php`, `web-client/README.md`
- Tests: `tests/Feature/{SysinfoPresetSecurity,DevicePresetWindowMigration,DelegatedAdminScopeSecurity,OidcDeviceApproval,CredentialAtRest,CredentialAtRestMigration,LoginHardening,ConsoleEmailVerification,TotpReplay,SecurityHeaders}Test.php` (new); adjusted `OidcPkceTest`, `OidcDestinationSecurityTest`, `WebClientTest`, `AdminRecoveryCommandTest`, `PasswordCredentialRevocationTest`, `SsoRoleMappingTest`, `SmokeTest`, `tests/TestCase.php`
- Docs: `docs/releases/v1.7.0.md`, `CHANGELOG.md`, `README.md`, `Wiki/core/15-security.md`, `docs/modernization/{02-client-api-contract,08-build-log,09-port-status}.md`, `config/app.php`
**Database/API Changes:** Five migrations (devices.presets_applied_at; oauth_sessions approval columns; auth/deploy tokens → `token_hash` digests with in-place hashing of existing rows, oauth_sessions keyed by digest + encrypted `auth_body`; address_book_peers password/hash encrypted; users.two_factor_last_counter). New non-client route `POST /api/oidc/confirm`. No client `/api/*` path or JSON key changed. `/api/version` reports `1.7.0`.
**Summary:** Implemented the security-review fixes without changing the client wire protocol: enrollment-only sysinfo presets, delegated-admin scope on strategies and deploy tokens, OIDC device sign-in approval page, hashed tokens and encrypted peer secrets (existing tokens keep working), standalone viewer 404 + fail-closed encryption, per-account login ceiling with IPv6 /64 buckets, no pre-password state disclosure, console email verification, single-use TOTP and console security headers; `TRUSTED_PROXIES=*` default left intact (docs expanded).

## [2026-09-28 20:30] - v1.6.3 security maintenance: patched dependencies and base images
**Agent:** rustdesk-api (Claude Opus 5.5)
**Files Modified:**
- `composer.lock`, `package-lock.json`
- `docker/Dockerfile.runtime`, `docker/Dockerfile.toolchain`, `docker-compose.yml`, `docker-compose.dev.yml`, `docker/compose.toolchain.yml`, `docker/compose.performance.yml`, `examples/full-stack.docker-compose.yml`, `scripts/ci-runtime-smoke.sh`, `.github/workflows/ci.yml`
- `.github/dependabot.yml` (new)
- `config/app.php`, `tests/Feature/SmokeTest.php`, `CHANGELOG.md`, `README.md`, `docker/README.md`, `tests/Performance/README.md`, `docs/releases/v1.6.3.md`
**Database/API Changes:** None. `/api/version` reports `1.6.3`.
**Summary:** Quarterly audit found published advisories against shipped `league/commonmark` 2.8.2
and `guzzlehttp/guzzle` 7.12.1 / `psr7` 2.12.1; updated those plus `laravel/framework` to 13.33.0
(`composer update -W` on the four packages only), ran `npm audit fix` (dev-only), and moved the
digest-pinned bases to PHP 8.5.11, MariaDB 11.8.9 and Node 24.21.0. Added Dependabot. PHPUnit (699),
Pint and PHPStan green in the toolchain; `TRUSTED_PROXIES=*` compose default left as-is (intentional).

## [2026-08-17 21:05] - Released v1.6.2: click and cursor agree by construction
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `web-client/src/input/{mouse,controller}.js`, `web-client/src/ui/viewer.{js,html}`
- `web-client/src/workers/session.worker.js`, `web-client/src/session/client.js`
- `web-client/test/conformance/input.test.js`, `web-client/e2e/browser.spec.mjs`
- `config/app.php`, `tests/Feature/SmokeTest.php`, `CHANGELOG.md`, `README.md`, `docs/releases/v1.6.2.md`
**Database/API Changes:** None. `/api/version` reports `1.6.2`.
**Summary:** Published v1.6.2 at manifest digest
`sha256:f3ee79d76afaacd31992b11a02a58b1418844c4cc7e30fb9336acbe410832fb3`. The operator reported
clicks not landing where the pointer showed. Found by inspection rather than reproduction: cursor
rendering mapped peer position onto the video with the measured ratio `video.width / display.width`
(added in 1.4.x), while `toVirtualDesktop` mapped clicks back by dividing by `DisplayInfo.scale`.
Two independent derivations of one relationship; inverses only when `scale == display.width /
video.width`. Input is now the literal inverse of the drawing, so they cannot diverge whatever a
platform means by `scale`, and the no-op case (video size == display size) is pinned separately so
already-correct deployments cannot acquire an offset. Also added what makes this reportable: a
remote-cursor toggle and a pointer line in the stats overlay showing both coordinate spaces and the
display/video geometry. **Not verified against a live peer** — the test machine is sending no video
frames (established in 1.6.1 as machine state, not a regression), so this rests on construction and
tests. Recorded as such in the release notes and here rather than implied.

## [2026-08-17 20:20] - Released v1.6.1: visible pointer, cancellable connection
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `web-client/src/ui/viewer.{js,html}`, `web-client/src/session/{machine,client}.js`, `web-client/src/workers/session.worker.js`
- `app/Services/WebClientDiagnosticsService.php`, `app/Http/Controllers/Admin/WebClientController.php`
- `README.md`, `.env.example`, `examples/simple.docker-compose.yml` (new)
- `tests/Feature/WebClientTest.php`, `web-client/e2e/browser.spec.mjs`, `web-client/test/conformance/session.test.js`
- `config/app.php`, `tests/Feature/SmokeTest.php`, `CHANGELOG.md`, `docs/releases/v1.6.1.md`
**Database/API Changes:** None. `/api/version` reports `1.6.1`.
**Summary:** Published v1.6.1 at manifest digest
`sha256:9dac880e4e441d480dcc13f23e9bd82b06467f43e14849d8d57cebe4af092ea7`. **The cursor bug needed
two fixes, and the obvious one alone would not have worked:** the peer sends no cursor unless asked
(`show_remote_cursor` at login), but it also suppresses cursor-position updates toward whoever is
sending input — so even with a remote cursor, a controlling operator sees one that lags or stops.
Since the viewer also hid the local pointer, there was nothing to aim with. The rule is now: local
pointer always visible while controlling, hidden only while watching and only once a remote one is
drawn. Cancel was added for the negotiation window, with an abort flag so the deliberate close is
not classified as a transient transport drop and reconnected. Endpoint validation closes the
diagnostics gap that let `RUSTDESK_WS_ID_URL=rustdesk-hbbs:21118` report as healthy — the operator's
second deployment hit exactly that. **Versioning corrected mid-flight:** this was initially prepared
as 1.7.0 and the operator challenged it; by the policy in version-history.md it is fixes and
documentation, so a patch. **Verification honesty:** the live peer sent a cursor but no video, which
initially looked like a regression from the login-option change; running the previous published
release against the same peer minutes apart showed identical behaviour, establishing it as machine
state. The codec was also round-tripped directly to rule out the new login field breaking encoding.
Cursor, cancel, identity retention and encryption were confirmed against the published image; video
was not re-confirmed today and is recorded as such in the release notes.

## [2026-08-17 03:20] - Released v1.6.0: version on screen, redacted support report
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `app/Services/{LogRedactor,SupportReportService}.php` (new), `app/Http/Controllers/Admin/SupportController.php` (new)
- `resources/views/admin/support/index.blade.php` (new), `resources/views/admin/partials/sidebar.blade.php`, `public/assets/css/theme-dark.css`, `routes/web.php`
- `tests/Unit/LogRedactorTest.php` (new), `tests/Feature/SupportReportTest.php` (new)
- `config/app.php`, `tests/Feature/SmokeTest.php`, `CHANGELOG.md`, `README.md`, `docs/releases/v1.6.0.md`
**Database/API Changes:** None. `/api/version` reports `1.6.0`. Two new admin routes, `admin.support`
and `admin.support.download`, both behind `permission:settings.view`.
**Summary:** Published v1.6.0 at manifest digest
`sha256:9f521a2fad39ed25176d0151751de8ec95f28a6595889313842a8ea65514d970`. The version now sits in
the sidebar footer on every page, and a support report assembles everything a maintainer usually has
to ask for into one paste, redacted before it can leave the machine. Design points worth keeping:
placeholders are consistent per value (`<host-1>` twice means one host twice), because a report
nobody can reason from is one nobody will ask for; secret-by-name values are never read in order to
be hidden, only their presence reported; and the finished text is shown before it can be downloaded,
because redaction is a reduction in what escapes rather than a guarantee. **Method note:** the unit
tests were green and the output was still wrong. Generating a real report against a running container
and reading it found two defects — a harmless `production.DEBUG:` pair whose value consumed a
following `DB_PASSWORD=hunter2` whole, so the password shipped; and a kernel release
(`6.6.87.2-microsoft-standard`) replaced as a valid IPv4 address, deleting the platform information
the line carried. Both pinned. For a redactor specifically, treat a green suite as insufficient
evidence: the failure is silent and the consequence is publishing an operator's infrastructure.
Verified again from the published image with passwords, a key, a peer id, an email, a customer
hostname and two addresses seeded into the log — none survived, all diagnostic content did.

## [2026-08-17 02:40] - Released v1.5.0: searchable pickers and a multi-value combobox
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `public/assets/js/app.js` (multi-value combobox), `public/assets/css/theme-dark.css` (chips, existing tokens)
- `resources/views/admin/{admin_roles/_form,groups/edit,device_groups/edit,users/create,users/edit,users/index,web_client/remote}.blade.php`
- `app/Http/Controllers/Admin/{WebClient,Group,AdminRole,DeviceGroup,User,Device}Controller.php`, `routes/web.php`
- `tests/Feature/{ComboboxPickerTest,WebClientTest,ServerKeyTest}.php`
- `CLAUDE.md` (the rule), `config/app.php`, `CHANGELOG.md`, `README.md`, `docs/releases/v1.5.0.md`
**Database/API Changes:** None. `/api/version` reports `1.5.0`. Two new admin search routes,
`admin.remote.search` and `admin.groups.search`.
**Summary:** Published v1.5.0 at manifest digest
`sha256:5b853a9e93e82a7e6ef24af656384319335b1c7434f234dedc92dab64eb53d99`. An audit of all 43 selects
under `resources/views/admin` found the device and user pickers already searchable — the exposure was
concentrated in the group pickers, which a directory-synced deployment fills with thousands of rows.
The combobox gained multi-value support so the three remaining multi-selects could convert, and it
emits whichever submission shape the form already used, so no controller or validation rule changed
and the conversion cannot silently save something different. Two defects surfaced from the audit:
`AdminRoleController` ran `Group::orderBy('name')->get()` completely unscoped, naming every group in
the deployment to a delegate confined to one; and every device-index load fetched every in-scope
user and rendered none, left behind when that picker became a combobox. **Process failure worth
recording:** the first half of this work was pushed, CI failed, and v1.5.0 was tagged on top without
checking the run — caught only while monitoring the release. The cause was my own test, which set
`putenv()`/`$_ENV` to exercise the RUSTDESK_KEY fallback; whether `env()` observes those depends on
how the Env repository was built, so it passed locally and silently did not in CI. Rewritten against
`Env::getRepository()`. Nothing had been published under the failed tag (the quality gate precedes
the publish job; no image, no release, `latest` unmoved), so the tag was repointed rather than a
version number burned. Verified in a browser against the published image: search, select, duplicate
refused, chip removed, form submitted, saved row read back from the database.

## [2026-08-17 01:20] - Released v1.4.6: the shipped examples name the right key
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `docker-compose.yml`, `docker-compose.dev.yml`, `examples/full-stack.docker-compose.yml`, `.env.example`, `QUICKSTART.md`
- `config/app.php`, `tests/Feature/SmokeTest.php`, `CHANGELOG.md`, `README.md`, `docs/releases/v1.4.6.md`
**Database/API Changes:** None. `/api/version` reports `1.4.6`.
**Summary:** Documentation and examples only. 1.4.5 made it impossible for the server to hand out a
private key; this addressed why one was configured. The shipped Compose files and `.env.example` are
what an operator copies, and they were the last place naming `RUSTDESK_KEY` with no indication of
which half of the pair it wants — while `.env.example` omitted the ID server, relay, API server and
key entirely, so there was nothing to check a guess against and the two candidate files sit side by
side with near-identical names. They now name `RUSTDESK_PUBLIC_KEY` and state the consequence of the
wrong one. No deployment needs to change: the Compose files read the new name and fall back to
`RUSTDESK_KEY`, verified with `docker compose config` in all four combinations. The Compose files
also passed none of the four WebSocket settings through, so the browser remote desktop could not be
configured from them at all; the full-stack example now wires the container-carried transport and
comments out the 21118/21119 publications that become unnecessary.

## [2026-08-17 00:45] - Released v1.4.5: the server cannot hand out a private key
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `app/Services/ServerKeyService.php` (new), `app/Services/WebClientDiagnosticsService.php`
- `app/Http/Controllers/Admin/{WebClientController,ClientConfigController}.php`, `config/rustdesk.php`
- `tests/Feature/ServerKeyTest.php` (new), `tests/Feature/WebClientTest.php`
- `README.md`, `docs/web-client-deployment.md`, `resources/views/admin/web_client/diagnostics.blade.php`
- `config/app.php`, `tests/Feature/SmokeTest.php`, `CHANGELOG.md`, `docs/releases/v1.4.5.md`
**Database/API Changes:** None. `/api/version` reports `1.4.5`. New env `RUSTDESK_PUBLIC_KEY` and
`RUSTDESK_PUBLIC_KEY_FILE`; `RUSTDESK_KEY`/`RUSTDESK_KEY_FILE` retained as permanent aliases.
**Summary:** Published v1.4.5 at manifest digest
`sha256:ef622af00af85e3f976973d0bd7ffcb95b8cfd649b9c544948c9d1b08616b62c`. Prompted by the operator
asking the right question — is there anywhere the API server needs the private key? A grep settled
it: no signing call exists anywhere in the application, and `rustdesk.key` is read in exactly two
places, both of which distribute it. So the private half has no legitimate use here, and the server
should be incapable of passing it on. `ServerKeyService` now mediates both paths and yields only the
public half, deriving it from a 64-byte value rather than refusing, because hbbs rejects a private
key anyway and a working deployment plus a loud diagnostic beats a broken one plus a puzzle. A value
that is neither 32 nor 64 bytes of base64 is dropped rather than distributed. Also added
`RUSTDESK_PUBLIC_KEY` at the operator's suggestion, keeping `RUSTDESK_KEY` working indefinitely —
that name is the ecosystem convention and breaking it fails silently, since an unset key disables
peer verification without raising anything, which is the worst possible upgrade regression.
**Operator action still outstanding:** their deployment held the private key, so it has been
distributed to every client that fetched a configuration and the pair must be rotated; correcting
the setting does not undo that.

## [2026-08-16 21:30] - Released v1.4.4: remote desktop verified against a live peer
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `app/Http/Controllers/Admin/WebClientController.php` (<base> injection, ASSET_BASE constant)
- `app/Services/WebClientDiagnosticsService.php` (server key half detection)
- `tests/Feature/WebClientAssetsTest.php`, `tests/Feature/WebClientTest.php`
- `config/app.php`, `tests/Feature/SmokeTest.php`, `CHANGELOG.md`, `README.md`, `docs/releases/v1.4.4.md`
**Database/API Changes:** None. `/api/version` reports `1.4.4`.
**Summary:** Published v1.4.4 at manifest digest
`sha256:8b3561625c8d09bec29c2912fb2fd7cfb371a22ed43209322fdefa7f3e2d6254`. **The feature now
demonstrably works**: a live session was driven through the published image against peer 345890346 —
rendezvous, relay, encrypted handshake, login, H.265 1920x1080, frames received equal to frames
painted, four monitors enumerated, view-only so no input was ever sent. The last fault was that the
viewer's HTML is served from an application route while its `src="./viewer.js"` resolves against
that route, so one 404 stopped the entire module graph; a `<base>` fixes it, and the trailing slash
`asset()` strips is load-bearing — without it the identical failure recurs from a base that looks
correct, which was caught only by re-checking in a browser rather than assuming. **Method note that
matters more than the fix:** three releases were spent diagnosing this from source reading, and it
took ten minutes once a throwaway stack was stood up on http://localhost (a secure context needing
no TLS) and the page was inspected in a real browser. When a page behaves as though its scripts did
not run, stand it up and look. Also found, while configuring that stack from the operator's own
compose: their `RUSTDESK_KEY` holds the 64-byte Ed25519 PRIVATE key rather than the 32-byte public
one — confirmed because its last 32 bytes equal the key their client uses. That publishes the key
proving the server's identity to every client that fetches a configuration, and hbbs refuses it
outright. The diagnostics page now detects it, prints the correct public key, and says to rotate the
pair; the operator was told to rotate, since the value also appeared in chat. **Verification stack
was torn down afterwards.**

## [2026-08-16 20:30] - Released v1.4.3: the published viewer never ran
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `web-client/scripts/install-assets.mjs`, `docker/Dockerfile.runtime` (preserve the source layout)
- `app/Http/Controllers/Admin/WebClientController.php`, `app/Services/WebClientDiagnosticsService.php`, `scripts/ci-runtime-smoke.sh`, `web-client/README.md` (path moved to `src/ui/`)
- `tests/Feature/WebClientAssetsTest.php` (new), `tests/Feature/WebClientTest.php` (non-destructive teardown)
- `config/app.php`, `tests/Feature/SmokeTest.php`, `CHANGELOG.md`, `README.md`, `docs/releases/v1.4.3.md`
**Database/API Changes:** None. `/api/version` reports `1.4.3`. The viewer moved to `/assets/webclient/src/ui/viewer.html`.
**Summary:** Published v1.4.3 at manifest digest
`sha256:57e2bfce387c3b64212ded67b6937751e8776c2188ff899bac4e934a3720ba99`. **This is the root cause
of the symptom reported across 1.4.0-1.4.2** and the thing I twice failed to diagnose from
reasoning: the published copy flattened `src/*` to the document root while leaving `vendor/` a
sibling, so `../vendor/...` and `../../vendor/...` each resolved one directory too high, into
`/assets/vendor/` where the console's own Bootstrap and jQuery live. The browser 404ed on the first
vendored import and a failed import takes the whole module graph with it — so no script ran at all
and the viewer was bare HTML, which is exactly why it offered a manual connection form on a page
whose `window.RD_CONFIG` was present and correct two lines above. Earlier attempts to explain it
from the PHP side were looking in the wrong layer; the evidence that settled it was resolving every
published import against the filesystem, which takes one command and should have been the first
thing tried. **Lesson recorded:** when a page behaves as though its scripts did not run, check that
its scripts can load before auditing what they would have done. The layout now matches the source in
both the publisher and the image build; the publisher clears its whole target first, since removing
only the trees it writes stranded the old flattened copy at paths nothing serves. Two tests close
the seam — every published import resolved the way a browser resolves it, and the published copy
asserted byte-identical to the source — and the browser suite now covers the shipping layout for
free, because tools/serve.mjs serves the package root and that is the shape being published. Also
fixed the feature suite deleting the published viewer on every run: its stub tested a path that had
moved, so it always believed the assets were absent, and its teardown removed the entire tree.
**Not verified:** a full session against a live peer through the published copy.

## [2026-08-16 19:40] - Released v1.4.2: Remote control screen; no accidental connections
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `resources/views/admin/web_client/remote.blade.php` (new), `show.blade.php` (deleted), `diagnostics.blade.php`
- `app/Http/Controllers/Admin/WebClientController.php`, `routes/web.php`, `resources/views/admin/{devices/index,partials/sidebar}.blade.php`
- `web-client/src/ui/viewer.js`, `web-client/e2e/browser.spec.mjs`
- `docker/entrypoint.sh` (view:clear before view:cache)
- `tests/Feature/WebClientTest.php`, `config/app.php`, `tests/Feature/SmokeTest.php`, `CHANGELOG.md`, `README.md`, `docs/releases/v1.4.2.md`
**Database/API Changes:** None. `/api/version` reports `1.4.2`; two new admin routes, `/admin/remote` and `/admin/remote/frame`.
**Summary:** Published v1.4.2 at manifest digest
`sha256:84d08d4c0de2724dc935dd51f56e7f512064c7f5d2bc04f1d65169c21683af61`. The operator's first real
use of the feature found what no test had: clicking Connect produced a 300x150 box asking for an ID
server, peer id and base64 key. **Cause one:** both web_client views pushed their stylesheet to
`@push('head')`, and the admin layout renders `styles` and `scripts` only — every rule was discarded
and the iframe fell back to its intrinsic 300x150. They were the only two views in the codebase
using that stack name, which is why nothing else showed it. **Cause two, not fully explained:** the
manual form was visible at all, which requires `window.RD_CONFIG` to have been absent; the injection
is verified correct in tests and in the published image, so rather than guess further, the injection
now fails loudly instead of silently degrading to the manual form, and `view:clear` was added before
`view:cache` because storage/ is a persistent volume that can carry compiled views across an image
upgrade. **Design decision, made explicit at the operator's direction:** nothing connects on its own.
Connect redirects to a new Remote control screen with the id pre-filled; auto-connect was removed
outright rather than defaulted off so no config value or URL can restore it, and a browser test loads
the viewer with both former switches set and asserts no socket opens. Remote control also accepts an
id typed by hand — a support desk gets ids over the phone — gated so that only an operator with
unrestricted device permission may reach an id outside the device list. **Not verified:** the 1.4.1
proxied WebSocket transport against a live hbbs behind a second reverse proxy, and this release's
screens have not been exercised in a browser against the operator's deployment.

## [2026-08-16 19:00] - Released v1.4.1: WebSocket transport in the container, plus diagnostics
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `docker/render-runtime-config.sh`, `docker/nginx.conf.template` (optional /ws/id and /ws/relay locations)
- `config/rustdesk.php`, `app/Http/Controllers/Admin/WebClientController.php`, `app/Services/WebClientDiagnosticsService.php`
- `resources/views/admin/web_client/{show,diagnostics}.blade.php`, `resources/views/admin/partials/sidebar.blade.php`, `routes/web.php`
- `tests/Feature/WebClientTest.php` (16 tests, the first server-side coverage of these routes)
- `config/app.php`, `tests/Feature/SmokeTest.php`, `CHANGELOG.md`, `README.md`, `docs/releases/v1.4.1.md`, `docs/web-client-deployment.md`
**Database/API Changes:** None. `/api/version` reports `1.4.1`; one new admin route, `/admin/web-client/diagnostics`.
**Summary:** Published v1.4.1 at manifest digest
`sha256:99658c5b876646fcdc8b40a7d3c7fc26b4aff391065b6cca86e590aac2429b82`. Prompted by the operator
discovering that using the 1.4.0 remote desktop required editing their reverse proxy: setting
`RUSTDESK_WS_ID_UPSTREAM` and `RUSTDESK_WS_RELAY_UPSTREAM` now makes this runtime carry the
WebSocket on the console's own hostname and certificate. Three problems were caught before release
rather than after. Nginx resolves a literal `proxy_pass` hostname once at startup and refuses to
start when it fails, so the container would not have booted when hbbs was slower to start, and
would then have pinned that address for the life of the process — resolution goes through a
variable and the container's own resolver. `X-Real-IP`/`X-Forwarded-For` are blanked toward hbbs,
because hbbs overwrites the connection address with them and keys its pending-response map on the
result. Upstream values reach a config file, so they are validated to host:port and injection was
tested and refused. Also added the diagnostics page the operator asked for, deliberately read-only:
the transport is part of the Nginx configuration rendered at startup, so a console-editable value
could not change it without a restart and the two would disagree in between. **Corrected a claim
made earlier in the session** — the release notes said the device page states plainly when a setup
step has been missed; it detected missing assets and a missing ID server but not the case an HTTPS
operator actually hits, a missing WebSocket endpoint. **Not verified:** the proxied transport
against a live hbbs behind a second reverse proxy; the likeliest remaining obstacle is an outer
proxy that does not forward Upgrade/Connection headers, which the browser probe reports. The
v1.4.0 GitHub Release page was deleted at the owner's request so its superseded setup would not be
followed; the tag, the image and `docs/releases/v1.4.0.md` remain, and the body was archived to
the session scratchpad first.

## [2026-08-16 18:20] - Released v1.4.0: browser remote desktop published
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `config/app.php`, `tests/Feature/SmokeTest.php`, `CHANGELOG.md`, `docs/releases/v1.4.0.md` (version 1.3.0 -> 1.4.0)
- `docker/Dockerfile.runtime`, `.dockerignore`, `scripts/ci-runtime-smoke.sh` (publish the viewer into the image)
- `CLA.md`, `CONTRIBUTING.md`, `.github/workflows/cla.yml` (contributor assignment agreement, draft)
- `web-client/src/session/{machine,client,notices}.js`, `web-client/src/workers/session.worker.js`, `web-client/src/ui/viewer.{js,html}`, `web-client/src/render/cursor.js`, `web-client/src/input/{mouse,controller}.js`, `web-client/src/media/codec.js`, `web-client/src/transport/ws.js`, `web-client/src/protocol/version.js`
- `web-client/test/conformance/{notices,endpoints,input,media,session}.test.js`, `web-client/e2e/browser.spec.mjs`, `web-client/jsconfig.json`
**Database/API Changes:** None. `/api/version` now reports `1.4.0`; no migration, no route or response-shape change.
**Summary:** Tagged and published v1.4.0 — AMD64/ARM64 at manifest digest
`sha256:2faa5e4cfbcd9746221e9366d2a3a56aa748280b605c1c21a3187b6e9f863cfa`, with `latest`, `1` and
`1.4` moved to it. **A release blocker was found during preparation:** the published viewer lives at
`public/assets/webclient`, which is gitignored, and nothing in the image build regenerated it — the
local copy existed only because the installer had been run by hand. A clean CI checkout has no copy,
so the image would have shipped a Connect button opening a 404, and no test could have caught it
because every PHP and browser test runs against a working tree that has the copy. The build stage now
republishes it, `.dockerignore` excludes the host copy so a local build takes CI's path, and the
runtime smoke fetches the viewer back out of the built image. Verified by pulling the published
manifest and finding all 36 files present. Also closed nine client defects that all present as "it
just stopped working": steady-state reads inherited the handshake's 20s deadline and killed idle
sessions; `MessageBox` and permission denials were decoded and dropped; Windows UAC and elevated
foreground windows silently discarded input with no explanation; the cursor ignored the mapping
between the peer's coordinate space and the canvas; scrolling flattened every event to one notch;
`markSuccess` was never called so non-consecutive glitches retired a codec; relay derivation
discarded the advertised port and `relayHost` was read by nothing; and quality "Auto" mapped to
`NotSet`, which means "leave unchanged". Gates: 253 web-client unit tests, 14 browser tests, 641 PHP
tests, Pint and PHPStan all pass. **Not verified:** macOS or Linux peers, multiple concurrent
operators, and a reverse-proxied `wss` deployment — all testing was against one local Windows peer.
`npm run typecheck` was referencing a jsconfig that did not exist; a config was added and reports a
backlog, so it is documented as a to-do list rather than a gate.

## [2026-08-15 14:40] - Plan: from-scratch browser RustDesk client (`web-client/`)
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `DevOps/vault/notes/web-client-strategy-plan.md` (encrypted vault)
**Database/API Changes:** None — planning only, no implementation code.
**Summary:** Verified against stock hbbs/hbbr source that WebSocket rendezvous (21118) and relay (21119) are unconditional since server 1.1.6, so a browser client needs no sidecar; produced a phased build plan for a from-scratch, permissively-licensed TypeScript viewer with a clean-room process (own `.proto` authored from field tables), a Worker/WebGL render path targeting ≤1 frame copy, and a conformance suite seeded from defects that shipped in competing implementations.

## [2026-08-16 09:30] - Browser remote desktop: release preparation
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `CHANGELOG.md`, `docs/releases/v1.4.0.md` (new)
- `web-client/e2e/` (new — Playwright), `web-client/playwright.config.mjs`, `web-client/package.json`
- `web-client/src/chat.js`, `web-client/src/clipboard.js`, `web-client/src/protocol/version.js` (new)
**Database/API Changes:** None. No migration; the client API is untouched.
**Summary:** Completed the feature set for a first release of the browser remote desktop — clipboard both directions and chat, each verified live against a real peer with independent confirmation (Windows clipboard read back; the peer opening a connection-manager window). Closed the manual-verification gap with 10 Playwright tests in real Chromium covering WebCodecs, compositing, the audio graph and the Worker, including a full encode/decode/paint round trip; 173 Node tests plus 10 browser tests now pass. Drafted CHANGELOG and v1.4.0 release notes stating scope honestly, including that file transfer and terminal are absent and that every browser session is relayed.

## [2026-08-15 15:35] - Plan revision: Chromium-desktop-only target, AGPL, scope cuts
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `DevOps/vault/notes/web-client-strategy-plan.md`
**Database/API Changes:** None — planning only.
**Summary:** Settled four decisions — HTTPS required, Chrome/Chromium desktop only, AGPL-3.0 (same as the repo), no build step — which delete the touch module, the File System Access fallback tier, and browser-matrix testing while making transfer resume and keyboard lock guaranteed rather than best-effort; estimate drops to 17–24 weeks and the render path now starts at `drawImage(VideoFrame)` on OffscreenCanvas rather than a WebGL shader pipeline.

## [2026-08-15 15:10] - Plan revision: drop the web-client build toolchain
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `DevOps/vault/notes/web-client-strategy-plan.md`
**Database/API Changes:** None — planning only.
**Summary:** Confirmed the HTTPS-only requirement and replaced the generated-protobuf design with a hand-written ~700-line wire codec plus declarative descriptor tables transcribed from the spec, so the client ships as native ES modules with no bundler, no codegen, and no `'unsafe-eval'`; types move to JSDoc + `checkJs` in CI, crypto/zstd/xterm stay vendored prebuilt via the existing `copy-admin-vendor.mjs` pattern, and Phase 0 widens by ~1 week to cover codec conformance tests.

## [2026-08-15 11:20] - Research: competitive analysis (see encrypted vault)
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `DevOps/vault/notes/18-competitive-analysis-2026-08.md` (encrypted vault)
**Database/API Changes:** None — research only, no code written.
**Summary:** Reviewed a third-party server implementation against this one, verifying every claim against the RustDesk client and server protocol behaviour rather than that project's documentation; established that a browser-based viewer needs no custom server component and can use the stock WebSocket ports directly. Full analysis is in the encrypted vault (`DevOps/vault/`).

## [2026-07-25 21:15] - Candidate release channel, publish and record v1.3.0
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `.github/workflows/ci.yml`
- `scripts/ci-runtime-smoke.sh`
- `config/app.php`
- `tests/Feature/SmokeTest.php`
- `docs/releases/v1.3.0.md`
- `CHANGELOG.md`
- `README.md`
- `docker/README.md`
- `DevOps/logs/version-history.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None beyond the v1.3.0 application version, which `/api/version` reports.
The publication validator now accepts prerelease tags; stable behaviour is unchanged.
**Summary:** Added a candidate channel so a Docker release can be tested before it becomes what
unpinned deployments receive. Prerelease tags publish their exact version and move a new `next`
alias while `latest`, `1` and `1.3` stay on the last stable release; the validator change and the
`latest` condition had to land together, because relaxing the validator alone would have pointed
every unpinned deployment at a candidate. The major and major.minor patterns are gated explicitly
rather than trusting docker/metadata-action to skip them for prereleases. Verified by publishing
`v1.3.0-rc.1` for real and confirming `latest`, `1`, `1.2` and `1.2.0` were byte-for-byte unmoved and
`1.3` absent. Also fixed the runtime smoke racing `docker logs`, which had failed twice on a message
that was present moments later and once blocked a release tag. The maintainer has no FreeIPA or
Authentik available, so v1.3.0 was promoted from the same commit without live-directory
verification; that limitation is stated in the release notes, and the group-mapping feature is inert
until an operator creates a mapping.

## [2026-07-25 12:40] - Break-glass administrator, generated bootstrap password, CLI recovery
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `database/migrations/2026_07_25_100001_add_protected_admin_to_users_table.php` (new)
- `app/Support/{ProtectedAdministrator,GeneratedAdminPassword,InitialAdminPassword}.php` (new)
- `app/Console/Commands/{ResetAdminPassword,ManageProtectedAdmin}.php` (new)
- `app/Support/BootstrapAdminCredentials.php`
- `app/Services/LdapService.php`
- `app/Http/Controllers/Admin/{AuthController,UserController}.php`
- `app/Models/User.php`
- `database/seeders/DatabaseSeeder.php`
- `docker/entrypoint.sh`
- `tests/Feature/{ProtectedAdministratorTest,AdminRecoveryCommandTest}.php` (new)
- `tests/Feature/BootstrapAdminSeederTest.php`
- `tests/Unit/BootstrapAdminCredentialsTest.php`
- `.env.example`
- `QUICKSTART.md`
- `docker/README.md`
- `Wiki/core/15-security.md`
- `CHANGELOG.md`
- `DevOps/plans/break-glass-admin.md` (new)
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** One migration adds `users.is_protected_admin` plus a unique stored
generated column, and designates the lowest-id non-federated administrator on upgrade. `ADMIN_PASS`
becomes optional rather than required in production. No route, response-shape, or RustDesk wire
contract change.
**Summary:** Designated one account as break-glass: it cannot be demoted, disabled, deleted,
restricted to SSO, or demoted by a directory, from the console, the bulk actions, or `/api/v1`. This
closes a live defect where `LDAP_SYNC=true` wrote `is_admin` from directory group membership on every
sign-in while the membership test returns false whenever `LDAP_ADMIN_GROUP` is unset, so the default
configuration silently demoted a linked administrator. `ADMIN_PASS` is now optional: an unset value
generates a password, surfaced once on stderr and in a root-owned `0400` file that deletes itself at
first sign-in, with the seeder holding a row lock so concurrent boots cannot both generate one and an
existing password never rotating. Added `rustdesk:admin:reset`, the only path out of a lost second
factor with no recovery codes, and `rustdesk:admin:protect` to show, move, or deliberately clear the
designation; both are CLI-only so a console session can never reassign the account that exists to
survive a compromised console. Verified in Docker: Pint across 300 files, PHPStan across 194 files,
641 PHPUnit tests / 3,453 assertions (up from 622 / 3,242), and 71 Playwright tests with 21
intentional skips.

## [2026-07-24 17:05] - Identity-provider group to console role mapping
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `database/migrations/2026_07_24_1000{01,02,03,04}_*.php` (new)
- `app/Support/SsoGroupKey.php` (new)
- `app/Models/{SsoRoleMapping,SsoRoleSyncLog}.php` (new)
- `app/Services/SsoRoleSyncService.php` (new)
- `app/Http/Controllers/Admin/SsoRoleMappingController.php` (new)
- `resources/views/admin/sso_role_mappings/{index,create,edit,_form}.blade.php` (new)
- `app/Models/{AdminRole,OauthProvider}.php`
- `app/Services/{LdapService,OauthService}.php`
- `app/Http/Controllers/Admin/{AuthController,OauthProviderController,UserController}.php`
- `app/Http/Middleware/EnsureCredentialVersion.php`
- `app/Console/Commands/PruneAudit.php`
- `resources/views/admin/oauth_providers/{create,edit}.blade.php`
- `app/Http/Controllers/Api/LoginController.php`
- `resources/views/admin/partials/sidebar.blade.php`
- `routes/web.php`
- `config/rustdesk.php`
- `.env.example`
- `tests/Feature/{SsoRoleMappingTest,SsoRoleMappingConsoleTest}.php` (new)
- `resources/views/admin/users/edit.blade.php`
- `e2e/gui.spec.ts`
- `Wiki/core/15-security.md`
- `QUICKSTART.md`
- `docs/modernization/12-access-control-design.md`
- `CHANGELOG.md`
- `DevOps/plans/sso-group-role-mapping.md` (new)
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Four migrations: `sso_role_mappings`, `sso_role_sync_logs`,
`admin_role_user.origin` + `.sso_role_mapping_id`, and `oauth_providers.groups_claim`. Adds
`SSO_ROLE_MAPPING_ALLOW_GLOBAL` (default false) and `SSO_ROLE_MAPPING_MAX_GROUPS` (default 200),
plus a `sso_mappings.view` permission. No RustDesk wire-contract change; existing role assignments
are backfilled as `manual` so behaviour is unchanged until a mapping is created.
**Summary:** An LDAP/FreeIPA or OIDC group can now grant a console admin role, reconciled at
sign-in through one service invoked from all four login paths. Role assignments carry provenance so
federated grants revoke on group departure while hand-assigned roles are untouched; a mapping never
writes `is_admin`; accounts holding `is_admin` are skipped so the break-glass path survives a broken
provider; a `global` target needs a host-level opt-in that is re-checked at sign-in; and an
unreadable group list (including an Active Directory `memberOf;range=` truncation) never revokes.
The user form shows provider-owned grants as read-only badges naming their source instead of
editable checkboxes that silently revert. An adversarial review across six lenses ran over the
finished change before it was committed, with every finding independently refuted before
acceptance; 13 distinct defects survived and were fixed, including two that would have shipped
broken: `revokeGrantsFor()` read `getOriginal()` after `save()`, so editing a mapping revoked its
new target instead of the old one while stripping a sibling mapping's grants, and
`oauth_providers.groups_claim` had no write path anywhere, leaving the entire OIDC half inert
behind documentation telling operators to set a field that did not exist. Also fixed: the LDAP
provider key was derived from `config('ldap.port')` rather than the transport's effective port, so
an `ldaps://` host would never match its own mappings; a role already held manually could never
receive its federated row, making every sign-in believe it had granted it and delete the account's
client tokens; and an over-long group list was treated as authoritative rather than unreadable,
revoking roles for exactly the users in the most groups. Verified in Docker: Pint across 292 files,
PHPStan across 188 files, 622 PHPUnit tests / 3,242 assertions on the isolated MariaDB schema (up
from 590 / 3,176), and 71 Playwright tests with 21 intentional project skips.

## [2026-07-24 15:40] - Publish and record v1.2.0
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `docs/releases/v1.2.0.md`
- `DevOps/logs/version-history.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. This follow-up records the already-published release and does not
alter its image, schema, routes, storage, or RustDesk wire contract.
**Summary:** Published annotated tag and GitHub Release `v1.2.0` from commit `0d64a79`, verified
the `1.2.0`, `1.2`, `1`, and `latest` aliases all resolve to the AMD64/ARM64 manifest digest
`sha256:75d3b0e07af71c2c5e68be0b1bb86a5341cff298a50e297ed9e23995d25bd823` before announcing it, and
answered issue #1 asking the reporter to confirm against their live Authentik deployment. The tag
run's AMD64 runtime-smoke job failed once on a pre-existing `docker logs` flush race in the
wildcard-proxy warning assertion (`scripts/ci-runtime-smoke.sh:377`); the expected string was
present in the logs captured at failure time, and the job passed on re-run against the same commit
that had already passed the identical job on `main`, so the publication proceeded on evidence
rather than assumption. That race is a real flake in the release gate and is worth hardening.

## [2026-07-24 14:55] - Prepare v1.2.0
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `config/app.php`
- `tests/Feature/SmokeTest.php`
- `CHANGELOG.md`
- `docs/releases/v1.2.0.md`
- `README.md`
- `docs/modernization/09-port-status.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. `/api/version` advances from `1.1.0` to `1.2.0`, which is the only
wire-visible change; no schema migration, route, or RustDesk response-shape change.
**Summary:** Advanced the source-controlled application version and its exact `/api/version`
assertion to `1.2.0`, promoted the OIDC private-network opt-in and discovery diagnostics into the
public changelog, and wrote release notes covering the upgrade path (no configuration change
required), the v1.1.0 rollback pin, what the trusted-network opt-in deliberately never permits, and
the outstanding live private-network verification.

## [2026-07-24 14:20] - Opt-in trusted private networks for OIDC egress (issue #1)
**Agent:** rustdesk-api (Claude Opus 5)
**Files Modified:**
- `app/Support/TrustedPrivateNetworks.php` (new)
- `app/Services/{OauthService,OidcDestinationGuard,OidcDnsResolver,WebhookDnsResolver}.php`
- `app/Http/Controllers/Admin/AuthController.php`
- `config/rustdesk.php`
- `.env.example`
- `phpunit.xml`
- `docker/entrypoint.sh`
- `docker-compose.yml`
- `docker-compose.dev.yml`
- `examples/full-stack.docker-compose.yml`
- `tests/Feature/{OidcDestinationSecurityTest,WebhookDestinationSecurityTest,AdminSsoLoginTest}.php`
- `tests/Feature/OidcDiscoveryDiagnosticsTest.php` (new)
- `tests/Unit/OidcDnsResolverTest.php` (new)
- `README.md`
- `QUICKSTART.md`
- `docker/README.md`
- `Wiki/core/15-security.md`
- `CHANGELOG.md`
- `docs/modernization/08-build-log.md`
- `DevOps/plans/oidc-private-network-egress.md` (new)
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. Adds optional `RUSTDESK_OIDC_ALLOWED_NETWORKS` (empty) and
`RUSTDESK_OIDC_ALLOW_PRIVATE_NETWORKS` (`false`) configuration. No schema, route, or RustDesk wire
contract change; the `/api/oidc/*` and `/api/oauth/*` response shapes and error strings the client
matches on are untouched, and the admin SSO failure messages are console-only text.
**Summary:** Made a self-hosted identity provider on a private network usable through two
deny-by-default opt-ins whose trusted addresses are narrowed by a non-overridable block set
(loopback, link-local, multicast, IPv4-mapped IPv6, NAT64/6to4/Teredo, cloud instance metadata)
and by only accepting a private address for the issuer's own host; replaced the silent
`catch (\Throwable) { return null; }` in OIDC discovery with a reported reason that names the
offending address, the rejected endpoint, and the allowlist state without ever carrying a
credential; and fixed two resolver defects that would have kept an internal provider unreachable
anyway — a combined `dns_get_record()` bitmask discarding collected answers when any record type
hard-fails, and its complete blindness to `/etc/hosts`. Verified in Docker: Pint across 281 files,
PHPStan across 179 files, and 590 PHPUnit tests / 3,176 assertions on the isolated MariaDB schema,
with all 18 pre-existing deny-by-default guard data sets passing unmodified.

## [2026-07-18 20:45] - Publish and record v1.1.0
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `docs/releases/v1.1.0.md`
- `docs/modernization/08-build-log.md`
- `docs/modernization/09-port-status.md`
- `DevOps/plans/nginx-php-fpm-runtime.md`
- `DevOps/logs/version-history.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. This follow-up records the already-published release and does not
alter its image, schema, routes, storage, or RustDesk wire contract.
**Summary:** Published annotated tag and GitHub Release `v1.1.0`, verified all stable and immutable
image aliases at AMD64/ARM64 digest
`sha256:7ed0b357f2ab3d27a793f851cfc5458f2a16b0f1c00693b5eb6da373aafe90a0`, and recorded the
successful main/tag CI evidence plus the explicitly outstanding fleet-capacity and public-canary
qualification.

## [2026-07-18 20:17] - Prepare v1.1.0 stable release
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `config/app.php`
- `tests/Feature/SmokeTest.php`
- `CHANGELOG.md`
- `README.md`
- `docker/README.md`
- `docs/releases/v1.1.0.md`
- `docs/modernization/08-build-log.md`
- `docs/modernization/09-port-status.md`
- `DevOps/plans/nginx-php-fpm-runtime.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** No schema, route, storage, or RustDesk response-shape change. The public
version response advances from `1.0.1` to `1.1.0`.
**Summary:** Prepared the stable Nginx/PHP-FPM and wildcard-proxy release metadata, documented
upgrade/rollback and the uncompleted fleet-scale qualification, and retained v1.0.1 as rollback.
The exact metadata passed 540 PHPUnit tests / 3,054 assertions, 69 Playwright tests with 15 skips,
Pint, PHPStan, JavaScript/vendor checks, dependency audits, workflow/shell lint, documentation
links, and the complete production runtime smoke.

## [2026-07-18 19:27] - Isolate trusted-proxy security tests from deployment defaults
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Support/TrustedProxyConfiguration.php`
- `config/trustedproxy.php`
- `phpunit.xml`
- `tests/Feature/TrustedProxySecurityTest.php`
- `docs/modernization/08-build-log.md`
- `DevOps/logs/version-history.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None.
**Summary:** Forced an empty PHPUnit trusted-proxy baseline and extracted the parser into a pure
helper so the wildcard-enabled deployment example cannot invalidate untrusted-header tests.

## [2026-07-18 19:12] - Add warned wildcard proxy-trust convenience mode
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `.env.example`
- `.github/workflows/ci.yml`
- `config/trustedproxy.php`
- `docker/entrypoint.sh`
- `docker-compose.yml`
- `docker-compose.dev.yml`
- `examples/full-stack.docker-compose.yml`
- `scripts/ci-runtime-smoke.sh`
- `tests/Feature/TrustedProxySecurityTest.php`
- `README.md`
- `QUICKSTART.md`
- `docker/README.md`
- `Wiki/core/15-security.md`
- `CHANGELOG.md`
- `docs/modernization/08-build-log.md`
- `docs/modernization/09-port-status.md`
- `DevOps/plans/nginx-php-fpm-runtime.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. Docker deployment defaults now use explicit wildcard proxy trust
when `TRUSTED_PROXIES` is unset; exact IP/CIDR restrictions remain supported and recommended.
**Summary:** Added explicit `*` parsing and regression coverage, a visible runtime warning, and
operator guidance explaining that wildcard convenience is unsafe when callers can bypass the
sanitizing reverse proxy.

## [2026-07-18 13:10] - Record Nginx candidate publication
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `DevOps/logs/version-history.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. This documentation-only follow-up does not publish or promote a
new application artifact.
**Summary:** Recorded the passing GitHub run, verified AMD64/ARM64 candidate digest, and unchanged
v1.0.1 `latest` digest after the user-authorized main push.

## [2026-07-18 13:05] - Remove runtime compiler drivers and kernel headers
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `docker/Dockerfile.runtime`
- `scripts/ci-runtime-smoke.sh`
- `CHANGELOG.md`
- `docker/README.md`
- `docs/modernization/08-build-log.md`
- `DevOps/plans/nginx-php-fpm-runtime.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None.
**Summary:** Removed the official PHP image's retained C/C++ compiler drivers, `make`, extension
installer, and Linux kernel headers after extension compilation. Extended native runtime smoke to
prevent their return. A same-database Trivy scan found no fixable high/critical candidate findings.

## [2026-07-18 12:30] - Close Nginx candidate review and operator documentation
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `CHANGELOG.md`
- `README.md`
- `docker/README.md`
- `docs/DEVELOPMENT.md`
- `docs/modernization/08-build-log.md`
- `docs/modernization/09-port-status.md`
- `DevOps/plans/nginx-php-fpm-runtime.md`
- `DevOps/logs/agent-changelog.md`
- `DevOps/logs/version-history.md`
**Database/API Changes:** None. Stable `latest` remains v1.0.1; no route, schema, or wire change.
**Summary:** Documented the drop-in runtime contract, cgroup-aware defaults, build/cache evidence,
security baseline, short source-parity-safe 300-RPS result, pending full capacity/public-canary
gates, digest-based rollback, and the decision not to promote the candidate yet.

## [2026-07-18 12:20] - Add source-parity-safe runtime capacity harness
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `docker/compose.performance.yml`
- `tests/Performance/.gitignore`
- `tests/Performance/README.md`
- `tests/Performance/heartbeat.js`
- `tests/Performance/seed.php`
- `tests/Performance/compare.php`
- `tests/Performance/fingerprint.sh`
- `tests/Performance/run.ps1`
- `tests/Performance/run.sh`
- `eslint.config.mjs`
- `package.json`
**Database/API Changes:** None. The harness creates only guarded, disposable MariaDB schemas.
**Summary:** Added isolated Apache/Nginx keep-alive and no-reuse trials with real client cadence,
fixed resource limits, deterministic fixtures, application-payload fingerprints, threshold-safe
comparison output, and CI lint/Compose/k6 validation.

## [2026-07-18 11:50] - Gate the production runtime on native integration behavior
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `.github/workflows/ci.yml`
- `scripts/ci-runtime-smoke.sh`
**Database/API Changes:** None. Smoke data uses a disposable MariaDB container.
**Summary:** Added an always-running AMD64 production-image job and native AMD64/ARM64 publication
smoke covering syntax, HTTP/API/proxy parity, secure cookies, Unix-socket isolation, protected
paths, body limits, secret/tool removal, process failure, and graceful in-flight shutdown.

## [2026-07-18 11:20] - Implement the Nginx and PHP-FPM runtime candidate
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `docker/Dockerfile.runtime`
- `docker/entrypoint.sh`
- `docker/nginx.conf.template`
- `docker/php-fpm-runtime.conf.template`
- `docker/render-runtime-config.sh`
- `docker/runtime-supervisor.sh`
- `docker-compose.yml`
- `docker-compose.dev.yml`
- `examples/full-stack.docker-compose.yml`
**Database/API Changes:** None. MariaDB, storage, port 80, environment, and RustDesk wire contracts
remain unchanged.
**Summary:** Replaced Apache/mod_php in the candidate image with a supervised Nginx/PHP-FPM pair,
private Unix FastCGI socket, cgroup-aware workers, pre-migration tuning validation, bounded request
limits, compatible proxy handling, and graceful Docker stop behavior.

## [2026-07-18 10:50] - Protect stable container release channels
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `.github/workflows/ci.yml`
**Database/API Changes:** None.
**Summary:** Restricted `latest` and SemVer publication to reviewed annotated stable tags on current
main, leaving main-branch builds on full-commit SHA discovery tags paired with immutable digests.

## [2026-07-18 10:27] - Design benchmark-gated Nginx and PHP-FPM runtime migration
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `DevOps/plans/nginx-php-fpm-runtime.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. This is a runtime decision and execution plan only.
**Summary:** Planned a benchmark-gated single-container Nginx + PHP-FPM candidate for `v1.1.0`
while preserving the image, port, storage, environment, proxy, entrypoint, update, and rollback
contracts. The plan keeps stable channels on Apache until native parity and benchmarks using the
client's real 15-second idle / three-second active cadence prove a material gain. It separately
identifies MariaDB hot-path and access-log scale as fleet-capacity limits that a web-server swap
cannot solve alone.

## [2026-07-17 20:35] - Publish and close v1.0.1
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `docs/modernization/08-build-log.md`
- `DevOps/logs/version-history.md`, `DevOps/logs/agent-changelog.md`
- `DevOps/archive-plans/v1.0.1-dark-default-and-build-speed.md` (moved from active plans)
**Database/API Changes:** None.
**Summary:** Published verified commit `8a3f708` as annotated tag `v1.0.1`, promoted the GHCR
SemVer manifests, and published the v1.0.1 GitHub Release. Main CI run `29627965974` passed in 7
minutes 11 seconds and tag CI run `29628204395` passed in 5 minutes 49 seconds; both covered the
complete application quality gates, native AMD64/ARM64 digest smoke tests, and final manifest and
provenance validation. The cache-warm tag architecture jobs completed in 35 seconds on AMD64 and
49 seconds on ARM64. GHCR `1.0.1`, `1.0`, and `1` resolve to manifest digest
`sha256:65fdd380ab101ef8fcf40e8281aa303257559f3da4008dfb00782138e71268e2`.

## [2026-07-17 20:25] - Prepare and verify v1.0.1 release metadata
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `config/app.php`, `tests/Feature/SmokeTest.php`
- `README.md`, `CHANGELOG.md`, `docs/releases/v1.0.1.md`
- `docs/modernization/08-build-log.md`, `DevOps/logs/version-history.md`
- `DevOps/plans/v1.0.1-dark-default-and-build-speed.md`
**Database/API Changes:** No schema, route, or RustDesk response-shape change. The existing public
version response advances from `1.0.0` to `1.0.1`.
**Summary:** Prepared the stable patch metadata and upgrade notes for dark-by-default behavior and
native container publication. The full Docker matrix passed 538 PHPUnit tests / 3,051 assertions,
69 Playwright tests with 15 intentional skips, Pint across 275 files, PHPStan across 177 files,
JavaScript/vendor checks, dependency audits, packaging, workflow lint, and action-pin validation.
The current runtime image rebuilt from warm layers in 7.3 seconds and passed a fresh disposable
MariaDB/InnoDB startup, migration, health, admin-shell, and API-version probe. Native AMD64/ARM64
publication remains the required GitHub gate before the v1.0.1 tag and Release.

## [2026-07-17 20:05] - Gate native image publishing behind exact-commit CI
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `.github/workflows/ci.yml` (consolidated quality and native publication graph)
- `.github/workflows/docker-publish.yml` (removed independent publisher)
- `docker/README.md`, `Skills/Test-and-Deploy/SKILL.md`
- `CHANGELOG.md`, `docs/modernization/08-build-log.md`
- `DevOps/plans/v1.0.1-dark-default-and-build-speed.md`
**Database/API Changes:** None.
**Summary:** Replaced the QEMU multi-architecture publisher with parallel native AMD64 and ARM64
jobs that push and smoke-test content-addressed digests before a serialized manifest job moves any
public tag. Runtime publication is now downstream of the exact revision's PHP, JavaScript,
vendor-integrity, and Playwright gates; pull requests remain read-only. Added stale-ref guards,
strict digest artifact validation, provenance and platform checks, architecture-isolated caches,
main-only registry cache writes, documentation-only main filtering, and immutable Node 24 action
pins. Local actionlint 1.7.12 and the action-pin audit passed; first native-run timing remains a
GitHub verification item.

## [2026-07-17 19:30] - Compile runtime extensions once and preserve dependency layers
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `docker/Dockerfile.runtime`, `docker/README.md`
- `CHANGELOG.md`, `docs/modernization/08-build-log.md`
**Database/API Changes:** None.
**Summary:** Rebased runtime dependency assembly on the same digest-pinned PHP-Apache extension
stage as the final image, removing the second native extension compilation per architecture.
Composer packages are installed from the lock files before application source and receive a later
optimized, script-free autoload dump and platform check. A local AMD64 cold build completed in
78.3 seconds and an unchanged warm rebuild in 0.95 seconds; PHP 8.5.8, required modules, Apache
syntax, Composer platform requirements, and final-image build-tool exclusions passed.

## [2026-07-17 19:22] - Make dark mode the stable default
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `resources/views/layouts/admin.blade.php`, `resources/views/admin/login.blade.php`
- `resources/views/admin/two_factor/challenge.blade.php`, `public/assets/js/app.js`
- `playwright.config.ts`, `e2e/gui.spec.ts`, `Wiki/core/06-design-system.md`
- `CHANGELOG.md`, `docs/modernization/08-build-log.md`
- `DevOps/plans/v1.0.1-dark-default-and-build-speed.md`
**Database/API Changes:** None.
**Summary:** Made dark mode the first-visit default independently of the operating-system theme,
removed automatic OS preference following, and preserved explicit persisted light/dark choices.
The light Playwright project now supplies a stored light preference, preventing accidental loss of
light-mode accessibility coverage. ESLint, vendor integrity, Blade compilation, Playwright test
discovery, and 5 targeted browser checks passed with 3 intentional project skips.

## [2026-07-17 19:17] - Publish v1.0.0 and open v1.0.1 follow-up
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `docs/modernization/08-build-log.md`
- `DevOps/logs/version-history.md`, `DevOps/logs/agent-changelog.md`
- `DevOps/plans/v1.0.1-dark-default-and-build-speed.md`
**Database/API Changes:** None.
**Summary:** Published verified commit `026b841` as annotated tag `v1.0.0` and the first stable
GitHub Release after CI run `29626539704` and Docker runs `29626539712` / `29626681147` passed.
Verified the matching GHCR `1.0.0`, `1.0`, and `1` AMD64/ARM64 manifests at digest
`sha256:512c1fb8b40ff72cb71fe1a66c872198741f1ac6d08a4c0c0f00ee5877949705`. Opened a separate
v1.0.1 plan for dark-by-default theme behavior and native-architecture Docker build acceleration.

## [2026-07-17 18:55] - Prepare v1.0.0 and close HTTPS proxy recovery
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `config/app.php`, `docker-compose.dev.yml`
- `app/Http/Controllers/Api/IndexController.php`, `app/Http/Controllers/Api/SystemController.php`
- `tests/Feature/SmokeTest.php`
- `README.md`, `QUICKSTART.md`, `CHANGELOG.md`, `docs/releases/v1.0.0.md`
- `Skills/Test-and-Deploy/SKILL.md`
- `docs/modernization/08-build-log.md`, `DevOps/logs/version-history.md`
- `DevOps/archive-plans/https-proxy-mixed-content.md`
**Database/API Changes:** No schema or RustDesk wire-shape change. The existing `1.0.0` version
response is now sourced from centralized, source-controlled `config('app.version')` instead of
duplicated controller fallbacks. It is not operator-overridable, preventing stale version reports
when retained deployment environments upgrade to a newer image.
**Summary:** Prepared the first stable v1.0.0 release with public notes, standard Semantic
Versioning policy, versioned-image and digest-pinning guidance, and synchronized version metadata. Expanded the
1Panel/OpenResty setup procedure and closed the mixed-content incident after production supplied
its exact application-observed proxy peer, enabled secure cookies, recreated the container, and
passed the fail-closed public HTTPS checker. The release matrix passed 538 PHPUnit tests / 3,051
assertions, 68 Playwright tests with 12 intentional screenshot-mode skips, Pint across 275 files,
PHPStan across 177 files, JavaScript/vendor integrity, Composer, Compose, shell, documentation,
runtime-image, and version-reporting checks.

## [2026-07-17 17:25] - Deliver HTTPS proxy source safeguards
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `DevOps/logs/agent-changelog.md`, `DevOps/logs/version-history.md`
- `DevOps/plans/https-proxy-mixed-content.md`
- `docs/modernization/08-build-log.md`
**Database/API Changes:** None. This delivery record changes no application behavior, database
state, route, or RustDesk response contract.
**Summary:** Pushed the separately revertible proxy-header security commit `52410f9` and HTTPS
recovery-tooling commit `4c28f08` to `origin/main` after reconfirming a clean worktree, GitHub
authentication, and the prior full Docker verification. GitHub CI run `29623089296` and Docker
Publish run `29623089305` both completed successfully. No production deployment was performed.
The public smoke check still fails on the HTTP login redirect, so the active plan remains open for
the production `TRUSTED_PROXIES` value, container recreation, and live verification.

## [2026-07-15 22:41] - Add HTTPS proxy diagnosis and recovery tooling
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `.env.example`, `docker-compose.yml`, `examples/full-stack.docker-compose.yml`
- `docker/entrypoint.sh`, `scripts/check-https-proxy.sh`
- `README.md`, `QUICKSTART.md`
- `DevOps/plans/https-proxy-mixed-content.md`
- `docs/modernization/08-build-log.md`, `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. Database state, RustDesk client paths/keys, response bodies, and
application routes are unchanged.
**Summary:** Added secure-cookie passthrough/examples, a parsed-config startup warning, safe
proxy-network guidance, and a fail-closed public HTTPS smoke check. The runtime image and full
local matrix are green, but the live incident remains open until production supplies its actual
proxy IP/CIDR, recreates the API container, and passes the public probe. The completed source
changes were delivered to `origin/main` on 2026-07-17 as `52410f9` and `4c28f08`.

## [2026-07-15 22:40] - Restrict trusted proxy header surface
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `bootstrap/app.php`
- `tests/Feature/TrustedProxySecurityTest.php`
- `Wiki/core/15-security.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. The RustDesk wire contract is unchanged. Trusted proxies continue
to supply the forwarded client address and HTTPS scheme; forwarded host, port, and prefix values
are now deliberately ignored.
**Summary:** Limited Laravel's trusted proxy mask to `X-Forwarded-For` and
`X-Forwarded-Proto`, preventing a trusted OpenResty/Nginx hop from passing attacker-controlled URL
host/port/prefix overrides. Regression coverage includes HTTPS assets/redirects/cookies,
untrusted scheme spoofing, hostile forwarded URL headers, and sanitized nonstandard public ports.

## [2026-07-15 21:45] - CI: migrate GitHub Actions to Node 24 runtimes
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `.github/workflows/ci.yml`, `.github/workflows/docker-publish.yml`
- `DevOps/archive-plans/github-actions-node24.md`
- `DevOps/plans/github-actions-node24.md` (archived)
- `DevOps/logs/agent-changelog.md`, `DevOps/logs/version-history.md`
- `docs/modernization/08-build-log.md`
**Database/API Changes:** None. Workflow triggers, permissions, project Node version, application
behavior, database schema, and RustDesk client contract are unchanged.
**Summary:** Replaced every checkout/setup-node Node 20 action with exact immutable v7.0.0 SHA
pins whose manifests declare Node 24, and removed one pre-existing workflow shell-lint warning.
Local actionlint, pin, ESLint, vendor-integrity, and diff checks passed. GitHub CI run
`29470504915` and Docker Publish run `29470504901` both completed successfully with no Node 20
deprecation text in their logs; the latter published both architectures in 39m36s. Obsolete
publish run `29470043683` was cancelled to prevent a stale `latest`-tag overwrite.

## [2026-07-15 20:45] - Complete WebUI review remediation and security hardening
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `DevOps/archive-plans/webui-security-hardening.md`
- `DevOps/plans/webui-security-hardening.md` (archived)
- `DevOps/logs/agent-changelog.md`, `DevOps/logs/version-history.md`
- `docs/modernization/08-build-log.md`, `docs/modernization/09-port-status.md`
**Database/API Changes:** None in this documentation-only wrap-up. The separately committed and
logged MariaDB constraints/indexes preserve all RustDesk client paths, JSON keys, status codes,
and response shapes.
**Summary:** Closed the full WebUI functional/accessibility and security review after independent
commit-boundary and adversarial checks. The independently revertible series is the contents of
the user-authorized completion push to `origin/main`; no deployment or formal release was made.
Final Docker gates passed 532 PHPUnit tests / 3,018 assertions, Pint across 275 files, PHPStan with
no errors, and 68 Playwright tests with 12 intentional screenshot-mode skips. ESLint, 20-file
vendor integrity, Blade compilation, all Compose renders, strict Composer validation, Composer
audit, and npm audit were also green. The user-owned untracked `AGENTS.md` remained untouched.

## [2026-07-15 20:30] - Fix: enforce peer identity within each address book
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Models/AddressBookPeer.php`
- `app/Http/Controllers/Api/AddressBookController.php`
- `app/Http/Controllers/Api/V1/AddressBookController.php`
- `app/Http/Controllers/Admin/AddressBookController.php`
- `database/migrations/2026_07_15_100004_enforce_address_book_peer_identity.php`
- `tests/Feature/AddressBookPeerIdentityMigrationTest.php`
- `tests/Feature/AddressBookPeerConcurrencyTest.php`
- `Wiki/core/08-core-architecture.md`, `docs/modernization/08-build-log.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Adds the named MariaDB unique index
`address_book_peers_unique_book_rustdesk_id` on `(address_book_id, rustdesk_id)`. The migration
aborts before DDL if historical duplicate pairs exist; rollback drops only this index. Existing
client/admin API paths, JSON keys, status codes, and success/error response shapes are preserved.
**Summary:** Made the database the final authority for peer identity so simultaneous inserts
cannot create duplicate rows. Every single-peer writer retains its friendly precheck and maps a
confirmed late unique conflict to the established RustDesk, API-v1, admin-modal, or CSV-skip
result; confirmation reads from the writer. Legacy full replacement is transactional and
collapses repeated payload IDs through update-or-create, while existing preset writers become
durable through the same index. The migration reports bounded conflicting pairs without silently
choosing between credentials/metadata and rejects a colliding named index with the wrong
definition. Focused Docker suites passed 58 tests / 278 assertions; targeted Pint, PHPStan, and
diff checks were clean. The commit remains local on `main` pending final matrices, wrap-up, and
the authorized completion push.

## [2026-07-15 20:05] - Fix: enforce one personal address book per owner
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Models/AddressBook.php`, `app/Http/Controllers/Api/AddressBookController.php`
- `database/migrations/2026_07_15_100003_enforce_personal_address_book_singleton.php`
- `database/seeders/DemoShowcaseSeeder.php`
- `tests/Feature/PersonalAddressBookInvariantTest.php`
- `tests/Feature/PersonalAddressBookStateMigrationTest.php`
- `Wiki/core/08-core-architecture.md`, `docs/modernization/08-build-log.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Adds nullable `address_books.is_personal`, the named MariaDB CHECK
`address_books_personal_marker_valid`, and unique index
`address_books_one_personal_per_user`. Existing API paths, JSON keys, and response shapes remain
unchanged. Rollback removes only the marker/index/CHECK and preserves every collection after a
read-only compatibility preflight; it refuses ambiguous states before DDL.
**Summary:** Made the default personal collection a durable database identity instead of a
race-prone name lookup. Concurrent first-use requests now converge through Laravel's
create-or-first retry and the unique index. Migration backfill marks only the lowest-ID legacy
default-name match per owner, preserves every other book and all dependent data, validates any
partially applied marker/schema state before proceeding, installs the column/CHECK/index in one
ALTER on fresh databases, and safely resumes around MariaDB's auto-committing DDL. Rollback fails
closed if the old name resolver would choose a different book. Ordinary same-named books can no
longer hijack personal client requests, and the showcase seeder uses the same marker. Focused
Docker suites passed 33 tests / 134 assertions;
targeted Pint, PHPStan, and diff checks were clean. The commit remains local on `main` pending the
remaining peer-identity hardening, final matrices, and authorized completion push.

## [2026-07-15 19:50] - Test: stabilize address-book browser validation
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `e2e/gui.spec.ts`, `e2e/login.spec.ts`
- `e2e/accessibility.spec.ts`, `e2e/screenshots.spec.ts`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. The browser fixture still uses the public RustDesk client API and
the application behavior and wire contract are unchanged.
**Summary:** Removed Playwright's redundant submit-click navigation wait while retaining an
explicit completed-navigation wait, preventing a slow Docker response from timing out after a
successful sign-in. Address-book fixtures now add their peer to the exact numeric collection
returned by the preceding request, use a high-entropy numeric ID, and require the protocol's
empty success body so HTTP-200 business errors fail during setup rather than masquerading as UI
regressions. The previously failing desktop-dark validation scenario passed four consecutive
runs with two workers. The commit remains local on `main` pending the final full matrix and
authorized completion push.

## [2026-07-15 19:45] - Security: require an address for email verification
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Http/Controllers/Admin/UserController.php`, `app/Http/Controllers/Api/V1/UserController.php`
- `app/Console/Commands/CreateUser.php`, `app/Services/LdapService.php`
- `resources/views/admin/users/create.blade.php`, `resources/views/admin/users/edit.blade.php`
- `database/migrations/2026_07_15_100002_require_email_for_email_verification.php`
- `tests/Feature/EmailVerificationAddressValidationTest.php`
- `tests/Feature/UserEmailVerificationStateMigrationTest.php`
- `tests/Feature/CreateUserCommandTest.php`, `tests/Feature/LdapIdentitySecurityTest.php`
- `tests/Feature/UserTwoFactorStateMigrationTest.php`
- `Wiki/core/15-security.md`, `docs/modernization/08-build-log.md`
- `docs/modernization/09-port-status.md`, `docs/sqlite-to-mariadb.md`, `docker/README.md`
- `DevOps/plans/webui-security-hardening.md`, `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Adds the MariaDB CHECK constraint
`users_email_verification_requires_address`. Its read-only preflight aborts before DDL when an
exact `email` policy lacks a non-whitespace address and reports a bounded list of affected user
IDs. No column, RustDesk client path, JSON key, or wire shape changes. Admin and API v1 writes now
return validation errors for invalid combinations; rollback drops only the constraint.
**Summary:** Made a nonblank destination part of the email-verification state invariant. Admin
creation/editing, partial API updates, and the `rustdesk:user` command cannot enable or preserve
email verification while clearing its address. LDAP synchronization fails closed before any
linked-account mutation if the directory removes or malforms a required address. The console
explains the conditional requirement, while byte-exact database comparisons prevent
case-insensitive collation
from diverging from PHP policy handling. Invalid historical state is never silently downgraded to
password-only: operators must add an address or explicitly change policy before retrying the
quiesced migration. Focused Docker suites passed 37 tests / 285 assertions; targeted Pint/PHPStan,
Blade compilation, and diff checks were clean. Complete-suite results are recorded in the final
hardening wrap-up. The commit remains local on `main` and was not pushed.

## [2026-07-15 19:15] - Security: enforce canonical user TOTP state
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Models/User.php`, `app/Http/Controllers/Admin/UserController.php`
- `resources/views/admin/users/create.blade.php`, `resources/views/admin/users/edit.blade.php`
- `database/migrations/2026_07_15_100001_normalize_user_two_factor_state.php`
- `tests/Feature/AdminUserTwoFactorStateTest.php`
- `tests/Feature/UserTwoFactorStateMigrationTest.php`
- `tests/Feature/RecoveryCodeCallerStateTest.php`, `tests/Feature/RecoveryCodeSecurityTest.php`
- `tests/Feature/TotpSecretEncryptionTest.php`, `tests/Feature/TotpSecretMigrationTest.php`
- `Wiki/core/15-security.md`, `docs/modernization/08-build-log.md`
- `docs/modernization/09-port-status.md`, `docs/sqlite-to-mariadb.md`, `docker/README.md`
- `DevOps/plans/webui-security-hardening.md`, `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Adds the MariaDB CHECK constraint
`users_two_factor_state_consistent` after a fail-before-write encrypted-seed preflight and
one-way repair. No table/column, `/api/*`, JSON-key, or RustDesk wire-shape change. Rollback drops
only the constraint and deliberately keeps repaired account state.
**Summary:** Made protected console self-service the only TOTP enrollment authority. Generic
account creation and editing no longer accept TOTP policy or factor material; active factors are
shown read-only and preserved under a user-row lock, while inactive `off`/`email` updates clear
orphan metadata. Factor fields must be entirely absent from generic requests and are defensively
removed before persistence, closing empty/null/array validation bypasses that could corrupt a
seed or recovery list. The migration decrypts and validates every stored seed with
current/previous application keys before changing any row, resolves historical split states by
strongest active intent, clears unusable/orphan state, normalizes unknown policy to `off`, and
uses byte-exact policy comparisons so MariaDB's case-insensitive text collation cannot admit a
value PHP would interpret differently. The invariant is durable in MariaDB. Focused Docker suites
passed 23 tests / 157 assertions; targeted Pint/PHPStan, Blade compilation, and diff checks were
clean. The complete-suite rerun is
recorded in the final hardening wrap-up. The commit remains local on `main` and was not pushed.

## [2026-07-15 18:00] - Security: require recent authentication for two-factor management
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Support/RecentAdminAuthentication.php`
- `app/Http/Middleware/EnsureCredentialVersion.php`
- `app/Http/Controllers/Admin/TwoFactorController.php`, `app/Http/Controllers/Admin/AuthController.php`
- `resources/views/admin/two_factor/show.blade.php`, `routes/web.php`, `config/auth.php`
- `.env.example`, `docker-compose.yml`, `docker-compose.dev.yml`, `examples/full-stack.docker-compose.yml`
- `tests/Feature/AdminTwoFactorTest.php`, `tests/Feature/AdminSsoLoginTest.php`
- `tests/Feature/LdapIdentitySecurityTest.php`, `tests/Feature/AccountPasswordPolicyTest.php`
- `e2e/accessibility.spec.ts`, `e2e/gui.spec.ts`
- `Wiki/core/15-security.md`, `docs/modernization/08-build-log.md`
- `docs/modernization/09-port-status.md`, `DevOps/plans/webui-security-hardening.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. Existing TOTP columns, encrypted seeds, recovery digests, client
login behavior, `/api/*` paths, and RustDesk wire shapes remain unchanged. The optional
`AUTH_TWO_FACTOR_MANAGEMENT_TIMEOUT` setting defaults to 300 seconds and is clamped to 60-900.
**Summary:** Personal authenticator setup and removal now require an encrypted, account-,
credential-, regenerated-session-ID-, and time-bound completed-sign-in marker. Enrollment state
cannot cross accounts, sessions, or authentication windows; stale sessions reveal no setup
secret; route-level session blocking prevents concurrent state resurrection; and row locking
prevents setup from overwriting an enabled factor. Removal now works for local, LDAP, and SSO
administrators through their normal application sign-in plus a throttled current authenticator or
single-use recovery code. A factor proved during local/LDAP sign-in carries assurance bound to
that exact enrollment, so the final recovery code can authorize removal without proof for an old
factor applying to its replacement; SSO continues to require a code. Added real setup
cancellation and sign-out/re-entry flows, documented provider-controlled SSO reauthentication,
and covered expiry boundaries, malformed/replayed state, credential/factor changes, concurrency,
throttling, recovery consumption, and all three sign-in paths. Focused Docker suites passed 50
tests / 534 assertions; targeted Pint/PHPStan, Blade compilation, route and Playwright discovery,
and diff checks were clean. The complete-suite rerun will be recorded in the final hardening
wrap-up. The commit remains local on `main` and was not pushed.

## [2026-07-14 23:10] - Build: require MariaDB
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `.env.example`, `config/database.php`, `config/queue.php`, `composer.json`, `composer.lock`
- `app/Support/MariaDbConnectionBoundary.php`, `app/Providers/AppServiceProvider.php`
- `app/Http/Controllers/Api/AddressBookController.php`
- `docker-compose.yml`, `docker-compose.dev.yml`, `examples/full-stack.docker-compose.yml`
- `docker/Dockerfile.runtime`, `docker/Dockerfile.toolchain`, `docker/entrypoint.sh`
- `docker/compose.toolchain.yml`, `docker/e2e.sh`, `docker/demo-shots.sh`
- `.github/workflows/ci.yml`, `phpunit.xml`, `tests/TestCase.php`
- `tests/Feature/ApiResponseTest.php`, `tests/Feature/EmailLoginChallengeSecurityTest.php`
- `tests/Feature/EmailLoginChallengeMigrationTest.php`, `tests/Feature/MariaDbConnectionBoundaryTest.php`
- `README.md`, `QUICKSTART.md`, `AGENT.md`, `CLAUDE.md`, `docker/README.md`
- `docs/DEVELOPMENT.md`, `docs/sqlite-to-mariadb.md`, `docs/screenshots/README.md`
- `Wiki/core/08-core-architecture.md`, `Wiki/database/database-index.md`
- `docs/modernization/01-architecture-and-current-state.md`
- `docs/modernization/06-reference-implementations.md`, `docs/modernization/07-rewrite-plan-php.md`
- `docs/modernization/08-build-log.md`, `docs/modernization/09-port-status.md`
- `docs/modernization/README.md`, `DevOps/archive-plans/mariadb-only-support.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** MariaDB with InnoDB is now the sole runtime and test database contract.
Existing MariaDB deployments rename `DB_CONNECTION=mysql` to `mariadb` only after the documented
server/default-engine/table-engine audit; existing SQLite deployments must migrate manually on
the last compatible release before upgrading. `DB_URL` and every other driver are rejected. No
schema or RustDesk wire-key/path change was introduced; `forceAlwaysRelay` still returns its
required string shape after strict MariaDB boolean normalization.
**Summary:** Removed the SQLite runtime/test target, packages, fallback configuration, and active
support guidance. Added fail-closed cached-configuration and live first-query/reconnect guards for
the exact schema, MariaDB identity, InnoDB default, and InnoDB-only table set. Isolated PHPUnit,
E2E, and screenshot resets behind exact tmpfs-backed MariaDB schemas, mirrored those boundaries in
CI, hardened container readiness/TLS/socket/runtime-user checks, and documented the breaking
upgrade boundary. Verified 466 PHPUnit tests / 2,464 assertions, Pint across 262 files, PHPStan
across 172 files, clean Composer/npm audits, JavaScript/vendor/Blade/shell/Compose checks, runtime
image boot and negative boundaries, 68 Playwright passes / 12 intentional skips, and one dedicated
screenshot capture pass. The work is an independent local commit on `main` and was not pushed.

## [2026-07-14 22:04] - Web: close responsive browser QA gaps
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `resources/views/admin/partials/navbar.blade.php`
- `e2e/gui.spec.ts`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None.
**Summary:** Named the account menu independently of its responsive label, made the bulk-action focus assertion target the exact launcher, and replaced a timing-sensitive live-save response delay with an explicit test gate. The fixes preserve production behavior while making mobile accessibility and asynchronous form-state coverage deterministic.

## [2026-07-14 21:39] - Style: normalize audit-ingestion test layout
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `tests/Feature/AuditIngestionSecurityTest.php`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None.
**Summary:** Applied the repository's current Pint class-separation rule to the audit-ingestion regression suite; behavior is unchanged and the focused formatting check passes in Docker.

## [2026-07-14 21:36] - Web: preserve scoped read-only context
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Http/Controllers/Admin/DeviceController.php`, `app/Http/Controllers/Admin/DeviceGroupController.php`
- `app/Http/Controllers/Admin/GroupController.php`, `app/Http/Controllers/Admin/StrategyController.php`
- `tests/Feature/AdminReadOnlyUiTest.php`, `tests/Feature/AdminResourceScopeTest.php`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None.
**Summary:** Scoped view-only delegates now retain the readable labels for current group, device-group, and strategy relationships without receiving edit controls or crossing their resource boundary. Regression fixtures now exercise valid in-scope relationships, MariaDB UUID values, and independent authenticated browser sessions. Nine focused MariaDB tests / 141 assertions, Pint, targeted PHPStan, and diff checks passed in Docker.

## [2026-07-14 20:37] - Security: encrypt authenticator secrets at rest
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Support/TotpSecretFormat.php`, `app/Models/User.php`
- `app/Http/Controllers/Admin/TwoFactorController.php`
- `database/migrations/2026_07_14_100007_encrypt_two_factor_secrets.php`
- `tests/Feature/AdminTwoFactorTest.php`, `tests/Feature/TotpSecretEncryptionTest.php`, `tests/Feature/TotpSecretMigrationTest.php`
- `docker-compose.yml`, `docker-compose.dev.yml`, `examples/full-stack.docker-compose.yml`
- `README.md`, `docker/README.md`, `Wiki/core/15-security.md`, `DevOps/logs/agent-changelog.md`
**Database/API Changes:** `users.two_factor_secret` becomes nullable `TEXT`; existing Base32 seeds are encrypted idempotently with the application key. The model and HTTP/API shapes are unchanged. Rollback decrypts only with the current or configured previous keys and aborts on unknown/corrupt values.
**Summary:** TOTP seeds now use the framework's encrypted model cast, enrollment candidates are explicitly encrypted inside database-backed sessions, valid in-flight plaintext sessions upgrade once, and corrupt values fail closed. Migration preflight prevents partial rewrites, setup/recovery responses are private/no-store, runtime Compose surfaces forward current/previous application keys, and deployment documentation covers coupled database/key backups, rotation, replicas, and maintenance migration. Twenty-seven focused MariaDB tests / 270 assertions, migration up/down/reapply, Pint, targeted PHPStan, all Compose validations, and diff checks passed in Docker.

## [2026-07-14 12:28] - Security: protect recovery codes at rest
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Support/RecoveryCodeProtector.php`, `app/Services/TwoFactorService.php`
- `app/Http/Controllers/Admin/TwoFactorController.php`
- `database/migrations/2026_07_14_100006_hash_two_factor_recovery_codes.php`
- `tests/Feature/AdminTwoFactorTest.php`, `tests/Feature/RecoveryCodeSecurityTest.php`
- `.env.example`, `Wiki/core/15-security.md`, `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Existing plaintext recovery-code JSON values are replaced with versioned keyed digests. Rollback invalidates protected recovery lists because their plaintext is intentionally unrecoverable; TOTP authenticators remain valid.
**Summary:** Recovery codes now use domain-separated HMAC-SHA-256 digests keyed by the current or previous application keys, legacy rows migrate idempotently under row locks, and malformed entries fail closed. Enrollment renders plaintext exactly once in a private no-store response instead of persisting it in the database session. Twenty-four related tests / 243 assertions, Pint, targeted PHPStan, SQLite/MariaDB migration up/down/reapply, and diff checks passed in Docker.

## [2026-07-14 12:21] - Security: serialize recovery-code consumption
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Services/TwoFactorService.php`
- `tests/Feature/RecoveryCodeSecurityTest.php`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None.
**Summary:** Recovery-code verification now reloads and consumes the current database value under a transaction and row lock without dirtying the caller model. Concurrent or stale requests cannot reuse a consumed code, and a later unrelated caller save cannot resurrect one. Twenty related tests / 211 assertions, Pint, targeted PHPStan, and diff checks passed in Docker.

## [2026-07-14 12:15] - Security: bind pending 2FA to credential version
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Http/Controllers/Admin/TwoFactorController.php`
- `tests/Feature/AdminTwoFactorTest.php`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. Existing pending-challenge session keys and HTTP behavior are unchanged.
**Summary:** Extended the HMAC-protected admin two-factor login marker to bind the account's credential version as well as its password hash. A version-only credential revocation now invalidates a pending challenge even if the hash does not change. Eleven focused tests / 101 assertions, Pint, targeted PHPStan, and diff checks passed in Docker.

## [2026-07-14 12:06] - Security: protect CLI account password input
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Console/Commands/CreateUser.php`
- `tests/Feature/CreateUserCommandTest.php`
- `README.md`, `QUICKSTART.md`, `docs/DEVELOPMENT.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. The CLI keeps its deprecated positional password form for compatibility, while the safe default is a non-trimming hidden confirmation prompt and automation can use `--password-stdin`.
**Summary:** Prevented accidental password echo, console-markup injection, and state-changing reset side effects. CLI password assignments now share the 12–255 character policy, reject echoed terminal input and invalid usernames/email before mutation, preserve disabled state and existing administrator authority, treat `--admin` as grant-only, and roll back email/authority changes when a federated reset is denied. Twenty-three related tests / 153 assertions, focused Pint, targeted PHPStan, and diff checks passed in Docker.

## [2026-07-14 10:32] - Security: bind LDAP identities explicitly
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Services/LdapService.php`, `app/Models/LdapIdentity.php`
- `app/Http/Controllers/Admin/AuthController.php`, `app/Http/Controllers/Api/LoginController.php`
- `database/migrations/2026_07_14_100004_create_ldap_identities_table.php`
- `config/ldap.php`, `.env.example`
- `tests/Feature/LdapIdentitySecurityTest.php`
- `Wiki/core/15-security.md`, `docs/modernization/01-architecture-and-current-state.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Adds `ldap_identities` with unique local-user and provider/subject bindings. Login response shapes are unchanged; ambiguous pre-existing usernames create a separate collision-safe LDAP account instead of being linked.
**Summary:** Closed local and delegated administrator takeover through LDAP username collisions. Login now uses only the exact persisted directory identity, requires an immutable configured subject, keeps links/linked usernames stable, and handles concurrent first login transactionally. Five focused tests / 54 assertions, 59 authentication regression tests / 390 assertions, Pint, targeted PHPStan, and migration up/down/reapply passed.

## [2026-07-14 10:30] - Security: fail closed on unknown device enrollment
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Http/Controllers/Api/SystemController.php`, `app/Services/DeviceAutoRegistrationGuard.php`
- `config/rustdesk.php`, `.env.example`
- `docker-compose.yml`, `docker-compose.dev.yml`, `examples/full-stack.docker-compose.yml`
- `tests/Feature/DeviceAutoRegistrationSecurityTest.php` and related telemetry/default-strategy regression tests
- `QUICKSTART.md`, `Wiki/core/15-security.md`, `docs/modernization/02-client-api-contract.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Unknown devices now fail closed by default (`require_deployment=true`, `auto_register=false`) and retain the stock `{}` / `ID_NOT_FOUND` rejection shapes. Existing approved-device shapes are unchanged.
**Summary:** Prevented unauthenticated first-claim registration, strategy-secret disclosure, unbounded device/webhook growth, and disconnect consumption by unknown callers. Explicit legacy enrollment remains available with 30/source/minute, 100 global/minute, and 5,000 total-device defaults. Seventy-one related tests / 382 assertions, Pint, targeted PHPStan, all Compose validations, and diff checks passed.

## [2026-07-14 10:19] - Security: protect OAuth identity trust roots
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Http/Controllers/Admin/OauthProviderController.php`, `app/Models/AdminRole.php`
- `resources/views/admin/oauth_providers/{index,edit}.blade.php`
- `tests/Feature/OauthProviderAuthorizationSecurityTest.php`
- `Wiki/core/15-security.md`, `docs/modernization/12-access-control-design.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. Delegates retain redacted `oauth.view`; provider creation, mutation, and deletion now require a full administrator. Deleting a provider also deletes its `UserThird` links transactionally.
**Summary:** Closed delegated full-admin impersonation through provider replacement. Linked identities can no longer cross silently to a different provider key, type, client, or issuer, and an old `op` cannot inherit links after deletion/recreation. Eleven focused SSO/read-only tests / 105 assertions, Pint, targeted PHPStan, and diff checks passed.

## [2026-07-14 10:12] - Security: bind stock-client TOTP challenges
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Http/Controllers/Api/LoginController.php`, `app/Services/TwoFactorService.php`
- `tests/Feature/TotpLoginChallengeSecurityTest.php`
- `Wiki/core/15-security.md`
- `docs/modernization/{02-client-api-contract,11-client-feature-opportunities,16-response-contract}.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Reuses the hashed `verify_codes` challenge fields. The stock TOTP first response is now `type:email_check`, `tfa_type:tfa_check` with an opaque secret and user payload; the passwordless second request requires the exact bound challenge and matching `verificationCode`/`tfaCode`.
**Summary:** Restored the current Flutter TOTP handshake while preserving password-plus-TOTP custom clients. Bound the second step to the user, RustDesk ID, UUID, first-factor proof, five-minute lifetime, five row-local guesses, supersession, row-locked consumption, and replay rejection. Forty-six related authentication tests / 310 assertions, Pint, targeted PHPStan, and diff checks passed.

## [2026-07-14 10:08] - Security: harden recording uploads
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Http/Controllers/Api/RecordController.php`, `app/Services/RecordingService.php`
- `app/Http/Middleware/{AuthorizeRecordingUpload,ThrottleRecordingUploads}.php`
- `app/Models/Recording.php`, `config/recordings.php`, `routes/api.php`
- `database/migrations/2026_07_14_100002_bind_recording_uploads_to_source_ip.php`
- `tests/Feature/RecordingUploadSecurityTest.php`
- `.env.example`, `docker-compose.yml`, `docker-compose.dev.yml`, `examples/full-stack.docker-compose.yml`
- `QUICKSTART.md`, `docs/modernization/{02-client-api-contract,11-client-feature-opportunities,16-response-contract}.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Adds nullable `recordings.source_ip`. `/api/record` is disabled by default and requires an explicit source IP/CIDR or 32+ character upload token when enabled; accepted stock-client response shapes remain `{}` / `{error}`.
**Summary:** Replaced anonymous unbounded recording writes with a fail-closed upload boundary, per-source ownership and throttling, exclusive filename creation, sequential exact-length writes, protected completed recordings, and finite chunk/file/storage/file-count/active-upload quotas. Malformed and all-address CIDRs fail closed. Fifteen focused tests / 110 assertions, Pint, targeted PHPStan, route-order checks, and all Compose validations passed.

## [2026-07-14 10:02] - Security: authorize audit session notes
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Http/Controllers/Api/AuditController.php`
- `tests/Feature/AuditNoteAuthorizationTest.php`, `tests/Feature/ApiResponseTest.php`
- `Wiki/core/15-security.md`, `docs/modernization/{02-client-api-contract,16-response-contract}.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. Denied GUID lookups remain HTTP 200 JSON `""`; denied or invalid note updates remain HTTP 200 `{}` no-ops.
**Summary:** Closed cross-account GUID disclosure and note modification by independently scoping both the lookup and update to devices accessible through ownership, delegated group grants, or full administration. Added bounds for peer, session, guid, and note inputs. Sixteen focused tests / 74 assertions, Pint, and targeted PHPStan passed.

## [2026-07-14 10:00] - Security: bind email login challenges
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Http/Controllers/Api/LoginController.php`, `app/Services/TwoFactorService.php`
- `app/Models/VerifyCode.php`
- `database/migrations/2026_07_14_100003_harden_email_login_challenges.php`
- `tests/Feature/EmailLoginChallengeSecurityTest.php`
- `Wiki/core/15-security.md`, `docs/modernization/{02-client-api-contract,16-response-contract}.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Adds hashed challenge, attempt-budget, and consumption fields to `verify_codes`; retires legacy plaintext codes. The stock intermediate response is now `type:email_check` with an opaque secret and user payload.
**Summary:** Bound email verification to the exact user, RustDesk ID, UUID, and a 64-character per-attempt secret; stored only hashes; enforced five-minute expiry, five row-local guesses under lock, single-use consumption, replay rejection, and safe upgrade/rollback cleanup. Sixteen focused and related tests / 116 assertions, Pint, and targeted PHPStan passed.

## [2026-07-14 09:54] - Security: remove the production admin-password default
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Support/BootstrapAdminCredentials.php`, `config/bootstrap.php`
- `database/seeders/{DatabaseSeeder,DemoShowcaseSeeder}.php`
- `docker/{entrypoint,demo-shots}.sh`, `docker-compose.yml`, `docker-compose.dev.yml`, `examples/full-stack.docker-compose.yml`
- `.env.example`, `README.md`, `QUICKSTART.md`, `docker/README.md`, `docs/DEVELOPMENT.md`
- `tests/Unit/BootstrapAdminCredentialsTest.php`, `tests/Feature/BootstrapAdminSeederTest.php`
- `phpstan-baseline.neon`, `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. New production databases require an explicit safe `ADMIN_PASS` to create the first administrator; existing administrators and local/test fixtures are unchanged.
**Summary:** Removed the known production credential, rejected short/default/placeholder/repeated/username-derived bootstrap values, made failed seeds stop startup without writing the install marker, cleared stale configuration before seeding, and removed the one-time password before caching configuration or starting Apache. Existing deployments may remove the variable after bootstrap. Twenty-two focused tests / 40 assertions, Pint, targeted PHPStan, shell syntax, and Compose validation passed.

## [2026-07-14 09:48] - Security: neutralize formulas in CSV exports
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Http/Controllers/Admin/Concerns/ExportsCsv.php`
- `tests/Feature/ExportCsvTest.php`
- `Wiki/core/15-security.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. CSV contents remain otherwise unchanged; dangerous text cells gain a leading apostrophe.
**Summary:** Routed every admin CSV row through a shared cell encoder that detects formula prefixes even when hidden behind leading ASCII controls, whitespace, or repeated UTF-8 BOMs. Covered `=`, `+`, `-`, and `@` vectors. Eight focused tests / 28 assertions plus Pint passed.

## [2026-07-14 09:47] - Security: escape runtime values in HTML mail
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Services/MailService.php`
- `tests/Feature/MailTemplateSecurityTest.php`
- `Wiki/core/15-security.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None.
**Summary:** Kept administrator-authored HTML template layout intact while centrally encoding every runtime placeholder as text, preventing usernames, device labels, audit messages, and links from injecting markup or event attributes into delivered and logged mail. One focused test / five assertions plus Pint passed.

## [2026-07-14 09:43] - Security: bind and bound audit ingestion
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Services/AuditIngestionGuard.php`, `app/Http/Controllers/Api/AuditController.php`
- `config/rustdesk.php`, `.env.example`
- `tests/Feature/{AuditIngestionSecurityTest,ApiResponseTest,AuditConnAuthTest,AuditSessionTest,WebhookTest}.php`
- `Wiki/core/15-security.md`, `docs/modernization/{02-client-api-contract,16-response-contract}.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Audit response shapes remain `{}`. Connection, file, and alarm writes now require the exact ID/UUID of an approved device; the unauthenticated legacy note shape no-ops unless it adds that UUID.
**Summary:** Added body and field ceilings, source-IP and per-device rate limits, exact `u64` session-ID decoding, and side-effect-free rejection before database, alarm, mail, or webhook work. The authenticated guid-based note flow remains available. Thirty-eight focused tests / 150 assertions plus Pint passed; current upstream RustDesk payload construction was checked against the official source.

## [2026-07-14 09:37] - Security: bind and limit OIDC token polling
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Services/OauthService.php`, `app/Http/Controllers/Api/OauthController.php`
- `app/Models/OauthSession.php`
- `database/migrations/2026_07_14_100001_add_delivery_state_to_oauth_sessions_table.php`
- `tests/Feature/{OidcPkceTest,OidcDestinationSecurityTest}.php`
- `docs/modernization/02-client-api-contract.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Adds `oauth_sessions.delivery_count` and nullable `delivered_at`. OIDC poll response shapes are unchanged; polls now require the originating `id`/`uuid` and allow at most two deliveries in 15 seconds.
**Summary:** Removed the bearer-like poll code and token body from logs, bound token delivery to the device that began the flow, required bounded non-empty device identity, serialized delivery with a database lock, and erased the stored AuthBody after one short retry. Forty-nine focused OIDC/SSO tests / 129 assertions plus Pint passed.

## [2026-07-14 09:34] - Security: bind device telemetry to stored identity
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Http/Controllers/Api/SystemController.php`
- `tests/Feature/DeviceTelemetrySecurityTest.php`
- `docs/modernization/02-client-api-contract.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Heartbeat/sysinfo wire shapes are unchanged. Existing devices now require the exact stored UUID; deployment-gated and unapproved devices receive the existing empty/`ID_NOT_FOUND` responses without mutation or policy delivery.
**Summary:** Closed unauthenticated device-ID takeover and Strategy/disconnect disclosure paths by making telemetry fail closed on missing, oversized, blank legacy, or mismatched identities; stopped heartbeat from bypassing deployment gating; and withheld all mutation/policy/command behavior from unapproved devices. Thirty-five focused device and contract tests / 132 assertions plus Pint passed.

## [2026-07-14 09:30] - Security: require explicit trusted proxies
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `bootstrap/app.php`, `config/trustedproxy.php`, `.env.example`
- `docker-compose.yml`, `docker-compose.dev.yml`, `examples/full-stack.docker-compose.yml`
- `tests/Feature/TrustedProxySecurityTest.php`
- `README.md`, `Wiki/core/15-security.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Adds optional `TRUSTED_PROXIES`; forwarded headers are ignored by default. Routes and wire formats are unchanged.
**Summary:** Removed wildcard proxy trust so direct clients cannot forge the IP used by login throttles and API-key allowlists. Operators behind a sanitizing reverse proxy can explicitly list exact IPs/CIDRs; wildcard, `REMOTE_ADDR`, malformed, and all-network entries are rejected. Verified the exploit before the fix and passed 20 focused security/rate-limit tests / 120 assertions, Pint, PHPStan, configuration caching, and all three Compose validations.

## [2026-07-14 09:25] - Security: restrict generic OIDC egress
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Services/{OauthService,OidcDestinationGuard,OidcDnsResolver}.php`
- `config/rustdesk.php`, `.env.example`
- `tests/Feature/{OidcDestinationSecurityTest,OidcPkceTest,AdminSsoLoginTest}.php`
- `Wiki/core/15-security.md`, `docs/modernization/08-build-log.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Adds optional `RUSTDESK_OIDC_ALLOWED_PORTS` configuration (default `443`). Inbound OIDC routes and response shapes are unchanged.
**Summary:** Added a fail-closed outbound boundary for generic OIDC issuer discovery, authorization, token, and userinfo endpoints: HTTPS/public-network validation, exact issuer assertion, per-hop DNS revalidation and cURL pinning, disabled redirects/proxies/reuse, and credential-safe failure logs. Public cross-host providers and PKCE remain supported, with 47 focused tests / 117 assertions plus clean Pint and PHPStan gates.

## [2026-07-14 09:23] - Security: bind deployment tokens and device assignment
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Services/DeploymentService.php`
- `tests/Feature/{ApiResponseTest,DeploymentSecurityTest}.php`
- `docs/modernization/02-client-api-contract.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Deployment and CLI assignment response formats are unchanged. Existing-device assignment now requires the stored UUID, and tokens stop authorizing when their owner is disabled or loses `deploy.edit`.
**Summary:** Closed the deploy-token device takeover path by requiring exact device identity, continuously revalidating token-owner status and permissions, and limiting cross-user assignment to full administrators. Added coverage for omitted/mismatched UUIDs, revoked privileges, disabled owners, delegated operators, and the retained full-admin workflow.

## [2026-07-14 09:21] - Security: suspend disabled address-book shares
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Models/AddressBook.php`
- `app/Http/Controllers/Api/AddressBookController.php`
- `tests/Feature/SharedAddressBookTest.php`
- `docs/modernization/12-access-control-design.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. Shared profile and direct book access now honor the existing `is_shared` state; wire shapes are unchanged.
**Summary:** Made retained collaborator grants dormant whenever an owner pauses sharing, omitted disabled books from shared-profile discovery, and preserved collaborator rows for safe restoration when sharing is re-enabled. Focused coverage confirms former collaborators cannot list, read, or mutate a disabled book while owner access remains unchanged.

## [2026-07-14 09:17] - CI security: pin third-party GitHub Actions
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `.github/workflows/{ci,docker-publish}.yml`
- `docker/README.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None.
**Summary:** Replaced every movable third-party GitHub Action tag with the exact upstream commit behind its intended major release, retained readable major-version comments, and documented the review and update process. Workflow behavior and action major versions are unchanged; all 14 references were syntax-checked and verified as full 40-character revisions.

## [2026-07-14 09:08] - Build security: pin Docker and toolchain inputs
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `docker/Dockerfile.{toolchain,runtime}`, `docker/compose.toolchain.yml`
- `docker-compose.yml`, `docker-compose.dev.yml`, `examples/full-stack.docker-compose.yml`
- `docker/README.md`, `README.md`, `docs/modernization/07-rewrite-plan-php.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None.
**Summary:** Pinned every third-party Docker build and Compose input to an exact release plus multi-architecture digest, replaced the privileged NodeSource download-and-shell step with Node 24.18.0 from its verified official image, matched Playwright 1.61.0 to the lockfile, documented safe pin updates, and kept the first-party `latest` release channel overrideable for operators who require a tag-and-digest deployment lock.

## [2026-07-14 09:07] - Frontend supply chain: reproducible assets and notices
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `scripts/copy-admin-vendor.mjs`, `package.json`, `eslint.config.mjs`, `.gitattributes`
- `public/assets/vendor/` (generated runtime assets, full license texts, and third-party notice)
- `.github/workflows/{ci,docker-publish}.yml`
- `Wiki/core/06-design-system.md`, `docs/DEVELOPMENT.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None.
**Summary:** Made checked-in browser dependencies byte-for-byte reproducible from the lockfile, removed dangling font/source-map references, included the complete redistribution notices and upstream license texts, added fail-closed inventory/drift verification, moved CI to locked script-disabled installs on supported Node 24.18.0, and made both CI and image publication block on vendor divergence.

## [2026-07-14 09:06] - Security: redact webhook credentials and delivery errors
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Support/WebhookUrlRedactor.php`
- `app/Models/{Webhook,WebhookDelivery}.php`
- `app/Services/WebhookService.php`
- `resources/views/admin/webhooks/{index,deliveries}.blade.php`
- `tests/Feature/WebhookCredentialRedactionTest.php`
- `Wiki/core/15-security.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. Webhook delivery continues to use the stored raw destination internally; inbound routes and RustDesk client wire behavior are unchanged.
**Summary:** Centralized credential-safe webhook labels and error filtering, hid raw URL/secret/error fields from model serialization, sanitized transport failures before logging and persistence, re-sanitized legacy history at render time, and limited view-only delegates to redacted configuration/history without mutation or resend controls.

## [2026-07-14 08:54] - WebUI review: resilient workflows and permission-aware views
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `public/assets/{css/theme-dark.css,js/app.js}`
- `app/Http/Controllers/Admin/AddressBookController.php`
- `resources/views/admin/{address_books,deploy_tokens,device_groups,devices,groups,ldap,oauth_providers,partials,settings,strategies,users}/`
- `resources/views/admin/{client_config,recordings,sessions,two_factor}/`
- `e2e/{accessibility,gui,login,screenshots}.spec.ts`
- `tests/Feature/{AdminAddressBookTest,AddressBookImportExportTest,AdminReadOnlyUiTest}.php`
- `DESIGN.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. Existing server-side permission boundaries and RustDesk client wire behavior are unchanged.
**Summary:** Corrected modal validation recovery, nested confirmation and Enter-submit behavior, live-save races, stale combobox requests, clipboard fallbacks, persistent navigation state, mobile drawer focus/inert handling, narrow-screen overflow, and decorative icon semantics. View-only delegates now receive complete, non-mutating device, group, strategy, settings, OAuth, deploy-token, and address-book screens instead of misleading write controls, with focused feature, responsive, interaction, and accessibility regressions.

## [2026-07-14 08:42] - Security: prevent webhook server-side request forgery
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Services/{WebhookDestinationGuard,WebhookDnsResolver,WebhookService}.php`
- `app/Http/Controllers/Admin/WebhookController.php`
- `config/rustdesk.php`, `.env.example`
- `composer.json`, `composer.lock`
- `tests/Feature/{WebhookDestinationSecurityTest,WebhookTest}.php`
- `Wiki/core/15-security.md`, `docs/api/README.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Requires PHP `ext-curl`; adds optional `RUSTDESK_WEBHOOK_ALLOWED_PORTS` configuration (default `80,443`). No schema or inbound/RustDesk wire changes.
**Summary:** Added send-time public-destination validation for every webhook attempt, rejected ambiguous/non-canonical IPs and non-public IPv4/IPv6/DNS answers, pinned cURL to the validated address, disabled redirects/proxies/connection reuse, and restricted transport protocols and ports. Blocked attempts are recorded as failed deliveries without reaching the HTTP transport, with retry, redirect, DNS-rebinding, and address-range regression coverage.

## [2026-07-14 08:38] - Security: separate alarm and recording deletion permissions
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Models/AdminRole.php`
- `routes/web.php`
- `resources/views/admin/alarms/index.blade.php`
- `resources/views/admin/recordings/index.blade.php`
- `tests/Feature/AlarmRecordingAuthorizationTest.php`
- `docs/modernization/12-access-control-design.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Added `alarms.edit` and `recordings.edit` console permissions. No schema, RustDesk client route, or wire-format changes.
**Summary:** Changed alarm and recording deletion from view permission to explicit edit permission, hid destructive controls from view-only delegates, preserved recording downloads for viewers, and added denial/allow/full-admin regression coverage. Existing delegated view roles do not silently gain deletion authority.

## [2026-07-14 08:30] - Security: harden client deployment command generation
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Services/ClientConfigService.php`
- `app/Http/Controllers/Admin/ClientConfigController.php`
- `app/Http/Controllers/Admin/StrategyController.php`
- `app/Http/Controllers/Api/V1/StrategyController.php`
- `resources/views/admin/client_config/index.blade.php`
- `routes/web.php`
- `tests/Feature/ClientConfigTest.php`
- `tests/Feature/StrategyOptionSecurityTest.php`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** Added a CSRF-protected `POST /admin/client-config` generation route. Existing `GET /admin/client-config` deep links remain supported for non-sensitive fields; RustDesk client wire routes are unchanged.
**Summary:** Moved unlock-PIN generation out of URLs, prevented PIN repopulation, added no-store/no-referrer responses, allowlisted deployment option keys and PIN characters, rejected control characters, and generated correctly quoted POSIX and PowerShell commands. Unsafe legacy strategy data now produces a refusal warning instead of executable output, with hostile-input, permission, CSRF, and API regression coverage.

## [2026-07-14 08:28] - Security: close delegated administrator escalation paths
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `app/Http/Controllers/Admin/{AdminRole,ApiKey,User}Controller.php`
- `app/Http/Controllers/Api/V1/UserController.php`
- `app/Http/Middleware/ApiKeyAuth.php`
- `app/Models/{AdminRole,ApiKey}.php`
- `resources/views/admin/{admin_roles,api_keys,users}/` and `resources/views/admin/partials/sidebar.blade.php`
- `routes/web.php`
- `tests/Feature/ApiKeyAuthorizationTest.php`
- `docs/api/{README.md,openapi.yaml}`
- `docs/modernization/{12-access-control-design,17-feature-research-2026-06}.md`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** The admin REST API no longer accepts `is_admin` on user writes and refuses mutation of privileged accounts. Added `api_keys.view` / `api_keys.edit` console permissions; RustDesk client wire routes are unchanged.
**Summary:** Closed the delegated-admin-to-full-admin escalation chain: API keys are owner-bound and cannot exceed or outlive their owner's current permissions, administrator promotion and privileged-account takeover are excluded from API writes, and only full administrators can assign or mutate administrative authority. Delegated user managers retain ordinary-account management, with server-side denial and permission-aware UI regression coverage.

## [2026-07-14 08:09] - Security: prevent stored XSS in admin script data
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `resources/views/admin/settings/index.blade.php`
- `resources/views/admin/strategies/edit.blade.php`
- `tests/Feature/AdminInlineScriptSerializationTest.php`
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None.
**Summary:** Replaced unsafe custom `@json` flags with Laravel `Js::from()` in both stored-value script contexts and added hostile `</script>` regression coverage so settings or strategy values cannot terminate the enclosing script.

## [2026-07-13 22:56] - Full admin console WebUI modernization
**Agent:** rustdesk-api (OpenAI Codex / GPT-5)
**Files Modified:**
- `public/assets/css/theme-dark.css`, `public/assets/js/app.js`, `public/assets/vendor/`, `scripts/copy-admin-vendor.mjs`, `package.json`, `package-lock.json`
- `resources/views/layouts/admin.blade.php`, all admin/auth Blade views and shared partials under `resources/views/admin/`
- `playwright.config.ts`, `e2e/{login,gui,accessibility,screenshots}.spec.ts`, `tests/Feature/OauthPresetsTest.php`
- `DESIGN.md`, `Wiki/core/06-design-system.md`, `docs/modernization/{08-build-log,09-port-status}.md`, `docs/screenshots/` gallery and README
- `DevOps/archive-plans/web-ui-design-modernization.md`, `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None. Routes, permissions, schema, RustDesk JSON keys, and wire behavior are unchanged.
**Summary:** Rebuilt the complete Blade/jQuery/Bootstrap admin and authentication UI around a responsive warm-mineral dark/light design system with local pinned assets and accessible shared interactions; regenerated the gallery and verified 557 PHPUnit assertions, Pint (196 files), PHPStan (0 errors), JavaScript gates, Blade caching, a green 46-pass/6-skip Playwright matrix, and 320px reflow. Changes remain local, uncommitted, and unpushed for final review.
## [2026-07-13 21:17] - Design plan: replace AI-blue dark palette with warm mineral system
**Agent:** rustdesk-api (Codex / GPT-5)
**Files Modified:**
- `DevOps/plans/web-ui-design-modernization.md` (revised visual direction, provisional accessible dark-palette roles/values, color-distribution rule, and review question)
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None.
**Summary:** Refined the proposed admin-console identity away from the generic blue-black/iris/cyan “AI dashboard” look toward warm carbon and mineral graphite surfaces, bone text, oxidized-copper actions, and restrained sea-glass/moss/ochre/clay semantic colors; an initial contrast calculation informed the provisional token values.

## [2026-07-13 20:52] - Plan: second-generation admin console UI/UX modernization
**Agent:** rustdesk-api (Codex / GPT-5)
**Files Modified:**
- `DevOps/plans/web-ui-design-modernization.md` (new proposed plan grounded in the current Blade views, design contract, screenshots, and UI test baseline)
- `DevOps/logs/agent-changelog.md`
**Database/API Changes:** None.
**Summary:** Audited the complete admin WebUI and created a review-gated modernization roadmap covering product direction, information architecture, independent visual identity, design tokens/components, shell/navigation, representative pilots, responsive and WCAG 2.2 AA-oriented behavior, local asset delivery, phased page migration, and visual/accessibility regression gates without changing the Laravel/Blade/jQuery stack or RustDesk wire contract.

## [2026-07-11 14:05] - License: adopt GNU AGPL-3.0-or-later
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `LICENSE`: full verbatim GNU Affero General Public License v3.0 text (fetched from gnu.org).
- `composer.json`: `"license"` → `AGPL-3.0-or-later` (SPDX; `composer validate` passes).
- `README.md`: License section now states **AGPL-3.0-or-later** with a plain-language note on the network-use copyleft (hosted/modified versions must offer their source); Trademark section wording updated to reference the AGPL.
**Database/API Changes:** None.
**Summary:** Adopted the **AGPL-3.0-or-later** to keep the project strongly copyleft — anyone who modifies it and offers it to others, including as a network service, must release their corresponding source under the same license. Scope was swept for every own-project license reference (`LICENSE`, `composer.json`, README; `package.json` has no license field; the only in-source "MIT" strings are vendored Tailwind attribution and unrelated third-party dep metadata in `package-lock.json`, left as-is).

## [2026-07-11 13:40] - Default DB → MariaDB (SQLite optional); README production-focus + RD-API-Server rename
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `docker-compose.yml`, `docker-compose.dev.yml`: **MariaDB is now the default** — an active `db` service (mariadb:11 + healthcheck + `rustdesk-db` volume) wired to the app via `DB_*` env with `depends_on: condition: service_healthy`. SQLite demoted to an opt-in (documented "Prefer SQLite?" note). Header explains the performance rationale (SQLite is single-writer; bottlenecks as devices scale).
- `config/database.php`: default connection `sqlite` → `mysql` (env-overridable).
- `.env.example`: `DB_CONNECTION=mysql` with host/port/db/user/pass; SQLite shown as a commented alternative.
- `docker/entrypoint.sh`: clarified the SQLite path is only the bare-`docker run` fallback (compose provides MariaDB).
- `README.md`: renamed to **RD-API-Server** ("RD" = RustDesk shorthand, to avoid trademark friction) with an explicit "this is a self-hosted API server for the RustDesk client" framing; reworked **Quick start** around the production MariaDB compose with a copy-paste example compose + a pointer to `examples/full-stack.docker-compose.yml`; **extracted the Development section** to `docs/DEVELOPMENT.md`; updated the Stack line (MySQL/MariaDB default, SQLite optional).
- `docs/DEVELOPMENT.md` (NEW — toolchain build, quality gates, runtime-image build, CLI/admin + screenshot-regen commands, docs map).
- `QUICKSTART.md`: MariaDB default + `DB_PASSWORD`; flipped the "bigger fleets → MySQL" section to "small setups → SQLite (< ~50 devices)"; dev pointer → `docs/DEVELOPMENT.md`.
**Database/API Changes:** Default DB connection is now **MySQL/MariaDB** (was SQLite). No schema/wire change. Existing SQLite deployments keep working by setting `DB_CONNECTION=sqlite`.
**Summary:** Per the user: made the **performant database the default** (SQLite recommended only for < ~50 devices, with the single-writer rationale documented), refocused the README on **spinning up a production environment** via `docker-compose.yml` (+ the copyable full-stack example, one shown inline) and moved developer instructions into their own doc, and set up the **RD-API-Server** name (README explains the RustDesk connection; the GitHub repo rename + description update are done separately via `gh`). Validated: all migrations (incl. the 1.4.9 `audit_conns` one) run clean on **MariaDB** via `migrate:fresh --seed`; all three compose files pass `docker compose config`. Gate: Pint 196 files clean, PHPStan L5 0 errors, **164 PHPUnit passed** (557 assertions).

## [2026-07-11 13:15] - Docs: not-affiliated disclaimer + demo screenshots of the admin console
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `README.md`: added a prominent **"Not affiliated with RustDesk"** banner near the top and a **Trademark & affiliation** subsection under License; added a **📸 Screenshots** section (dashboard hero + a 2×2 of devices / strategy editor / connection logs / webhooks) linking to the gallery.
- `AGENT.md`: added an **Affiliation** note (independent third-party project; never present the UI as an official RustDesk product).
- `resources/views/admin/login.blade.php`: login footer now reads "Self-hosted API & admin console for the RustDesk client" + a small "Independent open-source project — not affiliated with or endorsed by RustDesk" line.
- `database/seeders/DemoShowcaseSeeder.php` (NEW — realistic, fictional demo dataset: 14 devices, 5 users, user/device groups, 3 strategies, 63 connection-audit rows incl. the 1.4.9 auth fields, alarms, login logs, address books + tags, webhooks, API keys; NOT wired into the default DatabaseSeeder so production installs stay clean).
- `e2e/screenshots.spec.ts` (NEW — Playwright capture spec; excluded from the CI gate).
- `docker/demo-shots.sh` (NEW — boots the app on the default sqlite DB with the showcase seed, backs up/restores your dev DB, and captures the gallery).
- `docs/screenshots/` (NEW — `README.md` gallery + 13 PNGs: dashboard, devices, strategies, strategy-editor, address-books, connection-logs, webhooks, alarms, sessions, api-keys, client-config, users, settings).
**Database/API Changes:** None (docs, a UI footer line, and a dev-only seeder/capture tooling).
**Summary:** Per the user's request: made the project's independence explicit (**not affiliated with / endorsed by RustDesk — separate third-party open-source implementation**) across the README, AGENT.md and the admin login page, and produced a visual showcase. Screenshots are captured from a live run of the app seeded with fictional demo data (example.com hosts, RFC-5737 IPs) — the connection-logs shot doubles as a showcase of the new **1.4.9 Auth column** (primary-auth + 2FA badges + controller-attribution indicator). Regenerate with `docker run --rm -v "$PWD":/app -w /app rustdesk-api-php-toolchain bash docker/demo-shots.sh`. Verified: Pint 196 files clean, PHPStan L5 0 errors, **164 PHPUnit passed** (557 assertions); Playwright capture spec passes.

## [2026-07-11 12:55] - Feat: RustDesk 1.4.9 connection-audit auth details + controller attribution
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `database/migrations/2026_07_11_100001_add_auth_details_to_audit_conns_table.php` (NEW — nullable `primary_auth` (tinyint), `two_factor` (tinyint), `conn_audit_ref` (string, indexed) on `audit_conns`).
- `app/Models/AuditConn.php`: added the three fields to `#[Fillable]`, cast `primary_auth`/`two_factor` to integer, added `PRIMARY_AUTH`/`TWO_FACTOR` label maps and `primaryAuthLabel()`/`twoFactorLabel()`/`authSummary()` helpers.
- `app/Http/Controllers/Api/AuditController.php`: `conn()` now parses the three optional 1.4.9 keys (kept null when omitted, distinguishing "not recorded" from an explicit value), enriches the new-connection alarm message with the auth summary, and adds `primary_auth`/`two_factor`/`conn_audit_ref` to the `connection.new`/`connection.closed` webhook payload. `ALARM_TYPES` gains code `9` → "Session-scope permission violation" (PR #15469).
- `app/Http/Controllers/Admin/AuditController.php`: connection-audit CSV export gains `primary_auth`, `two_factor`, `conn_audit_ref` columns.
- `resources/views/admin/audit/connections.blade.php`: new **Auth** column (primary-auth + 2FA badges) and a controller-attribution indicator (🔗) on the From cell when `conn_audit_ref` is present.
- `tests/Feature/AuditConnAuthTest.php` (NEW — 7 tests: persist auth details, backward-compat nulls, close carries none, alarm message includes the auth summary, alarm type 9 labelled, admin view renders labels, CSV includes the columns).
- `docs/modernization/02-client-api-contract.md`: added §8.1 documenting the three new wire keys (types/values/source PRs), the alarm type 9 addition, and the "audit is the only 1.4.9-affected surface" finding.
**Database/API Changes:** New nullable columns on `audit_conns`. `POST /api/audit/conn` now accepts optional `primary_auth` (int), `two_factor` (int), `conn_audit_ref` (string) — **no existing wire key renamed**; absent values stay null (backward-compatible with pre-1.4.9 clients and `close` events). `/api/audit/alarm` type `9` now labelled.
**Summary:** Implements the RustDesk **1.4.9** (2026-07-06) audit enrichments the user asked for — **#15456** (authentication details in the connection audit) and **#15407** (controller-user attribution). Wire keys were verified **verbatim against the raw PR diffs** (`patch-diff.githubusercontent.com/.../15456.diff`, `.../15407.diff`): `primary_auth` (1=Click, 2=TemporaryPassword, 3=PermanentPassword, 4=SwitchSides), `two_factor` (1=TOTP, 2=TrustedDevice) — both omitted client-side when `None`/0 — and the opaque `conn_audit_ref` token (stored verbatim; full user resolution additionally needs Pro **hbbs**-side work, out of scope per the PR, which only requires the API server to accept/store it). Also surfaced PR **#15469**'s new `SessionScopeViolation` alarm (type 9). Consistent with the OIDC wire-format guardrails: integers stay integers, omitted keys stay null (never `0`/`[]`). Verified: Pint 195 files clean, PHPStan L5 0 errors, **164 PHPUnit passed** (557 assertions; +7 in `AuditConnAuthTest`).

## [2026-06-23 18:20] - Docs: record the OIDC fix + audit other endpoints for the same pitfalls
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `docs/modernization/16-response-contract.md`: corrected §2.1 (`user.info` must be a present JSON **object** — `{}` is fine, `[]` is not; the PHP empty-array/`json_decode(...,true)` trap), added §2.4 (auth-query must return the AuthBody **at the top level**, not only `{body}` — the `{body}` unwrap is a post-2026-04 nightly-only client change), added a P0 resolution-log entry for the live-verified SSO fix (wrapper + `info` type + PKCE + DB session), refreshed the stale gate counts.
**Database/API Changes:** None (documentation).
**Summary:** Per the user's request after SSO started working live: documented the root cause + fix in the response-contract doc, and **audited every client-facing endpoint** for the same two pitfalls. Result — no other instances: all empty maps that the client parses already cast to `(object)` (heartbeat `config_options`/`extra`, `tag_colors`, `sysinfo`/`record` empty acks), the `{body}` wrapper existed only in auth-query (fixed), and password login sends a populated (object) `info`. The two general rules now in the doc — (a) emit empty maps as `{}` not `[]` (decode to objects, not assoc, on any round-trip), and (b) the auth-query AuthBody goes at the top level — are the durable guardrails for future endpoints.

## [2026-06-23 18:00] - Fix: keep user.info an object {} at top level (was re-encoded to [])
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Http/Controllers/Api/OauthController.php`: `authQuery` now `json_decode($json)` to **objects** (not assoc arrays) before adding `body`, so an empty `user.info` stays `{}` instead of being re-encoded as `[]`.
- `tests/Feature/OidcPkceTest.php`: assert the top-level response contains `"info":{}` and never `"info":[]`.
**Database/API Changes:** None beyond the prior commit; the top-level `user.info` is now correctly an object.
**Summary:** After moving the AuthBody to the top level (prior commit), the user's capture showed `"info":[]` at the top level — `json_decode(..., true)` had turned the empty `{}` into a PHP `[]`, which re-encoded as an array, and the client's serde `UserInfo` expects a map, so `from_value::<AuthBody>` still failed on `info:[]`. Decoding to objects preserves `{}`. The `body` mirror was always correct; this fixes the top-level copy the stable client actually reads. Verified: Pint 193 files clean, PHPStan L5 0 errors, **157 PHPUnit passed** (532 assertions); test now pins `"info":{}`.

## [2026-06-23 17:40] - Fix (real root cause): OIDC auth-query must return the AuthBody at top level
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Http/Controllers/Api/OauthController.php`: `authQuery` now returns the AuthBody (or `{error}`) **at the top level** AND mirrored under `body` (dual shape).
- `tests/Feature/OidcPkceTest.php` (+2: top-level + body for ready and pending).
**Database/API Changes:** `/api/oidc/auth-query` response shape: previously `{"body":"<json>"}` only; now `{<authbody fields>, "body":"<json>"}` (and `{error, body}` while pending).
**Summary:** Root-caused via a **verbatim diff against the working reference** (lejianwen/rustdesk-api), per the user's prompt. lejianwen's `OidcAuthQuery` returns `c.JSON(LoginRes{access_token,type,user})` and pending `gin.H{message,error}` — both **at the top level, no `body` wrapper**. The RustDesk client's `{body:String}` unwrap is a recent master change (client commit 4e30ee8d1, 2026-04-03) not yet in stable releases, so stable clients (and the reference) parse the auth-query response **directly** as `serde AuthBody`. Our server wrapped everything in `{"body":"…"}`, so the user's client ran `from_value::<AuthBody>` on `{"body":"…"}`, found no `access_token`/`user` at top level, failed deserialization, and polled forever — which is why the earlier `info:{}` change had no effect (the client never reached the inner body). Now we return the AuthBody at the top level (matching lejianwen + stable clients) and keep `body` for post-April clients; serde ignores unknown fields so both generations parse it. Verified: Pint 193 files clean, PHPStan L5 0 errors, **157 PHPUnit passed** (530 assertions; +2).

## [2026-06-23 17:10] - Fix: client OIDC rejected token (serde flatten) — shrink user.info to {}
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Services/OauthService.php`: OIDC `authBody` now sends `user.info` as an empty object `{}` (drops the `#[serde(flatten)]` UserSettings bools + `login_device_whitelist`); `auth_body` is stored as a raw JSON string and returned verbatim; the delivery log masks the token via string-replace so it shows the exact bytes (incl. `{}`) without mangling.
- `app/Models/OauthSession.php`: dropped the `auth_body => array` cast (store/return the JSON string verbatim, so `{}` survives instead of round-tripping to `[]`).
**Database/API Changes:** None (no schema change; `auth_body` column already JSON, now used as text). The OIDC auth-query token payload's `user.info` is now `{}`.
**Summary:** Diagnosed with the user's live data: **password login works** (parsed by the client's Dart layer) but **OIDC fails** with the byte-identical payload (parsed by the client's Rust `serde_json::from_value::<AuthBody>` via `HbbHttpResponse::parse`). The client received the full token on every poll yet kept polling — i.e. it silently failed to deserialize the body. The only serde-sensitive construct is the client's `UserInfo` `#[serde(flatten)] settings` — `flatten` + `from_value` is a long-standing serde failure mode for populated content. Shrinking `user.info` to `{}` (all client fields default) removes the flattened content so `from_value` succeeds; stored/returned as a raw string so the empty object isn't mangled by an array cast. Password login is untouched (separate `LoginController::userPayload`, Dart-parsed). Verified: Pint 193 files clean, PHPStan L5 0 errors, **155 PHPUnit passed**; delivery log confirms `"info":{}` in the exact bytes.

## [2026-06-23 16:50] - SSO: idempotent token delivery + diagnostics (client received token but kept polling)
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Services/OauthService.php`: `pollResult` no longer **one-shot-deletes** the session — it keeps returning the token until the session expires (pruned by `beginAuth`), so a client re-poll / parse retry can't lose it; logs the delivered payload (token masked) for diagnosis. `handleCallback` logs the resolved user. `authBody` clamps `status` to the client's valid `UserStatus` set (-1/0/1) so a stray value can't break AuthBody deserialization.
- `tests/Feature/OidcPkceTest.php`: updated the cross-instance test to assert **idempotent** delivery (token returned on re-poll; row persists until expiry).
**Database/API Changes:** None. Behaviour: the OIDC auth-query keeps returning the token for the session's lifetime instead of consuming it on first read.
**Summary:** From the user's API access logs the callback succeeded (success page, 200) and one `auth-query` poll returned the full token (745 B) — yet the client kept polling, i.e. it received the token but didn't complete. The auth body is byte-identical in shape to `LoginController::userPayload` (which the client accepts for password login), so the shape isn't the cause; the OIDC-specific risks were the **one-shot delete** (only one delivery chance) and any field that fails the client's strict deserialization. Made delivery idempotent, hardened `status`, and added payload/user logging so the next capture pinpoints any field mismatch. Verified: Pint 193 files clean, PHPStan L5 0 errors, **155 PHPUnit passed** (522 assertions).

## [2026-06-23 16:20] - Docs: clarify "override" vs default settings (can't be server-pushed)
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `resources/views/admin/strategies/edit.blade.php` (inline note: pushed options are soft defaults; true overrides need a signed custom client; gives the OSS lockdown recipe)
- `docs/modernization/17-feature-research-2026-06.md` (records the finding with client-source citations)
**Database/API Changes:** None (documentation / UI help only).
**Summary:** Investigated the advanced-settings "override" concept. Verified in client source that heartbeat strategies only set **soft defaults** (`config_options` → `Config::set_options`; `extra` is ignored), while locked **override-settings** come solely from the baked **custom-client** blob (`read_custom_client`), which is `sign::verify`'d against a hardcoded RustDesk public key — so a self-hosted server **cannot** forge override (locked) settings. Documented the OSS-equivalent lockdown (push the default + `hide-*-settings` + `disable-change-*` + `allow-remote-config-modification = N`, all already in the catalog) inline in the strategy editor and in the research doc. No false capability added. Verified: Pint 193 files clean, strategy-editor render tests pass.

## [2026-06-23 16:00] - Fix: client SSO hang ("Waiting account auth") on multi-instance deploys
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `database/migrations/2026_06_23_100004_create_oauth_sessions_table.php` (NEW — `oauth_sessions`, PK = polling `code`, carries op/ids/nonce/code_verifier/device + `auth_body` + `expires_at`)
- `app/Models/OauthSession.php` (NEW — string PK, `auth_body` json cast, `isExpired()`)
- `app/Services/OauthService.php` (the OIDC pending session now lives in the DB, not the cache: `beginAuth` inserts a row + prunes expired; `handleCallback` loads/updates it; `pollResult` reads + one-shot-deletes it; removed `Cache` + `cacheKey`)
- `tests/Feature/OidcPkceTest.php` (+2 — session persisted in DB; poll resolves across separate service instances)
**Database/API Changes:** New `oauth_sessions` table. No wire change — `/api/oidc/auth`, `/api/oauth/callback`, `/api/oidc/auth-query` behave identically, but the pending session is now shared storage.
**Summary:** Root-caused the client SSO hang from the user's screenshots: the browser reached our "Sign-in complete" page (so the callback succeeded and stored the AuthBody) yet the client stayed on "Waiting account auth" — i.e. the client's `/api/oidc/auth-query` poll never saw what the callback wrote. On a load-balanced deployment (host `rdr-api-1…`) the callback and the poll hit different instances/workers, and the pending session lived in a per-instance **cache**, so the poll missed it. Moved the pending OIDC session into the **database** (shared by every instance), which is also how a DB-backed reference server avoids this. Added a regression test that resolves the callback and the poll through **separate** OauthService instances. Verified: Pint 193 files clean, PHPStan L5 0 errors, **155 PHPUnit passed** (521 assertions; +2).

## [2026-06-23 15:30] - Client Config: deploy-time unlock PIN + Strategy→install-script generator
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Services/ClientConfigService.php` (`installScript()` — turns a config_options map + optional unlock PIN into per-OS `rustdesk --option <key> <value>` / `--set-unlock-pin` command blocks; quotes space-containing values)
- `app/Http/Controllers/Admin/ClientConfigController.php` (accepts `unlock_pin` + `strategy`; passes strategies list + selected strategy's script)
- `resources/views/admin/client_config/index.blade.php` (Default-unlock-PIN field + per-OS `--set-unlock-pin` card; Strategy picker + per-OS install-script card)
- `config/strategy_options.php` (align select values with the client: `approve-mode` adds explicit `password-click`; `verification-method` adds `use-both-passwords`)
- `tests/Feature/ClientConfigTest.php` (+4)
**Database/API Changes:** None. New optional query params on `/admin/client-config` (`unlock_pin`, `strategy`).
**Summary:** Verified against client source that the unlock PIN is stored encrypted per-device and is **not** strategy-pushable (only `disable-unlock-pin` is; the PIN is set via `rustdesk --set-unlock-pin`). So the Client Config generator now produces deploy-time CLI: a `--set-unlock-pin` command, and — turning a **Strategy** into a paste-ready install script — a block of `rustdesk --option <key> <value>` commands per OS (Linux/macOS/Windows), exactly matching how the user provisions clients at install. Also corrected two dropdowns to expose the client's real "both" values (`password-click`, `use-both-passwords`). Verified: Pint 191 files clean, PHPStan L5 0 errors, **153 PHPUnit passed** (517 assertions; +7).

## [2026-06-23 15:00] - Strategy catalog: add the missing advanced client settings
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `config/strategy_options.php` (+~22 options, audited against the client's `keys::KEYS_SETTINGS` + `keys::KEYS_BUILDIN_SETTINGS` in `libs/hbb_common/src/config.rs` — the canonical server-pushable policy sets): Performance — `enable-directx-capture`, `keep-awake-during-incoming-sessions`; Permissions — `enable-perm-change-in-accept-window`, `one-way-file-transfer`, `one-way-clipboard-redirection`, `file-transfer-max-files`; Password — `default-connect-password`, `remove-preset-password-warning`, `disable-unlock-pin`; Connection — `allow-insecure-tls-fallback`, `allow-hostname-as-id`, `register-device`, `allow-deep-link-password`, `allow-deep-link-server-settings`; Network — `disable-udp`, `allow-https-21114`, `use-raw-tcp-for-api`; new **Proxy** section — `proxy-url`/`proxy-username`/`proxy-password`; Restrictions — `main-window-always-on-top`, `allow-command-line-settings-when-settings-disabled`
- `tests/Feature/StrategyCatalogTest.php` (NEW, 3 — catalog completeness vs the new keys, editor render incl. Proxy section, save round-trip)
**Database/API Changes:** None (catalog/UI only; keys are the client's exact wire keys). Any key not in the catalog was already addable as a custom row — this just promotes the documented ones to first-class toggles/inputs.
**Summary:** Audited the strategy editor against RustDesk's advanced client settings (the rustdesk.com page 403s the fetcher, so grounded directly in the client source's `KEYS_SETTINGS`/`KEYS_BUILDIN_SETTINGS` — the authoritative list of what `config_options` can push). Added the ~22 documented policy options we were missing — proxy config, one-way transfer/clipboard, deep-link controls, insecure-TLS fallback, disable-UDP, DirectX capture, default connect password, unlock-PIN/ID restrictions, and more — each as the correct control type (toggle / number / text) using the client's exact keys. Verified: Pint 191 files clean, PHPStan L5 0 errors, **149 PHPUnit passed** (501 assertions; +3).

## [2026-06-23 14:35] - Sidebar: separate "Device Groups" from "User Groups"
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `resources/views/admin/partials/sidebar.blade.php` (added a **Device Groups** nav item — previously missing entirely, only reachable via cross-links; renamed the existing "Groups" → **User Groups**; grouped them next to Devices/Users; switched the Devices/Device Groups/Users/User Groups active-state checks to precise `str_starts_with` so `/admin/device-groups` no longer also highlights "Groups" and `/admin/devices` doesn't bleed onto device-groups)
**Database/API Changes:** None (navigation only).
**Summary:** Device Groups had no sidebar entry (hence "wasn't obvious"), and the old `str_contains($nav,'groups')` match made the user-Groups item light up on the device-groups page. Now the menu shows **Devices · Device Groups · Users · User Groups · Address Books** as distinct items (Device Groups gated by `device_groups.view`, with a distinct stack icon), and active highlighting is exact. Verified: 26 admin-page render tests pass (sidebar renders on every page); Pint clean.

## [2026-06-23 14:20] - Make default-group replacement explicit in the UI
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Http/Controllers/Admin/DeviceGroupController.php` (`index` passes the current `$defaultGroup` so the UI can name it)
- `resources/views/admin/device_groups/index.blade.php` (explanatory banner naming the current default; the "Set as default" button now carries a confirm that names the group it replaces and states the old default reverts to a normal group; badge reads "Default — new devices land here")
- `tests/Feature/DefaultDeviceGroupTest.php` (+1: index explains replacement)
**Database/API Changes:** None (UI/UX only).
**Summary:** Made it obvious that there is exactly **one** default device group and that choosing a new one replaces the current default. The list shows a banner ("Currently <name>… setting another replaces it; the previous default reverts to a normal group, its devices stay put") and the Set-as-default action confirms with the named current default before switching. Clarified the terminology after the user asked whether the old default becomes "shared" — it does not; "shared" is an address-book concept, device groups only have the single `is_default` flag, so the previous default simply becomes a normal group. Verified: Pint 190 files clean, PHPStan L5 0 errors, **146 PHPUnit passed** (470 assertions; +1).

## [2026-06-23 14:00] - Harden: enforce a single default device group
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Models/DeviceGroup.php` (`booted()` `saved` hook clears `is_default` on all other groups whenever one is saved as default — single-default invariant enforced on every code path, including direct `create`/`save`; `defaultId()` now `orderBy('id')` so the oldest wins deterministically if stray duplicates exist; `ensureDefaultId()` uses `firstOrCreate` to avoid duplicate "Default" groups under concurrent first-heartbeats)
- `tests/Feature/DefaultDeviceGroupTest.php` (+2: saving-as-default clears others; deterministic defaultId with stray duplicates)
**Database/API Changes:** None. Behaviour: at most one device group can be the default; if duplicates ever exist (manual DB edit), `defaultId()` deterministically picks the lowest id and the next save of any default collapses them to one.
**Summary:** Answered "what if multiple default groups exist?" by closing the gap. Previously the UI couldn't create duplicates (set-default clears-then-sets; `is_default` isn't form-editable), but a direct DB edit or a rare zero-groups registration race could. Now a model `saved` hook guarantees exactly one default regardless of path, `defaultId()` is deterministic, and the auto-create uses `firstOrCreate` to dodge the race. Verified: Pint 190 files clean, PHPStan L5 0 errors, **145 PHPUnit passed** (465 assertions; +2).

## [2026-06-23 13:45] - Auto-default device group (new devices never land in "None")
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Models/DeviceGroup.php` (`ensureDefaultId()` — returns the default group id, auto-provisioning one when none is designated: promotes the oldest group, else creates a "Default" group; gated by config)
- `config/rustdesk.php` (`devices.auto_default_group`, env `RUSTDESK_AUTO_DEFAULT_GROUP`, default true)
- `app/Http/Controllers/Api/SystemController.php` + `app/Services/DeploymentService.php` (device registration uses `ensureDefaultId()`)
- `app/Http/Controllers/Admin/DeviceGroupController.php` (`store` auto-marks the first/only group as default when none exists)
- `tests/Feature/DefaultDeviceGroupTest.php` (updated the "stay ungrouped" expectation to the new auto-default behavior; +3 tests: promote existing, create-when-none, disable flag, first-group-default)
**Database/API Changes:** None (no schema change). Behaviour change: with `auto_default_group` on (default), a new/ungrouped device now joins an auto-designated default group instead of "None"; set `RUSTDESK_AUTO_DEFAULT_GROUP=false` to keep the old "stay ungrouped unless a default is explicitly set" behaviour.
**Summary:** Followed up the manual "set default" device group with automatic defaulting, so devices never sit in "None" without admin action: on device registration (heartbeat / deploy) the server uses a default group, promoting the oldest existing group or creating a "Default" one if needed; and creating the first device group in the console now marks it default automatically. Opt-out via config. Pairs with the default-strategy fallback so a brand-new device gets both a group and a policy. Verified: Pint 190 files clean, PHPStan L5 0 errors, **143 PHPUnit passed** (461 assertions; +3).

## [2026-06-23 13:15] - Default-strategy fallback + "apply to all matching" device bulk
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- **Default strategy:** `database/migrations/2026_06_23_100003_add_is_default_to_strategies_table.php` (`is_default`), `app/Models/Strategy.php` (fillable + cast + `Strategy::default()`), `app/Services/StrategyService.php` (`resolveForDevice` now falls back to the default strategy when no device/user/device-group assignment matches — lowest priority), `app/Http/Controllers/Admin/StrategyController.php` (`setDefault`, single-default toggle), `routes/web.php`, `resources/views/admin/strategies/index.blade.php` (Default badge + star toggle)
- **Bulk "all matching":** `app/Http/Controllers/Admin/DeviceController.php` (`bulkUpdate` accepts `all=1`+`q`/`status` to apply across the whole filtered set, not just checked rows; reuses `devicesQuery`), `resources/views/admin/devices/index.blade.php` ("Select all N matching this filter" affordance + JS, sends the filter on submit)
- **Tests:** `tests/Feature/DefaultStrategyAndBulkAllTest.php` (NEW, 6)
**Database/API Changes:** `strategies` gains `is_default`. New admin route `POST /admin/strategies/{strategy}/default`. `POST /admin/devices/bulk` now also accepts `all`+`q`+`status`. Heartbeat strategy resolution gains a default fallback (no wire change).
**Summary:** Two requested fixes. (1) New devices with no assignment previously received no policy ("None"); now a strategy can be marked **Default** (star toggle on the Strategies list) and is pushed as the lowest-priority fallback — complementing the existing default **device group**. (2) The devices bulk-assign bar could only act on rows visible/selected on the current page; it now offers "Select all N matching this filter" to reassign owner / device group / strategy across the entire filtered set in one action. Verified: Pint 190 files clean, PHPStan L5 0 errors, ESLint clean, **140 PHPUnit passed** (450 assertions; +6).

## [2026-06-23 12:45] - Fix: implement OIDC PKCE (Keycloak login hung at "Waiting account auth")
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Services/OauthService.php` (PKCE end-to-end: `beginAuth` generates a verifier when `pkce_enable` and stores it in the pending session; `authorizationUrl` emits `code_challenge`+`code_challenge_method`; `oidcExchange` sends `code_verifier`; new `pkceVerifier()`/`pkceChallenge()`; `webAuthorizationUrl`/`webResolveUser` accept the verifier; **failure logging** added to discovery/token/userinfo so future failures are diagnosable)
- `app/Http/Controllers/Admin/AuthController.php` (admin SSO flow generates + stashes the PKCE verifier and passes it to the callback)
- `tests/Feature/OidcPkceTest.php` (NEW, 4)
**Database/API Changes:** None (wire shapes unchanged). The OIDC authorize URL now includes the PKCE challenge and the token request includes the verifier **when the provider has `pkce_enable`** — non-PKCE providers are unchanged.
**Summary:** Root-caused the client SSO hang ("Waiting account auth" never completing). The `oauth_providers` table carried `pkce_enable`/`pkce_method` (ported from the reference server) but our OIDC flow **ignored them** — it never sent `code_challenge`/`code_verifier`. A Keycloak client configured for PKCE therefore rejected the exchange, the callback never stored the AuthBody, and the client polled until timeout. Implemented PKCE for both the client device-login flow and the admin-console SSO flow, and added warning logs to the token/userinfo exchange (previously all failures were swallowed). Verified against the client contract (`account.rs` poll → `HbbHttpResponse::parse`); the inner/outer response shapes were already correct, so PKCE was the missing piece. Verified: Pint 188 files clean, PHPStan L5 0 errors, **134 PHPUnit passed** (431 assertions; +4).

## [2026-06-23 12:15] - Admin console SSO/OIDC sign-in (e.g. Keycloak)
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Services/OauthService.php` (parametrized the redirect URI through `authorizationUrl`/`socialiteDriver`/`fetchOauthUser`/`oidcExchange`; new public `webAuthorizationUrl()`, `webResolveUser()`, `loginProviders()` for an interactive web flow)
- `app/Http/Controllers/Admin/AuthController.php` (`ssoRedirect` + `ssoCallback` — state-checked OIDC sign-in that resolves the local user, enforces console-access rules, establishes the session; injects OauthService; `showLogin` passes `$ssoProviders`)
- `routes/web.php` (`GET /admin/sso/{op}`, `GET /admin/sso/{op}/callback` — unauthenticated)
- `resources/views/admin/login.blade.php` ("Sign in with <provider>" buttons), `resources/views/admin/oauth_providers/create.blade.php` (notes the console callback URL to register alongside the client one)
- `tests/Feature/AdminSsoLoginTest.php` (NEW, 5)
**Database/API Changes:** New console routes `/admin/sso/{op}` + `/admin/sso/{op}/callback`. Reuses the existing `oauth_providers` configs. The console SSO callback (`/admin/sso/<op>/callback`) must also be registered as a valid redirect URI with the IdP (distinct from the client `/api/oauth/callback`).
**Summary:** The OAuth/OIDC providers (previously client-only) now also power **admin-console** sign-in. The login page shows a "Sign in with <provider>" button per enabled provider; the flow uses a session-stored CSRF state, exchanges the code via the same OauthService logic (now redirect-URI-parametrized), resolves the local user, and enforces the same console-access rules as password login (full admin or a delegated role). SSO is treated as the trust anchor, so the local TOTP challenge is skipped (the IdP owns MFA). Verified: Pint 187 files clean, PHPStan L5 0 errors, **130 PHPUnit passed** (418 assertions; +5).

## [2026-06-23 11:30] - SSO provider presets (Keycloak-first) + dashboard activity metrics
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- **SSO presets (research #12):** `config/oauth_presets.php` (NEW — Keycloak first, then Authentik / Entra ID / Okta / Google / GitHub / generic OIDC; each carries type, scopes, PKCE, issuer placeholder + setup hint), `app/Http/Controllers/Admin/OauthProviderController.php` (`create` passes `$presets` + `$redirectUri`), `resources/views/admin/oauth_providers/create.blade.php` ("Quick setup" picker that prefills the form via JS + a copyable Redirect URI to register with the IdP)
- **Dashboard metrics (research #5 follow-up):** `app/Http/Controllers/Admin/DashboardController.php` (new-devices-per-day 14-day series + a period-over-period `trend()` delta on the Sessions card), `resources/views/admin/dashboard.blade.php` (two-series "Activity" chart + trend pill on stat cards), `public/assets/js/app.js` (`RD.areaChart` now accepts an array of colors — backward-compatible)
- `docs/modernization/17-feature-research-2026-06.md` (marked #12 + metrics follow-up done; backlog noted exhausted of clean server-side wins)
- **Tests:** `tests/Feature/OauthPresetsTest.php` (NEW, 3 — presets + redirect URI render, Keycloak first, dashboard activity renders)
**Database/API Changes:** None. The OAuth create form gains a guided-setup picker (UI only — login flow unchanged); the dashboard shows a second trend series + a sessions delta.
**Summary:** Guided SSO setup with a Keycloak emphasis — pick a provider and the form prefills type/scopes/PKCE and the issuer shape, and the exact Redirect URI to register is shown + copyable (Keycloak issuer `https://<host>/realms/<realm>`). Also enriched the dashboard: the activity chart now plots Connections **and** New devices over 14 days, and the Sessions (24h) card shows an up/down delta vs the prior 24h. Verified: Pint 186 files clean, PHPStan L5 0 errors, ESLint clean, **125 PHPUnit passed** (400 assertions; +3).

## [2026-06-23 10:30] - Per-book peer-quota override + Wake-on-LAN research correction
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- **Per-book quota override (research #7 follow-up):** `database/migrations/2026_06_23_100002_add_max_peers_to_address_books_table.php` (`max_peers` nullable), `app/Models/AddressBook.php` (fillable + cast + `effectiveMaxPeers()`/`isFull()` helpers), enforcement switched to the per-book cap in `app/Http/Controllers/Api/AddressBookController.php` (client), `app/Http/Controllers/Admin/AddressBookController.php` (storePeer + import + `updateSharing` now saves `max_peers`), `app/Http/Controllers/Api/V1/AddressBookController.php`, and the Share modal in `resources/views/admin/address_books/show.blade.php` (Max peers field)
- **Research correction:** `docs/modernization/17-feature-research-2026-06.md` — Wake-on-LAN de-scoped (verified client-local: `flutter_ffi.rs:2173` → `lan.rs:86`, server never contacted); per-book quota marked done
- **Tests:** `tests/Feature/AddressBookPerBookQuotaTest.php` (NEW, 3)
**Database/API Changes:** `address_books` gains `max_peers` (null = use server-wide default, 0 = unlimited, >0 = per-book cap). No new routes; peer-add enforcement across client API / admin / `/api/v1` / CSV-import now honours the per-book cap.
**Summary:** Per-book peer-cap overrides — a book can set its own `max_peers` (in the Share dialog) that wins over the global `RUSTDESK_AB_MAX_PEERS`, enforced everywhere peers are added. Also corrected the research backlog after verifying client source: RustDesk's Wake-on-LAN is entirely client-local (the controlling machine broadcasts the magic packet from its own LAN-discovery cache; the API server is never involved), so there is no wire-compatible server feature to build — de-scoped, same discipline as the `is_pro` correction. Verified: Pint 184 files clean, PHPStan L5 0 errors, **122 PHPUnit passed** (391 assertions; +3).

## [2026-06-23 09:30] - Audit retention + API-key hardening + address-book CSV import/export
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- **Audit retention (research #14):** `config/rustdesk.php` (`audit_retention_days`, env `RUSTDESK_AUDIT_RETENTION_DAYS`, 0 = keep forever), `app/Console/Commands/PruneAudit.php` (NEW — `audit:prune --days=`, prunes audit_conns/audit_files/login_logs/alarms), `routes/console.php` (scheduled daily)
- **API-key hardening (research #13):** `database/migrations/2026_06_23_100001_add_ip_controls_to_api_keys_table.php` (`last_used_ip`, `allowed_ips`), `app/Models/ApiKey.php` (fillable + `ipAllowed()`), `app/Http/Middleware/ApiKeyAuth.php` (enforce allowlist → 403, record `last_used_ip`), `app/Http/Controllers/Admin/ApiKeyController.php` (`allowed_ips` on create + `rotate` + `normalizeIps`), `routes/web.php` (`POST /admin/api-keys/{key}/rotate`), `resources/views/admin/api_keys/index.blade.php` (allowed-IPs field + last-used IP column + Rotate button)
- **Address-book CSV import/export (research #6 follow-up):** `app/Http/Controllers/Admin/AddressBookController.php` (`exportPeers` via the ExportsCsv trait + `importPeers` — skips existing IDs and over-cap rows), `routes/web.php` (export/import routes), `resources/views/admin/address_books/show.blade.php` (Export/Import buttons + import modal)
- `QUICKSTART.md` (audit retention env var), `docs/modernization/17-feature-research-2026-06.md` (marked #13/#14 + AB import/export done)
- **Tests:** `tests/Feature/AuditPruneTest.php` (NEW, 3), `tests/Feature/ApiKeyHardeningTest.php` (NEW, 4), `tests/Feature/AddressBookImportExportTest.php` (NEW, 3)
**Database/API Changes:** `api_keys` gains `last_used_ip` + `allowed_ips`. New scheduled command `audit:prune`. New admin routes: `POST /admin/api-keys/{key}/rotate`, `GET /admin/address-books/{book}/export`, `POST /admin/address-books/{book}/import`. API-key auth now rejects requests from non-allowlisted IPs (403) and records the source IP.
**Summary:** Operational hardening + DX. Audit logs/alarms can auto-prune to a retention window (keeps SQLite installs lean); API keys gain an optional source-IP allowlist (exact match), last-used-IP tracking, and in-place secret rotation (old secret dies immediately); and any address book can be exported to CSV and re-imported (round-trips the same id/alias/note/tags columns, skipping existing IDs and respecting the peer cap). Verified: Pint 182 files clean, PHPStan L5 0 errors, **119 PHPUnit passed** (380 assertions; +10).

## [2026-06-23 08:30] - Bulk user actions + per-AB peer quota + Prometheus /metrics
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- **Bulk user actions (research #6):** `app/Http/Controllers/Admin/UserController.php` (`bulkUpdate` — enable/disable/set-group/delete; the acting admin is skipped on disable+delete; `index` now passes `$groups`), `routes/web.php` (`POST /admin/users/bulk`), `resources/views/admin/users/index.blade.php` (row checkboxes + bulk-action bar + JS)
- **Per-AB peer quota (research #7):** `config/rustdesk.php` (`ab_max_peers`, env `RUSTDESK_AB_MAX_PEERS`, 0 = unlimited), enforced on add in `app/Http/Controllers/Api/AddressBookController.php` (client, `bookIsFull` helper) + `app/Http/Controllers/Admin/AddressBookController.php` + `app/Http/Controllers/Api/V1/AddressBookController.php` (422), and advertised via `/api/ab/settings` `max_peer_one_ab`
- **Prometheus /metrics (research #5):** `app/Http/Controllers/MetricsController.php` (NEW — token-gated; 404 when no token), `config/rustdesk.php` (`metrics_token`, env `RUSTDESK_METRICS_TOKEN`), `routes/web.php` (`GET /metrics`)
- `QUICKSTART.md` (new "Optional settings" section: AB cap, metrics token, scheduler cron for webhook retries), `docs/modernization/17-feature-research-2026-06.md` (marked #5/#6/#7 done)
- **Tests:** `tests/Feature/BulkUserActionTest.php` (NEW, 4), `tests/Feature/AddressBookQuotaTest.php` (NEW, 4), `tests/Feature/MetricsTest.php` (NEW, 3)
**Database/API Changes:** No schema change. New admin route `POST /admin/users/bulk`. New public `GET /metrics` (Prometheus text; token via `Authorization: Bearer`, disabled→404). `/api/ab/settings.max_peer_one_ab` now reflects the configured cap; peer-add is rejected once a book is full across the client API (error envelope), admin manager (validation error) and `/api/v1` (422).
**Summary:** Three more research-doc items. Bulk-manage users from the console (enable / disable / set group / delete, with self-protection on destructive actions); a configurable per-address-book peer cap enforced on every write path and advertised to clients; and a token-gated Prometheus `/metrics` endpoint exposing device/user/strategy/alarm/peer/failed-webhook gauges for monitoring. Verified: Pint 177 files clean, PHPStan L5 0 errors, **109 PHPUnit passed** (359 assertions; +11).

## [2026-06-23 07:30] - Webhook delivery log + retry + audit/device CSV export
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- **Webhook delivery log + retry (research #3):** `database/migrations/2026_06_22_100004_create_webhook_deliveries_table.php`, `app/Models/WebhookDelivery.php` (NEW — status pending/success/failed, attempts, next_attempt_at, MAX_ATTEMPTS=5), `app/Models/Webhook.php` (`deliveries()` relation), `app/Services/WebhookService.php` (records a delivery per send; `attempt()` does the HTTP + exponential backoff scheduling; `send()`/`postGeneric()`/`summarize()` extracted), `app/Console/Commands/RetryWebhooks.php` (NEW — `webhooks:retry`, redrives due failures + prunes old rows), `routes/console.php` (scheduled every 5 min), `app/Http/Controllers/Admin/WebhookController.php` (`deliveries`+`resend`), `resources/views/admin/webhooks/deliveries.blade.php` (NEW), `resources/views/admin/webhooks/index.blade.php` (Deliveries link), `routes/web.php`
- **CSV export (research #4):** `app/Http/Controllers/Admin/Concerns/ExportsCsv.php` (NEW trait — streams a filtered query to CSV via `cursor()`), `app/Http/Controllers/Admin/AuditController.php` (`exportConnections`/`exportFiles`/`exportLogins` + shared query builders), `app/Http/Controllers/Admin/DeviceController.php` (`export` + `devicesQuery`), `routes/web.php`, "Export CSV" buttons on the devices + 3 audit index views
- `docs/modernization/17-feature-research-2026-06.md` (marked #3/#4 done)
- **Tests:** `tests/Feature/WebhookTest.php` (+5: delivery recorded, retry scheduled, retry command due/not-due, resend), `tests/Feature/ExportCsvTest.php` (NEW, 4)
**Database/API Changes:** New `webhook_deliveries` table. New admin routes: `GET /admin/webhooks/{id}/deliveries`, `POST /admin/webhooks/deliveries/{id}/resend`; CSV exports `GET /admin/devices/export` and `GET /admin/audit/{connections,files,logins}/export` (all gated by the matching view permission, honour the active `q`/`status`/`action` filter). New scheduled command `webhooks:retry`.
**Summary:** Operational polish on the two subsystems from the prior wave. Every webhook send is now persisted as a WebhookDelivery (with the payload, so it can be resent); failures retry with exponential backoff via `php artisan webhooks:retry` (scheduled — needs the scheduler cron, harmless without it) or a manual Resend in the console's new per-webhook delivery history. Added one-click CSV export of the device inventory and all three audit logs, each respecting the current search filter and streamed via `cursor()` for memory safety. Verified: Pint 173 files clean, PHPStan L5 0 errors, **98 PHPUnit passed** (328 assertions; +9).

## [2026-06-23 06:30] - /api/v1 write coverage + is_pro research correction
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Models/ApiKey.php` (new scopes `devices.write`, `users.write`, `strategies.write`; `address_book.write` label widened)
- `app/Http/Controllers/Api/V1/DeviceController.php` (`update` — reassign owner/group/strategy/alias), `.../UserController.php` (`store`+`update` — provision/update accounts; password auto-hashed), `.../StrategyController.php` (`store`+`update` — options write, bumps `modified_at`), `.../AddressBookController.php` (`store`+`destroy` — book create/delete, owner-scoped)
- `routes/api.php` (`PUT /api/v1/devices/{id}`, `POST`+`PUT /api/v1/users[/{id}]`, `POST`+`PUT /api/v1/strategies[/{id}]`, `POST /api/v1/address-books`, `DELETE /api/v1/address-books/{id}`)
- `docs/api/openapi.yaml` (write ops + `StrategyWrite` schema; 17 paths/11 schemas), `docs/api/postman_collection.json` (+4 write requests), `docs/api/bruno/Admin API/Create strategy.bru` (NEW), `docs/api/README.md` (scopes + endpoints tables updated)
- `docs/modernization/17-feature-research-2026-06.md` (**corrected**: `is_pro` is inferred from the sysinfo handshake — `sync.rs:195/219` — which we already answer, so it needs no work; reframed `/api/v1` write coverage as the shipped #1)
- `tests/Feature/ApiV1WriteTest.php` (NEW, 7)
**Database/API Changes:** No schema change. New write endpoints under `/api/v1` gated by the new write scopes; address-book writes stay scoped to the key owner (403 otherwise). Strategy writes bump `modified_at` so connected clients re-pull on the next heartbeat.
**Summary:** Turned the read-only admin REST API two-way (research doc #1). Added device reassignment, strategy + user create/update, and address-book create/delete, each behind a dedicated write scope; updated the OpenAPI spec + Postman/Bruno collections + reference to match. Also corrected the earlier `is_pro` recommendation after verifying the client source: `is_pro()` is inferred when the server answers `/api/sysinfo` (`SYSINFO_UPDATED`) / `/api/sysinfo_ver` — both already implemented — so it required no new work; the big Pro panels are driven by their own endpoints (e.g. `/api/ab/shared/profiles`). Verified: Pint 168 files clean, PHPStan L5 0 errors, **89 PHPUnit passed** (296 assertions; +7), OpenAPI/Postman parse-validated.

## [2026-06-23 05:30] - Webhooks + shared address books + OpenAPI/Postman/Bruno + research + AI-enhanced README
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- **Webhooks (roadmap #3):** `database/migrations/2026_06_22_100001_create_webhooks_table.php`, `app/Models/Webhook.php` (NEW — types generic/slack/telegram, event catalog), `app/Services/WebhookService.php` (NEW — best-effort synchronous delivery, no queue worker required; per-type payloads; HMAC `X-RustDesk-Signature` for generic; records last_status/last_triggered_at/failure_count), `app/Http/Controllers/Admin/WebhookController.php` (NEW — create/update/toggle/test/delete), `resources/views/admin/webhooks/index.blade.php` (NEW), `routes/web.php`, sidebar link, `app/Models/AdminRole.php` (`webhooks.view|edit` permissions), `resources/views/admin/partials/flash.blade.php` (error toast). Event hooks: `app/Services/AlarmService.php` (`alarm.raised`), `app/Http/Controllers/Api/AuditController.php` (`connection.new|closed`), `app/Http/Controllers/Api/SystemController.php` (`device.new`).
- **Shared / team address books (roadmap #4):** `database/migrations/..._add_sharing_to_address_books_table.php` (+`is_shared`,`note`), `..._create_address_book_collaborators_table.php`, `app/Models/AddressBookCollaborator.php` (NEW — ShareRule read=1/readWrite=2/full=3), `app/Models/AddressBook.php` (sharing fields, `collaborators()`, `ruleFor`/`canRead`/`canWrite`), `app/Http/Controllers/Api/AddressBookController.php` (`resolveBook` resolves shared books + write-gating on all 7 mutations; `sharedProfiles` now returns owned-shared + shared-with-me AbProfiles with `rule`), `app/Http/Controllers/Admin/AddressBookController.php` (`updateSharing`/`storeCollaborator`/`destroyCollaborator`), `resources/views/admin/address_books/show.blade.php` (Share modal + collaborator picker), `routes/web.php`.
- **OpenAPI + collections (roadmap #2):** `docs/api/openapi.yaml` (NEW — OpenAPI 3.1, 13 paths/10 schemas, admin v1 + client API), `docs/api/postman_collection.json` (NEW — v2.1, captures account token on login), `docs/api/bruno/**` (NEW — bruno.json, Local env, Admin/Client requests), `docs/api/README.md` (machine-readable specs + shared-book/webhook sections).
- **Research + docs:** `docs/modernization/17-feature-research-2026-06.md` (NEW — ranked open opportunities; recommends `is_pro` advertisement next), `docs/modernization/04-gap-analysis.md` (banner: roadmap all done, points to doc 17), `README.md` (AI‑enhanced section; Features: shared AB + webhooks; OpenAPI/Postman/Bruno mention).
- **Tests:** `tests/Feature/WebhookTest.php` (NEW, 6), `tests/Feature/SharedAddressBookTest.php` (NEW, 5).
**Database/API Changes:** New tables `webhooks`, `address_book_collaborators`; `address_books` gains `is_shared`+`note`. New admin pages `/admin/webhooks` (+ toggle/test) and address-book sharing routes. Client API: `POST /api/ab/shared/profiles` now returns real shared books with `rule`; AB mutations enforce collaborator write permission. No wire keys/paths renamed.
**Summary:** Completed the remaining three roadmap items in one wave — outbound webhooks/notifications (Slack/Telegram/generic, HMAC-signed, per-hook test), shared/team address books (collaborators with read/read-write/full rules, surfaced to the client via shared/profiles and gated server-side), and a machine-readable OpenAPI 3.1 spec + Postman + Bruno collections — plus a fresh feature-research doc and an "AI-enhanced project" note in the README. Webhook delivery is synchronous best-effort with a short timeout so it needs no queue worker. Verified: Pint 167 files clean, PHPStan L5 0 errors, **82 PHPUnit passed** (270 assertions; +11), OpenAPI/Postman parse-validated.

## [2026-06-23 03:00] - Docs: deep review/refresh after the feature wave
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `README.md` (Features section rewritten to current reality: client‑Settings strategy editor, address‑book manager, device bulk‑assign + live‑search, Client Config generator, API Keys, default device group, admin 2FA, login throttling; new "Admin REST API" subsection)
- `docs/api/README.md` (NEW — `/api/v1` reference: auth, scopes, endpoints, curl examples)
- `docs/modernization/04-gap-analysis.md` (top "Current status 2026‑06‑23" banner: done ✅ / remaining roadmap / new opportunities)
- `docs/modernization/09-port-status.md` (banner: Go retired, port complete, file now historical)
- Client Config generator: auto‑fill server host/relay/api/**public key** from env / mounted key file (`ClientConfigController::serverDefaults`), and per‑OS `--config` examples (Windows/macOS/Linux)
**Database/API Changes:** None (docs + Client Config UX).
**Summary:** Brought the documentation up to date after a large feature wave and made the Client Config generator pre‑fill this deployment's servers + key automatically with copy‑ready per‑OS command lines. Catalogued the remaining roadmap (OpenAPI/Postman, webhooks, shared address books) and newly‑surfaced opportunities (more `/api/v1` coverage + write scopes, audit export, bulk user/AB actions, WoL, dashboard metrics, per‑AB quotas, a CLI) in doc 04.

## [2026-06-23 02:30] - Feature: scoped API keys + admin REST API (/api/v1)
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `database/migrations/..._create_api_keys_table.php` + `app/Models/ApiKey.php` (hashed secret, prefix, scopes, expiry; `hasScope`, `generateSecret`)
- `app/Http/Middleware/ApiKeyAuth.php` (NEW, alias `apikey:<scope>`), `bootstrap/app.php`
- `app/Http/Controllers/Api/V1/{Device,User,Strategy,Audit,AddressBook}Controller.php` (NEW), `routes/api.php` (`/api/v1/*`)
- `app/Http/Controllers/Admin/ApiKeyController.php` (NEW), `routes/web.php`, `resources/views/admin/api_keys/index.blade.php` (NEW), sidebar link
- `tests/Feature/ApiKeyTest.php` (NEW, 7)
**Database/API Changes:** New `api_keys` table; new admin REST API `GET /api/v1/{devices,users,strategies,audit/connections,address-books}` (+ AB peer read/write), authenticated by `Authorization: Bearer <key>` or `X-API-Key`, each gated by a scope. New admin page `/admin/api-keys`.
**Summary:** Implemented the Pro-style programmatic API (roadmap #1). Admins mint scoped keys (devices/users/strategies/address_book.read|write/audit.read; secret shown once, SHA-256-stored, optional expiry) and call `/api/v1` endpoints; AB writes are scoped to the key owner's books. The API Keys page shows a curl quickstart. Verified: Pint 158, PHPStan L5 0 errors, 71 PHPUnit passed.

## [2026-06-23 01:30] - Feature: Client Config generator (config string + mobile QR + installer)
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `composer.json` / `composer.lock` (added `endroid/qr-code` for server-side SVG QR, no GD needed)
- `app/Services/ClientConfigService.php` (NEW — encodes the RustDesk server-config string, QR payload, installer filename, SVG QR)
- `app/Http/Controllers/Admin/ClientConfigController.php` (NEW), `routes/web.php`, `resources/views/admin/client_config/index.blade.php` (NEW), `resources/views/admin/partials/sidebar.blade.php` (nav link)
- `tests/Feature/ClientConfigTest.php` (NEW — 4, incl. client-exact round-trip)
**Database/API Changes:** New admin page `GET /admin/client-config`. No client-API change.
**Summary:** Implemented the open-source equivalent of RustDesk Pro's client generator (the explicit ask). An admin enters ID/relay/API/key and gets: the **config string** (desktop "Import Server Config" / `rustdesk --config`), a **mobile QR** (payload `config=…`, scanned in the mobile app), and the **renamed-installer filename** (`rustdesk-host=…,key=….exe`). Encoding verified against the client's own `ServerConfig.decode` / `custom_server.rs` (`reverse(url-safe-base64-no-pad(json{host,relay,api,key}))`) — one string satisfies every client import path. Verified: Pint 148, PHPStan L5 0 errors, 64 PHPUnit passed.

## [2026-06-23 00:45] - Device bulk-assign + reusable live-search combobox + strategy "set all"
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `public/assets/js/app.js` (NEW `RD.bindCombobox` — reusable server-backed searchable picker), `public/assets/css/theme-dark.css` (`.rd-combo` styles)
- `app/Http/Controllers/Admin/DeviceController.php` (`bulkUpdate` — bulk owner/group/strategy; `search` endpoint; edit() no longer loads all users), `app/Http/Controllers/Admin/UserController.php` (`search` endpoint)
- `routes/web.php` (`devices/bulk`, `devices/search`, `users/search`)
- `resources/views/admin/devices/index.blade.php` (row checkboxes + bulk-assign bar with combo user picker), `resources/views/admin/devices/edit.blade.php` (owner → combo)
- `resources/views/admin/strategies/edit.blade.php` (assignment device+user pickers → combos; "Apply to this tab: All on / All off / All default" toolbar), `app/Http/Controllers/Admin/StrategyController.php` (edit() loads only assigned targets for labels, not every device/user)
- Tests: `tests/Feature/DeviceBulkAndSearchTest.php` (NEW, 6) + `e2e/gui.spec.ts` (+set-all + bulk-bar specs)
**Database/API Changes:** New admin endpoints `POST /admin/devices/bulk`, `GET /admin/devices/search`, `GET /admin/users/search`. No client-API change.
**Summary:** Three requested admin improvements: (1) bulk-assign owner / device group / strategy from the devices list via row checkboxes + an action bar; (2) a reusable live-search combobox (`RD.bindCombobox`) that replaces the huge device/user `<select>`s — the strategy-assignment device picker no longer loads thousands of rows, querying `/admin/devices|users/search` as you type — also applied to the device-edit owner field and the bulk-assign user picker; (3) a per-tab "All on / All off / All default" toolbar on the strategy editor. Verified: Pint 145, PHPStan L5 0 errors, ESLint clean, 60 PHPUnit + 8 Playwright passed.

## [2026-06-22 23:30] - Strategy editor reskinned as client Settings + dark modals + Playwright
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `config/strategy_options.php` (restructured to client-Settings tabs → sections → options: General / Security / Network / Client UI; verified keys/values only)
- `resources/views/admin/strategies/edit.blade.php` (rebuilt as a client-Settings layout: left sub-nav + sectioned panes, tri-state controls, override highlight)
- `app/Http/Controllers/Admin/StrategyController.php` (`edit` flattens `tabs`→sections→options for the custom-key diff)
- `public/assets/css/theme-dark.css` (dark-theme Bootstrap modals + dropdowns — they were defaulting to white)
- `e2e/gui.spec.ts` (NEW — Playwright: strategy sub-nav renders + pane switching; AB manager Add ID modal opens and is dark, not white)
**Database/API Changes:** None (same `config_options` map; wire keys/values unchanged).
**Summary:** Per the user's request to make the admin feel like the RustDesk client, rebuilt the Strategy editor to mirror the client's Settings window — a left sub-nav (General/Security/Network/Client UI) with section cards (Permissions, Password, Connection security, …) in the client's wording and order; kept the policy tri-state (Default/On/Off) since a policy needs a "leave client default". Also fixed the reported **white** Bootstrap modals/dropdowns (global dark-theme override). Validated the GUI with Playwright (2 specs pass: editor sub-nav + pane switching, and the dark Add ID dialog). Verified: Pint 144, PHPStan L5 0 errors, 54 PHPUnit + 2 Playwright passed.

## [2026-06-22 22:30] - Feature: RustDesk-client-style admin address-book manager
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Http/Controllers/Admin/AddressBookController.php` (full peer + tag CRUD on ANY user's book: storePeer/updatePeer + storeTag/updateTag with hex→ARGB colour, tag rename propagation, blank-password-keeps-existing)
- `routes/web.php` (peer store/update, tag store/update routes)
- `resources/views/admin/address_books/show.blade.php` (rebuilt as a client-style manager: book switcher, Tags rail with colour dots + filter, peer cards with platform banner + ⋮ Edit/Delete, Add/Edit ID + tag Bootstrap modals)
- `app/Models/AddressBookPeer.php` (`@property array $tags`), `phpstan-baseline.neon` (dropped 3 now-resolved entries)
- `tests/Feature/AdminAddressBookTest.php` (NEW — 7 tests)
**Database/API Changes:** New admin routes (peer/tag create+update). No client-API change.
**Summary:** Replaced the read-mostly admin address-book page with a RustDesk-client-style manager — peer cards (platform-coloured banner, alias, tags, ⋮ menu), a Tags side panel with colour swatches and click-to-filter, and Add/Edit dialogs (ID, alias, note, tags, password). The admin operates directly on models, so it can fully manage **other users'** books, not just its own. Verified: Pint 144, PHPStan L5 0 errors, 54 PHPUnit passed, views compile.

## [2026-06-22 21:30] - Fix: address-book mutation ack must be an EMPTY 200 (not {})
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Http/Controllers/Api/AddressBookController.php` (new `ack()` → `response('', 200)`; all 8 mutation success returns + legacy push now use it; return types widened to `JsonResponse|Response`)
- `tests/Feature/ApiResponseTest.php` (assert empty body, not `{}`)
- `docs/modernization/16-response-contract.md` (CORRECTED §0.4 + confirmed-good note — the prior analysis that `{}` passes was wrong)
**Database/API Changes:** AB mutation success responses are now empty 200s (wire-fix). Errors unchanged (`{"error":...}`).
**Summary:** Reported live: adding/deleting an address-book entry showed a red **"null"** error on the client even though the change saved. Root cause: the client's `_jsonDecodeActionResp` treats success as **HTTP 200 with an EMPTY body**; for a `{}` body it does `jsonDecode("{}")["error"].toString()` → `null.toString()` → the string `"null"` (the `catch` never fires), and for `[]` it appends the raw `"[]"`. My earlier `[]`→`{}` change merely swapped the `"[]"` message for `"null"` — both are wrong. Correct ack is an empty 200. Verified by reading the actual client parser (not the secondary analysis doc, which I've now corrected). Pint 143, PHPStan L5 0 errors, 48 PHPUnit passed.

## [2026-06-22 20:40] - Docs: mark the project Beta + recommend established servers
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:** `README.md` (prominent Beta callout near the top)
**Database/API Changes:** None.
**Summary:** Added a Beta notice stating the project is young and heavily under test, expect rough edges/breaking changes, and recommending the established `lejianwen/rustdesk-api` and `lantongxue/rustdesk-api-server-pro` for production today (plain repo names, consistent with the existing Acknowledgements style).

## [2026-06-22 20:30] - Feature: default device group for new/ungrouped devices
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `database/migrations/2026_06_18_100032_add_is_default_to_device_groups_table.php` (NEW — `device_groups.is_default`)
- `app/Models/DeviceGroup.php` (`is_default` fillable+cast; `defaultId()` helper)
- `app/Http/Controllers/Admin/DeviceGroupController.php` (`setDefault` toggle — exclusive), `routes/web.php`, `resources/views/admin/device_groups/index.blade.php` (Default badge + Set/Unset button)
- `app/Http/Controllers/Api/SystemController.php` (heartbeat + sysinfo place ungrouped devices in the default group), `app/Services/DeploymentService.php` (deploy + assign do the same when no group preset)
- `tests/Feature/DefaultDeviceGroupTest.php` (NEW — 5 tests)
**Database/API Changes:** `device_groups.is_default` column; new `POST /admin/device-groups/{id}/default`. No client-API change.
**Summary:** Previously a freshly-registered device had `device_group_id = NULL` ("None") and matched no group-level strategy. An admin can now flag one device group as the **default** (star button on the Device Groups page); new — and currently ungrouped — devices are placed into it on their next heartbeat/sysinfo/deploy, so a group strategy applies automatically (an explicit `device_group_name` preset still wins). At most one default at a time; toggling it off leaves none. Verified: Pint 143, PHPStan L5 0 errors, 48 PHPUnit passed, views compile.

## [2026-06-22 19:45] - Fix: heartbeat strategy push dropped on client (extra:[] vs {})
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Services/StrategyService.php` (`heartbeatPayload`: cast `config_options` and `extra` to `(object)` so empty encodes as `{}` not `[]`)
- `tests/Feature/HeartbeatStrategyTest.php` (NEW — 2 tests: objects-not-arrays + no-push-when-in-sync)
**Database/API Changes:** None (response-shape correction; wire-compatible).
**Summary:** Diagnosed live on a production client (id 345890346, SSH to the Komodo stack): the device had the correct strategy assigned and its `strategy_timestamp` matched the server, yet the policy options never applied. Root cause: the heartbeat `strategy` block sent `"extra":[]` (and would send `"config_options":[]` when empty) because PHP's `(array)` casts an empty array to a JSON array. The client deserializes both into `HashMap<String,String>` (sync.rs `StrategyOptions`); an array fails serde, so the **whole** strategy is discarded — but `modified_at` is parsed separately and stored, leaving the client "in sync" yet never applying the options. Same `[]`-vs-`{}` class the response-contract audit fixed elsewhere but missed inside the nested strategy block. Verified: Pint 141, PHPStan L5 0 errors, 43 PHPUnit passed. NOTE: after deploy, bump a strategy's modified_at (re-save) so already-synced clients re-pull.

## [2026-06-22 17:30] - Strategy editor: full known-option catalog with toggles + selects
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `config/strategy_options.php` (NEW — curated catalog of ~55 client `config_options` keys grouped into Permissions / Security & access / Recording / Privacy & display / Network / Client UI lockdown, with accurate types and the verified select values for access-mode, approve-mode, verification-method, temporary-password-length)
- `resources/views/admin/strategies/edit.blade.php` (rewrite: grouped collapsible known-option controls — tri-state toggles, selects, number/text — pre-filled from the strategy, plus a Custom options section for any non-catalog keys)
- `app/Http/Controllers/Admin/StrategyController.php` (`edit` passes the catalog + computes non-catalog custom options; `update` merges `opt[<key>]` known options with the custom key/value rows, omitting empty = "client default"; ack now `{}`)
- `public/assets/js/app.js` (live-save serializer now also parses `name[key]` bracket notation into an object, so `opt[…]` posts as an associative array; `name[]` arrays unchanged)
- `tests/Feature/ApiResponseTest.php` (+2 tests: known/custom merge with empty-drop, edit page renders the catalog)
**Database/API Changes:** None (still writes the same `strategies.options` map → heartbeat `config_options`). Wire keys/values verified against the client (`libs/hbb_common/src/config.rs`, `password_security.rs`).
**Summary:** The strategy page was a bare key/value editor that didn't reveal what could be configured (and a save with no rows wiped everything). Deep-dived the RustDesk client config-option catalog and surfaced every policy-relevant option as a proper control grouped by purpose, with a tri-state Default/On/Off for toggles (matching `option2bool`'s default-on `enable-*` vs default-off `allow-*`/`hide-*` semantics) and correct enum choices for the selects — while keeping a Custom options section so any not-yet-cataloged key can still be pushed. Verified: Pint 140, PHPStan L5 0 errors, ESLint clean, 41 PHPUnit passed, all Blade views compile.

## [2026-06-22 16:30] - Admin console 2FA (TOTP) with post-password challenge
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Services/TwoFactorService.php` (added `verifyCode`, `generateSecret`, `provisioningUri`, `generateRecoveryCodes`, `verifyRecoveryCode`, `currentCode`; `verifyTotp` now delegates to `verifyCode`)
- `app/Http/Controllers/Admin/TwoFactorController.php` (NEW — enrollment show/enable/confirm/disable + session-gated challenge/verifyChallenge; rate-limited challenge)
- `app/Http/Controllers/Admin/AuthController.php` (defers login to the challenge when `two_factor_enabled`)
- `routes/web.php` (challenge routes outside `auth`; personal management routes inside the auth group)
- `resources/views/admin/two_factor/{show,challenge}.blade.php` (NEW), `resources/views/admin/partials/navbar.blade.php` (menu link)
- `tests/Feature/AdminTwoFactorTest.php` (NEW — 6 tests incl. render checks)
**Database/API Changes:** None (reuses existing `users.two_factor_*` columns). Enabling sets `login_verify='totp'`, so the same TOTP also protects the account's client login.
**Summary:** The client login already had TOTP/email 2FA but the web admin panel had none. Added TOTP enrollment (manual-key entry + otpauth URI — dependency-free, no QR lib/network needed) with one-time recovery codes, and a post-password challenge step: a correct password defers login (the user is logged back out and re-authenticated only after a valid code). Recovery codes and the challenge are rate-limited. Verified: Pint 139, PHPStan L5 0 errors, 38 PHPUnit passed (full suite) + all Blade views compile.

## [2026-06-22 15:40] - Security: brute-force throttling on both login surfaces
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Providers/AppServiceProvider.php` (new `api-login` named limiter: 10/min per account+IP + 30/min per IP, returns `{error}` 429)
- `routes/api.php` (`POST /api/login` → `throttle:api-login`)
- `app/Http/Controllers/Admin/AuthController.php` (in-controller throttle: 5 failed attempts/min per account+IP → redirect back with form error; clears on success)
- `tests/Feature/RateLimitTest.php` (NEW — 3 tests)
**Database/API Changes:** None (login responses unchanged on the happy path; throttled requests now return 429 `{error}` for the client API).
**Summary:** Closed the first research finding — there was **no** rate limiting anywhere, so `/api/login` and the admin login could be brute-forced unboundedly. Added a layered limiter for the client API (per-account+IP and a looser per-IP cap so an attacker can't cycle usernames) returning the `{error}` shape the client surfaces, and a Fortify-style in-controller throttle for the admin web login. Verified: Pint 137, PHPStan L5 0 errors, 33 PHPUnit passed.

## [2026-06-22 15:10] - New endpoint: `POST /api/devices/cli` (`rustdesk --assign`)
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `app/Services/DeploymentService.php` (new `assign()` — register/locate device + apply owner/strategy/device-group/identity/address-book presets)
- `app/Http/Controllers/Api/DevicesController.php` (new `cli()` action; empty 200 = success, plain-text reason on failure)
- `routes/api.php` (`POST /api/devices/cli`)
- `docs/modernization/02-client-api-contract.md` §7 (marked deploy+cli implemented, corrected cli field list), `docs/modernization/16-response-contract.md` (follow-up note)
- `tests/Feature/ApiResponseTest.php` (+2 tests)
**Database/API Changes:** New `POST /api/devices/cli` (deploy-token authenticated). No schema change.
**Summary:** Gap analysis of every `/api/*` the client calls vs our routes surfaced one unimplemented client endpoint — `POST /api/devices/cli`, behind `rustdesk --assign --token …`. It registers a device and assigns it to a strategy / device group / address book / owner in one token-authenticated CLI call (the named-preset vocabulary `applyPresets` already reads from sysinfo). No other OSS RustDesk server implements it. `/api/plugin-sign` was excluded (it's `/lic/web/...`, a Pro license-server path). Verified: Pint 136, PHPStan L5 0 errors, 30 PHPUnit passed.

## [2026-06-22 14:30] - Response-contract audit: fix 5 client-facing response-shape bugs
**Agent:** rustdesk-api (Claude Opus 4.8) + deep-dive sub-agent
**Files Modified:**
- `docs/modernization/16-response-contract.md` (NEW — authoritative per-endpoint response contract for all 33 client-called endpoints across the client's 4 parsers, + resolution log)
- Strategy edit wipe: `public/assets/js/app.js` (live-save serializer now gathers `name[]` inputs into real arrays instead of collapsing them)
- Empty-ack shape: `AddressBookController` (9×), `AuditController` (3×), `SystemController` (1×), `LoginController` logout — `response()->json([])` → `(object) []` so acks are `{}` not `[]` (left `loginOptions` + `ab/tags/{guid}` as arrays by design)
- Deploy: `DevicesController::deploy` now returns JSON `{"result": …}` (client JSON-parses + reads `result`)
- End-of-connection notes (2-endpoint feature): `AuditController::{active,note}`, `routes/api.php` (`GET /api/audit/conn/active`, `PUT /api/audit`, authed), `audit_conns.guid` migration + `AuditConn` fillable + guid issuance on new conns
- `AddressBookController::peerShape` `forceAlwaysRelay` now a string `'true'`/`'false'` (client compares `== 'true'`)
- Tests: `tests/Feature/ApiResponseTest.php` (NEW — 7 tests covering all of the above)
**Database/API Changes:** `audit_conns.guid` column; new `GET /api/audit/conn/active` + `PUT /api/audit`; deploy + AB/audit/system ack response shapes corrected (wire-compatible).
**Summary:** Fixed two reported bugs (strategy edit blanked all options — a frontend array-serializer collapse; address-book saves returned `[]` instead of `{}`) and, via a read-only deep dive of how the RustDesk client parses each endpoint, three further live bugs: deploy returned bare text the client couldn't parse (showed "OK" as an error), end-of-connection operator notes were an unimplemented 2-endpoint feature (guid query + note PUT), and `forceAlwaysRelay` was a boolean the client silently dropped. Verified: Pint 136, PHPStan L5 0 errors, ESLint clean, 28 PHPUnit passed.

## [2026-06-22 11:30] - Optional polish batch: login policy, console-op audit, RDP presets, tag colors
**Agent:** rustdesk-api (Claude Opus 4.8) + sub-agent
**Files Modified:**
- Login policy: `LoginController` + admin `AuthController` (disabled/unverified messages; `force_sso` local-login block), `users.force_sso` (migration + `User` model), `UserController` + `users/edit.blade.php` (Require SSO toggle)
- Console-operation audit: `console_audits` migration + `ConsoleAudit` model + `LogConsoleOperation` middleware (on the admin group) + `ConsoleAuditController` + view + route + sidebar nav (gated `audit.view`)
- Address book: client `AddressBookController` adds `tag_colors`; admin AB show surfaces RDP creds + tag-color dot
- Tests: `LoginPolicyTest` (3) + `ConsoleAuditTest` (2)
**Database/API Changes:** `users.force_sso`, new `console_audits` table, new `GET /admin/console-audit`; `tag_colors` added to AB responses (additive).
**Summary:** Built the doc-15 optional items. Login now gates disabled/unverified accounts and can require SSO; every admin write is recorded in a Console Operations log; address books surface RDP creds + per-tag colors. Verified: Pint 134, PHPStan 0, 21 PHPUnit + 5 E2E, plus HTTP confirmation of the unverified reject and the new pages.

## [2026-06-22 10:30] - Deep-scan features: alarm endpoint, session notes, live sessions + disconnect
**Agent:** rustdesk-api (Claude Opus 4.8) + 2 research sub-agents
**Files Modified:**
- `docs/modernization/{13-deepscan-connection,14-deepscan-management,15-deepscan-synthesis}.md` (research + decisions)
- `app/Http/Controllers/Api/AuditController.php` (`/api/audit/alarm` + 8 alarm types; operator session-note handling on `/api/audit/conn`); `routes/api.php`; `database/migrations/..._add_note_to_audit_conns_table.php`; `app/Models/AuditConn.php`
- `app/Http/Controllers/Api/SystemController.php` (heartbeat now delivers queued force-disconnects)
- `app/Http/Controllers/Admin/SessionController.php` + `resources/views/admin/sessions/index.blade.php`; `routes/web.php`; `app/Models/AdminRole.php` (sessions.view/edit perms); sidebar nav
- `tests/Feature/AuditSessionTest.php` (3 new tests)
**Database/API Changes:** New `POST /api/audit/alarm`; `audit_conns.note` column; new admin `/admin/sessions` + disconnect.
**Summary:** Deep-scanned the RustDesk client for Pro-tier/advanced features the panel lacked. Built the three clear stock-client wins: the connection-alarm endpoint (8 types), operator session notes, and Live Sessions + force-disconnect (via the heartbeat `disconnect` channel). Documented honest dead-ends (auto-update hardcoded to rustdesk.com, plugins/WoL/privacy-mode client-local). Verified: Pint 127, PHPStan 0, 16 PHPUnit + 5 E2E.

## [2026-06-21 14:05] - Phase 4 Layer 3 (Admin Roles) + Phase 5 (English README, Go retired)
**Agent:** rustdesk-api (Claude Opus 4.8) + sub-agent
**Files Modified:**
- Admin Roles: `database/migrations/..._create_admin_roles_table.php` + pivot; `app/Models/AdminRole.php`; `app/Services/PermissionService.php`; `app/Http/Middleware/CheckPermission.php`; `app/Http/Controllers/Admin/AdminRoleController.php` + views; `app/Models/User.php` (`adminRoles()`, `hasPermission()`); `EnsureAdmin` + admin `AuthController` (delegated admins); `permission:` applied across all admin routes; sidebar permission-gated; `tests/Feature/AdminRoleTest.php`
- `README.md` rewritten in English for the PHP project; `AGENT.md`/`CLAUDE.md` updated (Go retired)
- **Removed legacy Go**: `cmd/ model/ service/ http/ global/ lib/ utils/ debian/ systemd/ conf/ data/ runtime/`, `resources/{web,i18n,templates,version,public}/`, `docs/{admin,api,en_img}/`, `config/*.go`, root `*.go go.mod`, `build.{bat,sh}`, `README_EN.md`, legacy Dockerfiles/compose, `.github/workflows/build*.yml`, Go README images
**Database/API Changes:** New `admin_roles` + `admin_role_user` tables. `permission:` authz on admin routes.
**Summary:** Scoped Admin Roles (delegated console permissions; `is_admin` = full access, fully backward compatible) complete Phase 4. Then retired the entire Go codebase — the repository is now **single-stack PHP/Laravel**. Verified on the cleaned repo: Pint 124, PHPStan 0, ESLint OK, 13 PHPUnit, 5 E2E, and `docker compose up -d --build` deploys end-to-end (`/api/version` 200, `/admin/login` 200).

## [2026-06-21 13:10] - Phase 4 (batch 3, Layer 1): Access Control + client group API
**Agent:** rustdesk-api (Claude Opus 4.8) + sub-agent
**Files Modified:**
- `database/migrations/..._create_{user_group_access,device_group_access}_table.php`; `app/Models/{UserGroupAccess,DeviceGroupAccess}.php`
- `app/Services/AccessService.php`; `app/Http/Controllers/Api/GroupController.php`; `routes/api.php`
- `app/Http/Controllers/Admin/{Group,DeviceGroup}Controller.php` + `resources/views/admin/{groups,device_groups}/edit.blade.php` (access editors)
**Database/API Changes:** New `user_group_access` / `device_group_access` tables. New client endpoints `GET /api/users`, `/api/peers`, `/api/device-group/accessible` (previously missing).
**Summary:** Cumulative user-group + device-group access model (admins see all; users see own + grants; default-open) wired into the new client "group" endpoints. Verified: Pint 117, PHPStan 0, 10 PHPUnit + 5 E2E, a functional resolution test, and an HTTP round-trip.

## [2026-06-21 12:30] - Phase 4 (batch 2): OIDC/OAuth + LDAP/AD login
**Agent:** rustdesk-api (Claude Opus 4.8) + 2 sub-agents
**Files Modified:**
- Infra: `docker/Dockerfile.{toolchain,runtime}` (+ext-ldap), `composer.json` (+laravel/socialite)
- OIDC: `app/Services/OauthService.php`, `app/Http/Controllers/Api/OauthController.php`, `app/Http/Controllers/Admin/OauthProviderController.php` + views, `LoginController::loginOptions`, `config/services.php`, routes
- LDAP: `config/ldap.php`, `app/Services/LdapService.php`, `app/Http/Controllers/Admin/LdapController.php` + view, `LoginController` + admin `AuthController` integration, `.env.example`, routes
- `resources/views/admin/partials/sidebar.blade.php` (OAuth Providers + LDAP/AD nav)
- `docs/modernization/12-access-control-design.md` (design note for batch 3)
**Database/API Changes:** New client routes `/api/oidc/auth`, `/api/oidc/auth-query`, `/api/oauth|oidc/callback|msg`; admin routes for OAuth providers + LDAP. No schema change (providers use existing `oauth_providers`; LDAP is config-driven).
**Summary:** OIDC poll-based device login (Socialite for github/google, generic OIDC discovery) + provider admin CRUD; optional LDAP/AD login (service bind + user re-bind verification, group gating, sync) wired into client and admin login, **disabled by default**. Runtime image rebuilt with ext-ldap. All gates + 10 PHPUnit + 5 E2E green.

## [2026-06-18 23:50] - Phase 4 (batch 1): alarms, recording UI, deploy tokens + device approval
**Agent:** rustdesk-api (Claude Opus 4.8) + sub-agent
**Files Modified:**
- `app/Models/Alarm.php` + `database/migrations/..._create_alarms_table.php`; `app/Services/AlarmService.php`
- `app/Http/Controllers/Admin/{Alarm,Recording,DeployToken}Controller.php` + `resources/views/admin/{alarms,recordings,deploy_tokens}/*`
- `app/Http/Controllers/Api/AuditController.php` (raise alarm on new connection)
- `routes/web.php` (+9 admin routes), `resources/views/admin/partials/sidebar.blade.php` (nav; removed dead Live Sessions link)
- `database/seeders/MailTemplateSeeder.php` (alarm template now uses {$device}/{$message})
- Fixed a nullsafe-on-non-null PHPStan finding in AlarmService
**Database/API Changes:** New `alarms` table. New admin routes for recordings/alarms/deploy-tokens/pending-devices. AuditController now raises alarms.
**Summary:** Connection alarm notifications (+ email via the mail subsystem), recording playback (list/stream/download with path-traversal guard), and deploy-token management + pending-device approval. Re-ran all gates after integration: Pint 105, PHPStan 0, PHPUnit 10/10.

## [2026-06-18 23:15] - Quality gates + test suite + CI + polish — all green
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `pint.json`, `phpstan.neon` + `phpstan-baseline.neon` (Larastan, baselined Eloquent-cast false positives), `eslint.config.mjs`
- `composer.json` (larastan + lint/stan scripts), `package.json` (@playwright/test + scripts)
- `tests/Feature/SmokeTest.php` (10 feature tests; removed default ExampleTest)
- `playwright.config.ts`, `e2e/login.spec.ts` (5 E2E specs)
- `.github/workflows/ci.yml` (PHP gates+tests, JS lint, Playwright E2E jobs)
- `resources/views/admin/partials/navbar.blade.php` (real logged-in user; removed dead profile link)
**Database/API Changes:** None.
**Summary:** Established and passed all quality gates — Pint (99 files), PHPStan level 5 (0 errors via baseline), ESLint (0), PHPUnit (10 passed/26 assertions), Playwright E2E (5 passed). Added a GitHub Actions CI workflow running every gate, and polished the admin navbar.

## [2026-06-18 22:45] - One-command Docker deployment (PHP 8.5 + Apache runtime) — verified
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `docker/Dockerfile.runtime` (multi-stage: composer build → php:8.5-apache, public docroot)
- `docker/entrypoint.sh` (auto APP_KEY gen+persist, migrate, first-run seed, prod caches)
- `docker/apache-laravel.conf`, `docker-compose.yml` (root; SQLite default, single volume, one port)
- `QUICKSTART.md`, `.dockerignore` (exclude Go + stale compiled caches), `.gitattributes` (LF for *.sh)
- `routes/web.php` (`/` → `Route::redirect` so `route:cache` works), `DatabaseSeeder` (admin created only if absent)
- Quality-gate config: `pint.json`, `phpstan.neon`, `eslint.config.mjs`, `package.json`, `composer.json` (larastan + lint/stan scripts)
**Database/API Changes:** None (deployment only).
**Summary:** `docker compose up -d` now brings up the entire app at http://localhost:21114 with ZERO config — SQLite by default (no DB container), auto-generated persistent APP_KEY, auto-migrate + first-run admin seed. Verified via curl and a Playwright login against the production Apache image (PROD_LOGIN_OK). Fixed two real deploy bugs: CRLF entrypoint, and baking dev-only compiled caches (Pail provider) into the --no-dev image.

## [2026-06-18 22:10] - Integrated client API + admin console + mail (parallel agents) — verified end-to-end
**Agent:** rustdesk-api (Claude Opus 4.8) + 3 parallel sub-agents
**Files Modified:**
- Client API: `app/Http/Controllers/Api/{Login,AddressBook,Audit,Record,Devices}Controller.php`, `app/Http/Middleware/RustAuth.php`, `app/Services/{TwoFactor,Recording,Deployment}Service.php`, `routes/api.php`, `bootstrap/app.php`
- Admin: `app/Http/Controllers/Admin/*` (Dashboard, Device, User, Group, DeviceGroup, AddressBook, Strategy, Audit, Setting), `resources/views/admin/*` (CRUD pages), `routes/web.php` (46 admin routes)
- Mail: `app/Services/MailService.php`, `database/seeders/{MailTemplate,Demo,DatabaseSeeder}.php`
- Fixed `database/factories/UserFactory.php` + `DatabaseSeeder` to the reshaped users schema (username/admin seed)
**Database/API Changes:** Full client `/api/*` surface (login+2FA, address book, audit, record, deploy) + complete admin console. Seeds default admin + mail templates + demo strategy.
**Summary:** Three parallel agents built the breadth; integration verified on PHP 8.5 — `migrate:fresh --seed` clean, 78 routes resolve, all 89 compiled Blade views lint-clean, `/api/login` returns a valid AuthBody, sysinfo presets auto-assign a strategy, heartbeat pushes that strategy's config_options, and Playwright drove 6 admin pages with **zero HTTP errors**.

## [2026-06-18 21:20] - Data model + flagship differentiators (strategy-push, presets) on PHP 8.5
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `docker/Dockerfile.toolchain` (switched to PHP 8.5 via mlocati/php-extension-installer)
- `database/migrations/*` + `app/Models/*` (22 entities; users reshaped to real schema)
- `app/Models/User.php`, `app/Http/Controllers/Admin/AuthController.php`, `app/Http/Middleware/EnsureAdmin.php`, `app/Console/Commands/CreateUser.php`, `routes/web.php`, `bootstrap/app.php` (admin auth)
- `config/rustdesk.php`, `routes/api.php`, `app/Http/Controllers/Api/{IndexController,SystemController}.php`, `app/Services/StrategyService.php`
- `Wiki/core/06-design-system.md`
**Database/API Changes:** Full RustDesk schema (devices, address books, strategies+assignments, audit, mail, etc.). New endpoints: `/api`, `/api/version`, `/api/heartbeat`, `/api/sysinfo`, `/api/sysinfo_ver`.
**Summary:** Toolchain now PHP 8.5.7; complete data model; admin login verified end-to-end; and the two differentiators no other OSS server has — heartbeat Strategy-push (with modified_at change-detection) and sysinfo preset auto-registration (strategy/device-group/address-book) — built and verified.

## [2026-06-18 20:25] - Rebuild foundation: toolchain, Laravel scaffold, docs scaffold, dark theme
**Agent:** rustdesk-api (Claude Opus 4.8)
**Files Modified:**
- `docker/Dockerfile.toolchain`, `docker/compose.toolchain.yml` (PHP 8.5 + Composer + Node + Playwright + MariaDB + Mailpit)
- `composer.json`, `artisan`, `app/`, `routes/`, `config/`, `bootstrap/`, `database/`, `public/index.php`, `vendor/` (Laravel 13.16 scaffold, merged in-repo)
- `AGENT.md`, `CLAUDE.md`, `HOW-TO.md`, `DESIGN.md`, `Wiki/`, `DevOps/`, `Skills/` (imported documentation/workflow scaffold; AGENT.md tailored; CLAUDE.md → AGENT.md)
- `public/assets/css/theme-dark.css` (modern dark dashboard theme — original CSS)
- `docs/modernization/07-rewrite-plan-php.md`, `08-build-log.md`, `09-port-status.md` (rebuild plan + tracking)
**Database/API Changes:** Laravel default migrations applied on SQLite smoke DB (users/cache/jobs). No RustDesk-facing schema yet.
**Summary:** Stood up the PHP/Laravel rebuild foundation — Docker build/test toolchain, in-repo Laravel 13 scaffold, imported documentation scaffold (Wiki/DevOps/Skills + AGENT/CLAUDE), and the dark admin theme; legacy Go retained as reference.
