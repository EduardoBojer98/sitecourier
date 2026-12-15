<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/** Optional e-mail notifications to an administrator-chosen address. Off unless an address is set. */
class Notify {
	public static function job( array $j ) {
		$s  = Settings::all();
		$to = $s['notify_email'];
		$ok = 'completed' === $j['status'];
		if ( ! $to || $j['dry_run'] || ( $ok && ! $s['notify_success'] ) || ( ! $ok && ! $s['notify_failure'] ) ) {
			return;
		}
		$name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$url  = admin_url( 'admin.php?page=sitecourier#/jobs/' . $j['id'] );
		if ( $ok ) {
			/* translators: 1: site name, 2: job number */
			$subject = sprintf( __( '[%1$s] SiteCourier job #%2$d completed', 'sitecourier' ), $name, $j['id'] );
			/* translators: 1: job number, 2: job type, 3: link to the job */
			$body = sprintf( __( "Job #%1\$d (%2\$s) completed.\n\nDetails: %3\$s\n", 'sitecourier' ), $j['id'], $j['type'], $url );
		} else {
			/* translators: 1: site name, 2: job number */
			$subject = sprintf( __( '[%1$s] SiteCourier job #%2$d failed', 'sitecourier' ), $name, $j['id'] );
			/* translators: 1: job number, 2: job type, 3: error message, 4: link to the job */
			$body = sprintf( __( "Job #%1\$d (%2\$s) failed.\n\nError: %3\$s\n\nDetails: %4\$s\n", 'sitecourier' ), $j['id'], $j['type'], $j['error'], $url );
		}
		wp_mail( $to, $subject, $body );
	}
}
