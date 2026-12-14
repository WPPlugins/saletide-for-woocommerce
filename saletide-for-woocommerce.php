<?php
/**
 * Plugin Name:       Saletide for WooCommerce
 * Description:       Bulk sale-price campaigns for WooCommerce: preview every price before committing, .99 rounding, background batch processing, full audit history, one-click rollback and a storefront sale countdown. WPML/WCML aware.
 * Version:           1.8.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            eveningDesk
 * Author URI:        https://eveningdesk.cloud/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       saletide-for-woocommerce
 * Domain Path:       /languages
 * WC requires at least: 7.0
 * WC tested up to:   11.3
 *
 * @package Saletide
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;


// Another copy of Saletide (the other edition) is already loaded.
if ( defined( 'SALETIDE_VERSION' ) ) {
	return;
}

// Saletide Pro contains everything in this plugin. When both are active the
// free edition steps aside, whichever order WordPress happens to load them in.
// Pro is recognised by its main file name in a folder other than this one,
// so it does not matter what the folder is called.
$saletide_active = (array) get_option( 'active_plugins', array() );
if ( is_multisite() ) {
	$saletide_active = array_merge( $saletide_active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
}
foreach ( $saletide_active as $saletide_plugin ) {
	$saletide_plugin = (string) $saletide_plugin;
	if ( basename( $saletide_plugin ) === basename( __FILE__ ) && dirname( $saletide_plugin ) !== basename( __DIR__ ) ) {
		return;
	}
}
unset( $saletide_active, $saletide_plugin );

define( 'SALETIDE_VERSION', '1.8.0' );
define( 'SALETIDE_FILE', __FILE__ );
define( 'SALETIDE_PATH', plugin_dir_path( __FILE__ ) );
define( 'SALETIDE_URL', plugin_dir_url( __FILE__ ) );
define( 'SALETIDE_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Minimum WooCommerce version this plugin will run against.
 */
define( 'SALETIDE_MIN_WC', '7.0' );

require_once SALETIDE_PATH . 'src/Autoloader.php';

\Saletide\Autoloader::register();

/**
 * Activation: verify dependencies, install/upgrade tables, register capabilities.
 */
register_activation_hook(
	__FILE__,
	static function (): void {
		\Saletide\Database\Installer::activate();
	}
);

/**
 * Deactivation: unschedule pending background work only.
 *
 * History and rollback snapshots are intentionally preserved.
 */
register_deactivation_hook(
	__FILE__,
	static function (): void {
		\Saletide\Database\Installer::deactivate();
	}
);

/**
 * Declare compatibility with WooCommerce feature flags.
 *
 * Saletide never reads or writes order data, so HPOS is a non-issue for it,
 * but the declaration has to be explicit or WooCommerce flags us as unknown.
 */
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			return;
		}
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'product_block_editor', __FILE__, true );
	}
);

/**
 * Boot.
 *
 * Runs on plugins_loaded so WooCommerce, WPML and WCML have all declared
 * themselves before any of our compatibility detection happens.
 */
add_action(
	'plugins_loaded',
	static function (): void {
		\Saletide\Plugin::instance()->boot();
	},
	20
);
