<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
use PHPUnit\Framework\TestCase;
use SiteCourier\Endpoint;
use SiteCourier\Jobs;

/** Dry-run replacement sample (0.5.0): serialized values are labelled, unparseable ones counted. */
class PreviewTest extends TestCase {
	public function test_serialized_values_are_labelled_and_broken_ones_counted() {
		$src  = new class() extends Endpoint {
			public function call( $op, array $args = array() ) {
				$rows = array(
					array( '1', serialize( array( 'u' => 'http://old.test' ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- test fixture.
					array( '2', 'a:1:{s:1:"u";s:99:"http://old.test";}' ),
					array( '3', 'see http://old.test' ),
					array( '4', null ),
				);
				return array( 'rows' => 'options' === $args['suffix'] ? $rows : array( array( '1', 'plain' ) ) );
			}
		};
		$cols = array( array( 'name' => 'id' ), array( 'name' => 'option_value' ) );
		$plan = array(
			'pairs'  => array( array( 'http://old.test', 'https://new.example' ) ),
			'src'    => array( 'prefix' => 'wp_' ),
			'dst'    => array( 'prefix' => 'wp_' ),
			'tables' => array(
				array( 'suffix' => 'options', 'schema' => array( 'suffix' => 'options', 'columns' => $cols ) ),
				array( 'suffix' => 'posts', 'schema' => array( 'suffix' => 'posts', 'columns' => $cols ) ),
			),
		);
		$run  = \Closure::bind(
			static function ( ...$a ) {
				return Jobs::preview( ...$a );
			},
			null,
			Jobs::class
		);
		list( $o, $p ) = $run( $src, $plan, array( 'skip_spam' => false, 'skip_revisions' => false, 'empty_tables' => array() ) );
		$this->assertSame( array( 4, 2, 2, 1 ), array( $o['rows_sampled'], $o['replacements'], $o['serialized'], $o['unparsed'] ) );
		$this->assertSame( array( true, false ), array_column( $o['examples'], 'serialized' ) );
		$this->assertSame( array( 0, 0 ), array( $p['serialized'], $p['unparsed'] ) ); // Counted per table.
	}
}
