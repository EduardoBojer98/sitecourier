<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * Find and replace inside this site's own database (job type "replace"). Runs through the job runner, one
 * page of one table per call. A real run first copies the tables it will touch into a backup, then rewrites
 * only changed text cells with prepared UPDATEs keyed by primary key. Values go through Replacer, so
 * serialized, JSON and URL-encoded data stay valid and nothing is unserialize()d.
 */
class LocalReplace {
	const PAGE = 500;

	private static $schemas = array();

	private static function schema( $s ) {
		return self::$schemas[ $s ] ?? ( self::$schemas[ $s ] = Db::schema( $s, false ) );
	}

	/** Column index => name of the text columns that may be rewritten: never keys, unique columns, generated columns or GUIDs. */
	private static function columns( array $sch ) {
		$skip = $sch['pk'];
		foreach ( $sch['indexes'] as $i ) {
			if ( $i['unique'] ) {
				$skip = array_merge( $skip, array_column( $i['cols'], 0 ) );
			}
		}
		$out = array();
		foreach ( $sch['columns'] as $i => $c ) {
			if ( preg_match( '/char|text|json/i', $c['type'] ) && ! $c['generated'] && ! in_array( $c['name'], $skip, true ) && ! ( 'posts' === $sch['suffix'] && 'guid' === $c['name'] ) ) {
				$out[ $i ] = $c['name'];
			}
		}
		return $out;
	}

	/** One unit of work. Returns true when the job is done. */
	public static function unit( array &$j ) {
		$p  = $j['params'];
		$st = &$j['state'];
		if ( empty( $st['init'] ) ) {
			$info = Db::tables();
			$all  = array_keys( $info );
			$want = null === $p['tables'] ? $all : array_values( array_intersect( $p['tables'], $all ) );
			$st   = array(
				'init'   => true,
				'tables' => array(),
				'ti'     => 0,
				'cursor' => null,
				'map'    => array(),
				'stats'  => array(),
				'phase'  => 'replace',
			);
			$rows = 0;
			foreach ( $want as $s ) {
				$sch = self::schema( $s );
				if ( 'InnoDB' !== ( $info[ $s ]['engine'] ?? '' ) && $sch['pk'] ) {
					$j['report']['warnings'][] = "Table $s is not InnoDB: an interrupted run may apply some rows twice there.";
				}
				if ( ! $sch['pk'] ) {
					$j['report']['warnings'][] = "Table $s has no primary key and was skipped.";
				} elseif ( self::columns( $sch ) ) {
					$st['tables'][] = $s;
					$rows          += Db::count( $GLOBALS['wpdb']->prefix . $s );
				}
			}
			$j['report']   = array_merge(
				$j['report'],
				array(
					'replacements_made' => 0,
					'rows_changed'      => 0,
				)
			);
			$j['progress'] = array_merge(
				$j['progress'],
				array(
					'tables_total' => count( $st['tables'] ),
					'tables_done'  => 0,
					'rows_total'   => $rows,
					'rows_done'    => 0,
				)
			);
			if ( ! $st['tables'] ) {
				$j['report']['warnings'][] = 'No table with text columns to search.';
				return true;
			}
			$st['phase'] = $j['dry_run'] ? 'replace' : 'backup';
			$j['stage']  = $j['dry_run'] ? 'replacing' : 'backing_up';
			return false;
		}
		return 'backup' === $st['phase'] ? self::backup( $j ) : self::replace( $j );
	}

	private static function backup( array &$j ) {
		$st = &$j['state'];
		if ( $st['ti'] < count( $st['tables'] ) ) {
			$s = $st['tables'][ $st['ti'] ];
			if ( null === $st['cursor'] ) {
				$st['map'][ $s ] = array(
					'live'   => $GLOBALS['wpdb']->prefix . $s,
					'backup' => Db::key_table( 'b', $j['job_key'], $s ),
					'rows'   => Db::count( $GLOBALS['wpdb']->prefix . $s ),
				);
			}
			$r = Db::copy_page( $s, $j['job_key'], $st['cursor'], 2000 );
			if ( true === $r ) {
				++$st['ti'];
				$st['cursor'] = null;
				++$j['progress']['tables_done'];
			} else {
				$st['cursor'] = $r;
			}
			return false;
		}
		$verified = true;
		foreach ( $st['map'] as $s => $t ) {
			if ( Db::count( $t['backup'] ) !== (int) $t['rows'] ) {
				$verified                  = false;
				$j['report']['warnings'][] = "Table $s changed while it was being copied.";
			}
		}
		$id                             = Backups::record( $j['job_key'], 'pre-replace', $j['params']['label'] ?: 'Before find & replace', $st['map'], $verified );
		$j['report']['backup_id']       = $id;
		$j['report']['backup_verified'] = $verified;
		Backups::prune();
		$st['phase']                  = 'replace';
		$st['ti']                     = 0;
		$j['progress']['tables_done'] = 0;
		$j['stage']                   = 'replacing';
		return false;
	}

	private static function replace( array &$j ) {
		global $wpdb;
		$st = &$j['state'];
		if ( $st['ti'] >= count( $st['tables'] ) ) {
			if ( ! $j['dry_run'] ) {
				wp_cache_flush();
			}
			return true;
		}
		$s      = $st['tables'][ $st['ti'] ];
		$sch    = self::schema( $s );
		$cols   = self::columns( $sch );
		$rep    = new Replacer( $j['params']['pairs'] );
		$n      = 0;
		$page   = Db::rows( $sch, $st['cursor'], self::PAGE );
		$all    = array_column( $sch['columns'], 'name' );
		$t      = $st['stats'][ $s ] ?? array(
			'table'        => $s,
			'rows_sampled' => 0,
			'rows_changed' => 0,
			'cells'        => 0,
			'replacements' => 0,
			'examples'     => array(),
		);
		$before = $j; // Restored if the page fails, so the saved cursor never moves past rows that were rolled back.
		$bstate = $st; // Value copy: $before['state'] shares the reference $st points to.
		$real   = ! $j['dry_run'];
		// A page's UPDATEs and the job cursor commit together, so an interrupted page is never applied twice
		// (replacing "a.com" with "b.a.com" would otherwise compound). Not guaranteed on non-transactional (MyISAM) tables.
		$real && $wpdb->query( 'START TRANSACTION' );
		try {
			foreach ( $page['rows'] as $r ) {
				$set = array();
				foreach ( $cols as $i => $name ) {
					if ( ! is_string( $r[ $i ] ) ) {
						continue; // NULL, or binary-looking data shipped as base64.
					}
					$new = $rep->replace( $r[ $i ], $n );
					if ( $new !== $r[ $i ] ) {
						$set[ $name ] = $new;
						if ( count( $t['examples'] ) < 3 ) {
							$at              = max( 0, strspn( $r[ $i ] ^ $new, "\0" ) - 40 );
							$t['examples'][] = array(
								'column' => $name,
								'before' => substr( $r[ $i ], $at, 160 ),
								'after'  => substr( $new, $at, 160 ),
							);
						}
					}
				}
				++$t['rows_sampled'];
				if ( ! $set ) {
					continue;
				}
				++$t['rows_changed'];
				$t['cells'] += count( $set );
				if ( $real ) {
					$where = array();
					foreach ( $sch['pk'] as $col ) {
						$where[ $col ] = Db::decode_value( $r[ array_search( $col, $all, true ) ] );
					}
					if ( false === $wpdb->update( $wpdb->prefix . $s, $set, $where ) ) {
						/* translators: %s: table name */
						throw new \RuntimeException( sprintf( esc_html__( 'Updating table %s failed; this page was not applied.', 'sitecourier' ), esc_html( $s ) ) );
					}
					do_action( 'sitecourier_replace_row', $s, $where ); // Test hook.
				}
			}
			$t['replacements']          += $n;
			$st['stats'][ $s ]           = $t;
			$st['cursor']                = $page['cursor'];
			$j['progress']['rows_done'] += count( $page['rows'] );
			$j['progress']['current']    = 'Table ' . $s;
			if ( $rep->skipped ) {
				$j['report']['serialized_skipped'] = ( $j['report']['serialized_skipped'] ?? 0 ) + $rep->skipped;
			}
			if ( $page['done'] ) {
				if ( $t['replacements'] ) {
					$j['report']['replacement_preview'][] = $t;
					$j['report']['replacements_made']     = ( $j['report']['replacements_made'] ?? 0 ) + $t['replacements'];
					$j['report']['rows_changed']          = ( $j['report']['rows_changed'] ?? 0 ) + $t['rows_changed'];
				}
				unset( $st['stats'][ $s ] );
				++$st['ti'];
				$st['cursor'] = null;
				++$j['progress']['tables_done'];
			}
			if ( $real ) {
				$live = Jobs::get( $j['id'] );
				if ( $live && in_array( $live['status'], array( 'paused', 'cancelled' ), true ) ) {
					$j['status'] = $live['status']; // Keep a pause issued during this page.
				}
				Jobs::save( $j ); // Cursor and rows commit together.
				$wpdb->query( 'COMMIT' );
			}
		} catch ( \Throwable $e ) {
			$real && $wpdb->query( 'ROLLBACK' );
			$j          = $before;
			$j['state'] = $bstate;
			throw $e;
		}
		return false;
	}
}
