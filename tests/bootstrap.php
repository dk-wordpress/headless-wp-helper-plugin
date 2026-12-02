<?php
/**
 * PHPUnit bootstrap.
 * Integration suite → load the real WordPress (WP_LOAD_PATH); unit suite → only the plugin's autoloader
 * plus tiny stubs of WP classes, WP functions are mocked per test with Brain Monkey.
 *
 * Bootstrap PHPUnit.
 * Набор integration → грузим настоящий WordPress (WP_LOAD_PATH); unit → только автозагрузчик плагина
 * и маленькие заглушки классов WP, а функции WP подменяет Brain Monkey в каждом тесте.
 *
 * @package dk-headless
 */

require dirname( __DIR__ ) . '/vendor/autoload.php';

$headless_argv = implode( ' ', $_SERVER['argv'] ?? array() );
if ( false !== strpos( $headless_argv, 'integration' ) ) {
	$wp_load = getenv( 'WP_LOAD_PATH' );
	if ( ! $wp_load || ! is_file( $wp_load ) ) {
		fwrite( STDERR, "Integration tests need WP_LOAD_PATH=/path/to/wp-load.php\n" );
		exit( 1 );
	}
	// REST requests are dispatched in-process (rest_do_request), no HTTP. / REST-запросы — внутри процесса, без HTTP.
	define( 'WP_USE_THEMES', false );
	require $wp_load;
	// CLI has no HTTP host; some core blocks (loginout) read it while rendering content.
	// В CLI нет HTTP-хоста; некоторые блоки ядра (loginout) читают его при рендере контента.
	$_SERVER['HTTP_HOST'] = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	return;
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'HEADLESS_PATH', dirname( __DIR__ ) . '/' );
define( 'HEADLESS_VERSION', 'test' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

// The plugin's PSR-4-style autoloader (same mapping as in dk-headless.php). / Тот же автозагрузчик, что в dk-headless.php.
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'Headless\\';
		if ( 0 !== strncmp( $class_name, $prefix, strlen( $prefix ) ) || 0 === strncmp( $class_name, 'Headless\\Tests\\', 15 ) ) {
			return;
		}
		$file = HEADLESS_PATH . 'App/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require $file;
		}
	}
);

require __DIR__ . '/stubs.php';
