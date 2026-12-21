# SiteCourier — WordPress migration plugin (own product)

## Stack
- WordPress plugin, PHP ≥ 7.4, WP 6.2+, GPL-2.0-or-later. Entry: `sitecourier.php`; code in `includes/`.
- Pre-release, submitted to wordpress.org (version in `readme.txt` and `sitecourier.php`).

## Commands
- Install: `composer install`
- Unit tests: `composer test`
- Local sites: `dev/setup.sh` (two WordPress sites in Docker, one-way networking); WP-CLI via `dev/wp a|b …`
- Seed data: `dev/wp b eval-file /var/www/html/wp-content/plugins/sitecourier/dev/seed.php`
- wordpress.org zip: `bin/build-wporg.sh`
- Branches: work on `develop` (CI tests + builds zips as artifacts); merging to `main` with a new `Version`
  releases it (`.github/workflows/release.yml`: wordpress.org SVN + GitHub release `v<version>`).
  Bump `sitecourier.php` Version, `readme.txt` Stable tag and `CHANGELOG.md` together.

## Project rules
- Read before design changes: `ARCHITECTURE.md`, `ARCHITECTURE_DECISIONS.md`, `THREAT_MODEL.md`, `SECURITY.md`.
- Security invariants: never `unserialize()` remote data; remote side never sends SQL; imports go to staging
  tables then one `RENAME`; every migration keeps a backup.
- WPCS style; escape output, sanitize input, nonces + capability checks on every action.
- wordpress.org review rules apply (no phoning home, no telemetry, prefixed names).
- Never edit by hand: `vendor/`, `build/`, `dist/`, `composer.lock`.

## Done means
- `composer test` passes; new behaviour has a unit test.
- Migration/backup change: run it end to end on the `dev/` sites (push, pull, rollback) and note it in `TESTING.md`.
- Release: `CHANGELOG.md` + `readme.txt` updated; `security-scan` then `/security-review`.

## Notes
- Work tracking: `TASKS.md`; `.orchestrate/` holds /orchestrate runs.
