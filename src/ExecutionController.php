<?php
/**
 * Execution controller: enforces hook permissions at runtime.
 *
 * @package Smartlogix\WPHookPermissions
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions;

use Smartlogix\WPHookPermissions\Utils\CallbackHasher;
use Smartlogix\WPHookPermissions\Utils\SourceResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Gates hook callback execution based on the permission store.
 *
 * Registered on the WordPress 'all' hook at PHP_INT_MIN priority.  When any
 * hook fires, gate() is called before that hook's own callbacks run.  It
 * inspects $wp_filter for the current tag, resolves each callback's owning
 * plugin, and removes callbacks that the permission store has denied.
 *
 * Design choices:
 * - Fail-open: unresolvable callbacks (resolver throws or returns null) are
 *   always allowed.  Denying unknown callbacks during early bootstrap would
 *   risk white-screening the site.
 * - Per-request decision cache: once a (hook, request_key) pair is resolved
 *   its allow/deny result is cached for the remainder of the request.
 * - Bypass list: a small set of infrastructure hooks are never gated.
 *
 * @since 0.1.0
 */
class ExecutionController {

	/**
	 * Hooks that must never be gated regardless of permissions.
	 *
	 * These are critical WordPress infrastructure hooks whose callbacks
	 * must always run to keep the site operational.
	 *
	 * @since 0.1.0
	 * @var string[]
	 */
	private const BYPASS_HOOKS = [
		'all',
		'muplugins_loaded',
		'plugins_loaded',
		'setup_theme',
		'after_setup_theme',
		'shutdown',
		'init',             // Too early; many core/plugin features depend on it.
		'wp_loaded',
	];

	/**
	 * Permission store used for hook allow/deny lookups.
	 *
	 * @since 0.1.0
	 * @var PermissionStore
	 */
	private PermissionStore $store;

	/**
	 * Source resolver that maps callables to plugin files.
	 *
	 * @since 0.1.0
	 * @var SourceResolver
	 */
	private SourceResolver $resolver;

	/**
	 * Callback hasher for generating per-request cache keys.
	 *
	 * @since 0.1.0
	 * @var CallbackHasher
	 */
	private CallbackHasher $hasher;

	/**
	 * Blocked-execution logger.
	 *
	 * @since 0.1.0
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Per-request decision cache.
	 *
	 * Keys: "{hook}:{request_key}" → bool (true = allowed, false = denied).
	 *
	 * @since 0.1.0
	 * @var array<string, bool>
	 */
	private array $cache = [];

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 * @param PermissionStore $store    Permission store.
	 * @param SourceResolver  $resolver Callback-to-plugin resolver.
	 * @param CallbackHasher  $hasher   Hash / key generator.
	 * @param Logger          $logger   Blocked-execution logger.
	 */
	public function __construct(
		PermissionStore $store,
		SourceResolver $resolver,
		CallbackHasher $hasher,
		Logger $logger
	) {
		$this->store    = $store;
		$this->resolver = $resolver;
		$this->hasher   = $hasher;
		$this->logger   = $logger;
	}

	/**
	 * Evaluates and enforces permissions for the currently-firing hook.
	 *
	 * Called via add_action( 'all', ... ) so it fires for every hook before
	 * that hook's own registered callbacks run.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function gate(): void {
		$hook = current_filter();

		// Never gate bypass hooks.
		if ( in_array( $hook, self::BYPASS_HOOKS, true ) ) {
			return;
		}

		// Skip enforcement until the store is warmed (early bootstrap — fail-open).
		if ( ! $this->store->is_warmed() ) {
			return;
		}

		global $wp_filter;

		if ( ! isset( $wp_filter[ $hook ] ) ) {
			return;
		}

		// Snapshot priorities to avoid issues if remove_filter modifies the callbacks array.
		$priorities = array_keys( $wp_filter[ $hook ]->callbacks );

		foreach ( $priorities as $priority ) {
			if ( ! isset( $wp_filter[ $hook ]->callbacks[ $priority ] ) ) {
				continue;
			}

			// Snapshot callbacks at this priority; remove_filter mutates the array.
			$callbacks_at_priority = $wp_filter[ $hook ]->callbacks[ $priority ];

			foreach ( $callbacks_at_priority as $callback_data ) {
				$callable = $callback_data['function'];
				$req_key  = $this->hasher->request_key( $callable );
				$cache_id = $hook . ':' . $req_key;

				// Fast path — already decided for this (hook, callback) this request.
				if ( array_key_exists( $cache_id, $this->cache ) ) {
					if ( ! $this->cache[ $cache_id ] ) {
						remove_filter( $hook, $callable, $priority );
					}

					continue;
				}

				// Resolve owning plugin — fail-open on any error.
				$plugin_file = null;

				try {
					$plugin_file = $this->resolver->resolve( $callable );
				} catch ( \Throwable $e ) {
					$this->cache[ $cache_id ] = true;
					continue;
				}

				// Core / MU plugin callbacks are always allowed.
				if ( null === $plugin_file ) {
					$this->cache[ $cache_id ] = true;
					continue;
				}

				$allowed                  = $this->store->is_allowed( $plugin_file, $hook );
				$this->cache[ $cache_id ] = $allowed;

				if ( ! $allowed ) {
					remove_filter( $hook, $callable, $priority );
					$this->logger->log_blocked( $plugin_file, $hook, $this->hasher->hash( $callable ) );
				}
			}
		}
	}
}
