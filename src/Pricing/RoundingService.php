<?php
/**
 * Psychological price rounding.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Pricing;

use Saletide\Domain\RoundingRule;
use Saletide\Support\Decimal;

/**
 * Applies a RoundingRule to a calculated price.
 *
 * Rounding runs after the percentage/fixed calculation and before persistence.
 * No WordPress dependency: currency precision is passed in.
 *
 * Ending semantics
 * ----------------
 * For an ending E (0 <= E < 1) the candidate prices are k + E for integer k,
 * one candidate per whole unit of currency. Given value V:
 *
 *   down    -> largest candidate <= V
 *   up      -> smallest candidate >= V
 *   nearest -> whichever of those two is closer; an exact tie rounds up
 *
 * Worked examples with E = 0.99:
 *
 *   37.60 nearest -> candidates 36.99 (0.61 away) and 37.99 (0.39 away) -> 37.99
 *   37.60 down    -> 36.99
 *   37.60 up      -> 37.99
 *   80.00 nearest -> candidates 79.99 (0.01 away) and 80.99 (0.99 away) -> 79.99
 *
 * Positivity guard: candidates at or below zero are never returned. 0.30 with
 * E = 0.99 would mathematically snap to -0.01; we return 0.99 instead. Callers
 * still validate the result against the regular price, so a low-value item that
 * cannot be rounded sanely surfaces as a preview warning rather than a bad price.
 */
final class RoundingService {

	/**
	 * Currency decimal places.
	 *
	 * @var int
	 */
	private $decimals;

	/**
	 * @param int $decimals Currency decimals, e.g. 2 for EUR.
	 */
	public function __construct( int $decimals = 2 ) {
		$this->decimals = max( 0, min( Decimal::SCALE, $decimals ) );
	}

	/**
	 * Apply a rounding rule.
	 *
	 * @param Decimal      $value Raw calculated price.
	 * @param RoundingRule $rule  Rule to apply.
	 * @return Decimal Rounded price, quantised to currency precision.
	 */
	public function round( Decimal $value, RoundingRule $rule ): Decimal {
		if ( ! $rule->isValid() ) {
			// A malformed rule must not invent a price. Fall back to plain
			// currency precision; Validator surfaces the misconfiguration.
			return $value->quantize( $this->decimals );
		}

		switch ( $rule->mode() ) {
			case RoundingRule::MODE_NONE:
				$result = $value->quantize( $this->decimals );
				break;

			case RoundingRule::MODE_WHOLE:
				$result = $value->roundTo( 0, 'half_up' );
				break;

			case RoundingRule::MODE_WHOLE_UP:
				$result = $value->roundTo( 0, 'up' );
				break;

			case RoundingRule::MODE_WHOLE_DOWN:
				$result = $value->roundTo( 0, 'down' );
				break;

			case RoundingRule::MODE_NEAREST_050:
			case RoundingRule::MODE_NEAREST_010:
			case RoundingRule::MODE_NEAREST_005:
			case RoundingRule::MODE_CUSTOM_INCREMENT:
				$result = $this->roundToIncrement( $value, $rule );
				break;

			case RoundingRule::MODE_ENDING_99:
			case RoundingRule::MODE_ENDING_95:
			case RoundingRule::MODE_ENDING_90:
			case RoundingRule::MODE_ENDING_49:
			case RoundingRule::MODE_CUSTOM_ENDING:
				$result = $this->roundToEnding( $value, $rule );
				break;

			default:
				$result = $value->quantize( $this->decimals );
				break;
		}

		return $result->quantize( $this->decimals );
	}

	/**
	 * Snap to the nearest multiple of the rule's increment.
	 *
	 * @param Decimal      $value Raw price.
	 * @param RoundingRule $rule  Rule.
	 */
	private function roundToIncrement( Decimal $value, RoundingRule $rule ): Decimal {
		$increment = $rule->increment();

		if ( ! $increment instanceof Decimal || ! $increment->isPositive() ) {
			return $value->quantize( $this->decimals );
		}

		$mode = self::policyToStepMode( $rule->policy() );

		$result = $value->roundToStep( $increment, $mode );
		if ( ! $result instanceof Decimal ) {
			return $value->quantize( $this->decimals );
		}

		// Snapping down can land on zero (0.03 down to nearest 0.05). A zero
		// price is never a useful sale price, so lift to the first positive step.
		if ( $value->isPositive() && ! $result->isPositive() ) {
			$result = $increment;
		}

		return $result;
	}

	/**
	 * Snap to a price ending such as .99.
	 *
	 * @param Decimal      $value Raw price.
	 * @param RoundingRule $rule  Rule.
	 */
	private function roundToEnding( Decimal $value, RoundingRule $rule ): Decimal {
		$ending = $rule->ending();

		if ( ! $ending instanceof Decimal ) {
			return $value->quantize( $this->decimals );
		}

		$one = Decimal::fromInt( 1 );

		// The candidate at or below the value: floor(value - ending) + ending.
		$lower = $value->sub( $ending )->roundTo( 0, 'down' )->add( $ending );
		$upper = $lower->add( $one );

		// Guard against a candidate that already equals the value: floor() of an
		// exact integer difference leaves lower === value, which is correct, and
		// upper is then one whole unit above. Nothing to fix.

		switch ( $rule->policy() ) {
			case RoundingRule::POLICY_DOWN:
				$result = $lower;
				break;

			case RoundingRule::POLICY_UP:
				$result = $value->lte( $lower ) ? $lower : $upper;
				break;

			case RoundingRule::POLICY_NEAREST:
			default:
				$distanceDown = $value->sub( $lower )->abs();
				$distanceUp   = $upper->sub( $value )->abs();
				// Ties round up: 37.00 with ending .50 gives 37.50, not 36.50.
				$result = $distanceDown->lt( $distanceUp ) ? $lower : $upper;
				break;
		}

		// Positivity guard. Never hand back a zero or negative candidate for a
		// positive input; climb to the lowest positive candidate instead.
		if ( $value->isPositive() && ! $result->isPositive() ) {
			$result = $ending->isPositive() ? $ending : $one;
		}

		return $result;
	}

	/**
	 * Map a rule policy onto a Decimal step-rounding mode.
	 *
	 * @param string $policy Rule policy.
	 */
	private static function policyToStepMode( string $policy ): string {
		switch ( $policy ) {
			case RoundingRule::POLICY_UP:
				return 'up';
			case RoundingRule::POLICY_DOWN:
				return 'down';
			default:
				return 'half_up';
		}
	}

	/**
	 * Human-readable labels for every mode, for the admin UI.
	 *
	 * @return array<string,string>
	 */
	public static function modeLabels(): array {
		return array(
			RoundingRule::MODE_NONE             => __( 'No rounding (currency precision)', 'saletide-for-woocommerce' ),
			RoundingRule::MODE_WHOLE            => __( 'Nearest whole number (.00)', 'saletide-for-woocommerce' ),
			RoundingRule::MODE_WHOLE_UP         => __( 'Round up to whole number', 'saletide-for-woocommerce' ),
			RoundingRule::MODE_WHOLE_DOWN       => __( 'Round down to whole number', 'saletide-for-woocommerce' ),
			RoundingRule::MODE_NEAREST_050      => __( 'Nearest 0.50', 'saletide-for-woocommerce' ),
			RoundingRule::MODE_NEAREST_010      => __( 'Nearest 0.10', 'saletide-for-woocommerce' ),
			RoundingRule::MODE_NEAREST_005      => __( 'Nearest 0.05', 'saletide-for-woocommerce' ),
			RoundingRule::MODE_ENDING_99        => __( 'Price ending .99', 'saletide-for-woocommerce' ),
			RoundingRule::MODE_ENDING_95        => __( 'Price ending .95', 'saletide-for-woocommerce' ),
			RoundingRule::MODE_ENDING_90        => __( 'Price ending .90', 'saletide-for-woocommerce' ),
			RoundingRule::MODE_ENDING_49        => __( 'Price ending .49', 'saletide-for-woocommerce' ),
			RoundingRule::MODE_CUSTOM_ENDING    => __( 'Custom price ending', 'saletide-for-woocommerce' ),
			RoundingRule::MODE_CUSTOM_INCREMENT => __( 'Custom increment', 'saletide-for-woocommerce' ),
		);
	}

	/**
	 * Human-readable labels for every policy.
	 *
	 * @return array<string,string>
	 */
	public static function policyLabels(): array {
		return array(
			RoundingRule::POLICY_NEAREST => __( 'Nearest', 'saletide-for-woocommerce' ),
			RoundingRule::POLICY_UP      => __( 'Always round up', 'saletide-for-woocommerce' ),
			RoundingRule::POLICY_DOWN    => __( 'Always round down', 'saletide-for-woocommerce' ),
		);
	}
}
