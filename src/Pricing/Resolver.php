<?php
/**
 * Override inheritance resolution.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Pricing;

use Saletide\Domain\CampaignConfig;
use Saletide\Domain\Override;
use Saletide\Domain\ResolvedRule;

/**
 * Collapses campaign default + parent override + variation override into one rule.
 *
 * Precedence, with no exceptions:
 *
 *     variation override > parent product override > campaign default
 *
 * Each aspect (operation, rounding, sale window, exclusion) resolves
 * independently at that precedence. A variation override that only sets a
 * custom rounding rule therefore inherits the parent's percentage rather than
 * silently reverting to the campaign percentage.
 *
 * Exclusion follows the same precedence rather than being a special case:
 *
 *   - variation override says excluded  -> excluded
 *   - variation override gives an explicit operation -> included, even when the
 *     parent is excluded (the more specific instruction wins, as stated above)
 *   - otherwise parent exclusion applies
 *
 * No WordPress dependency, so inheritance is directly unit testable.
 */
final class Resolver {

	/**
	 * Resolve the effective rule for one price-bearing item.
	 *
	 * @param CampaignConfig $config    Campaign defaults.
	 * @param Override|null  $parent    Product-level override, if any.
	 * @param Override|null  $variation Variation-level override, if any.
	 */
	public function resolve( CampaignConfig $config, ?Override $parent = null, ?Override $variation = null ): ResolvedRule {
		$operation       = $config->operation();
		$operationSource = ResolvedRule::SOURCE_CAMPAIGN;

		$rounding       = $config->rounding();
		$roundingSource = ResolvedRule::SOURCE_CAMPAIGN;

		$saleFrom = $config->startAt();
		$saleTo   = $config->endAt();

		// Least specific first, so the more specific level simply overwrites.
		foreach ( array( ResolvedRule::SOURCE_PARENT => $parent, ResolvedRule::SOURCE_VARIATION => $variation ) as $source => $override ) {
			if ( ! $override instanceof Override ) {
				continue;
			}
			if ( null !== $override->operation() ) {
				$operation       = $override->operation();
				$operationSource = $source;
			}
			if ( null !== $override->rounding() ) {
				$rounding       = $override->rounding();
				$roundingSource = $source;
			}
			if ( null !== $override->saleFrom() ) {
				$saleFrom = $override->saleFrom();
			}
			if ( null !== $override->saleTo() ) {
				$saleTo = $override->saleTo();
			}
		}

		[ $excluded, $reason ] = $this->resolveExclusion( $parent, $variation );

		return new ResolvedRule(
			$operation,
			$rounding,
			$operationSource,
			$roundingSource,
			$excluded,
			$reason,
			$saleFrom,
			$saleTo
		);
	}

	/**
	 * Apply the precedence rule to the exclusion flag.
	 *
	 * @param Override|null $parent    Product-level override.
	 * @param Override|null $variation Variation-level override.
	 * @return array{0:bool,1:string}
	 */
	private function resolveExclusion( ?Override $parent, ?Override $variation ): array {
		if ( $variation instanceof Override ) {
			if ( $variation->isExcluded() ) {
				return array( true, __( 'Excluded by variation override', 'saletide-for-woocommerce' ) );
			}
			// An explicit operation at the variation level re-includes an item
			// that the parent override excluded.
			if ( null !== $variation->operation() ) {
				return array( false, '' );
			}
		}

		if ( $parent instanceof Override && $parent->isExcluded() ) {
			return array( true, __( 'Excluded by product override', 'saletide-for-woocommerce' ) );
		}

		return array( false, '' );
	}
}
