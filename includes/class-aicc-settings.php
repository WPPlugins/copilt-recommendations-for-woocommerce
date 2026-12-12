<?php
defined( 'ABSPATH' ) || exit;

/**
 * WP Admin settings page and option helpers.
 *
 * Options are stored under a single `aicc_options` array in wp_options.
 * Use AICC_Settings::get( 'key' ) anywhere in the plugin to read a value.
 */
class AICC_Settings {

	const OPTION_GROUP = 'aicc_settings_group';
	const OPTION_NAME  = 'aicc_options';
	const MENU_SLUG    = 'ai-commerce-copilot';
	const ATTRIBUTION_ACTION       = 'recalculate_attribution';
	const ATTRIBUTION_NONCE_ACTION = 'aicc_recalculate_attribution';
	const PRODUCT_PAIRS_ACTION       = 'recalculate_product_pairs';
	const PRODUCT_PAIRS_NONCE_ACTION = 'aicc_recalculate_product_pairs';
	const CONNECT_STORE_ACTION       = 'connect_store';
	const CONNECT_STORE_NONCE_ACTION = 'aicc_connect_store';
	// Phase B5.5 (RFC §14.1 binding correction #2): explicit, merchant-
	// initiated recovery from a site_identity_mismatch -- discards the
	// current credential and registers a brand new one. Protected by
	// manage_woocommerce (not manage_options, unlike every other action
	// here) per the binding correction's own explicit requirement.
	const REGISTER_SEPARATE_STORE_ACTION       = 'register_separate_store';
	const REGISTER_SEPARATE_STORE_NONCE_ACTION = 'aicc_register_separate_store';

	// Recommendation Engine v2 (B6): Merchant Recommendation Overrides and
	// Store Scoring Config CRUD. Protected by manage_woocommerce, not
	// manage_options -- same reasoning as REGISTER_SEPARATE_STORE_ACTION
	// above (RFC §14: these endpoints are capability-gated on
	// manage_woocommerce at the backend's own documented contract).
	const CREATE_OVERRIDE_ACTION        = 'create_override';
	const CREATE_OVERRIDE_NONCE_ACTION  = 'aicc_create_override';
	const DELETE_OVERRIDE_ACTION        = 'delete_override';
	const DELETE_OVERRIDE_NONCE_ACTION  = 'aicc_delete_override';
	const UPDATE_SCORING_CONFIG_ACTION       = 'update_scoring_config';
	const UPDATE_SCORING_CONFIG_NONCE_ACTION = 'aicc_update_scoring_config';

	// Stage 1B-R2K Phase D: Product Analytics CSV export. A bounded, GET-
	// triggered read (no merchant-supplied product ids/store ids -- only a
	// closed-set 7/30/90 day range), so it follows the same manage_woocommerce
	// capability as the other safe recalculation/read actions above rather
	// than manage_options.
	const EXPORT_PRODUCTS_CSV_ACTION       = 'export_products_csv';
	const EXPORT_PRODUCTS_CSV_NONCE_ACTION = 'aicc_export_products_csv';

	// CP2A-5: license activation. manage_woocommerce (not manage_options) --
	// same reasoning as CONNECT_STORE_ACTION: a bounded, merchant-safe
	// action against this store's own already-authenticated identity, not
	// a site-wide configuration change.
	const LICENSE_ACTIVATE_ACTION       = 'activate_license';
	const LICENSE_ACTIVATE_NONCE_ACTION = 'aicc_activate_license';
	const DATA_ACK_ACTION               = 'confirm_data_ack';
	const WITHDRAW_ACK_ACTION           = 'withdraw_data_ack';
	const WITHDRAW_ACK_NONCE_ACTION     = 'aicc_withdraw_data_ack';
	/**
	 * Version of the list of data categories the merchant acknowledges; raise it when the list changes so that the confirmation is asked for again.
	 * WARNING: raising it silently PAUSES every WordPress.org store that updates to that release (the confirmation is asked for again) until its administrator confirms.
	 * Treat a change as a breaking change: tests/wporg/ack-version-policy.txt must list the new value with the reason, and the release notes must say so.
	 */
	const DATA_ACK_VERSION              = 1;
	const DATA_ACK_VERSION_OPTION       = 'aicc_data_ack_version';
	const DATA_ACK_NONCE_ACTION         = 'aicc_confirm_data_ack';
	const LICENSE_RETRY_ACTION          = 'retry_license_connection';
	const LICENSE_RETRY_NONCE_ACTION    = 'aicc_retry_license_connection';

	// WordPress.org profile: separate opt-in records (never inside aicc_options, so no copy-forward, wizard save or sanitiser can write them by accident).
	const CREDIT_OPTIN_OPTION           = 'aicc_credit_optin';
	const SHOPPER_TRACKING_OPTIN_OPTION = 'aicc_shopper_tracking_optin';
	const DATA_ACK_OPTION               = 'aicc_data_ack_at';
	// the local record of the merchant's last withdrawal of the confirmation (UTC, ISO-8601). Kept after a new confirmation (it is a history, not a state); removed at uninstall.
	const DATA_ACK_WITHDRAWN_OPTION     = 'aicc_data_ack_withdrawn_at';
	// R2: when the directory profile first found a store that holds a connection but has not acknowledged (UTC), so the catch-up after the acknowledgement knows where the gap starts.
	const ACK_PAUSE_OPTION              = 'aicc_ack_pause_since';
	// R2: per-user dismissal of the one functional "sending is paused" notice.
	const ACK_NOTICE_DISMISS_META       = 'aicc_ack_notice_dismissed';
	const ACK_NOTICE_DISMISS_NONCE      = 'aicc_dismiss_ack_notice';

	// Defaults applied when the option key is absent (i.e. before first save).
	// Note: there is deliberately no 'api_endpoint' here — the backend base
	// URL is never merchant-configurable. See AICC_API_Client::get_base_url().
	const DEFAULTS = array(
		// No 'api_key' here (Phase B5.5) — the credential is a 32-byte value
		// this plugin generates and stores itself (AICC_API_Client::
		// get_credential()), never a merchant-entered field. No 'store_id'
		// either — identity lives exclusively in the aicc_store_id option,
		// read only via AICC_API_Client::get_store_id(). Never store or
		// read either through aicc_options; see AICC_API_Client for rationale.
		// Shopper statistics are OFF until the site owner ticks the separate opt-in on the Settings page (the explicit opt-in record is what counts).
		'tracking_enabled' => '0',
		'debug_mode'       => '0',
		// B9.5 Stage 1 Readiness Closure -- a SEPARATE switch from
		// debug_mode: debug_mode is free-text, verbose, developer-facing
		// output; operational_logging_enabled emits only the small, bounded,
		// closed-set structured events named in AICC_Widget's own
		// log_operational_event() allow-list, intended to stay on during a
		// real Stage 1 store's observation window without depending on
		// debug_mode ever being globally enabled in production. Default off;
		// a Stage 1 operator turns it on explicitly for the one store being
		// observed.
		'operational_logging_enabled' => '0',
		'widget_layout'    => 'horizontal',
		'widget_language'  => 'en',
		// 'ai_only' hides WooCommerce's native Related Products / Cross-Sells so
		// only the AICC widget shows. 'both' leaves WooCommerce's native output
		// in place alongside the widget. New installs and any existing install
		// without a saved value both read this default via self::get()'s merge
		// with DEFAULTS below — no separate migration/upgrade routine needed,
		// and an existing saved value is never overwritten by this default.
		'recommendation_display' => 'ai_only',
		// Storefront credit ("Powered by Copilt Recommendations for WooCommerce") below the widget. OFF until the site owner ticks the box on the Settings page; no
		// value saved by an earlier build counts as that choice.
		'widget_branding_enabled' => '0',
	);

	public function __construct() {
		// Production 9: what the Backend answered while the store was entitled must not outlive the entitlement, and a refusal cached while lapsed must not outlive the renewal.
		add_action( 'aicc_storefront_state_changed', array( __CLASS__, 'purge_backend_derived_caches' ) );
		add_action( 'admin_menu',  array( $this, 'add_menu_page' ) );
		add_action( 'admin_init',  array( $this, 'register_settings' ) );
		add_action( 'admin_init',  array( $this, 'handle_admin_actions' ) );
		// R2: a store connected before an upgrade to the directory build is paused until the merchant confirms (see maybe_record_ack_pause()).
		add_action( 'init', array( __CLASS__, 'maybe_record_ack_pause' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_ack_pause_notice' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_ack_notice_dismissal' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_reco_assets' ) );
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $hook_prefix ) {
			add_action( $hook_prefix . self::OPTION_NAME, array( __CLASS__, 'flush_options_cache' ) );
		}
		AICC_Consent::register_privacy_hooks();
		// After enqueue_reco_assets() (priority 10) so the page stylesheet keeps loading after reco.css, as the inline blocks it replaces did.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_page_assets' ), 20 );
	}

	/**
	 * The plugin's own admin page: ONE stylesheet and two scripts, all enqueued (WordPress.org guideline: no inline style/script blocks).
	 * Loaded on this page only, in every plan state, because the page (Connect hero, lifecycle page, settings) needs them in all of them.
	 */
	public function enqueue_admin_page_assets( $hook ) {
		if ( 'toplevel_page_ai-commerce-copilot' !== $hook ) {
			return;
		}
		$deps = array( 'common', 'forms', 'buttons', 'dashicons' );
		if ( wp_style_is( 'aicc-reco', 'enqueued' ) ) {
			$deps[] = 'aicc-reco';
		}
		wp_enqueue_style( 'aicc-admin', AICC_PLUGIN_URL . 'assets/css/admin.css', $deps, AICC_VERSION );
		wp_enqueue_script( 'aicc-admin', AICC_PLUGIN_URL . 'assets/js/admin.js', array(), AICC_VERSION, true );
		wp_enqueue_script( 'aicc-admin-connect', AICC_PLUGIN_URL . 'assets/js/admin-connect.js', array(), AICC_VERSION, true );
		wp_localize_script( 'aicc-admin-connect', 'aiccConnectI18n', self::connect_script_strings() );
	}

	/** The translated strings assets/js/admin-connect.js shows (keys are the ones the script reads). */
	public static function connect_script_strings() {
		$strings = array(
			'planOrderTemplate' => /* translators: 1: plan name, 2: order number */ __( '%1$s plan · Order #%2$d', 'copilt-recommendations-for-woocommerce' ),
			'planOnlyTemplate' => /* translators: 1: plan name */ __( '%1$s plan', 'copilt-recommendations-for-woocommerce' ),
			'paymentFailedWithPlan' => __( 'This connection could not be completed.', 'copilt-recommendations-for-woocommerce' ),
			'paymentFailedGeneric' => __( 'This connection could not be completed.', 'copilt-recommendations-for-woocommerce' ),
			'stillWaitingSetup' => __( 'Still waiting. You can continue setup in the other tab, or start over below.', 'copilt-recommendations-for-woocommerce' ),
			'stillWaitingPayment' => __( "Still waiting for payment confirmation. You can safely leave this page; use Check status any time.", 'copilt-recommendations-for-woocommerce' ),
			'attemptExpired' => __( 'This connection attempt expired. You can start again.', 'copilt-recommendations-for-woocommerce' ),
			'statusCheckFailed' => __( 'Could not check connection status. Still trying…', 'copilt-recommendations-for-woocommerce' ),
			'connectedReloading' => __( 'Connected! Reloading…', 'copilt-recommendations-for-woocommerce' ),
			'waitingForApproval' => __( 'Waiting for approval…', 'copilt-recommendations-for-woocommerce' ),
			'openingAicc' => __( 'Opening Copilt…', 'copilt-recommendations-for-woocommerce' ),
			'couldNotStart' => __( 'Could not start Connect Copilt.', 'copilt-recommendations-for-woocommerce' ),
			'waitingInNewTab' => __( 'Waiting for approval in the new tab…', 'copilt-recommendations-for-woocommerce' ),
			'newTabBlocked' => __( "Couldn't open a new tab automatically. Click Continue setup below.", 'copilt-recommendations-for-woocommerce' ),
			'adminUnreachable' => __( 'Could not reach this site\'s own admin. Please try again.', 'copilt-recommendations-for-woocommerce' ),
			'purchaseInProgress' => __( 'A purchase for this setup is already in progress.', 'copilt-recommendations-for-woocommerce' ),
			'checking' => __( 'Checking…', 'copilt-recommendations-for-woocommerce' ),
			'confirmStartOver' => __( 'This will abandon the current unpaid setup so you can start over with a different account or plan. Continue?', 'copilt-recommendations-for-woocommerce' ),
			'startingOver' => __( 'Starting over…', 'copilt-recommendations-for-woocommerce' ),
			'startOverFailed' => __( 'Could not start over right now. Please try again.', 'copilt-recommendations-for-woocommerce' ),
			'ackRequired' => __( 'Please tick the box to confirm what Copilt receives, then try again.', 'copilt-recommendations-for-woocommerce' ),
		);
		return $strings;
	}

	/**
	 * Reco round: same enqueue convention as AICC_Catalog::
	 * enqueue_admin_scripts() (page-hook gate + wp_localize_script for
	 * nonce/ajaxUrl) -- reuses the existing 'aicc_admin_nonce' action so
	 * this doesn't introduce a second, parallel admin-nonce namespace.
	 */
	public function enqueue_reco_assets( $hook ) {
		if ( 'toplevel_page_ai-commerce-copilot' !== $hook ) {
			return;
		}

		// CP2A-12 (owner observation): Ask Reco's launcher is injected by
		// its own JS independent of any PHP-rendered anchor (see reco.js),
		// so it floated over the onboarding hero even before any
		// commercial connection existed -- nothing it could meaningfully
		// answer yet (no synced catalog, no tracking, no recommendation
		// activity). Not enqueuing the script/style at all is the
		// simplest correct gate; reuses the EXACT same condition
		// render_page() uses to show the onboarding hero instead of the
		// normal dashboard, so the two can never disagree about what
		// "onboarding incomplete" means.
		// The launcher is available in every plan state. Its local answers (setup status, readiness, privacy, configuration help) need no plan, and the questions
		// that need the hosted service are refused by Ask Reco itself, locally and without a request.
		wp_enqueue_style(
			'aicc-reco',
			AICC_PLUGIN_URL . 'assets/css/reco.css',
			array(),
			AICC_VERSION
		);

		// Avatar image URLs can't be known at CSS-authoring time
		// (AICC_PLUGIN_URL is a runtime constant). Previously passed as CSS
		// custom properties for background-image; moved to the JS `images`
		// config below instead (2026-07-30 fix) -- a real image element
		// can detect and recover from a failed image load (its error
		// event), a CSS background-image cannot, and a blank/broken avatar
		// was exactly the bug being fixed here.
		$reco_images_url = AICC_PLUGIN_URL . 'assets/images/reco/';

		// Round 4 (2026-07-30), owner requirement: "Do not show a prompt
		// that implies no recommendations if recommendations are already
		// available." Uses ONLY the cheap local context (the same fields
		// get_reco_context() already reads -- no extra network call on
		// every Dashboard page load) to choose between two honest starter
		// sets. A finer 3rd/4th tier (distinct prompts for "impressions
		// but no clicks" / "clicks but no orders") would need the same
		// live impression/click/order counts why_no_recommendations
		// fetches on-demand -- deliberately NOT fetched here, since that
		// would add a live backend call to every single Dashboard page
		// load just to phrase 3 suggestion chips. Once the merchant asks
		// (via either starter chip below or free text), why_no_
		// recommendations' own branch logic still walks those finer
		// stages correctly -- only the pre-selected chip wording is
		// coarser than the full diagnostic.
		$reco_ctx = self::get_reco_context();
		$reco_setup_incomplete = ! $reco_ctx['is_connected']
			|| ! $reco_ctx['products_synced']
			|| ! $reco_ctx['widget_configured']
			|| 'verified_recent' !== $reco_ctx['widget_storefront_status'];
		// Conversation-experience round (2026-07-31): a 4th starter added to
		// both sets -- the capability explorer -- so "what can Reco even do"
		// is always one tap away from the very first screen, per this
		// round's "starting experience" requirement, without inventing a
		// separate always-visible UI element for it.
		$reco_starter_prompts = $reco_setup_incomplete
			? array(
				__( 'Why are there no recommendations yet?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What setup step is missing?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Is the Widget configured?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' ),
			)
			: array(
				__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
				__( 'What is my biggest opportunity?', 'copilt-recommendations-for-woocommerce' ),
				__( 'Give me one quick win.', 'copilt-recommendations-for-woocommerce' ),
				__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' ),
			);
		$reco_welcome = self::reco_welcome_text( $reco_setup_incomplete );

		wp_enqueue_script(
			'aicc-reco',
			AICC_PLUGIN_URL . 'assets/js/reco.js',
			array(),
			AICC_VERSION,
			true
		);

		wp_localize_script( 'aicc-reco', 'aiccReco', array(
			'nonce'   => wp_create_nonce( 'aicc_admin_nonce' ),
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'userId'  => get_current_user_id(),
			// Owner feedback (2026-07-30, real screenshot): some assistant
			// messages rendered a blank/empty avatar -- traced to the
			// 'neutral' state's CSS having no image at all by design
			// (background-image: none), and to background-images in
			// general having no built-in error handling if a request ever
			// fails. Fixed by rendering real <img> elements in JS with an
			// onerror fallback that retries the real neutral Reco face
			// before ever touching a generic mark. Owner feedback
			// (2026-07-30): "Do NOT use the generic site/product icon as
			// Reco's face... prefer a real Reco-based fallback" -- these 3
			// images are now real, face-cropped stills from the actual
			// Reco character illustrations (see the images/reco folder of
			// the plugin's source tree), not the
			// plugin's generic logomark. 'neutral' (a calm, smiling crop)
			// replaces the old 'thinking' state -- collapsed into one
			// state since both used the identical underlying image; see
			// class-aicc-reco.php's reco_state assignments (only
			// neutral/concerned/celebrate exist now, matching exactly the
			// 3 real assets available, no state without a real face).
			// The Reco mascot pictures are not part of the WordPress.org build (docs/distribution-profiles.md): when a file is missing, `images`
			// is empty and reco.js draws the plugin's own logomark instead (its existing "no image configured" path). Never a broken image.
			'images'  => self::reco_mascot_images( $reco_images_url ),
			'strings' => array(
				'launcherLabel'  => __( 'Ask Reco', 'copilt-recommendations-for-woocommerce' ),
				'panelLabel'     => __( 'Ask Reco', 'copilt-recommendations-for-woocommerce' ),
				'roleLabel'      => __( 'Your store advisor', 'copilt-recommendations-for-woocommerce' ),
				'welcome'        => $reco_welcome,
				'inputLabel'     => __( 'Type a question for Reco', 'copilt-recommendations-for-woocommerce' ),
				'inputPlaceholder' => __( 'Choose a question above, or type a short one…', 'copilt-recommendations-for-woocommerce' ),
				'send'           => __( 'Send', 'copilt-recommendations-for-woocommerce' ),
				'close'          => __( 'Close', 'copilt-recommendations-for-woocommerce' ),
				'reset'          => __( 'Clear conversation', 'copilt-recommendations-for-woocommerce' ),
				'newConversation'=> __( 'New conversation', 'copilt-recommendations-for-woocommerce' ),
				'expand'         => __( 'Expand', 'copilt-recommendations-for-woocommerce' ),
				'collapse'       => __( 'Collapse', 'copilt-recommendations-for-woocommerce' ),
				'thinking'       => __( 'One moment…', 'copilt-recommendations-for-woocommerce' ),
				'viewEvidence'   => __( 'View details', 'copilt-recommendations-for-woocommerce' ),
				'howIKnow'       => __( 'How I know', 'copilt-recommendations-for-woocommerce' ),
				'whyItMatters'   => __( 'Why it matters', 'copilt-recommendations-for-woocommerce' ),
				'nextAction'     => __( 'Next action', 'copilt-recommendations-for-woocommerce' ),
				'recommendedAction' => __( 'Recommended action', 'copilt-recommendations-for-woocommerce' ),
				'likelyReason'   => __( 'Most likely reason', 'copilt-recommendations-for-woocommerce' ),
				// Response-Composition Card Semantics round (2026-09-02):
				// two new labels for the priority_issue and action_plan
				// card types (see class-aicc-reco.php's build_priority_issue_card()/
				// build_action_plan_card()) -- every other label these new
				// cards need (a "why" block, a "next step" block) reuses an
				// existing label above rather than adding a near-duplicate.
				'whyFirst'       => __( 'Why this comes first', 'copilt-recommendations-for-woocommerce' ),
				'resolvedWhen'   => __( "How you'll know it's resolved", 'copilt-recommendations-for-woocommerce' ),
				'genericError'   => __( 'Something went wrong. Please try again.', 'copilt-recommendations-for-woocommerce' ),
				'networkError'   => __( 'Could not reach the server. Please check your connection and try again.', 'copilt-recommendations-for-woocommerce' ),
				'starterPrompts' => $reco_starter_prompts,
				// Localization-closure round (2026-08-01): 'What I checked'/
				// "What's missing" (limited_data card) and the pivot-chip
				// anti-repeat rotation were previously hardcoded literal
				// English strings directly in reco.js, bypassing this
				// localization object entirely -- a real bug found by live
				// Hebrew testing (would have shown untranslatable English
				// fragments inside an otherwise-Hebrew response). Fixed by
				// routing both through this same `t.*` mechanism as every
				// other client-side string.
				'whatIChecked'   => __( 'What I checked', 'copilt-recommendations-for-woocommerce' ),
				'whatsMissing'   => __( "What's missing", 'copilt-recommendations-for-woocommerce' ),
				'pivotRotation'  => array(
					__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ),
					__( 'Are there any blockers?', 'copilt-recommendations-for-woocommerce' ),
					__( 'What can you help me with?', 'copilt-recommendations-for-woocommerce' ),
					__( "What's performing well?", 'copilt-recommendations-for-woocommerce' ),
				),
			),
		) );
	}

	// -------------------------------------------------------------------------
	// Admin action handler (recalculate attribution)
	// -------------------------------------------------------------------------

	public function handle_admin_actions() {
		// $_REQUEST (not $_GET): the original recalculation actions are plain
		// GET links, but B6's create-override/update-scoring-config actions
		// submit several fields via a real POST form -- the action/nonce
		// themselves are read identically either way, matching how
		// check_admin_referer() below already reads its nonce from $_REQUEST.
		$received_action = isset( $_REQUEST['aicc_action'] ) && is_string( $_REQUEST['aicc_action'] )
			? sanitize_key( wp_unslash( $_REQUEST['aicc_action'] ) )
			: '';

		$action_nonces = array(
			self::ATTRIBUTION_ACTION             => self::ATTRIBUTION_NONCE_ACTION,
			self::PRODUCT_PAIRS_ACTION           => self::PRODUCT_PAIRS_NONCE_ACTION,
			self::CONNECT_STORE_ACTION           => self::CONNECT_STORE_NONCE_ACTION,
			self::REGISTER_SEPARATE_STORE_ACTION => self::REGISTER_SEPARATE_STORE_NONCE_ACTION,
			self::CREATE_OVERRIDE_ACTION         => self::CREATE_OVERRIDE_NONCE_ACTION,
			self::DELETE_OVERRIDE_ACTION         => self::DELETE_OVERRIDE_NONCE_ACTION,
			self::UPDATE_SCORING_CONFIG_ACTION   => self::UPDATE_SCORING_CONFIG_NONCE_ACTION,
			self::EXPORT_PRODUCTS_CSV_ACTION     => self::EXPORT_PRODUCTS_CSV_NONCE_ACTION,
			self::LICENSE_ACTIVATE_ACTION        => self::LICENSE_ACTIVATE_NONCE_ACTION,
			self::LICENSE_RETRY_ACTION           => self::LICENSE_RETRY_NONCE_ACTION,
			self::DATA_ACK_ACTION                => self::DATA_ACK_NONCE_ACTION,
			self::WITHDRAW_ACK_ACTION            => self::WITHDRAW_ACK_NONCE_ACTION,
		);

		// Per-action required capability -- every action defaults to
		// manage_options except REGISTER_SEPARATE_STORE_ACTION and the B6
		// merchant-knowledge actions, which the backend's own documented
		// contract (RFC §14) requires manage_woocommerce for.
		//
		// UI/UX and Semantic Cold-Start Completion Round (§8): ATTRIBUTION_ACTION
		// ("Refresh AI Metrics") and PRODUCT_PAIRS_ACTION ("Rebuild Product
		// Pairs") relaxed from the manage_options default to manage_woocommerce
		// here too -- both are bounded, idempotent, safe recalculation
		// requests against the Store's OWN already-authenticated Backend
		// connection (see run_attribution_recalculate()/
		// run_product_pairs_recalculate() -- neither accepts any
		// merchant-supplied input beyond the nonce, neither touches
		// credentials/identity/Store registration), matching this round's
		// explicit "Shop Manager may initiate a safe cache refresh" /
		// "safe catalog synchronization" requirement.
		$action_capabilities = array(
			self::ATTRIBUTION_ACTION              => 'manage_woocommerce',
			self::PRODUCT_PAIRS_ACTION            => 'manage_woocommerce',
			self::REGISTER_SEPARATE_STORE_ACTION => 'manage_woocommerce',
			self::CREATE_OVERRIDE_ACTION          => 'manage_woocommerce',
			self::DELETE_OVERRIDE_ACTION          => 'manage_woocommerce',
			self::UPDATE_SCORING_CONFIG_ACTION    => 'manage_woocommerce',
			self::EXPORT_PRODUCTS_CSV_ACTION      => 'manage_woocommerce',
			self::LICENSE_ACTIVATE_ACTION         => 'manage_woocommerce',
			self::LICENSE_RETRY_ACTION            => 'manage_woocommerce',
			self::DATA_ACK_ACTION                 => 'manage_woocommerce',
		);

		if ( ! isset( $action_nonces[ $received_action ] ) ) {
			return;
		}

		$nonce_action = $action_nonces[ $received_action ];
		$capability   = $action_capabilities[ $received_action ] ?? 'manage_options';

		$can_manage_options = current_user_can( $capability );
		$nonce_exists       = isset( $_REQUEST['aicc_nonce'] ) && is_string( $_REQUEST['aicc_nonce'] ) && '' !== $_REQUEST['aicc_nonce'];
		$nonce              = $nonce_exists
			? sanitize_text_field( wp_unslash( $_REQUEST['aicc_nonce'] ) )
			: '';

		// a logged-out request writes no log line (anyone could flood the log otherwise).
		if ( is_user_logged_in() && ( ! $can_manage_options || ! $nonce_exists || ! wp_verify_nonce( $nonce, $nonce_action ) ) ) {
			$this->log_admin_action_security_failure(
				$received_action,
				$nonce_exists,
				$can_manage_options,
				$nonce_action
			);
		}

		if ( ! $can_manage_options ) {
			wp_die(
				esc_html__( 'You do not have permission to run this recalculation.', 'copilt-recommendations-for-woocommerce' ),
				'',
				array( 'response' => 403 )
			);
		}

		check_admin_referer( $nonce_action, 'aicc_nonce' );

		// WordPress.org profile: every action that starts talking to AICC waits for the merchant's acknowledgement of what is sent (aicc_data_ack_at). The tick may come with
		// this very request (the recovery-key form carries the checkbox); otherwise nothing is sent and the merchant is told why.
		$ack_ticked = isset( $_POST['aicc_data_ack'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['aicc_data_ack'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the action's nonce was verified just above.
		if ( self::WITHDRAW_ACK_ACTION === $received_action ) {
			// only the button of the plugin page (a form POST) withdraws; a link (GET, HEAD) with a valid nonce does not.
			if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) ) {
				wp_die( esc_html__( 'The confirmation can only be withdrawn with the button on the plugin page.', 'copilt-recommendations-for-woocommerce' ), '', array( 'response' => 405 ) );
			}
			// Directory profile only; administrators only (the capability map above defaults to manage_options); the action's nonce was verified by check_admin_referer().
			if ( self::connect_acknowledgement_required() ) {
				self::withdraw_data_ack();
				$this->redirect_after_admin_action( 'aicc_license_ok', __( 'Confirmation withdrawn. Sending to Copilt is paused until you confirm again.', 'copilt-recommendations-for-woocommerce' ) );
			} else {
				$this->redirect_after_admin_action( 'aicc_license_err', __( 'Nothing to withdraw in this version.', 'copilt-recommendations-for-woocommerce' ) );
			}
			return;
		}
		if ( self::DATA_ACK_ACTION === $received_action ) {
			if ( $ack_ticked && self::ack_for_request( true ) ) {
				$this->redirect_after_admin_action( 'aicc_license_ok', __( 'Thank you. Copilt may now connect and sync this store as described.', 'copilt-recommendations-for-woocommerce' ) );
			} else {
				$this->redirect_after_admin_action( 'aicc_license_err', self::data_ack_required_message() );
			}
			return;
		}
		if ( in_array( $received_action, array( self::CONNECT_STORE_ACTION, self::LICENSE_ACTIVATE_ACTION, self::LICENSE_RETRY_ACTION, self::REGISTER_SEPARATE_STORE_ACTION ), true ) && ! self::ack_for_request( $ack_ticked ) ) {
			$this->redirect_after_admin_action( 'aicc_license_err', self::data_ack_required_message() );
			return;
		}

		if ( self::CONNECT_STORE_ACTION === $received_action ) {
			$result = $this->run_connect_store();
			if ( $result['ok'] ) {
				$this->redirect_after_admin_action( 'aicc_connect_ok', $result['message'] );
			} else {
				$this->redirect_after_admin_action( 'aicc_connect_err', $result['message'] );
			}
			return;
		}

		if ( self::LICENSE_ACTIVATE_ACTION === $received_action ) {
			// The raw key lives only in this local $_POST read -- passed
			// straight into AICC_License_Client::activate(), never
			// assigned to any option/transient/notice (CP2A-5 §2/§18).
			$submitted_key = isset( $_POST['aicc_license_key'] ) ? trim( (string) wp_unslash( $_POST['aicc_license_key'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a secret: used for one request to the licensing service, never echoed or stored; sanitizing would alter a key that contains %xx or angle brackets.
			$result        = AICC_License_Client::activate( $submitted_key );
			if ( ! empty( $result['ok'] ) ) {
				$this->redirect_after_admin_action( 'aicc_license_ok', $result['message'] );
			} else {
				$this->redirect_after_admin_action( 'aicc_license_err', $result['message'] );
			}
			return;
		}

		if ( self::LICENSE_RETRY_ACTION === $received_action ) {
			$result = AICC_License_Client::retry_backend_connection( isset( $_REQUEST['aicc_fresh'] ) && '1' === sanitize_text_field( wp_unslash( $_REQUEST['aicc_fresh'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification -- the action's nonce was verified above
			if ( ! empty( $result['redirect'] ) ) {
				wp_redirect( esc_url_raw( $result['redirect'] ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The Control Plane's own connect page (a different host); the URL comes from the configured licensing endpoint.
				exit;
			}
			if ( ! empty( $result['ok'] ) ) {
				$this->redirect_after_admin_action( 'aicc_license_ok', $result['message'] );
			} else {
				$this->redirect_after_admin_action( 'aicc_license_err', $result['message'] );
			}
			return;
		}

		if ( self::REGISTER_SEPARATE_STORE_ACTION === $received_action ) {
			$result = $this->run_register_as_separate_store();
			if ( $result['ok'] ) {
				$this->redirect_after_admin_action( 'aicc_connect_ok', $result['message'] );
			} else {
				$this->redirect_after_admin_action( 'aicc_connect_err', $result['message'] );
			}
			return;
		}

		if ( self::PRODUCT_PAIRS_ACTION === $received_action ) {
			$result = $this->run_product_pairs_recalculate();
			if ( $result['ok'] ) {
				$this->redirect_after_admin_action( 'aicc_pairs_ok', $result['message'] );
			} else {
				$this->redirect_after_admin_action( 'aicc_pairs_err', $result['message'] );
			}
			return;
		}

		if ( self::CREATE_OVERRIDE_ACTION === $received_action ) {
			$result = $this->run_create_override();
			if ( $result['ok'] ) {
				$this->redirect_after_admin_action( 'aicc_override_ok', $result['message'] );
			} else {
				$this->redirect_after_admin_action( 'aicc_override_err', $result['message'] );
			}
			return;
		}

		if ( self::DELETE_OVERRIDE_ACTION === $received_action ) {
			$result = $this->run_delete_override();
			if ( $result['ok'] ) {
				$this->redirect_after_admin_action( 'aicc_override_ok', $result['message'] );
			} else {
				// §36 follow-up: a failed delete used to share the create
				// path's error notice key, so the banner always read
				// "Override could not be saved:" even for a delete failure --
				// a distinct notice key so the copy can say "removed" instead.
				$this->redirect_after_admin_action( 'aicc_override_delete_err', $result['message'] );
			}
			return;
		}

		if ( self::UPDATE_SCORING_CONFIG_ACTION === $received_action ) {
			$result = $this->run_update_scoring_config();
			if ( $result['ok'] ) {
				$this->redirect_after_admin_action( 'aicc_scoring_ok', $result['message'] );
			} else {
				$this->redirect_after_admin_action( 'aicc_scoring_err', $result['message'], $result['field'] ?? '' );
			}
			return;
		}

		if ( self::EXPORT_PRODUCTS_CSV_ACTION === $received_action ) {
			// Success streams the CSV directly and exit()s inside
			// run_export_products_csv() -- only a failure array is ever
			// returned to this point, so there is no "_ok" redirect branch
			// to wire up here (unlike every other action above).
			$result = $this->run_export_products_csv();
			$this->redirect_after_admin_action( 'aicc_export_err', $result['message'] );
			return;
		}

		$result = $this->run_attribution_recalculate();
		if ( $result['ok'] ) {
			$this->redirect_after_admin_action( 'aicc_recalc_ok', $result['message'] );
		} else {
			$this->redirect_after_admin_action( 'aicc_recalc_err', $result['message'] );
		}
	}

	private function log_admin_action_security_failure( $received_action, $nonce_exists, $can_manage_options, $nonce_action ) {
		$message = sprintf(
			'[admin-action] security check failed | received_aicc_action=%s | aicc_nonce_exists=%s | can_manage_options=%s | expected_nonce_action=%s',
			$received_action ?: '(missing)',
			$nonce_exists ? 'yes' : 'no',
			$can_manage_options ? 'yes' : 'no',
			$nonce_action
		);

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning(
				$message,
				array( 'source' => 'ai-commerce-copilot' )
			);
			return;
		}

		error_log( '[Copilt] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}

	// One-time flash message, stored server-side keyed to the current user —
	// deliberately NOT baked into the redirect query string. A query-string
	// flash message (the previous approach) survives page refreshes, browser
	// back/forward navigation, and bookmarking: whoever revisits that exact
	// URL sees the SAME notice again, even long after the underlying
	// condition changed (e.g. a merchant re-viewing/refreshing an old
	// "could not connect" URL from before a backend fix keeps seeing that
	// stale failure forever, with no new attempt ever having been made). A
	// transient is read-and-deleted on the very next admin page load, so it
	// can only ever reflect the single most recent action.
	private function redirect_after_admin_action( $message_key, $message, $field = '' ) {
		// $field (Stage 1B-R2I Advanced Settings redesign, Section 15): the
		// POST field name of the ONE setting a validation failure applies
		// to, when known (currently only run_update_scoring_config()'s two
		// numeric-validation failures populate this) -- lets the notice
		// render an inline, field-level error instead of only a page-top
		// banner. Optional and empty for every other action, which keep
		// their existing page-top-only presentation unchanged.
		set_transient(
			$this->notice_transient_key(),
			array( 'key' => $message_key, 'message' => $message, 'field' => $field ),
			5 * MINUTE_IN_SECONDS
		);

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::MENU_SLUG ) );
		exit;
	}

	private function notice_transient_key() {
		return 'aicc_admin_notice_' . get_current_user_id();
	}

	private function run_attribution_recalculate() {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'ok' => false, 'message' => 'Connect Store first.' );
		}
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'ok' => false, 'message' => 'Connect your Copilt account first. Nothing is sent to Copilt until your plan is active.' );
		}

		$store_id = AICC_API_Client::get_store_id();

		$base_url = AICC_API_Client::get_base_url();
		$url      = $base_url . '/v1/attribution/recalculate'
			. '?store_id=' . rawurlencode( $store_id )
			. '&days=30';

		$response = wp_remote_post( $url, array(
			'timeout' => 30,
			'headers' => AICC_API_Client::get_auth_headers( array( 'Content-Type' => 'application/json' ) ),
			'body'    => '',
		) );

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'message' => $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code === 200 ) {
			$count = (int) ( $data['conversions_created'] ?? 0 );
			// Independent-review finding (Ask Reco Metric Picker round,
			// 2026-08-29): a merchant clicking this button gets the FRESH
			// number immediately on the Dashboard (render_performance_
			// section() always calls fetch_dashboard_summary() uncached),
			// but Ask Reco's own get_recommendation_metrics_snapshot()
			// (used by response_metric_detail()/why_no_recommendations/
			// performance_funnel/etc.) caches for up to 5 minutes -- a
			// merchant who immediately asks Ask Reco to explain the exact
			// metric they just refreshed could be told the STALE pre-
			// refresh number, directly contradicting this round's own
			// "DASHBOARD VALUE == ASK RECO VALUE" invariant in the single
			// most likely real trigger for it to matter. Clearing this
			// transient here (the one place this data is known to have
			// just genuinely changed) keeps the normal 5-minute cache
			// window everywhere else, which is an accepted, pre-existing,
			// already-disclosed tradeoff (get_recommendation_metrics_
			// snapshot()'s own docblock).
			delete_transient( 'aicc_reco_metrics_snapshot' );
			return array(
				'ok'      => true,
				// Production Readiness Closure round (2026-07-30),
				// Workstream E: this merchant-facing admin notice was
				// never wrapped in __()/sprintf(__()) at all -- a real
				// i18n audit finding, not translatable in its prior form.
				'message' => sprintf(
					/* translators: %d: number of conversions created */
					_n( 'Attribution recalculated. %d conversion created.', 'Attribution recalculated. %d conversions created.', $count, 'copilt-recommendations-for-woocommerce' ),
					$count
				),
			);
		}

		return array( 'ok' => false, 'message' => $this->format_backend_error( $code, wp_remote_retrieve_body( $response ) ) );
	}

	private function run_product_pairs_recalculate() {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'ok' => false, 'message' => __( 'Connect Store first.', 'copilt-recommendations-for-woocommerce' ) );
		}
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'ok' => false, 'message' => 'Connect your Copilt account first. Nothing is sent to Copilt until your plan is active.' );
		}

		$store_id = AICC_API_Client::get_store_id();

		$base_url = AICC_API_Client::get_base_url();
		$url      = $base_url . '/v1/recommendations/recalculate-pairs'
			. '?store_id=' . rawurlencode( $store_id );

		$response = wp_remote_post( $url, array(
			'timeout' => 30,
			'headers' => AICC_API_Client::get_auth_headers( array( 'Content-Type' => 'application/json' ) ),
			'body'    => '',
		) );

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'message' => $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code === 200 ) {
			$pairs  = (int) ( $data['pairs_calculated'] ?? 0 );
			$orders = (int) ( $data['orders_processed'] ?? 0 );
			return array(
				'ok'      => true,
				// Not wrapped in __() at all before this round -- a real
				// i18n audit finding. Two independent counts in one
				// sentence have no native WordPress dual-plural helper;
				// "pair(s)"/"order(s)" is kept as the simplest translatable
				// form rather than a more complex nested-_n() sentence.
				'message' => sprintf(
					/* translators: 1: number of product pairs recalculated, 2: number of orders processed */
					__( 'Product pairs recalculated. %1$d pair(s) from %2$d order(s).', 'copilt-recommendations-for-woocommerce' ),
					$pairs,
					$orders
				),
			);
		}

		return array( 'ok' => false, 'message' => $this->format_backend_error( $code, wp_remote_retrieve_body( $response ) ) );
	}

	/**
	 * Stage 1B-R2K Phase D13-D16 -- Product Analytics CSV export. Unlike
	 * every other run_*() action above, this method does not return an
	 * 'ok' => true array on success: it streams the Backend's CSV response
	 * straight back to the browser and exit()s, so the merchant's GET
	 * request resolves as a native file download rather than a redirect
	 * back to the settings page. Only the failure path returns (an
	 * 'ok' => false array), which handle_admin_actions() redirects with
	 * the same page-top-notice convention as every other action.
	 *
	 * wp_remote_get() is blocking -- the full CSV body is buffered in PHP
	 * memory before this function ever writes a byte to the browser, so a
	 * Backend timeout/connection-drop mid-response can never result in a
	 * truncated file being presented to the merchant as a successful
	 * download (Phase D18's "no corrupt partial file" requirement): either
	 * the whole body arrives and is emitted, or is_wp_error()/a non-200
	 * status is caught below and nothing is written at all.
	 */
	private function run_export_products_csv() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- the admin-action router checks the capability and check_admin_referer() before it calls this method.
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'ok' => false, 'message' => __( 'Connect Store first.', 'copilt-recommendations-for-woocommerce' ) );
		}
		// Production 9: the export is the Backend's paid analytics. Same rule and same wording as the other Backend actions.
		if ( ! AICC_Commercial_Gate::merchant_data_reads_allowed() ) {
			return array( 'ok' => false, 'message' => 'Connect your Copilt account first. Nothing is sent to Copilt until your plan is active.' );
		}

		$days_raw      = isset( $_REQUEST['aicc_days'] ) ? absint( wp_unslash( $_REQUEST['aicc_days'] ) ) : 30;
		$allowed_days  = array( 7, 30, 90 );
		$days          = in_array( $days_raw, $allowed_days, true ) ? $days_raw : 30;

		$url = AICC_API_Client::get_base_url() . '/v2/analytics/export/products.csv?days=' . $days;

		$response = wp_remote_get( $url, array(
			// Longer than the other actions' 10-30s timeouts: a full-catalog
			// aggregation is the single slowest request this plugin makes.
			// See docs/momentum-r2-release-candidate.md's R2K section for the
			// measured generation time at 20,000 products this was sized against.
			'timeout' => 60,
			'headers' => AICC_API_Client::get_auth_headers(),
		) );

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'message' => $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return array( 'ok' => false, 'message' => $this->format_backend_error( $code, wp_remote_retrieve_body( $response ) ) );
		}

		$body = wp_remote_retrieve_body( $response );

		// Phase E review finding: a 200 response with an empty/malformed
		// body must never be streamed to the browser as if it were a
		// successful export -- a real export always has at least a BOM +
		// header row, even for a store with zero products, so an empty
		// body here means something upstream went wrong and this should
		// fail loudly via the normal error-notice path instead of quietly
		// handing the merchant a corrupt 0-byte "CSV."
		if ( '' === $body ) {
			return array( 'ok' => false, 'message' => __( 'The export came back empty. Please try again.', 'copilt-recommendations-for-woocommerce' ) );
		}

		// The Backend is the authoritative source for "today" (its own
		// server clock), so its Content-Disposition filename is reused
		// as-is rather than recomputed here, which could disagree by a
		// day at a UTC-midnight boundary. basename() strips any path
		// component defensively. str_replace() of `"` is redundant
		// defense-in-depth, not a fix for a demonstrated issue: the
		// extraction regex's [^"]+ capture group already cannot contain a
		// literal quote character (verified), so $matches[1] can never
		// smuggle one in today -- but stripping it here too costs nothing
		// and keeps that guarantee from depending solely on this one
		// regex never being loosened in the future.
		$filename = '';
		$content_disposition = wp_remote_retrieve_header( $response, 'content-disposition' );
		if ( is_string( $content_disposition ) && preg_match( '/filename="([^"]+)"/', $content_disposition, $matches ) ) {
			$filename = basename( str_replace( '"', '', $matches[1] ) );
		}
		if ( '' === $filename ) {
			$now_ts   = time();
			$since_ts = $now_ts - ( $days * DAY_IN_SECONDS );
			$filename = sprintf( 'aicc-product-performance-%s-to-%s.csv', gmdate( 'Y-m-d', $since_ts ), gmdate( 'Y-m-d', $now_ts ) );
		}

		// K1 review finding (IMPORTANT): see the hidden
		// aicc_export_download_token field's own comment above and
		// admin-sync.js's own comment for the full download-completion-
		// detection rationale. Only ever echoes back a token the client
		// itself generated and sent -- never derived from anything else,
		// so there is nothing here for a different request/tab to spoof
		// meaningfully (worst case, a stale/guessed token just makes the
		// JS poll resolve early for a download that isn't this one, which
		// only affects that same browser's own button-disabled state, not
		// any data). preg_replace strips it down to a safe token-shaped
		// string defensively before it ever reaches a Set-Cookie header.
		$download_token = isset( $_REQUEST['aicc_export_download_token'] )
			? preg_replace( '/[^a-zA-Z0-9]/', '', sanitize_text_field( wp_unslash( $_REQUEST['aicc_export_download_token'] ) ) )
			: '';
		if ( '' !== $download_token ) {
			setcookie( 'aicc_export_download_token', $download_token, time() + 120, COOKIEPATH ? COOKIEPATH : '/' );
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . strlen( $body ) );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw CSV bytes proxied verbatim from the Backend's own already-sanitized export response, not HTML.
		exit;
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
	}

	// -------------------------------------------------------------------------
	// Recommendation Engine v2 (B6) — Merchant Recommendation Overrides /
	// Store Scoring Config. Products are referenced by their WooCommerce
	// post id (external_product_id) throughout -- the plugin has no reason
	// to ever know the backend's own internal product UUID, and the backend
	// resolves external ids server-side (see aicc-backend routers/overrides.py).
	// -------------------------------------------------------------------------

	private function run_create_override() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- the admin-action router checks the capability and check_admin_referer() before it calls this method.
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'ok' => false, 'message' => 'Connect Store first.' );
		}
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'ok' => false, 'message' => 'Connect your Copilt account first. Nothing is sent to Copilt until your plan is active.' );
		}

		$source_id = isset( $_POST['aicc_source_product_id'] ) ? sanitize_text_field( wp_unslash( $_POST['aicc_source_product_id'] ) ) : '';
		$target_id = isset( $_POST['aicc_target_product_id'] ) ? sanitize_text_field( wp_unslash( $_POST['aicc_target_product_id'] ) ) : '';
		$type      = isset( $_POST['aicc_override_type'] ) ? sanitize_key( wp_unslash( $_POST['aicc_override_type'] ) ) : '';
		$note      = isset( $_POST['aicc_override_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['aicc_override_note'] ) ) : '';
		$expires   = isset( $_POST['aicc_override_expires_at'] ) ? sanitize_text_field( wp_unslash( $_POST['aicc_override_expires_at'] ) ) : '';

		if ( '' === $source_id ) {
			return array( 'ok' => false, 'message' => 'Choose a product for this override.' );
		}

		// R2H closure addendum: defense-in-depth allow-list, flagged
		// independently by this round's own security review (self-review
		// + reviewer U16) as a real, if pre-existing (not introduced this
		// round -- the <select> only ever offered these 4 values, but
		// nothing PHP-side enforced that against a forged request), gap.
		// The Backend is still the authoritative enforcement point (its
		// own Pydantic Literal/DB CHECK constraint reject anything else
		// with a 422/400, verified in the R2H closure research pass) --
		// this only makes the Plugin fail the same way faster and with a
		// clearer message, it does not change what the Backend accepts.
		$valid_override_types = array( 'pin', 'exclude', 'prefer', 'deprioritize' );
		if ( ! in_array( $type, $valid_override_types, true ) ) {
			return array( 'ok' => false, 'message' => 'Choose a valid override action.' );
		}

		$body = array(
			'source_external_product_id' => $source_id,
			'override_type'              => $type,
			// Self-reported, never independently verified -- RFC §14's own
			// caveat (the backend authenticates the store, not this WP user).
			'created_by'                 => wp_get_current_user()->display_name,
		);
		if ( '' !== $target_id ) {
			$body['target_external_product_id'] = $target_id;
		}
		if ( '' !== $note ) {
			$body['note'] = $note;
		}
		if ( '' !== $expires ) {
			// <input type="date"> gives YYYY-MM-DD; treat as end-of-day UTC.
			$body['expires_at'] = $expires . 'T23:59:59Z';
		}

		$response = wp_remote_post( AICC_API_Client::get_base_url() . '/v2/overrides', array(
			'timeout' => 15,
			'headers' => AICC_API_Client::get_auth_headers( array( 'Content-Type' => 'application/json' ) ),
			'body'    => wp_json_encode( $body ),
		) );

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'message' => $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 201 === $code ) {
			// Admin-UX remediation round 2 (2026-08-27), real operator-
			// reproduced defect: this used to always return the same
			// unqualified "Override saved." regardless of whether the
			// live recommendation engine actually enforces overrides for
			// this store yet -- see are_overrides_currently_enforced()'s
			// own docblock for the full root-cause trace and live E2E
			// reproduction. The settings page's own hero panel already
			// discloses this truthfully; this per-action message now
			// matches it instead of silently implying full effect.
			//
			// Manual acceptance remediation, round 2B: the caveat text
			// itself was rewritten alongside are_overrides_currently_
			// enforced()'s own logic fix -- "not live for your store yet"
			// implied a not-yet-launched global feature, which stopped
			// being true once the Backend's legacy-path enforcement fix
			// landed. Independent review also caught the FIRST caveat
			// wording of this round pointing merchants at "contact
			// support" for something they can actually fix themselves
			// (see render_merchant_overrides()'s own updated comment) --
			// this transient notice names the real control by its own
			// on-page label instead (no markup here: this string passes
			// through redirect_after_admin_action() into a plain-text
			// admin notice, unlike the hero panel's own persistent copy
			// a few pixels away, which can safely link to it).
			// Independent review, manual acceptance remediation round 2B
			// (P1 finding): the 'disabled' (confirmed off) and 'unknown'
			// (couldn't confirm) statuses need different copy -- the first
			// names a real, actionable cause; the second must not, since
			// the checkbox may not be the reason at all.
			switch ( self::override_enforcement_status() ) {
				case 'enforced':
					$message = __( 'Override saved.', 'copilt-recommendations-for-woocommerce' );
					break;
				case 'disabled':
					$message = __( 'Override saved. It will not affect shoppers right now. The "Your rules & WooCommerce relationships" option is turned off under Recommendation Strategy below.', 'copilt-recommendations-for-woocommerce' );
					break;
				default:
					$message = __( 'Override saved. We could not confirm whether it is affecting shoppers right now. Check back shortly.', 'copilt-recommendations-for-woocommerce' );
			}
			return array( 'ok' => true, 'message' => $message );
		}

		return array(
			'ok'      => false,
			'message' => $this->describe_b6_backend_error( $code, wp_remote_retrieve_body( $response ) ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
	}

	private function run_delete_override() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- the admin-action router checks the capability and check_admin_referer() before it calls this method.
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'ok' => false, 'message' => 'Connect Store first.' );
		}
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'ok' => false, 'message' => 'Connect your Copilt account first. Nothing is sent to Copilt until your plan is active.' );
		}

		$override_id = isset( $_GET['override_id'] ) ? sanitize_text_field( wp_unslash( $_GET['override_id'] ) ) : '';
		if ( '' === $override_id || ! AICC_API_Client::is_valid_uuid( $override_id ) ) {
			return array( 'ok' => false, 'message' => 'Unknown override.' );
		}

		$response = wp_remote_request(
			AICC_API_Client::get_base_url() . '/v2/overrides/' . rawurlencode( $override_id ),
			array(
				'method'  => 'DELETE',
				'timeout' => 15,
				'headers' => AICC_API_Client::get_auth_headers(),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'message' => $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 204 === $code ) {
			return array( 'ok' => true, 'message' => 'Override removed.' );
		}

		return array(
			'ok'      => false,
			'message' => $this->describe_b6_backend_error( $code, wp_remote_retrieve_body( $response ) ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
	}

	// 429 (RFC §14: 100 override writes/hour/store), 422, and 400 validation
	// failures are all real, expected outcomes here -- not the same as a
	// backend connectivity failure -- so they get their own clear wording
	// rather than falling through to the generic error formatter.
	//
	// 422 specifically must NEVER reach AICC_API_Client::extract_error_message():
	// that helper expects `detail` to be a dict (`{"message": "..."}`) or a
	// scalar -- FastAPI's own native validation-error shape is instead a LIST
	// of `{type, loc, msg, ...}` objects (raised directly by Pydantic, before
	// this plugin's own manually-constructed error responses even apply), which
	// matches neither branch and falls through to returning the ENTIRE raw
	// JSON body as the "message" -- a confirmed raw-backend-error leak found
	// during this phase's own live verification, not a hypothetical.
	private function describe_b6_backend_error( $code, $body ) {
		if ( 429 === $code ) {
			return __( 'Too many changes in the last hour. Please wait a bit and try again.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( 422 === $code ) {
			return __( 'Invalid input. Please check the values and try again.', 'copilt-recommendations-for-woocommerce' );
		}
		return AICC_API_Client::extract_error_message( $body, $code );
	}

	// R2I redesign, Section 15/25 finding: this handler previously did NO
	// server-side validation at all beyond a bare numeric cast (`0 +
	// $value`) -- any string, including "0", a negative number, or
	// scientific notation, would silently reach the Backend PATCH
	// unchanged. The HTML5 min/max attributes on the form fields are a
	// UX nicety only, never a security boundary (any client can submit
	// this same POST directly, bypassing the browser entirely). Each
	// bound below matches the Backend's own schema validation
	// (schemas.py: gt=0 on every one of these fields, confirmed during
	// this round's own code-trace audit) plus a sane practical ceiling,
	// so a malformed value is rejected here with a clear message instead
	// of either silently corrupting the stored config or being rejected
	// opaquely by the Backend after the fact.
	private function scoring_config_field_bounds() {
		return array(
			'aicc_k_fbt'                     => array( 'api_key' => 'k_fbt', 'min' => 0.1, 'max' => 1000, 'label' => __( 'Purchase behavior influence', 'copilt-recommendations-for-woocommerce' ) ),
			'aicc_k_category'                => array( 'api_key' => 'k_category', 'min' => 0.1, 'max' => 1000, 'label' => __( 'Product/category relevance', 'copilt-recommendations-for-woocommerce' ) ),
			'aicc_half_life_days'             => array( 'api_key' => 'half_life_days', 'min' => 1, 'max' => 3650, 'label' => __( 'How quickly old buying behavior fades', 'copilt-recommendations-for-woocommerce' ) ),
			'aicc_price_ratio_guard_multiple' => array( 'api_key' => 'price_ratio_guard_multiple', 'min' => 1, 'max' => 1000, 'label' => __( 'Maximum price difference allowed', 'copilt-recommendations-for-woocommerce' ) ),
		);
	}

	private function run_update_scoring_config() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- the admin-action router checks the capability and check_admin_referer() before it calls this method.
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'ok' => false, 'message' => 'Connect Store first.' );
		}
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'ok' => false, 'message' => 'Connect your Copilt account first. Nothing is sent to Copilt until your plan is active.' );
		}

		$body = array();
		foreach ( $this->scoring_config_field_bounds() as $post_key => $rule ) {
			$raw = isset( $_POST[ $post_key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $post_key ] ) ) : '';
			if ( '' === $raw || ! is_numeric( $raw ) ) {
				return array(
					/* translators: %s: the human-readable field label */
					'ok' => false, 'message' => sprintf( __( '"%s" must be a number.', 'copilt-recommendations-for-woocommerce' ), $rule['label'] ),
					// 'field' (Stage 1B-R2I Advanced Settings redesign):
					// the POST field name, so the notice can be shown
					// inline next to this ONE setting, not only as a
					// page-top banner.
					'field' => $post_key,
				);
			}
			$value = 0 + $raw;
			if ( $value < $rule['min'] || $value > $rule['max'] ) {
				return array(
					'ok'      => false,
					/* translators: 1: field label, 2: minimum allowed value, 3: maximum allowed value */
					'message' => sprintf(
						/* translators: 1: setting label, 2: minimum value, 3: maximum value */ __( '"%1$s" must be between %2$s and %3$s.', 'copilt-recommendations-for-woocommerce' ),
						$rule['label'],
						$rule['min'],
						$rule['max']
					),
					'field'   => $post_key,
				);
			}
			$body[ $rule['api_key'] ] = $value;
		}
		$body['price_ranking_enabled'] = ! empty( $_POST['aicc_price_ranking_enabled'] );

		// R2I redesign: only historical_intelligence/merchant_knowledge/
		// business_rules are merchant-visible controls now (see
		// render_scoring_config()'s own finding: the other three keys have
		// no provider wired to them today). The removed keys' EXISTING
		// stored values are carried through unchanged here -- rather than
		// omitted or reset to a guessed default -- since this endpoint is
		// not confirmed to deep-merge a partial enabled_capabilities
		// object; reading the current config first and only changing what
		// the visible form actually controls is the safe assumption
		// regardless of the Backend's own merge semantics.
		//
		// S9 review finding: if this GET fails (transient network/timeout,
		// independent of whether the PATCH below would have succeeded),
		// silently proceeding with an EMPTY $current_capabilities would
		// omit all three preserved keys from the PATCH body on an
		// otherwise-ordinary save -- exactly the silent, partial-write
		// outcome the comment above says this whole read-first approach
		// exists to avoid. Abort instead: a merchant sees a clear "try
		// again" error rather than an unmodified save quietly corrupting
		// three settings they never touched.
		$current_config = $this->fetch_scoring_config();
		if ( ! is_array( $current_config ) ) {
			return array( 'ok' => false, 'message' => __( 'Could not load your current configuration to save safely. Please try again.', 'copilt-recommendations-for-woocommerce' ) );
		}
		$current_capabilities = ! empty( $current_config['enabled_capabilities'] ) && is_array( $current_config['enabled_capabilities'] )
			? $current_config['enabled_capabilities']
			: array();

		$visible_capability_keys = array( 'historical_intelligence', 'merchant_knowledge', 'business_rules' );
		$preserved_capability_keys = array( 'catalog_integrity', 'behavioral_intelligence', 'future_ai' );
		$enabled_capabilities = array();
		foreach ( $visible_capability_keys as $capability_key ) {
			$enabled_capabilities[ $capability_key ] = ! empty( $_POST[ 'aicc_capability_' . $capability_key ] );
		}
		foreach ( $preserved_capability_keys as $capability_key ) {
			if ( array_key_exists( $capability_key, $current_capabilities ) ) {
				$enabled_capabilities[ $capability_key ] = (bool) $current_capabilities[ $capability_key ];
			}
		}
		$body['enabled_capabilities'] = $enabled_capabilities;

		$response = wp_remote_request( AICC_API_Client::get_base_url() . '/v2/store-scoring-config', array(
			'method'  => 'PATCH',
			'timeout' => 15,
			'headers' => AICC_API_Client::get_auth_headers( array( 'Content-Type' => 'application/json' ) ),
			'body'    => wp_json_encode( $body ),
		) );

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'message' => $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			return array( 'ok' => true, 'message' => 'Scoring configuration saved.' );
		}

		return array(
			'ok'      => false,
			'message' => $this->describe_b6_backend_error( $code, wp_remote_retrieve_body( $response ) ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Stage 1B-R2K scalability closure: the Backend's GET /v2/overrides used
	 * to return every row for the store unconditionally; it now takes
	 * limit/offset and returns total_count/has_more (same contract as
	 * fetch_trend_watchlist_list()'s own pagination, not a new shape
	 * invented here). Requests the max page this UI ever shows in one shot
	 * (100 -- the "Show 3, then Show More reveals the rest already
	 * rendered" pattern needs the full page client-side, not a second
	 * server round-trip per click) and returns the full decoded response
	 * (not just the bare overrides array, as before) so the caller can
	 * render a "showing N of TOTAL" note when a store has more saved
	 * overrides than fit in one bounded page.
	 */
	private function fetch_overrides() {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'overrides' => array(), 'total_count' => 0, 'has_more' => false );
		}

		$response = wp_remote_get( AICC_API_Client::get_base_url() . '/v2/overrides?limit=100', array(
			'timeout' => 10,
			'headers' => AICC_API_Client::get_auth_headers(),
		) );

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return array( 'overrides' => array(), 'total_count' => 0, 'has_more' => false );
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return array( 'overrides' => array(), 'total_count' => 0, 'has_more' => false );
		}
		return array(
			'overrides'   => is_array( $data['overrides'] ?? null ) ? $data['overrides'] : array(),
			'total_count' => (int) ( $data['total_count'] ?? count( $data['overrides'] ?? array() ) ),
			'has_more'    => ! empty( $data['has_more'] ),
		);
	}

	private function fetch_scoring_config() {
		if ( ! AICC_API_Client::is_registered() ) {
			return null;
		}

		$response = wp_remote_get( AICC_API_Client::get_base_url() . '/v2/store-scoring-config', array(
			'timeout' => 10,
			'headers' => AICC_API_Client::get_auth_headers(),
		) );

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? $data : null;
	}

	// Manual "Connect Store" / "Retry Connection" button — forces an
	// immediate (non-throttled) registration attempt. Registration also runs
	// automatically on admin load and before every product sync
	// (AICC_API_Client::ensure_store_registered()); this button exists as a
	// merchant-visible retry affordance when the automatic attempt failed
	// (e.g. the backend was temporarily unreachable).
	private function run_connect_store() {
		$result = AICC_API_Client::ensure_store_registered( true );

		if ( ! $result['ok'] ) {
			return array(
				'ok'      => false,
				'message' => $result['message'] ?? 'Could not reach Copilt. Please retry.',
			);
		}

		return array( 'ok' => true, 'message' => 'Store connected successfully.' );
	}

	// Explicit recovery from a site_identity_mismatch (Phase B5.5, RFC
	// §14.1 binding correction #2) -- e.g. this installation is a
	// deliberate staging clone of a production site whose database
	// (including the production credential) was copied wholesale. The
	// existing credential is bound to the ORIGINAL site's origin and must
	// never be silently reused or overwritten; this discards it and
	// registers a brand new credential/store_id under the CURRENT site's
	// own origin instead. Never called automatically -- only from this
	// explicit, nonce-protected, manage_woocommerce-gated action.
	private function run_register_as_separate_store() {
		AICC_API_Client::reset_identity();
		$result = AICC_API_Client::ensure_store_registered( true );

		if ( ! $result['ok'] ) {
			return array(
				'ok'      => false,
				'message' => $result['message'] ?? 'Could not reach Copilt. Please retry.',
			);
		}

		return array( 'ok' => true, 'message' => 'Registered as a new, separate store.' );
	}

	private function format_backend_error( $code, $body ) {
		$message = '';
		$data    = json_decode( (string) $body, true );

		if ( is_array( $data ) ) {
			foreach ( array( 'detail', 'message', 'error' ) as $key ) {
				if ( ! empty( $data[ $key ] ) && is_scalar( $data[ $key ] ) ) {
					$message = (string) $data[ $key ];
					break;
				} elseif ( ! empty( $data[ $key ] ) && is_array( $data[ $key ] ) ) {
					/**
					 * DX13 review finding (found via the export route's own
					 * 429 rate-limit response, but this branch is shared by
					 * every Backend error this Plugin surfaces): the
					 * Backend's own established convention across every
					 * router --
					 * `detail={"error": "some_code", "message": "human
					 * text"}` -- is a genuine array, so it always fell
					 * through to a raw wp_json_encode() dump instead of
					 * ever reaching the scalar branch above (which only
					 * matches when detail ITSELF is a plain string).
					 * Previously reachable via ordinary, non-adversarial
					 * behavior -- e.g. two admin tabs open, or several
					 * export clicks within the rate-limit window -- and
					 * showed a merchant a raw
					 * {"error":"rate_limited","message":"..."} blob instead
					 * of a sentence. Prefer this shape's own `message`
					 * field when present; only fall back to raw JSON for a
					 * genuinely unstructured array (e.g. FastAPI/Pydantic's
					 * own validation-error LIST shape, which has no
					 * `message` key at all and is intentionally left
					 * unchanged here).
					 */
					if ( ! empty( $data[ $key ]['message'] ) && is_scalar( $data[ $key ]['message'] ) ) {
						$message = (string) $data[ $key ]['message'];
					} else {
						$message = wp_json_encode( $data[ $key ] );
					}
					break;
				}
			}
		} elseif ( is_string( $body ) && '' !== trim( $body ) ) {
			$message = trim( $body );
		}

		if ( '' === $message ) {
			return sprintf( 'Backend returned HTTP %d.', $code );
		}

		return sprintf( 'Backend returned HTTP %d: %s', $code, wp_strip_all_tags( $message ) );
	}

	// -------------------------------------------------------------------------
	// Admin menu
	// -------------------------------------------------------------------------

	/**
	 * Production Readiness Closure round (2026-07-30): relaxed from
	 * manage_options to manage_woocommerce, per an independent security
	 * review before this change. Every credential/identity-sensitive or
	 * destructive action reachable FROM this page (connect/register store,
	 * override CRUD, scoring config) already re-checks its own tighter
	 * capability independently inside handle_admin_actions()'s own
	 * $action_capabilities map -- this menu-level gate only ever
	 * controlled whether the page loads at all, not what a Shop Manager
	 * could do once inside it. A Shop Manager (manage_woocommerce, never
	 * manage_options by WordPress/WooCommerce default -- confirmed live
	 * via WP_Roles() on the sandbox) can now open the Dashboard and use
	 * the Tier-0 surfaces this role is meant to reach (view status, use
	 * Reco, trigger the already-manage_woocommerce-gated catalog sync);
	 * every manage_options-gated action still 403s for that role exactly
	 * as before, unchanged.
	 */
	public function add_menu_page() {
		add_menu_page(
			__( 'Copilt Recommendations for WooCommerce', 'copilt-recommendations-for-woocommerce' ),
			__( 'Copilt', 'copilt-recommendations-for-woocommerce' ),
			'manage_woocommerce',
			self::MENU_SLUG,
			array( $this, 'render_page' ),
			'dashicons-chart-line',
			56
		);
	}

	// -------------------------------------------------------------------------
	// Settings API registration
	// -------------------------------------------------------------------------

	public function register_settings() {
		register_setting(
			self::OPTION_GROUP,
			self::OPTION_NAME,
			array( 'sanitize_callback' => array( $this, 'sanitize' ) )
		);

		add_settings_section(
			'aicc_connection',
			__( 'Connection', 'copilt-recommendations-for-woocommerce' ),
			null,
			self::MENU_SLUG
		);

		add_settings_section(
			'aicc_behaviour',
			__( 'Behavior', 'copilt-recommendations-for-woocommerce' ),
			null,
			self::MENU_SLUG
		);

		// No 'api_key' settings field (Phase B5.5) — the credential is
		// generated and stored by the plugin itself, never merchant-entered.
		// Store connection status is shown via the 'store_connection' field
		// type / Store Status card instead.

		$this->add_field( 'tracking_enabled', array(
			'label'       => __( 'Enable Tracking', 'copilt-recommendations-for-woocommerce' ),
			'type'        => 'checkbox',
			'section'     => 'aicc_behaviour',
			'description' => __( 'Uncheck to pause all event collection without deactivating the plugin.', 'copilt-recommendations-for-woocommerce' ),
		) );

		$this->add_field( 'debug_mode', array(
			'label'       => __( 'Debug Mode', 'copilt-recommendations-for-woocommerce' ),
			'type'        => 'checkbox',
			'section'     => 'aicc_behaviour',
			'description' => __( 'Logs every event to the WooCommerce logger (Status → Logs → ai-commerce-copilot) and to the browser console.', 'copilt-recommendations-for-woocommerce' ),
		) );

		$this->add_field( 'operational_logging_enabled', array(
			'label'       => __( 'Operational Logging (Stage 1)', 'copilt-recommendations-for-woocommerce' ),
			'type'        => 'checkbox',
			'section'     => 'aicc_behaviour',
			'description' => __( 'Logs a small set of bounded operational events (relay attempted, mode served, fallback used, add-to-cart result) to the WooCommerce logger, independent of Debug Mode. Intended for a Stage 1 rollout observation window, not routine use.', 'copilt-recommendations-for-woocommerce' ),
		) );

		add_settings_section(
			'aicc_widget_appearance',
			__( 'Widget Appearance', 'copilt-recommendations-for-woocommerce' ),
			function () {
				echo '<p class="description">'
					. esc_html__( 'Control how the Frequently Bought Together widget is displayed on product pages.', 'copilt-recommendations-for-woocommerce' )
					. '</p>';
			},
			self::MENU_SLUG
		);

		$this->add_field( 'widget_layout', array(
			'label'       => __( 'Widget Layout', 'copilt-recommendations-for-woocommerce' ),
			'type'        => 'select',
			'section'     => 'aicc_widget_appearance',
			'description' => __( 'Vertical list stacks products in rows. Horizontal cards displays products side-by-side and collapses to a 2-column grid on mobile.', 'copilt-recommendations-for-woocommerce' ),
			'options'     => array(
				'vertical'   => __( 'Vertical list', 'copilt-recommendations-for-woocommerce' ),
				'horizontal' => __( 'Horizontal cards', 'copilt-recommendations-for-woocommerce' ),
			),
		) );

		$this->add_field( 'widget_language', array(
			'label'       => __( 'Widget Language', 'copilt-recommendations-for-woocommerce' ),
			'type'        => 'select',
			'section'     => 'aicc_widget_appearance',
			'description' => __( 'Storefront language for shopper-facing widget text only.', 'copilt-recommendations-for-woocommerce' ),
			'options'     => array(
				'en' => __( 'English', 'copilt-recommendations-for-woocommerce' ),
				'he' => __( 'Hebrew', 'copilt-recommendations-for-woocommerce' ),
				'es' => __( 'Spanish', 'copilt-recommendations-for-woocommerce' ),
				'ru' => __( 'Russian', 'copilt-recommendations-for-woocommerce' ),
				'fr' => __( 'French', 'copilt-recommendations-for-woocommerce' ),
				'ar' => __( 'Arabic', 'copilt-recommendations-for-woocommerce' ),
				'de' => __( 'German', 'copilt-recommendations-for-woocommerce' ),
			),
		) );
	}

	private function add_field( $key, $args ) {
		add_settings_field(
			'aicc_' . $key,
			$args['label'],
			array( $this, 'render_field' ),
			self::MENU_SLUG,
			$args['section'],
			array_merge( $args, array( 'key' => $key ) )
		);
	}

	// -------------------------------------------------------------------------
	// Field renderer
	// -------------------------------------------------------------------------

	public function render_field( $args ) {
		$key     = $args['key'];
		$value   = self::get( $key );
		$name    = self::OPTION_NAME . '[' . $key . ']';
		$desc_id = 'aicc-desc-' . $key;

		switch ( $args['type'] ) {
			case 'store_connection':
				if ( ! empty( $value ) ) {
					echo '<strong class="aicc-ok-text">' . esc_html__( 'Connected', 'copilt-recommendations-for-woocommerce' ) . '</strong>';
					echo '<br><code>' . esc_html( $value ) . '</code>';
				} else {
					$connect_url = wp_nonce_url(
						admin_url( 'admin.php?page=' . self::MENU_SLUG . '&aicc_action=' . self::CONNECT_STORE_ACTION ),
						self::CONNECT_STORE_NONCE_ACTION,
						'aicc_nonce'
					);
					$this->render_connect_store_cta( $connect_url, __( 'Connect Store', 'copilt-recommendations-for-woocommerce' ) );
				}
				echo '<p class="description" id="' . esc_attr( $desc_id ) . '">' . esc_html( $args['description'] ) . '</p>';
				break;

			case 'checkbox':
				printf(
					'<label><input type="checkbox" name="%s" id="%s" value="1" %s aria-describedby="%s" /> %s</label><p class="description" id="%s">%s</p>',
					esc_attr( $name ),
					esc_attr( $key ),
					checked( $value, '1', false ),
					esc_attr( $desc_id ),
					esc_html__( 'Enabled', 'copilt-recommendations-for-woocommerce' ),
					esc_attr( $desc_id ),
					esc_html( $args['description'] )
				);
				break;

			case 'password':
				printf(
					'<input type="password" name="%s" id="%s" value="%s" class="regular-text" autocomplete="new-password" aria-describedby="%s" /><p class="description" id="%s">%s</p>',
					esc_attr( $name ),
					esc_attr( $key ),
					esc_attr( $value ),
					esc_attr( $desc_id ),
					esc_attr( $desc_id ),
					esc_html( $args['description'] )
				);
				break;

			case 'select':
				echo '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( $key ) . '" aria-describedby="' . esc_attr( $desc_id ) . '">';
				foreach ( $args['options'] as $opt_val => $opt_label ) {
					echo '<option value="' . esc_attr( $opt_val ) . '" ' . selected( $value, $opt_val, false ) . '>'
						. esc_html( $opt_label ) . '</option>';
				}
				echo '</select>';
				echo '<p class="description" id="' . esc_attr( $desc_id ) . '">' . esc_html( $args['description'] ) . '</p>';
				break;

			default: // url, text
				printf(
					'<input type="%s" name="%s" id="%s" value="%s" class="regular-text" aria-describedby="%s" /><p class="description" id="%s">%s</p>',
					esc_attr( $args['type'] ),
					esc_attr( $name ),
					esc_attr( $key ),
					esc_attr( $value ),
					esc_attr( $desc_id ),
					esc_attr( $desc_id ),
					esc_html( $args['description'] )
				);
		}
	}

	// -------------------------------------------------------------------------
	// Sanitisation
	// -------------------------------------------------------------------------

	public function sanitize( $input ) {
		// No 'api_endpoint' key: it is no longer a merchant setting. Any
		// leftover value already in the stored option is simply dropped the
		// next time settings are saved — nothing reads it any more.
		// No 'store_id' key either: identity lives exclusively in the
		// dedicated aicc_store_id option (AICC_API_Client::get_store_id()),
		// never in aicc_options — this is what makes divergence impossible.
		// No 'api_key' key either (Phase B5.5): the credential lives in the
		// dedicated aicc_credential option (AICC_API_Client::get_credential()),
		// generated by the plugin — never merchant-entered, never in aicc_options.
		$output = array();
		$posted = self::is_settings_form_post();
		$output['tracking_enabled'] = ! empty( $input['tracking_enabled'] ) ? '1' : '0';
		if ( self::explicit_shopper_optin_required() ) {
			// The tick is recorded under its own option, only from the Settings form (never from the setup guide or a copied-forward value); the legacy key never carries consent.
			if ( $posted ) {
				$aicc_was_on = self::shopper_tracking_optin_recorded();
				self::write_optin( self::SHOPPER_TRACKING_OPTIN_OPTION, ! empty( $input['tracking_enabled'] ) );
				if ( $aicc_was_on && empty( $input['tracking_enabled'] ) && class_exists( 'AICC_Minimiser' ) ) {
					AICC_Minimiser::cancel_event_jobs(); // P47: the owner revoked statistics: event jobs still waiting are cancelled.
				}
			}
			$output['tracking_enabled'] = '0';
		}
		$output['debug_mode']       = ! empty( $input['debug_mode'] )       ? '1' : '0';
		$output['operational_logging_enabled'] = ! empty( $input['operational_logging_enabled'] ) ? '1' : '0';
		$output['widget_layout']    = in_array( $input['widget_layout'] ?? '', array( 'vertical', 'horizontal' ), true )
			? sanitize_key( $input['widget_layout'] )
			: 'horizontal';
		$output['widget_language']  = in_array( $input['widget_language'] ?? '', array( 'en', 'he', 'es', 'ru', 'fr', 'ar', 'de' ), true )
			? sanitize_key( $input['widget_language'] )
			: 'en';
		$output['recommendation_display'] = in_array( $input['recommendation_display'] ?? '', array( 'ai_only', 'both' ), true )
			? sanitize_key( $input['recommendation_display'] )
			: 'ai_only';
		$output['widget_branding_enabled'] = ! empty( $input['widget_branding_enabled'] ) ? '1' : '0';
		if ( self::explicit_credit_optin_required() ) {
			if ( $posted ) {
				self::write_optin( self::CREDIT_OPTIN_OPTION, ! empty( $input['widget_branding_enabled'] ) );
			}
			$output['widget_branding_enabled'] = '0';
		}
		return $output;
	}

	// -------------------------------------------------------------------------
	// Settings page render
	// -------------------------------------------------------------------------


	/**
	 * Reco round: the one authoritative, public source of Store context for
	 * AICC_Reco (class-aicc-reco.php) -- a deliberately bounded subset of
	 * get_dashboard_context() below, using ONLY cheap local reads (options,
	 * wp_count_posts()), never fetch_dashboard_summary() directly (a real
	 * Backend network call). This matters: Reco answers a chat message on
	 * every merchant keystroke-submit, not once per page load like the
	 * Dashboard -- a network-touching context build here would repeat this
	 * round's own earlier consumption-insight performance mistake (see
	 * docs/ux-refinement-audit-2026-07-29.md §12) on every single chat turn
	 * instead of once per hour. AICC_Onboarding::has_observed_activity() is
	 * the existing cheap, cached ratchet for "real activity exists" -- it
	 * is updated once per page load elsewhere, not fetched fresh here.
	 *
	 * Round 4 (2026-07-30) adds ONE disclosed, narrow exception elsewhere
	 * in the Reco flow, not in this function: get_recommendation_metrics_
	 * snapshot() below wraps fetch_dashboard_summary() with a short cache
	 * and is called ONLY by the 2 Reco intents that genuinely need real
	 * impression/click/order counts (why_no_recommendations,
	 * performance_funnel) -- never from this function, and never on every
	 * chat message.
	 */
	public static function get_reco_context() {
		$is_connected   = AICC_API_Client::is_registered();
		$product_count  = self::get_local_product_count();
		$tracking_on    = self::get( 'tracking_enabled' ) === '1';
		// The WordPress.org profile treats shopper tracking as an optional extra, not part of "ready" (see get_dashboard_context()).
		$widget_ready   = $is_connected && ( $tracking_on || self::explicit_shopper_optin_required() );
		$verified_at    = (int) get_option( 'aicc_widget_last_verified_at', 0 );
		if ( $verified_at <= 0 ) {
			$storefront_status = 'not_yet_verified';
		} elseif ( ( time() - $verified_at ) <= DAY_IN_SECONDS ) {
			$storefront_status = 'verified_recent';
		} else {
			$storefront_status = 'verified_stale';
		}
		return array(
			'is_connected'          => $is_connected,
			'product_count'         => $product_count,
			'products_synced'       => AICC_Onboarding::has_synced_catalog(),
			'tracking_enabled'      => $tracking_on,
			'widget_configured'     => $widget_ready,
			'widget_storefront_status' => $storefront_status,
			'widget_verified_at'    => $verified_at,
			'has_observed_activity' => AICC_Onboarding::has_observed_activity(),
			'has_used_preview'      => AICC_Onboarding::has_used_preview(),
			'recommendation_display'=> self::get( 'recommendation_display', 'ai_only' ),
			'widget_layout'         => self::get( 'widget_layout', 'horizontal' ),
		);
	}


	/**
	 * Shared presentation context for the hero, setup checklist, and settings
	 * shell. Pure reads of existing options/state — no new logic. The
	 * $has_dashboard_data flag comes from the (already existing) dashboard
	 * summary request; before Phase 3 it was hard-coded to false.
	 */
	private function get_dashboard_context( $has_dashboard_data = false ) {
		$store_id            = AICC_API_Client::get_store_id();
		$product_count       = self::get_local_product_count();
		// "Connected" reflects actual backend registration status, not merely
		// having a local store_id — a local id can go stale if the backend
		// database was reset, so a raw non-empty check would misreport a
		// store as connected when the backend has never heard of it.
		$is_connected        = AICC_API_Client::is_registered();
		$registration_failed = 'failed' === get_option( AICC_API_Client::REG_STATUS_OPTION, '' );
		// Phase B5.5: a distinct state from 'failed' -- this credential IS
		// valid, it's just bound to a different site origin. Sync stays
		// stopped either way, but the merchant needs different guidance
		// (a manual decision, not "retry").
		$site_mismatch         = 'site_mismatch' === get_option( AICC_API_Client::REG_STATUS_OPTION, '' );
		$site_mismatch_message = $site_mismatch ? (string) get_option( AICC_API_Client::REG_MESSAGE_OPTION, '' ) : '';
		// Phase B5.5 (closure round): a third distinct state -- this plugin
		// build's protocol_version is no longer accepted by the backend.
		// Deliberately does NOT surface the raw backend message in the UI
		// (unlike site_mismatch above) -- the fix is always "update the
		// plugin," never a decision that depends on backend-internal detail.
		$protocol_incompatible = 'protocol_incompatible' === get_option( AICC_API_Client::REG_STATUS_OPTION, '' );
		$tracking_enabled = self::get( 'tracking_enabled' ) === '1';
		// Stage 3 operator-found bug (Merchant Overrides QA blocker, real
		// evidence: a store with 7 local WooCommerce products but zero
		// confirmed backend syncs showed "Technical Readiness 100%
		// Excellent, no action required" and a Hebrew equivalent of "all
		// setup steps are complete"). `products_ready` used to be
		// `$product_count > 0` -- true for ANY store with local WooCommerce
		// products, regardless of whether even one product has EVER
		// reached the backend, which is exactly what recommendations
		// actually require. `AICC_Onboarding::has_synced_catalog()` already
		// existed (reads the real `aicc_catalog_synced_count_<store_id>`
		// option, written only from the sync AJAX handler's own confirmed,
		// blocking HTTP 2xx response -- class-aicc-catalog.php's
		// ajax_bulk_sync(), never assumed) but was never wired into
		// readiness scoring -- this was a connection gap, not a missing
		// signal. `$product_count` itself is UNCHANGED below and still
		// legitimately answers a different question ("how many local
		// products exist to sync"), used for the merchant-facing count
		// copy, not for whether setup is actually complete.
		$products_ready   = AICC_Onboarding::has_synced_catalog();
		// "Configured" (was misleadingly labeled "Widget Live: Ready") is
		// still just the local-options precondition -- it says nothing
		// about whether the storefront has actually rendered anything.
		// That real signal is $widget_storefront_status below, computed
		// from a timestamp the widget's own REST relay records on a real,
		// product-bearing response (class-aicc-widget.php
		// relay_get_recommendations()) -- see docs/ux-refinement-audit-
		// 2026-07-29.md §11 for the live-reproduced trust gap this closes.
		// WordPress.org profile: shopper tracking is an optional extra there (off until the merchant opts in), so it is not part of what "ready" means: the widget and the
		// recommendations work without it. In the private profile it is part of readiness exactly as before.
		$tracking_for_readiness = $tracking_enabled || self::explicit_shopper_optin_required();
		$widget_ready     = $is_connected && $tracking_for_readiness;
		$widget_verified_at = (int) get_option( 'aicc_widget_last_verified_at', 0 );
		if ( $widget_verified_at <= 0 ) {
			$widget_storefront_status = 'not_yet_verified';
		} elseif ( ( time() - $widget_verified_at ) <= DAY_IN_SECONDS ) {
			$widget_storefront_status = 'verified_recent';
		} else {
			$widget_storefront_status = 'verified_stale';
		}
		// Stage 3 adversarial review finding (same bug class as the
		// products_ready fix above, found by the same review pass, in this
		// same function): the SCORE used $widget_ready -- "is_connected &&
		// tracking_enabled," two local toggles that say nothing about
		// whether the widget has ever actually rendered for a real
		// shopper, exactly the class of "trivially true" signal this
		// round already fixed once. $widget_storefront_status (just
		// above) is the real, already-computed signal -- a genuine
		// storefront-relay-recorded verification, ever-happened (no
		// staleness decay applied here either, for the same consistency
		// reason products_ready doesn't decay -- see the known-limitations
		// note in docs/momentum-r2-release-candidate.md §35 as extended
		// this round). Deliberately a SEPARATE variable, not a
		// reassignment of $widget_ready itself: $widget_ready still
		// legitimately answers a different, real question ("is the
		// widget correctly configured to work at all") for its own
		// "Widget Configured" health row below, distinct from "has it
		// verifiably worked" -- collapsing the two would lose that
		// real distinction, not just fix a bug.
		//
		// CP2A-14 (owner-observed defect): Technical Readiness must never
		// depend on organic shopper traffic -- deriving
		// $widget_verified_for_score from $widget_storefront_status (real
		// shopper-traffic recency, just above) meant a fully, correctly
		// configured, zero-traffic store stayed capped below 100%
		// indefinitely. $widget_storefront_status itself is UNCHANGED
		// above and still correctly answers Ask Reco's own "has a real
		// shopper exercised this recently" diagnostic question -- only the
		// READINESS-SCORING signal changes source, to AICC's own
		// automatic, in-process technical verification (see
		// AICC_Onboarding::maybe_run_technical_verification() for why a
		// loopback/HTTP self-request was deliberately rejected in favor of
		// this). Safe/cheap to call on every page load: it short-circuits
		// instantly once already verified, and is throttled otherwise.
		AICC_Onboarding::maybe_run_technical_verification();
		$widget_verified_for_score = AICC_Onboarding::has_technical_verification();
		$health_score     = self::calculate_store_health_score( $is_connected, $tracking_for_readiness, $products_ready, $widget_verified_for_score );
		$catalog_synced_at = AICC_Onboarding::get_catalog_synced_at();

		$products_label = __( 'Not synced yet', 'copilt-recommendations-for-woocommerce' );
		if ( $product_count > 0 ) {
			$products_label = self::catalog_products_label( $product_count );
		}

		return array(
			'name'               => self::OPTION_NAME,
			'store_id'           => $store_id,
			'tracking_enabled'   => $tracking_enabled,
			'debug_enabled'      => self::get( 'debug_mode' ) === '1',
			'widget_layout'      => self::get( 'widget_layout', 'horizontal' ),
			'widget_language'    => self::get( 'widget_language', 'en' ),
			'recommendation_display' => self::get( 'recommendation_display', 'ai_only' ),
			'widget_branding_enabled' => self::get( 'widget_branding_enabled', '0' ) === '1',
			'is_connected'       => $is_connected,
			'registration_failed' => $registration_failed,
			'site_mismatch'         => $site_mismatch,
			'site_mismatch_message' => $site_mismatch_message,
			'protocol_incompatible' => $protocol_incompatible,
			'product_count'      => $product_count,
			'products_ready'     => $products_ready,
			'catalog_synced_at'  => $catalog_synced_at,
			'widget_ready'       => $widget_ready,
			'widget_storefront_status'     => $widget_storefront_status,
			'widget_verified_at'           => $widget_verified_at,
			// CP2A-10: exposed on $ctx (previously computed locally and,
			// where another call site needed it, re-derived ad hoc from
			// widget_storefront_status -- see resolve_technical_readiness_
			// display()'s own former re-derivation) so every caller reads
			// the SAME single computation once.
			'widget_verified_for_score'    => $widget_verified_for_score,
			'has_dashboard_data' => $has_dashboard_data,
			'health_score'       => $health_score,
			'health_label'       => self::get_store_health_label( $health_score ),
			'connect_url'        => wp_nonce_url(
				admin_url( 'admin.php?page=' . self::MENU_SLUG . '&aicc_action=' . self::CONNECT_STORE_ACTION ),
				self::CONNECT_STORE_NONCE_ACTION,
				'aicc_nonce'
			),
			'register_separate_store_url' => wp_nonce_url(
				admin_url( 'admin.php?page=' . self::MENU_SLUG . '&aicc_action=' . self::REGISTER_SEPARATE_STORE_ACTION ),
				self::REGISTER_SEPARATE_STORE_NONCE_ACTION,
				'aicc_nonce'
			),
			'site_name'          => trim( (string) get_bloginfo( 'name' ) ),
			'site_url'           => home_url( '/' ),
			'products_label'     => $products_label,
		);
	}

	/**
	 * Active-Copilt Dashboard round: the single source of truth for the
	 * Copilt Signal Card (render_copilot_signal_card()). Deliberately reuses
	 * AICC_Onboarding::get_steps() -- the SAME real, already-computed
	 * checklist priority order the "Getting Started" section already uses --
	 * rather than inventing a second, parallel notion of "what matters most."
	 * Every field returned here traces to a real, already-verified $ctx/
	 * $summary value; nothing is fabricated (no invented urgency, confidence,
	 * causality, or revenue -- see docs/ux-refinement-audit-2026-07-29.md and
	 * the Active-Copilt round's own instructions).
	 */
	private function compute_primary_signal( array $ctx, $summary ) {
		// Final refund/revoke round: a lost entitlement outranks every
		// technical-readiness signal below. Without this the page said a
		// green "Active -- Copilt is running" over a revoked license.
		$problem = AICC_License_Client::entitlement_problem_state();
		if ( '' !== $problem ) {
			$labels = array(
				AICC_License_Client::STATE_REVOKED            => __( 'License revoked', 'copilt-recommendations-for-woocommerce' ),
				AICC_License_Client::STATE_SUSPENDED          => __( 'Store paused', 'copilt-recommendations-for-woocommerce' ),
				AICC_License_Client::STATE_EXPIRED            => __( 'License expired', 'copilt-recommendations-for-woocommerce' ),
				AICC_License_Client::STATE_ACTIVATION_REMOVED => __( 'Activation removed', 'copilt-recommendations-for-woocommerce' ),
			);
			if ( AICC_License_Client::STATE_EXPIRED === $problem ) {
				// A fixed 365-day term with MANUAL renewal: say it expired (not revoked, not disconnected),
				// what happens, and where to renew. Nothing is ever charged or extended automatically.
				return array(
					'status_tone'     => 'amber',
					'status_label'    => __( 'Plan expired', 'copilt-recommendations-for-woocommerce' ),
					'status_sentence' => __( 'Your Copilt plan has expired. Copilt is paused.', 'copilt-recommendations-for-woocommerce' ),
					'action_label'    => __( 'Renew plan', 'copilt-recommendations-for-woocommerce' ),
					'action_url'      => AICC_License_Client::plans_and_stores_url(),
					'reason'          => __( 'Copilt is not sending store data or showing recommendations until you renew. Renewal is manual: nothing is charged automatically and your plan never extends by itself. Your store, checkout and orders are not affected.', 'copilt-recommendations-for-woocommerce' ),
					'evidence'        => AICC_License_Client::get_state_message(),
					'safety_note'     => __( 'Safe: nothing on your storefront, cart or checkout is changed.', 'copilt-recommendations-for-woocommerce' ),
				);
			}
			$removed = AICC_License_Client::STATE_ACTIVATION_REMOVED === $problem;
			if ( AICC_License_Client::STATE_SUSPENDED === $problem ) {
				// Two causes share this state (a suspended plan, or a plan with fewer stores than are connected): claim neither.
				return array(
					'status_tone'     => 'amber',
					'status_label'    => __( 'Store paused', 'copilt-recommendations-for-woocommerce' ),
					'status_sentence' => __( 'Copilt is paused on this store: its plan is suspended, or the plan includes fewer stores than are connected.', 'copilt-recommendations-for-woocommerce' ),
					'action_label'    => '',
					'action_url'      => '',
					'reason'          => __( 'Copilt is not sending store data or showing recommendations on this store. Nothing on this store is deleted. Open Plans & Stores to see which applies: if it is the store limit, choose which stores to keep or upgrade your plan, and this store resumes by itself without reconnecting. Your store, checkout and orders are not affected.', 'copilt-recommendations-for-woocommerce' ),
					'evidence'        => AICC_License_Client::get_state_message(),
					'safety_note'     => __( 'Safe: nothing on your storefront, cart or checkout is changed.', 'copilt-recommendations-for-woocommerce' ),
				);
			}
			return array(
				'status_tone'     => 'amber',
				'status_label'    => $labels[ $problem ],
				'status_sentence' => $removed
					? __( 'Copilt is paused: this store was disconnected from your Copilt plan.', 'copilt-recommendations-for-woocommerce' )
					: __( 'Copilt is paused: your Copilt plan is not active.', 'copilt-recommendations-for-woocommerce' ),
				'action_label'    => '',
				'action_url'      => '',
				'reason'          => $removed
					? __( 'Copilt is not sending store data or showing recommendations for this store. To use it again, choose Copilt → Get started on this store and connect it to your plan (you need a free store slot). Your store, checkout and orders are not affected.', 'copilt-recommendations-for-woocommerce' )
					: __( 'Copilt is not sending store data or showing recommendations until your plan is active again. See the Copilt License card below, or contact support. Your store, checkout and orders are not affected.', 'copilt-recommendations-for-woocommerce' ),
				'evidence'        => AICC_License_Client::get_state_message(),
				'safety_note'     => __( 'Safe: nothing on your storefront, cart or checkout is changed.', 'copilt-recommendations-for-woocommerce' ),
			);
		}
		// Launch fix (fresh-merchant review S5): after a site address change (staging copied to production, a changed URL) the Backend refuses
		// the saved credential (site_identity_mismatch). The Store Status card already says so; the top signal used to say a generic
		// "Not Connected" next to a license card reading "Active". It now names the actual cause, consistently with the Store Status card.
		if ( ! empty( $ctx['site_mismatch'] ) ) {
			return array(
				'status_tone'     => 'amber',
				'status_label'    => __( 'Site address changed', 'copilt-recommendations-for-woocommerce' ),
				'status_sentence' => __( 'Copilt is paused: this site\'s address no longer matches the one this store was connected under.', 'copilt-recommendations-for-woocommerce' ),
				'action_label'    => '',
				'action_url'      => '',
				'reason'          => __( 'This usually happens after a site is moved (for example from staging to production) or its address is changed. Restore the original address and Copilt resumes by itself, or use the Store Status card to register this site as a separate store. Your plan is not affected, and your store, checkout and orders keep working.', 'copilt-recommendations-for-woocommerce' ),
				'evidence'        => __( 'Based on the answer Copilt received when this store last checked in.', 'copilt-recommendations-for-woocommerce' ),
				'safety_note'     => __( 'Safe: nothing on your storefront, cart or checkout is changed.', 'copilt-recommendations-for-woocommerce' ),
			);
		}
		$steps = AICC_Onboarding::get_steps( $ctx['is_connected'], ( ! empty( $ctx['tracking_enabled'] ) || self::explicit_shopper_optin_required() ), $ctx['widget_verified_for_score'], $ctx['connect_url'] );
		foreach ( $steps as $step ) {
			if ( $step['done'] ) {
				continue;
			}
			// The checklist's own priority order IS the honest waterfall:
			// connect -> sync -> verify -> ready. The first not-done stage
			// is always the single highest-priority action, by
			// construction, not by a second ranking invented here. CP2A-10:
			// every stage now has a real link/cta (the old passive
			// "first_orders" stage with neither is gone -- see get_steps()'s
			// own docblock), so the "Waiting" (gray, no click needed) vs
			// "Action Needed" (amber) distinction this used to need no
			// longer applies; every incomplete stage here IS something to
			// go do.
			return array(
				'status_tone'     => 'amber',
				'status_label'    => ! $ctx['is_connected']
					? __( 'Not Connected', 'copilt-recommendations-for-woocommerce' )
					: __( 'Action Needed', 'copilt-recommendations-for-woocommerce' ),
				'status_sentence' => $ctx['is_connected']
					? __( 'Configured - Copilt is not fully active yet.', 'copilt-recommendations-for-woocommerce' )
					: __( 'Not yet active: your store is not connected.', 'copilt-recommendations-for-woocommerce' ),
				'action_label'    => $step['cta'] ? $step['cta'] . ': ' . $step['label'] : $step['label'],
				'action_url'      => $step['link'],
				'reason'          => $step['hint'],
				'evidence'        => __( 'Based on your live connection, sync, and tracking status.', 'copilt-recommendations-for-woocommerce' ),
				'safety_note'     => __( 'Safe: this step only changes your own Dashboard settings. It never sends test orders or affects live checkout.', 'copilt-recommendations-for-woocommerce' ),
			);
		}

		// All 4 readiness stages are done. The next honest gap this round
		// closes (docs/ux-refinement-audit-2026-07-29.md §11): "configured"
		// is not the same as "a real storefront request has actually
		// happened recently" -- surface that distinction here instead of
		// silently declaring victory once the checklist is complete.
		if ( 'verified_recent' !== $ctx['widget_storefront_status'] ) {
			return array(
				'status_tone'     => 'amber',
				'status_label'    => __( 'Needs Verification', 'copilt-recommendations-for-woocommerce' ),
				'status_sentence' => __( 'Configured - storefront rendering not yet confirmed.', 'copilt-recommendations-for-woocommerce' ),
				'action_label'    => __( 'Visit a product page on your live storefront', 'copilt-recommendations-for-woocommerce' ),
				'action_url'      => untrailingslashit( $ctx['site_url'] ),
				'reason'          => __( 'Every setting looks correct, but no real recommendation request from your storefront has been recorded recently. Visiting a product page confirms the widget actually renders for shoppers.', 'copilt-recommendations-for-woocommerce' ),
				'evidence'        => 'verified_stale' === $ctx['widget_storefront_status']
					? sprintf(
						/* translators: %s: human-readable time since last verification */
						__( 'Last confirmed %s ago.', 'copilt-recommendations-for-woocommerce' ),
						human_time_diff( $ctx['widget_verified_at'], time() )
					)
					: __( 'No confirmed storefront request on record yet.', 'copilt-recommendations-for-woocommerce' ),
				'safety_note'     => __( 'Safe: just visiting a page on your own storefront. Nothing is changed or submitted.', 'copilt-recommendations-for-woocommerce' ),
			);
		}

		// Fully active and verified. Surface one real, existing number
		// rather than inventing an "opportunity" -- never revenue, never a
		// fabricated confidence score (Technical Freeze; also this round's
		// own "do not fabricate impact, urgency, confidence, causality, or
		// revenue" instruction).
		$activity_evidence = __( 'No shopper activity recorded yet this period.', 'copilt-recommendations-for-woocommerce' );
		if ( is_array( $summary ) && 'ok' === ( $summary['status'] ?? '' ) ) {
			$d          = $summary['data'];
			$impressions = (int) ( $d['impressions_count'] ?? 0 );
			$clicks      = (int) ( $d['clicks_count'] ?? 0 );
			$orders      = (int) ( $d['orders_count'] ?? 0 );
			if ( $impressions > 0 || $clicks > 0 || $orders > 0 ) {
				$activity_evidence = sprintf(
					// Stage 1B-R2J closure round (D7/English-copy reviewer
					// finding, IMPORTANT): "impressions" here vs. "Recommendation
					// Views" as the Widget Engagement KPI card's own label for
					// the identical count -- two names for the same number.
					// Standardized on "views" (used in more places already:
					// the KPI label and its own "clicks ÷ recommendation views"
					// definition).
					/* translators: 1: view count, 2: click count, 3: order count */
					__( 'This period: %1$s recommendation views, %2$s clicks, %3$s orders recorded.', 'copilt-recommendations-for-woocommerce' ),
					number_format_i18n( $impressions ),
					number_format_i18n( $clicks ),
					number_format_i18n( $orders )
				);
			}
		}

		return array(
			'status_tone'     => 'green',
			'status_label'    => __( 'Active', 'copilt-recommendations-for-woocommerce' ),
			'status_sentence' => __( 'Active - Copilt is running on your storefront.', 'copilt-recommendations-for-woocommerce' ),
			'action_label'    => '',
			'action_url'      => '',
			'reason'          => __( 'No action needed right now. Every setup step is complete and a real storefront request was confirmed recently.', 'copilt-recommendations-for-woocommerce' ),
			'evidence'        => $activity_evidence,
			'safety_note'     => '',
		);
	}

	private function render_premium_settings_dashboard( $ctx ) {
		$name               = $ctx['name'];
		$store_id           = $ctx['store_id'];
		$registration_failed = $ctx['registration_failed'];
		$site_mismatch          = $ctx['site_mismatch'];
		$site_mismatch_message  = $ctx['site_mismatch_message'];
		$protocol_incompatible  = $ctx['protocol_incompatible'];
		$register_separate_store_url = $ctx['register_separate_store_url'];
		$tracking_enabled   = $ctx['tracking_enabled'];
		// Stage 7 consent-gating truthfulness fix: "Tracking Active" used to
		// read purely off this merchant setting, with no regard for whether
		// AICC_Consent's privacy-safe fallback (no consent-management
		// plugin registered -> no tracking) means nothing is actually being
		// collected right now despite the setting reading "on". Computed
		// once here, reused at every place this status is shown, so the
		// merchant is never shown "Active"/a collapsed "all healthy" line
		// while tracking is, in fact, unconditionally not collecting.
		$consent_integration   = AICC_Consent::integration_status();
		// Pre-cutover merchant-truth patch (correctness fix, revised after
		// independent review): consent_api_active only reports whether the
		// WP Consent API plugin is INSTALLED, not whether any consent-
		// management plugin has registered a real consent type through it
		// -- a site with the bare API installed but no real CMP configuring
		// it still has wp_get_consent_type() === ''. An earlier version of
		// this fix called AICC_Consent::tracking_allowed() directly, but
		// that reads wp_has_consent() -- a PER-REQUEST cookie check, correct
		// for gating an actual storefront visitor's own tracking but
		// meaningless here: this status is computed inside the MERCHANT'S
		// OWN wp-admin page load, so it would have reported the admin's own
		// browser's consent cookie, not the site's real configuration.
		// AICC_Consent::tracking_configured() is the correct SITE-LEVEL
		// check: never reads wp_has_consent()/$_COOKIE, only whether a real
		// CMP has registered an operating mode at all.
		$tracking_gated_off    = $tracking_enabled && ! AICC_Consent::tracking_configured();
		if ( ! $tracking_enabled ) {
			$tracking_status_label = __( 'Paused', 'copilt-recommendations-for-woocommerce' );
			$tracking_status_tone  = 'gray';
		} elseif ( $tracking_gated_off ) {
			$tracking_status_label = __( 'Enabled, not yet collecting (no consent tool detected)', 'copilt-recommendations-for-woocommerce' );
			$tracking_status_tone  = 'amber';
		} else {
			$tracking_status_label = __( 'Active', 'copilt-recommendations-for-woocommerce' );
			$tracking_status_tone  = 'green';
		}
		$debug_enabled      = $ctx['debug_enabled'];
		$widget_layout      = $ctx['widget_layout'];
		$widget_language    = $ctx['widget_language'];
		$recommendation_display = $ctx['recommendation_display'];
		$widget_branding_enabled = $ctx['widget_branding_enabled'];
		$is_connected       = $ctx['is_connected'];
		$products_ready     = $ctx['products_ready'];
		$catalog_synced_at  = $ctx['catalog_synced_at'];
		$widget_ready       = $ctx['widget_ready'];
		$widget_storefront_status = $ctx['widget_storefront_status'];
		$widget_verified_at       = $ctx['widget_verified_at'];
		$has_dashboard_data = $ctx['has_dashboard_data'];
		$site_name          = $ctx['site_name'];
		$site_url           = $ctx['site_url'];
		$products_label     = $ctx['products_label'];
		$connect_url        = $ctx['connect_url'];
		?>
		<div class="aicc-settings-shell">
			<div class="aicc-settings-grid">
				<div class="aicc-settings-stack">
					<section class="aicc-settings-card aicc-settings-card--status" aria-label="<?php esc_attr_e( 'Store Status', 'copilt-recommendations-for-woocommerce' ); ?>">
						<div class="aicc-settings-card__head">
							<div>
								<h2 class="aicc-settings-title"><?php esc_html_e( 'Store Status', 'copilt-recommendations-for-woocommerce' ); ?></h2>
								<p class="aicc-settings-subtitle">
									<?php
									if ( $is_connected && AICC_License_Client::is_registered_but_unconfirmed() ) {
										// P41 E2E F2: registered is not connected while the plan is unconfirmed.
										esc_html_e( 'This store is registered with Copilt, but your plan is not confirmed yet.', 'copilt-recommendations-for-woocommerce' );
									} elseif ( $is_connected ) {
										esc_html_e( 'Your store is connected to Copilt.', 'copilt-recommendations-for-woocommerce' );
									} elseif ( $this->aicc_service_inactive && ! $is_connected ) {
										esc_html_e( 'This store is not connected to the Copilt service. Everything on this page except the service sections works without it.', 'copilt-recommendations-for-woocommerce' );
									} elseif ( $site_mismatch ) {
										esc_html_e( 'Sync stopped: this installation looks like a different site than the one it was originally connected to.', 'copilt-recommendations-for-woocommerce' );
									} elseif ( $protocol_incompatible ) {
										esc_html_e( 'Sync stopped: this plugin version is no longer compatible with Copilt.', 'copilt-recommendations-for-woocommerce' );
									} elseif ( $registration_failed ) {
										esc_html_e( 'Registration failed: could not reach Copilt. Please retry.', 'copilt-recommendations-for-woocommerce' );
									} else {
										esc_html_e( 'Connecting store…', 'copilt-recommendations-for-woocommerce' );
									}
									?>
								</p>
							</div>
							<?php
							if ( $is_connected ) {
								$this->render_status_badge( __( 'Connected', 'copilt-recommendations-for-woocommerce' ), 'green' );
							} elseif ( $this->aicc_service_inactive ) {
								$this->render_status_badge( __( 'Not connected', 'copilt-recommendations-for-woocommerce' ), 'gray' );
							} elseif ( $site_mismatch ) {
								$this->render_status_badge( __( 'Site Mismatch', 'copilt-recommendations-for-woocommerce' ), 'red' );
							} elseif ( $protocol_incompatible ) {
								$this->render_status_badge( __( 'Update Required', 'copilt-recommendations-for-woocommerce' ), 'amber' );
							} elseif ( $registration_failed ) {
								$this->render_status_badge( __( 'Registration Failed', 'copilt-recommendations-for-woocommerce' ), 'amber' );
							} else {
								$this->render_status_badge( __( 'Connecting…', 'copilt-recommendations-for-woocommerce' ), 'amber' );
							}
							?>
						</div>

							<div class="aicc-status-list">
								<?php $this->render_status_item( __( 'Store', 'copilt-recommendations-for-woocommerce' ), $site_name ?: __( 'This WooCommerce store', 'copilt-recommendations-for-woocommerce' ) ); ?>
								<?php $this->render_status_item( __( 'Website', 'copilt-recommendations-for-woocommerce' ), untrailingslashit( $site_url ) ); ?>
								<?php $this->render_status_item( __( 'Products', 'copilt-recommendations-for-woocommerce' ), $products_label ); ?>
								<div class="aicc-status-item">
									<div class="aicc-status-item__label"><?php esc_html_e( 'Last Sync', 'copilt-recommendations-for-woocommerce' ); ?></div>
									<div class="aicc-status-item__value">
									<?php
									// Stage 3 fix: this value was hardcoded to the
									// literal "Not synced yet" unconditionally --
									// never actually wired to the real, already-
									// recorded sync timestamp at all. Now reads it.
									if ( $catalog_synced_at > 0 ) {
										printf(
											/* translators: %s: human-readable time since last sync, e.g. "2 hours" */
											esc_html__( '%s ago', 'copilt-recommendations-for-woocommerce' ),
											esc_html( human_time_diff( $catalog_synced_at, time() ) )
										);
									} else {
										esc_html_e( 'Not synced yet', 'copilt-recommendations-for-woocommerce' );
									}
									?>
									</div>
									<a class="aicc-status-item__action" href="#aicc-operation-catalog"><?php esc_html_e( 'Sync now', 'copilt-recommendations-for-woocommerce' ); ?> <span aria-hidden="true">→</span></a>
								</div>
							</div>

						<?php if ( $is_connected ) : ?>
							<div class="aicc-connect-panel">
								<?php if ( $this->aicc_service_inactive ) : ?>
									<h3 class="aicc-settings-title"><?php esc_html_e( 'Plan not active', 'copilt-recommendations-for-woocommerce' ); ?></h3>
									<p class="aicc-settings-subtitle"><?php esc_html_e( 'This store is known to Copilt, but the service is not active for it right now. The checks and settings on this page keep working; recommendations and service figures wait for an active plan.', 'copilt-recommendations-for-woocommerce' ); ?></p>
								<?php else : ?>
									<h3 class="aicc-settings-title"><?php esc_html_e( 'Store Connected', 'copilt-recommendations-for-woocommerce' ); ?></h3>
									<p class="aicc-settings-subtitle"><?php esc_html_e( 'Connected to Copilt and ready to collect storefront signals.', 'copilt-recommendations-for-woocommerce' ); ?></p>
								<?php endif; ?>
							</div>
						<?php elseif ( $this->aicc_service_inactive ) : ?>
							<div class="aicc-connect-panel">
								<h3 class="aicc-settings-title"><?php esc_html_e( 'Not connected', 'copilt-recommendations-for-woocommerce' ); ?></h3>
								<p class="aicc-settings-subtitle"><?php esc_html_e( 'Use the connect panel at the top of this page to link this store to your Copilt account. Your settings and checks here keep working either way.', 'copilt-recommendations-for-woocommerce' ); ?></p>
							</div>
						<?php elseif ( $site_mismatch ) : ?>
							<div class="aicc-connect-panel">
								<h3 class="aicc-settings-title"><?php esc_html_e( 'Site Identity Mismatch', 'copilt-recommendations-for-woocommerce' ); ?></h3>
								<p class="aicc-settings-subtitle">
									<?php
									esc_html_e(
										'This installation\'s saved credential is already registered under a different site. This usually happens when a production site\'s database (including this plugin\'s stored credential) was copied to a staging or development clone. No data has been sent while this is unresolved.',
										'copilt-recommendations-for-woocommerce'
									);
									?>
								</p>
								<?php if ( $site_mismatch_message ) : ?>
									<p class="aicc-settings-subtitle"><em><?php echo esc_html( $site_mismatch_message ); ?></em></p>
								<?php endif; ?>
								<p class="aicc-settings-subtitle">
									<?php esc_html_e( 'If this really is a separate installation (e.g. a staging copy), register it as its own store below. This generates a brand new credential for this site only and never affects the original store.', 'copilt-recommendations-for-woocommerce' ); ?>
								</p>
								<a href="<?php echo esc_url( $register_separate_store_url ); ?>" class="button button-primary"
									data-aicc-confirm="<?php echo esc_attr( __( 'Register this installation as a new, separate store? This cannot be undone.', 'copilt-recommendations-for-woocommerce' ) ); ?>">
									<?php esc_html_e( 'Register this installation as a separate store', 'copilt-recommendations-for-woocommerce' ); ?>
								</a>
							</div>
						<?php elseif ( $protocol_incompatible ) : ?>
							<div class="aicc-connect-panel">
								<h3 class="aicc-settings-title"><?php esc_html_e( 'Plugin Update Required', 'copilt-recommendations-for-woocommerce' ); ?></h3>
								<p class="aicc-settings-subtitle">
									<?php
									esc_html_e(
										'This version of Copilt is no longer compatible with the backend service. Sync has been stopped, but your existing connection (credential and store ID) has been kept exactly as-is. Nothing has been reset or replaced.',
										'copilt-recommendations-for-woocommerce'
									);
									?>
								</p>
								<p class="aicc-settings-subtitle">
									<?php esc_html_e( 'Update this plugin to the latest version, then revisit this page - reconnection happens automatically using your existing store connection.', 'copilt-recommendations-for-woocommerce' ); ?>
								</p>
								<a href="<?php echo esc_url( admin_url( 'plugins.php' ) ); ?>" class="button button-primary">
									<?php esc_html_e( 'Go to Plugins', 'copilt-recommendations-for-woocommerce' ); ?>
								</a>
							</div>
						<?php elseif ( $registration_failed ) : ?>
							<div class="aicc-connect-panel">
								<h3 class="aicc-settings-title"><?php esc_html_e( 'Registration Failed', 'copilt-recommendations-for-woocommerce' ); ?></h3>
								<p class="aicc-settings-subtitle"><?php esc_html_e( 'Registration failed: could not reach Copilt. Please retry.', 'copilt-recommendations-for-woocommerce' ); ?></p>
								<?php $this->render_connect_store_cta( $connect_url, __( 'Retry', 'copilt-recommendations-for-woocommerce' ) ); ?>
							</div>
						<?php else : ?>
							<div class="aicc-connect-panel">
								<h3 class="aicc-settings-title"><?php esc_html_e( 'Connecting store…', 'copilt-recommendations-for-woocommerce' ); ?></h3>
								<p class="aicc-settings-subtitle"><?php esc_html_e( 'Copilt registers your store automatically. This only takes a moment.', 'copilt-recommendations-for-woocommerce' ); ?></p>
								<?php $this->render_connect_store_cta( $connect_url, __( 'Connect Store', 'copilt-recommendations-for-woocommerce' ) ); ?>
							</div>
						<?php endif; ?>

						<details class="aicc-advanced-details">
							<summary><?php esc_html_e( 'Advanced Details', 'copilt-recommendations-for-woocommerce' ); ?></summary>
							<div class="aicc-advanced-grid">
								<?php if ( $store_id ) : ?>
									<?php $this->render_readonly_advanced_detail( __( 'Store ID', 'copilt-recommendations-for-woocommerce' ), $store_id ); ?>
								<?php else : ?>
									<?php $this->render_readonly_status_detail( __( 'Store ID', 'copilt-recommendations-for-woocommerce' ), __( 'Not connected yet', 'copilt-recommendations-for-woocommerce' ) ); ?>
								<?php endif; ?>
								<?php $this->render_readonly_advanced_detail( __( 'REST Relay URL', 'copilt-recommendations-for-woocommerce' ), rest_url( 'aicc/v1' ) ); ?>
								<?php $this->render_readonly_advanced_detail( __( 'Plugin Version', 'copilt-recommendations-for-woocommerce' ), AICC_VERSION ); ?>
								<?php $this->render_readonly_status_detail( __( 'Debug Mode', 'copilt-recommendations-for-woocommerce' ), $debug_enabled ? __( 'On', 'copilt-recommendations-for-woocommerce' ) : __( 'Off', 'copilt-recommendations-for-woocommerce' ) ); ?>
								<?php if ( $debug_enabled ) : ?>
									<?php $this->render_readonly_status_detail( __( 'Debug Information', 'copilt-recommendations-for-woocommerce' ), __( 'Debug Mode is on. WooCommerce logs and browser console diagnostics may include troubleshooting details.', 'copilt-recommendations-for-woocommerce' ) ); ?>
								<?php endif; ?>
							</div>
						</details>
					</section>

					<?php
					// The connect hero / lifecycle page above already holds the page's one Connect panel (its script binds one panel by id): no second card with another.
					if ( ! ( $this->aicc_service_inactive && in_array( $this->aicc_local_header, array( 'hero', 'lifecycle' ), true ) ) ) {
						$this->render_license_card();
					}
					?>

					<section class="aicc-settings-card" aria-label="<?php esc_attr_e( 'Widget Appearance', 'copilt-recommendations-for-woocommerce' ); ?>">
						<div class="aicc-settings-card__head">
							<div>
								<h2 class="aicc-settings-title"><?php esc_html_e( 'Widget Appearance', 'copilt-recommendations-for-woocommerce' ); ?></h2>
								<p class="aicc-settings-subtitle"><?php esc_html_e( 'Customize how recommendations appear to shoppers.', 'copilt-recommendations-for-woocommerce' ); ?></p>
							</div>
						</div>
						<div class="aicc-choice-grid">
							<?php
							$this->render_layout_choice( $name, 'horizontal', __( 'Horizontal Cards', 'copilt-recommendations-for-woocommerce' ), __( 'Best for modern product pages with visual product cards.', 'copilt-recommendations-for-woocommerce' ), $widget_layout, true );
							$this->render_layout_choice( $name, 'vertical', __( 'Vertical List', 'copilt-recommendations-for-woocommerce' ), __( 'Compact layout for narrow themes and tighter product templates.', 'copilt-recommendations-for-woocommerce' ), $widget_layout, false );
							?>
						</div>
						<?php $this->render_widget_language_field( $name, $widget_language ); ?>
						<?php
						if ( self::explicit_credit_optin_required() ) {
							// Guideline 10: an optional credit, off until the site owner turns it on here. Nothing saved by an earlier version counts as a choice.
							$this->render_toggle_control(
								$name . '[widget_branding_enabled]',
								'aicc-widget-branding-enabled',
								'1',
								$widget_branding_enabled,
								__( 'Show a "Powered by Copilt" credit (optional)', 'copilt-recommendations-for-woocommerce' ),
								__( 'Off by default. If you turn it on, a small "Powered by Copilt" link appears below the recommendations on your storefront. Leave it off and nothing is shown.', 'copilt-recommendations-for-woocommerce' )
							);
						} else {
							$this->render_toggle_control(
								$name . '[widget_branding_enabled]',
								'aicc-widget-branding-enabled',
								'1',
								$widget_branding_enabled,
								__( 'Copilt Branding', 'copilt-recommendations-for-woocommerce' ),
								__( 'Displays a small, neutral Copilt signature below your recommendations.', 'copilt-recommendations-for-woocommerce' )
							);
						}
						?>
					</section>

					<section class="aicc-settings-card" aria-label="<?php esc_attr_e( 'Recommendation Display', 'copilt-recommendations-for-woocommerce' ); ?>">
						<div class="aicc-settings-card__head">
							<div>
								<h2 class="aicc-settings-title"><?php esc_html_e( 'Recommendation Display', 'copilt-recommendations-for-woocommerce' ); ?></h2>
								<p class="aicc-settings-subtitle"><?php esc_html_e( 'Choose whether Copilt replaces WooCommerce\'s native Related Products and Cross-Sells, or shows alongside them.', 'copilt-recommendations-for-woocommerce' ); ?></p>
							</div>
						</div>
						<div class="aicc-choice-grid">
							<?php
							$this->render_recommendation_display_choice( $name, 'ai_only', __( 'Copilt recommendations only', 'copilt-recommendations-for-woocommerce' ), __( 'Hides WooCommerce\'s native Related Products (product page) and Cross-Sells (cart page) so shoppers only see one recommendation system.', 'copilt-recommendations-for-woocommerce' ), $recommendation_display, true );
							$this->render_recommendation_display_choice( $name, 'both', __( 'Show both recommendation systems', 'copilt-recommendations-for-woocommerce' ), __( 'Keeps WooCommerce\'s native Related Products and Cross-Sells visible alongside the Copilt widget.', 'copilt-recommendations-for-woocommerce' ), $recommendation_display, false );
							?>
						</div>
						<p class="aicc-field-note"><?php esc_html_e( 'If the Copilt widget cannot show (for example because the store is not connected), WooCommerce\'s native recommendations always remain visible.', 'copilt-recommendations-for-woocommerce' ); ?></p>
					</section>
				</div>

				<div class="aicc-settings-stack">
					<section class="aicc-settings-card" aria-label="<?php esc_attr_e( 'System Health', 'copilt-recommendations-for-woocommerce' ); ?>">
						<div class="aicc-settings-card__head">
							<div>
								<h2 class="aicc-settings-title"><?php esc_html_e( 'System Health', 'copilt-recommendations-for-woocommerce' ); ?></h2>
								<p class="aicc-settings-subtitle"><?php esc_html_e( 'A quick view of what is ready and what is still waiting for data.', 'copilt-recommendations-for-woocommerce' ); ?></p>
							</div>
						</div>
							<div class="aicc-health-list">
								<?php $this->render_health_row( __( 'Store Connected', 'copilt-recommendations-for-woocommerce' ), $is_connected ? __( 'Connected', 'copilt-recommendations-for-woocommerce' ) : __( 'Needs setup', 'copilt-recommendations-for-woocommerce' ), $is_connected ? 'green' : 'amber' ); ?>
								<?php $this->render_health_row( __( 'Tracking Active', 'copilt-recommendations-for-woocommerce' ), $tracking_status_label, $tracking_status_tone ); ?>
								<?php
							// Stage 3 fix: $products_ready now means "has a
							// confirmed backend sync" (see get_dashboard_context()),
							// not "has local products" -- tone corrected to match
							// every other row's convention (green=done,
							// amber=needs action), which this row previously
							// inverted (amber for the true/ready case).
							$this->render_health_row( __( 'Products Ready', 'copilt-recommendations-for-woocommerce' ), $products_ready ? __( 'Synced', 'copilt-recommendations-for-woocommerce' ) : __( 'Not synced yet', 'copilt-recommendations-for-woocommerce' ), $products_ready ? 'green' : 'amber' );
							?>
								<?php
								// UX Refinement Program (Widget-Live trust fix, live-reproduced
								// gap: docs/ux-refinement-audit-2026-07-29.md §11): "Widget
								// Configured" is the same is_connected && tracking_enabled
								// precondition the old "Widget Live: Ready" label used to
								// claim was proof of a working storefront -- it is not, and
								// is now labeled for what it actually is. "Storefront
								// Rendering" is the separate, honest signal: whether a real
								// product-bearing response has actually left this server
								// recently, per the widget relay's own timestamp.
								$this->render_health_row( __( 'Widget Configured', 'copilt-recommendations-for-woocommerce' ), $widget_ready ? __( 'Configured', 'copilt-recommendations-for-woocommerce' ) : __( 'Not configured', 'copilt-recommendations-for-woocommerce' ), $widget_ready ? 'green' : 'amber' );
								if ( 'verified_recent' === $widget_storefront_status ) {
									$storefront_label = __( 'Recently verified', 'copilt-recommendations-for-woocommerce' );
									$storefront_tone   = 'green';
								} elseif ( 'verified_stale' === $widget_storefront_status ) {
									/* translators: %s: human-readable time since last verification, e.g. "3 days ago" */
									$storefront_label = sprintf( __( 'Verified %s ago - no recent activity', 'copilt-recommendations-for-woocommerce' ), human_time_diff( $widget_verified_at, time() ) );
									$storefront_tone   = 'amber';
								} else {
									$storefront_label = __( 'Not yet verified', 'copilt-recommendations-for-woocommerce' );
									$storefront_tone   = 'gray';
								}
								$this->render_health_row( __( 'Storefront Rendering', 'copilt-recommendations-for-woocommerce' ), $storefront_label, $storefront_tone );
								?>
								<?php $this->render_health_row( __( 'Orders & Activity', 'copilt-recommendations-for-woocommerce' ), $has_dashboard_data ? __( 'Data flowing', 'copilt-recommendations-for-woocommerce' ) : __( 'Waiting for orders', 'copilt-recommendations-for-woocommerce' ), $has_dashboard_data ? 'green' : 'amber' ); ?>
							</div>
					</section>

					<section class="aicc-settings-card" id="aicc-tracking-card" aria-label="<?php esc_attr_e( 'Tracking & Behavior', 'copilt-recommendations-for-woocommerce' ); ?>">
						<div class="aicc-settings-card__head">
							<div>
								<h2 class="aicc-settings-title"><?php esc_html_e( 'Tracking & Behavior', 'copilt-recommendations-for-woocommerce' ); ?></h2>
								<p class="aicc-settings-subtitle"><?php esc_html_e( 'Control how the storefront recommendation experience collects events.', 'copilt-recommendations-for-woocommerce' ); ?></p>
							</div>
						</div>
						<?php
						if ( self::explicit_shopper_optin_required() ) {
							$this->render_toggle_control(
								$name . '[tracking_enabled]',
								'aicc-tracking-enabled',
								'1',
								$tracking_enabled,
								__( 'Shopper tracking (optional)', 'copilt-recommendations-for-woocommerce' ),
								__( 'Off by default. If you turn it on, the plugin records storefront events (product views, recommendation clicks, add-to-cart actions) with a random visitor ID, and only for shoppers who give explicit consent. Recommendations work without it.', 'copilt-recommendations-for-woocommerce' )
							);
							?>
							<p class="aicc-field-note aicc-tracking-state" id="aicc-tracking-state">
								<?php
								if ( $tracking_enabled ) {
									$aicc_optin_ts = self::shopper_tracking_optin_timestamp();
									echo '<strong>' . esc_html__( 'Shopper statistics: ON.', 'copilt-recommendations-for-woocommerce' ) . '</strong> ';
									if ( $aicc_optin_ts > 0 ) {
										/* translators: %s: date the store owner turned shopper statistics on */
										echo esc_html( sprintf( __( 'You turned them on on %s.', 'copilt-recommendations-for-woocommerce' ), wp_date( get_option( 'date_format' ), $aicc_optin_ts ) ) ) . ' ';
									}
									esc_html_e( 'A shopper is tracked only after choosing "allow" for statistics in a consent tool that works with the WP Consent API.', 'copilt-recommendations-for-woocommerce' );
									if ( ! AICC_Consent::has_configured_consent_integration() ) {
										echo ' ' . esc_html__( 'No such consent tool was detected, so nothing is collected from shoppers yet.', 'copilt-recommendations-for-woocommerce' );
									}
								} else {
									echo '<strong>' . esc_html__( 'Shopper statistics: OFF.', 'copilt-recommendations-for-woocommerce' ) . '</strong> ';
									esc_html_e( 'No cookie is set, no shopper event is sent and no visitor ID is saved on orders. If an earlier version had statistics on by default, they are off now until you turn them on here.', 'copilt-recommendations-for-woocommerce' );
								}
								?>
								<a href="#<?php echo esc_attr( AICC_Consent::PRIVACY_ANCHOR ); ?>"><?php esc_html_e( 'What is collected and sent: Data & privacy', 'copilt-recommendations-for-woocommerce' ); ?></a>
								<?php esc_html_e( 'You remain responsible for your consent banner and your privacy policy.', 'copilt-recommendations-for-woocommerce' ); ?>
							</p>
							<?php
						} else {
							$this->render_toggle_control(
								$name . '[tracking_enabled]',
								'aicc-tracking-enabled',
								'1',
								$tracking_enabled,
								__( 'Tracking', 'copilt-recommendations-for-woocommerce' ),
								__( 'Collect storefront events such as product views, recommendation clicks, and add-to-cart actions.', 'copilt-recommendations-for-woocommerce' )
							);
						}
						?>
					</section>

					<?php AICC_Consent::render_privacy_panel(); ?>

						<section class="aicc-settings-card" aria-label="<?php esc_attr_e( 'Advanced Settings', 'copilt-recommendations-for-woocommerce' ); ?>">
							<details>
								<summary class="aicc-settings-title"><?php esc_html_e( 'Advanced Settings', 'copilt-recommendations-for-woocommerce' ); ?></summary>
							<p class="aicc-settings-subtitle aicc-mt-8"><?php esc_html_e( 'Technical connection settings for beta, support, and troubleshooting.', 'copilt-recommendations-for-woocommerce' ); ?></p>
							<?php
							// No API Key field here (Phase B5.5) — the credential is
							// generated and stored by the plugin itself; see the
							// Store ID / connection status in Advanced Details above.
							?>
							<?php
							$this->render_toggle_control(
								$name . '[debug_mode]',
								'aicc-debug-mode',
								'1',
								$debug_enabled,
								__( 'Debug Mode', 'copilt-recommendations-for-woocommerce' ),
								__( 'Developer logs for troubleshooting. Keep off for normal store operation.', 'copilt-recommendations-for-woocommerce' )
							);
							?>
						</details>
					</section>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Active-Copilt Dashboard round: the first thing rendered on the page,
	 * at every viewport (desktop and mobile alike, since it is simply first
	 * in source order -- no viewport-specific markup was needed to satisfy
	 * the "first viewport" requirement). Answers, in order: is Copilt
	 * working; what's the highest-priority thing to do; why; what evidence
	 * supports it; is it safe. All content comes from compute_primary_signal()
	 * -- this method only renders it.
	 */
	private function render_copilot_signal_card( array $signal ) {
		?>
		<section class="aicc-copilot-signal aicc-copilot-signal--<?php echo esc_attr( $signal['status_tone'] ); ?>" aria-label="<?php esc_attr_e( 'Copilt status and recommended action', 'copilt-recommendations-for-woocommerce' ); ?>">
			<div class="aicc-copilot-signal__status">
				<span class="aicc-status-badge aicc-status-badge--<?php echo esc_attr( $signal['status_tone'] ); ?>"><?php echo esc_html( $signal['status_label'] ); ?></span>
			</div>
			<p class="aicc-copilot-signal__status-sentence"><?php echo esc_html( $signal['status_sentence'] ); ?></p>
			<?php if ( $signal['action_label'] ) : ?>
				<h2 class="aicc-copilot-signal__action">
					<?php if ( $signal['action_url'] ) : ?>
						<a href="<?php echo esc_url( $signal['action_url'] ); ?>"><?php echo esc_html( $signal['action_label'] ); ?></a>
					<?php else : ?>
						<?php echo esc_html( $signal['action_label'] ); ?>
					<?php endif; ?>
				</h2>
			<?php endif; ?>
			<p class="aicc-copilot-signal__reason"><?php echo esc_html( $signal['reason'] ); ?></p>
			<p class="aicc-copilot-signal__evidence"><span class="dashicons dashicons-visibility aicc-di-14" aria-hidden="true"></span> <?php echo esc_html( $signal['evidence'] ); ?></p>
			<?php if ( $signal['safety_note'] ) : ?>
				<p class="aicc-copilot-signal__safety"><span class="dashicons dashicons-shield aicc-di-14" aria-hidden="true"></span> <?php echo esc_html( $signal['safety_note'] ); ?></p>
			<?php endif; ?>
			<?php
			// Owner feedback (2026-07-30): the persistent bottom-right
			// launcher was "too easy to miss" and "not prominent enough for
			// such an important interaction path" -- Reco needed a second,
			// contextual entry point near the top of the Dashboard, not
			// just a single small persistent tab. This button lives inside
			// the Signal Card itself (the first thing on the page) and
			// opens the exact same Reco panel via a shared
			// data-aicc-reco-trigger convention (reco.js listens for a
			// click on ANY element with this attribute, not just the
			// launcher) -- one panel, two ways in.
			//
			// Critical-review finding (2026-07-30): the first version of
			// this button opened a generic, blank chat -- "about this"
			// promised context the click didn't deliver, effectively a
			// relabeled duplicate of the launcher. data-aicc-reco-seed
			// carries a real starter question that reco.js auto-submits on
			// click, routed to Reco's own "daily focus" intent
			// (class-aicc-reco.php response_daily_focus()) -- the SAME
			// underlying signal data this card already shows, so the
			// answer is genuinely grounded in "this," not generic.
			//
			// Second owner round (2026-07-30): "still not visually
			// attractive or prominent enough... feels too weak and too
			// secondary... should feel like a true primary action." A
			// dedicated design review (independent agent) diagnosed the
			// root issue precisely: an OUTLINED pill next to a bold dark
			// headline reads as secondary by basic UI convention (border =
			// secondary, fill = primary) regardless of color choice.
			// Rebuilt as a solid --aicc-gradient fill (the same paint the
			// launcher already uses, reinforcing "this color = Reco," but
			// a different FORM -- wider, two-line, avatar-led -- so the
			// two entry points read as complementary, not duplicated). The
			// headline is now the literal real question this button asks
			// ("What should I focus on today?"), making the button 100%
			// truthful about what happens on click, with a real Reco face
			// (not the generic logomark) leading it -- per the owner's
			// separate instruction that Reco's real character, not a
			// generic icon, should represent it everywhere in this UI, not
			// just inside the chat panel itself. Deliberately NOT
			// full-width, NOT given the launcher's colored glow shadow
			// (would read as an alert, not an invitation), and the avatar
			// does not animate -- restraint per this same review's own
			// "where prominent becomes loud" guidance.
			?>
			<button type="button" class="aicc-copilot-signal__ask-reco" data-aicc-reco-trigger data-aicc-reco-seed="<?php echo esc_attr__( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ); ?>">
				<?php if ( self::reco_mascot_available() ) : ?>
					<img class="aicc-copilot-signal__ask-reco-avatar" src="<?php echo esc_url( AICC_PLUGIN_URL . 'assets/images/reco/reco-neutral.webp' ); ?>" alt="" width="36" height="36">
				<?php else : ?>
					<?php // The plugin's own logomark (original artwork, GPL) when the mascot picture is not shipped. ?>
					<svg class="aicc-copilot-signal__ask-reco-avatar" width="36" height="36" viewBox="0 0 32 32" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false"><defs><linearGradient id="aicc-ask-avatar-grad" x1="0" y1="0" x2="32" y2="32" gradientUnits="userSpaceOnUse"><stop stop-color="#2563eb"/><stop offset="1" stop-color="#10b981"/></linearGradient></defs><rect width="32" height="32" rx="10" fill="url(#aicc-ask-avatar-grad)"/><rect x="14" y="4.5" width="4" height="3" rx="1.5" fill="#ffffff" opacity="0.9"/><rect x="6.5" y="9" width="19" height="15" rx="5" fill="#ffffff" opacity="0.95"/><circle cx="12.5" cy="15" r="1.7" fill="#0b1220"/><circle cx="19.5" cy="15" r="1.7" fill="#0b1220"/><path d="M12.5 18.8 Q16 21.4 19.5 18.8" stroke="#0b1220" stroke-width="1.6" stroke-linecap="round" fill="none"/></svg>
				<?php endif; ?>
				<span class="aicc-copilot-signal__ask-reco-text">
					<span class="aicc-copilot-signal__ask-reco-title"><?php esc_html_e( 'What should I focus on today?', 'copilt-recommendations-for-woocommerce' ); ?></span>
					<?php
					/* Owner round 4 (2026-07-30): "does not communicate the
					   broader value and capabilities of Reco... only implies
					   Reco can explain the current signal." Replaces the
					   prior single-purpose subtext with the owner's own
					   preferred copy hypothesis, kept verbatim -- it maps to
					   3 real, already-shipped intents (status_check,
					   blockers, daily_focus in class-aicc-reco.php), so
					   nothing here is promised that Reco cannot actually
					   answer. Deliberately does NOT add "metrics" or
					   "performance" (tempting, since the owner's brief lists
					   it) -- an independent design-critique pass flagged
					   that today's classify_intent() has no dedicated
					   general performance-question intent outside the new
					   diagnostic branches this round adds, so promising it
					   here would reintroduce the exact overpromise problem
					   being fixed. Verified to fit 2 lines on a 375px
					   viewport without truncation (live browser check). */
					?>
					<span class="aicc-copilot-signal__ask-reco-sub"><?php esc_html_e( 'Ask Reco to explain your status, highlight blockers, and suggest the next best action.', 'copilt-recommendations-for-woocommerce' ); ?></span>
				</span>
			</button>
		</section>
		<?php
	}

	// -------------------------------------------------------------------------
	// 14-Day Value Report (docs/product/14-day-value-report-spec.md).
	// Entry point is render_value_report_section() -- called once from
	// render_page() (see that method's own call site, right before
	// render_copilot_signal_card()). Everything below is additive: it
	// renders nothing at all before first activation (no real anchor yet --
	// see AICC_Onboarding::get_value_report_anchor_at()), and nothing in
	// the rest of the Dashboard is changed by its presence.
	// -------------------------------------------------------------------------

	/**
	 * Dispatches on lifecycle phase (AICC_Value_Report::get_lifecycle_phase()):
	 * the dedicated 14-day report for Day 1-14, or the ongoing "AICC Impact"
	 * surface from Day 15 onward (spec §4.7) -- never both, and never a
	 * stale "Day 15 of 14" state. $ctx is the SAME get_dashboard_context()
	 * result render_page() already computed for the rest of the page.
	 * $summary_30d is the SAME fetch_dashboard_summary() (days=30) result
	 * render_page() already fetched for the existing Dashboard sections --
	 * reused as-is for the ongoing AICC Impact view below (no extra network
	 * call for that phase; only the still-active 14-day report needs its
	 * own separately windowed, separately cached days=14 fetch, see
	 * get_value_report_metrics_snapshot()).
	 */
	private function render_value_report_section( array $ctx, $summary_30d ) {
		// CP2A-9 (item 17): $ctx['is_connected'] alone is Backend
		// registration (AICC_API_Client::is_registered()), which is true
		// even in shadow mode with NO commercial license at all --
		// insufficient evidence that this store has a live commercial
		// relationship. Requires a genuinely ACTIVE license too, so an
		// expired/suspended/never-licensed store never sees the
		// first-14-days report. (Production 21: the report no longer
		// states a refund date -- see render_value_report_active().)
		if ( ! $ctx['is_connected'] || AICC_License_Client::STATE_ACTIVE !== AICC_License_Client::resolve_state() ) {
			// No real activation anchor before first connection -- see
			// AICC_Onboarding::get_value_report_anchor_at()'s own "returns 0
			// for a store that has never connected" contract.
			return;
		}
		$anchor = AICC_Onboarding::get_value_report_anchor_at();
		if ( $anchor <= 0 ) {
			return;
		}
		$phase = AICC_Value_Report::get_lifecycle_phase( $anchor );
		if ( 'value_report' === $phase ) {
			$this->render_value_report_active( $ctx, $anchor );
		} else {
			$this->render_aicc_impact_section( $ctx, $summary_30d );
		}
	}

	/** The Day 1-14 "Your first 14 days with AICC" report (spec §4.1, §4.4-§4.6). */
	private function render_value_report_active( array $ctx, $anchor ) {
		$day_number = AICC_Value_Report::get_day_number( $anchor );
		// Production 21: this report deliberately says NOTHING about a
		// guarantee or a refund date. The Plugin cannot tell a free promotional
		// grant (no payment, so nothing to refund) from a paid licence -- it
		// reads only status/plan/expires_at/issued_at -- and the date it used to
		// print (anchor + 14 days) is the licence's issued_at, which is also the
		// wrong date for a grant later converted to a paid plan. Any refund
		// terms belong on the Control Plane account page and the published
		// refund policy, which know the order.
		// Spec §2.2 engineering note: the Value Report's shopper-activity
		// metrics are windowed to the merchant's actual first 14 days, never
		// the Dashboard's usual rolling 30-day window -- this is its OWN
		// separately cached snapshot (fetch_dashboard_summary(14)), never the
		// $summary_30d the rest of render_page() uses.
		$summary     = self::get_value_report_metrics_snapshot();
		$has_summary = 'ok' === ( $summary['status'] ?? '' );
		$data        = $has_summary ? $summary['data'] : array();

		$orders_sentence = $has_summary
			? sprintf(
				/* translators: %s: number of orders synced in the merchant's first 14 days */
				__( '%s orders synced in your first 14 days', 'copilt-recommendations-for-woocommerce' ),
				number_format_i18n( (int) ( $data['orders_count'] ?? 0 ) )
			)
			: __( 'Order sync activity is not available right now. Check back shortly.', 'copilt-recommendations-for-woocommerce' );
		?>
		<section class="aicc-vr" aria-label="<?php esc_attr_e( 'Your first 14 days with Copilt', 'copilt-recommendations-for-woocommerce' ); ?>">
			<div class="aicc-vr__head">
				<h2 class="aicc-vr__title"><?php esc_html_e( 'Your first 14 days with Copilt', 'copilt-recommendations-for-woocommerce' ); ?></h2>
				<span class="aicc-vr__day-badge">
					<?php
					printf(
						/* translators: %d: current day number of the 14-day report */
						esc_html__( 'DAY %d OF 14', 'copilt-recommendations-for-woocommerce' ),
						(int) $day_number
					);
					?>
				</span>
			</div>
			<?php if ( AICC_Value_Report::WINDOW_DAYS === $day_number ) : ?>
				<?php
				// Spec §4.6 (Day 14): a clear, non-alarming notice that the
				// report will transition. (Production 21: the spec's "restatement
				// of the refund-window date" is intentionally not rendered, see
				// the note at the top of this method.)
				?>
				<p class="aicc-vr__transition-notice">
					<?php esc_html_e( 'This is the last day of your 14-day report. Starting tomorrow, this section becomes your ongoing Copilt Impact summary - the same kinds of facts, shown on a rolling basis, without the day counter.', 'copilt-recommendations-for-woocommerce' ); ?>
				</p>
			<?php endif; ?>
			<div class="aicc-vr__groups">
				<?php
				$this->render_value_report_learned_group( $ctx, $orders_sentence );
				// Spec §4.5 (Day 7): at the midpoint, an empty shopper-activity
				// group gets the more specific Priority Issue message (when a
				// real blocker explains it) instead of the generic Day-1-style
				// "still learning" copy.
				$this->render_value_report_shoppers_group( $data, $has_summary, $day_number >= 7 );
				$this->render_value_report_reco_group();
				?>
			</div>
		</section>
		<?php
	}

	/**
	 * Day 15+ ongoing surface (spec §4.7): the retired "Day X of 14" framing
	 * is gone (irrelevant once the first 14 days have passed) -- everything else is the SAME three
	 * metric families on a rolling basis, per the spec's own "even a simple,
	 * unpolished version ... is fine, but it must actually replace the
	 * 14-day framing" instruction. Deliberately reuses $summary_30d (already
	 * fetched by render_page() for the rest of the Dashboard) rather than a
	 * fresh days=14 fetch -- an ongoing surface has no reason to stay pinned
	 * to a 14-day window once the merchant's first 14 days are over.
	 */
	private function render_aicc_impact_section( array $ctx, $summary_30d ) {
		$has_summary = 'ok' === ( $summary_30d['status'] ?? '' );
		$data        = $has_summary ? $summary_30d['data'] : array();

		$orders_sentence = $has_summary
			? sprintf(
				/* translators: %s: number of orders synced in the last 30 days */
				__( '%s orders synced in the last 30 days', 'copilt-recommendations-for-woocommerce' ),
				number_format_i18n( (int) ( $data['orders_count'] ?? 0 ) )
			)
			: __( 'Order sync activity is not available right now. Check back shortly.', 'copilt-recommendations-for-woocommerce' );
		?>
		<section class="aicc-vr" aria-label="<?php esc_attr_e( 'Copilt Impact', 'copilt-recommendations-for-woocommerce' ); ?>">
			<div class="aicc-vr__head">
				<h2 class="aicc-vr__title"><?php esc_html_e( 'Copilt Impact', 'copilt-recommendations-for-woocommerce' ); ?></h2>
			</div>
			<p class="aicc-vr__refund"><?php esc_html_e( 'An ongoing summary of what Copilt has learned, what shoppers have done, and what Reco has found. Your 14-day report has ended; this view continues on a rolling basis.', 'copilt-recommendations-for-woocommerce' ); ?></p>
			<div class="aicc-vr__groups">
				<?php
				$this->render_value_report_learned_group( $ctx, $orders_sentence );
				$this->render_value_report_shoppers_group( $data, $has_summary, true );
				$this->render_value_report_reco_group();
				?>
			</div>
		</section>
		<?php
	}

	/**
	 * "What AICC has learned" (spec §2.1). $orders_sentence is a fully
	 * composed, already-translated sentence (the one metric in this group
	 * whose exact wording differs between the 14-day report and the
	 * ongoing AICC Impact view -- see each caller's own comment).
	 *
	 * Two of these five metrics have no real Plugin-local data source this
	 * round (both need a new Backend COUNT endpoint per spec §3, out of
	 * this round's scope -- see this round's own commit message):
	 * "Recommendation relationships discovered" always shows the spec's own
	 * §4.3 honest empty pattern, never a fabricated count. "Products
	 * synchronized" DOES have a real, if imperfect, local fallback
	 * (AICC_Onboarding::get_catalog_synced_count() / get_local_product_count())
	 * -- used here per this round's own brief, with the spec's own disclosed
	 * caveat that it under-counts a catalog larger than one sync page.
	 */
	private function render_value_report_learned_group( array $ctx, $orders_sentence ) {
		$synced_count = AICC_Onboarding::get_catalog_synced_count();
		$total_count  = self::get_local_product_count();

		echo '<div class="aicc-vr__group">';
		echo '<h3 class="aicc-vr__group-title">' . esc_html__( 'What Copilt has learned', 'copilt-recommendations-for-woocommerce' ) . '</h3>';
		echo '<div class="aicc-vr__tiles">';

		$this->render_value_report_tile(
			__( 'Products synchronized', 'copilt-recommendations-for-woocommerce' ),
			sprintf(
				/* translators: 1: number of products synced so far. 2: total local product count. */
				__( '%1$s of %2$s products synchronized', 'copilt-recommendations-for-woocommerce' ),
				number_format_i18n( $synced_count ),
				number_format_i18n( $total_count )
			),
			// Spec §4.3: "if sync is incomplete, show the 'X of Y
			// synchronized' progress fact itself as the informative content" --
			// that fact is the tile's own value above; this note only adds the
			// spec's own "still learning" framing when sync genuinely hasn't
			// started at all yet.
			( 0 === $synced_count ) ? __( 'Reco is still learning your store.', 'copilt-recommendations-for-woocommerce' ) : ''
		);

		$this->render_value_report_tile( __( 'Orders synchronized', 'copilt-recommendations-for-woocommerce' ), $orders_sentence );

		$this->render_value_report_tile(
			__( 'Recommendation relationships', 'copilt-recommendations-for-woocommerce' ),
			__( 'Your first recommendation relationships will appear here once enough signal is available.', 'copilt-recommendations-for-woocommerce' )
		);

		$widget_status = $ctx['widget_storefront_status'];
		if ( 'verified_recent' === $widget_status ) {
			$active_text = __( 'Recommendations are live on your storefront.', 'copilt-recommendations-for-woocommerce' );
		} elseif ( 'verified_stale' === $widget_status ) {
			$active_text = __( "Recommendations were live, but haven't confirmed a serve recently.", 'copilt-recommendations-for-woocommerce' );
		} else {
			$active_text = __( "Recommendations haven't started serving yet.", 'copilt-recommendations-for-woocommerce' );
		}
		$this->render_value_report_tile( __( 'Recommendations active', 'copilt-recommendations-for-woocommerce' ), $active_text );

		$this->render_value_report_tile(
			__( 'Technical Readiness', 'copilt-recommendations-for-woocommerce' ),
			sprintf(
				/* translators: 1: readiness label (e.g. "Excellent"). 2: readiness score, 0-100. */
				__( '%1$s (%2$d%%)', 'copilt-recommendations-for-woocommerce' ),
				$ctx['health_label'],
				(int) $ctx['health_score']
			),
			'',
			// Spec §5's "one-way ratchet" caution, carried into the one place
			// this score appears in the Value Report.
			__( 'Measures setup completeness only (connection, tracking, sync, and storefront verification). It can reach 100% early and stay there. It does not measure how well recommendations performed during this period.', 'copilt-recommendations-for-woocommerce' )
		);

		echo '</div></div>';
	}

	/**
	 * "What shoppers have done" (spec §2.2). $show_priority_issue_when_empty
	 * is true at the Day 7 midpoint (spec §4.5) and for the ongoing AICC
	 * Impact view -- both prefer the specific real Priority Issue over the
	 * generic "still learning" copy when the group is genuinely empty and a
	 * real blocker explains why.
	 */
	private function render_value_report_shoppers_group( array $data, $has_summary, $show_priority_issue_when_empty ) {
		list( $fmt_int, , $fmt_cur ) = self::metric_value_formatters();

		$impressions  = (int) ( $data['impressions_count'] ?? 0 );
		$clicks       = (int) ( $data['clicks_count'] ?? 0 );
		$bundle_count = (int) ( $data['bundle_add_to_cart_count'] ?? 0 );
		$bundle_value = (float) ( $data['bundle_add_to_cart_value'] ?? 0 );

		// RC-panel data-correctness convention (same as resolve_metric_display()
		// elsewhere in this file): attribution fields are only "known zero"
		// when the Backend actually reported a real (non-null) value -- a
		// null/missing field means "not available," never a silently
		// fabricated 0.
		$attr_orders_known  = $has_summary && isset( $data['attributed_orders_count'] ) && null !== $data['attributed_orders_count'];
		$attr_orders        = $attr_orders_known ? (int) $data['attributed_orders_count'] : 0;
		$attr_revenue_known = $has_summary && isset( $data['attributed_revenue'] ) && null !== $data['attributed_revenue'];
		$attr_revenue       = $attr_revenue_known ? (float) $data['attributed_revenue'] : 0.0;

		$all_zero = ( 0 === $impressions && 0 === $clicks && 0 === $bundle_count && 0 === $attr_orders && 0.0 === $attr_revenue );

		echo '<div class="aicc-vr__group">';
		echo '<h3 class="aicc-vr__group-title">' . esc_html__( 'What shoppers have done', 'copilt-recommendations-for-woocommerce' ) . '</h3>';

		if ( ! $has_summary || $all_zero ) {
			// Spec §4.3: "show 'No shopper activity yet ...', not a
			// zeroed-out grid of tiles that looks like a bug."
			$message = $has_summary
				? __( 'No shopper activity yet. This will fill in as your storefront gets traffic.', 'copilt-recommendations-for-woocommerce' )
				: __( 'Shopper activity is not available right now. Check back shortly.', 'copilt-recommendations-for-woocommerce' );
			if ( $has_summary && ! self::shopper_tracking_switch_on() ) {
				// P47 (privacy review P-6): with shopper statistics off nothing can arrive, so do not promise it.
				$message = __( 'Shopper statistics are off, so no shopper activity is collected. Turn them on under Tracking & Behavior to see it here.', 'copilt-recommendations-for-woocommerce' );
			}

			if ( $has_summary && $show_priority_issue_when_empty ) {
				// No $ctx argument: AICC_Reco's own get_reco_context() shape
				// (is_connected/products_synced/tracking_enabled/...) is NOT
				// the same shape as this file's own get_dashboard_context()
				// (products_ready, no products_synced key at all) -- passing
				// the wrong shape here would silently misread every blocker
				// check. Letting the wrapper build its own context is Task
				// 1's own "reuse the same context-building logic" contract.
				$priority = AICC_Reco::instance()->get_priority_issue_card();
				// Checked against the real source, not assumed:
				// response_needs_attention_first() uses severity 'warning'
				// ONLY on its real-blocker branch -- its own "nothing
				// urgently needs attention" branch uses 'success' (not
				// 'info'), and response_onboarding_redirect() (reached via
				// this same wrapper's onboarding-incomplete gate) uses
				// 'info'. 'warning' is therefore the one value that
				// specifically means "a real, active setup blocker exists,"
				// which is the only case more specific than the generic
				// message above.
				if ( 'warning' === $priority['severity'] ) {
					$message = $priority['message'];
				}
			}
			echo '<p class="aicc-vr__empty">' . esc_html( $message ) . '</p>';
			echo '</div>';
			return;
		}

		// Spec §2.5, the single highest-risk wording decision in the whole
		// spec: this tooltip is attached to BOTH attribution tiles below,
		// never omitted from either.
		$attribution_tooltip = __( 'Attributed means the qualifying order followed a tracked recommendation interaction under Copilt\'s attribution rules. It does not prove the recommendation was the sole or incremental cause of the sale.', 'copilt-recommendations-for-woocommerce' );

		echo '<div class="aicc-vr__tiles">';

		$this->render_value_report_tile(
			__( 'Recommendation views', 'copilt-recommendations-for-woocommerce' ),
			sprintf( /* translators: %s: number of times shoppers saw a recommendation */ __( 'Shoppers saw a recommendation %s times', 'copilt-recommendations-for-woocommerce' ), $fmt_int( $impressions ) )
		);
		$this->render_value_report_tile(
			__( 'Recommendation clicks', 'copilt-recommendations-for-woocommerce' ),
			sprintf( /* translators: %s: number of times shoppers clicked a recommendation */ __( 'Shoppers clicked a recommendation %s times', 'copilt-recommendations-for-woocommerce' ), $fmt_int( $clicks ) )
		);
		$this->render_value_report_tile(
			__( 'Bundle cart additions', 'copilt-recommendations-for-woocommerce' ),
			sprintf(
				/* translators: 1: number of bundle add-to-carts. 2: total value added to cart this way. */
				__( 'Shoppers added a recommended bundle to their cart %1$s times, worth %2$s in cart value', 'copilt-recommendations-for-woocommerce' ),
				$fmt_int( $bundle_count ),
				$fmt_cur( $bundle_value )
			),
			// Carried forward verbatim -- this Plugin's own existing
			// metric_registry() tooltip for bundle_add_to_cart_value
			// (class-aicc-settings.php) uses this exact sentence; shown here
			// as visible note text (not hover-only) for a disclosure the spec
			// calls "not optional."
			__( 'Not all of these purchases completed.', 'copilt-recommendations-for-woocommerce' )
		);
		$this->render_value_report_tile(
			__( 'Qualifying attributed orders', 'copilt-recommendations-for-woocommerce' ),
			$attr_orders_known
				? sprintf( /* translators: %s: number of attributed orders */ __( '%s orders followed a shopper adding a recommended bundle to their cart', 'copilt-recommendations-for-woocommerce' ), $fmt_int( $attr_orders ) )
				: __( 'Attributed-order data is not available right now.', 'copilt-recommendations-for-woocommerce' ),
			'',
			$attribution_tooltip
		);
		$this->render_value_report_tile(
			__( 'Recommendation-assisted revenue', 'copilt-recommendations-for-woocommerce' ),
			$attr_revenue_known
				? sprintf( /* translators: %s: recommendation-assisted revenue amount, already formatted with currency symbol */ __( '%s in recommendation-assisted revenue - orders placed after a shopper added a recommended bundle to their cart', 'copilt-recommendations-for-woocommerce' ), $fmt_cur( $attr_revenue ) )
				: __( 'Attributed-revenue data is not available right now.', 'copilt-recommendations-for-woocommerce' ),
			'',
			$attribution_tooltip
		);

		echo '</div></div>';
	}

	/**
	 * "What Reco found" (spec §2.3). Priority issue / recommended action /
	 * action plan use Task 1's non-interactive AICC_Reco wrappers verbatim --
	 * their own real, deterministic, already-tested fallback copy IS this
	 * group's honest "nothing to report yet" empty state (e.g.
	 * response_needs_attention_first()'s own "Nothing urgently needs
	 * attention ..." branch), so no separate empty-state layer is added
	 * here for those three tiles.
	 *
	 * "Strongest product relationship" has no real Plugin-local data source
	 * this round (needs a new Backend query per spec §3, out of this
	 * round's scope) -- always shows a statement that this dashboard does not
	 * rank relationships yet, never a fabricated pairing and never a claim that
	 * the store lacks order history (the live recommendations may already be
	 * learning from it; P34).
	 */
	private function render_value_report_reco_group() {
		// No $ctx argument passed into any of the three wrapper calls below
		// -- see render_value_report_shoppers_group()'s own comment on this
		// same point: AICC_Reco's get_reco_context() shape and this file's
		// own get_dashboard_context() shape use different keys for the same
		// facts (products_synced vs. products_ready, notably), so each
		// wrapper builds its own correct context internally instead.
		$reco = AICC_Reco::instance();

		echo '<div class="aicc-vr__group">';
		echo '<h3 class="aicc-vr__group-title">' . esc_html__( 'What Reco found', 'copilt-recommendations-for-woocommerce' ) . '</h3>';
		echo '<div class="aicc-vr__tiles">';

		$this->render_value_report_tile(
			__( 'Strongest product relationship', 'copilt-recommendations-for-woocommerce' ),
			__( 'This dashboard does not rank product relationships yet. Your product and cart pages can still learn from your order history as it builds up.', 'copilt-recommendations-for-woocommerce' )
		);

		$priority = $reco->get_priority_issue_card();
		$this->render_value_report_tile( __( 'Priority issue', 'copilt-recommendations-for-woocommerce' ), $priority['message'] );

		$action = $reco->get_recommended_action_card();
		$this->render_value_report_tile( __( 'Recommended action', 'copilt-recommendations-for-woocommerce' ), $action['message'] );

		$plan = $reco->get_action_plan_card();
		$this->render_value_report_tile( __( 'Action plan', 'copilt-recommendations-for-woocommerce' ), $plan['message'] );

		echo '</div></div>';
	}

	/** Shared tile markup for every Value Report metric. $tooltip uses the same page-global .aicc-tip[data-tip] mechanism every other card on this page already uses (wired in assets/js/admin.js). */
	private function render_value_report_tile( $label, $value, $note = '', $tooltip = '' ) {
		echo '<div class="aicc-vr__tile">';
		echo '<div class="aicc-vr__tile-label">' . esc_html( $label );
		if ( $tooltip ) {
			echo '<span class="aicc-tip" data-tip="' . esc_attr( $tooltip ) . '" tabindex="0" aria-label="' . esc_attr( $tooltip ) . '">?</span>';
		}
		echo '</div>';
		echo '<div class="aicc-vr__tile-value">' . esc_html( $value ) . '</div>';
		if ( $note ) {
			echo '<p class="aicc-vr__tile-note">' . esc_html( $note ) . '</p>';
		}
		echo '</div>';
	}

	/** Hero headline. A lost entitlement must not read as "actively monitoring". */
	private function hero_title( $is_connected ) {
		if ( ! $is_connected ) {
			return __( 'Connect your store to start collecting customer behavior and generating recommendations.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( AICC_License_Client::is_registered_but_unconfirmed() ) {
			return __( 'This store is registered with Copilt, but your plan is not confirmed yet.', 'copilt-recommendations-for-woocommerce' );
		}
		$problem = AICC_License_Client::entitlement_problem_state();
		if ( AICC_License_Client::STATE_EXPIRED === $problem ) {
			return __( 'Copilt is paused: your Copilt plan has expired.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( AICC_License_Client::STATE_ACTIVATION_REMOVED === $problem ) {
			return __( 'Copilt is paused: this store was disconnected from your Copilt plan.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( '' !== $problem ) {
			return __( 'Copilt is paused: your Copilt plan is not active.', 'copilt-recommendations-for-woocommerce' );
		}
		return __( 'Your store is connected and Copilt is actively monitoring customer behavior.', 'copilt-recommendations-for-woocommerce' );
	}

	/**
	 * Reco's opening line. A lost entitlement must not read as "looks healthy" -- and Reco does not greet
	 * there at all: the panel is not even loaded in those states (see enqueue_reco_assets()), and if this
	 * were ever called for one it returns a neutral status sentence with no persona ("Hi, I'm Reco").
	 */
	private static function reco_welcome_text( $setup_incomplete ) {
		$problem = AICC_License_Client::entitlement_problem_state();
		if ( AICC_License_Client::STATE_EXPIRED === $problem ) {
			return __( 'Copilt is paused because your plan has expired.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( AICC_License_Client::STATE_ACTIVATION_REMOVED === $problem ) {
			return __( 'Copilt is paused because this store was disconnected from your plan.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( '' !== $problem ) {
			return __( 'Copilt is paused because your plan is not active.', 'copilt-recommendations-for-woocommerce' );
		}
		return $setup_incomplete
			? __( "Hi, I'm Reco, your store advisor. A few setup steps are still open; choose a question below to see what's next, or explore what I can help with.", 'copilt-recommendations-for-woocommerce' )
			: __( "Hi, I'm Reco, your store advisor. Your store looks healthy. Choose a question below to see what to focus on today, or explore what I can help with.", 'copilt-recommendations-for-woocommerce' );
	}

	/**
	 * Production Readiness Closure round (2026-07-30), Workstream D:
	 * reconciles the Hero score with Reco's own Status Card without
	 * touching calculate_store_health_score()'s frozen weighted formula
	 * (confirmed safe by an independent review -- this score has exactly
	 * one consumer, this method, so relabeling it changes nothing else).
	 * The score itself measures only 5 technical-setup booleans (connected/
	 * tracking/products/widget/ever-observed-activity, see the function
	 * above) -- it was previously titled "Store Health," which a merchant
	 * could reasonably read as "my business is doing well," even at 100%
	 * with zero real orders this period (the has_dashboard_data input is a
	 * permanent one-way ratchet -- true forever after the first-ever
	 * order/impression/click, never reflecting the CURRENT period).
	 * Retitled "Technical Readiness" -- an accurate description of exactly
	 * what the 5 inputs measure. (A separate "Recommendation Activity"
	 * line, added here in the original Workstream D round, was removed in
	 * the Stage 1B-R2K redundancy closure below -- it had become a byte-
	 * identical duplicate of Copilt Signal Card's own period line.)
	 */
	private function render_premium_hero( $is_connected, $tracking_enabled, $products_ready, $widget_ready, $has_dashboard_data, $health_score, $health_label, $connect_url ) {
		// Pre-cutover release-integrity fix: this method referenced
		// $tracking_gated_off below (in the "all healthy" collapse
		// condition and the hero pill label) without ever receiving or
		// defining it -- a genuine, live "Undefined variable" PHP warning,
		// present since this method was first written and merely inherited
		// by this patch, not introduced by it. $tracking_enabled IS already
		// a parameter here, so the fix recomputes the SAME site-level
		// check render_premium_settings_dashboard() and
		// render_performance_section() both use -- AICC_Consent::
		// tracking_configured() -- rather than threading a redundant extra
		// parameter through the one real call site (render_page()).
		$tracking_gated_off = $tracking_enabled && ! AICC_Consent::tracking_configured();
		$title = $this->hero_title( $is_connected );
		// Stage 1B-R2K top-of-page redundancy closure (D16 finding: "connected
		// and healthy" was stated ~5 times before any scrolling). Classified
		// every top-of-page status statement (UNIQUE / DUPLICATE /
		// CONTEXTUALLY NECESSARY / REMOVE-COLLAPSE), documented in full in
		// docs/momentum-r2-release-candidate.md §26. This method's own two
		// paragraph lines ($summary_text / $activity, removed below)
		// DUPLICATED Copilt Signal Card immediately above this section
		// (render_copilot_signal_card(), which already states "Active" +
		// "no action needed" + the real period activity numbers) -- kept
		// only $title, the section's own heading, which is the first and
		// most prominent statement, not a restatement of something already
		// said.
		?>
		<section class="aicc-hero" aria-label="<?php esc_attr_e( 'Copilt Control Center', 'copilt-recommendations-for-woocommerce' ); ?>">
			<div class="aicc-hero__grid">
				<div>
					<div class="aicc-hero__eyebrow">
						<span class="dashicons dashicons-chart-line aicc-di-14"></span>
						<?php esc_html_e( 'Copilt Control Center', 'copilt-recommendations-for-woocommerce' ); ?>
					</div>
					<h2 class="aicc-hero__title"><?php echo esc_html( $title ); ?></h2>
					<?php
					// Progressive disclosure (operator instruction: "if healthy,
					// reassure without dominating; if there's a problem, the
					// problem should become prominent"): when every signal is
					// healthy, collapse the 3 separate pills (previously always
					// shown, restating "connected" a 2nd/3rd/4th+ time on top of
					// the Signal Card and the 100% gauge) into ONE quiet line.
					// The instant any ONE signal isn't healthy, fall back to the
					// original individual pills so THAT specific problem stays
					// visually prominent and identifiable, not buried in a
					// collapsed summary.
					// Stage 7 consent-gating truthfulness fix: the collapsed
					// "all healthy" reassurance line must not claim tracking
					// is active when $tracking_gated_off means it is, in
					// fact, unconditionally not collecting right now (no
					// consent-management plugin registered) -- that state
					// falls back to the individual pills below instead, same
					// as any other real problem.
					$all_healthy = $is_connected && $tracking_enabled && ! $tracking_gated_off && $has_dashboard_data;
					if ( $all_healthy ) :
						?>
						<p class="aicc-hero__all-healthy">
							<span class="dashicons dashicons-yes-alt aicc-di-16-ok" aria-hidden="true"></span>
							<?php esc_html_e( 'Store connected, tracking active, activity flowing.', 'copilt-recommendations-for-woocommerce' ); ?>
						</p>
						<?php
					else :
						?>
						<div class="aicc-hero__pills">
							<?php $this->render_hero_pill( $is_connected ? __( 'Store Connected', 'copilt-recommendations-for-woocommerce' ) : __( 'Store Not Connected', 'copilt-recommendations-for-woocommerce' ), $is_connected ? 'green' : 'amber' ); ?>
							<?php
							// Pre-cutover release-integrity fix: a SECOND
							// undefined-variable warning in this same method,
							// same root cause as $tracking_gated_off above --
							// $tracking_status_tone was only ever defined in
							// the unrelated render_premium_settings_dashboard()
							// method's scope. $hero_tracking_label was already
							// (correctly) computed locally with this exact
							// 3-way branch; the tone just needs the same
							// treatment, using the same gray/amber/green
							// mapping already established elsewhere in this
							// file for identical states.
							if ( ! $tracking_enabled ) {
								$hero_tracking_label = __( 'Tracking Paused', 'copilt-recommendations-for-woocommerce' );
								$hero_tracking_tone  = 'gray';
							} elseif ( $tracking_gated_off ) {
								$hero_tracking_label = __( 'Tracking Enabled, Not Collecting', 'copilt-recommendations-for-woocommerce' );
								$hero_tracking_tone  = 'amber';
							} else {
								$hero_tracking_label = __( 'Tracking Active', 'copilt-recommendations-for-woocommerce' );
								$hero_tracking_tone  = 'green';
							}
							$this->render_hero_pill( $hero_tracking_label, $hero_tracking_tone );
							?>
							<?php $this->render_hero_pill( $has_dashboard_data ? __( 'Activity Flowing', 'copilt-recommendations-for-woocommerce' ) : __( 'Waiting for Orders', 'copilt-recommendations-for-woocommerce' ), $has_dashboard_data ? 'green' : 'amber' ); ?>
						</div>
						<?php if ( $is_connected && $tracking_gated_off ) : ?>
							<?php
							// Launch fix (fresh-merchant review S1): a default WooCommerce store has no cookie-consent tool, so shopper activity
							// (views, clicks, add-to-carts) is never recorded and these numbers stay empty. Say so, and say what to do. The consent
							// default itself is unchanged (a legal/owner decision): this is only the explanation.
							?>
							<p class="aicc-hero__tracking-hint aicc-hero__tracking-hint--consent" id="aicc-tracking-consent-hint">
								<?php esc_html_e( 'Why are the shopper numbers empty? Copilt records shopper activity (views, clicks, add-to-carts) only with the shopper\'s consent, and this store has no cookie-consent tool that works with the WP Consent API. Install one and set it up to start collecting. Recommendations keep working.', 'copilt-recommendations-for-woocommerce' ); ?>
							</p>
						<?php endif; ?>
						<?php
					endif;
					?>
					<?php if ( ! $is_connected && ! $this->aicc_service_inactive ) : ?>
						<p class="aicc-mt-20">
							<?php $this->render_connect_store_cta( $connect_url, __( 'Connect Store', 'copilt-recommendations-for-woocommerce' ), 'button button-primary button-hero' ); ?>
						</p>
					<?php endif; ?>
				</div>
				<?php
				// Git closure round (independent-review finding): label/hint
				// now read from self::metric_registry()['technical_readiness'],
				// the SAME entry Ask Reco's metric picker/explanation flow
				// reads -- previously two independently-typed __() calls that
				// merely happened to match, not real single-source-of-truth
				// (the exact gap the format-closures fix elsewhere in this
				// same round closed for a different pair of duplicates).
				$technical_readiness_meta = self::metric_registry()['technical_readiness'];
				/* translators: 1: readiness percentage, 2: readiness label (e.g. "Excellent") */
				$health_aria_label = sprintf( __( 'Technical Readiness %1$d percent, %2$s', 'copilt-recommendations-for-woocommerce' ), $health_score, $health_label );
				?>
				<div class="aicc-health-score" role="img" aria-label="<?php echo esc_attr( $health_aria_label ); ?>">
					<div class="aicc-health-score__label"><?php echo esc_html( $technical_readiness_meta['label'] ); ?></div>
					<div class="aicc-health-ring" style="--aicc-health-deg: <?php echo esc_attr( (int) round( $health_score * 3.6 ) ); ?>deg;" aria-hidden="true">
						<div class="aicc-health-ring__fill"></div>
						<div class="aicc-health-score__value"><?php echo esc_html( number_format_i18n( $health_score ) ); ?>%</div>
					</div>
					<div class="aicc-health-score__text" aria-hidden="true"><?php echo esc_html( $health_label ); ?></div>
					<p class="aicc-health-score__hint"><?php echo esc_html( $technical_readiness_meta['tooltip'] ); ?></p>
				</div>
			</div>
		</section>
		<?php
	}

	private function render_hero_pill( $label, $tone ) {
		echo '<span class="aicc-hero-pill aicc-hero-pill--' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Red-team-confirmed fix (UI/UX and Semantic Cold-Start Completion
	 * Round §29, item 4): `CONNECT_STORE_ACTION` correctly requires
	 * `manage_options` (Store registration is identity-sensitive, per
	 * this round's own Administrator-only classification) -- but every
	 * "Connect Store" / "Retry" button on this page was previously
	 * rendered unconditionally, with no matching capability check. A
	 * Shop Manager (`manage_woocommerce`, which is all this whole page
	 * otherwise requires) could see a fully-rendered, clickable button
	 * that silently `wp_die()`s with a 403 the moment they click it.
	 * Fixed by rendering the real button ONLY for an Administrator;
	 * anyone else sees a neutral, honest message instead -- never a
	 * button that predictably fails for their role.
	 */
	private function render_connect_store_cta( $url, $label, $css_class = 'button button-primary' ) {
		if ( current_user_can( 'manage_options' ) ) {
			echo '<a href="' . esc_url( $url ) . '" class="' . esc_attr( $css_class ) . '">' . esc_html( $label ) . '</a>';
			return;
		}
		echo '<p class="aicc-op-helper">' . esc_html__( 'Connecting this store requires an Administrator. Please ask an Administrator to complete this step.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
	}

	// Stage 3: parameter renamed from $widget_ready to
	// $widget_verified_for_score -- this function's own name/purpose
	// ("health SCORE") means every input here should be a real,
	// verified-happened signal, never a mere local-settings precondition;
	// the caller-side variable name is the load-bearing fix (see
	// get_dashboard_context()'s own comment), this rename just keeps the
	// two names in agreement so a future reader can't be misled by this
	// function's own parameter name alone.
	// Git closure round (independent-review finding, metric-inventory
	// completeness): converted private -> public static so
	// resolve_technical_readiness_display() below (metric_registry()'s new
	// 'technical_readiness' entry) can call this SAME frozen weighted
	// formula instead of re-deriving it.
	//
	// CP2A-10 (owner UX decision, item 8): $has_dashboard_data -- whether
	// a real shopper/order event has happened -- REMOVED from this
	// formula entirely. This is "Technical Readiness": whether the
	// TECHNICAL setup is complete, never a business/traffic outcome. The
	// previous formula permanently withheld 15 of 100 points from any
	// store with zero shopper activity, which is exactly the contradiction
	// this round's owner walkthrough found: "Store Connected / AICC is
	// actively monitoring" next to "Technical Readiness 65% — Needs
	// Setup," with no way for a fully-configured, zero-traffic store to
	// ever reach 100%. The remaining 4 real, verified-happened signals
	// (connect/tracking/sync/widget-verified) are rebalanced to 25 points
	// each so a store that has genuinely finished every technical setup
	// step reaches 100% -- "Ready" -- regardless of shopper traffic.
	// Traffic/business outcomes belong in the Dashboard's own analytics
	// sections, which already exist separately and are never gated on
	// this score.
	public static function calculate_store_health_score( $is_connected, $tracking_enabled, $products_ready, $widget_verified_for_score ) {
		$score = 0;
		$score += $is_connected ? 25 : 0;
		$score += $tracking_enabled ? 25 : 0;
		$score += $products_ready ? 25 : 0;
		$score += $widget_verified_for_score ? 25 : 0;
		return min( 100, $score );
	}

	// CP2A-10 (item 8): thresholds/labels rewritten to match the new,
	// traffic-independent 4x25 formula above -- 100 is now genuinely
	// reachable by any fully-set-up store, so the top label reads "Ready"
	// (matching the Getting Started checklist's own "AICC is ready"
	// language) rather than the old "Excellent," which implied a
	// qualitative/business judgment this score was never meant to make.
	public static function get_store_health_label( $score ) {
		// The 4x25 formula above only ever produces 0/25/50/75/100 -- this
		// ladder is written against exactly those 5 real values, not a
		// continuous 0-100 scale with dead, unreachable bands in between.
		if ( 100 === $score ) {
			return __( 'Ready', 'copilt-recommendations-for-woocommerce' );
		}
		if ( $score >= 75 ) {
			return __( 'Almost Ready', 'copilt-recommendations-for-woocommerce' );
		}
		if ( $score >= 25 ) {
			return __( 'Needs Setup', 'copilt-recommendations-for-woocommerce' );
		}
		return __( 'Not Ready', 'copilt-recommendations-for-woocommerce' );
	}

	/**
	 * CP2A-5: license activation UX and merchant-facing connection state.
	 * Reuses the exact same card/badge/panel/advanced-details markup and
	 * CSS classes as the Store Status card above -- inherits its existing
	 * [dir="rtl"] rules and HE translations for free rather than
	 * introducing a parallel visual language.
	 */
	private function render_license_card() {
		$state          = AICC_License_Client::resolve_state();
		$message        = AICC_License_Client::get_state_message();
		$masked_key     = AICC_License_Client::get_masked_key();
		$plan           = AICC_License_Client::get_plan();
		$activation_ref = AICC_License_Client::get_activation_ref();
		$expires_at_raw = AICC_License_Client::get_expires_at();
		$my_account_url = AICC_License_Client::get_my_account_url();
		$has_binding    = AICC_License_Client::has_active_binding();
		// CP2A-5 (independent-review finding): mirrors activate()'s own
		// PROTECTED_STATES guard exactly -- these are the only states
		// where re-activating with a (possibly different) key is BLOCKED
		// server-side, so this is also the only condition where the form
		// must stay hidden. Every other state (including revoked/
		// activation_removed/invalid_license/origin_mismatch/
		// activation_limit_reached/backend_pending) shows the form again,
		// so following this card's own recovery instructions never leads
		// to a permanently inert card with no controls at all.
		$is_protected   = in_array( $state, AICC_License_Client::PROTECTED_STATES, true );
		$needs_my_account = in_array( $state, array(
			AICC_License_Client::STATE_EXPIRED,
			AICC_License_Client::STATE_SUSPENDED,
			AICC_License_Client::STATE_REVOKED,
			AICC_License_Client::STATE_ACTIVATION_REMOVED,
		), true );

		$badge_map = array(
			AICC_License_Client::STATE_LICENSE_REQUIRED         => array( __( 'License Required', 'copilt-recommendations-for-woocommerce' ), 'gray' ),
			AICC_License_Client::STATE_ACTIVE                   => array( __( 'Active', 'copilt-recommendations-for-woocommerce' ), 'green' ),
			AICC_License_Client::STATE_INVALID_LICENSE          => array( __( 'Invalid Key', 'copilt-recommendations-for-woocommerce' ), 'red' ),
			AICC_License_Client::STATE_EXPIRED                  => array( __( 'Expired', 'copilt-recommendations-for-woocommerce' ), 'amber' ),
			AICC_License_Client::STATE_SUSPENDED                => array( __( 'Suspended', 'copilt-recommendations-for-woocommerce' ), 'red' ),
			AICC_License_Client::STATE_REVOKED                  => array( __( 'Revoked', 'copilt-recommendations-for-woocommerce' ), 'red' ),
			AICC_License_Client::STATE_ACTIVATION_LIMIT_REACHED => array( __( 'Limit Reached', 'copilt-recommendations-for-woocommerce' ), 'amber' ),
			AICC_License_Client::STATE_ACTIVATION_REMOVED       => array( __( 'Activation Removed', 'copilt-recommendations-for-woocommerce' ), 'amber' ),
			AICC_License_Client::STATE_ORIGIN_MISMATCH          => array( __( 'Site Mismatch', 'copilt-recommendations-for-woocommerce' ), 'red' ),
			AICC_License_Client::STATE_BACKEND_PENDING          => array( __( 'Connecting…', 'copilt-recommendations-for-woocommerce' ), 'amber' ),
			AICC_License_Client::STATE_UNKNOWN                  => array( __( 'Unknown', 'copilt-recommendations-for-woocommerce' ), 'gray' ),
		);
		list( $badge_label, $badge_tone ) = $badge_map[ $state ] ?? array( __( 'Unknown', 'copilt-recommendations-for-woocommerce' ), 'gray' );

		$activate_url = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		$retry_url    = wp_nonce_url(
			admin_url( 'admin.php?page=' . self::MENU_SLUG . '&aicc_action=' . self::LICENSE_RETRY_ACTION ),
			self::LICENSE_RETRY_NONCE_ACTION,
			'aicc_nonce'
		);
		?>
		<section class="aicc-settings-card" aria-label="<?php esc_attr_e( 'Copilt License', 'copilt-recommendations-for-woocommerce' ); ?>">
			<div class="aicc-settings-card__head">
				<div>
					<h2 class="aicc-settings-title"><?php esc_html_e( 'Copilt License', 'copilt-recommendations-for-woocommerce' ); ?></h2>
					<p class="aicc-settings-subtitle"><?php echo esc_html( $message ?: __( 'Activate your Copilt license to enable recommendations, tracking, and catalog sync.', 'copilt-recommendations-for-woocommerce' ) ); ?></p>
				</div>
				<?php $this->render_status_badge( $badge_label, $badge_tone ); ?>
			</div>

			<?php if ( $has_binding ) : ?>
				<div class="aicc-status-list">
					<?php $this->render_status_item( __( 'License Key', 'copilt-recommendations-for-woocommerce' ), $masked_key ?: __( 'Not shown', 'copilt-recommendations-for-woocommerce' ) ); ?>
					<?php if ( $plan ) : ?>
						<?php $this->render_status_item( __( 'Plan', 'copilt-recommendations-for-woocommerce' ), $plan ); ?>
					<?php endif; ?>
					<?php if ( $expires_at_raw && ( $expires_at_ts = AICC_License_Client::expires_at_timestamp( $expires_at_raw ) ) ) : ?>
						<?php $this->render_status_item( __( 'Expires', 'copilt-recommendations-for-woocommerce' ), date_i18n( get_option( 'date_format' ), $expires_at_ts ) ); ?>
					<?php endif; ?>
					<?php
					// Deliberately labeled distinctly from the Store Status
					// card's own "Website" row just above (independent-review
					// finding: that row shows home_url() with path and
					// original host casing preserved; this one is the exact
					// scheme+host the license is bound to -- same site in
					// practice, but showing the same label with two possibly-
					// different-looking values invited "which one is mine?").
					?>
					<?php
					// Launch fix (fresh-merchant review S5): this row shows THIS site's current address, never the address the license was
					// bound to (the plugin does not keep that). While the Backend reports a site mismatch the two differ, so the row must not
					// be labeled "Licensed Origin".
					$origin_label = ( 'site_mismatch' === get_option( AICC_API_Client::REG_STATUS_OPTION, '' ) )
						? __( 'This site\'s current address', 'copilt-recommendations-for-woocommerce' )
						: __( 'Licensed Origin', 'copilt-recommendations-for-woocommerce' );
					$this->render_status_item( $origin_label, untrailingslashit( AICC_API_Client::get_site_origin() ) );
					?>
				</div>
			<?php endif; ?>

			<?php if ( AICC_License_Client::STATE_BACKEND_PENDING === $state ) : ?>
				<div class="aicc-connect-panel">
					<a href="<?php echo esc_url( $retry_url ); ?>" class="button button-primary"><?php esc_html_e( 'Retry Connection', 'copilt-recommendations-for-woocommerce' ); ?></a>
					<p class="aicc-op-helper">
						<?php esc_html_e( 'Still not connecting? Re-activating with the SAME license key is safe and will not use up an extra activation.', 'copilt-recommendations-for-woocommerce' ); ?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( $needs_my_account ) : ?>
				<div class="aicc-connect-panel">
					<?php if ( $my_account_url ) : ?>
						<a href="<?php echo esc_url( $my_account_url ); ?>" class="button button-primary" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Manage License', 'copilt-recommendations-for-woocommerce' ); ?></a>
					<?php else : ?>
						<p class="aicc-op-helper"><?php esc_html_e( 'Contact support to manage this license.', 'copilt-recommendations-for-woocommerce' ); ?></p>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php
			// CP2A-13 (independent-review finding): STATE_BACKEND_PENDING
			// already gets its own correct, complete recovery action right
			// above ("Retry Connection" -- documented safe, re-activating
			// never burns an extra seat) -- showing the FULL "Get started
			// with AICC" / "Already have AICC?" panel underneath it too
			// read as if nothing had happened yet, right next to a license
			// already shown as bound above. Never touches render_connect_
			// aicc_panel() itself or its state logic (the one thing this
			// whole area has a real history of regressing on) -- this only
			// skips rendering it a SECOND, redundant time for the one state
			// that already has its own dedicated recovery UI.
			?>
			<?php if ( ! $is_protected && AICC_License_Client::STATE_BACKEND_PENDING !== $state ) : ?>
				<div class="aicc-connect-panel">
					<?php $this->render_connect_aicc_panel(); ?>
				</div>
			<?php endif; ?>

			<?php if ( $has_binding || $my_account_url || ! $is_protected ) : ?>
				<details class="aicc-advanced-details">
					<summary><?php esc_html_e( 'Advanced Details', 'copilt-recommendations-for-woocommerce' ); ?></summary>
					<div class="aicc-advanced-grid">
						<?php if ( $activation_ref ) : ?>
							<?php $this->render_readonly_advanced_detail( __( 'Activation Reference', 'copilt-recommendations-for-woocommerce' ), $activation_ref ); ?>
						<?php endif; ?>
						<?php if ( $my_account_url ) : ?>
							<div>
								<div class="aicc-status-item__label"><?php esc_html_e( 'Copilt Account', 'copilt-recommendations-for-woocommerce' ); ?></div>
								<a href="<?php echo esc_url( $my_account_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open My Account', 'copilt-recommendations-for-woocommerce' ); ?></a>
							</div>
						<?php endif; ?>
					</div>
					<?php if ( ! $is_protected ) : ?>
						<details class="aicc-advanced-details aicc-advanced-details--nested">
							<summary><?php esc_html_e( 'Manual activation', 'copilt-recommendations-for-woocommerce' ); ?></summary>
							<p class="aicc-op-helper"><?php esc_html_e( 'Most stores do not need this. Use Connect Copilt above instead. Only use a license key directly if support has asked you to, or Connect Copilt is not available.', 'copilt-recommendations-for-woocommerce' ); ?></p>
							<?php $this->render_license_activation_form( $activate_url ); ?>
						</details>
					<?php endif; ?>
				</details>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * The lifecycle state this page must show instead of the dashboard, or '' for the ordinary page.
	 * Only a store that HOLDS a binding qualifies (nothing was ever entitled on an unbound one), and
	 * only states with no recovery UI of their own elsewhere: origin_mismatch and
	 * activation_limit_reached keep the License card's dedicated recovery actions.
	 */
	private function lifecycle_state() {
		if ( ! AICC_License_Client::has_active_binding() ) {
			return '';
		}
		$state = AICC_License_Client::resolve_state();
		return in_array( $state, array(
			AICC_License_Client::STATE_ACTIVATION_REMOVED,
			AICC_License_Client::STATE_REVOKED,
			AICC_License_Client::STATE_SUSPENDED,
			AICC_License_Client::STATE_EXPIRED,
			AICC_License_Client::STATE_BACKEND_PENDING,
			AICC_License_Client::STATE_UNKNOWN,
			AICC_License_Client::STATE_INVALID_LICENSE,
		), true ) ? $state : '';
	}

	/**
	 * The lifecycle page model for a bound store without an effective entitlement: what to say and
	 * which actions to offer. State-specific copy -- disconnected, revoked, expired and suspended are
	 * never collapsed into one generic message -- and, for a disconnected store, an action derived from
	 * what the owner's plan can actually do (see AICC_License_Client::get_store_options()).
	 *
	 * @return array { badge, title, lead, context, primary, secondary } where an action is
	 *               array( 'kind' => 'link'|'panel', 'label', 'url'?, 'helper'? ).
	 */
	private function lifecycle_model( $state ) {
		$plans_url = AICC_License_Client::plans_and_stores_url();
		$link      = function ( $label, $url, $same_tab = false ) {
			return '' === (string) $url ? null : array( 'kind' => 'link', 'label' => $label, 'url' => (string) $url, 'same_tab' => (bool) $same_tab );
		};
		$retry_url = wp_nonce_url(
			admin_url( 'admin.php?page=' . self::MENU_SLUG . '&aicc_action=' . self::LICENSE_RETRY_ACTION ),
			self::LICENSE_RETRY_NONCE_ACTION,
			'aicc_nonce'
		);
		// $fresh: show the plain start button even if an older attempt is pending (that attempt cannot
		// complete in this state -- e.g. a full plan). A real unresolved PURCHASE is never hidden.
		$panel     = function ( $label, $helper = '', $fresh = false ) {
			return array( 'kind' => 'panel', 'label' => $label, 'helper' => $helper, 'fresh' => (bool) $fresh );
		};
		$model = array(
			'badge'     => __( 'Copilt is paused', 'copilt-recommendations-for-woocommerce' ),
			'title'     => '',
			'lead'      => '',
			'context'   => '',
			'primary'   => null,
			'secondary' => null,
		);

		switch ( $state ) {
			case AICC_License_Client::STATE_ACTIVATION_REMOVED:
				$model['badge'] = __( 'Disconnected', 'copilt-recommendations-for-woocommerce' );
				$model['title'] = __( 'This store is disconnected from Copilt', 'copilt-recommendations-for-woocommerce' );
				$model['lead']  = __( 'This store was disconnected from your Copilt plan, so Copilt is paused here.', 'copilt-recommendations-for-woocommerce' );
				$opts           = AICC_License_Client::get_store_options();
				$manage_url     = ( $opts && '' !== $opts['manage_url'] ) ? $opts['manage_url'] : $plans_url;
				$manage         = $link( __( 'Manage stores', 'copilt-recommendations-for-woocommerce' ), $manage_url );

				if ( ! $opts ) {
					// The Control Plane could not be asked: never promise a reconnect we cannot verify.
					$model['context']   = __( 'We could not check your plan right now.', 'copilt-recommendations-for-woocommerce' );
					$model['primary']   = $panel( __( 'Reconnect or choose a plan', 'copilt-recommendations-for-woocommerce' ) );
					$model['secondary'] = $manage;
				} elseif ( 'reconnect' === $opts['option'] ) {
					if ( $opts['plan'] && $opts['limit'] && $opts['used'] < $opts['limit'] ) {
						/* translators: 1: plan name e.g. "Studio", 2: slots in use, 3: slots the plan allows */
						$model['context'] = sprintf( __( 'Your %1$s plan has a free store slot (%2$d of %3$d in use).', 'copilt-recommendations-for-woocommerce' ), $opts['plan'], $opts['used'], $opts['limit'] );
					}
					$model['primary'] = $panel( __( 'Reconnect this store', 'copilt-recommendations-for-woocommerce' ), __( 'Uses your existing plan - no checkout and no license key.', 'copilt-recommendations-for-woocommerce' ) );
				} elseif ( 'full' === $opts['option'] ) {
					$model['context']   = 1 === (int) $opts['limit']
						/* translators: %s: plan name e.g. "Solo" */
						? sprintf( __( 'Your %s plan is using its only store slot.', 'copilt-recommendations-for-woocommerce' ), $opts['plan'] )
						/* translators: 1: plan name e.g. "Studio", 2: number of store slots the plan allows */
						: sprintf( __( 'Your %1$s plan is using all %2$d store slots.', 'copilt-recommendations-for-woocommerce' ), $opts['plan'], $opts['limit'] );
					$model['primary']   = $manage;
					$model['secondary'] = '' !== $opts['upgrade_plan']
						/* translators: %s: name of the larger plan e.g. "Agency" (a separate purchase; there is no in-place upgrade) */
						? $panel( sprintf( __( 'Buy a separate larger plan (%s)', 'copilt-recommendations-for-woocommerce' ), $opts['upgrade_plan'] ), __( 'A larger plan is a separate purchase with its own stores and term. Your current plan does not change.', 'copilt-recommendations-for-woocommerce' ), true )
						: null;
				} elseif ( 'renew' === $opts['option'] ) {
					/* translators: %s: plan name e.g. "Studio" */
					$model['context']   = sprintf( __( 'Your %s plan has expired.', 'copilt-recommendations-for-woocommerce' ), $opts['plan'] );
					$model['primary']   = $link( __( 'Renew plan', 'copilt-recommendations-for-woocommerce' ), $opts['renew_url'] ?: $plans_url );
					$model['secondary'] = $manage;
				} elseif ( 'none' === $opts['option'] ) {
					// The account already shows this store as connected (reconnected in another tab, or the
					// confirmation was lost): never tell the owner they have no plan -- just refresh.
					$model['context'] = __( 'Copilt shows this store as connected again. Check again to refresh.', 'copilt-recommendations-for-woocommerce' );
					$model['primary'] = '' !== AICC_License_Client::get_pending_connect_token()
						? $panel( __( 'Reconnect this store', 'copilt-recommendations-for-woocommerce' ) )   // an attempt is in flight: only its polling finishes this store's side
						: $link( __( 'Check again', 'copilt-recommendations-for-woocommerce' ), $retry_url, true );
				} else {
					if ( 'revoked' === $opts['inactive_status'] ) {
						/* translators: %s: plan name e.g. "Studio" */
						$model['context'] = sprintf( __( 'Your %s plan was revoked.', 'copilt-recommendations-for-woocommerce' ), $opts['plan'] );
					} elseif ( 'suspended' === $opts['inactive_status'] ) {
						/* translators: %s: plan name e.g. "Studio" */
						$model['context'] = sprintf( __( 'Your %s plan is suspended.', 'copilt-recommendations-for-woocommerce' ), $opts['plan'] );
					} else {
						$model['context'] = __( 'You do not have an active Copilt plan with room for this store.', 'copilt-recommendations-for-woocommerce' );
					}
					$model['primary'] = $panel( __( 'Choose a plan', 'copilt-recommendations-for-woocommerce' ) );
				}
				break;

			case AICC_License_Client::STATE_REVOKED:
				$model['title']     = __( 'Your Copilt plan was revoked', 'copilt-recommendations-for-woocommerce' );
				$model['lead']      = __( 'Copilt is paused on this store. Open Plans & Stores for details, or choose a plan to start again.', 'copilt-recommendations-for-woocommerce' );
				$model['primary']   = $link( __( 'View Plans & Stores', 'copilt-recommendations-for-woocommerce' ), $plans_url );
				$model['secondary'] = $panel( __( 'Choose a plan', 'copilt-recommendations-for-woocommerce' ) );
				break;

			case AICC_License_Client::STATE_EXPIRED:
				$model['title']   = __( 'Your Copilt plan has expired', 'copilt-recommendations-for-woocommerce' );
				$model['lead']    = __( 'Copilt is paused on this store until the plan is renewed. Renewal is manual: nothing is charged automatically and your plan never extends by itself.', 'copilt-recommendations-for-woocommerce' );
				$model['primary'] = $link( __( 'Renew plan', 'copilt-recommendations-for-woocommerce' ), $plans_url );
				break;

			case AICC_License_Client::STATE_SUSPENDED:
				// The Backend's `suspended` has two causes: the PLAN is suspended, or the plan is active but includes fewer stores than are
				// connected (P37 policy: a downgrade never deletes a store; the excess ones are suspended and restored without reconnecting).
				// The Control Plane tells them apart; when it cannot be asked, say only what is true in both cases.
				$cause      = AICC_License_Client::suspension_cause();
				$opts       = AICC_License_Client::get_store_options();
				$manage_url = ( $opts && '' !== $opts['manage_url'] ) ? $opts['manage_url'] : $plans_url;
				if ( 'stores' === $cause ) {
					$model['title']   = __( 'This store is paused: your plan includes fewer stores than are connected', 'copilt-recommendations-for-woocommerce' );
					$model['lead']    = __( 'Your Copilt plan is active, but it includes fewer stores than are connected, so Copilt is paused on this store. Nothing on this store is deleted.', 'copilt-recommendations-for-woocommerce' );
					if ( $opts && '' !== $opts['plan'] && $opts['limit'] > 0 ) {
						/* translators: 1: plan name e.g. "Solo", 2: number of stores the plan includes */
						$model['context'] = sprintf( _n( 'Your %1$s plan includes %2$d store.', 'Your %1$s plan includes %2$d stores.', $opts['limit'], 'copilt-recommendations-for-woocommerce' ), $opts['plan'], $opts['limit'] ) . ' ';
					}
					$model['context'] .= __( 'Choose which stores to keep, or upgrade your plan. This store then resumes by itself, without reconnecting.', 'copilt-recommendations-for-woocommerce' );
					$model['primary']  = $link( __( 'Choose my stores', 'copilt-recommendations-for-woocommerce' ), $manage_url );
				} elseif ( 'plan' === $cause ) {
					$model['title']   = __( 'Your Copilt plan is suspended', 'copilt-recommendations-for-woocommerce' );
					$model['lead']    = __( 'Copilt is paused on this store while the plan is suspended. Nothing on this store is deleted. Open Plans & Stores or contact support.', 'copilt-recommendations-for-woocommerce' );
					$model['primary'] = $link( __( 'View Plans & Stores', 'copilt-recommendations-for-woocommerce' ), $plans_url );
				} else {
					$model['title']   = __( 'Copilt is paused on this store', 'copilt-recommendations-for-woocommerce' );
					$model['lead']    = __( 'Copilt pauses a store when its plan is suspended, and also when the plan includes fewer stores than are connected. Nothing on this store is deleted.', 'copilt-recommendations-for-woocommerce' );
					$model['context'] = __( 'Open Plans & Stores to see which one applies. If it is the store limit, choose which stores to keep or upgrade your plan: this store then resumes by itself, without reconnecting.', 'copilt-recommendations-for-woocommerce' );
					$model['primary'] = $link( __( 'View Plans & Stores', 'copilt-recommendations-for-woocommerce' ), $plans_url );
				}
				break;

			case AICC_License_Client::STATE_BACKEND_PENDING:
				$age = AICC_License_Client::ensure_pending_since();
				if ( null !== $age && $age > AICC_License_Client::PLAN_CONFIRM_SECONDS && AICC_License_Client::is_registered_but_unconfirmed() ) {
					// P41 E2E F2: registered, but the plan was never confirmed (the service may have been unreachable while connecting): say so, and offer a fresh approval.
					$fresh_url          = wp_nonce_url( admin_url( 'admin.php?page=' . self::MENU_SLUG . '&aicc_action=' . self::LICENSE_RETRY_ACTION . '&aicc_fresh=1' ), self::LICENSE_RETRY_NONCE_ACTION, 'aicc_nonce' );
					$model['badge']     = __( 'Needs attention', 'copilt-recommendations-for-woocommerce' );
					$model['title']     = __( 'Copilt could not confirm your plan for this store yet', 'copilt-recommendations-for-woocommerce' );
					$model['lead']      = __( 'This store is registered with Copilt, but Copilt has not confirmed your plan for it. This can happen when the Copilt service was unreachable while you were connecting.', 'copilt-recommendations-for-woocommerce' );
					$model['context']   = __( 'Press Check again once. If it is still not confirmed, press Connect again: it opens Copilt in a new tab, you approve once more, and this store is confirmed.', 'copilt-recommendations-for-woocommerce' );
					$model['primary']   = $link( __( 'Connect again', 'copilt-recommendations-for-woocommerce' ), $fresh_url, true );
					$model['secondary'] = $link( __( 'Check again', 'copilt-recommendations-for-woocommerce' ), $retry_url, true );
					break;
				}
				$model['badge']   = __( 'Almost ready', 'copilt-recommendations-for-woocommerce' );
				$model['title']   = __( 'Finishing your Copilt connection', 'copilt-recommendations-for-woocommerce' );
				$model['lead']    = __( 'We are waiting for Copilt to confirm your plan. Copilt switches on as soon as it does.', 'copilt-recommendations-for-woocommerce' );
				$model['context'] = __( 'If it is not confirmed within 2 minutes, a Connect again button appears here.', 'copilt-recommendations-for-woocommerce' );
				$model['primary'] = $link( __( 'Check again', 'copilt-recommendations-for-woocommerce' ), $retry_url, true );
				break;

			default: // unknown / invalid_license on a store that holds a binding
				$model['title']     = __( 'Copilt is paused on this store', 'copilt-recommendations-for-woocommerce' );
				$model['lead']      = __( 'We could not confirm your Copilt plan. Check again, or open Plans & Stores.', 'copilt-recommendations-for-woocommerce' );
				$model['primary']   = $link( __( 'Check again', 'copilt-recommendations-for-woocommerce' ), $retry_url, true );
				$model['secondary'] = $link( __( 'View Plans & Stores', 'copilt-recommendations-for-woocommerce' ), $plans_url );
		}
		return $model;
	}

	/**
	 * The focused page itself. Order matters (above the fold at every width, mobile included):
	 * state badge + headline, the plan context, the primary/secondary actions, and only then the short
	 * "what this means" list. Technical identifiers live in a collapsed Advanced Details at the very
	 * bottom. Nothing here is a green/active indicator and nothing queries the Backend.
	 */
	private function render_lifecycle_page( $state ) {
		$m = $this->lifecycle_model( $state );
		?>
		<section class="aicc-lifecycle" data-aicc-lifecycle-state="<?php echo esc_attr( $state ); ?>" aria-labelledby="aicc-lifecycle-title">
			<span class="aicc-lifecycle__badge"><?php echo esc_html( $m['badge'] ); ?></span>
			<h2 id="aicc-lifecycle-title" class="aicc-lifecycle__title"><?php echo esc_html( $m['title'] ); ?></h2>
			<p class="aicc-lifecycle__lead"><?php echo esc_html( $m['lead'] ); ?></p>
			<?php if ( '' !== $m['context'] ) : ?>
				<p class="aicc-lifecycle__context"><?php echo esc_html( $m['context'] ); ?></p>
			<?php endif; ?>

			<div class="aicc-lifecycle__actions">
				<?php
				foreach ( array( 'primary' => 'button-primary', 'secondary' => 'button-secondary' ) as $slot => $btn_class ) {
					$action = $m[ $slot ];
					if ( ! is_array( $action ) ) {
						continue;
					}
					echo '<div class="aicc-lifecycle__action aicc-lifecycle__action--' . esc_attr( $slot ) . '">';
					if ( 'link' === $action['kind'] ) {
						printf(
							'<a href="%1$s" class="button %2$s aicc-lifecycle__btn"%4$s>%3$s</a>',
							esc_url( $action['url'] ),
							esc_attr( $btn_class ),
							esc_html( $action['label'] ),
							empty( $action['same_tab'] ) ? ' target="_blank" rel="noopener noreferrer"' : ''
						);
					} else {
						$this->render_connect_aicc_panel( array(
							'start_label'    => $action['label'],
							'start_class'    => $btn_class,
							'helper'         => $action['helper'],
							'hide_existing'  => true,
							'ignore_pending' => ! empty( $action['fresh'] ) && ! AICC_License_Client::has_active_purchase(),
						) );
					}
					echo '</div>';
				}
				?>
			</div>

			<ul class="aicc-lifecycle__facts">
				<li><?php esc_html_e( 'Copilt is not active on this store.', 'copilt-recommendations-for-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'No store data is being sent to Copilt.', 'copilt-recommendations-for-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'Recommendations are not shown to your shoppers.', 'copilt-recommendations-for-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'WooCommerce itself is unaffected. Your storefront, cart and checkout work as usual.', 'copilt-recommendations-for-woocommerce' ); ?></li>
			</ul>

			<details class="aicc-advanced-details aicc-lifecycle__advanced">
				<summary><?php esc_html_e( 'Advanced Details', 'copilt-recommendations-for-woocommerce' ); ?></summary>
				<div class="aicc-advanced-grid">
					<?php $this->render_readonly_advanced_detail( __( 'Connection state', 'copilt-recommendations-for-woocommerce' ), $state ); ?>
					<?php if ( AICC_License_Client::get_activation_ref() ) : ?>
						<?php $this->render_readonly_advanced_detail( __( 'Activation Reference', 'copilt-recommendations-for-woocommerce' ), AICC_License_Client::get_activation_ref() ); ?>
					<?php endif; ?>
					<?php $this->render_readonly_advanced_detail( __( 'Licensed Origin', 'copilt-recommendations-for-woocommerce' ), untrailingslashit( AICC_API_Client::get_site_origin() ) ); ?>
				</div>
				<?php if ( ! in_array( $state, AICC_License_Client::PROTECTED_STATES, true ) ) : ?>
					<details class="aicc-advanced-details aicc-advanced-details--nested">
						<summary><?php esc_html_e( 'Manual activation', 'copilt-recommendations-for-woocommerce' ); ?></summary>
						<p class="aicc-op-helper"><?php esc_html_e( 'Only if support gave you a license key.', 'copilt-recommendations-for-woocommerce' ); ?></p>
						<?php $this->render_license_activation_form( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ); ?>
					</details>
				<?php endif; ?>
			</details>
		</section>
		<?php
	}

	/**
	 * CP2A-9: the above-the-fold, primary onboarding state. render_page()
	 * calls this and returns immediately when the site has never
	 * commercially connected (AICC_License_Client::STATE_LICENSE_REQUIRED
	 * -- deliberately NOT gated on AICC_API_Client::is_registered(), which
	 * is true even in shadow mode with no commercial license at all; see
	 * that method's own docblock) -- nothing below it in the normal page
	 * (Value Report, Widget Appearance, recommendation settings, dashboard
	 * metrics, Save Changes) is downstream-relevant before a merchant has
	 * connected at all, and showing them first was the owner-acceptance
	 * finding this exists to fix: a small Connect AICC button, discovered
	 * only after scrolling past unrelated content.
	 *
	 * Reuses render_connect_aicc_panel() verbatim for the actual button and
	 * its polling script -- that is the one real, working Connect AICC
	 * mechanism (token, poll, auto-transition to Connected); this method
	 * only changes how prominently it's framed, never reimplements it.
	 *
	 * CP2A-11: a merchant who has never purchased AICC previously saw only
	 * a generic "Welcome to AICC" -- no explanation of what the product
	 * does, that setup is automatic, or what it costs, before being asked
	 * to click through to a third-party site. Adds a concise value
	 * proposition and a compact plan/price summary (never hardcoded --
	 * see AICC_License_Client::get_plan_summary(), fetched live from the
	 * Control Plane's own canonical WooCommerce catalog) -- deliberately
	 * NOT a full pricing/marketing page: the detailed plan chooser still
	 * lives inside the guided Connect flow (render_plan_chooser() on the
	 * Control Plane), this is only enough to set honest expectations
	 * before the customer leaves this site.
	 */
	private function render_onboarding_hero() {
		?>
		<div class="aicc-onboarding-hero" role="region" aria-label="<?php esc_attr_e( 'Connect Copilt', 'copilt-recommendations-for-woocommerce' ); ?>">
			<div class="aicc-onboarding-hero__intro">
				<h1 class="aicc-onboarding-hero__title"><?php esc_html_e( 'Turn your WooCommerce data into smarter recommendations', 'copilt-recommendations-for-woocommerce' ); ?></h1>
				<p class="aicc-onboarding-hero__body">
					<?php esc_html_e( 'Copilt learns from your catalog, new orders and shopper activity to improve product discovery and surface actionable merchant insights. Importing past orders is optional.', 'copilt-recommendations-for-woocommerce' ); ?>
				</p>
				<ul class="aicc-onboarding-hero__checks">
					<li><?php esc_html_e( 'Automatic product recommendations', 'copilt-recommendations-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'Merchant insights with Ask Reco', 'copilt-recommendations-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'No catalog migration or manual product setup', 'copilt-recommendations-for-woocommerce' ); ?></li>
				</ul>
			</div>

			<div class="aicc-onboarding-hero__cta">
				<?php $this->render_connect_aicc_panel(); ?>
				<p class="aicc-onboarding-hero__hint aicc-onboarding-hero__hint--tight"><?php esc_html_e( 'Takes about 2 minutes.', 'copilt-recommendations-for-woocommerce' ); ?></p>
			</div>

			<?php
			?>

			<?php
			?>
		</div>
		<?php
	}

	/**
	 * Minimal, display-only formatting -- the canonical amount and currency
	 * code always come from the Control Plane (AICC_License_Client::
	 * get_plan_summary()); this only decides how to print them. Unknown
	 * currency codes fall back to "<amount> <CODE>" rather than guessing a
	 * symbol.
	 */
	private static function format_plan_price( $amount, $currency_code ) {
		$symbols = array(
			'USD' => '$',
			'EUR' => '€',
			'GBP' => '£',
			'ILS' => '₪',
		);
		$formatted = ( floor( $amount ) === $amount )
			? number_format_i18n( $amount, 0 )
			: number_format_i18n( $amount, 2 );
		if ( isset( $symbols[ $currency_code ] ) ) {
			return $symbols[ $currency_code ] . $formatted;
		}
		return $formatted . ' ' . $currency_code;
	}

	/**
	 * CP2A-8: the primary, no-manual-key activation path. Opens the
	 * Control Plane's own authenticated "Connect AICC" page in a new tab
	 * (AICC_License_Client::initiate_connect() -- generates the token
	 * locally, this admin page never sees or needs the customer's AICC
	 * login) and polls admin-ajax (AICC_Connect_Ajax::ajax_poll(), which
	 * itself proxies Control Plane's public /connect/poll route -- see
	 * that method's own docblock for why this goes through PHP rather
	 * than a direct cross-origin browser fetch) until the customer
	 * approves a license there. On success, reloads so the rest of this
	 * card renders the now-connected state (plan/domain/status) exactly
	 * like a manual activation already does.
	 */
	/**
	 * CP2A-11: an interrupted Connect attempt (the customer closes the
	 * Control Plane tab at any point -- login, account creation, plan
	 * selection, checkout) must always be recoverable from this page,
	 * never a permanently disabled "Waiting for approval…" with no
	 * action available (the owner-acceptance finding this exists to fix).
	 * Two states, server-rendered so the correct one is already visible
	 * before any JS runs: "fresh" (no attempt in flight) and "pending"
	 * (one is) -- see render_connect_aicc_script() for the transitions
	 * between them.
	 */
	/**
	 * CP2A-12 (owner-observed defect, Observation 3): a real, order-
	 * confirmed purchase must render as a visibly DIFFERENT state from
	 * "an attempt is pending, nothing has happened yet" -- the CP2A-11
	 * pending screen never told the owner they had a live $99 order
	 * awaiting payment, which is exactly what let them believe nothing had
	 * happened and trigger a fresh attempt that silently orphaned it. Four
	 * states now, server-rendered so the correct one is visible before any
	 * JS runs: "fresh" (nothing in flight), "pending" (an attempt exists,
	 * no order behind it yet -- interrupted before checkout), "payment
	 * pending" (a real order exists, awaiting completion -- durably
	 * tracked, see AICC_License_Client::ACTIVE_PURCHASE_TOKEN_OPTION), and
	 * "payment failed" (the order reached a terminal negative status).
	 */
	/**
	 * $args (all optional; the defaults are the original onboarding panel, byte for byte):
	 *   start_label    text of the primary start button            (default "Get started with AICC")
	 *   start_class    'button-primary' (default) or 'button-secondary'
	 *   helper         helper line under the button
	 *   hide_existing  true to drop the "Already have AICC?" link (the lifecycle page already knows the account)
	 *   ignore_pending true to render the fresh state and not resume polling an older, stale attempt
	 * The IDs, states and polling script are untouched: this is the one real connect mechanism.
	 */
	/** The three Reco mascot pictures, in the order the script uses them. */
	const RECO_MASCOT_FILES = array(
		'neutral'   => 'reco-neutral.webp',
		'concerned' => 'reco-concerned.webp',
		'celebrate' => 'reco-celebrate.webp',
	);

	/** True only when all three mascot files are present in this build (the WordPress.org build ships none of them). */
	public static function reco_mascot_available() {
		foreach ( self::RECO_MASCOT_FILES as $file ) {
			if ( ! file_exists( AICC_PLUGIN_DIR . 'assets/images/reco/' . $file ) ) {
				return false;
			}
		}
		return true;
	}

	/** The `images` map handed to reco.js: the three URLs, or an empty array (the script then draws the logomark). */
	public static function reco_mascot_images( $images_url ) {
		if ( ! self::reco_mascot_available() ) {
			return array();
		}
		$out = array();
		foreach ( self::RECO_MASCOT_FILES as $state => $file ) {
			$out[ $state ] = esc_url( $images_url . $file );
		}
		return $out;
	}

	private function render_connect_aicc_panel( array $args = array() ) {
		$start_label   = isset( $args['start_label'] ) ? (string) $args['start_label'] : __( 'Get started with Copilt', 'copilt-recommendations-for-woocommerce' );
		$start_class   = ( isset( $args['start_class'] ) && 'button-secondary' === $args['start_class'] ) ? 'button-secondary' : 'button-primary';
		$helper        = isset( $args['helper'] ) ? (string) $args['helper'] : __( 'Connects this store to your Copilt account automatically. You will not need to copy or paste a license key.', 'copilt-recommendations-for-woocommerce' );
		$hide_existing = ! empty( $args['hide_existing'] );
		$nonce               = wp_create_nonce( AICC_Connect_Ajax::NONCE_ACTION );
		// ignore_pending: show the plain start button and do not resume polling an older attempt.
		$pending_token       = ! empty( $args['ignore_pending'] ) ? '' : AICC_License_Client::get_pending_connect_token();
		$pending_connect_url = $pending_token ? AICC_License_Client::get_pending_connect_url() : '';
		$has_active_purchase = AICC_License_Client::has_active_purchase();

		$plan_names = array();
		foreach ( AICC_License_Client::get_plan_summary() as $plan ) {
			if ( ! empty( $plan['plan_code'] ) && ! empty( $plan['name'] ) ) {
				$plan_names[ $plan['plan_code'] ] = preg_replace( '/^AICC\s+/i', '', (string) $plan['name'] );
			}
		}

		$show_fresh           = ! $pending_token;
		$show_pending_setup   = $pending_token && ! $has_active_purchase;
		$show_payment_pending = $pending_token && $has_active_purchase;
		?>
		<div id="aicc-connect-aicc" data-nonce="<?php echo esc_attr( $nonce ); ?>" data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-pending-token="<?php echo esc_attr( $pending_token ); ?>" data-pending-connect-url="<?php echo esc_attr( $pending_connect_url ); ?>" data-plan-names="<?php echo esc_attr( wp_json_encode( $plan_names ) ); ?>">

			<div id="aicc-connect-state-fresh"<?php echo $show_fresh ? '' : ' hidden'; ?>>
				<?php self::render_data_ack_fields( 'connect' ); ?>
				<button type="button" id="aicc-connect-start-button" class="button <?php echo esc_attr( $start_class ); ?> aicc-connect-cta"><?php echo esc_html( $start_label ); ?></button>
				<?php if ( '' !== $helper ) : ?>
					<p class="aicc-op-helper"><?php echo esc_html( $helper ); ?></p>
				<?php endif; ?>
				<?php $get_started_url = AICC_License_Client::get_started_url(); ?>
				<?php if ( '' !== $get_started_url ) : ?>
					<p class="aicc-op-helper"><?php
					$aicc_new_text = __( 'New to Copilt? A Copilt account and an active plan are needed for recommendations to work.', 'copilt-recommendations-for-woocommerce' );
					echo esc_html( $aicc_new_text );
					?> <a href="<?php echo esc_url( $get_started_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'How to get started', 'copilt-recommendations-for-woocommerce' ); ?></a></p>
				<?php endif; ?>
				<?php if ( ! $hide_existing ) : ?>
					<button type="button" id="aicc-connect-existing-button" class="button-link aicc-connect-secondary-link"><?php esc_html_e( 'Already have Copilt? Connect your store', 'copilt-recommendations-for-woocommerce' ); ?></button>
				<?php endif; ?>
			</div>

			<div id="aicc-connect-state-pending"<?php echo $show_pending_setup ? '' : ' hidden'; ?>>
				<p class="aicc-connect-heading"><?php esc_html_e( 'Finish setting up Copilt', 'copilt-recommendations-for-woocommerce' ); ?></p>
				<p class="aicc-op-helper"><?php esc_html_e( 'We opened Copilt in another tab. Continue setup there to connect your store.', 'copilt-recommendations-for-woocommerce' ); ?></p>
				<?php // Launch fix (fresh-merchant review S6): a plan with no free store slot is explained on the AICC site only; this page cannot tell, so say it generally. ?>
				<p class="aicc-op-helper" id="aicc-connect-slot-hint"><?php esc_html_e( 'If Copilt tells you your plan has no room for another store, make room in Plans & Stores, then select Continue setup again.', 'copilt-recommendations-for-woocommerce' ); ?></p>
				<div class="aicc-connect-actions">
					<button type="button" id="aicc-connect-continue-button" class="button button-primary aicc-connect-cta"><?php esc_html_e( 'Continue setup', 'copilt-recommendations-for-woocommerce' ); ?></button>
					<button type="button" id="aicc-connect-startover-button" class="button button-secondary aicc-connect-cta"><?php esc_html_e( 'Start over', 'copilt-recommendations-for-woocommerce' ); ?></button>
				</div>
			</div>

			<div id="aicc-connect-state-payment-pending"<?php echo $show_payment_pending ? '' : ' hidden'; ?>>
				<p class="aicc-connect-heading"><?php esc_html_e( 'Payment awaiting confirmation', 'copilt-recommendations-for-woocommerce' ); ?></p>
				<p class="aicc-op-helper" id="aicc-connect-payment-plan-line"></p>
				<p class="aicc-op-helper"><?php esc_html_e( "We'll continue connecting this store automatically as soon as payment is confirmed. No further setup is required right now.", 'copilt-recommendations-for-woocommerce' ); ?></p>
				<div class="aicc-connect-actions">
					<button type="button" id="aicc-connect-check-status-button" class="button button-secondary aicc-connect-cta"><?php esc_html_e( 'Check status', 'copilt-recommendations-for-woocommerce' ); ?></button>
				</div>
				<?php
				// CP2A-19 (owner-observed defect): "Payment awaiting
				// confirmation" previously had only Check status -- no
				// normal customer path to abandon a setup they realize was
				// started under the wrong AICC account or with the wrong
				// plan. Reuses the SAME quiet text-link treatment (button-
				// link + aicc-connect-secondary-link) "Already have AICC?"
				// already uses above, rather than a second real button, so
				// it reads as visually secondary to Check status and is
				// never mistaken for the primary action on what is, for
				// most merchants, a real, legitimate, already-in-flight
				// payment.
				?>
				<button type="button" id="aicc-connect-pending-startover-button" class="button-link aicc-connect-secondary-link"><?php esc_html_e( 'Use a different account or plan', 'copilt-recommendations-for-woocommerce' ); ?></button>
			</div>

			<div id="aicc-connect-state-payment-failed" hidden>
				<p class="aicc-connect-heading"><?php esc_html_e( 'Payment not completed', 'copilt-recommendations-for-woocommerce' ); ?></p>
				<p class="aicc-op-helper" id="aicc-connect-payment-failed-line"></p>
				<div class="aicc-connect-actions">
					<button type="button" id="aicc-connect-tryagain-button" class="button button-primary aicc-connect-cta"><?php esc_html_e( 'Try again', 'copilt-recommendations-for-woocommerce' ); ?></button>
				</div>
			</div>

			<p id="aicc-connect-aicc-status" class="aicc-connect-status" role="status"></p>
		</div>
		<?php
	}

	/**
	 * Shared by the "no binding yet" and "backend_pending" branches of
	 * render_license_card() -- the pending case needs the SAME form
	 * available again (live-E2E finding: re-submitting the same key is
	 * the only way to recover a Backend registration that failed before
	 * ever reaching Backend; see AICC_License_Client::activate()'s own
	 * STATE_BACKEND_PENDING guard exception). CP2A-8: relocated under
	 * Advanced → Manual activation -- Connect AICC (render_connect_aicc_
	 * panel() above) is the normal path now; this remains only for
	 * support/backwards-compatibility.
	 */
	private function render_license_activation_form( $activate_url ) {
		?>
		<form method="post" action="<?php echo esc_url( $activate_url ); ?>" class="aicc-mk-form">
			<input type="hidden" name="aicc_action" value="<?php echo esc_attr( self::LICENSE_ACTIVATE_ACTION ); ?>" />
			<?php wp_nonce_field( self::LICENSE_ACTIVATE_NONCE_ACTION, 'aicc_nonce' ); ?>
			<div class="aicc-op-field">
				<label for="aicc-license-key"><?php esc_html_e( 'License Key', 'copilt-recommendations-for-woocommerce' ); ?></label>
				<input
					type="password"
					id="aicc-license-key"
					name="aicc_license_key"
					autocomplete="off"
					spellcheck="false"
					class="regular-text"
					placeholder="<?php esc_attr_e( 'Paste your Copilt license key', 'copilt-recommendations-for-woocommerce' ); ?>"
				/>
			</div>
			<?php self::render_data_ack_fields( 'recovery', 'aicc_data_ack' ); ?>
			<p>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Activate License', 'copilt-recommendations-for-woocommerce' ); ?></button>
			</p>
		</form>
		<?php
	}

	private function render_status_item( $label, $value ) {
		echo '<div class="aicc-status-item">';
		echo '<div class="aicc-status-item__label">' . esc_html( $label ) . '</div>';
		echo '<div class="aicc-status-item__value">' . esc_html( $value ) . '</div>';
		echo '</div>';
	}

	private function render_status_badge( $label, $tone ) {
		echo '<span class="aicc-status-badge aicc-status-badge--' . esc_attr( $tone ) . '">' . esc_html( $label ) . '</span>';
	}

	private function render_health_row( $name, $status, $tone ) {
		echo '<div class="aicc-health-row">';
		echo '<span class="aicc-health-name">' . esc_html( $name ) . '</span>';
		$this->render_status_badge( $status, $tone );
		echo '</div>';
	}

	private function render_toggle_control( $name, $id, $value, $checked, $label, $description ) {
		// UX Refinement Program (accessibility finding): the visible label
		// text lives in a sibling <div>, not inside the <label for="...">
		// itself (which wraps only the input and a decorative aria-hidden
		// track) -- so the checkbox previously had no accessible name at
		// all for screen readers. aria-labelledby on the input, pointing
		// at the existing visible <strong>, fixes this without touching
		// markup structure, classes, or visual layout in any way.
		$label_id = $id . '-label';
		echo '<div class="aicc-toggle-row">';
		echo '<div class="aicc-toggle-text"><strong id="' . esc_attr( $label_id ) . '">' . esc_html( $label ) . '</strong><span>' . esc_html( $description ) . '</span></div>';
		echo '<label class="aicc-switch" for="' . esc_attr( $id ) . '">';
		echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" aria-labelledby="' . esc_attr( $label_id ) . '" ' . checked( $checked, true, false ) . '>';
		echo '<span class="aicc-switch__track" aria-hidden="true"></span>';
		echo '</label>';
		echo '</div>';
	}

	private function render_layout_choice( $option_name, $value, $title, $description, $current, $recommended ) {
		echo '<label class="aicc-choice-card">';
		echo '<input type="radio" name="' . esc_attr( $option_name . '[widget_layout]' ) . '" value="' . esc_attr( $value ) . '" ' . checked( $current, $value, false ) . '>';
		echo '<span class="aicc-choice-card__body">';
		echo '<span class="aicc-layout-preview aicc-layout-preview--' . esc_attr( $value ) . '" aria-hidden="true"><span></span><span></span><span></span></span>';
		echo '<span class="aicc-choice-card__title">' . esc_html( $title );
		if ( $recommended ) {
			echo '<span class="aicc-choice-card__badge">' . esc_html__( 'Recommended', 'copilt-recommendations-for-woocommerce' ) . '</span>';
		}
		echo '</span>';
		echo '<span class="aicc-choice-card__desc">' . esc_html( $description ) . '</span>';
		echo '</span>';
		echo '</label>';
	}

	private function render_recommendation_display_choice( $option_name, $value, $title, $description, $current, $recommended ) {
		echo '<label class="aicc-choice-card">';
		echo '<input type="radio" name="' . esc_attr( $option_name . '[recommendation_display]' ) . '" value="' . esc_attr( $value ) . '" ' . checked( $current, $value, false ) . '>';
		echo '<span class="aicc-choice-card__body">';
		echo '<span class="aicc-choice-card__title">' . esc_html( $title );
		if ( $recommended ) {
			echo '<span class="aicc-choice-card__badge">' . esc_html__( 'Recommended', 'copilt-recommendations-for-woocommerce' ) . '</span>';
		}
		echo '</span>';
		echo '<span class="aicc-choice-card__desc">' . esc_html( $description ) . '</span>';
		echo '</span>';
		echo '</label>';
	}

	private function render_readonly_advanced_detail( $label, $value ) {
		echo '<div>';
		echo '<div class="aicc-status-item__label">' . esc_html( $label ) . '</div>';
		echo '<code class="aicc-code-line">' . esc_html( $value ) . '</code>';
		echo '</div>';
	}

	/**
	 * Stage 1B-R2J fix (real human-observed defect): render_readonly_advanced_detail()
	 * above renders its value inside a `<code>` element, which WordPress's own
	 * admin RTL stylesheet (correctly, for genuine code/technical values)
	 * forces to direction:ltr. Some of this section's rows are genuinely
	 * technical (REST Relay URL, Plugin Version) and belong there. Others
	 * are human-readable status text that can be fully translated Hebrew
	 * prose (Store ID's "Not connected yet" fallback, "Debug Mode" On/Off,
	 * the full "Debug Information" sentence) -- forcing THOSE into a
	 * monospace, LTR-only element is wrong: a real Hebrew sentence rendered
	 * left-to-right, in a code font, was found via live rendered-page
	 * inspection. This variant renders the value as plain, direction-
	 * inheriting text instead.
	 */
	private function render_readonly_status_detail( $label, $value ) {
		echo '<div>';
		echo '<div class="aicc-status-item__label">' . esc_html( $label ) . '</div>';
		echo '<div class="aicc-status-item__value">' . esc_html( $value ) . '</div>';
		echo '</div>';
	}

	private function get_widget_language_options() {
		// Widget language support (kept in step with the notes below and with
		// README.md): 'en' and 'he' are fully translated. 'es', 'ru', 'fr',
		// 'ar' and 'de' translate the core widget labels (title, subtitle,
		// totals, add-to-cart buttons, messages); the remaining strings
		// (for example the mode-aware text and the "Powered by" line) fall
		// back to English, standard WordPress i18n behavior, not a bug. Arabic
		// also applies right-to-left layout. The per-language `note` below tells
		// the merchant so a selection isn't misread as a fully localized widget.
		//
		// Admin-UX remediation round (found via real authenticated wp-admin
		// walkthrough, 2026-08-27): that translation-status caveat used to
		// be baked directly into each <option>'s visible text (e.g. "עברית
		// (partial translation)"), which read as a raw implementation note
		// in the merchant-facing dropdown -- every option below "English"
		// carried a parenthetical disclaimer instead of just naming the
		// language. Split into a clean `label` (what the dropdown shows)
		// and an optional `note` (rendered once, as its own helper-text
		// line, only for whichever language is currently selected) --
		// see render_page()'s Widget Language field.
		return array(
			'en' => array(
				'label' => __( 'English', 'copilt-recommendations-for-woocommerce' ),
				'note'  => '',
			),
			'he' => array(
				'label' => __( 'עברית', 'copilt-recommendations-for-woocommerce' ),
				'note'  => '',
			),
			'es' => array(
				'label' => __( 'Español', 'copilt-recommendations-for-woocommerce' ),
				'note'  => __( 'Core widget labels are translated; other text displays in English.', 'copilt-recommendations-for-woocommerce' ),
			),
			'ru' => array(
				'label' => __( 'Русский', 'copilt-recommendations-for-woocommerce' ),
				'note'  => __( 'Core widget labels are translated; other text displays in English.', 'copilt-recommendations-for-woocommerce' ),
			),
			'fr' => array(
				'label' => __( 'Français', 'copilt-recommendations-for-woocommerce' ),
				'note'  => __( 'Core widget labels are translated; other text displays in English.', 'copilt-recommendations-for-woocommerce' ),
			),
			'ar' => array(
				'label' => __( 'العربية', 'copilt-recommendations-for-woocommerce' ),
				'note'  => __( 'Core widget labels are translated and the layout is right-to-left; other text displays in English.', 'copilt-recommendations-for-woocommerce' ),
			),
			'de' => array(
				'label' => __( 'Deutsch', 'copilt-recommendations-for-woocommerce' ),
				'note'  => __( 'Core widget labels are translated; other text displays in English.', 'copilt-recommendations-for-woocommerce' ),
			),
		);
	}

	/**
	 * Widget Language field: dropdown + RTL badge + helper text.
	 *
	 * Admin-UX remediation round (2026-08-27), two real defects found via
	 * authenticated wp-admin walkthrough, both fixed here:
	 *
	 *  1. The dropdown used to embed translation-status caveats directly in
	 *     each <option>'s visible text (e.g. "עברית (partial translation)")
	 *     -- raw implementation notes leaking into merchant-facing copy.
	 *     Now the <option> shows only the clean language name
	 *     (get_widget_language_options()'s `label`); the caveat renders once,
	 *     as its own line, only for whichever language is currently selected
	 *     (`note`).
	 *  2. That helper text was a bare esc_html_e() call with no block-level
	 *     wrapper, immediately after the <select> and the conditional RTL
	 *     <span> badge -- both inline-level, so the text flowed to the RIGHT
	 *     of the select instead of starting on its own line below (visually
	 *     confirmed: "This" appeared beside the dropdown, not underneath
	 *     it). Wrapped in <p class="aicc-field-note">, the same block-level
	 *     element already used for identical helper text elsewhere on this
	 *     page (e.g. the Recommendation Display section immediately below).
	 *
	 * Extracted into its own method (previously inlined in render_page())
	 * so both defects have direct test coverage without needing to stub
	 * render_page()'s entire ~400-line, page-wide dependency surface --
	 * matching this file's own existing convention of small, independently
	 * testable render_*() field helpers (render_layout_choice(),
	 * render_toggle_control(), render_readonly_status_detail(), etc.).
	 *
	 * @param string $name             Settings field name prefix.
	 * @param string $widget_language  Currently-selected language code.
	 */
	private function render_widget_language_field( $name, $widget_language ) {
		$options = $this->get_widget_language_options();
		echo '<div class="aicc-field">';
		echo '<label for="aicc-widget-language">' . esc_html__( 'Widget Language', 'copilt-recommendations-for-woocommerce' ) . '</label>';
		echo '<select id="aicc-widget-language" name="' . esc_attr( $name . '[widget_language]' ) . '">';
		foreach ( $options as $code => $option ) {
			echo '<option value="' . esc_attr( $code ) . '" ' . selected( $widget_language, $code, false ) . '>'
				. esc_html( $option['label'] ) . '</option>';
		}
		echo '</select>';
		if ( in_array( $widget_language, array( 'he', 'ar' ), true ) ) {
			echo '<span class="aicc-rtl-badge">' . esc_html__( 'RTL enabled', 'copilt-recommendations-for-woocommerce' ) . '</span>';
		}
		echo '<p class="aicc-field-note">'
			// Stage 1B-R2J closure round (D8/Hebrew-copy reviewer finding):
			// confirmed via source (widget_language is a fully independent,
			// merchant-set option -- default 'en', 7 supported languages --
			// with zero connection to WordPress's own admin `locale`) that
			// this dropdown showing "English" under a Hebrew wp-admin
			// session is intentional, correct behavior, not a bug: the
			// storefront widget and the admin dashboard have always been
			// independently localized. The existing note already said this
			// was shopper-facing-only, but didn't explicitly contrast it
			// against the admin language a Hebrew-locale merchant is
			// currently looking at -- made that contrast explicit instead
			// of implicit.
			. esc_html__( "This controls the language shoppers see in the widget on your storefront - separate from your WordPress admin language, and it won't change automatically.", 'copilt-recommendations-for-woocommerce' )
			. '</p>';
		$selected_language_option = $options[ $widget_language ] ?? null;
		if ( ! empty( $selected_language_option['note'] ) ) {
			echo '<p class="aicc-field-note">' . esc_html( $selected_language_option['note'] ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Launch fix (fresh-merchant review S2): the Product Catalog line used to say "N products ready to sync" even after every product had synced.
	 * Once the recorded synchronized count covers the whole catalog it says so (reusing the already translated "%1$s of %2$s products synchronized");
	 * until then it stays "ready to sync".
	 */
	private static function catalog_products_label( $product_count ) {
		$product_count = (int) $product_count;
		$synced        = AICC_Onboarding::get_catalog_synced_count();
		if ( $product_count > 0 && $synced >= $product_count ) {
			return sprintf(
				/* translators: 1: number of products synced so far. 2: total local product count. */
				__( '%1$s of %2$s products synchronized', 'copilt-recommendations-for-woocommerce' ),
				number_format_i18n( $product_count ),
				number_format_i18n( $product_count )
			);
		}
		return sprintf(
			/* translators: %s: product count */
			__( '%s products ready to sync', 'copilt-recommendations-for-woocommerce' ),
			number_format_i18n( $product_count )
		);
	}

	private static function get_local_product_count() {
		if ( ! post_type_exists( 'product' ) ) {
			return 0;
		}

		$counts = wp_count_posts( 'product' );
		return isset( $counts->publish ) ? (int) $counts->publish : 0;
	}

	public function render_page() {
		// Required companion to add_menu_page()'s own relaxed gate above --
		// must match it exactly, or a Shop Manager sees the menu item,
		// clicks it, and gets a silently blank page (not a security hole,
		// but it would defeat the whole point of the menu-level change).
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		?>
		<div class="wrap aicc-admin-page">
			<h1 class="aicc-page-title">
				<svg class="aicc-logomark" width="32" height="32" viewBox="0 0 32 32" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
					<defs>
						<linearGradient id="aicc-logo-grad" x1="0" y1="0" x2="32" y2="32" gradientUnits="userSpaceOnUse">
							<stop stop-color="#2563eb"/>
							<stop offset="1" stop-color="#10b981"/>
						</linearGradient>
					</defs>
					<rect width="32" height="32" rx="10" fill="url(#aicc-logo-grad)"/>
					<rect x="14" y="4.5" width="4" height="3" rx="1.5" fill="#ffffff" opacity="0.9"/>
					<rect x="6.5" y="9" width="19" height="15" rx="5" fill="#ffffff" opacity="0.95"/>
					<circle cx="12.5" cy="15" r="1.7" fill="#0b1220"/>
					<circle cx="19.5" cy="15" r="1.7" fill="#0b1220"/>
					<path d="M12.5 18.8 Q16 21.4 19.5 18.8" stroke="#0b1220" stroke-width="1.6" stroke-linecap="round" fill="none"/>
				</svg>
				<?php echo esc_html( get_admin_page_title() ); ?>
			</h1>

			<?php if ( isset( $_GET['settings-updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WordPress' own settings-updated flag, display only. ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Settings saved successfully.', 'copilt-recommendations-for-woocommerce' ); ?></p>
				</div>
			<?php endif; ?>

			<?php
			// Pre-cutover provider-neutral endpoint patch (independent-review
			// finding): get_base_url() failing safe to '' when no endpoint is
			// configured previously surfaced only as a generic "Registration
			// failed / could not connect, please retry" message -- which
			// reads as a transient network blip and invites an endless,
			// unfixable retry loop, when the real cause is a permanent,
			// operator-only configuration gap ("fail safely and visibly,"
			// not "fail safely and silently"). This is the one place every
			// admin page load already passes through, so it is the one
			// place this can be surfaced without a settings UI.
			$aicc_endpoint_diagnostics = AICC_API_Client::get_endpoint_diagnostics();
			if ( ! $aicc_endpoint_diagnostics['configured'] ) :
				?>
				<div class="notice notice-error">
					<p>
						<strong><?php esc_html_e( 'Copilt: no backend endpoint is configured.', 'copilt-recommendations-for-woocommerce' ); ?></strong><br>
						<?php
						if ( 'none' === $aicc_endpoint_diagnostics['source'] ) {
							esc_html_e( 'This is an operator/deployment setting, not something fixable from this page. Set the AICC_API_ENDPOINT constant in wp-config.php (or the aicc_api_endpoint filter) to a valid HTTPS backend URL.', 'copilt-recommendations-for-woocommerce' );
						} elseif ( null === $aicc_endpoint_diagnostics['host'] ) {
							esc_html_e( 'The configured endpoint is not a valid URL. Check the AICC_API_ENDPOINT value in wp-config.php.', 'copilt-recommendations-for-woocommerce' );
						} else {
							printf(
								/* translators: %s: the configured (but rejected) host */
								esc_html__( 'The configured endpoint (%s) uses plain HTTP, which is not allowed for a production backend. Use an HTTPS URL, or explicitly define AICC_API_ENDPOINT_ALLOW_INSECURE as true if this is a QA/local environment.', 'copilt-recommendations-for-woocommerce' ),
								esc_html( $aicc_endpoint_diagnostics['host'] )
							);
						}
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php
			// Insecure-endpoint opt-in visibility (release-integrity
			// closure): AICC_API_ENDPOINT_ALLOW_INSECURE is a legitimate,
			// necessary QA/local mechanism, but has no other runtime
			// visibility anywhere -- an operator who copy-pasted a QA
			// wp-config.php into a real installation would have no signal
			// that HTTP transport is explicitly allowed. Shown independent
			// of whether the endpoint is currently HTTP (the flag itself
			// being on, at all, is what's worth flagging), amber/warning,
			// not error -- this is not necessarily a problem, just
			// something that must never be silently true.
			if ( AICC_API_Client::is_insecure_endpoint_opt_in_enabled() ) :
				?>
				<div class="notice notice-warning">
					<p>
						<strong><?php esc_html_e( 'Copilt: insecure (plain HTTP) backend transport is explicitly allowed.', 'copilt-recommendations-for-woocommerce' ); ?></strong><br>
						<?php esc_html_e( 'AICC_API_ENDPOINT_ALLOW_INSECURE is enabled. This is intended for QA/local environments only - a real production backend must use HTTPS. If this is a production installation, remove this constant/filter.', 'copilt-recommendations-for-woocommerce' ); ?>
					</p>
				</div>
			<?php endif; ?>

			<?php
			// CP2A-5 (independent-review finding): the licensing endpoint
			// carries the one request that puts the PLAINTEXT license key
			// in a request body -- it had no equivalent warning to the
			// Backend one just above, despite being the higher-stakes
			// channel to accidentally leave on plain HTTP.
			if ( AICC_License_Client::is_insecure_endpoint_opt_in_enabled() ) :
				?>
				<div class="notice notice-warning">
					<p>
						<strong><?php esc_html_e( 'Copilt: insecure (plain HTTP) licensing transport is explicitly allowed.', 'copilt-recommendations-for-woocommerce' ); ?></strong><br>
						<?php esc_html_e( 'AICC_LICENSE_API_ENDPOINT_ALLOW_INSECURE is enabled. This is intended for QA/local environments only - activating a license sends your license key in this request. A real production installation must use HTTPS. If this is a production installation, remove this constant/filter.', 'copilt-recommendations-for-woocommerce' ); ?>
					</p>
				</div>
			<?php endif; ?>

			<?php
			// Read-and-delete: this notice can only ever reflect the single
			// most recent admin action, never a stale one from a previous
			// visit to this same URL (see redirect_after_admin_action()).
			$aicc_notice = get_transient( $this->notice_transient_key() );
			if ( false !== $aicc_notice ) {
				delete_transient( $this->notice_transient_key() );
			}
			$aicc_notice_key     = is_array( $aicc_notice ) ? ( $aicc_notice['key'] ?? '' ) : '';
			$aicc_notice_message = is_array( $aicc_notice ) ? ( $aicc_notice['message'] ?? '' ) : '';
			$aicc_notice_field   = is_array( $aicc_notice ) ? ( $aicc_notice['field'] ?? '' ) : '';
			?>

			<?php if ( 'aicc_recalc_ok' === $aicc_notice_key ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php echo esc_html( $aicc_notice_message ); ?></p>
				</div>
			<?php
			// K7 review finding (IMPORTANT): every notice-error banner
			// below is rendered once, at the top of a fresh page load
			// after a redirect -- with no role="alert", a screen reader
			// user landing on that reload gets no automatic announcement
			// of the failure at all (contrast the scoring-inputs' own
			// inline errors, which already correctly use role="alert").
			// Added uniformly to all 6 for consistency, not just the one
			// K7's own review happened to spot-check.
			?>
			<?php elseif ( 'aicc_recalc_err' === $aicc_notice_key ) : ?>
				<div class="notice notice-error is-dismissible" role="alert">
					<p>
						<strong><?php esc_html_e( 'Attribution recalculation failed:', 'copilt-recommendations-for-woocommerce' ); ?></strong>
						<?php echo esc_html( $aicc_notice_message ); ?>
					</p>
				</div>
			<?php elseif ( 'aicc_export_err' === $aicc_notice_key ) : ?>
				<div class="notice notice-error is-dismissible" role="alert">
					<p>
						<strong><?php esc_html_e( 'Product data export failed:', 'copilt-recommendations-for-woocommerce' ); ?></strong>
						<?php echo esc_html( $aicc_notice_message ); ?>
					</p>
				</div>
			<?php elseif ( 'aicc_pairs_ok' === $aicc_notice_key ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php echo esc_html( $aicc_notice_message ); ?></p>
				</div>
			<?php elseif ( 'aicc_pairs_err' === $aicc_notice_key ) : ?>
				<div class="notice notice-error is-dismissible" role="alert">
					<p>
						<strong><?php esc_html_e( 'Product pair recalculation failed:', 'copilt-recommendations-for-woocommerce' ); ?></strong>
						<?php echo esc_html( $aicc_notice_message ); ?>
					</p>
				</div>
			<?php elseif ( 'aicc_connect_ok' === $aicc_notice_key ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php echo esc_html( $aicc_notice_message ); ?></p>
				</div>
			<?php elseif ( 'aicc_connect_err' === $aicc_notice_key ) : ?>
				<div class="notice notice-error is-dismissible" role="alert">
					<p>
						<strong><?php esc_html_e( 'We could not connect your store.', 'copilt-recommendations-for-woocommerce' ); ?></strong>
						<?php esc_html_e( 'Please try again in a moment, or contact support if this continues.', 'copilt-recommendations-for-woocommerce' ); ?>
						<?php if ( self::get( 'debug_mode' ) === '1' ) : ?>
							<br><code><?php echo esc_html( $aicc_notice_message ); ?></code>
						<?php endif; ?>
					</p>
				</div>
			<?php elseif ( 'aicc_license_ok' === $aicc_notice_key ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php echo esc_html( $aicc_notice_message ); ?></p>
				</div>
			<?php elseif ( 'aicc_license_err' === $aicc_notice_key ) : ?>
				<div class="notice notice-error is-dismissible" role="alert">
					<p><?php echo esc_html( $aicc_notice_message ); ?></p>
				</div>
			<?php elseif ( 'aicc_override_ok' === $aicc_notice_key ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php echo esc_html( $aicc_notice_message ); ?></p>
				</div>
			<?php elseif ( 'aicc_override_err' === $aicc_notice_key ) : ?>
				<div class="notice notice-error is-dismissible" role="alert">
					<p>
						<strong><?php esc_html_e( 'Override could not be saved:', 'copilt-recommendations-for-woocommerce' ); ?></strong>
						<?php echo esc_html( $aicc_notice_message ); ?>
					</p>
				</div>
			<?php elseif ( 'aicc_override_delete_err' === $aicc_notice_key ) : ?>
				<div class="notice notice-error is-dismissible" role="alert">
					<p>
						<strong><?php esc_html_e( 'Override could not be removed:', 'copilt-recommendations-for-woocommerce' ); ?></strong>
						<?php echo esc_html( $aicc_notice_message ); ?>
					</p>
				</div>
			<?php elseif ( 'aicc_scoring_ok' === $aicc_notice_key ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php echo esc_html( $aicc_notice_message ); ?></p>
				</div>
			<?php elseif ( 'aicc_scoring_err' === $aicc_notice_key ) : ?>
				<?php
				// Stage 1B-R2I Advanced Settings redesign (Section 15): when
				// $aicc_notice_field is set, admin-sync.js also renders this
				// same message INLINE next to the specific field (and
				// focuses it) -- data-field carries which one. The page-top
				// banner is never removed (still useful if the field itself
				// has scrolled out of view, e.g. Advanced Settings is
				// collapsed), just no longer the merchant's only signal.
				?>
				<div class="notice notice-error is-dismissible" role="alert"<?php echo $aicc_notice_field ? ' data-field="' . esc_attr( $aicc_notice_field ) . '"' : ''; ?> id="aicc-scoring-error-notice">
					<p>
						<strong><?php esc_html_e( 'Recommendation strategy could not be saved:', 'copilt-recommendations-for-woocommerce' ); ?></strong>
						<?php echo esc_html( $aicc_notice_message ); ?>
					</p>
				</div>
			<?php endif; ?>

			<?php
			// Lifecycle states: a store that HOLDS a binding but has no effective entitlement
			// (disconnected / revoked / expired / suspended / still confirming) gets a focused
			// lifecycle page INSTEAD of the operational dashboard -- the dashboard with a banner on top
			// read as if the product were still running (owner walkthrough, disconnected store).
			// Rendered before any dashboard data is fetched: no Backend dashboard request is made.
			AICC_License_Client::resume_pending_completion(); // backend_pending only: finish an approved attempt whose completion failed (launch fix).
			$aicc_lifecycle_state = $this->lifecycle_state();
			// The local features of this page (readiness, store status, settings, setup guide, diagnostics) are available in every plan state. The status card of the state
			// (connect hero / lifecycle page / acknowledgement) is shown ABOVE them, and only the sections that need the hosted service say so.
			$aicc_local_mode = self::local_features_always_available();
			// A store that holds a connection but has not acknowledged what AICC receives (an upgrade over an earlier build) is paused, whatever its lifecycle state: the
			// confirmation (with its checkbox) is the first thing on the page, above the lifecycle page or the dashboard. A fresh install confirms inside its Connect panel.
			if ( ! self::data_acknowledged() && AICC_License_Client::STATE_LICENSE_REQUIRED !== AICC_License_Client::resolve_state() ) {
				$this->render_data_ack_panel();
			} elseif ( AICC_License_Client::STATE_LICENSE_REQUIRED !== AICC_License_Client::resolve_state() ) {
				$this->render_withdraw_control(); // directory profile, administrators, acknowledged stores: the way back (nothing is shown in the private profile)
			}
			if ( '' !== $aicc_lifecycle_state ) {
				$this->render_lifecycle_page( $aicc_lifecycle_state );
				$this->render_local_features_page( 'lifecycle' );
				echo '</div>'; // Close .wrap opened above.
				return;
			}
			if ( $aicc_local_mode && AICC_License_Client::STATE_LICENSE_REQUIRED === AICC_License_Client::resolve_state() ) {
				$this->render_onboarding_hero();
				$this->render_local_features_page( 'hero' );
				echo '</div>';
				return;
			}
			if ( $aicc_local_mode && ! self::data_acknowledged() ) {
				$this->render_local_features_page( 'acknowledge' );
				echo '</div>';
				return;
			}
			?>

			<?php if ( AICC_Returning_Merchant::is_catching_up() ) : ?>
				<div class="notice notice-info" id="aicc-returning-merchant-notice" role="status">
					<p>
						<strong><?php esc_html_e( 'Welcome back.', 'copilt-recommendations-for-woocommerce' ); ?></strong>
						<?php if ( AICC_Historical_Backfill::is_opted_in() ) : ?>
							<?php esc_html_e( 'Copilt is catching up with the products and orders that changed while your plan was inactive. Your earlier history is still here, and nothing needs to be set up again.', 'copilt-recommendations-for-woocommerce' ); ?>
						<?php else : ?>
							<?php /* Orders are NOT caught up for a store that has not opted in (docs/historical-order-import.md, "Gap orders"): never say they are. */ ?>
							<?php esc_html_e( 'Copilt is catching up with the products that changed while your plan was inactive. Your earlier history is still here, and nothing needs to be set up again.', 'copilt-recommendations-for-woocommerce' ); ?>
							<?php esc_html_e( 'Past orders are not being imported. You can import up to 24 months of order history at any time from Order History in Store Operations.', 'copilt-recommendations-for-woocommerce' ); ?>
						<?php endif; ?>
					</p>
				</div>
			<?php endif; ?>

			<?php
			/**
			 * Stage 8 (final launch hardening): honest, bounded failure
			 * visibility for the plugin's three "fire-and-forget" Backend
			 * dispatch call sites (order sync, purchase tracking, bundle
			 * add-to-cart -- see AICC_Dispatch_Health's own docblock).
			 * Deliberately a LIVE, computed-every-load banner, not a
			 * one-time transient flash like the notices above -- it must
			 * keep showing on every admin page load for as long as
			 * AICC_Dispatch_Health reports a non-zero recent count, not
			 * just once right after a redirect.
			 */
			$aicc_dispatch_health = AICC_Dispatch_Health::get_summary();
			if ( $aicc_dispatch_health['count'] > 0 && current_user_can( 'manage_woocommerce' ) ) :
				// Same prerequisites ajax_start() itself enforces (see
				// AICC_Historical_Backfill::ajax_start()) -- reused here only
				// to decide whether to disable the button up front with a
				// helpful reason, never duplicated sync logic.
				$aicc_resync_ready = AICC_API_Client::is_registered() && AICC_Onboarding::has_synced_catalog() && AICC_Historical_Backfill::is_opted_in();
				?>
				<div class="notice notice-warning" id="aicc-dispatch-health-notice" role="alert">
					<p>
						<?php
						printf(
							/* translators: %d: number of order/purchase/cart-tracking sync issues detected in the last 24 hours */
							esc_html( _n(
								'Copilt detected %d order sync issue in the last 24 hours. Some order or purchase data may be missing from your dashboard. Click Resync Recent Orders to catch up.',
								'Copilt detected %d order sync issues in the last 24 hours. Some order or purchase data may be missing from your dashboard. Click Resync Recent Orders to catch up.',
								$aicc_dispatch_health['count'],
								'copilt-recommendations-for-woocommerce'
							) ),
							esc_html( number_format_i18n( $aicc_dispatch_health['count'] ) )
						);
						?>
					</p>
					<p>
						<button type="button" id="aicc-dispatch-resync-btn" class="button button-secondary aicc-op-btn aicc-op-btn--secondary"
							<?php if ( ! $aicc_resync_ready ) : ?>
								disabled
								<?php if ( ! AICC_API_Client::is_registered() ) : ?>
									title="<?php esc_attr_e( 'Connect Store before importing order history.', 'copilt-recommendations-for-woocommerce' ); ?>"
								<?php elseif ( ! AICC_Onboarding::has_synced_catalog() ) : ?>
									title="<?php esc_attr_e( 'Sync your products first, then import order history.', 'copilt-recommendations-for-woocommerce' ); ?>"
								<?php else : ?>
									title="<?php esc_attr_e( 'Resync uses the order history import. Choose Import Order History under Order History in Store Operations first.', 'copilt-recommendations-for-woocommerce' ); ?>"
								<?php endif; ?>
							<?php endif; ?>>
							<?php esc_html_e( 'Resync Recent Orders', 'copilt-recommendations-for-woocommerce' ); ?>
						</button>
						<span id="aicc-dispatch-resync-feedback" class="aicc-sync-status"></span>
					</p>
				</div>
			<?php endif; ?>

			<?php
			/*
			 * ── Phase 3: state-aware presentation ordering ───────────────────
			 * Detection reuses the existing dashboard summary request (made
			 * once here and passed into the analytics section — no extra
			 * backend calls). Sections are never removed; only their order
			 * changes by merchant state.
			 */
			$summary = self::fetch_dashboard_summary();
			// Record-then-read: a one-way ratchet, so a transient network
			// failure on THIS request can never make a previously observed
			// true fact (an order/impression/click happened) disappear from
			// the checklist or the state-detection below.
			AICC_Onboarding::record_activity_signal( $summary );
			$has_data = AICC_Onboarding::has_observed_activity();
			$ctx      = $this->get_dashboard_context( $has_data );

			// CP2A-9 owner-acceptance finding: "License Required" must not
			// lead with the full settings/dashboard experience -- deliberately
			// checked BEFORE $ctx['is_connected'] is used for anything else
			// below. is_connected (AICC_API_Client::is_registered()) is true
			// even in shadow mode with no commercial license at all, which is
			// exactly why it is the WRONG signal for this gate (see
			// AICC_Settings::render_onboarding_hero()'s own docblock and
			// item 17 of this round's spec) -- this checks the LICENSE state
			// directly instead. Deliberately narrow: only the pure "never
			// connected" state short-circuits here. Expired/suspended/
			// revoked have their own existing recovery UI inside the License
			// card further down (the "Manage License" / "Retry Connection"
			// panels) and are not treated as onboarding.
			if ( AICC_License_Client::STATE_LICENSE_REQUIRED === AICC_License_Client::resolve_state() ) {
				echo '</div>'; // Close .wrap opened above -- the hero manages its own width/centering.
				$this->render_onboarding_hero();
				$this->render_privacy_section_standalone(); // P47: a first-time merchant can read what is sent before connecting
				return;
			}

			if ( ! $ctx['is_connected'] ) {
				$state = 'setup';     // A — help the merchant connect and configure.
			} elseif ( ! $has_data ) {
				$state = 'ready';     // B — guide toward product sync and first data.
			} else {
				$state = 'operating'; // C — business value before configuration.
			}

			$block_order = array(
				'setup'     => array( 'settings', 'operations', 'analytics' ),
				'ready'     => array( 'operations', 'settings', 'analytics' ),
				'operating' => array( 'analytics', 'operations', 'settings' ),
			);

			/**
			 * 14-Day Value Report (docs/product/14-day-value-report-spec.md
			 * §4.1): "positioned prominently ... directly below the main
			 * navigation, above the general Dashboard content." Rendered
			 * BEFORE even Copilt Signal Card just below (the previous
			 * "first thing on the page") so it is genuinely the first
			 * Dashboard content a merchant in their first 14 days sees.
			 * Additive and self-gating: renders nothing at all before first
			 * activation or once no real anchor exists yet -- see
			 * render_value_report_section()'s own early-return.
			 */
			$this->render_value_report_section( $ctx, $summary );

			// Active-Copilt Dashboard round: rendered first, before the
			// existing Hero -- the one thing every merchant sees in the
			// first viewport at every width, answering "is it working /
			// what next / why / evidence / is it safe" without requiring
			// any scroll. Everything below (Hero, checklist, the
			// state-ordered blocks) is unchanged and still fully present --
			// this is additive, not a replacement of any existing section.
			$this->render_copilot_signal_card( $this->compute_primary_signal( $ctx, $summary ) );

			$this->render_premium_hero(
				$ctx['is_connected'],
				$ctx['tracking_enabled'],
				$ctx['products_ready'],
				$ctx['widget_ready'],
				$ctx['has_dashboard_data'],
				$ctx['health_score'],
				$ctx['health_label'],
				$ctx['connect_url']
			);

			// Optional order-history import: an explicit opt-in offered once the store is
			// connected and its catalog is synced. Independent of Technical Readiness.
			$this->render_import_optin_card();

			if ( 'operating' !== $state ) {
				do_action( 'aicc_dashboard_before_setup_checklist' ); // the setup guide's pointer (nothing listens unless the guide is on)
				$this->render_setup_checklist( $ctx );
			}

			foreach ( $block_order[ $state ] as $block ) {
				if ( 'settings' === $block ) {
					?>
					<form method="post" action="options.php">
						<?php
						settings_fields( self::OPTION_GROUP );
						$this->render_premium_settings_dashboard( $ctx );
						?>
						<div class="aicc-save-row">
							<?php submit_button( __( 'Save Changes', 'copilt-recommendations-for-woocommerce' ), 'primary aicc-save-btn', 'submit', false ); ?>
						</div>
					</form>
					<?php
				} elseif ( 'analytics' === $block ) {
					$this->render_analytics_zone( $summary );
				} else {
					$this->render_store_operations();
				}
			}

			// Recommendation Engine v2 (B6): rendered unconditionally after the
			// state-aware blocks above, not folded into $block_order -- these
			// are merchant-mutation surfaces, not progressive-onboarding
			// dashboard cards, so they don't need the setup/ready/operating
			// reordering that exists for a different purpose. Gated on
			// is_connected only: without a working backend connection there is
			// nothing to list or save.
			if ( $ctx['is_connected'] ) {
				// Final RC closure, Part 6 review finding: computed exactly
				// ONCE here and passed into both render methods as a plain
				// parameter, rather than each independently calling
				// override_enforcement_status() itself (an earlier version
				// of this fix had render_scoring_config() call it directly,
				// which gave that otherwise-pure rendering function a new,
				// untested live-network dependency and broke
				// tests/reco/run_scoring_config_rendered_tests.php's own
				// isolated stub environment, which never modeled
				// AICC_API_Client::get_store_id() because nothing in this
				// function needed it before). Keeps both sections truthful
				// to the same single fetch, with zero new dependency inside
				// either render method itself.
				$override_status = self::override_enforcement_status();
				$this->render_merchant_overrides( $override_status );
				$this->render_scoring_config( $override_status );
				// Stage 1B-R2J closure round: Recommendation Preview re-homed
				// here, immediately after the two controls it previews the
				// effect of (see render_recommendation_preview_card()'s own
				// doc-comment for the full rationale).
				$this->render_recommendation_preview_card();
			}

			// RFC's original PR4a (Dashboard Foundation, 2026-08-13) -- the single new
			// call site this round adds to this file. Renders nothing at
			// all unless AICC_Trend_Intelligence's own feature flag is on
			// (see that class's own render_dashboard_section() doc-comment)
			// -- same invisible-until-enabled convention as every other
			// gate on this page.
			if ( $ctx['is_connected'] ) {
				AICC_Trend_Intelligence::render_dashboard_section();
			}
			?>
			<?php
			/**
			 * Stage 1B-R2L Ask Reco final closure (AR14 review finding --
			 * BLOCKER, correction added by a later K3 review pass):
			 * reco.js's own build() has always looked for
			 * `document.getElementById('aicc-reco-mount')` and fallen back
			 * to `document.body` when it doesn't exist (assets/js/reco.js,
			 * `var mount = document.getElementById('aicc-reco-mount');
			 * (mount || document.body).appendChild(root);`) -- but no
			 * element with this id was ever rendered anywhere in this
			 * file, so the fallback was ALWAYS taken. The entire Ask Reco
			 * panel/launcher subtree has been mounted as a SIBLING of
			 * `.aicc-admin-page`, not a descendant, since the feature
			 * shipped. This broke styling two DIFFERENT ways, not one:
			 *
			 * 1. Descendant-selector matching failure. The Send/שלח
			 *    button's brand gradient comes from
			 *    `.aicc-admin-page .button-primary` (this file, above) --
			 *    an ordinary CSS rule with NO custom-property fallback at
			 *    all, scoped with an ancestor combinator. It simply never
			 *    matched a `.button-primary` element that wasn't a
			 *    descendant of `.aicc-admin-page`, so the button rendered
			 *    as WordPress core's flat default with no gradient rule
			 *    applying whatsoever -- this is what AR14's screenshot
			 *    comparison actually caught, and it is a selector-matching
			 *    bug, not a custom-property one.
			 * 2. Custom-property inheritance failure, separately. reco.css
			 *    ALSO has its own internal `var(--aicc-primary, #2563eb)`-
			 *    style references (evidence <summary>, card eyebrow,
			 *    relation label), which genuinely could not resolve
			 *    `--aicc-primary` (defined only on `.aicc-admin-page`
			 *    itself) while mounted outside it, and fell back to their
			 *    hardcoded literals instead. A later K3 review pass found
			 *    those literals were factually WRONG, not merely stale:
			 *    `#2563eb` is `--aicc-primary-bright`'s real value, while
			 *    `--aicc-primary` itself is `#1e3a8a` -- so this class of
			 *    bug painted a plausible-looking but genuinely incorrect
			 *    color the entire time, silently, with no visibly "broken"
			 *    appearance the way the Send button's flat-default
			 *    rendering had. Those fallbacks have since been removed
			 *    (assets/css/reco.css) now that the mount guarantees real
			 *    inheritance.
			 *
			 * Fixed by actually rendering the mount point reco.js was
			 * always looking for, INSIDE `.aicc-admin-page`, so the whole
			 * Ask Reco subtree becomes a genuine descendant and both the
			 * selector-matching and custom-property-inheritance paths
			 * resolve correctly again.
			 */
			?>
			<div id="aicc-reco-mount"></div>
		</div>
		<?php
	}

	/** True while the page shows the local-features layout of a store without an active plan (or without the acknowledgement): copy that talks about "connecting" adapts. */
	private $aicc_service_inactive = false;

	/** Which status card the local-features page prints above its sections: 'hero', 'lifecycle', 'acknowledge' or ''. The first two already carry the one Connect panel the page may hold. */
	private $aicc_local_header = '';

	/**
	 * The local sections of the page for a store whose plan is not active (never connected, lapsed, or waiting for the acknowledgement): Technical Readiness, the
	 * setup checklist, Store Status, Widget Appearance, Recommendation Display, Tracking, System Health and Advanced Settings (diagnostics) with its Save form,
	 * and the Ask Reco mount. NO request to the AICC services is made: the service-backed sections are replaced by one placeholder.
	 *
	 * @param string $mode 'hero' | 'lifecycle' (their status cards were printed by the caller) | 'acknowledge' (plan active, acknowledgement pending).
	 */
	/**
	 * P47: the views that have no settings cards (the private edition's connect hero and lifecycle page) still carry the "Data & privacy" section, so its anchor
	 * (the setup guide's link, Ask Reco's button) always exists and a merchant can read what is sent before connecting. Static text; no gate, no request.
	 */
	private function render_privacy_section_standalone() {
		echo '<div class="wrap aicc-privacy-standalone"><div class="aicc-settings-shell"><div class="aicc-settings-grid"><div class="aicc-settings-stack">';
		AICC_Consent::render_privacy_panel();
		echo '</div></div></div></div>';
	}

	private function render_local_features_page( $mode ) {
		$this->aicc_service_inactive = true;
		$this->aicc_local_header     = $mode;
		$has_data = AICC_Onboarding::has_observed_activity();
		$ctx      = $this->get_dashboard_context( $has_data );
		$this->render_premium_hero(
			$ctx['is_connected'],
			$ctx['tracking_enabled'],
			$ctx['products_ready'],
			$ctx['widget_ready'],
			$ctx['has_dashboard_data'],
			$ctx['health_score'],
			$ctx['health_label'],
			$ctx['connect_url']
		);
		do_action( 'aicc_dashboard_before_setup_checklist' ); // the setup guide's pointer
		$this->render_setup_checklist( $ctx );
		?>
		<form method="post" action="options.php">
			<?php
			settings_fields( self::OPTION_GROUP );
			$this->render_premium_settings_dashboard( $ctx );
			?>
			<div class="aicc-save-row">
				<?php submit_button( __( 'Save Changes', 'copilt-recommendations-for-woocommerce' ), 'primary aicc-save-btn', 'submit', false ); ?>
			</div>
		</form>
		<?php
		$this->render_service_sections_placeholder( $mode );
		?>
		<div id="aicc-reco-mount"></div>
		<?php
	}

	/** One honest placeholder for everything that shows data the AICC service computes. Prints no figure and makes no request. */
	private function render_service_sections_placeholder( $mode ) {
		?>
		<section class="aicc-settings-card aicc-service-placeholder" id="aicc-operation-catalog" aria-labelledby="aicc-service-placeholder-title">
			<h2 id="aicc-service-placeholder-title" class="aicc-settings-title"><?php esc_html_e( 'Sections that need the Copilt service', 'copilt-recommendations-for-woocommerce' ); ?></h2>
			<p class="aicc-settings-subtitle">
				<?php
				if ( 'acknowledge' === $mode ) {
					esc_html_e( 'These sections stay empty until you confirm what Copilt receives (above). They show figures computed by the Copilt service and make no request until then.', 'copilt-recommendations-for-woocommerce' );
				} else {
					esc_html_e( 'These sections show figures and rules computed by the hosted Copilt service, so they need a connected store with an active plan. Until then they stay empty and nothing is requested. Everything else on this page works without it.', 'copilt-recommendations-for-woocommerce' );
				}
				?>
			</p>
			<ul class="aicc-service-placeholder__list">
				<li><?php esc_html_e( 'Performance and 14-day value report', 'copilt-recommendations-for-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'Merchant insights and catalog quality', 'copilt-recommendations-for-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'Product sync, order history import and data export', 'copilt-recommendations-for-woocommerce' ); ?></li>
				<li><?php esc_html_e( 'Merchant overrides, recommendation strategy and preview', 'copilt-recommendations-for-woocommerce' ); ?></li>
			</ul>
		</section>
		<?php
	}

	private function render_analytics_zone( $summary = null ) {
		// Honest status pill from data we already fetched — never a fake trend.
		$pill = null;
		if ( is_array( $summary ) && 'ok' === ( $summary['status'] ?? '' ) ) {
			$d    = $summary['data'];
			$live = (int) ( $d['orders_count'] ?? 0 ) > 0
				|| (int) ( $d['impressions_count'] ?? 0 ) > 0
				|| (int) ( $d['clicks_count'] ?? 0 ) > 0;
			$pill = $live
				? array( __( 'Live data', 'copilt-recommendations-for-woocommerce' ), 'green' )
				: array( __( 'Waiting for shopper activity', 'copilt-recommendations-for-woocommerce' ), 'amber' );
		}
		?>
		<section class="aicc-perf-zone" id="aicc-analytics" aria-label="<?php esc_attr_e( 'Analytics', 'copilt-recommendations-for-woocommerce' ); ?>">
			<div class="aicc-perf-zone__eyebrow">
				<span class="dashicons dashicons-chart-line aicc-di-14" aria-hidden="true"></span>
				<?php esc_html_e( 'Analytics', 'copilt-recommendations-for-woocommerce' ); ?>
			</div>
			<div class="aicc-perf-zone__titlerow">
				<h2 class="aicc-perf-zone__title"><?php esc_html_e( 'Copilt Performance', 'copilt-recommendations-for-woocommerce' ); ?></h2>
				<?php
				if ( $pill ) {
					$this->render_hero_pill( $pill[0], $pill[1] );
				}
				?>
			</div>
			<?php $this->render_performance_section( $summary ); ?>
			<?php $this->render_consumption_insight( self::compute_consumption_insight() ); ?>
		</section>
		<?php
	}

	/** Production 9: drops every cached Backend answer (dashboard insight, Ask Reco snapshots, Trend job/status ids). */
	public static function purge_backend_derived_caches() {
		foreach ( array( 'aicc_consumption_insight', 'aicc_reco_metrics_snapshot', 'aicc_value_report_metrics_snapshot', 'aicc_reco_catalog_quality_snapshot', 'aicc_reco_momentum_snapshot', 'aicc_reco_insights_snapshot' ) as $key ) {
			delete_transient( $key );
		}
		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) ) {
			// The Trend Intelligence job-id / status transients are per user and 24 hours long: find them by prefix, delete them through the transient API (so an object cache is cleared too).
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_aicc_trend_last_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( (array) $names as $name ) {
				delete_transient( substr( (string) $name, strlen( '_transient_' ) ) );
			}
		}
	}

	/**
	 * Active-Copilt round, "culture of consumption" prototype. A single,
	 * honest, bounded product-affinity insight -- NOT a fixture or invented
	 * number. Deliberately reuses the exact same, already-registered,
	 * already-audited REST route the real storefront widget calls
	 * (GET /aicc/v1/recommendations/{id}, class-aicc-widget.php
	 * register_routes()) via WordPress's own internal REST dispatch
	 * (rest_do_request()) -- this is not a new Backend endpoint, not a new
	 * network call shape, and not a change to recommendation/serving logic
	 * (Technical Freeze territory); it is the Dashboard asking the same
	 * question of the same existing pipeline a shopper's browser already
	 * asks. Tries a small, bounded sample of real popular products and
	 * returns the first one with a real, non-empty recommendation partner;
	 * returns an explicit insufficient-data result (never a fabricated one)
	 * if none of the sample has one yet.
	 */
	/**
	 * Reco round 3 (2026-07-30): made public/static so AICC_Reco's new
	 * insight card (class-aicc-reco.php response_consumption_pattern())
	 * can reuse this EXACT cached computation -- not a second, duplicate
	 * relay probe. Reusing the same 1-hour transient means asking Reco
	 * "what did you learn about my shoppers?" costs nothing extra beyond
	 * what the Dashboard's own Consumption Insight card already computes.
	 */
	public static function compute_consumption_insight() {
		// Production 9: a store that is not commercially connected is served neither the cache nor a live lookup.
		if ( ! AICC_API_Client::is_registered() || ! AICC_Commercial_Gate::merchant_data_reads_allowed() ) {
			return array( 'state' => 'not_connected' );
		}

		// Performance finding, live-measured: without this cache, every
		// single Dashboard page load was dispatching a real recommendations
		// relay request (which itself can make one or two real outbound
		// Backend HTTP calls -- v2 attempt + legacy fallback) -- confirmed
		// via a real TTFB measurement of ~1.1s on this admin page,
		// abnormally high for a page with no network round trip. This
		// content is explicitly "awareness only," not real-time-critical
		// (unlike the storefront widget's own response, which intentionally
		// has NO cache per B9.5 closure round 2 -- that rejection was about
		// never masking a live rollback-flag flip for a shopper; a 1-hour
		// staleness window on an admin-only, secondary insight card carries
		// no such correctness risk), so a bounded transient cache is the
		// correct fix here -- verified after the fact by re-measuring TTFB.
		$cached = get_transient( 'aicc_consumption_insight' );
		if ( false !== $cached ) {
			return $cached;
		}

		$insight = self::compute_consumption_insight_uncached();
		set_transient( 'aicc_consumption_insight', $insight, HOUR_IN_SECONDS );
		return $insight;
	}

	private static function compute_consumption_insight_uncached() {
		$candidates = wc_get_products( array(
			'status'   => 'publish',
			'orderby'  => 'popularity',
			'order'    => 'DESC',
			'limit'    => 5,
			'return'   => 'ids',
		) );

		if ( empty( $candidates ) ) {
			return array( 'state' => 'insufficient_data', 'reason' => 'no_products' );
		}

		// Second independent red-team finding (docs/ux-refinement-audit-
		// 2026-07-29.md §12): each candidate can trigger a real v2 attempt +
		// legacy fallback, each with its own multi-second network timeout in
		// the (frozen, unmodified) relay methods -- worst case, trying all 5
		// candidates could block this admin page load for tens of seconds,
		// precisely when the backend is unhealthy. A hard wall-clock budget
		// bounds the total cost regardless of how slow any individual call
		// is, without touching the frozen serving-logic timeouts themselves.
		// The 1-hour cache (see compute_consumption_insight()) means this
		// worst case can happen at most once per hour, not on every load.
		$budget_start = microtime( true );
		$budget_seconds = 3.0;

		foreach ( $candidates as $product_id ) {
			if ( ( microtime( true ) - $budget_start ) > $budget_seconds ) {
				break;
			}
			$request = new WP_REST_Request( 'GET', '/aicc/v1/recommendations/' . (int) $product_id );
			$request->set_param( 'limit', 1 );
			// Second independent red-team finding (docs/ux-refinement-audit-
			// 2026-07-29.md §12): without this marker, this internal,
			// server-side admin-page probe was indistinguishable from a real
			// shopper's browser hitting the storefront, and could silently
			// satisfy the Widget-Live "storefront verified" signal with zero
			// real traffic. class-aicc-widget.php relay_get_recommendations()
			// checks this exact param name and never treats a request
			// carrying it as verification evidence.
			$request->set_param( '_aicc_internal_probe', true );
			$response = rest_do_request( $request );
			if ( $response->is_error() ) {
				continue;
			}
			$data = $response->get_data();

			// Same two real shapes relay_get_recommendations() itself has to
			// handle (see class-aicc-widget.php) -- a v2-wrapped array with
			// 'products'/'reason', or a bare legacy array of product rows
			// each carrying their own 'recommendation_source'.
			$partner = null;
			$reason  = '';
			if ( isset( $data['products'] ) && ! empty( $data['products'] ) ) {
				$partner = $data['products'][0];
				$reason  = (string) ( $data['reason'] ?? '' );
			} elseif ( ! isset( $data['engine'] ) && is_array( $data ) && ! empty( $data ) ) {
				$partner = $data[0];
				$reason  = (string) ( $partner['recommendation_source'] ?? '' );
			}

			if ( null === $partner || empty( $partner['name'] ) ) {
				continue;
			}

			$anchor_product = wc_get_product( $product_id );
			if ( ! $anchor_product ) {
				continue;
			}

			return array(
				'state'          => 'ok',
				'anchor_name'    => $anchor_product->get_name(),
				'partner_name'   => (string) $partner['name'],
				'reason_code'    => $reason,
			);
		}

		return array( 'state' => 'insufficient_data', 'reason' => 'no_pairs_yet' );
	}

	/**
	 * Renders whatever compute_consumption_insight() returned. Every branch
	 * is an honest, explicit state -- there is no default/fallback copy that
	 * could be mistaken for a real finding. The interpretation text is a
	 * direct, non-fabricated mapping from the real reason code the relay
	 * itself returned (same reason-code vocabulary already documented as
	 * trustworthy in docs/ux-refinement-audit-2026-07-29.md's Backend
	 * findings) -- never an invented confidence, urgency, or revenue claim.
	 */
	/**
	 * Reco round 3 (2026-07-30): extracted to a static helper so
	 * AICC_Reco's insight card uses the EXACT same honest reason-code
	 * phrasing as the Dashboard's own Consumption Insight card -- one
	 * source of truth for this copy, not two that could drift apart.
	 */
	public static function get_consumption_insight_reason_label( $reason_code ) {
		$reason_labels = array(
			'fbt_high_confidence' => __( 'frequently bought together in real past orders', 'copilt-recommendations-for-woocommerce' ),
			'category_fallback'   => __( 'in the same product category', 'copilt-recommendations-for-woocommerce' ),
			'same_category'       => __( 'in the same product category', 'copilt-recommendations-for-woocommerce' ),
			'merchant_pin'        => __( 'manually pinned by you as a related product', 'copilt-recommendations-for-woocommerce' ),
			'woo_cross_sell'      => __( 'set as a WooCommerce cross-sell', 'copilt-recommendations-for-woocommerce' ),
			'woo_upsell'          => __( 'set as a WooCommerce upsell', 'copilt-recommendations-for-woocommerce' ),
			'bestseller'          => __( 'one of your overall bestsellers', 'copilt-recommendations-for-woocommerce' ),
			'recent'              => __( 'one of your most recently added products', 'copilt-recommendations-for-woocommerce' ),
		);
		return $reason_labels[ $reason_code ] ?? __( 'related, per your current catalog data', 'copilt-recommendations-for-woocommerce' );
	}

	private function render_consumption_insight( array $insight ) {
		?>
		<section class="aicc-consumption-insight" aria-label="<?php esc_attr_e( 'Consumption pattern insight (prototype)', 'copilt-recommendations-for-woocommerce' ); ?>">
			<div class="aicc-consumption-insight__eyebrow">
				<span class="dashicons dashicons-groups aicc-di-14" aria-hidden="true"></span>
				<?php
				// Stage 1B-R2J closure round (D7/English-copy reviewer finding,
				// IMPORTANT): "Culture of Consumption" was academic/marketing
				// jargon that didn't signal what the card does, jarring next to
				// plain functional labels elsewhere on the page (AI Analytics,
				// Merchant Insights, Store Operations). Replaced with a literal
				// description of the feature.
				esc_html_e( 'Co-Purchase Discovery - Early Prototype', 'copilt-recommendations-for-woocommerce' );
				?>
			</div>
			<?php if ( 'ok' === $insight['state'] ) : ?>
				<p class="aicc-consumption-insight__question"><?php esc_html_e( 'What do customers discover together?', 'copilt-recommendations-for-woocommerce' ); ?></p>
				<p class="aicc-consumption-insight__body">
					<?php
					printf(
						/* translators: 1: anchor product name, 2: partner product name, 3: real reason the pairing was suggested */
						esc_html__( '"%1$s" and "%2$s" are currently linked as %3$s.', 'copilt-recommendations-for-woocommerce' ),
						'<strong>' . esc_html( $insight['anchor_name'] ) . '</strong>',
						'<strong>' . esc_html( $insight['partner_name'] ) . '</strong>',
						esc_html( self::get_consumption_insight_reason_label( $insight['reason_code'] ) )
					);
					?>
				</p>
				<p class="aicc-consumption-insight__action"><?php esc_html_e( 'Recommended action: no action needed. This is shown for awareness only. Consider featuring both products in the same collection or bundle if this pattern holds over time.', 'copilt-recommendations-for-woocommerce' ); ?></p>
			<?php elseif ( 'not_connected' === $insight['state'] ) : ?>
				<p class="aicc-consumption-insight__body"><?php esc_html_e( 'Connect your store to see consumption-pattern insights here.', 'copilt-recommendations-for-woocommerce' ); ?></p>
			<?php else : ?>
				<p class="aicc-consumption-insight__body"><?php esc_html_e( 'Not enough data yet to show a consumption pattern. This needs at least one product with a real recommendation pairing from your own catalog or order history.', 'copilt-recommendations-for-woocommerce' ); ?></p>
			<?php endif; ?>
			<p class="aicc-consumption-insight__note"><?php esc_html_e( 'Prototype: this card shows one real, live pairing from your actual store data. It does not represent revenue, confidence, or trend data.', 'copilt-recommendations-for-woocommerce' ); ?></p>
		</section>
		<?php
	}

	/**
	 * Setup checklist — a pure renderer. All state (what's done, what
	 * isn't) comes from AICC_Onboarding::get_steps(), which is the actual
	 * onboarding state machine; this method has no completion logic of its
	 * own beyond turning that list into markup.
	 */
	/**
	 * Onboarding card: "Give AICC a head start with your past orders".
	 *
	 * Shown only while the merchant is UNDECIDED (never chose) on a store that is
	 * commercially connected with a synced catalog. "Not now" persists a
	 * declined choice (the card then stays away; Store Operations keeps a quiet
	 * line and the Import Order History action). It has no effect on Technical
	 * Readiness. The buttons are plain <button>s (keyboard operable), the result
	 * is announced through an aria-live status, and the AJAX actions behind them
	 * (admin-historical-backfill.js) are nonce + capability protected.
	 */
	private function render_import_optin_card() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! AICC_Historical_Backfill::should_offer_import() ) {
			return;
		}
		if ( AICC_Historical_Backfill::CHOICE_UNDECIDED !== AICC_Historical_Backfill::get_choice()['choice'] ) {
			return; // declined: the low-key Store Operations line handles it, never a second prompt here.
		}
		?>
		<section class="aicc-import-optin" id="aicc-import-optin" role="region" aria-labelledby="aicc-import-optin-title" aria-describedby="aicc-import-optin-body">
			<h2 class="aicc-import-optin__title" id="aicc-import-optin-title"><?php esc_html_e( 'Give Copilt a head start with your past orders', 'copilt-recommendations-for-woocommerce' ); ?></h2>
			<p class="aicc-import-optin__body" id="aicc-import-optin-body"><?php esc_html_e( 'Import up to 24 months of WooCommerce order history so Copilt can learn existing product relationships. This is optional. If you skip it, Copilt can start with catalog fallbacks and learn from new orders going forward.', 'copilt-recommendations-for-woocommerce' ); ?></p>
			<div class="aicc-import-optin__actions">
				<button type="button" class="button button-primary" id="aicc-import-optin-start"><?php esc_html_e( 'Import order history', 'copilt-recommendations-for-woocommerce' ); ?></button>
				<button type="button" class="button button-secondary" id="aicc-import-optin-decline"><?php esc_html_e( 'Not now', 'copilt-recommendations-for-woocommerce' ); ?></button>
			</div>
			<div class="aicc-import-optin__progress" id="aicc-import-optin-progress" hidden></div>
			<p class="aicc-import-optin__status" id="aicc-import-optin-status" role="status" aria-live="polite" tabindex="-1"></p>
		</section>
		<?php
	}

	private function render_setup_checklist( $ctx ) {
		$steps = AICC_Onboarding::get_steps(
			$ctx['is_connected'],
			$ctx['tracking_enabled'],
			$ctx['widget_verified_for_score'],
			$ctx['connect_url']
		);

		$done_count = 0;
		$next_index = -1;
		foreach ( $steps as $i => $step ) {
			if ( $step['done'] ) {
				$done_count++;
			} elseif ( -1 === $next_index ) {
				$next_index = $i;
			}
		}
		$all_done = $done_count === count( $steps );
		?>
		<section class="aicc-setup-guide" aria-label="<?php esc_attr_e( 'Getting Started', 'copilt-recommendations-for-woocommerce' ); ?>">
			<div class="aicc-setup-guide__head">
				<h2 class="aicc-setup-guide__title"><?php esc_html_e( 'Getting Started', 'copilt-recommendations-for-woocommerce' ); ?></h2>
				<span class="aicc-setup-guide__progress">
					<?php
					echo esc_html( sprintf(
						/* translators: 1: completed steps, 2: total steps */
						__( '%1$d of %2$d steps complete', 'copilt-recommendations-for-woocommerce' ),
						$done_count,
						count( $steps )
					) );
					?>
				</span>
			</div>
			<?php if ( $all_done ) : ?>
				<p class="aicc-setup-guide__ready">✓ <?php esc_html_e( 'Copilt is ready', 'copilt-recommendations-for-woocommerce' ); ?></p>
			<?php endif; ?>
			<ol class="aicc-setup-steps">
				<?php foreach ( $steps as $i => $step ) : ?>
					<?php $mode = $step['done'] ? 'done' : ( $i === $next_index ? 'next' : 'todo' ); ?>
					<li class="aicc-setup-step aicc-setup-step--<?php echo esc_attr( $mode ); ?>">
						<span class="aicc-setup-step__mark" aria-hidden="true">
							<?php echo $step['done'] ? '<span class="dashicons dashicons-yes"></span>' : esc_html( $i + 1 ); ?>
						</span>
						<span class="aicc-setup-step__body">
							<span class="aicc-setup-step__label"><?php echo esc_html( $step['label'] ); ?></span>
							<span class="aicc-setup-step__hint"><?php echo esc_html( $step['hint'] ); ?></span>
						</span>
						<?php if ( $step['done'] ) : ?>
							<span class="aicc-setup-step__status"><?php esc_html_e( 'Done', 'copilt-recommendations-for-woocommerce' ); ?></span>
						<?php elseif ( $step['link'] && $step['cta'] ) : ?>
							<a class="aicc-setup-step__link<?php echo 'next' === $mode ? ' aicc-setup-step__link--primary' : ''; ?>" href="<?php echo esc_url( $step['link'] ); ?>"><?php echo esc_html( $step['cta'] ); ?></a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ol>
			<?php if ( $all_done ) : ?>
				<div class="aicc-setup-guide__next" aria-label="<?php esc_attr_e( 'What happens next', 'copilt-recommendations-for-woocommerce' ); ?>">
					<h3><?php esc_html_e( 'What happens next', 'copilt-recommendations-for-woocommerce' ); ?></h3>
					<?php if ( ! empty( $ctx['has_dashboard_data'] ) ) : ?>
						<?php
						// CP2A-10 (item 7): if the store already has relevant
						// shopper/order activity, say so honestly instead of
						// a generic "waiting" message that would be false --
						// requirement's own "use the real next state rather
						// than displaying a waiting message."
						?>
						<p><?php esc_html_e( 'Copilt is live and already seeing shopper activity. Insights and attribution continue to update automatically as shoppers interact with your store.', 'copilt-recommendations-for-woocommerce' ); ?></p>
					<?php else : ?>
						<p><strong><?php esc_html_e( 'Waiting for shopper activity', 'copilt-recommendations-for-woocommerce' ); ?></strong></p>
						<p><?php esc_html_e( 'Copilt is live. Insights and attribution will appear automatically as shoppers interact with your store. No action is required.', 'copilt-recommendations-for-woocommerce' ); ?></p>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	private function render_store_operations() {
		?>
			<section class="aicc-operations" id="aicc-store-operations" aria-label="<?php esc_attr_e( 'Store Operations', 'copilt-recommendations-for-woocommerce' ); ?>">
				<?php
				/**
				 * K2 review finding (IMPORTANT): the "Merchant Controls"
				 * eyebrow was meant as a grouping cue tying this section to
				 * Recommendation Preview/Merchant Overrides/Recommendation
				 * Strategy -- but this section is never actually adjacent
				 * to those three in either dashboard state ($block_order),
				 * and it already has its own clear <h2> title immediately
				 * below. A grouping cue that doesn't survive the layout it
				 * claims to describe actively misleads rather than
				 * clarifying; removed here (kept on the three sections
				 * that genuinely do sit together).
				 */
				?>
				<div class="aicc-operations__head">
					<span class="aicc-operations__icon"><span class="dashicons dashicons-admin-tools"></span></span>
					<div>
						<h2 class="aicc-operations__title"><?php esc_html_e( 'Store Operations', 'copilt-recommendations-for-woocommerce' ); ?></h2>
						<?php
						// Stage 1B-R2J closure round: "...and preview what shoppers
						// will see" removed -- Recommendation Preview moved out of
						// this section (see render_recommendation_preview_card()),
						// so this copy would otherwise describe something no longer
						// here, right underneath the heading.
						?>
						<?php
						/**
						 * Product Data Export Final Product/Data
						 * Verification round (DX6 review finding): this
						 * subtitle still described only the Maintenance
						 * grid's original 3 tools, with no mention of the
						 * "Data & Reports" subsection now living in this
						 * same section -- a merchant skimming it wouldn't
						 * expect an export feature to be here.
						 */
						?>
						<p class="aicc-operations__subtitle"><?php esc_html_e( 'Manage product sync, metrics, recommendation pairs, and data exports.', 'copilt-recommendations-for-woocommerce' ); ?></p>
					</div>
				</div>

				<?php
				$recalc_url = wp_nonce_url(
					admin_url( 'admin.php?page=' . self::MENU_SLUG . '&aicc_action=' . self::ATTRIBUTION_ACTION ),
					self::ATTRIBUTION_NONCE_ACTION,
					'aicc_nonce'
				);
				$pairs_url = wp_nonce_url(
					admin_url( 'admin.php?page=' . self::MENU_SLUG . '&aicc_action=' . self::PRODUCT_PAIRS_ACTION ),
					self::PRODUCT_PAIRS_NONCE_ACTION,
					'aicc_nonce'
				);
				$product_count = self::get_local_product_count();
				$product_status = $product_count > 0
					? self::catalog_products_label( $product_count )
					: __( 'Products not synced yet', 'copilt-recommendations-for-woocommerce' );

				// Owner Acceptance blocker (8992): a store with no products,
				// and a sync that gave up after repeated real failures, are
				// each a STABLE, explained state -- never "Failed", never a
				// retry loop. Driven by the server-side sync state so a
				// reload always agrees with the truth.
				$catalog_state  = AICC_Sync_State::catalog_state();
				$catalog_notice = '';
				if ( 'empty' === $catalog_state ) {
					$product_status = __( 'No products found yet', 'copilt-recommendations-for-woocommerce' );
					$catalog_notice = __( "Copilt is connected and ready to sync, but this store doesn't have any products yet. Add and publish your first product and we'll continue automatically. Nothing is broken and there is nothing you need to click.", 'copilt-recommendations-for-woocommerce' );
				} elseif ( 'needs_attention' === $catalog_state ) {
					$product_status = __( 'Sync needs attention', 'copilt-recommendations-for-woocommerce' );
					$catalog_notice = __( "Copilt couldn't finish syncing your products after several automatic attempts. Nothing is lost: use Retry Sync Products when you're ready.", 'copilt-recommendations-for-woocommerce' );
				} elseif ( 'syncing' === $catalog_state ) {
					$product_status = __( 'Syncing your products…', 'copilt-recommendations-for-woocommerce' );
				}
				?>

				<div class="aicc-operations-grid">
					<article class="aicc-operation-card aicc-operation-card--primary aicc-operation-card--wide" id="aicc-operation-catalog">
						<div class="aicc-operation-card__head">
							<span class="aicc-operation-card__icon"><span class="dashicons dashicons-archive"></span></span>
							<div>
								<h3 class="aicc-operation-card__title"><?php esc_html_e( 'Product Catalog', 'copilt-recommendations-for-woocommerce' ); ?></h3>
								<p class="aicc-operation-card__desc"><?php esc_html_e( 'Keep your WooCommerce products updated in Copilt.', 'copilt-recommendations-for-woocommerce' ); ?></p>
							</div>
						</div>
						<div class="aicc-operation-card__status"><?php echo esc_html( $product_status ); ?></div>
						<?php if ( '' !== $catalog_notice ) : ?>
							<p class="aicc-operation-card__notice" id="aicc-catalog-notice" role="status"><?php echo esc_html( $catalog_notice ); ?></p>
						<?php endif; ?>
						<div class="aicc-operation-card__actions">
							<button type="button" id="aicc-sync-btn" class="button button-primary aicc-op-btn"
								<?php if ( ! AICC_API_Client::is_registered() ) { echo 'disabled title="' . esc_attr__( 'Connect Store before syncing.', 'copilt-recommendations-for-woocommerce' ) . '"'; } ?>>
								<?php 'needs_attention' === $catalog_state ? esc_html_e( 'Retry Sync Products', 'copilt-recommendations-for-woocommerce' ) : esc_html_e( 'Sync Products', 'copilt-recommendations-for-woocommerce' ); ?>
							</button>
						</div>
						<span id="aicc-sync-status" class="aicc-sync-status"></span>
					</article>

					<?php
					/**
					 * Stage 5 (Historical Order Backfill): order ingestion is
					 * otherwise event-driven only (the three checkout/status-
					 * change hooks in class-aicc-orders.php) -- Product Sync
					 * above never backfills ORDER history, only the current
					 * catalog. A store's pre-existing orders (placed before
					 * this plugin was ever installed) are invisible to the
					 * recommendation engine until a merchant explicitly runs
					 * this. Manual start only, same as Product Catalog above
					 * -- installing/updating this plugin never starts an
					 * import silently.
					 *
					 * "Historical Learning Coverage" is deliberately a
					 * SEPARATE, plainly-labeled fact from Technical Readiness
					 * elsewhere on this page -- a store that has never run
					 * this must never read as more "ready" than it is.
					 */
					$backfill_state = AICC_Historical_Backfill::get_public_state();
					$backfill_status = $backfill_state['status'];
					$backfill_catalog_synced = AICC_Onboarding::has_synced_catalog();
					$backfill_button_label = __( 'Import Order History', 'copilt-recommendations-for-woocommerce' );
					if ( 'running' === $backfill_status ) {
						$backfill_button_label = __( 'Importing…', 'copilt-recommendations-for-woocommerce' );
					} elseif ( 'completed' === $backfill_status ) {
						$backfill_button_label = __( 'Re-import Order History', 'copilt-recommendations-for-woocommerce' );
					} elseif ( 'failed' === $backfill_status || 'cancelled' === $backfill_status ) {
						$backfill_button_label = __( 'Retry Import', 'copilt-recommendations-for-woocommerce' );
					}

					/**
					 * Independent adversarial review (Reviewer G, UX) found
					 * this status span was rendered permanently empty by
					 * PHP -- a merchant who left the page mid-import and
					 * returned later (the exact workflow this feature's own
					 * "safe to leave" design promises) saw no persistent
					 * record of a completed/failed/cancelled run's real
					 * outcome, only whatever the button label implied.
					 * Rendered here now so page load itself always shows
					 * the true last-known state, before any JS polling
					 * even has a chance to run. Deliberately never echoes
					 * `last_error` raw (a separate review finding) -- only
					 * a fixed, translated, merchant-safe message.
					 */
					$backfill_status_text  = '';
					$backfill_status_color = '';
					if ( 'running' === $backfill_status ) {
						/**
						 * Operator-found gap: 'running' was the one status
						 * this block never rendered anything for -- a
						 * merchant who refreshed mid-import saw a blank
						 * status span until JS's own poll() call landed.
						 * Rendered here too now, same reasoning as the
						 * other terminal states above: page load itself
						 * should always show the true current state,
						 * before any JS polling even has a chance to run.
						 * Reuses the exact same translated `progress`
						 * string JS's own renderRunning() uses, so this and
						 * the live JS-driven view never say different
						 * things for the same numbers. Deliberately
						 * str_replace(), NOT sprintf() -- this string's own
						 * translators comment (see the `progress` entry in
						 * class-aicc-historical-backfill.php) already
						 * documents it as JS-fmt()-only, with a literal,
						 * un-escaped trailing `%` that is NOT valid
						 * sprintf() syntax: PHP 8's sprintf() throws
						 * ValueError: Unknown format specifier ")" on
						 * `(%3$s%)` (a bare `%` immediately followed by a
						 * non-specifier character). str_replace() has no
						 * such format-string parsing at all, so the same
						 * literal-`%`-preserving string is safe to reuse
						 * here without a second, PHP-only copy that a
						 * translator would have to keep in sync by hand.
						 *
						 * The background-safe-to-leave reassurance is
						 * appended into this SAME span (not a separate
						 * outer helper `<p>`, unlike the completed/failed/
						 * cancelled states below) deliberately -- JS's own
						 * renderRunning() also injects it inside this same
						 * `#aicc-backfill-status` element, wholesale-
						 * replacing its contents on every poll. Rendering
						 * it a second time in a separate, JS-untouched
						 * outer element would show the same reassurance
						 * TWICE simultaneously the moment poll() lands
						 * after a refresh-while-running.
						 */
						$backfill_status_text = str_replace(
							array( '%1$s', '%2$s', '%3$s' ),
							array(
								number_format_i18n( (int) $backfill_state['processed'] ),
								number_format_i18n( (int) $backfill_state['discovered'] ),
								number_format_i18n( (int) $backfill_state['percent'] ),
							),
							/* translators: 1: orders imported so far, 2: total orders, 3: percent complete */ __( 'Importing orders: %1$s / %2$s (%3$s%)', 'copilt-recommendations-for-woocommerce' )
						) . ' ' . __( "This can take a while, especially for stores with a large order history. It's safe to leave this page. The import keeps running in the background.", 'copilt-recommendations-for-woocommerce' );
					} elseif ( 'completed' === $backfill_status ) {
						$backfill_status_text = sprintf(
							/* translators: 1: succeeded count, 2: failed count */
							__( 'Import complete. %1$s orders imported, %2$s failed.', 'copilt-recommendations-for-woocommerce' ),
							number_format_i18n( (int) $backfill_state['succeeded'] ),
							number_format_i18n( (int) $backfill_state['failed'] )
						);
						$backfill_status_color = $backfill_state['failed'] > 0 ? '#b45309' : '#059669';
					} elseif ( 'failed' === $backfill_status ) {
						$backfill_status_text  = AICC_Historical_Backfill::status_message( $backfill_state );
						$backfill_status_color = '#b45309'; // Needs attention, not an error: amber.
					} elseif ( 'cancelled' === $backfill_status ) {
						$backfill_status_text = AICC_Historical_Backfill::status_message( $backfill_state );
					}
					?>
					<article class="aicc-operation-card aicc-operation-card--primary aicc-operation-card--wide" id="aicc-operation-backfill">
						<div class="aicc-operation-card__head">
							<span class="aicc-operation-card__icon"><span class="dashicons dashicons-backup"></span></span>
							<div>
								<h3 class="aicc-operation-card__title"><?php esc_html_e( 'Order History', 'copilt-recommendations-for-woocommerce' ); ?></h3>
								<?php
								/**
								 * Reviewer G (UX) finding: the previous copy
								 * said "full purchase history," but the
								 * scan window is a fixed 24 months -- a
								 * merchant with an older store would
								 * reasonably read "full" as literal. Now
								 * states the real window plainly, and adds
								 * the "safe to leave" reassurance this
								 * feature's own design was always meant to
								 * convey but never actually said anywhere
								 * in the UI.
								 */
								?>
								<p class="aicc-operation-card__desc"><?php esc_html_e( 'Import your orders from the last 24 months so recommendations learn from your purchase history, not just new orders. This can take a while for large stores. It keeps running in the background, so it\'s safe to leave this page.', 'copilt-recommendations-for-woocommerce' ); ?></p>
							</div>
						</div>
						<div class="aicc-operation-card__status" id="aicc-backfill-coverage">
							<?php if ( AICC_Historical_Backfill::has_completed_backfill() ) : ?>
								<?php esc_html_e( 'Historical Learning Coverage: Complete', 'copilt-recommendations-for-woocommerce' ); ?>
							<?php else : ?>
								<?php esc_html_e( 'Historical Learning Coverage: Not started', 'copilt-recommendations-for-woocommerce' ); ?>
							<?php endif; ?>
						</div>
						<div class="aicc-operation-card__actions">
							<button type="button" id="aicc-backfill-btn" class="button button-primary aicc-op-btn"
								data-running="<?php echo esc_attr( 'running' === $backfill_status ? '1' : '0' ); ?>"
								<?php
								if ( ! AICC_API_Client::is_registered() ) {
									echo 'disabled title="' . esc_attr__( 'Connect Store before importing order history.', 'copilt-recommendations-for-woocommerce' ) . '"';
								} elseif ( ! $backfill_catalog_synced ) {
									echo 'disabled title="' . esc_attr__( 'Sync your products first, then import order history.', 'copilt-recommendations-for-woocommerce' ) . '"';
								}
								?>>
								<?php echo esc_html( $backfill_button_label ); ?>
							</button>
							<?php /* Always in the DOM (hidden unless a run is in progress) so the Cancel action also appears when the import is started from this page or the Dashboard card without a reload. */ ?>
							<button type="button" id="aicc-backfill-cancel-btn" class="button button-secondary aicc-op-btn aicc-op-btn--secondary<?php echo 'running' === $backfill_status ? '' : ' aicc-is-hidden'; ?>">
								<?php esc_html_e( 'Cancel', 'copilt-recommendations-for-woocommerce' ); ?>
							</button>
						</div>
						<?php
						/**
						 * Operator-found finding: this block used to render
						 * BEFORE the status span below, so a completed run
						 * read "Re-running checks every order again... /
						 * Import complete." -- the calm reassurance about a
						 * FUTURE optional re-run landed visually ahead of,
						 * and in the same breath as, the definitive current
						 * state, and "Re-running" (present tense) reads as
						 * an active operation. A real refresh-after-complete
						 * was confirmed (Plugin state, Action Scheduler
						 * actions table, and Backend request log all show
						 * nothing happens on refresh) to trigger no new
						 * work -- this was a copy/ordering problem only.
						 * Status span now renders FIRST so the current state
						 * is always read before any optional-next-action
						 * copy; the reassurance text no longer opens with a
						 * present-tense verb, and never names either button
						 * label verbatim so it reads correctly next to both
						 * "Re-import Order History" and "Retry Import".
						 */
						?>
						<span id="aicc-backfill-status" class="aicc-sync-status" <?php if ( $backfill_status_color ) { echo 'style="color:' . esc_attr( $backfill_status_color ) . '"'; } ?>><?php echo esc_html( $backfill_status_text ); ?></span>
						<?php if ( ! AICC_API_Client::is_registered() ) : ?>
							<p class="aicc-op-helper"><?php esc_html_e( 'Connect Store before importing order history.', 'copilt-recommendations-for-woocommerce' ); ?></p>
						<?php elseif ( ! $backfill_catalog_synced ) : ?>
							<p class="aicc-op-helper"><?php esc_html_e( 'Sync your products first, then import order history.', 'copilt-recommendations-for-woocommerce' ); ?></p>
						<?php elseif ( 'cancelled' === $backfill_status && 'cancelled' === ( AICC_Historical_Backfill::get_choice()['source'] ?? '' ) && AICC_Historical_Backfill::CHOICE_DECLINED === AICC_Historical_Backfill::get_choice()['choice'] ) : ?>
							<p class="aicc-op-helper"><?php esc_html_e( "You canceled this import, so Copilt won't restart it on its own. Choose Retry Import whenever you want to import again; orders you've already imported won't be duplicated.", 'copilt-recommendations-for-woocommerce' ); ?></p>
						<?php elseif ( in_array( $backfill_status, array( 'completed', 'failed', 'cancelled' ), true ) ) : ?>
							<p class="aicc-op-helper"><?php esc_html_e( "Need to run this again? It's safe: orders you've already imported won't be duplicated.", 'copilt-recommendations-for-woocommerce' ); ?></p>
						<?php elseif ( AICC_Historical_Backfill::CHOICE_DECLINED === AICC_Historical_Backfill::get_choice()['choice'] ) : ?>
							<p class="aicc-op-helper"><?php esc_html_e( 'You chose not to import past orders for now. You can import up to 24 months of order history at any time.', 'copilt-recommendations-for-woocommerce' ); ?></p>
						<?php elseif ( ! AICC_Historical_Backfill::is_opted_in() ) : ?>
							<p class="aicc-op-helper"><?php esc_html_e( 'Optional: import up to 24 months of order history so Copilt can learn existing product relationships.', 'copilt-recommendations-for-woocommerce' ); ?></p>
						<?php endif; ?>
					</article>
				</div>

				<div class="aicc-ops-subhead">
					<h3 class="aicc-ops-subhead__title"><?php esc_html_e( 'Maintenance', 'copilt-recommendations-for-woocommerce' ); ?></h3>
					<p class="aicc-ops-subhead__hint"><?php esc_html_e( 'Occasional tools - useful after large imports or big catalog changes.', 'copilt-recommendations-for-woocommerce' ); ?></p>
				</div>

				<div class="aicc-operations-grid aicc-operations-grid--maintenance">
					<article class="aicc-operation-card aicc-operation-card--maintenance">
						<div class="aicc-operation-card__head">
							<span class="aicc-operation-card__icon"><span class="dashicons dashicons-chart-area"></span></span>
							<div>
								<h3 class="aicc-operation-card__title"><?php esc_html_e( 'Metrics', 'copilt-recommendations-for-woocommerce' ); ?></h3>
								<p class="aicc-operation-card__desc"><?php esc_html_e( 'Refresh associated revenue, associated orders, and associated revenue share.', 'copilt-recommendations-for-woocommerce' ); ?></p>
							</div>
						</div>
						<div class="aicc-operation-card__actions">
							<a href="<?php echo esc_url( $recalc_url ); ?>" class="button button-secondary aicc-op-btn aicc-op-btn--secondary">
								<?php esc_html_e( 'Refresh Metrics', 'copilt-recommendations-for-woocommerce' ); ?>
							</a>
						</div>
					</article>

					<article class="aicc-operation-card aicc-operation-card--maintenance">
						<div class="aicc-operation-card__head">
							<span class="aicc-operation-card__icon"><span class="dashicons dashicons-networking"></span></span>
							<div>
								<h3 class="aicc-operation-card__title"><?php esc_html_e( 'Product Relationships', 'copilt-recommendations-for-woocommerce' ); ?></h3>
								<p class="aicc-operation-card__desc"><?php esc_html_e( 'Rebuild Frequently Bought Together product pair counts from synced orders.', 'copilt-recommendations-for-woocommerce' ); ?></p>
							</div>
						</div>
						<div class="aicc-operation-card__actions">
							<a href="<?php echo esc_url( $pairs_url ); ?>" class="button button-secondary aicc-op-btn aicc-op-btn--secondary">
								<?php esc_html_e( 'Rebuild Product Pairs', 'copilt-recommendations-for-woocommerce' ); ?>
							</a>
						</div>
					</article>

				</div>

				<?php
				/**
				 * Product Data Export Final Product/Data Verification round
				 * (supersedes Stage 1B-R2K Phase D13-D15's placement) --
				 * Product Data Export moved OUT of the 2-column Maintenance
				 * grid, where, as its 3rd item, it always left the row's
				 * other column visibly empty (confirmed live at every
				 * reviewed breakpoint -- not a one-off rendering glitch).
				 *
				 * Re-evaluated placement using merchant intent, not
				 * implementation convenience: AI Metrics/Product
				 * Relationships are both "make THIS plugin's own numbers
				 * fresher" maintenance actions a merchant reaches for to fix
				 * internal state. Product Data Export is a different kind of
				 * action entirely -- a merchant reaching for it wants a
				 * REPORT to open in Excel/Sheets/BI outside the plugin. It
				 * is technically similar to the two Maintenance actions
				 * (bounded, read-only, manage_woocommerce-gated, no
				 * continuous data of its own), which is exactly why it was
				 * grouped with them originally -- but implementation
				 * similarity is not merchant intent. Kept out of the
				 * Analytics zone too (that zone is reserved for AT-A-GLANCE
				 * READ surfaces -- Merchant Insights, Momentum -- and an
				 * export button is an action, not a metric). Given its own
				 * "Data & Reports" subsection, full-width, directly below
				 * Maintenance -- fixes the orphaned grid column and gives
				 * the export its own correctly-scoped identity in one move.
				 */
				?>
				<div class="aicc-ops-subhead">
					<h3 class="aicc-ops-subhead__title"><?php esc_html_e( 'Data & Reports', 'copilt-recommendations-for-woocommerce' ); ?></h3>
					<p class="aicc-ops-subhead__hint"><?php esc_html_e( 'Export product performance data to analyze outside Copilt.', 'copilt-recommendations-for-woocommerce' ); ?></p>
				</div>

				<article class="aicc-operation-card aicc-operation-card--wide aicc-export-card" id="aicc-operation-export">
					<div class="aicc-export-card__body">
						<div class="aicc-export-card__intro">
							<span class="aicc-operation-card__icon" aria-hidden="true"><span class="dashicons dashicons-media-spreadsheet"></span></span>
							<div>
								<h3 class="aicc-operation-card__title"><?php esc_html_e( 'Product Data Export', 'copilt-recommendations-for-woocommerce' ); ?></h3>
								<p class="aicc-operation-card__desc"><?php esc_html_e( 'Download a CSV of sales and recommendation performance for every product in your catalog.', 'copilt-recommendations-for-woocommerce' ); ?></p>
								<?php
								/**
								 * Product Data Export Final Product/Data
								 * Verification round, Section 13 (export UX
								 * copy): plainly states the three facts a
								 * merchant needs before opening the file --
								 * one row per product, the selected period
								 * applies only to sales/recommendation
								 * columns, and catalog columns (price/stock)
								 * are always the CURRENT value, not
								 * historical-as-of-the-period. Deliberately
								 * NOT a full metric-definition glossary --
								 * that stays in documentation, per the
								 * operator's own explicit instruction not to
								 * overload this card.
								 */
								?>
								<p class="aicc-export-card__note"><?php esc_html_e( 'One row per product. Sales and recommendation columns cover the period below; products with no recent activity are still included. Price and stock always reflect today\'s catalog, not the selected period.', 'copilt-recommendations-for-woocommerce' ); ?></p>
							</div>
						</div>
						<?php
						/**
						 * DX13 review finding: this card's only gate used
						 * to be is_registered(), and the "N products" count
						 * beside the button was always
						 * self::get_local_product_count() (WordPress's own
						 * wp_count_posts('product')->publish) -- a store's
						 * LOCAL catalog size, not what the Backend's
						 * products table (what the export query actually
						 * reads from) contains. A merchant who just
						 * connected their store but has never clicked "Sync
						 * Products" would see a real, nonzero, misleading
						 * count next to an enabled Export button, then
						 * download a CSV with zero or near-zero data rows
						 * -- nothing crashes, but the number shown promises
						 * data the export cannot yet produce. Gated on
						 * AICC_Onboarding::has_synced_catalog() (the
						 * codebase's own existing, already-correct source
						 * of truth for "has a real sync actually
						 * completed," also used by the Getting Started
						 * checklist) in addition to is_registered(),
						 * reusing the exact same "explain what's missing,
						 * don't show a misleading control" pattern this
						 * card already used for the not-registered case.
						 */
						?>
						<?php if ( ! AICC_API_Client::is_registered() ) : ?>
							<p class="aicc-op-helper"><?php esc_html_e( 'Connect your store before exporting product data.', 'copilt-recommendations-for-woocommerce' ); ?></p>
						<?php elseif ( ! AICC_Onboarding::has_synced_catalog() ) : ?>
							<p class="aicc-op-helper"><?php esc_html_e( 'Sync your products before exporting product data.', 'copilt-recommendations-for-woocommerce' ); ?></p>
						<?php else : ?>
							<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="aicc-export-card__controls" id="aicc-export-form">
								<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>">
								<input type="hidden" name="aicc_action" value="<?php echo esc_attr( self::EXPORT_PRODUCTS_CSV_ACTION ); ?>">
								<?php
								// K1 review finding (IMPORTANT): a real, honest
								// sub-second export used to leave the button
								// disabled and reading "Exporting…" for a full
								// 65 seconds regardless -- see admin-sync.js's
								// own comment for the full fix. This field is
								// populated with a fresh random token by JS on
								// every submit; run_export_products_csv() below
								// echoes it back in a short-lived cookie the
								// instant the CSV response actually starts
								// streaming, which the JS polls for.
								?>
								<input type="hidden" name="aicc_export_download_token" id="aicc-export-download-token" value="">
								<?php wp_nonce_field( self::EXPORT_PRODUCTS_CSV_NONCE_ACTION, 'aicc_nonce' ); ?>
								<div class="aicc-export-card__field">
									<label for="aicc-export-days"><?php esc_html_e( 'Date range', 'copilt-recommendations-for-woocommerce' ); ?></label>
									<select id="aicc-export-days" name="aicc_days">
										<option value="7"><?php esc_html_e( 'Last 7 days', 'copilt-recommendations-for-woocommerce' ); ?></option>
										<option value="30" selected="selected"><?php esc_html_e( 'Last 30 days', 'copilt-recommendations-for-woocommerce' ); ?></option>
										<option value="90"><?php esc_html_e( 'Last 90 days', 'copilt-recommendations-for-woocommerce' ); ?></option>
									</select>
								</div>
								<span class="aicc-export-card__count">
									<?php
									/**
									 * DX9 review finding: a bare __() (no
									 * plural form) rendered "1 products"
									 * for a 1-product catalog -- jarring in
									 * English, a real grammatical error in
									 * Hebrew (no equivalent tolerance for a
									 * mismatched number/noun pairing).
									 *
									 * K1 review finding (IMPORTANT): $product_count
									 * is WordPress's own local published-product
									 * count (get_local_product_count()), NOT the
									 * count of products the export CSV actually
									 * reads (the Backend's last-synced catalog
									 * snapshot). The `has_synced_catalog()` check
									 * above only gates on "has a sync ever
									 * completed," not "does this number match
									 * what's currently synced" -- a merchant who
									 * syncs 30 products then bulk-imports 500 more
									 * (with no sync since) would see "530 products"
									 * here while the export still contains 30 rows.
									 * Naming this explicitly as the WooCommerce
									 * catalog count (rather than implying it's the
									 * export's row count) avoids that overclaim
									 * without requiring new Backend plumbing to
									 * expose the Backend's own last-synced count.
									 */
									echo esc_html(
										sprintf(
											/* translators: %s: number of products currently in the store's WooCommerce catalog */
											_n( '%s product in your WooCommerce catalog', '%s products in your WooCommerce catalog', $product_count, 'copilt-recommendations-for-woocommerce' ),
											number_format_i18n( $product_count )
										)
									);
									?>
								</span>
								<button type="submit" class="button button-secondary aicc-op-btn aicc-op-btn--secondary" id="aicc-export-btn">
									<?php esc_html_e( 'Export product data', 'copilt-recommendations-for-woocommerce' ); ?>
								</button>
								<?php
								/**
								 * DX10 review finding: the button's own
								 * visible text swaps to "Exporting…" on
								 * submit (admin-sync.js), but a button's
								 * own text-content change is not reliably
								 * announced by screen readers, and this
								 * page already has an established pattern
								 * for exactly this (see #aicc-override-summary,
								 * #aicc-scoring-summary-text) that this
								 * card simply didn't reuse. WordPress core's
								 * own .screen-reader-text class keeps this
								 * visually invisible without affecting the
								 * card's compact layout.
								 */
								?>
								<p id="aicc-export-status" class="screen-reader-text" aria-live="polite"></p>
							</form>
						<?php endif; ?>
					</div>
				</article>
			</section>
		<?php
	}

	/**
	 * Stage 1B-R2J closure round -- extracted verbatim out of
	 * render_store_operations()'s grid (real IA finding, independently
	 * flagged by the D1/Information-architecture reviewer): Recommendation
	 * Preview's entire purpose is showing the effect of Merchant Overrides /
	 * Recommendation Strategy changes, but it used to render in Store
	 * Operations, separated from those controls by two whole page sections.
	 * Now called directly after render_scoring_config() (see render_page()),
	 * immediately adjacent to the controls it previews. Purely a location
	 * change -- the markup, ids (#aicc-rec-product, #aicc-rec-preview-btn,
	 * #aicc-rec-results), and JS wiring (assets/js/admin-sync.js, confirmed
	 * ID-selector-based with no DOM-position dependency) are unchanged, so
	 * this card still needs a working store connection the exact same way it
	 * always did.
	 */
	private function render_recommendation_preview_card() {
		?>
			<section class="aicc-settings-card" id="aicc-operation-preview-section" aria-label="<?php esc_attr_e( 'Recommendation Preview', 'copilt-recommendations-for-woocommerce' ); ?>">
				<div class="aicc-zone-eyebrow">
					<?php
					/**
					 * K2 review finding (IMPORTANT): "Merchant Controls" is
					 * factually wrong here -- this card is read-only (it
					 * previews the effect of controls set elsewhere, it
					 * never mutates anything itself), so the eyebrow used
					 * to claim the opposite of what the card actually does.
					 * "Verify" plus an eye icon matches its real purpose:
					 * confirm the effect of a change just made above.
					 */
					?>
					<span class="dashicons dashicons-visibility aicc-di-14" aria-hidden="true"></span>
					<?php esc_html_e( 'Verify', 'copilt-recommendations-for-woocommerce' ); ?>
				</div>
				<h2 class="aicc-settings-title"><?php esc_html_e( 'Recommendation Preview', 'copilt-recommendations-for-woocommerce' ); ?></h2>
				<p class="aicc-settings-subtitle"><?php esc_html_e( 'Preview the recommendations shoppers will see for a selected product - useful right after changing an override or your recommendation strategy above.', 'copilt-recommendations-for-woocommerce' ); ?></p>

				<article class="aicc-operation-card aicc-operation-card--primary aicc-operation-card--wide" id="aicc-operation-preview">
					<?php if ( ! AICC_API_Client::is_registered() ) : ?>
						<p class="aicc-op-helper"><?php esc_html_e( 'Connect your store before previewing recommendations.', 'copilt-recommendations-for-woocommerce' ); ?></p>
					<?php else : ?>
						<?php
						// R2H fix (human-observed release blocker): this used to call
						// wc_get_products( array( 'limit' => 200, ... ) ) and render one
						// <option> per result directly into this page's HTML on EVERY
						// settings-page load, regardless of whether the merchant ever
						// opens the dropdown -- up to 201 DOM nodes fetched and parsed
						// for a widget whose entire purpose is picking exactly one
						// product, and a hard, invisible 200-product ceiling (alphabetical)
						// beyond which a merchant's own products were simply unreachable.
						// Counting published products (a cheap wp_count_posts() lookup,
						// not a full product-object load) is enough to know whether to
						// show the picker at all.
						$product_counts   = wp_count_posts( 'product' );
						$has_any_products = ! empty( $product_counts->publish );
						?>

						<?php if ( ! $has_any_products ) : ?>
							<p class="aicc-op-helper"><?php esc_html_e( 'No published products found. Sync your catalog first.', 'copilt-recommendations-for-woocommerce' ); ?></p>
						<?php else : ?>
							<div class="aicc-op-field">
								<label for="aicc-rec-product"><?php esc_html_e( 'Product', 'copilt-recommendations-for-woocommerce' ); ?></label>
								<?php
								/**
								 * R2H fix: reuses WooCommerce core's OWN existing searchable
								 * product picker (the same "wc-product-search" Select2/SelectWoo
								 * component WooCommerce's own admin uses for order line items,
								 * coupon restrictions, etc. -- see wc-enhanced-select.js) instead
								 * of a custom-built combobox. This single, empty <select> renders
								 * ZERO product <option> elements up front, regardless of catalog
								 * size (100, 1,000, or 20,000+ products): WooCommerce's own JS
								 * wires it to WC_AJAX::json_search_products(), which already
								 * provides substring name/SKU/GTIN search (real `%term%` LIKE,
								 * not prefix-only -- confirmed by reading
								 * WC_Product_Data_Store_CPT::search_products()), a 250ms debounce,
								 * an in-flight-request-safe AJAX transport, and a bounded,
								 * server-paginated result list -- all already reviewed, already
								 * accessible (real combobox keyboard semantics), and already
								 * running on millions of live WooCommerce installs. No new
								 * dependency, no custom ARIA to get wrong.
								 * data-action: 'woocommerce_json_search_products' (not the
								 * '..._and_variations' default) to match this picker's existing,
								 * unchanged eligibility rule -- parent products only, no
								 * variations -- same scope as the previous wc_get_products() call.
								 */
								?>
								<select
									id="aicc-rec-product"
									class="wc-product-search"
									data-width="100%"
									data-action="woocommerce_json_search_products"
									data-placeholder="<?php echo esc_attr__( 'Type to search your products by name or SKU…', 'copilt-recommendations-for-woocommerce' ); ?>"
									<?php
									/**
									 * R2H security/performance review finding, corrected after an
									 * independent reviewer (U3) caught this comment overstating the
									 * mitigation: WooCommerce's own default minimumInputLength is 3
									 * (wc-enhanced-select.js). A 1-character override (an earlier
									 * draft of this fix) was more permissive than the actual
									 * requirement needs. `%term%` LIKE across post_title/
									 * post_excerpt/post_content/sku/gtin can't use a normal B-tree
									 * index regardless of term length (leading wildcard) -- the
									 * per-row scan cost at a fixed catalog size is essentially the
									 * SAME whether the term is 1 or 2 characters, since post_type/
									 * post_status narrows the candidate rows first either way. What
									 * a shorter term actually costs more of is the MATCH set: a
									 * 1-character term matches many more rows, all of which must be
									 * sorted before LIMIT trims the result -- and it's the single
									 * most repeatable low-effort query shape to trigger, whether by
									 * a real user's first keystroke or a script reusing a leaked
									 * nonce. The explicit requirement (Hebrew "נע" must match
									 * mid-word) only needs 2 characters to work, so 2 is the minimum
									 * that still satisfies it while narrowing that worst-case match
									 * set.
									 */
									?>
									data-minimum_input_length="2"
									data-limit="30"
								>
								</select>
							</div>
							<p class="aicc-op-helper"><?php esc_html_e( 'Search for a product by name or SKU, then choose it to preview the recommendations that will appear in the widget.', 'copilt-recommendations-for-woocommerce' ); ?></p>
							<div class="aicc-operation-card__actions">
								<button type="button" id="aicc-rec-preview-btn" class="button button-secondary aicc-op-btn aicc-op-btn--secondary">
									<?php esc_html_e( 'Preview Recommendations', 'copilt-recommendations-for-woocommerce' ); ?>
								</button>
							</div>
							<div id="aicc-rec-results" class="aicc-preview-results"></div>
						<?php endif; ?>
					<?php endif; ?>
				</article>
			</section>
		<?php
	}


	// -------------------------------------------------------------------------
	// Recommendation Engine v2 (B6) — Merchant Recommendation Overrides
	// -------------------------------------------------------------------------

	private function render_merchant_overrides( $override_status = 'unknown' ) {
		$overrides_response  = $this->fetch_overrides();
		$overrides           = $overrides_response['overrides'];
		$overrides_total_all = $overrides_response['total_count'];
		$overrides_truncated = $overrides_response['has_more'];

		$create_url = admin_url( 'admin.php?page=' . self::MENU_SLUG );

		// R2H closure addendum fix: this section had the IDENTICAL
		// pre-R2H scaling defect the Recommendation Preview picker was
		// fixed for this same round -- a `wc_get_products(limit=300)`
		// call feeding up to 300 hardcoded <option> elements into TWO
		// separate <select> elements (Source/Target), unconditionally, on
		// every page load. Found by a fresh human visual review of the
		// rendered UI (a long native dropdown under "Source product"),
		// confirmed by direct code inspection, not assumed identical from
		// the label alone. Replaced with the SAME wc-product-search
		// combobox pattern already established and reviewed for
		// #aicc-rec-product -- see that field's own extensive R2H
		// comments (Section 1/5 area above) for the full rationale
		// (WooCommerce's own existing AJAX search infrastructure, no new
		// UI library, real substring/SKU/Hebrew search, bounded batches).
		// The `wc_get_products()` call and its "no products" existence
		// check are replaced identically to that same fix, via
		// wp_count_posts() -- cheaper than loading full product objects
		// just to check the catalog isn't empty.
		$product_counts    = wp_count_posts( 'product' );
		$has_any_products  = ! empty( $product_counts->publish );

		// Manual acceptance remediation, round 2B (2026-08-28): a real
		// operator re-test of the deployed candidate proved PIN/EXCLUDE
		// still had zero storefront effect, superseding this section's own
		// prior "built and ready, behind a currently-off flag" framing --
		// see `are_overrides_currently_enforced()`'s own docblock for the
		// full history. Overrides are now genuinely enforced on the legacy
		// serving path this store actually uses (recommendation_engine_v2_
		// enabled stays `false`, per explicit operator direction), so
		// `$overrides_currently_enforced` is `true` for the real, common
		// case today. It can still be `false` for a store that has turned
		// v2 ON but separately disabled its own "Merchant Knowledge" data
		// source under Recommendation Engine settings (the v2 Decision
		// Layer's own pre-existing, intentional gate) -- the copy below
		// explains that specific, self-inflicted cause rather than
		// implying a not-yet-launched global feature, so a merchant who
		// sees it has an actual, actionable next step. Fails CLOSED to
		// `false` (the "not enforced" copy) on any unconfigured/error/
		// malformed response -- an inability to confirm live status must
		// never default to overclaiming it's live.
		// Independent review, manual acceptance remediation round 2B (P1
		// finding): 'disabled' (Backend confirmed the checkbox is off) and
		// 'unknown' (Backend unreachable/malformed response) both render
		// as "not enforced" below, but only 'disabled' gets copy naming the
		// checkbox as the cause -- 'unknown' must not assert a specific,
		// possibly-wrong reason (see override_enforcement_status()'s own
		// docblock).
		//
		// Final RC closure, Part 6 review finding: now passed in by
		// render_page() (computed once, shared with render_scoring_config())
		// rather than fetched again here -- see render_page()'s own comment.
		$overrides_currently_enforced = 'enforced' === $override_status;
		?>
		<section class="aicc-settings-card aicc-mk-panel" id="aicc-merchant-overrides" aria-label="<?php esc_attr_e( 'Merchant Recommendation Overrides', 'copilt-recommendations-for-woocommerce' ); ?>">
			<div class="aicc-zone-eyebrow">
				<span class="dashicons dashicons-admin-tools aicc-di-14" aria-hidden="true"></span>
				<?php esc_html_e( 'Merchant Controls', 'copilt-recommendations-for-woocommerce' ); ?>
			</div>
			<div class="aicc-settings-card__head">
				<div>
					<h2 class="aicc-settings-title"><?php esc_html_e( 'Merchant Recommendation Overrides', 'copilt-recommendations-for-woocommerce' ); ?></h2>
				</div>
			</div>

			<?php // R2H closure addendum: prominent value-proposition callout
			// (reuses .aicc-connect-panel's existing tinted-box visual
			// language -- see the "Store Connected" panel above -- rather
			// than inventing a new component). Previously the ONLY
			// explanation of this section's purpose was a single small
			// gray subtitle line; a human reviewer found the section
			// "reads like an internal configuration form," not a merchant
			// value proposition. ?>
			<div class="aicc-connect-panel aicc-override-value-prop">
				<h3 class="aicc-settings-title">
					<span class="dashicons dashicons-star-filled aicc-override-value-prop__icon" aria-hidden="true"></span>
					<?php esc_html_e( 'Shape your recommendations', 'copilt-recommendations-for-woocommerce' ); ?>
				</h3>
				<?php if ( $overrides_currently_enforced ) : ?>
					<p class="aicc-settings-subtitle">
						<?php esc_html_e( 'Choose which products to promote, avoid, or prioritize. Your rules are live. Shoppers see the effect the next time recommendations are generated.', 'copilt-recommendations-for-woocommerce' ); ?>
					</p>
				<?php else : ?>
					<p class="aicc-settings-subtitle">
						<?php esc_html_e( "Choose which products you want to promote, avoid, or prioritize. We'll save your rules, but they won't affect shoppers until Merchant Overrides are enforced for your store again. See below.", 'copilt-recommendations-for-woocommerce' ); ?>
					</p>
					<p class="aicc-override-value-prop__status">
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<?php
						// Manual acceptance remediation, round 2B (Part G): the
						// prior "will take effect once this feature is live"
						// copy implied a not-yet-launched global feature -- no
						// longer true (overrides ARE live for the common case
						// today; see are_overrides_currently_enforced()'s own
						// docblock).
						//
						// Independent review correction: an earlier version of
						// this fix pointed merchants at "contact support,"
						// justified by a claim -- made without verifying it --
						// that no self-service control exists for the one real
						// remaining cause (this store's own "merchant_knowledge"
						// data-source capability). That claim was wrong: the
						// "Your rules & WooCommerce relationships" checkbox in
						// the Recommendation Strategy section below
						// (render_scoring_config(), #aicc-scoring-config) PATCHes
						// exactly that capability, and is the one real,
						// reachable cause of merchant_overrides_enforced being
						// false (v2 on, this checkbox off) -- so the copy now
						// points there directly instead of to support for
						// something the merchant can already fix themselves a
						// few pixels down the same page.
						//
						// Independent review, round 2B (P1 finding): that
						// specific attribution is only true when the Backend
						// CONFIRMED the checkbox is off ($override_status ===
						// 'disabled'). A transient Backend outage/malformed
						// response ('unknown') must not assert the same cause
						// -- it may not be the checkbox at all.
						if ( 'disabled' === $override_status ) {
							printf(
								wp_kses(
									/* translators: %s: a link to the "Recommendation Strategy" section further down the same settings page */
									__( 'Not affecting shoppers right now. The "Your rules &amp; WooCommerce relationships" option is turned off under %s below. Turn it back on to re-enable Merchant Overrides.', 'copilt-recommendations-for-woocommerce' ),
									array( 'a' => array( 'href' => array() ) )
								),
								'<a href="#aicc-scoring-config">' . esc_html__( 'Recommendation Strategy', 'copilt-recommendations-for-woocommerce' ) . '</a>'
							);
						} else {
							esc_html_e( 'We could not confirm whether Merchant Overrides are currently affecting shoppers. Check back shortly.', 'copilt-recommendations-for-woocommerce' );
						}
						?>
					</p>
				<?php endif; ?>
			</div>

			<?php if ( ! $has_any_products ) : ?>
				<p class="aicc-op-helper"><?php esc_html_e( 'No published products found. Sync your catalog first.', 'copilt-recommendations-for-woocommerce' ); ?></p>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( $create_url ); ?>" class="aicc-mk-form" id="aicc-override-form">
					<input type="hidden" name="aicc_action" value="<?php echo esc_attr( self::CREATE_OVERRIDE_ACTION ); ?>" />
					<?php wp_nonce_field( self::CREATE_OVERRIDE_NONCE_ACTION, 'aicc_nonce' ); ?>

					<div class="aicc-mk-grid">
						<div class="aicc-op-field">
							<label for="aicc-override-source"><?php esc_html_e( 'Source product', 'copilt-recommendations-for-woocommerce' ); ?></label>
							<select
								id="aicc-override-source"
								name="aicc_source_product_id"
								class="wc-product-search"
								data-width="100%"
								data-action="woocommerce_json_search_products"
								data-placeholder="<?php echo esc_attr__( 'Type to search your products by name or SKU…', 'copilt-recommendations-for-woocommerce' ); ?>"
								data-minimum_input_length="2"
								data-limit="30"
								required
							></select>
							<p class="aicc-op-helper"><?php esc_html_e( "With a Target product: the product page where the rule applies. Without one: the product that gets the action on every product's list.", 'copilt-recommendations-for-woocommerce' ); ?></p>
						</div>
						<div class="aicc-op-field">
							<label for="aicc-override-type"><?php esc_html_e( 'Action', 'copilt-recommendations-for-woocommerce' ); ?></label>
							<select id="aicc-override-type" name="aicc_override_type" required>
								<option value="pin"><?php esc_html_e( 'Pin', 'copilt-recommendations-for-woocommerce' ); ?></option>
								<option value="exclude"><?php esc_html_e( 'Exclude', 'copilt-recommendations-for-woocommerce' ); ?></option>
								<option value="prefer"><?php esc_html_e( 'Prefer', 'copilt-recommendations-for-woocommerce' ); ?></option>
								<option value="deprioritize"><?php esc_html_e( 'Deprioritize', 'copilt-recommendations-for-woocommerce' ); ?></option>
							</select>
							<?php // R2H closure addendum: static, always-present
							// explanation for EVERY action (works with JS
							// disabled -- accessibility baseline), one line
							// each, verified against the actual ranking-engine
							// semantics (decision_layer.py's hard-filter for
							// exclude, pin-placement for pin, soft-rank boost/
							// penalty for prefer/deprioritize), not guessed
							// from the label alone. The one currently
							// matching the selected <option> is also
							// mirrored, live, into #aicc-override-type-explainer
							// by admin-sync.js -- this list is the reason that
							// live text is always correct even before any JS
							// runs. ?>
							<ul class="aicc-override-action-legend">
								<li><strong><?php esc_html_e( 'Pin:', 'copilt-recommendations-for-woocommerce' ); ?></strong> <?php esc_html_e( 'Keep this product pinned near the top of the recommendations.', 'copilt-recommendations-for-woocommerce' ); ?></li>
								<li><strong><?php esc_html_e( 'Exclude:', 'copilt-recommendations-for-woocommerce' ); ?></strong> <?php esc_html_e( 'Never show this product in these recommendations.', 'copilt-recommendations-for-woocommerce' ); ?></li>
								<li><strong><?php esc_html_e( 'Prefer:', 'copilt-recommendations-for-woocommerce' ); ?></strong> <?php esc_html_e( 'Give this product extra priority when recommendations are ranked.', 'copilt-recommendations-for-woocommerce' ); ?></li>
								<li><strong><?php esc_html_e( 'Deprioritize:', 'copilt-recommendations-for-woocommerce' ); ?></strong> <?php esc_html_e( "Lower this product's priority without removing it completely.", 'copilt-recommendations-for-woocommerce' ); ?></li>
							</ul>
						</div>
						<div class="aicc-op-field">
							<label for="aicc-override-target"><?php esc_html_e( 'Target product (optional)', 'copilt-recommendations-for-woocommerce' ); ?></label>
							<select
								id="aicc-override-target"
								name="aicc_target_product_id"
								class="wc-product-search"
								data-width="100%"
								data-action="woocommerce_json_search_products"
								data-placeholder="<?php echo esc_attr__( 'Type to search, or leave blank…', 'copilt-recommendations-for-woocommerce' ); ?>"
								data-minimum_input_length="2"
								data-limit="30"
								data-allow_clear="true"
							>
								<option value=""></option>
							</select>
							<p class="aicc-op-helper"><?php esc_html_e( 'Which recommended product does this rule apply to? Leave blank to apply the action broadly, not to one specific pairing.', 'copilt-recommendations-for-woocommerce' ); ?></p>
						</div>
						<div class="aicc-op-field">
							<label for="aicc-override-expires"><?php esc_html_e( 'Expires (optional)', 'copilt-recommendations-for-woocommerce' ); ?></label>
							<input type="date" id="aicc-override-expires" name="aicc_override_expires_at" />
							<p class="aicc-op-helper"><?php esc_html_e( 'No expiration: keep this rule active until you remove it.', 'copilt-recommendations-for-woocommerce' ); ?></p>
						</div>
					</div>

					<?php // R2H closure addendum: live, plain-language summary
					// of the rule being built. Empty/hidden until enough
					// fields are filled in to say something concrete and
					// verified-accurate (source + action, at minimum) --
					// never guesses. aria-live="polite" so a screen reader
					// announces updates without interrupting the field
					// currently being edited. Populated entirely by
					// admin-sync.js from the SAME field values the form
					// itself submits -- this is a readback, not a second
					// source of truth. ?>
					<p class="aicc-override-summary" id="aicc-override-summary" aria-live="polite"></p>

					<div class="aicc-op-field">
						<label for="aicc-override-note"><?php esc_html_e( 'Note (optional, internal use only)', 'copilt-recommendations-for-woocommerce' ); ?></label>
						<textarea id="aicc-override-note" name="aicc_override_note" rows="2" maxlength="2000"></textarea>
					</div>
					<div class="aicc-operation-card__actions">
						<button type="submit" class="button button-primary aicc-op-btn"><?php esc_html_e( 'Add Override', 'copilt-recommendations-for-woocommerce' ); ?></button>
					</div>
				</form>
			<?php endif; ?>

			<?php if ( empty( $overrides ) ) : ?>
				<p class="aicc-op-helper"><?php esc_html_e( 'No overrides yet.', 'copilt-recommendations-for-woocommerce' ); ?></p>
			<?php else :
				// R2I addendum finding (human UI review): this list can grow
				// indefinitely and made the page heavy/hard to scan -- the
				// same class of problem already solved for the Recommendation
				// Preview picker (Show More) and for the Merchant Insights
				// cards above. Reuses that EXACT Merchant Insights pattern
				// (same aria-expanded/aria-controls/data-show-text/data-hide-
				// text mechanics, same .aicc-insights-toggle/.aicc-insights-
				// extra CSS -- see those shared selectors above -- same
				// click handler, extended by one selector rather than a
				// second near-identical implementation, per this round's own
				// "avoid copy-paste drift" requirement) instead of inventing
				// a new bounding pattern for a third section.
				//
				// No client-side add/remove state to keep in sync: both
				// "Remove" (a plain nonced link) and "Add Override" (a plain
				// form POST) already reload the page, so this count/bounding
				// is always freshly computed here on every render -- there is
				// no stale-count case to handle.
				$overrides_total     = count( $overrides );
				$overrides_hidden    = max( 0, $overrides_total - 3 );
				$overrides_extra_id  = 'aicc-overrides-extra-' . wp_rand( 1000, 999999 );
				$overrides_show_text = sprintf(
					/* translators: %d: number of additional saved recommendation overrides */
					_n( 'Show %d More Recommendation Override', 'Show %d More Recommendation Overrides', $overrides_hidden, 'copilt-recommendations-for-woocommerce' ),
					$overrides_hidden
				);
				$override_index      = 0;
				// Stage 1B-R2K scalability closure (D11 reviewer finding,
				// real N+1): this loop used to call wc_get_product() once
				// per override, source AND target, for every row returned --
				// up to 2x the fetched-page size in individual product
				// lookups, run whether or not that row was ever revealed by
				// "Show More". One bulk wc_get_products( array( 'include' =>
				// $ids ) ) call up front (WooCommerce's own recommended
				// batch pattern -- a single query, not one per id) replaces
				// all of those with a single map lookup inside the loop.
				$override_product_ids = array();
				foreach ( $overrides as $override ) {
					if ( ! empty( $override['source_external_product_id'] ) ) {
						$override_product_ids[] = (int) $override['source_external_product_id'];
					}
					if ( ! empty( $override['target_external_product_id'] ) ) {
						$override_product_ids[] = (int) $override['target_external_product_id'];
					}
				}
				$override_products_by_id = array();
				if ( ! empty( $override_product_ids ) ) {
					foreach ( wc_get_products( array( 'include' => array_unique( $override_product_ids ), 'limit' => -1 ) ) as $product ) {
						$override_products_by_id[ $product->get_id() ] = $product;
					}
				}
				?>
				<?php if ( $overrides_truncated ) : ?>
					<p class="aicc-op-helper">
						<?php
						printf(
							/* translators: 1: number of overrides shown, 2: total number of saved overrides */
							esc_html__( 'Showing the %1$s most recent of %2$s saved overrides.', 'copilt-recommendations-for-woocommerce' ),
							esc_html( number_format_i18n( count( $overrides ) ) ),
							esc_html( number_format_i18n( $overrides_total_all ) )
						);
						?>
					</p>
				<?php endif; ?>
				<div class="aicc-override-list">
					<?php foreach ( $overrides as $override ) :
						if ( 3 === $override_index && $overrides_hidden > 0 ) {
							?>
							<button type="button" class="aicc-overrides-toggle aicc-insights-toggle"
								aria-expanded="false"
								aria-controls="<?php echo esc_attr( $overrides_extra_id ); ?>"
								data-show-text="<?php echo esc_attr( $overrides_show_text ); ?>"
								data-hide-text="<?php echo esc_attr__( 'Hide Recommendation Overrides', 'copilt-recommendations-for-woocommerce' ); ?>">
								<?php echo esc_html( $overrides_show_text ); ?>
							</button>
							<div id="<?php echo esc_attr( $overrides_extra_id ); ?>" class="aicc-overrides-extra aicc-insights-extra" hidden aria-hidden="true">
							<?php
						}
						$override_index++;
						$source_product = $override_products_by_id[ (int) ( $override['source_external_product_id'] ?? 0 ) ] ?? null;
						$target_product = ! empty( $override['target_external_product_id'] ) ? ( $override_products_by_id[ (int) $override['target_external_product_id'] ] ?? null ) : null;
						$source_name    = $source_product ? $source_product->get_name() : sprintf(
							/* translators: %s: WooCommerce product id */
							__( 'Product #%s (not found)', 'copilt-recommendations-for-woocommerce' ),
							$override['source_external_product_id'] ?? ''
						);
						$delete_url = wp_nonce_url(
							admin_url( 'admin.php?page=' . self::MENU_SLUG . '&aicc_action=' . self::DELETE_OVERRIDE_ACTION . '&override_id=' . rawurlencode( $override['id'] ) ),
							self::DELETE_OVERRIDE_NONCE_ACTION,
							'aicc_nonce'
						);
						// R2H closure addendum finding (Section L/K): the
						// saved-rules list previously showed no expiration
						// information at all -- an expired rule looked
						// identical to a permanent one, with nothing telling
						// a merchant it had silently stopped applying (once
						// Overrides are live). Backend confirms NULL means
						// "never expires" (merchant_override.py's own
						// `expires_at.is_(None) OR expires_at > now`
						// resolution query) -- mirrored here exactly, not
						// guessed.
						// R2H closure addendum fix (independent Hebrew/RTL
						// reviewer U17 finding): this date string used to
						// be built with a plain date_i18n() call and no
						// bidi handling -- the EXACT same root cause
						// already root-caused and fixed for Momentum's own
						// date sentences earlier in R2 (a translated month
						// name is itself strong-RTL text; the Unicode Bidi
						// Algorithm locally reorders the adjacent EN
						// (European Number) day/year digits around it even
						// inside an RTL paragraph, e.g. "1 ,2020 ינואר"
						// instead of "ינואר 1, 2020" -- confirmed live by
						// U17 for this exact string). Reapplies that same
						// established fix here: isolate ONLY the
						// translated month-name substring in its own
						// <bdi> (no dir attribute -- semantic HTML, not a
						// Unicode-control-character hack), so the
						// surrounding digits resolve against an opaque
						// unit instead of a raw strong-RTL character. Safe
						// NOT because this is generically "pre-escaped"
						// text, but because $expires_at_raw (backend-
						// supplied) is passed exclusively through
						// strtotime() (returns int|false, never reflects
						// the input string) before $expires_label is ever
						// built from it -- identical safety invariant to
						// render_momentum_product_row()'s own $to_date().
						$expires_at_raw = $override['expires_at'] ?? null;
						$is_expired     = false;
						$expires_label  = '';
						if ( ! empty( $expires_at_raw ) ) {
							$expires_ts = strtotime( $expires_at_raw );
							if ( false !== $expires_ts ) {
								$is_expired    = $expires_ts < time();
								$expires_label = date_i18n( get_option( 'date_format' ), $expires_ts );
								foreach ( array( 'F', 'M' ) as $month_format ) {
									$month_name = date_i18n( $month_format, $expires_ts );
									if ( '' !== $month_name && false !== strpos( $expires_label, $month_name ) ) {
										$expires_label = str_replace( $month_name, '<bdi>' . esc_html( $month_name ) . '</bdi>', $expires_label );
										break;
									}
								}
								// R2I fix (I9 full-diff review finding): the U17
								// fix above only ported HALF of
								// render_momentum_product_row()'s own $to_date()
								// pattern -- that established closure also wraps
								// weekday tokens ('l'/'D', e.g. get_option(
								// 'date_format' ) === 'l, F j, Y'), which are
								// equally translated strong-RTL text. Without
								// this, a site using a weekday-inclusive date
								// format would still reproduce the exact same
								// digit-reordering bug this section's own U17
								// fix claims to have already solved. Same loop,
								// same reasoning, kept separate since a format
								// can contain both a weekday and a month token.
								foreach ( array( 'l', 'D' ) as $day_format ) {
									$day_name = date_i18n( $day_format, $expires_ts );
									if ( '' !== $day_name && false !== strpos( $expires_label, $day_name ) ) {
										$expires_label = str_replace( $day_name, '<bdi>' . esc_html( $day_name ) . '</bdi>', $expires_label );
										break;
									}
								}
							}
						}
						?>
						<div class="aicc-override-row<?php echo $is_expired ? ' aicc-override-row--expired' : ''; ?>">
							<span class="aicc-status-badge aicc-status-badge--<?php echo esc_attr( $this->override_type_badge_tone( $override['override_type'] ) ); ?>">
								<?php echo esc_html( $this->override_type_label( $override['override_type'] ) ); ?>
							</span>
							<span class="aicc-override-row__desc">
								<?php echo esc_html( $source_name ); ?>
								<?php if ( $target_product || ! empty( $override['target_external_product_id'] ) ) : ?>
									&rarr; <?php echo esc_html( $target_product ? $target_product->get_name() : __( 'Unknown product', 'copilt-recommendations-for-woocommerce' ) ); ?>
								<?php else : ?>
									<em>(<?php esc_html_e( 'general', 'copilt-recommendations-for-woocommerce' ); ?>)</em>
								<?php endif; ?>
								<?php if ( '' !== $expires_label ) : ?>
									<span class="aicc-override-row__expiry<?php echo $is_expired ? ' aicc-override-row__expiry--expired' : ''; ?>">
										<?php
										// esc_html__() protects the translated TEMPLATE string
										// itself; $expires_label is not re-escaped here because
										// it's already the safe, pre-built "digits + esc_html()'d
										// month name + <bdi> tags" fragment constructed above --
										// escaping it again would turn its <bdi> tags into
										// literal, visible text instead of real markup (same
										// convention as render_momentum_product_row()'s own
										// $to_date()-built date strings).
										if ( $is_expired ) {
											/* translators: %s: the date this rule expired */
											echo wp_kses( sprintf( esc_html__( '· Expired %s', 'copilt-recommendations-for-woocommerce' ), $expires_label ), self::INLINE_KSES );
										} else {
											/* translators: %s: the date this rule will expire */
											echo wp_kses( sprintf( esc_html__( '· Expires %s', 'copilt-recommendations-for-woocommerce' ), $expires_label ), self::INLINE_KSES );
										}
										?>
									</span>
								<?php endif; ?>
							</span>
							<a href="<?php echo esc_url( $delete_url ); ?>" class="button button-secondary aicc-op-btn aicc-op-btn--secondary"
								data-aicc-confirm="<?php echo esc_attr( __( 'Remove this override?', 'copilt-recommendations-for-woocommerce' ) ); ?>">
								<?php esc_html_e( 'Remove', 'copilt-recommendations-for-woocommerce' ); ?>
							</a>
						</div>
					<?php endforeach; ?>
					<?php if ( $overrides_hidden > 0 ) : ?>
						</div><!-- .aicc-overrides-extra -->
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	private function override_type_badge_tone( $override_type ) {
		$tones = array(
			'pin'          => 'green',
			'prefer'       => 'green',
			'deprioritize' => 'amber',
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- an array key of a UI colour/label map, not a WP_Query argument.
			'exclude'      => 'red',
		);
		return $tones[ $override_type ] ?? 'gray';
	}

	// R2H closure addendum: was a bare ucfirst() of the raw stored value --
	// happened to read fine in English (ucfirst('pin') === 'Pin') but is not
	// translatable (a raw DB/API value, never passed through __()) and
	// would not localize correctly for a Hebrew merchant. Explicit
	// human-readable + translatable labels, matching the exact same 4
	// values verified against the backend's own allow-list (app/schemas.py
	// OverrideType, app/models.py's CHECK constraint).
	private function override_type_label( $override_type ) {
		$labels = array(
			'pin'          => __( 'Pin', 'copilt-recommendations-for-woocommerce' ),
			'prefer'       => __( 'Prefer', 'copilt-recommendations-for-woocommerce' ),
			'deprioritize' => __( 'Deprioritize', 'copilt-recommendations-for-woocommerce' ),
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- an array key of a UI colour/label map, not a WP_Query argument.
			'exclude'      => __( 'Exclude', 'copilt-recommendations-for-woocommerce' ),
		);
		return $labels[ $override_type ] ?? ucfirst( $override_type );
	}

	// -------------------------------------------------------------------------
	// Recommendation Engine v2 (B6) — Store Scoring Config
	// -------------------------------------------------------------------------

	// R2I redesign: canonical, authoritative recommended defaults -- used
	// by "Reset to recommended settings" and by the "Balanced" preset
	// card. Deliberately hardcoded here rather than read from whatever
	// this one store's current saved config happens to contain (which can
	// drift from the schema's own true defaults after any manual edit) --
	// verified against the Backend's own schema defaults (app/schemas.py
	// StoreScoringConfig) during the R2I code-trace audit, not guessed.
	private function scoring_config_recommended_defaults() {
		return array(
			'k_fbt'                      => 8,
			'k_category'                 => 3,
			'half_life_days'             => 180,
			'price_ratio_guard_multiple' => 20,
			'price_ranking_enabled'      => true,
			'enabled_capabilities'       => array(
				'historical_intelligence' => true,
				'merchant_knowledge'      => true,
				'business_rules'          => true,
			),
		);
	}

	// R2I redesign finding, verified via a full trace of decision_layer.py's
	// _blend()/_merge_duplicates() this round (not just the confidence
	// sub-formula): k_fbt is the reliable, demonstrable lever here -- a
	// lower k_fbt lets real "bought together" evidence reach high
	// confidence sooner (evidence / (evidence + k_fbt)), which directly
	// increases how much weight the blend gives that candidate's own raw
	// score versus a category-based fallback. k_category is NOT an
	// equal-strength opposite dial: traced through _blend() (~line 588),
	// the category "prior" term used for every candidate's fallback is
	// built from the SAME raw category-lift value as a category-sourced
	// candidate's own score, so for the common case of a product with one
	// category the k_category term algebraically cancels out of that
	// candidate's own final score -- it only has a real effect as a
	// secondary tiebreaker when a product is recommended by more than one
	// signal at once. Both presets below are built around k_fbt as the
	// primary, verified lever (with a smaller, honestly-secondary
	// k_category move alongside it), not as two symmetric opposite
	// dials -- exact values and the worked-example math are documented in
	// docs/momentum-r2-release-candidate.md's R2I section. Only the two
	// weight parameters vary between presets -- recency and the price
	// guard stay at the Balanced/recommended value in every preset.
	private function scoring_config_presets() {
		$defaults = $this->scoring_config_recommended_defaults();
		return array(
			'balanced'         => array(
				'label'       => __( 'Balanced', 'copilt-recommendations-for-woocommerce' ),
				'recommended' => true,
				'k_fbt'       => $defaults['k_fbt'],
				'k_category'  => $defaults['k_category'],
				'description' => __( 'Copilt\'s recommended setup for most stores - a mix of real buying patterns and product relationships.', 'copilt-recommendations-for-woocommerce' ),
				'summary'     => __( 'balances real buying patterns with product and category relationships', 'copilt-recommendations-for-woocommerce' ),
			),
			'purchase_driven'  => array(
				'label'       => __( 'Purchase-driven', 'copilt-recommendations-for-woocommerce' ),
				'recommended' => false,
				'k_fbt'       => 3,
				'k_category'  => 6,
				'description' => __( 'Trusts "bought together" patterns sooner, even with fewer past orders behind them, leaning more on real purchase history.', 'copilt-recommendations-for-woocommerce' ),
				'summary'     => __( 'trusts real purchase patterns sooner, even with less order history behind them', 'copilt-recommendations-for-woocommerce' ),
			),
			'product_related'  => array(
				'label'       => __( 'Product-related', 'copilt-recommendations-for-woocommerce' ),
				'recommended' => false,
				'k_fbt'       => 20,
				'k_category'  => 1.5,
				'description' => __( 'Waits for more repeat purchase evidence before trusting a "bought together" pattern, leaning more on category and product relationships while that history is still thin.', 'copilt-recommendations-for-woocommerce' ),
				'summary'     => __( 'leans more on product and category relationships while purchase history is still thin', 'copilt-recommendations-for-woocommerce' ),
			),
		);
	}

	private function render_scoring_config( $override_status = 'unknown' ) {
		$config = $this->fetch_scoring_config();
		$update_url = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		$defaults = $this->scoring_config_recommended_defaults();
		$presets  = $this->scoring_config_presets();

		// R2I redesign finding (code-trace audit): every merchant-visible
		// capability below was VERIFIED against the actual v2 provider
		// registry (app/recommendation_v2/registry.py and each provider's
		// own `capability` string), not guessed from the raw key name.
		// Three of the original six keys (catalog_integrity,
		// behavioral_intelligence, future_ai) have no REGISTERED provider
		// today (S2 review nuance: future_ai's own provider class,
		// SemanticCatalogProvider, exists in source but stays out of the
		// registry entirely behind a separate global kill switch --
		// dormant code, not "no code at all" -- the practical effect for
		// a merchant toggling this today is identical either way: nothing
		// changes) -- toggling them in the old UI changed nothing, so per
		// this round's own "a control that does not materially affect
		// current merchant behavior must NOT look like a functioning
		// production control" requirement, they are simply not rendered
		// here at all (not shown disabled/"coming soon" --
		// no product value in that clutter for three placeholders with no
		// concrete date). k_catalog_quality (no consumer anywhere) and
		// hot_set_size (a batch-job cache-size bound, not a merchandising
		// decision) are dropped from the merchant UI for the same reason.
		$capability_labels = array(
			'historical_intelligence' => array(
				'label' => __( 'Real buying patterns', 'copilt-recommendations-for-woocommerce' ),
				'desc'  => __( 'Uses actual "frequently bought together" and category relationships from your store\'s own order history.', 'copilt-recommendations-for-woocommerce' ),
			),
			'merchant_knowledge'      => array(
				'label' => __( 'Your rules & WooCommerce relationships', 'copilt-recommendations-for-woocommerce' ),
				'desc'  => __( 'Includes your own Merchant Overrides rules (Pin/Exclude/Prefer/Deprioritize) together with WooCommerce\'s own Cross-sells and Up-sells.', 'copilt-recommendations-for-woocommerce' ),
			),
			'business_rules'          => array(
				'label' => __( 'Fallback suggestions', 'copilt-recommendations-for-woocommerce' ),
				'desc'  => __( 'When there isn\'t enough purchase or category data for a product yet, shows best-sellers or newest items instead of nothing.', 'copilt-recommendations-for-woocommerce' ),
			),
		);
		$enabled_capabilities = is_array( $config ) && ! empty( $config['enabled_capabilities'] ) ? $config['enabled_capabilities'] : array();
		// Final RC closure, Part 5 independent review finding (P0): the
		// panel-level "not affecting shoppers yet" claim below is only true
		// for the preset/weight-tuning controls, which really are v2-only.
		// It is NOT true for the "Your rules & WooCommerce relationships"
		// (merchant_knowledge) toggle rendered in the data-sources grid
		// further down -- this round's own Backend fix
		// (recommendation_policy.py's merchant_knowledge_enabled()) made
		// that one capability a live, engine-independent switch for
		// Merchant Overrides enforcement on the LEGACY path every real
		// shopper hits today, the same live signal the Merchant Overrides
		// section above already renders via override_enforcement_status().
		// Reusing that exact status here (not re-deriving it) keeps both
		// sections of this same settings page truthful to the same fact
		// instead of drifting, per this round's own Part G invariant.
		//
		// Final RC closure, Part 6 review finding: this is now a parameter
		// passed in by render_page() rather than fetched here directly --
		// an earlier version of this fix called override_enforcement_status()
		// (and therefore fetch_dashboard_summary() / AICC_API_Client) from
		// inside this function itself, giving an otherwise pure rendering
		// function a new, untested live-network dependency and breaking
		// tests/reco/run_scoring_config_rendered_tests.php's own isolated
		// stub (which never modeled AICC_API_Client::get_store_id(), since
		// nothing in this function needed it before). See render_page()'s
		// own comment for where this is now computed exactly once.
		?>
		<section class="aicc-settings-card aicc-mk-panel" id="aicc-scoring-config" aria-label="<?php esc_attr_e( 'Recommendation Strategy', 'copilt-recommendations-for-woocommerce' ); ?>">
			<div class="aicc-zone-eyebrow">
				<span class="dashicons dashicons-admin-tools aicc-di-14" aria-hidden="true"></span>
				<?php esc_html_e( 'Merchant Controls', 'copilt-recommendations-for-woocommerce' ); ?>
			</div>
			<div class="aicc-settings-card__head">
				<div>
					<h2 class="aicc-settings-title"><?php esc_html_e( 'Recommendation Strategy', 'copilt-recommendations-for-woocommerce' ); ?></h2>
				</div>
				<?php if ( is_array( $config ) ) : ?>
					<span class="aicc-status-badge aicc-status-badge--gray">
						<?php
						printf(
							/* translators: %s: scoring config version, e.g. v3 */
							esc_html__( 'Version %s', 'copilt-recommendations-for-woocommerce' ),
							esc_html( $config['scoring_config_version'] ?? 'v1' )
						);
						?>
					</span>
				<?php endif; ?>
			</div>

			<?php // R2I redesign: prominent value statement, honest about the
			// same "built and ready, not yet live for real shoppers" status
			// already established (and verified) for Merchant Overrides.
			//
			// Final RC closure, Part 5 independent review finding (P0): this
			// round's own code-trace audit confirmed the v2 SCORING engine
			// (presets, k_fbt/k_category/half_life/price_ratio_guard, and
			// the "Real buying patterns"/"Fallback suggestions" capability
			// toggles below) is genuinely still gated behind
			// recommendation_engine_v2_enabled and stays inert for every
			// real shopper today -- that part of this claim is still true.
			// It is NOT true for the "Your rules & WooCommerce
			// relationships" (merchant_knowledge) toggle also rendered in
			// this same panel's data-sources grid: this round's own Backend
			// fix (recommendation_policy.py's merchant_knowledge_enabled())
			// made that ONE capability a live, engine-independent switch
			// for Merchant Overrides enforcement on the LEGACY path every
			// real shopper hits today -- the same live signal the Merchant
			// Overrides section above already renders via
			// override_enforcement_status(). The blanket claim below is now
			// scoped explicitly to "the strategy above" (the scoring
			// controls), with the one exception named directly rather than
			// silently included in "not affecting shoppers yet" -- see the
			// dedicated status line rendered next to that toggle itself,
			// further down this same panel, driven by the identical
			// `$override_status` this section computes once and reuses.
			// Reuses .aicc-connect-panel's existing tinted-box visual
			// language, matching the Merchant Overrides value-prop callout
			// exactly, rather than a new component. ?>
			<div class="aicc-connect-panel aicc-override-value-prop aicc-scoring-value-prop">
				<h3 class="aicc-settings-title">
					<span class="dashicons dashicons-chart-line aicc-override-value-prop__icon" aria-hidden="true"></span>
					<?php esc_html_e( 'Choose how Copilt picks what to recommend', 'copilt-recommendations-for-woocommerce' ); ?>
				</h3>
				<p class="aicc-settings-subtitle">
					<?php esc_html_e( 'Choose how Copilt should balance real buying behavior and product relationships when ranking recommendations. Most stores can leave this on Balanced.', 'copilt-recommendations-for-woocommerce' ); ?>
				</p>
				<p class="aicc-override-value-prop__status">
					<span class="dashicons dashicons-clock" aria-hidden="true"></span>
					<?php
					// Stage 1B-R2J closure round: see the identical fix + comment
					// at the Merchant Overrides status line above. Final RC
					// closure: scoped to "the strategy above" -- see this
					// section's own docblock comment just above.
					esc_html_e( 'Not affecting shoppers yet. The strategy above is saved and ready, and will take effect once this feature is live for your store. (The "Your rules & WooCommerce relationships" switch below is a live exception. See its own note.)', 'copilt-recommendations-for-woocommerce' );
					?>
				</p>
			</div>

			<?php if ( ! is_array( $config ) ) : ?>
				<p class="aicc-op-helper"><?php esc_html_e( 'Could not load scoring configuration from the backend right now.', 'copilt-recommendations-for-woocommerce' ); ?></p>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( $update_url ); ?>" class="aicc-mk-form" id="aicc-scoring-form">
					<input type="hidden" name="aicc_action" value="<?php echo esc_attr( self::UPDATE_SCORING_CONFIG_ACTION ); ?>" />
					<?php wp_nonce_field( self::UPDATE_SCORING_CONFIG_NONCE_ACTION, 'aicc_nonce' ); ?>

					<div class="aicc-choice-grid" id="aicc-scoring-preset-grid">
						<?php foreach ( $presets as $preset_key => $preset ) : ?>
							<?php $this->render_scoring_preset_choice( $preset_key, $preset ); ?>
						<?php endforeach; ?>
					</div>
					<p class="aicc-op-helper" id="aicc-scoring-preset-custom-note" hidden>
						<?php esc_html_e( 'Custom configuration: your Advanced Settings values don\'t match any strategy above.', 'copilt-recommendations-for-woocommerce' ); ?>
					</p>

					<div class="aicc-scoring-summary" id="aicc-scoring-summary">
						<strong><?php esc_html_e( 'Your recommendation strategy', 'copilt-recommendations-for-woocommerce' ); ?></strong>
						<?php // S8 accessibility finding: this sentence updates live as the
						// merchant switches presets or edits Advanced Settings, but nothing
						// told assistive tech the change happened -- a screen reader user
						// got no indication unless they manually re-navigated back to it.
						// aria-live="polite" announces the update without interrupting
						// whatever the user is doing (e.g. still typing in a nearby field). ?>
						<p id="aicc-scoring-summary-text" aria-live="polite"><?php // populated by JS on load; see admin-sync.js reconcileScoringUI(). ?></p>
					</div>

					<details class="aicc-advanced-details" id="aicc-advanced-details">
						<summary><?php esc_html_e( 'Advanced settings', 'copilt-recommendations-for-woocommerce' ); ?></summary>
						<?php
						// Stage 1B-R2I visual/IA redesign (real human-observed UX blocker,
						// separate from the i18n sweep): the four raw numeric parameters
						// previously lived in one flat .aicc-op-field list with the
						// "Recommended: N" value buried inside the plain-language sentence
						// and the technical identifier competing for attention with the
						// merchant-facing label. Restructured into self-contained
						// .aicc-setting-card units (title + recommended-value badge +
						// plain-language note + control + de-emphasized technical line,
						// all visually grouped) so a merchant never has to hunt across the
						// page to understand one setting, and grouped under two labeled
						// subsections (tuning vs. price relevance) instead of one
						// undifferentiated grid. k_fbt/k_category are shrinkage
						// denominators, not linear "importance" dials (see the verified
						// blend-formula trace in scoring_config_presets()) -- deliberately
						// still a plain numeric field with a recommended value shown
						// alongside it, not a Low-to-High slider, which would misrepresent
						// the actual math.
						?>
						<h4 class="aicc-advanced-group-title"><?php esc_html_e( 'Fine-tune the strategy', 'copilt-recommendations-for-woocommerce' ); ?></h4>
						<div class="aicc-setting-grid">
							<div class="aicc-setting-card">
								<div class="aicc-setting-card__head">
								<label class="aicc-setting-card__title" for="aicc-k-fbt"><?php esc_html_e( 'Purchase behavior influence', 'copilt-recommendations-for-woocommerce' ); ?></label>
								<span class="aicc-setting-card__recommended" id="aicc-k-fbt-recommended"><?php echo esc_html( sprintf( /* translators: %s: the recommended value for this setting */ __( 'Recommended: %s', 'copilt-recommendations-for-woocommerce' ), $defaults['k_fbt'] ) ); ?></span>
								</div>
								<p class="aicc-field-note" id="aicc-k-fbt-note"><?php esc_html_e( 'How much evidence real "bought together" purchases need before Copilt trusts them. Lower means Copilt trusts a purchase pattern sooner.', 'copilt-recommendations-for-woocommerce' ); ?></p>
								<?php
								// Stage 1B-R2J fix (real human-observed defect): the raw
								// internal parameter name (k_fbt) previously rendered
								// merchant-visible in a small "Technical parameter:" line
								// under this field, in both English and Hebrew. Removed
								// entirely -- the plain-language note above and the
								// "Recommended: N" badge already tell a merchant everything
								// they need; the internal name has no merchant value and
								// stays in code/data-scoring-field/tests only.
								?>
								<input type="number" step="0.1" min="0.1" max="1000" id="aicc-k-fbt" name="aicc_k_fbt" value="<?php echo esc_attr( $config['k_fbt'] ); ?>" class="aicc-setting-card__input" data-scoring-field="k_fbt" aria-describedby="aicc-k-fbt-recommended aicc-k-fbt-note aicc-k-fbt-error" />
								<p class="aicc-setting-card__error" id="aicc-k-fbt-error" role="alert" hidden></p>
							</div>
							<div class="aicc-setting-card">
								<div class="aicc-setting-card__head">
								<label class="aicc-setting-card__title" for="aicc-k-category"><?php esc_html_e( 'Product/category relevance', 'copilt-recommendations-for-woocommerce' ); ?></label>
								<span class="aicc-setting-card__recommended" id="aicc-k-category-recommended"><?php echo esc_html( sprintf( /* translators: %s: the recommended value for this setting */ __( 'Recommended: %s', 'copilt-recommendations-for-woocommerce' ), $defaults['k_category'] ) ); ?></span>
								</div>
								<p class="aicc-field-note" id="aicc-k-category-note"><?php esc_html_e( 'A secondary tiebreaker used when a product has both purchase history and category relationships to draw on. Lower means category relationships win ties sooner.', 'copilt-recommendations-for-woocommerce' ); ?></p>
								<input type="number" step="0.1" min="0.1" max="1000" id="aicc-k-category" name="aicc_k_category" value="<?php echo esc_attr( $config['k_category'] ); ?>" class="aicc-setting-card__input" data-scoring-field="k_category" aria-describedby="aicc-k-category-recommended aicc-k-category-note aicc-k-category-error" />
								<p class="aicc-setting-card__error" id="aicc-k-category-error" role="alert" hidden></p>
							</div>
							<div class="aicc-setting-card aicc-setting-card--wide">
								<div class="aicc-setting-card__head">
								<label class="aicc-setting-card__title" for="aicc-half-life"><?php esc_html_e( 'How quickly older purchase history fades', 'copilt-recommendations-for-woocommerce' ); ?></label>
								<span class="aicc-setting-card__recommended" id="aicc-half-life-recommended"><?php echo esc_html( sprintf( /* translators: %s: the recommended value for this setting */ __( 'Recommended: %s', 'copilt-recommendations-for-woocommerce' ), $this->humanize_days( (int) $defaults['half_life_days'] ) ) ); ?></span>
								</div>
								<p class="aicc-field-note" id="aicc-half-life-note"><?php esc_html_e( 'Recent purchases matter more than older ones. This is roughly how long it takes for older evidence to lose half its influence.', 'copilt-recommendations-for-woocommerce' ); ?></p>
								<p class="aicc-setting-card__humanized" id="aicc-half-life-humanized"><?php echo esc_html( $this->humanize_days( (int) $config['half_life_days'] ) ); ?></p>
								<?php
								// Stage 1B-R2J fix (real human-observed defect): dropped the
								// merchant-visible "Technical parameter: half_life_days"
								// internal identifier. The exact day count is kept (not
								// technical jargon -- just a precise number a merchant may
								// want alongside the humanized "~ 6 months" value above).
								?>
								<input type="number" step="1" min="1" max="3650" id="aicc-half-life" name="aicc_half_life_days" value="<?php echo esc_attr( $config['half_life_days'] ); ?>" class="aicc-setting-card__input" data-scoring-field="half_life_days" aria-describedby="aicc-half-life-recommended aicc-half-life-note aicc-half-life-days-exact aicc-half-life-error" />
								<p class="aicc-field-note" id="aicc-half-life-days-exact"><?php echo esc_html( sprintf( /* translators: %s: exact number of days, e.g. "180" */ __( 'Exact value: %s days', 'copilt-recommendations-for-woocommerce' ), number_format_i18n( (int) $config['half_life_days'] ) ) ); ?></p>
								<p class="aicc-setting-card__error" id="aicc-half-life-error" role="alert" hidden></p>
							</div>
						</div>
						
						<h4 class="aicc-advanced-group-title"><?php esc_html_e( 'Price relevance', 'copilt-recommendations-for-woocommerce' ); ?></h4>
						<div class="aicc-setting-grid aicc-setting-grid--price">
							<div class="aicc-source-card aicc-source-card--price">
								<?php
								// R2I redesign finding (code-trace audit): this toggle fully and
								// completely gates a HARD price-mismatch elimination rule
								// (verified: decision_layer.py -> validators.py) -- but the
								// engine's own documented v2.0 scope explicitly has NO separate
								// soft price-based re-ranking or boosting ("this function's
								// output does not numerically affect v2.0 ranking" --
								// decision_layer.py's own _soft_rank() docstring). The label
								// describes only the guard that is actually there.
								$this->render_toggle_control(
								'aicc_price_ranking_enabled',
								'aicc-price-ranking-enabled',
								'1',
								! empty( $config['price_ranking_enabled'] ),
								__( 'Keep recommendations price-relevant', 'copilt-recommendations-for-woocommerce' ),
								__( 'Avoid recommending products at extreme price differences, unless shoppers already buy them together often enough to prove it\'s a good match.', 'copilt-recommendations-for-woocommerce' )
								);
								?>
							</div>
							<div class="aicc-setting-card" id="aicc-price-ratio-guard-field">
								<div class="aicc-setting-card__head">
								<label class="aicc-setting-card__title" for="aicc-price-ratio-guard"><?php esc_html_e( 'Allowed price difference', 'copilt-recommendations-for-woocommerce' ); ?></label>
								<span class="aicc-setting-card__recommended" id="aicc-price-ratio-guard-recommended"><?php echo esc_html( sprintf( /* translators: %s: the recommended value for this setting */ __( 'Recommended: %s', 'copilt-recommendations-for-woocommerce' ), $defaults['price_ratio_guard_multiple'] ) ); ?></span>
								</div>
								<p class="aicc-field-note" id="aicc-price-ratio-guard-note">
								<?php
								echo esc_html(
								sprintf(
								/* translators: %s: the configured multiple, e.g. "20" */
								__( 'A recommended product costing more than %s times more or less than the product a shopper is viewing is filtered out - unless there is strong direct evidence shoppers already buy them together.', 'copilt-recommendations-for-woocommerce' ),
								$config['price_ratio_guard_multiple']
								)
								);
								?>
								</p>
								<input type="number" step="0.1" min="1" max="1000" id="aicc-price-ratio-guard" name="aicc_price_ratio_guard_multiple" value="<?php echo esc_attr( $config['price_ratio_guard_multiple'] ); ?>" class="aicc-setting-card__input" data-scoring-field="price_ratio_guard_multiple" aria-describedby="aicc-price-ratio-guard-recommended aicc-price-ratio-guard-note aicc-price-ratio-guard-error" />
								<p class="aicc-setting-card__error" id="aicc-price-ratio-guard-error" role="alert" hidden></p>
							</div>
						</div>
						<?php
						// aicc-setting-grid--price closes above; the price toggle's
						// .aicc-source-card and the price-ratio-guard .aicc-setting-card
						// are sibling grid items (S12's original fix, preserved through
						// this round's visual redesign).
						?>
					</details>
					
					<?php
					// S1/S4 review finding: this section and the strategy/preset cards
					// above it read as two fully disconnected controls. Kept OUTSIDE
					// the collapsed Advanced Settings disclosure (Stage 1B-R2I visual
					// redesign, Section 9: these are simple on/off choices any
					// merchant can understand without technical knowledge, i.e.
					// first-class options, not raw tuning parameters) but redesigned
					// into the same bordered-card visual language as the settings
					// above, with a heading phrased as the merchant's own question
					// rather than internal taxonomy.
					?>
					<h3 class="aicc-settings-title aicc-settings-title--sub"><?php esc_html_e( 'Which data sources can influence recommendations?', 'copilt-recommendations-for-woocommerce' ); ?></h3>
					<p class="aicc-settings-subtitle"><?php esc_html_e( 'Your strategy above only works with the sources switched on here - turning one off removes it from every strategy, including Balanced.', 'copilt-recommendations-for-woocommerce' ); ?></p>
					<div class="aicc-source-grid">
						<?php foreach ( $capability_labels as $capability_key => $capability ) : ?>
							<div class="aicc-source-card">
								<?php
								$this->render_toggle_control(
								'aicc_capability_' . $capability_key,
								'aicc-capability-' . $capability_key,
								'1',
								! empty( $enabled_capabilities[ $capability_key ] ),
								$capability['label'],
								$capability['desc']
								);
								?>
								<?php if ( 'merchant_knowledge' === $capability_key ) : ?>
									<?php
									// Final RC closure, Part 5 independent review finding
									// (P0): this is the ONE control in this whole panel
									// that is NOT covered by the "not affecting shoppers
									// yet" claim above -- it is this store's own real,
									// live Merchant Overrides enforcement switch on the
									// legacy path today, using the exact same
									// $override_status this page's Merchant Overrides
									// section above already computed and rendered (never
									// a second, independently-derived answer to the same
									// question). "unknown" (Backend unreachable) shows no
									// extra claim, matching that section's own fail-
									// closed-never-overclaim precedent.
									?>
									<p class="aicc-op-helper aicc-source-card__live-note">
										<span class="dashicons dashicons-info" aria-hidden="true"></span>
										<?php
										if ( 'enforced' === $override_status ) {
											esc_html_e( 'Live today: turning this off immediately stops your Pin/Exclude/Prefer/Deprioritize rules from affecting real shoppers.', 'copilt-recommendations-for-woocommerce' );
										} elseif ( 'disabled' === $override_status ) {
											esc_html_e( 'Currently off: your Merchant Overrides rules are not affecting real shoppers right now. Turn this on to re-enable them.', 'copilt-recommendations-for-woocommerce' );
										}
										?>
									</p>
								<?php endif; ?>
							</div>
						<?php endforeach; ?>
					</div>
					<?php
					// AS2 review finding (non-technical-merchant comprehension
					// check, independently surfaced without implementation
					// context): with every data source switched off, the
					// subtitle above ("Your strategy above only works with the
					// sources switched on here") reads as alarming and
					// unexplained rather than actionable -- a merchant in this
					// state needs an explicit, honest statement of the
					// practical consequence, not just a rule. Rendered as a
					// <p hidden>; admin-sync.js's existing reconcileScoringUI()
					// (already re-run on every toggle change) shows/hides it. ?>
					<p class="aicc-op-helper" id="aicc-scoring-no-sources-warning" hidden>
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<?php esc_html_e( 'No data sources are switched on above. Your recommendation strategy has nothing to work with yet. Turn at least one on for it to take effect.', 'copilt-recommendations-for-woocommerce' ); ?>
					</p>

					<?php
					// Stage 1B-R2I visual redesign (Section 11): Reset and Save used to
					// live in two disconnected places (Reset inside the collapsed
					// Advanced Settings actions row, Save alone at the very bottom
					// after Data Sources) -- a real human-observed UX defect. Both
					// actions now live together in one footer, with a live
					// unsaved-changes indicator (admin-sync.js) alongside them.
					?>
					<div class="aicc-scoring-footer" id="aicc-scoring-footer">
						<span class="aicc-scoring-footer__unsaved" id="aicc-scoring-unsaved-indicator" hidden>
							<span class="dashicons dashicons-warning" aria-hidden="true"></span>
							<?php esc_html_e( 'Unsaved changes', 'copilt-recommendations-for-woocommerce' ); ?>
						</span>
						<div class="aicc-scoring-footer__buttons">
							<button type="button" class="button button-secondary aicc-op-btn aicc-op-btn--secondary" id="aicc-scoring-reset-btn"
								data-confirm="<?php echo esc_attr__( 'Reset all Recommendation Strategy settings to their recommended defaults?', 'copilt-recommendations-for-woocommerce' ); ?>"
								data-default-k-fbt="<?php echo esc_attr( $defaults['k_fbt'] ); ?>"
								data-default-k-category="<?php echo esc_attr( $defaults['k_category'] ); ?>"
								data-default-half-life="<?php echo esc_attr( $defaults['half_life_days'] ); ?>"
								data-default-price-guard="<?php echo esc_attr( $defaults['price_ratio_guard_multiple'] ); ?>"
								data-default-price-enabled="<?php echo esc_attr( $defaults['price_ranking_enabled'] ? '1' : '0' ); ?>"
								data-default-capabilities="<?php echo esc_attr( wp_json_encode( $defaults['enabled_capabilities'] ) ); ?>">
							<?php esc_html_e( 'Reset to recommended settings', 'copilt-recommendations-for-woocommerce' ); ?>
							</button>
							<button type="submit" class="button button-primary aicc-op-btn" id="aicc-scoring-save-btn"><?php esc_html_e( 'Save Recommendation Strategy', 'copilt-recommendations-for-woocommerce' ); ?></button>
						</div>
					</div>
				</form>
			<?php endif; ?>
		</section>
		<?php
	}

	// R2I redesign: a merchant should never have to mentally convert "180
	// days" into a relatable span. Deliberately coarse/approximate (whole
	// months, or years past 18 months) -- this is a supporting hint next
	// to the exact day count, not a replacement for it, so rounding here
	// costs nothing.
	private function humanize_days( $days ) {
		if ( $days < 1 ) {
			return '';
		}
		if ( $days < 45 ) {
			/* translators: %d: number of weeks */
			return sprintf( _n( '≈ %d week', '≈ %d weeks', max( 1, round( $days / 7 ) ), 'copilt-recommendations-for-woocommerce' ), max( 1, round( $days / 7 ) ) );
		}
		if ( $days < 540 ) {
			$months = max( 1, round( $days / 30 ) );
			/* translators: %d: number of months */
			return sprintf( _n( '≈ %d month', '≈ %d months', $months, 'copilt-recommendations-for-woocommerce' ), $months );
		}
		$years = max( 1, round( $days / 365 ) );
		/* translators: %d: number of years */
		return sprintf( _n( '≈ %d year', '≈ %d years', $years, 'copilt-recommendations-for-woocommerce' ), $years );
	}

	private function render_scoring_preset_choice( $preset_key, $preset ) {
		echo '<label class="aicc-choice-card">';
		echo '<input type="radio" name="aicc_scoring_preset" value="' . esc_attr( $preset_key ) . '"'
			. ' data-k-fbt="' . esc_attr( $preset['k_fbt'] ) . '" data-k-category="' . esc_attr( $preset['k_category'] ) . '"'
			. ' data-summary="' . esc_attr( $preset['summary'] ) . '" />';
		echo '<span class="aicc-choice-card__body">';
		echo '<span class="aicc-choice-card__title">' . esc_html( $preset['label'] );
		if ( $preset['recommended'] ) {
			echo '<span class="aicc-choice-card__badge">' . esc_html__( 'Recommended', 'copilt-recommendations-for-woocommerce' ) . '</span>';
		}
		echo '</span>';
		echo '<span class="aicc-choice-card__desc">' . esc_html( $preset['description'] ) . '</span>';
		echo '</span>';
		echo '</label>';
	}

	// -------------------------------------------------------------------------
	// Performance dashboard section
	// -------------------------------------------------------------------------

	/**
	 * Fetch the 30-day dashboard summary once per page load.
	 *
	 * Same request, endpoint, headers, and timeout as before Phase 3 — the
	 * result is now shared between presentation-state detection and the
	 * analytics section, so no extra backend calls are made.
	 *
	 * Round 4 (2026-07-30): converted from `private function` to
	 * `public static function` (identical body -- it never referenced
	 * $this) using the same precedent already established in this file for
	 * compute_consumption_insight(), so AICC_Reco can reuse this EXACT
	 * request/response shape via the new cached
	 * get_recommendation_metrics_snapshot() wrapper below, instead of a
	 * second, separately-invented backend call.
	 */
	/**
	 * "Merchant Overrides currently enforced by the live recommendation
	 * engine?" -- extracted from render_page()'s own inline expression
	 * (Stage 1B-R2L review finding K18's fix, see that commit's own
	 * comment, preserved verbatim above the Merchant Overrides section)
	 * into its own reusable method.
	 *
	 * Admin-UX remediation round 2 (2026-08-27): this used to key off
	 * `recommendation_engine_v2_enabled` alone -- a real, live E2E
	 * reproduction (PIN and EXCLUDE both persisted correctly but had zero
	 * effect on the live Frequently Bought Together widget) proved that
	 * flag was a correct proxy for "are overrides enforced" ONLY because,
	 * at the time, override enforcement was exclusively a v2 Decision
	 * Layer feature, and this store's `recommendation_engine_v2_enabled`
	 * was `false`.
	 *
	 * Manual acceptance remediation, round 2B (2026-08-28): that operator
	 * re-tested the deployed candidate and found PIN/EXCLUDE STILL had no
	 * effect -- the honest disclosure above was correctly scoped to the
	 * facts at the time, but not an acceptable resolution. The Backend fix
	 * (`app/recommendation_policy.py`, applied inside
	 * `frequently_bought_together()`) makes overrides genuinely enforced
	 * on the LEGACY serving path too -- the one actually used by every
	 * real shopper today, `recommendation_engine_v2_enabled` staying
	 * `false` throughout per explicit operator direction not to flip it.
	 * That flipped this method's own proxy backwards: it would now report
	 * "not enforced" for the common case where overrides genuinely ARE
	 * enforced. Separately, the v2 Decision Layer has always had its own,
	 * independent `merchant_knowledge` capability gate (decision_layer.py)
	 * that can silently zero out override effects even with v2 on -- a
	 * second condition this method never checked at all.
	 *
	 * Fixed by reading a new Backend field, `merchant_overrides_enforced`
	 * (`GET /v1/dashboard/summary`), computed by the Backend itself the
	 * same way its two real serving paths actually behave (true whenever
	 * v2 is off, since the legacy policy layer now always enforces; when
	 * v2 is on, true only if this store's own `merchant_knowledge`
	 * capability is also enabled) -- ONE authoritative signal instead of
	 * a Plugin-side proxy that can drift from the engine's real behavior
	 * (Part G: "one single authoritative enforcement-status source must
	 * govern both UI and actual recommendation behavior").
	 *
	 * @return bool
	 */
	/**
	 * Independent review, manual acceptance remediation round 2B (P1
	 * finding): a plain bool collapsed two genuinely different situations
	 * into the same "not enforced" copy -- (a) the Backend has CONFIRMED
	 * merchant_overrides_enforced is false (the "Your rules & WooCommerce
	 * relationships" checkbox is really off), and (b) fetch_dashboard_
	 * summary() couldn't confirm anything at all (a transient network/HTTP
	 * error, or a malformed response) -- both fell through to the SAME
	 * "the checkbox is turned off, turn it back on" wording, which is
	 * simply false in case (b) and sends the merchant to toggle a setting
	 * that isn't the actual problem. Still fails CLOSED for any caller
	 * that only wants a boolean (self::are_overrides_currently_enforced()
	 * below): both 'disabled' and 'unknown' report as not-enforced. This
	 * richer status lets copy distinguish "confirmed off" from "can't
	 * confirm right now" instead of asserting a specific, possibly-wrong
	 * cause in both cases.
	 *
	 * @return string One of 'enforced', 'disabled', 'unknown'.
	 */
	private static function override_enforcement_status() {
		// Final RC closure, Part 5 independent review finding: render_page()
		// now calls this exactly ONCE per page render and passes the result
		// into both render_merchant_overrides() and render_scoring_config()
		// as a parameter (the latter needs it for the "Your rules &
		// WooCommerce relationships" capability toggle -- the one control
		// in that section this round's Backend fix made live regardless of
		// v2 status -- its own accurate, non-blanket status line). An
		// earlier version of this fix added a `static` per-process cache
		// here instead, on the theory that two call sites in one request
		// needed deduplicating -- the parameter-passing above already made
		// that unnecessary, and the cache actively broke
		// tests/reco/run_merchant_override_enforcement_truthfulness_tests.php,
		// which deliberately calls this multiple times within one `wp
		// eval-file` process, each time with a different simulated Backend
		// response via pre_http_request -- a `static` cache silently
		// returned the FIRST scenario's answer for every later one (Part 6
		// review finding). Removed; this is a plain, always-fresh call
		// again, matching every real caller's actual per-request need.
		$dashboard_summary = self::fetch_dashboard_summary();
		if ( 'ok' !== ( $dashboard_summary['status'] ?? '' ) ) {
			return 'unknown';
		}
		return true === ( $dashboard_summary['data']['merchant_overrides_enforced'] ?? false )
			? 'enforced'
			: 'disabled';
	}

	private static function are_overrides_currently_enforced() {
		return 'enforced' === self::override_enforcement_status();
	}

	/**
	 * 14-Day Value Report round (docs/product/14-day-value-report-spec.md
	 * §2.2, engineering note under "Orders synchronized (this 14-day
	 * period)"): $days used to be hardcoded to 30 with no way for any
	 * caller to ask for a different window. The Value Report's own
	 * shopper-activity metrics (impressions/clicks/bundle-adds/attributed
	 * orders/attributed revenue) are explicitly windowed to the merchant's
	 * first 14 days, never the store-wide 30-day rolling window every
	 * OTHER existing caller of this method still wants (and still gets,
	 * unchanged, via this new parameter's default) -- the spec is explicit
	 * that these two numbers "can differ by orders of magnitude and must
	 * not be conflated in copy." See get_value_report_metrics_snapshot()
	 * below, the Value Report's own dedicated (separately cached) caller.
	 */
	public static function fetch_dashboard_summary( $days = 30 ) {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'status' => 'unconfigured' );
		}

		$store_id = AICC_API_Client::get_store_id();
		$base_url = AICC_API_Client::get_base_url();
		$days     = (int) $days;
		$url      = $base_url . '/v1/dashboard/summary'
			. '?store_id=' . rawurlencode( $store_id )
			. '&days=' . $days;

		$response = wp_remote_get( $url, array(
			'timeout' => 5,
			'headers' => AICC_API_Client::get_auth_headers(),
		) );

		if ( is_wp_error( $response ) ) {
			return array(
				'status'  => 'error',
				'message' => $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code !== 200 || ! is_array( $data ) ) {
			return array(
				'status' => 'http_error',
				'code'   => $code,
			);
		}

		return array(
			'status'   => 'ok',
			'data'     => $data,
			'base_url' => $base_url,
			'days'     => $days,
			'url'      => $url,
		);
	}

	/**
	 * Round 4 (2026-07-30): a short-cached wrapper around
	 * fetch_dashboard_summary(), used ONLY by AICC_Reco's
	 * why_no_recommendations and performance_funnel intents. This file's
	 * own header explicitly forbids Reco from calling
	 * fetch_dashboard_summary() on every chat message (a real, documented
	 * past performance mistake) -- but the owner's spec for
	 * why_no_recommendations explicitly requires real impression/click/
	 * order counts, which only exist on the Backend. The compromise,
	 * matching the exact same pattern already used for
	 * compute_consumption_insight()/compute_consumption_insight_uncached():
	 * fetch fresh only on a cache miss, then serve every question inside
	 * the cache window from a transient -- a merchant asking this question
	 * twice in a row (or a natural "show me the metrics" follow-up chip)
	 * never triggers a second live HTTP call. 5 minutes (not the insight
	 * cache's 1 hour) because impression/click/order counts are more
	 * likely to matter fresh within a single troubleshooting session.
	 */
	public static function get_recommendation_metrics_snapshot() {
		if ( ! AICC_Commercial_Gate::merchant_data_reads_allowed() ) {
			return array( 'status' => 'unconfigured' ); // Production 9: refused locally, with no request: no cache read, and the refusal is not cached either (same shape as an unregistered store).
		}
		$cache_key = 'aicc_reco_metrics_snapshot';
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$summary = self::fetch_dashboard_summary();
		set_transient( $cache_key, $summary, 5 * MINUTE_IN_SECONDS );
		return $summary;
	}

	/**
	 * 14-Day Value Report round: the exact same "fetch fresh only on a
	 * cache miss" pattern as get_recommendation_metrics_snapshot() above,
	 * with its OWN transient key so it never collides with (or serves
	 * stale days=30 data into) that 30-day snapshot -- this deliberately
	 * requests days=14 (see fetch_dashboard_summary()'s own updated
	 * docblock), not the Dashboard's usual rolling 30-day window. Used only
	 * by the Value Report's "What shoppers have done" group and by its
	 * "orders synced in your first 14 days" tile.
	 */
	public static function get_value_report_metrics_snapshot() {
		if ( ! AICC_Commercial_Gate::merchant_data_reads_allowed() ) {
			return array( 'status' => 'unconfigured' ); // Production 9: refused locally, with no request; never served from or written to the cache.
		}
		$cache_key = 'aicc_value_report_metrics_snapshot';
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$summary = self::fetch_dashboard_summary( 14 );
		set_transient( $cache_key, $summary, 5 * MINUTE_IN_SECONDS );
		return $summary;
	}

	/**
	 * Reco conversation-experience round (2026-07-31): a short-cached wrapper
	 * around the already-live `/v2/catalog-quality/summary` endpoint (this
	 * same file's own `fetch_catalog_quality_data()`, already called
	 * elsewhere for the Dashboard's Catalog Quality section -- no new
	 * Backend contract, no new endpoint). Used ONLY by AICC_Reco's
	 * catalog_health/catalog_visibility_issues/recommendation_coverage
	 * intents, exactly the same "fetch fresh only on a cache miss" pattern
	 * as get_recommendation_metrics_snapshot() above. Wrapped in an array
	 * (`array( 'data' => ... )`) so a real null result (endpoint reachable
	 * but no scan data yet) is cached and distinguishable from "nothing
	 * cached yet" (get_transient() returning bare `false`) -- storing a raw
	 * null would collide with that same falsy signal.
	 */
	public static function get_catalog_quality_snapshot() {
		if ( ! AICC_API_Client::is_registered() || ! AICC_Commercial_Gate::merchant_data_reads_allowed() ) {
			return null;
		}
		$cache_key = 'aicc_reco_catalog_quality_snapshot';
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached['data'];
		}
		$data = self::fetch_catalog_quality_data( AICC_API_Client::get_base_url(), AICC_API_Client::get_store_id(), AICC_API_Client::get_credential() );
		set_transient( $cache_key, array( 'data' => $data ), 30 * MINUTE_IN_SECONDS );
		return $data;
	}

	/**
	 * Git closure round (independent-review finding, metric-inventory
	 * completeness): same pattern as get_catalog_quality_snapshot() above,
	 * wrapping the already-live fetch_momentum_data() (already called by
	 * render_momentum_inline() for the Dashboard's own Momentum section) --
	 * no new Backend endpoint, no new fetch logic. Used ONLY by
	 * resolve_momentum_metric_display()/AICC_Reco's metric-detail flow for
	 * the 3 Momentum aggregate-count metrics -- returns null both when the
	 * store isn't registered AND when AICC_Settings::is_momentum_enabled()
	 * is false, so a caller never needs to check the feature flag
	 * separately (matching render_momentum_inline()'s own early return for
	 * the same flag).
	 */
	public static function get_momentum_snapshot() {
		if ( ! AICC_API_Client::is_registered() || ! AICC_Commercial_Gate::merchant_data_reads_allowed() || ! self::is_momentum_enabled() ) {
			return null;
		}
		$cache_key = 'aicc_reco_momentum_snapshot';
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached['data'];
		}
		$data = self::fetch_momentum_data( AICC_API_Client::get_base_url(), AICC_API_Client::get_store_id(), AICC_API_Client::get_credential() );
		set_transient( $cache_key, array( 'data' => $data ), 30 * MINUTE_IN_SECONDS );
		return $data;
	}

	/**
	 * Reco conversation-experience round (2026-07-31): same pattern as
	 * get_catalog_quality_snapshot() immediately above, wrapping the
	 * already-live `/v1/insights` endpoint (`fetch_insights_data()`, already
	 * called elsewhere for the Dashboard's Merchant Insights section). Used
	 * ONLY by AICC_Reco's biggest_opportunity/merchandising_opportunities/
	 * pairing_bundle_opportunities/performing_well/underperforming intents.
	 */
	public static function get_merchant_insights_snapshot() {
		if ( ! AICC_API_Client::is_registered() || ! AICC_Commercial_Gate::merchant_data_reads_allowed() ) {
			return null;
		}
		$cache_key = 'aicc_reco_insights_snapshot';
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached['data'];
		}
		$data = self::fetch_insights_data( AICC_API_Client::get_base_url(), AICC_API_Client::get_store_id(), AICC_API_Client::get_credential(), 30 );
		set_transient( $cache_key, array( 'data' => $data ), 30 * MINUTE_IN_SECONDS );
		return $data;
	}

	/**
	 * Ask Reco Metric Picker + Merchant-Specific Explanation round
	 * (2026-08-29): canonical single source of truth for every merchant-
	 * facing metric this plugin displays a "?" tooltip for -- BOTH the
	 * Dashboard's own KPI cards (render_performance_section()'s $sections
	 * array below, which reads label/tooltip from this registry by key
	 * instead of a second, separately-typed copy) AND Ask Reco's "Explain a
	 * metric" picker/explanation flow (AICC_Reco::response_metric_picker()/
	 * response_metric_detail()) read from THIS array. Exactly the same
	 * public-static-registry pattern already established by
	 * insight_type_meta()/localize_insight_text() above for Merchant
	 * Insights copy -- not a new architecture invented for this round.
	 *
	 * EN/HE are deliberately NOT separate fields here: every label/tooltip
	 * is a normal __() call against this plugin's existing textdomain,
	 * resolved by WordPress's own gettext machinery from the SAME
	 * ai-commerce-copilot-he_IL .po/.mo catalog every other string in this
	 * codebase already uses (identical convention to every card in
	 * render_performance_section() itself). A second, hardcoded Hebrew
	 * field here would itself become exactly the kind of "two
	 * independently-authored lists that can drift" this round's own spec
	 * explicitly warns against.
	 *
	 * 'format' drives number formatting -- see resolve_metric_display()/
	 * resolve_catalog_maturity_display() -- and is one of: 'count',
	 * 'currency', 'percentage'. 'section' groups metrics in Ask Reco's
	 * metric picker to mirror the Dashboard's own section layout; it is
	 * purely a presentation grouping, not part of the metric's identity.
	 *
	 * Every label/tooltip string below is copied VERBATIM (byte-for-byte)
	 * from its existing render_performance_section()/render_catalog_
	 * quality_inline() card definition -- reusing the exact already-
	 * translated .po/.mo entry, never a fresh, differently-worded __() call
	 * that would require (and could drift from) a second Hebrew
	 * translation of the "same" concept.
	 *
	 * Git closure round (2026-08-29+): revised after independent review
	 * found the PRIOR version of this docblock deferred two genuine,
	 * prominent, merchant-facing numeric KPIs (Technical Readiness,
	 * Momentum's 3 real aggregate counts) instead of adding them -- both
	 * are now registered below. Only genuine product-fit exclusions remain:
	 *   - Merchant Insights (hot_product/strong_bundle/
	 *     high_interest_low_purchase/recommendation_winner -- see
	 *     insight_type_meta() above): each is a per-PRODUCT, zero-to-many
	 *     finding tied to a specific product's identity, not a single
	 *     scalar "the merchant's current value" of one stable metric --
	 *     there is no coherent single answer to "explain the Hot Product
	 *     metric" the way there is for "explain AI Revenue Share." Already
	 *     independently answerable via their own existing Ask Reco intents
	 *     (biggest_opportunity/merchandising_opportunities/
	 *     pairing_bundle_opportunities/performing_well/underperforming --
	 *     see get_merchant_insights_snapshot() above), so omitting them here
	 *     is not a real coverage gap.
	 *   - Momentum's own PER-PRODUCT confidence score (momentum_evidence_
	 *     band() above, NOT the 3 aggregate counts below, which ARE
	 *     registered): that method's own docblock states a deliberate,
	 *     already-shipped product principle -- "a merchant gains nothing
	 *     from 'confidence: 0.42'... a raw float invites exactly the kind of
	 *     over-precise trust" -- reporting a literal current value for THAT
	 *     specific per-product signal would directly violate that existing,
	 *     deliberate design decision. This does NOT extend to the 3
	 *     aggregate counts (accelerating/decelerating/insufficient-data
	 *     product counts) -- those are real, whole, already-rounded integers
	 *     the Dashboard already shows in plain English sentences ("3
	 *     products rising"), nothing about them is a raw/over-precise
	 *     float.
	 *   - Momentum's $stable (stable_count): computed by render_momentum_
	 *     inline() but never individually displayed anywhere on the
	 *     Dashboard (only folded into an internal "any activity at all?"
	 *     total) -- this registry's contract is "merchant-facing," not
	 *     "exists in a PHP variable," so it is correctly not registered.
	 */
	public static function metric_registry() {
		return array(
			'impressions_count'        => array(
				'label'   => __( 'Recommendation Views', 'copilt-recommendations-for-woocommerce' ),
				'tooltip' => __( 'Number of recommended products shown to shoppers. Each recommended product counts once per widget view, so a widget showing 4 products counts as 4. Counted once at least half of the widget is visible.', 'copilt-recommendations-for-woocommerce' ),
				'format'  => 'count',
				'section' => 'widget_engagement',
			),
			'clicks_count'              => array(
				'label'   => __( 'Recommendation Clicks', 'copilt-recommendations-for-woocommerce' ),
				'tooltip' => __( 'Number of times a shopper clicked a recommended product in the widget.', 'copilt-recommendations-for-woocommerce' ),
				'format'  => 'count',
				'section' => 'widget_engagement',
			),
			'ctr'                       => array(
				'label'   => __( 'Recommendation Click Rate', 'copilt-recommendations-for-woocommerce' ),
				'tooltip' => __( 'Recommendation Clicks divided by Recommendation Views. Because each recommended product shown counts as one view, this is the share of shown products that were clicked.', 'copilt-recommendations-for-woocommerce' ),
				'format'  => 'percentage',
				'section' => 'widget_engagement',
			),
			'attributed_revenue'        => array(
				'label'   => __( 'Associated Revenue', 'copilt-recommendations-for-woocommerce' ),
				'tooltip' => __( 'Revenue from orders placed within 24 hours after a shopper added a bundle from the recommendation widget. Needs your store\'s cookie consent to allow statistics.', 'copilt-recommendations-for-woocommerce' ),
				'format'  => 'currency',
				'section' => 'revenue_impact',
			),
			'attributed_orders_count'   => array(
				'label'   => __( 'Associated Orders', 'copilt-recommendations-for-woocommerce' ),
				'tooltip' => __( 'Orders placed within 24 hours after a shopper added products to their cart from the recommendation widget\'s bundle offer. This shows association, not proof that the widget caused the order. Clicking a recommended product alone does not attribute an order.', 'copilt-recommendations-for-woocommerce' ),
				'format'  => 'count',
				'section' => 'revenue_impact',
			),
			'attribution_rate'          => array(
				'label'   => __( 'Associated Revenue Share', 'copilt-recommendations-for-woocommerce' ),
				'tooltip' => __( 'What percentage of your store\'s total revenue is associated with the recommendation widget.', 'copilt-recommendations-for-woocommerce' ),
				'format'  => 'percentage',
				'section' => 'revenue_impact',
			),
			'orders_revenue'            => array(
				'label'   => __( 'Total Revenue', 'copilt-recommendations-for-woocommerce' ),
				'tooltip' => __( 'Total order revenue for your store in the last 30 days. Excludes cancelled, refunded, and failed orders.', 'copilt-recommendations-for-woocommerce' ),
				'format'  => 'currency',
				'section' => 'revenue_impact',
			),
			'orders_count'              => array(
				'label'   => __( 'Total Orders', 'copilt-recommendations-for-woocommerce' ),
				'tooltip' => __( 'Total orders in the last 30 days. Excludes cancelled, refunded, and failed orders.', 'copilt-recommendations-for-woocommerce' ),
				'format'  => 'count',
				'section' => 'revenue_impact',
			),
			'bundle_add_to_cart_count'  => array(
				'label'   => __( 'Bundle Add-To-Carts', 'copilt-recommendations-for-woocommerce' ),
				'tooltip' => __( 'How many times shoppers clicked \'Add to cart\' from the recommendation widget.', 'copilt-recommendations-for-woocommerce' ),
				'format'  => 'count',
				'section' => 'shopping_impact',
			),
			'bundle_add_to_cart_value'  => array(
				'label'   => __( 'Widget Cart Value', 'copilt-recommendations-for-woocommerce' ),
				'tooltip' => __( 'Total value of products shoppers added to cart through the widget. Not all of these purchases completed.', 'copilt-recommendations-for-woocommerce' ),
				'format'  => 'currency',
				'section' => 'shopping_impact',
			),
			'bundle_products_added'     => array(
				'label'   => __( 'Products Added Via Widget', 'copilt-recommendations-for-woocommerce' ),
				'tooltip' => __( 'Number of individual products added to cart through the widget across all widget sessions.', 'copilt-recommendations-for-woocommerce' ),
				'format'  => 'count',
				'section' => 'shopping_impact',
			),
			// Catalog Maturity had no "?" tooltip anywhere on the Dashboard
			// before this round (render_catalog_quality_inline() only ever
			// rendered an inline descriptive sentence, no separate tooltip
			// affordance) -- this is a genuinely NEW canonical definition,
			// not an extraction of a pre-existing duplicate. Once authored
			// here, render_catalog_quality_inline() was given its own real
			// "?" tooltip reading from this SAME entry, so the Dashboard and
			// Ask Reco now share it from the moment it exists, rather than
			// the Dashboard side lagging behind as a second copy.
			'catalog_maturity'          => array(
				'label'   => __( 'Catalog Maturity', 'copilt-recommendations-for-woocommerce' ),
				'tooltip' => __( 'The percentage of your catalog that passes every quality check: a real product image, a descriptive (non-generic) title, and at least one category.', 'copilt-recommendations-for-woocommerce' ),
				'format'  => 'percentage',
				'section' => 'catalog_quality',
			),
			// Git closure round, independent-review finding: this was a
			// real, prominent (top-of-page Hero) omission the prior version
			// of this docblock didn't even acknowledge -- fits this
			// registry's own shape (a single, real, store-wide scalar
			// percentage) as well as any metric already above it. Reuses
			// the EXACT existing render_premium_hero() label/hint text
			// verbatim (never a fresh, second description of the same
			// score) -- see that method's own '.aicc-health-score__hint'
			// paragraph, now sourced from this same entry.
			'technical_readiness'      => array(
				'label'   => __( 'Technical Readiness', 'copilt-recommendations-for-woocommerce' ),
				'tooltip' => __( 'Setup only: connection, tracking, products, and Widget readiness. Not a business or sales measure.', 'copilt-recommendations-for-woocommerce' ),
				'format'  => 'percentage',
				'section' => 'technical_readiness',
			),
			// Git closure round, independent-review finding: the ONLY 3 of
			// Momentum's own internal counts actually SHOWN to the merchant
			// anywhere (render_momentum_inline()'s "Summary stat row") --
			// $stable (stable_count) is computed in that same method but
			// never individually displayed anywhere, so it is correctly NOT
			// registered here (this registry's own contract is "merchant-
			// facing," not "exists in a variable"). These 3 had no "?"
			// tooltip affordance before this round (the summary row is
			// plain composed sentences, e.g. "3 products rising") -- new
			// canonical definitions authored here, and render_momentum_
			// inline() given real "?" tooltips reading from these SAME
			// entries, matching the Catalog Maturity precedent above.
			// response_metric_picker() (AICC_Reco) only includes this
			// 'momentum' section when AICC_Settings::is_momentum_enabled()
			// is true -- these metrics don't exist on a Dashboard where the
			// feature itself is off, so neither does the picker entry
			// (Dashboard/Reco inventory parity, not a special case).
			'momentum_accelerating_count' => array(
				'label'   => __( 'Products Rising', 'copilt-recommendations-for-woocommerce' ),
				'tooltip' => __( 'Number of products whose order activity has picked up over your last 14 days compared to the previous 42 - an observed order-frequency signal, not a demand forecast.', 'copilt-recommendations-for-woocommerce' ),
				'format'  => 'count',
				'section' => 'momentum',
			),
			'momentum_decelerating_count' => array(
				'label'   => __( 'Products Declining', 'copilt-recommendations-for-woocommerce' ),
				'tooltip' => __( 'Number of products whose order activity has slowed down over your last 14 days compared to the previous 42 - an observed order-frequency signal, not a demand forecast.', 'copilt-recommendations-for-woocommerce' ),
				'format'  => 'count',
				'section' => 'momentum',
			),
			'momentum_insufficient_data_count' => array(
				'label'   => __( 'Products Without Enough History', 'copilt-recommendations-for-woocommerce' ),
				'tooltip' => __( "Number of products that don't yet have enough order history for Momentum to say whether their order activity is rising or declining.", 'copilt-recommendations-for-woocommerce' ),
				'format'  => 'count',
				'section' => 'momentum',
			),
		);
	}

	/**
	 * Same contract as resolve_metric_display() above, for the 3 Momentum
	 * aggregate-count metrics -- given the SAME $momentum_data shape
	 * render_momentum_inline() already receives from fetch_momentum_data()/
	 * get_momentum_snapshot(). Mirrors that method's own two real
	 * unavailable states (no data at all; zero total order activity seen
	 * yet) rather than inventing new ones.
	 */
	public static function resolve_momentum_metric_display( $key, $momentum_data ) {
		$field_by_key = array(
			'momentum_accelerating_count'       => 'accelerating_count',
			'momentum_decelerating_count'       => 'decelerating_count',
			'momentum_insufficient_data_count'  => 'insufficient_data_count',
		);
		$field = $field_by_key[ $key ] ?? null;
		if ( null === $field || ! is_array( $momentum_data ) ) {
			return array( 'available' => false, 'display' => __( '-', 'copilt-recommendations-for-woocommerce' ), 'reason' => 'momentum_unavailable' );
		}
		$accelerating = (int) ( $momentum_data['accelerating_count'] ?? 0 );
		$decelerating = (int) ( $momentum_data['decelerating_count'] ?? 0 );
		$stable       = (int) ( $momentum_data['stable_count'] ?? 0 );
		$insufficient = (int) ( $momentum_data['insufficient_data_count'] ?? 0 );
		if ( 0 === ( $accelerating + $decelerating + $stable + $insufficient ) ) {
			return array( 'available' => false, 'display' => __( '-', 'copilt-recommendations-for-woocommerce' ), 'reason' => 'momentum_no_order_history' );
		}
		return array( 'available' => true, 'display' => number_format_i18n( (int) ( $momentum_data[ $field ] ?? 0 ) ), 'reason' => null );
	}

	/**
	 * Same contract as resolve_metric_display() above, for
	 * 'technical_readiness' -- whose 5 real inputs are computed inline
	 * inside the private get_dashboard_context() and were never previously
	 * exposed to AICC_Reco. Deliberately does NOT call get_dashboard_
	 * context() itself (a large method with many unrelated fields and a
	 * live network-dependent shape) -- reuses the SAME cheap, already-
	 * public building blocks get_reco_context() already assembles for
	 * every other Ask Reco intent (AICC_API_Client::is_registered(),
	 * AICC_Onboarding::has_synced_catalog(), the widget-verification option
	 * read), plus the SAME already-cached $metrics_data (get_recommendation_
	 * metrics_snapshot()) every other metric resolver already receives, to
	 * derive $has_dashboard_data exactly the way render_analytics_zone()'s
	 * own "Live data" pill does -- never a second, independent Backend
	 * call. Always available (a pure function of local, always-known
	 * inputs -- no "unavailable" state exists for this metric, matching the
	 * Hero's own unconditional rendering).
	 */
	public static function resolve_technical_readiness_display( array $ctx, array $metrics_data ) {
		// CP2A-10 (item 8): $metrics_data is no longer used here at all --
		// $has_dashboard_data was removed from calculate_store_health_score()
		// entirely (see that function's own docblock). Left as a received
		// parameter for call-site compatibility with the rest of the
		// metric-resolver family (metric_registry()'s resolvers are all
		// called uniformly with ($ctx, $metrics_data)), but this metric no
		// longer reads it.
		// CP2A-14: reads AICC's own automatic technical verification, not
		// $ctx['widget_storefront_status'] (real shopper-traffic recency,
		// a genuinely different, ongoing-health question this round does
		// not change) -- see AICC_Onboarding::has_technical_verification()
		// and maybe_run_technical_verification()'s own docblock for why.
		$widget_verified_for_score = AICC_Onboarding::has_technical_verification();
		$score = self::calculate_store_health_score(
			! empty( $ctx['is_connected'] ),
			! empty( $ctx['tracking_enabled'] ) || self::explicit_shopper_optin_required(),
			! empty( $ctx['products_synced'] ),
			$widget_verified_for_score
		);
		return array( 'available' => true, 'display' => number_format_i18n( $score ) . '%', 'reason' => null );
	}

	/**
	 * Resolves the exact merchant-visible display value (and, when
	 * unavailable, a stable machine-readable reason code) for one of the 11
	 * Performance KPI metrics in metric_registry() above, given the SAME
	 * $data shape render_performance_section() already receives from
	 * fetch_dashboard_summary()/get_recommendation_metrics_snapshot()
	 * (`$summary['data']`).
	 *
	 * Required invariant (this round's own spec, section 7): "DASHBOARD
	 * VALUE == ASK RECO VALUE for the same metric at the same snapshot."
	 * This method deliberately reproduces render_performance_section()'s
	 * OWN existing availability/formatting rules line-for-line (ctr_
	 * available / attributed_data_available / attribution_rate_available /
	 * attribution_measurable / attribution_is_zero / attribution_shows_
	 * unavailable -- see that method's own extensive comments for the full
	 * history of each), rather than inventing a simplified approximation --
	 * a parity test (tests/reco/run_ask_reco_metric_picker_tests.php)
	 * asserts this method's output against render_performance_section()'s
	 * actual rendered HTML for the same fixture, specifically so any future
	 * change to one side that isn't mirrored to the other fails loudly
	 * instead of silently drifting.
	 *
	 * Returns array( 'available' => bool, 'display' => string, 'reason' =>
	 * string|null ). 'display' is the exact formatted value to show (real
	 * value when available, or the same em dash / "Not collecting" string
	 * the Dashboard card itself would show when not) -- 'reason' is a
	 * stable, translatable-by-the-CALLER machine code (never merchant-facing
	 * text itself), letting AICC_Reco phrase its own natural sentence around
	 * *why* a value is unavailable without duplicating that decision logic.
	 */
	/**
	 * Independent-review finding (Ask Reco Metric Picker round, 2026-08-29):
	 * render_performance_section() and resolve_metric_display() each
	 * declared their OWN copy of these three formatting closures -- byte-
	 * identical today, but two independent copies that could silently
	 * diverge on rounding/decimals/thousands-separator behavior in the
	 * future even though metric_registry() already guarantees label/
	 * tooltip text can never drift. Extracted to ONE shared method both
	 * call, so a future formatting change can only ever happen once, closing
	 * that drift risk structurally rather than by convention.
	 *
	 * Returns array( $fmt_int, $fmt_pct, $fmt_cur ) -- three closures,
	 * matching this method's own two real call sites' existing destructuring
	 * order.
	 */
	public static function metric_value_formatters() {
		$fmt_int  = function ( $n ) { return number_format_i18n( (int) $n ); };
		$fmt_pct  = function ( $f ) { return number_format_i18n( (float) $f * 100, 1 ) . '%'; };
		$currency = function_exists( 'get_woocommerce_currency_symbol' )
			? html_entity_decode( get_woocommerce_currency_symbol(), ENT_COMPAT | ENT_HTML5, 'UTF-8' )
			: '$';
		$fmt_cur = function ( $f ) use ( $currency ) { return $currency . "\u{00A0}" . number_format_i18n( (float) $f, 2 ); };
		return array( $fmt_int, $fmt_pct, $fmt_cur );
	}

	public static function resolve_metric_display( $key, array $data ) {
		list( $fmt_int, $fmt_pct, $fmt_cur ) = self::metric_value_formatters();

		$em_dash = __( '-', 'copilt-recommendations-for-woocommerce' );

		// Same three shared attribution flags render_performance_section()
		// itself computes once and reuses across attributed_revenue/
		// attributed_orders_count/attribution_rate -- see that method's own
		// comments (searchable there for "attribution_shows_unavailable")
		// for the full reasoning behind each condition.
		$attribution_measurable     = AICC_Consent::tracking_configured();
		$attributed_data_available  = isset( $data['attributed_revenue'] ) && $data['attributed_revenue'] !== null;
		$attribution_rate_available = isset( $data['attribution_rate'] ) && $data['attribution_rate'] !== null;
		$attribution_is_zero        = $attributed_data_available && 0 === (int) ( $data['attributed_orders_count'] ?? 0 );
		$attribution_shows_unavailable = $attribution_is_zero && ! $attribution_measurable;
		$not_collecting_reason      = ( self::get( 'tracking_enabled' ) === '1' ) ? 'not_collecting_no_consent' : 'not_collecting_paused';

		switch ( $key ) {
			case 'impressions_count':
				return array( 'available' => true, 'display' => $fmt_int( $data['impressions_count'] ?? 0 ), 'reason' => null );

			case 'clicks_count':
				return array( 'available' => true, 'display' => $fmt_int( $data['clicks_count'] ?? 0 ), 'reason' => null );

			case 'ctr':
				$ctr_available = isset( $data['ctr'] ) && $data['ctr'] !== null;
				if ( ! $ctr_available ) {
					return array( 'available' => false, 'display' => $em_dash, 'reason' => 'no_impressions_yet' );
				}
				return array( 'available' => true, 'display' => $fmt_pct( $data['ctr'] ), 'reason' => null );

			case 'attributed_revenue':
				if ( ! $attributed_data_available ) {
					return array( 'available' => false, 'display' => $em_dash, 'reason' => 'attribution_not_run_yet' );
				}
				if ( $attribution_shows_unavailable ) {
					return array( 'available' => false, 'display' => __( 'Not collecting', 'copilt-recommendations-for-woocommerce' ), 'reason' => $not_collecting_reason );
				}
				return array( 'available' => true, 'display' => $fmt_cur( $data['attributed_revenue'] ), 'reason' => null );

			case 'attributed_orders_count':
				if ( ! $attributed_data_available ) {
					return array( 'available' => false, 'display' => $em_dash, 'reason' => 'attribution_not_run_yet' );
				}
				if ( $attribution_shows_unavailable ) {
					return array( 'available' => false, 'display' => __( 'Not collecting', 'copilt-recommendations-for-woocommerce' ), 'reason' => $not_collecting_reason );
				}
				return array( 'available' => true, 'display' => $fmt_int( $data['attributed_orders_count'] ?? 0 ), 'reason' => null );

			case 'attribution_rate':
				if ( ! $attribution_rate_available ) {
					// The Backend sends a null share for two reasons: nothing was sold in the period, or attribution has not run for this store yet
					// (for example, orders that arrived only through the historical import). With revenue in the period it can only be the second.
					$has_period_revenue = (float) ( $data['orders_revenue'] ?? 0 ) > 0;
					return array( 'available' => false, 'display' => $em_dash, 'reason' => $has_period_revenue ? 'attribution_not_run_yet' : 'no_revenue_yet_this_period' );
				}
				if ( $attribution_shows_unavailable ) {
					return array( 'available' => false, 'display' => __( 'Not collecting', 'copilt-recommendations-for-woocommerce' ), 'reason' => $not_collecting_reason );
				}
				return array( 'available' => true, 'display' => $fmt_pct( $data['attribution_rate'] ), 'reason' => null );

			case 'orders_revenue':
				return array( 'available' => true, 'display' => $fmt_cur( $data['orders_revenue'] ?? 0 ), 'reason' => null );

			case 'orders_count':
				return array( 'available' => true, 'display' => $fmt_int( $data['orders_count'] ?? 0 ), 'reason' => null );

			case 'bundle_add_to_cart_count':
				return array( 'available' => true, 'display' => $fmt_int( $data['bundle_add_to_cart_count'] ?? 0 ), 'reason' => null );

			case 'bundle_add_to_cart_value':
				return array( 'available' => true, 'display' => $fmt_cur( $data['bundle_add_to_cart_value'] ?? 0 ), 'reason' => null );

			case 'bundle_products_added':
				return array( 'available' => true, 'display' => $fmt_int( $data['bundle_products_added'] ?? 0 ), 'reason' => null );

			default:
				return array( 'available' => false, 'display' => $em_dash, 'reason' => 'unknown_metric' );
		}
	}

	/**
	 * Same contract as resolve_metric_display() above, for the one metric
	 * (catalog_maturity) whose data lives in a genuinely different snapshot
	 * shape (get_catalog_quality_snapshot()'s own `sufficient_data`/
	 * `maturity_score` fields, not $summary['data']) -- kept as a separate
	 * method rather than overloading resolve_metric_display()'s single
	 * $data parameter with two unrelated shapes.
	 *
	 * Rounding deliberately matches render_catalog_quality_inline()'s own
	 * existing `round( (float) $maturity * 100 )` (a whole-number percent,
	 * no decimal) -- NOT resolve_metric_display()'s $fmt_pct (1-decimal) --
	 * so this stays a genuine extraction of that method's real behavior,
	 * not a new, subtly-different rounding rule.
	 */
	public static function resolve_catalog_maturity_display( $catalog_data ) {
		if ( ! is_array( $catalog_data ) || empty( $catalog_data['sufficient_data'] ) ) {
			return array( 'available' => false, 'display' => __( '-', 'copilt-recommendations-for-woocommerce' ), 'reason' => 'catalog_scan_running' );
		}
		$maturity = $catalog_data['maturity_score'];
		if ( null === $maturity ) {
			return array( 'available' => false, 'display' => __( '-', 'copilt-recommendations-for-woocommerce' ), 'reason' => 'catalog_scan_running' );
		}
		$pct = round( (float) $maturity * 100 );
		return array( 'available' => true, 'display' => number_format_i18n( $pct ) . '%', 'reason' => null );
	}

	// -------------------------------------------------------------------------
	// Trend Intelligence (RFC's original PR3 -- Ask Reco market-trend intents).
	// Calls ONLY the AICC Backend's own PR2.5 API (/v2/trend-intelligence/*),
	// via the SAME AICC_API_Client::get_base_url()/get_auth_headers()/
	// is_registered() this whole file already uses for every other Backend
	// call -- never a second, parallel client stack, and never a direct call
	// to TrendPulse (this Plugin has no TrendPulse credential and must never
	// be given one; TrendPulse is never named in any of this code or in any
	// merchant-facing string).
	//
	// No Plugin-side transient cache wraps these calls, unlike
	// get_recommendation_metrics_snapshot()/get_catalog_quality_snapshot()
	// above (whose Backend endpoints have no caching of their own) --
	// TrendQueryService on the Backend already does cache-first internally
	// (docs/trend-intelligence-phase2-implementation-plan.md §10); a second,
	// Plugin-side cache layer here would duplicate Backend logic this round's
	// own instructions explicitly forbid duplicating. `data.cache_hit` in a
	// successful response IS the real, Backend-computed freshness signal --
	// AICC_Reco's own composers read that field directly rather than
	// re-deriving freshness locally.
	// -------------------------------------------------------------------------

	/**
	 * Master kill switch for every Trend Intelligence Ask Reco intent --
	 * matches AICC_Recommendation_Cache::is_enabled()'s own precedent
	 * exactly (constant override, then a filter, default false): activating
	 * or updating this plugin build must not, by itself, start calling the
	 * Backend's Trend Intelligence API for any Store. The Backend's OWN
	 * TREND_INTELLIGENCE_ENABLED/TREND_MANUAL_SEARCH_ENABLED/
	 * TREND_WATCHLIST_ENABLED flags (all also default false) are a SECOND,
	 * independent gate this Plugin cannot see or control -- even with this
	 * Plugin-side flag on, a Backend response of
	 * {"error": "trend_intelligence_not_enabled"} (etc.) is a normal,
	 * expected, gracefully-handled outcome, never a bug -- see
	 * classify_trend_intelligence_response() below.
	 */
	public static function is_trend_intelligence_enabled() {
		if ( defined( 'AICC_TREND_INTELLIGENCE_ENABLED' ) ) {
			return (bool) AICC_TREND_INTELLIGENCE_ENABLED;
		}
		return (bool) apply_filters( 'aicc_trend_intelligence_enabled', false );
	}

	/**
	 * Stage 1B-R2 Momentum dashboard section kill switch. Same
	 * constant-then-filter pattern as is_trend_intelligence_enabled() above,
	 * defaulting OFF: Momentum's statistical mechanism is validated (see
	 * aicc-backend's docs/research/momentum-r2/01-calibration-report.md),
	 * but has never been exposed to a real merchant, so a safe default that
	 * requires deliberate opt-in (a constant in wp-config.php, or a filter)
	 * is the right V1 posture -- not because the feature is unsafe, but
	 * because "never seen by a real merchant yet" always warrants a
	 * deliberate rollout decision, not an automatic one.
	 */
	public static function is_momentum_enabled() {
		if ( defined( 'AICC_MOMENTUM_ENABLED' ) ) {
			return (bool) AICC_MOMENTUM_ENABLED;
		}
		return (bool) apply_filters( 'aicc_momentum_enabled', false );
	}

	/**
	 * Default market-query parameters this Plugin build resolves for a
	 * manual trend check. The Backend's PR2.5 API requires geo/timeframe/
	 * trend_type as explicit, required, caller-supplied fields -- it does
	 * not itself infer them from store context (the RFC's own original §3
	 * step 4 aspiration was never built into PR2.5's actual API contract;
	 * see docs/trend-intelligence-integration-rfc.md's PR2.5 section).
	 * Store-locale-aware resolution (deriving `geo` from the store's own
	 * configured market) is a documented future enhancement, not built on
	 * either side today -- these are fixed, honest, explicitly-labeled
	 * defaults (the same "US / trailing 90 days / balanced weighting"
	 * shape already used throughout the Backend's own test fixtures), never
	 * presented to a merchant as personalized.
	 */
	public static function get_trend_query_defaults() {
		return array(
			'geo'        => 'US',
			'timeframe'  => 'today 3-m',
			'trend_type' => 'balanced',
			'k'          => 3,
		);
	}

	/**
	 * PR4a (Dashboard Foundation, 2026-08-13) addition -- mirrors the Backend's own
	 * closed `PRODUCT_IDEA_STATUSES` vocabulary
	 * (app/trend_intelligence/contracts.py) so the Plugin can validate a
	 * status value BEFORE ever sending it to the Backend, rather than
	 * relying solely on the Backend's own rejection of an invalid one.
	 * Duplicated here deliberately (not fetched from the Backend at
	 * runtime) -- this is a small, stable, documented enum, the same
	 * "mirror a closed vocabulary" precedent AICC_Reco's own
	 * trend_trajectory_label()/trend_signal_label() already establish for
	 * their own bounded fields.
	 */
	public static function trend_product_idea_statuses() {
		return array( 'considering', 'researching', 'testing', 'planned', 'added_to_catalog', 'rejected', 'archived' );
	}

	/**
	 * PR4a (Dashboard Foundation, 2026-08-13) addition -- mirrors the Backend's own
	 * `PRODUCT_IDEA_VALID_TRANSITIONS` map (same file as above) so the
	 * Dashboard's own status-change dropdown only ever offers a transition
	 * the Backend will actually accept -- an honest UI, not merely relying
	 * on the Backend's own 409 rejection for an invalid choice the
	 * merchant should never have been offered in the first place.
	 */
	public static function trend_product_idea_valid_transitions( $current_status ) {
		$map = array(
			'considering'      => array( 'researching', 'testing', 'planned', 'added_to_catalog', 'rejected', 'archived' ),
			'researching'      => array( 'testing', 'planned', 'added_to_catalog', 'rejected', 'archived' ),
			'testing'          => array( 'planned', 'added_to_catalog', 'rejected', 'archived' ),
			'planned'          => array( 'added_to_catalog', 'rejected', 'archived' ),
			'added_to_catalog' => array(),
			'rejected'         => array(),
			'archived'         => array(),
		);
		return $map[ $current_status ] ?? array();
	}

	/**
	 * Classifies a wp_remote_* result against the Backend's own documented
	 * three-shape contract (docs/api.md's "two distinct error body shapes"
	 * note, plus the 200-with-status-failed body TrendQueryService itself
	 * produces):
	 *   1. Application errors  -- HTTP non-200, `detail` is a dict with an
	 *      `error` code -- returned as `error_code` directly.
	 *   2. Framework validation -- HTTP 422, `detail` is a LIST of Pydantic
	 *      error objects -- returned as the fixed sentinel `error_code` =
	 *      'validation_error' (never the raw list; see
	 *      AICC_API_Client::extract_error_message()'s own debug-log-only
	 *      contract).
	 *   3. Upstream-normalized failure -- HTTP 200, but the body's own
	 *      `status` field is `"failed"`/`"no_usable_market_data"` rather
	 *      than a genuine success -- returned as that status, never treated
	 *      as a transport-level success. ONLY interpreted when
	 *      $interpret_outcome_status is true -- passed true ONLY for the
	 *      two endpoints that actually return this outcome shape
	 *      (create/refresh a trend query). Every OTHER PR2.5 endpoint
	 *      (Product Ideas, jobs) has its own, differently-shaped `status`
	 *      field (job lifecycle status, never a trend-check outcome) and
	 *      must never be run through this interpretation -- doing so was a
	 *      real bug caught during this round's own implementation (a job's
	 *      `status: "failed"` is a completely different fact than a trend
	 *      check's `status: "failed"`).
	 * Every branch also carries a `debug_message` for AICC_Reco's own
	 * Debug-Mode-gated internal logging ONLY -- never merchant-facing.
	 */
	public static function classify_trend_intelligence_response( $response, $interpret_outcome_status = false ) {
		if ( is_wp_error( $response ) ) {
			return array(
				'status'        => 'network_error',
				'debug_message' => $response->get_error_message(),
			);
		}

		$code     = (int) wp_remote_retrieve_response_code( $response );
		$raw_body = wp_remote_retrieve_body( $response );
		$data     = json_decode( $raw_body, true );

		if ( 200 === $code || 201 === $code || 202 === $code ) {
			if ( ! is_array( $data ) ) {
				return array(
					'status'        => 'http_error',
					'code'          => $code,
					'debug_message' => AICC_API_Client::extract_error_message( $raw_body, $code ),
				);
			}
			if ( $interpret_outcome_status && isset( $data['status'] ) ) {
				$body_status = (string) $data['status'];
				if ( 'no_usable_market_data' === $body_status ) {
					return array( 'status' => 'no_usable_market_data', 'data' => $data );
				}
				if ( 'failed' === $body_status ) {
					return array(
						'status'     => 'upstream_failed',
						'error_code' => isset( $data['error_code'] ) ? (string) $data['error_code'] : 'unknown',
						'data'       => $data,
					);
				}
			}
			return array( 'status' => 'ok', 'data' => $data );
		}

		if ( is_array( $data ) && isset( $data['detail'] ) ) {
			if ( is_array( $data['detail'] ) && isset( $data['detail'][0] ) && is_array( $data['detail'][0] ) ) {
				return array(
					'status'        => 'validation_error',
					'error_code'    => 'validation_error',
					'code'          => $code,
					'debug_message' => AICC_API_Client::extract_error_message( $raw_body, $code ),
				);
			}
			if ( is_array( $data['detail'] ) && ! empty( $data['detail']['error'] ) ) {
				return array(
					'status'        => 'application_error',
					'error_code'    => (string) $data['detail']['error'],
					'code'          => $code,
					'debug_message' => isset( $data['detail']['message'] ) ? (string) $data['detail']['message'] : '',
				);
			}
		}

		return array(
			'status'        => 'http_error',
			'code'          => $code,
			'debug_message' => AICC_API_Client::extract_error_message( $raw_body, $code ),
		);
	}

	/** Shared JSON POST/DELETE headers -- Content-Type added on top of the standard auth header set. */
	private static function trend_intelligence_json_headers() {
		return AICC_API_Client::get_auth_headers( array( 'Content-Type' => 'application/json' ) );
	}

	/**
	 * POST /v2/trend-intelligence/queries -- create/run a manual trend
	 * query. $params: query, geo, timeframe, trend_type, k, execution_mode,
	 * already_normalized (all optional except `query`; missing fields fall
	 * back to get_trend_query_defaults()). Returns
	 * classify_trend_intelligence_response()'s own array shape, with
	 * $interpret_outcome_status=true (this endpoint returns a real
	 * TrendQueryOutcome, per docs/api.md).
	 */
	public static function fetch_trend_query( array $params ) {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'status' => 'unconfigured' );
		}
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'status' => 'unconfigured' ); // Commercial dormancy.
		}
		if ( ! self::is_trend_intelligence_enabled() ) {
			return array( 'status' => 'plugin_disabled' );
		}

		$defaults = self::get_trend_query_defaults();
		$body     = array(
			'query'              => (string) ( $params['query'] ?? '' ),
			'geo'                => (string) ( $params['geo'] ?? $defaults['geo'] ),
			'timeframe'          => (string) ( $params['timeframe'] ?? $defaults['timeframe'] ),
			'trend_type'         => (string) ( $params['trend_type'] ?? $defaults['trend_type'] ),
			'k'                  => (int) ( $params['k'] ?? $defaults['k'] ),
			'execution_mode'     => (string) ( $params['execution_mode'] ?? 'live_only' ),
			'already_normalized' => (bool) ( $params['already_normalized'] ?? false ),
		);

		$response = wp_remote_post(
			AICC_API_Client::get_base_url() . '/v2/trend-intelligence/queries',
			array(
				'timeout' => 15,
				'headers' => self::trend_intelligence_json_headers(),
				'body'    => wp_json_encode( $body ),
			)
		);

		return self::classify_trend_intelligence_response( $response, true );
	}

	/** GET /v2/trend-intelligence/queries/{id} -- read-only, no outcome-status interpretation (this endpoint has none). */
	public static function fetch_trend_query_by_id( $trend_query_id ) {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'status' => 'unconfigured' );
		}
		if ( ! self::is_trend_intelligence_enabled() ) {
			return array( 'status' => 'plugin_disabled' );
		}

		$response = wp_remote_get(
			AICC_API_Client::get_base_url() . '/v2/trend-intelligence/queries/' . rawurlencode( $trend_query_id ),
			array(
				'timeout' => 10,
				'headers' => AICC_API_Client::get_auth_headers(),
			)
		);

		return self::classify_trend_intelligence_response( $response, false );
	}

	/** POST /v2/trend-intelligence/queries/{id}/refresh -- forces a fresh check, bypassing cache. Real TrendQueryOutcome shape, same as fetch_trend_query(). */
	public static function fetch_trend_query_refresh( $trend_query_id, array $params = array() ) {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'status' => 'unconfigured' );
		}
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'status' => 'unconfigured' ); // Commercial dormancy.
		}
		if ( ! self::is_trend_intelligence_enabled() ) {
			return array( 'status' => 'plugin_disabled' );
		}

		$defaults = self::get_trend_query_defaults();
		$body     = array(
			'k'                  => (int) ( $params['k'] ?? $defaults['k'] ),
			'execution_mode'     => (string) ( $params['execution_mode'] ?? 'live_only' ),
			'already_normalized' => (bool) ( $params['already_normalized'] ?? false ),
		);

		$response = wp_remote_post(
			AICC_API_Client::get_base_url() . '/v2/trend-intelligence/queries/' . rawurlencode( $trend_query_id ) . '/refresh',
			array(
				'timeout' => 15,
				'headers' => self::trend_intelligence_json_headers(),
				'body'    => wp_json_encode( $body ),
			)
		);

		return self::classify_trend_intelligence_response( $response, true );
	}

	/** POST /v2/trend-intelligence/product-ideas -- create (or return the existing active) Product Idea. $run_check mirrors the Backend's own ?run_check= query param. */
	public static function fetch_trend_product_idea_create( array $params, $run_check = true ) {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'status' => 'unconfigured' );
		}
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'status' => 'unconfigured' ); // Commercial dormancy.
		}
		if ( ! self::is_trend_intelligence_enabled() ) {
			return array( 'status' => 'plugin_disabled' );
		}

		$defaults = self::get_trend_query_defaults();
		$body     = array(
			'name'             => (string) ( $params['name'] ?? '' ),
			'normalized_query' => (string) ( $params['normalized_query'] ?? '' ),
			'original_locale'  => (string) ( $params['original_locale'] ?? 'en' ),
			'market'           => (string) ( $params['market'] ?? $defaults['geo'] ),
			'timeframe'        => (string) ( $params['timeframe'] ?? $defaults['timeframe'] ),
			'trend_type'       => (string) ( $params['trend_type'] ?? $defaults['trend_type'] ),
			'k'                => (int) ( $params['k'] ?? $defaults['k'] ),
			'execution_mode'   => (string) ( $params['execution_mode'] ?? 'live_only' ),
		);
		if ( ! empty( $params['merchant_note'] ) ) {
			$body['merchant_note'] = (string) $params['merchant_note'];
		}

		$url = AICC_API_Client::get_base_url() . '/v2/trend-intelligence/product-ideas?run_check=' . ( $run_check ? 'true' : 'false' );
		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 15,
				'headers' => self::trend_intelligence_json_headers(),
				'body'    => wp_json_encode( $body ),
			)
		);

		// Not outcome-status-interpreted: a ProductIdeaResponse's OWN
		// top-level shape has no "status" field at all -- its OPTIONAL
		// nested `last_check_outcome.status` (present only when a check
		// ran) is read directly by the Reco composer, never by this
		// generic classifier.
		return self::classify_trend_intelligence_response( $response, false );
	}

	/** POST /v2/trend-intelligence/product-ideas/{id}/watch */
	public static function fetch_trend_product_idea_watch( $product_idea_id ) {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'status' => 'unconfigured' );
		}
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'status' => 'unconfigured' ); // Commercial dormancy.
		}
		if ( ! self::is_trend_intelligence_enabled() ) {
			return array( 'status' => 'plugin_disabled' );
		}

		$response = wp_remote_post(
			AICC_API_Client::get_base_url() . '/v2/trend-intelligence/product-ideas/' . rawurlencode( $product_idea_id ) . '/watch',
			array(
				'timeout' => 10,
				'headers' => self::trend_intelligence_json_headers(),
				'body'    => '',
			)
		);

		return self::classify_trend_intelligence_response( $response, false );
	}

	/**
	 * PR4a (Dashboard Foundation, 2026-08-13) addition -- un-watch mirrors
	 * fetch_trend_product_idea_watch() above exactly, except the Backend's
	 * own route (docs/api.md) is DELETE, not POST -- wp_remote_request()
	 * (rather than a dedicated wp_remote_delete(), which WordPress core
	 * does not provide) is this codebase's own existing convention for a
	 * non-GET/POST HTTP verb.
	 */
	public static function fetch_trend_product_idea_unwatch( $product_idea_id ) {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'status' => 'unconfigured' );
		}
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'status' => 'unconfigured' ); // Commercial dormancy.
		}
		if ( ! self::is_trend_intelligence_enabled() ) {
			return array( 'status' => 'plugin_disabled' );
		}

		$response = wp_remote_request(
			AICC_API_Client::get_base_url() . '/v2/trend-intelligence/product-ideas/' . rawurlencode( $product_idea_id ) . '/watch',
			array(
				'method'  => 'DELETE',
				'timeout' => 10,
				'headers' => self::trend_intelligence_json_headers(),
			)
		);

		return self::classify_trend_intelligence_response( $response, false );
	}

	/**
	 * PR4a (Dashboard Foundation, 2026-08-13) addition -- GET /v2/trend-intelligence/
	 * product-ideas, optionally filtered server-side by the Backend's own
	 * `?status=` query param (one of the 7 PRODUCT_IDEA_STATUSES the
	 * Backend itself validates -- an invalid value is rejected by the
	 * Backend as a 400, never silently ignored). Not outcome-status-
	 * interpreted: `ProductIdeaListResponse` is a plain `{product_ideas:
	 * [...]}` wrapper, no top-level `status` field of any kind.
	 */
	public static function fetch_trend_product_idea_list( $status = '' ) {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'status' => 'unconfigured' );
		}
		if ( ! self::is_trend_intelligence_enabled() ) {
			return array( 'status' => 'plugin_disabled' );
		}

		$url = AICC_API_Client::get_base_url() . '/v2/trend-intelligence/product-ideas';
		if ( '' !== $status ) {
			$url .= '?status=' . rawurlencode( $status );
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 10,
				'headers' => AICC_API_Client::get_auth_headers(),
			)
		);

		return self::classify_trend_intelligence_response( $response, false );
	}

	/**
	 * PR4a (Dashboard Foundation, 2026-08-13) addition -- POST /v2/trend-intelligence/
	 * product-ideas/{id}/transition. $status must already be one of the 7
	 * Backend-validated `PRODUCT_IDEA_STATUSES` values -- this function
	 * does not itself whitelist it (the caller, `AICC_Trend_Intelligence`,
	 * does, matching every other Trend Intelligence fetch wrapper's own
	 * "thin HTTP wrapper, no re-implemented validation" discipline); an
	 * invalid value is safely rejected by the Backend as a structured
	 * application_error, never a crash.
	 */
	public static function fetch_trend_product_idea_transition( $product_idea_id, $status ) {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'status' => 'unconfigured' );
		}
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'status' => 'unconfigured' ); // Commercial dormancy.
		}
		if ( ! self::is_trend_intelligence_enabled() ) {
			return array( 'status' => 'plugin_disabled' );
		}

		$response = wp_remote_post(
			AICC_API_Client::get_base_url() . '/v2/trend-intelligence/product-ideas/' . rawurlencode( $product_idea_id ) . '/transition',
			array(
				'timeout' => 10,
				'headers' => self::trend_intelligence_json_headers(),
				'body'    => wp_json_encode( array( 'status' => (string) $status ) ),
			)
		);

		return self::classify_trend_intelligence_response( $response, false );
	}

	/**
	 * PR4a (Dashboard Foundation, 2026-08-13) addition -- POST /v2/trend-intelligence/
	 * product-ideas/{id}/refresh -- re-runs the trend check for an
	 * EXISTING, already-saved Product Idea (distinct from
	 * fetch_trend_query_refresh(), which refreshes a bare trend query by
	 * its own id). Not outcome-status-interpreted at the top level for the
	 * exact same reason fetch_trend_product_idea_create() isn't: the
	 * response is a `ProductIdeaResponse`, whose own nested
	 * `last_check_outcome` (present since this call always triggers a
	 * check) is read directly by the caller.
	 */
	public static function fetch_trend_product_idea_refresh( $product_idea_id, array $params = array() ) {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'status' => 'unconfigured' );
		}
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'status' => 'unconfigured' ); // Commercial dormancy.
		}
		if ( ! self::is_trend_intelligence_enabled() ) {
			return array( 'status' => 'plugin_disabled' );
		}

		$defaults = self::get_trend_query_defaults();
		$body     = array(
			'k'              => (int) ( $params['k'] ?? $defaults['k'] ),
			'execution_mode' => (string) ( $params['execution_mode'] ?? 'live_only' ),
		);

		$response = wp_remote_post(
			AICC_API_Client::get_base_url() . '/v2/trend-intelligence/product-ideas/' . rawurlencode( $product_idea_id ) . '/refresh',
			array(
				'timeout' => 15,
				'headers' => self::trend_intelligence_json_headers(),
				'body'    => wp_json_encode( $body ),
			)
		);

		return self::classify_trend_intelligence_response( $response, false );
	}

	/**
	 * PR4a (Dashboard Foundation, 2026-08-13) addition -- POST /v2/trend-intelligence/
	 * jobs/watchlist-refresh. Enqueues (or idempotently returns the
	 * already-active) `trend_watchlist_refresh` job for this store -- the
	 * Backend's own `uq_active_job` guarantee (see
	 * app/trend_intelligence/jobs/processors.py's own doc-comment) means a
	 * second click while one is already queued/running is always a safe
	 * no-op, never a duplicate. This function only ever ENQUEUES on
	 * explicit merchant action (a Dashboard button click) -- nothing in
	 * this Plugin ever calls it on a schedule, timer, or page load.
	 */
	public static function fetch_trend_watchlist_refresh_enqueue() {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'status' => 'unconfigured' );
		}
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'status' => 'unconfigured' ); // Commercial dormancy.
		}
		if ( ! self::is_trend_intelligence_enabled() ) {
			return array( 'status' => 'plugin_disabled' );
		}

		$response = wp_remote_post(
			AICC_API_Client::get_base_url() . '/v2/trend-intelligence/jobs/watchlist-refresh',
			array(
				'timeout' => 10,
				'headers' => self::trend_intelligence_json_headers(),
				'body'    => '',
			)
		);

		return self::classify_trend_intelligence_response( $response, false );
	}

	/**
	 * PR5b (Catalog Radar Controls & Progress) addition -- POST
	 * /v2/trend-intelligence/jobs/catalog-radar-scan (Backend PR5a). Enqueues
	 * (or idempotently returns the already-active) `trend_catalog_family_scan`
	 * job for this store -- mirrors fetch_trend_watchlist_refresh_enqueue()
	 * immediately above exactly, same `uq_active_job` idempotency guarantee,
	 * same "no request body" shape. Deliberately sends NO body and accepts NO
	 * parameters of any kind -- the Backend's own route (see its own
	 * docs/api.md, read-only reference) takes no caller-suppliable scan
	 * bounds by design ("the caller cannot supply or inflate scan limits");
	 * this function does not invent a parameter the Backend would just
	 * ignore. Called ONLY on explicit merchant action (see
	 * AICC_Trend_Intelligence::run_enqueue_catalog_radar_scan()) -- nothing
	 * in this Plugin ever calls it on a schedule, timer, or page load.
	 */
	public static function fetch_trend_catalog_radar_scan_enqueue() {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'status' => 'unconfigured' );
		}
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'status' => 'unconfigured' ); // Commercial dormancy.
		}
		if ( ! self::is_trend_intelligence_enabled() ) {
			return array( 'status' => 'plugin_disabled' );
		}

		$response = wp_remote_post(
			AICC_API_Client::get_base_url() . '/v2/trend-intelligence/jobs/catalog-radar-scan',
			array(
				'timeout' => 10,
				'headers' => self::trend_intelligence_json_headers(),
				'body'    => '',
			)
		);

		return self::classify_trend_intelligence_response( $response, false );
	}

	/**
	 * PR4a (Dashboard Foundation, 2026-08-13) addition -- GET /v2/trend-intelligence/
	 * jobs/{job_id}. Called ONLY on an explicit merchant "Check status"
	 * click (see AICC_Trend_Intelligence's own admin_init dispatcher) --
	 * never on an automatic timer/interval/polling loop, per this round's
	 * own explicit "no schedules or polling loops" constraint.
	 * `TrendJobStatusResponse.error_message` is a free-form,
	 * Backend-internal string (unlike every other bounded field this
	 * function's siblings return) -- the caller must never surface it to a
	 * merchant; only the bounded `status`/`outcome_status` enum values are
	 * safe to display.
	 *
	 * PR5b (Catalog Radar Controls & Progress) reuse note: this SAME
	 * function, unmodified, is also called by
	 * AICC_Trend_Intelligence::run_check_catalog_radar_job_status() for a
	 * `trend_catalog_family_scan` job id -- the Backend's own `GET
	 * /jobs/{job_id}` route is generic across every `trend_%` job type (its
	 * own docs/api.md, read-only reference), so no second, near-duplicate
	 * fetch function was added for this. The response additionally carries
	 * `products_considered`/`products_skipped`/`families_formed`/
	 * `families_queried`/`families_succeeded`/`families_cache_hit`/
	 * `families_no_data_or_failed`/`families_quota_blocked`/
	 * `products_matched`/`bounds_reached`/`max_products_per_job`/
	 * `max_families_per_job`/`max_products_per_family` for that job type
	 * (all `null` for every other job type) -- every one of these is a
	 * bounded integer/boolean, never raw checkpoint JSON, and
	 * `products_considered`/`products_matched` are NOT distinct-product
	 * counts (the Backend's own docs/api.md: a product mapped to multiple
	 * categories is intentionally counted once per category) -- the
	 * renderer must never present them as such.
	 */
	public static function fetch_trend_job_status( $job_id ) {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'status' => 'unconfigured' );
		}
		if ( ! self::is_trend_intelligence_enabled() ) {
			return array( 'status' => 'plugin_disabled' );
		}

		$response = wp_remote_get(
			AICC_API_Client::get_base_url() . '/v2/trend-intelligence/jobs/' . rawurlencode( $job_id ),
			array(
				'timeout' => 10,
				'headers' => AICC_API_Client::get_auth_headers(),
			)
		);

		return self::classify_trend_intelligence_response( $response, false );
	}

	/**
	 * PR4b (Dashboard Data Integration) addition -- GET /v2/trend-intelligence/queries.
	 * Paginated, tenant-scoped listing of persisted trend queries (Backend
	 * PR3.5, gated on the Backend's own `trend_dashboard_enabled` flag --
	 * this Plugin cannot see or control that flag; a 403
	 * `trend_dashboard_not_enabled` is a normal, gracefully-handled outcome,
	 * see safe_error_message()). Not outcome-status-interpreted:
	 * `TrendQueryListResponse`'s own top-level shape is a plain
	 * `{trend_queries, total_count, limit, offset, has_more}` wrapper, no
	 * `status` field -- each item's OWN nested `latest_result.status` (when
	 * present) is read directly by the renderer, exactly like
	 * fetch_trend_product_idea_list()'s own items already are.
	 * $limit/$offset are cast to int here (defense in depth) -- the caller
	 * (AICC_Trend_Intelligence) is responsible for clamping them to sane,
	 * bounded values before calling this, matching the Backend's own
	 * documented bounds (limit 1-100).
	 */
	public static function fetch_trend_query_list( $limit = 20, $offset = 0 ) {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'status' => 'unconfigured' );
		}
		if ( ! self::is_trend_intelligence_enabled() ) {
			return array( 'status' => 'plugin_disabled' );
		}

		$url = AICC_API_Client::get_base_url() . '/v2/trend-intelligence/queries?limit=' . (int) $limit . '&offset=' . (int) $offset;
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 10,
				'headers' => AICC_API_Client::get_auth_headers(),
			)
		);

		return self::classify_trend_intelligence_response( $response, false );
	}

	/**
	 * PR4b addition -- GET /v2/trend-intelligence/watchlist. Authoritative
	 * watchlist listing (Backend PR3.5) -- this is what replaces this
	 * Plugin's own PR4a-era local "last dashboard action" bookkeeping
	 * entirely (see AICC_Trend_Intelligence::LAST_ACTIONS_OPTION's own
	 * updated doc-comment). $is_active=true (default) is the CURRENT
	 * watchlist; false is un-watched history -- the Backend has no single
	 * call returning both at once (a documented Backend-side limitation,
	 * see its own docs/api.md), so rendering "the complete tenant
	 * watchlist" (both states, clearly distinguished) requires calling
	 * this twice.
	 */
	public static function fetch_trend_watchlist_list( $is_active = true, $limit = 20, $offset = 0 ) {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'status' => 'unconfigured' );
		}
		if ( ! self::is_trend_intelligence_enabled() ) {
			return array( 'status' => 'plugin_disabled' );
		}

		$url = AICC_API_Client::get_base_url() . '/v2/trend-intelligence/watchlist?is_active=' . ( $is_active ? 'true' : 'false' ) . '&limit=' . (int) $limit . '&offset=' . (int) $offset;
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 10,
				'headers' => AICC_API_Client::get_auth_headers(),
			)
		);

		return self::classify_trend_intelligence_response( $response, false );
	}

	/**
	 * PR4b addition -- GET /v2/trend-intelligence/dashboard/market-pulse.
	 * Read-only Market Pulse summary (Backend PR3.5), bounded strictly to
	 * data this store has already persisted -- see the Backend's own
	 * docs/api.md "Market Pulse -- canonical section inventory" table
	 * (read-only reference) for exactly which of the RFC's original 5
	 * sections this covers. No request body, no query params -- a single
	 * fixed-shape fetch. Not outcome-status-interpreted: `MarketPulseResponse`
	 * has no top-level `status` field at all.
	 */
	public static function fetch_trend_market_pulse() {
		if ( ! AICC_API_Client::is_registered() ) {
			return array( 'status' => 'unconfigured' );
		}
		if ( ! self::is_trend_intelligence_enabled() ) {
			return array( 'status' => 'plugin_disabled' );
		}

		$response = wp_remote_get(
			AICC_API_Client::get_base_url() . '/v2/trend-intelligence/dashboard/market-pulse',
			array(
				'timeout' => 10,
				'headers' => AICC_API_Client::get_auth_headers(),
			)
		);

		return self::classify_trend_intelligence_response( $response, false );
	}

	/**
	 * Critical-review finding (2026-07-30): a couple of real KPI labels
	 * ("Products Added Via Widget," "Recommendation Click Rate") wrapped to
	 * 3 lines in the new mobile 2-column KPI grid -- a genuine string-
	 * length problem, not something font/spacing tweaks alone could fix.
	 * Cards may optionally carry a `short_label` for this; most don't need
	 * one, so this stays a plain esc_html() passthrough for them. When
	 * present, both the full and short text render (server-side, no JS),
	 * and CSS shows only one or the other per viewport width -- see
	 * .aicc-card__label-text--full/--short in the mobile media query.
	 */
	private function render_card_label_text( array $card ) {
		if ( empty( $card['short_label'] ) ) {
			return esc_html( $card['label'] );
		}
		return '<span class="aicc-card__label-text aicc-card__label-text--full">' . esc_html( $card['label'] ) . '</span>'
			. '<span class="aicc-card__label-text aicc-card__label-text--short">' . esc_html( $card['short_label'] ) . '</span>';
	}

	/**
	 * R2F failure-isolation fix (release-blocker-skeptic finding, R2V):
	 * Merchant Insights, Catalog Quality, and Momentum each fetch their OWN
	 * data independently (fetch_insights_data() / fetch_catalog_quality_data() /
	 * fetch_momentum_data()) -- none of them read from $summary['data'] at
	 * all. They were only coupled to fetch_dashboard_summary()'s success
	 * because they happened to be injected inside render_performance_section()'s
	 * $sections loop, which legitimately DOES need $summary['data'] for the
	 * Revenue/KPI cards and therefore correctly returns early when that one
	 * call fails or the store was never registered ('unconfigured' -- no
	 * store_id/credential exist yet, so nothing here could render anyway,
	 * unlike 'error'/'http_error' where the store IS registered and only
	 * this one call transiently failed).
	 *
	 * Pulled into its own method so it can be called from BOTH the normal
	 * "ok" path (inside the loop, unchanged) and the "the main summary
	 * failed but the store is genuinely registered" paths added below --
	 * without duplicating the three call sites, and without the KPI/Revenue
	 * cards (which this method deliberately does not touch) pretending to
	 * have data they don't.
	 */
	private function render_independent_observability_sections( $base_url, $store_id, $api_key, $days = 30, $insights_data = null ) {
		$this->render_insights_inline( $base_url, $store_id, $api_key, $days, $insights_data );
		// Recommendation Engine v2 (B4) — Catalog Quality, same injection
		// point since both are merchant-facing observability content.
		$this->render_catalog_quality_inline( $base_url, $store_id, $api_key );
		// Stage 1B-R2 -- same injection point since Momentum is also
		// merchant-facing observability content, feature-flagged off
		// by default (AICC_Settings::is_momentum_enabled()).
		$this->render_momentum_inline( $base_url, $store_id, $api_key );
	}

	/**
	 * Stage 1B-R2I localization fix (real human-observed defect): title/
	 * description/recommended_action used to fall through to the raw
	 * English prose the Backend returns for those three fields whenever
	 * this table didn't supply its own (which, before this fix, was EVERY
	 * insight's description/action, and 3 of 4 insights' title -- only
	 * 'hot_product' had ever had a title here). The Backend's `type` field
	 * is a small, stable, versioned enum (see app/routers/insights.py) --
	 * exactly the semantic-code mechanism the localization architecture
	 * doc calls for -- so the Plugin now owns and fully localizes copy for
	 * every field keyed by `type`, and never echoes the Backend's raw
	 * description/action text. Wording intentionally mirrors the Backend's
	 * English so the underlying claim stays identical; only the
	 * localization boundary moved.
	 *
	 * Public + static (Ask Reco Bilingual Conversation Quality Closure
	 * addendum): originally a private local variable inside
	 * render_performance_section() below; extracted so AICC_Reco can call
	 * it too, via the same cross-class static-call pattern AICC_Reco
	 * already uses for get_reco_context()/compute_consumption_insight()/
	 * get_merchant_insights_snapshot() -- one source of truth for this
	 * copy, not two independently-maintained ones.
	 */
	public static function insight_type_meta() {
		return array(
			'hot_product'                => array(
				'title'       => __( 'Top Performing Product', 'copilt-recommendations-for-woocommerce' ),
				'badge'       => __( 'Hot Product', 'copilt-recommendations-for-woocommerce' ),
				'description' => __( 'This product is generating substantially more purchases than the typical product in your catalog.', 'copilt-recommendations-for-woocommerce' ),
				// Stage 1B-R2J closure round (D3 reviewer finding, IMPORTANT):
				// listing 5 different possible actions (variations, colors,
				// inventory, bundles, complementary products) with no
				// recommendation left a merchant not knowing what to actually
				// do. Deliberately still NOT narrowed to a single prescribed
				// action -- the AI has no basis to know which of these fits
				// THIS merchant's specific catalog/inventory situation, and
				// picking one anyway would be a real overclaim, not genuine
				// actionability. Tightened from 5 items to 3 concrete
				// categories with brief framing for why they're worth a look,
				// which is more scannable without pretending to know the
				// single right answer.
				'action'      => __( "This is a strong seller - worth checking whether more inventory, new variants, or a bundle with related products could grow it further.", 'copilt-recommendations-for-woocommerce' ),
				'bg' => 'var(--aicc-danger-bg)', 'color' => 'var(--aicc-danger-text)', 'icon' => 'dashicons-star-filled', 'ic_clr' => '#ef4444',
			),
			'strong_bundle'              => array(
				'title'       => __( 'Strong Bundle Opportunity', 'copilt-recommendations-for-woocommerce' ),
				'badge'       => __( 'Bundle Opportunity', 'copilt-recommendations-for-woocommerce' ),
				'description' => __( 'Customers frequently purchase these products together.', 'copilt-recommendations-for-woocommerce' ),
				'action'      => __( 'Consider creating a bundle offer or promoting these products together.', 'copilt-recommendations-for-woocommerce' ),
				'bg' => '#d1fae5', 'color' => '#047857', 'icon' => 'dashicons-products', 'ic_clr' => 'var(--aicc-secondary)',
			),
			'high_interest_low_purchase' => array(
				'title'       => __( 'High Interest, Low Conversion', 'copilt-recommendations-for-woocommerce' ),
				'badge'       => __( 'High Interest', 'copilt-recommendations-for-woocommerce' ),
				'description' => __( 'Customers frequently add this product to their cart, but completed purchases are lower than expected.', 'copilt-recommendations-for-woocommerce' ),
				'action'      => __( 'Consider reviewing pricing, shipping costs, product content, trust signals, or checkout friction.', 'copilt-recommendations-for-woocommerce' ),
				'bg' => '#fef3c7', 'color' => '#92400e', 'icon' => 'dashicons-tag', 'ic_clr' => '#f59e0b',
			),
			'recommendation_winner'      => array(
				'title'       => __( 'Recommendation Winner', 'copilt-recommendations-for-woocommerce' ),
				'badge'       => __( 'Recommendation Winner', 'copilt-recommendations-for-woocommerce' ),
				'description' => __( 'This product receives a high share of recommendation widget engagement.', 'copilt-recommendations-for-woocommerce' ),
				'action'      => __( 'Consider featuring this product more prominently across your store.', 'copilt-recommendations-for-woocommerce' ),
				'bg' => 'var(--aicc-primary-tint)', 'color' => 'var(--aicc-primary)', 'icon' => 'dashicons-awards', 'ic_clr' => 'var(--aicc-primary-bright)',
			),
		);
	}

	/**
	 * Ask Reco Bilingual Conversation Quality Closure addendum -- the
	 * three text fields (title/description/action) out of
	 * self::insight_type_meta(), for callers (AICC_Reco) that only need
	 * the localized copy and none of the Dashboard card's own visual
	 * styling keys (badge/bg/color/icon/ic_clr). Same not-yet-mapped-type
	 * fallback as render_performance_section()'s own $meta lookup: raw
	 * Backend text only for a type the Backend can emit that this Plugin
	 * doesn't know about yet (should never be reached for any of the four
	 * types insights.py currently emits).
	 */
	public static function localize_insight_text( array $insight ) {
		$type = $insight['type'] ?? '';
		$meta = self::insight_type_meta();
		if ( isset( $meta[ $type ] ) ) {
			return array(
				'title'       => $meta[ $type ]['title'],
				'description' => $meta[ $type ]['description'],
				'action'      => $meta[ $type ]['action'],
			);
		}
		return array(
			'title'       => $insight['title'] ?? ucwords( str_replace( '_', ' ', $type ) ),
			'description' => $insight['description'] ?? '',
			'action'      => $insight['recommended_action'] ?? '',
		);
	}

	private function render_performance_section( $summary = null ) {
		if ( null === $summary ) {
			$summary = self::fetch_dashboard_summary();
		}

		if ( 'unconfigured' === $summary['status'] ) {
			$connect_url = wp_nonce_url(
				admin_url( 'admin.php?page=' . self::MENU_SLUG . '&aicc_action=' . self::CONNECT_STORE_ACTION ),
				self::CONNECT_STORE_NONCE_ACTION,
				'aicc_nonce'
			);
			echo '<div class="aicc-zone-empty">';
			echo '<span class="dashicons dashicons-admin-plugins aicc-zone-empty__icon" aria-hidden="true"></span>';
			echo '<div class="aicc-zone-empty__body">';
			echo '<div class="aicc-zone-empty__title">' . esc_html__( 'Connect your store to unlock analytics', 'copilt-recommendations-for-woocommerce' ) . '</div>';
			echo '<p class="aicc-zone-empty__text">' . esc_html__( 'Once connected, revenue impact, shopper behavior, and Merchant Insights appear here automatically as customers interact with your store.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			$this->render_connect_store_cta( $connect_url, __( 'Connect Store', 'copilt-recommendations-for-woocommerce' ) );
			echo '</div></div>';
			return;
		}

		if ( 'error' === $summary['status'] ) {
			echo '<div class="aicc-zone-empty">';
			echo '<span class="dashicons dashicons-cloud aicc-zone-empty__icon" aria-hidden="true"></span>';
			echo '<div class="aicc-zone-empty__body">';
			echo '<div class="aicc-zone-empty__title">' . esc_html__( 'We couldn\'t reach the AI service', 'copilt-recommendations-for-woocommerce' ) . '</div>';
			echo '<p class="aicc-zone-empty__text">' . esc_html__( 'Your data is safe. This usually recovers on its own. Try refreshing this page in a moment.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			// R2F fix (error-recovery experience review, merchant-reviewer
			// finding): this used to echo $summary['message'] -- the RAW
			// transport error string from wp_remote_get()'s WP_Error (e.g.
			// "cURL error 7: Failed to connect..."), directly in
			// merchant-facing UI. Momentum's own scoped error state never
			// showed raw backend detail; this matches that already-safe
			// convention instead.
			echo '</div></div>';
			// R2F failure-isolation fix: the store IS registered (this is a
			// transient transport failure on ONE endpoint, not "never
			// connected") -- Insights/Catalog Quality/Momentum each fetch
			// their own data independently of $summary, so they can and
			// should still attempt to render (and show their OWN scoped
			// error state if THEY also fail) instead of silently
			// disappearing because an unrelated call failed.
			$this->render_independent_observability_sections(
				AICC_API_Client::get_base_url(), AICC_API_Client::get_store_id(), AICC_API_Client::get_credential()
			);
			return;
		}

		if ( 'ok' !== $summary['status'] ) {
			echo '<div class="aicc-zone-empty">';
			echo '<span class="dashicons dashicons-warning aicc-zone-empty__icon" aria-hidden="true"></span>';
			echo '<div class="aicc-zone-empty__body">';
			if ( 402 === (int) ( $summary['code'] ?? 0 ) ) {
				// The Backend answered "entitlement_required": say so plainly
				// instead of "unexpected error (code 402)".
				echo '<div class="aicc-zone-empty__title">' . esc_html__( 'Analytics are paused', 'copilt-recommendations-for-woocommerce' ) . '</div>';
				echo '<p class="aicc-zone-empty__text">' . esc_html__( 'Your Copilt plan is not active. Analytics return automatically once it is. See the Copilt License card on this page, or contact support.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
			} else {
				echo '<div class="aicc-zone-empty__title">' . esc_html__( 'Analytics couldn\'t be loaded', 'copilt-recommendations-for-woocommerce' ) . '</div>';
				echo '<p class="aicc-zone-empty__text">' . esc_html( sprintf(
					/* translators: %d: HTTP status code */
					__( 'The service responded with an unexpected error (code %d). If this keeps happening, review your connection under Advanced Settings or contact support.', 'copilt-recommendations-for-woocommerce' ),
					(int) ( $summary['code'] ?? 0 )
				) ) . '</p>';
			}
			echo '</div></div>';
			// Same reasoning as the 'error' branch above: an unexpected
			// HTTP status from ONE endpoint doesn't mean the other three
			// independently-fetched sections can't succeed.
			$this->render_independent_observability_sections(
				AICC_API_Client::get_base_url(), AICC_API_Client::get_store_id(), AICC_API_Client::get_credential()
			);
			return;
		}

		$store_id = AICC_API_Client::get_store_id();
		$api_key  = AICC_API_Client::get_credential();
		$data     = $summary['data'];
		$base_url = $summary['base_url'];
		$days     = $summary['days'];
		$url      = $summary['url'];

		$period   = (int) ( $data['period_days'] ?? $days );

		// Production Readiness Closure round (2026-07-30), Workstream E: an
		// i18n audit found every one of the 11 Performance KPI cards below
		// used plain PHP number_format_i18n() (always "1,234.5" with a literal
		// comma/period) instead of WordPress's own locale-aware
		// number_format_i18n() (reads the active locale's real thousands/
		// decimal separators) -- Reco's own equivalent numbers
		// (class-aicc-reco.php) already used number_format_i18n()
		// correctly; this brings the Dashboard's KPI cards in line with
		// that same convention, not a new one invented here.
		//
		// Stage 1B-R2J closure round (D9/RTL reviewer finding, confirmed
		// locale-independent -- reproduces identically in English, so it's a
		// font/glyph issue, not a bidi one): the monospace display font
		// (Geist Mono) doesn't cover every currency glyph (e.g. ₪, U+20AA),
		// so the browser silently falls back to a different font for just
		// that character -- and that fallback glyph's own side-bearings
		// don't leave room before the next (monospace) character, visually
		// gluing the symbol to the first digit ("₪0.00" reads as one
		// run-together glyph). A U+00A0 NO-BREAK SPACE (not a regular
		// space, so the currency value still can't wrap mid-value) gives
		// every currency symbol -- not just ones known to collide today --
		// its own breathing room, regardless of which font ultimately
		// renders it.
		//
		// Ask Reco Metric Picker round (2026-08-29): these 3 closures now
		// come from the SAME shared self::metric_value_formatters() Ask
		// Reco's own resolve_metric_display() calls -- previously two
		// independent, byte-identical-by-coincidence copies (independent-
		// review finding), now structurally guaranteed to never diverge.
		list( $fmt_int, $fmt_pct, $fmt_cur ) = self::metric_value_formatters();

		// Fetch insights early — reused for executive summary and insights section.
		$insights_data = $this->fetch_insights_data( $base_url, $store_id, $api_key, $days );

		// ── CTR status badge ──────────────────────────────────────────────────
		// Stage 1B-R2L operator-found blocker fix: the Backend now sends
		// ctr=null (never a fabricated 0.0) when impressions_count is 0 --
		// "no one has clicked yet" and "the widget hasn't been shown yet"
		// are different facts, and showing "0.0%" / a red "Low Engagement"
		// badge for a store with zero widget views claimed the former when
		// only the latter is true. `?? 0` on a null value still yields 0 in
		// PHP, so availability must be checked explicitly, before casting.
		$ctr_available = isset( $data['ctr'] ) && $data['ctr'] !== null;
		$ctr_raw       = $ctr_available ? (float) $data['ctr'] : 0.0;
		$ctr_pct       = $ctr_raw * 100;
		if ( ! $ctr_available ) {
			$ctr_label = __( 'Not Enough Data Yet', 'copilt-recommendations-for-woocommerce' );
			$ctr_bg    = 'var(--aicc-neutral-bg)';
			$ctr_color = 'var(--aicc-neutral-text)';
		} elseif ( $ctr_pct >= 3.0 ) {
			$ctr_label = __( 'Strong Engagement',   'copilt-recommendations-for-woocommerce' );
			$ctr_bg    = 'var(--aicc-success-bg)';
			$ctr_color = 'var(--aicc-success-text)';
		} elseif ( $ctr_pct >= 1.0 ) {
			$ctr_label = __( 'Moderate Engagement', 'copilt-recommendations-for-woocommerce' );
			$ctr_bg    = 'var(--aicc-warn-bg)';
			$ctr_color = 'var(--aicc-warn-text)';
		} else {
			$ctr_label = __( 'Low Engagement',      'copilt-recommendations-for-woocommerce' );
			$ctr_bg    = 'var(--aicc-danger-bg)';
			$ctr_color = 'var(--aicc-danger-text)';
		}

		// Stage 8 launch-hardening fix: same "no fabricated 0%" rule as the
		// ctr check above -- the Backend now sends attribution_rate=null
		// (never a fabricated 0.0) when there's no revenue in the period to
		// have a share of. `?? 0` on a null value still yields 0 in PHP, so
		// availability must be checked explicitly, before formatting.
		$attribution_rate_available = isset( $data['attribution_rate'] ) && $data['attribution_rate'] !== null;
		// RC-panel data-correctness finding: attributed_revenue/
		// attributed_orders_count carry a NARROWER null condition than
		// attribution_rate above -- they're null only when attribution has
		// never run at all, not also when it has run but found no revenue
		// to share (attribution_rate can be null while these two are real
		// zeros). A separate flag, not a reuse of $attribution_rate_available.
		$attributed_data_available = isset( $data['attributed_revenue'] ) && $data['attributed_revenue'] !== null;

		// Pre-cutover merchant-truth patch: a bare "0"/"₪0.00"/"0.0%" on
		// these three cards reads as a performance verdict ("the AI isn't
		// working"), but attribution_last_recalculated_at (and therefore
		// $attributed_data_available above) gets set on this store's very
		// FIRST order sync regardless of consent state -- so a store that
		// has never had a consent-management plugin active still shows a
		// real, correctly-computed 0 forever, with nothing on these cards
		// distinguishing "measured, found zero" from "cannot currently be
		// measured at all."
		//
		// Independent-review finding (two reviewers converged on this):
		// the first version of this fix called AICC_Consent::tracking_allowed(),
		// which reads wp_has_consent() -- a PER-REQUEST cookie check. That is
		// exactly correct for its real call sites (gating an actual
		// storefront visitor's own tracking in real time; AICC_Visitor::
		// set_cookies() itself already skips this same check entirely on
		// is_admin()/wp_doing_ajax()/REST_REQUEST for this exact reason) but
		// is meaningless here: this code runs inside the merchant's OWN
		// wp-admin page load, so it was reporting the ADMIN'S OWN browser
		// cookie state, not the site's real consent configuration --
		// flipping between "measurable"/"not collecting" based on nothing
		// the merchant controls. AICC_Consent::tracking_configured() is the
		// correct, SITE-LEVEL check instead: it never reads wp_has_consent()
		// or any cookie, only whether a real consent-management plugin has
		// registered an operating mode at all (a fixed, site-wide
		// configuration fact, not a per-visitor answer).
		$attribution_measurable = AICC_Consent::tracking_configured();
		// Second independent-review finding: the above alone would still
		// let a real, already-earned nonzero result get replaced by "Not
		// collecting" the moment consent configuration changes (e.g. a CMP
		// is temporarily removed) -- hiding real revenue is worse than the
		// original bare-zero problem this patch exists to fix. A NONZERO
		// attributed_orders_count is unambiguous: something real was
		// measured and attributed, no "measurable?" caveat is needed or
		// truthful to withhold. Only an actually-zero result is ambiguous
		// enough to need the distinction this patch makes. attributed_
		// revenue/attribution_rate are mathematically zero whenever
		// attributed_orders_count is zero (a SUM/ratio over zero rows), so
		// one shared check covers all three cards correctly.
		//
		// Final-review finding: $attributed_data_available above is keyed off
		// attributed_revenue, not attributed_orders_count -- a real but
		// separate field. Reading attributed_orders_count directly here
		// assumed the two always share the same null condition; that's an
		// unenforced backend-contract assumption, not something PHP checks,
		// so a future partial payload would throw an Undefined-array-key
		// warning here (the same live-warning class already fixed twice in
		// render_premium_hero() this round). Defended with ?? 0 like every
		// other optional backend field on this page.
		$attribution_is_zero = $attributed_data_available && 0 === (int) ( $data['attributed_orders_count'] ?? 0 );
		$attribution_unavailable_subtitle = ( AICC_Settings::get( 'tracking_enabled' ) === '1' )
			? __( 'not collecting - no consent tool detected', 'copilt-recommendations-for-woocommerce' )
			: __( 'not collecting - tracking paused', 'copilt-recommendations-for-woocommerce' );
		$attribution_unavailable_value = __( 'Not collecting', 'copilt-recommendations-for-woocommerce' );
		// The actual per-card gate: only an actually-zero, currently-
		// unmeasurable result shows "Not collecting" -- a real nonzero
		// result always shows the real number, never withheld.
		$attribution_shows_unavailable = $attribution_is_zero && ! $attribution_measurable;

		// ── Section definitions ───────────────────────────────────────────────
		// Stage 1B-R2J reorder (real finding, independently converged on by
		// two fresh-eyes reviewers -- D1/Information-architecture and
		// D3/onboarding-UX): Widget Engagement now renders FIRST, ahead of
		// Revenue Impact and Shopping Impact. Rationale: the causal funnel is
		// impression -> click (Widget Engagement) -> cart (Shopping Impact)
		// -> revenue (Revenue Impact). Rendering Revenue Impact first meant a
		// low/no-traffic store (the common case -- attribution is inherently
		// sparse at moderate volume) saw multiple zero-value KPI cards before
		// ever reaching the section that explains why (low impression/click
		// counts). Leading with the explanation first reads as "here's why
		// the numbers below are what they are" instead of "here are six
		// zeros, unexplained."
		// Ask Reco Metric Picker round (2026-08-29): label/tooltip below now
		// read from self::metric_registry() by key instead of a second,
		// separately-typed __() call each -- the SAME registry AICC_Reco's
		// metric picker/explanation flow reads, so the two can never drift
		// (this round's own "single source of truth" requirement). Every
		// OTHER field on these cards (value/subtitle/unavailable/icon/
		// primary/short_label) is untouched -- deliberately NOT refactored
		// to call resolve_metric_display() here, to keep this round's
		// change to this heavily-exercised, already load-bearing render
		// method as small and low-risk as possible; parity between this
		// inline logic and resolve_metric_display()'s independent
		// reimplementation of the same rules is instead enforced by
		// tests/reco/run_ask_reco_metric_picker_tests.php's own dedicated
		// parity assertions.
		$registry = self::metric_registry();
		$sections = array(
			array(
				'title'        => __( 'Widget Engagement', 'copilt-recommendations-for-woocommerce' ),
				'icon'         => 'dashicons-chart-bar',
				'status_badge' => array( 'label' => $ctr_label, 'bg' => $ctr_bg, 'color' => $ctr_color ),
				'cards'        => array(
					array(
						'label'    => $registry['impressions_count']['label'],
						'value'    => $fmt_int( $data['impressions_count'] ?? 0 ),
						'subtitle' => __( 'recommended products shown', 'copilt-recommendations-for-woocommerce' ),
						'tooltip'  => $registry['impressions_count']['tooltip'],
						'ai'       => false,
						'icon'     => 'dashicons-visibility',
					),
					array(
						'label'    => $registry['clicks_count']['label'],
						'value'    => $fmt_int( $data['clicks_count'] ?? 0 ),
						'subtitle' => __( 'recommended products clicked', 'copilt-recommendations-for-woocommerce' ),
						'tooltip'  => $registry['clicks_count']['tooltip'],
						'ai'       => false,
						'icon'     => 'dashicons-cursor',
					),
					array(
						'label'       => $registry['ctr']['label'],
						'short_label' => __( 'Click Rate', 'copilt-recommendations-for-woocommerce' ),
						// Stage 1B-R2L: an em dash, never "0.0%", when there
						// have been zero recommendation views yet -- see the
						// CTR status badge fix above for the full finding.
						'value'    => $ctr_available ? $fmt_pct( $data['ctr'] ) : __( '-', 'copilt-recommendations-for-woocommerce' ),
						'subtitle' => $ctr_available ? __( 'clicks ÷ recommendation views', 'copilt-recommendations-for-woocommerce' ) : __( 'no recommendation views yet', 'copilt-recommendations-for-woocommerce' ),
						'tooltip'  => $registry['ctr']['tooltip'],
						'ai'       => false,
						'icon'     => 'dashicons-chart-bar',
					),
				),
			),
			array(
				'title'      => __( 'Revenue Impact', 'copilt-recommendations-for-woocommerce' ),
				'icon'       => 'dashicons-chart-line',
				'hero_cards' => array(
					array(
						'label'    => $registry['attributed_revenue']['label'],
						'value'    => ! $attributed_data_available
							? __( '-', 'copilt-recommendations-for-woocommerce' )
							: ( $attribution_shows_unavailable ? $attribution_unavailable_value : $fmt_cur( $data['attributed_revenue'] ) ),
						'subtitle' => ! $attributed_data_available
							? __( 'attribution not run yet', 'copilt-recommendations-for-woocommerce' )
							: ( $attribution_shows_unavailable ? $attribution_unavailable_subtitle : __( 'from orders associated with the widget', 'copilt-recommendations-for-woocommerce' ) ),
						'tooltip'  => $registry['attributed_revenue']['tooltip'],
						'primary'     => true,
						'icon'        => 'dashicons-chart-line',
						'unavailable' => $attributed_data_available && $attribution_shows_unavailable,
					),
					array(
						'label'    => $registry['attributed_orders_count']['label'],
						// Final-review finding (Reviewer B): $attributed_data_available
						// above is keyed off attributed_revenue, a different field --
						// guarding this read with it doesn't guarantee
						// attributed_orders_count is actually present in $data. Same
						// defensive ?? 0 already applied to $attribution_is_zero above;
						// applied here too so a partial payload can't throw an
						// Undefined array key warning on this hero card.
						'value'    => ! $attributed_data_available
							? __( '-', 'copilt-recommendations-for-woocommerce' )
							: ( $attribution_shows_unavailable ? $attribution_unavailable_value : $fmt_int( $data['attributed_orders_count'] ?? 0 ) ),
						'subtitle' => ! $attributed_data_available
							? __( 'attribution not run yet', 'copilt-recommendations-for-woocommerce' )
							: ( $attribution_shows_unavailable ? $attribution_unavailable_subtitle : __( 'associated with the widget', 'copilt-recommendations-for-woocommerce' ) ),
						// Pre-cutover merchant-truth patch: this used to say
						// "clicked or added" -- but recommendation-click
						// attribution is hard-disabled backend-side
						// (attribution_utils.py's own
						// recommendation_click_attribution: "disabled").
						// The ONLY event type that can ever attribute an
						// order is the widget's own bundle Add-to-Cart
						// action. Describing clicks as attributing
						// overstated what this number actually measures.
						'tooltip'     => $registry['attributed_orders_count']['tooltip'],
						'icon'        => 'dashicons-products',
						'unavailable' => $attributed_data_available && $attribution_shows_unavailable,
					),
					array(
						'label'    => $registry['attribution_rate']['label'],
						'value'    => ! $attribution_rate_available
							? __( '-', 'copilt-recommendations-for-woocommerce' )
							: ( $attribution_shows_unavailable ? $attribution_unavailable_value : $fmt_pct( $data['attribution_rate'] ) ),
						'subtitle' => ! $attribution_rate_available
							? __( 'no revenue yet this period', 'copilt-recommendations-for-woocommerce' )
							: ( $attribution_shows_unavailable ? $attribution_unavailable_subtitle : __( 'of total store revenue', 'copilt-recommendations-for-woocommerce' ) ),
						'tooltip'     => $registry['attribution_rate']['tooltip'],
						'icon'        => 'dashicons-chart-pie',
						'unavailable' => $attribution_rate_available && $attribution_shows_unavailable,
					),
				),
				'cards'      => array(
					array(
						'label'    => $registry['orders_revenue']['label'],
						'value'    => $fmt_cur( $data['orders_revenue'] ?? 0 ),
						// Pre-cutover merchant-truth patch: "all completed
						// orders" implied a status filter this never
						// actually applied -- the real canonical filter
						// (dashboard.py) is a DENYLIST (excludes only
						// cancelled/refunded/failed), so processing/pending/
						// on-hold orders are counted too. The tooltip below
						// was already accurate; only this subtitle lied.
						'subtitle' => __( 'excludes cancelled, refunded & failed', 'copilt-recommendations-for-woocommerce' ),
						'tooltip'  => $registry['orders_revenue']['tooltip'],
						'ai'       => false,
						'icon'     => 'dashicons-money-alt',
					),
					array(
						'label'    => $registry['orders_count']['label'],
						'value'    => $fmt_int( $data['orders_count'] ?? 0 ),
						'subtitle' => __( 'excludes cancelled, refunded & failed', 'copilt-recommendations-for-woocommerce' ),
						'tooltip'  => $registry['orders_count']['tooltip'],
						'ai'       => false,
						'icon'     => 'dashicons-cart',
					),
				),
			),
			array(
				'title'  => __( 'Shopping Impact', 'copilt-recommendations-for-woocommerce' ),
				'icon'   => 'dashicons-cart',
				'accent' => 'shopping',
				'cards'  => array(
					array(
						'label'    => $registry['bundle_add_to_cart_count']['label'],
						'value'    => $fmt_int( $data['bundle_add_to_cart_count'] ?? 0 ),
						'subtitle' => __( 'bundles added from the widget', 'copilt-recommendations-for-woocommerce' ),
						'tooltip'  => $registry['bundle_add_to_cart_count']['tooltip'],
						'ai'       => false,
						'icon'     => 'dashicons-cart',
					),
					array(
						'label'    => $registry['bundle_add_to_cart_value']['label'],
						'value'    => $fmt_cur( $data['bundle_add_to_cart_value'] ?? 0 ),
						'subtitle' => __( 'added to carts via the widget', 'copilt-recommendations-for-woocommerce' ),
						'tooltip'  => $registry['bundle_add_to_cart_value']['tooltip'],
						'ai'       => false,
						'icon'     => 'dashicons-money-alt',
					),
					array(
						'label'       => $registry['bundle_products_added']['label'],
						// Critical-review finding (2026-07-30): this label
						// wrapped to 3 lines in the new mobile 2-column KPI
						// grid (~116px available width) -- a real string-
						// length problem font tweaks alone couldn't fix.
						// short_label is optional (most cards don't need
						// it); only used at mobile widths, see the
						// .aicc-card__label-text--short CSS rule.
						'short_label' => __( 'Added via Widget', 'copilt-recommendations-for-woocommerce' ),
						'value'    => $fmt_int( $data['bundle_products_added'] ?? 0 ),
						'subtitle' => __( 'individual items, all sessions', 'copilt-recommendations-for-woocommerce' ),
						'tooltip'  => $registry['bundle_products_added']['tooltip'],
						'ai'       => false,
						'icon'     => 'dashicons-products',
					),
				),
			),
		);

		echo '<p class="aicc-perf-period">'
			. esc_html( sprintf(
				/* translators: %d: number of days */
				__( 'Last %d days', 'copilt-recommendations-for-woocommerce' ),
				$period
			) )
			. '</p>';

		// Deterministic executive summary — no AI generation.
		$this->render_executive_summary( $data, $period, $fmt_cur, $fmt_int, $fmt_pct, $insights_data, $attribution_measurable );

		$section_index = 0;
		foreach ( $sections as $section ) {
			// Inject Merchant Insights (+ Catalog Quality + Momentum) between
			// Revenue Impact (1) and Shopping Impact (2) -- unchanged
			// relative position after the Stage 1B-R2J reorder moved Widget
			// Engagement to index 0, ahead of Revenue Impact.
			if ( $section_index === 2 ) {
				$this->render_independent_observability_sections( $base_url, $store_id, $api_key, $days, $insights_data );
			}

			$heading_class = 'aicc-section-heading' . ( $section_index === 0 ? ' aicc-section-heading--first' : '' );
			$icon_html     = ! empty( $section['icon'] )
				? '<span class="dashicons ' . esc_attr( $section['icon'] ) . ' aicc-section-icon"></span>'
				: '';
			$badge_html    = '';
			if ( ! empty( $section['status_badge'] ) ) {
				$b = $section['status_badge'];
				$badge_html = '<span class="aicc-engagement-badge" style="background:' . esc_attr( $b['bg'] ) . ';color:' . esc_attr( $b['color'] ) . ';">'
					. esc_html( $b['label'] ) . '</span>';
			}
			// Stage 1B-R2J fix (real accessibility finding): this is a peer
			// section to "Momentum" (which already correctly uses <h2>) --
			// Revenue Impact/Merchant Insights/Catalog Quality/Shopping
			// Impact/Widget Engagement previously rendered as a plain <div>,
			// so none of them appeared in a screen reader's heading
			// navigation (VO+Cmd+H) even though they're equally real
			// sections. The class's own CSS (font-size/weight/color/margin)
			// is all explicitly set, so changing the tag has no visual
			// effect -- purely a semantic fix.
			// Stage 1B-R2J closure round (D10/Accessibility reviewer finding,
			// IMPORTANT): these 6 subsections (this loop's 3 + Merchant
			// Insights + Catalog Quality + Momentum, below) all sit INSIDE
			// the Analytics zone's own "Copilt Recommendations for WooCommerce Performance"
			// <h2> (aicc-perf-zone__title) -- making them <h2> too made them
			// siblings of their own parent instead of children, flattening
			// the heading hierarchy for screen-reader navigation. <h3> here
			// is correct nesting, still a real heading (unlike the earlier
			// <div>), and .aicc-section-heading's CSS is unaffected (class-
			// based, not tag-based) -- purely a semantic fix, same as before.
			echo '<h3 class="' . esc_attr( $heading_class ) . '">' . wp_kses_post( $icon_html ) . esc_html( $section['title'] ) . wp_kses_post( $badge_html ) . '</h3>';

			// Hero row.
			if ( ! empty( $section['hero_cards'] ) ) {
				echo '<div class="aicc-cards--hero">';
				foreach ( $section['hero_cards'] as $card ) {
					$card_class = 'aicc-card aicc-card--hero';
					if ( ! empty( $card['primary'] ) ) {
						$card_class .= ' aicc-card--hero-primary';
					}
					// Pre-cutover merchant-truth patch: visibly distinguishes
					// "measured, real zero" from "cannot currently measure"
					// (see $attribution_measurable above) so a merchant does
					// not read a bare 0/₪0.00/0.0% as a performance verdict
					// when it is, in fact, a measurement-unavailable state.
					if ( ! empty( $card['unavailable'] ) ) {
						$card_class .= ' aicc-card--unavailable';
					}
					$card_icon = ! empty( $card['icon'] )
						? '<span class="dashicons ' . esc_attr( $card['icon'] ) . ' aicc-di-13-faint"></span>'
						: '';
					echo '<div class="' . esc_attr( $card_class ) . '">';
					echo '<div class="aicc-card__label">' . $card_icon . $this->render_card_label_text( $card ) . '<span class="aicc-tip" data-tip="' . esc_attr( $card['tooltip'] ) . '" tabindex="0" aria-label="' . esc_attr( $card['tooltip'] ) . '">?</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $card_icon is built just above from an esc_attr()'d class and a fixed style; render_card_label_text() escapes its own text.
					// K6 review finding (IMPORTANT): unlike
					// .aicc-metric-chip__value (below), these KPI card
					// values weren't <bdi>-wrapped, so the same currency
					// value (currency . NBSP . number) resolved to a
					// different digit/symbol ordering here than in the
					// metric chips under RTL's bidi algorithm -- two
					// inconsistent orderings for identical figures on the
					// same page. <bdi> isolates it the same way.
					echo '<div class="aicc-card__value"><bdi>' . esc_html( $card['value'] ) . '</bdi></div>';
					if ( ! empty( $card['subtitle'] ) ) {
						echo '<div class="aicc-card__subtitle">' . esc_html( $card['subtitle'] ) . '</div>';
					}
					echo '</div>';
				}
				echo '</div>';
			}

			// Standard row.
			if ( ! empty( $section['cards'] ) ) {
				$row_class = 'aicc-cards' . ( ! empty( $section['accent'] ) ? ' aicc-cards--' . sanitize_key( $section['accent'] ) : '' );
				echo '<div class="' . esc_attr( $row_class ) . '">';
				foreach ( $section['cards'] as $card ) {
					$card_class  = 'aicc-card' . ( ! empty( $card['ai'] ) ? ' aicc-card--ai' : '' );
					$card_class .= ! empty( $section['accent'] ) ? ' aicc-card--' . sanitize_key( $section['accent'] ) : '';
					$card_icon   = ! empty( $card['icon'] )
						? '<span class="dashicons ' . esc_attr( $card['icon'] ) . ' aicc-di-13-faint"></span>'
						: '';
					echo '<div class="' . esc_attr( $card_class ) . '">';
					echo '<div class="aicc-card__label">' . $card_icon . $this->render_card_label_text( $card ) . '<span class="aicc-tip" data-tip="' . esc_attr( $card['tooltip'] ) . '" tabindex="0" aria-label="' . esc_attr( $card['tooltip'] ) . '">?</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $card_icon is built just above from an esc_attr()'d class and a fixed style; render_card_label_text() escapes its own text.
					// K6 review finding (IMPORTANT): unlike
					// .aicc-metric-chip__value (below), these KPI card
					// values weren't <bdi>-wrapped, so the same currency
					// value (currency . NBSP . number) resolved to a
					// different digit/symbol ordering here than in the
					// metric chips under RTL's bidi algorithm -- two
					// inconsistent orderings for identical figures on the
					// same page. <bdi> isolates it the same way.
					echo '<div class="aicc-card__value"><bdi>' . esc_html( $card['value'] ) . '</bdi></div>';
					if ( ! empty( $card['subtitle'] ) ) {
						echo '<div class="aicc-card__subtitle">' . esc_html( $card['subtitle'] ) . '</div>';
					}
					echo '</div>';
				}
				echo '</div>';
			}

			$section_index++;
		}

		if ( self::get( 'debug_mode' ) === '1' ) {
			echo '<details class="aicc-debug-details">';
			echo '<summary class="aicc-debug-details__summary">'
				. esc_html__( 'Debug details', 'copilt-recommendations-for-woocommerce' )
				. '</summary>';
			echo '<p class="aicc-debug-details__body">';
			esc_html_e( 'Source:', 'copilt-recommendations-for-woocommerce' );
			echo ' <code>' . esc_html( $url ) . '</code>';
			echo '</p>';
			echo '</details>';
		}
	}

	// -------------------------------------------------------------------------
	// Insights data fetch — shared between summary and insights section
	// -------------------------------------------------------------------------

	public static function fetch_insights_data( $base_url, $store_id, $api_key, $days ) {
		$url = $base_url . '/v1/insights'
			. '?store_id=' . rawurlencode( $store_id )
			. '&days=' . rawurlencode( $days );

		$response = wp_remote_get( $url, array(
			'timeout' => 5,
			'headers' => AICC_API_Client::get_auth_headers(),
		) );

		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return null;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? $data : null;
	}

	// -------------------------------------------------------------------------
	// Executive summary — deterministic narrative, no AI generation
	// -------------------------------------------------------------------------

	private function render_executive_summary( $data, $period, $fmt_cur, $fmt_int, $fmt_pct, $insights_data, $attribution_measurable ) {
		// RC-panel data-correctness finding: attributed_orders_count/
		// attributed_revenue are null (never a fabricated 0) until
		// attribution has genuinely run at least once for this store --
		// coercing null to 0 with `?? 0` collapsed that into the same
		// "checked, found zero" branch below, which then asserted as fact
		// "has not yet influenced a completed purchase" for a store where
		// attribution was simply never computed. Distinguished explicitly.
		$attributed_data_available = isset( $data['attributed_orders_count'] ) && $data['attributed_orders_count'] !== null;
		$ai_orders    = $attributed_data_available ? (int) $data['attributed_orders_count'] : 0;
		$total_orders = (int)   ( $data['orders_count']      ?? 0 );
		$ai_revenue   = $attributed_data_available ? (float) $data['attributed_revenue'] : 0.0;
		$ctr_raw      = (float) ( $data['ctr']               ?? 0 );
		$impressions  = (int)   ( $data['impressions_count'] ?? 0 );

		$sentences = array();

		// Final-review finding: this branch used to assert, as flat fact,
		// that the widget "has not yet influenced a completed purchase"
		// whenever attribution data existed and orders were zero -- the
		// exact same confident-false-negative this whole patch exists to
		// fix, just at a second call site the original fix missed. When
		// tracking isn't currently measurable (no consent tool configured /
		// tracking paused), a real zero and an unmeasurable zero are NOT the
		// same claim, and the hero cards immediately above this summary
		// already say so ("Not collecting"). This must never contradict
		// them.
		if ( $attributed_data_available && $ai_orders > 0 && $total_orders > 0 ) {
			$sentences[] = sprintf(
				/* translators: 1: associated orders, 2: total orders, 3: order total of the associated orders, 4: days */
				__( '%1$s of your %2$s orders in the last %4$d days are associated with the recommendation widget, worth %3$s in order totals. This shows association, not that the widget caused them.', 'copilt-recommendations-for-woocommerce' ),
				number_format_i18n( $ai_orders ),
				number_format_i18n( $total_orders ),
				$fmt_cur( $ai_revenue ),
				$period
			);
		} elseif ( $attributed_data_available && 0 === $ai_orders && ! $attribution_measurable ) {
			$sentences[] = __( 'Purchase association is not currently being collected, so orders associated with the widget can\'t be measured yet.', 'copilt-recommendations-for-woocommerce' );
		} elseif ( $attributed_data_available && $impressions > 0 ) {
			$sentences[] = sprintf(
				/* translators: 1: widget views, 2: days */
				__( 'Your widget showed %1$s recommended products in the last %2$d days, but no orders are associated with it yet.', 'copilt-recommendations-for-woocommerce' ),
				number_format_i18n( $impressions ),
				$period
			);
		} elseif ( ! $attributed_data_available && $impressions > 0 ) {
			$sentences[] = sprintf(
				/* translators: 1: widget views, 2: days */
				__( 'Your widget showed %1$s recommended products in the last %2$d days. Associated-order data will appear here once it has been calculated.', 'copilt-recommendations-for-woocommerce' ),
				number_format_i18n( $impressions ),
				$period
			);
		} else {
			$sentences[] = __( 'Your recommendation widget is active. Performance data will appear here as shoppers interact with your store.', 'copilt-recommendations-for-woocommerce' );
		}

		if ( $impressions > 0 && $ctr_raw > 0 ) {
			$ctr_pct_fmt = round( $ctr_raw * 100, 1 ) . '%';
			if ( $ctr_raw >= 0.03 ) {
				$sentences[] = sprintf( /* translators: %s: the widget click rate as a percentage */ __( 'Widget engagement is strong at %s click rate.', 'copilt-recommendations-for-woocommerce' ), $ctr_pct_fmt );
			} elseif ( $ctr_raw >= 0.01 ) {
				$sentences[] = sprintf( /* translators: %s: the widget click rate as a percentage */ __( 'Widget engagement is moderate at %s click rate.', 'copilt-recommendations-for-woocommerce' ), $ctr_pct_fmt );
			} else {
				$sentences[] = sprintf( /* translators: %s: the widget click rate as a percentage */ __( 'Widget click rate is %s. Consider reviewing your product recommendations.', 'copilt-recommendations-for-woocommerce' ), $ctr_pct_fmt );
			}
		}

		if ( $insights_data && ! empty( $insights_data['insights'] ) ) {
			foreach ( $insights_data['insights'] as $insight ) {
				if ( ( $insight['type'] ?? '' ) === 'hot_product' && ! empty( $insight['subject'] ) ) {
					$sentences[] = sprintf(
						/* translators: %s: product name */
						__( '%s is currently your strongest performing product.', 'copilt-recommendations-for-woocommerce' ),
						$insight['subject']
					);
					break;
				}
			}
		}

		echo '<div class="aicc-summary">';
		echo '<span class="dashicons dashicons-chart-line aicc-summary__icon"></span>';
		echo '<div class="aicc-summary__body">';
		echo '<div class="aicc-summary__title">' . esc_html__( 'Copilt Summary', 'copilt-recommendations-for-woocommerce' ) . '</div>';
		foreach ( $sentences as $sentence ) {
			echo '<p class="aicc-summary__text">' . esc_html( $sentence ) . '</p>';
		}
		echo '</div>';
		echo '</div>';
	}

	// -------------------------------------------------------------------------
	// Merchant Insights inline section
	// -------------------------------------------------------------------------

	/**
	 * Resolves a Merchant Insight's product-name `subject` to a stable admin
	 * destination: the exact product's own edit screen when a live match is
	 * found, falling back to the Products list search only when it isn't
	 * (e.g. the product was renamed or deleted since the insight was
	 * generated).
	 *
	 * Admin-UX remediation round (found via real authenticated wp-admin
	 * walkthrough, 2026-08-27): the previous implementation always linked to
	 * `edit.php?post_type=product&s=<name>` -- WordPress core's admin list
	 * SEARCH, not an exact lookup. `WP_Query::parse_search()` treats a
	 * double-quote character inside the search string as the start of an
	 * exact-phrase term (`/".*?("|$)/`); a real product title containing
	 * Hebrew text, an emoji, an apostrophe, AND literal double quotes around
	 * one word (e.g. `חדש Wireless ProModel אוזניות 🎧 בלוטות', עם "ציטוט"
	 * ופסיק`) gets its quoted substring parsed as a required exact phrase
	 * while the rest of the title is tokenized separately, and the
	 * resulting AND'd/OR'd term set does not reliably match the row it came
	 * from -- reproduced live as "No products found". A stable identifier
	 * fixes this at the root instead of trying to escape/sanitize the
	 * search string: `WP_Query`'s `title` argument (core since 4.4) performs
	 * an EXACT `post_title = %s` comparison, not a LIKE-based search, so it
	 * is immune to the tokenizer entirely.
	 *
	 * @param string $title Product name/title as reported by the Backend
	 *                       (`subject`) at insight-generation time.
	 * @return string|null Admin edit-screen URL for the exact match, or null
	 *                      if no live product currently has this exact title.
	 */
	private static function product_edit_url_by_exact_title( $title ) {
		if ( '' === trim( (string) $title ) ) {
			return null;
		}
		$query = new WP_Query(
			array(
				'post_type'              => 'product',
				'post_status'            => 'any',
				'title'                  => $title,
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		if ( empty( $query->posts ) ) {
			return null;
		}
		return get_edit_post_link( $query->posts[0], 'raw' );
	}

	/**
	 * Builds a "Find in Products" / "View %s"-style link's href + label,
	 * preferring the exact product-edit URL (see
	 * self::product_edit_url_by_exact_title()) and falling back to the
	 * original Products-list search link only when no exact match exists.
	 *
	 * @param string $product_name Product title to link to.
	 * @param string $label        Pre-translated link label.
	 * @return string Complete `<a>` tag markup.
	 */
	private static function render_insight_product_link( $product_name, $label ) {
		$url = self::product_edit_url_by_exact_title( $product_name );
		// Independent-review finding (2026-08-27): a fallback link is
		// visually and textually IDENTICAL to a confirmed exact-match link
		// (same class, same label, same arrow) -- if the product named in
		// an older insight has since been renamed or deleted, this silently
		// reverts to the original fragile Products-list search, with no
		// signal to the merchant that it's a best-effort guess rather than
		// a guaranteed destination. A `title` tooltip on the fallback case
		// only (never on a confirmed exact match) discloses this without
		// adding visible clutter to the common, working case.
		$title_attr = '';
		if ( null === $url ) {
			$url = admin_url( 'edit.php?post_type=product&s=' . rawurlencode( $product_name ) );
			$title_attr = ' title="' . esc_attr__( 'No exact product match found - showing search results instead.', 'copilt-recommendations-for-woocommerce' ) . '"';
		}
		return '<a class="aicc-insight-card__link" href="' . esc_url( $url ) . '"' . $title_attr . '>'
			. esc_html( $label )
			. ' <span aria-hidden="true">→</span></a>';
	}

	private function render_insights_inline( $base_url, $store_id, $api_key, $days, $prefetched_data = null ) {
		$data = $prefetched_data !== null
			? $prefetched_data
			: $this->fetch_insights_data( $base_url, $store_id, $api_key, $days );

		// Stage 1B-R2J closure round (D10 finding): <h3>, not <h2> -- see the
		// identical comment at the $sections loop's heading above.
		echo '<h3 class="aicc-section-heading">'
			. '<span class="dashicons dashicons-lightbulb aicc-section-icon"></span>'
			. esc_html__( 'Merchant Insights', 'copilt-recommendations-for-woocommerce' )
			. '</h3>';

		if ( $data === null ) {
			echo '<p class="aicc-insights-note">'
				. esc_html__( 'Merchant Insights can\'t be loaded right now. They will return automatically once the connection recovers.', 'copilt-recommendations-for-woocommerce' )
				. '</p>';
			return;
		}

		// ── Insufficient data state ───────────────────────────────────────────
		if ( empty( $data['sufficient_data'] ) ) {
			$current  = (int) ( $data['purchase_count']         ?? 0 );
			$required = (int) ( $data['min_purchases_required'] ?? 10 );
			$pct      = min( 100, $required > 0 ? round( $current / $required * 100 ) : 0 );

			echo '<div class="aicc-insight-empty">';
			echo '<span class="dashicons dashicons-clock aicc-insight-empty__icon"></span>';
			echo '<div>';
			echo '<div class="aicc-insight-empty__title">' . esc_html__( 'Insights unlocking soon', 'copilt-recommendations-for-woocommerce' ) . '</div>';
			echo '<div class="aicc-insight-empty__text">' . esc_html__( 'We need at least 10 orders before generating business insights.', 'copilt-recommendations-for-woocommerce' ) . '</div>';
			echo '<div class="aicc-insight-empty__progress">';
			echo '<div class="aicc-insight-empty__bar"><div class="aicc-insight-empty__fill" style="width:' . esc_attr( $pct . '%' ) . '"></div></div>';
			echo '<span class="aicc-insight-empty__count">' . esc_html( $current . ' / ' . $required ) . ' ' . esc_html__( 'purchases', 'copilt-recommendations-for-woocommerce' ) . '</span>';
			echo '</div>';
			echo '</div>';
			echo '</div>';
			return;
		}

		$purchase_count = (int) ( $data['purchase_count'] ?? 0 );
		$insights       = $data['insights'] ?? array();

		if ( empty( $insights ) ) {
			echo '<p class="aicc-insights-note">'
				. esc_html__( 'No unusual patterns detected yet. Keep growing your store data.', 'copilt-recommendations-for-woocommerce' )
				. '</p>';
			return;
		}

		// Data context line
		echo '<p class="aicc-insights-context">';
		echo '<span class="dashicons dashicons-database aicc-di-14 aicc-di-soft"></span>';
		echo esc_html( sprintf(
			/* translators: %s: formatted number of orders */ _n(
				'Based on %s order in this period',
				'Based on %s orders in this period',
				$purchase_count,
				'copilt-recommendations-for-woocommerce'
			),
			number_format_i18n( $purchase_count )
		) );
		echo '</p>';

		// ── Type metadata ─────────────────────────────────────────────────────
		// Extracted into the shared, public self::insight_type_meta() during
		// the Ask Reco Bilingual Conversation Quality Closure addendum, so
		// Ask Reco's own response-building code (class-aicc-reco.php) can
		// reuse this SAME localized copy instead of maintaining a second,
		// driftable copy or -- as it was previously doing -- printing the
		// Backend's raw English description/recommended_action text
		// unlocalized regardless of active locale (the exact class of bug
		// the R2I fix below already closed for this Dashboard card; Ask
		// Reco's separate code paths were never given the same fix). See
		// self::insight_type_meta()'s own docblock for the original R2I
		// reasoning, preserved there verbatim.
		$type_meta = self::insight_type_meta();

		// Metric label lookup, keyed by the Backend's stable `metric_code`
		// (same fix, same rationale, applied to the per-card metric chips --
		// their labels were also always raw, unlocalized Backend English
		// before this fix).
		$metric_labels = array(
			'product_purchases'          => __( 'Product purchases', 'copilt-recommendations-for-woocommerce' ),
			'share_of_store_purchases'   => __( 'Share of store purchases', 'copilt-recommendations-for-woocommerce' ),
			'typical_product_purchases'  => __( 'Typical product purchases', 'copilt-recommendations-for-woocommerce' ),
			'times_bought_together'      => __( 'Times bought together', 'copilt-recommendations-for-woocommerce' ),
			'pct_orders_with_both'       => __( '% of orders with both', 'copilt-recommendations-for-woocommerce' ),
			'store_average_pair_count'   => __( 'Store average pair count', 'copilt-recommendations-for-woocommerce' ),
			'add_to_cart_count'          => __( 'Add-to-cart count', 'copilt-recommendations-for-woocommerce' ),
			'purchase_count'             => __( 'Purchase count', 'copilt-recommendations-for-woocommerce' ),
			'cart_to_purchase_ratio'     => __( 'Cart-to-purchase ratio', 'copilt-recommendations-for-woocommerce' ),
			'store_average_ratio'        => __( 'Store average ratio', 'copilt-recommendations-for-woocommerce' ),
			'recommendation_clicks'      => __( 'Recommendation clicks', 'copilt-recommendations-for-woocommerce' ),
			'share_of_widget_clicks'     => __( 'Share of all widget clicks', 'copilt-recommendations-for-woocommerce' ),
			'store_average_clicks'       => __( 'Store average clicks', 'copilt-recommendations-for-woocommerce' ),
		);

		$conf_meta = array(
			'High'   => array(
				'bg'    => 'var(--aicc-success-bg)',
				'color' => 'var(--aicc-success-text)',
				'tip'   => __( 'High Confidence: Based on a clear pattern in your recent orders.', 'copilt-recommendations-for-woocommerce' ),
			),
			'Medium' => array(
				'bg'    => 'var(--aicc-warn-bg)',
				'color' => 'var(--aicc-warn-text)',
				'tip'   => __( 'Medium Confidence: Pattern detected but more data may improve reliability.', 'copilt-recommendations-for-woocommerce' ),
			),
			'Low'    => array(
				// R2F contrast-measurement finding: same --aicc-neutral-text
				// WCAG AA failure found and fixed on the identical
				// .aicc-insight-card__confidence badge in
				// momentum_evidence_band() -- same class/size/background.
				'bg'    => 'var(--aicc-neutral-bg)',
				'color' => 'var(--aicc-ink-muted)',
				'tip'   => __( 'Low Confidence: Early indication based on limited data.', 'copilt-recommendations-for-woocommerce' ),
			),
		);

		$insights     = $this->order_merchant_insights( $insights );
		$total        = count( $insights );
		$hidden_count = max( 0, $total - 1 );
		$extra_id     = 'aicc-insights-extra-' . wp_rand( 1000, 999999 );
		$show_text    = sprintf(
			/* translators: %d: number of additional insights */
			_n( 'Show %d More Insight', 'Show %d More Insights', $hidden_count, 'copilt-recommendations-for-woocommerce' ),
			$hidden_count
		);

		echo '<div class="aicc-insight-list">';
		echo '<div class="aicc-insights-featured-label">'
			. '<span class="dashicons dashicons-awards"></span>'
			. esc_html__( 'Top Recommendation', 'copilt-recommendations-for-woocommerce' )
			. '</div>';

		foreach ( $insights as $index => $insight ) {
			if ( 1 === $index && $hidden_count > 0 ) {
				echo '<button type="button" class="aicc-insights-toggle"'
					. ' aria-expanded="false"'
					. ' aria-controls="' . esc_attr( $extra_id ) . '"'
					. ' data-show-text="' . esc_attr( $show_text ) . '"'
					. ' data-hide-text="' . esc_attr__( 'Hide Insights', 'copilt-recommendations-for-woocommerce' ) . '">'
					. esc_html( $show_text )
					. '</button>';
				echo '<div id="' . esc_attr( $extra_id ) . '" class="aicc-insights-extra" hidden aria-hidden="true">';
			}

			$type       = $insight['type']               ?? '';
			// Forward-compat fallback only: every insight type the Backend
			// can currently emit (see the four-entry $type_meta table above)
			// is fully localized. This branch exists purely so a future,
			// not-yet-mapped type degrades to *something* readable instead
			// of a blank card -- it deliberately falls back to the Backend's
			// raw English (unavoidable: the Plugin has no localized copy for
			// a type it doesn't know about yet) rather than failing silently.
			// It should never be reached in production today.
			$meta       = $type_meta[ $type ] ?? array(
				'title'       => $insight['title'] ?? ucwords( str_replace( '_', ' ', $type ) ),
				'badge'       => ucwords( str_replace( '_', ' ', $type ) ),
				'description' => $insight['description']        ?? '',
				'action'      => $insight['recommended_action'] ?? '',
				'bg' => 'var(--aicc-neutral-bg)', 'color' => 'var(--aicc-ink-muted)', 'icon' => 'dashicons-info', 'ic_clr' => 'var(--aicc-ink-muted)',
			);
			$title      = $meta['title'];
			$subject    = $insight['subject']            ?? '';
			$desc       = $meta['description'];
			$action     = $meta['action'];
			$metrics    = $insight['metrics']            ?? array();
			// Stage 1B-R2I fix (real human-observed defect, found via actual
			// rendered Hebrew QA -- not the static translation-coverage
			// scan, which structurally cannot catch this class of bug):
			// compute_insight_confidence() returns the bare English word
			// 'High'/'Medium'/'Low', used BOTH as the $conf_meta lookup key
			// above and, previously, echoed directly as the badge's visible
			// text -- since it never passed through __(), no amount of PO
			// translation work could localize it. $confidence itself stays
			// the internal (English) lookup key; $confidence_label is the
			// separate, actually-localized value rendered to the merchant.
			$confidence       = $this->compute_insight_confidence( $type, $metrics );
			$cm               = $conf_meta[ $confidence ] ?? $conf_meta['Medium'];
			$confidence_labels = array(
				'High'   => __( 'High', 'copilt-recommendations-for-woocommerce' ),
				'Medium' => __( 'Medium', 'copilt-recommendations-for-woocommerce' ),
				'Low'    => __( 'Low', 'copilt-recommendations-for-woocommerce' ),
			);
			$confidence_label = $confidence_labels[ $confidence ] ?? $confidence;

			$card_class = 'aicc-insight-card' . ( 0 === $index ? ' aicc-insight-card--featured' : '' );
			echo '<div class="' . esc_attr( $card_class ) . '">';

			// Header: icon + title + type badge + confidence badge (right-aligned with tooltip)
			echo '<div class="aicc-insight-card__header">';
			echo '<span class="dashicons ' . esc_attr( $meta['icon'] ) . ' aicc-insight-card__icon" style="color:' . esc_attr( $meta['ic_clr'] ) . ';"></span>';
			echo '<span class="aicc-insight-card__title">' . esc_html( $title ) . '</span>';
			echo '<div class="aicc-badge-group">';
			echo '<span class="aicc-insight-card__badge" style="background:' . esc_attr( $meta['bg'] ) . ';color:' . esc_attr( $meta['color'] ) . ';">' . esc_html( $meta['badge'] ) . '</span>';
			echo '<span class="aicc-insight-card__confidence aicc-tip" '
				. 'style="background:' . esc_attr( $cm['bg'] ) . ';color:' . esc_attr( $cm['color'] ) . ';" '
				. 'data-tip="' . esc_attr( $cm['tip'] ) . '">'
				. esc_html( $confidence_label ) . ' ' . esc_html__( 'Confidence', 'copilt-recommendations-for-woocommerce' )
				. '</span>';
			echo '</div>';
			echo '</div>';

			if ( $subject ) {
				echo '<div class="aicc-insight-card__subject">' . esc_html( $subject ) . '</div>';
			}

			echo '<div class="aicc-insight-card__desc">' . esc_html( $desc ) . '</div>';

			if ( ! empty( $metrics ) ) {
				echo '<div class="aicc-metric-chips">';
				foreach ( $metrics as $metric ) {
					$metric_code  = $metric['metric_code'] ?? '';
					// Same forward-compat fallback rationale as $type_meta above:
					// only reached for a metric_code the Plugin doesn't know yet.
					$metric_label = $metric_labels[ $metric_code ] ?? ( $metric['label'] ?? '' );
					echo '<div class="aicc-metric-chip">';
					echo '<div class="aicc-metric-chip__label">' . esc_html( $metric_label ) . '</div>';
					// Metric values are Backend-formatted numbers/percentages
					// (locale-neutral digits, no natural-language words) --
					// <bdi> keeps them a single bidi-opaque unit so they
					// don't get reordered when this card renders RTL.
					echo '<div class="aicc-metric-chip__value"><bdi>' . esc_html( $metric['value'] ) . '</bdi></div>';
					echo '</div>';
				}
				echo '</div>';
			}

			if ( $action ) {
				echo '<div class="aicc-insight-card__action">';
				echo '<div class="aicc-insight-card__action-label">'
					. '<span class="dashicons dashicons-lightbulb aicc-di-13-amber"></span>'
					. esc_html__( 'Recommended Action', 'copilt-recommendations-for-woocommerce' )
					. '</div>';
				echo '<div class="aicc-insight-card__action-text">' . esc_html( $action ) . '</div>';
				echo '</div>';
			}

			/*
			 * Quiet next-step link where a real destination exists (Phase 5A).
			 * Uses only data already on the insight: the type and the product
			 * subject name. No link is rendered when neither applies.
			 *
			 * Bundle insights carry a COMBINED subject ("Product A + Product B").
			 * Searching WooCommerce Products for that whole string finds
			 * nothing, so bundle subjects are split into individual product
			 * names and each gets its own search link.
			 */
			$bundle_types = array(
				'strong_bundle',
				'strong_bundle_opportunity',
				'bundle_opportunity',
				'frequently_bought_together_opportunity',
				'product_relationship_opportunity',
			);
			$is_bundle = in_array( $type, $bundle_types, true ) || false !== strpos( $type, 'bundle' );

			if ( 'recommendation_winner' === $type ) {
				echo '<a class="aicc-insight-card__link" href="#aicc-operation-preview">'
					. esc_html__( 'Preview recommendations', 'copilt-recommendations-for-woocommerce' )
					. ' <span aria-hidden="true">→</span></a>';
			} elseif ( $is_bundle && '' !== $subject ) {
				// Split only on the backend's spaced " + " separator. Names that
				// legitimately contain "+" without spaces (e.g. "iPhone 15+") or
				// "&" (e.g. "Salt & Pepper Set") survive intact.
				$bundle_names = array_values( array_filter( array_map( 'trim', preg_split( '/\s+\+\s+/u', $subject ) ) ) );
				if ( count( $bundle_names ) >= 2 ) {
					echo '<div class="aicc-insight-card__links">';
					foreach ( $bundle_names as $bundle_name ) {
						echo wp_kses_post( self::render_insight_product_link(
							$bundle_name,
							sprintf(
								/* translators: %s: product name */
								__( 'View %s', 'copilt-recommendations-for-woocommerce' ),
								$bundle_name
							)
						) );
					}
					echo '</div>';
				} else {
					// Single product name after splitting.
					echo wp_kses_post( self::render_insight_product_link( $subject, __( 'Find in Products', 'copilt-recommendations-for-woocommerce' ) ) );
				}
			} elseif ( '' !== $subject ) {
				echo wp_kses_post( self::render_insight_product_link( $subject, __( 'Find in Products', 'copilt-recommendations-for-woocommerce' ) ) );
			}

			echo '</div>'; // aicc-insight-card
		}
		if ( $hidden_count > 0 ) {
			echo '</div>'; // aicc-insights-extra
		}
		echo '</div>'; // aicc-insight-list
	}

	// -------------------------------------------------------------------------
	// Catalog Quality inline section (Recommendation Engine v2, B4)
	//
	// Merchant-facing observability only — never affects which products the
	// shopper-facing widget recommends (RFC Case #17: Layer 0 never gates).
	// Reuses the existing Merchant Insights confidence-badge and
	// data-sufficiency-gate conventions above rather than inventing new ones
	// (RFC §1.6), fed by GET /v2/catalog-quality/summary.
	// -------------------------------------------------------------------------

	public static function fetch_catalog_quality_data( $base_url, $store_id, $api_key ) {
		$url = $base_url . '/v2/catalog-quality/summary'
			. '?store_id=' . rawurlencode( $store_id );

		$response = wp_remote_get( $url, array(
			'timeout' => 5,
			'headers' => AICC_API_Client::get_auth_headers(),
		) );

		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return null;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? $data : null;
	}

	private function render_catalog_quality_inline( $base_url, $store_id, $api_key, $prefetched_data = null ) {
		$data = $prefetched_data !== null
			? $prefetched_data
			: $this->fetch_catalog_quality_data( $base_url, $store_id, $api_key );

		// Stage 1B-R2J closure round (D10 finding): <h3>, not <h2> -- see the
		// identical comment at the $sections loop's heading above.
		echo '<h3 class="aicc-section-heading">'
			. '<span class="dashicons dashicons-yes-alt aicc-section-icon"></span>'
			. esc_html__( 'Catalog Quality', 'copilt-recommendations-for-woocommerce' )
			. '</h3>';

		if ( $data === null ) {
			echo '<p class="aicc-insights-note">'
				. esc_html__( 'Catalog quality can\'t be loaded right now. It will return automatically once the connection recovers.', 'copilt-recommendations-for-woocommerce' )
				. '</p>';
			return;
		}

		// ── Insufficient data state — no scan has completed yet ────────────────────────
		// Independent-review finding (Ask Reco Metric Picker round,
		// 2026-08-29): confirmed live that `sufficient_data === true` with
		// `maturity_score === null` (a malformed/contract-violating but not
		// impossible Backend payload -- nothing in PHP enforces the
		// Backend's own NOT NULL constraint) fell through this guard and
		// then, below, unconditionally rendered "0% of your catalog passes
		// every quality check" -- a fabricated zero alongside an "Unknown"
		// confidence band, directly contradicting resolve_catalog_maturity_
		// display() (AICC_Settings), which already correctly treated this
		// exact input as unavailable. Widened so a null maturity_score is
		// ALWAYS treated the same "not available yet" way regardless of
		// sufficient_data, matching the resolver Ask Reco now shares this
		// same registry/tooltip with -- one truth, not two.
		if ( empty( $data['sufficient_data'] ) || null === ( $data['maturity_score'] ?? null ) ) {
			echo '<div class="aicc-insight-empty">';
			echo '<span class="dashicons dashicons-clock aicc-insight-empty__icon"></span>';
			echo '<div>';
			echo '<div class="aicc-insight-empty__title">' . esc_html__( 'Catalog scan running', 'copilt-recommendations-for-woocommerce' ) . '</div>';
			echo '<div class="aicc-insight-empty__text">' . esc_html__( 'We\'re still scanning your catalog for missing images, generic titles, and uncategorized products. Check back soon.', 'copilt-recommendations-for-woocommerce' ) . '</div>';
			echo '</div>';
			echo '</div>';
			return;
		}

		$total       = (int) ( $data['total_products'] ?? 0 );
		$with_issues = (int) ( $data['products_with_issues'] ?? 0 );
		$maturity    = $data['maturity_score'];
		$pct         = round( (float) $maturity * 100 );

		// Same High/Medium/Low banding convention as the confidence badges
		// above — reused, not reinvented (RFC §1.6). $maturity is guaranteed
		// non-null here (the guard above now returns before this point for
		// a null score), so the "Unknown" band case that used to exist here
		// is no longer reachable.
		if ( $maturity >= 0.8 ) {
			$band = array( 'label' => __( 'Good', 'copilt-recommendations-for-woocommerce' ), 'bg' => 'var(--aicc-success-bg)', 'color' => 'var(--aicc-success-text)' );
		} elseif ( $maturity >= 0.5 ) {
			$band = array( 'label' => __( 'Fair', 'copilt-recommendations-for-woocommerce' ), 'bg' => 'var(--aicc-warn-bg)', 'color' => 'var(--aicc-warn-text)' );
		} else {
			$band = array( 'label' => __( 'Needs Attention', 'copilt-recommendations-for-woocommerce' ), 'bg' => 'var(--aicc-danger-bg)', 'color' => 'var(--aicc-danger-text)' );
		}

		echo '<p class="aicc-insights-context">';
		echo '<span class="dashicons dashicons-database aicc-di-14 aicc-di-soft"></span>';
		echo esc_html( sprintf(
			/* translators: %s: number of products scanned */
			__( 'Based on %s scanned products', 'copilt-recommendations-for-woocommerce' ),
			number_format_i18n( $total )
		) );
		echo '</p>';

		// Ask Reco Metric Picker round (2026-08-29): "Catalog Maturity" had
		// no "?" tooltip anywhere on the Dashboard before this round -- now
		// reads from self::metric_registry()['catalog_maturity']['tooltip'],
		// the SAME entry Ask Reco's metric picker/explanation flow reads,
		// via the same page-global .aicc-tip[data-tip] mechanism every other
		// KPI card tooltip on this page already uses (see render_performance_
		// section()'s own '?' spans).
		$catalog_maturity_meta = self::metric_registry()['catalog_maturity'];
		echo '<div class="aicc-insight-card aicc-insight-card--featured">';
		echo '<div class="aicc-insight-card__header">';
		echo '<span class="dashicons dashicons-chart-bar aicc-insight-card__icon" style="color:' . esc_attr( $band['color'] ) . ';"></span>';
		echo '<span class="aicc-insight-card__title">' . esc_html( $catalog_maturity_meta['label'] )
			. '<span class="aicc-tip" data-tip="' . esc_attr( $catalog_maturity_meta['tooltip'] ) . '" tabindex="0" aria-label="' . esc_attr( $catalog_maturity_meta['tooltip'] ) . '">?</span></span>';
		echo '<div class="aicc-badge-group">';
		echo '<span class="aicc-insight-card__confidence" style="background:' . esc_attr( $band['bg'] ) . ';color:' . esc_attr( $band['color'] ) . ';">'
			. esc_html( $band['label'] ) . '</span>';
		echo '</div>';
		echo '</div>';

		if ( $total > 0 ) {
			echo '<div class="aicc-insight-card__desc">' . esc_html( sprintf(
				/* translators: 1: percentage score, 2: products with at least one issue, 3: total products scanned */
				__( '%1$d%% of your catalog passes every quality check. %2$s of %3$s products have at least one issue (missing image, generic title, or no category).', 'copilt-recommendations-for-woocommerce' ),
				$pct,
				number_format_i18n( $with_issues ),
				number_format_i18n( $total )
			) ) . '</div>';
		} else {
			echo '<div class="aicc-insight-card__desc">' . esc_html__( 'No products found to scan yet.', 'copilt-recommendations-for-woocommerce' ) . '</div>';
		}

		if ( $with_issues > 0 ) {
			echo '<div class="aicc-insight-card__action">';
			echo '<div class="aicc-insight-card__action-label">'
				. '<span class="dashicons dashicons-lightbulb aicc-di-13-amber"></span>'
				. esc_html__( 'Recommended Action', 'copilt-recommendations-for-woocommerce' )
				. '</div>';
			echo '<div class="aicc-insight-card__action-text">' . esc_html__( 'Add missing product images, descriptive titles, and categories. This never blocks recommendations today, but a more complete catalog helps every future feature that reads it.', 'copilt-recommendations-for-woocommerce' ) . '</div>';
			echo '</div>';
		}

		echo '</div>'; // aicc-insight-card
	}

	/**
	 * Stage 1B-R2 Momentum -- GET /v2/momentum/summary. Same fetch pattern as
	 * fetch_catalog_quality_data() above (5s timeout, same auth headers,
	 * null on any non-200/transport failure).
	 */
	public static function fetch_momentum_data( $base_url, $store_id, $api_key ) {
		$url = $base_url . '/v2/momentum/summary'
			. '?store_id=' . rawurlencode( $store_id );

		$response = wp_remote_get( $url, array(
			'timeout' => 5,
			'headers' => AICC_API_Client::get_auth_headers(),
		) );

		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return null;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Confidence -> merchant-language evidence-strength band. Deliberately
	 * never shows the raw float (docs/trend-momentum-internal-signal-design.md
	 * Section 8 / R1 Reviewer L: "no false precision" -- a merchant gains
	 * nothing from "confidence: 0.42" that a plain-language band doesn't
	 * already convey, and a raw float invites exactly the kind of
	 * over-precise trust the calibration report explicitly warns against).
	 * REQUIRES CALIBRATION-adjacent product choice, thresholds not derived
	 * from merchant research -- a reasonable V1 default, not a statistical
	 * constant, so it lives here rather than in the backend.
	 */
	public static function momentum_evidence_band( $confidence ) {
		if ( $confidence >= 0.7 ) {
			return array( 'label' => __( 'Strong evidence', 'copilt-recommendations-for-woocommerce' ), 'bg' => 'var(--aicc-success-bg)', 'color' => 'var(--aicc-success-text)' );
		}
		// R2V rendered-review finding (Reviewer V2): this threshold was 0.4,
		// but the backend's own LOW_EVIDENCE_NOTE_CONFIDENCE_THRESHOLD
		// (app/momentum/constants.py) is 0.5 -- for confidence in [0.4, 0.5)
		// a card showed the "Moderate evidence" band AND the backend's
		// "small number of orders -- too early to act on" note at the same
		// time, reading as directly self-contradictory to a merchant.
		// Aligned to 0.5 so nothing carrying that caution note can ever be
		// labeled "Moderate."
		if ( $confidence >= 0.5 ) {
			return array( 'label' => __( 'Moderate evidence', 'copilt-recommendations-for-woocommerce' ), 'bg' => 'var(--aicc-warn-bg)', 'color' => 'var(--aicc-warn-text)' );
		}
		// R2F contrast-measurement finding: --aicc-neutral-text (#64748b, the
		// same value as --aicc-ink-soft) fails WCAG AA (measured 4.34:1,
		// needs 4.5:1) at this badge's 10px/700 size against
		// --aicc-neutral-bg -- the same known-bad token flagged by the
		// earlier UX-14 axe-core finding elsewhere in this file (see the
		// --aicc-ink-muted comment above). --aicc-ink-muted (#475569) is
		// that finding's confirmed-safe replacement for small text on this
		// background.
		return array( 'label' => __( 'Early signal', 'copilt-recommendations-for-woocommerce' ), 'bg' => 'var(--aicc-neutral-bg)', 'color' => 'var(--aicc-ink-muted)' );
	}

	/**
	 * A single merchant "consider" suggestion per product row (Phase 37/38's
	 * "help the merchant know what to inspect next" -- never a causal claim,
	 * never an automated action).
	 *
	 * Stage 1B-R2I localization fix (real human-observed defect): keyed off
	 * the Backend's stable `note_code` rather than `strpos()`-matching
	 * substrings of the Backend's raw English `note` text. The strpos()
	 * approach was itself an example of exactly the "fragile translation
	 * based on exact full English sentence matching" the localization
	 * architecture review flagged -- it happened to work only by
	 * coincidence of current English wording, and would have silently
	 * stopped matching (falling through to the generic fallback) the moment
	 * that wording changed. $note is kept as a fallback ONLY for a brief API
	 * version-skew window where an older Backend response has no
	 * `note_code` yet.
	 */
	public static function momentum_suggestion( $state, $note_code, $note = '' ) {
		$code = $note_code;
		if ( empty( $code ) && ! empty( $note ) ) {
			if ( false !== strpos( $note, 'out of stock' ) ) {
				$code = 'stockout_low_confidence';
			} elseif ( false !== strpos( $note, 'order size' ) ) {
				$code = 'conflicting_signals';
			} elseif ( false !== strpos( $note, 'small number' ) ) {
				$code = 'accelerating' === $state ? 'low_evidence_accelerating' : 'low_evidence_decelerating';
			}
		}

		switch ( $code ) {
			case 'stockout_low_confidence':
				return __( 'Check whether this product is back in stock - a decline reading while out of stock may not reflect falling demand.', 'copilt-recommendations-for-woocommerce' );
			case 'conflicting_signals':
				return __( 'Order count and total units told different stories this period. This may just be a change in order size, not demand. No action needed based on this alone.', 'copilt-recommendations-for-woocommerce' );
			case 'low_evidence_accelerating':
				// R2V rendered-review finding (Reviewer V1): this suggestion
				// previously near-duplicated the backend note directly above
				// it word-for-word (both said "too early to act on... avoid
				// increasing stock" / "small number of orders"), reading as
				// a copy/templating bug rather than two purposeful lines.
				// Rewritten to add NEW information (what would change the
				// read) instead of restating the caution the note already
				// gave.
				return __( 'Watch for a few more orders before treating this as a confirmed trend.', 'copilt-recommendations-for-woocommerce' );
			case 'low_evidence_decelerating':
				return __( 'A few more orders will make this reading more reliable.', 'copilt-recommendations-for-woocommerce' );
		}
		// The decelerating fallback explicitly nudges toward the promotion/
		// seasonal-echo check (R2 merchant reviewer finding): this generic
		// branch is exactly the case where the transparency mechanism (the
		// recent-vs-baseline periods sentence) is doing the real work, and
		// the original text gave no hint to actually look for a past sale
		// in the baseline period -- the single most likely real-world cause
		// of a decline reading that isn't genuine falling demand.
		return 'accelerating' === $state
			? __( 'Consider checking stock levels so you don\'t run out.', 'copilt-recommendations-for-woocommerce' )
			: __( 'If the earlier period (above) included a sale or promotion, that can look like a decline now. Check your order history for that stretch before changing anything. Otherwise, consider reviewing merchandising or checking for availability issues.', 'copilt-recommendations-for-woocommerce' );
	}

	/**
	 * Plugin-owned, localized rendering of the Backend's disclosed
	 * confidence-caveat note (Stage 1B-R2I fix, real human-observed
	 * defect). `$entry['note']` is raw English prose generated by the
	 * Python backend with no i18n of its own -- it was previously echoed
	 * verbatim with a `lang="en"` attribute as an accessibility-only
	 * mitigation (correct pronunciation for a screen reader) but was never
	 * actually translated, so it stayed English on an otherwise fully
	 * Hebrew page. Rendered from this Plugin-owned, fully localized table
	 * instead, keyed by the Backend's stable `note_code` (same one-of-four
	 * classification `momentum_suggestion()` above now also uses). Returns
	 * '' for an unmapped/missing code so the caller can fall back to the
	 * raw (still `lang="en"`-marked) text for API version-skew safety.
	 */
	public static function momentum_note_text( $note_code ) {
		switch ( $note_code ) {
			case 'stockout_low_confidence':
				return __( 'Recent orders are zero and this product is currently out of stock. This may reflect unavailability rather than falling demand.', 'copilt-recommendations-for-woocommerce' );
			case 'conflicting_signals':
				return __( 'Order count and total units moved in different directions this period - recent activity may reflect a shift in order size (e.g. fewer bulk orders or more small orders) rather than a genuine change in demand.', 'copilt-recommendations-for-woocommerce' );
			case 'low_evidence_accelerating':
				return __( 'Based on a small number of orders - too early to act on. Avoid increasing stock based on this alone.', 'copilt-recommendations-for-woocommerce' );
			case 'low_evidence_decelerating':
				return __( 'Based on a small number of orders. Interpret this decline with caution.', 'copilt-recommendations-for-woocommerce' );
		}
		return '';
	}

	/**
	 * Renders one product row: image, name, Rising/Declining badge, evidence
	 * band, plain-language recent-vs-baseline period comparison (the
	 * REQUIRED transparency mitigation for the promotion/seasonal-echo
	 * limitation -- see aicc-backend's docs/research/momentum-r2/
	 * 04-hysteresis-review.md -- a merchant who can see the exact dates has
	 * a chance to recognize "we ran a sale then" themselves), the backend's
	 * own disclosed note if any, and one suggestion. Never leads with a raw
	 * score/confidence number (Phase 37).
	 */
	public static function render_momentum_product_row( array $entry ) {
		// Explicit allow-list validation against the known contract shape
		// (R2 architecture reviewer finding): a missing/null/unexpected
		// `momentum_state` must SKIP this row, not silently fall through the
		// `'accelerating' === ...` check and mislabel a rising product as
		// "Declining" -- worse than either a clean crash or a clean omission.
		$momentum_state = $entry['momentum_state'] ?? null;
		if ( ! in_array( $momentum_state, array( 'accelerating', 'decelerating' ), true ) ) {
			return;
		}
		if ( empty( $entry['external_product_id'] ) || ! is_numeric( $entry['confidence'] ?? null ) ) {
			return;
		}

		$product = wc_get_product( (int) $entry['external_product_id'] );
		if ( ! $product ) {
			return; // deleted/unsynced product -- skip rather than render a broken row
		}

		$is_rising   = 'accelerating' === $momentum_state;
		$band        = self::momentum_evidence_band( (float) $entry['confidence'] );
		$note_code   = $entry['note_code'] ?? '';
		$suggestion  = self::momentum_suggestion( $momentum_state, $note_code, $entry['note'] ?? '' );
		// Vertical arrows only (dashicons-arrow-up-alt/-down-alt) -- these
		// represent a VALUE going up/down, not a spatial/reading-direction
		// icon, so they must NOT be mirrored in RTL (an up-trend is still
		// "up" regardless of text direction).
		$arrow_icon  = $is_rising ? 'dashicons-arrow-up-alt' : 'dashicons-arrow-down-alt';
		// R2G fix (independent Hebrew-copy reviewer finding): this badge use
		// and the section-heading use (below, in render_momentum_inline())
		// used to share one msgid ('Rising'/'Declining') via __(), so ONE
		// Hebrew translation had to work as both a compact per-row badge
		// AND a standalone section heading -- the reviewer found a bare
		// adjective reads as an incomplete sentence fragment in Hebrew as a
		// heading, while working fine as a badge. _x() with distinct
		// contexts gives translators two independent msgid/msgctxt entries
		// for the same English word without changing the English UI at all
		// (still just "Rising"/"Declining" in both places here).
		$state_label = $is_rising
			? _x( 'Rising', 'momentum per-product badge label', 'copilt-recommendations-for-woocommerce' )
			: _x( 'Declining', 'momentum per-product badge label', 'copilt-recommendations-for-woocommerce' );
		$state_class = $is_rising ? 'aicc-momentum-row--rising' : 'aicc-momentum-row--declining';

		// Guarded against non-string values (R2 Plugin security reviewer
		// finding): strtotime() on an array/object from a malformed or
		// compromised backend response throws an uncaught TypeError in
		// PHP 8+, which would fatal the ENTIRE settings page render, not
		// just this row.
		// R2F fix (RTL residual date-token-ordering finding, disclosed but
		// not fixed in R2V): confirmed by direct rendering test that a
		// PARAGRAPH-level `direction: ltr` (see the #aicc-momentum RTL CSS
		// block) is not enough -- the Unicode Bidi Algorithm still locally
		// reorders the EN (European Number) day/year digits around the
		// adjacent strong-RTL month name that date_i18n() produces in
		// Hebrew, even inside an isolated block, because isolation only
		// stops interaction with what's OUTSIDE the isolate, not bidi
		// resolution of characters INSIDE it. Wrapping the WHOLE date
		// string in <bdi> (tried first) did not fix it, for that reason.
		// What does: isolating ONLY the translated month-name substring
		// (the one non-numeric token `date_i18n()` can introduce) so it's
		// treated as a single opaque unit by the surrounding digits'
		// bidi resolution, instead of a raw strong-RTL character directly
		// adjacent to them. Handles both full ('F') and abbreviated ('M')
		// month names, since either can appear in the site's configured
		// `date_format` option; degrades to a harmless no-op for
		// all-numeric formats (e.g. "Y-m-d"), where there is no
		// translated word to isolate.
		$to_date = function ( $value ) {
			if ( ! is_string( $value ) ) {
				return '';
			}
			$ts = strtotime( $value );
			if ( ! $ts ) {
				return '';
			}
			$formatted = date_i18n( get_option( 'date_format' ), $ts );
			foreach ( array( 'F', 'M' ) as $month_format ) {
				$month_name = date_i18n( $month_format, $ts );
				if ( '' !== $month_name && false !== strpos( $formatted, $month_name ) ) {
					$formatted = str_replace( $month_name, '<bdi>' . esc_html( $month_name ) . '</bdi>', $formatted );
					break;
				}
			}
			// R2F follow-up (independent RTL reviewer finding): weekday
			// tokens ('l'/'D') are equally translated strong-RTL text
			// date_i18n() can emit -- same fix, same full-before-abbreviated
			// ordering rationale as the month loop above, kept as its own
			// loop since a format can contain both (e.g. "l, F j, Y").
			foreach ( array( 'l', 'D' ) as $day_format ) {
				$day_name = date_i18n( $day_format, $ts );
				if ( '' !== $day_name && false !== strpos( $formatted, $day_name ) ) {
					$formatted = str_replace( $day_name, '<bdi>' . esc_html( $day_name ) . '</bdi>', $formatted );
					break;
				}
			}
			return $formatted;
		};
		$recent_start   = $to_date( $entry['recent_period_start'] ?? null );
		$recent_end     = $to_date( $entry['recent_period_end'] ?? null );
		$baseline_start = $to_date( $entry['baseline_period_start'] ?? null );
		$baseline_end   = $to_date( $entry['baseline_period_end'] ?? null );

		echo '<div class="aicc-momentum-row ' . esc_attr( $state_class ) . '">';

		echo '<div class="aicc-momentum-row__media">';
		echo wp_kses_post( $product->get_image( 'thumbnail' ) );
		echo '</div>';

		echo '<div class="aicc-momentum-row__body">';
		echo '<div class="aicc-momentum-row__head">';
		// aria-label disambiguates the link's purpose out of context (R2
		// accessibility reviewer finding): a screen-reader user browsing a
		// "links list" would otherwise hear only repeated product names with
		// no indication this link opens the product's EDIT screen.
		echo '<a class="aicc-momentum-row__name" href="' . esc_url( get_edit_post_link( $product->get_id() ) ) . '" aria-label="' . esc_attr( sprintf(
			/* translators: %s: product name */
			__( 'Edit %s', 'copilt-recommendations-for-woocommerce' ),
			$product->get_name()
		) ) . '">' . esc_html( $product->get_name() ) . '</a>';
		echo '<span class="aicc-momentum-badge">'
			. '<span class="dashicons ' . esc_attr( $arrow_icon ) . '" aria-hidden="true"></span>'
			. esc_html( $state_label )
			. '</span>';
		echo '<span class="aicc-insight-card__confidence" style="background:' . esc_attr( $band['bg'] ) . ';color:' . esc_attr( $band['color'] ) . ';">'
			. esc_html( $band['label'] ) . '</span>';
		echo '</div>';

		// Explicit "last 14 days / previous 6 weeks" framing, not just raw
		// dates (R2 merchant reviewer finding: bare dates like "Jul 18–Aug 1
		// vs. Jun 6–Jul 18" were too subtle for a non-technical merchant to
		// connect to "we ran a sale in that window" -- the entire point of
		// this transparency mechanism, since hysteresis cannot solve the
		// promotion-echo problem automatically).
		// R2V rendered-review finding (Reviewer V2, BLOCKER): the raw
		// 14-day count vs. the raw 42-day (6-week) count can look
		// self-contradictory to a merchant reading literally -- e.g. "5
		// orders... vs. 6 orders..." labeled RISING, because the 42-day
		// total is naturally larger in absolute terms even when the RATE
		// has increased. The classification was always mathematically
		// correct (rate, not raw total, drives it), but the copy never
		// said so. Added a same-window-length ("per 14 days") normalized
		// figure alongside the still-shown raw 6-week total, so the
		// comparison a merchant actually reads is apples-to-apples,
		// without dropping the raw transparency figure this sentence
		// exists to guarantee. 3 = BASELINE_WINDOW_DAYS / RECENT_WINDOW_DAYS
		// (42/14) -- both windows are FIXED product policy (never
		// user-configurable), so this ratio is safe to state directly here
		// rather than re-derive from the API response.
		$baseline_per_recent_window = number_format_i18n( round( ( (int) $entry['baseline_distinct_orders'] ) / 3 ) );
		// $recent_start/$recent_end/$baseline_start/$baseline_end are
		// pre-escaped HTML fragments from $to_date() above -- do not
		// esc_html() them again here, and esc_html__() (not esc_html() on
		// the whole sprintf() result) protects the translated template
		// string itself instead. Independent security reviewer note: this
		// is safe NOT because these values are generically "pre-escaped"
		// text, but because $to_date()'s only untrusted input ($value, the
		// backend-supplied period date string) is passed exclusively
		// through strtotime() (which returns int|false, never reflects the
		// input string) before being used -- $formatted is built purely
		// from that integer timestamp plus this site's own date_format
		// option and WordPress's own locale files, none of which the
		// backend controls. If $to_date() is ever changed to build
		// $formatted from anything other than strtotime()'s return value,
		// this call site's missing esc_html() would need to be revisited.
		// R2H fix (human-observed finding, Section 15/26): the previous
		// single sentence packed BOTH the merchant-facing comparison AND
		// the exact calendar date ranges inline -- real, useful evidence,
		// but too much to scan at a glance, especially stacked across
		// several cards on mobile. Split into a short PRIMARY comparison
		// (still keeps the R2V "apples to apples" normalized-rate fix --
		// that one is safety-critical, not clutter, so it stays in the
		// always-visible primary line) and a native <details>/<summary>
		// secondary disclosure for the exact dates. <details> is a
		// deliberate choice over a custom JS toggle: zero new JS, zero
		// custom ARIA to get wrong (see Section 9) -- the browser's own
		// built-in disclosure semantics (Enter/Space toggles, correct
		// implicit role/state) are used as-is. Information is relocated,
		// never removed (Section 26/27) -- the exact dates are one tap/
		// click away, not deleted.
		echo '<p class="aicc-momentum-row__periods">' . sprintf(
			/* translators: 1: recent order count, 2: baseline order count, 3: baseline order count normalized to a 14-day period for apples-to-apples comparison with the recent count */
			esc_html__( '%1$s orders in the last 14 days vs. %2$s (about %3$s per 14 days) in the previous 6 weeks', 'copilt-recommendations-for-woocommerce' ),
			esc_html( number_format_i18n( (int) $entry['recent_distinct_orders'] ) ),
			esc_html( number_format_i18n( (int) $entry['baseline_distinct_orders'] ) ),
			esc_html( $baseline_per_recent_window )
		) . '</p>';
		echo '<details class="aicc-momentum-row__dates-details">';
		// Accessibility review finding (R2H): the disclosure marker was
		// originally a CSS `::before { content: "▸"; }` glyph. Whether
		// generated content like that gets exposed to the accessibility
		// tree (and potentially announced as a stray character, e.g.
		// "black right-pointing small triangle") is inconsistent across
		// browsers/engines and not something to leave to chance -- a real
		// DOM <span aria-hidden="true"> is unambiguous per spec regardless
		// of engine, while still letting the CSS below target and rotate
		// it exactly as before. Not the native default marker (suppressed
		// via list-style:none) because the native marker's rendering and
		// rotation-on-[open] styling are inconsistent across browsers;
		// this reimplements the SAME triangle concept, once, deliberately.
		echo '<summary>'
			. '<span class="aicc-momentum-row__dates-details-icon" aria-hidden="true"></span> '
			. esc_html__( 'Show exact dates', 'copilt-recommendations-for-woocommerce' )
			. '</summary>';
		echo '<p class="aicc-momentum-row__dates">' . wp_kses( sprintf(
			/* translators: 1: recent period start, 2: recent period end, 3: baseline period start, 4: baseline period end */
			esc_html__( 'Last 14 days: %1$s-%2$s. Previous 6 weeks: %3$s-%4$s.', 'copilt-recommendations-for-woocommerce' ),
			$recent_start,
			$recent_end,
			$baseline_start,
			$baseline_end
		), self::INLINE_KSES ) . '</p>';
		echo '</details>';

		if ( ! empty( $entry['note'] ) ) {
			// Stage 1B-R2I fix (real human-observed defect; supersedes the
			// R2G fix below): the Backend now sends a stable `note_code`
			// alongside its raw English `note` text specifically so the
			// Plugin can render its OWN localized copy instead of the
			// Backend's unlocalized prose -- see momentum_note_text() above.
			$localized_note = self::momentum_note_text( $note_code );
			if ( '' !== $localized_note ) {
				echo '<p class="aicc-momentum-row__note">'
					. '<span class="dashicons dashicons-info-outline" aria-hidden="true"></span> '
					. esc_html( $localized_note )
					. '</p>';
			} else {
				// R2G fix (independent accessibility reviewer finding),
				// kept as a fallback ONLY for a `note_code`-less API
				// response (version-skew window / unmapped future code):
				// this field is dynamic, untranslated English text
				// generated by the Python backend -- it never picks up the
				// site's own locale even on an otherwise fully-Hebrew page.
				// lang="en" lets a screen reader apply correct English
				// pronunciation rules to it instead of Hebrew ones, which
				// it would otherwise inherit from the surrounding
				// <html lang="he_IL">.
				echo '<p class="aicc-momentum-row__note">'
					. '<span class="dashicons dashicons-info-outline" aria-hidden="true"></span> '
					. '<span lang="en">' . esc_html( $entry['note'] ) . '</span>'
					. '</p>';
			}
		}

		echo '<p class="aicc-momentum-row__suggestion">' . esc_html( $suggestion ) . '</p>';
		echo '</div>'; // row__body

		echo '</div>'; // aicc-momentum-row
	}

	private function render_momentum_inline( $base_url, $store_id, $api_key, $prefetched_data = null ) {
		if ( ! self::is_momentum_enabled() ) {
			return;
		}
		// Defense-in-depth capability check (R2 Plugin security reviewer
		// finding): not currently exploitable, since render_page() already
		// gates the entire settings page with this same capability before
		// this method is ever reached -- but AICC_Trend_Intelligence::
		// render_dashboard_section() independently re-checks this too, and
		// this method should not be the one call site that regresses that
		// convention if it's ever called from a different context (an AJAX
		// handler, REST callback, or cron-triggered render).
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$data = $prefetched_data !== null
			? $prefetched_data
			: self::fetch_momentum_data( $base_url, $store_id, $api_key );

		echo '<section class="aicc-settings-card aicc-mk-panel" id="aicc-momentum" aria-label="' . esc_attr__( 'Momentum', 'copilt-recommendations-for-woocommerce' ) . '">';
		echo '<div class="aicc-settings-card__head">';
		echo '<div>';
		// Stage 1B-R2J closure round (D10 finding): <h3>, not <h2> -- Momentum
		// also sits inside the Analytics zone's own <h2>. .aicc-settings-title
		// is already used with both <h2> (top-level cards) and <h3> (nested
		// sub-headings, e.g. lines ~5973, ~6444) elsewhere in this same file,
		// confirming the class itself is tag-agnostic -- purely a semantic fix.
		echo '<h3 class="aicc-settings-title">' . esc_html__( 'Momentum', 'copilt-recommendations-for-woocommerce' ) . '</h3>';
		echo '<p class="aicc-settings-subtitle">' . esc_html__( 'Which products\' order activity is picking up or slowing down, based on your own last 14 vs. previous 42 days of orders. Advisory only - observed order frequency, not a demand forecast or market signal, and nothing here changes stock, pricing, or listings automatically.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		echo '</div>';
		echo '</div>';

		// ── System-failure state -- distinct from "nothing to report" ──────
		if ( $data === null ) {
			echo '<div class="aicc-zone-empty">';
			echo '<span class="dashicons dashicons-warning aicc-zone-empty__icon" aria-hidden="true"></span>';
			echo '<div class="aicc-zone-empty__title">' . esc_html__( 'Momentum can\'t be loaded right now', 'copilt-recommendations-for-woocommerce' ) . '</div>';
			echo '<div class="aicc-zone-empty__text">' . esc_html__( 'It will return automatically once the connection recovers.', 'copilt-recommendations-for-woocommerce' ) . '</div>';
			echo '</div>';
			echo '</section>';
			return;
		}

		$accelerating = (int) ( $data['accelerating_count'] ?? 0 );
		$decelerating = (int) ( $data['decelerating_count'] ?? 0 );
		$stable       = (int) ( $data['stable_count'] ?? 0 );
		$insufficient = (int) ( $data['insufficient_data_count'] ?? 0 );
		// R2F fix (timeout/network resilience testing finding): `?? array()`
		// only covers a MISSING key -- a malformed response where the key
		// is present but holds the wrong type (e.g. a string, from a
		// backend bug or a corrupted response) passed straight through,
		// and count( $top_rising ) below threw an uncaught TypeError,
		// fataling the ENTIRE settings page render, not just this section.
		// is_array() here guards the actual failure mode.
		$top_rising   = is_array( $data['top_accelerating'] ?? null ) ? $data['top_accelerating'] : array();
		$top_falling  = is_array( $data['top_decelerating'] ?? null ) ? $data['top_decelerating'] : array();
		$total_seen   = $accelerating + $decelerating + $stable + $insufficient;

		// ── Truly empty catalog / no order activity at all yet ─────────────
		if ( 0 === $total_seen ) {
			echo '<div class="aicc-insight-empty">';
			echo '<span class="dashicons dashicons-clock aicc-insight-empty__icon" aria-hidden="true"></span>';
			echo '<div>';
			echo '<div class="aicc-insight-empty__title">' . esc_html__( 'No order history yet', 'copilt-recommendations-for-woocommerce' ) . '</div>';
			echo '<div class="aicc-insight-empty__text">' . esc_html__( 'Momentum needs at least a few weeks of order history to say anything meaningful. Check back once your store has more orders.', 'copilt-recommendations-for-woocommerce' ) . '</div>';
			echo '</div>';
			echo '</div>';
			echo '</section>';
			return;
		}

		// ── Summary stat row -- always shown once there's ANY data ─────────
		// Git closure round (independent-review finding, metric-inventory
		// completeness): these 3 stats had no "?" tooltip affordance before
		// this round -- now read from self::metric_registry(), the SAME
		// entries Ask Reco's metric picker/explanation flow reads, matching
		// the Catalog Maturity precedent above.
		$momentum_registry = self::metric_registry();
		echo '<div class="aicc-momentum-summary">';
		echo '<span class="aicc-momentum-summary__stat aicc-momentum-summary__stat--rising">' . esc_html( sprintf(
			/* translators: %s: number of products */
			_n( '%s product rising', '%s products rising', $accelerating, 'copilt-recommendations-for-woocommerce' ),
			number_format_i18n( $accelerating )
		) ) . '<span class="aicc-tip" data-tip="' . esc_attr( $momentum_registry['momentum_accelerating_count']['tooltip'] ) . '" tabindex="0" aria-label="' . esc_attr( $momentum_registry['momentum_accelerating_count']['tooltip'] ) . '">?</span></span>';
		echo '<span class="aicc-momentum-summary__stat aicc-momentum-summary__stat--declining">' . esc_html( sprintf(
			/* translators: %s: number of products */
			_n( '%s product declining', '%s products declining', $decelerating, 'copilt-recommendations-for-woocommerce' ),
			number_format_i18n( $decelerating )
		) ) . '<span class="aicc-tip" data-tip="' . esc_attr( $momentum_registry['momentum_decelerating_count']['tooltip'] ) . '" tabindex="0" aria-label="' . esc_attr( $momentum_registry['momentum_decelerating_count']['tooltip'] ) . '">?</span></span>';
		if ( $insufficient > 0 ) {
			echo '<span class="aicc-momentum-summary__stat aicc-momentum-summary__stat--muted">' . esc_html( sprintf(
				/* translators: %s: number of products without enough order history yet */
				_n( '%s product without enough history yet', '%s products without enough history yet', $insufficient, 'copilt-recommendations-for-woocommerce' ),
				number_format_i18n( $insufficient )
			) ) . '<span class="aicc-tip" data-tip="' . esc_attr( $momentum_registry['momentum_insufficient_data_count']['tooltip'] ) . '" tabindex="0" aria-label="' . esc_attr( $momentum_registry['momentum_insufficient_data_count']['tooltip'] ) . '">?</span></span>';
		}
		echo '</div>'; // aicc-momentum-summary

		// ── "Nothing significant" state -- a SUCCESS state, not broken ─────
		if ( 0 === $accelerating && 0 === $decelerating ) {
			echo '<div class="aicc-insight-empty">';
			echo '<span class="dashicons dashicons-yes-alt aicc-insight-empty__icon" aria-hidden="true"></span>';
			echo '<div>';
			echo '<div class="aicc-insight-empty__title">' . esc_html__( 'Nothing significant to report', 'copilt-recommendations-for-woocommerce' ) . '</div>';
			echo '<div class="aicc-insight-empty__text">' . esc_html__( 'Order activity across your catalog looks steady right now - that\'s a good thing, not a missing feature.', 'copilt-recommendations-for-woocommerce' ) . '</div>';
			echo '</div>';
			echo '</div>';
			echo '</section>';
			return;
		}

		if ( ! empty( $top_rising ) ) {
			// R2G fix: distinct context from the per-row badge's _x() call
			// above (see render_momentum_product_row()) -- a bare heading
			// and a compact badge don't always want the same translation of
			// the same English word (independent Hebrew reviewer finding:
			// a bare adjective reads as an incomplete heading in Hebrew).
			echo '<h3 class="aicc-trend-subhead">' . esc_html_x( 'Rising', 'momentum section heading', 'copilt-recommendations-for-woocommerce' ) . '</h3>';
			// R2V rendered-review finding: the summary chip above shows the
			// TRUE count (e.g. "11 products rising"), but this list is
			// always capped (MOMENTUM_TOP_N=10 backend-side) -- with no
			// explanation, a merchant sees "11" in the chip and only 10 rows
			// below it, which reads as broken rather than intentional.
			if ( count( $top_rising ) < $accelerating ) {
				echo '<p class="aicc-trend-subhead__note">' . esc_html( sprintf(
					/* translators: 1: number of products shown, 2: total number of rising products */
					__( 'Showing the top %1$s of %2$s, sorted by evidence strength.', 'copilt-recommendations-for-woocommerce' ),
					number_format_i18n( count( $top_rising ) ),
					number_format_i18n( $accelerating )
				) ) . '</p>';
			}
			// R2F fix (product-resolution counting-mismatch finding): the
			// "showing top N of M" note above only discloses the
			// backend-side MOMENTUM_TOP_N cap -- it says nothing about rows
			// render_momentum_product_row() itself silently skips (deleted/
			// unsynced WooCommerce product, malformed entry). Without this,
			// a merchant could see "3 products rising" in the summary chip,
			// $top_rising containing exactly 3 entries (no cap note shown),
			// yet only 2 rows on screen with zero explanation -- indistinguishable
			// from a bug. Counting actual rendered output (not just array
			// length) catches this the same way regardless of *why* a row
			// didn't render.
			echo '<div class="aicc-momentum-list">';
			$rising_rendered = 0;
			foreach ( $top_rising as $entry ) {
				// R2F fix (timeout/network resilience finding): a malformed
				// response can hold a non-array element inside an otherwise-
				// valid array (e.g. a stray string) -- render_momentum_product_row()'s
				// `array $entry` type-hint throws an uncaught TypeError for
				// that, fataling the whole page mid-render. Skipped the same
				// way as any other malformed entry.
				if ( ! is_array( $entry ) ) {
					continue;
				}
				ob_start();
				self::render_momentum_product_row( $entry );
				$row_output = ob_get_clean();
				if ( '' !== $row_output ) {
					$rising_rendered++;
				}
				echo $row_output; // phpcs:ignore WordPress.Security.EscapeOutput -- already-escaped markup from render_momentum_product_row().
			}
			echo '</div>';
			if ( $rising_rendered < count( $top_rising ) ) {
				echo '<p class="aicc-trend-subhead__note">' . esc_html( sprintf(
					/* translators: %s: number of rising products temporarily omitted because their product record could not be resolved */
					_n(
						'%s product was left out of this list because it could no longer be matched to a product in your catalog.',
						'%s products were left out of this list because they could no longer be matched to a product in your catalog.',
						count( $top_rising ) - $rising_rendered,
						'copilt-recommendations-for-woocommerce'
					),
					number_format_i18n( count( $top_rising ) - $rising_rendered )
				) ) . '</p>';
			}
		}

		if ( ! empty( $top_falling ) ) {
			echo '<h3 class="aicc-trend-subhead">' . esc_html_x( 'Declining', 'momentum section heading', 'copilt-recommendations-for-woocommerce' ) . '</h3>';
			if ( count( $top_falling ) < $decelerating ) {
				echo '<p class="aicc-trend-subhead__note">' . esc_html( sprintf(
					/* translators: 1: number of products shown, 2: total number of declining products */
					__( 'Showing the top %1$s of %2$s, sorted by evidence strength.', 'copilt-recommendations-for-woocommerce' ),
					number_format_i18n( count( $top_falling ) ),
					number_format_i18n( $decelerating )
				) ) . '</p>';
			}
			echo '<div class="aicc-momentum-list">';
			$falling_rendered = 0;
			foreach ( $top_falling as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				ob_start();
				self::render_momentum_product_row( $entry );
				$row_output = ob_get_clean();
				if ( '' !== $row_output ) {
					$falling_rendered++;
				}
				echo $row_output; // phpcs:ignore WordPress.Security.EscapeOutput -- already-escaped markup from render_momentum_product_row().
			}
			echo '</div>';
			if ( $falling_rendered < count( $top_falling ) ) {
				echo '<p class="aicc-trend-subhead__note">' . esc_html( sprintf(
					/* translators: %s: number of declining products temporarily omitted because their product record could not be resolved */
					_n(
						'%s product was left out of this list because it could no longer be matched to a product in your catalog.',
						'%s products were left out of this list because they could no longer be matched to a product in your catalog.',
						count( $top_falling ) - $falling_rendered,
						'copilt-recommendations-for-woocommerce'
					),
					number_format_i18n( count( $top_falling ) - $falling_rendered )
				) ) . '</p>';
			}
		}

		echo '</section>';
	}

	private function order_merchant_insights( array $insights ) {
		$priority_order = array(
			'high_interest_low_conversion' => 1,
			'high_interest_low_purchase'   => 1,
			'hot_product'                  => 2,
			'strong_bundle_opportunity'    => 3,
			'strong_bundle'                => 3,
			'recommendation_winner'        => 4,
		);

		foreach ( $insights as $index => &$insight ) {
			$insight['_aicc_original_index'] = $index;
		}
		unset( $insight );

		$has_explicit_priority = false;
		foreach ( $insights as $insight ) {
			if ( isset( $insight['priority_score'] ) && is_numeric( $insight['priority_score'] ) ) {
				$has_explicit_priority = true;
				break;
			}
			if ( isset( $insight['priority'] ) && is_numeric( $insight['priority'] ) ) {
				$has_explicit_priority = true;
				break;
			}
		}

		usort( $insights, function ( $a, $b ) use ( $priority_order, $has_explicit_priority ) {
			if ( $has_explicit_priority ) {
				$a_score = isset( $a['priority_score'] ) && is_numeric( $a['priority_score'] )
					? (float) $a['priority_score']
					: ( isset( $a['priority'] ) && is_numeric( $a['priority'] ) ? (float) $a['priority'] : null );
				$b_score = isset( $b['priority_score'] ) && is_numeric( $b['priority_score'] )
					? (float) $b['priority_score']
					: ( isset( $b['priority'] ) && is_numeric( $b['priority'] ) ? (float) $b['priority'] : null );

				if ( $a_score !== null || $b_score !== null ) {
					if ( $a_score === null ) {
						return 1;
					}
					if ( $b_score === null ) {
						return -1;
					}
					if ( $a_score !== $b_score ) {
						return $b_score <=> $a_score;
					}
				}
			}

			$a_type = $a['type'] ?? '';
			$b_type = $b['type'] ?? '';
			$a_rank = $priority_order[ $a_type ] ?? PHP_INT_MAX;
			$b_rank = $priority_order[ $b_type ] ?? PHP_INT_MAX;

			if ( $a_rank !== $b_rank ) {
				return $a_rank <=> $b_rank;
			}

			return (int) ( $a['_aicc_original_index'] ?? 0 ) <=> (int) ( $b['_aicc_original_index'] ?? 0 );
		} );

		foreach ( $insights as &$insight ) {
			unset( $insight['_aicc_original_index'] );
		}
		unset( $insight );

		return $insights;
	}

	// -------------------------------------------------------------------------
	// Insight confidence — rule-based, no AI
	// -------------------------------------------------------------------------

	private function compute_insight_confidence( $type, $metrics ) {
		// Stage 1B-R2I fix: keyed by the backend's stable `metric_code`
		// rather than its raw (English, unlocalized) `label` text -- the
		// same fragile-English-string-matching pattern the localization
		// review flagged elsewhere. `label` was never displayed from this
		// lookup (this method only computes a High/Medium/Low badge), so
		// this was never a translation bug, but it was the identical class
		// of fragility: a copy change to `label` alone would have silently
		// broken this computation. metric_code exists precisely to be the
		// stable identifier for this.
		$m = array();
		foreach ( $metrics as $metric ) {
			$m[ $metric['metric_code'] ?? $metric['label'] ] = $metric['value'];
		}

		switch ( $type ) {
			case 'hot_product':
				// share_of_store_purchases: "45.2%" → 45.2
				$share = floatval( $m['share_of_store_purchases'] ?? '0' );
				return $share >= 35 ? 'High' : ( $share >= 25 ? 'Medium' : 'Low' );

			case 'strong_bundle':
				// times_bought_together: "12"
				$times = intval( $m['times_bought_together'] ?? '0' );
				return $times >= 10 ? 'High' : ( $times >= 5 ? 'Medium' : 'Low' );

			case 'high_interest_low_purchase':
				// Conversion ratios are inherently noisy; cap at Medium.
				return 'Medium';

			case 'recommendation_winner':
				// share_of_widget_clicks: "52.0%"
				$share = floatval( $m['share_of_widget_clicks'] ?? '0' );
				return $share >= 50 ? 'High' : ( $share >= 30 ? 'Medium' : 'Low' );

			default:
				return 'Medium';
		}
	}

	// -------------------------------------------------------------------------
	// Static getter — use throughout the plugin
	// -------------------------------------------------------------------------

	/**
	 * @param string $key
	 * @param mixed  $default Falls back to DEFAULTS array, then this value.
	 * @return mixed
	 */
	/** Per-request copy of the settings option. Dropped whenever the option changes (see __construct()), so a save is visible to the rest of the same request. */
	private static $options_cache = null;

	public static function flush_options_cache() {
		self::$options_cache = null;
	}

	public static function get( $key, $default = null ) {
		if ( null === self::$options_cache ) {
			self::$options_cache = (array) get_option( self::OPTION_NAME, array() );
		}
		$options = self::$options_cache;
		$merged = array_merge( self::DEFAULTS, $options );
		// Guideline 10 of the WordPress.org Plugin Directory: the storefront credit must default to OFF there. The WordPress.org build sets that
		// default through this filter (includes/aicc-endpoint-defaults.php); a value the merchant has saved is never overridden.
		if ( 'widget_branding_enabled' === $key && ! array_key_exists( $key, $options ) ) {
			$merged[ $key ] = self::default_for( $key );
		}
		// WordPress.org profile (guidelines 7, 9, 10): the storefront credit and the shopper tracking are OFF until the merchant ticks an explicit, separate opt-in
		// that is stored under its own option. A value saved under the legacy keys (the private build's defaults, a wizard save, an upgrade-over) is NOT consent and is ignored.
		if ( 'widget_branding_enabled' === $key && self::explicit_credit_optin_required() ) {
			$merged[ $key ] = self::credit_optin_recorded() ? '1' : '0';
		}
		if ( 'tracking_enabled' === $key && self::explicit_shopper_optin_required() ) {
			$merged[ $key ] = self::shopper_tracking_optin_recorded() ? '1' : '0';
		}
		return isset( $merged[ $key ] ) ? $merged[ $key ] : $default;
	}

	/** wp_kses() allow-list of the date labels: <bdi> (Hebrew/Arabic digit isolation) without attributes; wp_kses_post() would strip it. */
	const INLINE_KSES = array( 'bdi' => array() );

	/** Escapes a fragment that may contain the <bdi> isolation tags the date labels use (wp_kses_post() would strip <bdi>): <bdi> without attributes is kept, everything else is removed. */
	public static function kses_inline( $html ) {
		return wp_kses( (string) $html, self::INLINE_KSES );
	}

	/** Every built-in default with the profile-dependent ones applied (what a store that never saved the option effectively has). */
	public static function effective_defaults() {
		$defaults = self::DEFAULTS;
		$defaults['widget_branding_enabled'] = (string) self::default_for( 'widget_branding_enabled' );
		if ( self::explicit_credit_optin_required() ) {
			$defaults['widget_branding_enabled'] = '0';
		}
		if ( self::explicit_shopper_optin_required() ) {
			$defaults['tracking_enabled'] = '0';
		}
		return $defaults;
	}

	/** The built-in default of a setting, after the `aicc_default_<key>` filter (a distribution-profile default; saved values never go through it). */
	public static function default_for( $key ) {
		$value = isset( self::DEFAULTS[ $key ] ) ? self::DEFAULTS[ $key ] : null;
		return apply_filters( 'aicc_default_' . $key, $value );
	}

	// -------------------------------------------------------------------------
	// Distribution profile (WordPress.org Plugin Directory) switches
	//
	// One source tree serves the private build and the directory build. The directory build ships includes/aicc-endpoint-defaults.php (generated, absent in
	// the private build); its presence is the default of every switch below, and each is also a filter so a site or a test can set it either way. In the
	// private profile all of them are false and the behaviour is exactly what it was before.
	// -------------------------------------------------------------------------

	/** True in the WordPress.org build (the generated defaults file ships), unless a filter says otherwise. */
	public static function directory_profile() {
		static $has_file = null;
		if ( null === $has_file ) {
			$has_file = defined( 'AICC_PLUGIN_DIR' ) && is_readable( AICC_PLUGIN_DIR . 'includes/aicc-endpoint-defaults.php' );
		}
		return (bool) apply_filters( 'aicc_directory_profile', $has_file );
	}

	/** Guidelines 5 and 6: every local feature (settings, readiness, setup status, diagnostics, local Ask Reco answers) works in every plan state; only what needs the hosted service is gated. */
	public static function local_features_always_available() {
		return true;
	}

	/** Guideline 10: the storefront credit renders only after an explicit opt-in recorded under aicc_credit_optin. */
	public static function explicit_credit_optin_required() {
		return (bool) apply_filters( 'aicc_credit_requires_explicit_optin', self::directory_profile() );
	}

	/** Guidelines 7 and 9: shopper cookies and events need the merchant's explicit opt-in (aicc_shopper_tracking_optin) AND the shopper's explicit consent. P47: the same in both editions. */
	public static function explicit_shopper_optin_required() {
		return (bool) apply_filters( 'aicc_shopper_tracking_requires_explicit_optin', true ); // P47: both editions (was directory_profile() only)
	}

	/** Guidelines 7 and 9: nothing is sent to the service until the merchant acknowledged the data categories (aicc_data_ack_at). */
	public static function connect_acknowledgement_required() {
		return (bool) apply_filters( 'aicc_connect_requires_acknowledgement', self::directory_profile() );
	}

	/** Guideline 9: order payloads carry no customer id, no email hash, no billing country and no visitor/session ids without shopper tracking consent. P47: the same in both editions. */
	public static function minimise_order_payload() {
		return (bool) apply_filters( 'aicc_minimise_order_payload', true ); // P47: both editions send the same reduced order facts (was directory_profile() only)
	}

	private static function optin_recorded( $option ) {
		$record = get_option( $option, array() );
		return is_array( $record ) && ! empty( $record['at'] );
	}

	public static function credit_optin_recorded() {
		return self::optin_recorded( self::CREDIT_OPTIN_OPTION );
	}

	public static function shopper_tracking_optin_recorded() {
		return self::optin_recorded( self::SHOPPER_TRACKING_OPTIN_OPTION );
	}

	/** The ONE decision whether the storefront "Powered by" credit may render (visible text and accessible label alike). */
	public static function credit_opted_in() {
		if ( self::explicit_credit_optin_required() ) {
			return self::credit_optin_recorded();
		}
		return '1' === (string) self::get( 'widget_branding_enabled', '0' );
	}

	/** When the merchant turned shopper statistics on (the opt-in record's UTC time) as a unix timestamp; 0 when there is no usable record. */
	public static function shopper_tracking_optin_timestamp() {
		$record = get_option( self::SHOPPER_TRACKING_OPTIN_OPTION, array() );
		$ts     = ( is_array( $record ) && ! empty( $record['at'] ) ) ? strtotime( (string) $record['at'] ) : false;
		return false === $ts ? 0 : (int) $ts;
	}

	/** The merchant's own shopper-tracking switch (the opt-in record in the directory build, the legacy setting otherwise). The shopper's consent is a separate, additional condition (AICC_Consent). */
	public static function shopper_tracking_switch_on() {
		if ( self::explicit_shopper_optin_required() ) {
			return self::shopper_tracking_optin_recorded();
		}
		return '1' === (string) self::get( 'tracking_enabled' );
	}

	/** Record (or remove) an explicit opt-in: when, by whom, record version. Only called from the merchant's own Settings form post. */
	private static function write_optin( $option, $on ) {
		if ( $on ) {
			if ( ! self::optin_recorded( $option ) ) {
				update_option( $option, array( 'at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'by' => (int) get_current_user_id(), 'v' => 1 ), false );
			}
		} else {
			delete_option( $option );
		}
	}

	/** True while WordPress is processing a post of THIS plugin's settings form (options.php has already verified the nonce and the capability). */
	private static function is_settings_form_post() {
		// the field `option_page` is client-supplied, so it proves nothing by itself. The real settings form goes through options.php, which needs manage_options and
		// the nonce of the group; both are checked here again, so a lower role (or the setup guide's own save) can never take the path that records or revokes the opt-ins.
		if ( ! isset( $_POST['option_page'] ) || ! current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified just below.
			return false;
		}
		if ( self::OPTION_GROUP !== sanitize_key( wp_unslash( $_POST['option_page'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- see above.
			return false;
		}
		$aicc_nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- this IS the verification.
		return '' !== $aicc_nonce && false !== wp_verify_nonce( $aicc_nonce, self::OPTION_GROUP . '-options' );
	}


	// -------------------------------------------------------------------------
	// Connect acknowledgement (WordPress.org profile)
	// -------------------------------------------------------------------------

	/** The UTC time the merchant acknowledged what AICC receives, or ''. */
	public static function data_ack_at() {
		$at = get_option( self::DATA_ACK_OPTION, '' );
		// only an ISO-8601 UTC time written by record_data_ack() counts; any other value is no acknowledgement.
		return ( is_string( $at ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|\+00:00)\z/', $at ) ) ? $at : '';
	}

	/** The version of the acknowledged list: a record without a version is version 1 (the list of 1.1.5). */
	public static function data_ack_version() {
		return (int) get_option( self::DATA_ACK_VERSION_OPTION, 1 );
	}

	/** True when nothing is required (private profile) or the merchant has acknowledged. Every request to AICC waits for this. */
	public static function data_acknowledged() {
		return ! self::connect_acknowledgement_required() || ( '' !== self::data_ack_at() && self::data_ack_version() >= self::DATA_ACK_VERSION );
	}

	/**
	 * Withdraw the acknowledgement (directory profile): sending pauses at once, queued jobs are cancelled, nothing is deleted at the service. the merchant's shopper-tracking
	 * opt-in is cleared too (a new confirmation must not resume tracking without a fresh choice; the "Powered by" credit choice may stay), and the time of the withdrawal is kept
	 * locally (UTC) as a record.
	 */
	public static function withdraw_data_ack() {
		delete_option( self::DATA_ACK_OPTION );
		delete_option( self::DATA_ACK_OPTION . '_by' );
		delete_option( self::DATA_ACK_VERSION_OPTION );
		delete_option( self::SHOPPER_TRACKING_OPTIN_OPTION );
		update_option( self::DATA_ACK_WITHDRAWN_OPTION, gmdate( 'Y-m-d\TH:i:s\Z' ), false );
		if ( class_exists( 'AICC_Minimiser' ) ) {
			AICC_Minimiser::cancel_legacy_jobs();
		}
		self::maybe_record_ack_pause();
	}

	/**
	 * Why sending is paused, for the wording of the confirmation panel: 'version' (a confirmation exists but of an older list), 'withdrawn' (the merchant withdrew it; the record of that
	 * is kept) or 'upgrade' (a connected store that came over from an earlier build and never confirmed).
	 */
	public static function ack_pause_cause() {
		if ( '' !== self::data_ack_at() ) {
			return 'version';
		}
		$w = get_option( self::DATA_ACK_WITHDRAWN_OPTION, '' );
		return ( is_string( $w ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', $w ) ) ? 'withdrawn' : 'upgrade';
	}

	/** Record the acknowledgement once: UTC time and the acting user. */
	public static function record_data_ack() {
		if ( ! self::data_acknowledged() ) {
			update_option( self::DATA_ACK_OPTION, gmdate( 'Y-m-d\TH:i:s\Z' ), false );
			update_option( self::DATA_ACK_OPTION . '_by', (int) get_current_user_id(), false );
			update_option( self::DATA_ACK_VERSION_OPTION, self::DATA_ACK_VERSION, false );
			// Jobs an older build queued before the swap must not go out with the old data (they are re-minimised when sent, and cancelled here as well).
			if ( class_exists( 'AICC_Minimiser' ) ) {
				AICC_Minimiser::cancel_legacy_jobs();
			}
			// R2: whatever changed while the store was paused (products, prices, deleted products, orders) is caught up now; once, and only for a store that was paused.
			$since = (string) get_option( self::ACK_PAUSE_OPTION, '' );
			if ( '' !== $since ) {
				delete_option( self::ACK_PAUSE_OPTION );
				if ( class_exists( 'AICC_Returning_Merchant' ) ) {
					AICC_Returning_Merchant::after_ack( $since );
				}
			}
		}
	}

	/**
	 * R2: remembers WHEN the pause began. Called on every request (init); in the directory profile, for a store that holds a connection and has not acknowledged,
	 * the first call records the time (UTC) and no later call changes it. Fresh installs (no connection), acknowledged stores and the private profile record nothing.
	 */
	public static function maybe_record_ack_pause() {
		if ( ! self::connect_acknowledgement_required() || self::data_acknowledged() || '' !== (string) get_option( self::ACK_PAUSE_OPTION, '' ) ) {
			return;
		}
		if ( ! class_exists( 'AICC_License_Client' ) || ! AICC_License_Client::has_active_binding() ) {
			return;
		}
		update_option( self::ACK_PAUSE_OPTION, gmdate( 'Y-m-d\TH:i:s\Z' ), false );
		if ( class_exists( 'AICC_Minimiser' ) ) {
			AICC_Minimiser::cancel_legacy_jobs(); // the queue of the older build is dropped when the pause is recorded
		}
	}

	/** Is the one "sending is paused" notice due for the current user on the current screen? Only for a store that was connected before the upgrade (a pause was recorded), not acknowledged, for someone who manages the shop. */
	private static function ack_pause_notice_due() {
		if ( ! self::connect_acknowledgement_required() || self::data_acknowledged() || '' === (string) get_option( self::ACK_PAUSE_OPTION, '' ) ) {
			return false;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) || get_user_meta( get_current_user_id(), self::ACK_NOTICE_DISMISS_META, true ) ) {
			return false;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! isset( $screen->id ) ) {
			return false;
		}
		$id = (string) $screen->id;
		if ( false !== strpos( $id, 'ai-commerce-copilot' ) ) {
			return false; // the plugin's own page carries the confirmation itself
		}
		$post_type = isset( $screen->post_type ) ? (string) $screen->post_type : '';
		return 'plugins' === $id || false !== strpos( $id, 'woocommerce' ) || false !== strpos( $id, 'wc-' ) || in_array( $post_type, array( 'product', 'shop_order' ), true ) || in_array( $id, array( 'edit-shop_order', 'shop_order' ), true );
	}

	/** R2: ONE functional, dismissible, capability-checked notice: on the Plugins screen and on WooCommerce screens only, until the merchant confirms or dismisses it. */
	public static function render_ack_pause_notice() {
		if ( ! self::ack_pause_notice_due() ) {
			return;
		}
		$open    = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		$dismiss = wp_nonce_url( add_query_arg( 'aicc_dismiss_ack_notice', '1' ), self::ACK_NOTICE_DISMISS_NONCE );
		?>
		<div class="notice notice-warning" id="aicc-ack-pause-notice">
			<p>
				<?php esc_html_e( 'Copilt sending is paused until you confirm.', 'copilt-recommendations-for-woocommerce' ); ?>
				<a href="<?php echo esc_url( $open ); ?>"><?php esc_html_e( 'Open Copilt.', 'copilt-recommendations-for-woocommerce' ); ?></a>
				<a href="<?php echo esc_url( $dismiss ); ?>"><?php esc_html_e( 'Dismiss', 'copilt-recommendations-for-woocommerce' ); ?></a>
			</p>
		</div>
		<?php
	}

	/** R2: remembers (per user) that the notice was dismissed. Needs the capability and the nonce. */
	public static function handle_ack_notice_dismissal() {
		if ( ! isset( $_GET['aicc_dismiss_ack_notice'] ) || '1' !== sanitize_text_field( wp_unslash( $_GET['aicc_dismiss_ack_notice'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified just below.
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), self::ACK_NOTICE_DISMISS_NONCE ) ) {
			return;
		}
		update_user_meta( get_current_user_id(), self::ACK_NOTICE_DISMISS_META, '1' );
		$back = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( remove_query_arg( array( 'aicc_dismiss_ack_notice', '_wpnonce' ), wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by esc_url_raw.
		wp_safe_redirect( '' !== $back ? $back : admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * May an action that starts talking to AICC go ahead? True when acknowledged already, or when the merchant ticks the box with this very request
	 * (which records it). False means: send nothing.
	 */
	public static function ack_for_request( $ticked_now ) {
		if ( self::data_acknowledged() ) {
			return true;
		}
		if ( $ticked_now && current_user_can( 'manage_woocommerce' ) ) {
			self::record_data_ack();
			return true;
		}
		return false;
	}

	public static function data_ack_required_message() {
		return __( 'Please confirm what Copilt receives (tick the box) before connecting. Nothing has been sent to Copilt.', 'copilt-recommendations-for-woocommerce' );
	}

	/** Public addresses of the service's Terms of Use and Privacy Policy (the same ones the readme lists). */
	public static function service_legal_urls() {
		$base = class_exists( 'AICC_License_Client' ) ? AICC_License_Client::get_base_url() : '';
		$base = '' === $base ? 'https://www.copilt.org' : untrailingslashit( $base );
		return array( 'terms' => $base . '/terms/', 'privacy' => $base . '/privacy/' );
	}

	/**
	 * The unticked acknowledgement checkbox with the list of what AICC receives and the links. Printed in the Connect panel, in the recovery-key form
	 * and in the standalone panel for an install that already has a connection. Nothing is printed outside the WordPress.org profile or once acknowledged.
	 * No wording here claims that hashing or pseudonyms make anything anonymous.
	 */
	public static function render_data_ack_fields( $context, $field_name = 'aicc_data_ack' ) {
		if ( self::data_acknowledged() ) {
			return;
		}
		$urls = self::service_legal_urls();
		$id   = 'aicc-data-ack-' . sanitize_key( $context );
		?>
		<div class="aicc-data-ack">
			<p class="aicc-data-ack__title"><strong><?php esc_html_e( 'What Copilt receives', 'copilt-recommendations-for-woocommerce' ); ?></strong></p>
			<ul class="aicc-data-ack__list">
				<?php
				$aicc_facts = AICC_Consent::privacy_facts();
				foreach ( $aicc_facts['required']['items'] as $aicc_line ) {
					echo '<li>' . esc_html( $aicc_line ) . '</li>';
				}
				// the optional part in one line (the full list is in "Data & privacy"): off by default, two separate permissions
				echo '<li>' . esc_html( $aicc_facts['optional']['items'][0] ) . '</li>';
				?>
			</ul>
			<p class="aicc-data-ack__more"><a href="<?php echo esc_url( AICC_Consent::privacy_panel_url() ); ?>"><?php esc_html_e( 'Everything that is collected, sent, optional or kept local: Data & privacy', 'copilt-recommendations-for-woocommerce' ); ?></a></p>
			<p class="aicc-data-ack__links">
				<a href="<?php echo esc_url( $urls['terms'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms of Use', 'copilt-recommendations-for-woocommerce' ); ?></a>
				&middot;
				<a href="<?php echo esc_url( $urls['privacy'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy Policy', 'copilt-recommendations-for-woocommerce' ); ?></a>
			</p>
			<p class="aicc-data-ack__check">
				<label for="<?php echo esc_attr( $id ); ?>">
					<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $field_name ); ?>" value="1" class="aicc-data-ack__box" />
					<?php esc_html_e( 'I have read this and I want to connect this store to Copilt.', 'copilt-recommendations-for-woocommerce' ); ?>
				</label>
			</p>
		</div>
		<?php
	}

	/**
	 * For an install that already holds a connection (upgraded over a private or earlier build) and has not acknowledged yet: local features keep
	 * working, outbound sync waits, and this panel on the plugin's own page is where the merchant ticks the box. The confirmation itself lives on the plugin page; a single functional notice (render_ack_pause_notice) points to it from the Plugins and WooCommerce screens.
	 */
	/** Directory profile, administrators only: the acknowledgement can be withdrawn at any time (sending pauses at once; nothing is deleted at the service). */
	private function render_withdraw_control() {
		if ( ! self::connect_acknowledgement_required() || ! current_user_can( 'manage_options' ) || '' === self::data_ack_at() ) {
			return;
		}
		$post_url = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		?>
		<section class="aicc-settings-card aicc-data-ack-withdraw" aria-labelledby="aicc-data-ack-withdraw-title">
			<h2 id="aicc-data-ack-withdraw-title" class="aicc-settings-title"><?php esc_html_e( 'Confirmation of what Copilt receives', 'copilt-recommendations-for-woocommerce' ); ?></h2>
			<p class="aicc-settings-subtitle"><?php esc_html_e( 'Sending to Copilt is allowed because you confirmed what it receives. You can withdraw that confirmation at any time: sending pauses at once, nothing is deleted at the service, and you confirm again to resume.', 'copilt-recommendations-for-woocommerce' ); ?></p>
			<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<input type="hidden" name="aicc_action" value="<?php echo esc_attr( self::WITHDRAW_ACK_ACTION ); ?>" />
				<?php wp_nonce_field( self::WITHDRAW_ACK_NONCE_ACTION, 'aicc_nonce' ); ?>
				<p><button type="submit" class="button"><?php esc_html_e( 'Withdraw confirmation (pauses sending)', 'copilt-recommendations-for-woocommerce' ); ?></button></p>
			</form>
		</section>
		<?php
	}

	private function render_data_ack_panel() {
		if ( self::data_acknowledged() ) {
			$this->render_withdraw_control();
			return;
		}
		$post_url = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		?>
		<section class="aicc-settings-card aicc-data-ack-panel" aria-labelledby="aicc-data-ack-panel-title">
			<h2 id="aicc-data-ack-panel-title" class="aicc-settings-title"><?php esc_html_e( 'Confirm before Copilt syncs this store', 'copilt-recommendations-for-woocommerce' ); ?></h2>
			<p class="aicc-settings-subtitle"><?php esc_html_e( 'Syncing with the Copilt service is paused until you confirm what it receives. The recommendations on your storefront are off until you confirm (your shop shows its own related products meanwhile), and the Copilt pages that need the service stay empty. Everything else on this page keeps working.', 'copilt-recommendations-for-woocommerce' ); ?></p>
			<?php $aicc_cause = self::ack_pause_cause(); ?>
			<?php if ( 'withdrawn' === $aicc_cause ) : ?>
				<p class="aicc-settings-subtitle"><?php esc_html_e( 'You withdrew the confirmation. Shopper statistics were switched off with it: turn them on again in Settings below if you want them. The "Powered by" credit choice is kept.', 'copilt-recommendations-for-woocommerce' ); ?></p>
			<?php elseif ( 'version' === $aicc_cause ) : ?>
				<p class="aicc-settings-subtitle"><?php esc_html_e( 'The list of what Copilt receives has changed since you confirmed. Read it below and confirm again to continue.', 'copilt-recommendations-for-woocommerce' ); ?></p>
			<?php else : ?>
				<p class="aicc-settings-subtitle"><?php esc_html_e( 'The "Powered by" credit and shopper statistics from an earlier build were reset to off: turn them on in Settings below if you want them.', 'copilt-recommendations-for-woocommerce' ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<input type="hidden" name="aicc_action" value="<?php echo esc_attr( self::DATA_ACK_ACTION ); ?>" />
				<?php wp_nonce_field( self::DATA_ACK_NONCE_ACTION, 'aicc_nonce' ); ?>
				<?php self::render_data_ack_fields( 'panel' ); ?>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Confirm and continue', 'copilt-recommendations-for-woocommerce' ); ?></button></p>
			</form>
		</section>
		<?php
	}

}
