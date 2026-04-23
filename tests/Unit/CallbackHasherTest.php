<?php
/**
 * Unit tests for CallbackHasher.
 *
 * @package Smartlogix\WPHookPermissions\Tests\Unit
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Smartlogix\WPHookPermissions\Utils\CallbackHasher;

/**
 * @covers \Smartlogix\WPHookPermissions\Utils\CallbackHasher
 */
class CallbackHasherTest extends TestCase {

	/** @var CallbackHasher */
	private CallbackHasher $hasher;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->hasher = new CallbackHasher();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// -----------------------------------------------------------------------
	// hash() — persistent-stable keys
	// -----------------------------------------------------------------------

	/** @test */
	public function hash_of_string_callable_returns_the_string_itself(): void {
		$this->assertSame( 'my_function', $this->hasher->hash( 'my_function' ) );
	}

	/** @test */
	public function hash_of_array_callable_returns_class_double_colon_method(): void {
		$result = $this->hasher->hash( array( 'SomeClass', 'some_method' ) );

		$this->assertSame( 'SomeClass::some_method', $result );
	}

	/** @test */
	public function hash_of_object_array_callable_uses_class_name(): void {
		$obj    = new \stdClass();
		$result = $this->hasher->hash( array( $obj, 'some_method' ) );

		$this->assertSame( 'stdClass::some_method', $result );
	}

	/** @test */
	public function hash_of_closure_returns_file_colon_line(): void {
		$closure = static function () {};
		$result  = $this->hasher->hash( $closure );

		$ref      = new \ReflectionFunction( $closure );
		$expected = $ref->getFileName() . ':' . $ref->getStartLine();

		$this->assertSame( $expected, $result );
	}

	/** @test */
	public function hash_is_stable_across_two_calls_for_same_closure(): void {
		$closure = static function () {};

		$this->assertSame(
			$this->hasher->hash( $closure ),
			$this->hasher->hash( $closure )
		);
	}

	/** @test */
	public function two_distinct_string_functions_produce_different_hashes(): void {
		$this->assertNotSame(
			$this->hasher->hash( 'func_a' ),
			$this->hasher->hash( 'func_b' )
		);
	}

	// -----------------------------------------------------------------------
	// request_key() — per-request unique keys
	// -----------------------------------------------------------------------

	/** @test */
	public function request_key_of_closure_includes_spl_object_id(): void {
		$closure = static function () {};
		$key     = $this->hasher->request_key( $closure );

		$ref     = new \ReflectionFunction( $closure );
		$prefix  = $ref->getFileName() . ':' . $ref->getStartLine() . ':';

		$this->assertStringStartsWith( $prefix, $key );
	}

	/** @test */
	public function two_distinct_closures_produce_different_request_keys(): void {
		$a = static function () {};
		$b = static function () {};

		$this->assertNotSame(
			$this->hasher->request_key( $a ),
			$this->hasher->request_key( $b )
		);
	}

	/** @test */
	public function two_distinct_objects_of_same_class_produce_different_request_keys(): void {
		$obj1 = new \stdClass();
		$obj2 = new \stdClass();

		$key1 = $this->hasher->request_key( array( $obj1, 'my_method' ) );
		$key2 = $this->hasher->request_key( array( $obj2, 'my_method' ) );

		$this->assertNotSame( $key1, $key2 );
	}

	/** @test */
	public function request_key_of_static_class_array_has_no_object_suffix(): void {
		$key = $this->hasher->request_key( array( 'SomeClass', 'some_method' ) );

		$this->assertSame( 'SomeClass::some_method', $key );
	}

	// -----------------------------------------------------------------------
	// label()
	// -----------------------------------------------------------------------

	/** @test */
	public function label_of_string_callable_returns_the_string(): void {
		// Brain\Monkey stubs wp_basename.
		Functions\expect( 'wp_basename' )->never();

		$this->assertSame( 'my_function', $this->hasher->label( 'my_function' ) );
	}

	/** @test */
	public function label_of_array_callable_returns_class_double_colon_method(): void {
		$this->assertSame( 'Foo::bar', $this->hasher->label( array( 'Foo', 'bar' ) ) );
	}

	/** @test */
	public function label_of_closure_includes_filename_and_line(): void {
		Functions\expect( 'wp_basename' )->once()->andReturnUsing(
			static fn( string $path ) => basename( $path )
		);

		$closure = static function () {};
		$label   = $this->hasher->label( $closure );

		$this->assertStringStartsWith( 'Closure in ', $label );
	}
}
