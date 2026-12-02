<?php
/**
 * Login lock: a stranger can't lock the owner out of their account.
 * Блокировка входа: посторонний не может запереть владельца в его аккаунте.
 *
 * @package dk-headless
 */

namespace Headless\Tests\Unit;

use Headless\Module\Account\Auth;

class AuthLockTest extends TestCase {

	public function test_ip_that_keeps_failing_is_stopped(): void {
		$this->assertFalse( Auth::locked( 4, 4 ) );
		$this->assertTrue( Auth::locked( 5, 5 ) );
	}

	public function test_owner_on_a_fresh_ip_can_log_in_after_an_attack(): void {
		$this->assertFalse( Auth::locked( 0, 50 ) );
	}

	public function test_attacker_ips_are_stopped_once_the_account_is_under_attack(): void {
		$this->assertTrue( Auth::locked( 1, 10 ) );
		$this->assertFalse( Auth::locked( 1, 9 ) );
	}

	public function test_huge_distributed_attack_stops_everyone(): void {
		$this->assertTrue( Auth::locked( 0, 100 ) );
	}
}
