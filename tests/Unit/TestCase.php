<?php
/**
 * Base unit test: Brain Monkey set up / torn down around every test.
 * Базовый юнит-тест: Brain Monkey поднимается и сбрасывается вокруг каждого теста.
 *
 * @package dk-headless
 */

namespace Headless\Tests\Unit;

use Brain\Monkey;
use Yoast\PHPUnitPolyfills\TestCases\TestCase as PolyfillTestCase;

abstract class TestCase extends PolyfillTestCase {

	protected function set_up(): void {
		parent::set_up();
		Monkey\setUp();
	}

	protected function tear_down(): void {
		Monkey\tearDown();
		parent::tear_down();
	}
}
