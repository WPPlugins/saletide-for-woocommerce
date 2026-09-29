<?php
/**
 * Batch execution.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Queue;

use Saletide\Campaigns\CampaignRepository;
use Saletide\Campaigns\ItemRepository;
use Saletide\Domain\Campaign;
use Saletide\Products\PriceWriter;
use Saletide\Products\VariableProductSync;
use Saletide\Products\WriteResult;
use Saletide\Support\Dates;
use Saletide\Support\Decimal;
use Saletide\Support\Logger;
use Saletide\Support\Settings;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Executes one batch of a campaign, or one batch of a rollback.
 *
 * Every batch:
 *   1. claims its pending rows with a unique token (an atomic UPDATE),
 *   2. writes each claimed row through WooCommerce CRUD,
 *   3. records the outcome per row,
 *   4. resyncs affected variable parents once, at the end,
 *   5. finalises the campaign if no work remains.
 *
 * A failure on one item never stops the batch. It is recorded against that row
 * and the loop continues, which is the difference between "3 products have a
 * bad SKU" and "the sale did not happen".
 */
final class BatchProcessor {

	/**
	 * A claim older than this many seconds is considered abandoned.
	 *
	 * Action Scheduler's stuck-action watchdog marks an action failed after
	 * roughly five minutes in-progress (observed as high as ten on this host);
	 * doubling that leaves no doubt that the claiming process is gone, while
	 * still being generous with genuinely slow batches on loaded hosting.
	 *
	 * A shorter value was tried and reverted: on constrained hosting, a lower
	 * threshold makes the recovery pass reclaim and re-enqueue batches far
	 * more often, which - combined with this plugin's own widened Action
	 * Scheduler concurrency while a campaign is active - measurably increased
	 * PHP-FPM worker pressure and produced intermittent site-wide fatal
	 * errors. Recovering slower but reliably beats recovering fast but
	 * unstable.
	 */
	public const STALE_CLAIM_AGE = 900;

	/**
	 * @var CampaignRepository
	 */
	private $campaigns;

	/**
	 * @var ItemRepository
	 */
	private $items;

	/**
	 * @var PriceWriter
	 */
	private $writer;

	/**
	 * @var VariableProductSync
	 */
	private $sync;

	/**
	 * @param CampaignRepository  $campaigns Campaign storage.
	 * @param ItemRepository      $items     Item storage.
	 * @param PriceWriter         $writer    Price writer.
	 * @param VariableProductSync $sync      Variable product resync.
	 */
	public function __construct(
		CampaignRepository $campaigns,
		ItemRepository $items,
		PriceWriter $writer,
		VariableProductSync $sync
	) {
		$this->campaigns = $campaigns;
		$this->items     = $items;
		$this->writer    = $writer;
		$this->sync      = $sync;
	}

	/**
	 * Process one execution batch.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $batchNo    Batch number.
	 */
	public function runBatch( int $campaignId, int $batchNo ): void {
		$campaign = $this->campaigns->find( $campaignId );

		if ( ! $campaign instanceof Campaign || Campaign::STATUS_RUNNING !== $campaign->status() ) {
			return;
		}

		$token = $this->newClaimToken();

		// Claiming is the idempotency gate. A duplicate run of this action finds
		// nothing pending, writes nothing, and falls through to the completion
		// check - so a retried batch can never apply a discount twice.
		$claimed = $this->items->claimBatch( $campaignId, $batchNo, $token );

		// Action Scheduler's stuck-action watchdog kills any action that runs
		// for five minutes or more and marks it failed. Rows such an attempt
		// had claimed stay "claimed" with no owner. Reclaim them: anything a
		// previous attempt claimed more than STALE_CLAIM_AGE ago belongs to a
		// dead run, and the per-item source checksum still guards the write.
		if ( 0 === $claimed ) {
			$claimed = $this->items->reclaimStale(
				$campaignId,
				$batchNo,
				$token,
				gmdate( Dates::FORMAT, time() - self::STALE_CLAIM_AGE )
			);
		}

		if ( 0 === $claimed ) {
			$this->maybeFinalize( $campaignId );
			return;
		}

		$rows  = $this->items->claimedRows( $campaignId, $batchNo, $token );
		$force = 'force' === Settings::get( 'conflict_policy', 'skip' );

		$counters = array(
			'processed_items' => 0,
			'succeeded_items' => 0,
			'failed_items'    => 0,
			'skipped_items'   => 0,
			'conflict_items'  => 0,
		);

		foreach ( $rows as $row ) {
			$this->applyRow( $row, $force, $counters );
		}

		$synced = $this->sync->flush();

		$this->campaigns->incrementCounters( $campaignId, $counters );

		Logger::info(
			'Batch complete.',
			array(
				'campaign_id' => $campaignId,
				'batch'       => $batchNo,
				'applied'     => $counters['succeeded_items'],
				'failed'      => $counters['failed_items'],
				'conflicts'   => $counters['conflict_items'],
				'resynced'    => $synced,
			)
		);

		$this->maybeFinalize( $campaignId );
	}

	/**
	 * Write one snapshotted item.
	 *
	 * @param array<string,mixed> $row      Item row.
	 * @param bool                $force    Ignore staleness conflicts.
	 * @param array<string,int>   $counters Running counters, by reference.
	 */
	private function applyRow( array $row, bool $force, array &$counters ): void {
		$itemId    = (int) $row['id'];
		$productId = (int) $row['product_id'];

		++$counters['processed_items'];

		$editAction = (string) ( $row['edit_action'] ?? '' );
		if ( '' !== $editAction ) {
			$this->applyEditRow( $row, $editAction, $force, $counters );
			return;
		}

		try {
			$targetRegular = $this->decimal( $row['target_regular_price'] ?? null );
			$targetSale    = $this->decimal( $row['target_sale_price'] ?? null );

			$result = $this->writer->write(
				$productId,
				$targetRegular,
				$targetSale,
				$this->dateOrNull( $row['target_sale_from'] ?? null ),
				$this->dateOrNull( $row['target_sale_to'] ?? null ),
				! empty( $row['clears_sale'] ),
				(string) ( $row['source_checksum'] ?? '' ),
				$force
			);

			$this->recordResult( $itemId, $row, $result, $counters );
		} catch ( Throwable $e ) {
			// Defensive: PriceWriter already catches, but a batch must survive
			// anything a third-party save hook decides to throw.
			$this->items->markStatus( $itemId, ItemRepository::STATUS_FAILED, $e->getMessage() );
			++$counters['failed_items'];

			Logger::error(
				'Item write threw.',
				array(
					'product_id' => $productId,
					'error'      => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * Write one edit to an already-applied item.
	 *
	 * Both actions are guarded by the checksum of what the campaign last wrote,
	 * exactly like a rollback: if the product changed since, the edit is not
	 * written. Unlike a first write, a refused edit does not leave the row as a
	 * conflict - the product still carries the campaign's earlier price, so the
	 * row goes back to "applied" with its earlier values and a later rollback
	 * still restores it.
	 *
	 * @param array<string,mixed> $row      Item row.
	 * @param string              $action   ItemRepository::EDIT_* constant.
	 * @param bool                $force    Ignore staleness conflicts.
	 * @param array<string,int>   $counters Running counters, by reference.
	 */
	private function applyEditRow( array $row, string $action, bool $force, array &$counters ): void {
		$productId = (int) $row['product_id'];
		$expected  = (string) ( $row['post_apply_checksum'] ?? '' );

		try {
			if ( ItemRepository::EDIT_REMOVE === $action ) {
				$result = $this->writer->restore( $productId, ItemRepository::sourcePrices( $row ), $expected, $force );
			} else {
				$result = $this->writer->write(
					$productId,
					$this->decimal( $row['target_regular_price'] ?? null ),
					$this->decimal( $row['target_sale_price'] ?? null ),
					$this->dateOrNull( $row['target_sale_from'] ?? null ),
					$this->dateOrNull( $row['target_sale_to'] ?? null ),
					! empty( $row['clears_sale'] ),
					$expected,
					$force
				);
			}
		} catch ( Throwable $e ) {
			$result = new WriteResult( WriteResult::STATUS_FAILED, $e->getMessage() );
		}

		if ( ! $result->isApplied() ) {
			$message = WriteResult::STATUS_CONFLICT === $result->status()
				? __( 'Not changed by the edit: this price was changed after the campaign wrote it. It keeps the campaign\'s earlier price.', 'saletide-for-woocommerce' )
				: $result->message();

			$this->items->revertEdit( $row, $message );

			Logger::warning(
				'Campaign edit not written for item.',
				array(
					'product_id' => $productId,
					'action'     => $action,
					'status'     => $result->status(),
				)
			);
			return;
		}

		if ( ItemRepository::EDIT_REMOVE === $action ) {
			$this->items->markRemoved( (int) $row['id'] );
		} else {
			$this->items->markApplied( (int) $row['id'], $result->checksum() );
			++$counters['succeeded_items'];
		}

		if ( $result->parentToSync() > 0 ) {
			$this->sync->queue( $result->parentToSync() );
		} else {
			$this->sync->syncSimple( $productId );
		}
	}

	/**
	 * Record the outcome of one write and queue any needed resync.
	 *
	 * @param int                 $itemId   Item row id.
	 * @param array<string,mixed> $row      Item row.
	 * @param WriteResult         $result   Write outcome.
	 * @param array<string,int>   $counters Running counters, by reference.
	 */
	private function recordResult( int $itemId, array $row, WriteResult $result, array &$counters ): void {
		switch ( $result->status() ) {
			case WriteResult::STATUS_APPLIED:
				$this->items->markApplied( $itemId, $result->checksum() );
				++$counters['succeeded_items'];

				if ( $result->parentToSync() > 0 ) {
					$this->sync->queue( $result->parentToSync() );
				} else {
					$this->sync->syncSimple( (int) $row['product_id'] );
				}
				break;

			case WriteResult::STATUS_CONFLICT:
				$this->items->markStatus( $itemId, ItemRepository::STATUS_CONFLICT, $result->message() );
				++$counters['conflict_items'];

				Logger::warning(
					'Conflict: item changed after the campaign was prepared.',
					array(
						'product_id' => (int) $row['product_id'],
						'expected'   => (string) ( $row['source_checksum'] ?? '' ),
					)
				);
				break;

			case WriteResult::STATUS_SKIPPED:
				$this->items->markStatus( $itemId, ItemRepository::STATUS_SKIPPED, $result->message() );
				++$counters['skipped_items'];
				break;

			default:
				$this->items->markStatus( $itemId, ItemRepository::STATUS_FAILED, $result->message() );
				++$counters['failed_items'];
				break;
		}
	}

	/**
	 * Process one rollback batch.
	 *
	 * @param int  $campaignId Campaign id.
	 * @param int  $batchNo    Batch number.
	 * @param bool $force      Restore past detected conflicts.
	 */
	public function rollbackBatch( int $campaignId, int $batchNo, bool $force = false ): void {
		$campaign = $this->campaigns->find( $campaignId );

		if ( ! $campaign instanceof Campaign || Campaign::STATUS_ROLLING_BACK !== $campaign->status() ) {
			return;
		}

		$rows = $this->items->appliedRows( $campaignId, $batchNo );

		if ( array() === $rows ) {
			$this->maybeFinalizeRollback( $campaignId );
			return;
		}

		$restored  = 0;
		$conflicts = 0;
		$failed    = 0;

		foreach ( $rows as $row ) {
			$itemId    = (int) $row['id'];
			$productId = (int) $row['product_id'];

			try {
				// The expected checksum is what the campaign *wrote*. If the
				// product no longer matches it, someone edited the price after
				// the campaign, and restoring would silently discard their work.
				$result = $this->writer->restore(
					$productId,
					ItemRepository::sourcePrices( $row ),
					(string) ( $row['post_apply_checksum'] ?? '' ),
					$force
				);

				if ( $result->isApplied() ) {
					$this->items->markRolledBack( $itemId, $result->checksum() );
					++$restored;

					if ( $result->parentToSync() > 0 ) {
						$this->sync->queue( $result->parentToSync() );
					} else {
						$this->sync->syncSimple( $productId );
					}
				} elseif ( WriteResult::STATUS_CONFLICT === $result->status() ) {
					$this->items->markStatus( $itemId, ItemRepository::STATUS_CONFLICT, $result->message() );
					++$conflicts;
				} else {
					$this->items->markStatus( $itemId, ItemRepository::STATUS_FAILED, $result->message() );
					++$failed;
				}
			} catch ( Throwable $e ) {
				$this->items->markStatus( $itemId, ItemRepository::STATUS_FAILED, $e->getMessage() );
				++$failed;
			}
		}

		$this->sync->flush();

		Logger::info(
			'Rollback batch complete.',
			array(
				'campaign_id' => $campaignId,
				'batch'       => $batchNo,
				'restored'    => $restored,
				'conflicts'   => $conflicts,
				'failed'      => $failed,
			)
		);

		$this->maybeFinalizeRollback( $campaignId );
	}

	/**
	 * Finish the campaign if nothing is left to process.
	 *
	 * Public so a Pro campaign edit, which moves a finished campaign back to
	 * "running" while it works, can hand it back the same way a batch does.
	 *
	 * @param int $campaignId Campaign id.
	 */
	public function maybeFinalize( int $campaignId ): void {
		$counts = $this->items->countsByStatus( $campaignId );

		$outstanding = ( $counts[ ItemRepository::STATUS_PENDING ] ?? 0 )
			+ ( $counts[ ItemRepository::STATUS_CLAIMED ] ?? 0 );

		if ( $outstanding > 0 ) {
			return;
		}

		$totals = $this->campaigns->recountItems( $campaignId );

		$hasProblems = ( $totals['failed_items'] > 0 ) || ( $totals['conflict_items'] > 0 );
		$status      = $hasProblems ? Campaign::STATUS_PARTIALLY_FAILED : Campaign::STATUS_COMPLETED;

		$this->campaigns->transition(
			$campaignId,
			array( Campaign::STATUS_RUNNING ),
			$status,
			array( 'completed_at' => Dates::nowUtc() )
		);

		Logger::info(
			'Campaign finished.',
			array(
				'campaign_id' => $campaignId,
				'status'      => $status,
				'succeeded'   => $totals['succeeded_items'],
				'failed'      => $totals['failed_items'],
				'skipped'     => $totals['skipped_items'],
				'conflicts'   => $totals['conflict_items'],
			)
		);
	}

	/**
	 * Finish the rollback if nothing is left to restore.
	 *
	 * @param int $campaignId Campaign id.
	 */
	private function maybeFinalizeRollback( int $campaignId ): void {
		$counts = $this->items->countsByStatus( $campaignId );

		if ( ( $counts[ ItemRepository::STATUS_APPLIED ] ?? 0 ) > 0 ) {
			return;
		}

		$this->campaigns->recountItems( $campaignId );

		$this->campaigns->transition(
			$campaignId,
			array( Campaign::STATUS_ROLLING_BACK ),
			Campaign::STATUS_ROLLED_BACK,
			array( 'rolled_back_at' => Dates::nowUtc() )
		);

		Logger::info( 'Rollback finished.', array( 'campaign_id' => $campaignId ) );
	}

	/**
	 * A unique claim token for one batch run.
	 */
	private function newClaimToken(): string {
		return substr( md5( uniqid( 'sp', true ) ), 0, 32 );
	}

	/**
	 * @param mixed $value Raw column value.
	 */
	private function decimal( $value ): ?Decimal {
		if ( null === $value || '' === $value ) {
			return null;
		}

		return Decimal::fromString( (string) $value );
	}

	/**
	 * @param mixed $value Raw column value.
	 */
	private function dateOrNull( $value ): ?string {
		if ( null === $value || '' === $value || '0000-00-00 00:00:00' === $value ) {
			return null;
		}

		return (string) $value;
	}
}
