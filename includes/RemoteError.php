<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/** Error from a peer. $transient = worth retrying (network, 5xx, 429). */
class RemoteError extends \RuntimeException {
	public $transient   = false;
	public $remote_code = '';

	public function __construct( $message, $transient = false, $remote_code = '' ) {
		parent::__construct( $message );
		$this->transient   = $transient;
		$this->remote_code = $remote_code;
	}
}
