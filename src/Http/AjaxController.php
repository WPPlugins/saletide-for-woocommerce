<?php
/**
 * Admin AJAX endpoints.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Http;

use Saletide\Campaigns\PreviewService;
use Saletide\Domain\Campaign;
use Saletide\Domain\Override;
use Saletide\Domain\PriceOperation;
use Saletide\Domain\RoundingRule;
use Saletide\Edition;
use Saletide\Plugin;
use Saletide\Support\Capabilities;
use Saletide\Support\Dates;
use Saletide\Support\Decimal;
use WP_Error;

defined( 'ABSPATH' ) || exit;

// Every handler below calls guard() before reading the request, and guard()
// runs check_ajax_referer(). The sniff cannot follow that call.
// phpcs:disable WordPress.Security.NonceVerification.Missing

/**
 * Every AJAX endpoint the admin screens use.
 *
 * All of them are wp_ajax_ only - never wp_ajax_nopriv_ - and every one runs the
 * same three checks before doing anything: valid nonce, sufficient capability,
 * sanitised input. The nonce alone is never treated as authorisation; it proves
 * the request came from our form, not that the sender is allowed to change prices.
 *
 * Nothing here trusts a price from the browser. The client sends ids and rule
 * parameters; every price is recalculated server-side from the product's real
 * current price and the campaign's stored configuration.
 */
final class AjaxController {

	public const NONCE = 'saletide_admin';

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
	 * Register handlers.
	 */
	public function register(): void {
		$actions = array(
			'preview_page'    => 'previewPage',
			'preview_summary' => 'previewSummary',
			'set_override'    => 'setOverride',
			'bulk_override'   => 'bulkOverride',
			'clear_overrides' => 'clearOverrides',
			'apply'           => 'applyCampaign',
			'progress'        => 'progress',
			'cancel'          => 'cancelCampaign',
			'rollback_check'  => 'rollbackCheck',
			'rollback'        => 'rollbackCampaign',
			'retry'           => 'retryCampaign',
			'self_test'       => 'selfTest',
		);

		foreach ( $actions as $suffix => $method ) {
			add_action( 'wp_ajax_saletide_' . $suffix, array( $this, $method ) );
		}
	}

	/* ---------------------------------------------------------------------
	 * Guards
	 * ------------------------------------------------------------------ */

	/**
	 * Verify nonce and capability, or end the request.
	 */
	private function guard(): void {
		check_ajax_referer( self::NONCE, 'nonce' );

		if ( ! Capabilities::currentUserCanManage() ) {
			wp_send_json_error(
				array( 'message' => __( 'You do not have permission to manage price campaigns.', 'saletide-for-woocommerce' ) ),
				403
			);
		}
	}

	/**
	 * Load a campaign from the request, or end the request.
	 *
	 * @param bool $requireDraft Require the campaign to still be editable.
	 */
	private function requireCampaign( bool $requireDraft = false ): Campaign {
		$id = isset( $_POST['campaign_id'] ) ? absint( wp_unslash( $_POST['campaign_id'] ) ) : 0;

		$campaign = $this->plugin->campaigns()->find( $id );

		if ( ! $campaign instanceof Campaign ) {
			wp_send_json_error( array( 'message' => __( 'Campaign not found.', 'saletide-for-woocommerce' ) ), 404 );
		}

		if ( $requireDraft && ! $campaign->isEditable() ) {
			wp_send_json_error(
				array( 'message' => __( 'This campaign has already been applied and can no longer be edited.', 'saletide-for-woocommerce' ) ),
				409
			);
		}

		return $campaign;
	}

	/* ---------------------------------------------------------------------
	 * Preview
	 * ------------------------------------------------------------------ */

	/**
	 * Return one page of preview rows.
	 */
	public function previewPage(): void {
		$this->guard();

		$campaign = $this->requireCampaign();

		$page    = isset( $_POST['page'] ) ? max( 1, absint( wp_unslash( $_POST['page'] ) ) ) : 1;
		$perPage = isset( $_POST['per_page'] ) ? absint( wp_unslash( $_POST['per_page'] ) ) : 20;
		$perPage = max( 5, min( 100, $perPage ) );

		$result   = $this->plugin->preview()->page( $campaign, $page, $perPage );
		$decimals = $this->plugin->decimals();

		$rows = array();
		foreach ( $result['rows'] as $row ) {
			$rows[] = $row->toArray( $decimals );
		}

		wp_send_json_success(
			array(
				'rows'           => $rows,
				'page'           => $result['page'],
				'pages'          => $result['pages'],
				'total_products' => $result['total_products'],
				'token'          => $campaign->token(),
			)
		);
	}

	/**
	 * Accumulate the preview summary one page at a time.
	 *
	 * The browser drives the loop, posting back the running totals. Keeping the
	 * accumulator client-side rather than in a transient means two admins
	 * previewing the same campaign cannot corrupt each other's numbers.
	 */
	public function previewSummary(): void {
		$this->guard();

		$campaign = $this->requireCampaign();

		$page    = isset( $_POST['page'] ) ? max( 1, absint( wp_unslash( $_POST['page'] ) ) ) : 1;
		$perPage = isset( $_POST['per_page'] ) ? absint( wp_unslash( $_POST['per_page'] ) ) : 20;
		$perPage = max( 5, min( 100, $perPage ) );

		$accumulator = array();
		if ( isset( $_POST['accumulator'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, decoded here and whitelisted field by field in sanitizeAccumulator().
			$decoded     = json_decode( (string) wp_unslash( $_POST['accumulator'] ), true );
			$accumulator = is_array( $decoded ) ? $this->sanitizeAccumulator( $decoded ) : array();
		}

		$result = $this->plugin->preview()->accumulateSummary( $campaign, $page, $perPage, $accumulator );

		wp_send_json_success(
			array(
				'accumulator' => $result['summary'],
				'summary'     => PreviewService::finalizeSummary( $result['summary'] ),
				'page'        => $page,
				'pages'       => $result['pages'],
				'done'        => $result['done'],
			)
		);
	}

	/**
	 * Whitelist the accumulator coming back from the browser.
	 *
	 * It is only a running total, but it comes from the client, so it is treated
	 * like any other untrusted input.
	 *
	 * @param array<string,mixed> $raw Posted accumulator.
	 * @return array<string,mixed>
	 */
	private function sanitizeAccumulator( array $raw ): array {
		$clean = PreviewService::emptySummary();

		foreach ( $clean as $key => $default ) {
			if ( ! array_key_exists( $key, $raw ) ) {
				continue;
			}

			if ( is_int( $default ) ) {
				$clean[ $key ] = (int) $raw[ $key ];
			} elseif ( is_array( $default ) ) {
				$ids           = is_array( $raw[ $key ] ) ? $raw[ $key ] : array();
				$clean[ $key ] = array_fill_keys( array_map( 'absint', array_keys( $ids ) ), true );
			} else {
				$value         = is_scalar( $raw[ $key ] ) ? (string) $raw[ $key ] : '';
				$decimal       = Decimal::fromString( $value );
				$clean[ $key ] = $decimal instanceof Decimal ? $decimal->toString( 6 ) : '';
			}
		}

		return $clean;
	}

	/* ---------------------------------------------------------------------
	 * Overrides
	 * ------------------------------------------------------------------ */

	/**
	 * Set or clear the override on one item.
	 */
	public function setOverride(): void {
		$this->guard();

		$campaign = $this->requireCampaign( true );

		$productId = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
		$parentId  = isset( $_POST['parent_id'] ) ? absint( wp_unslash( $_POST['parent_id'] ) ) : 0;

		if ( $productId <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid product.', 'saletide-for-woocommerce' ) ), 400 );
		}

		$override = $this->overrideFromRequest( $campaign->id(), $productId, $parentId );

		if ( is_wp_error( $override ) ) {
			wp_send_json_error( array( 'message' => $override->get_error_message() ), 400 );
		}

		$this->plugin->overrides()->save( $override );

		wp_send_json_success(
			array(
				'message'         => __( 'Override saved.', 'saletide-for-woocommerce' ),
				'override_count'  => $this->plugin->overrides()->count( $campaign->id() ),
			)
		);
	}

	/**
	 * Apply the same override to many items at once.
	 */
	public function bulkOverride(): void {
		$this->guard();

		$campaign = $this->requireCampaign( true );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, decoded here and every value passed through absint() below.
		$raw = isset( $_POST['items'] ) ? json_decode( (string) wp_unslash( $_POST['items'] ), true ) : array();

		if ( ! is_array( $raw ) || array() === $raw ) {
			wp_send_json_error( array( 'message' => __( 'Select at least one row first.', 'saletide-for-woocommerce' ) ), 400 );
		}

		// A bulk action must not become an unbounded write loop inside one request.
		if ( count( $raw ) > 500 ) {
			wp_send_json_error(
				array( 'message' => __( 'Too many rows selected at once. Select up to 500 rows per bulk action.', 'saletide-for-woocommerce' ) ),
				400
			);
		}

		$saved  = 0;
		$errors = array();

		foreach ( $raw as $entry ) {
			$productId = absint( $entry['product_id'] ?? 0 );
			$parentId  = absint( $entry['parent_id'] ?? 0 );

			if ( $productId <= 0 ) {
				continue;
			}

			$override = $this->overrideFromRequest( $campaign->id(), $productId, $parentId );

			if ( is_wp_error( $override ) ) {
				$errors[] = $override->get_error_message();
				continue;
			}

			if ( $this->plugin->overrides()->save( $override ) ) {
				++$saved;
			}
		}

		if ( 0 === $saved && array() !== $errors ) {
			wp_send_json_error( array( 'message' => implode( ' ', array_unique( $errors ) ) ), 400 );
		}

		wp_send_json_success(
			array(
				'message'        => sprintf(
					/* translators: %d: number of rows updated. */
					_n( '%d row updated.', '%d rows updated.', $saved, 'saletide-for-woocommerce' ),
					$saved
				),
				'saved'          => $saved,
				'errors'         => array_values( array_unique( $errors ) ),
				'override_count' => $this->plugin->overrides()->count( $campaign->id() ),
			)
		);
	}

	/**
	 * Remove every override on a campaign.
	 */
	public function clearOverrides(): void {
		$this->guard();

		$campaign = $this->requireCampaign( true );
		$removed  = $this->plugin->overrides()->deleteAll( $campaign->id() );

		wp_send_json_success(
			array(
				'message'        => sprintf(
					/* translators: %d: number of overrides removed. */
					_n( '%d override removed.', '%d overrides removed.', $removed, 'saletide-for-woocommerce' ),
					$removed
				),
				'override_count' => 0,
			)
		);
	}

	/**
	 * Build a validated Override from the request.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $productId  Product id.
	 * @param int $parentId   Parent id.
	 * @return Override|WP_Error
	 */
	private function overrideFromRequest( int $campaignId, int $productId, int $parentId ) {
		$type = isset( $_POST['override_type'] ) ? sanitize_key( wp_unslash( $_POST['override_type'] ) ) : 'inherit';

		$level = $parentId > 0 ? Override::LEVEL_VARIATION : Override::LEVEL_PRODUCT;

		if ( 'inherit' === $type ) {
			// An "inherit" override with no rounding or dates is empty, and
			// OverrideRepository::save deletes empty overrides.
			return new Override( $campaignId, $productId, $parentId, $level );
		}

		if ( 'exclude' === $type ) {
			return new Override( $campaignId, $productId, $parentId, $level, null, null, true );
		}


		return new WP_Error( 'saletide_bad_override', __( 'Unknown override type.', 'saletide-for-woocommerce' ) );
	}


	/* ---------------------------------------------------------------------
	 * Execution
	 * ------------------------------------------------------------------ */

	/**
	 * Freeze and queue a campaign.
	 */
	public function applyCampaign(): void {
		$this->guard();

		$campaign = $this->requireCampaign();

		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		$name  = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';


		$result = $this->plugin->applyService()->apply( $campaign->id(), $token, $name );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 409 );
		}

		wp_send_json_success(
			array(
				'message'     => __( 'Campaign queued. It will now run in the background - you can close this page.', 'saletide-for-woocommerce' ),
				'campaign_id' => $campaign->id(),
				'redirect'    => add_query_arg(
					array(
						'page'     => 'saletide',
						'tab'      => 'campaigns',
						'campaign' => $campaign->id(),
					),
					admin_url( 'admin.php' )
				),
			)
		);
	}


	/**
	 * Progress poll for the campaigns screen.
	 */
	public function progress(): void {
		$this->guard();

		$campaign = $this->requireCampaign();

		wp_send_json_success(
			array(
				'status'       => $campaign->status(),
				'status_label' => $campaign->statusLabel(),
				'total'        => $campaign->totalItems(),
				'processed'    => $campaign->processedItems(),
				'succeeded'    => $campaign->succeededItems(),
				'failed'       => $campaign->failedItems(),
				'skipped'      => $campaign->skippedItems(),
				'conflicts'    => $campaign->conflictItems(),
				'percent'      => $campaign->progressPercent(),
				'finished'     => $campaign->isFinished(),
			)
		);
	}

	/**
	 * Cancel queued or running work.
	 */
	public function cancelCampaign(): void {
		$this->guard();

		$campaign = $this->requireCampaign();
		$result   = $this->plugin->applyService()->cancel( $campaign->id() );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 409 );
		}

		wp_send_json_success(
			array( 'message' => __( 'Campaign cancelled. Prices already written were left in place - use Rollback to restore them.', 'saletide-for-woocommerce' ) )
		);
	}

	/**
	 * Count rollback conflicts before confirming.
	 */
	public function rollbackCheck(): void {
		$this->guard();

		$campaign = $this->requireCampaign();
		$report   = $this->plugin->rollbackService()->previewConflicts( $campaign->id() );

		wp_send_json_success(
			array(
				'checked'   => $report['checked'],
				'conflicts' => $report['conflicts'],
				'missing'   => $report['missing'],
				'can_force' => Capabilities::currentUserCanForce(),
			)
		);
	}

	/**
	 * Roll a campaign back.
	 */
	public function rollbackCampaign(): void {
		$this->guard();

		$campaign = $this->requireCampaign();
		$force    = ! empty( $_POST['force'] );

		if ( $force && ! Capabilities::currentUserCanForce() ) {
			wp_send_json_error(
				array( 'message' => __( 'You do not have permission to force a rollback.', 'saletide-for-woocommerce' ) ),
				403
			);
		}

		$result = $this->plugin->rollbackService()->rollback( $campaign->id(), $force );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 409 );
		}

		wp_send_json_success( array( 'message' => __( 'Rollback queued. Original prices are being restored in the background.', 'saletide-for-woocommerce' ) ) );
	}

	/**
	 * Retry failed and conflicted items.
	 */
	public function retryCampaign(): void {
		$this->guard();

		$campaign = $this->requireCampaign();
		$result   = $this->plugin->applyService()->retryFailed( $campaign->id() );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 409 );
		}

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %d: number of items re-queued. */
					_n( '%d item re-queued.', '%d items re-queued.', (int) $result, 'saletide-for-woocommerce' ),
					(int) $result
				),
			)
		);
	}

	/**
	 * Run the read-only self test.
	 */
	public function selfTest(): void {
		$this->guard();

		wp_send_json_success( array( 'checks' => \Saletide\Admin\SelfTest::run( $this->plugin ) ) );
	}
}
