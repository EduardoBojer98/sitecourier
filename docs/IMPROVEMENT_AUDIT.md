# SiteCourier: improvement audit (Stage 1)

Date: 2026-12-21. Code audited: `develop` at `bf3b9b2` (version 0.3.3, the release live on wordpress.org).
This audit is read-only: no product code was changed.

## 0. How this audit was made

| Area | Done by | Verified by the lead |
|---|---|---|
| Security | separate agent (Sonnet), code reading | M-1, M-3, M-4 re-read in code |
| Backend, DB, reliability, performance | separate agent (Sonnet), code reading | R-1, R-2, S-1, S-2 (S-2 **reproduced** in the harness), S-4 re-read |
| QA, CI, frontend code | separate agent (Sonnet) + GitHub release pages | `__()` bug and `aria-live` confirmed; one claim rejected (below) |
| UI/UX | Impeccable critique: design review and detector run as two separate agents in the live harness | see §6 |
| Independent second opinion | local model `qwen2.5-coder-3b` on `Sync.php` | 4 of its 8 claims held, 2 were wrong, 2 duplicated |
| Tests run | `composer test`: **57/57 pass** (240 assertions). The e2e suites were not run in this stage; their last results are for 0.3.2, in `TESTING.md` | |

Rejected claims, kept here so nobody acts on them:
- "Jobs only advance while the browser tab polls": wrong. Jobs also advance through the signed loopback kick (`Plugin.php:134`) and WP-Cron (`Jobs.php:1383`).
- Local model: "`op_trash` doesn't trash" and "conflicts are not resolved": wrong. Both work.

Environment: 16 GB RAM, RTX 3050 with 4 GB of VRAM, 16 threads. Only one small local model (3-9B) runs at a time. Docker harness: `dev/setup.sh` (WordPress 6.7, PHP 8.1, MariaDB 10.11), working.

## 1. Current architecture (summary)

The architecture is sound and well documented (`ARCHITECTURE.md`, 13 ADRs, `THREAT_MODEL.md` T1-T22). Key points:
- One plugin, no central server. The reachable site serves and the other site drives (ADR-004).
- HMAC-signed remote API with scopes, a replay window and a nonce table. Pairing uses a one-time code and owner approval.
- DB transfer: structured schema rebuilt on the destination from whitelisted parts (no remote SQL), keyset paging, staging tables, then one atomic `RENAME` (the old tables become the backup).
- Files: manifests, 4 MB chunks with sha256, a non-executable staging store, and a backup before overwrite.
- Job runner on its own table, ticked by the browser, a loopback kick, WP-Cron and WP-CLI.
- Vanilla-JS admin app (`assets/admin.js`, 985 lines) with no build step (ADR-003).
- Extras: Sync (posts/pages/CPT), find & replace, backup zips (optional AES), offsite copies (S3, WebDAV, Google Drive, Dropbox), profiles and schedules, WP-CLI, a GitHub updater (GitHub zip only).

**Security invariants: all hold.** There is no `unserialize`/`maybe_unserialize`/`eval`/`extract` anywhere. The remote side never supplies SQL. One permission callback covers every admin route. There is no `innerHTML` in admin.js. Multisite is refused before any hook runs.

## 2. Persistent data (what a live install holds)

| Kind | Items |
|---|---|
| Tables (`{wp}sitecourier_`, `DB_VERSION = 2`) | `environments` (peer secrets, AES-GCM), `jobs`, `log`, `backups`, `profiles`, `nonces` |
| Work tables | `sft<key>_*` (staging), `sfb<key>_*` (pre-swap originals = backups), `sfo<key>_*` |
| Options (all `autoload=no`) | `sitecourier_db_version`, `_env_id`, `_site_key` (**encryption key material**), `_settings`, `_pairing`, `_storage`, `_kick_key`, `_relogin`, `_names_converted`, `_offsite` (offsite credentials), `_sync_{env}_{push\|pull}` (sync baselines) |
| Transients / cron | `sitecourier_rl_*`, `sitecourier_sync_<token>`, `sitecourier_storage_public`; `sitecourier_tick` (every minute), `sitecourier_daily` |
| Files | `{uploads}/sitecourier-storage-<random>/{staging,backup,work}/<jobkey>/…` |

The upgrade routine (`Schema::maybe_upgrade`) re-runs the whole `dbDelta` when the stored version is lower. It has no step ladder and no lock. It only adds columns and never drops, so it is additive and safe for existing data.
**Data-loss trap:** if `sitecourier_site_key` disappears, `install()` creates a new one, and every stored secret and offsite credential becomes unreadable. Two findings below (R-1 and the SiteFerry crash window) can trigger this.

Which planned changes need `DB_VERSION` 3:
- An ID-map table for sync: yes.
- Generated-column support: no. Use a feature flag in `op_info`. Do **not** bump `SITECOURIER_PROTOCOL`, because `Jobs.php:542` refuses mismatched peers.
- A "swapping" backup status: no (it is a status value only).

## 3. Findings: data integrity and reliability

Severity: **Critical** = silent data corruption in a shipped feature. **High** = data loss or a stuck site under realistic conditions. Effort: S < 1 day, M 1–3 days, L > 3 days.

| ID | Sev | Effort | Finding | Evidence |
|---|---|---|---|---|
| **S-2** | **Critical** | S | **Sync strips backslashes from content.** `wp_insert_post`/`wp_update_post` get unslashed data. **Reproduced:** `{"a":"\u003cb"}` → `{"a":"u003cb"}` and `C:\path` → `C:path`. Every synced Gutenberg post with escaped block attributes is corrupted. Fix: `wp_slash()` the fields; add a unit test and an e2e test. | `Sync.php:117` |
| **R-1** | High (critical impact, narrow trigger) | M | **Crash window after `RENAME`.** The order is: RENAME, then `COUNT(*)` of every live table, then restore this site's `sitecourier_*` options, then record the backup. If PHP dies (timeout on a big DB, fatal error, kill) before the options are restored, the next request creates a **new site_key and env_id**. All peer secrets and offsite credentials are lost. The pre-swap tables remain but have no backup record, so there is no rollback in the UI, and a retry fails with "Staged table missing". Fix: restore the options first (or put them into the staged options table before the swap); move the counts out of the window, because the staged counts were already verified; write a `backups` row with status `swapping` before the RENAME; make `db_swap` idempotent; add `ignore_user_abort` and `set_time_limit`. | `Db.php:818-834`, `Ops.php:197-198`, `Schema.php:169-174` |
| **R-2** | High | M | **Files silently missing after a hard stop.** `done.jsonl` is appended per file, but the cursor is saved only at the end of the unit. After a kill, files are re-sent and listed twice. The install step reads only `files.done` lines, so the last k files are never installed, and the job says "completed". Fix: store the byte length of `done.jsonl` in state and truncate to it on resume. Test: a kill during the file phase. | `Jobs.php:1013,1125` vs `416`; `1181-1186` |
| **S-1 / M-4** | High | M | **Sync key `slug\|post_type` is not unique for hierarchical types.** `/about/team` and `/careers/team` overwrite each other. A slug that `sanitize_title` changes creates a duplicate on every apply. Fix: key hierarchical types by their full path (`get_page_uri`); refuse ambiguous keys and report them in the scan. | `Sync.php:21-23,43-57,106` |
| **S-4** | High | S | **The sync index is capped at 5000 posts.** Posts beyond the cap look deleted, so the scan proposes "move to Trash". Fix: page through all posts, or mark the index truncated and never propose deletes from a truncated index. | `Sync.php:67`, `221-232` |
| **S-3** | High | M | **Sync keeps no backup.** It deletes meta and then inserts it again with no transaction. A crash leaves the post without meta. This breaks the project rule "every migration keeps a backup". Fix: snapshot the touched posts, meta and terms into a restorable record before applying. | `Sync.php:122-139` |
| **M-3** | High | M | **Mirror mode can delete files when the source listing is incomplete.** A failed `scandir` reads as "empty" and unreadable files are dropped. The destination copies are then moved to backup, and the live site breaks. A malicious source can also send an empty manifest. Fix: send a completeness flag; abort mirror deletes when the listing had errors; cap deletions (e.g. over 20 % of a root needs a second confirmation). | `Files.php:248,264`, `Jobs.php:915-919` |
| R-3 | High (big sites) | M | The whole destination manifest is held in memory (about 400 MB for 1M files), so the job crash-loops with no failure record. `SplFileObject::seek` makes the run O(n²). Fix: store `ftell` offsets; do a disk-bucketed diff. | `Jobs.php:901-904,1055,1126` |
| R-4 | Medium | M | A pause or cancel can be overwritten on the exception path. A job that fails in `importing` can never be cancelled or cleaned up (staging is orphaned). | `Jobs.php:284,435,1372` |
| R-5 | Medium | M | Files are installed before the DB swap. A failed swap leaves new code running on the old DB. | `Jobs.php:1182-1250` |
| R-6 | Medium | S | Same crash-window pattern in `Backups::restore`: RENAME happens before the status changes and before the pre-restore record exists. | `Backups.php:102-112` |
| R-7 | Medium | M | Archive export and import save their cursor only at the end of a unit, so a crash duplicates rows. The zip is closed in one slice. | `Archive.php:62-81,332-350,138` |
| R-8 | Medium | S | A file backup is marked verified even if `copy()` failed (disk full). | `Files.php:543`, `Jobs.php:1345` |
| R-9 | Medium | S | Retention keeps the newest 3 backups of any kind, so a manual backup is pruned after three migrations. | `Backups.php:142-163` |
| R-10 | Medium | S | The job concurrency check is check-then-insert, so two admins can start two jobs against one destination. | `Jobs.php:159-167` |
| R-11 | Medium | S | A partial page insert is detected but not repaired ("cancel and start again"). | `Jobs.php:789-791` |
| — | Medium | S | `Db::copy_page` inserts generated columns, so manual backups and the find & replace pre-backup fail on tables that have them. | `Db.php:909-918` |
| — | Low | S | SiteFerry adoption has a crash window between the table rename and the option rename, which could lose the site_key. | `Schema.php:62-64` |
| R-12 | Low | S | `jobs` rows are never pruned. Nothing lists orphaned `sf*` tables or storage folders. Never auto-drop `sfb*`: list them and let the admin decide. | |

## 4. Findings: security

The independent audit found **0 Critical, 0 High, 4 Medium, 15 Low, 10 Info**.

| ID | Sev | Finding | Evidence |
|---|---|---|---|
| M-1 | Medium | **Offsite SSRF.** S3 and WebDAV calls use `wp_remote_request` with 3 redirects and no private-IP or metadata check, and failure bodies are echoed to the UI. This contradicts T13. Fix: route offsite calls through the same URL guard as peers, with no redirects. | `Offsite.php:221-237` |
| M-2 | Medium | **Sync trusts peer content.** `kses_remove_filters()` runs regardless of `DISALLOW_UNFILTERED_HTML`. Serialized `O:`/`C:` payloads in postmeta are stored raw. Fix: honour the constant; refuse object payloads in meta (or require the admin to opt in). | `Sync.php:116-139` |
| M-3, M-4 | Medium | Same as M-3 and S-1 in §3. | |
| L | Low | The rate-limit transient is written before the key lookup, so anonymous floods grow the options table. | `RemoteApi.php:71` |
| L | Low | The relogin token is not bound to a job and lasts 12 h. The kick HMAC is static with no rate limit. Both are `nopriv` AJAX entry points that the threat model doesn't list. | `Plugin.php:85-86,177-218` |
| L | Low | The deny list matches exact names only: other plugins' backup archives that contain `wp-config.php` are readable through `files:read`. | `Security.php:84,107` |
| L | Low | The encryption key falls back to an empty secret when the WordPress salts are undefined. | `Security.php:31` |
| L | Low | Changes to environment type, scopes and the approval toggle are not logged (contradicts T3). | `Connections.php:297-321`, `AdminApi.php:499` |
| L | Low | `release.yml` uses `10up/action-wordpress-plugin-deploy@stable` (a floating ref) while passing the SVN credentials. Pin it to `2.3.0` or a SHA. `build.yml` has no `permissions:` block. | `.github/workflows/*` |
| L | Low | The updater package has no hash or signature check (GitHub build only). | `Updater.php:49` |
| L | Low | `Replacer::looks_serialized` has no PCRE error check. On failure, a serialized value gets plain replacement with stale lengths (unverified). | `Replacer.php:55,89-91` |

Proposed new threat-model rows: T23 offsite SSRF; T24 peer content in sync; T25 incomplete listing plus mirror; T26 ambiguous sync keys; T27 `nopriv` AJAX entry points; T28 unauthenticated transient writes; T29 plaintext and unsigned zips; T30 the pattern deny list; T31 update channel and CI refs; T32 config changes missing from the audit log; T33 key-namespace collisions; T34 what `db:read` exposes; T35 silent truncation in non-strict sessions. Full text is in the security agent's report and goes into `THREAT_MODEL.md` with the fixes.

## 5. The five roadmap items, verified

| # | Item | Verdict |
|---|---|---|
| 1 | CI: `upload-artifact@v4` → v7 | **Valid and safe.** v7.0.2 is the latest and runs on node24 (needs runner ≥ 2.327.1, which GitHub-hosted runners have). The current inputs (`name`, `path: dist/*.zip`, `retention-days`) are unchanged in v7. Hidden-file exclusion doesn't affect `*.zip`. While editing CI: pin the 10up action, add `permissions: contents: read` to build.yml, and add a PHP lint matrix (7.4–8.4). `checkout@v5` is fine. |
| 2 | Branch protection for `main` and `develop` | **Valid. GitHub settings change, so it needs your approval.** Proposed: on `main`, require a PR, require the `build` check, block force pushes and deletion, no admin bypass. On `develop`, block force pushes and deletion and require the `build` check (direct pushes are allowed, matching the current flow). Caveat: `build.yml` runs on PRs into `main` but not on PRs into `develop`, and `release.yml` runs on push to `main`, so a PR merge still triggers the release. |
| 3 | Sync ID remapping | **The limitation is confirmed and is worse than described.** Meta is copied raw (`Sync.php:32-41,126-139`). `post_parent` is not even transported (`Sync.php:28,94,110`). The featured image is remapped by file path, and the destination's thumbnail is **deleted** when the file is missing (`Sync.php:153-154`). The Replacer has no ID hook: an integer callback belongs in `Replacer::walk`'s `i:` branch and `members()` (`Replacer.php:110-121,174`), and it needs key-path context. **Prerequisites before building it:** S-2, S-1, S-4 and S-3. Remapping on top of a corrupting, ambiguous key would just be wrong in more places. Security conditions: take field types from the **destination's** ACF definitions, never the source's; use an allow-list only (`sitecourier_sync_id_meta`); fail closed (keep the value, report it as unmapped); hash a normalised form so conflict detection keeps working. |
| 4 | Generated columns | **Confirmed.** Detected at `Db.php:184`, refused at `Db.php:450-452` through `op_db_create` (`Ops.php:160`) and archive import (`Archive.php:318`). There is no preflight, so the job fails mid-transfer, and manual backups already break (`Db.php:909`). The `CREATE TABLE … LIKE <destination live table>` design is a **security improvement**, because no peer DDL runs for those tables. Conditions: refuse unless names, order, types and ENUM members match exactly (WordPress sessions are non-strict, so a narrower column truncates silently and the row count still passes). Re-check the fingerprint right before the swap. Report that `LIKE` drops foreign keys. Add a shared `Db::data_columns()` helper. Detect in the preflight. Must be tested on both MariaDB and MySQL 8 (`EXTRA` values differ: `VIRTUAL GENERATED` vs `VIRTUAL`, `PERSISTENT`). Do this **after R-1**, because both touch `Db::swap`. |
| 5 | Multisite feasibility | Done: [MULTISITE_FEASIBILITY.md](MULTISITE_FEASIBILITY.md). Recommends keeping it blocked; whole-network migration first if wanted. |

## 6. UI/UX findings

Impeccable critique of the live harness: the design review and the detector run were done by two separate agents. Screens covered: all 11 routes at 1280 px and 375 px, wizard steps 1–4, and the Restore modal. Not seen: environment detail, job detail, the approve modal, Advanced mode, a finished-migration screen.

**Verdict:** clean, token-driven and accessible, but generic. It reads as a tidy wp-admin skin. Nothing in it expresses "this site → that site", which is the product's whole job.

| # | Heuristic | Score | Key issue |
|---|---|---|---|
| 1 | Visibility of system status | 3 | Real progress values; but a dashboard "Failed" HTTPS check on a dev site reads like an outage |
| 2 | Match with the real world | 2 | Jargon in front of beginners: `db:read` scopes, "Environments", "Profiles", "Mirror deletions", "Replace GUIDs" |
| 3 | User control | 3 | Typed confirmations, pause/cancel, rollback |
| 4 | Consistency | 3 | Seven overlapping quick actions ("Push Changes", "Clone Website", "New Migration") that open the same wizard |
| 5 | Error prevention | 3 | Strong at migration confirm; weak at Restore (no backup reassurance, same red as Delete) |
| 6 | Recognition over recall | 2 | 11 flat nav items; source and destination are never shown together as a picture |
| 7 | Flexibility | 2 | No pagination or filtering for backups and jobs; no bulk actions |
| 8 | Minimalism | 2 | Dashboard puts 10 jobs, 5 old errors, 8 checks and profiles at equal weight |
| 9 | Error recovery | 3 | Errors are text notices; no retry action on view errors |
| 10 | Help | 1 | Inline hints only; no link to docs or troubleshooting |
| | **Total** | **24/40** | **Acceptable**: solid base, significant UX work needed |

Priority issues:
- **[P1] The backups table breaks.** At 1280 px the Actions column is clipped inside the card (verified on screenshot). Every row stacks Download/Verify/Restore/Delete, and Restore and Delete are both solid red. At 375 px the labels truncate to "Dow/Verif/Rest/Dele". The list is unpaginated and dominated by system backups.
- **[P1] Destructive confirmations under-explain.** The typed text is the bare host (`localhost`, no port). Both dev sites share it, so it doesn't prove you picked the right site. The Restore modal says nothing about the automatic pre-restore backup, the backup's date and size, or how to undo.
- **[P2] The dashboard has no next step.** There's no single primary action, stale errors stay forever, and checks repeat (free disk space appears twice).
- **[P2] Beginner mode leaks tuning.** The review step shows rows per batch, chunk size, mirror deletions and GUID replacement.
- **[P3] Mobile:** the nav scroller cuts off "Migrate" with no scroll cue, environment URLs wrap one character per line, and tables don't reflow.

Personas:
- **First-time admin doing a push:** meets seven near-identical buttons. Pairing (make a key here, paste it there) is never shown as a diagram. There's no help link.
- **Keyboard and screen-reader user:** good base (focus ring, dialog roles, `aria-current`). Lacks a skip link past the 11-item nav, and announces every re-render through the root `aria-live`.
- **Phone user:** clipped backup actions, a wizard header stacked over five lines, and a typed domain on a phone keyboard.

Detector evidence:
- Source scan: `impeccable detect` on `assets/` and `includes/Admin.php` returned **no findings**. The detector doesn't judge layout, so this isn't a clean bill.
- Browser overlay: two hits, both false positives. The bounce easing comes from wp-admin, not the plugin, and the "nested cards" hit wasn't tied to any element. Coverage was partial (dashboard and backups) because the two agents shared one browser.
- Contrast: every text pair passes 4.5:1 (lowest: muted on surface, 5.82:1). **Fail:** the input border `#b9c0cc` is 1.83:1 against the 3:1 non-text minimum.
- Console: 0 errors.

Strengths to keep: typed confirmation with the overwrite direction named in red; status is never color alone; `DESIGN_SYSTEM.md` matches the code; native controls and a working focus trap.

Redesign direction (for Stage 2):
- Make "source → destination" the organising picture: on the home screen, in the wizard header and in every confirm dialog.
- Collapse the seven quick actions into one primary "Copy a site" action plus Connect.
- Group the nav into 3–4 sections: Move, Safety (backups, history), Connections, Settings.
- Scan results in the five statuses from the brief (ready, warning, needs attention, blocked, completed), each with what, why, affected part and what to do.
- Restore confirmations name the safety backup.
- Keep the WordPress-native footing, because this is an Operate surface inside wp-admin.

Frontend code facts (QA agent, confirmed by the lead):
- Structure: one IIFE, a hash router, 12 views, two modal types. Calls go through `wp.apiFetch`. A `gen` counter drops stale responses. Native controls throughout; no `innerHTML`.
- **Bug:** `admin.js:8` calls `__()` before line 12 defines it. The "missing scripts" fallback throws a ReferenceError instead of showing its message.
- **A11y:** `aria-live="polite"` sits on the whole app root (`Admin.php:56`), so every re-render is announced. Error toasts are polite and auto-dismiss after 9 s. A route change moves no focus and doesn't update the title. Wizard steps aren't announced. Done well: the modal focus trap, `aria-current`, `aria-pressed`, real progressbar values, `:focus-visible`, reduced motion.
- **Duplication:** reject, revoke and delete flows exist in both Dashboard and Environments. The replace-row editor exists in both Migrate and Find & replace. The progress bar is built twice. `typedModal` boilerplate appears 11 times.
- **Unconfirmed actions:** cancelling a pairing key, deleting a partial upload, approving a connection.
- **Typed-confirmation words are English-only**, which conflicts with a translatable UI.
- ADR-003 says to revisit when the UI outgrows one module, and it has. Recommendation: **keep no-build**, and split into classic scripts or native ES modules loaded in order. Do not add a framework.

## 7. Test coverage

- Unit tests cover only 5 of 28 classes: Replacer, Security, StorageProbe, Files, Updater. Jobs (1394 lines), Db, Archive, Backups, Connections, Offsite and Sync are covered only by e2e shell suites. Cli, LocalReplace, RemoteApi and Admin have no tests at all.
- **CI runs only `composer test`, on one PHP version.** The e2e suites, Playwright, the activation matrix, PHPCS and lint are all run by hand.
- Gaps tied to the findings above:
  - Upgrade from 0.3.x with real data (never tested).
  - MySQL 8 (never tested; only MariaDB).
  - A legitimate generated column surviving a migration.
  - Sync with backslashes, hierarchical pages, or more than 5000 posts.
  - A kill during the swap or the file phase.
  - Failure injection: disk full, peer timeout, corrupt zip.

Minimal strategy, cheapest first:
1. CI lint job: `php -l` on 7.4–8.4, unit tests on 7.4/8.1/8.4, `node --check`, `bash -n`.
2. Unit tests for the new pure logic: sync key/path, slashing, the ID resolver, the Db column parser, the `data_columns` comparison.
3. Parametrise the harness DB image (`mariadb:10.11` / `mysql:8.0`). `setup.sh` uses `mariadb-admin`, so make it engine-neutral.
4. New e2e suites: `upgrade.sh` (install the last tag, seed, upgrade to the working tree, check data and secrets), `crash.sh` (kill in the swap window and the file phase), `generated.sh`, and a sync-ID suite.
5. Later: an e2e smoke job in CI on the DB matrix.

## 8. Performance (big sites)

The time budgeting is sound: min(20 s, 60 % of `max_execution_time`), a memory guard at 70 %, and a lock margin. Bottlenecks, in order of impact:
- P-3: exact `COUNT(*)` on about 25 tables per schema call, plus 3–4 more per table at the swap. This can exceed a 30 s PHP limit on big InnoDB tables, and it also widens R-1.
- P-1: each row page is fetched in full and then cut at 3 MB. With 100 KB rows that reads 30× more than it sends, and memory can run out.
- R-3 (above): the manifest is held in memory.
- P-2: about 6–8 schema introspection queries per 1000-row page.
- P-4: OFFSET paging with no ORDER BY on tables without a primary key.
- P-6: `hash_file` on multi-GB files inside one request.
- P-7: the state blob is rewritten every unit.
- P-8: `\u` expansion can push a page past the 8 MB body cap (unverified).
- P-10: one extra option query on every front-end request.

## 9. Recommended plan and versioning

> **Outcome (2026-12-22):** 0.3.4 shipped as planned. The 0.4.1 and 0.5.0 content and the reliability and performance items were folded into **0.4.0**, which was never released on its own. What was done and what was left: [FINAL_IMPROVEMENT_REPORT.md](FINAL_IMPROVEMENT_REPORT.md).

Proposed versions follow the project's actual flow (`develop` → PR → `main` releases whatever `Version` is set):

| Release | Content | Why this order |
|---|---|---|
| **0.3.4** (patch, soon) | S-2 (slashing), R-1 (swap window), R-2 (done.jsonl), S-4 (sync cap), M-3 (mirror guard), the `__()` bug, M-1 (offsite SSRF), the CI pin and permissions, `upload-artifact@v7` | Live installs are exposed to these today. All are small. No schema change. |
| **0.4.0** | Sync rework: S-1 path keys, S-3 sync backup, M-2, then ID remapping (parents, ACF, `sitecourier_sync_id_meta`, attachments), unmapped references shown in the scan. DB_VERSION 3 if an ID-map table is added. | Remapping depends on correct keys and on a backup. |
| **0.4.1** | Generated columns (LIKE + exact column match + preflight + `copy_page` fix), MySQL 8 in the harness | Shares `Db::swap`/create with R-1, so it goes after it. |
| **0.5.0** | UI redesign (design system, guided migration flow, scan and warning language, a11y fixes), JS split into modules | The largest change. It needs the backend scan data (unmapped references, generated-column checks) to exist first. |
| alongside | Reliability R-4..R-11, performance P-1..P-3, R-3 | Each independent, small, and testable on its own |
| report only | Multisite feasibility | As briefed |

Dependencies: R-1 → generated columns. S-1, S-2, S-3, S-4 → ID remapping. Backend scan data → redesigned scan screen. The harness DB matrix → generated-column sign-off.

Can run in parallel (no shared files):
- CI work: `.github/`.
- Design system docs and the UI shell: `assets/`, `docs/`.
- Sync fixes: `Sync.php`.
- Job and file reliability: `Jobs.php`, `Files.php`.
- `Db.php` work: R-1 first, then generated columns, one owner.

## 10. Decisions

Decided by the owner on 2026-12-21:
1. **0.3.4 data-safety patch first**, then 0.4.0 (sync and ID remapping), 0.4.1 (generated columns), 0.5.0 (redesign).
2. **Redesign: refine, WordPress-native.** Rebuild the information architecture around source → destination, a guided flow, scan statuses and safer confirmations. No new visual identity.
3. **Branch protection:** apply the §5 #2 settings with `gh` once the CI changes are merged, with a confirmation before the call.

Still open:
- Sync backups (S-3): snapshot table (DB_VERSION 3) or files in storage. To be decided in 0.4.0 planning.
- Multisite stays report-only unless the scope changes.
