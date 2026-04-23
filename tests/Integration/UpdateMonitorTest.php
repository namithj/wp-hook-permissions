<?php
/**
 * Integration tests for UpdateMonitor.
 *
 * @package Smartlogix\WPHookPermissions\Tests\Integration
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Tests\Integration;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Smartlogix\WPHookPermissions\Admin\Notices;
use Smartlogix\WPHookPermissions\HookTracker;
use Smartlogix\WPHookPermissions\PermissionStore;
use Smartlogix\WPHookPermissions\Scanner\StaticScanner;
use Smartlogix\WPHookPermissions\UpdateMonitor;

/**
 * @covers \Smartlogix\WPHookPermissions\UpdateMonitor
 */
class UpdateMonitorTest extends TestCase {

	/** @var UpdateMonitor */
	private UpdateMonitor $monitor;

	/** @var PermissionStore&\PHPUnit\Framework\MockObject\MockObject */
	private $store;

	/** @var HookTracker&\PHPUnit\Framework\MockObject\MockObject */
	private $hook_tracker;

	/** @var StaticScanner&\PHPUnit\Framework\MockObject\MockObject */
	private $scanner;

	/** @var Notices&\PHPUnit\Framework\MockObject\MockObject */
	private $notices;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->store        = $this->createMock( PermissionStore::class );
		$this->hook_tracker = $this->createMock( HookTracker::class );
		$this->scanner      = $this->createMock( StaticScanner::class );
		$this->notices      = $this->createMock( Notices::class );

		$this->monitor = new UpdateMonitor(
			$this->scanner,
			$this->hook_tracker,
			$this->store,
			$this->notices
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// -----------------------------------------------------------------------
	// Non-plugin upgrades are ignored
	// -----------------------------------------------------------------------

	/** @test */
	public function it_ignores_non_plugin_upgrade_events(): void {
		$this->scanner->expects( $this->never() )->method( 'scan_plugin' );

		$upgrader = new \WP_Upgrader();
		$this->monitor->on_upgrade( $upgrader, array( 'type' => 'theme', 'action' => 'update' ) );
	}

	// -----------------------------------------------------------------------
	// New hooks on update with existing baseline → denied + notice queued
	// -----------------------------------------------------------------------

	/** @test */
	public function new_hook_after_update_is_denied_and_notice_queued_when_baseline_exists(): void {
		Functions\when( 'is_dir' )->justReturn( true );
		Functions\when( 'admin_url' )->justReturn( 'http://example.com/wp-admin/tools.php' );
		Functions\when( 'add_query_arg' )->justReturn( 'http://example.com/wp-admin/tools.php?page=wphp' );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( '__' )->returnArg();

		$plugin_file = 'my-plugin/my-plugin.php';

		$this->scanner
			->method( 'scan_plugin' )
			->willReturn( array( array( 'hook' => 'new_hook', 'type' => 'action', 'line' => 5 ) ) );

		// Plugin has an existing entry in the store → baseline exists.
		$this->store->method( 'get_all' )->willReturn( array( 'my-plugin/my-plugin.php' => array() ) );
		$this->store->method( 'is_warmed' )->willReturn( true );

		$this->hook_tracker
			->method( 'is_new' )
			->willReturn( true ); // New hook not seen before.

		$this->hook_tracker->expects( $this->once() )->method( 'record' );

		$this->store->expects( $this->once() )
			->method( 'set' )
			->with( $plugin_file, 'new_hook', false );

		$this->store->expects( $this->once() )->method( 'save' );

		$this->notices->expects( $this->once() )->method( 'add' );

		$upgrader = new \WP_Upgrader();
		$this->monitor->on_upgrade(
			$upgrader,
			array(
				'type'   => 'plugin',
				'action' => 'update',
				'plugin' => $plugin_file,
			)
		);
	}

	// -----------------------------------------------------------------------
	// No baseline → new hooks are not denied (fail-open for new installs)
	// -----------------------------------------------------------------------

	/** @test */
	public function new_hook_after_update_without_baseline_is_not_denied(): void {
		Functions\when( 'is_dir' )->justReturn( true );

		$plugin_file = 'fresh-plugin/fresh-plugin.php';

		$this->scanner
			->method( 'scan_plugin' )
			->willReturn( array( array( 'hook' => 'some_hook', 'type' => 'action', 'line' => 3 ) ) );

		// No baseline: plugin not present in the store.
		$this->store->method( 'get_all' )->willReturn( array() );
		$this->store->method( 'is_warmed' )->willReturn( true );

		// set() should never be called with false when no baseline.
		$this->store->expects( $this->never() )->method( 'set' );

		$upgrader = new \WP_Upgrader();
		$this->monitor->on_upgrade(
			$upgrader,
			array(
				'type'   => 'plugin',
				'action' => 'update',
				'plugin' => $plugin_file,
			)
		);
	}

	// -----------------------------------------------------------------------
	// Already-known hooks are not re-denied
	// -----------------------------------------------------------------------

	/** @test */
	public function known_existing_hook_is_not_re_processed(): void {
		Functions\when( 'is_dir' )->justReturn( true );

		$plugin_file = 'my-plugin/my-plugin.php';

		$this->scanner
			->method( 'scan_plugin' )
			->willReturn( array( array( 'hook' => 'existing_hook', 'type' => 'action', 'line' => 1 ) ) );

		$this->store->method( 'get_all' )->willReturn( array( 'my-plugin/my-plugin.php' => array() ) );
		$this->store->method( 'is_warmed' )->willReturn( true );

		$this->hook_tracker
			->method( 'is_new' )
			->willReturn( false ); // Not new.

		$this->store->expects( $this->never() )->method( 'set' );

		$upgrader = new \WP_Upgrader();
		$this->monitor->on_upgrade(
			$upgrader,
			array(
				'type'   => 'plugin',
				'action' => 'update',
				'plugin' => $plugin_file,
			)
		);
	}
}
