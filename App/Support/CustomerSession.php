<?php

namespace Headless\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Storefront customer: the X-Customer-Token session, who may use the storefront, customer data.
 * Shared by the Account handlers (Auth, Profile, Orders).
 *
 * Покупатель витрины: сессия по X-Customer-Token, кому можно пользоваться витриной, данные покупателя.
 * Общий сервис для обработчиков Account (Auth, Profile, Orders).
 */
final class CustomerSession {

	/** Failed logins per account before a 15-minute pause. / Неудачных входов на аккаунт до паузы в 15 минут. */
	/**
	 * Failures per account after which only IPs that already failed for it are stopped
	 * (a fresh IP — the real owner — can still log in). / Неудач на аккаунт, после которых останавливаем
	 * только IP, уже ошибавшиеся на нём (с нового IP — у владельца — войти можно).
	 */
	const ACCOUNT_MAX = 10;
	/** Hard stop per account for any IP: only a large distributed attack reaches it. / Жёсткий стоп на аккаунт для любого IP: его достигает только большая распределённая атака. */
	const ACCOUNT_HARD_MAX = 100;
	const WINDOW           = 15 * MINUTE_IN_SECONDS;

	/**
	 * Customers resolved by permission_callback, per request object. / Покупатели, найденные в permission_callback, по объекту запроса.
	 *
	 * @var array<int,\WP_User>
	 */
	private static $resolved = array();

	/**
	 * Permission callback: the frontend server AND a valid customer session. The customer is resolved once
	 * here and handed to the handler via current() — handlers don't repeat the check (one forgotten call = a leak).
	 *
	 * Permission callback: сервер фронтенда И действующая сессия покупателя. Покупатель определяется один раз
	 * здесь и передаётся обработчику через current() — обработчики проверку не повторяют (одна забытая = утечка).
	 *
	 * @return callable(\WP_REST_Request): (true|\WP_Error)
	 */
	public static function permission(): callable {
		return static function ( \WP_REST_Request $request ) {
			$frontend = ( Api::frontend_only() )();
			if ( true !== $frontend ) {
				return $frontend;
			}
			$user = self::from_request( $request );
			if ( is_wp_error( $user ) ) {
				return $user;
			}
			self::$resolved[ spl_object_id( $request ) ] = $user;
			return true;
		};
	}

	/** The customer resolved by permission(). / Покупатель, найденный в permission(). */
	public static function current( \WP_REST_Request $request ): \WP_User {
		return self::$resolved[ spl_object_id( $request ) ];
	}

	/** Customer from X-Customer-Token, verified against the user's WP sessions. */
	/** Покупатель из X-Customer-Token, сверенный с WP-сессиями пользователя. */
	public static function from_request( \WP_REST_Request $request ) {
		$parts = self::parse_token( (string) $request->get_header( 'x_customer_token' ) );
		if ( ! $parts ) {
			return new \WP_Error( 'headless_not_logged_in', __( 'Not logged in.', 'dk-headless' ), array( 'status' => 401 ) );
		}
		$user = get_user_by( 'id', $parts[0] );
		if ( ! $user || ! \WP_Session_Tokens::get_instance( $user->ID )->verify( $parts[1] ) || ! self::is_storefront_user( $user ) ) {
			return new \WP_Error( 'headless_session_expired', __( 'Session expired. Please log in again.', 'dk-headless' ), array( 'status' => 401 ) );
		}
		return $user;
	}

	/** "<user_id>:<token>" → [ id, token ] or null. / или null. */
	public static function parse_token( string $raw ): ?array {
		return preg_match( '/^(\d+):([A-Za-z0-9]{20,})$/', $raw, $m ) ? array( (int) $m[1], $m[2] ) : null;
	}

	/**
	 * Only shoppers may use the storefront account: staff (anyone who can edit posts or manage the shop)
	 * logs in through wp-admin, where 2FA and security plugins apply. The frontend API user is a service account.
	 *
	 * Витриной могут пользоваться только покупатели: персонал (кто может править записи или управлять
	 * магазином) входит через wp-admin, где работают 2FA и плагины безопасности. API-пользователь — служебный.
	 */
	public static function is_storefront_user( \WP_User $user ): bool {
		$api_user = headless()->settings->api_user();
		if ( '' !== $api_user && hash_equals( $api_user, $user->user_login ) ) {
			return false;
		}
		$staff = user_can( $user, 'edit_posts' ) || user_can( $user, 'manage_woocommerce' );
		return ! $staff && (bool) apply_filters( 'headless_account_allowed_user', true, $user );
	}

	/** Counter key of failed password checks for an account. / Ключ счётчика неудачных проверок пароля аккаунта. */
	public static function account_key( string $login ): string {
		return 'headless_login_acct_' . md5( strtolower( $login ) );
	}

	/**
	 * Current-password check with the same per-account counter as login: with a stolen session
	 * the password can't be guessed here without limit.
	 *
	 * Проверка текущего пароля с тем же счётчиком на аккаунт, что и при входе: с украденной сессией
	 * подбирать пароль здесь без ограничений не выйдет.
	 */
	public static function current_password_ok( \WP_User $user, string $current ): bool {
		// Отдельный счётчик: его крутит только сам вошедший покупатель, а не чужие попытки входа —
		// иначе злоумышленник, заблокировав вход, заблокировал бы и смену пароля.
		// A separate counter: only the logged-in customer drives it, not other people's login attempts —
		// otherwise an attacker who locked the login would also lock the password change.
		$key = self::account_key( $user->user_login ) . '_cur';
		if ( RateLimiter::blocked( $key, self::ACCOUNT_MAX ) ) {
			return false;
		}
		if ( wp_check_password( $current, $user->user_pass, $user->ID ) ) {
			return true;
		}
		RateLimiter::fail( $key, self::WINDOW );
		return false;
	}

	/** Start a WP session for the customer and return the token for the frontend cookie. */
	/** Открываем WP-сессию покупателю и возвращаем токен для cookie фронтенда. */
	public static function issue( \WP_User $user, bool $remember ): array {
		$expires = time() + ( $remember ? 14 * DAY_IN_SECONDS : 2 * DAY_IN_SECONDS );
		$session = \WP_Session_Tokens::get_instance( $user->ID )->create( $expires );
		/**
		 * Our own hook — safe for any listener. wp_login is fired too, for last-login trackers and security logs;
		 * note there is no browser cookie context here (this is a REST call from the frontend server).
		 *
		 * Свой хук — безопасен для любых слушателей. wp_login тоже вызываем — для трекеров последнего входа и
		 * журналов безопасности; учтите, что контекста cookie браузера здесь нет (это REST-вызов сервера фронтенда).
		 */
		do_action( 'headless_customer_login', $user, $remember );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook / хук ядра.
		do_action( 'wp_login', $user->user_login, $user );
		return array(
			'token'    => $user->ID . ':' . $session,
			'expires'  => $expires,
			'customer' => self::data( $user ),
		);
	}

	public static function data( \WP_User $user ): array {
		$c = new \WC_Customer( $user->ID );
		return array(
			'id'           => $user->ID,
			'email'        => $user->user_email,
			'first_name'   => $user->first_name,
			'last_name'    => $user->last_name,
			'display_name' => $user->display_name,
			'billing'      => self::address( $c, 'billing' ),
			'shipping'     => self::address( $c, 'shipping' ),
		);
	}

	/** Address fields of a type; billing also has email. / Поля адреса; у billing есть ещё email. */
	public static function address_fields( string $type ): array {
		$fields = array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone' );
		if ( 'billing' === $type ) {
			$fields[] = 'email';
		}
		return $fields;
	}

	private static function address( \WC_Customer $c, string $type ): array {
		$out = array();
		foreach ( self::address_fields( $type ) as $f ) {
			$getter    = "get_{$type}_{$f}";
			$out[ $f ] = method_exists( $c, $getter ) ? (string) $c->$getter() : '';
		}
		return $out;
	}
}
