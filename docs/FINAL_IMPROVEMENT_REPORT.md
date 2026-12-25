# Final improvement report

Date: 2026-12-22. Branch: `feature/0.4.0-sync` (based on `develop` at 0.3.4). Inputs: [IMPROVEMENT_AUDIT.md](IMPROVEMENT_AUDIT.md), [REDESIGN_PLAN.md](REDESIGN_PLAN.md), [DESIGN_SYSTEM.md](DESIGN_SYSTEM.md). Test evidence: [TESTING.md](../TESTING.md).

> This report describes the work up to 0.4.0 and is kept as a record. Everything it calls uncommitted was released on 2026-12-22. For later work see [CHANGELOG.md](../CHANGELOG.md).

## Outcome

| Stage | Result |
|---|---|
| Audit, design system, redesign plan, ADRs, tasks | Done (2026-12-21) |
| CI | Done in 0.3.4: `upload-artifact@v7`, read-only build token, deploy action pinned to a SHA. Now also `node --check` on every admin script |
| 0.3.4 data-safety patch | Released 2026-12-21 (`v0.3.4`, wordpress.org via CI) |
| Sync ID remapping (ADR-014) | Done, committed as `5c278ce` |
| Generated columns (ADR-015) | Done, uncommitted |
| Reliability (R-3 offsets, R-4…R-12, resumable adoption) | Done, uncommitted |
| Performance (P-1, P-3, P-4, P-7, P-10) | Done, uncommitted |
| UI redesign, plan steps 1–5 | Done, uncommitted. Not done: see below |
| Multisite | Report only: [MULTISITE_FEASIBILITY.md](MULTISITE_FEASIBILITY.md). Recommends keeping it blocked |
| Independent reviews | Backend, UI and security reviews ran; all confirmed findings fixed with tests (below) |

Everything since 0.3.4 ships as **0.4.0** (it was never released, so there is no separate 0.4.1 or 0.5.0). Schema version 3 adds one column to the jobs table on upgrade. Content sync and generated-column migrations need 0.4.0 on both sites.

## Security invariants

All still hold, checked by review and by `tests/e2e/audit.php`:
- No `unserialize()` of remote data. The sync filter for serialized objects was hardened during the security review (below).
- The remote side never sends SQL. Generated-column tables are created `LIKE` the destination's own live table, so the peer's generation expressions never run.
- Imports go to staging tables, then one `RENAME`. Every migration, restore and sync apply keeps a backup.
- Database IDs are never assumed equal: sync IDs travel as reference keys and the destination resolves them.

## Findings from the independent reviews, and what was done

| Review | Finding | Fix and test |
|---|---|---|
| Security | The serialized-object filter for synced custom fields could be bypassed with leading whitespace (`maybe_unserialize()` trims first) or a signed length (`O:+8:`, older PHP) | The object token is matched anywhere in the value. `SyncRefsTest` gains 4 bypass cases |
| Backend | Restore recovery treated "all backup tables missing" as a finished swap and could mark a restore done that never happened | Recovery needs at least one moved-aside table. `restore_crash.sh` "dropped" case (11/11) |
| Backend | A `db_swap` the destination refused left a `swapping` flag, so the job could never be cancelled or cleaned up | After a failed swap, the job asks the destination whether a staged table is still there (`db_check` with `staged`); only then is the flag cleared. `review_fixes.sh` |
| Backend | Resuming a job created before the plan column dropped its plan | The plan is stripped only when the column holds it. `review_fixes.sh` |
| Backend | A cancel that arrived while a slice was swapping showed "cancelled" over a changed site | Such a job becomes "paused" with an explanation and a log entry. Covered by review only: the timing is not reproducible in the harness |
| UI | Row menus closed before the click in Safari/Firefox on macOS, so their actions never ran | Focus-out closes only when focus really moved; outside clicks close through `pointerdown`. Checked in Chromium only (WebKit not installed) |
| UI | Page changes were not announced; a dialog opened from a menu lost focus on close | `announce()` on page change; dialogs return focus to the menu button. `keyboard.spec.mjs` |

Not changed (judged as intended behaviour or low value): the reviewer's note that a migration replaces a destination table that has generated columns with the source's plain table. That is what a migration does with any structure difference. Also unchanged: the `db_version` autoload repair repeating on hosts with an unusual options cache, and a "Roll back" hint when the file phase fails after the database swap.

## Verification

- `composer test`: 68 tests, 291 assertions OK.
- MariaDB 10.11: all 24 e2e suites pass after the review fixes, and `audit.php` reports 0 fails. Counts are in TESTING.md.
- MySQL 8.4.13, throwaway stack: 15 suites pass, including generated columns 21/21, sync v2 33/33, resume 5/5 and the review fixes 8/8.
- Playwright at 1280 and 375 px: smoke 6/6, keyboard 6/6, core screens unchanged. Screens at 375, 768 and 1280 px have no horizontal scroll and no console errors.
- `security-scan`: no findings (gitleaks on history and the working tree, osv-scanner, semgrep). `/security-review`: the one finding above, fixed.

## Not done, and why

- **Redesign leftovers:** one file per view (only `core.js` was split out, no visual change), the merged Jobs/History "Activity" screen, the automatic scan step in the wizard with structured server warnings, the typed host with port (needs a server-side change and a compatibility rule), and file sizes in the Restore dialog. These are listed in TASKS.md.
- **Audit leftovers:** R-3 disk-bucketed file diff (the manifest is still held in memory per root; only resume seeking was fixed), P-2, P-6, P-8.
- **Not tested:** a real ACF install (stand-in functions are used), Safari/WebKit, MySQL for 9 of the suites, real hosting panels.

## Process notes

- Many multi-line edits were made with small Python or `sed` replacements instead of the editor tool. Each one asserted that its pattern matched exactly once, and every touched file was checked afterwards with `php -l`, `node --check`, the unit tests and the e2e suites.
- `tests/e2e/lib.sh` now filters Docker's "orphan containers" warning out of captured WP-CLI output. A killed run left that warning, and it broke `partial_page.sh`.
- The wordpress.org screenshots were retaken on the dev sites. Before the shots, the error log on dev site B was cleared, because the suites inject failures on purpose and those showed under "Recent errors".
- The MySQL 8.4 stack is a throwaway copy of the harness with its own volumes. It is torn down after the last run.

## Decisions for the owner

1. Commit and push this work (it is all uncommitted on `feature/0.4.0-sync`), then merge into `develop` and open the 0.4.0 PR to `main`. Merging to `main` releases it.
2. Branch protection: applied 2026-12-22.
3. Whether to build multisite (recommendation: no for now; whole-network migration first if yes).
