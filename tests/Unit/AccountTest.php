<?php
/**
 * Account: the customer token logs in only on Store API routes.
 * Account: токен покупателя действует только на маршрутах Store API.
 *
 * @package dk-headless
 */

namespace Headless\Tests\Unit;

use Brain\Monkey\Functions;
use Headless\Module\Account;

class AccountTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
	}

	public function test_store_api_paths_match(): void {
		$this->assertTrue( Account::is_store_api_uri( '/wp-json/wc/store/v1/cart', 'wp-json' ) );
		$this->assertTrue( Account::is_store_api_uri( '/sub/wp-json/wc/store/v1/checkout?x=1', 'wp-json' ) );
		$this->assertTrue( Account::is_store_api_uri( '/index.php?rest_route=/wc/store/v1/cart', 'wp-json' ) );
	}

	public function test_store_api_marker_in_query_does_not_match(): void {
		$this->assertFalse( Account::is_store_api_uri( '/wp-json/wp/v2/users/me?x=/wc/store/', 'wp-json' ) );
		$this->assertFalse( Account::is_store_api_uri( '/wp-admin/profile.php?/wc/store/', 'wp-json' ) );
		$this->assertFalse( Account::is_store_api_uri( '/wp-json/headless/v1/account?r=/wp-json/wc/store/', 'wp-json' ) );
		$this->assertFalse( Account::is_store_api_uri( '/?rest_route=/wp/v2/users/me&y=/wc/store/', 'wp-json' ) );
	}
}
