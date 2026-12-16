<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

class Plugin {
	/**
	 * Problems that stop SiteCourier ('hard') or only limit it ('soft'), as codes. Soft ones touch the
	 * filesystem, so they are only computed when asked for. Never fatal.
	 *
	 * @param bool $soft Also compute the soft problems.
	 * @return array{hard: string[], soft: string[]}
	 */
	public static function requirements( $soft = false ) {
		$p = array(
			'hard' => array(),
			'soft' => array(),
		);
		if ( ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'openssl_get_cipher_methods' ) || ! in_array( 'aes-256-gcm', array_map( 'strtolower', openssl_get_cipher_methods() ), true ) ) {
			$p['hard'][] = 'openssl';
		}
		if ( ! function_exists( 'json_encode' ) ) {
			$p['hard'][] = 'json';
		}
		if ( is_multisite() ) {
			$p['hard'][] = 'multisite';
		}
		if ( $soft && ! $p['hard'] ) {
			if ( ! class_exists( 'ZipArchive' ) ) {
				$p['soft'][] = 'zip';
			}
			try {
				if ( ! wp_is_writable( Storage::ensure() ) ) {
					$p['soft'][] = 'storage';
				}
			} catch ( \Throwable $e ) {
				$p['soft'][] = 'storage';
			}
		}
		return $p;
	}

	/** admin_notices: translated here, so nothing calls __() before init. */
	public static function requirement_notice() {
		if ( ! current_user_can( Security::capability() ) ) {
			return;
		}
		$text = array(
			'openssl'   => __( 'SiteCourier needs the PHP OpenSSL extension with AES-256-GCM. It is not running.', 'sitecourier' ),
			'json'      => __( 'SiteCourier needs the PHP JSON extension. It is not running.', 'sitecourier' ),
			'multisite' => __( 'SiteCourier does not support multisite yet. It is not running.', 'sitecourier' ),
			'zip'       => __( 'SiteCourier: the PHP ZipArchive extension is missing, so backup zip files cannot be created.', 'sitecourier' ),
			'storage'   => __( 'SiteCourier: its storage folder in the uploads directory is not writable, so jobs and backups will fail.', 'sitecourier' ),
		);
		$req  = self::requirements( true );
		foreach ( array_merge( $req['hard'], $req['soft'] ) as $code ) {
			printf( '<div class="notice notice-%s"><p>%s</p></div>', in_array( $code, $req['hard'], true ) ? 'error' : 'warning', esc_html( $text[ $code ] ) );
		}
	}

	/** Display label for the cron interval; translated only once init has run (before it, __() would load the textdomain too early). */
	public static function cron_schedules( $s ) {
		$s['sitecourier_minute'] = array(
			'interval' => 60,
			'display'  => did_action( 'init' ) ? __( 'Every minute (SiteCourier)', 'sitecourier' ) : 'Every minute (SiteCourier)',
		);
		return $s;
	}

	/** plugins_loaded: hooks only. No queries, no scheduling, no translations. */
	public static function boot() {
		add_action( 'admin_notices', array( __CLASS__, 'requirement_notice' ) );
		if ( self::requirements()['hard'] ) {
			return;
		}
		add_action( 'init', array( __CLASS__, 'init' ) );
		add_action( 'rest_api_init', array( RemoteApi::class, 'register' ) );
		add_action( 'rest_api_init', array( AdminApi::class, 'register' ) );
		add_action( 'admin_menu', array( Admin::class, 'menu' ) );
		add_action( 'admin_init', array( Offsite::class, 'oauth_return' ) );
		add_action( 'admin_notices', array( Storage::class, 'admin_notice' ) );
		Updater::register();
		add_filter( 'plugin_action_links_' . plugin_basename( SITECOURIER_FILE ), array( Admin::class, 'action_links' ) );
		add_action( 'sitecourier_tick', array( __CLASS__, 'tick' ) );
		add_action( 'wp_ajax_sitecourier_kick', array( __CLASS__, 'on_kick' ) );
		add_action( 'wp_ajax_nopriv_sitecourier_kick', array( __CLASS__, 'on_kick' ) );
		add_action( 'wp_ajax_sitecourier_relogin', array( __CLASS__, 'on_relogin' ) );
		add_action( 'wp_ajax_nopriv_sitecourier_relogin', array( __CLASS__, 'on_relogin' ) );
		add_action( 'sitecourier_daily', array( __CLASS__, 'daily' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'sitecourier', Cli::class );
		}
	}

	/**
	 * init: schema upgrades, and re-adding lost cron events. The re-add runs only on wp-admin page loads: a background
	 * request (ajax, cron, REST) that loaded the plugin just before it was deactivated would otherwise re-add the events.
	 */
	public static function init() {
		Schema::maybe_upgrade();
		if ( is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() ) {
			Schema::schedule();
		}
	}

	public static function tick() {
		Jobs::tick();
		Profiles::run_due();
		// Rename 0.3.0 backup files to non-executable names, a few seconds at a time, while no job is using storage.
		if ( ! get_option( 'sitecourier_names_converted' ) && ! Jobs::all( array( 'status' => Jobs::RUNNABLE ) ) && Files::convert_legacy( microtime( true ) + 10 ) ) {
			update_option( 'sitecourier_names_converted', 1, false );
		}
	}

	public static function daily() {
		global $wpdb;
		RemoteApi::purge_nonces();
		Jobs::cleanup_stale();
		Backups::prune( 3 * DAY_IN_SECONDS ); // Backups made by a peer's swap are pruned here, never by the peer, so a peer cannot flush rollback history quickly.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', Schema::table( 'log' ), gmdate( 'Y-m-d H:i:s', time() - 180 * DAY_IN_SECONDS ) ) );
	}

	/** Make sure cron picks up new work soon, even if no admin page is open. */
	public static function schedule_tick() {
		if ( ! wp_next_scheduled( 'sitecourier_tick' ) ) {
			wp_schedule_event( time(), 'sitecourier_minute', 'sitecourier_tick' );
		}
		if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			spawn_cron();
		}
	}

	/** Fire-and-forget request to this site so a running job keeps going with no browser tab open. */
	public static function kick( $id ) {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ! apply_filters( 'sitecourier_kick', true, $id ) ) {
			return;
		}
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, same loopback rule as WP-Cron.
				'body'      => array(
			'action' => 'sitecourier_kick',
			'id'     => (int) $id,
			'sig'    => self::kick_sig( $id ),
			),
			)
		);
	}

	private static function kick_sig( $id ) {
		$k = get_option( 'sitecourier_kick_key' );
		if ( ! $k ) {
			$k = bin2hex( random_bytes( 32 ) );
			update_option( 'sitecourier_kick_key', $k, false );
		}
		return hash_hmac( 'sha256', 'kick:' . (int) $id, $k );
	}

	/** Loopback handler. A replayed signature can only advance that job one locked, idempotent step. */
	public static function on_kick() {
		$id  = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- HMAC-signed instead.
		$sig = isset( $_POST['sig'] ) ? sanitize_text_field( wp_unslash( $_POST['sig'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- HMAC-signed instead.
		if ( ! $id || ! hash_equals( self::kick_sig( $id ), $sig ) ) {
			wp_die( '', '', 403 );
		}
		Jobs::step( $id );
		wp_die();
	}

	/**
	 * One-time token so the admin who started a pull stays logged in after the users table is replaced.
	 * Stored hashed in a sitecourier_* option, which survives the swap.
	 */
	public static function relogin_token() {
		$u = wp_get_current_user();
		if ( ! $u->ID || ! $u->user_email ) {
			return null;
		}
		$t                           = bin2hex( random_bytes( 24 ) );
		$all                         = array_filter(
			(array) get_option( 'sitecourier_relogin', array() ),
			static function ( $e ) {
				return is_array( $e ) && $e['exp'] > time();
			}
		);
		$all[ hash( 'sha256', $t ) ] = array(
			'email' => $u->user_email,
			'exp'   => time() + 12 * HOUR_IN_SECONDS,
		);
		update_option( 'sitecourier_relogin', $all, false );
		return $t;
	}

	public static function on_relogin() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) || ! Security::rate_ok( 'relogin:' . $ip, 10, 600 ) ) {
			wp_send_json_error( null, 429 );
		}
		$tok = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- the single-use token is the credential, and the request is rate limited.
		$h   = hash( 'sha256', $tok );
		$all = (array) get_option( 'sitecourier_relogin', array() );
		$e   = $all[ $h ] ?? null;
		unset( $all[ $h ] );
		update_option( 'sitecourier_relogin', $all, false );
		if ( ! is_array( $e ) || $e['exp'] <= time() ) {
			wp_send_json_error( array( 'message' => __( 'This sign-in link was already used or has expired. Log in with an account from the source site.', 'sitecourier' ) ), 403 );
		}
		$u = get_user_by( 'email', $e['email'] );
		if ( ! $u || ! user_can( $u, Security::capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'No administrator with your email address exists in the copied site. Log in with an account from the source site.', 'sitecourier' ) ), 403 );
		}
		wp_set_auth_cookie( $u->ID, false, is_ssl() );
		Log::add( 'info', 'relogin', sprintf( 'User %s logged back in after a pull.', $u->user_login ) );
		wp_send_json_success();
	}
}
