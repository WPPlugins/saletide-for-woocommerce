<?php
/**
 * Preview and override screen.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Admin\Screens;

use Saletide\Admin\Menu;
use Saletide\Admin\Upsell;
use Saletide\Domain\Campaign;
use Saletide\Domain\PriceOperation;
use Saletide\Edition;
use Saletide\Pricing\RoundingService;
use Saletide\Support\Capabilities;
use Saletide\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Shows exactly what a campaign will do, and lets it be adjusted per item.
 *
 * The table body is rendered by admin.js from the preview AJAX endpoint, for one
 * reason: a campaign can cover thousands of variations, and rendering them into
 * a single page response is the thing this plugin is specifically required not
 * to do. Pagination is over parent products, so a variable product always
 * appears with all of its variations together.
 *
 * Nothing on this screen writes to WooCommerce. Overrides are stored against the
 * draft campaign; product prices are untouched until Apply.
 */
final class PreviewScreen extends AbstractScreen {

	/**
	 * Render the screen.
	 */
	public function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$campaignId = isset( $_GET['campaign'] ) ? absint( wp_unslash( $_GET['campaign'] ) ) : 0;

		$campaign = $campaignId > 0 ? $this->plugin->campaigns()->find( $campaignId ) : null;

		if ( ! $campaign instanceof Campaign ) {
			$this->blankState(
				__( 'No campaign selected. Build a price update first and its preview will appear here.', 'saletide-for-woocommerce' ),
				Menu::url( Menu::TAB_NEW ),
				__( 'New price update', 'saletide-for-woocommerce' )
			);
			return;
		}

		if ( ! $campaign->isEditable() ) {
			$this->blankState(
				sprintf(
					/* translators: %s: campaign status. */
					__( 'This campaign has already been applied (status: %s). Open it from Campaigns or History to see its results.', 'saletide-for-woocommerce' ),
					$campaign->statusLabel()
				),
				Menu::url( Menu::TAB_HISTORY, array( 'campaign' => $campaign->id() ) ),
				__( 'View campaign', 'saletide-for-woocommerce' )
			);
			return;
		}

		$this->renderHeader( $campaign );
		$this->renderSummary( $campaign );
		$this->renderBulkBar();
		$this->renderTable();
		$this->renderApplyBar( $campaign );
		$this->renderOverrideDialog();
	}

	/**
	 * Campaign description strip.
	 *
	 * @param Campaign $campaign Campaign.
	 */
	private function renderHeader( Campaign $campaign ): void {
		$config    = $campaign->config();
		$operation = $config->operation();
		$symbol    = $this->plugin->currency()->symbol();

		$roundingLabels = RoundingService::modeLabels();
		$policyLabels   = RoundingService::policyLabels();
		$fieldLabels    = \Saletide\Domain\CampaignConfig::fieldLabels();

		$rounding = $roundingLabels[ $config->rounding()->mode() ] ?? $config->rounding()->mode();
		if ( $config->rounding()->usesPolicy() ) {
			$rounding .= ' · ' . ( $policyLabels[ $config->rounding()->policy() ] ?? '' );
		}

		?>
		<div class="saletide-summary-bar">
			<div class="saletide-summary-bar__title">
				<h2>
					<?php
					echo esc_html(
						$campaign->isEdit()
							? sprintf(
								/* translators: %s: campaign name. */
								__( 'Editing: %s', 'saletide-for-woocommerce' ),
								$campaign->name()
							)
							: $campaign->name()
					);
					?>
				</h2>
				<a class="button button-small" href="<?php echo esc_url( Menu::url( Menu::TAB_NEW, array( 'campaign' => $campaign->id() ) ) ); ?>">
					<?php esc_html_e( 'Change settings', 'saletide-for-woocommerce' ); ?>
				</a>
				<?php if ( ! $campaign->isEdit() ) : ?>
					<a class="button button-small" href="<?php echo esc_url( Menu::url( Menu::TAB_NEW ) ); ?>">
						<?php esc_html_e( 'Start over', 'saletide-for-woocommerce' ); ?>
					</a>
				<?php endif; ?>
			</div>
			<?php if ( $campaign->isEdit() ) : ?>
				<p class="saletide-edit-intro">
					<?php esc_html_e( 'Prices of products already in the campaign are shown as they were before it, and each row says what applying this edit does to it. Rolling back later still restores every price to what it was before the campaign.', 'saletide-for-woocommerce' ); ?>
				</p>
			<?php endif; ?>
			<ul class="saletide-facts">
				<li>
					<span class="saletide-facts__label"><?php esc_html_e( 'Rule', 'saletide-for-woocommerce' ); ?></span>
					<strong><?php echo esc_html( $operation->describe( $symbol ) ); ?></strong>
				</li>
				<li>
					<span class="saletide-facts__label"><?php esc_html_e( 'Writes to', 'saletide-for-woocommerce' ); ?></span>
					<strong><?php echo esc_html( $fieldLabels[ $config->targetField() ] ?? '' ); ?></strong>
				</li>
				<li>
					<span class="saletide-facts__label"><?php esc_html_e( 'Based on', 'saletide-for-woocommerce' ); ?></span>
					<strong><?php echo esc_html( $fieldLabels[ $config->baseField() ] ?? '' ); ?></strong>
				</li>
				<li>
					<span class="saletide-facts__label"><?php esc_html_e( 'Rounding', 'saletide-for-woocommerce' ); ?></span>
					<strong><?php echo esc_html( $rounding ); ?></strong>
				</li>
				<li>
					<span class="saletide-facts__label"><?php esc_html_e( 'Targeting', 'saletide-for-woocommerce' ); ?></span>
					<strong><?php echo esc_html( $config->filters()->describe() ); ?></strong>
				</li>
				<li>
					<span class="saletide-facts__label"><?php esc_html_e( 'Sale window', 'saletide-for-woocommerce' ); ?></span>
					<strong>
						<?php
						if ( null === $config->startAt() && null === $config->endAt() ) {
							esc_html_e( 'Immediately, no end date', 'saletide-for-woocommerce' );
						} else {
							printf(
								'%s → %s',
								esc_html( null === $config->startAt() ? __( 'Now', 'saletide-for-woocommerce' ) : Dates::display( $config->startAt() ) ),
								esc_html( null === $config->endAt() ? __( 'no end', 'saletide-for-woocommerce' ) : Dates::display( $config->endAt() ) )
							);
						}
						?>
					</strong>
				</li>
			</ul>
		</div>
		<?php
	}

	/**
	 * Totals panel, filled in progressively by JS.
	 *
	 * @param Campaign $campaign Campaign being previewed.
	 */
	private function renderSummary( Campaign $campaign ): void {
		?>
		<div class="postbox saletide-panel saletide-summary" id="saletide-summary">
			<h2 class="hndle"><span><?php esc_html_e( 'Summary', 'saletide-for-woocommerce' ); ?></span></h2>
			<div class="inside">
				<div class="saletide-summary__progress">
					<p class="saletide-summary__status" role="status" aria-live="polite">
						<?php esc_html_e( 'Calculating totals…', 'saletide-for-woocommerce' ); ?>
					</p>
				</div>
				<div class="saletide-stats" hidden>
					<?php
					$edit  = array(
						'edit_new'       => __( 'Added', 'saletide-for-woocommerce' ),
						'edit_changed'   => __( 'Price changes', 'saletide-for-woocommerce' ),
						'edit_removed'   => __( 'Taken out, price restored', 'saletide-for-woocommerce' ),
						'edit_unchanged' => __( 'No change', 'saletide-for-woocommerce' ),
					);
					$stats = array(
						'total_items'      => __( 'Items affected', 'saletide-for-woocommerce' ),
						'simple_products'  => __( 'Simple products', 'saletide-for-woocommerce' ),
						'variations'       => __( 'Variations', 'saletide-for-woocommerce' ),
						'variable_parents' => __( 'Variable products', 'saletide-for-woocommerce' ),
						'writable'         => __( 'Will be changed', 'saletide-for-woocommerce' ),
						'already_on_sale'  => __( 'Already on sale', 'saletide-for-woocommerce' ),
						'skipped'          => __( 'Skipped', 'saletide-for-woocommerce' ),
						'excluded'         => __( 'Excluded', 'saletide-for-woocommerce' ),
						'errors'           => __( 'Errors', 'saletide-for-woocommerce' ),
						'min_price'        => __( 'Lowest new price', 'saletide-for-woocommerce' ),
						'max_price'        => __( 'Highest new price', 'saletide-for-woocommerce' ),
						'average_discount' => __( 'Average effective discount', 'saletide-for-woocommerce' ),
					);

					if ( $campaign->isEdit() ) {
						// The edit tiles lead; "will be changed" would count
						// products whose price stays the same.
						unset( $stats['writable'] );
						$stats = array_merge( $edit, $stats );
					}

					foreach ( $stats as $key => $label ) :
						?>
						<div class="saletide-stat" data-stat="<?php echo esc_attr( $key ); ?>">
							<span class="saletide-stat__value">—</span>
							<span class="saletide-stat__label"><?php echo esc_html( $label ); ?></span>
						</div>
						<?php
					endforeach;
					?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Bulk override toolbar.
	 */
	private function renderBulkBar(): void {
		?>
		<div class="tablenav top saletide-bulk">
			<div class="alignleft actions bulkactions">
				<label class="screen-reader-text" for="saletide-bulk-action"><?php esc_html_e( 'Bulk action for selected rows', 'saletide-for-woocommerce' ); ?></label>
				<select id="saletide-bulk-action">
					<option value=""><?php esc_html_e( 'Bulk actions', 'saletide-for-woocommerce' ); ?></option>
					<optgroup label="<?php esc_attr_e( 'Other', 'saletide-for-woocommerce' ); ?>">
						<option value="exclude"><?php esc_html_e( 'Exclude selected', 'saletide-for-woocommerce' ); ?></option>
						<option value="inherit"><?php esc_html_e( 'Clear override (back to campaign default)', 'saletide-for-woocommerce' ); ?></option>
					</optgroup>
				</select>
				<button type="button" class="button" id="saletide-bulk-apply"><?php esc_html_e( 'Apply to selected', 'saletide-for-woocommerce' ); ?></button>
				<button type="button" class="button" id="saletide-clear-overrides"><?php esc_html_e( 'Clear all overrides', 'saletide-for-woocommerce' ); ?></button>
				<span class="saletide-override-count" role="status" aria-live="polite"></span>
			</div>
			<div class="alignright">
				<span class="saletide-pagination"></span>
			</div>
			<br class="clear">
		</div>
		<?php
	}

	/**
	 * The preview table shell.
	 */
	private function renderTable(): void {
		?>
		<table class="wp-list-table widefat fixed striped saletide-preview-table" id="saletide-preview">
			<thead>
				<tr>
					<td class="manage-column column-cb check-column">
						<label class="screen-reader-text" for="saletide-select-all"><?php esc_html_e( 'Select all rows', 'saletide-for-woocommerce' ); ?></label>
						<input type="checkbox" id="saletide-select-all">
					</td>
					<th scope="col" class="column-primary"><?php esc_html_e( 'Product', 'saletide-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'SKU', 'saletide-for-woocommerce' ); ?></th>
					<th scope="col" class="saletide-num"><?php esc_html_e( 'Regular', 'saletide-for-woocommerce' ); ?></th>
					<th scope="col" class="saletide-num"><?php esc_html_e( 'Current sale', 'saletide-for-woocommerce' ); ?></th>
					<th scope="col" class="saletide-num"><?php esc_html_e( 'Raw', 'saletide-for-woocommerce' ); ?></th>
					<th scope="col" class="saletide-num"><?php esc_html_e( 'New price', 'saletide-for-woocommerce' ); ?></th>
					<th scope="col" class="saletide-num"><?php esc_html_e( 'Effective', 'saletide-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Rule', 'saletide-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'saletide-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Override', 'saletide-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<tr class="saletide-loading-row">
					<td colspan="11"><span class="spinner is-active"></span> <?php esc_html_e( 'Loading preview…', 'saletide-for-woocommerce' ); ?></td>
				</tr>
			</tbody>
		</table>

		<div class="tablenav bottom">
			<div class="alignright"><span class="saletide-pagination"></span></div>
			<br class="clear">
		</div>
		<?php
	}

	/**
	 * Apply footer.
	 *
	 * @param Campaign $campaign Campaign.
	 */
	private function renderApplyBar( Campaign $campaign ): void {
		$schedulerReady = $this->plugin->scheduler()->isAvailable();

		if ( ! $schedulerReady ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'Action Scheduler is not available. Saletide will not run a bulk price change without a working background queue - check the Diagnostics tab.', 'saletide-for-woocommerce' )
			);
		}

		?>
		<div class="saletide-apply-bar">
			<div class="saletide-apply-bar__text">
				<?php if ( $campaign->isEdit() ) : ?>
					<h3><?php esc_html_e( 'Apply these changes?', 'saletide-for-woocommerce' ); ?></h3>
					<p>
						<?php esc_html_e( 'Only the differences are written: added products get their new price, changed prices are rewritten, and products taken out get back the price they had before the campaign. A product whose price was edited by hand since the campaign ran is left alone.', 'saletide-for-woocommerce' ); ?>
					</p>
				<?php else : ?>
					<h3><?php esc_html_e( 'Ready to apply?', 'saletide-for-woocommerce' ); ?></h3>
					<p>
						<?php esc_html_e( 'Every current price is snapshotted before anything changes, so this campaign can be rolled back exactly. Work happens in the background - you do not need to keep this tab open.', 'saletide-for-woocommerce' ); ?>
					</p>
				<?php endif; ?>
				<?php
				if ( ! $campaign->isEdit() ) {
					Upsell::hint(
						'preview-schedule',
						__( 'Want the sale to start and end by itself?', 'saletide-for-woocommerce' ),
						__( 'Scheduling is in Saletide Pro.', 'saletide-for-woocommerce' )
					);
				}
				?>
				<p class="saletide-apply-bar__errors" role="alert"></p>
			</div>
			<div class="saletide-apply-bar__action">
				<button type="button" class="button button-primary button-hero" id="saletide-apply"
					data-campaign="<?php echo esc_attr( (string) $campaign->id() ); ?>"
					data-token="<?php echo esc_attr( $campaign->token() ); ?>"
					data-edit="<?php echo $campaign->isEdit() ? '1' : '0'; ?>"
					<?php disabled( ! $schedulerReady || ! Capabilities::currentUserCanManage() ); ?>>
					<?php
					$campaign->isEdit()
						? esc_html_e( 'Apply changes', 'saletide-for-woocommerce' )
						: esc_html_e( 'Apply campaign', 'saletide-for-woocommerce' );
					?>
				</button>
			</div>
		</div>
		<?php
	}

	/**
	 * Per-row override editor, shown as an inline dialog.
	 */
	private function renderOverrideDialog(): void {
		?>
		<div class="saletide-dialog" id="saletide-override-dialog" role="dialog" aria-modal="true"
			aria-labelledby="saletide-dialog-title" hidden>
			<div class="saletide-dialog__panel">
				<h2 id="saletide-dialog-title"><?php esc_html_e( 'Override this item', 'saletide-for-woocommerce' ); ?></h2>
				<p class="saletide-dialog__subject"></p>

				<p>
					<label for="saletide-dialog-type"><?php esc_html_e( 'Rule', 'saletide-for-woocommerce' ); ?></label><br>
					<select id="saletide-dialog-type" class="saletide-wide">
						<option value="inherit"><?php esc_html_e( 'Inherit the campaign rule', 'saletide-for-woocommerce' ); ?></option>
						<option value="exclude"><?php esc_html_e( 'Exclude from this campaign', 'saletide-for-woocommerce' ); ?></option>
					</select>
				</p>


				<p class="saletide-dialog__error" role="alert"></p>

				<p class="saletide-dialog__actions">
					<button type="button" class="button button-primary" id="saletide-dialog-save"><?php esc_html_e( 'Save override', 'saletide-for-woocommerce' ); ?></button>
					<button type="button" class="button" id="saletide-dialog-cancel"><?php esc_html_e( 'Cancel', 'saletide-for-woocommerce' ); ?></button>
				</p>
			</div>
		</div>
		<?php
	}
}
