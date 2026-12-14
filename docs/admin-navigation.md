# Admin console — where things are

The sidebar is organised by **task**, not by RustDesk's own vocabulary. Every group is a
collapsible section; the group holding the page you are on opens by itself, the others remember
what you chose. The **Find a page** box at the top filters the menu by page name *and* by the
term a page used to be called, so "strategies" still finds **Device policies**.

The menu is defined once, in [`app/Support/AdminMenu.php`](../app/Support/AdminMenu.php): labels,
RustDesk terms, routes, active-route patterns and the permission each page requires. The sidebar,
the page breadcrumbs and the setup guide's "Open …" buttons all read from it, so a rename cannot
leave one of them behind. Adding a page means adding one item there — a route without an item is
not reachable from the menu, and an item whose permission differs from its route's
`permission:` middleware fails `AdminSidebarTest`.

| Where | RustDesk / earlier term | What it does |
|---|---|---|
| **Home → Dashboard** | Overview | Counts, a 24-hour session trend, a 14-day connection chart, recent devices, and the setup-progress card. |
| **Home → Setup guide** | — | The order a deployment is configured in; each step links to the page where it is done and reads its state from the server. |
| **Devices → All devices** | Devices | Searchable inventory with owner, group, policy, OS, version and online state; bulk assignment, bulk disconnect, and bulk delete (typed confirmation). |
| **Devices → Waiting for approval** | Pending devices | Devices that registered through the deployment workflow and need approve/reject. |
| **Devices → Device groups** | — | The groups policies target, and the default group new devices land in. |
| **Devices → Active sessions** | Live sessions | Currently connected devices, with force-disconnect. |
| **Devices → Connect in browser** | Remote control | Launch a browser remote-desktop session against a peer ID. |
| **Deploy & configure clients → Install & connect** | Client config | Server-config string, mobile QR, per-OS `--config` command, renamed-installer filename. |
| **Deploy & configure clients → Client settings builder** | Available options | Client settings the server cannot push, turned into commands and file edits. |
| **Deploy & configure clients → Device policies** | Strategies | Client options pushed over heartbeat (General / Security / Network), with device/user/group assignment. |
| **Deploy & configure clients → Install tokens** | Deploy tokens | Enrollment credentials a client presents to register. |
| **Deploy & configure clients → Install links** | — | Public `/s/<token>` install links for people without an account: label, expiry, view cap, revoke, and the server-wide on/off switch. |
| **People → Users** | — | User identities, account state, admin access, group membership. |
| **People → Users** | — | User identities, account state, admin access, group membership — and, on one account, its console sessions, client tokens, second factor and linked identities. |
| **People → User groups** | — | Groups used for shared access, policy assignment and delegated administration. |
| **People → Connection rules** | Access rules | Ordered allow/deny rules per user or group, the default action, and the "can user X reach device Y?" tester; control roles live here too. |
| **People → Shared address books** | Address books | Personal and shared peer lists with tags and collaborators. |
| **People → Admin roles** | — | Global, individual and group-scoped console permissions. |
| **Sign-in & identity → Single sign-on** | OAuth providers | OAuth/OIDC providers, client credentials, automatic registration. |
| **Sign-in & identity → LDAP / Active Directory** | — | Directory authentication settings and a live connection test. |
| **Sign-in & identity → SSO role mapping** | SSO role mappings | Grants a console role from a directory/IdP group claim. |
| **Activity & audit → Connection history** | Connections | Connection start/close with auth method and controller attribution; CSV export. |
| **Activity & audit → File transfers** | — | Files and directories moved during sessions; CSV export. |
| **Activity & audit → Sign-in history** | Login activity | Sign-ins by user, client, device, platform and source address; CSV export. |
| **Activity & audit → Admin actions** | Console operations | Every administrative request: user, route, method, path, source address. |
| **Activity & audit → Alerts** | Alarms | Security and operational alerts reported by devices. |
| **Activity & audit → Session recordings** | Recordings | Find, stream/download and delete recorded sessions. |
| **Integrations → API keys** | — | Scoped keys for the admin REST API (`/api/v1`). |
| **Integrations → Webhooks** | — | Event delivery to Slack, Telegram, Discord, ntfy or a generic HMAC-signed endpoint; the format is detected from the URL and can be overridden. |
| **System → Settings** | — | Tabbed server configuration: General (connection values), E-mail (SMTP), Security, Data retention, Advanced (raw key/value grid). |
| **System → Support report** | — | One paste-able bundle: version, environment, config, diagnostics, recent log. |
| **System → Server logs** | Application log | The tail of the application log, redacted, with a level filter and a download. |
| **System → Diagnostics** | Remote diagnostics | Whether the browser remote desktop can run here, and what to change if not. |

Two things are intentionally *not* on the menu: two-factor sign-in and passkeys (they belong to
the account, in the user menu) and the create/edit screens for a record (they are reached from the
row they belong to — the list item stays highlighted while you are on them).

## Settings screen

**System → Settings** is tabbed (General · E-mail · Security · Data retention · Advanced) and each
value carries one plain sentence saying what it does. Most values are read-only, because they are
read from the environment once at boot: a read-only row shows a **Set by environment (`VAR_NAME`)**
badge, **Default (`VAR_NAME`)** when the operator has not set it, or **Configured (`VAR_NAME`)**
when the value differs from the built-in default but the variable is not visible to the running
process (a cached configuration and a container environment do that). Change those in the
environment and restart; the console cannot override them.

The one editable section is **E-mail**: SMTP host, port, username, password, sender and encryption
are stored in the `system_settings` table and apply only where an environment variable is unset, so
a value pinned in the environment can never be silently replaced from the browser. The password is
stored encrypted with the application key, is never rendered back, and an empty field keeps the
saved one unless *Remove the saved password* is ticked.

Edits do not save one field at a time: a sticky bar appears with **N unsaved changes**, **Discard**
and **Save**, and the bar saves every changed field across all tabs in one go. The top of the
General tab shows the effective RustDesk connection values (ID server, relay, API server, and
whether a public key is set) with their source, because those must agree with the RustDesk servers
themselves.

**Advanced** holds the raw key/value grid that used to be the whole page. A key there has no effect
unless some code reads it.
The per-device install page (`/me/install`) is not a console page at all: any signed-in account can
open it, and it shows exactly what a public install link shows. Both are reached from
**Install & connect** and **Install links** — see [Install page and public install links](install-links.md).

Routes, URLs, permission strings and database values did not change in this rename. Only what the
console *calls* a page did.

## Page text

Every page opens with one sentence saying plainly what the page shows, not what the module is
called: **All devices** reads "Every RustDesk client that has reported to this server, with its
owner, policy and when it was last seen." The menu label and the term a page used to be called come
from [`AdminMenu`](../app/Support/AdminMenu.php); the sentence below it belongs to the page.

One term is used throughout: **device policy**. "Strategy" appears once, in the glossary sentence
that explains the rename, because it is the word RustDesk's own client and documentation use. The
six terms an operator has to know to configure a deployment — ID server, relay server, public key,
API server, device policy, address book — are one sentence each in
[`App\Support\RustDeskTerms`](../app/Support/RustDeskTerms.php) and rendered as a glossary card at
the bottom of **Install & connect** and the **Setup guide**, so a page cannot drift from the term it
is explaining.

Empty states differ by cause and say how to fill them. A list with no rows at all explains where
rows come from ("Devices appear here after a RustDesk client configured with this server's ID server
and API address logs in or sends its first heartbeat") and links to the two pages that get one
there; a list filtered down to nothing says so and offers **Reset filters** instead.

## Confirmations

A delete dialog names the object in its title and its body, and lists the side effects the handler
actually performs — deleting a device group ungroups its devices, deleting a user leaves their
devices unassigned and revokes their tokens, deleting a device policy releases its devices onto the
inherited one. Those sentences are pinned by
[`AdminDeleteCascadeTest`](../tests/Feature/AdminDeleteCascadeTest.php), because the columns that
hold them have no foreign key and the cleanup is the controller's job.

Irreversible actions — deleting a user, a device policy or a device group, bulk deletion, revoking
every key — additionally require typing the object's name (or `DELETE`) before the accept button
unlocks. The prompt, the effects list and the word to type all come from the same shared dialog in
[`public/assets/js/app.js`](../public/assets/js/app.js), driven by `data-confirm`,
`data-confirm-title`, `data-confirm-action`, `data-confirm-effects` and `data-confirm-require` on the
submitting control.

## Self-service area — `/me`

An account without a console role does not sign in to nothing: the same **Sign in** page sends it
to `/me`, which reuses the console shell (sidebar, navbar, theme, toasts) with a smaller menu. The
menu is likewise data — [`app/Support/MeMenu.php`](../app/Support/MeMenu.php) — so a renamed route
cannot leave the sidebar pointing at nothing, and an item whose route is not registered is dropped
(this is how **Install the client** joins the menu only when that page ships).

| Page | What it does |
|---|---|
| **Profile & security** (`/me`) | Username, display name, email and role; change the account's own password (current password required; every other session, client token and API key issued from the old password is invalidated); a pointer to the two-factor screen; the linked LDAP/SSO identities. A federated account is shown why it has no local password. |
| **Sessions & sign-ins** (`/me/sessions`) | The account's browser sessions (database session driver only) and its active RustDesk client tokens — device name, platform, peer ID, last address, last used, expiry — each revocable, plus "sign out other sessions" and "revoke all". Revoking a client token signs that client out on its next request. |
| **My devices** (`/me/devices`) | Devices the account owns: online state, last seen, OS, version, copyable RustDesk ID, and the alias. Owner, group, policy and approval stay console-only. |
| **My address books** (`/me/address-books`) | The personal book plus shared books the account collaborates on, with the collaborator rule shown (read only vs read/write). Peers and tags can be added, edited and removed where the rule allows; the rows are the ones the RustDesk client syncs. |
| **Install the client** (`/me/install`) | The download link for the verified client version, the config string with the client's own menu path, the QR and per-OS `rustdesk --config` commands. Console data never appears on it; see [Install page and public install links](install-links.md). |

Every query on those pages is scoped to the signed-in account, so a client account reaches its own
records and nothing else; a console permission is never consulted there.
