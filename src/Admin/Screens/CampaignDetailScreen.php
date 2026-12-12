<?php
/**
 * Campaign detail screen.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Admin\Screens;

use Saletide\Admin\Menu;
use Saletide\Campaigns\ItemRepository;
use Saletide\Admin\Upsell;
use Saletide\Domain\Campaign;
use Saletide\Domain\ResolvedRule;
use Saletide\Support\Capabilities;
use Saletide\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Item-level before and after for a single campaign.
 *
 * This is the screen an administrator opens when they need to answer "what
 * exactly did this do to that product", so it shows the stored snapshot values
 * rather than re-reading the products: the record of what happened must not
 * change when someone edits a price afterwards.
 */
final class CampaignDetailScreen extends AbstractScreen {

	/**
	 * Render the detail view.
	 *
	 * @param int    $campaignId Campaign id.
	 * @param string $backTab    Tab to return to.
	 */
	public function render( int $campaignId, string $backTab = Menu::TAB_HISTORY ): void {
		$campaign = $this->plugin->campaigns()->find( $campaignId );

		if ( ! $campaign instanceof Campaign ) {
			$this->blankState( __( 'Campaign not found.', 'saletide-for-woocommerce' ), Menu::url( $backTab ), __( 'Back', 'saletide-for-woocommerce' ) );
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$status = isset( $_GET['item_status'] ) ? sanitize_key( wp_unslash( $_GET['item_status'] ) ) : '';
		// phpcs:enable

		$this->renderHeader( $campaign, $backTab );
		if ( Campaign::STATUS_COMPLETED === $campaign->status() && Campaign::KIND_CAMPAIGN === $campaign->kind() ) {
			Upsell::afterCampaign();
		}
		$this->renderStats( $campaign );
		$this->renderFilters( $campaign, $backTab, $status );

		$result = $this->plugin->items()->page( $campaignId, $page, 50, $status );

		if ( array() === $result['items'] ) {
			$this->blankState( __( 'No items recorded for this filter.', 'saletide-for-woocommerce' ) );
			return;
		}

		$this->renderItemsTable( $result['items'] );

		$this->pagination(
			$page,
			(int) $result['pages'],
			array(
				'page'        => Menu::SLUG,
				'tab'         => $backTab,
				'campaign'    => $campaignId,
				'item_status' => $status,
			)
		);
	}

	/**
	 * Title and action buttons.
	 *
	 * @param Campaign $campaign Campaign.
	 * @param string   $backTab  Tab to return to.
	 */
	private function renderHeader( Campaign $campaign, string $backTab ): void {

		$deleteUrl = wp_nonce_url(
			Menu::url(
				$backTab,
				array(
					'campaign'         => $campaign->id(),
					'saletide_action' => 'delete_campaign',
				)
			),
			'saletide_delete_campaign'
		);

		?>
		<div class="saletide-detail-header">
			<p>
				<a href="<?php echo esc_url( Menu::url( $backTab ) ); ?>">&larr; <?php esc_html_e( 'Back to list', 'saletide-for-woocommerce' ); ?></a>
			</p>
			<h2>
				<?php echo esc_html( $campaign->name() ); ?>
				<?php $this->statusPill( $campaign->status(), $campaign->statusLabel() ); ?>
			</h2>

			<?php if ( $campaign->isEdit() && $campaign->parentCampaignId() > 0 ) : ?>
				<p>
					<?php
					printf(
						/* translators: %s: link to the campaign that was edited. */
						esc_html__( 'A change to %s.', 'saletide-for-woocommerce' ),
						'<a href="' . esc_url( Menu::url( $backTab, array( 'campaign' => $campaign->parentCampaignId() ) ) ) . '">' . esc_html__( 'the campaign it edited', 'saletide-for-woocommerce' ) . '</a>'
					);
					?>
				</p>
			<?php endif; ?>

			<p class="saletide-detail-actions">

				<?php if ( $campaign->isRollbackable() ) : ?>
					<button type="button" class="button button-primary saletide-rollback"
						data-campaign="<?php echo esc_attr( (string) $campaign->id() ); ?>">
						<?php esc_html_e( 'Roll back this campaign', 'saletide-for-woocommerce' ); ?>
					</button>
				<?php endif; ?>

				<?php if ( $campaign->hasRetryableItems() ) : ?>
					<button type="button" class="button saletide-retry"
						data-campaign="<?php echo esc_attr( (string) $campaign->id() ); ?>">
						<?php esc_html_e( 'Retry failed items', 'saletide-for-woocommerce' ); ?>
					</button>
				<?php endif; ?>

				<?php if ( $campaign->isCancellable() ) : ?>
					<button type="button" class="button saletide-cancel"
						data-campaign="<?php echo esc_attr( (string) $campaign->id() ); ?>">
						<?php esc_html_e( 'Cancel remaining work', 'saletide-for-woocommerce' ); ?>
					</button>
				<?php endif; ?>

				<?php if ( ! $campaign->isActive() && Capabilities::currentUserCanForce() ) : ?>
					<a class="button button-link-delete" href="<?php echo esc_url( $deleteUrl ); ?>"
						onclick="return confirm('<?php echo esc_js( __( 'Delete this campaign and its rollback snapshot? This cannot be undone.', 'saletide-for-woocommerce' ) ); ?>');">
						<?php esc_html_e( 'Delete', 'saletide-for-woocommerce' ); ?>
					</a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Counters and configuration facts.
	 *
	 * @param Campaign $campaign Campaign.
	 */
	private function renderStats( Campaign $campaign ): void {
		$config = $campaign->config();
		$user   = get_userdata( $campaign->createdBy() );

		$facts = array(
			__( 'Operation', 'saletide-for-woocommerce' )      => $config->operation()->describe( $this->plugin->currency()->symbol() ),
			__( 'Writes to', 'saletide-for-woocommerce' )      => \Saletide\Domain\CampaignConfig::fieldLabels()[ $config->targetField() ] ?? '',
			__( 'Rounding', 'saletide-for-woocommerce' )       => \Saletide\Pricing\RoundingService::modeLabels()[ $config->rounding()->mode() ] ?? $config->rounding()->mode(),
			__( 'Targeting', 'saletide-for-woocommerce' )      => $config->filters()->describe(),
			__( 'Created', 'saletide-for-woocommerce' )        => Dates::display( (string) $campaign->get( 'created_at' ) ),
			__( 'Created by', 'saletide-for-woocommerce' )     => $user ? $user->display_name : __( 'Unknown', 'saletide-for-woocommerce' ),
			__( 'Sale starts', 'saletide-for-woocommerce' )    => null === $config->startAt() ? __( 'Immediately', 'saletide-for-woocommerce' ) : Dates::display( $config->startAt() ),
			__( 'Sale ends', 'saletide-for-woocommerce' )      => null === $config->endAt() ? __( 'No end date', 'saletide-for-woocommerce' ) : Dates::display( $config->endAt() ),
			__( 'Completed', 'saletide-for-woocommerce' )      => Dates::display( (string) $campaign->get( 'completed_at' ) ),
			__( 'Rolled back', 'saletide-for-woocommerce' )    => Dates::display( (string) $campaign->get( 'rolled_back_at' ) ),
		);

		echo '<div class="saletide-stats saletide-stats--detail">';

		$counters = array(
			__( 'Total items', 'saletide-for-woocommerce' ) => $campaign->totalItems(),
			__( 'Changed', 'saletide-for-woocommerce' )     => $campaign->succeededItems(),
			__( 'Skipped', 'saletide-for-woocommerce' )     => $campaign->skippedItems(),
			__( 'Failed', 'saletide-for-woocommerce' )      => $campaign->failedItems(),
			__( 'Conflicts', 'saletide-for-woocommerce' )   => $campaign->conflictItems(),
		);

		foreach ( $counters as $label => $value ) {
			printf(
				'<div class="saletide-stat"><span class="saletide-stat__value">%1$s</span><span class="saletide-stat__label">%2$s</span></div>',
				esc_html( number_format_i18n( $value ) ),
				esc_html( $label )
			);
		}

		echo '</div>';

		echo '<table class="widefat striped saletide-facts-table"><tbody>';
		foreach ( $facts as $label => $value ) {
			printf(
				'<tr><th scope="row">%1$s</th><td>%2$s</td></tr>',
				esc_html( $label ),
				esc_html( (string) $value )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * Status filter links.
	 *
	 * @param Campaign $campaign Campaign.
	 * @param string   $backTab  Tab.
	 * @param string   $current  Current status filter.
	 */
	private function renderFilters( Campaign $campaign, string $backTab, string $current ): void {
		$counts = $this->plugin->items()->countsByStatus( $campaign->id() );

		$labels = array(
			''                                  => __( 'All', 'saletide-for-woocommerce' ),
			ItemRepository::STATUS_APPLIED      => __( 'Applied', 'saletide-for-woocommerce' ),
			ItemRepository::STATUS_ROLLED_BACK  => __( 'Rolled back', 'saletide-for-woocommerce' ),
			ItemRepository::STATUS_SKIPPED      => __( 'Skipped', 'saletide-for-woocommerce' ),
			ItemRepository::STATUS_EXCLUDED     => __( 'Excluded', 'saletide-for-woocommerce' ),
			ItemRepository::STATUS_FAILED       => __( 'Failed', 'saletide-for-woocommerce' ),
			ItemRepository::STATUS_CONFLICT     => __( 'Conflicts', 'saletide-for-woocommerce' ),
			ItemRepository::STATUS_PENDING      => __( 'Pending', 'saletide-for-woocommerce' ),
			ItemRepository::STATUS_REMOVED      => __( 'Removed', 'saletide-for-woocommerce' ),
		);

		echo '<ul class="subsubsub">';

		$links = array();
		foreach ( $labels as $status => $label ) {
			if ( '' !== $status && empty( $counts[ $status ] ) ) {
				continue;
			}

			$count = '' === $status ? array_sum( $counts ) : ( $counts[ $status ] ?? 0 );

			$links[] = sprintf(
				'<li><a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a></li>',
				esc_url(
					Menu::url(
						$backTab,
						array(
							'campaign'    => $campaign->id(),
							'item_status' => $status,
						)
					)
				),
				$status === $current ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( $count ) )
			);
		}

		echo wp_kses_post( implode( ' | ', $links ) );
		echo '</ul><br class="clear">';
	}

	/**
	 * The item table.
	 *
	 * @param array<int,array<string,mixed>> $items Item rows.
	 */
	private function renderItemsTable( array $items ): void {
		$sourceLabels = ResolvedRule::sourceLabels();

		?>
		<table class="wp-list-table widefat fixed striped saletide-items">
			<thead>
				<tr>
					<th scope="col" class="column-primary"><?php esc_html_e( 'Item', 'saletide-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'SKU', 'saletide-for-woocommerce' ); ?></th>
					<th scope="col" class="saletide-num"><?php esc_html_e( 'Before', 'saletide-for-woocommerce' ); ?></th>
					<th scope="col" class="saletide-num"><?php esc_html_e( 'After', 'saletide-for-woocommerce' ); ?></th>
					<th scope="col" class="saletide-num"><?php esc_html_e( 'Effective', 'saletide-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Rule from', 'saletide-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'saletide-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $items as $item ) : ?>
					<tr>
						<td class="column-primary">
							<strong><?php echo esc_html( (string) $item['name'] ); ?></strong>
							<?php if ( '' !== (string) $item['attributes'] ) : ?>
								<div class="description"><?php echo esc_html( (string) $item['attributes'] ); ?></div>
							<?php endif; ?>
							<div class="row-actions">
								<span>
									<?php
									printf(
										/* translators: %d: product or variation ID. */
										esc_html__( 'ID %d', 'saletide-for-woocommerce' ),
										(int) $item['product_id']
									);
									?>
								</span>
								<?php if ( (int) $item['parent_id'] > 0 ) : ?>
									&middot;
									<span>
										<?php
										printf(
											/* translators: %d: parent product ID. */
											esc_html__( 'parent %d', 'saletide-for-woocommerce' ),
											(int) $item['parent_id']
										);
										?>
									</span>
								<?php endif; ?>
								<?php if ( '' !== (string) $item['language_code'] ) : ?>
									&middot; <span><?php echo esc_html( strtoupper( (string) $item['language_code'] ) ); ?></span>
								<?php endif; ?>
								<?php if ( (int) $item['translation_count'] > 0 ) : ?>
									&middot;
									<span>
										<?php
										printf(
											/* translators: %d: number of translations. */
											esc_html( _n( '%d translation', '%d translations', (int) $item['translation_count'], 'saletide-for-woocommerce' ) ),
											(int) $item['translation_count']
										);
										?>
									</span>
								<?php endif; ?>
							</div>
						</td>
						<td><?php echo esc_html( (string) $item['sku'] ); ?></td>
						<td class="saletide-num">
							<?php echo esc_html( $this->price( $item['source_regular_price'] ) ); ?>
							<?php if ( null !== $item['source_sale_price'] && '' !== $item['source_sale_price'] ) : ?>
								<br><span class="saletide-was"><?php echo esc_html( $this->price( $item['source_sale_price'] ) ); ?></span>
							<?php endif; ?>
						</td>
						<td class="saletide-num">
							<?php if ( ItemRepository::STATUS_REMOVED === (string) $item['status'] ) : ?>
								<span class="description"><?php esc_html_e( 'price restored', 'saletide-for-woocommerce' ); ?></span>
							<?php else : ?>
							<?php echo esc_html( $this->price( $item['target_regular_price'] ) ); ?>
							<?php if ( ! empty( $item['clears_sale'] ) ) : ?>
								<br><span class="saletide-was"><?php esc_html_e( 'sale cleared', 'saletide-for-woocommerce' ); ?></span>
							<?php elseif ( null !== $item['target_sale_price'] && '' !== $item['target_sale_price'] ) : ?>
								<br><strong><?php echo esc_html( $this->price( $item['target_sale_price'] ) ); ?></strong>
							<?php endif; ?>
							<?php endif; ?>
						</td>
						<td class="saletide-num">
							<?php
							echo ItemRepository::STATUS_REMOVED !== (string) $item['status'] && null !== $item['effective_discount'] && '' !== $item['effective_discount']
								? esc_html( number_format_i18n( (float) $item['effective_discount'], 2 ) . '%' )
								: '—';
							?>
						</td>
						<td><?php echo esc_html( $sourceLabels[ (string) $item['override_source'] ] ?? (string) $item['override_source'] ); ?></td>
						<td>
							<?php $this->statusPill( (string) $item['status'], $this->itemStatusLabel( (string) $item['status'] ) ); ?>
							<?php if ( ! empty( $item['error_message'] ) ) : ?>
								<div class="description saletide-error-text"><?php echo esc_html( (string) $item['error_message'] ); ?></div>
							<?php elseif ( ! empty( $item['exclusion_reason'] ) ) : ?>
								<div class="description"><?php echo esc_html( (string) $item['exclusion_reason'] ); ?></div>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Human label for an item status.
	 *
	 * @param string $status Status.
	 */
	private function itemStatusLabel( string $status ): string {
		$labels = array(
			ItemRepository::STATUS_PENDING     => __( 'Pending', 'saletide-for-woocommerce' ),
			ItemRepository::STATUS_CLAIMED     => __( 'In progress', 'saletide-for-woocommerce' ),
			ItemRepository::STATUS_APPLIED     => __( 'Applied', 'saletide-for-woocommerce' ),
			ItemRepository::STATUS_SKIPPED     => __( 'Skipped', 'saletide-for-woocommerce' ),
			ItemRepository::STATUS_EXCLUDED    => __( 'Excluded', 'saletide-for-woocommerce' ),
			ItemRepository::STATUS_FAILED      => __( 'Failed', 'saletide-for-woocommerce' ),
			ItemRepository::STATUS_CONFLICT    => __( 'Conflict', 'saletide-for-woocommerce' ),
			ItemRepository::STATUS_ROLLED_BACK => __( 'Rolled back', 'saletide-for-woocommerce' ),
			ItemRepository::STATUS_REMOVED     => __( 'Removed', 'saletide-for-woocommerce' ),
		);

		return $labels[ $status ] ?? $status;
	}
}
