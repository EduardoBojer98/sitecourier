<?php
'cli' === PHP_SAPI || exit; // Dev/test script: never runs over HTTP.
// R-3, run on B: push uploads to A with the disk-bucketed file diff.
// Args: <mode> <bucket bytes> [job id]. The job copies two roots, uploads then themes. mode "kill": start the push and
// die when the second root's buckets are all diffed and appended, before that is saved; the saved state is mid-diff
// (first root done). mode "resume": run job <id> to the end. mode "dry": a new dry run.
// Prints "PEAK <bytes>": how much the peak memory grew from the last save before the diff to the end of the diff.
$mode   = $args[0] ?? 'dry';
$bucket = (int) ( $args[1] ?? 65536 );
add_filter(
	'sitecourier_diff_bucket_bytes',
	static function () use ( $bucket ) {
		return $bucket;
	}
);
$GLOBALS['scb_base'] = memory_get_peak_usage();
add_filter(
	'query',
	static function ( $q ) use ( $mode ) {
		if ( ! preg_match( '/^\s*UPDATE\s+`?\w*sitecourier_jobs/i', $q ) ) {
			return $q;
		}
		if ( preg_match( '/diff\\\\?":\{\\\\?"r\\\\?":(\d+),\\\\?"b\\\\?":(\w+),\\\\?"n\\\\?":(\d+),\\\\?"count\\\\?":(\d+)/', $q, $m ) ) {
			if ( 'kill' === $mode && 1 === (int) $m[1] ) {
				echo "SAVED mid-diff: root 1 done, {$m[4]} files listed to send\n";
			}
			if ( 'kill' === $mode && 2 === (int) $m[1] ) {
				echo "DIED mid-diff: root 2 diffed ({$m[3]} buckets, {$m[4]} files listed to send) but not saved\n";
				exit( 3 );
			}
		} elseif ( preg_match( '/todo\\\\?":\d/', $q ) ) {
			if ( empty( $GLOBALS['scb_done'] ) ) {
				$GLOBALS['scb_done'] = true;
				echo 'PEAK ', memory_get_peak_usage() - $GLOBALS['scb_base'], "\n";
				$todo = glob( SiteCourier\Storage::dir() . '/work/*/todo.jsonl' );
				usort(
					$todo,
					static function ( $a, $b ) {
						return filemtime( $b ) - filemtime( $a );
					}
				);
				echo 'TODO_LINES ', $todo ? count( file( $todo[0] ) ) : -1, "\n";
			}
		} elseif ( false !== strpos( $q, '`state` = ' ) ) {
			$GLOBALS['scb_base'] = memory_get_peak_usage(); // A state save from before the diff (lock-only updates do not count).
		}
		return $q;
	}
);
if ( 'resume' === $mode ) {
	WP_CLI::run_command( array( 'sitecourier', 'run', (string) (int) $args[2] ) );
} else {
	WP_CLI::run_command(
		array( 'sitecourier', 'migrate', '1' ),
		array(
			'direction' => 'push',
			'files'     => 'uploads,themes',
			'yes'       => true,
		) + ( 'dry' === $mode ? array( 'dry-run' => true ) : array() )
	);
}
if ( 'kill' === $mode ) {
	echo "FAIL  job finished; the kill hook never fired\n";
}
