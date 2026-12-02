<?php
/**
 * Who may have Application Passwords: staff and the frontend API user — not shoppers.
 * У кого могут быть пароли приложений: персонал и API-пользователь фронтенда — не покупатели.
 *
 * @package dk-headless
 */

namespace Headless\Tests\Unit;

use Brain\Monkey\Functions;
use Headless\Controller\Security;

class SecurityTest extends TestCase {

	private function security( string $api_user ): Security {
		$settings = new class( $api_user ) {
			private $api_user;
			public function __construct( string $api_user ) {
				$this->api_user = $api_user;
			}
			public function api_user(): string {
				return $this->api_user;
			}
		};
		Functions\when( 'headless' )->justReturn( (object) array( 'settings' => $settings ) );
		Functions\when( 'add_filter' )->justReturn( true );
		return new Security();
	}

	public function test_customers_get_no_app_passwords(): void {
		$s = $this->security( 'apiuser' );
		$this->assertFalse(
			$s->app_passwords(
				true,
				new \WP_User(
					array(
						'user_login' => 'ann',
						'roles'      => array( 'customer' ),
					)
				)
			)
		);
	}

	public function test_staff_and_api_user_keep_them(): void {
		$s = $this->security( 'apiuser' );
		$this->assertTrue(
			$s->app_passwords(
				true,
				new \WP_User(
					array(
						'user_login' => 'editor1',
						'roles'      => array( 'editor' ),
					)
				)
			)
		);
		$this->assertTrue(
			$s->app_passwords(
				true,
				new \WP_User(
					array(
						'user_login' => 'apiuser',
						'roles'      => array( 'subscriber' ),
					)
				)
			)
		);
	}

	public function test_respects_a_global_off(): void {
		$s = $this->security( '' );
		$this->assertFalse( $s->app_passwords( false, new \WP_User( array( 'roles' => array( 'administrator' ) ) ) ) );
	}
}
