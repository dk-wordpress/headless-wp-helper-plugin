<?php

namespace Headless\Module;

use Headless\Support\Api;

defined( 'ABSPATH' ) || exit;

/**
 * GET /wp-json/headless/v1/menus/{location}
 * → { location, menu: { id, name, slug } | null, items: [ { id, parent, order, title, url, target, object, type } ] }
 *
 * Core /wp/v2/menu-items requires edit_theme_options (an admin); this route only needs the frontend user.
 *
 * Ядро /wp/v2/menu-items требует edit_theme_options (т.е. админа); этому маршруту достаточно
 * пользователя фронтенда.
 */
class Menus extends Module {

	public static function id(): string {
		return 'menus';
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		register_rest_route(
			Api::NS,
			'/menus/(?P<location>[a-z0-9_-]+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get' ),
				// Required since WP 5.5 (otherwise a _doing_it_wrong notice). Decides WHO may call the route.
				// Обязателен с WP 5.5 (иначе _doing_it_wrong). Решает, КТО может вызывать маршрут.
				'permission_callback' => Api::frontend_only( 'menus' ),
				'args'                => array(
					'location' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
	}

	public function get( \WP_REST_Request $request ) {
		$location = (string) $request['location'];
		if ( ! isset( get_registered_nav_menus()[ $location ] ) ) {
			return new \WP_Error( 'headless_menus_unknown_location', sprintf( 'Unknown menu location "%s".', $location ), array( 'status' => 404 ) );
		}

		$locations = get_nav_menu_locations();
		$menu_id   = isset( $locations[ $location ] ) ? (int) $locations[ $location ] : 0;
		$menu      = $menu_id ? wp_get_nav_menu_object( $menu_id ) : false;

		// Location exists but no menu assigned — a valid empty result, not an error.
		// Локация есть, но меню не назначено — это валидный пустой результат, а не ошибка.
		if ( ! $menu ) {
			return rest_ensure_response(
				array(
					'location' => $location,
					'menu'     => null,
					'items'    => array(),
				)
			);
		}

		$items = wp_get_nav_menu_items( $menu->term_id, array( 'update_post_term_cache' => false ) );
		$data  = array();
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			// Items whose target was deleted/unpublished are flagged _invalid by WP.
			// Пункты, чья цель удалена/снята с публикации, WP помечает флагом _invalid.
			if ( ! empty( $item->_invalid ) ) {
				continue;
			}
			$data[] = array(
				'id'     => (int) $item->ID,
				'parent' => (int) $item->menu_item_parent,
				'order'  => (int) $item->menu_order,
				'title'  => $item->title,
				'url'    => $item->url,
				'target' => $item->target,
				'object' => $item->object,
				'type'   => $item->type,
			);
		}

		return rest_ensure_response(
			array(
				'location' => $location,
				'menu'     => array(
					'id'   => (int) $menu->term_id,
					'name' => $menu->name,
					'slug' => $menu->slug,
				),
				'items'    => $data,
			)
		);
	}
}
