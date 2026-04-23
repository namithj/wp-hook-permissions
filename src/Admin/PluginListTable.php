<?php
/**
 * WP_List_Table subclass for the plugin overview table.
 *
 * @package Smartlogix\WPHookPermissions\Admin
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Admin;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Renders the tracked-plugin summary table on the Hook Permissions main page.
 *
 * Each row represents one active tracked plugin and shows the number of hooks
 * tracked, how many are currently denied, and a link to manage permissions.
 *
 * @since 0.2.0
 */
class PluginListTable extends \WP_List_Table {

	/**
	 * Pre-built row data supplied by the caller.
	 *
	 * Each element: {
	 *   plugin_file:   string,
	 *   display_name:  string,
	 *   hook_count:    int,
	 *   denied_count:  int,
	 * }
	 *
	 * @since 0.2.0
	 * @var array<int, array<string, mixed>>
	 */
	private array $rows;

	/**
	 * @since 0.2.0
	 * @param array<int, array<string, mixed>> $rows Pre-built row data.
	 */
	public function __construct( array $rows ) {
		parent::__construct(
			[
				'singular' => __( 'plugin', 'wp-hook-permissions' ),
				'plural'   => __( 'plugins', 'wp-hook-permissions' ),
				'ajax'     => false,
			]
		);

		$this->rows = $rows;
	}

	/**
	 * Returns the table column definitions.
	 *
	 * @since  0.2.0
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return [
			'plugin'        => __( 'Plugin', 'wp-hook-permissions' ),
			'hooks_tracked' => __( 'Hooks Tracked', 'wp-hook-permissions' ),
			'denied'        => __( 'Denied', 'wp-hook-permissions' ),
			'actions'       => __( 'Actions', 'wp-hook-permissions' ),
		];
	}

	/**
	 * Populates $this->items ready for display().
	 *
	 * @since  0.2.0
	 * @return void
	 */
	public function prepare_items(): void {
		$this->_column_headers = [ $this->get_columns(), [], [] ];
		$this->items           = $this->rows;
	}

	/**
	 * Suppresses the tablenav (bulk-action nonce, pagination, etc.) since this
	 * table does not use bulk actions and is not paginated.
	 *
	 * @since  0.2.0
	 * @param  string $which 'top' or 'bottom'.
	 * @return void
	 */
	protected function display_tablenav( $which ): void {}

	/**
	 * Fallback column renderer (unused — all columns have dedicated methods).
	 *
	 * @since  0.2.0
	 * @param  array<string, mixed>|object $item        Row data.
	 * @param  string                      $column_name Column key.
	 * @return string
	 */
	public function column_default( $item, $column_name ): string {
		return '';
	}

	/**
	 * Renders the Plugin column.
	 *
	 * @since  0.2.0
	 * @param  array<string, mixed>|object $item Row data.
	 * @return string
	 */
	public function column_plugin( $item ): string {
		$item = (array) $item;
		return '<strong>' . esc_html( (string) $item['display_name'] ) . '</strong>'
			. '<br><span class="wphp-plugin-file">' . esc_html( (string) $item['plugin_file'] ) . '</span>';
	}

	/**
	 * Renders the Hooks Tracked column.
	 *
	 * @since  0.2.0
	 * @param  array<string, mixed>|object $item Row data.
	 * @return string
	 */
	public function column_hooks_tracked( $item ): string {
		return esc_html( (string) ( (array) $item )['hook_count'] );
	}

	/**
	 * Renders the Denied column (with a red badge when count > 0).
	 *
	 * @since  0.2.0
	 * @param  array<string, mixed>|object $item Row data.
	 * @return string
	 */
	public function column_denied( $item ): string {
		$count = (int) ( (array) $item )['denied_count'];

		if ( $count > 0 ) {
			return '<span class="wphp-status-denied">' . esc_html( (string) $count ) . '</span>';
		}

		return esc_html( (string) $count );
	}

	/**
	 * Renders the Actions column.
	 *
	 * @since  0.2.0
	 * @param  array<string, mixed>|object $item Row data.
	 * @return string
	 */
	public function column_actions( $item ): string {
		$manage_url = add_query_arg(
			[
				'page'   => UI::PAGE_SLUG,
				'plugin' => rawurlencode( (string) ( (array) $item )['plugin_file'] ),
			],
			admin_url( 'tools.php' )
		);

		return '<a href="' . esc_url( $manage_url ) . '" class="button button-small">'
			. esc_html__( 'Manage Permissions', 'wp-hook-permissions' )
			. '</a>';
	}
}
