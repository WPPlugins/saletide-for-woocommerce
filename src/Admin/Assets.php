<?php
/**
 * Admin asset loading.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Admin;

use Saletide\Domain\CampaignConfig;
use Saletide\Domain\PriceOperation;
use Saletide\Domain\ResolvedRule;
use Saletide\Domain\RoundingRule;
use Saletide\Http\AjaxController;
use Saletide\Plugin;
use Saletide\Pricing\RoundingService;
use Saletide\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Loads admin CSS/JS - and nothing on the storefront, ever.
 *
 * The screen is registered with WooCommerce via the woocommerce_screen_ids
 * filter rather than by enqueueing WooCommerce's handles by hand. That is the
 * documented way to get a page treated as a WooCommerce admin screen, and it
 * brings the real thing: woocommerce_admin_styles, wc-enhanced-select with its
 * localised parameters, and the product search behaviour used by every core
 * WooCommerce screen. Enqueueing those handles manually gets the CSS but not
 * the JS localisation, which is how "select2 looks right but does nothing"
 * happens.
 */
final class Assets {

	/**
	 * Our screen id inside the WooCommerce menu.
	 */
	public const SCREEN_ID = 'woocommerce_page_saletide';

	/**
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * @param Plugin $plugin Container.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Hook into the admin.
	 */
	public function register(): void {
		add_filter( 'woocommerce_screen_ids', array( $this, 'declareWooScreen' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Tell WooCommerce this is one of its screens.
	 *
	 * @param string[] $ids Screen ids.
	 * @return string[]
	 */
	public function declareWooScreen( array $ids ): array {
		$ids[] = self::SCREEN_ID;

		return $ids;
	}

	/**
	 * Enqueue assets on our screen only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue( string $hook ): void {
		if ( self::SCREEN_ID !== $hook ) {
			return;
		}

		// WooCommerce registers these on its own screens; we are one now.
		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_enqueue_script( 'wc-enhanced-select' );
		wp_enqueue_script( 'jquery-ui-datepicker' );
		wp_enqueue_style( 'jquery-ui-style' );

		wp_enqueue_style(
			'saletide-admin',
			SALETIDE_URL . 'assets/admin.css',
			array( 'woocommerce_admin_styles' ),
			SALETIDE_VERSION
		);

		wp_enqueue_script(
			'saletide-admin',
			SALETIDE_URL . 'assets/admin.js',
			array( 'jquery', 'wp-i18n', 'wc-enhanced-select' ),
			SALETIDE_VERSION,
			true
		);

		wp_localize_script( 'saletide-admin', 'saletide', $this->scriptData() );

		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'saletide-admin', 'saletide-for-woocommerce', SALETIDE_PATH . 'languages' );
		}
	}

	/**
	 * Data handed to admin.js.
	 *
	 * Labels are translated here rather than in JS so the whole UI ships in one
	 * .pot file.
	 *
	 * @return array<string,mixed>
	 */
	private function scriptData(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$campaignId = isset( $_GET['campaign'] ) ? absint( wp_unslash( $_GET['campaign'] ) ) : 0;

		$campaign = $campaignId > 0 ? $this->plugin->campaigns()->find( $campaignId ) : null;

		return array(
			'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
			'nonce'      => wp_create_nonce( AjaxController::NONCE ),
			'campaignId' => $campaignId,
			'token'      => $campaign ? $campaign->token() : '',
			'decimals'   => $this->plugin->decimals(),
			'currency'   => $this->plugin->currency()->symbol(),
			'timezone'   => Dates::timezoneLabel(),
			'perPage'    => 20,
			'labels'     => array(
				'operations'      => PriceOperation::labels(),
				'roundingModes'   => RoundingService::modeLabels(),
				'roundingPolicy'  => RoundingService::policyLabels(),
				'ruleSources'     => ResolvedRule::sourceLabels(),
				'fields'          => CampaignConfig::fieldLabels(),
			),
			'i18n'       => array(
				'loading'            => __( 'Loading…', 'saletide-for-woocommerce' ),
				'noRows'             => __( 'No products matched these filters.', 'saletide-for-woocommerce' ),
				'error'              => __( 'Something went wrong. Please try again.', 'saletide-for-woocommerce' ),
				'confirmApply'       => __( 'Apply this campaign? Prices will be changed in the background. A full snapshot is saved first, so you can roll back afterwards.', 'saletide-for-woocommerce' ),
				'confirmRollback'    => __( 'Roll this campaign back? Every item will be restored to the exact price it had before the campaign ran.', 'saletide-for-woocommerce' ),
				'confirmForce'       => __( 'Some items were edited after this campaign ran. Forcing the rollback will discard those newer changes. Continue?', 'saletide-for-woocommerce' ),
				'confirmCancel'      => __( 'Cancel the remaining work? Prices already written will stay as they are.', 'saletide-for-woocommerce' ),
				'confirmClear'       => __( 'Remove every override from this campaign?', 'saletide-for-woocommerce' ),
				'selectRows'         => __( 'Select at least one row first.', 'saletide-for-woocommerce' ),
				'applying'           => __( 'Queueing…', 'saletide-for-woocommerce' ),
				'calculating'        => __( 'Calculating totals…', 'saletide-for-woocommerce' ),
				/* translators: 1: pages scanned so far, 2: total pages. */
				'summaryProgress'    => __( 'Scanned %1$d of %2$d product pages', 'saletide-for-woocommerce' ),
				'invalidNumber'      => __( 'Enter a valid number.', 'saletide-for-woocommerce' ),
				/* translators: %1$d: product or variation ID. */
				'idLabel'            => __( 'ID %1$d', 'saletide-for-woocommerce' ),
				'saleCleared'        => __( 'sale cleared', 'saletide-for-woocommerce' ),
				'customCurrencyFlag' => __( 'custom currency prices', 'saletide-for-woocommerce' ),
				/* translators: 1: current page, 2: total pages. */
				'pageOf'             => __( 'Page %1$d of %2$d', 'saletide-for-woocommerce' ),
				/* translators: %1$d: number of overrides. */
				'overrideCount'      => __( '%1$d override(s) active', 'saletide-for-woocommerce' ),
			),
		);
	}
}
