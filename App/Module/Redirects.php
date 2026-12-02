<?php

namespace Headless\Module;

use Headless\Support\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Redirection plugin → the frontend. Redirection works on the WP domain only; with a headless frontend
 * visitors never reach WP, so the frontend proxy has to apply the rules itself.
 *
 * GET /wp-json/headless/v1/redirects → [ { source, regex, code, target } ] — enabled rules of enabled groups
 * in the "WordPress" module, with the "URL only" match (login/role/referrer/cookie conditions need a WP
 * request and are skipped). Actions: "Redirect to URL" (301/302/303/307/308) and "Error" (404/410).
 * "Modified Posts" (auto redirects after a slug change) comes along for free.
 *
 * Плагин Redirection → фронтенд. Redirection работает только на домене WP; при headless посетители до WP
 * не доходят, поэтому правила применяет proxy фронтенда.
 * Берём включённые правила включённых групп модуля «WordPress» с совпадением «только URL» (условия по входу,
 * роли, referrer, cookie требуют запроса к WP и пропускаются). Действия: редирект (301/302/303/307/308) и
 * ошибка (404/410). Группа «Modified Posts» (авторедиректы после смены slug) работает автоматически.
 */
class Redirects extends Module {

	public static function id(): string {
		return 'redirects';
	}

	public static function requires(): array {
		return array( 'Redirection' );
	}

	public static function is_available(): bool {
		return class_exists( 'Red_Item' );
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		register_rest_route(
			Api::NS,
			'/redirects',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get' ),
				'permission_callback' => Api::frontend_only( 'redirects' ),
			)
		);
	}

	public function get(): \WP_REST_Response {
		global $wpdb;
		$items = $wpdb->prefix . 'redirection_items';
		$group = $wpdb->prefix . 'redirection_groups';
		// Redirection's own tables, read once per frontend cache period; only table names are interpolated.
		// Свои таблицы Redirection, читаются раз в период кэша фронта; подставляются только имена таблиц.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT i.url, i.regex, i.action_type, i.action_code, i.action_data, i.match_data
			FROM {$items} i JOIN {$group} g ON g.id = i.group_id
			WHERE i.status = 'enabled' AND g.status = 'enabled' AND g.module_id = 1 AND i.match_type = 'url'
			AND i.action_type IN ('url', 'error')
			ORDER BY i.position ASC, i.id ASC",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$rules = array();
		foreach ( (array) $rows as $row ) {
			$code = (int) $row['action_code'];
			if ( 'url' === $row['action_type'] && ! in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				continue;
			}
			$match   = json_decode( (string) $row['match_data'], true );
			$flags   = is_array( $match ) && isset( $match['source'] ) ? (array) $match['source'] : array();
			$rules[] = array(
				'source'   => (string) $row['url'],
				'regex'    => (bool) $row['regex'],
				'code'     => $code,
				'target'   => 'url' === $row['action_type'] ? (string) $row['action_data'] : null,
				// Redirection defaults: case-insensitive, trailing slash ignored, query ignored.
				// Умолчания Redirection: без учёта регистра, слэш в конце не важен, query игнорируется.
				'case'     => ! empty( $flags['flag_case'] ),
				'trailing' => ! isset( $flags['flag_trailing'] ) || ! empty( $flags['flag_trailing'] ),
			);
		}
		return rest_ensure_response( $rules );
	}
}
