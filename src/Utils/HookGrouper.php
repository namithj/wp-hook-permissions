<?php
/**
 * Hook grouper: categorises hook names into logical display groups.
 *
 * @package Smartlogix\WPHookPermissions\Utils
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Maps WordPress hook names to display categories for the Admin UI.
 *
 * Group assignments are loaded from src/Data/hooks.json, which is generated
 * by running `composer run sync-hooks`.  Third-party plugins may extend or
 * override any assignment via the 'wphp/hook_groups' filter.
 *
 * Available groups: system, admin, frontend, content, database, auth, other.
 *
 * @since 0.1.0
 */
class HookGrouper {

	/**
	 * Group identifier returned for hooks that have no explicit mapping.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const GROUP_OTHER = 'other';

	/**
	 * Absolute path to the hooks JSON data file.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	private string $json_path;

	/**
	 * Resolved hook→group map (loaded from JSON + filtered overrides).
	 *
	 * Null until first use.
	 *
	 * @since 0.1.0
	 * @var array<string, string>|null
	 */
	private ?array $resolved_map = null;

	/**
	 * Hook→description map loaded from hooks.json.
	 *
	 * Null until first use.
	 *
	 * @since 0.2.0
	 * @var array<string, string>|null
	 */
	private ?array $descriptions = null;

	/**
	 * Constructor.
	 *
	 * @since 0.2.0
	 * @param string $json_path Optional override for the hooks JSON file path.
	 *                          Defaults to src/Data/hooks.json relative to this file.
	 */
	public function __construct( string $json_path = '' ) {
		$this->json_path = '' !== $json_path
			? $json_path
			: dirname( __DIR__ ) . '/Data/hooks.json';
	}

	/**
	 * Returns the display group for a given hook name.
	 *
	 * @since  0.1.0
	 * @param  string $hook Hook name.
	 * @return string Group identifier.
	 */
	public function group_for( string $hook ): string {
		return $this->get_map()[ $hook ] ?? self::GROUP_OTHER;
	}

	/**
	 * Returns the WP core description for a given hook name.
	 *
	 * Returns an empty string for unknown hooks or when hooks.json is unavailable.
	 *
	 * @since  0.2.0
	 * @param  string $hook Hook name.
	 * @return string
	 */
	public function description_for( string $hook ): string {
		if ( null === $this->descriptions ) {
			$this->load_descriptions();
		}

		return $this->descriptions[ $hook ] ?? '';
	}

	/**
	 * Returns all available group identifiers.
	 *
	 * @since  0.1.0
	 * @return string[]
	 */
	public function get_groups(): array {
		return [ 'system', 'admin', 'frontend', 'content', 'database', 'auth', self::GROUP_OTHER ];
	}

	/**
	 * Returns the resolved hook→group map, applying the 'wphp/hook_groups' filter.
	 *
	 * The filter receives and must return an array<string, string>.
	 *
	 * @since  0.1.0
	 * @return array<string, string>
	 */
	private function get_map(): array {
		if ( null !== $this->resolved_map ) {
			return $this->resolved_map;
		}

		$defaults = $this->load_from_json();

		/**
		 * Filters the hook-name-to-group map used by the Admin UI.
		 *
		 * @since 0.1.0
		 * @param array<string, string> $map Hook→group assignments loaded from hooks.json.
		 */
		$filtered = apply_filters( 'wphp/hook_groups', $defaults ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores

		$this->resolved_map = is_array( $filtered ) ? $filtered : $defaults;

		return $this->resolved_map;
	}

	/**
	 * Reads hooks.json and returns a hook→group map.
	 *
	 * Also primes the descriptions cache as a side-effect to avoid reading
	 * the file twice.
	 *
	 * Returns an empty array if the file is missing, unreadable, or malformed.
	 * Each JSON entry has the shape: { "description": "...", "group": "..." }.
	 *
	 * @since  0.2.0
	 * @return array<string, string>
	 */
	private function load_from_json(): array {
		$data = $this->parse_json_file();

		$map = [];
		foreach ( $data as $hook => $entry ) {
			if (
				is_string( $hook )
				&& is_array( $entry )
				&& isset( $entry['group'] )
				&& is_string( $entry['group'] )
			) {
				$map[ $hook ] = $entry['group'];
			}
		}

		// Prime descriptions cache while the data is already in memory.
		if ( null === $this->descriptions ) {
			$this->descriptions = [];
			foreach ( $data as $hook => $entry ) {
				if (
					is_string( $hook )
					&& is_array( $entry )
					&& isset( $entry['description'] )
					&& is_string( $entry['description'] )
				) {
					$this->descriptions[ $hook ] = $entry['description'];
				}
			}
		}

		return $map;
	}

	/**
	 * Loads the descriptions cache independently (used when group_for() was
	 * never called but description_for() is called directly).
	 *
	 * @since  0.2.0
	 * @return void
	 */
	private function load_descriptions(): void {
		$data               = $this->parse_json_file();
		$this->descriptions = [];
		foreach ( $data as $hook => $entry ) {
			if (
				is_string( $hook )
				&& is_array( $entry )
				&& isset( $entry['description'] )
				&& is_string( $entry['description'] )
			) {
				$this->descriptions[ $hook ] = $entry['description'];
			}
		}
	}

	/**
	 * Reads and decodes hooks.json, returning the raw array.
	 *
	 * Returns an empty array if the file is missing, unreadable, or malformed.
	 *
	 * @since  0.2.0
	 * @return array<string, mixed>
	 */
	private function parse_json_file(): array {
		if ( ! is_readable( $this->json_path ) ) {
			return [];
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$raw = file_get_contents( $this->json_path );
		if ( false === $raw ) {
			return [];
		}

		$data = json_decode( $raw, true );

		return is_array( $data ) ? $data : [];
	}
}
