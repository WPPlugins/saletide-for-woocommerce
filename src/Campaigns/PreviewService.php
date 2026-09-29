<?php
/**
 * Preview generation.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Campaigns;

use Saletide\Domain\Campaign;
use Saletide\Domain\Filters;
use Saletide\Pricing\Calculator;
use Saletide\Pricing\CalculationResult;
use Saletide\Pricing\Resolver;
use Saletide\Products\ProductQuery;
use Saletide\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a campaign configuration into preview rows. Changes nothing.
 *
 * This service is also what the campaign builder calls to produce the frozen
 * snapshot, which is the structural guarantee behind "preview must be generated
 * from the exact operation configuration that will later be executed".
 *
 * Pagination is over parent products, not over items: a page of 20 variable
 * products may render 200 variation rows, and a page of 20 simple products
 * renders 20. Paginating items instead would need a stable global ordering
 * across an expansion that only exists in memory.
 */
final class PreviewService {

	/**
	 * @var ProductQuery
	 */
	private $products;

	/**
	 * @var OverrideRepository
	 */
	private $overrides;

	/**
	 * @var Resolver
	 */
	private $resolver;

	/**
	 * @var Calculator
	 */
	private $calculator;

	/**
	 * @var int
	 */
	private $decimals;

	/**
	 * @var ItemRepository|null
	 */
	private $items;

	/**
	 * @param ProductQuery       $products   Product discovery.
	 * @param OverrideRepository $overrides  Override storage.
	 * @param Resolver           $resolver   Inheritance resolver.
	 * @param Calculator         $calculator Pricing calculator.
	 * @param int                $decimals   Currency decimals.
	 * @param ItemRepository|null $items      Snapshot storage, for previewing edits.
	 */
	public function __construct(
		ProductQuery $products,
		OverrideRepository $overrides,
		Resolver $resolver,
		Calculator $calculator,
		int $decimals = 2,
		?ItemRepository $items = null
	) {
		$this->products   = $products;
		$this->overrides  = $overrides;
		$this->resolver   = $resolver;
		$this->calculator = $calculator;
		$this->decimals   = $decimals;
		$this->items      = $items;
	}

	/**
	 * Build one page of preview rows.
	 *
	 * @param Campaign $campaign Campaign.
	 * @param int      $page     1-based page of parent products.
	 * @param int      $perPage  Parent products per page.
	 * @return array{rows:PreviewRow[],page:int,pages:int,total_products:int}
	 */
	public function page( Campaign $campaign, int $page = 1, int $perPage = 20 ): array {
		$config = $campaign->config();

		$parents = $this->products->parentPage( $config->filters(), $page, $perPage );

		return array(
			'rows'           => $this->rowsFor( $campaign, $parents['ids'] ),
			'page'           => $page,
			'pages'          => $parents['pages'],
			'total_products' => $parents['total'],
		);
	}

	/**
	 * Build preview rows for a set of parent products.
	 *
	 * @param Campaign     $campaign  Campaign.
	 * @param int[]        $parentIds Parent product IDs.
	 * @param Filters|null $filters   Item-level targeting, or the campaign's own when null.
	 * @return PreviewRow[]
	 */
	public function rowsFor( Campaign $campaign, array $parentIds, ?Filters $filters = null ): array {
		if ( array() === $parentIds ) {
			return array();
		}

		$config = $campaign->config();

		// Previewing an edit of an applied campaign: the items it already
		// wrote are priced from their snapshot "before", and every row is
		// compared with what the campaign wrote.
		$appliedRows = $this->editedCampaignRows( $campaign, $parentIds );
		$basePrices  = array();
		foreach ( $appliedRows as $productId => $appliedRow ) {
			if ( ItemRepository::STATUS_APPLIED === $appliedRow['status'] ) {
				$basePrices[ $productId ] = ItemRepository::sourcePrices( $appliedRow );
			}
		}

		$items = $this->products->expand( $parentIds, $filters ?? $config->filters(), $basePrices );

		if ( array() === $items ) {
			return array();
		}

		// One query for every override touching this page, rather than two per row.
		$lookupIds = array();
		foreach ( $items as $item ) {
			$lookupIds[] = $item->productId();
			$lookupIds[] = $item->overrideParentId();
		}
		$overrideMap = $this->overrides->mapFor( $campaign->id(), $lookupIds );

		$campaignRule = array(
			'operation' => $config->operation()->toArray(),
			'rounding'  => array(
				'mode'   => $config->rounding()->mode(),
				'config' => $config->rounding()->configToArray(),
			),
		);

		$rows = array();

		foreach ( $items as $item ) {
			$parentOverride    = $overrideMap[ $item->overrideParentId() ] ?? null;
			$variationOverride = $item->isVariation() ? ( $overrideMap[ $item->productId() ] ?? null ) : null;

			// A simple product's own override is its parent-level override;
			// resolving it as both would double-count it as a variation rule.
			if ( ! $item->isVariation() ) {
				$variationOverride = null;
			}

			$rule   = $this->resolver->resolve( $config, $parentOverride, $variationOverride );
			$result = $this->calculator->calculate( $item->prices(), $rule, $config );

			if ( $item->hasCustomCurrencyPrices() && $result->isOk() ) {
				$result->addWarning(
					__( 'Custom secondary-currency prices exist for this item and are not changed.', 'saletide-for-woocommerce' )
				);
			}

			$row = new PreviewRow( $item, $rule, $result, $campaignRule, $parentOverride, $variationOverride );

			if ( $campaign->isEdit() ) {
				$row->setEditChange( $this->editChange( $row, $appliedRows[ $item->productId() ] ?? null ) );
			}

			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * The edited campaign's rows for a page of parents, when previewing an edit.
	 *
	 * @param Campaign $campaign  Campaign being previewed.
	 * @param int[]    $parentIds Parent product IDs.
	 * @return array<int,array<string,mixed>> Product id => row.
	 */
	public function editedCampaignRows( Campaign $campaign, array $parentIds ): array {
		if ( ! $campaign->isEdit() || $campaign->parentCampaignId() <= 0 || null === $this->items ) {
			return array();
		}

		return $this->items->rowsForParents( $campaign->parentCampaignId(), $parentIds );
	}

	/**
	 * What applying an edit would do to one row.
	 *
	 * @param PreviewRow               $row     Row as the edit would have it.
	 * @param array<string,mixed>|null $applied The campaign's current row for the product.
	 * @return string PreviewRow::CHANGE_* constant, or empty for a row the edit leaves out.
	 */
	private function editChange( PreviewRow $row, ?array $applied ): string {
		$isApplied = null !== $applied && ItemRepository::STATUS_APPLIED === $applied['status'];

		if ( ! $isApplied ) {
			return $row->isWritable() ? PreviewRow::CHANGE_NEW : '';
		}

		if ( ! $row->isWritable() ) {
			return PreviewRow::CHANGE_RESTORE;
		}

		return PreviewRow::targetsDiffer( $applied, $row->toItemRow( 0, 0 ) ) ? PreviewRow::CHANGE_PRICE : PreviewRow::CHANGE_NONE;
	}

	/**
	 * Accumulate summary statistics over one page.
	 *
	 * The summary is built incrementally across AJAX calls so a 5,000-variation
	 * catalogue can be summarised without a single long request.
	 *
	 * @param Campaign            $campaign    Campaign.
	 * @param int                 $page        Page of parent products.
	 * @param int                 $perPage     Products per page.
	 * @param array<string,mixed> $accumulator Running totals.
	 * @return array{summary:array<string,mixed>,pages:int,done:bool}
	 */
	public function accumulateSummary( Campaign $campaign, int $page, int $perPage, array $accumulator ): array {
		$config  = $campaign->config();
		$parents = $this->products->parentPage( $config->filters(), $page, $perPage );
		$rows    = $this->rowsFor( $campaign, $parents['ids'] );

		$summary = wp_parse_args( $accumulator, self::emptySummary() );

		$summary['parent_products'] += count( $parents['ids'] );

		if ( $campaign->isEdit() && 1 === $page && null !== $this->items ) {
			$counts                         = $this->items->countsByStatus( $campaign->parentCampaignId() );
			$summary['edit']                = 1;
			$summary['edit_parent_applied'] = (int) ( $counts[ ItemRepository::STATUS_APPLIED ] ?? 0 );
		}

		foreach ( $rows as $row ) {
			$item   = $row->item();
			$result = $row->result();

			if ( $item->isVariation() ) {
				++$summary['variations'];
				$summary['variable_parents'][ $item->parentId() ] = true;
			} else {
				++$summary['simple_products'];
			}

			if ( $item->prices()->hasSale() ) {
				++$summary['already_on_sale'];
			}

			if ( $result->hasWarnings() ) {
				++$summary['warnings'];
			}

			switch ( $row->editChange() ) {
				case PreviewRow::CHANGE_NEW:
					++$summary['edit_new'];
					break;
				case PreviewRow::CHANGE_PRICE:
					++$summary['edit_changed'];
					break;
				case PreviewRow::CHANGE_NONE:
					++$summary['edit_unchanged'];
					break;
			}

			switch ( $result->status() ) {
				case CalculationResult::STATUS_OK:
					++$summary['writable'];
					$this->trackPriceRange( $summary, $row );
					break;
				case CalculationResult::STATUS_EXCLUDED:
					++$summary['excluded'];
					break;
				case CalculationResult::STATUS_ERROR:
					++$summary['errors'];
					break;
				default:
					++$summary['skipped'];
					break;
			}
		}

		$done = $page >= max( 1, (int) $parents['pages'] );

		return array(
			'summary' => $summary,
			'pages'   => (int) $parents['pages'],
			'done'    => $done,
		);
	}

	/**
	 * Fold one row's final price into the running min/max/average.
	 *
	 * @param array<string,mixed> $summary Running totals, by reference.
	 * @param PreviewRow          $row     Row.
	 */
	private function trackPriceRange( array &$summary, PreviewRow $row ): void {
		$final = $row->result()->finalPrice();

		if ( $final instanceof Decimal ) {
			$value = $final->toString( $this->decimals );

			if ( '' === $summary['min_price'] || $final->lt( Decimal::fromString( $summary['min_price'] ) ) ) {
				$summary['min_price'] = $value;
			}
			if ( '' === $summary['max_price'] || $final->gt( Decimal::fromString( $summary['max_price'] ) ) ) {
				$summary['max_price'] = $value;
			}
		}

		$discount = $row->result()->effectiveDiscount();
		if ( $discount instanceof Decimal ) {
			// Sum in integer units to keep the average exact.
			$summary['discount_units'] += $discount->units();
			++$summary['discount_count'];
		}
	}

	/**
	 * A zeroed summary accumulator.
	 *
	 * @return array<string,mixed>
	 */
	public static function emptySummary(): array {
		return array(
			'parent_products'     => 0,
			'simple_products'     => 0,
			'variations'          => 0,
			'variable_parents'    => array(),
			'writable'            => 0,
			'skipped'             => 0,
			'excluded'            => 0,
			'errors'              => 0,
			'warnings'            => 0,
			'already_on_sale'     => 0,
			'min_price'           => '',
			'max_price'           => '',
			'discount_units'      => 0,
			'discount_count'      => 0,
			'edit'                => 0,
			'edit_parent_applied' => 0,
			'edit_new'            => 0,
			'edit_changed'        => 0,
			'edit_unchanged'      => 0,
		);
	}

	/**
	 * Finalise an accumulator into display-ready values.
	 *
	 * @param array<string,mixed> $summary Accumulated totals.
	 * @return array<string,mixed>
	 */
	public static function finalizeSummary( array $summary ): array {
		$summary = wp_parse_args( $summary, self::emptySummary() );

		$count   = (int) $summary['discount_count'];
		$average = '';

		if ( $count > 0 ) {
			$total   = Decimal::fromUnits( (int) $summary['discount_units'] );
			$mean    = $total->div( Decimal::fromInt( $count ) );
			$average = $mean instanceof Decimal ? $mean->toString( 2 ) : '';
		}

		$summary['average_discount'] = $average;
		$summary['variable_parents'] = count( (array) $summary['variable_parents'] );
		$summary['total_items']      = (int) $summary['simple_products'] + (int) $summary['variations'];

		// Everything the campaign wrote that the edit no longer writes - left
		// out by the new targeting, or now skipped or excluded - is restored.
		$summary['edit_removed'] = max(
			0,
			(int) $summary['edit_parent_applied'] - (int) $summary['edit_changed'] - (int) $summary['edit_unchanged']
		);

		unset( $summary['discount_units'], $summary['discount_count'] );

		return $summary;
	}
}
