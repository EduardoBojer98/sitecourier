<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * File engine: resumable manifests, chunked read, staged append-only write, finalize with backup.
 * Paths are always relative to a named root and validated by Security::safe_path on every call.
 */
class Files {
	const MAX_CHUNK = 4194304;

	/** Environment-specific files never copied between sites. */
	const ALWAYS_EXCLUDE = array( 'cache', 'upgrade', 'upgrade-temp-backup', 'object-cache.php', 'advanced-cache.php', 'db.php', 'debug.log', '.git', '.svn', 'node_modules', '.DS_Store', 'wflogs', 'ai1wm-backups', 'updraft', 'backups-dup-lite', 'backups-dup-pro', 'wpvivid_backups', 'sitecourier-storage-*', 'siteferry-storage-*' ); // Old name: folders adopted from SiteFerry keep it.

	/**
	 * Name a file gets inside the storage folder (staging and backups). '%' and '.' are percent-encoded and '.sc'
	 * is appended, so a stored file has exactly one, non-executable extension: wp-config.php -> wp-config%2Ephp.sc.
	 * Web servers that map handlers by any extension in a name (Apache AddHandler) see only "sc".
	 */
	public static function stored( $rel ) {
		return str_replace( array( '%', '.' ), array( '%25', '%2E' ), (string) $rel ) . '.sc';
	}

	/** Inverse of stored(). shortcut: names without '.sc' are trees from 0.3.0 and are used as is; a 0.3.0 file really named *.sc is misread, drop this fallback once 0.3.0 backups have aged out. */
	public static function unstored( $rel ) {
		return '.sc' === substr( $rel, -3 ) ? rawurldecode( substr( $rel, 0, -3 ) ) : $rel;
	}

	/* ---------- Local file helpers: the only place the plugin reads, writes, moves or deletes small local files ---------- */

	/** @var \WP_Filesystem_Direct|null */
	private static $fs;

	/**
	 * WordPress's direct filesystem class. Instantiated directly instead of through WP_Filesystem(), because job
	 * steps run in WP-Cron and loopback requests where FTP/SSH credentials can never be asked for.
	 *
	 * @return \WP_Filesystem_Direct
	 */
	public static function fs() {
		if ( null === self::$fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			self::$fs = new \WP_Filesystem_Direct( null );
		}
		return self::$fs;
	}

	/** Mode for files we create; core's FS_CHMOD_FILE when WordPress defined it. */
	private static function file_mode() {
		return defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
	}

	/**
	 * Contents of a local file, or false.
	 *
	 * @param string $path absolute local path built by the plugin (never a URL).
	 * @return string|false
	 */
	public static function get_contents( $path ) {
		return is_file( $path ) ? self::fs()->get_contents( $path ) : false;
	}

	/**
	 * Replace a local file's contents.
	 *
	 * @param string $path absolute local path built by the plugin.
	 * @param string $data contents.
	 * @return bool
	 */
	public static function put_contents( $path, $data ) {
		return self::fs()->put_contents( $path, (string) $data, self::file_mode() );
	}

	/**
	 * Append to a local file (job logs and row cursors in the storage dir). WP_Filesystem has no append mode.
	 *
	 * @param string $path absolute local path built by the plugin.
	 * @param string $data bytes to append.
	 * @return bool
	 */
	public static function append( $path, $data ) {
		$fh = fopen( $path, 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- append-only stream; WP_Filesystem has no append. Path is in the plugin's storage dir.
		if ( ! $fh ) {
			return false;
		}
		$ok = fwrite( $fh, (string) $data ) === strlen( (string) $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- see fopen above.
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see fopen above.
		return $ok;
	}

	/** Cut a file in the plugin's storage back to $length bytes when it is longer (append logs after a crash). */
	public static function truncate( $path, $length ) {
		clearstatcache( true, $path );
		if ( ! is_file( $path ) || filesize( $path ) <= $length ) {
			return false;
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- WP_Filesystem has no truncate; path is in the plugin's storage dir.
		$fh = fopen( $path, 'r+b' );
		if ( ! $fh || ! ftruncate( $fh, (int) $length ) ) {
			throw new \RuntimeException( esc_html__( 'Could not write to the job work folder.', 'sitecourier' ) );
		}
		fclose( $fh );
		// phpcs:enable
		return true;
	}

	/**
	 * Delete one local file (never a directory, never follows a link to a directory).
	 *
	 * @param string $path absolute local path.
	 */
	public static function delete( $path ) {
		if ( is_file( $path ) || is_link( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Remove an empty directory.
	 *
	 * @param string $dir absolute local path.
	 * @return bool
	 */
	public static function rmdir( $dir ) {
		return self::fs()->rmdir( $dir, false );
	}

	/**
	 * Copy a local file, overwriting the target.
	 *
	 * @param string $from source path.
	 * @param string $to   target path.
	 * @return bool
	 */
	public static function copy( $from, $to ) {
		return self::fs()->copy( $from, $to, true, self::file_mode() );
	}

	/**
	 * One budgeted pass that renames files in 0.3.0 backups (stored under their real names, .php included) to
	 * stored() names. Skips backups being restored. Returns true when nothing is left to convert.
	 */
	public static function convert_legacy( $deadline ) {
		$done = true;
		foreach ( (array) glob( Storage::dir() . '/backup/*', GLOB_ONLYDIR ) as $bdir ) {
			$b = Security::is_job_key( basename( $bdir ) ) ? Backups::by_key( basename( $bdir ) ) : null;
			if ( $b && 'restoring' === $b['status'] ) {
				$done = false;
				continue;
			}
			foreach ( array_keys( self::roots() ) as $root ) {
				$rdir = "$bdir/$root";
				if ( ! is_dir( $rdir ) || is_link( $rdir ) ) {
					continue;
				}
				$legacy = array();
				foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $rdir, \FilesystemIterator::SKIP_DOTS ) ) as $f ) {
					if ( $f->isFile() && ! $f->isLink() && '.sc' !== substr( $f->getFilename(), -3 ) ) {
						$legacy[] = substr( $f->getPathname(), strlen( $rdir ) + 1 );
					}
				}
				foreach ( $legacy as $rel ) {
					if ( microtime( true ) > $deadline ) {
						return false;
					}
					self::move( "$rdir/$rel", "$rdir/" . self::stored( $rel ) );
				}
				foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $rdir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST ) as $f ) {
					if ( $f->isDir() && ! $f->isLink() && ! ( new \FilesystemIterator( $f->getPathname() ) )->valid() ) {
						rmdir( $f->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- empty folder left by the rename above, inside the plugin's storage dir.
					}
				}
			}
		}
		return $done;
	}

	/** Roots that can be copied. These constants are where WordPress itself keeps them; no API function returns them all. */
	public static function roots() {
		$up = wp_upload_dir( null, false );
		return array(
			'uploads'    => $up['basedir'],
			'themes'     => get_theme_root(),
			'plugins'    => WP_PLUGIN_DIR,
			'mu-plugins' => WPMU_PLUGIN_DIR,
			'languages'  => WP_LANG_DIR,
			'content'    => WP_CONTENT_DIR,
		);
	}

	/** Can files be written in $dir? A missing folder is judged by its nearest existing parent. Creates nothing. */
	public static function can_write( $dir ) {
		while ( ! file_exists( $dir ) && dirname( $dir ) !== $dir ) {
			$dir = dirname( $dir );
		}
		return is_dir( $dir ) && self::fs()->is_writable( $dir );
	}

	/** @param bool $create false when only reading: a dry run must not create a missing folder. */
	public static function root( $name, $create = true ) {
		$roots = self::roots();
		if ( ! is_string( $name ) || ! isset( $roots[ $name ] ) ) {
			throw new \InvalidArgumentException( 'Unknown file root.' );
		}
		if ( $create && ! is_dir( $roots[ $name ] ) ) {
			wp_mkdir_p( $roots[ $name ] );
		}
		return $roots[ $name ];
	}

	/** Paths (relative to content) owned by other roots, skipped when listing "content". */
	private static function content_skips() {
		$skip = array();
		foreach ( self::roots() as $k => $dir ) {
			if ( 'content' !== $k && 0 === strpos( $dir, WP_CONTENT_DIR . '/' ) ) {
				$skip[] = substr( $dir, strlen( WP_CONTENT_DIR ) + 1 );
			}
		}
		return $skip;
	}

	public static function excluded( $rel, array $patterns ) {
		$base = basename( $rel );
		foreach ( array_merge( self::ALWAYS_EXCLUDE, $patterns ) as $p ) {
			if ( fnmatch( $p, $base ) || fnmatch( $p, $rel ) || ( false === strpos( $p, '/' ) && false === strpbrk( $p, '*?[' ) && in_array( $p, explode( '/', $rel ), true ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * One page of a depth-first listing.
	 *
	 * @param string     $root    root name.
	 * @param array|null $cursor  {stack: string[], dir: string|null, offset: int}.
	 * @param array      $opts    exclude: patterns, only: top-level names (themes/plugins selection), limit.
	 * @return array{files: array, cursor: array|null, skipped: int}
	 */
	public static function manifest( $root, $cursor, array $opts ) {
		$base    = self::root( $root, false );
		$exclude = array_values( array_filter( (array) ( $opts['exclude'] ?? array() ), 'is_string' ) );
		$only    = isset( $opts['only'] ) && is_array( $opts['only'] ) ? $opts['only'] : null;
		$limit   = max( 1, min( 5000, (int) ( $opts['limit'] ?? 2000 ) ) );
		$skips   = 'content' === $root ? self::content_skips() : array();
		$cursor  = is_array( $cursor ) ? $cursor : array(
			'stack'  => array( '' ),
			'dir'    => null,
			'offset' => 0,
		);
		$stack   = array_values( array_filter( (array) ( $cursor['stack'] ?? array() ), 'is_string' ) );
		$dir     = isset( $cursor['dir'] ) && is_string( $cursor['dir'] ) ? $cursor['dir'] : null;
		$offset  = (int) ( $cursor['offset'] ?? 0 );
		$files   = array();
		$skipped    = 0;
		$incomplete = false; // A folder or file that could not be read: the list must not be used to delete anything.
		$t0         = microtime( true );

		while ( count( $files ) < $limit && microtime( true ) - $t0 < 10 ) {
			if ( null === $dir ) {
				if ( ! $stack ) {
					return array(
						'files'      => $files,
						'cursor'     => null,
						'skipped'    => $skipped,
						'incomplete' => $incomplete,
					);
				}
				$dir    = array_pop( $stack );
				$offset = 0;
			}
			$abs     = '' === $dir ? $base : Security::safe_path( $base, $dir );
			$entries = $abs && is_dir( $abs ) && ! is_link( $abs ) ? scandir( $abs ) : array();
			if ( false === $entries ) {
				$incomplete = true;
				$entries    = array();
			}
			$entries = array_values( array_diff( (array) $entries, array( '.', '..' ) ) );
			$subdirs = array();
			for ( $n = count( $entries ); $offset < $n && count( $files ) < $limit; $offset++ ) {
				$name = $entries[ $offset ];
				$rel  = '' === $dir ? $name : "$dir/$name";
				$full = $abs . '/' . $name;
				if ( ( '' === $dir && null !== $only && ! in_array( $name, $only, true ) ) || in_array( $rel, $skips, true ) || self::excluded( $rel, $exclude ) ) {
					continue;
				}
				if ( is_link( $full ) || false === Security::safe_path( $base, $rel ) ) {
					++$skipped;
					continue;
				}
				if ( is_dir( $full ) ) {
					$subdirs[] = $rel;
				} elseif ( is_file( $full ) && is_readable( $full ) ) {
					$files[] = array( $rel, filesize( $full ), filemtime( $full ) );
				} elseif ( is_file( $full ) ) {
					$incomplete = true;
				}
			}
			foreach ( array_reverse( $subdirs ) as $d ) {
				$stack[] = $d;
			}
			if ( $offset >= count( $entries ) ) {
				$dir = null;
			}
		}
		return array(
			'files'   => $files,
			'cursor'  => array(
				'stack'  => $stack,
				'dir'    => $dir,
				'offset' => $offset,
			),
			'skipped'    => $skipped,
			'incomplete' => $incomplete,
		);
	}

	public static function read( $root, $rel, $offset, $length ) {
		$path = self::excluded( (string) $rel, array() ) ? false : Security::safe_path( self::root( $root, false ), $rel );
		if ( ! $path || ! is_file( $path ) || is_link( $path ) ) {
			throw new \InvalidArgumentException( 'File not readable.' );
		}
		$size   = filesize( $path );
		$offset = max( 0, (int) $offset );
		$length = max( 1, min( self::MAX_CHUNK, (int) $length ) );
		// phpcs:disable WordPress.WP.AlternativeFunctions -- reads one chunk at an offset of a file that may be several GB; WP_Filesystem only reads whole files. $path passed Security::safe_path() above.
		$fh = fopen( $path, 'rb' );
		if ( ! $fh ) {
			throw new \RuntimeException( 'File not readable.' );
		}
		fseek( $fh, $offset );
		$data = (string) fread( $fh, $length );
		fclose( $fh );
		// phpcs:enable
		return array(
			'data'     => base64_encode( $data ),
			'sha'      => hash( 'sha256', $data ),
			'size'     => $size,
			'mtime'    => filemtime( $path ),
			'file_sha' => 0 === $offset ? hash_file( 'sha256', $path ) : null,
		);
	}

	private static function staged( $key, $root, $rel ) {
		self::root( $root );
		if ( ! Security::safe_path( self::root( $root ), $rel ) ) {
			throw new \InvalidArgumentException( 'Path not allowed.' );
		}
		$dir = Storage::path( 'staging', $key ) . '/' . $root;
		wp_mkdir_p( $dir );
		$path = Security::safe_path( $dir, self::stored( $rel ), false );
		if ( ! $path ) {
			throw new \InvalidArgumentException( 'Path not allowed.' );
		}
		$old = $dir . '/' . $rel; // Staged by 0.3.0 before an update in the middle of a job.
		return ! is_file( $path ) && is_file( $old ) && ! is_link( $old ) ? $old : $path;
	}

	/** Append one verified chunk to the staged copy. Resumable: retries rewrite from $offset. */
	public static function write( $key, $root, $rel, $offset, $b64, $sha, $size, $file_sha ) {
		if ( self::excluded( (string) $rel, array() ) ) {
			throw new \InvalidArgumentException( 'This path is never transferred.' ); // Drop-ins, logs, caches, other backups.
		}
		$data = base64_decode( (string) $b64, true );
		if ( false === $data || strlen( $data ) > self::MAX_CHUNK || ! hash_equals( (string) $sha, hash( 'sha256', $data ) ) ) {
			throw new \InvalidArgumentException( 'Chunk failed verification.' );
		}
		$size = (int) $size;
		if ( $size < 0 || $offset < 0 || $offset + strlen( $data ) > $size ) {
			throw new \InvalidArgumentException( 'Chunk outside file bounds.' );
		}
		$free = Storage::free_space();
		if ( null !== $free && 0 === $offset && $free < $size + 52428800 ) {
			throw new \RuntimeException( 'Not enough disk space on the destination.' );
		}
		$path = self::staged( $key, $root, $rel );
		wp_mkdir_p( dirname( $path ) );
		$have = is_file( $path ) ? filesize( $path ) : 0;
		if ( $offset > $have ) {
			throw new \RuntimeException( 'Chunk out of order.' );
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions -- writes one chunk at an offset (resumable transfer of files up to several GB); WP_Filesystem only writes whole files. $path passed Security::safe_path().
		$fh = fopen( $path, 'c+b' );
		if ( ! $fh ) {
			throw new \RuntimeException( 'Could not write file (disk full or not writable).' );
		}
		ftruncate( $fh, $offset );
		fseek( $fh, $offset );
		$ok = fwrite( $fh, $data ) === strlen( $data );
		fclose( $fh );
		// phpcs:enable
		if ( ! $ok ) {
			throw new \RuntimeException( 'Could not write file (disk full?).' );
		}
		clearstatcache( true, $path );
		$done = filesize( $path ) === $size;
		if ( $done && ! hash_equals( (string) $file_sha, hash_file( 'sha256', $path ) ) ) {
			self::delete( $path );
			throw new \RuntimeException( 'File checksum mismatch; it will be re-sent.' );
		}
		return array( 'done' => $done );
	}

	/**
	 * Move a local file (rename, or copy + delete across file systems), overwriting the target.
	 *
	 * @param string $from source path, validated by the caller.
	 * @param string $to   target path, validated by the caller.
	 * @throws \RuntimeException When the file could not be moved.
	 */
	public static function move( $from, $to ) {
		if ( is_link( $to ) ) {
			self::delete( $to ); // Removes the link itself. WP_Filesystem would treat a link to a folder as that folder and empty it.
		} elseif ( is_dir( $to ) ) { // WP_Filesystem would delete the whole directory to overwrite it; a file never replaces a directory.
			throw new \RuntimeException( 'Could not move file: a folder with that name exists.' );
		}
		wp_mkdir_p( dirname( $to ) );
		if ( ! self::fs()->move( $from, $to, true ) ) {
			throw new \RuntimeException( 'Could not move file.' );
		}
	}

	/**
	 * Run $fn with WordPress's maintenance page up; a .maintenance file that already existed is left alone.
	 * Same file, path and one-line content core's WP_Upgrader::maintenance_mode() writes (wp_maintenance() reads it),
	 * removed again in `finally`. Written directly because this runs in cron and loopback steps without FTP credentials.
	 */
	public static function maintenance( callable $fn ) {
		$f   = ABSPATH . '.maintenance';
		$own = ! file_exists( $f ) && self::put_contents( $f, '<?php $upgrading = ' . time() . ';' );
		try {
			return $fn();
		} finally {
			if ( $own ) {
				self::delete( $f ); // If this fails, WordPress itself ignores a .maintenance file older than 10 minutes.
			}
		}
	}

	/**
	 * Move staged files into place. Existing files go to backup/<key>/<root>/<stored path> first; new files are
	 * recorded in backup/<key>/created.txt so a rollback can remove them.
	 *
	 * @param array $items   [[root, rel, mtime], ...] to install.
	 * @param array $deletes [[root, rel], ...] to remove (moved to backup).
	 */
	public static function finalize( $key, array $items, array $deletes ) {
		$stats = self::maintenance(
			function () use ( $key, $items, $deletes ) {
				return self::install( $key, $items, $deletes );
			}
		);
		$code  = array( 'plugins', 'themes', 'mu-plugins' );
		if ( ( $stats['installed'] || $stats['deleted'] ) && function_exists( 'opcache_reset' ) && ! ini_get( 'opcache.restrict_api' ) ) {
			foreach ( array_merge( $items, $deletes ) as $it ) {
				if ( in_array( ( (array) $it )[0] ?? null, $code, true ) ) {
					@opcache_reset(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- warns when a host restricts the opcache API in a way restrict_api does not show; a failed reset only delays code refresh.
					break;
				}
			}
		}
		return $stats;
	}

	private static function install( $key, array $items, array $deletes ) {
		$bdir  = Storage::path( 'backup', $key );
		$stats = array(
			'installed' => 0,
			'replaced'  => 0,
			'deleted'   => 0,
		);
		foreach ( $items as $it ) {
			list( $root, $rel, $mtime ) = array_pad( (array) $it, 3, null );
			$staged                     = self::staged( $key, $root, $rel );
			$dest                       = Security::safe_path( self::root( $root ), $rel );
			if ( ! is_file( $staged ) ) {
				if ( $dest && is_file( $dest ) ) { // Already installed by an earlier, interrupted call.
					continue;
				}
				throw new \RuntimeException( 'Staged file missing: ' . esc_html( sanitize_text_field( $rel ) ) );
			}
			if ( is_file( $dest ) ) {
				self::move( $dest, $bdir . '/' . $root . '/' . self::stored( $rel ) );
				++$stats['replaced'];
			} elseif ( ! self::append( $bdir . '/created.txt', wp_json_encode( array( $root, $rel ) ) . "\n" ) ) {
					throw new \RuntimeException( 'Could not record the rollback list (disk full?).' ); // Without it a rollback could not remove this file.

			}
			self::move( $staged, $dest );
			self::fs()->chmod( $dest, self::file_mode() );
			if ( $mtime ) {
				self::fs()->touch( $dest, (int) $mtime );
			}
			++$stats['installed'];
		}
		foreach ( $deletes as $d ) {
			list( $root, $rel ) = array_pad( (array) $d, 2, null );
			$dest               = Security::safe_path( self::root( $root ), $rel );
			if ( $dest && is_file( $dest ) ) {
				self::move( $dest, $bdir . '/' . $root . '/' . self::stored( $rel ) );
				++$stats['deleted'];
			}
		}
		return $stats;
	}

	/**
	 * Undo a file backup in budgeted passes: current versions go to backup $new_key, backed-up files move back,
	 * files the original job created are moved out too. Returns true when finished.
	 */
	public static function restore( $key, $new_key, $deadline ) {
		$bdir = Storage::dir() . '/backup/' . $key;
		if ( ! is_dir( $bdir ) ) {
			return true;
		}
		$ndir    = Storage::path( 'backup', $new_key );
		$created = $bdir . '/created.txt';
		if ( is_file( $created ) ) {
			foreach ( file( $created, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
				$e = json_decode( $line, true );
				if ( is_array( $e ) && 2 === count( $e ) ) {
					$dest = Security::safe_path( self::root( $e[0] ), $e[1] );
					if ( $dest && is_file( $dest ) ) {
						self::move( $dest, "$ndir/{$e[0]}/" . self::stored( $e[1] ) );
					}
				}
			}
			self::delete( $created );
		}
		foreach ( array_keys( self::roots() ) as $root ) {
			$rdir = "$bdir/$root";
			if ( ! is_dir( $rdir ) ) {
				continue;
			}
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $rdir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( microtime( true ) > $deadline ) {
					return false;
				}
				if ( $f->isLink() || ! $f->isFile() ) {
					continue;
				}
				$rel  = self::unstored( substr( $f->getPathname(), strlen( $rdir ) + 1 ) );
				$dest = Security::safe_path( self::root( $root ), $rel );
				if ( ! $dest ) {
					continue;
				}
				if ( is_file( $dest ) ) {
					self::move( $dest, "$ndir/$root/" . self::stored( $rel ) );
				} elseif ( ! self::append( "$ndir/created.txt", wp_json_encode( array( $root, $rel ) ) . "\n" ) ) {
						throw new \RuntimeException( 'Could not record the rollback list (disk full?).' );
				}
				self::move( $f->getPathname(), $dest );
			}
		}
		Storage::rrmdir( $bdir );
		return true;
	}

	/** Copy one root into backup/<key>/<root> (manual backups), budgeted by $cursor. */
	public static function copy_root( $root, $key, $cursor, $exclude ) {
		$page = self::manifest(
			$root,
			$cursor,
			array(
				'exclude' => $exclude,
				'limit'   => 500,
			)
		);
		$base = self::root( $root );
		$bdir = Storage::path( 'backup', $key ) . '/' . $root;
		foreach ( $page['files'] as $f ) {
			$to = "$bdir/" . self::stored( $f[0] );
			wp_mkdir_p( dirname( $to ) );
			if ( ! copy( "$base/{$f[0]}", $to ) && is_file( "$base/{$f[0]}" ) ) { // R-8: a file deleted meanwhile is fine; a failed copy (disk full) is not.
				/* translators: %s: file path */
				throw new \RuntimeException( sprintf( esc_html__( 'Could not copy %s into the backup (disk full?). Free some space and resume.', 'sitecourier' ), esc_html( $f[0] ) ) );
			}
		}
		return array(
			'cursor' => $page['cursor'],
			'count'  => count( $page['files'] ),
			'bytes'  => array_sum( array_column( $page['files'], 1 ) ),
		);
	}

	public static function backup_size( $key ) {
		$dir = Storage::dir() . '/backup/' . $key;
		$n   = 0;
		$b   = 0;
		if ( is_dir( $dir ) ) {
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				if ( $f->isFile() && 'created.txt' !== $f->getFilename() ) {
					++$n;
					$b += $f->getSize();
				}
			}
		}
		return array(
			'files' => $n,
			'bytes' => $b,
		);
	}
}
