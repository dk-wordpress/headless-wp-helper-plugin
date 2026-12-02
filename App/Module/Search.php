<?php

namespace Headless\Module;

use Headless\Support\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Site search for the frontend — through Relevanssi when it's installed.
 *
 * Relevanssi switches itself off for REST requests (relevanssi_rest_api_disable), so core /wp/v2/search
 * on a Relevanssi site silently falls back to the plain WP search. This route has the same response shape
 * as /wp/v2/search ([ { id, subtype } ] + X-WP-Total / X-WP-TotalPages) but runs relevanssi_do_query():
 * Relevanssi's index, weights, synonyms, custom fields and taxonomy matches. Without Relevanssi — core search.
 * GraphQL: searches get the 'relevanssi' query flag, which Relevanssi honours.
 *
 * Поиск по сайту для фронтенда — через Relevanssi, если он установлен.
 *
 * Relevanssi сам отключается на REST-запросах (relevanssi_rest_api_disable), поэтому /wp/v2/search ядра на сайте
 * с Relevanssi молча ищет обычным поиском WP. Этот маршрут отвечает в том же формате, что /wp/v2/search, но
 * вызывает relevanssi_do_query(): индекс, веса, синонимы, поля и термины Relevanssi. Без Relevanssi — поиск ядра.
 * GraphQL: поисковым запросам ставим флаг 'relevanssi', который Relevanssi учитывает.
 */
class Search extends Module {

	public static function id(): string {
		return 'search';
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'graphql_post_object_connection_query_args', array( $this, 'graphql_args' ), 30 );
	}

	public function routes(): void {
		register_rest_route(
			Api::NS,
			'/search',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'search' ),
				'permission_callback' => Api::frontend_only( 'search' ),
				'args'                => array(
					'search'   => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 10,
					),
				),
			)
		);
	}

	public static function relevanssi_active(): bool {
		return function_exists( 'relevanssi_do_query' );
	}

	public function search( \WP_REST_Request $request ): \WP_REST_Response {
		$args  = array(
			's'              => (string) $request['search'],
			'paged'          => (int) $request['page'],
			'posts_per_page' => (int) $request['per_page'],
			'post_type'      => array_values( get_post_types( array( 'exclude_from_search' => false ) ) ),
			'post_status'    => 'publish',
		);
		$query = new \WP_Query();
		if ( self::relevanssi_active() ) {
			$query->parse_query( $args );
			relevanssi_do_query( $query );
		} else {
			$query->query( $args );
		}

		$items = array();
		foreach ( (array) $query->posts as $post ) {
			$post    = get_post( $post );
			$items[] = array(
				'id'      => $post->ID,
				'subtype' => $post->post_type,
			);
		}
		$response = rest_ensure_response( $items );
		$response->header( 'X-WP-Total', (string) (int) $query->found_posts );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) $query->max_num_pages ) );
		$response->header( 'X-Headless-Search', self::relevanssi_active() ? 'relevanssi' : 'core' );
		return $response;
	}

	/** @param array $args WP_Query args from WPGraphQL. */
	public function graphql_args( $args ): array {
		if ( ! empty( $args['s'] ) && self::relevanssi_active() ) {
			$args['relevanssi'] = true;
		}
		return (array) $args;
	}
}
