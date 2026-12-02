<?php
/**
 * Support helpers: customer token format, API helpers, the failed-attempt counter.
 * Хелперы Support: формат токена покупателя, хелперы API, счётчик неудачных попыток.
 *
 * @package dk-headless
 */

namespace Headless\Tests\Unit;

use Brain\Monkey\Functions;
use Headless\Support\Api;
use Headless\Support\CustomerSession;
use Headless\Support\RateLimiter;

class SupportTest extends TestCase {

	public function test_parse_token_accepts_only_id_colon_long_token(): void {
		$this->assertSame( array( 42, str_repeat( 'a', 43 ) ), CustomerSession::parse_token( '42:' . str_repeat( 'a', 43 ) ) );
		$this->assertNull( CustomerSession::parse_token( '42:short' ) );
		$this->assertNull( CustomerSession::parse_token( 'abc:' . str_repeat( 'a', 43 ) ) );
		$this->assertNull( CustomerSession::parse_token( "42:aaaaaaaaaaaaaaaaaaaaaaaa'--" ) );
		$this->assertNull( CustomerSession::parse_token( '' ) );
	}

	public function test_account_key_is_case_insensitive(): void {
		$this->assertSame( CustomerSession::account_key( 'Ann' ), CustomerSession::account_key( 'ann' ) );
	}

	public function test_camel_converts_nested_keys(): void {
		$this->assertSame(
			array(
				'showOnFront' => 'page',
				'settings'    => array( 'maxDepth' => 3 ),
				0             => 'x',
			),
			Api::camel(
				array(
					'show_on_front' => 'page',
					'settings'      => array( 'max_depth' => 3 ),
					0               => 'x',
				)
			)
		);
	}

	public function test_visitor_ip_rejects_garbage(): void {
		$this->assertSame( '203.0.113.5', Api::visitor_ip( '203.0.113.5' ) );
		$this->assertSame( '2001:db8::1', Api::visitor_ip( '2001:db8::1' ) );
		$this->assertSame( '', Api::visitor_ip( '1.2.3.4, 5.6.7.8' ) );
		$this->assertSame( '', Api::visitor_ip( '<script>' ) );
	}

	public function test_rate_limiter_with_transients(): void {
		$store = array();
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'get_transient' )->alias( static fn( $k ) => $store[ $k ] ?? false );
		Functions\when( 'set_transient' )->alias(
			static function ( $k, $v ) use ( &$store ) {
				$store[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			static function ( $k ) use ( &$store ) {
				unset( $store[ $k ] );
				return true;
			}
		);
		// Re-bind get_transient to see updates (closures above capture by reference). / Перепривязка, чтобы видеть изменения.
		Functions\when( 'get_transient' )->alias(
			static function ( $k ) use ( &$store ) {
				return $store[ $k ] ?? false;
			}
		);

		$this->assertFalse( RateLimiter::blocked( 'k', 2 ) );
		RateLimiter::fail( 'k', 60 );
		RateLimiter::fail( 'k', 60 );
		$this->assertTrue( RateLimiter::blocked( 'k', 2 ) );
		RateLimiter::clear( 'k' );
		$this->assertFalse( RateLimiter::blocked( 'k', 2 ) );
	}

	public function test_rate_limiter_with_object_cache_is_atomic_incr(): void {
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\expect( 'wp_cache_incr' )->once()->with( 'k', 1, RateLimiter::GROUP )->andReturn( 3 );
		Functions\expect( 'wp_cache_set' )->never();
		RateLimiter::fail( 'k', 60 );
		$this->addToAssertionCount( 1 );
	}
}
