<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// M-1 (0.3.4), run on A: offsite storage addresses get the same SSRF guard as peers.
use SiteCourier\Offsite;
foreach ( array( 'http://169.254.169.254/', 'https://169.254.169.254/latest/', 'https://10.1.2.3/dav/', 'https://127.0.0.1/', 'https://localhost/' ) as $url ) {
	$r = Offsite::save(
		array(
			'type'   => 'webdav',
			'name'   => 'ssrf probe',
			'fields' => array( 'url' => $url, 'username' => 'u', 'password' => 'p' ),
		)
	);
	echo ( is_wp_error( $r ) ? 'PASS' : 'FAIL' ) . "  save refuses $url\n";
	if ( ! is_wp_error( $r ) ) {
		Offsite::delete( $r['id'] );
	}
}
// A config that predates the check (stored directly) is refused at request time, before any connection.
$t = array(
	'id'   => 'ssrftest',
	'type' => 'webdav',
	'cfg'  => array( 'url' => 'https://127.0.0.1:9/', 'username' => 'u', 'password' => 'p' ),
);
try {
	Offsite::files( $t );
	echo "FAIL  request to a private address was sent\n";
} catch ( \Throwable $e ) {
	echo ( false !== stripos( $e->getMessage(), 'private or reserved' ) ? 'PASS' : 'FAIL' ) . '  request refused: ' . $e->getMessage() . "\n";
}
$ok = Offsite::save(
	array(
		'type'   => 'webdav',
		'name'   => 'allowed',
		'fields' => array( 'url' => 'http://sc-webdav:8080/', 'username' => 'u', 'password' => 'p' ),
	)
);
echo ( ! is_wp_error( $ok ) ? 'PASS' : 'FAIL' ) . "  allow-listed host still accepted\n";
is_wp_error( $ok ) || Offsite::delete( $ok['id'] );
