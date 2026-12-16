<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// Hostile backup zips through the real import job: traversal, absolute paths, symlinks, PHP files, injected
// schema, lying entry sizes and a declared size too big for the disk. Import only creates a backup record;
// nothing live is touched. Run on site A: wp eval-file .../tests/e2e/archive_attacks.php
use SiteCourier\Jobs;
use SiteCourier\Storage;
use SiteCourier\Backups;

global $wpdb;
$GLOBALS['sc_pass'] = 0;
$GLOBALS['sc_fail'] = 0;
function sc_ok( $label, $ok, $detail = '' ) {
	$GLOBALS[ $ok ? 'sc_pass' : 'sc_fail' ]++;
	echo ( $ok ? 'PASS' : 'FAIL' ) . "  $label" . ( $ok || '' === $detail ? '' : "  -- $detail" ) . "\n";
}
/** Build a zip from [name => content] (+ optional per-entry callback), import it, return the finished job. */
function sc_import( array $entries, array $tables = array(), $tweak = null ) {
	$k   = strtolower( wp_generate_password( 6, false ) );
	$dir = Storage::path( 'work', $k );
	$zp  = "$dir/import.zip";
	$z   = new ZipArchive();
	$z->open( $zp, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	$z->addFromString( 'manifest.json', wp_json_encode( array( 'format' => 1, 'site' => 'https://evil.example', 'tables' => $tables ) ) );
	foreach ( $entries as $name => $data ) {
		$z->addFromString( $name, $data );
	}
	if ( $tweak ) {
		$tweak( $z );
	}
	$z->close();
	$j = Jobs::create( array( 'type' => 'import', 'upload' => $k ) );
	for ( $i = 0; $i < 400 && ! in_array( $j['status'], array( 'completed', 'failed', 'cancelled' ), true ); $i++ ) {
		$j = Jobs::step( $j['id'] );
	}
	return $j;
}
/** Every regular file and link under $dir, relative. */
function sc_tree( $dir ) {
	$out = array();
	if ( ! is_dir( $dir ) ) {
		return $out;
	}
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $f ) {
		$out[ substr( $f->getPathname(), strlen( $dir ) + 1 ) ] = is_link( $f->getPathname() ) ? 'link' : 'file';
	}
	return $out;
}
$canaries = array( WP_CONTENT_DIR . '/evil.php', ABSPATH . 'evil.php', '/tmp/evil.php', WP_CONTENT_DIR . '/uploads/evil.php', dirname( ABSPATH ) . '/evil.php' );
foreach ( $canaries as $c ) {
	@unlink( $c );
}

// 1. Paths: traversal and absolute names are skipped; normal files are stored non-executable.
$j    = sc_import(
	array(
		'files/content/../../evil.php'       => '<?php echo 1;',
		'files/uploads/a/../../../evil.php'  => '<?php echo 1;',
		'files/uploads//tmp/evil.php'        => '<?php echo 1;',
		'files/uploads/..'                   => 'x',
		"files/uploads/ctl\x01name.txt"      => 'x',
		'files/uploads/ok/shell.php'         => '<?php echo 1;',
		'files/uploads/ok/.htaccess'         => 'Options +ExecCGI',
		'files/nosuchroot/x.txt'             => 'x',
		'../../evil.php'                     => '<?php echo 1;',
	)
);
$bdir = Storage::path( 'backup', $j['job_key'] );
$tree = sc_tree( $bdir );
sc_ok( 'path archive imports (bad entries skipped, not fatal)', 'completed' === $j['status'], (string) ( $j['error'] ?? '' ) );
foreach ( $canaries as $c ) {
	sc_ok( 'nothing written at ' . str_replace( ABSPATH, '/', $c ), ! file_exists( $c ) );
}
sc_ok( 'only the three good files extracted', 3 === count( $tree ), wp_json_encode( $tree ) ); // ZipArchive decodes non-UTF-8 names as CP437, so \x01 arrives as a printable glyph.
sc_ok( 'no control characters in stored names', ! preg_grep( '/[\x00-\x1f\x7f]/', array_keys( $tree ) ), wp_json_encode( $tree ) );
$exec = array_filter( array_keys( $tree ), static function ( $n ) { return (bool) preg_match( '/\.(php\d?|phtml|phar)$|(^|\/)\.htaccess$/i', $n ); } );
sc_ok( 'stored names are not executable (.php/.htaccess renamed)', ! $exec, wp_json_encode( $tree ) );
sc_ok( 'traversal entries reported as skipped', count( (array) ( $j['report']['skipped'] ?? array() ) ) >= 3, wp_json_encode( $j['report']['skipped'] ?? null ) );

// 2. Symlink entry: extracted as a plain file holding the target text, never as a link.
$j    = sc_import(
	array( 'files/uploads/link' => '/etc/passwd' ),
	array(),
	static function ( ZipArchive $z ) {
		$z->setExternalAttributesName( 'files/uploads/link', ZipArchive::OPSYS_UNIX, ( 0120777 ) << 16 );
	}
);
$tree = sc_tree( Storage::path( 'backup', $j['job_key'] ) );
sc_ok( 'symlink entry imports as data', 'completed' === $j['status'], (string) ( $j['error'] ?? '' ) );
sc_ok( 'no symlink created', ! in_array( 'link', $tree, true ) && 1 === count( $tree ), wp_json_encode( $tree ) );

// 3. Injected schema (the 0.3.1 report): refused, no stray table.
$before = (array) $wpdb->get_col( 'SHOW TABLES' );
$schema = array(
	'columns' => array( array( 'name' => 'a', 'type' => "enum('x\\',1);CREATE TABLE sc_pwned (i int);-- ')", 'null' => true, 'default' => null ) ),
	'keys'    => array(),
);
$j      = sc_import( array( 'db/x_evil.schema.json' => wp_json_encode( $schema ), 'db/x_evil.jsonl' => '' ), array( 'x_evil' => 0 ) );
sc_ok( 'injected schema: import fails', 'failed' === $j['status'], $j['status'] . ' ' . ( $j['error'] ?? '' ) );
sc_ok( 'injected schema: no new tables', array() === array_values( array_diff( (array) $wpdb->get_col( 'SHOW TABLES' ), $before ) ), wp_json_encode( array_diff( (array) $wpdb->get_col( 'SHOW TABLES' ), $before ) ) );

// 4. Lying entry size: more data than the central directory declares is refused, not extracted unbounded.
$k   = strtolower( wp_generate_password( 6, false ) );
$zp  = Storage::path( 'work', $k ) . '/import.zip';
$z   = new ZipArchive();
$z->open( $zp, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$z->addFromString( 'manifest.json', wp_json_encode( array( 'format' => 1, 'tables' => array() ) ) );
$z->addFromString( 'files/uploads/big.txt', str_repeat( 'A', 100000 ) );
$z->setCompressionName( 'files/uploads/big.txt', ZipArchive::CM_STORE );
$z->close();
$raw = file_get_contents( $zp );
$at  = 0;
while ( false !== ( $p = strpos( $raw, "PK\x01\x02", $at ) ) ) { // Central directory: uncompressed size at +24.
	if ( false !== strpos( substr( $raw, $p + 46, 30 ), 'big.txt' ) ) {
		$raw = substr_replace( $raw, pack( 'V', 10 ), $p + 24, 4 );
	}
	$at = $p + 4;
}
file_put_contents( $zp, $raw );
$j = Jobs::create( array( 'type' => 'import', 'upload' => $k ) );
for ( $i = 0; $i < 100 && ! in_array( $j['status'], array( 'completed', 'failed', 'cancelled' ), true ); $i++ ) {
	$j = Jobs::step( $j['id'] );
}
$big = Storage::path( 'backup', $j['job_key'] ) . '/uploads/big%2Etxt.sc';
sc_ok( 'lying size: refused', 'failed' === $j['status'], $j['status'] . ' ' . ( $j['error'] ?? '' ) );
sc_ok( 'lying size: at most declared+1 bytes written', ! file_exists( $big ) || filesize( $big ) <= 11, file_exists( $big ) ? (string) filesize( $big ) : '' );

// 5. Declared size larger than the free disk: refused before anything is extracted.
$free = Storage::free_space();
if ( null === $free ) {
	echo "SKIP  declared-size check (free space unknown here)\n";
} else {
	$n   = (int) ceil( ( $free + 128 * MB_IN_BYTES ) / 0xFFFFFF00 ) + 1;
	$k   = strtolower( wp_generate_password( 6, false ) );
	$zp  = Storage::path( 'work', $k ) . '/import.zip';
	$z   = new ZipArchive();
	$z->open( $zp, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	$z->addFromString( 'manifest.json', wp_json_encode( array( 'format' => 1, 'tables' => array() ) ) );
	for ( $i = 0; $i < $n; $i++ ) {
		$z->addFromString( "files/uploads/bomb$i.bin", 'x' );
		$z->setCompressionName( "files/uploads/bomb$i.bin", ZipArchive::CM_STORE );
	}
	$z->close();
	$raw = file_get_contents( $zp );
	$at  = 0;
	while ( false !== ( $p = strpos( $raw, "PK\x01\x02", $at ) ) ) {
		if ( false !== strpos( substr( $raw, $p + 46, 40 ), 'bomb' ) ) {
			$raw = substr_replace( $raw, pack( 'V', 0xFFFFFF00 ), $p + 24, 4 );
		}
		$at = $p + 4;
	}
	file_put_contents( $zp, $raw );
	$j = Jobs::create( array( 'type' => 'import', 'upload' => $k ) );
	for ( $i = 0; $i < 20 && ! in_array( $j['status'], array( 'completed', 'failed', 'cancelled' ), true ); $i++ ) {
		$j = Jobs::step( $j['id'] );
	}
	sc_ok( "declared size over free disk ($n entries x 4 GB): refused", 'failed' === $j['status'] && false !== stripos( (string) $j['error'], 'disk space' ), $j['status'] . ' ' . ( $j['error'] ?? '' ) );
	sc_ok( 'declared size over free disk: nothing extracted', array() === sc_tree( Storage::path( 'backup', $j['job_key'] ) ) );
}

// 6. A staged file never replaces a directory (WP_Filesystem::move() would delete the directory recursively).
$k   = strtolower( wp_generate_password( 6, false ) );
$tmp = Storage::path( 'work', $k );
wp_mkdir_p( "$tmp/target/keep" );
file_put_contents( "$tmp/target/keep/data.txt", 'keep' );
file_put_contents( "$tmp/staged", 'x' );
try {
	SiteCourier\Files::move( "$tmp/staged", "$tmp/target" );
	sc_ok( 'file over a directory: refused', false, 'moved' );
} catch ( RuntimeException $e ) {
	sc_ok( 'file over a directory: refused', true );
}
sc_ok( 'file over a directory: directory intact', 'keep' === @file_get_contents( "$tmp/target/keep/data.txt" ) );
symlink( "$tmp/target", "$tmp/link" );
SiteCourier\Files::move( "$tmp/staged", "$tmp/link" );
sc_ok( 'file over a link to a directory: link replaced, directory intact', ! is_link( "$tmp/link" ) && 'x' === @file_get_contents( "$tmp/link" ) && 'keep' === @file_get_contents( "$tmp/target/keep/data.txt" ) );
Storage::remove( 'work', $k );

echo "\n{$GLOBALS['sc_pass']} passed, {$GLOBALS['sc_fail']} failed\n";
