<?php

namespace Headless\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Disables the public WordPress frontend with ANY active theme — no special theme needed.
 *
 * Still available: /wp-admin, wp-login.php, admin-ajax.php, wp-cron.php, REST API, WPGraphQL,
 * robots.txt, favicon and Yoast XML sitemaps (Yoast serves them before template_redirect).
 * Everything else:
 *   - default → 404 + X-Robots-Tag: noindex + a short "headless mode" notice (View/frontend/notice.php);
 *   - optional "redirect" on + frontend URL set → redirect to the same path on the frontend.
 *
 * Filters: headless_frontend_status (int, default 404), headless_redirect_status (int).
 *
 * Отключает публичный фронтенд WordPress при ЛЮБОЙ активной теме — специальная тема не нужна.
 *
 * Остаются доступны: /wp-admin, wp-login.php, admin-ajax.php, wp-cron.php, REST API, WPGraphQL,
 * robots.txt, favicon и XML-карты сайта Yoast (Yoast отдаёт их до template_redirect).
 * Всё остальное:
 *   - по умолчанию → 404 + X-Robots-Tag: noindex + короткая заглушка «headless mode» (View/frontend/notice.php);
 *   - включён «redirect» и задан URL фронтенда → редирект на тот же путь на фронтенде.
 *
 * Фильтры: headless_frontend_status (int, по умолчанию 404), headless_redirect_status (int).
 */
class Frontend extends Module {

	/** Menu locations for the frontend (any theme). Must match MenuLocation in the Next.js app. */
	/** Локации меню для фронтенда (при любой теме). Должны совпадать с MenuLocation в Next.js-приложении. */
	const MENU_LOCATIONS = array(
		// "Next.js:" prefix — so they are not confused with the theme's own locations.
		// Префикс "Next.js:" — чтобы не путать с собственными локациями темы.
		'header_menu'        => 'Next.js: Header',
		'header_menu_mobile' => 'Next.js: Header (mobile)',
		'footer_menu'        => 'Next.js: Footer',
	);

	public static function id(): string {
		return 'frontend';
	}

	public function register(): void {
		if ( $this->settings()->get( 'registerMenus' ) ) {
			// Priority 20: after the theme's own after_setup_theme (10), so both sets of locations coexist.
			// Приоритет 20: после after_setup_theme самой темы (10), чтобы обе группы локаций уживались.
			add_action( 'after_setup_theme', array( $this, 'register_menus' ), 20 );
		}
		// Priority 0: before canonical redirects, core sitemaps and plugins that render here.
		// Приоритет 0: раньше канонических редиректов, карт сайта ядра и плагинов, которые здесь что-то выводят.
		add_action( 'template_redirect', array( $this, 'block_frontend' ), 0 );
		// PHP_INT_MAX: after Yoast, which appends its own "Disallow:" block to robots.txt.
		// PHP_INT_MAX: после Yoast — он дописывает в robots.txt свой блок «Disallow:».
		add_filter( 'robots_txt', array( $this, 'robots_txt' ), PHP_INT_MAX );
		// No public pages here → no core sitemaps (Yoast sitemaps stay: the frontend proxies them).
		// Публичных страниц здесь нет → карты сайта ядра не нужны (карты Yoast остаются: фронтенд их проксирует).
		add_filter( 'wp_sitemaps_enabled', '__return_false' );
		add_action( 'admin_bar_menu', array( $this, 'admin_bar_links' ), 100 );
	}

	public function register_menus(): void {
		$locations = array();
		foreach ( self::MENU_LOCATIONS as $id => $label ) {
			$locations[ $id ] = __( $label, 'dk-headless' ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
		}
		register_nav_menus( apply_filters( 'headless_menu_locations', $locations ) );
	}

	public function block_frontend(): void {
		if ( is_robots() || is_favicon() || is_customize_preview() ) {
			return;
		}

		nocache_headers(); // Don't let LiteSpeed/CDN cache the 404 or the redirect. / Не даём LiteSpeed/CDN закэшировать 404 или редирект.
		header( 'X-Robots-Tag: noindex, nofollow, noarchive', true );
		header( 'X-Headless: frontend-disabled', true );

		$frontend = $this->settings()->frontend_url();
		if ( '' !== $frontend && $this->settings()->get( 'redirectToFrontend' ) ) {
			$request = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$path    = (string) wp_parse_url( $request, PHP_URL_PATH );
			$query   = (string) wp_parse_url( $request, PHP_URL_QUERY );
			// "Plain" permalinks with index.php: /index.php/about/ → /about/.
			// «Простые» постоянные ссылки с index.php: /index.php/about/ → /about/.
			$path = preg_replace( '#^/index\.php#', '', $path );
			$path = '' === $path ? '/' : $path;

			$status = (int) apply_filters( 'headless_redirect_status', (int) $this->settings()->get( 'redirectStatus' ) );
			// wp_redirect, not wp_safe_redirect: the frontend lives on another host by design.
			// wp_redirect, а не wp_safe_redirect: фронтенд по задумке живёт на другом хосте.
			wp_redirect( esc_url_raw( $frontend . $path . ( '' !== $query ? '?' . $query : '' ) ), $status, 'Headless' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			exit;
		}

		status_header( (int) apply_filters( 'headless_frontend_status', 404 ) );
		headless()->view->load( 'frontend/notice', array( 'frontend' => $frontend ) );
		exit;
	}

	/** robots.txt of the WP host: nothing to index here (the frontend has its own). */
	/** robots.txt хоста WP: индексировать здесь нечего (у фронтенда свой). */
	public function robots_txt(): string {
		return "User-agent: *\nDisallow: /\n";
	}

	/** Admin bar "Visit Site" → the decoupled frontend. */
	/** «Перейти на сайт» в админ-баре → отдельный фронтенд. */
	public function admin_bar_links( \WP_Admin_Bar $bar ): void {
		$frontend = $this->settings()->frontend_url();
		if ( '' === $frontend ) {
			return;
		}
		foreach ( array( 'site-name', 'view-site' ) as $id ) {
			$node = $bar->get_node( $id );
			if ( $node ) {
				$node         = (array) $node;
				$node['href'] = $frontend . '/';
				$bar->add_node( $node );
			}
		}
	}
}
