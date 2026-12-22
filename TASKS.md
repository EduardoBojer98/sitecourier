# TASKS — single source of truth

Status keys: `[x]` done + tested · `[~]` in progress · `[ ]` open. A box is ticked only with test evidence (see TESTING.md).

## Team / ownership
| Role | Who | Files |
|---|---|---|
| PM, architect, security-critical code (Security, Replacer, Db, pairing) | main agent | `includes/Security.php`, `Replacer.php`, `Db.php`, `Connections.php`, `RemoteApi.php` |
| Bounded implementation | `implementer` agent | assigned per task |
| Independent security audit | `council-security` + fresh general-purpose agent (did not write engine) | `SECURITY_AUDIT.md` (report only) |
| QA | `qa` agent | `TESTING.md` evidence |

## Phase 1 — Research & architecture
- [x] Repo/tool inspection (PHP 8.5 local w/o mysqli; Docker 29; gitleaks; semgrep)
- [x] Market research, project brief (since removed)
- [x] ARCHITECTURE.md, ARCHITECTURE_DECISIONS.md, THREAT_MODEL.md

## Phase 2 — Foundation
- [x] Docker harness: site-a (server), site-b (local, reaches a; a cannot reach b), wp-cli
- [x] Bootstrap, schema, activation/uninstall, multisite refusal
- [x] Admin page + admin REST with single permission check
- [x] Route-enumeration authorization test

## Phase 3 — Auth & connections
- [x] Pairing code, pair request, approval, revoke
- [x] HMAC signing, replay, rate limits, scopes
- [x] SSRF/URL validation + `SITECOURIER_ALLOWED_HOSTS`
- [x] Environments CRUD, client/project, diagnostics (ping)

## Phase 4 — Engine
- [x] Jobs table, step runner, lock, retry, pause/resume/cancel
- [x] DB structured schema + keyset export + temp import + atomic swap
- [x] File manifests + chunked transfer + staging + finalize
- [x] Resume after kill (proved in Docker)

## Phase 5 — Selective + URL replacement
- [x] Replacer (serialized/JSON/nested) + unit tests
- [x] Prefix rewrite
- [x] Table/root selection, exclusions

## Phase 6 — Backup & recovery
- [x] Pre-migration backup verification, rollback, manual backup, restore, retention
- [x] Dry run

## Phase 7 — Environments, profiles, history
- [x] Dashboard, profiles CRUD/duplicate/run, history, comparison

## Phase 8 — Sync (posts/pages/CPT)
- [x] Change + conflict detection, resolution UI

## Phase 9 — Agency
- [x] WP-CLI, schedules, hooks, production approval, notifications, destination-only warnings

## Phase 10 — Audit & QA
- [x] Independent security audit (two reviewers): 0 Critical/High; all Medium fixed with regression tests; SECURITY_AUDIT.md
- [x] QA scenario run, TESTING.md

## Phase 11 — Release
- [x] README, SECURITY, PRIVACY, CONTRIBUTING, CODE_OF_CONDUCT, CHANGELOG, DESIGN_SYSTEM
- [x] gitleaks clean, release zip via `git archive`, install test

## Phase 12 — wordpress.org
- [x] Review fixes for 0.3.1 and 0.3.2; ownership verified by DNS; approved 2026-12-20
- [x] 0.3.2 published to SVN (r3882616): trunk, `tags/0.3.2`, banners, icons, screenshots
- [x] CI: `develop` tests and builds zips; `main` releases new versions to SVN and GitHub
- [x] First release through CI: 0.3.3 on 2026-12-21 (SVN r3883344, GitHub `v0.3.3`)
- [x] Install from wordpress.org on a clean site and activate (0.4.0, 2026-12-22: throwaway WP 6.7 / PHP 8.1, schema version 3, a backup job completes, no `Updater.php` in the wordpress.org build)

## Phase 13 — Improvement initiative (see `docs/IMPROVEMENT_AUDIT.md`)
- [x] Stage 1 audit: security, backend/reliability, QA/CI, UI critique (2026-12-21)
- [x] 0.3.4 data-safety patch: sync slashing, swap crash window, file resume, mirror guard, sync 5000 cap, offsite SSRF, admin.js fallback, CI pins (tests in TESTING.md)
- [x] 0.3.4 released 2026-12-21 (PR #2 merged; GitHub release `v0.3.4`)
- [x] Branch protection applied 2026-12-22: `main` needs a PR and the `build` check, `develop` blocks force pushes and deletion (admins included)
- [x] 0.4.0 sync rework + ID remapping (ADR-014), on `feature/0.4.0-sync`:
  - [x] `SyncRefs` value codec (int, comma list, flat serialized list) + unit tests
  - [x] path keys, ambiguity and slug checks; protocol `v: 2` / `sync2` gate
  - [x] reference keys in index/get/put; destination ID spec (allow-list + ACF); normalised hash
  - [x] snapshot backup before apply, restore via Backups (kind `sync`)
  - [x] M-2: object meta refused, kses under `DISALLOW_UNFILTERED_HTML`
  - [x] scan: ambiguous / unmapped / objects; apply: acknowledgement, second pass; admin UI
  - [x] e2e on dev sites (`sync_v2.sh` 33/33, incl. ACF stand-in); independent review approved after fixes; browser check of the scan notes
  - [ ] still open: test against a real ACF install (block-content IDs remapped in 0.4.1)
  - [x] 0.4.0 released 2026-12-22 (PR #3 into `develop`, PR #4 into `main`; wordpress.org SVN tag `0.4.0`, GitHub release `v0.4.0`)
- [x] Reliability R-3 (offsets), R-4..R-12, resumable SiteFerry adoption (tests in TESTING.md) — ships in 0.4.0
- [x] Generated columns (ADR-015; LIKE + exact column match + preflight; MySQL 8.4 in a throwaway harness) — ships in 0.4.0
- [x] Performance P-1, P-3, P-4, P-7, P-10 — ships in 0.4.0
- [x] Redesign steps 1–5 (`docs/REDESIGN_PLAN.md`): a11y fixes, Backups table, `core.js` split, design system in `docs/`, `.sf-route/.sf-menu/.sf-pager`, Dashboard, wizard, job page, remaining tables; keyboard spec — ships in 0.4.0
  - [ ] not done: views split per file, merged Jobs/History "Activity", automatic scan step in the wizard, structured server warnings, typed host with port, Restore dialog file sizes
- [x] Multisite feasibility report (`docs/MULTISITE_FEASIBILITY.md`; recommends keeping it blocked)
- [ ] Not done from the audit: P-2, P-6, P-8
- [x] R-3 disk-bucketed file diff (`tests/e2e/files_bucket.sh`) — 0.4.1
- [x] Sync: IDs inside post content remapped (ADR-014 addendum, core blocks + `wp-image-N`) — 0.4.1
- [x] 0.4.1 released 2026-12-22 (PR #5; wordpress.org SVN tag `0.4.1`, GitHub release `v0.4.1`)

## Known limitations
- Multisite unsupported (v1).
- Real third-party hosting (cPanel/Plesk/managed) not tested; harness covers HTTP between two Docker sites with one-way reachability. HTTPS path relies on WordPress HTTP API defaults (sslverify on).
- Generated columns migrate only when both sites have exactly the same columns (ADR-015); only prefixed tables migrate.
- Sync: posts/pages/CPT only; IDs inside post content are remapped only for core blocks (not third-party blocks, `[gallery]` shortcodes or `?attachment_id=` links); custom-field IDs only for the allow-list and ACF; at most 5000 posts per side (deletions not proposed beyond that).
- MySQL 5.7/8.0 not tested; the harness uses MariaDB 10.11, and core suites also ran on MySQL 8.4.
