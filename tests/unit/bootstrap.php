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
function apply_filters( $h, $v ) { return $v; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function __( $s ) { return $s; }
function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }
function wp_upload_dir() { return array( 'basedir' => WP_CONTENT_DIR . '/uploads', 'baseurl' => 'http://unit.test/wp-content/uploads' ); }
function untrailingslashit( $s ) { return rtrim( $s, '/\\' ); }
class WP_Error { public $code; public function __construct( $c = '', $m = '' ) { $this->code = $c; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
spl_autoload_register( function ( $c ) { if ( 0 === strpos( $c, 'SiteCourier\\' ) ) { require SITECOURIER_DIR . '/includes/' . substr( $c, 12 ) . '.php'; } } );
