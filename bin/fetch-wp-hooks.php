#!/usr/bin/env php
<?php
/**
 * Fetches every WordPress core hook from developer.wordpress.org/reference/hooks/
 * and writes (or merges) results into data/wp-hooks.json.
 *
 * Idempotent — re-running updates descriptions for existing entries and adds
 * new ones; it never creates duplicates.  User-assigned groups are preserved
 * on re-runs; groups for newly discovered hooks are inferred automatically.
 *
 * Usage:
 *   php bin/fetch-wp-hooks.php [options]
 *
 * Options:
 *   --dry-run          Parse and print stats without writing the JSON file.
 *   --reset            Discard the existing JSON and rebuild from scratch.
 *   --start-page=N     Start scraping from page N (default: 1).
 *   --end-page=N       Stop at page N (default: last page, auto-detected).
 *   --delay=MS         Milliseconds to wait between page requests (default: 300).
 *   --output=PATH      Override output file path.
 *
 * @package Smartlogix\WPHookPermissions
 * @since   0.2.0
 */

declare( strict_types=1 );

// ── Bootstrap ─────────────────────────────────────────────────────────────────

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This script must be run from the command line.\n" );
	exit( 1 );
}

$plugin_root = dirname( __DIR__ );
$data_dir    = $plugin_root . '/src/Data';

// ── CLI options ───────────────────────────────────────────────────────────────

$opts       = getopt( '', [ 'dry-run', 'reset', 'start-page:', 'end-page:', 'delay:', 'output:' ] );
$dry_run    = array_key_exists( 'dry-run', $opts );
$reset      = array_key_exists( 'reset', $opts );
$start_page = isset( $opts['start-page'] ) ? max( 1, (int) $opts['start-page'] ) : 1;
$end_page   = isset( $opts['end-page'] )   ? (int) $opts['end-page']              : 0; // 0 = auto-detect
$delay_ms   = isset( $opts['delay'] )      ? max( 0, (int) $opts['delay'] )       : 300;
$output     = isset( $opts['output'] )     ? (string) $opts['output']             : $data_dir . '/hooks.json';

// ── Logging helpers ───────────────────────────────────────────────────────────

/** @param string $msg */
function info( string $msg ): void {
	fprintf( STDOUT, "%s\n", $msg );
}

/** @param string $msg */
function warn( string $msg ): void {
	fprintf( STDERR, "[WARN]  %s\n", $msg );
}

/** @param string $msg */
function abort( string $msg, int $code = 1 ): void {
	fprintf( STDERR, "[ERROR] %s\n", $msg );
	exit( $code );
}

// ── Known group assignments (mirrors HookGrouper::DEFAULTS) ──────────────────

/**
 * Returns the pre-defined group for $hook, or an empty string if unknown.
 *
 * @param  string $hook
 * @return string
 */
function known_group( string $hook ): string {
	static $map = [
		// system
		'muplugins_loaded'          => 'system',
		'plugins_loaded'            => 'system',
		'setup_theme'               => 'system',
		'after_setup_theme'         => 'system',
		'init'                      => 'system',
		'wp_loaded'                 => 'system',
		'parse_request'             => 'system',
		'send_headers'              => 'system',
		'shutdown'                  => 'system',
		'activated_plugin'          => 'system',
		'deactivated_plugin'        => 'system',
		'upgrader_process_complete' => 'system',
		'switch_blog'               => 'system',

		// admin
		'admin_init'                => 'admin',
		'admin_menu'                => 'admin',
		'admin_bar_menu'            => 'admin',
		'admin_notices'             => 'admin',
		'admin_enqueue_scripts'     => 'admin',
		'admin_footer'              => 'admin',
		'admin_head'                => 'admin',
		'network_admin_menu'        => 'admin',
		'manage_posts_columns'      => 'admin',
		'bulk_edit_custom_box'      => 'admin',
		'quick_edit_custom_box'     => 'admin',
		'save_post'                 => 'admin',
		'delete_post'               => 'admin',
		'trash_post'                => 'admin',

		// frontend
		'wp_head'                   => 'frontend',
		'wp_footer'                 => 'frontend',
		'wp_enqueue_scripts'        => 'frontend',
		'template_redirect'         => 'frontend',
		'wp'                        => 'frontend',
		'loop_start'                => 'frontend',
		'loop_end'                  => 'frontend',
		'get_header'                => 'frontend',
		'get_footer'                => 'frontend',
		'get_sidebar'               => 'frontend',

		// content
		'the_content'               => 'content',
		'the_title'                 => 'content',
		'the_excerpt'               => 'content',
		'comment_text'              => 'content',
		'widget_text'               => 'content',
		'get_the_excerpt'           => 'content',
		'wp_insert_post_data'       => 'content',
		'pre_post_update'           => 'content',

		// database
		'pre_get_posts'             => 'database',
		'posts_clauses'             => 'database',
		'posts_where'               => 'database',
		'posts_join'                => 'database',
		'query'                     => 'database',
		'get_search_form'           => 'database',
		'wp_insert_user'            => 'database',
		'profile_update'            => 'database',
		'user_register'             => 'database',
		'delete_user'               => 'database',

		// auth
		'wp_login'                  => 'auth',
		'wp_logout'                 => 'auth',
		'wp_authenticate'           => 'auth',
		'authenticate'              => 'auth',
		'login_form'                => 'auth',
		'user_has_cap'              => 'auth',
		'map_meta_cap'              => 'auth',
		'lost_password'             => 'auth',
		'password_reset'            => 'auth',
	];

	return $map[ $hook ] ?? '';
}

/**
 * Infers a display group from the hook name using keyword patterns.
 *
 * Falls back to 'other' when no pattern matches.
 *
 * @param  string $hook
 * @return string
 */
function infer_group( string $hook ): string {
	$pre = known_group( $hook );
	if ( '' !== $pre ) {
		return $pre;
	}

	// Order matters: more specific patterns first.
	$patterns = [
		'auth'     => [ 'authenticate', 'login', 'logout', 'password', 'lostpassword', 'register_user', 'user_has_cap', 'map_meta_cap' ],
		'admin'    => [ 'admin_', 'network_admin_', 'manage_', 'bulk_', 'quick_edit', 'save_post', 'delete_post', 'trash_post', 'wp_ajax_' ],
		'content'  => [ 'the_content', 'the_title', 'the_excerpt', 'comment_', 'widget_', 'shortcode', 'post_content', 'excerpt' ],
		'database' => [ 'pre_get_', 'posts_', 'query', 'insert_', 'update_', 'delete_', 'added_', 'updated_', 'deleted_', 'option' ],
		'frontend' => [ 'wp_head', 'wp_footer', 'template_', 'loop_', 'get_header', 'get_footer', 'get_sidebar', 'enqueue_scripts', 'print_styles', 'body_class' ],
		'system'   => [ 'muplugins_', 'plugins_loaded', 'setup_theme', 'after_setup_', 'wp_loaded', 'parse_', 'shutdown', 'activated_', 'deactivated_', 'upgrader_', 'switch_blog' ],
	];

	foreach ( $patterns as $group => $keywords ) {
		foreach ( $keywords as $kw ) {
			if ( strpos( $hook, $kw ) === 0 || $hook === rtrim( $kw, '_' ) ) {
				return $group;
			}
		}
	}

	return 'other';
}

// ── HTTP ──────────────────────────────────────────────────────────────────────

/**
 * Fetches a URL and returns the HTML body, or false on failure.
 *
 * Retries up to $max_retries times with a 2-second back-off.
 *
 * @param  string $url
 * @param  int    $max_retries
 * @return string|false
 */
function fetch_html( string $url, int $max_retries = 3 ) {
	$context = stream_context_create(
		[
			'http' => [
				'method'          => 'GET',
				'header'          => "User-Agent: WPHookPermissions-HookFetcher/1.0 (+https://github.com/smartlogix)\r\n",
				'timeout'         => 30,
				'follow_location' => 1,
			],
			'ssl'  => [
				'verify_peer'      => true,
				'verify_peer_name' => true,
			],
		]
	);

	for ( $attempt = 1; $attempt <= $max_retries; $attempt++ ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$html = @file_get_contents( $url, false, $context );
		if ( false !== $html ) {
			return $html;
		}
		if ( $attempt < $max_retries ) {
			sleep( 2 );
		}
	}

	return false;
}

// ── HTML parsing ──────────────────────────────────────────────────────────────

/**
 * Detects the last page number from pagination links on the first page.
 *
 * @param  string $html
 * @return int
 */
function detect_last_page( string $html ): int {
	// WP DevHub pagination: /reference/hooks/page/N/
	preg_match_all( '|/reference/hooks/page/(\d+)/|', $html, $m );
	if ( ! empty( $m[1] ) ) {
		return (int) max( $m[1] );
	}
	return 1;
}

/**
 * Parses hook names and descriptions out of a DevHub hooks-list HTML page.
 *
 * Returns an array of [ 'name' => string, 'description' => string ] records.
 *
 * WP DevHub list-page structure (as of 2026):
 *
 *   <li class="wp-block-post post-NNN wp-parser-hook …">
 *     <div class="wp-block-group …">
 *       <div class="hook wp-block-wporg-code-short-title-parsed wp-block-wporg-code-short-title">
 *         <span class="wp-block-wporg-code-short-title__type">hook</span>
 *         <a href="…/reference/hooks/HOOK_NAME/">HOOK_NAME</a>
 *       </div>
 *       <div class="wp-block-post-excerpt">
 *         <p class="wp-block-post-excerpt__excerpt">Description text.</p>
 *       </div>
 *       <div class="wp-block-wporg-code-type-usage-info …">
 *         Used by <a href="…#used-by">N functions</a> | …
 *       </div>
 *     </div>
 *   </li>
 *
 * @param  string $html
 * @return array<int, array{name: string, description: string}>
 */
function parse_hooks_from_html( string $html ): array {
	$found = [];

	// ── DOM strategy ─────────────────────────────────────────────────────────

	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="UTF-8">' . $html );
	libxml_clear_errors();

	$xpath = new DOMXPath( $doc );

	/*
	 * Each hook is in a <li class="wp-block-post … wp-parser-hook …"> element.
	 * Target those list items directly so we never stray outside a single
	 * hook's block when looking for the description.
	 */
	$items = $xpath->query( '//li[contains(@class,"wp-parser-hook")]' );

	if ( $items && $items->length > 0 ) {
		foreach ( $items as $item ) {
			/** @var DOMElement $item */

			// ── Name: the <a> inside the title div ──────────────────────────
			// The title div has class "wp-block-wporg-code-short-title".
			// We grab only the direct <a> child of that div (not the <span>)
			// so we never accidentally pick up "N functions" links.
			$name_nodes = $xpath->query(
				'.//div[contains(@class,"wp-block-wporg-code-short-title")]/a',
				$item
			);

			if ( ! $name_nodes || 0 === $name_nodes->length ) {
				continue;
			}

			$name = trim( $name_nodes->item( 0 )->textContent );
			if ( '' === $name ) {
				continue;
			}

			// ── Description: the excerpt paragraph ──────────────────────────
			$desc_nodes = $xpath->query(
				'.//p[contains(@class,"wp-block-post-excerpt__excerpt")]',
				$item
			);

			$description = '';
			if ( $desc_nodes && $desc_nodes->length > 0 ) {
				$description = trim( $desc_nodes->item( 0 )->textContent );
			}

			$found[] = [ 'name' => $name, 'description' => $description ];
		}
	}

	if ( ! empty( $found ) ) {
		return $found;
	}

	// ── Regex fallback ────────────────────────────────────────────────────────

	/*
	 * Match the title div + excerpt div pair precisely so we never capture
	 * "N functions" link text from the usage-info div that follows.
	 *
	 * Pattern breakdown:
	 *   1. The title div (class contains "wp-block-wporg-code-short-title")
	 *      → captures the <a> link text as the hook name.
	 *   2. Any amount of HTML (non-greedy, incl. newlines).
	 *   3. The excerpt paragraph (class contains "wp-block-post-excerpt__excerpt")
	 *      → captures the text content as the description.
	 */
	$pattern = '@<div[^>]+class="[^"]*wp-block-wporg-code-short-title[^"]*"[^>]*>'
		. '(?:(?!</div>).)*?'                     // content before the closing a/div
		. '<a[^>]+>[^<]*</a>'                     // hook name link (text grabbed below)
		. '.*?'                                   // anything between divs
		. 'class="[^"]*wp-block-post-excerpt__excerpt[^"]*"[^>]*>\s*([^<]+)@si';

	// Two-step: first extract names, then descriptions.
	$name_pattern = '@<div[^>]+class="[^"]*wp-block-wporg-code-short-title[^"]*"[^>]*>'
		. '.*?<a[^>]+>([^<]+)</a>\s*</div>@si';

	if ( preg_match_all( $name_pattern, $html, $name_matches ) ) {
		// Also collect descriptions in order.
		preg_match_all(
			'@class="[^"]*wp-block-post-excerpt__excerpt[^"]*"[^>]*>\s*([^<]+)@i',
			$html,
			$desc_matches
		);

		foreach ( $name_matches[1] as $i => $raw_name ) {
			$name = trim( html_entity_decode( $raw_name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( '' === $name ) {
				continue;
			}
			$description = isset( $desc_matches[1][ $i ] )
				? trim( html_entity_decode( $desc_matches[1][ $i ], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) )
				: '';

			$found[] = [ 'name' => $name, 'description' => $description ];
		}
	}

	return $found;
}

// ── Load existing JSON ────────────────────────────────────────────────────────

/** @var array<string, array{description: string, group: string}> $hooks */
$hooks = [];

if ( ! $reset && file_exists( $output ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$raw = file_get_contents( $output );
	if ( false !== $raw && '' !== $raw ) {
		$decoded = json_decode( $raw, true );
		if ( is_array( $decoded ) ) {
			$hooks = $decoded;
		}
	}
	info( sprintf( 'Loaded %d existing entries from %s', count( $hooks ), $output ) );
} elseif ( $reset ) {
	info( 'Reset mode: existing JSON discarded, rebuilding from scratch.' );
}

// ── Detect total pages ────────────────────────────────────────────────────────

$first_page_html = null;

if ( 0 === $end_page ) {
	info( 'Detecting total page count …' );
	$first_page_html = fetch_html( 'https://developer.wordpress.org/reference/hooks/' );
	if ( false === $first_page_html ) {
		abort( 'Failed to fetch the first page. Check your internet connection.' );
	}
	$end_page = detect_last_page( $first_page_html );
	info( sprintf( 'Detected %d pages.', $end_page ) );
}

// ── Scrape pages ──────────────────────────────────────────────────────────────

$grand_total_added   = 0;
$grand_total_updated = 0;
$grand_total_skipped = 0;

// Column header.
info( sprintf(
	'%-6s %-6s  %-8s  %-7s  %-8s  %-9s  %s',
	'Page', 'Total', 'On page', 'Added', 'Updated', 'Unchanged', 'Grand total'
) );
info( str_repeat( '-', 72 ) );

for ( $page = $start_page; $page <= $end_page; $page++ ) {
	if ( 1 === $page && null !== $first_page_html ) {
		// Reuse the already-fetched first page.
		$html = $first_page_html;
	} else {
		$url  = 1 === $page
			? 'https://developer.wordpress.org/reference/hooks/'
			: sprintf( 'https://developer.wordpress.org/reference/hooks/page/%d/', $page );
		$html = fetch_html( $url );

		if ( false === $html ) {
			warn( sprintf( 'Page %d: fetch failed, skipping.', $page ) );
			continue;
		}
	}

	$page_hooks = parse_hooks_from_html( $html );

	if ( empty( $page_hooks ) ) {
		warn( sprintf( 'Page %d: no hooks parsed — HTML structure may have changed.', $page ) );
	}

	$page_added   = 0;
	$page_updated = 0;
	$page_skipped = 0;

	foreach ( $page_hooks as $entry ) {
		$name        = $entry['name'];
		$description = $entry['description'];

		if ( isset( $hooks[ $name ] ) ) {
			// Entry exists: update description only; preserve the existing group
			// so that custom overrides (via wphp/hook_groups filter) are not lost.
			if ( $hooks[ $name ]['description'] !== $description ) {
				$hooks[ $name ]['description'] = $description;
				$page_updated++;
			} else {
				$page_skipped++;
			}
		} else {
			// New entry: assign group automatically.
			$hooks[ $name ] = [
				'description' => $description,
				'group'       => infer_group( $name ),
			];
			$page_added++;
		}
	}

	$grand_total_added   += $page_added;
	$grand_total_updated += $page_updated;
	$grand_total_skipped += $page_skipped;

	info( sprintf(
		'%-6s %-6s  %-8s  %-7s  %-8s  %-9s  %s',
		$page . '/' . $end_page,
		$end_page,
		count( $page_hooks ),
		'+' . $page_added,
		'~' . $page_updated,
		$page_skipped,
		count( $hooks )
	) );

	// Polite delay between requests (skip on last page).
	if ( $page < $end_page && $delay_ms > 0 ) {
		usleep( $delay_ms * 1000 );
	}
}

// ── Sort and write ────────────────────────────────────────────────────────────

ksort( $hooks );

info( '' );
info( sprintf(
	'Summary: %d total hooks (%d added, %d updated, %d unchanged).',
	count( $hooks ),
	$grand_total_added,
	$grand_total_updated,
	$grand_total_skipped
) );

if ( $dry_run ) {
	info( '[dry-run] No file written.' );
	exit( 0 );
}

// Create data/ directory if it does not exist yet.
if ( ! is_dir( dirname( $output ) ) ) {
	if ( ! mkdir( dirname( $output ), 0755, true ) ) {
		abort( sprintf( 'Could not create directory: %s', dirname( $output ) ) );
	}
}

$json = json_encode( $hooks, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

if ( false === $json ) {
	abort( 'json_encode() failed: ' . json_last_error_msg() );
}

if ( false === file_put_contents( $output, $json . "\n" ) ) {
	abort( sprintf( 'Could not write to: %s', $output ) );
}

info( sprintf( 'Written: %s (%s)', $output, human_filesize( strlen( $json ) ) ) );

// ── Helpers ───────────────────────────────────────────────────────────────────

/**
 * Returns a human-readable file size string.
 *
 * @param  int $bytes
 * @return string
 */
function human_filesize( int $bytes ): string {
	if ( $bytes >= 1048576 ) {
		return round( $bytes / 1048576, 2 ) . ' MB';
	}
	if ( $bytes >= 1024 ) {
		return round( $bytes / 1024, 1 ) . ' KB';
	}
	return $bytes . ' B';
}
