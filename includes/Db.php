<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * Database engine: structured schema export, DDL rebuilt from validated parts, keyset row paging,
 * temp-table import and atomic RENAME swap. Never executes SQL received from another site.
 */
class Db {
	const MAX_RESPONSE_BYTES = 3145728; // 3 MB of row data per page.

	private static function wpdb() {
		global $wpdb;
		return $wpdb;
	}

	public static function q( $ident ) {
		if ( ! Security::is_identifier( $ident ) ) {
			throw new \InvalidArgumentException( 'Invalid identifier.' );
		}
		return '`' . $ident . '`';
	}

	public static function is_mariadb() {
		return false !== stripos( (string) self::wpdb()->get_var( 'SELECT VERSION()' ), 'mariadb' );
	}

	/** Base tables of this site (by prefix), excluding SiteCourier's own tables. suffix => info. */
	public static function tables() {
		$w    = self::wpdb();
		$rows = $w->get_results(
			$w->prepare(
				'SELECT TABLE_NAME n, TABLE_ROWS r, DATA_LENGTH + INDEX_LENGTH s, ENGINE e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = %s AND TABLE_NAME LIKE %s ORDER BY TABLE_NAME',
				'BASE TABLE',
				$w->esc_like( $w->prefix ) . '%'
			),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $r ) {
			$suffix = substr( $r['n'], strlen( $w->prefix ) );
			if ( 0 === stripos( $suffix, 'sitecourier_' ) || ! self::is_own_table( $r['n'] ) ) {
				continue;
			}
			$out[ $suffix ] = array(
				'name'          => $r['n'],
				'rows_estimate' => (int) $r['r'],
				'bytes'         => (int) $r['s'],
				'engine'        => $r['e'],
			);
		}
		return $out;
	}

	/** @var string[]|null */
	private static $foreign;

	/**
	 * Prefixes of other WordPress installs in this database whose prefix starts with ours (wp_ vs wp_2_, wp_shop_,
	 * wp_site_2_): every longer prefix P for which both P.options and P.posts exist. Their tables are never ours.
	 */
	public static function foreign_prefixes() {
		if ( null === self::$foreign ) {
			$w     = self::wpdb();
			$names = array_flip( (array) $w->get_col( $w->prepare( 'SHOW TABLES LIKE %s', $w->esc_like( $w->prefix ) . '%' ) ) );
			self::$foreign = array();
			foreach ( array_keys( $names ) as $n ) {
				$p = substr( (string) $n, 0, -7 );
				if ( 'options' === substr( (string) $n, -7 ) && $p !== $w->prefix && 0 === strpos( $p, $w->prefix ) && isset( $names[ $p . 'posts' ] ) ) {
					self::$foreign[] = $p;
				}
			}
		}
		return self::$foreign;
	}

	/** Does physical table $name belong to this site: our prefix, a safe identifier, and not under another install's prefix? */
	public static function is_own_table( $name ) {
		$w = self::wpdb();
		if ( ! Security::is_identifier( $name ) || 0 !== strpos( $name, $w->prefix ) || strlen( $name ) === strlen( $w->prefix ) ) {
			return false;
		}
		foreach ( self::foreign_prefixes() as $p ) {
			if ( 0 === strpos( $name, $p ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Live table name for $suffix. The single gate for every rename into, or out of, a live table: refuses
	 * SiteCourier's own tables and any name that falls under another WordPress install's prefix.
	 */
	public static function live( $suffix ) {
		$w = self::wpdb();
		if ( ! is_string( $suffix ) || 0 === stripos( $suffix, 'sitecourier_' ) || ! self::is_own_table( $w->prefix . $suffix ) ) {
			throw new \InvalidArgumentException( 'Table ' . sanitize_key( (string) $suffix ) . ' does not belong to this site.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message goes to REST JSON or WP-CLI text; the admin UI renders it as text, so escaping here would corrupt output
		}
		return $w->prefix . $suffix;
	}

	public static function table_exists( $name ) {
		$w = self::wpdb();
		return (bool) $w->get_var( $w->prepare( 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $name ) );
	}

	public static function count( $name ) {
		return (int) self::wpdb()->get_var( 'SELECT COUNT(*) FROM ' . self::q( $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Rows that never leave the site: SiteCourier's own options (site key, pairing, storage name) and transients,
	 * plus what the user left out ($leave: skip_spam, skip_revisions, empty = table suffixes). Meta subqueries use this site's prefix.
	 */
	public static function own_rows_filter( $suffix, array $leave = array() ) {
		$px = self::wpdb()->prefix;
		$f  = array();
		if ( 'options' === $suffix ) {
			$f[] = "`option_name` NOT LIKE 'sitecourier\\_%' AND `option_name` NOT LIKE '\\_transient\\_%' AND `option_name` NOT LIKE '\\_site\\_transient\\_%'";
		}
		if ( in_array( $suffix, (array) ( $leave['empty'] ?? array() ), true ) ) {
			$f[] = '1 = 0';
		}
		if ( ! empty( $leave['skip_spam'] ) ) {
			'comments' === $suffix && $f[]    = "`comment_approved` <> 'spam'";
			'commentmeta' === $suffix && $f[] = '`comment_id` NOT IN (SELECT `comment_ID` FROM ' . self::q( $px . 'comments' ) . " WHERE `comment_approved` = 'spam')"; // phpcs:ignore WordPress.DB.PreparedSQL
		}
		if ( ! empty( $leave['skip_revisions'] ) ) {
			'posts' === $suffix && $f[]    = "`post_type` <> 'revision'";
			'postmeta' === $suffix && $f[] = '`post_id` NOT IN (SELECT `ID` FROM ' . self::q( $px . 'posts' ) . " WHERE `post_type` = 'revision')"; // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return implode( ' AND ', $f );
	}

	/** Structured, engine-neutral description of a table. */
	public static function schema( $suffix, $with_count = true, $table = null, array $leave = array() ) {
		$w     = self::wpdb();
		$name  = $table ? $table : $w->prefix . $suffix; // $table: a physical name such as a backup table.
		$maria = self::is_mariadb();
		$cols  = array();
		$meta  = $w->get_results( $w->prepare( 'SELECT COLUMN_NAME, COLUMN_TYPE, COLLATION_NAME, IS_NULLABLE, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION', $name ), ARRAY_A );
		if ( ! $meta ) {
			throw new \RuntimeException( 'Table not found.' );
		}
		foreach ( $meta as $c ) {
			$def   = $c['COLUMN_DEFAULT'];
			$extra = strtolower( (string) $c['EXTRA'] );
			if ( null === $def || ( $maria && 'NULL' === $def ) ) {
				$default = null;
			} elseif ( preg_match( '/^current_timestamp(\(\d?\))?$/i', $def ) && preg_match( '/^(timestamp|datetime)/i', $c['COLUMN_TYPE'] ) ) {
				$default = array( 'expr' => 'CURRENT_TIMESTAMP' . ( preg_match( '/\((\d)\)/', $def, $m ) ? "($m[1])" : '' ) );
			} elseif ( $maria && preg_match( "/^'(.*)'$/s", $def, $m ) ) {
				$default = array( 'value' => str_replace( "''", "'", $m[1] ) );
			} else {
				$default = array( 'value' => $def );
			}
			$cols[] = array(
				'name'      => $c['COLUMN_NAME'],
				'type'      => $c['COLUMN_TYPE'],
				'collation' => $c['COLLATION_NAME'],
				'nullable'  => 'YES' === $c['IS_NULLABLE'],
				'default'   => $default,
				'auto'      => false !== strpos( $extra, 'auto_increment' ),
				'on_update' => false !== strpos( $extra, 'on update' ),
				'generated' => (bool) preg_match( '/virtual|stored|persistent/', $extra ),
			);
		}
		$idx = array();
		foreach ( $w->get_results( 'SHOW INDEX FROM ' . self::q( $name ), ARRAY_A ) as $i ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$k = $i['Key_name'];
			if ( ! isset( $idx[ $k ] ) ) {
				$idx[ $k ] = array(
					'name'   => $k,
					'unique' => '0' === (string) $i['Non_unique'],
					'type'   => strtoupper( $i['Index_type'] ),
					'cols'   => array(),
				);
			}
			$idx[ $k ]['cols'][ (int) $i['Seq_in_index'] ] = array( $i['Column_name'], null === $i['Sub_part'] ? null : (int) $i['Sub_part'] );
		}
		foreach ( $idx as &$i ) {
			ksort( $i['cols'] );
			$i['cols'] = array_values( $i['cols'] );
		}
		unset( $i );
		$fks = array();
		$fk  = $w->get_results(
			$w->prepare(
				'SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.UPDATE_RULE, r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = %s AND k.REFERENCED_TABLE_NAME IS NOT NULL ORDER BY k.CONSTRAINT_NAME, k.ORDINAL_POSITION',
				$name
			),
			ARRAY_A
		);
		foreach ( $fk as $f ) {
			if ( 0 !== strpos( $f['REFERENCED_TABLE_NAME'], $w->prefix ) ) {
				continue;
			}
			$n = $f['CONSTRAINT_NAME'];
			if ( ! isset( $fks[ $n ] ) ) {
				$fks[ $n ] = array(
					'ref'       => substr( $f['REFERENCED_TABLE_NAME'], strlen( $w->prefix ) ),
					'cols'      => array(),
					'ref_cols'  => array(),
					'on_update' => $f['UPDATE_RULE'],
					'on_delete' => $f['DELETE_RULE'],
				);
			}
			$fks[ $n ]['cols'][]     = $f['COLUMN_NAME'];
			$fks[ $n ]['ref_cols'][] = $f['REFERENCED_COLUMN_NAME'];
		}
		$filter = self::own_rows_filter( $suffix, $leave );
		$t      = $w->get_row( $w->prepare( 'SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $name ), ARRAY_A );
		return array(
			'suffix'    => $suffix,
			'columns'   => $cols,
			'indexes'   => array_values( $idx ),
			'fks'       => array_values( $fks ),
			'engine'    => $t['ENGINE'],
			'collation' => $t['TABLE_COLLATION'],
			'pk'        => isset( $idx['PRIMARY'] ) ? array_column( $idx['PRIMARY']['cols'], 0 ) : array(),
			'rows'      => $with_count ? ( $filter ? (int) $w->get_var( 'SELECT COUNT(*) FROM ' . self::q( $name ) . ' WHERE ' . $filter ) : self::count( $name ) ) : null, // phpcs:ignore WordPress.DB.PreparedSQL
		);
	}

	const TYPE_PATTERNS = array(
		'/^(tinyint|smallint|mediumint|int|integer|bigint)(\(\d{1,3}\))?( unsigned)?( zerofill)?$/',
		'/^(decimal|numeric|float|double|real)(\(\d{1,3}(,\d{1,3})?\))?( unsigned)?( zerofill)?$/',
		'/^bit(\(\d{1,2}\))?$/',
		'/^(char|varchar|binary|varbinary)\(\d{1,5}\)$/',
		'/^(tinytext|text|mediumtext|longtext|tinyblob|blob|mediumblob|longblob|json|date|year|boolean|bool|uuid|inet4|inet6|geometry|point|linestring|polygon|multipoint|multilinestring|multipolygon|geometrycollection|geomcollection)$/',
		'/^(time|datetime|timestamp|year)(\(\d\))?$/',
		"/^(enum|set)\\('(?:[^'\\\\]|\\\\.|'')*'(?:,'(?:[^'\\\\]|\\\\.|'')*')*\\)$/s",
	);

	public static function valid_type( $type ) {
		foreach ( self::TYPE_PATTERNS as $re ) {
			if ( preg_match( $re, strtolower( $type ) ) ) {
				return true;
			}
		}
		return false;
	}

	private static $collations;

	/** Map a source collation to one this server supports; returns [charset, collation]. */
	private static function collation( $coll ) {
		$w = self::wpdb();
		if ( null === self::$collations ) {
			self::$collations = array();
			foreach ( $w->get_results( 'SHOW COLLATION', ARRAY_A ) as $r ) {
				self::$collations[ $r['Collation'] ] = $r['Charset'];
			}
		}
		if ( is_string( $coll ) && isset( self::$collations[ $coll ] ) ) {
			return array( self::$collations[ $coll ], $coll );
		}
		$charset = is_string( $coll ) ? strtok( $coll, '_' ) : 'utf8mb4';
		foreach ( array( $charset . '_unicode_ci', $charset . '_general_ci', 'utf8mb4_unicode_ci' ) as $try ) {
			if ( isset( self::$collations[ $try ] ) ) {
				return array( self::$collations[ $try ], $try );
			}
		}
		return array( 'utf8mb4', 'utf8mb4_general_ci' );
	}

	/**
	 * Build CREATE TABLE for $target from an untrusted schema array.
	 *
	 * @param array $schema     from schema() on the other site.
	 * @param array $name_of    suffix => physical table name on this side (for foreign keys).
	 */
	public static function build_create( $target, array $schema, array $name_of = array() ) {
		$w     = self::wpdb();
		$lines = array();
		$names = array();
		if ( empty( $schema['columns'] ) || ! is_array( $schema['columns'] ) || count( $schema['columns'] ) > 1000 ) {
			throw new \InvalidArgumentException( 'Schema has no columns.' );
		}
		foreach ( $schema['columns'] as $c ) {
			if ( ! is_array( $c ) || ! Security::is_identifier( $c['name'] ?? null ) || ! is_string( $c['type'] ?? null ) || ! self::valid_type( $c['type'] ) ) {
				throw new \InvalidArgumentException( 'Unsupported column definition in table ' . sanitize_key( $schema['suffix'] ?? '' ) . '.' );
			}
			if ( ! empty( $c['generated'] ) ) {
				throw new \InvalidArgumentException( 'Generated columns are not supported yet.' );
			}
			$names[ $c['name'] ] = true;
			$sql                 = self::q( $c['name'] ) . ' ' . $c['type'];
			if ( ! empty( $c['collation'] ) && preg_match( '/^(char|varchar|tinytext|text|mediumtext|longtext|enum|set)/i', $c['type'] ) ) {
				list( $cs, $co ) = self::collation( (string) $c['collation'] );
				$sql            .= " CHARACTER SET $cs COLLATE $co";
			}
			$sql .= empty( $c['nullable'] ) ? ' NOT NULL' : ' NULL';
			if ( is_array( $c['default'] ?? null ) ) {
				if ( isset( $c['default']['expr'] ) ) {
					if ( ! preg_match( '/^CURRENT_TIMESTAMP(\(\d\))?$/', $c['default']['expr'] ) ) {
						throw new \InvalidArgumentException( 'Unsupported default expression.' );
					}
					$sql .= ' DEFAULT ' . $c['default']['expr'];
				} elseif ( isset( $c['default']['value'] ) && is_scalar( $c['default']['value'] ) ) {
					$v    = (string) $c['default']['value'];
					$sql .= preg_match( "/^b'[01]{1,64}'$/", $v ) ? " DEFAULT $v" : ' DEFAULT ' . self::literal( $v );
				}
			} elseif ( ! empty( $c['nullable'] ) && ! preg_match( '/text|blob|json|geometry|point|polygon|linestring/i', $c['type'] ) ) {
				$sql .= ' DEFAULT NULL';
			}
			if ( ! empty( $c['on_update'] ) ) {
				$sql .= ' ON UPDATE CURRENT_TIMESTAMP';
			}
			if ( ! empty( $c['auto'] ) ) {
				$sql .= ' AUTO_INCREMENT';
			}
			$lines[] = $sql;
		}
		foreach ( (array) ( $schema['indexes'] ?? array() ) as $i ) {
			$cols = array();
			foreach ( (array) ( $i['cols'] ?? array() ) as $col ) {
				if ( ! isset( $names[ $col[0] ?? '' ] ) ) {
					throw new \InvalidArgumentException( 'Index references unknown column.' );
				}
				$cols[] = self::q( $col[0] ) . ( isset( $col[1] ) ? '(' . absint( $col[1] ) . ')' : '' );
			}
			if ( ! $cols || ! Security::is_identifier( $i['name'] ?? null ) ) {
				throw new \InvalidArgumentException( 'Invalid index.' );
			}
			$type = strtoupper( (string) ( $i['type'] ?? '' ) );
			if ( 'PRIMARY' === $i['name'] ) {
				$lines[] = 'PRIMARY KEY (' . implode( ',', $cols ) . ')';
			} elseif ( 'FULLTEXT' === $type || 'SPATIAL' === $type ) {
				$lines[] = "$type KEY " . self::q( $i['name'] ) . ' (' . implode( ',', $cols ) . ')';
			} else {
				$lines[] = ( empty( $i['unique'] ) ? 'KEY ' : 'UNIQUE KEY ' ) . self::q( $i['name'] ) . ' (' . implode( ',', $cols ) . ')';
			}
		}
		$rules = array( 'RESTRICT', 'CASCADE', 'SET NULL', 'NO ACTION', 'SET DEFAULT' );
		foreach ( (array) ( $schema['fks'] ?? array() ) as $f ) {
			if ( ! isset( $name_of[ $f['ref'] ?? '' ] ) ) {
				continue; // Referenced table not part of this transfer: constraint dropped (reported in plan).
			}
			$c  = array_map( array( __CLASS__, 'q' ), (array) $f['cols'] );
			$rc = array_map( array( __CLASS__, 'q' ), (array) $f['ref_cols'] );
			if ( ! $c || count( $c ) !== count( $rc ) || ! in_array( $f['on_update'], $rules, true ) || ! in_array( $f['on_delete'], $rules, true ) ) {
				throw new \InvalidArgumentException( 'Invalid foreign key.' );
			}
			$lines[] = 'FOREIGN KEY (' . implode( ',', $c ) . ') REFERENCES ' . self::q( $name_of[ $f['ref'] ] ) . ' (' . implode( ',', $rc ) . ") ON DELETE {$f['on_delete']} ON UPDATE {$f['on_update']}";
		}
		$engine          = in_array( $schema['engine'] ?? '', array( 'InnoDB', 'MyISAM', 'Aria' ), true ) ? $schema['engine'] : 'InnoDB';
		$engines         = array_map( 'strtolower', (array) $w->get_col( "SELECT ENGINE FROM information_schema.ENGINES WHERE SUPPORT IN ('YES','DEFAULT')" ) );
		$engine          = in_array( strtolower( $engine ), $engines, true ) ? $engine : 'InnoDB';
		list( $cs, $co ) = self::collation( $schema['collation'] ?? null );
		return 'CREATE TABLE ' . self::q( $target ) . " (\n  " . implode( ",\n  ", $lines ) . "\n) ENGINE=$engine DEFAULT CHARSET=$cs COLLATE=$co";
	}

	public static function literal( $v ) {
		return "'" . self::wpdb()->_real_escape( (string) $v ) . "'";
	}

	/** Column names whose values are always shipped as base64. */
	public static function binary_columns( array $schema ) {
		$out = array();
		foreach ( $schema['columns'] as $i => $c ) {
			if ( preg_match( '/blob|binary|^bit|geometry|point|polygon|linestring/i', $c['type'] ) ) {
				$out[] = $i;
			}
		}
		return $out;
	}

	/**
	 * Keyset page of rows. Cursor: array of last PK values (or int offset for PK-less tables).
	 *
	 * @return array{rows: array, cursor: mixed, done: bool}
	 */
	public static function rows( array $schema, $cursor, $limit, $all = false, array $leave = array() ) {
		$w     = self::wpdb();
		$table = self::q( $schema['table'] ?? $w->prefix . $schema['suffix'] );
		$cols  = implode( ',', array_map( array( __CLASS__, 'q' ), array_column( $schema['columns'], 'name' ) ) );
		$limit = max( 1, min( 5000, (int) $limit ) );
		$pk    = $schema['pk'];
		$own   = $all ? '' : self::own_rows_filter( $schema['suffix'], $leave ); // Backups copy every row.
		if ( $pk ) {
			$where = $own ? " WHERE $own" : '';
			if ( is_array( $cursor ) && count( $cursor ) === count( $pk ) ) {
				$ors = array();
				foreach ( $pk as $i => $col ) {
					$and = array();
					for ( $j = 0; $j < $i; $j++ ) {
						$and[] = self::q( $pk[ $j ] ) . ' = ' . self::literal( $cursor[ $j ] );
					}
					$and[] = self::q( $col ) . ' > ' . self::literal( $cursor[ $i ] );
					$ors[] = '(' . implode( ' AND ', $and ) . ')';
				}
				$where = ' WHERE (' . implode( ' OR ', $ors ) . ')' . ( $own ? " AND $own" : '' );
			}
			$sql = "SELECT $cols FROM $table$where ORDER BY " . implode( ',', array_map( array( __CLASS__, 'q' ), $pk ) ) . " LIMIT $limit";
		} else {
			$sql = "SELECT $cols FROM $table" . ( $own ? " WHERE $own" : '' ) . " LIMIT $limit OFFSET " . max( 0, (int) $cursor );
		}
		$rows   = $w->get_results( $sql, ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL -- identifiers validated, values escaped.
		if ( $w->last_error ) {
			throw new \RuntimeException( 'Database read failed.' );
		}
		$bin    = array_flip( self::binary_columns( $schema ) );
		$pkpos  = array();
		foreach ( $pk as $col ) {
			$pkpos[] = array_search( $col, array_column( $schema['columns'], 'name' ), true );
		}
		$out   = array();
		$bytes = 0;
		$next  = $cursor;
		foreach ( $rows as $r ) {
			foreach ( $r as $i => $v ) {
				if ( null !== $v && ( isset( $bin[ $i ] ) || ! preg_match( '//u', $v ) ) ) {
					$r[ $i ] = array( 'b' => base64_encode( $v ) );
				}
				$bytes += null === $v ? 1 : strlen( is_array( $r[ $i ] ) ? $r[ $i ]['b'] : $v );
			}
			$out[] = $r;
			$next  = $pk ? array_map(
				static function ( $p ) use ( $r ) {
					return is_array( $r[ $p ] ) ? base64_decode( $r[ $p ]['b'] ) : $r[ $p ];
				},
				$pkpos
			) : (int) $cursor + count( $out );
			if ( $bytes > self::MAX_RESPONSE_BYTES ) {
				break;
			}
		}
		return array(
			'rows'   => $out,
			'cursor' => $next,
			'done'   => count( $rows ) < $limit && count( $out ) === count( $rows ),
		);
	}

	public static function decode_value( $v ) {
		if ( is_array( $v ) && isset( $v['b'] ) && is_string( $v['b'] ) ) {
			$d = base64_decode( $v['b'], true );
			if ( false === $d ) {
				throw new \InvalidArgumentException( 'Bad binary value.' );
			}
			return $d;
		}
		if ( null === $v || is_string( $v ) ) {
			return $v;
		}
		if ( is_int( $v ) || is_float( $v ) ) {
			return (string) $v;
		}
		throw new \InvalidArgumentException( 'Bad row value.' );
	}

	public static function import_session() {
		$w = self::wpdb();
		$w->query( 'SET SESSION FOREIGN_KEY_CHECKS = 0' );
		$w->query( "SET SESSION sql_mode = CONCAT_WS(',', NULLIF(REPLACE(@@SESSION.sql_mode, 'NO_BACKSLASH_ESCAPES', ''), ''), 'NO_AUTO_VALUE_ON_ZERO')" ); // Escaping below assumes backslash escapes.
	}

	/** Insert decoded rows into $table using escaped literals; batches by statement size. */
	public static function insert_rows( $table, array $columns, array $rows ) {
		$w     = self::wpdb();
		$ncol  = count( $columns );
		$head  = 'INSERT INTO ' . self::q( $table ) . ' (' . implode( ',', array_map( array( __CLASS__, 'q' ), $columns ) ) . ') VALUES ';
		$max   = max( 65536, min( 8388608, (int) $w->get_var( 'SELECT @@max_allowed_packet' ) - 65536 ) );
		$buf   = array();
		$len   = 0;
		$flush = static function () use ( &$buf, &$len, $head, $w ) {
			if ( $buf ) {
				if ( false === $w->query( $head . implode( ',', $buf ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
					Log::add( 'error', 'db_insert_failed', substr( $w->last_error, 0, 500 ) ); // Detail stays local; may quote row data.
					throw new \RuntimeException( 'Database insert failed (details in the activity log of the receiving site).' );
				}
			}
			$buf = array();
			$len = 0;
		};
		foreach ( $rows as $r ) {
			if ( ! is_array( $r ) || count( $r ) !== $ncol ) {
				throw new \InvalidArgumentException( 'Row does not match the table columns.' );
			}
			$vals = array();
			foreach ( array_values( $r ) as $v ) {
				$v      = self::decode_value( $v );
				$vals[] = null === $v ? 'NULL' : self::literal( $v );
			}
			$tuple = '(' . implode( ',', $vals ) . ')';
			if ( $len + strlen( $tuple ) > $max ) {
				$flush();
			}
			$buf[] = $tuple;
			$len  += strlen( $tuple ) + 1;
		}
		$flush();
	}

	public static function key_table( $kind, $key, $suffix ) {
		$name = 'sf' . $kind . $key . '_' . $suffix;
		if ( ! in_array( $kind, array( 't', 'b', 'o' ), true ) || ! Security::is_job_key( $key ) || ! Security::is_identifier( $name ) ) {
			throw new \InvalidArgumentException( 'Table name too long or invalid: ' . sanitize_key( $suffix ) );
		}
		return $name;
	}

	public static function drop_key_tables( $key, $kinds = 't' ) {
		$w = self::wpdb();
		foreach ( str_split( $kinds ) as $k ) {
			foreach ( (array) $w->get_col( $w->prepare( 'SHOW TABLES LIKE %s', $w->esc_like( 'sf' . $k . $key . '_' ) . '%' ) ) as $t ) {
				if ( Security::is_identifier( $t ) ) {
					$w->query( 'DROP TABLE IF EXISTS ' . self::q( $t ) ); // phpcs:ignore WordPress.DB.PreparedSQL
				}
			}
		}
	}

	/**
	 * The only destructive DB step. Atomically swaps live tables for staged temp tables; the old live tables
	 * become sfb<key>_* and form the backup. Returns backup info.
	 */
	public static function swap( $key, array $suffixes, array $expected_counts ) {
		$w       = self::wpdb();
		$renames = array();
		$tables  = array();
		foreach ( $suffixes as $s ) {
			$live = self::live( $s );
			$tmp  = self::key_table( 't', $key, $s );
			$bak  = self::key_table( 'b', $key, $s );
			if ( ! self::table_exists( $tmp ) ) {
				throw new \RuntimeException( "Staged table for $s is missing." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message goes to REST JSON or WP-CLI text; the admin UI renders it as text, so escaping here would corrupt output
			}
			$got = self::count( $tmp );
			if ( ! isset( $expected_counts[ $s ] ) || (int) $expected_counts[ $s ] !== $got ) {
				throw new \RuntimeException( "Row count mismatch for $s (expected " . (int) ( $expected_counts[ $s ] ?? -1 ) . ", staged $got). Live data was not changed." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message goes to REST JSON or WP-CLI text; the admin UI renders it as text, so escaping here would corrupt output
			}
			$exists       = self::table_exists( $live );
			$tables[ $s ] = array(
				'live'   => $live,
				'backup' => $exists ? $bak : null,
				'rows'   => $exists ? self::count( $live ) : null,
			);
			if ( $exists ) {
				$renames[] = self::q( $live ) . ' TO ' . self::q( $bak );
			}
			$renames[] = self::q( $tmp ) . ' TO ' . self::q( $live );
		}
		Files::maintenance( static function () use ( $w, $renames, &$tables, $key ) {
			if ( false === $w->query( 'RENAME TABLE ' . implode( ', ', $renames ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
				throw new \RuntimeException( 'Table swap failed; live data was not changed.' );
			}
			foreach ( $tables as $s => $t ) { // Counted before our own option rows are re-added below.
				$tables[ $s ]['imported'] = self::count( $t['live'] );
			}
			self::after_swap( $tables, $key, true );
		} );
		$verified = true;
		foreach ( $tables as $t ) {
			if ( $t['backup'] && self::count( $t['backup'] ) !== $t['rows'] ) {
				$verified = false;
			}
		}
		return array(
			'tables'   => $tables,
			'verified' => $verified,
		);
	}

	/** Keep this site's own SiteCourier state and activation after its options table was replaced. */
	private static function after_swap( array $tables, $key, $migrated = false ) {
		$w = self::wpdb();
		if ( isset( $tables['options'] ) && $tables['options']['backup'] ) {
			$live = self::q( $tables['options']['live'] );
			$bak  = self::q( $tables['options']['backup'] );
			$like = $w->esc_like( 'sitecourier_' ) . '%';
			$w->query( $w->prepare( "DELETE FROM $live WHERE option_name LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			$w->query( $w->prepare( "INSERT INTO $live (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM $bak WHERE option_name LIKE %s", $like ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( $migrated ) { // A migration keeps this site's own search-engine visibility; a restore brings back exactly what was saved.
				$w->query( "DELETE FROM $live WHERE option_name = 'blog_public'" ); // phpcs:ignore WordPress.DB.PreparedSQL
				$w->query( "INSERT INTO $live (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM $bak WHERE option_name = 'blog_public'" ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
		}
		wp_cache_flush();
		if ( isset( $tables['options'] ) ) { // Only SiteCourier itself is kept active, so the site can still roll back; other plugins' state is what the admin chose to copy or restore.
			$active = (array) get_option( 'active_plugins', array() );
			$me     = plugin_basename( SITECOURIER_FILE );
			if ( ! in_array( $me, $active, true ) ) {
				$active[] = $me;
				update_option( 'active_plugins', array_values( $active ) );
			}
			delete_option( 'rewrite_rules' );
		}
		try {
			if ( isset( $tables['options'] ) && class_exists( '\Elementor\Plugin' ) && ! empty( \Elementor\Plugin::$instance->files_manager ) ) {
				\Elementor\Plugin::$instance->files_manager->clear_cache();
			}
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
			unset( $e ); // Cache clearing is best effort.
		}
		do_action( 'sitecourier_after_swap', $tables, $key );
	}

	/** Swap a backup's tables back in. Current tables become backup $new_key, so nothing is lost. */
	public static function restore( array $backup_tables, $new_key ) {
		$w       = self::wpdb();
		$renames = array();
		$tables  = array();
		foreach ( $backup_tables as $s => $t ) {
			if ( empty( $t['backup'] ) || ! Security::is_identifier( $s ) || ! self::table_exists( $t['backup'] ) ) {
				continue;
			}
			$live         = self::live( $s ); // Also covers backups imported from a zip, whose table names came from its manifest.
			$exists       = self::table_exists( $live );
			$bak          = self::key_table( 'b', $new_key, $s );
			$tables[ $s ] = array(
				'live'   => $live,
				'backup' => $exists ? $bak : null,
				'rows'   => $exists ? self::count( $live ) : null,
			);
			if ( $exists ) {
				$renames[] = self::q( $live ) . ' TO ' . self::q( $bak );
			}
			$renames[] = self::q( $t['backup'] ) . ' TO ' . self::q( $live );
		}
		if ( ! $renames ) {
			throw new \RuntimeException( 'Backup tables not found.' );
		}
		if ( false === $w->query( 'RENAME TABLE ' . implode( ', ', $renames ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
			throw new \RuntimeException( 'Restore failed; live data was not changed.' );
		}
		self::after_swap( $tables, $new_key );
		return $tables;
	}

	/** Copy one page of a live table into backup table sfb<key>_<suffix> (manual backups). */
	public static function copy_page( $suffix, $key, $cursor, $limit ) {
		$w      = self::wpdb();
		$schema = self::schema( $suffix, false );
		$bak    = self::key_table( 'b', $key, $suffix );
		if ( null === $cursor ) {
			$w->query( 'CREATE TABLE ' . self::q( $bak ) . ' LIKE ' . self::q( $w->prefix . $suffix ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		$page = self::rows( $schema, $cursor, $limit, true );
		self::import_session();
		self::insert_rows( $bak, array_column( $schema['columns'], 'name' ), $page['rows'] );
		return $page['done'] ? true : $page['cursor'];
	}
}
