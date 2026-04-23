<?php
/**
 * Plugin service container.
 *
 * @package Smartlogix\WPHookPermissions
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions;

use Smartlogix\WPHookPermissions\Admin\ActivationGuard;
use Smartlogix\WPHookPermissions\Admin\Notices;
use Smartlogix\WPHookPermissions\Admin\UI;
use Smartlogix\WPHookPermissions\Scanner\RuntimeTracker;
use Smartlogix\WPHookPermissions\Scanner\StaticScanner;
use Smartlogix\WPHookPermissions\Utils\CallbackHasher;
use Smartlogix\WPHookPermissions\Utils\HookGrouper;
use Smartlogix\WPHookPermissions\Utils\SourceResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Lightweight service container and bootstrap coordinator.
 *
 * Services are registered as factory closures and resolved lazily on first
 * access.  The container itself is a singleton; consuming classes receive
 * their dependencies via constructor injection.
 *
 * @since 0.1.0
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @since 0.1.0
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Registered service factories.
	 *
	 * @since 0.1.0
	 * @var array<string, callable>
	 */
	private array $factories = [];

	/**
	 * Resolved service instances (shared).
	 *
	 * @since 0.1.0
	 * @var array<string, object>
	 */
	private array $instances = [];

	/**
	 * Private constructor — use get_instance().
	 *
	 * @since 0.1.0
	 */
	private function __construct() {
		$this->register_services();
	}

	/**
	 * Returns the singleton Plugin instance.
	 *
	 * @since  0.1.0
	 * @return Plugin
	 */
	public static function get_instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Boots the plugin by wiring all WordPress hooks.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function boot(): void {
		/* @var PermissionStore $store */
		$store = $this->make( PermissionStore::class );

		/* @var RuntimeTracker $runtime_tracker */
		$runtime_tracker = $this->make( RuntimeTracker::class );

		/* @var ExecutionController $controller */
		$controller = $this->make( ExecutionController::class );

		/* @var Logger $logger */
		$logger = $this->make( Logger::class );

		// Warm the permission store as early as possible after plugins load.
		add_action( 'plugins_loaded', [ $store, 'warm' ], 1 );

		// Passive observation: capture hook registrations at runtime.
		// PHP_INT_MIN ensures we run before any plugin's own callbacks.
		add_action( 'all', [ $runtime_tracker, 'capture' ], PHP_INT_MIN );

		// Enforcement: remove denied callbacks before they run.
		add_action( 'all', [ $controller, 'gate' ], PHP_INT_MIN );

		// Flush the runtime tracker's buffer and logger on shutdown.
		add_action( 'shutdown', [ $runtime_tracker, 'flush' ], 1 );
		add_action( 'shutdown', [ $logger, 'flush' ], 2 );

		// Admin-only wiring — defer all admin code to keep frontend lean.
		if ( is_admin() ) {
			$this->boot_admin();
		}

		// Load the plugin text domain.
		add_action( 'init', [ $this, 'load_textdomain' ] );
	}

	/**
	 * Loads the plugin text domain for translations.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function load_textdomain(): void {
		load_muplugin_textdomain( 'wp-hook-permissions', 'wp-hook-permissions/languages' );
	}

	/**
	 * Resolves (or creates) a service by its fully-qualified class name.
	 *
	 * @since  0.1.0
	 * @param  string $class_name Fully-qualified class name.
	 * @return object
	 * @throws \RuntimeException When no factory is registered for the requested class.
	 */
	public function make( string $class_name ): object {
		if ( isset( $this->instances[ $class_name ] ) ) {
			return $this->instances[ $class_name ];
		}

		if ( ! isset( $this->factories[ $class_name ] ) ) {
			throw new \RuntimeException(
				sprintf( 'WP Hook Permissions: no factory registered for %s.', $class_name ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			);
		}

		$this->instances[ $class_name ] = ( $this->factories[ $class_name ] )();

		return $this->instances[ $class_name ];
	}

	/**
	 * Wires all admin-only hooks.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	private function boot_admin(): void {
		/* @var UI $ui */
		$ui = $this->make( UI::class );

		/* @var Notices $notices */
		$notices = $this->make( Notices::class );

		/* @var UpdateMonitor $update_monitor */
		$update_monitor = $this->make( UpdateMonitor::class );

		/* @var ActivationGuard $activation_guard */
		$activation_guard = $this->make( ActivationGuard::class );
		$activation_guard->register();

		add_action( 'admin_menu', [ $ui, 'register_page' ] );
		add_action( 'admin_init', [ $ui, 'register_settings' ] );
		add_action( 'admin_notices', [ $notices, 'render' ] );
		add_action( 'admin_post_wphp_dismiss_notice', [ $notices, 'handle_dismiss' ] );
		add_action( 'activated_plugin', [ $ui, 'on_plugin_activated' ] );
		add_action( 'deactivated_plugin', [ $ui, 'on_plugin_deactivated' ] );
		add_filter( 'plugin_action_links', [ $ui, 'add_plugin_action_link' ], 10, 2 );
		add_action( 'upgrader_process_complete', [ $update_monitor, 'on_upgrade' ], 10, 2 );
	}

	/**
	 * Registers all service factories.
	 *
	 * Factories are closures that return a new instance.  The container
	 * resolves dependencies by calling make() recursively.  Circular
	 * dependencies are not supported; the graph must be a DAG.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	private function register_services(): void {
		$c = $this; // Capture for use inside closures.

		$this->factories[ CallbackHasher::class ] = static fn() => new CallbackHasher();

		$this->factories[ HookGrouper::class ] = static fn() => new HookGrouper();

		$this->factories[ SourceResolver::class ] = static fn() => new SourceResolver(
			$c->make( CallbackHasher::class )
		);

		$this->factories[ PermissionStore::class ] = static fn() => new PermissionStore();

		$this->factories[ HookTracker::class ] = static fn() => new HookTracker();

		$this->factories[ Logger::class ] = static fn() => new Logger();

		$this->factories[ RuntimeTracker::class ] = static fn() => new RuntimeTracker(
			$c->make( HookTracker::class ),
			$c->make( SourceResolver::class ),
			$c->make( CallbackHasher::class )
		);

		$this->factories[ ExecutionController::class ] = static fn() => new ExecutionController(
			$c->make( PermissionStore::class ),
			$c->make( SourceResolver::class ),
			$c->make( CallbackHasher::class ),
			$c->make( Logger::class )
		);

		$this->factories[ StaticScanner::class ] = static fn() => new StaticScanner();

		$this->factories[ Notices::class ] = static fn() => new Notices();

		$this->factories[ UpdateMonitor::class ] = static fn() => new UpdateMonitor(
			$c->make( StaticScanner::class ),
			$c->make( HookTracker::class ),
			$c->make( PermissionStore::class ),
			$c->make( Notices::class )
		);

		$this->factories[ UI::class ] = static fn() => new UI(
			$c->make( HookTracker::class ),
			$c->make( PermissionStore::class ),
			$c->make( HookGrouper::class ),
			$c->make( Notices::class )
		);

		$this->factories[ ActivationGuard::class ] = static fn() => new ActivationGuard(
			$c->make( StaticScanner::class ),
			$c->make( PermissionStore::class ),
			$c->make( HookTracker::class ),
			$c->make( HookGrouper::class )
		);
	}
}
