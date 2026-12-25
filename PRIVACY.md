# Privacy

**SiteCourier sends no telemetry.** It never contacts the project maintainers.

## Network traffic
SiteCourier only makes HTTP requests you set up, and only when you (or a job or schedule you created) ask for them:
- the pairing request to the site whose connection key you pasted;
- signed requests to connected sites to read or write the data you selected;
- backup uploads to the offsite storage you configured (Google Drive, Dropbox, S3-compatible or WebDAV);
- GitHub release zip only: an update check. At most twice a day (once an hour after a failure) WordPress asks `api.github.com` for the latest release. It sends only a generic `SiteCourier/<version>` User-Agent; GitHub sees your server's IP address. Turn it off with `define( 'SITECOURIER_DISABLE_UPDATE_CHECK', true );` in `wp-config.php`. The wordpress.org version has no such check and updates through WordPress.

There are no tracking pixels, analytics, license checks or background reports.

## Data stored on your site
- Connected environments (name, URL, client/project labels, notes, scopes, last-seen times) and their connection secret, encrypted with AES-256-GCM.
- Job history, reports and an audit log (who did what, when) — kept 180 days.
- Backups (renamed database tables and copies of replaced files) in a randomly named folder in uploads (checked over HTTP to be unreachable), deleted by retention, by you, or on uninstall.
- Information about the other site (versions, table names, counts) is shown to administrators and stored with the environment.

## Data shared with connected sites
Whatever you migrate or sync: database rows, files, and basic site information (versions, URLs, paths, table list, row counts) needed to plan a migration. The dry run also asks, within the scopes you granted, for the date of the latest WooCommerce order or how many orders are newer than a date, and whether the selected folders can be written to. No order contents are read for this. Grant scopes accordingly.

## Removal
Uninstalling the plugin deletes all of the above, including backups.
