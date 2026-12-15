<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * Signed outbound calls to a peer, all through WordPress's HTTP API (single calls: wp_safe_remote_post; parallel
 * calls: core's bundled Requests library). Public peers are pinned to the address that passed the SSRF check, so DNS
 * cannot change between check and connect: WordPress's own cURL handle gets CURLOPT_RESOLVE through the
 * http_api_curl hook (Requests hook curl.before_multi_add for parallel calls). The fsockopen transport cannot keep
 * the TLS name check while connecting to a fixed IP, so a pinned request on a server without cURL is refused (fail closed).
 */
class RemoteClient {
	const PARALLEL  = 4;
	const MAX_BYTES = 16777216; // 16 MB per reply.

	public static function call( array $env, $op, array $args ) {
		return self::call_url( self::base( $env ), $op, $args, Connections::secret( $env ), get_option( 'sitecourier_env_id' ), ! empty( $env['gzip'] ) );
	}

	private static function base( array $env ) {
		if ( 'outgoing' !== $env['direction'] ) {
			throw new RemoteError( 'This environment cannot be called from here.' );
		}
		$url = Security::peer_url( $env['url'] );
		if ( is_wp_error( $url ) ) {
			throw new RemoteError( esc_html( $url->get_error_message() ) );
		}
		return $url;
	}

	/** Route, body and signed headers for one call. */
	private static function build( $op, array $args, $secret, $key_id, $gzip ) {
		$route = 'pair' === $op ? '/sitecourier/v1/remote/pair' : '/sitecourier/v1/remote/op/' . $op;
		$body  = wp_json_encode( $args );
		$type  = 'application/json';
		$extra = array();
		if ( $gzip && strlen( $body ) > 2048 ) {
			$body  = gzencode( $body, 3 );
			$type  = 'application/octet-stream'; // Not Content-Encoding: proxies and servers must pass these bytes through untouched.
			$extra = array( 'X-SiteCourier-Gzip' => '1' );
		}
		$ts    = time();
		$nonce = bin2hex( random_bytes( 16 ) );
		return array(
			$route,
			$body,
			$nonce,
			array(
				'Content-Type'        => $type,
				'X-SiteCourier-Key'   => (string) $key_id,
				'X-SiteCourier-Time'  => (string) $ts,
				'X-SiteCourier-Nonce' => $nonce,
				'X-SiteCourier-Sig'   => Security::signature( $secret, 'POST', $route, $ts, $nonce, $body ),
			) + $extra,
		);
	}

	/**
	 * Resolve once and check every address.
	 *
	 * @param string $base validated peer base URL.
	 * @return string|null CURLOPT_RESOLVE entry "host:port:ip", or null for hosts allow-listed in wp-config (not pinned).
	 * @throws RemoteError When the host resolves to a private, reserved or metadata address.
	 */
	public static function pin_entry( $base ) {
		$host = wp_parse_url( $base, PHP_URL_HOST );
		if ( Security::host_allowed( $host ) ) {
			return null;
		}
		$ips = Security::public_ips( $host );
		if ( ! $ips ) {
			throw new RemoteError( esc_html__( 'The other site resolves to a private or reserved address.', 'sitecourier' ) );
		}
		$port = (int) wp_parse_url( $base, PHP_URL_PORT );
		$port = $port ? $port : ( 'https' === wp_parse_url( $base, PHP_URL_SCHEME ) ? 443 : 80 );
		return $host . ':' . $port . ':' . ( false !== strpos( $ips[0], ':' ) ? '[' . $ips[0] . ']' : $ips[0] );
	}

	/** Message for a pinned request that could not use cURL. */
	public static function no_curl_message() {
		return __( 'This server\'s PHP has no cURL extension. SiteCourier needs it to connect securely (pinned to the checked IP address) to sites outside SITECOURIER_ALLOWED_HOSTS. Ask your host to enable PHP cURL.', 'sitecourier' );
	}

	/**
	 * Run $fn (which makes exactly one WordPress HTTP API request to $base) with the DNS pin in place.
	 * The hooks are added for this request only and always removed. Returns $fn's result.
	 *
	 * @param string   $base  validated peer base URL.
	 * @param callable $fn    makes the request.
	 * @param bool     $used  set to true when the pin was applied to a cURL handle.
	 * @return mixed
	 */
	public static function with_pin( $base, callable $fn, &$used = null ) {
		$entry = self::pin_entry( $base );
		$used  = false;
		if ( ! $entry ) {
			return $fn();
		}
		$host   = strtolower( (string) wp_parse_url( $base, PHP_URL_HOST ) );
		$pin    = static function ( $handle, $r, $url ) use ( $entry, $host, &$used ) {
			if ( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === $host ) {
				curl_setopt( $handle, CURLOPT_RESOLVE, array( $entry ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- sets the DNS pin on WordPress's own cURL handle in http_api_curl, the hook WordPress provides for this; no request is made with cURL directly.
				$used = true;
			}
		};
		$refuse = static function () {
			throw new \WpOrg\Requests\Exception( esc_html( self::no_curl_message() ), 'sitecourier_no_curl' ); // WP_Http turns this into a WP_Error before anything is sent.
		};
		// A proxy (WP_PROXY_*) would resolve the host itself and make the pin useless: pinned peer calls connect
		// directly, as they always did before 0.3.2. Only this peer's host is affected.
		$direct = static function ( $through, $uri ) use ( $host ) {
			return strtolower( (string) wp_parse_url( $uri, PHP_URL_HOST ) ) === $host ? false : $through;
		};
		add_action( 'http_api_curl', $pin, 10, 3 );
		add_action( 'requests-fsockopen.before_request', $refuse );
		add_filter( 'pre_http_send_through_proxy', $direct, 10, 2 );
		try {
			return $fn();
		} finally {
			remove_action( 'http_api_curl', $pin, 10 );
			remove_action( 'requests-fsockopen.before_request', $refuse );
			remove_filter( 'pre_http_send_through_proxy', $direct, 10 );
		}
	}

	/**
	 * Narrow, per-request exceptions to WordPress's SSRF guard, only for hosts listed in wp-config. Returns a function
	 * that removes them again.
	 *
	 * @param string $base validated peer base URL.
	 * @return callable
	 */
	private static function allow_listed( $base ) {
		$host  = wp_parse_url( $base, PHP_URL_HOST );
		$port  = (int) wp_parse_url( $base, PHP_URL_PORT );
		$ext   = static function ( $external, $h ) use ( $host ) {
			return $external || ( Security::host_allowed( $h ) && $h === $host );
		};
		$ports = static function ( $allowed, $h ) use ( $host, $port ) {
			if ( $port && $h === $host && Security::host_allowed( $h ) ) {
				$allowed[] = $port;
			}
			return $allowed;
		};
		add_filter( 'http_request_host_is_external', $ext, 10, 2 );
		add_filter( 'http_allowed_safe_ports', $ports, 10, 2 );
		return static function () use ( $ext, $ports ) {
			remove_filter( 'http_request_host_is_external', $ext, 10 );
			remove_filter( 'http_allowed_safe_ports', $ports, 10 );
		};
	}

	/**
	 * One signed call.
	 *
	 * @param string      $base   validated peer base URL.
	 * @param string      $op     operation.
	 * @param array       $args   arguments.
	 * @param string      $secret shared secret.
	 * @param string|null $key_id our env id (null for the pairing request).
	 * @param bool        $gzip   peer accepts gzip bodies.
	 * @return array
	 * @throws RemoteError On transport, HTTP or signature errors.
	 */
	public static function call_url( $base, $op, array $args, $secret, $key_id, $gzip = false ) {
		list( $route, $body, $nonce, $headers ) = self::build( $op, $args, $secret, $key_id, $gzip );
		$undo                                   = self::allow_listed( $base );
		try {
			$pinned = false;
			$resp   = self::with_pin(
				$base,
				static function () use ( $base, $route, $body, $headers ) {
					return wp_safe_remote_post(
						$base . '/?rest_route=' . rawurlencode( $route ),
						array(
							'timeout'             => 60,
							'redirection'         => 0,
							'limit_response_size' => self::MAX_BYTES,
							'sslverify'           => true,
							'body'                => $body,
							'user-agent'          => 'SiteCourier/' . SITECOURIER_VERSION,
							'headers'             => $headers,
						)
					);
				},
				$pinned
			);
		} finally {
			$undo();
		}
		if ( is_wp_error( $resp ) ) {
			throw new RemoteError( 'Could not reach the other site: ' . esc_html( $resp->get_error_message() ), true );
		}
		if ( ! $pinned && self::pin_entry( $base ) ) { // A transport other than cURL or fsockopen answered: the pin was not applied.
			throw new RemoteError( esc_html( self::no_curl_message() ) );
		}
		return self::parse( (int) wp_remote_retrieve_response_code( $resp ), (string) wp_remote_retrieve_body( $resp ), (string) wp_remote_retrieve_header( $resp, 'x-sitecourier-sig' ), $nonce, $secret );
	}

	/**
	 * Can this peer be called in parallel? Needs Requests' cURL transport and no proxy (behind a proxy the proxy
	 * resolves the host, and WP_Http knows how to talk to it).
	 *
	 * @param string $url request URL.
	 * @return bool
	 */
	private static function can_parallel( $url ) {
		$proxy = new \WP_HTTP_Proxy();
		return class_exists( '\WpOrg\Requests\Transport\Curl' ) && \WpOrg\Requests\Transport\Curl::test( array( 'ssl' => 0 === strpos( $url, 'https:' ) ) ) && ! ( $proxy->is_enabled() && $proxy->send_through_proxy( $url ) );
	}

	/**
	 * Run the same operation for each argument set, up to PARALLEL at a time, through core's Requests library with the
	 * same URL check, signing, TLS verification, redirect, size and timeout rules as call_url(), and the same DNS pin.
	 * Results keep the input order. Throws the first error after every request has finished, so a retry repeats the
	 * whole (idempotent) group. Falls back to sequential calls when parallel is not possible.
	 *
	 * @param array  $env  outgoing environment.
	 * @param string $op   operation.
	 * @param array  $list argument sets.
	 * @return array
	 * @throws RemoteError On any failed request.
	 */
	public static function call_many( array $env, $op, array $list ) {
		$list = array_values( $list );
		$base = self::base( $env );
		$url  = $base . '/?rest_route=' . rawurlencode( 'pair' === $op ? '/sitecourier/v1/remote/pair' : '/sitecourier/v1/remote/op/' . $op );
		if ( count( $list ) < 2 || ! self::can_parallel( $url ) ) {
			$out = array();
			foreach ( $list as $args ) {
				$out[] = self::call( $env, $op, $args );
			}
			return $out;
		}
		$secret = Connections::secret( $env );
		$key_id = get_option( 'sitecourier_env_id' );
		$entry  = self::pin_entry( $base );
		$undo   = self::allow_listed( $base );
		$valid  = wp_http_validate_url( $url ); // Same host and port rules as wp_safe_remote_post().
		$undo();
		if ( ! $valid ) {
			throw new RemoteError( esc_html__( 'This address is not allowed (private address or port).', 'sitecourier' ) );
		}
		$out = array();
		$err = null;
		foreach ( array_chunk( $list, self::PARALLEL, true ) as $group ) {
			$pinned = 0;
			$hooks  = new \WpOrg\Requests\Hooks();
			$hooks->register(
				'curl.before_multi_add',
				static function ( $handle ) use ( $entry, &$pinned ) {
					if ( $entry ) {
						curl_setopt( $handle, CURLOPT_RESOLVE, array( $entry ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- sets the DNS pin on the Requests library's own cURL handle through its curl.before_multi_add hook; no request is made with cURL directly.
					}
					++$pinned;
				}
			);
			$req    = array();
			$nonces = array();
			foreach ( $group as $i => $args ) {
				list( , $body, $nonce, $headers ) = self::build( $op, $args, $secret, $key_id, ! empty( $env['gzip'] ) );
				$nonces[ $i ]                     = $nonce;
				$req[ $i ]                        = array(
					'url'     => $url,
					'type'    => \WpOrg\Requests\Requests::POST,
					'headers' => $headers,
					'data'    => $body,
				);
			}
			$responses = \WpOrg\Requests\Requests::request_multiple(
				$req,
				array(
					'transport'        => \WpOrg\Requests\Transport\Curl::class, // Never a silent fallback to an unpinned transport.
					'hooks'            => $hooks,
					'timeout'          => 60,
					'connect_timeout'  => 10,
					'useragent'        => 'SiteCourier/' . SITECOURIER_VERSION,
					'follow_redirects' => false,
					'redirects'        => 0,
					'verify'           => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
					'verifyname'       => true,
					'max_bytes'        => self::MAX_BYTES,
				)
			);
			foreach ( $group as $i => $unused ) {
				$r = $responses[ $i ] ?? null;
				try {
					if ( $pinned < count( $group ) ) {
						throw new RemoteError( esc_html( self::no_curl_message() ) );
					}
					if ( ! $r instanceof \WpOrg\Requests\Response ) {
						throw new RemoteError( 'Could not reach the other site: ' . esc_html( $r instanceof \Exception ? $r->getMessage() : 'no response' ), true );
					}
					$out[ $i ] = self::parse( (int) $r->status_code, (string) $r->body, (string) ( $r->headers['x-sitecourier-sig'] ?? '' ), $nonces[ $i ], $secret );
				} catch ( RemoteError $e ) {
					$err = $err ? $err : $e;
				}
			}
			if ( $err ) {
				throw $err;
			}
		}
		ksort( $out );
		return $out;
	}

	private static function parse( $code, $raw, $sig, $nonce, $secret ) {
		$data = json_decode( $raw, true );
		if ( $code >= 300 || ! is_array( $data ) ) {
			$msg = is_array( $data ) && isset( $data['message'] ) ? wp_strip_all_tags( (string) $data['message'] ) : 'HTTP ' . $code;
			$rc  = is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
			if ( $code >= 300 && $code < 400 ) {
				$msg = 'The other site redirected the request (check its address, http vs https, www).';
			} elseif ( 200 === $code ) {
				$msg = 'The other site did not answer like SiteCourier. Is the plugin active there and the REST API reachable?';
			}
			throw new RemoteError( esc_html( substr( $msg, 0, 300 ) ), (bool) ( 429 === $code || $code >= 500 || 0 === $code ), sanitize_key( str_replace( 'sitecourier_', '', $rc ) ) );
		}
		if ( ! hash_equals( hash_hmac( 'sha256', "response\n" . $nonce . "\n" . hash( 'sha256', $raw ), $secret ), $sig ) ) {
			throw new RemoteError( 'The reply from the other site failed signature verification.' );
		}
		return $data;
	}
}
