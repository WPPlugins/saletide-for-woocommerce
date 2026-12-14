<?php
/**
 * Plugin bootstrap and service container.
 *
 * @package Saletide
 */

declare( strict_types=1 );

namespace Saletide;

use Saletide\Admin\Assets;
use Saletide\Admin\Menu;
use Saletide\Admin\Notices;
use Saletide\Campaigns\ApplyService;
use Saletide\Campaigns\CampaignRepository;
use Saletide\Campaigns\ItemRepository;
use Saletide\Campaigns\OverrideRepository;
use Saletide\Campaigns\PreviewService;
use Saletide\Campaigns\RollbackService;
use Saletide\Compatibility\MulticurrencyAdapter;
use Saletide\Compatibility\WcmlAdapter;
use Saletide\Compatibility\WpmlAdapter;
use Saletide\Database\Installer;
use Saletide\Frontend\Countdown;
use Saletide\Http\AjaxController;
use Saletide\Pricing\Calculator;
use Saletide\Pricing\Resolver;
use Saletide\Pricing\RoundingService;
use Saletide\Pricing\Validator;
use Saletide\Products\PriceWriter;
use Saletide\Products\ProductQuery;
use Saletide\Products\SaleExpiryService;
use Saletide\Products\VariableProductSync;
use Saletide\Queue\BatchProcessor;
use Saletide\Queue\Scheduler;
use Saletide\Support\Logger;
use Saletide\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin together.
 *
 * A hand-rolled lazy container rather than a DI framework: the object graph is
 * small, fixed and known at write time, and a WordPress plugin that drags in a
 * container library is a plugin that will eventually conflict with another
 * plugin's copy of it.
 *
 * The plugin registers admin screens, admin-ajax endpoints and Action Scheduler
 * callbacks. The only storefront code is the optional sale countdown
 * ({@see Countdown}), which hooks in only when it is switched on in Settings
 * and loads its small script only on pages that have something to count down.
 */
final class Plugin {

	/**
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Instantiated services.
	 *
	 * @var array<string,object>
	 */
	private $services = array();

	/**
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Singleton accessor.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Private: use instance().
	 */
	private function __construct() {}

	/**
	 * Register hooks.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;


		if ( ! Installer::woocommerceAvailable() ) {
			add_action( 'admin_notices', array( Notices::class, 'missingWooCommerce' ) );
			return;
		}

		// Schema upgrades run on every request, not only in the admin: a queued
		// batch fired from WP-Cron right after an update must find the columns
		// the new code writes. Unchanged, this is one option read.
		add_action( 'init', array( Installer::class, 'maybeUpgrade' ), 1 );

		// Background callbacks are registered unconditionally: a queued action
		// must still run when it fires from a cron request with no admin context.
		$this->registerQueueHandlers();
		$this->registerQueueTuning();
		$this->registerMaintenance();

		// Recovery runs after every queue-runner cycle too, so a stalled build
		// or batch heals itself without anyone opening the admin screens.
		add_action( 'action_scheduler_after_process_queue', array( $this, 'resumeStuckBuilds' ) );

		// And on every request: if the runner itself is stuck inside a dead
		// process, its own after-cycle hook never fires. Both passes are
		// throttled, and the recovery queries are cheap when nothing is
		// queued or running.
		add_action( 'wp_loaded', array( $this, 'resumeStuckBuilds' ) );

		if ( is_admin() ) {
			// A build chain that died mid-page (timeout, fatal) must not leave
			// the campaign in "building" forever. Restart it - and re-queue
			// stalled execution batches - whenever an admin page is open;
			// both passes are throttled and idempotent.
			add_action( 'admin_init', array( $this, 'resumeStuckBuilds' ) );

			$this->menu()->register();
			$this->assets()->register();
			$this->ajax()->register();
		} else {
			$this->countdown()->register();
		}
	}


	/**
	 * Bind Action Scheduler hooks to the batch processor.
	 */
	private function registerQueueHandlers(): void {
		add_action(
			Scheduler::HOOK_BUILD,
			function ( $campaignId, $page ): void {
				$this->applyService()->buildPage( (int) $campaignId, (int) $page );
			},
			10,
			2
		);

		add_action(
			Scheduler::HOOK_START,
			function ( $campaignId ): void {
				$this->applyService()->startRun( (int) $campaignId );
			},
			10,
			1
		);

		add_action(
			Scheduler::HOOK_BATCH,
			function ( $campaignId, $batchNo ): void {
				$this->batchProcessor()->runBatch( (int) $campaignId, (int) $batchNo );
			},
			10,
			2
		);

		add_action(
			Scheduler::HOOK_EXPIRE,
			function (): void {
				$this->saleExpiry()->expireEnded();
			},
			10,
			0
		);

		add_action(
			Scheduler::HOOK_ROLLBACK,
			function ( $campaignId, $batchNo, $force = 0 ): void {
				$this->batchProcessor()->rollbackBatch( (int) $campaignId, (int) $batchNo, (bool) $force );
			},
			10,
			3
		);
	}

	/**
	 * Keep Action Scheduler's concurrency inside what the host can actually
	 * carry while a campaign is running.
	 *
	 * This used to do the opposite - widen the batch size, the per-cycle time
	 * limit and the concurrent-batch count above Action Scheduler's own
	 * defaults (25 actions per claim, ~30s per cycle, 5 concurrent runners),
	 * on the theory that bigger and more parallel would drain a few thousand
	 * price writes faster. In practice, on constrained hosting that just means
	 * more simultaneous PHP-FPM workers each holding a slot for longer - and
	 * that is what was actually causing batches to die mid-run and, worse,
	 * intermittent site-wide fatal errors from worker-pool exhaustion. Both
	 * went away once concurrency was capped instead of raised. A campaign
	 * that runs through fewer parallel workers without dying beats one that
	 * runs through more and periodically doesn't finish.
	 *
	 * Only the concurrency ceiling is touched; batch size and the per-cycle
	 * time limit are left at Action Scheduler's own defaults. This filter is
	 * global, so it is only applied while this plugin actually has something
	 * queued or running - checked once per filter call, since that answer
	 * cannot change mid-request. Other plugins' actions share the same lower
	 * ceiling for that window, which is the right trade: this plugin has no
	 * business claiming more of the host's PHP-FPM pool than it needs, and
	 * nothing here changes anything on an otherwise-idle site.
	 */
	private function registerQueueTuning(): void {
		// Memoised per request: Action Scheduler may ask this filter more than
		// once per queue-runner cycle, and this plugin's own hasActive()
		// answer cannot change mid-request.
		$hasActive = null;
		$isActive  = function () use ( &$hasActive ): bool {
			if ( null === $hasActive ) {
				$hasActive = $this->campaigns()->hasActive();
			}
			return $hasActive;
		};

		add_filter(
			'action_scheduler_queue_runner_concurrent_batches',
			static function ( $batches ) use ( $isActive ) {
				return $isActive() ? min( max( (int) $batches, 1 ), 2 ) : $batches;
			}
		);
	}

	/**
	 * Daily retention cleanup.
	 */
	private function registerMaintenance(): void {
		// Former plugin name, kept for existing installs (see Schema::VERSION_OPTION).
		add_action( 'salepilot_daily_maintenance', array( $this, 'runMaintenance' ) );

		if ( is_admin() && ! wp_next_scheduled( 'salepilot_daily_maintenance' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'salepilot_daily_maintenance' );
		}
	}

	/**
	 * Restart stalled builds and re-queue stalled execution batches.
	 *
	 * @see ApplyService::resumeStuckBuilds()
	 * @see ApplyService::recoverStuckBatches()
	 */
	public function resumeStuckBuilds(): void {
		$this->applyService()->sweepStaleActions();
		$this->applyService()->resumeStuckBuilds();
		$this->applyService()->recoverStuckBatches();
	}

	/**
	 * Apply the retention policy.
	 *
	 * Deliberately conservative: history is only removed once it is older than
	 * the configured retention period, and never while a campaign is active.
	 */
	public function runMaintenance(): void {
		// Safety net, mirroring WooCommerce's own daily sweep: a scheduled
		// expiry action can be lost to a queue that never drained, a restore
		// from backup, or a sale date edited by hand after the campaign ran.
		// The pass is cheap when nothing is stale - one indexed lookup that
		// returns no rows - and idempotent when something is.
		$this->saleExpiry()->expireEnded();

		$repository = $this->campaigns();

		$drafts = $repository->purgeStaleDrafts();
		$aged   = $repository->purgeOlderThan( Settings::retentionDays() );

		if ( $drafts > 0 || $aged > 0 ) {
			Logger::info(
				'Maintenance cleanup.',
				array(
					'stale_drafts_removed' => $drafts,
					'aged_campaigns_removed' => $aged,
				)
			);
		}
	}

	/* ---------------------------------------------------------------------
	 * Service accessors
	 * ------------------------------------------------------------------ */

	/**
	 * Resolve a service, instantiating it once.
	 *
	 * @param string   $key     Service key.
	 * @param callable $factory Factory.
	 * @return object
	 */
	private function service( string $key, callable $factory ) {
		if ( ! isset( $this->services[ $key ] ) ) {
			$this->services[ $key ] = $factory();
		}

		return $this->services[ $key ];
	}

	public function wpml(): WpmlAdapter {
		return $this->service( 'wpml', static fn() => new WpmlAdapter() );
	}

	public function wcml(): WcmlAdapter {
		return $this->service( 'wcml', static fn() => new WcmlAdapter() );
	}

	public function currency(): MulticurrencyAdapter {
		return $this->service( 'currency', fn() => new MulticurrencyAdapter( $this->wcml() ) );
	}

	/**
	 * Currency decimal places, read once per request.
	 */
	public function decimals(): int {
		return $this->currency()->decimals();
	}

	public function rounding(): RoundingService {
		return $this->service( 'rounding', fn() => new RoundingService( $this->decimals() ) );
	}

	public function validator(): Validator {
		return $this->service( 'validator', static fn() => new Validator( Settings::guards() ) );
	}

	public function calculator(): Calculator {
		return $this->service(
			'calculator',
			fn() => new Calculator( $this->rounding(), $this->validator(), $this->decimals() )
		);
	}

	public function resolver(): Resolver {
		return $this->service( 'resolver', static fn() => new Resolver() );
	}

	public function productQuery(): ProductQuery {
		return $this->service( 'product_query', fn() => new ProductQuery( $this->wpml(), $this->currency() ) );
	}

	public function priceWriter(): PriceWriter {
		return $this->service( 'price_writer', fn() => new PriceWriter( $this->decimals() ) );
	}

	public function variableSync(): VariableProductSync {
		return $this->service(
			'variable_sync',
			static fn() => new VariableProductSync( new WcmlAdapter() )
		);
	}

	public function saleExpiry(): SaleExpiryService {
		return $this->service( 'sale_expiry', fn() => new SaleExpiryService( $this->variableSync() ) );
	}

	public function campaigns(): CampaignRepository {
		return $this->service( 'campaigns', static fn() => new CampaignRepository() );
	}

	public function items(): ItemRepository {
		return $this->service( 'items', static fn() => new ItemRepository() );
	}

	public function overrides(): OverrideRepository {
		return $this->service( 'overrides', static fn() => new OverrideRepository() );
	}

	public function scheduler(): Scheduler {
		return $this->service( 'scheduler', static fn() => new Scheduler() );
	}

	public function preview(): PreviewService {
		return $this->service(
			'preview',
			fn() => new PreviewService(
				$this->productQuery(),
				$this->overrides(),
				$this->resolver(),
				$this->calculator(),
				$this->decimals(),
				$this->items()
			)
		);
	}

	public function applyService(): ApplyService {
		return $this->service(
			'apply',
			fn() => new ApplyService( $this->campaigns(), $this->items(), $this->preview(), $this->scheduler(), $this->batchProcessor() )
		);
	}

	public function rollbackService(): RollbackService {
		return $this->service(
			'rollback',
			fn() => new RollbackService( $this->campaigns(), $this->items(), $this->scheduler() )
		);
	}

	public function batchProcessor(): BatchProcessor {
		return $this->service(
			'batch_processor',
			fn() => new BatchProcessor( $this->campaigns(), $this->items(), $this->priceWriter(), $this->variableSync() )
		);
	}


	public function countdown(): Countdown {
		return $this->service( 'countdown', static fn() => new Countdown() );
	}

	public function menu(): Menu {
		return $this->service( 'menu', fn() => new Menu( $this ) );
	}

	public function assets(): Assets {
		return $this->service( 'assets', fn() => new Assets( $this ) );
	}

	public function ajax(): AjaxController {
		return $this->service( 'ajax', fn() => new AjaxController( $this ) );
	}
}
