<?php
/**
 * Table names and DDL.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Schema definition for the plugin's custom tables.
 *
 * Custom tables rather than options: a single campaign over a few thousand
 * variations produces a few thousand snapshot rows, and that has no business
 * living in wp_options where it would be serialised, re-serialised and possibly
 * autoloaded on every request.
 */
final class Schema {

	/**
	 * Bump when the DDL below changes; Installer compares and re-runs dbDelta.
	 */
	public const VERSION = '1.0.2';

	/*
	 * Stored names (this option, the tables below, the settings option and the
	 * scheduled hooks) keep the plugin's former salepilot prefix, so sites that
	 * ran it under that name need no migration.
	 */
	public const VERSION_OPTION = 'salepilot_db_version';

	/**
	 * Campaigns table name.
	 */
	public static function campaigns(): string {
		global $wpdb;
		return $wpdb->prefix . 'salepilot_campaigns';
	}

	/**
	 * Campaign items (the frozen snapshot) table name.
	 */
	public static function items(): string {
		global $wpdb;
		return $wpdb->prefix . 'salepilot_campaign_items';
	}

	/**
	 * Per-item overrides table name.
	 */
	public static function overrides(): string {
		global $wpdb;
		return $wpdb->prefix . 'salepilot_overrides';
	}

	/**
	 * Every table this plugin owns.
	 *
	 * @return string[]
	 */
	public static function allTables(): array {
		return array( self::campaigns(), self::items(), self::overrides() );
	}

	/**
	 * DDL statements for dbDelta.
	 *
	 * dbDelta is picky: two spaces after PRIMARY KEY, one field per line, and
	 * KEY names must be present. Do not reformat casually.
	 *
	 * @return string[]
	 */
	public static function statements(): array {
		global $wpdb;

		$charset = $wpdb->get_charset_collate();

		$campaigns = self::campaigns();
		$items     = self::items();
		$overrides = self::overrides();

		$sql = array();

		$sql[] = "CREATE TABLE {$campaigns} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(191) NOT NULL DEFAULT '',
			kind varchar(20) NOT NULL DEFAULT 'campaign',
			status varchar(20) NOT NULL DEFAULT 'draft',
			parent_campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
			operation_type varchar(32) NOT NULL DEFAULT '',
			amount decimal(18,6) DEFAULT NULL,
			target_field varchar(20) NOT NULL DEFAULT 'sale_price',
			base_field varchar(20) NOT NULL DEFAULT 'regular_price',
			existing_sale_policy varchar(32) NOT NULL DEFAULT '',
			rounding_mode varchar(32) NOT NULL DEFAULT '',
			rounding_config text DEFAULT NULL,
			filters longtext DEFAULT NULL,
			config longtext DEFAULT NULL,
			start_at datetime DEFAULT NULL,
			end_at datetime DEFAULT NULL,
			total_items int(11) NOT NULL DEFAULT 0,
			processed_items int(11) NOT NULL DEFAULT 0,
			succeeded_items int(11) NOT NULL DEFAULT 0,
			failed_items int(11) NOT NULL DEFAULT 0,
			skipped_items int(11) NOT NULL DEFAULT 0,
			conflict_items int(11) NOT NULL DEFAULT 0,
			total_batches int(11) NOT NULL DEFAULT 0,
			built_batches int(11) NOT NULL DEFAULT 0,
			build_cursor int(11) NOT NULL DEFAULT 0,
			build_page int(11) NOT NULL DEFAULT 0,
			build_pages int(11) NOT NULL DEFAULT 0,
			token varchar(64) NOT NULL DEFAULT '',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			started_at datetime DEFAULT NULL,
			completed_at datetime DEFAULT NULL,
			rolled_back_at datetime DEFAULT NULL,
			error_message text DEFAULT NULL,
			version int(11) NOT NULL DEFAULT 1,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY kind_status (kind,status),
			KEY created_at (created_at),
			KEY parent_campaign_id (parent_campaign_id),
			KEY token (token)
		) {$charset};";

		$sql[] = "CREATE TABLE {$items} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
			batch_no int(11) NOT NULL DEFAULT 0,
			product_id bigint(20) unsigned NOT NULL DEFAULT 0,
			parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
			product_type varchar(32) NOT NULL DEFAULT '',
			sku varchar(191) NOT NULL DEFAULT '',
			name text DEFAULT NULL,
			attributes text DEFAULT NULL,
			language_code varchar(16) NOT NULL DEFAULT '',
			source_language_code varchar(16) NOT NULL DEFAULT '',
			translation_count int(11) NOT NULL DEFAULT 0,
			source_regular_price decimal(18,6) DEFAULT NULL,
			source_sale_price decimal(18,6) DEFAULT NULL,
			source_sale_from datetime DEFAULT NULL,
			source_sale_to datetime DEFAULT NULL,
			source_checksum char(40) NOT NULL DEFAULT '',
			target_regular_price decimal(18,6) DEFAULT NULL,
			target_sale_price decimal(18,6) DEFAULT NULL,
			target_sale_from datetime DEFAULT NULL,
			target_sale_to datetime DEFAULT NULL,
			clears_sale tinyint(1) NOT NULL DEFAULT 0,
			raw_price decimal(18,6) DEFAULT NULL,
			base_price decimal(18,6) DEFAULT NULL,
			effective_discount decimal(9,4) DEFAULT NULL,
			resolved_operation varchar(32) NOT NULL DEFAULT '',
			resolved_amount decimal(18,6) DEFAULT NULL,
			resolved_rounding_mode varchar(32) NOT NULL DEFAULT '',
			resolved_rounding_config text DEFAULT NULL,
			override_source varchar(20) NOT NULL DEFAULT 'campaign',
			campaign_rule text DEFAULT NULL,
			parent_override text DEFAULT NULL,
			variation_override text DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			exclusion_reason varchar(255) NOT NULL DEFAULT '',
			warnings text DEFAULT NULL,
			error_message text DEFAULT NULL,
			applied_at datetime DEFAULT NULL,
			post_apply_checksum char(40) NOT NULL DEFAULT '',
			claim_token varchar(32) NOT NULL DEFAULT '',
			claimed_at datetime DEFAULT NULL,
			edit_action varchar(10) NOT NULL DEFAULT '',
			edit_previous longtext DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY campaign_id (campaign_id),
			KEY campaign_status (campaign_id,status),
			KEY campaign_batch (campaign_id,batch_no,status),
			KEY product_id (product_id),
			KEY parent_id (parent_id)
		) {$charset};";

		$sql[] = "CREATE TABLE {$overrides} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
			product_id bigint(20) unsigned NOT NULL DEFAULT 0,
			parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
			level varchar(20) NOT NULL DEFAULT 'product',
			operation_type varchar(32) DEFAULT NULL,
			amount decimal(18,6) DEFAULT NULL,
			rounding_mode varchar(32) DEFAULT NULL,
			rounding_config text DEFAULT NULL,
			excluded tinyint(1) NOT NULL DEFAULT 0,
			sale_from datetime DEFAULT NULL,
			sale_to datetime DEFAULT NULL,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY campaign_product (campaign_id,product_id),
			KEY campaign_level (campaign_id,level),
			KEY parent_id (parent_id)
		) {$charset};";

		return $sql;
	}
}
