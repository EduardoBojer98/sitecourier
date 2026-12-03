<?php
namespace SiteFerry;

defined( 'ABSPATH' ) || exit;

/** Signed outbound calls to a peer. All traffic goes through call_url(). */
class RemoteClient {

	public static function call( array $env, $op, array $args ) {
		if ( 'outgoing' !== $env['direction'] ) {
			throw new RemoteError( 'This environment cannot be called from here.' );
		}
		$url = Security::peer_url( $env['url'] );
		if ( is_wp_error( $url ) ) {
			throw new RemoteError( $url->get_error_message() );
		}
		return self::call_url( $url, $op, $args, Connections::secret( $env ), get_option( 'siteferry_env_id' ) );
	}

	/**
	 * @param string      $base   validated peer base URL.
	 * @param string|null $key_id our env id (null for the pairing request).
	 */
	public static function call_url( $base, $op, array $args, $secret, $key_id ) {
		$route = 'pair' === $op ? '/siteferry/v1/remote/pair' : '/siteferry/v1/remote/op/' . $op;
		$body  = wp_json_encode( $args );
		$ts    = time();
		$nonce = bin2hex( random_bytes( 16 ) );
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
		// Resolve once, check every address, then pin curl to it so DNS cannot change between check and connect.
		$pin = null;
		if ( ! Security::host_allowed( $host ) ) {
			$ips = Security::public_ips( $host );
			if ( ! $ips ) {
				throw new RemoteError( 'The other site resolves to a private or reserved address.' );
			}
			$scheme = (string) wp_parse_url( $base, PHP_URL_SCHEME );
			$entry  = $host . ':' . ( $port ? $port : ( 'https' === $scheme ? 443 : 80 ) ) . ':' . ( false !== strpos( $ips[0], ':' ) ? '[' . $ips[0] . ']' : $ips[0] );
			$pin    = static function ( $ch ) use ( $entry ) {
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
				'sslverify'   => true,
				'body'        => $body,
				'user-agent'  => 'SiteFerry/' . SITEFERRY_VERSION,
				'headers'     => array(
					'Content-Type'      => 'application/json',
					'X-SiteFerry-Key'   => (string) $key_id,
					'X-SiteFerry-Time'  => (string) $ts,
					'X-SiteFerry-Nonce' => $nonce,
					'X-SiteFerry-Sig'   => Security::signature( $secret, 'POST', $route, $ts, $nonce, $body ),
				),
			)
		);
		remove_filter( 'http_request_host_is_external', $ext, 10 );
		remove_filter( 'http_allowed_safe_ports', $ports, 10 );
		if ( $pin ) {
			remove_action( 'http_api_curl', $pin );
		}

		if ( is_wp_error( $resp ) ) {
			throw new RemoteError( 'Could not reach the other site: ' . $resp->get_error_message(), true );
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$raw  = (string) wp_remote_retrieve_body( $resp );
		$data = json_decode( $raw, true );
		if ( $code >= 300 || ! is_array( $data ) ) {
			$msg = is_array( $data ) && isset( $data['message'] ) ? wp_strip_all_tags( (string) $data['message'] ) : 'HTTP ' . $code;
			$rc  = is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
			if ( $code >= 300 && $code < 400 ) {
				$msg = 'The other site redirected the request (check its address, http vs https, www).';
			} elseif ( 200 === $code ) {
				$msg = 'The other site did not answer like SiteFerry. Is the plugin active there and the REST API reachable?';
			}
			throw new RemoteError( substr( $msg, 0, 300 ), 429 === $code || $code >= 500 || 0 === $code, str_replace( 'siteferry_', '', $rc ) );
		}
		$sig = (string) wp_remote_retrieve_header( $resp, 'x-siteferry-sig' );
		if ( ! hash_equals( hash_hmac( 'sha256', "response\n" . $nonce . "\n" . hash( 'sha256', $raw ), $secret ), $sig ) ) {
			throw new RemoteError( 'The reply from the other site failed signature verification.' );
		}
		return $data;
	}
}
