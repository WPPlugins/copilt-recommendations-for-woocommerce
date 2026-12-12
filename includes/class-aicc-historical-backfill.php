<?php
defined( 'ABSPATH' ) || exit;

/**
 * Stage 5 — Historical Order Backfill.
 *
 * Imports a store's PRE-EXISTING WooCommerce order history into the Backend
 * (which otherwise only ever learns about orders event-driven, from the
 * three live checkout/status-change hooks in class-aicc-orders.php — a
 * brand-new install's years of past orders are never backfilled by any
 * other mechanism, including Product Sync).
 *
 * Architecture, in one paragraph: the import is an EXPLICIT MERCHANT OPT-IN
 * (see the "Merchant choice" section below): nothing is ever sent to
 * /v1/orders/backfill-batch or /backfill-finalize until the merchant has
 * chosen "Import order history" (the dashboard onboarding card or Store
 * Operations). Finishing the catalog sync, loading the AICC page, a cron
 * tick, an entitlement refresh or a returning-merchant reconcile NEVER
 * start it for a store that has not opted in. A START (the merchant's click;
 * or, for a store that already opted in, the resume of a run paused by an
 * entitlement lapse and the returning-merchant catch-up in
 * AICC_Returning_Merchant) hands off to WooCommerce's own bundled Action
 * Scheduler for every subsequent tick (mirrors AICC_Recommendation_Cache's
 * established precedent for why: Action Scheduler's claim-locking, not
 * plain wp_schedule_event(), is what actually guards against two
 * overlapping ticks). The browser is NEVER the job runner (unlike
 * AICC_Catalog::ajax_bulk_sync()'s client-driven recursive-AJAX pattern,
 * which this deliberately does not reuse for the same reason a large
 * historical import must survive the merchant closing their browser tab).
 * Each tick reads one bounded page of orders via wc_get_orders(), sends
 * them through the exact same AICC_Orders::build_order_payload() shape live
 * sync uses (so there is only ever one order-payload contract, never two
 * that could drift), to the Backend's new bounded /v1/orders/backfill-batch
 * endpoint, then self-reschedules until the window is exhausted, at which
 * point it calls /v1/orders/backfill-finalize exactly once.
 *
 * Progress and lock state live in a handful of namespaced wp_options
 * (AICC_Onboarding's own established per-store option_name() pattern) —
 * not a new custom table — since this is a single JSON blob per store,
 * not a per-order log.
 */
class AICC_Historical_Backfill {

	const STATE_OPTION = 'aicc_historical_backfill_state';
	const LOCK_OPTION   = 'aicc_historical_backfill_lock';
	// One-way ratchet (AICC_Onboarding::has_observed_activity()'s own
	// pattern): "has this store EVER completed a backfill", kept
	// deliberately separate from Technical Readiness (§13) -- a merchant
	// who has never clicked "Import Order History" must never see it
	// silently reported as done.
	const COVERAGE_OPTION = 'aicc_historical_backfill_coverage_completed';

	const TICK_HOOK = 'aicc_run_historical_backfill_tick';

	// LEGACY marker of the retired automatic start (it was a one-shot claim
	// written by the old maybe_auto_start()). Nothing writes it any more; it is
	// only READ, as evidence that a store already had its history imported
	// automatically before the opt-in existed (grandfathering, see
	// get_choice()).
	const AUTO_START_OPTION = 'aicc_historical_backfill_auto_started';

	// The merchant's decision about importing past orders. Per Backend store
	// identity (a different store starts undecided). Value:
	// array( 'choice' => undecided|opted_in|declined, 'at' => ts, 'actor' => user id,
	// 'source' => where it was set ). A missing option means "decide lazily":
	// a store that already has a backfill footprint is grandfathered as
	// opted_in, any other store is undecided.
	// Commercial-connection time (see record_connection_time()): the boundary between orders
	// that live sync may send without an opt-in (created at/after it) and historical orders
	// (created before it), which only the opted-in import may send.
	const CONNECTED_AT_OPTION = 'aicc_commercial_connected_at';
	// Quiet, bounded observability of live-sync skips: array( 'count' => n, 'last_at' => ts ).
	const SKIPPED_OPTION      = 'aicc_live_sync_pre_connection_skips';

	const CHOICE_OPTION   = 'aicc_historical_import_choice';
	const CHOICE_UNDECIDED = 'undecided';
	const CHOICE_OPTED_IN  = 'opted_in';
	const CHOICE_DECLINED  = 'declined';

	// Matches BACKFILL_BATCH_MAX_ORDERS server-side hard cap in the
	// Backend's app/schemas.py with headroom to spare — never send a batch
	// the Backend would itself reject.
	const ORDERS_PER_TICK = 150;

	const DEFAULT_WINDOW_MONTHS = 24;

	// Lease long enough to safely span one tick's real network round-trip
	// (a backfill-batch POST of up to ORDERS_PER_TICK orders, OR the
	// heavier backfill-finalize call below) with margin, short enough
	// that a genuinely crashed worker self-heals promptly.
	const LOCK_LEASE_SECONDS = 5 * MINUTE_IN_SECONDS;

	// backfill-finalize runs calculate_pairs_for_store() -- a full,
	// non-incremental recompute over the store's ENTIRE eligible order
	// history, genuinely O(store total), unlike a bounded batch POST.
	// Sharing the same 30s timeout as a batch call (found in an
	// adversarial performance review) meant a real large-store finalize
	// could plausibly exceed 30s, get treated as a failed tick, and
	// redundantly re-run the same expensive recompute from scratch on
	// retry -- wasted work, not a correctness bug (the recompute is
	// idempotent), but worth a longer, dedicated budget given this call
	// happens at most once per completed job, not once per tick.
	const FINALIZE_TIMEOUT_SECONDS = 120;

	// A tick that fails this many times IN A ROW (network error, backend
	// unreachable, non-2xx) marks the job 'failed' rather than retrying
	// forever -- mirrors the Backend job runner's own MAX_RETRIES=3
	// bounded-retry principle, just tuned looser here since a single tick
	// failure is cheap and this must tolerate a merchant's flaky host.
	const MAX_CONSECUTIVE_TICK_FAILURES = 8;
	const TICK_RETRY_BACKOFF_SECONDS   = array( 60, 300, 900, 1800, 3600 );

	public function __construct() {
		add_action( self::TICK_HOOK, array( $this, 'run_tick' ) );

		// Upgrade safety: a store that was connected before the connection time was recorded gets
		// it recorded on its first request after the update (before any order can be created in
		// that request), so orders created from then on keep syncing live.
		add_action( 'init', array( __CLASS__, 'ensure_connection_time_recorded' ), 1 );

		// Resume (never start) of a run that an entitlement lapse paused, for a
		// store that already opted in. Cheap -- a few option reads -- and
		// scoped to the AICC page.
		add_action( 'admin_init', array( __CLASS__, 'maybe_resume_on_admin_load' ) );

		add_action( 'wp_ajax_aicc_backfill_start', array( $this, 'ajax_start' ) );
		add_action( 'wp_ajax_aicc_backfill_decline', array( $this, 'ajax_decline' ) );
		add_action( 'wp_ajax_aicc_backfill_status', array( $this, 'ajax_status' ) );
		add_action( 'wp_ajax_aicc_backfill_cancel', array( $this, 'ajax_cancel' ) );

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
	}

	// -------------------------------------------------------------------------
	// Admin JS
	// -------------------------------------------------------------------------

	/**
	 * Independent script/localization object from AICC_Catalog's
	 * admin-sync.js (own `aiccBackfill` global, not appended into the
	 * larger existing admin-sync.js) -- keeps this new, still-settling
	 * feature isolated from that already-large file rather than risking a
	 * merge/edit conflict with it.
	 */
	public function enqueue_admin_scripts( $hook ) {
		if ( 'toplevel_page_ai-commerce-copilot' !== $hook ) {
			return;
		}

		wp_enqueue_script(
			'aicc-admin-historical-backfill',
			AICC_PLUGIN_URL . 'assets/js/admin-historical-backfill.js',
			array( 'jquery' ),
			AICC_VERSION,
			true
		);

		wp_localize_script( 'aicc-admin-historical-backfill', 'aiccBackfill', array(
			'nonce'   => wp_create_nonce( 'aicc_admin_nonce' ),
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			// Polling interval while a run is in progress -- frequent enough
			// to feel live, far below any rate-limit concern for a single
			// admin's own status polls.
			'pollIntervalMs' => 4000,
			'strings' => array(
				'importOrderHistory'   => __( 'Import Order History', 'copilt-recommendations-for-woocommerce' ),
				'reimportOrderHistory' => __( 'Re-import Order History', 'copilt-recommendations-for-woocommerce' ),
				'retryImport'          => __( 'Retry Import', 'copilt-recommendations-for-woocommerce' ),
				'importing'            => __( 'Importing…', 'copilt-recommendations-for-woocommerce' ),
				'starting'             => __( 'Starting…', 'copilt-recommendations-for-woocommerce' ),
				'cancel'               => __( 'Cancel', 'copilt-recommendations-for-woocommerce' ),
				'optinStarted'         => __( 'Import started. It runs in the background, so you can leave this page. You can also follow it under Order History in Store Operations.', 'copilt-recommendations-for-woocommerce' ),
				'progressLabel'        => __( 'Order history import progress', 'copilt-recommendations-for-woocommerce' ),
				'optinDeclined'        => __( 'No problem. You can import your order history any time from Order History in Store Operations.', 'copilt-recommendations-for-woocommerce' ),
				/* translators: 1: processed count, 2: discovered count, 3: percent complete.
				 * A single %, not %% -- this string is consumed by admin-historical-backfill.js's
				 * own fmt() (which only understands %N$s tokens), never by PHP's sprintf(), so the
				 * printf-style %% escape for a literal percent sign does not apply here. */
				'progress'             => __( 'Importing orders: %1$s / %2$s (%3$s%)', 'copilt-recommendations-for-woocommerce' ),
				// Operator-found UX gap: nothing told the merchant WHY a
				// small store finishes almost instantly while a large one
				// keeps going, or that leaving the page is safe -- the
				// Start action itself returns in well under a second, but
				// the actual job (Action Scheduler's own idle-queue wake
				// delay, then real per-store processing time) can take far
				// longer, and there is no reliable way to compute a real
				// ETA from order count alone (see the scale/throughput
				// investigation elsewhere in this campaign) -- so this is
				// a deliberately estimate-free reassurance, never a fake
				// "N minutes remaining." Shown only while status==running,
				// secondary to (below) the actual progress numbers, which
				// remain the primary state information.
				'backgroundNote'       => __( "This can take a while, especially for stores with a large order history. It's safe to leave this page. The import keeps running in the background.", 'copilt-recommendations-for-woocommerce' ),
				/* translators: 1: succeeded count, 2: failed count */
				'complete'             => __( 'Import complete. %1$s orders imported, %2$s failed.', 'copilt-recommendations-for-woocommerce' ),
				// A run reaching 'completed' server-side always sets the
				// COVERAGE_OPTION ratchet in the same request (see
				// AICC_Historical_Backfill::run(), which flips it right
				// after writing the 'completed' status) -- so a merchant
				// watching a run finish live can trust this string the
				// moment renderCompleted() fires, without a reload.
				'coverageComplete'     => __( 'Historical Learning Coverage: Complete', 'copilt-recommendations-for-woocommerce' ),
				'cancelled'            => __( 'Import canceled.', 'copilt-recommendations-for-woocommerce' ),
				'rerunHelper'          => __( "Need to run this again? It's safe: orders you've already imported won't be duplicated.", 'copilt-recommendations-for-woocommerce' ),
				'cancelledHelper'      => __( "You canceled this import, so Copilt won't restart it on its own. Choose Retry Import whenever you want to import again; orders you've already imported won't be duplicated.", 'copilt-recommendations-for-woocommerce' ),
				'failed'               => __( 'History import needs attention. Your Copilt connection is fine and WooCommerce is unaffected. Click Retry Import to try again.', 'copilt-recommendations-for-woocommerce' ),
				'failedPrefix'         => __( 'Import failed:', 'copilt-recommendations-for-woocommerce' ),
				'unknownError'         => __( 'Unknown error.', 'copilt-recommendations-for-woocommerce' ),
				'requestFailed'        => __( 'Request failed. Check your network connection and try again.', 'copilt-recommendations-for-woocommerce' ),
				'retryingNote'         => __( '(retrying after a hiccup - no action needed)', 'copilt-recommendations-for-woocommerce' ),
				'sessionExpired'       => __( 'Your session has expired. Reload this page to keep watching progress (the import itself keeps running).', 'copilt-recommendations-for-woocommerce' ),
				'pollingStalled'       => __( 'Lost the connection to check progress. Reload this page (the import itself keeps running).', 'copilt-recommendations-for-woocommerce' ),
			),
		) );
	}

	// -------------------------------------------------------------------------
	// Public read accessors (for the admin UI / readiness surfaces)
	// -------------------------------------------------------------------------

	/**
	 * One-way ratchet: true once this store has EVER completed a backfill
	 * run to the end. Deliberately never auto-wired into the existing
	 * Technical Readiness percentage (class-aicc-settings.php) -- Stage 5
	 * surfaces this as its OWN, separately-labeled "Historical Learning
	 * Coverage" indicator (see the admin card markup below), per the
	 * explicit requirement that installing this feature must never make an
	 * untouched store's readiness silently read as more complete than it is.
	 */
	public static function has_completed_backfill( $store_id = null ) {
		$store_id = $store_id ?: AICC_API_Client::get_store_id();
		return '1' === get_option( self::option_name( self::COVERAGE_OPTION, $store_id ), '' );
	}

	public static function get_public_state( $store_id = null ) {
		$store_id = $store_id ?: AICC_API_Client::get_store_id();
		return self::public_state( self::get_state( $store_id ) );
	}

	// -------------------------------------------------------------------------
	// AJAX (nonce + manage_woocommerce gated, mirrors AICC_Catalog::ajax_bulk_sync())
	// -------------------------------------------------------------------------

	// -------------------------------------------------------------------------
	// Merchant choice (explicit opt-in) -- the ONLY thing that authorizes
	// historical order data to leave the store
	// -------------------------------------------------------------------------

	/**
	 * The merchant's decision about importing past orders for a store.
	 *
	 * Stored per Backend store identity. When nothing is stored yet the value
	 * is derived once and, for a store that already has a backfill footprint,
	 * persisted:
	 *   - GRANDFATHERING: a store whose backfill already ran, is running,
	 *     failed, was cancelled under the old behavior, completed, or was
	 *     started by the retired automatic one-shot is treated as 'opted_in'
	 *     (source 'grandfathered'): its historical data was already sent, so
	 *     this keeps the accepted behavior (resume after a lapse, the
	 *     returning-merchant catch-up) instead of silently changing it;
	 *   - every other store (no backfill state at all) is 'undecided' and is
	 *     NOT persisted: nothing has happened yet and nothing is authorized.
	 *
	 * @return array{choice:string, at:?int, actor:?int, source:string}
	 */
	public static function get_choice( $store_id = null ) {
		$store_id = $store_id ?: AICC_API_Client::get_store_id();
		$default  = array( 'choice' => self::CHOICE_UNDECIDED, 'at' => null, 'actor' => null, 'source' => '' );
		if ( ! $store_id ) {
			return $default;
		}
		$raw = get_option( self::option_name( self::CHOICE_OPTION, $store_id ), null );
		if ( is_array( $raw ) && in_array( $raw['choice'] ?? '', array( self::CHOICE_UNDECIDED, self::CHOICE_OPTED_IN, self::CHOICE_DECLINED ), true ) ) {
			return array_merge( $default, $raw );
		}
		if ( self::has_prior_footprint( $store_id ) ) {
			$state    = self::get_state( $store_id );
			$grand    = array(
				'choice' => self::CHOICE_OPTED_IN,
				'at'     => (int) ( $state['started_at'] ?: time() ),
				'actor'  => 0,
				'source' => 'grandfathered',
			);
			update_option( self::option_name( self::CHOICE_OPTION, $store_id ), $grand, false );
			return $grand;
		}
		return $default;
	}

	/** True when the backfill machinery has ever touched this store (state, coverage or the retired auto-start marker). */
	private static function has_prior_footprint( $store_id ) {
		$raw = get_option( self::option_name( self::STATE_OPTION, $store_id ), null );
		if ( is_array( $raw ) && 'idle' !== ( $raw['status'] ?? 'idle' ) ) {
			return true;
		}
		if ( '1' === get_option( self::option_name( self::COVERAGE_OPTION, $store_id ), '' ) ) {
			return true;
		}
		return false !== get_option( self::option_name( self::AUTO_START_OPTION, $store_id ), false );
	}

	public static function is_opted_in( $store_id = null ) {
		return self::CHOICE_OPTED_IN === self::get_choice( $store_id )['choice'];
	}

	/**
	 * Records the merchant's decision. The actor is the logged-in user (0 for
	 * a system path such as grandfathering).
	 */
	public static function set_choice( $choice, $source, $store_id = null ) {
		$store_id = $store_id ?: AICC_API_Client::get_store_id();
		if ( ! $store_id || ! in_array( $choice, array( self::CHOICE_UNDECIDED, self::CHOICE_OPTED_IN, self::CHOICE_DECLINED ), true ) ) {
			return false;
		}
		update_option( self::option_name( self::CHOICE_OPTION, $store_id ), array(
			'choice' => $choice,
			'at'     => time(),
			'actor'  => (int) get_current_user_id(),
			'source' => sanitize_key( (string) $source ),
		), false );
		return true;
	}

	// -------------------------------------------------------------------------
	// Commercial-connection time and the live-sync boundary
	// -------------------------------------------------------------------------

	/**
	 * CONNECTION TIME (explicit definition): the Unix time of the MOST RECENT transition of this
	 * store INTO an effective ACTIVE commercial connection from a state that was not effectively
	 * active -- the first connect, a reconnect after a disconnect/removal, or a renewal after an
	 * expiry/revocation/suspension (a "returning merchant" therefore uses its latest return).
	 * Recorded by AICC_License_Client::set_state() at that transition; for a store that was already
	 * connected before this was introduced it is recorded on its first request after the update.
	 * Stored per Backend store identity. An order created at or after this instant is a
	 * post-connection order.
	 *
	 * @return int|null null when none is recorded for the current store.
	 */
	public static function get_connection_time( $store_id = null ) {
		$store_id = $store_id ?: AICC_API_Client::get_store_id();
		$raw      = get_option( self::CONNECTED_AT_OPTION, null );
		if ( $store_id && is_array( $raw ) && ( $raw['store_id'] ?? '' ) === $store_id && (int) ( $raw['at'] ?? 0 ) > 0 ) {
			return (int) $raw['at'];
		}
		return null;
	}

	/** Records the connection time for the current store ($at defaults to now). */
	public static function record_connection_time( $at = null, $source = 'connected' ) {
		$store_id = AICC_API_Client::get_store_id();
		if ( ! $store_id ) {
			return false;
		}
		update_option( self::CONNECTED_AT_OPTION, array( 'store_id' => $store_id, 'at' => (int) ( $at ?: time() ), 'source' => sanitize_key( (string) $source ) ), false );
		return true;
	}

	/** init hook: record the connection time once for an already-connected store that has none. */
	public static function ensure_connection_time_recorded() {
		try {
			if ( null === self::get_connection_time() && AICC_License_Client::has_commercial_connection() ) {
				self::record_connection_time( time(), 'first_observed' );
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * May LIVE order sync send an order created at $created_ts for this store?
	 *
	 * - Opted-in (including grandfathered) stores: yes, everything (the import covers the window).
	 * - Otherwise: only an order created AT OR AFTER the connection time. A pre-connection order is
	 *   historical order data and may only leave the store through the opted-in import, however it
	 *   changed (status change, refund, edit, trash, bulk action, queued retry).
	 * - No recorded connection time (should not happen on a connected store): fail closed, i.e. skip.
	 */
	public static function live_order_sync_allowed( $created_ts ) {
		if ( self::is_opted_in() ) {
			return true;
		}
		$connected_at = self::get_connection_time();
		if ( null === $connected_at ) {
			return false;
		}
		if ( ! $created_ts ) {
			return true; // an order with no creation date is one being created right now
		}
		return (int) $created_ts >= $connected_at;
	}

	/** Same decision for an order object (created date read from the order). */
	public static function live_order_sync_allowed_for_order( $order ) {
		$created = ( $order instanceof WC_Order && $order->get_date_created() ) ? $order->get_date_created()->getTimestamp() : 0;
		return self::live_order_sync_allowed( $created );
	}

	/** Quiet counter of live-sync skips (no merchant-facing output; a debug log line only in debug mode). */
	public static function note_live_sync_skipped( $what ) {
		try {
			$raw = get_option( self::SKIPPED_OPTION, array() );
			$raw = is_array( $raw ) ? $raw : array();
			update_option( self::SKIPPED_OPTION, array( 'count' => (int) ( $raw['count'] ?? 0 ) + 1, 'last_at' => time(), 'last_kind' => sanitize_key( (string) $what ) ), false );
			if ( class_exists( 'AICC_Settings' ) && '1' === AICC_Settings::get( 'debug_mode' ) && function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->debug( sprintf( '[orders] skipped %s: order created before the commercial connection and no order-history opt-in', $what ), array( 'source' => 'ai-commerce-copilot' ) );
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/** Diagnostics: how many pre-connection order syncs were skipped, and when last. */
	public static function get_live_sync_skip_stats() {
		$raw = get_option( self::SKIPPED_OPTION, array() );
		return is_array( $raw ) ? array_merge( array( 'count' => 0, 'last_at' => null, 'last_kind' => '' ), $raw ) : array( 'count' => 0, 'last_at' => null, 'last_kind' => '' );
	}

	/**
	 * True when AICC should OFFER the import to the merchant: connected,
	 * catalog synced, and the merchant has not opted in (undecided or declined).
	 * Drives the dashboard onboarding card (undecided) and the low-key
	 * Store Operations line (undecided or declined).
	 */
	public static function should_offer_import() {
		try {
			if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() || ! AICC_Onboarding::has_synced_catalog() ) {
				return false;
			}
			return ! self::is_opted_in();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Resume (NEVER start) a run that an entitlement lapse paused.
	 *
	 * The only automatic action left: a store that ALREADY opted in (or was
	 * grandfathered) and whose run was paused by a lapse
	 * (cancelled with last_error=commercial_connection_required) resumes from
	 * its cursor once the commercial connection is back. A store that has not
	 * opted in, or that cancelled/declined, is never touched; a fresh start is
	 * ONLY ever a merchant click (ajax_start()). The
	 * `aicc_historical_backfill_auto_start` filter is kept as a deployment
	 * kill switch for this resume path (returning false disables it).
	 *
	 * Fail-soft: never throws, never affects WooCommerce.
	 *
	 * @return bool True if a paused run was resumed by this call.
	 */
	public static function maybe_resume_after_lapse() {
		try {
			if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() || ! AICC_Onboarding::has_synced_catalog() ) {
				return false;
			}
			if ( ! apply_filters( 'aicc_historical_backfill_auto_start', true ) ) {
				return false;
			}
			if ( ! function_exists( 'as_enqueue_async_action' ) ) {
				return false; // Action Scheduler (bundled with WooCommerce) is the job runner; never the browser.
			}
			$store_id = AICC_API_Client::get_store_id();
			if ( ! $store_id || ! self::is_opted_in( $store_id ) ) {
				return false;
			}
			$state = self::get_state( $store_id );
			if ( 'cancelled' === $state['status'] && 'commercial_connection_required' === ( $state['last_error'] ?? '' ) ) {
				$state['status']                    = 'running';
				$state['last_error']                = null;
				$state['consecutive_tick_failures'] = 0;
				$state['updated_at']                = time();
				self::save_state( $store_id, $state );
				self::schedule_next_tick( 0 );
				return true;
			}
			return false;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** admin_init hook: re-evaluate only when the AICC dashboard itself is being loaded. */
	public static function maybe_resume_on_admin_load() {
		if ( isset( $_GET['page'] ) && 'ai-commerce-copilot' === sanitize_key( wp_unslash( $_GET['page'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing check; the action it may take is itself idempotent and gated.
			self::maybe_resume_after_lapse();
		}
	}

	/**
	 * Merchant-facing sentence for the history-import states that need one
	 * beyond the live progress line. A failed import is "needs attention",
	 * never an error that touches the connection or WooCommerce.
	 */
	public static function status_message( array $public_state ) {
		$status = $public_state['status'] ?? 'idle';
		if ( 'failed' === $status ) {
			return __( 'History import needs attention. Your Copilt connection is fine and WooCommerce is unaffected. Click Retry Import to try again.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( 'cancelled' === $status && 'commercial_connection_required' === ( $public_state['last_error'] ?? '' ) ) {
			return __( 'Import paused: it resumes automatically when your Copilt plan is active.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( 'cancelled' === $status ) {
			return __( 'Import canceled.', 'copilt-recommendations-for-woocommerce' );
		}
		return '';
	}

	public function ajax_start() {
		check_ajax_referer( 'aicc_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'copilt-recommendations-for-woocommerce' ) );
		}

		// Products must be synced first: order items resolve to a
		// products.id by external_id (_resolve_product_id() in the
		// Backend), and a store that has never synced its catalog would
		// have every historical order item land with no product link at
		// all -- silently useless for Category Affinity/FBT signal.
		// Mirrors this exact prerequisite-sequencing decision already
		// made for this feature in its own design docs, closing a gap an
		// independent review found: the decision was documented but never
		// wired into the code.
		// Commercial dormancy: order history is merchant data. (The local
		// "catalog synced" ratchet below stays true after a licence lapses,
		// so it is NOT a substitute for the commercial predicate.)
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			wp_send_json_error( __( 'Connect your Copilt account before importing order history.', 'copilt-recommendations-for-woocommerce' ) );
		}

		if ( ! AICC_Onboarding::has_synced_catalog() ) {
			wp_send_json_error( __( 'Sync your products first, then import order history.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$registration = AICC_API_Client::ensure_store_registered();
		if ( ! $registration['ok'] ) {
			wp_send_json_error( __( 'Could not connect to Copilt. Please retry in a moment.', 'copilt-recommendations-for-woocommerce' ) );
		}

		// The merchant's click IS the opt-in: record it (with actor and time)
		// before anything is sent. This is the only path that authorizes the
		// import for a store that has not chosen yet.
		self::set_choice( self::CHOICE_OPTED_IN, 'dashboard', $registration['store_id'] );

		// Idempotent: clicking "Import Order History" while a run is
		// already in progress just returns its current progress rather
		// than restarting -- a safe, non-destructive re-click, never two
		// competing runs.
		$state = self::start( $registration['store_id'] );
		wp_send_json_success( self::public_state( $state ) );
	}

	/**
	 * "Not now" on the onboarding card: records the decision (nothing is sent
	 * and nothing is started). Persisted per store, so it survives reloads,
	 * plugin updates and entitlement lapses; the merchant can still import
	 * later from Store Operations.
	 */
	public function ajax_decline() {
		check_ajax_referer( 'aicc_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$store_id = AICC_API_Client::get_store_id();
		if ( ! $store_id ) {
			wp_send_json_error( __( 'Connect your Copilt account before importing order history.', 'copilt-recommendations-for-woocommerce' ) );
		}
		// Never downgrade a store that is already importing or has imported:
		// "Not now" only applies to a store that has not opted in.
		if ( ! self::is_opted_in( $store_id ) ) {
			self::set_choice( self::CHOICE_DECLINED, 'dashboard', $store_id );
		}
		wp_send_json_success( array_merge( self::public_state( self::get_state( $store_id ) ), array( 'choice' => self::get_choice( $store_id )['choice'] ) ) );
	}

	public function ajax_status() {
		check_ajax_referer( 'aicc_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'copilt-recommendations-for-woocommerce' ) );
		}

		wp_send_json_success( self::public_state( self::get_state( AICC_API_Client::get_store_id() ) ) );
	}

	/**
	 * Stage 8 (final launch hardening) -- bounded, non-PII status summary
	 * for support/compatibility diagnostics (AICC_Compatibility_Diagnostics),
	 * reusing the exact same already-computed, already-merchant-facing state
	 * this class's own ajax_status() returns (public_state() itself never
	 * exposes internal-only bookkeeping or unbounded text -- see that
	 * method's own docblock), just without the AJAX transport/nonce/
	 * capability wrapping a diagnostics consumer doesn't need.
	 */
	public static function get_diagnostic_status() {
		return self::public_state( self::get_state( AICC_API_Client::get_store_id() ) );
	}

	/**
	 * Merchant-initiated stop for a stuck/unwanted run. Does not undo any
	 * order already ingested (those upserts are real, correct, and
	 * idempotent-safe to leave in place) -- it only stops future ticks and
	 * lets the merchant re-click "Import Order History" later, which
	 * `start()` will treat as a fresh run.
	 */
	public function ajax_cancel() {
		check_ajax_referer( 'aicc_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$store_id = AICC_API_Client::get_store_id();
		$state    = self::get_state( $store_id );
		if ( 'running' === ( $state['status'] ?? '' ) ) {
			$state['status']     = 'cancelled';
			$state['updated_at'] = time();
			self::save_state( $store_id, $state );
			// An explicit Cancel is the merchant saying "stop": the choice becomes
			// declined-going-forward, so nothing (a lapse-resume, the
			// returning-merchant catch-up) ever restarts it. The merchant can
			// import again whenever they choose (Store Operations).
			self::set_choice( self::CHOICE_DECLINED, 'cancelled', $store_id );
		}
		wp_send_json_success( self::public_state( $state ) );
	}

	// -------------------------------------------------------------------------
	// Job control
	// -------------------------------------------------------------------------

	public static function start( $store_id, $force_restart = false ) {
		$state = self::get_state( $store_id );
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return $state; // Commercial dormancy: never start a run (see ajax_start()).
		}
		if ( ! self::is_opted_in( $store_id ) ) {
			return $state; // No explicit merchant opt-in: no historical order data is ever read for sending.
		}
		if ( 'running' === ( $state['status'] ?? '' ) && ! $force_restart ) {
			return $state;
		}

		$now           = time();
		// RFC-style override point, matching the rest of this codebase's
		// established filter-override convention (e.g.
		// AICC_Recommendation_Cache::is_enabled()) -- a fixed, centrally
		// defined default that a deployment can still override in one
		// place, never re-derived ad hoc elsewhere.
		$window_months = (int) apply_filters( 'aicc_historical_backfill_window_months', self::DEFAULT_WINDOW_MONTHS );
		$window_start  = strtotime( '-' . max( 1, $window_months ) . ' months', $now );

		// One fixed reference upper bound, captured ONCE here and reused
		// for the entire run (including across resumes) -- mirrors the
		// Backend's own FullBackfillProcessor "one reference_time on the
		// first batch" principle. This is what keeps a live order created
		// WHILE this backfill is running correctly OUT of this run's scope
		// (it is handled by the normal event-driven live-sync hooks
		// instead, never double-handled here).
		$discovered = self::count_orders_in_window( $window_start, $now );

		$state = array(
			'status'                    => 'running',
			'reference_time'            => $now,
			'window_start'              => $window_start,
			'cursor_ts'                 => null,
			'cursor_id'                 => null,
			'discovered'                => $discovered,
			'processed'                 => 0,
			'succeeded'                 => 0,
			'failed'                    => 0,
			'started_at'                => $now,
			'updated_at'                => $now,
			'completed_at'              => null,
			'last_error'                => null,
			'consecutive_tick_failures' => 0,
			'finalize_pairs_calculated' => null,
		);
		self::save_state( $store_id, $state );
		self::schedule_next_tick( 0 );

		// Stage 8 (final launch hardening): a genuine (re)start of this job
		// is the "easy recovery action" the Copilt admin page's
		// dispatch-failure notice (AICC_Dispatch_Health) points a merchant
		// at -- whether they clicked "Import Order History" /
		// "Re-import Order History" / "Retry Import" directly, or the
		// notice's own "Resync Recent Orders" action (which calls this
		// exact same ajax_start() -> start() path, deliberately reusing
		// this machinery rather than building new sync code). Reset here,
		// immediately and optimistically, matching every other admin-action
		// success notice in this codebase (e.g. run_attribution_recalculate()'s
		// "Attribution recalculated." message) -- not gated on this run's
		// eventual 'completed' outcome. A NEW live-dispatch failure after
		// this point starts a fresh window from zero regardless.
		AICC_Dispatch_Health::reset();

		return $state;
	}

	/**
	 * wc_get_orders()'s own documented shorthand date-range syntax
	 * (https://developer.woocommerce.com/docs/extensions/core-concepts/wc-get-orders/#date)
	 * silently DROPS to day-only precision for a non-numeric date string
	 * (confirmed directly against this install's real WooCommerce source,
	 * OrdersTableQuery::date_to_date_query_arg() — anything that fails
	 * is_numeric() is truncated via date('Y-m-d', strtotime($date)) before
	 * comparison). Passing raw UNIX timestamps instead keeps full
	 * second-level precision (the numeric branch constructs a WC_DateTime
	 * directly from the timestamp, already UTC) -- required for a
	 * store with more than one order per calendar day, i.e. almost every
	 * real store, and it also sidesteps the separate local-timezone-
	 * conversion path entirely (that path only runs for non-numeric
	 * values), closing the timezone-conversion cursor-correctness concern
	 * by construction rather than by careful timezone-math.
	 */
	/**
	 * `'type' => 'shop_order'` is required, not optional: wc_get_orders()'s
	 * own default `type` is `wc_get_order_types('view-orders')`, which
	 * (confirmed against this install's real WooCommerce source,
	 * `class-wc-post-types.php`'s `shop_order_refund` registration with
	 * `exclude_from_order_views => false`) INCLUDES refund rows by
	 * default. A refund is a WC_Order_Refund, a sibling of WC_Order under
	 * the same WC_Abstract_Order parent -- never an instanceof WC_Order --
	 * so an un-scoped query silently mixes refunds into both the
	 * discovered count (permanently under-100% progress) and, far worse,
	 * into fetch_next_batch()'s page: a page composed entirely of refunds
	 * would fail every `instanceof WC_Order` check, return an empty
	 * batch, and be misread by run_tick() as "window exhausted" --
	 * finalizing the job with real orders never imported. Real,
	 * evidence-confirmed bug, not a defensive guess.
	 */
	private static function count_orders_in_window( $window_start, $upper ) {
		$counted = wc_get_orders( array(
			'limit'        => 1,
			'paginate'     => true,
			'return'       => 'ids',
			'type'         => 'shop_order',
			'status'       => self::discoverable_order_statuses(),
			'date_created' => $window_start . '...' . $upper,
		) );
		return ( is_object( $counted ) && isset( $counted->total ) ) ? (int) $counted->total : 0;
	}

	/**
	 * Order delete lifecycle (runtime reconciliation round, 2026-08-24):
	 * wc_get_orders()'s own default 'status' is array_keys(wc_get_order_statuses())
	 * (confirmed against WC_Order_Query::get_default_query_vars()) -- which,
	 * being WooCommerce's registered wc-* order statuses, never includes
	 * 'trash' (a WP/HPOS post-status, not a registered order status). Left
	 * at that default, this job -- the SAME machinery the "Resync Recent
	 * Orders" dispatch-failure-recovery action reuses verbatim (see
	 * start()'s own comment) -- could never rediscover a trashed order
	 * whose own trash-triggered sync failed during a Backend outage,
	 * silently defeating the one stated recovery path for exactly that
	 * failure. Explicitly widening to the full default set PLUS 'trash'
	 * closes that gap for both a fresh historical import and a resync:
	 * re-syncing a trashed order with status="trash" is always safe --
	 * the Backend already excludes that status from every revenue query
	 * (EXCLUDED_STATUSES) regardless of which path discovered it.
	 */
	private static function discoverable_order_statuses() {
		return array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) );
	}

	// -------------------------------------------------------------------------
	// Tick (Action Scheduler)
	// -------------------------------------------------------------------------

	/**
	 * One bounded unit of work: fetch <= ORDERS_PER_TICK orders, send them,
	 * advance the cursor, self-reschedule. Never runs from a shopper- or
	 * admin-page-load-facing request path -- only from Action Scheduler.
	 *
	 * The inner try/catch is load-bearing, not defensive boilerplate: an
	 * adversarial review found that BEFORE this existed, any uncaught
	 * exception anywhere in fetch_next_batch()/process_batch()/
	 * run_finalize() (a corrupted order, a third-party hook interfering
	 * with wc_get_orders(), any unexpected PHP error) would propagate past
	 * schedule_next_tick() at the bottom of this method -- the lock still
	 * released correctly (the outer finally), but the self-perpetuating
	 * tick chain died permanently with no scheduled successor, and no
	 * UI-reachable recovery (`start()` early-returns while status is
	 * still 'running'). A single bad tick could silently strand a run
	 * forever. Now treated exactly like any other transient tick failure:
	 * bumps the existing consecutive-failure/backoff counter and still
	 * reaches schedule_next_tick() so the chain self-heals or eventually
	 * gives up via the SAME bounded-retry machinery, never a silent hang.
	 */
	public function run_tick() {
		$store_id = AICC_API_Client::get_store_id();
		if ( ! $store_id ) {
			return;
		}

		// Commercial dormancy / entitlement lost mid-run: send nothing more
		// and do not leave the run stuck 'running' with no tick scheduled.
		// It is marked cancelled so the merchant can simply restart it once
		// the commercial connection is back (start() allows a new run).
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			$state = self::get_state( $store_id );
			if ( 'running' === ( $state['status'] ?? '' ) ) {
				$state['status']     = 'cancelled';
				$state['last_error'] = 'commercial_connection_required';
				$state['updated_at'] = time();
				self::save_state( $store_id, $state );
			}
			return;
		}

		// No opt-in (never chose, or declined/cancelled): send nothing. A run
		// that is somehow still 'running' without authorization is stopped.
		if ( ! self::is_opted_in( $store_id ) ) {
			$state = self::get_state( $store_id );
			if ( 'running' === ( $state['status'] ?? '' ) ) {
				$state['status']     = 'cancelled';
				$state['last_error'] = 'import_not_authorized';
				$state['updated_at'] = time();
				self::save_state( $store_id, $state );
			}
			return;
		}

		if ( ! self::try_acquire_lock( $store_id ) ) {
			// A tick is already in flight (or a very recent one holds a
			// still-valid lease) -- never wait/block; the run continues on
			// its own next scheduled tick regardless.
			return;
		}

		$still_running = false;
		try {
			$state = self::get_state( $store_id );
			if ( 'running' !== ( $state['status'] ?? '' ) ) {
				return; // cancelled / never started / already finished meanwhile
			}

			try {
				$batch = self::fetch_next_batch( $state );

				if ( empty( $batch ) ) {
					self::run_finalize( $store_id, $state );
				} else {
					self::process_batch( $store_id, $state, $batch );
				}
			} catch ( \Throwable $e ) {
				self::record_tick_exception( $store_id, $e );
			}

			$state         = self::get_state( $store_id );
			$still_running = 'running' === ( $state['status'] ?? '' );
		} finally {
			self::release_lock( $store_id );
		}

		if ( $still_running ) {
			self::schedule_next_tick();
		}
	}

	private static function record_tick_exception( $store_id, \Throwable $e ) {
		$state = self::get_state( $store_id );
		if ( 'running' !== ( $state['status'] ?? '' ) ) {
			return; // cancelled/changed concurrently -- nothing to record onto.
		}
		$state['consecutive_tick_failures']++;
		$state['last_error'] = 'unexpected error during tick';
		$state['updated_at'] = time();
		if ( $state['consecutive_tick_failures'] >= self::MAX_CONSECUTIVE_TICK_FAILURES ) {
			$state['status'] = 'failed';
		}
		self::save_state( $store_id, $state );

		if ( AICC_Settings::get( 'debug_mode' ) === '1' && function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->debug(
				sprintf( '[historical-backfill] tick exception for store_id=%s: %s', $store_id, $e->getMessage() ),
				array( 'source' => 'ai-commerce-copilot' )
			);
		}
	}

	/**
	 * Re-reads the CURRENT status immediately before writing, rather than
	 * trusting the by-value $state snapshot this call started with.
	 * Adversarial review found `ajax_cancel()` is deliberately NOT routed
	 * through the tick lock (a cancel must take effect instantly even
	 * while a batch send is mid-flight, not wait behind a lock another
	 * request holds) -- which means a cancel can land WHILE
	 * process_batch()/run_finalize()'s own outbound HTTP call is still in
	 * flight. Without this guard, the tick's own stale 'running' snapshot
	 * would silently overwrite the merchant's cancellation back to
	 * 'running' (or flip a cancelled job to 'completed' via a finalize
	 * call that started before the cancel). If the job is no longer
	 * 'running' by the time this tick is ready to persist its own
	 * progress, the cancellation (or whatever else changed it) wins --
	 * this tick's own progress bookkeeping is simply dropped (the actual
	 * Backend work it already did is real and unaffected either way).
	 */
	private static function save_progress_if_still_running( $store_id, array $state ) {
		$fresh = self::get_state( $store_id );
		if ( 'running' !== ( $fresh['status'] ?? '' ) ) {
			return false;
		}
		self::save_state( $store_id, $state );
		return true;
	}

	private static function process_batch( $store_id, array $state, array $batch ) {
		$result = self::send_batch( $store_id, $batch );

		if ( null === $result ) {
			$state['consecutive_tick_failures']++;
			$state['last_error']   = 'backfill-batch request failed (network or non-2xx response)';
			$state['updated_at']   = time();
			if ( $state['consecutive_tick_failures'] >= self::MAX_CONSECUTIVE_TICK_FAILURES ) {
				$state['status'] = 'failed';
			}
			self::save_progress_if_still_running( $store_id, $state );
			return; // cursor NOT advanced -- the same batch is retried next tick.
		}

		$state['processed'] += (int) ( $result['total'] ?? 0 );
		$state['succeeded'] += (int) ( $result['created'] ?? 0 ) + (int) ( $result['updated'] ?? 0 ) + (int) ( $result['skipped'] ?? 0 );
		$state['failed']    += (int) ( $result['failed'] ?? 0 );

		$last          = end( $batch );
		$last_created  = $last->get_date_created();
		$state['cursor_ts'] = $last_created ? $last_created->getTimestamp() : $state['cursor_ts'];
		$state['cursor_id'] = $last->get_id();

		$state['consecutive_tick_failures'] = 0;
		$state['last_error']                = null;
		$state['updated_at']                = time();
		self::save_progress_if_still_running( $store_id, $state );
	}

	private static function run_finalize( $store_id, array $state ) {
		$result = self::send_to_backend(
			'POST', '/v1/orders/backfill-finalize', array( 'store_id' => $store_id ), true,
			self::FINALIZE_TIMEOUT_SECONDS
		);

		if ( ! $result['ok'] ) {
			$state['consecutive_tick_failures']++;
			$state['last_error'] = 'backfill-finalize failed';
			$state['updated_at'] = time();
			if ( $state['consecutive_tick_failures'] >= self::MAX_CONSECUTIVE_TICK_FAILURES ) {
				$state['status'] = 'failed';
			}
			self::save_progress_if_still_running( $store_id, $state );

			if ( AICC_Settings::get( 'debug_mode' ) === '1' && function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->debug(
					sprintf(
						'[historical-backfill] backfill-finalize failed for store_id=%s: %s',
						$store_id,
						substr( (string) $result['body'], 0, 500 )
					),
					array( 'source' => 'ai-commerce-copilot' )
				);
			}
			return; // retried next tick (fetch_next_batch stays empty, finalize is re-attempted) while still 'running'.
		}

		$data = json_decode( $result['body'], true );

		$state['status']                    = 'completed';
		$state['completed_at']              = time();
		$state['last_error']                = null;
		$state['consecutive_tick_failures'] = 0;
		$state['updated_at']                = time();
		$state['finalize_pairs_calculated'] = is_array( $data ) ? (int) ( $data['pairs_calculated'] ?? 0 ) : 0;

		// Only flip the one-way "Historical Learning Coverage" ratchet if
		// the 'completed' write itself actually landed -- if the job was
		// cancelled concurrently while this finalize call was in flight,
		// save_progress_if_still_running() drops this write entirely, and
		// a cancelled run must never be recorded as completed coverage.
		if ( self::save_progress_if_still_running( $store_id, $state ) ) {
			update_option( self::option_name( self::COVERAGE_OPTION, $store_id ), '1', false );
		}
	}

	/**
	 * RFC-style override point (same established convention as
	 * `aicc_historical_backfill_window_months`) -- found necessary while
	 * building this feature's own real-store E2E: at a small real store's
	 * scale (a few dozen orders), the entire window fits in ONE tick,
	 * which is correct/desired in production but makes multi-tick
	 * interruption/resume behavior impossible to exercise against a real
	 * store without a way to force a smaller batch size for testing.
	 */
	private static function orders_per_tick() {
		return max( 1, (int) apply_filters( 'aicc_historical_backfill_orders_per_tick', self::ORDERS_PER_TICK ) );
	}

	/**
	 * Returns up to ORDERS_PER_TICK orders older than (or equal to, minus
	 * already-processed ties) the current cursor, newest-of-remaining-
	 * window first -- so a cancelled/interrupted run keeps the
	 * highest-value (most recent) subset of history already imported.
	 * `orderby => array('date' => 'DESC', 'ID' => 'DESC')` is a real,
	 * documented wc_get_orders() multi-key form (confirmed directly
	 * against OrdersTableQuery::sanitize_order_orderby()'s own mapping,
	 * which accepts both 'date' and 'ID' as first-class keys) -- the ID
	 * tiebreak is what makes same-timestamp orders resolve deterministically
	 * instead of risking a skip or an infinite repeat within one instant.
	 *
	 * Real bug found via a live-WordPress tie-break test (3 orders forced
	 * to an identical date_created): a fixed "+1" LIMIT headroom -- meant
	 * to survive re-fetching the single already-processed order sitting
	 * exactly at the cursor -- silently starves this query whenever MORE
	 * than one order shares that exact instant. With cursor_id pointing at
	 * the 2nd of 3 tied orders, `limit = per_tick + 1` fetched only the
	 * two already-processed ties and never reached the 3rd, real,
	 * unprocessed order -- fetch_next_batch() returned empty, which
	 * run_tick() reads as "window exhausted" and finalizes the job EARLY,
	 * silently leaving real orders never imported while the job reports
	 * 'completed'. Fixed by counting exactly how many orders share the
	 * cursor's own timestamp and sizing the LIMIT to survive skipping ALL
	 * of them, not a hardcoded guess. Identical-second order timestamps
	 * are uncommon in live checkout traffic but real and not vanishingly
	 * rare (bulk-created/imported orders, high-traffic flash sales) --
	 * this must be handled by construction, not assumed away.
	 */
	private static function fetch_next_batch( array $state ) {
		$upper = null !== $state['cursor_ts'] ? (int) $state['cursor_ts'] : (int) $state['reference_time'];
		$per_tick = self::orders_per_tick();

		$tie_headroom = 0;
		if ( null !== $state['cursor_id'] ) {
			// Same 'status' filter as the main batch query just below --
			// must match, or a trashed order sitting exactly at the tie
			// timestamp would be undercounted here, reintroducing the
			// exact "+1 headroom silently starves this query" bug this
			// file's own docblock already documents (just for a different
			// missed filter).
			$tied_at_cursor = wc_get_orders( array(
				'limit'        => -1,
				'return'       => 'ids',
				'type'         => 'shop_order',
				'status'       => self::discoverable_order_statuses(),
				'date_created' => (int) $state['cursor_ts'] . '...' . (int) $state['cursor_ts'],
			) );
			$tie_headroom = is_array( $tied_at_cursor ) ? count( $tied_at_cursor ) : 0;
		}

		// 'type' => 'shop_order': see count_orders_in_window()'s own
		// docblock -- without this, a page composed entirely of refund
		// rows fails every `instanceof WC_Order` check below, returns an
		// empty $batch, and is misread by run_tick() as "window
		// exhausted", finalizing the job with real orders never sent.
		// 'status' => discoverable_order_statuses(): see that method's own
		// docblock -- includes 'trash' so a trashed order's failed dispatch
		// can actually be recovered by this same machinery.
		$orders = wc_get_orders( array(
			'limit'        => $per_tick + $tie_headroom + 1,
			'orderby'      => array( 'date' => 'DESC', 'ID' => 'DESC' ),
			'return'       => 'objects',
			'type'         => 'shop_order',
			'status'       => self::discoverable_order_statuses(),
			'date_created' => (int) $state['window_start'] . '...' . $upper,
		) );

		$batch = array();
		foreach ( (array) $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$created  = $order->get_date_created();
			$order_ts = $created ? $created->getTimestamp() : 0;
			$order_id = $order->get_id();

			if ( null !== $state['cursor_id'] ) {
				if ( $order_ts > (int) $state['cursor_ts'] ) {
					continue; // defensive: outside the requested upper bound
				}
				if ( $order_ts === (int) $state['cursor_ts'] && $order_id >= (int) $state['cursor_id'] ) {
					continue; // already processed in an earlier tick (same-instant tie)
				}
			}

			$batch[] = $order;
			if ( count( $batch ) >= $per_tick ) {
				break;
			}
		}

		return $batch;
	}

	/**
	 * Reuses AICC_Orders::build_order_payload() as-is -- the SAME payload
	 * shape live sync sends, so the Backend's canonical upsert boundary
	 * never has to reconcile two different order-payload contracts. Only
	 * `store_id` is stripped per-order (the batch payload nests every
	 * order under one shared top-level store_id).
	 */
	private static function send_batch( $store_id, array $orders ) {
		$payload_orders = array();
		foreach ( $orders as $order ) {
			$payload = AICC_Minimiser::final_order_body( AICC_Orders::build_order_payload( $order ) ); // final outbound boundary: no optional id, whatever the filter says
			unset( $payload['store_id'] );
			$payload_orders[] = $payload;
		}

		$result = self::send_to_backend( 'POST', '/v1/orders/backfill-batch', array(
			'store_id' => $store_id,
			'orders'   => $payload_orders,
		), true );

		if ( ! $result['ok'] ) {
			return null;
		}

		$data = json_decode( $result['body'], true );
		return is_array( $data ) ? $data : null;
	}

	// -------------------------------------------------------------------------
	// Lock / lease (control requirement: two concurrent Action Scheduler
	// workers must not corrupt progress)
	// -------------------------------------------------------------------------

	/**
	 * `add_option()` is WordPress's own atomic test-and-set primitive here
	 * -- backed by wp_options' real UNIQUE KEY option_name constraint, the
	 * exact same precedent AICC_Onboarding::try_claim_celebration_of_first_activity()
	 * already established in this codebase. The one addition needed for a
	 * LEASE (not just a one-time claim) is staleness self-healing: if the
	 * existing row's lease has expired, a later worker may take it over.
	 * That takeover step is a plain update_option(), not a second atomic
	 * primitive -- WordPress core exposes no compare-and-swap over
	 * wp_options, so there is a real, bounded residual race (two workers
	 * both observing an expired lease and both writing a new one). Left
	 * unresolved deliberately rather than over-engineered: the cost of
	 * losing that race is "one extra tick's batch gets sent twice," which
	 * `_upsert_order()`'s own idempotency (and, for date_modified-carrying
	 * payloads, its freshness-safety) already absorbs correctly. This
	 * mirrors the Backend's own RecommendationBuildJob worker_epoch
	 * fencing in spirit -- self-heal over a stale lease rather than require
	 * manual intervention -- implemented with WordPress's more limited
	 * primitives.
	 */
	private static function try_acquire_lock( $store_id ) {
		$lock_key    = self::option_name( self::LOCK_OPTION, $store_id );
		$now         = time();
		$lease_until = $now + self::LOCK_LEASE_SECONDS;

		if ( add_option( $lock_key, $lease_until, '', false ) ) {
			return true;
		}

		$current = get_option( $lock_key );
		if ( false !== $current && (int) $current < $now ) {
			update_option( $lock_key, $lease_until, false );
			return true;
		}

		return false;
	}

	private static function release_lock( $store_id ) {
		delete_option( self::option_name( self::LOCK_OPTION, $store_id ) );
	}

	// -------------------------------------------------------------------------
	// Action Scheduler wiring
	// -------------------------------------------------------------------------

	/**
	 * Self-perpetuating single-shot chain (not a permanent recurring
	 * schedule like AICC_Recommendation_Cache's 15-minute heartbeat):
	 * this feature is usually IDLE (most stores are not mid-backfill most
	 * of the time), so there is no reason for it to keep ticking in the
	 * background when there is no active run -- each tick schedules the
	 * next one only while `status === 'running'`.
	 */
	private static function schedule_next_tick( $delay_seconds = null ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return; // Action Scheduler unavailable -- fail soft, never fatal.
		}
		// Test-only escape hatch (found necessary while building this
		// feature's own interruption/resume E2E evidence): Action
		// Scheduler's async dispatch triggers a real loopback HTTP request
		// that can start processing the newly-enqueued tick before a test
		// script's own next line runs, making manual step-by-step tick
		// control racy. Defaults true (real behavior unchanged); a
		// deliberate test aid can filter this to false to drive run_tick()
		// deterministically one call at a time.
		if ( ! apply_filters( 'aicc_historical_backfill_auto_reschedule', true ) ) {
			return;
		}
		if ( null === $delay_seconds ) {
			$delay_seconds = self::current_retry_backoff_seconds();
		}
		if ( 0 === $delay_seconds ) {
			as_enqueue_async_action( self::TICK_HOOK, array(), 'ai-commerce-copilot' );
		} else {
			as_schedule_single_action( time() + $delay_seconds, self::TICK_HOOK, array(), 'ai-commerce-copilot' );
		}
	}

	private static function current_retry_backoff_seconds() {
		$store_id = AICC_API_Client::get_store_id();
		$state    = self::get_state( $store_id );
		$failures = max( 0, (int) ( $state['consecutive_tick_failures'] ?? 0 ) );
		if ( 0 === $failures ) {
			return 0;
		}
		$idx = min( $failures - 1, count( self::TICK_RETRY_BACKOFF_SECONDS ) - 1 );
		return self::TICK_RETRY_BACKOFF_SECONDS[ $idx ];
	}

	// -------------------------------------------------------------------------
	// State (namespaced per-store option, AICC_Onboarding's option_name() pattern)
	// -------------------------------------------------------------------------

	private static function option_name( $base, $store_id ) {
		return $base . '_' . $store_id;
	}

	private static function default_state() {
		return array(
			'status'                    => 'idle',
			'reference_time'            => null,
			'window_start'              => null,
			'cursor_ts'                 => null,
			'cursor_id'                 => null,
			'discovered'                => 0,
			'processed'                 => 0,
			'succeeded'                 => 0,
			'failed'                    => 0,
			'started_at'                => null,
			'updated_at'                => null,
			'completed_at'              => null,
			'last_error'                => null,
			'consecutive_tick_failures' => 0,
			'finalize_pairs_calculated' => null,
		);
	}

	private static function get_state( $store_id ) {
		if ( ! $store_id ) {
			return self::default_state();
		}
		$raw = get_option( self::option_name( self::STATE_OPTION, $store_id ), null );
		if ( ! is_array( $raw ) ) {
			return self::default_state();
		}
		return array_merge( self::default_state(), $raw );
	}

	private static function save_state( $store_id, array $state ) {
		update_option( self::option_name( self::STATE_OPTION, $store_id ), $state, false );
	}

	/**
	 * Shape returned to the admin UI (AJAX) — adds a derived percentage,
	 * never exposes internal-only bookkeeping the UI has no use for.
	 */
	private static function public_state( array $state ) {
		$discovered = (int) $state['discovered'];
		$processed  = (int) $state['processed'];
		$percent    = 0;
		if ( 'completed' === $state['status'] ) {
			$percent = 100;
		} elseif ( $discovered > 0 ) {
			$percent = (int) min( 100, round( ( $processed / $discovered ) * 100 ) );
		}

		return array(
			'status'                => $state['status'],
			'discovered'            => $discovered,
			'processed'             => $processed,
			'succeeded'             => (int) $state['succeeded'],
			'failed'                => (int) $state['failed'],
			'percent'               => $percent,
			'started_at'            => $state['started_at'],
			'updated_at'            => $state['updated_at'],
			'completed_at'          => $state['completed_at'],
			'last_error'            => $state['last_error'],
			'window_months'         => (int) apply_filters( 'aicc_historical_backfill_window_months', self::DEFAULT_WINDOW_MONTHS ),
			'choice'                => self::get_choice()['choice'],
		);
	}

	// -------------------------------------------------------------------------
	// HTTP — blocking (this job needs to inspect every response), mirrors
	// AICC_Catalog::send_to_backend() exactly.
	// -------------------------------------------------------------------------

	private static function send_to_backend( $method, $path, $body = null, $blocking = true, $timeout = 30 ) {
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'ok' => false, 'code' => 0, 'body' => 'Commercial connection required before order data is sent.' );
		}
		// Last line of defense: every historical-order request in the plugin goes
		// through this one method, and none leaves without the merchant's opt-in.
		if ( ! self::is_opted_in() ) {
			return array( 'ok' => false, 'code' => 0, 'body' => 'Order history import has not been requested by the merchant.' );
		}
		$base_url = AICC_API_Client::get_base_url();
		if ( empty( $base_url ) ) {
			return array( 'ok' => false, 'code' => 0, 'body' => 'No endpoint configured.' );
		}

		$args = array(
			'method'   => $method,
			'timeout'  => $timeout,
			'blocking' => $blocking,
			'headers'  => AICC_API_Client::get_auth_headers( array( 'Content-Type' => 'application/json' ) ),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$response = wp_remote_request( $base_url . $path, $args );

		if ( ! $blocking ) {
			return array( 'ok' => true, 'code' => 0, 'body' => '' );
		}
		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'code' => 0, 'body' => $response->get_error_message() );
		}

		$code  = (int) wp_remote_retrieve_response_code( $response );
		$rbody = wp_remote_retrieve_body( $response );

		return array(
			'ok'   => $code >= 200 && $code < 300,
			'code' => $code,
			'body' => $rbody,
		);
	}
}
