# Architecture Decision Records

Format: decision · alternatives · why.

## ADR-001 Plain PHP plugin, zero runtime dependencies
Alternatives: Composer libraries (phpseclib, Action Scheduler, a ZIP library).
Why: the plugin can read and replace a whole site; every dependency is attack surface and a supply-chain risk. PHP's `hash_hmac`, `random_bytes`, `openssl_*` and WordPress APIs cover everything needed. Dev-only tools (PHPUnit, PHPCS) live in `require-dev` and never ship.

## ADR-002 Minimum PHP 7.4, WordPress 6.2, MySQL 5.7 / MariaDB 10.3
Alternatives: PHP 8.1+.
Why: shared hosts still run 7.4; nothing we need requires 8.x. Tested in PHP 8.1 containers and linted on 7.4. Multisite is **not supported in v1** (activation is blocked network-wide).

## ADR-003 No build step for the admin UI (vanilla JS + CSS)
Alternatives: React/TypeScript via `@wordpress/scripts` or Vite.
Why: a build chain adds hundreds of npm packages for one admin screen; shipping readable source keeps the plugin auditable by its users (a stated goal). Uses `wp.apiFetch` from core. Revisit if the UI grows past what one module can hold.

## ADR-004 The reachable site is always the server; the driver is always the HTTP client
Alternatives: relay server, built-in tunnel, browser-mediated transfer.
Why: covers all required source/destination pairs (localhost included) with no third party and no inbound port. Relays would create a mandatory external service. Tunnels are documented as optional.

## ADR-005 Shared-secret HMAC request signing, secret chosen by the requester and approved by the owner
Alternatives: WordPress Application Passwords; asymmetric keys (sodium/ECDH); OAuth.
Why: Application Passwords grant a full user session and ride on Basic auth; we need scoped, revocable, machine-only access. `ext-sodium` is missing on some hosts. HMAC-SHA256 with `hash_equals`, timestamps and a nonce table is a standard construction (no custom crypto). The secret travels once, over HTTPS, inside the pairing request and is useless until the owner approves.

## ADR-006 Secrets encrypted at rest with AES-256-GCM, key derived from WordPress salts
Why: protects secrets in DB dumps/backups that leave the server without wp-config. Consequence (documented): rotating `AUTH_KEY`/`SECURE_AUTH_KEY` breaks connections; re-pair.

## ADR-007 No SQL dumps; structured schema + JSON rows + temp tables + atomic RENAME
Alternatives: mysqldump/SQL file import (Duplicator/AIOWPM style).
Why: executing SQL from another server is remote code execution by another name. Structured schema lets the receiver build DDL from validated parts; rows go through prepared inserts. Temp tables + one `RENAME TABLE` statement mean a failed import never touches live tables, and the renamed originals are a free, instant backup.

## ADR-008 No archives; per-file chunked transfer with manifests
Alternatives: ZIP/custom archive.
Why: removes ZIP-slip, zip-bomb and big-archive memory issues; per-file manifests make resume and diffing natural. Cost: more HTTP requests (mitigated by batching small files).

## ADR-009 Own serialized-string walker instead of `unserialize()`
Alternatives: `unserialize()` + recursive replace + `serialize()` (WP-CLI approach).
Why: rows can come from a remote site; `unserialize()` on untrusted data allows object injection. A tokenizer that only rewrites string tokens and their byte lengths is safe and preserves unknown classes byte-for-byte.

## ADR-010 Job runner on own table, ticked by browser, WP-Cron and WP-CLI
Alternatives: Action Scheduler; long requests.
Why: no dependency; short budgeted steps survive shared hosting limits; three tick sources share one engine.

## ADR-011 Capability `manage_options` (filterable via `sitecourier_capability`), enforced in every route callback
Why: spec requires administrators only; a dedicated custom cap would need role management UI. Every admin route uses one `permission_callback`; remote routes never accept cookie auth.

## ADR-012 Test harness: Docker Compose with two real WordPress sites
Why: honest end-to-end evidence. `site-b` plays "local": it can reach `site-a` but `site-a` cannot reach it. Plain HTTP + private Docker IPs are allowed there only via `SITECOURIER_ALLOWED_HOSTS` in the harness wp-config.

## ADR-013 Synchronization scoped to posts/pages/CPT content with conflict detection
Why: generic bidirectional DB sync is unsafe (IDs, WooCommerce orders). v1 supports a clearly defined subset and warns elsewhere.

## ADR-014 Sync v2: path keys, ID remapping by reference keys, snapshot backup (0.4.0)
Context: the 2026-12-21 audit (S-1, S-3, M-2, remapping item). Owner decisions of 2026-12-22.
- **Keys.** Hierarchical types use the full page path (`about/team|page`), others `slug|type`. A key held by more than one post is *ambiguous*: shown in the scan, never acted on. A slug that `sanitize_title` would change is refused.
- **References, not IDs.** IDs are never sent as meaning. Each side turns its own IDs into reference keys: a post's sync key, or `file:<_wp_attached_file>` for attachments. The destination turns them back into its own IDs. Covered: `post_parent`, the featured image, meta keys in the allow-list `sitecourier_sync_id_meta` (filter, on the destination), and ACF fields whose **destination** definition is post_object, relationship, page_link, image, file or gallery. Values handled: an integer, a comma list, or a flat serialized list of integers. Any other shape counts as unmapped. Hashes use the reference keys, so a remapped post compares equal on both sides.
- **Fail closed.** A reference with no match on the destination makes the item *needs attention*. Apply skips it unless the admin ticks it; then the unmapped values are cleared, never left pointing at a wrong post. References to posts created in the same apply are resolved in a second pass.
- **Backup.** Before the first change, the destination writes a snapshot of every touched key (post row, raw meta, terms, or "absent") to `backup/<key>/sync.json` and records a backup of kind `sync`. Restore saves the current state of the same keys as a new snapshot first, then puts the old posts back and trashes posts the sync created.
- **Peer content.** Meta values containing a serialized object (`O:`/`C:`) are not copied and are listed in the scan. With `DISALLOW_UNFILTERED_HTML`, the content goes through kses like any editor save.
- **Compatibility.** The sync ops require protocol field `v: 2` and the `sync2` feature on both sides. A 0.3.x peer gets "update SiteCourier to 0.4.0" in both directions. Migrations are unaffected. The baseline moves to `sitecourier_sync2_<env>_<dir>`, so the first 0.4.0 scan treats every item as never synced (newer side wins, otherwise conflict).
Alternatives: copying the posts tables as the backup (slow, and a restore undoes unrelated edits); a 0.3.x fallback (keeps the ambiguity bug, doubles the test matrix); keeping source IDs when unmapped (silently wrong links).

## ADR-015 Generated columns: destination's own definition, exact column match (0.4.0)
Context: audit item 4. Tables with generated (virtual/stored) columns were refused, mid-transfer, and manual backups of them failed.
- **No peer DDL for these tables.** A generation expression is SQL, and the remote side never supplies SQL. When a staged table has a generated column, the destination creates it with `CREATE TABLE … LIKE` its **own live table**, so the expressions are the destination's. Tables without generated columns keep the rebuilt-from-whitelist DDL (ADR-004).
- **Exact match or refuse.** The destination compares its live table with the source schema: column names and order, types (ENUM/SET members included; integer display widths ignored, as MySQL 8 drops them), nullability, and which columns are generated. Any difference refuses the table with the reason. WordPress runs non-strict sessions, so a narrower column would truncate silently while the row count still matched.
- **Values.** Generated values are never sent or inserted; the database computes them. Rows are trimmed to data columns on the job runner (`Db::data_columns`), so an older source needs no change.
- **Checks.** A preflight op (`db_check`, feature `gencols`) runs during prepare, so a mismatch fails before any data moves; a destination without the feature gets "update SiteCourier". The fingerprint is checked again right before the swap. `LIKE` copies indexes but not foreign keys; the plan warns about it.
- **Zip archives** use the same rule against the importing site's live table; a backup of a table that no longer exists or no longer matches is refused for that table.
Alternatives: sending the expression and validating it (an SQL parser in PHP, a large attack surface); dropping generated columns (changes the destination's schema and breaks the plugin that owns it).
