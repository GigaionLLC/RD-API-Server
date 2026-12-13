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
| **Devices → All devices** | Devices | Searchable inventory with owner, group, policy, OS, version and online state; bulk assignment. |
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
| **People → User groups** | — | Groups used for shared access, policy assignment and delegated administration. |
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
| **Integrations → Webhooks** | — | Event delivery to Slack, Telegram or a generic HMAC-signed endpoint. |
| **System → Settings** | — | Server key-value configuration and outbound email. |
| **System → Support report** | — | One paste-able bundle: version, environment, config, diagnostics, recent log. |
| **System → Diagnostics** | Remote diagnostics | Whether the browser remote desktop can run here, and what to change if not. |

Two things are intentionally *not* on the menu: two-factor sign-in (it belongs to the account, in
the user menu) and the create/edit screens for a record (they are reached from the row they
belong to — the list item stays highlighted while you are on them).

The per-device install page (`/me/install`) is not a console page at all: any signed-in account can
open it, and it shows exactly what a public install link shows. Both are reached from
**Install & connect** and **Install links** — see [Install page and public install links](install-links.md).

Routes, URLs, permission strings and database values did not change in this rename. Only what the
console *calls* a page did.
