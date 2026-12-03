# SiteFerry

Secure, self-hosted WordPress migrations, backups and environment management.
Free and open source (GPL-2.0-or-later). No account, no cloud service and no telemetry.

> **Status: 0.1.0 (pre-release).** Everything listed below is implemented and covered by the tests in `TESTING.md`.
> Read `SECURITY_AUDIT.md` before using it on production sites.

## What it does

- **Connect sites safely.** One site creates a one-time key. The other site pastes it, and the first site's admin approves the request. Every request is then signed (HMAC-SHA256), time-limited and replay-protected, and limited to scopes you choose (for example "read-only: the other site can only pull from here"). You can revoke a connection at any time.
- **Push, pull and clone** the database, uploads, themes, plugins, must-use plugins, languages and other `wp-content` files. You can pick everything, or select individual tables, themes, plugins and exclusion patterns.
- **Local ↔ hosting without tunnels.** The site that can reach the other one always drives the job, so a laptop install can push to, or pull from, a live server. See [Networking](#networking).
- **Safe database import.** Data is staged in temporary tables, checked row by row, and swapped in with one atomic `RENAME`. The old tables become an instant backup. SiteFerry never executes SQL received from another site.
- **Serialization-safe URL replacement.** It handles serialized data (nested and double-serialized), JSON-escaped URLs and URL-encoded URLs, with no `unserialize()`. It also handles a different table prefix on each site.
- **Resumable jobs.** Work is split into short steps that save their position. You can close the browser and come back. Interrupted jobs resume exactly where they stopped. WP-Cron and WP-CLI run the same engine.
- **Backups and rollback.** Every migration keeps a verified backup of what it replaced, and one-click rollback restores it. Restoring never destroys data: the current state is saved as a new backup first. Manual backups and retention are included.
- **Dry run.** See tables, rows, files, bytes, sample replacements and warnings without changing anything.
- **Production protection.** You must type the destination domain to start a job (checked on the server). SiteFerry warns about destination-only posts, users, comments and WooCommerce orders. A second administrator can be required to approve production jobs.
- **Environments** grouped by client and project, a side-by-side site comparison, saved profiles with schedules, history and an audit log, and optional e-mail notifications.
- **Content sync** for posts, pages and custom post types, with conflict detection (see limitations).
- **Beginner and Advanced modes** run on the same backend. WP-CLI and developer hooks are also included.

## Requirements

- WordPress 6.2+, PHP 7.4+ with OpenSSL (AES-256-GCM), MySQL 5.7+ or MariaDB 10.3+.
- Single-site installs only. Multisite is refused at activation.
- Both sites must run SiteFerry with the same protocol version.
- HTTPS on the site that is called. Plain HTTP and private addresses are allowed only for hosts you list in `wp-config.php` (see below).

## Install

1. Download the release zip and upload it in **Plugins → Add New → Upload**, or copy the folder to `wp-content/plugins/siteferry`.
2. Activate it on **both** sites.
3. Open **SiteFerry** in wp-admin.

## Usage (beginner)

1. On the site you want to **connect to** (usually the live server), open **Connect → Let another site connect** and click **Create connection key**. Copy the key. It works once and expires after 15 minutes.
2. On the other site (for example your local copy), open **Connect → Connect to another site** and paste the key.
3. Back on the first site, approve the request on the dashboard.
4. Go to **Migrate**. Choose the environment, choose **Copy this site to…** (push) or **Bring a site here** (pull), choose **Everything**, review the summary, type the destination domain and start.
5. Watch the progress. If something looks wrong afterwards, click **Roll back** on the job.

## Networking

| Source → Destination | How | Requirement |
|---|---|---|
| Local → Hosting | Local pairs with hosting, then **push** | Local can reach the hosting URL over HTTPS |
| Hosting → Local | Local pairs with hosting, then **pull** | Same. Hosting never connects to your laptop |
| Hosting A → Hosting B | Either pairs with the other, then push or pull | The called site uses HTTPS |
| Prod ↔ Staging, VPS, managed hosting | Same as Hosting A → B | Same |
| Local A → Local B | Either pairs with the other | List the hosts in `SITEFERRY_ALLOWED_HOSTS` (both use private IPs and often HTTP) |
| Two sites that can't reach each other | Not supported directly | Expose one through a tunnel you control (Cloudflare Tunnel, Tailscale Funnel, ngrok). SiteFerry only needs an HTTPS URL |

Private, loopback and plain-HTTP hosts are blocked by default (SSRF protection). To allow them for development only, add this to `wp-config.php` on the site that makes the call:

```php
define( 'SITEFERRY_ALLOWED_HOSTS', 'mysite.local,staging.lan' );
```

Cloud metadata addresses (169.254.0.0/16 and similar) are always blocked. TLS certificate checks are never disabled.

The site being called must allow REST requests to `/?rest_route=/siteferry/v1/remote/…`. Some security plugins block the REST API for logged-out visitors; allow this route there.

## WP-CLI

```bash
wp siteferry key --scopes=db:read,files:read      # on the server: one-time connection key
wp siteferry connect <key> --name="Live" --type=production
wp siteferry approve <id>                          # on the server
wp siteferry ping <id>
wp siteferry migrate <env-id> --direction=pull --db --files=uploads,themes,plugins --dry-run
wp siteferry migrate <env-id> --direction=push --db --tables=options,posts --yes
wp siteferry jobs | wp siteferry job <id> | wp siteferry run <id>
wp siteferry job_action pause|resume|cancel|approve <id>
wp siteferry rollback <job-id> --yes
wp siteferry backup --roots=themes,plugins | wp siteferry backups | wp siteferry restore <id> --yes
wp siteferry profile list | wp siteferry profile run <id> --yes
```

## Hooks

Filters: `siteferry_capability` (default `manage_options`), `siteferry_excluded_tables`, `siteferry_replacements`, `siteferry_job_params`, `siteferry_time_budget`, `siteferry_allow_self_approval`.
Actions: `siteferry_job_started`, `siteferry_job_completed`, `siteferry_job_failed`, `siteferry_after_swap`.

## Security notes for site owners

- Only users with the SiteFerry capability (administrators by default) can see or use anything. This is enforced on every REST route.
- Grant write scopes only to sites you trust as much as the site itself. A peer allowed to write files can install plugin code.
- Backups and staging files live in `wp-content/siteferry-storage-<random>/`, which has deny rules for Apache and IIS. **On nginx**, add:
  ```nginx
  location ~* /wp-content/siteferry-storage- { deny all; }
  ```
- Connection secrets are encrypted with keys derived from your WordPress salts. If you change `AUTH_KEY` or `SECURE_AUTH_KEY`, connect the sites again.
- See `SECURITY.md` for how to report vulnerabilities.

## Limitations (v1)

- Multisite is not supported.
- Only tables that use the site's table prefix are migrated. Generated (virtual) columns are not supported.
- WooCommerce and other plugin data move with their tables during a migration, which replaces them. They are not merged. Content sync covers posts, pages and custom post types only: no comments, users, menus, orders or media files, and IDs inside custom fields are not remapped (the featured image is remapped by file name).
- Files are compared by size and modification time.
- Destination-only tables are left untouched.
- Each file chunk is a separate HTTPS request, so sites with tens of thousands of small uploads take a while.
- Uninstalling SiteFerry deletes all its data, **including its backups**.

## Development

```bash
composer install && composer test          # unit tests (PHP ≥ 7.4)
dev/setup.sh                               # two WordPress sites in Docker: sitea.localtest.me:8081 / siteb.localtest.me:8082
dev/wp b eval-file /var/www/html/wp-content/plugins/siteferry/dev/seed.php
tests/e2e/pull.sh; tests/e2e/rollback.sh; tests/e2e/resume.sh; tests/e2e/scenarios.sh; tests/e2e/sync.sh; tests/e2e/security.sh
```

The scripts expect site B paired to site A as environment #1 (see `TESTING.md`). Dev passwords in `dev/` are throwaway and work only inside the local harness.

Documentation: `ARCHITECTURE.md`, `ARCHITECTURE_DECISIONS.md`, `THREAT_MODEL.md`, `DESIGN_SYSTEM.md`, `TESTING.md`, `SECURITY_AUDIT.md`, `PRIVACY.md`, `CONTRIBUTING.md`.

## License

GPL-2.0-or-later. See `LICENSE`.
