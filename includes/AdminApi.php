<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * Admin REST API (sitecourier/v1/admin/*) used by the dashboard. Cookie auth + wp_rest nonce (core) and
 * the SiteCourier capability on EVERY route via one permission callback.
 */
class AdminApi {
	const NS = 'sitecourier/v1';

	public static function can() {
		return Security::can();
	}

	private static function route( $path, $methods, $cb ) {
		register_rest_route(
			self::NS,
			'/admin' . $path,
			array(
				'methods'             => $methods,
				'callback'            => static function ( \WP_REST_Request $r ) use ( $cb ) {
					try {
						$res = call_user_func( $cb, $r );
					} catch ( \Exception $e ) {
						$res = new \WP_Error( 'sitecourier_error', $e->getMessage(), array( 'status' => 500 ) );
					}
					if ( is_wp_error( $res ) && ! isset( $res->get_error_data()['status'] ) ) {
						$res->add_data( array( 'status' => 400 ) );
					}
					return rest_ensure_response( $res );
				},
				'permission_callback' => array( __CLASS__, 'can' ),
			)
		);
	}

	/** Largest chunk the browser may send: under post_max_size and upload_max_filesize, 256 KB..8 MB. */
	public static function chunk_max() {
		$l = array_filter( array( wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) ), wp_convert_hr_to_bytes( (string) ini_get( 'upload_max_filesize' ) ), 8 * MB_IN_BYTES ) );
		return (int) max( 256 * KB_IN_BYTES, min( $l ) - 64 * KB_IN_BYTES );
	}

	/** A partial upload (key + upload.json must exist, so no other work dir is reachable) or a 404. */
	private static function upload( $k ) {
		$d = Security::is_job_key( $k ) ? Storage::dir() . "/work/$k" : '';
		$m = $d && is_file( "$d/upload.json" ) ? json_decode( (string) file_get_contents( "$d/upload.json" ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $m ) ) {
			return new \WP_Error( 'sitecourier_upload', 'Unknown upload.', array( 'status' => 404 ) );
		}
		clearstatcache();
		return array( 'file' => "$d/import.zip", 'size' => (int) $m['size'], 'received' => is_file( "$d/import.zip" ) ? (int) filesize( "$d/import.zip" ) : 0 );
	}

	public static function register() {
		$id = '/(?P<id>\d+)';
		self::route( '/status', 'GET', array( __CLASS__, 'status' ) );
		self::route( '/diagnostics', 'GET', array( __CLASS__, 'diagnostics' ) );
		self::route( '/environments', 'GET', array( Connections::class, 'all' ) );
		self::route( '/environments/connect', 'POST', static function ( $r ) {
			return Connections::connect( (string) $r['connection'], (array) $r->get_params() );
		} );
		self::route( '/pairing-code', 'POST', static function ( $r ) {
			return Connections::create_code( (array) ( $r['scopes'] ?? array() ) );
		} );
		self::route( '/pairing-code', 'DELETE', static function () {
			Connections::cancel_code();
			return array( 'ok' => true );
		} );
		self::route( "/environments$id", 'PUT,PATCH', static function ( $r ) {
			return Connections::update( (int) $r['id'], (array) $r->get_json_params() );
		} );
		self::route( "/environments$id", 'DELETE', static function ( $r ) {
			return array( 'deleted' => Connections::delete( (int) $r['id'] ) );
		} );
		self::route( "/environments$id/(?P<action>approve|reject|revoke|ping)", 'POST', array( __CLASS__, 'env_action' ) );
		self::route( "/environments$id/inspect", 'GET', array( __CLASS__, 'inspect' ) );
		self::route( "/environments$id/compare", 'GET', array( __CLASS__, 'compare' ) );
		self::route( '/jobs', 'GET', static function ( $r ) {
			return Jobs::all( array( 'env_id' => $r['env_id'], 'limit' => $r['limit'] ?: 50 ) );
		} );
		self::route( '/jobs', 'POST', static function ( $r ) {
			$in = (array) $r->get_json_params();
			$j  = Jobs::create( $in );
			if ( ! is_wp_error( $j ) && 'import' === $j['type'] && ! empty( $in['password'] ) ) {
				Archive::set_password( $j['params']['upload'], Settings::clean_password( $in['password'] ) ); // Kept encrypted outside the jobs table.
			}
			return $j;
		} );
		self::route( "/jobs$id", 'GET', array( __CLASS__, 'job' ) );
		self::route( "/jobs$id/step", 'POST', static function ( $r ) {
			Jobs::step( (int) $r['id'] );
			return self::job( $r );
		} );
		self::route( "/jobs$id/(?P<action>pause|resume|cancel|approve)", 'POST', static function ( $r ) {
			return Jobs::action( (int) $r['id'], $r['action'] );
		} );
		self::route( "/jobs$id/rollback", 'POST', array( __CLASS__, 'rollback' ) );
		self::route( '/backups', 'GET', array( Backups::class, 'all' ) );
		self::route( "/backups$id/verify", 'POST', static function ( $r ) {
			return array( 'verified' => Backups::verify( (int) $r['id'] ) );
		} );
		self::route( "/backups$id", 'DELETE', static function ( $r ) {
			if ( 'delete' !== ( $r['confirm'] ?? '' ) ) {
				return new \WP_Error( 'sitecourier_confirm', __( 'Type "delete" to confirm permanent deletion.', 'sitecourier' ) );
			}
			return array( 'deleted' => Backups::delete( (int) $r['id'] ) );
		} );
		// Chunked import: start -> chunk* (raw body, so no multipart overhead or is_uploaded_file) -> finish.
		self::route( '/backups/import/start', 'POST', static function ( $r ) {
			$size = $r['size'];
			if ( ! is_numeric( $size ) || (int) $size < 1 || (int) $size != $size ) { // phpcs:ignore WordPress.PHP.StrictComparisons
				return new \WP_Error( 'sitecourier_upload', 'size must be a positive integer.' );
			}
			$size = (int) $size;
			$free = Storage::free_space();
			if ( null !== $free && $size * 2 + 64 * MB_IN_BYTES > $free ) { // The zip plus its extraction must fit.
				return new \WP_Error( 'sitecourier_upload', 'Not enough free disk space for this backup.', array( 'status' => 507 ) );
			}
			$k = strtolower( wp_generate_password( 6, false ) );
			file_put_contents( Storage::path( 'work', $k ) . '/upload.json', wp_json_encode( array( 'size' => $size, 'name' => sanitize_file_name( (string) $r['name'] ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return array( 'upload' => $k, 'chunk' => self::chunk_max(), 'received' => 0 );
		} );
		self::route( '/backups/import/chunk', 'POST', static function ( $r ) {
			$u = self::upload( $r['upload'] );
			if ( is_wp_error( $u ) ) {
				return $u;
			}
			$body = $r->get_body();
			$len  = strlen( $body );
			$fh   = fopen( $u['file'], 'cb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( ! $fh || ! flock( $fh, LOCK_EX ) ) {
				return new \WP_Error( 'sitecourier_upload', 'Could not open the upload.', array( 'status' => 500 ) );
			}
			fseek( $fh, 0, SEEK_END );
			$have = (int) ftell( $fh );
			if ( (string) $r['offset'] !== (string) $have ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- stream handle (flock-ed chunk file), not a WP_Filesystem case
				return new \WP_Error( 'sitecourier_offset', 'Offset does not match.', array( 'status' => 409, 'received' => $have ) );
			}
			if ( $len < 1 || $len > self::chunk_max() || $have + $len > $u['size'] ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- stream handle (flock-ed chunk file), not a WP_Filesystem case
				return new \WP_Error( 'sitecourier_upload', 'Bad chunk size.', array( 'status' => 413, 'received' => $have ) );
			}
			$w = fwrite( $fh, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- stream handle (flock-ed chunk file), not a WP_Filesystem case
			if ( $w !== $len ) {
				return new \WP_Error( 'sitecourier_upload', 'Could not write the chunk (disk full?).', array( 'status' => 500, 'received' => $have ) );
			}
			return array( 'received' => $have + $len );
		} );
		self::route( '/backups/import/finish', 'POST', static function ( $r ) {
			$u = self::upload( $r['upload'] );
			if ( is_wp_error( $u ) ) {
				return $u;
			}
			if ( $u['received'] !== $u['size'] ) {
				return new \WP_Error( 'sitecourier_upload', 'Upload incomplete.', array( 'status' => 409, 'received' => $u['received'] ) );
			}
			$j = Jobs::create( array( 'type' => 'import', 'upload' => $r['upload'] ) );
			if ( ! is_wp_error( $j ) ) {
				unlink( dirname( $u['file'] ) . '/upload.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A finished upload belongs to its job, not to the stale-upload purge.
			}
			if ( ! is_wp_error( $j ) && '' !== (string) $r['password'] ) {
				Archive::set_password( $r['upload'], Settings::clean_password( $r['password'] ) );
			}
			return $j;
		} );
		self::route( '/backups/import/(?P<id>[a-z0-9]+)', 'GET', static function ( $r ) {
			$u = self::upload( $r['id'] );
			return is_wp_error( $u ) ? $u : array( 'received' => $u['received'], 'size' => $u['size'] );
		} );
		self::route( '/backups/import/(?P<id>[a-z0-9]+)', 'DELETE', static function ( $r ) {
			$u = self::upload( $r['id'] );
			if ( is_wp_error( $u ) ) {
				return $u;
			}
			Storage::remove( 'work', $r['id'] );
			return array( 'deleted' => true );
		} );
		self::route( "/jobs$id/download", 'GET', static function ( $r ) {
			$j    = Jobs::get( (int) $r['id'] );
			$path = $j && 'completed' === $j['status'] ? Archive::zip_path( $j ) : null;
			if ( ! $path ) {
				return new \WP_Error( 'sitecourier_download', 'This download is no longer available.', array( 'status' => 404 ) );
			}
			nocache_headers();
			header( 'Content-Type: application/zip' );
			header( 'Content-Length: ' . filesize( $path ) );
			header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( wp_parse_url( home_url(), PHP_URL_HOST ) . '-backup-' . (int) $j['params']['backup_id'] . '.zip' ) . '"' );
			while ( ob_get_level() ) {
				ob_end_clean();
			}
			readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			exit;
		} );
		self::route( '/offsite', 'GET', array( Offsite::class, 'all' ) );
		self::route( '/offsite', 'POST', static function ( $r ) {
			return Offsite::save( (array) $r->get_json_params() );
		} );
		self::route( '/offsite/(?P<oid>[a-z0-9]+)', 'DELETE', static function ( $r ) {
			return array( 'deleted' => Offsite::delete( (string) $r['oid'] ) );
		} );
		self::route( '/offsite/(?P<oid>[a-z0-9]+)/authorize', 'POST', static function ( $r ) {
			$u = Offsite::authorize_url( (string) $r['oid'] );
			return is_wp_error( $u ) ? $u : array( 'url' => $u, 'redirect_uri' => Offsite::redirect_uri() );
		} );
		self::route( '/offsite/(?P<oid>[a-z0-9]+)/files', 'GET', static function ( $r ) {
			$t = Offsite::get( (string) $r['oid'] );
			return $t ? Offsite::files( $t ) : new \WP_Error( 'sitecourier_offsite', 'Storage not found.', array( 'status' => 404 ) );
		} );
		self::route( '/profiles', 'GET', array( Profiles::class, 'all' ) );
		self::route( '/profiles', 'POST', static function ( $r ) {
			return Profiles::save( (array) $r->get_json_params() );
		} );
		self::route( "/profiles$id", 'PUT,PATCH', static function ( $r ) {
			return Profiles::get( (int) $r['id'] ) ? Profiles::save( (array) $r->get_json_params(), (int) $r['id'] ) : new \WP_Error( 'sitecourier_profile', 'Not found.', array( 'status' => 404 ) );
		} );
		self::route( "/profiles$id", 'DELETE', static function ( $r ) {
			return array( 'deleted' => Profiles::delete( (int) $r['id'] ) );
		} );
		self::route( "/profiles$id/duplicate", 'POST', static function ( $r ) {
			return Profiles::duplicate( (int) $r['id'] );
		} );
		self::route( "/profiles$id/run", 'POST', static function ( $r ) {
			return Profiles::run( (int) $r['id'], (string) ( $r['confirm'] ?? '' ) );
		} );
		self::route( '/log', 'GET', static function ( $r ) {
			return Log::query( array( 'job_id' => $r['job_id'], 'level' => $r['level'], 'limit' => $r['limit'] ?: 100 ) );
		} );
		self::route( '/settings', 'GET', array( Settings::class, 'public_all' ) );
		self::route( '/settings', 'POST', static function ( $r ) {
			Log::add( 'info', 'settings_saved', 'Settings changed.' );
			return Settings::save( (array) $r->get_json_params() );
		} );
		self::route( '/replace-preview', 'POST', static function ( $r ) {
			$rep = new Replacer( (array) ( $r['pairs'] ?? array() ) );
			$n   = 0;
			$out = $rep->replace( (string) ( $r['text'] ?? '' ), $n );
			return array( 'result' => $out, 'count' => $n );
		} );
		self::route( '/replace/tables', 'GET', static function () {
			return array_keys( Db::tables() );
		} );
		self::route( '/sync/(?P<id>\d+)/(?P<action>scan|apply)', 'POST', array( Sync::class, 'api' ) );
	}

	public static function status() {
		$pairing = get_option( 'sitecourier_pairing' );
		return array(
			'site'         => array(
				'env_id'   => get_option( 'sitecourier_env_id' ),
				'name'     => get_bloginfo( 'name' ),
				'home'     => home_url(),
				'host'     => wp_parse_url( home_url(), PHP_URL_HOST ),
				'env_type' => wp_get_environment_type(),
				'wp'       => get_bloginfo( 'version' ),
				'php'      => PHP_VERSION,
				'version'  => SITECOURIER_VERSION,
			),
			'environments' => Connections::all(),
			'jobs'         => Jobs::all( array( 'limit' => 10 ) ),
			'backups'      => array_slice( Backups::all(), 0, 5 ),
			'errors'       => Log::query( array( 'level' => 'error', 'limit' => 5 ) ),
			'profiles'     => count( Profiles::all() ),
			'free_space'   => Storage::free_space(),
			'pairing'      => is_array( $pairing ) && $pairing['expires'] > time() ? array( 'expires' => $pairing['expires'], 'scopes' => $pairing['scopes'] ) : null,
			'checks'       => self::checks(),
			'user_id'      => get_current_user_id(),
		);
	}

	public static function checks() {
		$c   = array();
		$add = static function ( $id, $ok, $label, $help = '' ) use ( &$c ) {
			$c[] = array( 'id' => $id, 'ok' => (bool) $ok, 'label' => $label, 'help' => $help );
		};
		$add( 'openssl', function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ), 'OpenSSL with AES-256-GCM', 'Required to store connection secrets.' );
		$add( 'https', is_ssl() || 0 === strpos( home_url(), 'https://' ), 'Site uses HTTPS', 'Other sites can only connect to this one over HTTPS (except hosts in SITECOURIER_ALLOWED_HOSTS).' );
		$add( 'storage', is_writable( Storage::ensure() ), 'Storage folder is writable' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- plugin-owned storage dir; WP_Filesystem needs credentials, unavailable in background jobs
		$pub    = Storage::public_check();
		$labels = array(
			'denied'  => 'Storage folder cannot be downloaded from the web (checked over HTTP)',
			'outside' => 'Storage folder is outside the folders this site serves (custom location set with the sitecourier_storage_base filter)',
			'public'  => 'Storage folder CAN be downloaded from the web',
			'unknown' => 'Could not check whether the storage folder can be downloaded from the web',
		);
		$add( 'storage_public', in_array( $pub, array( 'denied', 'outside' ), true ), $labels[ $pub ], Storage::public_help() );
		$add( 'cron', ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ), 'WP-Cron enabled', 'Without WP-Cron, keep the job page open or use WP-CLI (or a real cron calling wp-cron.php).' );
		$add( 'memory', wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) >= 64 * MB_IN_BYTES || -1 === (int) ini_get( 'memory_limit' ), 'PHP memory ≥ 64 MB' );
		$free = Storage::free_space();
		$add( 'disk', null === $free || $free > 500 * MB_IN_BYTES, 'Free disk space' . ( null === $free ? ' (not reported by host)' : ': ' . size_format( $free ) ) );
		$add( 'multisite', ! is_multisite(), 'Single site (multisite unsupported)' );
		return $c;
	}

	public static function diagnostics() {
		$info = Ops::op_info();
		unset( $info['tables'] );
		return array(
			'info'          => $info,
			'checks'        => self::checks(),
			'allowed_hosts' => Security::allowed_hosts(),
			'cron_next'     => wp_next_scheduled( 'sitecourier_tick' ),
			'storage'       => basename( Storage::dir() ),
			'budget'        => Jobs::budget(),
		);
	}

	public static function env_action( \WP_REST_Request $r ) {
		$id = (int) $r['id'];
		switch ( $r['action'] ) {
			case 'approve':
				return Connections::approve( $id ) ? Connections::public_row( Connections::get( $id ) ) : new \WP_Error( 'sitecourier_env', 'Nothing to approve.' );
			case 'reject':
				$env = Connections::get( $id );
				if ( ! $env || 'incoming' !== $env['direction'] ) {
					return new \WP_Error( 'sitecourier_env', 'Not found.' );
				}
				Log::add( 'warning', 'connection_rejected', sprintf( 'Connection request from "%s" rejected.', $env['name'] ) );
				return array( 'deleted' => Connections::delete( $id ) );
			case 'revoke':
				return array( 'revoked' => Connections::revoke( $id ) );
			case 'ping':
				return Connections::ping( $id );
		}
		return new \WP_Error( 'sitecourier_env', 'Unknown action.' );
	}

	public static function inspect( \WP_REST_Request $r ) {
		$env = Connections::get( (int) $r['id'] );
		if ( ! $env || 'outgoing' !== $env['direction'] || 'active' !== $env['status'] ) {
			return new \WP_Error( 'sitecourier_env', __( 'Environment is not connected.', 'sitecourier' ) );
		}
		return array(
			'remote' => RemoteClient::call( $env, 'info', array() ),
			'local'  => Ops::op_info(),
		);
	}

	/** Side-by-side comparison of this site and a connected one (tables, plugins, themes, versions). */
	public static function compare( \WP_REST_Request $r ) {
		$both = self::inspect( $r );
		if ( is_wp_error( $both ) ) {
			return $both;
		}
		list( $a, $b ) = array( $both['local'], $both['remote'] );
		$tables        = array();
		foreach ( array_unique( array_merge( array_keys( $a['tables'] ), array_keys( $b['tables'] ) ) ) as $s ) {
			$tables[] = array(
				'table'  => $s,
				'local'  => $a['tables'][ $s ]['rows_estimate'] ?? null,
				'remote' => $b['tables'][ $s ]['rows_estimate'] ?? null,
			);
		}
		$diff = static function ( $x, $y ) {
			return array(
				'only_local'  => array_values( array_diff( $x, $y ) ),
				'only_remote' => array_values( array_diff( $y, $x ) ),
			);
		};
		return array(
			'versions' => array(
				'wp'        => array( $a['wp'], $b['wp'] ),
				'php'       => array( $a['php'], $b['php'] ),
				'db'        => array( $a['db'], $b['db'] ),
				'sitecourier' => array( $a['version'], $b['version'] ),
				'prefix'    => array( $a['prefix'], $b['prefix'] ),
			),
			'counts'   => array( 'local' => $a['counts'], 'remote' => $b['counts'] ),
			'tables'   => $tables,
			'plugins'  => $diff( $a['plugins'], $b['plugins'] ),
			'active'   => $diff( $a['active'], $b['active'] ),
			'themes'   => $diff( $a['themes'], $b['themes'] ),
			'note'     => 'Row numbers are estimates from table statistics.',
		);
	}

	public static function job( \WP_REST_Request $r ) {
		$j = Jobs::get( (int) $r['id'] );
		if ( ! $j ) {
			return new \WP_Error( 'sitecourier_job', 'Not found.', array( 'status' => 404 ) );
		}
		unset( $j['state'], $j['lock_token'] );
		$j['log'] = Log::query( array( 'job_id' => $j['id'], 'limit' => 50 ) );
		return $j;
	}

	/** Restore the destination backup taken by a migration job. */
	public static function rollback( \WP_REST_Request $r ) {
		$j = Jobs::get( (int) $r['id'] );
		if ( ! $j || ! in_array( $j['type'], array( 'migrate', 'replace' ), true ) || empty( $j['report']['backup_id'] ) ) {
			return new \WP_Error( 'sitecourier_job', __( 'This job has no backup to roll back to.', 'sitecourier' ) );
		}
		return Jobs::create(
			array(
				'type'      => 'restore',
				'backup_id' => (int) $j['report']['backup_id'],
				'env_id'    => 'push' === ( $j['params']['direction'] ?? '' ) ? (int) $j['env_id'] : 0,
				'confirm'   => (string) ( $r['confirm'] ?? '' ),
				'label'     => sprintf( 'Roll back job #%d', $j['id'] ),
			)
		);
	}
}
