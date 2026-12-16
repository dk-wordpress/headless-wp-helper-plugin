<?php

namespace Headless\Module;

use Headless\Support\Api;

defined( 'ABSPATH' ) || exit;

/**
 * On-demand revalidation: when content changes in WordPress, tells the Next.js frontend which
 * cache tags to drop — POST {frontend}/api/revalidate { tags: [...] } with the header X-Headless-Secret.
 * The frontend calls revalidateTag() for each, so an edit shows up on the next page view.
 *
 * Tags (must match cacheTag() calls in the frontend):
 *   wp            everything from WordPress (and "reset all")
 *   wp-settings   site title, reading settings, ACF options
 *   wp-menus      navigation menus
 *   wp-content    posts, pages, terms, sitemaps
 *   comments-{id} comment thread of a post / reviews of a product
 *   woo           WooCommerce catalog, widgets, checkout settings
 *   product-{slug} one product page
 *   gf-{id}       a Gravity Forms form schema
 *
 * Tags of one request are collected and sent once, on shutdown (saving a post fires many hooks).
 *
 * Ревалидация по требованию: когда в WordPress меняется контент, сообщаем Next.js-фронтенду,
 * какие теги кэша сбросить — POST {frontend}/api/revalidate { tags: [...] } с заголовком X-Headless-Secret.
 * Фронтенд вызывает revalidateTag() для каждого, и правка видна при следующем открытии страницы.
 *
 * Теги (должны совпадать с вызовами cacheTag() во фронтенде):
 *   wp            всё из WordPress (и «сбросить всё»)
 *   wp-settings   название сайта, настройки чтения, опции ACF
 *   wp-menus      навигационные меню
 *   wp-content    записи, страницы, термины, карты сайта
 *   comments-{id} ветка комментариев записи / отзывы товара
 *   woo           каталог WooCommerce, виджеты, настройки checkout
 *   product-{slug} страница одного товара
 *   gf-{id}       схема формы Gravity Forms
 *
 * Теги одного запроса собираются и отправляются один раз, на shutdown (сохранение записи вызывает много хуков).
 */
class Revalidate extends Module {

	/** Last webhook call, shown on the settings page. */
	/** Последний вызов вебхука, показывается на странице настроек. */
	const LOG_OPTION = 'headless_revalidate_log';

	/** Options that change what every page shows → drop all WordPress data. */
	/** Опции, меняющие то, что показывает каждая страница → сбрасываем все данные WordPress. */
	/**
	 * Cache tag vocabulary — the same as src/lib/cache-tags.ts on the frontend (a test checks they match).
	 * Словарь кэш-тегов — тот же, что src/lib/cache-tags.ts на фронте (совпадение проверяет тест).
	 */
	const TAGS         = array( 'wp', 'wp-settings', 'wp-menus', 'wp-content', 'woo' );
	const TAG_PATTERNS = array( 'comments-{id}', 'product-{slug}', 'gf-{id}' );

	/** Retry hook and attempts for a failed webhook. / Хук и число попыток повтора неудачного вебхука. */
	const RETRY_HOOK   = 'headless_revalidate_retry';
	const MAX_ATTEMPTS = 3;

	/**
	 * WooCommerce options that change what the storefront shows. WC also writes dozens of internal
	 * options at runtime (wc-admin, onboarding, tracker) — they must not flush the catalog.
	 *
	 * Опции WooCommerce, меняющие витрину. WC пишет и десятки служебных опций (wc-admin, онбординг,
	 * трекер) — они не должны сбрасывать каталог. Список расширяется фильтром headless_revalidate_woo_options.
	 */
	const WOO_OPTIONS = array(
		'woocommerce_currency',
		'woocommerce_currency_pos',
		'woocommerce_price_thousand_sep',
		'woocommerce_price_decimal_sep',
		'woocommerce_price_num_decimals',
		'woocommerce_shop_page_id',
		'woocommerce_permalinks',
		'woocommerce_default_country',
		'woocommerce_allowed_countries',
		'woocommerce_specific_allowed_countries',
		'woocommerce_ship_to_countries',
		'woocommerce_specific_ship_to_countries',
		'woocommerce_enable_reviews',
		'woocommerce_enable_review_rating',
		'woocommerce_review_rating_required',
		'woocommerce_hide_out_of_stock_items',
		'woocommerce_stock_format',
		'woocommerce_calc_taxes',
		'woocommerce_prices_include_tax',
		'woocommerce_tax_display_shop',
		'woocommerce_price_display_suffix',
		'woocommerce_enable_coupons',
		'woocommerce_enable_guest_checkout',
		'woocommerce_enable_checkout_login_reminder',
		'woocommerce_ship_to_destination',
		'woocommerce_catalog_columns',
		'woocommerce_catalog_rows',
		'woocommerce_default_catalog_orderby',
		'woocommerce_placeholder_image',
	);

	/**
	 * Yoast options that change the frontend (titles, descriptions, schema, social). Other wpseo* options
	 * (wpseo_ms, tracking, premium, integrations) are housekeeping — they used to drop the whole site.
	 *
	 * Опции Yoast, меняющие фронт (заголовки, описания, schema, соцсети). Прочие wpseo* (wpseo_ms, трекинг,
	 * premium, интеграции) — служебные, а раньше сбрасывали весь сайт.
	 */
	const YOAST_OPTIONS = array( 'wpseo_titles', 'wpseo_social' );

	/**
	 * Keys of the main `wpseo` option the frontend depends on. Yoast writes this option by itself all the time
	 * (indexing state, last_known_*, notices, integration tokens, onboarding) — any such write used to send
	 * the `wp` tag, i.e. "the whole site is stale".
	 *
	 * Ключи основной опции `wpseo`, от которых зависит фронт. Yoast сам постоянно пишет в эту опцию
	 * (состояние индексации, last_known_*, уведомления, токены интеграций, онбординг) — и каждая такая запись
	 * отправляла тег `wp`, то есть «весь сайт устарел».
	 */
	const YOAST_FRONTEND_KEYS = array(
		'enable_xml_sitemap',
		'enable_schema',
		'enable_llms_txt',
		'enable_headless_rest_endpoints',
		'baiduverify',
		'googleverify',
		'msverify',
		'yandexverify',
		'ahrefsverify',
		'deny_search_crawling',
		'deny_wp_json_crawling',
		'deny_adsbot_crawling',
		'deny_ccbot_crawling',
		'deny_google_extended_crawling',
		'deny_gptbot_crawling',
	);

	/**
	 * Did a frontend-relevant key of the `wpseo` option change?
	 * Изменился ли ключ опции `wpseo`, важный для фронта?
	 *
	 * @param mixed $old_value
	 * @param mixed $value
	 */
	public static function yoast_frontend_changed( $old_value, $value ): bool {
		$old_value = is_array( $old_value ) ? $old_value : array();
		$value     = is_array( $value ) ? $value : array();
		foreach ( self::YOAST_FRONTEND_KEYS as $key ) {
			if ( ( $old_value[ $key ] ?? null ) !== ( $value[ $key ] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	const SITE_OPTIONS = array(
		'blogname',
		'disable_comments_options', // Disable Comments plugin / плагин Disable Comments
		'disable_comments_post_types',
		'scporder_options', // ordering plugins / плагины сортировки
		'cpto_options',
		'tto_options',
		'yikes_simple_taxonomy_ordering_options',
		'cptui_post_types', // CPT UI: types/taxonomies changed → URL bases changed / CPT UI: сменились типы → сменились адреса
		'cptui_taxonomies',
		'blogdescription',
		'site_icon',
		'WPLANG',
		'timezone_string',
		'gmt_offset',
		'date_format',
		'time_format',
		'start_of_week',
		'show_on_front',
		'page_on_front',
		'page_for_posts',
		'posts_per_page',
		'blog_public',
		'sticky_posts',
		'wp_page_for_privacy_policy',
		'permalink_structure',
		'category_base',
		'tag_base',
		'default_comment_status',
		'require_name_email',
		'comment_registration',
		'close_comments_for_old_posts',
		'close_comments_days_old',
		'show_comments_cookies_opt_in',
		'thread_comments',
		'thread_comments_depth',
		'page_comments',
		'comments_per_page',
		'default_comments_page',
		'comment_order',
		'show_avatars',
		'avatar_rating',
		'avatar_default',
	);

	/**
	 * @var array<string, true> Tags collected during this request.
	 *
	 * Теги, собранные за этот запрос. Тег — ключ массива, поэтому дубликаты схлопываются сами.
	 */
	private $tags = array();

	/** @var string What triggered the first tag (for the log). / Что вызвало первый тег (для лога). */
	private $reason = '';

	public static function id(): string {
		return 'revalidate';
	}

	public function register(): void {
		// Posts, pages, products, any public post type.
		// Записи, страницы, товары, любой публичный тип записей.
		// The last add_action() argument (accepted_args) says how many arguments the callback receives (default 1).
		// Последний аргумент add_action() (accepted_args) — сколько аргументов получит колбэк (по умолчанию 1).
		add_action( 'transition_post_status', array( $this, 'on_post_status' ), 10, 3 );
		add_action( 'post_updated', array( $this, 'on_post_updated' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'on_post_delete' ), 10, 2 );
		add_action( 'edit_attachment', array( $this, 'on_attachment' ) );

		// Terms: categories, tags, product categories/attributes.
		// Термины: рубрики, метки, категории/атрибуты товаров.
		add_action( 'created_term', array( $this, 'on_term' ), 10, 3 );
		add_action( 'edited_term', array( $this, 'on_term' ), 10, 3 );
		add_action( 'delete_term', array( $this, 'on_term' ), 10, 3 );

		// Menus and their locations.
		// Меню и их локации.
		add_action( 'wp_update_nav_menu', array( $this, 'on_menu' ) );
		add_action( 'wp_delete_nav_menu', array( $this, 'on_menu' ) );

		// Settings (Reading, Discussion, Permalinks, General, WooCommerce, Yoast, ACF options).
		// Настройки (Чтение, Обсуждение, Постоянные ссылки, Общие, WooCommerce, Yoast, опции ACF).
		// updated_option( $option, $old, $new ), added_option( $option, $new ) — значения нужны для опции Yoast `wpseo`.
		// updated_option( $option, $old, $new ), added_option( $option, $new ) — the values are needed for Yoast's `wpseo` option.
		add_action( 'updated_option', array( $this, 'on_option' ), 10, 3 );
		add_action( 'added_option', array( $this, 'on_added_option' ), 10, 2 );

		// Comments and product reviews.
		// Комментарии и отзывы о товарах.
		add_action( 'wp_insert_comment', array( $this, 'on_comment' ), 10, 2 );
		add_action( 'edit_comment', array( $this, 'on_comment' ), 10, 2 );
		add_action( 'deleted_comment', array( $this, 'on_comment' ), 10, 2 );
		add_action( 'transition_comment_status', array( $this, 'on_comment_status' ), 10, 3 );

		// WooCommerce: stock changes after an order, product saves from any screen.
		// WooCommerce: изменение остатков после заказа, сохранение товара с любого экрана.
		// Quantity changes on every order — only that product's page. The whole catalog ('woo') is dropped
		// only when the stock STATUS flips (in stock ↔ out of stock): that changes lists and filters.
		// Количество меняется с каждым заказом — сбрасываем только страницу товара. Весь каталог ('woo') —
		// лишь когда меняется СТАТУС наличия (есть ↔ нет): это влияет на списки и фильтры.
		add_action( 'woocommerce_product_set_stock', array( $this, 'on_stock' ) );
		add_action( 'woocommerce_variation_set_stock', array( $this, 'on_stock' ) );
		add_action( 'woocommerce_product_set_stock_status', array( $this, 'on_product' ) );
		add_action( 'woocommerce_variation_set_stock_status', array( $this, 'on_product' ) );
		add_action( 'woocommerce_update_product', array( $this, 'on_product' ) );

		// Gravity Forms.
		// Gravity Forms.
		add_action( 'gform_after_save_form', array( $this, 'on_form_saved' ) );
		foreach ( array( 'gform_post_form_trashed', 'gform_post_form_restored', 'gform_post_form_activated', 'gform_post_form_deactivated' ) as $hook ) {
			add_action( $hook, array( $this, 'on_form' ) );
		}

		// shutdown is the very last hook of a request: by then all tags are collected,
		// so the webhook is sent once instead of once per hook.
		// shutdown — самый последний хук запроса: к этому моменту все теги собраны,
		// поэтому вебхук уходит один раз, а не на каждый хук.
		// Redirection: a rule changed → the frontend proxy re-reads the rules (the webhook bumps its route epoch).
		// Redirection: правило изменилось → proxy фронта перечитывает правила (вебхук сбрасывает его кэши маршрутов).
		// Drag & drop reordering writes straight to the DB (no save_post) — the plugins' own hooks.
		// Перетаскивание пишет прямо в БД (без save_post) — используем собственные хуки плагинов.
		foreach ( array( 'scp_update_menu_order', 'scp_update_menu_order_tags', 'yikes_sto_taxonomy_order_updated' ) as $hook ) {
			add_action( $hook, array( $this, 'on_reorder' ) );
		}
		foreach ( array( 'redirection_redirect_updated', 'redirection_redirect_deleted' ) as $hook ) {
			add_action( $hook, array( $this, 'on_redirect' ) );
		}
		add_action( 'shutdown', array( $this, 'flush' ) );
		add_action( self::RETRY_HOOK, array( $this, 'retry' ), 10, 3 );
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	// ─────────────────────────────────────────────────────────────
	// Collecting tags
	// Сбор тегов
	// ─────────────────────────────────────────────────────────────

	/** Queue tags to send at the end of the request. */
	/** Ставим теги в очередь на отправку в конце запроса. */
	public function add( array $tags, string $reason ): void {
		foreach ( $tags as $tag ) {
			$this->tags[ $tag ] = true;
		}
		if ( '' === $this->reason ) {
			$this->reason = $reason;
		}
	}

	/** Cache tags of a post of any type. Empty for revisions, menu items and non-public types. */
	/** Теги кэша для записи любого типа. Пусто для ревизий, пунктов меню и непубличных типов. */
	public static function post_tags( \WP_Post $post ): array {
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return array();
		}
		if ( 'product_variation' === $post->post_type ) {
			$parent = get_post( $post->post_parent );
			return $parent ? self::post_tags( $parent ) : array( 'woo' );
		}
		if ( 'product' === $post->post_type ) {
			return array( 'woo', 'product-' . $post->post_name );
		}
		if ( 'nav_menu_item' === $post->post_type || ! is_post_type_viewable( $post->post_type ) ) {
			return array();
		}
		return array( 'wp-content' );
	}

	public function on_post_status( string $new_status, string $old_status, \WP_Post $post ): void {
		// Only what visitors could see before or can see now (drafts don't matter).
		// Только то, что посетители видели раньше или видят сейчас (черновики не важны).
		if ( 'publish' === $new_status || 'publish' === $old_status ) {
			$this->add( self::post_tags( $post ), "{$post->post_type} #{$post->ID}: {$old_status} → {$new_status}" );
		}
	}

	/** Slug changed → the page under the old URL must go too. */
	/** Сменился slug → страницу по старому URL тоже надо сбросить. */
	public function on_post_updated( int $id, \WP_Post $after, \WP_Post $before ): void {
		if ( 'publish' === $before->post_status && $before->post_name !== $after->post_name ) {
			$this->add( self::post_tags( $before ), "{$before->post_type} #{$id}: slug changed" );
		}
	}

	public function on_post_delete( int $id, $post ): void {
		if ( $post instanceof \WP_Post && 'publish' === $post->post_status ) {
			$this->add( self::post_tags( $post ), "{$post->post_type} #{$id}: deleted" );
		}
	}

	/** Alt text / caption of an image used in content. */
	/** Alt-текст / подпись изображения, используемого в контенте. */
	public function on_attachment( int $id ): void {
		$this->add( array( 'wp-content', 'woo' ), "attachment #{$id}: edited" );
	}

	public function on_term( int $term_id, int $tt_id, string $taxonomy ): void {
		if ( 'nav_menu' === $taxonomy ) {
			$this->add( array( 'wp-menus' ), "menu #{$term_id}" );
			return;
		}
		$woo = in_array( $taxonomy, array( 'product_cat', 'product_tag', 'product_brand' ), true ) || 0 === strpos( $taxonomy, 'pa_' );
		// A renamed category shows up in menus too.
		// Переименованная рубрика видна и в меню.
		$this->add( $woo ? array( 'woo', 'wp-menus' ) : array( 'wp-content', 'wp-menus' ), "{$taxonomy} #{$term_id}" );
	}

	public function on_menu( int $menu_id ): void {
		$this->add( array( 'wp-menus' ), "menu #{$menu_id}" );
	}

	/** @param mixed $value */
	public function on_added_option( string $option, $value = null ): void {
		$this->on_option( $option, array(), $value );
	}

	/**
	 * @param mixed $old_value
	 * @param mixed $value
	 */
	public function on_option( string $option, $old_value = null, $value = null ): void {
		if ( 'wpseo' === $option ) {
			if ( self::yoast_frontend_changed( $old_value, $value ) ) {
				$this->add( array( 'wp' ), 'option wpseo' );
			}
		} elseif ( in_array( $option, self::SITE_OPTIONS, true ) || in_array( $option, self::YOAST_OPTIONS, true ) ) {
			$this->add( array( 'wp' ), "option {$option}" );
		} elseif ( 0 === strpos( $option, 'theme_mods_' ) ) {
			$this->add( array( 'wp-menus' ), 'menu locations' ); // nav_menu_locations live in theme mods / nav_menu_locations хранятся в theme mods
		} elseif ( 0 === strpos( $option, 'options_' ) ) {
			$this->add( array( 'wp-settings' ), "ACF option {$option}" );
		} elseif ( in_array( $option, (array) apply_filters( 'headless_revalidate_woo_options', self::WOO_OPTIONS ), true ) ) {
			$this->add( array( 'woo' ), "option {$option}" );
		}
	}

	/** @param int $id */
	public function on_comment( $id, $comment = null ): void {
		$comment = $comment instanceof \WP_Comment ? $comment : get_comment( $id );
		if ( $comment ) {
			$this->comment_tags( $comment, "comment #{$comment->comment_ID}" );
		}
	}

	public function on_comment_status( $new_status, $old_status, \WP_Comment $comment ): void {
		if ( 'approved' === $new_status || 'approved' === $old_status ) {
			$this->comment_tags( $comment, "comment #{$comment->comment_ID}: {$old_status} → {$new_status}" );
		}
	}

	private function comment_tags( \WP_Comment $comment, string $reason ): void {
		// Unapproved comments are invisible — nothing to drop.
		// Неодобренные комментарии не видны — сбрасывать нечего.
		if ( '1' !== (string) $comment->comment_approved && 'trash' !== (string) $comment->comment_approved ) {
			return;
		}
		$post = get_post( (int) $comment->comment_post_ID );
		$tags = array( 'comments-' . (int) $comment->comment_post_ID );
		if ( $post && 'product' === $post->post_type ) {
			$tags[] = 'woo'; // rating, review count, "Recent reviews" widget / рейтинг, число отзывов, виджет «Последние отзывы»
		}
		$this->add( $tags, $reason );
	}

	/** @param int|\WC_Product $product */
	public function on_product( $product ): void {
		$post = get_post( is_object( $product ) ? $product->get_id() : (int) $product );
		if ( $post ) {
			$this->add( self::post_tags( $post ), "product #{$post->ID}" );
		}
	}

	/** @param int|\WC_Product $product */
	public function on_stock( $product ): void {
		$post = get_post( is_object( $product ) ? $product->get_id() : (int) $product );
		if ( ! $post ) {
			return;
		}
		$main = 'product_variation' === $post->post_type ? get_post( $post->post_parent ) : $post;
		if ( $main ) {
			$this->add( array( 'product-' . $main->post_name ), "product #{$main->ID}: stock" );
		}
	}

	public function on_reorder(): void {
		$this->add( array( 'wp-content', 'woo', 'wp-menus' ), 'manual order changed' );
	}

	public function on_redirect(): void {
		$this->add( array( 'wp-settings' ), 'redirection rule' );
	}

	public function on_form_saved( $form ): void {
		$this->on_form( (int) ( $form['id'] ?? 0 ) );
	}

	public function on_form( $form_id ): void {
		$this->add( array( 'gf-' . (int) $form_id ), "form #{$form_id}" );
	}

	// ─────────────────────────────────────────────────────────────
	// Sending
	// Отправка
	// ─────────────────────────────────────────────────────────────

	public function flush(): void {
		if ( ! $this->tags ) {
			return;
		}
		$tags       = array_keys( $this->tags );
		$this->tags = array();
		// PHP-FPM: first hand the finished response to the browser/editor, then call the frontend —
		// saving in the editor no longer waits for the webhook. (Apache mod_php/LiteSpeed have no such function.)
		// PHP-FPM: сначала отдаём готовый ответ браузеру/редактору, потом стучимся на фронт —
		// сохранение в редакторе больше не ждёт вебхук. (У Apache mod_php/LiteSpeed такой функции нет.)
		if ( function_exists( 'fastcgi_finish_request' ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			fastcgi_finish_request();
		}
		$entry = $this->send( $tags, $this->reason );
		// Not configured — nothing to retry. / Не настроено — повторять нечего.
		if ( ! $entry['ok'] && '' !== $this->settings()->frontend_url() && '' !== $this->settings()->revalidate_secret() ) {
			$this->schedule_retry( $tags, $this->reason, 1 );
		}
	}

	/**
	 * Frontend down or deploying → try again later (1, 5, 15 min). Action Scheduler (ships with WooCommerce)
	 * survives a missed WP-Cron tick and shows the queue in Tools → Scheduled Actions; without WC — WP-Cron.
	 *
	 * Фронт лежит или деплоится → повторяем позже (через 1, 5, 15 мин). Action Scheduler (есть в WooCommerce)
	 * не теряет задачи и показывает очередь в «Инструменты → Запланированные действия»; без WC — WP-Cron.
	 */
	private function schedule_retry( array $tags, string $reason, int $attempt ): void {
		if ( $attempt > self::MAX_ATTEMPTS ) {
			return;
		}
		$delay = array(
			1 => 60,
			2 => 300,
			3 => 900,
		)[ $attempt ];
		$args  = array( $tags, $reason, $attempt );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + $delay, self::RETRY_HOOK, $args, 'headless' );
		} else {
			wp_schedule_single_event( time() + $delay, self::RETRY_HOOK, $args );
		}
	}

	/** @param string[] $tags */
	public function retry( $tags, $reason = '', $attempt = 1 ): void {
		$entry = $this->send( (array) $tags, 'retry #' . (int) $attempt . ': ' . (string) $reason );
		if ( ! $entry['ok'] ) {
			$this->schedule_retry( (array) $tags, (string) $reason, (int) $attempt + 1 );
		}
	}

	/**
	 * POST the tags to the frontend. Blocking with a short timeout: the result goes to the log.
	 *
	 * POST тегов на фронтенд. Блокирующий запрос с коротким таймаутом: результат пишется в лог.
	 * flush() releases the response first (fastcgi_finish_request) and schedules retries on failure.
	 * flush() сначала отпускает ответ (fastcgi_finish_request), а при ошибке ставит повтор.
	 *
	 * @return array Log entry { time, tags, reason, ok, status, message }.
	 */
	public function send( array $tags, string $reason = '' ): array {
		$url    = $this->settings()->frontend_url();
		$secret = $this->settings()->revalidate_secret();
		$entry  = array(
			'time'    => time(),
			'tags'    => $tags,
			'reason'  => $reason,
			'ok'      => false,
			'status'  => 0,
			'message' => '',
		);

		if ( '' === $url || '' === $secret ) {
			$entry['message'] = 'Frontend URL or secret is not set.';
		} else {
			// WP HTTP API (not curl directly): respects proxies/filters and returns WP_Error instead of throwing.
			// WP HTTP API (а не curl напрямую): учитывает прокси/фильтры и возвращает WP_Error вместо исключения.
			$response = wp_remote_post(
				$url . '/api/revalidate',
				array(
					'timeout' => 5,
					'headers' => array(
						'Content-Type'      => 'application/json',
						'X-Headless-Secret' => $secret,
					),
					'body'    => wp_json_encode( array( 'tags' => $tags ) ),
				)
			);
			if ( is_wp_error( $response ) ) {
				$entry['message'] = $response->get_error_message();
			} else {
				$entry['status']  = (int) wp_remote_retrieve_response_code( $response );
				$entry['ok']      = 200 === $entry['status'];
				$body             = json_decode( (string) wp_remote_retrieve_body( $response ), true );
				$entry['message'] = is_array( $body ) && isset( $body['message'] ) ? (string) $body['message'] : '';
			}
		}

		// Not autoloaded: only the settings page reads it.
		// Без autoload: её читает только страница настроек (не грузим в память на каждом запросе).
		update_option( self::LOG_OPTION, $entry, false );
		do_action( 'headless_revalidated', $entry );
		return $entry;
	}

	// ─────────────────────────────────────────────────────────────
	// Settings page: "Clear the frontend cache" / "Test the connection"
	// Страница настроек: «Очистить кэш фронтенда» / «Проверить соединение»
	// ─────────────────────────────────────────────────────────────

	public function routes(): void {
		register_rest_route(
			Api::NS,
			'/revalidate',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_revalidate' ),
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
				'args'                => array(
					'tags' => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'string' ),
						'default' => array( 'wp', 'woo' ),
					),
				),
			)
		);
	}

	public function rest_revalidate( \WP_REST_Request $request ) {
		$tags = array_values( array_filter( array_map( 'sanitize_text_field', (array) $request['tags'] ) ) );
		return rest_ensure_response( $this->send( $tags, 'manual' ) );
	}
}
