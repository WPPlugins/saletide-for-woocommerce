<?php
/**
 * Settings screen.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Admin\Screens;

use Saletide\Admin\Menu;
use Saletide\Admin\Notices;
use Saletide\Admin\Upsell;
use Saletide\Compatibility\WpmlAdapter;
use Saletide\Domain\CampaignConfig;
use Saletide\Domain\RoundingRule;
use Saletide\Edition;
use Saletide\Frontend\Countdown;
use Saletide\Pricing\RoundingService;
use Saletide\Support\Dates;
use Saletide\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin defaults, safety limits and retention.
 *
 * Safety limits are the important part of this screen. They are frozen onto each
 * campaign when it is created, so relaxing a limit later never retroactively
 * legitimises a campaign that was built under a stricter one.
 */
final class SettingsScreen extends AbstractScreen {

	/**
	 * Render the form.
	 */
	public function render(): void {
		$settings  = Settings::all();
		$countdown = Countdown::settings();

		?>
		<form method="post" action="<?php echo esc_url( Menu::url( Menu::TAB_SETTINGS ) ); ?>">
			<?php wp_nonce_field( 'saletide_save_settings' ); ?>
			<input type="hidden" name="saletide_action" value="save_settings">

			<h2><?php esc_html_e( 'Campaign defaults', 'saletide-for-woocommerce' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Pre-selected values on the New Price Update form. Every campaign can still choose differently.', 'saletide-for-woocommerce' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="default_target_field"><?php esc_html_e( 'Default price to change', 'saletide-for-woocommerce' ); ?></label></th>
					<td>
						<select id="default_target_field" name="default_target_field">
							<?php foreach ( CampaignConfig::fieldLabels() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $settings['default_target_field'], $value ); ?>>
									<?php echo esc_html( $label ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="default_existing_sale_policy"><?php esc_html_e( 'Default policy for products already on sale', 'saletide-for-woocommerce' ); ?></label></th>
					<td>
						<select id="default_existing_sale_policy" name="default_existing_sale_policy" class="saletide-wide">
							<?php foreach ( Edition::existingSalePolicyLabels() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $settings['default_existing_sale_policy'], $value ); ?>>
									<?php echo esc_html( $label ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="default_rounding_mode"><?php esc_html_e( 'Default rounding', 'saletide-for-woocommerce' ); ?></label></th>
					<td>
						<select id="default_rounding_mode" name="default_rounding_mode" class="saletide-wide">
							<?php foreach ( Edition::roundingModeLabels() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $settings['default_rounding_mode'], $value ); ?>>
									<?php echo esc_html( $label ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
			</table>



			<h2 id="saletide-countdown"><?php esc_html_e( 'Sale countdown', 'saletide-for-woocommerce' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Show shoppers how long the sale has left. Nothing appears on the storefront until you switch it on, and nothing is loaded on pages without a running sale.', 'saletide-for-woocommerce' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Countdown bar', 'saletide-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="countdown_bar_enabled" value="yes"
								<?php checked( $countdown['bar_enabled'], 'yes' ); ?>>
							<?php esc_html_e( 'Show a countdown bar at the top of every page while a sale is running', 'saletide-for-woocommerce' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Count down to', 'saletide-for-woocommerce' ); ?></th>
					<td>
						<fieldset>
							<legend class="screen-reader-text"><?php esc_html_e( 'Count down to', 'saletide-for-woocommerce' ); ?></legend>
							<label>
								<input type="radio" name="countdown_bar_source" value="auto" <?php checked( $countdown['bar_source'], 'auto' ); ?>>
								<?php esc_html_e( 'Automatic: the end of the running Saletide campaign, or else the soonest product sale end date', 'saletide-for-woocommerce' ); ?>
							</label><br>
							<label>
								<input type="radio" name="countdown_bar_source" value="fixed" <?php checked( $countdown['bar_source'], 'fixed' ); ?>>
								<?php esc_html_e( 'A fixed date and time:', 'saletide-for-woocommerce' ); ?>
							</label>
							<input type="datetime-local" id="countdown_bar_end" name="countdown_bar_end"
								aria-label="<?php esc_attr_e( 'Countdown end date and time', 'saletide-for-woocommerce' ); ?>"
								value="<?php echo esc_attr( Dates::toLocalInput( '' !== $countdown['bar_end'] ? $countdown['bar_end'] : null ) ); ?>">
							<span class="description"><?php echo esc_html( Dates::timezoneLabel() ); ?></span>
						</fieldset>
						<p class="description"><?php esc_html_e( 'The bar hides itself when the time is up. With the automatic option it only shows while a sale with an end date is running.', 'saletide-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="countdown_bar_message"><?php esc_html_e( 'Bar text', 'saletide-for-woocommerce' ); ?></label></th>
					<td>
						<input type="text" id="countdown_bar_message" name="countdown_bar_message" class="regular-text" maxlength="120"
							placeholder="<?php esc_attr_e( 'Sale ends in', 'saletide-for-woocommerce' ); ?>"
							value="<?php echo esc_attr( $countdown['bar_message'] ); ?>">
						<p class="description"><?php esc_html_e( 'Shown before the time left, e.g. "Black Friday: 30% off everything, ends in".', 'saletide-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="countdown_bar_link_url"><?php esc_html_e( 'Bar link (optional)', 'saletide-for-woocommerce' ); ?></label></th>
					<td>
						<input type="url" id="countdown_bar_link_url" name="countdown_bar_link_url" class="regular-text"
							placeholder="https://"
							value="<?php echo esc_attr( $countdown['bar_link_url'] ); ?>">
						<input type="text" id="countdown_bar_link_text" name="countdown_bar_link_text" maxlength="40"
							aria-label="<?php esc_attr_e( 'Link text', 'saletide-for-woocommerce' ); ?>"
							placeholder="<?php esc_attr_e( 'Shop the sale', 'saletide-for-woocommerce' ); ?>"
							value="<?php echo esc_attr( $countdown['bar_link_text'] ); ?>">
					</td>
				</tr>
				<?php if ( Upsell::enabled() ) : ?>
					<tr class="saletide-pro-preview">
						<th scope="row"><?php esc_html_e( 'Bar style', 'saletide-for-woocommerce' ); ?></th>
						<td>
							<label>
								<?php esc_html_e( 'Background', 'saletide-for-woocommerce' ); ?>
								<input type="color" value="#1d2327" disabled="disabled" aria-disabled="true">
							</label>
							&nbsp;
							<label>
								<?php esc_html_e( 'Text', 'saletide-for-woocommerce' ); ?>
								<input type="color" value="#ffffff" disabled="disabled" aria-disabled="true">
							</label>
							&nbsp;
							<label>
								<?php esc_html_e( 'Position', 'saletide-for-woocommerce' ); ?>
								<select disabled="disabled" aria-disabled="true">
									<option><?php esc_html_e( 'Top of the page / Fixed to bottom', 'saletide-for-woocommerce' ); ?></option>
								</select>
							</label>
							<p class="description">
								<?php Upsell::proBadge(); ?>
							</p>
						</td>
					</tr>
				<?php endif; ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Product page badge', 'saletide-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="countdown_badge_enabled" value="yes"
								<?php checked( $countdown['badge_enabled'], 'yes' ); ?>>
							<?php esc_html_e( 'Show the time left under the price when a product\'s sale has an end date', 'saletide-for-woocommerce' ); ?>
						</label>
						<p>
							<label for="countdown_badge_message" class="screen-reader-text"><?php esc_html_e( 'Badge text', 'saletide-for-woocommerce' ); ?></label>
							<input type="text" id="countdown_badge_message" name="countdown_badge_message" class="regular-text" maxlength="80"
								placeholder="<?php esc_attr_e( 'Sale ends in', 'saletide-for-woocommerce' ); ?>"
								value="<?php echo esc_attr( $countdown['badge_message'] ); ?>">
						</p>
						<p class="description"><?php esc_html_e( 'Works with classic and block themes. Sale end dates come from Saletide Pro scheduling or from the sale schedule on the product itself.', 'saletide-for-woocommerce' ); ?></p>
						<?php
						Upsell::hint(
							'countdown',
							__( 'Want the sale to end on its own and the bar in your brand colours?', 'saletide-for-woocommerce' ),
							__( 'Scheduling and countdown styling are in Saletide Pro.', 'saletide-for-woocommerce' )
						);
						?>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Execution', 'saletide-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="batch_size"><?php esc_html_e( 'Items per background batch', 'saletide-for-woocommerce' ); ?></label></th>
					<td>
						<input type="number" id="batch_size" name="batch_size" class="small-text" min="10" max="200"
							value="<?php echo esc_attr( (string) $settings['batch_size'] ); ?>">
						<p class="description"><?php esc_html_e( 'Between 10 and 200. Lower this on slow hosting; raise it to finish large campaigns sooner.', 'saletide-for-woocommerce' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Multilingual', 'saletide-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="wpml_mode"><?php esc_html_e( 'WPML price handling', 'saletide-for-woocommerce' ); ?></label></th>
					<td>
						<select id="wpml_mode" name="wpml_mode" class="saletide-wide">
							<option value="<?php echo esc_attr( WpmlAdapter::MODE_ORIGINAL_ONLY ); ?>" <?php selected( $settings['wpml_mode'], WpmlAdapter::MODE_ORIGINAL_ONLY ); ?>>
								<?php esc_html_e( 'Original-language products only, let WCML synchronise (recommended)', 'saletide-for-woocommerce' ); ?>
							</option>
							<option value="<?php echo esc_attr( WpmlAdapter::MODE_DIAGNOSTIC ); ?>" <?php selected( $settings['wpml_mode'], WpmlAdapter::MODE_DIAGNOSTIC ); ?>>
								<?php esc_html_e( 'Also show translated products in the preview (diagnostic only, still not priced separately)', 'saletide-for-woocommerce' ); ?>
							</option>
						</select>
						<p class="description">
							<?php echo esc_html( $this->plugin->wcml()->syncDescription() ); ?>
						</p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'History retention', 'saletide-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'On uninstall', 'saletide-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="delete_data_on_uninstall" value="yes"
								<?php checked( $settings['delete_data_on_uninstall'], 'yes' ); ?>>
							<?php esc_html_e( 'Delete all Saletide data when the plugin is uninstalled', 'saletide-for-woocommerce' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Off by default. Leaving it off means deactivating or deleting the plugin keeps your audit history and the ability to reinstall and roll back.', 'saletide-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Logging', 'saletide-for-woocommerce' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="logging_enabled" value="yes"
								<?php checked( $settings['logging_enabled'], 'yes' ); ?>>
							<?php esc_html_e( 'Write campaign events to the WooCommerce log', 'saletide-for-woocommerce' ); ?>
						</label>
						<p class="description">
							<?php
							printf(
								/* translators: %s: log source name. */
								esc_html__( 'Found under WooCommerce → Status → Logs, source "%s". Errors are always logged. No customer data is ever written.', 'saletide-for-woocommerce' ),
								'saletide'
							);
							?>
						</p>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Save settings', 'saletide-for-woocommerce' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Persist submitted settings.
	 *
	 * Nonce and capability already verified by Menu::handleActions.
	 */
	public function handleSubmit(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in Menu::handleActions().
		$text = static function ( string $key, string $fallback = '' ): string {
			return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : $fallback;
		};

		$key = static function ( string $name, array $allowed, string $fallback ): string {
			$value = isset( $_POST[ $name ] ) ? sanitize_key( wp_unslash( $_POST[ $name ] ) ) : '';
			return in_array( $value, $allowed, true ) ? $value : $fallback;
		};

		$values = array(
			'default_target_field'         => $key( 'default_target_field', array( CampaignConfig::FIELD_SALE, CampaignConfig::FIELD_REGULAR ), CampaignConfig::FIELD_SALE ),
			'default_existing_sale_policy' => $key( 'default_existing_sale_policy', Edition::existingSalePolicies(), CampaignConfig::EXISTING_REPLACE_FROM_REGULAR ),
			'default_rounding_mode'        => $key( 'default_rounding_mode', Edition::roundingModes(), RoundingRule::MODE_NONE ),
			'default_rounding_policy'      => $key( 'default_rounding_policy', Edition::roundingPolicies(), RoundingRule::POLICY_NEAREST ),

			'batch_size'                   => isset( $_POST['batch_size'] ) ? absint( wp_unslash( $_POST['batch_size'] ) ) : 50,

			'wpml_mode'                    => $key( 'wpml_mode', array( WpmlAdapter::MODE_ORIGINAL_ONLY, WpmlAdapter::MODE_DIAGNOSTIC ), WpmlAdapter::MODE_ORIGINAL_ONLY ),

			'delete_data_on_uninstall'     => isset( $_POST['delete_data_on_uninstall'] ) ? 'yes' : 'no',
			'logging_enabled'              => isset( $_POST['logging_enabled'] ) ? 'yes' : 'no',
		);

		// Settings::update() merges over what is stored, so a key left out
		// here keeps its current value.

		$source    = $key( 'countdown_bar_source', array( 'auto', 'fixed' ), 'auto' );
		$countdown = array(
			'bar_enabled'   => isset( $_POST['countdown_bar_enabled'] ) ? 'yes' : 'no',
			'bar_source'    => $source,
			'bar_end'       => (string) Dates::localToUtc( $text( 'countdown_bar_end' ) ),
			'bar_message'   => mb_substr( $text( 'countdown_bar_message' ), 0, 120 ),
			'bar_link_url'  => isset( $_POST['countdown_bar_link_url'] ) ? esc_url_raw( wp_unslash( $_POST['countdown_bar_link_url'] ), array( 'http', 'https' ) ) : '',
			'bar_link_text' => mb_substr( $text( 'countdown_bar_link_text' ), 0, 40 ),
			'badge_enabled' => isset( $_POST['countdown_badge_enabled'] ) ? 'yes' : 'no',
			'badge_message' => mb_substr( $text( 'countdown_badge_message' ), 0, 80 ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		Settings::update( $values );
		Countdown::update( $countdown );

		if ( 'yes' === $countdown['bar_enabled'] && 'fixed' === $source && ! Dates::isFuture( '' !== $countdown['bar_end'] ? $countdown['bar_end'] : null ) ) {
			Notices::queue( 'warning', __( 'The countdown bar is on, but its fixed end time is empty or in the past, so it is not shown.', 'saletide-for-woocommerce' ) );
		}

		Notices::queue( 'success', __( 'Settings saved.', 'saletide-for-woocommerce' ) );

		wp_safe_redirect( Menu::url( Menu::TAB_SETTINGS ) );
		exit;
	}
}
