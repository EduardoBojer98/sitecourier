<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// Run on any site: wp eval-file .../tests/e2e/audit.php — regression checks for audit findings that need no peer.
use SiteCourier\Backups;
use SiteCourier\Jobs;
wp_set_current_user( 1 );
// F1: record() returns the backup id, not the log row id.
$key = strtolower( wp_generate_password( 6, false ) );
$id  = Backups::record( $key, 'manual', 'audit regression', array(), true );
$row = Backups::by_key( $key );
echo ( $row && (int) $row['id'] === $id ? 'PASS' : 'FAIL' ) . "  Backups::record returns the backup id ($id)\n";
// MEDIUM-1: dry_run is ignored for restore jobs.
$host = wp_parse_url( home_url(), PHP_URL_HOST );
$j    = Jobs::create( array( 'type' => 'restore', 'backup_id' => $id, 'dry_run' => true, 'confirm' => $host ) );
echo ( ! is_wp_error( $j ) && ! $j['dry_run'] ? 'PASS' : 'FAIL' ) . "  restore job cannot be a dry run\n";
if ( ! is_wp_error( $j ) ) {
	Jobs::action( $j['id'], 'cancel' );
}
// F2: a restore whose tables are missing fails and leaves the backup "available", never "restored".
$bad = Backups::record( strtolower( wp_generate_password( 6, false ) ), 'manual', 'audit missing tables', array( 'links' => array( 'live' => 'x', 'backup' => 'sfbzzzzzz_links', 'rows' => 0 ) ), true );
try {
	Backups::restore( $bad, microtime( true ) + 10 );
	echo "FAIL  restore with missing tables did not throw\n";
} catch ( RuntimeException $e ) {
	echo ( 'available' === Backups::get( $bad )['status'] ? 'PASS' : 'FAIL' ) . "  failed restore leaves backup available\n";
}
Backups::delete( $bad );
Backups::delete( $id );
