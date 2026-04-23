<?php
/**
 * Uninstall script for WP Hook Permissions.
 *
 * Runs when the administrator clicks "Delete" on the Plugins screen.
 * Removes all options and transients created by the plugin.
 *
 * @package Smartlogix\WPHookPermissions
 */

// Security: abort if this file is called directly or not from WP uninstall.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Delete persistent options.
delete_option( 'wphp_permissions' );
delete_option( 'wphp_hook_inventory' );

// Delete transients.
delete_transient( 'wphp_blocked_log' );
delete_transient( 'wphp_admin_notices' );

// Remove per-user dismissed-notice meta.
delete_metadata( 'user', 0, 'wphp_dismissed_notices', '', true );
