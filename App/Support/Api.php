<?php

namespace Headless\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Helpers shared by the REST / GraphQL modules.
 *
 * Хелперы, общие для REST- и GraphQL-модулей.
 */
final class Api {

	/** Namespace of every route of the plugin: /wp-json/headless/v1/… */
	/** Пространство имён всех маршрутов плагина: /wp-json/headless/v1/… (версия в имени — чтобы можно было выпустить v2). */
	const NS = 'headless/v1';

	/**
	 * Is the current request made by the frontend server?
	 * - "Frontend API user" set (Settings → Headless or the HEADLESS_API_USER constant) → only that user.
	 * - Not set → nobody (fail closed).
	 *
	 * Запрос сделал сервер фронтенда?
	 * - Задан «Frontend API user» (Настройки → Headless или константа HEADLESS_API_USER) → только этот пользователь.
	 * - Не задан → никто (закрыто по умолчанию).
	 */
	public static function is_frontend_user(): bool {
		$user = wp_get_current_user();
		if ( ! $user->exists() ) {
			return false;
		}
		$api_user = headless()->settings->api_user();
		if ( '' !== $api_user ) {
			return hash_equals( $api_user, $user->user_login );
		}
		// No API user configured — closed for everyone. A fallback to "any admin with an app password" would turn
		// every admin's app password into a frontend key. The settings page shows a notice until it's set.
		// API-пользователь не задан — закрыто для всех. Запасной вариант «любой админ с паролем приложения»
		// превращал бы пароль приложения любого админа в ключ фронтенда. Пока не задан — в админке уведомление.
		return false;
	}

	/**
	 * Permission callback: only the frontend server (see is_frontend_user()).
	 * The filter "headless_{$name}_public" can open a read-only route to everyone.
	 *
	 * Permission callback: только сервер фронтенда (см. is_frontend_user()).
	 * Фильтр "headless_{$name}_public" может открыть маршрут только для чтения всем.
	 *
	 * @return callable(): (true|\WP_Error)
	 */
	public static function frontend_only( string $name = '' ): callable {
		return static function () use ( $name ) {
			if ( ( '' !== $name && apply_filters( "headless_{$name}_public", false ) ) || self::is_frontend_user() ) {
				return true;
			}
			return new \WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to do that.', 'dk-headless' ),
				array( 'status' => rest_authorization_required_code() )
			);
		};
	}

	/**
	 * GraphQL resolvers: the same check; throws a GraphQL error. / Резолверы GraphQL: та же проверка, бросает ошибку GraphQL.
	 *
	 * @throws \GraphQL\Error\UserError When the request is not from the frontend (WPGraphQL active). / Если запрос не от фронтенда.
	 * @throws \RuntimeException The same without WPGraphQL. / То же без WPGraphQL.
	 */
	public static function assert_frontend( string $name = '' ): void {
		if ( true === ( self::frontend_only( $name ) )() ) {
			return;
		}
		// Без WPGraphQL класса нет — тогда обычное исключение, а не fatal. / Without WPGraphQL the class is missing — a plain exception, not a fatal.
		$message = __( 'Sorry, you are not allowed to do that.', 'dk-headless' );
		if ( class_exists( \GraphQL\Error\UserError::class ) ) {
			throw new \GraphQL\Error\UserError( esc_html( $message ) );
		}
		throw new \RuntimeException( esc_html( $message ) );
	}

	/**
	 * WP_Error with a 4xx status for REST: some core errors carry 200 (meant for wp_die()).
	 *
	 * WP_Error со статусом 4xx для REST: некоторые ошибки ядра несут 200 (рассчитаны на wp_die()).
	 */
	public static function rest_error( \WP_Error $error, int $fallback = 400 ): \WP_Error {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : ( is_int( $data ) ? $data : $fallback );
		return new \WP_Error(
			$error->get_error_code(),
			wp_strip_all_tags( $error->get_error_message() ),
			array( 'status' => $status >= 400 ? $status : $fallback )
		);
	}

	/** snake_case keys → camelCase (GraphQL field names), recursively. */
	/** Ключи snake_case → camelCase (имена полей GraphQL), рекурсивно. */
	public static function camel( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$out = array();
		foreach ( $value as $key => $item ) {
			$key         = is_string( $key ) ? lcfirst( str_replace( '_', '', ucwords( $key, '_' ) ) ) : $key;
			$out[ $key ] = self::camel( $item );
		}
		return $out;
	}

	/** Real visitor IP forwarded by the frontend server (or '' if invalid). */
	/** Реальный IP посетителя, переданный сервером фронтенда (или '', если невалидный). */
	public static function visitor_ip( $raw ): string {
		$ip = (string) $raw;
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}
}
