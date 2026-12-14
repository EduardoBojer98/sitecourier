# Changelog

## 0.3.1 — 2026-12-14
WordPress.org review fixes.
- Storage moved from `wp-content/` to the uploads folder (`wp_upload_dir()`), keeping its random name; filter `sitecourier_storage_base` to move it. Existing folders are moved on first use; if the host refuses, the old location keeps working.
- Staged and backed-up files are stored as `<percent-encoded name>.sc` (no dots besides `.sc`), so no stored file is executable. 0.3.0 backup trees are renamed by the minute cron, a few seconds at a time and only while no job runs; until then they are still read. Zips keep real names.
- A storage folder adopted from SiteFerry (`siteferry-storage-*`) gets the `sitecourier-storage-*` name when it moves, so one nginx rule covers it.
- The reachability check maps the folder to its URL under uploads, wp-content or the WordPress root; a URL on another host (CDN) counts as not verified.
- `curl_close()` (deprecated no-op since PHP 8) replaced by unsetting the handle.
- Guard files: `index.php` is empty (existing ones are overwritten); `.htaccess` uses `IfModule` for Apache 2.2 and 2.4.
- Health check split: "storage writable" and "storage not downloadable" (loopback request for a random `.txt` probe; cached). An admin notice with the nginx rule appears when it is downloadable.
- Table isolation: one gate (`Db::live`) for every swap and restore, and for every table a peer names. Tables under another install's prefix (any longer prefix with both `options` and `posts` tables) are refused. New e2e test `tests/e2e/isolation.sh`.
- A peer can list and restore only the backups its own pushes created (`backups.env_id`, DB version 2).
- readme.txt: top-level External services section (sites, Google Drive, Dropbox, Amazon S3, S3-compatible, WebDAV) and a corrected FAQ about third parties; source-code note.

## 0.3.0 — 2026-12-10
- Find & replace on this site (admin page and `wp sitecourier replace`): serialization-safe, dry run, verified backup first, typed confirmation, Roll back. Each batch commits together with the job position, so an interrupted run never applies a replacement twice.
- Leave-out options for migrations: skip spam comments, skip post revisions, copy chosen tables empty (structure only). Wizard, WP-CLI (`--skip-spam --skip-revisions --empty-tables=`) and profiles. Pulls from a peer without support stop with a clear message instead of copying excluded data.
- Optional AES-256 password for backup zips (Settings). Stored encrypted, never sent to the browser; imports ask for it. Export refuses to write an unencrypted zip when a password is set but the server cannot encrypt.
- Backup zips upload in resumable pieces, so imports are no longer capped by the host's upload limit. Abandoned partial uploads are cleaned up daily.
- Migrations keep the destination's "Discourage search engines" setting, so pushing staging no longer hides production from search engines.
- Transients are no longer migrated.
- The destination shows WordPress's maintenance page while files and tables are swapped; PHP's opcache is reset after plugin/theme files change, and Elementor's CSS cache is cleared after a database swap.
- Update notices from GitHub releases (`api.github.com`, at most twice a day, no site data sent). Only stable releases with a `sitecourier-<version>.zip` asset from this repository are offered. Opt out with `define( 'SITECOURIER_DISABLE_UPDATE_CHECK', true );`.
- The admin UI is translatable (`languages/sitecourier.pot`).
- Wizard: presets stay visible next to Custom selection, unticked roots hide their options, lists have Select all/none and a live count, finished steps are clickable, active lists ignore plugins that are no longer installed, and "New migration" links start fresh.
- New logo and admin menu icon; Author and Author URI in the plugin header.
- Fixed: manual backups were recorded as unverified because the row count ignored SiteCourier's own options.
- Fixed: the Backups list showed "undefined" in the Tables column.
- Tests: new e2e suites (hygiene, archive_crypto, leaveout, chunked_import, replace) and a Playwright smoke test of every admin page (`tests/e2e/ui`).

## 0.2.0 — 2026-12-04
- **Renamed from SiteFerry to SiteCourier** (the old slug belongs to an unrelated plugin on wordpress.org). Activating SiteCourier adopts SiteFerry's tables and options once, so connections, jobs, backups and the storage folder carry over; then delete the SiteFerry folder. Both sides of a connection must run SiteCourier (routes and headers changed). `Update URI: false` stops WordPress offering wordpress.org updates for it.
- Batched file transfer: small files travel up to 4 MB per request (`files_read_many` / `files_write_many`), ~10× faster on LAN and far more over the internet; falls back to one file per request when the peer runs an older SiteCourier.
- Up to 4 parallel requests per step and gzip-compressed traffic in both directions (only with peers that announce support).
- Jobs keep running with the browser closed: each step triggers the next one through a signed loopback request.
- "Too many requests" from the other site now backs off (up to 12 retries, max 30 s wait) instead of failing the job.
- Progress shows the current table or file; the preflight warns when the other site runs an older plugin or the destination is short on disk space for the files.
- After a pull replaces the users table, the admin who started it is signed back in (one-time token, 12 h, must still be an administrator with the same email).
- Backups: download as a portable zip, import a zip (upload or from offsite storage); imported backups are restored with the existing atomic Restore. SiteCourier's own options (keys, secrets) are never written into a zip.
- Offsite storage for backup zips: Google Drive, Dropbox, S3-compatible (AWS S3, Backblaze B2, Cloudflare R2, Wasabi, DigitalOcean Spaces, MinIO) and WebDAV (Nextcloud, ownCloud, NAS). Credentials encrypted at rest; resumable 8 MB uploads/downloads; optional automatic copy of every new backup.
- Custom selection: active theme only or chosen themes; active, inactive or chosen plugins. Help text on every migration option.
- Fixed: after the rename, the adopted `siteferry-storage-*` folder was replaced by a new one (backups orphaned); the old folder name is now kept and excluded from file transfers.
- Pushes cap the chunk size below the receiving site's `post_max_size`, so hosts with small upload limits keep working with the larger 4 MB default.
- Network-error retries wait 2–10 s between attempts instead of retrying back-to-back.
- The Production badge was removed from the admin header; spacing and layout fixes across the admin UI.

## 0.1.0 — 2026-12-03
First pre-release (as SiteFerry).
- Pairing with one-time keys, owner approval, scoped/revocable HMAC-signed connections with replay protection and rate limits.
- Push / pull / clone of database tables and wp-content roots with selection and exclusions; local ↔ hosting via driver-initiated requests.
- Temp-table import with atomic swap; structured schema rebuild (no remote SQL); foreign keys; prefix changes.
- Serialization-safe URL replacement (no `unserialize()`), JSON and URL-encoded variants.
- Resumable budgeted jobs (browser, WP-Cron, WP-CLI) with write-ahead page tracking.
- Automatic verified backups, rollback, manual backups, restore, retention.
- Dry run with replacement preview and destination-only data warnings.
- Production approval by a second admin, typed confirmations, notifications.
- Environments by client/project, comparison, profiles with schedules, audit log.
- Content sync for posts/pages/CPT with conflict detection.
- Admin dashboard (beginner/advanced), WP-CLI, hooks.

### Security hardening (independent audit, see SECURITY_AUDIT.md)
- Fixed: rollback could reference the wrong backup id; a failed DB restore could be reported as restored.
- Fixed: restore jobs could bypass approval via `dry_run`; peers could flush backups via fake records and pruning.
- Content sync apply needs the typed destination domain.
- SiteCourier's own options are never exported; drop-ins, logs, caches and other backup plugins' files are never read or written remotely.
- SSRF: every A/AAAA address must be public; curl is pinned to the checked IP; responses capped at 16 MB.
- Replacer nesting bounded; job lock owner-checked; fixed-window rate limits; least-privilege default scopes; re-pairing onto an active connection refused; SQL error text kept local; case-insensitive guards.
