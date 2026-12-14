# 18 — How a RustDesk client option can be applied (apply routes)

> Verified against **RustDesk 1.5.5** (`c8fcee54`, `libs/hbb_common` @ `4aa4ed26`), 2026-12-12.
> Companion to [10-client-config-keys.md](10-client-config-keys.md) (what each key *means*). This page
> answers a different question: **which route actually reaches the client for a given key** — a
> strategy push, `rustdesk --option`, a hand-edited TOML file, or only a signed custom client.
> The Client Config builder (`DevOps/plans/client-config-builder.md`) and the option catalog are
> built on these facts. When a new RustDesk release lands, re-check this page with the
> procedure in §6.

## 1. The four key lists and the layer each one lives in

`libs/base/src/config/keys.rs` defines four lists. Membership decides which config store the
client reads the key from, and therefore which routes can change it.

| List (`keys.rs`) | Client store | Read through | File (per user / per service account) |
|---|---|---|---|
| `KEYS_SETTINGS` (64) | `Config2.options` | `Config::get_option` (`hbb_common/src/config.rs:1417`) | `RustDesk2.toml`, `[options]` |
| `KEYS_LOCAL_SETTINGS` (50) | `LocalConfig.options` | `LocalConfig::get_option` (`config.rs:2361`), Flutter `mainGetLocalOption` | `RustDesk_local.toml`, `[options]` |
| `KEYS_DISPLAY_SETTINGS` (30) | `UserDefaultConfig.options` (defaults for new sessions; per-peer overrides in `peers/<id>.toml`) | `UserDefaultConfig::read` (`config.rs:2502`) | `RustDesk_default.toml`, `[options]` |
| `KEYS_BUILDIN_SETTINGS` (51) | `BUILTIN_SETTINGS` (in memory only) | `get_builtin_option` (`src/common.rs:2708`), Flutter `mainGetBuildinOption` | **none** — filled only from a custom client's signed `custom.txt` |

`touch-mode` is in both `KEYS_LOCAL_SETTINGS` and `KEYS_DISPLAY_SETTINGS`.

Lookups go overwrite → stored → default (`get_or`, `config.rs:2890`): a custom client's
`OVERWRITE_*` map beats anything stored, so on a custom-built client some keys cannot be changed
by any route below.

## 2. Routes, and which lists they reach

| Route | Writes | Reaches | Conditions |
|---|---|---|---|
| **Strategy push** (heartbeat `config_options`) | `Config::set_options` → `Config2.options` (`src/hbbs_http/sync.rs:360-404`) | `KEYS_SETTINGS` only, minus `BLOCKED_CONFIG_OPTIONS` | Deny-listed keys (`sync.rs:312`, 1.5.3+) are dropped with a log warning. |
| **`rustdesk --option <k> <v>`** | `ipc::set_option` → the service's `Config2.options` (`src/core_main.rs:525-541`) | `KEYS_SETTINGS`, **including** deny-listed keys | Installed client, run as root/administrator. Refused ("Settings are disabled!") when settings are disabled by the custom client and `allow-command-line-settings-when-settings-disabled` is not `Y` (`core_main.rs:898`). `--option <k>` alone prints the current value. |
| **Edit `RustDesk_local.toml`** | `LocalConfig.options` | `KEYS_LOCAL_SETTINGS` | Per **user** (the viewer/controller side). `LocalConfig` is loaded once per process and the whole file is rewritten on any change, so **quit every RustDesk window of that user first**, edit, start again. |
| **Edit `RustDesk_default.toml`** | `UserDefaultConfig.options` | `KEYS_DISPLAY_SETTINGS` (defaults for new sessions) | Re-read from disk at most once a second (`config.rs:2505-2510`); still quit first, because a UI change rewrites the file from memory. Peers that already have a `peers/<id>.toml` keep their own value. |
| **Signed `custom.txt`** (custom-built client) | `BUILTIN_SETTINGS` / `DEFAULT_*` / `OVERWRITE_*` | `KEYS_BUILDIN_SETTINGS` (and defaults/overrides for every list) | Verified against RustDesk's own signing key (`src/common.rs`); **this server cannot produce a working one.** List only. |

**Never hand-edit `RustDesk2.toml` for `KEYS_SETTINGS`.** The service holds `Config2` in memory and
writes it back on the next change; on Linux/macOS the user process and the root service also sync
`Config`/`Config2` with each other every 0.3 s (`src/server.rs:97`, `sync_and_watch_config_dir`
`server.rs:868`). A hand edit is either overwritten or races the sync. Use `--option`.

**`--option` with a local/display/builtin key "succeeds" but does nothing**: it lands in
`Config2.options`, which `LocalConfig`, `UserDefaultConfig` and `BUILTIN_SETTINGS` never read.

## 3. Config directory per OS

`Config::path` (`config.rs:941`) = `directories_next::ProjectDirs::from("", org, "RustDesk").config_dir()`,
then `patch()` (`config.rs:469`). File names are `RustDesk` + suffix + `.toml` (`config.rs:900`,
`with_extension` `config.rs:1801`). Custom clients use their own app name instead of `RustDesk`.

| OS | Interactive user | Service / root |
|---|---|---|
| Windows | `%APPDATA%\RustDesk\config\` | `C:\Windows\ServiceProfiles\LocalService\AppData\Roaming\RustDesk\config\` (`patch` rewrites `system32\config\systemprofile`) |
| Linux | `~/.config/rustdesk/` (`$XDG_CONFIG_HOME/rustdesk/` when set) | `/root/.config/rustdesk/` |
| macOS | `~/Library/Preferences/com.carriez.RustDesk/` (`patch` swaps `Application Support` → `Preferences`) | `/var/root/Library/Preferences/com.carriez.RustDesk/` |

Files in that directory: `RustDesk.toml` (ID, permanent password, key pair — **secret, never ask an
admin to paste it**), `RustDesk2.toml` (server settings, unlock PIN, `[options]`),
`RustDesk_local.toml`, `RustDesk_default.toml`, `peers/`. On Unix they are written `0600`
(`store_path`, `config.rs:735`).

## 4. Consequence for this server: inert keys in the Strategy editor (found 2026-12-12)

`config/strategy_options.php` offers keys that **no strategy push can change** on a stock 1.5.x
client, because they are not in `KEYS_SETTINGS`. Their stored values are kept and pushed, and the
client ignores them:

- **Built-in only** (`KEYS_BUILDIN_SETTINGS`): the whole *Client UI* tab (`hide-*-settings`,
  `hide-stop-service`, `hide-tray`, `hide-username-on-card`, `hide-help-cards`,
  `hide-powered-by-me`, `disable-change-id`, `disable-change-permanent-password`,
  `main-window-always-on-top`, `allow-command-line-settings-when-settings-disabled`), plus
  `default-connect-password`, `remove-preset-password-warning`, `disable-unlock-pin`,
  `allow-logon-screen-password`, `allow-hostname-as-id`, `register-device`,
  `allow-deep-link-password`, `allow-deep-link-server-settings`,
  `enable-perm-change-in-accept-window`, `file-transfer-max-files`, `one-way-clipboard-redirection`,
  `one-way-file-transfer`, `allow-https-21114`, `use-raw-tcp-for-api`.
  Spot-checked readers: `hide-tray` `src/tray.rs:13`; `hide-network-settings`
  `flutter/lib/desktop/pages/desktop_setting_page.dart:75`; `allow-hostname-as-id` / `register-device`
  `hbb_common/src/config.rs:1188/1326` — all read `BUILTIN_SETTINGS`.
- **Local only** (`KEYS_LOCAL_SETTINGS`): `allow-auto-record-outgoing`, `allow-remote-cm-modification`,
  `enable-check-update`, `enable-udp-punch`, `enable-ipv6-punch`.
- **Display only** (`KEYS_DISPLAY_SETTINGS`): `enable-file-copy-paste`.

**Decided and shipped in 1.10.0-beta.8 (owner, 2026-12-14):** the editor regroups these keys by the
catalog's route (`App\Support\StrategyEditorTabs`) into two tabs instead of labelling each control:

- **Custom-built client** (built-in keys): a banner says public releases ignore them and a server cannot
  push them; **Export for custom client** downloads the values set in the policy as JSON
  (`admin.strategies.custom-client-export`), with sensitive values (e.g. `default-connect-password`)
  withheld and listed by key only.
- **Set on the device** (local and display keys): a banner says public clients support them only in
  the user's own files, and a button opens the Client settings builder with these keys pre-selected
  (`?include[]=key`, key names only, never values).

Stored values are kept with the policy, but `StrategyService::heartbeatPayloadFor` no longer pushes
any key `StrategyEditorTabs::isInert()` reports. Verified against the client source that this changes
nothing on any supported client: at 1.4.9 the push stores every key in `Config2.options`
(`src/hbbs_http/sync.rs:287-304`), but built-in keys are read only from `BUILTIN_SETTINGS`
(`src/common.rs:2273`, e.g. `src/tray.rs:12`) and local keys only from `LocalConfig`
(`hbb_common/src/config.rs:2203`, e.g. `src/common.rs:945`); 1.5.x filters them before storing.
Deny-listed `settings` keys are not inert (clients below 1.5.3 still apply them) and keep being pushed.

## 5. What the builder may emit per route

| Route | Output |
|---|---|
| Strategy-pushable | "Use a strategy" (link), with `--option` lines as the install-time alternative |
| `KEYS_SETTINGS` but deny-listed | `--option` lines only, with the `strategyIgnoredWarning` text |
| Local / display | A snippet to place **inside the existing `[options]` table** of `RustDesk_local.toml` / `RustDesk_default.toml` (never a second `[options]` header — that is invalid TOML), with the per-OS path from §3 and "quit RustDesk first" |
| Built-in only | Listed, labelled "custom-built client only". Never emitted as a command or file. |

Every value goes through `ClientConfigService::quotePosixArgument` / `quotePowerShellArgument`;
keys are allow-listed against the catalog.

## 6. Re-verifying for a new RustDesk release

1. Check out the release tag with its `libs/hbb_common` submodule.
2. Regenerate the key snapshot (`scripts/rustdesk-keys-snapshot.php <rustdesk-checkout>` →
   `tests/Fixtures/rustdesk/keys-<version>.tsv`), commit it, point the catalog test at it.
3. Run `StrategyCatalogTest`/`ClientOptionCatalogTest`: it lists every key that is new, moved to
   another list, removed, or newly deny-listed. Classify each one in `config/client_options.php`.
4. Re-check §1–§3 file references (`git grep` the function names) and update the "Verified
   against" line at the top.

### When each key arrived — and when it left

`min_client` in `config/client_options.php` (and `removed_in` in `config/strategy_options.php`)
are claims about the client's history, so they are re-derived from the client's own git history
rather than remembered:

```bash
scripts/rustdesk-key-history.sh ../rustdesk ../hbb_common > tests/Fixtures/rustdesk/key-history-<version>.tsv
```

The script greps every release tag from 1.2.0 to the version you pass in `KEY_HISTORY_LAST_TAG`
(the submodule commit recorded at each tag, for the releases where `libs/hbb_common` is a
submodule) for each key as a quoted option name, and prints `key<TAB>first_tag<TAB>last_tag`.
`<=1.2.0` means the oldest searched tag already has the key; `-` means no searched tag does.
`ClientOptionCatalogTest` compares every `min_client` against that fixture, so a wrong release
number fails the suite instead of living in the docs.

Re-run it as part of the release procedure: bump `KEY_HISTORY_LAST_TAG`, regenerate the fixture,
and for every key whose `first_tag` moved, set `min_client` to it. For the keys of
`config/strategy_options.php`'s `removed` map, `removed_in` must be the release **after**
`last_tag`. A key above `ClientOptionCatalog::SUPPORTED_FLOOR` (the oldest client of
[`docs/compatibility.md`](../compatibility.md)) is badged "RustDesk X+" in the Strategy editor and
on the Available options page; the floor and the Compatibility line are checked against each
other by `CompatibilityDocTest`.

### Defaults and examples

Every key also records `default` (what the stock client behaves as when the key is absent, in the
client's own vocabulary), `source` (one `path:line` where that key is read together with its
default) and `example` (a value an operator could actually use). The citation is enforced, not
just documented: point `RUSTDESK_SOURCE` at a checkout and the catalog test opens every `source`
file and asserts the key — or its `OPTION_*`/`kOption*` constant — appears on the cited line or
within the 15 lines after it.

```bash
RUSTDESK_SOURCE=/path/to/rustdesk php artisan test --filter=test_cited_source_lines_read_their_key
```

On a new release, run that with the suite: a failing citation is either a line that moved or a
reader that changed shape, and both mean the `default` has to be re-derived from the code the
citation now points at (`option2bool` for `enable-*`/`allow-*`/`direct-server`, an explicit
`== "Y"` or `!= "N"` comparison, `UserDefaultConfig::get` for display keys, and the call's own
fallback constant for numbers and text). A key whose reader is not in a `.rs`/`.dart` file (it is
Kotlin-only, or the client declares the key but reads nothing) keeps `default => ''` with
`default_note => 'Not verified'` instead of a guess.

## 7. The builder

`/admin/client-config/options` is the catalog **and** the builder. Tick **Include** next to the
keys you want — or just edit a value, which includes its row for you — then **Generate commands**.
The response is a POST-only, `no-store` page that keeps the selection in the form (secret values
are never echoed back into an input) and shows one set of blocks per OS.

What it emits, per tier:

| Tier of the key | Output |
|---|---|
| `settings` | One `<binary> --option '<key>' '<value>'` line per key, with the binaries and the quoting rules `ClientConfigService::installScript()` uses (PowerShell on Windows, POSIX elsewhere). Under the block: which of these a strategy could push instead, and the deny-list warning for the keys a 1.5.3+ client drops from a push. |
| `local` | The `RustDesk_local.toml` merge script for the OS, from `resources/client-config/merge-posix.sh.tmpl` / `merge-windows.ps1.tmpl`. |
| `display` | The same script, pointed at `RustDesk_default.toml`. |
| `builtin` | Nothing. Only a signed custom client can carry the key, so the row has no control. |
| `other` | Nothing. No route applies the key at all. |

An empty value is meaningful everywhere: `--option '<key>' ''` removes the key from
`Config2.options`, and inside a TOML block the key is cut out of the existing `[options]` table
instead of being set to an empty string.

The merge scripts are not generated per request. They are the two templates above with only the
file name, the per-OS path from §3, the `key = "value"` lines (TOML basic strings, so `\` and `"`
are escaped) and the key-removal list substituted. They were tested on **mawk**, **BusyBox awk**
and **PowerShell 7**, and `tests/Feature/ClientConfigBuilderTest.php` executes the POSIX one
against a sample file in a temporary `HOME` on every run.

Two properties matter when you touch them:

- **A value can never start a line.** Values with control characters are rejected before
  rendering, which is what stops a value from closing the POSIX here-document
  (`RUSTDESK_OPTIONS`) or the PowerShell here-string (`'@`).
- **Only the `[options]` table of the file it is pointed at is edited.** Keys are replaced in
  place, removals are cut out, a `[options]` table is appended when the file has none, and a
  following table (`[ui_flutter]`) is left exactly as it was. A `<file>.bak-<time>` copy is made
  first and the result is written `0600`.

Nothing here can set a builtin key, and nothing here produces a `custom.txt`: that needs
RustDesk's own signing key (§2).

**Comparing with a device.** The form also takes an optional paste of one client config file —
`RustDesk2.toml`, `RustDesk_local.toml` or `RustDesk_default.toml`, never `RustDesk.toml`, whose
top-level `id`, `password`, `salt`, `key_pair` or `enc_id` makes `App\Support\RustDeskTomlOptions`
refuse the paste. Only the `[options]` table is read, as untrusted text: at most 64 KiB and 2,000
lines, no control characters other than tab/CR/LF, and `key = "value"` pairs only (basic or literal
strings, bare or quoted keys) — anything else inside `[options]` is counted as an unreadable line
instead of being shown, and everything outside it is ignored. Nothing is stored or logged, and the
paste never comes back in the form or the session. The response adds one diff row per selected key
of that file's tier: `add`, `change`, `remove`, `unchanged`, or `not set` (selected with an empty
value and absent from the file). A `sensitive` catalog key is reported as `••••• (set)` or
`(not set)`, never as its value. Keys in the paste the catalog does not know, and keys that live in
another tier, are listed by name only — "lives in RustDesk_local.toml, has no effect here" — and an
unknown name that is not even a valid option key is only counted.
