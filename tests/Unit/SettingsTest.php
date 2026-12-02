<?php
/**
 * Settings::sanitize — what really ends up in the option, whatever the settings page sent.
 * Settings::sanitize — что реально попадёт в опцию, что бы ни прислала страница настроек.
 *
 * @package dk-headless
 */

namespace Headless\Tests\Unit;

use Brain\Monkey\Functions;
use Headless\Settings;

class SettingsTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'esc_url_raw' )->alias( static fn( $u ) => preg_match( '#^https?://#', $u ) ? $u : '' );
		Functions\when( 'untrailingslashit' )->alias( static fn( $s ) => rtrim( $s, '/\\' ) );
		Functions\when( 'sanitize_user' )->alias( static fn( $s ) => preg_replace( '/[^a-z0-9_.\-@ ]/i', '', $s ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $s ) => trim( wp_strip( $s ) ) );
	}

	public function test_sanitize_cleans_every_field(): void {
		$clean = ( new Settings() )->sanitize(
			array(
				'frontendUrl'        => 'https://shop.example.com/',
				'redirectStatus'     => 999,
				'apiUser'            => 'api<user>',
				'revalidateSecret'   => 'abc DEF-_!@#',
				'restPublicPrefixes' => array( 'wc/store/', '/', ' /custom ' ),
				'modules'            => array( 'account' => 0 ),
			)
		);
		$this->assertSame( 'https://shop.example.com', $clean['frontendUrl'] );
		$this->assertSame( 302, $clean['redirectStatus'], 'unknown status → 302' );
		$this->assertSame( 'apiuser', $clean['apiUser'] );
		$this->assertSame( 'abcDEF-_', $clean['revalidateSecret'] );
		$this->assertSame( array( '/wc/store', '/custom' ), $clean['restPublicPrefixes'], '"/" alone would open the whole API' );
		$this->assertFalse( $clean['modules']['account'] );
		$this->assertTrue( $clean['modules']['revalidate'], 'missing modules fall back to defaults' );
	}

	public function test_javascript_url_is_dropped(): void {
		$clean = ( new Settings() )->sanitize( array( 'frontendUrl' => 'javascript:alert(1)' ) );
		$this->assertSame( '', $clean['frontendUrl'] );
	}
}

/** strip_tags stand-in for the sanitize_text_field mock. / Замена strip_tags для мока sanitize_text_field. */
function wp_strip( string $s ): string {
	return strip_tags( $s ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test helper
}
