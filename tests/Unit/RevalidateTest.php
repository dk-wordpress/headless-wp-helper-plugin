<?php
/**
 * Revalidate: which cache tags a change produces. A wrong tag = a stale page on the frontend
 * or a needless flush of the whole catalog.
 *
 * Revalidate: какие теги кэша порождает изменение. Неверный тег = устаревшая страница на фронте
 * или лишний сброс всего каталога.
 *
 * @package dk-headless
 */

namespace Headless\Tests\Unit;

use Brain\Monkey\Functions;
use Headless\Module\Revalidate;

class RevalidateTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\when( 'wp_is_post_revision' )->justReturn( false );
		Functions\when( 'wp_is_post_autosave' )->justReturn( false );
		Functions\when( 'is_post_type_viewable' )->alias( static fn( $type ) => in_array( $type, array( 'post', 'page', 'product' ), true ) );
	}

	/** Tags collected by the module (private property). / Теги, собранные модулем (приватное свойство). */
	private function tags( Revalidate $m ): array {
		$r = new \ReflectionProperty( $m, 'tags' );
		if ( PHP_VERSION_ID < 80100 ) {
			$r->setAccessible( true ); // needed only before PHP 8.1 / нужно только до PHP 8.1
		}
		return array_keys( $r->getValue( $m ) );
	}

	public function test_post_and_page_drop_wp_content(): void {
		$this->assertSame( array( 'wp-content' ), Revalidate::post_tags( new \WP_Post( array( 'post_type' => 'post' ) ) ) );
		$this->assertSame( array( 'wp-content' ), Revalidate::post_tags( new \WP_Post( array( 'post_type' => 'page' ) ) ) );
	}

	public function test_product_drops_catalog_and_its_page(): void {
		$tags = Revalidate::post_tags(
			new \WP_Post(
				array(
					'post_type' => 'product',
					'post_name' => 'beanie',
				)
			)
		);
		$this->assertSame( array( 'woo', 'product-beanie' ), $tags );
	}

	public function test_variation_maps_to_parent_product(): void {
		Functions\when( 'get_post' )->justReturn(
			new \WP_Post(
				array(
					'post_type' => 'product',
					'post_name' => 'hoodie',
				)
			)
		);
		$tags = Revalidate::post_tags(
			new \WP_Post(
				array(
					'post_type'   => 'product_variation',
					'post_parent' => 5,
				)
			)
		);
		$this->assertSame( array( 'woo', 'product-hoodie' ), $tags );
	}

	public function test_revisions_menu_items_and_private_types_drop_nothing(): void {
		$this->assertSame( array(), Revalidate::post_tags( new \WP_Post( array( 'post_type' => 'nav_menu_item' ) ) ) );
		$this->assertSame( array(), Revalidate::post_tags( new \WP_Post( array( 'post_type' => 'shop_order' ) ) ) );
		Functions\when( 'wp_is_post_revision' )->justReturn( 12 );
		$this->assertSame( array(), Revalidate::post_tags( new \WP_Post( array( 'post_type' => 'post' ) ) ) );
	}

	public function test_stock_quantity_drops_only_the_product_page(): void {
		Functions\when( 'get_post' )->justReturn(
			new \WP_Post(
				array(
					'ID'        => 7,
					'post_type' => 'product',
					'post_name' => 'cap',
				)
			)
		);
		$m = new Revalidate();
		$m->on_stock( 7 );
		$this->assertSame( array( 'product-cap' ), $this->tags( $m ) );
	}

	public function test_only_storefront_woocommerce_options_drop_the_catalog(): void {
		$m = new Revalidate();
		$m->on_option( 'woocommerce_admin_onboarding_flag' );
		$m->on_option( 'woocommerce_tracker_last_send' );
		$this->assertSame( array(), $this->tags( $m ), 'internal WC options must not flush the catalog' );
		$m->on_option( 'woocommerce_currency' );
		$this->assertSame( array( 'woo' ), $this->tags( $m ) );
	}

	public function test_site_and_menu_options(): void {
		$m = new Revalidate();
		$m->on_option( 'blogname' );
		$m->on_option( 'theme_mods_twentytwenty' );
		$this->assertSame( array( 'wp', 'wp-menus' ), $this->tags( $m ) );
	}

	public function test_yoast_housekeeping_does_not_flush_the_site(): void {
		$m = new Revalidate();
		// Yoast writes indexing state and notices into `wpseo` by itself.
		// Yoast сам пишет в `wpseo` состояние индексации и уведомления.
		$m->on_option(
			'wpseo',
			array(
				'indexables_indexing_completed' => false,
				'enable_xml_sitemap'            => true,
			),
			array(
				'indexables_indexing_completed' => true,
				'enable_xml_sitemap'            => true,
			)
		);
		$m->on_option( 'wpseo_ms' );
		$m->on_option( 'wpseo_tracking_last_request' );
		$this->assertSame( array(), $this->tags( $m ) );

		$m->on_option( 'wpseo', array( 'enable_xml_sitemap' => true ), array( 'enable_xml_sitemap' => false ) );
		$this->assertSame( array( 'wp' ), $this->tags( $m ) );
	}

	public function test_yoast_titles_flush_the_site(): void {
		$m = new Revalidate();
		$m->on_option( 'wpseo_titles' );
		$this->assertSame( array( 'wp' ), $this->tags( $m ) );
	}
}
