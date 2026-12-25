# SiteCourier — Threat Model (STRIDE)

Version 1, 2026-12-03. Re-review whenever an entry point is added.

## 1. Assets
| Asset | Why it matters |
|---|---|
| Full database (users, hashes, orders, PII) | export = data breach |
| Files incl. `wp-config.php`, plugins | write = remote code execution |
| Connection secrets | equal to DB/file read/write on a peer |
| Pairing codes | lead to secrets |
| Backups (renamed tables, backup dir) | old copies of all of the above |
| Staging files | unvalidated incoming data |
| Audit log | evidence; must not hold secrets |

## 2. Trust boundaries & entry points
1. Browser → **Admin REST** `sitecourier/v1/admin/*` (cookie + nonce + capability).
2. Peer → **Remote REST** `sitecourier/v1/remote/*` (HMAC signature + scope), and `remote/pair` (one-time code).
3. Driver → peer **outbound HTTP** (SSRF surface).
4. **Remote data** → DB importer, file writer, replacer (untrusted input even from a paired peer).
5. **WP-CLI** (shell user is trusted, same as wp-config editor).
6. **WP-Cron** ticks (no user; only advances already-approved jobs).
7. **Filesystem**: storage dir under `wp-content`.

## 3. Threats and controls

| # | STRIDE | Threat | Control |
|---|---|---|---|
| T1 | E | Non-admin (editor, shop manager, subscriber) calls admin routes | one `permission_callback` = `current_user_can(sitecourier_capability)` on every admin route; automated test enumerates all routes as anon + subscriber + editor |
| T2 | S | CSRF against admin routes | `wp_rest` nonce required by core cookie auth; destructive jobs also need server-checked typed confirmation |
| T3 | S/E | Compromised admin account | inherent (admin can already install plugins); production approval by a **second** admin optional; audit log |
| T4 | S | Stolen pairing code | 15 min expiry, single use, 5 wrong tries burns it, per-IP rate limit, stored hashed, **owner must approve** request (shows the self-asserted name/URL plus the request IP); a request claiming the UUID of a non-revoked connection is refused |
| T5 | S | Stolen connection secret | AES-GCM at rest; never sent to JS; scopes; revoke; secret alone is useless without HTTPS access to the peer path |
| T6 | T/R | Replay of signed request | ±300 s window + nonce table (unique key, purged) ; body hash in signature |
| T7 | T | Tampering in transit | HTTPS with verification + HMAC over method, route, time, nonce, body hash; per-chunk sha256 |
| T8 | E | Malicious peer sends SQL/DDL | no SQL accepted; schema rebuilt from validated parts (identifier regex, type allow-list, enum/default literals escaped); rows via prepared inserts |
| T9 | E | Malicious peer writes files outside roots / to `wp-config.php` / via symlink | single path validator: relative only, no `..`/NUL/backslash tricks, `realpath` of parent inside root, refuse symlinks, deny list (`wp-config.php`, `.htaccess` outside uploads?, plugin's own dir, storage dir) |
| T10 | E | Object injection via serialized data | `Replacer` never calls `unserialize()` |
| T11 | I | Remote reads arbitrary files (`/etc/passwd`, `wp-config.php`) | reads limited to known roots under `wp-content`; same validator; `wp-config.php` never readable |
| T12 | I | Backups/staging fetched over the web | random dir name, `.htaccess` deny, `index.php`, `web.config`; files not guessable; never in uploads |
| T13 | S/I | SSRF: admin or peer makes us call internal services / cloud metadata | `wp_safe_remote_request`, no redirects, URL scheme/port checks, metadata IPs always blocked, private hosts only via wp-config `SITECOURIER_ALLOWED_HOSTS` |
| T14 | I | Secrets in logs/errors | log API never takes headers/secrets; remote errors return generic messages; diagnostics redact |
| T15 | D | Flood pair/remote endpoints, huge bodies | rate limits (per IP for pair, per key otherwise), body/chunk caps, rows per batch cap, job lock |
| T16 | T | Partial import corrupts destination | temp tables + row-count check + one atomic `RENAME`; files staged then moved with backup |
| T17 | T | Data loss: overwrite prod orders/users | dry run, destination-only record warnings (WooCommerce orders, newer posts/users), typed confirmation, optional second-admin approval for production, automatic backup, rollback |
| T18 | X | XSS via peer-supplied names/URLs in admin UI | JS renders with `textContent` only; server sanitizes on store |
| T19 | E | SQLi via table names / params | identifiers matched `^[A-Za-z0-9_$]{1,64}$` and against live table list; everything else `$wpdb->prepare` |
| T20 | — | Supply chain | zero runtime deps; dev deps pinned in `composer.lock`; `composer audit`; gitleaks pre-commit |
| T21 | E | Migration between differently trusted sites (e.g. compromised staging pushes to prod) | scopes let prod grant only `db:read`/`files:read` (pull-from-prod only, the default for new keys). Production approval and typed confirmation are enforced on the **driver** only: the destination's only control is the scopes it granted (see §4) |
| T22 | I | Multisite/other blogs' tables leaked | multisite unsupported, activation refused |
| T23 | I/E | Offsite storage address (S3 endpoint, WebDAV URL) used as an SSRF pivot | **0.3.4:** checked on save and pinned per request like peers (`RemoteClient::with_pin`); private/metadata hosts refused unless in `SITECOURIER_ALLOWED_HOSTS`; redirects only from the fixed Google/Dropbox APIs |
| T24 | T/E | Peer content in sync: unfiltered HTML (kses off regardless of `DISALLOW_UNFILTERED_HTML`) and serialized objects stored raw in postmeta | **0.4.0:** objects in meta never stored (`SyncRefs::has_object` matches an `O:`/`C:`/`E:` token anywhere, so leading whitespace or a signed length do not bypass it; source and destination); kses applied under `DISALLOW_UNFILTERED_HTML`. Without the constant, peer HTML keeps the same trust as a migration |
| T25 | T | Incomplete or hostile source file list + mirror ⇒ mass delete on the destination | **0.3.4:** `incomplete` flag in manifests; mirror deletions skipped for a root when incomplete, empty, or deleting more than half (min. 100) |
| T26 | T | Ambiguous sync key `slug\|type` on hierarchical types ⇒ wrong post overwritten | **0.4.0:** full-path keys; duplicate keys reported and never acted on; key must match type and slug in `sync_put`. IDs resolved only from reference keys the destination looks up itself, with its own ID spec |
| T27 | S/E | `nopriv` AJAX entry points (`sitecourier_kick`, relogin) | listed here as entry points; *open:* time-bound kick HMAC, bind relogin to a job |
| T28 | D | Anonymous callers write rate-limit transients before the key lookup | *open:* look up the key first |
| T29 | I | Plaintext, unsigned backup zips (offsite and in storage) | optional AES password; *open:* warning + manifest HMAC |
| T30 | I | `files:read` reaches secrets outside the exact-name deny list (other plugins' backups, `.env*`) | *open:* pattern deny list |
| T31 | E | Update channel without signature (GitHub build only); CI actions on mutable refs | **0.3.4:** wordpress.org deploy action pinned to a SHA; *open:* package hash check |
| T32 | R | Env-type, scope and approval-setting changes missing from the audit log | *open:* field-level log rows |
| T33 | T | Silent truncation when a non-strict session writes into a narrower column | relevant to generated-column support (0.4.1): require exact column type match |
| T34 | I | Order activity (dates, counts over time) disclosed to a connected site through the dry-run checks | **0.5.0:** order dates are not in `info`; `orders_last` needs `db:read` and `orders_newer` needs `db:write`, which already allow more. `files_check` (`files:write`) names roots only, never paths. The total order count stays in `info`, as before (ADR-016) |

## 4. Residual risks (accepted, documented)
- **Any write scope is equivalent to administrator access plus code execution on the granting site.** `db:write` can replace `users`, `usermeta` and `options` (create an admin, change `active_plugins`; WordPress later unserializes imported options), `files:write` can place PHP code (only drop-ins, logs, caches and SiteCourier's own folders are refused), `backup` can restore any old backup. A pull or sync source likewise controls the data it sends. Grant write scopes only to peers you trust as much as the site itself; production sites should grant read scopes only and be pulled from.
- Production approval, typed confirmation and env type are enforced by the driver site's admins; a single admin there can relabel an environment or turn approval off (logged).
- Backups created by a peer's swap are pruned only by the receiving site's daily job and never when younger than 3 days, so a peer cannot quickly flush rollback history; disk use can grow meanwhile.
- SSRF: public hosts are resolved once, every A/AAAA address must be public, and curl is pinned to the checked address. Hosts listed in `SITECOURIER_ALLOWED_HOSTS` skip the private-range check by design.
- Two installs sharing one database: tables of a nested prefix (`wp_shop_` under `wp_`) are skipped when they look like a WordPress install; `sf*` work tables are not prefixed per install.
- Rotating WordPress salts invalidates stored secrets (re-pair).
- `SITECOURIER_ALLOWED_HOSTS` with plain HTTP exposes traffic on that network; for LAN/dev only.
- `.htaccess` is ignored by nginx; protection there relies on the random directory name and `index.php` (documented nginx rule in README).
