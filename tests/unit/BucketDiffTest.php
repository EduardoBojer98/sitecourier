<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
use PHPUnit\Framework\TestCase;
use SiteCourier\Jobs;

/** R-3: the file diff runs bucket by bucket on disk and must give the same answer as a whole-list diff. */
class BucketDiffTest extends TestCase {
	private $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/sc-bucket-' . getmypid();
		wp_mkdir_p( $this->dir );
	}

	protected function tearDown(): void {
		foreach ( (array) glob( $this->dir . '/*' ) as $f ) {
			unlink( $f );
		}
		rmdir( $this->dir );
	}

	private function write( $name, array $rows ) {
		$s = '';
		foreach ( $rows as $r ) {
			$s .= json_encode( $r ) . "\n";
		}
		file_put_contents( "$this->dir/$name", $s );
		return "$this->dir/$name";
	}

	/** Split both lists into $n buckets, diff each pair, and merge the results. */
	private function bucket_diff( $src, $dst, $n ) {
		Jobs::split_manifest( $src, "$this->dir/s", $n );
		Jobs::split_manifest( $dst, "$this->dir/d", $n );
		$send = array();
		$gone = array();
		$sn   = 0;
		$dn   = 0;
		for ( $i = 0; $i < $n; $i++ ) {
			list( $a, $b, $c, $e ) = Jobs::diff_bucket( "$this->dir/s.$i", "$this->dir/d.$i" );
			$send                  = array_merge( $send, array_column( $a, 0 ) );
			$gone                  = array_merge( $gone, $b );
			$sn                   += $c;
			$dn                   += $e;
		}
		sort( $send );
		sort( $gone );
		return array( $send, $gone, $sn, $dn );
	}

	public function test_bucketed_diff_matches_the_whole_list_diff() {
		$src = array();
		$dst = array();
		for ( $i = 0; $i < 3000; $i++ ) {
			$p = "dir" . ( $i % 37 ) . "/f$i.jpg";
			if ( $i % 10 !== 0 ) {
				$src[] = array( $p, 100 + $i, 1700000000 + $i );
			}
			if ( $i % 7 !== 0 ) {
				$dst[] = array( $p, 100 + $i + ( 0 === $i % 11 ? 1 : 0 ), 1700000000 + $i + ( 0 === $i % 13 ? 5 : 0 ) );
			}
		}
		$src[] = array( '123', 5, 5 ); // Numeric path: PHP array keys must not turn it into an int.
		$s     = $this->write( 'src.jsonl', $src );
		$d     = $this->write( 'dst.jsonl', $dst );

		$want = $this->bucket_diff( $s, $d, 1 ); // One bucket is the old whole-list diff.
		foreach ( array( 2, 7, 64 ) as $n ) {
			$this->assertSame( $want, $this->bucket_diff( $s, $d, $n ), "$n buckets" );
		}
		$this->assertContains( '123', $want[0] );
		$this->assertContains( 'dir10/f10.jpg', $want[1] ); // On the destination only.
		$this->assertNotContains( 'dir1/f1.jpg', $want[0] ); // Same size and mtime: skipped.
		$this->assertContains( 'dir11/f11.jpg', $want[0] ); // Size differs.
		$this->assertContains( 'dir13/f13.jpg', $want[0] ); // Mtime differs.
		$this->assertSame( count( $src ), $want[2] );
		$this->assertSame( count( $dst ), $want[3] );
	}

	public function test_missing_lists_and_bad_lines_are_empty_not_errors() {
		Jobs::split_manifest( "$this->dir/nope.jsonl", "$this->dir/s", 3 );
		file_put_contents( "$this->dir/dst.jsonl", "not json\n" . json_encode( array( 'a.txt', 1, 1 ) ) );
		Jobs::split_manifest( "$this->dir/dst.jsonl", "$this->dir/d", 3 );
		$gone = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$gone = array_merge( $gone, Jobs::diff_bucket( "$this->dir/s.$i", "$this->dir/d.$i" )[1] );
		}
		$this->assertSame( array( 'a.txt' ), $gone ); // A last line without "\n" still counts.
	}
}
