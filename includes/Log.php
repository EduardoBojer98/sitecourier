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
		$t     = Schema::table( 'log' );
		$where = '1=1';
		$args  = array();
		if ( ! empty( $f['job_id'] ) ) {
			$where .= ' AND job_id = %d';
			$args[] = (int) $f['job_id'];
		}
		if ( ! empty( $f['level'] ) ) {
			$where .= ' AND level = %s';
			$args[] = (string) $f['level'];
		}
		$args[] = max( 1, min( 500, (int) ( $f['limit'] ?? 100 ) ) );
		return $wpdb->get_results( $wpdb->prepare( "SELECT l.*, u.user_login FROM $t l LEFT JOIN {$wpdb->users} u ON u.ID = l.user_id WHERE $where ORDER BY l.id DESC LIMIT %d", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}
}
