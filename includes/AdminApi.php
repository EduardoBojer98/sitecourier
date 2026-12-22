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

	private static function route( $path, $methods, $cb, array $args = array() ) {
		register_rest_route(
			self::NS,
			'/admin' . $path,
			array(
				'methods'             => $methods,
				'callback'            => static function ( \WP_REST_Request $r ) use ( $cb ) {
					try {
						$res = call_user_func( $cb, $r );
					} catch ( \Exception $e ) {
						$res = new \WP_Error( 'sitecourier_error', wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ), array( 'status' => 500 ) );
					}
					if ( is_wp_error( $res ) && ! isset( $res->get_error_data()['status'] ) ) {
						$res->add_data( array( 'status' => 400 ) );
					}
					return rest_ensure_response( $res );
				},
				'permission_callback' => array( __CLASS__, 'can' ),
				'args'                => $args,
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
		$m = $d ? json_decode( (string) Files::get_contents( "$d/upload.json" ), true ) : null;
		if ( ! is_array( $m ) ) {
			return new \WP_Error( 'sitecourier_upload', __( 'Unknown upload.', 'sitecourier' ), array( 'status' => 404 ) );
		}
		clearstatcache();
		return array(
			'file'     => "$d/import.zip",
			'size'     => (int) $m['size'],
			'received' => is_file( "$d/import.zip" ) ? (int) filesize( "$d/import.zip" ) : 0,
		);
	}

	/**
	 * REST args (type, sanitize) for the parameters the callbacks read, from one table. None is "required": WordPress
	 * checks args before permission_callback, so a missing field would answer 400 to an unauthorized caller instead of
	 * 401/403. The callbacks refuse missing values themselves.
	 */
	private static function args( array $keys ) {
		$all = array(
			'limit'      => array(
				'type'              => 'integer',
				'minimum'           => 1,
				'maximum'           => 500,
				'sanitize_callback' => 'absint',
			),
			'env_id'     => array(
				'type'              => 'integer',
				'minimum'           => 0,
				'sanitize_callback' => 'absint',
			),
			'job_id'     => array(
				'type'              => 'integer',
				'minimum'           => 0,
				'sanitize_callback' => 'absint',
			),
			'level'      => array(
				'type' => 'string',
				'enum' => array( '', 'info', 'warning', 'error' ),
			),
			'confirm'    => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'upload'     => array(
				'type'    => 'string',
				'pattern' => '^[a-z0-9]{6}$',
			),
			'offset'     => array(
				'type'              => 'integer',
				'minimum'           => 0,
				'sanitize_callback' => 'absint',
			),
			'size'       => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'name'       => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'password'   => array( 'type' => 'string' ), // Never sanitized: Settings::clean_password() handles it, and altering a password would lock the zip.
			'text'       => array( 'type' => 'string' ), // Free text to replace in; must stay byte-exact.
			'pairs'      => array( 'type' => 'array' ),
			'scopes'     => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
			'connection' => array( 'type' => 'string' ),
			'direction'  => array(
				'type' => 'string',
				'enum' => array( 'push', 'pull' ),
			),
			'token'      => array( 'type' => 'string' ),
			'items'      => array( 'type' => 'array' ),
			'post_types' => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
		);
		$out = array();
		foreach ( $keys as $k ) {
			$out[ $k ] = $all[ $k ];
		}
		return $out;
	}

	public static function register() {
		$id = '/(?P<id>\d+)';
		self::route( '/status', 'GET', array( __CLASS__, 'status' ) );
		self::route( '/diagnostics', 'GET', array( __CLASS__, 'diagnostics' ) );
		self::route( '/environments', 'GET', array( Connections::class, 'all' ) );
		self::route(
			'/environments/connect',
			'POST',
			static function ( $r ) {
				return Connections::connect( (string) $r['connection'], (array) $r->get_params() ); // Connections::connect() validates the other fields (name, env_type, client, project).
			},
			self::args( array( 'connection' ) )
		);
		self::route(
			'/pairing-code',
			'POST',
			static function ( $r ) {
				return Connections::create_code( (array) ( $r['scopes'] ?? array() ) );
			},
			self::args( array( 'scopes' ) )
		);
		self::route(
			'/pairing-code',
			'DELETE',
			static function () {
				Connections::cancel_code();
				return array( 'ok' => true );
			}
		);
		self::route(
			"/environments$id",
			'PUT,PATCH',
			static function ( $r ) {
				return Connections::update( (int) $r['id'], (array) $r->get_json_params() );
			}
		);
		self::route(
			"/environments$id",
			'DELETE',
			static function ( $r ) {
				return array( 'deleted' => Connections::delete( (int) $r['id'] ) );
			}
		);
		self::route( "/environments$id/(?P<action>approve|reject|revoke|ping)", 'POST', array( __CLASS__, 'env_action' ) );
		self::route( "/environments$id/inspect", 'GET', array( __CLASS__, 'inspect' ) );
		self::route( "/environments$id/compare", 'GET', array( __CLASS__, 'compare' ) );
		self::route(
			'/jobs',
			'GET',
			static function ( $r ) {
				return Jobs::all(
					array(
						'env_id' => $r['env_id'],
						'limit'  => $r['limit'] ?: 50,
					)
				);
			},
			self::args( array( 'env_id', 'limit' ) )
		);
		self::route(
			'/jobs',
			'POST',
			static function ( $r ) {
				$in = (array) $r->get_json_params(); // Jobs::create() validates every field per job type.
				$j  = Jobs::create( $in );
				if ( ! is_wp_error( $j ) && 'import' === $j['type'] && ! empty( $in['password'] ) ) {
					Archive::set_password( $j['params']['upload'], Settings::clean_password( $in['password'] ) ); // Kept encrypted outside the jobs table.
				}
				return $j;
			}
		);
		self::route( "/jobs$id", 'GET', array( __CLASS__, 'job' ) );
		self::route(
			"/jobs$id/step",
			'POST',
			static function ( $r ) {
				Jobs::step( (int) $r['id'] );
				return self::job( $r );
			}
		);
		self::route(
			"/jobs$id/(?P<action>pause|resume|cancel|approve)",
			'POST',
			static function ( $r ) {
				return Jobs::action( (int) $r['id'], $r['action'] );
			}
		);
		self::route( "/jobs$id/rollback", 'POST', array( __CLASS__, 'rollback' ) );
		self::route( '/backups', 'GET', array( Backups::class, 'all' ) );
		self::route(
			"/backups$id/verify",
			'POST',
			static function ( $r ) {
				return array( 'verified' => Backups::verify( (int) $r['id'] ) );
			}
		);
		self::route(
			"/backups$id",
			'DELETE',
			static function ( $r ) {
				if ( 'delete' !== ( $r['confirm'] ?? '' ) ) {
					return new \WP_Error( 'sitecourier_confirm', __( 'Type "delete" to confirm permanent deletion.', 'sitecourier' ) );
				}
				return array( 'deleted' => Backups::delete( (int) $r['id'] ) );
			},
			self::args( array( 'confirm' ) )
		);
		// Chunked import: start -> chunk* (raw body, so no multipart overhead or is_uploaded_file) -> finish.
		self::route(
			'/backups/import/start',
			'POST',
			static function ( $r ) {
				$size = $r['size'];
				if ( ! is_numeric( $size ) || (int) $size < 1 || (string) (int) $size !== (string) $size ) {
					return new \WP_Error( 'sitecourier_upload', __( 'size must be a positive integer.', 'sitecourier' ) );
				}
				$size = (int) $size;
				$free = Storage::free_space();
				if ( null !== $free && $size * 2 + 64 * MB_IN_BYTES > $free ) { // The zip plus its extraction must fit.
					return new \WP_Error( 'sitecourier_upload', __( 'Not enough free disk space for this backup.', 'sitecourier' ), array( 'status' => 507 ) );
				}
				$k = strtolower( wp_generate_password( 6, false ) );
				Files::put_contents(
					Storage::path( 'work', $k ) . '/upload.json',
					wp_json_encode(
						array(
							'size' => $size,
							'name' => sanitize_file_name( (string) $r['name'] ),
						)
					)
				);
				return array(
					'upload'   => $k,
					'chunk'    => self::chunk_max(),
					'received' => 0,
				);
			},
			self::args( array( 'size', 'name' ) )
		);
		self::route(
			'/backups/import/chunk',
			'POST',
			static function ( $r ) {
				$u = self::upload( $r['upload'] );
				if ( is_wp_error( $u ) ) {
					return $u;
				}
				$body = $r->get_body();
				$len  = strlen( $body );
				$fh   = fopen( $u['file'], 'cb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- chunks of one upload are written under flock( LOCK_EX ) at an exact offset; WP_Filesystem has neither. Path = validated 6-char upload key inside the storage dir.
				if ( ! $fh || ! flock( $fh, LOCK_EX ) ) {
					return new \WP_Error( 'sitecourier_upload', __( 'Could not open the upload.', 'sitecourier' ), array( 'status' => 500 ) );
				}
				fseek( $fh, 0, SEEK_END );
				$have = (int) ftell( $fh );
				if ( (string) $r['offset'] !== (string) $have ) {
					fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the flock-ed chunk handle opened above.
					return new \WP_Error(
						'sitecourier_offset',
						__( 'Offset does not match.', 'sitecourier' ),
						array(
							'status'   => 409,
							'received' => $have,
						)
					);
				}
				if ( $len < 1 || $len > self::chunk_max() || $have + $len > $u['size'] ) {
					fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the flock-ed chunk handle opened above.
					return new \WP_Error(
						'sitecourier_upload',
						__( 'Bad chunk size.', 'sitecourier' ),
						array(
							'status'   => 413,
							'received' => $have,
						)
					);
				}
				$w = fwrite( $fh, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the locked chunk write, see fopen above.
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the flock-ed chunk handle opened above.
				if ( $w !== $len ) {
					return new \WP_Error(
						'sitecourier_upload',
						__( 'Could not write the chunk (disk full?).', 'sitecourier' ),
						array(
							'status'   => 500,
							'received' => $have,
						)
					);
				}
				return array( 'received' => $have + $len );
			},
			self::args( array( 'upload', 'offset' ) )
		);
		self::route(
			'/backups/import/finish',
			'POST',
			static function ( $r ) {
				$u = self::upload( $r['upload'] );
				if ( is_wp_error( $u ) ) {
					return $u;
				}
				if ( $u['received'] !== $u['size'] ) {
					return new \WP_Error(
						'sitecourier_upload',
						__( 'Upload incomplete.', 'sitecourier' ),
						array(
							'status'   => 409,
							'received' => $u['received'],
						)
					);
				}
				$j = Jobs::create(
					array(
						'type'   => 'import',
						'upload' => $r['upload'],
					)
				);
				if ( ! is_wp_error( $j ) ) {
					Files::delete( dirname( $u['file'] ) . '/upload.json' ); // A finished upload belongs to its job, not to the stale-upload purge.
				}
				if ( ! is_wp_error( $j ) && '' !== (string) $r['password'] ) {
					Archive::set_password( $r['upload'], Settings::clean_password( $r['password'] ) );
				}
				return $j;
			},
			self::args( array( 'upload', 'password' ) )
		);
		self::route(
			'/backups/import/(?P<id>[a-z0-9]+)',
			'GET',
			static function ( $r ) {
				$u = self::upload( $r['id'] );
				return is_wp_error( $u ) ? $u : array(
					'received' => $u['received'],
					'size'     => $u['size'],
				);
			}
		);
		self::route(
			'/backups/import/(?P<id>[a-z0-9]+)',
			'DELETE',
			static function ( $r ) {
				$u = self::upload( $r['id'] );
				if ( is_wp_error( $u ) ) {
					return $u;
				}
				Storage::remove( 'work', $r['id'] );
				return array( 'deleted' => true );
			}
		);
		self::route(
			"/jobs$id/download",
			'GET',
			static function ( $r ) {
				$j    = Jobs::get( (int) $r['id'] );
				$path = $j && 'completed' === $j['status'] ? Archive::zip_path( $j ) : null;
				if ( ! $path ) {
					return new \WP_Error( 'sitecourier_download', __( 'This download is no longer available.', 'sitecourier' ), array( 'status' => 404 ) );
				}
				// Headers go out through the REST response; only the body is streamed, by the rest_pre_serve_request filter.
				$res = new \WP_REST_Response( null );
				$res->header( 'Content-Type', 'application/zip' );
				$res->header( 'Content-Length', (string) filesize( $path ) );
				$res->header( 'Content-Disposition', 'attachment; filename="' . sanitize_file_name( wp_parse_url( home_url(), PHP_URL_HOST ) . '-backup-' . (int) $j['params']['backup_id'] . '.zip' ) . '"' );
				add_filter(
					'rest_pre_serve_request',
					static function () use ( $path ) {
						while ( ob_get_level() ) {
							ob_end_clean();
						}
						readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams a multi-GB zip the plugin built (Archive::zip_path); WP_Filesystem would load it into memory and no WordPress API streams a file.
						return true;
					}
				);
				return $res;
			}
		);
		self::route( '/offsite', 'GET', array( Offsite::class, 'all' ) );
		self::route(
			'/offsite',
			'POST',
			static function ( $r ) {
				return Offsite::save( (array) $r->get_json_params() );
			}
		);
		self::route(
			'/offsite/(?P<oid>[a-z0-9]+)',
			'DELETE',
			static function ( $r ) {
				return array( 'deleted' => Offsite::delete( (string) $r['oid'] ) );
			}
		);
		self::route(
			'/offsite/(?P<oid>[a-z0-9]+)/authorize',
			'POST',
			static function ( $r ) {
				$u = Offsite::authorize_url( (string) $r['oid'] );
				return is_wp_error( $u ) ? $u : array(
					'url'          => $u,
					'redirect_uri' => Offsite::redirect_uri(),
				);
			}
		);
		self::route(
			'/offsite/(?P<oid>[a-z0-9]+)/files',
			'GET',
			static function ( $r ) {
				$t = Offsite::get( (string) $r['oid'] );
				return $t ? Offsite::files( $t ) : new \WP_Error( 'sitecourier_offsite', __( 'Storage not found.', 'sitecourier' ), array( 'status' => 404 ) );
			}
		);
		self::route( '/profiles', 'GET', array( Profiles::class, 'all' ) );
		self::route(
			'/profiles',
			'POST',
			static function ( $r ) {
				return Profiles::save( (array) $r->get_json_params() );
			}
		);
		self::route(
			"/profiles$id",
			'PUT,PATCH',
			static function ( $r ) {
				return Profiles::get( (int) $r['id'] ) ? Profiles::save( (array) $r->get_json_params(), (int) $r['id'] ) : new \WP_Error( 'sitecourier_profile', __( 'Not found.', 'sitecourier' ), array( 'status' => 404 ) );
			}
		);
		self::route(
			"/profiles$id",
			'DELETE',
			static function ( $r ) {
				return array( 'deleted' => Profiles::delete( (int) $r['id'] ) );
			}
		);
		self::route(
			"/profiles$id/duplicate",
			'POST',
			static function ( $r ) {
				return Profiles::duplicate( (int) $r['id'] );
			}
		);
		self::route(
			"/profiles$id/run",
			'POST',
			static function ( $r ) {
				return Profiles::run( (int) $r['id'], (string) ( $r['confirm'] ?? '' ) );
			},
			self::args( array( 'confirm' ) )
		);
		self::route(
			'/log',
			'GET',
			static function ( $r ) {
				return Log::query(
					array(
						'job_id' => $r['job_id'],
						'level'  => $r['level'],
						'limit'  => $r['limit'] ?: 100,
					)
				);
			},
			self::args( array( 'job_id', 'level', 'limit' ) )
		);
		self::route( '/settings', 'GET', array( Settings::class, 'public_all' ) );
		self::route(
			'/settings',
			'POST',
			static function ( $r ) {
				Log::add( 'info', 'settings_saved', 'Settings changed.' );
				return Settings::save( (array) $r->get_json_params() );
			}
		);
		self::route(
			'/replace-preview',
			'POST',
			static function ( $r ) {
				$rep = new Replacer( (array) ( $r['pairs'] ?? array() ) );
				$n   = 0;
				$out = $rep->replace( (string) ( $r['text'] ?? '' ), $n );
				return array(
					'result' => $out,
					'count'  => $n,
				);
			},
			self::args( array( 'pairs', 'text' ) )
		);
		self::route(
			'/replace/tables',
			'GET',
			static function () {
				return array_keys( Db::tables() );
			}
		);
		self::route( '/sync/(?P<id>\d+)/(?P<action>scan|apply)', 'POST', array( Sync::class, 'api' ), self::args( array( 'direction', 'token', 'items', 'post_types', 'confirm' ) ) );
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
			'errors'       => Log::query(
				array(
					'level' => 'error',
					'limit' => 5,
				)
			),
			'profiles'     => count( Profiles::all() ),
			'free_space'   => Storage::free_space(),
			'pairing'      => is_array( $pairing ) && $pairing['expires'] > time() ? array(
				'expires' => $pairing['expires'],
				'scopes'  => $pairing['scopes'],
			) : null,
			'checks'       => self::checks(),
			'user_id'      => get_current_user_id(),
		);
	}

	/** System checks. `level` is ok|warning|error; `ok` stays for older scripts (false for warnings too). */
	public static function checks() {
		$c   = array();
		$add = static function ( $id, $ok, $label, $help = '', $level = '' ) use ( &$c ) {
			$level = $level ? $level : ( $ok ? 'ok' : 'error' );
			$c[]   = array(
				'id'    => $id,
				'ok'    => 'ok' === $level,
				'level' => $level,
				'label' => $label,
				'help'  => $help,
			);
		};
		$add( 'openssl', function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ), __( 'OpenSSL with AES-256-GCM', 'sitecourier' ), __( 'Required to store connection secrets.', 'sitecourier' ) );
		$add( 'https', is_ssl() || 0 === strpos( home_url(), 'https://' ), __( 'Site uses HTTPS', 'sitecourier' ), __( 'Other sites can only connect to this one over HTTPS (except hosts in SITECOURIER_ALLOWED_HOSTS).', 'sitecourier' ) );
		$add( 'storage', Files::fs()->is_writable( Storage::ensure() ), __( 'Storage folder is writable', 'sitecourier' ) );
		$pub    = Storage::public_check();
		$labels = array(
			'denied'  => __( 'Storage folder cannot be downloaded from the web (checked over HTTP)', 'sitecourier' ),
			'outside' => __( 'Storage folder is outside the folders this site serves (custom location set with the sitecourier_storage_base filter)', 'sitecourier' ),
			'public'  => __( 'Storage folder CAN be downloaded from the web', 'sitecourier' ),
			'unknown' => __( 'Could not check whether the storage folder can be downloaded from the web', 'sitecourier' ),
		);
		$why    = Storage::public_check_reason();
		/* translators: %s: why the check was inconclusive, e.g. "HTTP 503" */
		$help = 'unknown' === $pub && '' !== $why ? sprintf( __( 'Not verified: %s.', 'sitecourier' ), $why ) . ' ' . Storage::public_help() : Storage::public_help();
		$add( 'storage_public', in_array( $pub, array( 'denied', 'outside' ), true ), $labels[ $pub ], $help, 'unknown' === $pub ? 'warning' : '' );
		$add( 'cron', ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ), __( 'WP-Cron enabled', 'sitecourier' ), __( 'Without WP-Cron, keep the job page open or use WP-CLI (or a real cron calling wp-cron.php).', 'sitecourier' ) );
		$add( 'memory', wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) >= 64 * MB_IN_BYTES || -1 === (int) ini_get( 'memory_limit' ), __( 'PHP memory ≥ 64 MB', 'sitecourier' ) );
		$free = Storage::free_space();
		/* translators: %s: free disk space, e.g. "12 GB" */
		$add( 'disk', null === $free || $free > 500 * MB_IN_BYTES, null === $free ? __( 'Free disk space (not reported by host)', 'sitecourier' ) : sprintf( __( 'Free disk space: %s', 'sitecourier' ), size_format( $free ) ) );
		$add( 'multisite', ! is_multisite(), __( 'Single site (multisite unsupported)', 'sitecourier' ) );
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
				return Connections::approve( $id ) ? Connections::public_row( Connections::get( $id ) ) : new \WP_Error( 'sitecourier_env', __( 'Nothing to approve.', 'sitecourier' ) );
			case 'reject':
				$env = Connections::get( $id );
				if ( ! $env || 'incoming' !== $env['direction'] ) {
					return new \WP_Error( 'sitecourier_env', __( 'Not found.', 'sitecourier' ) );
				}
				Log::add( 'warning', 'connection_rejected', sprintf( 'Connection request from "%s" rejected.', $env['name'] ) );
				return array( 'deleted' => Connections::delete( $id ) );
			case 'revoke':
				return array( 'revoked' => Connections::revoke( $id ) );
			case 'ping':
				return Connections::ping( $id );
		}
		return new \WP_Error( 'sitecourier_env', __( 'Unknown action.', 'sitecourier' ) );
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
				'wp'          => array( $a['wp'], $b['wp'] ),
				'php'         => array( $a['php'], $b['php'] ),
				'db'          => array( $a['db'], $b['db'] ),
				'sitecourier' => array( $a['version'], $b['version'] ),
				'prefix'      => array( $a['prefix'], $b['prefix'] ),
			),
			'counts'   => array(
				'local'  => $a['counts'],
				'remote' => $b['counts'],
			),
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
			return new \WP_Error( 'sitecourier_job', __( 'Not found.', 'sitecourier' ), array( 'status' => 404 ) );
		}
		unset( $j['state'], $j['lock_token'], $j['plan_md5'] );
		$j['log'] = Log::query(
			array(
				'job_id' => $j['id'],
				'limit'  => 50,
			)
		);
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
