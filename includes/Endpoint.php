<?php
namespace SiteCourier;

defined( 'ABSPATH' ) || exit;

/** One side of a transfer: this site (direct calls) or a connected site (signed HTTP). Same operations. */
class Endpoint {
	/** @var array|null */
	public $env;

	public static function local() {
		return new self();
	}

	public static function remote( array $env ) {
		$e      = new self();
		$e->env = $env;
		return $e;
	}

	public function is_local() {
		return null === $this->env;
	}

	public function call( $op, array $args = array() ) {
		return $this->env ? RemoteClient::call( $this->env, $op, $args ) : Ops::run( $op, $args );
	}

	/** The same operation with several argument sets; a remote peer gets them as parallel requests. */
	public function many( $op, array $list ) {
		if ( $this->env ) {
			return RemoteClient::call_many( $this->env, $op, $list );
		}
		$out = array();
		foreach ( $list as $args ) {
			$out[] = Ops::run( $op, $args );
		}
		return $out;
	}
}
