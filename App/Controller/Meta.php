<?php

namespace Headless\Controller;

use Headless\App;
use Headless\Module\Revalidate;
use Headless\Support\Api;

defined( 'ABSPATH' ) || exit;

/**
 * GET /wp-json/headless/v1/meta — the contract between this plugin and the frontend, in one response:
 * - version / api — the frontend checks it's talking to a compatible plugin (separate deploys!);
 * - modules — which parts are on;
 * - tags — the cache tag vocabulary the plugin sends to /api/revalidate;
 * - routing — URL bases from WP settings (permalinks, WooCommerce), so the frontend can detect drift
 *   (an admin changed "Category base" → archive URLs would 404 on the frontend).
 *
 * GET /wp-json/headless/v1/meta — контракт между плагином и фронтендом одним ответом:
 * - version / api — фронт проверяет, что говорит с совместимым плагином (деплои раздельные!);
 * - modules — какие части включены;
 * - tags — словарь кэш-тегов, которые плагин шлёт на /api/revalidate;
 * - routing — базы URL из настроек WP (постоянные ссылки, WooCommerce), чтобы фронт заметил расхождение
 *   (админ поменял «Префикс рубрик» → архивы на фронте отдавали бы 404).
 */
class Meta {

	/** Contract version: bump on breaking changes of headless/v1. / Версия контракта: повышать при ломающих изменениях headless/v1. */
	const API_VERSION = 1;

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		register_rest_route(
			Api::NS,
			'/meta',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get' ),
				'permission_callback' => Api::frontend_only(),
			)
		);
	}

	public function get(): \WP_REST_Response {
		$modules = array();
		foreach ( App::MODULES as $class ) {
			$modules[ $class::id() ] = headless()->settings->module_enabled( $class::id() ) && $class::is_available();
		}
		return rest_ensure_response(
			array(
				'version' => HEADLESS_VERSION,
				'api'     => self::API_VERSION,
				'modules' => $modules,
				'tags'    => array(
					'static'   => Revalidate::TAGS,
					'patterns' => Revalidate::TAG_PATTERNS,
				),
				'routing' => self::routing(),
			)
		);
	}

	/**
	 * URL bases as the frontend expects them: no leading/trailing slashes, "blog/category".
	 * Базы URL в том виде, в каком их ждёт фронт: без слэшей по краям, "blog/category".
	 */
	public static function routing(): array {
		global $wp_rewrite;
		// Bases are taken from WP's own permastructs ("/topics/%category%") — exactly what get_*_link() uses.
		// Note: a custom category/tag base is NOT prefixed with the post structure's front ("/blog"), the default one is.
		// Базы берём из шаблонов ссылок самого WP ("/topics/%category%") — ровно то, что использует get_*_link().
		// Важно: свой префикс рубрик/меток НЕ получает начало структуры записей ("/blog"), а стандартный — получает.
		$base = static fn( $permastruct ) => trim( (string) preg_replace( '#/?%[^%]+%.*$#', '', (string) $permastruct ), '/' );

		$routing = array(
			// Disable Blog plugin: posts, their archives and the posts page redirect to the homepage.
			// Плагин Disable Blog: записи, их архивы и страница записей перенаправляются на главную.
			'blog'               => ! defined( 'DWPB_DIR' ),
			'permalinkStructure' => (string) get_option( 'permalink_structure' ),
			// Static start of the post structure ("/blog/%postname%/" → "blog"); "" — posts live at the root.
			// Статичное начало структуры записей ("/blog/%postname%/" → "blog"); "" — записи в корне.
			'posts'              => $base( (string) get_option( 'permalink_structure' ) ),
			'category'           => $base( $wp_rewrite->get_category_permastruct() ),
			'tag'                => $base( $wp_rewrite->get_tag_permastruct() ),
			'author'             => $base( $wp_rewrite->get_author_permastruct() ),
			'date'               => $base( $wp_rewrite->get_date_permastruct() ),
		);

		// Custom post types and taxonomies (CPT UI, ACF, register_post_type in code): public + in REST.
		// Built-ins and WooCommerce have their own routes on the frontend.
		// Свои типы записей и таксономии (CPT UI, ACF, register_post_type в коде): публичные и в REST.
		// Встроенные и WooCommerce на фронте обслуживаются своими маршрутами.
		$builtin_types    = array( 'post', 'page', 'attachment', 'product', 'product_variation' );
		$routing['types'] = array();
		foreach ( get_post_types(
			array(
				'public'       => true,
				'show_in_rest' => true,
			),
			'objects'
		) as $type ) {
			if ( in_array( $type->name, $builtin_types, true ) || empty( $type->publicly_queryable ) ) {
				continue;
			}
			$slug               = is_array( $type->rewrite ) && ! empty( $type->rewrite['slug'] ) ? $type->rewrite['slug'] : $type->name;
			$routing['types'][] = array(
				'name'         => $type->name,
				'label'        => $type->labels->name,
				'singular'     => $type->labels->singular_name,
				'restBase'     => $type->rest_base ? $type->rest_base : $type->name,
				'slug'         => trim( $slug, '/' ),
				'archive'      => $type->has_archive ? trim( is_string( $type->has_archive ) ? $type->has_archive : $slug, '/' ) : null,
				'hierarchical' => (bool) $type->hierarchical,
			);
		}
		$builtin_tax           = array( 'category', 'post_tag', 'post_format', 'product_cat', 'product_tag', 'product_type', 'product_visibility', 'product_shipping_class', 'product_brand' );
		$routing['taxonomies'] = array();
		foreach ( get_taxonomies(
			array(
				'public'       => true,
				'show_in_rest' => true,
			),
			'objects'
		) as $tax ) {
			if ( in_array( $tax->name, $builtin_tax, true ) || 0 === strpos( $tax->name, 'pa_' ) || empty( $tax->publicly_queryable ) ) {
				continue;
			}
			$slug                    = is_array( $tax->rewrite ) && ! empty( $tax->rewrite['slug'] ) ? $tax->rewrite['slug'] : $tax->name;
			$routing['taxonomies'][] = array(
				'name'         => $tax->name,
				'label'        => $tax->labels->name,
				'restBase'     => $tax->rest_base ? $tax->rest_base : $tax->name,
				'slug'         => trim( $slug, '/' ),
				'types'        => array_values( (array) $tax->object_type ),
				'hierarchical' => (bool) $tax->hierarchical,
			);
		}

		if ( function_exists( 'wc_get_permalink_structure' ) ) {
			$wc                          = wc_get_permalink_structure();
			$routing['product']          = trim( (string) $wc['product_rewrite_slug'], '/' );
			$routing['myAccount']        = trim( (string) wp_make_link_relative( (string) wc_get_page_permalink( 'myaccount' ) ), '/' );
			$routing['accountEndpoints'] = array_values( array_filter( (array) WC()->query->get_query_vars() ) );
		}
		return $routing;
	}
}
