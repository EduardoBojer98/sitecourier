# Changelog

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
