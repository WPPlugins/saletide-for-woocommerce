<?php
/**
 * Price operation value object.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Domain;

use Saletide\Support\Decimal;

/**
 * What to do to a price: an operation type plus its amount.
 *
 * Used both for the campaign default rule and for per-item overrides, which is
 * why it carries no knowledge of which product it applies to.
 */
final class PriceOperation {

	public const TYPE_PERCENT_DECREASE = 'percent_decrease';
	public const TYPE_PERCENT_INCREASE = 'percent_increase';
	public const TYPE_FIXED_DECREASE   = 'fixed_decrease';
	public const TYPE_FIXED_INCREASE   = 'fixed_increase';
	public const TYPE_SET_EXACT        = 'set_exact';
	public const TYPE_CLEAR_SALE       = 'clear_sale';

	/**
	 * @var string
	 */
	private $type;

	/**
	 * @var Decimal|null
	 */
	private $amount;

	/**
	 * @param string       $type   One of the TYPE_* constants.
	 * @param Decimal|null $amount Percentage or currency amount; null for clear_sale.
	 */
	public function __construct( string $type, ?Decimal $amount = null ) {
		$this->type   = in_array( $type, self::types(), true ) ? $type : self::TYPE_PERCENT_DECREASE;
		$this->amount = $amount;
	}

	/**
	 * @return string[]
	 */
	public static function types(): array {
		return array(
			self::TYPE_PERCENT_DECREASE,
			self::TYPE_PERCENT_INCREASE,
			self::TYPE_FIXED_DECREASE,
			self::TYPE_FIXED_INCREASE,
			self::TYPE_SET_EXACT,
			self::TYPE_CLEAR_SALE,
		);
	}

	public function type(): string {
		return $this->type;
	}

	public function amount(): ?Decimal {
		return $this->amount;
	}

	public function isPercentage(): bool {
		return in_array( $this->type, array( self::TYPE_PERCENT_DECREASE, self::TYPE_PERCENT_INCREASE ), true );
	}

	public function isIncrease(): bool {
		return in_array( $this->type, array( self::TYPE_PERCENT_INCREASE, self::TYPE_FIXED_INCREASE ), true );
	}

	public function clearsSale(): bool {
		return self::TYPE_CLEAR_SALE === $this->type;
	}

	/**
	 * Does this operation require an amount to be meaningful?
	 */
	public function requiresAmount(): bool {
		return ! $this->clearsSale();
	}

	public function isValid(): bool {
		if ( ! $this->requiresAmount() ) {
			return true;
		}
		if ( ! $this->amount instanceof Decimal ) {
			return false;
		}
		// A negative amount is always a mistake: direction is carried by the
		// operation type, so "decrease by -20%" would silently be an increase.
		return ! $this->amount->isNegative();
	}

	/**
	 * @param array $data Serialised form.
	 */
	public static function fromArray( array $data ): self {
		return new self(
			(string) ( $data['type'] ?? self::TYPE_PERCENT_DECREASE ),
			isset( $data['amount'] ) && '' !== $data['amount'] ? Decimal::fromString( $data['amount'] ) : null
		);
	}

	/**
	 * @return array<string,string|null>
	 */
	public function toArray(): array {
		return array(
			'type'   => $this->type,
			'amount' => $this->amount instanceof Decimal ? $this->amount->toString( 4 ) : null,
		);
	}

	/**
	 * Short human description, e.g. "-20%" or "Set to 59.99".
	 *
	 * @param string $currencySymbol Currency symbol for fixed amounts.
	 */
	public function describe( string $currencySymbol = '' ): string {
		$amount = $this->amount instanceof Decimal ? $this->amount->toString( 2 ) : '';
		// Trim a trailing ".00" so the summary reads "-20%" rather than "-20.00%".
		$amount = preg_replace( '/\.00$/', '', $amount );

		switch ( $this->type ) {
			case self::TYPE_PERCENT_DECREASE:
				return '-' . $amount . '%';
			case self::TYPE_PERCENT_INCREASE:
				return '+' . $amount . '%';
			case self::TYPE_FIXED_DECREASE:
				return '-' . $currencySymbol . $amount;
			case self::TYPE_FIXED_INCREASE:
				return '+' . $currencySymbol . $amount;
			case self::TYPE_SET_EXACT:
				return sprintf( '= %s%s', $currencySymbol, $amount );
			case self::TYPE_CLEAR_SALE:
				return __( 'Clear sale price', 'saletide-for-woocommerce' );
			default:
				return $this->type;
		}
	}

	/**
	 * Labels for the admin UI.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			self::TYPE_PERCENT_DECREASE => __( 'Decrease by percentage', 'saletide-for-woocommerce' ),
			self::TYPE_PERCENT_INCREASE => __( 'Increase by percentage', 'saletide-for-woocommerce' ),
			self::TYPE_FIXED_DECREASE   => __( 'Decrease by fixed amount', 'saletide-for-woocommerce' ),
			self::TYPE_FIXED_INCREASE   => __( 'Increase by fixed amount', 'saletide-for-woocommerce' ),
			self::TYPE_SET_EXACT        => __( 'Set exact price', 'saletide-for-woocommerce' ),
			self::TYPE_CLEAR_SALE       => __( 'Clear sale price', 'saletide-for-woocommerce' ),
		);
	}
}
