<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * Working directory: staged transfers, file backups and zips. Lives in the uploads folder (filterable, e.g. to a
 * path outside the web root) under a random, hard-to-guess name, with deny rules for Apache and IIS.
 */
class Storage {
	const PUBLIC_CHECK = 'sitecourier_storage_public';

	/** @var string|null resolved storage dir for this request. */
	private static $dir;

	/** Folder that holds the storage dir. Filter `sitecourier_storage_base` to move it, e.g. outside the web root. */
	public static function base() {
		$up = wp_upload_dir( null, false );
		return untrailingslashit( (string) apply_filters( 'sitecourier_storage_base', $up['basedir'] ) );
	}

	public static function dir() {
		if ( null === self::$dir ) {
			$name = get_option( 'sitecourier_storage' );
			if ( ! $name || ! preg_match( '/^(sitecourier|siteferry)-storage-([A-Za-z0-9]{16})$/', $name, $m ) ) {
				$name = 'sitecourier-storage-' . wp_generate_password( 16, false );
				update_option( 'sitecourier_storage', $name, false );
				$m = array( $name, 'sitecourier', substr( $name, -16 ) );
			}
			$new = 'sitecourier-storage-' . $m[2]; // Folders adopted from SiteFerry get the current name on the move.
			$dir = self::base() . '/' . $new;
			// Up to 0.3.0 the folder sat directly in wp-content. Move it once; if the host refuses, keep using it there.
			$old = untrailingslashit( WP_CONTENT_DIR ) . '/' . $name;
			if ( ! is_dir( $dir ) && is_dir( $old ) && ! is_link( $old ) && wp_mkdir_p( dirname( $dir ) ) && ! Files::fs()->move( $old, $dir, false ) ) { // No overwrite: a parallel request may have moved it already.
				clearstatcache();
				if ( ! is_dir( $dir ) ) { // Not moved by a parallel request either: stay where it is.
					$dir = $old;
					$new = $name;
				}
			}
			if ( $new !== $name ) {
				update_option( 'sitecourier_storage', $new, false );
			}
			self::$dir = $dir;
		}
		return self::$dir;
	}

	/** URL the storage dir would be served at (it sits under uploads, wp-content or the WordPress root), else null. */
	public static function url() {
		$dir = wp_normalize_path( self::dir() );
		$up  = wp_upload_dir( null, false );
		$map = array(
			untrailingslashit( wp_normalize_path( $up['basedir'] ) ) => untrailingslashit( $up['baseurl'] ),
			untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) => untrailingslashit( content_url() ),
			untrailingslashit( wp_normalize_path( ABSPATH ) )        => untrailingslashit( site_url() ),
		);
		foreach ( $map as $path => $url ) {
			if ( 0 === strpos( $dir . '/', $path . '/' ) ) {
				return $url . substr( $dir, strlen( $path ) );
			}
		}
		return null;
	}

	/**
	 * Create the dir and its guard files (direct filesystem: this also runs in cron and loopback job steps). No guard file contains executable code.
	 */
	public static function ensure() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			throw new \RuntimeException( esc_html__( 'Cannot create the SiteCourier storage directory in the uploads folder.', 'sitecourier' ) );
		}
		Files::fs()->chmod( $dir, 0700 ); // Best effort: some hosts refuse.
		$guards = array(
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => '<?xml version="1.0"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>',
			'index.php'  => '', // Empty: only stops directory listings.
			'index.html' => '',
		);
		foreach ( $guards as $file => $body ) {
			$f = "$dir/$file";
			if ( ! is_file( $f ) || (string) Files::get_contents( $f ) !== $body ) {
				Files::put_contents( $f, $body );
			}
		}
		return $dir;
	}

	/** Cached probe record, only while it belongs to the current storage dir (path incl. base and folder name). */
	private static function cached() {
		$c = get_transient( self::PUBLIC_CHECK );
		return is_array( $c ) && isset( $c['result'], $c['dir'] ) && hash_equals( $c['dir'], md5( self::dir() ) ) ? $c : null;
	}

	/** Drop the cached result, e.g. after the storage settings changed. */
	public static function forget_public_check() {
		delete_transient( self::PUBLIC_CHECK );
	}

	/** Why the last check said what it said (short, translated), or ''. */
	public static function public_check_reason() {
		$c = self::cached();
		return $c ? (string) $c['reason'] : '';
	}

	/**
	 * Is the storage dir downloadable over HTTP? Writes a harmless random .txt file and fetches its URL (loopback).
	 * Fails closed. Returns 'denied' (an explicit 401/403/404/410, redirects not followed blindly), 'public' (the file came back),
	 * 'outside' (not under uploads, wp-content or the WordPress root, so not served at any of the site's URLs) or 'unknown'
	 * (redirect elsewhere, 5xx, timeout, a page without the token, another host such as a CDN). Cached for the current storage
	 * dir only: 12 hours when denied, 5 minutes otherwise. public_check_reason() says why.
	 */
	public static function public_check( $force = false ) {
		$c = self::cached();
		if ( ! $force && $c ) {
			return $c['result'];
		}
		$url = self::url();
		if ( ! $url ) {
			$res = array( 'outside', __( 'the folder is not under uploads, wp-content or the WordPress root', 'sitecourier' ) );
		} elseif ( wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( site_url(), PHP_URL_HOST ) ) {
			$res = array( 'unknown', __( 'the folder is served from another host (CDN?)', 'sitecourier' ) ); // A CDN may answer 404 for files only the origin has: not proof of anything.
		} else {
			$dir  = self::ensure();
			$tok  = wp_generate_password( 32, false );
			$file = 'probe-' . strtolower( wp_generate_password( 12, false ) ) . '.txt';
			Files::put_contents( "$dir/$file", $tok );
			try {
				$res = self::probe( "$url/$file", $tok );
			} finally {
				Files::delete( "$dir/$file" );
			}
		}
		set_transient(
			self::PUBLIC_CHECK,
			array(
				'result' => $res[0],
				'reason' => $res[1],
				'dir'    => md5( self::dir() ),
			),
			'denied' === $res[0] ? 12 * HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS
		);
		return $res[0];
	}

	/** Request the probe URL; follows at most 3 redirects, and only to the same path. Returns array( result, reason ). */
	private static function probe( $url, $tok ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		for ( $hops = 0; ; $hops++ ) {
			$r = wp_remote_get(
				$url,
				array(
					'timeout'     => 10,
					'redirection' => 0,
					'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, same loopback rule as WP-Cron.
				)
			);
			if ( is_wp_error( $r ) ) {
				/* translators: %s: error message from the HTTP request */
				return array( 'unknown', sprintf( __( 'request failed: %s', 'sitecourier' ), $r->get_error_message() ) );
			}
			$code = (int) wp_remote_retrieve_response_code( $r );
			/* translators: %d: HTTP status code */
			$why = sprintf( __( 'HTTP %d', 'sitecourier' ), $code );
			if ( in_array( $code, array( 401, 403, 404, 410 ), true ) ) {
				return array( 'denied', $why );
			}
			if ( $code >= 200 && $code < 300 ) {
				return false !== strpos( (string) wp_remote_retrieve_body( $r ), $tok )
					? array( 'public', $why )
					: array( 'unknown', $why . ' ' . __( '(the page did not contain the probe file)', 'sitecourier' ) );
			}
			if ( $code < 300 || $code >= 400 ) {
				return array( 'unknown', $why );
			}
			$next = self::redirect_target( $url, (string) wp_remote_retrieve_header( $r, 'location' ) );
			if ( ! $next || (string) wp_parse_url( $next, PHP_URL_PATH ) !== $path || self::bare_host( $next ) !== self::bare_host( $url ) ) { // Same site only (http/https and www. may change).
				return array( 'unknown', $why . ' ' . __( '(redirected to another page)', 'sitecourier' ) );
			}
			if ( $hops >= 3 ) {
				return array( 'unknown', $why . ' ' . __( '(too many redirects)', 'sitecourier' ) );
			}
			$url = $next;
		}
	}

	/** Absolute http(s) URL a Location header points to, or ''. */
	/**
	 * Host without a leading "www.", lowercased.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function bare_host( $url ) {
		return preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
	}

	private static function redirect_target( $from, $loc ) {
		$f = wp_parse_url( $from );
		if ( '' === $loc ) {
			return '';
		}
		if ( 0 === strpos( $loc, '//' ) ) {
			$loc = $f['scheme'] . ':' . $loc;
		} elseif ( 0 === strpos( $loc, '/' ) ) {
			$loc = $f['scheme'] . '://' . $f['host'] . ( isset( $f['port'] ) ? ':' . $f['port'] : '' ) . $loc;
		} elseif ( ! preg_match( '#^[a-z][a-z0-9+.-]*:#i', $loc ) ) {
			$loc = $f['scheme'] . '://' . $f['host'] . ( isset( $f['port'] ) ? ':' . $f['port'] : '' ) . rtrim( dirname( $f['path'] ), '/' ) . '/' . $loc;
		}
		return preg_match( '#^https?://#i', $loc ) ? $loc : '';
	}

	/** What to do when the storage folder is (or may be) reachable over HTTP. */
	public static function public_help() {
		return __( 'Your backups and transfer files could be downloaded by anyone who guesses the folder name. Apache and IIS use the deny rules SiteCourier writes; nginx ignores them. On nginx add this to the server block and reload: location ~* /sitecourier-storage- { deny all; } Better still, move the folder outside the web root with the sitecourier_storage_base filter.', 'sitecourier' );
	}

	/** admin_notices: warn administrators when the last check found the storage folder downloadable. Never makes a request itself. */
	public static function admin_notice() {
		$c = get_transient( self::PUBLIC_CHECK );
		if ( ! is_array( $c ) || 'public' !== ( $c['result'] ?? '' ) || ! self::cached() || ! Security::can() ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p><strong>%s</strong> %s</p></div>',
			esc_html__( 'SiteCourier: the storage folder can be downloaded from the web.', 'sitecourier' ),
			esc_html( self::public_help() )
		);
	}

	/** Sub directory for a job or backup, created on demand. $kind: staging|backup|work. */
	public static function path( $kind, $key ) {
		if ( ! in_array( $kind, array( 'staging', 'backup', 'work' ), true ) || ! Security::is_job_key( $key ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Bad storage path.', 'sitecourier' ) );
		}
		$p = self::ensure() . "/$kind/$key";
		wp_mkdir_p( $p );
		return $p;
	}

	/** Directories no API path may ever touch. */
	public static function protected_dirs() {
		$dirs = array( realpath( SITECOURIER_DIR ) );
		$s    = realpath( self::dir() );
		if ( $s ) {
			$dirs[] = $s;
		}
		return array_filter( $dirs );
	}

	public static function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			( $f->isDir() && ! $f->isLink() ) ? Files::rmdir( $f->getPathname() ) : Files::delete( $f->getPathname() ); // Links are unlinked, never followed.
		}
		Files::rmdir( $dir );
	}

	public static function remove( $kind, $key ) {
		if ( Security::is_job_key( $key ) ) {
			self::rrmdir( self::dir() . "/$kind/$key" );
		}
	}

	/** Remove partial chunked uploads (work dirs still holding upload.json) idle for $age seconds. Call from the daily cleanup. */
	public static function purge_uploads( $age = DAY_IN_SECONDS ) {
		foreach ( (array) glob( self::dir() . '/work/*/upload.json' ) as $f ) {
			$d = dirname( $f );
			$t = max( (int) filemtime( $f ), is_file( "$d/import.zip" ) ? (int) filemtime( "$d/import.zip" ) : 0 );
			if ( $t < time() - $age ) {
				self::remove( 'work', basename( $d ) );
			}
		}
	}

	public static function remove_all() {
		self::rrmdir( self::dir() );
	}

	/** Free bytes on the storage partition, or null when the host hides it. */
	public static function free_space() {
		$f = function_exists( 'disk_free_space' ) && is_dir( self::base() ) ? disk_free_space( self::base() ) : false; // Some hosts disable it; open_basedir makes is_dir() false.
		return false === $f ? null : (int) $f;
	}
}
