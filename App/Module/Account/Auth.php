<?php

namespace Headless\Module\Account;

use Headless\Support\CustomerSession;
use Headless\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * Account routes: login, registration, logout, password reset. Brute force is limited per IP+login and per account.
 *
 * Маршруты аккаунта: вход, регистрация, выход, сброс пароля. Перебор ограничен на IP+логин и на аккаунт.
 */
class Auth {

	/** Failed logins per IP+login before a pause. / Неудачных входов на IP+логин до паузы. */
	const IP_MAX = 5;

	/**
	 * Is this login attempt stopped? A hard per-account lock would let anyone lock a customer out by
	 * typing 10 wrong passwords for their email. So: an IP that failed for this login stops after IP_MAX;
	 * once the account has ACCOUNT_MAX failures, any IP that already failed for it stops at once,
	 * but a fresh IP (the owner) still gets in; only ACCOUNT_HARD_MAX stops everyone.
	 *
	 * Остановлена ли попытка? Жёсткая блокировка аккаунта позволяла бы любому заблокировать покупателя,
	 * введя 10 неверных паролей к его email. Поэтому: IP, ошибавшийся на этом логине, — стоп после IP_MAX;
	 * когда у аккаунта ACCOUNT_MAX неудач, любой уже ошибавшийся на нём IP — стоп сразу,
	 * а новый IP (владелец) войти может; всех останавливает только ACCOUNT_HARD_MAX.
	 *
	 * @param int $ip_fails      Failures of this IP for this login. / Неудачи этого IP на этом логине.
	 * @param int $account_fails Failures for the account from any IP. / Неудачи аккаунта с любых IP.
	 */
	public static function locked( int $ip_fails, int $account_fails ): bool {
		if ( $ip_fails >= self::IP_MAX || $account_fails >= CustomerSession::ACCOUNT_HARD_MAX ) {
			return true;
		}
		return $account_fails >= CustomerSession::ACCOUNT_MAX && $ip_fails > 0;
	}

	private function client_ip( \WP_REST_Request $request ): string {
		$ip = (string) $request->get_param( 'ip' ); // forwarded by the frontend server / передан сервером фронтенда
		if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return $ip;
		}
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $remote, FILTER_VALIDATE_IP ) ? $remote : '';
	}

	public function auth_settings() {
		return rest_ensure_response(
			array(
				'registration'      => 'yes' === get_option( 'woocommerce_enable_myaccount_registration', 'no' ),
				'generate_username' => 'yes' === get_option( 'woocommerce_registration_generate_username', 'yes' ),
				'generate_password' => 'yes' === get_option( 'woocommerce_registration_generate_password', 'yes' ),
			)
		);
	}

	public function login( \WP_REST_Request $request ) {
		$login    = trim( (string) $request->get_param( 'login' ) );
		$password = (string) $request->get_param( 'password' );
		if ( '' === $login || '' === $password ) {
			return new \WP_Error( 'headless_empty', __( 'Username and password are required.', 'dk-headless' ), array( 'status' => 400 ) );
		}

		$rate_key = 'headless_login_' . md5( strtolower( $login ) . '|' . $this->client_ip( $request ) );
		// A second counter per account, independent of the IP: a spoofed or rotated IP can't reset it.
		// Второй счётчик — на аккаунт, без IP: подменой/сменой IP его не сбросить.
		// Email or username — like the WooCommerce login form.
		// Email или имя пользователя — как в форме входа WooCommerce.
		if ( is_email( $login ) ) {
			$by_email = get_user_by( 'email', $login );
			if ( $by_email ) {
				$login = $by_email->user_login;
			}
		}
		// Key from the resolved login: email and username share one counter.
		// Ключ — по итоговому логину: email и имя пользователя делят один счётчик.
		$acct_key = CustomerSession::account_key( $login );
		if ( self::locked( RateLimiter::count( $rate_key ), RateLimiter::count( $acct_key ) ) ) {
			return new \WP_Error( 'headless_too_many', __( 'Too many failed login attempts. Please try again in 15 minutes.', 'dk-headless' ), array( 'status' => 429 ) );
		}
		$user = wp_authenticate( $login, $password ); // runs all auth filters (2FA/limit-login plugins etc.) / прогоняет все фильтры авторизации (плагины 2FA/limit-login и т.д.)
		// Staff accounts are treated exactly like a wrong password — no hint that the account exists.
		// Аккаунты персонала — как неверный пароль: без подсказки, что такой аккаунт есть.
		if ( ! is_wp_error( $user ) && ! CustomerSession::is_storefront_user( $user ) ) {
			$user = new \WP_Error( 'headless_staff_login' );
		}
		if ( is_wp_error( $user ) ) {
			RateLimiter::fail( $rate_key, CustomerSession::WINDOW );
			RateLimiter::fail( $acct_key, CustomerSession::WINDOW );
			// One generic message: don't reveal whether the account exists.
			// Одно общее сообщение: не раскрываем, существует ли аккаунт.
			return new \WP_Error( 'headless_invalid_login', __( 'Incorrect username or password.', 'dk-headless' ), array( 'status' => 401 ) );
		}
		RateLimiter::clear( $rate_key );
		RateLimiter::clear( $acct_key );
		return rest_ensure_response( CustomerSession::issue( $user, (bool) $request->get_param( 'remember' ) ) );
	}

	public function register_customer( \WP_REST_Request $request ) {
		if ( 'yes' !== get_option( 'woocommerce_enable_myaccount_registration', 'no' ) ) {
			return new \WP_Error( 'headless_registration_disabled', __( 'Registration is disabled.', 'dk-headless' ), array( 'status' => 403 ) );
		}
		$email    = sanitize_email( (string) $request->get_param( 'email' ) );
		$username = sanitize_user( (string) $request->get_param( 'username' ) );
		$password = (string) $request->get_param( 'password' );

		// Same function as the WooCommerce register form: validation, generated username/password,
		// "Welcome" email (customer_new_account) and the "customer" role.
		// Та же функция, что у формы регистрации WooCommerce: валидация, сгенерированные логин/пароль,
		// письмо «Добро пожаловать» (customer_new_account) и роль "customer".
		$user_id = wc_create_new_customer( $email, $username, $password );
		if ( is_wp_error( $user_id ) ) {
			return new \WP_Error( $user_id->get_error_code(), wp_strip_all_tags( $user_id->get_error_message() ), array( 'status' => 400 ) );
		}
		return rest_ensure_response( CustomerSession::issue( get_user_by( 'id', $user_id ), true ) );
	}

	public function logout( \WP_REST_Request $request ) {
		$parts = CustomerSession::parse_token( (string) $request->get_header( 'x_customer_token' ) );
		if ( $parts ) {
			\WP_Session_Tokens::get_instance( $parts[0] )->destroy( $parts[1] );
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}

	public function lost_password( \WP_REST_Request $request ) {
		$login = trim( (string) $request->get_param( 'login' ) );
		// The link in the email ALWAYS points to the frontend from the settings — never to a URL from the request
		// (otherwise anyone could send a real reset email with a link to their own site and steal the key).
		// Ссылка в письме ВСЕГДА ведёт на фронтенд из настроек — никогда на адрес из запроса
		// (иначе кто угодно мог бы отправить настоящее письмо сброса со ссылкой на свой сайт и украсть ключ).
		$frontend  = headless()->settings->frontend_url();
		$reset_url = '' !== $frontend ? $frontend . '/my-account/reset-password' : '';
		if ( '' === $login ) {
			return new \WP_Error( 'headless_empty', __( 'Enter a username or email address.', 'dk-headless' ), array( 'status' => 400 ) );
		}

		// The reset link in the email must lead to the FRONTEND page, not wp-login.php.
		// Ссылка сброса в письме должна вести на страницу ФРОНТЕНДА, а не на wp-login.php.
		$filter = static function ( $message, $key, $user_login ) use ( $reset_url ) {
			$front = add_query_arg(
				array(
					'key'   => $key,
					'login' => rawurlencode( $user_login ),
				),
				$reset_url
			);
			// Any wp-login.php link with action=rp, whatever the parameter order
			// (WP 7 sends ?login=…&key=…&action=rp, older versions ?action=rp&key=…).
			// Любая ссылка wp-login.php с action=rp, независимо от порядка параметров
			// (WP 7 шлёт ?login=…&key=…&action=rp, старые версии — ?action=rp&key=…).
			return preg_replace( '#https?://[^\s<>"]*wp-login\.php\?[^\s<>"]*action=rp[^\s<>"]*#', $front, $message );
		};
		// Staff resets passwords in wp-admin; for them we silently do nothing (same "ok" answer).
		// Персонал сбрасывает пароль в wp-admin; для них молча ничего не делаем (тот же ответ «ok»).
		$target = is_email( $login ) ? get_user_by( 'email', $login ) : get_user_by( 'login', $login );
		if ( ! $target || ! CustomerSession::is_storefront_user( $target ) ) {
			return rest_ensure_response( array( 'ok' => true ) );
		}
		if ( $reset_url ) {
			add_filter( 'retrieve_password_message', $filter, 10, 3 );
		}
		retrieve_password( $login ); // WP core: generates key, sends the email / ядро WP: генерирует ключ, отправляет письмо
		remove_filter( 'retrieve_password_message', $filter, 10 );

		// Always "ok": do not reveal which emails/usernames exist.
		// Всегда "ok": не раскрываем, какие email/логины существуют.
		return rest_ensure_response( array( 'ok' => true ) );
	}

	public function reset_password( \WP_REST_Request $request ) {
		$login    = (string) $request->get_param( 'login' );
		$key      = (string) $request->get_param( 'key' );
		$password = (string) $request->get_param( 'password' );

		$user = check_password_reset_key( $key, $login );
		if ( ! is_wp_error( $user ) && ! CustomerSession::is_storefront_user( $user ) ) {
			$user = new \WP_Error( 'headless_staff_reset' );
		}
		if ( is_wp_error( $user ) ) {
			return new \WP_Error( 'headless_invalid_key', __( 'This key is invalid or has already been used. Please reset your password again if needed.', 'dk-headless' ), array( 'status' => 400 ) );
		}
		if ( strlen( $password ) < 8 ) {
			return new \WP_Error( 'headless_weak_password', __( 'Password must be at least 8 characters.', 'dk-headless' ), array( 'status' => 400 ) );
		}
		reset_password( $user, $password ); // also logs out all other sessions / также завершает все остальные сессии
		// Владелец подтвердил почту — снимаем счётчики неудач. / The owner proved the mailbox — clear the failure counters.
		RateLimiter::clear( CustomerSession::account_key( $user->user_login ) );
		RateLimiter::clear( CustomerSession::account_key( $user->user_login ) . '_cur' );
		return rest_ensure_response( array( 'ok' => true ) );
	}
}
