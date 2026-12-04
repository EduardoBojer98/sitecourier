<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
use PHPUnit\Framework\TestCase;
use SiteCourier\Security;

class SecurityTest extends TestCase {
	private static $root;

	public static function setUpBeforeClass(): void {
		self::$root = sys_get_temp_dir() . '/sf-unit-root-' . getmypid();
		@mkdir( self::$root . '/uploads/2024', 0777, true );
		file_put_contents( self::$root . '/uploads/2024/a.jpg', 'x' );
		@symlink( '/etc', self::$root . '/uploads/link' );
	}

	public function test_safe_path_accepts_normal_paths() {
		$this->assertSame( realpath( self::$root ) . '/uploads/2024/a.jpg', Security::safe_path( self::$root, 'uploads/2024/a.jpg' ) );
		$this->assertSame( realpath( self::$root ) . '/uploads/new/dir/b.png', Security::safe_path( self::$root, 'uploads/new/dir/b.png' ) );
	}

	/** @dataProvider bad_paths */
	public function test_safe_path_rejects( $p ) {
		$this->assertFalse( Security::safe_path( self::$root, $p ) );
	}

	public function bad_paths() {
		return array(
			array( '../etc/passwd' ), array( 'uploads/../../x' ), array( '/etc/passwd' ), array( 'uploads/./a' ),
			array( "uploads/a\0.php" ), array( 'uploads\\..\\x' ), array( 'C:/x' ), array( 'uploads//a' ), array( '' ),
			array( 'wp-config.php' ), array( 'sub/WP-CONFIG.PHP' ), array( '.user.ini' ), array( 'uploads/link/passwd' ),
			array( 'uploads/link' ), array( str_repeat( 'a/', 600 ) . 'b' ), array( "uploads/a\nb" ),
		);
	}

	public function test_encrypt_roundtrip_and_tamper() {
		$c = Security::encrypt( 'secret-value' );
		$this->assertSame( 'secret-value', Security::decrypt( $c ) );
		$raw       = base64_decode( $c );
		$raw[20]   = chr( ord( $raw[20] ) ^ 1 );
		$this->assertNull( Security::decrypt( base64_encode( $raw ) ) );
		$this->assertNull( Security::decrypt( 'garbage' ) );
	}

	public function test_signature_binds_all_fields() {
		$base = Security::signature( 's', 'post', '/r', 1, 'n', 'b' );
		$this->assertSame( $base, Security::signature( 's', 'POST', '/r', 1, 'n', 'b' ) );
		foreach ( array( array( 't', 'post', '/r', 1, 'n', 'b' ), array( 's', 'get', '/r', 1, 'n', 'b' ), array( 's', 'post', '/x', 1, 'n', 'b' ), array( 's', 'post', '/r', 2, 'n', 'b' ), array( 's', 'post', '/r', 1, 'm', 'b' ), array( 's', 'post', '/r', 1, 'n', 'c' ) ) as $a ) {
			$this->assertNotSame( $base, Security::signature( ...$a ) );
		}
	}

	public function test_peer_url() {
		$this->assertSame( 'https://example.com/wp', Security::peer_url( 'https://Example.com/wp/' ) );
		foreach ( array( 'http://example.com', 'ftp://x.com', 'https://u:p@x.com', 'https://x.com/?a=1', 'https://169.254.169.254', 'example.com', 'https://x.com/../a', 'file:///etc/passwd' ) as $u ) {
			$this->assertTrue( is_wp_error( Security::peer_url( $u ) ), $u );
		}
	}

	public function test_identifiers() {
		$this->assertTrue( Security::is_identifier( 'wp_posts' ) );
		foreach ( array( 'a`b', 'a b', 'a;drop', '', str_repeat( 'a', 65 ), 'é' ) as $bad ) {
			$this->assertFalse( Security::is_identifier( $bad ), $bad );
		}
		$this->assertTrue( Security::is_job_key( 'ab12cd' ) );
		$this->assertFalse( Security::is_job_key( 'AB12cd' ) );
	}

	public function test_token_entropy_and_alphabet() {
		$t = Security::token( 32 );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', $t );
		$this->assertNotSame( $t, Security::token( 32 ) );
	}

	public function test_trailing_newline_rejected() {
		$this->assertFalse( Security::is_job_key( "ab12cd\n" ) );
		$this->assertFalse( Security::is_identifier( "wp_posts\n" ) );
	}

	public function test_public_ips_rejects_private_reserved_and_metadata() {
		foreach ( array( '[::1]', '::ffff:a9fe:a9fe', 'fd00::1', 'fe80::1', '10.0.0.1', '127.0.0.1', '169.254.169.254', '100.64.0.1', '100.100.100.200', '0.0.0.0' ) as $bad ) {
			$this->assertNull( Security::public_ips( $bad ), $bad );
		}
		$this->assertSame( array( '8.8.8.8' ), Security::public_ips( '8.8.8.8' ) );
		$this->assertSame( array( '2001:4860:4860::8888' ), Security::public_ips( '[2001:4860:4860::8888]' ) );
	}
}
