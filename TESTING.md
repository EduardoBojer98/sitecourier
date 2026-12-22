# Testing

## 0.4.0 — runs of 2026-12-22 (branch `feature/0.4.0-sync`)

Same `dev/` harness. Content sync only; migrations are unchanged.

| Suite | Command | What it proves | Result |
|---|---|---|---|
| ID codec | `composer test` (`SyncRefsTest`) | Integers, comma lists and flat serialized lists are read and rewritten with correct `s:N:` lengths (the result unserializes in the test); other shapes are unsupported; objects, enums and custom-serialized payloads are detected, also double-serialized | **5 tests** |
| Sync v2 | `bash tests/e2e/sync_v2.sh` | Two child pages called "team" under different parents get their own keys and content. A key held twice on the destination is ambiguous and left alone. An allow-listed ID field and a serialized ID list are remapped to A's IDs, also when the target is created in the same apply (second pass). An unmapped reference is reported, blocks the post, and is cleared after acknowledgement. A child whose parent is not synced is skipped. Object meta is not stored and is reported. Remapped posts compare equal afterwards. Each apply makes a `sync` backup on A; restoring it puts the old content back and moves posts the sync created to Trash. kses runs under `DISALLOW_UNFILTERED_HTML`. A 0.3.x-style call and a path key on a non-hierarchical type are refused. A post pointing at a target that gets skipped is written once with the reference cleared. Parent and child deleted together both reach Trash | **32/32** (run twice in a row) |
| Pull direction | inline on B | A post pulled from A arrives with B's URLs; B records a `sync` backup | pass |
| Regression | `composer test`, `sync.sh`, `sync_safety.sh`, `rollback.sh`, `pull.sh`, `security.sh`, `audit.php` | Existing behaviour after the rework | **66 tests OK**, **12/12**, **7/7**, **10/10**, **10/10**, **36/36**, all PASS |

Review: an independent reviewer requested changes (five should-fix items: the second-pass baseline, the trash and restore order, a partial restore reported as done, the key check on non-hierarchical types, and an open transaction on exceptions). All five were fixed with new e2e cases, and a second review approved.

Not run: a real ACF install (the ACF path reads `acf_get_field_groups()` / `acf_get_fields()`; the allow-list path is covered), the browser UI for the new scan notes, MySQL 8.

## 0.3.4 — runs of 2026-12-21/22

Run on the final 0.3.4 code unless noted. Harness: same `dev/` stack (WordPress 7.2, PHP 8.1, MariaDB 10.11). Each new suite was also run against the 0.3.3 code first and failed there, except `swap_crash` (the red run would wipe site A's keys and break the harness pairing, so it was skipped deliberately).

### New tests for the 0.3.4 fixes
| Suite | Command | What it proves | 0.3.3 | 0.3.4 |
|---|---|---|---|---|
| Sync byte-for-byte | `bash tests/e2e/sync_safety.sh` | Synced post content and meta with backslashes (`\u003c` in block attributes, `C:\path`) arrive unchanged; sync over 5000 posts proposes no deletions and returns a warning; below the cap deletions still work | FAIL | **7/7** |
| Swap crash window | `bash tests/e2e/swap_crash.sh` | PHP is killed on the first query after the `RENAME`. Afterwards the site still has its SiteCourier keys and connections, a retried swap finishes, the backup is recorded (not verified), and restore works | skipped | **7/7** |
| File resume | `bash tests/e2e/files_resume.sh` | 20,000 files; the job is killed after `done.jsonl` was written but before the cursor was saved. The resumed job copies all 20,000 files | FAIL (15,600/20,000, job "completed") | **5/5** |
| Mirror guard | `bash tests/e2e/mirror_guard.sh` | Mirror deletes nothing when the source listing is incomplete, empty, or would delete more than half the destination; normal mirror deletions still happen and go into the backup | 4 pass / 3 fail | **7/7** |
| Mirror rule | `composer test` (`MirrorGuardTest`) | Unit cases for `Jobs::mirror_refusal` | — | **4 tests** |
| Offsite SSRF | `dev/wp a eval-file …/tests/e2e/offsite_ssrf.php` | S3 endpoint and WebDAV address on private, loopback, link-local and metadata hosts are refused on save and on request; allow-listed hosts work; requests are pinned | — | **7/7** |

### Regression
| Suite | Result |
|---|---|
| `composer test` | **61 tests, 246 assertions, OK** |
| pull, rollback (rerun after the last `Db.php` change) | **10/10**, **10/10** |
| scenarios | **39/39** (run before the final `swapped_already` count check) |
| sync | **12/12** |
| security · resume · leaveout · replace · chunked_import | **36/36** · **5/5** · **20/20** · **28/28** · **31/31** |
| archive_crypto · isolation · hygiene · storage | **25/25** · **28/28** · **13/13** · **7/7** |
| ddl.php · http.php · archive_attacks.php · audit.php | **56/56** · **23/23** · **21/21** · all PASS |
| webdav | **5/5** |
| compat_031 with `OLD_REF=v0.3.3` (a 0.3.3 zip imports with 0.3.4) | **6/6** |
| UI smoke (Playwright, 1280 and 375 px) | **7 passed**, 1 skipped (core-screen test runs once) |
| `php -l` on every PHP file, `node --check assets/admin.js`, `bash -n` on every e2e script | clean |

`compat_031.sh` needs a WP-CLI phar (`WPCLI_PHAR=…`); one can be copied out of the local `wordpress:cli` image with `docker run --rm --entrypoint cat wordpress:cli-php8.1 /usr/local/bin/wp > wp-cli.phar`.

Not run for 0.3.4: Plugin Check, the Playground run, the activation matrix, MySQL 8 (the harness is MariaDB only).

Screenshots in `.wordpress-org/` were retaken on a throwaway copy of the harness (sites renamed "Acme Local" / "Acme Staging", seed data, one dry run, one push, one manual backup) with `tests/e2e/ui/screenshots.mjs 2`.

## 0.3.2 — runs of 2026-12-15/16

Everything below was run on the final 0.3.2 code. Raw output is kept in the working copy under `.orchestrate/evidence/`; it is not committed. Harness: WordPress 7.2, PHP 8.1.34, MariaDB 10.11.20 (`dev/`).

### New tests for the review fixes
| Suite | Command | What it proves | Result |
|---|---|---|---|
| DDL builder | `dev/wp a eval-file …/tests/e2e/ddl.php` | Hostile archive/peer schemas, run under the default `sql_mode` and under `NO_BACKSLASH_ESCAPES`, are all refused, and no extra table or statement runs. The payloads cover: the reported `\'` enum, backslashes, NUL and newline, a 2000-value enum, a 65-value set, trailing garbage, backtick/comment/`;` in names, charset clauses, generated columns, default injection and bad index names. Legitimate types are kept exactly: unicode, doubled quotes, unsigned zerofill and decimal. Real core tables round-trip with identical columns and indexes. 0.3.1 failed 5 of these checks | **56/56** |
| Hostile archives | `dev/wp a eval-file …/tests/e2e/archive_attacks.php` | Through the real import job: traversal and absolute paths are skipped and nothing is written outside the backup. A symlink entry becomes a plain file. `.php` and `.htaccess` are stored non-executable. The injected schema fails with no new table. An entry bigger than it declares is refused, after at most declared+1 bytes are written. A declared size over the free disk is refused before extraction. A file never replaces a folder or empties a symlinked folder | **21/21** |
| 0.3.1 archive | `tests/e2e/compat_031.sh` | A zip exported by 0.3.1 (`main`) imports with 0.3.2 on a clean site. The import is verified, the structure is identical, and quote/backslash/unicode values are intact | **6/6** |
| HTTP | `dev/wp a eval-file …/tests/e2e/http.php` | A peer request is pinned to a checked public IP, seen through `requests-curl.after_request`. A wrong `CURLOPT_RESOLVE` overrides DNS. Private, reserved and metadata addresses are refused. Pin hooks are removed after each request. Without cURL, a pinned request is refused before any socket opens; allow-listed peers still work. `call_many` pins every parallel handle. With `WP_PROXY_*` set, a pinned call still connects directly to the checked IP | **23/23** |
| WebDAV stream | `tests/e2e/webdav.sh` | A 1 GB file goes up through `wp_remote_request()` + `http_api_curl` at `memory_limit=128M`. Server size and sha256 match; extra peak memory is 0 MB | **5/5** |
| Storage probe | `composer test` (`StorageProbeTest`), `tests/e2e/probe.sh` | Only 401/403/404/410 without a redirect counts as protected. 3xx, 5xx, transport errors and a 200 without the token are "unknown"; the token means "public". On Apache: real 403, a served folder, a 302 to the login page, a 503. 0.3.1 failed 7 unit tests and errored on 1 | **10/10**, **9/9** |
| Clean activation matrix | `PHP_TAG=… WP_VERSION=… WC_VERSION=… tests/e2e/activation.sh` | Fresh WordPress with `WP_DEBUG`, `WP_DEBUG_LOG`, `WP_DEBUG_DISPLAY` and `SCRIPT_DEBUG` on, plus WooCommerce. Steps: activate (no output), cron scheduled, 6 tables, deactivate clears cron and stays cleared, reactivate, then front, wp-admin, plugins, SiteCourier, wp-cron and REST pages. Uninstall leaves no tables, options, transients, cron or storage. `debug.log` is checked | see below |
| UI | `cd tests/e2e/ui && npx playwright test` | Every SiteCourier screen, a job detail and the migrate wizard at 1280 px and 375 px with no console errors. Core screens (Dashboard, Posts, Settings, Plugins) load no SiteCourier CSS/JS, and their computed styles are identical with the plugin active and inactive | **7 passed** (1 skipped: the core-screen test runs once) |
| Playground | WordPress Playground CLI, built zip, PHP 8.3, latest WordPress, `WP_DEBUG` on, Plugin Check installed | Plugin active; all 11 screens clicked; no console or PHP messages | **0 errors** |
| Plugin Check | `wp plugin check sitecourier --include-experimental` with runtime checks, on `dist/sitecourier-0.3.2-wporg.zip` (Plugin Check 2.2.0, PHP 8.3, WP 7.2) | 0 errors. 149 warnings, all about database access: direct queries and no caching on the plugin's own tables (job state and locks must be read fresh), schema changes (its own `CREATE`/`DROP`/`RENAME`), `exclude` and meta queries | **0 errors** |

Activation matrix, rerun on the final commit `262819d` (WooCommerce latest = 11.3.2; WordPress 6.2 uses WooCommerce 7.8.2, the last release supporting 6.2):

| PHP | WordPress | Result | Lines from SiteCourier in `debug.log` | Other failures |
|---|---|---|---|---|
| 8.1 | 7.2 | **23/23** | 0 | — |
| 8.3 | 7.2 | **23/23** | 0 | — |
| 8.4 | 7.2 | **23/23** | 0 | — |
| 7.4 | 6.2 | **23/23** | 0 | — |
| 7.4 | 7.2 | 21/23 | 0 | WooCommerce 11.3.2 uses the PHP 8-only `FILTER_VALIDATE_BOOL` (warnings from `WCAdminHelper.php` in the front page and `debug.log`) |
| 8.1 | 6.2 | 22/23 | 0 | One WooCommerce 7.8.2 deprecation (`DataSourcePoller.php`) |
| 8.3 | 6.2 | 15/22 | 0 | WordPress 6.2 predates PHP 8.3: core and WooCommerce deprecations are shown in every page and in JSON. 2453 log lines, none from SiteCourier |
| 8.4 | 6.2 | 15/22 | 0 | Same as 8.3 (core `wp_getimagesize()` nullable deprecation and others) |

Second pass with the WooCommerce version AC9 asks for. 8.2.5 is the newest WooCommerce that supports WordPress 6.2; 9.2.5 is the last before WooCommerce started using `FILTER_VALIDATE_BOOL`:

| PHP | WordPress | WooCommerce | Result | Lines from SiteCourier | Other messages |
|---|---|---|---|---|---|
| 7.4 | 6.2 | 8.2.5 | **23/23** | 0 | — |
| 8.1 | 6.2 | 8.2.5 | 22/23 | 0 | WooCommerce's own `DataSourcePoller.php:138` deprecation in `debug.log` |
| 8.3 | 6.2 | 8.2.5 | 20/22 | 0 | WordPress 6.2 predates PHP 8.3: 7 core/WooCommerce lines |
| 8.4 | 6.2 | 8.2.5 | 17/22 | 0 | Core `wp_getimagesize()` nullable deprecation printed before headers; 1063 core/WooCommerce lines |
| 7.4 | 7.2 | 9.2.5 | 15/23 | 0 | WooCommerce 9.2.5 triggers WordPress's "translation loaded too early" notice for its own domain, then "headers already sent" warnings. Newer WooCommerce uses the PHP 8-only constant instead |

So SiteCourier logs nothing anywhere. A strictly empty `debug.log` with WooCommerce active is not reachable on PHP 8.1 + WordPress 6.2 or on PHP 7.4 + latest WordPress, because of WooCommerce's own messages. Without WooCommerce, these combinations were not run.

### Existing suites, rerun on 0.3.2
| Suite | Result |
|---|---|
| pull, rollback, resume, security, sync, scenarios | **10/10, 10/10, 5/5, 36/36, 12/12, 39/39** |
| leaveout, replace, chunked_import, archive_crypto, isolation, hygiene, storage | **20/20, 28/28, 31/31, 25/25, 28/28, 13/13, 7/7** |
| audit.php | **3/3** |
| Unit (`composer test`) | **55/55** (236 assertions) |
| Static | `php -l` (39 files), `node --check`, `bash -n`, `composer audit`: clean. semgrep `p/php`: 0 findings. gitleaks (working tree and history): no leaks |
| PHPCS (WordPress-Extra + Docs + PHPCompatibilityWP 7.4-) | No security, SQL, escaping, nonce, sanitization, filesystem or PHP-compatibility findings left. The remainder is doc comments (missing `@param`, file comments), WordPress file-naming for PSR-4 class files, short ternaries, Yoda conditions and `count()` in loop conditions |

The security suite briefly showed 12 admin routes answering 400 (not 401/403) to unauthorized users. Fields marked `required` in the new REST args are validated before `permission_callback`. No callback ran, but the routes no longer mark fields as required; the callbacks refuse missing values themselves.

### Not tested in 0.3.2
- Re-timing the 200k-row push (21 s in 0.3.0); `resume.sh` still moves about 205k rows correctly.
- nginx without rules for the storage probe (the harness is Apache).
- MySQL 5.7/8.x (MariaDB 10.11 only), `open_basedir`, `WP_PROXY_*` proxies, a self-signed TLS peer, a read-only or full disk, files over 4 GB, `DISABLE_WP_CRON`, `max_execution_time=30`, `memory_limit=64M` for whole jobs, sites in subdirectories, http↔https, two admins at once.
- S3, Google Drive and Dropbox against the real services; only WebDAV was run (local rclone server).
- A live DNS-rebinding attack: the pin is proven by checking which IP each connection actually used and by a forced `CURLOPT_RESOLVE`, not by a rebinding DNS server.

## 0.3.0 and earlier — runs of 2026-12-03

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
for t in pull rollback resume security sync scenarios hygiene archive_crypto leaveout chunked_import replace isolation storage; do tests/e2e/$t.sh; done
```
The other suites need their own setup; the commands are in the tables above. `composer test` also runs in CI on every push to `develop` and `main`.

## Not tested
- Real third-party hosting (cPanel, Plesk, managed WordPress), and HTTPS between peers (the harness uses HTTP on allow-listed hosts).
- DNS pinning against a live rebinding attack: allow-listed harness hosts skip it.
- MySQL 5.7/8.0. Migrations on PHP 7.4 and WordPress 6.2: those only ran the activation matrix.
- Multisite (refused by design). Case-insensitive filesystems.
