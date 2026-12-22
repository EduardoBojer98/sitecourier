<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * Portable backup archives. A zip holds manifest.json, db/<suffix>.schema.json + db/<suffix>.jsonl
 * (rows in the same JSON form the migration engine uses) and files/<root>/<path>.
 * Import rebuilds them as an ordinary backup (sfb<key>_* tables + backup/<key>/ files), so the existing,
 * atomic Restore puts it live. No SQL from the archive is ever executed.
 */
class Archive {
	const FORMAT = 1;

	/** Zip of a finished export job, or null. */
	public static function zip_path( array $j ) {
		$f = Storage::dir() . '/work/' . $j['job_key'] . '/backup.zip';
		return 'export' === $j['type'] && is_file( $f ) ? $f : null;
	}

	/** Remember a typed import password for one job: encrypted file in its work dir, never in the jobs table. */
	public static function set_password( $upload, $pw ) {
		if ( '' !== $pw && Security::is_job_key( $upload ) ) {
			Files::put_contents( Storage::path( 'work', $upload ) . '/pw', Security::encrypt( $pw ) );
		}
	}

	/** One budgeted slice of an export. Returns true when finished. */
	public static function export( array &$j, $deadline ) {
		$b = Backups::get( (int) $j['params']['backup_id'] );
		if ( ! $b || 'available' !== $b['status'] ) {
			throw new \RuntimeException( 'Backup not available.' );
		}
		$dir                           = Storage::path( 'work', $j['job_key'] );
		$st                            = &$j['state'];
		$st                           += array(
			'i'      => 0,
			'cursor' => null,
			'rows'   => array(),
			'zipped' => false,
			'up'     => 0,
		);
		$tables                        = array_values(
			array_filter(
				array_keys( (array) $b['tables'] ),
				static function ( $s ) use ( $b ) {
					return ! empty( $b['tables'][ $s ]['backup'] ) && Security::is_identifier( $s );
				}
			)
		);
		$j['progress']['tables_total'] = count( $tables );
		if ( $st['i'] < count( $tables ) ) {
			$s      = $tables[ $st['i'] ];
			$schema = Db::schema( $s, false, $b['tables'][ $s ]['backup'] );
			wp_mkdir_p( "$dir/db" );
			if ( null === $st['cursor'] && ! isset( $st['rows'][ $s ] ) ) {
				Files::put_contents( "$dir/db/$s.schema.json", wp_json_encode( $schema ) );
				Files::put_contents( "$dir/db/$s.jsonl", '' );
				$st['rows'][ $s ]  = 0;
				$st['bytes'][ $s ] = 0;
			}
			$schema['table'] = $b['tables'][ $s ]['backup'];
			if ( isset( $st['bytes'][ $s ] ) ) { // R-7: drop a page written after the last saved cursor, so a resumed slice does not write it twice.
				Files::truncate( "$dir/db/$s.jsonl", (int) $st['bytes'][ $s ] );
			}
			while ( microtime( true ) < $deadline ) {
				$page = Db::rows( $schema, $st['cursor'], 2000 );
				$out  = '';
				foreach ( $page['rows'] as $r ) {
					$out .= wp_json_encode( $r ) . "\n";
				}
				if ( ! Files::append( "$dir/db/$s.jsonl", $out ) ) {
					throw new \RuntimeException( 'Could not write the backup (disk full?).' );
				}
				clearstatcache( true, "$dir/db/$s.jsonl" );
				$st['bytes'][ $s ]          = (int) filesize( "$dir/db/$s.jsonl" );
				$st['rows'][ $s ]          += count( $page['rows'] );
				$j['progress']['rows_done'] = array_sum( $st['rows'] );
				$j['progress']['current']   = 'Table ' . $s;
				$st['cursor']               = $page['cursor'];
				if ( $page['done'] ) {
					++$st['i'];
					$st['cursor']                 = null;
					$j['progress']['tables_done'] = $st['i'];
					break;
				}
			}
			return false;
		}
		if ( ! $st['zipped'] ) {
			if ( ! class_exists( 'ZipArchive' ) ) {
				throw new \RuntimeException( 'The PHP zip extension is needed to download backups.' );
			}
			$j['progress']['current'] = 'Building the zip file';
			$zip                      = new \ZipArchive();
			if ( true !== $zip->open( "$dir/backup.zip", \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
				throw new \RuntimeException( 'Could not create the zip file.' );
			}
			$zip->addFromString(
				'manifest.json',
				wp_json_encode(
					array(
						'format'     => self::FORMAT,
						'plugin'     => SITECOURIER_VERSION,
						'site'       => home_url(),
						'backup_id'  => $b['id'],
						'kind'       => $b['kind'],
						'label'      => $b['label'],
						'created_at' => $b['created_at'],
						'tables'     => $st['rows'],
					)
				)
			);
			foreach ( array_keys( $st['rows'] ) as $s ) {
				$zip->addFile( "$dir/db/$s.schema.json", "db/$s.schema.json" );
				$zip->addFile( "$dir/db/$s.jsonl", "db/$s.jsonl" );
			}
			$bdir = Storage::dir() . '/backup/' . $b['job_key'];
			if ( is_dir( $bdir ) ) {
				foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $bdir, \FilesystemIterator::SKIP_DOTS ) ) as $f ) {
					$rel = substr( $f->getPathname(), strlen( $bdir ) + 1 );
					if ( $f->isFile() && ! $f->isLink() && 'created.txt' !== $rel ) {
						list( $root, $path ) = array_pad( explode( '/', str_replace( '\\', '/', $rel ), 2 ), 2, '' );
						$name                = 'files/' . $root . '/' . Files::unstored( $path ); // Real names in the zip, so it stays portable.
						$zip->addFile( $f->getPathname(), $name );
						$zip->setCompressionName( $name, \ZipArchive::CM_STORE ); // Media is already compressed; storing is much faster.
					}
				}
			}
			$pw = Settings::backup_password();
			if ( '' !== $pw ) {
				$ok = defined( 'ZipArchive::EM_AES_256' );
				for ( $i = 0; $ok && $i < $zip->numFiles; $i++ ) {
					$ok = $zip->setEncryptionIndex( $i, \ZipArchive::EM_AES_256, $pw );
				}
				if ( ! $ok ) {
					$zip->unchangeAll();
					$zip->close();
					Storage::remove( 'work', $j['job_key'] );
					throw new \RuntimeException( "This server's PHP zip extension cannot encrypt. Clear the backup password in Settings, or ask your host for PHP zip with libzip 1.2 or newer." );
				}
				$j['report']['encrypted'] = true;
			}
			// shortcut: the zip is written in one slice; very large file backups may need a higher time budget.
			if ( ! $zip->close() ) {
				throw new \RuntimeException( 'Could not write the zip file (disk full?).' );
			}
			Storage::rrmdir( "$dir/db" );
			$st['zipped']             = true;
			$j['report']['zip_bytes'] = filesize( "$dir/backup.zip" );
			if ( $j['params']['upload_to'] ) {
				$j['progress']['bytes_total'] = $j['report']['zip_bytes'] * count( (array) $j['params']['upload_to'] );
				$j['progress']['bytes_done']  = 0;
			}
			return false;
		}
		// Optional: copy the zip to offsite storage, one resumable piece per call.
		$targets = array_values( (array) ( $j['params']['upload_to'] ?? array() ) );
		while ( $st['up'] < count( $targets ) && microtime( true ) < $deadline ) {
			$t = Offsite::get( $targets[ $st['up'] ] );
			if ( ! $t ) {
				$j['report']['warnings'][] = 'Offsite storage ' . sanitize_key( $targets[ $st['up'] ] ) . ' no longer exists; skipped.';
				++$st['up'];
				continue;
			}
			$j['progress']['current']    = 'Uploading to ' . $t['name'];
			$name                        = sanitize_file_name( wp_parse_url( home_url(), PHP_URL_HOST ) . '-backup-' . $b['id'] . '-' . gmdate( 'Ymd-His', strtotime( $b['created_at'] . ' UTC' ) ) . '.zip' );
			$up                          = &$st['upload'];
			$up                          = is_array( $up ) ? $up : array( 'offset' => 0 );
			$done                        = Offsite::upload( $t, "$dir/backup.zip", $name, $up );
			$j['progress']['bytes_done'] = $st['up'] * $j['report']['zip_bytes'] + (int) $up['offset'];
			if ( $done ) {
				$j['report']['uploaded'][] = $t['name'] . ': ' . $name;
				Log::add( 'info', 'offsite_uploaded', sprintf( 'Backup #%d copied to %s.', $b['id'], $t['name'] ), $j['id'] );
				++$st['up'];
				$up = null;
			}
			unset( $up );
		}
		if ( $st['up'] < count( $targets ) ) {
			return false;
		}
		unset( $j['progress']['current'] );
		if ( $targets && ! empty( $j['params']['remove_zip'] ) ) {
			Storage::remove( 'work', $j['job_key'] ); // Unattended offsite copy: no local download needed.
		}
		return true;
	}

	/** One budgeted slice of an import. Returns true when finished. */
	public static function import( array &$j, $deadline ) {
		$dir = Storage::dir() . '/work/' . $j['params']['upload'];
		$key = $j['job_key'];
		$st  = &$j['state'];
		$st += array(
			'phase'  => 'download',
			'e'      => 0,
			'tables' => array(),
			't'      => 0,
			'pos'    => 0,
			'n'      => 0,
		);

		if ( 'download' === $st['phase'] ) { // From offsite storage, when the job was started from a remote listing.
			if ( empty( $j['params']['from'] ) ) {
				$st['phase'] = 'extract';
			} else {
				$t = Offsite::get( (string) $j['params']['from']['target'] );
				if ( ! $t ) {
					throw new \RuntimeException( 'That offsite storage no longer exists.' );
				}
				$j['progress']['current'] = 'Downloading from ' . $t['name'];
				$dl                       = &$st['dl'];
				$dl                       = is_array( $dl ) ? $dl : array( 'offset' => 0 );
				while ( microtime( true ) < $deadline ) {
					if ( Offsite::download( $t, (string) $j['params']['from']['id'], "$dir/import.zip", $dl ) ) {
						$st['phase'] = 'extract';
						break;
					}
					$j['progress']['bytes_done']  = $dl['offset'];
					$j['progress']['bytes_total'] = (int) ( $dl['size'] ?? 0 );
				}
				return false;
			}
		}

		if ( 'extract' === $st['phase'] ) {
			if ( ! class_exists( 'ZipArchive' ) ) {
				throw new \RuntimeException( 'The PHP zip extension is needed to import backups.' );
			}
			$zip = new \ZipArchive();
			if ( true !== $zip->open( "$dir/import.zip" ) ) {
				throw new \RuntimeException( 'This is not a valid zip file.' );
			}
			$pwf = "$dir/pw";
			$pw  = is_file( $pwf ) ? (string) Security::decrypt( (string) Files::get_contents( $pwf ) ) : Settings::backup_password();
			if ( '' !== $pw ) {
				$zip->setPassword( $pw );
			}
			$man = json_decode( (string) $zip->getFromName( 'manifest.json' ), true );
			if ( ! is_array( $man ) && ( $zip->statName( 'manifest.json' )['encryption_method'] ?? 0 ) ) {
				Files::delete( $pwf );
				throw new \RuntimeException( 'This backup is encrypted. Enter its password.' ); // Checked before anything is extracted.
			}
			if ( ! is_array( $man ) || self::FORMAT !== (int) ( $man['format'] ?? 0 ) || ! is_array( $man['tables'] ?? null ) ) {
				throw new \RuntimeException( 'This zip is not a SiteCourier backup.' );
			}
			$st['manifest'] = array_intersect_key( $man, array_flip( array( 'site', 'label', 'created_at', 'tables', 'backup_id' ) ) );
			$bdir           = Storage::path( 'backup', $key );
			$roots          = Files::roots();
			wp_mkdir_p( "$dir/db" );
			if ( 0 === $st['e'] ) { // Zip bombs: the declared uncompressed size must fit on disk before anything is extracted.
				$total = 0;
				for ( $i = 0; $i < $zip->numFiles; $i++ ) {
					$total += (int) ( $zip->statIndex( $i )['size'] ?? 0 );
				}
				$free = Storage::free_space();
				if ( null !== $free && $total + 64 * MB_IN_BYTES > $free ) {
					throw new \RuntimeException( 'Not enough free disk space to extract this backup.' );
				}
			}
			for ( ; $st['e'] < $zip->numFiles; $st['e']++ ) {
				if ( microtime( true ) > $deadline ) {
					return false;
				}
				$name                     = (string) $zip->getNameIndex( $st['e'] );
				$j['progress']['current'] = $name;
				if ( preg_match( '#^db/([A-Za-z0-9_$]{1,64})\.(schema\.json|jsonl)$#D', $name, $m ) && isset( $man['tables'][ $m[1] ] ) ) {
					$to = "$dir/db/{$m[1]}.{$m[2]}";
				} elseif ( preg_match( '#^files/([a-z-]+)/(.+)$#D', $name, $m ) && isset( $roots[ $m[1] ] ) && ! Files::excluded( $m[2], array() ) && '/' !== substr( $name, -1 ) ) {
					wp_mkdir_p( "$bdir/{$m[1]}" );
					// Check the real name (rejects .., absolute paths, control chars, symlinks), then store it non-executable.
					$to = Security::safe_path( "$bdir/{$m[1]}", $m[2], false ) ? Security::safe_path( "$bdir/{$m[1]}", Files::stored( $m[2] ), false ) : false;
					if ( ! $to ) {
						$j['report']['skipped'][] = $name;
						continue;
					}
					wp_mkdir_p( dirname( $to ) );
				} else {
					continue; // Unknown entries are ignored, never extracted.
				}
				$in = $zip->getStream( $name );
				// Streamed: zip entries can be several GB. $to is inside our storage dir, checked by Security::safe_path above.
				$out = fopen( $to, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streamed extraction (multi-GB entries), validated storage path; WP_Filesystem has no streaming write.
				if ( ! $in || ! $out ) {
					throw new \RuntimeException( 'Could not extract ' . esc_html( sanitize_text_field( $name ) ) );
				}
				$want   = (int) ( $zip->statName( $name )['size'] ?? 0 );
				$copied = stream_copy_to_stream( $in, $out, $want + 1 ); // Never more than the entry declares.
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the zip entry stream opened by ZipArchive::getStream().
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the streamed extraction target above.
				if ( $copied !== $want ) {
					throw new \RuntimeException( 'Could not extract ' . esc_html( sanitize_text_field( $name ) ) . ' (disk full?)' );
				}
			}
			$zip->close();
			Files::delete( "$dir/import.zip" );
			Files::delete( "$dir/pw" );
			$st['phase']                   = 'db';
			$st['list']                    = array_values(
				array_filter(
					array_keys( $man['tables'] ),
					static function ( $s ) {
						return Security::is_identifier( $s ) && 0 !== stripos( $s, 'sitecourier_' );
					}
				)
			);
			$j['progress']['tables_total'] = count( $st['list'] );
			$j['progress']['rows_total']   = array_sum( array_map( 'intval', $man['tables'] ) );
			return false;
		}

		if ( 'db' === $st['phase'] && $st['t'] < count( $st['list'] ) ) {
			global $wpdb;
			$s      = $st['list'][ $st['t'] ];
			$table  = Db::key_table( 'b', $key, $s );
			$schema = json_decode( (string) Files::get_contents( "$dir/db/$s.schema.json" ), true );
			if ( ! is_array( $schema ) || ! is_file( "$dir/db/$s.jsonl" ) ) {
				throw new \RuntimeException( 'Table ' . esc_html( $s ) . ' is missing from the archive.' );
			}
			$schema['suffix'] = $s;
			if ( $st['pos'] > 0 && Db::count( $table ) !== (int) $st['n'] ) { // R-7: rows inserted after the last saved position (crash): import this table again.
				Log::add( 'warning', 'archive_table_restarted', sprintf( 'Table %s was imported only in part before an interruption; importing it again.', $s ), $j['id'] );
				$j['progress']['rows_done'] = max( 0, ( $j['progress']['rows_done'] ?? 0 ) - (int) $st['n'] );
				$st['pos']                  = 0;
				$st['n']                    = 0;
			}
			if ( 0 === $st['pos'] ) {
				// The archive is untrusted: create_table() rebuilds the DDL from whitelisted parts (prepared, safe under any sql_mode);
				// tables with generated columns are created LIKE this site's own table, after an exact column match (ADR-015).
				if ( Db::has_generated( $schema ) ? ! Db::create_like( $table, $s, $schema ) : ! Db::create_table( $table, $schema ) ) {
					Log::add( 'error', 'archive_create_failed', $s . ': ' . substr( $wpdb->last_error, 0, 500 ), $j['id'] );
					throw new \RuntimeException( 'Could not create table ' . esc_html( $s ) . ' from the archive.' );
				}
			}
			$j['progress']['current'] = 'Table ' . $s;
			Db::import_session();
			$fh   = fopen( "$dir/db/$s.jsonl", 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- resumable cursor (fseek/fgets) over a multi-GB row file in our storage dir; WP_Filesystem cannot stream.
			if ( ! $fh ) {
				throw new \RuntimeException( 'Table ' . esc_html( $s ) . ' is missing from the archive.' );
			}
			fseek( $fh, $st['pos'] );
			$eof = false;
			while ( microtime( true ) < $deadline ) {
				$rows = array();
				$l    = fgets( $fh );
				while ( false !== $l ) {
					$rows[] = json_decode( $l, true );
					if ( count( $rows ) >= 500 ) {
						break;
					}
					$l = fgets( $fh );
				}
				list( $names, $vals ) = Db::data_columns( $schema, $rows );
				Db::insert_rows( $table, $names, $vals );
				$st['pos']                  = ftell( $fh );
				$st['n']                   += count( $rows );
				$j['progress']['rows_done'] = ( $j['progress']['rows_done'] ?? 0 ) + count( $rows );
				if ( count( $rows ) < 500 ) {
					$eof = true;
					break;
				}
			}
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the cursor stream above.
			if ( $eof ) {
				$want               = (int) ( $st['manifest']['tables'][ $s ] ?? -1 );
				$st['tables'][ $s ] = array(
					'live'   => $wpdb->prefix . $s,
					'backup' => $table,
					'rows'   => Db::count( $table ),
				);
				$st['ok'][ $s ]     = $st['tables'][ $s ]['rows'] === $want;
				$st['pos']          = 0;
				$st['n']            = 0;
				++$st['t'];
				$j['progress']['tables_done'] = $st['t'];
			}
			return false;
		}

		$m  = $st['manifest'];
		$ok = ! in_array( false, (array) ( $st['ok'] ?? array() ), true );
		$id = Backups::record( $key, 'imported', 'Imported from ' . esc_url_raw( (string) ( $m['site'] ?? '' ) ) . ( ! empty( $m['label'] ) ? ' — ' . $m['label'] : '' ), $st['tables'], $ok );
		Storage::remove( 'work', $j['params']['upload'] );
		$j['report']['backup_id'] = $id;
		$j['report']['verified']  = $ok;
		unset( $j['progress']['current'] );
		return true;
	}
}
