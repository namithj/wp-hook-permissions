<?php
/**
 * Integration tests for RuntimeTracker.
 *
 * @package Smartlogix\WPHookPermissions\Tests\Integration
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Tests\Integration;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Smartlogix\WPHookPermissions\HookTracker;
use Smartlogix\WPHookPermissions\Scanner\RuntimeTracker;
use Smartlogix\WPHookPermissions\Utils\CallbackHasher;
use Smartlogix\WPHookPermissions\Utils\SourceResolver;

/**
 * @covers \Smartlogix\WPHookPermissions\Scanner\RuntimeTracker
 */
class RuntimeTrackerTest extends TestCase {

	/** @var RuntimeTracker */
	private RuntimeTracker $tracker;

	/** @var HookTracker&\PHPUnit\Framework\MockObject\MockObject */
	private $hook_tracker;

	/** @var SourceResolver&\PHPUnit\Framework\MockObject\MockObject */
	private $resolver;

	/** @var CallbackHasher */
	private CallbackHasher $hasher;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		// wp_basename is called by CallbackHasher::label() during record().
		Functions\when( 'wp_basename' )->returnArg();

		$this->hook_tracker = $this->createMock( HookTracker::class );
		$this->resolver     = $this->createMock( SourceResolver::class );
		$this->hasher       = new CallbackHasher();

		$this->tracker = new RuntimeTracker(
			$this->hook_tracker,
			$this->resolver,
			$this->hasher
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// -----------------------------------------------------------------------
	// capture() records known plugin callbacks
	// -----------------------------------------------------------------------

	/** @test */
	public function it_records_hook_and_plugin_source_on_capture(): void {
		global $wp_filter;

		$cb = static function () {};

		$wp_filter['init'] = $this->make_wp_hook_stub( 'init', $cb, 10 );

		Functions\when( 'current_filter' )->justReturn( 'init' );

		$this->resolver
			->method( 'resolve' )
			->willReturn( 'my-plugin/my-plugin.php' );

		$this->hook_tracker->method( 'is_new' )->willReturn( true );

		$this->hook_tracker
			->expects( $this->once() )
			->method( 'record' )
			->with(
				$this->equalTo( 'my-plugin/my-plugin.php' ),
				$this->equalTo( 'init' ),
				$this->isType( 'string' ),
				$this->isType( 'string' )
			);

		$this->tracker->capture( 'init' );

		unset( $wp_filter['init'] );
	}

	/** @test */
	public function it_skips_callbacks_with_unknown_source(): void {
		global $wp_filter;

		$cb            = static function () {};
		$wp_filter['wp_head'] = $this->make_wp_hook_stub( 'wp_head', $cb, 10 );

		$this->resolver->method( 'resolve' )->willReturn( null );

		$this->hook_tracker->expects( $this->never() )->method( 'record' );

		$this->tracker->capture( 'wp_head' );

		unset( $wp_filter['wp_head'] );
	}

	// -----------------------------------------------------------------------
	// Skipped system hooks
	// -----------------------------------------------------------------------

	/** @test */
	public function it_skips_the_all_pseudo_hook(): void {
		$this->resolver->expects( $this->never() )->method( 'resolve' );

		$this->tracker->capture( 'all' );
	}

	/** @test */
	public function it_skips_shutdown_hook(): void {
		$this->resolver->expects( $this->never() )->method( 'resolve' );

		$this->tracker->capture( 'shutdown' );
	}

	// -----------------------------------------------------------------------
	// flush() calls HookTracker::save()
	// -----------------------------------------------------------------------

	/** @test */
	public function flush_calls_save_on_hook_tracker(): void {
		$this->hook_tracker->expects( $this->once() )->method( 'save' );

		$this->tracker->flush();
	}

	// -----------------------------------------------------------------------
	// Duplicate registrations are not double-recorded within one request
	// -----------------------------------------------------------------------

	/** @test */
	public function duplicate_callbacks_on_same_hook_are_not_recorded_twice(): void {
		global $wp_filter;

		$cb            = static function () {};
		$wp_filter['init'] = $this->make_wp_hook_stub( 'init', $cb, 10 );

		Functions\when( 'current_filter' )->justReturn( 'init' );

		$this->resolver->method( 'resolve' )->willReturn( 'my-plugin/my-plugin.php' );
		$this->hook_tracker->method( 'is_new' )->willReturn( true );

		// record() should only be called once even when capture() fires twice.
		$this->hook_tracker->expects( $this->once() )->method( 'record' );

		$this->tracker->capture( 'init' );
		$this->tracker->capture( 'init' );

		unset( $wp_filter['init'] );
	}

	// -----------------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------------

	private function make_wp_hook_stub( string $tag, callable $cb, int $priority ): object {
		$stub = new class( $tag ) {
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
