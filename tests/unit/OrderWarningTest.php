<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
use PHPUnit\Framework\TestCase;
use SiteCourier\Endpoint;
use SiteCourier\Jobs;

/** Dry-run order warnings (0.5.0, ADR-016). */
class OrderWarningTest extends TestCase {
	/** Run the private check with canned peers; null = that side runs a release without the check. */
	private function check( array $tables, $total, $dst, $src = array( 'last' => null ), $direction = 'push' ) {
		$end  = static function ( $reply ) {
			$e        = new class() extends Endpoint {
				public $reply;
				public $calls = array();
				public function call( $op, array $args = array() ) {
					$this->calls[] = array( $op, $args );
					return $this->reply;
				}
			};
			$e->reply = $reply;
			return $e;
		};
		$info = static function ( $reply ) use ( $total ) {
			return array( 'features' => null === $reply ? array( 'gencols' ) : array( 'preflight' ), 'counts' => array( 'orders' => $total ) );
		};
		$this->dst = $end( $dst );
		$run       = \Closure::bind(
			static function ( ...$a ) {
				return Jobs::check_orders( ...$a );
			},
			null,
			Jobs::class
		);
		return $run( $end( $src ), $this->dst, $info( $src ), $info( $dst ), $tables, $direction );
	}

	private $dst;

	public function test_newer_orders_suggest_files_only() {
		$w = $this->check( array( 'wc_orders', 'options' ), 5, array( 'table' => 'wc_orders', 'newer' => 2 ), array( 'last' => '2026-01-01 10:00:00' ) );
		$this->assertCount( 2, $w );
		$this->assertStringContainsString( '5 WooCommerce orders', $w[0] );
		$this->assertStringContainsString( '2 destination orders are newer than the latest order on the source (2026-01-01 10:00:00 UTC)', $w[1] );
		$this->assertStringContainsString( 'files-only push', $w[1] );
		$this->assertSame( array( array( 'orders_newer', array( 'since' => '2026-01-01 10:00:00' ) ) ), $this->dst->calls );
	}

	public function test_no_newer_orders_gives_the_total_only() {
		$this->assertCount( 1, $this->check( array( 'posts' ), 5, array( 'table' => 'posts', 'newer' => 0 ), array( 'last' => '2026-01-01 10:00:00' ) ) );
	}

	public function test_source_without_orders_and_pull_wording() {
		$w = $this->check( array( 'posts' ), 1, array( 'table' => 'posts', 'newer' => 1 ), array( 'last' => null ), 'pull' );
		$this->assertStringContainsString( '1 order exists only on the destination', $w[1] );
		$this->assertStringContainsString( 'files-only pull', $w[1] );
	}

	public function test_silent_when_no_selected_table_holds_the_orders() {
		$this->assertSame( array(), $this->check( array( 'options' ), 5, array( 'table' => 'posts', 'newer' => 5 ) ) );
		$this->assertSame( array(), $this->check( array( 'posts' ), 5, array( 'table' => 'wc_orders', 'newer' => 5 ) ) );
		$this->assertSame( array(), $this->check( array( 'wc_orders' ), 5, array( 'table' => 'posts', 'newer' => 5 ) ) );
		$this->assertSame( array(), $this->check( array( 'posts', 'wc_orders' ), 0, array( 'table' => 'posts', 'newer' => 0 ) ) );
	}

	public function test_older_peer_is_named_and_not_called() {
		$w = $this->check( array( 'posts' ), 0, null );
		$this->assertCount( 1, $w );
		$this->assertStringContainsString( 'Could not check for newer orders', $w[0] );
		$this->assertSame( array(), $this->dst->calls );
		$w = $this->check( array( 'posts' ), 3, array( 'table' => 'posts', 'newer' => 3 ), null );
		$this->assertCount( 2, $w );
		$this->assertStringContainsString( 'Could not check for newer orders', $w[1] );
		$this->assertSame( array(), $this->check( array( 'options' ), 3, null ) );
	}
}
