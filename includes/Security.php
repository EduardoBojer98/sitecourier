<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * Authorization, secret storage, request signing, path and URL validation, rate limits.
 * Every security decision of the plugin goes through this class.
 */
class Security {
	const SIG_WINDOW = 300;

	/* ---------- Authorization ---------- */

	public static function capability() {
		return (string) apply_filters( 'sitecourier_capability', 'manage_options' );
	}

	public static function can() {
		return is_user_logged_in() && current_user_can( self::capability() );
	}

	/* ---------- Randomness and secrets ---------- */

	/** URL-safe random token with $bytes of entropy. */
	public static function token( $bytes = 32 ) {
		return rtrim( strtr( base64_encode( random_bytes( $bytes ) ), '+/', '-_' ), '=' );
	}

	private static function enc_key() {
		$salt = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '' );
		return hash_hmac( 'sha256', 'siteferry-enc-v1|' . get_option( 'sitecourier_site_key' ), $salt, true ); // Label kept from the old name: changing it would make every stored secret unreadable.
	}

	/** AES-256-GCM; output = base64(iv12 . tag16 . ciphertext). */
	public static function encrypt( $plain ) {
		$iv  = random_bytes( 12 );
		$tag = '';
		$ct  = openssl_encrypt( $plain, 'aes-256-gcm', self::enc_key(), OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $ct ) {
			throw new \RuntimeException( 'Encryption failed.' );
		}
		return base64_encode( $iv . $tag . $ct );
	}

	/** @return string|null null when tampered or keys changed. */
	public static function decrypt( $blob ) {
		$raw = base64_decode( (string) $blob, true );
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return null;
		}
		$pt = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::enc_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $pt ? null : $pt;
	}

	/** Keyed hash for values we only need to compare (pairing codes). */
	public static function hash( $value ) {
		return hash_hmac( 'sha256', $value, (string) get_option( 'sitecourier_site_key' ) );
	}

	public static function signature( $secret, $method, $route, $ts, $nonce, $body ) {
		return hash_hmac( 'sha256', strtoupper( $method ) . "\n" . $route . "\n" . $ts . "\n" . $nonce . "\n" . hash( 'sha256', $body ), $secret );
	}

	/* ---------- Rate limiting ---------- */

	/** Fixed-window counter. Returns false when the bucket is over $max. */
	public static function rate_ok( $bucket, $max, $window ) {
		$key = 'sitecourier_rl_' . md5( $bucket . '|' . intdiv( time(), $window ) ); // Fixed window: hits never extend the lockout.
		$n   = (int) get_transient( $key ) + 1;
		set_transient( $key, $n, $window );
		return $n <= $max;
	}

	public static function client_ip() {
		// REMOTE_ADDR only: forwarded headers are spoofable and must not decide rate limits.
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
	}

	/* ---------- Paths ---------- */

	/** File names never read or written through the API, at any depth. */
	const DENY_NAMES = array( 'wp-config.php', '.user.ini', 'php.ini', '.env' );

	/**
	 * Validate a relative path supplied by a peer or user and resolve it under $root.
	 * Rejects absolute paths, traversal, NUL, control chars, symlinks and protected names.
	 *
	 * @param bool $guard false only for paths inside SiteCourier's own storage.
	 * @return string|false absolute path (may not exist yet) or false.
	 */
	public static function safe_path( $root, $rel, $guard = true ) {
		$root_real = realpath( $root );
		if ( ! $root_real || ! is_string( $rel ) || '' === $rel || strlen( $rel ) > 1024 ) {
			return false;
		}
		if ( preg_match( '/[\x00-\x1f\x7f\\\\:]/', $rel ) || '/' === $rel[0] ) {
			return false;
		}
		$parts = explode( '/', $rel );
		foreach ( $parts as $p ) {
			if ( '' === $p || '.' === $p || '..' === $p || strlen( $p ) > 255 ) {
				return false;
			}
		}
		if ( in_array( strtolower( end( $parts ) ), self::DENY_NAMES, true ) ) {
			return false;
		}
		$abs = $root_real;
		foreach ( $parts as $p ) {
			$abs .= DIRECTORY_SEPARATOR . $p;
			if ( is_link( $abs ) ) {
				return false;
			}
		}
		foreach ( $guard ? Storage::protected_dirs() : array() as $deny ) {
			// Case-insensitive: on macOS/Windows "plugins/SiteCourier" is the same directory.
			if ( 0 === strcasecmp( $abs, $deny ) || 0 === stripos( $abs, $deny . DIRECTORY_SEPARATOR ) || 0 === stripos( $deny, $abs . DIRECTORY_SEPARATOR ) ) {
				return false;
			}
		}
		// Defence in depth: the deepest existing ancestor must still resolve inside root.
		$probe = $abs;
		while ( ! file_exists( $probe ) && strlen( $probe ) > strlen( $root_real ) ) {
			$probe = dirname( $probe );
		}
		$real = realpath( $probe );
		if ( ! $real || ( $real !== $root_real && 0 !== strpos( $real, $root_real . DIRECTORY_SEPARATOR ) ) ) {
			return false;
		}
		return $abs;
	}

	/* ---------- URLs / SSRF ---------- */

	/** Hosts the site owner explicitly allowed (wp-config) to be private and/or plain HTTP. */
	public static function allowed_hosts() {
		if ( ! defined( 'SITECOURIER_ALLOWED_HOSTS' ) ) {
			return array();
		}
		return array_filter( array_map( 'strtolower', array_map( 'trim', explode( ',', (string) SITECOURIER_ALLOWED_HOSTS ) ) ) );
	}

	public static function host_allowed( $host ) {
		return in_array( strtolower( (string) $host ), self::allowed_hosts(), true );
	}

	/**
	 * Normalise and validate a peer base URL.
	 *
	 * @return string|\WP_Error base URL without trailing slash.
	 */
	public static function peer_url( $url ) {
		$p = wp_parse_url( trim( (string) $url ) );
		if ( ! $p || empty( $p['host'] ) || empty( $p['scheme'] ) || isset( $p['user'] ) || isset( $p['pass'] ) || isset( $p['query'] ) || isset( $p['fragment'] ) ) {
			return new \WP_Error( 'sitecourier_url', __( 'Enter a full site address like https://example.com.', 'sitecourier' ) );
		}
		$host    = strtolower( $p['host'] );
		$allowed = self::host_allowed( $host );
		if ( 'https' !== $p['scheme'] && ! ( 'http' === $p['scheme'] && $allowed ) ) {
			return new \WP_Error( 'sitecourier_https', __( 'The other site must use HTTPS. For local development hosts, list them in SITECOURIER_ALLOWED_HOSTS in wp-config.php.', 'sitecourier' ) );
		}
		if ( ! preg_match( '/^[a-z0-9.-]+$|^\[[0-9a-f:]+\]$/', $host ) ) {
			return new \WP_Error( 'sitecourier_url', __( 'Invalid host name.', 'sitecourier' ) );
		}
		if ( self::is_metadata_host( $host ) || ( ! $allowed && ! self::public_ips( $host ) ) ) {
			return new \WP_Error( 'sitecourier_ssrf', __( 'This address is private, reserved or does not resolve. For local development hosts, list them in SITECOURIER_ALLOWED_HOSTS in wp-config.php.', 'sitecourier' ) );
		}
		$port = isset( $p['port'] ) ? ':' . (int) $p['port'] : '';
		$path = isset( $p['path'] ) ? rtrim( $p['path'], '/' ) : '';
		if ( preg_match( '#(^|/)\.\.?(/|$)#', $path ) ) {
			return new \WP_Error( 'sitecourier_url', __( 'Invalid path.', 'sitecourier' ) );
		}
		return $p['scheme'] . '://' . $host . $port . $path;
	}

	/**
	 * Every IPv4 and IPv6 address of $host, or null when any is private, reserved, shared (100.64/10) or none resolve.
	 *
	 * @return string[]|null
	 */
	public static function public_ips( $host ) {
		$h = trim( (string) $host, '[]' );
		if ( filter_var( $h, FILTER_VALIDATE_IP ) ) {
			$ips = array( $h );
		} else {
			$ips = (array) gethostbynamel( $h );
			foreach ( (array) @dns_get_record( $h, DNS_AAAA ) as $r ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- dns_get_record warns on any lookup failure and has no non-warning variant; failure means "no AAAA".
				if ( ! empty( $r['ipv6'] ) ) {
					$ips[] = $r['ipv6'];
				}
			}
		}
		$ips = array_values( array_filter( $ips ) );
		foreach ( $ips as $ip ) {
			if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) || preg_match( '/^100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\./', $ip ) || self::is_metadata_host( $ip ) ) {
				return null;
			}
		}
		return $ips ? $ips : null;
	}

	/** Cloud metadata / link-local addresses are never reachable, allow-listed or not. */
	public static function is_metadata_host( $host ) {
		$ips = filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) ? array( trim( $host, '[]' ) ) : (array) gethostbynamel( $host );
		foreach ( $ips as $ip ) {
			if ( 0 === strpos( $ip, '169.254.' ) || 0 === stripos( $ip, 'fe80:' ) || 0 === stripos( $ip, 'fd00:ec2::254' ) || '100.100.100.200' === $ip ) {
				return true;
			}
		}
		return false;
	}

	/* ---------- Identifiers ---------- */

	public static function is_identifier( $name ) {
		return is_string( $name ) && (bool) preg_match( '/^[A-Za-z0-9_$]{1,64}$/D', $name );
	}

	public static function is_uuid( $v ) {
		return is_string( $v ) && (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $v );
	}

	public static function is_job_key( $v ) {
		return is_string( $v ) && (bool) preg_match( '/^[a-z0-9]{6}$/D', $v );
	}
}
