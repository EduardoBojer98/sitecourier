<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// R-6 (0.4.0): PHP dies right after a backup restore's RENAME. Usage on A: wp eval-file restore_crash.php <kill|check>
// kill:  make a backup holding an options table with marker "old", set the live marker to "current", restore, die after RENAME.
// check: retrying the restore finishes, records the pre-restore backup (marker "current") and that one restores too.
use SiteCourier\Db;
use SiteCourier\Backups;
global $wpdb;
$key  = 'zrcrsh';
$mode = $args[0] ?? '';
$opt  = $wpdb->options;
$bt   = $wpdb->prefix . 'sitecourier_backups';
$mark = static function () use ( $wpdb, $opt ) {
	return $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $opt, 'sc_rcrash_marker' ) );
};

if ( 'kill' === $mode ) {
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE label = %s', $bt, 'restore crash test' ) ) as $old ) {
		Backups::delete( (int) $old );
	}
	Db::drop_key_tables( $key, 'b' );
	update_option( 'sc_rcrash_marker', 'old', false );
	$bak = Db::key_table( 'b', $key, 'options' );
	$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i LIKE %i', $bak, $opt ) );
	$wpdb->query( $wpdb->prepare( 'INSERT INTO %i SELECT * FROM %i', $bak, $opt ) );
	$rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $bak ) );
	$id   = Backups::record( $key, 'manual', 'restore crash test', array( 'options' => array( 'live' => $opt, 'backup' => $bak, 'rows' => $rows ) ), true );
	update_option( 'sc_rcrash_marker', 'current', false );
	file_put_contents( WP_CONTENT_DIR . '/sc-rcrash-id', (string) $id );
	$seen = false;
	add_filter(
		'query',
		static function ( $q ) use ( &$seen ) {
			if ( $seen ) {
				echo "DIED after RENAME\n";
				exit( 3 ); // Simulates a timeout or fatal error right after the swap.
			}
			$seen = 0 === strpos( ltrim( $q ), 'RENAME TABLE' );
			return $q;
		}
	);
	Backups::restore( $id, microtime( true ) + 20 );
	echo "FAIL  restore finished; the kill hook never fired\n";
}

if ( 'check' === $mode ) {
	wp_cache_flush();
	$id = (int) file_get_contents( WP_CONTENT_DIR . '/sc-rcrash-id' );
	$b  = Backups::get( $id );
	echo ( 'old' === $mark() ? 'PASS' : 'FAIL' ) . "  the swap itself happened before the crash\n";
	echo ( 'available' === $b['status'] && ! empty( $b['files']['restore_key'] ) ? 'PASS' : 'FAIL' ) . "  backup still available, restore key saved before the RENAME\n";
	try {
		$r = Backups::restore( $id, microtime( true ) + 20 );
		wp_cache_flush();
		$b   = Backups::get( $id );
		$pre = Backups::by_key( $b['files']['restore_key'] );
		echo ( ! empty( $r['done'] ) && 'restored' === $b['status'] ? 'PASS' : 'FAIL' ) . "  retried restore finishes\n";
		echo ( 'old' === $mark() ? 'PASS' : 'FAIL' ) . "  retry did not swap a second time\n";
		$held = $pre && ! empty( $pre['tables']['options']['backup'] ) ? $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $pre['tables']['options']['backup'], 'sc_rcrash_marker' ) ) : null;
		echo ( $pre && 'pre-restore' === $pre['kind'] && 'current' === $held ? 'PASS' : 'FAIL' ) . "  pre-restore backup recorded and holds the state before the restore\n";
		$r2 = Backups::restore( (int) $pre['id'], microtime( true ) + 20 );
		wp_cache_flush();
		echo ( ! empty( $r2['done'] ) && 'current' === $mark() ? 'PASS' : 'FAIL' ) . "  restoring the pre-restore backup undoes the restore\n";
		echo ( get_option( 'sitecourier_site_key' ) ? 'PASS' : 'FAIL' ) . "  site key still present\n";
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE label = %s OR label LIKE %s', $bt, 'restore crash test', 'Before restoring backup #' . $id . '%' ) ) as $x ) {
			$xb = Backups::get( (int) $x );
			Backups::delete( (int) $x );
			if ( ! empty( $xb['files']['restore_key'] ) ) {
				$last = Backups::by_key( $xb['files']['restore_key'] );
				if ( $last ) {
					Backups::delete( (int) $last['id'] );
				}
			}
		}
	} catch ( \Throwable $e ) {
		echo 'FAIL  retried restore threw: ' . $e->getMessage() . "\n";
	}
	delete_option( 'sc_rcrash_marker' );
	wp_delete_file( WP_CONTENT_DIR . '/sc-rcrash-id' );
}

// dropped: the backup's tables were removed by someone else after a restore key was saved. The retry must refuse,
// never report a restore that did not happen.
if ( 'dropped' === $mode ) {
	update_option( 'sc_rcrash_marker', 'live', false );
	$bak = Db::key_table( 'b', $key, 'options' );
	Db::drop_key_tables( $key, 'b' );
	$id = Backups::record( $key, 'manual', 'restore crash test', array( 'options' => array( 'live' => $opt, 'backup' => $bak, 'rows' => 1 ) ), true );
	$b  = Backups::get( $id );
	$b['files']['restore_key'] = 'zrdrop';
	$wpdb->update( $bt, array( 'files' => wp_json_encode( $b['files'] ) ), array( 'id' => $id ) );
	Db::drop_key_tables( 'zrdrop', 'b' );
	try {
		$r = Backups::restore( $id, microtime( true ) + 20 );
		echo 'FAIL  restore with missing backup tables did not refuse (' . wp_json_encode( $r ) . ")\n";
	} catch ( \Throwable $e ) {
		echo "PASS  restore with missing backup tables refuses\n";
	}
	wp_cache_flush();
	echo ( 'restored' !== Backups::get( $id )['status'] ? 'PASS' : 'FAIL' ) . "  backup not marked restored\n";
	echo ( 'live' === $mark() ? 'PASS' : 'FAIL' ) . "  live data untouched\n";
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE label = %s', $bt, 'restore crash test' ) ) as $x ) {
		Backups::delete( (int) $x );
	}
	delete_option( 'sc_rcrash_marker' );
}
