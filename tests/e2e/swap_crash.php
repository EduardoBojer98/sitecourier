<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// R-1 (0.3.4): PHP dies on the first query after the swap's RENAME. Usage on A: wp eval-file swap_crash.php <kill|check>
// kill:  stage an options table the way an import does (no sitecourier_* rows), swap, die right after RENAME.
// check: the live site still has its own keys; a retried swap finishes and the backup restores the original.
use SiteCourier\Db;
use SiteCourier\Backups;
global $wpdb;
$key  = 'zcrash';
$mode = $args[0] ?? '';
$opt  = $wpdb->options;

if ( 'kill' === $mode ) {
	Db::drop_key_tables( $key, 'tb' );
	update_option( 'sc_crash_marker', 'before', false );
	file_put_contents( WP_CONTENT_DIR . '/sc-crash-keys', wp_json_encode( array( get_option( 'sitecourier_site_key' ), get_option( 'sitecourier_env_id' ) ) ) );
	$tmp = Db::key_table( 't', $key, 'options' );
	$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i LIKE %i', $tmp, $opt ) );
	$wpdb->query( $wpdb->prepare( 'INSERT INTO %i SELECT * FROM %i WHERE option_name NOT LIKE %s', $tmp, $opt, 'sitecourier\_%' ) );
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s', $tmp, 'after', 'sc_crash_marker' ) );
	$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $tmp ) );
	file_put_contents( WP_CONTENT_DIR . '/sc-crash-count', (string) $count );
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
	Db::swap( $key, array( 'options' ), array( 'options' => $count ) );
	echo "FAIL  swap finished; the kill hook never fired\n";
}

if ( 'check' === $mode ) {
	wp_delete_file( ABSPATH . '.maintenance' ); // Left by the killed process, as after a real crash.
	wp_cache_flush();
	list( $site_key, $env_id ) = json_decode( file_get_contents( WP_CONTENT_DIR . '/sc-crash-keys' ), true );
	$live_key = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $opt, 'sitecourier_site_key' ) );
	$live_env = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $opt, 'sitecourier_env_id' ) );
	echo ( $live_key === $site_key && '' !== (string) $site_key ? 'PASS' : 'FAIL' ) . "  site key survived the crash\n";
	echo ( $live_env === $env_id ? 'PASS' : 'FAIL' ) . "  environment id survived the crash\n";
	echo ( 'after' === $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $opt, 'sc_crash_marker' ) ) ? 'PASS' : 'FAIL' ) . "  the swap itself happened\n";
	$count = (int) file_get_contents( WP_CONTENT_DIR . '/sc-crash-count' );
	try {
		$r = Db::swap( $key, array( 'options' ), array( 'options' => $count ) );
		echo ( Db::key_table( 'b', $key, 'options' ) === $r['tables']['options']['backup'] ? 'PASS' : 'FAIL' ) . "  retried swap finishes and names the backup\n";
		$id = Backups::record( $key, 'pre-migration', 'swap crash test', $r['tables'], $r['verified'] );
		echo ( $id > 0 && ! $r['verified'] ? 'PASS' : 'FAIL' ) . "  backup recorded, not claimed verified\n";
		Db::restore( $r['tables'], 'zcrsh2' );
		wp_cache_flush();
		echo ( 'before' === get_option( 'sc_crash_marker' ) && get_option( 'sitecourier_site_key' ) === $site_key ? 'PASS' : 'FAIL' ) . "  rollback restores the original with the same keys\n";
		$wpdb->delete( $wpdb->prefix . 'sitecourier_backups', array( 'id' => $id ) );
	} catch ( \Throwable $e ) {
		echo 'FAIL  retried swap threw: ' . $e->getMessage() . "\n";
	}
	Db::drop_key_tables( $key, 'tb' );
	Db::drop_key_tables( 'zcrsh2', 'tb' );
	delete_option( 'sc_crash_marker' );
	wp_delete_file( WP_CONTENT_DIR . '/sc-crash-keys' );
	wp_delete_file( WP_CONTENT_DIR . '/sc-crash-count' );
}
