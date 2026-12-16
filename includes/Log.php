<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/** History and audit trail. Never pass secrets, headers or request bodies here. */
class Log {
	public static function add( $level, $event, $message, $job_id = null ) {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'log' ),
			array(
				'job_id'     => $job_id,
				'user_id'    => get_current_user_id(),
				'level'      => in_array( $level, array( 'info', 'warning', 'error' ), true ) ? $level : 'info',
				'event'      => substr( sanitize_key( $event ), 0, 60 ),
				'message'    => wp_strip_all_tags( (string) $message ),
				'created_at' => current_time( 'mysql', true ),
			)
		);
	}

	public static function query( array $f = array() ) {
		global $wpdb;
		$job_id = ! empty( $f['job_id'] ) ? (int) $f['job_id'] : 0;
		$level  = ! empty( $f['level'] ) ? (string) $f['level'] : '';
		$limit  = max( 1, min( 500, (int) ( $f['limit'] ?? 100 ) ) );
		return $wpdb->get_results( $wpdb->prepare( "SELECT l.*, u.user_login FROM %i l LEFT JOIN %i u ON u.ID = l.user_id WHERE ( %d = 0 OR l.job_id = %d ) AND ( %s = '' OR l.level = %s ) ORDER BY l.id DESC LIMIT %d", Schema::table( 'log' ), $wpdb->users, $job_id, $job_id, $level, $level, $limit ), ARRAY_A );
	}
}
