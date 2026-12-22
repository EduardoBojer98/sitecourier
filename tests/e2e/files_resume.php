<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// R-2 (0.3.4), run on B: push uploads to A and die on the first job save after files were listed as sent,
// i.e. after done.jsonl grew but before the cursor was saved.
use SiteCourier\Storage;
$t0 = time();
// A 1 s slice: on a fast machine a 5 s slice sent all 20000 files in one unit, so no save came mid-transfer.
add_filter(
	'sitecourier_time_budget',
	static function () {
		return 1;
	}
);
add_filter(
	'query',
	static function ( $q ) use ( $t0 ) {
		if ( ! preg_match( '/^\s*UPDATE\s+`?\w*sitecourier_jobs/i', $q ) ) {
			return $q;
		}
		foreach ( (array) glob( Storage::dir() . '/work/*/done.jsonl' ) as $f ) {
			clearstatcache( true, $f );
			if ( filemtime( $f ) >= $t0 && filesize( $f ) > 0 ) {
				file_put_contents( WP_CONTENT_DIR . '/sc-r2-lines', (string) count( file( $f ) ) );
				echo "DIED after sending files\n";
				exit( 3 );
			}
		}
		return $q;
	}
);
WP_CLI::run_command(
	array( 'sitecourier', 'migrate', '1' ),
	array(
		'direction' => 'push',
		'files'     => 'uploads',
		'yes'       => true,
	)
);
echo "FAIL  job finished; the kill hook never fired\n";
