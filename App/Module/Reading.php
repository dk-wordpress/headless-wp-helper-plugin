<?php

namespace Headless\Module;

use Headless\Support\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → Reading for the frontend (core /wp/v2/settings needs manage_options).
 *
 * GET /wp-json/headless/v1/settings/reading
 * → { show_on_front, page_on_front, page_for_posts, posts_per_page, blog_public }
 * GraphQL: readingSettings { blogPublic } (the core schema lacks it).
 *
 * Настройки → Чтение для фронтенда (ядро /wp/v2/settings требует manage_options).
 *
 * GET /wp-json/headless/v1/settings/reading
 * → { show_on_front, page_on_front, page_for_posts, posts_per_page, blog_public }
 * GraphQL: readingSettings { blogPublic } (в базовой схеме этого поля нет).
 */
class Reading extends Module {

	public static function id(): string {
		return 'reading';
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		// Fires only if WPGraphQL is active — without it the hook is simply never called.
		// Срабатывает только при активном WPGraphQL — без него хук просто никогда не вызывается.
		add_action( 'graphql_register_types', array( $this, 'graphql' ) );
		// WPGraphQL отключает подсчёт (no_found_rows) ради скорости — для total он нужен.
		// WPGraphQL turns counting off (no_found_rows) for speed — total needs it.
		add_filter( 'graphql_post_object_connection_query_args', array( $this, 'count_rows' ) );
		add_filter( 'graphql_connection_page_info', array( $this, 'page_info_total' ), 10, 2 );
		// Settings → General for the frontend: date/time formats, week start, site language — added to the REST
		// index (/wp-json/), which already has the timezone. In core they're only in /wp/v2/settings (admins only).
		// Настройки → Общие для фронтенда: форматы даты/времени, начало недели, язык сайта — добавляем в индекс
		// REST (/wp-json/), где уже есть часовой пояс. В ядре они есть только в /wp/v2/settings (только для админов).
		add_filter( 'rest_index', array( $this, 'general_settings' ) );
	}

	/** @param \WP_REST_Response $response REST index. */
	public function general_settings( $response ) {
		$data = $response->get_data();
		$response->set_data(
			$data + array(
				'date_format'   => (string) get_option( 'date_format' ),
				'time_format'   => (string) get_option( 'time_format' ),
				'start_of_week' => (int) get_option( 'start_of_week' ),
				'locale'        => get_locale(),
			)
		);
		return $response;
	}

	/** @param array<string,mixed> $args */
	public function count_rows( $args ): array {
		$args['no_found_rows'] = false;
		return (array) $args;
	}

	/**
	 * @param array<string,mixed> $page_info
	 * @param object              $resolver WPGraphQL connection resolver.
	 */
	public function page_info_total( $page_info, $resolver ): array {
		$query = method_exists( $resolver, 'get_query' ) ? $resolver->get_query() : null;
		if ( $query instanceof \WP_Query ) {
			$page_info['total'] = (int) $query->found_posts;
		}
		return (array) $page_info;
	}

	public function routes(): void {
		register_rest_route(
			Api::NS,
			'/settings/reading',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get' ),
				'permission_callback' => Api::frontend_only( 'reading' ),
			)
		);
	}

	public function get() {
		return rest_ensure_response(
			array(
				'show_on_front'  => (string) get_option( 'show_on_front', 'posts' ),
				'page_on_front'  => (int) get_option( 'page_on_front', 0 ),
				'page_for_posts' => (int) get_option( 'page_for_posts', 0 ),
				'posts_per_page' => (int) get_option( 'posts_per_page', 10 ),
				'blog_public'    => self::blog_public(),
			)
		);
	}

	public function graphql(): void {
		// pageInfo.total — сколько всего записей подходит под запрос (found_posts), как X-WP-Total в REST.
		// Без него фронту приходилось листать все курсоры по 100, чтобы посчитать страницы.
		// pageInfo.total — how many posts match the query in total (found_posts), like X-WP-Total in REST.
		// Without it the frontend had to page through every cursor 100 at a time to count pages.
		register_graphql_field(
			'WPPageInfo',
			'total',
			array(
				'type'        => 'Int',
				'description' => 'Total number of items matching the query (found_posts).',
				'resolve'     => static fn( $page_info ) => isset( $page_info['total'] ) ? (int) $page_info['total'] : null,
			)
		);
		// GraphQL already has generalSettings { dateFormat timeFormat startOfWeek timezone } — adding the rest.
		// В GraphQL уже есть generalSettings { dateFormat timeFormat startOfWeek timezone } — добавляем недостающее.
		register_graphql_field(
			'GeneralSettings',
			'gmtOffset',
			array(
				'type'        => 'Float',
				'description' => 'UTC offset in hours when no city timezone is chosen (gmt_offset).',
				'resolve'     => static fn() => (float) get_option( 'gmt_offset' ),
			)
		);
		register_graphql_field(
			'GeneralSettings',
			'siteLocale',
			array(
				'type'        => 'String',
				'description' => 'Site language as get_locale(), e.g. en_US.',
				'resolve'     => static fn() => get_locale(),
			)
		);
		register_graphql_field(
			'ReadingSettings',
			'blogPublic',
			array(
				'type'        => 'Boolean',
				'description' => 'False when "Discourage search engines from indexing this site" is checked.',
				'resolve'     => array( self::class, 'blog_public' ),
			)
		);
	}

	/** "Discourage search engines…" unchecked → blog_public = '1'. */
	/** Галочка «Попросить поисковые системы не индексировать сайт» снята → blog_public = '1'. */
	public static function blog_public(): bool {
		return '0' !== (string) get_option( 'blog_public', '1' );
	}
}
