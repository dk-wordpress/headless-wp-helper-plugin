<?php

namespace Headless\Module;

use Headless\Support\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Comments honoring Settings → Discussion. All the logic (open/closed, closing old posts, threading,
 * paging, order, avatars, moderation, flood, required name/email, registration) is done by WordPress
 * core functions — the frontend only renders. Product reviews (WooCommerce) go through the same route.
 *
 * REST:
 *   GET  /headless/v1/comments/{post_id}?cpage=N → thread (see thread())
 *   POST /headless/v1/comments → { id, approved }
 *        body: post, parent, author, email, url, content, author_ip, user_agent, rating (1–5, reviews)
 * GraphQL:
 *   query    { headlessComments(postId: 1, page: 2) { open count page totalPages settings { … } comments { … } } }
 *   mutation { headlessSubmitComment(input: { post: 1, content: "…" }) { id approved } }
 *
 * Why not core /wp/v2/comments: it ignores close_comments_for_old_posts, paging rules and avatar
 * settings, and anonymous POST is disabled. Comments are always submitted as a guest.
 *
 * Комментарии с учётом Настройки → Обсуждение. Вся логика (открыты/закрыты, закрытие для старых записей,
 * вложенность, страницы, порядок, аватары, модерация, флуд, обязательные имя/email, регистрация) выполняется
 * функциями ядра WordPress — фронтенд только рисует. Отзывы о товарах (WooCommerce) идут через тот же маршрут.
 *
 * Почему не ядро /wp/v2/comments: оно игнорирует close_comments_for_old_posts, правила разбивки на страницы
 * и настройки аватаров, а анонимный POST там выключен. Комментарии всегда отправляются от имени гостя.
 */
class Comments extends Module {

	/** What a theme's wp_list_comments() shows (not block editor notes, not WooCommerce reviews). */
	/** То, что показывает wp_list_comments() темы (не заметки блочного редактора и не отзывы WooCommerce). */
	const TYPES = array( 'comment', 'pingback', 'trackback' );

	public static function id(): string {
		return 'comments';
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_action( 'graphql_register_types', array( $this, 'graphql' ) );
	}

	// ─────────────────────────────────────────────────────────────
	// Thread: settings + one page of comments, flat, in display order, with depth.
	// Ветка: настройки + одна страница комментариев, плоским списком, в порядке показа, с глубиной.
	// ─────────────────────────────────────────────────────────────

	/** @return array|null null — no such published post. / null — нет такой опубликованной записи. */
	/**
	 * Disable Comments plugin settings for a post: null — comments aren't disabled by it.
	 * Настройки плагина Disable Comments для записи: null — плагин комментарии не выключал.
	 *
	 * @return array{show_existing: bool}|null
	 */
	public static function disabled_by_plugin( \WP_Post $post ): ?array {
		if ( ! class_exists( 'Disable_Comments' ) ) {
			return null;
		}
		$options    = (array) get_option( 'disable_comments_options', array() );
		$everywhere = ! empty( $options['remove_everywhere'] );
		$types      = (array) \Disable_Comments::get_instance()->get_disabled_post_types();
		if ( ! $everywhere && ! in_array( $post->post_type, $types, true ) ) {
			return null;
		}
		return array( 'show_existing' => ! empty( $options['show_existing_comments'] ) );
	}

	public function thread( int $post_id, int $cpage = 0 ): ?array {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status || post_password_required( $post ) ) {
			return null;
		}
		// Disable Comments: comments off for this post type → no section at all, unless the plugin is set
		// to "show existing comments" (then they're shown read-only, the form is closed).
		// Disable Comments: комментарии выключены для этого типа → секции нет вовсе, если только плагин не
		// настроен «показывать существующие» (тогда они видны только для чтения, форма закрыта).
		$disabled = self::disabled_by_plugin( $post );
		if ( $disabled && ! $disabled['show_existing'] ) {
			return null;
		}

		$threaded  = (bool) get_option( 'thread_comments' );
		$max_depth = $threaded ? max( 1, (int) get_option( 'thread_comments_depth', 5 ) ) : 1;
		$paged     = (bool) get_option( 'page_comments' );
		$per_page  = $paged ? max( 1, (int) get_option( 'comments_per_page', 50 ) ) : 0;
		$desc      = 'desc' === get_option( 'comment_order' );
		$avatars   = (bool) get_option( 'show_avatars' );

		// Pages are counted by top-level comments when threading is on — as in comments_template().
		// При включённой вложенности страницы считаются по комментариям верхнего уровня — как в comments_template().
		$top_args = array(
			'post_id'  => $post_id,
			'status'   => 'approve',
			'type__in' => self::TYPES,
			'count'    => true,
		);
		if ( $threaded ) {
			$top_args['parent'] = 0;
		}
		$total_pages = $paged ? max( 1, (int) ceil( (int) get_comments( $top_args ) / $per_page ) ) : 1;

		// No page in the URL → default_comments_page: "newest" = last page, "oldest" = first.
		// Страницы нет в URL → default_comments_page: "newest" = последняя страница, "oldest" = первая.
		if ( $cpage < 1 ) {
			$cpage = ( $paged && 'newest' === get_option( 'default_comments_page' ) ) ? $total_pages : 1;
		}
		$cpage = min( $cpage, $total_pages );

		$query = array(
			'post_id'      => $post_id,
			'status'       => 'approve',
			'type__in'     => self::TYPES,
			'orderby'      => 'comment_date_gmt',
			'order'        => 'ASC',
			'hierarchical' => $threaded ? 'threaded' : false,
		);
		if ( $paged ) {
			// Pages always go oldest → newest; comment_order only flips the order inside a page.
			// Страницы всегда идут от старых к новым; comment_order меняет порядок только внутри страницы.
			$query['number'] = $per_page;
			$query['offset'] = ( $cpage - 1 ) * $per_page;
		}
		$top = get_comments( $query );

		$flat = array();
		$walk = function ( array $comments, int $depth ) use ( &$walk, &$flat, $max_depth, $avatars, $desc, $threaded ) {
			foreach ( $desc ? array_reverse( $comments ) : $comments as $comment ) {
				$flat[] = $this->item( $comment, min( $depth, $max_depth ), $avatars );
				if ( ! $threaded ) {
					continue; // without threading every comment is already in the flat list / без вложенности каждый комментарий уже в плоском списке
				}
				$children = $comment->get_children(
					array(
						'status'       => 'approve',
						'type__in'     => self::TYPES,
						'hierarchical' => 'threaded',
						'orderby'      => 'comment_date_gmt',
						'order'        => 'ASC',
					)
				);
				// Replies deeper than thread_comments_depth stay at the last level (like Walker_Comment).
				// Ответы глубже thread_comments_depth остаются на последнем уровне (как в Walker_Comment).
				if ( $children ) {
					$walk( $children, $depth + 1 );
				}
			}
		};
		$walk( $top, 1 );

		$is_product = self::is_product( $post );

		return array(
			// comments_open() applies close_comments_for_old_posts via the comments_open filter.
			// comments_open() применяет close_comments_for_old_posts через фильтр comments_open.
			'open'        => ! $disabled && comments_open( $post ) && post_type_supports( $post->post_type, 'comments' ),
			'count'       => (int) get_comments(
				array(
					'post_id'  => $post_id,
					'status'   => 'approve',
					'type__in' => self::TYPES,
					'count'    => true,
				)
			),
			'page'        => $cpage,
			'total_pages' => $total_pages,
			'settings'    => array(
				'require_name_email'     => (bool) get_option( 'require_name_email' ),
				'registration'           => (bool) get_option( 'comment_registration' ),
				'threaded'               => $threaded,
				'max_depth'              => $max_depth,
				'show_avatars'           => $avatars,
				'cookies_opt_in'         => (bool) get_option( 'show_comments_cookies_opt_in' ),
				'login_url'              => wp_login_url( get_permalink( $post ) ),
				// WooCommerce → Settings → Products → Reviews (only meaningful for products).
				// WooCommerce → Настройки → Товары → Отзывы (имеет смысл только для товаров).
				'review_rating_enabled'  => $is_product && 'yes' === get_option( 'woocommerce_enable_review_rating', 'yes' ),
				'review_rating_required' => $is_product && 'yes' === get_option( 'woocommerce_review_rating_required', 'yes' ),
				'review_verified_only'   => $is_product && 'yes' === get_option( 'woocommerce_review_rating_verification_required', 'no' ),
			),
			'comments'    => $flat,
		);
	}

	private function item( \WP_Comment $comment, int $depth, bool $avatars ): array {
		return array(
			'id'         => (int) $comment->comment_ID,
			'parent'     => (int) $comment->comment_parent,
			'depth'      => $depth,
			'author'     => get_comment_author( $comment ),
			'author_url' => get_comment_author_url( $comment ) ? get_comment_author_url( $comment ) : null,
			'date'       => mysql_to_rfc3339( $comment->comment_date_gmt ),
			// comment_text filters: wpautop, make_clickable, wptexturize, kses…
			// Фильтры comment_text: wpautop, make_clickable, wptexturize, kses…
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook / хук ядра.
			'content'    => apply_filters( 'comment_text', get_comment_text( $comment ), $comment, array() ),
			// Respects avatar_default and avatar_rating.
			// Учитывает avatar_default и avatar_rating.
			'avatar'     => $avatars ? get_avatar_url( $comment, array( 'size' => 96 ) ) : null,
		);
	}

	public static function is_product( $post ): bool {
		return $post instanceof \WP_Post && 'product' === $post->post_type && function_exists( 'wc_get_product' );
	}

	// ─────────────────────────────────────────────────────────────
	// Submit: wp_handle_comment_submission() — what wp-comments-post.php does.
	// Отправка: wp_handle_comment_submission() — то же, что делает wp-comments-post.php.
	// ─────────────────────────────────────────────────────────────

	/**
	 * Product review checks WooCommerce does with wp_die() in its own form handler — here as WP_Error.
	 *
	 * Проверки отзыва о товаре, которые WooCommerce делает через wp_die() в своём обработчике формы, — здесь как WP_Error.
	 *
	 * @return true|\WP_Error
	 */
	private function check_review( int $rating ) {
		// "Reviews can only be left by verified owners": a guest can't be a verified owner.
		// «Отзывы могут оставлять только подтверждённые покупатели»: гость не может быть подтверждённым покупателем.
		if ( 'yes' === get_option( 'woocommerce_review_rating_verification_required', 'no' ) ) {
			return new \WP_Error( 'review_verified_only', __( 'Only logged in customers who have purchased this product may leave a review.', 'dk-headless' ), array( 'status' => 403 ) );
		}
		$ratings_on = 'yes' === get_option( 'woocommerce_enable_review_rating', 'yes' );
		if ( $ratings_on && 'yes' === get_option( 'woocommerce_review_rating_required', 'yes' ) && ( $rating < 1 || $rating > 5 ) ) {
			return new \WP_Error( 'review_rating_required', __( 'Please rate the product.', 'dk-headless' ), array( 'status' => 400 ) );
		}
		return true;
	}

	/** @return array|\WP_Error { id, approved } */
	/** Возвращает { id, approved } или WP_Error. */
	public function submit( array $input ) {
		// The request is authenticated as the frontend's API user — the commenter is a guest.
		// Запрос авторизован как API-пользователь фронтенда — а комментатор гость.
		wp_set_current_user( 0 );

		$post   = get_post( (int) ( $input['post'] ?? 0 ) );
		$rating = (int) ( $input['rating'] ?? 0 );
		if ( self::is_product( $post ) ) {
			$check = $this->check_review( $rating );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			// WooCommerce reads the classic form fields from $_POST:
			// - WC_Comments::update_comment_type (preprocess_comment) → comment_type = review,
			// - WC_Comments::add_comment_rating (comment_post) → meta "rating".
			// Both check $_POST['comment_post_ID'] to know it's a product.
			// WooCommerce читает поля классической формы из $_POST:
			// - WC_Comments::update_comment_type (preprocess_comment) → comment_type = review,
			// - WC_Comments::add_comment_rating (comment_post) → мета "rating".
			// Оба смотрят $_POST['comment_post_ID'], чтобы понять, что это товар.
			// phpcs:disable WordPress.Security.NonceVerification
			$_POST['comment_post_ID'] = $post->ID;
			if ( $rating >= 1 && $rating <= 5 ) {
				$_POST['rating'] = $rating;
			}
			// phpcs:enable
		}

		// Real visitor IP / UA from the frontend: flood control and spam checks rely on them.
		// Реальные IP / UA посетителя от фронтенда: на них опираются защита от флуда и проверка на спам.
		$ip = Api::visitor_ip( $input['author_ip'] ?? '' );
		if ( $ip ) {
			add_filter( 'pre_comment_user_ip', static fn() => $ip );
		}
		$ua = substr( (string) ( $input['user_agent'] ?? '' ), 0, 254 );
		if ( $ua ) {
			add_filter( 'pre_comment_user_agent', static fn() => $ua );
		}

		$comment = wp_handle_comment_submission(
			array(
				'comment_post_ID' => (int) ( $input['post'] ?? 0 ),
				'comment_parent'  => (int) ( $input['parent'] ?? 0 ),
				'author'          => (string) ( $input['author'] ?? '' ),
				'email'           => (string) ( $input['email'] ?? '' ),
				'url'             => (string) ( $input['url'] ?? '' ),
				'comment'         => (string) ( $input['content'] ?? '' ),
			)
		);
		if ( is_wp_error( $comment ) ) {
			return $comment;
		}

		return array(
			'id'       => (int) $comment->comment_ID,
			// '1' — published right away; '0' — waiting for moderation; 'spam' — filtered.
			// '1' — опубликован сразу; '0' — ждёт модерации; 'spam' — отфильтрован.
			'approved' => '1' === (string) $comment->comment_approved,
		);
	}

	// ─────────────────────────────────────────────────────────────
	// REST
	// REST-маршруты
	// ─────────────────────────────────────────────────────────────

	public function routes(): void {
		register_rest_route(
			Api::NS,
			'/comments/(?P<post_id>\d+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rest_get' ),
				'permission_callback' => Api::frontend_only( 'comments' ),
				'args'                => array(
					'cpage' => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					),
				),
			)
		);
		register_rest_route(
			Api::NS,
			'/comments',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_post' ),
				'permission_callback' => Api::frontend_only( 'comments' ),
			)
		);
	}

	public function rest_get( \WP_REST_Request $request ) {
		$thread = $this->thread( (int) $request['post_id'], (int) $request['cpage'] );
		return null === $thread
			? new \WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.', 'dk-headless' ), array( 'status' => 404 ) )
			: rest_ensure_response( $thread );
	}

	public function rest_post( \WP_REST_Request $request ) {
		$result = $this->submit( $request->get_params() );
		// Core uses 200 for some errors (require_name_email — meant for wp_die()); REST needs 4xx.
		// Ядро ставит 200 некоторым ошибкам (require_name_email — рассчитано на wp_die()); REST нужен 4xx.
		return is_wp_error( $result ) ? Api::rest_error( $result ) : rest_ensure_response( $result );
	}

	// ─────────────────────────────────────────────────────────────
	// WPGraphQL
	// Схема WPGraphQL
	// ─────────────────────────────────────────────────────────────

	public function graphql(): void {
		register_graphql_object_type(
			'HeadlessDiscussionSettings',
			array(
				'description' => 'Settings → Discussion that matter to the frontend.',
				'fields'      => array(
					'requireNameEmail'     => array( 'type' => 'Boolean' ),
					'registration'         => array( 'type' => 'Boolean' ),
					'threaded'             => array( 'type' => 'Boolean' ),
					'maxDepth'             => array( 'type' => 'Int' ),
					'showAvatars'          => array( 'type' => 'Boolean' ),
					'cookiesOptIn'         => array( 'type' => 'Boolean' ),
					'loginUrl'             => array( 'type' => 'String' ),
					'reviewRatingEnabled'  => array( 'type' => 'Boolean' ),
					'reviewRatingRequired' => array( 'type' => 'Boolean' ),
					'reviewVerifiedOnly'   => array( 'type' => 'Boolean' ),
				),
			)
		);
		register_graphql_object_type(
			'HeadlessComment',
			array(
				'fields' => array(
					'id'        => array( 'type' => 'Int' ),
					'parent'    => array( 'type' => 'Int' ),
					'depth'     => array( 'type' => 'Int' ),
					'author'    => array( 'type' => 'String' ),
					'authorUrl' => array( 'type' => 'String' ),
					'date'      => array( 'type' => 'String' ),
					'content'   => array( 'type' => 'String' ),
					'avatar'    => array( 'type' => 'String' ),
				),
			)
		);
		register_graphql_object_type(
			'HeadlessComments',
			array(
				'fields' => array(
					'open'       => array( 'type' => 'Boolean' ),
					'count'      => array( 'type' => 'Int' ),
					'page'       => array( 'type' => 'Int' ),
					'totalPages' => array( 'type' => 'Int' ),
					'settings'   => array( 'type' => 'HeadlessDiscussionSettings' ),
					'comments'   => array( 'type' => array( 'list_of' => 'HeadlessComment' ) ),
				),
			)
		);

		register_graphql_field(
			'RootQuery',
			'headlessComments',
			array(
				'type'    => 'HeadlessComments',
				'args'    => array(
					'postId' => array( 'type' => array( 'non_null' => 'Int' ) ),
					'page'   => array( 'type' => 'Int' ),
				),
				'resolve' => function ( $root, array $args ) {
					Api::assert_frontend( 'comments' );
					$thread = $this->thread( (int) $args['postId'], (int) ( $args['page'] ?? 0 ) );
					return null === $thread ? null : Api::camel( $thread );
				},
			)
		);

		register_graphql_mutation(
			'headlessSubmitComment',
			array(
				'inputFields'         => array(
					'post'      => array( 'type' => array( 'non_null' => 'Int' ) ),
					'parent'    => array( 'type' => 'Int' ),
					'author'    => array( 'type' => 'String' ),
					'email'     => array( 'type' => 'String' ),
					'url'       => array( 'type' => 'String' ),
					'content'   => array( 'type' => array( 'non_null' => 'String' ) ),
					'authorIp'  => array( 'type' => 'String' ),
					'userAgent' => array( 'type' => 'String' ),
					'rating'    => array( 'type' => 'Int' ),
				),
				'outputFields'        => array(
					'id'       => array( 'type' => 'Int' ),
					'approved' => array( 'type' => 'Boolean' ),
				),
				'mutateAndGetPayload' => function ( array $input ) {
					Api::assert_frontend( 'comments' );
					$result = $this->submit(
						array(
							'post'       => $input['post'],
							'parent'     => $input['parent'] ?? 0,
							'author'     => $input['author'] ?? '',
							'email'      => $input['email'] ?? '',
							'url'        => $input['url'] ?? '',
							'content'    => $input['content'],
							'author_ip'  => $input['authorIp'] ?? '',
							'user_agent' => $input['userAgent'] ?? '',
							'rating'     => $input['rating'] ?? 0,
						)
					);
					if ( is_wp_error( $result ) ) {
						// Already human-readable (and translated) — the frontend shows it.
						// Уже человекочитаемое (и переведённое) — фронтенд показывает как есть.
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- GraphQL error JSON, not HTML / JSON-ответ GraphQL, не HTML.
						throw new \GraphQL\Error\UserError( wp_strip_all_tags( $result->get_error_message() ) );
					}
					return $result;
				},
			)
		);
	}
}
