<?php

namespace Headless\Controller;

use Headless\Support\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Manual ("drag & drop") order of posts and terms on the headless frontend.
 *
 * Ordering plugins (Simple Custom Post Order, Post Types Order, Taxonomy Terms Order) change the ORDER BY only
 * when a query doesn't ask for an order itself. REST always sends orderby=date / orderby=name, and WPGraphQL
 * its own defaults — so on a headless site the manual order was silently ignored. For the frontend's
 * requests we switch custom-ordered post types to menu_order and taxonomies to term_order.
 * Simple Taxonomy Ordering needs nothing: it rewrites ORDER BY on every front-end query anyway.
 * Search isn't touched — there the order is relevance.
 *
 * Ручной порядок записей и терминов на headless-фронте.
 *
 * Плагины сортировки (Simple Custom Post Order, Post Types Order, Taxonomy Terms Order) меняют ORDER BY, только
 * если запрос сам не задаёт порядок. REST всегда шлёт orderby=date / orderby=name, WPGraphQL — свои умолчания,
 * поэтому на headless-сайте ручной порядок молча не работал. Для запросов фронта переключаем типы записей
 * с ручным порядком на menu_order, а таксономии — на term_order.
 * Simple Taxonomy Ordering ничего не нужно: он и так переписывает ORDER BY на любом не-админском запросе.
 * Поиск не трогаем — там порядок по релевантности.
 */
class CustomOrder {

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'rest_filters' ), 99 );
		add_filter( 'graphql_post_object_connection_query_args', array( $this, 'graphql_posts' ), 20 );
		add_filter( 'graphql_term_object_connection_query_args', array( $this, 'graphql_terms' ), 20 );
	}

	/** Post types with a manual order. / Типы записей с ручным порядком. */
	public static function ordered_post_types(): array {
		$types = array();
		$scpo  = get_option( 'scporder_options' );
		if ( is_array( $scpo ) && ! empty( $scpo['objects'] ) ) {
			$types = array_merge( $types, (array) $scpo['objects'] );
		}
		$pto = get_option( 'cpto_options' );
		if ( defined( 'CPTVERSION' ) && is_array( $pto ) && ! empty( $pto['autosort'] ) ) {
			$types = array_merge( $types, get_post_types( array( 'show_ui' => true ) ) );
		}
		return array_values( array_unique( (array) apply_filters( 'headless_ordered_post_types', $types ) ) );
	}

	/** Taxonomies with a manual order (term_order column). / Таксономии с ручным порядком (колонка term_order). */
	public static function ordered_taxonomies(): array {
		$taxonomies = array();
		$scpo       = get_option( 'scporder_options' );
		if ( is_array( $scpo ) && ! empty( $scpo['tags'] ) ) {
			$taxonomies = array_merge( $taxonomies, (array) $scpo['tags'] );
		}
		$tto = get_option( 'tto_options' );
		if ( defined( 'TTO_VERSION' ) && is_array( $tto ) && ! empty( $tto['autosort'] ) ) {
			$taxonomies = array_merge( $taxonomies, get_taxonomies( array( 'show_ui' => true ) ) );
		}
		return array_values( array_unique( (array) apply_filters( 'headless_ordered_taxonomies', $taxonomies ) ) );
	}

	public function rest_filters(): void {
		// The "is it the frontend" check happens inside the filters, at query time: on rest_api_init
		// the Application Password user may not be resolved yet.
		// Проверка «это фронт» — внутри фильтров, в момент запроса: на rest_api_init пользователь
		// пароля приложения может быть ещё не определён.
		foreach ( self::ordered_post_types() as $type ) {
			add_filter( "rest_{$type}_query", array( $this, 'posts_args' ) );
		}
		foreach ( self::ordered_taxonomies() as $taxonomy ) {
			add_filter( "rest_{$taxonomy}_query", array( $this, 'terms_args' ) );
		}
	}

	/** @param array $args WP_Query args. */
	public function posts_args( $args ): array {
		if ( ! empty( $args['s'] ) || ! Api::is_frontend_user() ) {
			return (array) $args;
		}
		$args['orderby'] = array(
			'menu_order' => 'ASC',
			'date'       => 'DESC',
		);
		unset( $args['order'] );
		return (array) $args;
	}

	/** @param array $args get_terms() args. */
	public function terms_args( $args ): array {
		if ( ! Api::is_frontend_user() ) {
			return (array) $args;
		}
		$args['orderby'] = 'term_order';
		$args['order']   = 'ASC';
		return (array) $args;
	}

	/** @param array $args WP_Query args from WPGraphQL. */
	public function graphql_posts( $args ): array {
		$types = (array) ( $args['post_type'] ?? array() );
		if ( Api::is_frontend_user() && 1 === count( $types ) && in_array( $types[0], self::ordered_post_types(), true ) ) {
			return $this->posts_args( $args );
		}
		return (array) $args;
	}

	/** @param array $args get_terms() args from WPGraphQL. */
	public function graphql_terms( $args ): array {
		$taxonomies = (array) ( $args['taxonomy'] ?? array() );
		if ( Api::is_frontend_user() && 1 === count( $taxonomies ) && in_array( $taxonomies[0], self::ordered_taxonomies(), true ) ) {
			return $this->terms_args( $args );
		}
		return (array) $args;
	}
}
