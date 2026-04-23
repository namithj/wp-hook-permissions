<?php
/**
 * Unit tests for StaticScanner.
 *
 * @package Smartlogix\WPHookPermissions\Tests\Unit
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Tests\Unit;

use Brain\Monkey;
use PHPUnit\Framework\TestCase;
use Smartlogix\WPHookPermissions\Scanner\StaticScanner;

/**
 * @covers \Smartlogix\WPHookPermissions\Scanner\StaticScanner
 */
class StaticScannerTest extends TestCase {

	/** @var StaticScanner */
	private StaticScanner $scanner;

	/** @var string Temporary directory for inline test files. */
	private string $temp_dir;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->scanner  = new StaticScanner();
		$this->temp_dir = sys_get_temp_dir() . '/wphp_scanner_' . uniqid( '', true );
		mkdir( $this->temp_dir, 0777, true );
	}

	protected function tearDown(): void {
		$this->remove_dir( $this->temp_dir );
		Monkey\tearDown();
		parent::tearDown();
	}

	// -----------------------------------------------------------------------
	// scan_file() — literal hook names
	// -----------------------------------------------------------------------

	/** @test */
	public function it_finds_add_action_with_literal_hook_name(): void {
		$file = $this->write_php( "<?php\nadd_action( 'init', 'my_fn' );\n" );

		$results = $this->scanner->scan_file( $file );

		$this->assertCount( 1, $results );
		$this->assertSame( 'init', $results[0]['hook'] );
		$this->assertSame( 'action', $results[0]['type'] );
	}

	/** @test */
	public function it_finds_add_filter_with_literal_hook_name(): void {
		$file = $this->write_php( "<?php\nadd_filter( 'the_content', 'my_fn' );\n" );

		$results = $this->scanner->scan_file( $file );

		$this->assertCount( 1, $results );
		$this->assertSame( 'the_content', $results[0]['hook'] );
		$this->assertSame( 'filter', $results[0]['type'] );
	}

	/** @test */
	public function it_finds_namespaced_add_action_call(): void {
		$file = $this->write_php( "<?php\n\\add_action( 'admin_init', 'my_fn' );\n" );

		$results = $this->scanner->scan_file( $file );

		$this->assertCount( 1, $results );
		$this->assertSame( 'admin_init', $results[0]['hook'] );
	}

	/** @test */
	public function it_records_dynamic_hook_name_as_sentinel(): void {
		$file = $this->write_php( "<?php\n\$hook = 'init';\nadd_action( \$hook, 'fn' );\n" );

		$results = $this->scanner->scan_file( $file );

		$this->assertCount( 1, $results );
		$this->assertSame( StaticScanner::DYNAMIC_HOOK, $results[0]['hook'] );
	}

	// -----------------------------------------------------------------------
	// scan_file() — comments and strings are ignored
	// -----------------------------------------------------------------------

	/** @test */
	public function it_ignores_add_action_inside_a_php_comment(): void {
		$file = $this->write_php( "<?php\n// add_action( 'init', 'fn' );\n" );

		$results = $this->scanner->scan_file( $file );

		$this->assertCount( 0, $results );
	}

	/** @test */
	public function it_ignores_add_action_inside_a_string_literal(): void {
		$file = $this->write_php( "<?php\n\$s = \"add_action( 'init', 'fn' )\";\n" );

		$results = $this->scanner->scan_file( $file );

		$this->assertCount( 0, $results );
	}

	/** @test */
	public function it_ignores_add_action_inside_a_doc_comment(): void {
		$file = $this->write_php(
			"<?php\n/** @see add_action( 'init', 'fn' ) */\nfunction foo() {}\n"
		);

		$results = $this->scanner->scan_file( $file );

		$this->assertCount( 0, $results );
	}

	// -----------------------------------------------------------------------
	// scan_file() — multiple registrations
	// -----------------------------------------------------------------------

	/** @test */
	public function it_finds_multiple_registrations_in_one_file(): void {
		$file = $this->write_php(
			"<?php\nadd_action( 'init', 'fn_a' );\nadd_filter( 'the_title', 'fn_b' );\n"
		);

		$results = $this->scanner->scan_file( $file );

		$this->assertCount( 2, $results );
	}

	// -----------------------------------------------------------------------
	// scan_plugin() — directory scanning
	// -----------------------------------------------------------------------

	/** @test */
	public function scan_plugin_finds_registrations_across_multiple_files(): void {
		$this->write_php( "<?php\nadd_action( 'init', 'a' );\n", 'a.php' );
		$this->write_php( "<?php\nadd_filter( 'the_content', 'b' );\n", 'b.php' );

		$results = $this->scanner->scan_plugin( $this->temp_dir );

		$hooks = array_column( $results, 'hook' );
		$this->assertContains( 'init', $hooks );
		$this->assertContains( 'the_content', $hooks );
	}

	/** @test */
	public function scan_plugin_returns_empty_for_empty_directory(): void {
		$empty_dir = $this->temp_dir . '/empty_' . uniqid( '', true );
		mkdir( $empty_dir );

		$results = $this->scanner->scan_plugin( $empty_dir );

		$this->assertSame( array(), $results );

		rmdir( $empty_dir );
	}

	// -----------------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------------

	private function write_php( string $content, string $filename = 'plugin.php' ): string {
		$path = $this->temp_dir . '/' . $filename;
		file_put_contents( $path, $content );

		return $path;
	}

	private function remove_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}

		rmdir( $dir );
	}
}
