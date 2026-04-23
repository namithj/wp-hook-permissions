<?php
/**
 * Parses the optional permissions.json file in a plugin's root directory.
 *
 * @package Smartlogix\WPHookPermissions\Utils
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Loads and validates a plugin-supplied permissions.json manifest.
 *
 * A plugin author may ship a permissions.json file at their plugin's root
 * to document why specific hooks are registered.  This information is
 * surfaced in the Admin UI as contextual notes alongside each hook entry.
 *
 * Format:
 *   {
 *     "init":        "Registers custom post types.",
 *     "admin_init":  "Loads plugin settings."
 *   }
 *
 * This file NEVER auto-grants permissions; it is informational only.
 *
 * @since 0.1.0
 */
class PermissionsJson {

	/**
	 * Expected filename at the plugin root.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const FILENAME = 'permissions.json';

	/**
	 * In-memory cache: [ plugin_dir => [ hook => description ] ].
	 *
	 * @since 0.1.0
	 * @var array<string, array<string, string>>
	 */
	private array $cache = [];

	/**
	 * Returns the hook→description map for a given plugin directory.
	 *
	 * Returns an empty array when:
	 *   - The file does not exist.
	 *   - The file cannot be read.
	 *   - The JSON is malformed.
	 *   - The top-level JSON value is not an object.
	 *
	 * Non-string description values are sanitised to empty string.
	 *
	 * @since  0.1.0
	 * @param  string $plugin_dir Absolute path to the plugin root.
	 * @return array<string, string> Hook name → description string.
	 */
	public function get( string $plugin_dir ): array {
		if ( array_key_exists( $plugin_dir, $this->cache ) ) {
			return $this->cache[ $plugin_dir ];
		}

		$result = $this->load( $plugin_dir );

		$this->cache[ $plugin_dir ] = $result;

		return $result;
	}

	/**
	 * Loads and validates the permissions.json file.
	 *
	 * @since  0.1.0
	 * @param  string $plugin_dir Absolute path to the plugin root.
	 * @return array<string, string>
	 */
	private function load( string $plugin_dir ): array {
		$path = trailingslashit( $plugin_dir ) . self::FILENAME;

		if ( ! file_exists( $path ) || ! is_readable( $path ) ) {
			return [];
		}

		$raw = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $raw || '' === trim( $raw ) ) {
			return [];
		}

		$decoded = json_decode( $raw, true );

		if ( JSON_ERROR_NONE !== json_last_error() ) {
			// Malformed JSON — log a PHP notice for the plugin author.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
			trigger_error(
				sprintf(
					'WP Hook Permissions: permissions.json in %s is not valid JSON (%s).',
					esc_html( $plugin_dir ),
					esc_html( json_last_error_msg() )
				),
				E_USER_NOTICE
			);

			return [];
		}

		if ( ! is_array( $decoded ) ) {
			return [];
		}

		$result = [];

		foreach ( $decoded as $hook => $description ) {
			if ( ! is_string( $hook ) ) {
				continue;
			}

			// Sanitise description: must be a non-empty string.
			$result[ sanitize_text_field( $hook ) ] = is_string( $description )
				? sanitize_text_field( $description )
				: '';
		}

		return $result;
	}
}
