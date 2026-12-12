<?php
defined( 'ABSPATH' ) || exit;

/**
 * Reco — the conversational interpretation/action layer on top of the
 * Dashboard (Active-Copilt round, 2026-07-30). Architecture split (kept
 * deliberately separate, per this round's own instructions):
 *
 *   - Store context collection: AICC_Settings::get_reco_context() (cheap,
 *     local-only reads — used by every intent). Round 4 (2026-07-30) adds
 *     ONE deliberate, disclosed exception: response_why_no_recommendations()
 *     and response_performance_funnel() lazily call AICC_Settings::
 *     get_recommendation_metrics_snapshot() (a short-cached wrapper around
 *     fetch_dashboard_summary()) -- but ONLY when one of those 2 specific
 *     questions is actually asked, never on every Reco message, and never
 *     uncached on repeated asks within the cache window. Every other
 *     intent remains exactly as before: local-only, no network call.
 *   - Intent handling: classify_intent() below — bounded, deterministic
 *     keyword/pattern matching against a fixed taxonomy. No LLM, no
 *     external API call, no network request of any kind.
 *   - Response construction: build_response() — a single, documented,
 *     frontend-neutral schema (see docs/reco-conversational-system.md
 *     "Response Contract"), grounded only in real AICC_Settings::
 *     get_reco_context() fields (plus the one disclosed metrics-snapshot
 *     exception above). Never fabricates urgency, confidence, revenue, or
 *     causality.
 *   - Action authorization: the AJAX handler itself — capability + nonce +
 *     per-user rate limit, matching this codebase's own existing pattern in
 *     class-aicc-catalog.php (ajax_bulk_sync()/ajax_preview_recommendations()).
 *   - Telemetry: log_reco_event() — coarse, local-only (wc_get_logger(),
 *     gated behind Debug Mode, matching class-aicc-widget.php's own
 *     log_operational_event() convention). Never logs raw question text,
 *     only the matched intent id, severity, and response type.
 *   - Future LLM adapter: deliberately NOT implemented this round (see
 *     docs/reco-hybrid-llm-rfc.md) — build_response()'s single call site is
 *     the seam a future provider-neutral adapter would replace, without
 *     touching the AJAX handler, the JS UI, or the response schema.
 *
 * Originally Tier 0 only (read/explain, per this round's own action-tier
 * rules): every non-Trend-Intelligence intent below returns information
 * and, at most, a safe navigation link to an existing Dashboard anchor,
 * and mutates nothing.
 *
 * Release-readiness audit correction (no longer Tier-0-only class-wide):
 * the Trend Intelligence `market_trend_*` intents added later DO perform
 * real, explicit, merchant-initiated Backend mutations --
 * `response_market_trend_check()`/`_refresh()` create or refresh a
 * persisted `TrendQuery`+result, `response_market_trend_save_product_idea()`
 * creates a `TrendProductIdea`, and `response_market_trend_watch()`/
 * un-watch add/remove a watchlist entry. None of these happen implicitly,
 * speculatively, or as a side effect of an unrelated question -- each is
 * triggered ONLY by the merchant's own explicit chat message asking for
 * that specific action (check/refresh/save/watch), exactly as if they had
 * clicked the equivalent button on the Dashboard, and each remains bounded
 * by the SAME gates every other Trend Intelligence surface already
 * enforces: the Plugin's own `AICC_Settings::is_trend_intelligence_enabled()`
 * flag, the authenticated-store credential every Backend call already
 * requires, and the Backend's own per-store quota/feature-flag checks
 * (a disabled or quota-exhausted Backend surface is handled as a normal,
 * gracefully-worded decline, never a crash or a silent no-op). The
 * `manage_woocommerce` capability this class's own `ajax_ask()` already
 * requires (see its own doc-comment below) was already sufficient for
 * these actions before this correction -- this note fixes the class's own
 * PREVIOUSLY INACCURATE self-description, not its actual authorization
 * behavior, which is unchanged.
 *
 * UI/UX and Semantic Cold-Start Completion Round (§7): the 'celebrate'
 * reco_state is now REACHABLE, wired to a real, truthful, one-time
 * milestone -- see `ajax_ask()`'s own override at the end of this file.
 * Historical note (round 4, 2026-07-30): it was previously kept
 * deliberately unreachable because no field in this codebase marked a
 * real one-time merchant milestone, and inventing one would have violated
 * that round's "never fabricate" rule. This round found one already
 * exists and was never fabricated for this purpose:
 * `AICC_Onboarding::has_observed_activity()`, a genuine, pre-existing,
 * one-way ratchet recording "has this Store's real backend activity (an
 * order, impression, or click) ever been observed at least once." The
 * FIRST time a Reco response is served after that ratchet is true (and
 * only that first time -- guarded by a second, independent one-way flag,
 * `AICC_Onboarding::has_celebrated_first_activity()`), this response's
 * `reco_state` is overridden to `celebrate`; every later response reverts
 * to whatever state its own intent handler assigned, exactly as before.
 */
class AICC_Reco {

	/**
	 * 14-Day Value Report round: AICC_Plugin::init_components() has always
	 * constructed exactly one AICC_Reco (`new AICC_Reco()`), relying on
	 * that being the only place this class is ever instantiated -- the
	 * constructor registers `wp_ajax_aicc_reco_ask`/`wp_ajax_aicc_reco_usage`
	 * unconditionally, so a second `new AICC_Reco()` anywhere else would
	 * register both AJAX handlers a second time and run them twice per
	 * request. The Value Report's dashboard rendering code (AICC_Settings)
	 * needs a real AICC_Reco instance too, to call its non-interactive
	 * card wrappers below -- this lazy singleton accessor is the safe way
	 * to share the SAME instance rather than constructing a second one.
	 * AICC_Plugin::init_components()'s own `new AICC_Reco()` call is
	 * updated to `AICC_Reco::instance()` (same file) so there is only ever
	 * one construction path, one set of registered hooks, regardless of
	 * how many callers now ask for the instance.
	 */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	const NONCE_ACTION       = 'aicc_admin_nonce'; // reuse the existing shared admin nonce (class-aicc-catalog.php) -- one nonce namespace for this page, not a second one invented here.
	const MAX_QUESTION_LENGTH = 300;
	const RATE_LIMIT_WINDOW   = 60;  // seconds
	const RATE_LIMIT_MAX      = 20;  // messages per window per user -- generous for a real conversation, well below anything that could matter for an authenticated admin-only feature.

	/** Coarse, local-only telemetry allowlist -- never the raw question text. */
	const TELEMETRY_EVENTS = array( 'reco_question_asked', 'reco_intent_matched', 'reco_unsupported_intent', 'reco_rate_limited' );

	/**
	 * Production Readiness Closure round (2026-07-30), Workstream F: usage
	 * measurement so future product decisions ("is Reco discovered, which
	 * intents fall to unsupported, does mobile differ from desktop") can be
	 * answered WITHOUT ever storing a conversation body. See ajax_track_
	 * usage() below for the full privacy contract. Every event name and
	 * every category value this endpoint will ever accept is enumerated
	 * here, at code-review time -- never derived from request input, so
	 * there is no way for a client to make this system store or count
	 * anything outside this fixed list, however it's called.
	 */
	const USAGE_OPTION = 'aicc_reco_usage_counters';
	// Red-team-style live-testing finding (2026-07-30): category values
	// must be plain [a-z0-9_-] identifiers, never containing a colon --
	// ajax_track_usage() runs every incoming category through
	// sanitize_key() before the whitelist check (correctly, since it's raw
	// request input), and sanitize_key() silently STRIPS any character
	// outside that set, including ':'. A colon-separated value like
	// 'launcher:desktop' therefore arrived as 'launcherdesktop' and never
	// matched this whitelist -- a real bug caught only by an actual live
	// browser interaction (POST + get_option() readback), not by the unit
	// test, which called increment_usage_counter() directly via
	// reflection and never exercised sanitize_key() at all. Fixed by
	// using underscores throughout, consistent with every other event's
	// category naming already in this list.
	const USAGE_EVENT_CATEGORIES = array(
		'reco_opened'               => array( 'launcher_desktop', 'launcher_mobile', 'signal_card_desktop', 'signal_card_mobile' ),
		'reco_closed'               => array( 'total' ),
		'reco_prompt_selected'      => array( 'starter_1', 'starter_2', 'starter_3', 'followup' ),
		'reco_intent_resolved'      => array(
			'status_check', 'daily_focus', 'blockers', 'whats_changed', 'explain_recommendation',
			'discovery_mode', 'evidence_sufficiency', 'consumption_pattern', 'configuration_help',
			'trust_privacy', 'onboarding_first_steps', 'trouble_widget', 'trouble_sync',
			'trouble_connection', 'trouble_general', 'why_no_recommendations', 'recommendations_active',
			'performance_funnel', 'metric_explanation',
			// Conversation-experience round (2026-07-31): 23 new families.
			'biggest_opportunity', 'needs_attention_first', 'next_best_action', 'what_should_i_do',
			'delivery_health', 'data_sufficiency', 'data_freshness', 'data_basis', 'shopper_learnings',
			'related_categories', 'shopper_patterns_changing', 'current_recommendations',
			'recommendation_coverage', 'catalog_health', 'catalog_visibility_issues',
			'merchandising_opportunities', 'pairing_bundle_opportunities', 'performing_well',
			'underperforming', 'performance_changed', 'business_outcome_monitoring',
			'capability_explorer', 'dashboard_navigation',
			// RFC's original PR3 (Trend Intelligence Ask Reco intents,
			// 2026-08-06): all 12 canonical `market_trend_*` intents from
			// the RFC's own appendix are whitelisted here, INCLUDING the 3
			// this round honestly declines to implement
			// (compare_products/find_catalog_matches/show_related -- see
			// response_market_trend_unavailable()) -- a merchant recognized
			// asking for one of those is still a real, countable resolution
			// event, distinct from a genuinely unmatched 'unsupported'
			// question.
			'market_trend_check_product', 'market_trend_check_category', 'market_trend_explain_score',
			'market_trend_explain_sources', 'market_trend_explain_freshness', 'market_trend_compare_products',
			'market_trend_find_catalog_matches', 'market_trend_save_product_idea', 'market_trend_watch',
			'market_trend_refresh', 'market_trend_next_action', 'market_trend_show_related',
		),
		'reco_intent_unsupported'   => array( 'total' ),
		'reco_response_rendered'    => array(
			'insight', 'status', 'checklist', 'diagnostic', 'funnel', 'metric', 'none',
			// Conversation-experience round (2026-07-31): 4 new component types (§7 of the RFC).
			'recommendation', 'comparison', 'confidence', 'limited_data', 'technical_failure', 'capability',
			// RFC's original PR3 (2026-08-06): one new component type for a
			// real, structured market-trend result (§14 wording rules).
			'trend_result',
			// Ask Reco Metric Picker round (2026-08-29): independent-review
			// finding -- this was missing, so every metric-picker display
			// (response_metric_picker()'s own card.type) silently fell into
			// the 'none' bucket instead of being counted as a real rendered
			// card, exactly the class of miscount this whitelist exists to
			// prevent. 'metric' (Step 2's card type) was already present.
			'metric_picker',
		),
		'reco_primary_cta_clicked'  => array( 'total' ),
		'reco_secondary_cta_clicked' => array( 'total' ),
		'reco_session_reset'       => array( 'bucket_1', 'bucket_2_3', 'bucket_4_9', 'bucket_10_plus' ),
		// Conversation-experience round (2026-07-31): telemetry additions,
		// see docs/reco-conversation-experience-rfc.md §10. Same privacy
		// contract as every category above -- fixed enum, no free text.
		'reco_fullscreen_opened'          => array( 'total' ),
		'reco_capability_explorer_opened' => array( 'total' ),
		'reco_chip_selected'              => array( 'deepen', 'act', 'pivot' ),
		'reco_turn_depth'                 => array( 'turn_2', 'turn_3_plus' ),
		// Regression canary, expected to never actually increment in
		// practice: if any response builder is ever caught returning fewer
		// than 3 suggested_followups, ajax_ask() records it here rather
		// than silently shipping a dead end (see ajax_ask()'s own check).
		'reco_dead_end_would_have_occurred' => array( 'total' ),
	);

	public function __construct() {
		add_action( 'wp_ajax_aicc_reco_ask', array( $this, 'ajax_ask' ) );
		add_action( 'wp_ajax_aicc_reco_usage', array( $this, 'ajax_track_usage' ) );
	}

	// -------------------------------------------------------------------------
	// Usage telemetry (Workstream F) -- bounded local counters, no message
	// bodies, no new Backend endpoint, never breaks Reco if it fails.
	// -------------------------------------------------------------------------

	/**
	 * Privacy contract:
	 *   - Only an event name and a category value from USAGE_EVENT_CATEGORIES
	 *     above are ever accepted -- anything else is silently ignored
	 *     (still returns success to the client; a rejected event must never
	 *     surface as a UI error for something the merchant didn't cause).
	 *   - No raw question text, no free-form strings, no product/customer
	 *     data, no order data, no credentials, no Store ID, no raw URL/query
	 *     string is ever read from the request or stored.
	 *   - Storage is a SINGLE bounded WP option (self::USAGE_OPTION): a flat
	 *     event => category => integer count map. Its key space is fixed by
	 *     USAGE_EVENT_CATEGORIES above and cannot grow -- this can never
	 *     become an unbounded log, only a small, fixed table of counters.
	 *   - This never leaves the Store: no wp_remote_* call anywhere in this
	 *     method, no new Backend endpoint. Purely a local update_option().
	 *   - Failure mode: if this AJAX call never arrives (ad-blocker,
	 *     offline, JS error), nothing else in Reco or the Dashboard is
	 *     affected -- reco.js fires this fire-and-forget and never awaits
	 *     or surfaces its result.
	 */
	public function ajax_track_usage() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_success(); // never a hard error for a background telemetry ping
		}

		$event    = isset( $_POST['event'] ) && is_string( $_POST['event'] ) ? sanitize_key( wp_unslash( $_POST['event'] ) ) : '';
		$category = isset( $_POST['category'] ) && is_string( $_POST['category'] ) ? sanitize_key( wp_unslash( $_POST['category'] ) ) : '';

		if ( isset( self::USAGE_EVENT_CATEGORIES[ $event ] ) && in_array( $category, self::USAGE_EVENT_CATEGORIES[ $event ], true ) ) {
			$this->increment_usage_counter( $event, $category );
		}

		wp_send_json_success();
	}

	private function increment_usage_counter( $event, $category ) {
		$counters = get_option( self::USAGE_OPTION, array() );
		if ( ! is_array( $counters ) ) {
			$counters = array();
		}
		$counters[ $event ][ $category ] = (int) ( $counters[ $event ][ $category ] ?? 0 ) + 1;
		update_option( self::USAGE_OPTION, $counters, false );
	}

	// -------------------------------------------------------------------------
	// Action authorization (Tier 0 AJAX handler)
	// -------------------------------------------------------------------------

	/**
	 * Admin-UX remediation round (2026-08-27), real operator-reproduced
	 * defect: a Hebrew wp-admin session's Ask Reco panel rendered correctly
	 * in Hebrew on initial page load, but every AJAX response (starting
	 * with the very first turn of a new conversation) came back in English
	 * -- reproducing reliably, recovering only on a full page refresh.
	 * Round 2B's own precise reproduction narrowed this further: the UI
	 * shell (heading, placeholder, Send button) and the initial greeting
	 * stayed correctly Hebrew/RTL throughout -- only the dynamically
	 * generated answer, the "What I can help with" heading, and the
	 * suggestion chips came back English.
	 *
	 * TWO EARLIER FIXES, both since superseded (kept for the record, not
	 * because either is still in effect):
	 *   1. `switch_to_locale( get_user_locale() )` + `try/finally`. Independent
	 *      review found `finally` never runs after `wp_die()`'s real `die()`
	 *      -- `ajax_ask_response()` terminates via `wp_send_json_success()`/
	 *      `wp_send_json_error()` on every real path, so the restore step
	 *      never actually ran.
	 *   2. Same `switch_to_locale()` call, restored via
	 *      `register_shutdown_function()` instead (confirmed to survive
	 *      `die()`/`exit()` via a real subprocess repro). This closed the
	 *      `finally` bug but did NOT close the real, operator-reported
	 *      defect -- round 2B's operator re-test proved the AJAX response
	 *      was still English on the real deployed candidate.
	 *
	 * ROUND 2B ROOT CAUSE (traced from the real first-turn AJAX response
	 * via a bootstrap-faithful reproduction -- a plain `wp eval` CANNOT
	 * reproduce this at all: WP-CLI's own bootstrap runs before `DOING_AJAX`
	 * could ever be defined, so the plugin logic below never sees it and
	 * this whole divergence never triggers under `wp eval`, which is why
	 * this round's own first check was misleadingly clean):
	 *
	 * This site runs Polylang. `PLL::is_ajax_on_front()`
	 * (`polylang/src/class-polylang.php`, a documented public API,
	 * `@since 2.2`) treats ANY `wp_doing_ajax()` request as FRONT-END unless
	 * it carries Polylang's own `pll_ajax_backend` signal -- `aicc_reco_ask`
	 * never sent that signal, so Polylang loaded its front-end filters for
	 * this request, including `PLL_Frontend_Filters` hooks on TWO separate
	 * WordPress filters:
	 *   - `'locale'` (`get_locale()`'s own filter) -- resolved to the
	 *     site's front-end default (`en_US` here), while `determine_locale()`
	 *     (a SEPARATE function/filter WordPress core's own
	 *     `WP_Locale_Switcher` hooks directly, independently re-resolving
	 *     `is_admin() -> get_user_locale()`) correctly kept reporting
	 *     `he_IL` throughout -- confirmed directly, both read at the same
	 *     instant, before this method ever ran.
	 *   - `'load_textdomain_mofile'` -- rewrites the `.mo` FILE PATH for
	 *     ANY textdomain being loaded (not just Polylang's own) to match
	 *     its own front-end-determined language. Confirmed directly: an
	 *     explicit `load_textdomain( 'ai-commerce-copilot', <correct he_IL
	 *     path>, 'he_IL' )` call still returned `false` while this filter
	 *     was active, and succeeded immediately once it wasn't.
	 *
	 * `determine_locale()` already (independently, correctly) reporting
	 * `he_IL` is exactly what defeated fix #2: `WP_Locale_Switcher::
	 * switch_to_locale()` (`wp-includes/class-wp-locale-switcher.php`) opens
	 * with `if ( determine_locale() === $locale ) return false;` -- a real,
	 * intentional no-op guard for the ordinary case where nothing needs to
	 * change. Here it silently no-ops on its very first line, since
	 * `determine_locale()` already matches the target -- it never reaches
	 * `change_locale()`, the one call that would have reloaded this
	 * plugin's textdomain.
	 *
	 * FIX, two layers:
	 *   1. (Root cause, `assets/js/reco.js`) send Polylang's own documented
	 *      `pll_ajax_backend=1` signal on every `aicc_reco_ask` request, so
	 *      Polylang never classifies it as front-end and never registers
	 *      either interfering filter in the first place -- confirmed via
	 *      the same bootstrap-faithful reproduction: identical request,
	 *      only this one field added, full correct Hebrew response
	 *      (title/message/card/all 8 suggestion-chip categories). Harmless
	 *      no-op on any install without Polylang active.
	 *   2. (Defense in depth, this method) force-reload this plugin's OWN
	 *      textdomain directly via `load_textdomain()` with an explicit
	 *      `.mo` path computed from `get_user_locale()`, bypassing
	 *      `get_locale()`/`determine_locale()`/`switch_to_locale()` entirely
	 *      -- protects against a DIFFERENT plugin someday doing something
	 *      similar to Polylang's own front-end/back-end ajax
	 *      reclassification under a different, unknown signal name, which
	 *      layer 1 alone could not anticipate.
	 *
	 *      Independent review correctly found the FIRST version of this
	 *      layer overclaimed its own independence: `load_textdomain()`
	 *      unconditionally applies WordPress's own `'load_textdomain_mofile'`
	 *      filter to ANY `$mofile` path passed in, with no way for a caller
	 *      to opt out -- and Polylang's `PLL_Frontend_Filters::
	 *      load_textdomain_mofile()` hooks exactly that filter, rewriting
	 *      the path for ANY domain (not just its own) whenever it believes
	 *      the request is front-end. That is precisely the condition this
	 *      whole method exists to defend against, so the first version was
	 *      silently defeated by the identical interference layer 1 already
	 *      fixed at the source -- real protection only when layer 1's own
	 *      signal successfully reaches the server, which is not "defense
	 *      in depth" against layer 1 itself failing (a stale cached
	 *      `reco.js`, a non-browser caller hitting `admin-ajax.php`
	 *      directly). Confirmed both ways: the test suite's own regression
	 *      guard (`run_ask_reco_real_ajax_locale_tests.php`, "WITHOUT the
	 *      signal") failed against the first version of this method.
	 *
	 *      Fixed by adding a same-request-scoped, `PHP_INT_MAX`-priority
	 *      `'load_textdomain_mofile'` filter that forces the correct path
	 *      for THIS domain specifically, immediately before the load and
	 *      removed immediately after -- guaranteed to run after ANY other
	 *      plugin's own same-filter callback (registered at a normal
	 *      priority, as Polylang's is), without needing a direct reference
	 *      to whatever object registered the interfering callback. Domain-
	 *      scoped (checks `$domain === 'ai-commerce-copilot'` and passes
	 *      every other domain through unchanged), so it never affects
	 *      Polylang's own, legitimate use of this filter for ITS OWN
	 *      strings.
	 */
	public function ajax_ask() {
		$this->force_response_textdomain();
		register_shutdown_function( array( $this, 'restore_response_textdomain' ) );
		$this->ajax_ask_response();
	}

	/**
	 * Force this plugin's OWN textdomain to the requesting admin's real
	 * locale, independent of `get_locale()`/`determine_locale()` (see
	 * `ajax_ask()`'s own docblock for why those can't be trusted here).
	 * `en_US` has no `.mo` file by design (msgids ARE the English source
	 * text, matching this plugin's existing translation-tooling
	 * convention) -- for that locale, simply leaving the domain unloaded is
	 * correct: `__()` falls back to the literal msgid, which IS the correct
	 * English string.
	 */
	private function force_response_textdomain() {
		// $reloadable=false is deliberate, not the same call site's earlier
		// $reloadable=true: WordPress 6.5+'s WP_Translation_Controller
		// caches loaded files per (file, locale, domain) and explicitly
		// SKIPS clearing that cache when $reloadable=true ("since multiple
		// locales are supported, reloadable text domains don't actually
		// need to be unloaded" -- wp-includes/l10n.php) -- correct for
		// switch_to_locale()'s own repeated-switching use case, but it means
		// a STALE cached load attempt from earlier in this same request
		// (e.g. this domain's natural just-in-time load, which happens
		// before this method ever runs and can be resolved under the wrong
		// locale for the exact reasons documented in ajax_ask()'s own
		// docblock) survives a $reloadable=true unload untouched, and the
		// load_textdomain() call below silently returns false against that
		// stale cache. Confirmed directly: identical code with
		// $reloadable=true measurably fails to reload; $reloadable=false
		// (forcing the real cache clear) succeeds.
		// The text domain and the catalogue file names of THIS edition of the plugin (includes/aicc-identities.php): the private build's own bundled catalogues and the language pack
		// of its own slug, or the WordPress.org build's language pack of its slug (translate.wordpress.org names it <slug>-<locale>.mo).
		if ( ! class_exists( 'AICC_Identity', false ) ) {
			require_once __DIR__ . '/class-aicc-identity.php';
		}
		$aicc_domain = AICC_Identity::text_domain();
		unload_textdomain( $aicc_domain, false );
		$target_locale = get_user_locale();
		// Where this locale's catalogue may be: the folder bundled with the plugin (the private build), or the language-pack folder WordPress fills from translate.wordpress.org
		// (the WordPress.org build ships no .mo files). WordPress 6.5+ language packs may carry only the .l10n.php form of a catalogue, which load_textdomain() reads from the
		// same base name, so either form counts.
		// The locale becomes part of a file path: only a WordPress locale (xx, xx_XX, xx_XX_variant) is accepted.
		if ( ! is_string( $target_locale ) || ! preg_match( '/^[a-z]{2,3}(_[A-Za-z0-9]{2,8}){0,2}\z/', $target_locale ) ) {
			return;
		}
		$candidates = array();
		if ( defined( 'WP_LANG_DIR' ) ) {
			$candidates[] = WP_LANG_DIR . '/plugins/' . $aicc_domain . '-' . $target_locale . '.mo';
		}
		$mofile = '';
		foreach ( $candidates as $candidate ) {
			if ( file_exists( $candidate ) || file_exists( substr( $candidate, 0, -2 ) . 'l10n.php' ) ) {
				$mofile = $candidate;
				break;
			}
		}
		if ( '' === $mofile ) {
			return;
		}

		// See this method's own docblock for why this filter is required:
		// load_textdomain() cannot be told to skip 'load_textdomain_mofile',
		// and Polylang's own callback on that same filter is exactly what
		// this whole method exists to defend against. PHP_INT_MAX guarantees
		// this runs after any normally-prioritized callback (Polylang's
		// included); the $domain check keeps this scoped to ONLY this
		// plugin's own textdomain.
		$force_correct_mofile = static function ( $filtered_mofile, $domain ) use ( $mofile, $aicc_domain ) {
			return $aicc_domain === $domain ? $mofile : $filtered_mofile;
		};
		add_filter( 'load_textdomain_mofile', $force_correct_mofile, PHP_INT_MAX, 2 );
		load_textdomain( $aicc_domain, $mofile, $target_locale );
		remove_filter( 'load_textdomain_mofile', $force_correct_mofile, PHP_INT_MAX );
	}

	/**
	 * Shutdown-time cleanup (registered via `register_shutdown_function()`,
	 * not `try/finally` -- see `ajax_ask()`'s own docblock for why `finally`
	 * never runs after this class's real `wp_die()`-terminated response
	 * paths). Simply unloads the forced textdomain rather than trying to
	 * restore "the" previous state: the next request that needs this domain
	 * resolves its own correct locale fresh via the normal just-in-time
	 * loader, matching this plugin's own established "never assume a single
	 * correct locale" principle -- there is no single correct value to
	 * restore TO, only a stale, request-specific override to clear.
	 */
	public function restore_response_textdomain() {
		// $reloadable=false to match force_response_textdomain()'s own
		// reasoning above -- genuinely clears the forced load rather than
		// leaving a cached entry a future request in the same worker
		// process could hit (moot under this project's own confirmed
		// php-fpm process-per-request model, but correct regardless of
		// runtime).
		if ( ! class_exists( 'AICC_Identity', false ) ) {
			require_once __DIR__ . '/class-aicc-identity.php';
		}
		unload_textdomain( AICC_Identity::text_domain(), false );
	}

	private function ajax_ask_response() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		// Production Readiness Closure round (2026-07-30): relaxed from
		// manage_options to manage_woocommerce, matching an independent
		// security review's explicit finding that locking Reco to
		// Administrator-only was tighter than its actual behavior
		// warranted -- the same capability the equivalent Dashboard
		// buttons/forms already use for the identical underlying actions
		// (checking a trend, saving a Product Idea, watching/un-watching)
		// is correct here too.
		//
		// Release-readiness audit correction: this comment previously
		// justified `manage_woocommerce` with "Reco never writes anything"
		// -- no longer accurate once the Trend Intelligence `market_trend_*`
		// intents were added (see this class's own top doc-comment for the
		// full list of what they do). The capability itself is UNCHANGED
		// and remains correct: every Trend Intelligence mutation these
		// intents can trigger is explicitly merchant-initiated, store-
		// scoped, and gated behind the SAME flag/quota checks as the
		// Dashboard's own equivalent buttons, which already require this
		// exact capability -- there is no broader authorization surface
		// here than what the Dashboard itself already exposes at this
		// capability level.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'copilt-recommendations-for-woocommerce' ) ) );
		}

		if ( $this->is_rate_limited() ) {
			$this->log_reco_event( 'reco_rate_limited', array() );
			wp_send_json_error( array( 'message' => __( 'Too many questions at once. Please wait a moment and try again.', 'copilt-recommendations-for-woocommerce' ) ) );
		}

		$question = sanitize_text_field( wp_unslash( $_POST['question'] ?? '' ) );
		$question = trim( mb_substr( $question, 0, self::MAX_QUESTION_LENGTH ) );

		if ( '' === $question ) {
			wp_send_json_error( array( 'message' => __( 'Please type a question.', 'copilt-recommendations-for-woocommerce' ) ) );
		}

		// Conversation-experience round (2026-07-31): the single previously-
		// resolved intent id, sent back by the client on its own next turn
		// (reco.js stores only this one string, never a transcript) --
		// powers classify_contextual_short_followup()'s "Why?"/"Can I trust
		// that?" style resolution. sanitize_key() is proportionate here (not
		// a hard enum whitelist like USAGE_EVENT_CATEGORIES): this value is
		// never persisted, displayed, or used outside a same-request
		// in_array() branching check.
		$prior_intent = isset( $_POST['prior_intent'] ) && is_string( $_POST['prior_intent'] ) ? sanitize_key( wp_unslash( $_POST['prior_intent'] ) ) : '';

		// RFC's original PR3 (Trend Intelligence, 2026-08-06): extends the
		// exact same one-shot, never-persisted round-trip pattern
		// `prior_intent` already established above -- two more small values
		// a merchant's NEXT turn may need to act on a specific, already-
		// found trend result (explain_score/explain_sources/
		// explain_freshness/refresh) or a specific saved Product Idea
		// (watch), without this architecture ever growing a server-side
		// transcript or per-product session state. sanitize_key() is
		// sufficient (not a hard UUID-format validation): both ids are only
		// ever used as an opaque lookup key against the Backend's own
		// store-scoped, tenant-isolated `GET .../queries/{id}` -- a
		// forged/stale id can only ever resolve to this SAME store's own
		// data or a clean 404, never another store's data (the Backend's
		// own auth+tenant-scoping, unchanged by this Plugin-side value).
		$prior_trend_query_id  = isset( $_POST['prior_trend_query_id'] ) && is_string( $_POST['prior_trend_query_id'] ) ? sanitize_key( wp_unslash( $_POST['prior_trend_query_id'] ) ) : '';
		$prior_product_idea_id = isset( $_POST['prior_product_idea_id'] ) && is_string( $_POST['prior_product_idea_id'] ) ? sanitize_key( wp_unslash( $_POST['prior_product_idea_id'] ) ) : '';

		// Minimal Contextual Follow-Up Contract round (2026-09-02): the
		// exact same one-shot, never-persisted round-trip pattern as the
		// two ids above -- the stable internal `focus_key` the most recent
		// Reco answer that actually addressed a specific real issue
		// emitted (see reco.js's priorFocusKey() and
		// resolve_focused_issue()'s own docblock for the full mechanism
		// and its real validation argument). sanitize_key() first, same as
		// prior_intent/metric_key; resolve_focused_issue() itself is the
		// actual allowlisting step (an `===` lookup against this same
		// request's own freshly-computed real data), not this line.
		$prior_focus_key = isset( $_POST['prior_focus_key'] ) && is_string( $_POST['prior_focus_key'] ) ? sanitize_key( wp_unslash( $_POST['prior_focus_key'] ) ) : '';

		// Ask Reco Metric Picker round (2026-08-29): same one-shot, never-
		// persisted round-trip pattern as prior_trend_query_id/
		// prior_product_idea_id above -- the stable internal key a metric-
		// picker chip (see response_metric_picker()) carries alongside its
		// own localized label, so the merchant's selection resolves
		// deterministically rather than through keyword matching against
		// the label text. sanitize_key() first, then validated against the
		// REAL, current metric_registry() -- never trusted blindly, since
		// (unlike prior_trend_query_id/prior_product_idea_id, which only
		// ever key an opaque, tenant-scoped Backend lookup) an invalid value
		// here would otherwise silently fall through to classify_intent()
		// with a metric key as if it were free text.
		$metric_key = isset( $_POST['metric_key'] ) && is_string( $_POST['metric_key'] ) ? sanitize_key( wp_unslash( $_POST['metric_key'] ) ) : '';
		if ( '' !== $metric_key && ! array_key_exists( $metric_key, AICC_Settings::metric_registry() ) ) {
			$metric_key = '';
		}

		// Every question is classified first (see respond_to_intent()): what Ask Reco answers from this site's own state needs no plan and no request, and only what is
		// computed by the hosted service is held back locally, without any request (see intent_service_dependence()).
		$this->log_reco_event( 'reco_question_asked', array() );

		$ctx    = AICC_Settings::get_reco_context();
		// A validated metric_key always means "Step 2 of the metric picker"
		// -- takes precedence over classify_intent() entirely, since a
		// metric's own localized label (e.g. "AI Revenue Share") may not
		// itself contain any keyword classify_intent() would otherwise
		// recognize.
		$intent   = ( '' !== $metric_key ) ? 'metric_explanation' : $this->classify_intent( $question, $prior_intent );
		$response = $this->respond_to_intent( $intent, $ctx, $question, $prior_trend_query_id, $prior_product_idea_id, $metric_key, $prior_focus_key );
		$response = $this->maybe_apply_celebration_override( $response, $ctx );
		// Exposed so the client can pass it back as `prior_intent` on the
		// merchant's next turn -- never used server-side for anything but
		// that one round-trip, never stored.
		$response['intent'] = $intent;
		// Only ever set by a market_trend_* response that actually has one
		// to offer (see response_market_trend_check() / ..._save_product_idea())
		// -- every other response leaves these unset, and reco.js round-
		// trips whatever it last received (or nothing) as-is.
		if ( isset( $response['trend_query_id'] ) ) {
			$response['trend_query_id'] = (string) $response['trend_query_id'];
		}
		if ( isset( $response['product_idea_id'] ) ) {
			$response['product_idea_id'] = (string) $response['product_idea_id'];
		}

		if ( 'unsupported' === $intent ) {
			$this->log_reco_event( 'reco_unsupported_intent', array() );
			$this->increment_usage_counter( 'reco_intent_unsupported', 'total' );
		} else {
			$this->log_reco_event( 'reco_intent_matched', array( 'intent' => $intent, 'type' => $response['type'] ) );
			// Recorded here, server-side, rather than round-tripped from
			// the client a second time -- intent and card type are already
			// known at this exact point with full certainty, so this is
			// both simpler and more reliable than a client-side event that
			// could be lost to an ad-blocker or a closed tab.
			if ( isset( self::USAGE_EVENT_CATEGORIES['reco_intent_resolved'] ) && in_array( $intent, self::USAGE_EVENT_CATEGORIES['reco_intent_resolved'], true ) ) {
				$this->increment_usage_counter( 'reco_intent_resolved', $intent );
			}
		}
		$card_type = ( isset( $response['card']['type'] ) && in_array( $response['card']['type'], self::USAGE_EVENT_CATEGORIES['reco_response_rendered'], true ) )
			? $response['card']['type']
			: 'none';
		$this->increment_usage_counter( 'reco_response_rendered', $card_type );

		// Conversation-experience round (2026-07-31): turn-depth bucket, a
		// plain integer count of how many questions this session has asked
		// so far (client-tracked, matching the existing reco_session_reset
		// bucket convention -- never a transcript). Only turn 2+ is counted
		// here (turn 1 is simply "a session happened," already covered by
		// reco_opened/reco_question_asked).
		$turn_index = isset( $_POST['turn_index'] ) ? (int) $_POST['turn_index'] : 1;
		if ( $turn_index >= 3 ) {
			$this->increment_usage_counter( 'reco_turn_depth', 'turn_3_plus' );
		} elseif ( 2 === $turn_index ) {
			$this->increment_usage_counter( 'reco_turn_depth', 'turn_2' );
		}

		// Regression canary (§6 of docs/reco-conversation-experience-rfc.md):
		// the no-dead-end contract requires exactly 3 suggested_followups on
		// every response. This is enforced by tests/reco/
		// run_reco_chip_validation_tests.php at development time; this
		// counter exists so a real production regression would also be
		// visible in the same local, bounded telemetry as everything else,
		// not just in a test suite.
		$followup_count = is_array( $response['suggested_followups'] ?? null ) ? count( array_filter( $response['suggested_followups'] ) ) : 0;
		if ( $followup_count < 3 ) {
			$this->increment_usage_counter( 'reco_dead_end_would_have_occurred', 'total' );
		}

		wp_send_json_success( $response );
	}

	/**
	 * UI/UX and Semantic Cold-Start Completion Round (§7) -- the ONE-TIME
	 * celebration override, extracted into its own method (rather than
	 * inlined in `ajax_ask()`) specifically so it is directly unit-testable
	 * via reflection without needing to trigger `ajax_ask()`'s own
	 * `wp_send_json_success()` call, which ends in `wp_die()`/`exit` and
	 * would terminate a test process. Guarded by a second, independent
	 * one-way flag (`AICC_Onboarding::has_celebrated_first_activity()`) so
	 * this can only ever fire once per Store, regardless of how many Reco
	 * responses are served after the real milestone
	 * (`AICC_Onboarding::has_observed_activity()`) becomes true. See this
	 * class's own docblock above for the full reasoning behind why this is
	 * a real, truthful, non-fabricated milestone rather than an invented
	 * one.
	 *
	 * Red-team-confirmed fix (§29): the check-and-the-write are now the
	 * SAME atomic call -- `try_claim_celebration_of_first_activity()`'s
	 * own boolean return value is the only gate here, never a separate
	 * `has_celebrated_first_activity()` pre-check. See that method's own
	 * docblock for why a separate read-then-write pair was a real,
	 * exploitable race between two concurrent requests.
	 */
	private function maybe_apply_celebration_override( array $response, array $ctx ) {
		if ( ! empty( $ctx['has_observed_activity'] ) && AICC_Onboarding::try_claim_celebration_of_first_activity() ) {
			$response['reco_state'] = 'celebrate';
		}
		return $response;
	}

	private function is_rate_limited() {
		$user_id = get_current_user_id();
		$window  = (int) floor( time() / self::RATE_LIMIT_WINDOW );
		$key     = 'aicc_reco_rl_' . md5( $user_id . '_' . $window );

		$count = (int) get_transient( $key );
		$count++;
		set_transient( $key, $count, self::RATE_LIMIT_WINDOW );

		return $count > self::RATE_LIMIT_MAX;
	}

	private function log_reco_event( $event_name, array $fields = array() ) {
		if ( ! in_array( $event_name, self::TELEMETRY_EVENTS, true ) ) {
			return;
		}
		// Local-only, matching class-aicc-widget.php's log_operational_event()
		// convention -- gated behind Debug Mode, never forwarded to the
		// Backend, never includes the question text or response message.
		if ( AICC_Settings::get( 'debug_mode' ) !== '1' || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$event = array_merge( array( 'event' => $event_name, 'user_id' => get_current_user_id() ), $fields );
		wc_get_logger()->info( '[aicc-reco] ' . wp_json_encode( $event ), array( 'source' => 'ai-commerce-copilot-reco' ) );
	}

	// -------------------------------------------------------------------------
	// Intent handling — bounded, deterministic, no LLM
	// -------------------------------------------------------------------------

	/**
	 * Adversarial-review finding (independent security/merchant review,
	 * 2026-07-30): a plain keyword matcher handles negation badly -- "why is
	 * sync NOT working" contains both "sync" and "working" and could
	 * wrongly match a healthy-status template. Troubleshooting-flavored
	 * intents are therefore checked FIRST and require a negation/problem
	 * signal word to be present, so a problem phrasing always outranks a
	 * neutral status phrasing on the same topic.
	 *
	 * Round 4 (2026-07-30), owner finding: the literal question "Why are
	 * there no recommendations yet?" returned the generic 'unsupported'
	 * response. Root cause: the has_negation word list below never
	 * included "no" (only "not "), so this question never set
	 * has_negation=true and never reached the troubleshooting block at
	 * all. Fixed with a new, dedicated, higher-priority
	 * is_why_no_recommendations() check that does not depend on
	 * has_negation, and that replaces the old, narrower
	 * 'trouble_no_recommendations' intent entirely.
	 *
	 * Independent design-critique finding (2026-07-30): a paraphrase like
	 * "I dont understand why this product was recommended" legitimately
	 * contains both a why_no_recommendations absence-word ("dont") and
	 * "recommend" -- so the canonical "explain THIS recommendation"
	 * phrases are checked first, before why_no_recommendations, to avoid
	 * that collision. None of the 9 required why_no_recommendations
	 * phrasings match any explain_recommendation phrase, so this ordering
	 * is safe in both directions (see docs/reco-conversational-system.md
	 * "Intent priority" table for the full trace).
	 */
	private function classify_intent( $question, $prior_intent = '' ) {
		// Round 4 (2026-07-30), independent design-critique finding: needles
		// that spanned an apostrophe (e.g. a literal "don't"/"aren't"
		// string) silently failed to match input containing a curly
		// apostrophe (’/‘ -- common from iOS/Safari smart-quotes), and
		// their no-apostrophe forms ("dont"/"arent") failed too, since the
		// curly character still sat between the letters either way. Root-
		// cause fix: strip every apostrophe variant from the question
		// BEFORE matching, so every needle below is written in already-
		// stripped form (matching the existing 'isn'/'doesn' convention).
		$q = mb_strtolower( $question );
		$q = str_replace( array( "'", '’', '‘', '"', '“', '”', "\u{05F3}", "\u{05F4}" ), '', $q );
		// Red-team finding (2026-07-30): a non-breaking space (U+00A0) --
		// plausible from copy-pasting a question out of a web page or
		// email -- broke the space-terminated 'no ' needle in
		// is_why_no_recommendations(), since "no\u{A0}recommendations"
		// does not contain a literal ASCII space after "no". Normalized
		// to a regular space alongside the apostrophe stripping above.
		$q = str_replace( "\u{00A0}", ' ', $q );

		// Hebrew conversation-input closure pass (2026-08-01): safe,
		// deterministic Hebrew normalization, applied to every question
		// (a no-op for pure-English input) before any classification
		// needle is checked below. Unicode NFC normalization first (guards
		// against composed/decomposed differences between input methods),
		// then niqqud + cantillation marks are stripped (U+0591-U+05BD,
		// U+05BF-U+05C7 -- deliberately skips the single maqaf character
		// U+05BE, which is punctuation, not a diacritic, and is never
		// typed by a merchant anyway). Geresh (U+05F3) and gershayim
		// (U+05F4) were already folded to nothing above, alongside the
		// ASCII apostrophe/quote -- every existing Hebrew translation of
		// an abbreviation like "וידג'ט" already uses the ASCII apostrophe
		// form (see the Hebrew translation), so folding
		// the "proper" Unicode punctuation marks the same way keeps every
		// needle below reachable regardless of which character a merchant
		// actually typed, without inventing a second parallel spelling.
		// Finally, repeated/mixed whitespace (including copy-paste
		// artifacts) collapses to a single regular space. None of this
		// touches product names or any dynamic $ctx value -- it only ever
		// runs on the merchant's raw question text.
		if ( class_exists( 'Normalizer' ) ) {
			$normalized_q = \Normalizer::normalize( $q, \Normalizer::FORM_C );
			if ( false !== $normalized_q ) {
				$q = $normalized_q;
			}
		}
		$q = preg_replace( '/[\x{0591}-\x{05BD}\x{05BF}-\x{05C7}]/u', '', $q );
		// Hebrew final-letter (sofit) forms are distinct Unicode codepoints
		// from their regular/medial forms, purely a positional rendering
		// convention with no separate meaning. A needle like the
		// standalone word for "reliable" (masc., grammatically ends in a
		// sofit letter) silently failed to match against its own feminine
		// inflection (where that same letter is no longer word-final and
		// is spelled with the regular form instead) -- found by this
		// round's own test suite, not by inspection. Fixed by folding
		// every sofit letter in the question to its regular form before
		// matching, so every Hebrew needle below is written using ONLY
		// regular-form letters (matching the existing apostrophe-stripping
		// convention: needles are written in already-normalized form).
		$q = strtr( $q, array( "\u{05DA}" => "\u{05DB}", "\u{05DD}" => "\u{05DE}", "\u{05DF}" => "\u{05E0}", "\u{05E3}" => "\u{05E4}", "\u{05E5}" => "\u{05E6}" ) );
		$q = preg_replace( '/\s+/u', ' ', trim( $q ) );

		// Conversation-experience round (2026-07-31): contextual short
		// follow-ups ("Why?", "Can I trust that?", "Show me more.",
		// "Compare it.", "Is this recent?") resolved relative to the single
		// previously-resolved intent the client sends alongside the new
		// question (see ajax_ask() -- never a stored server-side
		// transcript, just the last intent id). Matched on the FULL
		// trimmed question, never a substring -- a longer question that
		// happens to contain "why" (e.g. "Why is the Widget not showing?")
		// is untouched by this and still reaches its own specific branch
		// below.
		$bare = trim( preg_replace( '/[?.!]+$/', '', trim( $q ) ) );
		$contextual = $this->classify_contextual_short_followup( $bare, (string) $prior_intent );
		if ( '' !== $contextual ) {
			return $contextual;
		}

		// Canonical "explain THIS recommendation" phrases -- checked before
		// why_no_recommendations below (see class doc-comment above).
		// 'this product being recommended' (not the bare, broader 'being
		// recommended') -- required phrasing #4 of why_no_recommendations
		// ("Why are no products being recommended?") also contains "being
		// recommended" as a substring, so a bare needle here would have
		// hijacked that already-required, already-tested phrase.
		if ( $this->contains_any( $q, array( 'why was this', 'why this product', 'explain this recommendation', 'why am i seeing', 'why recommend', 'this product being recommended', 'למה המוצר הזה מומלצ', 'למה זה מומלצ', 'למה אני רואה את המוצר הזה', 'מדוע מומלצ המוצר הזה', 'הסבר את ההמלצה הזאת' ) ) ) {
			return 'explain_recommendation';
		}
		// Hebrew conversation-input closure pass (2026-08-01): mixed
		// Hebrew/English merchant phrasing, e.g. "למה this product?" --
		// deliberately narrow (requires the specific English phrase "this
		// product" alongside the Hebrew "why", not a bare "product" alone)
		// so it targets exactly the documented mixed-language example
		// without broadening "why" + any product mention into this intent.
		if ( $this->contains_any( $q, array( 'למה' ) ) && $this->contains_any( $q, array( 'this product' ) ) ) {
			return 'explain_recommendation';
		}

		// Hebrew conversation-input closure pass (2026-08-01): a handful of
		// specific Hebrew compound phrases are deliberately checked here,
		// ahead of is_why_no_recommendations()/the negation-gated catch-all/
		// consumption_pattern/trust_privacy below, because each one was
		// found (via this round's own test suite) to otherwise get
		// swallowed by an earlier, broader check before ever reaching its
		// own correct, more specific branch:
		//  - "קטלוג" + a problem word: the required live phrase "יש בעיות
		//    בקטלוג?" contains no negation-catch-all trigger by itself, but
		//    reads more usefully as a direct catalog/sync question.
		//  - the catalog_visibility_issues chip text itself ("...לא זמינימ,
		//    או קשימ להמלצה?") contains "המלצה" (a why_no_recommendations
		//    recommend-gate word) AND "לא " (an absence word), so
		//    is_why_no_recommendations() would otherwise claim it first.
		//  - dashboard_navigation: "קח אותי לדשבורד" contains the Hebrew
		//    word "שבור" ("broken") as a literal substring of "דשבורד"
		//    (Dashboard) -- a false-positive collision with the negation-
		//    gated catch-all purely from the transliteration, caught only
		//    by this round's own test suite, not by inspection.
		//  - data_sufficiency: "יש מספיק פעילות קונימ?" contains the bare
		//    "קונימ" consumption_pattern claims below.
		//  - data_basis: "על אילו נתונימ זה מבוסס?" contains the bare
		//    "אילו נתונימ" trust_privacy claims below (mirroring the
		//    existing English 'what data' avoidance note on that intent).
		if ( $this->contains_any( $q, array( 'קטלוג' ) ) && $this->contains_any( $q, array( 'בעיה', 'בעיות', 'לא תקינ', 'תקול' ) ) ) {
			return 'trouble_sync';
		}
		if ( $this->contains_any( $q, array( 'מוצרימ מוסתרימ', 'מוצרימ לא זמינימ', 'קשה להמליצ', 'קשימ להמלצה' ) ) ) {
			return 'catalog_visibility_issues';
		}
		// Ask Reco Sticky-Intent closure round, independent review finding:
		// the ENGLISH counterpart of the Hebrew fix immediately above was
		// missing. The real, shipping suggested_followups chip text this
		// intent itself offers -- "Are products hidden, unavailable, or
		// difficult to recommend?" (response_recommendation_coverage() /
		// response_catalog_health(), both further down this file) --
		// contains "recommend" (a why_no_recommendations recommend-gate
		// word) AND "unavailable" (an absence word), so
		// is_why_no_recommendations() below claimed it first, exactly the
		// same collision class the Hebrew translation of this identical
		// phrase was already fixed for. A merchant clicking that real chip
		// after already asking "why are there no recommendations" got a
		// byte-for-byte identical response back -- classify_intent() never
		// even reached catalog_visibility_issues's own, later, more
		// specific keyword check (further down this method) for this exact
		// phrase. Same keywords as that later check, just checked here
		// too, ahead of is_why_no_recommendations(), mirroring the Hebrew
		// fix's own precedent exactly.
		if ( $this->contains_any( $q, array( 'products hidden', 'products unavailable', 'hard to recommend', 'difficult to recommend' ) ) ) {
			return 'catalog_visibility_issues';
		}
		if ( $this->contains_any( $q, array( 'להוביל אותי לאזור הרלוונטי בדשבורד', 'תוביל אותי לאזור הרלוונטי בדשבורד', 'קח אותי לדשבורד', 'פתח את הדשבורד הרלוונטי', 'איפה אני רואה את זה בדשבורד' ) ) ) {
			return 'dashboard_navigation';
		}
		if ( $this->contains_any( $q, array( 'נתונימ מספיקימ', 'מספיק פעילות קונימ', 'מספיק הזמנות עדיינ', 'מספיק רכישות עדיינ' ) ) ) {
			return 'data_sufficiency';
		}
		if ( $this->contains_any( $q, array( 'מניע את המספר הזה', 'מניע את התובנה הזו', 'מאיפה מגיע המספר הזה', 'מה המקור של זה', 'על אילו נתונימ זה מבוסס' ) ) ) {
			return 'data_basis';
		}

		// Dedicated "why are there no recommendations" intent -- the exact
		// reported failure. See is_why_no_recommendations() for the word
		// list and docs/reco-conversational-system.md for the full trace
		// against all 9 required phrasings.
		if ( $this->is_why_no_recommendations( $q ) ) {
			return 'why_no_recommendations';
		}

		// Recommendation availability/freshness -- NOT an absence question
		// (no absence word, otherwise the check above would have already
		// returned), so this is a genuinely different, neutral status ask.
		// Hebrew: "המלצ"/"מומלצ" stem covers המלצה/המלצות/מומלצ/מומלצות;
		// 'עובדות כרגע'/'עובד כרגע' matches the required live phrasing
		// "איכ ההמלצות עובדות כרגע?".
		if ( ( $this->contains_any( $q, array( 'recommend' ) ) && $this->contains_any( $q, array( 'active', 'stale', 'up to date', 'fresh', 'behaving as expected' ) ) )
			|| ( $this->contains_any( $q, array( 'המלצ', 'מומלצ' ) ) && $this->contains_any( $q, array( 'פעיל', 'פעילות', 'עדכניות', 'טריות', 'עובדות כרגע', 'עובד כרגע', 'כמו שצריכ', 'כצפוי' ) ) )
		) {
			return 'recommendations_active';
		}

		// Recommendation performance funnel -- neutral/informational metric
		// questions (again guaranteed non-absence, per the same reasoning).
		// "improve first" is its own standalone trigger (not gated on
		// impression/click/funnel/metric) -- within this bounded taxonomy
		// no other intent claims that phrase, and it is used as a
		// suggested_followups chip from multiple performance-flavored
		// responses below, so it must resolve on its own.
		//
		// Ask Reco Dead Action Remediation round (2026-08-29): a real audit
		// of every suggested_followups phrase against its ACTUAL .po
		// translation found "Show me the relevant metrics." -> "הראו לי את
		// המדדים הרלוונטיים." fell through to 'unsupported' -- 'מדד ' below
		// had a trailing space, requiring "מדד" to be immediately followed
		// by whitespace; the real Hebrew plural "המדדים" attaches its
		// suffix directly (מ-ד-ד-י-ם, no space after מדד), so it could
		// never match. contains_any() is plain substring matching with no
		// stemming already (see every other bare keyword in this file,
		// none of which carry a trailing space) -- the space here was
		// simply a typo, not a deliberate word-boundary guard.
		// Independent-review pass, same round: re-examined for the SAME
		// class of bare-substring collision just found and fixed in
		// metric_explanation above -- confirmed real via direct testing:
		// "Show me a symmetric trend line." and "What is my isometric
		// exercise routine?" both contain 'metric' as a contiguous
		// substring ("sy-METRIC", "iso-METRIC") plus a 'show me'/'what is
		// my' quantity phrase, so both wrongly resolved to
		// performance_funnel.
		// Second independent-review pass, same round: the first narrowing
		// attempt ('metric' -> 'metrics') only blocked collisions lacking a
		// trailing "s" -- real English words ENDING in "...metrics" (e.g.
		// "isometrics", "biometrics", "econometrics", "telemetrics",
		// "parametrics") were confirmed, via direct testing, to still
		// collide the exact same way ("What is my biometrics setup?" wrongly
		// resolved here). contains_any() is a plain, file-wide strpos() with
		// no word-boundary support, so no bare word ending in this specific
		// suffix can ever be made safe. The ONLY real chip text this
		// condition needs to match is "Show me the relevant metrics." (no
		// other required phrasing anywhere in this codebase's own docs/tests
		// uses a bare "metric(s)" for this intent) -- narrowed further to
		// the full two-word phrase 'relevant metrics', which has no
		// plausible English collision. Hebrew 'מדדימ' (unchanged) already
		// checked clean for this class of collision by the same review pass
		// (מודדים/מתמודדים do not contain the contiguous sequence) and
		// needed no further narrowing. The Hebrew needle is deliberately
		// spelled "מדדימ" (regular-form מ, not the sofit ם that "מדדים"
		// actually ends with in real orthography) -- own hard-won lesson
		// from earlier this same round: every incoming final-form letter is
		// folded to its regular form BEFORE any needle is checked (see this
		// method's own sofit-folding comment near the top), so a needle
		// spelled with a real sofit letter can never match. Caught by this
		// exact mistake reproducing here first, then fixed and re-verified
		// against the real "המדדים הרלוונטיים" .po string.
		if ( $this->contains_any( $q, array( 'improve first', 'לשפר קודמ' ) )
			|| ( $this->contains_any( $q, array( 'impression', 'click', 'funnel', 'relevant metrics', 'performance', 'חשיפ', 'הקלק', 'משפכ', 'מדדימ', 'ביצוע' ) ) && $this->contains_any( $q, array( 'how many', 'how much', 'show me', 'what is my', 'whats my', 'good or bad', 'כמה', 'תראה לי', 'הראו לי', 'טוב או רע' ) ) )
		) {
			return 'performance_funnel';
		}

		// Direct (non-negation-gated) Widget status questions -- "Is the
		// Widget configured/visible?" is a neutral direct question, not a
		// negated complaint, so it must not depend on has_negation below.
		// Red-team finding (2026-07-30): the original flat phrase list
		// missed real variants this round's OWN responses suggest as
		// follow-up chips ("Is the Widget really appearing in my store?")
		// and a required section-8 phrase ("Is the Widget receiving
		// impressions?") already partially covered by 'widget receiving'
		// but only as an exact multi-word match -- widened to a two-list
		// AND so any "widget" + status-adjective combination matches,
		// same intent either way.
		if ( ( $this->contains_any( $q, array( 'widget' ) ) && $this->contains_any( $q, array( 'configured', 'placement configured', 'visible', 'rendering', 'receiving', 'appearing', 'showing' ) ) )
			|| ( $this->contains_any( $q, array( 'ווידגט' ) ) && $this->contains_any( $q, array( 'מוגדר', 'מוצג', 'מופיע', 'נראה', 'מקבל', 'גלוי' ) ) )
		) {
			return 'trouble_widget';
		}

		// Direct (non-negation-gated) Backend/connection status question.
		// Red-team finding (2026-07-30): response_trouble_general() itself
		// offers "Is the Backend connected?" as a suggested follow-up, but
		// no non-negated path to trouble_connection existed (only the
		// negation-gated one further below) -- a merchant clicking Reco's
		// own suggested chip got 'unsupported'.
		if ( ( $this->contains_any( $q, array( 'backend' ) ) && $this->contains_any( $q, array( 'connected', 'connection' ) ) )
			|| ( $this->contains_any( $q, array( 'שרת', 'השרת' ) ) && $this->contains_any( $q, array( 'מחובר', 'חיבור' ) ) )
		) {
			return 'trouble_connection';
		}

		// Status / daily guidance.
		if ( $this->contains_any( $q, array( 'is the copilot working', 'is copilt working', 'is the copilt working', 'is aicc working', 'is the aicc working', 'is it working', 'is everything ok', 'status', 'is copilot active', 'is copilt active', 'is aicc active', 'הכל תקינ', 'הכול תקינ', 'הכל בסדר', 'הכול עובד כמו שצריכ', 'הכל עובד כמו שצריכ', 'ה-copilot פועל', 'ה-copilt פועל', 'סטטוס המערכת' ) ) ) {
			return 'status_check';
		}
		// Conversation-experience round (2026-07-31): the bare 'what should i
		// do' needle was removed from this list (no existing test locks that
		// exact bare phrase to daily_focus -- only longer, more specific
		// phrasings like "What should I focus on today?" are tested, and
		// those still match via 'focus on today'/'quick win' below) so that
		// a genuinely distinct 'what_should_i_do' intent (checked near the
		// end of this method, alongside this round's other new families)
		// can classify it instead, without any duplicate-branch ambiguity.
		if ( $this->contains_any( $q, array( 'focus on today', 'focus today', 'priority', 'most important', 'three quick actions', 'quick actions', 'quick win', 'anything urgent', 'safely wait', 'useful actions', 'להתמקד היומ', 'במה כדאי להתמקד', 'מה כדאי לי לבדוק היומ', 'מה הכי חשוב כרגע', 'הצלחה מהירה אחת', 'שלוש פעולות מהירות', 'משהו דחופ', 'לחכות בבטחה', 'פעולות שימושיות' ) ) ) {
			return 'daily_focus';
		}
		if ( $this->contains_any( $q, array( 'blocker', 'blocking', 'anything wrong', 'חוסמ', 'חסמימ', 'משהו חוסמ', 'יש כרגע בעיות', 'משהו לא בסדר' ) ) ) {
			return 'blockers';
		}
		if ( $this->contains_any( $q, array( 'what changed', 'since my last visit', 'whats new', 'מה השתנה', 'מאז הביקור האחרונ', 'מה חדש' ) ) ) {
			return 'whats_changed';
		}

		// Recommendation explanation (remaining, non-"this specific
		// product" explanatory questions).
		if ( $this->contains_any( $q, array( 'discovery mode', 'what does discovery mean', 'מצב גילוי' ) ) ) {
			return 'discovery_mode';
		}
		// Round 4 bugfix (found by this round's own unit tests, see
		// docs/reco-conversational-system.md "Intent priority" table):
		// this check MUST be reachable before the generic has_negation
		// catch-all below -- "What can Reco not determine yet?" contains
		// "not " (a negation trigger) but no widget/sync/connection
		// keyword, so it used to be wrongly swallowed by the generic
		// trouble_general catch-all before ever reaching this more
		// specific 'not determine' phrase.
		if ( $this->contains_any( $q, array( 'enough data', 'enough evidence', 'trust this', 'how confident', 'sample size', 'how fresh', 'reliable', 'cannot determine', 'cant determine', 'not determine', 'מספיק נתונימ', 'מספיק עדות', 'לסמוכ על התובנה', 'לסמוכ על זה', 'עד כמה אני יכול לסמוכ', 'גודל מדגמ', 'עד כמה הנתונימ עדכניימ', 'אמינ', 'לא יכול לקבוע', 'עדיינ לא יכול לקבוע', 'confidence' ) ) ) {
			return 'evidence_sufficiency';
		}

		// Metric definitions -- purely explanatory, no live data needed.
		// Deliberately checked AFTER evidence_sufficiency above (moved here
		// this round -- see the reordering note below for why).
		//
		// Final pre-commit release-truth correction, two compounding gaps
		// in the real production chip text "הסבירו הזמנות מסויעות."
		// ("Explain assisted orders."), both pre-existing and only now
		// surfaced by a newly-reachable code path, not introduced by it:
		// (1) 'הסבר' alone does not match the imperative-plural
		// conjugation "הסבירו" ("y'all explain") -- a י is inserted
		// between ב and ר; (2) the metric-keyword list only had "הזמנות
		// מיוחסות" (attributed orders) and was missing "הזמנות מסויעות"
		// (ASSISTED orders) entirely -- a genuinely different Hebrew
		// phrase, even though the English list already correctly includes
		// both 'assisted order' and 'attribution'.
		//
		// Ask Reco Metric Picker + Merchant-Specific Explanation round
		// (2026-08-29): the operator's own product contract explicitly
		// requires BOTH "Explain this metric" AND "Explain a metric" (EN),
		// and BOTH "הסבר את המדד" and "הסבר לי מדד" (HE) to trigger the
		// guided metric picker -- a strictly narrower "this metric"/"המדד
		// הזה"-only match (this condition's OWN prior fix, same round)
		// covered the first of each pair but not the second. Widened to
		// 'a metric' (EN) and bare 'מדד' (HE).
		//
		// This reintroduces the EXACT substring-collision risk an earlier
		// pass in this same round found and fixed by narrowing FROM bare
		// 'metric'/'מדד' in the first place: "What is a reliable metric?",
		// "Explain the confidence metric", and Hebrew "מה המשמעות של המדד
		// האמין שלי" all contain a bare metric-ish word alongside an
		// explain-type word, but are really evidence_sufficiency questions,
		// not requests to explain a Dashboard metric. The fix this time is
		// structural, not another ever-narrower keyword: this condition is
		// now checked AFTER evidence_sufficiency's own check above, which
		// already independently catches all 3 of those exact counter-
		// examples via ITS OWN specific keywords ('reliable'/'confidence'/
		// 'אמינ') -- they return 'evidence_sufficiency' before this
		// (relocated, now-later) condition is ever reached, so widening
		// back to 'a metric' here no longer re-collides with them.
		// Re-verified via direct classify_intent() testing against all 3
		// counterexamples plus both operator-required phrase pairs (see
		// tests/reco/run_ask_reco_metric_picker_tests.php). The unrelated
		// "isometric"/"symmetric"/"biometrics"-class collision (a bare
		// 'metric' substring inside a longer, unrelated English word) is
		// NOT reintroduced by this widening -- 'a metric'/'this metric' are
		// two-word phrases neither of those words contains.
		//
		// Independent-review finding, same round: bare Hebrew 'מדד' is a
		// TRUE HOMOGRAPH of the 3rd-person-singular past tense of the verb
		// "to measure" -- any conjugation with adjacent dalets ("מדדנו" =
		// "we measured", "מדדתי" = "I measured", "מדדתם"/"מדדו") contains
		// the bare substring, and the evidence_sufficiency reordering above
		// does NOT protect against this (it only catches 'reliable'/
		// 'confidence'/'אמינ', an unrelated collision class) -- confirmed
		// live: "הסבר לי איך מדדנו את המכירות" ("explain how we measured
		// sales," a methodology question) wrongly showed the metric picker.
		// Narrowed to 'המדד' (with the definite article -- "the metric," a
		// noun phrase; verified NOT a substring of any of those verb
		// conjugations, none of which are preceded by ה) for "הסבר את
		// המדד," plus 'לי מדד' (the specific 2-word phrase in "הסבר לי
		// מדד") for the other operator-required phrase -- both still exact
		// substrings of their real target phrases, neither a substring of
		// "מדדנו"/"מדדתי"/etc.
		if ( ( $this->contains_any( $q, array( 'what does', 'what is', 'explain' ) ) && $this->contains_any( $q, array( 'click rate', 'ctr', 'assisted revenue', 'assisted order', 'associated revenue', 'associated order', 'revenue share', 'attribution', 'this metric', 'a metric' ) ) )
			|| ( $this->contains_any( $q, array( 'מה זה', 'מה המשמעות של', 'הסבר', 'הסבירו', 'להסביר' ) ) && $this->contains_any( $q, array( 'שיעור הקלקות', 'הכנסה מיוחסת', 'הזמנות מיוחסות', 'הזמנות מסויעות', 'הכנסה משויכת', 'הזמנות משויכות', 'נתח הכנסות', 'ייחוס', 'המדד', 'לי מדד' ) ) )
		) {
			return 'metric_explanation';
		}

		// Hebrew conversation-input closure pass (2026-08-01): "shopper
		// patterns changing" must be checked BEFORE consumption_pattern's
		// bare 'קונימ' below -- Hebrew's plural construct state ("דפוסי
		// הקונימ", "patterns of the shoppers") genuinely requires the
		// plural "קונימ", unlike English's own disambiguating trick of
		// keeping this intent's phrases in the singular ("shopper pattern
		// changing" vs consumption_pattern's plural "shoppers"). Checked
		// here, ahead of the generic word, exactly like why_no_recommendations
		// is deliberately checked ahead of recommendations_active above.
		if ( $this->contains_any( $q, array( 'דפוסי הקונימ משתנימ', 'דפוס הקונימ משתנה', 'התנהגות הקונימ משתנה', 'משתנימ עמ הזמנ', 'משתנה עמ הזמנ' ) ) ) {
			return 'shopper_patterns_changing';
		}

		// Hebrew conversation-input closure pass (2026-08-01): same reason
		// as the shopper_patterns_changing guard just above -- a bare
		// "קונימ" (shoppers) is claimed by consumption_pattern immediately
		// below, so shopper_learnings' own Hebrew phrases (which naturally
		// also mention shoppers/customers) must be checked first.
		if ( $this->contains_any( $q, array( 'פרופיל הקונימ', 'מאפייני הקונימ', 'פרופיל הלקוחות', 'איזה סוג של קונה', 'איזה סוג של לקוח' ) ) ) {
			return 'shopper_learnings';
		}

		// A question about what the plugin collects, stores or sends is a PRIVACY question even when it names shoppers (consumption_pattern claims the bare word and, before the
		// store is connected, answered "finish setup first"). Answered locally by trust_privacy, connected or not.
		if ( $this->contains_any( $q, array(
			'what data do you', 'what data does', 'what do you collect', 'what do you send', 'what do you store', 'what do you share', 'what information do you', 'what shopper data', 'what personal data',
			'do you collect', 'do you send', 'do you store', 'do you share', 'your servers', 'to the service', 'sent to aicc', 'send to aicc', 'sent to copilt', 'send to copilt', 'data about my shoppers', 'data about shoppers', 'data about customers',
			'אילו נתונימ אתה אוספ', 'אילו נתונימ אתה שולח', 'מה אתה שולח', 'מה אתה אוספ',
			// Tracking questions (does it track shoppers or visitors; is tracking needed for the Widget): the local privacy answer says what is collected, that statistics are optional and
			// that the Widget needs a connected store, not tracking. Written in the normalised Hebrew form of this function (final letters folded).
			'do you track', 'does copilt track', 'does reco track', 'does aicc track', 'does it track', 'does the plugin track', 'does this plugin track', 'track my shoppers', 'track my visitors', 'track my customers',
			// P47 (privacy review P-3): consent / cookie questions are privacy questions too (the word "shoppers" in them used to route to the pairing-insight answer).
			'consent', 'cookie', 'הסכמה',
			'track shoppers', 'track visitors', 'track customers', 'need tracking', 'need to turn on tracking', 'need to enable tracking', 'need to switch on tracking', 'tracking required', 'tracking is required', 'requires tracking', 'require tracking',
			'מעקבימ אחרי', 'עוקבימ אחרי', 'עוקב אחרי', 'עוקבת אחרי', 'מעקב אחרי הקונימ', 'מעקב אחרי המבקרימ', 'צריכ מעקב', 'צריכ להפעיל מעקב', 'צריכה מעקב', 'מעקב נדרש', 'דורש מעקב', 'דורשת מעקב',
		) ) ) {
			return 'trust_privacy';
		}

		// Consumption behavior.
		if ( $this->contains_any( $q, array( 'shoppers', 'gateway product', 'overlooked product', 'shopping pattern', 'learned about', 'associated product', 'bought together', 'discover together', 'discovered together', 'promote together', 'strongest', 'product relationship', 'show me the pairing', 'קונימ', 'לקוחות שלי', 'למדת על', 'גילית על', 'התנהגות', 'דפוסימ', 'מגלימ יחד', 'מתגלימ יחד', 'להראות לי את השיוכ' ) ) ) {
			return 'consumption_pattern';
		}

		// Configuration.
		if ( $this->contains_any( $q, array( 'where can i change', 'how do i disable', 'widget placement', 'how do i change', 'safe to change', 'איפה אני יכול לשנות', 'איכ אני מבטל', 'מיקומ הווידגט', 'איכ אני משנה', 'בטוח לשנות' ) ) ) {
			return 'configuration_help';
		}

		// Trust / privacy.
		if ( $this->contains_any( $q, array( 'what data', 'personal data', 'privacy', 'shopper data', 'shopper information', 'personal shopper', 'reverse this', 'reversible', 'why should i trust', 'guarantee', 'אילו נתונימ', 'נתונימ אישיימ', 'פרטיות', 'נתוני לקוחות', 'מידע על לקוחות', 'מידע אישי על לקוחות', 'לבטל את זה', 'הפיכ', 'למה שאני אסמוכ עליכ', 'ערבות', 'מבטיח תוצאה' ) ) ) {
			return 'trust_privacy';
		}

		// Onboarding.
		if ( $this->contains_any( $q, array( 'first step', 'getting started', 'what should i do first', 'setup complete', 'is setup', 'why do i need to sync', 'setup step', 'הצעד הראשונ', 'איכ מתחילימ', 'ההגדרה הושלמה', 'האמ ההגדרה הושלמה', 'למה אני צריכ לסנכרנ', 'איזה שלב הגדרה חסר' ) ) ) {
			return 'onboarding_first_steps';
		}

		// Negation-gated troubleshooting -- deliberately LAST among the
		// "specific phrase" checks (moved here in round 4, after a unit
		// test caught the previous ordering swallowing "What can Reco not
		// determine yet?" into the generic trouble_general catch-all
		// before evidence_sufficiency's own, more specific 'not determine'
		// phrase ever got a chance to match). Every intent above this
		// point is matched on its own specific phrase and cannot be
		// spuriously triggered by a bare negation word, so it is always
		// safe to let them run first; this block is the catch-all for
		// negated phrases that matched nothing more specific. Round 3's
		// 'trouble_no_recommendations' no longer lives here -- absorbed
		// into the richer why_no_recommendations intent checked near the
		// top of this method.
		$negation_words = array( 'not ', 'isn', 'doesn', 'aren', 'don', 'won', 'wont', 'broken', 'fail', 'failing', 'issue', 'problem', 'wrong', 'stopped', 'cant', 'never', 'לא ', 'אינו', 'אינה', 'שבור', 'נכשל', 'בעיה', 'בעיות', 'לא בסדר', 'הפסיק', 'אפ פעמ לא', 'לא עובד', 'תקול' );
		$has_negation    = $this->contains_any( $q, $negation_words );

		if ( $has_negation && $this->contains_any( $q, array( 'widget', 'storefront', 'showing', 'appear', 'appearing', 'display', 'ווידגט', 'בחזית החנות', 'מוצג', 'מופיע', 'תצוגה' ) ) ) {
			return 'trouble_widget';
		}
		if ( $has_negation && $this->contains_any( $q, array( 'sync', 'syncing', 'catalog', 'product', 'סנכרונ', 'מסתנכרנ', 'קטלוג', 'מוצר' ) ) ) {
			return 'trouble_sync';
		}
		if ( $has_negation && $this->contains_any( $q, array( 'connect', 'connection', 'backend', 'store id', 'התחבר', 'חיבור', 'שרת', 'מזהה חנות' ) ) ) {
			return 'trouble_connection';
		}
		if ( $has_negation ) {
			return 'trouble_general';
		}

		// No-technical-terminology request rides on top of whichever intent
		// would otherwise match -- but if nothing else matched and this
		// phrase alone was sent, treat it as a status check in plain language.
		if ( $this->contains_any( $q, array( 'without technical', 'in simple terms', 'explain simply', 'בלי מונחימ טכניימ', 'במילימ פשוטות', 'תסביר בפשטות' ) ) ) {
			return 'status_check';
		}

		// -------------------------------------------------------------------
		// Conversation-experience round (2026-07-31): 23 new intent families
		// reaching the required minimum of 32, per docs/reco-conversation-
		// experience-rfc.md §5. Deliberately appended LAST, after every
		// existing specific-phrase branch above -- guarantees zero regression
		// against any existing, already-tested phrase: an existing branch
		// always wins ties by construction, since PHP short-circuits on the
		// first matching `if`/`return`. Trigger words below were hand-checked
		// against every existing branch's own word list to avoid stealing an
		// existing phrase's intent; kept distinct rather than broadened onto
		// an existing word (e.g. 'shopper' singular here, never the existing
		// 'shoppers' plural already claimed by consumption_pattern).
		// -------------------------------------------------------------------

		// Note: a bare 'strongest' or 'priority' substring is claimed by
		// consumption_pattern/daily_focus respectively (checked earlier,
		// intentionally not narrowed here to avoid touching an existing,
		// already-tested trigger) -- these two lists deliberately avoid
		// those two words so every needle here is actually reachable.
		if ( $this->contains_any( $q, array( 'biggest opportunity', 'best opportunity', 'top opportunity', 'ההזדמנות הגדולה ביותר', 'ההזדמנות הטובה ביותר', 'ההזדמנות המשמעותית ביותר' ) ) ) {
			return 'biggest_opportunity';
		}
		if ( $this->contains_any( $q, array( 'needs attention first', 'what needs my attention', 'what needs attention', 'what should i tackle first', 'מה דורש תשומת לב ראשונה', 'מה דורש תשומת לב', 'מה כדאי לטפל בו קודמ', 'מה צריכ את תשומת הלב שלי' ) ) ) {
			return 'needs_attention_first';
		}
		if ( $this->contains_any( $q, array( 'next best action', 'my next action', 'next action should i take', 'should i test first', 'what should i try first', 'what should i do next', 'הפעולה הבאה המומלצת', 'הפעולה הבאה שלי', 'מה כדאי לי לבדוק קודמ', 'מה הצעד הבא' ) ) ) {
			return 'next_best_action';
		}
		// Generic technical-failure retry chip (see technical_failure_followups())
		// -- this architecture keeps no per-turn "which check failed" state,
		// so a plain retry resolves to the general health/status check.
		if ( $this->contains_any( $q, array( 'try that check again', 'לנסות את הבדיקה שוב' ) ) ) {
			return 'status_check';
		}
		// Minimal Contextual Follow-Up Contract round (2026-09-02),
		// independent review finding: "what should I do NEXT" is a fresh,
		// forward-looking question -- semantically the same shape as
		// next_best_action's own "what is my next action," not a
		// referential "about that/this" follow-up -- so it must NOT share
		// this intent's new prior_focus_key consumption (see
		// resolve_focused_issue()'s own docblock). Moved to the
		// next_best_action needle list above (checked first, so this line
		// is never reached for that exact phrase); a bare "what should i
		// do" or an explicit "...about this/it" remains here, genuinely
		// referential.
		if ( $this->contains_any( $q, array( 'what should i do', 'what should i do about this', 'what should i do about it', 'מה כדאי לי לעשות' ) ) ) {
			return 'what_should_i_do';
		}
		// Minimal Contextual Follow-Up Contract round (2026-09-02): "How do
		// I fix that/it/this" asks for the exact same concrete-steps answer
		// as "What should I do about it" -- semantically identical, just a
		// different common phrasing the operator's own contract explicitly
		// named as a referential follow-up. Kept as its own needle list
		// (not merged into the one above) so it's independently traceable
		// to this round.
		if ( $this->contains_any( $q, array( 'how do i fix that', 'how do i fix it', 'how do i fix this', 'איכ אני מתקנ את זה', 'איכ מתקנימ את זה' ) ) ) {
			return 'what_should_i_do';
		}
		if ( $this->contains_any( $q, array( 'delivery healthy', 'recommendation delivery', 'is catalog or recommendation delivery', 'אספקה תקינה', 'אספקת' ) ) ) {
			return 'delivery_health';
		}
		if ( $this->contains_any( $q, array( 'sufficient data', 'data sufficient', 'enough shopper activity', 'enough purchases yet', 'enough orders yet', 'נתונימ מספיקימ', 'מספיק פעילות קונימ', 'מספיק הזמנות עדיינ', 'מספיק רכישות עדיינ' ) ) ) {
			return 'data_sufficiency';
		}
		if ( $this->contains_any( $q, array( 'is this data recent', 'is this up to date', 'when was this last updated', 'is the data current', 'הנתונימ מעודכנימ', 'זה מעודכנ', 'מתי עודכנ לאחרונה', 'האמ הנתונימ נוכחיימ' ) ) ) {
			return 'data_freshness';
		}
		// Note: a bare 'what data' substring is claimed by trust_privacy
		// (checked earlier, deliberately unchanged) -- every needle here
		// avoids that exact two-word substring so it's actually reachable.
		// Hebrew mirrors the same avoidance: 'אילו נתונימ' (trust_privacy)
		// vs 'על אילו נתונימ זה מבוסס' (data_basis, a longer, distinct
		// compound) below.
		if ( $this->contains_any( $q, array( 'powers this number', 'powers this insight', 'where does this number come from', 'what is the source of this', 'מניע את המספר הזה', 'מניע את התובנה הזו', 'מאיפה מגיע המספר הזה', 'מה המקור של זה', 'על אילו נתונימ זה מבוסס' ) ) ) {
			return 'data_basis';
		}
		// Hebrew conversation-input closure pass (2026-08-01): shopper_learnings'
		// Hebrew phrases deliberately avoid the word "התנהגות" (behavior) --
		// consumption_pattern above already claims a bare "התנהגות" (needed
		// so "יש דפוסימ בהתנהגות של הלקוחות?" reaches the grounded shopper/
		// discovery response, per the spec's own required example), so this
		// intent uses genuinely distinct wording ("profile"/"characteristics")
		// to stay reachable rather than fighting over the same substring.
		if ( $this->contains_any( $q, array( 'shopper behavior summary', 'summarize shopper behavior', 'shopper behavior overview', 'what kind of shopper', 'פרופיל הקונימ', 'מאפייני הקונימ', 'איזה סוג של קונה', 'איזה סוג של לקוח' ) ) ) {
			return 'shopper_learnings';
		}
		if ( $this->contains_any( $q, array( 'related categories', 'categories appear related', 'category relationships', 'קטגוריות קשורות', 'קטגוריות נראות קשורות', 'קשרי קטגוריות', 'קשרי הקטגוריות' ) ) ) {
			return 'related_categories';
		}
		if ( $this->contains_any( $q, array( 'shopper patterns changing', 'shopper pattern changing', 'is shopper behavior changing', 'changing over time' ) ) ) {
			return 'shopper_patterns_changing';
		}
		if ( $this->contains_any( $q, array( 'currently being recommended', 'what is currently recommended', 'products are recommended right now', 'מה מומלצ כרגע', 'מוצרימ מומלצימ כרגע' ) ) ) {
			return 'current_recommendations';
		}
		if ( $this->contains_any( $q, array( 'recommendation coverage', 'how broad is recommendation', 'coverage of my catalog', 'how many products get recommendations', 'כיסוי ההמלצות', 'כמה רחב הכיסוי', 'כיסוי המלצות', 'כמה מוצרימ מקבלימ המלצות' ) ) ) {
			return 'recommendation_coverage';
		}
		if ( $this->contains_any( $q, array( 'is my catalog healthy', 'catalog health', 'catalog quality', 'הקטלוג שלי תקינ', 'תקינות הקטלוג', 'איכות הקטלוג' ) ) ) {
			return 'catalog_health';
		}
		if ( $this->contains_any( $q, array( 'products hidden', 'products unavailable', 'hard to recommend', 'difficult to recommend' ) ) ) {
			return 'catalog_visibility_issues';
		}
		if ( $this->contains_any( $q, array( 'merchandising opportunit', 'collection opportunit', 'featured collection idea', 'הזדמנויות לקולקציות', 'למרצנדייזינג', 'רעיונ לקולקציה מומלצת' ) ) ) {
			return 'merchandising_opportunities';
		}
		if ( $this->contains_any( $q, array( 'bundle opportunit', 'pairing opportunit', 'products to bundle', 'הזדמנויות פוטנציאליות לחבילות מוצרימ', 'הזדמנות לחבילה', 'הזדמנות לזיווג מוצרימ', 'מוצרימ לחבילה' ) ) ) {
			return 'pairing_bundle_opportunities';
		}
		if ( $this->contains_any( $q, array( 'performing well', 'top performing product', 'whats working well', 'מניב תוצאות טובות', 'מוצר מוביל בביצועימ', 'מה עובד טוב' ) ) ) {
			return 'performing_well';
		}
		// Note: a bare negation word ('not ') is claimed by the negation-
		// gated catch-all above (checked earlier, deliberately unchanged)
		// -- every needle here avoids that word so it's actually reachable.
		// Same discipline for Hebrew: none of these phrases contain 'לא '.
		if ( $this->contains_any( $q, array( 'underperforming', 'worst performing product', 'products need improvement', 'מניב תוצאות חלשות', 'הביצועימ הכי חלשימ', 'צריכימ שיפור' ) ) ) {
			return 'underperforming';
		}
		if ( $this->contains_any( $q, array( 'has performance changed', 'did performance change', 'performance trend', 'האמ הביצועימ השתנו', 'הביצועימ השתנו', 'מגמת הביצועימ' ) ) ) {
			return 'performance_changed';
		}
		if ( $this->contains_any( $q, array( 'business outcome', 'what should i monitor', 'what outcome should i track', 'איזו תוצאה עסקית', 'תוצאה עסקית לעקוב', 'מה כדאי לי לעקוב אחריו' ) ) ) {
			return 'business_outcome_monitoring';
		}
		// Ask Reco Dead Action Remediation round (2026-08-29): the ACTUAL
		// .po translation of the "Ask about another area" chip is "לשאול
		// על תחום אחר" (infinitive "to ask") -- 'שאל על תחומ אחר' below is
		// the imperative form ("ask"), not a contiguous substring of the
		// infinitive "לשאול" ("to ask"), so it never matched. NOT a sofit
		// (final-letter) issue like the metric_explanation fix above --
		// "תחומ"/"עמ" here are ALREADY correctly spelled with the regular
		// (non-final) מ, matching classify_intent()'s own documented input
		// normalization (see this method's own opening comment: every
		// sofit letter in the INCOMING question is folded to its regular
		// form before any needle here is checked, so every needle in this
		// file is deliberately written in regular-letter form -- confirmed
		// directly: real, correctly-typed Hebrew using final forms, e.g.
		// "מוצרים מוסתרים", matches its own regular-form needle just fine).
		// An earlier version of this exact fix mistakenly added a NEW
		// needle spelled with final forms ("תחום"), which -- per that same
		// normalization step -- could never match anything, since the
		// question it's compared against is always already folded to
		// regular form first. Fixed by adding the exact real phrase,
		// correctly spelled in regular-letter form this time ("תחומ", not
		// "תחום"), as its own flat OR-list entry -- matching this file's
		// own established single-list convention for this intent, not a
		// new two-list AND that risks narrowing every OTHER phrase already
		// matching here.
		if ( $this->contains_any( $q, array( 'what can you help', 'what can reco help', 'what can you do', 'help me with', 'ask about another area', 'במה אתה יכול לעזור לי', 'במה reco יכול לעזור', 'מה אתה יכול לעשות', 'עזור לי עמ', 'שאל על תחומ אחר', 'לשאול על תחומ אחר', 'מה עוד כדאי לבדוק' ) ) ) {
			return 'capability_explorer';
		}
		if ( $this->contains_any( $q, array( 'guide me to', 'take me to the dashboard', 'open the relevant dashboard', 'where do i find this on the dashboard', 'להוביל אותי לאזור הרלוונטי בדשבורד', 'קח אותי לדשבורד', 'פתח את הדשבורד הרלוונטי', 'איפה אני רואה את זה בדשבורד' ) ) ) {
			return 'dashboard_navigation';
		}

		// -------------------------------------------------------------------
		// RFC's original PR3 (Trend Intelligence Ask Reco intents, 2026-08-06):
		// docs/trend-intelligence-integration-rfc.md's Appendix defines 12
		// canonical `market_trend_*` intents. Deliberately appended LAST,
		// after every existing branch above -- same zero-regression
		// discipline the "23 new intent families" block above already
		// established: 'trend'/'market'/'טרנד'/'מגמה'/'שוק' do not appear in
		// any earlier needle in this method (verified directly against this
		// file), so an existing branch can only ever win a tie by already
		// having a MORE specific phrase match first, exactly as intended --
		// see e.g. 'performance trend' (performance_changed, checked well
		// above) vs. this block's own bare 'trend' usage below.
		//
		// Ordering WITHIN this block also follows that same specific-before-
		// generic discipline: every contextual follow-up/action intent
		// (explain score/sources/freshness, compare, catalog-match, related,
		// save, watch, refresh, next-action) is checked before the two
		// broad "run a fresh check" intents, since several of those
		// follow-up phrases (e.g. "refresh the trend check") legitimately
		// contain a broad check-trigger substring (e.g. "trend check") and
		// must not be swallowed by it.
		// -------------------------------------------------------------------

		if ( $this->contains_any( $q, array( 'why this score', 'why is the score', 'explain the trend score', 'what does the trend score mean', 'trend score mean', 'למה הציונ הזה', 'הסבר את הציונ', 'מה המשמעות של הציונ' ) ) ) {
			return 'market_trend_explain_score';
		}
		if ( $this->contains_any( $q, array( 'which sources contributed', 'which market sources', 'what sources fed this trend', 'sources behind this trend', 'which sources were used for this trend', 'אילו מקורות תרמו', 'אילו מקורות שוק', 'מאיפה מגיעימ נתוני המגמה' ) ) ) {
			return 'market_trend_explain_sources';
		}
		if ( $this->contains_any( $q, array( 'is this trend data fresh', 'is this trend live', 'is the trend result cached', 'when was this trend last checked', 'trend freshness', 'האמ נתוני המגמה עדכניימ', 'האמ המגמה הזאת בזמנ אמת', 'מתי נבדקה המגמה הזאת לאחרונה' ) ) ) {
			return 'market_trend_explain_freshness';
		}
		// Honest decline (see response_market_trend_unavailable()) -- PR2.5's
		// Backend API has no endpoint for any of these three, so they are
		// still RECOGNIZED here (never misrouted into an unrelated existing
		// intent, never a dead-end 'unsupported') but answered truthfully
		// as not-yet-available rather than fabricated.
		if ( $this->contains_any( $q, array( 'compare this trend', 'compare it with a similar product', 'compare two products trend', 'compare market trend', 'השווה מגמה', 'תשווה בינ שני מוצרימ', 'השווה עמ מוצר דומה' ) ) ) {
			return 'market_trend_compare_products';
		}
		if ( $this->contains_any( $q, array( 'similar products do i have', 'do i already sell something like this', 'catalog matches for this trend', 'what do i have in my catalog like this', 'אילו מוצרימ דומימ יש לי בקטלוג', 'האמ יש לי משהו דומה בקטלוג', 'התאמות בקטלוג למגמה הזאת' ) ) ) {
			return 'market_trend_find_catalog_matches';
		}
		if ( $this->contains_any( $q, array( 'show related market', 'show me related trends', 'related market signals', 'הראה שוק קשור', 'תראה לי מגמות קשורות' ) ) ) {
			return 'market_trend_show_related';
		}
		if ( $this->contains_any( $q, array( 'save this as a product idea', 'save as a product idea', 'track this product idea', 'save this idea', 'שמור את זה כרעיונ למוצר', 'שמור רעיונ למוצר' ) ) ) {
			return 'market_trend_save_product_idea';
		}
		if ( $this->contains_any( $q, array( 'watch this product idea', 'watch this trend', 'watch this idea', 'add this to my watchlist', 'עקוב אחרי המגמה הזאת', 'עקוב אחרי הרעיונ הזה', 'הוספ לרשימת המעקב', 'שימ את זה במעקב' ) ) ) {
			return 'market_trend_watch';
		}
		if ( $this->contains_any( $q, array( 'refresh this trend', 'check this trend again', 'refresh the trend check', 'run the trend check again', 'רעננ את המגמה', 'בדוק את המגמה שוב', 'הרצ בדיקת מגמה מחדש' ) ) ) {
			return 'market_trend_refresh';
		}
		// Deliberately distinct phrasing from the generic 'what_should_i_do'
		// intent's own needles above (which already claim the bare "what
		// should i do" substring) -- see this block's own module-level
		// comment above.
		if ( $this->contains_any( $q, array( 'next step for this trend', 'next step for this product idea', 'what next for this trend', 'what next for this product idea', 'מה כדאי לעשות עמ הרעיונ הזה', 'מה הצעד הבא לגבי המגמה הזאת' ) ) ) {
			return 'market_trend_next_action';
		}
		if ( ( $this->contains_any( $q, array( 'category' ) ) || $this->contains_any( $q, array( 'קטגוריה' ) ) )
			&& $this->contains_any( $q, array( 'trend', 'trendy', 'trending', 'market', 'demand', 'טרנד', 'טרנדי', 'מגמה', 'מגמת', 'ביקוש', 'שוק' ) )
		) {
			return 'market_trend_check_category';
		}
		if ( $this->contains_any( $q, array(
			'how trendy is', 'is this trending', 'is it trending', 'trending right now', 'market trend for',
			'check the market trend', 'check the trend for', 'is there demand for', 'is there market demand',
			'check another product', 'check a different product',
			'טרנדי', 'מה המגמה של', 'מה מגמת השוק', 'יש ביקוש ל', 'בדוק מגמת שוק', 'בדיקת מגמה', 'בדוק את המגמה של', 'בדוק מוצר אחר',
		) ) ) {
			return 'market_trend_check_product';
		}

		return 'unsupported';
	}

	/**
	 * Round 4 (2026-07-30): dedicated absence-word detector for "why are
	 * there no recommendations" style questions, deliberately broader than
	 * the general has_negation list (this exact question must never be
	 * missed again). Gated on ALSO containing 'recommend'/'suggestion'/
	 * 'click'/'impression' so a bare "no"/"not" elsewhere in an unrelated
	 * sentence can't trigger it alone. Verified against all 9 owner-
	 * required phrasings in docs/reco-conversational-system.md.
	 */
	private function is_why_no_recommendations( $q ) {
		// Hebrew conversation-input closure pass (2026-08-01): 'המלצ' covers
		// המלצה/המלצות/להמליצ; 'מומלצ'/'מומלצימ' covers the participle form
		// (which does not share the 'המלצ' stem); 'הצע'/'הקלק'/'חשיפ' cover
		// suggestion/click/impression the same way.
		if ( ! $this->contains_any( $q, array( 'recommend', 'suggestion', 'click', 'impression', 'המלצ', 'מומלצ', 'מומלצימ', 'הצע', 'הקלק', 'חשיפ' ) ) ) {
			return false;
		}
		// Deliberately compound Hebrew phrases ('עדיינ אינ'/'עדיינ לא'), not
		// a bare 'עדיינ' -- a bare "still" would wrongly hijack neutral
		// questions like "are recommendations still active?" (עדיינ פעילות)
		// before recommendations_active ever gets a chance to match.
		return $this->contains_any( $q, array(
			'no ', 'not ', 'isn', 'doesn', 'aren', 'don', 'unavailable', 'empty',
			'nothing', 'none', 'zero', 'missing', 'still', 'when will',
			'אינ', 'לא ', 'עדיינ אינ', 'עדיינ לא', 'חסר', 'אפס', 'ריק', 'מתי יהיו', 'מתי תהיה',
		) );
	}

	private function contains_any( $haystack, array $needles ) {
		foreach ( $needles as $needle ) {
			if ( false !== strpos( $haystack, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Conversation-experience round (2026-07-31): resolves a small, fixed
	 * set of context-dependent short follow-ups against the single prior
	 * resolved intent id (never a stored transcript). Deliberately narrow
	 * and honest -- a phrase like "What about the other product?" is NOT
	 * handled here, since this architecture keeps no per-product state
	 * across turns and answering it would require inventing context that
	 * doesn't exist; it safely falls through to the normal keyword checks
	 * (and, if nothing matches, the no-dead-end 'unsupported' response).
	 * Returns '' (no match) rather than 'unsupported' directly, so the
	 * caller still runs the full normal classification for anything this
	 * shortcut doesn't recognize.
	 */
	private function classify_contextual_short_followup( $bare, $prior_intent ) {
		if ( '' === $bare ) {
			return '';
		}

		// RFC's original PR3 (Trend Intelligence, 2026-08-06): the SAME
		// short-follow-up mechanism this method already provides, extended
		// with trend-specific resolutions -- a bare "Why?" after a trend
		// result means "why this score," not the generic
		// evidence_sufficiency/data_basis this method resolves to for every
		// other prior intent. Checked BEFORE the generic mapping below so
		// it takes priority whenever the prior turn was actually a trend
		// result; falls through to the generic mapping for every other
		// prior_intent, unchanged.
		$trend_result_intents = array(
			'market_trend_check_product', 'market_trend_check_category', 'market_trend_explain_score',
			'market_trend_explain_sources', 'market_trend_explain_freshness', 'market_trend_refresh',
			'market_trend_save_product_idea', 'market_trend_watch',
		);
		if ( in_array( $prior_intent, $trend_result_intents, true ) ) {
			if ( 'why' === $bare || 'למה' === $bare ) {
				return 'market_trend_explain_score';
			}
			if ( in_array( $bare, array( 'show me more', 'tell me more', 'תראה לי עוד', 'תסביר יותר' ), true ) ) {
				return 'market_trend_explain_sources';
			}
			if ( in_array( $bare, array( 'is this recent', 'is that recent', 'זה עדכני', 'זה טרי' ), true ) ) {
				return 'market_trend_explain_freshness';
			}
			if ( in_array( $bare, array( 'compare it', 'compare them', 'תשווה ביניהמ' ), true ) ) {
				return 'market_trend_compare_products';
			}
		}

		// Intents whose whole point is presenting a "finding" -- a bare
		// "Why?" after one of these means "why should I believe this
		// finding," which is what evidence_sufficiency answers. A bare
		// "Why?" after anything else (or with no prior turn at all) is
		// closest to "what is this based on."
		$finding_intents = array(
			'consumption_pattern', 'biggest_opportunity', 'shopper_learnings', 'related_categories',
			'merchandising_opportunities', 'pairing_bundle_opportunities', 'performing_well',
			'underperforming', 'why_no_recommendations', 'explain_recommendation', 'next_best_action',
			// Ask Reco Metric Picker round (2026-08-29), independent-review
			// finding: metric_explanation was missing from this list, so a
			// bare "Why?" right after Reco showed a specific metric's real
			// current value fell to the generic data_basis response
			// ("Findings here come from your own synced catalog...") --
			// truthful but ignores that a real number was just shown.
			// evidence_sufficiency ("why should I believe this") is the
			// natural reading of "Why?" immediately after being told a
			// specific figure, same as every other finding-presenting
			// intent in this list.
			'metric_explanation',
		);
		// Hebrew conversation-input closure pass (2026-08-01): the same
		// short-follow-up phrases, in natural Hebrew, resolved against the
		// SAME $finding_intents / prior_intent logic above -- one canonical
		// mapping, two languages, never a parallel decision tree. Written
		// in already-normalized form (no niqqud, no geresh, no apostrophe)
		// to match how $bare was built above. "מה לגבי המוצר השני?" ("what
		// about the other product?") is deliberately NOT handled here,
		// mirroring the English "what about the other product" gap noted
		// above -- this architecture keeps no per-product state across
		// turns, so answering it would require inventing context that
		// doesn't exist; it safely falls through to normal classification.
		if ( 'why' === $bare || 'למה' === $bare || 'איכ אתה יודע' === $bare ) {
			return in_array( $prior_intent, $finding_intents, true ) ? 'evidence_sufficiency' : 'data_basis';
		}
		if ( in_array( $bare, array( 'can i trust that', 'can i trust this', 'can i trust it', 'אפשר לסמוכ על זה', 'אפשר לסמוכ עליו', 'עד כמה זה אמינ' ), true ) ) {
			return 'evidence_sufficiency';
		}
		if ( in_array( $bare, array( 'show me more', 'tell me more', 'תראה לי עוד', 'תסביר יותר' ), true ) ) {
			return 'data_basis';
		}
		if ( in_array( $bare, array( 'compare it', 'compare them', 'תשווה ביניהמ' ), true ) ) {
			return 'performing_well';
		}
		if ( in_array( $bare, array( 'is this recent', 'is that recent', 'זה עדכני', 'זה טרי' ), true ) ) {
			return 'data_freshness';
		}
		if ( in_array( $bare, array( 'מה הצעד הבא' ), true ) ) {
			return 'next_best_action';
		}
		if ( in_array( $bare, array( 'איפה אני רואה את זה' ), true ) ) {
			return 'dashboard_navigation';
		}
		if ( in_array( $bare, array( 'מה עוד כדאי לבדוק' ), true ) ) {
			return 'capability_explorer';
		}
		return '';
	}

	// -------------------------------------------------------------------------
	// Response construction
	// -------------------------------------------------------------------------

	/**
	 * One authoritative response schema (see docs/reco-conversational-
	 * system.md). Every field is either a fixed template string or a real
	 * value read from $ctx -- never a fabricated number, percentage, or
	 * causal claim. `evidence` is a list of short, honest strings; `cta`/
	 * `secondary_cta` are safe same-page anchors or admin_url() links only
	 * (never a raw external URL, never a mutating action in this round).
	 */
	private function build_response( $intent, array $ctx, $question = '', $prior_trend_query_id = '', $prior_product_idea_id = '', $metric_key = '', $prior_focus_key = '' ) {
		// Adversarial-review finding: a brand-new, all-zero store must not
		// receive a wall of "insufficient data" answers to its very first
		// question. Any intent that fundamentally depends on real activity
		// (evidence/consumption/whats_changed/daily_focus's "opportunity"
		// framing) is redirected to the SAME onboarding waterfall the
		// Copilt Signal Card already uses, if onboarding is incomplete --
		// one honest source of truth, not a second invented priority order.
		//
		// Round 4 (2026-07-30) deliberately does NOT add why_no_recommendations
		// (or recommendations_active/performance_funnel) to this list: the
		// owner's own required branches for that intent (A: catalog not
		// synced, D: Widget not configured, ...) ARE the incomplete-setup
		// case, stated more specifically than a generic redirect would --
		// routing it through here first would make those branches
		// permanently unreachable.
		// 14-Day Value Report round: extracted to its own method
		// (is_onboarding_incomplete() below) so the Value Report's
		// non-interactive wrappers (get_priority_issue_card() etc.) can
		// apply this SAME gate and genuinely match what a live Ask Reco
		// chat turn would show for the same $ctx -- see that method's own
		// docblock. Formula itself is unchanged.
		$onboarding_incomplete  = $this->is_onboarding_incomplete( $ctx );
		$data_dependent_intents = array(
			'daily_focus', 'whats_changed', 'explain_recommendation', 'evidence_sufficiency', 'consumption_pattern', 'blockers',
			// Conversation-experience round (2026-07-31): new intents that
			// depend on real activity the same way consumption_pattern/
			// blockers already do -- routed through the SAME onboarding
			// waterfall rather than each inventing its own "not set up yet"
			// framing. Intents with their own more-specific real-signal
			// branches (catalog_health, recommendation_coverage,
			// current_recommendations, delivery_health, data_sufficiency,
			// data_freshness, data_basis, capability_explorer,
			// dashboard_navigation, performance_changed) are deliberately
			// EXCLUDED here for the same reason why_no_recommendations/
			// recommendations_active/performance_funnel already are --
			// their own branches are more specific than a generic redirect.
			'biggest_opportunity', 'needs_attention_first', 'next_best_action', 'what_should_i_do',
			'shopper_learnings', 'related_categories', 'shopper_patterns_changing',
			'merchandising_opportunities', 'pairing_bundle_opportunities',
			'performing_well', 'underperforming', 'business_outcome_monitoring',
		);

		if ( $onboarding_incomplete && in_array( $intent, $data_dependent_intents, true ) ) {
			return $this->response_onboarding_redirect( $ctx );
		}

		switch ( $intent ) {
			case 'trouble_widget':
				return $this->response_trouble_widget( $ctx );
			case 'why_no_recommendations':
				return $this->response_why_no_recommendations( $ctx );
			case 'recommendations_active':
				return $this->response_recommendations_active( $ctx );
			case 'performance_funnel':
				return $this->response_performance_funnel( $ctx );
			case 'metric_explanation':
				return $this->response_metric_explanation( $ctx, $question, $metric_key );
			case 'trouble_sync':
				return $this->response_trouble_sync( $ctx );
			case 'trouble_connection':
				return $this->response_trouble_connection( $ctx );
			case 'trouble_general':
				return $this->response_trouble_general( $ctx );
			case 'status_check':
				return $this->response_status_check( $ctx );
			case 'daily_focus':
				return $this->response_daily_focus( $ctx );
			case 'blockers':
				return $this->response_blockers( $ctx );
			case 'whats_changed':
				return $this->response_whats_changed( $ctx );
			case 'explain_recommendation':
				return $this->response_explain_recommendation( $ctx );
			case 'discovery_mode':
				return $this->response_discovery_mode( $ctx );
			case 'evidence_sufficiency':
				return $this->response_evidence_sufficiency( $ctx );
			case 'consumption_pattern':
				return $this->response_consumption_pattern( $ctx );
			case 'configuration_help':
				return $this->response_configuration_help( $ctx );
			case 'trust_privacy':
				return $this->response_trust_privacy( $ctx );
			case 'onboarding_first_steps':
				return $this->response_onboarding_redirect( $ctx );
			// Conversation-experience round (2026-07-31): 23 new intent
			// families, see docs/reco-conversation-experience-rfc.md §5.
			case 'biggest_opportunity':
				return $this->response_biggest_opportunity( $ctx );
			case 'needs_attention_first':
				return $this->response_needs_attention_first( $ctx );
			case 'next_best_action':
				return $this->response_next_best_action( $ctx );
			case 'what_should_i_do':
				return $this->response_what_should_i_do( $ctx, $prior_focus_key );
			case 'delivery_health':
				return $this->response_delivery_health( $ctx );
			case 'data_sufficiency':
				return $this->response_data_sufficiency( $ctx );
			case 'data_freshness':
				return $this->response_data_freshness( $ctx );
			case 'data_basis':
				return $this->response_data_basis( $ctx );
			case 'shopper_learnings':
				return $this->response_shopper_learnings( $ctx );
			case 'related_categories':
				return $this->response_related_categories( $ctx );
			case 'shopper_patterns_changing':
				return $this->response_shopper_patterns_changing( $ctx );
			case 'current_recommendations':
				return $this->response_current_recommendations( $ctx );
			case 'recommendation_coverage':
				return $this->response_recommendation_coverage( $ctx );
			case 'catalog_health':
				return $this->response_catalog_health( $ctx );
			case 'catalog_visibility_issues':
				return $this->response_catalog_visibility_issues( $ctx );
			case 'merchandising_opportunities':
				return $this->response_merchandising_opportunities( $ctx );
			case 'pairing_bundle_opportunities':
				return $this->response_pairing_bundle_opportunities( $ctx );
			case 'performing_well':
				return $this->response_performing_well( $ctx );
			case 'underperforming':
				return $this->response_underperforming( $ctx );
			case 'performance_changed':
				return $this->response_performance_changed( $ctx );
			case 'business_outcome_monitoring':
				return $this->response_business_outcome_monitoring( $ctx );
			case 'capability_explorer':
				return $this->response_capability_explorer( $ctx );
			case 'dashboard_navigation':
				return $this->response_dashboard_navigation( $ctx );
			// RFC's original PR3 (Trend Intelligence, 2026-08-06): the 12
			// canonical `market_trend_*` intents from the RFC's own
			// appendix -- see docs/trend-intelligence-integration-rfc.md
			// §17/Appendix. 9 are fully implemented against the AICC
			// Backend's real PR2.5 API; 3 (compare_products/
			// find_catalog_matches/show_related) are honestly declined --
			// see response_market_trend_unavailable()'s own doc-comment for
			// exactly why, rather than fabricating a feature the Backend
			// does not yet expose.
			case 'market_trend_check_product':
			case 'market_trend_check_category':
				return $this->response_market_trend_check( $ctx, $question );
			case 'market_trend_explain_score':
				return $this->response_market_trend_explain_score( $ctx, $question, $prior_trend_query_id );
			case 'market_trend_explain_sources':
				return $this->response_market_trend_explain_sources( $ctx, $question, $prior_trend_query_id );
			case 'market_trend_explain_freshness':
				return $this->response_market_trend_explain_freshness( $ctx, $question, $prior_trend_query_id );
			case 'market_trend_refresh':
				return $this->response_market_trend_refresh( $ctx, $question, $prior_trend_query_id );
			case 'market_trend_save_product_idea':
				return $this->response_market_trend_save_product_idea( $ctx, $question, $prior_trend_query_id );
			case 'market_trend_watch':
				return $this->response_market_trend_watch( $ctx, $question, $prior_product_idea_id );
			case 'market_trend_next_action':
				return $this->response_market_trend_next_action( $ctx, $question, $prior_trend_query_id, $prior_product_idea_id );
			case 'market_trend_compare_products':
			case 'market_trend_find_catalog_matches':
			case 'market_trend_show_related':
				return $this->response_market_trend_unavailable( $ctx, $intent, $question );
			default:
				return $this->response_unsupported( $ctx );
		}
	}

	private function base_response() {
		return array(
			'type'                 => 'status',
			'title'                => '',
			'message'              => '',
			'evidence'             => array(),
			'freshness'            => null,
			'cta'                  => null,
			'secondary_cta'        => null,
			'suggested_followups'  => array(),
			'reco_state'           => 'neutral',
			'severity'             => 'info',
			'a11y_announcement'    => '',
			// Round 3 (2026-07-30): an optional structured rich-card
			// object, rendered specially by reco.js's renderCard() when
			// present -- a richer alternative to the plain title/message
			// shape for the handful of responses where real, structured
			// data genuinely exists to show (never fabricated to fill a
			// card shape). null means "plain text response," exactly
			// today's existing rendering. Card 'type' values: 'insight'
			// (a real product-affinity pairing -- also serves as this
			// round's "Product Relationship Card"), 'status' (a real
			// checklist of connection/sync/tracking/storefront signals --
			// also serves as this round's "Technical Status" and
			// "Recommendation Readiness" cards), 'checklist' (the real
			// onboarding step list). Round 4 (2026-07-30) adds 3 genuinely
			// new types rather than proliferating near-duplicates of the
			// 3 above: 'diagnostic' (situation/evidence/likely_reason/
			// next_step, for "why is this not working" questions),
			// 'funnel' (impressions -> clicks -> attributed orders, real
			// counts only, never a computed rate not already provided by
			// the Backend), 'metric' (name/meaning/interpretation/
			// limitation, for definitional questions -- no live data).
			'card'                 => null,
		);
	}

	/**
	 * Conversation-experience round (2026-07-31): the single choke point for
	 * every response's suggested_followups. Owner spec: "no dead ends" --
	 * every response (success, empty-but-healthy, insufficient-data,
	 * unsupported, technical-failure) must offer exactly 3 chips, taxonomy
	 * DEEPEN (more evidence/confidence/explanation of THIS finding) / ACT (a
	 * concrete next step or Dashboard action) / PIVOT (a different,
	 * genuinely useful subject). Every string passed in here must already
	 * have a matching classify_intent() branch -- enforced by
	 * tests/reco/run_reco_chip_validation_tests.php, not just by convention.
	 */
	private function build_followups( $deepen, $act, $pivot ) {
		return array( $deepen, $act, $pivot );
	}

	/**
	 * Real, non-fabricated trust tag for the consumption-insight pairing --
	 * derived only from the actual reason_code the relay/cache already
	 * returned (same vocabulary as AICC_Settings::
	 * get_consumption_insight_reason_label()), never an invented percentage
	 * or interaction count. Matches the "compact trust pattern" required by
	 * this round's spec (e.g. "Early signal · Same category") using only
	 * real values.
	 */
	private function build_consumption_trust_tag( $reason_code ) {
		$confirmed = array( 'merchant_pin', 'woo_cross_sell', 'woo_upsell' );
		$reliable  = array( 'fbt_high_confidence' );
		if ( in_array( $reason_code, $confirmed, true ) ) {
			return __( 'Confirmed · Set by you in WooCommerce', 'copilt-recommendations-for-woocommerce' );
		}
		if ( in_array( $reason_code, $reliable, true ) ) {
			return __( 'Reliable pattern · From real order history', 'copilt-recommendations-for-woocommerce' );
		}
		if ( in_array( $reason_code, array( 'category_fallback', 'same_category' ), true ) ) {
			return __( 'Early signal · Same category, not yet a proven purchase pattern', 'copilt-recommendations-for-woocommerce' );
		}
		return __( 'Early signal · Based on current catalog activity', 'copilt-recommendations-for-woocommerce' );
	}

	/**
	 * New response component (round 2026-07-31), §7 of the RFC: a direct
	 * next-step recommendation distinct from a raw insight -- one headline
	 * finding plus one recommended action, used by merchandising/pairing/
	 * next-best-action intents that point at real merchant-insights-snapshot
	 * data. Every field is either a fixed template or a real string already
	 * computed upstream -- never a fabricated score.
	 */
	private function build_recommendation_card( $headline, $detail, $recommended_action, $trust_tag, $secondary_note = '' ) {
		return array(
			'type'               => 'recommendation',
			'headline'           => $headline,
			'detail'             => $detail,
			'recommended_action' => $recommended_action,
			'trust_tag'          => $trust_tag,
			'secondary_note'     => $secondary_note,
		);
	}

	/**
	 * New response component: two labeled columns (e.g. "Performing well" /
	 * "Underperforming"), each a short list of real strings -- never padded
	 * with an invented row to make both columns equal length.
	 */
	private function build_comparison_card( $left_label, array $left_items, $right_label, array $right_items, $note = '' ) {
		return array(
			'type'        => 'comparison',
			'left_label'  => $left_label,
			'left_items'  => array_values( $left_items ),
			'right_label' => $right_label,
			'right_items' => array_values( $right_items ),
			'note'        => $note,
		);
	}

	/**
	 * New response component: the compact "trust and data communication"
	 * pattern required by this round's spec -- a real category (confirmed /
	 * reliable pattern / early signal / limited-data / unavailable) plus the
	 * real basis string, never a fabricated confidence percentage.
	 */
	private function build_confidence_card( $category_label, $basis, $explanation = '' ) {
		return array(
			'type'           => 'confidence',
			'category_label' => $category_label,
			'basis'          => $basis,
			'explanation'    => $explanation,
		);
	}

	/**
	 * New response component: a consistent, no-blame empty/limited-data
	 * state (Polaris content-guideline principle: never imply the merchant
	 * did something wrong) -- what was checked, what's missing, what to do
	 * meanwhile.
	 */
	private function build_limited_data_card( $checked, $missing, $meanwhile ) {
		return array(
			'type'      => 'limited_data',
			'checked'   => $checked,
			'missing'   => $missing,
			'meanwhile' => $meanwhile,
		);
	}

	/**
	 * New response component: a distinct technical-failure card (previously
	 * technical failures only ever showed as plain concerned-tone text) --
	 * states what failed, that store data itself is safe, and never blames
	 * the merchant's setup for a Backend-side failure.
	 */
	private function build_technical_failure_card( $what_failed ) {
		return array(
			'type'        => 'technical_failure',
			'what_failed' => $what_failed,
			'reassurance' => __( 'Your store data is safe. This is a temporary connection issue, not a problem with your setup.', 'copilt-recommendations-for-woocommerce' ),
		);
	}

	/** Standard technical-failure chip set, per the RFC's §6 contract. */
	private function technical_failure_followups() {
		return $this->build_followups(
			__( 'Try that check again', 'copilt-recommendations-for-woocommerce' ),
			__( 'View system status', 'copilt-recommendations-for-woocommerce' ),
			__( 'Ask about another area', 'copilt-recommendations-for-woocommerce' )
		);
	}

	/**
	 * New response component: the capability explorer -- merchant-facing
	 * category labels and example questions (never internal intent IDs),
	 * per writing rule 14 and the "What can you help me with?" requirement.
	 */
	private function build_capability_card() {
		return array(
			'type'       => 'capability',
			'categories' => array(
				array(
					'label'     => __( 'Today & priorities', 'copilt-recommendations-for-woocommerce' ),
					'examples'  => array( __( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ), __( 'What is my biggest opportunity?', 'copilt-recommendations-for-woocommerce' ) ),
				),
				array(
					'label'     => __( 'Blockers & system health', 'copilt-recommendations-for-woocommerce' ),
					'examples'  => array( __( 'Are there any blockers?', 'copilt-recommendations-for-woocommerce' ), __( 'Is Copilt working correctly?', 'copilt-recommendations-for-woocommerce' ) ),
				),
				array(
					'label'     => __( 'Data trust & coverage', 'copilt-recommendations-for-woocommerce' ),
					'examples'  => array( __( 'Is there enough data?', 'copilt-recommendations-for-woocommerce' ), __( 'How fresh is the data?', 'copilt-recommendations-for-woocommerce' ) ),
				),
				array(
					'label'     => __( 'Shoppers & product discovery', 'copilt-recommendations-for-woocommerce' ),
					'examples'  => array( __( 'What have you learned about my shoppers?', 'copilt-recommendations-for-woocommerce' ), __( 'Which products are discovered together?', 'copilt-recommendations-for-woocommerce' ) ),
				),
				array(
					'label'     => __( 'Recommendations', 'copilt-recommendations-for-woocommerce' ),
					'examples'  => array( __( 'What is currently being recommended?', 'copilt-recommendations-for-woocommerce' ), __( 'How broad is recommendation coverage?', 'copilt-recommendations-for-woocommerce' ) ),
				),
				array(
					'label'     => __( 'Catalog & merchandising', 'copilt-recommendations-for-woocommerce' ),
					'examples'  => array( __( 'Is my catalog healthy?', 'copilt-recommendations-for-woocommerce' ), __( 'Are there potential bundle opportunities?', 'copilt-recommendations-for-woocommerce' ) ),
				),
				array(
					'label'     => __( 'Performance & business outcomes', 'copilt-recommendations-for-woocommerce' ),
					'examples'  => array( __( 'What is performing well?', 'copilt-recommendations-for-woocommerce' ), __( 'What business outcome should I monitor next?', 'copilt-recommendations-for-woocommerce' ) ),
				),
				array(
					'label'     => __( 'Guidance & navigation', 'copilt-recommendations-for-woocommerce' ),
					'examples'  => array( __( 'Explain this metric.', 'copilt-recommendations-for-woocommerce' ), __( 'Guide me to the relevant Dashboard area.', 'copilt-recommendations-for-woocommerce' ) ),
				),
			),
		);
	}

	/**
	 * Round 3 (2026-07-30), addressing the owner's mobile "View the
	 * insight" complaint directly: the consumption-pattern answer used to
	 * just point at the Dashboard's Consumption Insight card elsewhere on
	 * the page -- on mobile, clicking that CTA scrolled the page behind
	 * the still-open chat sheet, leaving the merchant unsure anything
	 * happened. This card renders the exact same real data
	 * (AICC_Settings::compute_consumption_insight(), the SAME cached
	 * computation the Dashboard card itself uses -- not a second, separate
	 * probe) directly inside the chat, so there is nothing left to
	 * navigate to for this specific question. A secondary_cta still links
	 * to the persistent Dashboard card for merchants who want that view.
	 */
	/**
	 * Restructured this round (2026-07-31) to fix the confirmed root cause
	 * of the "Why linked" whitespace defect: the OLD schema packed both
	 * product titles into one quoted prose sentence (`summary`) and put the
	 * relation explanation into a `finding_label`/`finding_value` pair
	 * rendered by `.aicc-reco-card__row` (`display:flex; justify-content:
	 * space-between`) -- confirmed via live getComputedStyle() inspection
	 * to leave a large, unexplained gap whenever the label+value didn't
	 * fill the row's width. This is a structural fix, not a CSS patch: two
	 * distinct product-name fields (never concatenated into one sentence),
	 * a plain relation label, and a real, non-fabricated trust tag
	 * (build_consumption_trust_tag()) -- rendered by reco.js as a stacked
	 * block, matching the owner's own suggested restructure format.
	 */
	private function build_insight_card( array $insight ) {
		if ( 'ok' !== $insight['state'] ) {
			return null;
		}
		return array(
			'type'           => 'insight',
			'eyebrow'        => __( 'Products discovered together', 'copilt-recommendations-for-woocommerce' ),
			'intro'          => __( 'Customers are discovering these products together:', 'copilt-recommendations-for-woocommerce' ),
			'anchor_name'    => $insight['anchor_name'],
			'partner_name'   => $insight['partner_name'],
			'relation_label' => __( 'Frequently discovered with', 'copilt-recommendations-for-woocommerce' ),
			'relation_basis' => AICC_Settings::get_consumption_insight_reason_label( $insight['reason_code'] ),
			'trust_tag'      => $this->build_consumption_trust_tag( $insight['reason_code'] ),
			'why_it_matters' => __( 'Shoppers who reach one of these products are also reaching the other - a real pattern in your own catalog and order data, not a guess.', 'copilt-recommendations-for-woocommerce' ),
			'next_action'    => __( "Worth testing: feature both products in the same collection or bundle, then watch whether the pattern holds.", 'copilt-recommendations-for-woocommerce' ),
			'caveat'         => __( 'Prototype: one real, live pairing from your store data. Not a revenue, confidence, or trend figure.', 'copilt-recommendations-for-woocommerce' ),
		);
	}

	/**
	 * The answer for a classified intent. WordPress.org profile: an intent that is entirely about data the hosted service computes is answered locally with
	 * "this needs the service" while the service is not available (nothing is requested); every other intent is built as usual (a mixed one replaces only its
	 * service part, see service_reads_available()).
	 */
	private function respond_to_intent( $intent, array $ctx, $question, $prior_trend_query_id, $prior_product_idea_id, $metric_key, $prior_focus_key ) {
		if ( AICC_Settings::local_features_always_available() && 'remote' === self::intent_service_dependence( $intent ) && ! $this->service_reads_available() ) {
			return $this->response_needs_service();
		}
		return $this->build_response( $intent, $ctx, $question, $prior_trend_query_id, $prior_product_idea_id, $metric_key, $prior_focus_key );
	}

	/**
	 * Which Ask Reco intents need the hosted AICC service?  'local' answers are computed from this site's own state (options, WooCommerce counts, the setup checklist)
	 * and need no plan and no request; 'mixed' answers have a local diagnostic part and one remote metric part; 'remote' answers are built from data the service
	 * returns. Derived from a static call-graph plus a runtime run of every intent with request counting (docs/p46b: tests/reco/run_ask_reco_service_dependence_tests.php
	 * re-derives it from the source and fails if an intent is missing here).
	 */
	const LOCAL_INTENTS = array(
		'trouble_widget', 'recommendations_active', 'trouble_sync', 'trouble_connection', 'trouble_general', 'status_check', 'daily_focus', 'blockers', 'whats_changed',
		'explain_recommendation', 'discovery_mode', 'evidence_sufficiency', 'configuration_help', 'trust_privacy', 'onboarding_first_steps', 'needs_attention_first',
		'data_freshness', 'data_basis', 'shopper_patterns_changing', 'current_recommendations', 'performance_changed', 'capability_explorer', 'dashboard_navigation',
	);
	const MIXED_INTENTS = array( 'why_no_recommendations', 'metric_explanation', 'consumption_pattern', 'related_categories' );
	const REMOTE_INTENTS = array(
		'performance_funnel', 'biggest_opportunity', 'next_best_action', 'what_should_i_do', 'delivery_health', 'data_sufficiency', 'shopper_learnings', 'recommendation_coverage',
		'catalog_health', 'catalog_visibility_issues', 'merchandising_opportunities', 'pairing_bundle_opportunities', 'performing_well', 'underperforming', 'business_outcome_monitoring',
	);

	/** Does the tracking switch count as satisfied for READINESS? Always when it is on; also in the WordPress.org build, where shopper tracking is an optional extra (see AICC_Settings::get_dashboard_context()). */
	private function tracking_ready( array $ctx ) {
		return ! empty( $ctx['tracking_enabled'] ) || AICC_Settings::explicit_shopper_optin_required();
	}

	/** 'local' | 'mixed' | 'remote'. Unknown intents (the "I can't help with that yet" fallback) are local. */
	public static function intent_service_dependence( $intent ) {
		$intent = (string) $intent;
		if ( in_array( $intent, self::REMOTE_INTENTS, true ) || 0 === strpos( $intent, 'market_trend_' ) ) {
			return 'remote';
		}
		if ( in_array( $intent, self::MIXED_INTENTS, true ) ) {
			return 'mixed';
		}
		return 'local';
	}

	/**
	 * May the answer read data the hosted service computes? Only while the store is registered, the plan is active and the acknowledgement is recorded;
	 * otherwise the remote part of an answer says so instead of asking.
	 */
	private function service_reads_available() {
		return AICC_Commercial_Gate::merchant_data_reads_allowed();
	}

	/** The one sentence that replaces a remote part. Names no figure and no account detail. */
	private function service_needed_line() {
		return __( 'This part uses figures the hosted Copilt service computes, so it needs a connected store with an active plan. Nothing was requested.', 'copilt-recommendations-for-woocommerce' );
	}

	/** Finishes a response whose only content is the "needs the hosted service" line (title and type already set by the caller). */
	private function service_part_response( array $r ) {
		$r['message']    = $this->service_needed_line();
		$r['cta']        = array( 'label' => __( 'Open the dashboard', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot' ) );
		$r['reco_state'] = 'neutral';
		$r['severity']   = 'info';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Is Copilt working correctly?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What setup step is missing?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** Answer for a question that is entirely about service data while the service is not available. */
	private function response_needs_service() {
		$r = $this->base_response();
		$r['type']     = 'status';
		$r['title']    = __( 'This needs the Copilt service', 'copilt-recommendations-for-woocommerce' );
		$r['message']  = $this->service_needed_line() . ' ' . __( 'Everything about this site\'s own setup still works: ask for the setup status or technical readiness.', 'copilt-recommendations-for-woocommerce' );
		$r['cta']      = array( 'label' => __( 'Open the dashboard', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot' ) );
		$r['reco_state'] = 'neutral';
		$r['severity']   = 'info';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Is Copilt working correctly?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What setup step is missing?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	private function response_onboarding_redirect( array $ctx ) {
		// The lost-entitlement state is read in BOTH profiles: the private build redirects on it (the block below); the WordPress.org build, which has no plan lock, only
		// says plainly further down that the plan-backed part is paused. The variable must be assigned outside the private block: inside it the directory build would read an
		// undefined variable and add the "plan is not active" sentence to every onboarding answer.
		$aicc_lost_state = AICC_License_Client::entitlement_problem_state();
		// Red-team finding (2026-07-30, docs/ux-refinement-audit-2026-07-29.md
		// §13): this URL previously had no nonce, so handle_admin_actions()'s
		// own check_admin_referer( 'aicc_connect_store', 'aicc_nonce' ) would
		// reject it with a wp_die() "are you sure" screen instead of
		// connecting the store -- fails safe, but a real broken CTA on the
		// most common first-use path. Must match AICC_Settings' own
		// wp_nonce_url() pattern for this exact same action exactly.
		$connect_url = wp_nonce_url(
			admin_url( 'admin.php?page=ai-commerce-copilot&aicc_action=' . AICC_Settings::CONNECT_STORE_ACTION ),
			AICC_Settings::CONNECT_STORE_NONCE_ACTION,
			'aicc_nonce'
		);
		// CP2A-14: reads AICC's own automatic technical verification, not
		// $ctx['widget_storefront_status'] (real shopper-traffic recency,
		// a genuinely different, ongoing-health question this round does
		// not change) -- see AICC_Onboarding::has_technical_verification().
		$widget_verified_for_score = AICC_Onboarding::has_technical_verification();
		$steps = AICC_Onboarding::get_steps( $ctx['is_connected'], $this->tracking_ready( $ctx ), $widget_verified_for_score, $connect_url );
		$next  = null;
		foreach ( $steps as $step ) {
			if ( ! $step['done'] ) {
				$next = $step;
				break;
			}
		}
		$r = $this->base_response();
		$r['type']    = 'onboarding';
		$r['title']   = __( "Let's finish setup first", 'copilt-recommendations-for-woocommerce' );
		$r['message'] = $next
			? sprintf(
				/* translators: 1: next onboarding step label, 2: hint about that step */
				__( 'I need a bit more setup before I can answer that well. Next step: %1$s - %2$s', 'copilt-recommendations-for-woocommerce' ),
				$next['label'],
				$next['hint']
			)
			: __( 'Setup looks complete: try asking again in a moment once more shopper activity comes in.', 'copilt-recommendations-for-woocommerce' );
		if ( '' !== $aicc_lost_state ) {
			// WordPress.org profile: the checklist is local and still answers; say plainly that the plan-backed part is paused.
			$r['message'] .= ' ' . __( 'Your Copilt plan is not active, so the parts that use the hosted service are paused. These local checks still work.', 'copilt-recommendations-for-woocommerce' );
		}
		$r['cta']     = $next && $next['link'] ? array( 'label' => $next['cta'] ?: $next['label'], 'url' => $next['link'] ) : null;
		// Round 3 (2026-07-30): the full real step list (AICC_Onboarding::
		// get_steps() -- the same state machine the Dashboard's "Getting
		// Started" checklist already renders from), not just the next
		// step as a sentence -- a merchant sees the whole path, not one
		// step at a time.
		$r['card'] = array(
			'type'  => 'checklist',
			'steps' => array_map( function ( $step ) {
				return array( 'label' => $step['label'], 'done' => (bool) $step['done'], 'hint' => $step['hint'] );
			}, $steps ),
		);
		// Red-team finding (round 4, 2026-07-30): this comment previously
		// claimed onboarding "uses the plain neutral logomark instead (no
		// illustration)" -- true in round 3 (when 'neutral' had no real
		// asset and fell back to the generic mark), but FALSE since round
		// 4's full-head recrop gave 'neutral' a real illustration
		// (reco-neutral.webp, cropped from the same source as the old
		// reco-thinking.png). Corrected here rather than left stale. The
		// wider full-head crop does show a small sliver of that source
		// image's "Recommended" card prop at the edge of frame -- a real,
		// disclosed, cosmetic limitation (no plain/neutral-only source
		// render exists to crop from instead), not a functional issue: no
		// response text anywhere claims a recommendation exists before
		// setup completes, only this one incidental illustration detail.
		$r['reco_state'] = 'neutral';
		$r['severity']   = 'info';
		$r['suggested_followups'] = $this->build_followups(
			__( 'What should I do first?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Is the Widget configured?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/**
	 * Round 3 (2026-07-30): a real, structured status checklist -- 4 rows,
	 * each a label + a tone ('done'/'pending'/'warning') + a value string,
	 * every value a direct read of a real AICC_Settings::get_reco_context()
	 * field (never fabricated). Reused by response_status_check() and
	 * response_blockers() so the two intents can't drift into showing
	 * different "truth" about the same underlying signals.
	 */
	private function build_status_card( array $ctx ) {
		// Response-Composition Card Semantics round (2026-09-02): each row
		// is now sourced from blocker_status_row() -- the SAME per-key
		// row logic a focused single-issue card (recommended_action /
		// priority_issue) also calls -- so there is exactly one place
		// that computes "what does this row's value/tone look like,"
		// never a second copy. Row CONTENT and order are unchanged from
		// before this refactor (connected, tracking, synced, storefront
		// -- this card's own established display order, independent of
		// compute_blocker_list_structured()'s own priority-check order).
		$rows = array(
			$this->blocker_status_row( 'not_connected', $ctx ),
			$this->blocker_status_row( 'tracking_off', $ctx ),
			$this->blocker_status_row( 'not_synced', $ctx ),
			$this->blocker_status_row( 'storefront_not_confirmed', $ctx ),
		);

		return array(
			'type' => 'status',
			'rows' => $rows,
			// Carry-over hardening (round 4, 2026-07-30), updated in the
			// Production Readiness Closure round (2026-07-30, Workstream
			// D): calculate_store_health_score() on the Dashboard Hero is a
			// separately weighted score (connection/tracking/sync/widget/
			// dashboard-data, capped at 100) and can legitimately read
			// differently from this checklist at the same moment -- they
			// intentionally measure different things (a broader weighted
			// score vs. this exact signal list) and are not meant to be
			// unified (per this program's own instruction not to touch
			// frozen scoring logic). The Hero's own label was renamed from
			// "Store Health" to "Technical Readiness" this round for the
			// same reason this note exists -- both now describe the same
			// concept the same way, so this note and the Hero can never
			// contradict each other on WHAT is being measured, only
			// possibly on its current value.
			'note' => __( 'This checklist and the Dashboard\'s Technical Readiness percentage both describe setup only, not sales activity, but they use different formulas and can show slightly different results.', 'copilt-recommendations-for-woocommerce' ),
		);
	}

	/**
	 * Response-Composition Card Semantics round (2026-09-02): operator
	 * screenshot evidence -- "intent differs, title differs, message
	 * differs, focus_key differs" was correctly rejected as insufficient.
	 * next_best_action, needs_attention_first, and what_should_i_do's
	 * blocker branches all attached the SAME build_status_card() (the
	 * full 4-row generic store-status checklist) -- a merchant genuinely
	 * saw the same visual card three times regardless of how differently
	 * each intent's title/message read. ROOT CAUSE: build_status_card()
	 * was the only blocker-aware card builder that existed; nothing about
	 * the response schema communicated WHICH kind of answer a given
	 * intent was giving, so every blocker branch reached for the one
	 * card that existed. reco.js's renderCard() only ever dispatches on
	 * `card.type`; it never appends a status card automatically -- the
	 * defect was entirely server-side response composition, not a
	 * frontend fallback.
	 *
	 * This card (`recommended_action`) is next_best_action's OWN
	 * dedicated type: one concrete action, one real reason, and
	 * optionally the single real status row that reason is grounded in --
	 * never the other 3 unrelated healthy rows a merchant did not ask
	 * about. $supporting_status is the {label,value,tone} shape
	 * blocker_status_row() already returns, or null when there is no
	 * single relevant status to show (e.g. a merchant-insight-driven
	 * recommendation, which has no such row at all).
	 */
	private function build_recommended_action_card( $action, $why, $supporting_status = null ) {
		return array(
			'type'              => 'recommended_action',
			'action'            => $action,
			'why'               => $why,
			'supporting_status' => $supporting_status,
		);
	}

	/**
	 * needs_attention_first's OWN dedicated card type -- a single
	 * priority-ranked issue, its one relevant real status row, why it
	 * outranks anything else currently known, and the concrete next step
	 * -- never the full unrelated-rows checklist. See
	 * build_recommended_action_card()'s own docblock for the shared root-
	 * cause context this round closes.
	 */
	private function build_priority_issue_card( $issue, $why_first, $next_step, $status_row = null ) {
		return array(
			'type'       => 'priority_issue',
			'issue'      => $issue,
			'status_row' => $status_row,
			'why_first'  => $why_first,
			'next_step'  => $next_step,
		);
	}

	/**
	 * what_should_i_do's OWN dedicated card type -- concrete step(s) to
	 * take, plus (when a real, honest one exists) how the merchant will
	 * know the issue is actually resolved. Deliberately never the full
	 * store-status checklist: the operator's own contract singles this
	 * intent out as the one where a generic diagnostic card is LEAST
	 * appropriate, since the merchant has explicitly asked what to DO,
	 * not what the store's overall status is. $steps is a small list of
	 * genuinely real, non-fabricated actions (usually exactly one -- this
	 * architecture never invents a second step just to fill space, per
	 * the operator's own "concrete step, if genuinely applicable"
	 * instruction). $resolution_check is the real, deterministic
	 * completion criterion from compute_blocker_list_structured()'s own
	 * `resolution_check` field when the issue is a blocker, or null for
	 * an ongoing opportunity (a merchant insight/consumption pairing) that
	 * has no real binary "resolved" state to report.
	 */
	private function build_action_plan_card( array $steps, $resolution_check = null ) {
		return array(
			'type'             => 'action_plan',
			'steps'            => array_values( array_filter( $steps ) ),
			'resolution_check' => $resolution_check,
		);
	}

	private function response_status_check( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'status';
		if ( ! $ctx['is_connected'] ) {
			$r['title'] = __( 'Not yet active', 'copilt-recommendations-for-woocommerce' );
			$r['message'] = __( 'Your store is not connected yet, so Copilt is not active on your storefront.', 'copilt-recommendations-for-woocommerce' );
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
			$r['cta'] = array( 'label' => __( 'Connect your store', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot' ) );
		} elseif ( 'verified_recent' === $ctx['widget_storefront_status'] ) {
			$r['title'] = __( 'Active', 'copilt-recommendations-for-woocommerce' );
			$r['message'] = __( 'Copilt is connected, configured, and a real storefront request was confirmed recently.', 'copilt-recommendations-for-woocommerce' );
			// Personality review: celebrate/confetti is reserved for a real
			// merchant milestone (e.g. a first attributed sale) -- "status is
			// nominal" is routine good news, not a milestone, so it uses the
			// plain neutral logomark ("success (routine)") to keep the
			// celebration state meaningful when it does appear.
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'success';
		} else {
			$r['title'] = __( 'Configured, not yet confirmed live', 'copilt-recommendations-for-woocommerce' );
			$r['message'] = __( 'Everything is configured, but I have not recently confirmed a real request from your storefront. Visiting a product page would confirm it.', 'copilt-recommendations-for-woocommerce' );
			// This is exactly the "needs verification" case in the state
			// system (Reco cannot confirm something itself) -- concerned,
			// not thinking.
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'info';
		}
		// Round 3 (2026-07-30): a real structured checklist (see
		// build_status_card()) replaces the flat evidence-string list --
		// richer presentation of the exact same real fields, not new data.
		$r['card'] = $this->build_status_card( $ctx );
		$r['suggested_followups'] = $this->build_followups(
			__( 'Is the Widget really appearing in my store?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Are there any blockers?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	private function response_daily_focus( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'recommendation';
		$r['title'] = __( "Today's focus", 'copilt-recommendations-for-woocommerce' );
		if ( 'verified_recent' !== $ctx['widget_storefront_status'] ) {
			$r['message'] = __( 'Visit a product page on your live storefront to confirm the Widget actually renders. That is the one thing left to verify.', 'copilt-recommendations-for-woocommerce' );
			$r['cta'] = array( 'label' => __( 'Open Dashboard', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot' ) );
			$r['reco_state'] = 'concerned'; // needs verification, not a ready recommendation
		} else {
			$r['message'] = __( "Everything I can check is healthy right now. The strongest opportunity I can see next is the product-pairing signal in your store data - still early, but worth a look.", 'copilt-recommendations-for-woocommerce' );
			// Pointing at a real existing insight worth a look = "opportunity
			// detected," not a milestone -- reco-thinking.png (a completed
			// insight), not celebrate (reserved for real milestones).
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'success';
		}
		$r['evidence'] = array( sprintf( __( 'Based on connection, sync, tracking, and storefront-verification status as of now.', 'copilt-recommendations-for-woocommerce' ) ) );
		$r['suggested_followups'] = $this->build_followups(
			__( 'Are there any blockers?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Which products are discovered together?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What did you learn about my shoppers?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/**
	 * Screenshot-2 fix (round 2026-07-31): "No blockers found" previously
	 * dead-ended with zero suggested_followups -- confirmed live. Per the
	 * owner's own required structure: state what was checked, what's
	 * healthy, and the best real next thing to look at, using only real
	 * ctx/insight fields, never a fabricated opportunity.
	 */
	private function response_blockers( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'status';
		$blockers = array();
		if ( ! $ctx['is_connected'] ) {
			$blockers[] = __( 'Store is not connected.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( ! $ctx['products_synced'] ) {
			$blockers[] = __( 'Product catalog has not been synced yet.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( ! $this->tracking_ready( $ctx ) ) {
			$blockers[] = __( 'Tracking is turned off.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( 'verified_recent' !== $ctx['widget_storefront_status'] ) {
			$blockers[] = __( 'Storefront rendering has not been recently confirmed.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( empty( $blockers ) ) {
			$r['title']   = __( 'No blockers found', 'copilt-recommendations-for-woocommerce' );
			$r['message'] = __( "You're clear on blockers. Catalog sync and recommendation delivery both look healthy. The strongest opportunity I can see next is the product-pairing signal in your store data - it's still an early signal, so I'd treat it as a small merchandising test rather than a proven trend.", 'copilt-recommendations-for-woocommerce' );
			$r['suggested_followups'] = $this->build_followups(
				__( 'Show me the pairing', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I test first?', 'copilt-recommendations-for-woocommerce' ),
				__( "What's performing well?", 'copilt-recommendations-for-woocommerce' )
			);
			// Routine good status, not a milestone -- celebrate is reserved
			// for something worth confetti (e.g. a first attributed sale).
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'success';
		} else {
			$r['title']   = __( 'One thing at a time', 'copilt-recommendations-for-woocommerce' );
			$r['message'] = $blockers[0];
			// Round 3: the full checklist (not just the remaining blocker
			// strings) so the merchant sees what's already fine alongside
			// what isn't, same real card as response_status_check().
			$r['card'] = $this->build_status_card( $ctx );
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
			$r['suggested_followups'] = $this->build_followups(
				__( 'What should I do first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What is my next best action?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Is Copilt working correctly?', 'copilt-recommendations-for-woocommerce' )
			);
		}
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	private function response_whats_changed( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'status';
		$r['title'] = __( 'Since your last visit', 'copilt-recommendations-for-woocommerce' );
		$r['message'] = __( "I don't yet keep a history of changes between visits. I can only tell you today's current status, not a comparison.", 'copilt-recommendations-for-woocommerce' );
		$r['reco_state'] = 'neutral';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Is Copilt working correctly?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Has performance changed?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	private function response_explain_recommendation( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'explanation';
		$r['title'] = __( 'How recommendations are chosen', 'copilt-recommendations-for-woocommerce' );
		$r['message'] = __( 'Recommendations come from real order and catalog data - things like products frequently bought together, same-category matches, or your own pinned pairings. I cannot explain one specific product pairing from this chat yet. Use Recommendation Preview on the Dashboard to see a live example for any product.', 'copilt-recommendations-for-woocommerce' );
		$r['cta'] = array( 'label' => __( 'Open Recommendation Preview', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot#aicc-operation-preview' ) );
		// Explaining the general mechanism, not presenting one specific
		// ready recommendation -- neutral, reserving reco-thinking.png for
		// when a real, specific insight is actually being surfaced.
		$r['reco_state'] = 'neutral';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Is there enough evidence?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What does discovery mode mean?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Which products are discovered together?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	private function response_discovery_mode( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'explanation';
		$r['title'] = __( 'Discovery mode', 'copilt-recommendations-for-woocommerce' );
		$r['message'] = __( "A recommendation shown in discovery mode reflects your catalog structure (like category) rather than proven purchase history - it's a reasonable early guess, not a confirmed pattern.", 'copilt-recommendations-for-woocommerce' );
		$r['reco_state'] = 'neutral'; // general explanation, not a specific ready insight
		$r['suggested_followups'] = $this->build_followups(
			__( 'How reliable is this insight?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Why is this product being recommended?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	private function response_evidence_sufficiency( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'insufficient_data';
		$r['title'] = __( 'How much evidence exists', 'copilt-recommendations-for-woocommerce' );
		$r['message'] = $ctx['has_observed_activity']
			? __( 'Real shopper activity has been observed, but I do not have a way to state a precise sample size from this chat yet. Treat current insights as directional, not conclusive.', 'copilt-recommendations-for-woocommerce' )
			: __( 'No real shopper activity has been observed yet, so any pattern shown right now should be treated as a starting hypothesis, not a proven one.', 'copilt-recommendations-for-woocommerce' );
		// Red-team finding (2026-07-30): this response's whole purpose is
		// "how much evidence exists," yet it left `evidence` empty --
		// exactly the transparency gap it's meant to explain. Populate it
		// with the real, checkable signals the answer is actually based on.
		$r['evidence'] = array(
			sprintf( /* translators: %s: yes or not yet */ __( 'Products synced: %s', 'copilt-recommendations-for-woocommerce' ), $ctx['products_synced'] ? __( 'yes', 'copilt-recommendations-for-woocommerce' ) : __( 'not yet', 'copilt-recommendations-for-woocommerce' ) ),
			sprintf( /* translators: %s: yes or not yet */ __( 'Shopper activity observed: %s', 'copilt-recommendations-for-woocommerce' ), $ctx['has_observed_activity'] ? __( 'yes', 'copilt-recommendations-for-woocommerce' ) : __( 'not yet', 'copilt-recommendations-for-woocommerce' ) ),
		);
		$r['card'] = $this->build_confidence_card(
			$ctx['has_observed_activity'] ? __( 'Directional', 'copilt-recommendations-for-woocommerce' ) : __( 'Limited data', 'copilt-recommendations-for-woocommerce' ),
			$ctx['has_observed_activity'] ? __( 'Real shopper activity observed', 'copilt-recommendations-for-woocommerce' ) : __( 'No shopper activity observed yet', 'copilt-recommendations-for-woocommerce' ),
			__( 'This describes how much weight to put on current findings, not a numeric confidence score.', 'copilt-recommendations-for-woocommerce' )
		);
		// "Insufficient evidence" is explicitly a reco-concerned.png case in
		// the state system when there's genuinely not enough to go on;
		// neutral is correct once real activity exists (a plain caveat, not
		// a gap being flagged).
		$r['reco_state'] = $ctx['has_observed_activity'] ? 'neutral' : 'concerned';
		$r['suggested_followups'] = $this->build_followups(
			__( 'How fresh is the data?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I do about this?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What is my next best action?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	private function response_consumption_pattern( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'recommendation';
		$r['title'] = __( 'What I found in your store data', 'copilt-recommendations-for-woocommerce' );

		// Reuses the EXACT same cached computation the Dashboard's own
		// Consumption Insight card uses (AICC_Settings::
		// compute_consumption_insight(), a 1-hour transient) -- asking
		// Reco about this costs nothing extra beyond what the Dashboard
		// already computes, and can never disagree with what the
		// Dashboard itself shows, since it's the same result.
		if ( ! $this->service_reads_available() ) {
			// WordPress.org profile: the pairing insight is computed by the hosted service; said plainly and not requested.
			return $this->service_part_response( $r );
		}
		$insight = AICC_Settings::compute_consumption_insight();
		$card    = $this->build_insight_card( $insight );

		if ( $card ) {
			// Personality/writing-rule pass (2026-07-31): "Here's what I
			// found" was the SAME fixed opening every single time this
			// intent fires -- writing rule 9 (vary but control openings).
			// The insight card itself now carries the real content, so this
			// line leads with the finding instead of announcing the act of
			// finding it.
			$r['message'] = __( "Straight to it:", 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $card;
			// A secondary, lower-emphasis link to the persistent Dashboard
			// card for merchants who want that view -- not required to
			// see the insight itself anymore (the mobile "chat stays open
			// and hides the destination" bug this round fixes).
			$r['secondary_cta'] = array( 'label' => __( 'Review this pairing on Dashboard', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot#aicc-analytics' ) );
			$r['reco_state'] = 'neutral';
			$r['suggested_followups'] = $this->build_followups(
				__( 'Is there enough data to trust this insight?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I test first?', 'copilt-recommendations-for-woocommerce' ),
				__( "What's performing well?", 'copilt-recommendations-for-woocommerce' )
			);
		} elseif ( 'not_connected' === $insight['state'] ) {
			$r['message'] = __( 'Connect your store first - once real order and catalog data exists, consumption patterns will show up here.', 'copilt-recommendations-for-woocommerce' );
			$r['cta'] = array( 'label' => __( 'Open Dashboard', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot' ) );
			$r['reco_state'] = 'concerned';
			$r['suggested_followups'] = $this->build_followups(
				__( 'What should I do first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What is the first step to get started?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' )
			);
		} else {
			$r['card'] = $this->build_limited_data_card(
				__( 'Your synced catalog and order history for a real product pairing.', 'copilt-recommendations-for-woocommerce' ),
				__( 'At least one product with a real recommendation pairing from catalog or order data.', 'copilt-recommendations-for-woocommerce' ),
				__( 'Keep collecting real storefront activity. This fills in on its own as shoppers browse and buy.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['message'] = __( 'Not enough data yet for a product-pairing insight.', 'copilt-recommendations-for-woocommerce' );
			$r['reco_state'] = 'concerned';
			$r['suggested_followups'] = $this->build_followups(
				__( 'Is there enough data?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What is my next best action?', 'copilt-recommendations-for-woocommerce' )
			);
		}

		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	private function response_configuration_help( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'navigation';
		$r['title'] = __( 'Widget settings', 'copilt-recommendations-for-woocommerce' );
		$r['message'] = __( 'Widget layout, language, branding, and display mode are all in the Widget Appearance and Recommendation Display sections of the Dashboard.', 'copilt-recommendations-for-woocommerce' );
		$r['cta'] = array( 'label' => __( 'Open Widget Appearance', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot' ) );
		$r['reco_state'] = 'neutral';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Is the Widget configured?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Guide me to the relevant Dashboard area.', 'copilt-recommendations-for-woocommerce' ),
			__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	private function response_trust_privacy( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'explanation';
		$r['title'] = __( 'Data, privacy, and limits', 'copilt-recommendations-for-woocommerce' );
		// Round 4 (2026-07-30): this intent's keyword list now also catches
		// "Can Reco guarantee an increase in revenue?" -- the prior message
		// was purely a privacy statement and never actually answered a
		// guarantee question. Extended (not replaced) with an explicit,
		// honest no-guarantee sentence, matching this round's own rule that
		// Reco must never fabricate confidence, causality, or revenue
		// impact.
		$r['message'] = __( 'I answer by fixed rules inside your WordPress admin: what you ask me is not sent to Copilt or to any AI provider, nothing you ask changes your store, your Widget or your account, and I cannot guarantee a revenue increase or any specific outcome. I only show what the real data indicates.', 'copilt-recommendations-for-woocommerce' );
		// P47: the answer states what is sent, what is optional and whose permission it needs, and points to the section that exists in BOTH editions (the settings page, "Data & privacy").
		$r['message'] .= ' ' . __( 'Nothing is sent to Copilt until this store is connected and, where the plugin asks for it, you have confirmed what it receives. After that, the plugin sends your product catalog and your orders (order number, product lines, totals, currency, status and dates; no customer name, email address, WordPress user ID or billing country) to the Copilt service, and asks it for recommendations with the viewed product and the cart contents. Shopper statistics (cookies, visitor and session IDs, shopper events) are off until you turn them on, and then only work for shoppers who allow statistics in a consent tool; with both permissions the visitor and session IDs are also saved on that shopper\'s orders and sent with them, and they are pseudonymous, not anonymous. The Data & privacy section of the plugin settings lists everything, including what stays on your site; the service\'s Privacy Policy is at https://www.copilt.org/privacy/ .', 'copilt-recommendations-for-woocommerce' );
		$r['cta']     = array( 'label' => __( 'Open Data & privacy', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot' ) . '#aicc-data-privacy' );
		$r['reco_state'] = 'neutral';
		$r['suggested_followups'] = $this->build_followups(
			__( 'What data is this based on?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	// -------------------------------------------------------------------------
	// Conversation-experience round (2026-07-31): 23 new intent families,
	// grounded ONLY in AICC_Settings::get_reco_context() fields already used
	// elsewhere in this file, plus the two new cached snapshot readers
	// (get_catalog_quality_snapshot()/get_merchant_insights_snapshot(),
	// wrapping already-live Backend endpoints the Dashboard itself already
	// calls -- no new Backend contract). Every honest "not tracked"/
	// "unavailable" branch below reflects a genuine absence of a real field
	// in this codebase, never a placeholder for a metric that could have
	// been added trivially.
	// -------------------------------------------------------------------------

	/** Real signals only -- shared by response_blockers() and response_needs_attention_first(). */
	private function compute_blocker_list( array $ctx ) {
		return array_column( $this->compute_blocker_list_structured( $ctx ), 'diagnostic' );
	}

	/**
	 * Ask Reco Sticky-Intent closure round (second pass, operator manual
	 * re-test): the fix this round originally shipped only changed
	 * response_what_should_i_do()'s TITLE -- classify_intent() correctly
	 * resolved a distinct intent, but next_best_action/what_should_i_do/
	 * needs_attention_first all still set `message` to the SAME bare
	 * $blockers[0] diagnostic string and `card` to the SAME
	 * build_status_card($ctx) -- a merchant sees the same substantive
	 * card three times with only the heading changing, which the operator
	 * correctly judged as the real, unfixed bug: "FACTS may repeat.
	 * ANSWERS must not collapse into the same generic card."
	 *
	 * This is the single, shared, structured extraction every blocker-
	 * aware response composes its OWN distinct answer from: the same real
	 * `diagnostic` fact each intent may still honestly reference, PLUS a
	 * genuinely concrete `action` sentence (what to actually do about it)
	 * that response_next_best_action()/response_what_should_i_do()/
	 * response_needs_attention_first() each frame differently (brief
	 * recommendation / step-by-step "to address this" / priority-ranked
	 * "why this first"), instead of three copies of the same bare
	 * diagnostic. `anchor`, when present, is a real, existing settings-
	 * page section id (verified against class-aicc-settings.php) suitable
	 * for a same-page secondary_cta link -- never a fabricated one.
	 * `key` is a stable, untranslated identifier (never compared against
	 * translated text) so a caller can recognize a specific blocker
	 * across locales, e.g. for a future contextual "which issue was this"
	 * follow-up.
	 *
	 * compute_blocker_list() above remains its own exact pre-existing
	 * contract (a plain list of diagnostic strings, same order, same
	 * content) -- response_blockers() and any other existing caller is
	 * unaffected by this refactor.
	 */
	private function compute_blocker_list_structured( array $ctx ) {
		$blockers = array();
		if ( ! $ctx['is_connected'] ) {
			$blockers[] = array(
				'key'              => 'not_connected',
				'diagnostic'       => __( 'Store is not connected.', 'copilt-recommendations-for-woocommerce' ),
				'action'           => __( 'Reconnect your store using the "Connect Store" button in these settings.', 'copilt-recommendations-for-woocommerce' ),
				'anchor'           => null,
				// Response-Composition Card Semantics round (2026-09-02):
				// a real, honest, deterministic completion criterion tied
				// directly to each blocker's own definition above -- never
				// a fabricated timeline or promise. See build_action_plan_card()'s
				// own docblock for where this is used.
				'resolution_check' => __( 'You will know this is resolved once your store shows as connected.', 'copilt-recommendations-for-woocommerce' ),
			);
		}
		if ( ! $ctx['products_synced'] ) {
			$blockers[] = array(
				'key'              => 'not_synced',
				'diagnostic'       => __( 'Product catalog has not been synced yet.', 'copilt-recommendations-for-woocommerce' ),
				'action'           => __( 'Sync your product catalog using the "Sync Products" button.', 'copilt-recommendations-for-woocommerce' ),
				'anchor'           => 'aicc-operation-catalog',
				'resolution_check' => __( 'You will know this is resolved once your product sync completes.', 'copilt-recommendations-for-woocommerce' ),
			);
		}
		if ( ! $this->tracking_ready( $ctx ) ) {
			$blockers[] = array(
				'key'              => 'tracking_off',
				'diagnostic'       => __( 'Tracking is turned off.', 'copilt-recommendations-for-woocommerce' ),
				'action'           => __( 'Turn on tracking in the Tracking & Behavior settings so Reco can start collecting real shopper activity.', 'copilt-recommendations-for-woocommerce' ),
				'anchor'           => 'aicc-tracking-card',
				'resolution_check' => __( 'You will know this is resolved once tracking shows as on in the Tracking & Behavior settings.', 'copilt-recommendations-for-woocommerce' ),
			);
		}
		if ( 'verified_recent' !== $ctx['widget_storefront_status'] ) {
			$blockers[] = array(
				'key'              => 'storefront_not_confirmed',
				'diagnostic'       => __( 'Storefront rendering has not been recently confirmed.', 'copilt-recommendations-for-woocommerce' ),
				'action'           => __( 'Preview your recommendations in the storefront to confirm they display correctly.', 'copilt-recommendations-for-woocommerce' ),
				'anchor'           => 'aicc-operation-preview-section',
				'resolution_check' => __( 'You will know this is resolved once the storefront preview confirms your recommendations display correctly.', 'copilt-recommendations-for-woocommerce' ),
			);
		}
		return $blockers;
	}

	/**
	 * Response-Composition Card Semantics round (2026-09-02): the ONE
	 * relevant real status row for a given blocker key -- the same real
	 * per-row label/value/tone logic build_status_card() already computes
	 * for its own 4-row checklist, extracted here so a focused, single-
	 * issue card (recommended_action / priority_issue) can show ONLY the
	 * one real status genuinely relevant to that issue, never the other 3
	 * healthy rows a merchant did not ask about. build_status_card() below
	 * now calls this same method for each of its own 4 rows, so there is
	 * exactly one place that ever computes "what does this row's value/
	 * tone look like" -- never a second, parallel copy of that logic.
	 */
	private function blocker_status_row( $blocker_key, array $ctx ) {
		switch ( $blocker_key ) {
			case 'not_connected':
				return array(
					'label' => __( 'Store connected', 'copilt-recommendations-for-woocommerce' ),
					'value' => $ctx['is_connected'] ? __( 'Connected', 'copilt-recommendations-for-woocommerce' ) : __( 'Not connected', 'copilt-recommendations-for-woocommerce' ),
					'tone'  => $ctx['is_connected'] ? 'done' : 'warning',
				);
			case 'not_synced':
				return array(
					'label' => __( 'Products synced', 'copilt-recommendations-for-woocommerce' ),
					'value' => $ctx['products_synced']
						? sprintf( /* translators: %d: product count */ __( 'Yes (%d)', 'copilt-recommendations-for-woocommerce' ), (int) $ctx['product_count'] )
						: __( 'Not yet', 'copilt-recommendations-for-woocommerce' ),
					'tone'  => $ctx['products_synced'] ? 'done' : 'pending',
				);
			case 'tracking_off':
				return array(
					'label' => __( 'Tracking', 'copilt-recommendations-for-woocommerce' ),
					'value' => $ctx['tracking_enabled'] ? __( 'On', 'copilt-recommendations-for-woocommerce' ) : __( 'Off', 'copilt-recommendations-for-woocommerce' ),
					'tone'  => $ctx['tracking_enabled'] ? 'done' : 'warning',
				);
			case 'storefront_not_confirmed':
				if ( 'verified_recent' === $ctx['widget_storefront_status'] ) {
					$value = sprintf( /* translators: %s: human-readable time since last verification */ __( 'Confirmed %s ago', 'copilt-recommendations-for-woocommerce' ), human_time_diff( $ctx['widget_verified_at'], time() ) );
					$tone  = 'done';
				} elseif ( 'verified_stale' === $ctx['widget_storefront_status'] ) {
					$value = sprintf( /* translators: %s: a time span such as "5 minutes" */ __( 'Stale - last confirmed %s ago', 'copilt-recommendations-for-woocommerce' ), human_time_diff( $ctx['widget_verified_at'], time() ) );
					$tone  = 'pending';
				} else {
					$value = __( 'Not yet confirmed', 'copilt-recommendations-for-woocommerce' );
					$tone  = 'pending';
				}
				return array( 'label' => __( 'Storefront rendering', 'copilt-recommendations-for-woocommerce' ), 'value' => $value, 'tone' => $tone );
			default:
				return null;
		}
	}

	/**
	 * Minimal Contextual Follow-Up Contract round (2026-09-02): the ENTIRE
	 * server-side context mechanism this round introduces. Operator
	 * finding: a referential follow-up such as "What should I do about
	 * THAT?"/"How do I fix that?" must resolve to the SAME real issue the
	 * merchant's immediately-preceding Reco answer actually named --
	 * recomputing the store's current top-priority item fresh is NOT
	 * contextual resolution, since the top-ranked real issue can
	 * genuinely change between two turns of the same short conversation
	 * (another admin toggling a setting in a different tab, a background
	 * sync tick, a cached snapshot's TTL expiring).
	 *
	 * $prior_focus_key is the single, small, internal, never-merchant-
	 * visible identifier the client round-trips from the immediately
	 * relevant prior Reco answer's own `focus_key` field (reco.js's
	 * priorFocusKey() -- the exact same one-shot, never-persisted pattern
	 * already established by prior_trend_query_id/prior_product_idea_id).
	 * Already sanitize_key()'d in ajax_ask_response() before it ever
	 * reaches here, so only lowercase alphanumeric/underscore/dash
	 * characters are possible at all.
	 *
	 * The real validation/allowlisting this method performs is not a
	 * separate enum check against the incoming string -- it is that the
	 * key is used ONLY as an `===` lookup against data this SAME request
	 * has already freshly, independently computed for this SAME store
	 * (compute_blocker_list_structured() / merchant_insights_state() /
	 * compute_consumption_insight()), never as an index, a cache key, or
	 * a filter into any other store's data. A forged, stale, or
	 * unrecognized key simply matches nothing and this returns null --
	 * indistinguishable from "no prior focus at all," which is exactly
	 * the required "stale/unknown focus safely falls back" behavior. This
	 * is the same safety principle already established for metric_key
	 * against metric_registry().
	 *
	 * Returns the specific real entry the key resolved to (tagged with
	 * which family it came from), or null if $prior_focus_key is empty or
	 * names nothing currently real. Only ever consulted by
	 * response_what_should_i_do() -- every other intent (next_best_action,
	 * needs_attention_first, metric_explanation, capability_explorer, ...)
	 * never calls this at all, which IS how this file satisfies "explicit
	 * new intents must override prior focus" without a second, parallel
	 * "ignore focus" code path: an intent that never looks at
	 * $prior_focus_key cannot be steered by it, by construction.
	 *
	 * Reuses compute_blocker_list_structured()'s own 4 real keys for the
	 * blocker family, per the operator's own instruction to reuse existing
	 * blocker/issue keys rather than inventing a parallel taxonomy. The
	 * merchant-insight family is intentionally coarser --
	 * `insight_<type>` (AICC_Settings::insight_type_meta()'s own 4 real
	 * type keys, e.g. 'insight_hot_product') identifies an insight TYPE,
	 * not a specific product instance, since no stable per-instance key
	 * exists today; if two distinct real insights of the same type are
	 * simultaneously active this resolves to whichever one
	 * merchant_insights_state() currently lists first for that type -- a
	 * disclosed, honest limitation, not a fabricated per-product
	 * guarantee. The consumption-insight family has exactly one real
	 * candidate at a time (AICC_Settings::compute_consumption_insight()
	 * is not a list), so its key ('consumption_insight') needs no further
	 * disambiguation.
	 */
	private function resolve_focused_issue( array $ctx, $prior_focus_key ) {
		if ( '' === $prior_focus_key ) {
			return null;
		}

		foreach ( $this->compute_blocker_list_structured( $ctx ) as $blocker ) {
			if ( $blocker['key'] === $prior_focus_key ) {
				return array( 'family' => 'blocker', 'data' => $blocker );
			}
		}

		if ( 0 === strpos( $prior_focus_key, 'insight_' ) ) {
			$wanted_type = substr( $prior_focus_key, strlen( 'insight_' ) );
			$mi          = $this->merchant_insights_state( $ctx );
			if ( 'ok' === $mi['state'] ) {
				$insight = $this->find_insight_by_types( $mi['insights'], array( $wanted_type ) );
				if ( null !== $insight ) {
					return array( 'family' => 'insight', 'data' => $insight );
				}
			}
			return null;
		}

		if ( 'consumption_insight' === $prior_focus_key ) {
			$insight = AICC_Settings::compute_consumption_insight();
			$card    = $this->build_insight_card( $insight );
			if ( $card ) {
				return array( 'family' => 'consumption', 'data' => $card );
			}
			return null;
		}

		return null;
	}

	/**
	 * Gates on $ctx['is_connected'] first (cheap, local) before ever calling
	 * the cached catalog-quality snapshot -- distinguishes "not connected"
	 * from a genuine technical failure, since the snapshot reader itself
	 * returns null for both cases.
	 */
	private function catalog_quality_state( array $ctx ) {
		if ( ! $ctx['is_connected'] ) {
			return array( 'state' => 'not_connected' );
		}
		$data = AICC_Settings::get_catalog_quality_snapshot();
		if ( null === $data ) {
			return array( 'state' => 'technical_failure' );
		}
		if ( empty( $data['sufficient_data'] ) ) {
			return array( 'state' => 'scanning' );
		}
		return array(
			'state'                => 'ok',
			'total_products'       => (int) ( $data['total_products'] ?? 0 ),
			'products_with_issues' => (int) ( $data['products_with_issues'] ?? 0 ),
			'maturity_score'       => array_key_exists( 'maturity_score', $data ) ? $data['maturity_score'] : null,
		);
	}

	private function maturity_band_label( $score ) {
		if ( null === $score ) {
			return __( 'Unknown', 'copilt-recommendations-for-woocommerce' );
		}
		if ( (float) $score >= 0.8 ) {
			return __( 'Good', 'copilt-recommendations-for-woocommerce' );
		}
		if ( (float) $score >= 0.5 ) {
			return __( 'Fair', 'copilt-recommendations-for-woocommerce' );
		}
		return __( 'Needs attention', 'copilt-recommendations-for-woocommerce' );
	}

	/** Same is_connected-first gating as catalog_quality_state() above. */
	private function merchant_insights_state( array $ctx ) {
		if ( ! $ctx['is_connected'] ) {
			return array( 'state' => 'not_connected' );
		}
		$data = AICC_Settings::get_merchant_insights_snapshot();
		if ( null === $data ) {
			return array( 'state' => 'technical_failure' );
		}
		if ( empty( $data['sufficient_data'] ) ) {
			return array(
				'state'                  => 'insufficient_data',
				'purchase_count'         => (int) ( $data['purchase_count'] ?? 0 ),
				'min_purchases_required' => (int) ( $data['min_purchases_required'] ?? 10 ),
			);
		}
		$insights = is_array( $data['insights'] ?? null ) ? $data['insights'] : array();
		return array( 'state' => 'ok', 'insights' => $insights );
	}

	private function find_insight_by_types( array $insights, array $types ) {
		foreach ( $insights as $insight ) {
			if ( in_array( ( $insight['type'] ?? '' ), $types, true ) ) {
				return $insight;
			}
		}
		return null;
	}

	/** A.2 -- "What is my biggest opportunity?" */
	private function response_biggest_opportunity( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'recommendation';
		$r['title'] = __( 'Your biggest opportunity', 'copilt-recommendations-for-woocommerce' );

		$mi = $this->merchant_insights_state( $ctx );
		if ( 'technical_failure' === $mi['state'] ) {
			$r['message'] = __( "I couldn't reach the insights service just now to check for opportunities.", 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_technical_failure_card( __( 'Merchant insights', 'copilt-recommendations-for-woocommerce' ) );
			$r['reco_state'] = 'concerned';
			$r['suggested_followups'] = $this->technical_failure_followups();
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}
		if ( 'ok' === $mi['state'] && ! empty( $mi['insights'] ) ) {
			$top  = $mi['insights'][0];
			// Ask Reco Bilingual Conversation Quality Closure addendum: $top's
			// own 'description'/'recommended_action' fields are the Backend's
			// raw, hardcoded-English InsightItem text (insights.py has no
			// locale concept at all) -- echoing them directly, as this code
			// did before, means an active Hebrew UI locale never localized
			// this specific insight's content regardless of chip vs. typed
			// input. Routed through the SAME semantic-code-keyed localization
			// the Dashboard's own Merchant Insights card already uses
			// (AICC_Settings::insight_type_meta(), Stage 1B-R2I), not a
			// second, separately-maintained translation.
			$localized = AICC_Settings::localize_insight_text( $top );
			$r['message'] = __( "Here's the strongest opportunity I can see:", 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_recommendation_card(
				(string) ( $top['subject'] ?? $localized['description'] ?? '' ),
				(string) $localized['description'],
				(string) $localized['action'],
				__( 'Early signal · From your real store data', 'copilt-recommendations-for-woocommerce' )
			);
			$r['secondary_cta'] = array( 'label' => __( 'Review this on Dashboard', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot#aicc-analytics' ) );
			$r['reco_state'] = 'neutral';
			$r['suggested_followups'] = $this->build_followups(
				__( 'How reliable is this insight?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I test first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		// Fall back to the same consumption-insight pairing shown elsewhere
		// -- one honest source of "opportunity," never a second, invented one.
		$insight = AICC_Settings::compute_consumption_insight();
		$card    = $this->build_insight_card( $insight );
		if ( $card ) {
			$r['message'] = __( 'The strongest opportunity I can see right now is a product-pairing signal:', 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $card;
			$r['reco_state'] = 'neutral';
			$r['suggested_followups'] = $this->build_followups(
				__( 'Is there enough data to trust this insight?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I test first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}
		$r['card'] = $this->build_limited_data_card(
			__( 'Merchant insights and product-pairing signals.', 'copilt-recommendations-for-woocommerce' ),
			__( 'More real shopper and order activity before one specific opportunity stands out.', 'copilt-recommendations-for-woocommerce' ),
			__( 'Keep collecting real storefront activity. Check back as more orders come in.', 'copilt-recommendations-for-woocommerce' )
		);
		$r['message'] = __( "Nothing stands out as a clear opportunity yet. There isn't enough activity to compare against.", 'copilt-recommendations-for-woocommerce' );
		$r['reco_state'] = 'concerned';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Is there enough data?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** A.3 -- "What needs attention first?" */
	private function response_needs_attention_first( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'status';
		$r['title'] = __( 'What needs attention first', 'copilt-recommendations-for-woocommerce' );
		$blockers_structured = $this->compute_blocker_list_structured( $ctx );
		$blocker             = $blockers_structured[0] ?? null;

		if ( null !== $blocker ) {
			// Ask Reco Sticky-Intent closure round (second pass): a
			// priority-ranking framing -- WHAT the top item is, WHY it
			// ranks first, and WHAT to do about it -- genuinely distinct
			// from next_best_action's brief "here's the action" framing
			// and what_should_i_do's step-by-step "to address this"
			// framing, even though all three may honestly point at the
			// same real fact. See compute_blocker_list_structured()'s own
			// docblock. Priority order matches AICC_Onboarding's own
			// canonical connect -> sync -> tracking -> preview setup
			// sequence (the same real, pre-existing ordering the
			// Dashboard checklist already uses), not an arbitrary check
			// order.
			//
			// Independent review finding (same round): the original
			// wording here unconditionally claimed "it's the ONE open
			// item affecting your setup" -- a real, disprovable overclaim
			// whenever more than one blocker is genuinely active at once
			// (compute_blocker_list_structured()'s four checks are
			// independent `if`s, not `elseif`, so a freshly-installed
			// store can legitimately have several simultaneously). This
			// codebase's own "no fabricated finding" contract does not
			// tolerate a false singularity claim any more than a false
			// number. Now honestly discloses the real remaining count
			// instead of asserting exclusivity it never actually checked.
			$remaining_count = count( $blockers_structured ) - 1;
			if ( $remaining_count > 0 ) {
				$r['message'] = sprintf(
					/* translators: 1: the real diagnostic fact this is ranked first because of. 2: the concrete action to take. 3: how many OTHER real open items also exist. */
					_n(
						'%1$s This is the top priority right now - %2$s %3$d more item also needs attention after that.',
						'%1$s This is the top priority right now - %2$s %3$d more items also need attention after that.',
						$remaining_count,
						'copilt-recommendations-for-woocommerce'
					),
					$blocker['diagnostic'],
					$blocker['action'],
					$remaining_count
				);
				// Response-Composition Card Semantics round (2026-09-02): a
				// short, standalone "why this ranks first" clause for the
				// new priority_issue card's own labeled section -- reuses
				// the exact same $remaining_count this method already
				// computed for $r['message'] (never a second, independent
				// count), just phrased as its own sentence rather than
				// fused into one long sprintf.
				$why_first = sprintf(
					/* translators: %d: how many OTHER real open items also exist. */
					_n(
						'%d more item also needs attention after this one.',
						'%d more items also need attention after this one.',
						$remaining_count,
						'copilt-recommendations-for-woocommerce'
					),
					$remaining_count
				);
			} else {
				$r['message'] = sprintf(
					/* translators: 1: the real diagnostic fact this is ranked first because of. 2: the concrete action to take. */
					__( '%1$s This is the top priority right now because it\'s the one open item affecting your setup - %2$s', 'copilt-recommendations-for-woocommerce' ),
					$blocker['diagnostic'],
					lcfirst( $blocker['action'] )
				);
				$why_first = __( 'It is the only open item currently affecting your setup.', 'copilt-recommendations-for-woocommerce' );
			}
			// Was build_status_card($ctx) -- see build_recommended_action_card()'s
			// own docblock for the shared root cause. This intent's own
			// card states the ONE priority issue, its ONE relevant real
			// status row, why it ranks first, and the concrete next step.
			$r['card']    = $this->build_priority_issue_card(
				$blocker['diagnostic'],
				$why_first,
				$blocker['action'],
				$this->blocker_status_row( $blocker['key'], $ctx )
			);
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
			// Minimal Contextual Follow-Up Contract round (2026-09-02): this
			// intent is an "explicit new intent" (always recomputes fresh
			// top-priority, never consults $prior_focus_key -- see
			// resolve_focused_issue()'s own docblock), but still EMITS its
			// own focus_key so a subsequent referential follow-up ("What
			// should I do about that?") correctly anchors to THIS real
			// issue, not whatever was focused before this turn.
			$r['focus_key'] = $blocker['key'];
			if ( $blocker['anchor'] ) {
				$r['secondary_cta'] = array(
					'label' => __( 'Go to this setting', 'copilt-recommendations-for-woocommerce' ),
					'url'   => admin_url( 'admin.php?page=' . AICC_Settings::MENU_SLUG . '#' . $blocker['anchor'] ),
				);
			}
			$r['suggested_followups'] = $this->build_followups(
				__( 'What should I do about this?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What is my next best action?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Are there any blockers?', 'copilt-recommendations-for-woocommerce' )
			);
		} else {
			$r['message'] = __( 'Nothing urgently needs attention. The most useful thing to look at next is the product-pairing signal in your store data.', 'copilt-recommendations-for-woocommerce' );
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'success';
			$r['suggested_followups'] = $this->build_followups(
				__( 'What is my biggest opportunity?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I test first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' )
			);
		}
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** A.4 -- "What is my next best action?" — single concrete step, priority-ordered. */
	private function response_next_best_action( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'recommendation';
		$r['title'] = __( 'Your next best action', 'copilt-recommendations-for-woocommerce' );

		// Ask Reco Sticky-Intent closure round (second pass): the message
		// here used to be the bare $blockers[0] diagnostic ("Storefront
		// rendering has not been recently confirmed.") -- a true fact, but
		// not actually an "action" at all, and byte-identical to what
		// response_what_should_i_do()/response_needs_attention_first()
		// showed too. "Your next best action" must genuinely state a
		// concrete action -- see compute_blocker_list_structured()'s own
		// docblock for the shared diagnostic+action extraction this and
		// the other two blocker-aware responses now each frame distinctly.
		//
		// Independent review finding (same round): the message was pure
		// action text with no "why" at all -- this file's own required
		// contract for this intent is "explain briefly why it is
		// recommended," and every OTHER branch below (merchant insight /
		// consumption insight) already carries a "why" via its own card's
		// detail/why_it_matters field; only this blocker branch had none.
		// The real "why" a blocker-driven action is recommended IS the
		// diagnostic itself -- stated explicitly here, not left implicit
		// in the status card table below.
		$blocker = $this->compute_blocker_list_structured( $ctx )[0] ?? null;
		if ( null !== $blocker ) {
			$r['message'] = sprintf(
				/* translators: 1: the concrete action to take. 2: the real diagnostic fact this is recommended because of. */
				__( '%1$s This is recommended because: %2$s', 'copilt-recommendations-for-woocommerce' ),
				$blocker['action'],
				lcfirst( $blocker['diagnostic'] )
			);
			// Response-Composition Card Semantics round (2026-09-02): was
			// build_status_card($ctx) -- the full, unrelated 4-row store
			// checklist -- see build_recommended_action_card()'s own
			// docblock for why that was the root cause of the operator's
			// "same card three times" screenshot. This intent's own card
			// now states ONE action, ONE real why, and the single status
			// row that why is grounded in.
			$r['card']    = $this->build_recommended_action_card(
				$blocker['action'],
				lcfirst( $blocker['diagnostic'] ),
				$this->blocker_status_row( $blocker['key'], $ctx )
			);
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
			// Minimal Contextual Follow-Up Contract round (2026-09-02): see
			// the matching comment in response_needs_attention_first() --
			// this intent never consults $prior_focus_key (an "explicit new
			// intent" per resolve_focused_issue()'s docblock), but still
			// emits its own for a subsequent referential follow-up to anchor
			// to THIS real issue.
			$r['focus_key'] = $blocker['key'];
			if ( $blocker['anchor'] ) {
				$r['secondary_cta'] = array(
					'label' => __( 'Go to this setting', 'copilt-recommendations-for-woocommerce' ),
					'url'   => admin_url( 'admin.php?page=' . AICC_Settings::MENU_SLUG . '#' . $blocker['anchor'] ),
				);
			}
			$r['suggested_followups'] = $this->build_followups(
				__( 'What should I do about this?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What needs attention first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Are there any blockers?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		$mi = $this->merchant_insights_state( $ctx );
		if ( 'ok' === $mi['state'] && ! empty( $mi['insights'] ) ) {
			$top       = $mi['insights'][0];
			// Same fix as response_biggest_opportunity() above -- see that
			// method's own comment for the full reasoning. This is the exact
			// site reproduced live during the Ask Reco addendum's root-cause
			// trace: a natural, manually-typed Hebrew paraphrase ("יש לי
			// מוצר שממש מוכר טוב, מה כדאי לי לעשות איתו?") reached this
			// branch and returned the Backend's raw English
			// recommended_action as the top-level message text, not just
			// inside the card.
			$localized = AICC_Settings::localize_insight_text( $top );
			$r['message'] = (string) $localized['action'];
			$r['card']    = $this->build_recommendation_card(
				(string) ( $top['subject'] ?? '' ),
				(string) $localized['description'],
				$r['message'],
				__( 'Early signal · From your real store data', 'copilt-recommendations-for-woocommerce' )
			);
			$r['reco_state'] = 'neutral';
			// Minimal Contextual Follow-Up Contract round (2026-09-02): see
			// resolve_focused_issue()'s docblock for the 'insight_<type>' key
			// shape.
			$r['focus_key'] = 'insight_' . ( $top['type'] ?? '' );
			$r['suggested_followups'] = $this->build_followups(
				__( 'How reliable is this insight?', 'copilt-recommendations-for-woocommerce' ),
				__( "What's performing well?", 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		$insight = AICC_Settings::compute_consumption_insight();
		$card    = $this->build_insight_card( $insight );
		if ( $card ) {
			$r['message'] = $card['next_action'];
			$r['card']    = $card;
			$r['reco_state'] = 'neutral';
			$r['focus_key']  = 'consumption_insight';
			$r['suggested_followups'] = $this->build_followups(
				__( 'Is there enough data to trust this insight?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I test first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		// Optional order-history import (explicit opt-in, never automatic): when the store
		// is connected with a synced catalog and the merchant has not opted in, suggest it
		// as the next step -- clearly optional, and AICC works without it.
		if ( class_exists( 'AICC_Historical_Backfill' ) && AICC_Historical_Backfill::should_offer_import() ) {
			$r['message'] = __( 'Optional next step: import up to 24 months of your WooCommerce order history so Copilt can learn which products your customers already buy together. Past orders are never imported unless you choose to; without it, Copilt starts with catalog fallbacks and learns from new orders.', 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_recommended_action_card(
				__( 'Import your order history from Order History in Store Operations.', 'copilt-recommendations-for-woocommerce' ),
				__( 'It is optional. Importing gives Copilt existing product relationships to start from; skipping it just means Copilt learns from new orders only.', 'copilt-recommendations-for-woocommerce' ),
				null
			);
			$r['reco_state'] = 'neutral';
			$r['secondary_cta'] = array(
				'label' => __( 'Go to Order History', 'copilt-recommendations-for-woocommerce' ),
				'url'   => admin_url( 'admin.php?page=' . AICC_Settings::MENU_SLUG . '#aicc-operation-backfill' ),
			);
			$r['suggested_followups'] = $this->build_followups(
				__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Is Copilt working correctly?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		$r['message'] = __( 'Everything I can check is healthy and nothing specific stands out yet - a good next step is exploring what Reco can check for you.', 'copilt-recommendations-for-woocommerce' );
		$r['reco_state'] = 'neutral';
		$r['suggested_followups'] = $this->build_followups(
			__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Is Copilt working correctly?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** H.31 -- "What should I do about this?" -- phrased by the merchant as
	 * a CONTEXTUAL follow-up ("this"/"it" reads as referring to whatever
	 * Reco just said), asking for concrete steps to actually address it --
	 * distinct in kind from next_best_action's brief "here's the
	 * recommended action" and needs_attention_first's priority-ranking
	 * framing, even when all three legitimately ground on the exact same
	 * real fact (this file's own "facts may repeat, answers must not
	 * collapse" contract).
	 *
	 * Minimal Contextual Follow-Up Contract round (2026-09-02): a prior
	 * round's independent review correctly flagged that this method did
	 * NOT actually track what "this" referred to in the merchant's own
	 * prior turn -- it re-derived "the current top issue" from a fresh
	 * $ctx every time, disclosed as an accepted limitation rather than
	 * fixed (an earlier "no open-ended state machine" instruction was
	 * read as ruling out any fix at all). The operator's follow-up
	 * correctly rejected that as insufficient: recomputing the store's
	 * current top-priority item fresh is NOT contextual resolution, since
	 * the top-ranked real issue can genuinely change between two turns of
	 * the same short conversation. Real fix, still deliberately minimal
	 * (no transcript, no server-side session): $prior_focus_key is the
	 * single small identifier resolve_focused_issue() resolves against
	 * this SAME request's own freshly-computed real data -- see that
	 * method's own docblock for the full mechanism, the allowlisting
	 * argument, and why a stale/unknown key safely falls back to exactly
	 * this method's OLD "fresh top issue" behavior (never an error, never
	 * a dead end).
	 *
	 * Ask Reco Sticky-Intent closure round (second pass, operator manual
	 * re-test): the FIRST fix here only overrode the title -- `message`,
	 * `card`, and `suggested_followups` all still came from an unchanged
	 * `return $this->response_next_best_action( $ctx )`, so the merchant
	 * saw the exact same substantive card (same message sentence, same
	 * 4-row status table) with only the heading changed, which the
	 * operator correctly judged as the same unfixed bug reproduced live.
	 * This version composes its OWN message per branch (mirroring
	 * response_next_best_action()'s own branch structure and shared data
	 * helpers, each already idempotent and already called independently
	 * by multiple response_*() methods in this file, never a second copy
	 * of their underlying logic) with step-by-step "to address this"
	 * wording, genuinely distinct from the other two intents' own framing
	 * of the same real facts.
	 */
	private function response_what_should_i_do( array $ctx, $prior_focus_key = '' ) {
		$r = $this->base_response();
		$r['type']  = 'recommendation';
		$r['title'] = __( "Here's what to do", 'copilt-recommendations-for-woocommerce' );

		// Minimal Contextual Follow-Up Contract round (2026-09-02),
		// adversarial-test finding: a real, valid $focused issue must fully
		// pick WHICH family of answer this turn gives, not just "which
		// specific entry within whichever family the normal fresh waterfall
		// would have reached anyway." An earlier version of this fix only
		// did the latter -- e.g. a focused merchant-insight (family
		// 'insight') still fell through to a NEWLY-appeared real blocker
		// below it, because the blocker branch is unconditionally checked
		// first in the normal (no-focus) waterfall. Caught by this file's
		// own required adversarial test using a real, reversible mutation
		// (temporarily un-verifying the storefront) that creates a genuine
		// second real blocker while a merchant-insight focus is active.
		// Fixed by resolving the FAMILY branch itself from $focused first,
		// falling through to the ordinary fresh blocker -> insight ->
		// consumption -> healthy waterfall ONLY when $focused is null (no
		// prior_focus_key, or it named nothing currently real).
		$focused = $this->resolve_focused_issue( $ctx, $prior_focus_key );

		if ( null !== $focused && 'blocker' === $focused['family'] ) {
			return $this->compose_what_should_i_do_blocker( $r, $ctx, $focused['data'] );
		}
		if ( null !== $focused && 'insight' === $focused['family'] ) {
			return $this->compose_what_should_i_do_insight( $r, $focused['data'] );
		}
		if ( null !== $focused && 'consumption' === $focused['family'] ) {
			return $this->compose_what_should_i_do_consumption( $r, $focused['data'] );
		}

		// No valid focus -- the ORIGINAL fresh waterfall, unchanged: first
		// real blocker, else first real merchant insight, else the
		// consumption-pairing signal, else the healthy fallback.
		$blocker = $this->compute_blocker_list_structured( $ctx )[0] ?? null;
		if ( null !== $blocker ) {
			return $this->compose_what_should_i_do_blocker( $r, $ctx, $blocker );
		}

		$mi = $this->merchant_insights_state( $ctx );
		if ( 'ok' === $mi['state'] && ! empty( $mi['insights'] ) ) {
			return $this->compose_what_should_i_do_insight( $r, $mi['insights'][0] );
		}

		$insight = AICC_Settings::compute_consumption_insight();
		$card    = $this->build_insight_card( $insight );
		if ( $card ) {
			return $this->compose_what_should_i_do_consumption( $r, $card );
		}

		$r['message'] = __( "There's nothing specific to act on yet. Everything I can check is healthy. A good next step is exploring what Reco can check for you.", 'copilt-recommendations-for-woocommerce' );
		$r['reco_state'] = 'neutral';
		$r['suggested_followups'] = $this->build_followups(
			__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Is Copilt working correctly?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** Shared blocker-branch composition for response_what_should_i_do() -- reused by both the focused-issue path and the ordinary fresh waterfall. */
	private function compose_what_should_i_do_blocker( array $r, array $ctx, array $blocker ) {
		$r['message'] = sprintf(
			/* translators: 1: the concrete action to take. 2: the real diagnostic fact this addresses. */
			__( 'To address this: %1$s That resolves the open item - %2$s', 'copilt-recommendations-for-woocommerce' ),
			$blocker['action'],
			lcfirst( $blocker['diagnostic'] )
		);
		// Response-Composition Card Semantics round (2026-09-02): was
		// build_status_card($ctx) -- see build_recommended_action_card()'s
		// own docblock for why that generic checklist was the operator's
		// root cause, and why it is "especially inappropriate" here: this
		// intent is explicitly an action-plan follow-up, so its own card
		// states the concrete step(s) plus the real, honest completion
		// criterion from compute_blocker_list_structured()'s own
		// resolution_check -- never the unrelated full status checklist.
		$r['card']    = $this->build_action_plan_card(
			array( $blocker['action'] ),
			$blocker['resolution_check'] ?? null
		);
		$r['reco_state'] = 'concerned';
		$r['severity']   = 'warning';
		$r['focus_key']  = $blocker['key'];
		if ( $blocker['anchor'] ) {
			$r['secondary_cta'] = array(
				'label' => __( 'Go to this setting', 'copilt-recommendations-for-woocommerce' ),
				'url'   => admin_url( 'admin.php?page=' . AICC_Settings::MENU_SLUG . '#' . $blocker['anchor'] ),
			);
		}
		$r['suggested_followups'] = $this->build_followups(
			__( 'What needs attention first?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Is Copilt working correctly?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Are there any blockers?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** Shared merchant-insight-branch composition for response_what_should_i_do(). */
	private function compose_what_should_i_do_insight( array $r, array $top ) {
		$localized = AICC_Settings::localize_insight_text( $top );
		$r['message'] = sprintf(
			/* translators: %s: the concrete action to take on the real insight. */
			__( 'To act on this: %s', 'copilt-recommendations-for-woocommerce' ),
			(string) $localized['action']
		);
		$r['card']    = $this->build_recommendation_card(
			(string) ( $top['subject'] ?? '' ),
			(string) $localized['description'],
			(string) $localized['action'],
			__( 'Early signal · From your real store data', 'copilt-recommendations-for-woocommerce' )
		);
		$r['reco_state'] = 'neutral';
		$r['focus_key']  = 'insight_' . ( $top['type'] ?? '' );
		$r['suggested_followups'] = $this->build_followups(
			__( 'How reliable is this insight?', 'copilt-recommendations-for-woocommerce' ),
			__( "What's performing well?", 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/**
	 * Shared consumption-insight-branch composition for
	 * response_what_should_i_do(). No second candidate to pick between --
	 * compute_consumption_insight() is a single real signal, not a list
	 * (see resolve_focused_issue()'s own docblock) -- so a prior
	 * 'consumption_insight' focus and a fresh computation are the same
	 * real data by construction; both paths call this with an already-
	 * built $card (either resolve_focused_issue()'s own or a freshly
	 * built one).
	 */
	private function compose_what_should_i_do_consumption( array $r, array $card ) {
		$r['message'] = sprintf(
			/* translators: %s: the concrete next action from the real product-pairing signal. */
			__( 'To act on this: %s', 'copilt-recommendations-for-woocommerce' ),
			(string) $card['next_action']
		);
		$r['card']    = $card;
		$r['reco_state'] = 'neutral';
		$r['focus_key']  = 'consumption_insight';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Is there enough data to trust this insight?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I test first?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** B.7 -- "Is catalog or recommendation delivery healthy?" */
	private function response_delivery_health( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'status';
		$r['title'] = __( 'Catalog and delivery health', 'copilt-recommendations-for-woocommerce' );

		if ( ! $ctx['products_synced'] || ! $ctx['widget_configured'] ) {
			$r['message'] = __( 'Not fully healthy yet - catalog sync and Widget configuration both need to be complete before recommendation delivery can be checked end-to-end.', 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_status_card( $ctx );
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
			$r['suggested_followups'] = $this->build_followups(
				__( 'What setup step is missing?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What is my next best action?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Are there any blockers?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		$summary = AICC_Settings::get_recommendation_metrics_snapshot();
		$status  = is_array( $summary ) ? ( $summary['status'] ?? '' ) : '';
		if ( 'ok' !== $status ) {
			$r['message'] = __( 'Catalog sync looks healthy, but I could not confirm recommendation-delivery activity just now.', 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_technical_failure_card( __( 'Recommendation delivery metrics', 'copilt-recommendations-for-woocommerce' ) );
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
			$r['suggested_followups'] = $this->technical_failure_followups();
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		$d = $summary['data'];
		$attributed_orders = $this->get_attributed_orders_count( $d );
		$r['message'] = __( 'Catalog sync and recommendation delivery both look healthy.', 'copilt-recommendations-for-woocommerce' );
		$r['card']    = $this->build_funnel_card(
			(int) ( $d['impressions_count'] ?? 0 ), (int) ( $d['clicks_count'] ?? 0 ), $attributed_orders,
			$this->interpret_funnel( (int) ( $d['impressions_count'] ?? 0 ), (int) ( $d['clicks_count'] ?? 0 ), $attributed_orders ),
			__( 'Nothing to fix here right now.', 'copilt-recommendations-for-woocommerce' )
		);
		$r['reco_state'] = 'neutral';
		$r['severity']   = 'success';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Is my catalog healthy?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What is my biggest opportunity?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** C.9 -- "Is there enough data?" */
	private function response_data_sufficiency( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'insufficient_data';
		$r['title'] = __( 'Is there enough data', 'copilt-recommendations-for-woocommerce' );
		// Stage 1B-R2L Ask Reco final closure (AR8 review finding,
		// IMPORTANT): this intent's own trigger phrases include "enough
		// purchases yet"/"enough orders yet" (see classify_intent()'s
		// keyword list), but the answer here used to be based solely on
		// $ctx['has_observed_activity'] -- a one-way flag that goes true
		// after a SINGLE order/impression/click ever occurs. A merchant
		// literally asking "are there enough purchases yet" got a flat
		// "Yes" after 1 order, while the real Merchant Insights gate
		// (insights.py's MIN_PURCHASES, surfaced Plugin-side via
		// merchant_insights_state()) requires 10 orders
		// before any business insight actually unlocks -- the exact
		// number this Dashboard's own Merchant Insights card shows as
		// "X / 10 purchases". Fixed by checking that real gate too and
		// giving a three-way honest answer instead of a binary one,
		// mirroring the more carefully-hedged response_evidence_
		// sufficiency() a few methods above rather than leaving this as
		// the one intent overlapping it with looser rigor.
		$insights_state = $this->merchant_insights_state( $ctx );
		$purchase_count = (int) ( $insights_state['purchase_count'] ?? 0 );
		$min_purchases  = (int) ( $insights_state['min_purchases_required'] ?? 10 );

		if ( ! $ctx['has_observed_activity'] ) {
			$r['message'] = __( 'Not yet - no real shopper activity has been observed, so there is not enough data for a finding yet.', 'copilt-recommendations-for-woocommerce' );
		} elseif ( 'ok' === ( $insights_state['state'] ?? '' ) ) {
			$r['message'] = __( 'Yes, you have enough orders for full business insights, and real shopper activity has been observed.', 'copilt-recommendations-for-woocommerce' );
		} elseif ( 'insufficient_data' === ( $insights_state['state'] ?? '' ) ) {
			// K5 review finding (BLOCKER): a single sprintf() string
			// carrying TWO numbered placeholders (%1$d/%2$d) is exactly
			// the shape the Localization-closure round comment below this
			// method documents as reproducibly falling back to raw
			// English on this WordPress install. Split into two
			// independent, complete, single-placeholder sentences instead
			// (same fix shape already applied to that round's own strings).
			/* translators: %d: number of orders observed so far */
			$purchases_so_far_line = sprintf(
				/* translators: %d: number of orders */ __( 'You have %d orders so far.', 'copilt-recommendations-for-woocommerce' ),
				$purchase_count
			);
			/* translators: %d: number of orders required before full business insights unlock */
			$purchases_required_line = sprintf(
				/* translators: %d: number of orders */ __( 'Full business insights unlock at %d orders.', 'copilt-recommendations-for-woocommerce' ),
				$min_purchases
			);
			$r['message'] = __( 'Partially, real shopper activity has been observed, enough for directional findings.', 'copilt-recommendations-for-woocommerce' )
				. ' ' . $purchases_so_far_line . ' ' . $purchases_required_line;
		} else {
			// not_connected / technical_failure -- merchant_insights_state()
			// itself already handles these gracefully; fall back to the
			// original, simpler activity-only answer rather than guessing.
			$r['message'] = __( 'Yes, real shopper activity has been observed, which is the minimum needed for directional findings.', 'copilt-recommendations-for-woocommerce' );
		}
		// Localization-closure round (2026-08-01): rebuilt from two separate
		// single-placeholder sprintf() calls joined in PHP, rather than one
		// combined string carrying two numbered (%1$s/%2$s) placeholders --
		// live Hebrew testing on this exact WordPress install reproducibly
		// showed the combined-placeholder form falling back to the
		// untranslated English msgid at runtime (through the real
		// admin-ajax request path specifically -- a standalone MO-file
		// parse of the same .mo confirmed the translation itself was
		// present and correct, so the discrepancy sits in this install's
		// translation-loading behavior for that specific string shape, not
		// in the .po/.mo content). This exact two-separate-strings pattern
		// is what response_evidence_sufficiency()'s own `evidence` array
		// already uses a few methods above, and was confirmed live,
		// through the same request path, to translate correctly.
		$products_synced_line = sprintf(
			/* translators: %s: whether products are synced (yes/not yet) */
			__( 'Products synced: %s', 'copilt-recommendations-for-woocommerce' ),
			$ctx['products_synced'] ? __( 'yes', 'copilt-recommendations-for-woocommerce' ) : __( 'not yet', 'copilt-recommendations-for-woocommerce' )
		);
		$activity_observed_line = sprintf(
			/* translators: %s: whether shopper activity has been observed (yes/not yet) */
			__( 'Shopper activity observed: %s', 'copilt-recommendations-for-woocommerce' ),
			$ctx['has_observed_activity'] ? __( 'yes', 'copilt-recommendations-for-woocommerce' ) : __( 'not yet', 'copilt-recommendations-for-woocommerce' )
		);
		$r['card'] = $this->build_confidence_card(
			$ctx['has_observed_activity'] ? __( 'Directional', 'copilt-recommendations-for-woocommerce' ) : __( 'Limited data', 'copilt-recommendations-for-woocommerce' ),
			$products_synced_line . ' · ' . $activity_observed_line
		);
		$r['reco_state'] = $ctx['has_observed_activity'] ? 'neutral' : 'concerned';
		$r['suggested_followups'] = $this->build_followups(
			__( 'How reliable is this insight?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What is my next best action?', 'copilt-recommendations-for-woocommerce' ),
			__( 'How fresh is the data?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** C.10 -- "How fresh is the data?" */
	private function response_data_freshness( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'status';
		$r['title'] = __( 'Data freshness', 'copilt-recommendations-for-woocommerce' );
		if ( $ctx['widget_verified_at'] > 0 ) {
			$r['message'] = sprintf(
				/* translators: %s: human-readable time since last verification */
				__( 'Storefront rendering was last confirmed %s ago.', 'copilt-recommendations-for-woocommerce' ),
				human_time_diff( $ctx['widget_verified_at'], time() )
			);
			$r['card'] = $this->build_confidence_card(
				'verified_recent' === $ctx['widget_storefront_status'] ? __( 'Confirmed', 'copilt-recommendations-for-woocommerce' ) : __( 'Stale', 'copilt-recommendations-for-woocommerce' ),
				sprintf( /* translators: %s: a time span such as "5 minutes" */ __( 'Last confirmed %s ago', 'copilt-recommendations-for-woocommerce' ), human_time_diff( $ctx['widget_verified_at'], time() ) )
			);
		} else {
			$r['message'] = __( 'Storefront rendering has never been confirmed yet, so there is no freshness timestamp to report.', 'copilt-recommendations-for-woocommerce' );
			$r['card'] = $this->build_confidence_card( __( 'Unavailable', 'copilt-recommendations-for-woocommerce' ), __( 'No storefront confirmation recorded yet', 'copilt-recommendations-for-woocommerce' ) );
		}
		$r['reco_state'] = 'verified_recent' === $ctx['widget_storefront_status'] ? 'neutral' : 'concerned';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Is there enough data?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Is the Widget really appearing in my store?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Is Copilt working correctly?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** C.11 -- "What data is this based on?" (distinct from trust_privacy's broader "what data do you use" framing). */
	private function response_data_basis( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'explanation';
		$r['title'] = __( 'What this is based on', 'copilt-recommendations-for-woocommerce' );
		$r['message'] = __( 'Findings here come from your own synced catalog, real order history, and recorded Widget impressions/clicks - never a generic industry benchmark or a different store\'s data.', 'copilt-recommendations-for-woocommerce' );
		$r['evidence'] = array(
			sprintf( /* translators: %s: yes or not yet */ __( 'Products synced: %s', 'copilt-recommendations-for-woocommerce' ), $ctx['products_synced'] ? __( 'yes', 'copilt-recommendations-for-woocommerce' ) : __( 'not yet', 'copilt-recommendations-for-woocommerce' ) ),
			sprintf( /* translators: %s: yes or not yet */ __( 'Shopper activity observed: %s', 'copilt-recommendations-for-woocommerce' ), $ctx['has_observed_activity'] ? __( 'yes', 'copilt-recommendations-for-woocommerce' ) : __( 'not yet', 'copilt-recommendations-for-woocommerce' ) ),
		);
		$r['reco_state'] = 'neutral';
		$r['suggested_followups'] = $this->build_followups(
			__( 'How reliable is this insight?', 'copilt-recommendations-for-woocommerce' ),
			__( 'How fresh is the data?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What data is this based on?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** D.13 -- "What have you learned about my shoppers?" */
	private function response_shopper_learnings( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'recommendation';
		$r['title'] = __( 'What I know about your shoppers', 'copilt-recommendations-for-woocommerce' );

		$mi = $this->merchant_insights_state( $ctx );
		$hot = ( 'ok' === $mi['state'] ) ? $this->find_insight_by_types( $mi['insights'], array( 'hot_product' ) ) : null;
		$insight = AICC_Settings::compute_consumption_insight();
		$card    = $this->build_insight_card( $insight );

		if ( $hot || $card ) {
			$sentences = array();
			if ( $hot ) {
				// Same fix as response_biggest_opportunity()/response_next_best_action() --
				// $hot['description'] is the Backend's raw English text.
				$sentences[] = (string) AICC_Settings::localize_insight_text( $hot )['description'];
			}
			$r['message'] = $sentences ? implode( ' ', $sentences ) : __( "Here's a real pattern from your store data:", 'copilt-recommendations-for-woocommerce' );
			if ( $card ) {
				$r['card'] = $card;
			}
			$r['reco_state'] = 'neutral';
			$r['suggested_followups'] = $this->build_followups(
				__( 'Which products are discovered together?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I test first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Are shopper patterns changing?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		$r['card'] = $this->build_limited_data_card(
			__( 'Your synced catalog and recorded order/click activity.', 'copilt-recommendations-for-woocommerce' ),
			__( 'More real shopper activity before a pattern is clear enough to report.', 'copilt-recommendations-for-woocommerce' ),
			__( 'This fills in on its own as shoppers browse and buy - no setup change needed.', 'copilt-recommendations-for-woocommerce' )
		);
		$r['message'] = __( "Nothing clear enough to report yet - not enough real shopper activity so far.", 'copilt-recommendations-for-woocommerce' );
		$r['reco_state'] = 'concerned';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Is there enough data?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** D.15 -- "Which categories appear related?" */
	private function response_related_categories( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'insight';
		$r['title'] = __( 'Related categories', 'copilt-recommendations-for-woocommerce' );

		if ( ! $this->service_reads_available() ) {
			return $this->service_part_response( $r );
		}
		$insight = AICC_Settings::compute_consumption_insight();
		$is_category_based = 'ok' === $insight['state'] && in_array( $insight['reason_code'], array( 'category_fallback', 'same_category' ), true );

		if ( $is_category_based ) {
			$r['message'] = __( 'The clearest category-level relationship I can see right now comes from the same product-pairing signal:', 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_insight_card( $insight );
			$r['reco_state'] = 'neutral';
			$r['suggested_followups'] = $this->build_followups(
				__( 'How reliable is this insight?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Are there collection or merchandising opportunities?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Which products are discovered together?', 'copilt-recommendations-for-woocommerce' )
			);
		} else {
			$r['card'] = $this->build_limited_data_card(
				__( 'Category-level relationships across your catalog.', 'copilt-recommendations-for-woocommerce' ),
				__( 'A specific category-based pairing signal - the current pairing (if any) is based on order history instead.', 'copilt-recommendations-for-woocommerce' ),
				__( 'Check the product-pairing signal directly for what is currently available.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['message'] = __( "I don't have a clear category-level relationship to report yet. The closest real signal is the product-pairing insight, which is based on something more specific than category.", 'copilt-recommendations-for-woocommerce' );
			$r['reco_state'] = 'neutral';
			$r['suggested_followups'] = $this->build_followups(
				__( 'Which products are discovered together?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What is my biggest opportunity?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' )
			);
		}
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** D.16 -- "Are shopper patterns changing?" — honest: no historical trend storage exists. */
	private function response_shopper_patterns_changing( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'insufficient_data';
		$r['title'] = __( 'Are shopper patterns changing', 'copilt-recommendations-for-woocommerce' );
		$r['card']  = $this->build_limited_data_card(
			__( "Today's shopper-pattern signals.", 'copilt-recommendations-for-woocommerce' ),
			__( 'A stored history of past signals to compare against - not tracked yet.', 'copilt-recommendations-for-woocommerce' ),
			__( 'I can tell you what the pattern looks like right now; comparing it over time is not something I can do yet.', 'copilt-recommendations-for-woocommerce' )
		);
		$r['message'] = __( "I don't yet keep a history to compare against. I can only describe today's pattern, not whether it's changing.", 'copilt-recommendations-for-woocommerce' );
		$r['reco_state'] = 'neutral';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Which products are discovered together?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Has performance changed?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** E.17 -- "What is currently being recommended?" */
	private function response_current_recommendations( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'navigation';
		$r['title'] = __( 'What is currently being recommended', 'copilt-recommendations-for-woocommerce' );
		if ( ! $ctx['widget_configured'] ) {
			$r['message'] = __( 'Nothing yet: the Widget is not fully set up, so recommendations cannot appear. The setup checklist on the Dashboard shows the missing step.', 'copilt-recommendations-for-woocommerce' );
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
		} else {
			$r['message'] = sprintf(
				/* translators: %s: recommendation display mode */
				__( 'Recommendations are currently shown in "%s" mode. Use Recommendation Preview to see a live example for any specific product.', 'copilt-recommendations-for-woocommerce' ),
				str_replace( '_', ' ', (string) $ctx['recommendation_display'] )
			);
			$r['reco_state'] = 'neutral';
		}
		$r['cta'] = array( 'label' => __( 'Open Recommendation Preview', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot#aicc-operation-preview' ) );
		$r['suggested_followups'] = $this->build_followups(
			__( 'Why is this product being recommended?', 'copilt-recommendations-for-woocommerce' ),
			__( 'How broad is recommendation coverage?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Are recommendations behaving as expected?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** E.19 -- "How broad is recommendation coverage?" */
	private function response_recommendation_coverage( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'status';
		$r['title'] = __( 'Recommendation coverage', 'copilt-recommendations-for-woocommerce' );

		$cq = $this->catalog_quality_state( $ctx );
		if ( 'not_connected' === $cq['state'] ) {
			$r['message'] = __( 'Connect your store first - coverage needs a synced, connected catalog to measure.', 'copilt-recommendations-for-woocommerce' );
			$r['cta']     = array( 'label' => __( 'Open Dashboard', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot' ) );
			$r['reco_state'] = 'concerned';
		} elseif ( 'technical_failure' === $cq['state'] ) {
			$r['message'] = __( "I couldn't reach the catalog-quality service just now to check coverage.", 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_technical_failure_card( __( 'Catalog quality', 'copilt-recommendations-for-woocommerce' ) );
			$r['reco_state'] = 'concerned';
			$r['suggested_followups'] = $this->technical_failure_followups();
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		} elseif ( 'scanning' === $cq['state'] ) {
			$r['message'] = __( 'A catalog scan is still running - coverage will be available once it completes.', 'copilt-recommendations-for-woocommerce' );
			$r['reco_state'] = 'neutral';
		} else {
			$clean = max( 0, $cq['total_products'] - $cq['products_with_issues'] );
			$r['message'] = sprintf(
				/* translators: 1: product count without flagged issues, 2: total scanned product count */
				__( '%1$s of %2$s scanned products have no catalog-quality issues flagged - the closest real signal I have for "recommendable" coverage. This isn\'t an exact recommendation-eligibility count.', 'copilt-recommendations-for-woocommerce' ),
				number_format_i18n( $clean ), number_format_i18n( $cq['total_products'] )
			);
			$r['card'] = $this->build_confidence_card(
				$this->maturity_band_label( $cq['maturity_score'] ),
				sprintf( /* translators: %s: formatted number of products */ __( 'Based on %s scanned products', 'copilt-recommendations-for-woocommerce' ), number_format_i18n( $cq['total_products'] ) )
			);
			$r['reco_state'] = 'neutral';
		}
		$r['suggested_followups'] = $this->build_followups(
			__( 'Are products hidden, unavailable, or difficult to recommend?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Is my catalog healthy?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What is currently being recommended?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** F.21 -- "Is my catalog healthy?" */
	private function response_catalog_health( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'status';
		$r['title'] = __( 'Catalog health', 'copilt-recommendations-for-woocommerce' );

		$cq = $this->catalog_quality_state( $ctx );
		if ( 'not_connected' === $cq['state'] ) {
			$r['message'] = __( 'Connect your store first - catalog health needs a connected, synced store to check.', 'copilt-recommendations-for-woocommerce' );
			$r['cta']     = array( 'label' => __( 'Open Dashboard', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot' ) );
			$r['reco_state'] = 'concerned';
			$r['suggested_followups'] = $this->build_followups(
				__( 'What is the first step to get started?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I do first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' )
			);
		} elseif ( 'technical_failure' === $cq['state'] ) {
			$r['message'] = __( "I couldn't reach the catalog-quality service just now.", 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_technical_failure_card( __( 'Catalog quality', 'copilt-recommendations-for-woocommerce' ) );
			$r['reco_state'] = 'concerned';
			$r['suggested_followups'] = $this->technical_failure_followups();
		} elseif ( 'scanning' === $cq['state'] ) {
			$r['message'] = __( "A catalog scan is still running. I'll have a real answer once it completes.", 'copilt-recommendations-for-woocommerce' );
			$r['reco_state'] = 'neutral';
			$r['suggested_followups'] = $this->build_followups(
				__( 'How fresh is the data?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Are there any blockers?', 'copilt-recommendations-for-woocommerce' )
			);
		} else {
			$band = $this->maturity_band_label( $cq['maturity_score'] );
			$r['message'] = sprintf(
				/* translators: 1: catalog health band label, 2: products with issues, 3: total products */
				__( 'Catalog health: %1$s. %2$s of %3$s scanned products have a flagged quality issue (missing image, generic title, or uncategorized).', 'copilt-recommendations-for-woocommerce' ),
				$band, number_format_i18n( $cq['products_with_issues'] ), number_format_i18n( $cq['total_products'] )
			);
			$r['card'] = $this->build_confidence_card( $band, sprintf( /* translators: %s: formatted number of products */ __( 'Based on %s scanned products', 'copilt-recommendations-for-woocommerce' ), number_format_i18n( $cq['total_products'] ) ) );
			$r['reco_state'] = $cq['products_with_issues'] > 0 ? 'concerned' : 'neutral';
			$r['severity']   = $cq['products_with_issues'] > 0 ? 'warning' : 'success';
			$r['suggested_followups'] = $this->build_followups(
				__( 'Are products hidden, unavailable, or difficult to recommend?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Are there collection or merchandising opportunities?', 'copilt-recommendations-for-woocommerce' ),
				__( 'How broad is recommendation coverage?', 'copilt-recommendations-for-woocommerce' )
			);
		}
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** F.22 -- "Are products hidden, unavailable, or difficult to recommend?" */
	private function response_catalog_visibility_issues( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'diagnosis';
		$r['title'] = __( 'Catalog visibility issues', 'copilt-recommendations-for-woocommerce' );

		$cq = $this->catalog_quality_state( $ctx );
		if ( 'technical_failure' === $cq['state'] ) {
			$r['message'] = __( "I couldn't reach the catalog-quality service just now.", 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_technical_failure_card( __( 'Catalog quality', 'copilt-recommendations-for-woocommerce' ) );
			$r['reco_state'] = 'concerned';
			$r['suggested_followups'] = $this->technical_failure_followups();
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}
		if ( 'ok' !== $cq['state'] ) {
			$r['message'] = __( 'Not enough information yet to flag specific catalog-visibility issues. Connect your store and let a catalog scan complete first.', 'copilt-recommendations-for-woocommerce' );
			$r['reco_state'] = 'concerned';
		} elseif ( $cq['products_with_issues'] > 0 ) {
			$r['message'] = sprintf(
				/* translators: 1: product count with issues, 2: total scanned product count */
				__( 'Yes, %1$s of %2$s scanned products have a flagged issue (missing image, generic title, or uncategorized) that can make them harder to recommend well.', 'copilt-recommendations-for-woocommerce' ),
				number_format_i18n( $cq['products_with_issues'] ), number_format_i18n( $cq['total_products'] )
			);
			$r['cta'] = array( 'label' => __( 'Review products on Dashboard', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'edit.php?post_type=product' ) );
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
		} else {
			$r['message'] = __( 'No flagged visibility issues right now - every scanned product has an image, a specific title, and a category.', 'copilt-recommendations-for-woocommerce' );
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'success';
		}
		$r['suggested_followups'] = $this->build_followups(
			__( 'Is my catalog healthy?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I do about this?', 'copilt-recommendations-for-woocommerce' ),
			__( 'How broad is recommendation coverage?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** F.23 -- "Are there collection or merchandising opportunities?" */
	private function response_merchandising_opportunities( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'recommendation';
		$r['title'] = __( 'Merchandising opportunities', 'copilt-recommendations-for-woocommerce' );

		$mi = $this->merchant_insights_state( $ctx );
		$found = ( 'ok' === $mi['state'] ) ? $this->find_insight_by_types( $mi['insights'], array( 'strong_bundle', 'high_interest_low_purchase', 'recommendation_winner' ) ) : null;

		if ( 'technical_failure' === $mi['state'] ) {
			$r['message'] = __( "I couldn't reach the insights service just now.", 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_technical_failure_card( __( 'Merchant insights', 'copilt-recommendations-for-woocommerce' ) );
			$r['reco_state'] = 'concerned';
			$r['suggested_followups'] = $this->technical_failure_followups();
		} elseif ( $found ) {
			// Same fix as response_biggest_opportunity() above.
			$localized_found = AICC_Settings::localize_insight_text( $found );
			$r['message'] = __( "Here's a real merchandising opportunity from your store data:", 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_recommendation_card(
				(string) ( $found['subject'] ?? '' ),
				(string) $localized_found['description'],
				(string) $localized_found['action'],
				__( 'Early signal · From your real store data', 'copilt-recommendations-for-woocommerce' )
			);
			$r['reco_state'] = 'neutral';
			$r['suggested_followups'] = $this->build_followups(
				__( 'How reliable is this insight?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I test first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Are there potential bundle opportunities?', 'copilt-recommendations-for-woocommerce' )
			);
		} else {
			$r['card'] = $this->build_limited_data_card(
				__( 'Merchant insights for merchandising patterns.', 'copilt-recommendations-for-woocommerce' ),
				__( 'More real order activity before a specific merchandising opportunity stands out.', 'copilt-recommendations-for-woocommerce' ),
				__( 'Keep collecting real storefront activity. Check back as more orders come in.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['message'] = __( 'Nothing specific stands out yet - not enough order activity to surface a merchandising opportunity.', 'copilt-recommendations-for-woocommerce' );
			$r['reco_state'] = 'concerned';
			$r['suggested_followups'] = $this->build_followups(
				__( 'Is there enough data?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Which products are discovered together?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' )
			);
		}
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** F.24 -- "Are there potential product-pairing or bundle opportunities?" */
	private function response_pairing_bundle_opportunities( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'recommendation';
		$r['title'] = __( 'Bundle opportunities', 'copilt-recommendations-for-woocommerce' );

		$mi = $this->merchant_insights_state( $ctx );
		$bundle = ( 'ok' === $mi['state'] ) ? $this->find_insight_by_types( $mi['insights'], array( 'strong_bundle' ) ) : null;

		if ( 'technical_failure' === $mi['state'] ) {
			$r['message'] = __( "I couldn't reach the insights service just now.", 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_technical_failure_card( __( 'Merchant insights', 'copilt-recommendations-for-woocommerce' ) );
			$r['reco_state'] = 'concerned';
			$r['suggested_followups'] = $this->technical_failure_followups();
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}
		if ( $bundle ) {
			// Same fix as response_biggest_opportunity() above.
			$localized_bundle = AICC_Settings::localize_insight_text( $bundle );
			$r['message'] = __( "Here's a real bundle opportunity from your order data:", 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_recommendation_card(
				(string) ( $bundle['subject'] ?? '' ),
				(string) $localized_bundle['description'],
				(string) $localized_bundle['action'],
				__( 'Early signal · From your real order data', 'copilt-recommendations-for-woocommerce' )
			);
			$r['reco_state'] = 'neutral';
			$r['suggested_followups'] = $this->build_followups(
				__( 'How reliable is this insight?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I test first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Are there collection or merchandising opportunities?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		// Falls back to the same real product-pairing signal used elsewhere
		// -- honest reuse, not a second invented "bundle" data source.
		$insight = AICC_Settings::compute_consumption_insight();
		$card    = $this->build_insight_card( $insight );
		if ( $card ) {
			$r['message'] = __( 'No dedicated bundle insight yet, but this same product pairing is worth testing as a bundle:', 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $card;
			$r['reco_state'] = 'neutral';
			$r['suggested_followups'] = $this->build_followups(
				__( 'Is there enough data to trust this insight?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I test first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Which products are discovered together?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		$r['card'] = $this->build_limited_data_card(
			__( 'Order data for repeat product pairings.', 'copilt-recommendations-for-woocommerce' ),
			__( 'More real order history before a bundle opportunity stands out.', 'copilt-recommendations-for-woocommerce' ),
			__( 'Keep collecting real order activity. Check back as more orders come in.', 'copilt-recommendations-for-woocommerce' )
		);
		$r['message'] = __( 'Not enough order data yet for a bundle opportunity to stand out.', 'copilt-recommendations-for-woocommerce' );
		$r['reco_state'] = 'concerned';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Is there enough data?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** Shared by G.25/G.26 -- splits real merchant insights into "well" vs "underperforming" columns. */
	private function build_performance_comparison( array $ctx ) {
		$mi = $this->merchant_insights_state( $ctx );
		if ( 'ok' !== $mi['state'] ) {
			return array( 'state' => $mi['state'] );
		}
		$well = array();
		$under = array();
		foreach ( $mi['insights'] as $insight ) {
			// Same fix as response_biggest_opportunity() above -- the
			// $insight['description'] fallback (reached only when 'subject'
			// is empty, an edge case) was the Backend's raw English text.
			$label = (string) ( $insight['subject'] ?: AICC_Settings::localize_insight_text( $insight )['description'] );
			if ( '' === $label ) {
				continue;
			}
			if ( in_array( ( $insight['type'] ?? '' ), array( 'hot_product', 'recommendation_winner' ), true ) ) {
				$well[] = $label;
			} elseif ( 'high_interest_low_purchase' === ( $insight['type'] ?? '' ) ) {
				$under[] = $label;
			}
		}
		return array( 'state' => 'ok', 'well' => $well, 'under' => $under );
	}

	/** G.25 -- "What is performing well?" */
	private function response_performing_well( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'comparison';
		$r['title'] = __( "What's performing well", 'copilt-recommendations-for-woocommerce' );

		$cmp = $this->build_performance_comparison( $ctx );
		if ( 'technical_failure' === $cmp['state'] ) {
			$r['message'] = __( "I couldn't reach the insights service just now.", 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_technical_failure_card( __( 'Merchant insights', 'copilt-recommendations-for-woocommerce' ) );
			$r['reco_state'] = 'concerned';
			$r['suggested_followups'] = $this->technical_failure_followups();
		} elseif ( 'ok' === $cmp['state'] && ! empty( $cmp['well'] ) ) {
			$r['message'] = __( "Here's what's standing out:", 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_comparison_card(
				__( 'Performing well', 'copilt-recommendations-for-woocommerce' ), $cmp['well'],
				__( 'Underperforming', 'copilt-recommendations-for-woocommerce' ), $cmp['under'],
				__( 'Based on your real Merchant Insights for this period.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'success';
			$r['suggested_followups'] = $this->build_followups(
				__( 'What is underperforming?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I test first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Has performance changed?', 'copilt-recommendations-for-woocommerce' )
			);
		} else {
			$r['card'] = $this->build_limited_data_card(
				__( 'Merchant Insights for this period.', 'copilt-recommendations-for-woocommerce' ),
				__( 'More completed orders before a specific "performing well" signal stands out.', 'copilt-recommendations-for-woocommerce' ),
				__( 'Check the recommendation funnel directly for what real activity currently exists.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['message'] = __( 'Nothing specific stands out as "performing well" yet - not enough order activity.', 'copilt-recommendations-for-woocommerce' );
			$r['reco_state'] = 'concerned';
			$r['suggested_followups'] = $this->build_followups(
				__( 'Are recommendations behaving as expected?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Is there enough data?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' )
			);
		}
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** G.26 -- "What is underperforming?" */
	private function response_underperforming( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'comparison';
		$r['title'] = __( "What's underperforming", 'copilt-recommendations-for-woocommerce' );

		$cmp = $this->build_performance_comparison( $ctx );
		if ( 'technical_failure' === $cmp['state'] ) {
			$r['message'] = __( "I couldn't reach the insights service just now.", 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_technical_failure_card( __( 'Merchant insights', 'copilt-recommendations-for-woocommerce' ) );
			$r['reco_state'] = 'concerned';
			$r['suggested_followups'] = $this->technical_failure_followups();
		} elseif ( 'ok' === $cmp['state'] && ! empty( $cmp['under'] ) ) {
			$r['message'] = __( 'High shopper interest, low purchase follow-through - worth a closer look:', 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_comparison_card(
				__( 'Underperforming', 'copilt-recommendations-for-woocommerce' ), $cmp['under'],
				__( 'Performing well', 'copilt-recommendations-for-woocommerce' ), $cmp['well'],
				__( 'Based on your real Merchant Insights for this period.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
			$r['suggested_followups'] = $this->build_followups(
				__( 'What should I do about this?', 'copilt-recommendations-for-woocommerce' ),
				__( "What's performing well?", 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I test first?', 'copilt-recommendations-for-woocommerce' )
			);
		} else {
			$r['card'] = $this->build_limited_data_card(
				__( 'Merchant Insights for this period.', 'copilt-recommendations-for-woocommerce' ),
				__( 'More completed orders before an "underperforming" signal stands out.', 'copilt-recommendations-for-woocommerce' ),
				__( 'Check the recommendation funnel directly for what real activity currently exists.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['message'] = __( 'Nothing specific flagged as underperforming right now.', 'copilt-recommendations-for-woocommerce' );
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'success';
			$r['suggested_followups'] = $this->build_followups(
				__( "What's performing well?", 'copilt-recommendations-for-woocommerce' ),
				__( 'Is there enough data?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' )
			);
		}
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** G.27 -- "Has performance changed?" — honest: no historical comparison stored. */
	private function response_performance_changed( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'insufficient_data';
		$r['title'] = __( 'Has performance changed', 'copilt-recommendations-for-woocommerce' );
		$r['card']  = $this->build_limited_data_card(
			__( "Today's performance snapshot.", 'copilt-recommendations-for-woocommerce' ),
			__( 'A stored history of past periods to compare against - not tracked yet.', 'copilt-recommendations-for-woocommerce' ),
			__( 'I can show today\'s numbers directly; comparing them to an earlier period is not something I can do yet.', 'copilt-recommendations-for-woocommerce' )
		);
		$r['message'] = __( "I don't yet keep a history of past periods to compare. I can only show this period's numbers, not a trend.", 'copilt-recommendations-for-woocommerce' );
		$r['reco_state'] = 'neutral';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Show me my recommendation performance.', 'copilt-recommendations-for-woocommerce' ),
			__( "What's performing well?", 'copilt-recommendations-for-woocommerce' ),
			__( 'What business outcome should I monitor next?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** G.28 -- "What business outcome should I monitor next?" */
	private function response_business_outcome_monitoring( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'recommendation';
		$r['title'] = __( 'What to monitor next', 'copilt-recommendations-for-woocommerce' );

		if ( ! $ctx['is_connected'] ) {
			$r['message'] = __( 'Connect your store first - outcome tracking needs a connected store and real order activity.', 'copilt-recommendations-for-woocommerce' );
			$r['cta']     = array( 'label' => __( 'Open Dashboard', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot' ) );
			$r['reco_state'] = 'concerned';
			$r['suggested_followups'] = $this->build_followups(
				__( 'What is the first step to get started?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I do first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		$summary = AICC_Settings::get_recommendation_metrics_snapshot();
		$status  = is_array( $summary ) ? ( $summary['status'] ?? '' ) : '';
		if ( 'ok' !== $status ) {
			$r['message'] = __( "I couldn't reach the metrics service just now to check outcomes.", 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_technical_failure_card( __( 'Recommendation metrics', 'copilt-recommendations-for-woocommerce' ) );
			$r['reco_state'] = 'concerned';
			$r['suggested_followups'] = $this->technical_failure_followups();
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		$d = $summary['data'];
		$available   = array();
		$unavailable = array();
		$attributed_orders = $this->get_attributed_orders_count( $d );
		if ( null !== $attributed_orders ) {
			$available[] = __( 'Attributed orders', 'copilt-recommendations-for-woocommerce' ) . ': ' . number_format_i18n( $attributed_orders );
		} else {
			$unavailable[] = __( 'Attributed orders', 'copilt-recommendations-for-woocommerce' );
		}
		foreach ( array(
			'clicks_count'            => __( 'Recommendation clicks', 'copilt-recommendations-for-woocommerce' ),
			'impressions_count'       => __( 'Recommendation impressions', 'copilt-recommendations-for-woocommerce' ),
		) as $field => $label ) {
			if ( array_key_exists( $field, $d ) ) {
				$available[] = $label . ': ' . number_format_i18n( (int) $d[ $field ] );
			}
		}
		// Final pre-commit release-truth correction: this used to be
		// `! array_key_exists( $field, $d )`, which can never be true --
		// the Backend always includes `attributed_revenue` as a JSON key,
		// just with a `null` value when attribution has never run. That
		// made this caveat unreachable, silently suppressing the intended
		// "not currently available" disclosure for a store that has never
		// had attribution calculated. Checking the value, not just key
		// presence, fixes it.
		foreach ( array( 'attributed_revenue' => __( 'Attributed revenue', 'copilt-recommendations-for-woocommerce' ) ) as $field => $label ) {
			if ( ! array_key_exists( $field, $d ) || null === $d[ $field ] ) {
				$unavailable[] = $label;
			}
		}
		$r['message'] = ! empty( $available )
			? __( 'The most useful real outcome to keep an eye on right now is the recommendation funnel - impressions, clicks, and attributed orders.', 'copilt-recommendations-for-woocommerce' )
			: __( 'No outcome metrics are available to monitor yet.', 'copilt-recommendations-for-woocommerce' );
		if ( ! empty( $unavailable ) ) {
			$r['message'] .= ' ' . sprintf(
				/* translators: %s: comma-separated list of unavailable metric labels */
				__( 'Not currently available here: %s.', 'copilt-recommendations-for-woocommerce' ),
				implode( ', ', $unavailable )
			);
		}
		$r['evidence']   = $available;
		$r['reco_state'] = 'neutral';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Has performance changed?', 'copilt-recommendations-for-woocommerce' ),
			__( "What's performing well?", 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** H.29 -- "What can you help me with?" — the capability explorer. */
	private function response_capability_explorer( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'capability';
		$r['title'] = __( 'What I can help with', 'copilt-recommendations-for-woocommerce' );
		$r['message'] = __( "I can check your store's status, catalog, recommendations, and shopper patterns - always using your own real data. Here's the full picture:", 'copilt-recommendations-for-woocommerce' );
		$r['card']    = $this->build_capability_card();
		$r['reco_state'] = 'neutral';
		$r['suggested_followups'] = $this->build_followups(
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What is my biggest opportunity?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Are there any blockers?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** H.32 -- "Open or guide me to the relevant Dashboard area." */
	private function response_dashboard_navigation( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'navigation';
		$r['title'] = __( 'Dashboard areas', 'copilt-recommendations-for-woocommerce' );
		$r['message'] = __( 'Recommendation health and analytics are under Analytics; catalog sync is under Catalog Operations; recommendation previews are under Recommendation Preview.', 'copilt-recommendations-for-woocommerce' );
		$r['cta']           = array( 'label' => __( 'Open recommendation health', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot#aicc-analytics' ) );
		$r['secondary_cta'] = array( 'label' => __( 'Review catalog coverage', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot#aicc-operation-catalog' ) );
		$r['reco_state'] = 'neutral';
		$r['suggested_followups'] = $this->build_followups(
			__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Is Copilt working correctly?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	private function response_trouble_widget( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'troubleshooting';
		$r['title'] = __( 'Checking the Widget', 'copilt-recommendations-for-woocommerce' );
		if ( ! $ctx['widget_configured'] ) {
			$r['message'] = __( 'The Widget is not fully set up yet. The setup checklist on the Dashboard shows the missing step.', 'copilt-recommendations-for-woocommerce' );
			$r['cta'] = array( 'label' => __( 'Open Dashboard', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot' ) );
		} elseif ( 'verified_recent' !== $ctx['widget_storefront_status'] ) {
			$r['message'] = __( 'The Widget is configured, but I have not recently confirmed a real request from your storefront. Visiting a real product page is the fastest way to check.', 'copilt-recommendations-for-woocommerce' );
		} else {
			$r['message'] = __( 'As of your last confirmed check, the Widget was rendering correctly. If it looks broken right now, try a hard-refresh of the storefront page.', 'copilt-recommendations-for-woocommerce' );
		}
		// Red-team finding (2026-07-30): every troubleshooting response
		// below now states the real, checkable signals it used, not just a
		// conclusion -- the same transparency gap fixed in
		// response_evidence_sufficiency() above.
		$r['evidence'] = array(
			sprintf( /* translators: %s: yes or no */ __( 'Widget configured: %s', 'copilt-recommendations-for-woocommerce' ), $ctx['widget_configured'] ? __( 'yes', 'copilt-recommendations-for-woocommerce' ) : __( 'no', 'copilt-recommendations-for-woocommerce' ) ),
			sprintf( /* translators: %s: a status keyword such as "rendered" */ __( 'Storefront rendering status: %s', 'copilt-recommendations-for-woocommerce' ), str_replace( '_', ' ', $ctx['widget_storefront_status'] ) ),
		);
		$r['reco_state'] = 'concerned';
		$r['severity']   = 'warning';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Why are there no recommendations yet?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Guide me to the relevant Dashboard area.', 'copilt-recommendations-for-woocommerce' ),
			__( 'Is Copilt working correctly?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/**
	 * Round 4 (2026-07-30), the owner's core reported failure: "Why are
	 * there no recommendations yet?" must never fall through to the
	 * generic unsupported response again. Replaces the old, narrower
	 * response_trouble_no_recommendations() with a 10-branch diagnostic
	 * (A/B/D/E/F/G/H/J/K/L from this round's spec) that walks REAL signals
	 * in order and returns the first one that explains the gap -- never
	 * fabricated. Two named branches are deliberately NOT implemented as
	 * distinguishable branches, disclosed rather than faked:
	 *   - C ("products exist but none are eligible"): no field anywhere in
	 *     this codebase computes an "eligible product" count distinct from
	 *     the plain published-product count -- inventing one would violate
	 *     this round's own "never fabricate ... unavailable metrics" rule.
	 *   - I ("insufficient behavioral evidence" as its own branch,
	 *     distinct from F/G): the owner's own example response in the spec
	 *     ("Widget was seen 15 times, but no clicks...") IS branch G: this
	 *     round folds the "too little evidence" framing into F/G's honest
	 *     wording rather than inventing a separate volume threshold no
	 *     real product decision currently depends on.
	 * Branches F/G/H/J require real impression/click/order counts, which
	 * only exist on the Backend (get_reco_context() is deliberately
	 * local-only/cheap, per this file's own header comment) -- fetched
	 * lazily here, ONLY when this one specific question is asked, via
	 * AICC_Settings::get_recommendation_metrics_snapshot() (a short-cached
	 * wrapper, not a fresh network call on every Reco message).
	 */
	private function response_why_no_recommendations( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'troubleshooting';
		$r['title'] = __( 'Why recommendations may be missing', 'copilt-recommendations-for-woocommerce' );

		// Branch A: catalog not synchronized.
		if ( ! $ctx['products_synced'] ) {
			$r['message'] = __( 'Your product catalog has not been synced yet. Recommendations need a synced catalog before anything can be compared.', 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_diagnostic_card(
				__( 'No catalog has been synced yet.', 'copilt-recommendations-for-woocommerce' ),
				array( sprintf( /* translators: %s: yes or not yet */ __( 'Products synced: %s', 'copilt-recommendations-for-woocommerce' ), __( 'not yet', 'copilt-recommendations-for-woocommerce' ) ) ),
				__( 'Recommendations are generated from your synced catalog and order history - with no sync yet, there is nothing to compare.', 'copilt-recommendations-for-woocommerce' ),
				__( 'Run a product sync, then ask again.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['cta']    = array( 'label' => __( 'Sync Products', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot#aicc-operation-catalog' ) );
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
			$r['suggested_followups'] = $this->build_followups(
				__( 'What setup step is missing?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Is the Widget configured?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What is the first step to get started?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement']   = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		// Branch B: fewer than 2 published products.
		if ( (int) $ctx['product_count'] < 2 ) {
			$r['message'] = __( 'Recommendations need at least two published products to compare. Your catalog currently has fewer than that.', 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_diagnostic_card(
				__( 'Not enough published products exist to compare.', 'copilt-recommendations-for-woocommerce' ),
				array( sprintf( /* translators: %d: number of published products */ __( 'Published product count: %d', 'copilt-recommendations-for-woocommerce' ), (int) $ctx['product_count'] ) ),
				__( 'With 0 or 1 published products there is no second item to recommend alongside it.', 'copilt-recommendations-for-woocommerce' ),
				__( 'Publish more products, then ask again.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
			$r['suggested_followups'] = $this->build_followups(
				__( 'What is my next best action?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Is my catalog healthy?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		// Branch D: Widget not configured.
		if ( ! $ctx['widget_configured'] ) {
			$r['message'] = __( 'The Widget is not fully set up yet, so recommendations cannot appear anywhere. The setup checklist on the Dashboard shows the missing step.', 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_diagnostic_card(
				__( 'The Widget is not fully configured.', 'copilt-recommendations-for-woocommerce' ),
				array(
					sprintf( /* translators: %s: yes or no */ __( 'Store connected: %s', 'copilt-recommendations-for-woocommerce' ), $ctx['is_connected'] ? __( 'yes', 'copilt-recommendations-for-woocommerce' ) : __( 'no', 'copilt-recommendations-for-woocommerce' ) ),
					sprintf( /* translators: %s: on or off */ __( 'Tracking: %s', 'copilt-recommendations-for-woocommerce' ), $ctx['tracking_enabled'] ? __( 'on', 'copilt-recommendations-for-woocommerce' ) : __( 'off', 'copilt-recommendations-for-woocommerce' ) ),
				),
				__( 'Recommendations render through the Widget once the store is connected. Shopper statistics are optional and are not needed for the Widget to appear.', 'copilt-recommendations-for-woocommerce' ),
				__( 'Finish connecting your store.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['cta']    = array( 'label' => __( 'Open Dashboard', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot' ) );
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
			$r['suggested_followups'] = $this->build_followups(
				__( 'What setup step is missing?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Is the Widget configured?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Are there any blockers?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		// Branch E: storefront rendering not recently observed.
		if ( 'verified_recent' !== $ctx['widget_storefront_status'] ) {
			$r['message'] = __( 'Everything is configured, but I have not recently confirmed a real request from your storefront - if the Widget has never actually rendered, there is nothing for a shopper to see yet.', 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_diagnostic_card(
				__( 'Storefront rendering has not been recently confirmed.', 'copilt-recommendations-for-woocommerce' ),
				array( sprintf( /* translators: %s: a status keyword such as "rendered" */ __( 'Storefront status: %s', 'copilt-recommendations-for-woocommerce' ), str_replace( '_', ' ', $ctx['widget_storefront_status'] ) ) ),
				__( 'Configuration alone does not prove the Widget is actually showing on a real product page.', 'copilt-recommendations-for-woocommerce' ),
				__( 'Visit a real product page on your live storefront, then ask again.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'info';
			$r['suggested_followups'] = $this->build_followups(
				__( 'Is the Widget really appearing in my store?', 'copilt-recommendations-for-woocommerce' ),
				__( 'How fresh is the data?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Are there any blockers?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		// WordPress.org profile: the local diagnostic branches above all passed. The next part is figures from the hosted service: said plainly, not requested.
		if ( ! $this->service_reads_available() ) {
			$r['message'] = __( 'Your local setup looks complete: the catalog is synced and the widget is configured.', 'copilt-recommendations-for-woocommerce' ) . ' ' . $this->service_needed_line();
			$r['card']    = $this->build_diagnostic_card(
				__( 'Local setup is complete; impression and click figures need the Copilt service.', 'copilt-recommendations-for-woocommerce' ),
				array(
					sprintf( /* translators: %s: yes or not yet */ __( 'Products synced: %s', 'copilt-recommendations-for-woocommerce' ), __( 'yes', 'copilt-recommendations-for-woocommerce' ) ),
					sprintf( /* translators: %s: yes or no */ __( 'Widget configured: %s', 'copilt-recommendations-for-woocommerce' ), __( 'yes', 'copilt-recommendations-for-woocommerce' ) ),
				),
				__( 'Impressions, clicks and orders are counted by the hosted service.', 'copilt-recommendations-for-woocommerce' ),
				__( 'Connect the store with an active plan to see them.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'info';
			$r['suggested_followups'] = $this->build_followups(
				__( 'What setup step is missing?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Is the Widget configured?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		// Branches F/G/H/J/K/L: real impression/click/order counts, fetched
		// lazily and only for this one question (see method doc-comment).
		$summary = AICC_Settings::get_recommendation_metrics_snapshot();
		$status  = is_array( $summary ) ? ( $summary['status'] ?? '' ) : '';

		// Branch K: a real backend/auth problem -- distinct from "no data yet."
		if ( in_array( $status, array( 'error', 'http_error' ), true ) ) {
			$r['message'] = __( 'Everything looks configured on your end, but I could not reach the recommendation backend just now to check impression and click data. This looks like a connection or authentication issue, not necessarily a problem with your store setup.', 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_diagnostic_card(
				__( 'Could not retrieve recommendation activity data.', 'copilt-recommendations-for-woocommerce' ),
				array( sprintf( /* translators: %s: an HTTP status or "connection error" */ __( 'Backend response: %s', 'copilt-recommendations-for-woocommerce' ), 'http_error' === $status ? sprintf( 'HTTP %d', (int) ( $summary['code'] ?? 0 ) ) : __( 'connection error', 'copilt-recommendations-for-woocommerce' ) ) ),
				__( 'I cannot confirm impressions, clicks, or orders while this backend call is failing.', 'copilt-recommendations-for-woocommerce' ),
				__( 'Try again shortly. If this persists, check the Store Status card for a specific error.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
			$r['suggested_followups'] = $this->technical_failure_followups();
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		// Branch L: state genuinely unavailable -- cannot diagnose further
		// safely (defensive: is_connected true locally but the backend
		// call itself reports 'unconfigured', a real inconsistency rather
		// than a normal state).
		if ( 'ok' !== $status ) {
			$r['message'] = __( "I've confirmed your store's local setup looks complete, but I can't currently retrieve recommendation activity data to check further. I do not want to guess at a reason without real evidence.", 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_diagnostic_card(
				__( 'Local setup is complete; activity data is unavailable right now.', 'copilt-recommendations-for-woocommerce' ),
				array(
					sprintf( /* translators: %s: yes or not yet */ __( 'Products synced: %s', 'copilt-recommendations-for-woocommerce' ), __( 'yes', 'copilt-recommendations-for-woocommerce' ) ),
					sprintf( /* translators: %s: yes or no */ __( 'Widget configured: %s', 'copilt-recommendations-for-woocommerce' ), __( 'yes', 'copilt-recommendations-for-woocommerce' ) ),
				),
				__( 'This is a genuine gap in what I can check right now, not a conclusion.', 'copilt-recommendations-for-woocommerce' ),
				__( 'Check the Dashboard directly, or try asking again shortly.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'info';
			$r['suggested_followups'] = $this->technical_failure_followups();
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		$d                 = $summary['data'];
		$impressions       = (int) ( $d['impressions_count'] ?? 0 );
		$clicks            = (int) ( $d['clicks_count'] ?? 0 );
		$attributed_orders = $this->get_attributed_orders_count( $d );

		// Branch F: technically available, but zero impressions recorded.
		if ( 0 === $impressions ) {
			$r['message'] = __( 'Your store is fully set up and the Widget has recently rendered, but no recommendation impressions have been recorded yet in this period.', 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_funnel_card(
				$impressions, $clicks, $attributed_orders,
				__( 'No impressions yet: this is often just a matter of traffic volume so far.', 'copilt-recommendations-for-woocommerce' ),
				__( 'Give it more time, or check Widget placement to confirm it is somewhere shoppers actually look.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'info';
			$r['suggested_followups'] = $this->build_followups(
				__( 'Is the Widget visible?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I improve first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement']   = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		// Branch G: impressions exist, zero clicks.
		if ( 0 === $clicks ) {
			$r['message'] = sprintf(
				/* translators: %s: impression count */
				__( 'Recommendations are active, but shopper response is still limited: your Widget was seen %s time(s), with no recommendation clicks recorded yet in this period.', 'copilt-recommendations-for-woocommerce' ),
				number_format_i18n( $impressions )
			);
			$r['card'] = $this->build_funnel_card(
				$impressions, $clicks, $attributed_orders,
				__( 'Seen, but not yet clicked - often early traffic volume, or a placement that is visible but not drawing attention.', 'copilt-recommendations-for-woocommerce' ),
				__( 'Review Widget placement and continue collecting real storefront activity.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'info';
			$r['suggested_followups'] = $this->build_followups(
				__( 'Show me the relevant metrics.', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I improve first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Is the Widget visible?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement']   = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		// Branch H0: clicks exist, but attribution has never been
		// calculated for this store yet -- genuinely different from Branch
		// H below (attribution HAS run and found zero). Final pre-commit
		// release-truth correction: this case used to silently coerce to
		// 0 and fall into Branch H, telling the merchant "no attributed
		// orders" when the true state was "not measured yet."
		if ( null === $attributed_orders ) {
			$r['message'] = sprintf(
				/* translators: %s: click count */
				__( 'Shoppers are clicking recommendations (%s this period), but attribution has not been calculated for your store yet, so I cannot tell you how many of those clicks led to an order.', 'copilt-recommendations-for-woocommerce' ),
				number_format_i18n( $clicks )
			);
			$r['card'] = $this->build_funnel_card(
				$impressions, $clicks, $attributed_orders,
				__( 'Attribution has not run yet for this store.', 'copilt-recommendations-for-woocommerce' ),
				__( 'Attribution normally runs automatically as orders come in. Check back after your next few orders sync.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'info';
			$r['suggested_followups'] = $this->build_followups(
				__( 'Explain associated orders.', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I improve first?', 'copilt-recommendations-for-woocommerce' ),
				__( "What's performing well?", 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement']   = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		// Branch H: attribution has run, but found zero attributed orders.
		if ( 0 === $attributed_orders ) {
			$r['message'] = sprintf(
				/* translators: %s: click count */
				__( 'Shoppers are clicking recommendations (%s this period), but no attributed orders have been recorded yet.', 'copilt-recommendations-for-woocommerce' ),
				number_format_i18n( $clicks )
			);
			$r['card'] = $this->build_funnel_card(
				$impressions, $clicks, $attributed_orders,
				__( 'Clicked, but not yet converted. This can simply mean too little time or volume has passed to see a resulting order.', 'copilt-recommendations-for-woocommerce' ),
				__( 'Keep monitoring: this is a normal early-stage funnel gap, not necessarily a problem.', 'copilt-recommendations-for-woocommerce' )
			);
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'info';
			$r['suggested_followups'] = $this->build_followups(
				__( 'Explain associated orders.', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I improve first?', 'copilt-recommendations-for-woocommerce' ),
				__( "What's performing well?", 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement']   = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		// Branch J: full funnel shows real activity end-to-end -- the
		// question's premise ("there are no recommendations") does not
		// match what can actually be checked. Handled honestly rather than
		// assuming the premise is correct just because the intent matched.
		// $attributed_orders is guaranteed a real positive int here (both
		// the null and zero cases returned above).
		$r['message'] = sprintf(
			/* translators: 1: impression count, 2: click count, 3: attributed order count */
			__( 'Based on what I can check, recommendations do appear to be active and working end-to-end this period: %1$s impressions, %2$s clicks, %3$s attributed orders. If you are not seeing them somewhere specific, tell me where and I can help narrow it down.', 'copilt-recommendations-for-woocommerce' ),
			number_format_i18n( $impressions ), number_format_i18n( $clicks ), number_format_i18n( $attributed_orders )
		);
		$r['card'] = $this->build_funnel_card(
			$impressions, $clicks, $attributed_orders,
			__( 'All three funnel stages show real activity.', 'copilt-recommendations-for-woocommerce' ),
			__( 'Nothing to fix here based on what I can check - if something still looks wrong in one specific place, that is worth a closer look there.', 'copilt-recommendations-for-woocommerce' )
		);
		$r['reco_state'] = 'neutral';
		$r['severity']   = 'success';
		$r['suggested_followups'] = $this->build_followups(
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What did you learn about my shoppers?', 'copilt-recommendations-for-woocommerce' ),
			__( "What's performing well?", 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement']   = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	private function build_diagnostic_card( $situation, array $evidence, $likely_reason, $next_step ) {
		return array(
			'type'          => 'diagnostic',
			'situation'     => $situation,
			'evidence'      => $evidence,
			'likely_reason' => $likely_reason,
			'next_step'     => $next_step,
		);
	}

	/**
	 * Final pre-commit release-truth correction: every funnel/outcome
	 * response in this class used to read `orders_count` (the store's
	 * TOTAL completed orders, always present) and label it "Attributed
	 * orders" -- a real mislabeling, the same release-truth class as the
	 * AI Revenue Share defect already fixed elsewhere this stage. The
	 * Backend's dashboard-summary payload carries a separate, correct
	 * `attributed_orders_count` field (nullable -- null when attribution
	 * has never run for this store, matching the same never-measured-vs-
	 * real-zero distinction already fixed dashboard-side). This is the one
	 * place that field is read, so every caller below sees the same
	 * int|null contract instead of each re-deriving it.
	 */
	private function get_attributed_orders_count( array $d ) {
		if ( ! array_key_exists( 'attributed_orders_count', $d ) || null === $d['attributed_orders_count'] ) {
			return null;
		}
		return (int) $d['attributed_orders_count'];
	}

	private function build_funnel_card( $impressions, $clicks, $orders, $interpretation, $next_step ) {
		return array(
			'type'   => 'funnel',
			'stages' => array(
				array( 'label' => __( 'Impressions', 'copilt-recommendations-for-woocommerce' ), 'value' => (int) $impressions ),
				array( 'label' => __( 'Clicks', 'copilt-recommendations-for-woocommerce' ), 'value' => (int) $clicks ),
				array(
					'label' => __( 'Attributed orders', 'copilt-recommendations-for-woocommerce' ),
					'value' => null === $orders ? __( 'Not yet measured', 'copilt-recommendations-for-woocommerce' ) : (int) $orders,
				),
			),
			'interpretation' => $interpretation,
			'next_step'      => $next_step,
			'caveat'         => __( 'Current period only (last 30 days) - not a revenue or confidence figure.', 'copilt-recommendations-for-woocommerce' ),
		);
	}

	/**
	 * Round 4 (2026-07-30): "Are recommendations active?" is a genuinely
	 * different question from "why are there none" -- a neutral status
	 * check, not a diagnostic. Reuses build_status_card() (the same real
	 * checklist response_status_check() already shows) rather than a new,
	 * near-duplicate schema.
	 */
	private function response_recommendations_active( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'status';
		$r['title'] = __( 'Recommendation status', 'copilt-recommendations-for-woocommerce' );

		if ( ! $ctx['widget_configured'] ) {
			$r['message'] = __( 'Not yet: the Widget is not fully set up, so recommendations cannot be active. The setup checklist on the Dashboard shows the missing step.', 'copilt-recommendations-for-woocommerce' );
			$r['cta']     = array( 'label' => __( 'Open Dashboard', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot' ) );
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
			$r['suggested_followups'] = $this->build_followups(
				__( 'What setup step is missing?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Is the Widget configured?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What is my next best action?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		$is_recent = 'verified_recent' === $ctx['widget_storefront_status'];
		$r['message'] = $is_recent
			? sprintf( /* translators: %s: human-readable time since last verification */ __( 'Yes, last confirmed rendering %s ago.', 'copilt-recommendations-for-woocommerce' ), human_time_diff( $ctx['widget_verified_at'], time() ) )
			: __( 'Configured, but not recently confirmed rendering on your live storefront.', 'copilt-recommendations-for-woocommerce' );
		$r['card']       = $this->build_status_card( $ctx );
		$r['reco_state'] = $is_recent ? 'neutral' : 'concerned';
		$r['severity']   = $is_recent ? 'success' : 'info';
		$r['suggested_followups'] = $this->build_followups(
			__( 'How broad is recommendation coverage?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I improve first?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Why are there no recommendations yet?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement']   = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/**
	 * Round 4 (2026-07-30): neutral/informational "how is performance
	 * doing" questions -- reuses the same lazily-fetched, short-cached
	 * metrics snapshot as response_why_no_recommendations() (never a
	 * second, separate fresh network call for the same data).
	 */
	private function response_performance_funnel( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'status';
		$r['title'] = __( 'Recommendation performance', 'copilt-recommendations-for-woocommerce' );

		if ( ! $ctx['is_connected'] ) {
			$r['message'] = __( 'Connect your store first - performance metrics need a connected store and real storefront activity.', 'copilt-recommendations-for-woocommerce' );
			$r['cta']     = array( 'label' => __( 'Open Dashboard', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot' ) );
			$r['reco_state'] = 'concerned';
			$r['suggested_followups'] = $this->build_followups(
				__( 'What is the first step to get started?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What should I do first?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		$summary = AICC_Settings::get_recommendation_metrics_snapshot();
		$status  = is_array( $summary ) ? ( $summary['status'] ?? '' ) : '';

		if ( 'ok' !== $status ) {
			$r['message'] = __( 'I could not retrieve performance data just now. This looks like a temporary backend connection issue, not a store problem.', 'copilt-recommendations-for-woocommerce' );
			$r['card']    = $this->build_technical_failure_card( __( 'Performance metrics', 'copilt-recommendations-for-woocommerce' ) );
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
			$r['suggested_followups'] = $this->technical_failure_followups();
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		$d                 = $summary['data'];
		$impressions       = (int) ( $d['impressions_count'] ?? 0 );
		$clicks            = (int) ( $d['clicks_count'] ?? 0 );
		$attributed_orders = $this->get_attributed_orders_count( $d );

		// Final pre-commit release-truth correction: this unconditionally
		// claimed "$N attributed orders" using the total-orders field,
		// even when attribution had never run (would have shown "0
		// attributed orders" instead of disclosing that it isn't measured
		// yet). Branches on the same null/real-value distinction the rest
		// of this class now uses.
		$r['message'] = null === $attributed_orders
			? sprintf(
				/* translators: 1: impression count, 2: click count */
				__( 'This period: %1$s impressions, %2$s clicks. Attribution has not been calculated for your store yet, so attributed-order data is not available.', 'copilt-recommendations-for-woocommerce' ),
				number_format_i18n( $impressions ), number_format_i18n( $clicks )
			)
			: sprintf(
				/* translators: 1: impression count, 2: click count, 3: attributed order count */
				__( 'This period: %1$s impressions, %2$s clicks, %3$s attributed orders.', 'copilt-recommendations-for-woocommerce' ),
				number_format_i18n( $impressions ), number_format_i18n( $clicks ), number_format_i18n( $attributed_orders )
			);
		$r['card'] = $this->build_funnel_card(
			$impressions, $clicks, $attributed_orders,
			$this->interpret_funnel( $impressions, $clicks, $attributed_orders ),
			__( 'Ask "why are there no recommendations yet?" for a deeper, step-by-step diagnosis.', 'copilt-recommendations-for-woocommerce' )
		);
		$r['reco_state'] = 'neutral';
		$r['suggested_followups'] = $this->build_followups(
			__( 'What does click rate mean?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I improve first?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Why are there no recommendations yet?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement']   = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	private function interpret_funnel( $impressions, $clicks, $orders ) {
		if ( 0 === $impressions ) {
			return __( 'No impressions recorded yet this period.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( 0 === $clicks ) {
			return __( 'Seen, but not yet clicked.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( null === $orders ) {
			return __( 'Clicked, but attribution has not been calculated for your store yet.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( 0 === $orders ) {
			return __( 'Clicked, but not yet converted to an order.', 'copilt-recommendations-for-woocommerce' );
		}
		return __( 'All three funnel stages show real activity this period.', 'copilt-recommendations-for-woocommerce' );
	}

	/**
	 * Ask Reco Metric Picker + Merchant-Specific Explanation round
	 * (2026-08-29): the operator's own real product contract replacing this
	 * intent's PRIOR behavior (a hand-authored, Reco-only definition,
	 * independently maintained from the Dashboard's own tooltip wording --
	 * exactly the "two independently-authored lists that can drift"
	 * anti-pattern this round's own spec explicitly names). Three real
	 * entry points, in priority order:
	 *
	 *   1. A validated metric-picker selection ($metric_key non-empty --
	 *      see ajax_ask_response(), which already rejects anything not a
	 *      real AICC_Settings::metric_registry() key before this method
	 *      ever sees it) -- answers that exact metric directly. Takes
	 *      priority over any keyword matching below since the chip's own
	 *      localized label (e.g. "AI Revenue Share") may not itself
	 *      contain any keyword classify_intent() would recognize.
	 *   2. A question that already NAMES a specific metric (e.g. "What
	 *      does click rate mean?", "Explain assisted orders.") -- answers
	 *      immediately, preserving this already-tested, already-working
	 *      shortcut rather than forcing every such question through the
	 *      picker. Genuinely more precise than the OLD code here: "assisted
	 *      revenue" (a currency figure) and "revenue share" used to share
	 *      ONE conflated "Attribution rate" explanation -- they are two
	 *      distinct registry metrics (attributed_revenue vs.
	 *      attribution_rate) and are now routed to their own correct entry.
	 *   3. The truly generic ask ("Explain this metric.", "הסבר את המדד",
	 *      or bare "attribution" with no specific figure named) -- the
	 *      operator's own explicit requirement: Reco "must NOT... guess
	 *      which metric is intended" -- shows the guided picker instead.
	 *
	 * Every real answer (paths 1 and 2) is built by response_metric_detail()
	 * from the SAME canonical registry/resolver the Dashboard's own KPI
	 * cards use -- never a second, independently-worded definition.
	 */
	private function response_metric_explanation( array $ctx, $question, $metric_key = '' ) {
		if ( '' !== $metric_key ) {
			return $this->response_metric_detail( $metric_key, $ctx );
		}

		$q = mb_strtolower( (string) $question );

		if ( $this->contains_any( $q, array( 'click rate', 'ctr' ) ) ) {
			return $this->response_metric_detail( 'ctr', $ctx );
		}
		if ( $this->contains_any( $q, array( 'revenue share' ) ) ) {
			return $this->response_metric_detail( 'attribution_rate', $ctx );
		}
		if ( $this->contains_any( $q, array( 'assisted revenue', 'associated revenue' ) ) ) {
			return $this->response_metric_detail( 'attributed_revenue', $ctx );
		}
		if ( $this->contains_any( $q, array( 'assisted order', 'associated order' ) ) ) {
			return $this->response_metric_detail( 'attributed_orders_count', $ctx );
		}

		return $this->response_metric_picker( $ctx );
	}

	/**
	 * Step 1 of the guided "Explain a metric" flow: every metric in
	 * AICC_Settings::metric_registry() (the SAME registry the Dashboard's
	 * own KPI cards read label/tooltip from), grouped by the Dashboard
	 * section it belongs to, rendered as real clickable chips (reco.js's
	 * 'metric_picker' card type -- the same underlying chip mechanism as
	 * the capability explorer's own examples, per this round's own spec
	 * section 14). Each option carries its own stable `key` -- never an
	 * internal ID string rendered to the merchant, only used server-side
	 * on the next turn (see ajax_ask_response()'s `metric_key` handling).
	 */
	private function response_metric_picker( array $ctx ) {
		$r = $this->base_response();
		$r['type']    = 'explanation';
		$r['title']   = __( 'Explain a metric', 'copilt-recommendations-for-woocommerce' );
		$r['message'] = __( 'Sure. Which metric would you like me to explain?', 'copilt-recommendations-for-woocommerce' );

		// Reuses the EXACT same section-title strings already translated
		// for render_performance_section()'s section headings,
		// render_catalog_quality_inline()'s own "Catalog Quality" <h3>, the
		// Hero's own "Technical Readiness" label, and render_momentum_
		// inline()'s own "Momentum" <h3> -- never a fresh, second Hebrew
		// translation of the same concept.
		$section_labels = array(
			'widget_engagement'   => __( 'Widget Engagement', 'copilt-recommendations-for-woocommerce' ),
			'revenue_impact'      => __( 'Revenue Impact', 'copilt-recommendations-for-woocommerce' ),
			'shopping_impact'     => __( 'Shopping Impact', 'copilt-recommendations-for-woocommerce' ),
			'catalog_quality'     => __( 'Catalog Quality', 'copilt-recommendations-for-woocommerce' ),
			'technical_readiness' => __( 'Technical Readiness', 'copilt-recommendations-for-woocommerce' ),
			'momentum'            => __( 'Momentum', 'copilt-recommendations-for-woocommerce' ),
		);

		// Git closure round (independent-review finding, Dashboard/Reco
		// inventory parity): Momentum's 3 metrics only exist on a Dashboard
		// where the feature itself is on -- the picker must match, not
		// offer to explain something this merchant's own Dashboard doesn't
		// show at all.
		$momentum_enabled = AICC_Settings::is_momentum_enabled();

		$groups = array();
		foreach ( AICC_Settings::metric_registry() as $key => $meta ) {
			$section = $meta['section'];
			if ( 'momentum' === $section && ! $momentum_enabled ) {
				continue;
			}
			if ( ! isset( $groups[ $section ] ) ) {
				$groups[ $section ] = array(
					'label'   => $section_labels[ $section ] ?? $section,
					'options' => array(),
				);
			}
			$groups[ $section ]['options'][] = array( 'key' => $key, 'label' => $meta['label'] );
		}

		// Deterministic display order (registry insertion order is
		// per-metric, not per-section) -- matches the Dashboard's own
		// top-to-bottom section order: Technical Readiness (Hero, always
		// first on the page), Widget Engagement, Revenue Impact, Shopping
		// Impact, Catalog Quality, Momentum (renders last, and only when
		// enabled).
		$ordered_groups = array();
		foreach ( array( 'technical_readiness', 'widget_engagement', 'revenue_impact', 'shopping_impact', 'catalog_quality', 'momentum' ) as $section ) {
			if ( isset( $groups[ $section ] ) ) {
				$ordered_groups[] = $groups[ $section ];
			}
		}

		$r['card'] = array(
			'type'   => 'metric_picker',
			'groups' => $ordered_groups,
		);
		$r['reco_state'] = 'neutral';
		// Same convention as response_capability_explorer()'s own equivalent
		// multi-chip picker card: real suggested_followups alongside the
		// card's own internal chips, so a merchant who doesn't want to pick
		// a metric right now still has a real way forward -- never a dead
		// end (this codebase's own "every response carries exactly 3
		// non-empty chips" contract, enforced by
		// tests/reco/run_reco_chip_validation_tests.php, applies uniformly
		// to every intent, including this one).
		$r['suggested_followups'] = $this->build_followups(
			__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Show me my recommendation performance.', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I improve first?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/**
	 * Step 2: the merchant-specific explanation for one real, registered
	 * metric -- definition from AICC_Settings::metric_registry() (the SAME
	 * tooltip the Dashboard's own "?" icon shows for this metric), current
	 * value from AICC_Settings::resolve_metric_display()/
	 * resolve_catalog_maturity_display() (the SAME resolver logic the
	 * Dashboard's own KPI cards use -- "Required invariant: DASHBOARD VALUE
	 * == ASK RECO VALUE," this round's own spec section 7). Never
	 * recomputes a value independently.
	 */
	private function response_metric_detail( $key, array $ctx ) {
		$registry = AICC_Settings::metric_registry();
		if ( ! isset( $registry[ $key ] ) ) {
			// Unreachable in practice (ajax_ask_response() already validates
			// $metric_key against this same registry, and the keyword
			// branches above only ever pass a real key) -- the safe
			// fallback is the always-answerable picker, never a raw error.
			return $this->response_metric_picker( $ctx );
		}
		$meta = $registry[ $key ];

		$service_ok = $this->service_reads_available();
		if ( ! $service_ok && 'technical_readiness' !== $key ) {
			// WordPress.org profile: the definition above is local; the current value is the service's figure and is not requested.
			$resolved = array( 'available' => false, 'display' => '', 'reason' => 'service_inactive' );
		} elseif ( 'catalog_maturity' === $key ) {
			$resolved = AICC_Settings::resolve_catalog_maturity_display( AICC_Settings::get_catalog_quality_snapshot() );
		} elseif ( 'technical_readiness' === $key && ! $service_ok ) {
			// Technical Readiness is a local four-term sum: computed from this site's own state, no snapshot.
			$resolved = AICC_Settings::resolve_technical_readiness_display( $ctx, array() );
		} elseif ( 'technical_readiness' === $key ) {
			// Git closure round: the only metric resolved from $ctx (already-
			// cheap local reads, see get_reco_context()) PLUS the same cached
			// $metrics_data every other metric here also reads -- never a
			// second, independent Backend call.
			$snapshot = AICC_Settings::get_recommendation_metrics_snapshot();
			$data     = ( is_array( $snapshot ) && 'ok' === ( $snapshot['status'] ?? '' ) ) ? $snapshot['data'] : array();
			$resolved = AICC_Settings::resolve_technical_readiness_display( $ctx, $data );
		} elseif ( 0 === strpos( $key, 'momentum_' ) ) {
			$resolved = AICC_Settings::resolve_momentum_metric_display( $key, AICC_Settings::get_momentum_snapshot() );
		} else {
			$snapshot = AICC_Settings::get_recommendation_metrics_snapshot();
			$data     = ( is_array( $snapshot ) && 'ok' === ( $snapshot['status'] ?? '' ) ) ? $snapshot['data'] : array();
			$resolved = AICC_Settings::resolve_metric_display( $key, $data );
		}

		$current_value_sentence = $resolved['available']
			? sprintf(
				/* translators: 1: metric label (e.g. "AI Revenue Share"), 2: the current formatted value (e.g. "5.7%") */
				__( 'Your current %1$s is %2$s.', 'copilt-recommendations-for-woocommerce' ),
				$meta['label'],
				$resolved['display']
			)
			: $this->metric_unavailable_sentence( $meta['label'], $resolved['reason'] );

		$r = $this->base_response();
		$r['type']    = 'explanation';
		$r['title']   = $meta['label'];
		// No separate intro line here (unlike the old "Here's what that
		// means:") -- the title already identifies this as that metric's
		// explanation, and the card below carries the definition + value,
		// matching the operator's own 3-line example format exactly
		// (name / definition / current value) without a redundant 4th line.
		$r['message'] = '';
		$r['card']    = array(
			'type'          => 'metric',
			'name'          => $meta['label'],
			'meaning'       => $meta['tooltip'],
			'current_value' => $current_value_sentence,
		);
		$r['reco_state'] = 'neutral';
		$r['suggested_followups'] = $this->build_followups(
			// Deliberately the SAME already-tested, already-verified-
			// working "Explain this metric." string (not "Explain another
			// metric.") -- $metric_key is empty on this fresh submission,
			// so it correctly falls through response_metric_explanation()'s
			// own keyword checks to response_metric_picker() again, exactly
			// like the original capability-card chip. A freshly-invented
			// phrase here would need its own new classify_intent() keyword
			// coverage to avoid becoming a new dead chip -- reusing this
			// exact proven phrase needs none.
			__( 'Explain this metric.', 'copilt-recommendations-for-woocommerce' ),
			__( 'How reliable is this insight?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What should I improve first?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $meta['label'] . '. ' . $meta['tooltip'] . ' ' . $current_value_sentence;
		return $r;
	}

	/**
	 * Merchant-truth sentence for an unavailable metric value -- preserves
	 * this codebase's existing, established truth contract (never silently
	 * convert "unknown"/"not currently measurable" into a fabricated 0,
	 * never hide a real prior nonzero result) rather than inventing a new
	 * one for this round. $reason is the stable, non-translatable code
	 * resolve_metric_display()/resolve_catalog_maturity_display() already
	 * returns -- this is the ONE place that turns it into real copy.
	 */
	private function metric_unavailable_sentence( $label, $reason ) {
		switch ( $reason ) {
			case 'service_inactive':
				/* translators: %s: metric label */
				return sprintf( __( 'A current %s value comes from the hosted Copilt service, which needs a connected store with an active plan. Nothing was requested.', 'copilt-recommendations-for-woocommerce' ), $label );
			case 'attribution_not_run_yet':
				/* translators: %s: metric label */
				return sprintf( __( 'Attribution has not been calculated for your store yet, so a current %s value is not available.', 'copilt-recommendations-for-woocommerce' ), $label );
			case 'no_revenue_yet_this_period':
				/* translators: %s: metric label */
				return sprintf( __( 'There has been no revenue yet this period to calculate %s from.', 'copilt-recommendations-for-woocommerce' ), $label );
			case 'no_impressions_yet':
				/* translators: %s: metric label */
				return sprintf( __( 'There have been no recommendation views yet this period to calculate %s from.', 'copilt-recommendations-for-woocommerce' ), $label );
			case 'not_collecting_no_consent':
				/* translators: %s: metric label */
				return sprintf( __( 'A current %s value is not collecting right now - no consent-management tool was detected.', 'copilt-recommendations-for-woocommerce' ), $label );
			case 'not_collecting_paused':
				/* translators: %s: metric label */
				return sprintf( __( 'A current %s value is not collecting right now - tracking is currently paused.', 'copilt-recommendations-for-woocommerce' ), $label );
			case 'catalog_scan_running':
				/* translators: %s: metric label */
				return sprintf( __( 'Your catalog scan is still running, so a current %s value is not available yet.', 'copilt-recommendations-for-woocommerce' ), $label );
			case 'momentum_no_order_history':
				/* translators: %s: metric label */
				return sprintf( __( 'Momentum needs at least a few weeks of order history before a current %s value is available.', 'copilt-recommendations-for-woocommerce' ), $label );
			case 'momentum_unavailable':
				/* translators: %s: metric label */
				return sprintf( __( 'Momentum can\'t be loaded right now, so a current %s value is not available.', 'copilt-recommendations-for-woocommerce' ), $label );
			default:
				/* translators: %s: metric label */
				return sprintf( __( 'A current %s value is not available right now.', 'copilt-recommendations-for-woocommerce' ), $label );
		}
	}

	private function response_trouble_sync( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'troubleshooting';
		$r['title'] = __( 'Product sync', 'copilt-recommendations-for-woocommerce' );
		$r['message'] = $ctx['products_synced']
			? __( 'A sync has completed successfully before. If a more recent sync failed, check for an error notice at the top of the Dashboard after running Sync Products again.', 'copilt-recommendations-for-woocommerce' )
			: __( 'No successful product sync has been recorded yet.', 'copilt-recommendations-for-woocommerce' );
		$r['cta'] = array( 'label' => __( 'Open Sync Products', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot#aicc-operation-catalog' ) );
		$r['evidence'] = array( sprintf( /* translators: %d: number of published products */ __( 'Published product count: %d', 'copilt-recommendations-for-woocommerce' ), (int) $ctx['product_count'] ) );
		$r['reco_state'] = 'concerned';
		$r['severity']   = 'warning';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Is my catalog healthy?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Guide me to the relevant Dashboard area.', 'copilt-recommendations-for-woocommerce' ),
			__( 'Are there any blockers?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	private function response_trouble_connection( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'troubleshooting';
		$r['title'] = __( 'Connection status', 'copilt-recommendations-for-woocommerce' );
		$r['message'] = $ctx['is_connected']
			? __( 'Your store shows as connected right now. If something still looks wrong, check the Store Status card for a specific error message.', 'copilt-recommendations-for-woocommerce' )
			: __( 'Your store is not currently connected.', 'copilt-recommendations-for-woocommerce' );
		$r['cta'] = array( 'label' => __( 'Open Dashboard', 'copilt-recommendations-for-woocommerce' ), 'url' => admin_url( 'admin.php?page=ai-commerce-copilot' ) );
		$r['evidence'] = array( sprintf( /* translators: %s: yes or no */ __( 'Connected: %s', 'copilt-recommendations-for-woocommerce' ), $ctx['is_connected'] ? __( 'yes', 'copilt-recommendations-for-woocommerce' ) : __( 'no', 'copilt-recommendations-for-woocommerce' ) ) );
		$r['reco_state'] = $ctx['is_connected'] ? 'neutral' : 'concerned';
		$r['severity']   = $ctx['is_connected'] ? 'info' : 'warning';
		$r['suggested_followups'] = $this->build_followups(
			__( 'Is Copilt working correctly?', 'copilt-recommendations-for-woocommerce' ),
			__( 'What is my next best action?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Are there any blockers?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	private function response_trouble_general( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'troubleshooting';
		$r['title'] = __( "Let's narrow this down", 'copilt-recommendations-for-woocommerce' );
		$r['message'] = __( 'Could you tell me more specifically what seems wrong - the Widget, recommendations, product sync, or the store connection?', 'copilt-recommendations-for-woocommerce' );
		$r['reco_state'] = 'concerned';
		$r['suggested_followups'] = array( __( 'Why is the Widget not appearing?', 'copilt-recommendations-for-woocommerce' ), __( 'Why are there no recommendations yet?', 'copilt-recommendations-for-woocommerce' ), __( 'Is the Backend connected?', 'copilt-recommendations-for-woocommerce' ) );
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/**
	 * Round 4 (2026-07-30): "Reco must not answer core product questions
	 * with 'I can't answer that yet'." With why_no_recommendations and the
	 * other round-4 intents now catching the real core questions that used
	 * to fall through to here, this response is honestly reserved for
	 * genuinely out-of-scope asks (e.g. general chit-chat) -- softened
	 * from a flat "I can't" to a specific, non-discouraging statement of
	 * scope, still followed by concrete things Reco CAN do (never just a
	 * dead end).
	 */
	private function response_unsupported( array $ctx ) {
		$r = $this->base_response();
		$r['type']  = 'unsupported';
		$r['title'] = __( "That's outside what I can check", 'copilt-recommendations-for-woocommerce' );
		$r['message'] = __( "I'm built specifically for questions about your store's connection, catalog, Widget, and recommendations - not general topics. Here's what I can help with right now:", 'copilt-recommendations-for-woocommerce' );
		// Stage 1B-R2L Ask Reco final closure (AR1 review finding,
		// IMPORTANT): the message above has always promised "Here's what
		// I can help with right now" but never actually attached the
		// capability card that shows it -- unlike response_capability_
		// explorer() (the intent this method's own copy is clearly meant
		// to echo), which does. A merchant hitting an unsupported
		// question got only 3 generic follow-up chips, not the full
		// capability picture the copy itself claims. Fixed by attaching
		// the same real card response_capability_explorer() uses.
		$r['card']    = $this->build_capability_card();
		$r['reco_state'] = 'neutral';
		// Also switched from a raw array literal to build_followups()'s
		// deepen/act/pivot convention (AR1 MINOR finding) -- every other
		// response method in this file uses it, and it's what reco.js's
		// own chip-role handling (pivot rotation on repeated responses)
		// assumes.
		$r['suggested_followups'] = $this->build_followups(
			__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Is Copilt working?', 'copilt-recommendations-for-woocommerce' ),
			__( 'Why are there no recommendations yet?', 'copilt-recommendations-for-woocommerce' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	// ===========================================================================
	// RFC's original PR3 -- Trend Intelligence Ask Reco intents (2026-08-06).
	// See docs/trend-intelligence-integration-rfc.md (Backend PR2.5 worktree,
	// read-only reference) for the full design; this section implements the
	// Plugin-side slice only -- every fact this section surfaces comes from
	// AICC_Settings' new Trend Intelligence fetch functions (which call ONLY
	// the AICC Backend's own PR2.5 API, never TrendPulse directly), and every
	// TrendPulse-originated value is re-expressed here in this codebase's own
	// vocabulary (trend_score / trajectory / signal strength / dominant
	// source) -- the name "TrendPulse" itself never appears anywhere below,
	// matching the Backend API's own module docstring precedent.
	//
	// Language handling: this whole feature is a deliberate, narrow, disclosed
	// exception to this class's usual pure-gettext i18n (see this file's own
	// class docblock) -- gettext is tied to the WordPress SITE locale, not to
	// which language a merchant happens to type in on a given turn, which is
	// exactly what the task's own "use natural Hebrew when the merchant is
	// speaking Hebrew, natural English when speaking English" rule requires.
	// detect_question_language()/t_lang() below implement a small, self-
	// contained per-message bilingual pair mechanism used ONLY by the
	// response_market_trend_*() methods -- no other existing Reco response is
	// touched or altered by this addition.
	// ===========================================================================

	/** Hebrew Unicode block (U+0590-U+05FF) presence -- same detection range already used elsewhere in this file's own Hebrew-normalization pass in classify_intent(). */
	private function detect_question_language( $question ) {
		return preg_match( '/[\x{0590}-\x{05FF}]/u', (string) $question ) ? 'he' : 'en';
	}

	/** Bilingual-pair helper: bypasses gettext entirely (see this section's own doc-comment above for why) -- used only for Trend Intelligence merchant-facing strings. */
	private function t_lang( $lang, $en, $he ) {
		return 'he' === $lang ? $he : $en;
	}

	/**
	 * RFC §3 step 3's "minimal market phrase" extraction -- a fixed,
	 * bounded phrase-stripping heuristic, NOT linguistic parsing (a known,
	 * documented limitation -- see the final report). Strips a fixed list
	 * of common lead-in phrases (both languages) so the phrase actually
	 * sent to the Backend is close to the product/category noun phrase
	 * itself, never the merchant's raw full sentence, per the RFC's own
	 * minimal-data rule (§13) -- falls back to the trimmed original
	 * question if stripping leaves nothing usable, rather than ever
	 * sending an empty query.
	 */
	private function extract_market_phrase( $question, $lang ) {
		$phrase = trim( (string) $question );
		$phrase = preg_replace( '/[?？!.]+$/u', '', $phrase );

		$lead_ins = 'he' === $lang
			? array(
				'עד כמה', 'מה המגמה של', 'מה מגמת השוק של', 'מה מגמת', 'האם יש ביקוש ל', 'האם',
				'בדוק את המגמה של', 'בדוק מגמת שוק עבור', 'בדוק מגמת שוק ל', 'בדוק מוצר אחר',
				'אני חושב להוסיף לחנות', 'אני שוקל להוסיף לחנות', 'אני שוקל להוסיף', 'טרנדי עכשיו', 'כרגע', 'טרנדי',
			)
			: array(
				'how trendy is', 'is this trending', 'is it trending', 'check the market trend for',
				'check the trend for', 'what is the market trend for', 'whats the market trend for',
				'what is the trend for', 'is there market demand for', 'is there demand for',
				'i am considering adding', "i'm considering adding", 'considering adding',
				'how popular is', 'right now', 'market trend for', 'check another product', 'check a different product',
			);

		$stripped = $phrase;
		foreach ( $lead_ins as $lead_in ) {
			$stripped = preg_replace( '/' . preg_quote( $lead_in, '/' ) . '/ui', ' ', $stripped );
		}
		$stripped = trim( preg_replace( '/\s+/u', ' ', $stripped ) );
		$stripped = trim( $stripped, " ?.!,;:-" );

		if ( '' === $stripped ) {
			$stripped = trim( $phrase, " ?.!,;:-" );
		}

		return mb_substr( $stripped, 0, 100 );
	}

	private function trend_trajectory_label( $code, $lang ) {
		switch ( $code ) {
			case 'surging':
				return $this->t_lang( $lang, 'rising', 'עולה' );
			case 'stable':
				return $this->t_lang( $lang, 'steady', 'יציב' );
			case 'declining':
				return $this->t_lang( $lang, 'declining', 'יורד' );
			default:
				return $this->t_lang( $lang, 'unknown', 'לא ידוע' );
		}
	}

	/**
	 * Deliberately a SEPARATE label from trend_trajectory_label() above,
	 * never combined into one phrase -- §14's own rule: signal strength and
	 * trajectory are independently computed (a result can be weak-but-
	 * surging or strong-but-declining), so collapsing them into a single
	 * "confidence" phrase would misrepresent two distinct facts as one.
	 */
	private function trend_signal_label( $code, $lang ) {
		switch ( $code ) {
			case 'strong':
				return $this->t_lang( $lang, 'strong signal', 'אות חזק' );
			case 'moderate':
				return $this->t_lang( $lang, 'moderate signal', 'אות בינוני' );
			case 'weak':
				return $this->t_lang( $lang, 'early, weak signal', 'אות מוקדם וחלש' );
			default:
				return $this->t_lang( $lang, 'unknown signal strength', 'עוצמת אות לא ידועה' );
		}
	}

	/**
	 * `dominant_source` values (google/amazon/social) are this codebase's
	 * OWN bounded vocabulary already (app/trend_intelligence/schema_v2.py),
	 * not a TrendPulse-revealing detail -- disclosing "based mainly on
	 * Google search interest" is an honest, transparent statement of what
	 * kind of market signal was used, distinct from ever naming the
	 * underlying aggregation service itself.
	 */
	private function trend_source_label( $code, $lang ) {
		switch ( $code ) {
			case 'google':
				return $this->t_lang( $lang, 'Google search interest', 'מגמות חיפוש בגוגל' );
			case 'amazon':
				return $this->t_lang( $lang, 'Amazon marketplace activity', 'פעילות בשוק אמזון' );
			case 'social':
				return $this->t_lang( $lang, 'social media engagement', 'מעורבות ברשתות החברתיות' );
			default:
				return '';
		}
	}

	/**
	 * RFC §14's mandatory, verbatim-style wording per `query_alignment.type`.
	 * `matched_title` is deliberately never interpolated into
	 * `close_product_match`'s own wording below -- PR2.5's API does not
	 * expose it anywhere (confirmed directly against app/schemas.py's
	 * `ProductIdeaResponse`/`TrendQueryOutcomeResponse`), and inventing a
	 * bracketed title client-side would be a fabrication §14 explicitly
	 * forbids in spirit (its own warning against inferring `exact_product`
	 * client-side applies equally to inventing data for any alignment
	 * type the Backend didn't actually return).
	 */
	private function trend_alignment_wording( $type, $lang ) {
		switch ( $type ) {
			case 'exact_product':
				return $this->t_lang( $lang,
					'This market data is for the exact product you asked about.',
					'מידע השוק הזה מתייחס למוצר המדויק שעליו שאלת.'
				);
			case 'close_product_match':
				return $this->t_lang( $lang,
					'This market data is for a very similar product -- not confirmed to be identical to what you are describing.',
					'מידע השוק הזה מתייחס למוצר דומה מאוד -- לא אישרנו שמדובר במוצר זהה למה שתיארת.'
				);
			case 'related_product_market':
				return $this->t_lang( $lang,
					'This reflects the broader market for related products like this, not a single exact match.',
					'זה משקף את השוק הרחב יותר של מוצרים דומים, לא התאמה מדויקת ויחידה.'
				);
			case 'category_level_signal':
				return $this->t_lang( $lang,
					'This is a category-level signal -- general demand trends for this type of product, not any single specific item.',
					'זהו אות ברמת הקטגוריה -- מגמות ביקוש כלליות לסוג מוצר זה, לא לפריט ספציפי אחד.'
				);
			case 'insufficient_match':
				return $this->t_lang( $lang,
					"We couldn't confidently match this to a specific market signal. Treat this as exploratory, not conclusive.",
					'לא הצלחנו להתאים את זה בביטחון לאות שוק ספציפי. יש להתייחס לכך כאל אקספלורטיבי, לא כאל מסקנה.'
				);
			default:
				return '';
		}
	}

	/**
	 * New response component: a real, structured market-trend result --
	 * bounded, curated fields only (never a raw provider field name, never
	 * `action_code`, which is an unconstrained upstream string this Plugin
	 * has no fixed vocabulary for and therefore never surfaces directly).
	 */
	private function build_trend_result_card( $subject_label, $trend_score, $trajectory_label, $signal_label, array $evidence_notes, $freshness_label, array $caveats ) {
		return array(
			'type'             => 'trend_result',
			'subject_label'    => $subject_label,
			'trend_score'      => $trend_score,
			'trajectory_label' => $trajectory_label,
			'signal_label'     => $signal_label,
			'evidence_notes'   => array_values( $evidence_notes ),
			'freshness_label'  => $freshness_label,
			'caveats'          => array_values( $caveats ),
		);
	}

	/**
	 * Shared composer for every successful trend-check outcome (fresh
	 * check, refresh, or the nested `last_check_outcome` on a saved
	 * Product Idea) -- one honest rendering of the same bounded field set,
	 * never duplicated three times with subtly different wording.
	 * $query_alignment_type is null for a bare check/refresh (PR2.5's
	 * `TrendQueryOutcomeResponse` has no such field -- see
	 * response_market_trend_check()'s own doc-comment) and a real string
	 * only when called from the Product-Idea path, which DOES carry
	 * `query_alignment_type`.
	 */
	private function trend_result_success_response( $lang, $subject_label, array $outcome, $query_alignment_type ) {
		$r = $this->base_response();
		$r['type'] = 'trend';

		$trend_score      = ( isset( $outcome['trend_score'] ) && null !== $outcome['trend_score'] ) ? (int) round( (float) $outcome['trend_score'] ) : null;
		$trajectory_label = ! empty( $outcome['trajectory_code'] ) ? $this->trend_trajectory_label( $outcome['trajectory_code'], $lang ) : '';
		$signal_label     = ! empty( $outcome['signal_strength_code'] ) ? $this->trend_signal_label( $outcome['signal_strength_code'], $lang ) : '';
		$source_label     = ! empty( $outcome['dominant_source'] ) ? $this->trend_source_label( $outcome['dominant_source'], $lang ) : '';
		$cache_hit        = ! empty( $outcome['cache_hit'] );

		$evidence_notes = array();
		if ( '' !== $source_label ) {
			$evidence_notes[] = sprintf( $this->t_lang( $lang, 'Strongest contributing signal: %s', 'האות התורם החזק ביותר: %s' ), $source_label );
		}

		$caveats = array();
		$wording = $query_alignment_type ? $this->trend_alignment_wording( $query_alignment_type, $lang ) : '';
		if ( '' !== $wording ) {
			$caveats[] = $wording;
		} else {
			$caveats[] = $this->t_lang( $lang,
				"I can't yet confirm how closely this matches a specific listing versus the broader category -- treat this as general market interest, not a confirmed match to one exact product.",
				'עדיין לא ניתן לאשר עד כמה זה תואם פריט ספציפי לעומת הקטגוריה הרחבה יותר -- יש להתייחס לכך כמידע שוק כללי, לא כהתאמה מאושרת למוצר מדויק אחד.'
			);
		}
		$caveats[] = $this->t_lang( $lang,
			'This reflects market interest, not a guarantee of sales for your store.',
			'זהו מידע על עניין בשוק, לא ערובה למכירות עבור החנות שלך.'
		);
		$caveats[] = $this->t_lang( $lang,
			"Based on the US market over the trailing 90 days (store-specific market settings aren't available yet).",
			'מבוסס על השוק האמריקאי במהלך 90 הימים האחרונים (הגדרות שוק ספציפיות לחנות עדיין אינן זמינות).'
		);
		if ( ! empty( $outcome['partial_data'] ) ) {
			$caveats[] = $this->t_lang( $lang, 'Based on limited market-source coverage for this check.', 'מבוסס על כיסוי חלקי של מקורות השוק בבדיקה הזאת.' );
		}
		if ( in_array( $outcome['automation_safety'] ?? '', array( 'advisory_with_caution', 'do_not_use' ), true ) ) {
			$caveats[] = $this->t_lang( $lang, 'Treat this with extra caution -- source coverage was limited for this check.', 'יש להתייחס לכך בזהירות נוספת -- כיסוי המקורות היה מוגבל בבדיקה הזאת.' );
		}

		$freshness_label = $cache_hit
			? $this->t_lang( $lang, 'This is a cached result from an earlier check.', 'זו תוצאה שמורה מבדיקה קודמת.' )
			: $this->t_lang( $lang, 'This was just checked now.', 'זה נבדק הרגע.' );

		$r['card']    = $this->build_trend_result_card( $subject_label, $trend_score, $trajectory_label, $signal_label, $evidence_notes, $freshness_label, $caveats );
		$r['title']   = sprintf( $this->t_lang( $lang, 'Market interest for %s', 'עניין בשוק עבור %s' ), $subject_label );
		$r['message'] = ( null !== $trend_score )
			? sprintf(
				$this->t_lang( $lang, '%1$s is showing a Trend Score of %2$d out of 100, trending %3$s with a %4$s.', '%1$s מראה ציון מגמה של %2$d מתוך 100, במגמת %3$s עם %4$s.' ),
				$subject_label, $trend_score, $trajectory_label, $signal_label
			)
			: $this->t_lang( $lang, "Here's what I found for this market check.", 'הנה מה שמצאתי בבדיקת השוק הזאת.' );
		$r['reco_state'] = 'neutral';
		$r['severity']   = 'info';
		$r['freshness']  = $freshness_label;
		$r['suggested_followups'] = $this->build_followups(
			$this->t_lang( $lang, 'Why this score?', 'למה הציון הזה?' ),
			$this->t_lang( $lang, 'Save this as a Product Idea to track', 'שמור את זה כרעיון למוצר למעקב' ),
			$this->t_lang( $lang, 'Which sources contributed most?', 'אילו מקורות תרמו הכי הרבה?' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/**
	 * Stage 1B-R2L Ask Reco final closure (AR13 review finding): the
	 * 2-line "is Trend Intelligence disabled? bail with a plugin_disabled
	 * response" gate was duplicated VERBATIM at the top of 7 of the 9
	 * implemented market_trend_* response methods -- AR13 found it, and a
	 * comment already sitting a few lines below this one (in
	 * response_market_trend_check()'s own doc-comment) had already named
	 * this exact duplication as deliberate "for audit consistency"
	 * without ever extracting it. Centralizing the check here (not at the
	 * build_response() dispatch level, which would need every one of
	 * those 7 call sites to compute $lang before dispatch even happens --
	 * a bigger, riskier restructure for the same DRY benefit) keeps the
	 * single source of truth for "what a disabled-Trend-Intelligence
	 * response looks like" in exactly one place, callable in one line
	 * from each response method that needs it.
	 *
	 * Returns the ready-to-return response array if Trend Intelligence is
	 * disabled, or null if it's enabled (caller should continue).
	 */
	private function trend_intelligence_disabled_response( $lang ) {
		if ( AICC_Settings::is_trend_intelligence_enabled() ) {
			return null;
		}
		return $this->market_trend_error_response( $lang, array( 'status' => 'plugin_disabled' ) );
	}

	/**
	 * Shared honest-failure composer for every Trend Intelligence fetch
	 * result whose status isn't 'ok' -- one place mapping the Backend's
	 * own bounded `error_code`/`status` vocabulary (§15's failure-handling
	 * matrix, docs/api.md's two error-body shapes) to merchant-safe
	 * wording, so no individual response method ever touches a raw
	 * error_code, HTTP status, or debug_message directly.
	 */
	private function market_trend_error_response( $lang, array $fetch_result ) {
		$r = $this->base_response();
		$r['type'] = 'trend';
		$status     = $fetch_result['status'] ?? 'http_error';
		$error_code = $fetch_result['error_code'] ?? '';

		if ( 'plugin_disabled' === $status ) {
			$r['title']   = $this->t_lang( $lang, 'Market trend checks are not turned on', 'בדיקות מגמות שוק אינן פעילות' );
			$r['message'] = $this->t_lang( $lang,
				"Market trend checking isn't enabled for this store yet.",
				'בדיקת מגמות שוק עדיין אינה מופעלת עבור החנות הזאת.'
			);
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'info';
		} elseif ( 'unconfigured' === $status
			|| ( 'application_error' === $status && in_array( $error_code, array( 'trend_intelligence_not_enabled', 'trend_manual_search_not_enabled', 'trend_watchlist_not_enabled', 'trend_pulse_not_configured' ), true ) )
		) {
			$r['title']   = $this->t_lang( $lang, 'Market trend checking is not set up yet', 'בדיקת מגמות שוק עדיין לא הוגדרה' );
			$r['message'] = $this->t_lang( $lang,
				"Market trend checking isn't connected for this store yet -- this is a setup state, not an error on your end.",
				'בדיקת מגמות שוק עדיין אינה מחוברת עבור החנות הזאת -- זהו מצב הגדרה, לא תקלה מצדך.'
			);
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'info';
		} elseif ( 'application_error' === $status && 'quota_exceeded' === $error_code ) {
			$r['title']   = $this->t_lang( $lang, "You've used your trend checks for this period", 'ניצלת את בדיקות המגמה לתקופה הנוכחית' );
			$r['message'] = $this->t_lang( $lang,
				"You've reached the trend-check limit. Existing saved ideas and past results are still available.",
				'הגעת למגבלת בדיקות המגמה. רעיונות שמורים ותוצאות קודמות עדיין זמינים.'
			);
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'warning';
		} elseif ( 'no_usable_market_data' === $status ) {
			$r['title']   = $this->t_lang( $lang, 'No market signal found', 'לא נמצא אות שוק' );
			$r['message'] = $this->t_lang( $lang,
				"I couldn't find usable market data for this right now -- this can genuinely happen for a very specific or obscure query.",
				'לא הצלחתי למצוא נתוני שוק שמישים עבור זה כרגע -- זה יכול לקרות באמת עבור שאילתה מאוד ספציפית או נדירה.'
			);
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'info';
		} elseif ( 'upstream_failed' === $status ) {
			$r['title']   = $this->t_lang( $lang, "Couldn't check market data right now", 'לא הצלחנו לבדוק את נתוני השוק כרגע' );
			$r['message'] = $this->t_lang( $lang,
				"The market data check itself didn't complete -- this looks like a temporary issue upstream, not a problem with your setup. Try again shortly.",
				'בדיקת נתוני השוק עצמה לא הושלמה -- זו נראית כבעיה זמנית במקור, לא בעיה בהגדרות שלך. נסו שוב בעוד רגע.'
			);
			$r['card']       = $this->build_technical_failure_card( $this->t_lang( $lang, 'Market trend check', 'בדיקת מגמת שוק' ) );
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
		} elseif ( 'application_error' === $status && in_array( $error_code, array( 'trend_query_not_found', 'product_idea_not_found', 'watchlist_item_not_found' ), true ) ) {
			$r['title']   = $this->t_lang( $lang, "I don't have that anymore", 'זה כבר לא נמצא אצלי' );
			$r['message'] = $this->t_lang( $lang,
				"I can't find that specific trend check anymore in this conversation -- let's check again.",
				'אני לא מוצא יותר את בדיקת המגמה הספציפית הזאת בשיחה הזאת -- בואו נבדוק שוב.'
			);
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'info';
		} else {
			// network_error / validation_error / http_error / any other
			// application_error code (e.g. execution_mode_not_permitted,
			// a rare edge case this Plugin never deliberately triggers) --
			// honest, generic, never a raw code or stack trace.
			$r['title']   = $this->t_lang( $lang, "Couldn't check market data right now", 'לא הצלחנו לבדוק את נתוני השוק כרגע' );
			$r['message'] = $this->t_lang( $lang,
				"I couldn't check market data right now -- this looks like a temporary connection issue, not a problem with your setup. Try again shortly.",
				'לא הצלחתי לבדוק את נתוני השוק כרגע -- זו נראית כבעיית חיבור זמנית, לא בעיה בהגדרות שלך. נסו שוב בעוד רגע.'
			);
			$r['card']       = $this->build_technical_failure_card( $this->t_lang( $lang, 'Market trend check', 'בדיקת מגמת שוק' ) );
			$r['reco_state'] = 'concerned';
			$r['severity']   = 'warning';
		}

		$r['suggested_followups'] = $this->build_followups(
			$this->t_lang( $lang, 'Check another product', 'בדוק מוצר אחר' ),
			$this->t_lang( $lang, 'What should I focus on today?', 'במה כדאי להתמקד היום' ),
			$this->t_lang( $lang, 'What can you help me with?', 'במה אתה יכול לעזור לי' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/** Shared "nothing to act on yet" fallback for every follow-up intent that needs a round-tripped id this turn didn't receive. */
	private function market_trend_no_prior_reference_response( $lang, $need_en, $need_he ) {
		$r = $this->base_response();
		$r['type']    = 'trend';
		$r['title']   = $this->t_lang( $lang, "Let's check a product first", 'בואו נבדוק קודם מוצר' );
		$r['message'] = $this->t_lang( $lang, $need_en, $need_he );
		$r['reco_state'] = 'neutral';
		$r['severity']   = 'info';
		$r['suggested_followups'] = $this->build_followups(
			$this->t_lang( $lang, 'How trendy is this product right now?', 'עד כמה המוצר הזה טרנדי כרגע?' ),
			$this->t_lang( $lang, 'What can you help me with?', 'במה אתה יכול לעזור לי' ),
			$this->t_lang( $lang, 'What should I focus on today?', 'במה כדאי להתמקד היום' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/**
	 * `market_trend_check_product` and `market_trend_check_category` share
	 * this one handler -- PR2.5's own `/v2/trend-intelligence/queries`
	 * endpoint takes the same shape for either (just a query string); the
	 * distinction lives only in classify_intent()'s matching and this
	 * response's subject-label wording, never in a different Backend call.
	 *
	 * Known limitation (see the final report): PR2.5's own
	 * `TrendQueryOutcomeResponse` (this endpoint's response shape,
	 * confirmed directly against app/schemas.py) has no `query_alignment`
	 * field at all -- only `ProductIdeaResponse` exposes a flat
	 * `query_alignment_type` string, and only once a Product Idea has
	 * actually been created (see response_market_trend_save_product_idea()
	 * below). This response therefore never claims a specific §14
	 * alignment type for a bare check -- see
	 * trend_result_success_response()'s own fallback caveat.
	 */
	private function response_market_trend_check( array $ctx, $question ) {
		$lang = $this->detect_question_language( $question );

		$trend_disabled = $this->trend_intelligence_disabled_response( $lang );
		if ( $trend_disabled ) {
			return $trend_disabled;
		}
		if ( ! AICC_API_Client::is_registered() ) {
			return $this->market_trend_error_response( $lang, array( 'status' => 'unconfigured' ) );
		}

		$phrase = $this->extract_market_phrase( $question, $lang );
		if ( '' === $phrase ) {
			$r = $this->base_response();
			$r['type']    = 'trend';
			$r['title']   = $this->t_lang( $lang, 'What would you like me to check?', 'מה תרצה שאבדוק?' );
			$r['message'] = $this->t_lang( $lang,
				'I could not tell which product or category you meant -- could you name it directly, e.g. "How trendy are portable ice baths?"',
				'לא הצלחתי להבין לאיזה מוצר או קטגוריה התכוונת -- תוכל לציין זאת ישירות, למשל "עד כמה מכונת גלידה ביתית טרנדית?"'
			);
			$r['reco_state'] = 'neutral';
			$r['severity']   = 'info';
			$r['suggested_followups'] = $this->build_followups(
				$this->t_lang( $lang, 'How trendy is this product right now?', 'עד כמה המוצר הזה טרנדי כרגע?' ),
				$this->t_lang( $lang, 'What can you help me with?', 'במה אתה יכול לעזור לי' ),
				$this->t_lang( $lang, 'What should I focus on today?', 'במה כדאי להתמקד היום' )
			);
			$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
			return $r;
		}

		$result = AICC_Settings::fetch_trend_query( array( 'query' => $phrase ) );
		if ( 'ok' !== $result['status'] ) {
			return $this->market_trend_error_response( $lang, $result );
		}

		$data = $result['data'];
		$r    = $this->trend_result_success_response( $lang, $phrase, $data, null );
		if ( ! empty( $data['trend_query_id'] ) ) {
			$r['trend_query_id'] = (string) $data['trend_query_id'];
		}
		return $r;
	}

	/**
	 * Re-fetches the CURRENT persisted state fresh via `GET .../queries/{id}`
	 * using the round-tripped id, rather than trusting anything client-
	 * cached -- avoids both tamper risk and staleness (see this Plugin's
	 * own design notes for this round).
	 */
	private function response_market_trend_explain_score( array $ctx, $question, $prior_trend_query_id ) {
		$lang = $this->detect_question_language( $question );
		// K14 review finding (IMPORTANT): a prior round's "audit finding"
		// comment (now removed -- it argued the gate only needed to be
		// defense-in-depth here, reasoning no real call was reachable past
		// the no-prior-reference check below) missed that the no-prior-
		// reference check ITSELF is reachable at any time, flag on or off,
		// and its own response is trend-flavored copy ("ask me to check a
		// product's market trend first"). With the gate checked second, a
		// merchant could reach that trend-flavored copy while Trend
		// Intelligence is OFF. The gate must be the first thing this
		// method does -- same fix applied to every other market_trend_*
		// method below that had the same ordering bug.
		$trend_disabled = $this->trend_intelligence_disabled_response( $lang );
		if ( $trend_disabled ) {
			return $trend_disabled;
		}
		if ( '' === $prior_trend_query_id ) {
			return $this->market_trend_no_prior_reference_response( $lang,
				"I don't have a specific trend check in this conversation yet to explain -- ask me to check a product's market trend first.",
				'אין לי עדיין בדיקת מגמה ספציפית בשיחה הזאת להסביר -- קודם תבקש ממני לבדוק מגמת שוק של מוצר.'
			);
		}

		$result = AICC_Settings::fetch_trend_query_by_id( $prior_trend_query_id );
		if ( 'ok' !== $result['status'] ) {
			return $this->market_trend_error_response( $lang, $result );
		}

		$data   = $result['data'];
		$latest = $data['latest_result'] ?? null;
		if ( empty( $latest ) || 'success' !== ( $latest['status'] ?? '' ) ) {
			return $this->market_trend_no_prior_reference_response( $lang,
				"I don't have a completed result for that check to explain yet.",
				'אין לי עדיין תוצאה שהושלמה עבור הבדיקה הזאת כדי להסביר.'
			);
		}

		$subject           = ! empty( $data['normalized_query'] ) ? (string) $data['normalized_query'] : $this->t_lang( $lang, 'this product', 'המוצר הזה' );
		$r                 = $this->base_response();
		$r['type']         = 'trend';
		$trend_score       = isset( $latest['trend_score'] ) && null !== $latest['trend_score'] ? (int) round( (float) $latest['trend_score'] ) : null;
		$trajectory_label  = ! empty( $latest['trajectory_code'] ) ? $this->trend_trajectory_label( $latest['trajectory_code'], $lang ) : '';
		$signal_label      = ! empty( $latest['signal_strength_code'] ) ? $this->trend_signal_label( $latest['signal_strength_code'], $lang ) : '';

		$r['title']   = $this->t_lang( $lang, 'Why this score', 'למה הציון הזה' );
		$r['message'] = ( null !== $trend_score )
			? sprintf(
				$this->t_lang( $lang,
					'Based on the last check, %1$s scored %2$d out of 100, trending %3$s with a %4$s. Signal strength and trend direction are tracked separately -- a result can be strong-but-declining or weak-but-rising, and both facts matter.',
					'לפי הבדיקה האחרונה, %1$s קיבל ציון %2$d מתוך 100, במגמת %3$s עם %4$s. עוצמת האות וכיוון המגמה נמדדים בנפרד -- תוצאה יכולה להיות חזקה אך יורדת, או חלשה אך עולה, ושתי העובדות חשובות.'
				),
				$subject, $trend_score, $trajectory_label, $signal_label
			)
			: $this->t_lang( $lang, "I don't have a numeric score to explain for this check.", 'אין לי ציון מספרי להסביר עבור הבדיקה הזאת.' );
		$r['reco_state'] = 'neutral';
		$r['severity']   = 'info';
		$r['trend_query_id'] = (string) $prior_trend_query_id;
		$r['suggested_followups'] = $this->build_followups(
			$this->t_lang( $lang, 'Which sources contributed most?', 'אילו מקורות תרמו הכי הרבה?' ),
			$this->t_lang( $lang, 'Save this as a Product Idea to track', 'שמור את זה כרעיון למוצר למעקב' ),
			$this->t_lang( $lang, 'Check another product', 'בדוק מוצר אחר' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/**
	 * Known limitation (see the final report): PR2.5's API never returns
	 * `source_status` at all (confirmed directly in
	 * app/routers/trend_intelligence.py's own module docstring: "source_status
	 * is never even returned by this router"), so a real per-source ("2 of
	 * 3 sources") breakdown is not available to the Plugin today -- this
	 * response is honest about that gap rather than fabricating one, and
	 * surfaces the one real, bounded fact that IS available:
	 * `dominant_source`.
	 */
	private function response_market_trend_explain_sources( array $ctx, $question, $prior_trend_query_id ) {
		$lang = $this->detect_question_language( $question );
		// K14 review finding (IMPORTANT): see response_market_trend_explain_score()'s
		// own identical fix -- gate must run before the no-prior-reference
		// check, not after, since that check's own response is reachable
		// (and trend-flavored) regardless of the flag.
		$trend_disabled = $this->trend_intelligence_disabled_response( $lang );
		if ( $trend_disabled ) {
			return $trend_disabled;
		}
		if ( '' === $prior_trend_query_id ) {
			return $this->market_trend_no_prior_reference_response( $lang,
				"I don't have a specific trend check in this conversation yet -- ask me to check a product's market trend first.",
				'אין לי עדיין בדיקת מגמה ספציפית בשיחה הזאת -- קודם תבקש ממני לבדוק מגמת שוק של מוצר.'
			);
		}

		$result = AICC_Settings::fetch_trend_query_by_id( $prior_trend_query_id );
		if ( 'ok' !== $result['status'] ) {
			return $this->market_trend_error_response( $lang, $result );
		}

		$data   = $result['data'];
		$latest = $data['latest_result'] ?? null;
		if ( empty( $latest ) || 'success' !== ( $latest['status'] ?? '' ) ) {
			return $this->market_trend_no_prior_reference_response( $lang,
				"I don't have a completed result for that check yet.",
				'אין לי עדיין תוצאה שהושלמה עבור הבדיקה הזאת.'
			);
		}

		$source_label = ! empty( $latest['dominant_source'] ) ? $this->trend_source_label( $latest['dominant_source'], $lang ) : '';

		$r = $this->base_response();
		$r['type']  = 'trend';
		$r['title'] = $this->t_lang( $lang, 'Where this comes from', 'מאיפה זה מגיע' );
		if ( '' !== $source_label ) {
			$r['message'] = sprintf(
				$this->t_lang( $lang,
					'Based on the last check, %s was the strongest contributing signal for this result. I do not yet have a full source-by-source breakdown to show here -- only the combined score and the strongest contributing signal are currently available.',
					'לפי הבדיקה האחרונה, %s היה האות התורם החזק ביותר לתוצאה הזאת. עדיין אין לי פירוט מלא לפי מקור להראות כאן -- כרגע זמינים רק הציון המשולב והאות התורם החזק ביותר.'
				),
				$source_label
			);
		} else {
			$r['message'] = $this->t_lang( $lang,
				'I do not have a specific source breakdown for this result -- only the combined score is currently available.',
				'אין לי פירוט מקורות ספציפי לתוצאה הזאת -- כרגע זמין רק הציון המשולב.'
			);
		}
		$r['reco_state'] = 'neutral';
		$r['severity']   = 'info';
		$r['trend_query_id'] = (string) $prior_trend_query_id;
		$r['suggested_followups'] = $this->build_followups(
			$this->t_lang( $lang, 'Why this score?', 'למה הציון הזה?' ),
			$this->t_lang( $lang, 'Save this as a Product Idea to track', 'שמור את זה כרעיון למוצר למעקב' ),
			$this->t_lang( $lang, 'Check another product', 'בדוק מוצר אחר' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/**
	 * Known limitation: PR2.5's outcome response carries only a `cache_hit`
	 * boolean, never a `generated_at`/"checked N hours ago" timestamp --
	 * this response uses the trend QUERY's own `updated_at`
	 * (TrendQueryDetailResponse) as the best available freshness proxy,
	 * which is not exactly the same fact but is the closest real,
	 * non-fabricated one this API exposes.
	 */
	private function response_market_trend_explain_freshness( array $ctx, $question, $prior_trend_query_id ) {
		$lang = $this->detect_question_language( $question );
		// K14 review finding (IMPORTANT): see response_market_trend_explain_score()'s
		// own identical fix -- gate must run before the no-prior-reference
		// check, not after, since that check's own response is reachable
		// (and trend-flavored) regardless of the flag.
		$trend_disabled = $this->trend_intelligence_disabled_response( $lang );
		if ( $trend_disabled ) {
			return $trend_disabled;
		}
		if ( '' === $prior_trend_query_id ) {
			return $this->market_trend_no_prior_reference_response( $lang,
				"I don't have a specific trend check in this conversation yet -- ask me to check a product's market trend first.",
				'אין לי עדיין בדיקת מגמה ספציפית בשיחה הזאת -- קודם תבקש ממני לבדוק מגמת שוק של מוצר.'
			);
		}

		$result = AICC_Settings::fetch_trend_query_by_id( $prior_trend_query_id );
		if ( 'ok' !== $result['status'] ) {
			return $this->market_trend_error_response( $lang, $result );
		}

		$data   = $result['data'];
		$latest = $data['latest_result'] ?? null;
		if ( empty( $latest ) || 'success' !== ( $latest['status'] ?? '' ) ) {
			return $this->market_trend_no_prior_reference_response( $lang,
				"I don't have a completed result for that check yet.",
				'אין לי עדיין תוצאה שהושלמה עבור הבדיקה הזאת.'
			);
		}

		$cache_hit    = ! empty( $latest['cache_hit'] );
		$updated_at   = ! empty( $data['updated_at'] ) ? mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $data['updated_at'] ) : '';

		$r = $this->base_response();
		$r['type']  = 'trend';
		$r['title'] = $this->t_lang( $lang, 'How fresh this is', 'עד כמה זה עדכני' );
		$freshness_sentence = $cache_hit
			? $this->t_lang( $lang, 'The last check for this used a cached result.', 'הבדיקה האחרונה עבור זה השתמשה בתוצאה שמורה.' )
			: $this->t_lang( $lang, 'The last check for this ran a fresh, live lookup.', 'הבדיקה האחרונה עבור זה הריצה בדיקה חיה ועדכנית.' );
		$r['message'] = '' !== $updated_at
			? $freshness_sentence . ' ' . sprintf( $this->t_lang( $lang, 'Last updated: %s.', 'עודכן לאחרונה: %s.' ), $updated_at )
			: $freshness_sentence;
		$r['reco_state'] = 'neutral';
		$r['severity']   = 'info';
		$r['trend_query_id'] = (string) $prior_trend_query_id;
		$r['suggested_followups'] = $this->build_followups(
			$this->t_lang( $lang, 'Refresh this trend', 'רענן את המגמה' ),
			$this->t_lang( $lang, 'Save this as a Product Idea to track', 'שמור את זה כרעיון למוצר למעקב' ),
			$this->t_lang( $lang, 'Check another product', 'בדוק מוצר אחר' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	private function response_market_trend_refresh( array $ctx, $question, $prior_trend_query_id ) {
		$lang = $this->detect_question_language( $question );
		// K14 review finding (IMPORTANT): see response_market_trend_explain_score()'s
		// own identical fix -- gate must run before the no-prior-reference
		// check, not after, since that check's own response is reachable
		// (and trend-flavored) regardless of the flag.
		$trend_disabled = $this->trend_intelligence_disabled_response( $lang );
		if ( $trend_disabled ) {
			return $trend_disabled;
		}
		if ( '' === $prior_trend_query_id ) {
			return $this->market_trend_no_prior_reference_response( $lang,
				"I don't have a specific trend check in this conversation yet to refresh -- ask me to check a product's market trend first.",
				'אין לי עדיין בדיקת מגמה ספציפית בשיחה הזאת לרענן -- קודם תבקש ממני לבדוק מגמת שוק של מוצר.'
			);
		}

		// The query's own normalized_query is used as the subject label
		// (re-fetched fresh, never trusted from anywhere client-side).
		$lookup = AICC_Settings::fetch_trend_query_by_id( $prior_trend_query_id );
		$subject = ( 'ok' === $lookup['status'] && ! empty( $lookup['data']['normalized_query'] ) )
			? (string) $lookup['data']['normalized_query']
			: $this->t_lang( $lang, 'this product', 'המוצר הזה' );

		$result = AICC_Settings::fetch_trend_query_refresh( $prior_trend_query_id );
		if ( 'ok' !== $result['status'] ) {
			return $this->market_trend_error_response( $lang, $result );
		}

		$r = $this->trend_result_success_response( $lang, $subject, $result['data'], null );
		$r['title']   = $this->t_lang( $lang, 'Refreshed trend check', 'בדיקת המגמה רועננה' );
		$r['trend_query_id'] = (string) $prior_trend_query_id;
		return $r;
	}

	/**
	 * Re-fetches the query's real, stored geo/timeframe/trend_type (never
	 * trusts anything client-cached) and creates the Product Idea WITH an
	 * initial check (`run_check=true`) -- the RFC's own §12 cache-effect
	 * rule means this costs zero additional provider calls when it hits
	 * the same freshness-windowed cache the immediately-preceding check
	 * already populated.
	 *
	 * Cannot honestly distinguish "created a new idea" from "found an
	 * already-tracked one" -- `ProductIdeaResponse` carries no `created`
	 * flag (confirmed against app/schemas.py) -- so this response
	 * deliberately uses neutral wording ("tracked as a Product Idea")
	 * that is correct either way, rather than claiming "created" when it
	 * might actually be the RFC's own documented duplicate-surfacing
	 * behavior (§4).
	 */
	private function response_market_trend_save_product_idea( array $ctx, $question, $prior_trend_query_id ) {
		$lang = $this->detect_question_language( $question );
		// K14 review finding (IMPORTANT): see response_market_trend_explain_score()'s
		// own identical fix -- gate must run before the no-prior-reference
		// check, not after, since that check's own response is reachable
		// (and trend-flavored) regardless of the flag.
		$trend_disabled = $this->trend_intelligence_disabled_response( $lang );
		if ( $trend_disabled ) {
			return $trend_disabled;
		}
		if ( '' === $prior_trend_query_id ) {
			return $this->market_trend_no_prior_reference_response( $lang,
				"I don't have a specific trend check in this conversation yet to save -- ask me to check a product's market trend first.",
				'אין לי עדיין בדיקת מגמה ספציפית בשיחה הזאת לשמור -- קודם תבקש ממני לבדוק מגמת שוק של מוצר.'
			);
		}

		$lookup = AICC_Settings::fetch_trend_query_by_id( $prior_trend_query_id );
		if ( 'ok' !== $lookup['status'] ) {
			return $this->market_trend_error_response( $lang, $lookup );
		}
		$q = $lookup['data'];
		if ( empty( $q['normalized_query'] ) ) {
			return $this->market_trend_no_prior_reference_response( $lang,
				"I don't have enough detail about that check to save it yet.",
				'אין לי מספיק פרטים על הבדיקה הזאת כדי לשמור אותה עדיין.'
			);
		}

		$result = AICC_Settings::fetch_trend_product_idea_create( array(
			'name'             => (string) $q['normalized_query'],
			'normalized_query' => (string) $q['normalized_query'],
			'original_locale'  => $lang,
			'market'           => (string) $q['geo'],
			'timeframe'        => (string) $q['timeframe'],
			'trend_type'       => (string) $q['trend_type'],
		), true );

		if ( 'ok' !== $result['status'] ) {
			return $this->market_trend_error_response( $lang, $result );
		}

		$idea             = $result['data'];
		$status_labels_en = array(
			'considering' => 'Considering', 'researching' => 'Researching', 'testing' => 'Testing',
			'planned' => 'Planned', 'added_to_catalog' => 'Added to catalog', 'rejected' => 'Rejected', 'archived' => 'Archived',
		);
		$status_labels_he = array(
			'considering' => 'בבדיקה ראשונית', 'researching' => 'במחקר', 'testing' => 'בבדיקה',
			'planned' => 'מתוכנן', 'added_to_catalog' => 'נוסף לקטלוג', 'rejected' => 'נדחה', 'archived' => 'בארכיון',
		);
		$idea_status  = (string) ( $idea['status'] ?? 'considering' );
		$status_label = $this->t_lang( $lang, $status_labels_en[ $idea_status ] ?? $idea_status, $status_labels_he[ $idea_status ] ?? $idea_status );

		$r = $this->base_response();
		$r['type']  = 'trend';
		$r['title'] = $this->t_lang( $lang, 'Saved as a Product Idea', 'נשמר כרעיון למוצר' );
		$r['message'] = sprintf(
			$this->t_lang( $lang, 'Tracked as a Product Idea: %1$s (status: %2$s).', 'נשמר כרעיון למוצר: %1$s (סטטוס: %2$s).' ),
			(string) $q['normalized_query'], $status_label
		);

		$outcome = $idea['last_check_outcome'] ?? null;
		if ( ! empty( $outcome ) && 'success' === ( $outcome['status'] ?? '' ) ) {
			$alignment_type = $idea['query_alignment_type'] ?? null;
			$card_response  = $this->trend_result_success_response( $lang, (string) $q['normalized_query'], $outcome, $alignment_type );
			$r['card']      = $card_response['card'];
		}

		$r['reco_state'] = 'positive';
		$r['severity']   = 'success';
		$r['trend_query_id']  = (string) $prior_trend_query_id;
		if ( ! empty( $idea['id'] ) ) {
			$r['product_idea_id'] = (string) $idea['id'];
		}
		$r['suggested_followups'] = $this->build_followups(
			$this->t_lang( $lang, 'Watch this product idea', 'עקוב אחרי הרעיון הזה' ),
			$this->t_lang( $lang, "What's my next step for this product idea?", 'מה כדאי לעשות עם הרעיון הזה' ),
			$this->t_lang( $lang, 'Check another product', 'בדוק מוצר אחר' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	private function response_market_trend_watch( array $ctx, $question, $prior_product_idea_id ) {
		$lang = $this->detect_question_language( $question );
		// K14 review finding (IMPORTANT): see response_market_trend_explain_score()'s
		// own identical fix -- gate must run before the no-prior-reference
		// check, not after, since that check's own response is reachable
		// (and trend-flavored) regardless of the flag.
		$trend_disabled = $this->trend_intelligence_disabled_response( $lang );
		if ( $trend_disabled ) {
			return $trend_disabled;
		}
		if ( '' === $prior_product_idea_id ) {
			return $this->market_trend_no_prior_reference_response( $lang,
				"I don't have a saved Product Idea in this conversation yet to watch -- save one first.",
				'אין לי עדיין רעיון למוצר שמור בשיחה הזאת כדי לעקוב אחריו -- קודם שמור אחד.'
			);
		}

		$result = AICC_Settings::fetch_trend_product_idea_watch( $prior_product_idea_id );
		if ( 'ok' !== $result['status'] ) {
			return $this->market_trend_error_response( $lang, $result );
		}

		$r = $this->base_response();
		$r['type']    = 'trend';
		$r['title']   = $this->t_lang( $lang, 'Now watching', 'במעקב כעת' );
		$r['message'] = $this->t_lang( $lang,
			// Release-readiness audit correction: watching an idea does NOT
			// start any automatic/background/scheduled refresh -- there is
			// no cron, scheduler, or polling anywhere in this feature (see
			// AICC_Trend_Intelligence's own doc-comment). Refresh only ever
			// happens when a merchant explicitly clicks "Refresh Watched
			// Trends" on the Dashboard. This message must never claim
			// otherwise, in either language.
			"You're now watching this Product Idea. It won't update on its own -- open the Dashboard and use \"Refresh Watched Trends\" whenever you want an updated check.",
			'אתה עכשיו עוקב אחרי הרעיון הזה למוצר. הוא לא מתעדכן לבד -- היכנס ללוח הבקרה ולחץ על "רענון מגמות במעקב" בכל פעם שתרצה בדיקה מעודכנת.'
		);
		$r['reco_state'] = 'positive';
		$r['severity']   = 'success';
		$r['product_idea_id'] = (string) $prior_product_idea_id;
		$r['suggested_followups'] = $this->build_followups(
			$this->t_lang( $lang, "What's my next step for this product idea?", 'מה כדאי לעשות עם הרעיון הזה' ),
			$this->t_lang( $lang, 'Check another product', 'בדוק מוצר אחר' ),
			$this->t_lang( $lang, 'What should I focus on today?', 'במה כדאי להתמקד היום' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/**
	 * Deliberately data-free (Tier 0, no live fetch needed) -- a bounded,
	 * static explanation of what a merchant can do once they have a trend
	 * result in hand, matching the RFC's own §3 step 13 and Appendix
	 * "supported actions" framing. Distinct from the existing generic
	 * `next_best_action` intent (which is about overall Store priorities,
	 * not this specific trend feature).
	 */
	private function response_market_trend_next_action( array $ctx, $question, $prior_trend_query_id, $prior_product_idea_id ) {
		$lang = $this->detect_question_language( $question );
		// K14 review finding (IMPORTANT): this method had NO gate at all --
		// unlike every other market_trend_* response, it never checked
		// is_trend_intelligence_enabled() before rendering its (highly
		// feature-advertising) copy below. Reachable with the flag off.
		$trend_disabled = $this->trend_intelligence_disabled_response( $lang );
		if ( $trend_disabled ) {
			return $trend_disabled;
		}
		$r = $this->base_response();
		$r['type']    = 'trend';
		$r['title']   = $this->t_lang( $lang, 'What you can do next', 'מה אפשר לעשות הלאה' );
		$r['message'] = $this->t_lang( $lang,
			// Same correction as response_market_trend_watch() above --
			// watching adds the idea to the watchlist only; refreshing it
			// is always a separate, manual, Dashboard-initiated action.
			"With a market trend result in hand, you can: ask why the score is what it is, save it as a Product Idea to track over time, or watch it to add it to your watchlist -- refreshing watched trends is manual, from the Dashboard's \"Refresh Watched Trends\" action, whenever you want an updated check. If you'd rather check something else, just ask.",
			'כשיש לך תוצאת מגמת שוק, אתה יכול: לשאול למה הציון הוא מה שהוא, לשמור אותו כרעיון למוצר למעקב, או לעקוב אחריו כדי להוסיף אותו לרשימת המעקב שלך -- רענון של פריטים במעקב הוא ידני, דרך "רענון מגמות במעקב" בלוח הבקרה, בכל פעם שתרצה בדיקה מעודכנת. אם תרצה לבדוק משהו אחר, פשוט תשאל.'
		);
		$r['reco_state'] = 'neutral';
		$r['severity']   = 'info';
		if ( '' !== $prior_trend_query_id ) {
			$r['trend_query_id'] = (string) $prior_trend_query_id;
		}
		if ( '' !== $prior_product_idea_id ) {
			$r['product_idea_id'] = (string) $prior_product_idea_id;
		}
		$r['suggested_followups'] = $this->build_followups(
			$this->t_lang( $lang, 'Why this score?', 'למה הציון הזה?' ),
			$this->t_lang( $lang, 'Save this as a Product Idea to track', 'שמור את זה כרעיון למוצר למעקב' ),
			$this->t_lang( $lang, 'Check another product', 'בדוק מוצר אחר' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	/**
	 * Honest decline for the 3 canonical RFC intents PR2.5's Backend API
	 * has no endpoint for at all (`market_trend_compare_products` --
	 * comparing two queries side by side; `market_trend_find_catalog_matches`
	 * -- no `trend_store_matches`/catalog-matching endpoint was ever
	 * exposed by PR2.5's own routes, confirmed directly against
	 * app/routers/trend_intelligence.py's full route list;
	 * `market_trend_show_related` -- no related-market endpoint exists
	 * either). These are still RECOGNIZED by classify_intent() (never
	 * misrouted into an unrelated existing intent, never a generic
	 * dead-end 'unsupported') but answered truthfully as not-yet-available
	 * rather than fabricating a feature that does not exist -- a
	 * documented, explicit known limitation, not an oversight.
	 */
	private function response_market_trend_unavailable( array $ctx, $intent, $question ) {
		$lang = $this->detect_question_language( $question );
		// K14 review finding (IMPORTANT): this method had NO gate at all.
		// Its copy ("I can check one product's market trend at a time")
		// directly implies Trend Intelligence is otherwise live -- false
		// and misleading while the feature is off. Gate first so a
		// disabled-flag merchant gets the same truthful decline every
		// other market_trend_* intent gives, not a narrower "not built
		// yet" framing that implies the rest of the feature works.
		$trend_disabled = $this->trend_intelligence_disabled_response( $lang );
		if ( $trend_disabled ) {
			return $trend_disabled;
		}
		$r = $this->base_response();
		$r['type']  = 'trend';
		$r['title'] = $this->t_lang( $lang, "That's not available yet", 'זה עדיין לא זמין' );

		if ( 'market_trend_compare_products' === $intent ) {
			$r['message'] = $this->t_lang( $lang,
				"Comparing two products' market trends side by side isn't available yet -- I can check one product's market trend at a time.",
				'השוואת מגמות שוק של שני מוצרים זה לצד זה עדיין לא זמינה -- אני יכול לבדוק מגמת שוק של מוצר אחד בכל פעם.'
			);
		} elseif ( 'market_trend_find_catalog_matches' === $intent ) {
			$r['message'] = $this->t_lang( $lang,
				"Automatically finding which of your own catalog products match a market trend isn't available yet.",
				'מציאה אוטומטית של אילו מוצרים בקטלוג שלך תואמים למגמת שוק עדיין לא זמינה.'
			);
		} else {
			$r['message'] = $this->t_lang( $lang,
				"Showing a broader map of related market trends isn't available yet -- I can check one product or category trend at a time.",
				'הצגת מפה רחבה יותר של מגמות שוק קשורות עדיין לא זמינה -- אני יכול לבדוק מגמת מוצר או קטגוריה אחת בכל פעם.'
			);
		}

		$r['reco_state'] = 'neutral';
		$r['severity']   = 'info';
		$r['suggested_followups'] = $this->build_followups(
			$this->t_lang( $lang, 'How trendy is this product right now?', 'עד כמה המוצר הזה טרנדי כרגע?' ),
			$this->t_lang( $lang, 'Save this as a Product Idea to track', 'שמור את זה כרעיון למוצר למעקב' ),
			$this->t_lang( $lang, 'What can you help me with?', 'במה אתה יכול לעזור לי' )
		);
		$r['a11y_announcement'] = $r['title'] . '. ' . $r['message'];
		return $r;
	}

	// -------------------------------------------------------------------------
	// 14-Day Value Report non-interactive wrappers
	// (docs/product/14-day-value-report-spec.md §2.3, §3 rows "Priority
	// issue" / "Recommended action" / "Ask Reco Action Plan").
	//
	// These three public methods expose already-existing, already-tested,
	// fully deterministic response_*() logic for use OUTSIDE a chat turn --
	// no new business logic, no LLM, no network call added here. Each one
	// simply calls the SAME private response_*() method the live Ask Reco
	// chat panel calls for the equivalent question, then strips the result
	// down to plain card content (title + message + severity) with no chat
	// envelope: no avatar, no suggested_followups, no typing-indicator
	// framing, no a11y_announcement (that field exists purely to script a
	// chat turn's live-region announcement, meaningless outside one), and
	// no secondary_cta/evidence/freshness fields the Value Report widget
	// doesn't render. `severity` ('info'/'warning'/'success') is kept
	// (unlike the chat-only fields above) because it is the one honest,
	// already-computed signal the Value Report needs to color the tile
	// appropriately without re-deriving any of this class's own logic.
	//
	// Every response_*() method already gracefully degrades to a real,
	// honest, non-fabricated "nothing to report" message when there is
	// genuinely nothing urgent (see e.g. response_needs_attention_first()'s
	// own 'else' branch) -- so these wrappers never need a separate empty-
	// state layer of their own; whatever the deterministic logic already
	// says IS the honest answer, populated or not.
	//
	// $ctx, when omitted, is built the exact same way the live chat handler
	// builds it (ajax_ask_response() -> AICC_Settings::get_reco_context()) --
	// the same context-building logic is reused, never duplicated.
	// -------------------------------------------------------------------------

	/**
	 * Shared with ajax_ask_response()'s own dispatch gate (see this file's
	 * "$onboarding_incomplete = $this->is_onboarding_incomplete( $ctx );"
	 * call site) -- extracted here specifically so the Value Report
	 * wrappers below can apply the EXACT SAME gate a live chat turn
	 * applies, rather than drifting into a second, separately-maintained
	 * copy of this formula.
	 */
	/**
	 * CP2A-16 (owner-identified gating defect): $ctx['is_connected'] is
	 * AICC_API_Client::is_registered() -- a technical fact that can become
	 * true via the automatic admin_init shadow re-registration with no
	 * purchase at all (see AICC_License_Client's own class docblock: the
	 * Backend credential answers "WHO is this store," never "IS this store
	 * entitled"). Ask Reco must never answer with real store data before a
	 * real commercial connection exists, so that is now checked explicitly
	 * here too, not only inferred from $ctx['is_connected'].
	 */
	private function is_onboarding_incomplete( array $ctx ) {
		return ! $ctx['is_connected']
			|| ! $ctx['products_synced']
			|| ! $this->tracking_ready( $ctx )
			|| ! class_exists( 'AICC_License_Client' )
			|| ! AICC_License_Client::has_commercial_connection();
	}

	/** Strips a full response_*() array down to Value-Report card content. */
	private function to_value_report_card( array $full_response ) {
		return array(
			'title'    => (string) ( $full_response['title'] ?? '' ),
			'message'  => (string) ( $full_response['message'] ?? '' ),
			'severity' => (string) ( $full_response['severity'] ?? 'info' ),
		);
	}

	/**
	 * "Priority issue" (spec §2.3): the exact same title/message/severity a
	 * merchant sees asking Reco "What needs attention first?" --
	 * response_needs_attention_first(), which itself calls
	 * compute_blocker_list_structured() (the spec's own named method) for
	 * the underlying real blocker list. Real code differs slightly from the
	 * brief's own guess: the merchant-facing "Priority Issue" title/message
	 * pairing lives in response_needs_attention_first(), one level above
	 * compute_blocker_list_structured() itself (which returns structured
	 * data, not card copy) -- wrapping the response method (not the
	 * lower-level structured-list method directly) is what avoids
	 * duplicating response_needs_attention_first()'s own message-composition
	 * logic here.
	 *
	 * Applies the SAME onboarding-incomplete gate ajax_ask_response() uses
	 * for this exact intent (both 'needs_attention_first' and
	 * 'next_best_action'/'what_should_i_do' are in that method's own
	 * $data_dependent_intents list) -- without it, this wrapper would show
	 * blocker-diagnostic content for a store that hasn't connected/synced/
	 * enabled tracking yet, while the live chat panel would show the
	 * generic "Let's finish setup first" onboarding redirect for the
	 * identical question -- a real, byte-level divergence this round's own
	 * testing requirement ("matching what the existing chat-path would
	 * produce for the same input") specifically rules out.
	 */
	public function get_priority_issue_card( ?array $ctx = null ) {
		$ctx = null === $ctx ? AICC_Settings::get_reco_context() : $ctx;
		if ( $this->is_onboarding_incomplete( $ctx ) ) {
			return $this->to_value_report_card( $this->response_onboarding_redirect( $ctx ) );
		}
		return $this->to_value_report_card( $this->response_needs_attention_first( $ctx ) );
	}

	/**
	 * "Recommended action" (spec §2.3): the exact same title/message/
	 * severity a merchant sees asking Reco "What is my next best action?" --
	 * response_next_best_action(), which already reuses
	 * compute_blocker_list_structured() for the blocker-sourced case and
	 * merchant_insights_state()/compute_consumption_insight() for the
	 * insight-sourced cases the spec's own feasibility table also credits
	 * as "READY TODAY" for this metric. Same onboarding-incomplete gate as
	 * get_priority_issue_card() above, for the same reason.
	 */
	public function get_recommended_action_card( ?array $ctx = null ) {
		$ctx = null === $ctx ? AICC_Settings::get_reco_context() : $ctx;
		if ( $this->is_onboarding_incomplete( $ctx ) ) {
			return $this->to_value_report_card( $this->response_onboarding_redirect( $ctx ) );
		}
		return $this->to_value_report_card( $this->response_next_best_action( $ctx ) );
	}

	/**
	 * "Ask Reco Action Plan" (spec §2.3): the exact same title/message/
	 * severity a merchant sees asking Reco "What should I do about this?" --
	 * response_what_should_i_do(), a short (1-3 step) deterministic action
	 * plan. $prior_focus_key is intentionally not exposed here: it exists
	 * to resolve a referential "that"/"it" against a specific PRIOR chat
	 * turn, which has no meaning for a static, non-interactive dashboard
	 * card -- every Value Report call gets response_what_should_i_do()'s
	 * own fresh, no-focus waterfall (the same behavior a merchant's very
	 * first question in a new chat would get). Same onboarding-incomplete
	 * gate as the two wrappers above, for the same reason.
	 */
	public function get_action_plan_card( ?array $ctx = null ) {
		$ctx = null === $ctx ? AICC_Settings::get_reco_context() : $ctx;
		if ( $this->is_onboarding_incomplete( $ctx ) ) {
			return $this->to_value_report_card( $this->response_onboarding_redirect( $ctx ) );
		}
		return $this->to_value_report_card( $this->response_what_should_i_do( $ctx ) );
	}
}
