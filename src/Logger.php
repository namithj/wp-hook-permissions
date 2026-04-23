<?php
/**
 * Execution logger: records blocked hook executions.
 *
 * @package Smartlogix\WPHookPermissions
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions;

defined( 'ABSPATH' ) || exit;

/**
 * Buffers blocked-execution events and persists them to a size-capped transient.
 *
 * All writes are batched in memory and flushed on shutdown to minimise
 * transient round-trips.  The log is capped at MAX_ENTRIES (newest wins).
 *
 * @since 0.1.0
 */
class Logger {

	/**
	 * Transient key used to store the rolling log.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const TRANSIENT_KEY = 'wphp_blocked_log';

	/**
	 * Maximum number of log entries retained.
	 *
	 * @since 0.1.0
	 * @var int
	 */
	const MAX_ENTRIES = 100;

	/**
	 * In-memory buffer of events accumulated during this request.
	 *
	 * @since 0.1.0
	 * @var array<int, array<string, mixed>>
	 */
	private array $buffer = [];

	/**
	 * Records a blocked callback execution.
	 *
	 * @since  0.1.0
	 * @param  string $plugin_file   Relative plugin path that owns the callback.
	 * @param  string $hook          Hook name on which execution was blocked.
	 * @param  string $callback_hash Persistent callback hash.
	 * @return void
	 */
	public function log_blocked( string $plugin_file, string $hook, string $callback_hash ): void {
		$this->buffer[] = [
			'plugin'        => $plugin_file,
			'hook'          => $hook,
			'callback_hash' => $callback_hash,
			'time'          => time(),
		];
	}

	/**
	 * Flushes the in-memory buffer to the rolling transient.
	 *
	 * Called on 'shutdown'.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function flush(): void {
		if ( empty( $this->buffer ) ) {
			return;
		}

		$existing = get_transient( self::TRANSIENT_KEY );
		$existing = is_array( $existing ) ? $existing : [];

		$merged = array_merge( $existing, $this->buffer );

		// Keep only the most recent MAX_ENTRIES entries.
		if ( count( $merged ) > self::MAX_ENTRIES ) {
			$merged = array_slice( $merged, -self::MAX_ENTRIES );
		}

		set_transient( self::TRANSIENT_KEY, $merged, WEEK_IN_SECONDS );

		$this->buffer = [];
	}

	/**
	 * Returns the persisted blocked-execution log.
	 *
	 * @since  0.1.0
	 * @return array<int, array<string, mixed>>
	 */
	public function get_log(): array {
		$log = get_transient( self::TRANSIENT_KEY );

		return is_array( $log ) ? $log : [];
	}

	/**
	 * Clears the persisted log.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function clear_log(): void {
		delete_transient( self::TRANSIENT_KEY );
		$this->buffer = [];
	}
}
