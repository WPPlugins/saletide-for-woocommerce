<?php
/**
 * Campaign item (snapshot) persistence.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Campaigns;

use Saletide\Database\Schema;
use Saletide\Pricing\ItemPrices;
use Saletide\Support\Dates;
use Saletide\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * The audit snapshot: one row per price-bearing item per campaign.
 *
 * This table is the rollback guarantee. Before anything is written, every item's
 * exact prior state is recorded here, along with the exact value the campaign
 * intends to write. Rollback replays the stored "before"; it never recomputes.
 *
 * Batch claiming is a conditional UPDATE stamped with a claim token. A batch
 * that runs twice - Action Scheduler retry, a double-fired action, an admin
 * hitting retry mid-run - finds no pending rows the second time and does
 * nothing. That is what makes a percentage campaign safe to re-run: it cannot
 * apply -20% to an already-discounted price, because it never recalculates.
 */
final class ItemRepository {

	public const STATUS_PENDING     = 'pending';
	public const STATUS_CLAIMED     = 'claimed';
	public const STATUS_APPLIED     = 'applied';
	public const STATUS_SKIPPED     = 'skipped';
	public const STATUS_EXCLUDED    = 'excluded';
	public const STATUS_FAILED      = 'failed';
	public const STATUS_CONFLICT    = 'conflict';
	public const STATUS_ROLLED_BACK = 'rolled_back';

	/**
	 * Taken out of an applied campaign afterwards (Pro). Its price was restored
	 * if the campaign had written it, and the row stays as the record of both.
	 */
	public const STATUS_REMOVED = 'removed';

	/**
	 * Pending edit actions on an applied row (see queueEdit()).
	 */
	public const EDIT_REPRICE = 'reprice';
	public const EDIT_REMOVE  = 'remove';

	/**
	 * Columns an edit may rewrite on an applied row, and restores if the
	 * rewrite cannot happen. The source columns are deliberately not here: the
	 * price before the campaign never changes, whatever the campaign becomes.
	 *
	 * @var string[]
	 */
	public const EDITABLE_COLUMNS = array(
		'target_regular_price',
		'target_sale_price',
		'target_sale_from',
		'target_sale_to',
		'clears_sale',
		'raw_price',
		'base_price',
		'effective_discount',
		'resolved_operation',
		'resolved_amount',
		'resolved_rounding_mode',
		'resolved_rounding_config',
		'override_source',
		'campaign_rule',
		'parent_override',
		'variation_override',
		'exclusion_reason',
		'warnings',
	);

	/**
	 * Insert a page of snapshot rows.
	 *
	 * Idempotent per (campaign, product): if a row for a product already
	 * exists, it is left untouched. A build page that Action Scheduler retries
	 * after a timeout - or that the resume pass re-runs - must never duplicate
	 * the snapshot, because duplicates would inflate the campaign counters and
	 * the rollback guarantee ("one row per item") would silently break.
	 *
	 * @param array<int,array<string,mixed>> $rows Item rows.
	 * @return int Rows inserted.
	 */
	public function insertMany( array $rows ): int {
		global $wpdb;

		if ( array() === $rows ) {
			return 0;
		}

		$table       = Schema::items();
		$campaignId  = (int) $rows[0]['campaign_id'];
		$productIds  = array();
		$byProduct   = array();

		foreach ( $rows as $row ) {
			$productId              = (int) ( $row['product_id'] ?? 0 );
			$productIds[]           = $productId;
			$byProduct[ $productId ] = $row;
		}

		$productIds = array_values( array_unique( $productIds ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$placeholders = implode( ',', array_fill( 0, count( $productIds ), '%d' ) );
		$existing     = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT product_id FROM {$table} WHERE campaign_id = %d AND product_id IN ( {$placeholders} )",
				array_merge( array( $campaignId ), $productIds )
			)
		);
		// phpcs:enable

		$existing = array_map( 'intval', (array) $existing );
		$inserted = 0;

		foreach ( $productIds as $productId ) {
			if ( in_array( $productId, $existing, true ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			if ( $wpdb->insert( $table, $byProduct[ $productId ] ) ) {
				++$inserted;
			}
		}

		return $inserted;
	}

	/**
	 * Claim every pending row in a batch.
	 *
	 * @param int    $campaignId Campaign id.
	 * @param int    $batchNo    Batch number.
	 * @param string $token      Unique claim token for this run.
	 * @return int Rows claimed.
	 */
	public function claimBatch( int $campaignId, int $batchNo, string $token ): int {
		global $wpdb;

		$table = Schema::items();
		$now   = Dates::nowUtc();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				 SET status = %s, claim_token = %s, claimed_at = %s
				 WHERE campaign_id = %d AND batch_no = %d AND status = %s",
				self::STATUS_CLAIMED,
				$token,
				$now,
				$campaignId,
				$batchNo,
				self::STATUS_PENDING
			)
		);
		// phpcs:enable

		return (int) $wpdb->rows_affected;
	}

	/**
	 * Reclaim rows a previous, dead attempt left claimed.
	 *
	 * When Action Scheduler marks an in-progress action as failed - its stuck
	 * watchdog kills anything that has run for five minutes or more - the rows
	 * that attempt had claimed stay "claimed" forever, because nothing in the
	 * normal flow ever turns them back into "pending". The campaign then stalls
	 * with an honest-looking "N of M" that never moves again: this is exactly
	 * the failure the watchdog itself produces, and the retry it schedules
	 * finds nothing pending to claim.
	 *
	 * Any claim older than $staleBefore is treated as abandoned: the owning
	 * action has been marked failed by then, and the write itself is guarded by
	 * the per-item source checksum, so even a zombie process still running
	 * against the same rows would write identical values and mark the same rows
	 * applied twice, not apply twice.
	 *
	 * @param int    $campaignId  Campaign id.
	 * @param int    $batchNo     Batch number.
	 * @param string $token       New claim token for this run.
	 * @param string $staleBefore UTC cutoff; claims older than this are stolen.
	 * @return int Rows reclaimed.
	 */
	public function reclaimStale( int $campaignId, int $batchNo, string $token, string $staleBefore ): int {
		global $wpdb;

		$table = Schema::items();
		$now   = Dates::nowUtc();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				 SET status = %s, claim_token = %s, claimed_at = %s
				 WHERE campaign_id = %d AND batch_no = %d
				   AND status = %s AND claim_token != %s
				   AND ( claimed_at IS NULL OR claimed_at < %s )",
				self::STATUS_CLAIMED,
				$token,
				$now,
				$campaignId,
				$batchNo,
				self::STATUS_CLAIMED,
				$token,
				$staleBefore
			)
		);
		// phpcs:enable

		return (int) $wpdb->rows_affected;
	}

	/**
	 * Re-open failed and conflicted rows so they can be retried.
	 *
	 * @param int $campaignId Campaign id.
	 * @return int Rows reset.
	 */
	public function resetFailed( int $campaignId ): int {
		global $wpdb;

		$table = Schema::items();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				 SET status = %s, claim_token = '', error_message = NULL
				 WHERE campaign_id = %d AND status IN ( %s, %s, %s )",
				self::STATUS_PENDING,
				$campaignId,
				self::STATUS_FAILED,
				self::STATUS_CONFLICT,
				self::STATUS_CLAIMED
			)
		);
		// phpcs:enable

		return (int) $wpdb->rows_affected;
	}

	/**
	 * Batches that still carry abandoned claims.
	 *
	 * A batch action that died (watchdog timeout, fatal) leaves its claimed rows
	 * behind with no owner and no queued action; nothing in the normal flow ever
	 * turns them back into "pending". The recovery pass uses this to find the
	 * exact batches that need a fresh action - the same cutoff BatchProcessor
	 * uses when it reclaims stale claims, so a batch can never be recovered
	 * while its original run might still be alive.
	 *
	 * @param int    $campaignId Campaign id.
	 * @param string $cutoffUtc  UTC cutoff; claims older than this are abandoned.
	 * @return int[] Batch numbers with abandoned claims.
	 */
	public function staleClaimedBatches( int $campaignId, string $cutoffUtc ): array {
		global $wpdb;

		$table = Schema::items();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$batches = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT batch_no FROM {$table}
				 WHERE campaign_id = %d AND status = %s
				   AND claimed_at IS NOT NULL AND claimed_at < %s",
				$campaignId,
				self::STATUS_CLAIMED,
				$cutoffUtc
			)
		);
		// phpcs:enable

		return array_map( 'intval', (array) $batches );
	}

	/**
	 * Batches that still have applied rows - rollback work remaining.
	 *
	 * A rollback that stalls leaves applied rows behind; the recovery pass
	 * re-enqueues rollback actions for exactly these batches.
	 *
	 * @param int $campaignId Campaign id.
	 * @return int[] Batch numbers with applied rows.
	 */
	public function remainingAppliedBatches( int $campaignId ): array {
		global $wpdb;

		$table = Schema::items();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$batches = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT batch_no FROM {$table}
				 WHERE campaign_id = %d AND status = %s",
				$campaignId,
				self::STATUS_APPLIED
			)
		);
		// phpcs:enable

		return array_map( 'intval', (array) $batches );
	}

	/**
	 * Fetch the rows claimed under a token.
	 *
	 * @param int    $campaignId Campaign id.
	 * @param int    $batchNo    Batch number.
	 * @param string $token      Claim token.
	 * @return array<int,array<string,mixed>>
	 */
	public function claimedRows( int $campaignId, int $batchNo, string $token ): array {
		global $wpdb;

		$table = Schema::items();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				 WHERE campaign_id = %d AND batch_no = %d AND claim_token = %s AND status = %s
				 ORDER BY id ASC",
				$campaignId,
				$batchNo,
				$token,
				self::STATUS_CLAIMED
			),
			ARRAY_A
		);
		// phpcs:enable

		return (array) $rows;
	}

	/**
	 * Rows to restore during rollback.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $batchNo    Batch number.
	 * @return array<int,array<string,mixed>>
	 */
	public function appliedRows( int $campaignId, int $batchNo ): array {
		global $wpdb;

		$table = Schema::items();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				 WHERE campaign_id = %d AND batch_no = %d AND status = %s
				 ORDER BY id ASC",
				$campaignId,
				$batchNo,
				self::STATUS_APPLIED
			),
			ARRAY_A
		);
		// phpcs:enable

		return (array) $rows;
	}

	/**
	 * Update one item row.
	 *
	 * @param int                 $id   Item id.
	 * @param array<string,mixed> $data Column values.
	 */
	public function updateItem( int $id, array $data ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return false !== $wpdb->update( Schema::items(), $data, array( 'id' => $id ) );
	}

	/**
	 * Mark an item applied.
	 *
	 * @param int    $id       Item id.
	 * @param string $checksum Post-write checksum.
	 */
	public function markApplied( int $id, string $checksum ): bool {
		return $this->updateItem(
			$id,
			array(
				'status'              => self::STATUS_APPLIED,
				'applied_at'          => Dates::nowUtc(),
				'post_apply_checksum' => $checksum,
				'error_message'       => null,
				'edit_action'         => '',
				'edit_previous'       => null,
			)
		);
	}

	/**
	 * Mark an item rolled back.
	 *
	 * @param int    $id       Item id.
	 * @param string $checksum Post-restore checksum.
	 */
	public function markRolledBack( int $id, string $checksum ): bool {
		return $this->updateItem(
			$id,
			array(
				'status'              => self::STATUS_ROLLED_BACK,
				'post_apply_checksum' => $checksum,
				'error_message'       => null,
			)
		);
	}

	/**
	 * Mark an item as not-applied, with a reason.
	 *
	 * @param int    $id      Item id.
	 * @param string $status  STATUS_* constant.
	 * @param string $message Reason.
	 */
	public function markStatus( int $id, string $status, string $message = '' ): bool {
		return $this->updateItem(
			$id,
			array(
				'status'        => $status,
				'error_message' => '' === $message ? null : $message,
			)
		);
	}

	/**
	 * Paginated item list for the campaign detail screen.
	 *
	 * @param int    $campaignId Campaign id.
	 * @param int    $page       Page number.
	 * @param int    $perPage    Rows per page.
	 * @param string $status     Optional status filter.
	 * @return array{items:array,total:int,pages:int}
	 */
	public function page( int $campaignId, int $page = 1, int $perPage = 25, string $status = '' ): array {
		global $wpdb;

		$table   = Schema::items();
		$page    = max( 1, $page );
		$perPage = max( 1, min( 200, $perPage ) );

		$where  = array( 'campaign_id = %d' );
		$values = array( $campaignId );

		if ( '' !== $status ) {
			$where[]  = 'status = %s';
			$values[] = $status;
		}

		$whereSql = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $whereSql holds only fixed clauses with placeholders, matched by $values.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$whereSql}", ...$values )
		);

		$listValues = array_merge( $values, array( $perPage, ( $page - 1 ) * $perPage ) );
		$rows       = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$whereSql} ORDER BY parent_id ASC, id ASC LIMIT %d OFFSET %d",
				...$listValues
			),
			ARRAY_A
		);
		// phpcs:enable

		return array(
			'items' => (array) $rows,
			'total' => $total,
			'pages' => (int) ceil( $total / $perPage ),
		);
	}

	/**
	 * Every row of a campaign, streamed in chunks for CSV export.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $afterId    Return rows with an id greater than this.
	 * @param int $limit      Chunk size.
	 * @return array<int,array<string,mixed>>
	 */
	public function chunk( int $campaignId, int $afterId = 0, int $limit = 500 ): array {
		global $wpdb;

		$table = Schema::items();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE campaign_id = %d AND id > %d ORDER BY id ASC LIMIT %d",
				$campaignId,
				$afterId,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable

		return (array) $rows;
	}

	/**
	 * Item counts by status.
	 *
	 * @param int $campaignId Campaign id.
	 * @return array<string,int>
	 */
	public function countsByStatus( int $campaignId ): array {
		global $wpdb;

		$table = Schema::items();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT status, COUNT(*) AS total FROM {$table} WHERE campaign_id = %d GROUP BY status", $campaignId ),
			ARRAY_A
		);
		// phpcs:enable

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row['status'] ] = (int) $row['total'];
		}

		return $counts;
	}

	/**
	 * The highest batch number for a campaign.
	 *
	 * @param int $campaignId Campaign id.
	 */
	public function maxBatchNo( int $campaignId ): int {
		global $wpdb;

		$table = Schema::items();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT MAX(batch_no) FROM {$table} WHERE campaign_id = %d", $campaignId )
		);
		// phpcs:enable
	}

	/**
	 * Delete a campaign's rows for a set of products.
	 *
	 * Used only when an edit brings back a product that was removed from - or
	 * never written by - the campaign: its old row describes a price state that
	 * no longer exists, and insertMany() would otherwise keep it in place of the
	 * fresh snapshot.
	 *
	 * @param int   $campaignId Campaign id.
	 * @param int[] $productIds Product or variation IDs.
	 * @return int Rows deleted.
	 */
	public function deleteForProducts( int $campaignId, array $productIds ): int {
		global $wpdb;

		$productIds = array_values( array_unique( array_filter( array_map( 'intval', $productIds ) ) ) );

		if ( array() === $productIds ) {
			return 0;
		}

		$table        = Schema::items();
		$placeholders = implode( ',', array_fill( 0, count( $productIds ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE campaign_id = %d AND product_id IN ( {$placeholders} )",
				array_merge( array( $campaignId ), $productIds )
			)
		);
		// phpcs:enable

		return (int) $wpdb->rows_affected;
	}

	/**
	 * Every row of a campaign for a set of products or their parents.
	 *
	 * @param int   $campaignId Campaign id.
	 * @param int[] $parentIds  Parent product IDs; their variations are included.
	 * @return array<int,array<string,mixed>> Product id => row.
	 */
	public function rowsForParents( int $campaignId, array $parentIds ): array {
		global $wpdb;

		$parentIds = array_values( array_unique( array_filter( array_map( 'intval', $parentIds ) ) ) );

		if ( array() === $parentIds ) {
			return array();
		}

		$table        = Schema::items();
		$placeholders = implode( ',', array_fill( 0, count( $parentIds ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the %d list is built to match the id arrays passed.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				 WHERE campaign_id = %d AND ( product_id IN ( {$placeholders} ) OR parent_id IN ( {$placeholders} ) )",
				array_merge( array( $campaignId ), $parentIds, $parentIds )
			),
			ARRAY_A
		);
		// phpcs:enable

		$map = array();
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row['product_id'] ] = $row;
		}

		return $map;
	}

	/**
	 * Batches that still have rows waiting to be written.
	 *
	 * @param int $campaignId Campaign id.
	 * @return int[]
	 */
	public function pendingBatches( int $campaignId ): array {
		global $wpdb;

		$table = Schema::items();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$batches = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT batch_no FROM {$table} WHERE campaign_id = %d AND status = %s ORDER BY batch_no ASC",
				$campaignId,
				self::STATUS_PENDING
			)
		);
		// phpcs:enable

		return array_map( 'intval', (array) $batches );
	}

	/**
	 * Queue an edit to an applied row: rewrite its price, or take it out.
	 *
	 * The row goes back to pending so the ordinary batch machinery writes it.
	 * Everything the edit replaces is kept in edit_previous, so a write that
	 * cannot happen (the price was edited since, the product is gone) puts the
	 * row back exactly as it was - still applied, still covered by rollback.
	 *
	 * @param array<string,mixed> $row     Current row.
	 * @param string              $action  EDIT_REPRICE or EDIT_REMOVE.
	 * @param array<string,mixed> $changes New column values (reprice only).
	 */
	public function queueEdit( array $row, string $action, array $changes = array() ): bool {
		$previous = array();
		foreach ( self::EDITABLE_COLUMNS as $column ) {
			$previous[ $column ] = $row[ $column ] ?? null;
		}

		$data = array_intersect_key( $changes, array_flip( self::EDITABLE_COLUMNS ) );

		$data['status']        = self::STATUS_PENDING;
		$data['claim_token']   = '';
		$data['error_message'] = null;
		$data['edit_action']   = $action;
		$data['edit_previous'] = wp_json_encode( $previous );

		return $this->updateItem( (int) $row['id'], $data );
	}

	/**
	 * Put a row whose edit could not be written back to how it was.
	 *
	 * @param array<string,mixed> $row     Row as claimed.
	 * @param string              $message Why the edit did not happen.
	 */
	public function revertEdit( array $row, string $message ): bool {
		$previous = json_decode( (string) ( $row['edit_previous'] ?? '' ), true );
		$data     = is_array( $previous ) ? array_intersect_key( $previous, array_flip( self::EDITABLE_COLUMNS ) ) : array();

		$data['status']        = self::STATUS_APPLIED;
		$data['claim_token']   = '';
		$data['error_message'] = '' === $message ? null : $message;
		$data['edit_action']   = '';
		$data['edit_previous'] = null;

		return $this->updateItem( (int) $row['id'], $data );
	}

	/**
	 * Mark an item removed from its campaign.
	 *
	 * @param int $id Item id.
	 */
	public function markRemoved( int $id ): bool {
		return $this->updateItem(
			$id,
			array(
				'status'        => self::STATUS_REMOVED,
				'claim_token'   => '',
				'error_message' => null,
				'edit_action'   => '',
				'edit_previous' => null,
			)
		);
	}

	/**
	 * Rebuild the "before" price state from a stored row.
	 *
	 * @param array<string,mixed> $row Item row.
	 */
	public static function sourcePrices( array $row ): ItemPrices {
		return new ItemPrices(
			self::decimalOrNull( $row['source_regular_price'] ?? null ),
			self::decimalOrNull( $row['source_sale_price'] ?? null ),
			self::dateOrNull( $row['source_sale_from'] ?? null ),
			self::dateOrNull( $row['source_sale_to'] ?? null )
		);
	}

	/**
	 * Rebuild the intended "after" price state from a stored row.
	 *
	 * @param array<string,mixed> $row Item row.
	 */
	public static function targetPrices( array $row ): ItemPrices {
		return new ItemPrices(
			self::decimalOrNull( $row['target_regular_price'] ?? null ),
			self::decimalOrNull( $row['target_sale_price'] ?? null ),
			self::dateOrNull( $row['target_sale_from'] ?? null ),
			self::dateOrNull( $row['target_sale_to'] ?? null )
		);
	}

	/**
	 * @param mixed $value Raw column value.
	 */
	private static function decimalOrNull( $value ): ?Decimal {
		if ( null === $value || '' === $value ) {
			return null;
		}

		return Decimal::fromString( (string) $value );
	}

	/**
	 * @param mixed $value Raw column value.
	 */
	private static function dateOrNull( $value ): ?string {
		if ( null === $value || '' === $value || '0000-00-00 00:00:00' === $value ) {
			return null;
		}

		return (string) $value;
	}
}
