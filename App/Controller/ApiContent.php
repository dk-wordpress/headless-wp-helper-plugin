<?php

namespace Headless\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Cleans post content for the API (REST / GraphQL): theme blocks that only make sense on a WordPress
 * frontend are not rendered — the comment form (it would show the API user: "Logged in as …"),
 * the comment list and the login/logout link. The Next.js frontend has its own comments and account.
 *
 * Очищает контент записей для API (REST / GraphQL): блоки темы, которые имеют смысл только на фронте
 * WordPress, не рендерятся — форма комментариев (она показала бы API-пользователя: «Logged in as …»),
 * список комментариев и ссылка входа/выхода. У фронта на Next.js свои комментарии и аккаунт.
 *
 * Filter: headless_api_skip_blocks (array of block names).
 */
class ApiContent {

	const SKIP_BLOCKS = array(
		'core/comments',
		'core/post-comments-form',
		'core/comments-query-loop',
		'core/post-comments',
		'core/loginout',
		// Links would point to /wp-json/…?query-N-page=2 — meaningless for the frontend.
		// Ссылки вели бы на /wp-json/…?query-N-page=2 — для фронта бессмысленно.
		'core/query-pagination',
	);

	public function __construct() {
		// pre_render_block: returning a string short-circuits rendering of that block.
		// pre_render_block: если вернуть строку, блок не рендерится, а подставляется она.
		add_filter( 'pre_render_block', array( $this, 'skip_block' ), 10, 2 );
	}

	/**
	 * @param string|null $pre   Short-circuit value (null = render normally).
	 * @param array       $block Parsed block.
	 * @return string|null
	 */
	public function skip_block( $pre, $block ) {
		if ( null !== $pre || ! $this->is_api_request() ) {
			return $pre;
		}
		$skip = (array) apply_filters( 'headless_api_skip_blocks', self::SKIP_BLOCKS );
		return in_array( $block['blockName'] ?? '', $skip, true ) ? '' : $pre;
	}

	private function is_api_request(): bool {
		return ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'is_graphql_request' ) && is_graphql_request() );
	}
}
