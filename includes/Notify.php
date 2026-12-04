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
		$subject = sprintf( '[%s] SiteCourier job #%d %s', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $j['id'], $ok ? 'completed' : 'failed' );
		$body    = sprintf( "Job #%d (%s) %s.\n\n%s\n\nDetails: %s\n", $j['id'], $j['type'], $ok ? 'completed' : 'failed', $ok ? '' : 'Error: ' . $j['error'], admin_url( 'admin.php?page=sitecourier#/jobs/' . $j['id'] ) );
		wp_mail( $to, $subject, $body );
	}
}
