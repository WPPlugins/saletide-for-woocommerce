<?php
/**
 * Diagnostics screen.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Admin\Screens;

use Saletide\Database\Installer;
use Saletide\Database\Schema;
use Saletide\Domain\Campaign;
use Saletide\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Environment report and safe self test.
 *
 * The first screen to open when something looks wrong, and the report to paste
 * into a support request. Everything here is read-only.
 */
final class DiagnosticsScreen extends AbstractScreen {

	/**
	 * Render the screen.
	 */
	public function render(): void {
		$this->renderEnvironment();
		$this->renderQueue();
		$this->renderSelfTest();
	}

	/**
	 * Versions and configuration.
	 */
	private function renderEnvironment(): void {
		global $wpdb;

		$wpml = $this->plugin->wpml();
		$wcml = $this->plugin->wcml();

		$active = $this->plugin->campaigns()->all(
			array(
				'status'   => Campaign::activeStatuses(),
				'per_page' => 1,
			)
		);

		$rows = array(
			__( 'Saletide version', 'saletide-for-woocommerce' )       => SALETIDE_VERSION . ' ' . ( \Saletide\Edition::isPro() ? __( '(Pro)', 'saletide-for-woocommerce' ) : __( '(Free)', 'saletide-for-woocommerce' ) ),
			__( 'Database schema version', 'saletide-for-woocommerce' ) => (string) get_option( Schema::VERSION_OPTION, __( 'not installed', 'saletide-for-woocommerce' ) ),
			__( 'Tables installed', 'saletide-for-woocommerce' )        => Installer::tablesExist() ? __( 'Yes', 'saletide-for-woocommerce' ) : __( 'No', 'saletide-for-woocommerce' ),
			__( 'WordPress version', 'saletide-for-woocommerce' )       => get_bloginfo( 'version' ),
			__( 'PHP version', 'saletide-for-woocommerce' )             => PHP_VERSION,
			__( 'Database version', 'saletide-for-woocommerce' )        => $wpdb->db_version(),
			__( 'WooCommerce version', 'saletide-for-woocommerce' )     => defined( 'WC_VERSION' ) ? WC_VERSION : __( 'unknown', 'saletide-for-woocommerce' ),
			__( 'WPML', 'saletide-for-woocommerce' )                    => $wpml->isActive()
				? sprintf( '%s (%s)', __( 'active', 'saletide-for-woocommerce' ), $wpml->version() )
				: __( 'not active', 'saletide-for-woocommerce' ),
			__( 'Default language', 'saletide-for-woocommerce' )        => $wpml->isActive() ? strtoupper( $wpml->defaultLanguage() ) : '—',
			__( 'Languages configured', 'saletide-for-woocommerce' )    => $wpml->isActive() ? (string) count( $wpml->activeLanguages() ) : '—',
			__( 'WooCommerce Multilingual', 'saletide-for-woocommerce' ) => $wcml->isActive()
				? sprintf( '%s (%s)', __( 'active', 'saletide-for-woocommerce' ), $wcml->version() )
				: __( 'not active', 'saletide-for-woocommerce' ),
			__( 'WCML multicurrency', 'saletide-for-woocommerce' )      => $wcml->isMulticurrencyActive()
				? sprintf( '%s: %s', __( 'active', 'saletide-for-woocommerce' ), implode( ', ', $wcml->currencies() ) )
				: __( 'not active', 'saletide-for-woocommerce' ),
			__( 'Products with custom currency prices', 'saletide-for-woocommerce' ) => (string) $wcml->countCustomCurrencyPrices(),
			__( 'Site timezone', 'saletide-for-woocommerce' )           => Dates::timezoneLabel(),
			__( 'Store currency', 'saletide-for-woocommerce' )          => $this->plugin->currency()->baseCurrency(),
			__( 'Price decimals', 'saletide-for-woocommerce' )          => (string) $this->plugin->decimals(),
			__( 'Active campaigns', 'saletide-for-woocommerce' )        => (string) $active['total'],
		);

		echo '<h2>' . esc_html__( 'Environment', 'saletide-for-woocommerce' ) . '</h2>';
		echo '<table class="widefat striped saletide-facts-table"><tbody>';

		foreach ( $rows as $label => $value ) {
			printf(
				'<tr><th scope="row">%1$s</th><td>%2$s</td></tr>',
				esc_html( $label ),
				esc_html( (string) $value )
			);
		}

		echo '</tbody></table>';
	}

	/**
	 * Action Scheduler queue state for our group.
	 */
	private function renderQueue(): void {
		$scheduler = $this->plugin->scheduler();

		echo '<h2>' . esc_html__( 'Background queue', 'saletide-for-woocommerce' ) . '</h2>';

		if ( ! $scheduler->isAvailable() ) {
			printf(
				'<div class="notice notice-error inline"><p>%s</p></div>',
				esc_html__( 'Action Scheduler is not available. It normally ships with WooCommerce. Saletide will not run bulk price changes without it.', 'saletide-for-woocommerce' )
			);
			return;
		}

		$status = $scheduler->queueStatus();

		$labels = array(
			'pending'     => __( 'Pending', 'saletide-for-woocommerce' ),
			'in-progress' => __( 'In progress', 'saletide-for-woocommerce' ),
			'complete'    => __( 'Complete', 'saletide-for-woocommerce' ),
			'failed'      => __( 'Failed', 'saletide-for-woocommerce' ),
		);

		echo '<div class="saletide-stats">';

		foreach ( $labels as $key => $label ) {
			printf(
				'<div class="saletide-stat"><span class="saletide-stat__value">%1$s</span><span class="saletide-stat__label">%2$s</span></div>',
				esc_html( number_format_i18n( $status[ $key ] ?? 0 ) ),
				esc_html( $label )
			);
		}

		echo '</div>';

		printf(
			'<p class="description">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: Action Scheduler group name. */
					__( 'Counts are for the "%s" Action Scheduler group only. The full queue is under WooCommerce → Status → Scheduled Actions.', 'saletide-for-woocommerce' ),
					\Saletide\Queue\Scheduler::GROUP
				)
			)
		);
	}

	/**
	 * The self-test panel.
	 */
	private function renderSelfTest(): void {
		?>
		<h2><?php esc_html_e( 'Self test', 'saletide-for-woocommerce' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Checks permissions, database tables, the background queue, WooCommerce product access and the pricing engine. No prices are changed.', 'saletide-for-woocommerce' ); ?>
		</p>

		<p>
			<button type="button" class="button button-primary" id="saletide-run-self-test">
				<?php esc_html_e( 'Run self test', 'saletide-for-woocommerce' ); ?>
			</button>
		</p>

		<div id="saletide-self-test-results" role="status" aria-live="polite"></div>
		<?php
	}
}
