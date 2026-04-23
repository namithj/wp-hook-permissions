<?php
/**
 * Runtime hook tracker: passively records callbacks seen on each request.
 *
 * @package Smartlogix\WPHookPermissions\Scanner
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Scanner;

use Smartlogix\WPHookPermissions\HookTracker;
use Smartlogix\WPHookPermissions\Utils\CallbackHasher;
use Smartlogix\WPHookPermissions\Utils\SourceResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Listens to the WordPress 'all' hook and records every observed callback.
 *
 * Registered on the 'all' hook with PHP_INT_MIN priority so it fires before
 * any plugin's own callbacks. On each hook it inspects $wp_filter for that
 * tag and records (plugin, hook, callback) triples it has not seen before.
 *
 * The per-request buffer is flushed to HookTracker (and saved to the DB)
 * on the 'shutdown' action.
 *
 * Performance notes:
 * - Only iterates $wp_filter[$tag] once per unique (tag, callback_hash) pair per request.
 * - A per-request seen-set (by request_key) prevents redundant resolver calls.
 *
 * @since 0.1.0
 */
class RuntimeTracker {

	/**
	 * Hooks that are either internal infrastructure or fire too early to be
	 * meaningful for tracking.
	 *
	 * @since 0.1.0
	 * @var string[]
	 */
	private const SKIP_HOOKS = [
		'all',
		'shutdown',
	];

	/**
	 * Hook inventory tracker that stores known callbacks.
	 *
	 * @since 0.1.0
	 * @var HookTracker
	 */
	private HookTracker $tracker;

	/**
	 * Source resolver that maps callables to their owning plugin.
	 *
	 * @since 0.1.0
	 * @var SourceResolver
	 */
	private SourceResolver $resolver;

	/**
	 * Callback hasher for per-request key generation.
	 *
	 * @since 0.1.0
	 * @var CallbackHasher
	 */
	private CallbackHasher $hasher;

	/**
	 * Per-request set of (plugin+hook+persistent_hash) keys already buffered.
	 *
	 * Prevents recording the same callback multiple times if a hook fires
	 * more than once per request.
	 *
	 * @since 0.1.0
	 * @var array<string, bool>
	 */
	private array $seen = [];

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 * @param HookTracker    $tracker  Inventory tracker.
	 * @param SourceResolver $resolver Callback-to-plugin resolver.
	 * @param CallbackHasher $hasher   Callback hash/key generator.
	 */
	public function __construct( HookTracker $tracker, SourceResolver $resolver, CallbackHasher $hasher ) {
		$this->tracker  = $tracker;
		$this->resolver = $resolver;
		$this->hasher   = $hasher;
	}

	/**
	 * Called on the 'all' hook; inspects the current hook's registered callbacks.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function capture(): void {
		$hook = current_filter();

		if ( in_array( $hook, self::SKIP_HOOKS, true ) ) {
			return;
		}

		global $wp_filter;

		if ( ! isset( $wp_filter[ $hook ] ) ) {
			return;
		}

		foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback_data ) {
				$callable = $callback_data['function'];

				// Use per-request key for the seen-set (handles identical closure objects).
				$req_key = $this->hasher->request_key( $callable );
				$seen_id = $hook . ':' . $req_key;

				if ( isset( $this->seen[ $seen_id ] ) ) {
					continue;
				}

				$this->seen[ $seen_id ] = true;

				$plugin_file = null;

				try {
					$plugin_file = $this->resolver->resolve( $callable );
				} catch ( \Throwable $e ) {
					// Ignore unresolvable callbacks.
					continue;
				}

				// Null = core / MU plugin — not tracked.
				if ( null === $plugin_file ) {
					continue;
				}

				// Persistent hash for the inventory record.
				$persistent_hash = $this->hasher->hash( $callable );
				$inv_key         = $plugin_file . ':' . $hook . ':' . $persistent_hash;

				// Skip if already in the inventory (avoid reloading the option unnecessarily).
				if ( isset( $this->seen[ 'inv:' . $inv_key ] ) ) {
					continue;
				}

				$this->seen[ 'inv:' . $inv_key ] = true;

				if ( ! $this->tracker->is_new( $plugin_file, $hook, $persistent_hash ) ) {
					continue;
				}

				$label = $this->hasher->label( $callable );
				$this->tracker->record( $plugin_file, $hook, $persistent_hash, $label );
			}
		}
	}

	/**
	 * Flushes any pending inventory writes to the database.
	 *
	 * Hooked on 'shutdown' priority 1.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function flush(): void {
		$this->tracker->save();
	}
}
