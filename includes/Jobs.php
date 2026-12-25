<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * Persistent, resumable jobs. step() does a time-boxed slice of work under a DB lock; the browser,
 * WP-Cron and WP-CLI all call the same step(). Cursors only advance after a unit of work succeeds.
 */
class Jobs {
	const ROOTS       = array( 'uploads', 'themes', 'plugins', 'mu-plugins', 'languages', 'content' );
	const RUNNABLE    = array( 'pending', 'running' );
	const MAX_RETRIES = 5;

	private static function t() {
		return Schema::table( 'jobs' );
	}

	/* ====================== creation & lifecycle ====================== */

	/**
	 * Validate input and create a job. Destructive jobs need $in['confirm'] equal to the destination host.
	 *
	 * @return array|\WP_Error
	 */
	public static function create( array $in, $user_id = null ) {
		global $wpdb;
		$type = $in['type'] ?? 'migrate';
		$dry  = in_array( $type, array( 'migrate', 'replace' ), true ) && ! empty( $in['dry_run'] ); // Only migrations and find & replace have a dry run.
		$p    = array( 'label' => substr( sanitize_text_field( $in['label'] ?? '' ), 0, 190 ) );
		$env  = null;

		if ( 'migrate' === $type ) {
			$env = Connections::get( (int) ( $in['env_id'] ?? 0 ) );
			if ( ! $env || 'outgoing' !== $env['direction'] || 'active' !== $env['status'] ) {
				return new \WP_Error( 'sitecourier_job', __( 'Choose a connected environment that is active.', 'sitecourier' ) );
			}
			$p['direction'] = 'pull' === ( $in['direction'] ?? '' ) ? 'pull' : 'push';
			$c              = (array) ( $in['components'] ?? array() );
			$p['db']        = ! empty( $c['db'] );
			$p['tables']    = isset( $c['tables'] ) && is_array( $c['tables'] ) ? array_values( array_filter( $c['tables'], array( Security::class, 'is_identifier' ) ) ) : null;
			$p['roots']     = array();
			foreach ( self::ROOTS as $r ) {
				$v = $c['files'][ $r ] ?? false;
				if ( true === $v || ( is_array( $v ) && $v ) ) {
					$p['roots'][ $r ] = is_array( $v ) ? array_values( array_filter( $v, 'is_string' ) ) : true;
				}
			}
			if ( ! $p['db'] && ! $p['roots'] ) {
				return new \WP_Error( 'sitecourier_job', __( 'Select at least one thing to migrate.', 'sitecourier' ) );
			}
			$p['exclude']      = array_values( array_filter( array_map( 'sanitize_text_field', (array) ( $in['exclude'] ?? array() ) ) ) );
			$p['replacements'] = array();
			foreach ( (array) ( $in['replacements'] ?? array() ) as $r ) {
				if ( is_array( $r ) && isset( $r[0], $r[1] ) && is_string( $r[0] ) && is_string( $r[1] ) && '' !== $r[0] ) {
					$p['replacements'][] = array( $r[0], $r[1] );
				}
			}
			$p['replace_guids']  = ! empty( $in['options']['replace_guids'] );
			$p['mirror']         = ! empty( $in['options']['mirror'] );
			$p['skip_spam']      = ! empty( $in['options']['skip_spam'] );
			$p['skip_revisions'] = ! empty( $in['options']['skip_revisions'] );
			$p['empty_tables']   = array_values( array_unique( array_map( 'strval', (array) ( $in['options']['empty_tables'] ?? array() ) ) ) );
			foreach ( $p['empty_tables'] as $s ) {
				if ( ! Security::is_identifier( $s ) ) {
					return new \WP_Error( 'sitecourier_job', __( 'Invalid table name in the list of tables to copy empty.', 'sitecourier' ) );
				}
			}
			$p['rows']  = max( 10, min( 5000, (int) ( $in['options']['rows'] ?? Settings::get( 'rows_per_batch' ) ) ) );
			$p['chunk'] = max( 65536, min( Files::MAX_CHUNK, (int) ( $in['options']['chunk'] ?? Settings::get( 'chunk_bytes' ) ) ) );
			$need       = 'push' === $p['direction'] ? array( 'db:write', 'files:write' ) : array( 'db:read', 'files:read' );
			$scopes     = explode( ',', $env['scopes'] );
			if ( ( $p['db'] && ! in_array( $need[0], $scopes, true ) ) || ( $p['roots'] && ! in_array( $need[1], $scopes, true ) ) ) {
				return new \WP_Error( 'sitecourier_scope', __( 'The other site did not grant this connection permission for that direction.', 'sitecourier' ) );
			}
			$dest_host = 'push' === $p['direction'] ? wp_parse_url( $env['url'], PHP_URL_HOST ) : wp_parse_url( home_url(), PHP_URL_HOST );
			if ( ! $dry && strtolower( trim( (string) ( $in['confirm'] ?? '' ) ) ) !== strtolower( (string) $dest_host ) ) {
				return new \WP_Error( 'sitecourier_confirm', sprintf( /* translators: %s: domain name */ __( 'To confirm, type the destination domain: %s', 'sitecourier' ), $dest_host ) );
			}
			$production = 'push' === $p['direction'] ? 'production' === $env['env_type'] : 'production' === wp_get_environment_type();
		} elseif ( 'backup' === $type ) {
			$p['tables'] = isset( $in['tables'] ) && is_array( $in['tables'] ) ? array_values( array_filter( $in['tables'], array( Security::class, 'is_identifier' ) ) ) : null;
			$p['roots']  = array_values( array_intersect( self::ROOTS, (array) ( $in['roots'] ?? array( 'themes', 'plugins', 'mu-plugins' ) ) ) );
			$p['db']     = ! isset( $in['db'] ) || ! empty( $in['db'] );
			$production  = false;
		} elseif ( 'replace' === $type ) {
			if ( count( (array) ( $in['pairs'] ?? array() ) ) > 20 ) {
				return new \WP_Error( 'sitecourier_job', __( 'At most 20 find and replace pairs are allowed.', 'sitecourier' ) );
			}
			$p['pairs'] = array();
			foreach ( (array) ( $in['pairs'] ?? array() ) as $r ) {
				if ( is_array( $r ) && isset( $r[0], $r[1] ) && is_string( $r[0] ) && is_string( $r[1] ) && '' !== $r[0] && $r[0] !== $r[1] ) {
					$p['pairs'][] = array( $r[0], $r[1] );
				}
			}
			if ( ! $p['pairs'] ) {
				return new \WP_Error( 'sitecourier_job', __( 'Enter the text to find and a different text to replace it with.', 'sitecourier' ) );
			}
			$p['tables'] = null;
			if ( isset( $in['tables'] ) ) { // Absent means every table; an empty list is a mistake, not "all".
				$p['tables'] = is_array( $in['tables'] ) ? array_values( array_unique( array_map( 'strval', $in['tables'] ) ) ) : array();
				if ( ! $p['tables'] || array_diff( $p['tables'], array_keys( Db::tables() ) ) ) {
					return new \WP_Error( 'sitecourier_job', __( 'Choose at least one table of this site.', 'sitecourier' ) );
				}
			}
			$host = wp_parse_url( home_url(), PHP_URL_HOST );
			if ( ! $dry && strtolower( trim( (string) ( $in['confirm'] ?? '' ) ) ) !== strtolower( (string) $host ) ) {
				return new \WP_Error( 'sitecourier_confirm', sprintf( /* translators: %s: domain name */ __( 'To confirm, type the domain of this site: %s', 'sitecourier' ), $host ) );
			}
			$production = 'production' === wp_get_environment_type();
		} elseif ( 'restore' === $type ) {
			$p['backup_id'] = (int) ( $in['backup_id'] ?? 0 );
			if ( ! empty( $in['env_id'] ) ) {
				$env = Connections::get( (int) $in['env_id'] );
				if ( ! $env || 'outgoing' !== $env['direction'] || 'active' !== $env['status'] ) {
					return new \WP_Error( 'sitecourier_job', __( 'Environment not available.', 'sitecourier' ) );
				}
			} elseif ( ! Backups::get( $p['backup_id'] ) ) {
				return new \WP_Error( 'sitecourier_job', __( 'Backup not found.', 'sitecourier' ) );
			}
			$host = $env ? wp_parse_url( $env['url'], PHP_URL_HOST ) : wp_parse_url( home_url(), PHP_URL_HOST );
			if ( strtolower( trim( (string) ( $in['confirm'] ?? '' ) ) ) !== strtolower( (string) $host ) ) {
				return new \WP_Error( 'sitecourier_confirm', sprintf( /* translators: %s: domain name */ __( 'To confirm, type the domain being restored: %s', 'sitecourier' ), $host ) );
			}
			$production = $env ? 'production' === $env['env_type'] : 'production' === wp_get_environment_type();
		} elseif ( 'export' === $type ) {
			$p['backup_id'] = (int) ( $in['backup_id'] ?? 0 );
			if ( ! Backups::get( $p['backup_id'] ) ) {
				return new \WP_Error( 'sitecourier_job', __( 'Backup not found.', 'sitecourier' ) );
			}
			$p['upload_to']  = array_values( array_filter( array_map( 'sanitize_key', (array) ( $in['upload_to'] ?? array() ) ), array( Offsite::class, 'get' ) ) );
			$p['remove_zip'] = ! empty( $in['remove_zip'] ) && $p['upload_to'];
			$production      = false;
		} elseif ( 'import' === $type ) {
			$p['upload'] = (string) ( $in['upload'] ?? '' );
			if ( isset( $in['from']['target'], $in['from']['id'] ) && Offsite::get( (string) $in['from']['target'] ) ) { // Download from offsite storage first.
				$p['upload'] = strtolower( wp_generate_password( 6, false ) );
				$p['from']   = array(
					'target' => (string) $in['from']['target'],
					'id'     => substr( (string) $in['from']['id'], 0, 1024 ),
				);
				Storage::path( 'work', $p['upload'] );
			} elseif ( ! Security::is_job_key( $p['upload'] ) || ! is_file( Storage::dir() . '/work/' . $p['upload'] . '/import.zip' ) ) {
				return new \WP_Error( 'sitecourier_job', __( 'Upload not found.', 'sitecourier' ) );
			}
			$production = false;
		} else {
			return new \WP_Error( 'sitecourier_job', __( 'Unknown job type.', 'sitecourier' ) );
		}

		$local = static function ( $t, $env_id ) {
			// Replace and local restore rewrite this site's own database, which has no environment.
			return 'replace' === $t || ( 'restore' === $t && ! $env_id );
		};
		$pull  = static function ( $t, $dir ) {
			return 'migrate' === $t && 'pull' === $dir;
		};
		$me = $local( $type, (int) ( $env['id'] ?? 0 ) );
		// R-10: check and insert under one named lock, so two admins cannot both pass the busy check.
		$lock = 'sitecourier_job_create_' . md5( $wpdb->prefix );
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
			return new \WP_Error( 'sitecourier_busy', __( 'Another job is being started right now. Try again in a moment.', 'sitecourier' ) );
		}
		$job = self::create_locked( $type, $env, $p, $in, $dry, $production, $user_id, $me, $local, $pull );
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		return $job;
	}

	/** The busy check and the insert of create(), run while the creation lock is held. */
	private static function create_locked( $type, $env, array $p, array $in, $dry, $production, $user_id, $me, callable $local, callable $pull ) {
		global $wpdb;
		foreach ( self::all( array( 'status' => self::RUNNABLE ) ) as $other ) {
			$o = $local( $other['type'], (int) $other['env_id'] );
			if ( ! $dry && ! $other['dry_run'] && ( ( $me && ( $o || $pull( $other['type'], $other['params']['direction'] ?? '' ) ) ) || ( $o && $pull( $type, $p['direction'] ?? '' ) ) ) ) {
				return new \WP_Error( 'sitecourier_busy', __( 'Another job that changes this site is still running.', 'sitecourier' ) );
			}
			if ( (int) $other['env_id'] === (int) ( $env['id'] ?? 0 ) && ! $dry && ! $other['dry_run'] && ! in_array( $type, array( 'export', 'import' ), true ) ) { // Zips only read backups.
				return new \WP_Error( 'sitecourier_busy', __( 'Another job for this environment is still running.', 'sitecourier' ) );
			}
		}
		$p      = apply_filters( 'sitecourier_job_params', $p, $type, $env );
		$status = ( ! $dry && $production && Settings::get( 'production_approval' ) ) ? 'awaiting_approval' : 'pending';
		$now    = current_time( 'mysql', true );
		$wpdb->insert(
			self::t(),
			array(
				'job_key'    => strtolower( wp_generate_password( 6, false ) ),
				'type'       => $type,
				'status'     => $status,
				'stage'      => 'pending',
				'env_id'     => $env ? (int) $env['id'] : null,
				'profile_id' => isset( $in['profile_id'] ) ? (int) $in['profile_id'] : null,
				'dry_run'    => (int) $dry,
				'params'     => wp_json_encode( $p ),
				'state'      => '{}',
				'progress'   => '{}',
				'created_by' => null === $user_id ? get_current_user_id() : (int) $user_id,
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		$id = (int) $wpdb->insert_id;
		Log::add( 'info', 'job_created', sprintf( '%s job #%d created%s%s.', ucfirst( $type ), $id, $env ? ' for "' . $env['name'] . '"' : '', $dry ? ' (dry run)' : '' ), $id );
		if ( 'awaiting_approval' === $status ) {
			Log::add( 'warning', 'job_needs_approval', sprintf( 'Job #%d targets production and needs approval by another administrator.', $id ), $id );
		}
		Plugin::schedule_tick();
		$job = self::get( $id );
		if ( 'migrate' === $type && ! $dry && $p['db'] && 'pull' === $p['direction'] && null === $user_id ) {
			$job['relogin'] = Plugin::relogin_token(); // Shown once, to the admin who started the pull.
		}
		return $job;
	}

	public static function get( $id ) {
		global $wpdb;
		$j = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::t(), $id ), ARRAY_A );
		if ( ! $j ) {
			return null;
		}
		foreach ( array( 'params', 'state', 'progress', 'report' ) as $k ) {
			$j[ $k ] = $j[ $k ] ? json_decode( $j[ $k ], true ) : array();
		}
		if ( ! empty( $j['plan'] ) ) { // P-7: the plan (table schemas) is written once, not with every cursor update.
			$j['state']['plan'] = json_decode( $j['plan'], true );
			$j['plan_md5']      = md5( $j['plan'] );
		}
		unset( $j['plan'] );
		$j['id']      = (int) $j['id'];
		$j['dry_run'] = (bool) $j['dry_run'];
		return $j;
	}

	/** Lightweight list for UI (no state blob). */
	public static function all( array $f = array() ) {
		global $wpdb;
		$st     = ! empty( $f['status'] ) ? array_map( 'strval', (array) $f['status'] ) : array( '' );
		$env_id = ! empty( $f['env_id'] ) ? (int) $f['env_id'] : 0;
		$limit  = max( 1, min( 200, (int) ( $f['limit'] ?? 50 ) ) );
		$args   = array_merge( array( self::t(), empty( $f['status'] ) ? 0 : 1 ), $st, array( $env_id, $env_id, $limit ) );
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT id, job_key, type, status, stage, env_id, profile_id, dry_run, params, progress, error, created_by, approved_by, created_at, updated_at, finished_at FROM %i WHERE ( %d = 0 OR status IN (' . implode( ',', array_fill( 0, count( $st ), '%s' ) ) . ') ) AND ( %d = 0 OR env_id = %d ) ORDER BY id DESC LIMIT %d', $args ), ARRAY_A );
		foreach ( $rows as &$r ) {
			$r['id']       = (int) $r['id'];
			$r['params']   = json_decode( $r['params'], true );
			$r['progress'] = json_decode( (string) $r['progress'], true );
			$r['dry_run']  = (bool) $r['dry_run'];
		}
		return $rows;
	}

	public static function save( array &$j, array $extra = array() ) {
		global $wpdb;
		$j['updated_at'] = current_time( 'mysql', true );
		$state           = $j['state'];
		$data            = array();
		if ( isset( $state['plan'] ) ) { // P-7: the plan goes to its own column, and only when it changed.
			$plan = (string) wp_json_encode( $state['plan'] );
			if ( md5( $plan ) !== ( $j['plan_md5'] ?? '' ) ) {
				$data['plan']  = $plan;
				$j['plan_md5'] = md5( $plan );
			}
			unset( $state['plan'] );
		}
		$wpdb->update(
			self::t(),
			array(
				'status'     => $j['status'],
				'stage'      => $j['stage'],
				'state'      => wp_json_encode( $state ),
				'progress'   => wp_json_encode( $j['progress'] ),
				'report'     => wp_json_encode( $j['report'] ),
				'error'      => $j['error'],
				'updated_at' => $j['updated_at'],
			) + $data + $extra,
			array( 'id' => $j['id'] )
		);
	}

	public static function action( $id, $action, $user_id = null ) {
		global $wpdb;
		$j   = self::get( $id );
		$uid = null === $user_id ? get_current_user_id() : (int) $user_id;
		if ( ! $j ) {
			return new \WP_Error( 'sitecourier_job', __( 'Job not found.', 'sitecourier' ) );
		}
		$st = $j['status'];
		switch ( $action ) {
			case 'pause':
				if ( ! in_array( $st, self::RUNNABLE, true ) ) {
					return new \WP_Error( 'sitecourier_job', __( 'Job is not running.', 'sitecourier' ) );
				}
				$wpdb->update( self::t(), array( 'status' => 'paused' ), array( 'id' => $id ) );
				break;
			case 'resume':
				if ( ! in_array( $st, array( 'paused', 'failed' ), true ) ) {
					return new \WP_Error( 'sitecourier_job', __( 'Only paused or failed jobs can be resumed.', 'sitecourier' ) );
				}
				$state            = $j['state'];
				$state['retries'] = 0;
				if ( isset( $j['plan_md5'] ) ) { // Kept in its own column (P-7). Older jobs keep it in state until their next save moves it.
					unset( $state['plan'] );
				}
				$wpdb->update(
					self::t(),
					array(
						'status' => 'pending',
						'error'  => null,
						'state'  => wp_json_encode( $state ),
					),
					array( 'id' => $id )
				);
				Plugin::schedule_tick();
				break;
			case 'cancel':
				if ( self::wrote( $j ) ) { // R-4: a failed import that wrote nothing can be cancelled (and its staging removed).
					return new \WP_Error( 'sitecourier_job', __( 'Data was already written; use Roll back instead of Cancel.', 'sitecourier' ) );
				}
				if ( in_array( $st, array( 'completed', 'cancelled' ), true ) ) {
					return new \WP_Error( 'sitecourier_job', __( 'Job already finished.', 'sitecourier' ) );
				}
				$wpdb->update(
					self::t(),
					array(
						'status'      => 'cancelled',
						'finished_at' => current_time( 'mysql', true ),
					),
					array( 'id' => $id )
				);
				self::cleanup( $j );
				break;
			case 'approve':
				if ( 'awaiting_approval' !== $st ) {
					return new \WP_Error( 'sitecourier_job', __( 'Job does not need approval.', 'sitecourier' ) );
				}
				if ( (int) $j['created_by'] === $uid && ! apply_filters( 'sitecourier_allow_self_approval', false ) ) {
					return new \WP_Error( 'sitecourier_job', __( 'Another administrator must approve this production job.', 'sitecourier' ) );
				}
				$wpdb->update(
					self::t(),
					array(
						'status'      => 'pending',
						'approved_by' => $uid,
					),
					array( 'id' => $id )
				);
				Plugin::schedule_tick();
				break;
			default:
				return new \WP_Error( 'sitecourier_job', __( 'Unknown action.', 'sitecourier' ) );
		}
		Log::add( 'cancel' === $action ? 'warning' : 'info', 'job_' . $action, sprintf( 'Job #%d: %s.', $id, $action ), $id );
		return self::get( $id );
	}

	/** Leave-out options of a job as sent to the source site; empty when nothing is left out. */
	private static function leave( array $p ) {
		return array_filter(
			array(
				'skip_spam'      => ! empty( $p['skip_spam'] ),
				'skip_revisions' => ! empty( $p['skip_revisions'] ),
				'empty'          => ! empty( $p['db'] ) ? array_values( (array) ( $p['empty_tables'] ?? array() ) ) : array(),
			)
		);
	}

	private static function leave_arg( array $p ) {
		$l = self::leave( $p );
		return $l ? array( 'leave' => $l ) : array();
	}

	private static function endpoints( array $j ) {
		$env = $j['env_id'] ? Connections::get( (int) $j['env_id'] ) : null;
		if ( $env ) {
			$peer        = $j['state']['plan'][ 'push' === ( $j['params']['direction'] ?? '' ) ? 'dst' : 'src' ] ?? array();
			$env['gzip'] = in_array( 'gzip', (array) ( $peer['features'] ?? array() ), true ) && function_exists( 'gzencode' );
		}
		$remote = $env ? Endpoint::remote( $env ) : null;
		if ( 'migrate' !== $j['type'] ) {
			return array( null, $remote ?: Endpoint::local() );
		}
		if ( ! $env || 'active' !== $env['status'] ) {
			throw new \RuntimeException( esc_html__( 'The environment for this job is no longer connected.', 'sitecourier' ) );
		}
		return 'push' === $j['params']['direction'] ? array( Endpoint::local(), $remote ) : array( $remote, Endpoint::local() );
	}

	private static function cleanup( array $j ) {
		try {
			list( , $dst ) = self::endpoints( $j );
			$dst->call( 'cleanup', array( 'key' => $j['job_key'] ) );
		} catch ( \Exception $e ) {
			Log::add( 'warning', 'cleanup_failed', 'Cleanup on the destination failed: ' . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ), $j['id'] );
		}
		Storage::remove( 'work', $j['job_key'] );
		if ( 'replace' === $j['type'] && ! Backups::by_key( $j['job_key'] ) ) {
			Db::drop_key_tables( $j['job_key'], 'b' ); // Half-copied backup of a find & replace that never started.
		}
	}

	/* ====================== the step loop ====================== */

	public static function budget() {
		$b   = (int) Settings::get( 'time_budget' );
		$max = (int) ini_get( 'max_execution_time' );
		if ( $max > 0 ) {
			$b = min( $b, max( 5, (int) ( $max * 0.6 ) ) );
		}
		return (int) apply_filters( 'sitecourier_time_budget', $b );
	}

	/** Run one time-boxed slice. Safe to call concurrently: only one caller gets the lock. */
	public static function step( $id ) {
		global $wpdb;
		$token = bin2hex( random_bytes( 16 ) );
		$got   = $wpdb->query( $wpdb->prepare( "UPDATE %i SET lock_token = %s, locked_until = %d WHERE id = %d AND locked_until < %d AND status IN ('pending','running')", self::t(), $token, time() + self::budget() + 60, $id, time() ) );
		if ( 1 !== $got ) {
			return self::get( $id );
		}
		wp_raise_memory_limit( 'admin' );
		if ( function_exists( 'set_time_limit' ) ) { // Hosts may disable it.
			set_time_limit( max( 60, self::budget() + 30 ) ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- long background job steps have no WordPress equivalent.
		}
		ignore_user_abort( true );
		$j = self::get( $id );
		if ( 'pending' === $j['status'] ) {
			$j['status'] = 'running';
			if ( 'pending' === $j['stage'] ) {
				$j['stage']               = 'preparing';
				$j['progress']['started'] = time();
				do_action( 'sitecourier_job_started', $j );
			}
		}
		$deadline = microtime( true ) + self::budget();
		$mem_cap  = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		try {
			while ( 'running' === $j['status'] && microtime( true ) < $deadline && ( $mem_cap <= 0 || memory_get_usage( true ) < 0.7 * $mem_cap ) ) {
				self::unit( $j, $deadline );
				$j['state']['retries'] = 0;
				// Re-read status so a pause/cancel from another request is honoured.
				$live = $wpdb->get_row( $wpdb->prepare( 'SELECT status, lock_token FROM %i WHERE id = %d', self::t(), $id ), ARRAY_A );
				if ( ! $live || $live['lock_token'] !== $token ) {
					return self::get( $id ); // Our lock expired and another runner took over: its state wins.
				}
				if ( in_array( $live['status'], array( 'paused', 'cancelled' ), true ) ) {
					$j['status'] = $live['status'];
				}
				self::save( $j, array( 'locked_until' => time() + self::budget() + 60 ) );
			}
		} catch ( RemoteError $e ) {
			$j['state']['retries'] = (int) ( $j['state']['retries'] ?? 0 ) + 1;
			$rate                  = 'rate' === $e->remote_code; // The other site asked us to slow down: wait instead of failing.
			$max                   = $rate ? 12 : self::MAX_RETRIES;
			if ( $e->transient && $j['state']['retries'] <= $max ) {
				sleep( $rate ? min( 30, 2 ** min( 5, $j['state']['retries'] ) ) : min( 10, 2 * $j['state']['retries'] ) ); // Self-kicked steps would otherwise burn every retry in seconds.
				$j['error'] = 'Retrying (' . $j['state']['retries'] . '/' . $max . '): ' . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES );
				Log::add( 'warning', 'job_retry', $j['error'], $id );
			} else {
				self::fail( $j, wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
			}
		} catch ( \Throwable $e ) {
			self::fail( $j, $e instanceof \RuntimeException || $e instanceof \InvalidArgumentException ? wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) : 'Internal error (' . get_class( $e ) . ').' );
			if ( ! ( $e instanceof \RuntimeException || $e instanceof \InvalidArgumentException ) ) {
				Log::add( 'error', 'job_exception', get_class( $e ) . ': ' . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) . ' at ' . basename( $e->getFile() ) . ':' . $e->getLine(), $id ); // Detail stays local; the job shows only the class.
			}
		}
		$live = $wpdb->get_row( $wpdb->prepare( 'SELECT status, lock_token FROM %i WHERE id = %d', self::t(), $id ), ARRAY_A );
		if ( $live && $live['lock_token'] === $token ) {
			$wrote = self::wrote( $j ); // Same rule as the cancel action.
			if ( 'cancelled' === $live['status'] && $wrote && 'completed' !== $j['status'] ) {
				// Cancelled while this slice was writing to the destination: it is not "cancelled" any more. Keep it stoppable and honest.
				$j['status'] = 'paused';
				$j['error']  = __( 'Cancel arrived while data was being written to the destination. The job is paused: Roll back to undo it, or Resume to finish it.', 'sitecourier' );
				Log::add( 'warning', 'job_cancel_late', sprintf( 'Job #%d: cancel arrived while writing; paused instead.', $id ), $id );
			} elseif ( 'cancelled' === $live['status'] && $wrote ) {
				Log::add( 'warning', 'job_cancel_late', sprintf( 'Job #%d: cancel arrived after the data was written; the job completed.', $id ), $id );
			} elseif ( in_array( $live['status'], array( 'paused', 'cancelled' ), true ) && in_array( $j['status'], array( 'pending', 'running', 'failed' ), true ) ) {
				$j['status'] = $live['status']; // R-4: a pause or cancel made while this slice was failing or retrying wins.
			}
			self::save(
				$j,
				array(
					'lock_token'   => null,
					'locked_until' => 0,
				)
			);
			if ( in_array( $j['status'], self::RUNNABLE, true ) ) {
				Plugin::kick( $id ); // Keep going without a browser tab.
			}
		}
		return self::get( $id );
	}

	private static function fail( array &$j, $msg ) {
		$j['status'] = 'failed';
		$j['error']  = $msg;
		Log::add( 'error', 'job_failed', sprintf( 'Job #%d failed during %s: %s', $j['id'], $j['stage'], $msg ), $j['id'] );
		Notify::job( $j );
		do_action( 'sitecourier_job_failed', $j );
	}

	private static function finish( array &$j ) {
		global $wpdb;
		$j['status']               = 'completed';
		$j['stage']                = 'completed';
		$j['progress']['finished'] = time();
		$wpdb->update( self::t(), array( 'finished_at' => current_time( 'mysql', true ) ), array( 'id' => $j['id'] ) );
		if ( 'migrate' === $j['type'] && ! $j['dry_run'] ) {
			Connections::mark_migrated( (int) $j['env_id'] );
			Storage::remove( 'work', $j['job_key'] );
		}
		Log::add( 'info', 'job_completed', sprintf( 'Job #%d completed%s.', $j['id'], $j['dry_run'] ? ' (dry run, nothing was changed)' : '' ), $j['id'] );
		$auto = (array) Settings::get( 'offsite_auto' );
		$bid  = (int) ( $j['report']['backup_id'] ?? 0 );
		$here = in_array( $j['type'], array( 'backup', 'replace' ), true ) || ( 'migrate' === $j['type'] && 'pull' === ( $j['params']['direction'] ?? '' ) );
		if ( $auto && $bid && $here && ! $j['dry_run'] ) { // Backups made on this site also go offsite.
			$ex = self::create(
				array(
					'type'       => 'export',
					'backup_id'  => $bid,
					'upload_to'  => $auto,
					'remove_zip' => true,
				),
				(int) $j['created_by']
			);
			if ( is_wp_error( $ex ) ) {
				Log::add( 'error', 'offsite_auto_failed', 'Could not start the offsite copy: ' . $ex->get_error_message(), $j['id'] );
			}
		}
		Notify::job( $j );
		do_action( 'sitecourier_job_completed', $j );
	}

	/** One unit of work for the current stage. */
	private static function unit( array &$j, $deadline ) {
		switch ( $j['type'] ) {
			case 'backup':
				return self::unit_backup( $j );
			case 'replace':
				if ( LocalReplace::unit( $j ) ) {
					self::finish( $j );
				}
				return;
			case 'export':
			case 'import':
				$j['stage'] = 'export' === $j['type'] ? 'exporting' : 'importing';
				if ( 'export' === $j['type'] ? Archive::export( $j, $deadline ) : Archive::import( $j, $deadline ) ) {
					self::finish( $j );
				}
				return;
			case 'restore':
				list( , $dst ) = self::endpoints( $j );
				$j['stage']    = 'rolling_back';
				$r             = $dst->call( 'backup_restore', array( 'id' => (int) $j['params']['backup_id'] ) );
				if ( ! empty( $r['done'] ) ) {
					self::finish( $j );
				}
				return;
		}
		list( $src, $dst ) = self::endpoints( $j );
		switch ( $j['stage'] ) {
			case 'preparing':
				return self::prepare( $j, $src, $dst );
			case 'exporting':
				return self::unit_db( $j, $src, $dst );
			case 'transferring':
				return self::unit_files( $j, $src, $dst, $deadline );
			case 'backing_up':
				return self::unit_precheck( $j, $dst );
			case 'importing':
				return self::unit_import( $j, $dst );
			case 'validating':
				return self::unit_validate( $j, $dst );
		}
		/* translators: %s: job stage name */
		throw new \RuntimeException( sprintf( esc_html__( 'Unknown stage %s', 'sitecourier' ), esc_html( $j['stage'] ) ) );
	}

	/* ====================== migrate stages ====================== */

	private static function prepare( array &$j, Endpoint $src, Endpoint $dst ) {
		$p    = $j['params'];
		$si   = $src->call( 'info' );
		$di   = $dst->call( 'info' );
		$warn = array();
		if ( (int) $si['protocol'] !== (int) $di['protocol'] ) {
			/* translators: 1: protocol version of the source site, 2: protocol version of the destination site */
			throw new \RuntimeException( sprintf( esc_html__( 'Both sites must run compatible SiteCourier versions (protocol %1$d vs %2$d).', 'sitecourier' ), (int) $si['protocol'], (int) $di['protocol'] ) );
		}
		if ( ! empty( $si['multisite'] ) || ! empty( $di['multisite'] ) ) {
			throw new \RuntimeException( esc_html__( 'Multisite is not supported.', 'sitecourier' ) );
		}
		if ( $si['env_id'] === $di['env_id'] ) {
			throw new \RuntimeException( esc_html__( 'Source and destination are the same site.', 'sitecourier' ) );
		}
		if ( version_compare( (string) $si['php'], (string) $di['php'], '>' ) && version_compare( (string) $si['php'], '8.0', '>=' ) && version_compare( (string) $di['php'], '8.0', '<' ) ) {
			$warn[] = sprintf( 'Source runs PHP %s, destination PHP %s: plugins/themes may need a newer PHP.', $si['php'], $di['php'] );
		}
		if ( version_compare( (string) $si['wp'], (string) $di['wp'], '>' ) ) {
			$warn[] = sprintf( 'Source runs WordPress %s, destination %s. The destination core files are not upgraded by a migration.', $si['wp'], $di['wp'] );
		}
		$peer = 'push' === $p['direction'] ? $di : $si;
		if ( ! in_array( 'batch', (array) ( $peer['features'] ?? array() ), true ) ) {
			$warn[] = 'The other site runs an older SiteCourier: files are sent one by one, which is much slower. Update the plugin there first.';
		}
		$leave = self::leave( $p );
		if ( $p['db'] && $leave && ! in_array( 'leaveout', (array) ( $si['features'] ?? array() ), true ) ) {
			throw new \RuntimeException( esc_html__( 'The other site runs an older SiteCourier. Update it to use the leave-out options.', 'sitecourier' ) );
		}
		$tables = array();
		$bytes  = 0;
		if ( $p['db'] ) {
			$bad = array_diff( $leave['empty'] ?? array(), array_keys( $si['tables'] ) );
			if ( $bad ) {
				/* translators: %s: comma-separated table names */
				throw new \RuntimeException( sprintf( esc_html__( 'Unknown table to copy empty: %s', 'sitecourier' ), esc_html( implode( ', ', $bad ) ) ) );
			}
			$want = null === $p['tables'] ? array_keys( $si['tables'] ) : array_values( array_intersect( $p['tables'], array_keys( $si['tables'] ) ) );
			$want = array_values( array_diff( $want, (array) apply_filters( 'sitecourier_excluded_tables', array(), $j ) ) );
			$long = array_filter(
				$want,
				static function ( $s ) {
					return strlen( 'sftxxxxxx_' . $s ) > 64;
				}
			);
			if ( $long ) {
				/* translators: %s: comma-separated table names */
				throw new \RuntimeException( sprintf( esc_html__( 'Table names too long to stage: %s', 'sitecourier' ), esc_html( implode( ', ', $long ) ) ) );
			}
			foreach ( array_chunk( $want, 25 ) as $chunk ) {
				foreach ( $src->call( 'db_schema', array( 'tables' => $chunk ) + self::leave_arg( $p ) ) as $s => $schema ) {
					$tables[] = array(
						'suffix' => $s,
						'rows'   => (int) $schema['rows'],
						'schema' => $schema,
					);
					$bytes   += (int) ( $si['tables'][ $s ]['bytes'] ?? 0 );
					foreach ( (array) $schema['fks'] as $fk ) {
						if ( ! in_array( $fk['ref'], $want, true ) ) {
							$warn[] = "Foreign key on $s references {$fk['ref']}, which is not selected; the constraint will be dropped.";
						}
					}
				}
			}
			// ADR-015: tables with generated columns are staged from the destination's own definition; check it before any data moves.
			$gen = array();
			foreach ( $tables as $t ) {
				if ( Db::has_generated( $t['schema'] ) ) {
					$gen[ $t['suffix'] ] = $t['schema'];
					if ( ! empty( $t['schema']['fks'] ) ) {
						$warn[] = "Table {$t['suffix']} has generated columns and is created from the destination's own definition; its foreign keys are not kept.";
					}
				}
			}
			if ( $gen ) {
				if ( ! in_array( 'gencols', (array) ( $di['features'] ?? array() ), true ) ) {
					/* translators: %s: table names */
					throw new \RuntimeException( sprintf( esc_html__( 'These tables have generated columns: %s. Update SiteCourier on the destination to 0.4.0 or newer to copy them, or leave them out.', 'sitecourier' ), esc_html( implode( ', ', array_keys( $gen ) ) ) ) );
				}
				$why = array_filter(
					(array) $dst->call( 'db_check', array( 'tables' => $gen ) ),
					static function ( $r ) {
						return is_string( $r ) && '' !== $r;
					}
				);
				if ( $why ) {
					$list = array();
					foreach ( $why as $s => $r ) {
						$list[] = sanitize_key( (string) $s ) . ': ' . $r;
					}
					/* translators: %s: table names with the reason each one cannot be copied */
					throw new \RuntimeException( sprintf( esc_html__( 'Tables with generated columns must have exactly the same columns on both sites. %s. Leave them out, or bring both sites to the same plugin versions.', 'sitecourier' ), esc_html( implode( '; ', $list ) ) ) );
				}
			}
			// Production protection: say what the destination holds that will be replaced.
			foreach ( array( 'posts', 'users', 'comments' ) as $k ) {
				$sv = (int) ( $si['counts'][ $k ] ?? 0 );
				$dv = (int) ( $di['counts'][ $k ] ?? 0 );
				if ( $dv > $sv ) {
					$warn[] = sprintf( 'Destination has %d %s, source has %d: destination-only records will be replaced.', $dv, $k, $sv );
				}
			}
			if ( ! empty( $di['counts']['last_modified'] ) && $di['counts']['last_modified'] > (string) ( $si['counts']['last_modified'] ?? '' ) ) {
				$warn[] = 'Destination has content modified more recently (' . $di['counts']['last_modified'] . ' UTC) than the source.';
			}
			$warn = array_merge( $warn, self::check_orders( $src, $dst, $si, $di, array_column( $tables, 'suffix' ), $p['direction'] ) );
		}
		if ( $j['dry_run'] && $p['roots'] ) {
			$warn = array_merge( $warn, self::check_roots( $dst, $di, array_keys( $p['roots'] ) ) );
		}
		$roots = array();
		foreach ( $p['roots'] as $r => $sel ) {
			$roots[] = array(
				'root' => $r,
				'only' => true === $sel ? null : $sel,
			);
		}
		$auto = Replacer::pairs_for( $si, $di );
		$auto = apply_filters( 'sitecourier_replacements', array_merge( $p['replacements'], $auto ), $si, $di );
		if ( null !== $di['free_space'] && $di['free_space'] < 2 * $bytes ) {
			$warn[] = 'Destination disk space may be insufficient (needs about ' . size_format( 2 * $bytes ) . ' free for staging and backup).';
		}
		$j['state']['plan']  = array(
			'src'    => array_diff_key( $si, array( 'tables' => 1 ) ),
			'dst'    => array_diff_key( $di, array( 'tables' => 1 ) ),
			'tables' => $tables,
			'roots'  => $roots,
			'pairs'  => $auto,
		);
		$j['state']['db']    = array(
			'i'        => 0,
			'cursor'   => null,
			'created'  => false,
			'sent'     => array(),
			'replaced' => array(),
		);
		$j['state']['files'] = array(
			'i'      => 0,
			'phase'  => 'src',
			'cursor' => null,
		);
		$j['report']         = array(
			'warnings'           => $warn,
			'source'             => $si['home'],
			'destination'        => $di['home'],
			'direction'          => $p['direction'],
			'tables'             => array_map(
				static function ( $t ) {
					return array(
						'table'     => $t['suffix'],
						'rows'      => $t['rows'],
						'estimated' => ! empty( $t['schema']['estimated'] ),
					);
				},
				$tables
			),
			'db_bytes_estimated' => $bytes,
			'left_out'           => $p['db'] ? $leave : array(),
			'replacements'       => array_slice( $auto, 0, 50 ),
		);
		$j['progress']       = array_merge(
			$j['progress'],
			array(
				'tables_total' => count( $tables ),
				'tables_done'  => 0,
				'rows_total'   => array_sum( array_column( $tables, 'rows' ) ),
				'rows_done'    => 0,
				'files_total'  => 0,
				'files_done'   => 0,
				'bytes_total'  => 0,
				'bytes_done'   => 0,
			)
		);
		if ( $j['dry_run'] && $tables ) {
			$j['report']['replacement_preview'] = self::preview( $src, $j['state']['plan'], $p );
		}
		$j['stage'] = $j['dry_run'] ? 'transferring' : 'exporting';
	}

	private static function can_preflight( array $info ) {
		return in_array( 'preflight', (array) ( $info['features'] ?? array() ), true );
	}

	/** Warnings about the destination's WooCommerce orders, when one of the $tables to replace holds them (ADR-016). */
	private static function check_orders( Endpoint $src, Endpoint $dst, array $si, array $di, array $tables, $direction ) {
		if ( ! array_intersect( array( 'posts', 'wc_orders' ), $tables ) ) {
			return array();
		}
		$total = (int) ( $di['counts']['orders'] ?? 0 );
		if ( ! self::can_preflight( $di ) ) { // Storage in use unknown, and its count may be wrong: say so even when it is 0.
			return self::order_warnings( $total, null, null, $direction );
		}
		if ( ! $total ) {
			return array();
		}
		$known = self::can_preflight( $si );
		$last  = $known ? $src->call( 'orders_last' )['last'] ?? null : null;
		$r     = $dst->call( 'orders_newer', array( 'since' => $last ) );
		if ( ! in_array( $r['table'] ?? '', $tables, true ) ) {
			return array();
		}
		return self::order_warnings( $total, $known ? (int) $r['newer'] : null, $last, $direction );
	}

	/**
	 * Texts for check_orders().
	 *
	 * @param int         $total     orders on the destination.
	 * @param int|null    $newer     how many are newer than the source's latest order; null = could not be checked.
	 * @param string|null $last      GMT time of the source's latest order; null = it has none.
	 * @param string      $direction push|pull.
	 * @return string[]
	 */
	public static function order_warnings( $total, $newer, $last, $direction ) {
		$out = array();
		if ( $total ) {
			/* translators: %d: number of orders */
			$out[] = sprintf( _n( 'Destination contains %d WooCommerce order. It is replaced with the source data (a backup is kept).', 'Destination contains %d WooCommerce orders. They are replaced with the source data (a backup is kept).', $total, 'sitecourier' ), $total );
		}
		if ( null === $newer ) {
			$out[] = __( 'Could not check for newer orders on the destination: the other site runs an older SiteCourier. Update it to 0.5.0 or newer to include this check.', 'sitecourier' );
		} elseif ( $newer ) {
			$out[] = ( null === $last
				/* translators: %d: number of orders */
				? sprintf( _n( '%d order exists only on the destination (the source has no orders).', '%d orders exist only on the destination (the source has no orders).', $newer, 'sitecourier' ), $newer )
				/* translators: 1: number of orders, 2: date and time */
				: sprintf( _n( '%1$d destination order is newer than the latest order on the source (%2$s UTC).', '%1$d destination orders are newer than the latest order on the source (%2$s UTC).', $newer, 'sitecourier' ), $newer, $last )
			) . ' ' . ( 'push' === $direction
				? __( 'To keep the orders on the live site, use a files-only push: themes and plugins, without the database.', 'sitecourier' )
				: __( 'To keep the orders on this site, use a files-only pull: themes and plugins, without the database.', 'sitecourier' ) );
		}
		return $out;
	}

	/** Dry-run warnings about selected file roots the destination cannot write to. */
	private static function check_roots( Endpoint $dst, array $di, array $roots ) {
		if ( ! self::can_preflight( $di ) ) {
			return array( __( 'Could not check whether the destination folders are writable: the destination runs an older SiteCourier. Update it to 0.5.0 or newer to include this check.', 'sitecourier' ) );
		}
		$out = array();
		foreach ( array_intersect( $roots, (array) ( $dst->call( 'files_check', array( 'roots' => $roots ) )['unwritable'] ?? array() ) ) as $r ) {
			/* translators: %s: folder name, e.g. plugins */
			$out[] = sprintf( __( 'The destination folder "%s" does not look writable. Copying files into it would fail; fix its permissions first.', 'sitecourier' ), $r );
		}
		return $out;
	}

	/** Dry-run sample: replacements in the first rows of a few key tables. Labelled as a sample. */
	private static function preview( Endpoint $src, array $plan, array $p ) {
		$rep = new Replacer( $plan['pairs'] );
		$out = array();
		foreach ( $plan['tables'] as $t ) {
			if ( ! in_array( $t['suffix'], array( 'options', 'posts', 'postmeta' ), true ) ) {
				continue;
			}
			$page = $src->call(
				'db_rows',
				array(
					'suffix' => $t['suffix'],
					'limit'  => 200,
				) + self::leave_arg( $p )
			);
			$n    = 0;
			$ser  = 0;
			$bad  = $rep->skipped;
			$ex   = array();
			foreach ( $page['rows'] as $r ) {
				$c   = 0;
				$new = self::transform( $r, $t['schema'], $plan, $rep, $p, $c );
				$n  += $c;
				foreach ( $r as $i => $v ) {
					$is_ser = is_string( $v ) && Replacer::looks_serialized( $v );
					$ser   += (int) $is_ser;
					if ( count( $ex ) < 3 && is_string( $v ) && $new[ $i ] !== $v ) {
						$at   = max( 0, strspn( $v ^ $new[ $i ], "\0" ) - 40 );
						$ex[] = array(
							'column'     => $t['schema']['columns'][ $i ]['name'],
							'before'     => substr( $v, $at, 160 ),
							'after'      => substr( $new[ $i ], $at, 160 ),
							'serialized' => $is_ser,
						);
					}
				}
			}
			$out[] = array(
				'table'        => $t['suffix'],
				'rows_sampled' => count( $page['rows'] ),
				'replacements' => $n,
				'serialized'   => $ser,
				'unparsed'     => $rep->skipped - $bad, // Same count as serialized_skipped in a real run.
				'examples'     => $ex,
			);
		}
		return $out;
	}

	private static function transform( array $row, array $schema, array $plan, Replacer $rep, array $p, &$count ) {
		$cols = array_column( $schema['columns'], 'name' );
		$sp   = $plan['src']['prefix'];
		$dp   = $plan['dst']['prefix'];
		foreach ( $row as $i => $v ) {
			if ( ! is_string( $v ) ) {
				continue; // null or base64-wrapped binary.
			}
			$col = $cols[ $i ];
			if ( $sp !== $dp && ( ( 'options' === $schema['suffix'] && 'option_name' === $col && $sp . 'user_roles' === $v ) || ( 'usermeta' === $schema['suffix'] && 'meta_key' === $col && 0 === strpos( $v, $sp ) ) ) ) {
				$row[ $i ] = $dp . substr( $v, strlen( $sp ) );
				continue;
			}
			if ( 'guid' === $col && 'posts' === $schema['suffix'] && empty( $p['replace_guids'] ) ) {
				continue;
			}
			$row[ $i ] = $rep->replace( $v, $count );
		}
		return $row;
	}

	private static function unit_db( array &$j, Endpoint $src, Endpoint $dst ) {
		$plan = $j['state']['plan'];
		$st   = &$j['state']['db'];
		if ( $st['i'] >= count( $plan['tables'] ) ) {
			$j['stage'] = 'transferring';
			return;
		}
		$t                        = $plan['tables'][ $st['i'] ];
		$s                        = $t['suffix'];
		$j['progress']['current'] = 'Table ' . $s;
		if ( ! $st['created'] ) {
			$dst->call(
				'db_create',
				array(
					'key'    => $j['job_key'],
					'suffix' => $s,
					'schema' => $t['schema'],
					'names'  => array_column( $plan['tables'], 'suffix' ),
				)
			);
			$st['created']    = true;
			$st['cursor']     = null;
			$st['limit']      = null; // Each table finds its own page size.
			$st['sent'][ $s ] = 0;
		}
		if ( ! empty( $st['pending'] ) ) { // Interrupted between insert and save: did that page land?
			$have = (int) ( $dst->call(
				'db_count',
				array(
					'key'      => $j['job_key'],
					'suffixes' => array( $s ),
				)
			)[ $s ] ?? -1 );
			$pend = $st['pending'];
			if ( $have === $st['sent'][ $s ] + $pend['n'] ) {
				$st['cursor']                = $pend['next'];
				$st['sent'][ $s ]           += $pend['n'];
				$j['progress']['rows_done'] += $pend['n'];
				if ( $pend['done'] ) {
					++$st['i'];
					$st['created'] = false;
					++$j['progress']['tables_done'];
				}
			} elseif ( $have !== $st['sent'][ $s ] ) { // R-11: part of a page landed. Restage this one table (db_create drops and recreates it).
				Log::add( 'warning', 'job_table_restaged', sprintf( 'Staged table %s was incomplete after an interruption; copying it again.', $s ), $j['id'] );
				$j['progress']['rows_done'] = max( 0, $j['progress']['rows_done'] - $st['sent'][ $s ] );
				$st['created']              = false;
				$st['replaced'][ $s ]       = 0;
			}
			$st['pending'] = null;
			return;
		}
		$want = (int) ( $st['limit'] ?? $j['params']['rows'] );
		$page = $src->call(
			'db_rows',
			array(
				'suffix' => $s,
				'cursor' => $st['cursor'],
				'limit'  => $want,
			) + self::leave_arg( $j['params'] )
		);
		// P-1: the source cuts a page at about 3 MB. Ask for what fits next time, so wide rows are not read 30 times over;
		// grow again by a quarter after each full page.
		$got         = count( $page['rows'] );
		$st['limit'] = ! $page['done'] && $got < $want ? max( 1, $got ) : min( (int) $j['params']['rows'], (int) ceil( $want * 1.25 ) );
		$rep  = new Replacer( $plan['pairs'] );
		$n    = 0;
		$rows = array();
		foreach ( $page['rows'] as $r ) {
			$rows[] = self::transform( $r, $t['schema'], $plan, $rep, $j['params'], $n );
		}
		if ( $rows ) {
			// Write-ahead: if we die after the insert but before saving, the next run can tell.
			$st['pending'] = array(
				'next' => $page['cursor'],
				'n'    => count( $rows ),
				'done' => $page['done'],
			);
			self::save( $j );
			list( $cols, $vals ) = Db::data_columns( $t['schema'], $rows ); // Generated values are computed by the destination.
			$dst->call(
				'db_insert',
				array(
					'key'     => $j['job_key'],
					'suffix'  => $s,
					'columns' => $cols,
					'rows'    => $vals,
				)
			);
		}
		$st['pending']               = null;
		$st['cursor']                = $page['cursor'];
		$st['sent'][ $s ]           += count( $rows );
		$st['replaced'][ $s ]        = ( $st['replaced'][ $s ] ?? 0 ) + $n;
		$j['progress']['rows_done'] += count( $rows );
		if ( $rep->skipped ) {
			$j['report']['serialized_skipped'] = ( $j['report']['serialized_skipped'] ?? 0 ) + $rep->skipped;
		}
		if ( $page['done'] ) {
			++$st['i'];
			$st['created'] = false;
			++$j['progress']['tables_done'];
		}
	}

	/** Chunk size, capped on push so a base64 JSON body (~1.34x) stays under the receiving site's post_max_size. */
	private static function chunk( array $j ) {
		$max = 'push' === ( $j['params']['direction'] ?? '' ) ? (int) ( $j['state']['plan']['dst']['post_max'] ?? 0 ) : 0;
		return $max > 0 ? max( 65536, min( $j['params']['chunk'], (int) ( $max * 0.7 ) - 65536 ) ) : $j['params']['chunk'];
	}

	private static function work( array $j, $name ) {
		return Storage::path( 'work', $j['job_key'] ) . '/' . $name;
	}

	private static function unit_files( array &$j, Endpoint $src, Endpoint $dst, $deadline ) {
		$plan       = $j['state']['plan'];
		$st         = &$j['state']['files'];
		$roots      = $plan['roots'];
		$p          = $j['params'];
		$p['chunk'] = self::chunk( $j );

		if ( $st['i'] < count( $roots ) ) { // Phase 1: list both sides, root by root.
			$r                        = $roots[ $st['i'] ];
			$side                     = 'src' === $st['phase'] ? $src : $dst;
			$j['progress']['current'] = 'Listing ' . $r['root'] . ( 'src' === $st['phase'] ? ' on the source' : ' on the destination' );
			$res                      = $side->call(
				'files_manifest',
				array(
					'root'    => $r['root'],
					'cursor'  => $st['cursor'],
					'exclude' => $p['exclude'],
					'only'    => $r['only'],
				)
			);
			$buf                      = '';
			foreach ( $res['files'] as $f ) {
				$buf .= wp_json_encode( $f ) . "\n"; // One manifest page, bounded by the peer's page size.
			}
			$list = self::work( $j, $st['phase'] . '-' . $r['root'] . '.jsonl' );
			if ( ! ( null === $st['cursor'] ? Files::put_contents( $list, $buf ) : Files::append( $list, $buf ) ) ) {
				throw new \RuntimeException( esc_html__( 'Could not write to the job work folder.', 'sitecourier' ) );
			}
			$st['cursor'] = $res['cursor'];
			if ( 'src' === $st['phase'] && ! empty( $res['incomplete'] ) ) {
				$st['incomplete'][ $r['root'] ] = true;
			}
			if ( null === $res['cursor'] ) {
				if ( 'src' === $st['phase'] ) {
					$st['phase'] = 'dst';
				} else {
					$st['phase'] = 'src';
					++$st['i'];
				}
			}
			return;
		}

		if ( ! isset( $st['todo'] ) ) { // Phase 2: diff (size + mtime, like rsync's quick check), bucket by bucket (R-3).
			if ( ! self::diff_step( $j, $deadline ) ) {
				return;
			}
			$d                            = $st['diff'];
			$count                        = $d['count'];
			$bytes                        = $d['bytes'];
			$dels                         = $d['dels'];
			unset( $st['diff'] );
			$st['todo']                   = $count;
			$st['deletes']                = $dels;
			$st['line']                   = 0;
			$st['offset']                 = 0;
			$st['done_bytes']             = 0; // done.jsonl is cut back to this on every unit (see trim_done).
			$j['progress']['files_total'] = $count;
			$j['progress']['bytes_total'] = $bytes;
			$j['report']['files']         = array(
				'to_transfer' => $count,
				'bytes'       => $bytes,
				'to_delete'   => $dels,
			);
			$free                         = $plan['dst']['free_space'] ?? null;
			if ( null !== $free && $free < 2 * $bytes ) {
				$j['report']['warnings'][] = 'Destination disk space may be insufficient for the files (needs about ' . size_format( 2 * $bytes ) . ' free for staging and backup, has ' . size_format( $free ) . ').';
			}
			if ( $j['dry_run'] ) {
				self::finish( $j );
			}
			return;
		}

		if ( $st['line'] >= $st['todo'] ) { // Phase 3 done.
			unset( $j['progress']['current'] );
			$j['stage'] = 'backing_up';
			return;
		}
		// Phase 3: send files chunk by chunk until the deadline.
		self::trim_done( $j ); // Drop lines appended after the last saved cursor (a crash mid-unit), or they would be counted twice.
		$file = self::open_at( self::work( $j, 'todo.jsonl' ), $st['line'], $st['at'] ?? null );
		while ( $st['line'] < $st['todo'] && microtime( true ) < $deadline ) {
			list( $root, $path, $size ) = json_decode( $file->current(), true );
			$j['progress']['current']   = "$root/$path";
			if ( 0 === $st['offset'] && $size < $p['chunk'] && empty( $st['single'] ) && self::send_batch( $j, $src, $dst, $file ) ) {
				continue;
			}
			try {
				$chunk = $src->call(
					'files_read',
					array(
						'root'   => $root,
						'path'   => $path,
						'offset' => $st['offset'],
						'length' => $p['chunk'],
					)
				);
			} catch ( \Exception $e ) {
				if ( 0 !== $st['offset'] || false === stripos( $e->getMessage(), 'not readable' ) ) {
					throw $e;
				}
				$j['report']['files_skipped'][] = "$root/$path"; // Deleted or unreadable on the source since listing.
				++$st['line'];
				$file->next();
				continue;
			}
			if ( 0 === $st['offset'] ) {
				$st['file_sha'] = $chunk['file_sha'];
				$st['size']     = (int) $chunk['size'];
				$st['mtime']    = (int) $chunk['mtime'];
			}
			$len = strlen( (string) base64_decode( $chunk['data'], true ) );
			try {
				$dst->call(
					'files_write',
					array(
						'key'      => $j['job_key'],
						'root'     => $root,
						'path'     => $path,
						'offset'   => $st['offset'],
						'data'     => $chunk['data'],
						'sha'      => $chunk['sha'],
						'size'     => $st['size'],
						'file_sha' => $st['file_sha'],
					)
				);
			} catch ( RemoteError $e ) {
				if ( false !== strpos( $e->getMessage(), 'checksum mismatch' ) ) { // File changed while copying: start it over once.
					$st['offset'] = 0;
					if ( ! empty( $st['restarted'] ) ) {
						throw $e;
					}
					$st['restarted'] = true;
					return;
				}
				throw $e;
			}
			$st['offset']                += $len;
			$j['progress']['bytes_done'] += $len;
			if ( $st['offset'] >= $st['size'] ) {
				self::append_done( $j, wp_json_encode( array( $root, $path, $st['mtime'] ) ) . "\n" );
				++$st['line'];
				$st['done']      = ( $st['done'] ?? 0 ) + 1;
				$st['offset']    = 0;
				$st['restarted'] = false;
				++$j['progress']['files_done'];
				$file->next();
			}
			if ( 0 === $len && 0 !== $st['size'] ) {
				/* translators: %s: file path */
				throw new \RuntimeException( sprintf( esc_html__( 'Source returned an empty chunk for %s', 'sitecourier' ), esc_html( $path ) ) );
			}
		}
		$st['at'] = self::here( $file, $st['line'] );
	}

	/**
	 * Phase 2 of the file step, resumable across slices (R-3). Per root: split both lists into hash buckets on disk,
	 * then diff one bucket pair at a time, so only one destination bucket is in memory. todo.jsonl, delete.jsonl and
	 * the root's pending deletions are cut back to their saved lengths first, so a crash never writes a line twice.
	 * A root's bucket files are removed only once a saved state has moved past that root.
	 * Returns true when every root is diffed ($st['diff'] then holds the totals).
	 */
	private static function diff_step( array &$j, $deadline ) {
		$st    = &$j['state']['files'];
		$roots = $j['state']['plan']['roots'];
		$todo  = self::work( $j, 'todo.jsonl' );
		$del   = self::work( $j, 'delete.jsonl' );
		if ( ! isset( $st['diff'] ) ) {
			$st['diff'] = array(
				'r'     => 0,
				'b'     => null,
				'n'     => 0,
				'count' => 0,
				'bytes' => 0,
				'dels'  => 0,
				'src_n' => 0,
				'dst_n' => 0,
				'gone'  => 0,
				'len'   => array( 0, 0, 0 ), // Saved byte lengths of todo, delete and the root's pending deletions.
			);
			if ( ! Files::put_contents( $todo, '' ) || ! Files::put_contents( $del, '' ) ) {
				throw new \RuntimeException( esc_html__( 'Could not write to the job work folder.', 'sitecourier' ) );
			}
		}
		$d                        = &$st['diff'];
		$j['progress']['current'] = 'Comparing the file lists';
		Files::truncate( $todo, $d['len'][0] );
		Files::truncate( $del, $d['len'][1] );
		while ( $d['r'] < count( $roots ) && microtime( true ) < $deadline ) {
			$ri   = $d['r'];
			$root = $roots[ $ri ]['root'];
			$bk   = self::work( $j, "bucket-$ri" );
			$rdel = self::work( $j, "gone-$ri.jsonl" );
			if ( null === $d['b'] ) { // Split (redone whole if a crash cut it short: it only overwrites this root's files).
				if ( $ri > 0 ) {
					self::drop_buckets( $j, $ri - 1, $d['n'] );
				}
				$src = self::work( $j, "src-$root.jsonl" );
				$dst = self::work( $j, "dst-$root.jsonl" );
				clearstatcache();
				$size   = max( is_file( $src ) ? filesize( $src ) : 0, is_file( $dst ) ? filesize( $dst ) : 0 );
				$per    = max( 65536, (int) apply_filters( 'sitecourier_diff_bucket_bytes', 2 * MB_IN_BYTES ) );
				$d['n'] = (int) min( 256, max( 1, ceil( $size / $per ) ) ); // At most 256 open handles while splitting.
				self::split_manifest( $src, "$bk-src", $d['n'] );
				self::split_manifest( $dst, "$bk-dst", $d['n'] );
				if ( ! Files::put_contents( $rdel, '' ) ) {
					throw new \RuntimeException( esc_html__( 'Could not write to the job work folder.', 'sitecourier' ) );
				}
				$d['b']      = 0;
				$d['src_n']  = 0;
				$d['dst_n']  = 0;
				$d['gone']   = 0;
				$d['len'][2] = 0;
				continue;
			}
			Files::truncate( $rdel, $d['len'][2] );
			if ( $d['b'] < $d['n'] ) {
				list( $send, $gone, $src_n, $dst_n ) = self::diff_bucket( "$bk-src.{$d['b']}", "$bk-dst.{$d['b']}" );
				$out                                 = '';
				foreach ( $send as $f ) {
					$out        .= wp_json_encode( array( $root, $f[0], $f[1], $f[2] ) ) . "\n";
					$d['bytes'] += $f[1];
				}
				$gl = '';
				foreach ( $gone as $path ) {
					$gl .= wp_json_encode( array( $root, $path ) ) . "\n";
				}
				if ( ! Files::append( $todo, $out ) || ! Files::append( $rdel, $gl ) ) {
					throw new \RuntimeException( esc_html__( 'Could not write to the job work folder.', 'sitecourier' ) );
				}
				$d['len'][0] += strlen( $out );
				$d['len'][2] += strlen( $gl );
				$d['count']  += count( $send );
				$d['src_n']  += $src_n;
				$d['dst_n']  += $dst_n;
				$d['gone']   += count( $gone );
				++$d['b'];
				continue;
			}
			// Root done: mirror deletions go through only for a complete, plausible source list.
			$why_not = self::mirror_refusal( ! empty( $st['incomplete'][ $root ] ), $d['src_n'], $d['dst_n'], $d['gone'] );
			if ( $j['params']['mirror'] && $d['gone'] && $why_not ) {
				$j['report']['warnings'][] = sprintf( 'No files were deleted in %s: %s', $root, $why_not );
				Log::add( 'warning', 'job_mirror_refused', sprintf( 'Mirror deletions skipped in %s: %s', $root, $why_not ), $j['id'] );
			} elseif ( $j['params']['mirror'] && $d['gone'] ) {
				self::copy_into( $rdel, $del );
				$d['len'][1] += $d['len'][2];
				$d['dels']   += $d['gone'];
			}
			++$d['r'];
			$d['b'] = null;
			return false; // Save now: the next step may delete this root's buckets.
		}
		if ( $d['r'] < count( $roots ) ) {
			return false;
		}
		if ( $roots ) {
			self::drop_buckets( $j, count( $roots ) - 1, $d['n'] );
		}
		return true;
	}

	/** Remove one root's bucket files and pending deletions. */
	private static function drop_buckets( array $j, $ri, $n ) {
		for ( $i = 0; $i < $n; $i++ ) {
			wp_delete_file( self::work( $j, "bucket-$ri-src.$i" ) );
			wp_delete_file( self::work( $j, "bucket-$ri-dst.$i" ) );
		}
		wp_delete_file( self::work( $j, "gone-$ri.jsonl" ) );
	}

	/** Append one work file to another, streamed. */
	private static function copy_into( $from, $to ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams one job work file onto another; it can be larger than memory.
		$in  = fopen( $from, 'rb' );
		$out = fopen( $to, 'ab' );
		$ok  = $in && $out && false !== stream_copy_to_stream( $in, $out );
		if ( $in ) {
			fclose( $in );
		}
		if ( $out ) {
			fclose( $out );
		}
		// phpcs:enable
		if ( ! $ok ) {
			throw new \RuntimeException( esc_html__( 'Could not write to the job work folder.', 'sitecourier' ) );
		}
	}

	/**
	 * R-3: split a manifest jsonl ([path, size, mtime] per line) into $n files "$prefix.<i>" by a hash of the path,
	 * so the same path lands in the same bucket on both sides. Lines are copied as they are.
	 */
	public static function split_manifest( $path, $prefix, $n ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streams a file list that can hold millions of lines into bucket files in the job work dir.
		$out = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$out[ $i ] = fopen( "$prefix.$i", 'wb' );
			if ( ! $out[ $i ] ) {
				throw new \RuntimeException( esc_html__( 'Could not write to the job work folder.', 'sitecourier' ) );
			}
		}
		$fh = is_file( $path ) ? fopen( $path, 'rb' ) : false;
		while ( $fh && ( $l = fgets( $fh ) ) !== false ) {
			$f = json_decode( $l, true );
			if ( is_array( $f ) && isset( $f[0] ) ) {
				fwrite( $out[ crc32( (string) $f[0] ) % $n ], rtrim( $l, "\n" ) . "\n" );
			}
		}
		if ( $fh ) {
			fclose( $fh );
		}
		foreach ( $out as $o ) {
			fclose( $o );
		}
		// phpcs:enable
	}

	/**
	 * R-3: diff one bucket pair by size + mtime. Only the destination bucket is held in memory.
	 * Returns [ source entries [path, size, mtime] to send, destination paths not on the source, source count, destination count ].
	 */
	public static function diff_bucket( $src, $dst ) {
		$have = array();
		foreach ( self::lines( $dst ) as $f ) {
			$have[ (string) $f[0] ] = array( (int) $f[1], (int) $f[2] );
		}
		$dst_n = count( $have );
		$src_n = 0;
		$send  = array();
		foreach ( self::lines( $src ) as $f ) {
			++$src_n;
			$k = (string) $f[0];
			$h = $have[ $k ] ?? null;
			unset( $have[ $k ] );
			if ( $h && $h[0] === (int) $f[1] && $h[1] === (int) $f[2] ) {
				continue;
			}
			$send[] = array( $k, (int) $f[1], (int) $f[2] );
		}
		return array( $send, array_map( 'strval', array_keys( $have ) ), $src_n, $dst_n );
	}

	/**
	 * Open a jsonl work file at line $line. $at is a saved [line, byte offset]: when it is for that line, jump straight
	 * there. SplFileObject::seek() rereads the file from the start, which made big transfers quadratic (R-3).
	 */
	private static function open_at( $path, $line, $at ) {
		$file = new \SplFileObject( $path );
		if ( is_array( $at ) && 2 === count( $at ) && (int) $at[0] === (int) $line ) {
			$file->fseek( (int) $at[1] );
		} else {
			$file->seek( (int) $line );
		}
		return $file;
	}

	/** [line, byte offset where the file's current line starts], for open_at(). */
	private static function here( \SplFileObject $file, $line ) {
		$cur = $file->valid() ? (string) $file->current() : '';
		return array( (int) $line, $file->ftell() - strlen( $cur ) );
	}

	/**
	 * Send the run of small files starting at the current line: up to RemoteClient::PARALLEL bundles of
	 * <= chunk bytes, read in parallel, then written in parallel. Returns false when nothing was sent
	 * (first file too big, or a peer without batch support).
	 */
	private static function send_batch( array &$j, Endpoint $src, Endpoint $dst, \SplFileObject $file ) {
		$st     = &$j['state']['files'];
		$chunk  = self::chunk( $j );
		$groups = array( array() );
		$bytes  = 0;
		$start  = self::here( $file, $st['line'] )[1];
		for ( $i = $st['line']; $i < $st['todo']; $i++, $file->next() ) {
			list( $root, $path, $size ) = json_decode( $file->current(), true );
			if ( $size >= $chunk ) {
				break;
			}
			$g = count( $groups ) - 1;
			if ( $groups[ $g ] && ( $bytes + $size > $chunk || count( $groups[ $g ] ) >= 300 ) ) {
				if ( count( $groups ) >= RemoteClient::PARALLEL ) {
					break;
				}
				$groups[] = array();
				$bytes    = 0;
				++$g;
			}
			$groups[ $g ][] = array( $root, $path );
			$bytes         += $size;
		}
		$file->fseek( $start );
		$groups = array_values( array_filter( $groups ) );
		if ( ! $groups ) {
			return false;
		}
		try {
			$reads = $src->many(
				'files_read_many',
				array_map(
					static function ( $g ) {
						return array( 'items' => $g );
					},
					$groups
				)
			);
			// Files must finish in line order: stop at the first bundle the source cut short (a file grew).
			$got = array();
			$put = array();
			foreach ( $groups as $k => $g ) {
				$files = (array) ( $reads[ $k ]['files'] ?? array() );
				$w     = array();
				foreach ( $files as $n => $f ) {
					$got[] = array( $g[ $n ], $f );
					if ( empty( $f['missing'] ) ) {
						$w[] = array(
							'root' => $g[ $n ][0],
							'path' => $g[ $n ][1],
							'data' => $f['data'],
							'sha'  => $f['sha'],
							'size' => (int) $f['size'],
						);
					}
				}
				if ( $w ) {
					$put[] = array(
						'key'   => $j['job_key'],
						'items' => $w,
					);
				}
				if ( count( $files ) < count( $g ) ) {
					break;
				}
			}
			if ( $put ) {
				$dst->many( 'files_write_many', $put );
			}
		} catch ( RemoteError $e ) {
			if ( 'unknown' !== $e->remote_code ) {
				throw $e;
			}
			$st['single'] = true; // Peer runs an older SiteCourier: one file per request.
			Log::add( 'info', 'job_batch_off', 'The other site runs an older SiteCourier without batch transfers; update it there for much faster file copies.', $j['id'] );
			return false;
		}
		if ( ! $got ) {
			return false;
		}
		$done = '';
		foreach ( $got as list( $it, $f ) ) {
			if ( ! empty( $f['missing'] ) ) {
				$j['report']['files_skipped'][] = $it[0] . '/' . $it[1];
			} else {
				$done                        .= wp_json_encode( array( $it[0], $it[1], (int) $f['mtime'] ) ) . "\n";
				$j['progress']['bytes_done'] += (int) $f['size'];
				$st['done']                   = ( $st['done'] ?? 0 ) + 1;
				++$j['progress']['files_done'];
			}
			++$st['line'];
		}
		$j['progress']['current'] = count( $got ) . ' files, last ' . $it[0] . '/' . $it[1];
		self::append_done( $j, $done );
		$file->fseek( $start );
		foreach ( $got as $unused ) { // Step past the lines just sent, from the batch start (no rewind).
			$file->current();
			$file->next();
		}
		return true;
	}

	/**
	 * Why mirror deletions in one root must not run, or '' when they may. A source list that missed folders, is
	 * empty, or would delete most of the destination is more likely broken (or hostile) than intended.
	 */
	public static function mirror_refusal( $incomplete, $src_n, $dst_n, $del_n ) {
		if ( $incomplete ) {
			return 'the source could not read some of its folders or files, so its list is incomplete.';
		}
		if ( 0 === (int) $src_n && $dst_n > 0 ) {
			return 'the source listed no files at all.';
		}
		if ( $del_n > 100 && $del_n * 2 > $dst_n ) {
			return sprintf( 'it would delete %d of %d files. Delete them by hand if that is intended.', $del_n, $dst_n );
		}
		return '';
	}

	/** Append to done.jsonl and remember its length; the length is saved together with the cursor. */
	private static function append_done( array &$j, $lines ) {
		$path = self::work( $j, 'done.jsonl' );
		if ( ! Files::append( $path, $lines ) ) {
			throw new \RuntimeException( esc_html__( 'Could not write to the job work folder.', 'sitecourier' ) );
		}
		clearstatcache( true, $path );
		$j['state']['files']['done_bytes'] = (int) filesize( $path );
	}

	/** Cut done.jsonl back to the length saved with the cursor. Jobs started before 0.3.4 have no length and are left alone. */
	private static function trim_done( array $j ) {
		$want = $j['state']['files']['done_bytes'] ?? null;
		if ( null === $want || ! Files::truncate( self::work( $j, 'done.jsonl' ), (int) $want ) ) {
			return;
		}
		Log::add( 'warning', 'job_files_resumed', 'Resumed the file copy after an interruption; the files sent after the last saved position are sent again.', $j['id'] );
	}

	private static function lines( $path ) {
		if ( ! is_file( $path ) ) {
			return;
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- line-by-line jsonl cursor over a file in the job work dir (self::work); the list can be larger than memory.
		$fh = fopen( $path, 'rb' );
		while ( ( $l = fgets( $fh ) ) !== false ) {
			$d = json_decode( $l, true );
			if ( is_array( $d ) ) {
				yield $d;
			}
		}
		fclose( $fh );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	/** Before anything destructive: everything staged must be complete. */
	private static function unit_precheck( array &$j, Endpoint $dst ) {
		$sent = (array) $j['state']['db']['sent'];
		if ( $sent ) {
			$got = $dst->call(
				'db_count',
				array(
					'key'      => $j['job_key'],
					'suffixes' => array_keys( $sent ),
				)
			);
			foreach ( $sent as $s => $n ) {
				if ( (int) ( $got[ $s ] ?? -1 ) !== (int) $n ) {
					/* translators: 1: table name, 2: rows found, 3: rows expected */
					throw new \RuntimeException( sprintf( esc_html__( 'Staged table %1$s has %2$d rows, expected %3$d. Nothing was changed on the destination; resume to retry.', 'sitecourier' ), esc_html( $s ), (int) ( $got[ $s ] ?? 0 ), (int) $n ) );
				}
			}
			foreach ( $j['state']['plan']['tables'] as $t ) {
				if ( empty( $t['schema']['estimated'] ) && (int) $t['rows'] !== (int) ( $sent[ $t['suffix'] ] ?? 0 ) ) { // An estimate (P-3) is not compared.
					$j['report']['warnings'][] = sprintf( 'Table %s changed on the source during the migration (%d rows at start, %d copied).', $t['suffix'], $t['rows'], $sent[ $t['suffix'] ] ?? 0 );
				}
			}
		}
		$j['state']['import'] = array(
			'line' => 0,
			'del'  => 0,
			'db'   => false,
		);
		$j['stage']           = 'importing';
	}

	/** Has this job written to the destination in a stage where Cancel is refused (R-4)? */
	private static function wrote( array $j ) {
		return self::written( $j ) && in_array( $j['stage'], array( 'importing', 'validating', 'replacing', 'completed' ), true );
	}

	/** True once a job may have changed the destination's live site (then Roll back, not Cancel). */
	private static function written( array $j ) {
		if ( $j['dry_run'] || in_array( $j['stage'], array( 'pending', 'preparing', 'exporting', 'transferring', 'backing_up' ), true ) ) {
			return false;
		}
		if ( 'importing' !== $j['stage'] || 'migrate' !== $j['type'] ) {
			return true;
		}
		$im = (array) ( $j['state']['import'] ?? array() );
		return ! empty( $im['swapping'] ) || ! empty( $im['db'] ) || ! empty( $im['files_started'] ) || ! empty( $im['line'] ) || ! empty( $im['del'] ); // line/del: jobs started on 0.3.x installed files first.
	}

	private static function unit_import( array &$j, Endpoint $dst ) {
		$im    = &$j['state']['import'];
		$label = sprintf( 'Before job #%d from %s', $j['id'], $j['report']['source'] ?? '' );
		$sent  = (array) $j['state']['db']['sent'];
		// R-5: the database is swapped first (one atomic, verified step); files follow. A failed swap changes nothing,
		// instead of leaving new plugin and theme code running on the old database.
		if ( $sent && ! $im['db'] && ! empty( $im['swapping'] ) ) { // Interrupted during the swap: did it happen?
			foreach ( $dst->call( 'backups' ) as $b ) {
				if ( $b['job_key'] === $j['job_key'] && ! empty( $b['tables'] ) ) {
					$im['db']                       = true;
					$j['report']['backup_id']       = $b['id'];
					$j['report']['backup_verified'] = (bool) $b['verified'];
				}
			}
		}
		if ( $sent && ! $im['db'] ) {
			$im['swapping'] = true;
			self::save( $j );
			try {
				$r = $dst->call(
					'db_swap',
					array(
						'key'      => $j['job_key'],
						'suffixes' => array_keys( $sent ),
						'counts'   => $sent,
						'label'    => $label,
					)
				);
			} catch ( \Throwable $e ) {
				// A staged table still on the destination proves the RENAME (all tables or none) did not run: nothing changed,
				// so the job may still be cancelled. No staged table left, or no answer: the swap may have run; the flag stays (R-4).
				try {
					$chk = $dst->call(
						'db_check',
						array(
							'key'    => $j['job_key'],
							'staged' => array_keys( $sent ),
						)
					);
					if ( ! empty( $chk['staged'] ) ) {
						unset( $im['swapping'] );
						self::save( $j );
					}
				} catch ( \Throwable $probe ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- keep the flag.
				}
				throw $e;
			}
			$im['db'] = true;
			if ( 'pull' === $j['params']['direction'] ) {
				Backups::prune(); // Our own swap: apply retention now (peer-triggered swaps are pruned by the daily job).
			}
			$j['report']['backup_id']         = $r['backup_id'];
			$j['report']['backup_verified']   = $r['verified'];
			$j['report']['db_counts']         = $r['tables'];
			$j['report']['replacements_made'] = array_sum( (array) $j['state']['db']['replaced'] );
			return;
		}
		$done  = self::work( $j, 'done.jsonl' );
		$total = $j['state']['files']['done'] ?? 0;
		if ( ( $im['line'] < $total || $im['del'] < ( $j['state']['files']['deletes'] ?? 0 ) ) && empty( $im['files_started'] ) ) {
			$im['files_started'] = true; // Saved before the first file is touched, so a crash mid-call still counts as written.
			self::save( $j );
		}
		if ( $im['line'] < $total ) {
			$items = array();
			$file  = self::open_at( $done, $im['line'], $im['line_at'] ?? null );
			while ( count( $items ) < 200 && $file->valid() && '' !== trim( (string) $file->current() ) ) {
				$items[] = json_decode( $file->current(), true );
				$file->next();
			}
			$r                              = $dst->call(
				'files_finalize',
				array(
					'key'     => $j['job_key'],
					'items'   => $items,
					'deletes' => array(),
					'label'   => $label,
				)
			);
			$im['line']                    += count( $items );
			$im['line_at']                  = self::here( $file, $im['line'] );
			$j['report']['files_installed'] = ( $j['report']['files_installed'] ?? 0 ) + $r['installed'];
			$j['report']['files_replaced']  = ( $j['report']['files_replaced'] ?? 0 ) + $r['replaced'];
			if ( ! $items ) {
				throw new \RuntimeException( esc_html__( 'Transfer list is incomplete; resume to retry.', 'sitecourier' ) );
			}
			return;
		}
		if ( $im['del'] < ( $j['state']['files']['deletes'] ?? 0 ) ) {
			$batch = array();
			$file  = self::open_at( self::work( $j, 'delete.jsonl' ), $im['del'], $im['del_at'] ?? null );
			while ( count( $batch ) < 200 && $file->valid() && '' !== trim( (string) $file->current() ) ) {
				$batch[] = json_decode( $file->current(), true );
				$file->next();
			}
			$r                            = $dst->call(
				'files_finalize',
				array(
					'key'     => $j['job_key'],
					'items'   => array(),
					'deletes' => $batch,
					'label'   => $label,
				)
			);
			$im['del']                   += count( $batch );
			$im['del_at']                 = self::here( $file, $im['del'] );
			$j['report']['files_deleted'] = ( $j['report']['files_deleted'] ?? 0 ) + $r['deleted'];
			return;
		}
		if ( ! isset( $j['report']['backup_id'] ) && ( ( $j['state']['files']['done'] ?? 0 ) + ( $j['state']['files']['deletes'] ?? 0 ) ) > 0 ) {
			foreach ( $dst->call( 'backups' ) as $b ) {
				if ( $b['job_key'] === $j['job_key'] ) {
					$j['report']['backup_id']       = $b['id'];
					$j['report']['backup_verified'] = (bool) $b['verified'];
				}
			}
		}
		$j['stage'] = 'validating';
	}

	private static function unit_validate( array &$j, Endpoint $dst ) {
		$info = $dst->call( 'info' );
		$exp  = $j['state']['plan']['dst'];
		$errs = array();
		foreach ( (array) $j['state']['db']['sent'] as $s => $n ) {
			if ( isset( $j['report']['db_counts'][ $s ] ) && (int) $j['report']['db_counts'][ $s ] !== (int) $n ) {
				$errs[] = "Table $s has a different row count after import.";
			}
		}
		if ( $j['state']['db']['sent'] && isset( $j['state']['db']['sent']['options'] ) && untrailingslashit( $info['home'] ) !== untrailingslashit( $exp['home'] ) ) {
			$errs[] = 'Destination home URL is ' . $info['home'] . ' instead of ' . $exp['home'] . '. Check your replacement rules.';
		}
		$j['report']['validation'] = $errs ? $errs : array( 'Row counts and site address verified.' );
		if ( $errs ) {
			throw new \RuntimeException( esc_html( implode( ' ', $errs ) . ' ' . __( 'A backup of the previous destination state is available for rollback.', 'sitecourier' ) ) );
		}
		$dst->call( 'cleanup', array( 'key' => $j['job_key'] ) );
		self::finish( $j );
	}

	/* ====================== manual backup (this site) ====================== */

	private static function unit_backup( array &$j ) {
		$p  = $j['params'];
		$st = &$j['state'];
		if ( empty( $st['init'] ) ) {
			$tables        = array_keys( Db::tables() );
			$st['tables']  = $p['db'] ? ( null === $p['tables'] ? $tables : array_values( array_intersect( $p['tables'], $tables ) ) ) : array();
			$st['ti']      = 0;
			$st['cursor']  = null;
			$st['ri']      = 0;
			$st['fcur']    = null;
			$st['map']     = array();
			$st['init']    = true;
			$j['stage']    = 'backing_up';
			$j['progress'] = array_merge(
				$j['progress'],
				array(
					'tables_total' => count( $st['tables'] ),
					'tables_done'  => 0,
					'files_done'   => 0,
					'bytes_done'   => 0,
				)
			);
			return;
		}
		if ( $st['ti'] < count( $st['tables'] ) ) {
			$s = $st['tables'][ $st['ti'] ];
			if ( null === $st['cursor'] ) {
				$st['map'][ $s ] = array(
					'live'   => $GLOBALS['wpdb']->prefix . $s,
					'backup' => Db::key_table( 'b', $j['job_key'], $s ),
					'rows'   => Db::count( $GLOBALS['wpdb']->prefix . $s ),
				);
			}
			$r = Db::copy_page( $s, $j['job_key'], $st['cursor'], 2000 );
			if ( true === $r ) {
				++$st['ti'];
				$st['cursor'] = null;
				++$j['progress']['tables_done'];
			} else {
				$st['cursor'] = $r;
			}
			return;
		}
		if ( $st['ri'] < count( $p['roots'] ) ) {
			$r                            = Files::copy_root( $p['roots'][ $st['ri'] ], $j['job_key'], $st['fcur'], array() );
			$j['progress']['files_done'] += $r['count'];
			$j['progress']['bytes_done'] += $r['bytes'];
			$st['fcur']                   = $r['cursor'];
			if ( null === $r['cursor'] ) {
				++$st['ri'];
			}
			return;
		}
		$verified = true;
		foreach ( $st['map'] as $s => $t ) {
			if ( Db::count( $t['backup'] ) !== (int) $t['rows'] ) {
				$verified                  = false;
				$j['report']['warnings'][] = "Table $s changed while it was being copied.";
			}
		}
		$id                       = Backups::record( $j['job_key'], 'manual', $p['label'] ?: 'Manual backup', $st['map'], $verified );
		$j['report']['backup_id'] = $id;
		$j['report']['verified']  = $verified;
		Backups::prune();
		self::finish( $j );
	}

	/** Daily: free staging space of jobs that failed or were paused more than a week ago (they cannot be resumed then). */
	public static function cleanup_stale() {
		global $wpdb;
		// Downloadable zips are kept for a day.
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT job_key FROM %i WHERE type = 'export' AND updated_at < %s", self::t(), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) ) as $k ) {
			if ( Security::is_job_key( $k ) ) {
				Storage::remove( 'work', $k );
			}
		}
		Storage::purge_uploads(); // Abandoned chunked imports.
		// R-12: finished job rows are history only; backups are keyed separately and kept by their own retention.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE status IN ('completed','cancelled') AND updated_at < %s", self::t(), gmdate( 'Y-m-d H:i:s', time() - 180 * DAY_IN_SECONDS ) ) );
		$old = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status IN ('failed','paused') AND updated_at < %s", self::t(), gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS ) ) );
		foreach ( $old as $id ) {
			$j = self::get( (int) $id );
			if ( $j && in_array( $j['type'], array( 'migrate', 'replace' ), true ) && ! self::written( $j ) ) {
				// Conditional: a job resumed since the SELECT is left alone.
				$n = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'cancelled', error = %s WHERE id = %d AND status IN ('failed','paused') AND locked_until < %d", self::t(), 'Expired after 7 days; staging data removed.', $j['id'], time() ) );
				if ( 1 === $n ) {
					Log::add( 'info', 'job_expired', sprintf( 'Job #%d expired after 7 days; staging data removed.', $j['id'] ), $j['id'] );
					self::cleanup( $j );
				}
			}
		}
	}

	/** Called by cron: advance every runnable job a little. */
	public static function tick() {
		foreach ( self::all(
			array(
				'status' => self::RUNNABLE,
				'limit'  => 5,
			)
		) as $j ) {
			self::step( $j['id'] );
		}
	}
}
