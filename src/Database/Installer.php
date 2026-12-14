<?php
/**
 * Activation, migration and cleanup.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Database;

use Saletide\Support\Logger;
use Saletide\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Manages the plugin's database lifecycle.
 *
 * Deactivation intentionally destroys nothing: an admin who deactivates to
 * troubleshoot must still be able to roll back last week's campaign afterwards.
 */
final class Installer {

	/**
	 * Runs on plugin activation.
	 */
	public static function activate(): void {
		if ( ! self::woocommerceAvailable() ) {
			// Do not create tables for a plugin that cannot run. The admin
			// notice from Plugin::boot() explains the dependency.
			return;
		}

		self::installTables();
		add_option( Settings::OPTION, Settings::defaults(), '', 'no' );
	}

	/**
	 * Runs on plugin deactivation.
	 *
	 * Cancels queued work so a deactivated plugin cannot half-apply a campaign,
	 * but keeps every row of history and every rollback snapshot.
	 */
	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'salepilot' );
		}

		wp_clear_scheduled_hook( 'salepilot_daily_maintenance' );
	}

	/**
	 * Create or upgrade tables, then record the schema version.
	 */
	public static function installTables(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		foreach ( Schema::statements() as $statement ) {
			dbDelta( $statement );
		}

		update_option( Schema::VERSION_OPTION, Schema::VERSION, false );
	}

	/**
	 * Run pending migrations.
	 *
	 * Called on every admin request, but the version comparison makes it a
	 * single option read in the common case.
	 */
	public static function maybeUpgrade(): void {
		$installed = (string) get_option( Schema::VERSION_OPTION, '' );

		if ( Schema::VERSION === $installed ) {
			return;
		}

		try {
			self::installTables();
			Logger::info(
				'Database schema updated.',
				array(
					'from' => $installed ?: 'none',
					'to'   => Schema::VERSION,
				)
			);
		} catch ( \Throwable $e ) {
			Logger::error( 'Database migration failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Are all of the plugin's tables present?
	 */
	public static function tablesExist(): bool {
		global $wpdb;

		foreach ( Schema::allTables() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			if ( $found !== $table ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Delete every table and option this plugin owns.
	 *
	 * Only ever called from uninstall.php, and only when the administrator has
	 * explicitly opted in via the setting.
	 */
	public static function dropEverything(): void {
		global $wpdb;

		foreach ( Schema::allTables() as $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names come from Schema, never from input.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}

		delete_option( Settings::OPTION );
		delete_option( \Saletide\Frontend\Countdown::OPTION );
		delete_transient( \Saletide\Frontend\Countdown::END_CACHE );
		delete_option( Schema::VERSION_OPTION );
	}

	/**
	 * Is WooCommerce loaded and new enough?
	 */
	public static function woocommerceAvailable(): bool {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return false;
		}

		if ( defined( 'WC_VERSION' ) && version_compare( (string) WC_VERSION, SALETIDE_MIN_WC, '<' ) ) {
			return false;
		}

		return true;
	}
}
