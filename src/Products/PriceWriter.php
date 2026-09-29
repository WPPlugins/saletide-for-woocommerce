<?php
/**
 * The only place that changes a product price.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Products;

use Saletide\Pricing\ItemPrices;
use Saletide\Support\Dates;
use Saletide\Support\Decimal;
use Saletide\Support\Logger;
use Throwable;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Writes prices through WooCommerce CRUD.
 *
 * Every write in this plugin funnels through here. No update_post_meta on
 * _price, _regular_price or _sale_price anywhere in the codebase - CRUD is what
 * keeps _price in sync, fires the right hooks, respects sale-date semantics and
 * lets the REST API report the truth afterwards.
 *
 * Sale scheduling uses WooCommerce's native date fields rather than a deferred
 * write. Setting a future date_on_sale_from leaves _price at the regular price
 * until WooCommerce's own wc_scheduled_sales cron flips it, and clears it again
 * at date_on_sale_to. That is the behaviour every WooCommerce theme, report and
 * REST consumer already understands. The deferred-write mode in Settings exists
 * for stores that want the snapshot frozen at start time instead; it changes
 * when this class is called, never what it does.
 */
final class PriceWriter {

	/**
	 * Currency decimals.
	 *
	 * @var int
	 */
	private $decimals;

	/**
	 * @param int $decimals Currency decimals.
	 */
	public function __construct( int $decimals = 2 ) {
		$this->decimals = $decimals;
	}

	/**
	 * Apply a target price state to one product or variation.
	 *
	 * @param int          $productId       Product or variation id.
	 * @param Decimal|null $targetRegular   Regular price to write, or null to leave alone.
	 * @param Decimal|null $targetSale      Sale price to write, or null.
	 * @param string|null  $saleFromUtc     Sale start (UTC), or null.
	 * @param string|null  $saleToUtc       Sale end (UTC), or null.
	 * @param bool         $clearSale       Remove the sale price entirely.
	 * @param string       $expectedChecksum Source checksum recorded at build time.
	 * @param bool         $force           Write even when the source state changed.
	 */
	public function write(
		int $productId,
		?Decimal $targetRegular,
		?Decimal $targetSale,
		?string $saleFromUtc,
		?string $saleToUtc,
		bool $clearSale,
		string $expectedChecksum = '',
		bool $force = false
	): WriteResult {
		try {
			$product = wc_get_product( $productId );

			if ( ! $product instanceof WC_Product ) {
				return new WriteResult(
					WriteResult::STATUS_FAILED,
					__( 'Product no longer exists.', 'saletide-for-woocommerce' )
				);
			}

			if ( ! in_array( $product->get_type(), array( 'simple', 'variation' ), true ) ) {
				return new WriteResult(
					WriteResult::STATUS_SKIPPED,
					sprintf(
						/* translators: %s: product type. */
						__( 'Unsupported product type "%s".', 'saletide-for-woocommerce' ),
						$product->get_type()
					)
				);
			}

			$current = $this->readPrices( $product );

			// Staleness gate. If the price is not what we snapshotted, someone
			// or something changed it between build and write; applying our
			// pre-computed number would silently discard their change.
			if ( '' !== $expectedChecksum && ! $force && $current->checksum() !== $expectedChecksum ) {
				return new WriteResult(
					WriteResult::STATUS_CONFLICT,
					__( 'Price changed after this campaign was prepared. Item skipped to avoid overwriting a newer change.', 'saletide-for-woocommerce' )
				);
			}

			if ( $targetRegular instanceof Decimal ) {
				$product->set_regular_price( $targetRegular->toString( $this->decimals ) );
			}

			if ( $clearSale ) {
				$product->set_sale_price( '' );
				$product->set_date_on_sale_from( null );
				$product->set_date_on_sale_to( null );
			} elseif ( $targetSale instanceof Decimal ) {
				$product->set_sale_price( $targetSale->toString( $this->decimals ) );
				$product->set_date_on_sale_from( Dates::utcToTimestamp( $saleFromUtc ) );
				$product->set_date_on_sale_to( Dates::utcToTimestamp( $saleToUtc ) );
			}

			$product->save();

			// Re-read rather than assuming: WooCommerce normalises prices on
			// save, and the checksum we store for rollback must describe what
			// is actually in the database. A second wc_get_product() would
			// rebuild the whole CRUD object - post data, all meta, taxonomy
			// terms, another pass through WPML's product-type filters - just
			// to read four fields WooCommerce already normalised into meta.
			// At bulk-write volume that doubles per-item hydration cost for
			// no extra correctness, so read those four meta values directly.
			$written  = $this->readWrittenPrices( $productId );
			$parentId = $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : 0;

			return new WriteResult(
				WriteResult::STATUS_APPLIED,
				'',
				$written->checksum(),
				$parentId
			);
		} catch ( Throwable $e ) {
			Logger::error(
				'Price write failed.',
				array(
					'product_id' => $productId,
					'error'      => $e->getMessage(),
				)
			);

			return new WriteResult( WriteResult::STATUS_FAILED, $e->getMessage() );
		}
	}

	/**
	 * Restore an exact previous price state.
	 *
	 * Rollback replays stored values; it never computes an inverse percentage.
	 * 100.00 discounted to 79.99 rolls back to whatever the sale price literally
	 * was before, including "no sale price at all" and including the original
	 * sale window.
	 *
	 * @param int        $productId        Product id.
	 * @param ItemPrices $original         State to restore.
	 * @param string     $expectedChecksum Checksum written by the campaign.
	 * @param bool       $force            Restore even if the item changed since.
	 */
	public function restore( int $productId, ItemPrices $original, string $expectedChecksum = '', bool $force = false ): WriteResult {
		try {
			$product = wc_get_product( $productId );

			if ( ! $product instanceof WC_Product ) {
				return new WriteResult(
					WriteResult::STATUS_FAILED,
					__( 'Product no longer exists.', 'saletide-for-woocommerce' )
				);
			}

			$current = $this->readPrices( $product );

			if ( '' !== $expectedChecksum && ! $force && $current->checksum() !== $expectedChecksum ) {
				return new WriteResult(
					WriteResult::STATUS_CONFLICT,
					__( 'This item was edited after the campaign ran. Rollback skipped to avoid discarding that newer change.', 'saletide-for-woocommerce' )
				);
			}

			$regular = $original->regular();
			$product->set_regular_price( $regular instanceof Decimal ? $regular->toString( $this->decimals ) : '' );

			$sale = $original->sale();
			$product->set_sale_price( $sale instanceof Decimal ? $sale->toString( $this->decimals ) : '' );

			$product->set_date_on_sale_from( Dates::utcToTimestamp( $original->saleFrom() ) );
			$product->set_date_on_sale_to( Dates::utcToTimestamp( $original->saleTo() ) );

			$product->save();

			$written  = $this->readWrittenPrices( $productId );
			$parentId = $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : 0;

			return new WriteResult(
				WriteResult::STATUS_APPLIED,
				'',
				$written->checksum(),
				$parentId
			);
		} catch ( Throwable $e ) {
			Logger::error(
				'Price restore failed.',
				array(
					'product_id' => $productId,
					'error'      => $e->getMessage(),
				)
			);

			return new WriteResult( WriteResult::STATUS_FAILED, $e->getMessage() );
		}
	}

	/**
	 * Re-read a product's price fields straight from post meta after a save.
	 *
	 * Cheaper than readPrices( wc_get_product( $id ) ): no post/taxonomy
	 * hydration, no second trip through WPML/WCML's product-type filters -
	 * just the four meta keys WooCommerce's own CPT data store just wrote.
	 * Only valid right after a save(), where those keys are known to hold the
	 * normalised, authoritative values.
	 *
	 * @param int $productId Product or variation id.
	 */
	private function readWrittenPrices( int $productId ): ItemPrices {
		$regularRaw = get_post_meta( $productId, '_regular_price', true );
		$saleRaw    = get_post_meta( $productId, '_sale_price', true );
		$fromTs     = (int) get_post_meta( $productId, '_sale_price_dates_from', true );
		$toTs       = (int) get_post_meta( $productId, '_sale_price_dates_to', true );

		return new ItemPrices(
			( '' === $regularRaw || null === $regularRaw ) ? null : Decimal::fromString( (string) $regularRaw ),
			( '' === $saleRaw || null === $saleRaw ) ? null : Decimal::fromString( (string) $saleRaw ),
			$fromTs > 0 ? gmdate( Dates::FORMAT, $fromTs ) : null,
			$toTs > 0 ? gmdate( Dates::FORMAT, $toTs ) : null
		);
	}

	/**
	 * Read the current price state of a product.
	 *
	 * @param WC_Product|null $product Product.
	 */
	public function readPrices( ?WC_Product $product ): ItemPrices {
		if ( ! $product instanceof WC_Product ) {
			return new ItemPrices( null );
		}

		$regularRaw = $product->get_regular_price( 'edit' );
		$saleRaw    = $product->get_sale_price( 'edit' );
		$from       = $product->get_date_on_sale_from( 'edit' );
		$to         = $product->get_date_on_sale_to( 'edit' );

		return new ItemPrices(
			( '' === $regularRaw || null === $regularRaw ) ? null : Decimal::fromString( (string) $regularRaw ),
			( '' === $saleRaw || null === $saleRaw ) ? null : Decimal::fromString( (string) $saleRaw ),
			$from ? gmdate( Dates::FORMAT, $from->getTimestamp() ) : null,
			$to ? gmdate( Dates::FORMAT, $to->getTimestamp() ) : null
		);
	}
}
