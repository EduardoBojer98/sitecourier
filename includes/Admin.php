<?php
namespace SiteFerry;

defined( 'ABSPATH' ) || exit;

/** wp-admin page that hosts the dashboard app. The app only talks to AdminApi. */
class Admin {
	public static function menu() {
		$hook = add_menu_page( 'SiteFerry', 'SiteFerry', Security::capability(), 'siteferry', array( __CLASS__, 'render' ), 'dashicons-migrate', 76 );
		add_action( "admin_print_scripts-$hook", array( __CLASS__, 'assets' ) );
	}

	public static function action_links( $links ) {
		if ( Security::can() ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=siteferry' ) ) . '">' . esc_html__( 'Open', 'siteferry' ) . '</a>' );
		}
		return $links;
	}

	public static function assets() {
		$v = SITEFERRY_VERSION . '.' . filemtime( SITEFERRY_DIR . '/assets/admin.js' );
		wp_enqueue_style( 'siteferry', plugins_url( 'assets/admin.css', SITEFERRY_FILE ), array(), $v );
		wp_enqueue_script( 'siteferry', plugins_url( 'assets/admin.js', SITEFERRY_FILE ), array( 'wp-api-fetch' ), $v, true );
		wp_add_inline_script(
			'siteferry',
			'window.SiteFerry = ' . wp_json_encode(
				array(
					'root'    => esc_url_raw( rest_url( 'siteferry/v1/admin' ) ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
					'site'    => array( 'name' => get_bloginfo( 'name' ), 'home' => home_url(), 'host' => wp_parse_url( home_url(), PHP_URL_HOST ), 'env_type' => wp_get_environment_type() ),
					'user_id' => get_current_user_id(),
					'version' => SITEFERRY_VERSION,
				)
			) . ';',
			'before'
		);
	}

	public static function render() {
		if ( ! Security::can() ) {
			wp_die( esc_html__( 'You are not allowed to use SiteFerry.', 'siteferry' ), 403 );
		}
		echo '<div class="wrap siteferry-wrap"><div id="siteferry-app" aria-live="polite"><p>' . esc_html__( 'Loading SiteFerry…', 'siteferry' ) . '</p></div><noscript>' . esc_html__( 'SiteFerry needs JavaScript.', 'siteferry' ) . '</noscript></div>';
	}
}
