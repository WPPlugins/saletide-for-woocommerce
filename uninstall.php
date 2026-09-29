<?php
/**
 * Uninstall handler (free edition).
 *
 * @see \Saletide\Database\Uninstaller
 *
 * @package Saletide
 */

declare( strict_types=1 );

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'SALETIDE_PATH' ) ) {
	define( 'SALETIDE_PATH', plugin_dir_path( __FILE__ ) );
}

require_once __DIR__ . '/src/Autoloader.php';

\Saletide\Autoloader::register();

\Saletide\Database\Uninstaller::run();
