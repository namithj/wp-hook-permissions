<?php
/**
 * Unit tests for PermissionsJson.
 *
 * @package Smartlogix\WPHookPermissions\Tests\Unit
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Smartlogix\WPHookPermissions\Utils\PermissionsJson;

/**
 * @covers \Smartlogix\WPHookPermissions\Utils\PermissionsJson
 */
class PermissionsJsonTest extends TestCase {

	/** @var PermissionsJson */
	private PermissionsJson $parser;

	/** @var string Temporary directory used as fake plugin root. */
	private string $temp_dir;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->parser   = new PermissionsJson();
		$this->temp_dir = sys_get_temp_dir() . '/wphp_test_' . uniqid( '', true );
		mkdir( $this->temp_dir, 0777, true );
	}

	protected function tearDown(): void {
		// Clean up temp files.
		$file = $this->temp_dir . '/' . PermissionsJson::FILENAME;

		if ( file_exists( $file ) ) {
			unlink( $file );
		}

		rmdir( $this->temp_dir );
		Monkey\tearDown();
		parent::tearDown();
	}

	// -----------------------------------------------------------------------
	// File does not exist
	// -----------------------------------------------------------------------

	/** @test */
	public function it_returns_empty_array_when_file_does_not_exist(): void {
		$result = $this->parser->get( $this->temp_dir );

		$this->assertSame( array(), $result );
	}

	// -----------------------------------------------------------------------
	// Valid JSON
	// -----------------------------------------------------------------------

	/** @test */
	public function it_parses_valid_json_and_returns_hook_descriptions(): void {
		Functions\expect( 'sanitize_text_field' )->andReturnFirstArg();
		Functions\expect( 'trailingslashit' )
			->andReturnUsing( fn( $p ) => rtrim( $p, '/' ) . '/' );

		$data = array( 'init' => 'Bootstraps the plugin.', 'admin_init' => 'Loads settings.' );
		$this->write_json( $data );

		$result = $this->parser->get( $this->temp_dir );

		$this->assertSame( 'Bootstraps the plugin.', $result['init'] );
		$this->assertSame( 'Loads settings.', $result['admin_init'] );
	}

	// -----------------------------------------------------------------------
	// Malformed / invalid JSON
	// -----------------------------------------------------------------------

	/** @test */
	public function it_returns_empty_array_and_triggers_notice_for_malformed_json(): void {
		Functions\expect( 'trailingslashit' )
			->andReturnUsing( fn( $p ) => rtrim( $p, '/' ) . '/' );
		Functions\expect( 'esc_html' )->andReturnFirstArg();

		$this->write_raw( '{invalid json' );

		$result = @$this->parser->get( $this->temp_dir ); // @ suppresses the triggered notice.

		$this->assertSame( array(), $result );
	}

	/** @test */
	public function it_returns_empty_array_when_json_is_not_an_object(): void {
		Functions\expect( 'trailingslashit' )
			->andReturnUsing( fn( $p ) => rtrim( $p, '/' ) . '/' );

		$this->write_raw( '"just a string"' );

		$result = $this->parser->get( $this->temp_dir );

		$this->assertSame( array(), $result );
	}

	// -----------------------------------------------------------------------
	// Non-string descriptions
	// -----------------------------------------------------------------------

	/** @test */
	public function it_sanitises_non_string_description_to_empty_string(): void {
		Functions\expect( 'trailingslashit' )
			->andReturnUsing( fn( $p ) => rtrim( $p, '/' ) . '/' );
		Functions\expect( 'sanitize_text_field' )->andReturnFirstArg();

		$this->write_raw( '{"init": 42, "admin_init": "valid description"}' );

		$result = $this->parser->get( $this->temp_dir );

		$this->assertSame( '', $result['init'] );
		$this->assertSame( 'valid description', $result['admin_init'] );
	}

	// -----------------------------------------------------------------------
	// Caching
	// -----------------------------------------------------------------------

	/** @test */
	public function get_returns_cached_result_on_second_call(): void {
		Functions\expect( 'trailingslashit' )
			->once()
			->andReturnUsing( fn( $p ) => rtrim( $p, '/' ) . '/' );

		// No file → empty result should still be cached.
		$this->parser->get( $this->temp_dir );
		$this->parser->get( $this->temp_dir ); // Second call should use cache.

		// If trailingslashit was called only once, the cache was used. Test passes.
		$this->assertTrue( true );
	}

	// -----------------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------------

	private function write_json( array $data ): void {
		$this->write_raw( json_encode( $data ) );
	}

	private function write_raw( string $content ): void {
		file_put_contents( $this->temp_dir . '/' . PermissionsJson::FILENAME, $content );
	}
}
