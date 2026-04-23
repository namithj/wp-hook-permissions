<?php
/**
 * Activation Guard: intercepts plugin/theme activation to show a hook-review modal.
 *
 * When a user clicks "Activate" on plugins.php or themes.php the browser
 * shows a modal listing every hook the item registers (scanned via
 * StaticScanner).  The user can set Allow/Deny per hook, then click
 * "Accept & Activate" to proceed — or "Go Back" to cancel.
 *
 * Architecture:
 *  1. JS on plugins.php / themes.php intercepts activate-link clicks.
 *  2. AJAX preflight: scans hooks, returns list with current permission state.
 *  3. AJAX activate: saves permissions, creates a one-time transient token,
 *     returns the real WP activation URL (with the token appended).
 *  4. JS redirects to that URL.
 *  5. `admin_action_activate` (priority 1) verifies + consumes the token.
 *     Without a valid token the request is bounced back with a notice.
 *  6. WP's own activation code runs normally (nonce/cap verified by WP core).
 *
 * @package Smartlogix\WPHookPermissions\Admin
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Admin;

use Smartlogix\WPHookPermissions\PermissionStore;
use Smartlogix\WPHookPermissions\HookTracker;
use Smartlogix\WPHookPermissions\Scanner\StaticScanner;
use Smartlogix\WPHookPermissions\Utils\HookGrouper;
use Smartlogix\WPHookPermissions\Utils\PermissionsJson;

defined( 'ABSPATH' ) || exit;

/**
 * Intercepts plugin/theme activation and enforces a hook-review step.
 *
 * @since 0.1.0
 */
class ActivationGuard {

	/**
	 * Nonce action for all guard AJAX calls.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const NONCE_ACTION = 'wphp_guard';

	/**
	 * AJAX action for the hook-preflight scan.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const PREFLIGHT_ACTION = 'wphp_preflight';

	/**
	 * AJAX action for saving permissions and issuing the activation token.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const ACTIVATE_ACTION = 'wphp_activate';

	/**
	 * Transient key prefix for one-time activation tokens.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const TOKEN_PREFIX = 'wphp_act_';

	/**
	 * Token TTL in seconds (2 minutes — ample for a page redirect).
	 *
	 * @since 0.1.0
	 * @var int
	 */
	const TOKEN_TTL = 120;

	/**
	 * Query arg added to the back URL when a direct activation is blocked.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const BLOCKED_QUERY_ARG = 'wphp_guard_required';

	/**
	 * Static PHP file scanner for detecting hook registrations.
	 *
	 * @since 0.1.0
	 * @var StaticScanner
	 */
	private StaticScanner $scanner;

	/**
	 * Permission store for reading hook allow/deny rules.
	 *
	 * @since 0.1.0
	 * @var PermissionStore
	 */
	private PermissionStore $store;

	/**
	 * Hook inventory tracker.
	 *
	 * @since 0.1.0
	 * @var HookTracker
	 */
	private HookTracker $tracker;

	/**
	 * Hook category grouper.
	 *
	 * @since 0.1.0
	 * @var HookGrouper
	 */
	private HookGrouper $grouper;

	/**
	 * JSON permissions file reader/writer.
	 *
	 * @since 0.1.0
	 * @var PermissionsJson
	 */
	private PermissionsJson $permissions_json;

	/**
	 * Constructor.
	 *
	 * @since 0.1.0
	 * @param StaticScanner   $scanner  PHP token scanner.
	 * @param PermissionStore $store    Permission store.
	 * @param HookTracker     $tracker  Hook inventory.
	 * @param HookGrouper     $grouper  Hook category grouper.
	 */
	public function __construct(
		StaticScanner $scanner,
		PermissionStore $store,
		HookTracker $tracker,
		HookGrouper $grouper
	) {
		$this->scanner          = $scanner;
		$this->store            = $store;
		$this->tracker          = $tracker;
		$this->grouper          = $grouper;
		$this->permissions_json = new PermissionsJson();
	}

	/**
	 * Registers all WordPress hooks required by the guard.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function register(): void {
		// Priority 1 → run before WP's own activation logic in plugins.php/themes.php.
		add_action( 'admin_action_activate', [ $this, 'intercept_activation' ], 1 );

		// Enqueue JS/CSS only on the pages that need it.
		add_action( 'admin_enqueue_scripts', [ $this, 'maybe_enqueue' ] );

		// Admin notice when a direct activation attempt was blocked.
		add_action( 'admin_notices', [ $this, 'render_guard_notice' ] );

		// AJAX endpoints.
		add_action( 'wp_ajax_' . self::PREFLIGHT_ACTION, [ $this, 'handle_preflight' ] );
		add_action( 'wp_ajax_' . self::ACTIVATE_ACTION, [ $this, 'handle_activate' ] );
	}

	// -----------------------------------------------------------------------
	// Activation interception
	// -----------------------------------------------------------------------

	/**
	 * Fires on `admin_action_activate` (priority 1) and blocks any activation
	 * that does not carry a valid one-time guard token.
	 *
	 * If a valid token is found, it is consumed (deleted) and this method
	 * returns, allowing WP's normal activation code to proceed.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function intercept_activation(): void {
		// Only relevant for users who can actually activate plugins/themes.
		if ( ! current_user_can( 'activate_plugins' ) && ! current_user_can( 'switch_themes' ) ) {
			return;
		}

		// Allow the request through if a valid one-time token is present.
		$token = isset( $_GET['wphp_token'] ) ? sanitize_key( wp_unslash( $_GET['wphp_token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( '' !== $token ) {
			$stored = get_transient( self::TOKEN_PREFIX . $token );

			if ( false !== $stored ) {
				// Consume the token — each token is single-use.
				delete_transient( self::TOKEN_PREFIX . $token );
				return;
			}
		}

		// No valid token: redirect back with a notice.
		$is_theme = isset( $_GET['stylesheet'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$back_url = $is_theme ? admin_url( 'themes.php' ) : admin_url( 'plugins.php' );

		wp_safe_redirect( add_query_arg( self::BLOCKED_QUERY_ARG, '1', $back_url ) );
		exit;
	}

	// -----------------------------------------------------------------------
	// Asset enqueuing
	// -----------------------------------------------------------------------

	/**
	 * Enqueues the guard JS and CSS on plugins.php and themes.php.
	 *
	 * Hooked on `admin_enqueue_scripts`.
	 *
	 * @since  0.1.0
	 * @param  string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function maybe_enqueue( string $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, [ 'plugins.php', 'themes.php' ], true ) ) {
			return;
		}

		if ( ! current_user_can( 'activate_plugins' ) && ! current_user_can( 'switch_themes' ) ) {
			return;
		}

		wp_enqueue_style(
			'wphp-activation-guard',
			WPHP_PLUGIN_URL . '/assets/css/activation-guard.css',
			[],
			WPHP_VERSION
		);

		wp_enqueue_script(
			'wphp-activation-guard',
			WPHP_PLUGIN_URL . '/assets/js/activation-guard.js',
			[ 'jquery' ],
			WPHP_VERSION,
			true
		);

		wp_localize_script(
			'wphp-activation-guard',
			'wphpGuard',
			[
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( self::NONCE_ACTION ),
				'isThemes' => ( 'themes.php' === $hook_suffix ),
				'i18n'     => [
					'modalTitle'   => __( 'Hook Permissions Review', 'wp-hook-permissions' ),
					'activate'     => __( 'Accept & Activate', 'wp-hook-permissions' ),
					'goBack'       => __( 'Go Back', 'wp-hook-permissions' ),
					'loading'      => __( 'Scanning hooks\u2026', 'wp-hook-permissions' ),
					'errorLoad'    => __( 'Failed to scan hooks. Please try again.', 'wp-hook-permissions' ),
					'colHook'      => __( 'Hook', 'wp-hook-permissions' ),
					'colGroup'     => __( 'Group', 'wp-hook-permissions' ),
					'colNote'      => __( 'Note', 'wp-hook-permissions' ),
					'colAllow'     => __( 'Allow', 'wp-hook-permissions' ),
					'authorNote'   => __( 'Author note:', 'wp-hook-permissions' ),
					'noHooks'      => __( 'No hook registrations detected.', 'wp-hook-permissions' ),
					'guardNotice'  => __( 'Hook permissions must be reviewed before activation.', 'wp-hook-permissions' ),
					'guardBlocked' => __( 'Plugin/theme activation blocked: please use the Hook Permissions review flow.', 'wp-hook-permissions' ),
					'activating'   => __( 'Activating\u2026', 'wp-hook-permissions' ),
					'warningNote'  => __( 'Review hook permissions before activating. Denying required hooks may break functionality.', 'wp-hook-permissions' ),
				],
			]
		);
	}

	// -----------------------------------------------------------------------
	// Admin notice
	// -----------------------------------------------------------------------

	/**
	 * Displays a notice when a direct activation attempt was blocked.
	 *
	 * Hooked on `admin_notices`.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function render_guard_notice(): void {
		$screen = get_current_screen();

		if ( ! $screen ) {
			return;
		}

		if ( ! in_array( $screen->id, [ 'plugins', 'themes' ], true ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET[ self::BLOCKED_QUERY_ARG ] ) ) {
			return;
		}

		?>
		<div class="notice notice-warning is-dismissible">
			<p><?php esc_html_e( 'Activation blocked: please click Activate through the Hook Permissions review flow.', 'wp-hook-permissions' ); ?></p>
		</div>
		<?php
	}

	// -----------------------------------------------------------------------
	// AJAX: preflight scan
	// -----------------------------------------------------------------------

	/**
	 * AJAX handler: scans a plugin/theme's PHP files for hook registrations
	 * and returns them as JSON, annotated with current Allow/Deny state.
	 *
	 * POST params:
	 *   item_type  string  'plugin' | 'theme'
	 *   item       string  Plugin relative file path OR theme stylesheet slug.
	 *
	 * @since  0.1.0
	 * @return void  (sends JSON response)
	 */
	public function handle_preflight(): void {
		check_ajax_referer( self::NONCE_ACTION );

		if ( ! current_user_can( 'activate_plugins' ) && ! current_user_can( 'switch_themes' ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Insufficient permissions.', 'wp-hook-permissions' ) ],
				403
			);
		}

		$item_type = isset( $_POST['item_type'] ) ? sanitize_key( wp_unslash( $_POST['item_type'] ) ) : '';
		$item      = isset( $_POST['item'] ) ? sanitize_text_field( wp_unslash( $_POST['item'] ) ) : '';

		if ( '' === $item_type || '' === $item ) {
			wp_send_json_error(
				[ 'message' => __( 'Invalid request.', 'wp-hook-permissions' ) ],
				400
			);
		}

		$scan_dir = $this->resolve_scan_dir( $item_type, $item );

		if ( null === $scan_dir ) {
			wp_send_json_error(
				[ 'message' => __( 'Could not locate plugin/theme directory.', 'wp-hook-permissions' ) ],
				400
			);
		}

		// Scan + deduplicate by hook name (multiple files can register the same hook).
		$raw_hooks = $this->scanner->scan_plugin( $scan_dir );
		$notes     = $this->permissions_json->get( $scan_dir );

		$deduplicated = [];

		foreach ( $raw_hooks as $entry ) {
			$hook = $entry['hook'];

			if ( isset( $deduplicated[ $hook ] ) ) {
				continue;
			}

			$deduplicated[ $hook ] = [
				'hook'        => $hook,
				'type'        => $entry['type'],
				'group'       => $this->grouper->group_for( $hook ),
				'allowed'     => $this->store->is_allowed( $item, $hook ),
				'core_desc'   => $this->grouper->description_for( $hook ),
				'author_note' => isset( $notes[ $hook ] ) ? $notes[ $hook ] : '',
			];
		}

		// Sort: group then hook name for consistent display.
		uasort(
			$deduplicated,
			static function ( array $a, array $b ): int {
				$cmp = strcmp( $a['group'], $b['group'] );
				return ( 0 !== $cmp ) ? $cmp : strcmp( $a['hook'], $b['hook'] );
			}
		);

		wp_send_json_success( [ 'hooks' => array_values( $deduplicated ) ] );
	}

	// -----------------------------------------------------------------------
	// AJAX: save permissions + issue activation token
	// -----------------------------------------------------------------------

	/**
	 * AJAX handler: persists permission choices and returns a signed, one-time
	 * activation URL for the JS to redirect to.
	 *
	 * POST params:
	 *   item_type    string   'plugin' | 'theme'
	 *   item         string   Plugin relative file path OR theme stylesheet slug.
	 *   permissions  array    [ hook_name => 1|0 ]
	 *
	 * @since  0.1.0
	 * @return void  (sends JSON response)
	 */
	public function handle_activate(): void {
		check_ajax_referer( self::NONCE_ACTION );

		if ( ! current_user_can( 'activate_plugins' ) && ! current_user_can( 'switch_themes' ) ) {
			wp_send_json_error(
				[ 'message' => __( 'Insufficient permissions.', 'wp-hook-permissions' ) ],
				403
			);
		}

		$item_type   = isset( $_POST['item_type'] ) ? sanitize_key( wp_unslash( $_POST['item_type'] ) ) : '';
		$item        = isset( $_POST['item'] ) ? sanitize_text_field( wp_unslash( $_POST['item'] ) ) : '';
		$permissions = ( isset( $_POST['permissions'] ) && is_array( $_POST['permissions'] ) )
			? $_POST['permissions'] // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			: [];

		if ( '' === $item_type || '' === $item ) {
			wp_send_json_error(
				[ 'message' => __( 'Invalid request.', 'wp-hook-permissions' ) ],
				400
			);
		}

		// Persist permission choices.
		foreach ( $permissions as $hook => $allowed ) {
			$this->store->set( $item, sanitize_text_field( (string) $hook ), (bool) $allowed );
		}

		$this->store->save();

		// Create a single-use token stored server-side.
		$token = wp_generate_password( 32, false );
		set_transient( self::TOKEN_PREFIX . $token, $item, self::TOKEN_TTL );

		// Build the real WP activation URL and append our token.
		$redirect = $this->build_activation_url( $item_type, $item, $token );

		wp_send_json_success( [ 'redirect' => $redirect ] );
	}

	// -----------------------------------------------------------------------
	// Private helpers
	// -----------------------------------------------------------------------

	/**
	 * Resolves the filesystem directory to scan for a plugin or theme.
	 *
	 * @since  0.1.0
	 * @param  string $item_type 'plugin' | 'theme'.
	 * @param  string $item      Plugin relative file OR theme stylesheet slug.
	 * @return string|null       Absolute path, or null when the directory cannot be found.
	 */
	private function resolve_scan_dir( string $item_type, string $item ): ?string {
		if ( 'plugin' === $item_type ) {
			$dir = WP_PLUGIN_DIR . '/' . dirname( $item );

			return is_dir( $dir ) ? $dir : null;
		}

		if ( 'theme' === $item_type ) {
			$theme = wp_get_theme( $item );

			if ( ! $theme->exists() ) {
				return null;
			}

			return $theme->get_stylesheet_directory();
		}

		return null;
	}

	/**
	 * Builds the standard WP activation URL with our guard token appended.
	 *
	 * @since  0.1.0
	 * @param  string $item_type 'plugin' | 'theme'.
	 * @param  string $item      Plugin relative file OR theme stylesheet slug.
	 * @param  string $token     One-time guard token.
	 * @return string            Absolute admin URL.
	 */
	private function build_activation_url( string $item_type, string $item, string $token ): string {
		if ( 'plugin' === $item_type ) {
			return add_query_arg(
				[
					'action'     => 'activate',
					'plugin'     => rawurlencode( $item ),
					'wphp_token' => $token,
					'_wpnonce'   => wp_create_nonce( 'activate-plugin_' . $item ),
				],
				admin_url( 'plugins.php' )
			);
		}

		// Theme activation.
		return add_query_arg(
			[
				'action'     => 'activate',
				'stylesheet' => rawurlencode( $item ),
				'wphp_token' => $token,
				'_wpnonce'   => wp_create_nonce( 'switch-theme_' . $item ),
			],
			admin_url( 'themes.php' )
		);
	}
}
