<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

class Settings {
	const DEFAULTS = array(
		'backup_retention'    => 3,
		'production_approval' => false,
		'notify_email'        => '',
		'notify_success'      => false,
		'notify_failure'      => true,
		'rows_per_batch'      => 1000,
		'chunk_bytes'         => 4194304,
		'time_budget'         => 20,
		'mode'                => 'beginner',
		'offsite_auto'        => array(),
	);

	public static function all() {
		return array_merge( self::DEFAULTS, array_intersect_key( (array) get_option( 'sitecourier_settings', array() ), self::DEFAULTS ) );
	}

	public static function get( $k ) {
		return self::all()[ $k ] ?? null;
	}

	public static function save( array $in ) {
		$s = self::all();
		foreach ( $in as $k => $v ) {
			if ( ! array_key_exists( $k, self::DEFAULTS ) ) {
				continue;
			}
			$d = self::DEFAULTS[ $k ];
			if ( is_array( $d ) ) {
				$s[ $k ] = array_values( array_filter( array_map( 'sanitize_key', (array) $v ), array( Offsite::class, 'get' ) ) );
			} elseif ( is_bool( $d ) ) {
				$s[ $k ] = (bool) $v;
			} elseif ( is_int( $d ) ) {
				$s[ $k ] = max( 1, (int) $v );
			} elseif ( 'notify_email' === $k ) {
				$s[ $k ] = is_email( $v ) ? sanitize_email( $v ) : '';
			} else {
				$s[ $k ] = in_array( $v, array( 'beginner', 'advanced' ), true ) ? $v : $d;
			}
		}
		$s['chunk_bytes']    = min( Files::MAX_CHUNK, max( 65536, $s['chunk_bytes'] ) );
		$s['rows_per_batch'] = min( 5000, $s['rows_per_batch'] );
		$s['time_budget']    = min( 60, max( 5, $s['time_budget'] ) );
		update_option( 'sitecourier_settings', $s, false );
		return $s;
	}
}
