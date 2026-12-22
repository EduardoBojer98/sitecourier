<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// 0.4.0 (ADR-015), on A. Usage: wp eval-file gencols.php <backup_id>|swap
// <backup_id>: a manual backup of sc_gen (3 rows; the live table has 2): zip export + import, then restore.
// swap:        the live table changes after staging; the swap refuses. A peer schema that differs is refused at create.
use SiteCourier\Archive;
use SiteCourier\Backups;
use SiteCourier\Db;
use SiteCourier\Jobs;
use SiteCourier\Ops;
use SiteCourier\Storage;
global $wpdb;
$mode = $args[0] ?? '';
$live = $wpdb->prefix . 'sc_gen';
$ck   = static function ( $ok, $msg ) {
	echo ( $ok ? 'PASS' : 'FAIL' ) . "  $msg\n";
};
$vals = static function ( $table ) use ( $wpdb ) {
	return implode( '|', $wpdb->get_col( $wpdb->prepare( 'SELECT CONCAT(full, "/", slug) FROM %i ORDER BY id', $table ) ) );
};
$three = 'Ada Lovelace/ada-lovelace|Alan Turing/alan-turing|Grace Hopper/grace-hopper';

if ( 'swap' === $mode ) {
	$key = 'zgensw';
	$sch = Db::schema( 'sc_gen', false );
	try {
		Ops::op_db_create(
			array(
				'key'    => $key,
				'suffix' => 'sc_gen',
				'schema' => $sch,
				'names'  => array( 'sc_gen' ),
			)
		);
		$tmp = Db::key_table( 't', $key, 'sc_gen' );
		$ck( Db::has_generated( Db::schema( 'sc_gen', false, $tmp ) ), 'staged table created LIKE the live one, generated columns included' );
		$before = (int) Db::count( $live );
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN extra int NULL', $live ) );
		$msg = '';
		try {
			Db::swap( $key, array( 'sc_gen' ), array( 'sc_gen' => 0 ) );
		} catch ( \RuntimeException $e ) {
			$msg = $e->getMessage();
		}
		$ck( false !== strpos( $msg, 'changed on this site' ), 'swap refused after the live table changed' );
		$ck( Db::count( $live ) === $before && Db::table_exists( $tmp ), 'live data and staging untouched' );
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN extra', $live ) );
		$bad                       = $sch;
		$bad['columns'][1]['type'] = 'varchar(20)';
		$msg                       = '';
		try {
			Ops::op_db_create(
				array(
					'key'    => $key,
					'suffix' => 'sc_gen',
					'schema' => $bad,
				)
			);
		} catch ( \InvalidArgumentException $e ) {
			$msg = $e->getMessage();
		}
		$ck( false !== strpos( $msg, 'does not match this site' ) && false !== strpos( $msg, 'column 2' ), 'a narrower column from the peer is refused at create' );
		$ck( '' !== (string) Ops::op_db_check( array( 'tables' => array( 'sc_gen' => $bad ) ) )['sc_gen'] && '' === Ops::op_db_check( array( 'tables' => array( 'sc_gen' => $sch ) ) )['sc_gen'], 'db_check reports the difference, and nothing for a match' );
	} finally {
		Db::drop_key_tables( $key, 't' );
	}
	return;
}

$bid = (int) $mode;
// Zip export of the manual backup, then import of that zip as a new backup.
$j = Jobs::create(
	array(
		'type'      => 'export',
		'backup_id' => $bid,
	)
);
$wpdb->update( $wpdb->prefix . 'sitecourier_jobs', array( 'status' => 'paused' ), array( 'id' => $j['id'] ) ); // Driven here; keep cron off it.
for ( $n = 0; $n < 20 && ! Archive::export( $j, microtime( true ) + 30 ); $n++ ) {
	if ( ! empty( $j['state']['zipped'] ) && empty( $j['params']['upload_to'] ) ) {
		break;
	}
}
$up = strtolower( wp_generate_password( 6, false ) );
Storage::path( 'work', $up );
copy( Archive::zip_path( $j ), Storage::dir() . "/work/$up/import.zip" );
$i    = Jobs::create(
	array(
		'type'   => 'import',
		'upload' => $up,
	)
);
$wpdb->update( $wpdb->prefix . 'sitecourier_jobs', array( 'status' => 'paused' ), array( 'id' => $i['id'] ) ); // Driven here; keep cron off it.
$done = false;
try {
	for ( $n = 0; $n < 30 && ! $done; $n++ ) {
		$done = Archive::import( $i, microtime( true ) + 30 );
	}
} catch ( \Throwable $e ) {
	$ck( false, 'zip import threw: ' . $e->getMessage() );
}
$ib = $done ? Backups::get( (int) $i['report']['backup_id'] ) : null;
$ck( $ib && $three === $vals( $ib['tables']['sc_gen']['backup'] ) && $i['report']['verified'], 'zip import: rows back, generated values computed here, verified' );
if ( $ib ) {
	Backups::delete( (int) $ib['id'] );
}
Storage::remove( 'work', $j['job_key'] );
$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'completed' WHERE id IN (%d, %d)", $wpdb->prefix . 'sitecourier_jobs', $j['id'], $i['id'] ) ); // Driven directly: close them.

// Restore the manual backup over the live table (which lost a row).
$r = Backups::restore( $bid, microtime( true ) + 30 );
wp_cache_flush();
$b   = Backups::get( $bid );
$pre = Backups::by_key( $b['files']['restore_key'] ?? '' );
$ck( ! empty( $r['done'] ) && $three === $vals( $live ), 'restore puts the three rows back' );
$ck( $pre && 2 === Db::count( $pre['tables']['sc_gen']['backup'] ), 'pre-restore backup holds the two rows from before' );
foreach ( array( $pre ? (int) $pre['id'] : 0, $bid ) as $x ) {
	if ( $x ) {
		Backups::delete( $x );
	}
}
