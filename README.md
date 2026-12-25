<div align="center">

<img src="assets/logo.svg" width="88" height="88" alt="">

# SiteCourier

Move WordPress sites between local, staging and production from your own servers. No account, no cloud relay, no telemetry.

![Version](https://img.shields.io/badge/version-0.5.0-2563eb)
![WordPress](https://img.shields.io/badge/WordPress-6.2%2B-21759b?logo=wordpress&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php&logoColor=white)
![License](https://img.shields.io/badge/license-GPL--2.0--or--later-16a34a)
[![wordpress.org](https://img.shields.io/badge/wordpress.org-sitecourier-21759b?logo=wordpress&logoColor=white)](https://wordpress.org/plugins/sitecourier/)

[Download](https://wordpress.org/plugins/sitecourier/) · [Features](#features) · [Quick start](#quick-start) · [How it works](#how-it-works) · [WP-CLI](#wp-cli) · [Security](#security) · [Development](#development)

</div>

## Features

### Moving sites

You can push this site to another one, pull another site here, or clone a site whole. A migration can carry the database, uploads, themes, plugins, must-use plugins and languages. In the wizard you can take everything, or pick single tables, the active theme or chosen themes, active, inactive or chosen plugins, and file patterns to skip.

To keep a copy small, you can leave out spam comments and post revisions, and copy log or session tables as empty structure only.

The site that can reach the other one always does the work. A laptop behind a home router can push to a live server and pull from it, with no tunnel.

Site addresses are rewritten everywhere they appear, including inside serialized, double-serialized, JSON and URL-encoded values. SiteCourier never calls `unserialize()` on data from another site. A different table prefix on each side works too.

Small files travel in bundles of up to 4 MB, four requests at a time, gzip-compressed.

Mirror mode also deletes destination files that no longer exist on the source; they go into the backup. It deletes nothing in a folder when the source could not read part of it, listed no files, or would remove more than half of the destination's files. The job report then says why.

### Keeping data safe

Imported data goes into staging tables first. SiteCourier checks the row counts, then swaps the tables in with a single `RENAME`; the old tables become an instant backup. The other site never sends SQL to run. The site's own SiteCourier keys travel inside that `RENAME`, so a server that stops mid-swap keeps its connections, and a retried swap finishes instead of failing.

Every migration keeps a verified backup, and the job page has a Roll back button. A restore saves the current state as a new backup first. You can also make backups by hand, and old ones are pruned by a retention setting.

While files and tables are swapped, the destination shows WordPress's own maintenance page. Afterwards SiteCourier clears PHP's code cache when plugin or theme files changed, and Elementor's CSS cache if Elementor is active.

A migration keeps the destination's "Discourage search engines" setting, so pushing staging to production does not hide production from Google. Transients are not copied, because they are caches that hold the old site's addresses.

### Before you run anything

A dry run lists the tables, rows, files and bytes, shows sample replacements, and warns about posts, users or WooCommerce orders that exist only on the destination. It counts the orders that are newer than the source's latest one and names folders the destination cannot write to. Nothing changes. For a live store, the "Live store" preset copies themes and plugins only.

To start a real migration you type the destination's domain, and the server checks it. A production push can require approval from a second admin.

Jobs run in short steps that save their position. You can close the tab; a job that was killed carries on from where it stopped, and files sent just before the interruption are sent again rather than skipped. The browser, WP-Cron and WP-CLI all drive the same engine.

### Backups

You can download any backup as a portable zip and import it on another site. Big zips upload in resumable pieces, so the host's upload limit does not matter. Set a password in Settings and new zips are encrypted with AES-256.

Backups can also be copied, by hand or automatically, to Google Drive, Dropbox, S3-compatible storage (AWS, Backblaze B2, Cloudflare R2, Wasabi, DigitalOcean Spaces, MinIO) or WebDAV (Nextcloud, ownCloud, a NAS).

### Find and replace

You can change text across this site's database without migrating, for example an old email domain. It has the same serialization-safe rewriting, a dry run, a backup before the change, and Roll back. It runs from the admin page or from WP-CLI.

### For agencies

You can group environments by client and project, compare two sites side by side, and save migrations to run again or on a schedule. An activity list, an event log, email notifications and developer hooks are included.

Content sync copies posts, pages and custom post types between sites, byte for byte, detects changes and conflicts, and moves deletions to the Trash. Child pages are matched by their full path. Parent pages, featured images, ACF relation and media fields, and custom fields you list with the `sitecourier_sync_id_meta` filter are remapped to the right posts on the destination. A reference with no match there is shown before anything changes. Every apply first backs up the posts it changes, and you can restore that backup from Backups.

The dashboard starts with what you want to do: bring a site here, send this site away, copy some posts, or make a backup. Beginner mode uses presets and folds technical details away; Advanced mode opens them and adds every option. Both use the same engine.

## Quick start

Requirements:
- WordPress 6.2 or newer, single site. Multisite is refused at activation.
- PHP 7.4 or newer with OpenSSL.
- MySQL 5.7+ or MariaDB 10.3+.
- HTTPS on the site that gets called.

1. Install SiteCourier on both sites from *Plugins → Add New* (search for SiteCourier), or upload the [GitHub release zip](https://github.com/EduardoBojer98/sitecourier/releases/latest), and activate it.
2. On the site you connect *to* (usually the live one), open *SiteCourier → Your sites → Connect a site* and create a key under *Create a key on this site*. First choose what the other site may do here: *Only copy from here* is the safest choice for a live site; *Copy both ways* also lets it replace this site. The key works once and expires after 15 minutes.
3. On the other site, open the same screen and paste the key under *I have a key from the other site*.
4. Approve the request on the first site's dashboard. The approval card shows the IP address the request came from.
5. Open *Copy a site*, choose the direction and what to copy, and run *Check first (dry run)*. Read its warnings, click *Continue to confirm*, type the destination's domain and start.

If something looks wrong afterwards, open the job and click Roll back.

Copies installed from wordpress.org update like any other plugin. The GitHub zip checks `api.github.com` for new releases at most twice a day and sends no site data (see [`PRIVACY.md`](PRIVACY.md)). Turn that check off with `define( 'SITECOURIER_DISABLE_UPDATE_CHECK', true );` in `wp-config.php`.

## How it works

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

The hosting site never opens a connection to your laptop. In both directions, the site that can reach the other one drives the job.

| Source → Destination | How | Requirement |
|---|---|---|
| Local → Hosting | Pair local with hosting, push | Local can reach the hosting URL over HTTPS |
| Hosting → Local | Pair local with hosting, pull | Same; hosting never connects to you |
| Hosting A → Hosting B | Either side pairs, then push or pull | The called site uses HTTPS |
| Local A → Local B | Either side pairs | List both hosts in `SITECOURIER_ALLOWED_HOSTS` |
| Neither reachable | Not supported directly | Expose one through a tunnel you control (Cloudflare Tunnel, Tailscale Funnel, ngrok) |

Private, loopback and plain-HTTP hosts are blocked by default to prevent server-side request forgery. For development only, allow specific hosts in `wp-config.php` on the calling site:

```php
define( 'SITECOURIER_ALLOWED_HOSTS', 'mysite.local,staging.lan' );
```

Cloud metadata addresses are always blocked, and TLS certificate checks are never turned off.

## WP-CLI

```bash
wp sitecourier key --scopes=db:read,files:read        # on the server: one-time connection key (these scopes are the default)
wp sitecourier connect <key> --name="Live" --type=production
wp sitecourier approve <id>                            # on the server
wp sitecourier migrate <env> --direction=pull --db --files=uploads,themes,plugins --dry-run
wp sitecourier migrate <env> --direction=push --db --tables=options,posts --yes
wp sitecourier migrate <env> --direction=pull --db --skip-spam --skip-revisions --empty-tables=woocommerce_sessions --yes
wp sitecourier replace old.example.com new.example.com --dry-run
wp sitecourier jobs | wp sitecourier job <id> | wp sitecourier run <id>
wp sitecourier job_action pause|resume|cancel|approve <id>
wp sitecourier rollback <job-id> --yes
wp sitecourier backup --roots=themes,plugins | wp sitecourier backups | wp sitecourier restore <id> --yes
wp sitecourier profile list | wp sitecourier profile run <id> --yes
```

<details>
<summary>Developer hooks</summary>

Filters:
- `sitecourier_capability` (default `manage_options`)
- `sitecourier_excluded_tables`
- `sitecourier_replacements`
- `sitecourier_job_params`
- `sitecourier_time_budget`
- `sitecourier_allow_self_approval`
- `sitecourier_storage_base` (where backups and transfer files are kept)
- `sitecourier_sync_id_meta` (custom fields that hold post IDs, for content sync)

Actions:
- `sitecourier_job_started`
- `sitecourier_job_completed`
- `sitecourier_job_failed`
- `sitecourier_after_swap`

</details>

## Security

- Only admins can use SiteCourier. One capability check guards every admin REST route, on the server.
- Every request between sites is signed with HMAC-SHA256 over the method, route, timestamp, nonce and body hash. Requests older than 5 minutes are refused, a nonce table stops replays, and responses are signed too.
- A connection has scopes: `db:read`, `db:write`, `files:read`, `files:write` and `backup`. Any write scope is as powerful as admin access on the site that grants it, so production sites should grant read scopes only and be pulled from.
- Connection secrets, offsite credentials and the backup zip password are stored encrypted with AES-256-GCM, using keys derived from your WordPress salts. If you change the salts, reconnect the sites and set the zip password again.
- Offsite storage addresses (S3 endpoint, WebDAV) are checked like connected sites: private, reserved and cloud-metadata addresses are refused, and each request is pinned to the checked IP address.
- Paths with traversal or symlinks are refused. Drop-ins, logs, caches and other backup plugins' files are never transferred.
- Backups live in `wp-content/uploads/sitecourier-storage-<random>/` (filter `sitecourier_storage_base` to move it, e.g. outside the web root). Stored files get encoded names with a single `.sc` extension, so nothing in it is executable; it ships with Apache and IIS deny rules, and the dashboard checks over HTTP that it cannot be downloaded. On nginx, add:
  ```nginx
  location ~* /sitecourier-storage- { deny all; }
  ```
- Two independent reviews found no Critical or High issues, and every Medium finding is fixed. See [`SECURITY_AUDIT.md`](SECURITY_AUDIT.md) and [`THREAT_MODEL.md`](THREAT_MODEL.md).

To report a vulnerability, follow [`SECURITY.md`](SECURITY.md).

## Limitations

- Multisite is not supported.
- Only tables with the site's prefix migrate. Tables with generated columns need 0.4.0 or later on both sites and the same table structure.
- WooCommerce and other plugin data move with their tables, so they are replaced, not merged.
- Content sync covers posts, pages and custom post types. It does not sync comments, users, menus, orders or media files, and it does not remap IDs in custom fields outside the allow-list and ACF, or inside post content beyond core image, file, cover, video, audio, media-text, gallery and reusable blocks and `wp-image-N` classes. Custom fields holding PHP objects are not copied. Moving a page under another parent syncs as a new page. Both sites need 0.4.0 or later. It reads at most 5000 posts of the chosen types per side; beyond that it proposes no deletions and shows a warning.
- Files are compared by size and modification time.
- A file larger than the chunk size is sent one piece at a time.
- Find and replace leaves a match alone when a letter, digit, `_` or `-` follows it, so `old.com` does not change `old.company`. Non-InnoDB tables get a warning, because their changes cannot be rolled back as one unit if a job is interrupted.
- WebDAV uploads a backup zip in one request, so very large backups need a long PHP time limit there. The other offsite providers upload in resumable 8 MB pieces.
- A backup zip is built in one step, so very large file backups may need a higher time budget.
- Uninstalling deletes all SiteCourier data, including its backups.

## Development

```bash
composer install && composer test    # unit tests
dev/setup.sh                         # two WordPress sites in Docker with one-way networking
dev/wp b eval-file /var/www/html/wp-content/plugins/sitecourier/dev/seed.php
for t in pull rollback resume security sync sync_safety sync_v2 swap_crash files_resume mirror_guard scenarios hygiene archive_crypto leaveout chunked_import replace isolation storage restore_crash adopt_crash archive_resume gencols partial_page review_fixes files_bucket order_checks; do bash tests/e2e/$t.sh; done
cd tests/e2e/ui && npm install && npx playwright install chromium && npx playwright test   # browser tests
```

Work on `develop`; every push there runs the tests and builds both zips. Merging into `main` with a new version number publishes it (see [`CONTRIBUTING.md`](CONTRIBUTING.md#releases)).

The harness runs two sites. `sitea.localtest.me:8081` plays the hosting site, and `siteb.localtest.me:8082` plays the local site, with a different table prefix. Site A cannot reach site B, like a laptop behind NAT. The e2e scripts expect site B paired to site A as environment #1. The passwords in `dev/` are throwaway and only work inside the harness.

More documentation: [architecture](ARCHITECTURE.md), [decisions](ARCHITECTURE_DECISIONS.md), [threat model](THREAT_MODEL.md), [design system](docs/DESIGN_SYSTEM.md), [testing](TESTING.md), [security audit](SECURITY_AUDIT.md), [privacy](PRIVACY.md), [contributing](CONTRIBUTING.md) and the [changelog](CHANGELOG.md). Planning: the [improvement audit](docs/IMPROVEMENT_AUDIT.md), the [redesign plan](docs/REDESIGN_PLAN.md), the [multisite feasibility report](docs/MULTISITE_FEASIBILITY.md) and the [final improvement report](docs/FINAL_IMPROVEMENT_REPORT.md).

## License

[GPL-2.0-or-later](LICENSE).
