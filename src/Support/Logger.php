<?php
/**
 * Logging.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper over WC_Logger.
 *
 * Logs campaign lifecycle events only. This plugin never touches customer data,
 * so nothing personal can end up in a log line - context arrays are limited to
 * campaign ids, product ids, prices and statuses.
 */
final class Logger {

	public const SOURCE = 'saletide';

	/**
	 * @var \WC_Logger_Interface|null
	 */
	private static $logger = null;

	/**
	 * Get the WooCommerce logger, if available.
	 */
	private static function logger() {
		if ( null === self::$logger && function_exists( 'wc_get_logger' ) ) {
			self::$logger = wc_get_logger();
		}

		return self::$logger;
	}

	/**
	 * Write a log line.
	 *
	 * @param string              $level   emergency|alert|critical|error|warning|notice|info|debug.
	 * @param string              $message Message.
	 * @param array<string,mixed> $context Structured context appended to the message.
	 */
	public static function log( string $level, string $message, array $context = array() ): void {
		if ( ! Settings::loggingEnabled() && 'error' !== $level && 'critical' !== $level ) {
			return;
		}

		$logger = self::logger();
		if ( null === $logger ) {
			return;
		}

		if ( array() !== $context ) {
			$encoded  = wp_json_encode( $context );
			$message .= ' ' . ( is_string( $encoded ) ? $encoded : '' );
		}

		$logger->log( $level, $message, array( 'source' => self::SOURCE ) );
	}

	/**
	 * @param string              $message Message.
	 * @param array<string,mixed> $context Context.
	 */
	public static function info( string $message, array $context = array() ): void {
		self::log( 'info', $message, $context );
	}

	/**
	 * @param string              $message Message.
	 * @param array<string,mixed> $context Context.
	 */
	public static function warning( string $message, array $context = array() ): void {
		self::log( 'warning', $message, $context );
	}

	/**
	 * @param string              $message Message.
	 * @param array<string,mixed> $context Context.
	 */
	public static function error( string $message, array $context = array() ): void {
		self::log( 'error', $message, $context );
	}

	/**
	 * @param string              $message Message.
	 * @param array<string,mixed> $context Context.
	 */
	public static function debug( string $message, array $context = array() ): void {
		self::log( 'debug', $message, $context );
	}
}
