# TASKS — single source of truth

Status keys: `[x]` done + tested · `[~]` in progress · `[ ]` open. A box is ticked only with test evidence (see TESTING.md).

## Team / ownership
| Role | Who | Files |
|---|---|---|
| PM, architect, security-critical code (Security, Replacer, Db, pairing) | main agent | `includes/Security.php`, `Replacer.php`, `Db.php`, `Connections.php`, `RemoteApi.php` |
| Research | `researcher` agent | `MARKET_RESEARCH.md` |
| Bounded implementation | `implementer` agent | assigned per task |
| Independent security audit | `council-security` + fresh general-purpose agent (did not write engine) | `SECURITY_AUDIT.md` (report only) |
| QA | `qa` agent | `TESTING.md` evidence |

## Phase 1 — Research & architecture
- [x] Repo/tool inspection (PHP 8.5 local w/o mysqli; Docker 29; gitleaks; semgrep)
- [x] MARKET_RESEARCH.md
- [x] ARCHITECTURE.md, ARCHITECTURE_DECISIONS.md, THREAT_MODEL.md, PROJECT_BRIEF.md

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
- [ ] First release through CI (tests the `SVN_PASSWORD` secret)
- [ ] Install from wordpress.org on a clean site and activate

## Known limitations
- Multisite unsupported (v1).
- Real third-party hosting (cPanel/Plesk/managed) not tested; harness covers HTTP between two Docker sites with one-way reachability. HTTPS path relies on WordPress HTTP API defaults (sslverify on).
- Generated columns unsupported; only prefixed tables migrate.
- Sync: posts/pages/CPT only; IDs in custom fields not remapped (featured image remapped by file).
- MySQL 5.7/8.0 not tested; the harness uses MariaDB 10.11.
