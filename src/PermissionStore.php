<?php
/**
 * Permission store: persists and serves per-plugin, per-hook permission flags.
 *
 * @package Smartlogix\WPHookPermissions
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions;

use Smartlogix\WPHookPermissions\Contracts\PermissionStoreInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Persists per-plugin, per-hook permission flags in wp_options.
 *
 * Data is stored under the 'wphp_permissions' key with autoload=no.
 * On each request the store is warmed once via a single get_option() call,
 * then all reads are O(1) in-memory lookups.
 *
 * Schema v1:
 * {
 *   "_schema": 1,
 *   "hello-dolly/hello.php": {
 *     "the_content": true,
 *     "admin_init":  false
 *   }
 * }
 *
 * Absence of a plugin key means the plugin has never been baselined → allow-all
 * (legacy-friendly default).  Only an explicit false value blocks a hook.
 *
 * @since 0.1.0
 */
class PermissionStore implements PermissionStoreInterface {

	/**
	 * WordPress option key.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const OPTION_KEY = 'wphp_permissions';

	/**
	 * Current schema version stored in the option payload.
	 *
	 * @since 0.1.0
	 * @var int
	 */
	const SCHEMA_VERSION = 1;

	/**
	 * In-memory permission map: [ plugin_file => [ hook => bool ] ].
	 *
	 * @since 0.1.0
	 * @var array<string, array<string, bool>>
	 */
	private array $map = [];

	/**
	 * Whether warm() has been called and the map is populated from DB.
	 *
	 * @since 0.1.0
	 * @var bool
	 */
	private bool $warmed = false;

	/**
	 * Whether the in-memory map has uncommitted changes.
	 *
	 * @since 0.1.0
	 * @var bool
	 */
	private bool $dirty = false;

	/**
	 * {@inheritdoc}
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function warm(): void {
		if ( $this->warmed ) {
			return;
		}

		$raw = get_option( self::OPTION_KEY, [] );

		if ( ! is_array( $raw ) ) {
			$raw = [];
		}

		$this->map = $this->migrate( $raw );
		unset( $this->map['_schema'] ); // Strip metadata key; stored separately on save.
		$this->warmed = true;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since  0.1.0
	 * @return bool
	 */
	public function is_warmed(): bool {
		return $this->warmed;
	}

	/**
	 * {@inheritdoc}
	 *
	 * Absence of a plugin entry → legacy-allow (true).
	 * Absence of a hook entry within a known plugin → legacy-allow (true).
	 * Explicit false value → denied.
	 *
	 * @since  0.1.0
	 * @param  string $plugin_file Relative plugin path.
	 * @param  string $hook        Hook name.
	 * @return bool
	 */
	public function is_allowed( string $plugin_file, string $hook ): bool {
		if ( ! $this->warmed ) {
			// Store not yet warmed (very early bootstrap) — fail-open.
			return true;
		}

		if ( ! array_key_exists( $plugin_file, $this->map ) ) {
			// Unknown plugin: allow until explicitly baselined.
			return true;
		}

		if ( ! array_key_exists( $hook, $this->map[ $plugin_file ] ) ) {
			// Plugin known but hook not yet mapped → allow.
			return true;
		}

		return (bool) $this->map[ $plugin_file ][ $hook ];
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since  0.1.0
	 * @param  string $plugin_file Relative plugin path.
	 * @param  string $hook        Hook name.
	 * @param  bool   $allowed     Permission flag.
	 * @return void
	 */
	public function set( string $plugin_file, string $hook, bool $allowed ): void {
		if ( ! array_key_exists( $plugin_file, $this->map ) ) {
			$this->map[ $plugin_file ] = [];
		}

		$this->map[ $plugin_file ][ $hook ] = $allowed;
		$this->dirty                        = true;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since  0.1.0
	 * @param  string $plugin_file Relative plugin path.
	 * @return void
	 */
	public function allow_all_for_plugin( string $plugin_file ): void {
		if ( ! array_key_exists( $plugin_file, $this->map ) ) {
			$this->map[ $plugin_file ] = [];
			$this->dirty               = true;
		}
	}

	/**
	 * Removes all stored permissions for the given plugin file.
	 *
	 * @since  0.1.0
	 * @param  string $plugin_file Relative plugin path.
	 * @return void
	 */
	public function remove_plugin( string $plugin_file ): void {
		if ( array_key_exists( $plugin_file, $this->map ) ) {
			unset( $this->map[ $plugin_file ] );
			$this->dirty = true;
		}
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function save(): void {
		if ( ! $this->dirty ) {
			return;
		}

		$this->map['_schema'] = self::SCHEMA_VERSION;
		update_option( self::OPTION_KEY, $this->map, false );
		$this->dirty = false;
	}

	/**
	 * Returns the full in-memory permission map.
	 *
	 * @since  0.1.0
	 * @return array<string, array<string, bool>>
	 */
	public function get_all(): array {
		return $this->map;
	}

	/**
	 * Returns all hook→bool permissions for a specific plugin file.
	 *
	 * @since  0.1.0
	 * @param  string $plugin_file Relative plugin path.
	 * @return array<string, bool>
	 */
	public function get_for_plugin( string $plugin_file ): array {
		if ( isset( $this->map[ $plugin_file ] ) ) {
			return $this->map[ $plugin_file ];
		}

		return [];
	}

	/**
	 * Migrates legacy option formats to the current schema.
	 *
	 * Version 0: bare plugin → hooks map without a _schema key.
	 * Version 1: same map wrapped with "_schema": 1.
	 *
	 * @since  0.1.0
	 * @param  array<mixed> $raw Raw option value from wp_options.
	 * @return array<string, array<string, bool>>
	 */
	private function migrate( array $raw ): array {
		$version = isset( $raw['_schema'] ) ? (int) $raw['_schema'] : 0;

		if ( 0 === $version ) {
			// v0 → v1: add schema header; all existing entries are already valid.
			unset( $raw['_schema'] );
			$migrated = [ '_schema' => self::SCHEMA_VERSION ];

			foreach ( $raw as $plugin_file => $hooks ) {
				if ( is_string( $plugin_file ) && is_array( $hooks ) ) {
					$migrated[ $plugin_file ] = $hooks;
				}
			}

			return $migrated;
		}

		return $raw;
	}
}
