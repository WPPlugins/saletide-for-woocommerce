<?php
/**
 * Scheduled-sale expiry.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Products;

use Saletide\Support\Logger;
use Throwable;
use WC_Cache_Helper;
use WC_Data_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Reverts products whose scheduled sale window has closed.
 *
 * Why this exists at all
 * ---------------------
 * In native-dates mode this plugin does not time anything itself: it writes
 * _sale_price_dates_to and hands the timing to WooCommerce, which queues one
 * wc_product_end_scheduled_sale action per product. On WooCommerce 11.0.1 that
 * action is a no-op for every variation it was queued for. Its handler bails on
 *
 *     if ( (float) $product->get_price( 'edit' ) === (float) $product->get_regular_price( 'edit' ) )
 *
 * and by the time the action runs the variation data store already hydrates the
 * in-memory price prop from the regular price, because the end date has passed.
 * So the guard is true, the handler returns, and the _price meta and the
 * wc_product_meta_lookup row it was supposed to rewrite keep the sale figure
 * forever. Observed on this store: 3346 actions completed, 0 prices reverted.
 *
 * A second gap sits underneath it. Only original-language products are queued -
 * WCML copies _sale_price_dates_to to the translations as meta, without going
 * through a product save, so wc_maybe_schedule_product_sale_events() never runs
 * for them and no action is ever created. Even a fixed core handler would leave
 * every translated variation discounted.
 *
 * What this does instead
 * ----------------------
 * The same work WooCommerce's own daily safety net does - and that net is the
 * reason the store recovers at all - but driven from the set of products that
 * are actually stale rather than from per-product actions, and without the two
 * costs that make the core path take hours on a catalogue this size:
 *
 *   1. Core calls $product->save() per product. By WooCommerce's own comment in
 *      wc_apply_sale_state_for_product(), that save does not even persist
 *      _price - it is not in meta_key_to_props, which is why core follows it
 *      with a direct update_post_meta(). So the save buys nothing here except
 *      firing every save hook on the site (on this install: WPML's media
 *      duplication scan, WCML's product sync, Woodmart's swatch cache) once per
 *      variation. Skipping it is safe precisely because the only prop that
 *      changes is price, and every hook it would fire is cache invalidation
 *      this class redoes anyway.
 *
 *   2. Core calls WC_Product_Variable::sync() once per variation. Variations
 *      average ~19 per parent here, so that is ~19 full resyncs of each parent.
 *      Collecting parents and syncing each once is the same trade already made
 *      in {@see VariableProductSync}.
 *
 * Measured on 19,177 stale variations across 1,035 parents: 2.1s for the price
 * meta, 2.1s for the lookup table, 136s for the parent resyncs - 142s total,
 * against roughly 2.3 hours for the per-product path.
 *
 * Detection is left to WooCommerce. get_ending_sales() is the same supported
 * data-store query core's daily net uses, so this class cannot disagree with
 * core about which products are stale, and it stays correct if the definition
 * of "ended" ever changes.
 *
 * Idempotent by construction: a product only appears in get_ending_sales() while
 * its _price still differs from its _regular_price, so a second pass over the
 * same catalogue matches nothing. That is what makes it safe both as a
 * campaign's scheduled end and as an unconditional daily sweep.
 */
final class SaleExpiryService {

	/**
	 * Rows per bulk statement.
	 *
	 * Large enough that the whole catalogue is a handful of queries, small
	 * enough to stay well inside max_allowed_packet on shared hosting.
	 */
	private const CHUNK = 2000;

	/**
	 * @var VariableProductSync
	 */
	private $sync;

	/**
	 * @param VariableProductSync $sync Parent resync helper.
	 */
	public function __construct( VariableProductSync $sync ) {
		$this->sync = $sync;
	}

	/**
	 * Revert every product whose sale window has closed.
	 *
	 * @return int Number of products reverted.
	 */
	public function expireEnded(): int {
		if ( ! class_exists( WC_Data_Store::class ) ) {
			return 0;
		}

		try {
			$ids = $this->staleProductIds();
		} catch ( Throwable $e ) {
			Logger::error( 'Sale expiry lookup failed.', array( 'error' => $e->getMessage() ) );

			return 0;
		}

		if ( array() === $ids ) {
			return 0;
		}

		$started = microtime( true );

		$this->revertPrices( $ids );
		$this->revertLookup( $ids );
		$parents = $this->resyncParents( $ids );
		$this->flushGlobalCaches();

		Logger::info(
			'Scheduled sales expired.',
			array(
				'products' => count( $ids ),
				'parents'  => $parents,
				'seconds'  => round( microtime( true ) - $started, 1 ),
			)
		);

		return count( $ids );
	}

	/**
	 * Products whose sale has ended but whose price still says otherwise.
	 *
	 * @return int[]
	 */
	private function staleProductIds(): array {
		$store = WC_Data_Store::load( 'product' );

		if ( ! $store->has_callable( 'get_ending_sales' ) ) {
			return array();
		}

		// @phpstan-ignore method.notFound (Guarded by has_callable() and called via __call() on the underlying data store.)
		$ids = $store->get_ending_sales();

		return is_array( $ids ) ? array_values( array_unique( array_map( 'intval', $ids ) ) ) : array();
	}

	/**
	 * Point _price back at _regular_price.
	 *
	 * @param int[] $ids Product ids.
	 */
	private function revertPrices( array $ids ): void {
		global $wpdb;

		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$in = implode( ',', array_map( 'intval', $chunk ) );

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $in is an int list built above; one bulk statement instead of one save per product is the point of this class.
			$wpdb->query(
				"UPDATE {$wpdb->postmeta} p
				 JOIN {$wpdb->postmeta} r ON r.post_id = p.post_id AND r.meta_key = '_regular_price'
				 SET p.meta_value = r.meta_value
				 WHERE p.meta_key = '_price' AND p.post_id IN ($in)"
			);
			// phpcs:enable

			// The rows above were written behind get_post_meta()'s back, so any
			// persistent object cache is now serving the pre-expiry price.
			foreach ( $chunk as $id ) {
				wp_cache_delete( (int) $id, 'post_meta' );
			}
		}
	}

	/**
	 * Bring the product lookup table back in line.
	 *
	 * The storefront reads min_price/max_price/onsale from here for catalogue
	 * display, the price filter and sorting, so leaving it stale keeps the sale
	 * badge on a product that is no longer discounted.
	 *
	 * Only the ids that carry sale dates are touched - variations and simple
	 * products. A variable parent's own row is derived from its children and is
	 * rebuilt by the resync pass instead.
	 *
	 * @param int[] $ids Product ids.
	 */
	private function revertLookup( array $ids ): void {
		global $wpdb;

		$table = $wpdb->prefix . 'wc_product_meta_lookup';

		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$in = implode( ',', array_map( 'intval', $chunk ) );

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $in is an int list built above; one bulk statement instead of one save per product is the point of this class.
			$wpdb->query(
				"UPDATE {$table} l
				 JOIN {$wpdb->postmeta} r ON r.post_id = l.product_id AND r.meta_key = '_regular_price'
				 SET l.min_price = r.meta_value, l.max_price = r.meta_value, l.onsale = 0
				 WHERE l.product_id IN ($in)"
			);
			// phpcs:enable
		}
	}

	/**
	 * Rebuild each affected variable parent once.
	 *
	 * Parents are collected across every language: the bulk statements above
	 * updated originals and translations alike, so each translated parent needs
	 * its own price range rebuilt too. That also means no WCML propagation pass
	 * is wanted here - there is nothing left to propagate, and asking WCML to
	 * copy prices per translation is exactly the per-product cost this class
	 * exists to avoid.
	 *
	 * @param int[] $ids Product ids.
	 * @return int Number of parents resynced.
	 */
	private function resyncParents( array $ids ): int {
		global $wpdb;

		$parents  = array();
		$children = array();

		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$in = implode( ',', array_map( 'intval', $chunk ) );

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $in is an int list built above; one bulk statement instead of one save per product is the point of this class.
			$rows = $wpdb->get_results(
				"SELECT ID, post_parent FROM {$wpdb->posts} WHERE ID IN ($in) AND post_parent > 0"
			);
			// phpcs:enable

			foreach ( (array) $rows as $row ) {
				$parents[ (int) $row->post_parent ] = true;
				$children[ (int) $row->ID ]         = true;
			}
		}

		$synced = 0;

		foreach ( array_keys( $parents ) as $parentId ) {
			if ( $this->sync->sync( $parentId ) ) {
				++$synced;
			}
		}

		// Simple products carry their own sale dates and have no parent whose
		// range needs rebuilding. Their _price and lookup row are already
		// correct, so all that is left is dropping the derived transients -
		// deliberately not syncSimple(), which would also run a WCML
		// propagation pass this class has no use for.
		foreach ( $ids as $id ) {
			if ( ! isset( $children[ (int) $id ] ) && function_exists( 'wc_delete_product_transients' ) ) {
				wc_delete_product_transients( (int) $id );
			}
		}

		return $synced;
	}

	/**
	 * Drop the catalogue-wide caches that outlive a single product.
	 */
	private function flushGlobalCaches(): void {
		delete_transient( 'wc_products_onsale' );

		if ( class_exists( WC_Cache_Helper::class ) ) {
			WC_Cache_Helper::get_transient_version( 'product', true );
		}

		if ( defined( 'LSCWP_V' ) ) {
			do_action( 'litespeed_purge_all' );
		}
	}
}
