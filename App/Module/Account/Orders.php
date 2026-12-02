<?php

namespace Headless\Module\Account;

use Headless\Support\CustomerSession;

defined( 'ABSPATH' ) || exit;

/**
 * Account routes: orders and downloads. Only the customer's own data.
 *
 * Маршруты аккаунта: заказы и загрузки. Только свои данные покупателя.
 */
class Orders {

	/** Plain text for WooCommerce price HTML (frontend shows formatted values). */
	/** Простой текст вместо HTML цены WooCommerce (фронтенд показывает отформатированные значения). */
	private function money( $amount, \WC_Order $order ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ) );
	}

	public function orders( \WP_REST_Request $request ) {
		$user   = CustomerSession::current( $request );
		$page   = max( 1, (int) $request->get_param( 'page' ) );
		$result = wc_get_orders(
			array(
				'customer' => $user->ID,
				'limit'    => 10,
				'page'     => $page,
				'paginate' => true,
				'orderby'  => 'date',
				'order'    => 'DESC',
			)
		);
		$orders = array();
		foreach ( $result->orders as $order ) {
			$orders[] = array(
				'id'           => $order->get_id(),
				'number'       => $order->get_order_number(),
				'date'         => $order->get_date_created() ? $order->get_date_created()->date( 'c' ) : null,
				'status'       => $order->get_status(),
				'status_label' => wc_get_order_status_name( $order->get_status() ),
				'total'        => $this->money( $order->get_total(), $order ),
				'item_count'   => $order->get_item_count(),
			);
		}
		return rest_ensure_response(
			array(
				'orders' => $orders,
				'total'  => (int) $result->total,
				'pages'  => (int) $result->max_num_pages,
			)
		);
	}

	public function order( \WP_REST_Request $request ) {
		$user  = CustomerSession::current( $request );
		$order = wc_get_order( (int) $request['id'] );
		// Only the customer's own orders (same check as view-order in WooCommerce).
		// Только собственные заказы покупателя (та же проверка, что во view-order WooCommerce).
		if ( ! $order || (int) $order->get_customer_id() !== $user->ID ) {
			return new \WP_Error( 'headless_order_not_found', __( 'Invalid order.', 'dk-headless' ), array( 'status' => 404 ) );
		}
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$meta    = array();
			foreach ( $item->get_formatted_meta_data() as $m ) {
				$meta[] = wp_strip_all_tags( $m->display_key ) . ': ' . wp_strip_all_tags( $m->display_value );
			}
			$items[] = array(
				'name'      => $item->get_name(),
				'quantity'  => $item->get_quantity(),
				'total'     => $this->money( $order->get_line_subtotal( $item, true ), $order ),
				'meta'      => implode( ' · ', $meta ),
				'permalink' => $product ? get_permalink( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() ) : null,
			);
		}
		$totals = array();
		foreach ( $order->get_order_item_totals() as $row ) {
			$totals[] = array(
				'label' => wp_strip_all_tags( $row['label'] ),
				'value' => html_entity_decode( wp_strip_all_tags( $row['value'] ) ),
			);
		}
		$notes = array();
		foreach ( $order->get_customer_order_notes() as $note ) {
			$notes[] = array(
				'date'    => mysql_to_rfc3339( $note->comment_date_gmt ),
				'content' => wpautop( wptexturize( wp_kses_post( $note->comment_content ) ) ),
			);
		}
		return rest_ensure_response(
			array(
				'id'           => $order->get_id(),
				'number'       => $order->get_order_number(),
				'date'         => $order->get_date_created() ? $order->get_date_created()->date( 'c' ) : null,
				'status'       => $order->get_status(),
				'status_label' => wc_get_order_status_name( $order->get_status() ),
				'items'        => $items,
				'totals'       => $totals,
				'note'         => $order->get_customer_note(),
				'billing'      => wp_strip_all_tags( str_replace( '<br/>', "\n", (string) $order->get_formatted_billing_address() ) ),
				'shipping'     => $order->needs_shipping_address() ? wp_strip_all_tags( str_replace( '<br/>', "\n", (string) $order->get_formatted_shipping_address() ) ) : null,
				'email'        => $order->get_billing_email(),
				'phone'        => $order->get_billing_phone(),
				'notes'        => $notes,
			)
		);
	}

	public function downloads( \WP_REST_Request $request ) {
		$user      = CustomerSession::current( $request );
		$downloads = array();
		foreach ( wc_get_customer_available_downloads( $user->ID ) as $d ) {
			$downloads[] = array(
				'id'        => $d['download_id'],
				'product'   => $d['product_name'],
				'name'      => $d['download_name'],
				'url'       => $d['download_url'], // WooCommerce signed download link (checks order + limits) / подписанная ссылка WooCommerce на скачивание (проверяет заказ + лимиты)
				'remaining' => $d['downloads_remaining'],
				'expires'   => $d['access_expires'] ? $d['access_expires']->date( 'c' ) : null,
			);
		}
		return rest_ensure_response( $downloads );
	}
}
