<?php
/**
 * Sample plugin fixture for StaticScanner and integration tests.
 *
 * Plugin Name: Sample Plugin
 * Description: Fixture plugin used in WP Hook Permissions tests.
 * Version:     1.0.0
 * Author:      Test Suite
 *
 * @package Smartlogix\WPHookPermissions\Tests\Fixtures
 */

defined( 'ABSPATH' ) || exit;

// Static hook registrations that the scanner should find.
add_action( 'init', 'sample_plugin_init' );
add_action( 'admin_init', 'sample_plugin_admin_init' );
add_filter( 'the_content', 'sample_plugin_filter_content' );

// Dynamic hook that the scanner should record as *dynamic*.
$hook_name = 'my_dynamic_hook';
add_action( $hook_name, 'sample_plugin_dynamic_handler' );

// Hook registration via array callable.
add_action( 'wp_enqueue_scripts', array( 'SamplePlugin', 'enqueue' ) );

/**
 * Init callback.
 */
function sample_plugin_init(): void {}

/**
 * Admin init callback.
 */
function sample_plugin_admin_init(): void {}

/**
 * Filter content callback.
 *
 * @param string $content Post content.
 * @return string
 */
function sample_plugin_filter_content( string $content ): string {
	return $content;
}

/**
 * Dynamic hook handler.
 */
function sample_plugin_dynamic_handler(): void {}
