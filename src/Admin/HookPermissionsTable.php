<?php
/**
 * WP_List_Table subclass for the per-group hook-permissions table.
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
 * Renders one per-group hook row table inside the plugin permissions form.
 *
 * Each instance covers a single hook group (e.g. "system", "admin").  The
 * table is embedded inside an existing <form> tag managed by the caller, so
 * display_tablenav() is suppressed to prevent a conflicting bulk-actions nonce
 * from being injected into that form.
 *
 * @since 0.2.0
 */
class HookPermissionsTable extends \WP_List_Table {

	/**
	 * Pre-built rows for a single hook group.
	 *
	 * Keyed by hook name.  Each value: {
	 *   allowed:     bool,
	 *   core_desc:   string,
	 *   author_note: string,
	 *   callbacks:   array<string, array<string, mixed>>,
	 * }
	 *
	 * @since 0.2.0
	 * @var array<string, array<string, mixed>>
	 */
	private array $rows;

	/**
	 * @since 0.2.0
	 * @param array<string, array<string, mixed>> $rows Pre-built hook rows for one group.
	 */
	public function __construct( array $rows ) {
		parent::__construct(
			[
				'singular' => __( 'hook', 'wp-hook-permissions' ),
				'plural'   => __( 'hooks', 'wp-hook-permissions' ),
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
			'hook'      => __( 'Hook', 'wp-hook-permissions' ),
			'callbacks' => __( 'Callback(s)', 'wp-hook-permissions' ),
			'note'      => __( 'Note', 'wp-hook-permissions' ),
			'allow'     => __( 'Allow', 'wp-hook-permissions' ),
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

		$this->items = [];

		foreach ( $this->rows as $hook_name => $data ) {
			$this->items[] = array_merge( [ 'hook_name' => $hook_name ], $data );
		}
	}

	/**
	 * Suppresses the tablenav so that no bulk-action nonce is injected into the
	 * surrounding permissions form.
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
	 * Renders the Hook column.
	 *
	 * @since  0.2.0
	 * @param  array<string, mixed>|object $item Row data.
	 * @return string
	 */
	public function column_hook( $item ): string {
		return '<code>' . esc_html( (string) ( (array) $item )['hook_name'] ) . '</code>';
	}

	/**
	 * Renders the Callback(s) column.
	 *
	 * @since  0.2.0
	 * @param  array<string, mixed>|object $item Row data.
	 * @return string
	 */
	public function column_callbacks( $item ): string {
		$out = '';

		foreach ( (array) ( (array) $item )['callbacks'] as $meta ) {
			$out .= '<span class="wphp-callback">' . esc_html( (string) $meta['label'] ) . '</span><br>';
		}

		return $out;
	}

	/**
	 * Renders the Note column: WP core description, then optional author note.
	 *
	 * @since  0.2.0
	 * @param  array<string, mixed>|object $item Row data.
	 * @return string
	 */
	public function column_note( $item ): string {
		$item = (array) $item;
		$out  = '';

		if ( '' !== (string) $item['core_desc'] ) {
			$out .= '<span class="wphp-note-core">' . esc_html( (string) $item['core_desc'] ) . '</span>';
		}

		if ( '' !== (string) $item['author_note'] ) {
			$out .= '<span class="wphp-note-author"><strong>'
				. esc_html__( 'Author note:', 'wp-hook-permissions' )
				. '</strong> '
				. esc_html( (string) $item['author_note'] )
				. '</span>';
		}

		return $out;
	}

	/**
	 * Renders the Allow column checkbox.
	 *
	 * @since  0.2.0
	 * @param  array<string, mixed>|object $item Row data.
	 * @return string
	 */
	public function column_allow( $item ): string {
		$item = (array) $item;

		return '<input type="checkbox"'
			. ' name="wphp_hooks[' . esc_attr( (string) $item['hook_name'] ) . ']"'
			. ' value="1"'
			. checked( (bool) $item['allowed'], true, false )
			. '>';
	}
}
