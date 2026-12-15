<?php
namespace SiteCourier;

use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Manage SiteCourier migrations, environments and backups.
 */
class Cli {

	private static function out( $data, $assoc, $fields = null ) {
		$format = $assoc['format'] ?? 'table';
		if ( 'json' === $format || ! is_array( $data ) || ! isset( $data[0] ) ) {
			WP_CLI::line( wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		WP_CLI\Utils\format_items( $format, $data, $fields ?: array_keys( $data[0] ) );
	}

	private static function check( $r ) {
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		return $r;
	}

	/**
	 * Show this site's SiteCourier identity and environment.
	 *
	 * [--format=<format>]
	 * : table or json.
	 */
	public function info( $args, $assoc ) {
		$i = Ops::op_info();
		unset( $i['tables'] );
		self::out( $i, array( 'format' => 'json' ) );
	}

	/**
	 * Generate a one-time connection key (valid 15 minutes) for another site to use.
	 *
	 * [--scopes=<scopes>]
	 * : Comma-separated: db:read,db:write,files:read,files:write,backup. Default: db:read,files:read (the other site can only pull from here).
	 */
	public function key( $args, $assoc ) {
		$scopes = isset( $assoc['scopes'] ) ? explode( ',', $assoc['scopes'] ) : array();
		$r      = Connections::create_code( $scopes );
		WP_CLI::line( $r['connection'] );
	}

	/**
	 * Connect to another site using its connection key. The other site must then approve.
	 *
	 * <key>
	 * : Connection key from the other site.
	 * [--name=<name>]
	 * : Display name.
	 * [--type=<type>]
	 * : local, development, staging, production or custom.
	 * [--client=<client>]
	 * : Client name.
	 * [--project=<project>]
	 * : Project name.
	 */
	public function connect( $args, $assoc ) {
		$r = self::check(
			Connections::connect(
				$args[0],
				array(
					'name'     => $assoc['name'] ?? '',
					'env_type' => $assoc['type'] ?? 'custom',
					'client'   => $assoc['client'] ?? '',
					'project'  => $assoc['project'] ?? '',
				)
			)
		);
		WP_CLI::success( sprintf( 'Requested connection to %s (environment #%d). Approve it on that site, then run: wp sitecourier ping %d', $r['url'], $r['id'], $r['id'] ) );
	}

	/**
	 * List environments (outgoing) and connection requests (incoming).
	 *
	 * [--format=<format>]
	 * : table or json.
	 */
	public function envs( $args, $assoc ) {
		self::out( Connections::all(), $assoc, array( 'id', 'name', 'url', 'direction', 'status', 'env_type', 'client', 'project', 'last_seen' ) );
	}

	/**
	 * Approve a pending incoming connection.
	 *
	 * <id>
	 * : Id.
	 */
	public function approve( $args ) {
		Connections::approve( (int) $args[0] ) ? WP_CLI::success( 'Approved.' ) : WP_CLI::error( 'Nothing to approve.' );
	}

	/**
	 * Revoke a connection.
	 *
	 * <id>
	 * : Id.
	 */
	public function revoke( $args ) {
		Connections::revoke( (int) $args[0] ) ? WP_CLI::success( 'Revoked.' ) : WP_CLI::error( 'Not found.' );
	}

	/**
	 * Check an outgoing connection (activates it once the other site approved).
	 *
	 * <id>
	 * : Id.
	 */
	public function ping( $args ) {
		$r = self::check( Connections::ping( (int) $args[0] ) );
		WP_CLI::success( 'Status: ' . $r['status'] );
	}

	/**
	 * Push to or pull from a connected environment.
	 *
	 * <env-id>
	 * : Environment id (see wp sitecourier envs).
	 *
	 * --direction=<direction>
	 * : push or pull
	 *
	 * [--db]
	 * : Include the database.
	 *
	 * [--tables=<tables>]
	 * : Comma-separated table names without prefix (default: all).
	 *
	 * [--files=<roots>]
	 * : Comma-separated: uploads,themes,plugins,mu-plugins,languages,content
	 *
	 * [--exclude=<patterns>]
	 * : Comma-separated glob patterns.
	 *
	 * [--replace=<pairs>]
	 * : Extra replacements "from=>to", separated by "|".
	 *
	 * [--mirror]
	 * : Delete destination files that do not exist on the source (they are kept in the backup).
	 *
	 * [--skip-spam]
	 * : Leave out spam comments (and their metadata).
	 *
	 * [--skip-revisions]
	 * : Leave out post revisions (and their metadata).
	 *
	 * [--empty-tables=<tables>]
	 * : Comma-separated table names without prefix to copy empty (structure only), e.g. woocommerce_sessions,actionscheduler_logs.
	 *
	 * [--dry-run]
	 * : Preview only; nothing is changed.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 */
	public function migrate( $args, $assoc ) {
		$env = Connections::get( (int) $args[0] );
		if ( ! $env ) {
			WP_CLI::error( 'Environment not found.' );
		}
		$dir   = $assoc['direction'] ?? '';
		$files = array();
		foreach ( array_filter( explode( ',', $assoc['files'] ?? '' ) ) as $root ) {
			$files[ $root ] = true;
		}
		$rep = array();
		foreach ( array_filter( explode( '|', $assoc['replace'] ?? '' ) ) as $pair ) {
			$rep[] = array_map( 'trim', explode( '=>', $pair, 2 ) );
		}
		$host = 'push' === $dir ? wp_parse_url( $env['url'], PHP_URL_HOST ) : wp_parse_url( home_url(), PHP_URL_HOST );
		$dry  = isset( $assoc['dry-run'] );
		if ( ! $dry ) {
			WP_CLI::confirm( sprintf( 'This overwrites the selected data on %s (a backup is taken first). Continue?', $host ), $assoc );
		}
		$job = self::check(
			Jobs::create(
				array(
					'type'         => 'migrate',
					'env_id'       => (int) $env['id'],
					'direction'    => $dir,
					'dry_run'      => $dry,
					'confirm'      => $host,
					'components'   => array(
						'db'     => isset( $assoc['db'] ),
						'tables' => isset( $assoc['tables'] ) ? explode( ',', $assoc['tables'] ) : null,
						'files'  => $files,
					),
					'exclude'      => array_filter( explode( ',', $assoc['exclude'] ?? '' ) ),
					'replacements' => $rep,
					'options'      => array(
						'mirror'         => isset( $assoc['mirror'] ),
						'skip_spam'      => isset( $assoc['skip-spam'] ),
						'skip_revisions' => isset( $assoc['skip-revisions'] ),
						'empty_tables'   => array_filter( explode( ',', $assoc['empty-tables'] ?? '' ) ),
					),
				)
			)
		);
		$this->run( array( $job['id'] ), $assoc );
	}

	/**
	 * Find and replace text in this site's database. Serialized, JSON and URL-encoded values stay valid.
	 * A real run first takes a backup of the tables it changes (restore it with `wp sitecourier rollback <job-id>`).
	 *
	 * <find>
	 * : Text to find. A match directly followed by a letter, digit, "_" or "-" is left alone.
	 *
	 * <replace>
	 * : Replacement text.
	 *
	 * [<more>...]
	 * : More find/replace pairs, in the same order.
	 *
	 * [--tables=<tables>]
	 * : Comma-separated table names without prefix (default: all).
	 *
	 * [--dry-run]
	 * : Report what would change; nothing is changed.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 */
	public function replace( $args, $assoc ) {
		if ( count( $args ) % 2 ) {
			WP_CLI::error( 'Give every <find> a <replace>.' );
		}
		$dry  = isset( $assoc['dry-run'] );
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! $dry ) {
			WP_CLI::confirm( sprintf( 'This changes the database of %s (a backup of the affected tables is taken first). Continue?', $host ), $assoc );
		}
		$job = self::check(
			Jobs::create(
				array(
					'type'    => 'replace',
					'pairs'   => array_chunk( $args, 2 ),
					'tables'  => isset( $assoc['tables'] ) ? array_filter( explode( ',', $assoc['tables'] ) ) : null,
					'dry_run' => $dry,
					'confirm' => $host,
				)
			)
		);
		$this->run( array( $job['id'] ), $assoc );
	}

	/**
	 * Run (or continue) a job in this process until it finishes.
	 *
	 * <job-id>
	 * : Job id.
	 */
	public function run( $args, $assoc = array() ) {
		$id   = (int) $args[0];
		$last = '';
		WP_CLI::log( "Running job #$id" );
		do {
			$j = Jobs::step( $id );
			if ( ! $j ) {
				WP_CLI::error( 'Job not found.' );
			}
			$p    = $j['progress'];
			$line = sprintf( '[%s] %s tables %d/%d rows %d/%d files %d/%d %s', $j['status'], $j['stage'], $p['tables_done'] ?? 0, $p['tables_total'] ?? 0, $p['rows_done'] ?? 0, $p['rows_total'] ?? 0, $p['files_done'] ?? 0, $p['files_total'] ?? 0, size_format( $p['bytes_done'] ?? 0 ) );
			if ( $line !== $last ) {
				WP_CLI::log( $line );
				$last = $line;
			}
			if ( in_array( $j['status'], Jobs::RUNNABLE, true ) && (int) $j['locked_until'] > time() ) {
				sleep( 1 ); // Another runner (cron or browser) holds the lock.
			}
		} while ( in_array( $j['status'], Jobs::RUNNABLE, true ) );
		foreach ( (array) ( $j['report']['warnings'] ?? array() ) as $w ) {
			WP_CLI::warning( $w );
		}
		if ( 'completed' === $j['status'] ) {
			WP_CLI::line( wp_json_encode( array_diff_key( $j['report'], array( 'replacements' => 1 ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			WP_CLI::success( sprintf( 'Job #%d completed.', $id ) );
		} else {
			WP_CLI::error( sprintf( 'Job #%d %s: %s', $id, $j['status'], $j['error'] ), 'failed' === $j['status'] );
		}
	}

	/**
	 * List recent jobs.
	 *
	 * [--format=<format>]
	 * : table or json.
	 */
	public function jobs( $args, $assoc ) {
		$rows = array_map(
			static function ( $j ) {
				return array(
					'id'      => $j['id'],
					'type'    => $j['type'],
					'status'  => $j['status'],
					'stage'   => $j['stage'],
					'env_id'  => $j['env_id'],
					'dry_run' => $j['dry_run'] ? 'yes' : '',
					'created' => $j['created_at'],
					'error'   => $j['error'],
				);
			},
			Jobs::all( array( 'limit' => 30 ) )
		);
		self::out( $rows, $assoc );
	}

	/**
	 * Show one job with its report.
	 *
	 * <job-id>
	 * : Job id.
	 */
	public function job( $args ) {
		$j = Jobs::get( (int) $args[0] );
		if ( ! $j ) {
			WP_CLI::error( 'Not found.' );
		}
		unset( $j['state'] );
		WP_CLI::line( wp_json_encode( $j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Pause, resume, cancel or approve a job.
	 *
	 * <action>
	 * : Action.
	 * <job-id>
	 * : Job id.
	 */
	public function job_action( $args ) {
		self::check( Jobs::action( (int) $args[1], $args[0] ) );
		WP_CLI::success( 'Done.' );
	}

	/**
	 * Create a manual backup of this site.
	 *
	 * [--tables=<tables>]
	 * : Comma-separated table names without prefix.
	 * [--roots=<roots>]
	 * : Comma-separated file roots. Default: themes,plugins,mu-plugins
	 * [--no-db]
	 * : Skip the database.
	 * [--label=<label>]
	 * : Label for the backup.
	 */
	public function backup( $args, $assoc ) {
		$job = self::check(
			Jobs::create(
				array(
					'type'   => 'backup',
					'db'     => ! isset( $assoc['no-db'] ) && ( $assoc['db'] ?? true ),
					'tables' => isset( $assoc['tables'] ) ? explode( ',', $assoc['tables'] ) : null,
					'roots'  => isset( $assoc['roots'] ) ? array_filter( explode( ',', $assoc['roots'] ) ) : array( 'themes', 'plugins', 'mu-plugins' ),
					'label'  => $assoc['label'] ?? '',
				)
			)
		);
		$this->run( array( $job['id'] ) );
	}

	/**
	 * List backups on this site.
	 *
	 * [--format=<format>]
	 * : table or json.
	 */
	public function backups( $args, $assoc ) {
		$rows = array_map(
			static function ( $b ) {
				return array(
					'id'       => $b['id'],
					'kind'     => $b['kind'],
					'label'    => $b['label'],
					'status'   => $b['status'],
					'verified' => $b['verified'] ? 'yes' : 'no',
					'tables'   => count( (array) $b['tables'] ),
					'files'    => $b['files']['files'] ?? 0,
					'created'  => $b['created_at'],
				);
			},
			Backups::all()
		);
		self::out( $rows, $assoc );
	}

	/**
	 * Restore a backup on this site, or on a connected environment with --env.
	 *
	 * <backup-id>
	 * : Backup id.
	 * [--env=<env-id>]
	 * : Restore on this connected environment instead of here.
	 * [--yes]
	 * : Skip the confirmation prompt.
	 */
	public function restore( $args, $assoc ) {
		$env  = isset( $assoc['env'] ) ? Connections::get( (int) $assoc['env'] ) : null;
		$host = $env ? wp_parse_url( $env['url'], PHP_URL_HOST ) : wp_parse_url( home_url(), PHP_URL_HOST );
		WP_CLI::confirm( "Restore backup #{$args[0]} on $host? Current data is saved as a new backup first.", $assoc );
		$job = self::check(
			Jobs::create(
				array(
					'type'      => 'restore',
					'backup_id' => (int) $args[0],
					'env_id'    => $env ? (int) $env['id'] : 0,
					'confirm'   => $host,
				)
			)
		);
		$this->run( array( $job['id'] ) );
	}

	/**
	 * Roll back the destination of a migration job to the backup taken before it.
	 *
	 * <job-id>
	 * : Job id.
	 * [--yes]
	 * : Skip the confirmation prompt.
	 */
	public function rollback( $args, $assoc ) {
		$j = Jobs::get( (int) $args[0] );
		if ( ! $j || empty( $j['report']['backup_id'] ) ) {
			WP_CLI::error( 'That job has no backup.' );
		}
		$push = 'push' === ( $j['params']['direction'] ?? '' );
		$env  = $push ? Connections::get( (int) $j['env_id'] ) : null;
		$host = $env ? wp_parse_url( $env['url'], PHP_URL_HOST ) : wp_parse_url( home_url(), PHP_URL_HOST );
		WP_CLI::confirm( "Roll back $host to its state before job #{$j['id']}?", $assoc );
		$job = self::check(
			Jobs::create(
				array(
					'type'      => 'restore',
					'backup_id' => (int) $j['report']['backup_id'],
					'env_id'    => $env ? (int) $env['id'] : 0,
					'confirm'   => $host,
					'label'     => 'Roll back job #' . $j['id'],
				)
			)
		);
		$this->run( array( $job['id'] ) );
	}

	/**
	 * List profiles or run one.
	 *
	 * <action>
	 * : list or run
	 * [<id>]
	 * : Profile id.
	 * [--yes]
	 * : Skip the confirmation prompt.
	 */
	public function profile( $args, $assoc ) {
		if ( 'run' === $args[0] ) {
			$p = Profiles::get( (int) ( $args[1] ?? 0 ) );
			if ( ! $p ) {
				WP_CLI::error( 'Profile not found.' );
			}
			$env  = Connections::get( (int) $p['env_id'] );
			$host = 'pull' === ( $p['params']['direction'] ?? '' ) ? wp_parse_url( home_url(), PHP_URL_HOST ) : wp_parse_url( $env['url'], PHP_URL_HOST );
			WP_CLI::confirm( "Run profile \"{$p['name']}\" (destination $host)?", $assoc );
			$job = self::check( Profiles::run( $p['id'], $host ) );
			$this->run( array( $job['id'] ) );
			return;
		}
		self::out(
			array_map(
				static function ( $p ) {
					return array(
						'id'        => $p['id'],
						'name'      => $p['name'],
						'env_id'    => $p['env_id'],
						'direction' => $p['params']['direction'] ?? '',
						'schedule'  => $p['schedule'],
						'last_run'  => $p['last_run'],
					);
				},
				Profiles::all()
			),
			$assoc
		);
	}
}
