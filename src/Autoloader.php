<?php
/**
 * PSR-4 autoloader.
 *
 * Deliberately dependency-free: the distributable ZIP must install on a normal
 * WordPress site without anyone running Composer on production.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide;

defined( 'ABSPATH' ) || exit;

final class Autoloader {

	private const PREFIX = 'Saletide\\';

	/**
	 * Register the autoloader.
	 */
	public static function register(): void {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Map Saletide\Foo\Bar to src/Foo/Bar.php.
	 *
	 * @param string $class Fully qualified class name.
	 */
	public static function load( string $class ): void {
		if ( 0 !== strncmp( self::PREFIX, $class, strlen( self::PREFIX ) ) ) {
			return;
		}

		$relative = substr( $class, strlen( self::PREFIX ) );
		$path     = SALETIDE_PATH . 'src/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
}
