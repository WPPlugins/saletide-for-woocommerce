<?php
/**
 * Admin menu and request routing.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide\Admin;

use Saletide\Admin\Screens\CampaignDetailScreen;
use Saletide\Admin\Screens\CampaignsScreen;
use Saletide\Admin\Screens\DiagnosticsScreen;
use Saletide\Admin\Screens\HistoryScreen;
use Saletide\Admin\Screens\NewCampaignScreen;
use Saletide\Admin\Screens\PreviewScreen;
use Saletide\Admin\Screens\SettingsScreen;
use Saletide\Plugin;
use Saletide\Support\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Registers WooCommerce > Saletide and routes tab requests.
 *
 * One submenu page with tabs, matching how WooCommerce itself organises
 * Settings and Status. A store manager should not have to learn a new
 * navigation idiom to run a sale.
 */
final class Menu {

	public const SLUG = 'saletide';

	public const TAB_NEW         = 'new';
	public const TAB_PREVIEW     = 'preview';
	public const TAB_CAMPAIGNS   = 'campaigns';
	public const TAB_HISTORY     = 'history';
	public const TAB_SETTINGS    = 'settings';
	public const TAB_DIAGNOSTICS = 'diagnostics';

	/**
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * @param Plugin $plugin Container.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Hook into the admin.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'addMenu' ) );
		add_action( 'admin_init', array( $this, 'handleActions' ) );
		add_filter( 'plugin_action_links_' . SALETIDE_BASENAME, array( $this, 'actionLinks' ) );
		add_filter( 'plugin_row_meta', array( $this, 'rowMeta' ), 10, 2 );
	}

	/**
	 * Add the submenu page.
	 */
	public function addMenu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Saletide', 'saletide-for-woocommerce' ),
			__( 'Saletide', 'saletide-for-woocommerce' ),
			Capabilities::manage(),
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Add a settings shortcut on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function actionLinks( array $links ): array {
		$custom = array(
			'<a href="' . esc_url( self::url( self::TAB_NEW ) ) . '">' . esc_html__( 'Price campaigns', 'saletide-for-woocommerce' ) . '</a>',
			'<a href="' . esc_url( self::url( self::TAB_SETTINGS ) ) . '">' . esc_html__( 'Settings', 'saletide-for-woocommerce' ) . '</a>',
		);

		if ( Upsell::enabled() ) {
			$custom[] = '<a href="' . esc_url( \Saletide\Edition::trialUrl() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Pro Trial', 'saletide-for-woocommerce' ) . '</a>';
		}

		return array_merge( $custom, $links );
	}

	/**
	 * Add a single, plain "Pro" link to this plugin's row on the Plugins screen.
	 *
	 * @param array<int|string,string> $meta Row meta links.
	 * @param string                   $file Plugin basename.
	 * @return array<int|string,string>
	 */
	public function rowMeta( array $meta, string $file ): array {
		if ( SALETIDE_BASENAME !== $file || ! Upsell::enabled() ) {
			return $meta;
		}

		$meta[] = '<a href="' . esc_url( \Saletide\Edition::upgradeUrl( 'plugins-row' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Saletide Pro', 'saletide-for-woocommerce' ) . '</a>';

		return $meta;
	}

	/**
	 * The tab currently being viewed.
	 */
	public function currentTab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : self::TAB_NEW;

		return in_array( $tab, array_keys( self::tabs() ), true ) ? $tab : self::TAB_NEW;
	}

	/**
	 * Tab definitions.
	 *
	 * @return array<string,string>
	 */
	public static function tabs(): array {
		return array(
			self::TAB_NEW         => __( 'New Price Update', 'saletide-for-woocommerce' ),
			self::TAB_PREVIEW     => __( 'Preview', 'saletide-for-woocommerce' ),
			self::TAB_CAMPAIGNS   => __( 'Campaigns', 'saletide-for-woocommerce' ),
			self::TAB_HISTORY     => __( 'History & Rollback', 'saletide-for-woocommerce' ),
			self::TAB_SETTINGS    => __( 'Settings', 'saletide-for-woocommerce' ),
			self::TAB_DIAGNOSTICS => __( 'Diagnostics', 'saletide-for-woocommerce' ),
		);
	}

	/**
	 * Build a URL for a tab.
	 *
	 * @param string              $tab  Tab slug.
	 * @param array<string,mixed> $args Extra query args.
	 */
	public static function url( string $tab = self::TAB_NEW, array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page' => self::SLUG,
					'tab'  => $tab,
				),
				$args
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Render the page.
	 */
	public function render(): void {
		Capabilities::requireManage();

		$tab = $this->currentTab();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$campaignId = isset( $_GET['campaign'] ) ? absint( wp_unslash( $_GET['campaign'] ) ) : 0;

		echo '<div class="wrap saletide-wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Saletide', 'saletide-for-woocommerce' ) . '</h1>';
		echo '<hr class="wp-header-end">';

		$this->renderTabs( $tab );
		Notices::render();

		if ( '1' !== (string) get_user_meta( get_current_user_id(), 'saletide_review_dismissed', true ) && $this->plugin->campaigns()->hasCompletedWork() ) {
			Upsell::reviewPrompt( $tab );
		}

		// A campaign id turns Campaigns and History into their detail view.
		if ( $campaignId > 0 && in_array( $tab, array( self::TAB_CAMPAIGNS, self::TAB_HISTORY ), true ) ) {
			( new CampaignDetailScreen( $this->plugin ) )->render( $campaignId, $tab );
			echo '</div>';
			return;
		}

		switch ( $tab ) {
			case self::TAB_PREVIEW:
				( new PreviewScreen( $this->plugin ) )->render();
				break;
			case self::TAB_CAMPAIGNS:
				( new CampaignsScreen( $this->plugin ) )->render();
				break;
			case self::TAB_HISTORY:
				( new HistoryScreen( $this->plugin ) )->render();
				break;
			case self::TAB_SETTINGS:
				( new SettingsScreen( $this->plugin ) )->render();
				break;
			case self::TAB_DIAGNOSTICS:
				( new DiagnosticsScreen( $this->plugin ) )->render();
				break;
			case self::TAB_NEW:
			default:
				( new NewCampaignScreen( $this->plugin ) )->render();
				break;
		}

		echo '</div>';
	}

	/**
	 * Render the nav tabs.
	 *
	 * @param string $current Active tab.
	 */
	private function renderTabs( string $current ): void {
		echo '<nav class="nav-tab-wrapper woo-nav-tab-wrapper">';

		foreach ( self::tabs() as $slug => $label ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
				esc_url( self::url( $slug ) ),
				$slug === $current ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}

		echo '</nav>';
	}

	/**
	 * Handle form posts and non-AJAX actions.
	 */
	public function handleActions(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the action handlers below each verify their own nonce.
		$page = isset( $_REQUEST['page'] ) ? sanitize_key( wp_unslash( $_REQUEST['page'] ) ) : '';

		if ( self::SLUG !== $page ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified per action.
		$action = isset( $_REQUEST['saletide_action'] ) ? sanitize_key( wp_unslash( $_REQUEST['saletide_action'] ) ) : '';

		if ( '' === $action ) {
			return;
		}

		if ( ! Capabilities::currentUserCanManage() ) {
			wp_die(
				esc_html__( 'You do not have permission to manage price campaigns.', 'saletide-for-woocommerce' ),
				esc_html__( 'Permission denied', 'saletide-for-woocommerce' ),
				array( 'response' => 403 )
			);
		}

		switch ( $action ) {
			case 'create_campaign':
				check_admin_referer( 'saletide_create_campaign' );
				( new NewCampaignScreen( $this->plugin ) )->handleSubmit();
				break;

			case 'save_settings':
				check_admin_referer( 'saletide_save_settings' );
				( new SettingsScreen( $this->plugin ) )->handleSubmit();
				break;

			case 'delete_campaign':
				check_admin_referer( 'saletide_delete_campaign' );
				$this->handleDelete();
				break;

			case 'dismiss_quickstart':
				check_admin_referer( 'saletide_dismiss_quickstart' );
				update_user_meta( get_current_user_id(), 'saletide_quickstart_dismissed', '1' );
				$this->redirect( self::TAB_NEW );
				break;

			case 'dismiss_review':
				check_admin_referer( 'saletide_dismiss_review' );
				update_user_meta( get_current_user_id(), 'saletide_review_dismissed', '1' );
				$this->redirect( $this->currentTab() );
				break;

		}
	}

	/**
	 * Delete a draft or archived campaign.
	 */
	private function handleDelete(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by check_admin_referer() in handleActions().
		$id       = isset( $_REQUEST['campaign'] ) ? absint( wp_unslash( $_REQUEST['campaign'] ) ) : 0;
		$campaign = $this->plugin->campaigns()->find( $id );

		if ( ! $campaign ) {
			Notices::queue( 'error', __( 'Campaign not found.', 'saletide-for-woocommerce' ) );
			$this->redirect( self::TAB_HISTORY );
		}

		// Never delete a campaign that is mid-flight: its snapshot is the only
		// record of what has already been written.
		if ( $campaign->isActive() ) {
			Notices::queue( 'error', __( 'This campaign is still running and cannot be deleted.', 'saletide-for-woocommerce' ) );
			$this->redirect( self::TAB_HISTORY );
		}

		$this->plugin->campaigns()->delete( $id );

		Notices::queue( 'success', __( 'Campaign deleted, along with its rollback snapshot.', 'saletide-for-woocommerce' ) );
		$this->redirect( self::TAB_HISTORY );
	}


	/**
	 * Redirect back to a tab and stop.
	 *
	 * @param string              $tab  Tab slug.
	 * @param array<string,mixed> $args Extra query args.
	 */
	private function redirect( string $tab, array $args = array() ): void {
		wp_safe_redirect( self::url( $tab, $args ) );
		exit;
	}
}
