<?php

namespace Headless\Controller;

use Headless\Support\StaffToken;

defined( 'ABSPATH' ) || exit;

/**
 * Links from wp-admin to the frontend carry a StaffToken, so the frontend can show its admin bar
 * (Edit page, Dashboard, New post, Profile, Log out) to editors and up.
 *
 * Ссылки из админки на фронтенд несут StaffToken — фронт показывает свой админ-бар
 * («Редактировать», «Консоль», «Добавить», «Профиль», «Выйти») редакторам и выше.
 */
class StaffBar {

	public function __construct() {
		// After Frontend::admin_bar_links (100), which points "Visit Site" to the frontend.
		// После Frontend::admin_bar_links (100), который направляет «Перейти на сайт» на фронтенд.
		add_action( 'admin_bar_menu', array( $this, 'admin_bar' ), 110 );
		add_filter( 'post_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_filter( 'page_row_actions', array( $this, 'row_actions' ), 10, 2 );
	}

	/** Frontend path of a WP URL ("https://cms/blog/x/" → "/blog/x/"). / Путь фронта для адреса WP. */
	private static function path_of( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return '' === $path ? '/' : $path;
	}

	public function admin_bar( \WP_Admin_Bar $bar ): void {
		if ( '' === headless()->settings->frontend_url() || ! StaffToken::eligible( wp_get_current_user() ) ) {
			return;
		}
		foreach ( array( 'site-name', 'view-site', 'view' ) as $id ) {
			$node = $bar->get_node( $id );
			if ( ! $node || ! $node->href ) {
				continue;
			}
			$node         = (array) $node;
			$frontend     = headless()->settings->frontend_url();
			$is_front     = 0 === strpos( $node['href'], $frontend );
			$path         = $is_front ? (string) substr( $node['href'], strlen( $frontend ) ) : self::path_of( $node['href'] );
			$node['href'] = StaffToken::handoff_url( $path );
			$bar->add_node( $node );
		}
	}

	/**
	 * "View" under a post/page in the list → the frontend with the bar.
	 * «Просмотреть» под записью/страницей в списке → фронтенд с баром.
	 *
	 * @param array    $actions Row actions.
	 * @param \WP_Post $post    Post.
	 */
	public function row_actions( $actions, $post ): array {
		if ( isset( $actions['view'] ) && 'publish' === $post->post_status && '' !== headless()->settings->frontend_url() && StaffToken::eligible( wp_get_current_user() ) ) {
			$actions['view'] = sprintf(
				'<a href="%s" rel="bookmark">%s</a>',
				esc_url( StaffToken::handoff_url( self::path_of( (string) get_permalink( $post ) ) ) ),
				esc_html__( 'View', 'dk-headless' )
			);
		}
		return (array) $actions;
	}
}
