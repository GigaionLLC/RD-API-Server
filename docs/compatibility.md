# Compatibility

This page is the single source of truth for which RustDesk versions RD-API-Server is built and
verified against. Every release copies the line below into its CHANGELOG section and its GitHub
release notes; `tests/Unit/CompatibilityDocTest.php` fails when they disagree with each other, with
the newest row of the client contract table, or with the rustdesk-server image the full-stack
example pins.

**Compatibility:** RustDesk client 1.4.9 – 1.5.5; rustdesk-server 1.1.16

## What the line means

| Part | Meaning | Where it comes from |
|---|---|---|
| RustDesk client, oldest | The baseline the client contract was written from. Older clients may work but are not verified. | [`docs/modernization/02-client-api-contract.md`](modernization/02-client-api-contract.md), first row of "Client versions verified against" |
| RustDesk client, newest | The newest client tag whose source was diffed against this server's endpoints and option catalog. | The same table, last tagged row |
| rustdesk-server | The hbbs/hbbr image the bundled examples run. The web client needs 1.1.15 or newer ([web client deployment](web-client-deployment.md)). | `examples/full-stack.docker-compose.yml`; the digest is in [`docker/README.md`](../docker/README.md) |

## Minimum supported client

The floor is **RustDesk client 1.4.9**, the oldest client this server is built and verified
against. It is configuration, not a second number in the code:

| Where | What it is |
|---|---|
| `RUSTDESK_MIN_CLIENT_VERSION` (`config/rustdesk.php`) | The floor. Defaults to `ClientOptionCatalog::SUPPORTED_FLOOR`, so the same constant drives the "RustDesk X+" badges on the Strategy editor and this page's oldest verified client. |
| `App\Support\ClientVersion` | Parses a reported version and compares it with the floor (`major * 1000000 + minor * 1000 + patch`). |
| Device list | A **Client too old** badge on each device row, a **Client older than X** filter, a count in the summary, and a `client_version_state` column in the CSV export. |
| Setup guide | A required step, "Clients are X or newer" — done when no device reports an older version. |
| Install & connect page | The floor is stated next to the installers an operator hands out. |

**The floor is advisory.** Nothing in the client API path reads it: a device on an older client
still heartbeats, signs in, receives its strategy and appears in the device list. Blocking them
would lock out a fleet that is halfway through an upgrade, which is the opposite of what the floor
is for.

A device that has never uploaded a sysinfo has no reported version. It is *not* counted as
outdated — an unreported version is not evidence of an old client — and the Setup guide says how
many devices are in that state.

**No legacy endpoints.** Because the floor is 1.4.9, this server deliberately does not implement
endpoints that only a pre-floor client calls — a `GET /api/ab` address-book read, for example.
What supported clients actually speak is implemented: `POST /api/ab/get` and `POST /api/ab` (the
Sciter blob transport) and the granular `/api/ab/*` set the Flutter client uses. If a future client
makes something new mandatory, it is added for the supported range rather than as a fallback path
for clients below the floor.

## Updating it for a new RustDesk release

1. Diff the client between the last verified tag and the new one (`src/hbbs_http/`,
   `libs/base/src/config/keys.rs`, `src/ui_interface.rs`, `src/common.rs`) and record what changed
   for this server as a new row in the contract table, newest last.
2. Regenerate the key snapshot and classify new keys
   ([`18-client-option-apply-routes.md`](modernization/18-client-option-apply-routes.md) §6): run
   `scripts/rustdesk-keys-snapshot.php` against the release checkout, commit
   `tests/Fixtures/rustdesk/keys-<version>.tsv`, then give every key `ClientOptionCatalogTest`
   reports as new, moved, removed or newly deny-listed its `tier` and label in
   `config/client_options.php`.
3. Add any new strategy-pushable option to `config/strategy_options.php` and
   [`docs/modernization/10-client-config-keys.md`](modernization/10-client-config-keys.md).
4. Re-run `scripts/rustdesk-key-history.sh` and refresh `tests/Fixtures/rustdesk/key-history-*.tsv`,
   then re-check every `min_client` against it — the "RustDesk X+" badges on the Strategy editor and
   the Available options page read that number, and the floor they compare it against is
   `ClientOptionCatalog::SUPPORTED_FLOOR`, which this page's oldest verified client must equal.
5. Update the **Compatibility** line above, then copy it into the release's CHANGELOG section and
   GitHub release notes. A docs-only verification that is not released yet puts the line under
   `## [Unreleased]`; it moves with that section when the next release is cut.

## Version history

| RD-API-Server | RustDesk client | rustdesk-server |
|---|---|---|
| 1.12.0 | 1.4.9 – 1.5.5 | 1.1.16 |
| 1.11.0 | 1.4.9 – 1.5.5 | 1.1.16 |
| 1.10.0 | 1.4.9 – 1.5.5 | 1.1.16 |
| 1.9.0 | 1.4.9 – 1.5.4 | 1.1.16 |
| 1.8.0 – 1.8.3 | 1.4.9 – 1.5.3 (and master `a0c0963c`) | 1.1.16 |
