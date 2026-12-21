# SiteCourier security audit (v0.1.0)

> **Follow-up audit of 0.3.3 (2026-12-21):** an independent reviewer found 0 Critical, 0 High, 4 Medium, 15 Low and 10 Info. Fixed in 0.3.4: M-1 (offsite SSRF) and M-3 (mirror deletions from an incomplete list). Planned for 0.4.0: M-2 (sync trusts peer HTML and serialized meta) and M-4 (ambiguous sync keys). Details, the open Low items and the new threat-model rows T23–T33 are in [`docs/IMPROVEMENT_AUDIT.md`](docs/IMPROVEMENT_AUDIT.md) §4 and [`THREAT_MODEL.md`](THREAT_MODEL.md).

Date: 2026-12-03. Two independent reviewers, neither of whom wrote the engine, audited the code. The lead then checked every finding against the code, fixed it and re-tested.

## Scope
- All of `includes/`, `sitecourier.php`, `uninstall.php`, and the DOM builder plus data sinks in `assets/admin.js`.
- Threat model: `THREAT_MODEL.md`.

**Attacker positions considered:**
- anonymous visitor
- subscriber or editor
- malicious paired peer
- MITM on an allow-listed plain-HTTP host
- compromised source pushing to production

## Method and tools
| Step | Who | Result |
|---|---|---|
| Static review, line by line | Reviewer 1 (general-purpose, Opus) | 20 findings (F1–F20) |
| Static review | Reviewer 2 (council-security) | 6 Medium, 11 Low, Info |
| Exploit reproduction on the Docker harness | Reviewer 1 | F1, F2, F3, F6, F8 reproduced |
| `semgrep --config p/php --config p/secrets` | Reviewer 1, rerun by lead | 0 findings |
| `gitleaks detect` | Reviewer 1, rerun by lead before commit | no leaks |
| `composer audit` | Reviewer 1 | no advisories |
| `php -l` on all PHP | lead | clean |
| Grep for `unserialize`, `$_FILES`, archive handling, AJAX handlers | Reviewer 1 | none in plugin code |
| Regression tests | lead | `tests/unit/*`, `tests/e2e/attacks.php`, `tests/e2e/audit.php`, `tests/e2e/sync2.php` |

## Result
**No Critical or High findings.** No path was found to unauthenticated code execution, SQL injection, path traversal or XSS.

Every Medium finding is fixed. So are most Lows. The rest are documented as accepted residual risks in `THREAT_MODEL.md` §4.

| ID | Severity | Finding | Fix | Verified by |
|---|---|---|---|---|
| F1 | Medium (real bug) | `Backups::record()` returned the audit-log row id instead of the backup id, so rollback could target the wrong backup | id captured before `Log::add` (`Backups.php`) | `audit.php`: "record returns the backup id"; rollback suite |
| F2 | Medium | A restore whose DB step failed was later marked `restored` | status set to `restoring` only after the atomic `Db::restore` succeeds | `audit.php`: "failed restore leaves backup available" |
| F3 / M6 | Medium | Replacer: nested serialized strings reset the depth counter (stack and memory DoS) | depth carried through `replace()`, capped at 512; too-deep values are left unchanged and counted as skipped | unit `test_deeply_nested_serialized_strings_are_bounded` (3000 levels) |
| M1 | Medium | `dry_run` on restore jobs skipped production approval and the busy lock, then restored for real | `dry_run` only applies to migrations | `audit.php`: "restore job cannot be a dry run" |
| M2 / F5 | Medium | A peer could create fake backup records and trigger pruning, deleting real rollbacks | `files_finalize` records only when something was actually backed up. Peer swaps no longer prune. A daily prune on the receiving site never removes backups younger than 3 days | code review; rollback and scenarios suites |
| M3 | Medium | Content sync apply had no typed confirmation | server-side typed destination host; the UI asks for it | `sync2.php`: "apply requires typed destination host" |
| M4 / F16 | Medium | `db_rows` on `options` sent SiteCourier's own options (site key, pairing hash, storage dir name) to `db:read` peers | `Db::own_rows_filter`: rows and counts exclude `sitecourier\_%` | `attacks.php`: "options export omits SiteCourier's own options" |
| M5 / F9 | Medium | SSRF gaps: IPv6 literals, AAAA-only names, DNS rebinding, 100.64/10, mapped IPv4 | `Security::public_ips()` checks every A/AAAA address (no private, reserved, shared or metadata ranges). `RemoteClient` pins curl to the checked IP (`CURLOPT_RESOLVE`). Responses capped at 16 MB | unit `test_public_ips_rejects_private_reserved_and_metadata` |
| F4 | Medium (doc) | The threat model said `db:write` "can't run code" | text corrected: any write scope is equivalent to admin plus code execution. New keys default to read-only scopes | `THREAT_MODEL.md` §4 |
| F6 | Medium (precondition) | Another install with a nested prefix (`wp_shop_`) in the same DB was visible and replaceable | `Db::tables()` skips nested-prefix tables that look like a WordPress install | code review (see residual risk for `sf*` work tables) |
| F7 | Low | Approval card showed only self-asserted identity; a re-pair could overwrite an active connection; empty scopes meant all scopes | request IP shown; re-pairing onto a non-revoked connection refused and logged; default scopes `db:read,files:read` | code review; security suite |
| F8 / LOW-4 | Low | Sliding-window rate limits let a flood lock out a peer or block pairing indefinitely | fixed windows, so hits never extend the lockout | security suite (rate limit still enforced) |
| F10 | Low | Scheduled jobs had `created_by=0`, so the scheduling admin could approve their own production job | the scheduling admin is stored and becomes the job creator | code review |
| F11 | Low | `files_read`/`files_write` ignored `ALWAYS_EXCLUDE` (debug.log, drop-ins, other backup plugins) | exclusions are enforced on direct read and write | `attacks.php`: "drop-in write refused", "debug.log read refused" |
| F12 / LOW-9 | Low | Job lock was not owner-checked; a late runner could overwrite state | step loop checks its `lock_token`, renews the lock each unit and stops if another runner took over; release only by the owner | resume suite |
| F13 | Low | `cleanup_stale` race; no audit line; touched restore jobs | conditional UPDATE, logged, migrations only | code review |
| F14 / LOW-5 | Low | An unsigned error reply could mark a connection revoked | local state is never changed from an unsigned reply | code review |
| F15 / LOW-1 | Low | SQL error text (may quote row data) returned to peers | generic message to the peer; detail written to the local activity log | `attacks.php`: "error reply carries no SQL detail" |
| F17 | Info | Dev/test PHP reachable over HTTP in a git checkout | every dev/test script exits unless run from CLI; excluded from release zip via `.gitattributes` | release zip listing |
| F19 / LOW-2 | Info | ENUM/SET literal parsing assumed backslash escapes | `import_session` removes `NO_BACKSLASH_ESCAPES` | code review |
| F20 / LOW-3 | Info | Case-insensitive table or file names bypassed the `sitecourier_` and own-dir guards | `stripos` / `strcasecmp` | `attacks.php`: "mixed case refused" |
| LOW-6 | Low | Peer `info` stored unbounded | capped at 64 KB | code review |
| LOW-8 | Low | `$` accepted a trailing newline in identifier, uuid and job-key checks | `D` modifier | unit `test_trailing_newline_rejected` |

## Accepted residual risks (not fixed in v0.1.0)
- **Write scopes mean full trust.** `db:write`, `files:write` and `backup` let a peer take over the granting site. The destination does not enforce its own approval for incoming swaps; only the scopes it granted protect it. Production sites should grant read scopes only.
- **`info` op (F18, LOW-7).** Any approved peer gets a fingerprint: versions, plugins, paths and counts. This is needed for compatibility checks and comparison.
- **Single-admin relabelling (F10, T3).** One admin can change the env type or turn approval off. These actions are logged.
- **nginx.** Storage protection relies on the random directory name unless the documented `deny` rule is added.
- **Shared database.** `sf*` work tables are not prefixed per install.
- **Orphan staging (LOW-10).** A `files:write` peer can leave orphan staging directories; there is no automatic quota.

## Not verified
- End-to-end memory exhaustion through a real comment or bio (the Replacer fix is unit-tested).
- A live DNS-rebinding attack. Pinning cannot be exercised in the harness, because the harness hosts are allow-listed.
- A `NO_BACKSLASH_ESCAPES` payload; case-insensitive filesystems; real HTTPS hosting.
