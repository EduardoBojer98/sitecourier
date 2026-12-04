<div align="center">

# 📦 SiteCourier

**Secure, self-hosted WordPress migrations, backups and environment management.**

Push, pull and clone sites between local, staging and production: no account, no cloud relay, no telemetry.

![Version](https://img.shields.io/badge/version-0.2.0-2563eb)
![WordPress](https://img.shields.io/badge/WordPress-6.2%2B-21759b?logo=wordpress&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php&logoColor=white)
![License](https://img.shields.io/badge/license-GPL--2.0--or--later-16a34a)
![Status](https://img.shields.io/badge/status-pre--release-f59e0b)

[Download](https://github.com/EduardoBojer98/sitecourier/releases/latest) · [Features](#-features) · [Quick start](#-quick-start) · [How it works](#-how-it-works) · [WP-CLI](#-wp-cli) · [Security](#-security) · [Development](#-development)

</div>

---

> [!NOTE]
> **0.2.0 is a pre-release.** Every feature below is implemented and covered by the tests in [`TESTING.md`](TESTING.md).
> It has been tested on two real WordPress sites in Docker, but not yet on third-party hosting (cPanel, Plesk, managed hosts).
> Read [`SECURITY_AUDIT.md`](SECURITY_AUDIT.md) before using it on production.

## ✨ Features

| | |
|---|---|
| 🔐 **Secure pairing** | A one-time key, approved by the other site's admin. After that, every request is HMAC-signed, time-limited, replay-protected and limited to the scopes you grant. You can revoke a connection at any time. |
| 🔁 **Push · Pull · Clone** | Migrate the database, uploads, themes, plugins, must-use plugins and languages. Take everything, or pick individual tables, themes, plugins and exclusion patterns. |
| 🏠 **Local ↔ hosting, no tunnel** | The site that can reach the other always drives the job, so a laptop behind NAT can push to *and* pull from a live server. |
| 🧬 **Serialization-safe URL replacement** | Handles serialized (nested and double-serialized), JSON-escaped and URL-encoded values without ever calling `unserialize()`. A different table prefix on each side is handled too. |
| 🗄️ **Atomic database import** | Data goes into staging tables first and its row counts are checked. It is then swapped in with a single `RENAME`, and the old tables become an instant backup. No SQL from the other site is ever executed. |
| ⏯️ **Resumable jobs** | Work runs in short steps that save their position. You can close the tab and come back; a killed job resumes exactly where it stopped. The browser, WP-Cron and WP-CLI all drive the same engine. |
| ⏪ **Backups & one-click rollback** | Every migration keeps a verified backup. Restoring first saves the current state as a new backup, so nothing is lost. Manual backups and retention are included. |
| ☁️ **Offsite backups** | Download any backup as a portable zip, import one on another site, or copy backups automatically to Google Drive, Dropbox, any S3-compatible storage (AWS, Backblaze B2, Cloudflare R2, Wasabi, DigitalOcean Spaces, MinIO) or WebDAV (Nextcloud, ownCloud, NAS). |
| ⚡ **Fast transfers** | Small files travel in bundles of up to 4 MB, four requests at a time, gzip-compressed. Jobs keep running after you close the tab. |
| 🔍 **Dry run** | Preview the tables, rows, files, bytes, sample replacements and warnings before anything changes. |
| 🛡️ **Production guardrails** | Type the destination domain to start (checked on the server). Get warnings about posts, users or WooCommerce orders that exist only on the destination. Optionally require approval from a second admin. |
| 🗂️ **Agency-ready** | Environments grouped by client and project, side-by-side comparison, saved profiles and schedules, history, an audit log, e-mail notifications and developer hooks. |
| 📝 **Content sync** | Sync posts, pages and custom post types with change and conflict detection. Deletes go to the Trash. |
| 🧑‍💻 **Beginner & Advanced modes** | A guided wizard for most users and full control for developers. Both run on the same backend. |

## 🚀 Quick start

**Requirements:**
- WordPress 6.2+, single site only (multisite is refused at activation).
- PHP 7.4+ with OpenSSL.
- MySQL 5.7+ or MariaDB 10.3+.
- HTTPS on the site being called.

1. **Install** the [latest release zip](https://github.com/EduardoBojer98/sitecourier/releases/latest) (`sitecourier-x.y.z.zip`) on **both** sites: *Plugins → Add New → Upload*, then activate.
2. **Create a key** on the site you want to connect *to* (usually live): *SiteCourier → Connect → Let another site connect*.
   - The key works once and expires after 15 minutes.
   - It grants read access by default.
3. **Paste the key** on the other site: *Connect → Connect to another site*.
4. **Approve** the request on the first site's dashboard. The approval card shows the IP the request came from.
5. **Migrate.** *Migrate → choose the environment → Copy this site to… / Bring a site here → review → type the destination domain → start.*

Something looks wrong afterwards? Open the job and click **Roll back**.

> [!IMPORTANT]
> **Upgrading from SiteFerry?** This plugin was called SiteFerry until 0.1.x. Upload SiteCourier, deactivate SiteFerry, activate SiteCourier, then delete the SiteFerry folder. Connections, jobs, backups and settings carry over automatically. Update **both** connected sites: SiteFerry and SiteCourier cannot talk to each other.

## 🧭 How it works

```mermaid
sequenceDiagram
    participant L as Local site (driver)
    participant H as Hosting site
    Note over L,H: Pairing: one-time key + owner approval
    L->>H: signed request (HMAC, nonce, timestamp, scope)
    H-->>L: signed response
    Note over L: Pull: read schema, rows and files from H,<br/>rewrite URLs locally, stage, verify, swap
    Note over L: Push: send staged rows and file chunks to H,<br/>H verifies counts and swaps atomically
```

The hosting site **never** opens a connection to your laptop. Both directions are driven by the site that can reach the other.

| Source → Destination | How | Requirement |
|---|---|---|
| Local → Hosting | Pair local with hosting, **push** | Local can reach the hosting URL over HTTPS |
| Hosting → Local | Pair local with hosting, **pull** | Same; hosting never connects to you |
| Hosting A → Hosting B | Either side pairs, then push or pull | The called site uses HTTPS |
| Local A → Local B | Either side pairs | List both hosts in `SITECOURIER_ALLOWED_HOSTS` |
| Neither reachable | Not supported directly | Expose one through a tunnel you control (Cloudflare Tunnel, Tailscale Funnel, ngrok) |

Private, loopback and plain-HTTP hosts are blocked by default (SSRF protection). For development only, allow specific hosts in `wp-config.php` on the calling site:

```php
define( 'SITECOURIER_ALLOWED_HOSTS', 'mysite.local,staging.lan' );
```

Cloud metadata addresses are always blocked, and TLS certificate checks are never disabled.

## 🧑‍💻 WP-CLI

```bash
wp sitecourier key --scopes=db:read,files:read        # on the server: one-time connection key
wp sitecourier connect <key> --name="Live" --type=production
wp sitecourier approve <id>                            # on the server
wp sitecourier migrate <env> --direction=pull --db --files=uploads,themes,plugins --dry-run
wp sitecourier migrate <env> --direction=push --db --tables=options,posts --yes
wp sitecourier jobs | wp sitecourier job <id> | wp sitecourier run <id>
wp sitecourier job_action pause|resume|cancel|approve <id>
wp sitecourier rollback <job-id> --yes
wp sitecourier backup --roots=themes,plugins | wp sitecourier backups | wp sitecourier restore <id> --yes
wp sitecourier profile list | wp sitecourier profile run <id> --yes
```

<details>
<summary><b>Developer hooks</b></summary>

- **Filters:**
  - `sitecourier_capability` (default `manage_options`)
  - `sitecourier_excluded_tables`
  - `sitecourier_replacements`
  - `sitecourier_job_params`
  - `sitecourier_time_budget`
  - `sitecourier_allow_self_approval`
- **Actions:**
  - `sitecourier_job_started`
  - `sitecourier_job_completed`
  - `sitecourier_job_failed`
  - `sitecourier_after_swap`

</details>

## 🔒 Security

- **Admins only.** Every admin REST route is gated by one capability check, enforced on the server.
- **Signed remote API.** It uses HMAC-SHA256 over method, route, timestamp, nonce and body hash, with a ±5 min window and a nonce table against replays. Responses are signed too.
- **Scopes:** `db:read`, `db:write`, `files:read`, `files:write`, `backup`.
  - **Any write scope means full trust:** it is equivalent to admin access on the granting site.
  - Production sites should grant read scopes only and be *pulled from*.
- **Secrets** are stored AES-256-GCM encrypted, with keys derived from your WordPress salts. If you change the salts, reconnect the sites.
- **Path safety.** Paths reject traversal and symlinks. Drop-ins, logs, caches and other backup plugins' files are never transferred.
- **Backups** live in `wp-content/sitecourier-storage-<random>/`, with Apache and IIS deny rules. **On nginx, add:**
  ```nginx
  location ~* /wp-content/sitecourier-storage- { deny all; }
  ```
- **Independent audit.** Two independent reviews found no Critical or High issues, and all Medium findings are fixed. See [`SECURITY_AUDIT.md`](SECURITY_AUDIT.md) and [`THREAT_MODEL.md`](THREAT_MODEL.md).

Found a vulnerability? Please follow [`SECURITY.md`](SECURITY.md).

## ⚠️ Limitations (v0.1)

- Multisite is not supported.
- Only tables with the site's prefix migrate; generated columns are not supported.
- WooCommerce and other plugin data move with their tables during a migration. They are replaced, not merged.
- Content sync covers posts, pages and CPTs only. It does not sync comments, users, menus, orders or media files, and it does not remap IDs inside custom fields.
- Files are compared by size and modification time.
- Large files (over the chunk size) are still sent one piece at a time.
- WebDAV uploads the zip in one request, so very large backups need a long PHP time limit there; the other offsite providers upload in resumable 8 MB pieces.
- Building a backup zip happens in one step; very large file backups may need a higher time budget.
- Uninstalling deletes all SiteCourier data, **including its backups**.

## 🛠️ Development

```bash
composer install && composer test    # unit tests
dev/setup.sh                         # two WordPress sites in Docker with one-way networking
dev/wp b eval-file /var/www/html/wp-content/plugins/sitecourier/dev/seed.php
tests/e2e/pull.sh && tests/e2e/rollback.sh && tests/e2e/resume.sh \
  && tests/e2e/scenarios.sh && tests/e2e/sync.sh && tests/e2e/security.sh
```

The test harness runs two sites:
- `sitea.localtest.me:8081`, the "hosting" site.
- `siteb.localtest.me:8082`, the "local" site, with a different table prefix.

Site A cannot reach site B, just like a laptop behind NAT. The e2e scripts expect site B paired to site A as environment #1. Passwords in `dev/` are throwaway and work only inside the harness.

**Docs:**
- [Architecture](ARCHITECTURE.md)
- [Decisions](ARCHITECTURE_DECISIONS.md)
- [Threat model](THREAT_MODEL.md)
- [Design system](DESIGN_SYSTEM.md)
- [Testing](TESTING.md)
- [Security audit](SECURITY_AUDIT.md)
- [Privacy](PRIVACY.md)
- [Contributing](CONTRIBUTING.md)
- [Changelog](CHANGELOG.md)

## 📄 License

[GPL-2.0-or-later](LICENSE). Free and open source, with no account, cloud service or telemetry.
