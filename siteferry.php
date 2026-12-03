<?php
/**
 * Plugin Name:       SiteFerry
 * Description:       Secure, self-hosted migrations, backups and environment management. No accounts, no telemetry.
 * Version:           0.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       siteferry
 */

defined( 'ABSPATH' ) || exit;

define( 'SITEFERRY_VERSION', '0.1.0' );
define( 'SITEFERRY_PROTOCOL', 1 );
define( 'SITEFERRY_FILE', __FILE__ );
define( 'SITEFERRY_DIR', __DIR__ );

spl_autoload_register(
	static function ( $class ) {
		if ( 0 === strpos( $class, 'SiteFerry\\' ) ) {
			$file = __DIR__ . '/includes/' . substr( $class, 10 ) . '.php';
			if ( is_file( $file ) ) {
				require $file;
			}
		}
	}
);

register_activation_hook( __FILE__, array( 'SiteFerry\\Schema', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SiteFerry\\Schema', 'deactivate' ) );
add_action( 'plugins_loaded', array( 'SiteFerry\\Plugin', 'boot' ) );
