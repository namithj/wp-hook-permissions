<?php
/**
 * Hook inventory tracker: records and persists hook registrations.
 *
 * @package Smartlogix\WPHookPermissions
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions;

use Smartlogix\WPHookPermissions\Utils\CallbackHasher;
use Smartlogix\WPHookPermissions\Utils\SourceResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Maintains the canonical hook inventory.
 *
 * The inventory maps each known plugin to the hooks it registers and the
 * callbacks attached to those hooks:
 *
 *   {
 *     "hello-dolly/hello.php": {
 *       "the_content": {
 *         "{callback_hash}": {
 *           "label":      "hello_dolly",
 *           "first_seen": 1234567890
 *         }
 *       }
 *     }
 *   }
 *
 * Stored in wp_options under 'wphp_hook_inventory' (autoload: no).
 * Loaded lazily; written on shutdown after RuntimeTracker flushes its buffer.
 *
 * @since 0.1.0
 */
class HookTracker {

	/**
	 * WordPress option key for the hook inventory.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const OPTION_KEY = 'wphp_hook_inventory';

	/**
	 * In-memory inventory map.
	 *
	 * @since 0.1.0
	 * @var array<string, array<string, array<string, array<string, mixed>>>>
	 */
	private array $inventory = [];

	/**
	 * Whether the inventory has been loaded from the database.
	 *
	 * @since 0.1.0
	 * @var bool
	 */
	private bool $loaded = false;

	/**
	 * Whether there are uncommitted changes.
	 *
	 * @since 0.1.0
	 * @var bool
	 */
	private bool $dirty = false;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 */
	public function __construct() {}

	/**
	 * Loads the inventory from wp_options if not already loaded.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function load(): void {
		if ( $this->loaded ) {
			return;
		}

		$raw = get_option( self::OPTION_KEY, [] );

		$this->inventory = is_array( $raw ) ? $raw : [];
		$this->loaded    = true;
	}

	/**
	 * Records a hook registration for a specific plugin.
	 *
	 * Duplicate (plugin, hook, hash) entries are silently ignored — the first
	 * sighting wins for the first_seen timestamp.
	 *
	 * @since  0.1.0
	 * @param  string $plugin_file   Relative plugin path.
	 * @param  string $hook          Hook name.
	 * @param  string $callback_hash Persistent hash from CallbackHasher::hash().
	 * @param  string $label         Human-readable callback label.
	 * @return void
	 */
	public function record( string $plugin_file, string $hook, string $callback_hash, string $label ): void {
		$this->load();

		if ( isset( $this->inventory[ $plugin_file ][ $hook ][ $callback_hash ] ) ) {
			return;
		}

		if ( ! isset( $this->inventory[ $plugin_file ] ) ) {
			$this->inventory[ $plugin_file ] = [];
		}

		if ( ! isset( $this->inventory[ $plugin_file ][ $hook ] ) ) {
			$this->inventory[ $plugin_file ][ $hook ] = [];
		}

		$this->inventory[ $plugin_file ][ $hook ][ $callback_hash ] = [
			'label'      => $label,
			'first_seen' => time(),
		];

		$this->dirty = true;
	}

	/**
	 * Removes all tracked data for the given plugin file.
	 *
	 * Calling this marks the tracker as dirty so the next save() call will
	 * persist the removal.
	 *
	 * @since  0.1.0
	 * @param  string $plugin_file Relative plugin path.
	 * @return void
	 */
	public function remove_plugin( string $plugin_file ): void {
		$this->load();

		if ( array_key_exists( $plugin_file, $this->inventory ) ) {
			unset( $this->inventory[ $plugin_file ] );
			$this->dirty = true;
		}
	}

	/**
	 * Returns whether a callback has been seen before for this plugin × hook.
	 *
	 * @since  0.1.0
	 * @param  string $plugin_file   Relative plugin path.
	 * @param  string $hook          Hook name.
	 * @param  string $callback_hash Persistent callback hash.
	 * @return bool   True if this is a previously-unseen combination.
	 */
	public function is_new( string $plugin_file, string $hook, string $callback_hash ): bool {
		$this->load();

		return ! isset( $this->inventory[ $plugin_file ][ $hook ][ $callback_hash ] );
	}

	/**
	 * Returns all inventory entries for a specific plugin.
	 *
	 * @since  0.1.0
	 * @param  string $plugin_file Relative plugin path.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public function get_for_plugin( string $plugin_file ): array {
		$this->load();

		return $this->inventory[ $plugin_file ] ?? [];
	}

	/**
	 * Returns the complete inventory.
	 *
	 * @since  0.1.0
	 * @return array<string, array<string, array<string, array<string, mixed>>>>
	 */
	public function get_all(): array {
		$this->load();

		return $this->inventory;
	}

	/**
	 * Returns all plugin files present in the inventory.
	 *
	 * @since  0.1.0
	 * @return string[]
	 */
	public function get_tracked_plugins(): array {
		$this->load();

		return array_keys( $this->inventory );
	}

	/**
	 * Persists the inventory to wp_options if it has uncommitted changes.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function save(): void {
		if ( ! $this->dirty ) {
			return;
		}

		update_option( self::OPTION_KEY, $this->inventory, false );
		$this->dirty = false;
	}
}
