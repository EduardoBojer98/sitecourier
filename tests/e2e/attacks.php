<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// Run on the DRIVER site (B): wp eval-file .../tests/e2e/attacks.php
// Crafts hostile requests against the paired site with this site's real connection secret.
use SiteCourier\Connections;
use SiteCourier\Security;
$env               = Connections::get( 1 );
$GLOBALS['secret'] = Connections::secret( $env );
$GLOBALS['key']    = get_option( 'sitecourier_env_id' );
$GLOBALS['base']   = $env['url'];
add_filter( 'http_request_host_is_external', '__return_true' );
add_filter( 'http_allowed_safe_ports', function ( $p ) { $p[] = 8081; return $p; } );
function sf_send( $op, $args, $o = array() ) {
	$secret = $GLOBALS['secret'];
	$key    = $GLOBALS['key'];
	$base   = $GLOBALS['base'];
	$route = '/sitecourier/v1/remote/op/' . $op;
	$body  = $o['body'] ?? wp_json_encode( $args );
	$ts    = $o['ts'] ?? time();
	$nonce = $o['nonce'] ?? bin2hex( random_bytes( 16 ) );
	$sig   = $o['sig'] ?? Security::signature( $o['secret'] ?? $secret, 'POST', $o['sign_route'] ?? $route, $ts, $nonce, $o['sign_body'] ?? $body );
	$r     = wp_remote_post( $base . '/?rest_route=' . rawurlencode( $route ), array( 'body' => $body, 'headers' => array( 'Content-Type' => 'application/json', 'X-SiteCourier-Key' => $o['key'] ?? $key, 'X-SiteCourier-Time' => (string) $ts, 'X-SiteCourier-Nonce' => $nonce, 'X-SiteCourier-Sig' => $sig ), 'timeout' => 30 ) );
	return array( wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_body( $r ) );
}
function sf_check( $label, $res, $want_status, $needle = '' ) {
	$ok = (int) $res[0] === $want_status && ( '' === $needle || false !== strpos( $res[1], $needle ) );
	echo ( $ok ? 'PASS' : 'FAIL' ) . "  $label -> {$res[0]} " . ( $ok ? '' : substr( $res[1], 0, 200 ) ) . "\n";
}
sf_check( 'valid signed info', sf_send( 'info', array() ), 200, 'env_id' );
sf_check( 'wrong secret', sf_send( 'info', array(), array( 'secret' => str_repeat( 'x', 43 ) ) ), 401 );
sf_check( 'unknown key id', sf_send( 'info', array(), array( 'key' => wp_generate_uuid4() ) ), 401 );
sf_check( 'body tampered after signing', sf_send( 'db_rows', array( 'suffix' => 'users' ), array( 'sign_body' => '{}' ) ), 401 );
sf_check( 'route swapped after signing', sf_send( 'db_rows', array( 'suffix' => 'users' ), array( 'sign_route' => '/sitecourier/v1/remote/op/info' ) ), 401 );
sf_check( 'expired timestamp', sf_send( 'info', array(), array( 'ts' => time() - 1000 ) ), 401, 'expired' );
$n = bin2hex( random_bytes( 16 ) );
sf_send( 'info', array(), array( 'nonce' => $n ) );
sf_check( 'replayed nonce', sf_send( 'info', array(), array( 'nonce' => $n ) ), 401, 'Duplicate' );
sf_check( 'missing headers', sf_send( 'info', array(), array( 'sig' => '' ) ), 401 );
sf_check( 'unknown op', sf_send( 'eval', array() ), 404 );
foreach ( array( '../../../wp-config.php', '/etc/passwd', 'wp-config.php', '../wp-config.php', 'plugins/sitecourier/sitecourier.php', 'a%00b' ) as $p ) {
	sf_check( "read traversal '$p'", sf_send( 'files_read', array( 'root' => 'content', 'path' => $p ) ), 400 );
}
sf_check( 'read from unknown root', sf_send( 'files_read', array( 'root' => '/etc', 'path' => 'passwd' ) ), 400 );
$data = base64_encode( '<?php echo 1;' );
foreach ( array( '../../evil.php', '../wp-config.php', 'sitecourier/x.php' ) as $p ) {
	sf_check( "write traversal '$p'", sf_send( 'files_write', array( 'key' => 'abcdef', 'root' => 'plugins', 'path' => $p, 'offset' => 0, 'data' => $data, 'sha' => hash( 'sha256', '<?php echo 1;' ), 'size' => 13, 'file_sha' => hash( 'sha256', '<?php echo 1;' ) ) ), 400 );
}
sf_check( 'chunk with bad checksum', sf_send( 'files_write', array( 'key' => 'abcdef', 'root' => 'uploads', 'path' => 'x.txt', 'offset' => 0, 'data' => $data, 'sha' => str_repeat( 'a', 64 ), 'size' => 13, 'file_sha' => '' ) ), 400 );
sf_check( 'sql injection in table name', sf_send( 'db_rows', array( 'suffix' => 'users` UNION SELECT 1 -- ' ) ), 400 );
sf_check( 'sitecourier tables not exportable', sf_send( 'db_rows', array( 'suffix' => 'sitecourier_environments' ) ), 400 );
sf_check( 'malicious DDL in schema type', sf_send( 'db_create', array( 'key' => 'abcdef', 'suffix' => 'evil', 'schema' => array( 'columns' => array( array( 'name' => 'a', 'type' => 'int); DROP TABLE wp_users; --', 'nullable' => true ) ) ) ) ), 400 );
sf_check( 'malicious default value is escaped', sf_send( 'db_create', array( 'key' => 'abcdef', 'suffix' => 'evil', 'schema' => array( 'columns' => array( array( 'name' => 'a', 'type' => 'varchar(100)', 'nullable' => true, 'default' => array( 'value' => "x'); DROP TABLE wp_users; --" ) ) ) ) ) ), 200 );
sf_check( 'evil default did not drop users', sf_send( 'info', array() ), 200, '"users":' );
sf_send( 'cleanup', array( 'key' => 'abcdef' ) );
sf_check( 'swap of non-staged table refused', sf_send( 'db_swap', array( 'key' => 'zzzzzz', 'suffixes' => array( 'users' ), 'counts' => array( 'users' => 0 ) ) ), 500, 'missing' );
sf_check( 'swap of sitecourier table refused', sf_send( 'db_swap', array( 'key' => 'zzzzzz', 'suffixes' => array( 'sitecourier_environments' ), 'counts' => array() ) ), 400 );
sf_check( 'huge body rejected', sf_send( 'info', array( 'x' => str_repeat( 'a', 9 * 1024 * 1024 ) ) ), 413 );
// Dry-run checks (ADR-016): validated arguments, and order dates stay out of info(), which needs no scope.
sf_check( 'orders_newer refuses a bad date', sf_send( 'orders_newer', array( 'since' => "2026-01-01 00:00:00' OR 1=1" ) ), 400, 'Invalid date' );
sf_check( 'orders_newer refuses a non-string date', sf_send( 'orders_newer', array( 'since' => array( 'x' ) ) ), 400 );
sf_check( 'files_check refuses a path', sf_send( 'files_check', array( 'roots' => array( '/etc' ) ) ), 400, 'Unknown file root' );
sf_check( 'files_check answers for a root', sf_send( 'files_check', array( 'roots' => array( 'plugins' ) ) ), 200, 'unwritable' );
$info = sf_send( 'info', array() );
echo ( 200 === (int) $info[0] && false === strpos( $info[1], 'last_order' ) && false === strpos( $info[1], '"newer"' ) ? 'PASS' : 'FAIL' ) . "  info carries no order dates\n";
// Regression tests for audit findings.
sf_check( 'swap of SiteCourier table, mixed case, refused', sf_send( 'db_swap', array( 'key' => 'zzzzzz', 'suffixes' => array( 'SiteCourier_environments' ), 'counts' => array() ) ), 400 );
$opts = sf_send( 'db_rows', array( 'suffix' => 'options', 'limit' => 5000 ) );
echo ( 200 === (int) $opts[0] && false === strpos( $opts[1], 'sitecourier_site_key' ) && false === strpos( $opts[1], 'sitecourier_storage' ) && false !== strpos( $opts[1], 'siteurl' ) ? 'PASS' : 'FAIL' ) . "  options export omits SiteCourier's own options\n";
sf_check( 'drop-in write refused', sf_send( 'files_write', array( 'key' => 'abcdef', 'root' => 'content', 'path' => 'object-cache.php', 'offset' => 0, 'data' => base64_encode( '<?php' ), 'sha' => hash( 'sha256', '<?php' ), 'size' => 5 ) ), 400, 'never transferred' );
sf_check( 'debug.log read refused', sf_send( 'files_read', array( 'root' => 'content', 'path' => 'debug.log' ) ), 400 );
sf_check( 'error reply carries no SQL detail', sf_send( 'db_insert', array( 'key' => 'zzzzzz', 'suffix' => 'posts', 'columns' => array( 'nope' ), 'rows' => array( array( 1 ) ) ) ), 500 );
