<?php
/**
 * Outcome of pricing one item.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Pricing;

use Saletide\Support\Decimal;

/**
 * What the calculator decided for a single product or variation.
 *
 * Carries every intermediate value the preview table has to show: the base it
 * started from, the raw result before rounding, and the final price. Keeping
 * them together is what lets the UI explain a price instead of just asserting it.
 */
final class CalculationResult {

	public const STATUS_OK       = 'ok';
	public const STATUS_SKIPPED  = 'skipped';
	public const STATUS_EXCLUDED = 'excluded';
	public const STATUS_ERROR    = 'error';

	/**
	 * @var string
	 */
	private $status;

	/**
	 * @var Decimal|null
	 */
	private $base;

	/**
	 * @var Decimal|null
	 */
	private $raw;

	/**
	 * @var Decimal|null
	 */
	private $final;

	/**
	 * Resulting regular price, when the campaign targets the regular field.
	 *
	 * @var Decimal|null
	 */
	private $targetRegular;

	/**
	 * Resulting sale price; null means "clear the sale price".
	 *
	 * @var Decimal|null
	 */
	private $targetSale;

	/**
	 * @var bool
	 */
	private $clearsSale = false;

	/**
	 * @var string
	 */
	private $reason = '';

	/**
	 * Non-fatal notes shown in the preview.
	 *
	 * @var string[]
	 */
	private $warnings = array();

	/**
	 * Effective discount percentage after rounding.
	 *
	 * @var Decimal|null
	 */
	private $effectiveDiscount;

	/**
	 * @param string $status STATUS_* constant.
	 */
	private function __construct( string $status ) {
		$this->status = $status;
	}

	/**
	 * A successful calculation.
	 *
	 * @param Decimal|null $base          Base price used.
	 * @param Decimal|null $raw           Raw calculated price.
	 * @param Decimal|null $final         Final price after rounding.
	 * @param Decimal|null $targetRegular Regular price to write.
	 * @param Decimal|null $targetSale    Sale price to write.
	 * @param bool         $clearsSale    Whether the sale price is being removed.
	 */
	public static function ok(
		?Decimal $base,
		?Decimal $raw,
		?Decimal $final,
		?Decimal $targetRegular,
		?Decimal $targetSale,
		bool $clearsSale = false
	): self {
		$result                = new self( self::STATUS_OK );
		$result->base          = $base;
		$result->raw           = $raw;
		$result->final         = $final;
		$result->targetRegular = $targetRegular;
		$result->targetSale    = $targetSale;
		$result->clearsSale    = $clearsSale;
		return $result;
	}

	/**
	 * Item deliberately not changed, by policy.
	 *
	 * @param string       $reason Human-readable reason.
	 * @param Decimal|null $base   Base price, when known.
	 */
	public static function skipped( string $reason, ?Decimal $base = null ): self {
		$result         = new self( self::STATUS_SKIPPED );
		$result->reason = $reason;
		$result->base   = $base;
		return $result;
	}

	/**
	 * Item removed from the campaign by an override.
	 *
	 * @param string $reason Human-readable reason.
	 */
	public static function excluded( string $reason ): self {
		$result         = new self( self::STATUS_EXCLUDED );
		$result->reason = $reason;
		return $result;
	}

	/**
	 * Item cannot be priced.
	 *
	 * @param string       $reason Human-readable reason.
	 * @param Decimal|null $base   Base price, when known.
	 */
	public static function error( string $reason, ?Decimal $base = null ): self {
		$result         = new self( self::STATUS_ERROR );
		$result->reason = $reason;
		$result->base   = $base;
		return $result;
	}

	/**
	 * Attach a warning.
	 *
	 * @param string $warning Message.
	 */
	public function addWarning( string $warning ): self {
		if ( '' !== $warning && ! in_array( $warning, $this->warnings, true ) ) {
			$this->warnings[] = $warning;
		}
		return $this;
	}

	/**
	 * Attach the computed effective discount.
	 *
	 * @param Decimal|null $discount Percentage.
	 */
	public function withEffectiveDiscount( ?Decimal $discount ): self {
		$this->effectiveDiscount = $discount;
		return $this;
	}

	/**
	 * Downgrade a calculated result to an error, keeping the computed values so
	 * the preview can still show what would have happened.
	 *
	 * @param string $reason Failure reason.
	 */
	public function toError( string $reason ): self {
		$clone         = clone $this;
		$clone->status = self::STATUS_ERROR;
		$clone->reason = $reason;
		return $clone;
	}

	/**
	 * Downgrade a calculated result to a skip, keeping computed values.
	 *
	 * @param string $reason Skip reason.
	 */
	public function toSkipped( string $reason ): self {
		$clone         = clone $this;
		$clone->status = self::STATUS_SKIPPED;
		$clone->reason = $reason;
		return $clone;
	}

	public function status(): string {
		return $this->status;
	}

	public function isOk(): bool {
		return self::STATUS_OK === $this->status;
	}

	public function isWritable(): bool {
		return self::STATUS_OK === $this->status;
	}

	public function base(): ?Decimal {
		return $this->base;
	}

	public function raw(): ?Decimal {
		return $this->raw;
	}

	public function finalPrice(): ?Decimal {
		return $this->final;
	}

	public function targetRegular(): ?Decimal {
		return $this->targetRegular;
	}

	public function targetSale(): ?Decimal {
		return $this->targetSale;
	}

	public function clearsSale(): bool {
		return $this->clearsSale;
	}

	public function reason(): string {
		return $this->reason;
	}

	/**
	 * @return string[]
	 */
	public function warnings(): array {
		return $this->warnings;
	}

	public function hasWarnings(): bool {
		return array() !== $this->warnings;
	}

	public function effectiveDiscount(): ?Decimal {
		return $this->effectiveDiscount;
	}
}
