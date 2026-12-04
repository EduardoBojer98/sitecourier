# WordPress Migration Plugins: Market Research

Date: 2026-12-03

Legend: **[V]** verified from a primary page listed in Sources. **[U]** unverified, marketing claim, or recalled from memory and not re-checked. Only five pages were fetched; re-check every [U] item before relying on it.

## 1. Scope

Five products: WP Migrate (Delicious Brains / WP Engine), Duplicator (Snap Creek / Awesome Motive), All-in-One WP Migration (ServMask), BlogVault, Migrate Guru. Open-source references: WP-CLI `search-replace`, interconnect-it Search-Replace-DB, WordPress REST API / Application Passwords. Goal: find where a free, self-hosted, peer-to-peer, security-first plugin with no telemetry and no external service can differ.

## 2. Products

### 2.1 WP Migrate (formerly WP Migrate DB / DB Pro)
- **Features:** DB export, find-and-replace, push/pull. Media/theme/plugin files, multisite, WP-CLI and profiles are paid [U for tier split].
- **Approach [V]:** automates export → find-replace → transfer → import. Push and pull. Data goes into temporary tables with a special prefix, renamed over live tables at the end. Overwrites transferred tables, no merge.
- **Localhost/NAT [U]:** remote must be reachable over HTTPS, so a local site can only initiate. No relay confirmed.
- **Auth [V]:** secret connection key checked per request; push/pull must be enabled on the remote; HTTPS; transferred data signed with the key.
- **Serialized data [V]:** serialization-aware find-and-replace.
- **Large sites [V]:** INSERTs sent in small chunks to respect POST/memory limits. Resumability not described [U].
- **Backups [U]:** destination backup before import advertised elsewhere.
- **UX [U]:** copy/paste connection key between two wp-admin screens.

### 2.2 Duplicator (Lite / Pro) — facts from wordpress.org/plugins/duplicator
- **Stats [V]:** v5.2.0, 1M+ installs, WP 6.2+, PHP 7.4+.
- **Free [V]:** chunked backup engine for strict timeouts, selectable archive/DB engines, AES-256 encrypted archives, one-click restore, migration wizard, cloning, local storage with retention, Duplicator Cloud.
- **Free limits [V]:** no multisite, no scheduled backups, no staging; forum support only.
- **Pro [V]:** scheduling, staging, multisite, cloud storages, recovery points, WP-CLI, failure emails.
- **Approach [U]:** archive + installer built on source, uploaded to target. No pairing; security boundary is whoever holds the archive (archives can be encrypted [V]).
- **Security [U]:** a 2020 path-traversal issue is recalled (CVE-2020-11738) — verify on NVD/WPScan before citing. General risk class: installer/archive files left in webroot.

### 2.3 All-in-One WP Migration (ServMask) — facts from wordpress.org plugin page
- **Stats [V]:** v7.114, 5M+ installs.
- **Features [V]:** single `.wpress` archive export/backup; import by upload.
- **Limits [V]:** free restore capped by host upload limit; bypass, one-click restore and WP-CLI need the paid Unlimited Extension; multisite paid.
- **Weaknesses [V]:** recent reviews report stuck/failed imports and object to paid restore.
- **Serialized data [U]:** claimed.

### 2.4 BlogVault [all U]
SaaS backup/migration: plugin sends data to the vendor cloud, which restores to the target. Incremental, versioned cloud backups, staging. Requires a vendor account; site data leaves to a third party; localhost generally unsupported.

### 2.5 Migrate Guru (BlogVault sibling) [all U]
Free relay service: vendor servers pull from source and push to destination. Needs a reachable source and an email to the vendor; no localhost support; no rollback beyond keeping the source.

## 3. Open-source references

### 3.1 WP-CLI `search-replace` [V]
SQL replace by default, PHP for serialized columns; `--precise` forces PHP for all columns; `--recurse-objects` on by default; `--dry-run`, `--export`, `--skip-columns`. Doesn't change primary keys; skips tables without a PK.
**Lesson:** replace in PHP with serialization handling; always offer a dry run. (SiteCourier goes further: no `unserialize()` at all — ADR-009.)

### 3.2 interconnect-it Search-Replace-DB [V, README]
Standalone script, dry run, include/exclude, regex, batch size. v4.1 stopped pre-filling DB credentials because a forgotten script is a risk — standalone entry points are a hazard.

### 3.3 REST API / Application Passwords [U]
Core since WP 5.6, per-user, Basic auth, HTTPS by default. They grant a full user's capabilities, so a scoped, revocable machine credential is safer for site-to-site access (ADR-005).

## 4. Feature comparison

| Capability | WP Migrate | Duplicator | AIO WP Migration | BlogVault | Migrate Guru | **SiteCourier (target)** |
|---|---|---|---|---|---|---|
| Model | Push/pull | Archive + installer | Archive | SaaS relay | SaaS relay | Push/pull, P2P |
| External server | No | No (cloud optional) | No | Yes [U] | Yes [U] | **No** |
| Localhost | From local side [U] | Manual move [U] | Manual move | No [U] | No [U] | **Yes, local drives** |
| Pairing | Key + signed data [V] | None | None | Account [U] | Account [U] | **One-time code + approval + HMAC + scopes** |
| Serialized-safe replace | Yes [V] | Yes [U] | Claimed [U] | Claimed [U] | Claimed [U] | **Yes, no unserialize** |
| Chunking | Yes [V] | Yes [V] | Upload-limited [V] | Claimed [U] | Claimed [U] | **Yes** |
| Resumable | Unknown | Unknown | Stuck imports reported [V] | Claimed [U] | Claimed [U] | **Yes (persistent cursors)** |
| Backup/rollback | Not on page [V] | Pro [V] | Paid one-click [V] | Core [U] | No [U] | **Free, automatic** |
| WP-CLI | Paid [U] | Pro [V] | Paid [V] | ? | ? | **Free** |

## 5. Security considerations
1. Never leave standalone PHP entry points (installers, scripts) on disk.
2. Pairing keys granting full DB/file access are high-value: make them one-time, approved, scoped, revocable; sign every request.
3. HTTPS only, no downgrade, no disabled certificate checks.
4. No `unserialize()` on remote data.
5. Rate-limit and log failed pairing attempts.
6. Every overwrite needs a verified backup and rollback.
7. Cite CVEs only from NVD/WPScan.

## 6. Market strengths and weaknesses
**Strengths:** AIOWPM simplicity; Duplicator's chunked engine and encryption; WP Migrate's direct signed transfer and temp-table swap; WP-CLI's serialized replacement.
**Weaknesses:** free tiers gate large restores, WP-CLI, scheduling; SaaS tools ship site data to a third party; archive tools hit upload/timeout limits.

## 7. Opportunities and differentiation
- Fully free: no size cap, no paid restore, free WP-CLI and rollback.
- Local-to-hosting and hosting-to-local without relay (local site always drives).
- Resumable chunked transfer with per-chunk hashes.
- Temp-table swap whose renamed originals are an instant backup.
- No telemetry, no account, no external service, local audit log.
- Documented threat model and reviewable code with no runtime dependencies.

## 8. Sources
- https://deliciousbrains.com/wp-migrate-db-pro/doc/how-it-works/ (fetched 2026-12-03)
- https://developer.wordpress.org/cli/commands/search-replace/ (fetched 2026-12-03)
- https://wordpress.org/plugins/all-in-one-wp-migration/ (fetched 2026-12-03)
- https://wordpress.org/plugins/duplicator/ (fetched 2026-12-03)
- https://github.com/interconnectit/Search-Replace-DB (fetched 2026-12-03)
- Not yet verified: developer.wordpress.org/rest-api, Application Passwords guide, blogvault.net, migrateguru.com, wpscan.com, nvd.nist.gov
