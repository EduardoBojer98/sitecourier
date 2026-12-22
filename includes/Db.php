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
		$out  = array();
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
			$w             = self::wpdb();
			$names         = array_flip( (array) $w->get_col( $w->prepare( 'SHOW TABLES LIKE %s', $w->esc_like( $w->prefix ) . '%' ) ) );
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
			throw new \InvalidArgumentException( 'Table ' . esc_html( sanitize_key( (string) $suffix ) ) . ' does not belong to this site.' );
		}
		return $w->prefix . $suffix;
	}

	public static function table_exists( $name ) {
		$w = self::wpdb();
		return (bool) $w->get_var( $w->prepare( 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $name ) );
	}

	public static function count( $name ) {
		global $wpdb;
		self::q( $name );
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $name ) );
	}

	/**
	 * Rows that never leave the site: SiteCourier's own options (site key, pairing, storage name) and transients,
	 * plus what the user left out ($leave: skip_spam, skip_revisions, empty = table suffixes). Meta subqueries use this site's prefix.
	 *
	 * @param string $suffix table suffix.
	 * @param array  $leave  leave-out options.
	 * @return array{0: string, 1: array} WHERE condition template (literal SQL and placeholders only) and its args; ['', []] for none.
	 */
	public static function own_rows_filter( $suffix, array $leave = array() ) {
		$w    = self::wpdb();
		$px   = $w->prefix;
		$f    = array();
		$args = array();
		if ( 'options' === $suffix ) {
			$f[]  = '%i NOT LIKE %s AND %i NOT LIKE %s AND %i NOT LIKE %s';
			$args = array_merge( $args, array( 'option_name', $w->esc_like( 'sitecourier_' ) . '%', 'option_name', $w->esc_like( '_transient_' ) . '%', 'option_name', $w->esc_like( '_site_transient_' ) . '%' ) );
		}
		if ( in_array( $suffix, (array) ( $leave['empty'] ?? array() ), true ) ) {
			$f[] = '1 = 0';
		}
		if ( ! empty( $leave['skip_spam'] ) && 'comments' === $suffix ) {
			$f[]  = '%i <> %s';
			$args = array_merge( $args, array( 'comment_approved', 'spam' ) );
		}
		if ( ! empty( $leave['skip_spam'] ) && 'commentmeta' === $suffix ) {
			$f[]  = '%i NOT IN (SELECT %i FROM %i WHERE %i = %s)';
			$args = array_merge( $args, array( 'comment_id', 'comment_ID', $px . 'comments', 'comment_approved', 'spam' ) );
		}
		if ( ! empty( $leave['skip_revisions'] ) && 'posts' === $suffix ) {
			$f[]  = '%i <> %s';
			$args = array_merge( $args, array( 'post_type', 'revision' ) );
		}
		if ( ! empty( $leave['skip_revisions'] ) && 'postmeta' === $suffix ) {
			$f[]  = '%i NOT IN (SELECT %i FROM %i WHERE %i = %s)';
			$args = array_merge( $args, array( 'post_id', 'ID', $px . 'posts', 'post_type', 'revision' ) );
		}
		return array( implode( ' AND ', $f ), $args );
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
		self::q( $name );
		foreach ( (array) $w->get_results( $w->prepare( 'SHOW INDEX FROM %i', $name ), ARRAY_A ) as $i ) {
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
		list( $filter, $fargs ) = self::own_rows_filter( $suffix, $leave );
		$rows                   = null;
		$t         = $w->get_row( $w->prepare( 'SELECT ENGINE, TABLE_COLLATION, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $name ), ARRAY_A );
		$estimated = false;
		if ( $with_count ) {
			// P-3: an exact COUNT(*) of a big InnoDB table is a full scan and can exceed a 30 s PHP limit. The count only
			// sizes the progress bar, so big unfiltered tables use the server's estimate.
			$estimated = ! $filter && 'InnoDB' === ( $t['ENGINE'] ?? '' ) && (int) ( $t['TABLE_ROWS'] ?? 0 ) > (int) apply_filters( 'sitecourier_exact_count_limit', 500000 );
			if ( $estimated ) {
				$rows = (int) $t['TABLE_ROWS'];
			} else {
				$rows = $filter ? (int) $w->get_var( $w->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . $filter, array_merge( array( $name ), $fargs ) ) ) : self::count( $name ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $filter is own_rows_filter()'s template of literal SQL and placeholders; its values are prepare() arguments.
			}
		}
		return array(
			'suffix'    => $suffix,
			'columns'   => $cols,
			'indexes'   => array_values( $idx ),
			'fks'       => array_values( $fks ),
			'engine'    => $t['ENGINE'],
			'collation' => $t['TABLE_COLLATION'],
			'pk'        => self::row_key( $idx, $cols ),
			'rows'      => $rows,
			'estimated' => $estimated,
		);
	}

	/**
	 * Columns that identify a row: the primary key, else the first unique BTREE index on NOT NULL, unprefixed
	 * columns (P-4: keyset paging instead of OFFSET without ORDER BY). Empty when the table has neither.
	 */
	private static function row_key( array $idx, array $cols ) {
		if ( isset( $idx['PRIMARY'] ) ) {
			return array_column( $idx['PRIMARY']['cols'], 0 );
		}
		$nullable = array_column( $cols, 'nullable', 'name' );
		foreach ( $idx as $i ) {
			if ( ! $i['unique'] || 'BTREE' !== $i['type'] ) {
				continue;
			}
			foreach ( $i['cols'] as $c ) {
				if ( null !== $c[1] || ! isset( $nullable[ $c[0] ] ) || $nullable[ $c[0] ] ) {
					continue 2;
				}
			}
			return array_column( $i['cols'], 0 );
		}
		return array();
	}

	/** Column types that take no arguments. */
	const PLAIN_TYPES = array( 'tinytext', 'text', 'mediumtext', 'longtext', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'json', 'date', 'year', 'boolean', 'bool', 'uuid', 'inet4', 'inet6', 'geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection', 'geomcollection' );

	/** Foreign key rules allowed as written. */
	const FK_RULES = array( 'RESTRICT', 'CASCADE', 'SET NULL', 'NO ACTION', 'SET DEFAULT' );

	/**
	 * Parse an untrusted column type (COLUMN_TYPE from another site or an archive) into a prepare() template
	 * fragment built from literal keywords only, plus its arguments. Nothing of the input is copied into the
	 * template: lengths become %d, ENUM/SET members become %s.
	 *
	 * @param mixed $type column type such as "varchar(191)" or "enum('a','b')".
	 * @return array{0: string, 1: array}|null [template, args], or null when the type is not allowed.
	 */
	public static function parse_type( $type ) {
		if ( ! is_string( $type ) || strlen( $type ) > 300000 ) {
			return null;
		}
		$t = trim( $type );
		if ( preg_match( '/^(tinyint|smallint|mediumint|int|integer|bigint|decimal|numeric|float|double|real)(?:\((\d{1,3})(?:,(\d{1,3}))?\))?( unsigned)?( zerofill)?$/iD', $t, $m ) ) {
			$int = in_array( strtolower( $m[1] ), array( 'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint' ), true );
			if ( $int && isset( $m[3] ) && '' !== $m[3] ) {
				return null; // int(1,2) does not exist.
			}
			$args = array();
			$tpl  = strtolower( $m[1] );
			if ( isset( $m[2] ) && '' !== $m[2] ) {
				$tpl   .= isset( $m[3] ) && '' !== $m[3] ? '(%d,%d)' : '(%d)';
				$args[] = (int) $m[2];
				if ( isset( $m[3] ) && '' !== $m[3] ) {
					$args[] = (int) $m[3];
				}
			}
			$tpl .= ! empty( $m[4] ) ? ' unsigned' : '';
			$tpl .= ! empty( $m[5] ) ? ' zerofill' : '';
			return array( $tpl, $args );
		}
		if ( preg_match( '/^bit(?:\((\d{1,2})\))?$/iD', $t, $m ) ) {
			return isset( $m[1] ) ? array( 'bit(%d)', array( (int) $m[1] ) ) : array( 'bit', array() );
		}
		if ( preg_match( '/^(char|varchar|binary|varbinary)\((\d{1,5})\)$/iD', $t, $m ) ) {
			return array( strtolower( $m[1] ) . '(%d)', array( (int) $m[2] ) );
		}
		if ( preg_match( '/^(time|datetime|timestamp)(?:\(([0-6])\))?$/iD', $t, $m ) ) {
			return isset( $m[2] ) ? array( strtolower( $m[1] ) . '(%d)', array( (int) $m[2] ) ) : array( strtolower( $m[1] ), array() );
		}
		if ( preg_match( '/^year\(4\)$/iD', $t ) ) {
			return array( 'year', array() );
		}
		if ( in_array( strtolower( $t ), self::PLAIN_TYPES, true ) ) {
			return array( strtolower( $t ), array() );
		}
		if ( preg_match( '/^(enum|set)\((.+)\)$/isD', $t, $m ) ) {
			$kind = strtolower( $m[1] );
			$vals = self::parse_members( $m[2], 'set' === $kind ? 64 : 1024 );
			return $vals ? array( $kind . '(' . implode( ',', array_fill( 0, count( $vals ), '%s' ) ) . ')', $vals ) : null;
		}
		return null;
	}

	/**
	 * Split an ENUM/SET member list written as 'a','it''s' into plain strings. Quotes are only ever doubled;
	 * a backslash anywhere is refused, so the result means the same under every sql_mode (with and without
	 * NO_BACKSLASH_ESCAPES). Control characters, invalid UTF-8, empty lists and oversized members are refused.
	 *
	 * @param string $list text between the parentheses.
	 * @param int    $max  most members allowed.
	 * @return string[]|null
	 */
	public static function parse_members( $list, $max ) {
		$vals = array();
		$n    = strlen( $list );
		$i    = 0;
		while ( $i < $n ) {
			if ( "'" !== $list[ $i ] ) {
				return null;
			}
			++$i;
			$v = '';
			while ( true ) {
				if ( $i >= $n || '\\' === $list[ $i ] ) {
					return null;
				}
				if ( "'" === $list[ $i ] ) {
					if ( $i + 1 < $n && "'" === $list[ $i + 1 ] ) {
						$v .= "'";
						$i += 2;
						continue;
					}
					++$i;
					break;
				}
				$v .= $list[ $i ];
				++$i;
			}
			if ( strlen( $v ) > 1020 || preg_match( '/[\x00-\x1f\x7f]/', $v ) || ! preg_match( '//u', $v ) ) {
				return null; // MySQL members are at most 255 characters (1020 bytes in utf8mb4).
			}
			$vals[] = $v;
			if ( count( $vals ) > $max ) {
				return null;
			}
			if ( $i === $n ) {
				return $vals;
			}
			if ( ',' !== $list[ $i ] || $i + 1 === $n ) {
				return null;
			}
			++$i;
		}
		return null;
	}

	/** @var array<string,string>|null collation => charset on this server. */
	private static $collations;

	/**
	 * Map a source collation to one this server supports; returns [charset, collation], both taken from this
	 * server's SHOW COLLATION list, never from the input.
	 *
	 * @param mixed $coll collation requested by the other side.
	 * @return string[]
	 */
	private static function collation( $coll ) {
		$w = self::wpdb();
		if ( null === self::$collations ) {
			self::$collations = array();
			foreach ( (array) $w->get_results( 'SHOW COLLATION', ARRAY_A ) as $r ) {
				if ( preg_match( '/^[A-Za-z0-9_]{1,64}$/D', (string) $r['Collation'] ) && preg_match( '/^[A-Za-z0-9_]{1,64}$/D', (string) $r['Charset'] ) ) {
					self::$collations[ $r['Collation'] ] = $r['Charset'];
				}
			}
		}
		if ( is_string( $coll ) && isset( self::$collations[ $coll ] ) ) {
			return array( self::$collations[ $coll ], $coll );
		}
		$charset = is_string( $coll ) ? (string) strtok( $coll, '_' ) : 'utf8mb4';
		foreach ( array( $charset . '_unicode_ci', $charset . '_general_ci', 'utf8mb4_unicode_ci', 'utf8mb4_general_ci' ) as $try ) {
			if ( isset( self::$collations[ $try ] ) ) {
				return array( self::$collations[ $try ], $try );
			}
		}
		return array( 'utf8mb4', 'utf8mb4_general_ci' );
	}

	/**
	 * Default clause for one column: [template fragment, args]. Values become %s arguments; only
	 * CURRENT_TIMESTAMP(n) and b'0101' bit literals are recognised as non-strings.
	 *
	 * @param array $c column from an untrusted schema.
	 * @return array{0: string, 1: array}
	 * @throws \InvalidArgumentException When the default is not allowed.
	 */
	private static function default_clause( array $c ) {
		$d = $c['default'] ?? null;
		if ( is_array( $d ) && isset( $d['expr'] ) ) {
			if ( ! is_string( $d['expr'] ) || ! preg_match( '/^CURRENT_TIMESTAMP(?:\(([0-6])\))?$/iD', $d['expr'], $m ) ) {
				throw new \InvalidArgumentException( 'Unsupported default expression.' );
			}
			return isset( $m[1] ) ? array( ' DEFAULT CURRENT_TIMESTAMP(%d)', array( (int) $m[1] ) ) : array( ' DEFAULT CURRENT_TIMESTAMP', array() );
		}
		if ( is_array( $d ) && isset( $d['value'] ) && is_scalar( $d['value'] ) ) {
			$v = (string) $d['value'];
			if ( strlen( $v ) > 65535 || preg_match( '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $v ) ) {
				throw new \InvalidArgumentException( 'Unsupported default value.' );
			}
			if ( preg_match( "/^b'([01]{1,64})'$/D", $v, $m ) ) {
				return array( ' DEFAULT b%s', array( $m[1] ) );
			}
			return array( ' DEFAULT %s', array( $v ) );
		}
		if ( ! empty( $c['nullable'] ) && ! preg_match( '/text|blob|json|geometry|point|polygon|linestring/i', (string) $c['type'] ) ) {
			return array( ' DEFAULT NULL', array() );
		}
		return array( '', array() );
	}

	/**
	 * CREATE TABLE for $target from an untrusted schema array, as a prepare() template and its arguments.
	 * The template holds only literal keywords chosen here; identifiers are %i, numbers %d, strings %s.
	 * Safe under any sql_mode: prepare() escapes for the connection's current mode.
	 *
	 * @param string $target  physical table name to create.
	 * @param array  $schema  from schema() on the other site, or an archive.
	 * @param array  $name_of suffix => physical table name on this side (for foreign keys).
	 * @return array{0: string, 1: array}
	 * @throws \InvalidArgumentException When any part is not allowed.
	 */
	private static function create_parts( $target, array $schema, array $name_of ) {
		$label = sanitize_key( is_string( $schema['suffix'] ?? null ) ? $schema['suffix'] : '' );
		if ( ! Security::is_identifier( $target ) || empty( $schema['columns'] ) || ! is_array( $schema['columns'] ) || count( $schema['columns'] ) > 1000 ) {
			throw new \InvalidArgumentException( 'Schema has no columns.' );
		}
		$lines = array();
		$args  = array( $target );
		$names = array();
		foreach ( $schema['columns'] as $c ) {
			$type = is_array( $c ) ? self::parse_type( $c['type'] ?? null ) : null;
			if ( ! $type || ! Security::is_identifier( $c['name'] ?? null ) || isset( $names[ $c['name'] ] ) ) {
				throw new \InvalidArgumentException( 'Unsupported column definition in table ' . esc_html( $label ) . '.' );
			}
			if ( ! empty( $c['generated'] ) ) {
				throw new \InvalidArgumentException( 'Generated columns are not supported yet.' );
			}
			$names[ $c['name'] ] = true;
			$sql                 = '%i ' . $type[0];
			$args[]              = $c['name'];
			$args                = array_merge( $args, $type[1] );
			if ( ! empty( $c['collation'] ) && preg_match( '/^(char|varchar|tinytext|text|mediumtext|longtext|enum|set)/', $type[0] ) ) {
				list( $cs, $co ) = self::collation( $c['collation'] );
				$sql            .= " CHARACTER SET $cs COLLATE $co"; // Names from this server's SHOW COLLATION.
			}
			$sql            .= empty( $c['nullable'] ) ? ' NOT NULL' : ' NULL';
			list( $df, $da ) = self::default_clause( $c );
			$sql            .= $df;
			$args            = array_merge( $args, $da );
			if ( ! empty( $c['on_update'] ) ) {
				$sql .= preg_match( '/^(datetime|timestamp)\(%d\)$/', $type[0] ) ? ' ON UPDATE CURRENT_TIMESTAMP(%d)' : ' ON UPDATE CURRENT_TIMESTAMP';
				if ( preg_match( '/^(datetime|timestamp)\(%d\)$/', $type[0] ) ) {
					$args[] = $type[1][0];
				}
			}
			if ( ! empty( $c['auto'] ) ) {
				$sql .= ' AUTO_INCREMENT';
			}
			$lines[] = $sql;
		}
		$indexes = (array) ( $schema['indexes'] ?? array() );
		if ( count( $indexes ) > 128 ) {
			throw new \InvalidArgumentException( 'Invalid index.' );
		}
		foreach ( $indexes as $i ) {
			$cols  = array();
			$iargs = array();
			foreach ( is_array( $i ) ? (array) ( $i['cols'] ?? array() ) : array() as $col ) {
				$cn = is_array( $col ) ? ( $col[0] ?? '' ) : '';
				if ( ! is_string( $cn ) || ! isset( $names[ $cn ] ) ) {
					throw new \InvalidArgumentException( 'Index references unknown column.' );
				}
				$iargs[] = $cn;
				if ( isset( $col[1] ) ) {
					$len = (int) $col[1];
					if ( $len < 1 || $len > 3072 ) {
						throw new \InvalidArgumentException( 'Invalid index.' );
					}
					$cols[]  = '%i(%d)';
					$iargs[] = $len;
				} else {
					$cols[] = '%i';
				}
			}
			if ( ! $cols || count( $cols ) > 32 || ! Security::is_identifier( $i['name'] ?? null ) ) {
				throw new \InvalidArgumentException( 'Invalid index.' );
			}
			$type = strtoupper( (string) ( $i['type'] ?? '' ) );
			if ( 'PRIMARY' === $i['name'] ) {
				$lines[] = 'PRIMARY KEY (' . implode( ',', $cols ) . ')';
			} else {
				$kind    = 'FULLTEXT' === $type || 'SPATIAL' === $type ? "$type KEY" : ( empty( $i['unique'] ) ? 'KEY' : 'UNIQUE KEY' );
				$lines[] = $kind . ' %i (' . implode( ',', $cols ) . ')';
				array_unshift( $iargs, $i['name'] );
			}
			$args = array_merge( $args, $iargs );
		}
		foreach ( (array) ( $schema['fks'] ?? array() ) as $f ) {
			if ( ! is_array( $f ) || ! is_string( $f['ref'] ?? null ) || ! isset( $name_of[ $f['ref'] ] ) ) {
				continue; // Referenced table not part of this transfer: constraint dropped (reported in plan).
			}
			$c  = array_values( (array) ( $f['cols'] ?? array() ) );
			$rc = array_values( (array) ( $f['ref_cols'] ?? array() ) );
			foreach ( array_merge( $c, $rc, array( $name_of[ $f['ref'] ] ) ) as $id ) {
				if ( ! Security::is_identifier( $id ) ) {
					throw new \InvalidArgumentException( 'Invalid foreign key.' );
				}
			}
			$upd = $f['on_update'] ?? '';
			$del = $f['on_delete'] ?? '';
			if ( ! $c || count( $c ) !== count( $rc ) || count( $c ) > 16 || ! in_array( $upd, self::FK_RULES, true ) || ! in_array( $del, self::FK_RULES, true ) ) {
				throw new \InvalidArgumentException( 'Invalid foreign key.' );
			}
			$ph      = implode( ',', array_fill( 0, count( $c ), '%i' ) );
			$lines[] = "FOREIGN KEY ($ph) REFERENCES %i ($ph) ON DELETE $del ON UPDATE $upd"; // Rules from FK_RULES.
			$args    = array_merge( $args, $c, array( $name_of[ $f['ref'] ] ), $rc );
		}
		$w               = self::wpdb();
		$engine          = in_array( $schema['engine'] ?? '', array( 'InnoDB', 'MyISAM', 'Aria' ), true ) ? $schema['engine'] : 'InnoDB';
		$engines         = array_map( 'strtolower', (array) $w->get_col( "SELECT ENGINE FROM information_schema.ENGINES WHERE SUPPORT IN ('YES','DEFAULT')" ) );
		$engine          = in_array( strtolower( $engine ), $engines, true ) ? $engine : 'InnoDB';
		list( $cs, $co ) = self::collation( $schema['collation'] ?? null );
		return array( "CREATE TABLE %i (\n  " . implode( ",\n  ", $lines ) . "\n) ENGINE=$engine DEFAULT CHARSET=$cs COLLATE=$co", $args );
	}

	/**
	 * The CREATE TABLE statement for an untrusted schema, fully prepared (for inspection and tests).
	 *
	 * @param string $target  physical table name.
	 * @param array  $schema  untrusted schema.
	 * @param array  $name_of suffix => physical name for foreign keys.
	 * @return string
	 */
	public static function build_create( $target, array $schema, array $name_of = array() ) {
		list( $tpl, $args ) = self::create_parts( $target, $schema, $name_of );
		return self::wpdb()->prepare( $tpl, $args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- template assembled in create_parts() from literal keywords only; every schema value is a %i/%d/%s argument.
	}

	/**
	 * Create table $target from an untrusted schema (any existing table of that name is dropped first).
	 *
	 * @param string $target  physical table name (a sf* work table).
	 * @param array  $schema  untrusted schema.
	 * @param array  $name_of suffix => physical name for foreign keys.
	 * @return bool
	 * @throws \InvalidArgumentException When the schema is not allowed.
	 */
	public static function create_table( $target, array $schema, array $name_of = array() ) {
		global $wpdb;
		list( $tpl, $args ) = self::create_parts( $target, $schema, $name_of );
		self::drop_table( $target );
		return false !== $wpdb->query( $wpdb->prepare( $tpl, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- template assembled in create_parts() from literal keywords only; every schema value is a %i/%d/%s argument.
	}

	/**
	 * Drop one table if it exists.
	 *
	 * @param string $name physical table name.
	 * @throws \InvalidArgumentException When the name is not a plain identifier.
	 */
	public static function drop_table( $name ) {
		global $wpdb;
		self::q( $name );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $name ) );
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
		global $wpdb;
		$table = $schema['table'] ?? $wpdb->prefix . $schema['suffix'];
		$names = array_column( $schema['columns'], 'name' );
		array_map( array( __CLASS__, 'q' ), array_merge( array( $table ), $names, $schema['pk'] ) ); // Identifier check before anything is built.
		$limit               = max( 1, min( 5000, (int) $limit ) );
		$pk                  = $schema['pk'];
		list( $own, $oargs ) = $all ? array( '', array() ) : self::own_rows_filter( $schema['suffix'], $leave ); // Backups copy every row.
		$tpl                 = 'SELECT ' . implode( ',', array_fill( 0, count( $names ), '%i' ) ) . ' FROM %i';
		$args                = array_merge( $names, array( $table ) );
		$conds               = array();
		if ( $pk && is_array( $cursor ) && count( $cursor ) === count( $pk ) && count( array_filter( $cursor, 'is_scalar' ) ) === count( $cursor ) ) { // Scalar values only: a nested array from a peer is not a cursor.
			$ors = array();
			foreach ( $pk as $i => $col ) {
				$and = array();
				for ( $j = 0; $j < $i; $j++ ) {
					$and[]  = '%i = %s';
					$args[] = $pk[ $j ];
					$args[] = (string) $cursor[ $j ];
				}
				$and[]  = '%i > %s';
				$args[] = $col;
				$args[] = (string) $cursor[ $i ];
				$ors[]  = '(' . implode( ' AND ', $and ) . ')';
			}
			$conds[] = '(' . implode( ' OR ', $ors ) . ')';
		}
		if ( $own ) {
			$conds[] = $own;
			$args    = array_merge( $args, $oargs );
		}
		$tpl .= $conds ? ' WHERE ' . implode( ' AND ', $conds ) : '';
		if ( $pk ) {
			$tpl .= ' ORDER BY ' . implode( ',', array_fill( 0, count( $pk ), '%i' ) ) . ' LIMIT %d';
			$args = array_merge( $args, $pk, array( $limit ) );
		} else {
			$tpl   .= ' LIMIT %d OFFSET %d';
			$args[] = $limit;
			$args[] = max( 0, (int) $cursor );
		}
		$w    = $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( $tpl, $args ), ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- keyset template built above from literal SQL and placeholders only; cursor values are %s arguments.
		if ( $w->last_error ) {
			throw new \RuntimeException( 'Database read failed.' );
		}
		$bin   = array_flip( self::binary_columns( $schema ) );
		$pkpos = array();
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
		$w->query( "SET SESSION sql_mode = CONCAT_WS(',', NULLIF(REPLACE(@@SESSION.sql_mode, 'NO_BACKSLASH_ESCAPES', ''), ''), 'NO_AUTO_VALUE_ON_ZERO')" ); // Defence in depth only: every statement is built with prepare(), safe under any sql_mode (tests/e2e/ddl.php runs both).
	}

	/**
	 * Insert decoded rows into $table with prepared statements; batches by statement size.
	 *
	 * @param string $table   physical table name.
	 * @param array  $columns column names.
	 * @param array  $rows    rows in transfer form (see decode_value()).
	 * @throws \InvalidArgumentException When a row does not match the columns.
	 * @throws \RuntimeException When the database refuses the insert.
	 */
	public static function insert_rows( $table, array $columns, array $rows ) {
		global $wpdb;
		$ncol = count( $columns );
		array_map( array( __CLASS__, 'q' ), array_merge( array( $table ), $columns ) );
		$head  = 'INSERT INTO %i (' . implode( ',', array_fill( 0, $ncol, '%i' ) ) . ') VALUES ';
		$hargs = array_merge( array( $table ), $columns );
		$max   = max( 65536, min( 8388608, (int) $wpdb->get_var( 'SELECT @@max_allowed_packet' ) - 65536 ) );
		$tpls  = array();
		$args  = array();
		$len   = 0;
		$flush = static function () use ( &$tpls, &$args, &$len, $head, $hargs, $wpdb ) {
			if ( $tpls ) {
				if ( false === $wpdb->query( $wpdb->prepare( $head . implode( ',', $tpls ), array_merge( $hargs, $args ) ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- template of literal SQL and placeholders only (NULL is written as the keyword, every other value is a %s argument).
					Log::add( 'error', 'db_insert_failed', substr( $wpdb->last_error, 0, 500 ) ); // Detail stays local; may quote row data.
					throw new \RuntimeException( 'Database insert failed (details in the activity log of the receiving site).' );
				}
			}
			$tpls = array();
			$args = array();
			$len  = 0;
		};
		foreach ( $rows as $r ) {
			if ( ! is_array( $r ) || count( $r ) !== $ncol ) {
				throw new \InvalidArgumentException( 'Row does not match the table columns.' );
			}
			$ph    = array();
			$vals  = array();
			$bytes = 2 + $ncol;
			foreach ( array_values( $r ) as $v ) {
				$v = self::decode_value( $v );
				if ( null === $v ) {
					$ph[] = 'NULL';
				} else {
					$ph[]   = '%s';
					$vals[] = $v;
					$bytes += 2 * strlen( $v ) + 2; // Escaping can double a value.
				}
			}
			if ( $tpls && $len + $bytes > $max ) {
				$flush();
			}
			$tpls[] = '(' . implode( ',', $ph ) . ')';
			$args   = array_merge( $args, $vals );
			$len   += $bytes;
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
					self::drop_table( $t );
				}
			}
		}
	}

	/**
	 * One atomic RENAME TABLE for [from1, to1, from2, to2, ...].
	 *
	 * @param string[] $pairs flat list of physical names.
	 * @return bool
	 */
	public static function rename( array $pairs ) {
		global $wpdb;
		array_map( array( __CLASS__, 'q' ), $pairs );
		$n = intdiv( count( $pairs ), 2 );
		return false !== $wpdb->query( $wpdb->prepare( 'RENAME TABLE ' . implode( ', ', array_fill( 0, $n, '%i TO %i' ) ), $pairs ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- list is array_fill() of the literal '%i TO %i' (count from $pairs); one statement keeps the swap atomic.
	}

	/**
	 * The only destructive DB step. Atomically swaps live tables for staged temp tables; the old live tables
	 * become sfb<key>_* and form the backup. Returns backup info.
	 */
	public static function swap( $key, array $suffixes, array $expected_counts ) {
		$w = self::wpdb();
		$done = self::swapped_already( $key, $suffixes, $expected_counts );
		if ( $done ) { // A retry after the RENAME ran but before its reply arrived: only finish the post-swap steps.
			Files::maintenance(
				static function () use ( $done, $key ) {
					self::after_swap( $done, $key, true );
				}
			);
			return array(
				'tables'   => $done,
				'verified' => false, // The pre-swap counts of this attempt are gone; the backup is not claimed as verified.
			);
		}
		$renames   = array();
		$tables    = array();
		$generated = self::with_generated(
			array_map(
				static function ( $s ) use ( $key ) {
					return self::key_table( 't', $key, $s );
				},
				$suffixes
			)
		);
		foreach ( $suffixes as $s ) {
			$live = self::live( $s );
			$tmp  = self::key_table( 't', $key, $s );
			$bak  = self::key_table( 'b', $key, $s );
			if ( ! self::table_exists( $tmp ) ) {
				throw new \RuntimeException( 'Staged table for ' . esc_html( $s ) . ' is missing.' );
			}
			$got = self::count( $tmp );
			if ( ! isset( $expected_counts[ $s ] ) || (int) $expected_counts[ $s ] !== $got ) {
				throw new \RuntimeException( 'Row count mismatch for ' . esc_html( $s ) . ' (expected ' . (int) ( $expected_counts[ $s ] ?? -1 ) . ', staged ' . (int) $got . '). Live data was not changed.' );
			}
			if ( in_array( $tmp, $generated, true ) && '' !== self::generated_reason( $s, self::schema( $s, false, $tmp ) ) ) { // ADR-015: the live table changed since staging.
				throw new \RuntimeException( 'Table ' . esc_html( $s ) . ' changed on this site during the migration (its generated columns no longer match). Live data was not changed.' );
			}
			$exists       = self::table_exists( $live );
			$tables[ $s ] = array(
				'live'     => $live,
				'backup'   => $exists ? $bak : null,
				'rows'     => $exists ? self::count( $live ) : null,
				'imported' => $got, // RENAME moves the staged rows unchanged; counting again would only widen the swap window.
			);
			if ( $exists ) {
				array_push( $renames, $live, $bak );
			}
			array_push( $renames, $tmp, $live );
		}
		if ( isset( $tables['options'] ) && $tables['options']['backup'] ) {
			// This site's own SiteCourier state travels inside the RENAME: if PHP dies right after it, the live
			// options still hold the keys that decrypt every connection secret.
			self::carry_own_options( $tables['options']['live'], self::key_table( 't', $key, 'options' ), true );
		}
		Files::maintenance(
			static function () use ( $renames, &$tables, $key ) {
				if ( ! self::rename( $renames ) ) {
					throw new \RuntimeException( 'Table swap failed; live data was not changed.' );
				}
				self::after_swap( $tables, $key, true );
			}
		);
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

	/**
	 * A swap whose RENAME already ran (no staged table left, every backup table present, live tables present).
	 * Returns the table map to finish with, or null when the swap has not happened.
	 */
	private static function swapped_already( $key, array $suffixes, array $expected_counts ) {
		$tables = array();
		foreach ( $suffixes as $s ) {
			$live = self::live( $s );
			$bak  = self::key_table( 'b', $key, $s );
			if ( self::table_exists( self::key_table( 't', $key, $s ) ) || ! self::table_exists( $live ) ) {
				return null;
			}
			$has_bak = self::table_exists( $bak );
			if ( ! $has_bak && self::count( $live ) !== (int) ( $expected_counts[ $s ] ?? -1 ) ) {
				return null; // A table that was new to this site must hold exactly what was staged, or this is not our swap.
			}
			$tables[ $s ] = array(
				'live'     => $live,
				'backup'   => $has_bak ? $bak : null,
				'rows'     => $has_bak ? self::count( $bak ) : null,
				'imported' => (int) ( $expected_counts[ $s ] ?? 0 ),
			);
		}
		// At least one backup table must exist, or nothing proves this job swapped (a brand-new table set has none).
		return $tables && array_filter( array_column( $tables, 'backup' ) ) ? $tables : null;
	}

	/** Copy this site's sitecourier_* options (and, for a migration, blog_public) from $from into $into. */
	private static function carry_own_options( $from, $into, $migrated ) {
		global $wpdb;
		$like = $wpdb->esc_like( 'sitecourier_' ) . '%';
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $into, $like ) );
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM %i WHERE option_name LIKE %s', $into, $from, $like ) );
		if ( $migrated ) { // A migration keeps this site's own search-engine visibility; a restore brings back exactly what was saved.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $into, 'blog_public' ) );
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM %i WHERE option_name = %s', $into, $from, 'blog_public' ) );
		}
	}

	/** Keep this site's own SiteCourier state and activation after its options table was replaced. Idempotent (also run when recovering an interrupted restore). */
	public static function after_swap( array $tables, $key, $migrated = false ) {
		$w = self::wpdb();
		if ( isset( $tables['options'] ) && $tables['options']['backup'] ) {
			// Usually already carried in by the swap itself; refreshed here from the pre-swap table so it is exact.
			self::carry_own_options( $tables['options']['backup'], $tables['options']['live'], $migrated );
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
		} catch ( \Throwable $e ) {
			Log::add( 'warning', 'elementor_cache', 'Elementor CSS cache could not be cleared: ' . $e->getMessage() );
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
				array_push( $renames, $live, $bak );
			}
			array_push( $renames, $t['backup'], $live );
		}
		if ( ! $renames ) {
			throw new \RuntimeException( 'Backup tables not found.' );
		}
		if ( isset( $tables['options'] ) && $tables['options']['backup'] ) { // Same as swap(): the RENAME carries this site's keys.
			self::carry_own_options( $tables['options']['live'], $backup_tables['options']['backup'], false );
		}
		if ( ! self::rename( $renames ) ) {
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
			$w->query( $w->prepare( 'CREATE TABLE %i LIKE %i', $bak, self::live( $suffix ) ) );
		}
		$page = self::rows( $schema, $cursor, $limit, true );
		self::import_session();
		list( $names, $rows ) = self::data_columns( $schema, $page['rows'] );
		self::insert_rows( $bak, $names, $rows );
		return $page['done'] ? true : $page['cursor'];
	}

	/** Whether a schema (from schema(), a peer or an archive) has a generated column. */
	public static function has_generated( array $schema ) {
		foreach ( (array) ( $schema['columns'] ?? array() ) as $c ) {
			if ( is_array( $c ) && ! empty( $c['generated'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Comparable column list (ADR-015): name, type, nullability and whether the column is generated.
	 * Integer display widths are dropped: MySQL 8 no longer reports them, MariaDB does, and they do not change storage.
	 */
	public static function fingerprint( array $schema ) {
		$out = array();
		foreach ( (array) ( $schema['columns'] ?? array() ) as $c ) {
			$c     = is_array( $c ) ? $c : array();
			$type  = strtolower( trim( is_string( $c['type'] ?? null ) ? $c['type'] : '' ) );
			$out[] = array(
				is_string( $c['name'] ?? null ) ? $c['name'] : '',
				(string) preg_replace( '/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '$1', $type ),
				! empty( $c['nullable'] ),
				! empty( $c['generated'] ),
			);
		}
		return $out;
	}

	/** '' when the two schemas have exactly the same columns, otherwise the first difference in words. */
	public static function column_mismatch( array $here, array $source ) {
		$a    = self::fingerprint( $here );
		$b    = self::fingerprint( $source );
		$text = static function ( $c ) {
			return substr( $c[0] . ' ' . $c[1] . ( $c[2] ? ' NULL' : ' NOT NULL' ) . ( $c[3] ? ' (generated)' : '' ), 0, 200 );
		};
		if ( count( $a ) !== count( $b ) ) {
			return sprintf( '%d columns here, %d on the source', count( $a ), count( $b ) );
		}
		foreach ( $a as $i => $c ) {
			if ( $c !== $b[ $i ] ) {
				return sprintf( 'column %d is "%s" here and "%s" on the source', $i + 1, $text( $c ), $text( $b[ $i ] ) );
			}
		}
		return '';
	}

	/** Why a table with generated columns cannot be staged from $source here ('' when it can). */
	public static function generated_reason( $suffix, array $source ) {
		$live = self::live( $suffix );
		if ( ! self::table_exists( $live ) ) {
			return 'the table does not exist on this site; activate the plugin that creates it, then try again';
		}
		return self::column_mismatch( self::schema( $suffix, false, $live ), $source );
	}

	/**
	 * Stage a table with generated columns: CREATE TABLE … LIKE this site's own live table, so the generation
	 * expressions are this site's and no SQL from the other side is ever run (ADR-015).
	 *
	 * @throws \InvalidArgumentException When the columns do not match exactly.
	 */
	public static function create_like( $target, $suffix, array $source ) {
		$why = self::generated_reason( $suffix, $source );
		if ( '' !== $why ) {
			/* translators: 1: table name, 2: the difference */
			throw new \InvalidArgumentException( esc_html( sprintf( __( 'Table %1$s has generated columns and does not match this site: %2$s.', 'sitecourier' ), sanitize_key( (string) $suffix ), $why ) ) );
		}
		self::drop_table( $target );
		$w = self::wpdb();
		return false !== $w->query( $w->prepare( 'CREATE TABLE %i LIKE %i', $target, self::live( $suffix ) ) );
	}

	/** Physical table names, out of $names, that have a generated column (one query). */
	public static function with_generated( array $names ) {
		if ( ! $names ) {
			return array();
		}
		array_map( array( __CLASS__, 'q' ), $names );
		$w = self::wpdb();
		return (array) $w->get_col( $w->prepare( "SELECT DISTINCT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (" . implode( ',', array_fill( 0, count( $names ), '%s' ) ) . ") AND (EXTRA LIKE '%%VIRTUAL%%' OR EXTRA LIKE '%%STORED%%' OR EXTRA LIKE '%%PERSISTENT%%')", $names ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only.
	}

	/**
	 * Column names and row values without generated columns, which the database computes itself and refuses values for.
	 *
	 * @param array $schema from schema().
	 * @param array $rows   rows in the schema's column order (as rows() returns them).
	 * @return array{0: string[], 1: array}
	 */
	public static function data_columns( array $schema, array $rows ) {
		$names = array();
		$keep  = array();
		foreach ( $schema['columns'] as $i => $c ) {
			if ( empty( $c['generated'] ) ) {
				$names[] = $c['name'];
				$keep[]  = $i;
			}
		}
		if ( count( $keep ) === count( $schema['columns'] ) ) {
			return array( $names, $rows );
		}
		foreach ( $rows as &$r ) {
			if ( is_array( $r ) ) { // Anything else is left for insert_rows() to refuse.
				$r = array_map(
					static function ( $i ) use ( $r ) {
						return $r[ $i ] ?? null;
					},
					$keep
				);
			}
		}
		unset( $r );
		return array( $names, $rows );
	}
}
