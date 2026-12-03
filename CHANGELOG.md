# Changelog

## 0.1.0 — unreleased
First pre-release.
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
- SiteFerry's own options are never exported; drop-ins, logs, caches and other backup plugins' files are never read or written remotely.
- SSRF: every A/AAAA address must be public; curl is pinned to the checked IP; responses capped at 16 MB.
- Replacer nesting bounded; job lock owner-checked; fixed-window rate limits; least-privilege default scopes; re-pairing onto an active connection refused; SQL error text kept local; case-insensitive guards.
