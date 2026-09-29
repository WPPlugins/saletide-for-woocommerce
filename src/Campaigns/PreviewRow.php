<?php
/**
 * One row of the preview table.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Campaigns;

use Saletide\Domain\Override;
use Saletide\Domain\ResolvedRule;
use Saletide\Pricing\CalculationResult;
use Saletide\Products\ProductItem;
use Saletide\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * A product, the rule that resolved for it, and the resulting price.
 *
 * The same object serves the preview table (toArray) and the frozen campaign
 * snapshot (toItemRow). One construction path means the row an administrator
 * approved is byte-for-byte the row that gets queued.
 */
final class PreviewRow {

	/**
	 * What an edit does to this row, compared with the applied campaign.
	 */
	public const CHANGE_NEW     = 'new';
	public const CHANGE_PRICE   = 'changed';
	public const CHANGE_NONE    = 'unchanged';
	public const CHANGE_RESTORE = 'restore';

	/**
	 * @var ProductItem
	 */
	private $item;

	/**
	 * One of the CHANGE_* constants when previewing an edit, otherwise empty.
	 *
	 * @var string
	 */
	private $editChange = '';

	/**
	 * @var ResolvedRule
	 */
	private $rule;

	/**
	 * @var CalculationResult
	 */
	private $result;

	/**
	 * @var Override|null
	 */
	private $parentOverride;

	/**
	 * @var Override|null
	 */
	private $variationOverride;

	/**
	 * @var array<string,mixed>
	 */
	private $campaignRule;

	/**
	 * @param ProductItem         $item              Product.
	 * @param ResolvedRule        $rule              Effective rule.
	 * @param CalculationResult   $result            Calculated prices.
	 * @param array<string,mixed> $campaignRule      Campaign default, for the audit trail.
	 * @param Override|null       $parentOverride    Parent override, if any.
	 * @param Override|null       $variationOverride Variation override, if any.
	 */
	public function __construct(
		ProductItem $item,
		ResolvedRule $rule,
		CalculationResult $result,
		array $campaignRule = array(),
		?Override $parentOverride = null,
		?Override $variationOverride = null
	) {
		$this->item              = $item;
		$this->rule              = $rule;
		$this->result            = $result;
		$this->campaignRule      = $campaignRule;
		$this->parentOverride    = $parentOverride;
		$this->variationOverride = $variationOverride;
	}

	public function item(): ProductItem {
		return $this->item;
	}

	public function rule(): ResolvedRule {
		return $this->rule;
	}

	public function result(): CalculationResult {
		return $this->result;
	}

	public function editChange(): string {
		return $this->editChange;
	}

	/**
	 * @param string $change CHANGE_* constant, or empty.
	 */
	public function setEditChange( string $change ): void {
		$this->editChange = $change;
	}

	/**
	 * Would writing $new leave the product priced differently from $old?
	 *
	 * Compares only what reaches the product - the target prices, the sale
	 * window and whether the sale is cleared - so an edit that changes a rule
	 * but lands on the same price is not a write.
	 *
	 * @param array<string,mixed> $old Stored item row.
	 * @param array<string,mixed> $new Item row from toItemRow().
	 */
	public static function targetsDiffer( array $old, array $new ): bool {
		foreach ( array( 'target_regular_price', 'target_sale_price' ) as $key ) {
			$a = Decimal::fromString( (string) ( $old[ $key ] ?? '' ) );
			$b = Decimal::fromString( (string) ( $new[ $key ] ?? '' ) );

			if ( ( null === $a ) !== ( null === $b ) || ( null !== $a && ! $a->equals( $b ) ) ) {
				return true;
			}
		}

		foreach ( array( 'target_sale_from', 'target_sale_to' ) as $key ) {
			if ( self::dateKey( $old[ $key ] ?? null ) !== self::dateKey( $new[ $key ] ?? null ) ) {
				return true;
			}
		}

		return (int) ! empty( $old['clears_sale'] ) !== (int) ! empty( $new['clears_sale'] );
	}

	/**
	 * @param mixed $value Stored or computed datetime.
	 */
	private static function dateKey( $value ): string {
		$value = (string) $value;

		return ( '' === $value || '0000-00-00 00:00:00' === $value ) ? '' : $value;
	}

	/**
	 * Will this row be written when the campaign runs?
	 */
	public function isWritable(): bool {
		return $this->result->isWritable();
	}

	/**
	 * Map the calculation status onto a stored item status.
	 */
	public function itemStatus(): string {
		switch ( $this->result->status() ) {
			case CalculationResult::STATUS_OK:
				return ItemRepository::STATUS_PENDING;
			case CalculationResult::STATUS_EXCLUDED:
				return ItemRepository::STATUS_EXCLUDED;
			case CalculationResult::STATUS_ERROR:
				return ItemRepository::STATUS_FAILED;
			default:
				return ItemRepository::STATUS_SKIPPED;
		}
	}

	/**
	 * Serialise for the admin JSON payload.
	 *
	 * Values are raw here; escaping happens in the template, late and in context.
	 *
	 * @param int $decimals Currency decimals.
	 * @return array<string,mixed>
	 */
	public function toArray( int $decimals = 2 ): array {
		$prices    = $this->item->prices();
		$operation = $this->rule->operation();
		$wpml      = $this->item->wpml();

		return array(
			'product_id'          => $this->item->productId(),
			'parent_id'           => $this->item->parentId(),
			'override_parent_id'  => $this->item->overrideParentId(),
			'type'                => $this->item->type(),
			'name'                => $this->item->name(),
			'parent_name'         => $this->item->parentName(),
			'sku'                 => $this->item->sku(),
			'attributes'          => $this->item->attributes(),
			'stock_status'        => $this->item->stockStatus(),

			'current_regular'     => $prices->regular() ? $prices->regular()->toString( $decimals ) : '',
			'current_sale'        => $prices->sale() ? $prices->sale()->toString( $decimals ) : '',
			'already_on_sale'     => $prices->hasSale(),

			'base_price'          => $this->result->base() ? $this->result->base()->toString( $decimals ) : '',
			'raw_price'           => $this->result->raw() ? $this->result->raw()->toString( $decimals + 2 ) : '',
			'final_price'         => $this->result->finalPrice() ? $this->result->finalPrice()->toString( $decimals ) : '',
			'clears_sale'         => $this->result->clearsSale(),

			'effective_discount'  => $this->result->effectiveDiscount()
				? $this->result->effectiveDiscount()->toString( 2 )
				: '',

			'rule_label'          => $operation->describe(),
			'rule_source'         => $this->rule->source(),
			'operation_source'    => $this->rule->operationSource(),
			'rounding_source'     => $this->rule->roundingSource(),
			'rounding_mode'       => $this->rule->rounding()->mode(),
			'rounding_policy'     => $this->rule->rounding()->policy(),

			'sale_from'           => $this->rule->saleFrom(),
			'sale_to'             => $this->rule->saleTo(),

			'status'              => $this->result->status(),
			'reason'              => $this->result->reason(),
			'warnings'            => $this->result->warnings(),

			'has_override'        => null !== $this->parentOverride || null !== $this->variationOverride,
			'excluded'            => $this->rule->isExcluded(),
			'override'            => $this->variationOverride
				? $this->variationOverride->toArray()
				: ( $this->parentOverride ? $this->parentOverride->toArray() : null ),

			'wpml_language'       => (string) ( $wpml['language_code'] ?? '' ),
			'wpml_is_original'    => (bool) ( $wpml['is_original'] ?? true ),
			'wpml_translations'   => (int) ( $wpml['translation_count'] ?? 0 ),
			'custom_currency'     => $this->item->hasCustomCurrencyPrices(),
			'edit_change'         => $this->editChange,
		);
	}

	/**
	 * Flatten into a campaign_items row.
	 *
	 * Everything needed to execute, audit and roll back this item is captured
	 * here. Background execution reads only these columns - it never re-resolves
	 * inheritance and never recalculates a price.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $batchNo    Batch number.
	 * @return array<string,mixed>
	 */
	public function toItemRow( int $campaignId, int $batchNo ): array {
		$prices    = $this->item->prices();
		$operation = $this->rule->operation();
		$amount    = $operation->amount();
		$wpml      = $this->item->wpml();

		return array(
			'campaign_id'              => $campaignId,
			'batch_no'                 => $batchNo,
			'product_id'               => $this->item->productId(),
			'parent_id'                => $this->item->parentId(),
			'product_type'             => $this->item->type(),
			'sku'                      => $this->item->sku(),
			'name'                     => $this->item->name(),
			'attributes'               => $this->item->attributes(),

			'language_code'            => (string) ( $wpml['language_code'] ?? '' ),
			'source_language_code'     => (string) ( $wpml['source_language_code'] ?? '' ),
			'translation_count'        => (int) ( $wpml['translation_count'] ?? 0 ),

			'source_regular_price'     => $prices->regular() ? $prices->regular()->toString( 6 ) : null,
			'source_sale_price'        => $prices->sale() ? $prices->sale()->toString( 6 ) : null,
			'source_sale_from'         => $prices->saleFrom(),
			'source_sale_to'           => $prices->saleTo(),
			'source_checksum'          => $prices->checksum(),

			'target_regular_price'     => $this->result->targetRegular() ? $this->result->targetRegular()->toString( 6 ) : null,
			'target_sale_price'        => $this->result->targetSale() ? $this->result->targetSale()->toString( 6 ) : null,
			'target_sale_from'         => $this->rule->saleFrom(),
			'target_sale_to'           => $this->rule->saleTo(),
			'clears_sale'              => $this->result->clearsSale() ? 1 : 0,

			'base_price'               => $this->result->base() ? $this->result->base()->toString( 6 ) : null,
			'raw_price'                => $this->result->raw() ? $this->result->raw()->toString( 6 ) : null,
			'effective_discount'       => $this->result->effectiveDiscount()
				? $this->result->effectiveDiscount()->toString( 4 )
				: null,

			'resolved_operation'       => $operation->type(),
			'resolved_amount'          => $amount instanceof Decimal ? $amount->toString( 6 ) : null,
			'resolved_rounding_mode'   => $this->rule->rounding()->mode(),
			'resolved_rounding_config' => wp_json_encode( $this->rule->rounding()->configToArray() ),
			'override_source'          => $this->rule->source(),

			'campaign_rule'            => wp_json_encode( $this->campaignRule ),
			'parent_override'          => $this->parentOverride ? wp_json_encode( $this->parentOverride->toArray() ) : null,
			'variation_override'       => $this->variationOverride ? wp_json_encode( $this->variationOverride->toArray() ) : null,

			'status'                   => $this->itemStatus(),
			'exclusion_reason'         => mb_substr( $this->result->reason(), 0, 255 ),
			'warnings'                 => $this->result->warnings() ? wp_json_encode( $this->result->warnings() ) : null,
			'error_message'            => CalculationResult::STATUS_ERROR === $this->result->status()
				? $this->result->reason()
				: null,
		);
	}
}
