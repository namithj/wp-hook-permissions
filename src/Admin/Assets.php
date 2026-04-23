<?php
/**
 * Admin asset registration.
 *
 * @package Smartlogix\WPHookPermissions\Admin
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and enqueues CSS / JS assets for the plugin's admin pages.
 *
 * In v1 the admin UI is fully server-rendered HTML. Only a minimal CSS
 * file is shipped; no JavaScript dependencies beyond WordPress core.
 *
 * @since 0.1.0
 */
class Assets {

	/**
	 * Script/style handle prefix.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const HANDLE = 'wphp-admin';

	/**
	 * Enqueues assets on the plugin's admin settings page.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function enqueue(): void {
		wp_enqueue_style(
			self::HANDLE,
			WPHP_PLUGIN_URL . '/assets/css/admin.css',
			[],
			WPHP_VERSION
		);
	}
}
