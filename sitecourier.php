<?php
/**
 * Plugin Name:       SiteCourier
 * Description:       Secure, self-hosted migrations, backups and environment management. No accounts, no telemetry.
 * Version:           0.3.3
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

// Too old a PHP or WordPress: say so in wp-admin and load nothing else, instead of a fatal error.
if ( version_compare( PHP_VERSION, '7.4', '<' ) || version_compare( $GLOBALS['wp_version'], '6.2', '<' ) ) {
	add_action(
		'admin_notices',
		static function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				printf(
					'<div class="notice notice-error"><p>%s</p></div>',
					esc_html__( 'SiteCourier needs PHP 7.4 or newer and WordPress 6.2 or newer. It is not running.', 'sitecourier' )
				);
			}
		}
	);
	return;
}

define( 'SITECOURIER_VERSION', '0.3.3' );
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
add_filter( 'cron_schedules', array( 'SiteCourier\\Plugin', 'cron_schedules' ) ); // At load, so it also exists in the activation request.
add_action( 'plugins_loaded', array( 'SiteCourier\\Plugin', 'boot' ) );
