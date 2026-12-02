<?php

namespace Headless\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Hardening that applies regardless of which modules are on.
 * Усиление защиты, которое работает при любом наборе модулей.
 */
class Security {

	public function __construct() {
		// Application Passwords only for staff and the frontend API user — not for shoppers:
		// a customer with an app password could call the REST API as themselves.
		// Пароли приложений — только персоналу и API-пользователю фронтенда, не покупателям:
		// покупатель с таким паролем мог бы ходить в REST API от своего имени.
		add_filter( 'wp_is_application_passwords_available_for_user', array( $this, 'app_passwords' ), 10, 2 );
		// The API user may only read core routes and call headless/v1 — no writes to wp/v2 (e.g. its own email).
		// API-пользователь может только читать core-маршруты и вызывать headless/v1 — без записи в wp/v2 (например, своего email).
		add_filter( 'rest_pre_dispatch', array( $this, 'api_user_readonly' ), 10, 3 );
	}

	/**
	 * @param mixed            $result
	 * @param \WP_REST_Server  $server
	 * @param \WP_REST_Request $request
	 * @return mixed
	 */
	public function api_user_readonly( $result, $server, $request ) {
		$api_user = headless()->settings->api_user();
		if ( null !== $result || '' === $api_user || 'GET' === $request->get_method() ) {
			return $result;
		}
		if ( wp_get_current_user()->user_login !== $api_user ) {
			return $result;
		}
		$route = $request->get_route();
		if ( 0 === strpos( $route, '/headless/' ) || 0 === strpos( $route, '/wc/store' ) || 0 === strpos( $route, '/gf/' ) ) {
			return $result;
		}
		return new \WP_Error( 'headless_api_user_readonly', __( 'The frontend API user cannot modify this resource.', 'dk-headless' ), array( 'status' => 403 ) );
	}

	/**
	 * @param bool     $available
	 * @param \WP_User $user
	 */
	public function app_passwords( $available, $user ): bool {
		if ( ! $available || ! $user instanceof \WP_User ) {
			return (bool) $available;
		}
		$api_user = headless()->settings->api_user();
		if ( '' !== $api_user && $user->user_login === $api_user ) {
			return true;
		}
		return ! in_array( 'customer', (array) $user->roles, true );
	}
}
