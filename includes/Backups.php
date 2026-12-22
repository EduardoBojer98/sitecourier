<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/** Backup records (tables renamed to sfb<key>_* plus files under storage/backup/<key>). */
class Backups {

	private static function t() {
		return Schema::table( 'backups' );
	}

	/** Create or extend the record for $key. Returns id. $env_id: the connection whose push made it, null when made here. */
	public static function record( $key, $kind, $label, $tables, $verified, $env_id = null ) {
		global $wpdb;
		$row   = self::by_key( $key );
		$files = Files::backup_size( $key );
		$data  = array(
			'files'    => wp_json_encode( $files ),
			'verified' => $row ? (int) ( $row['verified'] && $verified ) : (int) $verified,
		);
		if ( null !== $tables ) {
			$data['tables'] = wp_json_encode( $tables );
		}
		if ( $row ) {
			$wpdb->update( self::t(), $data, array( 'id' => $row['id'] ) );
			return (int) $row['id'];
		}
		$wpdb->insert(
			self::t(),
			$data + array(
				'job_key'    => $key,
				'kind'       => $kind,
				'label'      => sanitize_text_field( $label ),
				'status'     => 'available',
				'env_id'     => $env_id ? (int) $env_id : null,
				'created_at' => current_time( 'mysql', true ),
			)
		);
		$id = (int) $wpdb->insert_id; // Read before Log::add, which inserts its own row.
		Log::add( 'info', 'backup_created', sprintf( 'Backup #%d (%s) created.', $id, $kind ) );
		return $id;
	}

	public static function by_key( $key ) {
		global $wpdb;
		return self::decode( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE job_key = %s', self::t(), $key ), ARRAY_A ) );
	}

	public static function get( $id ) {
		global $wpdb;
		return self::decode( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::t(), $id ), ARRAY_A ) );
	}

	private static function decode( $r ) {
		if ( $r ) {
			$r['tables'] = $r['tables'] ? json_decode( $r['tables'], true ) : array();
			$r['files']  = $r['files'] ? json_decode( $r['files'], true ) : array();
			$r['id']     = (int) $r['id'];
			$r['env_id'] = $r['env_id'] ? (int) $r['env_id'] : null;
		}
		return $r;
	}

	public static function all() {
		global $wpdb;
		return array_map( array( __CLASS__, 'decode' ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 200', self::t() ), ARRAY_A ) );
	}

	/** Re-check that backup tables still hold the recorded row counts and files exist. */
	public static function verify( $id ) {
		global $wpdb;
		$b  = self::get( $id );
		$ok = (bool) $b;
		foreach ( $b ? (array) $b['tables'] : array() as $t ) {
			if ( ! empty( $t['backup'] ) && ( ! Db::table_exists( $t['backup'] ) || ( null !== $t['rows'] && Db::count( $t['backup'] ) !== (int) $t['rows'] ) ) ) {
				$ok = false;
			}
		}
		if ( $b && ! empty( $b['files']['files'] ) && Files::backup_size( $b['job_key'] )['files'] !== (int) $b['files']['files'] ) {
			$ok = false;
		}
		if ( $b ) {
			$wpdb->update( self::t(), array( 'verified' => (int) $ok ), array( 'id' => $id ) );
		}
		return $ok;
	}

	/** Budgeted restore. Current state becomes a new "pre-restore" backup, so nothing is destroyed. */
	public static function restore( $id, $deadline ) {
		global $wpdb;
		$b = self::get( $id );
		if ( ! $b || ! in_array( $b['status'], array( 'available', 'restoring' ), true ) ) {
			throw new \RuntimeException( esc_html__( 'Backup not available.', 'sitecourier' ) );
		}
		if ( 'available' === $b['status'] && Sync::has_snapshot( $b['job_key'] ) ) { // Content-sync backup: posts are put back, the current ones saved first.
			$res = Sync::restore_snapshot( $b['job_key'] );
			self::record( $res['key'], 'pre-restore', sprintf( 'Before restoring backup #%d', $id ), null, true, $b['env_id'] );
			if ( $res['failed'] ) { // Stays "available": the admin can retry; the pre-restore backup holds the state before this attempt.
				Log::add( 'error', 'backup_restore_failed', sprintf( 'Backup #%d (content sync) restored only in part; not restored: %s.', $id, implode( ', ', $res['failed'] ) ) );
				throw new \RuntimeException( esc_html( sprintf( /* translators: %s: list of post addresses */ __( 'Some posts could not be restored: %s. The other posts were restored, and the state before this attempt was saved as a new backup.', 'sitecourier' ), implode( ', ', $res['failed'] ) ) ) );
			}
			$wpdb->update( self::t(), array( 'status' => 'restored' ), array( 'id' => $id ) );
			Log::add( 'info', 'backup_restored', sprintf( 'Backup #%d (content sync) restored.', $id ) );
			return array( 'done' => true );
		}
		$new = $b['files']['restore_key'] ?? null;
		if ( 'available' === $b['status'] ) {
			$tables  = array();
			$swapped = $new && Security::is_job_key( $new ) ? self::swapped_already( $b['tables'], $new ) : null;
			if ( null === $swapped ) {
				$new                       = strtolower( wp_generate_password( 6, false ) );
				$b['files']['restore_key'] = $new;
				// R-6: the key is saved before the RENAME, so a crash right after it can be recognised on retry.
				$wpdb->update( self::t(), array( 'files' => wp_json_encode( $b['files'] ) ), array( 'id' => $id ) );
				if ( array_filter( array_column( (array) $b['tables'], 'backup' ) ) ) {
					$tables = Db::restore( $b['tables'], $new ); // Atomic; throws (status stays "available") if it cannot restore.
				}
			} else {
				$tables = $swapped;
				Db::after_swap( $tables, $new );
				Log::add( 'warning', 'backup_restore_recovered', sprintf( 'Restore of backup #%d was interrupted after the database swap; continuing.', $id ) );
			}
			$wpdb->update(
				self::t(),
				array(
					'status' => 'restoring',
					'files'  => wp_json_encode( $b['files'] ),
				),
				array( 'id' => $id )
			);
			self::record( $new, 'pre-restore', sprintf( 'Before restoring backup #%d', $id ), $tables, true );
			Log::add( 'warning', 'backup_restore_started', sprintf( 'Restoring backup #%d; current state saved as a new backup.', $id ) );
		}
		if ( ! Security::is_job_key( $new ) ) {
			throw new \RuntimeException( esc_html__( 'Corrupt restore state.', 'sitecourier' ) );
		}
		if ( ! Files::restore( $b['job_key'], $new, $deadline ) ) {
			return array( 'done' => false );
		}
		$wpdb->update( self::t(), array( 'status' => 'restored' ), array( 'id' => $id ) );
		self::record( $new, 'pre-restore', '', null, true );
		Log::add( 'info', 'backup_restored', sprintf( 'Backup #%d restored.', $id ) );
		return array( 'done' => true );
	}

	/**
	 * After a crash: did an earlier attempt with restore key $new already swap the tables in?
	 * True when every backup table is gone and at least one table it moved aside exists (backup tables dropped by
	 * someone else are not a finished swap). Returns Db::restore()'s table map, or null.
	 */
	private static function swapped_already( $backup_tables, $new ) {
		$tables = array();
		$any    = false;
		foreach ( (array) $backup_tables as $s => $t ) {
			if ( empty( $t['backup'] ) || ! Security::is_identifier( $s ) ) {
				continue;
			}
			if ( Db::table_exists( $t['backup'] ) ) {
				return null; // Not (fully) swapped: RENAME is atomic, so nothing happened.
			}
			$bak          = Db::key_table( 'b', $new, $s );
			$moved        = Db::table_exists( $bak );
			$any          = $any || $moved;
			$tables[ $s ] = array(
				'live'   => Db::live( $s ),
				'backup' => $moved ? $bak : null,
				'rows'   => $moved ? Db::count( $bak ) : null,
			);
		}
		return $any ? $tables : null;
	}

	/** Permanently remove a backup's tables and files. */
	public static function delete( $id ) {
		global $wpdb;
		$b = self::get( $id );
		if ( ! $b ) {
			return false;
		}
		Db::drop_key_tables( $b['job_key'], 'b' );
		Storage::remove( 'backup', $b['job_key'] );
		$wpdb->delete( self::t(), array( 'id' => $id ) );
		Log::add( 'warning', 'backup_deleted', sprintf( 'Backup #%d deleted.', $id ) );
		return true;
	}

	/**
	 * Keep the newest N automatic backups; never remove the newest verified one, nor any younger than $min_age seconds.
	 * R-9: backups an admin made or imported on purpose ("manual", "imported") are never pruned and do not count.
	 */
	public static function prune( $min_age = 0 ) {
		$keep            = max( 1, (int) Settings::get( 'backup_retention' ) );
		$avail           = array_values(
			array_filter(
				self::all(),
				static function ( $b ) {
					return 'available' === $b['status'] && ! in_array( $b['kind'], array( 'manual', 'imported' ), true );
				}
			)
		);
		$newest_verified = null;
		foreach ( $avail as $b ) {
			if ( $b['verified'] ) {
				$newest_verified = $b['id'];
				break;
			}
		}
		foreach ( array_slice( $avail, $keep ) as $b ) {
			if ( $b['id'] !== $newest_verified && strtotime( $b['created_at'] . ' UTC' ) < time() - $min_age ) {
				self::delete( $b['id'] );
			}
		}
	}
}
