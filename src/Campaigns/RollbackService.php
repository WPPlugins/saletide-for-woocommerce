<?php
/**
 * Campaign rollback.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Campaigns;

use Saletide\Domain\Campaign;
use Saletide\Queue\Scheduler;
use Saletide\Support\Capabilities;
use Saletide\Support\Dates;
use Saletide\Support\Logger;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Restores the exact price state a campaign replaced.
 *
 * Rollback replays stored values. It never computes an inverse percentage,
 * because the inverse of -20% is not +25% once psychological rounding has been
 * applied, and because the previous state may have been "no sale price at all"
 * or "a sale price with a specific end date" - neither of which any arithmetic
 * can reconstruct.
 *
 * Conflict handling is the other half. Each item stores the checksum of what the
 * campaign actually wrote. If a product no longer matches it, an administrator
 * or another plugin has changed the price since, and restoring would throw that
 * change away. Those items are reported as conflicts and left alone unless
 * someone with the force capability explicitly overrides.
 */
final class RollbackService {

	/**
	 * @var CampaignRepository
	 */
	private $campaigns;

	/**
	 * @var ItemRepository
	 */
	private $items;

	/**
	 * @var Scheduler
	 */
	private $scheduler;

	/**
	 * @param CampaignRepository $campaigns Campaign storage.
	 * @param ItemRepository     $items     Item storage.
	 * @param Scheduler          $scheduler Queue.
	 */
	public function __construct( CampaignRepository $campaigns, ItemRepository $items, Scheduler $scheduler ) {
		$this->campaigns = $campaigns;
		$this->items     = $items;
		$this->scheduler = $scheduler;
	}

	/**
	 * Roll a campaign back.
	 *
	 * @param int  $campaignId Campaign id.
	 * @param bool $force      Restore past detected conflicts.
	 * @return true|WP_Error
	 */
	public function rollback( int $campaignId, bool $force = false ) {
		$campaign = $this->campaigns->find( $campaignId );

		if ( ! $campaign instanceof Campaign ) {
			return new WP_Error( 'saletide_not_found', __( 'Campaign not found.', 'saletide-for-woocommerce' ) );
		}

		if ( ! $campaign->isRollbackable() ) {
			return new WP_Error(
				'saletide_not_rollbackable',
				__( 'This campaign cannot be rolled back. Only completed campaigns with applied items can be restored.', 'saletide-for-woocommerce' )
			);
		}

		if ( $force && ! Capabilities::currentUserCanForce() ) {
			return new WP_Error(
				'saletide_forbidden_force',
				__( 'You do not have permission to force a rollback past detected conflicts.', 'saletide-for-woocommerce' )
			);
		}

		if ( ! $this->scheduler->isAvailable() ) {
			return new WP_Error(
				'saletide_no_scheduler',
				__( 'Action Scheduler is not available, so rollback cannot be queued safely.', 'saletide-for-woocommerce' )
			);
		}

		$won = $this->campaigns->transition(
			$campaignId,
			array( Campaign::STATUS_COMPLETED, Campaign::STATUS_PARTIALLY_FAILED, Campaign::STATUS_CANCELLED ),
			Campaign::STATUS_ROLLING_BACK
		);

		if ( ! $won ) {
			return new WP_Error(
				'saletide_rollback_running',
				__( 'A rollback for this campaign is already in progress.', 'saletide-for-woocommerce' )
			);
		}

		// The rollback is itself an auditable operation, with its own row in
		// history. "Who undid the sale, and when" is as important as who ran it.
		$auditId = $this->campaigns->create(
			array(
				'name'               => sprintf(
					/* translators: %s: original campaign name. */
					__( 'Rollback: %s', 'saletide-for-woocommerce' ),
					$campaign->name()
				),
				'kind'               => Campaign::KIND_ROLLBACK,
				'status'             => Campaign::STATUS_RUNNING,
				'parent_campaign_id' => $campaignId,
				'config'             => (string) $campaign->get( 'config', '' ),
				'operation_type'     => 'rollback',
				'total_items'        => $campaign->succeededItems(),
			)
		);

		$batches = max( 1, $campaign->totalBatches() );

		for ( $batchNo = 0; $batchNo < $batches; $batchNo++ ) {
			$this->scheduler->enqueueRollback( $campaignId, $batchNo, $force );
		}

		if ( $auditId > 0 ) {
			$this->campaigns->update(
				$auditId,
				array(
					'status'       => Campaign::STATUS_COMPLETED,
					'completed_at' => Dates::nowUtc(),
				)
			);
		}

		Logger::info(
			'Rollback queued.',
			array(
				'campaign_id' => $campaignId,
				'audit_id'    => $auditId,
				'batches'     => $batches,
				'force'       => $force,
				'user_id'     => get_current_user_id(),
			)
		);

		return true;
	}

	/**
	 * How many items would conflict if a rollback ran now.
	 *
	 * Shown before the administrator confirms, so "12 of these were edited since"
	 * is a decision they make rather than a surprise they discover.
	 *
	 * @param int $campaignId Campaign id.
	 * @return array{checked:int,conflicts:int,missing:int}
	 */
	public function previewConflicts( int $campaignId ): array {
		$checked   = 0;
		$conflicts = 0;
		$missing   = 0;
		$afterId   = 0;

		// Bounded scan: a conflict pre-check must not become a second full pass
		// over a 5,000-item campaign inside an admin request.
		$limit = 1000;

		while ( $checked < $limit ) {
			$rows = $this->items->chunk( $campaignId, $afterId, 200 );

			if ( array() === $rows ) {
				break;
			}

			foreach ( $rows as $row ) {
				$afterId = (int) $row['id'];

				if ( ItemRepository::STATUS_APPLIED !== $row['status'] ) {
					continue;
				}

				++$checked;

				$product = wc_get_product( (int) $row['product_id'] );

				if ( ! $product ) {
					++$missing;
					continue;
				}

				$expected = (string) ( $row['post_apply_checksum'] ?? '' );

				if ( '' === $expected ) {
					continue;
				}

				$writer  = new \Saletide\Products\PriceWriter();
				$current = $writer->readPrices( $product );

				if ( $current->checksum() !== $expected ) {
					++$conflicts;
				}
			}
		}

		return array(
			'checked'   => $checked,
			'conflicts' => $conflicts,
			'missing'   => $missing,
		);
	}
}
