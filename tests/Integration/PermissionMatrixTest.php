<?php
/**
 * REST permission matrix against a REAL WordPress (the local site): who can call which headless/v1 route.
 * Guest, customer (via an Application Password — must be impossible), staff, the frontend API user.
 * Users are created for the test and deleted afterwards.
 *
 * Матрица прав REST на НАСТОЯЩЕМ WordPress (локальный сайт): кто может вызывать какие маршруты headless/v1.
 * Гость, покупатель, персонал, API-пользователь фронтенда. Пользователи создаются для теста и удаляются после.
 *
 * Run / Запуск: WP_LOAD_PATH=/path/to/wp-load.php composer test:integration
 *
 * @package dk-headless
 */

namespace Headless\Tests\Integration;

use Headless\Support\CustomerSession;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class PermissionMatrixTest extends TestCase {

	/** @var int[] */
	private static $users = array();

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		do_action( 'rest_api_init', rest_get_server() );
	}

	public static function tear_down_after_class(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( self::$users as $id ) {
			wp_delete_user( $id );
		}
		wp_set_current_user( 0 );
		parent::tear_down_after_class();
	}

	private static function user( string $role ): \WP_User {
		$login         = 'phpunit_' . $role . '_' . wp_generate_password( 6, false );
		$id            = wp_insert_user(
			array(
				'user_login' => $login,
				'user_email' => $login . '@example.test',
				'user_pass'  => wp_generate_password( 24 ),
				'role'       => $role,
			)
		);
		self::$users[] = $id;
		return get_user_by( 'id', $id );
	}

	private function call( string $method, string $route, array $params = array(), array $headers = array() ): \WP_REST_Response {
		$request = new \WP_REST_Request( $method, '/headless/v1' . $route );
		foreach ( $params as $k => $v ) {
			$request->set_param( $k, $v );
		}
		foreach ( $headers as $k => $v ) {
			$request->set_header( $k, $v );
		}
		return rest_do_request( $request );
	}

	private function as_api_user(): void {
		$login = headless()->settings->api_user();
		$this->assertNotSame( '', $login, 'Set the "Frontend API user" in Settings → Headless' );
		wp_set_current_user( get_user_by( 'login', $login )->ID );
	}

	public function test_guest_is_rejected_everywhere(): void {
		wp_set_current_user( 0 );
		foreach ( array( '/settings/reading', '/account', '/auth/settings' ) as $route ) {
			$this->assertContains( $this->call( 'GET', $route )->get_status(), array( 401, 403 ), $route );
		}
	}

	public function test_customer_and_staff_are_not_the_frontend(): void {
		wp_set_current_user( self::user( 'customer' )->ID );
		$this->assertContains( $this->call( 'GET', '/settings/reading' )->get_status(), array( 401, 403 ) );
		wp_set_current_user( self::user( 'editor' )->ID );
		$this->assertContains( $this->call( 'GET', '/settings/reading' )->get_status(), array( 401, 403 ) );
	}

	public function test_api_user_reads_public_frontend_routes(): void {
		$this->as_api_user();
		$this->assertSame( 200, $this->call( 'GET', '/settings/reading' )->get_status() );
		$this->assertSame( 200, $this->call( 'GET', '/auth/settings' )->get_status() );
	}

	public function test_my_account_needs_a_customer_session(): void {
		$this->as_api_user();
		$this->assertSame( 401, $this->call( 'GET', '/account' )->get_status(), 'API user alone is not a customer' );

		$customer = self::user( 'customer' );
		$token    = CustomerSession::issue( $customer, false )['token'];
		$ok       = $this->call( 'GET', '/account', array(), array( 'X-Customer-Token' => $token ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame( $customer->ID, $ok->get_data()['id'] );

		$forged = $customer->ID . ':' . str_repeat( 'x', 43 );
		$this->assertSame( 401, $this->call( 'GET', '/account', array(), array( 'X-Customer-Token' => $forged ) )->get_status() );
	}

	public function test_staff_cannot_use_the_storefront_login(): void {
		$this->as_api_user();
		$editor   = self::user( 'editor' );
		$password = 'Pw-' . wp_generate_password( 20, false );
		wp_set_password( $password, $editor->ID );
		$res = $this->call(
			'POST',
			'/auth/login',
			array(
				'login'    => $editor->user_login,
				'password' => $password,
			)
		);
		$this->assertSame( 401, $res->get_status(), 'staff log in through wp-admin only' );
	}

	public function test_args_schema_rejects_bad_input_with_400(): void {
		$this->as_api_user();
		$this->assertSame( 400, $this->call( 'POST', '/auth/login', array( 'login' => 'x' ) )->get_status(), 'missing password' );
		$customer = self::user( 'customer' );
		$token    = CustomerSession::issue( $customer, false )['token'];
		$res      = $this->call( 'GET', '/account/orders', array( 'page' => 0 ), array( 'X-Customer-Token' => $token ) );
		$this->assertSame( 400, $res->get_status(), 'page must be >= 1' );
	}

	public function test_customers_get_no_application_passwords(): void {
		$this->assertFalse( wp_is_application_passwords_available_for_user( self::user( 'customer' ) ) );
		$this->assertTrue( wp_is_application_passwords_available_for_user( self::user( 'editor' ) ) );
	}

	public function test_meta_describes_the_contract(): void {
		$this->as_api_user();
		$res = $this->call( 'GET', '/meta' );
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$this->assertSame( \Headless\Controller\Meta::API_VERSION, $data['api'] );
		$this->assertSame( \Headless\Module\Revalidate::TAGS, $data['tags']['static'] );
		$this->assertArrayHasKey( 'category', $data['routing'] );
	}

	public function test_without_an_api_user_everything_is_closed_even_for_admins(): void {
		$saved          = get_option( 'headless_settings' );
		$off            = $saved;
		$off['apiUser'] = '';
		update_option( 'headless_settings', $off );
		try {
			wp_set_current_user( self::user( 'administrator' )->ID );
			$this->assertContains( $this->call( 'GET', '/settings/reading' )->get_status(), array( 401, 403 ) );
		} finally {
			update_option( 'headless_settings', $saved );
		}
	}

	public function test_staff_token_only_for_editors_and_up(): void {
		$this->assertSame( '', \Headless\Support\StaffToken::issue( self::user( 'author' ) ), 'authors get no bar' );
		$this->assertSame( '', \Headless\Support\StaffToken::issue( self::user( 'customer' ) ) );
		$token = \Headless\Support\StaffToken::issue( self::user( 'editor' ) );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]+\.[0-9a-f]{64}$/', $token );
		$this->assertStringContainsString( '/api/wp-session?t=', \Headless\Support\StaffToken::handoff_url( '/blog/x/', self::user( 'editor' ) ) );
	}

	public function test_new_modules_answer_the_frontend(): void {
		$this->as_api_user();
		$search = $this->call( 'GET', '/search', array( 'search' => 'hello' ) );
		$this->assertSame( 200, $search->get_status() );
		$this->assertArrayHasKey( 'X-WP-Total', $search->get_headers() );
		$this->assertSame( 400, $this->call( 'GET', '/search' )->get_status(), 'search term is required' );
		if ( class_exists( 'Red_Item' ) ) {
			$this->assertIsArray( $this->call( 'GET', '/redirects' )->get_data() );
		}
		$this->assertSame( array(), \Headless\Module\AcfFlexible::sections( (int) get_option( 'page_on_front' ) ) );
	}

	public function test_custom_order_only_for_the_frontend(): void {
		update_option( 'scporder_options', array( 'objects' => array( 'post' ) ) );
		try {
			$order = new \Headless\Controller\CustomOrder();
			wp_set_current_user( self::user( 'editor' )->ID );
			$this->assertSame( 'date', $order->posts_args( array( 'orderby' => 'date' ) )['orderby'], 'not the frontend → untouched' );
			$this->as_api_user();
			$this->assertArrayHasKey( 'menu_order', (array) $order->posts_args( array( 'orderby' => 'date' ) )['orderby'] );
			$this->assertSame(
				'date',
				$order->posts_args(
					array(
						's'       => 'x',
						'orderby' => 'date',
					)
				)['orderby'],
				'search keeps relevance'
			);
		} finally {
			delete_option( 'scporder_options' );
		}
	}
}
