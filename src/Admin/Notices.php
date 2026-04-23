<?php
/**
 * Admin notices: transient-backed, per-user-dismissible admin notice system.
 *
 * @package Smartlogix\WPHookPermissions\Admin
 */

declare( strict_types=1 );

namespace Smartlogix\WPHookPermissions\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Queues, renders, and dismisses admin notices for WP Hook Permissions.
 *
 * Notices are stored in a site-wide transient (keyed by notice ID).
 * Each user's dismissed notices are tracked in user meta.
 *
 * Dismissal is handled via a GET request to admin-post.php to avoid
 * JavaScript dependency in v1 (degrades gracefully to a full page load).
 *
 * @since 0.1.0
 */
class Notices {

	/**
	 * Transient key that holds all queued notices.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const TRANSIENT_KEY = 'wphp_admin_notices';

	/**
	 * User meta key that stores an array of notice IDs dismissed by the user.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const DISMISSED_META_KEY = 'wphp_dismissed_notices';

	/**
	 * Nonce action used for dismiss requests.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	const DISMISS_NONCE_ACTION = 'wphp_dismiss_notice';

	/**
	 * Removes a queued notice by ID.
	 *
	 * If the notice does not exist the call is a no-op.
	 *
	 * @since  0.1.0
	 * @param  string $id Unique notice identifier.
	 * @return void
	 */
	public function remove( string $id ): void {
		$notices = $this->get_queued();

		if ( array_key_exists( $id, $notices ) ) {
			unset( $notices[ $id ] );
			set_transient( self::TRANSIENT_KEY, $notices );
		}
	}

	/**
	 * Queues a new admin notice.
	 *
	 * @since  0.1.0
	 * @param  string $id      Unique notice identifier (lowercase, dashes).
	 * @param  string $message HTML-safe notice message (will be escaped on render).
	 * @param  string $type    WP admin notice type: 'info', 'success', 'warning', 'error'.
	 * @return void
	 */
	public function add( string $id, string $message, string $type = 'info' ): void {
		$notices        = $this->get_queued();
		$notices[ $id ] = [
			'message' => $message,
			'type'    => $this->sanitize_type( $type ),
		];

		set_transient( self::TRANSIENT_KEY, $notices );
	}

	/**
	 * Renders all queued notices that the current user has not dismissed.
	 *
	 * Hooked on 'admin_notices'.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$notices   = $this->get_queued();
		$dismissed = $this->get_dismissed_for_user( get_current_user_id() );

		foreach ( $notices as $id => $notice ) {
			if ( in_array( $id, $dismissed, true ) ) {
				continue;
			}

			$type        = esc_attr( $notice['type'] );
			$message     = wp_kses_post( $notice['message'] );
			$dismiss_url = wp_nonce_url(
				add_query_arg(
					[
						'action'    => 'wphp_dismiss_notice',
						'notice_id' => rawurlencode( $id ),
					],
					admin_url( 'admin-post.php' )
				),
				self::DISMISS_NONCE_ACTION . '_' . $id
			);

			printf(
				'<div class="notice notice-%1$s is-dismissible wphp-notice" data-id="%2$s"><p>%3$s</p>'
				. '<p><a href="%4$s">%5$s</a></p></div>',
				esc_attr( $type ),
				esc_attr( $id ),
				wp_kses_post( $message ),
				esc_url( $dismiss_url ),
				esc_html__( 'Dismiss', 'wp-hook-permissions' )
			);
		}
	}

	/**
	 * Handles the dismiss GET request from admin-post.php.
	 *
	 * Hooked on 'admin_post_wphp_dismiss_notice'.
	 *
	 * @since  0.1.0
	 * @return void
	 */
	public function handle_dismiss(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'wp-hook-permissions' ), 403 );
		}

		$notice_id = isset( $_GET['notice_id'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			? sanitize_key( wp_unslash( $_GET['notice_id'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			: '';

		if ( empty( $notice_id ) ) {
			$referer = wp_get_referer();
			wp_safe_redirect( $referer ? $referer : admin_url() );
			exit;
		}

		check_admin_referer( self::DISMISS_NONCE_ACTION . '_' . $notice_id );

		$user_id   = get_current_user_id();
		$dismissed = $this->get_dismissed_for_user( $user_id );

		if ( ! in_array( $notice_id, $dismissed, true ) ) {
			$dismissed[] = $notice_id;
			update_user_meta( $user_id, self::DISMISSED_META_KEY, $dismissed );
		}

		$referer = wp_get_referer();
		wp_safe_redirect( $referer ? $referer : admin_url() );
		exit;
	}

	/**
	 * Returns all currently queued notices.
	 *
	 * @since  0.1.0
	 * @return array<string, array<string, string>>
	 */
	private function get_queued(): array {
		$notices = get_transient( self::TRANSIENT_KEY );

		return is_array( $notices ) ? $notices : [];
	}

	/**
	 * Returns the list of notice IDs dismissed by the given user.
	 *
	 * @since  0.1.0
	 * @param  int $user_id WordPress user ID.
	 * @return string[]
	 */
	private function get_dismissed_for_user( int $user_id ): array {
		$meta = get_user_meta( $user_id, self::DISMISSED_META_KEY, true );

		return is_array( $meta ) ? $meta : [];
	}

	/**
	 * Normalises a notice type to one of the four valid WP admin notice types.
	 *
	 * @since  0.1.0
	 * @param  string $type Raw type string.
	 * @return string
	 */
	private function sanitize_type( string $type ): string {
		$allowed = [ 'info', 'success', 'warning', 'error' ];

		return in_array( $type, $allowed, true ) ? $type : 'info';
	}
}
