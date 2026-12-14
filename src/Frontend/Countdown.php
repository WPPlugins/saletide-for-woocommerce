<?php
/**
 * Storefront sale countdown: a notice bar and a product-page badge.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Frontend;

use Saletide\Database\Schema;
use Saletide\Domain\Campaign;
use Saletide\Support\Dates;
use WC_Product;
use WP_Block;

defined( 'ABSPATH' ) || exit;

/**
 * Shows how long a sale has left.
 *
 * Both parts are off until they are switched on in Saletide's settings, and
 * nothing is loaded on a page that has nothing to count down to. The markup
 * carries the end time as a Unix timestamp, so a cached page keeps counting
 * correctly; the script (well under 2 KB, no dependencies) only updates the
 * numbers once a second and removes the element when the time is up.
 *
 * Where the end time comes from:
 *
 *   - Bar, automatic: the soonest end date of a running Saletide campaign,
 *     otherwise the soonest end date of any product sale that has one.
 *   - Bar, fixed: a date and time entered in the settings.
 *   - Badge: the product's own sale end date (for a variable product, the
 *     soonest one among its variations that are on sale).
 *
 * It never reads or writes order data.
 */
final class Countdown {

	/**
	 * Option name. Uses the plugin's former prefix like every other Saletide
	 * option, so the uninstaller removes it with the rest.
	 */
	public const OPTION = 'salepilot_countdown';

	/**
	 * Transient holding the resolved automatic end time (0 = none).
	 */
	public const END_CACHE = 'saletide_countdown_end';

	/**
	 * Script and style handle.
	 */
	private const HANDLE = 'saletide-countdown';

	/**
	 * Runtime settings cache.
	 *
	 * @var array<string,string>|null
	 */
	private static $settings = null;

	/**
	 * Resolved bar end time; false while not resolved yet.
	 *
	 * @var int|null|false
	 */
	private $barEnd = false;

	/**
	 * @var bool
	 */
	private $barRendered = false;

	/**
	 * @var bool
	 */
	private $badgeRendered = false;

	/**
	 * Default values.
	 *
	 * @return array<string,string>
	 */
	public static function defaults(): array {
		return array(
			'bar_enabled'   => 'no',
			'bar_message'   => '',
			'bar_source'    => 'auto',
			'bar_end'       => '',
			'bar_link_url'  => '',
			'bar_link_text' => '',
			'badge_enabled' => 'no',
			'badge_message' => '',
			'bar_position'  => 'top',
			'bar_bg'        => '#1d2327',
			'bar_fg'        => '#ffffff',
		);
	}

	/**
	 * Stored settings merged over the defaults.
	 *
	 * @return array<string,string>
	 */
	public static function settings(): array {
		if ( null === self::$settings ) {
			$stored         = get_option( self::OPTION, array() );
			$merged         = wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
			self::$settings = array_map( 'strval', $merged );
		}

		return self::$settings;
	}

	/**
	 * Save settings. Kept in its own small autoloaded option because the
	 * storefront reads it on every page while the countdown is on.
	 *
	 * @param array<string,string> $values Values to store.
	 */
	public static function update( array $values ): void {
		$merged = wp_parse_args( $values, self::settings() );
		update_option( self::OPTION, $merged, true );
		self::$settings = array_map( 'strval', $merged );
		self::flushCache();
	}

	/**
	 * Forget the cached automatic end time.
	 */
	public static function flushCache(): void {
		delete_transient( self::END_CACHE );
	}

	/**
	 * Hook into the storefront, only for the parts that are switched on.
	 */
	public function register(): void {
		$settings = self::settings();
		$bar      = 'yes' === $settings['bar_enabled'];
		$badge    = 'yes' === $settings['badge_enabled'];

		if ( ! $bar && ! $badge ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );

		if ( $bar ) {
			add_action( 'wp_body_open', array( $this, 'renderBar' ), 5 );
			// Themes that never call wp_body_open() get the bar fixed to the
			// bottom of the window instead.
			add_action( 'wp_footer', array( $this, 'renderBarFallback' ), 5 );
		}

		if ( $badge ) {
			// Classic themes and the classic single-product template.
			add_action( 'woocommerce_single_product_summary', array( $this, 'renderBadgeClassic' ), 11 );
			// Block themes: right after the main product's price block.
			add_filter( 'render_block_woocommerce/product-price', array( $this, 'renderBadgeBlock' ), 10, 3 );
		}
	}

	/**
	 * Load the script and style only when something will be shown.
	 */
	public function enqueue(): void {
		$needed = null !== $this->barEnd();

		if ( ! $needed && 'yes' === self::settings()['badge_enabled'] && function_exists( 'is_product' ) && is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			$needed  = $product instanceof WC_Product && null !== self::productEnd( $product );
		}

		if ( ! $needed ) {
			return;
		}

		wp_enqueue_style( self::HANDLE, SALETIDE_URL . 'assets/countdown.css', array(), SALETIDE_VERSION );
		wp_enqueue_script(
			self::HANDLE,
			SALETIDE_URL . 'assets/countdown.js',
			array(),
			SALETIDE_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script(
			self::HANDLE,
			'window.saletideCountdown = ' . wp_json_encode( array( 'units' => self::units() ) ) . ';',
			'before'
		);
	}

	/**
	 * Render the bar at the top of the page.
	 */
	public function renderBar(): void {
		$this->printBar( false );
	}

	/**
	 * Render the bar from wp_footer when the theme has no wp_body_open().
	 */
	public function renderBarFallback(): void {
		if ( did_action( 'wp_body_open' ) ) {
			return;
		}

		$this->printBar( true );
	}

	/**
	 * Print the bar once.
	 *
	 * @param bool $fallback Rendered from the footer.
	 */
	private function printBar( bool $fallback ): void {
		if ( $this->barRendered ) {
			return;
		}

		$end = $this->barEnd();
		if ( null === $end ) {
			return;
		}

		$this->barRendered = true;
		$settings          = self::settings();

		$position = 'top';
		$style    = '';
		if ( $fallback ) {
			$position = 'bottom';
		}

		$message  = '' !== $settings['bar_message'] ? $settings['bar_message'] : __( 'Sale ends in', 'saletide-for-woocommerce' );
		$linkUrl  = $settings['bar_link_url'];
		$linkText = '' !== $settings['bar_link_text'] ? $settings['bar_link_text'] : __( 'Shop the sale', 'saletide-for-woocommerce' );

		printf(
			'<div class="saletide-cd saletide-cd--bar saletide-cd--%1$s" role="region" aria-label="%2$s" data-saletide-end="%3$s"%4$s><p class="saletide-cd__inner"><span class="saletide-cd__msg">%5$s</span> %6$s%7$s</p><button type="button" class="saletide-cd__close" aria-label="%8$s"><span aria-hidden="true">&times;</span></button></div>',
			esc_attr( $position ),
			esc_attr__( 'Sale countdown', 'saletide-for-woocommerce' ),
			esc_attr( (string) $end ),
			'' !== $style ? ' style="' . esc_attr( $style ) . '"' : '',
			esc_html( $message ),
			$this->timeHtml( $end ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in timeHtml().
			'' !== $linkUrl ? ' <a class="saletide-cd__link" href="' . esc_url( $linkUrl ) . '">' . esc_html( $linkText ) . '</a>' : '',
			esc_attr__( 'Dismiss sale countdown', 'saletide-for-woocommerce' )
		);
	}

	/**
	 * Badge under the price in classic templates.
	 */
	public function renderBadgeClassic(): void {
		global $product;

		if ( ! is_product() || ! $product instanceof WC_Product || (int) $product->get_id() !== (int) get_queried_object_id() ) {
			return;
		}

		echo $this->badgeHtml( $product ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in badgeHtml().
	}

	/**
	 * Badge after the main product's Product Price block.
	 *
	 * @param string             $content Block HTML.
	 * @param array<string,mixed> $block  Parsed block.
	 * @param WP_Block|null      $instance Block instance.
	 * @return string
	 */
	public function renderBadgeBlock( $content, $block = array(), $instance = null ) {
		if ( $this->badgeRendered || ! function_exists( 'is_product' ) || ! is_product() ) {
			return $content;
		}

		$postId = ( $instance instanceof WP_Block && isset( $instance->context['postId'] ) ) ? (int) $instance->context['postId'] : (int) get_the_ID();
		if ( $postId !== (int) get_queried_object_id() ) {
			return $content;
		}

		$product = wc_get_product( $postId );
		if ( ! $product instanceof WC_Product ) {
			return $content;
		}

		return (string) $content . $this->badgeHtml( $product );
	}

	/**
	 * The badge markup, or '' when the product's sale has no end date.
	 *
	 * @param WC_Product $product Product.
	 */
	private function badgeHtml( WC_Product $product ): string {
		if ( $this->badgeRendered ) {
			return '';
		}

		$end = self::productEnd( $product );
		if ( null === $end ) {
			return '';
		}

		$this->badgeRendered = true;
		$message             = self::settings()['badge_message'];
		$message             = '' !== $message ? $message : __( 'Sale ends in', 'saletide-for-woocommerce' );

		return sprintf(
			'<p class="saletide-cd saletide-cd--badge" data-saletide-end="%1$s"><span class="saletide-cd__msg">%2$s</span> %3$s</p>',
			esc_attr( (string) $end ),
			esc_html( $message ),
			$this->timeHtml( $end )
		);
	}

	/**
	 * The ticking time plus the end date for screen readers and no-JS.
	 *
	 * @param int $end Unix timestamp.
	 */
	private function timeHtml( int $end ): string {
		$format   = get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' );
		$absolute = wp_date( $format, $end );

		return sprintf(
			'<time class="saletide-cd__time" role="timer" datetime="%1$s" title="%2$s">%3$s</time><span class="saletide-cd__sr"> %4$s</span>',
			esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $end ) ),
			esc_attr( (string) $absolute ),
			esc_html( self::remaining( $end - time() ) ),
			/* translators: %s: date and time the sale ends. */
			esc_html( sprintf( __( '(ends %s)', 'saletide-for-woocommerce' ), (string) $absolute ) )
		);
	}

	/**
	 * Unit labels shared by PHP and the script.
	 *
	 * @return array<string,string>
	 */
	private static function units(): array {
		return array(
			/* translators: abbreviation for "days" in a countdown, e.g. 2d 04h. */
			'd' => _x( 'd', 'countdown days', 'saletide-for-woocommerce' ),
			/* translators: abbreviation for "hours" in a countdown. */
			'h' => _x( 'h', 'countdown hours', 'saletide-for-woocommerce' ),
			/* translators: abbreviation for "minutes" in a countdown. */
			'm' => _x( 'm', 'countdown minutes', 'saletide-for-woocommerce' ),
			/* translators: abbreviation for "seconds" in a countdown. */
			's' => _x( 's', 'countdown seconds', 'saletide-for-woocommerce' ),
		);
	}

	/**
	 * "2d 04h 12m 09s", the same format the script produces.
	 *
	 * @param int $seconds Seconds left.
	 */
	public static function remaining( int $seconds ): string {
		$seconds = max( 0, $seconds );
		$units   = self::units();
		$days    = intdiv( $seconds, DAY_IN_SECONDS );
		$hours   = intdiv( $seconds % DAY_IN_SECONDS, HOUR_IN_SECONDS );
		$minutes = intdiv( $seconds % HOUR_IN_SECONDS, MINUTE_IN_SECONDS );
		$secs    = $seconds % MINUTE_IN_SECONDS;

		return ( $days > 0 ? $days . $units['d'] . ' ' : '' )
			. sprintf( '%02d%s %02d%s %02d%s', $hours, $units['h'], $minutes, $units['m'], $secs, $units['s'] );
	}

	/**
	 * When the bar's sale ends, or null when there is nothing to show.
	 */
	public function barEnd(): ?int {
		if ( false !== $this->barEnd ) {
			return $this->barEnd;
		}

		$this->barEnd = null;
		$settings     = self::settings();

		if ( 'yes' !== $settings['bar_enabled'] ) {
			return null;
		}

		if ( 'fixed' === $settings['bar_source'] ) {
			$end          = Dates::utcToTimestamp( $settings['bar_end'] );
			$this->barEnd = ( null !== $end && $end > time() ) ? $end : null;
		} else {
			$this->barEnd = self::automaticEnd();
		}

		/**
		 * Filters the end time (Unix timestamp) the countdown bar counts down to.
		 *
		 * @param int|null $end End time, or null to hide the bar.
		 */
		$end          = apply_filters( 'saletide_countdown_bar_end', $this->barEnd );
		$this->barEnd = ( is_numeric( $end ) && (int) $end > time() ) ? (int) $end : null;

		return $this->barEnd;
	}

	/**
	 * Soonest running Saletide campaign end, else soonest product sale end.
	 * Cached for up to ten minutes, never past the end time itself.
	 */
	public static function automaticEnd(): ?int {
		$cached = get_transient( self::END_CACHE );
		if ( false !== $cached && is_numeric( $cached ) && ( 0 === (int) $cached || (int) $cached > time() ) ) {
			return 0 === (int) $cached ? null : (int) $cached;
		}

		$end = self::campaignEnd();
		if ( null === $end ) {
			$end = self::productSaleEnd();
		}

		$ttl = 10 * MINUTE_IN_SECONDS;
		if ( null !== $end ) {
			$ttl = max( 30, min( $ttl, $end - time() ) );
		}
		set_transient( self::END_CACHE, null === $end ? 0 : $end, $ttl );

		return $end;
	}

	/**
	 * Soonest end date of a Saletide campaign whose prices are live.
	 */
	private static function campaignEnd(): ?int {
		global $wpdb;

		$table    = Schema::campaigns();
		$now      = Dates::nowUtc();
		$statuses = array(
			Campaign::STATUS_SCHEDULED,
			Campaign::STATUS_RUNNING,
			Campaign::STATUS_COMPLETED,
			Campaign::STATUS_PARTIALLY_FAILED,
		);

		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$sql          = "SELECT MIN(end_at) FROM {$table} WHERE kind = %s AND status IN ({$placeholders}) AND end_at IS NOT NULL AND end_at > %s AND ( start_at IS NULL OR start_at <= %s )";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- cached by automaticEnd(); table name is our own.
		$value = $wpdb->get_var( $wpdb->prepare( $sql, Campaign::KIND_CAMPAIGN, ...array_merge( $statuses, array( $now, $now ) ) ) );
		// phpcs:enable

		return is_string( $value ) && '' !== $value ? Dates::utcToTimestamp( $value ) : null;
	}

	/**
	 * Soonest end date of any published product or variation that is on sale
	 * right now and has a sale end date.
	 */
	private static function productSaleEnd(): ?int {
		global $wpdb;

		$now = time();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cached by automaticEnd().
		$value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MIN( t.meta_value + 0 )
				 FROM {$wpdb->postmeta} t
				 JOIN {$wpdb->posts} p ON p.ID = t.post_id AND p.post_status = 'publish' AND p.post_type IN ( 'product', 'product_variation' )
				 JOIN {$wpdb->postmeta} s ON s.post_id = t.post_id AND s.meta_key = '_sale_price' AND s.meta_value <> ''
				 LEFT JOIN {$wpdb->postmeta} f ON f.post_id = t.post_id AND f.meta_key = '_sale_price_dates_from'
				 WHERE t.meta_key = '_sale_price_dates_to' AND t.meta_value <> '' AND t.meta_value + 0 > %d
				 AND ( f.meta_value IS NULL OR f.meta_value = '' OR f.meta_value + 0 <= %d )",
				$now,
				$now
			)
		);
		// phpcs:enable

		return is_numeric( $value ) && (int) $value > $now ? (int) $value : null;
	}

	/**
	 * When a product's current sale ends, or null when it has no end date or
	 * is not on sale.
	 *
	 * @param WC_Product $product Product.
	 */
	public static function productEnd( WC_Product $product ): ?int {
		$now = time();
		$end = null;

		if ( $product->is_type( 'variable' ) ) {
			$children = array_map( 'intval', $product->get_children() );
			if ( array() !== $children ) {
				update_meta_cache( 'post', $children );
			}
			foreach ( $children as $childId ) {
				$sale = (string) get_post_meta( $childId, '_sale_price', true );
				$to   = (int) get_post_meta( $childId, '_sale_price_dates_to', true );
				$from = (int) get_post_meta( $childId, '_sale_price_dates_from', true );
				if ( '' === $sale || $to <= $now || ( $from > 0 && $from > $now ) ) {
					continue;
				}
				$end = null === $end ? $to : min( $end, $to );
			}
		} elseif ( $product->is_on_sale( 'edit' ) ) {
			$to = $product->get_date_on_sale_to( 'edit' );
			if ( $to && $to->getTimestamp() > $now ) {
				$end = $to->getTimestamp();
			}
		}

		/**
		 * Filters the end time (Unix timestamp) shown in a product's countdown badge.
		 *
		 * @param int|null   $end     End time, or null to hide the badge.
		 * @param WC_Product $product Product.
		 */
		$end = apply_filters( 'saletide_countdown_product_end', $end, $product );

		return ( is_numeric( $end ) && (int) $end > $now ) ? (int) $end : null;
	}
}
