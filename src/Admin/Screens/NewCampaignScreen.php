<?php
/**
 * New price update screen.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Admin\Screens;

use Saletide\Admin\Menu;
use Saletide\Admin\Notices;
use Saletide\Admin\Upsell;
use Saletide\Domain\Campaign;
use Saletide\Domain\CampaignConfig;
use Saletide\Domain\Filters;
use Saletide\Domain\PriceOperation;
use Saletide\Domain\RoundingRule;
use Saletide\Edition;
use Saletide\Support\Dates;
use Saletide\Support\Decimal;
use Saletide\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The campaign builder form.
 *
 * Written for a store manager, not a developer: the sale-price workflow is the
 * default path, the recommended options are pre-selected, and the destructive
 * choices carry their warnings inline rather than in documentation.
 */
final class NewCampaignScreen extends AbstractScreen {

	/**
	 * Render the form.
	 */
	public function render(): void {
		$settings = Settings::all();
		$symbol   = $this->plugin->currency()->symbol();
		$campaign = $this->requestedDraft();
		$values   = $this->formValues( $campaign, $settings );

		if ( $campaign instanceof Campaign && $campaign->isEdit() ) {
			printf(
				'<div class="notice notice-info inline saletide-edit-notice"><p><strong>%1$s</strong> %2$s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: campaign name. */
						__( 'Editing "%s".', 'saletide-for-woocommerce' ),
						$campaign->name()
					)
				),
				esc_html__( 'Change anything below. The next screen shows what changes for each product, and nothing is written until you apply.', 'saletide-for-woocommerce' )
			);
		}

		$multicurrencyNotice = $this->plugin->currency()->storeNotice();
		if ( '' !== $multicurrencyNotice ) {
			printf( '<div class="notice notice-info inline"><p>%s</p></div>', esc_html( $multicurrencyNotice ) );
		}

		if ( $this->plugin->wpml()->isActive() ) {
			printf(
				'<div class="notice notice-info inline"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: default language code. */
						__( 'WPML is active. Saletide targets original-language products only (default language: %s) and lets WooCommerce Multilingual synchronise the price to translations, so nothing is discounted twice.', 'saletide-for-woocommerce' ),
						strtoupper( $this->plugin->wpml()->defaultLanguage() )
					)
				)
			);
		}

		if ( ! $campaign instanceof Campaign
			&& '1' !== (string) get_user_meta( get_current_user_id(), 'saletide_quickstart_dismissed', true )
			&& ! $this->plugin->campaigns()->hasAnyCampaign()
		) {
			$this->renderQuickStartCard();
		}

		?>
		<form method="post" action="<?php echo esc_url( Menu::url( Menu::TAB_NEW ) ); ?>" class="saletide-form">
			<?php wp_nonce_field( 'saletide_create_campaign' ); ?>
			<input type="hidden" name="saletide_action" value="create_campaign">
			<?php if ( $campaign instanceof Campaign ) : ?>
				<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $campaign->id() ); ?>">
			<?php endif; ?>

			<div class="saletide-columns">
				<div class="saletide-column saletide-column--main">
					<?php
					$this->renderScopePanel( $values );
					$this->renderOperationPanel( $values, $symbol );
					$this->renderRoundingPanel( $values );
					if ( Upsell::enabled() ) {
						$this->renderSchedulePreviewPanel();
					}
					?>
				</div>
				<div class="saletide-column saletide-column--side">
					<?php $this->renderSummaryPanel(); ?>
				</div>
			</div>

			<p class="submit">
				<button type="submit" class="button button-primary button-hero">
					<?php esc_html_e( 'Preview changes', 'saletide-for-woocommerce' ); ?>
				</button>
				<span class="description">
					<?php esc_html_e( 'Nothing is changed yet. The next screen shows every affected price before you commit.', 'saletide-for-woocommerce' ); ?>
				</span>
			</p>
		</form>
		<?php
	}

	/**
	 * The draft named in the request, when the form is reopened to change it.
	 */
	private function requestedDraft(): ?Campaign {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$id = isset( $_REQUEST['campaign'] ) ? absint( wp_unslash( $_REQUEST['campaign'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in Menu::handleActions().
		$id = $id > 0 ? $id : ( isset( $_POST['campaign_id'] ) ? absint( wp_unslash( $_POST['campaign_id'] ) ) : 0 );

		$campaign = $id > 0 ? $this->plugin->campaigns()->find( $id ) : null;

		return $campaign instanceof Campaign && $campaign->isEditable() ? $campaign : null;
	}

	/**
	 * What the form shows: a draft's saved settings, or the defaults.
	 *
	 * @param Campaign|null       $campaign Draft being changed, if any.
	 * @param array<string,mixed> $settings Plugin settings.
	 * @return array<string,mixed>
	 */
	private function formValues( ?Campaign $campaign, array $settings ): array {
		if ( ! $campaign instanceof Campaign ) {
			return array(
				/* translators: %s: date. */
				'name'                 => sprintf( __( 'Sale %s', 'saletide-for-woocommerce' ), wp_date( 'Y-m-d' ) ),
				'filters'              => ( new Filters( array() ) )->toArray(),
				'target_field'         => (string) $settings['default_target_field'],
				'base_field'           => (string) $settings['default_base_field'],
				'operation_type'       => PriceOperation::TYPE_PERCENT_DECREASE,
				'amount'               => '20',
				'existing_sale_policy' => (string) $settings['default_existing_sale_policy'],
				'rounding_mode'        => (string) $settings['default_rounding_mode'],
				'rounding_value'       => (string) $settings['default_custom_ending'],
				'rounding_policy'      => (string) $settings['default_rounding_policy'],
				'start_at'             => '',
				'end_at'               => '',
			);
		}

		$config   = $campaign->config();
		$amount   = $config->operation()->amount();
		$rounding = $config->rounding();
		$step     = RoundingRule::MODE_CUSTOM_INCREMENT === $rounding->mode() ? $rounding->increment() : $rounding->ending();

		return array(
			'name'                 => $campaign->name(),
			'filters'              => $config->filters()->toArray(),
			'target_field'         => $config->targetField(),
			'base_field'           => $config->baseField(),
			'operation_type'       => $config->operation()->type(),
			'amount'               => $amount instanceof Decimal ? self::plainNumber( $amount ) : '',
			'existing_sale_policy' => $config->existingSalePolicy(),
			'rounding_mode'        => $rounding->mode(),
			'rounding_value'       => $step instanceof Decimal ? self::plainNumber( $step ) : (string) $settings['default_custom_ending'],
			'rounding_policy'      => $rounding->policy(),
			'start_at'             => Dates::toLocalInput( $config->startAt() ),
			'end_at'               => Dates::toLocalInput( $config->endAt() ),
		);
	}

	/**
	 * A decimal as a person would type it: 20, 12.5, 0.99.
	 *
	 * @param Decimal $value Value.
	 */
	private static function plainNumber( Decimal $value ): string {
		$text = $value->toString( 6 );

		return false === strpos( $text, '.' ) ? $text : rtrim( rtrim( $text, '0' ), '.' );
	}

	/**
	 * Product targeting.
	 *
	 * @param array<string,mixed> $values Form values.
	 */
	private function renderScopePanel( array $values ): void {
		$filters  = $values['filters'];
		$filtered = Filters::SCOPE_FILTERED === $filters['scope'];
		?>
		<div class="postbox saletide-panel">
			<h2 class="hndle"><span><?php esc_html_e( '1. Which products?', 'saletide-for-woocommerce' ); ?></span></h2>
			<div class="inside">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="saletide-name"><?php esc_html_e( 'Campaign name', 'saletide-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="saletide-name" name="name" class="regular-text"
								value="<?php echo esc_attr( $values['name'] ); ?>">
							<p class="description"><?php esc_html_e( 'Used in the history list so you can find this campaign later.', 'saletide-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Scope', 'saletide-for-woocommerce' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Product scope', 'saletide-for-woocommerce' ); ?></legend>
								<label>
									<input type="radio" name="filters[scope]" value="<?php echo esc_attr( Filters::SCOPE_ALL ); ?>" <?php checked( ! $filtered ); ?>
										class="saletide-scope-toggle">
									<?php esc_html_e( 'All products', 'saletide-for-woocommerce' ); ?>
								</label><br>
								<label>
									<input type="radio" name="filters[scope]" value="<?php echo esc_attr( Filters::SCOPE_FILTERED ); ?>" <?php checked( $filtered ); ?>
										class="saletide-scope-toggle">
									<?php esc_html_e( 'A filtered selection', 'saletide-for-woocommerce' ); ?>
								</label>
							</fieldset>
						</td>
					</tr>
				</table>

				<div class="saletide-filters" <?php echo $filtered ? '' : 'hidden'; ?>>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="saletide-products"><?php esc_html_e( 'Specific products', 'saletide-for-woocommerce' ); ?></label></th>
							<td>
								<select id="saletide-products" name="filters[product_ids][]" class="wc-product-search" multiple="multiple"
									style="width: 100%;"
									data-placeholder="<?php esc_attr_e( 'Search for a product…', 'saletide-for-woocommerce' ); ?>"
									data-action="woocommerce_json_search_products">
									<?php foreach ( $filters['product_ids'] as $productId ) : ?>
										<?php $product = wc_get_product( $productId ); ?>
										<option value="<?php echo esc_attr( (string) $productId ); ?>" selected>
											<?php echo esc_html( $product ? wp_strip_all_tags( $product->get_formatted_name() ) : '#' . $productId ); ?>
										</option>
									<?php endforeach; ?>
								</select>
								<p class="description"><?php esc_html_e( 'Leave empty to include everything matching the filters below.', 'saletide-for-woocommerce' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="saletide-categories"><?php esc_html_e( 'Categories', 'saletide-for-woocommerce' ); ?></label></th>
							<td>
								<?php $this->renderCategorySelect( $filters['category_ids'] ); ?>
								<p>
									<label>
										<input type="checkbox" name="filters[include_children]" value="1" <?php checked( $filters['include_children'] ); ?>>
										<?php esc_html_e( 'Include child categories', 'saletide-for-woocommerce' ); ?>
									</label>
								</p>
								<p>
									<label for="saletide-cat-match"><?php esc_html_e( 'When several categories are selected:', 'saletide-for-woocommerce' ); ?></label>
									<select id="saletide-cat-match" name="filters[category_match]">
										<option value="<?php echo esc_attr( Filters::CATEGORY_MATCH_ANY ); ?>" <?php selected( $filters['category_match'], Filters::CATEGORY_MATCH_ANY ); ?>><?php esc_html_e( 'Match any of them', 'saletide-for-woocommerce' ); ?></option>
										<option value="<?php echo esc_attr( Filters::CATEGORY_MATCH_ALL ); ?>" <?php selected( $filters['category_match'], Filters::CATEGORY_MATCH_ALL ); ?>><?php esc_html_e( 'Match all of them', 'saletide-for-woocommerce' ); ?></option>
									</select>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="saletide-tags"><?php esc_html_e( 'Tags', 'saletide-for-woocommerce' ); ?></label></th>
							<td><?php $this->renderTagSelect( $filters['tag_ids'] ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Product type', 'saletide-for-woocommerce' ); ?></th>
							<td>
								<fieldset>
									<legend class="screen-reader-text"><?php esc_html_e( 'Product type', 'saletide-for-woocommerce' ); ?></legend>
									<label><input type="checkbox" name="filters[product_types][]" value="simple" <?php checked( in_array( 'simple', $filters['product_types'], true ) ); ?>> <?php esc_html_e( 'Simple', 'saletide-for-woocommerce' ); ?></label><br>
									<label><input type="checkbox" name="filters[product_types][]" value="variable" <?php checked( in_array( 'variable', $filters['product_types'], true ) ); ?>> <?php esc_html_e( 'Variable', 'saletide-for-woocommerce' ); ?></label>
									<p class="description"><?php esc_html_e( 'Leave both unchecked to include simple and variable products. Grouped, external and subscription products are never modified.', 'saletide-for-woocommerce' ); ?></p>
								</fieldset>
							</td>
						</tr>
					</table>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Price operation.
	 *
	 * @param array<string,mixed> $values Form values.
	 * @param string              $symbol Currency symbol.
	 */
	private function renderOperationPanel( array $values, string $symbol ): void {
		?>
		<div class="postbox saletide-panel">
			<h2 class="hndle"><span><?php esc_html_e( '2. What should change?', 'saletide-for-woocommerce' ); ?></span></h2>
			<div class="inside">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="saletide-target"><?php esc_html_e( 'Price to change', 'saletide-for-woocommerce' ); ?></label></th>
						<td>
							<select id="saletide-target" name="target_field">
								<?php foreach ( CampaignConfig::fieldLabels() as $value => $label ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>"
										<?php selected( $values['target_field'], $value ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Sale price is the usual choice: the regular price stays intact and the storefront shows the struck-through original.', 'saletide-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="saletide-operation"><?php esc_html_e( 'Operation', 'saletide-for-woocommerce' ); ?></label></th>
						<td>
							<select id="saletide-operation" name="operation_type">
								<?php foreach ( Edition::operationLabels() as $value => $label ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $values['operation_type'], $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<span class="saletide-amount-wrap">
								<label class="screen-reader-text" for="saletide-amount"><?php esc_html_e( 'Amount', 'saletide-for-woocommerce' ); ?></label>
								<input type="text" id="saletide-amount" name="amount" class="small-text" value="<?php echo esc_attr( $values['amount'] ); ?>" inputmode="decimal">
								<span class="saletide-amount-unit">%</span>
							</span>
							<p class="description">
								<?php
								printf(
									/* translators: %s: currency symbol. */
									esc_html__( 'Percentages are entered as plain numbers (20 means 20%%). Fixed amounts are in %s.', 'saletide-for-woocommerce' ),
									esc_html( $symbol )
								);
								?>
							</p>
							<?php
							Upsell::hint(
								'new-operation',
								__( 'Need to raise prices, set exact prices or clear sale prices?', 'saletide-for-woocommerce' ),
								__( 'Those are in Saletide Pro.', 'saletide-for-woocommerce' )
							);
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="saletide-existing"><?php esc_html_e( 'Products already on sale', 'saletide-for-woocommerce' ); ?></label></th>
						<td>
							<select id="saletide-existing" name="existing_sale_policy" class="saletide-wide">
								<?php foreach ( Edition::existingSalePolicyLabels() as $value => $label ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>"
										<?php selected( $values['existing_sale_policy'], $value ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Existing sale prices are always recorded in the rollback snapshot before they are replaced.', 'saletide-for-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
			</div>
		</div>
		<?php
	}

	/**
	 * Rounding rule.
	 *
	 * @param array<string,mixed> $values Form values.
	 */
	private function renderRoundingPanel( array $values ): void {
		?>
		<div class="postbox saletide-panel">
			<h2 class="hndle"><span><?php esc_html_e( '3. Rounding', 'saletide-for-woocommerce' ); ?></span></h2>
			<div class="inside">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="saletide-rounding"><?php esc_html_e( 'Rounding rule', 'saletide-for-woocommerce' ); ?></label></th>
						<td>
							<select id="saletide-rounding" name="rounding_mode" class="saletide-wide">
								<?php foreach ( Edition::roundingModeLabels() as $value => $label ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>"
										<?php selected( $values['rounding_mode'], $value ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<?php
							Upsell::hint(
								'new-rounding',
								__( 'Endings such as .95, .90 or .49, and rounding up or down:', 'saletide-for-woocommerce' ),
								__( 'Saletide Pro.', 'saletide-for-woocommerce' )
							);
							?>
						</td>
					</tr>
					<?php if ( Upsell::enabled() ) : ?>
						<tr class="saletide-pro-preview">
							<th scope="row">
								<?php esc_html_e( 'Smart endings & direction', 'saletide-for-woocommerce' ); ?>
							</th>
							<td>
								<select disabled="disabled" aria-disabled="true">
									<option><?php esc_html_e( 'End in .99, .95, .90, .49 or custom step', 'saletide-for-woocommerce' ); ?></option>
								</select>
								<select disabled="disabled" aria-disabled="true">
									<option><?php esc_html_e( 'Nearest / Upward / Downward', 'saletide-for-woocommerce' ); ?></option>
								</select>
								<p class="description">
									<?php Upsell::proBadge(); ?>
								</p>
							</td>
						</tr>
					<?php endif; ?>
				</table>
			</div>
		</div>
		<?php
	}


	/**
	 * First-run quick-start checklist shown until the first campaign is created or dismissed.
	 */
	private function renderQuickStartCard(): void {
		$dismissUrl = wp_nonce_url(
			Menu::url(
				Menu::TAB_NEW,
				array(
					'saletide_action' => 'dismiss_quickstart',
				)
			),
			'saletide_dismiss_quickstart'
		);

		$countdownUrl = Menu::url( Menu::TAB_SETTINGS ) . '#saletide-countdown';

		?>
		<div class="saletide-quickstart" role="region" aria-label="<?php esc_attr_e( 'Quick start', 'saletide-for-woocommerce' ); ?>">
			<div class="saletide-quickstart__header">
				<h2><?php esc_html_e( 'Quick start: launch your first sale', 'saletide-for-woocommerce' ); ?></h2>
				<a class="saletide-quickstart__dismiss" href="<?php echo esc_url( $dismissUrl ); ?>">
					<?php esc_html_e( 'Dismiss', 'saletide-for-woocommerce' ); ?>
				</a>
			</div>
			<ol class="saletide-quickstart__steps">
				<li>
					<strong><?php esc_html_e( 'Pick products & set your discount', 'saletide-for-woocommerce' ); ?></strong>
					<span><?php esc_html_e( 'Choose a category or specific products below and enter a percentage or fixed discount.', 'saletide-for-woocommerce' ); ?></span>
				</li>
				<li>
					<strong><?php esc_html_e( 'Preview & run your first sale', 'saletide-for-woocommerce' ); ?></strong>
					<span><?php esc_html_e( 'Inspect every affected price before committing, with one-click rollback anytime.', 'saletide-for-woocommerce' ); ?></span>
				</li>
				<li>
					<strong><?php esc_html_e( 'Optional: enable the Sale Countdown Bar', 'saletide-for-woocommerce' ); ?></strong>
					<span>
						<?php esc_html_e( 'Show shoppers how long the sale has left.', 'saletide-for-woocommerce' ); ?>
						<a href="<?php echo esc_url( $countdownUrl ); ?>"><?php esc_html_e( 'Open countdown settings', 'saletide-for-woocommerce' ); ?></a>
					</span>
				</li>
			</ol>
		</div>
		<?php
	}

	/**
	 * Disabled preview of Pro scheduled start & end dates in the free edition.
	 */
	private function renderSchedulePreviewPanel(): void {
		?>
		<div class="postbox saletide-panel saletide-pro-preview">
			<h2 class="hndle">
				<span><?php esc_html_e( '4. Schedule', 'saletide-for-woocommerce' ); ?></span>
				<?php Upsell::proBadge(); ?>
			</h2>
			<div class="inside">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="saletide-start-preview"><?php esc_html_e( 'Sale starts', 'saletide-for-woocommerce' ); ?></label></th>
						<td>
							<input type="datetime-local" id="saletide-start-preview" disabled="disabled" aria-disabled="true">
							<p class="description"><?php esc_html_e( 'Start a sale automatically at a future date and time.', 'saletide-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="saletide-end-preview"><?php esc_html_e( 'Sale ends', 'saletide-for-woocommerce' ); ?></label></th>
						<td>
							<input type="datetime-local" id="saletide-end-preview" disabled="disabled" aria-disabled="true">
							<p class="description"><?php esc_html_e( 'End the sale automatically and restore regular prices. In the free edition, sales start right away and stay active until you roll them back.', 'saletide-for-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
			</div>
		</div>
		<?php
	}

	/**
	 * The explanatory side panel.
	 */
	private function renderSummaryPanel(): void {
		?>
		<div class="postbox saletide-panel">
			<h2 class="hndle"><span><?php esc_html_e( 'How this works', 'saletide-for-woocommerce' ); ?></span></h2>
			<div class="inside">
				<ol class="saletide-steps">
					<li><?php esc_html_e( 'You describe the change here.', 'saletide-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'Preview shows every affected product and variation with its old and new price.', 'saletide-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'You can exclude individual products or variations.', 'saletide-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'Apply saves a full snapshot, then writes the prices in the background.', 'saletide-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'History lets you roll everything back to the exact original prices.', 'saletide-for-woocommerce' ); ?></li>
				</ol>
				<p class="description">
					<?php esc_html_e( 'Existing orders are never touched. Variable products are priced per variation, not on the parent.', 'saletide-for-woocommerce' ); ?>
				</p>
			</div>
		</div>
		<?php if ( Upsell::enabled() ) : ?>
		<div class="postbox saletide-panel">
			<h2 class="hndle"><span><?php esc_html_e( 'Free and Pro', 'saletide-for-woocommerce' ); ?></span></h2>
			<div class="inside">
				<p><?php esc_html_e( 'This free version does everything above, with no limits on products or campaigns. Saletide Pro adds:', 'saletide-for-woocommerce' ); ?></p>
				<ul class="ul-disc">
					<li><?php esc_html_e( 'Sales that start and end on their own', 'saletide-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'Price increases, exact prices, clear sale prices', 'saletide-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'Own discount for single products and variations', 'saletide-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'Every rounding rule (.95, .90, .49 and more)', 'saletide-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'Filters by stock, price range, SKU and sale status', 'saletide-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'Edit a campaign after it has run; CSV export', 'saletide-for-woocommerce' ); ?></li>
				</ul>
				<p>
					<a class="button" href="<?php echo esc_url( Edition::upgradeUrl( 'new-sidebar' ) ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Compare Free and Pro', 'saletide-for-woocommerce' ); ?>
					</a>
					<a href="<?php echo esc_url( Edition::trialUrl() ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Try Pro free for 14 days', 'saletide-for-woocommerce' ); ?>
					</a>
				</p>
			</div>
		</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Category multi-select.
	 *
	 * @param int[] $selected Selected term IDs.
	 */
	private function renderCategorySelect( array $selected = array() ): void {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'number'     => 500,
				'orderby'    => 'name',
			)
		);

		if ( is_wp_error( $terms ) || array() === $terms ) {
			echo '<p class="description">' . esc_html__( 'No product categories found.', 'saletide-for-woocommerce' ) . '</p>';
			return;
		}

		echo '<select id="saletide-categories" name="filters[category_ids][]" class="wc-enhanced-select" multiple="multiple" style="width: 100%;" data-placeholder="' . esc_attr__( 'Choose categories…', 'saletide-for-woocommerce' ) . '">';

		foreach ( $terms as $term ) {
			$depth  = count( get_ancestors( $term->term_id, 'product_cat', 'taxonomy' ) );
			$prefix = str_repeat( '— ', $depth );

			printf(
				'<option value="%1$d"%2$s>%3$s</option>',
				(int) $term->term_id,
				selected( in_array( (int) $term->term_id, $selected, true ), true, false ),
				esc_html( $prefix . $term->name )
			);
		}

		echo '</select>';
	}

	/**
	 * Tag multi-select.
	 *
	 * @param int[] $selected Selected term IDs.
	 */
	private function renderTagSelect( array $selected = array() ): void {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_tag',
				'hide_empty' => false,
				'number'     => 500,
				'orderby'    => 'name',
			)
		);

		if ( is_wp_error( $terms ) || array() === $terms ) {
			echo '<p class="description">' . esc_html__( 'No product tags found.', 'saletide-for-woocommerce' ) . '</p>';
			return;
		}

		echo '<select id="saletide-tags" name="filters[tag_ids][]" class="wc-enhanced-select" multiple="multiple" style="width: 100%;" data-placeholder="' . esc_attr__( 'Choose tags…', 'saletide-for-woocommerce' ) . '">';

		foreach ( $terms as $term ) {
			printf(
				'<option value="%1$d"%2$s>%3$s</option>',
				(int) $term->term_id,
				selected( in_array( (int) $term->term_id, $selected, true ), true, false ),
				esc_html( $term->name )
			);
		}

		echo '</select>';
	}

	/**
	 * Create a draft campaign from the submitted form.
	 *
	 * Nonce and capability are already verified by Menu::handleActions.
	 */
	public function handleSubmit(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in Menu::handleActions().
		$draft      = $this->requestedDraft();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- whitelisted by key, then sanitised by sanitizeFilters() and typed by Filters.
		$rawFilters = isset( $_POST['filters'] ) ? wp_unslash( $_POST['filters'] ) : array();
		$rawFilters = is_array( $rawFilters ) ? array_intersect_key( $rawFilters, array_flip( Edition::filterKeys() ) ) : array();
		$rawFilters = $this->sanitizeFilters( $rawFilters );

		// Targeting the form does not show - variation lists, or options of an
		// edition this site no longer runs - is kept as it was, not dropped.
		if ( $draft instanceof Campaign ) {
			$rawFilters = array_merge(
				array_diff_key( $draft->config()->filters()->toArray(), array_flip( Edition::filterKeys() ) ),
				$rawFilters
			);
		}

		$filters = new Filters( $rawFilters );

		$operationType = isset( $_POST['operation_type'] ) ? sanitize_key( wp_unslash( $_POST['operation_type'] ) ) : PriceOperation::TYPE_PERCENT_DECREASE;
		$amountRaw     = isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : '';
		$amount        = Decimal::fromString( $amountRaw );

		if ( ! in_array( $operationType, Edition::operationTypes(), true ) ) {
			Notices::queue( 'error', __( 'Choose one of the listed price operations.', 'saletide-for-woocommerce' ) );
			$this->redirectBack();
		}

		$operation = new PriceOperation( $operationType, $amount );

		if ( ! $operation->isValid() ) {
			Notices::queue( 'error', __( 'Enter a valid, non-negative amount for the price change.', 'saletide-for-woocommerce' ) );
			$this->redirectBack();
		}

		$errors = $this->plugin->validator()->validateOverrideOperation( $operation );
		if ( array() !== $errors ) {
			Notices::queue( 'error', implode( ' ', $errors ) );
			$this->redirectBack();
		}

		$roundingMode = isset( $_POST['rounding_mode'] ) ? sanitize_key( wp_unslash( $_POST['rounding_mode'] ) ) : RoundingRule::MODE_NONE;
		if ( ! in_array( $roundingMode, Edition::roundingModes(), true ) ) {
			Notices::queue( 'error', __( 'Choose one of the listed rounding rules.', 'saletide-for-woocommerce' ) );
			$this->redirectBack();
		}

		$roundingConf = array( 'policy' => RoundingRule::POLICY_NEAREST );


		$rounding = RoundingRule::fromArray( $roundingMode, $roundingConf );

		if ( ! $rounding->isValid() ) {
			Notices::queue( 'error', __( 'The rounding rule is incomplete. A custom ending must be below 1.00 and a custom increment must be greater than zero.', 'saletide-for-woocommerce' ) );
			$this->redirectBack();
		}

		$startAt = null;
		$endAt   = null;


		$baseField = CampaignConfig::FIELD_REGULAR;

		$existingSalePolicy = isset( $_POST['existing_sale_policy'] ) ? sanitize_key( wp_unslash( $_POST['existing_sale_policy'] ) ) : '';
		if ( ! in_array( $existingSalePolicy, Edition::existingSalePolicies(), true ) ) {
			$existingSalePolicy = CampaignConfig::EXISTING_REPLACE_FROM_REGULAR;
		}

		$config = new CampaignConfig(
			$operation,
			$rounding,
			isset( $_POST['target_field'] ) ? sanitize_key( wp_unslash( $_POST['target_field'] ) ) : CampaignConfig::FIELD_SALE,
			$baseField,
			$existingSalePolicy,
			$filters,
			$startAt,
			$endAt,
			// Guards are frozen onto the campaign so later settings changes
			// cannot retroactively alter what this campaign considered safe -
			// and changing a draft or an applied campaign keeps the ones it had.
			$draft instanceof Campaign ? $draft->config()->guards() : Settings::guards()
		);

		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$name = '' !== $name ? $name : __( 'Untitled campaign', 'saletide-for-woocommerce' );

		if ( $draft instanceof Campaign ) {
			// A new token: an older preview of the previous settings, still
			// open in another tab, must not be able to apply these.
			$campaignId = $draft->id();
			$this->plugin->campaigns()->update(
				$campaignId,
				array(
					'name'  => $name,
					'token' => wp_generate_password( 32, false ),
				)
			);
		} else {
			$campaignId = $this->plugin->campaigns()->create(
				array(
					'name'   => $name,
					'status' => Campaign::STATUS_DRAFT,
				)
			);
		}

		if ( $campaignId <= 0 ) {
			Notices::queue( 'error', __( 'The campaign could not be created. Check that the Saletide database tables exist on the Diagnostics tab.', 'saletide-for-woocommerce' ) );
			$this->redirectBack();
		}

		$this->plugin->campaigns()->saveConfig( $campaignId, $config );

		wp_safe_redirect( Menu::url( Menu::TAB_PREVIEW, array( 'campaign' => $campaignId ) ) );
		exit;
	}

	/**
	 * Sanitise the raw filters array before it reaches the Filters value object.
	 *
	 * Filters does its own typing, but strings are cleaned here first so no raw
	 * request data reaches a query builder.
	 *
	 * @param array<string,mixed> $raw Raw POST data.
	 * @return array<string,mixed>
	 */
	private function sanitizeFilters( array $raw ): array {
		$clean = array();

		foreach ( $raw as $key => $value ) {
			$key = sanitize_key( (string) $key );

			if ( is_array( $value ) ) {
				$clean[ $key ] = array_map( 'sanitize_text_field', array_map( 'strval', $value ) );
				continue;
			}

			$clean[ $key ] = sanitize_text_field( (string) $value );
		}

		return $clean;
	}

	/**
	 * Return to the form after a validation failure.
	 */
	private function redirectBack(): void {
		$draft = $this->requestedDraft();

		wp_safe_redirect( Menu::url( Menu::TAB_NEW, $draft instanceof Campaign ? array( 'campaign' => $draft->id() ) : array() ) );
		exit;
	}
}
