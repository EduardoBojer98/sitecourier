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
			if ( ! is_dir( $dir ) && is_dir( $old ) && ! is_link( $old ) && wp_mkdir_p( dirname( $dir ) ) && ! @rename( $old, $dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.rename_rename -- one-time move of the plugin's own folder; WP_Filesystem needs credentials, unavailable in background jobs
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
	 * Create the dir and its guard files. Direct writes: this also runs in cron and loopback job steps, where
	 * WP_Filesystem may need FTP credentials that are not available. No guard file contains executable code.
	 */
	public static function ensure() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			throw new \RuntimeException( 'Cannot create the SiteCourier storage directory in the uploads folder.' );
		}
		@chmod( $dir, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- best effort on hosts that refuse; plugin-owned storage dir; WP_Filesystem needs credentials, unavailable in background jobs
		$guards = array(
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => '<?xml version="1.0"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>',
			'index.php'  => '', // Empty: only stops directory listings.
			'index.html' => '',
		);
		foreach ( $guards as $file => $body ) {
			$f = "$dir/$file";
			if ( ! is_file( $f ) || (string) file_get_contents( $f ) !== $body ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file in the plugin's own storage dir.
				file_put_contents( $f, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- see the method comment: background jobs have no WP_Filesystem credentials.
			}
		}
		return $dir;
	}

	/**
	 * Is the storage dir downloadable over HTTP? Writes a harmless random .txt file and fetches its URL (loopback).
	 * Returns 'denied' (request refused or 404), 'public', 'outside' (not under uploads, wp-content or the WordPress
	 * root, so not served at any of the site's URLs) or 'unknown' (loopback failed, or the URL is on another host such as a CDN). Cached: 12 hours when denied, 5 minutes otherwise.
	 */
	public static function public_check( $force = false ) {
		$c = get_transient( self::PUBLIC_CHECK );
		if ( ! $force && is_string( $c ) ) {
			return $c;
		}
		$url = self::url();
		$res = 'outside';
		if ( $url && wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( site_url(), PHP_URL_HOST ) ) {
			$res = 'unknown'; // A CDN may answer 404 for files only the origin has: not proof of anything.
		} elseif ( $url ) {
			$dir  = self::ensure();
			$tok  = wp_generate_password( 32, false );
			$file = 'probe-' . strtolower( wp_generate_password( 12, false ) ) . '.txt';
			file_put_contents( "$dir/$file", $tok ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- plain-text probe in the plugin's own storage dir, deleted right after the request.
			$r = wp_remote_get(
				"$url/$file",
				array(
					'timeout'     => 10,
					'redirection' => 0,
					'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, same loopback rule as WP-Cron.
				)
			);
			wp_delete_file( "$dir/$file" );
			if ( is_wp_error( $r ) ) {
				$res = 'unknown';
			} else {
				$res = false !== strpos( (string) wp_remote_retrieve_body( $r ), $tok ) ? 'public' : 'denied';
			}
		}
		set_transient( self::PUBLIC_CHECK, $res, 'denied' === $res ? 12 * HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
		return $res;
	}

	/** What to do when the storage folder is (or may be) reachable over HTTP. */
	public static function public_help() {
		return 'Your backups and transfer files could be downloaded by anyone who guesses the folder name. Apache and IIS use the deny rules SiteCourier writes; nginx ignores them. On nginx add this to the server block and reload: location ~* /sitecourier-storage- { deny all; } Better still, move the folder outside the web root with the sitecourier_storage_base filter.';
	}

	/** admin_notices: warn administrators when the last check found the storage folder downloadable. Never makes a request itself. */
	public static function admin_notice() {
		if ( 'public' !== get_transient( self::PUBLIC_CHECK ) || ! Security::can() ) {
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
			throw new \InvalidArgumentException( 'Bad storage path.' );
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
			( $f->isDir() && ! $f->isLink() ) ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- plugin-owned path validated by Security::safe_path; WP_Filesystem needs credentials, unavailable in background jobs
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- plugin-owned path validated by Security::safe_path; WP_Filesystem needs credentials, unavailable in background jobs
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
			$t = max( (int) filemtime( $f ), (int) @filemtime( "$d/import.zip" ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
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
		$f = function_exists( 'disk_free_space' ) ? @disk_free_space( self::base() ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- some hosts disable or restrict it.
		return false === $f ? null : (int) $f;
	}
}
