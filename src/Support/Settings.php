<?php
/**
 * Plugin settings.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Support;

use Saletide\Domain\CampaignConfig;
use Saletide\Domain\RoundingRule;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the single settings option.
 *
 * Stored with autoload=false. The option is small, but a price plugin has no
 * business adding weight to every front-end page load, and this plugin's whole
 * design goal is zero storefront impact.
 */
final class Settings {

	// Former plugin name, kept for existing installs (see Schema::VERSION_OPTION).
	public const OPTION = 'salepilot_settings';

	/**
	 * Runtime cache.
	 *
	 * @var array<string,mixed>|null
	 */
	private static $cache = null;

	/**
	 * Default values.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			// Pricing defaults.
			'default_target_field'         => CampaignConfig::FIELD_SALE,
			'default_base_field'           => CampaignConfig::FIELD_REGULAR,
			'default_existing_sale_policy' => CampaignConfig::EXISTING_REPLACE_FROM_REGULAR,
			'default_rounding_mode'        => RoundingRule::MODE_ENDING_99,
			'default_rounding_policy'      => RoundingRule::POLICY_NEAREST,
			'default_custom_ending'        => '0.99',
			'default_custom_increment'     => '0.05',

			// Safety guards.
			'max_discount_percent'         => '90',
			'max_increase_percent'         => '500',
			'min_final_price'              => '0.01',
			'disallow_sale_ge_regular'     => 'yes',
			'max_deviation_points'         => '',
			'deviation_action'             => 'warn',
			'conflict_policy'              => 'skip',

			// Execution.
			'batch_size'                   => 100,
			'schedule_mode'                => 'native_dates',

			// WPML.
			'wpml_mode'                    => 'original_only',

			// Retention and cleanup.
			'retention_days'               => 0,
			'delete_data_on_uninstall'     => 'no',

			// Logging.
			'logging_enabled'              => 'yes',
		);
	}

	/**
	 * All settings, merged over the defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
		}

		return self::$cache;
	}

	/**
	 * Read one setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback when the key is unknown.
	 * @return mixed
	 */
	public static function get( string $key, $default = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Persist a full settings array.
	 *
	 * @param array<string,mixed> $values Values to store.
	 */
	public static function update( array $values ): void {
		$merged = wp_parse_args( $values, self::all() );
		update_option( self::OPTION, $merged, false );
		self::$cache = $merged;
	}

	/**
	 * Drop the runtime cache.
	 */
	public static function flush(): void {
		self::$cache = null;
	}

	/**
	 * The guard subset, as handed to Validator and frozen into campaigns.
	 *
	 * @return array<string,mixed>
	 */
	public static function guards(): array {
		$all  = self::all();
		$keys = array(
			'max_discount_percent',
			'max_increase_percent',
			'min_final_price',
			'disallow_sale_ge_regular',
			'max_deviation_points',
			'deviation_action',
			'conflict_policy',
		);

		$guards = array();
		foreach ( $keys as $key ) {
			$guards[ $key ] = $all[ $key ] ?? null;
		}

		return $guards;
	}

	/**
	 * Items processed per background batch.
	 *
	 * Clamped: too small floods Action Scheduler with actions - each one a full
	 * claim query, a campaign row fetch and a counter UPDATE before the first
	 * item is even touched - too large risks a timeout mid-batch on slow
	 * hosting. Measured on a real multilingual store, one item write (WooCommerce
	 * CRUD save, plus WPML/WCML's own hooks) runs well under a second, so 100
	 * items comfortably clears in the tens of seconds, nowhere near Action
	 * Scheduler's own 300-second stuck-action watchdog.
	 */
	public static function batchSize(): int {
		$size = (int) self::get( 'batch_size', 100 );
		return max( 10, min( 200, $size ) );
	}

	/**
	 * Retention period in days; 0 means keep forever.
	 */
	public static function retentionDays(): int {
		return max( 0, (int) self::get( 'retention_days', 0 ) );
	}

	/**
	 * Should audit data be removed on uninstall?
	 */
	public static function deleteDataOnUninstall(): bool {
		return 'yes' === self::get( 'delete_data_on_uninstall', 'no' );
	}

	/**
	 * Is logging enabled?
	 */
	public static function loggingEnabled(): bool {
		return 'yes' === self::get( 'logging_enabled', 'yes' );
	}

	/**
	 * Retention choices for the settings screen.
	 *
	 * @return array<int,string>
	 */
	public static function retentionChoices(): array {
		return array(
			0   => __( 'Keep forever', 'saletide-for-woocommerce' ),
			90  => __( '90 days', 'saletide-for-woocommerce' ),
			180 => __( '180 days', 'saletide-for-woocommerce' ),
			365 => __( '365 days', 'saletide-for-woocommerce' ),
		);
	}
}
