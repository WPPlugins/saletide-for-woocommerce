<?php
/**
 * Action Scheduler integration.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Queue;

use Saletide\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps Action Scheduler so the rest of the plugin never calls it directly.
 *
 * Action Scheduler ships inside WooCommerce, so it is effectively always
 * present. It is still treated as optional here, because "effectively always"
 * is not "always", and the failure mode of assuming it - one synchronous request
 * trying to write several thousand products - is exactly the outcome this
 * plugin exists to avoid.
 *
 * Every action carries a campaign id and a batch number. Never a serialised
 * payload: an action argument that contains prices would be a second, divergent
 * copy of the snapshot that is already in the database.
 */
final class Scheduler {

	// The group and hook names keep the former salepilot prefix, because actions
	// already queued under them must still run (see Schema::VERSION_OPTION).
	public const GROUP = 'salepilot';

	public const HOOK_BUILD    = 'salepilot_build_campaign';
	public const HOOK_START    = 'salepilot_start_campaign';
	public const HOOK_BATCH    = 'salepilot_run_batch';
	public const HOOK_ROLLBACK = 'salepilot_rollback_batch';
	public const HOOK_EXPIRE   = 'salepilot_expire_sales';

	/**
	 * The largest campaign that may run inline when Action Scheduler is absent.
	 */
	public const INLINE_LIMIT = 200;

	/**
	 * Is Action Scheduler available?
	 */
	public function isAvailable(): bool {
		return function_exists( 'as_enqueue_async_action' )
			&& function_exists( 'as_schedule_single_action' )
			&& function_exists( 'as_unschedule_all_actions' );
	}

	/**
	 * Action Scheduler version, when discoverable.
	 */
	public function version(): string {
		if ( class_exists( \ActionScheduler_Versions::class ) ) {
			$versions = \ActionScheduler_Versions::instance();
			if ( method_exists( $versions, 'latest_version' ) ) {
				return (string) $versions->latest_version();
			}
		}

		return $this->isAvailable() ? __( 'available', 'saletide-for-woocommerce' ) : '';
	}

	/**
	 * Queue the next page of campaign building.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $page       Page of parent products to snapshot.
	 */
	public function enqueueBuild( int $campaignId, int $page ): bool {
		return $this->enqueue( self::HOOK_BUILD, array( $campaignId, $page ) );
	}

	/**
	 * Queue one execution batch.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $batchNo    Batch number.
	 */
	public function enqueueBatch( int $campaignId, int $batchNo ): bool {
		return $this->enqueue( self::HOOK_BATCH, array( $campaignId, $batchNo ) );
	}

	/**
	 * Queue one rollback batch.
	 *
	 * @param int  $campaignId Campaign id.
	 * @param int  $batchNo    Batch number.
	 * @param bool $force      Restore past detected conflicts.
	 */
	public function enqueueRollback( int $campaignId, int $batchNo, bool $force = false ): bool {
		return $this->enqueue( self::HOOK_ROLLBACK, array( $campaignId, $batchNo, $force ? 1 : 0 ) );
	}

	/**
	 * Schedule a campaign to begin writing at a future time.
	 *
	 * Only used in deferred-write mode; the default native-dates mode writes
	 * immediately and lets WooCommerce's own sale-date handling do the timing.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $timestamp  Unix timestamp (UTC).
	 */
	public function scheduleStart( int $campaignId, int $timestamp ): bool {
		if ( ! $this->isAvailable() ) {
			return false;
		}

		as_schedule_single_action( $timestamp, self::HOOK_START, array( $campaignId ), self::GROUP );

		return true;
	}

	/**
	 * Schedule the end-of-sale sweep for a campaign's end date.
	 *
	 * Native-dates mode writes _sale_price_dates_to and leaves the timing to
	 * WooCommerce. On WooCommerce 11.0.1 the per-product actions WooCommerce
	 * queues for that are a no-op for variations, and are never queued at all
	 * for translated products - see {@see \Saletide\Products\SaleExpiryService}.
	 * So the campaign schedules its own sweep for the same moment rather than
	 * trusting them.
	 *
	 * The action carries no campaign id: the sweep reverts whatever WooCommerce
	 * reports as ended at the moment it runs, which is the only definition that
	 * stays correct when campaigns overlap or a product's dates were changed by
	 * hand afterwards.
	 *
	 * Deduplication is per end time, not per hook. Two campaigns ending at the
	 * same moment need one sweep between them, but a campaign ending later needs
	 * its own - matching on the hook alone would let an already-pending sweep for
	 * 18:00 suppress the one 22:00 needs, and after the first ran there would be
	 * nothing scheduled for the second.
	 *
	 * @param int $timestamp Unix timestamp (UTC).
	 */
	public function scheduleExpiry( int $timestamp ): bool {
		if ( ! $this->isAvailable() || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}

		$identical = as_get_scheduled_actions(
			array(
				'hook'         => self::HOOK_EXPIRE,
				'args'         => array(),
				'group'        => self::GROUP,
				'status'       => \ActionScheduler_Store::STATUS_PENDING,
				'date'         => gmdate( 'Y-m-d H:i:s', $timestamp ),
				'date_compare' => '=',
				'per_page'     => 1,
			),
			'ids'
		);

		if ( ! empty( $identical ) ) {
			return true;
		}

		as_schedule_single_action( $timestamp, self::HOOK_EXPIRE, array(), self::GROUP );

		return true;
	}

	/**
	 * Enqueue an async action.
	 *
	 * @param string $hook Hook name.
	 * @param array  $args Positional arguments.
	 */
	private function enqueue( string $hook, array $args ): bool {
		if ( ! $this->isAvailable() ) {
			return false;
		}

		as_enqueue_async_action( $hook, $args, self::GROUP );

		return true;
	}

	/**
	 * Cancel every queued action for a campaign.
	 *
	 * @param int $campaignId Campaign id.
	 */
	public function cancelCampaign( int $campaignId ): void {
		if ( ! $this->isAvailable() ) {
			return;
		}

		foreach ( array( self::HOOK_BUILD, self::HOOK_START, self::HOOK_BATCH, self::HOOK_ROLLBACK ) as $hook ) {
			// Actions are identified by their first argument, the campaign id;
			// AS matches on a prefix of the argument list.
			as_unschedule_all_actions( $hook, array( $campaignId ), self::GROUP );
		}

		Logger::info( 'Cancelled queued actions.', array( 'campaign_id' => $campaignId ) );
	}

	/**
	 * How many actions this plugin has pending.
	 */
	public function pendingCount(): int {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return 0;
		}

		$actions = as_get_scheduled_actions(
			array(
				'group'    => self::GROUP,
				'status'   => 'pending',
				'per_page' => 200,
			),
			'ids'
		);

		return is_array( $actions ) ? count( $actions ) : 0;
	}

	/**
	 * Is a build action queued or running for this campaign?
	 *
	 * Used by the resume pass to decide whether a campaign's build chain is
	 * alive. A build action's real args are (campaign id, page), so this has
	 * to ask Action Scheduler to match the campaign id as a *prefix* -
	 * 'partial_args_matching' => 'like' - rather than the default exact match,
	 * which would compare a one-element filter against a two-element action
	 * and never match anything.
	 *
	 * @param int $campaignId Campaign id.
	 */
	public function hasQueuedBuild( int $campaignId ): bool {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}

		$actions = as_get_scheduled_actions(
			array(
				'group'                 => self::GROUP,
				'hook'                  => self::HOOK_BUILD,
				'args'                  => array( $campaignId ),
				'partial_args_matching' => 'like',
				'status'                => array( 'pending', 'in-progress' ),
				'per_page'              => 1,
			),
			'ids'
		);

		return is_array( $actions ) && count( $actions ) > 0;
	}

	/**
	 * Is a batch action queued or running for this campaign batch?
	 *
	 * Used by the recovery pass to avoid enqueuing a duplicate action while a
	 * live one is still working. Action Scheduler matches arguments as a
	 * prefix, so (campaign id, batch number) matches exactly that batch.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $batchNo    Batch number.
	 */
	public function hasQueuedBatch( int $campaignId, int $batchNo ): bool {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}

		$actions = as_get_scheduled_actions(
			array(
				'group'    => self::GROUP,
				'hook'     => self::HOOK_BATCH,
				'args'     => array( $campaignId, $batchNo ),
				'status'   => array( 'pending', 'in-progress' ),
				'per_page' => 1,
			),
			'ids'
		);

		return is_array( $actions ) && count( $actions ) > 0;
	}

	/**
	 * Batch numbers whose actions Action Scheduler marked failed.
	 *
	 * The stuck-action watchdog marks anything in-progress for more than a few
	 * minutes as failed and never re-runs it. Those batches stall the campaign
	 * unless something re-queues them, which is what the recovery pass does.
	 *
	 * A batch action's real args are (campaign id, batch number), so matching
	 * on the campaign id alone needs 'partial_args_matching' => 'like' - the
	 * default is an exact match on the whole args array, which a one-element
	 * filter would never satisfy against a two-element action. Without this,
	 * the query silently returns nothing and no failed batch is ever found.
	 *
	 * @param int $campaignId Campaign id.
	 * @return int[] Batch numbers with failed actions.
	 */
	public function failedBatches( int $campaignId ): array {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return array();
		}

		$actions = as_get_scheduled_actions(
			array(
				'group'                 => self::GROUP,
				'hook'                  => self::HOOK_BATCH,
				'args'                  => array( $campaignId ),
				'partial_args_matching' => 'like',
				'status'                => 'failed',
				'per_page'              => 500,
			)
		);

		$batches = array();
		foreach ( (array) $actions as $action ) {
			$args = $action->get_args();
			if ( isset( $args[1] ) ) {
				$batches[] = (int) $args[1];
			}
		}

		return array_values( array_unique( $batches ) );
	}

	/**
	 * Delete every failed batch action for one batch.
	 *
	 * Called right before re-enqueueing, so the queue does not accumulate a
	 * growing failed list for batches that have been recovered.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $batchNo    Batch number.
	 */
	public function clearFailedBatch( int $campaignId, int $batchNo ): void {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( \ActionScheduler::class ) ) {
			return;
		}

		$ids = as_get_scheduled_actions(
			array(
				'group'    => self::GROUP,
				'hook'     => self::HOOK_BATCH,
				'args'     => array( $campaignId, $batchNo ),
				'status'   => 'failed',
				'per_page' => 50,
			),
			'ids'
		);

		if ( ! is_array( $ids ) ) {
			return;
		}

		$store = \ActionScheduler::store();

		foreach ( $ids as $actionId ) {
			$store->delete_action( $actionId );
		}
	}

	/**
	 * Is a rollback action queued or running for this campaign batch?
	 *
	 * A rollback action's real args are (campaign id, batch number, force),
	 * so matching on just the first two needs 'partial_args_matching' => 'like'
	 * - an exact-match filter of two elements would never match a stored
	 * three-element args array.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $batchNo    Batch number.
	 */
	public function hasQueuedRollback( int $campaignId, int $batchNo ): bool {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}

		$actions = as_get_scheduled_actions(
			array(
				'group'                 => self::GROUP,
				'hook'                  => self::HOOK_ROLLBACK,
				'args'                  => array( $campaignId, $batchNo ),
				'partial_args_matching' => 'like',
				'status'                => array( 'pending', 'in-progress' ),
				'per_page'              => 1,
			),
			'ids'
		);

		return is_array( $actions ) && count( $actions ) > 0;
	}

	/**
	 * Batch numbers whose rollback actions Action Scheduler marked failed.
	 *
	 * See {@see failedBatches()}: this needs 'partial_args_matching' => 'like'
	 * for the same reason - a rollback action's real args are three elements
	 * (campaign id, batch number, force) and a one-element exact-match filter
	 * would never find it.
	 *
	 * @param int $campaignId Campaign id.
	 * @return int[] Batch numbers with failed actions.
	 */
	public function failedRollbackBatches( int $campaignId ): array {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return array();
		}

		$actions = as_get_scheduled_actions(
			array(
				'group'                 => self::GROUP,
				'hook'                  => self::HOOK_ROLLBACK,
				'args'                  => array( $campaignId ),
				'partial_args_matching' => 'like',
				'status'                => 'failed',
				'per_page'              => 500,
			)
		);

		$batches = array();
		foreach ( (array) $actions as $action ) {
			$args = $action->get_args();
			if ( isset( $args[1] ) ) {
				$batches[] = (int) $args[1];
			}
		}

		return array_values( array_unique( $batches ) );
	}

	/**
	 * Delete every failed rollback action for one batch.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $batchNo    Batch number.
	 */
	public function clearFailedRollback( int $campaignId, int $batchNo ): void {
		$this->deleteActions(
			$this->queryActionIds(
				self::HOOK_ROLLBACK,
				array( $campaignId, $batchNo ),
				'failed'
			)
		);
	}

	/**
	 * In-progress actions for a campaign that have outlived their claim.
	 *
	 * Action Scheduler's stuck-action watchdog is meant to fail these, but the
	 * watchdog only runs inside a queue-runner cycle - and a runner that is
	 * itself stuck inside a dead process never cycles. The recovery pass uses
	 * this to notice the zombie directly and clean it up.
	 *
	 * Called for both batch actions (args: campaign id, batch number) and
	 * rollback actions (args: campaign id, batch number, force), so this
	 * needs 'partial_args_matching' => 'like' to match the campaign id as a
	 * prefix - the default exact match would never find either.
	 *
	 * @param string $hook       Action hook.
	 * @param int    $campaignId Campaign id.
	 * @param int    $maxAge     Claim older than this many seconds is a zombie.
	 * @return array<int,array{id:int,batch:int}> Zombie action ids with batch numbers.
	 */
	public function zombieActions( string $hook, int $campaignId, int $maxAge ): array {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( \ActionScheduler::class ) ) {
			return array();
		}

		$actions = as_get_scheduled_actions(
			array(
				'group'                 => self::GROUP,
				'hook'                  => $hook,
				'args'                  => array( $campaignId ),
				'partial_args_matching' => 'like',
				'status'                => 'in-progress',
				'per_page'              => 100,
			)
		);

		if ( ! is_array( $actions ) ) {
			return array();
		}

		$store    = \ActionScheduler::store();
		$cutoff   = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$cutoff   = $cutoff->modify( '-' . (int) $maxAge . ' seconds' );
		$zombies  = array();

		foreach ( $actions as $action ) {
			$args = $action->get_args();

			if ( ! isset( $args[1] ) ) {
				continue;
			}

			$claim = $store->get_claim_by_action_id( $action->get_id() );

			if ( ! $claim ) {
				continue;
			}

			$claimDate = $claim->get_date();

			if ( $claimDate instanceof \DateTimeInterface && $claimDate < $cutoff ) {
				$zombies[] = array(
					'id'    => (int) $action->get_id(),
					'batch' => (int) $args[1],
				);
			}
		}

		return $zombies;
	}

	/**
	 * Delete a list of action ids.
	 *
	 * @param int[] $ids Action ids.
	 */
	public function deleteActions( array $ids ): void {
		if ( ! class_exists( \ActionScheduler::class ) || array() === $ids ) {
			return;
		}

		$store = \ActionScheduler::store();

		foreach ( $ids as $actionId ) {
			$store->delete_action( (int) $actionId );
		}
	}

	/**
	 * Action ids for one hook, args prefix and status.
	 *
	 * Callers pass a prefix of the real args (see clearFailedRollback(), which
	 * omits the trailing force flag), so this needs
	 * 'partial_args_matching' => 'like' - the default exact match would never
	 * match a stored args array with extra trailing elements.
	 *
	 * @param string $hook   Hook name.
	 * @param array  $args   Argument prefix.
	 * @param string $status Action status.
	 * @return int[]
	 */
	private function queryActionIds( string $hook, array $args, string $status ): array {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return array();
		}

		$ids = as_get_scheduled_actions(
			array(
				'group'                 => self::GROUP,
				'hook'                  => $hook,
				'args'                  => $args,
				'partial_args_matching' => 'like',
				'status'                => $status,
				'per_page'              => 50,
			),
			'ids'
		);

		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/**
	 * The force flag the original rollback for a batch was enqueued with.
	 *
	 * Re-enqueued batches keep the administrator's original decision: if the
	 * first attempt restored past conflicts, the recovery does too.
	 *
	 * The stored action's real args include a trailing force flag (campaign
	 * id, batch number, force), so matching on just the first two needs
	 * 'partial_args_matching' => 'like' - without it this never finds the
	 * action and always falls through to the "not forced" default below.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $batchNo    Batch number.
	 */
	public function rollbackForceFor( int $campaignId, int $batchNo ): bool {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}

		$actions = as_get_scheduled_actions(
			array(
				'group'                 => self::GROUP,
				'hook'                  => self::HOOK_ROLLBACK,
				'args'                  => array( $campaignId, $batchNo ),
				'partial_args_matching' => 'like',
				'status'                => array( 'failed', 'complete' ),
				'per_page'              => 1,
			)
		);

		foreach ( (array) $actions as $action ) {
			$args = $action->get_args();
			return ! empty( $args[2] );
		}

		return false;
	}

	/**
	 * Delete every in-progress action whose claim has outlived its age.
	 *
	 * Unlike {@see zombieActions()}, this takes no campaign filter: it sweeps
	 * the whole group, so the corpses left behind by campaigns that are long
	 * since finished finally get removed instead of bloating the queue
	 * forever. Deleting a live claim is safe because nothing alive outlives
	 * the caller's maxAge - Action Scheduler's own watchdog fails actions that
	 * run longer than a few minutes, so a claim older than the cutoff belongs
	 * to a dead process by definition. An in-progress action with no claim at
	 * all is equally dead: without a claim nothing can ever run it again.
	 *
	 * The oldest actions are inspected first, so repeated hourly passes always
	 * chew on the oldest corpses even when the queue is far larger than one
	 * pass can cover.
	 *
	 * @param int $maxAge Claim older than this many seconds is a zombie.
	 * @param int $limit  Maximum number of actions to inspect per pass.
	 * @return int Number of actions deleted.
	 */
	public function sweepStaleInProgress( int $maxAge, int $limit = 5000 ): int {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( \ActionScheduler::class ) ) {
			return 0;
		}

		$actions = as_get_scheduled_actions(
			array(
				'group'    => self::GROUP,
				'status'   => 'in-progress',
				'per_page' => $limit,
			)
		);

		$ids = as_get_scheduled_actions(
			array(
				'group'    => self::GROUP,
				'status'   => 'in-progress',
				'per_page' => $limit,
			),
			'ids'
		);

		$idsAll = as_get_scheduled_actions(
			array(
				'group'    => self::GROUP,
				'status'   => 'in-progress',
				'per_page' => -1,
			),
			'ids'
		);

		if ( ! is_array( $actions ) ) {
			return 0;
		}

		Logger::debug(
			'Sweep pass inspecting in-progress actions.',
			array(
				'found'   => count( $actions ),
				'ids'     => is_array( $ids ) ? count( $ids ) : 'not-array',
				'ids_all' => is_array( $idsAll ) ? count( $idsAll ) : 'not-array',
				'limit'   => $limit,
				'max_age' => $maxAge,
			)
		);

		$store  = \ActionScheduler::store();
		$cutoff = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$cutoff = $cutoff->modify( '-' . (int) $maxAge . ' seconds' );

		$deleted = 0;

		foreach ( $actions as $action ) {
			$claim = $store->get_claim_by_action_id( $action->get_id() );

			if ( $claim ) {
				$claimDate = $claim->get_date();

				if ( $claimDate instanceof \DateTimeInterface && $claimDate >= $cutoff ) {
					continue;
				}
			}

			$store->delete_action( $action->get_id() );
			++$deleted;
		}

		return $deleted;
	}

	/**
	 * Queue status summary for the Diagnostics screen.
	 *
	 * Counts the whole group without a cap: a per_page-limited query would
	 * report "500 in progress" when the real number is thousands, which turns
	 * a simple diagnostics number into a cover story for an unbounded queue.
	 *
	 * @return array<string,int>
	 */
	public function queueStatus(): array {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return array();
		}

		$statuses = array( 'pending', 'in-progress', 'complete', 'failed' );
		$summary  = array();

		foreach ( $statuses as $status ) {
			$actions            = as_get_scheduled_actions(
				array(
					'group'    => self::GROUP,
					'status'   => $status,
					'per_page' => -1,
				),
				'ids'
			);
			$summary[ $status ] = is_array( $actions ) ? count( $actions ) : 0;
		}

		return $summary;
	}
}
