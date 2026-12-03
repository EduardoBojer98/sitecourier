<?php
use SiteFerry\Sync;
$r  = Sync::scan( 1, 'push', array( 'post' ) );
$by = array();
foreach ( $r['items'] as $i ) { $by[ $i['key'] ] = $i['action']; }
$exp = array( 'seed-post-2|post' => 'update', 'seed-post-4|post' => 'conflict', 'sync-new-on-b|post' => 'create', 'seed-post-5|post' => 'delete' );
foreach ( $exp as $k => $a ) {
	echo ( ( $by[ $k ] ?? 'none' ) === $a ? 'PASS' : 'FAIL' ) . "  $k -> " . ( $by[ $k ] ?? 'none' ) . " (want $a)\n";
}
echo ( ! isset( $by['seed-post-3|post'] ) ? 'PASS' : 'FAIL' ) . "  destination-only change left alone\n";
$done = Sync::apply( 1, 'push', $r['token'], array( array( 'key' => 'seed-post-2|post', 'action' => 'update' ), array( 'key' => 'sync-new-on-b|post', 'action' => 'create' ), array( 'key' => 'seed-post-5|post', 'action' => 'delete' ) ) );
echo ( 1 === $done['created'] && 1 === $done['updated'] && 1 === $done['trashed'] ? 'PASS' : 'FAIL' ) . '  applied ' . wp_json_encode( $done ) . "\n";
try { Sync::apply( 1, 'push', $r['token'], array() ); echo "FAIL  token reuse\n"; } catch ( Exception $e ) { echo "PASS  scan token is single-use\n"; }
