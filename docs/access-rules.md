# Connection rules — enforced access, and what "enforced" means here

Connection rules answer one question: **may this account connect to this device?** They sit next to
the Access Control grants ([12-access-control-design.md](modernization/12-access-control-design.md)
§Layer 1), which only decide which devices a client *lists*. A grant that hides a device from the
address book still lets the device be reached by ID, so the rule list is the part that actually
decides a session.

Manage them in the console under **People → Connection rules**
(`/admin/access-rules`, permission `access_rules.view` to read, `access_rules.edit` to write).

## The model

A rule has a **subject** and a **target**, plus an outcome, a priority, and an enabled flag:

| Field | Values |
|-------|--------|
| Subject | one user, or one user group (`users.group_id`) |
| Target | one device, one device group, or **all devices** (neither id set) |
| Outcome | `allow` or `deny` |
| Priority | 1…65535, **lowest number first**; equal priorities fall back to the oldest rule |
| Enabled | disabled rules are skipped entirely |
| Control role | allow rules only — see below |

### Evaluation

1. Keep only enabled rules whose subject matches (the user themself, or the user's group).
2. Keep only those whose target matches (the device, the device's group, or "all devices").
3. The **first** remaining rule in `priority, id` order decides.
4. If nothing matched, the **default action** applies. It is `allow` unless an administrator
   changes it, so upgrading never closes an existing deployment's connections.

The subject and target conditions run in SQL and the evaluator reads at most one row, so a
deployment with thousands of rules pays for an index lookup, not for a full scan.

Administrators are subject to the rules like anyone else — the rules describe reachability of
devices, not console authority. If an administrator needs to reach a blocked device, add an allow
rule above the deny rather than relying on `is_admin`.

### Deleting what a rule points at

The subject and target columns are foreign keys with `ON DELETE CASCADE`: a rule whose subject or
target no longer exists can never match, and nulling a device target would silently turn the rule
into "every device". Deleting a **control role** is different — it detaches (`SET NULL`) and the
rule keeps its access decision.

## Enforcement: after the fact, not before

**A denied session does start, and is then closed within one heartbeat.** That is a hard limit of
the RustDesk architecture, not a shortcut:

- The connection is negotiated between the controlling client and the controlled client through
  `hbbs`. The API server is not in that path and never sees a connection before it is up.
- The first thing this server learns about a session is the controlled client's
  `POST /api/audit/conn` report, which arrives *after* authentication succeeded
  ([02-client-api-contract.md](modernization/02-client-api-contract.md) §8).
- A real pre-connect block would need `hbbs` to consult these rules — the connection-permission
  protocol is a RustDesk Server Pro feature, not available in the open-source rendezvous server.

What the server can do — and does — is reuse the console's existing force-disconnect channel:

```
controller ──► hbbs ──► controlled device            (session is up)
                              │  POST /api/audit/conn  { peer:[controller id, name], conn_id, … }
                              ▼
                    rules evaluate (user by peer id, target device)
                              │ denied
                              ├─► queue rd:disconnect:<device> = [conn_id]   (5 minutes)
                              ├─► alarm "access_rule_denied" (+ webhook fan-out)
                              └─► Log::warning
                              │
              next heartbeat ◄┘  { "disconnect": [conn_id] }   ← client closes that session
```

The client polls `/api/heartbeat` and honours `disconnect` by closing the listed connection ids
(`src/hbbs_http/sync.rs` in the RustDesk client, `SystemController::heartbeat` on our side). The
window between "session up" and "session closed" is therefore one heartbeat interval — the client
polls more often while a session is live, and the idle interval is configurable on the client. The
queue entry lives for five minutes so one missed heartbeat does not lose the disconnect.

Time-to-close is not the only gap: anything the operator did in those seconds has already happened.
Treat a deny rule as **containment and audit**, not as a guarantee that the session never existed.
If a hard block matters, deny at the network layer as well (firewall, relay) or run RustDesk Server
Pro's `hbbs`, which can reject a connection before it starts.

### Who is "the connecting user"?

The audit payload carries no account bearer. It has:

| Field | What it is | Used for attribution? |
|-------|------------|-----------------------|
| `peer[0]` | the controlling client's RustDesk ID | **yes** — resolved to an enrolled device, then to that device's owner |
| `peer[1]` | the controlling client's display name (its hostname by default) | **no** — a machine called `alice` must not inherit alice's reach |
| `conn_audit_ref` | an opaque controller-account token minted by `hbbs` (PR #15407) | **not yet** — resolving it needs `hbbs`-side token generation and an identity cache, which the open-source server does not provide |
| `primary_auth`, `two_factor` | how the session authenticated | no |

Two consequences:

- A session from a controller that is **not enrolled** here (or has no owner) cannot be attributed.
  It is recorded in the audit log and **not closed** — an unknown controller is not evidence of a
  violation, and with a deny-by-default policy kicking every unattributed session would take the
  fleet offline. The rule `SessionAccessEnforcer::resolveController()` is the single place to extend
  when `hbbs` can resolve `conn_audit_ref`.
- The subject of a rule is an *account*, while the evidence is a *controller device*. Delegation is
  the practical way to cover shared machines: put the operators in one user group and write the
  rule against the group, and make sure each controller device has an owner.

## Tester

**People → Connection rules → "Can this user reach this device?"** runs
`AccessRuleService::evaluate()` — the same call enforcement makes — and shows the decision, the
reason, and the matching rule (or the default action). There is no second implementation, so the
console cannot show a different answer from the one the server would act on; the feature tests
assert that parity.

A delegated administrator may only test pairs inside their own [scope](modernization/12-access-control-design.md)
(user and device both in boundary). Writing rules is full-administrator-only, because a rule can
grant any account reach to any device.

## Control roles (recorded, **not enforced yet**)

A control role is a named set of in-session capabilities: keyboard/mouse, clipboard, file transfer,
audio, terminal, TCP tunnel, remote restart, and session recording. Attach one to an *allow* rule so
the console records what the granted session should be allowed to do. The set is stored as strict
booleans — an unchecked box is a denial, so a partially written row can only narrow a session.

**Nothing is pushed to the client from a control role today.** The reasons, in order:

1. **No per-session permission channel.** The RustDesk client 1.4.9–1.5.5 accepts `enable-keyboard`,
   `enable-clipboard`, `enable-file-transfer`, `enable-audio`, `enable-terminal`, `enable-tunnel`,
   `enable-remote-restart`, and `enable-record-session` only as **device** strategy options
   (`libs/base/src/config/keys.rs`, applied by `handle_config_options` in `src/hbbs_http/sync.rs`).
   `LoginResponse` carries no permission set, and the API server is not on the connection path.
2. **A strategy push cannot be scoped to the rule's subject.** A strategy is per controlled device;
   one device can have many controllers. Pushing "keyboard and mouse only" because one rule for one
   group says so would silently restrict *every* controller of that device, including sessions the
   policy never mentioned. That is a wider restriction than the administrator asked for, so the
   projection is deliberately not wired into `StrategyService`.
3. **A hard-locked set would still need a custom client.** Device options land in the
   user-overridable settings layer: an operator on the controlled machine can change them.

If you need per-device restrictions **today**, use a
[device policy (strategy)](modernization/10-client-config-keys.md) — it is device-wide by design and
the client honours it. When a client build accepts per-session permissions (or you run a server that
implements the connection-permission protocol), `ControlRole::strategyOptions()` and the
`ENFORCED` flag are the two places to change; the model, the UI, and the tester already carry the
data.

## Rolling it out

1. Leave the default action on **allow** and add deny rules for what must not happen — nothing else
   changes for existing users.
2. Read the **Alerts** page for `access_rule_denied` entries to see what would have been blocked and
   who the controller was, before tightening.
3. Add allow rules for the exceptions, above the deny (remember: lowest priority number wins).
4. Only then consider switching the default to **deny**. Check the tester for the pairs that matter,
   and remember that unattributed sessions are not closed by a deny default.

## Related

- [12-access-control-design.md](modernization/12-access-control-design.md) — the three layers
  (grants, control roles, admin roles) and their status.
- [02-client-api-contract.md](modernization/02-client-api-contract.md) §8 — the audit payload.
- `app/Services/AccessRuleService.php` (evaluator), `app/Services/SessionAccessEnforcer.php`
  (enforcement), `app/Models/AccessRule.php`, `app/Models/ControlRole.php`.
- `tests/Feature/AccessRuleTest.php` — ordering, deny → queued disconnect, tester parity, permissions.
