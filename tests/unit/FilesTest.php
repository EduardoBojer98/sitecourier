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
}
