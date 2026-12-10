<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/** Signed outbound calls to a peer. Single calls go through wp_safe_remote_post, parallel ones through curl_multi with the same checks. */
class RemoteClient {
	const PARALLEL = 4;

	public static function call( array $env, $op, array $args ) {
		return self::call_url( self::base( $env ), $op, $args, Connections::secret( $env ), get_option( 'sitecourier_env_id' ), ! empty( $env['gzip'] ) );
	}

	private static function base( array $env ) {
		if ( 'outgoing' !== $env['direction'] ) {
			throw new RemoteError( 'This environment cannot be called from here.' );
		}
		$url = Security::peer_url( $env['url'] );
		if ( is_wp_error( $url ) ) {
			throw new RemoteError( $url->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message goes to REST JSON or WP-CLI text; the admin UI renders it as text, so escaping here would corrupt output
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
				'Content-Type'      => $type,
				'X-SiteCourier-Key'   => (string) $key_id,
				'X-SiteCourier-Time'  => (string) $ts,
				'X-SiteCourier-Nonce' => $nonce,
				'X-SiteCourier-Sig'   => Security::signature( $secret, 'POST', $route, $ts, $nonce, $body ),
			) + $extra,
		);
	}

	/** Resolve once and check every address; returns a CURLOPT_RESOLVE entry, or null for allow-listed hosts. */
	private static function pin_entry( $base ) {
		$host = wp_parse_url( $base, PHP_URL_HOST );
		if ( Security::host_allowed( $host ) ) {
			return null;
		}
		$ips = Security::public_ips( $host );
		if ( ! $ips ) {
			throw new RemoteError( 'The other site resolves to a private or reserved address.' );
		}
		$port = (int) wp_parse_url( $base, PHP_URL_PORT );
		$port = $port ? $port : ( 'https' === wp_parse_url( $base, PHP_URL_SCHEME ) ? 443 : 80 );
		return $host . ':' . $port . ':' . ( false !== strpos( $ips[0], ':' ) ? '[' . $ips[0] . ']' : $ips[0] );
	}

	/**
	 * @param string      $base   validated peer base URL.
	 * @param string|null $key_id our env id (null for the pairing request).
	 */
	public static function call_url( $base, $op, array $args, $secret, $key_id, $gzip = false ) {
		list( $route, $body, $nonce, $headers ) = self::build( $op, $args, $secret, $key_id, $gzip );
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
		// Pin curl to the checked address so DNS cannot change between check and connect.
		$entry = self::pin_entry( $base );
		$pin   = null;
		if ( $entry ) {
			$pin = static function ( $ch ) use ( $entry ) {
				curl_setopt( $ch, CURLOPT_RESOLVE, array( $entry ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			};
			add_action( 'http_api_curl', $pin );
		}
		// Narrow, per-request exceptions to WordPress's SSRF guard, only for hosts listed in wp-config.
		add_filter( 'http_request_host_is_external', $ext, 10, 2 );
		add_filter( 'http_allowed_safe_ports', $ports, 10, 2 );
		$resp = wp_safe_remote_post(
			$base . '/?rest_route=' . rawurlencode( $route ),
			array(
				'timeout'             => 60,
				'redirection'         => 0,
				'limit_response_size' => 16 * MB_IN_BYTES,
				'sslverify'           => true,
				'body'                => $body,
				'user-agent'          => 'SiteCourier/' . SITECOURIER_VERSION,
				'headers'             => $headers,
			)
		);
		remove_filter( 'http_request_host_is_external', $ext, 10 );
		remove_filter( 'http_allowed_safe_ports', $ports, 10 );
		if ( $pin ) {
			remove_action( 'http_api_curl', $pin );
		}
		if ( is_wp_error( $resp ) ) {
			throw new RemoteError( 'Could not reach the other site: ' . $resp->get_error_message(), true ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message goes to REST JSON or WP-CLI text; the admin UI renders it as text, so escaping here would corrupt output
		}
		return self::parse( (int) wp_remote_retrieve_response_code( $resp ), (string) wp_remote_retrieve_body( $resp ), (string) wp_remote_retrieve_header( $resp, 'x-sitecourier-sig' ), $nonce, $secret );
	}

	/**
	 * Run the same operation for each argument set, up to PARALLEL at a time. Results keep the input order.
	 * Throws the first error after every request has finished, so a retry repeats the whole (idempotent) group.
	 */
	public static function call_many( array $env, $op, array $list ) {
		$list = array_values( $list );
		if ( count( $list ) < 2 || ! function_exists( 'curl_multi_init' ) ) {
			$out = array();
			foreach ( $list as $args ) {
				$out[] = self::call( $env, $op, $args );
			}
			return $out;
		}
		$base   = self::base( $env );
		$secret = Connections::secret( $env );
		$key_id = get_option( 'sitecourier_env_id' );
		$entry  = self::pin_entry( $base );
		$port   = (int) wp_parse_url( $base, PHP_URL_PORT );
		if ( $entry && $port && ! in_array( $port, array( 80, 443, 8080 ), true ) ) {
			throw new RemoteError( 'The other site uses a port that is not allowed.' ); // Same rule as wp_safe_remote_post.
		}
		$out = array();
		$err = null;
		foreach ( array_chunk( $list, self::PARALLEL, true ) as $group ) {
			$mh  = curl_multi_init(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_init -- WordPress HTTP API cannot pin the resolved IP (SSRF/DNS-rebinding guard), run parallel requests or resume uploads
			$req = array();
			foreach ( $group as $i => $args ) {
				list( $route, $body, $nonce, $headers ) = self::build( $op, $args, $secret, $key_id, ! empty( $env['gzip'] ) );
				$ch  = curl_init( $base . '/?rest_route=' . rawurlencode( $route ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- WordPress HTTP API cannot pin the resolved IP (SSRF/DNS-rebinding guard), run parallel requests or resume uploads
				$sig = '';
				$hdr = array();
				foreach ( $headers as $k => $v ) {
					$hdr[] = "$k: $v";
				}
				curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- WordPress HTTP API cannot pin the resolved IP (SSRF/DNS-rebinding guard), run parallel requests or resume uploads
					$ch,
					array(
						CURLOPT_POST           => true,
						CURLOPT_POSTFIELDS     => $body,
						CURLOPT_HTTPHEADER     => array_merge( $hdr, array( 'Expect:' ) ),
						CURLOPT_RETURNTRANSFER => true,
						CURLOPT_FOLLOWLOCATION => false,
						CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
						CURLOPT_CONNECTTIMEOUT => 10,
						CURLOPT_TIMEOUT        => 60,
						CURLOPT_SSL_VERIFYPEER => true,
						CURLOPT_SSL_VERIFYHOST => 2,
						CURLOPT_CAINFO         => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
						CURLOPT_ENCODING       => '', // Accept gzip; curl decodes before we verify the signature.
						CURLOPT_MAXFILESIZE    => 16 * MB_IN_BYTES,
						CURLOPT_USERAGENT      => 'SiteCourier/' . SITECOURIER_VERSION,
						CURLOPT_HEADERFUNCTION => static function ( $c, $line ) use ( &$sig ) {
							if ( 0 === stripos( $line, 'x-sitecourier-sig:' ) ) {
								$sig = trim( substr( $line, strlen( 'x-sitecourier-sig:' ) ) );
							}
							return strlen( $line );
						},
					)
				);
				if ( $entry ) {
					curl_setopt( $ch, CURLOPT_RESOLVE, array( $entry ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- WordPress HTTP API cannot pin the resolved IP (SSRF/DNS-rebinding guard), run parallel requests or resume uploads
				}
				curl_multi_add_handle( $mh, $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_add_handle -- WordPress HTTP API cannot pin the resolved IP (SSRF/DNS-rebinding guard), run parallel requests or resume uploads
				$req[ $i ] = array( $ch, $nonce, &$sig );
				unset( $sig );
			}
			do {
				$status = curl_multi_exec( $mh, $running ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_exec -- WordPress HTTP API cannot pin the resolved IP (SSRF/DNS-rebinding guard), run parallel requests or resume uploads
				if ( $running ) {
					curl_multi_select( $mh, 1.0 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_select -- WordPress HTTP API cannot pin the resolved IP (SSRF/DNS-rebinding guard), run parallel requests or resume uploads
				}
			} while ( $running && CURLM_OK === $status );
			foreach ( $req as $i => $r ) {
				list( $ch, $nonce ) = $r;
				try {
					if ( curl_errno( $ch ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno -- WordPress HTTP API cannot pin the resolved IP (SSRF/DNS-rebinding guard), run parallel requests or resume uploads
						throw new RemoteError( 'Could not reach the other site: ' . curl_error( $ch ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- WordPress HTTP API cannot pin the resolved IP (SSRF/DNS-rebinding guard), run parallel requests or resume uploads
					}
					$out[ $i ] = self::parse( (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ), (string) curl_multi_getcontent( $ch ), (string) $r[2], $nonce, $secret ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo, WordPress.WP.AlternativeFunctions.curl_curl_multi_getcontent -- WordPress HTTP API cannot pin the resolved IP (SSRF/DNS-rebinding guard), run parallel requests or resume uploads
				} catch ( RemoteError $e ) {
					$err = $err ? $err : $e;
				}
				curl_multi_remove_handle( $mh, $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_remove_handle -- WordPress HTTP API cannot pin the resolved IP (SSRF/DNS-rebinding guard), run parallel requests or resume uploads
				curl_close( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_close -- WordPress HTTP API cannot pin the resolved IP (SSRF/DNS-rebinding guard), run parallel requests or resume uploads
			}
			curl_multi_close( $mh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_multi_close -- WordPress HTTP API cannot pin the resolved IP (SSRF/DNS-rebinding guard), run parallel requests or resume uploads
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
			throw new RemoteError( substr( $msg, 0, 300 ), 429 === $code || $code >= 500 || 0 === $code, str_replace( 'sitecourier_', '', $rc ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message goes to REST JSON or WP-CLI text; the admin UI renders it as text, so escaping here would corrupt output
		}
		if ( ! hash_equals( hash_hmac( 'sha256', "response\n" . $nonce . "\n" . hash( 'sha256', $raw ), $secret ), $sig ) ) {
			throw new RemoteError( 'The reply from the other site failed signature verification.' );
		}
		return $data;
	}
}
