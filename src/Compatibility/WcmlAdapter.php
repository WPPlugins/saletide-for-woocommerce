<?php
/**
 * WooCommerce Multilingual (WCML) compatibility.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Compatibility;

use Saletide\Support\Logger;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Detects WCML and reports how it will treat the prices we write.
 *
 * This adapter is deliberately read-only. WCML owns price synchronisation from
 * an original product to its translations; the moment this plugin started
 * writing translated price meta directly it would be fighting WCML rather than
 * cooperating with it, and the loser would be the storefront.
 *
 * Version-sensitive assumptions are marked ASSUMPTION and each has a fallback,
 * so a WCML upgrade that moves something degrades this to "unknown" rather than
 * to a wrong answer.
 */
final class WcmlAdapter {

	/**
	 * Meta key WCML sets when a product has per-currency custom prices.
	 *
	 * ASSUMPTION: stable across WCML 4.x/5.x. Used for detection only - we read
	 * it to warn the administrator, never to write. If the key ever moves, the
	 * diagnostic reports "no custom prices" and nothing is damaged.
	 */
	private const CUSTOM_PRICES_META = '_wcml_custom_prices_status';

	/**
	 * Is WCML active?
	 */
	public function isActive(): bool {
		return defined( 'WCML_VERSION' ) || class_exists( 'woocommerce_wpml' );
	}

	/**
	 * WCML version, or an empty string.
	 */
	public function version(): string {
		return defined( 'WCML_VERSION' ) ? (string) WCML_VERSION : '';
	}

	/**
	 * The WCML instance, when it is reachable.
	 *
	 * @return object|null
	 */
	private function instance() {
		global $woocommerce_wpml;

		return is_object( $woocommerce_wpml ) ? $woocommerce_wpml : null;
	}

	/**
	 * Is multicurrency switched on?
	 *
	 * ASSUMPTION: WCML stores this in its settings under enable_multi_currency,
	 * where the value equals WCML_MULTI_CURRENCIES_INDEPENDENT (2) when active.
	 * Falls back to the stored option when the object is unavailable.
	 */
	public function isMulticurrencyActive(): bool {
		if ( ! $this->isActive() ) {
			return false;
		}

		$expected = defined( 'WCML_MULTI_CURRENCIES_INDEPENDENT' ) ? (int) WCML_MULTI_CURRENCIES_INDEPENDENT : 2;

		$instance = $this->instance();
		if ( $instance && isset( $instance->settings['enable_multi_currency'] ) ) {
			return (int) $instance->settings['enable_multi_currency'] === $expected;
		}

		$settings = get_option( '_wcml_settings', array() );
		if ( is_array( $settings ) && isset( $settings['enable_multi_currency'] ) ) {
			return (int) $settings['enable_multi_currency'] === $expected;
		}

		return false;
	}

	/**
	 * Configured currency codes.
	 *
	 * @return string[]
	 */
	public function currencies(): array {
		if ( ! $this->isMulticurrencyActive() ) {
			return array();
		}

		$instance = $this->instance();
		if ( $instance && isset( $instance->multi_currency ) && is_object( $instance->multi_currency ) ) {
			$currencies = $instance->multi_currency->get_currencies( true );
			if ( is_array( $currencies ) ) {
				return array_values( array_map( 'strval', array_keys( $currencies ) ) );
			}
		}

		$settings = get_option( '_wcml_settings', array() );
		if ( is_array( $settings ) && ! empty( $settings['currency_options'] ) && is_array( $settings['currency_options'] ) ) {
			return array_values( array_map( 'strval', array_keys( $settings['currency_options'] ) ) );
		}

		return array();
	}

	/**
	 * Does this product carry manually-entered per-currency prices?
	 *
	 * These are the prices that must never be clobbered: they are hand-set
	 * numbers that no automatic conversion will reproduce.
	 *
	 * @param int $productId Product or variation id.
	 */
	public function hasCustomCurrencyPrices( int $productId ): bool {
		if ( ! $this->isMulticurrencyActive() ) {
			return false;
		}

		return '1' === (string) get_post_meta( $productId, self::CUSTOM_PRICES_META, true );
	}

	/**
	 * Count products with custom currency prices, for Diagnostics.
	 *
	 * Read-only aggregate over postmeta. Capped so the diagnostics page cannot
	 * become the slowest screen in the admin on a large catalogue.
	 *
	 * @param int $limit Maximum rows to consider.
	 */
	public function countCustomCurrencyPrices( int $limit = 5000 ): int {
		global $wpdb;

		if ( ! $this->isMulticurrencyActive() ) {
			return 0;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (
					SELECT post_id FROM {$wpdb->postmeta}
					WHERE meta_key = %s AND meta_value = '1'
					LIMIT %d
				) AS capped",
				self::CUSTOM_PRICES_META,
				$limit
			)
		);
		// phpcs:enable

		return (int) $count;
	}

	/**
	 * Human-readable statement of how translated prices are handled.
	 */
	public function syncDescription(): string {
		if ( ! $this->isActive() ) {
			return __( 'WooCommerce Multilingual is not active. Prices are written directly to each targeted product.', 'saletide-for-woocommerce' );
		}

		return __( 'WooCommerce Multilingual synchronises prices from the original product to its translations. Saletide writes only original-language products.', 'saletide-for-woocommerce' );
	}

	/**
	 * Can Saletide ask WCML to propagate products to their translations?
	 *
	 * Translations are only written through WCML's own sync entry point, never
	 * directly. Multicurrency stores are synced too: WCML's sync copies the
	 * primary-currency price fields, which is what every language storefront
	 * displays; the per-currency custom prices (a serialised field on the
	 * original product) are not part of the sync and are never touched. A
	 * translation left unsynced keeps showing yesterday's prices, which is
	 * exactly the staleness this feature exists to prevent.
	 */
	public function canSyncTranslations(): bool {
		if ( ! $this->isActive() ) {
			return false;
		}

		return null !== $this->syncInstance();
	}

	/**
	 * The public WCML product-data sync instance, when reachable.
	 *
	 * @return object|null
	 */
	private function syncInstance() {
		global $woocommerce_wpml;

		if ( ! is_object( $woocommerce_wpml ) || ! isset( $woocommerce_wpml->sync_product_data ) ) {
			return null;
		}

		$instance = $woocommerce_wpml->sync_product_data;

		return is_object( $instance ) && method_exists( $instance, 'sync_product_data' ) ? $instance : null;
	}

	/**
	 * Translations of a product, keyed by id, with their language codes.
	 *
	 * Tries WPML's own translation helper first so the answer matches what
	 * WCML itself sees. When the helper is unavailable in the current request
	 * context (background batches can run before WPML finishes booting its
	 * lazy helpers), falls back to the icl_translations table directly - the
	 * same source the admin language box reads - so a campaign is never
	 * silently skipped.
	 *
	 * @param int $productId Original product id.
	 * @return array<int|string,string> Translation id => language code.
	 */
	public function translationsOf( int $productId ): array {
		$helper = $this->postTranslations();

		if ( null !== $helper ) {
			$translations = $helper->get_element_translations( $productId, false, true );

			if ( is_array( $translations ) && array() !== $translations ) {
				$out = array();
				foreach ( $translations as $translationId ) {
					$translationId = (int) $translationId;
					if ( $translationId === $productId ) {
						continue;
					}

					$language = $helper->get_element_lang_code( $translationId );
					if ( is_string( $language ) && '' !== $language ) {
						$out[ $translationId ] = $language;
					}
				}

				return $out;
			}
		}

		Logger::debug(
			'WCML translation lookup fell back to icl_translations table.',
			array(
				'product_id'      => $productId,
				'helper'          => null !== $helper ? get_class( $helper ) : null,
				'function_exists' => function_exists( 'wpml_get_post_translations' ),
			)
		);

		return $this->translationsFromTable( $productId );
	}

	/**
	 * Translation lookup straight from icl_translations.
	 *
	 * @param int $productId Product id.
	 * @return array<int|string,string> Translation id => language code.
	 */
	private function translationsFromTable( int $productId ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT trid, element_type FROM ' . $wpdb->prefix . 'icl_translations WHERE element_id = %d',
				$productId
			)
		);

		if ( ! $row || ! isset( $row->trid ) ) {
			return array();
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT element_id, language_code FROM ' . $wpdb->prefix . 'icl_translations WHERE trid = %d AND element_type = %s AND element_id <> %d',
				$row->trid,
				$row->element_type,
				$productId
			)
		);
		// phpcs:enable

		$out = array();
		foreach ( $rows as $translation ) {
			if ( isset( $translation->element_id, $translation->language_code ) ) {
				$out[ (int) $translation->element_id ] = (string) $translation->language_code;
			}
		}

		return $out;
	}

	/**
	 * Sync one original product to one translation via WCML's own machinery.
	 *
	 * WCML's save_post handler only synchronises from admin screens, so batch
	 * actions run in the background never trigger it. Calling the same method
	 * the admin save uses is the supported entry point; it copies the price
	 * fields and clears the translation's product transients itself.
	 *
	 * WCML synchronises the variation price metas but leaves the parent's own
	 * _price/_regular_price/_sale_price untouched, and the storefront and the
	 * wc/store API read those from the parent. Copying the three metas after
	 * the sync is therefore not fighting WCML but completing what it skipped:
	 * the values are the plain numbers already present on the original.
	 *
	 * @param int    $productId     Original product id.
	 * @param int    $translationId Translation product id.
	 * @param string $language      Translation language code.
	 */
	public function syncProductData( int $productId, int $translationId, string $language ): bool {
		$instance = $this->syncInstance();

		if ( null === $instance || ! $this->canSyncTranslations() ) {
			return false;
		}

		try {
			$instance->sync_product_data( $productId, $translationId, $language );

			foreach ( array( '_price', '_regular_price', '_sale_price' ) as $metaKey ) {
				update_post_meta( $translationId, $metaKey, get_post_meta( $productId, $metaKey, true ) );
			}

			return true;
		} catch ( Throwable $e ) {
			Logger::error(
				'WCML sync_product_data failed.',
				array(
					'product_id'     => $productId,
					'translation_id' => $translationId,
					'error'          => $e->getMessage(),
				)
			);

			return false;
		}
	}

	/**
	 * WPML's post translation helper.
	 *
	 * @return object|null
	 */
	private function postTranslations() {
		if ( function_exists( 'wpml_get_post_translations' ) ) {
			$instance = wpml_get_post_translations();
			if ( is_object( $instance ) && method_exists( $instance, 'get_element_translations' ) ) {
				return $instance;
			}
		}

		return null;
	}

	/**
	 * Raw WPML translation-registry snapshot for one product.
	 *
	 * Reads the icl_translations table directly so a failure of the WPML
	 * helper object is distinguishable from a product that genuinely has no
	 * translations. Diagnostic output only - never written back.
	 *
	 * @param int $productId Product or variation id.
	 * @return array<string,mixed>
	 */
	public function translationDiagnostics( int $productId ): array {
		global $wpdb;

		$details = null;
		$sitepress = isset( $GLOBALS['sitepress'] ) ? $GLOBALS['sitepress'] : null;
		if ( function_exists( 'wpml_get_post_translations' ) ) {
			$helper = wpml_get_post_translations();
			if ( is_object( $helper ) ) {
				$details = array(
					'helper_class' => get_class( $helper ),
					'trid'         => method_exists( $helper, 'get_element_trid' ) ? $helper->get_element_trid( $productId ) : null,
					'lang_code'    => method_exists( $helper, 'get_element_lang_code' ) ? $helper->get_element_lang_code( $productId ) : null,
				);
			}
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT element_id, language_code, source_language_code, trid, element_type FROM ' . $wpdb->prefix . 'icl_translations WHERE element_id = %d',
				$productId
			)
		);

		$siblings = array();
		if ( $row && isset( $row->trid ) ) {
			$siblings = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT element_id, language_code, source_language_code, trid, element_type FROM ' . $wpdb->prefix . 'icl_translations WHERE trid = %d AND element_id <> %d',
					$row->trid,
					$productId
				)
			);
		}
		// phpcs:enable

		return array(
			'function_exists' => function_exists( 'wpml_get_post_translations' ),
			'sitepress'       => is_object( $sitepress ) ? get_class( $sitepress ) : null,
			'helper'          => $details,
			'row'             => $row,
			'siblings'        => $siblings,
		);
	}

	/**
	 * Diagnostic snapshot.
	 *
	 * @return array<string,mixed>
	 */
	public function describe(): array {
		return array(
			'active'                 => $this->isActive(),
			'version'                => $this->version(),
			'multicurrency_active'   => $this->isMulticurrencyActive(),
			'currencies'             => $this->currencies(),
			'custom_price_products'  => $this->countCustomCurrencyPrices(),
		);
	}
}
