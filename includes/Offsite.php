<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * Offsite copies of backup zips: Google Drive, Dropbox, S3-compatible (AWS, Backblaze B2, Cloudflare R2,
 * Wasabi, DigitalOcean Spaces, MinIO) and WebDAV (Nextcloud, ownCloud, NAS). Credentials are stored
 * AES-GCM encrypted. Uploads and downloads move one PIECE per call so jobs stay resumable.
 */
class Offsite {
	const PIECE  = 8388608; // 8 MB: an S3 part, 32 Drive units of 256 KB, a Dropbox append.
	const OPTION = 'sitecourier_offsite';
	const TYPES  = array(
		'gdrive'  => array( 'client_id', 'client_secret' ),
		'dropbox' => array( 'client_id', 'client_secret' ),
		's3'      => array( 'endpoint', 'region', 'bucket', 'access_key', 'secret_key', 'prefix' ),
		'webdav'  => array( 'url', 'username', 'password' ),
	);
	const SECRET = array( 'client_secret', 'secret_key', 'password' );

	/* ====================== stored targets ====================== */

	private static function raw() {
		return (array) get_option( self::OPTION, array() );
	}

	public static function get( $id ) {
		$r = self::raw()[ $id ] ?? null;
		if ( ! is_array( $r ) ) {
			return null;
		}
		$r['cfg'] = (array) json_decode( (string) Security::decrypt( $r['cfg'] ), true );
		return $r;
	}

	/** For the UI: no secrets, only whether each is set. */
	public static function all() {
		$out = array();
		foreach ( array_keys( self::raw() ) as $id ) {
			$t   = self::get( $id );
			$pub = array();
			foreach ( self::TYPES[ $t['type'] ] as $k ) {
				$pub[ $k ] = in_array( $k, self::SECRET, true ) ? ( empty( $t['cfg'][ $k ] ) ? '' : '••••••' ) : (string) ( $t['cfg'][ $k ] ?? '' );
			}
			$out[] = array(
				'id'        => $id,
				'type'      => $t['type'],
				'name'      => $t['name'],
				'fields'    => $pub,
				'connected' => in_array( $t['type'], array( 'gdrive', 'dropbox' ), true ) ? ! empty( $t['cfg']['refresh_token'] ) : true,
			);
		}
		return $out;
	}

	private static function put( array $t ) {
		$all             = self::raw();
		$all[ $t['id'] ] = array(
			'id'   => $t['id'],
			'type' => $t['type'],
			'name' => $t['name'],
			'cfg'  => Security::encrypt( wp_json_encode( $t['cfg'] ) ),
		);
		update_option( self::OPTION, $all, false );
	}

	/** Create or update. Blank secret fields keep the stored value. */
	public static function save( array $in ) {
		$id   = sanitize_key( (string) ( $in['id'] ?? '' ) );
		$old  = $id ? self::get( $id ) : null;
		$type = $old ? $old['type'] : (string) ( $in['type'] ?? '' );
		if ( ! isset( self::TYPES[ $type ] ) ) {
			return new \WP_Error( 'sitecourier_offsite', 'Choose a storage type.' );
		}
		$cfg = $old ? $old['cfg'] : array();
		foreach ( self::TYPES[ $type ] as $k ) {
			$v = trim( (string) ( $in['fields'][ $k ] ?? '' ) );
			if ( in_array( $k, self::SECRET, true ) && ( '' === $v || '••••••' === $v ) ) {
				continue;
			}
			$cfg[ $k ] = in_array( $k, array( 'endpoint', 'url' ), true ) ? esc_url_raw( $v ) : sanitize_text_field( $v );
		}
		foreach ( array( 'endpoint', 'url' ) as $k ) {
			if ( ! empty( $cfg[ $k ] ) && 0 !== strpos( $cfg[ $k ], 'https://' ) && ! Security::host_allowed( wp_parse_url( $cfg[ $k ], PHP_URL_HOST ) ) ) {
				return new \WP_Error( 'sitecourier_offsite', 'Use an https:// address (plain http only for hosts listed in SITECOURIER_ALLOWED_HOSTS).' );
			}
			$host = (string) wp_parse_url( $cfg[ $k ] ?? '', PHP_URL_HOST );
			if ( '' !== $host && ( Security::is_metadata_host( $host ) || ( ! Security::host_allowed( $host ) && ! Security::public_ips( $host ) ) ) ) {
				return new \WP_Error( 'sitecourier_offsite', 'This address is private, reserved or does not resolve. For storage on your own network, list the host in SITECOURIER_ALLOWED_HOSTS in wp-config.php.' );
			}
		}
		if ( 's3' === $type && ( empty( $cfg['bucket'] ) || empty( $cfg['access_key'] ) || empty( $cfg['secret_key'] ) ) ) {
			return new \WP_Error( 'sitecourier_offsite', 'Bucket, access key and secret key are required.' );
		}
		if ( 'webdav' === $type && empty( $cfg['url'] ) ) {
			return new \WP_Error( 'sitecourier_offsite', 'Enter the WebDAV folder address.' );
		}
		if ( in_array( $type, array( 'gdrive', 'dropbox' ), true ) && ( empty( $cfg['client_id'] ) || empty( $cfg['client_secret'] ) ) ) {
			return new \WP_Error( 'sitecourier_offsite', 'Client ID and client secret are required.' );
		}
		$t = array(
			'id'   => $id ? $id : strtolower( wp_generate_password( 8, false ) ),
			'type' => $type,
			'name' => substr( sanitize_text_field( (string) ( $in['name'] ?? '' ) ), 0, 80 ) ?: ucfirst( $type ),
			'cfg'  => $cfg,
		);
		self::put( $t );
		Log::add( 'info', 'offsite_saved', sprintf( 'Offsite storage "%s" saved.', $t['name'] ) );
		return array( 'id' => $t['id'] );
	}

	public static function delete( $id ) {
		$all = self::raw();
		unset( $all[ $id ] );
		update_option( self::OPTION, $all, false );
		$s = Settings::get( 'offsite_auto' );
		Settings::save( array( 'offsite_auto' => array_values( array_diff( (array) $s, array( $id ) ) ) ) );
		return true;
	}

	/* ====================== OAuth (Google Drive, Dropbox) ====================== */

	public static function redirect_uri() {
		return admin_url( 'admin.php?page=sitecourier' );
	}

	/** URL that sends the admin to Google/Dropbox to grant access. */
	public static function authorize_url( $id ) {
		$t = self::get( $id );
		if ( ! $t || ! in_array( $t['type'], array( 'gdrive', 'dropbox' ), true ) ) {
			return new \WP_Error( 'sitecourier_offsite', 'This storage does not use sign-in.' );
		}
		$state = $id . '.' . wp_create_nonce( 'sitecourier_oauth_' . $id );
		$q     = array(
			'client_id'     => $t['cfg']['client_id'],
			'redirect_uri'  => self::redirect_uri(),
			'response_type' => 'code',
			'state'         => $state,
		);
		if ( 'gdrive' === $t['type'] ) {
			return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query(
				$q + array(
					'scope'       => 'https://www.googleapis.com/auth/drive.file',
					'access_type' => 'offline',
					'prompt'      => 'consent',
				)
			);
		}
		return 'https://www.dropbox.com/oauth2/authorize?' . http_build_query( $q + array( 'token_access_type' => 'offline' ) );
	}

	/** admin_init: the provider redirected back with ?code&state. */
	public static function oauth_return() {
		if ( ! isset( $_GET['page'], $_GET['code'], $_GET['state'] ) || 'sitecourier' !== sanitize_key( wp_unslash( $_GET['page'] ) ) || ! Security::can() ) { // phpcs:ignore WordPress.Security.NonceVerification -- state carries a nonce.
			return;
		}
		list( $id, $nonce ) = array_pad( explode( '.', sanitize_text_field( wp_unslash( $_GET['state'] ) ), 2 ), 2, '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the OAuth state carries the nonce; it is verified on the next line before anything is used.
		$t                  = self::get( sanitize_key( $id ) );
		if ( ! $t || ! wp_verify_nonce( $nonce, 'sitecourier_oauth_' . $id ) ) {
			wp_die( esc_html__( 'This sign-in link expired. Start the connection again.', 'sitecourier' ) );
		}
		try {
			self::token(
				$t,
				array(
					'grant_type'   => 'authorization_code',
					'code'         => sanitize_text_field( wp_unslash( $_GET['code'] ) ),
					'redirect_uri' => self::redirect_uri(),
				)
			); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce from the OAuth state verified above.
			Log::add( 'info', 'offsite_connected', sprintf( 'Offsite storage "%s" connected.', $t['name'] ) );
			$ok = '1';
		} catch ( \Exception $e ) {
			Log::add( 'error', 'offsite_connect_failed', wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
			$ok = '0';
		}
		wp_safe_redirect( admin_url( 'admin.php?page=sitecourier#/settings?offsite=' . $ok ) );
		exit;
	}

	private static function token( array &$t, array $grant ) {
		$url = 'gdrive' === $t['type'] ? 'https://oauth2.googleapis.com/token' : 'https://api.dropboxapi.com/oauth2/token';
		$r   = wp_safe_remote_post(
			$url,
			array(
				'timeout' => 30,
				'body'    => $grant + array(
					'client_id'     => $t['cfg']['client_id'],
					'client_secret' => $t['cfg']['client_secret'],
				),
			)
		);
		$d   = is_wp_error( $r ) ? null : json_decode( wp_remote_retrieve_body( $r ), true );
		if ( empty( $d['access_token'] ) ) {
			throw new \RuntimeException( 'Sign-in failed: ' . esc_html( is_wp_error( $r ) ? $r->get_error_message() : substr( wp_strip_all_tags( wp_remote_retrieve_body( $r ) ), 0, 200 ) ) );
		}
		$t['cfg']['access_token'] = $d['access_token'];
		$t['cfg']['expires']      = time() + (int) ( $d['expires_in'] ?? 3600 ) - 60;
		if ( ! empty( $d['refresh_token'] ) ) {
			$t['cfg']['refresh_token'] = $d['refresh_token'];
		}
		self::put( $t );
	}

	private static function bearer( array &$t ) {
		if ( empty( $t['cfg']['refresh_token'] ) ) {
			throw new \RuntimeException( esc_html( $t['name'] ) . ' is not connected yet. Click "Connect" in Settings → Offsite storage.' );
		}
		if ( empty( $t['cfg']['access_token'] ) || time() >= (int) $t['cfg']['expires'] ) {
			self::token(
				$t,
				array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $t['cfg']['refresh_token'],
				)
			);
		}
		return 'Bearer ' . $t['cfg']['access_token'];
	}

	/* ====================== HTTP ====================== */

	/** @return array [code, headers(array), body] */
	private static function http( $method, $url, array $headers = array(), $body = null ) {
		// Same SSRF guard as peers: the S3 endpoint and WebDAV address are typed in by an admin, so they are resolved,
		// checked for private/metadata addresses and pinned. Only the fixed Google/Dropbox APIs may redirect.
		$fixed = (bool) preg_match( '/(^|\.)(googleapis\.com|dropboxapi\.com)$/', (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$r     = RemoteClient::with_pin(
			$url,
			static function () use ( $url, $method, $headers, $body, $fixed ) {
				return wp_remote_request(
					$url,
					array(
						'method'              => $method,
						'headers'             => $headers,
						'body'                => $body,
						'timeout'             => 120,
						'redirection'         => 'GET' === $method && $fixed ? 3 : 0,
						'limit_response_size' => self::PIECE + MB_IN_BYTES, // A download piece is at most PIECE bytes; nothing else is bigger.
					)
				);
			}
		);
		if ( is_wp_error( $r ) ) {
			throw new \RuntimeException( 'Storage not reachable: ' . esc_html( $r->get_error_message() ) );
		}
		return array( (int) wp_remote_retrieve_response_code( $r ), wp_remote_retrieve_headers( $r ), (string) wp_remote_retrieve_body( $r ) );
	}

	private static function fail( $what, array $res ) {
		throw new \RuntimeException( esc_html( $what ) . ' failed (HTTP ' . (int) $res[0] . '): ' . esc_html( substr( wp_strip_all_tags( $res[2] ), 0, 200 ) ) );
	}

	private static function piece( $path, $offset ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- reads one 8 MB piece at an offset of a multi-GB zip in our storage dir; WP_Filesystem can only read whole files.
		$fh = fopen( $path, 'rb' );
		if ( ! $fh ) {
			throw new \RuntimeException( 'Could not read the backup file.' );
		}
		fseek( $fh, $offset );
		$data = (string) fread( $fh, self::PIECE );
		fclose( $fh );
		// phpcs:enable
		return $data;
	}

	private static function append( $to, $offset, $data ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- writes one downloaded piece at an offset of a multi-GB zip in our storage dir (resumable); WP_Filesystem can only write whole files.
		$fh = fopen( $to, 0 === $offset ? 'wb' : 'cb' );
		if ( ! $fh ) {
			throw new \RuntimeException( 'Could not write the download (disk full?).' );
		}
		ftruncate( $fh, $offset );
		fseek( $fh, $offset );
		$ok = fwrite( $fh, $data ) === strlen( $data );
		fclose( $fh );
		// phpcs:enable
		if ( ! $ok ) {
			throw new \RuntimeException( 'Could not write the download (disk full?).' );
		}
	}

	/* ====================== S3 (SigV4) ====================== */

	private static function s3_url( array $c, $key, array $query = array() ) {
		$ep   = rtrim( $c['endpoint'] ? $c['endpoint'] : 'https://s3.' . ( $c['region'] ? $c['region'] : 'us-east-1' ) . '.amazonaws.com', '/' ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Amazon S3 is an external service the admin opts into for offsite backups; documented in readme.txt "External services". No plugin assets are loaded from it.
		$path = '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $key ) ) );
		ksort( $query );
		$qs = str_replace( '%7E', '~', http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) );
		if ( false !== strpos( $ep, '.amazonaws.com' ) ) { // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- detects Amazon S3 (documented in readme.txt "External services") to pick its URL style. No plugin assets are loaded from it.
			$p = wp_parse_url( $ep );
			return array( $p['scheme'] . '://' . $c['bucket'] . '.' . $p['host'] . $path, $qs ); // Virtual-hosted style for AWS.
		}
		return array( $ep . '/' . rawurlencode( $c['bucket'] ) . $path, $qs ); // Path style for B2, R2, Wasabi, Spaces, MinIO.
	}

	private static function s3( array $t, $method, $key, array $query = array(), $body = '', array $extra = array() ) {
		$c                  = $t['cfg'];
		list( $url, $qs )   = self::s3_url( $c, $key, $query );
		$p                  = wp_parse_url( $url );
		$host               = $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		$region             = $c['region'] ? $c['region'] : ( false !== strpos( $host, 'r2.cloudflarestorage.com' ) ? 'auto' : 'us-east-1' );
		$h                  = array_change_key_case(
			$extra + array(
				'host'                 => $host,
				'x-amz-content-sha256' => hash( 'sha256', (string) $body ),
				'x-amz-date'           => gmdate( 'Ymd\THis\Z' ),
			)
		);
		$h['authorization'] = self::s3_sign( $c['access_key'], $c['secret_key'], $region, $method, $p['path'], $qs, $h );
		unset( $h['host'] );
		return self::http( $method, $url . ( '' !== $qs ? '?' . $qs : '' ), $h, '' === $body ? null : $body );
	}

	/** AWS Signature V4 Authorization header. $h: lower-case headers incl. host, x-amz-date, x-amz-content-sha256. */
	public static function s3_sign( $key, $secret, $region, $method, $path, $qs, array $h ) {
		ksort( $h );
		$canon = '';
		foreach ( $h as $k => $v ) {
			$canon .= $k . ':' . trim( $v ) . "\n";
		}
		$signed = implode( ';', array_keys( $h ) );
		$now    = $h['x-amz-date'];
		$day    = substr( $now, 0, 8 );
		$creq   = "$method\n$path\n$qs\n$canon\n$signed\n" . $h['x-amz-content-sha256'];
		$scope  = "$day/$region/s3/aws4_request";
		$sts    = "AWS4-HMAC-SHA256\n$now\n$scope\n" . hash( 'sha256', $creq );
		$k      = hash_hmac( 'sha256', 'aws4_request', hash_hmac( 'sha256', 's3', hash_hmac( 'sha256', $region, hash_hmac( 'sha256', $day, 'AWS4' . $secret, true ), true ), true ), true );
		return "AWS4-HMAC-SHA256 Credential=$key/$scope, SignedHeaders=$signed, Signature=" . hash_hmac( 'sha256', $sts, $k );
	}

	private static function s3_key( array $t, $name ) {
		return ltrim( trim( (string) ( $t['cfg']['prefix'] ?? '' ), '/' ) . '/' . $name, '/' );
	}

	/* ====================== public operations ====================== */

	/** Upload the next piece of $path as $name. $st persists between calls. Returns true when complete. */
	public static function upload( array $t, $path, $name, array &$st ) {
		$size = filesize( $path );
		$off  = (int) $st['offset'];
		$data = self::piece( $path, $off );
		$end  = $off + strlen( $data );
		switch ( $t['type'] ) {
			case 's3':
				$key = self::s3_key( $t, $name );
				if ( 0 === $off && $end >= $size ) {
					$r = self::s3( $t, 'PUT', $key, array(), $data, array( 'content-type' => 'application/zip' ) );
					if ( 200 !== $r[0] ) {
						self::fail( 'Upload', $r );
					}
					break;
				}
				if ( empty( $st['upload_id'] ) ) {
					$r = self::s3( $t, 'POST', $key, array( 'uploads' => '' ) );
					if ( 200 !== $r[0] || ! preg_match( '#<UploadId>([^<]+)</UploadId>#', $r[2], $m ) ) {
						self::fail( 'Starting the upload', $r );
					}
					$st['upload_id'] = $m[1];
					$st['parts']     = array();
				}
				$n = count( $st['parts'] ) + 1;
				$r = self::s3(
					$t,
					'PUT',
					$key,
					array(
						'partNumber' => (string) $n,
						'uploadId'   => $st['upload_id'],
					),
					$data
				);
				if ( 200 !== $r[0] || empty( $r[1]['etag'] ) ) {
					self::fail( 'Uploading part ' . $n, $r );
				}
				$st['parts'][] = trim( $r[1]['etag'], '"' );
				if ( $end >= $size ) {
					$xml = '<CompleteMultipartUpload>';
					foreach ( $st['parts'] as $i => $e ) {
						$xml .= '<Part><PartNumber>' . ( $i + 1 ) . '</PartNumber><ETag>"' . esc_html( $e ) . '"</ETag></Part>';
					}
					$r = self::s3( $t, 'POST', $key, array( 'uploadId' => $st['upload_id'] ), $xml . '</CompleteMultipartUpload>' );
					if ( 200 !== $r[0] || false !== strpos( $r[2], '<Error>' ) ) {
						self::fail( 'Finishing the upload', $r );
					}
				}
				break;

			case 'gdrive':
				$auth = self::bearer( $t );
				if ( empty( $st['session'] ) ) {
					$folder = self::gdrive_folder( $t );
					$r      = self::http(
						'POST',
						'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable',
						array(
							'Authorization'           => $auth,
							'Content-Type'            => 'application/json; charset=UTF-8',
							'X-Upload-Content-Type'   => 'application/zip',
							'X-Upload-Content-Length' => (string) $size,
						),
						wp_json_encode(
							array(
								'name'    => $name,
								'parents' => array( $folder ),
							)
						)
					);
					if ( 200 !== $r[0] || empty( $r[1]['location'] ) ) {
						self::fail( 'Starting the upload', $r );
					}
					$st['session'] = $r[1]['location'];
				}
				$r = self::http( 'PUT', $st['session'], array( 'Content-Range' => 'bytes ' . $off . '-' . ( $end - 1 ) . '/' . $size ), $data );
				if ( ! in_array( $r[0], array( 200, 201, 308 ), true ) ) {
					self::fail( 'Upload', $r );
				}
				if ( 308 === $r[0] ) { // Drive may keep fewer bytes than sent; continue from what it confirms.
					$end = preg_match( '/bytes=0-(\d+)/', (string) ( $r[1]['range'] ?? '' ), $m ) ? (int) $m[1] + 1 : $off;
					$end = min( $end, $size - 1 ); // 308 means not finished yet.
				}
				break;

			case 'dropbox':
				$auth = self::bearer( $t );
				$base = array(
					'Authorization' => $auth,
					'Content-Type'  => 'application/octet-stream',
				);
				if ( empty( $st['session'] ) ) {
					$r = self::http( 'POST', 'https://content.dropboxapi.com/2/files/upload_session/start', $base + array( 'Dropbox-API-Arg' => '{"close":false}' ), $data );
					$d = json_decode( $r[2], true );
					if ( 200 !== $r[0] || empty( $d['session_id'] ) ) {
						self::fail( 'Starting the upload', $r );
					}
					$st['session'] = $d['session_id'];
				} else {
					$r = self::http(
						'POST',
						'https://content.dropboxapi.com/2/files/upload_session/append_v2',
						$base + array(
							'Dropbox-API-Arg' => wp_json_encode(
								array(
									'cursor' => array(
										'session_id' => $st['session'],
										'offset'     => $off,
									),
								)
							),
						),
						$data
					);
					if ( 200 !== $r[0] ) {
						self::fail( 'Upload', $r );
					}
				}
				if ( $end >= $size ) {
					$arg = array(
						'cursor' => array(
							'session_id' => $st['session'],
							'offset'     => $end,
						),
						'commit' => array(
							'path'       => '/SiteCourier/' . $name,
							'mode'       => 'add',
							'autorename' => true,
						),
					);
					$r   = self::http( 'POST', 'https://content.dropboxapi.com/2/files/upload_session/finish', $base + array( 'Dropbox-API-Arg' => wp_json_encode( $arg ) ), '' );
					if ( 200 !== $r[0] ) {
						self::fail( 'Finishing the upload', $r );
					}
				}
				break;

			case 'webdav':
				self::webdav_put( $t, $path, $name );
				$end = $size;
				break;
		}
		$st['offset'] = $end;
		return $end >= $size;
	}

	/**
	 * WebDAV has no portable chunked upload, so the zip goes up in one PUT through the WordPress HTTP API, streamed
	 * from the file: the http_api_curl hook switches WordPress's own cURL handle to CURLOPT_UPLOAD with the file
	 * handle as CURLOPT_INFILE, so memory stays flat for multi-GB files. Without cURL the request is refused before
	 * anything is sent (the fsockopen transport would need the whole file in memory).
	 *
	 * @param array  $t    storage target.
	 * @param string $path local zip in our storage dir.
	 * @param string $name remote file name.
	 * @throws \RuntimeException When the upload fails.
	 */
	private static function webdav_put( array $t, $path, $name ) {
		$c    = $t['cfg'];
		$url  = trailingslashit( $c['url'] ) . rawurlencode( $name );
		$size = (int) filesize( $path );
		$fh   = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- read handle that cURL streams the multi-GB upload from (CURLOPT_INFILE); WP_Filesystem has no streaming read.
		if ( ! $fh ) {
			throw new \RuntimeException( 'Could not read the backup file.' );
		}
		$used   = false;
		$stream = static function ( $handle, $r, $u ) use ( $fh, $size, $url, &$used ) {
			if ( $u !== $url ) {
				return;
			}
			// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt -- configures WordPress's own cURL handle in http_api_curl (the hook WordPress provides); the request itself is made by wp_remote_request().
			curl_setopt( $handle, CURLOPT_UPLOAD, true );
			curl_setopt( $handle, CURLOPT_INFILE, $fh );
			curl_setopt( $handle, CURLOPT_INFILESIZE, $size );
			curl_setopt( $handle, CURLOPT_TIMEOUT, 0 ); // Size-dependent; a stall is caught by the low-speed limit instead.
			curl_setopt( $handle, CURLOPT_LOW_SPEED_LIMIT, 1024 );
			curl_setopt( $handle, CURLOPT_LOW_SPEED_TIME, 120 );
			// phpcs:enable
			$used = true;
		};
		$refuse = static function () {
			throw new \WpOrg\Requests\Exception( 'Uploading large backups to WebDAV needs the PHP cURL extension.', 'sitecourier_no_curl' );
		};
		add_action( 'http_api_curl', $stream, 10, 3 );
		add_action( 'requests-fsockopen.before_request', $refuse );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- one long streamed upload in a background job step.
		}
		try {
			$r = RemoteClient::with_pin( // Resolved, checked and pinned like a peer (see http()).
				$url,
				static function () use ( $url, $c, $size ) {
					return wp_remote_request(
						$url,
						array(
							'method'      => 'PUT',
							'timeout'     => 120,
							'redirection' => 0,
							'body'        => '',
							'headers'     => array(
								'Authorization'  => 'Basic ' . base64_encode( $c['username'] . ':' . $c['password'] ),
								'Content-Type'   => 'application/zip',
								'Content-Length' => (string) $size,
							),
						)
					);
				}
			);
		} finally {
			remove_action( 'http_api_curl', $stream, 10 );
			remove_action( 'requests-fsockopen.before_request', $refuse );
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the CURLOPT_INFILE handle above.
		}
		if ( is_wp_error( $r ) ) {
			throw new \RuntimeException( 'Storage not reachable: ' . esc_html( $r->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		if ( ! $used || $code < 200 || $code >= 300 ) {
			self::fail( 'Upload', array( $used ? $code : 0, array(), $used ? (string) wp_remote_retrieve_body( $r ) : 'the upload was not streamed' ) );
		}
	}

	private static function gdrive_folder( array &$t ) {
		if ( ! empty( $t['cfg']['folder'] ) ) {
			return $t['cfg']['folder'];
		}
		$r = self::http(
			'POST',
			'https://www.googleapis.com/drive/v3/files',
			array(
				'Authorization' => self::bearer( $t ),
				'Content-Type'  => 'application/json',
			),
			wp_json_encode(
				array(
					'name'     => 'SiteCourier Backups',
					'mimeType' => 'application/vnd.google-apps.folder',
				)
			)
		);
		$d = json_decode( $r[2], true );
		if ( empty( $d['id'] ) ) {
			self::fail( 'Creating the Drive folder', $r );
		}
		$t['cfg']['folder'] = $d['id'];
		self::put( $t );
		return $d['id'];
	}

	/** Backup zips stored there, newest first: [[id, name, size, modified], ...]. */
	public static function files( array $t ) {
		$out = array();
		switch ( $t['type'] ) {
			case 's3':
				$r = self::s3(
					$t,
					'GET',
					'',
					array(
						'list-type' => '2',
						'prefix'    => self::s3_key( $t, '' ),
					)
				);
				if ( 200 !== $r[0] ) {
					self::fail( 'Listing', $r );
				}
				preg_match_all( '#<Contents>.*?<Key>([^<]+)</Key>.*?<LastModified>([^<]+)</LastModified>.*?<Size>(\d+)</Size>.*?</Contents>#s', $r[2], $m, PREG_SET_ORDER );
				foreach ( $m as $x ) {
					$k     = html_entity_decode( $x[1], ENT_QUOTES | ENT_XML1 );
					$out[] = array(
						'id'       => $k,
						'name'     => basename( $k ),
						'size'     => (int) $x[3],
						'modified' => $x[2],
					);
				}
				break;
			case 'gdrive':
				$q = rawurlencode( "'" . self::gdrive_folder( $t ) . "' in parents and trashed = false" );
				$r = self::http( 'GET', "https://www.googleapis.com/drive/v3/files?q=$q&orderBy=modifiedTime%20desc&pageSize=100&fields=files(id,name,size,modifiedTime)", array( 'Authorization' => self::bearer( $t ) ) );
				$d = json_decode( $r[2], true );
				if ( 200 !== $r[0] ) {
					self::fail( 'Listing', $r );
				}
				foreach ( (array) ( $d['files'] ?? array() ) as $f ) {
					$out[] = array(
						'id'       => $f['id'],
						'name'     => $f['name'],
						'size'     => (int) ( $f['size'] ?? 0 ),
						'modified' => $f['modifiedTime'],
					);
				}
				break;
			case 'dropbox':
				$r = self::http(
					'POST',
					'https://api.dropboxapi.com/2/files/list_folder',
					array(
						'Authorization' => self::bearer( $t ),
						'Content-Type'  => 'application/json',
					),
					'{"path":"/SiteCourier"}'
				);
				if ( 409 === $r[0] ) {
					return array(); // Folder not created yet: nothing uploaded.
				}
				if ( 200 !== $r[0] ) {
					self::fail( 'Listing', $r );
				}
				foreach ( (array) ( json_decode( $r[2], true )['entries'] ?? array() ) as $f ) {
					if ( 'file' === ( $f['.tag'] ?? '' ) ) {
						$out[] = array(
							'id'       => $f['path_lower'],
							'name'     => $f['name'],
							'size'     => (int) $f['size'],
							'modified' => $f['server_modified'],
						);
					}
				}
				break;
			case 'webdav':
				$c = $t['cfg'];
				$r = self::http(
					'PROPFIND',
					trailingslashit( $c['url'] ),
					array(
						'Depth'         => '1',
						'Authorization' => 'Basic ' . base64_encode( $c['username'] . ':' . $c['password'] ),
					)
				);
				if ( 207 !== $r[0] ) {
					self::fail( 'Listing', $r );
				}
				preg_match_all( '#<(?:\w+:)?response>(.*?)</(?:\w+:)?response>#s', $r[2], $m );
				foreach ( $m[1] as $x ) {
					if ( preg_match( '#<(?:\w+:)?href>([^<]+\.zip)</#i', $x, $hr ) ) {
						preg_match( '#getcontentlength>(\d+)<#', $x, $sz );
						preg_match( '#getlastmodified>([^<]+)<#', $x, $mt );
						$out[] = array(
							'id'       => rawurldecode( basename( $hr[1] ) ),
							'name'     => rawurldecode( basename( $hr[1] ) ),
							'size'     => (int) ( $sz[1] ?? 0 ),
							'modified' => $mt[1] ?? '',
						);
					}
				}
				break;
		}
		$out = array_values(
			array_filter(
				$out,
				static function ( $f ) {
					return '.zip' === strtolower( substr( $f['name'], -4 ) );
				}
			)
		);
		usort(
			$out,
			static function ( $a, $b ) {
				return strtotime( $b['modified'] ) <=> strtotime( $a['modified'] );
			}
		);
		return $out;
	}

	/** Download the next piece of file $id into $to. Returns true when complete. */
	public static function download( array $t, $id, $to, array &$st ) {
		$off = (int) $st['offset'];
		if ( ! isset( $st['size'] ) ) {
			foreach ( self::files( $t ) as $f ) {
				if ( $f['id'] === $id ) {
					$st['size'] = $f['size'];
				}
			}
			if ( ! isset( $st['size'] ) ) {
				throw new \RuntimeException( 'That backup file no longer exists in ' . esc_html( $t['name'] ) . '.' );
			}
		}
		$range = array( 'Range' => 'bytes=' . $off . '-' . ( $off + self::PIECE - 1 ) );
		switch ( $t['type'] ) {
			case 's3':
				$r = self::s3( $t, 'GET', $id, array(), '', array( 'range' => $range['Range'] ) );
				break;
			case 'gdrive':
				$r = self::http( 'GET', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $id ) . '?alt=media', $range + array( 'Authorization' => self::bearer( $t ) ) );
				break;
			case 'dropbox':
				$r = self::http(
					'POST',
					'https://content.dropboxapi.com/2/files/download',
					$range + array(
						'Authorization'   => self::bearer( $t ),
						'Dropbox-API-Arg' => wp_json_encode( array( 'path' => $id ) ),
					)
				);
				break;
			default:
				$c = $t['cfg'];
				$r = self::http( 'GET', trailingslashit( $c['url'] ) . rawurlencode( $id ), $range + array( 'Authorization' => 'Basic ' . base64_encode( $c['username'] . ':' . $c['password'] ) ) );
		}
		if ( ! in_array( $r[0], array( 200, 206 ), true ) ) {
			self::fail( 'Download', $r );
		}
		if ( 200 === $r[0] && $off > 0 ) {
			throw new \RuntimeException( 'The storage does not support resumable downloads.' );
		}
		self::append( $to, $off, $r[2] );
		$st['offset'] = $off + strlen( $r[2] );
		return $st['offset'] >= $st['size'] || '' === $r[2];
	}
}
