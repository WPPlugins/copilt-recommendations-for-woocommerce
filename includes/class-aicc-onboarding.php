<?php
defined( 'ABSPATH' ) || exit;

/**
 * Onboarding state machine — the single source of truth for "Getting
 * Started" checklist progress.
 *
 * Design principle: every step's completion is a durable, locally-recorded
 * fact, set at the exact moment the corresponding action is *verified* to
 * have succeeded (a blocking HTTP response the plugin itself observed) —
 * never inferred from a DIFFERENT step's signal, and never re-derived from
 * a live network call on every page view. This is what makes the checklist
 * deterministic: reading it is always an instant local option read, with no
 * network dependency and no possibility of one step's state leaking into
 * another's.
 *
 * The one exception is "Wait for First Orders", which is inherently about
 * externally-observed backend activity — but even that is cached locally as
 * a one-way ratchet (see record_activity_signal()) so a transient network
 * failure fetching the dashboard summary can never make a previously
 * observed true fact disappear from the checklist.
 */
class AICC_Onboarding {

	const CATALOG_SYNCED_AT_OPTION    = 'aicc_catalog_synced_at';
	const CATALOG_SYNCED_COUNT_OPTION = 'aicc_catalog_synced_count';
	// CP2A-14 (owner-observed defect): Technical Readiness must never
	// depend on organic shopper traffic. This is a DISTINCT fact from
	// aicc_widget_last_verified_at (class-aicc-widget.php) -- that option
	// records the first time a REAL shopper's browser triggered a real
	// recommendation render, and stays exactly as-is as a "first real
	// shopper activity" signal for Ask Reco's own ongoing-health
	// diagnostics (widget_storefront_status's verified_recent/stale
	// distinction, untouched by this round). This option instead records
	// AICC's own automatic, in-process technical verification -- see
	// maybe_run_technical_verification() -- completing without requiring
	// any shopper, or the merchant, to ever visit the storefront.
	const TECHNICAL_VERIFICATION_OPTION = 'aicc_technical_verification_completed_at';
	const TECHNICAL_VERIFICATION_LAST_ATTEMPT_OPTION = 'aicc_technical_verification_last_attempt_at';
	const TECHNICAL_VERIFICATION_RETRY_INTERVAL = MINUTE_IN_SECONDS;
	// CP2A-14: counts real (non-throttled, non-short-circuited) probe
	// attempts -- see is_technical_verification_stuck() below. Distinguishes
	// "hasn't had a chance to run yet" (0 attempts, purely automatic, no
	// merchant action implied) from "has genuinely tried and not completed"
	// (the task's required exceptional-fallback case) without needing to
	// interpret WHY rest_do_request() didn't succeed.
	const TECHNICAL_VERIFICATION_ATTEMPT_COUNT_OPTION = 'aicc_technical_verification_attempt_count';
	const TECHNICAL_VERIFICATION_STUCK_THRESHOLD = 3;
	const PREVIEW_USED_AT_OPTION      = 'aicc_preview_used_at';
	const ACTIVITY_OBSERVED_OPTION    = 'aicc_activity_observed';
	const RECO_CELEBRATED_FIRST_ACTIVITY_OPTION = 'aicc_reco_celebrated_first_activity';
	// 14-Day Value Report round (docs/product/14-day-value-report-spec.md):
	// see get_value_report_anchor_at()'s own docblock below for why this is
	// a genuinely NEW milestone, not a reuse of an existing timestamp.
	const VALUE_REPORT_ANCHOR_OPTION = 'aicc_value_report_anchor_at';

	/**
	 * Every option below is namespaced to the CURRENT local store_id
	 * (AICC_API_Client::get_store_id()). If a merchant disconnects and
	 * reconnects to a different backend store, get_store_id() starts
	 * returning a different UUID and every checklist step reads a
	 * never-before-written option name — i.e. it starts fresh
	 * automatically. There is no separate "reset on disconnect" step to
	 * remember or forget to call, and no risk of a new store silently
	 * inheriting a previous store's progress. The previous store's options
	 * are simply orphaned (a few bytes in wp_options), never read again.
	 */
	private static function option_name( $base ) {
		return $base . '_' . AICC_API_Client::get_store_id();
	}

	// -------------------------------------------------------------------------
	// Recording — called by the code that performs each action, at the
	// point where success is actually confirmed (never optimistically).
	// -------------------------------------------------------------------------

	/**
	 * Call after a CONFIRMED (blocking, HTTP 2xx) product sync response that
	 * created or updated at least one product. Safe to call repeatedly and
	 * out of order — idempotent, and never lets a smaller later count erase
	 * evidence that a larger sync already happened. Deliberately fires on
	 * the first successful batch rather than waiting for a full multi-page
	 * sync to finish, so an interrupted sync (browser closed mid-way,
	 * network drop) still leaves accurate, resilient progress behind.
	 */
	public static function mark_catalog_synced( $count ) {
		$count = (int) $count;
		if ( $count <= 0 ) {
			return;
		}

		update_option( self::option_name( self::CATALOG_SYNCED_AT_OPTION ), time(), false );
		$count_key = self::option_name( self::CATALOG_SYNCED_COUNT_OPTION );
		$existing  = (int) get_option( $count_key, 0 );
		update_option( $count_key, max( $existing, $count ), false );
	}

	public static function has_synced_catalog() {
		return (int) get_option( self::option_name( self::CATALOG_SYNCED_COUNT_OPTION ), 0 ) > 0;
	}

	/**
	 * CP2A-14/15: true once AICC's own automatic, composite technical
	 * verification has completed -- see maybe_run_technical_verification().
	 * A durable, one-way-ratchet fact exactly like has_synced_catalog()
	 * above: once true, it is never re-checked or allowed to become false
	 * again (this product tracks "the integration was proven to work," a
	 * historical fact, not "is it STILL working right now" -- the latter
	 * is a genuinely different, ongoing-health question that
	 * widget_storefront_status/Ask Reco's own diagnostics already answer
	 * separately, using real shopper-traffic recency, and this round does
	 * not touch that).
	 *
	 * IMPORTANT, precise claim (CP2A-15 owner clarification): this proves
	 * AICC's widget-registration code attaches to the real WooCommerce
	 * hook, AICC's rendering code produces the real widget container
	 * markup, and the real recommendation-resolution pipeline (Plugin
	 * route -> Backend) returns a valid response -- three real, local/
	 * in-process, deterministic facts. It does NOT prove that a real
	 * browser actually requested and rendered that markup inside the
	 * active theme's real page (a theme can override the single-product
	 * template and never call that hook at all; CSS/JS on a real page
	 * could still hide the result). That is exactly why the merchant-
	 * facing checklist step is labeled "Verify recommendation setup," not
	 * "storefront verified" or any wording implying an observed render --
	 * see get_steps()'s own 'verify' stage.
	 */
	public static function has_technical_verification() {
		return (int) get_option( self::option_name( self::TECHNICAL_VERIFICATION_OPTION ), 0 ) > 0;
	}

	/**
	 * CP2A-14: real, non-throttled attempts maybe_run_technical_verification()
	 * has actually made so far (never incremented for the "nothing meaningful
	 * yet" / throttled-skip branches -- only when a real rest_do_request()
	 * dispatch actually happened).
	 */
	public static function technical_verification_attempts() {
		return (int) get_option( self::option_name( self::TECHNICAL_VERIFICATION_ATTEMPT_COUNT_OPTION ), 0 );
	}

	/**
	 * CP2A-14: the task's required "environment prevented automated
	 * verification" distinction, in the only form this architecture can
	 * actually produce it. rest_do_request() is an in-process dispatch with
	 * no real network hop back to this site, so the "loopback blocked/rate-
	 * limited/cached/intercepted" hosting failure class this round explicitly
	 * worried about cannot occur here by construction -- there is nothing
	 * for a maintenance/security plugin to intercept. What CAN still fail to
	 * resolve automatically is a genuinely broken integration, or a store
	 * whose only configured network dependency (its own AICC Backend) is
	 * itself unreachable. Either way, a handful of real attempts with no
	 * success is the signal that this has stopped being "hasn't had a
	 * chance yet" and become the exceptional case the task requires a
	 * fallback for -- surfaced in get_steps() by showing the "View
	 * storefront" manual CTA only past this threshold, never on the normal
	 * happy path.
	 */
	public static function is_technical_verification_stuck() {
		return ! self::has_technical_verification()
			&& self::technical_verification_attempts() >= self::TECHNICAL_VERIFICATION_STUCK_THRESHOLD;
	}

	/**
	 * CP2A-14 (owner-observed defect): the previous round's "Verify your
	 * storefront" step only ever completed once a REAL shopper's browser
	 * happened to render the widget on a real product page -- a fully,
	 * correctly configured, zero-traffic store could stay capped below
	 * 100% Technical Readiness indefinitely, which is not acceptable:
	 * shopper traffic is a business-activity signal, not a technical-
	 * readiness prerequisite.
	 *
	 * This performs a real, deterministic, IN-PROCESS, COMPOSITE technical
	 * check (CP2A-15): widget_integration_hook_registers() (the widget's
	 * registration code really attaches to WooCommerce's real rendering
	 * hook), widget_render_path_produces_markup() (the widget's rendering
	 * code really produces its real container markup), and finally the
	 * exact same recommendation-resolution pipeline a real shopper's
	 * browser would exercise (AICC_Widget::relay_get_recommendations() ->
	 * resolve_recommendations_response()), via WordPress's own internal
	 * REST dispatch (rest_do_request()) -- the
	 * SAME mechanism and the SAME _aicc_internal_probe exclusion marker
	 * AICC_Settings::compute_consumption_insight_uncached() already uses
	 * for an unrelated Dashboard card, reused here rather than building a
	 * second, parallel internal-dispatch mechanism. Deliberately NOT a
	 * loopback/wp_remote_get() request to this site's own storefront URL
	 * -- that was evaluated and rejected, because real hosting
	 * environments can block, rate-limit, cache, or have a security/
	 * maintenance plugin intercept exactly that kind of self-originated
	 * HTTP request, which would make verification fail for reasons
	 * entirely unrelated to whether the integration actually works.
	 * rest_do_request() dispatches the registered REST callback directly,
	 * inside this SAME PHP process -- there is no network hop back to
	 * this site at all, so that entire failure class cannot happen here.
	 * The one real remaining network dependency, if any, is this store's
	 * own configured AICC Backend -- the SAME dependency every other part
	 * of this plugin already has, not a new one this check introduces.
	 *
	 * A non-error response is treated as sufficient technical evidence
	 * even with zero recommendation partners returned (a brand-new
	 * catalog can genuinely have no co-purchase history yet) -- that is a
	 * DATA-availability fact, not a technical-integration one; this
	 * method only ever claims "the integration can function," never "it
	 * currently has rich data."
	 *
	 * Throttled (TECHNICAL_VERIFICATION_RETRY_INTERVAL) so a persistent
	 * failure cannot repeatedly hit the Backend on every single page
	 * load -- mirrors AICC_API_Client::ensure_store_registered()'s own
	 * "safe to call on every admin load, but only hits the network when
	 * stale" discipline. Safe/cheap to call unconditionally: every branch
	 * before the real network-touching attempt is a single local option
	 * read.
	 *
	 * @return bool True if verification is (now, or already was) complete.
	 */
	public static function maybe_run_technical_verification() {
		if ( self::has_technical_verification() ) {
			return true;
		}
		if ( ! class_exists( 'AICC_API_Client' ) || ! AICC_API_Client::is_registered() || ! self::has_synced_catalog() ) {
			return false; // Nothing meaningful to verify yet -- never counted as a failure.
		}
		if ( ! function_exists( 'wc_get_products' ) || ! class_exists( 'WP_REST_Request' ) || ! class_exists( 'AICC_Widget' ) ) {
			return false;
		}

		$last_attempt_key = self::option_name( self::TECHNICAL_VERIFICATION_LAST_ATTEMPT_OPTION );
		$last_attempt      = (int) get_option( $last_attempt_key, 0 );
		if ( ( time() - $last_attempt ) < self::TECHNICAL_VERIFICATION_RETRY_INTERVAL ) {
			return false; // Tried recently; let the throttle elapse before hitting the Backend again.
		}
		update_option( $last_attempt_key, time(), false );

		$candidates = wc_get_products( array(
			'status'   => 'publish',
			'orderby'  => 'date',
			'order'    => 'DESC',
			'limit'    => 5,
			'return'   => 'ids',
		) );
		if ( empty( $candidates ) ) {
			return false; // No real product to probe against yet -- not an integration failure, just nothing to check, so it must not count toward is_technical_verification_stuck()'s attempt threshold either.
		}

		// Only counted once a real rest_do_request() dispatch is actually
		// about to happen -- the throttle-skip and no-candidates branches
		// above are "hasn't had a chance yet," not a real attempt, and must
		// never count toward is_technical_verification_stuck().
		$attempt_count_key = self::option_name( self::TECHNICAL_VERIFICATION_ATTEMPT_COUNT_OPTION );
		update_option( $attempt_count_key, 1 + (int) get_option( $attempt_count_key, 0 ), false );

		// CP2A-15 (owner clarification): a successful REST dispatch alone
		// only proves the recommendation-resolution PIPELINE works -- it
		// says nothing about whether a real product page would actually
		// attach the widget to WooCommerce's own rendering hook, or
		// whether the widget's own rendering code still produces the
		// expected container markup. Both are real, deterministic, LOCAL
		// facts this plugin's own code can prove without a browser --
		// composed here as two additional gates before the REST probe
		// below. See widget_integration_hook_registers() and
		// widget_render_path_produces_markup() for what each actually
		// proves, and has_technical_verification()'s own docblock for what
		// even this composite check still cannot prove (an active theme
		// silently skipping/overriding that hook, or CSS/JS hiding the
		// rendered widget) -- which is exactly why the merchant-facing
		// "Verify recommendation setup" label and copy never claim a real
		// browser render was observed.
		if ( ! self::widget_integration_hook_registers() ) {
			return false;
		}
		if ( ! self::widget_render_path_produces_markup() ) {
			return false;
		}

		// Same bounded wall-clock budget, same reasoning, as
		// AICC_Settings::compute_consumption_insight_uncached(): each
		// candidate can trigger a real v2 attempt + legacy fallback, each
		// with its own multi-second network timeout -- a hard budget
		// bounds the worst case regardless of how slow any one call is.
		$budget_start   = microtime( true );
		$budget_seconds = 3.0;
		foreach ( $candidates as $product_id ) {
			if ( ( microtime( true ) - $budget_start ) > $budget_seconds ) {
				break;
			}
			$request = new WP_REST_Request( 'GET', '/aicc/v1/recommendations/' . (int) $product_id );
			$request->set_param( 'limit', 1 );
			// Marks this as AICC's OWN technical probe, never a real
			// shopper's browser -- the exact same flag/contract
			// class-aicc-widget.php's relay_get_recommendations() already
			// enforces for the Dashboard's unrelated consumption-insight
			// probe (see that method's own docblock).
			$request->set_param( '_aicc_internal_probe', true );
			$response = rest_do_request( $request );
			if ( $response && ! $response->is_error() ) {
				update_option( self::option_name( self::TECHNICAL_VERIFICATION_OPTION ), time(), false );
				return true;
			}
		}
		return false; // Genuine failure (or transient) -- retried after the throttle interval; "View storefront" stays available as the exceptional manual fallback meanwhile.
	}

	/**
	 * CP2A-15: proves AICC_Widget's own registration logic would actually
	 * attach render_widget() to WooCommerce's real woocommerce_after_
	 * single_product_summary hook, at a sane, non-conflicting priority --
	 * the exact code register_product_summary_hook() runs on every real
	 * front-end 'wp' request (see that method's own docblock in
	 * class-aicc-widget.php). Exercised here on a throwaway AICC_Widget
	 * instance from this admin-side request, where 'wp' (and therefore
	 * that real registration) never otherwise fires.
	 *
	 * Safe for the same reason AICC_Catalog::ajax_preview_recommendations()
	 * already constructs its own throwaway `new AICC_Widget()` for an
	 * admin-side diagnostic call: an admin-ajax/admin-page request never
	 * also serves a front-end product template in the same PHP process, so
	 * a throwaway instance's hook registrations can never double up with a
	 * later real one. register_product_summary_hook() is already wrapped
	 * in AICC_Fail_Soft internally, so a third-party filter it reads
	 * (has_action() on WooCommerce's own tabs callback) throwing cannot
	 * propagate out of this call.
	 *
	 * What this proves: the hook attaches. What it does NOT prove: that
	 * the active theme's actual single-product template still calls
	 * woocommerce_after_single_product_summary at all (a theme can
	 * override the template and drop it), or that no CSS/JS on that real
	 * page subsequently hides the rendered widget.
	 */
	private static function widget_integration_hook_registers() {
		if ( ! method_exists( 'AICC_Widget', 'register_product_summary_hook' ) || ! method_exists( 'AICC_Widget', 'render_widget' ) ) {
			return false;
		}
		$widget = new AICC_Widget();
		$widget->register_product_summary_hook();
		return false !== has_action( 'woocommerce_after_single_product_summary', array( $widget, 'render_widget' ) );
	}

	/**
	 * CP2A-15: proves AICC_Widget's own rendering code path actually
	 * produces the real widget container markup (the "aicc-fbt" shell
	 * widget.js later populates client-side with real recommendation
	 * data), not merely that the method exists. render_widget() takes no
	 * product-specific or template-dependent input -- confirmed by reading
	 * render_widget_markup(): only current plugin settings and static
	 * strings -- so calling it on a throwaway instance and capturing via
	 * output buffering is safe and deterministic, with nothing ever
	 * reaching a real page. render_widget() is already wrapped in
	 * AICC_Fail_Soft internally.
	 *
	 * What this does NOT prove: that a real browser actually requested and
	 * rendered this markup inside the active theme's real page layout.
	 */
	private static function widget_render_path_produces_markup() {
		if ( ! method_exists( 'AICC_Widget', 'render_widget' ) ) {
			return false;
		}
		$widget = new AICC_Widget();
		ob_start();
		$widget->render_widget();
		$markup = ob_get_clean();
		return is_string( $markup ) && false !== strpos( $markup, 'aicc-fbt' );
	}

	/**
	 * CP2A-13 (owner-observed friction, section 8): "connection succeeds
	 * -> AICC automatically begins catalog/order synchronization" -- true
	 * only the one time a registered store has never synced at all, so
	 * the Settings page's own JS (see class-aicc-catalog.php's
	 * enqueue_admin_scripts()) never re-triggers sync automatically on
	 * every later page load, only the one moment it's actually needed.
	 * Extracted into its own method (rather than left inline in the
	 * wp_localize_script() call) so this decision has direct test
	 * coverage without needing to parse localized script output.
	 *
	 * CP2A-16 (owner-identified gating defect): "connection succeeds" here
	 * means the real COMMERCIAL connection (AICC_License_Client::
	 * has_commercial_connection()), not merely AICC_API_Client::
	 * is_registered() -- that technical flag can become true via the
	 * automatic admin_init shadow re-registration (see ensure_store_
	 * registered()) with no purchase, license, or merchant action at all.
	 * Both conditions are required: registered (so there IS a store_id to
	 * sync against) AND commercially connected (so a pre-purchase shadow
	 * registration can never, by itself, auto-start syncing a merchant's
	 * real catalog to the Backend).
	 */
	public static function should_auto_sync() {
		if ( ! class_exists( 'AICC_License_Client' ) || ! AICC_License_Client::has_commercial_connection() ) {
			return false; // Fail closed: never auto-sync without a confirmed commercial connection.
		}
		if ( ! AICC_API_Client::is_registered() || self::has_synced_catalog() ) {
			return false;
		}
		// Owner Acceptance blocker (8992, infinite auto-sync loop): "never
		// synced" alone is NOT enough reason to start another sync. An
		// empty catalog, a stable needs-attention state, a failure still
		// inside its backoff window, or a sync already holding the lease
		// each mean "do not auto-start" -- see AICC_Sync_State.
		return AICC_Sync_State::auto_sync_allowed();
	}

	/**
	 * Published, in-stock products, capped at 2 (all anyone needs to know
	 * is "none", "one" or "enough"). Matches what the Backend's own
	 * recommendation tiers actually draw from: every tier excludes the
	 * source product, deleted rows and out-of-stock rows, and non-publish
	 * products are rejected at the sync boundary. So ONE such product can be
	 * synced and verified but has nothing to recommend alongside it; TWO is
	 * the real minimum for any recommendation to exist.
	 */
	public static function recommendable_product_count() {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return 0;
		}
		$ids = wc_get_products( array(
			'status'       => 'publish',
			'stock_status' => array( 'instock', 'onbackorder' ),
			'limit'        => 2,
			'return'       => 'ids',
		) );
		return is_array( $ids ) ? count( $ids ) : 0;
	}

	/**
	 * CP2A-13: a real published product's own permalink, for the "Verify
	 * your storefront" checklist step's "View storefront" CTA -- the
	 * widget only ever renders on an actual product page (see
	 * class-aicc-widget.php), so sending the merchant to the bare
	 * storefront homepage would not verify anything at all. Falls back to
	 * the shop page, then the home page, for the rare case of a catalog
	 * with no published products yet (nothing to verify against either
	 * way, but the link must still go somewhere real).
	 */
	public static function representative_product_url() {
		$products = get_posts( array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'fields'         => 'ids',
		) );
		if ( ! empty( $products ) ) {
			$permalink = get_permalink( $products[0] );
			if ( $permalink ) {
				return $permalink;
			}
		}
		$shop_page_id = function_exists( 'wc_get_page_id' ) ? wc_get_page_id( 'shop' ) : 0;
		if ( $shop_page_id > 0 ) {
			$shop_url = get_permalink( $shop_page_id );
			if ( $shop_url ) {
				return $shop_url;
			}
		}
		return home_url( '/' );
	}

	// Stage 3 fix: the Dashboard's "Last Sync" status value was hardcoded
	// to the literal string "Not synced yet", unconditionally, regardless
	// of real state -- never wired to this already-recorded timestamp at
	// all. 0 means never synced (mark_catalog_synced() only ever writes a
	// real time() value, never 0).
	public static function get_catalog_synced_at() {
		return (int) get_option( self::option_name( self::CATALOG_SYNCED_AT_OPTION ), 0 );
	}

	/**
	 * Stage 8 (final launch hardening) -- public accessor for compatibility/
	 * support diagnostics (AICC_Compatibility_Diagnostics), added so that
	 * class doesn't need to duplicate this option's name/namespacing
	 * scheme itself. A plain count of synced products, never product
	 * content.
	 */
	public static function get_catalog_synced_count() {
		return (int) get_option( self::option_name( self::CATALOG_SYNCED_COUNT_OPTION ), 0 );
	}

	/** Call after a confirmed successful Recommendation Preview response. */
	public static function mark_preview_used() {
		update_option( self::option_name( self::PREVIEW_USED_AT_OPTION ), time(), false );
	}

	public static function has_used_preview() {
		return (bool) get_option( self::option_name( self::PREVIEW_USED_AT_OPTION ), false );
	}

	/**
	 * One-way ratchet: record that real backend activity (an order, an
	 * impression, or a click) has been observed at least once. Orders and
	 * events are append-only on the backend, so this can never legitimately
	 * become false again — meaning it is safe to trust the cached value
	 * whenever the live check can't be made (network error, timeout).
	 *
	 * @param array $summary The result of AICC_Settings::fetch_dashboard_summary().
	 */
	public static function record_activity_signal( array $summary ) {
		$live_activity = 'ok' === ( $summary['status'] ?? '' ) && (
			(int) ( $summary['data']['orders_count'] ?? 0 ) > 0
			|| (int) ( $summary['data']['impressions_count'] ?? 0 ) > 0
			|| (int) ( $summary['data']['clicks_count'] ?? 0 ) > 0
		);

		if ( $live_activity ) {
			update_option( self::option_name( self::ACTIVITY_OBSERVED_OPTION ), '1', false );
		}
	}

	public static function has_observed_activity() {
		return '1' === get_option( self::option_name( self::ACTIVITY_OBSERVED_OPTION ), '' );
	}

	/**
	 * UI/UX and Semantic Cold-Start Completion Round (§7) -- Reco's
	 * 'celebrate' avatar state was previously unreachable (see
	 * class-aicc-reco.php's own historical docblock) because no field
	 * anywhere in this codebase marked a real, truthful, one-time merchant
	 * milestone. `has_observed_activity()` above already IS exactly that:
	 * a genuine, already-existing, one-way ratchet recording "has this
	 * Store's real backend activity (an order, impression, or click) ever
	 * been observed at least once" -- never fabricated for this purpose,
	 * reused as-is. This second, independent one-way flag tracks only
	 * whether Reco has ALREADY shown the one-time celebration for that
	 * real milestone, so it fires exactly once, ever, per Store -- never
	 * repeatedly on every later Reco interaction once the underlying
	 * activity signal is (permanently) true.
	 */
	public static function has_celebrated_first_activity() {
		return '1' === get_option( self::option_name( self::RECO_CELEBRATED_FIRST_ACTIVITY_OPTION ), '' );
	}

	/**
	 * Red-team-confirmed fix (UI/UX and Semantic Cold-Start Completion
	 * Round §29): the original design paired a separate
	 * `has_celebrated_first_activity()` READ with a later
	 * `mark_celebrated_first_activity()` WRITE -- a real check-then-act
	 * race. Two near-simultaneous Reco requests (two open tabs, a
	 * double-click, two PHP-FPM workers) could both read "not yet
	 * celebrated" before either had written the flag, and both go on to
	 * show the celebration. Fixed by making the CLAIM ITSELF the atomic
	 * primitive: `add_option()` only actually inserts a new row when the
	 * option name does not already exist -- backed by `wp_options`' own
	 * real `UNIQUE KEY option_name` constraint, not merely a value
	 * comparison -- so of two concurrent callers racing to claim this
	 * exact option row, the database guarantees exactly one `add_option()`
	 * call succeeds (returns `true`) and the other fails (returns
	 * `false`), regardless of request timing. Callers must use the
	 * BOOLEAN RETURN VALUE of this method as the actual gate -- never
	 * call `has_celebrated_first_activity()` first and this method
	 * second, which would silently reintroduce the exact race being
	 * fixed here.
	 */
	public static function try_claim_celebration_of_first_activity() {
		return (bool) add_option( self::option_name( self::RECO_CELEBRATED_FIRST_ACTIVITY_OPTION ), '1', '', false );
	}

	/**
	 * 14-Day Value Report round (docs/product/14-day-value-report-spec.md
	 * §1, §3 "Days since activation"): the anchor for "Day X of 14" and the
	 * refund-window date. The spec's PREFERRED anchor is the Backend's own
	 * `stores.created_at` (set once at first `POST /v1/stores/register`) --
	 * but as of this round no Backend endpoint exposes that value to the
	 * Plugin at all: `AICC_API_Client::ensure_store_registered()`'s 2xx
	 * response handling reads only `store.store_id` (see that method's own
	 * body), never a created_at/activated_at field, and nothing persists
	 * one locally. Per the spec's own Section 3 instruction ("Extends,
	 * does not duplicate: ... the natural home for any new Value-Report-
	 * specific milestone tracking"), this is a deliberate, disclosed,
	 * Plugin-local fallback -- NOT a reuse of an existing timestamp.
	 *
	 * It is specifically NOT AICC_API_Client::REG_AT_OPTION
	 * ('aicc_registered_at') despite that option's name suggesting "first
	 * registration": ensure_store_registered() unconditionally overwrites
	 * it to time() on EVERY successful call, including the once-a-day
	 * throttled passive background reconnect (maybe_register_on_admin_load()
	 * -> ensure_store_registered( false )) -- so it silently drifts forward
	 * roughly once a day and cannot anchor a stable 14-day window. This
	 * class's own CATALOG_SYNCED_AT_OPTION and PREVIEW_USED_AT_OPTION have
	 * the identical problem in the other direction: both are intentionally
	 * "most recent" timestamps (the Dashboard's own "Last Sync"/"last
	 * preview" displays), overwritten on every call, not "first ever" --
	 * using either as a 14-day anchor would let a routine manual re-sync
	 * or a second preview view reset the merchant's countdown.
	 *
	 * This is therefore a genuinely NEW one-way-ratchet milestone (same
	 * add_option()-idempotent-claim pattern as
	 * try_claim_celebration_of_first_activity() above -- race-safe via
	 * wp_options' own UNIQUE KEY option_name constraint, not a
	 * check-then-act read/write pair). It self-initializes the first time
	 * it is read for a store that is connected but has no anchor yet --
	 * this covers both a brand new activation going forward, and an
	 * existing pre-feature install being upgraded into a Plugin version
	 * that now has the Value Report (such a store's "Day 1" starts
	 * counting from whenever it first loads this feature, the best honest
	 * approximation available with no real historical activation
	 * timestamp to fall back on). Returns 0 for a store that has never
	 * connected at all -- the Value Report has no anchor, and therefore no
	 * "Day X of 14," before first activation.
	 *
	 * CP2A-9: this TODO is now resolved -- not via the Backend's
	 * stores.created_at (still not exposed), but via the Control Plane's
	 * own license.issued_at, propagated through both the manual /activate
	 * response and the Connect AICC poll response (see
	 * AICC_License_Client::get_license_issued_at()). That IS the
	 * authoritative "eligible initial purchase" date the product
	 * requirement actually calls for -- arguably more correct than
	 * stores.created_at would have been, since a store could in principle
	 * be re-registered with Backend independently of when its license was
	 * bought. When known, it now REPLACES (not just seeds) whatever this
	 * option already held, including a value this method itself
	 * self-initialized to time() before this fix shipped -- that old
	 * value was always documented as a disclosed approximation for
	 * exactly this gap, not a promise never to be corrected. Correcting
	 * toward the true, earlier purchase date only ever SHORTENS the
	 * remaining guarantee window, never extends it, so this can't be used
	 * to retroactively shrink a merchant's guarantee period below what an
	 * honest reading of their actual purchase date would give them -- it
	 * only fixes the case where they were incorrectly given MORE time than
	 * the 14-day policy intends, by having the clock start late.
	 *
	 * The self-initializing time()-based fallback below still exists for
	 * the one remaining honest gap: a site that activated via a manual key
	 * against an OLDER Control Plane HEAD that never sent issued_at at all
	 * (get_license_issued_at() returns '' in that case) -- no real
	 * historical timestamp is recoverable for that store, so "whenever it
	 * first loaded this feature" remains the best available approximation,
	 * same as before this round.
	 */
	public static function get_value_report_anchor_at() {
		$key = self::option_name( self::VALUE_REPORT_ANCHOR_OPTION );

		$issued_at_raw = AICC_License_Client::get_license_issued_at();
		if ( '' !== $issued_at_raw ) {
			$issued_at_ts = strtotime( $issued_at_raw . ' UTC' );
			if ( $issued_at_ts && $issued_at_ts !== (int) get_option( $key, 0 ) ) {
				update_option( $key, $issued_at_ts, false );
			}
			if ( $issued_at_ts ) {
				return $issued_at_ts;
			}
		}

		$existing = (int) get_option( $key, 0 );
		if ( $existing > 0 ) {
			return $existing;
		}
		if ( ! AICC_API_Client::is_registered() ) {
			return 0;
		}
		// add_option() is a no-op (returns false) if another concurrent
		// request already won the claim -- re-reading afterward always
		// returns whichever value actually won, exactly like
		// try_claim_celebration_of_first_activity()'s own race-safety.
		add_option( $key, time(), '', false );
		return (int) get_option( $key, time() );
	}

	// -------------------------------------------------------------------------
	// Canonical step list — pure data, no HTML. render_setup_checklist() in
	// AICC_Settings is a renderer only; this is the actual state machine.
	// -------------------------------------------------------------------------

	/**
	 * Merchant-facing explanation for the "Sync your store data" stage,
	 * driven by the real sync state. Never an error for an empty store.
	 */
	private static function sync_step_hint( $is_connected = true ) {
		// R5 (C-4): every hint below describes the state its step is IN. The default branch used to answer "Products synchronized." for a store that had synced nothing
		// (and, on an unconnected store, the empty-catalog sentence claimed "AICC is connected and ready"): a done-state sentence next to "0 of 4 steps complete".
		if ( ! self::has_synced_catalog() && ! $is_connected ) {
			return __( 'Your products can be synced once your store is connected.', 'copilt-recommendations-for-woocommerce' );
		}
		switch ( AICC_Sync_State::catalog_state() ) {
			case 'empty':
				return __( "Copilt is connected and ready. This store just doesn't have any products yet. Add and publish a product and syncing will start automatically. Nothing is broken.", 'copilt-recommendations-for-woocommerce' );
			case 'needs_attention':
				return __( "Syncing needs attention: Copilt couldn't finish after several automatic attempts. Nothing is lost; use Retry Sync Products.", 'copilt-recommendations-for-woocommerce' );
			case 'syncing':
				// Launch fix (fresh-merchant review S9): the first catalog sync is driven by this admin page; closing the tab pauses it until the next visit.
				return __( 'Syncing your products now…', 'copilt-recommendations-for-woocommerce' ) . ' ' . __( 'Keep this page open until it finishes.', 'copilt-recommendations-for-woocommerce' );
			default:
				// The order-history import runs in the background and does NOT
				// block readiness (recommendations work as soon as the catalog
				// is synced and verified), so this must never claim the history
				// is complete before it actually is.
				if ( ! self::has_synced_catalog() ) {
					return __( 'Your products have not been synced yet. Use Sync Products to start.', 'copilt-recommendations-for-woocommerce' );
				}
				if ( class_exists( 'AICC_Historical_Backfill' ) ) {
					$history = AICC_Historical_Backfill::get_public_state()['status'];
					if ( 'running' === $history ) {
						return __( 'Products synced. Importing your store history in the background. Recommendations already work while it continues.', 'copilt-recommendations-for-woocommerce' );
					}
					if ( 'failed' === $history ) {
						return __( 'Products synced. The order-history import needs attention. Use Retry Import below. Your Copilt connection is fine.', 'copilt-recommendations-for-woocommerce' );
					}
					if ( 'completed' === $history || AICC_Historical_Backfill::has_completed_backfill() ) {
						return __( 'Products and order history synchronized.', 'copilt-recommendations-for-woocommerce' );
					}
					return __( 'Products synchronized.', 'copilt-recommendations-for-woocommerce' );
				}
				return __( 'Products synchronized.', 'copilt-recommendations-for-woocommerce' );
		}
	}

	private static function ready_step_hint( $is_connected, $tracking_enabled, $widget_verified ) {
		if ( $is_connected && self::has_synced_catalog() && $tracking_enabled && $widget_verified && self::recommendable_product_count() < 2 ) {
			return __( "Copilt is live. Add at least one more published, in-stock product so there's something to recommend alongside it.", 'copilt-recommendations-for-woocommerce' );
		}
		// R5 (C-4): the done sentence only when the step IS done (the same condition as get_steps()' 'done' for this step); until then it says what is still missing.
		if ( $is_connected && self::has_synced_catalog() && $tracking_enabled && $widget_verified && self::recommendable_product_count() >= 2 ) {
			return __( 'Recommendations are ready and live for shoppers.', 'copilt-recommendations-for-woocommerce' );
		}
		return __( 'Recommendations go live once the steps above are complete.', 'copilt-recommendations-for-woocommerce' );
	}

	/**
	 * CP2A-10 (owner UX decision): replaces the old 5-step "Getting
	 * Started" checklist. The old list mixed real setup ACTIONS (connect,
	 * sync, enable tracking, click preview) with a passive SYSTEM STATE
	 * ("Wait for First Orders" -- has_observed_activity(), which depends
	 * entirely on a shopper doing something, never on anything the
	 * merchant or AICC can DO) inside one 5-item completion count. A fully
	 * set-up store with genuinely zero shopper traffic could therefore
	 * never show "all steps complete" -- exactly the "manufactured
	 * percentage from passive future activity" this round's requirements
	 * explicitly forbid (see also calculate_store_health_score() in
	 * class-aicc-settings.php, which had the identical bug in its scoring
	 * formula, fixed in the same round).
	 *
	 * These 4 stages are ALL genuine technical setup/verification facts --
	 * every one of them CAN reach true without a single real shopper ever
	 * visiting the store. "Wait for First Orders" is not here: it is
	 * rendered as its own separate "What happens next" section (see
	 * render_setup_checklist()) once these 4 are done, worded as
	 * information, not as a 5th incomplete task.
	 *
	 * Historical order-history backfill is deliberately NOT one of these
	 * gates (despite Stage 2's own product-facing description mentioning
	 * "relevant order history") -- AICC_Historical_Backfill::
	 * has_completed_backfill()'s own docblock already documents exactly
	 * why: it is a one-way ratchet that is only ever true after a backfill
	 * run actually completes, with no way to distinguish "nothing to
	 * backfill" from "never checked," so wiring it into a REQUIRED gate
	 * risks reintroducing the identical permanent-incompleteness bug this
	 * round exists to remove. It remains its own separately-labeled
	 * indicator elsewhere on the Dashboard.
	 *
	 * @param bool   $is_connected      Backend-confirmed registration status.
	 * @param bool   $tracking_enabled  Current Enable Tracking setting.
	 * @param bool   $widget_verified   CP2A-14: AICC's own automatic technical
	 *                                  storefront verification
	 *                                  (has_technical_verification(), driven by
	 *                                  maybe_run_technical_verification()) --
	 *                                  NOT the local "widget enabled" toggle,
	 *                                  and deliberately NOT the real-shopper
	 *                                  activity signal (aicc_widget_last_verified_at
	 *                                  / widget_storefront_status), which still
	 *                                  answers its own separate "has a real
	 *                                  shopper recently exercised this"
	 *                                  question for Ask Reco diagnostics and
	 *                                  Dashboard health rows, untouched here.
	 * @param string $connect_url       Nonced Connect Store action URL.
	 * @return array List of stages: key, label, hint, done, link, cta.
	 */
	public static function get_steps( $is_connected, $tracking_enabled, $widget_verified, $connect_url ) {
		return array(
			array(
				'key'   => 'connect',
				'label' => __( 'Connect your store', 'copilt-recommendations-for-woocommerce' ),
				// R5 (C-4): the "established" sentence is the DONE state; a store that is not connected says so.
				'hint'  => $is_connected
					? __( 'Copilt account/store connection established.', 'copilt-recommendations-for-woocommerce' )
					: __( 'Your store is not connected to Copilt yet. Connect it to get started.', 'copilt-recommendations-for-woocommerce' ),
				'done'  => (bool) $is_connected,
				'link'  => $connect_url,
				'cta'   => __( 'Get Started', 'copilt-recommendations-for-woocommerce' ),
			),
			array(
				'key'   => 'sync',
				'label' => __( 'Sync your store data', 'copilt-recommendations-for-woocommerce' ),
				'hint'  => self::sync_step_hint( (bool) $is_connected ),
				'done'  => self::has_synced_catalog(),
				// An empty store has nothing to go and sync -- the hint says
				// so plainly, and a button next to "nothing you need to
				// click" would contradict it.
				'link'  => 'empty' === AICC_Sync_State::catalog_state() ? '' : '#aicc-operation-catalog',
				'cta'   => 'empty' === AICC_Sync_State::catalog_state() ? '' : __( 'Go to Sync', 'copilt-recommendations-for-woocommerce' ),
			),
			array(
				'key'   => 'verify',
				// CP2A-15 (owner clarification): "Verify your storefront"
				// implied -- and the old hint text said outright -- that a
				// real browser had rendered the widget on a real page. The
				// automatic check this step reports on (see
				// maybe_run_technical_verification()) proves the
				// integration CAN function (hook attaches, markup renders,
				// the recommendation pipeline responds); it does not and
				// cannot prove a real storefront browser actually rendered
				// it. Relabeled to a claim this step can actually back up,
				// per the owner's own preferred concept, and to avoid
				// exposing implementation details ("hook registration",
				// "REST probe") to a normal merchant.
				'label' => __( 'Verify recommendation setup', 'copilt-recommendations-for-woocommerce' ),
				// CP2A-14 (readiness independence): this step used to only
				// ever complete once a REAL shopper happened to view a
				// product page -- a fully set-up, zero-traffic store could
				// stay pending indefinitely, and the CP2A-13 hint text below
				// actively told the merchant to go wait for/cause that
				// visit. Now AICC verifies this itself automatically (see
				// maybe_run_technical_verification(), triggered right after
				// sync completes) -- there is normally nothing for the
				// merchant to do or click here at all. "View storefront" is
				// demoted to an EXCEPTIONAL manual fallback, shown only once
				// is_technical_verification_stuck() reports several real
				// automatic attempts have not completed -- never the normal
				// happy-path CTA.
				'hint'  => ( (bool) $tracking_enabled && (bool) $widget_verified )
					? __( 'Tracking enabled and recommendation setup verified automatically.', 'copilt-recommendations-for-woocommerce' )
					: ( self::is_technical_verification_stuck()
						? __( 'Automatic verification has not completed yet. Open a real product page once so Copilt can confirm your recommendation setup.', 'copilt-recommendations-for-woocommerce' )
						: __( 'Copilt verifies your recommendation setup automatically once your store data finishes syncing - no action needed.', 'copilt-recommendations-for-woocommerce' ) ),
				'done'  => (bool) $tracking_enabled && (bool) $widget_verified,
				// Empty on the normal automatic happy path (nothing to
				// click); only populated once stuck, as the exceptional
				// fallback. Still links to an ACTUAL PRODUCT page, not the
				// bare storefront homepage, when shown -- the widget only
				// ever renders on woocommerce_after_single_product_summary
				// (and cart), per class-aicc-widget.php.
				'link'  => self::is_technical_verification_stuck() ? self::representative_product_url() : '',
				'cta'   => self::is_technical_verification_stuck() ? __( 'View storefront', 'copilt-recommendations-for-woocommerce' ) : '',
			),
			array(
				'key'   => 'ready',
				'label' => __( 'Start recommendations', 'copilt-recommendations-for-woocommerce' ),
				'hint'  => self::ready_step_hint( (bool) $is_connected, (bool) $tracking_enabled, (bool) $widget_verified ),
				// Deliberately not a fifth independent gate -- once the
				// store is connected, synced, and its storefront rendering
				// is verified, recommendations ARE live by construction
				// (there is no further technical precondition this product
				// tracks beyond those three). This stage exists to give the
				// merchant an honest "4 of 4 -- ready" moment rather than
				// stopping the checklist at 3 of 3, which reads as
				// unfinished even though nothing further is actually
				// required.
				// "Synced" and "has something to recommend" are different
				// facts: a store whose only product is the one just synced
				// has nothing to show alongside it, so it is not claimed
				// ready until at least two recommendable products exist.
				'done'  => (bool) $is_connected && self::has_synced_catalog() && (bool) $tracking_enabled && (bool) $widget_verified && self::recommendable_product_count() >= 2,
				'link'  => '',
				'cta'   => '',
			),
		);
	}
}
