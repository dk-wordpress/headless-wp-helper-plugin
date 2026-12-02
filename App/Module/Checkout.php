<?php

namespace Headless\Module;

use Headless\Support\Api;

defined( 'ABSPATH' ) || exit;

/**
 * What the WooCommerce Store API doesn't expose but a checkout form needs.
 *
 * GET /wp-json/headless/v1/checkout-settings
 * → {
 *     default_country: "GE",
 *     countries: { "GE": "Georgia", … },            // billing (Selling location(s))
 *     shipping_countries: { … },                     // Shipping location(s)
 *     states: { "US": { "CA": "California", … } },   // only countries that have states
 *     fields: { company: "optional", address_2: "optional", phone: "required" },  // hidden|optional|required
 *     terms: { title, url } | null,
 *     privacy_text: "…" (HTML),
 *     payment_methods: [{ id, title, description }],  // enabled gateways, checkout order
 *     locale: { "GE": { state: { required, hidden, label }, postcode: {…} }, … }
 *   }
 *
 * Public on purpose (the classic checkout page shows the same to anyone); with the REST API
 * closed to guests (module "REST API: login required") the frontend calls it with its Application Password.
 *
 * То, чего WooCommerce Store API не отдаёт, но что нужно форме оформления заказа:
 * страны продажи и доставки, регионы (только у стран, где они есть), видимость полей
 * (hidden|optional|required), условия и политика конфиденциальности, включённые платёжные
 * шлюзы (в порядке checkout) и правила адреса по странам.
 *
 * Публичный намеренно (классическая страница checkout показывает то же самое любому); когда REST API
 * закрыт для гостей (модуль "REST API: login required"), фронтенд вызывает его со своим Application Password.
 */
class Checkout extends Module {

	public static function id(): string {
		return 'checkout';
	}

	public static function requires(): array {
		return array( 'WooCommerce' );
	}

	public static function is_available(): bool {
		return function_exists( 'WC' );
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		add_filter( 'headless_checkout_settings_public', '__return_true' );
		register_rest_route(
			Api::NS,
			'/checkout-settings',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get' ),
				// Public on purpose (store-wide checkout config, no secrets) — through the same filter mechanism as other routes.
				// Публичный намеренно (общие настройки checkout магазина, без секретов) — через тот же механизм фильтра, что и у остальных маршрутов.
				'permission_callback' => Api::frontend_only( 'checkout_settings' ),
			)
		);
	}

	public function get() {
		if ( ! function_exists( 'WC' ) ) {
			return new \WP_Error( 'woocommerce_missing', __( 'WooCommerce is not active.', 'dk-headless' ), array( 'status' => 503 ) );
		}

		$countries = WC()->countries;
		$billing   = $countries->get_allowed_countries();
		$shipping  = $countries->get_shipping_countries();

		$states = array();
		foreach ( array_keys( $billing + $shipping ) as $code ) {
			$list = $countries->get_states( $code );
			if ( is_array( $list ) && $list ) {
				$states[ $code ] = array_map( 'html_entity_decode', $list );
			}
		}

		// Customizer → WooCommerce → Checkout: "hidden" | "optional" | "required".
		// Настройщик → WooCommerce → Оформление заказа: "hidden" | "optional" | "required".
		$field = static function ( string $name, string $fallback ): string {
			$value = get_option( "woocommerce_checkout_{$name}_field", $fallback );
			return in_array( $value, array( 'hidden', 'optional', 'required' ), true ) ? $value : $fallback;
		};

		// Store API cart gives only gateway ids — titles/descriptions for the customer come from here.
		// Корзина Store API отдаёт только id шлюзов — названия/описания для покупателя берём отсюда.
		$gateways = array();
		foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
			if ( 'yes' === $gateway->enabled ) {
				$gateways[] = array(
					'id'          => $gateway->id,
					'title'       => wp_strip_all_tags( $gateway->get_title() ),
					'description' => wp_kses_post( wpautop( $gateway->get_description() ) ),
				);
			}
		}

		// Per-country address rules (WC_Countries::get_country_locale): e.g. DE hides "state",
		// IE makes postcode optional, GE requires a free-text state. Defaults come from get_default_address_fields().
		// Правила адреса по странам (WC_Countries::get_country_locale): например, DE скрывает "state",
		// у IE индекс необязателен, GE требует регион текстом. Значения по умолчанию — из get_default_address_fields().
		$defaults = $countries->get_default_address_fields();
		$locales  = $countries->get_country_locale();
		$locale   = array();
		foreach ( array_keys( $billing ) as $code ) {
			foreach ( array( 'state', 'postcode' ) as $key ) {
				$merged                  = array_merge( $defaults[ $key ] ?? array(), $locales['default'][ $key ] ?? array(), $locales[ $code ][ $key ] ?? array() );
				$locale[ $code ][ $key ] = array(
					'required' => ! empty( $merged['required'] ),
					'hidden'   => ! empty( $merged['hidden'] ),
					'label'    => isset( $merged['label'] ) ? wp_strip_all_tags( $merged['label'] ) : '',
				);
			}
		}

		$terms_id = function_exists( 'wc_terms_and_conditions_page_id' ) ? wc_terms_and_conditions_page_id() : 0;

		return rest_ensure_response(
			array(
				'default_country'    => $countries->get_base_country(),
				'countries'          => array_map( 'html_entity_decode', $billing ),
				'shipping_countries' => array_map( 'html_entity_decode', $shipping ),
				'states'             => $states,
				'fields'             => array(
					'company'   => $field( 'company', 'optional' ),
					'address_2' => $field( 'address_2', 'optional' ),
					'phone'     => $field( 'phone', 'required' ),
				),
				'terms'              => $terms_id ? array(
					'title' => get_the_title( $terms_id ),
					'url'   => get_permalink( $terms_id ),
				) : null,
				'privacy_text'       => function_exists( 'wc_get_privacy_policy_text' )
					? wp_kses_post( wc_replace_policy_page_link_placeholders( wc_get_privacy_policy_text( 'checkout' ) ) )
					: '',
				'payment_methods'    => $gateways,
				'locale'             => $locale,
				// Settings → Accounts & Privacy: "Allow customers to log into an existing account during checkout".
				// Настройки → Аккаунты: «Позволять входить в аккаунт при оформлении заказа».
				'login_reminder'     => 'yes' === get_option( 'woocommerce_enable_checkout_login_reminder', 'no' ),
				// Coupons enabled at all (Settings → General → Enable coupons).
				// Купоны вообще включены (Настройки → Общие → Включить купоны).
				'coupons_enabled'    => function_exists( 'wc_coupons_enabled' ) && wc_coupons_enabled(),
				// "Ship to a different address?" checked by default (Settings → Shipping → Shipping destination).
				// Галочка «Доставить по другому адресу?» по умолчанию (Настройки → Доставка → Пункт назначения).
				'ship_to_different'  => 'shipping' === get_option( 'woocommerce_ship_to_destination', 'billing' ),
			)
		);
	}
}
