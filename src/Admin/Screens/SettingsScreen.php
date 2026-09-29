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
use Saletide\Compatibility\WpmlAdapter;
use Saletide\Domain\CampaignConfig;
use Saletide\Domain\RoundingRule;
use Saletide\Edition;
use Saletide\Pricing\RoundingService;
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
		$settings = Settings::all();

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
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		Settings::update( $values );

		Notices::queue( 'success', __( 'Settings saved.', 'saletide-for-woocommerce' ) );

		wp_safe_redirect( Menu::url( Menu::TAB_SETTINGS ) );
		exit;
	}
}
