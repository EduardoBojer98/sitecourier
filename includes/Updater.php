<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/** Update notices from GitHub releases (WordPress core's `update_plugins_github.com` filter, driven by the Update URI header). */
class Updater {
	const REPO = 'EduardoBojer98/sitecourier';

	public static function register() {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'filter' ), 10, 3 );
	}

	/** Core calls this per plugin whose Update URI host is github.com; answer only for ours. */
	public static function filter( $update, $data, $file ) {
		if ( plugin_basename( SITECOURIER_FILE ) !== $file || ( defined( 'SITECOURIER_DISABLE_UPDATE_CHECK' ) && SITECOURIER_DISABLE_UPDATE_CHECK ) ) {
			return $update;
		}
		$c = get_site_transient( 'sitecourier_update_check' );
		if ( ! is_array( $c ) ) {
			$r = wp_remote_get(
				'https://api.github.com/repos/' . self::REPO . '/releases/latest',
				array(
					'timeout'    => 10,
					'user-agent' => 'SiteCourier/' . SITECOURIER_VERSION,
					'headers'    => array( 'Accept' => 'application/vnd.github+json' ),
				)
			);
			$j = ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r ) ? json_decode( wp_remote_retrieve_body( $r ), true ) : null;
			$c = array( 'release' => is_array( $j ) ? $j : null );
			set_site_transient( 'sitecourier_update_check', $c, is_array( $j ) ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
		}
		$u = is_array( $c['release'] ?? null ) ? self::parse( $c['release'], SITECOURIER_VERSION ) : false;
		return $u ? $u : $update;
	}

	/** Pure: decoded release JSON + installed version => the array WordPress expects, or false. */
	public static function parse( $rel, $current ) {
		if ( ! is_array( $rel ) || ! empty( $rel['draft'] ) || ! empty( $rel['prerelease'] ) ) {
			return false;
		}
		$v = ltrim( (string) ( $rel['tag_name'] ?? '' ), 'vV' );
		if ( ! preg_match( '/^\d+(\.\d+){1,2}$/', $v ) || ! version_compare( $v, $current, '>' ) ) {
			return false;
		}
		$pkg = 'https://github.com/' . self::REPO . '/releases/download/';
		foreach ( (array) ( $rel['assets'] ?? array() ) as $a ) {
			$url = is_array( $a ) ? (string) ( $a['browser_download_url'] ?? '' ) : '';
			if ( 'sitecourier-' . $v . '.zip' === ( $a['name'] ?? '' ) && 0 === strpos( $url, $pkg ) ) {
				return array(
					'id'      => 'https://github.com/' . self::REPO,
					'slug'    => 'sitecourier',
					'version' => $v,
					'url'     => 'https://github.com/' . self::REPO . '/releases/tag/' . rawurlencode( (string) $rel['tag_name'] ),
					'package' => $url,
				);
			}
		}
		return false;
	}
}
