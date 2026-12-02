<?php

namespace Headless;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings: one option (an object) registered with show_in_rest,
 * so the React settings page reads and saves it through /wp/v2/settings.
 *
 * Настройки плагина: одна опция (объект), зарегистрированная с show_in_rest,
 * поэтому React-страница настроек читает и сохраняет её через /wp/v2/settings.
 * Своего AJAX-обработчика или REST-маршрута для сохранения писать не нужно.
 */
final class Settings {

	const OPTION = 'headless_settings';

	/**
	 * Settings for the current request. / Настройки на время текущего запроса.
	 *
	 * @var array|null
	 */
	private $cache = null;

	public function __construct() {
		// register_setting() must run on init: both wp-admin and REST requests go through it.
		// register_setting() должен выполняться на init: через него проходят и wp-admin, и REST-запросы
		// (на admin_init REST-запрос его бы не увидел).
		add_action( 'init', array( $this, 'register' ) );
		// The stored option may be partial (activation saves only the secret; a newer version
		// adds keys) — every read, including /wp/v2/settings, gets the missing keys from defaults.
		// Сохранённая опция может быть неполной (при активации пишется только секрет; новая версия
		// добавляет ключи) — любое чтение, включая /wp/v2/settings, получает недостающие ключи из defaults.
		add_filter( 'option_' . self::OPTION, array( $this, 'with_defaults' ) );
		// Saved or changed — drop the in-memory copy. / Сохранили или изменили — сбрасываем копию в памяти.
		add_action( 'update_option_' . self::OPTION, array( $this, 'flush' ) );
		add_action( 'add_option_' . self::OPTION, array( $this, 'flush' ) );
	}

	/** @param mixed $value Stored value. / Сохранённое значение. */
	public function with_defaults( $value ): array {
		return array_replace_recursive( self::defaults(), is_array( $value ) ? $value : array() );
	}

	/**
	 * Defaults. Module flags reproduce the old setup (mu-plugins + headless theme): everything on.
	 *
	 * Значения по умолчанию. Флаги модулей повторяют старую схему (mu-plugins + headless-тема): всё включено.
	 */
	public static function defaults(): array {
		$modules = array();
		foreach ( App::MODULES as $class ) {
			$modules[ $class::id() ] = $class::default_enabled();
		}

		return array(
			'frontendUrl'        => '',
			'redirectToFrontend' => false, // off: any theme shows the plain notice / выкл.: при любой теме показываем простую заглушку
			'redirectStatus'     => 302,
			'registerMenus'      => true,
			'restPublicPrefixes' => array( '/wc/store' ),
			'revalidateSecret'   => '',
			// Login of the WP user the frontend server authenticates as (Application Password). Empty = legacy mode.
			// Логин пользователя WP, от имени которого ходит сервер фронтенда (Application Password). Пусто — старый режим.
			'apiUser'            => '',
			'modules'            => $modules,
		);
	}

	/**
	 * JSON schema of the option — /wp/v2/settings validates incoming data against it.
	 *
	 * JSON-схема опции — /wp/v2/settings проверяет по ней входящие данные.
	 * Для типа 'object' схема обязательна, иначе опция не появится в REST.
	 * additionalProperties: false — лишние ключи отклоняются с ошибкой 400.
	 */
	public static function schema(): array {
		$modules = array();
		foreach ( App::MODULES as $class ) {
			$modules[ $class::id() ] = array( 'type' => 'boolean' );
		}

		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'frontendUrl'        => array( 'type' => 'string' ), // empty = not configured / пусто = не настроено
				'redirectToFrontend' => array( 'type' => 'boolean' ),
				'redirectStatus'     => array(
					'type' => 'integer',
					'enum' => array( 301, 302, 307, 308 ),
				),
				'registerMenus'      => array( 'type' => 'boolean' ),
				'restPublicPrefixes' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'revalidateSecret'   => array( 'type' => 'string' ),
				'apiUser'            => array( 'type' => 'string' ),
				'modules'            => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => $modules,
				),
			),
		);
	}

	/**
	 * Group 'options' + show_in_rest: the option appears in GET/POST /wp/v2/settings,
	 * available to users with manage_options.
	 *
	 * Группа 'options' + show_in_rest: опция появляется в GET/POST /wp/v2/settings,
	 * доступном пользователям с manage_options.
	 */
	public function register(): void {
		register_setting(
			'options',
			self::OPTION,
			array(
				'type'              => 'object',
				'default'           => self::defaults(),
				'sanitize_callback' => array( $this, 'sanitize' ),
				'show_in_rest'      => array( 'schema' => self::schema() ),
			)
		);
	}

	/**
	 * Clean values before saving (types are already checked by the schema).
	 *
	 * Очистка значений перед сохранением (типы уже проверены схемой).
	 */
	public function sanitize( $value ): array {
		$value = is_array( $value ) ? $value : array();
		$clean = array_replace_recursive( self::defaults(), $value );

		$clean['frontendUrl']        = untrailingslashit( esc_url_raw( (string) $clean['frontendUrl'] ) );
		$clean['redirectStatus']     = in_array( (int) $clean['redirectStatus'], array( 301, 302, 307, 308 ), true ) ? (int) $clean['redirectStatus'] : 302;
		$clean['apiUser']            = sanitize_user( (string) $clean['apiUser'], true );
		$clean['revalidateSecret']   = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $clean['revalidateSecret'] );
		$clean['restPublicPrefixes'] = array_values(
			array_filter(
				array_map(
					static fn( $p ) => '/' . trim( sanitize_text_field( (string) $p ), "/ \t" ),
					(array) $clean['restPublicPrefixes']
				),
				static fn( $p ) => '/' !== $p
			)
		);
		foreach ( $clean['modules'] as $id => $on ) {
			$clean['modules'][ $id ] = (bool) $on;
		}

		return $clean;
	}

	/** All settings merged with defaults. / Все настройки, объединённые с defaults. */
	public function all(): array {
		// get_option() already merges defaults (the option_{name} filter) — remember the result for the request.
		// get_option() уже сливает с defaults (фильтр option_{name}) — запоминаем результат на время запроса.
		if ( null === $this->cache ) {
			$saved       = get_option( self::OPTION );
			$this->cache = is_array( $saved ) ? $saved : self::defaults();
		}
		return $this->cache;
	}

	public function flush(): void {
		$this->cache = null;
	}

	/** @return mixed */
	public function get( string $key ) {
		return $this->all()[ $key ] ?? null;
	}

	public function module_enabled( string $id ): bool {
		return ! empty( $this->all()['modules'][ $id ] );
	}

	/**
	 * Frontend base URL without trailing slash ('' if not configured).
	 * HEADLESS_FRONTEND_URL in wp-config.php wins over the setting (e.g. per environment).
	 *
	 * Базовый URL фронтенда без слэша на конце ('' если не настроен).
	 * HEADLESS_FRONTEND_URL в wp-config.php важнее настройки (например, своё значение на каждом окружении).
	 */
	public function frontend_url(): string {
		$url = defined( 'HEADLESS_FRONTEND_URL' ) ? (string) HEADLESS_FRONTEND_URL : (string) $this->get( 'frontendUrl' );
		return untrailingslashit( (string) apply_filters( 'headless_frontend_url', $url ) );
	}

	/**
	 * Webhook secret; HEADLESS_REVALIDATE_SECRET in wp-config.php wins over the setting.
	 *
	 * Секрет вебхука; HEADLESS_REVALIDATE_SECRET в wp-config.php важнее настройки.
	 */
	public function revalidate_secret(): string {
		return defined( 'HEADLESS_REVALIDATE_SECRET' ) ? (string) HEADLESS_REVALIDATE_SECRET : (string) $this->get( 'revalidateSecret' );
	}

	/** Frontend API user login; HEADLESS_API_USER in wp-config.php wins. / Логин API-пользователя; константа важнее. */
	public function api_user(): string {
		return defined( 'HEADLESS_API_USER' ) ? (string) HEADLESS_API_USER : (string) $this->get( 'apiUser' );
	}
}
