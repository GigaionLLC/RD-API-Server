# Install page and public install links

Two surfaces hand a person everything needed to put RustDesk on a machine and point it at this
server. They render one shared partial (`resources/views/install/partials/guide.blade.php`) from
one service (`App\Services\InstallGuideService`), so they cannot drift apart.

| Surface | Who | URL |
|---|---|---|
| Install page | Any signed-in account (no console permission needed) | `/me/install` |
| Public install link | Anyone holding the address, usually with no account here | `/s/<token>` |

Administrators reach the same content from **Deploy & configure clients → Install & connect**
(*Installer page*) and from **Install links**.

## What the page shows

1. **The official client.** A link to the GitHub release of the RustDesk client version
   `docs/compatibility.md` verifies (currently in `App\Support\ClientCompatibility`), plus the
   releases index. This server never hosts, mirrors or proxies an installer: the client is
   RustDesk's to distribute.
2. **The exact steps.** The configuration string and the client's own menu path (desktop:
   *Settings → Network → ID/Relay Server*, where the paste button is *Import server config*;
   mobile: *Settings → ID/Relay Server* and the QR scanner in the Settings header), the QR code for
   mobile, and a one-line `rustdesk --config <string>` command for each desktop system. The command
   reuses `ClientConfigService::CLI_INVOCATIONS` and its POSIX/PowerShell quoting helpers, so a
   binary path or quoting change lands on this page too.
3. **What the four values mean**, one plain sentence each: ID server, relay server, public key,
   API server.

The operating system is detected from the user agent (Android before Linux, iPad before macOS) and
can be overridden by the `?os=windows|macos|linux|android|ios` tabs — a link, not JavaScript, so
the page is server-rendered and works with scripting off. The four connection values are derived
in `App\Support\ServerConnectionDefaults`, shared with the admin *Install & connect* generator, so
both hand out identical values (standard ports stripped, loopback placeholders dropped, the API
address falling back to the address the console is browsed on).

## Public install links

An administrator creates a link per audience: a label (never shown publicly), an expiry (1 hour to
30 days, or an exact day — bounded to a year), and optionally a maximum number of views. The
address is shown **once**, immediately after creation; only its **SHA-256 digest** is stored
(`install_share_links.token_hash`), the same arrangement the client and deploy tokens use. The
token is 32 bytes from the CSPRNG, rendered as 64 hex characters. A SHA-256 digest with no salt is
the right choice for a value with 256 bits of entropy: there is nothing to brute-force, and the
lookup has to be one indexed query.

The token is shown once, in the session flash. It is never written to a log, and a page load after
the redirect no longer carries it.

### Guards

- **Server-wide switch**, default **off** (`system_settings` key `install_share.enabled`, toggled
  on **Install links**). While it is off every link answers 404 and no new link can be created.
- **Per-IP rate limit** `throttle:install-share` — 30 requests per minute, bucketed by
  `LoginThrottle::ipBucket()` so an IPv6 caller is counted per `/64`. Over the limit the answer is a
  bare 429, which says nothing about the token.
- **One generic 404** for unknown, expired, revoked, exhausted and disabled. The page it renders
  (`install.unavailable`) names no reason, so an address cannot be used as an oracle for guessing
  tokens.
- **`no-store` and `noindex`** on both the content and the 404: `Cache-Control: no-store, private`,
  `Pragma: no-cache`, `Expires: 0`, `X-Robots-Tag: noindex, nofollow`, a `noindex` meta tag and
  `Referrer-Policy: no-referrer`.
- **The view ceiling is claimed atomically**: one conditional `UPDATE … SET views = views + 1`
  that re-checks expiry, revocation and the ceiling, so two readers cannot both claim the last
  allowed view and a burst cannot exceed the limit. The view and its audit row are written only
  after the claim succeeded.
- **No console data.** The public page carries the connection values and the client steps and
  nothing else: no usernames, no device or user lists, no counts, no links into the console, not
  even the link's label. `InstallShareLinkTest` asserts that against a device, an account and a
  label planted in the same database.

### Permissions

Reading the console list is `deploy.view`, like the rest of the deployment area. Creating,
revoking and flipping the server-wide switch need **`deploy.share`**, a permission of its own
(`AdminRole::PERMISSION_CATALOG`, group *Deploy*), rather than the existing `deploy.edit`:

- `deploy.edit` governs enrollment credentials — a deploy token enrolls **a device that then
  appears in the console and can be revoked there**. A share link publishes this deployment's
  connection details to an audience the console never sees, so it is a different risk, and an
  operator may want to grant enrollment to a team while publishing links themselves.
- A share link is **not resource-scoped**. There is no user, device or group whose boundary it
  belongs to, so `CheckPermission::UNRESTRICTED_MUTATIONS` admits only an unrestricted
  administrator (a full administrator or a global role) to those routes. A group- or self-scoped
  role that holds `deploy.share` can read the page and is told why it cannot create a link.

### Audit

Every create, revoke and view writes an `install_share_events` row: the event, the administrator
who did it (`user_id`), and the source address. A **view carries no user** — the visitor has no
account here by definition — so the address is the only thing an operator can ask about. Rows are
pruned by `php artisan audit:prune` on the same retention window as the other audit feeds.

## Related

- [Admin console — where things are](admin-navigation.md) — the menu entry and its labels.
- [Compatibility](compatibility.md) — the client version the download link points at.
- [Client option apply routes](modernization/18-client-option-apply-routes.md) — the full set of
  ways a client can be configured, of which this page is the human-facing one.
