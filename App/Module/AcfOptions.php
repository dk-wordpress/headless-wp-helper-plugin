<?php

namespace Headless\Module;

use Headless\Support\Api;

defined( 'ABSPATH' ) || exit;

/**
 * GET /wp-json/headless/v1/options → { footer_copyright_text: string (HTML), … }
 *
 * ACF exposes options pages only in GraphQL (WPGraphQL for ACF), not in REST.
 * Whitelist of fields — never dump all options: add_filter( 'headless_options_fields', fn( $f ) => [ ...$f, 'my_field' ] ).
 *
 * GET /wp-json/headless/v1/options → { footer_copyright_text: string (HTML), … }
 *
 * ACF отдаёт страницы опций только в GraphQL (WPGraphQL for ACF), но не в REST.
 * Белый список полей — никогда не выгружаем все опции: add_filter( 'headless_options_fields', fn( $f ) => [ ...$f, 'my_field' ] ).
 */
class AcfOptions extends Module {

	public static function id(): string {
		return 'acfOptions';
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_action( 'graphql_register_types', array( $this, 'graphql' ) );
	}

	/**
	 * GraphQL: headlessOptions { footerCopyrightText } — the same data as REST, without the extra
	 * "WPGraphQL for ACF" plugin (its themeOptions field exists only when that plugin is installed).
	 *
	 * GraphQL: headlessOptions { footerCopyrightText } — те же данные, что в REST, без отдельного плагина
	 * «WPGraphQL for ACF» (его поле themeOptions есть, только если тот плагин установлен).
	 */
	public function graphql(): void {
		register_graphql_object_type(
			'HeadlessOptions',
			array(
				'description' => 'Theme options for the headless frontend (ACF options page).',
				'fields'      => array(
					'footerCopyrightText' => array( 'type' => 'String' ),
				),
			)
		);
		register_graphql_field(
			'RootQuery',
			'headlessOptions',
			array(
				'type'    => 'HeadlessOptions',
				'resolve' => function () {
					Api::assert_frontend( 'options' );
					return array( 'footerCopyrightText' => $this->values()['footer_copyright_text'] ?? '' );
				},
			)
		);
	}

	public function routes(): void {
		register_rest_route(
			Api::NS,
			'/options',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get' ),
				'permission_callback' => Api::frontend_only( 'options' ),
			)
		);
	}

	public function get() {
		return rest_ensure_response( $this->values() );
	}

	/** Option values by name (shared by REST and GraphQL). / Значения опций (общие для REST и GraphQL). */
	private function values(): array {
		$data = array();
		foreach ( (array) apply_filters( 'headless_options_fields', array( 'footer_copyright_text' ) ) as $name ) {
			// Formatted value (WYSIWYG → wpautop/shortcodes), like WPGraphQL for ACF.
			// ACF off: the raw value is stored as options_{name}.
			// Отформатированное значение (WYSIWYG → wpautop/шорткоды), как в WPGraphQL for ACF.
			// ACF выключен: «сырое» значение хранится как options_{name}.
			$value         = function_exists( 'get_field' ) ? get_field( $name, 'option' ) : wpautop( (string) get_option( 'options_' . $name, '' ) );
			$data[ $name ] = is_string( $value ) ? $value : '';
		}
		return $data;
	}
}
