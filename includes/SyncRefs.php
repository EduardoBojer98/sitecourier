<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and rewrites post IDs inside one meta value, for sync ID remapping (ADR-014). Pure string work: nothing is
 * unserialized. Supported shapes: an integer ("12"), a comma list ("12,34"), and a flat serialized list of integers
 * or digit strings, as ACF stores relationship and gallery fields (a:2:{i:0;s:2:"12";i:1;i:34;}).
 * Anything else is "unsupported" (null), which sync treats as an unmapped reference.
 */
class SyncRefs {
	const LIST_RE = '/^a:(\d+):\{((?:i:\d+;(?:i:\d+;|s:\d+:"\d+";))*)\}$/';
	const ITEM_RE = '/i:\d+;(?:i:(\d+);|s:\d+:"(\d+)";)/';

	/**
	 * IDs held by $value, in order; zero means "none" and is left out. Null when the shape is not supported.
	 *
	 * @return int[]|null
	 */
	public static function ids( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return array();
		}
		if ( preg_match( '/^\d+(?:\s*,\s*\d+)*$/', $value ) ) {
			return self::nonzero( preg_split( '/\s*,\s*/', $value ) );
		}
		$items = self::list_items( $value );
		return null === $items ? null : self::nonzero( array_column( $items, 0 ) );
	}

	/**
	 * $value with every ID passed through $map (id => new id, or null when it has no match). Unmatched IDs are
	 * dropped from lists; a single unmatched ID becomes ''. Returns array( new value, number unmatched ), or null
	 * when the shape is not supported.
	 *
	 * @return array|null
	 */
	public static function rewrite( $value, callable $map ) {
		$raw = (string) $value;
		$t   = trim( $raw );
		$bad = 0;
		$fn  = static function ( $id ) use ( $map, &$bad ) {
			if ( 0 === (int) $id ) {
				return (int) $id; // "0" means no reference; keep it.
			}
			$new = $map( (int) $id );
			if ( null === $new ) {
				++$bad;
			}
			return $new;
		};
		if ( '' === $t ) {
			return array( $raw, 0 );
		}
		if ( preg_match( '/^\d+(?:\s*,\s*\d+)*$/', $t ) ) {
			$out = array_filter( array_map( $fn, preg_split( '/\s*,\s*/', $t ) ), 'is_int' );
			return array( implode( ',', $out ), $bad );
		}
		$items = self::list_items( $t );
		if ( null === $items ) {
			return null;
		}
		$parts = array();
		foreach ( $items as $it ) {
			$new = $fn( $it[0] );
			if ( null !== $new ) {
				$parts[] = $it[1] ? 's:' . strlen( (string) $new ) . ':"' . $new . '";' : 'i:' . $new . ';';
			}
		}
		$body = '';
		foreach ( $parts as $i => $p ) {
			$body .= 'i:' . $i . ';' . $p;
		}
		return array( 'a:' . count( $parts ) . ':{' . $body . '}', $bad );
	}

	/** True when $value holds a serialized object, enum or custom-serialized payload anywhere (also double-serialized). Errs towards true. */
	public static function has_object( $value ) {
		// Anywhere, not only after a delimiter: maybe_unserialize() trims first, and older PHP accepts a signed length (O:+8:).
		return (bool) preg_match( '/[OCE]:[+-]?\d+:"/', (string) $value );
	}

	/** @return array|null list of array( id, was_string ) */
	private static function list_items( $s ) {
		if ( ! preg_match( self::LIST_RE, $s, $m ) ) {
			return null;
		}
		preg_match_all( self::ITEM_RE, $m[2], $all, PREG_SET_ORDER );
		if ( count( $all ) !== (int) $m[1] ) {
			return null;
		}
		$out = array();
		foreach ( $all as $x ) {
			$is_str = isset( $x[2] ) && '' !== $x[2];
			$out[]  = array( (int) ( $is_str ? $x[2] : $x[1] ), $is_str );
		}
		return $out;
	}

	private static function nonzero( array $ids ) {
		return array_values( array_filter( array_map( 'intval', $ids ) ) );
	}
}
