<?php
/**
 * Capability checks.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Capability gate for every price-changing action.
 *
 * Capabilities, never role names: a store that has built a custom "Pricing
 * Manager" role must be able to grant access without editing this plugin.
 */
final class Capabilities {

	/**
	 * Capability required to view and run campaigns.
	 */
	public const MANAGE = 'manage_woocommerce';

	/**
	 * Capability required to override a safety guard or force a rollback past a
	 * detected conflict. Deliberately higher than MANAGE.
	 */
	public const FORCE = 'manage_options';

	/**
	 * The capability required for normal plugin use.
	 */
	public static function manage(): string {
		return (string) apply_filters( 'saletide_manage_capability', self::MANAGE );
	}

	/**
	 * The capability required for forced/destructive overrides.
	 */
	public static function force(): string {
		return (string) apply_filters( 'saletide_force_capability', self::FORCE );
	}

	/**
	 * Can the current user manage campaigns?
	 */
	public static function currentUserCanManage(): bool {
		return current_user_can( self::manage() );
	}

	/**
	 * Can the current user force past guards and conflicts?
	 */
	public static function currentUserCanForce(): bool {
		return current_user_can( self::force() );
	}

	/**
	 * Stop the request unless the user may manage campaigns.
	 *
	 * Used by screen renderers; AJAX uses the controller's guard instead.
	 */
	public static function requireManage(): void {
		if ( ! self::currentUserCanManage() ) {
			wp_die(
				esc_html__( 'You do not have permission to manage price campaigns.', 'saletide-for-woocommerce' ),
				esc_html__( 'Permission denied', 'saletide-for-woocommerce' ),
				array( 'response' => 403 )
			);
		}
	}
}
