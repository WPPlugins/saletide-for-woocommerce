<?php
/**
 * Override persistence.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Campaigns;

use Saletide\Database\Schema;
use Saletide\Domain\Override;
use Saletide\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Stores per-product and per-variation overrides for a draft campaign.
 *
 * A separate table rather than a JSON blob on the campaign: editing one row of a
 * 4,000-item preview must not rewrite a 4,000-entry document, and the unique key
 * on (campaign_id, product_id) makes "set an override" a single upsert with no
 * read-modify-write race between two open browser tabs.
 *
 * Overrides only exist while a campaign is a draft. Once it is applied, the
 * resolved instruction is frozen into each item row, so history stays truthful
 * even if someone edits the overrides of a later draft.
 */
final class OverrideRepository {

	/**
	 * Insert or update an override.
	 *
	 * An override that changes nothing is deleted instead of stored, so the
	 * absence of a row reliably means "inherits the campaign default".
	 *
	 * @param Override $override Override to save.
	 */
	public function save( Override $override ): bool {
		global $wpdb;

		if ( $override->isEmpty() ) {
			return $this->delete( $override->campaignId(), $override->productId() );
		}

		$row = $override->toRow();

		$row['created_by'] = get_current_user_id();
		$row['created_at'] = Dates::nowUtc();

		$existing = $this->find( $override->campaignId(), $override->productId() );

		if ( $existing instanceof Override ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			return false !== $wpdb->update( Schema::overrides(), $row, array( 'id' => $existing->id() ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (bool) $wpdb->insert( Schema::overrides(), $row );
	}

	/**
	 * Find one override.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $productId  Product or variation id.
	 */
	public function find( int $campaignId, int $productId ): ?Override {
		global $wpdb;

		$table = Schema::overrides();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE campaign_id = %d AND product_id = %d", $campaignId, $productId ),
			ARRAY_A
		);
		// phpcs:enable

		return is_array( $row ) ? Override::fromRow( $row ) : null;
	}

	/**
	 * Load overrides for a set of ids, keyed by product id.
	 *
	 * One query per preview page rather than one per row.
	 *
	 * @param int   $campaignId Campaign id.
	 * @param int[] $productIds Product and parent ids.
	 * @return array<int,Override>
	 */
	public function mapFor( int $campaignId, array $productIds ): array {
		global $wpdb;

		$productIds = array_values( array_unique( array_filter( array_map( 'intval', $productIds ) ) ) );

		if ( array() === $productIds ) {
			return array();
		}

		$table        = Schema::overrides();
		$placeholders = implode( ',', array_fill( 0, count( $productIds ), '%d' ) );
		$values       = array_merge( array( $campaignId ), $productIds );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE campaign_id = %d AND product_id IN ( {$placeholders} )",
				...$values
			),
			ARRAY_A
		);
		// phpcs:enable

		$map = array();
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row['product_id'] ] = Override::fromRow( $row );
		}

		return $map;
	}

	/**
	 * All overrides for a campaign.
	 *
	 * @param int $campaignId Campaign id.
	 * @return array<int,Override>
	 */
	public function all( int $campaignId ): array {
		global $wpdb;

		$table = Schema::overrides();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE campaign_id = %d ORDER BY id ASC", $campaignId ),
			ARRAY_A
		);
		// phpcs:enable

		$map = array();
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row['product_id'] ] = Override::fromRow( $row );
		}

		return $map;
	}

	/**
	 * How many overrides a campaign has.
	 *
	 * @param int $campaignId Campaign id.
	 */
	public function count( int $campaignId ): int {
		global $wpdb;

		$table = Schema::overrides();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE campaign_id = %d", $campaignId )
		);
		// phpcs:enable
	}

	/**
	 * Delete one override.
	 *
	 * @param int $campaignId Campaign id.
	 * @param int $productId  Product id.
	 */
	public function delete( int $campaignId, int $productId ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return false !== $wpdb->delete(
			Schema::overrides(),
			array(
				'campaign_id' => $campaignId,
				'product_id'  => $productId,
			)
		);
	}

	/**
	 * Delete every override on a campaign.
	 *
	 * @param int $campaignId Campaign id.
	 */
	public function deleteAll( int $campaignId ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$deleted = $wpdb->delete( Schema::overrides(), array( 'campaign_id' => $campaignId ) );

		return (int) $deleted;
	}

	/**
	 * Copy every override of one campaign onto another.
	 *
	 * @param int $fromId Source campaign id.
	 * @param int $toId   Target campaign id; should have no overrides yet.
	 * @return int Overrides copied.
	 */
	public function copyAll( int $fromId, int $toId ): int {
		global $wpdb;

		$table = Schema::overrides();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table}
					( campaign_id, product_id, parent_id, level, operation_type, amount, rounding_mode, rounding_config, excluded, sale_from, sale_to, created_by, created_at )
				 SELECT %d, product_id, parent_id, level, operation_type, amount, rounding_mode, rounding_config, excluded, sale_from, sale_to, created_by, created_at
				 FROM {$table} WHERE campaign_id = %d",
				$toId,
				$fromId
			)
		);
		// phpcs:enable

		return (int) $wpdb->rows_affected;
	}

	/**
	 * Replace one campaign's overrides with another's, moving them over.
	 *
	 * @param int $fromId Campaign whose overrides move.
	 * @param int $toId   Campaign that receives them; its own are deleted.
	 */
	public function replaceWith( int $fromId, int $toId ): void {
		global $wpdb;

		$table = Schema::overrides();

		$this->deleteAll( $toId );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET campaign_id = %d WHERE campaign_id = %d", $toId, $fromId ) );
		// phpcs:enable
	}
}
