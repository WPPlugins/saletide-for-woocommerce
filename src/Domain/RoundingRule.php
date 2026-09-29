<?php
/**
 * Rounding rule value object.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Domain;

use Saletide\Support\Decimal;

/**
 * A rounding mode plus its configuration and direction policy.
 *
 * Immutable and WordPress-free so RoundingService stays unit testable.
 */
final class RoundingRule {

	/* Modes. */
	public const MODE_NONE             = 'none';
	public const MODE_WHOLE            = 'whole';
	public const MODE_WHOLE_UP         = 'whole_up';
	public const MODE_WHOLE_DOWN       = 'whole_down';
	public const MODE_NEAREST_050      = 'nearest_050';
	public const MODE_NEAREST_010      = 'nearest_010';
	public const MODE_NEAREST_005      = 'nearest_005';
	public const MODE_ENDING_99        = 'ending_99';
	public const MODE_ENDING_95        = 'ending_95';
	public const MODE_ENDING_90        = 'ending_90';
	public const MODE_ENDING_49        = 'ending_49';
	public const MODE_CUSTOM_ENDING    = 'custom_ending';
	public const MODE_CUSTOM_INCREMENT = 'custom_increment';

	/* Direction policies, applied to ending and increment modes. */
	public const POLICY_NEAREST = 'nearest';
	public const POLICY_UP      = 'up';
	public const POLICY_DOWN    = 'down';

	/**
	 * @var string
	 */
	private $mode;

	/**
	 * @var string
	 */
	private $policy;

	/**
	 * Custom ending, e.g. 0.99. Only meaningful for MODE_CUSTOM_ENDING.
	 *
	 * @var Decimal|null
	 */
	private $ending;

	/**
	 * Custom increment, e.g. 0.05. Only meaningful for MODE_CUSTOM_INCREMENT.
	 *
	 * @var Decimal|null
	 */
	private $increment;

	/**
	 * @param string       $mode      One of the MODE_* constants.
	 * @param string       $policy    One of the POLICY_* constants.
	 * @param Decimal|null $ending    Custom ending.
	 * @param Decimal|null $increment Custom increment.
	 */
	public function __construct( string $mode, string $policy = self::POLICY_NEAREST, ?Decimal $ending = null, ?Decimal $increment = null ) {
		$this->mode      = in_array( $mode, self::modes(), true ) ? $mode : self::MODE_NONE;
		$this->policy    = in_array( $policy, self::policies(), true ) ? $policy : self::POLICY_NEAREST;
		$this->ending    = $ending;
		$this->increment = $increment;
	}

	/**
	 * Every valid mode.
	 *
	 * @return string[]
	 */
	public static function modes(): array {
		return array(
			self::MODE_NONE,
			self::MODE_WHOLE,
			self::MODE_WHOLE_UP,
			self::MODE_WHOLE_DOWN,
			self::MODE_NEAREST_050,
			self::MODE_NEAREST_010,
			self::MODE_NEAREST_005,
			self::MODE_ENDING_99,
			self::MODE_ENDING_95,
			self::MODE_ENDING_90,
			self::MODE_ENDING_49,
			self::MODE_CUSTOM_ENDING,
			self::MODE_CUSTOM_INCREMENT,
		);
	}

	/**
	 * Every valid policy.
	 *
	 * @return string[]
	 */
	public static function policies(): array {
		return array( self::POLICY_NEAREST, self::POLICY_UP, self::POLICY_DOWN );
	}

	/**
	 * Modes where the direction policy changes the outcome.
	 *
	 * @return string[]
	 */
	public static function policyAwareModes(): array {
		return array(
			self::MODE_NEAREST_050,
			self::MODE_NEAREST_010,
			self::MODE_NEAREST_005,
			self::MODE_ENDING_99,
			self::MODE_ENDING_95,
			self::MODE_ENDING_90,
			self::MODE_ENDING_49,
			self::MODE_CUSTOM_ENDING,
			self::MODE_CUSTOM_INCREMENT,
		);
	}

	public function mode(): string {
		return $this->mode;
	}

	public function policy(): string {
		return $this->policy;
	}

	public function usesPolicy(): bool {
		return in_array( $this->mode, self::policyAwareModes(), true );
	}

	/**
	 * The price ending this rule targets, or null when the mode is not an
	 * ending mode.
	 */
	public function ending(): ?Decimal {
		switch ( $this->mode ) {
			case self::MODE_ENDING_99:
				return Decimal::fromString( '0.99' );
			case self::MODE_ENDING_95:
				return Decimal::fromString( '0.95' );
			case self::MODE_ENDING_90:
				return Decimal::fromString( '0.90' );
			case self::MODE_ENDING_49:
				return Decimal::fromString( '0.49' );
			case self::MODE_CUSTOM_ENDING:
				return $this->ending;
			default:
				return null;
		}
	}

	/**
	 * The step this rule snaps to, or null when the mode is not a step mode.
	 */
	public function increment(): ?Decimal {
		switch ( $this->mode ) {
			case self::MODE_NEAREST_050:
				return Decimal::fromString( '0.50' );
			case self::MODE_NEAREST_010:
				return Decimal::fromString( '0.10' );
			case self::MODE_NEAREST_005:
				return Decimal::fromString( '0.05' );
			case self::MODE_CUSTOM_INCREMENT:
				return $this->increment;
			default:
				return null;
		}
	}

	/**
	 * Rebuild from stored campaign data.
	 *
	 * @param string $mode   Mode.
	 * @param array  $config Config array with optional ending/increment keys.
	 */
	public static function fromArray( string $mode, array $config = array() ): self {
		return new self(
			$mode,
			(string) ( $config['policy'] ?? self::POLICY_NEAREST ),
			isset( $config['ending'] ) ? Decimal::fromString( $config['ending'] ) : null,
			isset( $config['increment'] ) ? Decimal::fromString( $config['increment'] ) : null
		);
	}

	/**
	 * Serialise the configuration for storage.
	 *
	 * @return array<string,string>
	 */
	public function configToArray(): array {
		$config = array( 'policy' => $this->policy );

		if ( self::MODE_CUSTOM_ENDING === $this->mode && $this->ending instanceof Decimal ) {
			$config['ending'] = $this->ending->toString( 2 );
		}
		if ( self::MODE_CUSTOM_INCREMENT === $this->mode && $this->increment instanceof Decimal ) {
			$config['increment'] = $this->increment->toString( 2 );
		}

		return $config;
	}

	/**
	 * Is this rule internally consistent?
	 *
	 * A custom-ending rule with no ending, or a custom-increment rule with a
	 * zero increment, would otherwise silently degrade to "no rounding".
	 */
	public function isValid(): bool {
		if ( self::MODE_CUSTOM_ENDING === $this->mode ) {
			$ending = $this->ending;
			if ( ! $ending instanceof Decimal || $ending->isNegative() ) {
				return false;
			}
			// An ending must be a fraction below 1.00, e.g. 0.99.
			return $ending->lt( Decimal::fromInt( 1 ) );
		}

		if ( self::MODE_CUSTOM_INCREMENT === $this->mode ) {
			return $this->increment instanceof Decimal && $this->increment->isPositive();
		}

		return true;
	}
}
