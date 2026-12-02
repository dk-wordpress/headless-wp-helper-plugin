<?php

namespace Headless\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Closes the REST API to guests. Works with Application Passwords (the frontend server)
 * and cookie + nonce (wp-admin). Prefixes from the settings stay public — by default
 * /wc/store (WooCommerce Store API: the browser cart needs it).
 *
 * Filter: headless_rest_public_prefixes (array).
 *
 * Закрывает REST API от гостей. Работает с Application Passwords (сервер фронтенда)
 * и cookie + nonce (wp-admin). Префиксы из настроек остаются публичными — по умолчанию
 * /wc/store (WooCommerce Store API: он нужен корзине в браузере).
 *
 * Фильтр: headless_rest_public_prefixes (array).
 */
class RestAuth extends Module {

	public static function id(): string {
		return 'restAuth';
	}

	public function register(): void {
		// Priority 99 (default is 10): runs after core and other auth plugins (Application Passwords,
		// cookie nonce check) have already set $result, so we only decide for real guests.
		// Приоритет 99 (по умолчанию 10): срабатываем после ядра и других плагинов авторизации
		// (Application Passwords, проверка nonce в cookie), которые уже выставили $result, — решаем только за гостей.
		add_filter( 'rest_authentication_errors', array( $this, 'require_auth' ), 99 );
	}

	/**
	 * @param \WP_Error|true|null $result
	 * @return \WP_Error|true|null
	 */
	public function require_auth( $result ) {
		// Another auth handler already decided (success or error) — respect it.
		// Другой обработчик авторизации уже решил (успех или ошибка) — уважаем его решение.
		if ( true === $result || is_wp_error( $result ) || is_user_logged_in() ) {
			return $result;
		}

		$route    = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? '/' . ltrim( (string) $GLOBALS['wp']->query_vars['rest_route'], '/' ) : '';
		$prefixes = apply_filters( 'headless_rest_public_prefixes', (array) $this->settings()->get( 'restPublicPrefixes' ) );

		foreach ( $prefixes as $prefix ) {
			// Whole path segments only: "/wc/store" opens "/wc/store" and "/wc/store/…", but not "/wc/storefoo".
			// Только целые сегменты пути: "/wc/store" открывает "/wc/store" и "/wc/store/…", но не "/wc/storefoo".
			$prefix = rtrim( (string) $prefix, '/' );
			if ( '' !== $route && '' !== $prefix && ( $route === $prefix || 0 === strpos( $route, $prefix . '/' ) ) ) {
				return $result;
			}
		}

		return new \WP_Error( 'rest_not_logged_in', __( 'Authentication required.', 'dk-headless' ), array( 'status' => 401 ) );
	}
}
