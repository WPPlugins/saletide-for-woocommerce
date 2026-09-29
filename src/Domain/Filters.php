<?php
/**
 * Product targeting filters.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Domain;

/**
 * Everything that decides which products a campaign touches.
 *
 * Sanitised on construction so a tampered POST body cannot smuggle values into
 * a query. All list properties are arrays of ints or of validated enum strings.
 */
final class Filters {

	public const SCOPE_ALL      = 'all';
	public const SCOPE_FILTERED = 'filtered';

	public const CATEGORY_MATCH_ANY = 'any';
	public const CATEGORY_MATCH_ALL = 'all';

	public const SALE_STATE_ALL     = 'all';
	public const SALE_STATE_ON_SALE = 'on_sale';
	public const SALE_STATE_NOT_ON_SALE = 'not_on_sale';

	/**
	 * @var array<string,mixed>
	 */
	private $data;

	/**
	 * @param array<string,mixed> $data Raw filter data.
	 */
	public function __construct( array $data = array() ) {
		$this->data = self::sanitize( $data );
	}

	/**
	 * @param array $data Raw data.
	 */
	public static function fromArray( array $data ): self {
		return new self( $data );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toArray(): array {
		return $this->data;
	}

	/**
	 * Read a filter value.
	 *
	 * @param string $key     Filter key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public function get( string $key, $default = null ) {
		return array_key_exists( $key, $this->data ) ? $this->data[ $key ] : $default;
	}

	public function scope(): string {
		return (string) $this->get( 'scope', self::SCOPE_ALL );
	}

	public function isAllProducts(): bool {
		return self::SCOPE_ALL === $this->scope();
	}

	/**
	 * Defaults merged with sanitised input.
	 *
	 * @param array<string,mixed> $data Raw input.
	 * @return array<string,mixed>
	 */
	private static function sanitize( array $data ): array {
		$intList = static function ( $value ): array {
			if ( is_string( $value ) ) {
				$value = preg_split( '/[\s,]+/', $value ) ?: array();
			}
			if ( ! is_array( $value ) ) {
				return array();
			}
			$out = array();
			foreach ( $value as $item ) {
				$id = (int) $item;
				if ( $id > 0 ) {
					$out[] = $id;
				}
			}
			return array_values( array_unique( $out ) );
		};

		$enumList = static function ( $value, array $allowed ): array {
			if ( ! is_array( $value ) ) {
				$value = ( null === $value || '' === $value ) ? array() : array( $value );
			}
			$out = array();
			foreach ( $value as $item ) {
				$item = is_string( $item ) ? strtolower( trim( $item ) ) : '';
				if ( in_array( $item, $allowed, true ) ) {
					$out[] = $item;
				}
			}
			return array_values( array_unique( $out ) );
		};

		$text = static function ( $value ): string {
			return is_string( $value ) ? trim( $value ) : '';
		};

		$scope = isset( $data['scope'] ) && self::SCOPE_FILTERED === $data['scope']
			? self::SCOPE_FILTERED
			: self::SCOPE_ALL;

		$categoryMatch = isset( $data['category_match'] ) && self::CATEGORY_MATCH_ALL === $data['category_match']
			? self::CATEGORY_MATCH_ALL
			: self::CATEGORY_MATCH_ANY;

		$saleState = isset( $data['sale_state'] ) && in_array(
			$data['sale_state'],
			array( self::SALE_STATE_ON_SALE, self::SALE_STATE_NOT_ON_SALE ),
			true
		) ? (string) $data['sale_state'] : self::SALE_STATE_ALL;

		return array(
			'scope'              => $scope,
			'product_ids'        => $intList( $data['product_ids'] ?? array() ),
			'category_ids'       => $intList( $data['category_ids'] ?? array() ),
			'include_children'   => ! empty( $data['include_children'] ),
			'category_match'     => $categoryMatch,
			'tag_ids'            => $intList( $data['tag_ids'] ?? array() ),
			'product_types'      => $enumList( $data['product_types'] ?? array(), array( 'simple', 'variable' ) ),
			'stock_status'       => $enumList( $data['stock_status'] ?? array(), array( 'instock', 'outofstock', 'onbackorder' ) ),
			'sale_state'         => $saleState,
			'price_min'          => $text( $data['price_min'] ?? '' ),
			'price_max'          => $text( $data['price_max'] ?? '' ),
			'search'             => $text( $data['search'] ?? '' ),
			'sku'                => $text( $data['sku'] ?? '' ),
			'include_ids'        => $intList( $data['include_ids'] ?? array() ),
			'exclude_ids'        => $intList( $data['exclude_ids'] ?? array() ),
			'include_variations' => $intList( $data['include_variations'] ?? array() ),
			'exclude_variations' => $intList( $data['exclude_variations'] ?? array() ),
		);
	}

	/**
	 * A short human summary for the history table.
	 */
	public function describe(): string {
		if ( $this->isAllProducts() ) {
			return __( 'All products', 'saletide-for-woocommerce' );
		}

		$parts = array();

		$counts = array(
			/* translators: %s: number of products. */
			'product_ids'  => _n_noop( '%s selected product', '%s selected products', 'saletide-for-woocommerce' ),
			/* translators: %s: number of categories. */
			'category_ids' => _n_noop( '%s category', '%s categories', 'saletide-for-woocommerce' ),
			/* translators: %s: number of tags. */
			'tag_ids'      => _n_noop( '%s tag', '%s tags', 'saletide-for-woocommerce' ),
			/* translators: %s: number of product IDs. */
			'include_ids'  => _n_noop( '%s included ID', '%s included IDs', 'saletide-for-woocommerce' ),
			/* translators: %s: number of product IDs. */
			'exclude_ids'  => _n_noop( '%s excluded ID', '%s excluded IDs', 'saletide-for-woocommerce' ),
		);

		foreach ( $counts as $key => $nooped ) {
			$count = count( (array) $this->get( $key, array() ) );
			if ( $count > 0 ) {
				$parts[] = sprintf( translate_nooped_plural( $nooped, $count, 'saletide-for-woocommerce' ), number_format_i18n( $count ) );
			}
		}

		$types = (array) $this->get( 'product_types', array() );
		if ( $types ) {
			$parts[] = implode( ' + ', $types );
		}

		if ( '' !== $this->get( 'search', '' ) ) {
			/* translators: %s: search term. */
			$parts[] = sprintf( __( 'search "%s"', 'saletide-for-woocommerce' ), $this->get( 'search', '' ) );
		}
		if ( '' !== $this->get( 'sku', '' ) ) {
			/* translators: %s: SKU fragment. */
			$parts[] = sprintf( __( 'SKU "%s"', 'saletide-for-woocommerce' ), $this->get( 'sku', '' ) );
		}

		if ( self::SALE_STATE_ON_SALE === $this->get( 'sale_state' ) ) {
			$parts[] = __( 'currently on sale', 'saletide-for-woocommerce' );
		} elseif ( self::SALE_STATE_NOT_ON_SALE === $this->get( 'sale_state' ) ) {
			$parts[] = __( 'not on sale', 'saletide-for-woocommerce' );
		}

		return $parts ? implode( ', ', $parts ) : __( 'Filtered selection', 'saletide-for-woocommerce' );
	}
}
