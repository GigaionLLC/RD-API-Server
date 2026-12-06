# Plan: v1.9.0 - RustDesk 1.5.4 support + compatibility statement

| Metric | Value |
| :--- | :--- |
| **Status** | `IN PROGRESS` |
| **Version** | `v1.9.0` |
| **Branch / worktree** | `feat/v1.9.0-rustdesk-1.5.4` / `RD-API-Server-wt-v1.9.0` |
| **Last Updated** | 2026-12-06 |

Approved by Jake 2026-12-06 ("you may start work on v1.9.0"; target 1.5.4 now, don't wait for it to leave pre-release).
Research: dev-ai-brain `reports/2026-12-06-rustdesk-1.5.4-compat.md` (1.5.4 = tag `244a2dc3`, 2026-12-05, no wire break).

**Resume rule:** a step is done when it is ticked below; re-run `pint --test`, `phpstan`, `php artisan test` before ticking the last step.

## In scope
- [x] 1. Strategy option `api-idle-heartbeat-interval-seconds` (client 1.5.4+, 15..300 s, default 15) in `config/strategy_options.php` (+ added_in 1.9.0), editor validation if any, tests, doc 10 entry.
- [x] 2. Contract docs: 1.5.4 / `244a2dc3` row in doc 02 + doc 10, heartbeat wording (doc 02 "every 15 s").
- [x] 3. `docs/compatibility.md` = single source of truth (client min/verified, rustdesk-server pin), linked from README; `tests/Unit/CompatibilityDocTest.php` keeps it in line with the compose pin, the contract table and the newest CHANGELOG release.
- [x] 4. CHANGELOG "Compatibility" line convention (every release section), v1.9.0 release prep (version strings, CHANGELOG, agent changelog).
- [ ] 5. PR, CI green, merge, annotated tag v1.9.0, GitHub release with Compatibility section.

Added in scope (found while doing step 1): devices never went offline (heartbeat set `is_online`, nothing
cleared it; `offline_after` was unused). Fixed with `devices.online_until` + `DeviceOnlineStatus::sweep()`.

## Out of scope
- Builtin-only keys (`hide-account-password-login`, `quit-button-text`, `hide-toolbar-*`): read only from a custom-built client's baked settings; inert via strategy; we don't build client binaries.
- `keyboard-mode`: a display-settings key, not a `config_options` key; the editor doesn't cover display settings.

## Follow-ups found
- The strategy editor's **Client UI** tab pushes `hide-*-settings` etc., but RustDesk 1.5.4's settings page reads
  them with `mainGetBuildinOption` → `BUILTIN_SETTINGS` (custom-client only; `src/common.rs:2708` at `244a2dc3`), so at
  least those keys are inert when pushed. Verify all 15 keys of that tab per key, then relabel/warn. Pre-existing.
