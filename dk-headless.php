<?php
/*
	Plugin Name:       Headless
	Plugin URI:        https://github.com/dk-wordpress?tab=repositories
	Description:       Turns WordPress into a headless CMS for a Next.js frontend: closes the public frontend, protects the REST API, adds REST/GraphQL endpoints (menus, reading settings, comments, WooCommerce checkout and My Account, Gravity Forms) and revalidates the frontend cache on every change. Each part can be switched on or off in Settings → Headless.
	Version:           1.0.0
	Requires at least: 6.4
	Requires PHP:      7.4
	WC requires at least: 8.0
	WC tested up to:   11.3
	Author:            Dmitriy Kudleichuk
	Author URI:        https://www.linkedin.com/in/dmitriy-kudleichuk/
	Text Domain:       dk-headless
	Domain Path:       /languages
	License:           GPL v2 or later
	License URI:       https://www.gnu.org/licenses/gpl-2.0.html
*/

// If this file is called directly, abort.
// Если файл открыли напрямую (не через WordPress) — выходим.
defined( 'ABSPATH' ) || exit;

define( 'HEADLESS_VERSION', '1.0.0' );
define( 'HEADLESS_FILE', __FILE__ );
define( 'HEADLESS_PATH', trailingslashit( plugin_dir_path( HEADLESS_FILE ) ) );
define( 'HEADLESS_URL', plugins_url( '/', HEADLESS_FILE ) );

// WooCommerce: the plugin works with orders only through wc_get_orders()/WC_Order — compatible with
// HPOS (custom order tables) and the Cart/Checkout blocks. Without this WC marks the plugin as incompatible.
// WooCommerce: с заказами плагин работает только через wc_get_orders()/WC_Order — совместим с
// HPOS (отдельные таблицы заказов) и блоками корзины/оформления. Без объявления WC помечает плагин несовместимым.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', HEADLESS_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', HEADLESS_FILE, true );
		}
	}
);

// PSR-4 autoloader: Headless\Module\Comments → App/Module/Comments.php
// PSR-4 автозагрузчик: Headless\Module\Comments → App/Module/Comments.php
// The namespace maps to a folder, so a class is required only on first use — no manual require_once list.
// Пространство имён соответствует папке, поэтому класс подключается только при первом обращении —
// не нужен ручной список require_once (как это делает Composer, только без Composer).
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'Headless\\';
		if ( 0 !== strncmp( $class_name, $prefix, strlen( $prefix ) ) ) {
			return;
		}
		$file = HEADLESS_PATH . 'App/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require $file;
		}
	}
);

// Global point of entry.
// Глобальная точка входа (как WC() у WooCommerce): headless()->settings, headless()->module( 'id' ).
if ( ! function_exists( 'headless' ) ) {
	function headless(): \Headless\App {
		return \Headless\App::get_instance();
	}
}

// Run the plugin.
// Запускаем плагин.
headless()->run();

// Runs once when the plugin is activated (not on every request).
// Срабатывает один раз при активации плагина (а не на каждом запросе).
register_activation_hook( HEADLESS_FILE, array( '\Headless\App', 'activate' ) );
