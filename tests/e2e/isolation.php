<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// Run on site A (prefix wp_): wp eval-file .../tests/e2e/isolation.php
// Two more WordPress installs share A's database with prefixes that start with A's: wp_2_ and wp_site_2_.
// Every table operation a peer can request must leave them alone; so must imports of a crafted backup zip.
use SiteCourier\Db;
use SiteCourier\Ops;
global $wpdb;
$p       = $wpdb->prefix;
$others  = array( $p . '2_', $p . 'site_2_' );
$marker  = 'isolation-' . wp_generate_password( 8, false );
$results = array();
function sf_iso( $label, $ok ) {
	echo ( $ok ? 'PASS' : 'FAIL' ) . "  $label\n";
}
function sf_refused( $label, callable $fn ) {
	try {
		$fn();
		sf_iso( $label . ' (was allowed)', false );
	} catch ( \Throwable $e ) { // Only the isolation gate counts; any other error means the request got past it.
		$ok = $e instanceof \InvalidArgumentException && false !== strpos( $e->getMessage(), 'does not belong to this site' );
		sf_iso( $label . ( $ok ? '' : ' (' . get_class( $e ) . ': ' . $e->getMessage() . ')' ), $ok );
	}
}
foreach ( $others as $o ) {
	foreach ( array( 'options', 'posts' ) as $t ) {
		$wpdb->query( "DROP TABLE IF EXISTS `{$o}{$t}`" );
		$wpdb->query( "CREATE TABLE `{$o}{$t}` LIKE `{$p}{$t}`" );
	}
	$wpdb->insert( $o . 'options', array( 'option_name' => 'active_plugins', 'option_value' => serialize( array( $marker ) ), 'autoload' => 'yes' ) );
}
$schema = Db::schema( 'options', false );
$dummy  = 'sfbiso003_options'; // Stand-in backup table, so a regression can never rename A's own wp_options.
$wpdb->query( "DROP TABLE IF EXISTS `$dummy`" );
$wpdb->query( "CREATE TABLE `$dummy` LIKE `{$p}options`" );
$tables = Db::tables();
sf_iso( 'own tables are listed', isset( $tables['options'], $tables['posts'] ) );
foreach ( array( '2_options', '2_posts', 'site_2_options', 'site_2_posts' ) as $s ) {
	sf_iso( "foreign $s is not listed", ! isset( $tables[ $s ] ) );
	sf_refused( "db_schema $s refused", function () use ( $s ) { Ops::run( 'db_schema', array( 'tables' => array( $s ) ) ); } );
	sf_refused( "db_rows $s refused", function () use ( $s ) { Ops::run( 'db_rows', array( 'suffix' => $s ) ); } );
	sf_refused( "db_create $s refused", function () use ( $s, $schema ) { Ops::run( 'db_create', array( 'key' => 'iso001', 'suffix' => $s, 'schema' => $schema ) ); } );
	sf_refused( "db_swap $s refused", function () use ( $s ) { Ops::run( 'db_swap', array( 'key' => 'iso001', 'suffixes' => array( $s ), 'counts' => array( $s => 1 ) ) ); } );
	sf_refused( "restore into $s refused", function () use ( $s, $dummy ) { Db::restore( array( $s => array( 'backup' => $dummy ) ), 'iso002' ); } );
}
sf_refused( 'Db::swap called directly refused', function () { Db::swap( 'iso001', array( 'site_2_options' ), array( 'site_2_options' => 1 ) ); } );
foreach ( $others as $o ) {
	$v = $wpdb->get_var( "SELECT option_value FROM `{$o}options` WHERE option_name = 'active_plugins'" );
	sf_iso( "$o active_plugins unchanged", maybe_unserialize( $v ) === array( $marker ) );
	foreach ( array( 'options', 'posts' ) as $t ) {
		$wpdb->query( "DROP TABLE IF EXISTS `{$o}{$t}`" );
	}
}
$wpdb->query( "DROP TABLE IF EXISTS `$dummy`" );
