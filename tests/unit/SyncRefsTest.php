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

	const CONTENT = '<!-- wp:image {"id":12,"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="x.jpg" class="wp-image-12"/></figure><!-- /wp:image -->'
		. '<!-- wp:gallery {"ids":[5,"34",99],"linkTo":"none"} --><figure></figure><!-- /wp:gallery -->'
		. '<!-- wp:core/media-text {"mediaId":34,"style":{},"label":"a\u003cb"} --><div></div><!-- /wp:core/media-text -->'
		. '<!-- wp:block {"ref":5} /-->'
		. '<!-- wp:paragraph {"id":12} --><p class="wp-image-x">id 12</p><!-- /wp:paragraph -->'
		. '<!-- wp:acme/image {"id":12} /-->';

	public function test_reads_content_ids_in_document_order() {
		$this->assertSame( array( 12, 5, 34, 99, 34, 5, 12 ), SyncRefs::content_ids( self::CONTENT ) );
		$this->assertSame( array(), SyncRefs::content_ids( 'plain <p>12</p> <!-- wp:image --><img/><!-- /wp:image -->' ) );
		$this->assertSame( array( 7 ), SyncRefs::content_ids( '<img class="alignleft wp-image-7 size-full" />' ) ); // Classic editor.
	}

	public function test_rewrites_content_and_removes_unmatched() {
		list( $out, $bad ) = SyncRefs::rewrite_content( self::CONTENT, self::map() );
		$this->assertSame( 0, $bad );
		$this->assertStringContainsString( '<!-- wp:image {"id":512,"sizeSlug":"large"} -->', $out );
		$this->assertStringContainsString( 'class="wp-image-512"', $out );
		$this->assertStringContainsString( '<!-- wp:gallery {"ids":[1005,"7"],"linkTo":"none"} -->', $out ); // 99 has no match: dropped; strings stay strings.
		$this->assertStringContainsString( '<!-- wp:core/media-text {"mediaId":7,"style":{},"label":"a\u003cb"} -->', $out ); // {} stays an object, core escaping kept.
		$this->assertStringContainsString( '<!-- wp:block {"ref":1005} /-->', $out );
		$this->assertStringContainsString( '<!-- wp:paragraph {"id":12} -->', $out ); // Not an ID block: untouched.
		$this->assertStringContainsString( '<!-- wp:acme/image {"id":12} /-->', $out ); // Other namespace: untouched.

		list( $out ) = SyncRefs::rewrite_content( '<!-- wp:image {"id":99,"align":"wide"} --><img class="size-full wp-image-99"/><!-- /wp:image -->', self::map() );
		$this->assertSame( '<!-- wp:image {"align":"wide"} --><img class="size-full"/><!-- /wp:image -->', $out );
	}

	public function test_content_without_changes_is_byte_identical() {
		$raw = '<!-- wp:image {"id":12,  "url":"http://a.test/x.jpg"} --><img class="wp-image-12"/><!-- /wp:image --><!-- wp:image {"id":0} /--><!-- wp:image {bad json} /-->';
		$this->assertSame( array( $raw, 0 ), SyncRefs::rewrite_content( $raw, static function ( $id ) { return $id; } ) );
		$this->assertSame( array( 12, 12 ), SyncRefs::content_ids( $raw ) ); // Undecodable attributes are ignored, as parse_blocks() does.
	}

	public function test_unexpected_shapes_are_counted_and_removed() {
		list( $out, $bad ) = SyncRefs::rewrite_content( '<!-- wp:image {"id":"abc"} /--><!-- wp:gallery {"ids":"12,34"} /--><!-- wp:file {"id":-3} /-->', self::map() );
		$this->assertSame( 3, $bad );
		$this->assertSame( '<!-- wp:image {} /--><!-- wp:gallery {} /--><!-- wp:file {} /-->', $out );
	}

	public function test_zeroed_content_is_equal_on_both_sides() {
		$zero        = static function () {
			return 0;
		};
		$src         = str_replace( ',99]', ']', self::CONTENT ); // Every ID matched, as after a clean sync.
		list( $dst ) = SyncRefs::rewrite_content( $src, self::map() );
		$this->assertNotSame( $src, $dst );
		$this->assertSame( SyncRefs::rewrite_content( $src, $zero )[0], SyncRefs::rewrite_content( $dst, $zero )[0] );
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
