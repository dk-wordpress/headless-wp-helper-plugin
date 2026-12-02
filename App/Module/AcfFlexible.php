<?php

namespace Headless\Module;

defined( 'ABSPATH' ) || exit;

/**
 * ACF Flexible Content → page sections for the frontend.
 *
 * Every flexible_content field of a post/page/product becomes a list of sections:
 *   [ { "field": "sections", "layout": "hero", "data": { "title": "…", "image": { url, alt, width, height } } }, … ]
 * REST: the "headless_sections" field (request it via _fields); GraphQL: headlessSections (a JSON string).
 * Values are normalized so the frontend never deals with ACF return formats: images/files (id or array) →
 * { url, alt, width, height }, post objects/relationships → { id, title, url, type }, terms → { id, name, url },
 * nested repeaters/groups recursively. Like the_field()/have_rows() in a PHP template — but as data.
 *
 * ACF Flexible Content → секции страницы для фронтенда.
 * Каждое поле flexible_content записи/страницы/товара — список секций (layout + данные).
 * Значения нормализованы, чтобы фронт не зависел от «формата возврата» ACF: картинки/файлы (id или массив) →
 * { url, alt, width, height }, записи/связи → { id, title, url, type }, термины → { id, name, url },
 * вложенные repeater/group — рекурсивно. Как the_field()/have_rows() в PHP-шаблоне, только данными.
 */
class AcfFlexible extends Module {

	public static function id(): string {
		return 'acfFlexible';
	}

	public static function requires(): array {
		return array( 'Advanced Custom Fields PRO' );
	}

	/**
	 * Always on, even without ACF: the GraphQL field must exist in the schema (otherwise the frontend's query
	 * would fail as a whole) — it just returns "[]".
	 * Включён всегда, даже без ACF: поле GraphQL должно быть в схеме (иначе запрос фронта упадёт целиком) —
	 * просто вернёт "[]".
	 */
	public static function is_available(): bool {
		return true;
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'rest' ) );
		add_action( 'graphql_register_types', array( $this, 'graphql' ) );
	}

	public function rest(): void {
		foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
			register_rest_field(
				$type,
				'headless_sections',
				array(
					'get_callback' => static fn( $post ) => self::sections( (int) $post['id'] ),
					'schema'       => array(
						'description' => 'ACF Flexible Content sections.',
						'type'        => 'array',
						'context'     => array( 'view' ),
					),
				)
			);
		}
	}

	public function graphql(): void {
		foreach ( array( 'Page', 'Post' ) as $type ) {
			register_graphql_field(
				$type,
				'headlessSections',
				array(
					'type'        => 'String',
					'description' => 'ACF Flexible Content sections as JSON.',
					'resolve'     => static fn( $post ) => wp_json_encode( self::sections( (int) $post->ID ) ), // WPGraphQL model: ID = database id / ID — id в базе
				)
			);
		}
	}

	/** Sections of every flexible_content field of a post, in field order. / Секции всех flexible-полей записи. */
	public static function sections( int $post_id ): array {
		if ( ! function_exists( 'get_field_objects' ) ) {
			return array();
		}
		$objects = get_field_objects( $post_id );
		if ( ! $objects ) {
			return array();
		}
		$sections = array();
		foreach ( $objects as $field ) {
			if ( 'flexible_content' !== $field['type'] || empty( $field['value'] ) || ! is_array( $field['value'] ) ) {
				continue;
			}
			$layouts = array();
			foreach ( (array) $field['layouts'] as $layout ) {
				$layouts[ $layout['name'] ] = (array) $layout['sub_fields'];
			}
			foreach ( $field['value'] as $row ) {
				$name = (string) ( $row['acf_fc_layout'] ?? '' );
				unset( $row['acf_fc_layout'] );
				$sections[] = array(
					'field'  => $field['name'],
					'layout' => $name,
					'data'   => self::normalize_row( (array) $row, $layouts[ $name ] ?? array() ),
				);
			}
		}
		return $sections;
	}

	/** @param array $sub_fields ACF sub field definitions. */
	private static function normalize_row( array $row, array $sub_fields ): array {
		$types = array();
		foreach ( $sub_fields as $sub ) {
			$types[ $sub['name'] ] = $sub;
		}
		$out = array();
		foreach ( $row as $key => $value ) {
			$out[ $key ] = self::normalize( $value, $types[ $key ] ?? array() );
		}
		return $out;
	}

	/**
	 * @param mixed $value Formatted ACF value.
	 * @param array $field Field definition.
	 * @return mixed
	 */
	private static function normalize( $value, array $field ) {
		$type = $field['type'] ?? '';
		switch ( $type ) {
			case 'image':
			case 'file':
				return self::media( $value );
			case 'gallery':
				return array_values( array_filter( array_map( array( self::class, 'media' ), (array) $value ) ) );
			case 'post_object':
			case 'relationship':
			case 'page_link':
				if ( is_array( $value ) && ! isset( $value['ID'] ) ) {
					return array_values( array_filter( array_map( array( self::class, 'post_ref' ), $value ) ) );
				}
				return self::post_ref( $value );
			case 'taxonomy':
				$terms = is_array( $value ) ? $value : array( $value );
				return array_values( array_filter( array_map( array( self::class, 'term_ref' ), $terms ) ) );
			case 'repeater':
				return array_map( static fn( $r ) => self::normalize_row( (array) $r, (array) ( $field['sub_fields'] ?? array() ) ), (array) $value );
			case 'group':
				return self::normalize_row( (array) $value, (array) ( $field['sub_fields'] ?? array() ) );
			case 'true_false':
				return (bool) $value;
			case 'number':
			case 'range':
				return '' === $value || null === $value ? null : 0 + $value;
		}
		return $value;
	}

	/** @param mixed $value Attachment id, array or URL. */
	private static function media( $value ): ?array {
		$id = is_array( $value ) ? (int) ( $value['ID'] ?? $value['id'] ?? 0 ) : ( is_numeric( $value ) ? (int) $value : 0 );
		if ( ! $id ) {
			return is_string( $value ) && '' !== $value ? array( 'url' => $value ) : null;
		}
		$src = wp_get_attachment_image_src( $id, 'full' );
		return array(
			'url'    => $src ? $src[0] : (string) wp_get_attachment_url( $id ),
			'alt'    => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'width'  => $src ? (int) $src[1] : null,
			'height' => $src ? (int) $src[2] : null,
			'mime'   => (string) get_post_mime_type( $id ),
		);
	}

	/** @param mixed $value WP_Post, id or URL. */
	private static function post_ref( $value ): ?array {
		// Empty field: get_post( '' ) would return the CURRENT global post — not what the editor meant.
		// Пустое поле: get_post( '' ) вернул бы ТЕКУЩУЮ глобальную запись — не то, что имел в виду редактор.
		if ( empty( $value ) ) {
			return null;
		}
		if ( is_string( $value ) && ! is_numeric( $value ) ) {
			return array( 'url' => $value );
		}
		$post = get_post( $value );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return null;
		}
		return array(
			'id'    => $post->ID,
			'title' => html_entity_decode( get_the_title( $post ), ENT_QUOTES ),
			'url'   => (string) get_permalink( $post ),
			'type'  => $post->post_type,
		);
	}

	/** @param mixed $value WP_Term or id. */
	private static function term_ref( $value ): ?array {
		$term = $value instanceof \WP_Term ? $value : get_term( (int) $value );
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}
		return array(
			'id'   => $term->term_id,
			'name' => $term->name,
			'url'  => (string) get_term_link( $term ),
		);
	}
}
