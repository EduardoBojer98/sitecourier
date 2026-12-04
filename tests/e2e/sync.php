<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// Run on B: wp eval-file .../sync.php — content sync push B -> A against env 1. Uses the 'post' type only.
use SiteCourier\Sync;
$r = Sync::scan( 1, 'push', array( 'post' ) );
$all = array_map( function ( $i ) { return array( 'key' => $i['key'], 'action' => 'conflict' === $i['action'] ? 'update' : $i['action'] ); }, $r['items'] );
Sync::apply( 1, 'push', $r['token'], $all, $r['confirm_host'] );
$r = Sync::scan( 1, 'push', array( 'post' ) );
echo ( 0 === count( $r['items'] ) ? 'PASS' : 'FAIL' ) . '  in sync after first apply (' . count( $r['items'] ) . " left)\n";
file_put_contents( '/tmp/sf-sync-stage', '1' );
