# Changelog

## 0.5.0 — 2026-12-25
Safer dry runs for live stores (TASKS.md Phase 14, items 1, 2, 3, 4 and 7; ADR-016). No database or protocol change.
- Orders: the dry run counts destination orders created after the source's latest order and suggests a files-only push or pull. New signed operations `orders_last` (`db:read`) and `orders_newer` (`db:write`). Order dates are not added to `info`, which needs no scope.
- Fix: `info` counted `wc_orders` whenever that table existed, so a store still using `shop_order` posts could report 0 orders and get no warning. The count now follows `woocommerce_custom_orders_table_enabled` and leaves out refunds, trash and drafts.
- The order warning appears only when `posts` or `wc_orders`, whichever is in use on the destination, is one of the migrated tables. The two order messages are now one.
- The dry run reports selected file roots that are not writable on the destination (`files_check`, `files:write`). It only reads permissions; a missing folder is judged by its nearest existing parent.
- Fix: listing or reading files no longer creates a missing root, so a dry run leaves `wp-content` untouched on both sites.
- Replacement preview: serialized examples are labelled; per table it reports how many sampled values are serialized and how many cannot be parsed.
- Wizard: "Live store" preset (themes and plugins, no database), marked as suggested when the destination has orders. It is never preselected.
- Admin UI: navigation grouped into Move, Safety and Setup (one Menu button on small screens); the Dashboard starts with "What do you want to do?"; Connect offers "Copy both ways", "Only copy from here" or single permissions; the wizard makes the dry run the main action, and a finished check leads straight to the confirm step if the selection is unchanged. Warnings come first on job pages; tables, samples, logs and server details are collapsed in Beginner mode and open in Advanced. Jobs and the event log share "Activity". All old `#/` addresses still work.
- Fix: radio buttons and checkboxes were squashed next to long labels on small screens; a finished dry run no longer shows progress bars at 0%.
- A peer without the `preflight` feature (0.4.1 and older) still works; the dry run names the checks it could not run.
- Tests: `OrderWarningTest`, `PreviewTest`, `FilesTest`, `tests/e2e/order_checks.sh`, `tests/e2e/compat_041.sh`, `tests/e2e/ui/live-store.spec.mjs`.

## 0.4.1 — 2026-12-22
- R-3: the file diff no longer holds the destination's whole file list in memory (about 400 MB for a million files, which made very large sites crash-loop). Both lists are split into up to 256 hash buckets on disk (about 2 MB each, filter `sitecourier_diff_bucket_bytes`) and compared one bucket pair at a time. The diff resumes across slices and after a crash: the transfer and delete lists are cut back to their saved lengths, so no file is lost or listed twice. Files are now sent in bucket order instead of listing order. Tests: `tests/unit/BucketDiffTest.php`, `tests/e2e/files_bucket.sh`.
- Sync: IDs inside post content are remapped (ADR-014 addendum). Covered: core `image`, `file`, `cover`, `video` and `audio` blocks (`id`), `media-text` (`mediaId`), `gallery` (`ids`), reusable blocks (`ref`) and `wp-image-N` classes. Blocks are found with core's block grammar and attributes read as JSON; only a block whose IDs change is re-encoded, with core's encoding. A reusable block maps when the destination has one with the same slug (reusable blocks themselves are still not synced). Unmapped IDs are reported, block the post as `post_content`, and are removed on acknowledgement; references to posts in the same apply are fixed by the second pass. Hashes zero the IDs and add the reference keys, so a remapped post compares equal. A 0.4.0 source sends no content references (no `cids` flag), so its content IDs are left as sent, not blocked or stripped. Posts without such IDs keep their hash; posts with them get a new one, so a post that already differed may show once as a conflict after the update.
- Tests: `SyncRefsTest` (10 tests), `tests/e2e/sync_v2.sh` (50 checks).

## 0.4.0 — 2026-12-22
Content sync rework and ID remapping (ADR-014), migration reliability, tables with generated columns (ADR-015), faster large migrations and a refined admin UI. Database schema version 3 (one new column on the jobs table, added on upgrade). Sync protocol v2 and generated-column migrations need 0.4.0 on both sites.
- Sync keys (S-1/M-4): hierarchical types are keyed by full path (`about/team|page`) through an own ancestor walk (no `get_page_uri` filter). A key held by two posts is reported as `ambiguous` and never acted on. `sync_put` refuses a slug that `sanitize_title()` would change and a key that does not match the post. Child pages are applied after their parents; a child whose parent is neither on the destination nor in the apply is skipped with a message.
- ID remapping: IDs travel as reference keys (`post:<key>`, `file:<_wp_attached_file>`), resolved by the destination. Covered: `post_parent`, the featured image, meta keys from the `sitecourier_sync_id_meta` filter (default `_product_image_gallery`) and ACF post_object, relationship, page_link, image, file and gallery fields, using the **destination's** ACF definitions. Values: an integer, a comma list or a flat serialized list (`SyncRefs`, no `unserialize()`). References to posts created in the same apply are fixed in a second pass. Hashes use reference keys, so remapped posts compare equal.
- Unmapped references: listed per post in the scan; the post is skipped unless the admin ticks it (`ack`), and then the unmapped values are cleared. Before, a missing featured image silently removed the destination's thumbnail.
- Backup (S-3): before the first change, the destination writes a snapshot of every touched post (fields, raw meta, terms, or "absent") to `backup/<key>/sync.json` and records a backup of kind `sync`, visible to the connection that made it. Restoring saves the current state as a new snapshot, then puts the old posts back and moves posts the sync created to Trash. Each `sync_put` runs in a transaction.
- Security (M-2): meta values holding serialized objects (`O:`/`C:`/`E:` anywhere in the value, also double-serialized, behind leading whitespace or with a signed length) are never stored from a peer and are listed in the scan and the result. With `DISALLOW_UNFILTERED_HTML`, synced content is filtered by kses.
- Compatibility: sync ops require `v: 2` and the `sync2` feature on both sides; a 0.3.x peer or driver gets "update to 0.4.0". The baseline moved to `sitecourier_sync2_<env>_<dir>`. A post written by an apply is recorded in the baseline even when the destination filtered or cleared part of it, so it is not proposed again.
- Admin UI: ambiguous and blocked posts cannot be ticked; posts with unmapped references start unticked with an explanation; the result shows the backup number, skipped posts, cleared references and fields not copied.
- Sync: a post the destination cannot move to Trash keeps its baseline and is reported as skipped, so it is proposed again next time.
- Tests: `tests/unit/SyncRefsTest.php`, `tests/e2e/sync_v2.sh` (33 checks, including an ACF relationship field remapped with the destination's definition).

Reliability (from the improvement audit):
- R-5: an import swaps the database first and installs files afterwards, so a crash can no longer leave new files with the old database. Resumes continue the file step.
- R-6: a restore that died right after its `RENAME` is recognised on retry (`restore_key`) and finished, instead of failing or restoring twice. Test: `tests/e2e/restore_crash.sh`.
- R-4: "Cancel" is refused only once the destination has actually been written; a job paused or cancelled from another tab while a step runs stays paused or cancelled.
- R-10: two jobs for one environment can no longer be created at the same moment (`GET_LOCK`).
- R-11: a page of rows that only partly reached a staged table re-copies that table instead of failing the job. Test: `tests/e2e/partial_page.sh`.
- R-7: zip export and import resume after a crash without writing rows twice. Test: `tests/e2e/archive_resume.sh`.
- R-8: a file copy that fails while its source still exists stops the job instead of being skipped.
- R-9: backup pruning never deletes manual or imported backups. R-12: finished jobs older than 180 days are cleaned up.
- The SiteFerry → SiteCourier table adoption resumes after a crash between its two steps. Test: `tests/e2e/adopt_crash.sh`.

Generated columns (ADR-015):
- Tables with generated (virtual or stored) columns now migrate, back up, export and import. The staged table is created `LIKE` the destination's own table, so the generated expression always comes from this site and never from the peer. Both sites must have exactly the same columns (names, order, types, nullability, generated flag); otherwise the job stops in preparation with the differing column. The check runs again just before the swap. Only real columns are sent. New remote op `db_check` (scope `db:write`) and feature `gencols`. Tests: `tests/unit/DataColumnsTest.php`, `tests/e2e/gencols.sh` (MariaDB 10.11 and MySQL 8.4).

Performance:
- The rows per request adapt to what the server manages (P-1). Tables over 500,000 rows on InnoDB use the server's row estimate in the plan, shown as "about N" (P-3, filter `sitecourier_exact_count_limit`). Tables without a primary key page by their first unique NOT NULL index (P-4). The job plan is stored in its own column and written only when it changes (P-7). File lists resume by byte offset instead of reading from the start (R-3). `sitecourier_db_version` is autoloaded (P-10).

Admin UI (refine, WordPress-native; `docs/REDESIGN_PLAN.md`, `docs/DESIGN_SYSTEM.md`):
- Accessibility: focus moves to the page heading on every screen change and the browser tab names the screen; a skip link; the wizard step is announced; error messages stay until dismissed and are announced as alerts; input borders now have 3.6:1 contrast.
- Source → destination picture on the Dashboard, on every wizard step, on the sync confirmation and on migration job pages; the destination is marked "Will be overwritten".
- Backups: the table fits at every width, shows 10 backups per page, and Restore is an outlined warning button whose dialog shows the backup's date and contents. Download, offsite copy, verify and delete are in a "More" menu. Environments, profiles and offsite storage rows use the same menu, so two red buttons never sit side by side. Roll back is an outlined warning button.
- Wizard: the review step says what will happen in plain sentences; tuning options sit under "Advanced options" (open in Advanced mode).
- Dashboard: one primary action for the last-used connection; at most 5 recent jobs and 3 errors.
- Tables become stacked cards below 782px. The admin script is split into `assets/core.js` (shared helpers) and `assets/admin.js` (screens). Test: `tests/e2e/ui/keyboard.spec.mjs`.

Docs: `docs/MULTISITE_FEASIBILITY.md` (report only; multisite stays blocked).

## 0.3.4 — 2026-12-21
Data-safety fixes from the improvement audit (`docs/IMPROVEMENT_AUDIT.md`). No database schema change.
- Fix (sync, Critical): `Sync::op_put` passed unslashed fields to `wp_insert_post()`/`wp_update_post()`, which unslash their input, so every backslash was lost (`{"a":"\u003cb"}` became `{"a":"u003cb"}`). Fields are now `wp_slash()`ed. Test: `tests/e2e/sync_safety.sh` (failed on 0.3.3).
- Fix (swap): this site's `sitecourier_*` options (and `blog_public`) are copied into the staged options table before the atomic `RENAME`, so a PHP death right after the swap can no longer leave the site without its site key and environment id (which made every stored connection secret unreadable). Row counts are no longer taken inside the swap window. A retried `db_swap` whose `RENAME` already ran finishes the post-swap steps instead of failing with "Staged table missing"; that backup is recorded as not verified. Restores carry the keys the same way. `op_db_swap` ignores client aborts. Test: `tests/e2e/swap_crash.sh` (kills PHP on the first query after `RENAME`).
- Fix (files): after a crash mid-unit, files already listed in `done.jsonl` were sent and listed again, and the install step stopped short: the last files were never installed while the job reported success (reproduced: 4400 of 20000 files missing). `done.jsonl` is now cut back to the length saved with the cursor. Test: `tests/e2e/files_resume.sh` (failed on 0.3.3).
- Mirror deletions are skipped for a root, with a job warning and a log entry, when the source could not read a folder or file (new `incomplete` flag in `files_manifest`), listed no files while the destination has some, or would delete more than half of the destination's files (and more than 100). Older peers without the flag are covered by the last two rules. Tests: `tests/unit/MirrorGuardTest.php`, `tests/e2e/mirror_guard.sh` (failed on 0.3.3).
- Sync: when either side's post list reaches 5000 (the list size), the scan no longer proposes deletions or "deleted on destination" conflicts from it and shows a warning; the sync screen now displays scan warnings. Test: `tests/e2e/sync_safety.sh`.
- Security: offsite storage addresses are checked like peers. Saving an S3 endpoint or WebDAV address that is private, reserved, cloud metadata or unresolvable is refused (unless listed in `SITECOURIER_ALLOWED_HOSTS`); every offsite request is resolved, checked and pinned (`RemoteClient::with_pin`), and only the fixed Google and Dropbox APIs may redirect. Test: `tests/e2e/offsite_ssrf.php`.
- Admin UI: the "missing scripts" fallback message no longer throws a ReferenceError.
- CI: `actions/upload-artifact@v7` (Node 24), `permissions: contents: read` for the build workflow, and the wordpress.org deploy action pinned to the 2.3.0 commit SHA because it receives the SVN credentials.
- Dev harness: `sc-webdav` added to `SITECOURIER_ALLOWED_HOSTS` for `tests/e2e/webdav.sh`.

## 0.3.3 — 2026-12-21
- Fix: on a site with Xdebug at its default settings, a serialized value nested more than about 200 levels deep stopped the migration with a fatal error. The URL rewriter now leaves values nested deeper than 128 levels unchanged and counts them as skipped, like other values it cannot parse.
- `languages/sitecourier.pot`: removed a stray tool message from the first line.

## 0.3.2 — 2026-12-15
WordPress.org review fixes (review of 0.3.1).
- Boot: nothing runs on `plugins_loaded` except hook registration. Schema upgrades run on `init`; cron events are created on activation and re-added only on wp-admin page loads. The cron interval label is translated only after `init`, so no "translation loaded too early" notice.
- Requirements: too old PHP (< 7.4) or WordPress (< 6.2), a missing OpenSSL/JSON extension or multisite now show an admin notice and load nothing, instead of a fatal error or `wp_die()` on activation. A missing ZipArchive or an unwritable storage folder show a warning.
- Admin CSS and JS load only on the SiteCourier screen (`admin_enqueue_scripts` with the screen's hook suffix).
- HTTP: every outbound request goes through the WordPress HTTP API. Single peer calls use `wp_safe_remote_post()`; parallel calls use core's Requests library (`Requests::request_multiple`). The DNS pin to the address that passed the SSRF check is kept by setting `CURLOPT_RESOLVE` on WordPress's own cURL handle (`http_api_curl`). A server without PHP cURL now refuses calls to sites outside `SITECOURIER_ALLOWED_HOSTS` with a clear message instead of connecting unpinned. Replies are capped at 16 MB.
- WebDAV uploads stream from the file through `wp_remote_request()` (memory stays flat for multi-GB backups); offsite responses are size-capped.
- Files: reads, writes, moves and deletes go through `WP_Filesystem` / `wp_delete_file()`. Streams remain only where a multi-GB file is read or written in pieces, each documented.
- Storage check fails closed: the folder counts as protected only on 401/403/404/410 without a redirect; anything else is "unknown" and shown as a warning. The cached result is tied to the folder path.
- Security: table definitions from backup archives and peers are rebuilt from whitelisted parts and run through `$wpdb->prepare()` (`%i`, `%d`, `%s`). Enum/set values with backslashes, control characters, oversize lists, generated columns, unknown types, engines, collations and foreign-key actions are refused. Safe under any `sql_mode`.
- Security: every query with a variable is prepared, including `RENAME TABLE`, `CREATE TABLE … LIKE`, `DROP TABLE` and all `SELECT`/`DELETE`/`INSERT` statements with table names (`%i`).
- Security: an archive is refused before extraction when its declared size does not fit on the disk; an entry larger than it declares is refused.
- REST: routes that read parameters declare `args` with sanitize/validate callbacks; responses send headers through `WP_REST_Server`.
- Uninstall also removes site transients and cron events.
- i18n: remaining user-facing strings are translatable; exception messages are escaped.
- Tests: new `tests/e2e/ddl.php`, `http.php`, `webdav.sh`, `archive_attacks.php`, `activation.sh` (clean WordPress + WooCommerce, PHP 7.4–8.4), `probe.sh`; unit test `StorageProbeTest`.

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
