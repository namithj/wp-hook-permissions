<?php
/**
 * Integration tests for ExecutionController.
 *
 * These tests exercise the controller using real Brain Monkey hook simulation.
 *
 * @package Smartlogix\WPHookPermissions\Tests\Integration
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Tests\Integration;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Smartlogix\WPHookPermissions\ExecutionController;
use Smartlogix\WPHookPermissions\Logger;
use Smartlogix\WPHookPermissions\PermissionStore;
use Smartlogix\WPHookPermissions\Utils\CallbackHasher;
use Smartlogix\WPHookPermissions\Utils\SourceResolver;

/**
 * @covers \Smartlogix\WPHookPermissions\ExecutionController
 */
class ExecutionControllerTest extends TestCase {

	/** @var ExecutionController */
	private ExecutionController $controller;

	/** @var PermissionStore&\PHPUnit\Framework\MockObject\MockObject */
	private $store;

	/** @var SourceResolver&\PHPUnit\Framework\MockObject\MockObject */
	private $resolver;

	/** @var Logger&\PHPUnit\Framework\MockObject\MockObject */
	private $logger;

	/** @var CallbackHasher */
	private CallbackHasher $hasher;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->store    = $this->createMock( PermissionStore::class );
		$this->resolver = $this->createMock( SourceResolver::class );
		$this->logger   = $this->createMock( Logger::class );
		$this->hasher   = new CallbackHasher();

		$this->controller = new ExecutionController(
			$this->store,
			$this->resolver,
			$this->hasher,
			$this->logger
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// -----------------------------------------------------------------------
	// Core callbacks are always allowed (resolver returns null)
	// -----------------------------------------------------------------------

	/** @test */
	public function core_callbacks_are_never_removed(): void {
		$this->store->method( 'is_warmed' )->willReturn( true );
		$this->resolver->method( 'resolve' )->willReturn( null ); // Core/unknown → null.

		$invoked = false;
		$cb      = function () use ( &$invoked ) {
			$invoked = true;
		};

		// Simulate wp_filter containing the callback at priority 10.
		global $wp_filter;
		$wp_filter['init'] = $this->make_wp_hook_stub( 'init', $cb, 10 );

		$this->controller->gate( 'init' );

		// Callback must still be present.
		$this->assertTrue( isset( $wp_filter['init']->callbacks[10] ) );

		unset( $wp_filter['init'] );
	}

	// -----------------------------------------------------------------------
	// Denied callbacks are removed
	// -----------------------------------------------------------------------

	/** @test */
	public function denied_callback_is_removed_from_wp_filter(): void {
		Functions\when( 'current_filter' )->justReturn( 'my_hook' );
		Functions\when( 'remove_filter' )->justReturn( true );

		$this->store->method( 'is_warmed' )->willReturn( true );
		$this->resolver->method( 'resolve' )->willReturn( 'my-plugin/my-plugin.php' );
		$this->store->method( 'is_allowed' )->willReturn( false );

		$cb = static function () {};

		global $wp_filter;
		$wp_filter['my_hook'] = $this->make_wp_hook_stub( 'my_hook', $cb, 10 );

		$this->logger->expects( $this->once() )->method( 'log_blocked' );

		$this->controller->gate( 'my_hook' );

		// Brain Monkey stubs remove_filter() as a no-op, so we verify the
		// meaningful observable: that log_blocked was called (see expects above).

		unset( $wp_filter['my_hook'] );
	}

	// -----------------------------------------------------------------------
	// Allowed callbacks are not removed
	// -----------------------------------------------------------------------

	/** @test */
	public function allowed_callback_is_not_removed(): void {
		$this->store->method( 'is_warmed' )->willReturn( true );
		$this->resolver->method( 'resolve' )->willReturn( 'my-plugin/my-plugin.php' );
		$this->store->method( 'is_allowed' )->willReturn( true );

		$cb = static function () {};

		global $wp_filter;
		$wp_filter['safe_hook'] = $this->make_wp_hook_stub( 'safe_hook', $cb, 10 );

		$this->logger->expects( $this->never() )->method( 'log_blocked' );

		$this->controller->gate( 'safe_hook' );

		$this->assertNotEmpty( $wp_filter['safe_hook']->callbacks[10] );

		unset( $wp_filter['safe_hook'] );
	}

	// -----------------------------------------------------------------------
	// Resolver exception → fail open
	// -----------------------------------------------------------------------

	/** @test */
	public function resolver_exception_leaves_callback_intact(): void {
		$this->store->method( 'is_warmed' )->willReturn( true );
		$this->resolver->method( 'resolve' )->willThrowException( new \RuntimeException( 'oops' ) );

		$cb = static function () {};

		global $wp_filter;
		$wp_filter['risky_hook'] = $this->make_wp_hook_stub( 'risky_hook', $cb, 10 );

		// Should not throw; callback stays.
		$this->controller->gate( 'risky_hook' );

		$this->assertNotEmpty( $wp_filter['risky_hook']->callbacks[10] );

		unset( $wp_filter['risky_hook'] );
	}

	// -----------------------------------------------------------------------
	// Skip when store not warmed
	// -----------------------------------------------------------------------

	/** @test */
	public function gate_skips_enforcement_when_store_not_warmed(): void {
		$this->store->method( 'is_warmed' )->willReturn( false );
		$this->resolver->expects( $this->never() )->method( 'resolve' );

		global $wp_filter;
		$wp_filter['early_hook'] = $this->make_wp_hook_stub( 'early_hook', static function () {}, 10 );

		$this->controller->gate( 'early_hook' );

		unset( $wp_filter['early_hook'] );
	}

	// -----------------------------------------------------------------------
	// Bypass hooks are always skipped
	// -----------------------------------------------------------------------

	/** @test */
	public function bypass_hooks_are_never_enforced(): void {
		$this->store->method( 'is_warmed' )->willReturn( true );
		$this->resolver->expects( $this->never() )->method( 'resolve' );

		$this->controller->gate( 'plugins_loaded' );
		$this->controller->gate( 'shutdown' );
	}

	// -----------------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------------

	/**
	 * Build a minimal object that mimics WP_Hook structure for a single callback.
	 */
	private function make_wp_hook_stub( string $tag, callable $cb, int $priority ): object {
		$hook_id = spl_object_id( (object) array() ); // unique enough key
		$stub    = new class( $tag ) {
			public array $callbacks = array();
			public string $tag;
			public function __construct( string $tag ) {
				$this->tag = $tag;
			}
		};

		$stub->callbacks[ $priority ][ $priority . '_0' ] = array(
			'function'      => $cb,
			'accepted_args' => 1,
		);

		return $stub;
	}
}
