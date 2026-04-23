<?php
/**
 * Unit tests for HookGrouper.
 *
 * @package Smartlogix\WPHookPermissions\Tests\Unit
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use PHPUnit\Framework\TestCase;
use Smartlogix\WPHookPermissions\Utils\HookGrouper;

/**
 * @covers \Smartlogix\WPHookPermissions\Utils\HookGrouper
 */
class HookGrouperTest extends TestCase {

	/** @var HookGrouper */
	private HookGrouper $grouper;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->grouper = new HookGrouper( dirname( __DIR__ ) . '/Fixtures/hooks-test.json' );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// -----------------------------------------------------------------------
	// Default map
	// -----------------------------------------------------------------------

	/**
	 * @test
	 * @dataProvider default_group_provider
	 */
	public function it_returns_expected_group_for_default_hooks( string $hook, string $expected_group ): void {
		// Stub apply_filters to return the input unchanged (no custom map).
		Filters\expectApplied( 'wphp/hook_groups' )
			->once()
			->andReturnFirstArg();

		// Reset resolved map to force a fresh lookup.
		$ref  = new \ReflectionClass( $this->grouper );
		$prop = $ref->getProperty( 'resolved_map' );
		$prop->setAccessible( true );
		$prop->setValue( $this->grouper, null );

		$this->assertSame( $expected_group, $this->grouper->group_for( $hook ) );
	}

	public function default_group_provider(): array {
		return array(
			'init → system'          => array( 'init',          'system' ),
			'admin_init → admin'     => array( 'admin_init',    'admin' ),
			'wp_head → frontend'     => array( 'wp_head',       'frontend' ),
			'the_content → content'  => array( 'the_content',   'content' ),
			'pre_get_posts → db'     => array( 'pre_get_posts',  'database' ),
			'wp_login → auth'        => array( 'wp_login',       'auth' ),
		);
	}

	/** @test */
	public function it_returns_other_for_unknown_hook(): void {
		Filters\expectApplied( 'wphp/hook_groups' )->once()->andReturnFirstArg();

		$ref  = new \ReflectionClass( $this->grouper );
		$prop = $ref->getProperty( 'resolved_map' );
		$prop->setAccessible( true );
		$prop->setValue( $this->grouper, null );

		$this->assertSame( HookGrouper::GROUP_OTHER, $this->grouper->group_for( 'my_custom_hook' ) );
	}

	// -----------------------------------------------------------------------
	// Filter override
	// -----------------------------------------------------------------------

	/** @test */
	public function wphp_hook_groups_filter_can_override_default_mapping(): void {
		Filters\expectApplied( 'wphp/hook_groups' )
			->once()
			->andReturnUsing( static function ( array $map ): array {
				$map['init'] = 'custom_group';
				return $map;
			} );

		$ref  = new \ReflectionClass( $this->grouper );
		$prop = $ref->getProperty( 'resolved_map' );
		$prop->setAccessible( true );
		$prop->setValue( $this->grouper, null );

		$this->assertSame( 'custom_group', $this->grouper->group_for( 'init' ) );
	}

	/** @test */
	public function invalid_filter_return_falls_back_to_defaults(): void {
		Filters\expectApplied( 'wphp/hook_groups' )
			->once()
			->andReturn( 'not-an-array' ); // Invalid return.

		$ref  = new \ReflectionClass( $this->grouper );
		$prop = $ref->getProperty( 'resolved_map' );
		$prop->setAccessible( true );
		$prop->setValue( $this->grouper, null );

		// Should fall back to defaults, not crash.
		$this->assertSame( 'system', $this->grouper->group_for( 'init' ) );
	}

	// -----------------------------------------------------------------------
	// get_groups()
	// -----------------------------------------------------------------------

	/** @test */
	public function get_groups_returns_all_seven_expected_categories(): void {
		$expected = array( 'system', 'admin', 'frontend', 'content', 'database', 'auth', 'other' );

		$this->assertSame( $expected, $this->grouper->get_groups() );
	}
}
