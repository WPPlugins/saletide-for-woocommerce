<?php
/**
 * Free-to-Pro pointers.
 *
 * Deliberately quiet: plain text with one link, shown only on Saletide's own
 * screens, only in the free edition, only where the missing feature is the
 * thing the person is looking at. Nothing is shown on the Dashboard or on
 * other plugins' pages, nothing is dismissible-nag, and nothing is sent
 * anywhere unless the link is clicked.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Admin;

use Saletide\Edition;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the small Pro / review hints used across the admin screens.
 */
final class Upsell {

	/**
	 * Is the free edition running? Pro never shows a pointer to itself.
	 */
	public static function enabled(): bool {
		return ! Edition::isPro();
	}

	/**
	 * One-line hint with a link, e.g. under a form field.
	 *
	 * @param string $placement Short key used for the link's utm_content.
	 * @param string $before    Text before the link (already translated).
	 * @param string $linkText  Link label (already translated).
	 * @param string $after     Text after the link (already translated).
	 */
	public static function hint( string $placement, string $before, string $linkText, string $after = '' ): void {
		if ( ! self::enabled() ) {
			return;
		}

		printf(
			'<p class="description saletide-pro-hint">%1$s <a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a>%4$s</p>',
			esc_html( $before ),
			esc_url( Edition::upgradeUrl( $placement ) ),
			esc_html( $linkText ),
			'' !== $after ? ' ' . esc_html( $after ) : ''
		);
	}

	/**
	 * Subtle inline Pro badge + 14-day no-card free trial link for preview controls.
	 */
	public static function proBadge(): void {
		if ( ! self::enabled() ) {
			return;
		}

		printf(
			'<span class="saletide-pro-inline"><span class="saletide-pro-badge">%1$s</span> &mdash; <a class="saletide-pro-trial-link" href="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a></span>',
			esc_html__( 'Pro', 'saletide-for-woocommerce' ),
			esc_url( Edition::trialUrl() ),
			esc_html__( 'Start 14-day free trial (no card)', 'saletide-for-woocommerce' )
		);
	}

	/**
	 * Tasteful, dismissible WordPress.org review prompt shown inside Saletide's
	 * own screens after at least one campaign or rollback has completed.
	 *
	 * @param string $tab Current Saletide tab slug for redirect after dismiss.
	 */
	public static function reviewPrompt( string $tab ): void {
		$dismissUrl = wp_nonce_url(
			Menu::url(
				$tab,
				array(
					'saletide_action' => 'dismiss_review',
				)
			),
			'saletide_dismiss_review'
		);

		?>
		<div class="saletide-review-prompt" role="region" aria-label="<?php esc_attr_e( 'Leave a review', 'saletide-for-woocommerce' ); ?>">
			<p class="saletide-review-prompt__text">
				<?php esc_html_e( 'Saved time with Saletide? An honest review on WordPress.org helps other WooCommerce store owners find it.', 'saletide-for-woocommerce' ); ?>
			</p>
			<div class="saletide-review-prompt__actions">
				<a class="button button-secondary button-small" href="<?php echo esc_url( Edition::REVIEW_URL ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Leave a review', 'saletide-for-woocommerce' ); ?>
				</a>
				<a class="saletide-review-prompt__dismiss" href="<?php echo esc_url( $dismissUrl ); ?>">
					<?php esc_html_e( 'Dismiss', 'saletide-for-woocommerce' ); ?>
				</a>
			</div>
		</div>
		<?php
	}

	/**
	 * Note shown on a finished campaign: what was done, what Pro adds, and a
	 * single polite ask for a review. Shown only once the work has succeeded.
	 */
	public static function afterCampaign(): void {
		if ( ! self::enabled() ) {
			return;
		}

		?>
		<div class="notice notice-info inline saletide-pro-note">
			<p>
				<?php
				echo wp_kses(
					sprintf(
						/* translators: 1: link to Saletide Pro, 2: link to the free trial. */
						__( 'Next time, %1$s can start and end a sale on its own, round to .95 or .49, and edit a campaign after it has run. You can also %2$s.', 'saletide-for-woocommerce' ),
						'<a href="' . esc_url( Edition::upgradeUrl( 'campaign-finished' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Saletide Pro', 'saletide-for-woocommerce' ) . '</a>',
						'<a href="' . esc_url( Edition::trialUrl() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'try Pro free for 14 days', 'saletide-for-woocommerce' ) . '</a>'
					),
					array(
						'a' => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				);
				?>
			</p>
			<p>
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: link to the WordPress.org review form. */
						__( 'Did Saletide save you time? A short %s on WordPress.org helps other store owners find it.', 'saletide-for-woocommerce' ),
						'<a href="' . esc_url( Edition::REVIEW_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'review', 'saletide-for-woocommerce' ) . '</a>'
					),
					array(
						'a' => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				);
				?>
			</p>
		</div>
		<?php
	}
}
