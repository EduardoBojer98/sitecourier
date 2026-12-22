<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
use PHPUnit\Framework\TestCase;
use SiteCourier\SyncRefs;

/** ADR-014: ID values inside meta are read and rewritten without unserialize(). */
class SyncRefsTest extends TestCase {
	private static function map() {
		return static function ( $id ) {
			return array( 12 => 512, 34 => 7, 5 => 1005 )[ $id ] ?? null;
		};
	}

	public function test_reads_supported_shapes() {
		$this->assertSame( array(), SyncRefs::ids( '' ) );
		$this->assertSame( array(), SyncRefs::ids( '0' ) );
		$this->assertSame( array( 12 ), SyncRefs::ids( '12' ) );
		$this->assertSame( array( 12, 34 ), SyncRefs::ids( '12, 34' ) );
		$this->assertSame( array( 12, 34 ), SyncRefs::ids( 'a:2:{i:0;s:2:"12";i:1;i:34;}' ) );
		$this->assertSame( array(), SyncRefs::ids( 'a:0:{}' ) );
	}

	public function test_unsupported_shapes_are_null() {
		foreach ( array( 'hello', '12abc', 'a:1:{s:3:"key";i:4;}', 'a:2:{i:0;i:1;}', 'a:1:{i:0;a:0:{}}', 'O:8:"stdClass":0:{}', '-3', 'https://x.test/?p=12' ) as $v ) {
			$this->assertNull( SyncRefs::ids( $v ), $v );
			$this->assertNull( SyncRefs::rewrite( $v, self::map() ), $v );
		}
	}

	public function test_rewrites_scalar_and_comma_list() {
		$this->assertSame( array( '512', 0 ), SyncRefs::rewrite( '12', self::map() ) );
		$this->assertSame( array( '', 1 ), SyncRefs::rewrite( '99', self::map() ) );
		$this->assertSame( array( '512,7', 1 ), SyncRefs::rewrite( '12,99,34', self::map() ) );
		$this->assertSame( array( '0', 0 ), SyncRefs::rewrite( '0', self::map() ) );
		$this->assertSame( array( '', 0 ), SyncRefs::rewrite( '', self::map() ) );
	}

	public function test_rewrites_serialized_list_with_correct_lengths() {
		list( $v, $bad ) = SyncRefs::rewrite( 'a:3:{i:0;s:2:"12";i:1;s:2:"99";i:2;i:5;}', self::map() );
		$this->assertSame( 'a:2:{i:0;s:3:"512";i:1;i:1005;}', $v );
		$this->assertSame( 1, $bad );
		$this->assertSame( array( 512, 1005 ), SyncRefs::ids( $v ) ); // Round-trips through the reader.
		$this->assertSame( array( 512, 1005 ), array_map( 'intval', unserialize( $v ) ) ); // phpcs:ignore -- test-only check that the rebuilt string is valid PHP serialization; data is a literal.
	}

	public function test_detects_objects_also_double_serialized() {
		$this->assertTrue( SyncRefs::has_object( 'O:8:"stdClass":0:{}' ) );
		$this->assertTrue( SyncRefs::has_object( 'a:1:{i:0;O:3:"Foo":0:{}}' ) );
		$this->assertTrue( SyncRefs::has_object( 's:19:"O:8:"stdClass":0:{}";' ) );
		$this->assertTrue( SyncRefs::has_object( 'C:11:"ArrayObject":21:{x:i:0;a:0:{};m:a:0:{}}' ) );
		$this->assertTrue( SyncRefs::has_object( 'a:1:{i:0;E:11:"Suit:Hearts";}' ) );
		$this->assertTrue( SyncRefs::has_object( ' O:8:"stdClass":0:{}' ) ); // maybe_unserialize() trims before unserializing.
		$this->assertTrue( SyncRefs::has_object( "\n\tO:8:\"stdClass\":0:{}" ) );
		$this->assertTrue( SyncRefs::has_object( 'O:+8:"stdClass":0:{}' ) ); // Signed length, accepted by older PHP.
		$this->assertTrue( SyncRefs::has_object( 'a:1:{i:0;O:+3:"Foo":0:{}}' ) );
		$this->assertFalse( SyncRefs::has_object( 'a:1:{s:4:"name";s:5:"Oscar";}' ) );
		$this->assertFalse( SyncRefs::has_object( 'plain text with O:5 in it' ) );
	}
}
