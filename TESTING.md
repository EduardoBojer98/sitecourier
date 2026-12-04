# Testing

All results below come from real runs on 2026-12-03, after the security fixes in `SECURITY_AUDIT.md`. Nothing here is estimated.

## Environment
| | |
|---|---|
| Harness | `dev/docker-compose.yml`: two WordPress sites, each with its own MariaDB |
| Site A ("hosting") | `sitea.localtest.me:8081`, table prefix `wp_`, network `net-a` |
| Site B ("local") | `siteb.localtest.me:8082`, table prefix `bx_`, network `net-b`. B reaches A through an nginx gateway; **A cannot reach B** (like a laptop behind NAT) |
| Software | WordPress 6.7.2, PHP 8.1.32 (Apache), MariaDB 10.11.20, WP-CLI |
| Unit tests | PHPUnit 9.6 in `composer:2` (PHP 8.x), WordPress functions stubbed |
| Seed data | `dev/seed.php`. **Posts and options:** 30 posts, serialized and JSON options, FK parent/child tables. **Edge-case tables:** a table without a primary key, and a 200,000-row table (`bx_seed_big`, about 45 MB). **Files:** 40 files plus a 9 MB binary |

## Results
| Suite | Command | What it proves | Result |
|---|---|---|---|
| Unit | `composer test` | Replacer: nested, double-serialized, JSON and URL-encoded values, boundaries, depth bound. Path safety, crypto, signatures, identifiers, public-IP checks | **38/38** (90 assertions) |
| Pull (hosting → local) | `tests/e2e/pull.sh` | A cannot resolve B. B pulls DB and uploads. Serialized option and post content rewritten to B's URL. `wp_`→`bx_` prefix keys rewritten. The plugin stays active and the connection survives. A local backup is made and retention is applied | **10/10** |
| Push + rollback | `tests/e2e/rollback.sh` | Push replaces A's content and files. A-only files are kept unless mirror is on. Rollback restores posts and files exactly and removes files the push created. Home URL is unchanged. A pre-restore backup is recorded | **10/10** |
| Resume after kill | `tests/e2e/resume.sh` | Kill the CLI process mid-transfer (10-row batches, about 205k rows), wait for the stale lock to expire, resume. Exact parent and child counts, no duplicate keys | **5/5** |
| Security | `tests/e2e/security.sh` (`authz.php` + `attacks.php`) | **Authorization:** all admin routes refused for anonymous, subscriber and editor users (99 calls). **Request tampering:** forged, replayed, re-routed, re-bodied, expired or unknown-key requests are refused. **Injection:** path traversal, symlink, DDL/type injection and evil defaults are refused, as are mixed-case SiteCourier tables. **Data exposure:** SiteCourier options are not exported; drop-in writes and debug.log reads are refused; no SQL detail is returned in errors. Bodies over 8 MB are refused | **36/36** |
| Sync | `tests/e2e/sync.sh` | Create, update, conflict, move to Trash, destination-only edits untouched, baseline. Apply requires the typed domain; the scan token is single-use | **12/12** |
| Scenarios | `tests/e2e/scenarios.sh` | **Migrations:** dry run changes nothing; themes-only, plugins-only (not auto-activated), single-table, mirror with deletions. **Backups:** manual backup and restore. **Connections:** codes burn after 5 tries; re-pairing onto an active connection is refused; read-only scopes enforced; pending until approved; revoked and expired codes refused. **Approvals:** production push waits for a second admin and the creator cannot self-approve; typed confirmation is enforced on the server. **Schedules:** a due profile starts and finishes | **39/39** |
| Audit regressions | `wp eval-file tests/e2e/audit.php` | `Backups::record` returns the backup id; a restore cannot be a dry run; a failed restore leaves the backup available | **3/3** |
| Large table | push of `bx_seed_big` | 200k rows / about 45 MB, correct serialized replacement | 21 s |
| Release zip | `git archive` → fresh WordPress install | Installs and activates; uninstall leaves no tables, options or storage. Storage dir returns 403 over HTTP (Apache) | pass |
| Static | `php -l`, `node --check`, semgrep (`p/php`, `p/secrets`), `gitleaks detect`, `composer audit` | | clean |
| UI | Browser (desktop and 375 px) | Dashboard, migration wizard, dry-run job page, connect page | checked; other views not clicked through |

### Notes from this run
- Some e2e scripts were not idempotent: the rollback and pull markers built up across runs, and the pull test assumed a single backup existed. They were fixed to clean up first; these were test bugs, not engine bugs.
- The scenarios suite was updated for two deliberate security changes:
  - an active connection must be revoked before the same site can pair again;
  - `wp sitecourier key` with no `--scopes` now grants read-only access.
- After the last pull-only change (retention applied on the driver's own pull), pull, rollback and scenarios were rerun. Resume, security and sync were not rerun after it, because the change does not affect them.

## Run it yourself
```bash
dev/setup.sh                       # start both sites
dev/wp b eval-file /var/www/html/wp-content/plugins/sitecourier/dev/seed.php
# pair B to A with full scopes (environment #1 on B), then:
for t in pull rollback resume security sync scenarios; do tests/e2e/$t.sh; done
```

## Not tested
- Real third-party hosting (cPanel, Plesk, managed WordPress), and HTTPS between peers (the harness uses HTTP on allow-listed hosts).
- DNS pinning against a live rebinding attack: allow-listed harness hosts skip it.
- MySQL 5.7/8.0, PHP 7.4 and older WordPress at runtime (unit tests only on PHP 8.x).
- Multisite (refused by design). Case-insensitive filesystems.
- Admin UI views beyond those listed above.
