<?php
/**
 * Produces stable string keys for arbitrary PHP callables.
 *
 * @package Smartlogix\WPHookPermissions\Utils
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Generates deterministic string identifiers for PHP callables.
 *
 * Two modes are provided:
 *
 * - hash()          Persistent-stable key (survives across requests).
 *                   Closures are keyed by "{file}:{line}" — rare same-line
 *                   collisions are accepted as a known trade-off.
 *
 * - request_key()   Per-request key that uniquely identifies a specific object
 *                   instance.  Uses spl_object_id() for closures and objects,
 *                   so it is NOT stable across requests but is collision-free
 *                   within a single request.  Used by ExecutionController's
 *                   decision cache and RuntimeTracker's dedup buffer.
 *
 * @since 0.1.0
 */
class CallbackHasher {

	/**
	 * Returns a persistent-stable string key for a callback.
	 *
	 * Suitable for storing in the hook inventory (survives across requests).
	 *
	 * - Closure:           "{file}:{startLine}"
	 * - [object, method]:  "{ClassName}::{method}"
	 * - [class, method]:   "{ClassName}::{method}"
	 * - string callable:   the string itself
	 *
	 * @since  0.1.0
	 * @param  callable|mixed $callback The callback to hash.
	 * @return string
	 */
	public function hash( $callback ): string {
		if ( $callback instanceof \Closure ) {
			$ref = new \ReflectionFunction( $callback );
			return $ref->getFileName() . ':' . $ref->getStartLine();
		}

		if ( is_array( $callback ) && 2 === count( $callback ) ) {
			$class  = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
			$method = (string) $callback[1];
			return $class . '::' . $method;
		}

		return (string) $callback;
	}

	/**
	 * Returns a per-request unique key for a callback.
	 *
	 * Unlike hash(), this key is stable within the current request only and
	 * must not be persisted to the database or transients.
	 *
	 * - Closure:           "{file}:{line}:{spl_object_id}"
	 * - [object, method]:  "{ClassName}::{method}:{spl_object_id}"
	 * - [class, method]:   "{ClassName}::{method}"
	 * - string callable:   the string itself
	 *
	 * @since  0.1.0
	 * @param  callable|mixed $callback The callback to key.
	 * @return string
	 */
	public function request_key( $callback ): string {
		if ( $callback instanceof \Closure ) {
			$ref = new \ReflectionFunction( $callback );
			return $ref->getFileName() . ':' . $ref->getStartLine() . ':' . spl_object_id( $callback );
		}

		if ( is_array( $callback ) && 2 === count( $callback ) ) {
			$class  = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
			$method = (string) $callback[1];
			$id     = is_object( $callback[0] ) ? ':' . spl_object_id( $callback[0] ) : '';
			return $class . '::' . $method . $id;
		}

		return (string) $callback;
	}

	/**
	 * Returns a human-readable label for a callback (for display in Admin UI).
	 *
	 * @since  0.1.0
	 * @param  callable|mixed $callback The callback to label.
	 * @return string
	 */
	public function label( $callback ): string {
		if ( $callback instanceof \Closure ) {
			$ref  = new \ReflectionFunction( $callback );
			$file = wp_basename( (string) $ref->getFileName() );
			return 'Closure in ' . $file . ':' . $ref->getStartLine();
		}

		if ( is_array( $callback ) && 2 === count( $callback ) ) {
			$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
			return $class . '::' . (string) $callback[1];
		}

		return (string) $callback;
	}
}
