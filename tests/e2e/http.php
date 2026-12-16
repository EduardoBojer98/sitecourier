<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// Outbound peer calls go through the WordPress HTTP API, stay DNS-pinned, and fail closed without cURL.
// Needs internet (a public host to pin). Run: wp eval-file .../tests/e2e/http.php
use SiteCourier\RemoteClient;
use SiteCourier\RemoteError;
use SiteCourier\Security;

$GLOBALS['sc_pass'] = 0;
$GLOBALS['sc_fail'] = 0;
function sc_ok( $label, $ok, $detail = '' ) {
	$GLOBALS[ $ok ? 'sc_pass' : 'sc_fail' ]++;
	echo ( $ok ? 'PASS' : 'FAIL' ) . "  $label" . ( $ok || '' === $detail ? '' : "  -- $detail" ) . "\n";
}
function sc_hooks() {
	return array( has_action( 'http_api_curl' ) ? count( $GLOBALS['wp_filter']['http_api_curl']->callbacks, COUNT_RECURSIVE ) : 0, has_action( 'requests-fsockopen.before_request' ) ? 1 : 0, has_filter( 'http_request_host_is_external' ) ? count( $GLOBALS['wp_filter']['http_request_host_is_external']->callbacks, COUNT_RECURSIVE ) : 0 );
}

$host  = 'example.com';
$base  = 'https://' . $host;
$ips   = Security::public_ips( $host );
$entry = RemoteClient::pin_entry( $base );
sc_ok( 'pin entry is host:443:checked-ip', is_string( $entry ) && in_array( substr( $entry, strlen( $host ) + 5 ), $ips, true ), (string) $entry );
sc_ok( 'allow-listed peer is not pinned', null === RemoteClient::pin_entry( 'https://siteb.localtest.me' ) );
foreach ( array( 'http://127.0.0.1', 'http://10.0.0.1', 'http://169.254.169.254', 'http://[::1]', 'http://localhost' ) as $bad ) {
	try {
		RemoteClient::pin_entry( $bad );
		sc_ok( "refuses private/reserved $bad", false, 'accepted' );
	} catch ( RemoteError $e ) {
		sc_ok( "refuses private/reserved $bad", true );
	}
}

// 1. cURL: the pin reaches WordPress's own handle and the connection goes to the checked IP.
$before = sc_hooks();
$ip     = '';
$seen   = static function ( $headers, $info ) use ( &$ip ) {
	$ip = $info['primary_ip'] ?? '';
};
add_action( 'requests-curl.after_request', $seen, 10, 2 );
$used = false;
$r    = RemoteClient::with_pin(
	$base,
	static function () use ( $base ) {
		return wp_safe_remote_get( $base . '/', array( 'redirection' => 0, 'timeout' => 20 ) );
	},
	$used
);
remove_action( 'requests-curl.after_request', $seen, 10 );
sc_ok( 'cURL request answered', ! is_wp_error( $r ), is_wp_error( $r ) ? $r->get_error_message() : '' );
sc_ok( 'pin applied to the cURL handle', true === $used );
sc_ok( 'connected to a checked public IP', in_array( $ip, $ips, true ), "ip=$ip checked=" . implode( ',', $ips ) ); // with_pin() resolves again; round-robin DNS may pick another checked address.
sc_ok( 'pin hooks removed afterwards', sc_hooks() === $before, wp_json_encode( array( $before, sc_hooks() ) ) );

// 2. A pin to an address the host does not have is honoured (proves CURLOPT_RESOLVE wins over DNS).
$wrong = static function ( $handle, $r, $url ) {
	curl_setopt( $handle, CURLOPT_RESOLVE, array( 'example.com:443:127.0.0.1' ) ); // Same option as the real pin, pointing nowhere useful.
};
add_action( 'http_api_curl', $wrong, 10, 3 );
$r = wp_remote_get( $base . '/', array( 'timeout' => 5, 'redirection' => 0 ) );
remove_action( 'http_api_curl', $wrong, 10 );
sc_ok( 'CURLOPT_RESOLVE overrides DNS', is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ), 'reached the real host' );

// 3. Without cURL (fsockopen): refused before any socket is opened. Simulate a PHP without cURL by filling
// Requests' (public) transport cache with Fsockopen, as Requests itself would when cURL is missing.
$saved = \WpOrg\Requests\Requests::$transport;
foreach ( array( true, false ) as $ssl ) {
	\WpOrg\Requests\Requests::$transport[ serialize( array( 'ssl' => $ssl ) ) ] = \WpOrg\Requests\Transport\Fsockopen::class;
}
$sockets = 0;
$count   = static function () use ( &$sockets ) {
	++$sockets;
};
add_action( 'requests-fsockopen.remote_socket', $count );
$used = null;
$r    = RemoteClient::with_pin(
	$base,
	static function () use ( $base ) {
		return wp_safe_remote_get( $base . '/', array( 'timeout' => 10 ) );
	},
	$used
);
sc_ok( 'fsockopen + pin: refused', is_wp_error( $r ) && false !== stripos( $r->get_error_message(), 'cURL' ), is_wp_error( $r ) ? $r->get_error_message() : 'request went through' );
sc_ok( 'fsockopen + pin: no socket opened', 0 === $sockets, "sockets=$sockets" );
try {
	RemoteClient::call_url( $base, 'info', array(), 'secret', 'k' );
	sc_ok( 'call_url without cURL throws', false, 'no exception' );
} catch ( RemoteError $e ) {
	sc_ok( 'call_url without cURL throws the cURL message', false !== stripos( $e->getMessage(), 'cURL' ), $e->getMessage() );
}
remove_action( 'requests-fsockopen.remote_socket', $count );
// Allow-listed hosts are never pinned, so fsockopen stays allowed for them.
$used = null;
$r    = RemoteClient::with_pin( 'http://sitea.localtest.me:8081', static function () { return wp_remote_get( 'http://sitea.localtest.me:8081/', array( 'timeout' => 10 ) ); }, $used );
sc_ok( 'fsockopen to an allow-listed peer still works', ! is_wp_error( $r ), is_wp_error( $r ) ? $r->get_error_message() : '' );
\WpOrg\Requests\Requests::$transport = $saved;
sc_ok( 'hooks clean after refusals', sc_hooks() === $before, wp_json_encode( array( $before, sc_hooks() ) ) );

// 4. Parallel calls: core's Requests with the cURL transport, every handle pinned (else the no-cURL error).
$env = array(
	'direction'  => 'outgoing',
	'url'        => $base,
	'secret_enc' => Security::encrypt( 'secret' ),
);
try {
	RemoteClient::call_many( $env, 'info', array( array(), array(), array() ) );
	sc_ok( 'call_many to a non-peer fails', false, 'no exception' );
} catch ( RemoteError $e ) {
	sc_ok( 'call_many: pinned requests sent, non-peer reply rejected', false === stripos( $e->getMessage(), 'cURL' ), $e->getMessage() );
}
// Size limit: a reply over 16 MB is cut, so it cannot pass the signature check.
sc_ok( 'reply size capped at 16 MB', 16777216 === RemoteClient::MAX_BYTES );

// 5. With a proxy configured (WP_PROXY_*), a pinned call still connects directly to the checked IP: a proxy would
// resolve the host itself. The proxy here is a closed port, so any request sent through it fails.
define( 'WP_PROXY_HOST', '127.0.0.1' );
define( 'WP_PROXY_PORT', '9' );
$r = wp_remote_get( 'https://example.org/', array( 'timeout' => 10 ) );
sc_ok( 'proxy is in effect for other requests', is_wp_error( $r ), 'example.org reached without the proxy' );
$ip = '';
add_action( 'requests-curl.after_request', $seen, 10, 2 );
$used = false;
$r    = RemoteClient::with_pin( $base, static function () use ( $base ) { return wp_safe_remote_get( $base . '/', array( 'redirection' => 0, 'timeout' => 20 ) ); }, $used );
remove_action( 'requests-curl.after_request', $seen, 10 );
sc_ok( 'pinned call with a proxy set: answered directly', ! is_wp_error( $r ), is_wp_error( $r ) ? $r->get_error_message() : '' );
sc_ok( 'pinned call with a proxy set: connected to a checked IP', in_array( $ip, $ips, true ), "ip=$ip" );
sc_ok( 'proxy bypass removed afterwards', false === has_filter( 'pre_http_send_through_proxy' ) );

echo "\n{$GLOBALS['sc_pass']} passed, {$GLOBALS['sc_fail']} failed\n";
