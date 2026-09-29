<?php
/**
 * Decimal-safe money arithmetic.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Support;

/**
 * Immutable fixed-point decimal backed by a 64-bit integer.
 *
 * Money must never touch a float. 0.1 + 0.2 !== 0.3 in binary floating point,
 * and a store that applies a few thousand of those errors ends up with prices
 * like 79.99000000000001 persisted as product meta.
 *
 * Representation: an integer count of 1e-6 units. 79.99 is stored as 79990000.
 *
 * Range: this class refuses values outside +/- 1,000,000.000000. That bound is
 * not arbitrary. It is the largest magnitude for which mul() and div() are
 * provably overflow-free on a 64-bit platform:
 *
 *   mul() splits the right operand into whole + fractional units, so the widest
 *   intermediate is |units| * UNIT <= 1e12 * 1e6 = 1e18 < PHP_INT_MAX (~9.22e18).
 *
 * No product price in a real store approaches that ceiling, and refusing the
 * value loudly is far better than silently wrapping into a negative price.
 *
 * This class has no WordPress dependency so it can be unit tested standalone.
 */
final class Decimal {

	/**
	 * Internal decimal places.
	 */
	public const SCALE = 6;

	/**
	 * 10 ** SCALE.
	 */
	private const UNIT = 1000000;

	/**
	 * Largest permitted absolute value, in internal units.
	 */
	private const MAX_UNITS = 1000000 * self::UNIT;

	/**
	 * Value in units of 1e-6.
	 *
	 * @var int
	 */
	private $units;

	/**
	 * @param int $units Value in units of 1e-6.
	 */
	private function __construct( int $units ) {
		$this->units = $units;
	}

	/* ---------------------------------------------------------------------
	 * Construction
	 * ------------------------------------------------------------------ */

	public static function zero(): self {
		return new self( 0 );
	}

	/**
	 * Build from a raw internal unit count.
	 *
	 * @param int $units Units of 1e-6.
	 */
	public static function fromUnits( int $units ): self {
		return new self( $units );
	}

	/**
	 * Build from an integer.
	 *
	 * @param int $value Whole number.
	 */
	public static function fromInt( int $value ): self {
		return new self( $value * self::UNIT );
	}

	/**
	 * Parse a user-supplied or database-supplied number.
	 *
	 * Accepts both decimal separators because a Lithuanian store manager will
	 * type "79,99" and WooCommerce will hand us "79.99". Returns null rather
	 * than throwing, since almost every caller wants to turn a bad value into a
	 * per-item validation message rather than a fatal.
	 *
	 * @param mixed $value Raw value.
	 * @return self|null Null when the input is not a usable number.
	 */
	public static function fromString( $value ): ?self {
		if ( $value instanceof self ) {
			return $value;
		}
		if ( is_int( $value ) ) {
			return abs( $value ) > 1000000 ? null : self::fromInt( $value );
		}
		if ( is_float( $value ) ) {
			// Round-trip through a string so we normalise at a sane precision
			// instead of inheriting binary float noise.
			$value = sprintf( '%.6F', $value );
		}
		if ( ! is_string( $value ) ) {
			return null;
		}

		$normalised = self::normaliseNumericString( $value );
		if ( null === $normalised ) {
			return null;
		}

		[ $negative, $intPart, $fracPart ] = $normalised;

		// Guard the integer part before it ever becomes an int.
		if ( strlen( $intPart ) > 7 ) {
			return null;
		}

		// Round half-up on the first discarded digit rather than truncating.
		$roundUp = false;
		if ( strlen( $fracPart ) > self::SCALE ) {
			$roundUp  = ( (int) $fracPart[ self::SCALE ] ) >= 5;
			$fracPart = substr( $fracPart, 0, self::SCALE );
		}
		$fracPart = str_pad( $fracPart, self::SCALE, '0' );

		$units = ( (int) $intPart ) * self::UNIT + (int) $fracPart;
		if ( $roundUp ) {
			++$units;
		}
		if ( $negative ) {
			$units = -$units;
		}

		if ( abs( $units ) > self::MAX_UNITS ) {
			return null;
		}

		return new self( $units );
	}

	/**
	 * Split a numeric string into sign / integer digits / fraction digits.
	 *
	 * Separator rules, in order:
	 *  - both "." and "," present: the rightmost is the decimal separator and
	 *    the other is a thousands separator ("1.234,56" and "1,234.56" both work).
	 *  - only one present: treat it as the decimal separator ("1,5" is 1.5).
	 *
	 * @param string $value Raw string.
	 * @return array{0:bool,1:string,2:string}|null
	 */
	private static function normaliseNumericString( string $value ): ?array {
		$value = trim( $value );
		// Drop spaces (including non-breaking) used as thousands separators.
		$value = str_replace( array( ' ', "\xc2\xa0", "\xe2\x80\xaf", "'" ), '', $value );

		if ( '' === $value ) {
			return null;
		}

		$negative = false;
		if ( '-' === $value[0] ) {
			$negative = true;
			$value    = substr( $value, 1 );
		} elseif ( '+' === $value[0] ) {
			$value = substr( $value, 1 );
		}

		$dot   = strrpos( $value, '.' );
		$comma = strrpos( $value, ',' );

		if ( false !== $dot && false !== $comma ) {
			if ( $dot > $comma ) {
				$value = str_replace( ',', '', $value );
			} else {
				$value = str_replace( '.', '', $value );
				$value = str_replace( ',', '.', $value );
			}
		} elseif ( false !== $comma ) {
			$value = str_replace( ',', '.', $value );
		}

		if ( ! preg_match( '/^([0-9]*)(?:\.([0-9]*))?$/', $value, $m ) ) {
			return null;
		}

		$intPart  = '' === $m[1] ? '0' : $m[1];
		$fracPart = $m[2] ?? '';

		if ( '' === $m[1] && '' === $fracPart ) {
			return null;
		}

		return array( $negative, $intPart, $fracPart );
	}

	/* ---------------------------------------------------------------------
	 * Arithmetic
	 * ------------------------------------------------------------------ */

	public function units(): int {
		return $this->units;
	}

	public function add( self $other ): self {
		return new self( $this->units + $other->units );
	}

	public function sub( self $other ): self {
		return new self( $this->units - $other->units );
	}

	/**
	 * Multiply.
	 *
	 * Splits the right operand into whole and fractional parts so the widest
	 * intermediate product stays inside the 64-bit range. See class docblock.
	 *
	 * @param self $other Multiplier.
	 * @return self|null Null when either operand is outside the safe range.
	 */
	public function mul( self $other ): ?self {
		if ( abs( $this->units ) > self::MAX_UNITS || abs( $other->units ) > self::MAX_UNITS ) {
			return null;
		}

		$whole = intdiv( $other->units, self::UNIT );
		$frac  = $other->units - ( $whole * self::UNIT );

		$product = ( $this->units * $whole ) + self::divRoundHalfUp( $this->units * $frac, self::UNIT );

		if ( abs( $product ) > self::MAX_UNITS ) {
			return null;
		}

		return new self( $product );
	}

	/**
	 * Divide.
	 *
	 * @param self $other Divisor.
	 * @return self|null Null on divide-by-zero or out-of-range operands/result.
	 */
	public function div( self $other ): ?self {
		if ( 0 === $other->units ) {
			return null;
		}
		if ( abs( $this->units ) > self::MAX_UNITS ) {
			return null;
		}

		$result = self::divRoundHalfUp( $this->units * self::UNIT, $other->units );

		if ( abs( $result ) > self::MAX_UNITS ) {
			return null;
		}

		return new self( $result );
	}

	public function negate(): self {
		return new self( -$this->units );
	}

	public function abs(): self {
		return new self( abs( $this->units ) );
	}

	/* ---------------------------------------------------------------------
	 * Comparison
	 * ------------------------------------------------------------------ */

	/**
	 * @param self $other Value to compare against.
	 * @return int -1, 0 or 1.
	 */
	public function cmp( self $other ): int {
		return $this->units <=> $other->units;
	}

	public function equals( self $other ): bool {
		return $this->units === $other->units;
	}

	public function lt( self $other ): bool {
		return $this->units < $other->units;
	}

	public function lte( self $other ): bool {
		return $this->units <= $other->units;
	}

	public function gt( self $other ): bool {
		return $this->units > $other->units;
	}

	public function gte( self $other ): bool {
		return $this->units >= $other->units;
	}

	public function isZero(): bool {
		return 0 === $this->units;
	}

	public function isNegative(): bool {
		return $this->units < 0;
	}

	public function isPositive(): bool {
		return $this->units > 0;
	}

	/* ---------------------------------------------------------------------
	 * Rounding / quantisation
	 * ------------------------------------------------------------------ */

	/**
	 * Round to a number of decimal places, half away from zero.
	 *
	 * @param int $places Decimal places (0..SCALE).
	 */
	public function quantize( int $places ): self {
		return $this->roundTo( $places, 'half_up' );
	}

	/**
	 * Round to a number of decimal places.
	 *
	 * @param int    $places Decimal places (0..SCALE).
	 * @param string $mode   half_up | up (ceil) | down (floor).
	 */
	public function roundTo( int $places, string $mode = 'half_up' ): self {
		$places = max( 0, min( self::SCALE, $places ) );
		$factor = (int) ( 10 ** ( self::SCALE - $places ) );

		if ( 1 === $factor ) {
			return $this;
		}

		switch ( $mode ) {
			case 'up':
				$q = self::divCeil( $this->units, $factor );
				break;
			case 'down':
				$q = self::divFloor( $this->units, $factor );
				break;
			default:
				$q = self::divRoundHalfUp( $this->units, $factor );
				break;
		}

		return new self( $q * $factor );
	}

	/**
	 * Round to the nearest multiple of a step.
	 *
	 * @param self   $step Step size; must be positive.
	 * @param string $mode half_up | up | down.
	 * @return self|null Null when the step is not positive.
	 */
	public function roundToStep( self $step, string $mode = 'half_up' ): ?self {
		if ( ! $step->isPositive() ) {
			return null;
		}

		switch ( $mode ) {
			case 'up':
				$q = self::divCeil( $this->units, $step->units );
				break;
			case 'down':
				$q = self::divFloor( $this->units, $step->units );
				break;
			default:
				$q = self::divRoundHalfUp( $this->units, $step->units );
				break;
		}

		$result = $q * $step->units;

		if ( abs( $result ) > self::MAX_UNITS ) {
			return null;
		}

		return new self( $result );
	}

	/* ---------------------------------------------------------------------
	 * Output
	 * ------------------------------------------------------------------ */

	/**
	 * Render as a plain decimal string with a fixed number of places.
	 *
	 * Always uses "." as the separator: this is what goes into WooCommerce
	 * price meta and into our own database columns, never into the UI directly.
	 *
	 * @param int $places Decimal places.
	 */
	public function toString( int $places = 2 ): string {
		$places = max( 0, min( self::SCALE, $places ) );
		$value  = $this->quantize( $places );

		$negative = $value->units < 0;
		$abs      = abs( $value->units );

		$whole = intdiv( $abs, self::UNIT );
		$frac  = $abs - ( $whole * self::UNIT );

		$out = (string) $whole;
		if ( $places > 0 ) {
			$fracStr = substr( str_pad( (string) $frac, self::SCALE, '0', STR_PAD_LEFT ), 0, $places );
			$out    .= '.' . $fracStr;
		}

		// Avoid rendering "-0.00".
		if ( $negative && ( $whole > 0 || $frac > 0 ) ) {
			$out = '-' . $out;
		}

		return $out;
	}

	/**
	 * Float conversion, for display helpers and WooCommerce APIs that demand it.
	 *
	 * Never use the result for further arithmetic.
	 */
	public function toFloat(): float {
		return $this->units / self::UNIT;
	}

	public function __toString(): string {
		return $this->toString( self::SCALE );
	}

	/* ---------------------------------------------------------------------
	 * Integer division helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Divide, rounding halves away from zero.
	 *
	 * @param int $numerator   Numerator.
	 * @param int $denominator Denominator (non-zero).
	 */
	private static function divRoundHalfUp( int $numerator, int $denominator ): int {
		$q = intdiv( $numerator, $denominator );
		$r = $numerator - ( $q * $denominator );

		if ( 0 === $r ) {
			return $q;
		}

		// intdiv truncates toward zero, so the remainder carries the sign of
		// the numerator when the denominator is positive.
		if ( abs( $r ) * 2 >= abs( $denominator ) ) {
			$sign = ( ( $numerator < 0 ) xor ( $denominator < 0 ) ) ? -1 : 1;
			$q   += $sign;
		}

		return $q;
	}

	/**
	 * Divide, rounding toward positive infinity.
	 *
	 * @param int $numerator   Numerator.
	 * @param int $denominator Denominator (non-zero).
	 */
	private static function divCeil( int $numerator, int $denominator ): int {
		$q = intdiv( $numerator, $denominator );
		$r = $numerator - ( $q * $denominator );

		if ( 0 !== $r && ( ( $r > 0 ) === ( $denominator > 0 ) ) ) {
			++$q;
		}

		return $q;
	}

	/**
	 * Divide, rounding toward negative infinity.
	 *
	 * @param int $numerator   Numerator.
	 * @param int $denominator Denominator (non-zero).
	 */
	private static function divFloor( int $numerator, int $denominator ): int {
		$q = intdiv( $numerator, $denominator );
		$r = $numerator - ( $q * $denominator );

		if ( 0 !== $r && ( ( $r > 0 ) !== ( $denominator > 0 ) ) ) {
			--$q;
		}

		return $q;
	}
}
