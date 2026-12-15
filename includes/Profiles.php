<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/** Saved migration configurations, optionally scheduled. */
class Profiles {
	const SCHEDULES = array(
		''       => 0,
		'hourly' => HOUR_IN_SECONDS,
		'daily'  => DAY_IN_SECONDS,
		'weekly' => WEEK_IN_SECONDS,
	);

	private static function t() {
		return Schema::table( 'profiles' );
	}

	private static function decode( $r ) {
		if ( $r ) {
			$r['id']     = (int) $r['id'];
			$r['env_id'] = $r['env_id'] ? (int) $r['env_id'] : null;
			$r['params'] = json_decode( $r['params'], true );
		}
		return $r;
	}

	public static function all() {
		global $wpdb;
		return array_map( array( __CLASS__, 'decode' ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY name', self::t() ), ARRAY_A ) );
	}

	public static function get( $id ) {
		global $wpdb;
		return self::decode( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::t(), $id ), ARRAY_A ) );
	}

	/** @return array|\WP_Error */
	public static function save( array $in, $id = 0 ) {
		global $wpdb;
		$name = substr( sanitize_text_field( $in['name'] ?? '' ), 0, 190 );
		if ( '' === $name ) {
			return new \WP_Error( 'sitecourier_profile', __( 'Give the profile a name.', 'sitecourier' ) );
		}
		$params = (array) ( $in['params'] ?? array() );
		$env    = Connections::get( (int) ( $params['env_id'] ?? 0 ) );
		if ( ! $env || 'outgoing' !== $env['direction'] ) {
			return new \WP_Error( 'sitecourier_profile', __( 'Choose a connected environment.', 'sitecourier' ) );
		}
		$schedule = isset( self::SCHEDULES[ $in['schedule'] ?? '' ] ) ? (string) ( $in['schedule'] ?? '' ) : '';
		unset( $params['confirm'], $params['scheduled_confirm'], $params['scheduled_by'] );
		if ( $schedule ) {
			// Scheduling pre-authorises unattended runs, so it needs the same typed confirmation as a manual run.
			$host = 'pull' === ( $params['direction'] ?? '' ) ? wp_parse_url( home_url(), PHP_URL_HOST ) : wp_parse_url( $env['url'], PHP_URL_HOST );
			if ( strtolower( trim( (string) ( $in['confirm'] ?? '' ) ) ) !== strtolower( (string) $host ) ) {
				return new \WP_Error( 'sitecourier_confirm', sprintf( /* translators: %s host */ __( 'To schedule unattended runs, type the destination domain: %s', 'sitecourier' ), $host ) );
			}
			$params['scheduled_confirm'] = $host;
			$params['scheduled_by']      = get_current_user_id(); // Scheduled jobs count as created by this admin, so they cannot approve them.
		}
		$row = array(
			'name'       => $name,
			'env_id'     => (int) $env['id'],
			'params'     => wp_json_encode( $params ),
			'schedule'   => $schedule,
			'updated_at' => current_time( 'mysql', true ),
		);
		if ( $id ) {
			$wpdb->update( self::t(), $row, array( 'id' => (int) $id ) );
		} else {
			$wpdb->insert( self::t(), $row + array( 'created_at' => $row['updated_at'] ) );
			$id = (int) $wpdb->insert_id;
		}
		Log::add( 'info', 'profile_saved', sprintf( 'Profile "%s" saved%s.', $name, $schedule ? " (runs $schedule)" : '' ) );
		return self::get( $id );
	}

	public static function duplicate( $id ) {
		global $wpdb;
		$p = self::get( $id );
		if ( ! $p ) {
			return null;
		}
		unset( $p['params']['scheduled_confirm'], $p['params']['scheduled_by'] );
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			self::t(),
			array(
				'name'       => substr( $p['name'] . ' (copy)', 0, 190 ),
				'env_id'     => $p['env_id'],
				'params'     => wp_json_encode( $p['params'] ),
				'schedule'   => '',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		return self::get( (int) $wpdb->insert_id );
	}

	public static function delete( $id ) {
		global $wpdb;
		return (bool) $wpdb->delete( self::t(), array( 'id' => (int) $id ) );
	}

	/** @return array|\WP_Error the job. $confirm: typed host (manual) or null to use the scheduled confirmation. */
	public static function run( $id, $confirm, $user_id = null ) {
		global $wpdb;
		$p = self::get( $id );
		if ( ! $p ) {
			return new \WP_Error( 'sitecourier_profile', __( 'Profile not found.', 'sitecourier' ) );
		}
		$in               = $p['params'];
		$in['type']       = 'migrate';
		$in['env_id']     = $p['env_id'];
		$in['profile_id'] = $p['id'];
		$in['label']      = $in['label'] ?? $p['name'];
		$in['confirm']    = null === $confirm ? ( $in['scheduled_confirm'] ?? '' ) : $confirm;
		$job              = Jobs::create( $in, $user_id );
		if ( ! is_wp_error( $job ) ) {
			$wpdb->update( self::t(), array( 'last_run' => current_time( 'mysql', true ) ), array( 'id' => $p['id'] ) );
		}
		return $job;
	}

	/** Cron: start scheduled profiles that are due. */
	public static function run_due() {
		foreach ( self::all() as $p ) {
			$every = self::SCHEDULES[ $p['schedule'] ] ?? 0;
			if ( ! $every || ( $p['last_run'] && strtotime( $p['last_run'] . ' UTC' ) > time() - $every ) ) {
				continue;
			}
			$job = self::run( $p['id'], null, (int) ( $p['params']['scheduled_by'] ?? 0 ) );
			if ( is_wp_error( $job ) ) {
				global $wpdb;
				$wpdb->update( self::t(), array( 'last_run' => current_time( 'mysql', true ) ), array( 'id' => $p['id'] ) ); // Don't retry every minute.
				Log::add( 'error', 'schedule_failed', sprintf( 'Scheduled profile "%s" could not start: %s', $p['name'], $job->get_error_message() ) );
			}
		}
	}
}
