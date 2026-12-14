<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

class Plugin {
	public static function boot() {
		if ( is_multisite() ) {
			return;
		}
		Schema::maybe_upgrade();
		add_action( 'rest_api_init', array( RemoteApi::class, 'register' ) );
		add_action( 'rest_api_init', array( AdminApi::class, 'register' ) );
		add_action( 'admin_menu', array( Admin::class, 'menu' ) );
		add_action( 'admin_init', array( Offsite::class, 'oauth_return' ) );
		add_action( 'admin_notices', array( Storage::class, 'admin_notice' ) );
		Updater::register();
		add_filter( 'plugin_action_links_' . plugin_basename( SITECOURIER_FILE ), array( Admin::class, 'action_links' ) );
		add_filter(
			'cron_schedules',
			static function ( $s ) {
				$s['sitecourier_minute'] = array( 'interval' => 60, 'display' => 'Every minute (SiteCourier)' );
				return $s;
			}
		);
		add_action( 'sitecourier_tick', array( __CLASS__, 'tick' ) );
		add_action( 'wp_ajax_sitecourier_kick', array( __CLASS__, 'on_kick' ) );
		add_action( 'wp_ajax_nopriv_sitecourier_kick', array( __CLASS__, 'on_kick' ) );
		add_action( 'wp_ajax_sitecourier_relogin', array( __CLASS__, 'on_relogin' ) );
		add_action( 'wp_ajax_nopriv_sitecourier_relogin', array( __CLASS__, 'on_relogin' ) );
		add_action( 'sitecourier_daily', array( __CLASS__, 'daily' ) );
		if ( ! wp_next_scheduled( 'sitecourier_tick' ) ) {
			wp_schedule_event( time() + 60, 'sitecourier_minute', 'sitecourier_tick' );
		}
		if ( ! wp_next_scheduled( 'sitecourier_daily' ) ) {
			wp_schedule_event( time() + 3600, 'daily', 'sitecourier_daily' );
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'sitecourier', Cli::class );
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
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::table( 'log' ) . ' WHERE created_at < %s', gmdate( 'Y-m-d H:i:s', time() - 180 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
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
				'body'      => array( 'action' => 'sitecourier_kick', 'id' => (int) $id, 'sig' => self::kick_sig( $id ) ),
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
		$id = absint( wp_unslash( $_POST['id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification -- HMAC-signed instead.
		if ( ! $id || ! hash_equals( self::kick_sig( $id ), (string) wp_unslash( $_POST['sig'] ?? '' ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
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
		$t    = bin2hex( random_bytes( 24 ) );
		$all  = array_filter(
			(array) get_option( 'sitecourier_relogin', array() ),
			static function ( $e ) {
				return is_array( $e ) && $e['exp'] > time();
			}
		);
		$all[ hash( 'sha256', $t ) ] = array( 'email' => $u->user_email, 'exp' => time() + 12 * HOUR_IN_SECONDS );
		update_option( 'sitecourier_relogin', $all, false );
		return $t;
	}

	public static function on_relogin() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) || ! Security::rate_ok( 'relogin:' . $ip, 10, 600 ) ) {
			wp_send_json_error( null, 429 );
		}
		$h   = hash( 'sha256', (string) wp_unslash( $_POST['token'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the token is the credential; only its hash is used.
		$all = (array) get_option( 'sitecourier_relogin', array() );
		$e   = $all[ $h ] ?? null;
		unset( $all[ $h ] );
		update_option( 'sitecourier_relogin', $all, false );
		if ( ! is_array( $e ) || $e['exp'] <= time() ) {
			wp_send_json_error( array( 'message' => 'This sign-in link was already used or has expired. Log in with an account from the source site.' ), 403 );
		}
		$u = get_user_by( 'email', $e['email'] );
		if ( ! $u || ! user_can( $u, Security::capability() ) ) {
			wp_send_json_error( array( 'message' => 'No administrator with your email address exists in the copied site. Log in with an account from the source site.' ), 403 );
		}
		wp_set_auth_cookie( $u->ID, false, is_ssl() );
		Log::add( 'info', 'relogin', sprintf( 'User %s logged back in after a pull.', $u->user_login ) );
		wp_send_json_success();
	}
}
