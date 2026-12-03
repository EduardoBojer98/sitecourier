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
