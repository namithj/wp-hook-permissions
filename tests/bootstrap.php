<?php
/**
 * PHPUnit bootstrap: sets up Brain Monkey and the plugin autoloader.
 *
 * @package Smartlogix\WPHookPermissions\Tests
 */

// Composer autoloader (dev dependencies: PHPUnit, Brain\Monkey, etc.).
$autoloader = __DIR__ . '/../vendor/autoload.php';

if ( ! file_exists( $autoloader ) ) {
	echo "ERROR: vendor/autoload.php not found. Run `composer install` first.\n";
	exit( 1 );
}

require_once $autoloader;

// Plugin PSR-4 autoloader — duplicated here so we do not depend on the
// MU bootstrap (which requires ABSPATH to be defined).
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'Smartlogix\\WPHookPermissions\\';
		$len    = strlen( $prefix );

		if ( 0 !== strncmp( $prefix, $class, $len ) ) {
			return;
		}

		// Skip test namespaces — handled by Composer.
		if ( 0 === strncmp( 'Smartlogix\\WPHookPermissions\\Tests\\', $class, 35 ) ) {
			return;
		}

		$relative_class = substr( $class, $len );
		$file           = __DIR__ . '/../src/' . str_replace( '\\', '/', $relative_class ) . '.php';

		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
);

// Define the minimum WordPress stubs required by the plugin source so that
// unit tests can load classes without a full WordPress environment.
// Brain\Monkey provides most WP function stubs; we define only constants.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/wp/' );
}

if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
	define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );
}

if ( ! defined( 'WPMU_PLUGIN_DIR' ) ) {
	define( 'WPMU_PLUGIN_DIR', ABSPATH . 'wp-content/mu-plugins' );
}

if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
}

if ( ! defined( 'WPHP_VERSION' ) ) {
	define( 'WPHP_VERSION', '0.1.0-test' );
}

if ( ! defined( 'WPHP_PLUGIN_DIR' ) ) {
	define( 'WPHP_PLUGIN_DIR', dirname( __DIR__ ) );
}

if ( ! defined( 'WPHP_PLUGIN_URL' ) ) {
	define( 'WPHP_PLUGIN_URL', 'http://example.com/wp-content/mu-plugins/wp-hook-permissions' );
}

if ( ! defined( 'WEEK_IN_SECONDS' ) ) {
	define( 'WEEK_IN_SECONDS', 604800 );
}

// Minimal WP class stubs required by source classes.
if ( ! class_exists( 'WP_Upgrader' ) ) {
	/** @phpstan-ignore-next-line */
	class WP_Upgrader {} // phpcs:ignore
}

if ( ! class_exists( 'WP_Hook' ) ) {
	/** @phpstan-ignore-next-line */
	class WP_Hook { // phpcs:ignore
		/** @var array<int,array<string,array{function:callable,accepted_args:int}>> */
		public array $callbacks = [];
	}
}
