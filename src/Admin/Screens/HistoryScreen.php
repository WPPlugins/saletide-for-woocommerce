<?php
/**
 * Campaign history screen.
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
 * Every campaign that has run, with its results and a rollback button.
 *
 * Rollback rows include rollbacks themselves: undoing a sale is an auditable
 * action with an author and a timestamp, not an invisible correction.
 */
final class HistoryScreen extends AbstractScreen {

	/**
	 * Render the list.
	 */
	public function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:enable

		$result = $this->plugin->campaigns()->all(
			array(
				'page'     => $page,
				'per_page' => 20,
				'search'   => $search,
			)
		);

		$this->renderSearch( $search );

		if ( array() === $result['items'] ) {
			$this->blankState(
				'' !== $search
					? __( 'No campaigns matched that search.', 'saletide-for-woocommerce' )
					: __( 'No campaigns have been run yet. Once you apply a price update it appears here, with a full before-and-after record and a rollback button.', 'saletide-for-woocommerce' ),
				Menu::url( Menu::TAB_NEW ),
				__( 'New price update', 'saletide-for-woocommerce' )
			);
			return;
		}

		echo '<table class="wp-list-table widefat fixed striped saletide-history">';
		echo '<thead><tr>';
		echo '<th scope="col" class="column-primary">' . esc_html__( 'Campaign', 'saletide-for-woocommerce' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Operation', 'saletide-for-woocommerce' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Created', 'saletide-for-woocommerce' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'By', 'saletide-for-woocommerce' ) . '</th>';
		echo '<th scope="col" class="saletide-num">' . esc_html__( 'Changed', 'saletide-for-woocommerce' ) . '</th>';
		echo '<th scope="col" class="saletide-num">' . esc_html__( 'Issues', 'saletide-for-woocommerce' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Status', 'saletide-for-woocommerce' ) . '</th>';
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
				'tab'  => Menu::TAB_HISTORY,
				's'    => $search,
			)
		);
	}

	/**
	 * Search box.
	 *
	 * @param string $search Current search term.
	 */
	private function renderSearch( string $search ): void {
		?>
		<form method="get" class="saletide-search-form">
			<input type="hidden" name="page" value="<?php echo esc_attr( Menu::SLUG ); ?>">
			<input type="hidden" name="tab" value="<?php echo esc_attr( Menu::TAB_HISTORY ); ?>">
			<p class="search-box">
				<label class="screen-reader-text" for="saletide-history-search"><?php esc_html_e( 'Search campaigns', 'saletide-for-woocommerce' ); ?></label>
				<input type="search" id="saletide-history-search" name="s" value="<?php echo esc_attr( $search ); ?>">
				<button type="submit" class="button"><?php esc_html_e( 'Search campaigns', 'saletide-for-woocommerce' ); ?></button>
			</p>
		</form>
		<?php
	}

	/**
	 * One history row.
	 *
	 * @param Campaign $campaign Campaign.
	 */
	private function renderRow( Campaign $campaign ): void {
		$detailUrl = Menu::url( Menu::TAB_HISTORY, array( 'campaign' => $campaign->id() ) );
		$user      = get_userdata( $campaign->createdBy() );
		$issues    = $campaign->failedItems() + $campaign->conflictItems();

		?>
		<tr>
			<td class="column-primary">
				<strong><a href="<?php echo esc_url( $detailUrl ); ?>"><?php echo esc_html( $campaign->name() ); ?></a></strong>
				<?php if ( $campaign->isRollback() ) : ?>
					<span class="saletide-tag"><?php esc_html_e( 'rollback', 'saletide-for-woocommerce' ); ?></span>
				<?php elseif ( $campaign->isEdit() ) : ?>
					<span class="saletide-tag"><?php esc_html_e( 'edit', 'saletide-for-woocommerce' ); ?></span>
				<?php endif; ?>
				<div class="row-actions">
					<span><?php echo esc_html( $campaign->config()->filters()->describe() ); ?></span>
				</div>
			</td>
			<td>
				<?php
				echo esc_html( $campaign->config()->operation()->describe( $this->plugin->currency()->symbol() ) );
				$rounding = $campaign->config()->rounding();
				if ( \Saletide\Domain\RoundingRule::MODE_NONE !== $rounding->mode() ) {
					echo '<br><span class="description">' . esc_html( \Saletide\Pricing\RoundingService::modeLabels()[ $rounding->mode() ] ?? $rounding->mode() ) . '</span>';
				}
				?>
			</td>
			<td><?php echo esc_html( Dates::display( (string) $campaign->get( 'created_at' ) ) ); ?></td>
			<td><?php echo esc_html( $user ? $user->display_name : __( 'Unknown', 'saletide-for-woocommerce' ) ); ?></td>
			<td class="saletide-num"><?php echo esc_html( number_format_i18n( $campaign->succeededItems() ) ); ?></td>
			<td class="saletide-num">
				<?php if ( $issues > 0 ) : ?>
					<span class="saletide-issue"><?php echo esc_html( number_format_i18n( $issues ) ); ?></span>
				<?php else : ?>
					—
				<?php endif; ?>
			</td>
			<td><?php $this->statusPill( $campaign->status(), $campaign->statusLabel() ); ?></td>
			<td>
				<a class="button button-small" href="<?php echo esc_url( $detailUrl ); ?>"><?php esc_html_e( 'View', 'saletide-for-woocommerce' ); ?></a>

				<?php if ( $campaign->isRollbackable() ) : ?>
					<button type="button" class="button button-small saletide-rollback"
						data-campaign="<?php echo esc_attr( (string) $campaign->id() ); ?>">
						<?php esc_html_e( 'Roll back', 'saletide-for-woocommerce' ); ?>
					</button>
				<?php endif; ?>

				<?php if ( $campaign->isEditable() ) : ?>
					<a class="button button-small" href="<?php echo esc_url( Menu::url( Menu::TAB_PREVIEW, array( 'campaign' => $campaign->id() ) ) ); ?>">
						<?php esc_html_e( 'Continue', 'saletide-for-woocommerce' ); ?>
					</a>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}
}
