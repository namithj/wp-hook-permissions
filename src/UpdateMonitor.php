<?php
/**
 * Update monitor: detects new hooks when a plugin is updated.
 *
 * @package Smartlogix\WPHookPermissions
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions;

use Smartlogix\WPHookPermissions\Admin\Notices;
use Smartlogix\WPHookPermissions\Scanner\StaticScanner;

defined( 'ABSPATH' ) || exit;

/**
 * Responds to WordPress plugin upgrades by re-scanning for hook registrations.
 *
 * On every successful plugin upgrade the monitor:
 *   1. Runs the StaticScanner against the updated plugin's directory.
 *   2. Compares discovered hooks against the existing inventory.
 *   3. Records new hooks in the inventory with a deny-by-default permission.
 *   4. Queues an admin notice if any new hooks were found.
 *
 * Hooked on 'upgrader_process_complete' (is_admin() context only).
 *
 * @since 0.1.0
 */
class UpdateMonitor {

	/**
	 * Static PHP file scanner for detecting hook registrations.
	 *
	 * @since 0.1.0
	 * @var StaticScanner
	 */
	private StaticScanner $scanner;

	/**
	 * Hook inventory tracker that records known callbacks.
	 *
	 * @since 0.1.0
	 * @var HookTracker
	 */
	private HookTracker $tracker;

	/**
	 * Permission store for reading and updating hook allow/deny rules.
	 *
	 * @since 0.1.0
	 * @var PermissionStore
	 */
	private PermissionStore $store;

	/**
	 * Admin notices handler for queuing new-hook alerts.
	 *
	 * @since 0.1.0
	 * @var Notices
	 */
	private Notices $notices;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 * @param StaticScanner   $scanner  Static PHP file scanner.
	 * @param HookTracker     $tracker  Hook inventory.
	 * @param PermissionStore $store    Permission store.
	 * @param Notices         $notices  Admin notices.
	 */
	public function __construct(
		StaticScanner $scanner,
		HookTracker $tracker,
		PermissionStore $store,
		Notices $notices
	) {
		$this->scanner = $scanner;
		$this->tracker = $tracker;
		$this->store   = $store;
		$this->notices = $notices;
	}

	/**
	 * Processes a completed upgrade and scans for new hook registrations.
	 *
	 * Hooked on 'upgrader_process_complete'.
	 *
	 * @since  0.1.0
	 * @param  \WP_Upgrader         $upgrader The upgrader instance (unused, satisfies hook signature).
	 * @param  array<string, mixed> $options  Upgrade options from WP core.
	 * @return void
	 */
	public function on_upgrade( \WP_Upgrader $upgrader, array $options ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		if ( ! isset( $options['type'] ) || 'plugin' !== $options['type'] ) {
			return;
		}

		$plugins = $this->extract_plugin_files( $options );

		if ( empty( $plugins ) ) {
			return;
		}

		foreach ( $plugins as $plugin_file ) {
			$this->process_plugin( $plugin_file );
		}

		// Persist any inventory / permission changes made during this request.
		$this->tracker->save();
		$this->store->save();
	}

	/**
	 * Scans a single plugin for new hooks and updates the inventory + permissions.
	 *
	 * @since  0.1.0
	 * @param  string $plugin_file Relative plugin path (e.g., 'my-plugin/my-plugin.php').
	 * @return void
	 */
	private function process_plugin( string $plugin_file ): void {
		$plugin_dir = WP_PLUGIN_DIR . '/' . dirname( $plugin_file );

		if ( ! is_dir( $plugin_dir ) ) {
			return;
		}

		$scan_results = $this->scanner->scan_plugin( $plugin_dir );
		$new_hooks    = [];

		foreach ( $scan_results as $entry ) {
			$hook = (string) $entry['hook'];

			// Skip dynamic hooks — we can't set a deterministic permission.
			if ( \Smartlogix\WPHookPermissions\Scanner\StaticScanner::DYNAMIC_HOOK === $hook ) {
				continue;
			}

			if ( ! $this->tracker->is_new( $plugin_file, $hook, 'static' ) ) {
				continue;
			}

			// Record in inventory.
			$this->tracker->record(
				$plugin_file,
				$hook,
				'static',
				'(static scan)'
			);

			// Deny new hooks by default.
			if ( ! $this->store->is_warmed() ) {
				$this->store->warm();
			}

			// Only deny if this plugin already has a baseline entry; if it's
			// completely new to the store, the legacy-allow policy applies
			// (no entry = allowed).  Deny only when there IS a baseline.
			if ( array_key_exists( $plugin_file, $this->store->get_all() ) ) {
				$this->store->set( $plugin_file, $hook, false );
				$new_hooks[] = $hook;
			}
		}

		if ( ! empty( $new_hooks ) ) {
			$this->queue_new_hooks_notice( $plugin_file, $new_hooks );
		}
	}

	/**
	 * Queues an admin notice listing the new hooks detected in a plugin update.
	 *
	 * @since  0.1.0
	 * @param  string   $plugin_file Relative plugin path.
	 * @param  string[] $new_hooks   Hook names that are new.
	 * @return void
	 */
	private function queue_new_hooks_notice( string $plugin_file, array $new_hooks ): void {
		$manage_url = add_query_arg(
			[
				'page'   => \Smartlogix\WPHookPermissions\Admin\UI::PAGE_SLUG,
				'plugin' => rawurlencode( $plugin_file ),
			],
			admin_url( 'tools.php' )
		);

		$hook_list = implode( ', ', array_map( 'esc_html', $new_hooks ) );

		$this->notices->add(
			'new-hooks-' . sanitize_key( $plugin_file ),
			sprintf(
				/* translators: 1: Plugin file, 2: Comma-separated hook names, 3: URL. */
				__( '<strong>%1$s</strong> registered new hooks after update: %2$s. These have been <strong>denied by default</strong>. <a href="%3$s">Review permissions</a>.', 'wp-hook-permissions' ),
				esc_html( $plugin_file ),
				$hook_list,
				esc_url( $manage_url )
			),
			'warning'
		);
	}

	/**
	 * Extracts plugin relative file paths from upgrader options.
	 *
	 * Handles both single-plugin and bulk-update scenarios.
	 *
	 * @since  0.1.0
	 * @param  array<string, mixed> $options Upgrade options.
	 * @return string[] List of relative plugin file paths.
	 */
	private function extract_plugin_files( array $options ): array {
		$plugins = [];

		// Bulk update: array of plugin files.
		if ( isset( $options['plugins'] ) && is_array( $options['plugins'] ) ) {
			foreach ( $options['plugins'] as $plugin ) {
				if ( is_string( $plugin ) ) {
					$plugins[] = $plugin;
				}
			}

			return $plugins;
		}

		// Single plugin: 'plugin' key.
		if ( isset( $options['plugin'] ) && is_string( $options['plugin'] ) ) {
			$plugins[] = $options['plugin'];
		}

		return $plugins;
	}
}
