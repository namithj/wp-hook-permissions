<?php
/**
 * Permission store contract.
 *
 * @package Smartlogix\WPHookPermissions\Contracts
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Defines the interface for reading and writing per-plugin, per-hook permissions.
 *
 * @since 0.1.0
 */
interface PermissionStoreInterface {

	/**
	 * Loads the permission map from persistent storage into memory.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function warm(): void;

	/**
	 * Returns whether the store has been warmed.
	 *
	 * @since  0.1.0
	 * @return bool
	 */
	public function is_warmed(): bool;

	/**
	 * Returns whether a specific hook is allowed for the given plugin file.
	 *
	 * @since  0.1.0
	 * @param  string $plugin_file Relative plugin path (e.g., 'hello-dolly/hello.php').
	 * @param  string $hook        WordPress hook name.
	 * @return bool
	 */
	public function is_allowed( string $plugin_file, string $hook ): bool;

	/**
	 * Sets the permission flag for a plugin × hook pair.
	 *
	 * @since  0.1.0
	 * @param  string $plugin_file Relative plugin path.
	 * @param  string $hook        WordPress hook name.
	 * @param  bool   $allowed     Whether execution is permitted.
	 * @return void
	 */
	public function set( string $plugin_file, string $hook, bool $allowed ): void;

	/**
	 * Records a plugin as baselined without setting any specific hook rules.
	 *
	 * Used on first-run to mark legacy plugins as allow-all without persisting
	 * per-hook entries.
	 *
	 * @since  0.1.0
	 * @param  string $plugin_file Relative plugin path.
	 * @return void
	 */
	public function allow_all_for_plugin( string $plugin_file ): void;

	/**
	 * Persists pending in-memory changes to the database.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function save(): void;
}
