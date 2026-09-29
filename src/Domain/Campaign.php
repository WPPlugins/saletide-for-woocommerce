<?php
/**
 * Campaign entity.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * A price campaign and its lifecycle.
 *
 * State machine:
 *
 *   draft ──apply──> queued ──build──> building ──┬──> scheduled ──start──> running
 *     │                                           └────────────────────────> running
 *     │                                                                        │
 *     └──delete                                          ┌──────────┬──────────┤
 *                                                        ▼          ▼          ▼
 *                                                   completed  partially_   failed
 *                                                                failed
 *                                                        │          │
 *                                                        └────┬─────┘
 *                                                             ▼
 *                                                  rolling_back ──> rolled_back
 *
 * queued/building/scheduled/running are all cancellable. The transitions
 * themselves are enforced by conditional UPDATEs in CampaignRepository, not by
 * this class, so two admins racing on Apply cannot both win.
 */
final class Campaign {

	public const STATUS_DRAFT            = 'draft';
	public const STATUS_QUEUED           = 'queued';
	public const STATUS_BUILDING         = 'building';
	public const STATUS_SCHEDULED        = 'scheduled';
	public const STATUS_RUNNING          = 'running';
	public const STATUS_COMPLETED        = 'completed';
	public const STATUS_PARTIALLY_FAILED = 'partially_failed';
	public const STATUS_FAILED           = 'failed';
	public const STATUS_CANCELLED        = 'cancelled';
	public const STATUS_ROLLING_BACK     = 'rolling_back';
	public const STATUS_ROLLED_BACK      = 'rolled_back';

	public const KIND_CAMPAIGN = 'campaign';
	public const KIND_ROLLBACK = 'rollback';

	/**
	 * A change to an applied campaign (Pro). While it is a draft it is edited
	 * and previewed like any campaign; once applied it stays as the record of
	 * who changed the campaign, and when.
	 */
	public const KIND_EDIT = 'edit';

	/**
	 * Raw database row.
	 *
	 * @var array<string,mixed>
	 */
	private $row;

	/**
	 * Decoded configuration.
	 *
	 * @var CampaignConfig|null
	 */
	private $config = null;

	/**
	 * @param array<string,mixed> $row Database row.
	 */
	public function __construct( array $row ) {
		$this->row = $row;
	}

	/**
	 * @param object|array $row Database row.
	 */
	public static function fromRow( $row ): self {
		return new self( (array) $row );
	}

	/**
	 * Read a raw column.
	 *
	 * @param string $key     Column name.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public function get( string $key, $default = null ) {
		return array_key_exists( $key, $this->row ) ? $this->row[ $key ] : $default;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toArray(): array {
		return $this->row;
	}

	public function id(): int {
		return (int) $this->get( 'id', 0 );
	}

	public function name(): string {
		return (string) $this->get( 'name', '' );
	}

	public function status(): string {
		return (string) $this->get( 'status', self::STATUS_DRAFT );
	}

	public function kind(): string {
		return (string) $this->get( 'kind', self::KIND_CAMPAIGN );
	}

	public function isRollback(): bool {
		return self::KIND_ROLLBACK === $this->kind();
	}

	public function isEdit(): bool {
		return self::KIND_EDIT === $this->kind();
	}

	public function parentCampaignId(): int {
		return (int) $this->get( 'parent_campaign_id', 0 );
	}

	public function token(): string {
		return (string) $this->get( 'token', '' );
	}

	public function createdBy(): int {
		return (int) $this->get( 'created_by', 0 );
	}

	public function totalItems(): int {
		return (int) $this->get( 'total_items', 0 );
	}

	public function processedItems(): int {
		return (int) $this->get( 'processed_items', 0 );
	}

	public function succeededItems(): int {
		return (int) $this->get( 'succeeded_items', 0 );
	}

	public function failedItems(): int {
		return (int) $this->get( 'failed_items', 0 );
	}

	public function skippedItems(): int {
		return (int) $this->get( 'skipped_items', 0 );
	}

	public function conflictItems(): int {
		return (int) $this->get( 'conflict_items', 0 );
	}

	public function totalBatches(): int {
		return (int) $this->get( 'total_batches', 0 );
	}

	/**
	 * Completion percentage, 0-100.
	 */
	public function progressPercent(): int {
		$total = $this->totalItems();

		if ( $total <= 0 ) {
			return in_array( $this->status(), self::finishedStatuses(), true ) ? 100 : 0;
		}

		return (int) min( 100, round( ( $this->processedItems() / $total ) * 100 ) );
	}

	/**
	 * The decoded campaign configuration.
	 */
	public function config(): CampaignConfig {
		if ( null === $this->config ) {
			$raw     = (string) $this->get( 'config', '' );
			$decoded = '' !== $raw ? json_decode( $raw, true ) : array();

			$this->config = CampaignConfig::fromArray( is_array( $decoded ) ? $decoded : array() );
		}

		return $this->config;
	}

	public function startAt(): ?string {
		$value = $this->get( 'start_at' );
		return ( null === $value || '' === $value ) ? null : (string) $value;
	}

	public function endAt(): ?string {
		$value = $this->get( 'end_at' );
		return ( null === $value || '' === $value ) ? null : (string) $value;
	}

	/**
	 * Statuses in which no further work will happen.
	 *
	 * @return string[]
	 */
	public static function finishedStatuses(): array {
		return array(
			self::STATUS_COMPLETED,
			self::STATUS_PARTIALLY_FAILED,
			self::STATUS_FAILED,
			self::STATUS_CANCELLED,
			self::STATUS_ROLLED_BACK,
		);
	}

	/**
	 * Statuses in which background work is queued or running.
	 *
	 * @return string[]
	 */
	public static function activeStatuses(): array {
		return array(
			self::STATUS_QUEUED,
			self::STATUS_BUILDING,
			self::STATUS_SCHEDULED,
			self::STATUS_RUNNING,
			self::STATUS_ROLLING_BACK,
		);
	}

	public function isActive(): bool {
		return in_array( $this->status(), self::activeStatuses(), true );
	}

	public function isFinished(): bool {
		return in_array( $this->status(), self::finishedStatuses(), true );
	}

	public function isEditable(): bool {
		return self::STATUS_DRAFT === $this->status();
	}

	/**
	 * Can this campaign be rolled back?
	 */
	public function isRollbackable(): bool {
		return self::KIND_CAMPAIGN === $this->kind()
			&& in_array(
				$this->status(),
				array( self::STATUS_COMPLETED, self::STATUS_PARTIALLY_FAILED, self::STATUS_CANCELLED ),
				true
			)
			&& $this->succeededItems() > 0;
	}

	/**
	 * Can this campaign be edited after it ran (Pro)?
	 *
	 * Only a campaign that finished writing and has not been undone: while work
	 * is queued the snapshot is still being consumed, and after a rollback or a
	 * cancel there is no running sale left to change.
	 */
	public function acceptsEdits(): bool {
		return self::KIND_CAMPAIGN === $this->kind()
			&& in_array( $this->status(), self::editableStatuses(), true );
	}

	/**
	 * Statuses from which an applied campaign may be edited.
	 *
	 * @return string[]
	 */
	public static function editableStatuses(): array {
		return array( self::STATUS_COMPLETED, self::STATUS_PARTIALLY_FAILED );
	}

	/**
	 * Can queued or running work be cancelled?
	 */
	public function isCancellable(): bool {
		return in_array(
			$this->status(),
			array( self::STATUS_QUEUED, self::STATUS_BUILDING, self::STATUS_SCHEDULED, self::STATUS_RUNNING ),
			true
		);
	}

	/**
	 * Are there failed items worth retrying?
	 */
	public function hasRetryableItems(): bool {
		return ( $this->failedItems() + $this->conflictItems() ) > 0
			&& in_array(
				$this->status(),
				array( self::STATUS_PARTIALLY_FAILED, self::STATUS_COMPLETED, self::STATUS_FAILED ),
				true
			);
	}

	/**
	 * Status labels for the admin UI.
	 *
	 * @return array<string,string>
	 */
	public static function statusLabels(): array {
		return array(
			self::STATUS_DRAFT            => __( 'Draft', 'saletide-for-woocommerce' ),
			self::STATUS_QUEUED           => __( 'Queued', 'saletide-for-woocommerce' ),
			self::STATUS_BUILDING         => __( 'Preparing', 'saletide-for-woocommerce' ),
			self::STATUS_SCHEDULED        => __( 'Scheduled', 'saletide-for-woocommerce' ),
			self::STATUS_RUNNING          => __( 'Running', 'saletide-for-woocommerce' ),
			self::STATUS_COMPLETED        => __( 'Completed', 'saletide-for-woocommerce' ),
			self::STATUS_PARTIALLY_FAILED => __( 'Partially failed', 'saletide-for-woocommerce' ),
			self::STATUS_FAILED           => __( 'Failed', 'saletide-for-woocommerce' ),
			self::STATUS_CANCELLED        => __( 'Cancelled', 'saletide-for-woocommerce' ),
			self::STATUS_ROLLING_BACK     => __( 'Rolling back', 'saletide-for-woocommerce' ),
			self::STATUS_ROLLED_BACK      => __( 'Rolled back', 'saletide-for-woocommerce' ),
		);
	}

	/**
	 * Label for this campaign's status.
	 */
	public function statusLabel(): string {
		$labels = self::statusLabels();

		return $labels[ $this->status() ] ?? $this->status();
	}
}
