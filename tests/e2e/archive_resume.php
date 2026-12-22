<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// R-7 (0.4.0): a crash after rows were written but before the cursor was saved does not duplicate rows,
// in the zip export (jsonl lines) or the zip import (table rows). Usage on A: wp eval-file archive_resume.php <backup_id>
// The "crash" is simulated by running a slice and then continuing from the state saved before it.
use SiteCourier\Archive;
use SiteCourier\Backups;
use SiteCourier\Db;
use SiteCourier\Jobs;
use SiteCourier\Storage;
global $wpdb;
$bid  = (int) ( $args[0] ?? 0 );
$want = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}seed_child" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test fixture table.
$ck   = static function ( $ok, $msg ) {
	echo ( $ok ? 'PASS' : 'FAIL' ) . "  $msg\n";
};

// Export: slice 1 only sets up the table (deadline already passed); slice 2 writes all rows, then "crashes".
$j = Jobs::create(
	array(
		'type'      => 'export',
		'backup_id' => $bid,
	)
);
$wpdb->update( $wpdb->prefix . 'sitecourier_jobs', array( 'status' => 'paused' ), array( 'id' => $j['id'] ) ); // Driven here; keep cron off it.
Archive::export( $j, microtime( true ) - 1 );
$saved = $j;
Archive::export( $j, microtime( true ) + 30 );
$j = $saved; // The state of slice 2 was never saved.
while ( ! Archive::export( $j, microtime( true ) + 30 ) ) {
	if ( ! empty( $j['state']['zipped'] ) ) {
		break;
	}
}
$zip   = Archive::zip_path( $j );
$z     = new ZipArchive();
$lines = $z->open( $zip ) === true ? substr_count( (string) $z->getFromName( 'db/seed_child.jsonl' ), "\n" ) : -1;
$z->close();
$ck( $lines === $want, "export after a crash has each row once ($lines lines, $want rows)" );

// Import the zip: phases before the table copy run normally; the table copy is cut after one small slice.
$up = strtolower( wp_generate_password( 6, false ) );
Storage::path( 'work', $up );
copy( $zip, Storage::dir() . "/work/$up/import.zip" );
$i = Jobs::create(
	array(
		'type'   => 'import',
		'upload' => $up,
	)
);
$wpdb->update( $wpdb->prefix . 'sitecourier_jobs', array( 'status' => 'paused' ), array( 'id' => $i['id'] ) ); // Driven here; keep cron off it.
for ( $n = 0; $n < 20 && 'db' !== ( $i['state']['phase'] ?? '' ); $n++ ) {
	Archive::import( $i, microtime( true ) + 30 );
}
for ( $n = 0; $n < 50 && 0 === (int) ( $i['state']['pos'] ?? 0 ); $n++ ) {
	Archive::import( $i, microtime( true ) + 0.02 ); // Creates the table, then roughly one 500-row batch.
}
$saved = $i;
$ck( $saved['state']['pos'] > 0 && $saved['state']['n'] < $want, 'import stopped part way through the table (' . $saved['state']['n'] . ' rows)' );
Archive::import( $i, microtime( true ) + 30 ); // Inserts the rest; then "crash".
$i    = $saved;
$done = false;
try {
	for ( $n = 0; $n < 20 && ! $done; $n++ ) {
		$done = Archive::import( $i, microtime( true ) + 30 );
	}
} catch ( \Throwable $e ) {
	$ck( false, 'import resumed without an error (' . $e->getMessage() . ')' );
}
$b = $done ? Backups::get( (int) $i['report']['backup_id'] ) : null;
$t = $b ? $b['tables']['seed_child']['backup'] : '';
$ck( $b && Db::count( $t ) === $want && $i['report']['verified'], 'imported backup has each row once and is verified' );
if ( $b ) {
	Backups::delete( (int) $b['id'] );
}
Storage::remove( 'work', $j['job_key'] );
// Driven directly, not by the job runner: close both jobs so they neither block later jobs nor get picked up by cron.
$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'completed' WHERE id IN (%d, %d)", $wpdb->prefix . 'sitecourier_jobs', $j['id'], $i['id'] ) );
