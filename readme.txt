=== SiteCourier ===
Contributors: eduardobojer
Tags: migration, backup, staging, clone, wp-cli
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.5.0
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
* A dry run lists tables, rows, files and bytes and warns about data that exists only on the destination, including newer WooCommerce orders, and about folders it cannot write to. Nothing changes.
* You type the destination's domain to start a real migration. A production push can require approval from a second admin.
* Jobs run in short steps that save their position, so a killed job carries on where it stopped.

**Backups**

* Make backups by hand, download them as a portable zip and import them on another site. Big zips upload in resumable pieces.
* Optional AES-256 password for backup zips.
* Optionally copy backups to Google Drive, Dropbox, S3-compatible storage or WebDAV. This is off until you set up a destination; see External services.

**Find and replace**

Change text across this site's database (for example an old email domain) with serialization-safe rewriting, a dry run, a backup first and Roll back. Available in the admin and with WP-CLI.

**For beginners and developers**

The dashboard starts with what you want to do. Beginner mode uses presets such as "Everything", "Media only" and "Live store" (themes and plugins only) and folds technical details away. Advanced mode opens them and adds table, file and replacement options.

**For agencies**

Group environments by client and project, compare two sites, save migrations to run again or on a schedule, and read the activity list and event log. Content sync copies posts, pages and custom post types between sites. Everything also runs from WP-CLI (`wp sitecourier`).

**Security**

* Only administrators can use SiteCourier.
* Every request between sites is signed with HMAC-SHA256, with timestamp, nonce and replay protection. Connections have scopes you grant.
* The write scopes let the connected site replace this site's database and files, including its users and active plugins, when its administrator starts a migration and types this site's domain to confirm. Grant them only to sites you control; production sites are safest pulled from with read scopes.
* A connected site can only roll back its own pushes. Restoring any other backup can only be started by an administrator on this site.
* Connection secrets, offsite credentials and the backup zip password are stored encrypted with AES-256-GCM.
* Backups and transfer files live in a folder with a random name inside the uploads folder. It ships with Apache and IIS deny rules, and the dashboard checks over HTTP that the folder cannot be downloaded. On nginx you add one rule (see the FAQ). Developers can move it outside the web root with the `sitecourier_storage_base` filter.

**Limitations**

* Single sites only. Multisite is refused at activation.
* Only tables with the site's prefix migrate. Tables of another WordPress install in the same database are never read or changed, even when its prefix starts with this site's prefix (for example `wp_` and `wp_shop_`).
* Plugin data such as WooCommerce moves with its tables, so it is replaced, not merged.
* Uninstalling deletes all SiteCourier data, including its backups.

== External services ==

SiteCourier has no account, no telemetry, no analytics, no license checks and no update checks. It sends nothing to the plugin author. Out of the box, no data leaves your site. Data leaves only when you connect another site or set up offsite backup storage, and then only to the destination you chose.

= Other WordPress sites you connect (SiteCourier on both ends) =

* What it is: another WordPress site you control that also runs SiteCourier. It is not a third-party service; you choose its address.
* What it is used for: pushing this site to it, pulling it here, content sync, comparing sites, and listing or restoring its backups.
* What is sent and when: only after you pair the two sites (a one-time key you create, approved by an administrator on the other site) and then start or schedule a job. Requests carry the database rows, files and site details (URLs, paths, versions, table list, active plugins and themes) that the job needs, signed with the pairing secret. A site can only do what the scopes you granted allow.
* Terms and privacy: the other site's own terms and privacy policy apply, which you set as its owner.

= Google Drive (optional offsite backups) =

* Used for: storing copies of backup zips, and listing and downloading them for import.
* Sent: during sign-in, your OAuth client ID, client secret and the sign-in code go to Google (accounts.google.com, oauth2.googleapis.com); afterwards the access token, backup zips (encrypted if you set a backup password) and their file names go to googleapis.com.
* When: only after you add Google Drive under Settings > Offsite storage and click Connect, and then each time you or a schedule you created copies, lists or downloads a backup.
* [Google Terms of Service](https://policies.google.com/terms), [Google Privacy Policy](https://policies.google.com/privacy)

= Dropbox (optional offsite backups) =

* Used for: storing copies of backup zips, and listing and downloading them for import.
* Sent: during sign-in, your app key, app secret and the sign-in code go to Dropbox (www.dropbox.com, api.dropboxapi.com); afterwards the access token, backup zips (encrypted if you set a backup password) and their file names go to api.dropboxapi.com and content.dropboxapi.com.
* When: only after you add Dropbox under Settings > Offsite storage and click Connect, and then each time you or a schedule you created copies, lists or downloads a backup.
* [Dropbox Terms of Service](https://www.dropbox.com/terms), [Dropbox Privacy Policy](https://www.dropbox.com/privacy)

= Amazon S3 (optional offsite backups) =

* Used for: storing copies of backup zips, and listing and downloading them for import. Used when you add S3 storage and leave the Endpoint field empty; requests then go to `<bucket>.s3.<region>.amazonaws.com`.
* Sent: backup zips (encrypted if you set a backup password), their file names, the bucket name and requests signed with your access key (AWS Signature Version 4; the secret key itself is never sent).
* When: only after you add the storage under Settings > Offsite storage, and then each time you or a schedule you created copies, lists or downloads a backup.
* [AWS Service Terms](https://aws.amazon.com/service-terms/), [AWS Privacy Notice](https://aws.amazon.com/privacy/)

= Other S3-compatible storage (optional offsite backups) =

* Used for: the same as Amazon S3, at an endpoint address you enter, for example Backblaze B2, Cloudflare R2, Wasabi, DigitalOcean Spaces or your own MinIO server.
* Sent and when: the same data, at the same times, as for Amazon S3, to the endpoint you entered.
* Terms and privacy: you pick the provider, and that provider's terms of service and privacy policy apply.

= WebDAV (optional offsite backups) =

* Used for: storing copies of backup zips on a WebDAV server you enter, for example Nextcloud, ownCloud or a NAS.
* Sent: backup zips (encrypted if you set a backup password), their file names, and the username and password you entered (HTTP Basic authentication over HTTPS).
* When: only after you add the storage under Settings > Offsite storage, and then each time you or a schedule you created copies, lists or downloads a backup.
* Terms and privacy: the terms and privacy policy of whoever runs that server apply.

= Email notifications (optional) =

If you enter an address under Settings, job results are sent with WordPress's own `wp_mail()`, through whatever mail setup your site already uses.

== Installation ==

1. Install SiteCourier on both sites through Plugins > Add New, or upload the zip under Plugins > Add New > Upload Plugin, and activate it.
2. On the site you connect to (usually the live one), open SiteCourier > Your sites > Connect a site and create a key under "Create a key on this site". First choose what the other site may do here: "Only copy from here" is the safest choice for a live site. The key works once and expires after 15 minutes.
3. On the other site, open the same screen and paste the key under "I have a key from the other site".
4. Approve the request on the first site's dashboard.
5. Open Copy a site, choose the direction and what to copy, and run "Check first (dry run)". Read its warnings, continue, type the destination's domain and start.

Requirements: WordPress 6.2 or newer (single site), PHP 7.4 or newer with OpenSSL, MySQL 5.7+ or MariaDB 10.3+, HTTPS on the site that gets called.

== Frequently Asked Questions ==

= How do I connect two sites? =

Create a one-time connection key on one site, paste it on the other, then approve the request on the first site. Both sites must run SiteCourier.

= My local site is behind a router (NAT). Can it still migrate? =

Yes. The site that can reach the other always drives the job. A local site can push to a live server and pull from it. The live server never needs to open a connection to your computer.

= Is my data sent to a third party? =

Not by default. Out of the box nothing leaves your site, and nothing is ever sent to the plugin author: there is no telemetry and no license or update check.

Data leaves your site only when you set it up:

* When you connect another site and run a migration, sync or comparison, the selected database rows and files go to that site, which you control.
* When you add offsite backup storage, backup zips go to the provider you chose: Google Drive, Dropbox, Amazon S3 or another S3-compatible provider, or a WebDAV server. Your sign-in details for that provider go to it as well. Set a backup password to encrypt the zips before they are sent.

See External services for exactly what is sent, when, and each provider's terms and privacy policy.

= I run a live WooCommerce store. How do I avoid losing orders? =

Copying the database replaces the destination's orders; SiteCourier does not merge them. Choose the "Live store" preset to copy themes and plugins only. The dry run also counts the orders on the destination that are newer than the latest order on the source and warns you before anything changes.

= Can I undo a migration? =

Yes. Every migration keeps a verified backup. Open the job and click Roll back. A restore saves the current state as a new backup first.

= Where are backups stored and how do I protect them on nginx? =

Database backups are tables in your database. Files are kept in a folder named `sitecourier-storage-<random>` inside your uploads folder. File names in it are encoded so that no stored file has a `.php` (or any other executable) extension. The folder ships with Apache and IIS deny rules. Nginx ignores those, so add this to your server config:

`location ~* /sitecourier-storage- { deny all; }`

The SiteCourier dashboard checks over HTTP whether the folder can be downloaded and warns you if it can. To keep it outside the web root, return a different base folder from the `sitecourier_storage_base` filter.

= Does it work on multisite? =

No. Multisite is not supported and the plugin refuses to run there.

= What happens when I uninstall it? =

All SiteCourier data is deleted, including its backups. Download any backup you want to keep first.

= Where is the source code? =

Everything in the plugin is the source. There is no build step and nothing is minified: `assets/admin.js` and `assets/admin.css` are hand-written. The development repository, with tests and the release script, is public at [github.com/EduardoBojer98/sitecourier](https://github.com/EduardoBojer98/sitecourier).

= Does it have WP-CLI commands? =

Yes: `wp sitecourier` runs migrations, find and replace and more.

== Screenshots ==

1. Dashboard: choose what to do, with recent activity and the state of backups and system checks.
2. Copying a site: custom selection with leave-out options.
3. Finished migration with its source and destination, warnings, Roll back button and report.
4. Backups list with Restore and a menu for download, offsite copy, verify and delete.
5. Find and replace on this site.

== Changelog ==

= 0.5.0 =
* Live stores: the dry run shows how many orders on the destination are newer than the latest order on the source and suggests copying files only. It works with both WooCommerce order storages.
* The order warning only appears when a selected table holds the orders. Refunds, drafts and trashed orders are no longer counted as orders.
* The dry run reports selected folders the destination cannot write to.
* The replacement preview labels serialized values and counts the sampled ones that cannot be parsed.
* New "Live store" preset: themes and plugins only, no database. It is suggested, never selected for you, when the destination has orders.
* Fix: a dry run no longer creates missing folders such as mu-plugins.
* Clearer admin screens: a grouped menu, a dashboard that starts with what you want to do, simpler connection permissions, and warnings shown first. Advanced mode keeps every detail open.
* Works with 0.4.1 on the other site; the dry run then says which checks could not run.

= 0.4.1 =
* Content sync remaps IDs inside post content: core image, file, cover, video, audio, media-text and gallery blocks, reusable-block references and `wp-image-N` classes. Unmapped IDs are shown and block the post until you acknowledge them. Content from a 0.4.0 site keeps its IDs as before.
* Very large sites: the file comparison now works through small pieces on disk instead of holding the whole file list in memory, and resumes after a crash.

= 0.4.0 =
* Content sync rework. Child pages are matched by their full path, so two pages called "team" under different parents no longer overwrite each other. Posts that share an address are shown and left alone.
* Content sync now remaps IDs: parent pages, featured images, ACF post, relationship, image, file and gallery fields, and custom fields added with the `sitecourier_sync_id_meta` filter point to the right posts on the destination.
* References with no match on the destination are shown in the scan; such a post is only synced when you tick it, and those references are then cleared instead of pointing at a wrong post.
* Every sync apply first saves a backup of the posts it changes on the destination. Restore it from Backups like any other.
* Custom fields holding PHP objects are not synced, and content is filtered when the destination sets `DISALLOW_UNFILTERED_HTML`.
* Content sync needs SiteCourier 0.4.0 on both sites. The first scan after updating treats every post as never synced.
* Safer resumes: an import now swaps the database before installing files, a restore interrupted right after its swap finishes on retry, and zip exports and imports resume without writing rows twice.
* Tables with generated columns can now be migrated, backed up and restored. Both sites need 0.4.0 and the same table structure; a difference is reported before anything is copied.
* Faster on big sites: the batch size adapts to the server, very large tables use the database's row estimate, and tables without a primary key are copied page by page.
* Refined admin screens: a clear "from → to" picture before every overwrite, plain-language review step, a tidier Backups table with paging and a "More" menu, better keyboard and screen-reader support.
* Backup pruning never deletes manual or imported backups.

= 0.3.4 =
* Fix: content sync removed every backslash from synced posts, which broke block attributes such as `\u003c` and Windows paths. Synced content now arrives byte for byte.
* Fix: if the server stopped right after swapping the database tables, the site could lose its SiteCourier keys and with them every connection. The keys now travel inside the swap itself, and a retried swap finishes instead of failing.
* Fix: after an interrupted file copy, the last files could be left out while the migration still reported success. Resumed copies now install every file.
* Mirror mode no longer deletes destination files when the source could not list all of its folders, listed nothing, or would delete most of a folder; the job report says why.
* Content sync on sites with more than 5000 posts no longer proposes moving older posts to Trash; the scan shows a warning instead.
* Offsite storage addresses (S3 endpoint, WebDAV) get the same checks as connected sites: private and cloud-metadata addresses are refused and connections are pinned to the checked address.

= 0.3.3 =
* Fix: with Xdebug at its default settings, a very deeply nested serialized value could stop a migration with a fatal error. Values nested deeper than 128 levels are now left unchanged and reported as skipped.

= 0.3.2 =
* Faster, quieter startup: nothing runs while plugins load; requirement problems (old PHP or WordPress, missing PHP extensions, multisite) show an admin notice instead of an error.
* All connections to other sites and to offsite storage use the WordPress HTTP API. Connections stay pinned to the checked IP address; a server without PHP cURL refuses unpinned connections with a clear message. WebDAV uploads stream large backups with flat memory use.
* Hardened backup imports: table definitions are rebuilt from a whitelist and every database query is prepared; archives that would not fit on the disk are refused before extraction.
* The storage folder check reports "unknown" (a warning) unless the folder is clearly protected.
* Admin styles and scripts load only on the SiteCourier screen. Uninstall also removes cached update checks.

= 0.3.1 =
* Storage moved into the uploads folder (still under a random name); existing backups move with it. Developers can move it outside the web root with the `sitecourier_storage_base` filter.
* Files in staging and file backups are stored under encoded names with a non-executable `.sc` extension; backups made with 0.3.0 are renamed in the background after the update. The storage folder's `index.php` is now empty.
* New health check: SiteCourier tests over HTTP whether its storage folder can be downloaded, and warns with the nginx rule if it can.
* Tables of another WordPress install in the same database are never listed, read or replaced, including installs whose prefix starts with this site's (`wp_2_`, `wp_site_2_`).
* A connected site can only roll back the backups its own pushes created.
* Readme: External services section and an accurate answer about what leaves your site.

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

= 0.5.0 =
Safer dry runs for live stores: newer orders and unwritable folders are reported before you migrate. Update both sites to get every check.

= 0.4.1 =
Content sync remaps image and block IDs inside post content; very large sites compare files without running out of memory. Update both sites to get content ID remapping.

= 0.4.0 =
Content sync remaps IDs and backs up before every apply; generated columns migrate; safer crash recovery; refreshed admin screens. Update both connected sites: sync and generated-column migrations between 0.4.0 and older versions are refused.

= 0.3.4 =
Data-safety fixes: content sync no longer strips backslashes, interrupted migrations no longer lose files or connection keys, and mirror mode refuses deletions from an incomplete file list. Update both connected sites.

= 0.3.3 =
Fixes a fatal error on sites with Xdebug when a migration meets very deeply nested data.

= 0.3.2 =
Security hardening of backup imports and database queries; all connections use the WordPress HTTP API. PHP cURL is now required to connect to sites outside SITECOURIER_ALLOWED_HOSTS. Update both connected sites.

= 0.3.1 =
Security hardening: storage folder moved into uploads with non-executable file names, stricter table isolation and an HTTP check of the storage folder. Update both connected sites.

= 0.3.0 =
Adds find and replace, leave-out options and encrypted backup zips. Update both connected sites.
