<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// Run on B: wp eval-file .../sync_v2.php <mode> — sync v2 (ADR-014), push B -> A against env 1. Driven by sync_v2.sh.
use SiteCourier\Sync;

$mode = $args[0] ?? '';
$ck   = static function ( $ok, $label ) {
	echo ( $ok ? 'PASS' : 'FAIL' ) . "  $label\n";
};
$mk   = static function ( $title, $name, $type = 'post', $parent = 0, $content = '' ) {
	return wp_insert_post( wp_slash( array( 'post_title' => $title, 'post_name' => $name, 'post_type' => $type, 'post_parent' => $parent, 'post_status' => 'publish', 'post_content' => $content ) ) );
};
$scan = static function () {
	$r  = Sync::scan( 1, 'push', array( 'post', 'page' ) );
	$by = array();
	foreach ( $r['items'] as $i ) {
		$by[ $i['key'] ] = $i;
	}
	return array( $r, $by );
};
$pick = static function ( array $by, array $keys, array $ack = array() ) {
	$out = array();
	foreach ( $keys as $k ) {
		if ( isset( $by[ $k ] ) ) {
			$out[] = array( 'key' => $k, 'action' => 'conflict' === $by[ $k ]['action'] ? 'update' : $by[ $k ]['action'], 'ack' => in_array( $k, $ack, true ) );
		}
	}
	return $out;
};

if ( 'setup' === $mode ) {
	$about   = $mk( 'SC2 About', 'sc2-about', 'page' );
	$careers = $mk( 'SC2 Careers', 'sc2-careers', 'page' );
	$mk( 'SC2 Team (about)', 'sc2-team', 'page', $about, 'about team' );
	$mk( 'SC2 Team (careers)', 'sc2-team', 'page', $careers, 'careers team' );
	$lonely = $mk( 'SC2 Lonely', 'sc2-lonely', 'page' );
	$mk( 'SC2 Kid', 'sc2-kid', 'page', $lonely );
	$t1 = $mk( 'SC2 Target', 'sc2-target', 'post', 0, 'v1' );
	$t2 = $mk( 'SC2 Target two', 'sc2-target-two' );
	$rel = $mk( 'SC2 Rel', 'sc2-rel' );
	update_post_meta( $rel, 'sc_related', (string) $t1 );
	update_post_meta( $rel, 'sc_list', array( (string) $t1, (string) $t2 ) ); // Stored like ACF relationship fields: a:2:{i:0;s:..:"<id>";...}.
	$un = $mk( 'SC2 Unmapped', 'sc2-unmapped' );
	update_post_meta( $un, 'sc_related', '999999' );
	$obj = $mk( 'SC2 Obj', 'sc2-obj' );
	global $wpdb;
	$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $obj, 'meta_key' => 'sc_obj', 'meta_value' => 'O:8:"stdClass":1:{s:1:"a";i:1;}' ) );
	update_post_meta( $obj, 'sc_plain', 'ok' );
	$mk( 'SC2 Dup', 'sc2-dup' );
	$acf = $mk( 'SC2 ACF', 'sc2-acf' ); // ACF stores the value plus "_<name>" = field key; types come from A's definitions.
	update_post_meta( $acf, 'sc2_rel', array( (string) $t2 ) );
	update_post_meta( $acf, '_sc2_rel', 'field_sc2rel' );
	update_post_meta( $acf, 'sc2_text', (string) $t2 );
	update_post_meta( $acf, '_sc2_text', 'field_sc2text' );
	echo "setup done\n";
}

if ( 'first' === $mode ) {
	list( $r, $by ) = $scan();
	$ck( 'create' === ( $by['sc2-about/sc2-team|page']['action'] ?? '' ) && 'create' === ( $by['sc2-careers/sc2-team|page']['action'] ?? '' ), 'two child pages with the same slug get separate path keys' );
	$ck( in_array( 'ID 999999 (no match possible)', $by['sc2-unmapped|post']['unmapped'] ?? array(), true ), 'scan reports the unmapped reference' );
	$ck( array() === ( $by['sc2-rel|post']['unmapped'] ?? array( 'x' ) ), 'references to posts in the same sync are not reported as unmapped' );
	$ck( array( 'sc_obj' ) === ( $by['sc2-obj|post']['objects'] ?? array() ), 'scan lists meta holding PHP objects' );
	$ck( 'ambiguous' === ( $by['sc2-dup|post']['action'] ?? '' ), 'a key held twice on the destination is ambiguous' );
	$keys = array( 'sc2-about|page', 'sc2-careers|page', 'sc2-about/sc2-team|page', 'sc2-careers/sc2-team|page', 'sc2-lonely/sc2-kid|page', 'sc2-target|post', 'sc2-target-two|post', 'sc2-rel|post', 'sc2-unmapped|post', 'sc2-obj|post', 'sc2-dup|post', 'sc2-acf|post' );
	$d    = Sync::apply( 1, 'push', $r['token'], $pick( $by, $keys ), $r['confirm_host'] );
	echo 'RESULT ' . wp_json_encode( $d ) . "\n";
	$ck( false !== strpos( $d['skipped']['sc2-unmapped|post'] ?? '', 'Unmapped' ), 'item with an unmapped reference is skipped without acknowledgement' );
	$ck( false !== strpos( $d['skipped']['sc2-lonely/sc2-kid|page'] ?? '', 'parent' ), 'child page whose parent is not synced is skipped' );
	$ck( array( 'sc_obj' ) === ( $d['objects']['sc2-obj|post'] ?? array() ), 'object meta reported as not copied' );
	$ck( $d['backup'] > 0, 'apply made a backup on the destination' );
	$ck( 9 === $d['created'], 'nine posts created (got ' . $d['created'] . ')' );
	echo 'SRCT2 ' . get_page_by_path( 'sc2-target-two', OBJECT, 'post' )->ID . "\n";
	echo 'BACKUP ' . $d['backup'] . "\n";

	list( $r, $by ) = $scan();
	$d = Sync::apply( 1, 'push', $r['token'], $pick( $by, array( 'sc2-unmapped|post' ), array( 'sc2-unmapped|post' ) ), $r['confirm_host'] );
	$ck( 1 === $d['created'] && array( 'sc_related' ) === ( $d['cleared']['sc2-unmapped|post'] ?? array() ), 'acknowledged item is created with the unmapped field cleared' );

	list( , $by ) = $scan();
	$left = array_intersect( array_keys( $by ), array( 'sc2-rel|post', 'sc2-target|post', 'sc2-about/sc2-team|page', 'sc2-careers/sc2-team|page', 'sc2-obj|post', 'sc2-unmapped|post' ) );
	$ck( ! $left, 'remapped posts compare equal afterwards (left: ' . implode( ',', $left ) . ')' );
}

if ( 'update' === $mode ) { // An update and a create in one apply; the .sh then restores the backup on A.
	$p = get_page_by_path( 'sc2-target', OBJECT, 'post' );
	wp_update_post( array( 'ID' => $p->ID, 'post_content' => 'v2' ) );
	$mk( 'SC2 Late', 'sc2-late' );
	list( $r, $by ) = $scan();
	$d = Sync::apply( 1, 'push', $r['token'], $pick( $by, array( 'sc2-target|post', 'sc2-late|post' ) ), $r['confirm_host'] );
	$ck( 1 === $d['created'] && 1 === $d['updated'], 'update apply ' . wp_json_encode( $d ) );
	echo 'BACKUP ' . $d['backup'] . "\n";
}

if ( 'kses' === $mode ) {
	$mk( 'SC2 Kses', 'sc2-kses', 'post', 0, 'hi<script>alert(1)</script>' );
	list( $r, $by ) = $scan();
	$d = Sync::apply( 1, 'push', $r['token'], $pick( $by, array( 'sc2-kses|post' ) ), $r['confirm_host'] );
	$ck( 1 === $d['created'], 'kses post created' );
}

if ( 'defer' === $mode ) { // A reference to a post created in the same apply, whose target is then skipped.
	$t3 = $mk( 'SC2 Target three', 'sc2-target-three' );
	update_post_meta( $t3, 'sc_related', '999998' ); // Unmapped, not acknowledged: the target is skipped.
	$r2 = $mk( 'SC2 Rel two', 'sc2-rel-two' );
	update_post_meta( $r2, 'sc_related', (string) $t3 );
	list( $r, $by ) = $scan();
	$d = Sync::apply( 1, 'push', $r['token'], $pick( $by, array( 'sc2-target-three|post', 'sc2-rel-two|post' ) ), $r['confirm_host'] );
	$ck( isset( $d['skipped']['sc2-target-three|post'] ), 'target with its own unmapped reference is skipped' );
	$ck( array( 'sc_related' ) === ( $d['cleared']['sc2-rel-two|post'] ?? array() ) && ! isset( $d['skipped']['sc2-rel-two|post'] ), 'post pointing at the skipped target is written once, reference cleared and reported' );
}

if ( 'trash' === $mode ) { // Parent and child deleted on the source: both go to Trash on A, whatever the order chosen.
	foreach ( array( 'sc2-about', 'sc2-about/sc2-team' ) as $path ) {
		wp_delete_post( get_page_by_path( $path, OBJECT, 'page' )->ID, true );
	}
	list( $r, $by ) = $scan();
	$d = Sync::apply( 1, 'push', $r['token'], $pick( $by, array( 'sc2-about|page', 'sc2-about/sc2-team|page' ) ), $r['confirm_host'] );
	$ck( 2 === $d['trashed'], 'parent and child both moved to Trash (' . $d['trashed'] . ')' );
}

if ( 'old' === $mode ) {
	try {
		Sync::op_put( array( 'v' => Sync::PROTOCOL, 'key' => 'sc2-x/sc2-bad|post', 'item' => array( 'post' => array( 'post_type' => 'post', 'post_name' => 'sc2-bad', 'post_title' => 'bad' ) ) ) );
		$ck( false, 'a path key on a non-hierarchical type is refused' );
	} catch ( \Exception $e ) {
		$ck( ! get_page_by_path( 'sc2-bad', OBJECT, 'post' ), 'a path key on a non-hierarchical type is refused' );
	}
	try {
		Sync::op_index( array( 'post_types' => array( 'post' ) ) );
		$ck( false, 'a 0.3.x-style call without protocol v2 is refused' );
	} catch ( \Exception $e ) {
		$ck( false !== strpos( $e->getMessage(), '0.4.0' ), 'a 0.3.x-style call without protocol v2 is refused' );
	}
}
