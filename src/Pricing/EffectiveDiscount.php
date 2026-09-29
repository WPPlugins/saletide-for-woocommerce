<?php
/**
 * Effective discount calculation.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Pricing;

use Saletide\Support\Decimal;

/**
 * The discount a customer actually gets, after rounding moved the price.
 *
 * A nominal -20% campaign with .99 rounding does not produce -20% on any given
 * product: 100.00 becomes 79.99 (20.01%) and 37.60 becomes 37.99 on a base of
 * 47.00 (19.17%). The preview shows requested and effective side by side so
 * nobody has to discover that on the storefront.
 */
final class EffectiveDiscount {

	/**
	 * effective = (regular - sale) / regular * 100
	 *
	 * @param Decimal|null $regular Regular price.
	 * @param Decimal|null $sale    Final sale price.
	 * @return Decimal|null Null when it cannot be computed.
	 */
	public static function calculate( ?Decimal $regular, ?Decimal $sale ): ?Decimal {
		if ( ! $regular instanceof Decimal || ! $sale instanceof Decimal ) {
			return null;
		}
		if ( ! $regular->isPositive() ) {
			return null;
		}

		$difference = $regular->sub( $sale );
		$ratio      = $difference->div( $regular );

		if ( ! $ratio instanceof Decimal ) {
			return null;
		}

		$percent = $ratio->mul( Decimal::fromInt( 100 ) );

		return $percent instanceof Decimal ? $percent->quantize( 2 ) : null;
	}

	/**
	 * How far the effective discount drifted from what was requested.
	 *
	 * @param Decimal|null $requested Requested percentage.
	 * @param Decimal|null $effective Effective percentage.
	 * @return Decimal|null Absolute difference in percentage points.
	 */
	public static function deviation( ?Decimal $requested, ?Decimal $effective ): ?Decimal {
		if ( ! $requested instanceof Decimal || ! $effective instanceof Decimal ) {
			return null;
		}

		return $requested->sub( $effective )->abs();
	}
}
