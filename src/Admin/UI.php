<?php
/**
 * Admin UI: settings page and plugin-activation notice handler.
 *
 * @package Smartlogix\WPHookPermissions\Admin
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Admin;

use Smartlogix\WPHookPermissions\HookTracker;
use Smartlogix\WPHookPermissions\PermissionStore;
use Smartlogix\WPHookPermissions\Utils\HookGrouper;
use Smartlogix\WPHookPermissions\Utils\PermissionsJson;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and renders the plugin's admin settings page.
 *
 * The page lives under Tools → Hook Permissions (tools.php?page=wphp).
 * It lists every tracked plugin, grouped by hook category, with a checkbox
 * per hook to allow or deny execution.
 *
 * Form submission goes to admin-post.php with action 'wphp_save_permissions'.
 * Nonce + capability checks are enforced on every write.
 *
 * @since 0.1.0
 */
class UI {

	/**
	 * Admin page slug.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const PAGE_SLUG = 'wphp';

	/**
	 * Action name sent to admin-post.php for saving permissions.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const SAVE_ACTION = 'wphp_save_permissions';

	/**
	 * Nonce action used to authenticate save requests.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const SAVE_NONCE_ACTION = 'wphp_save_permissions_nonce';

	/**
	 * Hook inventory tracker.
	 *
	 * @since 0.1.0
	 * @var HookTracker
	 */
	private HookTracker $tracker;

	/**
	 * Permission store for reading and writing hook rules.
	 *
	 * @since 0.1.0
	 * @var PermissionStore
	 */
	private PermissionStore $store;

	/**
	 * Hook category grouper.
	 *
	 * @since 0.1.0
	 * @var HookGrouper
	 */
	private HookGrouper $grouper;

	/**
	 * Admin notices handler.
	 *
	 * @since 0.1.0
	 * @var Notices
	 */
	private Notices $notices;

	/**
	 * Script and style enqueuer.
	 *
	 * @since 0.1.0
	 * @var Assets
	 */
	private Assets $assets;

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
	 * @param HookTracker     $tracker          Inventory tracker.
	 * @param PermissionStore $store            Permission store.
	 * @param HookGrouper     $grouper          Hook category grouper.
	 * @param Notices         $notices          Admin notices handler.
	 */
	public function __construct(
		HookTracker $tracker,
		PermissionStore $store,
		HookGrouper $grouper,
		Notices $notices
	) {
		$this->tracker          = $tracker;
		$this->store            = $store;
		$this->grouper          = $grouper;
		$this->notices          = $notices;
		$this->assets           = new Assets();
		$this->permissions_json = new PermissionsJson();
	}

	/**
	 * Registers the admin menu page under Tools.
	 *
	 * Hooked on 'admin_menu'.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function register_page(): void {
		$hook_suffix = add_management_page(
			__( 'Hook Permissions', 'wp-hook-permissions' ),
			__( 'Hook Permissions', 'wp-hook-permissions' ),
			'manage_options',
			self::PAGE_SLUG,
			[ $this, 'render_page' ]
		);

		if ( $hook_suffix ) {
			add_action( 'admin_print_styles-' . $hook_suffix, [ $this->assets, 'enqueue' ] );
		}
	}

	/**
	 * Registers the save handler on admin-post.php.
	 *
	 * Hooked on 'admin_init'.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function register_settings(): void {
		add_action( 'admin_post_' . self::SAVE_ACTION, [ $this, 'handle_save' ] );
	}

	/**
	 * Renders the full admin settings page.
	 *
	 * Without a `?plugin=` query arg the page shows a table of all active
	 * tracked plugins.  Selecting a plugin shows its individual permissions
	 * form with a back-link.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'wp-hook-permissions' ) );
		}

		$active_hooks = $this->get_active_tracked_plugins();

		$selected_plugin = '';

		if ( isset( $_GET['plugin'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$selected_plugin = sanitize_text_field( wp_unslash( $_GET['plugin'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		if ( '' !== $selected_plugin && array_key_exists( $selected_plugin, $active_hooks ) ) {
			$this->render_single_plugin_page( $selected_plugin, $active_hooks[ $selected_plugin ] );
			return;
		}

		$this->render_plugin_list_page( $active_hooks );
	}

	/**
	 * Handles the form submission that saves permissions for a plugin.
	 *
	 * Hooked on 'admin_post_wphp_save_permissions'.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function handle_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'wp-hook-permissions' ), 403 );
		}

		check_admin_referer( self::SAVE_NONCE_ACTION );

		$plugin_file = isset( $_POST['wphp_plugin_file'] )
			? sanitize_text_field( wp_unslash( $_POST['wphp_plugin_file'] ) )
			: '';

		if ( empty( $plugin_file ) ) {
			wp_safe_redirect( admin_url( 'tools.php?page=' . self::PAGE_SLUG . '&error=1' ) );
			exit;
		}

		// The submitted hook list is the set of ALLOWED hooks (checkboxes checked = allowed).
		$allowed_hooks = [];

		if ( isset( $_POST['wphp_hooks'] ) && is_array( $_POST['wphp_hooks'] ) ) {
			foreach ( array_keys( wp_unslash( $_POST['wphp_hooks'] ) ) as $hook ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				$allowed_hooks[] = sanitize_text_field( (string) $hook );
			}
		}

		// Retrieve all hooks tracked for this plugin and set permissions.
		$plugin_hooks = $this->tracker->get_for_plugin( $plugin_file );

		foreach ( array_keys( $plugin_hooks ) as $hook ) {
			$this->store->set( $plugin_file, $hook, in_array( $hook, $allowed_hooks, true ) );
		}

		$this->store->save();

		wp_safe_redirect(
			add_query_arg(
				[
					'page'    => self::PAGE_SLUG,
					'plugin'  => rawurlencode( $plugin_file ),
					'updated' => '1',
				],
				admin_url( 'tools.php' )
			)
		);
		exit;
	}

	/**
	 * Queues an admin notice when a plugin is activated.
	 *
	 * Hooked on 'activated_plugin'.
	 *
	 * @since  0.1.0
	 * @param  string $plugin Relative path of the activated plugin.
	 * @return void
	 */
	public function on_plugin_activated( string $plugin ): void {
		$manage_url = add_query_arg(
			[
				'page'   => self::PAGE_SLUG,
				'plugin' => rawurlencode( $plugin ),
			],
			admin_url( 'tools.php' )
		);

		$plugin_data = [];

		if ( function_exists( 'get_plugin_data' ) ) {
			$plugin_data = get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin );
		}

		$plugin_name = ! empty( $plugin_data['Name'] ) ? $plugin_data['Name'] : $plugin;

		$this->notices->add(
			'activated-' . sanitize_key( $plugin ),
			sprintf(
				/* translators: 1: Plugin name, 2: URL to permissions page. */
				__( '<strong>%1$s</strong> was activated. <a href="%2$s">Review its hook permissions</a>.', 'wp-hook-permissions' ),
				esc_html( $plugin_name ),
				esc_url( $manage_url )
			),
			'info'
		);
	}

	/**
	 * Cleans up notice, hook inventory, and stored permissions when a plugin
	 * is deactivated.
	 *
	 * Hooked on 'deactivated_plugin'.
	 *
	 * @since  0.1.0
	 * @param  string $plugin Relative path of the deactivated plugin.
	 * @return void
	 */
	public function on_plugin_deactivated( string $plugin ): void {
		// Drop the activation notice that was queued when the plugin activated.
		$this->notices->remove( 'activated-' . sanitize_key( $plugin ) );

		// Remove the hook inventory and permission data for this plugin.
		$this->tracker->remove_plugin( $plugin );
		$this->tracker->save();

		$this->store->remove_plugin( $plugin );
		$this->store->save();
	}

	/**
	 * Appends a "Hook Permissions" action link on the Plugins list screen for
	 * any plugin that has tracked hooks.
	 *
	 * Hooked on 'plugin_action_links'.
	 *
	 * @since  0.1.0
	 * @param  string[] $links       Existing action links.
	 * @param  string   $plugin_file Relative plugin file path.
	 * @return string[]
	 */
	public function add_plugin_action_link( array $links, string $plugin_file ): array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $links;
		}

		if ( empty( $this->tracker->get_for_plugin( $plugin_file ) ) ) {
			return $links;
		}

		$manage_url = add_query_arg(
			[
				'page'   => self::PAGE_SLUG,
				'plugin' => rawurlencode( $plugin_file ),
			],
			admin_url( 'tools.php' )
		);

		$links['wphp'] = '<a href="' . esc_url( $manage_url ) . '">'
			. esc_html__( 'Hook Permissions', 'wp-hook-permissions' )
			. '</a>';

		return $links;
	}

	// -----------------------------------------------------------------------
	// Private rendering helpers
	// -----------------------------------------------------------------------

	/**
	 * Returns only the tracked plugins that are currently active.
	 *
	 * @since  0.1.0
	 * @return array<string, array<string, array<string, array<string, mixed>>>>
	 */
	private function get_active_tracked_plugins(): array {
		$all_hooks      = $this->tracker->get_all();
		$active_plugins = (array) get_option( 'active_plugins', [] );

		return array_filter(
			$all_hooks,
			static fn( string $plugin_file ) => in_array( $plugin_file, $active_plugins, true ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Renders the plugin list table (main landing page for the settings area).
	 *
	 * @since  0.1.0
	 * @param  array<string, array<string, array<string, array<string, mixed>>>> $active_hooks Active tracked plugins → hooks map.
	 * @return void
	 */
	private function render_plugin_list_page( array $active_hooks ): void {
		?>
		<div class="wrap wphp-wrap">
			<h1><?php esc_html_e( 'Hook Permissions', 'wp-hook-permissions' ); ?></h1>

			<div class="notice notice-warning inline">
				<p><?php esc_html_e( 'Disabling hooks may break functionality. Only deny hooks you fully understand.', 'wp-hook-permissions' ); ?></p>
			</div>

			<?php if ( empty( $active_hooks ) ) : ?>
				<p><?php esc_html_e( 'No hook registrations have been tracked yet for active plugins. Browse your site to populate the hook inventory.', 'wp-hook-permissions' ); ?></p>
			<?php else : ?>
				<table class="wp-list-table widefat fixed striped wphp-plugin-list">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Plugin', 'wp-hook-permissions' ); ?></th>
							<th class="wphp-col-count"><?php esc_html_e( 'Hooks Tracked', 'wp-hook-permissions' ); ?></th>
							<th class="wphp-col-count"><?php esc_html_e( 'Denied', 'wp-hook-permissions' ); ?></th>
							<th class="wphp-col-actions"><?php esc_html_e( 'Actions', 'wp-hook-permissions' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $active_hooks as $plugin_file => $hooks ) : ?>
							<?php
							$hook_count   = count( $hooks );
							$denied_count = count(
								array_filter(
									array_keys( $hooks ),
									fn( string $hook ) => ! $this->store->is_allowed( $plugin_file, $hook )
								)
							);
							$manage_url   = add_query_arg(
								[
									'page'   => self::PAGE_SLUG,
									'plugin' => rawurlencode( $plugin_file ),
								],
								admin_url( 'tools.php' )
							);
							?>
							<tr>
								<td>
									<strong><?php echo esc_html( $this->plugin_display_name( $plugin_file ) ); ?></strong>
									<br><span class="wphp-plugin-file"><?php echo esc_html( $plugin_file ); ?></span>
								</td>
								<td><?php echo esc_html( (string) $hook_count ); ?></td>
								<td>
									<?php if ( $denied_count > 0 ) : ?>
										<span class="wphp-status-denied"><?php echo esc_html( (string) $denied_count ); ?></span>
									<?php else : ?>
										<?php echo esc_html( (string) $denied_count ); ?>
									<?php endif; ?>
								</td>
								<td>
									<a href="<?php echo esc_url( $manage_url ); ?>" class="button button-small">
										<?php esc_html_e( 'Manage Permissions', 'wp-hook-permissions' ); ?>
									</a>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders the permission form for a single plugin with a back-link header.
	 *
	 * @since  0.1.0
	 * @param  string                                             $plugin_file Plugin relative file.
	 * @param  array<string, array<string, array<string, mixed>>> $hooks       Hook inventory for this plugin.
	 * @return void
	 */
	private function render_single_plugin_page( string $plugin_file, array $hooks ): void {
		$back_url    = admin_url( 'tools.php?page=' . self::PAGE_SLUG );
		$plugin_name = $this->plugin_display_name( $plugin_file );
		?>
		<div class="wrap wphp-wrap">
			<h1>
				<?php
				printf(
					/* translators: %s: Plugin name. */
					esc_html__( 'Hook Permissions: %s', 'wp-hook-permissions' ),
					esc_html( $plugin_name )
				);
				?>
			</h1>

			<p>
				<a href="<?php echo esc_url( $back_url ); ?>" class="button">
					&larr; <?php esc_html_e( 'All Plugins', 'wp-hook-permissions' ); ?>
				</a>
			</p>

			<div class="notice notice-warning inline">
				<p><?php esc_html_e( 'Disabling hooks may break functionality. Only deny hooks you fully understand.', 'wp-hook-permissions' ); ?></p>
			</div>

			<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success inline">
					<p><?php esc_html_e( 'Permissions saved.', 'wp-hook-permissions' ); ?></p>
				</div>
			<?php endif; ?>

			<?php $this->render_permission_form( $plugin_file, $hooks ); ?>
		</div>
		<?php
	}

	/**
	 * Renders the permissions form for the selected plugin.
	 *
	 * @since  0.1.0
	 * @param  string                                             $plugin_file Plugin relative file.
	 * @param  array<string, array<string, array<string, mixed>>> $hooks       Hook inventory for this plugin.
	 * @return void
	 */
	private function render_permission_form( string $plugin_file, array $hooks ): void {
		$plugin_dir  = WP_PLUGIN_DIR . '/' . dirname( $plugin_file );
		$perms_notes = $this->permissions_json->get( $plugin_dir );
		$groups      = $this->grouper->get_groups();

		// Build grouped view: group → [ hook => { allowed, note, callbacks } ].
		$grouped = array_fill_keys( $groups, [] );

		foreach ( $hooks as $hook => $callbacks ) {
			$group       = $this->grouper->group_for( $hook );
			$core_desc   = $this->grouper->description_for( $hook );
			$author_note = $perms_notes[ $hook ] ?? '';

			$grouped[ $group ][ $hook ] = [
				'allowed'     => $this->store->is_allowed( $plugin_file, $hook ),
				'core_desc'   => $core_desc,
				'author_note' => $author_note,
				'callbacks'   => $callbacks,
			];
		}

		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wphp-form">
			<?php wp_nonce_field( self::SAVE_NONCE_ACTION ); ?>
			<input type="hidden" name="action"           value="<?php echo esc_attr( self::SAVE_ACTION ); ?>">
			<input type="hidden" name="wphp_plugin_file" value="<?php echo esc_attr( $plugin_file ); ?>">

			<?php foreach ( $groups as $group ) : ?>
				<?php
				if ( empty( $grouped[ $group ] ) ) :
					continue;
endif;
				?>

				<h2 class="wphp-group-heading"><?php echo esc_html( ucfirst( $group ) ); ?></h2>
				<table class="widefat wphp-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Hook', 'wp-hook-permissions' ); ?></th>
							<th><?php esc_html_e( 'Callback(s)', 'wp-hook-permissions' ); ?></th>
							<th><?php esc_html_e( 'Note', 'wp-hook-permissions' ); ?></th>
							<th><?php esc_html_e( 'Allow', 'wp-hook-permissions' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $grouped[ $group ] as $hook => $data ) : ?>
						<tr>
							<td><code><?php echo esc_html( $hook ); ?></code></td>
							<td>
								<?php foreach ( $data['callbacks'] as $hash => $meta ) : ?>
									<span class="wphp-callback"><?php echo esc_html( $meta['label'] ); ?></span><br>
								<?php endforeach; ?>
							</td>
							<td>
								<?php if ( '' !== $data['core_desc'] ) : ?>
									<span class="wphp-note-core"><?php echo esc_html( $data['core_desc'] ); ?></span>
								<?php endif; ?>
								<?php if ( '' !== $data['author_note'] ) : ?>
									<span class="wphp-note-author">
										<strong><?php esc_html_e( 'Author note:', 'wp-hook-permissions' ); ?></strong>
										<?php echo esc_html( $data['author_note'] ); ?>
									</span>
								<?php endif; ?>
							</td>
							<td>
								<input type="checkbox"
										name="wphp_hooks[<?php echo esc_attr( $hook ); ?>]"
										value="1"
										<?php checked( $data['allowed'] ); ?>>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endforeach; ?>

			<p class="submit">
				<?php submit_button( __( 'Save Permissions', 'wp-hook-permissions' ), 'primary', 'submit', false ); ?>
			</p>
		</form>
		<?php
	}

	/**
	 * Returns a human-readable display name for a plugin file.
	 *
	 * @since  0.1.0
	 * @param  string $plugin_file Relative plugin path.
	 * @return string
	 */
	private function plugin_display_name( string $plugin_file ): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			return $plugin_file;
		}

		$plugins = get_plugins();

		if ( isset( $plugins[ $plugin_file ]['Name'] ) ) {
			return $plugins[ $plugin_file ]['Name'];
		}

		// Theme pseudo-path: "themes/slug".
		if ( 0 === strpos( $plugin_file, 'themes/' ) ) {
			return ucfirst( str_replace( 'themes/', '', $plugin_file ) ) . ' (theme)';
		}

		return $plugin_file;
	}
}
