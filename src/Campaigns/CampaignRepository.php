<?php
/**
 * Campaign persistence.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Campaigns;

use Saletide\Database\Schema;
use Saletide\Domain\Campaign;
use Saletide\Domain\CampaignConfig;
use Saletide\Frontend\Countdown;
use Saletide\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes campaign rows.
 *
 * Status changes go through transition(), which is a conditional UPDATE rather
 * than a read-then-write. That single design choice is what prevents two admins
 * clicking Apply at the same moment from both queueing the same campaign: the
 * second UPDATE matches zero rows and the caller is told it lost the race.
 */
final class CampaignRepository {

	/**
	 * Create a campaign.
	 *
	 * @param array<string,mixed> $data Column values.
	 * @return int New campaign id, or 0 on failure.
	 */
	public function create( array $data ): int {
		global $wpdb;

		$now = Dates::nowUtc();

		$row = wp_parse_args(
			$data,
			array(
				'name'       => '',
				'kind'       => Campaign::KIND_CAMPAIGN,
				'status'     => Campaign::STATUS_DRAFT,
				'token'      => wp_generate_password( 32, false ),
				'created_by' => get_current_user_id(),
				'created_at' => $now,
				'updated_at' => $now,
				'version'    => 1,
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$inserted = $wpdb->insert( Schema::campaigns(), $row );

		return $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Update columns on a campaign.
	 *
	 * @param int                 $id   Campaign id.
	 * @param array<string,mixed> $data Column values.
	 */
	public function update( int $id, array $data ): bool {
		global $wpdb;

		$data['updated_at'] = Dates::nowUtc();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$updated = false !== $wpdb->update( Schema::campaigns(), $data, array( 'id' => $id ) );

		if ( array_key_exists( 'end_at', $data ) || array_key_exists( 'start_at', $data ) || array_key_exists( 'status', $data ) ) {
			Countdown::flushCache();
		}

		return $updated;
	}

	/**
	 * Atomically move a campaign from one of several statuses to another.
	 *
	 * @param int      $id    Campaign id.
	 * @param string[] $from  Acceptable current statuses.
	 * @param string   $to    Target status.
	 * @param array    $extra Additional columns to set.
	 * @return bool True when this caller won the transition.
	 */
	public function transition( int $id, array $from, string $to, array $extra = array() ): bool {
		global $wpdb;

		if ( array() === $from ) {
			return false;
		}

		$table = Schema::campaigns();
		$now   = Dates::nowUtc();

		$sets   = array( 'status = %s', 'updated_at = %s' );
		$values = array( $to, $now );

		foreach ( $extra as $column => $value ) {
			// Column names come from our own call sites, never from input, but
			// keep them to a safe character class regardless.
			if ( ! preg_match( '/^[a-z_]+$/', (string) $column ) ) {
				continue;
			}
			if ( null === $value ) {
				$sets[] = "{$column} = NULL";
				continue;
			}
			$sets[]   = "{$column} = %s";
			$values[] = $value;
		}

		$placeholders = implode( ',', array_fill( 0, count( $from ), '%s' ) );

		$sql = 'UPDATE ' . $table . ' SET ' . implode( ', ', $sets )
			. ' WHERE id = %d AND status IN (' . $placeholders . ')';

		$values[] = $id;
		$values   = array_merge( $values, $from );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( $wpdb->prepare( $sql, ...$values ) );
		// phpcs:enable

		$won = $wpdb->rows_affected > 0;

		if ( $won ) {
			// The storefront countdown caches the soonest campaign end.
			Countdown::flushCache();
		}

		return $won;
	}

	/**
	 * The newest unapplied edit of a campaign.
	 *
	 * @param int $campaignId Edited campaign id.
	 */
	public function findOpenEdit( int $campaignId ): ?Campaign {
		global $wpdb;

		$table = Schema::campaigns();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE kind = %s AND status = %s AND parent_campaign_id = %d ORDER BY id DESC LIMIT 1",
				Campaign::KIND_EDIT,
				Campaign::STATUS_DRAFT,
				$campaignId
			),
			ARRAY_A
		);
		// phpcs:enable

		return $row ? Campaign::fromRow( $row ) : null;
	}

	/**
	 * Find a campaign by id.
	 *
	 * @param int $id Campaign id.
	 */
	public function find( int $id ): ?Campaign {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		$table = Schema::campaigns();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		// phpcs:enable

		return is_array( $row ) ? new Campaign( $row ) : null;
	}

	/**
	 * Find a campaign by its preview token.
	 *
	 * @param string $token Token.
	 */
	public function findByToken( string $token ): ?Campaign {
		global $wpdb;

		if ( '' === $token ) {
			return null;
		}

		$table = Schema::campaigns();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE token = %s", $token ), ARRAY_A );
		// phpcs:enable

		return is_array( $row ) ? new Campaign( $row ) : null;
	}

	/**
	 * List campaigns.
	 *
	 * @param array<string,mixed> $args status, kind, page, per_page, search.
	 * @return array{items:Campaign[],total:int,pages:int}
	 */
	public function all( array $args = array() ): array {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'status'   => '',
				'kind'     => '',
				'page'     => 1,
				'per_page' => 20,
				'search'   => '',
			)
		);

		$table   = Schema::campaigns();
		$where   = array( '1=1' );
		$values  = array();
		$page    = max( 1, (int) $args['page'] );
		$perPage = max( 1, min( 200, (int) $args['per_page'] ) );

		if ( '' !== $args['status'] ) {
			$statuses = (array) $args['status'];
			$where[]  = 'status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			$values   = array_merge( $values, $statuses );
		}

		if ( '' !== $args['kind'] ) {
			$where[]  = 'kind = %s';
			$values[] = $args['kind'];
		}

		if ( '' !== $args['search'] ) {
			$where[]  = 'name LIKE %s';
			$values[] = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
		}

		$whereSql = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$countSql = "SELECT COUNT(*) FROM {$table} WHERE {$whereSql}";
		$total    = (int) ( array() === $values
			? $wpdb->get_var( $countSql )
			: $wpdb->get_var( $wpdb->prepare( $countSql, ...$values ) ) );

		$listSql    = "SELECT * FROM {$table} WHERE {$whereSql} ORDER BY id DESC LIMIT %d OFFSET %d";
		$listValues = array_merge( $values, array( $perPage, ( $page - 1 ) * $perPage ) );
		$rows       = $wpdb->get_results( $wpdb->prepare( $listSql, ...$listValues ), ARRAY_A );
		// phpcs:enable

		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = new Campaign( $row );
		}

		return array(
			'items' => $items,
			'total' => $total,
			'pages' => (int) ceil( $total / $perPage ),
		);
	}

	/**
	 * Is any campaign currently queued, building, scheduled, running or
	 * rolling back?
	 *
	 * A single indexed EXISTS check - cheap enough to call from an Action
	 * Scheduler filter callback, which is the only place this is used.
	 */
	/**
	 * Whether any campaign has ever been created.
	 */
	public function hasAnyCampaign(): bool {
		global $wpdb;

		$table = Schema::campaigns();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$table} WHERE kind = %s LIMIT 1",
				Campaign::KIND_CAMPAIGN
			)
		);
		// phpcs:enable

		return null !== $found;
	}

	/**
	 * Whether at least one campaign or rollback has completed.
	 */
	public function hasCompletedWork(): bool {
		global $wpdb;

		$table = Schema::campaigns();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$table} WHERE status IN (%s, %s, %s) LIMIT 1",
				Campaign::STATUS_COMPLETED,
				Campaign::STATUS_PARTIALLY_FAILED,
				Campaign::STATUS_ROLLED_BACK
			)
		);
		// phpcs:enable

		return null !== $found;
	}

	public function hasActive(): bool {
		global $wpdb;

		$table    = Schema::campaigns();
		$statuses = Campaign::activeStatuses();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$sql          = "SELECT EXISTS( SELECT 1 FROM {$table} WHERE status IN ({$placeholders}) LIMIT 1 )";

		return (bool) $wpdb->get_var( $wpdb->prepare( $sql, ...$statuses ) );
		// phpcs:enable
	}

	/**
	 * Delete a campaign and everything attached to it.
	 *
	 * Only ever used for drafts and for retention cleanup.
	 *
	 * @param int $id Campaign id.
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		if ( $id <= 0 ) {
			return false;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->delete( Schema::items(), array( 'campaign_id' => $id ) );
		$wpdb->delete( Schema::overrides(), array( 'campaign_id' => $id ) );
		$deleted = $wpdb->delete( Schema::campaigns(), array( 'id' => $id ) );
		// phpcs:enable

		return (bool) $deleted;
	}

	/**
	 * Recalculate the counter columns from the item table.
	 *
	 * The counters are maintained incrementally during a run for cheap progress
	 * polling; this is the authoritative recount used when a run finishes.
	 *
	 * @param int $campaignId Campaign id.
	 * @return array<string,int>
	 */
	public function recountItems( int $campaignId ): array {
		global $wpdb;

		$items = Schema::items();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT status, COUNT(*) AS total FROM {$items} WHERE campaign_id = %d GROUP BY status", $campaignId ),
			ARRAY_A
		);
		// phpcs:enable

		$byStatus = array();
		foreach ( (array) $rows as $row ) {
			$byStatus[ (string) $row['status'] ] = (int) $row['total'];
		}

		// Removed rows are kept as a record, but they are no longer part of
		// the campaign and must not count towards any of its totals.
		unset( $byStatus[ ItemRepository::STATUS_REMOVED ] );

		$applied  = $byStatus[ ItemRepository::STATUS_APPLIED ] ?? 0;
		$failed   = $byStatus[ ItemRepository::STATUS_FAILED ] ?? 0;
		$skipped  = ( $byStatus[ ItemRepository::STATUS_SKIPPED ] ?? 0 ) + ( $byStatus[ ItemRepository::STATUS_EXCLUDED ] ?? 0 );
		$conflict = $byStatus[ ItemRepository::STATUS_CONFLICT ] ?? 0;
		$rolled   = $byStatus[ ItemRepository::STATUS_ROLLED_BACK ] ?? 0;

		$counts = array(
			'succeeded_items' => $applied + $rolled,
			'failed_items'    => $failed,
			'skipped_items'   => $skipped,
			'conflict_items'  => $conflict,
			'processed_items' => $applied + $rolled + $failed + $skipped + $conflict,
			'total_items'     => (int) array_sum( $byStatus ),
		);

		$this->update( $campaignId, $counts );

		return $counts;
	}

	/**
	 * Bump counter columns without a read-modify-write race.
	 *
	 * @param int                $campaignId Campaign id.
	 * @param array<string,int>  $deltas     Column => increment.
	 */
	public function incrementCounters( int $campaignId, array $deltas ): void {
		global $wpdb;

		$allowed = array( 'processed_items', 'succeeded_items', 'failed_items', 'skipped_items', 'conflict_items', 'built_batches' );

		$sets   = array();
		$values = array();

		foreach ( $deltas as $column => $delta ) {
			if ( ! in_array( $column, $allowed, true ) || 0 === (int) $delta ) {
				continue;
			}
			$sets[]   = "{$column} = {$column} + %d";
			$values[] = (int) $delta;
		}

		if ( array() === $sets ) {
			return;
		}

		$table    = Schema::campaigns();
		$sets[]   = 'updated_at = %s';
		$values[] = Dates::nowUtc();
		$values[] = $campaignId;

		$sql = 'UPDATE ' . $table . ' SET ' . implode( ', ', $sets ) . ' WHERE id = %d';

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( $wpdb->prepare( $sql, ...$values ) );
		// phpcs:enable
	}

	/**
	 * Persist a campaign configuration onto its row.
	 *
	 * The flattened columns exist so the history list can be sorted and
	 * displayed without decoding JSON for every row; `config` remains the
	 * authoritative copy.
	 *
	 * @param int            $id     Campaign id.
	 * @param CampaignConfig $config Configuration.
	 */
	public function saveConfig( int $id, CampaignConfig $config ): bool {
		$operation = $config->operation();
		$amount    = $operation->amount();

		return $this->update(
			$id,
			array(
				'config'               => wp_json_encode( $config->toArray() ),
				'operation_type'       => $operation->type(),
				'amount'               => $amount ? $amount->toString( 6 ) : null,
				'target_field'         => $config->targetField(),
				'base_field'           => $config->baseField(),
				'existing_sale_policy' => $config->existingSalePolicy(),
				'rounding_mode'        => $config->rounding()->mode(),
				'rounding_config'      => wp_json_encode( $config->rounding()->configToArray() ),
				'filters'              => wp_json_encode( $config->filters()->toArray() ),
				'start_at'             => $config->startAt(),
				'end_at'               => $config->endAt(),
			)
		);
	}

	/**
	 * Delete campaigns older than the retention period.
	 *
	 * @param int $days Retention in days; 0 disables cleanup.
	 * @return int Campaigns removed.
	 */
	public function purgeOlderThan( int $days ): int {
		global $wpdb;

		if ( $days <= 0 ) {
			return 0;
		}

		$table  = Schema::campaigns();
		$cutoff = gmdate( Dates::FORMAT, time() - ( $days * DAY_IN_SECONDS ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE created_at < %s AND status NOT IN ( %s, %s, %s, %s ) LIMIT 100",
				$cutoff,
				Campaign::STATUS_QUEUED,
				Campaign::STATUS_BUILDING,
				Campaign::STATUS_SCHEDULED,
				Campaign::STATUS_RUNNING
			)
		);
		// phpcs:enable

		$removed = 0;
		foreach ( (array) $ids as $id ) {
			if ( $this->delete( (int) $id ) ) {
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * Abandoned drafts nobody applied.
	 *
	 * @param int $hours Age threshold.
	 * @return int Drafts removed.
	 */
	public function purgeStaleDrafts( int $hours = 168 ): int {
		global $wpdb;

		$table  = Schema::campaigns();
		$cutoff = gmdate( Dates::FORMAT, time() - ( $hours * HOUR_IN_SECONDS ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE status = %s AND updated_at < %s LIMIT 100",
				Campaign::STATUS_DRAFT,
				$cutoff
			)
		);
		// phpcs:enable

		$removed = 0;
		foreach ( (array) $ids as $id ) {
			if ( $this->delete( (int) $id ) ) {
				++$removed;
			}
		}

		return $removed;
	}
}
