<?php
/**
 * Plugin Name:  WP Hook Permissions
 * Plugin URI:   https://github.com/smartlogix/wp-hook-permissions
 * Description:  Tracks, attributes, and permission-gates WordPress hook callbacks at runtime.
 * Version:      0.1.0
 * Author:       Smartlogix
 * Author URI:   https://smartlogix.dev
 * License:      GPL-2.0-or-later
 * License URI:  https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:  wp-hook-permissions
 *
 * @package Smartlogix\WPHookPermissions
 */

defined( 'ABSPATH' ) || exit;

// ---------------------------------------------------------------------------
// Constants
// ---------------------------------------------------------------------------

/** Plugin version. */
define( 'WPHP_VERSION', '0.1.0' );

/** Absolute path to the plugin directory (no trailing slash). */
define( 'WPHP_PLUGIN_DIR', __DIR__ );

/** URL to the plugin directory (no trailing slash). */
define( 'WPHP_PLUGIN_URL', untrailingslashit( WPMU_PLUGIN_URL . '/wp-hook-permissions' ) );

// ---------------------------------------------------------------------------
// PSR-4 autoloader  (dev-only; zero runtime Composer dependency)
// ---------------------------------------------------------------------------

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'Smartlogix\\WPHookPermissions\\';
		$len    = strlen( $prefix );

		if ( 0 !== strncmp( $prefix, $class, $len ) ) {
			return;
		}

		$relative_class = substr( $class, $len );
		$file           = WPHP_PLUGIN_DIR . '/src/' . str_replace( '\\', '/', $relative_class ) . '.php';

		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
);

// ---------------------------------------------------------------------------
// Boot
// ---------------------------------------------------------------------------

use Smartlogix\WPHookPermissions\Plugin;

$wphp_plugin = Plugin::get_instance();
$wphp_plugin->boot();

/**
 * Fires after WP Hook Permissions has fully booted and all hooks are wired.
 *
 * @since 0.1.0
 */
do_action( 'wphp/loaded' );
