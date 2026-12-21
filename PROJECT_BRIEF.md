# SiteCourier — Project Brief

**Vision.** A free, open-source, self-hosted WordPress migration and environment manager: beginner-simple, developer-grade, security-first. No account, no telemetry, no external service.

**Audience.** Beginners who need to clone or move a site in a few clicks; developers and agencies who manage many environments per client.

**Scope (v1).**
- Pair sites with one-time code + owner approval; scoped, revocable, signed connections.
- Environments grouped by client/project, typed (local/dev/staging/production/custom).
- Push, pull, clone; selective DB tables, uploads, themes, plugins, mu-plugins, languages; exclusions.
- Serialized-safe URL replacement with preview; different table prefixes.
- Resumable chunked engine (browser, WP-Cron, WP-CLI), dry run, automatic verified backup, rollback, history, audit log.
- Saved profiles with schedules; production protection and optional second-admin approval; notifications.
- Narrow content sync (posts/pages/CPT) with conflict detection.
- WP-CLI and hooks.
- Added after v1 planning: portable and encrypted backup zips, offsite copies (Google Drive, Dropbox, S3-compatible, WebDAV), find and replace, leave-out options.

**Out of scope (v1).** Multisite; relay server; telemetry; white-label UI (prepared via filters only).

**Distribution.** wordpress.org (`sitecourier`, approved 2026-12-20) and GitHub releases.

**Requirements source.** `master-prompt.md` (kept out of the release package).
