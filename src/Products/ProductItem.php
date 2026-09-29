<?php
/**
 * A single price-bearing item.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Products;

use Saletide\Pricing\ItemPrices;

defined( 'ABSPATH' ) || exit;

/**
 * The unit a campaign actually operates on.
 *
 * For a simple product that is the product. For a variable product it is each
 * child variation - never the parent, which has no price of its own, only a
 * derived range. Treating the parent as price-bearing is the single most common
 * way bulk price tools quietly fail to discount a variable catalogue.
 */
final class ProductItem {

	public const TYPE_SIMPLE    = 'simple';
	public const TYPE_VARIATION = 'variation';

	/**
	 * @var int
	 */
	private $productId;

	/**
	 * @var int
	 */
	private $parentId;

	/**
	 * @var string
	 */
	private $type;

	/**
	 * @var string
	 */
	private $name;

	/**
	 * @var string
	 */
	private $parentName;

	/**
	 * @var string
	 */
	private $sku;

	/**
	 * @var string
	 */
	private $attributes;

	/**
	 * @var ItemPrices
	 */
	private $prices;

	/**
	 * @var array<string,mixed>
	 */
	private $wpml;

	/**
	 * @var bool
	 */
	private $hasCustomCurrencyPrices;

	/**
	 * @var string
	 */
	private $stockStatus;

	/**
	 * @param int                 $productId               Product or variation id.
	 * @param int                 $parentId                Parent id, 0 for simple products.
	 * @param string              $type                    TYPE_* constant.
	 * @param string              $name                    Display name.
	 * @param string              $parentName              Parent product name.
	 * @param string              $sku                     SKU.
	 * @param string              $attributes              Variation attribute summary.
	 * @param ItemPrices          $prices                  Current prices.
	 * @param array<string,mixed> $wpml                    WPML descriptor.
	 * @param bool                $hasCustomCurrencyPrices WCML custom price flag.
	 * @param string              $stockStatus             Stock status.
	 */
	public function __construct(
		int $productId,
		int $parentId,
		string $type,
		string $name,
		string $parentName,
		string $sku,
		string $attributes,
		ItemPrices $prices,
		array $wpml = array(),
		bool $hasCustomCurrencyPrices = false,
		string $stockStatus = ''
	) {
		$this->productId               = $productId;
		$this->parentId                = $parentId;
		$this->type                    = $type;
		$this->name                    = $name;
		$this->parentName              = $parentName;
		$this->sku                     = $sku;
		$this->attributes              = $attributes;
		$this->prices                  = $prices;
		$this->wpml                    = $wpml;
		$this->hasCustomCurrencyPrices = $hasCustomCurrencyPrices;
		$this->stockStatus             = $stockStatus;
	}

	public function productId(): int {
		return $this->productId;
	}

	public function parentId(): int {
		return $this->parentId;
	}

	public function type(): string {
		return $this->type;
	}

	public function isVariation(): bool {
		return self::TYPE_VARIATION === $this->type;
	}

	public function name(): string {
		return $this->name;
	}

	public function parentName(): string {
		return '' !== $this->parentName ? $this->parentName : $this->name;
	}

	public function sku(): string {
		return $this->sku;
	}

	public function attributes(): string {
		return $this->attributes;
	}

	public function prices(): ItemPrices {
		return $this->prices;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function wpml(): array {
		return $this->wpml;
	}

	public function hasCustomCurrencyPrices(): bool {
		return $this->hasCustomCurrencyPrices;
	}

	public function stockStatus(): string {
		return $this->stockStatus;
	}

	/**
	 * The id whose override applies at parent level.
	 *
	 * For a variation that is its parent product; for a simple product it is
	 * the product itself, so a "product override" means the same thing in both
	 * cases and the resolver needs no special case.
	 */
	public function overrideParentId(): int {
		return $this->isVariation() ? $this->parentId : $this->productId;
	}
}
