<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// Run on B (env 1 = A). Usage: wp eval-file sync_safety.php <slash|cap|nocap>
use SiteCourier\Sync;
global $wpdb;
$mode = $args[0] ?? '';

if ( 'slash' === $mode ) { // A post whose content has backslashes must arrive byte-for-byte.
	$content = '<!-- wp:paragraph {"x":"\u003cb\u003e"} --><p>C:\path\to "q" \\ end</p><!-- /wp:paragraph -->';
	foreach ( get_posts( array( 'name' => 'sc-slash', 'post_type' => 'post', 'post_status' => 'any', 'numberposts' => -1 ) ) as $p ) {
		wp_delete_post( $p->ID, true );
	}
	wp_insert_post( wp_slash( array( 'post_title' => 'SC slash', 'post_name' => 'sc-slash', 'post_status' => 'publish', 'post_content' => $content ) ) );
	echo ( get_page_by_path( 'sc-slash', OBJECT, 'post' )->post_content === $content ? 'PASS' : 'FAIL' ) . "  fixture stored intact on B\n";
	$r    = Sync::scan( 1, 'push', array( 'post' ) );
	$keys = wp_list_pluck( $r['items'], 'action', 'key' );
	Sync::apply( 1, 'push', $r['token'], array( array( 'key' => 'sc-slash|post', 'action' => 'conflict' === ( $keys['sc-slash|post'] ?? '' ) ? 'update' : ( $keys['sc-slash|post'] ?? 'create' ) ) ), $r['confirm_host'] );
	echo 'MD5 ' . md5( $content ) . "\n";
	$r = Sync::scan( 1, 'push', array( 'post' ) );
	echo ( isset( wp_list_pluck( $r['items'], 'action', 'key' )['sc-slash|post'] ) ? 'FAIL' : 'PASS' ) . "  in sync after apply (same hash on both sides)\n";
}

if ( 'cap' === $mode || 'nocap' === $mode ) { // A truncated source list must not produce delete proposals.
	$base                  = (array) get_option( 'sitecourier_sync2_1_push', array() );
	$base['sc-ghost|post'] = array( 'x', 'y' );
	update_option( 'sitecourier_sync2_1_push', $base, false );
	if ( 'cap' === $mode ) {
		$now = current_time( 'mysql', true );
		for ( $i = 0; $i < Sync::INDEX_CAP; $i += 500 ) {
			$rows = array();
			for ( $j = $i; $j < $i + 500; $j++ ) {
				$rows[] = $wpdb->prepare( '(%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)', 'sc-bulk-' . $j, 'SC bulk', '', '', '', 'draft', 'post', $now, $now, $now );
			}
			$wpdb->query( "INSERT INTO {$wpdb->posts} (post_name,post_title,post_content,post_excerpt,to_ping,post_status,post_type,post_date_gmt,post_modified_gmt,post_modified) VALUES " . implode( ',', $rows ) ); // phpcs:ignore -- test fixture
		}
	}
	$r       = Sync::scan( 1, 'push', array( 'post' ) );
	$actions = wp_list_pluck( $r['items'], 'action', 'key' );
	$ghost   = $actions['sc-ghost|post'] ?? 'none';
	if ( 'cap' === $mode ) {
		echo ( 'none' === $ghost ? 'PASS' : 'FAIL' ) . "  no delete proposed from a cut source list (got: $ghost)\n";
		echo ( ! empty( $r['warnings'] ) ? 'PASS' : 'FAIL' ) . "  warning shown for the cut list\n";
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_name LIKE 'sc-bulk-%'" ); // phpcs:ignore -- test fixture
	} else {
		echo ( 'delete' === $ghost ? 'PASS' : 'FAIL' ) . "  control: delete still proposed from a complete list (got: $ghost)\n";
		echo ( empty( $r['warnings'] ) ? 'PASS' : 'FAIL' ) . "  control: no warning for a complete list\n";
	}
	unset( $base['sc-ghost|post'] );
	update_option( 'sitecourier_sync2_1_push', $base, false );
}
