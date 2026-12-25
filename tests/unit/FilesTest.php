<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
use PHPUnit\Framework\TestCase;
use SiteCourier\Files;

class FilesTest extends TestCase {
	/** Stored names keep no executable extension and decode back exactly. */
	public function test_stored_names_are_not_executable_and_round_trip() {
		$names = array( 'wp-config.php', 'plugins/x/inc/a.php5', 'themes/t/.htaccess', 'uploads/2024/a.phtml.jpg', 'a%2Ephp', 'dir.v2/100%.txt', 'uploads/Фото.jpeg', 'noext' );
		foreach ( $names as $n ) {
			$s = Files::stored( $n );
			$this->assertStringEndsWith( '.sc', $s );
			$this->assertSame( 1, substr_count( $s, '.' ), $s );
			$this->assertSame( substr_count( $n, '/' ), substr_count( $s, '/' ), $s );
			$this->assertSame( $n, Files::unstored( $s ) );
		}
		$this->assertSame( 'wp-config%2Ephp.sc', Files::stored( 'wp-config.php' ) );
		$this->assertSame( 'plugins/x/old.php', Files::unstored( 'plugins/x/old.php' ) ); // 0.3.0 tree.
	}

	/** Dry-run folder check (0.5.0): a missing folder is judged by its nearest existing parent and never created. */
	public function test_can_write_creates_nothing() {
		$base = sys_get_temp_dir() . '/sf-unit-write-' . bin2hex( random_bytes( 4 ) );
		mkdir( $base );
		$this->assertTrue( Files::can_write( $base ) );
		$this->assertTrue( Files::can_write( "$base/a/b" ) );
		touch( "$base/file" );
		$this->assertFalse( Files::can_write( "$base/file/sub" ) );
		$this->assertSame( array( 'file' ), array_values( array_diff( scandir( $base ), array( '.', '..' ) ) ) );
		chmod( $base, 0555 );
		if ( ! is_writable( $base ) ) { // Root can write anywhere.
			$this->assertFalse( Files::can_write( $base ) );
			$this->assertFalse( Files::can_write( "$base/a/b" ) );
		}
		chmod( $base, 0755 );
		unlink( "$base/file" );
		rmdir( $base );
	}
}
