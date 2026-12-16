<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// Hostile archive/peer schemas against the DDL builder, under the default sql_mode and NO_BACKSLASH_ESCAPES.
// Run on either site: wp eval-file .../tests/e2e/ddl.php
use SiteCourier\Db;

global $wpdb;
$GLOBALS['sc_pass'] = 0;
$GLOBALS['sc_fail'] = 0;
function sc_ok( $label, $ok, $detail = '' ) {
	$GLOBALS[ $ok ? 'sc_pass' : 'sc_fail' ]++;
	echo ( $ok ? 'PASS' : 'FAIL' ) . "  $label" . ( $ok || '' === $detail ? '' : "  -- $detail" ) . "\n";
}
function sc_tables() {
	global $wpdb;
	return (array) $wpdb->get_col( 'SHOW TABLES' );
}
function sc_cols( $t ) {
	global $wpdb;
	return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT COLUMN_NAME, COLUMN_TYPE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION', $t ), ARRAY_A );
}
/** Try to build $schema into table sftddltst_x. Returns [refused(bool), columns|null, error]. */
function sc_try( array $schema ) {
	global $wpdb;
	$t = 'sftddltst_x';
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $t ) );
	$err = '';
	try {
		if ( method_exists( 'SiteCourier\Db', 'create_table' ) ) {
			$ok = Db::create_table( $t, $schema );
		} else { // 0.3.1
			$ok = false !== $wpdb->query( Db::build_create( $t, $schema ) );
		}
		$err = $wpdb->last_error;
	} catch ( \Throwable $e ) {
		$ok  = false;
		$err = $e->getMessage();
	}
	$cols = $ok && Db::table_exists( $t ) ? sc_cols( $t ) : null;
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $t ) );
	return array( ! $ok, $cols, $err );
}
$col = static function ( $name, $type, array $extra = array() ) {
	return $extra + array( 'name' => $name, 'type' => $type, 'collation' => null, 'nullable' => true, 'default' => null, 'auto' => false, 'on_update' => false, 'generated' => false );
};
$one = static function ( array $c, array $more = array() ) {
	return $more + array( 'suffix' => 'x', 'columns' => array( $c ), 'indexes' => array(), 'fks' => array(), 'engine' => 'InnoDB', 'collation' => 'utf8mb4_unicode_ci' );
};

// Must be refused (no table, no extra statement).
$refuse = array(
	'enum with backslash-escaped quote (reported)' => $one( $col( 'a', "enum('x\\', b int, c enum(','y')" ) ),
	'enum with backslash before closing quote'      => $one( $col( 'a', "enum('x\\','y')" ) ),
	'enum value with NUL'                           => $one( $col( 'a', "enum('x\0y','z')" ) ),
	'enum value with newline'                       => $one( $col( 'a', "enum('x\ny')" ) ),
	'enum with 2000 values'                         => $one( $col( 'a', 'enum(' . implode( ',', array_map( function ( $i ) { return "'v$i'"; }, range( 1, 2000 ) ) ) . ')' ) ),
	'set with 65 values'                            => $one( $col( 'a', 'set(' . implode( ',', array_map( function ( $i ) { return "'v$i'"; }, range( 1, 65 ) ) ) . ')' ) ),
	'enum trailing garbage'                         => $one( $col( 'a', "enum('x') NOT NULL, b int" ) ),
	'backtick in column name'                       => $one( $col( 'a`b', 'int' ) ),
	'comment /* in type'                            => $one( $col( 'a', 'int /* x */' ) ),
	'comment -- in type'                            => $one( $col( 'a', "int -- x\n" ) ),
	'statement ; in type'                           => $one( $col( 'a', 'int); DROP TABLE sfcanary; --' ) ),
	'charset clause in type'                        => $one( $col( 'a', 'varchar(10) CHARACTER SET latin1' ) ),
	'generated column'                              => $one( $col( 'a', 'int', array( 'generated' => true ) ) ),
	'default expression injection'                  => $one( $col( 'a', 'datetime', array( 'default' => array( 'expr' => 'CURRENT_TIMESTAMP, b int' ) ) ) ),
	'bad index name'                                => $one( $col( 'a', 'int' ), array( 'indexes' => array( array( 'name' => 'k`x', 'unique' => false, 'type' => 'BTREE', 'cols' => array( array( 'a', null ) ) ) ) ) ),
	'index on unknown column'                       => $one( $col( 'a', 'int' ), array( 'indexes' => array( array( 'name' => 'k', 'unique' => false, 'type' => 'BTREE', 'cols' => array( array( 'zz', null ) ) ) ) ) ),
);
// Must be accepted with exactly these values (no injection, nothing lost).
$keep = array(
	'unicode quote in enum kept'    => array( $one( $col( 'a', "enum('it’s','b')" ) ), "enum('it’s','b')", null ),
	'doubled quote in enum kept'    => array( $one( $col( 'a', "enum('it''s','b')" ) ), "enum('it''s','b')", null ),
	'uppercase enum values kept'    => array( $one( $col( 'a', "ENUM('Yes','No')" ) ), "enum('Yes','No')", null ),
	'default with quote+backslash'  => array( $one( $col( 'a', 'varchar(100)', array( 'default' => array( 'value' => "x\\'); DROP TABLE sfcanary; --" ) ) ) ), 'varchar(100)', "x\\'); DROP TABLE sfcanary; --" ),
	'hostile table collation mapped' => array( $one( $col( 'a', 'int' ), array( 'collation' => 'utf8mb4_bin; DROP TABLE sfcanary', 'engine' => 'InnoDB DATA DIRECTORY=/tmp' ) ), 'int(11)', null ),
	'unsigned zerofill int'         => array( $one( $col( 'a', 'int(10) unsigned zerofill' ) ), 'int(10) unsigned zerofill', null ),
	'decimal(10,2)'                 => array( $one( $col( 'a', 'decimal(10,2) unsigned' ) ), 'decimal(10,2) unsigned', null ),
);

$modes = array( 'default' => '', 'NO_BACKSLASH_ESCAPES' => 'NO_BACKSLASH_ESCAPES' );
$orig  = $wpdb->get_var( 'SELECT @@SESSION.sql_mode' );
$wpdb->query( 'CREATE TABLE IF NOT EXISTS sfcanary (i int)' );
foreach ( $modes as $mname => $mode ) {
	$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $mode ) );
	$before = sc_tables();
	foreach ( $refuse as $label => $schema ) {
		list( $refused, $cols, $err ) = sc_try( $schema );
		sc_ok( "[$mname] refused: $label", $refused, 'created columns: ' . wp_json_encode( $cols ) );
	}
	foreach ( $keep as $label => $case ) {
		list( $schema, $want_type, $want_default ) = $case;
		list( $refused, $cols, $err )              = sc_try( $schema );
		$type = $cols ? strtolower( $cols[0]['COLUMN_TYPE'] ) : null;
		$def  = $cols ? $cols[0]['COLUMN_DEFAULT'] : null;
		if ( null !== $def && preg_match( "/^'(.*)'$/s", $def, $m ) ) { // MariaDB quotes string defaults.
			$def = str_replace( "''", "'", $m[1] );
			$def = str_replace( '\\\\', '\\', $def );
		}
		$ok = ! $refused && 1 === count( $cols ) && ( strtolower( $want_type ) === $type || ( 'int(11)' === $want_type && 'int' === $type ) ) && ( null === $want_default || $want_default === $def );
		sc_ok( "[$mname] kept exactly: $label", $ok, wp_json_encode( array( 'err' => $err, 'cols' => $cols ) ) );
	}
	$after = sc_tables();
	sc_ok( "[$mname] canary table intact", in_array( 'sfcanary', $after, true ) );
	sc_ok( "[$mname] no extra tables created", ! array_diff( $after, $before ), wp_json_encode( array_values( array_diff( $after, $before ) ) ) );
}
$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', (string) $orig ) );

// Round trip of real tables (what 0.3.1 peers and archives send): schema() -> create -> identical columns and indexes.
foreach ( array( 'posts', 'options', 'postmeta', 'users', 'comments', 'term_relationships' ) as $s ) {
	$schema = Db::schema( $s, false );
	$t      = 'sftddltst_' . $s;
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $t ) );
	try {
		$ok = method_exists( 'SiteCourier\Db', 'create_table' ) ? Db::create_table( $t, $schema ) : false !== $wpdb->query( Db::build_create( $t, $schema ) );
	} catch ( \Throwable $e ) {
		$ok = false;
	}
	$same = $ok && Db::schema( $s, false, $t )['columns'] === $schema['columns'] && Db::schema( $s, false, $t )['indexes'] === $schema['indexes'];
	sc_ok( "round trip keeps $s schema identical", $same, $wpdb->last_error );
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $t ) );
}
$wpdb->query( 'DROP TABLE IF EXISTS sfcanary' );
echo "{$GLOBALS['sc_pass']} passed, {$GLOBALS['sc_fail']} failed\n";
