<?php
/**
 * Uninstall cleanup.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Removes Saletide's data when the plugin is deleted - but only on request.
 *
 * Conservative by design. Deleting the plugin removes nothing unless the
 * administrator explicitly opted in on the Settings screen, because the
 * campaign tables are the only record of what prices used to be. Someone
 * uninstalling to troubleshoot must not lose the ability to reinstall and roll
 * a campaign back.
 *
 * The free edition runs this from uninstall.php. Pro runs it from Freemius's
 * after_uninstall hook instead: while an uninstall.php exists WordPress never
 * fires the uninstall hook Freemius relies on.
 */
final class Uninstaller {

	/**
	 * Delete everything, if the administrator asked for that.
	 */
	public static function run(): void {
		$settings = get_option( 'salepilot_settings', array() );

		if ( ! is_array( $settings ) || 'yes' !== ( $settings['delete_data_on_uninstall'] ?? 'no' ) ) {
			return;
		}

		// Stop any queued work before the tables it refers to disappear.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'salepilot' );
		}

		wp_clear_scheduled_hook( 'salepilot_daily_maintenance' );

		Installer::dropEverything();

		delete_metadata( 'user', 0, 'saletide_quickstart_dismissed', '', true );
		delete_metadata( 'user', 0, 'saletide_review_dismissed', '', true );

		// Per-user notice transients.
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_saletide_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_saletide_' ) . '%'
			)
		);
		// phpcs:enable
	}
}
