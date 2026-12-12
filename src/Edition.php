<?php
/**
 * Free / Pro edition boundaries.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide;

use Saletide\Domain\CampaignConfig;
use Saletide\Domain\PriceOperation;
use Saletide\Domain\RoundingRule;
use Saletide\Pricing\RoundingService;

defined( 'ABSPATH' ) || exit;

/**
 * What a new campaign may be built from in this edition.
 *
 * Both editions ship from this one source tree. bin/build.sh removes every
 * block fenced with "@pro:start" / "@pro:end" from the free build (and every
 * "@free:start" / "@free:end" block from the Pro build), so the Pro options
 * listed here - and the screens and request handlers that offer them - are not
 * present in the free plugin at all, rather than present and switched off.
 *
 * Only the input side is limited. The domain and pricing layers still read and
 * execute every operation, rounding mode, policy and filter, so a campaign
 * created with Pro keeps meaning exactly the same thing after a downgrade
 * instead of being silently reinterpreted.
 */
final class Edition {

	/**
	 * Where the free edition points people who want Pro.
	 */
	public const UPGRADE_URL = 'https://eveningdesk.cloud/saletide/';

	/**
	 * Free 14-day Pro trial (Freemius checkout, no card needed to start).
	 */
	public const TRIAL_URL = 'https://checkout.freemius.com/plugin/40120/plan/69107/?trial=free';

	/**
	 * Where a happy user can leave a review.
	 */
	public const REVIEW_URL = 'https://wordpress.org/support/plugin/saletide-for-woocommerce/reviews/#new-post';

	/**
	 * Pro page with campaign tags, so it is visible which screen the click came
	 * from. The tags are in the link only; nothing is sent until it is clicked.
	 *
	 * @param string $placement Where the link is shown.
	 */
	public static function upgradeUrl( string $placement = 'plugin' ): string {
		return add_query_arg(
			array(
				'utm_source'   => 'wp-plugin',
				'utm_medium'   => 'free-edition',
				'utm_campaign' => 'upgrade',
				'utm_content'  => sanitize_key( $placement ),
			),
			self::UPGRADE_URL
		);
	}

	/**
	 * Link to start the free Pro trial.
	 */
	public static function trialUrl(): string {
		return self::TRIAL_URL;
	}

	/**
	 * Is this the Pro build?
	 */
	public static function isPro(): bool {
		return defined( 'SALETIDE_PRO' ) && SALETIDE_PRO;
	}

	/**
	 * Operations a new campaign may use.
	 *
	 * @return string[]
	 */
	public static function operationTypes(): array {
		return array(
			PriceOperation::TYPE_PERCENT_DECREASE,
			PriceOperation::TYPE_FIXED_DECREASE,
		);
	}

	/**
	 * Rounding modes a new campaign may use.
	 *
	 * @return string[]
	 */
	public static function roundingModes(): array {
		return array(
			RoundingRule::MODE_NONE,
			RoundingRule::MODE_WHOLE,
			RoundingRule::MODE_ENDING_99,
		);
	}

	/**
	 * Rounding directions a new campaign may use.
	 *
	 * @return string[]
	 */
	public static function roundingPolicies(): array {
		return array(
			RoundingRule::POLICY_NEAREST,
		);
	}

	/**
	 * Policies for products already on sale that a new campaign may use.
	 *
	 * @return string[]
	 */
	public static function existingSalePolicies(): array {
		return array(
			CampaignConfig::EXISTING_REPLACE_FROM_REGULAR,
			CampaignConfig::EXISTING_SKIP,
		);
	}

	/**
	 * Filter keys a new campaign may target by.
	 *
	 * @return string[]
	 */
	public static function filterKeys(): array {
		return array(
			'scope',
			'product_ids',
			'category_ids',
			'include_children',
			'category_match',
			'tag_ids',
			'product_types',
		);
	}

	/**
	 * @return array<string,string>
	 */
	public static function operationLabels(): array {
		return self::only( PriceOperation::labels(), self::operationTypes() );
	}

	/**
	 * @return array<string,string>
	 */
	public static function roundingModeLabels(): array {
		return self::only( RoundingService::modeLabels(), self::roundingModes() );
	}

	/**
	 * @return array<string,string>
	 */
	public static function roundingPolicyLabels(): array {
		return self::only( RoundingService::policyLabels(), self::roundingPolicies() );
	}

	/**
	 * @return array<string,string>
	 */
	public static function existingSalePolicyLabels(): array {
		return self::only( CampaignConfig::existingSalePolicyLabels(), self::existingSalePolicies() );
	}

	/**
	 * Keep the labels whose key is allowed, in their original order.
	 *
	 * @param array<string,string> $labels  Labels keyed by value.
	 * @param string[]             $allowed Allowed values.
	 * @return array<string,string>
	 */
	private static function only( array $labels, array $allowed ): array {
		return array_intersect_key( $labels, array_flip( $allowed ) );
	}
}
