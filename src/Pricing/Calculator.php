<?php
/**
 * Price calculation.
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
 * Turns a resolved rule plus a current price state into a target price.
 *
 * The single source of truth for what a campaign will write. Preview calls it,
 * campaign build calls it, and nothing else computes a price. That is what makes
 * "preview shows exactly what will be applied" structurally true rather than a
 * promise two code paths have to keep independently.
 *
 * No WordPress dependency: currency precision is injected.
 */
final class Calculator {

	/**
	 * @var RoundingService
	 */
	private $rounding;

	/**
	 * @var Validator
	 */
	private $validator;

	/**
	 * @var int
	 */
	private $decimals;

	/**
	 * @param RoundingService $rounding  Rounding engine.
	 * @param Validator       $validator Guard-rail validator.
	 * @param int             $decimals  Currency decimals.
	 */
	public function __construct( RoundingService $rounding, Validator $validator, int $decimals = 2 ) {
		$this->rounding  = $rounding;
		$this->validator = $validator;
		$this->decimals  = $decimals;
	}

	/**
	 * Calculate the target price for one item.
	 *
	 * @param ItemPrices     $current Current price state.
	 * @param ResolvedRule   $rule    Effective rule for this item.
	 * @param CampaignConfig $config  Campaign configuration.
	 */
	public function calculate( ItemPrices $current, ResolvedRule $rule, CampaignConfig $config ): CalculationResult {
		if ( $rule->isExcluded() ) {
			return CalculationResult::excluded(
				$rule->exclusionReason() ?: __( 'Excluded from campaign', 'saletide-for-woocommerce' )
			);
		}

		$operation = $rule->operation();

		if ( ! $operation->isValid() ) {
			return CalculationResult::error( __( 'The pricing rule is incomplete or invalid.', 'saletide-for-woocommerce' ) );
		}

		if ( $operation->clearsSale() ) {
			return $this->calculateClearSale( $current );
		}

		// A regular price is required even when basing on the sale price: it is
		// what every discount is measured against and what rollback restores.
		if ( ! $current->hasRegular() ) {
			return CalculationResult::skipped( __( 'Product has no regular price.', 'saletide-for-woocommerce' ) );
		}

		return $config->targetsSalePrice()
			? $this->calculateSalePrice( $current, $rule, $config )
			: $this->calculateRegularPrice( $current, $rule, $config );
	}

	/**
	 * Handle the "remove the sale price" operation.
	 *
	 * @param ItemPrices $current Current prices.
	 */
	private function calculateClearSale( ItemPrices $current ): CalculationResult {
		if ( ! $current->hasSale() ) {
			return CalculationResult::skipped( __( 'Product has no sale price to clear.', 'saletide-for-woocommerce' ) );
		}

		return CalculationResult::ok(
			$current->regular(),
			null,
			null,
			$current->regular(),
			null,
			true
		);
	}

	/**
	 * Campaign targets the sale price.
	 *
	 * @param ItemPrices     $current Current prices.
	 * @param ResolvedRule   $rule    Effective rule.
	 * @param CampaignConfig $config  Campaign configuration.
	 */
	private function calculateSalePrice( ItemPrices $current, ResolvedRule $rule, CampaignConfig $config ): CalculationResult {
		$policy    = $config->existingSalePolicy();
		$operation = $rule->operation();
		$hasSale   = $current->hasSale();

		if ( $hasSale && CampaignConfig::EXISTING_SKIP === $policy ) {
			return CalculationResult::skipped( __( 'Product is already on sale (skipped by policy).', 'saletide-for-woocommerce' ) );
		}

		$warnings = array();
		$base     = $this->selectBase( $current, $config, $hasSale, $warnings );

		if ( ! $base instanceof Decimal || ! $base->isPositive() ) {
			return CalculationResult::skipped( __( 'No usable base price for this item.', 'saletide-for-woocommerce' ) );
		}

		$raw = $this->applyOperation( $base, $operation );
		if ( ! $raw instanceof Decimal ) {
			return CalculationResult::error( __( 'Price calculation overflowed the supported range.', 'saletide-for-woocommerce' ), $base );
		}

		// An explicitly typed exact price is taken literally. Snapping "59.99"
		// to the nearest 0.50 would silently contradict what the admin typed.
		$final = PriceOperation::TYPE_SET_EXACT === $operation->type()
			? $raw->quantize( $this->decimals )
			: $this->rounding->round( $raw, $rule->rounding() );

		$final = $this->applyKeepPolicy( $final, $current, $policy, $hasSale, $warnings );

		$regular  = $current->regular();
		$discount = EffectiveDiscount::calculate( $regular, $final );

		$result = CalculationResult::ok( $base, $raw, $final, $regular, $final );
		foreach ( $warnings as $warning ) {
			$result->addWarning( $warning );
		}
		$result->withEffectiveDiscount( $discount );

		if ( $hasSale ) {
			$result->addWarning( __( 'Existing sale price will be replaced.', 'saletide-for-woocommerce' ) );
		}

		return $this->validator->validateSaleResult( $result, $current, $rule, $config );
	}

	/**
	 * Campaign targets the regular price.
	 *
	 * @param ItemPrices     $current Current prices.
	 * @param ResolvedRule   $rule    Effective rule.
	 * @param CampaignConfig $config  Campaign configuration.
	 */
	private function calculateRegularPrice( ItemPrices $current, ResolvedRule $rule, CampaignConfig $config ): CalculationResult {
		$operation = $rule->operation();
		$base      = $current->regular();

		if ( ! $base instanceof Decimal || ! $base->isPositive() ) {
			return CalculationResult::skipped( __( 'Product has no regular price.', 'saletide-for-woocommerce' ) );
		}

		$raw = $this->applyOperation( $base, $operation );
		if ( ! $raw instanceof Decimal ) {
			return CalculationResult::error( __( 'Price calculation overflowed the supported range.', 'saletide-for-woocommerce' ), $base );
		}

		$final = PriceOperation::TYPE_SET_EXACT === $operation->type()
			? $raw->quantize( $this->decimals )
			: $this->rounding->round( $raw, $rule->rounding() );

		// The existing sale price is left exactly as it is, but raising the
		// regular price above it is worth flagging: the item stays on sale at a
		// deeper discount than anyone asked for.
		$result = CalculationResult::ok( $base, $raw, $final, $final, $current->sale() );

		if ( $current->hasSale() ) {
			$result->addWarning( __( 'Item keeps its existing sale price; the discount depth changes.', 'saletide-for-woocommerce' ) );

			$sale = $current->sale();
			if ( $sale instanceof Decimal && $sale->gte( $final ) ) {
				$result->addWarning( __( 'Existing sale price is now at or above the new regular price.', 'saletide-for-woocommerce' ) );
			}
		}

		return $this->validator->validateRegularResult( $result, $current, $rule, $config );
	}

	/**
	 * Decide which price the calculation starts from.
	 *
	 * @param ItemPrices     $current  Current prices.
	 * @param CampaignConfig $config   Campaign configuration.
	 * @param bool           $hasSale  Whether a sale price exists.
	 * @param string[]       $warnings Collected warnings, by reference.
	 */
	private function selectBase( ItemPrices $current, CampaignConfig $config, bool $hasSale, array &$warnings ): ?Decimal {
		$policy = $config->existingSalePolicy();

		$wantsSaleBase = CampaignConfig::EXISTING_BASE_ON_SALE === $policy
			|| CampaignConfig::FIELD_SALE === $config->baseField();

		if ( $wantsSaleBase ) {
			if ( $hasSale ) {
				$warnings[] = __( 'Calculated from the current sale price - repeated campaigns compound.', 'saletide-for-woocommerce' );
				return $current->sale();
			}
			// No sale price to compound from; fall back rather than skip, and say so.
			$warnings[] = __( 'No existing sale price; calculated from the regular price instead.', 'saletide-for-woocommerce' );
		}

		return $current->regular();
	}

	/**
	 * Apply keep-lower / keep-higher against the existing sale price.
	 *
	 * @param Decimal    $calculated Newly calculated price.
	 * @param ItemPrices $current    Current prices.
	 * @param string     $policy     Existing-sale policy.
	 * @param bool       $hasSale    Whether a sale price exists.
	 * @param string[]   $warnings   Collected warnings, by reference.
	 */
	private function applyKeepPolicy( Decimal $calculated, ItemPrices $current, string $policy, bool $hasSale, array &$warnings ): Decimal {
		if ( ! $hasSale ) {
			return $calculated;
		}

		$existing = $current->sale();
		if ( ! $existing instanceof Decimal ) {
			return $calculated;
		}

		if ( CampaignConfig::EXISTING_KEEP_LOWER === $policy && $existing->lt( $calculated ) ) {
			$warnings[] = __( 'Existing sale price kept: it is lower than the calculated price.', 'saletide-for-woocommerce' );
			return $existing;
		}

		if ( CampaignConfig::EXISTING_KEEP_HIGHER === $policy && $existing->gt( $calculated ) ) {
			$warnings[] = __( 'Existing sale price kept: it is higher than the calculated price.', 'saletide-for-woocommerce' );
			return $existing;
		}

		return $calculated;
	}

	/**
	 * Apply the arithmetic for one operation.
	 *
	 * @param Decimal        $base      Base price.
	 * @param PriceOperation $operation Operation.
	 * @return Decimal|null Null when the maths overflows the safe range.
	 */
	private function applyOperation( Decimal $base, PriceOperation $operation ): ?Decimal {
		$amount = $operation->amount();

		if ( ! $amount instanceof Decimal ) {
			return null;
		}

		switch ( $operation->type() ) {
			case PriceOperation::TYPE_PERCENT_DECREASE:
				$factor = Decimal::fromInt( 1 )->sub( $this->asFraction( $amount ) );
				return $base->mul( $factor );

			case PriceOperation::TYPE_PERCENT_INCREASE:
				$factor = Decimal::fromInt( 1 )->add( $this->asFraction( $amount ) );
				return $base->mul( $factor );

			case PriceOperation::TYPE_FIXED_DECREASE:
				return $base->sub( $amount );

			case PriceOperation::TYPE_FIXED_INCREASE:
				return $base->add( $amount );

			case PriceOperation::TYPE_SET_EXACT:
				return $amount;

			default:
				return null;
		}
	}

	/**
	 * Convert a percentage into a multiplier fraction (20 -> 0.20).
	 *
	 * @param Decimal $percent Percentage.
	 */
	private function asFraction( Decimal $percent ): Decimal {
		$fraction = $percent->div( Decimal::fromInt( 100 ) );
		return $fraction instanceof Decimal ? $fraction : Decimal::zero();
	}
}
