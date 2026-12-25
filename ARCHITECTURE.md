# SiteCourier — Architecture

Status: design baseline, 2026-12-03. Sections marked *(planned)* are not built yet; `TASKS.md` is the source of truth for what exists.

## 1. Shape of the system

One WordPress plugin, installed on every site that takes part. There is no central server.
Every site has a stable **environment UUID** (option `sitecourier_env_id`, created on activation) that survives domain changes.

```
 Driver site (has the connection)                     Peer site (reachable over HTTP(S))
 ┌────────────────────────────────────┐                ┌─────────────────────────────────┐
 │ Admin UI (JS) ─► Admin REST API     │                │ Remote REST API (HMAC-signed)   │
 │ WP-CLI ───────► Job Runner ◄─ WP-Cron│  signed HTTPS  │   ├─ info / db / files / backup │
 │                   │                 │ ─────────────► │   └─ scope + replay + rate check│
 │   LocalEndpoint ◄─┤─► RemoteEndpoint│                │ LocalEndpoint (same code)       │
 └────────────────────────────────────┘                └─────────────────────────────────┘
```

**The site that can reach the other always drives.** A site behind NAT (LocalWP, XAMPP, Docker on a laptop)
is always the HTTP client:

| Scenario | Who pairs to whom | Driver | Operation |
|---|---|---|---|
| Local → Hosting | local enters hosting's code | local | push |
| Hosting → Local | local enters hosting's code | local | pull |
| Hosting A → Hosting B | either way | the one holding the connection | push or pull |
| Local A → Local B | either way (needs private-host allowlist, §6) | either | push or pull |
| Prod → Staging / Staging → Prod | either way | either | push or pull |
| Hosting/VPS/Managed ↔ any | as above | as above | push or pull |

The remote never calls back to the driver, so no inbound port, tunnel or relay is needed.
Tunnels (cloudflared, ngrok, Tailscale) work too because the peer just sees an HTTPS URL; they are documented, not built in.

## 2. Modules (`includes/`)

| Module | File(s) | Job |
|---|---|---|
| Core | `sitecourier.php`, `Plugin.php`, `Schema.php` | bootstrap, hooks, install/upgrade/uninstall, tables |
| Security | `Security.php` | capability check, AES-GCM secret storage, HMAC signing, path validation, URL/SSRF validation, rate limits |
| Pairing & connections | `Connections.php` | pairing codes, approval, environments (connections) CRUD, revoke |
| Communication | `RemoteClient.php`, `RemoteApi.php`, `RemoteError.php` | signed outbound client (4 parallel requests, 16 MB reply cap); inbound signed REST routes; retryable peer errors |
| Endpoints | `Endpoint.php`, `Ops.php` | one side of a transfer, this site or a peer; `Ops` holds the operations (info, db, files, backup) used locally or over HTTP |
| Database engine | `Db.php` | schema read/rebuild, keyset row export, temp-table import, atomic swap |
| URL replacement | `Replacer.php` | serialized/JSON-safe replace without `unserialize()` |
| File engine | `Files.php` | manifests, chunk read/write to staging, finalize with backup |
| Backup & restore | `Backups.php` | backup records, verification, rollback, retention |
| Archives | `Archive.php` | portable backup zips (export, import, optional AES-256 encryption) |
| Offsite | `Offsite.php` | copies of backup zips to Google Drive, Dropbox, S3-compatible storage or WebDAV |
| Storage | `Storage.php` | working folder in uploads for staged transfers, file backups and zips |
| Find and replace | `LocalReplace.php` | replace text in this site's own database as a job, with backup and rollback |
| Settings, notifications | `Settings.php`, `Notify.php` | plugin settings; optional e-mail notices |
| Updater | `Updater.php` | GitHub zip only: update notices from GitHub releases. Removed from the wordpress.org build |
| Jobs | `Jobs.php` | persistent job state machine, locking, steps, pause/resume/cancel |
| Saved migrations, history, audit log | `Profiles.php`, `Log.php` | saved configs, history & audit trail |
| Sync | `Sync.php`, `SyncRefs.php` | posts/pages content sync with conflict detection; path keys, ID remapping by reference keys, snapshot backup before apply (ADR-014) |
| Admin UI | `Admin.php`, `AdminApi.php`, `assets/` | menu page, admin REST API, vanilla-JS app |
| CLI | `Cli.php` | `wp sitecourier …` |

The UI never touches the engine directly: it calls the admin REST API, which validates and creates jobs; the job runner does the work.

## 3. Database schema (prefix `{wp}sitecourier_`)

| Table | Key columns |
|---|---|
| `environments` | `id`, `env_uuid` (peer's stable id), `name`, `url`, `env_type` (local/development/staging/production/custom), `client`, `project`, `direction` (`outgoing` = we call them, `incoming` = they call us), `secret_enc`, `scopes`, `status` (pending/active/revoked), `info` (json: wp/php/prefix…), `notes`, `last_seen`, `last_migration`, `created_at` |
| `jobs` | `id`, `type` (migrate/backup/restore/rollback/sync), `status`, `stage`, `env_id`, `params` json, `state` json (cursors), `progress` json, `dry_run`, `report` json, `error`, `lock_token`, `locked_until`, `created_by`, `approved_by`, timestamps |
| `log` | `id`, `job_id` (nullable), `user_id`, `level`, `event`, `message`, `created_at` — history + audit log |
| `backups` | `id`, `job_id`, `kind` (pre-migration/manual), `tables` json (live→backup map + row counts), `files_dir`, `files` json summary, `verified`, `size`, `created_at` |
| `profiles` | `id`, `name`, `env_id`, `params` json, `schedule`, `last_run`, timestamps |
| `nonces` | `key_id`, `nonce` (unique pair), `expires` — replay protection |

Options: `sitecourier_env_id`, `sitecourier_db_version`, `sitecourier_settings`, `sitecourier_pairing` (hashed code + expiry + scopes), `sitecourier_storage` (random storage dir name).
`sitecourier_*` tables and options are **never migrated** and are re-asserted on the destination after a table swap.

## 4. Pairing and request authentication

1. Site A (admin) clicks *Generate connection key*. A stores `hmac(site_key, code)` + expiry (15 min) + scopes. The UI shows `<A url>#<code>` once.
2. Site B (admin) pastes it. B generates a 256-bit shared secret and calls `POST A/wp-json/sitecourier/v1/remote/pair` with `{code, env_uuid, name, url, secret}` over HTTPS.
3. A checks the code with `hash_equals`, burns it (one use, 5 wrong tries max, IP rate limit), stores B as `incoming`/`pending` with the secret AES-256-GCM-encrypted.
4. A's admin sees the request (B's name/URL/UUID, IP) and clicks *Approve* or *Reject*. Until then every signed call from B gets `403 pending`.
5. B stores A as `outgoing`. Either side can *Revoke* at any time; A's revoke is immediate (row status `revoked`).

Every remote call is signed:
```
X-SiteCourier-Key:   <B's env uuid>
X-SiteCourier-Time:  <unix ts>          (±300 s)
X-SiteCourier-Nonce: <128-bit random>   (unique per key, stored until expiry)
X-SiteCourier-Sig:   hex(hmac_sha256(secret, METHOD \n /route \n ts \n nonce \n sha256(body)))
```
Checks, in order: rate limit per key → key exists and is `active` → time window → signature (`hash_equals`) → nonce unused → scope for the route.
Scopes: `db:read`, `db:write`, `files:read`, `files:write`, `backup`. A connection key never grants WordPress user access.

## 5. Migration engine

A migration job = `{direction: push|pull, env_id, components, tables, exclusions, replacements, options}`.
Source and destination are each an `Endpoint` (local object or remote client exposing the same methods).

Stages (persisted in `jobs.stage`): `pending → preparing → exporting/transferring (db) → transferring (files) → backing_up → importing → validating → completed`, plus `paused`, `cancelled`, `failed`, `rolling_back`, `awaiting_approval`.

1. **Preparing**: fetch both `info()`s, compatibility checks (PHP/WP/MySQL versions, charset, disk space, limits), build the plan (table map with prefix translation, file roots), compute replacement pairs (source home/siteurl/path → destination, http/https, JSON-escaped and URL-encoded variants). Since 0.5.0 it also warns about WooCommerce orders newer than the source's latest one (`orders_last`, `orders_newer`) and, in a dry run, about file roots the destination cannot write to (`files_check`); peers announce these with the `preflight` feature (ADR-016).
2. **DB transfer**: for each table, destination creates a temp table `sft<job>_<suffix>` from a *structured* schema (columns + indexes validated and rebuilt into DDL on the destination — remote SQL is never executed). Rows are read in keyset pages (`WHERE pk > last ORDER BY pk LIMIT n`; OFFSET only for PK-less tables), passed through the Replacer and prefix rewriter on the driver, and inserted with prepared statements. Batch size adapts to the time budget.
3. **File transfer**: manifests (path, size, mtime, sha256 when needed) per root (`uploads`, `themes`, `plugins`, `mu-plugins`, `languages`, `content`), diffed against the destination; small files travel gzip-compressed in bundles of up to 4 MB; larger files stream in chunks of the same size (setting `chunk_bytes`) with per-chunk sha256 into a random, non-web-served staging dir. Files are verified (full sha256) on arrival.
4. **Backing up / importing** (the only destructive step, on the destination): verify every temp table's row count equals the source count, then one `RENAME TABLE live→sfb<job>_…, temp→live, …` statement (atomic in MySQL/MariaDB). The renamed originals *are* the backup; their row counts are checked against the pre-swap counts and recorded in `backups`. Before the `RENAME`, the destination copies its own `sitecourier_*` options (and `blog_public`) into the staged options table, so the swap itself carries its keys: a PHP death right after the swap cannot leave the site without the key that decrypts its connection secrets (0.3.4). A retried `db_swap` whose `RENAME` already ran (no staged tables left, backup tables present) only finishes the post-swap steps and records the backup as not verified. Files: each overwritten file is moved into the backup dir before the staged file is moved in.
   Since 0.4.0 the import swaps the database first and installs files afterwards (R-5); a `db_swap` the destination refuses clears the job's `swapping` flag only when a staged table is still there (`db_check` with `staged`), which proves the all-or-nothing `RENAME` did not run. Tables with generated columns (ADR-015) are staged with `CREATE TABLE … LIKE` the destination's own live table after an exact column-fingerprint match (preflight `db_check`, re-checked inside `db_swap`); only real columns travel. A restore saves its `restore_key` before the `RENAME`, so a crash right after it is recognised on retry (R-6). The job plan (table schemas) lives in its own `plan` column (schema version 3) and is written only when it changes (P-7).
5. **Post-swap fixes**: restore destination's `sitecourier_*` options, keep SiteCourier active, rewrite prefix-bearing keys (`{prefix}user_roles`, `{prefix}capabilities`, `{prefix}user_level`, …) if prefixes differ, flush caches/rewrite rules.
6. **Validating**: live row counts vs source counts, file hashes, `home`/`siteurl` sane.

**Steps & budgets.** `Jobs::step()` takes a DB lock (`UPDATE … WHERE locked_until < now`), works until ~20 s or 60 % of `max_execution_time`/memory, saves cursors, releases. Three tick sources run the same step: the admin page (polling), WP-Cron (every minute while jobs are active) and WP-CLI (loops). Closing the browser does not stop a job.
**Retry**: network/5xx errors retry the same cursor with backoff (max 5 per step); the cursor only advances after success, so resume is exact. The list of transferred files (`done.jsonl`) is cut back to the length saved with the cursor at the start of every file unit, so files sent after the last save are sent again rather than counted twice (0.3.4).
**Mirror guard**: file manifests report `incomplete` when a folder or file could not be read; mirror deletions for a root are skipped when the source list is incomplete, empty, or would delete more than half (and over 100) of the destination's files (`Jobs::mirror_refusal`).
**Cancel** drops temp tables and staging. **Rollback** renames backup tables back and restores backed-up files, deleting files the job created.

## 6. Network rules

* HTTPS required for peers. `sslverify` is never disabled.
* Outbound calls use `wp_safe_remote_request` (blocks loopback, private and link-local ranges), `redirection => 0`, timeouts.
* Offsite storage (S3 endpoint, WebDAV address) gets the same rules since 0.3.4: checked on save, resolved and pinned per request (`RemoteClient::with_pin`); only the fixed Google Drive and Dropbox API hosts may redirect.
* Private/loopback hosts and plain HTTP are allowed only for hosts listed in the wp-config constant `SITECOURIER_ALLOWED_HOSTS` (for LocalWP/Docker/LAN). Cloud metadata IPs (169.254.0.0/16, fd00:ec2::254) are always blocked.

## 7. URL replacement

`Replacer` walks PHP-serialized strings with its own tokenizer (no `unserialize()`, so no object injection), replaces inside string tokens, and recomputes `s:N:` byte lengths; nested and double-serialized values are handled recursively. JSON-escaped (`https:\/\/`) and URL-encoded variants are replaced as separate literal pairs. Rules apply longest-first; dry runs report counts per table/column.

### Content sync (ADR-013, ADR-014)

The driver asks the destination for its ID spec (`sync_fields`: the `sitecourier_sync_id_meta` allow-list plus ACF field keys of post or file types). It then indexes both sides with that spec. Each post's hash uses reference keys (`post:<path|type>`, `file:<attached file>`) in place of IDs, so the two sides are comparable. The scan compares both indexes with the baseline `sitecourier_sync2_<env>_<dir>`. It marks `ambiguous` keys, posts whose parent is missing, unmapped references (checked with `sync_resolve`) and meta holding objects. Apply runs in this order:
1. `sync_snapshot` writes `backup/<key>/sync.json` on the destination (backup kind `sync`).
2. Puts run parents first. Each put is one transaction on the destination, which turns reference keys into its own IDs with its own spec.
3. A second pass fixes references to posts created in the same apply.
4. Trashes run.
5. The baseline is rebuilt.

Every sync op requires `v: 2`. `Backups::restore` sends a backup with a `sync.json` to `Sync::restore_snapshot`.

## 8. Admin UI

Top-level menu *SiteCourier* (capability-checked). One vanilla-JS app (no build step): `assets/core.js` (DOM builder, API, toasts, dialogs, shared components) loads before `assets/admin.js` (router and views), with views: Dashboard; Copy a site (wizard), Find & replace, Saved migrations; Backups, Activity (jobs with live progress, event log); Your sites (with Connect), Settings, System checks. The routes keep their older names (`#/migrate`, `#/environments`, `#/profiles`, `#/jobs`, `#/history`, `#/diagnostics`), so old links work. Beginner and Advanced mode share every view. Talks only to `sitecourier/v1/admin/*` (cookie + `wp_rest` nonce + capability). See `docs/DESIGN_SYSTEM.md`.

## 9. Extensibility

Filters: `sitecourier_capability`, `sitecourier_excluded_tables`, `sitecourier_replacements`, `sitecourier_job_params`, `sitecourier_time_budget`, `sitecourier_allow_self_approval`, `sitecourier_storage_base`, `sitecourier_sync_id_meta` (meta keys holding post IDs, read on the sync destination).
Actions: `sitecourier_job_started`, `sitecourier_job_completed`, `sitecourier_job_failed`, `sitecourier_after_swap`.
WP-CLI: `wp sitecourier …` (see README).
