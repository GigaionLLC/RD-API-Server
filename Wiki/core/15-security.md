---
type: "core"
name: "Security & Agent Governance"
status: "stable"
dependencies: []
description: "Establishes the project's Core Security Perimeter and Agentic Governance standard."
---

# 🔒 Security & Agent Governance

## 🛡️ Core Security Perimeter
- **Zero-Trust Access:** *Zero-trust design patterns.*
- **API Protection:** *Rate limits and sanitization guidelines.*

## 🗄️ Database Row-Level Security (RLS)
*Details of Row-Level Security rules and policies governing tables.*

## 🗝️ Secrets Management
- **Environment variables:** *Naming conventions and setup instructions.*
- **Exclusion Rules:** *Making sure no credentials bypass `.gitignore`.*

## Outbound Webhook Boundary

- Webhook delivery accepts only HTTP and HTTPS destinations on explicitly allowed ports
  (`80,443` by default; configure `RUSTDESK_WEBHOOK_ALLOWED_PORTS` when a public custom port
  is intentional).
- Every attempt resolves the destination again, rejects the host if any answer is private,
  loopback, link-local, reserved, or otherwise non-public, and pins the request to a validated
  address. Redirects, inherited proxies, and connection reuse are disabled so the HTTP
  transport cannot perform a second, unvalidated route selection.
- Webhooks have no private-network opt-in. The OIDC trusted-network settings do not apply here,
  deliberately: webhook destinations permit plain HTTP, so they have no TLS name binding to fall
  back on, and their URLs are per-row and admin-editable rather than one provider configuration.
- Destination validation is authoritative at send time, including retries. Admin form
  validation is only an earlier usability check and must not replace the egress guard.
- Treat the complete webhook URL and shared secret as write-only credentials. Admin list and
  delivery-history pages use centralized redacted labels; model serialization hides the raw
  URL, secret, and stored delivery error.
- Transport exceptions are sanitized before logging or persistence, and historical errors are
  sanitized again when rendered so records created by older releases cannot disclose URL path,
  query, fragment, userinfo, or shared-secret values.
- `webhooks.view` grants redacted configuration and delivery history only. Create, update,
  toggle, test, resend, and delete operations require `webhooks.edit` on the server and are not
  rendered for view-only delegates.
- Generic deliveries with a secret are signed replay-resistantly: `X-RD-Signature` is
  HMAC-SHA256 over `"<X-RD-Timestamp>.<raw body>"`, and receivers should reject timestamps more
  than five minutes old and compare in constant time (`docs/webhooks.md`). The body-only
  `X-RustDesk-Signature` is still sent for one release and is deprecated.

## Generic OIDC Egress Boundary

- Generic OIDC issuers and every discovered authorization, token, and userinfo endpoint must
  use HTTPS, resolve entirely to globally routable addresses, and use an allowed port (`443` by
  default; configure `RUSTDESK_OIDC_ALLOWED_PORTS` for an intentional public custom port).
- A self-hosted identity provider on a private network is supported through two opt-ins that
  are both off by default, so the boundary stays closed unless a deployment relaxes it:
  `RUSTDESK_OIDC_ALLOWED_NETWORKS` (comma-separated CIDR ranges, or a bare address for a single
  host) and `RUSTDESK_OIDC_ALLOW_PRIVATE_NETWORKS` (shorthand for `10.0.0.0/8`,
  `172.16.0.0/12`, `192.168.0.0/16`, and `fd00::/8`). Neither relaxes the HTTPS, port, issuer,
  redirect, or DNS-pinning rules, and neither applies to outbound webhooks.
- The trusted set is exactly the set of internal addresses a compromised or spoofed provider
  could aim this server at, and the token endpoint receives the OIDC client secret. Two
  narrowing rules therefore always hold. A private address is accepted only for the issuer's
  own host, so a discovery document cannot redirect a login to a different internal service.
  And loopback, link-local, multicast, IPv4-mapped IPv6, NAT64/6to4/Teredo translation
  prefixes, and cloud instance-metadata addresses (`169.254.169.254`, `fd00:ec2::254`,
  `100.100.100.200`) are refused in every mode and cannot be overridden.
- Allowlist entries are either understood completely or discarded. Catch-all ranges, prefixes
  shorter than `/8` (IPv4) or `/7` (IPv6), entries with host bits set, and entries that fall
  wholly inside a permanently blocked range are rejected at parse time, named in the startup
  log, and repeated in the failure log when a sign-in stops. One bad entry never disables the
  others, and a mixed public/private answer set for one host is still rejected outright.
- Trusting a private range changes which addresses are permitted; it does not weaken TLS. The
  provider must still present a certificate valid for the hostname in its issuer URL. Install
  an internal CA into the container trust store rather than disabling verification --
  certificate validation is what stops a hostile DNS answer from redirecting a login to
  another machine inside an allowed range.
- Discovery must assert the configured issuer. A missing or mismatched `issuer`, unsafe URL, or
  unsafe endpoint aborts the login before an authorization URL is returned.
- Discovery, token, and userinfo requests resolve immediately before use and pin the validated
  address into the connection. Redirects, inherited proxies, and connection reuse are disabled;
  token and userinfo destinations are resolved again after discovery to prevent DNS rebinding.
- Cross-host endpoints remain supported when each endpoint independently passes the public
  network checks. The guard does not assume that every standards-compliant provider uses one
  hostname. The issuer-host rule applies only to private addresses, so a public cross-host
  provider is unaffected by a configured allowlist.
- Every rejection is logged with the reason, the offending address, the issuer, and the state of
  the trusted-network allowlist. A discovery failure is otherwise indistinguishable from a wrong
  client secret, which makes a correctly configured provider look broken. Log context carries no
  client secret, authorization code, or bearer token, and transport messages are stripped of URL
  userinfo and query strings before they are written.
- Sign-in screens keep a generic failure message. Rejection reasons can name internal addresses
  and the SSO routes are reachable before authentication, so the detail stays in the server log.
- Host resolution unions DNS answers with the name service switch so hosts published only
  through `/etc/hosts` (Compose `extra_hosts`, Kubernetes `hostAliases`) are validated rather
  than invisible. Every record type is queried separately, because one failing type would
  otherwise discard answers already collected. Both changes only widen the answer set, and the
  guard rejects a host when any answer fails, so neither can weaken the boundary. PHP offers no
  IPv6 form of the name-service lookup, so a host published only as an IPv6 `/etc/hosts` entry
  still needs a real `AAAA` record.

## Break-Glass Administrator

- One account carries `is_protected_admin`. It grants no permission of its own: `is_admin` already
  confers unconditional access, and this flag only refuses the writes that would take that access
  away. A stored generated column with a unique index makes "at most one" a database fact rather
  than an application convention, so concurrent writes cannot produce two.
- The designated account cannot be demoted, disabled, deleted, or restricted to SSO-only sign-in,
  from the console, from the bulk actions, or from `/api/v1`. Bulk actions use mass builder writes
  that fire no model events, so they carry their own explicit exclusion.
- It is also exempt from LDAP attribute synchronization. Before this existed, `LDAP_SYNC=true`
  wrote `is_admin` from directory group membership on every sign-in, and that membership test
  returns false whenever `LDAP_ADMIN_GROUP` is unset -- so the default configuration silently
  demoted a linked administrator. Ordinary administrators are still synchronized.
- The designation is never fillable and is never reachable over HTTP. It moves only through
  `php artisan rustdesk:admin:protect`, which refuses any account that could not actually be used
  to recover access: not a full administrator, not active, SSO-restricted, or federated. Clearing
  it requires `--clear --i-understand`.
- `php artisan rustdesk:admin:reset` restores access from a shell when the console is unreachable.
  It removes a security control only when explicitly told to (`--unlink-federated-identities`,
  `--clear-force-sso`, `--clear-2fa`), names what it removed, and records a `ConsoleAudit` row plus
  a warning-level log entry, because CLI credential changes are otherwise invisible: the console
  audit trail is written by HTTP middleware only.
- Anyone able to run these commands already holds the database credentials, the application key,
  and root inside the container, so they grant no authority that population lacked. They make the
  change auditable, which a hand-written `UPDATE` would not be.

## Initial Administrator Credential

- `ADMIN_PASS` is optional. Unset, the first administrator receives a password generated with
  `random_int()` over an alphabet that omits visually ambiguous characters, at a length chosen for
  entropy rather than composition rules, and validated against the same policy an operator-supplied
  value faces.
- It is surfaced once on stderr at first boot and written to `storage/app/.initial-admin-password`,
  owned `root:root` mode `0400` so an application file-read primitive cannot disclose it, never
  under `storage/app/public`, never in `storage/logs`, never in the database, and never on any
  route. The file deletes itself the first time that account signs in.
- The seeder holds a row lock across the existence check and the insert, so two replicas booting
  against one database cannot both generate a credential. An existing administrator's password is
  never rotated on any subsequent boot.

## Federated Role Grants

- An identity-provider group may grant a console admin role (Admin → SSO role mappings). A
  mapping never writes `users.is_admin`, so a local full administrator always remains the way
  back into a console whose provider is broken, and accounts holding `is_admin` are skipped by
  synchronization entirely.
- Authoring a mapping decides who becomes an administrator, which is the same escalation surface
  as rewriting a role. Mutation is full-administrator-only in the controller;
  `sso_mappings.view` grants inspection only and no `.edit` counterpart exists.
- A `global` role grants every permission, including `settings.edit`, which can rewrite the SMTP
  configuration that delivers email sign-in codes. Mapping a group to one therefore requires
  `SSO_ROLE_MAPPING_ALLOW_GLOBAL=true`, an env setting needing host access rather than a console
  session. The flag is re-checked at sign-in, so disabling it revokes what it granted.
- Mappings are scoped to one provider and matched exactly against a normalized key. LDAP values
  are distinguished names, where whitespace around `,` and `=` is insignificant; OIDC values are
  opaque provider strings. There are no wildcards or regular expressions, and no cross-provider
  fallback matching.
- Role assignments carry provenance. A sign-in reconciles only the grants its own provider owns;
  hand-assigned roles and another provider's grants are never read, written, or deleted. The
  user form edits manual grants only.
- Synchronization never revokes on uncertainty. A directory or userinfo request that failed, a
  provider with no configured group claim, and a truncated Active Directory `memberOf;range=`
  answer all leave existing grants untouched. Only an explicitly empty group list revokes.
- Synchronization runs outside the identity transaction and can never fail a login. A change in
  effective authority bumps `credential_version` and revokes the account's client bearer tokens,
  whose `is_admin` value is a snapshot taken when they were issued.
- Group claims are read from the OIDC userinfo response only. No ID token is parsed anywhere in
  this application, so reading groups from one would trust an unverified assertion. Providers
  that emit groups exclusively in the ID token (Entra ID) or not at all (Google) are unsupported.
- Every effective change is recorded in `sso_role_sync_logs` with the provider, matched groups,
  roles granted and revoked, and the login channel. Skips are recorded as deliberately as
  changes, because a silent no-op is this feature's most likely failure.

## Identity Provider Trust Boundary

- OAuth/OIDC issuer, client, and provider-type configuration is an authentication trust root.
  Delegated administrators may inspect redacted provider state but only a full administrator
  may create, update, or delete a provider.
- Existing external identities are keyed inside that trust domain. A provider with linked
  identities cannot change its issuer, client, type, or key in place; it must be explicitly
  deleted and recreated. Deletion removes its links transactionally before the provider key
  can be reused, so a replacement issuer cannot inherit the previous users.
- Console SSO treats the identity provider as the sign-in trust anchor and does not layer the
  application's local TOTP challenge onto that path. Operators who require MFA for SSO must
  enforce it at the identity provider; the application must not claim that every OIDC provider
  or policy guarantees MFA.

## LDAP Identity Boundary

- A successful directory bind does not authorize whichever local account happens to share its
  username. LDAP users resolve only through a unique persisted directory-provider + immutable
  subject hash; both client and console login use that exact linked user.
- New directory identities receive a collision-safe local username and an unusable random local
  password. Existing local or legacy accounts are never adopted automatically, so ambiguous
  upgrades fail secure instead of inheriting full-admin flags or delegated roles.
- `LDAP_SUBJECT_ATTR` must name an immutable identifier (`entryUUID` for OpenLDAP or
  `objectGUID` for Active Directory); blank and reusable DN subjects fail closed. Set a stable
  `LDAP_PROVIDER_ID` before intentionally moving the same directory to a different endpoint.
- Provider/subject and one-link-per-user database uniqueness, transactions, and retries serialize
  concurrent first logins. Later username/profile sync cannot move a link to another account.

## Inbound Proxy Boundary

- The bundled Compose files default an unset `TRUSTED_PROXIES` to the supported `*` convenience
  mode. It trusts `X-Forwarded-For` and `X-Forwarded-Proto` from every immediate caller and emits
  a startup warning. It is safe only when network policy makes the application port reachable
  exclusively through a sanitizing proxy.
- The recommended production boundary sets `TRUSTED_PROXIES` to the proxy's exact
  application-observed IP address or a narrow isolated CIDR; multiple entries are comma-separated.
  An explicitly empty value disables forwarded-header trust for direct HTTP operation.
- Public HTTPS deployments use their external HTTPS origin for `APP_URL` and set
  `SESSION_SECURE_COOKIE=true` as defense in depth. Neither setting replaces explicit proxy
  trust: the request scheme and client address still come through the inbound proxy boundary.
- Do not use wildcard mode or a network that untrusted clients can reach directly. The proxy must
  overwrite the public `Host` and forwarded scheme and construct a trustworthy client chain
  instead of passing client-supplied headers through unchanged. The application accepts only
  `X-Forwarded-For` and `X-Forwarded-Proto` from trusted peers; forwarded host, port, and prefix
  are ignored to prevent generated-URL poisoning.
- The application port must not be exposed through a path that bypasses the proxy. A dedicated
  internal proxy network, a loopback-only host binding, or a proxy-only firewall rule establishes
  this boundary. Never trust a shared bridge gateway/NAT peer when it also represents callers
  that are outside the deployment's trusted host boundary.
- Mixed-content errors, HTTP redirects from a public HTTPS origin, or cookies missing `Secure`
  indicate a broken proxy trust boundary. Confirm the proxy and configured trust mode instead of
  masking the issue with hard-coded secure asset helpers or a globally forced URL scheme.
- Client IPs feed login and 2FA throttles, API-key IP allowlists, the recording-upload source
  allowlist, audit records, and last-seen metadata. Any new IP-based security control must use the
  framework request IP and retain this trusted-proxy boundary.
- In `*` mode, a caller that can reach the application port without passing the sanitizing proxy
  can choose its own `X-Forwarded-For`. That turns every IP-keyed throttle into a suggestion and,
  more importantly, satisfies the API-key and recording-upload IP allowlists, which are
  authorization controls rather than throttles. Keep the port private or pin `TRUSTED_PROXIES` to
  the proxy's address before relying on those allowlists.

## Login Challenge Boundary

- Email and stock-client TOTP login both require a password-proven, opaque challenge before a
  passwordless second request can issue an access token. The challenge is bound to the exact
  user, RustDesk id, and UUID; only its SHA-256 digest is persisted.
- Challenges expire after five minutes, are superseded by a new attempt for the same device,
  and are consumed once under a database row lock. Replay, cross-user, cross-device, and
  cross-UUID submissions fail.
- Each row has its own five-guess budget, so rotating source IPs cannot reset it. A live TOTP
  code without the password-proven challenge is insufficient; the supported one-request path
  still requires the local/LDAP password and TOTP together.

## Delegated Administration Boundary

- A delegated (group or individual) role only reaches devices, users and device groups inside its
  scope (`AdminScopeService`). A strategy is in a delegate's scope only when every assignment row
  **and every device that references it directly** (`devices.strategy_id`) is in scope.
- A delegated admin's deploy token is bounded by the same scope on `/api/devices/cli` and
  `/api/devices/deploy`: in-scope strategies only, existing in-scope device groups only (no group
  creation), and no adoption of a device owned outside the scope. Full administrators' tokens keep
  the historical behaviour.
- Strategy options that redirect a client (`custom-rendezvous-server`, `relay-server`,
  `api-server`, `key`) or route it through a credentialed proxy (`proxy-url`, `proxy-username`,
  `proxy-password`) can be added, changed or removed only by unrestricted administrators, in the
  console and the v1 API (`ClientConfigService::FULL_ADMIN_ONLY_OPTION_KEYS`).
- A delegated editor's save never loses such a key: the editor renders and posts the stored value
  (and `Admin\StrategyController::update` re-merges any stored value its control cannot express),
  so an unrelated edit succeeds with the value intact while setting, changing or removing it is
  still rejected. The same rule keeps every stored value a catalog control cannot express
  (rendered as `Custom: …`) — see the precedence rule in
  [docs/modernization/10-client-config-keys.md §1c](../../docs/modernization/10-client-config-keys.md).
- Strategy writes follow one contract everywhere: **a value stored in a strategy always wins; the
  server never adds, rewrites or drops an option value by itself**, including when a later release
  turns a hand-set custom key into a built-in control.

## OIDC Device Sign-in Approval

- The RustDesk OIDC device flow lets anyone start a sign-in and send the provider link to someone
  else. The callback therefore never binds an identity to a device on its own: it renders an
  approval page (reported device name/OS, RustDesk id, requesting IP, time) and issues the bearer
  token only after `POST /api/oidc/confirm` with the page's one-time nonce and the matching
  HttpOnly SameSite=Strict `rd_oidc_approval` cookie. A second callback for the same session is
  refused, so the holder of the polling code cannot mint their own approval page.
- Pending sessions are keyed by `sha256(polling code)`; an undelivered AuthBody is encrypted with the
  application key. `POST /api/oidc/auth` is throttled per source. The runtime access log omits the
  query strings of `/api/oidc/auth-query` and the callback; Nginx error-log lines for failed
  upstream connections can still contain the request line.

## Credential Storage Boundary

- Client bearer tokens (`auth_tokens.token_hash`), deploy tokens (`deploy_tokens.token_hash`) and
  API keys are stored only as SHA-256 digests. The plaintext is shown once (login response, deploy
  token creation) and can never be read back.
- Address-book peer `password` and `hash` (password-equivalent for connecting) are encrypted with
  the application key via the model's `encrypted` cast; the client API returns the same plaintext.
  See the Authenticator Secret and Application-Key Boundary below — the key and the database are
  one backup unit.
- OAuth/OIDC provider `client_secret` and webhook `secret` are encrypted the same way (since
  1.10.0-beta.6, migration `2026_12_13_210002`, idempotent and reversible while the key is
  present). Admin forms never re-display them: a blank field keeps the stored value; a webhook
  update with `clear_secret=1` removes it.
- Strategy `options` are encrypted the same way (`strategies.options`, `encrypted:array`). A
  strategy push can carry credentials: `proxy-password`, `default-connect-password`, TURN
  credentials inside `ice-servers`, and any secret an administrator pasted under a custom key. The
  whole map is encrypted rather than a list of "sensitive" keys, because custom keys are free-form
  and a key list would always lag behind. The heartbeat push and the client API still send the
  plaintext values — the client needs them — and nothing queries inside the column. The strategy
  editor never sends a stored credential back to the browser: the field renders empty with "Stored
  — leave blank to keep", an empty submission keeps the stored value, and a separate "Clear the
  stored value" checkbox removes it.
- New deploy tokens without an explicit expiry expire after `RUSTDESK_DEPLOY_TOKEN_TTL_DAYS`
  (default 365).
- Dead credentials are deleted by the daily `rd:prune-expired` command
  `RUSTDESK_EXPIRED_RECORD_GRACE_DAYS` (default 7) after they stopped working: expired or revoked
  client tokens, used or expired verification codes, expired share links, expired never-used
  deploy tokens (used ones wait for the audit window), and stale OIDC sign-in states.

## Sign-in Attempt Log and Retention

- Every console sign-in (password, LDAP, SSO callback, TOTP/email/recovery-code challenge) and
  every client `/api/login` attempt writes one `login_logs` row (`App\Services\LoginAttemptRecorder`):
  `status` success/failure, `method`, the attempted name (control characters stripped, max 100
  characters), user id when known, IP, user agent (max 255), and a machine-readable
  `failure_reason` (`invalid_credentials`, `throttled`, `account_locked`, `account_disabled`,
  `not_admin`, `sso_required`, `invalid_code`, `challenge_expired`, `sso_*`, …). The password is
  never passed to the recorder.
- A wrong password and an unknown account produce the same reason and the same single insert, so
  the log adds no timing or response difference. Throttled and locked-out rejections, and stale
  challenge posts, are recorded at most once per throttle window per account+source, so a flood
  cannot grow the table at request rate. A failed write is logged without the attempted name and
  never breaks the sign-in.
- The correct first factor of an account with a second factor is not recorded on its own; the
  challenge result is.
- Retention (daily `audit:prune`, 0 = keep forever): `RUSTDESK_AUDIT_RETENTION_DAYS` (default 180)
  for connection / file / sign-in logs, alarms and SSO role-sync log;
  `RUSTDESK_CONSOLE_AUDIT_RETENTION_DAYS` (365); `RUSTDESK_MAIL_LOG_RETENTION_DAYS` (90). A
  connection `new` row without a matching `close` row (same peer, session and connection id) is
  treated as an open session and never deleted. Deletes run in batches of 5000.

## Login Throttling and Disclosure Boundary

- Client and console logins are limited per account+source and per source (IPv6 bucketed per /64),
  and by a per-account failure ceiling across all sources (`App\Support\LoginThrottle`, default 20
  failures per 15 minutes). The ceiling is checked before any LDAP bind, so the server cannot be
  used to exceed it against directory accounts; a successful sign-in resets it.
- Lockout abuse: a network the account completed a full sign-in from (every factor) within
  `RUSTDESK_LOGIN_TRUSTED_NETWORK_DAYS` (default 30; IPv4 /24, IPv6 /64) is exempt from the
  per-account ceiling, so a stranger failing logins for `admin` cannot lock the real admin out of
  their usual network. Per-source limits still apply there, and every other network is still
  refused. Trust is kept in the cache under hashed keys for the username, email and typed name; a
  password-only step (2FA not completed) never records it. `0` disables the exemption.
- Second factor: one per-user attempt budget (`App\Support\SecondFactorBudget`, default 10 per 15
  minutes, `RUSTDESK_LOGIN_2FA_MAX_ATTEMPTS` / `RUSTDESK_LOGIN_2FA_DECAY_MINUTES`) covers TOTP,
  recovery codes and emailed login codes on both the console challenge and the client API. Each
  attempt is counted with an atomic cache increment before the code is checked, so parallel
  guesses cannot exceed it; success resets it. On the client's passwordless second step it is
  consumed only after a genuine password-proven challenge is found, so knowing an account name is
  not enough to burn the real user's budget.
- Account state (disabled, unverified, SSO-only) is disclosed only after a correct password, and an
  unknown account name costs the same password-hash work as a known one.
- The admin console enforces the account's login verification: TOTP accounts use the authenticator
  challenge, and email-verification accounts receive an emailed code (bound to the browser session,
  five-guess budget, fails closed when mail cannot be sent).
- Accepted TOTP time steps are recorded per account (`users.two_factor_last_counter`); a code for
  that step or an earlier one is refused, on the client and in the console.

## Self-Service Boundary (`/me`)

- Any active account may sign in at the shared **Sign in** page; where it lands is a routing
  decision (`App\Support\PostLoginDestination`), not an authorization one. The console stays gated
  by `EnsureAdmin` plus `permission:` middleware, so a client account that signs in successfully
  still cannot open an `/admin` route.
- `/me` is gated by `auth` and `EnsureActiveAccount`, which ends the session of an account that was
  disabled or left unverified after the session started.
- No `/me` controller consults a console permission. Each one scopes its queries to
  `$request->user()`; a record belonging to another account is simply not found (404), and a shared
  address book with a read-only collaborator rule rejects writes with 403. `MeAccessTest` sweeps
  every registered `/me` route for cross-account access and fails when a new route is not
  classified.
- The password change requires the current password, is throttled per account+source, and reuses
  `AccountCredentialService`: the credential version bumps, every other browser session, client
  token, API key and pending reset link is invalidated, and only the session that made the change
  is re-seeded. Federated (LDAP/SSO-linked) accounts have no local password to replace and are told
  so instead of being offered a form.
- Two-factor management is one implementation (`Admin\TwoFactorController`) rendered under both
  `/admin/2fa` and `/me/two-factor`; the recent-authentication window, session-bound enrollment
  state and throttle keys are identical, so the smaller shell cannot become the weaker door.

## Browser Hardening

- Web (console) responses carry `X-Content-Type-Options: nosniff`,
  `Referrer-Policy: strict-origin-when-cross-origin`, `X-Frame-Options: SAMEORIGIN`,
  `Cross-Origin-Opener-Policy: same-origin`, a `Permissions-Policy` and
  `Content-Security-Policy: frame-ancestors 'self'`; HSTS (`max-age=31536000`) is added only on HTTPS
  requests (`App\Http\Middleware\SecurityHeaders`). There is no script CSP yet because console
  views and the viewer's injected configuration use inline scripts.
- Headers the middleware does not intentionally own are left as the response set them, so a
  controller's stricter value wins (`WebClientController` sends `Referrer-Policy: no-referrer` on
  the viewer document).
- `Permissions-Policy` denies features the console and the browser viewer never use —
  accelerometer, ambient light, bluetooth, camera, display capture, geolocation, gyroscope, HID,
  magnetometer, microphone, MIDI, payment, serial, USB, XR — to every origin, including
  same-origin frames. It does **not** list `fullscreen`, `autoplay`, `clipboard-read` or
  `clipboard-write`: those keep the default allowlist (this origin), because the embedded viewer
  calls `requestFullscreen()`, plays remote audio and writes the clipboard, and the viewer frame
  grants them with its own `allow="fullscreen; autoplay; clipboard-write"` attribute. Passkey
  WebAuthn features (`publickey-credentials-get` and `publickey-credentials-create`) are explicitly
  allowed for `self` only: the console's sign-in, second-factor, confirmation and account-security
  ceremonies need them. The earlier `publickey-credentials-get=()` denial made Chromium refuse the
  passkey sign-in, second-factor and confirmation prompts with a `Permissions-Policy` error in
  1.10.0 and 1.11.0; registration still worked because `publickey-credentials-create` was never
  listed and kept its `self` default (`create=(self)` now states it explicitly). Denying the
  viewer features or WebAuthn would break shipped functionality, so the allowed set is a reviewed
  decision, not an omission. Remote "camera view" in the viewer is a stream from the remote host and needs no local
  camera permission.
- `Cross-Origin-Opener-Policy: same-origin` separates the console's browsing context from any
  cross-origin window. Nothing in the console opens a cross-origin popup that needs `window.opener`;
  the OIDC/SSO redirects are top-level navigations.
- The standalone web viewer (`/assets/webclient/src/ui/viewer.html`) is a development page and the
  runtime Nginx returns 404 for it; operators use the authenticated Connect flow. The standalone
  page requires an encrypted, key-verified session and never takes the server host or key from
  the URL.

## Probe and Dependency Gates

- `GET /healthz` is the readiness probe: `200 {"status":"ok"}` once a `select 1` reaches MariaDB,
  otherwise `503 {"status":"unavailable"}`. It leaks nothing about the failure (no driver message,
  host, version, or trace) and logs the exception class only at `warning` level. It runs outside
  the `web` middleware group, so a probe starts no session and writes no cookie, and it is not
  rate limited: throttling a probe turns a healthy container into a reported failure. `/up`
  remains the framework's database-free liveness route.
- The production image's `HEALTHCHECK` calls the same route (`docker/healthcheck.php`), so
  "healthy" means "can reach its database", not "the process is running".
- CI gates the dependency supply chain. `php scripts/dependency-audit.php` runs `composer audit`
  and fails on an advisory missing from the reviewed `scripts/audit-baseline.json`; adding an
  entry there is a reviewable statement of known, still-present debt, and the entry is deleted in
  the change that updates the package. `npm audit --omit=dev --audit-level=high` covers runtime
  JavaScript only.

## Device Enrollment Boundary

- Unknown devices fail closed by default: `RUSTDESK_REQUIRE_DEPLOYMENT=true` and
  `RUSTDESK_AUTO_REGISTER=false`. They receive the stock empty/`ID_NOT_FOUND` responses without
  creating rows, firing webhooks, consuming disconnects, or receiving strategy secrets.
- Existing approved devices continue to require their exact stored non-empty UUID. Deployment
  tokens and explicit operator approval are the authenticated enrollment paths.
- Legacy first-seen enrollment is available only when both switches are deliberately reversed.
  That compatibility mode inherently trusts the first caller for a RustDesk ID; it is bounded by
  per-source and global one-minute registration ceilings plus a total-device quota. Defaults are
  30 per source, 100 globally, and 5,000 total devices.
- The framework request IP is authoritative for enrollment limits, so reverse proxies must obey
  the configured trusted-proxy boundary above.
- Device-supplied `OPTION_PRESET_*` values on `/api/sysinfo` are an enrollment-time action only.
  They apply on the first accepted upload (`devices.presets_applied_at`), fill blanks without ever
  replacing an existing direct strategy, non-default device group, name or note, and match
  strategies and device groups against existing rows only (a device can never create a group).
  Knowing a device's `id` + `uuid` therefore does not let a local user move it into another
  strategy (and read that strategy's options) after enrollment. Re-filing an enrolled device is
  an administrator action (console, v1 API, or deploy-token `/api/devices/cli`).

## Unauthenticated Device Endpoint Flood Ceilings

- `/api/heartbeat`, `/api/sysinfo`, `/api/sysinfo_ver`, `/api/devices/deploy` and `/api/devices/cli`
  are unauthenticated at the HTTP layer, so they share one per-source ceiling
  (`throttle:device-api`; `RUSTDESK_DEVICE_API_PER_MINUTE`, default `6000` per minute per IPv4
  address or IPv6 /64; `0` disables it). It answers `429` with `Retry-After` and a JSON `error`.
- The default is sized for a real fleet, not for one client: an idle client heartbeats every 15
  seconds and every 3 seconds during a session, so 6000/min is roughly 1500 idle or 300 active clients
  behind one NAT address. Raise it for a site that puts more behind one address; lowering it below
  the fleet's honest rate only buys outages.
- `/api/audit/*` keeps its fine-grained guard (`AuditIngestionGuard`, which acknowledges with the
  stock `{}`) and gets a separate, higher outer flood ceiling
  (`RUSTDESK_AUDIT_API_PER_MINUTE`, default `15000`). One per-minute ceiling on both would contradict
  the audit contract's 12,000-valid-events-per-source design.
- These limiters are keyed by the framework request IP, so the trusted-proxy boundary above decides
  what "one source" means. They are separate from every login limiter: a source that saturates its
  heartbeat ceiling can still sign a user in.

## Audit Ingestion Boundary

- The RustDesk audit feeds are fire-and-forget and do not carry an account bearer. Current
  connection, file-transfer, and alarm writers do carry the controlled device's `id` and `uuid`.
  A write is accepted only when both exactly match an existing approved device.
- Unknown devices, UUID mismatches, unapproved devices, malformed fields, oversized bodies, and
  rate-limited requests receive the normal empty JSON acknowledgement (`{}`) but produce no
  database, email, or webhook side effects. This preserves the client wire contract without
  exposing validation details to an unauthenticated caller.
- Since client 1.5.0 every event also carries a per-record `nonce` and the client treats only a
  2xx with an **empty** body as success, re-posting the record otherwise (10 s, then 30 s, deadline
  120 s). A stored event is therefore acknowledged with `200` and no body, and a repeated nonce
  from the same device is acknowledged identically without a second row and without repeating its
  alarm, mail, or webhook. The guarantee is a database fact — `unique(peer_id, client_nonce)` on
  `audit_conns`/`alarms`, `unique(from_peer, client_nonce)` on `audit_files` — so it holds under
  concurrent retries, and the scope is the reporting device, which stops one device from
  suppressing another's record. Identity binding and the rate limits above run before the dedupe
  write, so a duplicate cannot be probed to learn whether a nonce exists elsewhere. A write that
  fails rolls back and answers `{"error":…}` with 200, which the client retries, so a transient
  database failure cannot silently lose an audit record.
- Body ceilings are 16 KiB for connection events, 64 KiB for file events, and 16 KiB for alarms.
  Stored strings, enums, IPs, arrays, and counters also have destination-appropriate limits;
  JSON nesting is capped and random `u64` session identifiers are decoded without precision loss.
- One-minute rate limits default to 300 invalid requests per source IP, 12,000 valid requests per
  source IP, and per-device ceilings of 240 connection, 1,200 file, and 60 alarm events. Operators
  may tune these with the `RUSTDESK_AUDIT_*` environment variables in `.env.example`.
- The older `POST /api/audit/conn` note body contains no UUID and cannot be safely attributed, so
  that exact legacy shape now acknowledges without changing a row. The application also provides
  the bearer-authenticated `GET /api/audit/conn/active` plus `PUT /api/audit` guid flow. Both
  operations independently require owner, delegated group, or administrator access to the target
  device, so knowing a guid cannot grant cross-account write access. Clients still using the exact
  legacy POST will not persist a note unless upstream adds an attributable credential; a
  compatibility caller that adds the matching device UUID is additionally scoped by both peer id
  and session id.

## Generated Output Boundaries

- Database-backed HTML mail templates are trusted layout, but every runtime placeholder is
  centrally HTML-escaped by `MailService`. Usernames, device labels, links, and audit messages are
  text values and must never be inserted as raw markup.
- Every admin CSV export passes through the shared export concern. Cells whose first meaningful
  character is `=`, `+`, `-`, or `@` are prefixed with an apostrophe, including attempts hidden
  behind leading controls, spaces, or a UTF-8 BOM, so spreadsheet software treats them as text.

## Email Login Challenge Boundary

- After the password succeeds, email verification issues a fresh 64-character random challenge
  and a six-digit code for one exact user, RustDesk id, and device UUID. The challenge expires
  after five minutes; issuing another challenge for that same user/device invalidates the prior one.
- The API returns the challenge secret to the client but persists only its SHA-256 digest. The
  six-digit email code is stored with the configured password hasher, never as plaintext. Both
  values are hidden from model serialization.
- The stock client's `type:"email_code"` request must echo the challenge `secret` together with
  the same username, `id`, and `uuid`. Missing or rebound fields receive the same generic
  wrong/expired-code response and cannot issue a token.
- Each challenge has its own five-failure budget in the database. Verification locks the row,
  so rotating source IPs or racing requests cannot bypass this budget. The challenge is disabled
  at the fifth wrong code and atomically consumed on success, preventing replay.
- Rows created before the challenge-hash migration contain no challenge digest and are therefore
  intentionally unusable after deployment; the user can begin a fresh five-minute login attempt.
- The exact `login_verify = 'email'` policy requires a non-null address containing at least one
  non-whitespace character. Admin create/edit requests and API v1 partial updates validate the
  effective policy, while the user-management command rejects an explicit clear before changing
  the password, role, address, or credential version.
- With directory attribute synchronization enabled, LDAP refuses the complete linked-account
  refresh before assigning any fields when the directory removes or supplies a malformed address
  required by email verification. It does not keep a potentially stale destination, persist an
  undeliverable value, or silently weaken the policy.
- A named MariaDB CHECK makes the address invariant durable with byte-exact policy comparison.
  The deployment migration performs a read-only preflight and aborts with a bounded list of user
  IDs when historical invalid state exists. Operators must add a valid address or intentionally
  change policy; the migration never converts a configured second factor to password-only.
- Run the preflight and constraint installation with old writers quiesced. `ALTER TABLE` cannot be
  made atomic with the preceding read, so a legacy write between them can make installation fail.

## Two-Factor Recovery Boundary

- Authenticator recovery codes are returned only in the successful enrollment response. That
  response is private/no-store and the plaintext list is never written to the database-backed
  session, user row, model serialization, or logs.
- The user row stores only versioned HMAC-SHA-256 digests separated from other uses of `APP_KEY`.
  Verification accepts the current key and configured `APP_PREVIOUS_KEYS`, consumes one digest
  under a row lock, and rejects replay from concurrent or stale requests.
- Legacy plaintext lists are converted by the deployment migration and are also upgraded under
  lock if encountered during a rolling transition. Rolling back the one-way digest migration
  invalidates affected recovery lists; the authenticator remains usable and new recovery codes
  require re-enrollment.

## Canonical Authenticator State Boundary

- An active account TOTP factor has all three structural signals together:
  `login_verify = 'totp'`, `two_factor_enabled = 1`, and a non-null encrypted seed. Inactive
  `off`/`email` state has a false enabled flag and null seed, confirmation time, and recovery
  list. Policy values are compared byte-for-byte so the database's case-insensitive text
  collation cannot turn variants such as `TOTP` into a state PHP would interpret differently. A
  named MariaDB CHECK rejects partial or non-canonical states after deployment.
- Before the repair migration changes any account, it decrypts and format-validates every stored
  seed using the current `APP_KEY` or a configured `APP_PREVIOUS_KEYS` key. Any missing key,
  malformed ciphertext, or invalid seed aborts before the first normalization write. Operators
  must restore the matching key instead of silently discarding an unreadable factor.
- A valid seed plus either historical active signal is normalized to active TOTP (strongest
  security intent wins). An active signal without a seed becomes `off`, except an existing
  `email` policy remains email; orphan seed/metadata and unknown policies become canonical
  inactive state. Rolling back drops only the CHECK and does not recreate unsafe split state.
- Only an account with console access may enroll or remove its own TOTP through the protected
  personal settings. Generic user administration can set `off` or `email` only when TOTP is
  inactive. An active factor is read-only there and preserved under a row lock; factor-state
  fields must be missing from generic requests and are stripped defensively before persistence.
  Full and delegated administrators cannot inject, replace, clear, or corrupt another account's
  seed or recovery codes through the generic editor.
- Run the normalization/constraint migration with old writers quiesced. Its preflight and repair
  transaction prevent partial application failures, but MariaDB cannot make the repair and
  subsequent `ALTER TABLE` one atomic unit; a legacy writer between them can make constraint
  installation fail. Back up the database and matching application keys first.

## Two-Factor Management Reauthentication Boundary

- A console session may change its own authenticator only shortly after its configured sign-in
  flow completes. The marker is issued centrally after local, LDAP, or SSO authentication has
  established the final browser session, and only after the application TOTP challenge when that
  challenge applies. Password acceptance while a TOTP challenge is still pending never qualifies.
- The marker is encrypted independently of the database session and bound to the exact user,
  credential version, current password hash, regenerated browser-session ID, issue time, expiry,
  and a random nonce. It expires after five minutes by default;
  `AUTH_TWO_FACTOR_MANAGEMENT_TIMEOUT` is clamped to 60-900 seconds. Remembered or pre-upgrade
  sessions without the marker remain signed in but cannot mutate two-factor state. Every route
  that reads or consumes this state uses session blocking so overlapping requests cannot restore
  a consumed marker or pending enrollment snapshot.
- The settings page remains readable after expiry, but it clears and never renders a pending
  enrollment secret. Starting and confirming enrollment and removing the factor each recheck
  freshness. Candidate setup state is encrypted and bound to the same account, credential
  version, marker nonce, and short expiry, so it cannot cross accounts, browser sessions, or a
  later completed sign-in.
- Successful enrollment is serialized against the user row and cannot overwrite a factor enabled
  concurrently. Removal requires the existing authenticator or one unused recovery code unless
  that exact factor was already proved while completing the immediately preceding application
  sign-in. Carried factor assurance is keyed to the enrollment's encrypted seed and confirmation
  time, so proof for a replaced factor cannot remove its successor. This permits a final recovery
  code to complete sign-in and removal without demanding a nonexistent second code. Failures are
  rate-limited per account and source IP; success clears the seed, recovery list, confirmation
  time, login mode, pending setup, and recent marker together.
- LDAP and SSO accounts use a new completed directory/provider sign-in instead of their unusable
  random local password. The explicit “Sign out and sign in again” action invalidates the current
  application session and returns the newly authenticated account to its two-factor settings.
  An OIDC provider can satisfy that authorization from its own existing session; operators must
  configure provider-side reauthentication or step-up policy when fresh IdP credential entry is
  required. SSO does not carry application-factor assurance, so removal still requires the
  current authenticator or a recovery code.

## Console Passkey Boundary

- A console account can register WebAuthn credentials (passkeys) as passwordless sign-in or as a
  second factor. The server stores only the credential id, public key, signature counter,
  transports, operator-assigned name, last-used time, AAGUID and backup flags under an opaque
  per-account user handle; private keys and biometrics never leave the authenticator.
  Attestation is requested as `none` (authenticator provenance is not a trust input) and user
  verification as `preferred`.
- The relying party id and accepted origins come from `APP_URL` (`WEBAUTHN_RP_ID` and
  `WEBAUTHN_ALLOWED_ORIGINS` override it behind a proxy). A passkey is therefore bound to one
  console host; changing the host retires existing passkeys instead of accepting them elsewhere.
- A started ceremony is stored encrypted in the session and bound to its purpose, the account, the
  account's credential version, and a five-minute expiry, and it is consumed before validation
  runs, so a captured browser response cannot be replayed against the same challenge or completed
  from another session.
- Passkey sign-in passes exactly the same account gates as the password form — disabled,
  unverified, inactive, non-administrator and `force_sso` accounts are refused — and the refusal
  sentence is produced only after the assertion verifies, so the endpoint cannot be used to probe
  which accounts exist. Failures are limited to ten per source per minute. Every accepted console
  sign-in (password, second factor or passkey) runs one funnel that regenerates the session id,
  seeds the credential-version marker, stamps the login timestamps, writes the login-log row
  (`account` for password/TOTP, `passkey` for WebAuthn, client `webadmin`) and retires an
  auto-generated initial password.
- Registering, renaming and deleting a passkey is limited to the recent-sign-in window that already
  guards two-factor changes, is hidden for `force_sso` accounts, is capped at ten credentials per
  account, and resolves credentials through the account's own relation so one operator's passkey
  can never be proved against another's account.
- WebAuthn CBOR is decoded only during registration (signed-in operator) or assertion handling
  after `resolveCredential` matches a stored credential id; an unknown credential id is refused
  before any CBOR decoding. `spomky-labs/cbor-php` 3.5.2 fixes GHSA-g5f9-xc77-6mhq, where maps
  nested through their keys made decoding take seconds or exhaust memory.

## Sensitive Action Confirmation Boundary

- Creating or rotating API keys, changing roles and permissions, resetting another account's
  password, deleting accounts, changing single sign-on providers or role mappings, and granting
  address-book sharing require a fresh factor proof — password, authenticator code, recovery code
  or passkey — that is remembered for ten minutes.
- The marker is encrypted in the session and bound to the account and its credential version, not
  to the session id: a routine session-id rotation does not discard it, while a password reset
  invalidates it immediately. A fresh sign-in does not satisfy the gate on its own; the operator
  proves one factor again, which is the point of the step.
- Refusals are a redirect to the confirmation page for document requests and `423` with the
  confirmation URL in the body for scripted callers, which the live forms follow. Only a
  same-origin `/admin…` referrer is kept as the post-confirmation target.
- The confirmation page offers only the factors the account actually has (a federated identity is
  never shown a password field), throttles attempts per account and source address, and remains
  the fallback for accounts with neither a local password nor a second factor through the existing
  "sign out and sign in again" action.
- There is no route that resets another account's second factor (the console treats factors as
  account-owned), LDAP settings are environment-configured rather than console-written, and no
  share-link route exists, so address-book sharing is what that requirement maps to.

## Console Password Recovery Boundary

- Recovery by email is offered only when a delivering mail transport is configured. The `log`,
  `array` and `null` mailers count as none: the login page then hides the link and every recovery
  endpoint answers with the same refusal, so a development mailer cannot produce a "sent" page
  that is false.
- The request step answers one fixed sentence whether the address matches an account, a disabled
  account, a federated account or nothing at all, and shapes no validation error that would
  distinguish them. Requests are limited to five per source per fifteen minutes.
- The mailed link is a signed URL carrying the account id and a random token; only the token's
  SHA-256 hash is stored, keyed by mailbox, and one outstanding link per mailbox replaces the
  previous one. The signature makes editing the account id fail, the stored hash makes a
  hand-crafted token fail, and the row is deleted the moment it is spent, so a link is single-use.
  Links expire after thirty minutes.
- Disabled and LDAP/SSO accounts are never eligible. A reset replaces the password through the
  shared credential boundary, which bumps the credential version and revokes every session,
  bearer token, API key, deploy token and outstanding challenge for that account. A rejected or
  too-short password never spends the token. Submissions are limited to ten per account and source
  per five minutes.

## Authenticator Secret and Application-Key Boundary

- Authenticator seeds are encrypted before they are stored in `users.two_factor_secret`.
  Enrollment candidates are also encrypted and account/session/time-bound inside the
  database-backed session; setup and recovery responses are private/no-store and suppress
  referrer disclosure. A database or session disclosure without the application key therefore
  does not reveal a usable seed.
- The same key also encrypts address-book peer passwords/hashes and undelivered OIDC sign-in
  results (since v1.7.0), and OAuth provider client secrets, webhook secrets and strategy options
  (since 1.10.0-beta.6), so losing it also loses saved peer passwords, those integration secrets and
  the credentials stored in device policies.
- The SMTP password saved on the settings screen (`system_settings` key `smtp.password`) is
  encrypted with the same key and is never rendered back to a browser. Restoring a database
  without its key leaves it unreadable, and the mailer then runs without a password until one is
  entered again — the console asks rather than falling back to treating the ciphertext as the
  password.
- The runtime uses an explicit `APP_KEY` when configured; otherwise it generates and persists one
  at `storage/app/.appkey`. The database and that key are one backup unit. Restoring the database
  without the matching key makes existing authenticator secrets unreadable and keyed recovery
  codes unverifiable. Every API replica must use the same current and previous keys.
- Key rotation sets a new `APP_KEY` and retains the old key in the comma-separated
  `APP_PREVIOUS_KEYS` setting. Previous keys must remain until authenticator enrollments and
  recovery-code sets created under them have been replaced and old encrypted sessions have
  expired; one-way recovery-code digests cannot be bulk-rekeyed.
- Deploy the plaintext-to-encrypted authenticator migration in a maintenance window. Quiesce all
  old replicas, back up the database and key, run the migration on one upgraded instance, and
  start only upgraded replicas. A mixed-version rolling deployment is unsafe because an old
  replica can write plaintext after the upgraded code begins requiring ciphertext.
