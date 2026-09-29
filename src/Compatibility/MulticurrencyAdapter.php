<?php
/**
 * Multicurrency guard rails.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Compatibility;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps v1 firmly in the store's base currency.
 *
 * Language is not currency. A store can be multilingual with one currency, or
 * single-language with five. This adapter exists so the two concepts never get
 * conflated in the pricing path, and so that secondary-currency support can be
 * added later behind the same seam without touching the calculator.
 *
 * v1 behaviour: write base-currency regular/sale prices only, and warn loudly
 * when an item carries hand-set secondary-currency prices that automatic
 * conversion will not reproduce.
 */
final class MulticurrencyAdapter {

	/**
	 * @var WcmlAdapter
	 */
	private $wcml;

	/**
	 * @param WcmlAdapter $wcml WCML adapter.
	 */
	public function __construct( WcmlAdapter $wcml ) {
		$this->wcml = $wcml;
	}

	/**
	 * The store's base currency code.
	 */
	public function baseCurrency(): string {
		return function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
	}

	/**
	 * Currency decimal places.
	 */
	public function decimals(): int {
		return function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
	}

	/**
	 * Currency symbol, for UI labels.
	 */
	public function symbol(): string {
		if ( ! function_exists( 'get_woocommerce_currency_symbol' ) ) {
			return '';
		}

		return html_entity_decode( (string) get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Are secondary currencies in play?
	 */
	public function hasSecondaryCurrencies(): bool {
		return count( $this->wcml->currencies() ) > 1;
	}

	/**
	 * Should this item carry a "custom currency prices" warning?
	 *
	 * @param int $productId Product or variation id.
	 */
	public function warnsFor( int $productId ): bool {
		return $this->wcml->hasCustomCurrencyPrices( $productId );
	}

	/**
	 * The warning text shown against such an item.
	 */
	public function warningText(): string {
		return __( 'This item has custom prices in secondary currencies. Saletide changes the base-currency price only; the custom currency prices are left untouched and will no longer match.', 'saletide-for-woocommerce' );
	}

	/**
	 * Store-wide notice for the campaign screens, or an empty string.
	 */
	public function storeNotice(): string {
		if ( ! $this->wcml->isMulticurrencyActive() ) {
			return '';
		}

		$count = $this->wcml->countCustomCurrencyPrices();

		if ( 0 === $count ) {
			return sprintf(
				/* translators: %s: base currency code. */
				__( 'WCML multicurrency is active. Saletide updates the base currency (%s) only; other currencies follow your WCML conversion settings.', 'saletide-for-woocommerce' ),
				$this->baseCurrency()
			);
		}

		return sprintf(
			/* translators: 1: number of products, 2: base currency code. */
			_n(
				'WCML multicurrency is active and %1$d product has custom secondary-currency prices. Saletide updates the base currency (%2$s) only and will not modify those custom prices.',
				'WCML multicurrency is active and %1$d products have custom secondary-currency prices. Saletide updates the base currency (%2$s) only and will not modify those custom prices.',
				$count,
				'saletide-for-woocommerce'
			),
			$count,
			$this->baseCurrency()
		);
	}
}
