<?php
namespace SiteFerry;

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
		add_filter( 'plugin_action_links_' . plugin_basename( SITEFERRY_FILE ), array( Admin::class, 'action_links' ) );
		add_filter(
			'cron_schedules',
			static function ( $s ) {
				$s['siteferry_minute'] = array( 'interval' => 60, 'display' => 'Every minute (SiteFerry)' );
				return $s;
			}
		);
		add_action( 'siteferry_tick', array( __CLASS__, 'tick' ) );
		add_action( 'siteferry_daily', array( __CLASS__, 'daily' ) );
		if ( ! wp_next_scheduled( 'siteferry_tick' ) ) {
			wp_schedule_event( time() + 60, 'siteferry_minute', 'siteferry_tick' );
		}
		if ( ! wp_next_scheduled( 'siteferry_daily' ) ) {
			wp_schedule_event( time() + 3600, 'daily', 'siteferry_daily' );
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'siteferry', Cli::class );
		}
	}

	public static function tick() {
		Jobs::tick();
		Profiles::run_due();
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
		if ( ! wp_next_scheduled( 'siteferry_tick' ) ) {
			wp_schedule_event( time(), 'siteferry_minute', 'siteferry_tick' );
		}
		if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			spawn_cron();
		}
	}
}
