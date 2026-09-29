<?php
/**
 * Price guard rails.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Pricing;

use Saletide\Domain\CampaignConfig;
use Saletide\Domain\PriceOperation;
use Saletide\Domain\ResolvedRule;
use Saletide\Support\Decimal;

/**
 * Rejects or flags price results that would damage the catalogue.
 *
 * Runs against the calculated result rather than against user input, so it
 * catches problems that only appear after rounding - a .99 rule pushing a
 * discounted price back above the regular price, for instance.
 *
 * Guard keys (see Settings for defaults):
 *   max_discount_percent, max_increase_percent, min_final_price,
 *   disallow_sale_ge_regular, max_deviation_points, deviation_action
 */
final class Validator {

	/**
	 * Guard configuration.
	 *
	 * @var array<string,mixed>
	 */
	private $guards;

	/**
	 * @param array<string,mixed> $guards Guard configuration.
	 */
	public function __construct( array $guards = array() ) {
		$this->guards = $guards;
	}

	/**
	 * Read a guard, preferring the campaign's frozen copy over the live setting.
	 *
	 * A campaign built under a 90% cap must keep validating against 90% even if
	 * someone loosens the setting afterwards.
	 *
	 * @param CampaignConfig $config Campaign configuration.
	 * @param string         $key    Guard key.
	 * @param mixed          $fallback Default.
	 * @return mixed
	 */
	private function guard( CampaignConfig $config, string $key, $fallback = null ) {
		$fromCampaign = $config->guard( $key );
		if ( null !== $fromCampaign && '' !== $fromCampaign ) {
			return $fromCampaign;
		}
		return array_key_exists( $key, $this->guards ) ? $this->guards[ $key ] : $fallback;
	}

	/**
	 * Validate a sale-price result.
	 *
	 * @param CalculationResult $result  Calculated result.
	 * @param ItemPrices        $current Current prices.
	 * @param ResolvedRule      $rule    Effective rule.
	 * @param CampaignConfig    $config  Campaign configuration.
	 */
	public function validateSaleResult(
		CalculationResult $result,
		ItemPrices $current,
		ResolvedRule $rule,
		CampaignConfig $config
	): CalculationResult {
		$final   = $result->finalPrice();
		$regular = $current->regular();

		if ( ! $final instanceof Decimal ) {
			return $result->toError( __( 'No final price could be calculated.', 'saletide-for-woocommerce' ) );
		}

		$minPrice = $this->minFinalPrice( $config );

		if ( $final->isNegative() ) {
			return $result->toError( __( 'Calculated price is negative.', 'saletide-for-woocommerce' ) );
		}

		if ( $final->lt( $minPrice ) ) {
			return $result->toError(
				sprintf(
					/* translators: %s: minimum allowed price. */
					__( 'Calculated price %s is below the minimum allowed price.', 'saletide-for-woocommerce' ),
					$final->toString( 2 )
				)
			);
		}

		if ( $regular instanceof Decimal && $final->gte( $regular ) && $this->disallowSaleGeRegular( $config ) ) {
			return $result->toError(
				sprintf(
					/* translators: 1: sale price, 2: regular price. */
					__( 'Sale price %1$s is not below the regular price %2$s.', 'saletide-for-woocommerce' ),
					$final->toString( 2 ),
					$regular->toString( 2 )
				)
			);
		}

		if ( $regular instanceof Decimal && $final->gte( $regular ) ) {
			$result->addWarning( __( 'Sale price is not below the regular price.', 'saletide-for-woocommerce' ) );
		}

		$result = $this->checkDiscountCeiling( $result, $rule, $config );

		return $this->checkDeviation( $result, $rule, $config );
	}

	/**
	 * Validate a regular-price result.
	 *
	 * @param CalculationResult $result  Calculated result.
	 * @param ItemPrices        $current Current prices.
	 * @param ResolvedRule      $rule    Effective rule.
	 * @param CampaignConfig    $config  Campaign configuration.
	 */
	public function validateRegularResult(
		CalculationResult $result,
		ItemPrices $current,
		ResolvedRule $rule,
		CampaignConfig $config
	): CalculationResult {
		unset( $current );

		$final = $result->finalPrice();

		if ( ! $final instanceof Decimal ) {
			return $result->toError( __( 'No final price could be calculated.', 'saletide-for-woocommerce' ) );
		}

		if ( $final->isNegative() ) {
			return $result->toError( __( 'Calculated regular price is negative.', 'saletide-for-woocommerce' ) );
		}

		$minPrice = $this->minFinalPrice( $config );
		if ( $final->lt( $minPrice ) ) {
			return $result->toError(
				sprintf(
					/* translators: %s: calculated price. */
					__( 'Calculated regular price %s is below the minimum allowed price.', 'saletide-for-woocommerce' ),
					$final->toString( 2 )
				)
			);
		}

		return $this->checkIncreaseCeiling( $result, $rule, $config );
	}

	/**
	 * Enforce the maximum discount percentage.
	 *
	 * @param CalculationResult $result Result.
	 * @param ResolvedRule      $rule   Rule.
	 * @param CampaignConfig    $config Config.
	 */
	private function checkDiscountCeiling( CalculationResult $result, ResolvedRule $rule, CampaignConfig $config ): CalculationResult {
		unset( $rule );

		$max = Decimal::fromString( (string) $this->guard( $config, 'max_discount_percent', '' ) );
		if ( ! $max instanceof Decimal || ! $max->isPositive() ) {
			return $result;
		}

		$effective = $result->effectiveDiscount();
		if ( ! $effective instanceof Decimal ) {
			return $result;
		}

		if ( $effective->gt( $max ) ) {
			return $result->toError(
				sprintf(
					/* translators: 1: effective discount, 2: configured maximum. */
					__( 'Effective discount %1$s%% exceeds the maximum allowed %2$s%%.', 'saletide-for-woocommerce' ),
					$effective->toString( 2 ),
					$max->toString( 2 )
				)
			);
		}

		return $result;
	}

	/**
	 * Enforce the maximum price increase percentage.
	 *
	 * @param CalculationResult $result Result.
	 * @param ResolvedRule      $rule   Rule.
	 * @param CampaignConfig    $config Config.
	 */
	private function checkIncreaseCeiling( CalculationResult $result, ResolvedRule $rule, CampaignConfig $config ): CalculationResult {
		$max = Decimal::fromString( (string) $this->guard( $config, 'max_increase_percent', '' ) );
		if ( ! $max instanceof Decimal || ! $max->isPositive() ) {
			return $result;
		}

		$base  = $result->base();
		$final = $result->finalPrice();

		if ( ! $base instanceof Decimal || ! $final instanceof Decimal || ! $base->isPositive() ) {
			return $result;
		}
		if ( ! $rule->operation()->isIncrease() && $final->lte( $base ) ) {
			return $result;
		}

		$ratio = $final->sub( $base )->div( $base );
		if ( ! $ratio instanceof Decimal ) {
			return $result;
		}

		$increase = $ratio->mul( Decimal::fromInt( 100 ) );
		if ( $increase instanceof Decimal && $increase->gt( $max ) ) {
			return $result->toError(
				sprintf(
					/* translators: 1: increase percentage, 2: configured maximum. */
					__( 'Price increase %1$s%% exceeds the maximum allowed %2$s%%.', 'saletide-for-woocommerce' ),
					$increase->toString( 2 ),
					$max->toString( 2 )
				)
			);
		}

		return $result;
	}

	/**
	 * Flag or skip results whose effective discount drifted too far from the
	 * requested percentage after rounding.
	 *
	 * @param CalculationResult $result Result.
	 * @param ResolvedRule      $rule   Rule.
	 * @param CampaignConfig    $config Config.
	 */
	private function checkDeviation( CalculationResult $result, ResolvedRule $rule, CampaignConfig $config ): CalculationResult {
		$maxDeviation = Decimal::fromString( (string) $this->guard( $config, 'max_deviation_points', '' ) );
		if ( ! $maxDeviation instanceof Decimal || ! $maxDeviation->isPositive() ) {
			return $result;
		}

		$operation = $rule->operation();
		if ( PriceOperation::TYPE_PERCENT_DECREASE !== $operation->type() ) {
			return $result;
		}

		$deviation = EffectiveDiscount::deviation( $operation->amount(), $result->effectiveDiscount() );
		if ( ! $deviation instanceof Decimal || $deviation->lte( $maxDeviation ) ) {
			return $result;
		}

		$message = sprintf(
			/* translators: 1: deviation in points, 2: allowed deviation. */
			__( 'Effective discount differs from the requested discount by %1$s points (limit %2$s).', 'saletide-for-woocommerce' ),
			$deviation->toString( 2 ),
			$maxDeviation->toString( 2 )
		);

		if ( 'skip' === $this->guard( $config, 'deviation_action', 'warn' ) ) {
			return $result->toSkipped( $message );
		}

		return $result->addWarning( $message );
	}

	/**
	 * The configured minimum final price.
	 *
	 * @param CampaignConfig $config Config.
	 */
	private function minFinalPrice( CampaignConfig $config ): Decimal {
		$value = Decimal::fromString( (string) $this->guard( $config, 'min_final_price', '0.01' ) );
		return $value instanceof Decimal ? $value : Decimal::fromString( '0.01' );
	}

	/**
	 * Should a sale price at or above the regular price be a hard error?
	 *
	 * @param CampaignConfig $config Config.
	 */
	private function disallowSaleGeRegular( CampaignConfig $config ): bool {
		$value = $this->guard( $config, 'disallow_sale_ge_regular', 'yes' );
		return in_array( $value, array( 'yes', '1', 1, true ), true );
	}

	/**
	 * Validate an override before it is stored.
	 *
	 * Runs server-side on every override write. The browser is never trusted to
	 * have validated anything.
	 *
	 * @param PriceOperation $operation Proposed operation.
	 * @return string[] Error messages; empty when valid.
	 */
	public function validateOverrideOperation( PriceOperation $operation ): array {
		$errors = array();

		if ( ! $operation->isValid() ) {
			$errors[] = __( 'Enter a valid, non-negative amount for the override.', 'saletide-for-woocommerce' );
			return $errors;
		}

		$amount = $operation->amount();
		if ( ! $amount instanceof Decimal ) {
			return $errors;
		}

		if ( $operation->isPercentage() && $amount->gt( Decimal::fromInt( 100 ) ) && ! $operation->isIncrease() ) {
			$errors[] = __( 'A discount cannot exceed 100%.', 'saletide-for-woocommerce' );
		}

		$maxDiscount = Decimal::fromString( (string) ( $this->guards['max_discount_percent'] ?? '' ) );
		if (
			PriceOperation::TYPE_PERCENT_DECREASE === $operation->type()
			&& $maxDiscount instanceof Decimal
			&& $maxDiscount->isPositive()
			&& $amount->gt( $maxDiscount )
		) {
			$errors[] = sprintf(
				/* translators: %s: configured maximum discount. */
				__( 'Discount exceeds the configured maximum of %s%%.', 'saletide-for-woocommerce' ),
				$maxDiscount->toString( 2 )
			);
		}

		$maxIncrease = Decimal::fromString( (string) ( $this->guards['max_increase_percent'] ?? '' ) );
		if (
			PriceOperation::TYPE_PERCENT_INCREASE === $operation->type()
			&& $maxIncrease instanceof Decimal
			&& $maxIncrease->isPositive()
			&& $amount->gt( $maxIncrease )
		) {
			$errors[] = sprintf(
				/* translators: %s: configured maximum increase. */
				__( 'Increase exceeds the configured maximum of %s%%.', 'saletide-for-woocommerce' ),
				$maxIncrease->toString( 2 )
			);
		}

		if ( PriceOperation::TYPE_SET_EXACT === $operation->type() && ! $amount->isPositive() ) {
			$errors[] = __( 'An exact price must be greater than zero.', 'saletide-for-woocommerce' );
		}

		return $errors;
	}
}
