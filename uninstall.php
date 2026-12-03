<?php
// Removes all SiteFerry tables, options, backups and stored files. Documented in README (Uninstall).
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
require_once __DIR__ . '/siteferry.php';
SiteFerry\Schema::uninstall();
