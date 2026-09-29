<?php
/**
 * WPML compatibility.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Compatibility;

defined( 'ABSPATH' ) || exit;

// The wpml_* hooks this adapter calls are WPML's own public API, not hooks
// this plugin defines, so they cannot carry this plugin's prefix.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

/**
 * Everything this plugin knows about WPML, in one place.
 *
 * The problem this solves
 * ----------------------
 * With WPML active, a product translated into four languages is four posts in
 * wp_posts. A naive "all products" query returns all four. Applying -20% to all
 * four is not four discounts on four products - WCML then syncs the original's
 * price down to its translations, so the translated posts get discounted twice
 * or fight with the sync. Either way the storefront shows the wrong number.
 *
 * The strategy
 * ------------
 * Operate on original-language products only, and let WCML propagate. An
 * "original" is a post whose WPML element details report no source language: it
 * was authored, not translated. That test is authoritative regardless of which
 * language happens to be the site default, and it survives an admin translating
 * a product back into the default language.
 *
 * Only official WPML filters are used - no reads of icl_translations. The
 * filters used here are documented public API:
 *
 *   wpml_default_language           - default language code
 *   wpml_current_language           - active language code
 *   wpml_active_languages           - all configured languages
 *   wpml_element_language_details   - language + source language + trid for a post
 *   wpml_element_trid               - translation group id
 *   wpml_get_element_translations   - every translation in a group
 *   wpml_object_id                  - map an id into another language
 *   wpml_switch_language (action)   - change the query language
 */
final class WpmlAdapter {

	public const MODE_ORIGINAL_ONLY = 'original_only';
	public const MODE_DIAGNOSTIC    = 'diagnostic';

	/**
	 * Memoised language details, keyed by post id.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $detailsCache = array();

	/**
	 * Is WPML active?
	 */
	public function isActive(): bool {
		return defined( 'ICL_SITEPRESS_VERSION' ) && function_exists( 'icl_object_id' ) || defined( 'ICL_SITEPRESS_VERSION' );
	}

	/**
	 * WPML version, or an empty string.
	 */
	public function version(): string {
		return defined( 'ICL_SITEPRESS_VERSION' ) ? (string) ICL_SITEPRESS_VERSION : '';
	}

	/**
	 * The site's default language code, or '' when WPML is inactive.
	 */
	public function defaultLanguage(): string {
		if ( ! $this->isActive() ) {
			return '';
		}

		return (string) apply_filters( 'wpml_default_language', null );
	}

	/**
	 * The currently active language code.
	 */
	public function currentLanguage(): string {
		if ( ! $this->isActive() ) {
			return '';
		}

		return (string) apply_filters( 'wpml_current_language', null );
	}

	/**
	 * All configured languages, keyed by code.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function activeLanguages(): array {
		if ( ! $this->isActive() ) {
			return array();
		}

		$languages = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );

		return is_array( $languages ) ? $languages : array();
	}

	/**
	 * Switch the query language, so product queries return one language only.
	 *
	 * @param string $language Language code.
	 */
	public function switchLanguage( string $language ): void {
		if ( $this->isActive() && '' !== $language ) {
			do_action( 'wpml_switch_language', $language );
		}
	}

	/**
	 * Language details for a post.
	 *
	 * @param int $postId Post id.
	 * @return array{language_code:string,source_language_code:string,trid:int}
	 */
	public function languageDetails( int $postId ): array {
		if ( isset( $this->detailsCache[ $postId ] ) ) {
			return $this->detailsCache[ $postId ];
		}

		$empty = array(
			'language_code'        => '',
			'source_language_code' => '',
			'trid'                 => 0,
		);

		if ( ! $this->isActive() ) {
			$this->detailsCache[ $postId ] = $empty;
			return $empty;
		}

		$details = apply_filters(
			'wpml_element_language_details',
			null,
			array(
				'element_id'   => $postId,
				'element_type' => 'post_product',
			)
		);

		$details = (array) $details;

		$result = array(
			'language_code'        => (string) ( $details['language_code'] ?? '' ),
			'source_language_code' => (string) ( $details['source_language_code'] ?? '' ),
			'trid'                 => (int) ( $details['trid'] ?? 0 ),
		);

		$this->detailsCache[ $postId ] = $result;

		return $result;
	}

	/**
	 * Is this product the original of its translation group?
	 *
	 * A product with no source language was authored rather than translated.
	 * Products outside WPML's control (and every product when WPML is inactive)
	 * count as originals so the plugin degrades cleanly to single-language mode.
	 *
	 * @param int $productId Product id.
	 */
	public function isOriginal( int $productId ): bool {
		if ( ! $this->isActive() ) {
			return true;
		}

		$details = $this->languageDetails( $productId );

		return '' === $details['source_language_code'];
	}

	/**
	 * Every translation of a product, keyed by language code.
	 *
	 * @param int $productId Product id.
	 * @return array<string,int> Language code => product id.
	 */
	public function translations( int $productId ): array {
		if ( ! $this->isActive() ) {
			return array();
		}

		$details = $this->languageDetails( $productId );
		if ( 0 === $details['trid'] ) {
			return array();
		}

		$translations = apply_filters( 'wpml_get_element_translations', null, $details['trid'], 'post_product' );
		if ( ! is_array( $translations ) ) {
			return array();
		}

		$map = array();
		foreach ( $translations as $language => $translation ) {
			$id = (int) ( is_object( $translation ) ? ( $translation->element_id ?? 0 ) : ( $translation['element_id'] ?? 0 ) );
			if ( $id > 0 && $id !== $productId ) {
				$map[ (string) $language ] = $id;
			}
		}

		return $map;
	}

	/**
	 * How many translations a product has, excluding itself.
	 *
	 * @param int $productId Product id.
	 */
	public function translationCount( int $productId ): int {
		return count( $this->translations( $productId ) );
	}

	/**
	 * Map a product id into another language.
	 *
	 * @param int    $productId Product id.
	 * @param string $language  Target language code.
	 * @return int Mapped id, or the original when there is no translation.
	 */
	public function objectId( int $productId, string $language ): int {
		if ( ! $this->isActive() || '' === $language ) {
			return $productId;
		}

		$mapped = apply_filters( 'wpml_object_id', $productId, 'product', true, $language );

		return (int) ( $mapped ?: $productId );
	}

	/**
	 * The original-language id for a product.
	 *
	 * @param int $productId Product id, possibly a translation.
	 */
	public function originalId( int $productId ): int {
		if ( ! $this->isActive() || $this->isOriginal( $productId ) ) {
			return $productId;
		}

		$details = $this->languageDetails( $productId );
		if ( '' !== $details['source_language_code'] ) {
			return $this->objectId( $productId, $details['source_language_code'] );
		}

		return $this->objectId( $productId, $this->defaultLanguage() );
	}

	/**
	 * Run a callback with the query language forced to the default language.
	 *
	 * Restores the previous language afterwards, including when the callback
	 * throws - leaving WPML switched into another language would corrupt every
	 * subsequent query in the request.
	 *
	 * @param callable $callback Work to run.
	 * @return mixed Whatever the callback returns.
	 */
	public function inDefaultLanguage( callable $callback ) {
		if ( ! $this->isActive() ) {
			return $callback();
		}

		$previous = $this->currentLanguage();
		$default  = $this->defaultLanguage();

		if ( '' === $default || $previous === $default ) {
			return $callback();
		}

		$this->switchLanguage( $default );

		try {
			return $callback();
		} finally {
			$this->switchLanguage( $previous );
		}
	}

	/**
	 * Diagnostic summary for the preview and Diagnostics screens.
	 *
	 * @param int $productId Product id.
	 * @return array<string,mixed>
	 */
	public function describe( int $productId ): array {
		if ( ! $this->isActive() ) {
			return array(
				'active'               => false,
				'language_code'        => '',
				'source_language_code' => '',
				'is_original'          => true,
				'translation_count'    => 0,
				'translations'         => array(),
			);
		}

		$details      = $this->languageDetails( $productId );
		$translations = $this->translations( $productId );

		return array(
			'active'               => true,
			'language_code'        => $details['language_code'],
			'source_language_code' => $details['source_language_code'],
			'is_original'          => '' === $details['source_language_code'],
			'translation_count'    => count( $translations ),
			'translations'         => $translations,
		);
	}
}
