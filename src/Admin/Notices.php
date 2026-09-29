<?php
/**
 * Admin notices.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Queues and renders WordPress admin notices.
 *
 * Notices survive the redirect after a form post via a per-user transient, so
 * "Campaign created" appears on the page the admin lands on rather than on the
 * page they just left.
 */
final class Notices {

	/**
	 * Queue a notice for the next page load.
	 *
	 * @param string $type    success|error|warning|info.
	 * @param string $message Message text.
	 */
	public static function queue( string $type, string $message ): void {
		$key      = self::key();
		$notices  = get_transient( $key );
		$notices  = is_array( $notices ) ? $notices : array();
		$notices[] = array(
			'type'    => in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ? $type : 'info',
			'message' => $message,
		);

		set_transient( $key, $notices, 60 );
	}

	/**
	 * Render and clear queued notices.
	 */
	public static function render(): void {
		$key     = self::key();
		$notices = get_transient( $key );

		if ( ! is_array( $notices ) || array() === $notices ) {
			return;
		}

		delete_transient( $key );

		foreach ( $notices as $notice ) {
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( (string) $notice['type'] ),
				esc_html( (string) $notice['message'] )
			);
		}
	}

	/**
	 * Dependency notice shown when WooCommerce is missing or too old.
	 */
	public static function missingWooCommerce(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$message = class_exists( 'WooCommerce' )
			? sprintf(
				/* translators: %s: minimum WooCommerce version. */
				__( 'Saletide needs WooCommerce %s or newer. Prices will not be changed until WooCommerce is updated.', 'saletide-for-woocommerce' ),
				SALETIDE_MIN_WC
			)
			: __( 'Saletide needs WooCommerce to be installed and active. It is currently inactive, so no pricing features are loaded.', 'saletide-for-woocommerce' );

		printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p></div>',
			esc_html__( 'Saletide:', 'saletide-for-woocommerce' ),
			esc_html( $message )
		);
	}

	/**
	 * Per-user transient key.
	 */
	private static function key(): string {
		return 'saletide_notices_' . get_current_user_id();
	}
}
