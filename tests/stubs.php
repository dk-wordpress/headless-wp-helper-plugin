<?php
/**
 * Minimal stand-ins for WP core classes used by the code under unit test.
 * Минимальные заменители классов ядра WP, которые использует тестируемый код.
 *
 * @package dk-headless
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, PEAR.NamingConventions.ValidClassName, Squiz.Commenting

class WP_Post {
	public $ID          = 0;
	public $post_type   = 'post';
	public $post_name   = '';
	public $post_parent = 0;
	public $post_status = 'publish';

	public function __construct( array $props = array() ) {
		foreach ( $props as $k => $v ) {
			$this->$k = $v;
		}
	}
}

class WP_User {
	public $ID         = 0;
	public $user_login = '';
	public $user_email = '';
	public $roles      = array();

	public function __construct( array $props = array() ) {
		foreach ( $props as $k => $v ) {
			$this->$k = $v;
		}
	}
}

class WP_Error {
	public $code;
	public $message;
	public $data;

	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
}
