<?php
defined( 'ABSPATH' ) || exit;

/**
 * Core plugin bootstrap. Loads and wires up all components.
 * Singleton — use AICC_Plugin::instance().
 */
class AICC_Plugin {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->load_dependencies();
		$this->init_components();
	}

	private function load_dependencies() {
		// Loaded first: Stage 6's fail-soft boundary helper -- every other
		// component's WooCommerce-critical-path handlers wrap themselves in
		// AICC_Fail_Soft::attempt(), so this must exist before any of them do.
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-fail-soft.php';
		// Stage 8: pure static helper (no hooks, no instantiation needed) used
		// by the three Backend dispatch call sites (class-aicc-orders.php,
		// class-aicc-tracker.php, class-aicc-widget.php) and by
		// class-aicc-historical-backfill.php's start() -- loaded here,
		// alongside AICC_Fail_Soft, since those call sites' own dispatch
		// handlers are already wrapped in AICC_Fail_Soft::attempt() and may
		// call into this class from within that same wrapped body.
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-dispatch-health.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-settings.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-consent.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-public-guard.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-api-client.php';
		// CP2A-5: static-only utility class (no hooks of its own, same
		// pattern as AICC_Onboarding below) -- AICC_API_Client's existing
		// daily passive reconnect calls into this directly, so it must be
		// loaded before init_components() runs, but needs no instance.
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-license-client.php';
		// CP2A-8: Connect AICC admin-ajax surface -- static-only, no hooks
		// of its own beyond wp_ajax_* (registered explicitly in
		// init_components() below, same as AICC_License_Client's own
		// FOLLOWUP_SYNC_HOOK just above).
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-connect-ajax.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-onboarding.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-sync-state.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-commercial-gate.php';
		// 14-Day Value Report: pure static lifecycle-math helper (no hooks,
		// no instantiation -- same category as AICC_License_Client above),
		// used by AICC_Settings' dashboard rendering and by AICC_Onboarding's
		// own anchor accessor's callers.
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-value-report.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-visitor.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-rest-api.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-tracker.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-catalog.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-orders.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-storefront-cache.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-entitlement-refresh.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-historical-backfill.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-returning-merchant.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-minimiser.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-widget.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-reco.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-recommendation-cache.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-trend-intelligence.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-compatibility-diagnostics.php';
		// Setup wizard (default ON, see AICC_Setup_Wizard::enabled()): the step model, troubleshooting guidance, the
		// redacted diagnostics download, the product-page check, the page markup and the page itself. Nothing registers when the switch is off.
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-setup-wizard-state.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-setup-wizard-guidance.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-diagnostics-export.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-setup-wizard-view.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-widget-loopback.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-setup-wizard.php';
	}

	private function init_components() {
		// Commercial dormancy wire backstop (see AICC_Commercial_Gate).
		AICC_Commercial_Gate::init();
		new AICC_Settings();
		new AICC_API_Client();
		AICC_Entitlement_Refresh::init();
		AICC_Storefront_Cache::init();
		// CP2A-5: the one-shot post-activation plan-refresh follow-up (see
		// AICC_License_Client::maybe_schedule_followup_sync()) -- a plain
		// static callable, no instance needed.
		add_action( AICC_License_Client::FOLLOWUP_SYNC_HOOK, array( 'AICC_License_Client', 'run_followup_sync' ) );
		add_action( AICC_License_Client::ACK_RETRY_HOOK, array( 'AICC_License_Client', 'run_ack_retry' ), 10, 3 );
		AICC_Connect_Ajax::init();
		new AICC_Visitor();
		new AICC_REST_API();
		new AICC_Tracker();
		new AICC_Catalog();
		new AICC_Orders();
		new AICC_Historical_Backfill();
		AICC_Returning_Merchant::init();
		new AICC_Recommendation_Cache();
		new AICC_Widget();
		// 14-Day Value Report round: was `new AICC_Reco()` -- switched to its
		// own lazy singleton accessor (see that class's own docblock) so
		// AICC_Settings' dashboard rendering can safely reuse this SAME
		// instance for the non-interactive card wrappers without
		// registering its wp_ajax_* hooks a second time.
		AICC_Reco::instance();
		AICC_Trend_Intelligence::init();
		AICC_Setup_Wizard::init();
	}
}
