<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// 0.4.0: the SiteFerry → SiteCourier adoption resumes after a crash between the table RENAME and the option rename.
// Usage on A: wp eval-file adopt_crash.php. Recreates that state (new table names, old option names), runs install().
use SiteCourier\Schema;
global $wpdb;
$key  = get_option( 'sitecourier_site_key' );
$envs = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( 'environments' ) ) );
$back = static function () use ( $wpdb ) { // Safety net: put any option still under the old name back.
	$wpdb->query( $wpdb->prepare( "UPDATE IGNORE %i SET option_name = CONCAT('sitecourier_', SUBSTRING(option_name, 11)) WHERE option_name LIKE %s", $wpdb->options, $wpdb->esc_like( 'siteferry_' ) . '%' ) );
	wp_cache_flush();
};
try {
	$n = $wpdb->query( $wpdb->prepare( "UPDATE %i SET option_name = CONCAT('siteferry_', SUBSTRING(option_name, 13)) WHERE option_name LIKE %s", $wpdb->options, $wpdb->esc_like( 'sitecourier_' ) . '%' ) );
	wp_cache_flush();
	echo ( $n > 0 && false === get_option( 'sitecourier_site_key' ) && false === get_option( 'sitecourier_db_version' ) ? 'PASS' : 'FAIL' ) . "  half-adopted state set up (tables renamed, options not)\n";
	Schema::install();
	wp_cache_flush();
	echo ( $key && get_option( 'sitecourier_site_key' ) === $key ? 'PASS' : 'FAIL' ) . "  site key carried over on the next install\n";
	echo ( false === get_option( 'siteferry_site_key' ) ? 'PASS' : 'FAIL' ) . "  no options left under the old name\n";
	echo ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( 'environments' ) ) ) === $envs ? 'PASS' : 'FAIL' ) . "  connections kept\n";
} finally {
	$back();
}
