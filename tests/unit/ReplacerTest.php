<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
use PHPUnit\Framework\TestCase;
use SiteCourier\Replacer;

class Obj { public $url = 'http://old.test/x'; public $n = array( 'http://old.test' ); }

class ReplacerTest extends TestCase {
	private function r() { return new Replacer( array( array( 'http://old.test', 'https://new.example' ), array( '//old.test', '//new.example' ) ) ); }

	public function test_plain_string() {
		$c = 0;
		$this->assertSame( 'see https://new.example/a and //new.example/b', $this->r()->replace( 'see http://old.test/a and //old.test/b', $c ) );
		$this->assertSame( 2, $c );
	}

	public function test_boundary_does_not_touch_other_domains() {
		$s = 'http://old.test.au http://old.testing //old.test-x';
		$this->assertSame( $s, $this->r()->replace( $s ) );
	}

	public function test_serialized_array_lengths_fixed() {
		$in  = serialize( array( 'home' => 'http://old.test', 'list' => array( 'a' => 'http://old.test/p', 5 => 1.5, 'b' => true, 'n' => null ) ) );
		$out = $this->r()->replace( $in );
		$this->assertSame( array( 'home' => 'https://new.example', 'list' => array( 'a' => 'https://new.example/p', 5 => 1.5, 'b' => true, 'n' => null ) ), unserialize( $out ) );
	}

	public function test_object_preserved_without_instantiation() {
		$in  = serialize( new Obj() );
		$out = $this->r()->replace( $in );
		$this->assertStringContainsString( 'O:3:"Obj":2:', $out );
		$o = unserialize( $out );
		$this->assertSame( 'https://new.example/x', $o->url );
		$this->assertSame( array( 'https://new.example' ), $o->n );
	}

	public function test_unknown_class_bytes_preserved() {
		$in  = 'O:12:"Missing\\Klas":1:{s:1:"u";s:15:"http://old.test";}';
		$out = $this->r()->replace( $in );
		$this->assertSame( 'O:12:"Missing\\Klas":1:{s:1:"u";s:19:"https://new.example";}', $out );
	}

	public function test_double_serialized() {
		$in  = serialize( array( 'inner' => serialize( array( 'u' => 'http://old.test/z' ) ) ) );
		$out = unserialize( $this->r()->replace( $in ) );
		$this->assertSame( array( 'u' => 'https://new.example/z' ), unserialize( $out['inner'] ) );
	}

	public function test_multibyte_lengths() {
		$in  = serialize( array( 'ü' => 'Grüße http://old.test 日本' ) );
		$out = unserialize( $this->r()->replace( $in ) );
		$this->assertSame( array( 'ü' => 'Grüße https://new.example 日本' ), $out );
	}

	public function test_broken_serialized_left_alone() {
		$r  = $this->r();
		$in = 'a:1:{s:3:"url";s:99:"http://old.test";}';
		$this->assertSame( $in, $r->replace( $in ) );
		$this->assertSame( 1, $r->skipped );
	}

	public function test_scalars_and_custom_and_refs() {
		foreach ( array( 'i:5;', 'b:0;', 'd:0.1;', 'N;', 'd:-INF;' ) as $s ) {
			$this->assertSame( $s, $this->r()->replace( $s ) );
		}
		$in = serialize( array( 'x' => new ArrayObject( array( 1 ) ), 'u' => 'http://old.test' ) );
		$this->assertSame( 'https://new.example', unserialize( $this->r()->replace( $in ) )['u'] );
		$o = new stdClass(); $o->a = 'http://old.test'; $o->b = $o;
		$out = unserialize( $this->r()->replace( serialize( $o ) ) );
		$this->assertSame( 'https://new.example', $out->a );
	}

	public function test_json_and_urlencoded_pairs() {
		$pairs = Replacer::pairs_for( array( 'home' => 'http://old.test', 'siteurl' => 'http://old.test' ), array( 'home' => 'https://new.example/sub', 'siteurl' => 'https://new.example/sub' ) );
		$r     = new Replacer( $pairs );
		$json  = json_encode( array( 'u' => 'http://old.test/a', 'p' => '//old.test/b' ) );
		$this->assertSame( array( 'u' => 'https://new.example/sub/a', 'p' => '//new.example/sub/b' ), json_decode( $r->replace( $json ), true ) );
		$this->assertSame( 'x=' . rawurlencode( 'https://new.example/sub' ) . '%2Fp', $r->replace( 'x=' . rawurlencode( 'http://old.test' ) . '%2Fp' ) );
		$this->assertSame( 'https://new.example/sub', $r->replace( 'https://old.test' ) );
	}

	public function test_no_rereplacement_chain() {
		$r = new Replacer( array( array( 'a.test', 'b.test' ), array( 'b.test', 'c.test' ) ) );
		$this->assertSame( 'b.test c.test', $r->replace( 'a.test b.test' ) );
	}

	public function test_non_strings_untouched() {
		$this->assertSame( 5, $this->r()->replace( 5 ) );
		$this->assertNull( $this->r()->replace( null ) );
	}

	public function test_plain_text_that_resembles_scalar_is_replaced() {
		$this->assertSame( 'i: see https://new.example;', $this->r()->replace( 'i: see http://old.test;' ) );
	}

	public function test_deeply_nested_serialized_strings_are_bounded() {
		$v = 'http://old.test';
		for ( $i = 0; $i < 3000; $i++ ) {
			$v = 's:' . strlen( $v ) . ':"' . $v . '";';
		}
		$r = $this->r();
		$this->assertSame( $v, $r->replace( $v ) ); // Too deep: left unchanged, never crashes.
		$this->assertGreaterThan( 0, $r->skipped );
	}

	public function test_deeply_nested_arrays_are_bounded() {
		$v = 'http://old.test';
		for ( $i = 0; $i < 3000; $i++ ) {
			$v = array( $v );
		}
		$s = serialize( $v ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- test fixture.
		$r = $this->r();
		$this->assertSame( $s, $r->replace( $s ) );
		$this->assertSame( 1, $r->skipped );
	}

	public function test_nesting_up_to_the_limit_is_replaced() {
		$old = 'http://old.test';
		$new = 'https://new.example';
		for ( $i = 0; $i < Replacer::MAX_DEPTH; $i++ ) {
			$old = array( $old );
			$new = array( $new );
		}
		$r = $this->r();
		$this->assertSame( serialize( $new ), $r->replace( serialize( $old ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- test fixtures.
		$this->assertSame( 0, $r->skipped );
	}
}
