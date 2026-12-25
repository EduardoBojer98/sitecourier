# SiteCourier admin redesign plan (Stage 2)

Status: steps 1–5 shipped in 0.4.0; the grouped menu, task-first dashboard, Activity screen and dry-run-first wizard are in 0.5.0 (2026-12-25). Still open: one file per view, structured server warnings, typed host with port, file sizes in the Restore dialog. Below is the original plan of 2026-12-21, which expected **0.5.0** after 0.4.0 (sync and ID remapping) and 0.4.1 (generated columns), because the new scan screen needs their data (unmapped references, schema checks).
Direction (decided by the owner): **refine, WordPress-native.** This is an Operate surface inside wp-admin, so it aims for precision over expression. No new visual identity, no framework, no build step (ADR-003 stands).
Evidence: `docs/IMPROVEMENT_AUDIT.md` §6 (Impeccable critique 24/40), with screenshots of every route at 1280 and 375 px.

## 1. What exists today

| Route | View | Notes from the critique |
|---|---|---|
| `#/` | Dashboard | 7 equal quick actions, 10 jobs, 5 old errors, 8 checks: no next step |
| `#/connect` | Make a key / paste a key | Pairing is never shown as "this site ↔ that site"; scopes shown as `db:read` etc. |
| `#/environments`, `#/environments/:id` | Connections; detail holds **content sync** | URLs wrap one character per line at 375 px |
| `#/migrate` | 4-step wizard: Source & destination → What to migrate → Review → Confirm | Good confirm step; Beginner review shows batch size, chunk size, mirror, GUIDs |
| `#/jobs`, `#/jobs/:id` | Job list; live job with stage stepper | Stage stepper works; the report is a plain list |
| `#/replace` | Find & replace on this site | Duplicates the replace-row editor from Migrate |
| `#/backups` | Create / import / list | **Broken:** Actions column clipped at 1280 px, 4 stacked buttons, Restore and Delete both solid red, unpaginated |
| `#/profiles` | Saved migrations + schedules | |
| `#/history` | Jobs + audit log | Overlaps with Jobs |
| `#/settings`, `#/diagnostics` | Preferences, offsite storage, system checks | Settings mixes preferences with OAuth setup |

Backend facts the design has to respect:
- There is no standalone scan endpoint. Compatibility checks and warnings come from the job's `preparing` stage, and a **dry run** produces them without changing anything.
- Jobs run in the background (loopback kick, WP-Cron, CLI). The browser only watches.
- Every destructive action is already behind a typed confirmation checked on the server.

## 2. Information architecture

Navigation goes from 11 flat items to 4 groups. Every route stays, so bookmarks and docs keep working.

| Group | Items |
|---|---|
| **Move** | Copy a site (wizard), Content sync, Find & replace |
| **Safety** | Backups, Activity (Jobs and History merged: one list with a filter and the audit log as a tab) |
| **Connections** | Connected sites, Connect a site |
| **Settings** | Settings, Offsite storage (moved out of Settings), System checks |

Saved migrations (profiles) move into the wizard's first step as "Start from a saved migration", and into Activity for schedules. The `#/profiles` route stays as a list.

## 3. The organising picture: source → destination

One component, `.sf-route`, shows the two sites side by side: name, URL, environment type badge, and an arrow showing the direction. The destination is marked "will be overwritten" when that applies. It appears in five places:
1. Dashboard hero, for the last-used connection, with "Copy a site" as the one primary action.
2. Wizard header, on every step.
3. Confirm step and every destructive dialog (restore, rollback, sync apply).
4. Job page header.
5. Connected-site detail.

The typed confirmation becomes the destination's **full host with port** (today it's the bare host, which is ambiguous when two dev sites share `localhost`).

## 4. The guided migration flow

The wizard keeps its engine (`payload(w)`, the same API). The steps become:

1. **Sites**: pick a connected site and the direction, shown as `.sf-route`. "Start from a saved migration" lives here.
2. **What to copy**: presets first (Everything / Content only / Files only / Custom). Beginner mode hides tuning (batch size, chunk size, GUIDs, mirror) behind "Advanced options", closed by default.
3. **Scan**: runs a dry run automatically and shows the results as a checklist (§5). Blocked items stop the flow. Warnings need a tick saying "I understand".
4. **Review**: exactly what will happen, in plain sentences ("Replace 14 tables on staging.example.com", "Copy 1,203 files (412 MB)", "A backup of staging is taken first; you can roll back from Safety → Backups").
5. **Run**: the job page with the live stage stepper, current item and real progress.
6. **Done**: a summary (rows, files, replacements, warnings), the verification result, **Roll back** (secondary, with its own confirmation) and next steps ("Open the site", "Log in again on the destination" when users were replaced).

## 5. Scan and warning language

Five statuses, each shown as a dot and a word (never color alone):

| Status | Meaning | Blocks the run? |
|---|---|---|
| Ready | Checked, nothing to do | no |
| Warning | Will work, but read this (e.g. older plugin version on the other site) | no, needs acknowledgement |
| Needs attention | You must choose (e.g. unmapped references in sync, an incompatible table copied empty) | until chosen |
| Blocked | Cannot run (no write scope, generated-column schema mismatch, not enough disk space) | yes |
| Completed | Done and verified | — |

Every item answers: **what** was found, **why** it matters, **which part** is affected, **what to do**, plus a collapsed "Technical details" block with the raw message or table and column names. Server warnings move from free-text strings to `{code, level, part, message, detail}`. The UI keeps displaying old plain strings, so older peers still work.

## 6. Dangerous operations

- One rule: Delete is red; Restore and Roll back are outlined buttons with a warning icon. Never two red buttons side by side.
- Every destructive dialog shows `.sf-route`, what will change, the safety backup that is taken first, and how to undo it. The Restore dialog gains the backup's date, size and contents (tables, files).
- Typed confirmation stays for overwrite operations. The confirmation word is **not translated away**: the user types the host, which is language-independent, replacing English words like "delete" and "reject". Low-risk actions (cancel a pairing key, delete a partial upload) get a plain confirm dialog.

## 7. Components (changes to the existing design system)

The tokens in `assets/admin.css` stay: they pass contrast, and the critique called them coherent. Changes:
- Input border `#b9c0cc` (1.83:1) becomes a darker gray of at least 3:1 against white.
- New components: `.sf-route`, `.sf-scan` (status checklist with expandable details), `.sf-menu` (row overflow menu for backups and connections), `.sf-pager`, `.sf-summary` (completion stats).
- Tables: 10 rows per page; row actions collapse into `.sf-menu` below 960 px; card layout below 600 px.
- Mobile nav: grouped and scrollable with a visible scroll cue, or a select below 600 px.
- `docs/DESIGN_SYSTEM.md` replaces the root `DESIGN_SYSTEM.md`, which becomes a one-line pointer so existing links keep working.

## 8. Accessibility fixes (independent of the visual work, can ship earlier)

- Move `aria-live` from the app root to a dedicated status region. Error toasts use `role="alert"` and stay until dismissed.
- On route change: move focus to the view's `h1` and update `document.title`.
- Add a skip link past the SiteCourier nav. Announce the wizard step in the live region.
- Check focus order and 200 % zoom on Backups and the wizard.

## 9. Code structure

`assets/admin.js` (985 lines) splits into classic scripts loaded in order through `wp_enqueue_script` dependencies. There's still no build step, and each file stays readable:
`core.js` (h(), api, router, toasts, modals) · `components.js` · `views/*.js` (one per group).
Duplicated flows are merged first:
- environment approve/reject/revoke
- the replace-row editor
- the progress bar
- `typedModal` boilerplate (one helper)

Tests: extend the Playwright smoke test (`tests/e2e/ui`) to cover keyboard paths for the wizard, the restore dialog and the backups menu at 375 and 1280 px. Add `node --check` for every script in CI.

## 10. Order of work (inside 0.5.0)

1. Accessibility fixes (§8) and the Backups table fix. They are small and could go out early in a 0.4.x.
2. Split admin.js, merge duplicates, with no visual change. Playwright stays green.
3. `docs/DESIGN_SYSTEM.md`, then the new components (`.sf-route`, `.sf-scan`, `.sf-menu`, `.sf-pager`).
4. Reference screens: Dashboard, Connect / Connected sites, the migration flow. **Lead review of these three before the rest.**
5. The remaining screens on the same patterns: Backups, Activity, Sync, Find & replace, Settings, System checks.
6. Impeccable critique and polish, a keyboard walkthrough, screenshots at 375 / 768 / 1280.
