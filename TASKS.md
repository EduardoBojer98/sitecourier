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
- [ ] Docker harness: site-a (server), site-b (local, reaches a; a cannot reach b), wp-cli
- [ ] Bootstrap, schema, activation/uninstall, multisite refusal
- [ ] Admin page + admin REST with single permission check
- [ ] Route-enumeration authorization test

## Phase 3 — Auth & connections
- [ ] Pairing code, pair request, approval, revoke
- [ ] HMAC signing, replay, rate limits, scopes
- [ ] SSRF/URL validation + `SITEFERRY_ALLOWED_HOSTS`
- [ ] Environments CRUD, client/project, diagnostics (ping)

## Phase 4 — Engine
- [ ] Jobs table, step runner, lock, retry, pause/resume/cancel
- [ ] DB structured schema + keyset export + temp import + atomic swap
- [ ] File manifests + chunked transfer + staging + finalize
- [ ] Resume after kill (proved in Docker)

## Phase 5 — Selective + URL replacement
- [ ] Replacer (serialized/JSON/nested) + unit tests
- [ ] Prefix rewrite
- [ ] Table/root selection, exclusions

## Phase 6 — Backup & recovery
- [ ] Pre-migration backup verification, rollback, manual backup, restore, retention
- [ ] Dry run

## Phase 7 — Environments, profiles, history
- [ ] Dashboard, profiles CRUD/duplicate/run, history, comparison

## Phase 8 — Sync (posts/pages/CPT)
- [ ] Change + conflict detection, resolution UI

## Phase 9 — Agency
- [ ] WP-CLI, schedules, hooks, production approval, notifications, destination-only warnings

## Phase 10 — Audit & QA
- [ ] Independent security audit, fixes, SECURITY_AUDIT.md
- [ ] QA scenario run, TESTING.md

## Phase 11 — Release
- [ ] README, SECURITY, PRIVACY, CONTRIBUTING, CODE_OF_CONDUCT, CHANGELOG, DESIGN_SYSTEM
- [ ] gitleaks clean, release zip via `git archive`, install test

## Known limitations
- Multisite unsupported (v1).
