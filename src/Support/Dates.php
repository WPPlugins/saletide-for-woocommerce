<?php
/**
 * Timezone-correct date handling.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Support;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Converts between the site's local time and the UTC we store.
 *
 * Everything in our database columns is UTC. Everything shown to or typed by an
 * admin is site-local. Mixing the two is how a sale ends up starting three hours
 * early across a DST boundary, so the conversion lives in exactly one place.
 *
 * WooCommerce sale dates are handled differently on purpose: WC_Product stores
 * date_on_sale_from/to as timestamps it interprets in site time, so we hand
 * WooCommerce a WC_DateTime built from our UTC value and let it do its own
 * bookkeeping. See PriceWriter.
 */
final class Dates {

	public const FORMAT = 'Y-m-d H:i:s';

	/**
	 * The site timezone object.
	 */
	public static function siteTimezone(): DateTimeZone {
		if ( function_exists( 'wp_timezone' ) ) {
			return wp_timezone();
		}

		return new DateTimeZone( 'UTC' );
	}

	/**
	 * Current UTC time in storage format.
	 */
	public static function nowUtc(): string {
		return gmdate( self::FORMAT );
	}

	/**
	 * Convert an admin-entered local datetime into stored UTC.
	 *
	 * @param string $local Local datetime, e.g. '2026-08-20 09:00:00' or '2026-08-20'.
	 * @return string|null UTC datetime, or null when unparseable/empty.
	 */
	public static function localToUtc( string $local ): ?string {
		$local = trim( $local );
		if ( '' === $local ) {
			return null;
		}

		// A bare date means midnight local time.
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $local ) ) {
			$local .= ' 00:00:00';
		}
		// Accept the HTML datetime-local "T" separator.
		$local = str_replace( 'T', ' ', $local );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $local ) ) {
			$local .= ':00';
		}

		try {
			$date = new DateTimeImmutable( $local, self::siteTimezone() );
		} catch ( Exception $e ) {
			return null;
		}

		return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::FORMAT );
	}

	/**
	 * Convert stored UTC into site-local time.
	 *
	 * @param string|null $utc UTC datetime.
	 * @return string|null Local datetime, or null.
	 */
	public static function utcToLocal( ?string $utc ): ?string {
		if ( null === $utc || '' === $utc ) {
			return null;
		}

		try {
			$date = new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) );
		} catch ( Exception $e ) {
			return null;
		}

		return $date->setTimezone( self::siteTimezone() )->format( self::FORMAT );
	}

	/**
	 * Convert stored UTC into a Unix timestamp.
	 *
	 * @param string|null $utc UTC datetime.
	 */
	public static function utcToTimestamp( ?string $utc ): ?int {
		if ( null === $utc || '' === $utc ) {
			return null;
		}

		try {
			$date = new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) );
		} catch ( Exception $e ) {
			return null;
		}

		return $date->getTimestamp();
	}

	/**
	 * Format stored UTC for display, using the site's date and time formats.
	 *
	 * @param string|null $utc      UTC datetime.
	 * @param string      $fallback Text when there is no date.
	 */
	public static function display( ?string $utc, string $fallback = '—' ): string {
		$timestamp = self::utcToTimestamp( $utc );
		if ( null === $timestamp ) {
			return $fallback;
		}

		$format = get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' );

		return wp_date( $format, $timestamp );
	}

	/**
	 * Value for an <input type="datetime-local">.
	 *
	 * @param string|null $utc UTC datetime.
	 */
	public static function toLocalInput( ?string $utc ): string {
		$local = self::utcToLocal( $utc );
		if ( null === $local ) {
			return '';
		}

		return str_replace( ' ', 'T', substr( $local, 0, 16 ) );
	}

	/**
	 * Is the given UTC datetime in the future?
	 *
	 * @param string|null $utc UTC datetime.
	 */
	public static function isFuture( ?string $utc ): bool {
		$timestamp = self::utcToTimestamp( $utc );
		return null !== $timestamp && $timestamp > time();
	}

	/**
	 * The site timezone as a human-readable string.
	 */
	public static function timezoneLabel(): string {
		$string = get_option( 'timezone_string' );
		if ( is_string( $string ) && '' !== $string ) {
			return $string;
		}

		$offset = (float) get_option( 'gmt_offset', 0 );
		$sign   = $offset < 0 ? '-' : '+';
		$abs    = abs( $offset );

		return sprintf( 'UTC%s%02d:%02d', $sign, (int) $abs, (int) round( ( $abs - (int) $abs ) * 60 ) );
	}
}
