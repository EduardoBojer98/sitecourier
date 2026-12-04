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
			return Jobs::create( (array) $r->get_json_params() );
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
		self::route( '/backups/import', 'POST', static function ( $r ) {
			$f = $r->get_file_params()['file'] ?? null;
			if ( ! $f || UPLOAD_ERR_OK !== (int) $f['error'] || ! is_uploaded_file( $f['tmp_name'] ) ) {
				return new \WP_Error( 'sitecourier_upload', sprintf( 'Upload failed. This server accepts files up to %s; for bigger backups use offsite storage or WP-CLI.', size_format( wp_max_upload_size() ) ) );
			}
			$k = strtolower( wp_generate_password( 6, false ) );
			if ( ! move_uploaded_file( $f['tmp_name'], Storage::path( 'work', $k ) . '/import.zip' ) ) {
				return new \WP_Error( 'sitecourier_upload', 'Could not store the upload.' );
			}
			return Jobs::create( array( 'type' => 'import', 'upload' => $k ) );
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
		self::route( '/settings', 'GET', array( Settings::class, 'all' ) );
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
		$add( 'storage', is_writable( Storage::ensure() ), 'Private storage directory is writable' );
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
		if ( ! $j || 'migrate' !== $j['type'] || empty( $j['report']['backup_id'] ) ) {
			return new \WP_Error( 'sitecourier_job', __( 'This job has no backup to roll back to.', 'sitecourier' ) );
		}
		return Jobs::create(
			array(
				'type'      => 'restore',
				'backup_id' => (int) $j['report']['backup_id'],
				'env_id'    => 'push' === $j['params']['direction'] ? (int) $j['env_id'] : 0,
				'confirm'   => (string) ( $r['confirm'] ?? '' ),
				'label'     => sprintf( 'Roll back job #%d', $j['id'] ),
			)
		);
	}
}
