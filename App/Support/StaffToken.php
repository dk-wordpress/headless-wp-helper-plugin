<?php

namespace Headless\Support;

defined( 'ABSPATH' ) || exit;

/**
 * A short-lived signed token for the frontend admin bar.
 *
 * WP's login cookies live on the WP domain and never reach the frontend domain, so the frontend can't see
 * that an editor is logged in. Instead, links from wp-admin to the site ("Visit Site", "View Post") carry
 * this token: payload (who, which rights, links) + HMAC-SHA256 with a key derived from the revalidation secret,
 * which both sides already share. The frontend checks the signature and the expiry and shows the bar.
 * The token grants NO access to data — it only shows links that lead back into wp-admin.
 *
 * Короткоживущий подписанный токен для админ-бара на фронтенде.
 *
 * Cookie входа WP живут на домене WP и не попадают на домен фронта, поэтому фронт не видит, что редактор вошёл.
 * Вместо этого ссылки из админки на сайт («Перейти на сайт», «Просмотреть запись») несут этот токен:
 * данные (кто, какие права, ссылки) + HMAC-SHA256 с ключом, выведенным из секрета ревалидации, который уже
 * есть у обеих сторон. Фронт проверяет подпись и срок и показывает бар.
 * Токен НЕ даёт доступа к данным — только показывает ссылки, ведущие обратно в админку.
 */
final class StaffToken {

	/**
	 * Lifetime: 2 hours — the token travels in a URL (access logs, history), so keep it short;
	 * the editor gets a fresh one with every "Visit Site" click.
	 * Время жизни: 2 часа — токен идёт в URL (логи доступа, история), поэтому короткий;
	 * новый редактор получает при каждом клике «Перейти на сайт».
	 */
	const TTL = 2 * HOUR_IN_SECONDS;

	/** Who gets the bar: editors and up (anyone who can edit others' posts) + shop managers. / Кому бар: редактор и выше + менеджер магазина. */
	public static function eligible( \WP_User $user ): bool {
		return user_can( $user, 'edit_others_posts' ) || user_can( $user, 'manage_woocommerce' );
	}

	/**
	 * Key for this purpose only. Best: its own secret HEADLESS_STAFF_SECRET in wp-config.php (= STAFF_TOKEN_SECRET
	 * on the frontend) — then leaking the webhook secret doesn't allow forging the bar. Without it — derived
	 * from the webhook secret (works out of the box).
	 * Ключ только для этой цели. Лучше — свой секрет HEADLESS_STAFF_SECRET в wp-config.php (= STAFF_TOKEN_SECRET
	 * на фронте): тогда утечка секрета вебхука не позволит подделать бар. Без него — выводится из секрета вебхука.
	 */
	private static function key(): string {
		$secret = defined( 'HEADLESS_STAFF_SECRET' ) && '' !== (string) HEADLESS_STAFF_SECRET
			? (string) HEADLESS_STAFF_SECRET
			: headless()->settings->revalidate_secret();
		return '' === $secret ? '' : hash_hmac( 'sha256', 'headless-staff-bar', $secret );
	}

	public static function issue( \WP_User $user ): string {
		$key = self::key();
		if ( '' === $key || ! self::eligible( $user ) ) {
			return '';
		}
		$payload = array(
			'uid'     => $user->ID,
			'name'    => $user->display_name,
			'avatar'  => (string) get_avatar_url( $user->ID, array( 'size' => 52 ) ),
			'caps'    => array(
				'posts'    => user_can( $user, 'edit_others_posts' ),
				'pages'    => user_can( $user, 'edit_others_pages' ),
				'terms'    => user_can( $user, 'manage_categories' ),
				'products' => user_can( $user, 'edit_others_products' ),
				'users'    => user_can( $user, 'edit_users' ),
			),
			'admin'   => admin_url(),
			'profile' => get_edit_profile_url( $user->ID ),
			'logout'  => html_entity_decode( wp_logout_url() ), // the URL comes HTML-escaped (&amp;) / адрес приходит экранированным (&amp;)
			'exp'     => time() + self::TTL,
		);
		$body    = rtrim( strtr( base64_encode( (string) wp_json_encode( $payload ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe token, not obfuscation
		return $body . '.' . hash_hmac( 'sha256', $body, $key );
	}

	/**
	 * Frontend URL that sets the bar session and lands on $path.
	 * Адрес фронта, который включает сессию бара и ведёт на $path.
	 */
	public static function handoff_url( string $path, ?\WP_User $user = null ): string {
		$frontend = headless()->settings->frontend_url();
		$token    = self::issue( $user ? $user : wp_get_current_user() );
		if ( '' === $frontend ) {
			return '';
		}
		$path = '/' . ltrim( $path, '/' );
		if ( '' === $token ) {
			return $frontend . $path;
		}
		return add_query_arg(
			array(
				't'  => $token,
				'to' => rawurlencode( $path ),
			),
			$frontend . '/api/wp-session'
		);
	}
}
