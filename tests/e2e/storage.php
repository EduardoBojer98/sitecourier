<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// Run on site A: wp eval-file .../tests/e2e/storage.php
// 0.3.0 backups get non-executable names and still restore; storage URL mapping; SiteFerry-era folder rename.
use SiteCourier\Backups;
use SiteCourier\Files;
use SiteCourier\Storage;
function sf_st( $label, $ok ) {
	echo ( $ok ? 'PASS' : 'FAIL' ) . "  $label\n";
}
function sf_reset_dir() {
	$p = new ReflectionProperty( Storage::class, 'dir' );
	$p->setAccessible( true );
	$p->setValue( null, null );
}

// 1. A backup tree as 0.3.0 left it: real names, a dotted folder.
$key  = 'lgcy01';
$bdir = Storage::dir() . "/backup/$key/plugins/sf-legacy-test";
wp_mkdir_p( "$bdir/jquery.ui" );
file_put_contents( "$bdir/a.php", "<?php // legacy A\n" );
file_put_contents( "$bdir/jquery.ui/b.js", 'legacy B' );
$id = Backups::record( $key, 'manual', 'legacy names test', array(), true );
while ( ! Files::convert_legacy( microtime( true ) + 5 ) ) {} // phpcs:ignore
$names = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( Storage::dir() . "/backup/$key", FilesystemIterator::SKIP_DOTS ) ) as $f ) {
	$names[] = substr( $f->getPathname(), strlen( Storage::dir() . "/backup/$key/" ) );
}
sort( $names );
sf_st( 'legacy files renamed: ' . implode( ' ', $names ), array( 'plugins/sf-legacy-test/a%2Ephp.sc', 'plugins/sf-legacy-test/jquery%2Eui/b%2Ejs.sc' ) === $names );
while ( empty( Backups::restore( $id, microtime( true ) + 10 )['done'] ) ) {} // phpcs:ignore
$live = WP_PLUGIN_DIR . '/sf-legacy-test';
sf_st( 'converted backup restores real names and contents', "<?php // legacy A\n" === @file_get_contents( "$live/a.php" ) && 'legacy B' === @file_get_contents( "$live/jquery.ui/b.js" ) );
Storage::rrmdir( $live );
foreach ( Backups::all() as $b ) {
	if ( $b['id'] >= $id ) {
		Backups::delete( $b['id'] );
	}
}

// 2. URL mapping: a base under wp-content is still tested over HTTP, not waved through as "outside".
$f = static function () { return WP_CONTENT_DIR; };
add_filter( 'sitecourier_storage_base', $f );
sf_reset_dir();
$tmp = Storage::dir();
sf_st( 'url maps a wp-content path', content_url( basename( $tmp ) ) === Storage::url() );
sf_st( 'wp-content location is probed and denied', 'denied' === Storage::public_check( true ) );
Storage::rrmdir( $tmp );
remove_filter( 'sitecourier_storage_base', $f );
$f = static function () { return '/tmp'; };
add_filter( 'sitecourier_storage_base', $f );
sf_reset_dir();
sf_st( 'a base outside the served folders reports outside', null === Storage::url() && 'outside' === Storage::public_check( true ) );
Storage::rrmdir( Storage::dir() );
remove_filter( 'sitecourier_storage_base', $f );
delete_transient( Storage::PUBLIC_CHECK );

// 3. A SiteFerry-era folder in wp-content moves to uploads under the current name.
$keep = get_option( 'sitecourier_storage' );
$old  = WP_CONTENT_DIR . '/siteferry-storage-TESTTESTTESTTEST';
wp_mkdir_p( $old );
file_put_contents( "$old/marker.txt", 'm' );
update_option( 'sitecourier_storage', 'siteferry-storage-TESTTESTTESTTEST', false );
sf_reset_dir();
$new = Storage::dir();
sf_st( 'siteferry folder moved and renamed', basename( $new ) === 'sitecourier-storage-TESTTESTTESTTEST' && is_file( "$new/marker.txt" ) && ! is_dir( $old ) && 'sitecourier-storage-TESTTESTTESTTEST' === get_option( 'sitecourier_storage' ) );
Storage::rrmdir( $new );
update_option( 'sitecourier_storage', $keep, false );
sf_reset_dir();
sf_st( 'real storage untouched', is_dir( Storage::dir() ) && basename( Storage::dir() ) === $keep );
