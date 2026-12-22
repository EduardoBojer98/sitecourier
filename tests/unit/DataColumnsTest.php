<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
use PHPUnit\Framework\TestCase;
use SiteCourier\Db;

/** Generated columns are left out of inserts; the database computes them. */
class DataColumnsTest extends TestCase {
	public function test_generated_columns_are_dropped_from_names_and_rows() {
		$schema = array(
			'columns' => array(
				array( 'name' => 'id' ),
				array(
					'name'      => 'full',
					'generated' => true,
				),
				array( 'name' => 'first' ),
			),
		);
		list( $names, $rows ) = Db::data_columns( $schema, array( array( '1', 'A B', 'A' ), array( '2', null, array( 'b' => 'QQ==' ) ) ) );
		$this->assertSame( array( 'id', 'first' ), $names );
		$this->assertSame( array( array( '1', 'A' ), array( '2', array( 'b' => 'QQ==' ) ) ), $rows );
	}

	public function test_tables_without_generated_columns_are_unchanged() {
		$schema = array( 'columns' => array( array( 'name' => 'a' ), array( 'name' => 'b' ) ) );
		$rows   = array( array( 'x', 'y' ) );
		$this->assertSame( array( array( 'a', 'b' ), $rows ), Db::data_columns( $schema, $rows ) );
	}
}
