<?php

namespace Headless;

defined( 'ABSPATH' ) || exit;

/**
 * Main plugin class: loads settings, the admin page and the modules switched on in Settings → Headless.
 *
 * Главный класс плагина: загружает настройки, страницу в админке и модули,
 * включённые в Настройки → Headless.
 */
final class App {

	/** Every module of the plugin, in load order. */
	/** Все модули плагина в порядке загрузки. */
	const MODULES = array(
		Module\Frontend::class,
		Module\RestAuth::class,
		Module\Menus::class,
		Module\AcfOptions::class,
		Module\AcfFlexible::class,
		Module\Reading::class,
		Module\Comments::class,
		Module\Checkout::class,
		Module\Account::class,
		Module\GravityForms::class,
		Module\Redirects::class,
		Module\Search::class,
		Module\Revalidate::class,
	);

	/** @var App|null */
	private static $instance = null;

	/** @var Settings */
	public $settings;

	/** @var View\View */
	public $view;

	/** @var Module\Module[] Active modules, by id. / Активные модули по id. */
	private $modules = array();

	/**
	 * Singleton: one instance per request, created lazily on first call.
	 * The constructor and __clone are private, so `new App()` from outside is impossible.
	 *
	 * Синглтон: один экземпляр на запрос, создаётся лениво при первом вызове.
	 * Конструктор и __clone приватные, поэтому `new App()` снаружи невозможен.
	 */
	public static function get_instance(): App {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	private function __clone() {}

	/**
	 * Run the core.
	 *
	 * Запуск ядра. Модуль, выключенный в настройках, даже не создаётся —
	 * его хуки не регистрируются, т.е. он не тратит ресурсы на запросе.
	 */
	public function run(): void {
		$this->settings = new Settings();
		$this->view     = new View\View();
		$this->maybe_upgrade();

		new Controller\Init();
		new Controller\SettingsPage();
		new Controller\Security(); // app passwords for staff + API user only / пароли приложений — только персоналу и API-пользователю
		new Controller\StaffBar(); // admin bar on the frontend for editors / админ-бар на фронте для редакторов
		new Controller\CustomOrder(); // drag & drop order of posts/terms on the frontend / ручной порядок на фронте
		new Controller\Meta(); // headless/v1/meta — version, tags, routing / версия, теги, роутинг
		new Controller\ApiContent(); // theme-only blocks out of API content / блоки темы — не в API

		foreach ( self::MODULES as $class ) {
			if ( $this->settings->module_enabled( $class::id() ) ) {
				$module = new $class();
				$module->register();
				$this->modules[ $class::id() ] = $module;
			}
		}
	}

	/**
	 * Data migrations between plugin versions: runs once after an update (the version is stored in an option).
	 * Removes settings keys that no longer exist — with_defaults() only ADDS new keys.
	 *
	 * Миграции данных между версиями плагина: выполняются один раз после обновления (версия хранится в опции).
	 * Удаляет ключи настроек, которых больше нет, — with_defaults() умеет только ДОБАВЛЯТЬ новые.
	 */
	private function maybe_upgrade(): void {
		$installed = (string) get_option( 'headless_version', '' );
		if ( HEADLESS_VERSION === $installed ) {
			return;
		}
		$saved = get_option( Settings::OPTION );
		if ( is_array( $saved ) ) {
			$known = array_intersect_key( $saved, Settings::defaults() );
			if ( isset( $known['modules'] ) && is_array( $known['modules'] ) ) {
				$known['modules'] = array_intersect_key( $known['modules'], Settings::defaults()['modules'] );
			}
			if ( $known !== $saved ) {
				update_option( Settings::OPTION, $known );
			}
		}
		update_option( 'headless_version', HEADLESS_VERSION );
	}

	/**
	 * Active module instance, e.g. headless()->module( 'revalidate' ).
	 *
	 * Экземпляр активного модуля, например headless()->module( 'revalidate' ).
	 */
	public function module( string $id ): ?Module\Module {
		return $this->modules[ $id ] ?? null;
	}

	/**
	 * Activation: create the webhook secret once, so revalidation works out of the box.
	 *
	 * Активация: один раз создаём секрет вебхука, чтобы ревалидация работала «из коробки».
	 */
	public static function activate( $network_wide = false ): void {
		// Network activation: every site of the network gets its own secret.
		// Сетевая активация: свой секрет получает каждый сайт сети.
		if ( $network_wide && is_multisite() ) {
			foreach ( get_sites( array( 'fields' => 'ids' ) ) as $site_id ) {
				switch_to_blog( $site_id );
				self::activate_site();
				restore_current_blog();
			}
			return;
		}
		self::activate_site();
	}

	private static function activate_site(): void {
		$settings = get_option( Settings::OPTION );
		$settings = is_array( $settings ) ? $settings : array();
		if ( empty( $settings['revalidateSecret'] ) ) {
			$settings['revalidateSecret'] = wp_generate_password( 40, false );
			update_option( Settings::OPTION, $settings );
		}
	}
}
