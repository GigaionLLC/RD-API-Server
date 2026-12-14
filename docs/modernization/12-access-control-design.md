# 12 · Access Control & Roles — Design Note

Design for phase 4 batch 3. Pulls the three distinct Pro concepts (catalog [03](03-pro-feature-catalog.md)
§3–§6) into a concrete plan against our schema. Implement in the order below; each layer is
independently shippable.

## The three concepts (don't conflate them)

| Concept | Question it answers | Pro ref | Enforced where |
|---------|--------------------|---------|----------------|
| **Access Control** | *Who may connect to which device?* | §3 | Server: which devices a user sees as "accessible" |
| **Control Role** | *Once connected, what may the controller do?* (12 in‑session perms) | §5 | Pushed to the controlled client via the Strategy/option channel |
| **Admin Role** | *What may this account manage in the console?* | §4 | Server: admin authz checks |

We already have the substrate: `users`, `groups` (user groups), `device_groups`, `devices`
(with `user_id`, `device_group_id`, `strategy_id`), and the **Strategy push** pipeline
([StrategyService](../../app/Services/StrategyService.php)) that Control Roles ride on.

---

## Layer 1 — Access Control (highest value)

**Model (Pro semantics):** a device is assignable to one user and/or one device group.
Access is **cumulative** — granted if *either* the user‑group rules OR the device‑group rules
allow it. Disabled user or disabled device ⇒ denied.

**New tables:**
```
user_group_access   { id, group_id, can_access_group_id, created_at }   // directional: group_id may access can_access_group_id
device_group_access { id, group_id, device_group_id, created_at }       // user group -> device group grant
```
Plus existing assignments: `devices.user_id` (owner), `devices.device_group_id`.

**Resolution — `AccessService::accessibleDeviceIds(User $u): array`:**
1. Devices owned by `$u` (`devices.user_id = $u->id`).
2. Devices owned by users in groups that `$u`'s group `can_access` (via `user_group_access`).
3. Devices in any `device_group` that `$u`'s group is granted (via `device_group_access`).
4. Union, minus disabled devices; empty/disabled user ⇒ `[]`.

**Wire‑in:** the client `/api/peers`, `/api/device-group/accessible`, and the address‑book
"accessible devices" queries filter by this set. Admin UI: on the Groups page add
"Can access" (user→user group) and "Can access device groups" editors.

**Status:** today only `is_admin` + flat groups exist — this is greenfield. Requires client
≥ 1.3.8 for device‑group access to take effect (server returns the right set regardless).

---

## Layer 2 — Control Role (in‑session permissions)

**Model:** one Control Role per user; 12 tri‑state perms (Use‑Client / Enable / Disable),
Disable wins. Maps **directly** onto the client option keys catalogued in
[10-client-config-keys.md](10-client-config-keys.md): `enable-keyboard`, `enable-clipboard`,
`enable-file-transfer`, `enable-audio`, `enable-remote-restart`, `enable-recording`,
`enable-camera`, `enable-terminal`, `enable-tunnel`, `enable-remote-printer`,
`block-input`/`allow-remote-config-modification`, etc.

**Implementation:** this is **a thin layer over Strategy push** — no new transport. Options:
- Simplest: a Control Role *is* a Strategy whose `options` are restricted to the 12 perm keys,
  assigned per user. Reuse `strategies` + `strategy_assignments` + `StrategyService` as‑is.
- Cleaner UX: a dedicated `control_roles` table (`name`, `perms json`) + `users.control_role_id`,
  and have `StrategyService::resolveForDevice` **merge** the controlling user's control‑role
  perms into the pushed `config_options` (control‑role perms take priority).

Recommend the dedicated table for clarity, merged at resolve time. Needs controlled client
≥ 1.4.5. Built‑ins: *Default* (logged‑in) and *Not Logged* (anonymous connections).

**Caveat (from [11](11-client-feature-opportunities.md)):** heartbeat‑pushed options land in
the user‑overridable layer — they're *policy*, not hard‑locked. Truly unchangeable perms need
a custom‑client build. The UI should label this distinction.

---

## Layer 3 — Admin Role (scoped console management)

**Model:** replace the single `users.is_admin` boolean with a role/permission layer. A user
may hold several admin roles (union of perms). Role types: **Global**, **Individual**
(own devices/logs only), **Group‑Scoped** (selected user/device groups).

**New tables:**
```
admin_roles            { id, name, type, scope json, perms json }
admin_role_user        { admin_role_id, user_id }
```
`perms` is a set of capability flags (Users.View/Edit, Devices.View/Edit/Assign,
Strategies.View/Edit, AuditLogs.View/Edit, OAuth.Edit, …) per catalog §4.

**Wire‑in:** introduce `Gate`/policy checks; replace the `admin` middleware
([EnsureAdmin](../../app/Http/Middleware/EnsureAdmin.php)) with a permission‑aware check.
Keep `is_admin = true` ⇒ Global role for backward compatibility (no migration pain).

**Effort:** largest of the three; do last. Most installs are fine with `is_admin` until they
need delegation.

---

## Recommended order & sizing
1. **Access Control (Layer 1)** — ★★★ value, M effort. Greenfield tables + one service + query wire‑in + Groups UI.
2. **Control Role (Layer 2)** — ★★ value, M effort. Reuses Strategy push; mostly UI + a resolve‑time merge.
3. **Admin Role (Layer 3)** — ★★ value, L effort. Authz refactor; backward‑compatible via `is_admin`⇒Global.

All three are additive and default‑open (current single‑admin behavior preserved until an
admin opts in), so they won't regress the existing tests or the simple `docker compose up`
experience.

## Implementation status & a finding on Layer 2

- **Layer 1 (Access Control) — DONE** (2026‑06‑21). `user_group_access` + `device_group_access`
  + `AccessService` + the `/api/users`, `/api/peers`, `/api/device-group/accessible` endpoints,
  with admin "can access" editors. Verified.
- **Layer 2 (Control Role) — finding: largely redundant in the OSS context.** The 12 in‑session
  permission keys (`enable-keyboard`, `enable-file-transfer`, `enable-recording`, …) are already
  **strategy‑pushable** via the existing Strategy editor + `StrategyService` (they're ordinary
  `config_options`). So *device‑level* in‑session policy is already achievable today. The Pro
  distinction is **per‑controller** enforcement (the controlled device applies the *controlling*
  user's role), which is delivered through Pro `hbbs`'s connection‑permission protocol — not
  available in the open‑source rendezvous server and not reachable from the API heartbeat (which
  is keyed by the controlled device, with no knowledge of who is connecting). **Recommendation:**
  don't build a separate Control‑Role transport; instead ship a thin "Control Role" *preset* UX
  on top of Strategy (a strategy whose editor is scoped to the 12 perm keys) if/when desired.
- **Layer 3 (Admin Role) — DONE and hardened.** Full administrators retain unconditional
  access through `is_admin`; delegated administrators receive explicit view/edit permissions.
  API-key management has its own `api_keys.view` / `api_keys.edit` permissions, delegated key
  managers can only manage their own keys, and a key cannot exceed or outlive its owner's
  current resource permissions. Because no safe role hierarchy exists yet, only a full
  administrator may create or mutate admin roles, assign roles, promote accounts, or modify
  other privileged accounts. OAuth/OIDC provider mutation is also full-admin-only because it
  replaces an authentication trust root; delegated `oauth.view` remains redacted and read-only.
  A linked provider's issuer/type/client cannot be changed in place, and deleting a provider
  removes its external-identity links before its key can be reused. Delegated `roles.view`
  remains read-only. The `/api/v1` user
  write surface manages ordinary accounts only and cannot set `is_admin` or take over a full
  or delegated administrator. Alarm and recording permissions are likewise split into
  `.view` and `.edit`: view access keeps listing/filtering and recording downloads read-only,
  while deletion requires the corresponding edit permission. Existing delegated roles are
  not automatically granted this new destructive capability; legacy `is_admin` and global
  roles retain full access.
- **Layer 3 membership may be federated.** A role assignment now carries provenance: `manual`
  when a human assigned it, or `idp:<kind>:<provider>` when an identity-provider group mapping
  did. A sign-in reconciles only the grants its own provider owns, which is what lets
  authoritative revocation and hand-assigned roles coexist without either destroying the other.
  Federation never reaches Layer 3's escape hatch: a mapping cannot write `is_admin`, and an
  account holding `is_admin` is skipped by synchronization entirely, so the unconditional-access
  path documented above remains outside every external system's reach. A `global` role is the
  one target that would be equivalent to full authority, and conferring it from a group claim
  requires a host-level opt-in rather than a console session. Authoring a mapping is
  full-administrator-only for the same reason role mutation is: an editor could otherwise point
  a mapping at a role more privileged than their own and sign in through the provider.
- **Shared address books — fail closed when sharing is paused.** Owners retain full access and
  collaborator rows remain available for a later re-enable, but non-owner read/write grants are
  dormant while `is_shared` is false. Disabled books are omitted from shared-profile discovery,
  and direct GUID requests cannot use a retained collaborator row to bypass that state.
- **Per-account security actions are delegated, but never against privilege.** Ending an
  account's console sessions, revoking its client tokens, resetting its two-factor enrollment,
  and unlinking an LDAP/SSO identity all live on the user edit page and require `users.edit`
  plus that account being inside the actor's scope. The same full-administrator rule as the rest
  of the user surface applies: a delegated user manager cannot perform them against a full or
  delegated administrator. Two deliberate asymmetries: the break-glass administrator's second
  factor can only be cleared from a shell (`rustdesk:admin:reset --clear-2fa`), because a stolen
  console session must not be able to strip it; and an account that requires SSO refuses to lose
  its last linked identity, since no sign-in path would remain. Every action is recorded in the
  console audit log, and removing the last identity warns that a local password has to follow.
  Ending your own current session signs you out, which is the honest outcome rather than a
  silent exception. Note that `sessions.edit` covers device-wide and bulk disconnect on the
  device list, while ending *browser console* sessions is a `users.edit` action on the account.

## Connection rules — the enforced layer (DONE, soft enforcement)

Layer 1 only filters what a client *lists*; a device ID can still be dialled. The rule layer
answers the connection question itself: an ordered list of allow/deny rows whose subject is a user
or user group and whose target is a device, a device group, or every device. The first enabled rule
in `priority, id` order decides; with no match the configurable default action applies, and it
defaults to **allow** so an upgrade changes nothing. `access_rules.view` reads the list and runs the
tester, `access_rules.edit` writes — full administrators only, because a rule can grant any account
reach to any device.

Enforcement rides the audit stream, not the connection: `/api/audit/conn` reports a session that is
already up, so a denied one is queued on the console's existing `rd:disconnect:<peer>` channel and
closes on the device's next heartbeat, with an `access_rule_denied` alarm. A pre-connect refusal
needs `hbbs` to consult the rules (a Pro rendezvous-server capability), and the connecting account
must come from the controller's peer id because the payload carries no bearer and `conn_audit_ref`
cannot be resolved without `hbbs` identity support. Full detail, limits, and rollout guidance:
[docs/access-rules.md](../access-rules.md).

The console tester and the enforcement path call the same `AccessRuleService::evaluate()`, so the
answer an operator sees is the decision the server acts on; `tests/Feature/AccessRuleTest.php`
asserts that parity.

## Layer 2 status, revised

The "largely redundant" finding above still holds for *enforcement*, but the model now exists:
`control_roles` holds a named set of the eight in-session capabilities (keyboard/mouse, clipboard,
file transfer, audio, terminal, TCP tunnel, restart, recording), attachable to an allow rule, with
strict-boolean storage so an unchecked box can only narrow a session. It is **not enforced**, and
the UI says so (`ControlRole::ENFORCED = false`): the client accepts those keys only as device
strategy options, and a strategy cannot be scoped to a rule's subject — pushing one rule's
restriction would restrict every controller of that device. Per-device policy therefore stays with
the Strategy editor, and per-session permissions wait for a client or hbbs that accepts them.

