<?php
/**
 * Per-product / per-variation override.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Domain;

use Saletide\Support\Decimal;

/**
 * An instruction that replaces the campaign default for one item.
 *
 * Overrides live at two levels. A product-level override applies to a simple
 * product or to every child variation of a variable product; a variation-level
 * override applies to exactly one variation and always wins.
 */
final class Override {

	public const LEVEL_PRODUCT   = 'product';
	public const LEVEL_VARIATION = 'variation';

	/**
	 * Row id in the overrides table (0 when not yet persisted).
	 *
	 * @var int
	 */
	private $id = 0;

	/**
	 * @var int
	 */
	private $campaignId;

	/**
	 * Product or variation this override targets.
	 *
	 * @var int
	 */
	private $productId;

	/**
	 * Parent product id for a variation-level override, 0 otherwise.
	 *
	 * @var int
	 */
	private $parentId;

	/**
	 * @var string
	 */
	private $level;

	/**
	 * Replacement operation, or null to inherit the campaign operation.
	 *
	 * @var PriceOperation|null
	 */
	private $operation;

	/**
	 * Replacement rounding, or null to inherit campaign rounding.
	 *
	 * @var RoundingRule|null
	 */
	private $rounding;

	/**
	 * @var bool
	 */
	private $excluded;

	/**
	 * Item-specific sale window start (UTC), or null to inherit.
	 *
	 * @var string|null
	 */
	private $saleFrom;

	/**
	 * Item-specific sale window end (UTC), or null to inherit.
	 *
	 * @var string|null
	 */
	private $saleTo;

	/**
	 * @param int                 $campaignId Campaign id.
	 * @param int                 $productId  Target product/variation id.
	 * @param int                 $parentId   Parent id for variations.
	 * @param string              $level      LEVEL_* constant.
	 * @param PriceOperation|null $operation  Replacement operation.
	 * @param RoundingRule|null   $rounding   Replacement rounding.
	 * @param bool                $excluded   Exclude the item entirely.
	 * @param string|null         $saleFrom   UTC datetime.
	 * @param string|null         $saleTo     UTC datetime.
	 */
	public function __construct(
		int $campaignId,
		int $productId,
		int $parentId = 0,
		string $level = self::LEVEL_PRODUCT,
		?PriceOperation $operation = null,
		?RoundingRule $rounding = null,
		bool $excluded = false,
		?string $saleFrom = null,
		?string $saleTo = null
	) {
		$this->campaignId = $campaignId;
		$this->productId  = $productId;
		$this->parentId   = $parentId;
		$this->level      = self::LEVEL_VARIATION === $level ? self::LEVEL_VARIATION : self::LEVEL_PRODUCT;
		$this->operation  = $operation;
		$this->rounding   = $rounding;
		$this->excluded   = $excluded;
		$this->saleFrom   = $saleFrom ?: null;
		$this->saleTo     = $saleTo ?: null;
	}

	public function withId( int $id ): self {
		$clone     = clone $this;
		$clone->id = $id;
		return $clone;
	}

	public function id(): int {
		return $this->id;
	}

	public function campaignId(): int {
		return $this->campaignId;
	}

	public function productId(): int {
		return $this->productId;
	}

	public function parentId(): int {
		return $this->parentId;
	}

	public function level(): string {
		return $this->level;
	}

	public function isVariationLevel(): bool {
		return self::LEVEL_VARIATION === $this->level;
	}

	public function operation(): ?PriceOperation {
		return $this->operation;
	}

	public function rounding(): ?RoundingRule {
		return $this->rounding;
	}

	public function isExcluded(): bool {
		return $this->excluded;
	}

	public function saleFrom(): ?string {
		return $this->saleFrom;
	}

	public function saleTo(): ?string {
		return $this->saleTo;
	}

	/**
	 * Does this override actually change anything?
	 *
	 * An override that inherits everything is noise; callers delete these rather
	 * than storing them, so "no row" reliably means "inherits the campaign".
	 */
	public function isEmpty(): bool {
		return ! $this->excluded
			&& null === $this->operation
			&& null === $this->rounding
			&& null === $this->saleFrom
			&& null === $this->saleTo;
	}

	/**
	 * Build from a database row.
	 *
	 * @param object|array $row Row from the overrides table.
	 */
	public static function fromRow( $row ): self {
		$row = (array) $row;

		$operation = null;
		if ( ! empty( $row['operation_type'] ) ) {
			$amount    = ( null !== ( $row['amount'] ?? null ) && '' !== $row['amount'] )
				? Decimal::fromString( (string) $row['amount'] )
				: null;
			$operation = new PriceOperation( (string) $row['operation_type'], $amount );
		}

		$rounding = null;
		if ( ! empty( $row['rounding_mode'] ) ) {
			$config   = array();
			if ( ! empty( $row['rounding_config'] ) ) {
				$decoded = json_decode( (string) $row['rounding_config'], true );
				$config  = is_array( $decoded ) ? $decoded : array();
			}
			$rounding = RoundingRule::fromArray( (string) $row['rounding_mode'], $config );
		}

		$override = new self(
			(int) ( $row['campaign_id'] ?? 0 ),
			(int) ( $row['product_id'] ?? 0 ),
			(int) ( $row['parent_id'] ?? 0 ),
			(string) ( $row['level'] ?? self::LEVEL_PRODUCT ),
			$operation,
			$rounding,
			! empty( $row['excluded'] ),
			$row['sale_from'] ?? null,
			$row['sale_to'] ?? null
		);

		return $override->withId( (int) ( $row['id'] ?? 0 ) );
	}

	/**
	 * Flatten for storage.
	 *
	 * @return array<string,mixed>
	 */
	public function toRow(): array {
		return array(
			'campaign_id'     => $this->campaignId,
			'product_id'      => $this->productId,
			'parent_id'       => $this->parentId,
			'level'           => $this->level,
			'operation_type'  => $this->operation ? $this->operation->type() : null,
			'amount'          => ( $this->operation && $this->operation->amount() )
				? $this->operation->amount()->toString( 6 )
				: null,
			'rounding_mode'   => $this->rounding ? $this->rounding->mode() : null,
			'rounding_config' => $this->rounding ? (string) wp_json_encode( $this->rounding->configToArray() ) : null,
			'excluded'        => $this->excluded ? 1 : 0,
			'sale_from'       => $this->saleFrom,
			'sale_to'         => $this->saleTo,
		);
	}

	/**
	 * Compact array for the preview JSON payload.
	 *
	 * @return array<string,mixed>
	 */
	public function toArray(): array {
		return array(
			'product_id' => $this->productId,
			'parent_id'  => $this->parentId,
			'level'      => $this->level,
			'operation'  => $this->operation ? $this->operation->toArray() : null,
			'rounding'   => $this->rounding
				? array(
					'mode'   => $this->rounding->mode(),
					'config' => $this->rounding->configToArray(),
				)
				: null,
			'excluded'   => $this->excluded,
			'sale_from'  => $this->saleFrom,
			'sale_to'    => $this->saleTo,
		);
	}
}
