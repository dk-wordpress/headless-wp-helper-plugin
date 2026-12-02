<?php

namespace Headless\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Init controller: translations.
 *
 * Init-контроллер: переводы.
 */
class Init {

	public function __construct() {
		add_action( 'init', array( $this, 'load_translations' ) );
	}

	public function load_translations(): void {
		// The plugin isn't hosted on WordPress.org, so bundled translations are loaded explicitly.
		// Плагин не на WordPress.org, поэтому свои переводы из папки languages подгружаем явно.
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound
		load_plugin_textdomain( 'dk-headless', false, dirname( plugin_basename( HEADLESS_FILE ) ) . '/languages' );
	}
}
