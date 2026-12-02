<?php

namespace Headless\View;

defined( 'ABSPATH' ) || exit;

/**
 * Loads PHP templates from App/View/.
 *
 * Загружает PHP-шаблоны из App/View/.
 */
class View {

	/**
	 * @param string $path   Template path without .php, e.g. 'settings/general'.
	 * @param array  $data   Variables for the template ($data inside it).
	 * @param bool   $return Return the HTML instead of printing it.
	 *
	 * $path   — путь к шаблону без .php, например 'settings/general'.
	 * $data   — переменные для шаблона (внутри он видит их как $data).
	 * $return_html — вернуть HTML строкой (через буфер вывода ob_*) вместо печати.
	 *
	 * @return string|void
	 * @throws \RuntimeException If the view file is missing. / Если файла шаблона нет.
	 */
	public function load( string $path, array $data = array(), bool $return_html = false ) {
		$file = HEADLESS_PATH . 'App/View/' . $path . '.php';
		if ( ! is_file( $file ) ) {
			throw new \RuntimeException( 'The view ' . esc_html( $path ) . ' can not be found.' );
		}

		if ( $return_html ) {
			ob_start();
		}
		require $file;
		if ( $return_html ) {
			return (string) ob_get_clean();
		}
	}
}
