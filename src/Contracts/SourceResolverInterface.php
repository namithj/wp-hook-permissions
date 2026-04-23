<?php
/**
 * Source resolver contract.
 *
 * @package Smartlogix\WPHookPermissions\Contracts
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves a callable to the plugin main file that owns it.
 *
 * @since 0.1.0
 */
interface SourceResolverInterface {

	/**
	 * Resolves a callback to its owning plugin's relative main file path.
	 *
	 * Returns null when the callback belongs to WordPress core, an MU plugin,
	 * or cannot be attributed (unknown source — caller should treat as allowed).
	 *
	 * @since  0.1.0
	 * @param  callable|array|string $callback The callback to resolve.
	 * @return string|null Relative plugin path (e.g., 'my-plugin/my-plugin.php') or null.
	 */
	public function resolve( $callback ): ?string;
}
