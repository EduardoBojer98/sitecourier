<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/**
 * Literal search/replace that is safe for PHP-serialized data.
 *
 * Serialized values are walked by a tokenizer and only string tokens are rewritten (with their byte
 * length recomputed). unserialize() is never called, so remote data cannot trigger object injection,
 * and classes unknown to this site are preserved byte-for-byte.
 */
class Replacer {
	/** Nesting limit. Each level costs two PHP frames, so this stays under Xdebug's default 512-frame limit. */
	const MAX_DEPTH = 128;

	/** @var array<string,string> */
	private $map = array();
	/** @var string|null */
	private $regex;
	/** @var int serialized-looking values left untouched because they did not parse. */
	public $skipped = 0;

	/** @param array<int,array{0:string,1:string}> $pairs */
	public function __construct( array $pairs ) {
		foreach ( $pairs as $p ) {
			if ( isset( $p[0], $p[1] ) && is_string( $p[0] ) && is_string( $p[1] ) && '' !== $p[0] && $p[0] !== $p[1] && ! isset( $this->map[ $p[0] ] ) ) {
				$this->map[ $p[0] ] = $p[1];
			}
		}
		if ( $this->map ) {
			$keys = array_keys( $this->map );
			usort(
				$keys,
				static function ( $a, $b ) {
					return strlen( $b ) - strlen( $a );
				}
			);
			// Lookahead stops "old.com" matching inside "old.com.au" or "old.company".
			$this->regex = '/(?:' . implode( '|', array_map( 'preg_quote', $keys, array_fill( 0, count( $keys ), '/' ) ) ) . ')(?![A-Za-z0-9_-]|\.[A-Za-z0-9])/';
		}
	}

	public function is_empty() {
		return ! $this->regex;
	}

	/**
	 * @param mixed $value
	 * @param int   $count incremented by the number of replacements made.
	 * @return mixed
	 */
	public function replace( $value, &$count = 0, $depth = 0 ) {
		if ( ! $this->regex || ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		if ( self::looks_serialized( $value ) ) {
			$pos = 0;
			$out = $this->walk( $value, $pos, $count, $depth );
			if ( null !== $out && strlen( $value ) === $pos ) {
				return $out;
			}
			++$this->skipped; // Never plain-replace something that may be serialized: lengths would break.
			return $value;
		}
		return $this->plain( $value, $count );
	}

	private function plain( $s, &$count ) {
		$map = $this->map;
		$n   = 0;
		$out = preg_replace_callback(
			$this->regex,
			static function ( $m ) use ( $map ) {
				return $map[ $m[0] ];
			},
			$s,
			-1,
			$n
		);
		if ( null === $out ) { // PCRE limit on a huge value: fall back to strtr (no boundary check).
			$out = strtr( $s, $map );
			$n   = (int) ( $out !== $s );
		}
		$count += $n;
		return $out;
	}

	public static function looks_serialized( $s ) {
		return (bool) preg_match( '/^(?:[bi]:-?\d+;|d:[-0-9.eE+INFA]+;|N;|a:\d+:\{.*\}|[OC]:\d+:".*\}|[sE]:\d+:".*";)$/s', $s );
	}

	/** Parse one value starting at $pos; returns rebuilt text or null on syntax error. */
	private function walk( $s, &$pos, &$count, $depth ) {
		if ( $depth > self::MAX_DEPTH || ! isset( $s[ $pos + 1 ] ) ) {
			return null;
		}
		$t = $s[ $pos ];
		if ( 'N' === $t ) {
			if ( ';' !== $s[ $pos + 1 ] ) {
				return null;
			}
			$pos += 2;
			return 'N;';
		}
		if ( ':' !== $s[ $pos + 1 ] ) {
			return null;
		}
		switch ( $t ) {
			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				$end = strpos( $s, ';', $pos );
				if ( false === $end || ! preg_match( '/^[0-9.eE+\-INFA]+$/', substr( $s, $pos + 2, $end - $pos - 2 ) ) ) {
					return null;
				}
				$tok = substr( $s, $pos, $end - $pos + 1 );
				$pos = $end + 1;
				return $tok;
			case 's':
				$str = $this->read_string( $s, $pos );
				if ( null === $str || ! isset( $s[ $pos ] ) || ';' !== $s[ $pos ] ) {
					return null;
				}
				++$pos;
				$new = $this->replace( $str, $count, $depth + 1 ); // Recurses into double-serialized strings; depth is shared so nesting is bounded.
				return 's:' . strlen( $new ) . ':"' . $new . '";';
			case 'a':
				$pos += 2;
				$head = $this->read_int( $s, $pos );
				if ( null === $head || ! isset( $s[ $pos ] ) || '{' !== $s[ $pos ] ) {
					return null;
				}
				++$pos;
				return $this->members( $s, $pos, $count, $depth, $head, 'a:' . $head . ':{' );
			case 'O':
				$cls = $this->read_string( $s, $pos );
				if ( null === $cls || ! preg_match( '/^[A-Za-z0-9_\\\\\x80-\xff]+$/', $cls ) || ':' !== ( $s[ $pos ] ?? '' ) ) {
					return null;
				}
				++$pos;
				$n = $this->read_int( $s, $pos );
				if ( null === $n || '{' !== ( $s[ $pos ] ?? '' ) ) {
					return null;
				}
				++$pos;
				return $this->members( $s, $pos, $count, $depth, $n, 'O:' . strlen( $cls ) . ':"' . $cls . '":' . $n . ':{' );
			case 'C': // Custom serializer: opaque payload, copied verbatim.
				$start = $pos;
				$cls   = $this->read_string( $s, $pos );
				if ( null === $cls || ':' !== ( $s[ $pos ] ?? '' ) ) {
					return null;
				}
				++$pos;
				$len = $this->read_int( $s, $pos );
				if ( null === $len || '{' !== ( $s[ $pos ] ?? '' ) || '}' !== ( $s[ $pos + 1 + $len ] ?? '' ) ) {
					return null;
				}
				$pos += $len + 2;
				return substr( $s, $start, $pos - $start );
			case 'E':
				$start = $pos;
				if ( null === $this->read_string( $s, $pos ) || ';' !== ( $s[ $pos ] ?? '' ) ) {
					return null;
				}
				++$pos;
				return substr( $s, $start, $pos - $start );
		}
		return null;
	}

	private function members( $s, &$pos, &$count, $depth, $n, $out ) {
		for ( $i = 0; $i < 2 * $n; $i++ ) {
			$v = $this->walk( $s, $pos, $count, $depth + 1 );
			if ( null === $v ) {
				return null;
			}
			$out .= $v;
		}
		if ( '}' !== ( $s[ $pos ] ?? '' ) ) {
			return null;
		}
		++$pos;
		return $out . '}';
	}

	/** Reads "<digits>:" starting at $pos; leaves $pos after the colon. */
	private function read_int( $s, &$pos ) {
		$p   = $pos;
		$len = strspn( $s, '0123456789', $p );
		if ( 0 === $len || $len > 10 ) {
			return null;
		}
		$n   = (int) substr( $s, $p, $len );
		$pos = $p + $len;
		if ( ':' !== ( $s[ $pos ] ?? '' ) ) {
			return null;
		}
		++$pos;
		return $n;
	}

	/** At X:<len>:"<bytes>" ; leaves $pos right after the closing quote. */
	private function read_string( $s, &$pos ) {
		$pos += 2;
		$len  = $this->read_int( $s, $pos );
		if ( null === $len || '"' !== ( $s[ $pos ] ?? '' ) || '"' !== ( $s[ $pos + 1 + $len ] ?? '' ) ) {
			return null;
		}
		$str  = substr( $s, $pos + 1, $len );
		$pos += $len + 2;
		return $str;
	}

	/**
	 * Replacement pairs for moving between two sites (URL, scheme variants, JSON-escaped, URL-encoded, paths).
	 *
	 * @param array $src info() of source: home, siteurl, abspath, content_dir.
	 * @param array $dst info() of destination.
	 */
	public static function pairs_for( array $src, array $dst ) {
		$pairs = array();
		foreach ( array( 'home', 'siteurl' ) as $k ) {
			if ( empty( $src[ $k ] ) || empty( $dst[ $k ] ) ) {
				continue;
			}
			$from = preg_replace( '#^https?:#', '', rtrim( $src[ $k ], '/' ) ); // "//host/path".
			$to   = rtrim( $dst[ $k ], '/' );
			$to_r = preg_replace( '#^https?:#', '', $to );
			foreach ( array( 'http:', 'https:' ) as $scheme ) {
				$pairs[] = array( $scheme . $from, $to );
				$pairs[] = array( str_replace( '/', '\\/', $scheme . $from ), str_replace( '/', '\\/', $to ) );
				$pairs[] = array( rawurlencode( $scheme . $from ), rawurlencode( $to ) );
			}
			$pairs[] = array( $from, $to_r );
			$pairs[] = array( str_replace( '/', '\\/', $from ), str_replace( '/', '\\/', $to_r ) );
		}
		foreach ( array( 'abspath', 'content_dir' ) as $k ) {
			if ( ! empty( $src[ $k ] ) && ! empty( $dst[ $k ] ) && strlen( rtrim( $src[ $k ], '/' ) ) > 1 ) {
				$pairs[] = array( rtrim( $src[ $k ], '/' ), rtrim( $dst[ $k ], '/' ) );
			}
		}
		return $pairs;
	}
}
