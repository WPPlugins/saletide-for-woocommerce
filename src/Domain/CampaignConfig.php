<?php
/**
 * Frozen campaign configuration.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Domain;

use Saletide\Support\Decimal;

/**
 * The complete instruction set for a campaign.
 *
 * Preview and execution both read from this object, which is the mechanism that
 * guarantees "preview must be generated from the exact operation configuration
 * that will later be executed" - there is no second code path.
 */
final class CampaignConfig {

	/* Which price field the campaign writes. */
	public const FIELD_SALE    = 'sale_price';
	public const FIELD_REGULAR = 'regular_price';

	/* Policies for products that already carry a sale price. */
	public const EXISTING_REPLACE_FROM_REGULAR = 'replace_from_regular';
	public const EXISTING_SKIP                 = 'skip';
	public const EXISTING_BASE_ON_SALE         = 'base_on_sale';
	public const EXISTING_KEEP_LOWER           = 'keep_lower';
	public const EXISTING_KEEP_HIGHER          = 'keep_higher';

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
	private $targetField;

	/**
	 * @var string
	 */
	private $baseField;

	/**
	 * @var string
	 */
	private $existingSalePolicy;

	/**
	 * Sale window start, UTC 'Y-m-d H:i:s', or null for "immediately".
	 *
	 * @var string|null
	 */
	private $startAt;

	/**
	 * Sale window end, UTC 'Y-m-d H:i:s', or null for "no end".
	 *
	 * @var string|null
	 */
	private $endAt;

	/**
	 * @var Filters
	 */
	private $filters;

	/**
	 * Safety guards, see Settings for defaults.
	 *
	 * @var array<string,mixed>
	 */
	private $guards;

	/**
	 * @param PriceOperation      $operation          Default rule.
	 * @param RoundingRule        $rounding           Default rounding.
	 * @param string              $targetField        FIELD_* constant.
	 * @param string              $baseField          FIELD_* constant.
	 * @param string              $existingSalePolicy EXISTING_* constant.
	 * @param Filters             $filters            Targeting.
	 * @param string|null         $startAt            UTC datetime or null.
	 * @param string|null         $endAt              UTC datetime or null.
	 * @param array<string,mixed> $guards             Safety limits.
	 */
	public function __construct(
		PriceOperation $operation,
		RoundingRule $rounding,
		string $targetField,
		string $baseField,
		string $existingSalePolicy,
		Filters $filters,
		?string $startAt = null,
		?string $endAt = null,
		array $guards = array()
	) {
		$this->operation          = $operation;
		$this->rounding           = $rounding;
		$this->targetField        = self::FIELD_REGULAR === $targetField ? self::FIELD_REGULAR : self::FIELD_SALE;
		$this->baseField          = self::FIELD_SALE === $baseField ? self::FIELD_SALE : self::FIELD_REGULAR;
		$this->existingSalePolicy = in_array( $existingSalePolicy, self::existingSalePolicies(), true )
			? $existingSalePolicy
			: self::EXISTING_REPLACE_FROM_REGULAR;
		$this->filters            = $filters;
		$this->startAt            = $startAt ?: null;
		$this->endAt              = $endAt ?: null;
		$this->guards             = $guards;
	}

	/**
	 * @return string[]
	 */
	public static function existingSalePolicies(): array {
		return array(
			self::EXISTING_REPLACE_FROM_REGULAR,
			self::EXISTING_SKIP,
			self::EXISTING_BASE_ON_SALE,
			self::EXISTING_KEEP_LOWER,
			self::EXISTING_KEEP_HIGHER,
		);
	}

	public function operation(): PriceOperation {
		return $this->operation;
	}

	public function rounding(): RoundingRule {
		return $this->rounding;
	}

	public function targetField(): string {
		return $this->targetField;
	}

	/**
	 * Which price the calculation starts from.
	 *
	 * When the campaign targets the regular price there is only one sane base -
	 * the regular price itself. Basing a regular-price change on the sale price
	 * would let a discount ratchet the catalogue price downward.
	 */
	public function baseField(): string {
		return self::FIELD_REGULAR === $this->targetField ? self::FIELD_REGULAR : $this->baseField;
	}

	public function existingSalePolicy(): string {
		return $this->existingSalePolicy;
	}

	public function startAt(): ?string {
		return $this->startAt;
	}

	public function endAt(): ?string {
		return $this->endAt;
	}

	public function filters(): Filters {
		return $this->filters;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function guards(): array {
		return $this->guards;
	}

	/**
	 * Read a single guard value.
	 *
	 * @param string $key     Guard key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public function guard( string $key, $default = null ) {
		return array_key_exists( $key, $this->guards ) ? $this->guards[ $key ] : $default;
	}

	/**
	 * Does this campaign target the sale price?
	 */
	public function targetsSalePrice(): bool {
		return self::FIELD_SALE === $this->targetField;
	}

	/**
	 * Rebuild from stored JSON.
	 *
	 * @param array $data Decoded config.
	 */
	public static function fromArray( array $data ): self {
		return new self(
			PriceOperation::fromArray( (array) ( $data['operation'] ?? array() ) ),
			RoundingRule::fromArray(
				(string) ( $data['rounding_mode'] ?? RoundingRule::MODE_NONE ),
				(array) ( $data['rounding_config'] ?? array() )
			),
			(string) ( $data['target_field'] ?? self::FIELD_SALE ),
			(string) ( $data['base_field'] ?? self::FIELD_REGULAR ),
			(string) ( $data['existing_sale_policy'] ?? self::EXISTING_REPLACE_FROM_REGULAR ),
			Filters::fromArray( (array) ( $data['filters'] ?? array() ) ),
			isset( $data['start_at'] ) ? (string) $data['start_at'] : null,
			isset( $data['end_at'] ) ? (string) $data['end_at'] : null,
			(array) ( $data['guards'] ?? array() )
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toArray(): array {
		return array(
			'operation'            => $this->operation->toArray(),
			'rounding_mode'        => $this->rounding->mode(),
			'rounding_config'      => $this->rounding->configToArray(),
			'target_field'         => $this->targetField,
			'base_field'           => $this->baseField,
			'existing_sale_policy' => $this->existingSalePolicy,
			'filters'              => $this->filters->toArray(),
			'start_at'             => $this->startAt,
			'end_at'               => $this->endAt,
			'guards'               => $this->guards,
		);
	}

	/**
	 * Labels for the existing-sale policy selector.
	 *
	 * @return array<string,string>
	 */
	public static function existingSalePolicyLabels(): array {
		return array(
			self::EXISTING_REPLACE_FROM_REGULAR => __( 'Use regular price and replace the existing sale price (recommended)', 'saletide-for-woocommerce' ),
			self::EXISTING_SKIP                 => __( 'Skip products that are already on sale', 'saletide-for-woocommerce' ),
			self::EXISTING_BASE_ON_SALE         => __( 'Base the calculation on the current sale price (advanced - discounts compound)', 'saletide-for-woocommerce' ),
			self::EXISTING_KEEP_LOWER           => __( 'Keep the lower of the existing and the new sale price', 'saletide-for-woocommerce' ),
			self::EXISTING_KEEP_HIGHER          => __( 'Keep the higher of the existing and the new sale price', 'saletide-for-woocommerce' ),
		);
	}

	/**
	 * Labels for price fields.
	 *
	 * @return array<string,string>
	 */
	public static function fieldLabels(): array {
		return array(
			self::FIELD_SALE    => __( 'Sale price', 'saletide-for-woocommerce' ),
			self::FIELD_REGULAR => __( 'Regular price', 'saletide-for-woocommerce' ),
		);
	}
}
