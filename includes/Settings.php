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
		'backup_password'     => '', // Encrypted at rest (Security::encrypt); never sent to the browser.
	);

	public static function all() {
		return array_merge( self::DEFAULTS, array_intersect_key( (array) get_option( 'sitecourier_settings', array() ), self::DEFAULTS ) );
	}

	/** For the UI: the backup password is only reported as set or not. */
	public static function public_all() {
		$s                        = self::all();
		$s['backup_password_set'] = '' !== $s['backup_password'];
		unset( $s['backup_password'] );
		return $s;
	}

	/** Plain backup zip password, or '' when none is set. */
	public static function backup_password() {
		return (string) Security::decrypt( self::all()['backup_password'] );
	}

	/** Trim, drop control characters, cap the length. */
	public static function clean_password( $v ) {
		return substr( preg_replace( '/[\x00-\x1F\x7F]/', '', trim( (string) $v ) ), 0, 256 );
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
			if ( 'backup_password' === $k ) { // '' keeps the stored value; clear it with backup_password_clear.
				$v = self::clean_password( $v );
				if ( '' !== $v ) {
					$s[ $k ] = Security::encrypt( $v );
				}
			} elseif ( is_array( $d ) ) {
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
		if ( ! empty( $in['backup_password_clear'] ) && empty( $in['backup_password'] ) ) {
			$s['backup_password'] = '';
		}
		$s['chunk_bytes']    = min( Files::MAX_CHUNK, max( 65536, $s['chunk_bytes'] ) );
		$s['rows_per_batch'] = min( 5000, $s['rows_per_batch'] );
		$s['time_budget']    = min( 60, max( 5, $s['time_budget'] ) );
		update_option( 'sitecourier_settings', $s, false );
		return self::public_all();
	}
}
