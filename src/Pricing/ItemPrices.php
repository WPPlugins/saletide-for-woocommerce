<?php
/**
 * Current price state of one item.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Pricing;

use Saletide\Support\Decimal;

/**
 * Immutable snapshot of the prices a product or variation carries right now.
 *
 * Also the unit of staleness detection: checksum() is stored with the campaign
 * item at build time and re-derived at write time, so any edit made by another
 * plugin, another admin, or a manual product save between preview and apply is
 * detected instead of silently overwritten.
 */
final class ItemPrices {

	/**
	 * @var Decimal|null
	 */
	private $regular;

	/**
	 * @var Decimal|null
	 */
	private $sale;

	/**
	 * @var string|null
	 */
	private $saleFrom;

	/**
	 * @var string|null
	 */
	private $saleTo;

	/**
	 * @param Decimal|null $regular  Regular price.
	 * @param Decimal|null $sale     Sale price.
	 * @param string|null  $saleFrom Sale start, UTC 'Y-m-d H:i:s'.
	 * @param string|null  $saleTo   Sale end, UTC 'Y-m-d H:i:s'.
	 */
	public function __construct( ?Decimal $regular, ?Decimal $sale = null, ?string $saleFrom = null, ?string $saleTo = null ) {
		$this->regular  = $regular;
		$this->sale     = $sale;
		$this->saleFrom = $saleFrom ?: null;
		$this->saleTo   = $saleTo ?: null;
	}

	public function regular(): ?Decimal {
		return $this->regular;
	}

	public function sale(): ?Decimal {
		return $this->sale;
	}

	public function saleFrom(): ?string {
		return $this->saleFrom;
	}

	public function saleTo(): ?string {
		return $this->saleTo;
	}

	public function hasRegular(): bool {
		return $this->regular instanceof Decimal && $this->regular->isPositive();
	}

	/**
	 * Does the item carry a sale price at all?
	 *
	 * Deliberately independent of the sale window: a scheduled future sale still
	 * counts as "already has a sale price" for policy purposes, because applying
	 * a campaign to it would destroy that scheduled price.
	 */
	public function hasSale(): bool {
		return $this->sale instanceof Decimal && $this->sale->isPositive();
	}

	/**
	 * Stable fingerprint of the full price state.
	 *
	 * @return string 40-character hex digest.
	 */
	public function checksum(): string {
		return sha1(
			implode(
				'|',
				array(
					$this->regular instanceof Decimal ? $this->regular->toString( 6 ) : 'null',
					$this->sale instanceof Decimal ? $this->sale->toString( 6 ) : 'null',
					$this->saleFrom ?? 'null',
					$this->saleTo ?? 'null',
				)
			)
		);
	}

	/**
	 * Does this state match another exactly?
	 *
	 * @param ItemPrices $other State to compare.
	 */
	public function matches( ItemPrices $other ): bool {
		return $this->checksum() === $other->checksum();
	}
}
