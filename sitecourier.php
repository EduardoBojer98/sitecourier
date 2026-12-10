<?php
/**
 * Plugin Name:       SiteCourier
 * Description:       Secure, self-hosted migrations, backups and environment management. No accounts, no telemetry.
 * Version:           0.3.0
 * Author:            Eduardo Eugen Bojer
 * Author URI:        https://eduardobojer.com/
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sitecourier
 * Update URI:        https://github.com/EduardoBojer98/sitecourier
 */

defined( 'ABSPATH' ) || exit;

define( 'SITECOURIER_VERSION', '0.3.0' );
define( 'SITECOURIER_PROTOCOL', 1 );
define( 'SITECOURIER_FILE', __FILE__ );
define( 'SITECOURIER_DIR', __DIR__ );

spl_autoload_register(
	static function ( $class ) {
		if ( 0 === strpos( $class, 'SiteCourier\\' ) ) {
			$file = __DIR__ . '/includes/' . substr( $class, 12 ) . '.php';
			if ( is_file( $file ) ) {
				require $file;
			}
		}
	}
);

register_activation_hook( __FILE__, array( 'SiteCourier\\Schema', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SiteCourier\\Schema', 'deactivate' ) );
add_action( 'plugins_loaded', array( 'SiteCourier\\Plugin', 'boot' ) );
