<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// Run: wp eval-file .../tests/e2e/authz.php   Enumerates EVERY sitecourier/v1/admin route and calls it as
// anonymous, subscriber, editor (must be 401/403) and as an administrator (must not be 401/403).
$server = rest_get_server();
$fail   = 0;
$n      = 0;
$users  = array( 0 => 'anonymous', get_user_by( 'login', 'sub' )->ID => 'subscriber', get_user_by( 'login', 'editor' )->ID => 'editor' );
foreach ( $server->get_routes() as $route => $handlers ) {
	if ( 0 !== strpos( $route, '/sitecourier/v1/admin' ) ) {
		continue;
	}
	$path = preg_replace( array( '/\(\?P<id>[^)]+\)/', '/\(\?P<oid>[^)]+\)/', '/\(\?P<action>([a-z]+)[^)]*\)/' ), array( '1', 'abc123', '$1' ), $route );
	foreach ( $handlers as $h ) {
		foreach ( array_keys( $h['methods'] ) as $m ) {
			foreach ( $users as $uid => $label ) {
				wp_set_current_user( $uid );
				$res = rest_do_request( new WP_REST_Request( $m, $path ) );
				++$n;
				if ( ! in_array( $res->get_status(), array( 401, 403 ), true ) ) {
					++$fail;
					echo "FAIL  $m $path as $label -> " . $res->get_status() . "\n";
				}
			}
		}
	}
}
wp_set_current_user( 1 );
$res = rest_do_request( new WP_REST_Request( 'GET', '/sitecourier/v1/admin/status' ) );
$admin_ok = 200 === $res->get_status();
echo ( $admin_ok ? 'PASS' : 'FAIL' ) . "  administrator can read status\n";
// Signed remote routes must ignore a logged-in admin cookie session entirely.
$res = rest_do_request( new WP_REST_Request( 'POST', '/sitecourier/v1/remote/op/info' ) );
echo ( 401 === $res->get_status() ? 'PASS' : 'FAIL' ) . "  remote op as logged-in admin without signature -> " . $res->get_status() . "\n";
echo ( $fail ? 'FAIL' : 'PASS' ) . "  $n unauthorized admin calls all rejected ($fail leaks)\n";
