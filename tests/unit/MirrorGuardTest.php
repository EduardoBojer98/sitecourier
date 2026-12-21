<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
use PHPUnit\Framework\TestCase;
use SiteCourier\Jobs;

/** M-3 (0.3.4): mirror deletions only run on a complete, plausible source list. */
class MirrorGuardTest extends TestCase {
	public function test_incomplete_source_list_refuses_deletes() {
		$this->assertNotSame( '', Jobs::mirror_refusal( true, 500, 510, 10 ) );
	}

	public function test_empty_source_list_refuses_deletes() {
		$this->assertNotSame( '', Jobs::mirror_refusal( false, 0, 3, 3 ) );
	}

	public function test_deleting_most_of_a_root_refuses() {
		$this->assertNotSame( '', Jobs::mirror_refusal( false, 400, 1000, 600 ) );
	}

	public function test_normal_mirror_is_allowed() {
		$this->assertSame( '', Jobs::mirror_refusal( false, 1000, 1010, 10 ) );
		$this->assertSame( '', Jobs::mirror_refusal( false, 10, 60, 50 ) ); // Small roots: up to 100 deletions are fine.
		$this->assertSame( '', Jobs::mirror_refusal( false, 0, 0, 0 ) );
	}
}
