<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * The operations one site performs for a migration, whether asked locally or by a signed peer.
 * This is the trust boundary for remote input: every argument is validated here.
 */
class Ops {
	/** op => required scope ('' = any active connection). */
	const SCOPES = array(
		'info'             => '',
		'disconnect'       => '',
		'db_schema'        => 'db:read',
		'db_rows'          => 'db:read',
		'db_create'        => 'db:write',
		'db_insert'        => 'db:write',
		'db_count'         => 'db:write',
		'db_check'         => 'db:write',
		'db_swap'          => 'db:write',
		'orders_last'      => 'db:read',
		'orders_newer'     => 'db:write',
		'files_check'      => 'files:write',
		'files_manifest'   => 'files:read',
		'files_read'       => 'files:read',
		'files_write'      => 'files:write',
		'files_read_many'  => 'files:read',
		'files_write_many' => 'files:write',
		'files_finalize'   => 'files:write',
		'cleanup'          => 'db:write',
		'sync_index'       => 'db:read',
		'sync_get'         => 'db:read',
		'sync_put'         => 'db:write',
		'sync_trash'       => 'db:write',
		'sync_fields'      => 'db:read',
		'sync_resolve'     => 'db:read',
		'sync_snapshot'    => 'db:write',
		'backups'          => 'backup',
		'backup_restore'   => 'backup',
	);

	public static function run( $op, array $a, $env = null ) {
		if ( ! isset( self::SCOPES[ $op ] ) ) {
			throw new \InvalidArgumentException( 'Unknown operation.' );
		}
		$m = 'op_' . $op;
		return self::$m( $a, $env );
	}

	private static function key( array $a ) {
		if ( ! Security::is_job_key( $a['key'] ?? null ) ) {
			throw new \InvalidArgumentException( 'Invalid job key.' );
		}
		return $a['key'];
	}

	/** Validate a table suffix from a peer: it must name a table of this site (see Db::live), never another install's. */
	public static function suffix( $s, $must_exist = true ) {
		if ( ! Security::is_identifier( $s ) ) {
			throw new \InvalidArgumentException( 'Invalid table.' );
		}
		Db::live( $s );
		if ( $must_exist && ! isset( Db::tables()[ $s ] ) ) {
			throw new \InvalidArgumentException( 'Unknown table.' );
		}
		return $s;
	}

	private static function str( array $a, $k ) {
		if ( ! isset( $a[ $k ] ) || ! is_string( $a[ $k ] ) ) {
			throw new \InvalidArgumentException( 'Missing ' . esc_html( $k ) . '.' );
		}
		return $a[ $k ];
	}

	public static function op_info() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$posts  = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, MAX(post_modified_gmt) m FROM %i WHERE post_status NOT IN ('auto-draft','inherit','trash')", $wpdb->posts ), ARRAY_A );
		return array(
			'protocol'     => SITECOURIER_PROTOCOL,
			'features'     => array_values( array_filter( array( 'batch', function_exists( 'gzdecode' ) ? 'gzip' : '', 'leaveout', 'sync2', 'gencols', 'preflight' ) ) ),
			'version'      => SITECOURIER_VERSION,
			'env_id'       => get_option( 'sitecourier_env_id' ),
			'name'         => get_bloginfo( 'name' ),
			'home'         => home_url(),
			'siteurl'      => site_url(),
			'abspath'      => untrailingslashit( ABSPATH ),
			'content_dir'  => WP_CONTENT_DIR,
			'env_type'     => wp_get_environment_type(),
			'wp'           => get_bloginfo( 'version' ),
			'php'          => PHP_VERSION,
			'db'           => (string) $wpdb->get_var( 'SELECT VERSION()' ),
			'prefix'       => $wpdb->prefix,
			'multisite'    => is_multisite(),
			'tables'       => Db::tables(),
			'free_space'   => Storage::free_space(),
			'memory_limit' => wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ),
			'max_time'     => (int) ini_get( 'max_execution_time' ),
			'post_max'     => wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) ),
			'stylesheet'   => get_stylesheet(),
			'template'     => get_template(),
			'themes'       => array_keys( wp_get_themes() ),
			'plugins'      => array_keys( get_plugins() ),
			'active'       => array_values( (array) get_option( 'active_plugins', array() ) ),
			'counts'       => array(
				'posts'         => (int) $posts['n'],
				'last_modified' => $posts['m'],
				'users'         => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->users ) ),
				'comments'      => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->comments ) ),
				'orders'        => self::orders()['count'],
			),
		);
	}

	/**
	 * WooCommerce orders in the storage in use: wc_orders when WooCommerce is set to it, else shop_order posts (ADR-016).
	 * Refunds, trash and drafts are not orders here.
	 *
	 * @param string|null $since count only orders created after this GMT time.
	 * @return array{table: string, count: int, last: string|null}
	 */
	private static function orders( $since = null ) {
		global $wpdb;
		$hpos = 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' ) && Db::table_exists( $wpdb->prefix . 'wc_orders' );
		$c    = $hpos ? array( 'type', 'status', 'date_created_gmt' ) : array( 'post_type', 'post_status', 'post_date_gmt' );
		$r    = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) n, MAX(%i) m FROM %i WHERE %i = 'shop_order' AND %i NOT IN ('auto-draft','wc-checkout-draft','checkout-draft','trash') AND ( %d = 0 OR %i > %s )",
				$c[2],
				$hpos ? $wpdb->prefix . 'wc_orders' : $wpdb->posts,
				$c[0],
				$c[1],
				null === $since ? 0 : 1,
				$c[2],
				null === $since ? '1000-01-01 00:00:00' : $since // Never '': MySQL 8 rejects it as a date (error 1525) even behind "0 = 0 OR".
			),
			ARRAY_A
		);
		return array(
			'table' => $hpos ? 'wc_orders' : 'posts',
			'count' => (int) ( $r['n'] ?? 0 ),
			'last'  => $r['m'] ?? null,
		);
	}

	/** Creation time (GMT) of this site's latest order, or null. Not part of info(), which needs no scope. */
	public static function op_orders_last() {
		return array( 'last' => self::orders()['last'] );
	}

	/** Orders here created after `since` (GMT; null = all), and the table that holds them. */
	public static function op_orders_newer( array $a ) {
		$since = $a['since'] ?? null;
		if ( null !== $since && ! ( is_string( $since ) && preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $since ) ) ) {
			throw new \InvalidArgumentException( 'Invalid date.' );
		}
		$o = self::orders( $since );
		return array(
			'table' => $o['table'],
			'newer' => $o['count'],
		);
	}

	/** Which of the given file roots this site cannot write to. Writes nothing. */
	public static function op_files_check( array $a ) {
		$dirs = Files::roots();
		$bad  = array();
		foreach ( array_slice( (array) ( $a['roots'] ?? array() ), 0, 20 ) as $r ) {
			if ( ! is_string( $r ) || ! isset( $dirs[ $r ] ) ) {
				throw new \InvalidArgumentException( 'Unknown file root.' );
			}
			if ( ! Files::can_write( $dirs[ $r ] ) ) {
				$bad[] = $r;
			}
		}
		return array( 'unwritable' => $bad );
	}

	public static function op_disconnect( array $a, $env ) {
		if ( $env ) {
			Connections::set_status( (int) $env['id'], 'revoked' );
			Log::add( 'warning', 'connection_revoked_by_peer', sprintf( 'Connection "%s" was disconnected by the other site.', $env['name'] ) );
		}
		return array( 'ok' => true );
	}

	/** Leave-out options sent by the migrating site; validated here because the peer is not trusted. */
	private static function leave( array $a ) {
		$l = (array) ( $a['leave'] ?? array() );
		return array(
			'skip_spam'      => ! empty( $l['skip_spam'] ),
			'skip_revisions' => ! empty( $l['skip_revisions'] ),
			'empty'          => array_map( array( __CLASS__, 'suffix' ), array_values( (array) ( $l['empty'] ?? array() ) ) ),
		);
	}

	public static function op_db_schema( array $a ) {
		$out   = array();
		$leave = self::leave( $a );
		foreach ( (array) ( $a['tables'] ?? array() ) as $s ) {
			$out[ self::suffix( $s ) ] = Db::schema( $s, true, null, $leave );
		}
		return $out;
	}

	public static function op_db_rows( array $a ) {
		$schema = Db::schema( self::suffix( $a['suffix'] ?? null ), false );
		$cursor = $a['cursor'] ?? null;
		if ( null !== $cursor && ! is_int( $cursor ) && ! ( is_array( $cursor ) && count( array_filter( $cursor, 'is_scalar' ) ) === count( $cursor ) ) ) {
			throw new \InvalidArgumentException( 'Bad cursor.' );
		}
		return Db::rows( $schema, $cursor, (int) ( $a['limit'] ?? 500 ), false, self::leave( $a ) );
	}

	public static function op_db_create( array $a ) {
		global $wpdb;
		$key    = self::key( $a );
		$suffix = self::suffix( $a['suffix'] ?? null, false );
		if ( 0 === strpos( $wpdb->prefix, 'sf' ) && preg_match( '/^sf[tbo][a-z0-9]{6}_/', $wpdb->prefix ) ) {
			throw new \RuntimeException( 'Table prefix collides with SiteCourier work tables.' );
		}
		$names = array();
		foreach ( (array) ( $a['names'] ?? array() ) as $s ) {
			$names[ self::suffix( $s, false ) ] = Db::key_table( 't', $key, $s );
		}
		$tmp    = Db::key_table( 't', $key, $suffix );
		$schema = is_array( $a['schema'] ?? null ) ? $a['schema'] : array();
		Db::import_session();
		if ( Db::has_generated( $schema ) ? ! Db::create_like( $tmp, $suffix, $schema ) : ! Db::create_table( $tmp, $schema, $names ) ) { // LIKE our own table (ADR-015), or rebuilt from whitelisted parts, prepared.
			Log::add( 'error', 'db_create_failed', $suffix . ': ' . substr( $wpdb->last_error, 0, 500 ) );
			throw new \RuntimeException( 'Could not create table for ' . esc_html( $suffix ) . ' (details in the activity log of the receiving site).' );
		}
		return array( 'ok' => true );
	}

	/** Preflight for tables with generated columns (ADR-015): suffix => '' when it can be staged here, else the reason. */
	public static function op_db_check( array $a ) {
		if ( isset( $a['staged'] ) ) { // Is any of this job's staged tables still here? RENAME moves all or none, so then no swap happened.
			$key = self::key( $a );
			foreach ( array_slice( (array) $a['staged'], 0, 500 ) as $s ) {
				if ( Db::table_exists( Db::key_table( 't', $key, self::suffix( $s, false ) ) ) ) {
					return array( 'staged' => true );
				}
			}
			return array( 'staged' => false );
		}
		$out = array();
		foreach ( array_slice( (array) ( $a['tables'] ?? array() ), 0, 200, true ) as $s => $schema ) {
			$s         = self::suffix( $s, false );
			$out[ $s ] = Db::generated_reason( $s, is_array( $schema ) ? $schema : array() );
		}
		return $out;
	}

	public static function op_db_insert( array $a ) {
		$tmp  = Db::key_table( 't', self::key( $a ), self::suffix( $a['suffix'] ?? null, false ) );
		$cols = (array) ( $a['columns'] ?? array() );
		foreach ( $cols as $c ) {
			Db::q( $c );
		}
		if ( ! Db::table_exists( $tmp ) ) {
			throw new \RuntimeException( 'Staged table missing.' );
		}
		Db::import_session();
		Db::insert_rows( $tmp, $cols, (array) ( $a['rows'] ?? array() ) );
		return array( 'inserted' => count( (array) ( $a['rows'] ?? array() ) ) );
	}

	public static function op_db_count( array $a ) {
		$key = self::key( $a );
		$out = array();
		foreach ( (array) ( $a['suffixes'] ?? array() ) as $s ) {
			$t         = Db::key_table( 't', $key, self::suffix( $s, false ) );
			$out[ $s ] = Db::table_exists( $t ) ? Db::count( $t ) : null;
		}
		return $out;
	}

	public static function op_db_swap( array $a, $env = null ) {
		$key  = self::key( $a );
		$sufs = array();
		foreach ( (array) ( $a['suffixes'] ?? array() ) as $s ) {
			$sufs[] = self::suffix( $s, false );
		}
		ignore_user_abort( true ); // A dropped connection must not stop the swap half way; the driver's retry finds it done.
		$limit = (int) ini_get( 'max_execution_time' );
		if ( $limit > 0 && $limit < 120 && function_exists( 'set_time_limit' ) ) { // 0 already means no limit.
			set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- row counts on big tables.
		}
		$r  = Db::swap( $key, $sufs, array_map( 'intval', (array) ( $a['counts'] ?? array() ) ) );
		$id = Backups::record( $key, 'pre-migration', (string) ( $a['label'] ?? '' ), $r['tables'], $r['verified'], $env ? $env['id'] : null );
		return array(
			'backup_id' => $id,
			'verified'  => $r['verified'],
			'tables'    => array_column( $r['tables'], 'imported', null ) ? array_map(
				static function ( $t ) {
					return $t['imported'];
				},
				$r['tables']
			) : array(),
		);
	}

	public static function op_files_manifest( array $a ) {
		$only = isset( $a['only'] ) && is_array( $a['only'] ) ? array_values( array_filter( $a['only'], 'is_string' ) ) : null;
		return Files::manifest(
			self::str( $a, 'root' ),
			isset( $a['cursor'] ) && is_array( $a['cursor'] ) ? $a['cursor'] : null,
			array(
				'exclude' => (array) ( $a['exclude'] ?? array() ),
				'only'    => $only,
				'limit'   => (int) ( $a['limit'] ?? 2000 ),
			)
		);
	}

	public static function op_files_read( array $a ) {
		return Files::read( self::str( $a, 'root' ), self::str( $a, 'path' ), (int) ( $a['offset'] ?? 0 ), (int) ( $a['length'] ?? 2097152 ) );
	}

	public static function op_files_write( array $a ) {
		return Files::write( self::key( $a ), self::str( $a, 'root' ), self::str( $a, 'path' ), (int) ( $a['offset'] ?? 0 ), self::str( $a, 'data' ), self::str( $a, 'sha' ), (int) ( $a['size'] ?? -1 ), (string) ( $a['file_sha'] ?? '' ) );
	}

	/** Whole small files in one round trip, up to MAX_CHUNK bytes in total. Stops at the first file that does not fit. */
	public static function op_files_read_many( array $a ) {
		$out  = array();
		$left = Files::MAX_CHUNK;
		foreach ( array_slice( (array) ( $a['items'] ?? array() ), 0, 500 ) as $it ) {
			if ( ! is_array( $it ) || ! is_string( $it[0] ?? null ) || ! is_string( $it[1] ?? null ) ) {
				throw new \InvalidArgumentException( 'Invalid item.' );
			}
			try {
				$r = Files::read( $it[0], $it[1], 0, $left );
			} catch ( \InvalidArgumentException $e ) {
				$out[] = array( 'missing' => true );
				continue;
			}
			if ( $r['size'] > $left ) {
				break; // Too big for what is left; the caller sends it on its own.
			}
			$r['file_sha'] = $r['sha']; // Whole file read: hash what was actually sent.
			$left         -= $r['size'];
			$out[]         = $r;
		}
		return array( 'files' => $out );
	}

	/** Several whole files (offset 0) staged in one round trip. */
	public static function op_files_write_many( array $a ) {
		$key = self::key( $a );
		$n   = 0;
		foreach ( array_slice( (array) ( $a['items'] ?? array() ), 0, 500 ) as $it ) {
			$it = (array) $it;
			Files::write( $key, self::str( $it, 'root' ), self::str( $it, 'path' ), 0, self::str( $it, 'data' ), self::str( $it, 'sha' ), (int) ( $it['size'] ?? -1 ), self::str( $it, 'sha' ) );
			++$n;
		}
		return array( 'written' => $n );
	}

	public static function op_files_finalize( array $a, $env = null ) {
		$key = self::key( $a );
		$r   = Files::finalize( $key, (array) ( $a['items'] ?? array() ), (array) ( $a['deletes'] ?? array() ) );
		if ( Backups::by_key( $key ) || Files::backup_size( $key )['files'] || is_file( Storage::dir() . "/backup/$key/created.txt" ) ) {
			Backups::record( $key, 'pre-migration', (string) ( $a['label'] ?? '' ), null, true, $env ? $env['id'] : null ); // Only when something was actually backed up.
		}
		return $r;
	}

	public static function op_cleanup( array $a ) {
		$key = self::key( $a );
		Db::drop_key_tables( $key, 't' );
		Storage::remove( 'staging', $key );
		Storage::remove( 'work', $key );
		return array( 'ok' => true );
	}

	public static function op_sync_index( array $a ) {
		return Sync::op_index( $a );
	}

	public static function op_sync_get( array $a ) {
		return Sync::op_get( $a );
	}

	public static function op_sync_put( array $a ) {
		return Sync::op_put( $a );
	}

	public static function op_sync_trash( array $a ) {
		return Sync::op_trash( $a );
	}

	public static function op_sync_fields( array $a ) {
		return Sync::op_fields( $a );
	}

	public static function op_sync_resolve( array $a ) {
		return Sync::op_resolve( $a );
	}

	/** The snapshot is recorded for the connection that asked, so that site can list and restore it (see mine()). */
	public static function op_sync_snapshot( array $a, $env = null ) {
		return Sync::op_snapshot( $a, $env ? (int) $env['id'] : null );
	}

	/** A peer sees only the backups its own pushes made here; a local caller ($env null) sees all. */
	private static function mine( $b, $env ) {
		return $b && ( ! $env || (int) $b['env_id'] === (int) $env['id'] );
	}

	public static function op_backups( array $a = array(), $env = null ) {
		return array_values(
			array_filter(
				Backups::all(),
				static function ( $b ) use ( $env ) {
					return self::mine( $b, $env );
				}
			)
		);
	}

	/**
	 * Roll back. A peer may only undo its own push (the backup that push made), never restore anything else on
	 * this site; restoring any other backup needs an administrator here.
	 */
	public static function op_backup_restore( array $a, $env = null ) {
		$id = (int) ( $a['id'] ?? 0 );
		if ( ! self::mine( Backups::get( $id ), $env ) ) {
			throw new \InvalidArgumentException( 'That backup was not made by this connection. Restore it from the SiteCourier dashboard of that site.' );
		}
		return Backups::restore( $id, microtime( true ) + 15 );
	}
}
