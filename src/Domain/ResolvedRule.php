<?php
/**
 * The instruction that actually applies to one item.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Domain;

/**
 * Result of collapsing campaign default + parent override + variation override
 * into a single deterministic instruction.
 *
 * Frozen into the campaign item snapshot at build time. Background execution
 * reads the resolved values and never re-runs inheritance, so a later edit to an
 * override cannot change what a running campaign writes.
 */
final class ResolvedRule {

	public const SOURCE_CAMPAIGN  = 'campaign';
	public const SOURCE_PARENT    = 'parent';
	public const SOURCE_VARIATION = 'variation';

	/**
	 * @var PriceOperation
	 */
	private $operation;

	/**
	 * @var RoundingRule
	 */
	private $rounding;

	/**
	 * @var string
	 */
	private $source;

	/**
	 * @var string
	 */
	private $operationSource;

	/**
	 * @var string
	 */
	private $roundingSource;

	/**
	 * @var bool
	 */
	private $excluded;

	/**
	 * @var string
	 */
	private $exclusionReason;

	/**
	 * @var string|null
	 */
	private $saleFrom;

	/**
	 * @var string|null
	 */
	private $saleTo;

	/**
	 * @param PriceOperation $operation       Effective operation.
	 * @param RoundingRule   $rounding        Effective rounding.
	 * @param string         $operationSource Where the operation came from.
	 * @param string         $roundingSource  Where the rounding came from.
	 * @param bool           $excluded        Whether the item is excluded.
	 * @param string         $exclusionReason Why, when excluded.
	 * @param string|null    $saleFrom        Effective sale start (UTC).
	 * @param string|null    $saleTo          Effective sale end (UTC).
	 */
	public function __construct(
		PriceOperation $operation,
		RoundingRule $rounding,
		string $operationSource = self::SOURCE_CAMPAIGN,
		string $roundingSource = self::SOURCE_CAMPAIGN,
		bool $excluded = false,
		string $exclusionReason = '',
		?string $saleFrom = null,
		?string $saleTo = null
	) {
		$this->operation       = $operation;
		$this->rounding        = $rounding;
		$this->operationSource = $operationSource;
		$this->roundingSource  = $roundingSource;
		$this->excluded        = $excluded;
		$this->exclusionReason = $exclusionReason;
		$this->saleFrom        = $saleFrom;
		$this->saleTo          = $saleTo;
		$this->source          = self::mostSpecific( $operationSource, $roundingSource );
	}

	/**
	 * Pick the more specific of two sources.
	 *
	 * @param string ...$sources Source constants.
	 */
	public static function mostSpecific( string ...$sources ): string {
		$rank = array(
			self::SOURCE_CAMPAIGN  => 0,
			self::SOURCE_PARENT    => 1,
			self::SOURCE_VARIATION => 2,
		);

		$best = self::SOURCE_CAMPAIGN;
		foreach ( $sources as $source ) {
			if ( ( $rank[ $source ] ?? 0 ) > ( $rank[ $best ] ?? 0 ) ) {
				$best = $source;
			}
		}

		return $best;
	}

	public function operation(): PriceOperation {
		return $this->operation;
	}

	public function rounding(): RoundingRule {
		return $this->rounding;
	}

	/**
	 * The most specific level that contributed anything to this rule.
	 */
	public function source(): string {
		return $this->source;
	}

	public function operationSource(): string {
		return $this->operationSource;
	}

	public function roundingSource(): string {
		return $this->roundingSource;
	}

	public function isExcluded(): bool {
		return $this->excluded;
	}

	public function exclusionReason(): string {
		return $this->exclusionReason;
	}

	public function saleFrom(): ?string {
		return $this->saleFrom;
	}

	public function saleTo(): ?string {
		return $this->saleTo;
	}

	public function isInherited(): bool {
		return self::SOURCE_CAMPAIGN === $this->source;
	}

	/**
	 * Labels for the "rule from" column.
	 *
	 * @return array<string,string>
	 */
	public static function sourceLabels(): array {
		return array(
			self::SOURCE_CAMPAIGN  => __( 'Campaign default', 'saletide-for-woocommerce' ),
			self::SOURCE_PARENT    => __( 'Product override', 'saletide-for-woocommerce' ),
			self::SOURCE_VARIATION => __( 'Variation override', 'saletide-for-woocommerce' ),
		);
	}
}
