=== SiteCourier ===
Contributors: eduardobojer
Tags: migration, backup, staging, clone, wp-cli
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Secure, self-hosted migrations, backups and environment management between WordPress sites. No account, no cloud relay, no telemetry.

== Description ==

SiteCourier moves WordPress sites between local, staging and production from your own servers. There is no account, no cloud relay and no telemetry.

**Moving sites**

* Push this site to another one, pull another site here, or clone a site whole.
* Carry the database, uploads, themes, plugins, must-use plugins and languages, or pick single tables, themes, plugins and file patterns.
* Leave out spam comments and post revisions, or copy chosen tables as empty structure only.
* The site that can reach the other one does the work, so a laptop behind a home router can push to a live server and pull from it without a tunnel.
* Site addresses are rewritten everywhere, including serialized, JSON and URL-encoded values. SiteCourier never calls `unserialize()` on data from another site.
* A migration keeps the destination's "Discourage search engines" setting.

**Keeping data safe**

* Imported data goes into staging tables first, row counts are checked, then the tables are swapped in. The old tables become an instant backup.
* Every migration keeps a verified backup, and the job page has a Roll back button.
* A dry run lists tables, rows, files and bytes and warns about data that exists only on the destination. Nothing changes.
* You type the destination's domain to start a real migration. A production push can require approval from a second admin.
* Jobs run in short steps that save their position, so a killed job carries on where it stopped.

**Backups**

* Make backups by hand, download them as a portable zip and import them on another site. Big zips upload in resumable pieces.
* Optional AES-256 password for backup zips.
* Optionally copy backups to Google Drive, Dropbox, S3-compatible storage or WebDAV.

**Find and replace**

Change text across this site's database (for example an old email domain) with serialization-safe rewriting, a dry run, a backup first and Roll back. Available in the admin and with WP-CLI.

**For agencies**

Group environments by client and project, compare two sites, save migrations as profiles with schedules, and read the history and audit log. Content sync copies posts, pages and custom post types between sites. Everything also runs from WP-CLI (`wp sitecourier`).

**Security**

* Only administrators can use SiteCourier.
* Every request between sites is signed with HMAC-SHA256, with timestamp, nonce and replay protection. Connections have scopes you grant.
* Connection secrets, offsite credentials and the backup zip password are stored encrypted with AES-256-GCM.
* Backups live in a private folder under `wp-content`.

**Limitations**

* Single sites only. Multisite is refused at activation.
* Only tables with the site's prefix migrate.
* Plugin data such as WooCommerce moves with its tables, so it is replaced, not merged.
* Uninstalling deletes all SiteCourier data, including its backups.

= External services =

SiteCourier sends no data to the plugin author and has no telemetry. It makes HTTP requests only in these cases, and only when you or a job or schedule you created ask it to:

1. **Sites you connect.** The pairing request and signed requests to the WordPress sites you connect, to read or write the data you selected (database rows, files, and basic site information such as versions, URLs, paths and table list). The service is whatever site you entered; its terms and privacy are yours to set.
2. **Offsite backup storage, only if you configure it.** Backup zips (encrypted if you set a zip password) and your credentials for the provider are sent to the provider you choose:
   * Google Drive: [Terms](https://policies.google.com/terms), [Privacy](https://policies.google.com/privacy)
   * Dropbox: [Terms](https://www.dropbox.com/terms), [Privacy](https://www.dropbox.com/privacy)
   * Amazon S3 and S3-compatible storage (Backblaze B2, Cloudflare R2, Wasabi, DigitalOcean Spaces, MinIO): the endpoint you enter. For Amazon S3: [Terms](https://aws.amazon.com/service-terms/), [Privacy](https://aws.amazon.com/privacy/). For other providers see their own terms.
   * WebDAV (Nextcloud, ownCloud, a NAS): the server you enter; see that server operator's terms.

There are no tracking pixels, analytics, license checks or background reports.

== Installation ==

1. Install SiteCourier on both sites through Plugins > Add New, or upload the zip under Plugins > Add New > Upload Plugin, and activate it.
2. On the site you connect to (usually the live one), open SiteCourier > Connect > Let another site connect and create a key. It works once, expires after 15 minutes and grants read access by default.
3. On the other site, paste the key under Connect > Connect to another site.
4. Approve the request on the first site's dashboard.
5. Open Migrate, choose the environment, review the dry run, type the destination domain and start.

Requirements: WordPress 6.2 or newer (single site), PHP 7.4 or newer with OpenSSL, MySQL 5.7+ or MariaDB 10.3+, HTTPS on the site that gets called.

== Frequently Asked Questions ==

= How do I connect two sites? =

Create a one-time connection key on one site, paste it on the other, then approve the request on the first site. Both sites must run SiteCourier.

= My local site is behind a router (NAT). Can it still migrate? =

Yes. The site that can reach the other always drives the job. A local site can push to a live server and pull from it. The live server never needs to open a connection to your computer.

= Is my data sent to a third party? =

No. SiteCourier contacts only the sites you connect and, if you configure it, your own offsite backup storage. See the External services section above. There is no telemetry.

= Can I undo a migration? =

Yes. Every migration keeps a verified backup. Open the job and click Roll back. A restore saves the current state as a new backup first.

= Where are backups stored and how do I protect them on nginx? =

In `wp-content/sitecourier-storage-<random>/`, which ships with Apache and IIS deny rules. On nginx add this to your server config:

`location ~* /wp-content/sitecourier-storage- { deny all; }`

= Does it work on multisite? =

No. Multisite is not supported and the plugin refuses to run there.

= What happens when I uninstall it? =

All SiteCourier data is deleted, including its backups. Download any backup you want to keep first.

= Does it have WP-CLI commands? =

Yes: `wp sitecourier` runs migrations, find and replace and more.

== Screenshots ==

1. Dashboard with connected environments.
2. Migration wizard: custom selection with leave-out options.
3. Job progress with the Roll back button.
4. Backups list with download, verify and restore.
5. Find and replace on this site.

== Changelog ==

= 0.3.0 =
* New: find and replace on this site (admin and WP-CLI), serialization-safe, with dry run, backup first and Roll back.
* New: leave-out options for migrations (spam comments, post revisions, chosen tables empty).
* New: optional AES-256 password for backup zips.
* New: backup zips upload in resumable pieces, so imports are not capped by the host's upload limit.
* New: the admin UI is translatable.
* Migrations keep the destination's "Discourage search engines" setting and no longer copy transients.
* The destination shows WordPress's maintenance page while files and tables are swapped; opcache and Elementor's CSS cache are cleared afterwards.
* New logo and menu icon, wizard improvements.
* Fixed: manual backups were recorded as unverified.

= 0.2.0 =
* Renamed from SiteFerry to SiteCourier.
* Batched, parallel, gzip-compressed file transfer, about 10 times faster.
* Jobs keep running with the browser closed.
* Backups: portable zip download and import, offsite storage (Google Drive, Dropbox, S3-compatible, WebDAV).
* Custom selection of themes and plugins; fixes for the rename and for hosts with small upload limits.

= 0.1.0 =
* First pre-release: pairing, push, pull and clone, atomic table swap, verified backups and rollback, dry run, profiles and schedules, content sync, WP-CLI.

== Upgrade Notice ==

= 0.3.0 =
Adds find and replace, leave-out options and encrypted backup zips. Update both connected sites.
