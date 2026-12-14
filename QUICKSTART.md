# Quick Start

Self-host RD‑API‑Server (admin console + client API for the RustDesk client) in one command.

## Requirements

- **RustDesk client 1.4.9 or newer.** Older clients still connect and check in, but they are not
  supported: this server has no legacy endpoints for them (for example `GET /api/ab`). The device
  list badges and filters them, and the Setup guide step "Clients are 1.4.9 or newer" completes
  only when no device reports an older version. Set `RUSTDESK_MIN_CLIENT_VERSION` to raise the
  floor; leave it unset to follow the catalog default. Details: [docs/compatibility.md](docs/compatibility.md).
- **rustdesk-server 1.1.16** for `hbbs`/`hbbr` (1.1.15 or newer if you use the browser viewer).
- **MariaDB 11.8 / InnoDB** — the only supported database.
- Docker, or PHP 8.5 + Composer for a source install.

## 1. Set first-run secrets and run it

Create a `.env` file next to `docker-compose.yml`. Generate unique values with a password
manager; do not copy the angle-bracket placeholders literally.

```env
# Optional: omit ADMIN_PASS to have one generated and shown once at first boot.
ADMIN_PASS=<unique-admin-password-at-least-12-characters>
DB_PASSWORD=<unique-database-password-used-by-the-app-and-MariaDB>
DB_CONNECTION=mariadb
```

```bash
docker compose up -d
```

The bundled `docker-compose.yml` starts the app with **MariaDB/InnoDB**, the only supported
database. Application and database data persist in separate Docker volumes.

The current `.env.example` intentionally leaves `DB_HOST` commented. With no host override,
Laravel uses `127.0.0.1` for direct host-side commands while the bundled root/development Compose
files select their internal service name, `db`. If an older copied `.env` contains
`DB_HOST=127.0.0.1`, remove that line or change it to `DB_HOST=db` before starting Compose;
container loopback is the application container itself. Leave `DB_PORT=3306` for the bundled
database. For an external MariaDB server, set the conventional `DB_HOST` and `DB_PORT` values to
an endpoint reachable from inside the application container. This changes the app's destination
but does not remove the bundled `db` service or the app's dependency on it. For a truly
external-only deployment, maintain a custom Compose definition/override that removes or replaces
both the `db` service and the app's `depends_on` entry.

- **Admin console:** http://localhost:21114/admin
- **My account (self-service):** http://localhost:21114/me — for ordinary client accounts; administrators land in the console instead
- **Client API base:** http://localhost:21114/api
- **Initial login:** `admin` / the `ADMIN_PASS` you supplied, or the generated password shown in the container log.

`ADMIN_PASS` is optional. Leave it out and a strong password is generated on the first boot,
printed once in the container log and written to `storage/app/.initial-admin-password` until that
account first signs in. If you do set it, it is still refused when shorter than 12 characters,
known/default, a placeholder, repeated, or derived from `ADMIN_USER`.

## 2. Point it at your RustDesk servers

Set these once (e.g. in a `.env` file next to `docker-compose.yml`, or in your shell), then
`docker compose up -d`:

```env
RUSTDESK_ID_SERVER=your.server:21116
RUSTDESK_RELAY_SERVER=your.server:21117
RUSTDESK_API_SERVER=http://your.server:21114
RUSTDESK_PUBLIC_KEY=<contents of id_ed25519.pub>   # never id_ed25519
PORT=21114
```

In the RustDesk client, set **API Server** to your `RUSTDESK_API_SERVER` and log in.

### The setup guide in the console

**Setup guide** (Home, directly under Dashboard) lists what a new server needs in the order
it is needed, and says for each step whether this installation has already done it — read from
the database and the environment, never from a tick box, so it cannot drift from the server:

1. **Server connection details** — the ID server, public key and API address clients are given.
2. **Secure your admin account** — two-factor sign-in for the account that manages everything.
3. **Get clients onto this server** — at least one device has reported in.
4. **Clients are 1.4.9 or newer** — no device reports a client below the supported floor
   (set by `RUSTDESK_MIN_CLIENT_VERSION`). Done when no device reports an older version; a
   device on an older client keeps working, it is only flagged.
5. **Default device group** — where a new device lands, and what a strategy can target.
6. **Default strategy** — the settings every device without a more specific assignment receives.

Below those, the optional steps cover strategy assignments, users and groups, single sign-on,
shared address books, and the settings that only the device itself can apply. Every step links
to the page where it is done; the guide only reads state and never changes anything. Until the
required steps are complete, the dashboard carries a card with "N of M required steps done" and
a link back to the guide.

### Signing in without a password, and the extra step before risky changes

**Two-factor sign-in** (user menu → two-factor) can register **passkeys** next to the
authenticator app: *Add a passkey* asks the browser or the operating system for Face ID, Touch ID,
Windows Hello or a security key, and the registered key then appears in the list where it can be
renamed or removed (ten per account). With a passkey registered, the login page offers **Sign in
with a passkey** — no username or password — and the two-factor challenge offers **Use a passkey
instead** of typing a code. Passkeys are bound to the console's host name, so serving the console
under a new name means registering them again. Allowing it needs nothing beyond `APP_URL`; only a
proxy that publishes a different external host needs `WEBAUTHN_RP_ID` / `WEBAUTHN_ALLOWED_ORIGINS`.

Creating or rotating API keys, changing roles and permissions, resetting someone else's password,
deleting an account, changing single sign-on wiring and granting address-book sharing ask for one
factor again (password, authenticator/recovery code or passkey) and stay unlocked for ten minutes.
That is deliberate: an unattended session should not be able to mint a key or delete an operator.

**Forgot your password?** appears on the login page once a real mail transport is configured
(`MAIL_MAILER=smtp`, not `log` or `array`). It answers the same sentence for every address, mails a
link that works once for thirty minutes, and signs every session of that account out when the new
password is set. LDAP and single sign-on accounts recover at the directory or provider, not here.

### Rolling out configured clients and enrolling devices

**Install & connect** (Deploy & configure clients) turns this server's own values into a **config string**
(paste into *Settings → Network → ID/Relay server → Import Server Config*, or pass it to
`rustdesk --config <string>`), a mobile **QR** code, and a Windows **renamed-installer
filename**. The values live in the **file name only**: the client shows them under **About** and
uses them for the connection, but **Settings → Network stays empty** and nothing is stored until
the client is *installed* from that renamed file (installing writes the ID server, key and API
server; a relay server in the name is applied on install and by `--config`).

The renamed installer carries all four values — ID server, public key, relay server and API
server — encoded exactly like the config string (`rustdesk-licensed-<payload>.exe`), so it works
for a key that contains `/` and for an API server that is only reachable over https on port 443.
Keep the name exactly as generated: the client stops reading it at the first `--` it finds, so
editing the encoded part breaks it.

**Handing the steps to someone else.** The same content has two ready-made pages: `/me/install` for
any signed-in account (it detects the visitor's operating system, with tabs to override it), and
**Install links** (Deploy & configure clients) for people who have no account here. A link carries
a label, a deadline (1 hour to 30 days, or a date) and an optional view cap; its address is shown
once and only its SHA-256 digest is stored. Sharing is **off** until you turn it on there, and
every link responds with the same 404 once it expires, is revoked or runs out of views. See
[docs/install-links.md](docs/install-links.md).

**Devices do not appear under All devices or Waiting for approval?** That is the default enrollment
policy (§5): an unknown client is answered with `{}` from heartbeat and `ID_NOT_FOUND` from
sysinfo and **no row is created**, so it cannot show up in either list. *Waiting for approval* lists
devices an administrator set to *not approved*; it is not a queue that unknown clients land in.
Enroll devices with an install token (Deploy & configure clients → Install tokens), with the client's **API
Server** pointing at this server:

```powershell
# as administrator on the device, installed client
& "$env:ProgramFiles\RustDesk\rustdesk.exe" --deploy --token <deploy-token>                 # RustDesk 1.4.7+
& "$env:ProgramFiles\RustDesk\rustdesk.exe" --assign --token <deploy-token> --user_name alice
```

`--deploy` posts to `/api/devices/deploy`; `--assign` posts to `/api/devices/cli` and can set
owner (`--user_name`), `--strategy_name`, `--device_group_name`, `--address_book_name` and the
device identity at the same time. On Linux/macOS run the same flags as root with `sudo rustdesk`.
To trust first contact instead (only on a trusted network), set `RUSTDESK_REQUIRE_DEPLOYMENT=false`
and `RUSTDESK_AUTO_REGISTER=true` together.

Upgrades do not alter an existing administrator. If an earlier install used a default password,
reset it in **Users** or run `php artisan rustdesk:user admin --admin` inside the application
container. The command asks for the password twice without echoing it. For non-interactive
automation, pipe one password line to `--password-stdin`; passing a password as a positional
argument is deprecated because shells can expose it in history and process listings.

### Production HTTPS and reverse proxies

RustDesk **1.5.1+** clients warn their user when the resolved API server is plain `http://` and not
loopback, so front this server with TLS (the configuration below) instead of publishing port 21114
directly.

When 1Panel/OpenResty, Nginx Proxy Manager, Nginx, or another reverse proxy terminates TLS,
configure the public origin and the inbound trust boundary together:

```env
APP_URL=https://api.example.com
RUSTDESK_API_SERVER=https://api.example.com
TRUSTED_PROXIES=172.23.0.5
SESSION_SECURE_COOKIE=true
```

`TRUSTED_PROXIES` is the proxy address **as seen by the application container**, not the proxy's
public address. Prefer that exact address. If container addresses can change, use only the narrow
CIDR of an isolated network shared exclusively by the application and trusted proxies.

The bundled Compose files default an unset `TRUSTED_PROXIES` to `*` for convenience, and an
explicit `*` is supported. Wildcard mode trusts the forwarded client IP and HTTPS scheme supplied
by every immediate caller, so it is not recommended unless the application port is reachable only
by a sanitizing proxy. A direct caller could otherwise rotate its apparent IP to evade login
throttles or satisfy an API-key IP allowlist. Prefer an exact IP/CIDR, never substitute `/0` or a
broad shared private range, and prevent direct access to the application port.

Use one of these topologies instead of leaving the application port publicly reachable:

- Put a containerized proxy and the application on a dedicated internal Docker network, proxy to
  the service on port 80, and do not publish the application port. Trust the proxy's exact address
  or that exclusive network's narrow CIDR.
- For a proxy running directly on the same host, bind the application port to loopback, for
  example `127.0.0.1:21114:80`. With this repository's bundled `docker-compose.yml`, set
  `PORT=127.0.0.1:21114`; the Compose definition appends the container's `:80` target.
- For a proxy on another host, firewall the application port so only that proxy can connect.

#### 1Panel/OpenResty example

In 1Panel, open **Websites → your site → Configuration → Basic → Reverse proxy**. A proxy on the
same host can target `http://127.0.0.1:21114`; a proxy on another host can target a private backend
such as `http://api-backend.lan:21114`. Use **View source** on the enabled `/` rule and confirm it
overwrites the public host and scheme and supplies a trustworthy client address:

```nginx
proxy_set_header Host $host;
proxy_set_header X-Forwarded-Proto $scheme;
proxy_set_header X-Forwarded-For $remote_addr;
```

For a single public edge, overwriting `X-Forwarded-For` prevents a client-supplied chain from
becoming authoritative. A deployment with a trusted CDN in front of 1Panel must configure that
CDN's real-IP boundary separately. When 1Panel is on another host, bind port 21114 only to the
backend's private interface and add a host-firewall rule that permits the 1Panel source address
and rejects other callers. Compose port binding alone does not filter source addresses.

Do not trust a shared Docker bridge gateway or NAT address merely because it appears first in an
access log when untrusted containers or callers can also reach the backend through it. Move a
containerized application and proxy to an isolated direct network instead. A loopback-only
backend for a native host proxy deliberately makes the host itself the trusted boundary.

RD-API-Server accepts only sanitized `X-Forwarded-For` and `X-Forwarded-Proto` values from an
explicitly trusted peer. The edge must overwrite `Host` and `X-Forwarded-Proto` and construct a
trustworthy `X-Forwarded-For` chain. Forwarded host, port, and path-prefix headers are ignored to
prevent URL poisoning; a nonstandard public HTTPS port must be present in the sanitized `Host`
header. `APP_URL` alone does not make Laravel trust a forwarded HTTPS scheme. Missing or
mismatched trust produces HTTP redirects and asset references, browser mixed-content errors,
inaccurate client IPs, and cookies without request-derived `Secure` protection.

The runtime logs an explicit warning when `APP_URL` uses HTTPS but no valid proxy entry survives
configuration parsing. Pulling a newer image does not add missing deployment environment values;
update the Compose or orchestrator configuration and recreate the API container.

To identify the immediate peer, make one `/admin` request and correlate it with the application
access log. The first address on that exact request line is what the application container sees;
validate that it is proxy-specific before trusting it:

```bash
docker logs --tail 200 rustdesk-api 2>&1 \
  | grep -F '"GET /admin HTTP/' \
  | tail -1

docker inspect rustdesk-api --format '{{json .NetworkSettings.Networks}}'
docker inspect <proxy-container> --format '{{json .NetworkSettings.Networks}}'
docker network inspect <shared-network> \
  --format '{{range .IPAM.Config}}{{println .Subnet}}{{end}}'
```

After setting the exact address or isolated-network CIDR, recreate the application container so
its startup cache contains the new values:

```bash
docker compose up -d --force-recreate <api-service>

docker compose exec <api-service> php artisan config:show app.url
docker compose exec <api-service> php artisan config:show trustedproxy.proxies
docker compose exec <api-service> php artisan config:show session.secure
```

Inspect only these non-secret keys; a broad configuration dump can expose `APP_KEY` and other
credentials. Then run the repository's fail-closed smoke check against the complete public
edge-to-application path:

```bash
scripts/check-https-proxy.sh https://api.example.com
```

The check fails on an absent/wrong HTTPS redirect, any insecure stylesheet or script URL,
missing or non-`Secure` login cookies, a TLS/DNS/request error, or an unreachable theme asset.

## 3. Email (optional)

For 2FA email codes, invitations, and alarm notifications, add SMTP:

```env
MAIL_MAILER=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_USERNAME=apikey
MAIL_PASSWORD=secret
MAIL_FROM_ADDRESS=no-reply@example.com
```

SMTP can also be set in the console under **System → Settings → E-mail**; those values are stored
in the database and fill only the fields the environment leaves unset, so an environment variable
above always wins. The console keeps the password encrypted with `APP_KEY` and never shows it
again, which makes the key and the database one backup unit.

## 4. Database support and upgrades

MariaDB with InnoDB is required. SQLite, Oracle MySQL, PostgreSQL, and SQL Server are not
supported runtime or test targets. The application deliberately rejects any other configured
driver before it runs migrations.

TCP connections use `DB_HOST` and `DB_PORT`. Advanced runtime deployments may instead set
`DB_SOCKET` to a Unix socket mounted into the application container, set `DB_CONNECT_TIMEOUT` to
an integer from 1 to 10 seconds, or set `MYSQL_ATTR_SSL_CA` to a readable, mounted CA certificate.
The bundled `db` service uses TCP and needs none of those advanced overrides.

`DB_URL` is intentionally rejected, even when it names MariaDB. Before upgrading a URL-only
deployment, expand it into `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, and `DB_PASSWORD`,
verify those discrete values against the old release, and then unset `DB_URL`. Keep credentials in
the deployment's secret store rather than logging the URL while converting it.

If an existing MariaDB deployment has `DB_CONNECTION=mysql` in its `.env` or Compose override,
first back it up and run both read-only checks below while connected to the application database:

```sql
SELECT VERSION() AS server_version,
       @@default_storage_engine AS default_storage_engine;
```

`server_version` must contain `MariaDB` and `default_storage_engine` must be `InnoDB`. Then verify
that every existing base table also uses InnoDB:

```sql
SELECT TABLE_NAME, ENGINE
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_TYPE = 'BASE TABLE'
  AND COALESCE(UPPER(ENGINE), '') <> 'INNODB';
```

No rows from the table query, together with the required server identity and default engine, means
the supported boundary is satisfied. You may then change the value to `DB_CONNECTION=mariadb`;
this selects Laravel's MariaDB connection without moving or rewriting the existing InnoDB data.
If any check fails or the table query returns MyISAM, Aria, or another engine, do not upgrade yet:
keep the backup and have a MariaDB DBA review, convert, and validate the deployment first.

An installation still using SQLite must be moved to MariaDB on the last SQLite-compatible
release before this release is started. There is no automated converter in this project. Back
up the database, storage, and application key first, then follow the
**[manual SQLite-to-MariaDB migration boundary](docs/sqlite-to-mariadb.md)**. Otherwise, remain
on the last compatible release.

### Back up the application key with the database

OAuth/OIDC provider client secrets, webhook signing secrets, authenticator seeds, address-book
peer passwords and pending OIDC sign-in results are encrypted in the database with the
application key (`APP_KEY`, or the generated `storage/app/.appkey`). The key and the database are
one backup unit: a database restored without its key loses those secrets, and they must be
re-entered. Upgrading to 1.10.0-beta.6 encrypts existing OAuth client secrets and webhook
secrets in place (the migration is idempotent and reversible while the same key is present), so
back up both before upgrading.

The same upgrade changes the audit retention default from "keep forever" to 180 days. To keep
the old behaviour, set `RUSTDESK_AUDIT_RETENTION_DAYS=0` before the first scheduler run.

## 5. Optional settings

```env
# Cap peers per address book (0 = unlimited). Advertised to clients + enforced server-side.
RUSTDESK_AB_MAX_PEERS=0

# Prometheus metrics at GET /metrics. Empty = endpoint disabled (404).
# When set, scrapers must send `Authorization: Bearer <token>`.
RUSTDESK_METRICS_TOKEN=

# Reject unknown devices until they enroll with a deployment token or are approved.
RUSTDESK_REQUIRE_DEPLOYMENT=true
RUSTDESK_AUTO_REGISTER=false

# Retention in days (0 = keep forever), pruned daily by the scheduler (`audit:prune`).
# Audit = connection / file / sign-in logs, alarms, SSO role-sync log. A connection whose
# session is still open is never deleted.
RUSTDESK_AUDIT_RETENTION_DAYS=180
RUSTDESK_CONSOLE_AUDIT_RETENTION_DAYS=365
RUSTDESK_MAIL_LOG_RETENTION_DAYS=90

# Days after expiry before dead records are deleted (`rd:prune-expired`, daily): expired or
# revoked client tokens, used/expired verification codes, expired share links, expired deploy
# tokens that were never used (used ones wait for the audit window), stale OIDC sign-in states.
RUSTDESK_EXPIRED_RECORD_GRACE_DAYS=7
```

Both prune commands need the scheduler cron (`* * * * * php artisan schedule:run`); they can
also be run by hand: `php artisan audit:prune [--days=N]`, `php artisan rd:prune-expired [--grace=N]`.

**Watching it.** `GET /healthz` answers `200`/`503` for a load balancer and needs no token. The
metrics endpoint needs the cron entry below even when nothing else does: `metrics:snapshot` runs
every minute and is what moves most gauges — including
`rustdesk_scheduler_last_run_timestamp_seconds`, so a missing cron shows up as an alert instead of
looking like a quiet fleet. Ready-made Prometheus rules, a Grafana dashboard and a compose example
live in **[deploy/monitoring/](deploy/monitoring/README.md)**; the metric reference is
**[docs/monitoring/metrics.md](docs/monitoring/metrics.md)**. The console's devices, dashboard and
sessions pages poll their own JSON every 15 seconds (paused while the tab is hidden), and
**System → Server logs** tails the application log with a level filter, a download, and
credential masking.

```cron
* * * * * cd /app && php artisan schedule:run >> /dev/null 2>&1
```

These are the secure defaults. Existing approved devices continue reporting normally, while an
unknown stock client receives `{}` from heartbeat and `ID_NOT_FOUND` from sysinfo until it is
deployed or approved. Legacy first-seen enrollment can be restored only by setting
`RUSTDESK_REQUIRE_DEPLOYMENT=false` and `RUSTDESK_AUTO_REGISTER=true` together. That mode trusts
the first caller for an ID, so use it only on a trusted network; per-IP/global registration rates
and a total-device quota remain enabled and are configurable through `.env.example`.

Session-recording uploads are deliberately off by default because the stock RustDesk uploader
does not send an account token. To accept stock clients, enable the route and allow only the
literal device source addresses or trusted network CIDRs that should upload:

```env
RUSTDESK_RECORDING_UPLOAD_ENABLED=true
RUSTDESK_RECORDING_UPLOAD_ALLOWED_IPS=192.0.2.0/24,2001:db8:1234::/48
```

Never use an all-address CIDR on an Internet-facing API. Behind a reverse proxy, set
`TRUSTED_PROXIES` to that proxy's exact address/CIDR so source binding and rate limits see the
real client address. A trusted proxy or custom client can instead send a random 32+ character
`RUSTDESK_RECORDING_UPLOAD_TOKEN` through `Authorization: Bearer` or
`X-Recording-Token`; a proxy must strip any inbound copy before injecting that header. Default
limits are 8 MiB per chunk, 2 GiB per file, 10 GiB total, 5,000 files, four active uploads per
source, and 600 requests per source/minute; each has a matching setting in `.env.example`.

**If you are locked out.** The first administrator account is the break-glass account: no directory
or SSO provider can demote, disable, or lock it out. Recover it from a shell on the host:

```bash
docker compose exec rustdesk-api php artisan rustdesk:admin:reset admin --generate
```

Add `--clear-2fa` if the second factor is lost and the recovery codes are spent, `--clear-force-sso`
if the account was restricted to SSO sign-in, and `--unlink-federated-identities` if it was linked
to a directory or identity provider. Each is off by default, and the command prints exactly what it
removed. `php artisan rustdesk:admin:protect --show` says which account currently holds the
designation.

**A self-hosted OIDC provider on a private network** (Authentik, Keycloak, Authelia, Zitadel on
a LAN, VPN, Docker network, or Kubernetes cluster) needs its address trusted explicitly.
Otherwise SSO stops with *"Could not start SSO"* and the log records `OIDC discovery failed`
with the reason `OIDC host resolves to a non-public network`, even though the issuer, client ID,
secret, redirect URI, and PKCE settings are all correct. Trust the narrowest range that covers
the provider:

```env
RUSTDESK_OIDC_ALLOWED_NETWORKS=10.169.169.253/32
```

Use `/32` (or `/128`) for a single host wherever possible; `RUSTDESK_OIDC_ALLOW_PRIVATE_NETWORKS=true`
is available as a shorthand for all RFC 1918 ranges plus `fd00::/8`, but it trusts every host on
those networks. Treat the value as the list of hosts you are willing to have your OIDC client
secret sent to: the token endpoint comes from the provider's own discovery document. Private
addresses are accepted only for the issuer's own host, and cloud metadata, loopback, and
link-local addresses stay blocked no matter what you configure. The provider still needs HTTPS
on port 443 and a certificate valid for its issuer hostname — install an internal CA into the
container trust store rather than disabling verification. If SSO still fails, the reason is in
the application log; unusable allowlist entries are named there and at container startup.

The provider's hostname is resolved through DNS first and the container's `/etc/hosts` second,
so Compose `extra_hosts` and Kubernetes `hostAliases` entries work — but only for IPv4. An
identity provider published solely at an IPv6 address needs a real `AAAA` record.

**Granting console roles from a directory or SSO group.** Under **Sign-in & identity → SSO role
mapping** you can declare that membership of an identity-provider group grants a console role.
Roles are reconciled at every sign-in: joining the group grants the role, leaving it revokes the
role. Hand-assigned roles are never touched.

For FreeIPA or another LDAP directory, use the group's full distinguished name; whitespace around
the `,` and `=` separators is ignored, so a DN pasted from a directory browser matches one typed by
hand. For OIDC, first set the provider's **groups claim** (usually `groups`) on the OAuth providers
screen — most identity providers emit nothing until you add a mapper for it:

| Provider | Claim | What you must configure |
|---|---|---|
| Keycloak | `groups` | Add a Group Membership mapper and tick **Add to userinfo** |
| Authentik | `groups` | Add the `groups` scope mapping to the provider |
| Authelia | `groups` | Request the `groups` scope |
| Zitadel | `urn:zitadel:iam:org:project:roles` | Enable **Assert Roles on Authentication** |

Two limits are worth knowing before you plan around this. **Entra ID and Google are not
supported**: Entra emits groups only in the ID token and Google has no groups claim at all, while
this server reads groups from the userinfo response only. And **Active Directory nested groups are
not expanded** — FreeIPA reports indirect membership so it works as expected, but AD reports only
direct membership.

A mapping never grants the legacy full-administrator flag, and accounts that already hold it are
skipped entirely, so a local administrator is always the way back in if your provider breaks. A
`global` role grants every permission, so mapping a group to one additionally requires
`SSO_ROLE_MAPPING_ALLOW_GLOBAL=true` on the server. If a mapping seems not to apply, the SSO role
mappings screen lists recent sign-in reconciliations and the reason each one did or did not change
anything.

**Webhooks** (Slack / Telegram / Discord / ntfy / generic) are configured in the console under
**Webhooks** — no env needed. Leave the type on **Detect from URL** and paste the destination, or
pick a format explicitly for a self-hosted or compatible endpoint (say, a private ntfy server):
`https://ntfy.example.com/ops` is recognised by the `ntfy` host label, a Discord channel webhook by
its `discord.com` host, and an unrelated endpoint stays generic unless you say otherwise.
Failed deliveries retry automatically if the scheduler cron is running; add it to
keep retries flowing:

```bash
* * * * * docker compose exec -T rustdesk-api php artisan schedule:run >> /dev/null 2>&1
```

## Common commands

```bash
docker compose logs -f rustdesk-api      # view logs
docker compose exec rustdesk-api php artisan rustdesk:user alice --admin   # securely prompts twice
docker compose down                      # stop (data is kept in the volume)
docker compose pull && docker compose up -d   # update

# Readiness probe: 200 {"status":"ok"} only when MariaDB answers, otherwise 503. Leaks no detail,
# starts no session, and is what the image's own HEALTHCHECK calls.
curl -fsS http://localhost:21114/healthz
docker inspect --format '{{.State.Health.Status}}' rustdesk-api
```

---
Developers: see **[docs/DEVELOPMENT.md](docs/DEVELOPMENT.md)** for the build/test/lint workflow,
plus [AGENT.md](AGENT.md) and [docs/modernization/](docs/modernization/).
