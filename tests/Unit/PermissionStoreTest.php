<?php
/**
 * Unit tests for PermissionStore.
 *
 * @package Smartlogix\WPHookPermissions\Tests\Unit
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Smartlogix\WPHookPermissions\PermissionStore;

/**
 * @covers \Smartlogix\WPHookPermissions\PermissionStore
 */
class PermissionStoreTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// -----------------------------------------------------------------------
	// warm()
	// -----------------------------------------------------------------------

	/** @test */
	public function it_reads_option_exactly_once_on_repeated_warm_calls(): void {
		Functions\expect( 'get_option' )
			->once()
			->with( PermissionStore::OPTION_KEY, array() )
			->andReturn( array( '_schema' => 1 ) );

		$store = new PermissionStore();
		$store->warm();
		$store->warm(); // Second call must not hit DB.

		$this->assertTrue( $store->is_warmed() );
	}

	/** @test */
	public function it_handles_non_array_option_value_gracefully(): void {
		Functions\expect( 'get_option' )
			->once()
			->andReturn( false );

		$store = new PermissionStore();
		$store->warm();

		$this->assertEmpty( $store->get_all() );
	}

	// -----------------------------------------------------------------------
	// is_allowed()
	// -----------------------------------------------------------------------

	/** @test */
	public function it_returns_true_when_store_is_not_warmed(): void {
		$store = new PermissionStore();
		// No warm() call — store is cold.
		$this->assertTrue( $store->is_allowed( 'some-plugin/plugin.php', 'init' ) );
	}

	/** @test */
	public function it_returns_true_for_unknown_plugin_after_warm(): void {
		Functions\expect( 'get_option' )->once()->andReturn( array() );

		$store = new PermissionStore();
		$store->warm();

		$this->assertTrue( $store->is_allowed( 'never-seen/never-seen.php', 'init' ) );
	}

	/** @test */
	public function it_returns_true_for_unmapped_hook_on_known_plugin(): void {
		Functions\expect( 'get_option' )
			->once()
			->andReturn( array(
				'_schema'              => 1,
				'hello-dolly/hello.php' => array( 'the_content' => true ),
			) );

		$store = new PermissionStore();
		$store->warm();

		// 'admin_init' is not in the map for this plugin → allow.
		$this->assertTrue( $store->is_allowed( 'hello-dolly/hello.php', 'admin_init' ) );
	}

	/** @test */
	public function it_returns_false_for_explicitly_denied_hook(): void {
		Functions\expect( 'get_option' )
			->once()
			->andReturn( array(
				'_schema'              => 1,
				'hello-dolly/hello.php' => array( 'the_content' => false ),
			) );

		$store = new PermissionStore();
		$store->warm();

		$this->assertFalse( $store->is_allowed( 'hello-dolly/hello.php', 'the_content' ) );
	}

	/** @test */
	public function it_returns_true_for_explicitly_allowed_hook(): void {
		Functions\expect( 'get_option' )
			->once()
			->andReturn( array(
				'_schema'              => 1,
				'hello-dolly/hello.php' => array( 'the_content' => true ),
			) );

		$store = new PermissionStore();
		$store->warm();

		$this->assertTrue( $store->is_allowed( 'hello-dolly/hello.php', 'the_content' ) );
	}

	// -----------------------------------------------------------------------
	// set() + save()
	// -----------------------------------------------------------------------

	/** @test */
	public function it_persists_changes_with_autoload_false(): void {
		Functions\expect( 'get_option' )->once()->andReturn( array() );
		Functions\expect( 'update_option' )
			->once()
			->with( PermissionStore::OPTION_KEY, \Mockery::type( 'array' ), false );

		$store = new PermissionStore();
		$store->warm();
		$store->set( 'foo/foo.php', 'init', false );
		$store->save();

		// No exception = pass.
		$this->assertTrue( true );
	}

	/** @test */
	public function it_does_not_call_update_option_when_not_dirty(): void {
		Functions\expect( 'get_option' )->once()->andReturn( array() );
		Functions\expect( 'update_option' )->never();

		$store = new PermissionStore();
		$store->warm();
		$store->save();

		// update_option() must NOT have been called (verified by the 'never' expectation above).
		$this->assertTrue( true );
	}

	/** @test */
	public function set_reflects_immediately_in_is_allowed(): void {
		Functions\expect( 'get_option' )->once()->andReturn( array() );

		$store = new PermissionStore();
		$store->warm();
		$store->set( 'foo/foo.php', 'the_content', false );

		$this->assertFalse( $store->is_allowed( 'foo/foo.php', 'the_content' ) );
	}

	// -----------------------------------------------------------------------
	// Schema migration (v0 → v1)
	// -----------------------------------------------------------------------

	/** @test */
	public function it_migrates_v0_payload_to_v1_on_warm(): void {
		// v0: no _schema key.
		Functions\expect( 'get_option' )
			->once()
			->andReturn( array(
				'hello-dolly/hello.php' => array( 'the_content' => true ),
			) );

		$store = new PermissionStore();
		$store->warm();

		$all = $store->get_all();

		// _schema is stripped from the in-memory map after migration.
		$this->assertArrayNotHasKey( '_schema', $all );
		$this->assertTrue( $all['hello-dolly/hello.php']['the_content'] );
	}

	// -----------------------------------------------------------------------
	// allow_all_for_plugin()
	// -----------------------------------------------------------------------

	/** @test */
	public function allow_all_for_plugin_creates_empty_entry_for_new_plugin(): void {
		Functions\expect( 'get_option' )->once()->andReturn( array() );

		$store = new PermissionStore();
		$store->warm();
		$store->allow_all_for_plugin( 'new-plugin/new-plugin.php' );

		$this->assertArrayHasKey( 'new-plugin/new-plugin.php', $store->get_all() );
	}

	/** @test */
	public function allow_all_for_plugin_is_idempotent(): void {
		Functions\expect( 'get_option' )->once()->andReturn( array(
			'_schema'                  => 1,
			'new-plugin/new-plugin.php' => array( 'init' => true ),
		) );

		$store = new PermissionStore();
		$store->warm();
		$store->allow_all_for_plugin( 'new-plugin/new-plugin.php' );

		// The existing hook permission must not be cleared.
		$this->assertTrue( $store->is_allowed( 'new-plugin/new-plugin.php', 'init' ) );
	}
}
