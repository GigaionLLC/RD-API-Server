# Backup and restore

Everything this server knows lives in three places: the **MariaDB database**, the **application
key**, and a handful of **files on disk**. A backup that copies only the database restores a
console where every encrypted column is unreadable and every client fails to connect, because the
key that protects them is gone. This page says what to copy, how to put it back, what cannot be
recovered, and the order to do an upgrade in.

> The console's **System → About** page shows the version and migration state of a running
> instance; use it to confirm what a restored copy is actually running before you open it to
> users.

## 1. What to back up

### 1.1 The database (the authoritative data)

One MariaDB schema, InnoDB only. A logical dump is enough and is portable between hosts:

```bash
docker compose exec -T db mariadb-dump \
  --single-transaction --quick --routines --triggers \
  -u rustdesk -p"$DB_PASSWORD" rustdesk_api \
  | gzip > "rdapi-$(date -u +%Y%m%dT%H%M%SZ).sql.gz"
```

`--single-transaction` keeps the dump consistent without locking the console. Keep dumps off the
host that runs the database — a backup on the failing disk is not a backup.

What it holds: users and password hashes, devices, device groups, strategies, shared address
books, connection / file / sign-in history, recordings metadata, settings (`system_settings`),
API keys and deploy tokens (only their SHA-256 digests), and the `migrations` table that says which
schema version the data matches.

### 1.2 `APP_KEY` (and `APP_PREVIOUS_KEYS`)

`APP_KEY` is the key some columns are encrypted with — TOTP secrets, address-book peer passwords,
OAuth client secrets, and anything else stored through Laravel's `encrypted` cast. It is **not** in
the database, and it cannot be regenerated: `php artisan key:generate` writes a new key, and every
value encrypted with the old one becomes unreadable.

`APP_PREVIOUS_KEYS` (comma-separated) holds older keys during a rotation, so ciphertext written
before the rotation still decrypts. Back up **both**, from `.env` on the host:

```bash
grep -E '^(APP_KEY|APP_PREVIOUS_KEYS)=' .env > app-key.env   # then store it somewhere encrypted
```

Treat that file as a credential: anyone holding it can decrypt the encrypted columns of any copy of
the database. Store it in the same secret manager as your other production credentials, and never in
the same bucket as the dump.

### 1.3 RustDesk key material

The RustDesk **public** key (`id_ed25519.pub`, shipped to clients as `RUSTDESK_PUBLIC_KEY`) lets a
client verify it is talking to your rendezvous server. The **private** half belongs to `hbbs`, not
to this application — but it is the one file you cannot re-derive, so back up the directory that
holds `id_ed25519` and `id_ed25519.pub` (by default `./data` beside the `hbbs` service) together
with this server's `.env`. Losing the private key means every deployed client must be reconfigured
with a new public key.

This server never needs, and should never be given, the private half.

### 1.4 Uploaded files

| Path | What it is |
|---|---|
| `storage/app/recordings/` | Session recordings uploaded by clients (`App\Services\RecordingService`) |
| `storage/app/` (rest of it) | Any file the deployment put through the `local` disk |
| `storage/logs/` | Application log — not required to restore, useful to diagnose one |

If `FILESYSTEM_DISK` points at S3 or similar, that storage is your backup boundary; exclude
`storage/app/recordings/` from the host backup in that case.

### 1.5 Configuration

`.env` is deployment configuration, not data: it holds the database credentials, the SMTP
password, `RUSTDESK_*` endpoints, and the metrics token. Back it up with the key file (both are
secrets) — but note that most of it can also be reconstructed from `QUICKSTART.md`, so it is not
the part that makes a restore impossible. `APP_KEY` is.

## 2. How to restore

Restore into a **fresh** schema, never over a running one: a half-applied dump against live tables
is harder to recover from than an empty database.

1. **Stop the application** (keep the database running):

   ```bash
   docker compose stop app
   ```

2. **Create an empty schema** and restore the dump into it:

   ```bash
   docker compose up -d db
   docker compose exec -T db mariadb -u root -p"$MARIADB_ROOT_PASSWORD" \
     -e "CREATE DATABASE rustdesk_api_restore"
   gunzip -c rdapi-20260101T000000Z.sql.gz \
     | docker compose exec -T db mariadb -u root -p"$MARIADB_ROOT_PASSWORD" rustdesk_api_restore
   ```

3. **Put the key and `.env` back** on the host, byte for byte. `APP_KEY` must be the key that was in
   place when the encrypted columns were written — the one from the same backup set.

4. **Point the application at the restored schema** (`DB_DATABASE=rustdesk_api_restore`), start it,
   and check **System → About**: it names the last applied migration and counts any that are
   pending.

5. **Run pending migrations, if the About page shows any** — the code may be newer than the dump:

   ```bash
   docker compose run --rm app php artisan migrate --force
   ```

6. **Restore the files**: `storage/app/` (recordings), then the `hbbs` data directory if that host
   was lost too.

7. **Verify before reopening**:
   - Sign in as an administrator.
   - **System → Server health** on the dashboard: database OK, scheduler stamped if the cron is
     installed, mail configured.
   - One device that is online reports fresh in **Devices**.
   - Open a shared address book: if its peers show a password instead of an error, the `APP_KEY`
     matches. A decrypt error means the key belongs to a different backup set.

8. Only then remove the maintenance stop and let clients back in.

## 3. What is lost, and what is not

| Situation | Result |
|---|---|
| Database restored, same `APP_KEY` | Nothing lost. Encrypted columns decrypt. |
| Database restored, `APP_KEY` lost or regenerated | TOTP enrolments, address-book peer passwords and OAuth client secrets are **unreadable**. Users must re-enrol two-factor and re-enter stored peer passwords and OAuth secrets. Nothing can recover them. |
| `APP_KEY` kept, database lost | Everything, unless a dump exists. The key protects data, it does not store it. |
| Dump restored from before a password reset | Old password works again; every token issued after the dump is invalid (they are not in the dump). |
| Dump restored from before a migration | The schema is older than the code. Run `php artisan migrate`; the About page tells you it is needed. Never skip it — a column the code expects is a 500 on the page that reads it. |
| `storage/app/recordings/` lost | Recording rows exist with no file. Downloads fail; nothing else breaks. |
| `hbbs` private key lost | Every client must be reconfigured with the new public key. This server's copy of the public key (`RUSTDESK_PUBLIC_KEY`) must be updated to match. |
| Sessions lost | Users sign in again. Session rows live in the database (`SESSION_DRIVER=database`), so a restore signs everyone out. |

Verify a restore periodically. A dump nobody has restored is a hypothesis, not a backup: restore the
latest one into a scratch schema, run the checks in step 7, and take the next dump after that
rehearsal, not before.

## 4. Upgrade order

The order matters in both directions, and getting it wrong is how an upgrade turns into a restore.

**Upgrading:**

1. Take a dump, and confirm you hold the `APP_KEY` that matches it.
2. Record the current version (**System → About**).
3. Pull the new image and run `php artisan migrate --force`. Migrations are written to be
   reversible and safe on existing data, but they are the step that changes the schema — do it
   before the new code serves traffic, not after.
4. Start the new code, then read **System → About**: pending migrations must be `0`, and the last
   migration must be the newest one shipped in that release.
5. Check the dashboard's **Server health** card and sign in once. Then re-check the release notes
   under `docs/releases/` for anything that needs a manual step (for example a key rotation or an
   enrollment change).

**Restoring an older version (rollback):**

1. Stop the application first — a dump from an older version has an older schema, and the newer
   code will read columns that no longer exist.
2. Restore the dump **and** the matching `APP_KEY` from the same backup set. A dump restored under a
   key from a different set is the one failure mode this page exists to prevent.
3. Put the older image back, point it at the restored schema, and start it.
4. Migrations are not rolled back: the restored dump is already at the older schema version, so do
   not run `migrate:rollback` on top of it.

**Never** run `php artisan migrate:fresh` or `db:wipe` against a database with data in it: they drop
every table. They exist for the isolated test schema only.
