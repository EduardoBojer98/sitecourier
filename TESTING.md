# Testing

## 0.5.0 — order and folder checks, preview counts, "Live store", runs of 2026-12-25

`dev/` harness (MariaDB 10.11) plus throwaway copies of it (`COMPOSE_PROJECT_NAME`, no host ports), one of them on MySQL 8.4.13 and one with the real WooCommerce 9.6.2.

| Suite | Command | What it proves | Result |
|---|---|---|---|
| Unit | `composer test` (`OrderWarningTest`, `PreviewTest`, `FilesTest`) | Warning wording and table selection, preview labels and counts, folder checks | **82 tests, 347 assertions OK** |
| Orders and folders | `bash tests/e2e/order_checks.sh` | Both order storages: newer orders, equal totals with newer orders, no orders on either side, no WooCommerce; no warning unless a selected table holds the orders; unwritable folders named; tables, options and files of both sites equal before and after a dry run | **28/28** on MariaDB, on MySQL 8.4 and with WooCommerce 9.6.2 |
| 0.4.1 on the other side | `bash tests/e2e/compat_041.sh` | Push and pull, dry and real, each side old in turn; the 0.5.0 side says which check could not run | **16/16** (A old), **12/12** (B old) |
| Permissions | `bash tests/e2e/security.sh` | Adds: each new operation is refused without its scope and with bad arguments | **45/45** on MariaDB and MySQL 8.4 |
| Browser | `cd tests/e2e/ui && npx playwright test live-store smoke keyboard` | "Live store" suggested, never preselected, sends themes and plugins only; report labels; 1280 and 375 px, no console errors | **18/18** |
| Regression | the other suites | pull 10/10, rollback 10/10 (both also on MySQL 8.4), resume 5/5, scenarios 39/39, leaveout 20/20, mirror_guard 7/7, files_resume 5/5, files_bucket 17/17, gencols 21/21, replace 28/28, sync 12/12, sync_v2 51/51, sync_safety 7/7, swap_crash 7/7, review_fixes 8/8, hygiene 13/13, isolation 28/28 | all pass |

Admin screens after the redesign (same day): `npx playwright test live-store smoke keyboard` **18/18** at 1280 and 375 px, now also covering the Menu button and "Continue to confirm". Checked by eye in both modes: every screen, the four wizard steps, a finished check, a completed and a cancelled job, first use and a pending connection request (the last two with a mocked status reply). No console errors, no sideways scrolling.

Release checks (same day): static security review of the full 0.5.0 diff, including the redesign: no High or Medium. `security-scan`: no findings. Plugin Check 2.2.0 on the wordpress.org zip: 3 errors, all on the constant `COMMIT`/`ROLLBACK` query in `Sync.php` (false positives, same code as 0.4.1), and 168 database/performance warnings.

Found by review and fixed: the order count compared a date with an empty string, which MySQL 8 refuses (error 1525), so the warning was missing there. MariaDB accepts it.

Runs that failed for reasons outside the plugin: one browser run while other Docker stacks were changing the network (`ERR_NETWORK_CHANGED`), and one "B unchanged" check with WooCommerce, whose own set-up and job queue write to the database (shown by a control run without a dry run). The fixture now ignores WooCommerce's job queue.

Not run for 0.5.0: MySQL 5.7/8.0, a store with real orders placed through checkout, real hosting, a folder on a read-only mount.

## 0.4.1 — R-3 disk-bucketed file diff, runs of 2026-12-22

Same `dev/` harness (MariaDB 10.11), run as a separate compose project (`COMPOSE_PROJECT_NAME=scr3`, an override without the host ports) from the worktree, so it did not touch the shared `dev` stack. Fresh install, `dev/seed.php` on B, B paired to A with full scopes.

| Suite | Command | What it proves | Result |
|---|---|---|---|
| Bucket diff | `composer test` (`BucketDiffTest`) | Splitting both lists into 2, 7 or 64 buckets gives the same files to send, files to delete and counts as one bucket (the old whole-list diff); a numeric path stays a string; a missing list or a bad line is empty, not an error | **2 tests**; whole run **70 tests, 302 assertions OK** |
| Bucketed diff, big site | `bash tests/e2e/files_bucket.sh` | 200,000 identical files on both sites (same size and mtime), 1,000 changed and 50 new theme files on B; 64 KB buckets. The push is killed after a state was saved in the middle of the diff (uploads done) and after the themes lines were written but not saved. The resumed job writes each changed file to `todo.jsonl` exactly once (1,050 lines), sends exactly 1,050 files, and leaves A with all 200,000 files and B's contents; bucket files are removed. Peak memory added by the diff: **0 MB** in buckets (below the listing peak) against **89 MB** with one bucket (the pre-R-3 behaviour) | **17/17** |
| Regression | `files_resume.sh`, `mirror_guard.sh`, `scenarios.sh`, `pull.sh`, `rollback.sh` | Resume after a kill mid-transfer, the mirror guard and mirror deletions, all migration scenarios, pull and rollback on the new diff | **5/5**, **7/7**, **39/39**, **10/10**, **10/10** |

Not run: a mid-root kill between two buckets (a 200,000-file diff finishes inside one slice, so no save lands there; the bucket-level saves use the same saved-length cut-back as the root-level one tested above), the other e2e suites, MySQL 8.4, a real million-file site.

## 0.4.1 — content IDs (ADR-014 addendum), runs of 2026-12-22

A separate copy of the `dev/` harness (MariaDB 10.11, compose project `sc-content`, no host ports, mounting this branch), fresh install, B paired to A with all scopes, both sites seeded.

| Suite | Command | What it proves | Result |
|---|---|---|---|
| Content IDs | `composer test` (`SyncRefsTest`) | Block attribute IDs and `wp-image-N` classes are read in order and rewritten; unmatched ones are removed (attribute, list item, class); string IDs stay strings; `{}` stays an object and core's `\u003c` escaping is kept; other namespaces, other blocks and plain text are untouched; content with nothing to change is byte-identical; undecodable attributes are ignored like `parse_blocks()` does; unexpected shapes are counted and removed; zeroed source and destination content are equal | **10 tests** (suite: 73 tests, 309 assertions OK) |
| Sync v2 | `bash tests/e2e/sync_v2.sh` | All earlier checks, plus: A holds the same files and reusable block under other IDs; image, gallery, file, cover, media-text and reusable-block IDs and the `wp-image` class arrive as A's IDs, and `parse_blocks()` on A reads them; an ID in plain text is untouched; an unmapped block ID is reported in the scan, blocks the post as `post_content`, and on acknowledgement the attribute and class are removed; the remapped post compares equal on the next scan; a later source-only edit is an update, not a conflict | **50/50** |
| Sync, sync safety | `bash tests/e2e/sync.sh`, `bash tests/e2e/sync_safety.sh` | Unchanged behaviour (byte-for-byte content with `\u003c` in block attributes included) | **12/12**, **7/7** |

### 0.4.1 merged on `develop` — full regression, 2026-12-22

Security: `security-scan` no findings (gitleaks, osv-scanner, semgrep); `/security-review` of the 0.4.1 code diff found nothing (content rewrite runs before kses and `wp_slash`, bucket file names are local indexes only).

Both changes merged, on the shared `dev/` harness (MariaDB 10.11): `composer test` **75 tests, 320 assertions OK**; pull 10/10, rollback 10/10, resume 5/5, security 36/36, sync 12/12, sync_safety 7/7, sync_v2 **51/51** (adds: content from a 0.4.0 source, without the `cids` flag, keeps its IDs and is not blocked), swap_crash 7/7, files_resume 5/5, mirror_guard 7/7, scenarios 39/39, hygiene 13/13, archive_crypto 25/25, leaveout 20/20, chunked_import 31/31, replace 28/28, isolation 28/28, storage 7/7, restore_crash 11/11, adopt_crash 5/5, archive_resume 3/3, gencols 21/21, partial_page 6/6, review_fixes 8/8, files_bucket 17/17, `audit.php` 0 fails, `node --check` clean.

files_resume first failed once in the full run ("crash came mid-transfer": 20003 of 20000). Its crash driver fires on the first save after files were sent, and a 5 s slice was long enough to send every file in one unit. The driver now uses a 1 s slice (`sitecourier_time_budget`); three runs crashed at 3600 of 20000 and passed 5/5.

Not run for 0.4.1: MySQL 8.4, a real million-file site, third-party blocks.

## 0.4.0 — runs of 2026-12-22 (branch `feature/0.4.0-sync`)

Same `dev/` harness (MariaDB 10.11), plus a throwaway copy of it on MySQL 8.4.13 (the official `mysql:8.4` image, same sites, separate volumes). Covers the sync rework, the reliability and generated-column work, the performance changes and the admin UI.

| Suite | Command | What it proves | Result |
|---|---|---|---|
| ID codec | `composer test` (`SyncRefsTest`) | Integers, comma lists and flat serialized lists are read and rewritten with correct `s:N:` lengths (the result unserializes in the test); other shapes are unsupported; objects, enums and custom-serialized payloads are detected, also double-serialized | **5 tests** |
| Sync v2 | `bash tests/e2e/sync_v2.sh` | Two child pages called "team" under different parents get their own keys and content. A key held twice on the destination is ambiguous and left alone. An allow-listed ID field and a serialized ID list are remapped to A's IDs, also when the target is created in the same apply (second pass). An unmapped reference is reported, blocks the post, and is cleared after acknowledgement. A child whose parent is not synced is skipped. Object meta is not stored and is reported. Remapped posts compare equal afterwards. Each apply makes a `sync` backup on A; restoring it puts the old content back and moves posts the sync created to Trash. kses runs under `DISALLOW_UNFILTERED_HTML`. A 0.3.x-style call and a path key on a non-hierarchical type are refused. A post pointing at a target that gets skipped is written once with the reference cleared. Parent and child deleted together both reach Trash | **33/33** (adds an ACF relationship field remapped with A's field definition, a text field left alone) |
| Pull direction | inline on B | A post pulled from A arrives with B's URLs; B records a `sync` backup | pass |
| Regression | `composer test`, `sync.sh`, `sync_safety.sh`, `rollback.sh`, `pull.sh`, `security.sh`, `audit.php` | Existing behaviour after the rework | **66 tests OK**, **12/12**, **7/7**, **10/10**, **10/10**, **36/36**, all PASS |

Review: an independent reviewer requested changes (five should-fix items: the second-pass baseline, the trash and restore order, a partial restore reported as done, the key check on non-hierarchical types, and an open transaction on exceptions). All five were fixed with new e2e cases, and a second review approved.

Browser check of the scan notes (1280 and 375 px): unmapped posts start unticked with a note, ambiguous posts cannot be ticked, the objects note shows, no console errors.

### Reliability, generated columns, performance

| Suite | Command | What it proves | Result |
|---|---|---|---|
| Restore crash (R-6) | `bash tests/e2e/restore_crash.sh` | PHP dies right after a restore's `RENAME`; the retry recognises it and finishes; the pre-restore state stays restorable. If the backup tables were dropped by someone else, the retry refuses instead of marking the restore done | **11/11** on MariaDB and MySQL 8.4 |
| Adoption crash | `bash tests/e2e/adopt_crash.sh` | The SiteFerry → SiteCourier adoption resumes after a crash between the table rename and the option rename | **5/5** |
| Archive resume (R-7) | `bash tests/e2e/archive_resume.sh` | Zip export and import resume after a crash between writing rows and saving the cursor, without duplicate rows | **3/3** |
| Generated columns | `bash tests/e2e/gencols.sh` | A table with virtual and stored generated columns migrates, backs up, restores, exports and imports; a type difference, a missing table and a change just before the swap are refused with the column named | **21/21** on MariaDB, **21/21** on MySQL 8.4 |
| Partial page (R-11) | `bash tests/e2e/partial_page.sh` | PHP is killed while a page of rows is being staged; the table is copied again and the row counts are exact | **6/6** |
| Data columns | `composer test` (`DataColumnsTest`) | Generated columns are dropped from rows before insert | pass |
| Review fixes | `bash tests/e2e/review_fixes.sh` | A swap the destination refuses fails the job without touching A's live table and leaves no stuck `swapping` flag; a job from before the plan column keeps its plan across resume; a job that wrote nothing can be cancelled | **8/8** |
| Object filter | `composer test` (`SyncRefsTest`) | Serialized objects behind leading whitespace or with a signed length (`O:+8:`) are detected (security review finding) | pass |

Full regression on MariaDB after the performance changes (adaptive page size, row estimates, unique-index paging, plan column, byte offsets): `composer test` **68 tests, 287 assertions OK**; pull 10/10, rollback 10/10, resume 5/5, security 36/36, sync 12/12, sync_safety 7/7, sync_v2 33/33, swap_crash 7/7, files_resume 5/5, mirror_guard 7/7, scenarios 39/39, hygiene 13/13, archive_crypto 25/25, leaveout 20/20, chunked_import 31/31, replace 28/28, isolation 28/28, storage 7/7, restore_crash 8/8, adopt_crash 5/5, archive_resume 3/3, gencols 21/21, partial_page 6/6, `audit.php` 0 fails, `node --check` clean. (partial_page first failed 3/6 because a Docker warning from a parallel run on the MySQL stack landed in its captured output; rerun alone it passed 6/6.)

After the independent reviews (backend, UI, security) and their fixes, full rerun on MariaDB: `composer test` **68 tests, 291 assertions OK**; pull 10/10, rollback 10/10, resume 5/5, security 36/36, sync 12/12, sync_safety 7/7, sync_v2 33/33, swap_crash 7/7, files_resume 5/5, mirror_guard 7/7, scenarios 39/39, hygiene 13/13, archive_crypto 25/25, leaveout 20/20, chunked_import 31/31, replace 28/28, isolation 28/28, storage 7/7, restore_crash 11/11, adopt_crash 5/5, archive_resume 3/3, gencols 21/21, partial_page 6/6, review_fixes 8/8, `audit.php` 0 fails, `node --check` clean. `tests/e2e/lib.sh` now drops Docker's "orphan containers" warning from captured WP-CLI output (it broke partial_page) and keeps the exit status.

On MySQL 8.4: pull 10/10, rollback 10/10, security 36/36, sync 12/12 (after seeding both sites; the first run found no seed posts on A), sync_safety 7/7, sync_v2 33/33, swap_crash 7/7, restore_crash 8/8, archive_resume 3/3, gencols 21/21, leaveout 20/20, replace 28/28. After the review fixes: pull 10/10, rollback 10/10, swap_crash 7/7, restore_crash 11/11, gencols 21/21, review_fixes 8/8, sync_v2 33/33, resume 5/5, partial_page 6/6. (resume and partial_page first failed there because the tests killed the runner by the `dev` project's container name and `resume.sh` expected a fixed 2500 child rows; both now follow the compose project and compare with B's count.)

### Admin UI

| Suite | Command | What it proves | Result |
|---|---|---|---|
| Smoke | `cd tests/e2e/ui && npx playwright test smoke.spec.mjs` | Every screen loads without errors or danger notices; job detail; wizard steps | **6/6** (1280 and 375 px) |
| Keyboard | `npx playwright test keyboard.spec.mjs` | Skip link and focus on the page heading after navigation, page title; backups menu opens with Enter and closes with Esc, focus returns, a dialog opened from the menu returns focus to it; restore dialog traps focus and needs the typed host; wizard steps by keyboard with the step announced | **6/6** (1280 and 375 px) |
| Core screens | `npx playwright test core-unchanged.spec.mjs` | WordPress core admin screens unchanged by the plugin | pass |
| Screens | screenshots at 375, 768 and 1280 px of Dashboard, Environments, Backups (menu open), wizard review, job, profiles, history | No horizontal scroll at any width, no console errors | checked |

Not run: a real ACF install (the ACF path is covered by stand-in `acf_get_field_groups()` / `acf_get_fields()` functions), Safari/WebKit (the row-menu fix for Safari's click focus is checked in Chromium only), MySQL for the remaining suites (files_resume, mirror_guard, scenarios, hygiene, archive_crypto, chunked_import, isolation, storage, adopt_crash).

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
for t in pull rollback resume security sync sync_safety sync_v2 swap_crash files_resume mirror_guard scenarios hygiene archive_crypto leaveout chunked_import replace isolation storage restore_crash adopt_crash archive_resume gencols partial_page review_fixes files_bucket order_checks compat_041; do tests/e2e/$t.sh; done
(cd tests/e2e/ui && npm ci && npx playwright test)
```
The other suites need their own setup; the commands are in the tables above. `composer test` also runs in CI on every push to `develop` and `main`.

## Not tested
- Real third-party hosting (cPanel, Plesk, managed WordPress), and HTTPS between peers (the harness uses HTTP on allow-listed hosts).
- DNS pinning against a live rebinding attack: allow-listed harness hosts skip it.
- MySQL 5.7/8.0 (MySQL 8.4 is covered for the suites listed under 0.4.0). Migrations on PHP 7.4 and WordPress 6.2: those only ran the activation matrix.
- Multisite (refused by design). Case-insensitive filesystems.
