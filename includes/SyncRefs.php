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
	/** Core blocks whose attributes hold post IDs: block name => array( attribute => is a list ). */
	const BLOCK_IDS = array(
		'image'      => array( 'id' => false ),
		'file'       => array( 'id' => false ),
		'cover'      => array( 'id' => false ),
		'video'      => array( 'id' => false ),
		'audio'      => array( 'id' => false ),
		'media-text' => array( 'mediaId' => false ),
		'gallery'    => array( 'ids' => true ),
		'block'      => array( 'ref' => false ),
	);
	/** Block opener or void block, in WP_Block_Parser's grammar, for the BLOCK_IDS names: 1 head, 2 name, 3 attributes JSON, 4 tail. */
	const BLOCK_RE = '/(<!--\s+wp:(?:core\/)?(image|file|cover|video|audio|media-text|gallery|block)\s+)(\{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?\})(\s+\/?-->)/s';
	const CLASS_RE = '/(\bclass="[^"]*?)\bwp-image-(\d+)\b/';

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

	/** IDs in post content: block attributes in document order, then wp-image-N classes; repeats kept. */
	public static function content_ids( $html ) {
		$ids = array();
		self::rewrite_content(
			$html,
			static function ( $id ) use ( &$ids ) {
				$ids[] = $id;
				return $id;
			}
		);
		return $ids;
	}

	/**
	 * $html with every ID in BLOCK_IDS attributes and wp-image-N classes passed through $map (id => new id, or null
	 * when it has no match: the attribute, list item or class is then removed). Values of an unexpected shape are
	 * removed too and counted. Returns array( new html, number of unexpected values ). Blocks are found with core's
	 * delimiter grammar; attributes core cannot decode are left alone, as core ignores them (ADR-014 addendum).
	 *
	 * @return array
	 */
	public static function rewrite_content( $html, callable $map ) {
		$bad = 0;
		$one = static function ( $v ) use ( $map, &$bad ) { // array( new value ) to keep, array() to remove.
			if ( null === $v || 0 === $v || '0' === $v || '' === $v ) {
				return array( $v ); // No reference.
			}
			if ( ! ( is_int( $v ) && $v > 0 ) && ! ( is_string( $v ) && preg_match( '/^\d+$/D', $v ) ) ) {
				++$bad;
				return array();
			}
			$new = $map( (int) $v );
			if ( null === $new ) {
				return array();
			}
			return array( is_string( $v ) ? (string) $new : $new );
		};
		$html = preg_replace_callback(
			self::BLOCK_RE,
			static function ( $m ) use ( $one, &$bad ) {
				$attrs = json_decode( $m[3] );
				if ( ! $attrs instanceof \stdClass ) {
					return $m[0];
				}
				$changed = false;
				foreach ( self::BLOCK_IDS[ $m[2] ] as $name => $is_list ) {
					if ( ! property_exists( $attrs, $name ) ) {
						continue;
					}
					$old = $attrs->$name;
					if ( ! $is_list ) {
						$new = $one( $old );
					} elseif ( is_array( $old ) ) {
						$new = array( array_merge( array(), ...array_map( $one, $old ) ) );
					} else {
						++$bad;
						$new = array();
					}
					if ( array( $old ) === $new ) {
						continue;
					}
					$changed = true;
					if ( $new ) {
						$attrs->$name = $new[0];
					} else {
						unset( $attrs->$name );
					}
				}
				// Same encoding as core's serialize_block_attributes(), so the editor reads it back unchanged.
				$json = strtr(
					json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- must match core's encoding byte for byte.
					array(
						'--'  => '\\u002d\\u002d',
						'<'   => '\\u003c',
						'>'   => '\\u003e',
						'&'   => '\\u0026',
						'\\"' => '\\u0022',
					)
				);
				return $changed ? $m[1] . $json . $m[4] : $m[0];
			},
			(string) $html
		);
		$html = preg_replace_callback(
			self::CLASS_RE,
			static function ( $m ) use ( $one ) {
				$new = $one( $m[2] );
				return $new ? $m[1] . 'wp-image-' . $new[0] : rtrim( $m[1] );
			},
			$html
		);
		return array( $html, $bad );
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
