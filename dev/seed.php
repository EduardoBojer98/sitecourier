<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// Synthetic test content (run with: ./wp <site> eval-file /var/www/html/wp-content/plugins/sitecourier/dev/seed.php)
global $wpdb;
$home = home_url();
for ( $i = 1; $i <= 30; $i++ ) {
	$id = wp_insert_post( array( 'post_title' => "Seed post $i", 'post_status' => 'publish', 'post_content' => "Link <a href=\"$home/seed-$i/\">here</a> and image $home/wp-content/uploads/x.jpg" ) );
	update_post_meta( $id, 'seed_meta', array( 'url' => "$home/meta/$i", 'nested' => array( 'deep' => $home, 'n' => $i ) ) );
	update_post_meta( $id, 'seed_json', wp_json_encode( array( 'u' => "$home/json/$i" ) ) );
}
update_option( 'seed_option', array( 'home' => $home, 'list' => array( $home . '/a', 'ü' => 'Grüße ' . $home ) ) );
$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}seed_parent (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL DEFAULT 'x''y', bin VARBINARY(16) NULL, created TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, kind ENUM('a','b''c') DEFAULT 'a') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" );
$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}seed_child (pid INT UNSIGNED NOT NULL, k VARCHAR(20) NOT NULL, v LONGTEXT, PRIMARY KEY (pid,k), FOREIGN KEY (pid) REFERENCES {$wpdb->prefix}seed_parent(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" );
$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}seed_nopk (a VARCHAR(20), b TEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" );
for ( $i = 1; $i <= 2500; $i++ ) {
	$wpdb->insert( "{$wpdb->prefix}seed_parent", array( 'name' => "n$i", 'bin' => random_bytes( 16 ) ) );
	$wpdb->insert( "{$wpdb->prefix}seed_child", array( 'pid' => $wpdb->insert_id, 'k' => 'url', 'v' => serialize( array( 'u' => "$home/c/$i" ) ) ) );
}
for ( $i = 1; $i <= 50; $i++ ) {
	$wpdb->insert( "{$wpdb->prefix}seed_nopk", array( 'a' => "r$i", 'b' => "$home/nopk/$i" ) );
}
$up = wp_upload_dir();
wp_mkdir_p( $up['basedir'] . '/2026/12' );
for ( $i = 1; $i <= 40; $i++ ) {
	file_put_contents( $up['basedir'] . "/2026/12/file-$i.bin", random_bytes( 1000 * $i ) );
}
file_put_contents( $up['basedir'] . '/2026/12/big.bin', random_bytes( 9 * 1024 * 1024 ) );
echo "seeded\n";
