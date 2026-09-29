<?php
/**
 * Product discovery.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Products;

use Saletide\Compatibility\MulticurrencyAdapter;
use Saletide\Compatibility\WpmlAdapter;
use Saletide\Domain\Filters;
use Saletide\Pricing\ItemPrices;
use Saletide\Support\Decimal;
use WC_Product;
use WC_Product_Variation;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the products a campaign targets and expands them into price-bearing items.
 *
 * Two-stage on purpose:
 *
 *   1. parentPage()  - a paginated ID-only query for matching parent products.
 *   2. expand()      - turns one page of parent IDs into ProductItem objects.
 *
 * Nothing ever loads the whole catalogue. Preview walks one page; the campaign
 * builder walks pages in background batches. Both use the same two calls, so
 * what preview shows and what execution snapshots cannot drift apart.
 *
 * Filters that depend on per-variation data (price range, sale state) are
 * applied during expansion rather than in the SQL query. A variable parent's
 * _price meta is the *minimum* across its variations, so filtering parents on
 * it would drop products that have perfectly matching variations inside.
 * Correctness wins; the scan is paginated either way.
 */
final class ProductQuery {

	/**
	 * @var WpmlAdapter
	 */
	private $wpml;

	/**
	 * @var MulticurrencyAdapter
	 */
	private $currency;

	/**
	 * Product types this plugin will price.
	 *
	 * Grouped, external and subscription products are skipped by design: their
	 * price semantics are not WooCommerce's simple regular/sale pair, and
	 * guessing at them is how a bulk tool breaks a catalogue.
	 *
	 * @var string[]
	 */
	private const SUPPORTED_TYPES = array( 'simple', 'variable' );

	/**
	 * @param WpmlAdapter          $wpml     WPML adapter.
	 * @param MulticurrencyAdapter $currency Currency adapter.
	 */
	public function __construct( WpmlAdapter $wpml, MulticurrencyAdapter $currency ) {
		$this->wpml     = $wpml;
		$this->currency = $currency;
	}

	/**
	 * One page of matching parent product IDs.
	 *
	 * @param Filters $filters Targeting.
	 * @param int     $page    1-based page number.
	 * @param int     $perPage Products per page.
	 * @return array{ids:int[],total:int,pages:int}
	 */
	public function parentPage( Filters $filters, int $page = 1, int $perPage = 20 ): array {
		$page    = max( 1, $page );
		$perPage = max( 1, min( 500, $perPage ) );

		$run = function () use ( $filters, $page, $perPage ): array {
			$args = $this->buildQueryArgs( $filters );

			$args['posts_per_page'] = $perPage;
			$args['paged']          = $page;

			$query = new \WP_Query( $args );

			$ids = array_map( 'intval', (array) $query->posts );

			// Keep originals only. WPML returns one language at a time, but a
			// product translated back into the default language would still
			// appear here; the source-language test is what actually excludes it.
			$ids = $this->keepOriginals( $ids );

			return array(
				'ids'   => $ids,
				'total' => (int) $query->found_posts,
				'pages' => (int) $query->max_num_pages,
			);
		};

		return $this->wpml->inDefaultLanguage( $run );
	}

	/**
	 * Total number of matching parent products.
	 *
	 * @param Filters $filters Targeting.
	 */
	public function countParents( Filters $filters ): int {
		$page = $this->parentPage( $filters, 1, 1 );

		return $page['total'];
	}

	/**
	 * Expand parent product IDs into price-bearing items.
	 *
	 * An applied campaign that is being edited passes the prices its items had
	 * before it ran as $basePrices. Those items are then filtered and priced
	 * from where they started, not from the campaign's own sale price - which
	 * would make the edit discount an already-discounted price.
	 *
	 * @param int[]                 $parentIds  Parent product IDs.
	 * @param Filters               $filters    Targeting, for item-level filters.
	 * @param array<int,ItemPrices> $basePrices Product id => prices to use instead of the current ones.
	 * @return ProductItem[]
	 */
	public function expand( array $parentIds, Filters $filters, array $basePrices = array() ): array {
		$parentIds = array_values( array_filter( array_map( 'intval', $parentIds ) ) );

		if ( array() === $parentIds ) {
			return array();
		}

		$childMap = $this->childrenOf( $parentIds );

		// Warm the post and meta caches in two queries instead of one per item.
		$allIds = $parentIds;
		foreach ( $childMap as $children ) {
			$allIds = array_merge( $allIds, $children );
		}
		$allIds = array_values( array_unique( $allIds ) );

		_prime_post_caches( $allIds, false, true );

		$items = array();

		foreach ( $parentIds as $parentId ) {
			$product = wc_get_product( $parentId );

			if ( ! $product instanceof WC_Product ) {
				continue;
			}

			if ( ! in_array( $product->get_type(), self::SUPPORTED_TYPES, true ) ) {
				continue;
			}

			$wpmlInfo = $this->wpml->describe( $parentId );

			if ( $product->is_type( 'variable' ) ) {
				foreach ( $childMap[ $parentId ] ?? array() as $childId ) {
					$item = $this->buildVariationItem( $childId, $product, $wpmlInfo, $filters, $basePrices[ $childId ] ?? null );
					if ( $item instanceof ProductItem ) {
						$items[] = $item;
					}
				}
				continue;
			}

			$item = $this->buildSimpleItem( $product, $wpmlInfo, $filters, $basePrices[ $parentId ] ?? null );
			if ( $item instanceof ProductItem ) {
				$items[] = $item;
			}
		}

		return $items;
	}

	/**
	 * Build a ProductItem for a simple product.
	 *
	 * @param WC_Product          $product  Product.
	 * @param array<string,mixed> $wpmlInfo WPML descriptor.
	 * @param Filters             $filters  Targeting.
	 * @param ItemPrices|null     $base     Prices to use instead of the current ones.
	 */
	private function buildSimpleItem( WC_Product $product, array $wpmlInfo, Filters $filters, ?ItemPrices $base = null ): ?ProductItem {
		$id = $product->get_id();

		if ( in_array( $id, (array) $filters->get( 'exclude_ids', array() ), true ) ) {
			return null;
		}

		$prices = $base ?? $this->readPrices( $product );

		if ( ! $this->passesItemFilters( $prices, $product->get_stock_status(), $filters ) ) {
			return null;
		}

		return new ProductItem(
			$id,
			0,
			ProductItem::TYPE_SIMPLE,
			$product->get_name(),
			$product->get_name(),
			(string) $product->get_sku(),
			'',
			$prices,
			$wpmlInfo,
			$this->currency->warnsFor( $id ),
			(string) $product->get_stock_status()
		);
	}

	/**
	 * Build a ProductItem for one variation.
	 *
	 * @param int                 $variationId Variation id.
	 * @param WC_Product          $parent      Parent product.
	 * @param array<string,mixed> $wpmlInfo    Parent WPML descriptor.
	 * @param Filters             $filters     Targeting.
	 * @param ItemPrices|null     $base        Prices to use instead of the current ones.
	 */
	private function buildVariationItem( int $variationId, WC_Product $parent, array $wpmlInfo, Filters $filters, ?ItemPrices $base = null ): ?ProductItem {
		if ( in_array( $variationId, (array) $filters->get( 'exclude_variations', array() ), true ) ) {
			return null;
		}
		if ( in_array( $variationId, (array) $filters->get( 'exclude_ids', array() ), true ) ) {
			return null;
		}

		$includeVariations = (array) $filters->get( 'include_variations', array() );
		if ( array() !== $includeVariations && ! in_array( $variationId, $includeVariations, true ) ) {
			return null;
		}

		$variation = wc_get_product( $variationId );

		if ( ! $variation instanceof WC_Product_Variation ) {
			return null;
		}

		$prices = $base ?? $this->readPrices( $variation );

		if ( ! $this->passesItemFilters( $prices, $variation->get_stock_status(), $filters ) ) {
			return null;
		}

		return new ProductItem(
			$variationId,
			$parent->get_id(),
			ProductItem::TYPE_VARIATION,
			$variation->get_name(),
			$parent->get_name(),
			(string) $variation->get_sku(),
			$this->describeAttributes( $variation ),
			$prices,
			$wpmlInfo,
			$this->currency->warnsFor( $variationId ),
			(string) $variation->get_stock_status()
		);
	}

	/**
	 * Read the current price state through WooCommerce CRUD.
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public function readPrices( WC_Product $product ): ItemPrices {
		$regularRaw = $product->get_regular_price( 'edit' );
		$saleRaw    = $product->get_sale_price( 'edit' );

		$from = $product->get_date_on_sale_from( 'edit' );
		$to   = $product->get_date_on_sale_to( 'edit' );

		return new ItemPrices(
			( '' === $regularRaw || null === $regularRaw ) ? null : Decimal::fromString( (string) $regularRaw ),
			( '' === $saleRaw || null === $saleRaw ) ? null : Decimal::fromString( (string) $saleRaw ),
			$from ? gmdate( 'Y-m-d H:i:s', $from->getTimestamp() ) : null,
			$to ? gmdate( 'Y-m-d H:i:s', $to->getTimestamp() ) : null
		);
	}

	/**
	 * Apply the filters that need per-item price data.
	 *
	 * @param ItemPrices $prices      Current prices.
	 * @param string     $stockStatus Stock status.
	 * @param Filters    $filters     Targeting.
	 */
	private function passesItemFilters( ItemPrices $prices, string $stockStatus, Filters $filters ): bool {
		$stockFilter = (array) $filters->get( 'stock_status', array() );
		if ( array() !== $stockFilter && ! in_array( $stockStatus, $stockFilter, true ) ) {
			return false;
		}

		$saleState = (string) $filters->get( 'sale_state', Filters::SALE_STATE_ALL );
		if ( Filters::SALE_STATE_ON_SALE === $saleState && ! $prices->hasSale() ) {
			return false;
		}
		if ( Filters::SALE_STATE_NOT_ON_SALE === $saleState && $prices->hasSale() ) {
			return false;
		}

		$regular = $prices->regular();

		$min = Decimal::fromString( (string) $filters->get( 'price_min', '' ) );
		if ( $min instanceof Decimal ) {
			if ( ! $regular instanceof Decimal || $regular->lt( $min ) ) {
				return false;
			}
		}

		$max = Decimal::fromString( (string) $filters->get( 'price_max', '' ) );
		if ( $max instanceof Decimal ) {
			if ( ! $regular instanceof Decimal || $regular->gt( $max ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Human-readable variation attributes, e.g. "Size: XL, Colour: Black".
	 *
	 * @param WC_Product_Variation $variation Variation.
	 */
	private function describeAttributes( WC_Product_Variation $variation ): string {
		$parts = array();

		foreach ( $variation->get_variation_attributes() as $key => $value ) {
			$taxonomy = str_replace( 'attribute_', '', $key );
			$label    = wc_attribute_label( $taxonomy );

			if ( '' === $value ) {
				/* translators: %s: attribute name. */
				$parts[] = sprintf( __( 'Any %s', 'saletide-for-woocommerce' ), $label );
				continue;
			}

			$term = taxonomy_exists( $taxonomy ) ? get_term_by( 'slug', $value, $taxonomy ) : null;
			$name = ( $term && ! is_wp_error( $term ) ) ? $term->name : $value;

			$parts[] = $label . ': ' . $name;
		}

		return implode( ', ', $parts );
	}

	/**
	 * Published variation IDs for a set of parents, in one query.
	 *
	 * A read-only lookup against wp_posts. get_children() per parent would be
	 * one query per product; this is one query per page.
	 *
	 * @param int[] $parentIds Parent product IDs.
	 * @return array<int,int[]> Parent id => variation ids.
	 */
	private function childrenOf( array $parentIds ): array {
		global $wpdb;

		if ( array() === $parentIds ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $parentIds ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the %d list is built to match the id arrays passed.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_parent FROM {$wpdb->posts}
				 WHERE post_type = 'product_variation'
				   AND post_status IN ( 'publish', 'private' )
				   AND post_parent IN ( {$placeholders} )
				 ORDER BY post_parent ASC, menu_order ASC, ID ASC",
				...$parentIds
			)
		);
		// phpcs:enable

		$map = array();
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row->post_parent ][] = (int) $row->ID;
		}

		return $map;
	}

	/**
	 * Drop translated duplicates from a list of IDs.
	 *
	 * @param int[] $ids Product IDs.
	 * @return int[]
	 */
	private function keepOriginals( array $ids ): array {
		if ( ! $this->wpml->isActive() ) {
			return $ids;
		}

		return array_values(
			array_filter(
				$ids,
				function ( int $id ): bool {
					return $this->wpml->isOriginal( $id );
				}
			)
		);
	}

	/**
	 * Translate filters into WP_Query arguments.
	 *
	 * @param Filters $filters Targeting.
	 * @return array<string,mixed>
	 */
	private function buildQueryArgs( Filters $filters ): array {
		$args = array(
			'post_type'              => 'product',
			'post_status'            => array( 'publish', 'private' ),
			'fields'                 => 'ids',
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'ignore_sticky_posts'    => true,
			'no_found_rows'          => false,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'suppress_filters'       => false,
		);

		$taxQuery  = array();
		$metaQuery = array();

		if ( ! $filters->isAllProducts() ) {
			$categoryIds = (array) $filters->get( 'category_ids', array() );
			if ( array() !== $categoryIds ) {
				$taxQuery[] = array(
					'taxonomy'         => 'product_cat',
					'field'            => 'term_id',
					'terms'            => $categoryIds,
					'operator'         => Filters::CATEGORY_MATCH_ALL === $filters->get( 'category_match' ) ? 'AND' : 'IN',
					'include_children' => (bool) $filters->get( 'include_children', true ),
				);
			}

			$tagIds = (array) $filters->get( 'tag_ids', array() );
			if ( array() !== $tagIds ) {
				$taxQuery[] = array(
					'taxonomy' => 'product_tag',
					'field'    => 'term_id',
					'terms'    => $tagIds,
					'operator' => 'IN',
				);
			}

			$types = (array) $filters->get( 'product_types', array() );
			if ( array() !== $types ) {
				$taxQuery[] = array(
					'taxonomy' => 'product_type',
					'field'    => 'slug',
					'terms'    => $types,
					'operator' => 'IN',
				);
			}

			$sku = (string) $filters->get( 'sku', '' );
			if ( '' !== $sku ) {
				global $wpdb;
				$metaQuery[] = array(
					'key'     => '_sku',
					'value'   => $wpdb->esc_like( $sku ),
					'compare' => 'LIKE',
				);
			}

			$search = (string) $filters->get( 'search', '' );
			if ( '' !== $search ) {
				$args['s'] = $search;
			}

			$explicit = array_merge(
				(array) $filters->get( 'product_ids', array() ),
				(array) $filters->get( 'include_ids', array() )
			);
			$explicit = array_values( array_unique( array_map( 'intval', $explicit ) ) );

			if ( array() !== $explicit ) {
				$args['post__in'] = $explicit;
			}
		}

		// Type restriction always applies: never let an unsupported product type
		// into the pipeline, even under "all products".
		if ( array() === array_filter(
			$taxQuery,
			static function ( $clause ): bool {
				return isset( $clause['taxonomy'] ) && 'product_type' === $clause['taxonomy'];
			}
		) ) {
			$taxQuery[] = array(
				'taxonomy' => 'product_type',
				'field'    => 'slug',
				'terms'    => self::SUPPORTED_TYPES,
				'operator' => 'IN',
			);
		}

		$excluded = (array) $filters->get( 'exclude_ids', array() );
		if ( array() !== $excluded ) {
			$args['post__not_in'] = $excluded; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- only set when the administrator excludes IDs; the query is paginated either way.
		}

		if ( count( $taxQuery ) > 1 ) {
			$taxQuery['relation'] = 'AND';
		}
		if ( array() !== $taxQuery ) {
			$args['tax_query'] = $taxQuery; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query, PluginCheck.Security.DirectDB.UnescapedDBParameter
		}
		if ( array() !== $metaQuery ) {
			$args['meta_query'] = $metaQuery; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query, PluginCheck.Security.DirectDB.UnescapedDBParameter
		}

		/**
		 * Filter the product query arguments.
		 *
		 * @param array   $args    WP_Query arguments.
		 * @param Filters $filters Campaign filters.
		 */
		return (array) apply_filters( 'saletide_product_query_args', $args, $filters );
	}
}
