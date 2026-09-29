<?php
/**
 * Campaign application.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Campaigns;

use Saletide\Domain\Campaign;
use Saletide\Queue\BatchProcessor;
use Saletide\Queue\Scheduler;
use Saletide\Support\Dates;
use Saletide\Support\Logger;
use Saletide\Support\Settings;
use Throwable;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Freezes a draft campaign and hands it to the queue.
 *
 * Apply does not write a single price. It transitions the campaign, then queues
 * the build, which snapshots every item with its pre-computed target price.
 * Only after the snapshot exists does anything touch a product.
 *
 * That ordering is what makes the whole thing recoverable: if the site falls
 * over mid-campaign, the snapshot already records what every item was before,
 * what it should become, and which rows were reached.
 */
final class ApplyService {

	/**
	 * Parent products snapshotted per build action.
	 */
	private const BUILD_PAGE_SIZE = 20;

	/**
	 * Minimum seconds between recovery passes triggered by an ordinary request.
	 *
	 * A shorter throttle was tried and reverted: it made every recovery pass
	 * that actually found something to reclaim re-enqueue it that much more
	 * often, and on this host that extra churn - on top of the concurrency
	 * this plugin already asks Action Scheduler for while a campaign is
	 * active - produced intermittent site-wide fatal errors rather than
	 * faster recovery. 60 seconds is the value this shipped and was tested
	 * with.
	 */
	private const RECOVERY_THROTTLE = 60;

	/**
	 * An in-progress action whose claim is older than this is a zombie: the
	 * worker that claimed it is gone and nothing will ever finish it.
	 *
	 * See {@see RECOVERY_THROTTLE} - a much shorter value here was reverted
	 * for the same reason: it isn't the detection logic that is unsafe, it is
	 * how often this host can absorb the recovery pass actually acting on it.
	 */
	private const ZOMBIE_MAX_AGE = 600;

	/**
	 * @var CampaignRepository
	 */
	private $campaigns;

	/**
	 * @var ItemRepository
	 */
	private $items;

	/**
	 * @var PreviewService
	 */
	private $preview;

	/**
	 * @var Scheduler
	 */
	private $scheduler;

	/**
	 * @var BatchProcessor|null
	 */
	private $batches;

	/**
	 * @param CampaignRepository  $campaigns Campaign storage.
	 * @param ItemRepository      $items     Item storage.
	 * @param PreviewService      $preview   Preview generator.
	 * @param Scheduler           $scheduler Queue.
	 * @param BatchProcessor|null $batches   Inline batch runner.
	 */
	public function __construct(
		CampaignRepository $campaigns,
		ItemRepository $items,
		PreviewService $preview,
		Scheduler $scheduler,
		?BatchProcessor $batches = null
	) {
		$this->campaigns = $campaigns;
		$this->items     = $items;
		$this->preview   = $preview;
		$this->scheduler = $scheduler;
		$this->batches   = $batches;
	}

	/**
	 * Apply a draft campaign.
	 *
	 * @param int    $campaignId Campaign id.
	 * @param string $token      Preview token supplied by the browser.
	 * @param string $name       Campaign name.
	 * @return true|WP_Error
	 */
	public function apply( int $campaignId, string $token, string $name = '' ) {
		$campaign = $this->campaigns->find( $campaignId );

		if ( ! $campaign instanceof Campaign ) {
			return new WP_Error( 'saletide_not_found', __( 'Campaign not found.', 'saletide-for-woocommerce' ) );
		}

		// The token proves this Apply came from the preview of *this* campaign
		// configuration. It is an integrity check, not an authorisation check;
		// capability and nonce are verified separately before we ever get here.
		if ( ! hash_equals( $campaign->token(), $token ) ) {
			return new WP_Error(
				'saletide_stale_preview',
				__( 'This preview is out of date. Refresh the preview and try again.', 'saletide-for-woocommerce' )
			);
		}

		// An edit of an applied campaign is applied by the Pro edit service,
		// never snapshotted as a campaign of its own.
		if ( Campaign::KIND_CAMPAIGN !== $campaign->kind() ) {
			return new WP_Error(
				'saletide_not_a_campaign',
				__( 'This is an edit of another campaign. Edits are applied with Saletide Pro.', 'saletide-for-woocommerce' )
			);
		}

		if ( ! $campaign->isEditable() ) {
			return new WP_Error(
				'saletide_not_draft',
				sprintf(
					/* translators: %s: current campaign status. */
					__( 'This campaign has already been applied (status: %s).', 'saletide-for-woocommerce' ),
					$campaign->statusLabel()
				)
			);
		}

		if ( ! $this->scheduler->isAvailable() ) {
			return new WP_Error(
				'saletide_no_scheduler',
				__( 'Action Scheduler is not available. It normally ships with WooCommerce; Saletide will not run a bulk price change without a working background queue.', 'saletide-for-woocommerce' )
			);
		}

		// The conditional UPDATE is the lock. A second Apply - another admin, a
		// double-click, a resubmitted form - matches zero rows and stops here.
		$won = $this->campaigns->transition(
			$campaignId,
			array( Campaign::STATUS_DRAFT ),
			Campaign::STATUS_QUEUED,
			array( 'started_at' => Dates::nowUtc() )
		);

		if ( ! $won ) {
			return new WP_Error(
				'saletide_already_running',
				__( 'This campaign was already started by another request.', 'saletide-for-woocommerce' )
			);
		}

		if ( '' !== $name ) {
			$this->campaigns->update( $campaignId, array( 'name' => $name ) );
		}

		$this->campaigns->update(
			$campaignId,
			array(
				'build_cursor'    => 0,
				'total_items'     => 0,
				'processed_items' => 0,
				'succeeded_items' => 0,
				'failed_items'    => 0,
				'skipped_items'   => 0,
				'conflict_items'  => 0,
				'built_batches'   => 0,
			)
		);

		$this->buildInline( $campaignId );

		Logger::info(
			'Campaign queued.',
			array(
				'campaign_id' => $campaignId,
				'user_id'     => get_current_user_id(),
			)
		);

		return true;
	}

	/**
	 * Snapshot one page of products into the campaign item table.
	 *
	 * Called by the queue. Re-entrant: rows already snapshotted for a product
	 * are skipped (see ItemRepository::insertMany), so an Action Scheduler
	 * retry or a resume pass can never duplicate the snapshot.
	 *
	 * The build chain is a queue action per page, each enqueuing the next.
	 * If a page's action dies - timeout, fatal, anything - the chain stops and
	 * the campaign would sit in "building" forever. Two things make that
	 * recoverable:
	 *
	 *   1. The page number is persisted on the campaign row (build_page), so
	 *      the resume pass knows exactly where to restart.
	 *   2. Re-snapshotting a page is idempotent (per-product guard in
	 *      ItemRepository::insertMany), so a resumed or retried page can never
	 *      duplicate rows or corrupt the cursor.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $page       Page of parent products.
	 */
	public function buildPage( int $campaignId, int $page ): void {
		try {
			$more = $this->snapshotPage( $campaignId, $page );
		} catch ( Throwable $e ) {
			Logger::error(
				'Build page failed; it will be retried by the resume pass.',
				array(
					'campaign_id' => $campaignId,
					'page'        => $page,
					'error'       => $e->getMessage(),
				)
			);

			// Leave build_page one behind so the resume pass retries this
			// exact page. Do not finalise: a transient failure (database
			// hiccup, a third-party hook) must not silently truncate the
			// snapshot a price campaign is built on.
			$this->campaigns->update( $campaignId, array( 'build_page' => max( 0, $page - 1 ) ) );

			return;
		}

		if ( $more ) {
			$this->scheduler->enqueueBuild( $campaignId, $page + 1 );
		}
	}

	/**
	 * Build a campaign's item snapshot synchronously inside the apply request.
	 *
	 * The old flow enqueued one queue action per build page, which on a busy
	 * queue could wait minutes between pages. The snapshot itself is only a few
	 * SELECTs and one bulk INSERT per page, so doing it inline turns the whole
	 * "queued - building" phase into part of the apply request: the campaign is
	 * either running or finished by the time the browser gets its response.
	 *
	 * If anything throws, the async chain takes over from the failed page so
	 * a snapshot is never lost to a partial build.
	 *
	 * @param int $campaignId Campaign id.
	 */
	private function buildInline( int $campaignId ): void {
		$page = 1;

		while ( true ) {
			try {
				$more = $this->snapshotPage( $campaignId, $page );
			} catch ( Throwable $e ) {
				Logger::error(
					'Inline build failed; falling back to the queue.',
					array(
						'campaign_id' => $campaignId,
						'page'        => $page,
						'error'       => $e->getMessage(),
					)
				);

				$this->scheduler->enqueueBuild( $campaignId, $page );

				return;
			}

			if ( ! $more ) {
				$this->finishBuild( $campaignId );

				return;
			}

			++$page;
		}
	}

	/**
	 * Snapshot one page of products into the campaign item table.
	 *
	 * Called by the queue (buildPage) or inline (buildInline). Re-entrant:
	 * rows already snapshotted for a product are skipped (see
	 * ItemRepository::insertMany), so an Action Scheduler retry or a resume
	 * pass can never duplicate the snapshot.
	 *
	 * The page number is persisted on the campaign row (build_page), so the
	 * resume pass knows exactly where to restart a chain that died, and
	 * re-snapshotting a page is idempotent (per-product guard in
	 * ItemRepository::insertMany), so a resumed or retried page can never
	 * duplicate rows or corrupt the cursor.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $page       Page of parent products.
	 * @return bool True when more pages remain, false when the build finished.
	 */
	private function snapshotPage( int $campaignId, int $page ): bool {
		$campaign = $this->campaigns->find( $campaignId );

		if ( ! $campaign instanceof Campaign ) {
			return false;
		}

		if ( ! in_array( $campaign->status(), array( Campaign::STATUS_QUEUED, Campaign::STATUS_BUILDING ), true ) ) {
			Logger::warning(
				'Build skipped: campaign is no longer building.',
				array(
					'campaign_id' => $campaignId,
					'status'      => $campaign->status(),
				)
			);
			return false;
		}

		if ( Campaign::STATUS_QUEUED === $campaign->status() ) {
			$this->campaigns->transition( $campaignId, array( Campaign::STATUS_QUEUED ), Campaign::STATUS_BUILDING );
		}

		$result = $this->preview->page( $campaign, $page, self::BUILD_PAGE_SIZE );

		$batchSize = Settings::batchSize();
		$cursor    = (int) $campaign->get( 'build_cursor', 0 );

		$itemRows = array();
		foreach ( $result['rows'] as $row ) {
			// Batch numbers are assigned from a running item counter so batches
			// stay evenly sized regardless of how many variations each product
			// happens to have.
			$batchNo    = intdiv( $cursor, $batchSize );
			$itemRows[] = $row->toItemRow( $campaignId, $batchNo );
			++$cursor;
		}

		if ( array() !== $itemRows ) {
			$this->items->insertMany( $itemRows );
		}

		$this->campaigns->update(
			$campaignId,
			array(
				'build_cursor' => $cursor,
				'build_page'   => $page,
				'build_pages'  => (int) $result['pages'],
			)
		);

		return $page < (int) $result['pages'];
	}

	/**
	 * Restart builds that died mid-way and were never resumed.
	 *
	 * A campaign in "queued" or "building" with no queued or in-progress build
	 * action is stuck: either its last build action timed out before enqueuing
	 * the next page, or an exception killed the chain. This re-enqueues the
	 * next page from the persisted build_page marker. Idempotent by design:
	 * re-snapshotting a page that already ran inserts nothing (the per-product
	 * guard in ItemRepository::insertMany), and the next page's action is what
	 * finishes the build.
	 *
	 * Throttled so a busy admin page cannot flood the queue.
	 */
	public function resumeStuckBuilds(): void {
		if ( ! $this->scheduler->isAvailable() ) {
			return;
		}

		$lastRun = (int) get_transient( 'saletide_build_resume_ts' );
		if ( time() - $lastRun < self::RECOVERY_THROTTLE ) {
			return;
		}
		set_transient( 'saletide_build_resume_ts', time(), 5 * MINUTE_IN_SECONDS );

		$result = $this->campaigns->all(
			array(
				'status' => array( Campaign::STATUS_QUEUED, Campaign::STATUS_BUILDING ),
				'per_page' => 50,
			)
		);

		foreach ( $result['items'] as $campaign ) {
			if ( $this->scheduler->hasQueuedBuild( $campaign->id() ) ) {
				continue;
			}

			$page = max( 1, (int) $campaign->get( 'build_page', 0 ) + 1 );

			$this->scheduler->enqueueBuild( $campaign->id(), $page );

			Logger::info(
				'Resumed stalled build.',
				array(
					'campaign_id' => $campaign->id(),
					'page'        => $page,
				)
			);
		}
	}

	/**
	 * Re-queue execution and rollback batches that stalled and were never
	 * recovered.
	 *
	 * A campaign can stall on the batch level even though the build completed
	 * fine. Action Scheduler's own stuck-action watchdog is meant to mark a
	 * dead batch action failed, but it only runs inside a queue-runner cycle
	 * and has been observed taking upwards of ten minutes to fire on real
	 * hosting - far too slow to rely on alone. The rows that attempt claimed
	 * stay "claimed" (or "applied", for a rollback) with no owner in the
	 * meantime, and the campaign sits at an honest-looking percentage that
	 * never moves.
	 *
	 * This pass finds those batches three ways - abandoned claims / remaining
	 * applied rows, actions Action Scheduler already marked failed, and
	 * in-progress actions whose claim has outlived {@see ZOMBIE_MAX_AGE} - and
	 * enqueues a fresh action for each, without waiting on Action Scheduler's
	 * own watchdog. Every write stays guarded by the per-item checksum, so a
	 * recovered batch can never apply a discount twice or restore a price
	 * that has since been edited.
	 *
	 * Idempotent: a batch with a queued or in-progress action is skipped, so
	 * the pass can never double-enqueue a live batch. Throttled so a busy
	 * request cannot flood the queue.
	 */
	public function recoverStuckBatches(): void {
		if ( ! $this->scheduler->isAvailable() ) {
			return;
		}

		$lastRun = (int) get_transient( 'saletide_batch_recover_ts' );
		if ( time() - $lastRun < self::RECOVERY_THROTTLE ) {
			return;
		}
		set_transient( 'saletide_batch_recover_ts', time(), 5 * MINUTE_IN_SECONDS );

		$result = $this->campaigns->all(
			array(
				'status'   => array( Campaign::STATUS_RUNNING, Campaign::STATUS_ROLLING_BACK ),
				'per_page' => 50,
			)
		);

		foreach ( $result['items'] as $campaign ) {
			if ( Campaign::STATUS_ROLLING_BACK === $campaign->status() ) {
				$this->recoverRollbackBatches( $campaign->id() );
				continue;
			}

			$this->recoverExecutionBatches( $campaign->id() );
		}
	}

	/**
	 * Re-queue execution batches for one running campaign.
	 *
	 * A batch needs a fresh action when any of three things is true:
	 *
	 *  - its rows carry claims older than the reclaim cutoff (the claiming
	 *    process is dead; nothing will ever run that batch again),
	 *  - Action Scheduler already marked its action failed (its own watchdog
	 *    got there eventually, however long that took),
	 *  - its action is "in-progress" but the claim is older than
	 *    {@see ZOMBIE_MAX_AGE} (a runner stuck inside a dead process never
	 *    cycles, so Action Scheduler's watchdog may never get a chance to fail
	 *    it - this notices the zombie directly rather than waiting on it).
	 *
	 * Zombie actions are deleted before re-enqueueing so two runs never race.
	 * The fresh run is idempotent either way: it claims nothing already
	 * pending, reclaims only abandoned claims, and every write is guarded by
	 * the per-item source checksum.
	 *
	 * @param int $campaignId Campaign id.
	 */
	private function recoverExecutionBatches( int $campaignId ): void {
		$stale  = $this->items->staleClaimedBatches(
			$campaignId,
			gmdate( Dates::FORMAT, time() - BatchProcessor::STALE_CLAIM_AGE )
		);
		$failed = $this->scheduler->failedBatches( $campaignId );

		$zombies = $this->scheduler->zombieActions( Scheduler::HOOK_BATCH, $campaignId, self::ZOMBIE_MAX_AGE );
		$ids     = array();
		foreach ( $zombies as $zombie ) {
			$ids[] = $zombie['id'];
			$stale[] = $zombie['batch'];
		}
		$this->scheduler->deleteActions( $ids );

		$batches = array_values( array_unique( array_merge( $stale, $failed ) ) );
		sort( $batches );

		foreach ( $batches as $batchNo ) {
			if ( $this->scheduler->hasQueuedBatch( $campaignId, $batchNo ) ) {
				continue;
			}

			$this->scheduler->clearFailedBatch( $campaignId, $batchNo );
			$this->scheduler->enqueueBatch( $campaignId, $batchNo );

			Logger::info(
				'Recovered stalled execution batch.',
				array(
					'campaign_id' => $campaignId,
					'batch'       => $batchNo,
				)
			);
		}
	}

	/**
	 * Re-queue rollback batches for one rolling-back campaign.
	 *
	 * A rollback stalls exactly like an execution: a batch action dies and
	 * nothing ever runs its rows again. The signals are mirrored - applied rows
	 * still present, failed actions, zombie in-progress claims - and so is the
	 * cure: delete the dead action, enqueue a fresh one. The fresh run restores
	 * rows the same way the original did (the stored "before" values, guarded
	 * by the post-apply checksum), and preserves the force flag the
	 * administrator chose the first time.
	 *
	 * @param int $campaignId Campaign id.
	 */
	private function recoverRollbackBatches( int $campaignId ): void {
		$remaining = $this->items->remainingAppliedBatches( $campaignId );
		$failed    = $this->scheduler->failedRollbackBatches( $campaignId );

		$zombies = $this->scheduler->zombieActions( Scheduler::HOOK_ROLLBACK, $campaignId, self::ZOMBIE_MAX_AGE );
		$ids     = array();
		foreach ( $zombies as $zombie ) {
			$ids[] = $zombie['id'];
			$remaining[] = $zombie['batch'];
		}
		$this->scheduler->deleteActions( $ids );

		$batches = array_values( array_unique( array_merge( $remaining, $failed ) ) );
		sort( $batches );

		foreach ( $batches as $batchNo ) {
			if ( $this->scheduler->hasQueuedRollback( $campaignId, $batchNo ) ) {
				continue;
			}

			// Read the original force choice before the failed action is
			// deleted - it is the only record of what the administrator asked for.
			$force = $this->scheduler->rollbackForceFor( $campaignId, $batchNo );

			$this->scheduler->clearFailedRollback( $campaignId, $batchNo );
			$this->scheduler->enqueueRollback( $campaignId, $batchNo, $force );

			Logger::info(
				'Recovered stalled rollback batch.',
				array(
					'campaign_id' => $campaignId,
					'batch'       => $batchNo,
				)
			);
		}
	}

	/**
	 * Snapshot complete: either start now or wait for the scheduled time.
	 *
	 * @param int $campaignId Campaign id.
	 */
	private function finishBuild( int $campaignId ): void {
		$campaign = $this->campaigns->find( $campaignId );

		if ( ! $campaign instanceof Campaign ) {
			return;
		}

		$counts     = $this->campaigns->recountItems( $campaignId );
		$maxBatch   = $this->items->maxBatchNo( $campaignId );
		$batchCount = $counts['total_items'] > 0 ? $maxBatch + 1 : 0;

		$this->campaigns->update( $campaignId, array( 'total_batches' => $batchCount ) );

		if ( 0 === $counts['total_items'] ) {
			$this->campaigns->transition(
				$campaignId,
				array( Campaign::STATUS_BUILDING ),
				Campaign::STATUS_COMPLETED,
				array( 'completed_at' => Dates::nowUtc() )
			);
			Logger::warning( 'Campaign matched no items.', array( 'campaign_id' => $campaignId ) );
			return;
		}

		Logger::info(
			'Campaign snapshot complete.',
			array(
				'campaign_id' => $campaignId,
				'items'       => $counts['total_items'],
				'batches'     => $batchCount,
			)
		);

		$deferred  = 'deferred_write' === Settings::get( 'schedule_mode', 'native_dates' );
		$startAt   = $campaign->startAt();
		$startsLater = $deferred && Dates::isFuture( $startAt );

		if ( ! $deferred ) {
			$this->scheduleExpiry( $campaign );
		}

		if ( $startsLater ) {
			$timestamp = Dates::utcToTimestamp( $startAt );

			if ( null !== $timestamp && $this->scheduler->scheduleStart( $campaignId, $timestamp ) ) {
				$this->campaigns->transition( $campaignId, array( Campaign::STATUS_BUILDING ), Campaign::STATUS_SCHEDULED );
				Logger::info(
					'Campaign scheduled for deferred write.',
					array(
						'campaign_id' => $campaignId,
						'start_at'    => $startAt,
					)
				);
				return;
			}
		}

		$this->startRun( $campaignId, array( Campaign::STATUS_BUILDING, Campaign::STATUS_SCHEDULED ) );
	}

	/**
	 * Queue the sweep that takes this campaign's sale back off again.
	 *
	 * Native-dates mode hands the end timing to WooCommerce, which queues one
	 * wc_product_end_scheduled_sale action per product. Those actions run and
	 * revert nothing on WooCommerce 11.0.1, and translated products never get
	 * one at all; {@see \Saletide\Products\SaleExpiryService} documents both
	 * failures. The campaign therefore books its own sweep for the same moment.
	 *
	 * Scheduled here, at the end of the build, rather than when the campaign
	 * finishes writing: the end time is already known and fixed, while
	 * completion happens somewhere out in the queue where this service is not
	 * the one holding the campaign.
	 *
	 * Left in place if the campaign is later cancelled or rolled back. The
	 * sweep only touches products WooCommerce itself reports as having an
	 * ended sale, and a rollback restores each product's original sale dates -
	 * so after one there is nothing for the sweep to find, and unscheduling it
	 * would risk stranding a different campaign that shares the same end time.
	 *
	 * @param Campaign $campaign Campaign being started.
	 */
	private function scheduleExpiry( Campaign $campaign ): void {
		$endAt = $campaign->endAt();

		if ( ! Dates::isFuture( $endAt ) ) {
			return;
		}

		$timestamp = Dates::utcToTimestamp( $endAt );

		if ( null === $timestamp || ! $this->scheduler->scheduleExpiry( $timestamp ) ) {
			Logger::warning(
				'Could not schedule sale expiry; falling back to daily maintenance.',
				array(
					'campaign_id' => $campaign->id(),
					'end_at'      => $endAt,
				)
			);

			return;
		}

		Logger::info(
			'Sale expiry scheduled.',
			array(
				'campaign_id' => $campaign->id(),
				'end_at'      => $endAt,
			)
		);
	}

	/**
	 * Move a built campaign into running and queue every batch.
	 *
	 * Small campaigns (up to {@see Scheduler::INLINE_LIMIT} items) run inline
	 * inside this request instead of waiting on the queue: their work is a
	 * handful of writes, and the queue round-trip - the next runner cycle,
	 * which on a busy queue can be minutes - is pure latency. A timeout mid-run
	 * is safe: recovery re-enqueues whatever the run left claimed.
	 *
	 * @param int      $campaignId Campaign id.
	 * @param string[] $from       Acceptable current statuses.
	 */
	public function startRun( int $campaignId, array $from = array( Campaign::STATUS_SCHEDULED ) ): void {
		$won = $this->campaigns->transition( $campaignId, $from, Campaign::STATUS_RUNNING );

		if ( ! $won ) {
			return;
		}

		$campaign = $this->campaigns->find( $campaignId );

		if ( ! $campaign instanceof Campaign ) {
			return;
		}

		$batches = max( 1, $campaign->totalBatches() );
		$total   = (int) $campaign->get( 'total_items', 0 );

		if ( $this->batches && $total > 0 && $total <= Scheduler::INLINE_LIMIT ) {
			$this->runInline( $campaignId, $batches );
			return;
		}

		for ( $batchNo = 0; $batchNo < $batches; $batchNo++ ) {
			$this->scheduler->enqueueBatch( $campaignId, $batchNo );
		}

		Logger::info(
			'Campaign execution queued.',
			array(
				'campaign_id' => $campaignId,
				'batches'     => $batches,
			)
		);
	}

	/**
	 * Run every batch synchronously, right where the run was started.
	 *
	 * Batch execution is idempotent (claim-based), so an inline run and a
	 * later queue run of the same batch can never double-apply anything; the
	 * final batch finishes the campaign before this method returns.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $batches    Number of batches.
	 */
	private function runInline( int $campaignId, int $batches ): void {
		Logger::info(
			'Campaign running inline.',
			array(
				'campaign_id' => $campaignId,
				'batches'     => $batches,
			)
		);

		for ( $batchNo = 0; $batchNo < $batches; $batchNo++ ) {
			$this->batches->runBatch( $campaignId, $batchNo );
		}
	}

	/**
	 * Delete every stale in-progress queue action in the plugin's group.
	 *
	 * Dead runs leave "in-progress" actions behind - Action Scheduler's own
	 * stuck-action watchdog only fires inside a runner cycle, and on busy
	 * hosting that has been observed to take ten minutes or more, sometimes
	 * never. The recovery pass cleans zombies for active campaigns, but
	 * finished campaigns keep theirs forever, and the queue grows unbounded:
	 * every AS query gets slower, and every later action waits its turn behind
	 * hundreds of corpses. This sweeps them all, campaign status notwithstanding.
	 *
	 * Throttled (ten minutes between passes - long enough to keep browser
	 * requests light, short enough to chew through a big backlog in hours
	 * rather than days), and only ever called from queue-side hooks, never
	 * from a browser request.
	 */
	public function sweepStaleActions(): void {
		if ( ! $this->scheduler->isAvailable() ) {
			Logger::debug( 'Sweep skipped: scheduler unavailable.' );
			return;
		}

		$lastRun = (int) get_transient( 'saletide_zombie_sweep_ts' );
		$age     = time() - $lastRun;

		if ( $age < 10 * MINUTE_IN_SECONDS ) {
			Logger::debug(
				'Sweep skipped: throttled.',
				array(
					'age' => $age,
				)
			);
			return;
		}
		set_transient( 'saletide_zombie_sweep_ts', time(), DAY_IN_SECONDS );

		$deleted = $this->scheduler->sweepStaleInProgress( self::ZOMBIE_MAX_AGE, 500 );

		if ( $deleted > 0 ) {
			Logger::info(
				'Swept stale queue actions.',
				array(
					'deleted' => $deleted,
				)
			);
		}
	}

	/**
	 * Re-queue failed and conflicted items.
	 *
	 * @param int $campaignId Campaign id.
	 * @return int|WP_Error Number of items re-queued.
	 */
	public function retryFailed( int $campaignId ) {
		$campaign = $this->campaigns->find( $campaignId );

		if ( ! $campaign instanceof Campaign ) {
			return new WP_Error( 'saletide_not_found', __( 'Campaign not found.', 'saletide-for-woocommerce' ) );
		}

		if ( $campaign->isActive() ) {
			return new WP_Error( 'saletide_busy', __( 'This campaign is still running.', 'saletide-for-woocommerce' ) );
		}

		$reset = $this->items->resetFailed( $campaignId );

		if ( 0 === $reset ) {
			return new WP_Error( 'saletide_nothing_to_retry', __( 'There are no failed items to retry.', 'saletide-for-woocommerce' ) );
		}

		$this->campaigns->transition(
			$campaignId,
			array( Campaign::STATUS_PARTIALLY_FAILED, Campaign::STATUS_COMPLETED, Campaign::STATUS_FAILED ),
			Campaign::STATUS_RUNNING
		);

		$batches = max( 1, $campaign->totalBatches() );
		for ( $batchNo = 0; $batchNo < $batches; $batchNo++ ) {
			$this->scheduler->enqueueBatch( $campaignId, $batchNo );
		}

		Logger::info(
			'Retrying failed items.',
			array(
				'campaign_id' => $campaignId,
				'items'       => $reset,
			)
		);

		return $reset;
	}

	/**
	 * Cancel queued or running work.
	 *
	 * Already-written items stay written - cancelling is not rolling back. The
	 * campaign remains rollback-able, which is the honest way to undo it.
	 *
	 * @param int $campaignId Campaign id.
	 * @return true|WP_Error
	 */
	public function cancel( int $campaignId ) {
		$campaign = $this->campaigns->find( $campaignId );

		if ( ! $campaign instanceof Campaign ) {
			return new WP_Error( 'saletide_not_found', __( 'Campaign not found.', 'saletide-for-woocommerce' ) );
		}

		if ( ! $campaign->isCancellable() ) {
			return new WP_Error( 'saletide_not_cancellable', __( 'This campaign cannot be cancelled.', 'saletide-for-woocommerce' ) );
		}

		$this->scheduler->cancelCampaign( $campaignId );

		$this->campaigns->transition(
			$campaignId,
			array( Campaign::STATUS_QUEUED, Campaign::STATUS_BUILDING, Campaign::STATUS_SCHEDULED, Campaign::STATUS_RUNNING ),
			Campaign::STATUS_CANCELLED,
			array( 'completed_at' => Dates::nowUtc() )
		);

		$this->campaigns->recountItems( $campaignId );

		Logger::info( 'Campaign cancelled.', array( 'campaign_id' => $campaignId ) );

		return true;
	}
}
