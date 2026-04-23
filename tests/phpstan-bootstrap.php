<?php
/**
 * PHPStan bootstrap: defines constants needed to load plugin source files.
 *
 * @package Smartlogix\WPHookPermissions\Tests
 */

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
	define( 'WPHP_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
}

if ( ! defined( 'WPHP_PLUGIN_URL' ) ) {
	define( 'WPHP_PLUGIN_URL', 'http://example.com/wp-content/mu-plugins/wp-hook-permissions' );
}

if ( ! defined( 'WEEK_IN_SECONDS' ) ) {
	define( 'WEEK_IN_SECONDS', 604800 );
}
