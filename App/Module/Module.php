<?php

namespace Headless\Module;

defined( 'ABSPATH' ) || exit;

/**
 * A switchable part of the plugin. Its id is the key in settings.modules;
 * register() is called only when the module is switched on.
 *
 * Включаемая/выключаемая часть плагина. Её id — ключ в settings.modules;
 * register() вызывается только когда модуль включён.
 * Абстрактный класс = контракт: каждый модуль обязан реализовать id() и register().
 */
abstract class Module {

	/** Key in settings.modules (camelCase, also used by the settings page). */
	/** Ключ в settings.modules (camelCase, его же использует страница настроек). */
	abstract public static function id(): string;

	/** Hook everything up. / Подключить все хуки. */
	abstract public function register(): void;

	/** On for a fresh install? / Включён ли на свежей установке? */
	public static function default_enabled(): bool {
		return true;
	}

	/** Plugins the module needs, for the settings page ("Requires WooCommerce"). */
	/** Плагины, нужные модулю, — для страницы настроек ("Requires WooCommerce"). */
	public static function requires(): array {
		return array();
	}

	/** Are the required plugins active? (Checked late — on the settings page and in callbacks.) */
	/** Активны ли нужные плагины? (Проверяется поздно — на странице настроек и в колбэках,
	 * потому что при загрузке нашего плагина другие могут быть ещё не загружены.) */
	public static function is_available(): bool {
		return true;
	}

	/**
	 * Settings shortcut.
	 *
	 * Короткий доступ к настройкам.
	 */
	protected function settings(): \Headless\Settings {
		return headless()->settings;
	}
}
