<?php
/**
 * Outcome of writing one item.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Products;

defined( 'ABSPATH' ) || exit;

/**
 * What happened when a single product write was attempted.
 */
final class WriteResult {

	public const STATUS_APPLIED  = 'applied';
	public const STATUS_SKIPPED  = 'skipped';
	public const STATUS_FAILED   = 'failed';
	public const STATUS_CONFLICT = 'conflict';

	/**
	 * @var string
	 */
	private $status;

	/**
	 * @var string
	 */
	private $message;

	/**
	 * Checksum of the state that was actually written.
	 *
	 * Stored with the item so rollback can tell "nobody touched this since"
	 * from "someone edited the price by hand afterwards".
	 *
	 * @var string
	 */
	private $checksum;

	/**
	 * Parent product id needing a variable-price resync, or 0.
	 *
	 * @var int
	 */
	private $parentToSync;

	/**
	 * @param string $status       STATUS_* constant.
	 * @param string $message      Human-readable detail.
	 * @param string $checksum     Post-write checksum.
	 * @param int    $parentToSync Parent id requiring resync.
	 */
	public function __construct( string $status, string $message = '', string $checksum = '', int $parentToSync = 0 ) {
		$this->status       = $status;
		$this->message      = $message;
		$this->checksum     = $checksum;
		$this->parentToSync = $parentToSync;
	}

	public function status(): string {
		return $this->status;
	}

	public function message(): string {
		return $this->message;
	}

	public function checksum(): string {
		return $this->checksum;
	}

	public function parentToSync(): int {
		return $this->parentToSync;
	}

	public function isApplied(): bool {
		return self::STATUS_APPLIED === $this->status;
	}
}
