<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * Inbound site-to-site API. Authenticated only by HMAC signatures (never cookies or WP users).
 *   POST /sitecourier/v1/remote/pair        one-time code (public, validated in Connections::accept_pair)
 *   POST /sitecourier/v1/remote/op/<op>     signed, scoped operations from Ops
 */
class RemoteApi {
	const MAX_BODY = 8388608;

	/** @var array|null environment row of the verified caller for this request. */
	private static $env;
	/** @var string|null secret + nonce to sign our response with. */
	private static $reply;

	public static function register() {
		register_rest_route(
			'sitecourier/v1',
			'/remote/pair',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'pair' ),
				'permission_callback' => '__return_true', // Public by design: authenticated by the one-time code.
			)
		);
		register_rest_route(
			'sitecourier/v1',
			'/remote/op/(?P<op>[a-z_]{2,30})',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'op' ),
				'permission_callback' => array( __CLASS__, 'verify' ),
			)
		);
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'serve' ), 10, 4 );
	}

	private static function err( $code, $msg, $status ) {
		return new \WP_Error( 'sitecourier_' . $code, $msg, array( 'status' => $status ) );
	}

	public static function pair( \WP_REST_Request $r ) {
		if ( strlen( $r->get_body() ) > 4096 ) {
			return self::err( 'too_large', 'Request too large.', 413 );
		}
		$b   = json_decode( $r->get_body(), true );
		$res = Connections::accept_pair( is_array( $b ) ? $b : array(), Security::client_ip() );
		if ( ! is_wp_error( $res ) ) {
			self::$reply = array( (string) $b['secret'], (string) $r->get_header( 'x-sitecourier-nonce' ) );
		}
		return $res;
	}

	/** permission_callback for every signed route. */
	public static function verify( \WP_REST_Request $r ) {
		self::$env = null;
		$key       = (string) $r->get_header( 'x-sitecourier-key' );
		$ts        = (int) $r->get_header( 'x-sitecourier-time' );
		$nonce     = (string) $r->get_header( 'x-sitecourier-nonce' );
		$sig       = (string) $r->get_header( 'x-sitecourier-sig' );
		$denied    = self::err( 'auth', 'Request not authorized.', 401 );
		if ( ! Security::is_uuid( $key ) || ! preg_match( '/^[a-f0-9]{32}$/', $nonce ) || ! preg_match( '/^[a-f0-9]{64}$/', $sig ) ) {
			return $denied;
		}
		if ( strlen( $r->get_body() ) > self::MAX_BODY ) {
			return self::err( 'too_large', 'Request too large.', 413 );
		}
		if ( ! Security::rate_ok( 'key:' . $key, 3000, 60 ) ) {
			return self::err( 'rate', 'Too many requests.', 429 );
		}
		$env = Connections::find( $key, 'incoming' );
		if ( ! $env ) {
			return $denied;
		}
		$secret = Security::decrypt( $env['secret_enc'] );
		if ( null === $secret || ! hash_equals( Security::signature( $secret, $r->get_method(), $r->get_route(), $ts, $nonce, $r->get_body() ), $sig ) ) {
			return $denied;
		}
		if ( abs( time() - $ts ) > Security::SIG_WINDOW ) {
			return self::err( 'clock', 'Request expired. Check that both servers have the correct time.', 401 );
		}
		if ( 'pending' === $env['status'] ) {
			return self::err( 'pending', 'This connection is waiting for approval on the other site.', 403 );
		}
		if ( 'active' !== $env['status'] ) {
			return self::err( 'revoked', 'This connection was revoked.', 401 );
		}
		global $wpdb;
		$fresh = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (key_id, nonce, expires) VALUES (%s, %s, %d)', Schema::table( 'nonces' ), $key, $nonce, time() + 2 * Security::SIG_WINDOW ) );
		if ( 1 !== $fresh ) {
			return self::err( 'replay', 'Duplicate request rejected.', 401 );
		}
		$op    = (string) $r->get_param( 'op' );
		$scope = Ops::SCOPES[ $op ] ?? null;
		if ( null === $scope ) {
			return self::err( 'unknown', 'Unknown operation.', 404 );
		}
		if ( '' !== $scope && ! in_array( $scope, explode( ',', $env['scopes'] ), true ) ) {
			return self::err( 'scope', 'This connection is not allowed to do that (missing permission: ' . $scope . ').', 403 );
		}
		self::$env   = $env;
		self::$reply = array( $secret, $nonce );
		if ( strtotime( (string) $env['last_seen'] . ' UTC' ) < time() - 60 ) {
			$wpdb->update( Schema::table( 'environments' ), array( 'last_seen' => current_time( 'mysql', true ) ), array( 'id' => $env['id'] ) );
		}
		return true;
	}

	public static function op( \WP_REST_Request $r ) {
		if ( ! self::$env ) { // Belt and braces: never run without a verified caller.
			return self::err( 'auth', 'Request not authorized.', 401 );
		}
		$raw = $r->get_body();
		if ( '1' === $r->get_header( 'x-sitecourier-gzip' ) ) { // Compressed by a peer that saw our 'gzip' feature; signature covered the wire bytes.
			$raw = function_exists( 'gzdecode' ) ? @gzdecode( $raw, 64 * MB_IN_BYTES ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- malformed gzip from a peer raises E_WARNING; the false return is handled right below.
			if ( false === $raw ) {
				return self::err( 'invalid', 'Could not decompress the request.', 400 );
			}
		}
		$args = json_decode( $raw, true );
		try {
			wp_raise_memory_limit( 'admin' );
			return Ops::run( (string) $r->get_param( 'op' ), is_array( $args ) ? $args : array(), self::$env );
		} catch ( \InvalidArgumentException $e ) {
			return self::err( 'invalid', wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ), 400 );
		} catch ( \RuntimeException $e ) {
			return self::err( 'failed', wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ), 500 );
		} catch ( \Throwable $e ) {
			Log::add( 'error', 'remote_op_error', 'Internal error in remote operation ' . sanitize_key( $r->get_param( 'op' ) ) . '.' );
			return self::err( 'internal', 'Internal error on the other site.', 500 );
		}
	}

	/** Emit our own JSON body so the response signature covers the exact bytes sent. */
	public static function serve( $served, $result, $request, $server ) {
		if ( $served || ! self::$reply || 0 !== strpos( (string) $request->get_route(), '/sitecourier/v1/remote/' ) ) {
			return $served;
		}
		$body                   = wp_json_encode( $server->response_to_data( $result, false ) );
		list( $secret, $nonce ) = self::$reply;
		self::$reply            = null;
		$server->send_header( 'X-SiteCourier-Sig', hash_hmac( 'sha256', "response\n" . $nonce . "\n" . hash( 'sha256', $body ), $secret ) );
		$accept = (string) $request->get_header( 'accept_encoding' );
		if ( strlen( $body ) > 2048 && false !== stripos( $accept, 'gzip' ) && function_exists( 'gzencode' ) && ! ini_get( 'zlib.output_compression' ) && ! headers_sent() ) {
			$server->send_header( 'Content-Encoding', 'gzip' ); // The signature covers the uncompressed body the client sees after decoding.
			$server->send_header( 'Vary', 'Accept-Encoding' );
			$body = gzencode( $body, 3 );
		}
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput -- the signed JSON body must reach the peer byte for byte (the signature covers it), so it cannot be re-encoded or escaped; this is how WP_REST_Server itself serves JSON.
		return true;
	}

	/** Daily: forget expired nonces. */
	public static function purge_nonces() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires < %d', Schema::table( 'nonces' ), time() ) );
	}
}
