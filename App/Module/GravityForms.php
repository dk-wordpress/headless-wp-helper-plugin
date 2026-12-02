<?php

namespace Headless\Module;

use Headless\Support\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Gravity Forms for a headless frontend: the frontend renders forms natively and submits them through
 * GFAPI — validation, conditional logic, multi-page forms, entries, notifications, confirmations and
 * add-on feeds stay in Gravity Forms. The GF REST API add-on is not required.
 *
 * 1) In REST / GraphQL responses the GF block and the [gravityform] shortcode become
 *      <div data-gravity-form="1" data-title="0" data-description="0"></div>
 *    (the frontend swaps it for its own form). wp-admin is untouched.
 * 2) GET  /wp-json/headless/v1/forms/(id)        → form schema (fields, choices, inputs, conditional logic, pages)
 * 3) POST /wp-json/headless/v1/forms/(id)/submit { values: { "input_1_3": "…" }, ip, user_agent, source_url, source_page, target_page }
 *      → { is_valid, validation_messages: { fieldId: "…" }, confirmation: { type, message, url }, entry_id, page_number }
 *
 * Gravity Forms для headless-фронтенда: фронтенд рисует формы сам и отправляет их через
 * GFAPI — валидация, условная логика, многостраничные формы, записи, уведомления, подтверждения и
 * фиды аддонов остаются в Gravity Forms. Аддон GF REST API не нужен.
 *
 * 1) В ответах REST / GraphQL блок GF и шорткод [gravityform] превращаются в
 *      <div data-gravity-form="1" data-title="0" data-description="0"></div>
 *    (фронтенд заменяет его своей формой). wp-admin не затрагивается.
 * 2) GET  /wp-json/headless/v1/forms/(id)        → схема формы (поля, варианты, inputs, условная логика, страницы)
 * 3) POST /wp-json/headless/v1/forms/(id)/submit → результат валидации, подтверждение, id записи, номер страницы
 */
class GravityForms extends Module {

	public static function id(): string {
		return 'gravityForms';
	}

	public static function requires(): array {
		return array( 'Gravity Forms' );
	}

	public static function is_available(): bool {
		return class_exists( 'GFAPI' );
	}

	public function register(): void {
		// "pre_*" filters short-circuit: a non-null return replaces the normal rendering entirely.
		// Фильтры "pre_*" — «короткое замыкание»: вернули не null — обычный рендер полностью заменён.
		add_filter( 'pre_render_block', array( $this, 'replace_block' ), 10, 2 );
		add_filter( 'pre_do_shortcode_tag', array( $this, 'replace_shortcode' ), 10, 3 );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	// ─────────────────────────────────────────────────────────────
	// 1) Placeholder instead of the rendered form in API responses
	// 1) Заглушка вместо отрендеренной формы в ответах API
	// ─────────────────────────────────────────────────────────────

	private function is_api_request(): bool {
		return ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'is_graphql_request' ) && is_graphql_request() );
	}

	private function placeholder( $form_id, bool $title, bool $description ): string {
		return sprintf( '<div data-gravity-form="%d" data-title="%d" data-description="%d"></div>', absint( $form_id ), $title ? 1 : 0, $description ? 1 : 0 );
	}

	/** Block editor: <!-- wp:gravityforms/form {"formId":"1"} /--> */
	/** Блочный редактор: <!-- wp:gravityforms/form {"formId":"1"} /--> */
	public function replace_block( $pre, $block ) {
		if ( 'gravityforms/form' !== ( $block['blockName'] ?? '' ) || ! $this->is_api_request() ) {
			return $pre;
		}
		$attrs = $block['attrs'] ?? array();
		return $this->placeholder( $attrs['formId'] ?? 0, ! empty( $attrs['title'] ), ! empty( $attrs['description'] ) );
	}

	/** Classic editor: [gravityform id="1" title="false"] */
	/** Классический редактор: [gravityform id="1" title="false"] */
	public function replace_shortcode( $out, $tag, $attr ) {
		if ( ! in_array( $tag, array( 'gravityform', 'gravityforms' ), true ) || ! $this->is_api_request() ) {
			return $out;
		}
		$attr  = (array) $attr;
		$truth = static fn( $v ) => ! in_array( strtolower( (string) $v ), array( 'false', '0', 'no', '' ), true );
		return $this->placeholder( $attr['id'] ?? 0, $truth( $attr['title'] ?? 'true' ), $truth( $attr['description'] ?? 'true' ) );
	}

	// ─────────────────────────────────────────────────────────────
	// 2) Schema, 3) Submit
	// 2) Схема, 3) Отправка
	// ─────────────────────────────────────────────────────────────

	public function routes(): void {
		register_rest_route(
			Api::NS,
			'/forms/(?P<id>\\d+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'schema' ),
				'permission_callback' => Api::frontend_only( 'forms' ),
			)
		);
		register_rest_route(
			Api::NS,
			'/forms/(?P<id>\\d+)/submit',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'submit' ),
				'permission_callback' => Api::frontend_only( 'forms' ),
			)
		);
	}

	/** Active form or WP_Error. / Активная форма или WP_Error. */
	private function form( int $id ) {
		if ( ! class_exists( 'GFAPI' ) ) {
			return new \WP_Error( 'headless_gf_missing', __( 'Gravity Forms is not active.', 'dk-headless' ), array( 'status' => 503 ) );
		}
		$form = \GFAPI::get_form( $id );
		if ( ! $form || empty( $form['is_active'] ) || ! empty( $form['is_trash'] ) ) {
			return new \WP_Error( 'headless_gf_not_found', __( 'Form not found.', 'dk-headless' ), array( 'status' => 404 ) );
		}
		return $form;
	}

	// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Gravity Forms field objects use camelCase / у полей Gravity Forms свойства в camelCase.
	public function schema( \WP_REST_Request $request ) {
		$form = $this->form( (int) $request['id'] );
		if ( is_wp_error( $form ) ) {
			return $form;
		}

		$fields = array();
		foreach ( $form['fields'] as $field ) {
			/** @var \GF_Field $field */
			if ( 'hidden' === $field->visibility || 'administrative' === $field->visibility ) {
				continue;
			}
			$item = array(
				'id'               => (int) $field->id,
				'type'             => $field->type,
				'label'            => wp_strip_all_tags( html_entity_decode( (string) $field->label ) ),
				'description'      => wp_kses_post( (string) $field->description ),
				'isRequired'       => (bool) $field->isRequired,
				'placeholder'      => (string) $field->placeholder,
				'defaultValue'     => (string) $field->defaultValue,
				'maxLength'        => (int) $field->maxLength,
				'cssClass'         => (string) $field->cssClass,
				'conditionalLogic' => $field->conditionalLogic ? $field->conditionalLogic : null,
				'choices'          => null,
				'inputs'           => null,
				// Layout from the form editor: columns out of 12 (fields side by side).
				// Раскладка из редактора формы: колонки из 12 (поля рядом).
				'columnSpan'       => (int) ( $field->layoutGridColumnSpan ? $field->layoutGridColumnSpan : 12 ),
				// Date: datepicker | datefield | datedropdown; format mdy, dmy, ymd_slash…
				// Дата: datepicker | datefield | datedropdown; формат mdy, dmy, ymd_slash…
				'dateType'         => (string) $field->dateType,
				'dateFormat'       => (string) ( $field->dateFormat ? $field->dateFormat : 'mdy' ),
				// Time: "12" or "24".
				// Время: "12" или "24".
				'timeFormat'       => (string) ( $field->timeFormat ? $field->timeFormat : '12' ),
				'enableOther'      => (bool) $field->enableOtherChoice,
				'enableSelectAll'  => (bool) $field->enableSelectAll,
				// Consent: the checkbox text ("I agree to…"), not the field label.
				// Согласие: текст у чекбокса («I agree to…»), а не подпись поля.
				'checkboxLabel'    => 'consent' === $field->type ? wp_kses_post( (string) $field->checkboxLabel ) : '',
				// Page break: texts of the "Next" / "Previous" buttons.
				// Разрыв страницы: тексты кнопок «Далее» / «Назад».
				'nextButton'       => 'page' === $field->type ? (string) ( $field->nextButton['text'] ?? '' ) : '',
				'previousButton'   => 'page' === $field->type ? (string) ( $field->previousButton['text'] ?? '' ) : '',
			);
			if ( is_array( $field->choices ) ) {
				$item['choices'] = array_map(
					static fn( $c ) => array(
						'text'       => wp_strip_all_tags( html_entity_decode( (string) $c['text'] ) ),
						'value'      => (string) ( $c['value'] ?? $c['text'] ),
						'isSelected' => ! empty( $c['isSelected'] ),
					),
					$field->choices
				);
			}
			if ( is_array( $field->inputs ) ) {
				$inputs = array();
				foreach ( $field->inputs as $input ) {
					if ( ! empty( $input['isHidden'] ) ) {
						continue;
					}
					$inputs[] = array(
						'id'          => (string) $input['id'],
						'label'       => wp_strip_all_tags( (string) ( $input['customLabel'] ?? $input['label'] ?? '' ) ),
						'placeholder' => (string) ( $input['placeholder'] ?? '' ),
					);
				}
				$item['inputs'] = $inputs;
			}
			if ( 'email' === $field->type ) {
				$item['emailConfirm'] = (bool) $field->emailConfirmEnabled;
			}
			if ( 'address' === $field->type && method_exists( $field, 'get_countries' ) ) {
				$item['countries']      = array_values( $field->get_countries() );
				$item['defaultCountry'] = (string) $field->defaultCountry;
			}
			$fields[] = $item;
		}

		return rest_ensure_response(
			array(
				'id'             => (int) $form['id'],
				'title'          => (string) $form['title'],
				'description'    => wp_kses_post( (string) $form['description'] ),
				'button'         => (string) ( $form['button']['text'] ?? __( 'Submit', 'dk-headless' ) ),
				// Multi-page form: progress type (percentage | steps | none) and page titles.
				// Многостраничная форма: тип прогресса (percentage | steps | none) и заголовки страниц.
					'pagination' => ! empty( $form['pagination'] ) ? array(
						'type'  => (string) ( $form['pagination']['type'] ?? 'percentage' ),
						'pages' => array_map( 'strval', (array) ( $form['pagination']['pages'] ?? array() ) ),
					) : null,
				'lastPageButton' => (string) ( $form['lastPageButton']['text'] ?? '' ),
				'fields'         => $fields,
			)
		);
	}
	// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

	public function submit( \WP_REST_Request $request ) {
		$form = $this->form( (int) $request['id'] );
		if ( is_wp_error( $form ) ) {
			return $form;
		}
		$values = (array) $request->get_param( 'values' );
		// Visitors can't set fields the schema doesn't show (Visibility: Hidden / Administrative) —
		// those are filled by GF itself (defaults, dynamic population) or by an admin.
		// Посетитель не может задать поля, которых нет в схеме (Видимость: скрытое / административное) —
		// их заполняет сам GF (значения по умолчанию, динамическое заполнение) или администратор.
		foreach ( $form['fields'] as $field ) {
			if ( in_array( $field->visibility, array( 'hidden', 'administrative' ), true ) ) {
				foreach ( array_keys( $values ) as $name ) {
					if ( preg_match( '/^input_' . (int) $field->id . '(_\d+)?$/', (string) $name ) ) {
						unset( $values[ $name ] );
					}
				}
			}
		}

		// The request is authenticated as the frontend's API user — the visitor is a guest
		// (otherwise the entry's "User" would be the API user).
		// Запрос авторизован как API-пользователь фронтенда — а посетитель гость
		// (иначе в поле «Пользователь» записи оказался бы API-пользователь).
		wp_set_current_user( 0 );

		// Real visitor IP / user agent in the entry (not the frontend server's).
		// Реальные IP / user agent посетителя в записи (а не сервера фронтенда).
		$ip = (string) $request->get_param( 'ip' );
		if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			add_filter( 'gform_ip_address', static fn() => $ip );
		}
		$ua = substr( (string) $request->get_param( 'user_agent' ), 0, 250 );
		if ( $ua ) {
			$_SERVER['HTTP_USER_AGENT'] = $ua;
		}

		// The same path as a regular form post: validation, conditional logic, entry,
		// notifications, confirmations, add-on feeds.
		// Multi-page: target_page > 0 → GF validates only source_page and creates no entry ("Next");
		// target_page = 0 → final submit of the whole form (source_page = last page).
		// Тот же путь, что и при обычной отправке формы: валидация, условная логика, запись,
		// уведомления, подтверждения, фиды аддонов.
		// Многостраничная: target_page > 0 → GF проверяет только source_page и не создаёт запись («Далее»);
		// target_page = 0 → финальная отправка всей формы (source_page = последняя страница).
		$source = max( 1, (int) $request->get_param( 'source_page' ) );
		$target = max( 0, (int) $request->get_param( 'target_page' ) );
		$result = \GFAPI::submit_form( (int) $form['id'], $values, array(), $target, $source );
		if ( is_wp_error( $result ) ) {
			return new \WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => 400 ) );
		}

		// "Embed URL" of the entry: the frontend page the form was sent from, not this REST endpoint.
		// «Embed URL» записи: страница фронтенда, с которой отправили форму, а не этот REST-эндпоинт.
		$source_url = esc_url_raw( (string) $request->get_param( 'source_url' ) );
		// Only URLs of our own frontend — otherwise anyone could plant an arbitrary link in the entry.
		// Только адреса нашего фронтенда — иначе в запись можно подложить произвольную ссылку.
		$front_host = wp_parse_url( headless()->settings->frontend_url(), PHP_URL_HOST );
		if ( ! $front_host || wp_parse_url( $source_url, PHP_URL_HOST ) !== $front_host ) {
			$source_url = '';
		}
		if ( $source_url && ! empty( $result['entry_id'] ) ) {
			\GFAPI::update_entry_property( (int) $result['entry_id'], 'source_url', $source_url );
		}

		$messages = array();
		foreach ( (array) ( $result['validation_messages'] ?? array() ) as $field_id => $message ) {
			$messages[ (string) $field_id ] = wp_strip_all_tags( (string) $message );
		}

		$confirmation = array(
			'type'    => 'message',
			'message' => '',
			'url'     => null,
		);
		if ( ! empty( $result['confirmation_redirect'] ) ) {
			$confirmation = array(
				'type'    => 'redirect',
				'message' => '',
				'url'     => (string) $result['confirmation_redirect'],
			);
		} elseif ( ! empty( $result['confirmation_message'] ) ) {
			// GF wraps the message in its markup + scripts — keep only the text/HTML of the message.
			// GF оборачивает сообщение в свою разметку + скрипты — оставляем только текст/HTML сообщения.
			$message                 = preg_replace( '#<script\b[^>]*>.*?</script>#is', '', (string) $result['confirmation_message'] );
			$confirmation['message'] = wp_kses_post( $message );
		}

		return rest_ensure_response(
			array(
				'is_valid'            => (bool) ( $result['is_valid'] ?? false ),
				'validation_messages' => (object) $messages,
				'confirmation'        => $confirmation,
				'entry_id'            => $result['entry_id'] ?? null,
				// Page GF wants to show next (on errors — the page with the first error).
				// Страница, которую GF хочет показать следующей (при ошибках — страница с первой ошибкой).
				'page_number'         => (int) ( $result['page_number'] ?? 0 ),
			)
		);
	}
}
