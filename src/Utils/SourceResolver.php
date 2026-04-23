<?php
/**
 * Resolves a PHP callable to the plugin (or theme) that owns it.
 *
 * @package Smartlogix\WPHookPermissions\Utils
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Utils;

use Smartlogix\WPHookPermissions\Contracts\SourceResolverInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Maps a callable to the relative plugin main file path that registered it.
 *
 * Resolution strategy (in order):
 *   1. Reflect the callable to get its defining source file.
 *   2. Check whether the file lives inside WP_PLUGIN_DIR; if so, find
 *      the matching installed-plugin slug.
 *   3. Check whether the file lives inside the active theme or parent theme.
 *   4. Files in wp-includes/, wp-admin/, or mu-plugins/ resolve to null
 *      (core / MU plugin — always allowed, not tracked here).
 *
 * All resolved results are cached in memory for the lifetime of the request.
 * The cache key is the per-request key from CallbackHasher::request_key().
 *
 * @since 0.1.0
 */
class SourceResolver implements SourceResolverInterface {

	/**
	 * Per-request cache: [ request_key => plugin_file|null ].
	 *
	 * @since 0.1.0
	 * @var array<string, string|null>
	 */
	private array $cache = [];

	/**
	 * Normalised WP_PLUGIN_DIR path (with trailing slash).
	 *
	 * @since 0.1.0
	 * @var string
	 */
	private string $plugins_dir;

	/**
	 * Normalised WPMU_PLUGIN_DIR path (with trailing slash).
	 *
	 * @since 0.1.0
	 * @var string
	 */
	private string $mu_plugins_dir;

	/**
	 * Normalised ABSPATH (with trailing slash) — covers wp-includes and wp-admin.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	private string $core_dir;

	/**
	 * Callback hasher used to produce cache keys.
	 *
	 * @since 0.1.0
	 * @var CallbackHasher
	 */
	private CallbackHasher $hasher;

	/**
	 * Cache of all active plugin paths, populated lazily.
	 *
	 * @since 0.1.0
	 * @var array<string, string>|null  Keys = relative plugin file, values = plugin dir name.
	 */
	private ?array $plugin_dirs = null;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 * @param CallbackHasher $hasher Callback hasher for cache key generation.
	 */
	public function __construct( CallbackHasher $hasher ) {
		$this->hasher         = $hasher;
		$this->plugins_dir    = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
		$this->mu_plugins_dir = trailingslashit( wp_normalize_path( WPMU_PLUGIN_DIR ) );
		$this->core_dir       = trailingslashit( wp_normalize_path( ABSPATH ) );
	}

	/**
	 * {@inheritdoc}
	 *
	 * @since  0.1.0
	 * @param  callable|array|string $callback The callback to resolve.
	 * @return string|null
	 */
	public function resolve( $callback ): ?string {
		$key = $this->hasher->request_key( $callback );

		if ( array_key_exists( $key, $this->cache ) ) {
			return $this->cache[ $key ];
		}

		$result              = $this->do_resolve( $callback );
		$this->cache[ $key ] = $result;

		return $result;
	}

	/**
	 * Performs the actual resolution without caching.
	 *
	 * @since  0.1.0
	 * @param  callable|array|string $callback The callback to resolve.
	 * @return string|null
	 */
	private function do_resolve( $callback ): ?string {
		$file = $this->get_defining_file( $callback );

		if ( null === $file ) {
			return null;
		}

		$file = wp_normalize_path( $file );

		// MU plugin files → always allowed (not tracked).
		if ( 0 === strpos( $file, $this->mu_plugins_dir ) ) {
			return null;
		}

		// WordPress core files (wp-includes, wp-admin) → always allowed.
		$core_subdirs = [
			$this->core_dir . 'wp-includes/',
			$this->core_dir . 'wp-admin/',
		];

		foreach ( $core_subdirs as $core_subdir ) {
			if ( 0 === strpos( $file, $core_subdir ) ) {
				return null;
			}
		}

		// Regular plugin.
		if ( 0 === strpos( $file, $this->plugins_dir ) ) {
			return $this->match_plugin( $file );
		}

		// Active theme or parent theme.
		$theme_result = $this->match_theme( $file );
		if ( null !== $theme_result ) {
			return $theme_result;
		}

		// Unknown source (dropin, uploads, etc.) → return null (fail-open).
		return null;
	}

	/**
	 * Uses Reflection to determine the file that defines a callback.
	 *
	 * @since  0.1.0
	 * @param  callable|array|string $callback The callback to inspect.
	 * @return string|null Absolute file path, or null if reflection fails.
	 */
	private function get_defining_file( $callback ): ?string {
		try {
			if ( $callback instanceof \Closure ) {
				$ref      = new \ReflectionFunction( $callback );
				$filename = $ref->getFileName();
				return $filename ? $filename : null;
			}

			if ( is_array( $callback ) && 2 === count( $callback ) ) {
				$class    = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
				$method   = (string) $callback[1];
				$ref      = new \ReflectionMethod( $class, $method );
				$filename = $ref->getFileName();
				return $filename ? $filename : null;
			}

			if ( is_string( $callback ) ) {
				// Could be "Class::method" or a plain function name.
				if ( false !== strpos( $callback, '::' ) ) {
					list( $class, $method ) = explode( '::', $callback, 2 );
					$ref                    = new \ReflectionMethod( $class, $method );
					$filename               = $ref->getFileName();
					return $filename ? $filename : null;
				}

				if ( function_exists( $callback ) ) {
					$ref      = new \ReflectionFunction( $callback );
					$filename = $ref->getFileName();
					return $filename ? $filename : null;
				}
			}
		} catch ( \ReflectionException $e ) {
			// Reflection failed (built-in, missing class/function, etc.).
			return null;
		}

		return null;
	}

	/**
	 * Matches a normalised file path to an active plugin's relative main file.
	 *
	 * @since  0.1.0
	 * @param  string $file Normalised absolute file path inside WP_PLUGIN_DIR.
	 * @return string Relative plugin file (e.g., 'hello-dolly/hello.php').
	 */
	private function match_plugin( string $file ): string {
		// Build the plugin dir cache lazily, after plugins_loaded.
		if ( null === $this->plugin_dirs ) {
			$this->plugin_dirs = [];

			if ( function_exists( 'get_plugins' ) ) {
				foreach ( array_keys( get_plugins() ) as $relative_file ) {
					$dir = dirname( $relative_file );
					// Single-file plugins have dirname = '.'; keep as-is.
					$this->plugin_dirs[ $relative_file ] = trailingslashit(
						$this->plugins_dir . ( '.' === $dir ? '' : $dir )
					);
				}
			}
		}

		foreach ( $this->plugin_dirs as $relative_file => $plugin_dir ) {
			if ( 0 === strpos( $file, $plugin_dir ) ) {
				return $relative_file;
			}

			// Single-file plugin: the file itself equals the plugin root.
			if ( rtrim( $plugin_dir, '/' ) === $file ) {
				return $relative_file;
			}
		}

		// Fallback: extract the first path segment under WP_PLUGIN_DIR.
		$relative = substr( $file, strlen( $this->plugins_dir ) );
		$parts    = explode( '/', $relative, 2 );

		return isset( $parts[1] ) ? $parts[0] . '/' . $parts[0] . '.php' : $relative;
	}

	/**
	 * Attempts to match a file path to the active theme or its parent.
	 *
	 * @since  0.1.0
	 * @param  string $file Normalised absolute file path.
	 * @return string|null Pseudo-path like 'themes/twenty-twenty-four' or null.
	 */
	private function match_theme( string $file ): ?string {
		if ( ! function_exists( 'get_stylesheet' ) ) {
			return null;
		}

		$theme_root = trailingslashit( wp_normalize_path( get_theme_root() ) );

		if ( 0 !== strpos( $file, $theme_root ) ) {
			return null;
		}

		$stylesheet = get_stylesheet();
		$template   = get_template();

		$child_dir  = $theme_root . $stylesheet . '/';
		$parent_dir = $theme_root . $template . '/';

		if ( 0 === strpos( $file, $child_dir ) ) {
			return 'themes/' . $stylesheet;
		}

		if ( 0 === strpos( $file, $parent_dir ) ) {
			return 'themes/' . $template;
		}

		return null;
	}

	/**
	 * Clears the per-request resolution cache.
	 *
	 * Primarily used in tests.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function clear_cache(): void {
		$this->cache       = [];
		$this->plugin_dirs = null;
	}
}
