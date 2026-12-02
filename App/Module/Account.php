<?php

namespace Headless\Module;

use Headless\Module\Account\Auth;
use Headless\Module\Account\Orders;
use Headless\Module\Account\Profile;
use Headless\Support\Api;
use Headless\Support\CustomerSession;

defined( 'ABSPATH' ) || exit;

/**
 * Customer login/registration/password reset and WooCommerce "My account" data for a headless frontend. Passwords are verified by WordPress only; sessions are regular WP sessions (WP_Session_Tokens), so they can be revoked like any login.
 *
 * Every route requires the frontend's Application Password (is_user_logged_in() as the API user) —
 * so only the frontend SERVER can call them, never a browser directly.
 * The customer is identified by the header  X-Customer-Token: "<user_id>:<session_token>"  (from /auth/login).
 *
 * POST /headless/v1/auth/login            { login, password, remember }          → { token, expires, customer }
 * POST /headless/v1/auth/register         { email, username?, password? }        → { token, expires, customer }
 * POST /headless/v1/auth/logout           (X-Customer-Token)                     → { ok }
 * POST /headless/v1/auth/lost-password    { login, reset_url }                   → { ok }  (always ok — no account probing)
 * POST /headless/v1/auth/reset-password   { login, key, password }               → { ok }
 * GET  /headless/v1/auth/settings                                                → { registration, generate_username, generate_password }
 *
 * GET  /headless/v1/account               (X-Customer-Token)  → customer: names, email, billing, shipping
 * POST /headless/v1/account/details       { first_name, last_name, display_name, email, password_current?, password_new? }
 * POST /headless/v1/account/address/(billing|shipping)  { first_name, … }
 * GET  /headless/v1/account/orders?page=N → { orders: [...], total, pages }
 * GET  /headless/v1/account/orders/(id)   → order details (only the customer's own)
 * GET  /headless/v1/account/downloads     → available downloads
 *
 * Вход/регистрация/сброс пароля покупателя и данные WooCommerce «Мой аккаунт» для headless-фронтенда.
 * Пароли проверяет только WordPress; сессии — обычные сессии WP (WP_Session_Tokens), поэтому их можно
 * отозвать, как любой вход.
 *
 * Каждый маршрут требует Application Password фронтенда (is_user_logged_in() как API-пользователь) —
 * поэтому вызвать их может только СЕРВЕР фронтенда, а не браузер напрямую.
 * Покупатель определяется по заголовку  X-Customer-Token: "<user_id>:<session_token>"  (из /auth/login).
 * lost-password всегда отвечает ok — чтобы нельзя было проверить, существует ли аккаунт.
 */
class Account extends Module {

	public static function id(): string {
		return 'account';
	}

	public static function requires(): array {
		return array( 'WooCommerce' );
	}

	public static function is_available(): bool {
		return function_exists( 'WC' );
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		// Store API (cart/checkout) as the logged-in customer — see store_api_customer().
		// Store API (корзина/оформление) от имени вошедшего покупателя — см. store_api_customer().
		add_filter( 'determine_current_user', array( $this, 'store_api_customer' ), 30 );
	}

	/**
	 * The Store API is called by the frontend server without a WP login, so every order used to be a guest order:
	 * "logged-in customers only" coupons, per-customer usage limits and customer pricing didn't apply,
	 * and the order had to be attached to the account afterwards.
	 * Now a Store API request carrying a valid X-Customer-Token runs as that customer: WooCommerce itself
	 * sets the order's customer (OrderController: set_customer_id( get_current_user_id() )).
	 * The cart itself stays in the Cart-Token session; no cookies or nonces are involved.
	 *
	 * Store API вызывает сервер фронтенда без входа в WP, поэтому каждый заказ был гостевым:
	 * купоны «только для вошедших», лимиты на покупателя и цены для покупателя не работали,
	 * а заказ приходилось привязывать к аккаунту потом.
	 * Теперь запрос к Store API с действующим X-Customer-Token выполняется от имени этого покупателя:
	 * WooCommerce сам ставит покупателя заказу (OrderController: set_customer_id( get_current_user_id() )).
	 * Сама корзина остаётся в сессии Cart-Token; cookie и nonce не участвуют.
	 *
	 * @param int|false $user_id User already determined by other auth methods. / Уже определённый пользователь.
	 * @return int|false
	 */
	public function store_api_customer( $user_id ) {
		static $resolving = false, $resolved = null;
		if ( $user_id || $resolving || ! isset( $_SERVER['HTTP_X_CUSTOMER_TOKEN'], $_SERVER['REQUEST_URI'] ) ) {
			return $user_id;
		}
		// Result is cached for the request: WP asks "who is the current user" many times.
		// Результат запоминаем на запрос: WP спрашивает «кто текущий пользователь» много раз.
		if ( null !== $resolved ) {
			return $resolved ? $resolved : $user_id;
		}
		// Re-entry guard: user_can() below fires capability filters, and some of them ask for the current
		// user again — which would call this filter again → infinite recursion.
		// Защита от повторного входа: user_can() ниже запускает фильтры прав, а некоторые из них снова
		// спрашивают текущего пользователя — это снова вызвало бы этот фильтр → бесконечная рекурсия.
		$resolving = true;
		$resolved  = $this->customer_from_store_request();
		$resolving = false;
		return $resolved ? $resolved : $user_id;
	}

	/**
	 * Is this request a Store API REST call? Only the PATH counts (or ?rest_route= with plain permalinks):
	 * earlier the whole URI was searched, so "/wp-json/wp/v2/users/me?x=/wc/store/" also logged the customer in
	 * on any route. determine_current_user runs before REST_REQUEST is defined, so we check the URL itself.
	 *
	 * Это запрос к Store API? Учитываем только ПУТЬ (или ?rest_route= при «простых» ссылках):
	 * раньше искали по всему URI, и "/wp-json/wp/v2/users/me?x=/wc/store/" тоже входил от имени покупателя
	 * на любом маршруте. determine_current_user срабатывает раньше, чем определён REST_REQUEST, поэтому смотрим на сам URL.
	 *
	 * @param string $uri    REQUEST_URI.
	 * @param string $prefix REST prefix (rest_get_url_prefix(), usually "wp-json").
	 */
	public static function is_store_api_uri( string $uri, string $prefix ): bool {
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( false !== strpos( $path, '/' . trim( $prefix, '/' ) . '/wc/store/' ) ) {
			return true;
		}
		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		parse_str( $query, $args );
		return isset( $args['rest_route'] ) && is_string( $args['rest_route'] ) && 0 === strpos( $args['rest_route'], '/wc/store/' );
	}

	/** Customer id for a Store API request with X-Customer-Token, or 0. / Id покупателя для запроса Store API с X-Customer-Token, или 0. */
	private function customer_from_store_request(): int {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		if ( ! self::is_store_api_uri( $uri, rest_get_url_prefix() ) ) {
			return 0;
		}
		$raw   = isset( $_SERVER['HTTP_X_CUSTOMER_TOKEN'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_CUSTOMER_TOKEN'] ) ) : '';
		$parts = CustomerSession::parse_token( $raw );
		if ( ! $parts ) {
			return 0;
		}
		$user = get_user_by( 'id', $parts[0] );
		if ( $user && \WP_Session_Tokens::get_instance( $user->ID )->verify( $parts[1] ) && CustomerSession::is_storefront_user( $user ) ) {
			return $user->ID;
		}
		return 0;
	}

	/**
	 * Routes. The module only wires them up: handlers live in Account\Auth / Profile / Orders.
	 * "args" — the REST schema of each route: core validates types and required fields and returns a 400
	 * with the list of bad fields before our code runs; sanitize_callback cleans the values.
	 * permission_callback: guests' routes — only the frontend server; "my account" routes — also a valid customer session.
	 *
	 * Маршруты. Модуль только связывает их: обработчики — в Account\Auth / Profile / Orders.
	 * "args" — REST-схема маршрута: ядро проверяет типы и обязательные поля и отвечает 400 со списком
	 * неверных полей ещё до нашего кода; sanitize_callback очищает значения.
	 * permission_callback: гостевые маршруты — только сервер фронтенда; «мой аккаунт» — ещё и действующая сессия покупателя.
	 */
	public function routes(): void {
		$auth    = new Auth();
		$profile = new Profile();
		$orders  = new Orders();
		$guest   = Api::frontend_only();
		$member  = CustomerSession::permission();

		$text     = array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
		);
		$required = array( 'required' => true ) + $text;
		$secret   = array(
			'type'     => 'string',
			'required' => true,
		); // passwords are not sanitized — any character is valid / пароли не чистим — допустим любой символ
		// IP may be empty (unknown) — validated in Auth::client_ip(). / IP может быть пустым — проверяется в Auth::client_ip().
		$ip = array( 'type' => 'string' );

		$routes = array(
			array( '/auth/settings', 'GET', array( $auth, 'auth_settings' ), $guest, array() ),
			array(
				'/auth/login',
				'POST',
				array( $auth, 'login' ),
				$guest,
				array(
					'login'    => $required,
					'password' => $secret,
					'remember' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'ip'       => $ip,
				),
			),
			array(
				'/auth/register',
				'POST',
				array( $auth, 'register_customer' ),
				$guest,
				array(
					'email'    => array(
						'type'     => 'string',
						'format'   => 'email',
						'required' => true,
					),
					'username' => $text,
					'password' => array( 'type' => 'string' ),
				),
			),
			array( '/auth/logout', 'POST', array( $auth, 'logout' ), $guest, array() ),
			array( '/auth/lost-password', 'POST', array( $auth, 'lost_password' ), $guest, array( 'login' => $required ) ),
			array(
				'/auth/reset-password',
				'POST',
				array( $auth, 'reset_password' ),
				$guest,
				array(
					'login'    => $required,
					'key'      => $required,
					'password' => $secret,
				),
			),
			array( '/account', 'GET', array( $profile, 'get' ), $member, array() ),
			array(
				'/account/details',
				'POST',
				array( $profile, 'save_details' ),
				$member,
				array(
					'first_name'       => $required,
					'last_name'        => $required,
					'display_name'     => $required,
					'email'            => array(
						'type'     => 'string',
						'format'   => 'email',
						'required' => true,
					),
					'password_current' => array( 'type' => 'string' ),
					'password_new'     => array( 'type' => 'string' ),
				),
			),
			array( '/account/address/(?P<type>billing|shipping)', 'POST', array( $profile, 'save_address' ), $member, array() ),
			array(
				'/account/orders',
				'GET',
				array( $orders, 'orders' ),
				$member,
				array(
					'page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
				),
			),
			array( '/account/orders/(?P<id>\d+)', 'GET', array( $orders, 'order' ), $member, array() ),
			array( '/account/downloads', 'GET', array( $orders, 'downloads' ), $member, array() ),
		);

		foreach ( $routes as list( $path, $method, $callback, $permission, $args ) ) {
			register_rest_route(
				Api::NS,
				$path,
				array(
					'methods'             => $method,
					'callback'            => $callback,
					'permission_callback' => $permission,
					'args'                => $args,
				)
			);
		}
	}
}
