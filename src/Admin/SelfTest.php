<?php
/**
 * Read-only self test.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Admin;

use Saletide\Database\Installer;
use Saletide\Database\Schema;
use Saletide\Domain\RoundingRule;
use Saletide\Plugin;
use Saletide\Support\Capabilities;
use Saletide\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * Verifies the plugin can do its job, without changing a single price.
 *
 * Every check here is a read or a pure calculation. The rounding check in
 * particular exercises the real engine against a known case, so a store owner
 * can confirm the arithmetic on their own PHP build rather than trusting that
 * it worked on someone else's.
 */
final class SelfTest {

	/**
	 * Run every check.
	 *
	 * @param Plugin $plugin Container.
	 * @return array<int,array{label:string,status:string,detail:string}>
	 */
	public static function run( Plugin $plugin ): array {
		return array(
			self::checkCapability(),
			self::checkTables(),
			self::checkScheduler( $plugin ),
			self::checkCrudAccess(),
			self::checkRounding( $plugin ),
			self::checkDecimalPrecision(),
			self::checkTimezone(),
			self::checkWriteHooks(),
		);
	}

	/**
	 * Build a result row.
	 *
	 * @param string $label  Check name.
	 * @param bool   $pass   Whether it passed.
	 * @param string $detail Explanation.
	 * @param bool   $warn   Report as a warning rather than a failure.
	 * @return array{label:string,status:string,detail:string}
	 */
	private static function result( string $label, bool $pass, string $detail, bool $warn = false ): array {
		$status = $pass ? 'pass' : ( $warn ? 'warn' : 'fail' );

		return compact( 'label', 'status', 'detail' );
	}

	/**
	 * Does the current user have the capability the plugin requires?
	 */
	private static function checkCapability(): array {
		$can = Capabilities::currentUserCanManage();

		return self::result(
			__( 'Permissions', 'saletide-for-woocommerce' ),
			$can,
			$can
				? sprintf(
					/* translators: %s: capability name. */
					__( 'You have the "%s" capability required to run campaigns.', 'saletide-for-woocommerce' ),
					Capabilities::manage()
				)
				: __( 'Your account cannot manage price campaigns.', 'saletide-for-woocommerce' )
		);
	}

	/**
	 * Do the custom tables exist?
	 */
	private static function checkTables(): array {
		$exist = Installer::tablesExist();

		return self::result(
			__( 'Database tables', 'saletide-for-woocommerce' ),
			$exist,
			$exist
				? sprintf(
					/* translators: %d: number of tables. */
					__( 'All %d Saletide tables are present.', 'saletide-for-woocommerce' ),
					count( Schema::allTables() )
				)
				: __( 'One or more Saletide tables are missing. Deactivate and reactivate the plugin to recreate them.', 'saletide-for-woocommerce' )
		);
	}

	/**
	 * Is the background queue usable?
	 *
	 * @param Plugin $plugin Container.
	 */
	private static function checkScheduler( Plugin $plugin ): array {
		$available = $plugin->scheduler()->isAvailable();

		return self::result(
			__( 'Background queue', 'saletide-for-woocommerce' ),
			$available,
			$available
				? sprintf(
					/* translators: %s: Action Scheduler version. */
					__( 'Action Scheduler is available (%s). Bulk changes will run in the background.', 'saletide-for-woocommerce' ),
					$plugin->scheduler()->version()
				)
				: __( 'Action Scheduler is not available. Saletide will refuse to run bulk changes without it.', 'saletide-for-woocommerce' )
		);
	}

	/**
	 * Can WooCommerce product CRUD be reached?
	 *
	 * Reads one product. Never writes.
	 */
	private static function checkCrudAccess(): array {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return self::result( __( 'WooCommerce product access', 'saletide-for-woocommerce' ), false, __( 'WooCommerce product functions are unavailable.', 'saletide-for-woocommerce' ) );
		}

		$ids = wc_get_products(
			array(
				'limit'  => 1,
				'return' => 'ids',
				'status' => array( 'publish', 'private' ),
			)
		);

		if ( ! is_array( $ids ) || array() === $ids ) {
			return self::result(
				__( 'WooCommerce product access', 'saletide-for-woocommerce' ),
				true,
				__( 'No products found to test against, but the product API responded correctly.', 'saletide-for-woocommerce' ),
				true
			);
		}

		$product = wc_get_product( (int) $ids[0] );

		return self::result(
			__( 'WooCommerce product access', 'saletide-for-woocommerce' ),
			(bool) $product,
			$product
				? __( 'Product CRUD is reachable and readable.', 'saletide-for-woocommerce' )
				: __( 'A product ID was returned but the product could not be loaded.', 'saletide-for-woocommerce' )
		);
	}

	/**
	 * Does the rounding engine behave on this PHP build?
	 *
	 * @param Plugin $plugin Container.
	 */
	private static function checkRounding( Plugin $plugin ): array {
		$service = $plugin->rounding();

		$cases = array(
			// value, mode, policy, expected
			array( '100.00', RoundingRule::MODE_ENDING_99, RoundingRule::POLICY_NEAREST, '99.99' ),
			array( '37.60', RoundingRule::MODE_ENDING_99, RoundingRule::POLICY_NEAREST, '37.99' ),
			array( '37.60', RoundingRule::MODE_ENDING_99, RoundingRule::POLICY_DOWN, '36.99' ),
			array( '80.00', RoundingRule::MODE_ENDING_99, RoundingRule::POLICY_NEAREST, '79.99' ),
			array( '37.63', RoundingRule::MODE_NEAREST_005, RoundingRule::POLICY_NEAREST, '37.65' ),
		);

		$failures = array();

		foreach ( $cases as [ $value, $mode, $policy, $expected ] ) {
			$input = Decimal::fromString( $value );

			if ( ! $input instanceof Decimal ) {
				$failures[] = $value;
				continue;
			}

			$actual = $service->round( $input, new RoundingRule( $mode, $policy ) )->toString( 2 );

			if ( $actual !== $expected ) {
				$failures[] = sprintf( '%s → %s (expected %s)', $value, $actual, $expected );
			}
		}

		return self::result(
			__( 'Rounding engine', 'saletide-for-woocommerce' ),
			array() === $failures,
			array() === $failures
				? sprintf(
					/* translators: %d: number of cases. */
					__( 'All %d rounding cases produced the expected price.', 'saletide-for-woocommerce' ),
					count( $cases )
				)
				: sprintf(
					/* translators: %s: failing cases. */
					__( 'Unexpected rounding results: %s', 'saletide-for-woocommerce' ),
					implode( '; ', $failures )
				)
		);
	}

	/**
	 * Does decimal arithmetic avoid floating-point artifacts?
	 */
	private static function checkDecimalPrecision(): array {
		$a = Decimal::fromString( '0.1' );
		$b = Decimal::fromString( '0.2' );

		$sum = ( $a instanceof Decimal && $b instanceof Decimal ) ? $a->add( $b )->toString( 2 ) : '';

		$hundred = Decimal::fromString( '100' );
		$factor  = Decimal::fromString( '0.8' );
		$product = ( $hundred instanceof Decimal && $factor instanceof Decimal )
			? ( $hundred->mul( $factor ) ? $hundred->mul( $factor )->toString( 2 ) : '' )
			: '';

		$pass = ( '0.30' === $sum && '80.00' === $product );

		return self::result(
			__( 'Decimal arithmetic', 'saletide-for-woocommerce' ),
			$pass,
			$pass
				? __( 'Money maths is exact: 0.1 + 0.2 = 0.30 and 100 × 0.8 = 80.00.', 'saletide-for-woocommerce' )
				: sprintf(
					/* translators: 1: sum result, 2: product result. */
					__( 'Unexpected arithmetic results: 0.1 + 0.2 = %1$s, 100 × 0.8 = %2$s', 'saletide-for-woocommerce' ),
					$sum,
					$product
				)
		);
	}

	/**
	 * Is the site timezone configured sanely?
	 */
	private static function checkTimezone(): array {
		$string = (string) get_option( 'timezone_string', '' );

		return self::result(
			__( 'Site timezone', 'saletide-for-woocommerce' ),
			'' !== $string,
			'' !== $string
				? sprintf(
					/* translators: %s: timezone name. */
					__( 'Timezone is set to %s, so scheduled sales will start and end when you expect.', 'saletide-for-woocommerce' ),
					$string
				)
				: __( 'The site uses a fixed UTC offset rather than a named timezone. Scheduled sales will not follow daylight saving changes. Set a city under Settings → General.', 'saletide-for-woocommerce' ),
			true
		);
	}

	/**
	 * Warn about third-party code on the product save path.
	 *
	 * Not a failure - plenty of legitimate plugins hook here - but if a campaign
	 * behaves oddly, this is the first place to look.
	 */
	private static function checkWriteHooks(): array {
		global $wp_filter;

		$hooks = array( 'woocommerce_update_product', 'woocommerce_before_product_object_save', 'woocommerce_admin_process_product_object' );
		$count = 0;

		foreach ( $hooks as $hook ) {
			if ( isset( $wp_filter[ $hook ] ) && $wp_filter[ $hook ] instanceof \WP_Hook ) {
				foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
					$count += count( $callbacks );
				}
			}
		}

		return self::result(
			__( 'Product save hooks', 'saletide-for-woocommerce' ),
			true,
			0 === $count
				? __( 'No other plugins are listening on the product save path.', 'saletide-for-woocommerce' )
				: sprintf(
					/* translators: %d: number of callbacks. */
					_n(
						'%d other callback runs when a product is saved. This is normal, but it is the first thing to check if prices do not come out as previewed.',
						'%d other callbacks run when a product is saved. This is normal, but it is the first thing to check if prices do not come out as previewed.',
						$count,
						'saletide-for-woocommerce'
					),
					$count
				),
			$count > 0
		);
	}
}
