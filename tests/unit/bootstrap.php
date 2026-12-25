<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// Minimal WordPress stand-ins so pure classes can be unit tested without a database.
define( 'ABSPATH', sys_get_temp_dir() . '/' );
define( 'SITECOURIER_DIR', dirname( __DIR__, 2 ) );
define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/sf-unit-content' );
define( 'AUTH_KEY', 'unit-test-auth-key' );
define( 'SECURE_AUTH_KEY', 'unit-test-secure-key' );
$GLOBALS['sf_options'] = array( 'sitecourier_site_key' => 'unit-site-key', 'sitecourier_storage' => 'sitecourier-storage-UNITTESTUNITTEST' );
function get_option( $k, $d = false ) { return $GLOBALS['sf_options'][ $k ] ?? $d; }
function update_option( $k, $v ) { $GLOBALS['sf_options'][ $k ] = $v; return true; }
function apply_filters( $h, $v ) { return $GLOBALS['sf_filters'][ $h ] ?? $v; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function __( $s ) { return $s; }
function esc_html__( $s ) { return $s; }
function _n( $one, $many, $n ) { return 1 === $n ? $one : $many; }
function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }
function wp_upload_dir() { return array( 'basedir' => WP_CONTENT_DIR . '/uploads', 'baseurl' => 'http://unit.test/wp-content/uploads' ); }
function untrailingslashit( $s ) { return rtrim( $s, '/\\' ); }
class WP_Error { public $code; public $msg; public function __construct( $c = '', $m = '' ) { $this->code = $c; $this->msg = $m; } public function get_error_message() { return $this->msg; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
// Storage probe stand-ins: transients with their TTLs, a queue of canned HTTP responses, a record of the requests.
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
$GLOBALS['sf_transients'] = $GLOBALS['sf_ttl'] = $GLOBALS['sf_http'] = $GLOBALS['sf_requests'] = array();
function get_transient( $k ) { return $GLOBALS['sf_transients'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['sf_transients'][ $k ] = $v; $GLOBALS['sf_ttl'][ $k ] = $ttl; return true; }
function delete_transient( $k ) { unset( $GLOBALS['sf_transients'][ $k ] ); return true; }
function wp_generate_password( $n = 12 ) { return substr( bin2hex( random_bytes( $n ) ), 0, $n ); }
function wp_delete_file( $f ) { if ( is_file( $f ) || is_link( $f ) ) { unlink( $f ); } }
function wp_normalize_path( $p ) { return str_replace( '\\', '/', $p ); }
function site_url() { return 'http://unit.test'; }
function content_url() { return 'http://unit.test/wp-content'; }
/** Next queued item: array( code, headers, token ) / WP_Error / callable( $url ) returning either. Body = probe file content when 'token' is true. */
function wp_remote_get( $url, $args = array() ) {
	$up   = wp_upload_dir();
	$file = $up['basedir'] . substr( $url, strlen( $up['baseurl'] ) );
	$GLOBALS['sf_requests'][] = array( 'url' => $url, 'args' => $args, 'probe_exists' => is_file( $file ) );
	$q = array_shift( $GLOBALS['sf_http'] );
	if ( is_callable( $q ) ) {
		$q = $q( $url );
	}
	if ( $q instanceof WP_Error || null === $q ) {
		return $q ?? new WP_Error( 'empty_queue', 'no canned response' );
	}
	return array( 'code' => $q[0], 'headers' => $q[1] ?? array(), 'body' => ! empty( $q[2] ) && is_file( $file ) ? file_get_contents( $file ) : 'page' );
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function wp_remote_retrieve_header( $r, $h ) { return $r['headers'][ $h ] ?? ''; }
// Core's direct filesystem, reduced to what Files::fs() callers use in the unit tests.
foreach ( array( 'class-wp-filesystem-base.php', 'class-wp-filesystem-direct.php' ) as $f ) {
	wp_mkdir_p( ABSPATH . 'wp-admin/includes' );
	touch( ABSPATH . 'wp-admin/includes/' . $f );
}
class WP_Filesystem_Direct {
	public function __construct( $a = null ) {}
	public function get_contents( $f ) { return file_get_contents( $f ); }
	public function put_contents( $f, $d, $m = false ) { return false !== file_put_contents( $f, $d ); }
	public function chmod( $f, $m = false ) { return chmod( $f, $m ); }
	public function is_writable( $f ) { return is_writable( $f ); }
	public function rmdir( $d, $r = false ) { return rmdir( $d ); }
	public function move( $a, $b, $o = false ) { return rename( $a, $b ); }
}
spl_autoload_register( function ( $c ) { if ( 0 === strpos( $c, 'SiteCourier\\' ) ) { require SITECOURIER_DIR . '/includes/' . substr( $c, 12 ) . '.php'; } } );
