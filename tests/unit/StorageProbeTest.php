<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
use PHPUnit\Framework\TestCase;
use SiteCourier\Storage;

/** Storage::public_check(): fails closed, only an explicit 401/403/404/410 without following redirects is "denied". */
class StorageProbeTest extends TestCase {
	const URL = 'http://unit.test/wp-content/uploads/sitecourier-storage-UNITTESTUNITTEST';

	protected function setUp(): void {
		$GLOBALS['sf_transients'] = $GLOBALS['sf_ttl'] = $GLOBALS['sf_http'] = $GLOBALS['sf_requests'] = $GLOBALS['sf_filters'] = array();
		$GLOBALS['sf_options']['sitecourier_storage'] = 'sitecourier-storage-UNITTESTUNITTEST';
		$this->reset_dir();
		foreach ( (array) glob( Storage::dir() . '/probe-*.txt' ) as $f ) {
			unlink( $f ); // Left behind by a failed earlier run.
		}
	}

	/** Storage::$dir is cached per request; tests that change the storage location clear it. */
	private function reset_dir() {
		$p = new ReflectionProperty( Storage::class, 'dir' );
		if ( PHP_VERSION_ID < 80100 ) {
			$p->setAccessible( true );
		}
		$p->setValue( null, null );
	}

	private function queue( ...$items ) {
		$GLOBALS['sf_http'] = $items;
	}

	private function probe_files() {
		return (array) glob( Storage::dir() . '/probe-*.txt' );
	}

	public function test_explicit_refusals_are_denied_without_following_redirects() {
		foreach ( array( 401, 403, 404, 410 ) as $code ) {
			$this->setUp();
			$this->queue( array( $code ) );
			$this->assertSame( 'denied', Storage::public_check( true ), "HTTP $code" );
			$this->assertSame( "HTTP $code", Storage::public_check_reason() );
			$this->assertSame( 0, $GLOBALS['sf_requests'][0]['args']['redirection'] );
			$this->assertTrue( $GLOBALS['sf_requests'][0]['probe_exists'], 'probe file must exist while requested' );
			$this->assertSame( array(), $this->probe_files(), 'probe file deleted' );
			$this->assertSame( 12 * HOUR_IN_SECONDS, $GLOBALS['sf_ttl'][ Storage::PUBLIC_CHECK ] );
		}
	}

	public function test_token_in_a_2xx_body_is_public() {
		$this->queue( array( 200, array(), true ) );
		$this->assertSame( 'public', Storage::public_check( true ) );
		$this->assertSame( 5 * MINUTE_IN_SECONDS, $GLOBALS['sf_ttl'][ Storage::PUBLIC_CHECK ] );
	}

	public function test_everything_else_is_unknown() {
		$cases = array(
			'200 without token' => array( array( 200 ), '200' ),
			'500'               => array( array( 500 ), 'HTTP 500' ),
			'503'               => array( array( 503 ), 'HTTP 503' ),
			'1xx'               => array( array( 102 ), 'HTTP 102' ),
			'418'               => array( array( 418 ), 'HTTP 418' ),
			'transport error'   => array( new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ), 'timed out' ),
			'3xx no Location'   => array( array( 302 ), 'redirect' ),
		);
		foreach ( $cases as $name => $c ) {
			$this->setUp();
			$this->queue( $c[0] );
			$this->assertSame( 'unknown', Storage::public_check( true ), $name );
			$this->assertStringContainsString( $c[1], Storage::public_check_reason(), $name );
			$this->assertSame( 5 * MINUTE_IN_SECONDS, $GLOBALS['sf_ttl'][ Storage::PUBLIC_CHECK ], $name );
			$this->assertSame( array(), $this->probe_files(), "$name: probe deleted" );
		}
	}

	public function test_redirect_to_the_same_file_is_retested() {
		$loc = static function ( $l ) {
			return array( 301, array( 'location' => $l ) );
		};
		// http -> https and www: same path, new host.
		$this->queue( $loc( 'https://www.unit.test/wp-content/uploads/sitecourier-storage-UNITTESTUNITTEST/' ), array( 403 ) );
		$GLOBALS['sf_http'][0] = function ( $url ) use ( $loc ) {
			return $loc( preg_replace( '#^http://#', 'https://www.', $url ) );
		};
		$this->assertSame( 'denied', Storage::public_check( true ) );
		$this->assertCount( 2, $GLOBALS['sf_requests'] );
		$this->assertStringStartsWith( 'https://www.unit.test/', $GLOBALS['sf_requests'][1]['url'] );
		$this->assertSame( 0, $GLOBALS['sf_requests'][1]['args']['redirection'] );

		$this->setUp();
		$this->queue( $loc( '//unit.test' . '/wp-content/uploads/sitecourier-storage-UNITTESTUNITTEST/x' ), array( 200, array(), true ) );
		$GLOBALS['sf_http'][0] = function ( $url ) use ( $loc ) {
			return $loc( '//unit.test' . wp_parse_url( $url, PHP_URL_PATH ) );
		};
		$this->assertSame( 'public', Storage::public_check( true ) );

		$this->setUp();
		$this->queue(
			function ( $url ) use ( $loc ) {
				return $loc( basename( $url ) ); // Relative Location, same directory and file.
			},
			array( 404 )
		);
		$this->assertSame( 'denied', Storage::public_check( true ) );
		$this->assertSame( $GLOBALS['sf_requests'][0]['url'], $GLOBALS['sf_requests'][1]['url'] );
	}

	public function test_redirect_to_another_page_is_unknown() {
		foreach ( array( 'http://unit.test/wp-login.php?redirect_to=x', '/', 'https://cdn.example/other.txt', 'https://evil.example/wp-content/uploads/sitecourier-storage-UNITTESTUNITTEST/', '/wp-content/uploads/sitecourier-storage-UNITTESTUNITTEST/other.txt', 'ftp://unit.test/a' ) as $l ) {
			$this->setUp();
			$this->queue( array( 302, array( 'location' => $l ) ), array( 403 ) );
			$this->assertSame( 'unknown', Storage::public_check( true ), $l );
			$this->assertCount( 1, $GLOBALS['sf_requests'], "$l is not followed" );
			$this->assertStringContainsString( 'another page', Storage::public_check_reason() );
		}
	}

	public function test_redirect_loop_stops_after_three_hops() {
		$same = static function ( $url ) {
			return array( 302, array( 'location' => $url ) );
		};
		$this->queue( $same, $same, $same, $same, $same, array( 403 ) );
		$this->assertSame( 'unknown', Storage::public_check( true ) );
		$this->assertCount( 4, $GLOBALS['sf_requests'], 'first request + 3 hops' );
		$this->assertStringContainsString( 'redirect', Storage::public_check_reason() );
		$this->assertSame( array(), $this->probe_files() );

		$this->setUp(); // Exactly three hops then a 403 is still a verdict.
		$this->queue( $same, $same, $same, array( 403 ) );
		$this->assertSame( 'denied', Storage::public_check( true ) );
	}

	public function test_probe_file_is_removed_when_the_request_throws() {
		$this->queue( static function () {
			throw new RuntimeException( 'boom' );
		} );
		try {
			Storage::public_check( true );
			$this->fail( 'expected exception' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( array(), $this->probe_files() );
		}
	}

	public function test_outside_and_cdn_are_not_denied() {
		$GLOBALS['sf_filters']['sitecourier_storage_base'] = '/var/not-served-unit';
		$this->reset_dir();
		$this->assertSame( 'outside', Storage::public_check( true ) );
		$this->assertSame( array(), $GLOBALS['sf_requests'] );
		$this->assertSame( 5 * MINUTE_IN_SECONDS, $GLOBALS['sf_ttl'][ Storage::PUBLIC_CHECK ] );
	}

	public function test_cache_is_used_and_tied_to_the_storage_dir() {
		$this->queue( array( 403 ), array( 403 ), array( 403 ), array( 403 ) );
		$this->assertSame( 'denied', Storage::public_check() );
		$this->assertSame( 'denied', Storage::public_check() );
		$this->assertCount( 1, $GLOBALS['sf_requests'], 'second call is served from the cache' );

		$this->assertSame( 'denied', Storage::public_check( true ) ); // Forced: asks again.
		$this->assertCount( 2, $GLOBALS['sf_requests'] );

		// New storage folder name: the cached "denied" belongs to the old folder.
		$GLOBALS['sf_options']['sitecourier_storage'] = 'sitecourier-storage-OTHERFOLDER00001';
		$this->reset_dir();
		Storage::public_check();
		$this->assertCount( 3, $GLOBALS['sf_requests'] );
		$this->assertStringContainsString( 'OTHERFOLDER00001', $GLOBALS['sf_requests'][2]['url'] );

		// New base (filter): same.
		$GLOBALS['sf_filters']['sitecourier_storage_base'] = WP_CONTENT_DIR . '/uploads/sub';
		$this->reset_dir();
		Storage::public_check();
		$this->assertCount( 4, $GLOBALS['sf_requests'] );

		// forget_public_check() drops the record.
		Storage::forget_public_check();
		$this->assertFalse( get_transient( Storage::PUBLIC_CHECK ) );
	}

	public function test_a_cached_value_from_an_older_version_is_ignored() {
		set_transient( Storage::PUBLIC_CHECK, 'denied', 12 * HOUR_IN_SECONDS );
		$this->queue( array( 500 ) );
		$this->assertSame( 'unknown', Storage::public_check() );
	}
}
