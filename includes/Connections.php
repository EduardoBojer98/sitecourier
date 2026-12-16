<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * Environments (= connections to other sites) and the pairing protocol. See ARCHITECTURE.md §4.
 * direction "outgoing": we can call that site. "incoming": that site can call us.
 */
class Connections {
	const SCOPES     = array( 'db:read', 'db:write', 'files:read', 'files:write', 'backup' );
	const TYPES      = array( 'local', 'development', 'staging', 'production', 'custom' );
	const CODE_TTL   = 900;
	const CODE_TRIES = 5;

	private static function t() {
		return Schema::table( 'environments' );
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::t(), $id ), ARRAY_A );
	}

	public static function find( $uuid, $direction ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE env_uuid = %s AND direction = %s', self::t(), $uuid, $direction ), ARRAY_A );
	}

	public static function all() {
		global $wpdb;
		return array_map( array( __CLASS__, 'public_row' ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY client, project, name', self::t() ), ARRAY_A ) );
	}

	/** Row safe to send to the browser: never includes the secret. */
	public static function public_row( $r ) {
		if ( ! $r ) {
			return null;
		}
		unset( $r['secret_enc'] );
		$r['id']     = (int) $r['id'];
		$r['scopes'] = array_values( array_filter( explode( ',', (string) $r['scopes'] ) ) );
		$r['info']   = $r['info'] ? json_decode( $r['info'], true ) : null;
		return $r;
	}

	public static function secret( array $row ) {
		$s = Security::decrypt( $row['secret_enc'] );
		if ( null === $s ) {
			throw new \RuntimeException( 'Stored connection secret cannot be decrypted (WordPress salts changed?). Reconnect this site.' );
		}
		return $s;
	}

	public static function clean_scopes( $scopes ) {
		return array_values( array_intersect( self::SCOPES, (array) $scopes ) );
	}

	/* ---------- Site A: issue a code, accept a request, approve ---------- */

	/** Returns the one-time connection string shown to the admin. Replaces any previous code. */
	public static function create_code( array $scopes ) {
		$scopes = self::clean_scopes( $scopes ) ?: array( 'db:read', 'files:read' ); // Least privilege by default.
		$code   = Security::token( 24 );
		update_option(
			'sitecourier_pairing',
			array(
				'hash'    => Security::hash( $code ),
				'expires' => time() + self::CODE_TTL,
				'scopes'  => $scopes,
				'tries'   => 0,
			),
			false
		);
		Log::add( 'info', 'pairing_code_created', 'Connection key generated (scopes: ' . implode( ', ', $scopes ) . ').' );
		return array(
			'connection' => 'sf1.' . rtrim(
				strtr(
					base64_encode(
						wp_json_encode(
							array(
								'u' => home_url(),
								'c' => $code,
							)
						)
					),
					'+/',
					'-_'
				),
				'='
			),
			'expires'    => time() + self::CODE_TTL,
			'scopes'     => $scopes,
		);
	}

	public static function cancel_code() {
		delete_option( 'sitecourier_pairing' );
	}

	/**
	 * Handle POST remote/pair from site B. Public endpoint: everything is validated here.
	 *
	 * @return array|\WP_Error
	 */
	public static function accept_pair( array $b, $ip ) {
		global $wpdb;
		$fail = new \WP_Error( 'sitecourier_pair', __( 'Pairing failed. Generate a new connection key and try again.', 'sitecourier' ), array( 'status' => 403 ) );
		if ( ! Security::rate_ok( 'pair-ip:' . $ip, 10, 900 ) || ! Security::rate_ok( 'pair-all', 60, 900 ) ) {
			return new \WP_Error( 'sitecourier_rate', __( 'Too many attempts.', 'sitecourier' ), array( 'status' => 429 ) );
		}
		$p = get_option( 'sitecourier_pairing' );
		if ( ! is_array( $p ) || empty( $p['hash'] ) || time() > (int) $p['expires'] ) {
			return $fail;
		}
		if ( ! is_string( $b['code'] ?? null ) || ! hash_equals( $p['hash'], Security::hash( $b['code'] ) ) ) {
			$p['tries'] = (int) $p['tries'] + 1;
			$p['tries'] >= self::CODE_TRIES ? delete_option( 'sitecourier_pairing' ) : update_option( 'sitecourier_pairing', $p, false );
			Log::add( 'warning', 'pairing_failed', 'Invalid connection key attempt from ' . $ip . '.' );
			return $fail;
		}
		delete_option( 'sitecourier_pairing' ); // One use only.
		$uuid   = $b['env_id'] ?? '';
		$secret = $b['secret'] ?? '';
		$url    = Security::peer_url( $b['url'] ?? '' );
		if ( ! Security::is_uuid( $uuid ) || ! is_string( $secret ) || ! preg_match( '/^[A-Za-z0-9_-]{43}$/', $secret ) || $uuid === get_option( 'sitecourier_env_id' ) ) {
			return $fail;
		}
		if ( is_wp_error( $url ) ) {
			$url = esc_url_raw( (string) ( $b['url'] ?? '' ) ); // Informational only; we never call an incoming peer.
		}
		$row      = array(
			'env_uuid'   => $uuid,
			'name'       => substr( sanitize_text_field( (string) ( $b['name'] ?? 'Unnamed site' ) ), 0, 190 ),
			'url'        => substr( (string) $url, 0, 255 ),
			'direction'  => 'incoming',
			'secret_enc' => Security::encrypt( $secret ),
			'scopes'     => implode( ',', $p['scopes'] ),
			'status'     => 'pending',
			'request_ip' => $ip,
			'created_at' => current_time( 'mysql', true ),
		);
		$existing = self::find( $uuid, 'incoming' );
		if ( $existing && 'revoked' !== $existing['status'] ) {
			Log::add( 'warning', 'pairing_refused', sprintf( 'Connection request from IP %s claimed the identity of existing connection "%s"; refused. Revoke it first to reconnect.', $ip, $existing['name'] ) );
			return $fail;
		}
		$existing ? $wpdb->update( self::t(), $row, array( 'id' => $existing['id'] ) ) : $wpdb->insert( self::t(), $row );
		Log::add( 'warning', 'pairing_requested', sprintf( 'Connection request from "%s" (%s, IP %s) waits for approval.', $row['name'], $row['url'], $ip ) );
		return array(
			'status' => 'pending',
			'env_id' => get_option( 'sitecourier_env_id' ),
			'name'   => get_bloginfo( 'name' ),
			'scopes' => $p['scopes'],
		);
	}

	/* ---------- Site B: use a code ---------- */

	public static function parse_connection( $s ) {
		$s = trim( (string) $s );
		if ( 0 !== strpos( $s, 'sf1.' ) ) {
			return null;
		}
		$j = json_decode( (string) base64_decode( strtr( substr( $s, 4 ), '-_', '+/' ), true ), true );
		return is_array( $j ) && is_string( $j['u'] ?? null ) && is_string( $j['c'] ?? null ) ? $j : null;
	}

	/** @return array|\WP_Error the new environment row. */
	public static function connect( $connection, array $meta ) {
		global $wpdb;
		$c = self::parse_connection( $connection );
		if ( ! $c ) {
			return new \WP_Error( 'sitecourier_conn', __( 'That is not a valid SiteCourier connection key.', 'sitecourier' ) );
		}
		$url = Security::peer_url( $c['u'] );
		if ( is_wp_error( $url ) ) {
			return $url;
		}
		$secret = Security::token( 32 );
		try {
			$r = RemoteClient::call_url(
				$url,
				'pair',
				array(
					'code'   => $c['c'],
					'env_id' => get_option( 'sitecourier_env_id' ),
					'name'   => get_bloginfo( 'name' ),
					'url'    => home_url(),
					'secret' => $secret,
				),
				$secret,
				null
			);
		} catch ( \Exception $e ) {
			return new \WP_Error( 'sitecourier_conn', wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
		}
		if ( ! Security::is_uuid( $r['env_id'] ?? null ) ) {
			return new \WP_Error( 'sitecourier_conn', __( 'The other site sent an invalid reply.', 'sitecourier' ) );
		}
		$row      = array(
			'env_uuid'   => $r['env_id'],
			'name'       => substr( sanitize_text_field( $meta['name'] ?? '' ) ?: sanitize_text_field( (string) ( $r['name'] ?? '' ) ), 0, 190 ),
			'url'        => $url,
			'env_type'   => in_array( $meta['env_type'] ?? '', self::TYPES, true ) ? $meta['env_type'] : 'custom',
			'client'     => substr( sanitize_text_field( $meta['client'] ?? '' ), 0, 190 ),
			'project'    => substr( sanitize_text_field( $meta['project'] ?? '' ), 0, 190 ),
			'direction'  => 'outgoing',
			'secret_enc' => Security::encrypt( $secret ),
			'scopes'     => implode( ',', self::clean_scopes( $r['scopes'] ?? array() ) ),
			'status'     => 'pending',
			'created_at' => current_time( 'mysql', true ),
		);
		$existing = self::find( $r['env_id'], 'outgoing' );
		$existing ? $wpdb->update( self::t(), $row, array( 'id' => $existing['id'] ) ) : $wpdb->insert( self::t(), $row );
		$id = $existing ? (int) $existing['id'] : (int) $wpdb->insert_id;
		Log::add( 'info', 'connection_requested', sprintf( 'Connection to "%s" requested; waiting for approval on that site.', $row['name'] ) );
		return self::public_row( self::get( $id ) );
	}

	/** Contact an outgoing environment; activates it once approved and refreshes stored info. */
	public static function ping( $id ) {
		global $wpdb;
		$env = self::get( $id );
		if ( ! $env || 'outgoing' !== $env['direction'] || 'revoked' === $env['status'] ) {
			return new \WP_Error( 'sitecourier_env', __( 'Unknown or revoked environment.', 'sitecourier' ) );
		}
		try {
			$info = RemoteClient::call( $env, 'info', array() );
		} catch ( RemoteError $e ) {
			if ( 'pending' === $e->remote_code ) {
				return array(
					'status'  => 'pending',
					'message' => __( 'Waiting for approval on the other site.', 'sitecourier' ),
				);
			}
			return new \WP_Error( 'sitecourier_ping', wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
		}
		$wpdb->update(
			self::t(),
			array(
				'status'    => 'active',
				'info'      => substr( (string) wp_json_encode( array_diff_key( $info, array( 'tables' => 1 ) ) ), 0, 65535 ) ?: null, // Peer-supplied: capped.
				'last_seen' => current_time( 'mysql', true ),
			),
			array( 'id' => $id )
		);
		return array(
			'status' => 'active',
			'info'   => $info,
		);
	}

	public static function set_status( $id, $status ) {
		global $wpdb;
		$wpdb->update( self::t(), array( 'status' => $status ), array( 'id' => (int) $id ) );
	}

	public static function approve( $id ) {
		$env = self::get( $id );
		if ( ! $env || 'incoming' !== $env['direction'] || 'pending' !== $env['status'] ) {
			return false;
		}
		self::set_status( $id, 'active' );
		Log::add( 'warning', 'connection_approved', sprintf( 'Connection from "%s" approved (scopes: %s).', $env['name'], $env['scopes'] ) );
		return true;
	}

	/** Revoke: incoming = immediately refuse that site; outgoing = tell the peer, then forget locally. */
	public static function revoke( $id ) {
		$env = self::get( $id );
		if ( ! $env ) {
			return false;
		}
		if ( 'outgoing' === $env['direction'] && 'active' === $env['status'] ) {
			try {
				RemoteClient::call( $env, 'disconnect', array() );
			} catch ( \Exception $e ) {
				Log::add( 'warning', 'revoke_remote_failed', 'The other site could not be told about the revoke; it is revoked here anyway: ' . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
			}
		}
		self::set_status( $id, 'revoked' );
		Log::add( 'warning', 'connection_revoked', sprintf( 'Connection "%s" (%s) revoked.', $env['name'], $env['direction'] ) );
		return true;
	}

	public static function delete( $id ) {
		global $wpdb;
		$env = self::get( $id );
		if ( $env && 'active' === $env['status'] ) {
			self::revoke( $id );
		}
		$wpdb->delete( self::t(), array( 'id' => (int) $id ) );
		return (bool) $env;
	}

	public static function update( $id, array $in ) {
		global $wpdb;
		$d = array();
		foreach ( array( 'name', 'client', 'project' ) as $k ) {
			if ( isset( $in[ $k ] ) ) {
				$d[ $k ] = substr( sanitize_text_field( $in[ $k ] ), 0, 190 );
			}
		}
		if ( isset( $in['notes'] ) ) {
			$d['notes'] = sanitize_textarea_field( $in['notes'] );
		}
		if ( isset( $in['env_type'] ) && in_array( $in['env_type'], self::TYPES, true ) ) {
			$d['env_type'] = $in['env_type'];
		}
		if ( isset( $in['scopes'] ) ) {
			$env = self::get( $id );
			if ( $env && 'incoming' === $env['direction'] ) { // We decide what peers may do to us.
				$d['scopes'] = implode( ',', self::clean_scopes( $in['scopes'] ) );
			}
		}
		if ( $d ) {
			$wpdb->update( self::t(), $d, array( 'id' => (int) $id ) );
		}
		return self::public_row( self::get( $id ) );
	}

	public static function mark_migrated( $id ) {
		global $wpdb;
		$wpdb->update( self::t(), array( 'last_migration' => current_time( 'mysql', true ) ), array( 'id' => (int) $id ) );
	}
}
