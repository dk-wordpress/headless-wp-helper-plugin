<?php

namespace Headless\Module\Account;

use Headless\Support\CustomerSession;

defined( 'ABSPATH' ) || exit;

/**
 * Account routes: the customer's profile — details, password, addresses. The customer comes from permission_callback.
 *
 * Маршруты аккаунта: профиль покупателя — данные, пароль, адреса. Покупатель приходит из permission_callback.
 */
class Profile {

	public function get( \WP_REST_Request $request ) {
		return rest_ensure_response( CustomerSession::data( CustomerSession::current( $request ) ) );
	}

	public function save_details( \WP_REST_Request $request ) {
		$user    = CustomerSession::current( $request );
		$first   = sanitize_text_field( (string) $request->get_param( 'first_name' ) );
		$last    = sanitize_text_field( (string) $request->get_param( 'last_name' ) );
		$display = sanitize_text_field( (string) $request->get_param( 'display_name' ) );
		$email   = sanitize_email( (string) $request->get_param( 'email' ) );
		$current = (string) $request->get_param( 'password_current' );
		$new     = (string) $request->get_param( 'password_new' );

		if ( '' === $first || '' === $last || '' === $display ) {
			return new \WP_Error( 'headless_required', __( 'First name, last name and display name are required.', 'dk-headless' ), array( 'status' => 400 ) );
		}
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'headless_email', __( 'Please provide a valid email address.', 'dk-headless' ), array( 'status' => 400 ) );
		}
		$owner = email_exists( $email );
		if ( $owner && (int) $owner !== $user->ID ) {
			return new \WP_Error( 'headless_email_taken', __( 'This email address is already registered.', 'dk-headless' ), array( 'status' => 400 ) );
		}

		$data = array(
			'ID'           => $user->ID,
			'first_name'   => $first,
			'last_name'    => $last,
			'display_name' => $display,
			'user_email'   => $email,
		);
		// Changing the email also requires the current password: with a stolen session token an attacker
		// could otherwise switch the email and then take the account over via "lost password".
		// Смена e-mail тоже требует текущий пароль: иначе с украденным токеном сессии можно сменить e-mail
		// и забрать аккаунт через «забыли пароль».
		$email_changed = 0 !== strcasecmp( $email, $user->user_email );
		if ( $email_changed && ! CustomerSession::current_password_ok( $user, $current ) ) {
			return new \WP_Error( 'headless_email_password', __( 'Please enter your current password to change your email address.', 'dk-headless' ), array( 'status' => 400 ) );
		}
		if ( '' !== $new ) {
			// Changing the password requires the current one — like WooCommerce "Account details".
			// Смена пароля требует текущий — как в «Данных аккаунта» WooCommerce.
			if ( ! CustomerSession::current_password_ok( $user, $current ) ) {
				return new \WP_Error( 'headless_wrong_password', __( 'Your current password is incorrect.', 'dk-headless' ), array( 'status' => 400 ) );
			}
			if ( strlen( $new ) < 8 ) {
				return new \WP_Error( 'headless_weak_password', __( 'Password must be at least 8 characters.', 'dk-headless' ), array( 'status' => 400 ) );
			}
			$data['user_pass'] = $new; // wp_update_user hashes it / wp_update_user сам его хэширует
		}
		$result = wp_update_user( $data );
		if ( is_wp_error( $result ) ) {
			return new \WP_Error( $result->get_error_code(), wp_strip_all_tags( $result->get_error_message() ), array( 'status' => 400 ) );
		}
		$response = array( 'customer' => CustomerSession::data( get_user_by( 'id', $user->ID ) ) );
		// After a password change: drop all other sessions (stolen tokens stop working) and issue a fresh one.
		// После смены пароля: сбрасываем все остальные сессии (украденные токены перестают работать) и выдаём новую.
		if ( '' !== $new ) {
			\WP_Session_Tokens::get_instance( $user->ID )->destroy_all();
			$response += CustomerSession::issue( get_user_by( 'id', $user->ID ), true );
		}
		return rest_ensure_response( $response );
	}

	public function save_address( \WP_REST_Request $request ) {
		$user     = CustomerSession::current( $request );
		$type     = $request['type'];
		$customer = new \WC_Customer( $user->ID );
		foreach ( CustomerSession::address_fields( $type ) as $f ) {
			$setter = "set_{$type}_{$f}";
			if ( method_exists( $customer, $setter ) ) {
				$value = (string) $request->get_param( $f );
				$customer->$setter( 'email' === $f ? sanitize_email( $value ) : sanitize_text_field( $value ) );
			}
		}
		// Required fields per country (the same rules as checkout).
		// Обязательные поля по стране (те же правила, что и на checkout).
		$errors  = array();
		$country = $customer->{"get_{$type}_country"}();
		$schema  = WC()->countries->get_address_fields( $country, $type . '_' );
		foreach ( $schema as $key => $field ) {
			$short  = substr( $key, strlen( $type ) + 1 );
			$getter = "get_{$type}_{$short}";
			if ( ! empty( $field['required'] ) && method_exists( $customer, $getter ) && '' === (string) $customer->$getter() ) {
				/* translators: %s: field label. */
				$errors[] = sprintf( __( '%s is a required field.', 'dk-headless' ), wp_strip_all_tags( $field['label'] ?? $short ) );
			}
		}
		if ( $errors ) {
			return new \WP_Error( 'headless_address', implode( ' ', $errors ), array( 'status' => 400 ) );
		}
		$customer->save();
		return rest_ensure_response( CustomerSession::data( $user ) );
	}
}
