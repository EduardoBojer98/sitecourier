<?php
use PHPUnit\Framework\TestCase;
use SiteCourier\Updater;

class UpdaterTest extends TestCase {
	private function rel( $o = array() ) {
		$base = 'https://github.com/EduardoBojer98/sitecourier/releases/download/v0.3.0/';
		return array_merge(
			array( 'tag_name' => 'v0.3.0', 'draft' => false, 'prerelease' => false, 'assets' => array( array( 'name' => 'sitecourier-0.3.0.zip', 'browser_download_url' => $base . 'sitecourier-0.3.0.zip' ) ) ),
			$o
		);
	}

	public function test_newer_release_returns_update() {
		$u = Updater::parse( $this->rel(), '0.2.0' );
		$this->assertSame( '0.3.0', $u['version'] );
		$this->assertSame( 'sitecourier', $u['slug'] );
		$this->assertSame( 'https://github.com/EduardoBojer98/sitecourier/releases/download/v0.3.0/sitecourier-0.3.0.zip', $u['package'] );
	}

	public function test_tag_without_v_prefix() {
		$this->assertSame( '0.3.0', Updater::parse( $this->rel( array( 'tag_name' => '0.3.0' ) ), '0.2.0' )['version'] );
	}

	public function test_same_or_older_is_false() {
		$this->assertFalse( Updater::parse( $this->rel(), '0.3.0' ) );
		$this->assertFalse( Updater::parse( $this->rel(), '0.4.0' ) );
	}

	public function test_prerelease_and_draft_are_false() {
		$this->assertFalse( Updater::parse( $this->rel( array( 'prerelease' => true ) ), '0.2.0' ) );
		$this->assertFalse( Updater::parse( $this->rel( array( 'draft' => true ) ), '0.2.0' ) );
	}

	public function test_foreign_asset_url_is_false() {
		foreach ( array( 'https://github.com/evil/sitecourier/releases/download/v0.3.0/sitecourier-0.3.0.zip', 'https://evil.example/sitecourier-0.3.0.zip', 'http://github.com/EduardoBojer98/sitecourier/releases/download/v0.3.0/sitecourier-0.3.0.zip' ) as $url ) {
			$this->assertFalse( Updater::parse( $this->rel( array( 'assets' => array( array( 'name' => 'sitecourier-0.3.0.zip', 'browser_download_url' => $url ) ) ) ), '0.2.0' ), $url );
		}
	}

	public function test_missing_or_misnamed_asset_is_false() {
		$this->assertFalse( Updater::parse( $this->rel( array( 'assets' => array() ) ), '0.2.0' ) );
		$a = $this->rel()['assets'][0];
		$a['name'] = 'other.zip';
		$this->assertFalse( Updater::parse( $this->rel( array( 'assets' => array( $a ) ) ), '0.2.0' ) );
		$this->assertFalse( Updater::parse( null, '0.2.0' ) );
	}
}
