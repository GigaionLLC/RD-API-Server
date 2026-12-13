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
| main (unreleased; 1.9.0 is wire-identical) | 1.4.9 – 1.5.5 | 1.1.16 |
| 1.9.0 | 1.4.9 – 1.5.4 | 1.1.16 |
| 1.8.0 – 1.8.3 | 1.4.9 – 1.5.3 (and master `a0c0963c`) | 1.1.16 |
