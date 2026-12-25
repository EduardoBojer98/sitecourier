<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// Fixtures for order_checks.sh: wp eval-file order_fixture.php <action> [args]. With WooCommerce active (throwaway stack
// only) orders are made by WooCommerce itself, else as plain rows. Refuses a site with orders it did not make.
global $wpdb;
$hpos = $wpdb->prefix . 'wc_orders';
$wc   = class_exists( 'WooCommerce' );
$has  = (bool) $wpdb->get_var( "SHOW TABLES LIKE '$hpos'" );
if ( ! get_option( 'sc_order_fixture' ) && ( $wc || $has || $wpdb->get_var( "SELECT 1 FROM $wpdb->posts WHERE post_type = 'shop_order' LIMIT 1" ) ) ) {
	echo "REFUSED: this site has WooCommerce data the test did not make.\n";
	exit( 1 );
}
$rows = static function () use ( $wpdb, $hpos, $has ) {
	$wpdb->query( "DELETE FROM $wpdb->posts WHERE post_type IN ('shop_order','shop_order_refund','shop_order_placehold')" );
	$has && $wpdb->query( "DELETE FROM $hpos" );
};
switch ( $args[0] ) {
	case 'mode': // mode <hpos|posts>: the storage in use. The wc_orders table exists either way, as on a real store.
		update_option( 'sc_order_fixture', 1 );
		$rows();
		if ( ! $wc && ! $has ) {
			$wpdb->query( "CREATE TABLE $hpos (id bigint unsigned NOT NULL PRIMARY KEY, status varchar(20) NULL, type varchar(20) NULL, date_created_gmt datetime NULL)" );
		}
		update_option( 'woocommerce_custom_orders_table_enabled', 'hpos' === $args[1] ? 'yes' : 'no' );
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		break;
	case 'orders': // orders [date,date...]: these orders, plus a newer refund, trashed order and draft that must not count.
		$rows();
		$list = array();
		foreach ( array_filter( explode( ',', $args[1] ?? '' ) ) as $d ) {
			$list[] = array( 'shop_order', 'wc-processing', $d . ' 10:00:00' );
		}
		if ( $list ) {
			array_push( $list, array( 'shop_order_refund', 'wc-completed', '2026-11-01 10:00:00' ), array( 'shop_order', 'trash', '2026-11-02 10:00:00' ), array( 'shop_order', 'wc-checkout-draft', '2026-11-03 10:00:00' ) );
		}
		$on = 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' );
		foreach ( $list as $i => list( $type, $status, $date ) ) {
			if ( $wc && 'shop_order' === $type ) {
				$o = wc_create_order();
				$o->set_date_created( strtotime( $date . ' UTC' ) );
				$o->set_status( 'trash' === $status ? 'processing' : substr( $status, 3 ) );
				$o->save();
				'trash' === $status && $o->delete( false );
				$parent = $parent ?? $o->get_id();
			} elseif ( $wc ) {
				$r = wc_create_refund( array( 'order_id' => $parent, 'amount' => 0 ) );
				if ( is_wp_error( $r ) ) {
					echo 'refund: ' . $r->get_error_message() . "\n";
				} else {
					$r->set_date_created( strtotime( $date . ' UTC' ) );
					$r->save();
				}
			} elseif ( $on ) {
				$wpdb->insert( $hpos, array( 'id' => 900000 + $i, 'status' => $status, 'type' => $type, 'date_created_gmt' => $date ) );
			} else {
				$wpdb->insert( $wpdb->posts, array( 'post_title' => 'SC order fixture', 'post_type' => $type, 'post_status' => $status, 'post_date' => $date, 'post_date_gmt' => $date, 'post_modified' => $date, 'post_modified_gmt' => $date, 'post_content' => '', 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '' ) );
			}
		}
		echo 'rows:' . $wpdb->get_var( $on ? "SELECT COUNT(*) FROM $hpos" : "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type LIKE 'shop_order%'" );
		break;
	case 'off':
		$rows();
		if ( ! $wc ) {
			$wpdb->query( "DROP TABLE IF EXISTS $hpos" );
			delete_option( 'woocommerce_custom_orders_table_enabled' );
			delete_option( 'woocommerce_custom_orders_table_data_sync_enabled' );
			delete_option( 'sc_order_fixture' );
		}
		$wpdb->query( "DELETE FROM $wpdb->postmeta WHERE meta_key = 'sc_broken_serialized'" );
		break;
	case 'broken': // An unparseable and a valid serialized value among the first rows of postmeta (the preview reads 200).
		$ids = array_map( 'intval', $wpdb->get_col( "SELECT meta_id FROM $wpdb->postmeta ORDER BY meta_id LIMIT 150" ) );
		$gap = array_values( array_diff( range( 1, 152 ), $ids ) );
		$wpdb->insert( $wpdb->postmeta, array( 'meta_id' => $gap[1], 'post_id' => 1, 'meta_key' => 'sc_broken_serialized', 'meta_value' => serialize( array( home_url(), 'http://localhost:8082/x' ) ) ) ); // localhost: how the browser tests open site B.
		echo $wpdb->insert( $wpdb->postmeta, array( 'meta_id' => $gap[0], 'post_id' => 1, 'meta_key' => 'sc_broken_serialized', 'meta_value' => 'a:1:{s:1:"u";s:99:"' . home_url() . '";}' ) ) ? 'ok' : $wpdb->last_error;
		break;
	case 'nomu': // Remove an empty mu-plugins folder (never one with files).
		echo is_dir( WPMU_PLUGIN_DIR ) ? ( rmdir( WPMU_PLUGIN_DIR ) ? 'removed' : 'kept' ) : 'absent';
		break;
	case 'mu':
		wp_mkdir_p( WPMU_PLUGIN_DIR );
		break;
	case 'snap': // Fingerprint of everything a migration could change: tables, options, wp-content (names, modes, times, sizes).
		$h = hash_init( 'sha256' );
		$n = 0;
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) as $t ) {
			if ( ! preg_match( '/sitecourier_|actionscheduler_/', $t ) && $t !== $wpdb->options ) { // WooCommerce's own job queue moves on any page request.
				hash_update( $h, wp_json_encode( $wpdb->get_row( "CHECKSUM TABLE `$t`", ARRAY_N ) ) );
				++$n;
			}
		}
		hash_update( $h, wp_json_encode( $wpdb->get_results( "SELECT option_name, option_value FROM $wpdb->options WHERE option_name NOT LIKE '%transient%' AND option_name NOT LIKE 'sitecourier%' AND option_name NOT LIKE 'action\_scheduler\_%' AND option_name <> 'cron' ORDER BY option_name", ARRAY_N ) ) );
		$skip = '#/(plugins/sitecourier|debug\.log|(sitecourier|siteferry)-storage-[^/]+)(/|$)#';
		$list = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( WP_CONTENT_DIR, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST ) as $f ) {
			if ( ! preg_match( $skip, $f->getPathname() ) ) {
				$list[] = array( $f->getPathname(), $f->getPerms(), $f->getMTime(), $f->isDir() ? 0 : $f->getSize() );
			}
		}
		sort( $list );
		hash_update( $h, wp_json_encode( $list ) );
		echo "$n tables, " . count( $list ) . ' paths, ' . substr( hash_final( $h ), 0, 16 );
		break;
}
