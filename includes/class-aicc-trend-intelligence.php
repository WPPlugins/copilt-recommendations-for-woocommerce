<?php
defined( 'ABSPATH' ) || exit;

/**
 * PR4a -- Trend Intelligence Dashboard Foundation (2026-08-13).
 * PR4b -- Authoritative Dashboard Data Integration (2026-08-27), stacked on
 * PR4a, integrating Backend PR3.5's new read APIs
 * (`GET /v2/trend-intelligence/queries`, `GET .../watchlist`,
 * `GET .../dashboard/market-pulse`) and the authoritative
 * `is_watched`/`watchlist_item_id` fields PR3.5 added to `ProductIdeaResponse`.
 *
 * Audit finding (2026-08-20, PR4a): this is NOT the complete original RFC
 * PR4 (docs/trend-intelligence-integration-rfc.md §18: "Dashboard Market
 * Pulse widget (§5), Trend Explorer (§6), watchlist UI and refresh wiring,
 * catalog-matching UI, and their tests"). PR4a was a narrower foundation
 * slice covering only what PR2.5's actual Backend API could honestly
 * support at the time. PR4b (this round) closes most of PR4a's own
 * documented gaps now that Backend PR3.5 exists: a market-wide trending
 * list, a catalog-wide trending-product list, a products-to-review
 * aggregation, and an authoritative watchlist listing/state endpoint were
 * all previously deferred -- of these, everything except the true
 * market-wide list is now implemented (see render_market_pulse_section()'s
 * own doc-comment for the exact, corrected scope). Comparison mode,
 * related-trend discovery, and an Ask-Reco dashboard follow-up handoff
 * remain fully deferred -- see render_scope_notice() below.
 * See docs/trend-intelligence-plugin-pr4a-final-report.md for PR4a's own
 * scope reasoning, and the Backend PR3.5 worktree's
 * docs/trend-intelligence-plugin-pr4b-migration-notes.md (read-only
 * reference) for the exact migration plan this PR4b implements.
 * See docs/trend-intelligence-integration-rfc.md §5/§6 (Backend PR2.5
 * worktree, read-only reference) for the full design; this class implements
 * the Plugin-side slice only -- every fact this class surfaces comes from
 * AICC_Settings' own Trend Intelligence fetch functions (which call ONLY
 * the AICC Backend's own API, never TrendPulse directly, exactly like
 * AICC_Reco's own PR3 slice already does). The name "TrendPulse" never
 * appears anywhere in this file or in any merchant-facing string it
 * produces.
 *
 * PR5b -- Catalog Radar Controls & Progress (stacked on PR4b), integrating
 * Backend PR5a's `POST /v2/trend-intelligence/jobs/catalog-radar-scan` and
 * the same, now-extended `GET /v2/trend-intelligence/jobs/{job_id}` the
 * watchlist job above already uses. Provides EXACTLY: an explicit manual
 * scan enqueue (render_catalog_radar_section()), explicit status/progress
 * viewing on demand (render_catalog_radar_status_panel(), populated ONLY by
 * an explicit "Check status" click -- never polled), and an extended,
 * persisted-only catalog-match coverage sentence on the existing Market
 * Pulse view (render_market_pulse_coverage_note()). Does NOT provide, and
 * no string anywhere in this class's own output claims: automatic scanning,
 * scheduled monitoring, live market scanning, full-market discovery,
 * complete/unbounded catalog scanning, or comparison/related-trend
 * discovery. Same Pattern B (plain nonce'd POST form + this one
 * admin_init dispatcher) as the watchlist job -- no new JS file, no AJAX,
 * no polling loop, no schedule of any kind was added for this slice.
 *
 * Architecture, deliberately mirroring existing conventions rather than
 * inventing new ones (see docs/trend-intelligence-plugin-pr3-final-report.md's
 * own precedent-reuse discipline):
 *   - Own dedicated feature class (matches AICC_Catalog's own
 *     self-contained admin_enqueue_scripts()/wp_ajax_* pattern), not more
 *     methods bolted onto the already very large AICC_Settings.
 *   - Rendered as one more section appended to the SAME single dashboard
 *     page (this Plugin has no tabs/submenu-page precedent at all --
 *     confirmed by direct inspection) -- render_dashboard_section() is
 *     called from AICC_Settings::render_page()'s own existing tail, exactly
 *     where render_merchant_overrides()/render_scoring_config() already are.
 *   - Two action patterns, matching the two that already coexist on this
 *     page: real `wp_ajax_` (async, JS-driven, no page reload) for the
 *     Trend Explorer's own interactive query/refresh/save-idea flow
 *     (mirrors AICC_Catalog::ajax_preview_recommendations()); a plain
 *     `admin_init` GET/POST-link dispatcher + redirect + one-shot transient
 *     notice for Product Idea lifecycle actions and the watchlist job
 *     trigger (mirrors AICC_Settings::handle_admin_actions()/
 *     render_merchant_overrides()'s own "Remove override" links). This
 *     class registers its OWN admin_init dispatcher (its own query-param
 *     name, its own notice-transient key) rather than adding entries to
 *     AICC_Settings::handle_admin_actions()'s maps -- zero risk to that
 *     existing, security-critical dispatcher, and zero unrelated diff
 *     inside class-aicc-settings.php beyond the one new render call site.
 *   - Capability: manage_woocommerce throughout, matching this exact
 *     feature family's own existing precedent (Ask Reco, Sync Products,
 *     Recalculate Attribution/Product Pairs, Merchant Overrides) -- every
 *     action here is a safe, bounded, store-scoped read or a Backend-side
 *     recalculation/lifecycle change, never a credentials/identity mutation.
 *   - Localization: standard WordPress gettext (__()/esc_html__()), NOT
 *     AICC_Reco's own deliberate per-message bilingual bypass -- this is a
 *     server-rendered admin page tied to the site's own configured locale,
 *     the same as every other Dashboard section on this page (confirmed by
 *     direct inspection of class-aicc-settings.php).
 *   - Every Backend-derived string is escaped with esc_html()/esc_attr()/
 *     esc_url() at render time -- the OPPOSITE discipline from AICC_Reco's
 *     JSON-API responses (which correctly use zero escaping, since escaping
 *     a JSON payload would be wrong): this class emits raw admin-page HTML
 *     directly, so every dynamic value MUST be escaped here.
 *   - Feature-gated on AICC_Settings::is_trend_intelligence_enabled()
 *     (default false, no admin UI toggle -- matches this exact feature's
 *     own already-established kill-switch convention from PR3) at every
 *     layer: the render entry point does not output anything when
 *     disabled, AND every action handler independently re-checks the flag
 *     (defense-in-depth, matching the PR3 audit round's own established
 *     practice) before doing any Backend-derived work.
 *   - No schedule, cron, Action Scheduler job, or polling loop is
 *     registered anywhere in this file. The watchlist-refresh job is
 *     enqueued ONLY on an explicit merchant button click; its status is
 *     checked ONLY on an explicit merchant "Check status" click. Nothing
 *     here ever re-fires itself.
 */
class AICC_Trend_Intelligence {

	/** Shared admin nonce namespace -- same one AICC_Reco/AICC_Catalog already use for this page, not a second one invented here. */
	const NONCE_ACTION = 'aicc_admin_nonce';

	// Product Idea lifecycle + watchlist-job admin_init actions. Deliberately
	// a DIFFERENT query-param name (`aicc_trend_action`) from AICC_Settings'
	// own `aicc_action` dispatcher -- see this class's own doc-comment above.
	const QUERY_PARAM = 'aicc_trend_action';
	const NONCE_PARAM = 'aicc_trend_nonce';

	const TRANSITION_ACTION         = 'idea_transition';
	const TRANSITION_NONCE_ACTION   = 'aicc_trend_idea_transition';
	const REFRESH_IDEA_ACTION       = 'idea_refresh';
	const REFRESH_IDEA_NONCE_ACTION = 'aicc_trend_idea_refresh';
	const WATCH_ACTION              = 'idea_watch';
	const WATCH_NONCE_ACTION        = 'aicc_trend_idea_watch';
	const UNWATCH_ACTION            = 'idea_unwatch';
	const UNWATCH_NONCE_ACTION      = 'aicc_trend_idea_unwatch';
	const ENQUEUE_JOB_ACTION        = 'watchlist_refresh_enqueue';
	const ENQUEUE_JOB_NONCE_ACTION  = 'aicc_trend_watchlist_refresh_enqueue';
	const CHECK_JOB_ACTION          = 'job_status_check';
	const CHECK_JOB_NONCE_ACTION    = 'aicc_trend_job_status_check';

	// PR5b (Catalog Radar Controls & Progress) -- two MORE admin_init
	// actions, own dedicated nonce actions each (never shared/reused across
	// actions, matching every other pair above -- see
	// handle_admin_actions()'s own "pairwise distinct nonce actions" test
	// coverage precedent).
	const CATALOG_RADAR_ENQUEUE_ACTION       = 'catalog_radar_scan_enqueue';
	const CATALOG_RADAR_ENQUEUE_NONCE_ACTION = 'aicc_trend_catalog_radar_scan_enqueue';
	const CATALOG_RADAR_CHECK_ACTION         = 'catalog_radar_job_status_check';
	const CATALOG_RADAR_CHECK_NONCE_ACTION   = 'aicc_trend_catalog_radar_job_status_check';

	/**
	 * LEGACY, ORPHANED as of PR4b (2026-08-27) -- no longer read or written
	 * anywhere in this class. Retained ONLY as a documented pointer so a
	 * future, explicit cleanup PR can reference the exact option key by
	 * name; this constant's mere presence performs no action and reads/
	 * writes nothing. Deliberately NOT auto-deleted here: removing an
	 * existing install's stored `wp_options` row is a data-cleanup decision
	 * this PR was explicitly told not to make unilaterally (a `delete_option()`
	 * call would need its own explicit documentation and test coverage,
	 * neither of which is in scope for this round).
	 *
	 * What it used to do (PR4a, superseded): stored `{ idea_id =>
	 * 'watched'|'unwatched' }`, the LAST action a merchant successfully
	 * took through this Dashboard -- Plugin-side history, never
	 * authoritative Backend state, because PR4a's Backend (PR2.5) exposed
	 * no `is_watched` field at all. Backend PR3.5 added
	 * `ProductIdeaResponse.is_watched`/`watchlist_item_id` (authoritative,
	 * server-computed, reflects EVERY surface that can watch/un-watch an
	 * idea, not just this Dashboard) -- render_idea_row() now reads that
	 * field directly instead, and run_idea_watch()/run_idea_unwatch() no
	 * longer write to this option at all.
	 */
	const LAST_ACTIONS_OPTION = 'aicc_trend_last_dashboard_actions';

	/** Per-user, matching AICC_Settings::notice_transient_key()'s own exact convention -- a different key namespace so the two notice systems never collide. */
	const NOTICE_TRANSIENT_PREFIX   = 'aicc_trend_admin_notice_';
	const LAST_JOB_TRANSIENT_PREFIX = 'aicc_trend_last_job_';

	// PR5b -- own, SEPARATE transient namespace from LAST_JOB_TRANSIENT_PREFIX
	// above (which is the watchlist-refresh job's own last-id, unrelated to
	// this one). LAST_CATALOG_RADAR_STATUS_TRANSIENT_PREFIX caches the small,
	// curated snapshot from the most recent explicit "Check status" click
	// ONLY -- never fetched by any render call itself (see
	// render_catalog_radar_status_panel()'s own doc-comment): this is what
	// makes "status checking occurs only on explicit action, never polled"
	// a structural guarantee, not merely a convention this file happens to
	// follow.
	const LAST_CATALOG_RADAR_JOB_TRANSIENT_PREFIX    = 'aicc_trend_last_cr_job_';
	const LAST_CATALOG_RADAR_STATUS_TRANSIENT_PREFIX = 'aicc_trend_last_cr_status_';

	/** Small, curated, honestly-labeled geo/timeframe option sets -- see this class's own render_trend_explorer() doc-comment for why trend_type has no selector at all. */
	const GEO_OPTIONS = array( 'US', 'GB', 'CA', 'AU', 'DE', 'FR', 'IL' );
	const TIMEFRAME_OPTIONS = array( 'today 3-m', 'today 12-m', 'today 5-y' );

	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_scripts' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_admin_actions' ) );
		add_action( 'wp_ajax_aicc_trend_query', array( __CLASS__, 'ajax_trend_query' ) );
		add_action( 'wp_ajax_aicc_trend_query_refresh', array( __CLASS__, 'ajax_trend_query_refresh' ) );
		add_action( 'wp_ajax_aicc_trend_save_idea', array( __CLASS__, 'ajax_trend_save_idea' ) );
	}

	// -------------------------------------------------------------------------
	// Admin JS (Trend Explorer's own interactive query/refresh/save flow only
	// -- every other action on this section is a plain nonce'd link/form,
	// needing no JS at all).
	// -------------------------------------------------------------------------

	public static function enqueue_admin_scripts( $hook ) {
		if ( 'toplevel_page_ai-commerce-copilot' !== $hook ) {
			return;
		}
		if ( ! AICC_Settings::is_trend_intelligence_enabled() ) {
			return;
		}

		wp_enqueue_script(
			'aicc-admin-trend-intelligence',
			AICC_PLUGIN_URL . 'assets/js/admin-trend-intelligence.js',
			array( 'jquery' ),
			AICC_VERSION,
			true
		);

		$aicc_ti_data = array(
			'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'strings' => array(
				'checking'          => __( 'Checking…', 'copilt-recommendations-for-woocommerce' ),
				'checkTrend'        => __( 'Check Market Trend', 'copilt-recommendations-for-woocommerce' ),
				'enterQuery'        => __( 'Please enter a product or category to check.', 'copilt-recommendations-for-woocommerce' ),
				'requestFailed'     => __( 'Request failed. Check your network connection and try again.', 'copilt-recommendations-for-woocommerce' ),
				'refreshing'        => __( 'Refreshing…', 'copilt-recommendations-for-woocommerce' ),
				'refresh'           => __( 'Refresh', 'copilt-recommendations-for-woocommerce' ),
				'saving'            => __( 'Saving…', 'copilt-recommendations-for-woocommerce' ),
				'saveAsIdea'        => __( 'Save as Product Idea', 'copilt-recommendations-for-woocommerce' ),
				'savedAsIdea'       => __( 'Saved as a Product Idea.', 'copilt-recommendations-for-woocommerce' ),
				'reloadToSeeIdea'   => __( 'Reload this page to see it in your Product Ideas list.', 'copilt-recommendations-for-woocommerce' ),
				'trendScoreLabel'   => __( 'Trend Score', 'copilt-recommendations-for-woocommerce' ),
				'cachedResult'      => __( 'This is a cached result from an earlier check.', 'copilt-recommendations-for-woocommerce' ),
				'freshResult'       => __( 'This was just checked now.', 'copilt-recommendations-for-woocommerce' ),
				'partialData'       => __( 'Based on limited market-source coverage for this check.', 'copilt-recommendations-for-woocommerce' ),
				'notGuarantee'      => __( 'This reflects market interest, not a guarantee of sales for your store.', 'copilt-recommendations-for-woocommerce' ),
				'noSignal'          => __( 'No market signal found for this query.', 'copilt-recommendations-for-woocommerce' ),
				'noSignalDetail'    => __( 'This can genuinely happen for a very specific or obscure query.', 'copilt-recommendations-for-woocommerce' ),
				'quotaExceeded'     => __( "You've reached the trend-check limit.", 'copilt-recommendations-for-woocommerce' ),
				'quotaDetail'       => __( 'Existing saved ideas and past results are still available.', 'copilt-recommendations-for-woocommerce' ),
				'notSetUp'          => __( 'Market trend checking is not set up for this store yet.', 'copilt-recommendations-for-woocommerce' ),
				'notEnabled'        => __( 'Market trend checking is not enabled for this store yet.', 'copilt-recommendations-for-woocommerce' ),
				'couldNotCheck'     => __( "Couldn't check market data right now. This looks like a temporary connection issue. Try again shortly.", 'copilt-recommendations-for-woocommerce' ),
				'trajectorySurging'   => __( 'rising', 'copilt-recommendations-for-woocommerce' ),
				'trajectoryStable'    => __( 'steady', 'copilt-recommendations-for-woocommerce' ),
				'trajectoryDeclining' => __( 'declining', 'copilt-recommendations-for-woocommerce' ),
				'signalStrong'        => __( 'strong signal', 'copilt-recommendations-for-woocommerce' ),
				'signalModerate'      => __( 'moderate signal', 'copilt-recommendations-for-woocommerce' ),
				'signalWeak'          => __( 'early, weak signal', 'copilt-recommendations-for-woocommerce' ),
				'sourceGoogle'        => __( 'Google search interest', 'copilt-recommendations-for-woocommerce' ),
				'sourceAmazon'        => __( 'Amazon marketplace activity', 'copilt-recommendations-for-woocommerce' ),
				'sourceSocial'        => __( 'social media engagement', 'copilt-recommendations-for-woocommerce' ),
				/* translators: %s: strongest contributing market-signal source name */
				'strongestSignal'     => __( 'Strongest contributing signal: %s', 'copilt-recommendations-for-woocommerce' ),
			),
		);
		wp_localize_script( 'aicc-admin-trend-intelligence', 'aiccTrendIntelligence', $aicc_ti_data );
	}

	// -------------------------------------------------------------------------
	// AJAX (Pattern A) -- Trend Explorer: manual query / refresh / save-as-idea.
	// Mirrors AICC_Catalog::ajax_preview_recommendations()'s exact shape.
	// -------------------------------------------------------------------------

	public static function ajax_trend_query() {
		if ( ! self::is_post_request() ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request method.', 'copilt-recommendations-for-woocommerce' ) ) );
		}
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'copilt-recommendations-for-woocommerce' ) ) );
		}
		if ( ! AICC_Settings::is_trend_intelligence_enabled() ) {
			wp_send_json_error( array( 'message' => __( 'Market trend checking is not enabled for this store yet.', 'copilt-recommendations-for-woocommerce' ) ) );
		}
		// Production 9: Trend Intelligence is a commercial feature (its lookups read the Backend too), so the store must be commercially connected.
		if ( ! AICC_Commercial_Gate::merchant_data_reads_allowed() ) {
			wp_send_json_error( array( 'message' => 'Connect your Copilt account first. Nothing is sent to Copilt until your plan is active.' ) );
		}

		$query = sanitize_text_field( wp_unslash( $_POST['query'] ?? '' ) );
		$query = trim( mb_substr( $query, 0, 200 ) );
		if ( '' === $query ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a product or category to check.', 'copilt-recommendations-for-woocommerce' ) ) );
		}

		$defaults = AICC_Settings::get_trend_query_defaults();
		$geo       = self::sanitize_geo( sanitize_text_field( wp_unslash( $_POST['geo'] ?? $defaults['geo'] ) ) );
		$timeframe = self::sanitize_timeframe( sanitize_text_field( wp_unslash( $_POST['timeframe'] ?? $defaults['timeframe'] ) ) );

		$result = AICC_Settings::fetch_trend_query( array(
			'query'      => $query,
			'geo'        => $geo,
			'timeframe'  => $timeframe,
			'trend_type' => $defaults['trend_type'],
		) );

		self::send_trend_query_result( $result, $query );
	}

	public static function ajax_trend_query_refresh() {
		if ( ! self::is_post_request() ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request method.', 'copilt-recommendations-for-woocommerce' ) ) );
		}
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'copilt-recommendations-for-woocommerce' ) ) );
		}
		if ( ! AICC_Settings::is_trend_intelligence_enabled() ) {
			wp_send_json_error( array( 'message' => __( 'Market trend checking is not enabled for this store yet.', 'copilt-recommendations-for-woocommerce' ) ) );
		}
		// Production 9: Trend Intelligence is a commercial feature (its lookups read the Backend too), so the store must be commercially connected.
		if ( ! AICC_Commercial_Gate::merchant_data_reads_allowed() ) {
			wp_send_json_error( array( 'message' => 'Connect your Copilt account first. Nothing is sent to Copilt until your plan is active.' ) );
		}

		$trend_query_id = sanitize_key( wp_unslash( $_POST['trend_query_id'] ?? '' ) );
		if ( ! self::is_valid_uuid( $trend_query_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Nothing to refresh yet. Run a check first.', 'copilt-recommendations-for-woocommerce' ) ) );
		}

		// Subject label is re-read fresh from the Backend's own record
		// (never trusted from the client), matching AICC_Reco's own
		// established "always re-validate via the Backend" discipline.
		$lookup  = AICC_Settings::fetch_trend_query_by_id( $trend_query_id );
		$subject = ( 'ok' === $lookup['status'] && ! empty( $lookup['data']['normalized_query'] ) )
			? (string) $lookup['data']['normalized_query']
			: '';

		$result = AICC_Settings::fetch_trend_query_refresh( $trend_query_id );
		self::send_trend_query_result( $result, $subject );
	}

	public static function ajax_trend_save_idea() {
		if ( ! self::is_post_request() ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request method.', 'copilt-recommendations-for-woocommerce' ) ) );
		}
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'copilt-recommendations-for-woocommerce' ) ) );
		}
		if ( ! AICC_Settings::is_trend_intelligence_enabled() ) {
			wp_send_json_error( array( 'message' => __( 'Market trend checking is not enabled for this store yet.', 'copilt-recommendations-for-woocommerce' ) ) );
		}
		// Production 9: Trend Intelligence is a commercial feature (its lookups read the Backend too), so the store must be commercially connected.
		if ( ! AICC_Commercial_Gate::merchant_data_reads_allowed() ) {
			wp_send_json_error( array( 'message' => 'Connect your Copilt account first. Nothing is sent to Copilt until your plan is active.' ) );
		}

		$trend_query_id = sanitize_key( wp_unslash( $_POST['trend_query_id'] ?? '' ) );
		if ( ! self::is_valid_uuid( $trend_query_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Nothing to save yet. Run a check first.', 'copilt-recommendations-for-woocommerce' ) ) );
		}

		// Same discipline as AICC_Reco's response_market_trend_save_product_idea():
		// re-fetch the query's own real, stored geo/timeframe/trend_type/
		// normalized_query fresh from the Backend rather than trusting
		// anything the client might send.
		$lookup = AICC_Settings::fetch_trend_query_by_id( $trend_query_id );
		if ( 'ok' !== $lookup['status'] ) {
			wp_send_json_error( array( 'message' => self::safe_error_message( $lookup ) ) );
		}
		$q = $lookup['data'];
		if ( empty( $q['normalized_query'] ) ) {
			wp_send_json_error( array( 'message' => __( "I don't have enough detail about that check to save it yet.", 'copilt-recommendations-for-woocommerce' ) ) );
		}

		$result = AICC_Settings::fetch_trend_product_idea_create( array(
			'name'             => (string) $q['normalized_query'],
			'normalized_query' => (string) $q['normalized_query'],
			'original_locale'  => substr( get_locale(), 0, 2 ) ?: 'en',
			'market'           => (string) $q['geo'],
			'timeframe'        => (string) $q['timeframe'],
			'trend_type'       => (string) $q['trend_type'],
		), false ); // false: this idea already has a fresh check result via $trend_query_id -- no need to re-run one.

		if ( 'ok' !== $result['status'] ) {
			wp_send_json_error( array( 'message' => self::safe_error_message( $result ) ) );
		}

		wp_send_json_success( array( 'message' => __( 'Saved as a Product Idea.', 'copilt-recommendations-for-woocommerce' ) ) );
	}

	/** Shared classify-and-respond for the two query-outcome-shaped AJAX actions above. */
	private static function send_trend_query_result( array $result, $subject ) {
		if ( 'ok' !== $result['status'] ) {
			wp_send_json_error( array(
				'status'  => $result['status'],
				'message' => self::safe_error_message( $result ),
			) );
		}

		$data = $result['data'];
		wp_send_json_success( array(
			'subject'              => $subject,
			'trend_query_id'       => isset( $data['trend_query_id'] ) ? (string) $data['trend_query_id'] : '',
			'trend_score'          => isset( $data['trend_score'] ) && null !== $data['trend_score'] ? (int) round( (float) $data['trend_score'] ) : null,
			'trajectory_code'      => $data['trajectory_code'] ?? null,
			'signal_strength_code' => $data['signal_strength_code'] ?? null,
			'dominant_source'      => $data['dominant_source'] ?? null,
			'cache_hit'            => ! empty( $data['cache_hit'] ),
			'partial_data'         => ! empty( $data['partial_data'] ),
		) );
	}

	/**
	 * Maps a classify_trend_intelligence_response() result to a fixed,
	 * hand-written, merchant-safe sentence -- mirrors AICC_Reco's own
	 * market_trend_error_response() exactly (same status/error_code
	 * vocabulary, same redaction discipline: raw error_code, debug_message,
	 * and HTTP bodies are never read here). Reused by both the AJAX
	 * handlers above and the server-rendered sections below.
	 */
	private static function safe_error_message( array $result ) {
		$status     = $result['status'] ?? 'http_error';
		$error_code = $result['error_code'] ?? '';

		if ( 'plugin_disabled' === $status ) {
			return __( 'Market trend checking is not enabled for this store yet.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( 'unconfigured' === $status
			|| ( 'application_error' === $status && in_array( $error_code, array( 'trend_intelligence_not_enabled', 'trend_manual_search_not_enabled', 'trend_watchlist_not_enabled', 'trend_dashboard_not_enabled', 'trend_pulse_not_configured', 'trend_catalog_radar_not_enabled' ), true ) )
		) {
			return __( 'Market trend checking is not set up for this store yet.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( 'application_error' === $status && 'quota_exceeded' === $error_code ) {
			return __( "You've reached the trend-check limit. Existing saved ideas and past results are still available.", 'copilt-recommendations-for-woocommerce' );
		}
		if ( 'no_usable_market_data' === $status ) {
			return __( 'No market signal found for this query. This can genuinely happen for a very specific or obscure query.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( 'upstream_failed' === $status ) {
			return __( "Couldn't check market data right now. This looks like a temporary connection issue, not a problem with your setup. Try again shortly.", 'copilt-recommendations-for-woocommerce' );
		}
		if ( 'application_error' === $status && in_array( $error_code, array( 'trend_query_not_found', 'product_idea_not_found' ), true ) ) {
			return __( "I can't find that anymore. Please run a fresh check.", 'copilt-recommendations-for-woocommerce' );
		}
		if ( 'application_error' === $status && 'job_not_found' === $error_code ) {
			// Covers both a genuinely stale/purged job id AND a
			// cross-tenant one -- the Backend itself returns the identical
			// 404 for both cases (matching every other Trend Intelligence
			// route's own tenant-scoping convention), so this Plugin
			// composes the same one, equally generic message either way,
			// never distinguishing "not yours" from "doesn't exist."
			// PR5b: genericized to "No matching job found" (was "No
			// watchlist refresh job found") -- this same message is now also
			// reached by a Catalog Radar scan job-status check
			// (run_check_catalog_radar_job_status()), for which the old,
			// watchlist-specific wording would have been actively wrong.
			return __( 'No matching job found. It may have expired. Try queuing a new one.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( 'application_error' === $status && 'refresh_not_permitted_for_status' === $error_code ) {
			return __( 'This Product Idea has already been decided and can no longer be refreshed.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( 'application_error' === $status && 'invalid_status_transition' === $error_code ) {
			return __( 'That status change is not allowed from this idea\'s current status.', 'copilt-recommendations-for-woocommerce' );
		}
		return __( "Couldn't reach the market trend service right now. This looks like a temporary connection issue. Try again shortly.", 'copilt-recommendations-for-woocommerce' );
	}

	/**
	 * Audit finding (2026-08-20): every Backend-issued Product Idea /
	 * trend-query id is a real UUID (`id: UUID` / `trend_query_id:
	 * Optional[UUID]` in the Backend's own Pydantic schemas) -- validating
	 * the SHAPE of a request-supplied id before it ever reaches a
	 * fetch_trend_*() call (which then also rawurlencode()s it into the
	 * URL path, an already-proven-safe second layer -- see
	 * tests/reco/run_trend_intelligence_dashboard_tests.php's own
	 * path-traversal regression test) is a stronger, earlier guarantee
	 * than encoding alone: a malformed id is rejected with a generic,
	 * safe error before any Backend round trip is even attempted, rather
	 * than reaching the Backend and getting a 404.
	 */
	private static function is_valid_uuid( $value ) {
		return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $value );
	}

	/** Same discipline as is_valid_uuid() above, for the Backend's own integer job ids (`job_id: int`). */
	private static function is_valid_job_id( $value ) {
		return is_numeric( $value ) && (string) (int) $value === (string) $value && (int) $value > 0;
	}

	/**
	 * Audit finding (2026-08-20): every state-changing action in this
	 * class (all 6 admin_init actions, all 3 AJAX handlers) must reject a
	 * non-POST request outright -- a GET request (e.g. a prefetched link,
	 * an image tag, a CSRF probe) must never be able to reach a mutating
	 * fetch_trend_*() call, even behind a valid nonce+capability, since a
	 * nonce alone does not prevent a browser from speculatively
	 * prefetching/following a GET link. Checked FIRST, before capability
	 * or nonce, so a wrong-method request gets the exact same generic
	 * rejection regardless of whether it would otherwise have passed
	 * those checks (minimizes what a probing request can learn).
	 */
	private static function is_post_request() {
		return 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) );
	}

	private static function sanitize_geo( $value ) {
		$value = strtoupper( sanitize_text_field( (string) $value ) );
		return in_array( $value, self::GEO_OPTIONS, true ) ? $value : self::GEO_OPTIONS[0];
	}

	private static function sanitize_timeframe( $value ) {
		$value = sanitize_text_field( (string) $value );
		return in_array( $value, self::TIMEFRAME_OPTIONS, true ) ? $value : self::TIMEFRAME_OPTIONS[0];
	}

	// -------------------------------------------------------------------------
	// admin_init dispatcher (Pattern B) -- Product Idea lifecycle + watchlist
	// job trigger/status-check. Own query-param name/notice-transient key --
	// see this class's own doc-comment for why this is a SEPARATE dispatcher
	// from AICC_Settings::handle_admin_actions() rather than added to it.
	// -------------------------------------------------------------------------

	public static function handle_admin_actions() {
		$received_action = isset( $_REQUEST[ self::QUERY_PARAM ] ) && is_string( $_REQUEST[ self::QUERY_PARAM ] )
			? sanitize_key( wp_unslash( $_REQUEST[ self::QUERY_PARAM ] ) )
			: '';

		$action_nonces = array(
			self::TRANSITION_ACTION  => self::TRANSITION_NONCE_ACTION,
			self::REFRESH_IDEA_ACTION => self::REFRESH_IDEA_NONCE_ACTION,
			self::WATCH_ACTION        => self::WATCH_NONCE_ACTION,
			self::UNWATCH_ACTION      => self::UNWATCH_NONCE_ACTION,
			self::ENQUEUE_JOB_ACTION  => self::ENQUEUE_JOB_NONCE_ACTION,
			self::CHECK_JOB_ACTION    => self::CHECK_JOB_NONCE_ACTION,
			self::CATALOG_RADAR_ENQUEUE_ACTION => self::CATALOG_RADAR_ENQUEUE_NONCE_ACTION,
			self::CATALOG_RADAR_CHECK_ACTION   => self::CATALOG_RADAR_CHECK_NONCE_ACTION,
		);

		if ( ! isset( $action_nonces[ $received_action ] ) ) {
			return;
		}

		// Audit finding (2026-08-20): checked FIRST, before capability or
		// nonce -- see is_post_request()'s own doc-comment for why. A GET
		// request for a recognized action (e.g. a crafted link, a browser
		// prefetch, an <img> probe) is rejected outright, even with a
		// theoretically-valid nonce+capability, since GET requests are
		// exactly the request shape browsers/proxies/crawlers may follow
		// or prefetch without any real user intent.
		if ( ! self::is_post_request() ) {
			wp_die(
				esc_html__( 'This action must be submitted as a form, not a link.', 'copilt-recommendations-for-woocommerce' ),
				'',
				array( 'response' => 405 )
			);
		}

		// Every action in this dispatcher is manage_woocommerce -- a safe,
		// bounded, store-scoped lifecycle/recalculation action, matching
		// this exact feature family's own established precedent (Ask Reco,
		// Sync Products, Recalculate Attribution/Product Pairs, Merchant
		// Overrides -- none require manage_options).
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die(
				esc_html__( 'You do not have permission to do this.', 'copilt-recommendations-for-woocommerce' ),
				'',
				array( 'response' => 403 )
			);
		}

		check_admin_referer( $action_nonces[ $received_action ], self::NONCE_PARAM );

		if ( ! AICC_Settings::is_trend_intelligence_enabled() ) {
			// Belt-and-suspenders: every fetch_trend_*() function below
			// already re-checks this and refuses to make any network call,
			// but bailing here first avoids even attempting the round trip.
			self::redirect_with_notice( 'error', __( 'Market trend checking is not enabled for this store yet.', 'copilt-recommendations-for-woocommerce' ) );
			return;
		}

		// Audit finding (2026-08-20): every run_*() method below now
		// RETURNS `array('type' => 'success'|'error', 'message' => string)`
		// instead of calling redirect_with_notice()+exit itself -- the
		// single call site here is the ONLY place that actually redirects.
		// This is a small, deliberate refactor purely for testability (see
		// tests/reco/run_trend_intelligence_dashboard_tests.php's own
		// top doc-comment): it lets every run_*() method's real,
		// production decision logic -- including the watch/un-watch
		// local-bookkeeping regression this audit specifically requires a
		// test for -- be exercised directly via Reflection, without ever
		// touching the one, real, uncatchable `exit` in this whole class
		// (still centralized in redirect_with_notice() below, unchanged).
		$outcome = null;
		switch ( $received_action ) {
			case self::TRANSITION_ACTION:
				$outcome = self::run_idea_transition();
				break;
			case self::REFRESH_IDEA_ACTION:
				$outcome = self::run_idea_refresh();
				break;
			case self::WATCH_ACTION:
				$outcome = self::run_idea_watch();
				break;
			case self::UNWATCH_ACTION:
				$outcome = self::run_idea_unwatch();
				break;
			case self::ENQUEUE_JOB_ACTION:
				$outcome = self::run_enqueue_watchlist_job();
				break;
			case self::CHECK_JOB_ACTION:
				$outcome = self::run_check_job_status();
				break;
			case self::CATALOG_RADAR_ENQUEUE_ACTION:
				$outcome = self::run_enqueue_catalog_radar_scan();
				break;
			case self::CATALOG_RADAR_CHECK_ACTION:
				$outcome = self::run_check_catalog_radar_job_status();
				break;
		}
		if ( null !== $outcome ) {
			self::redirect_with_notice( $outcome['type'], $outcome['message'] );
		}
	}

	private static function run_idea_transition() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- the admin-action router checks the capability and check_admin_referer() before it calls this method.
		$idea_id   = sanitize_key( wp_unslash( $_REQUEST['idea_id'] ?? '' ) );
		$new_status = sanitize_key( wp_unslash( $_REQUEST['new_status'] ?? '' ) );

		if ( ! self::is_valid_uuid( $idea_id ) || ! in_array( $new_status, AICC_Settings::trend_product_idea_statuses(), true ) ) {
			return array( 'type' => 'error', 'message' => __( 'Invalid status change request.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$result = AICC_Settings::fetch_trend_product_idea_transition( $idea_id, $new_status );
		if ( 'ok' === $result['status'] ) {
			return array( 'type' => 'success', 'message' => __( 'Product Idea status updated.', 'copilt-recommendations-for-woocommerce' ) );
		}
		return array( 'type' => 'error', 'message' => self::safe_error_message( $result ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
	}

	private static function run_idea_refresh() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- the admin-action router checks the capability and check_admin_referer() before it calls this method.
		$idea_id = sanitize_key( wp_unslash( $_REQUEST['idea_id'] ?? '' ) );
		if ( ! self::is_valid_uuid( $idea_id ) ) {
			return array( 'type' => 'error', 'message' => __( 'Nothing to refresh.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$result = AICC_Settings::fetch_trend_product_idea_refresh( $idea_id );
		if ( 'ok' === $result['status'] ) {
			return array( 'type' => 'success', 'message' => __( 'Product Idea refreshed with the latest market check.', 'copilt-recommendations-for-woocommerce' ) );
		}
		return array( 'type' => 'error', 'message' => self::safe_error_message( $result ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
	}

	private static function run_idea_watch() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- the admin-action router checks the capability and check_admin_referer() before it calls this method.
		$idea_id = sanitize_key( wp_unslash( $_REQUEST['idea_id'] ?? '' ) );
		if ( ! self::is_valid_uuid( $idea_id ) ) {
			return array( 'type' => 'error', 'message' => __( 'Nothing to watch.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$result = AICC_Settings::fetch_trend_product_idea_watch( $idea_id );
		// PR4b: no local bookkeeping write here anymore -- the redirect
		// this outcome triggers reloads the Dashboard, which re-fetches the
		// Product Idea (and its authoritative `is_watched` field) fresh
		// from the Backend. A failed call simply shows the error notice
		// below; the NEXT render still reflects whatever the Backend's own
		// state genuinely is, never an optimistic local guess.
		if ( 'ok' === $result['status'] ) {
			return array( 'type' => 'success', 'message' => __( "You're now watching this Product Idea.", 'copilt-recommendations-for-woocommerce' ) );
		}
		return array( 'type' => 'error', 'message' => self::safe_error_message( $result ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
	}

	private static function run_idea_unwatch() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- the admin-action router checks the capability and check_admin_referer() before it calls this method.
		$idea_id = sanitize_key( wp_unslash( $_REQUEST['idea_id'] ?? '' ) );
		if ( ! self::is_valid_uuid( $idea_id ) ) {
			return array( 'type' => 'error', 'message' => __( 'Nothing to un-watch.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$result = AICC_Settings::fetch_trend_product_idea_unwatch( $idea_id );
		// Same discipline as run_idea_watch() above -- see its own updated
		// doc-comment.
		if ( 'ok' === $result['status'] ) {
			return array( 'type' => 'success', 'message' => __( 'Stopped watching this Product Idea.', 'copilt-recommendations-for-woocommerce' ) );
		}
		return array( 'type' => 'error', 'message' => self::safe_error_message( $result ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
	}

	private static function run_enqueue_watchlist_job() {
		$result = AICC_Settings::fetch_trend_watchlist_refresh_enqueue();
		if ( 'ok' === $result['status'] && ! empty( $result['data']['job_id'] ) ) {
			// Duplicate-active-job (Backend's own `created: false` case,
			// returning the SAME job_id as the already-active job) is
			// handled identically to a fresh enqueue -- the transient is
			// simply (re-)written with that id, never treated as an error.
			set_transient(
				self::last_job_transient_key(),
				(string) $result['data']['job_id'],
				DAY_IN_SECONDS
			);
			return array( 'type' => 'success', 'message' => __( 'Watchlist refresh queued. Use "Check status" below once ready.', 'copilt-recommendations-for-woocommerce' ) );
		}
		return array( 'type' => 'error', 'message' => self::safe_error_message( $result ) );
	}

	private static function run_check_job_status() {
		$job_id = get_transient( self::last_job_transient_key() );
		// Defensive re-validation of a value THIS class itself generated
		// and stored (see run_enqueue_watchlist_job()) -- not user input,
		// but still validated as a real positive integer before ever
		// reaching a Backend call, matching is_valid_job_id()'s own
		// doc-comment. A stale/corrupted transient is treated identically
		// to "nothing queued yet," never a crash.
		if ( empty( $job_id ) || ! self::is_valid_job_id( $job_id ) ) {
			return array( 'type' => 'error', 'message' => __( 'No watchlist refresh has been queued yet.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$result = AICC_Settings::fetch_trend_job_status( $job_id );
		// A 404 here (job belongs to a different store, or was purged by
		// the Backend's own retention policy -- see docs/api.md's
		// `job_not_found` error code) is handled by the SAME generic,
		// bounded safe_error_message() path as every other error -- no
		// distinct "cross-tenant" message is ever composed (which would
		// itself be an information leak about WHY the id didn't resolve).
		if ( 'ok' !== $result['status'] ) {
			return array( 'type' => 'error', 'message' => self::safe_error_message( $result ) );
		}

		// Only the bounded `status`/`outcome_status` enum values are ever
		// shown -- `error_message` (a free-form, Backend-internal string)
		// is deliberately never read here, matching
		// fetch_trend_job_status()'s own doc-comment.
		$job_status = (string) ( $result['data']['status'] ?? 'queued' );
		$label      = self::job_status_label( $job_status );
		return array(
			'type'    => 'success',
			'message' => sprintf(
				/* translators: %s: job status label, e.g. "completed" */
				__( 'Watchlist refresh status: %s', 'copilt-recommendations-for-woocommerce' ),
				$label
			),
		);
	}

	private static function job_status_label( $status ) {
		$labels = array(
			'queued'    => __( 'queued', 'copilt-recommendations-for-woocommerce' ),
			'running'   => __( 'in progress', 'copilt-recommendations-for-woocommerce' ),
			'completed' => __( 'completed', 'copilt-recommendations-for-woocommerce' ),
			'failed'    => __( 'failed: try again shortly', 'copilt-recommendations-for-woocommerce' ),
			'cancelled' => __( 'cancelled', 'copilt-recommendations-for-woocommerce' ),
		);
		return $labels[ $status ] ?? __( 'unknown', 'copilt-recommendations-for-woocommerce' );
	}

	// -------------------------------------------------------------------------
	// PR5b (Catalog Radar Controls & Progress) -- manual scan enqueue +
	// explicit status/progress check. Same admin_init Pattern B as the
	// watchlist job above (plain POST form + this ONE dispatcher, no AJAX,
	// no polling, no schedule of any kind) -- see this class's own top
	// doc-comment for why this pattern was chosen over Pattern A for every
	// non-interactive action on this page.
	// -------------------------------------------------------------------------

	/**
	 * Enqueues (or reuses) a `trend_catalog_family_scan` job. Sends NO
	 * request body/parameters at all -- there is no form field anywhere in
	 * render_catalog_radar_section() for a scan bound of any kind, matching
	 * fetch_trend_catalog_radar_scan_enqueue()'s own "no caller-controlled
	 * scan limits" contract structurally, not merely by omission.
	 * Local state (the last-job-id transient) is written ONLY after the
	 * Backend has ALREADY confirmed success (`'ok' === $result['status']`)
	 * -- never optimistically before the round trip. `created` distinguishes
	 * a genuinely NEW job from the Backend reusing an already-active one
	 * (its own `uq_active_job` idempotency guarantee) -- these get
	 * DIFFERENT wording below; a reused job is never described as "a new
	 * scan started."
	 */
	private static function run_enqueue_catalog_radar_scan() {
		$result = AICC_Settings::fetch_trend_catalog_radar_scan_enqueue();
		if ( 'ok' === $result['status'] && ! empty( $result['data']['job_id'] ) && self::is_valid_job_id( $result['data']['job_id'] ) ) {
			set_transient(
				self::last_catalog_radar_job_transient_key(),
				(string) (int) $result['data']['job_id'],
				DAY_IN_SECONDS
			);
			// A fresh enqueue (or a reuse pointing at a DIFFERENT job than
			// last checked) invalidates any previously cached status
			// snapshot -- the status panel must never show a PRIOR job's
			// progress numbers against a new "Check status" click for this
			// one, even briefly.
			delete_transient( self::last_catalog_radar_status_transient_key() );

			$created = true === ( $result['data']['created'] ?? null );
			return array(
				'type'    => 'success',
				'message' => $created
					? __( 'Catalog Trend Radar scan queued. Use "Check status" below once ready.', 'copilt-recommendations-for-woocommerce' )
					: __( 'A Catalog Trend Radar scan is already in progress for this store - reusing it instead of starting a new one. Use "Check status" below to see its progress.', 'copilt-recommendations-for-woocommerce' ),
			);
		}
		return array( 'type' => 'error', 'message' => self::safe_error_message( $result ) );
	}

	/**
	 * Fetches the current status of the last-enqueued Catalog Radar job
	 * (via the SAME AICC_Settings::fetch_trend_job_status() the watchlist
	 * job already uses -- the Backend's own route is generic across job
	 * types, see that function's own updated doc-comment) and caches a
	 * small, curated, bounded snapshot for render_catalog_radar_status_panel()
	 * to display. This is the ONLY place in this Plugin that ever writes
	 * that snapshot -- it happens exactly once per explicit "Check status"
	 * click, never on a timer/page-load/AJAX poll of any kind.
	 *
	 * The cached snapshot is a hand-picked, closed set of fields --
	 * `error_message`, `attempt_count`, and every timestamp are
	 * DELIBERATELY excluded (never cached, never rendered): `error_message`
	 * is a free-form Backend-internal string (see fetch_trend_job_status()'s
	 * own doc-comment), and the others are simply not part of the bounded
	 * progress vocabulary this PR was asked to surface.
	 */
	private static function run_check_catalog_radar_job_status() {
		$job_id = get_transient( self::last_catalog_radar_job_transient_key() );
		if ( empty( $job_id ) || ! self::is_valid_job_id( $job_id ) ) {
			return array( 'type' => 'error', 'message' => __( 'No Catalog Trend Radar scan has been queued yet.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$result = AICC_Settings::fetch_trend_job_status( $job_id );
		if ( 'ok' !== $result['status'] ) {
			return array( 'type' => 'error', 'message' => self::safe_error_message( $result ) );
		}

		$data     = is_array( $result['data'] ) ? $result['data'] : array();
		$snapshot = array(
			// Audit finding (critical, post-delivery): the snapshot now
			// carries its OWN job_id -- (int) $job_id is the value THIS
			// call just validated and used for the Backend request, not
			// whatever the job-id transient might hold by the time this
			// snapshot is actually rendered. render_catalog_radar_status_panel()
			// compares this against the CURRENT job-id transient at render
			// time and refuses to show a mismatch -- see that method's own
			// doc-comment for the exact race this closes (a concurrent
			// enqueue can change the job-id transient WHILE a slower,
			// in-flight status request for the PREVIOUS job is still
			// running; without this, that request's own response could
			// still land and overwrite the status transient with a
			// snapshot for a job that is no longer the current one).
			'job_id'                     => (int) $job_id,
			'status'                     => is_string( $data['status'] ?? null ) ? $data['status'] : 'queued',
			'outcome_status'             => is_string( $data['outcome_status'] ?? null ) ? $data['outcome_status'] : null,
			'products_considered'       => self::safe_bounded_int( $data['products_considered'] ?? null ),
			'products_skipped'          => self::safe_bounded_int( $data['products_skipped'] ?? null ),
			'families_formed'           => self::safe_bounded_int( $data['families_formed'] ?? null ),
			'families_queried'          => self::safe_bounded_int( $data['families_queried'] ?? null ),
			'families_succeeded'        => self::safe_bounded_int( $data['families_succeeded'] ?? null ),
			'families_cache_hit'        => self::safe_bounded_int( $data['families_cache_hit'] ?? null ),
			'families_no_data_or_failed' => self::safe_bounded_int( $data['families_no_data_or_failed'] ?? null ),
			'families_quota_blocked'    => self::safe_bounded_int( $data['families_quota_blocked'] ?? null ),
			'products_matched'          => self::safe_bounded_int( $data['products_matched'] ?? null ),
			'bounds_reached'            => true === ( $data['bounds_reached'] ?? null ),
			'max_products_per_job'      => self::safe_bounded_int( $data['max_products_per_job'] ?? null ),
			'max_families_per_job'      => self::safe_bounded_int( $data['max_families_per_job'] ?? null ),
			'max_products_per_family'   => self::safe_bounded_int( $data['max_products_per_family'] ?? null ),
		);
		set_transient( self::last_catalog_radar_status_transient_key(), $snapshot, DAY_IN_SECONDS );

		return array(
			'type'    => 'success',
			'message' => sprintf(
				/* translators: %s: scan status label, e.g. "completed" */
				__( 'Catalog Trend Radar scan status: %s', 'copilt-recommendations-for-woocommerce' ),
				self::catalog_radar_status_label( $snapshot['status'], $snapshot['outcome_status'] )
			),
		);
	}

	/** Defensive numeric coercion for a Backend-supplied progress field -- `null` for anything not genuinely numeric, never a PHP warning or a silently-wrong 0. */
	private static function safe_bounded_int( $value ) {
		if ( is_int( $value ) || is_float( $value ) ) {
			return (int) $value;
		}
		if ( is_string( $value ) && is_numeric( $value ) ) {
			return (int) $value;
		}
		return null;
	}

	/**
	 * Honest-wording mapping (this PR's own explicit requirement): the JOB
	 * status (queued/running/completed/failed/cancelled -- the Backend's
	 * own `recommendation_build_jobs.status` enum) is the PRIMARY signal;
	 * `outcome_status` only refines what "completed" actually means, since
	 * this codebase's own convention reports a bounds-stopped or
	 * quota-stopped scan as job status "completed" too (the finer distinction
	 * lives in outcome_status, not job status -- see the Backend's own
	 * docs/api.md). Never returns anything resembling "live," "full-market,"
	 * "complete catalog coverage," or "scheduled monitoring" -- this
	 * function's own closed set of return strings is the entire vocabulary
	 * this Plugin ever uses to describe a Catalog Radar scan's state. A
	 * `job_status`/`outcome_status` value outside that known vocabulary
	 * (never a real Backend value, but never trusted blindly either) maps
	 * to a generic "status unknown"/"completed" fallback -- always a fixed
	 * string from this closed set, never the raw, unrecognized value
	 * itself.
	 */
	private static function catalog_radar_status_label( $job_status, $outcome_status ) {
		if ( 'failed' === $job_status ) {
			return __( 'failed: try again shortly', 'copilt-recommendations-for-woocommerce' );
		}
		if ( 'cancelled' === $job_status ) {
			return __( 'cancelled', 'copilt-recommendations-for-woocommerce' );
		}
		if ( 'running' === $job_status ) {
			return __( 'running', 'copilt-recommendations-for-woocommerce' );
		}
		if ( 'queued' === $job_status ) {
			return __( 'queued', 'copilt-recommendations-for-woocommerce' );
		}
		if ( 'completed' !== $job_status ) {
			// Audit finding: a genuinely unrecognized job_status (never a
			// real Backend `recommendation_build_jobs.status` value) must
			// map to an honest, generic, safe fallback -- NOT silently
			// claim "queued" for a state this Plugin doesn't actually
			// recognize. The raw value is never returned here either way.
			return __( 'status unknown', 'copilt-recommendations-for-woocommerce' );
		}
		switch ( $outcome_status ) {
			case 'bounds_reached':
				return __( 'completed: stopped at the configured scan limits', 'copilt-recommendations-for-woocommerce' );
			case 'quota_exhausted':
				return __( "completed: stopped early because this month's scan limit was reached", 'copilt-recommendations-for-woocommerce' );
			case 'trendpulse_not_configured':
			case 'live_only_required_violation':
			case 'disabled':
				return __( 'stopped: the market-trend service was not available for this scan', 'copilt-recommendations-for-woocommerce' );
			default:
				return __( 'completed', 'copilt-recommendations-for-woocommerce' );
		}
	}

	private static function last_catalog_radar_job_transient_key() {
		return self::LAST_CATALOG_RADAR_JOB_TRANSIENT_PREFIX . get_current_user_id();
	}

	private static function last_catalog_radar_status_transient_key() {
		return self::LAST_CATALOG_RADAR_STATUS_TRANSIENT_PREFIX . get_current_user_id();
	}

	private static function redirect_with_notice( $type, $message ) {
		set_transient(
			self::notice_transient_key(),
			array( 'type' => $type, 'message' => $message ),
			5 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect( admin_url( 'admin.php?page=' . AICC_Settings::MENU_SLUG . '#aicc-trend-intelligence' ) );
		exit;
	}

	private static function notice_transient_key() {
		return self::NOTICE_TRANSIENT_PREFIX . get_current_user_id();
	}

	private static function last_job_transient_key() {
		return self::LAST_JOB_TRANSIENT_PREFIX . get_current_user_id();
	}

	// -------------------------------------------------------------------------
	// Rendering -- called once from AICC_Settings::render_page()'s own tail.
	// -------------------------------------------------------------------------

	/**
	 * Entry point. Renders nothing at all when the flag is off -- matches
	 * this feature's own established "invisible until explicitly enabled"
	 * convention (no partial/broken-looking UI for a disabled feature).
	 */
	public static function render_dashboard_section() {
		if ( ! AICC_Settings::is_trend_intelligence_enabled() ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		?>
		<section class="aicc-settings-card aicc-mk-panel" id="aicc-trend-intelligence">
			<div class="aicc-settings-card__head">
				<div>
					<h2 class="aicc-settings-title"><?php esc_html_e( 'Trend Intelligence - Market Pulse', 'copilt-recommendations-for-woocommerce' ); ?></h2>
					<p class="aicc-settings-subtitle">
						<?php esc_html_e( 'Check market interest for a product or category, track ideas worth exploring, and keep an eye on the ones you\'re watching. Advisory only: nothing here changes your catalog, pricing, or listings automatically.', 'copilt-recommendations-for-woocommerce' ); ?>
					</p>
				</div>
			</div>

			<?php self::render_notice(); ?>
			<?php self::render_market_pulse_section(); ?>
			<?php self::render_trend_explorer(); ?>
			<?php self::render_product_ideas(); ?>
			<?php self::render_watchlist_section(); ?>
			<?php self::render_watchlist_job(); ?>
			<?php self::render_catalog_radar_section(); ?>
			<?php self::render_trend_query_list_section(); ?>
			<?php self::render_scope_notice(); ?>
		</section>
		<?php
	}

	private static function render_notice() {
		$notice = get_transient( self::notice_transient_key() );
		if ( false !== $notice ) {
			delete_transient( self::notice_transient_key() );
		}
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}
		$css_class = ( 'success' === ( $notice['type'] ?? '' ) ) ? 'notice-success' : 'notice-error';
		echo '<div class="notice ' . esc_attr( $css_class ) . ' is-dismissible"><p>' . esc_html( $notice['message'] ) . '</p></div>';
	}

	/**
	 * The manual query tool -- RFC §6's own "query input... results view...
	 * continuation actions (save as Product Idea, watch, ask Reco a
	 * follow-up)". Comparison mode and the "ask Reco a follow-up"
	 * continuation action are deferred -- see the final report's own Known
	 * Limitations section for why.
	 *
	 * `trend_type` has NO selector here at all (unlike geo/timeframe,
	 * which use a small curated <select>) -- the Backend's own contract
	 * (app/schemas.py's `TrendQueryCreatePayload.trend_type: str`) defines
	 * no enum/vocabulary for this field beyond its own "balanced" default;
	 * offering a dropdown with invented option values would misrepresent a
	 * real, curated choice that does not actually exist yet.
	 */
	private static function render_trend_explorer() {
		$defaults = AICC_Settings::get_trend_query_defaults();
		?>
		<div class="aicc-trend-explorer" id="aicc-trend-explorer">
			<h3 class="aicc-trend-subhead"><?php esc_html_e( 'Check a market trend', 'copilt-recommendations-for-woocommerce' ); ?></h3>
			<div class="aicc-mk-grid">
				<div class="aicc-op-field">
					<label for="aicc-trend-query"><?php esc_html_e( 'Product or category', 'copilt-recommendations-for-woocommerce' ); ?></label>
					<input type="text" id="aicc-trend-query" maxlength="200" placeholder="<?php echo esc_attr__( 'e.g. portable ice bath', 'copilt-recommendations-for-woocommerce' ); ?>" />
				</div>
				<div class="aicc-op-field">
					<label for="aicc-trend-geo"><?php esc_html_e( 'Market', 'copilt-recommendations-for-woocommerce' ); ?></label>
					<select id="aicc-trend-geo">
						<?php foreach ( self::GEO_OPTIONS as $geo ) : ?>
							<option value="<?php echo esc_attr( $geo ); ?>" <?php selected( $geo, $defaults['geo'] ); ?>><?php echo esc_html( $geo ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="aicc-op-field">
					<label for="aicc-trend-timeframe"><?php esc_html_e( 'Timeframe', 'copilt-recommendations-for-woocommerce' ); ?></label>
					<select id="aicc-trend-timeframe">
						<?php foreach ( self::TIMEFRAME_OPTIONS as $timeframe ) : ?>
							<option value="<?php echo esc_attr( $timeframe ); ?>" <?php selected( $timeframe, $defaults['timeframe'] ); ?>><?php echo esc_html( $timeframe ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
			</div>
			<div class="aicc-operation-card__actions">
				<button type="button" id="aicc-trend-query-btn" class="button button-primary aicc-op-btn"><?php esc_html_e( 'Check Market Trend', 'copilt-recommendations-for-woocommerce' ); ?></button>
			</div>
			<div id="aicc-trend-result" aria-live="polite"></div>
		</div>
		<?php
	}

	/**
	 * PR4b (2026-08-27): the full Product Ideas list with per-row lifecycle
	 * actions. The "Opportunities outside catalog" subsection this used to
	 * compute client-side (a `array_filter()` over this same list) has
	 * moved to render_market_pulse_section() -- Backend PR3.5's own
	 * `GET .../dashboard/market-pulse` now computes the IDENTICAL filter
	 * server-side (`opportunities_outside_catalog`), so keeping a second,
	 * separately-computed copy here would be redundant, not merely
	 * unnecessary (see the Backend's own migration notes: "a
	 * behavior-preserving migration, not a redefinition").
	 */
	private static function render_product_ideas() {
		$result = AICC_Settings::fetch_trend_product_idea_list();

		echo '<div class="aicc-trend-ideas" id="aicc-trend-ideas">';
		echo '<h3 class="aicc-trend-subhead">' . esc_html__( 'Product Ideas', 'copilt-recommendations-for-woocommerce' ) . '</h3>';

		if ( 'ok' !== $result['status'] ) {
			self::render_status_empty_state( $result, __( 'Product Ideas', 'copilt-recommendations-for-woocommerce' ) );
			echo '</div>';
			return;
		}

		$ideas = is_array( $result['data']['product_ideas'] ?? null ) ? $result['data']['product_ideas'] : array();
		if ( empty( $ideas ) ) {
			echo '<p class="aicc-op-helper">' . esc_html__( 'No Product Ideas saved yet. Check a market trend above and save it to start tracking.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			echo '</div>';
			return;
		}

		self::render_idea_rows( array_filter( $ideas, 'is_array' ) );

		echo '</div>';
	}

	private static function render_idea_rows( array $ideas ) {
		echo '<div class="aicc-override-list aicc-trend-idea-list">';
		foreach ( $ideas as $idea ) {
			self::render_idea_row( $idea );
		}
		echo '</div>';
	}

	/**
	 * PR4b (2026-08-27): `$idea['is_watched']`/`$idea['watchlist_item_id']`
	 * are Backend PR3.5's own AUTHORITATIVE watch-state fields -- computed
	 * server-side from the real, current `TrendWatchlistItem` row (or lack
	 * of one), reflecting a watch/un-watch made through ANY surface, not
	 * just this Dashboard. `is_watched` is read as-is, strictly as a
	 * boolean -- it is never inferred from `watchlist_item_id` merely being
	 * non-null (a past, now-inactive watch still carries a non-null
	 * `watchlist_item_id`, per the Backend's own documented contract: "an
	 * inactive historical item may still have watchlist_item_id" -- exactly
	 * why `is_watched` exists as its own separate, authoritative field
	 * rather than this Plugin trying to derive one). Since this is now a
	 * real, verifiable fact, the Watch/Unwatch buttons are rendered
	 * CONDITIONALLY again (PR4a's own "always show both, since we can't
	 * tell which is correct" workaround is retired) -- see this class's own
	 * top doc-comment / the Backend's migration notes §2 for the full
	 * rationale.
	 */
	private static function render_idea_row( array $idea ) {
		$idea_id    = (string) ( $idea['id'] ?? '' );
		$name       = (string) ( $idea['name'] ?? '' );
		$status     = (string) ( $idea['status'] ?? 'considering' );
		$trend_score = isset( $idea['latest_trend_score'] ) && null !== $idea['latest_trend_score'] ? (int) round( (float) $idea['latest_trend_score'] ) : null;
		$trajectory  = $idea['latest_trajectory_code'] ?? null;
		$signal      = $idea['latest_signal_strength_code'] ?? null;
		$alignment   = $idea['query_alignment_type'] ?? null;
		$last_checked = ! empty( $idea['last_checked_at'] ) ? self::format_date( $idea['last_checked_at'] ) : '';
		$is_terminal  = in_array( $status, array( 'added_to_catalog', 'rejected', 'archived' ), true );
		// Strict boolean read -- never inferred from watchlist_item_id.
		$is_watched   = true === ( $idea['is_watched'] ?? false );

		echo '<div class="aicc-override-row aicc-trend-idea-row">';
		echo '<span class="aicc-status-badge aicc-status-badge--' . esc_attr( self::idea_status_badge_tone( $status ) ) . '">' . esc_html( self::idea_status_label( $status ) ) . '</span>';

		echo '<span class="aicc-override-row__desc">';
		echo '<strong>' . esc_html( $name ) . '</strong>';
		if ( null !== $trend_score ) {
			echo ' &middot; ' . esc_html(
				sprintf(
					/* translators: 1: numeric trend score out of 100, 2: trajectory label, 3: signal-strength label */
					__( 'Score %1$d/100, %2$s, %3$s', 'copilt-recommendations-for-woocommerce' ),
					$trend_score,
					self::trajectory_label( $trajectory ),
					self::signal_label( $signal )
				)
			);
		}
		if ( $alignment ) {
			echo '<br /><span class="aicc-op-helper">' . esc_html( self::alignment_wording( $alignment ) ) . '</span>';
		}
		if ( '' !== $last_checked ) {
			echo '<br /><span class="aicc-op-helper">' . esc_html(
				sprintf(
					/* translators: %s: formatted date/time this idea's trend was last checked */
					__( 'Last checked: %s', 'copilt-recommendations-for-woocommerce' ),
					$last_checked
				)
			) . '</span>';
		}
		if ( ! empty( $idea['merchant_note'] ) ) {
			echo '<br /><span class="aicc-op-helper">' . esc_html( (string) $idea['merchant_note'] ) . '</span>';
		}
		if ( $is_watched ) {
			echo '<br /><span class="aicc-status-badge aicc-status-badge--green">' . esc_html__( 'Watched', 'copilt-recommendations-for-woocommerce' ) . '</span>';
		}
		echo '</span>';

		echo '<span class="aicc-trend-idea-actions">';

		if ( ! $is_terminal ) {
			self::render_idea_action_form( self::REFRESH_IDEA_ACTION, self::REFRESH_IDEA_NONCE_ACTION, $idea_id, __( 'Refresh', 'copilt-recommendations-for-woocommerce' ) );
			if ( $is_watched ) {
				self::render_idea_action_form( self::UNWATCH_ACTION, self::UNWATCH_NONCE_ACTION, $idea_id, __( 'Unwatch', 'copilt-recommendations-for-woocommerce' ) );
			} else {
				self::render_idea_action_form( self::WATCH_ACTION, self::WATCH_NONCE_ACTION, $idea_id, __( 'Watch', 'copilt-recommendations-for-woocommerce' ) );
			}

			$valid_next = AICC_Settings::trend_product_idea_valid_transitions( $status );
			if ( ! empty( $valid_next ) ) {
				$transition_url = admin_url( 'admin.php?page=' . AICC_Settings::MENU_SLUG );
				echo '<form method="post" action="' . esc_url( $transition_url ) . '" class="aicc-trend-transition-form">';
				echo '<input type="hidden" name="' . esc_attr( self::QUERY_PARAM ) . '" value="' . esc_attr( self::TRANSITION_ACTION ) . '" />';
				echo '<input type="hidden" name="idea_id" value="' . esc_attr( $idea_id ) . '" />';
				wp_nonce_field( self::TRANSITION_NONCE_ACTION, self::NONCE_PARAM );
				echo '<select name="new_status">';
				foreach ( $valid_next as $next_status ) {
					echo '<option value="' . esc_attr( $next_status ) . '">' . esc_html( self::idea_status_label( $next_status ) ) . '</option>';
				}
				echo '</select> ';
				echo '<button type="submit" class="button button-secondary aicc-op-btn aicc-op-btn--secondary">' . esc_html__( 'Move', 'copilt-recommendations-for-woocommerce' ) . '</button>';
				echo '</form>';
			}
		}

		echo '</span>';
		echo '</div>';
	}

	/**
	 * Audit finding (2026-08-20): every per-row lifecycle action is now a
	 * small POST form (never a GET link) -- a GET request, even carrying a
	 * theoretically-valid nonce, must never be able to trigger a state
	 * change (browsers/proxies/crawlers may follow or prefetch a GET link
	 * without real user intent; see handle_admin_actions()'s own
	 * is_post_request() gate, which independently enforces this
	 * server-side regardless of how the request was built).
	 */
	private static function render_idea_action_form( $action, $nonce_action, $idea_id, $label ) {
		$url = admin_url( 'admin.php?page=' . AICC_Settings::MENU_SLUG );
		echo '<form method="post" action="' . esc_url( $url ) . '" class="aicc-trend-action-form">';
		echo '<input type="hidden" name="' . esc_attr( self::QUERY_PARAM ) . '" value="' . esc_attr( $action ) . '" />';
		echo '<input type="hidden" name="idea_id" value="' . esc_attr( $idea_id ) . '" />';
		wp_nonce_field( $nonce_action, self::NONCE_PARAM );
		echo '<button type="submit" class="button button-secondary aicc-op-btn aicc-op-btn--secondary">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * PR4b (2026-08-27) update: the Backend-side limitation this doc-comment
	 * (and the merchant-facing copy below) used to disclose -- that
	 * `TrendWatchlistRefreshProcessor` only refreshed `trend_query_id`-backed
	 * watchlist items, silently skipping Product-Idea-backed ones -- is
	 * FIXED as of Backend PR3.5 (its own migration notes: "The Plugin's own
	 * UI copy disclosing this limitation should be removed in PR4b -- it is
	 * no longer true"). Both are updated accordingly below.
	 */
	private static function render_watchlist_job() {
		$last_job_id = get_transient( self::last_job_transient_key() );
		?>
		<div class="aicc-trend-watchlist" id="aicc-trend-watchlist">
			<h3 class="aicc-trend-subhead"><?php esc_html_e( 'Watchlist refresh', 'copilt-recommendations-for-woocommerce' ); ?></h3>
			<p class="aicc-op-helper">
				<?php esc_html_e( 'Re-checks every trend you are watching in the background - both directly-watched trends and ones you are tracking through a saved Product Idea.', 'copilt-recommendations-for-woocommerce' ); ?>
			</p>
			<div class="aicc-operation-card__actions">
				<?php
				// Audit finding (2026-08-20): POST forms, not GET links --
				// same is_post_request() rationale as render_idea_action_form().
				$dashboard_url = admin_url( 'admin.php?page=' . AICC_Settings::MENU_SLUG );
				?>
				<form method="post" action="<?php echo esc_url( $dashboard_url ); ?>" class="aicc-trend-action-form">
					<input type="hidden" name="<?php echo esc_attr( self::QUERY_PARAM ); ?>" value="<?php echo esc_attr( self::ENQUEUE_JOB_ACTION ); ?>" />
					<?php wp_nonce_field( self::ENQUEUE_JOB_NONCE_ACTION, self::NONCE_PARAM ); ?>
					<button type="submit" class="button button-secondary aicc-op-btn"><?php esc_html_e( 'Refresh Watched Trends', 'copilt-recommendations-for-woocommerce' ); ?></button>
				</form>
				<?php if ( ! empty( $last_job_id ) ) : ?>
					<form method="post" action="<?php echo esc_url( $dashboard_url ); ?>" class="aicc-trend-action-form">
						<input type="hidden" name="<?php echo esc_attr( self::QUERY_PARAM ); ?>" value="<?php echo esc_attr( self::CHECK_JOB_ACTION ); ?>" />
						<?php wp_nonce_field( self::CHECK_JOB_NONCE_ACTION, self::NONCE_PARAM ); ?>
						<button type="submit" class="button button-secondary aicc-op-btn aicc-op-btn--secondary"><?php esc_html_e( 'Check Status', 'copilt-recommendations-for-woocommerce' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * PR5b (Catalog Radar Controls & Progress) -- manual, one-shot,
	 * bounded catalog-family trend scan (Backend PR5a). Scope, stated
	 * plainly in the intro copy below AND never contradicted anywhere else
	 * in this section: an explicit manual scan enqueue, explicit status/
	 * progress viewing, and (see render_market_pulse_coverage_note()) a
	 * persisted catalog-match coverage display. It does NOT provide
	 * automatic scanning, scheduled monitoring, live market scanning,
	 * full-market discovery, complete/unbounded catalog scanning, or
	 * comparison/related-trend discovery -- none of those phrases (nor
	 * "live," "full-market," "complete catalog coverage," or "scheduled
	 * monitoring") appear anywhere in this section's own rendered output.
	 */
	private static function render_catalog_radar_section() {
		$last_job_id = get_transient( self::last_catalog_radar_job_transient_key() );
		// Audit finding: a corrupted/malformed job-id transient must not
		// even offer a "Check Status" button that would only ever fail --
		// same validation gate run_check_catalog_radar_job_status() itself
		// applies, checked here too so the rendered UI stays consistent
		// with what the action would actually do.
		$has_valid_last_job = ! empty( $last_job_id ) && self::is_valid_job_id( $last_job_id );
		?>
		<div class="aicc-trend-catalog-radar" id="aicc-trend-catalog-radar">
			<h3 class="aicc-trend-subhead"><?php esc_html_e( 'Catalog Trend Radar', 'copilt-recommendations-for-woocommerce' ); ?></h3>
			<p class="aicc-op-helper">
				<?php esc_html_e( 'Runs a single, bounded check of a portion of your catalog against current market interest, grouped by category. This is not a live market scan, not full-market coverage, not complete catalog coverage, and not scheduled monitoring. Each run is started manually and intentionally stops at a configured limit.', 'copilt-recommendations-for-woocommerce' ); ?>
			</p>
			<div class="aicc-operation-card__actions">
				<?php $dashboard_url = admin_url( 'admin.php?page=' . AICC_Settings::MENU_SLUG ); ?>
				<form method="post" action="<?php echo esc_url( $dashboard_url ); ?>" class="aicc-trend-action-form">
					<input type="hidden" name="<?php echo esc_attr( self::QUERY_PARAM ); ?>" value="<?php echo esc_attr( self::CATALOG_RADAR_ENQUEUE_ACTION ); ?>" />
					<?php wp_nonce_field( self::CATALOG_RADAR_ENQUEUE_NONCE_ACTION, self::NONCE_PARAM ); ?>
					<button type="submit" class="button button-secondary aicc-op-btn"><?php esc_html_e( 'Run Catalog Trend Radar Scan', 'copilt-recommendations-for-woocommerce' ); ?></button>
				</form>
				<?php if ( $has_valid_last_job ) : ?>
					<form method="post" action="<?php echo esc_url( $dashboard_url ); ?>" class="aicc-trend-action-form">
						<input type="hidden" name="<?php echo esc_attr( self::QUERY_PARAM ); ?>" value="<?php echo esc_attr( self::CATALOG_RADAR_CHECK_ACTION ); ?>" />
						<?php wp_nonce_field( self::CATALOG_RADAR_CHECK_NONCE_ACTION, self::NONCE_PARAM ); ?>
						<button type="submit" class="button button-secondary aicc-op-btn aicc-op-btn--secondary"><?php esc_html_e( 'Check Status', 'copilt-recommendations-for-woocommerce' ); ?></button>
					</form>
				<?php endif; ?>
			</div>
			<?php self::render_catalog_radar_status_panel(); ?>
		</div>
		<?php
	}

	/**
	 * Renders ONLY the last explicitly-fetched status snapshot (cached by
	 * run_check_catalog_radar_job_status() on its own most recent "Check
	 * status" click) -- this method makes NO Backend call itself and is
	 * never invoked on a timer or page load beyond the one, already-gated
	 * render_dashboard_section() entry point; there is structurally no
	 * other call site that could turn this into polling.
	 *
	 * Every field rendered here is one of the small, closed set
	 * run_check_catalog_radar_job_status() itself curates -- never the raw
	 * checkpoint, `error_message`, `attempt_count`, timestamps, or any
	 * other Backend-internal diagnostic. `products_considered`/
	 * `products_matched` are captioned explicitly as NOT distinct-product
	 * counts (a product mapped to multiple categories is intentionally
	 * counted once per category -- Backend docs/api.md) -- their own
	 * labels below deliberately avoid the word "products" as a bare count
	 * noun for exactly this reason.
	 *
	 * Audit finding (critical, post-delivery): the cached snapshot's OWN
	 * `job_id` is compared against the CURRENT job-id transient before
	 * anything is rendered -- a mismatch means this snapshot belongs to a
	 * job that is no longer the current one (a real, if narrow, race: a
	 * slower in-flight "Check status" request for job A can still resolve
	 * and write its snapshot AFTER a concurrent "Run scan" click has
	 * already moved the job-id transient on to a new job B) and is treated
	 * identically to "nothing checked yet," never rendered. This is the
	 * single source of truth this method relies on -- `run_enqueue_catalog_radar_scan()`
	 * clearing the snapshot on every successful enqueue is a SEPARATE,
	 * additional safeguard, not the only one.
	 */
	private static function render_catalog_radar_status_panel() {
		$current_job_id = get_transient( self::last_catalog_radar_job_transient_key() );
		if ( empty( $current_job_id ) || ! self::is_valid_job_id( $current_job_id ) ) {
			return; // nothing validly queued right now -- never show a snapshot with no current job to belong to.
		}

		$snapshot = get_transient( self::last_catalog_radar_status_transient_key() );
		if ( ! is_array( $snapshot ) ) {
			return;
		}

		$snapshot_job_id = ( isset( $snapshot['job_id'] ) && self::is_valid_job_id( $snapshot['job_id'] ) ) ? (int) $snapshot['job_id'] : null;
		if ( null === $snapshot_job_id || (int) $current_job_id !== $snapshot_job_id ) {
			return; // stale snapshot for a DIFFERENT (or malformed) job -- discarded, never rendered.
		}

		$status         = is_string( $snapshot['status'] ?? null ) ? $snapshot['status'] : 'queued';
		$outcome_status = is_string( $snapshot['outcome_status'] ?? null ) ? $snapshot['outcome_status'] : null;
		$bounds_reached = true === ( $snapshot['bounds_reached'] ?? null );

		echo '<div class="aicc-trend-catalog-radar-status">';
		// "Last CHECKED scan status," never "current live status" -- this
		// is only ever whatever the most recent explicit "Check status"
		// click observed, not a live/guaranteed-current fact (this PR's
		// own explicit wording requirement).
		echo '<p class="aicc-op-helper"><strong>' . esc_html__( 'Last checked scan status:', 'copilt-recommendations-for-woocommerce' ) . '</strong> ' . esc_html( self::catalog_radar_status_label( $status, $outcome_status ) ) . '</p>';

		if ( $bounds_reached ) {
			echo '<p class="aicc-op-helper">' . esc_html__( 'This scan intentionally stopped at its configured limits. It did not cover your entire catalog.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		}

		echo '<ul class="aicc-trend-catalog-radar-metrics">';
		// Audit finding: `products_considered` is a PARTICIPATION count on
		// the Backend (app/trend_intelligence/jobs/processors.py /
		// docs/api.md: a catalog item mapped to multiple categories
		// contributes once PER category) -- never a family/category-group
		// count, and never a unique-item count. The label below names what
		// it counts ("participations"), not what groups it happened
		// within, and the caption states the multi-counting rule plainly,
		// in merchant language, without requiring the word "family."
		self::render_catalog_radar_metric(
			__( 'Catalog item participations considered', 'copilt-recommendations-for-woocommerce' ),
			$snapshot['products_considered'] ?? null,
			__( 'An item can be counted more than once when it belongs to multiple catalog categories.', 'copilt-recommendations-for-woocommerce' )
		);
		self::render_catalog_radar_metric( __( 'Products skipped', 'copilt-recommendations-for-woocommerce' ), $snapshot['products_skipped'] ?? null );
		self::render_catalog_radar_metric( __( 'Catalog groups formed', 'copilt-recommendations-for-woocommerce' ), $snapshot['families_formed'] ?? null );
		self::render_catalog_radar_metric( __( 'Catalog groups checked against market data', 'copilt-recommendations-for-woocommerce' ), $snapshot['families_queried'] ?? null );
		self::render_catalog_radar_metric( __( 'Successful checks', 'copilt-recommendations-for-woocommerce' ), $snapshot['families_succeeded'] ?? null );
		self::render_catalog_radar_metric( __( 'Reused a recent check (no new market lookup needed)', 'copilt-recommendations-for-woocommerce' ), $snapshot['families_cache_hit'] ?? null );
		self::render_catalog_radar_metric( __( 'No usable data or failed', 'copilt-recommendations-for-woocommerce' ), $snapshot['families_no_data_or_failed'] ?? null );
		self::render_catalog_radar_metric( __( 'Skipped: this month\'s scan limit reached', 'copilt-recommendations-for-woocommerce' ), $snapshot['families_quota_blocked'] ?? null );
		// `products_matched` is the SAME kind of participation count as
		// `products_considered` above (Backend docs/api.md gives no
		// distinct-item guarantee for it either) -- "match records," never
		// "products matched," for the identical reason.
		self::render_catalog_radar_metric(
			__( 'Catalog match records', 'copilt-recommendations-for-woocommerce' ),
			$snapshot['products_matched'] ?? null,
			__( 'An item can have more than one record when it belongs to multiple catalog categories.', 'copilt-recommendations-for-woocommerce' )
		);
		echo '</ul>';

		$max_products   = $snapshot['max_products_per_job'] ?? null;
		$max_families   = $snapshot['max_families_per_job'] ?? null;
		$max_per_family = $snapshot['max_products_per_family'] ?? null;
		if ( null !== $max_products || null !== $max_families || null !== $max_per_family ) {
			echo '<p class="aicc-op-helper">' . esc_html(
				sprintf(
					/* translators: 1: max catalog-item participations per scan, 2: max catalog groups per scan, 3: max item participations per group -- any may show as "n/a" if the Backend did not report it */
					__( 'Configured for this scan: up to %1$s catalog item participations, across up to %2$s catalog groups, up to %3$s item participations per group.', 'copilt-recommendations-for-woocommerce' ),
					null !== $max_products ? (string) $max_products : __( 'n/a', 'copilt-recommendations-for-woocommerce' ),
					null !== $max_families ? (string) $max_families : __( 'n/a', 'copilt-recommendations-for-woocommerce' ),
					null !== $max_per_family ? (string) $max_per_family : __( 'n/a', 'copilt-recommendations-for-woocommerce' )
				)
			) . '</p>';
		}

		echo '</div>';
	}

	/** Renders one `<li>` metric row -- omitted entirely (not even a "0") when the Backend did not report this field (e.g. every OTHER job type, or a not-yet-run scan), never fabricated as zero. */
	private static function render_catalog_radar_metric( $label, $value, $caption = '' ) {
		if ( null === $value ) {
			return;
		}
		echo '<li><strong>' . esc_html( (string) (int) $value ) . '</strong> - ' . esc_html( $label );
		if ( '' !== $caption ) {
			echo ' <span class="aicc-op-helper">' . esc_html( $caption ) . '</span>';
		}
		echo '</li>';
	}

	// -------------------------------------------------------------------------
	// PR4b (2026-08-27) -- Backend PR3.5 dashboard read integrations: a
	// paginated trend-query listing, the authoritative watchlist listing,
	// and the Market Pulse summary. All three are plain server-rendered GET
	// reads (no AJAX, no polling) -- pagination is a page-reload GET link,
	// matching every other read-only list on this Dashboard.
	// -------------------------------------------------------------------------

	/** Bounded pagination page size -- matches the Backend's own documented default (docs/api.md, PR3.5). */
	const LIST_PAGE_SIZE = 20;

	/** The exact, closed set of pagination query params this class ever reads or emits -- see pagination_url()'s own doc-comment for why this whitelist exists. */
	const PAGINATION_PARAMS = array( 'aicc_tq_offset', 'aicc_wl_active_offset', 'aicc_wl_inactive_offset' );

	/**
	 * Reads a non-negative integer offset from `$_GET[$param]`, clamped to a
	 * sane bound -- this is read-only pagination navigation (a GET link,
	 * never a state change), but the value still reaches a Backend request
	 * URL, so it is validated the same way any other caller-suppliable
	 * value reaching a Backend call is elsewhere in this class.
	 * Audit finding (2026-09-03): `$_GET[$param]` can be an ARRAY (e.g. a
	 * request shaped `?param[]=1`) -- `sanitize_key()` expects a string and
	 * would error/warn on one. `is_scalar()` rejects arrays/objects/null
	 * BEFORE any string function ever touches the value.
	 */
	private static function sanitize_offset_param( $param ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only pagination offset of a GET link (no state change); validated as a scalar and sanitized.
		if ( ! isset( $_GET[ $param ] ) || ! is_scalar( $_GET[ $param ] ) ) {
			return 0;
		}
		$raw = sanitize_key( wp_unslash( $_GET[ $param ] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! is_numeric( $raw ) ) {
			return 0;
		}
		$value = (int) $raw;
		return ( $value > 0 && $value < 1000000 ) ? $value : 0;
	}

	/**
	 * Builds a pagination URL from a FIXED, hardcoded base
	 * (`admin_url('admin.php?page=' . MENU_SLUG)` -- never a merchant-
	 * controlled string, never `$_SERVER['REQUEST_URI']`) plus the CURRENT,
	 * already-validated value of every OTHER known pagination param (so
	 * paginating one list -- e.g. the active watchlist -- never resets an
	 * unrelated list's own current page), with `$updates` overriding
	 * whichever one is actually being changed. Deliberately whitelists
	 * `self::PAGINATION_PARAMS` explicitly rather than forwarding `$_GET`
	 * wholesale -- a blanket "preserve everything in the current URL"
	 * approach would also carry forward any OTHER, unrelated/hostile query
	 * string content a merchant-controlled request happened to include;
	 * this only ever re-emits the 3 specific, already-int-validated offset
	 * values this class itself defines. Zero-value offsets are dropped
	 * entirely (page 1 needs no query param at all).
	 */
	private static function pagination_url( array $updates ) {
		$base = admin_url( 'admin.php?page=' . AICC_Settings::MENU_SLUG );
		$args = array();
		foreach ( self::PAGINATION_PARAMS as $known_param ) {
			$args[ $known_param ] = self::sanitize_offset_param( $known_param );
		}
		foreach ( $updates as $param => $value ) {
			$args[ $param ] = max( 0, (int) $value );
		}
		$args = array_filter( $args, function ( $v ) { return $v > 0; } );
		return add_query_arg( $args, $base );
	}

	/**
	 * Plain GET Previous/Next links -- read-only navigation, not a state
	 * change, so no nonce is needed. Every link is built via
	 * pagination_url() (fixed base + whitelisted params) then wrapped in
	 * `esc_url()` -- no merchant-controlled host or redirect target can
	 * ever reach an emitted `href`.
	 */
	private static function render_pagination_links( $anchor_id, $param, $offset, $limit, $total_count ) {
		if ( $total_count <= $limit && 0 === $offset ) {
			return;
		}
		echo '<div class="aicc-trend-pagination">';
		if ( $offset > 0 ) {
			$prev_offset = max( 0, $offset - $limit );
			$url = self::pagination_url( array( $param => $prev_offset ) ) . '#' . $anchor_id;
			echo '<a class="button button-secondary aicc-op-btn aicc-op-btn--secondary" href="' . esc_url( $url ) . '">' . esc_html__( 'Previous', 'copilt-recommendations-for-woocommerce' ) . '</a> ';
		}
		if ( $offset + $limit < $total_count ) {
			$next_offset = $offset + $limit;
			$url = self::pagination_url( array( $param => $next_offset ) ) . '#' . $anchor_id;
			echo '<a class="button button-secondary aicc-op-btn aicc-op-btn--secondary" href="' . esc_url( $url ) . '">' . esc_html__( 'Next', 'copilt-recommendations-for-woocommerce' ) . '</a>';
		}
		echo '</div>';
	}

	/**
	 * Shared row renderer for a `TrendQuerySummaryResponse`-shaped item --
	 * used by both render_trend_query_list_section() (the full paginated
	 * list) and render_market_pulse_section()'s own `recent_market_queries`
	 * subsection (the same shape, a bounded top-10 slice). `latest_result_
	 * is_fresh` is rendered as "cached" wording ONLY -- see this method's
	 * own inline comment for why "live" is never used, matching the
	 * Backend's own explicit contract (docs/api.md: "'Freshness' is never
	 * 'live'").
	 */
	private static function render_trend_query_summary_row( array $row ) {
		$query      = (string) ( $row['normalized_query'] ?? '' );
		$geo        = (string) ( $row['geo'] ?? '' );
		$latest     = $row['latest_result'] ?? null;
		$last_req   = ! empty( $row['last_requested_at'] ) ? self::format_date( $row['last_requested_at'] ) : '';

		echo '<div class="aicc-override-row aicc-trend-idea-row">';
		echo '<span class="aicc-override-row__desc">';
		echo '<strong>' . esc_html( $query ) . '</strong>';
		if ( '' !== $geo ) {
			echo ' <span class="aicc-op-helper">(' . esc_html( $geo ) . ')</span>';
		}

		if ( is_array( $latest ) && 'success' === ( $latest['status'] ?? '' ) ) {
			$score = isset( $latest['trend_score'] ) && null !== $latest['trend_score'] ? (int) round( (float) $latest['trend_score'] ) : null;
			if ( null !== $score ) {
				echo '<br /><span class="aicc-op-helper">' . esc_html(
					sprintf(
						/* translators: 1: numeric trend score out of 100, 2: trajectory label */
						__( 'Score %1$d/100, %2$s', 'copilt-recommendations-for-woocommerce' ),
						$score,
						self::trajectory_label( $latest['trajectory_code'] ?? null )
					)
				) . '</span>';
			}
			// "Cached"/"may be outdated" -- NEVER "live." This describes
			// only whether the PERSISTED result is still within its cache
			// TTL, matching the Backend's own explicit field contract
			// (`latest_result_is_fresh`'s own docstring: "never a claim
			// that the data is live or current").
			$is_fresh = true === ( $row['latest_result_is_fresh'] ?? null );
			echo '<br /><span class="aicc-op-helper">' . esc_html(
				$is_fresh
					? __( 'This is a cached result, still within its freshness window.', 'copilt-recommendations-for-woocommerce' )
					: __( 'This is a cached result and may be outdated. Refresh for the latest check.', 'copilt-recommendations-for-woocommerce' )
			) . '</span>';
		} elseif ( is_array( $latest ) && in_array( $latest['status'] ?? '', array( 'failed', 'no_usable_market_data' ), true ) ) {
			echo '<br /><span class="aicc-op-helper">' . esc_html__( 'The last check for this query did not return usable data.', 'copilt-recommendations-for-woocommerce' ) . '</span>';
		} else {
			echo '<br /><span class="aicc-op-helper">' . esc_html__( 'Not checked yet.', 'copilt-recommendations-for-woocommerce' ) . '</span>';
		}

		if ( '' !== $last_req ) {
			echo '<br /><span class="aicc-op-helper">' . esc_html(
				sprintf(
					/* translators: %s: formatted date/time this query was last requested */
					__( 'Last requested: %s', 'copilt-recommendations-for-woocommerce' ),
					$last_req
				)
			) . '</span>';
		}
		echo '</span>';
		echo '</div>';
	}

	/**
	 * PR4b -- integrates `GET /v2/trend-intelligence/queries` (Backend
	 * PR3.5). Read-only, paginated, deterministic order (the Backend's own
	 * `created_at DESC, id DESC` -- this Plugin does not re-sort). Every
	 * displayed field is one of the bounded, merchant-safe fields the
	 * Backend's own `TrendQuerySummaryResponse` defines -- no
	 * `source_status`, provider diagnostics, or raw payload of any kind.
	 */
	private static function render_trend_query_list_section() {
		$offset = self::sanitize_offset_param( 'aicc_tq_offset' );
		$result = AICC_Settings::fetch_trend_query_list( self::LIST_PAGE_SIZE, $offset );

		echo '<div class="aicc-trend-query-list" id="aicc-trend-query-list">';
		echo '<h3 class="aicc-trend-subhead">' . esc_html__( 'Trend check history', 'copilt-recommendations-for-woocommerce' ) . '</h3>';

		if ( 'ok' !== $result['status'] ) {
			self::render_status_empty_state( $result, __( 'your trend check history', 'copilt-recommendations-for-woocommerce' ) );
			echo '</div>';
			return;
		}

		$rows        = is_array( $result['data']['trend_queries'] ?? null ) ? $result['data']['trend_queries'] : array();
		$total_count = (int) ( $result['data']['total_count'] ?? 0 );
		$limit       = (int) ( $result['data']['limit'] ?? self::LIST_PAGE_SIZE );

		if ( empty( $rows ) ) {
			echo '<p class="aicc-op-helper">' . esc_html__( 'No market trend checks yet. Use "Check a market trend" above to run your first one.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			echo '</div>';
			return;
		}

		echo '<div class="aicc-override-list aicc-trend-idea-list">';
		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				self::render_trend_query_summary_row( $row );
			}
		}
		echo '</div>';

		self::render_pagination_links( 'aicc-trend-query-list', 'aicc_tq_offset', $offset, $limit, $total_count );

		echo '</div>';
	}

	/**
	 * One row of `GET /v2/trend-intelligence/watchlist` -- either
	 * `target_type='product_idea'` or `'trend_query'`
	 * (`ck_trend_watchlist_items_exactly_one_target` on the Backend, so
	 * these are mutually exclusive, never ambiguous). Only a
	 * product_idea-backed, ACTIVE row gets an Unwatch action -- the
	 * Backend's own API surface has no unwatch/watch route for a bare
	 * trend query at all (confirmed against docs/api.md: watch/un-watch is
	 * defined only on `/product-ideas/{id}/watch`), so this Plugin does not
	 * invent one; a trend-query-backed row is display-only. The action
	 * REUSES the existing, already-tested UNWATCH_ACTION admin_init
	 * dispatcher entry with the row's own `product_idea_id` (a stable
	 * Backend identifier) as `idea_id` -- no new dispatcher action, nonce,
	 * or validation path is introduced for this.
	 */
	private static function render_watchlist_row( array $row, $show_action ) {
		$target_type = (string) ( $row['target_type'] ?? '' );
		$display_name = (string) ( $row['display_name'] ?? '' );
		$trajectory   = $row['latest_trajectory_code'] ?? null;
		$score        = isset( $row['latest_trend_score'] ) && null !== $row['latest_trend_score'] ? (int) round( (float) $row['latest_trend_score'] ) : null;
		$last_checked = ! empty( $row['last_checked_at'] ) ? self::format_date( $row['last_checked_at'] ) : '';
		$idea_status  = $row['product_idea_status'] ?? null;
		$product_idea_id = (string) ( $row['product_idea_id'] ?? '' );

		echo '<div class="aicc-override-row aicc-trend-idea-row">';
		echo '<span class="aicc-status-badge aicc-status-badge--gray">' . esc_html(
			'product_idea' === $target_type
				? __( 'Product Idea', 'copilt-recommendations-for-woocommerce' )
				: __( 'Trend query', 'copilt-recommendations-for-woocommerce' )
		) . '</span>';

		echo '<span class="aicc-override-row__desc">';
		echo '<strong>' . esc_html( $display_name ) . '</strong>';
		if ( null !== $score ) {
			echo '<br /><span class="aicc-op-helper">' . esc_html(
				sprintf(
					/* translators: 1: numeric trend score out of 100, 2: trajectory label */
					__( 'Score %1$d/100, %2$s', 'copilt-recommendations-for-woocommerce' ),
					$score,
					self::trajectory_label( $trajectory )
				)
			) . '</span>';
		}
		if ( is_string( $idea_status ) && '' !== $idea_status ) {
			echo '<br /><span class="aicc-op-helper">' . esc_html( self::idea_status_label( $idea_status ) ) . '</span>';
		}
		if ( '' !== $last_checked ) {
			echo '<br /><span class="aicc-op-helper">' . esc_html(
				sprintf(
					/* translators: %s: formatted date/time this item was last checked */
					__( 'Last checked: %s', 'copilt-recommendations-for-woocommerce' ),
					$last_checked
				)
			) . '</span>';
		}
		echo '</span>';

		if ( $show_action && 'product_idea' === $target_type && self::is_valid_uuid( $product_idea_id ) ) {
			echo '<span class="aicc-trend-idea-actions">';
			self::render_idea_action_form( self::UNWATCH_ACTION, self::UNWATCH_NONCE_ACTION, $product_idea_id, __( 'Unwatch', 'copilt-recommendations-for-woocommerce' ) );
			echo '</span>';
		}

		echo '</div>';
	}

	/**
	 * PR4b -- integrates `GET /v2/trend-intelligence/watchlist` (Backend
	 * PR3.5), the authoritative replacement for what PR4a's own final
	 * report called a genuine gap ("no GET watchlist-items route exists").
	 * Renders the tenant's watchlist as TWO clearly-labeled,
	 * clearly-distinguished, INDEPENDENTLY paginated sub-lists -- active
	 * (the current watchlist) and inactive (un-watch history) -- since the
	 * Backend's own `is_active` filter is a single boolean with no
	 * combined "both" mode (a documented Backend-side limitation, see its
	 * own docs/api.md); two separate fetches is the only way to show both.
	 * Each group's OWN offset param (`aicc_wl_active_offset`/
	 * `aicc_wl_inactive_offset`) is read, validated, and paginated
	 * independently -- paginating one never affects the other's fetch,
	 * displayed rows, or its own pagination links (see pagination_url()'s
	 * own doc-comment for how a link changing ONE offset still preserves
	 * the OTHER's current position). Audit finding (2026-09-03): a single
	 * page (`LIST_PAGE_SIZE` items) is fetched per render -- this is real,
	 * working, bounded pagination across multiple page loads, never a
	 * one-shot "fetch everything" claim; no heading or doc-comment here
	 * claims a single render shows the ENTIRE watchlist at once. Both
	 * Product-Idea-backed and Trend-Query-backed items are supported
	 * (render_watchlist_row() handles both shapes).
	 */
	private static function render_watchlist_section() {
		$active_offset   = self::sanitize_offset_param( 'aicc_wl_active_offset' );
		$inactive_offset = self::sanitize_offset_param( 'aicc_wl_inactive_offset' );

		$active_result   = AICC_Settings::fetch_trend_watchlist_list( true, self::LIST_PAGE_SIZE, $active_offset );
		$inactive_result = AICC_Settings::fetch_trend_watchlist_list( false, self::LIST_PAGE_SIZE, $inactive_offset );

		echo '<div class="aicc-trend-watchlist-list" id="aicc-trend-watchlist-list">';
		echo '<h3 class="aicc-trend-subhead">' . esc_html__( 'Your watchlist', 'copilt-recommendations-for-woocommerce' ) . '</h3>';

		if ( 'ok' !== $active_result['status'] ) {
			self::render_status_empty_state( $active_result, __( 'your watchlist', 'copilt-recommendations-for-woocommerce' ) );
			echo '</div>';
			return;
		}

		$active_rows  = is_array( $active_result['data']['watchlist_items'] ?? null ) ? $active_result['data']['watchlist_items'] : array();
		$active_total = (int) ( $active_result['data']['total_count'] ?? 0 );
		$active_limit = (int) ( $active_result['data']['limit'] ?? self::LIST_PAGE_SIZE );
		// Defense in depth: only ever render a row under "Currently
		// watched" if it does not EXPLICITLY report itself inactive --
		// trusts the Backend's own `?is_active=true` filter to have done
		// this already, but never displays a contradicting row even if a
		// future/malformed response includes one.
		$active_rows = array_filter( $active_rows, function ( $row ) {
			return is_array( $row ) && false !== ( $row['is_active'] ?? true );
		} );

		echo '<h4 class="aicc-trend-subhead aicc-trend-subhead--minor">' . esc_html__( 'Currently watched', 'copilt-recommendations-for-woocommerce' ) . '</h4>';
		if ( empty( $active_rows ) ) {
			echo '<p class="aicc-op-helper">' . esc_html__( 'Nothing on your watchlist yet. Use "Watch" on a Product Idea to start tracking it here.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		} else {
			echo '<div class="aicc-override-list aicc-trend-idea-list">';
			foreach ( $active_rows as $row ) {
				self::render_watchlist_row( $row, true );
			}
			echo '</div>';
			self::render_pagination_links( 'aicc-trend-watchlist-list', 'aicc_wl_active_offset', $active_offset, $active_limit, $active_total );
		}

		if ( 'ok' === $inactive_result['status'] ) {
			$inactive_rows  = is_array( $inactive_result['data']['watchlist_items'] ?? null ) ? $inactive_result['data']['watchlist_items'] : array();
			$inactive_total = (int) ( $inactive_result['data']['total_count'] ?? 0 );
			$inactive_limit = (int) ( $inactive_result['data']['limit'] ?? self::LIST_PAGE_SIZE );
			// Symmetric defense in depth for the inactive bucket.
			$inactive_rows = array_filter( $inactive_rows, function ( $row ) {
				return is_array( $row ) && true !== ( $row['is_active'] ?? false );
			} );
			if ( ! empty( $inactive_rows ) ) {
				echo '<h4 class="aicc-trend-subhead aicc-trend-subhead--minor">' . esc_html__( 'Watch history (no longer watched)', 'copilt-recommendations-for-woocommerce' ) . '</h4>';
				echo '<div class="aicc-override-list aicc-trend-idea-list">';
				foreach ( $inactive_rows as $row ) {
					self::render_watchlist_row( $row, false );
				}
				echo '</div>';
				self::render_pagination_links( 'aicc-trend-watchlist-list', 'aicc_wl_inactive_offset', $inactive_offset, $inactive_limit, $inactive_total );
			}
		}

		echo '</div>';
	}

	/** MarketPulseCatalogMatchResponse's own closed alignment_type vocabulary, translated to merchant wording -- mirrors trajectory_label()/signal_label()'s own small-map pattern. */
	private static function catalog_match_alignment_label( $alignment_type ) {
		$labels = array(
			'sku_match'            => __( 'Matched by SKU', 'copilt-recommendations-for-woocommerce' ),
			'title_match'          => __( 'Matched by product title', 'copilt-recommendations-for-woocommerce' ),
			'low_confidence_match' => __( 'Low-confidence match', 'copilt-recommendations-for-woocommerce' ),
		);
		return $labels[ $alignment_type ] ?? __( 'Catalog match', 'copilt-recommendations-for-woocommerce' );
	}

	/**
	 * A `MarketPulseCatalogMatchResponse` row. Deliberately does NOT render
	 * the raw `product_id`/`trend_result_id` UUIDs the Backend response
	 * carries -- a bare internal identifier is not a merchant-meaningful
	 * fact and reads as exactly the kind of "internal target diagnostic"
	 * this PR was told not to expose; the alignment type, trend signal, and
	 * match date are the merchant-relevant facts this row shows instead.
	 */
	private static function render_catalog_match_row( array $row ) {
		$alignment  = (string) ( $row['alignment_type'] ?? '' );
		$trajectory = $row['trajectory_code'] ?? null;
		$score      = isset( $row['trend_score'] ) && null !== $row['trend_score'] ? (int) round( (float) $row['trend_score'] ) : null;
		$matched_at = ! empty( $row['matched_at'] ) ? self::format_date( $row['matched_at'] ) : '';

		echo '<div class="aicc-override-row aicc-trend-idea-row">';
		echo '<span class="aicc-override-row__desc">';
		echo '<strong>' . esc_html( self::catalog_match_alignment_label( $alignment ) ) . '</strong>';
		if ( null !== $score ) {
			echo '<br /><span class="aicc-op-helper">' . esc_html(
				sprintf(
					/* translators: 1: numeric trend score out of 100, 2: trajectory label */
					__( 'Score %1$d/100, %2$s', 'copilt-recommendations-for-woocommerce' ),
					$score,
					self::trajectory_label( $trajectory )
				)
			) . '</span>';
		}
		if ( '' !== $matched_at ) {
			echo '<br /><span class="aicc-op-helper">' . esc_html(
				sprintf(
					/* translators: %s: formatted date/time this catalog match was last computed */
					__( 'Matched: %s', 'copilt-recommendations-for-woocommerce' ),
					$matched_at
				)
			) . '</span>';
		}
		echo '</span>';
		echo '</div>';
	}

	/** A `MarketPulseWatchlistReviewItemResponse` row -- display-only, no action (this is a bounded review SUBSET, not the actionable watchlist itself -- see render_watchlist_section() for that). */
	private static function render_market_pulse_review_row( array $row ) {
		$display_name = (string) ( $row['display_name'] ?? '' );
		$score        = isset( $row['trend_score'] ) && null !== $row['trend_score'] ? (int) round( (float) $row['trend_score'] ) : null;
		$last_checked = ! empty( $row['last_checked_at'] ) ? self::format_date( $row['last_checked_at'] ) : '';

		echo '<div class="aicc-override-row aicc-trend-idea-row">';
		echo '<span class="aicc-override-row__desc">';
		echo '<strong>' . esc_html( $display_name ) . '</strong>';
		if ( null !== $score ) {
			echo '<br /><span class="aicc-op-helper">' . esc_html(
				sprintf(
					/* translators: %d: numeric trend score out of 100 -- this list is always declining-trajectory items, so the trajectory word itself is fixed */
					__( 'Score %d/100, declining', 'copilt-recommendations-for-woocommerce' ),
					$score
				)
			) . '</span>';
		}
		if ( '' !== $last_checked ) {
			echo '<br /><span class="aicc-op-helper">' . esc_html(
				sprintf(
					/* translators: %s: formatted date/time this watched item was last checked */
					__( 'Last checked: %s', 'copilt-recommendations-for-woocommerce' ),
					$last_checked
				)
			) . '</span>';
		}
		echo '</span>';
		echo '</div>';
	}

	/**
	 * Composes the Backend's own machine-readable `coverage` object
	 * (`MarketPulseCoverageResponse`) into 1-2 short, merchant-safe
	 * sentences -- never dumped raw. A merchant does not need to see
	 * `watchlist_review_scan_limit_per_target_type` as a literal number to
	 * understand "this is partial, not complete"; a composed sentence using
	 * the numbers is sufficient and safer (per this PR's own explicit
	 * instruction: "Do not expose raw machine-readable coverage details
	 * when a safer composed summary is sufficient").
	 */
	private static function render_market_pulse_coverage_note( array $coverage ) {
		$scanned  = (int) ( $coverage['results_with_catalog_match_scan'] ?? 0 );
		$total    = (int) ( $coverage['total_results'] ?? 0 );
		$complete = true === ( $coverage['watchlist_review_scan_is_complete'] ?? true );

		// Audit finding (2026-09-03): reworded to literally contain each of
		// the 4 required negated phrases ("not a live market scan," "not a
		// complete market scan," "not a complete catalog scan," "not
		// scheduled monitoring") verbatim, each immediately preceded by its
		// own negation -- precise and directly regression-testable, rather
		// than relying on a paraphrase that merely conveys the same idea.
		echo '<p class="aicc-op-helper aicc-trend-coverage-note">';
		echo esc_html__( 'This summary reflects only data your store has already saved. It is not a live market scan, not a complete market scan, not a complete catalog scan, and not scheduled monitoring.', 'copilt-recommendations-for-woocommerce' );
		if ( $total > 0 ) {
			echo ' ' . esc_html(
				sprintf(
					/* translators: 1: number of checked trends with a catalog-match review done, 2: total number of checked trends */
					__( 'Catalog matches have been checked for %1$d of %2$d of your checked trends so far.', 'copilt-recommendations-for-woocommerce' ),
					$scanned,
					$total
				)
			);
		}
		if ( ! $complete ) {
			echo ' ' . esc_html__( 'The "may need a look" list below shows only your most recently updated watched trends, not your entire watchlist.', 'copilt-recommendations-for-woocommerce' );
		}

		// PR5b (Catalog Radar Controls & Progress) addition -- Backend PR5a's
		// `total_catalog_products`/`products_with_catalog_match` ARE genuine
		// DISTINCT-product counts (the Backend's own `COUNT(DISTINCT
		// product_id)`), unlike the family-scan job status panel's own
		// `products_considered`/`products_matched` (catalog-item
		// PARTICIPATION counts -- see render_catalog_radar_status_panel()).
		// Both present here, `isset()`-guarded rather than `??`-defaulted to
		// 0, so an older Backend that predates PR5a (and so never sends
		// these two fields at all) simply omits this sentence instead of
		// rendering a misleading "0 of 0."
		//
		// Audit finding (post-delivery): reworded to state ONLY that
		// PERSISTED evidence exists for N of M products -- the previous
		// "N of M... currently have a recorded trend match" wording could
		// read as "the other M-N were checked and came back with nothing,"
		// which is not true (a product with no stored match may simply
		// never have been part of ANY scan or catalog-match check at all).
		// The second sentence states that explicitly, so a merchant cannot
		// come away believing every product was considered.
		if ( isset( $coverage['total_catalog_products'], $coverage['products_with_catalog_match'] ) ) {
			$total_products   = (int) $coverage['total_catalog_products'];
			$matched_products = (int) $coverage['products_with_catalog_match'];
			if ( $total_products > 0 ) {
				echo ' ' . esc_html(
					sprintf(
						/* translators: 1: distinct number of catalog products with at least one currently persisted trend-match record, 2: total distinct catalog products in this store */
						__( 'Stored trend-match evidence currently exists for %1$d of your %2$d catalog products.', 'copilt-recommendations-for-woocommerce' ),
						$matched_products,
						$total_products
					)
				);
				echo ' ' . esc_html__( 'Products without stored matches may not have been scanned yet.', 'copilt-recommendations-for-woocommerce' );
			}
		}

		echo '</p>';
	}

	/**
	 * PR4b -- integrates `GET /v2/trend-intelligence/dashboard/market-pulse`
	 * (Backend PR3.5). Canonical RFC §5 section mapping (kept in sync with
	 * the Backend's own docs/api.md "Market Pulse -- canonical section
	 * inventory" table, read-only reference -- if that table changes, this
	 * doc-comment changes in the same commit):
	 *   - §5.1 "Trending in market" -- NOT rendered anywhere in this
	 *     section or anywhere on this Dashboard. Architecturally
	 *     unsupportable from persisted Backend data alone -- never faked,
	 *     never placeholder-filled (see render_scope_notice() for the
	 *     explicit disclosure).
	 *   - §5.2 "Trending products already sold" -> `catalog_products_trending`.
	 *   - §5.3 "Opportunities outside catalog" -> `opportunities_outside_catalog`
	 *     -- the IDENTICAL filter PR4a's own former client-side computation
	 *     used, now computed server-side (see render_product_ideas()'s own
	 *     updated doc-comment for why that client-side copy was removed).
	 *   - §5.4 "Products to review" -> `catalog_products_to_review`.
	 *   - §5.5 "Watched trends" (the FULL list) -- NOT reproduced here;
	 *     that is render_watchlist_section() above, in full.
	 *     `watchlist_needing_review` is a BOUNDED SUBSET (declining-
	 *     trajectory items only, capped scan) rendered here as "may need a
	 *     look," never presented as the complete watchlist.
	 *   - `recent_market_queries` is an ADDITIONAL, non-RFC section (this
	 *     store's own recently-checked trend history) -- rendered under a
	 *     heading that never says "Trending in market" (§5.1's own
	 *     wording), per this PR's own explicit requirement.
	 */
	private static function render_market_pulse_section() {
		$result = AICC_Settings::fetch_trend_market_pulse();

		echo '<div class="aicc-trend-market-pulse" id="aicc-trend-market-pulse">';
		echo '<h3 class="aicc-trend-subhead">' . esc_html__( 'Market Pulse', 'copilt-recommendations-for-woocommerce' ) . '</h3>';

		if ( 'ok' !== $result['status'] ) {
			self::render_status_empty_state( $result, __( 'your Market Pulse summary', 'copilt-recommendations-for-woocommerce' ) );
			echo '</div>';
			return;
		}

		$data = $result['data'];
		// Audit finding (2026-09-03): every section below is now guarded
		// with is_array() (not just the "missing key" `??` case) -- a
		// malformed response where a section key exists but holds a
		// non-array value (a string, an int, null) must still degrade to
		// that section's own honest empty state, never a PHP warning from
		// foreach-ing a non-iterable or a fatal type error.
		if ( is_array( $data['coverage'] ?? null ) ) {
			self::render_market_pulse_coverage_note( $data['coverage'] );
		}

		$recent = is_array( $data['recent_market_queries'] ?? null ) ? $data['recent_market_queries'] : array();
		echo '<h4 class="aicc-trend-subhead aicc-trend-subhead--minor">' . esc_html__( "Trends you've recently checked", 'copilt-recommendations-for-woocommerce' ) . '</h4>';
		if ( empty( $recent ) ) {
			echo '<p class="aicc-op-helper">' . esc_html__( 'No checks yet. Use "Check a market trend" below to run your first one.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		} else {
			echo '<div class="aicc-override-list aicc-trend-idea-list">';
			foreach ( $recent as $row ) {
				if ( is_array( $row ) ) {
					self::render_trend_query_summary_row( $row );
				}
			}
			echo '</div>';
		}

		$opportunities = is_array( $data['opportunities_outside_catalog'] ?? null ) ? $data['opportunities_outside_catalog'] : array();
		echo '<h4 class="aicc-trend-subhead aicc-trend-subhead--minor">' . esc_html__( 'Opportunities outside your catalog', 'copilt-recommendations-for-woocommerce' ) . '</h4>';
		if ( empty( $opportunities ) ) {
			echo '<p class="aicc-op-helper">' . esc_html__( 'No open opportunities right now.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		} else {
			echo '<p class="aicc-op-helper">' . esc_html__( 'Ideas with a positive trend and no matching product in your catalog yet.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			self::render_idea_rows( array_filter( $opportunities, 'is_array' ) );
		}

		$trending = is_array( $data['catalog_products_trending'] ?? null ) ? $data['catalog_products_trending'] : array();
		echo '<h4 class="aicc-trend-subhead aicc-trend-subhead--minor">' . esc_html__( 'Trending products already in your catalog', 'copilt-recommendations-for-woocommerce' ) . '</h4>';
		if ( empty( $trending ) ) {
			echo '<p class="aicc-op-helper">' . esc_html__( 'No catalog matches with a positive trend checked yet.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		} else {
			echo '<div class="aicc-override-list aicc-trend-idea-list">';
			foreach ( $trending as $row ) {
				if ( is_array( $row ) ) {
					self::render_catalog_match_row( $row );
				}
			}
			echo '</div>';
		}

		$to_review = is_array( $data['catalog_products_to_review'] ?? null ) ? $data['catalog_products_to_review'] : array();
		echo '<h4 class="aicc-trend-subhead aicc-trend-subhead--minor">' . esc_html__( 'Catalog products worth reviewing', 'copilt-recommendations-for-woocommerce' ) . '</h4>';
		if ( empty( $to_review ) ) {
			echo '<p class="aicc-op-helper">' . esc_html__( 'No catalog matches with a declining trend checked yet.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		} else {
			echo '<div class="aicc-override-list aicc-trend-idea-list">';
			foreach ( $to_review as $row ) {
				if ( is_array( $row ) ) {
					self::render_catalog_match_row( $row );
				}
			}
			echo '</div>';
		}

		$review = is_array( $data['watchlist_needing_review'] ?? null ) ? $data['watchlist_needing_review'] : array();
		if ( ! empty( $review ) ) {
			echo '<h4 class="aicc-trend-subhead aicc-trend-subhead--minor">' . esc_html__( 'Watched trends that may need a look', 'copilt-recommendations-for-woocommerce' ) . '</h4>';
			echo '<p class="aicc-op-helper">' . esc_html__( 'A recent subset of your watchlist showing a declining trend. See "Your watchlist" below for the complete list.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			echo '<div class="aicc-override-list aicc-trend-idea-list">';
			foreach ( $review as $row ) {
				if ( is_array( $row ) ) {
					self::render_market_pulse_review_row( $row );
				}
			}
			echo '</div>';
		}

		echo '</div>';
	}

	/**
	 * PR4b (2026-08-27) update: RFC §5 lists 5 Market Pulse sections.
	 * Backend PR3.5 closed most of PR4a's own gaps -- "Trending products
	 * already sold" and "Products to review" are now real (see
	 * render_market_pulse_section()'s own doc-comment for the exact,
	 * corrected canonical mapping) -- but a true "Trending in market"
	 * (market-wide, independent of anything this store has ever checked)
	 * remains architecturally unsupportable from persisted Backend data
	 * alone, confirmed directly against the Backend's own
	 * docs/api.md canonical section-inventory table (read-only reference).
	 * Comparison mode, related-trend discovery, and an Ask-Reco dashboard
	 * hand-off also remain unbuilt on the Plugin side. Rendered here as a
	 * visible, honestly-worded deferral rather than a broken-looking empty
	 * card or, worse, a silently-omitted claim of completeness.
	 */
	private static function render_scope_notice() {
		?>
		<div class="aicc-op-helper aicc-trend-unavailable-note">
			<strong><?php esc_html_e( 'Not available in this release:', 'copilt-recommendations-for-woocommerce' ); ?></strong>
			<?php esc_html_e( '"Trending in market" (a true market-wide signal, independent of anything you\'ve checked) requires a Backend capability that does not exist yet. A comparison view for multiple checks side by side, related-trend discovery, an Ask Reco hand-off from this Dashboard, automatic or scheduled scanning, and complete/unbounded catalog coverage are also not available. "Catalog Trend Radar" above runs a manually-started, bounded check of only part of your catalog per run. It is not full-market discovery and not a substitute for checking a specific product yourself. Everything else on this page - Market Pulse, manual checks, Product Ideas, and your watchlist - reflects real, persisted data from your store.', 'copilt-recommendations-for-woocommerce' ); ?>
		</div>
		<?php
	}

	/**
	 * Shared with render_product_ideas() and PR4b's new sections -- the
	 * same status-vocabulary switch AICC_Reco's own
	 * market_trend_error_response() uses, adapted for HTML output
	 * (esc_html-wrapped, using the existing .aicc-zone-empty/.aicc-op-helper
	 * convention rather than inventing a new one). $context_label names
	 * WHAT couldn't load (e.g. "Product Ideas," "your watchlist") so every
	 * caller gets an accurate, specific message rather than a generic one
	 * hardcoded for a single section.
	 */
	private static function render_status_empty_state( array $result, $context_label = '' ) {
		$status = $result['status'] ?? 'http_error';

		if ( 'plugin_disabled' === $status || 'unconfigured' === $status
			|| ( 'application_error' === $status && in_array( $result['error_code'] ?? '', array( 'trend_intelligence_not_enabled', 'trend_manual_search_not_enabled', 'trend_watchlist_not_enabled', 'trend_dashboard_not_enabled', 'trend_pulse_not_configured', 'trend_catalog_radar_not_enabled' ), true ) )
		) {
			echo '<p class="aicc-op-helper">' . esc_html__( 'Market trend checking is not set up for this store yet.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			return;
		}

		$title = '' !== $context_label
			? sprintf(
				/* translators: %s: what could not be loaded, e.g. "Product Ideas," "your watchlist" */
				__( "Couldn't load %s right now", 'copilt-recommendations-for-woocommerce' ),
				$context_label
			)
			: __( "Couldn't load this section right now", 'copilt-recommendations-for-woocommerce' );

		echo '<div class="aicc-zone-empty">';
		echo '<span class="dashicons dashicons-cloud aicc-zone-empty__icon" aria-hidden="true"></span>';
		echo '<div class="aicc-zone-empty__body">';
		echo '<div class="aicc-zone-empty__title">' . esc_html( $title ) . '</div>';
		echo '<p class="aicc-zone-empty__text">' . esc_html__( 'This looks like a temporary connection issue. Try refreshing this page in a moment.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		echo '</div></div>';
	}

	private static function idea_status_label( $status ) {
		$labels = array(
			'considering'      => __( 'Considering', 'copilt-recommendations-for-woocommerce' ),
			'researching'      => __( 'Researching', 'copilt-recommendations-for-woocommerce' ),
			'testing'          => __( 'Testing', 'copilt-recommendations-for-woocommerce' ),
			'planned'          => __( 'Planned', 'copilt-recommendations-for-woocommerce' ),
			'added_to_catalog' => __( 'Added to catalog', 'copilt-recommendations-for-woocommerce' ),
			'rejected'         => __( 'Rejected', 'copilt-recommendations-for-woocommerce' ),
			'archived'         => __( 'Archived', 'copilt-recommendations-for-woocommerce' ),
		);
		return $labels[ $status ] ?? $status;
	}

	private static function idea_status_badge_tone( $status ) {
		$tones = array(
			'considering'      => 'gray',
			'researching'      => 'gray',
			'testing'          => 'amber',
			'planned'          => 'amber',
			'added_to_catalog' => 'green',
			'rejected'         => 'red',
			'archived'         => 'gray',
		);
		return $tones[ $status ] ?? 'gray';
	}

	private static function trajectory_label( $code ) {
		$labels = array(
			'surging'   => __( 'rising', 'copilt-recommendations-for-woocommerce' ),
			'stable'    => __( 'steady', 'copilt-recommendations-for-woocommerce' ),
			'declining' => __( 'declining', 'copilt-recommendations-for-woocommerce' ),
		);
		return $labels[ $code ] ?? __( 'unknown trend', 'copilt-recommendations-for-woocommerce' );
	}

	private static function signal_label( $code ) {
		$labels = array(
			'strong'   => __( 'strong signal', 'copilt-recommendations-for-woocommerce' ),
			'moderate' => __( 'moderate signal', 'copilt-recommendations-for-woocommerce' ),
			'weak'     => __( 'early, weak signal', 'copilt-recommendations-for-woocommerce' ),
		);
		return $labels[ $code ] ?? __( 'unknown signal strength', 'copilt-recommendations-for-woocommerce' );
	}

	/** Mirrors AICC_Reco's own trend_alignment_wording() (§14's mandatory wording), reused here for consistency -- see that method's own doc-comment for why `matched_title` is never interpolated. */
	private static function alignment_wording( $type ) {
		$wording = array(
			'exact_product'          => __( 'This market data is for the exact product you asked about.', 'copilt-recommendations-for-woocommerce' ),
			'close_product_match'    => __( 'This market data is for a very similar product - not confirmed to be identical to what you are describing.', 'copilt-recommendations-for-woocommerce' ),
			'related_product_market' => __( 'This reflects the broader market for related products like this, not a single exact match.', 'copilt-recommendations-for-woocommerce' ),
			'category_level_signal'  => __( 'This is a category-level signal - general demand trends for this type of product, not any single specific item.', 'copilt-recommendations-for-woocommerce' ),
			'insufficient_match'     => __( "We couldn't confidently match this to a specific market signal. Treat this as exploratory, not conclusive.", 'copilt-recommendations-for-woocommerce' ),
		);
		return $wording[ $type ] ?? '';
	}

	private static function format_date( $value ) {
		$timestamp = is_numeric( $value ) ? (int) $value : strtotime( (string) $value );
		if ( ! $timestamp ) {
			return '';
		}
		return date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}
}
