<?php
/**
 * Shared screen behaviour.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Admin\Screens;

use Saletide\Plugin;
use Saletide\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * Base class for admin screens.
 *
 * Holds the container reference and a handful of rendering helpers so the
 * screens themselves stay mostly markup.
 */
abstract class AbstractScreen {

	/**
	 * @var Plugin
	 */
	protected $plugin;

	/**
	 * @param Plugin $plugin Container.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Render an empty-state panel in WooCommerce's own style.
	 *
	 * @param string $message Message.
	 * @param string $ctaUrl  Optional call-to-action URL.
	 * @param string $ctaText Optional call-to-action label.
	 */
	protected function blankState( string $message, string $ctaUrl = '', string $ctaText = '' ): void {
		echo '<div class="saletide-blank-state">';
		echo '<p>' . esc_html( $message ) . '</p>';

		if ( '' !== $ctaUrl && '' !== $ctaText ) {
			printf(
				'<a class="button button-primary" href="%1$s">%2$s</a>',
				esc_url( $ctaUrl ),
				esc_html( $ctaText )
			);
		}

		echo '</div>';
	}

	/**
	 * Format a price for display, with the store's currency.
	 *
	 * @param string|null $value Raw decimal string.
	 * @param string      $empty Text when there is no value.
	 */
	protected function price( ?string $value, string $empty = '—' ): string {
		if ( null === $value || '' === $value ) {
			return $empty;
		}

		$decimal = Decimal::fromString( $value );

		if ( ! $decimal instanceof Decimal ) {
			return $empty;
		}

		return wp_strip_all_tags( wc_price( $decimal->toFloat() ) );
	}

	/**
	 * Render a status pill.
	 *
	 * @param string $status Machine status.
	 * @param string $label  Display label.
	 */
	protected function statusPill( string $status, string $label ): void {
		printf(
			'<span class="saletide-pill saletide-pill--%1$s">%2$s</span>',
			esc_attr( sanitize_html_class( $status ) ),
			esc_html( $label )
		);
	}

	/**
	 * Render pagination links.
	 *
	 * @param int                 $page  Current page.
	 * @param int                 $pages Total pages.
	 * @param array<string,mixed> $args  Base query args.
	 */
	protected function pagination( int $page, int $pages, array $args ): void {
		if ( $pages < 2 ) {
			return;
		}

		$links = paginate_links(
			array(
				'base'      => add_query_arg( array_merge( $args, array( 'paged' => '%#%' ) ), admin_url( 'admin.php' ) ),
				'format'    => '',
				'current'   => $page,
				'total'     => $pages,
				'prev_text' => '&laquo;',
				'next_text' => '&raquo;',
				'type'      => 'array',
			)
		);

		if ( ! is_array( $links ) ) {
			return;
		}

		echo '<div class="tablenav"><div class="tablenav-pages">';
		echo '<span class="pagination-links">';
		foreach ( $links as $link ) {
			// paginate_links returns pre-escaped anchor markup.
			echo wp_kses_post( $link );
		}
		echo '</span></div></div>';
	}
}
