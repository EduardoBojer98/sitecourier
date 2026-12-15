<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/** wp-admin page that hosts the dashboard app. The app only talks to AdminApi. */
class Admin {
	/** @var string|false Hook suffix of the SiteCourier screen. */
	private static $hook = false;

	public static function menu() {
		self::$hook = add_menu_page( 'SiteCourier', 'SiteCourier', Security::capability(), 'sitecourier', array( __CLASS__, 'render' ), 'data:image/svg+xml;base64,' . base64_encode( (string) Files::get_contents( SITECOURIER_DIR . '/assets/icon.svg' ) ), 76 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function action_links( $links ) {
		if ( Security::can() ) {
			array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=sitecourier' ) ) . '">' . esc_html__( 'Open', 'sitecourier' ) . '</a>' );
		}
		return $links;
	}

	public static function assets( $hook_suffix ) {
		if ( ! self::$hook || self::$hook !== $hook_suffix ) {
			return;
		}
		$v = SITECOURIER_VERSION . '.' . filemtime( SITECOURIER_DIR . '/assets/admin.js' );
		wp_enqueue_style( 'sitecourier', plugins_url( 'assets/admin.css', SITECOURIER_FILE ), array(), $v );
		wp_enqueue_script( 'sitecourier', plugins_url( 'assets/admin.js', SITECOURIER_FILE ), array( 'wp-api-fetch', 'wp-i18n' ), $v, true );
		wp_set_script_translations( 'sitecourier', 'sitecourier' );
		wp_add_inline_script(
			'sitecourier',
			'window.SiteCourier = ' . wp_json_encode(
				array(
					'root'       => esc_url_raw( rest_url( 'sitecourier/v1/admin' ) ),
					'nonce'      => wp_create_nonce( 'wp_rest' ),
					'site'       => array(
						'name'     => get_bloginfo( 'name' ),
						'home'     => home_url(),
						'host'     => wp_parse_url( home_url(), PHP_URL_HOST ),
						'env_type' => wp_get_environment_type(),
					),
					'user_id'    => get_current_user_id(),
					'ajax'       => admin_url( 'admin-ajax.php' ),
					'admin_page' => admin_url( 'admin.php?page=sitecourier' ),
					'version'    => SITECOURIER_VERSION,
				)
			) . ';',
			'before'
		);
	}

	public static function render() {
		if ( ! Security::can() ) {
			wp_die( esc_html__( 'You are not allowed to use SiteCourier.', 'sitecourier' ), 403 );
		}
		echo '<div class="wrap sitecourier-wrap"><div id="sitecourier-app" aria-live="polite"><p>' . esc_html__( 'Loading SiteCourier…', 'sitecourier' ) . '</p></div><noscript>' . esc_html__( 'SiteCourier needs JavaScript.', 'sitecourier' ) . '</noscript></div>';
	}
}
