<?php
// Removes all SiteCourier tables, options, backups and stored files. Documented in README (Uninstall).
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
require_once __DIR__ . '/sitecourier.php';
// SITECOURIER_DIR is not defined when the plugin refused to load (old PHP or WordPress): nothing was created then.
if ( defined( 'SITECOURIER_DIR' ) ) {
	SiteCourier\Schema::uninstall();
}
