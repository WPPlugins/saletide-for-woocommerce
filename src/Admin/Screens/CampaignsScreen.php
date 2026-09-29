<?php
/**
 * Active campaigns screen.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Admin\Screens;

use Saletide\Admin\Menu;
use Saletide\Domain\Campaign;
use Saletide\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Campaigns that are queued, scheduled or running.
 *
 * Progress is polled over AJAX. The queue keeps working whether or not this page
 * is open - polling is a convenience for whoever is watching, never a driver of
 * the work itself.
 */
final class CampaignsScreen extends AbstractScreen {

	/**
	 * Render the list.
	 */
	public function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$page = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;

		$result = $this->plugin->campaigns()->all(
			array(
				'status'   => Campaign::activeStatuses(),
				'kind'     => Campaign::KIND_CAMPAIGN,
				'page'     => $page,
				'per_page' => 20,
			)
		);

		if ( array() === $result['items'] ) {
			$this->blankState(
				__( 'No campaigns are running. Scheduled and in-progress campaigns appear here with live progress.', 'saletide-for-woocommerce' ),
				Menu::url( Menu::TAB_NEW ),
				__( 'New price update', 'saletide-for-woocommerce' )
			);

			$this->renderRecent();
			return;
		}

		echo '<table class="wp-list-table widefat fixed striped saletide-campaigns">';
		echo '<thead><tr>';
		echo '<th scope="col" class="column-primary">' . esc_html__( 'Campaign', 'saletide-for-woocommerce' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Status', 'saletide-for-woocommerce' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Progress', 'saletide-for-woocommerce' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Starts', 'saletide-for-woocommerce' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Actions', 'saletide-for-woocommerce' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $result['items'] as $campaign ) {
			$this->renderRow( $campaign );
		}

		echo '</tbody></table>';

		$this->pagination(
			$page,
			(int) $result['pages'],
			array(
				'page' => Menu::SLUG,
				'tab'  => Menu::TAB_CAMPAIGNS,
			)
		);
	}

	/**
	 * One campaign row.
	 *
	 * @param Campaign $campaign Campaign.
	 */
	private function renderRow( Campaign $campaign ): void {
		$detailUrl = Menu::url( Menu::TAB_CAMPAIGNS, array( 'campaign' => $campaign->id() ) );

		?>
		<tr data-campaign="<?php echo esc_attr( (string) $campaign->id() ); ?>" class="saletide-progress-row">
			<td class="column-primary">
				<strong><a href="<?php echo esc_url( $detailUrl ); ?>"><?php echo esc_html( $campaign->name() ); ?></a></strong>
				<div class="row-actions">
					<span><?php echo esc_html( $campaign->config()->operation()->describe( $this->plugin->currency()->symbol() ) ); ?></span>
					&middot;
					<span><?php echo esc_html( $campaign->config()->filters()->describe() ); ?></span>
				</div>
			</td>
			<td class="saletide-status-cell">
				<?php $this->statusPill( $campaign->status(), $campaign->statusLabel() ); ?>
			</td>
			<td>
				<div class="saletide-progress">
					<div class="saletide-progress__bar" role="progressbar"
						aria-valuenow="<?php echo esc_attr( (string) $campaign->progressPercent() ); ?>"
						aria-valuemin="0" aria-valuemax="100"
						aria-label="<?php esc_attr_e( 'Campaign progress', 'saletide-for-woocommerce' ); ?>">
						<span style="width: <?php echo esc_attr( (string) $campaign->progressPercent() ); ?>%"></span>
					</div>
					<span class="saletide-progress__text">
						<?php
						printf(
							/* translators: 1: processed items, 2: total items, 3: percentage. */
							esc_html__( '%1$s of %2$s (%3$s%%)', 'saletide-for-woocommerce' ),
							esc_html( number_format_i18n( $campaign->processedItems() ) ),
							esc_html( number_format_i18n( $campaign->totalItems() ) ),
							esc_html( (string) $campaign->progressPercent() )
						);
						?>
					</span>
				</div>
			</td>
			<td><?php echo esc_html( null === $campaign->startAt() ? __( 'Immediately', 'saletide-for-woocommerce' ) : Dates::display( $campaign->startAt() ) ); ?></td>
			<td>
				<a class="button button-small" href="<?php echo esc_url( $detailUrl ); ?>"><?php esc_html_e( 'View', 'saletide-for-woocommerce' ); ?></a>
				<?php if ( $campaign->isCancellable() ) : ?>
					<button type="button" class="button button-small saletide-cancel"
						data-campaign="<?php echo esc_attr( (string) $campaign->id() ); ?>">
						<?php esc_html_e( 'Cancel', 'saletide-for-woocommerce' ); ?>
					</button>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * A short list of recently finished campaigns, so the tab is never empty.
	 */
	private function renderRecent(): void {
		$recent = $this->plugin->campaigns()->all(
			array(
				'kind'     => Campaign::KIND_CAMPAIGN,
				'status'   => Campaign::finishedStatuses(),
				'per_page' => 5,
			)
		);

		if ( array() === $recent['items'] ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Recently finished', 'saletide-for-woocommerce' ) . '</h2>';
		echo '<table class="wp-list-table widefat fixed striped">';
		echo '<thead><tr>';
		echo '<th scope="col" class="column-primary">' . esc_html__( 'Campaign', 'saletide-for-woocommerce' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Status', 'saletide-for-woocommerce' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Changed', 'saletide-for-woocommerce' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Finished', 'saletide-for-woocommerce' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $recent['items'] as $campaign ) {
			printf(
				'<tr><td class="column-primary"><a href="%1$s">%2$s</a></td><td>%3$s</td><td>%4$s</td><td>%5$s</td></tr>',
				esc_url( Menu::url( Menu::TAB_HISTORY, array( 'campaign' => $campaign->id() ) ) ),
				esc_html( $campaign->name() ),
				esc_html( $campaign->statusLabel() ),
				esc_html( number_format_i18n( $campaign->succeededItems() ) ),
				esc_html( Dates::display( (string) $campaign->get( 'completed_at' ) ) )
			);
		}

		echo '</tbody></table>';
	}
}
