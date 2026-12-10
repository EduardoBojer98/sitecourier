<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/** Private working directory: staging, manifests and file backups. Never web-served. */
class Storage {

	public static function dir() {
		$name = get_option( 'sitecourier_storage' );
		if ( ! $name || ! preg_match( '/^(sitecourier|siteferry)-storage-[A-Za-z0-9]{16}$/', $name ) ) {
			$name = 'sitecourier-storage-' . wp_generate_password( 16, false );
			update_option( 'sitecourier_storage', $name, false );
		}
		return WP_CONTENT_DIR . '/' . $name;
	}

	public static function ensure() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			throw new \RuntimeException( 'Cannot create the SiteCourier storage directory in wp-content.' );
		}
		@chmod( $dir, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- best effort on hosts that refuse.; plugin-owned storage dir; WP_Filesystem needs credentials, unavailable in background jobs
		$guards = array(
			'.htaccess'  => "Require all denied\nDeny from all\n",
			'web.config' => '<?xml version="1.0"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>',
			'index.php'  => "<?php\nhttp_response_code(404);\n",
			'index.html' => '',
		);
		foreach ( $guards as $file => $body ) {
			if ( ! file_exists( "$dir/$file" ) ) {
				file_put_contents( "$dir/$file", $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
		return $dir;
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

	/** Free bytes on the content partition, or null when the host hides it. */
	public static function free_space() {
		$f = function_exists( 'disk_free_space' ) ? @disk_free_space( WP_CONTENT_DIR ) : false; // phpcs:ignore
		return false === $f ? null : (int) $f;
	}
}
