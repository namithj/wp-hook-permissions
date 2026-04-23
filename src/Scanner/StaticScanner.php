<?php
/**
 * Static scanner: discovers hook registrations from PHP source files.
 *
 * @package Smartlogix\WPHookPermissions\Scanner
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Scanner;

defined( 'ABSPATH' ) || exit;

/**
 * Tokenises PHP files to find add_action() and add_filter() calls.
 *
 * Uses token_get_all() for reliable parsing — comments and strings that
 * happen to contain "add_action" are correctly skipped.
 *
 * Dynamic hook names (variables, concatenations, function calls) are
 * recorded as the sentinel value '*dynamic*'.
 *
 * Returned array structure per file:
 *   [
 *     [ 'hook' => 'init',       'type' => 'action', 'line' => 12 ],
 *     [ 'hook' => '*dynamic*',  'type' => 'filter', 'line' => 34 ],
 *   ]
 *
 * @since 0.1.0
 */
class StaticScanner {

	/**
	 * Sentinel value used when the hook name cannot be statically determined.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const DYNAMIC_HOOK = '*dynamic*';

	/**
	 * Scans all PHP files inside a plugin directory recursively.
	 *
	 * @since  0.1.0
	 * @param  string $plugin_dir Absolute path to the plugin root directory.
	 * @return array<int, array<string, string|int>> Array of found hook entries.
	 */
	public function scan_plugin( string $plugin_dir ): array {
		$results = [];
		$files   = $this->find_php_files( $plugin_dir );

		foreach ( $files as $file ) {
			$file_results = $this->scan_file( $file );

			if ( ! empty( $file_results ) ) {
				$results = array_merge( $results, $file_results );
			}
		}

		return $results;
	}

	/**
	 * Scans a single PHP file for add_action / add_filter calls.
	 *
	 * @since  0.1.0
	 * @param  string $file Absolute path to a PHP file.
	 * @return array<int, array<string, string|int>>
	 */
	public function scan_file( string $file ): array {
		$source = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $source || '' === $source ) {
			return [];
		}

		$tokens = token_get_all( $source );

		return $this->parse_tokens( $tokens );
	}

	/**
	 * Parses a token stream looking for add_action / add_filter call patterns.
	 *
	 * @since  0.1.0
	 * @param  array<int, array|string> $tokens Output of token_get_all().
	 * @return array<int, array<string, string|int>>
	 */
	private function parse_tokens( array $tokens ): array {
		$results = [];
		$count   = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];

			// Only interested in T_STRING or T_NAME_FULLY_QUALIFIED (PHP 8+) tokens.
			if ( ! is_array( $token ) ) {
				continue;
			}

			$is_fqn = defined( 'T_NAME_FULLY_QUALIFIED' ) && T_NAME_FULLY_QUALIFIED === $token[0];

			if ( T_STRING !== $token[0] && ! $is_fqn ) {
				continue;
			}

			// Strip leading backslash from fully-qualified names (PHP 8+).
			$name = $is_fqn ? ltrim( $token[1], '\\' ) : $token[1];
			$line = $token[2];

			if ( 'add_action' !== $name && 'add_filter' !== $name ) {
				continue;
			}

			$type = ( 'add_action' === $name ) ? 'action' : 'filter';

			// The T_STRING may have been preceded by T_NS_SEPARATOR (\) — that is fine;
			// we still consider it a call.

			// Advance past whitespace to find the opening '('.
			$j = $i + 1;

			while ( $j < $count && $this->is_whitespace( $tokens[ $j ] ) ) {
				++$j;
			}

			if ( $j >= $count || '(' !== $this->token_value( $tokens[ $j ] ) ) {
				continue; // Not a call (e.g., a function name being passed as arg).
			}

			// Advance past '(' and whitespace to find the first argument.
			++$j;

			while ( $j < $count && $this->is_whitespace( $tokens[ $j ] ) ) {
				++$j;
			}

			if ( $j >= $count ) {
				continue;
			}

			$hook = $this->read_string_literal( $tokens[ $j ] );

			$results[] = [
				'hook' => $hook,
				'type' => $type,
				'line' => $line,
			];
		}

		return $results;
	}

	/**
	 * Reads a string literal value from a token.
	 *
	 * Returns DYNAMIC_HOOK for non-literal tokens (variables, concatenations, etc.).
	 *
	 * @since  0.1.0
	 * @param  array|string $token A token from token_get_all().
	 * @return string
	 */
	private function read_string_literal( $token ): string {
		if ( ! is_array( $token ) ) {
			return self::DYNAMIC_HOOK;
		}

		if ( T_CONSTANT_ENCAPSED_STRING === $token[0] ) {
			// Strip surrounding quotes.
			return trim( $token[1], '\'"' );
		}

		return self::DYNAMIC_HOOK;
	}

	/**
	 * Returns whether a token is whitespace or a PHP comment.
	 *
	 * @since  0.1.0
	 * @param  array|string $token A token from token_get_all().
	 * @return bool
	 */
	private function is_whitespace( $token ): bool {
		if ( ! is_array( $token ) ) {
			return false;
		}

		return in_array(
			$token[0],
			[ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ],
			true
		);
	}

	/**
	 * Returns the string value of a token (handles both array and single-char tokens).
	 *
	 * @since  0.1.0
	 * @param  array|string $token A token from token_get_all().
	 * @return string
	 */
	private function token_value( $token ): string {
		return is_array( $token ) ? $token[1] : (string) $token;
	}

	/**
	 * Recursively collects all .php files inside a directory.
	 *
	 * @since  0.1.0
	 * @param  string $dir Absolute directory path.
	 * @return string[] Absolute file paths.
	 */
	private function find_php_files( string $dir ): array {
		$files = [];

		if ( ! is_dir( $dir ) ) {
			return $files;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $file ) {
			/* @var \SplFileInfo $file */
			if ( $file->isFile() && 'php' === strtolower( $file->getExtension() ) ) {
				$files[] = $file->getPathname();
			}
		}

		return $files;
	}
}
