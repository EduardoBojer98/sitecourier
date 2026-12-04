<?php
// Removes all SiteCourier tables, options, backups and stored files. Documented in README (Uninstall).
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
require_once __DIR__ . '/sitecourier.php';
SiteCourier\Schema::uninstall();
