<?php
/**
 * Variable product price resynchronisation.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Products;

use Saletide\Compatibility\WcmlAdapter;
use Saletide\Support\Logger;
use Throwable;
use WC_Product_Variable;

defined( 'ABSPATH' ) || exit;

/**
 * Rebuilds a variable product's derived price data after its variations change.
 *
 * Why this is not optional: a variable product does not store a price. It stores
 * _price_min/_price_max style derived data plus a wc_var_prices_* transient that
 * the storefront reads for "From EUR 19.99". Change a variation's sale price
 * without resyncing and the catalogue keeps advertising the old range until
 * something else happens to invalidate it.
 *
 * Why it is deferred to end-of-batch: WC_Product_Variable::sync() re-reads every
 * variation of the product. Calling it once per variation on a product with 40
 * variations is 40 full resyncs of the same product. Collecting parent ids and
 * flushing once per batch is the "batch cache invalidation intelligently"
 * requirement, and it is the difference between a campaign that finishes and one
 * that times out.
 */
final class VariableProductSync {

	/**
	 * Parent ids awaiting resync.
	 *
	 * @var array<int,true>
	 */
	private $pending = array();

	/**
	 * WCML adapter, when translations need to follow.
	 *
	 * @var WcmlAdapter|null
	 */
	private $wcml;

	/**
	 * @param WcmlAdapter|null $wcml WCML adapter.
	 */
	public function __construct( ?WcmlAdapter $wcml = null ) {
		$this->wcml = $wcml;
	}

	/**
	 * Queue a parent product for resync.
	 *
	 * @param int $parentId Parent product id.
	 */
	public function queue( int $parentId ): void {
		if ( $parentId > 0 ) {
			$this->pending[ $parentId ] = true;
		}
	}

	/**
	 * How many parents are waiting.
	 */
	public function pendingCount(): int {
		return count( $this->pending );
	}

	/**
	 * Resync every queued parent and clear the queue.
	 *
	 * @return int Number of products resynced.
	 */
	public function flush(): int {
		$ids           = array_keys( $this->pending );
		$this->pending = array();

		$synced = 0;

		foreach ( $ids as $parentId ) {
			if ( $this->sync( $parentId ) ) {
				++$synced;
			}

			$this->syncTranslations( $parentId );
		}

		return $synced;
	}

	/**
	 * Resync one variable product.
	 *
	 * @param int $parentId Parent product id.
	 * @return bool Whether the resync ran.
	 */
	public function sync( int $parentId ): bool {
		if ( $parentId <= 0 ) {
			return false;
		}

		try {
			// sync() recalculates the price range and persists it. It is the
			// supported entry point; the underlying data store methods are not
			// part of the public API.
			if ( class_exists( WC_Product_Variable::class ) ) {
				WC_Product_Variable::sync( $parentId );
			}

			// Clears wc_var_prices_*, wc_product_children and the rest of the
			// derived product transients for this product only. Deliberately
			// not a global cache flush.
			if ( function_exists( 'wc_delete_product_transients' ) ) {
				wc_delete_product_transients( $parentId );
			}

			return true;
		} catch ( Throwable $e ) {
			Logger::error(
				'Variable product resync failed.',
				array(
					'parent_id' => $parentId,
					'error'     => $e->getMessage(),
				)
			);

			return false;
		}
	}

	/**
	 * Clear the derived data for a simple product.
	 *
	 * @param int $productId Product id.
	 */
	public function syncSimple( int $productId ): void {
		if ( $productId > 0 ) {
			$this->purgeProductCaches( $productId );

			if ( function_exists( 'wc_delete_product_transients' ) ) {
				wc_delete_product_transients( $productId );
			}
		}

		$this->syncTranslations( $productId );
	}

	/**
	 * Purge page caches for a product.
	 *
	 * Campaigns write price meta directly, which no save_post fires, so
	 * full-page caches (LiteSpeed and friends) keep serving the previous
	 * prices until their TTL expires. These cache layers expose a purge action
	 * that plugins are expected to fire when data behind a page changes.
	 *
	 * @param int $productId Product id.
	 */
	private function purgeProductCaches( int $productId ): void {
		if ( $productId <= 0 ) {
			return;
		}

		if ( defined( 'LSCWP_V' ) ) {
			do_action( 'litespeed_purge_post', $productId );

			$permalink = get_permalink( $productId );
			if ( is_string( $permalink ) && '' !== $permalink ) {
				do_action( 'litespeed_purge_url', $permalink );
			}

			do_action( 'litespeed_purge_url', rest_url( 'wc/store/v1/products/' . $productId ) );
			do_action( 'litespeed_purge_rest' );
		}

		if ( function_exists( 'wp_cache_flush_group' ) ) {
			wp_cache_flush_group( 'wc_get_product_' . $productId );
		}
	}

	/**
	 * Ask WCML to propagate a product to its translations.
	 *
	 * WCML only synchronises prices from the original product on admin saves
	 * (post.php, quick/bulk edit). Background batch actions run outside that
	 * context, so translations silently keep the pre-campaign price until the
	 * next manual edit. Calling WCML's own sync_product_data() per product is
	 * the supported path: it copies the price fields and clears the
	 * translation's wc_var_prices transients itself.
	 *
	 * Every step is logged so a silent failure - WCML not reachable, no
	 * translations found, a sync that returned true but changed nothing - is
	 * visible in the plugin log instead of becoming an invisible staleness bug.
	 *
	 * @param int $productId Original product id.
	 * @return int Number of translations synchronised.
	 */
	private function syncTranslations( int $productId ): int {
		if ( ! $this->wcml instanceof WcmlAdapter || ! $this->wcml->canSyncTranslations() ) {
			Logger::warning(
				'WCML translation sync unavailable.',
				array(
					'product_id' => $productId,
					'reason'     => $this->wcml instanceof WcmlAdapter ? $this->wcml->describe() : 'no adapter',
				)
			);
			return 0;
		}

		$synced = 0;

		try {
			$translations = $this->wcml->translationsOf( $productId );

			if ( array() === $translations ) {
				Logger::warning(
					'WCML translation sync: no translations found.',
					array(
						'product_id'  => $productId,
						'diagnostics' => $this->wcml->translationDiagnostics( $productId ),
					)
				);
				return 0;
			}

			foreach ( $translations as $translationId => $language ) {
				$translationId = (int) $translationId;
				$ok            = $this->wcml->syncProductData( $productId, $translationId, (string) $language );

				if ( $ok ) {
					if ( function_exists( 'wc_delete_product_transients' ) ) {
						wc_delete_product_transients( $translationId );
					}

					$this->purgeProductCaches( $translationId );
					$this->purgeProductCaches( $productId );
				}

				Logger::info(
					'WCML translation synced.',
					array(
						'product_id'     => $productId,
						'translation_id' => $translationId,
						'language'       => $language,
						'ok'             => $ok,
						'sale_price'     => get_post_meta( $translationId, '_sale_price', true ),
						'price'          => get_post_meta( $translationId, '_price', true ),
						'variations'     => $this->firstVariationsPriceSnapshot( $translationId ),
					)
				);

				if ( $ok ) {
					++$synced;
				}
			}
		} catch ( Throwable $e ) {
			Logger::error(
				'WCML translation sync failed.',
				array(
					'product_id' => $productId,
					'error'      => $e->getMessage(),
				)
			);
		}

		return $synced;
	}

	/**
	 * Price snapshot of the first variations of a variable product.
	 *
	 * The parent product has no price fields of its own, so a "synced" parent
	 * proves nothing. This reads the actual variation metas the storefront
	 * displays, capped at a handful of rows to stay cheap.
	 *
	 * @param int $productId Translation product id.
	 * @return array<int,array<string,mixed>>
	 */
	private function firstVariationsPriceSnapshot( int $productId ): array {
		$variations = get_posts(
			array(
				'post_type'      => 'product_variation',
				'post_parent'    => $productId,
				'post_status'    => array( 'publish', 'private' ),
				'posts_per_page' => 40,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
			)
		);

		$out = array();
		foreach ( $variations as $variationId ) {
			$variationId = (int) $variationId;
			$out[]       = array(
				'variation_id' => $variationId,
				'sale_price'   => get_post_meta( $variationId, '_sale_price', true ),
				'price'        => get_post_meta( $variationId, '_price', true ),
				'regular'      => get_post_meta( $variationId, '_regular_price', true ),
				'duplicate_of' => get_post_meta( $variationId, '_wcml_duplicate_of_variation', true ),
			);
		}

		return $out;
	}
}
