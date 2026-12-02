<?php

namespace Headless\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Failed-attempt counter (login, current-password checks).
 * With a persistent object cache (Redis/Memcached) — atomic wp_cache_incr in memory;
 * without it — a transient (a wp_options row that expires on its own).
 *
 * Счётчик неудачных попыток (вход, проверка текущего пароля).
 * С постоянным объектным кэшем (Redis/Memcached) — атомарный wp_cache_incr в памяти;
 * без него — transient (строка в wp_options, сама истекает).
 */
final class RateLimiter {

	const GROUP = 'headless_rate';

	/** Has the key reached the limit? / Достиг ли ключ лимита? */
	public static function blocked( string $key, int $max ): bool {
		return self::count( $key ) >= $max;
	}

	public static function count( string $key ): int {
		if ( wp_using_ext_object_cache() ) {
			return (int) wp_cache_get( $key, self::GROUP );
		}
		return (int) get_transient( $key );
	}

	/** One more failure; the window starts with the first one. / Ещё одна неудача; окно отсчитывается от первой. */
	public static function fail( string $key, int $window ): void {
		if ( wp_using_ext_object_cache() ) {
			if ( false === wp_cache_incr( $key, 1, self::GROUP ) ) {
				wp_cache_set( $key, 1, self::GROUP, $window );
			}
			return;
		}
		set_transient( $key, self::count( $key ) + 1, $window );
	}

	public static function clear( string $key ): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $key, self::GROUP );
			return;
		}
		delete_transient( $key );
	}
}
