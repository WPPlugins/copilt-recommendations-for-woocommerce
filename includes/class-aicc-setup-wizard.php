<?php
/**
 * Setup wizard: the admin page, the one-time post-activation redirect, the AJAX actions and the glue that
 * collects verified facts for AICC_Setup_Wizard_State.
 *
 * Seven steps (Download, Install / activate, Connect, Sync the catalog, Optional order import, Widget
 * configuration, Confirm recommendations are live). A step's status is recomputed from facts on every load
 * (see AICC_Setup_Wizard_State); no button here marks a step complete, and the stored step cursor only
 * decides which step is opened first.
 *
 * Switch (P41): the wizard is ON by default, so a customer who installs the official ZIP gets the guided install. The constant
 * AICC_SETUP_WIZARD = false (or the `aicc_setup_wizard_enabled` filter returning false) switches it off for a site; the constant wins.
 * When it is OFF none of this registers a hook, a menu entry, an asset or an AJAX action, so every existing flow behaves exactly as before.
 *
 * Existing stores (P41): a store that is already registered AND has synced its catalogue when this version first runs, and that never
 * used the guide, is "established": it gets no menu entry, no dashboard pointer and no first-run redirect. The page still answers at its
 * address for anyone who opens it. The first time the guide is opened on a store that is NOT established it records that it was started
 * (one option), and from then on it stays in the menu while onboarding goes on.
 *
 * Fail soft: everything here runs in wp-admin only. The class hooks nothing on the storefront, the cart or the
 * checkout, and each entry point is wrapped so that an exception shows the merchant a degraded page instead of
 * a fatal. Backend reads go through the same Commercial Gate as every other Backend request: a store that is
 * not commercially connected asks the Backend nothing and the page says so.
 *
 */

defined( 'ABSPATH' ) || exit;

class AICC_Setup_Wizard {

	const PAGE_SLUG          = 'aicc-setup-wizard';
	const REDIRECT_TRANSIENT = 'aicc_wizard_redirect';
	const CURSOR_META        = 'aicc_wizard_cursor';
	const NONCE_ACTION       = 'aicc_wizard';
	const SAVE_ACTION        = 'aicc_wizard_save_widget';
	const REST_PROBE_OPTION  = 'aicc_wizard_rest_probe';
	const BACKEND_CACHE_KEY  = 'aicc_wizard_onboarding';
	const BACKEND_CACHE_OK   = 15;   // seconds: a polling page must not hammer the Backend
	const BACKEND_CACHE_FAIL = 10;
	const BACKEND_TIMEOUT    = 4;
	const STARTED_OPTION     = 'aicc_wizard_started_at';          // set once, when the guide is first opened on a store that is not established
	const REST_TRIED_OPTION  = 'aicc_wizard_rest_probe_tried_at'; // the last attempt of the REST check, whatever its answer (keeps the automatic check from repeating at once)
	const AUTO_RETRY_AFTER   = 600;                              // seconds before an automatic check that found nothing conclusive is tried again

	const WIDGET_LAYOUTS   = array( 'vertical', 'horizontal' );
	const WIDGET_LANGUAGES = array( 'en', 'he', 'es', 'ru', 'fr', 'ar', 'de' );
	const WIDGET_DISPLAYS  = array( 'ai_only', 'both' );

	// -------------------------------------------------------------------------
	// Switch and registration
	// -------------------------------------------------------------------------

	/** The switch. Default ON (P41); the constant wins over the filter. */
	public static function enabled() {
		if ( defined( 'AICC_SETUP_WIZARD' ) ) {
			return (bool) AICC_SETUP_WIZARD;
		}
		return (bool) apply_filters( 'aicc_setup_wizard_enabled', true );
	}

	/** The guide was opened on a store that was still being set up. */
	public static function started() {
		return (int) get_option( self::STARTED_OPTION, 0 ) > 0;
	}

	/**
	 * A store that was already set up before the guide existed on it: registered with AICC, a store id, and a synced catalogue. Read from the plugin's own
	 * records only (no request, no write).
	 */
	public static function established() {
		// Plain option reads: this is also asked during a plugin activation request, when only the guide's own files are loaded and the plugin core is not.
		// (The names are the constants of AICC_API_Client and AICC_Onboarding; tests/run_setup_wizard_p41_tests.php pins them to the same strings.)
		$store_id = (string) get_option( 'aicc_store_id', '' );
		return '' !== $store_id
			&& 'registered' === (string) get_option( 'aicc_registration_status', '' )
			&& (int) get_option( 'aicc_catalog_synced_count_' . $store_id, 0 ) > 0;
	}

	/** Whether the guide announces itself (menu entry, dashboard pointer, first-run redirect): on, and not an established store that never used it. */
	public static function surfaced() {
		return self::enabled() && ( self::started() || ! self::established() );
	}

	/** Runs a callback so that no exception can leave it (AICC_Fail_Soft when the plugin core is loaded). */
	private static function guard( $context, callable $cb, $fallback = null ) {
		if ( class_exists( 'AICC_Fail_Soft' ) ) {
			return AICC_Fail_Soft::attempt_or( $context, $cb, $fallback );
		}
		try {
			return $cb();
		} catch ( \Throwable $e ) {
			return $fallback;
		}
	}

	private static function capability() {
		return class_exists( 'WooCommerce' ) ? 'manage_woocommerce' : 'manage_options';
	}

	/** WooCommerce is active: the full plugin is loaded. */
	public static function init() {
		if ( ! self::enabled() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 20 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_redirect' ), 5 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( __CLASS__, 'handle_save_widget' ) );
		add_action( 'admin_post_' . AICC_Diagnostics_Export::ACTION, array( __CLASS__, 'handle_diagnostics' ) );
		add_action( 'wp_ajax_aicc_wizard_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_aicc_wizard_site_check', array( __CLASS__, 'ajax_site_check' ) );
		add_action( 'wp_ajax_aicc_wizard_verify_widget', array( __CLASS__, 'ajax_verify_widget' ) );
		add_action( 'wp_ajax_aicc_wizard_render_check', array( __CLASS__, 'ajax_render_check' ) );
		add_action( 'wp_ajax_aicc_wizard_retry_plan', array( __CLASS__, 'ajax_retry_plan' ) );
		add_action( 'wp_ajax_aicc_wizard_preview', array( __CLASS__, 'ajax_preview' ) );
		// The one hook the dashboard exposes for this: a pointer above the Getting Started checklist.
		add_action( 'aicc_dashboard_before_setup_checklist', array( __CLASS__, 'render_dashboard_pointer' ) );
	}

	/**
	 * WooCommerce is missing: only the pieces that explain how to fix that are registered (the rest of the plugin
	 * is not loaded, and its classes do not exist).
	 */
	public static function init_standalone() {
		if ( ! self::enabled() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ), 20 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_redirect' ), 5 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_standalone_notice' ) );
	}

	public static function register_menu() {
		$title = __( 'Setup guide', 'copilt-recommendations-for-woocommerce' );
		if ( class_exists( 'AICC_Settings' ) ) {
			// An established store that never used the guide gets no menu entry; the page itself still answers at its address (a hidden page, no parent).
			$surfaced = self::surfaced();
			$hook     = add_submenu_page( $surfaced ? AICC_Settings::MENU_SLUG : null, $title, $title, self::capability(), self::PAGE_SLUG, array( __CLASS__, 'render_page' ) );
			if ( ! $surfaced && is_string( $hook ) ) {
				// A page with no parent has no menu title for WordPress to look up (admin-header.php would pass null to strip_tags(), a PHP 8.1+ deprecation): give it one.
				add_action( 'load-' . $hook, array( __CLASS__, 'set_hidden_page_title' ) );
			}
		} else {
			add_submenu_page( 'plugins.php', __( 'Copilt Recommendations for WooCommerce setup guide', 'copilt-recommendations-for-woocommerce' ), $title, self::capability(), self::PAGE_SLUG, array( __CLASS__, 'render_page' ) );
		}
	}

	public static function set_hidden_page_title() {
		global $title;
		$title = __( 'Setup guide', 'copilt-recommendations-for-woocommerce' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the documented way to give a hidden admin page (no menu parent) its title.
	}

	public static function page_url( $step = '' ) {
		$args = array( 'page' => self::PAGE_SLUG );
		if ( '' !== $step && in_array( $step, AICC_Setup_Wizard_State::step_keys(), true ) ) {
			$args['step'] = $step;
		}
		return add_query_arg( $args, admin_url( class_exists( 'AICC_Settings' ) ? 'admin.php' : 'plugins.php' ) );
	}

	private static function on_wizard_page() {
		return isset( $_GET['page'] ) && self::PAGE_SLUG === sanitize_key( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	// -------------------------------------------------------------------------
	// One-time post-activation redirect
	// -------------------------------------------------------------------------

	/**
	 * Why the current request must neither arm nor perform the redirect, or ''. WP-CLI, AJAX, cron, REST and XML-RPC
	 * are never a merchant opening wp-admin. The CLI test is filterable so the rules can be exercised from a test that
	 * itself runs under WP-CLI.
	 */
	private static function context_blocker() {
		if ( wp_doing_ajax() ) {
			return 'ajax';
		}
		if ( wp_doing_cron() ) {
			return 'cron';
		}
		if ( apply_filters( 'aicc_setup_wizard_is_cli', defined( 'WP_CLI' ) && WP_CLI ) ) {
			return 'cli';
		}
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return 'rest';
		}
		return '';
	}

	/**
	 * Plugin activation hook. Arms the redirect for the user who activated, and only when it makes sense: never on a
	 * network or bulk activation, WP-CLI, AJAX or REST, and never for a store that already holds a connection.
	 *
	 * @param bool $network_wide
	 */
	public static function on_activation( $network_wide = false ) {
		if ( ! self::surfaced() || $network_wide || '' !== self::context_blocker() ) {
			return;
		}
		// Bulk activation from the Plugins screen: action=activate-selected, several plugins in the POST.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'activate-selected' === $action || ( isset( $_POST['checked'] ) && is_array( $_POST['checked'] ) && count( $_POST['checked'] ) > 1 ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		if ( self::already_connected() ) {
			return;
		}
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 ) {
			return;
		}
		set_transient( self::REDIRECT_TRANSIENT, $uid, 5 * MINUTE_IN_SECONDS );
	}

	/** A store that already holds a connection (or the memory of one) never gets the first-run redirect. */
	private static function already_connected() {
		if ( ! class_exists( 'AICC_License_Client' ) ) {
			return false; // the plugin core is not loaded (WooCommerce missing): nothing can be connected yet
		}
		// Commercial connection only: a technical registration (which the Settings page can create with no plan at all) is not a connection.
		return AICC_License_Client::has_active_binding() || 'license_required' !== AICC_License_Client::resolve_state();
	}

	/**
	 * The redirect decision, separated from the redirect itself so it can be tested.
	 *
	 * The armed transient is consumed (deleted) whenever the decision is "redirect" or "drop", BEFORE anything is sent,
	 * so a failure to reach the wizard can never turn into a loop. A request that must be left alone (AJAX, cron, REST,
	 * CLI, the network admin, a non-admin screen, another user) does not consume it: the next ordinary wp-admin load does.
	 *
	 * @return string 'redirect' | 'drop' | 'none'
	 */
	public static function redirect_decision() {
		if ( ! self::surfaced() ) {
			return 'none';
		}
		$armed = get_transient( self::REDIRECT_TRANSIENT );
		if ( false === $armed ) {
			return 'none';
		}
		if ( '' !== self::context_blocker() || is_network_admin() || ! apply_filters( 'aicc_setup_wizard_is_admin_request', is_admin() ) ) {
			return 'none';
		}
		// Bulk activation lands on plugins.php?activate-multi=true: drop the arm and stay.
		if ( isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			delete_transient( self::REDIRECT_TRANSIENT );
			return 'drop';
		}
		if ( (int) $armed !== (int) get_current_user_id() || ! current_user_can( self::capability() ) ) {
			return 'none';
		}
		delete_transient( self::REDIRECT_TRANSIENT ); // one time, whatever happens next
		if ( self::on_wizard_page() || self::already_connected() ) {
			return 'drop';
		}
		return 'redirect';
	}

	/** admin_init: perform the armed redirect, once. */
	public static function maybe_redirect() {
		if ( 'redirect' === self::redirect_decision() ) {
			wp_safe_redirect( self::page_url() );
			exit;
		}
	}

	// -------------------------------------------------------------------------
	// Facts
	// -------------------------------------------------------------------------

	/**
	 * Collects the verified facts the step model reads. Every source is read-only and wrapped: a source that fails
	 * contributes "not known", never a guess.
	 *
	 * @param bool $fetch_backend Ask the Backend's onboarding endpoint (cached for a few seconds).
	 * @return array
	 */
	public static function collect_facts( $fetch_backend = true ) {
		$facts = array(
			'plugin_version' => defined( 'AICC_VERSION' ) ? AICC_VERSION : '',
			'permalinks'     => '' === (string) get_option( 'permalink_structure', '' ) ? 'plain' : 'pretty',
		);

		// WooCommerce.
		if ( ! class_exists( 'WooCommerce' ) ) {
			$facts['wc_status'] = 'missing';
		} else {
			$facts['wc_version'] = defined( 'WC_VERSION' ) ? (string) WC_VERSION : '';
			$facts['wc_status']  = ( '' !== $facts['wc_version'] && version_compare( $facts['wc_version'], AICC_Setup_Wizard_State::WC_MIN, '<' ) ) ? 'old' : 'ok';
		}

		// REST site check: only a stored result of a real check (run automatically when the page loads, or by the button), never a guess.
		$probe = get_option( self::REST_PROBE_OPTION, null );
		if ( is_array( $probe ) && isset( $probe['result'], $probe['at'] ) && ( time() - (int) $probe['at'] ) < DAY_IN_SECONDS && in_array( $probe['result'], array( 'ok', 'blocked' ), true ) ) {
			$facts['rest_ok'] = 'ok' === $probe['result'];
		}
		$facts['other_copies']   = self::guard( 'wizard:other_copies', array( __CLASS__, 'count_other_copies' ), 0 );
		$facts['update_version'] = self::guard( 'wizard:update_version', array( __CLASS__, 'available_update_version' ), '' );

		if ( ! class_exists( 'AICC_License_Client' ) || ! class_exists( 'AICC_API_Client' ) ) {
			return $facts; // WooCommerce missing: the plugin core is not loaded.
		}

		$facts = array_merge( $facts, self::guard( 'wizard:facts_core', function () {
			$diag = AICC_API_Client::get_endpoint_diagnostics();
			$refusal = AICC_API_Client::get_store_refusal();
			return array(
				'endpoint_configured' => ! empty( $diag['configured'] ),
				'license_state'       => AICC_License_Client::resolve_state(),
				'has_binding'         => AICC_License_Client::has_active_binding(),
				'connect_pending'     => AICC_License_Client::has_active_purchase() ? 'payment' : ( '' !== AICC_License_Client::get_pending_connect_token() ? 'setup' : '' ),
				'connect_age'         => AICC_License_Client::pending_connect_age(),
				'plan_pending_age'    => AICC_License_Client::plan_pending_age(),
				'registration'        => (string) get_option( AICC_API_Client::REG_STATUS_OPTION, '' ),
				'has_store_id'        => '' !== AICC_API_Client::get_store_id(),
				'store_refusal'       => null === $refusal ? '' : $refusal['code'],
				// Asks the Control Plane (one cached call, admin side) only while the store is suspended: a suspended plan or a plan with fewer stores than connected.
				'suspension_cause'    => AICC_License_Client::suspension_cause(),
			);
		}, array() ) );

		$facts['sync'] = self::guard( 'wizard:facts_sync', function () {
			$state = AICC_Sync_State::get();
			return array(
				'local_synced'  => AICC_Onboarding::has_synced_catalog(),
				'local_count'   => AICC_Onboarding::get_catalog_synced_count(),
				'catalog_state' => AICC_Sync_State::catalog_state(),
				'last_error'    => (string) $state['last_error'],
				'recommendable' => AICC_Onboarding::recommendable_product_count(),
			);
		}, array() );

		$facts['backfill'] = self::guard( 'wizard:facts_backfill', function () {
			$pub = AICC_Historical_Backfill::get_public_state();
			return array(
				'choice'    => (string) AICC_Historical_Backfill::get_choice()['choice'],
				'status'    => (string) $pub['status'],
				'completed' => AICC_Historical_Backfill::has_completed_backfill(),
			);
		}, array() );

		$facts['widget'] = self::guard( 'wizard:facts_widget', function () {
			$saved = get_option( AICC_Settings::OPTION_NAME, null );
			return array_merge( array(
				'options_saved' => is_array( $saved ) && isset( $saved['widget_layout'], $saved['widget_language'], $saved['recommendation_display'] ),
				'verified'      => AICC_Onboarding::has_technical_verification(),
				'stuck'         => AICC_Onboarding::is_technical_verification_stuck(),
			), class_exists( 'AICC_Widget_Loopback' ) ? AICC_Widget_Loopback::model_fact() : array() );
		}, array() );

		$facts['live'] = array( 'shopper_seen_at' => (int) get_option( 'aicc_widget_last_verified_at', 0 ) );

		if ( $fetch_backend ) {
			$facts['backend'] = self::guard( 'wizard:backend', array( __CLASS__, 'fetch_backend_onboarding' ), AICC_Setup_Wizard_State::normalize_backend( 'error' ) );
		}
		return $facts;
	}

	/**
	 * GET /v1/stores/me/onboarding, normalised. Returns "not answered" with a reason for every case in which the
	 * answer is not usable, and the caller falls back to local facts and says so. Asked only when the store is
	 * registered and commercially connected (the Commercial Gate refuses Backend reads otherwise, and a store that
	 * is not entitled has nothing to report); cached for a few seconds.
	 *
	 * @param bool $force Bypass the short cache.
	 */
	public static function fetch_backend_onboarding( $force = false ) {
		if ( ! class_exists( 'AICC_Commercial_Gate' ) || ! AICC_Commercial_Gate::merchant_data_reads_allowed() ) {
			return AICC_Setup_Wizard_State::normalize_backend( 'skipped' );
		}
		$base = AICC_API_Client::get_base_url();
		if ( '' === $base ) {
			return AICC_Setup_Wizard_State::normalize_backend( 'not_configured' );
		}
		$key = self::BACKEND_CACHE_KEY . '_' . substr( md5( AICC_API_Client::get_store_id() ), 0, 12 );
		if ( ! $force ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) && isset( $cached['reason'] ) ) {
				return $cached;
			}
		}
		$response = wp_remote_get( untrailingslashit( $base ) . '/v1/stores/me/onboarding', array(
			'timeout' => self::BACKEND_TIMEOUT,
			'headers' => AICC_API_Client::get_auth_headers( array( 'Accept' => 'application/json' ) ),
		) );
		if ( is_wp_error( $response ) ) {
			$result = AICC_Setup_Wizard_State::normalize_backend( 'unreachable' );
			set_transient( $key, $result, self::BACKEND_CACHE_FAIL );
			return $result;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $code ) {
			$body   = json_decode( wp_remote_retrieve_body( $response ), true );
			$result = AICC_Setup_Wizard_State::normalize_backend( 'ok', $body );
		} elseif ( 404 === $code ) {
			$result = AICC_Setup_Wizard_State::normalize_backend( 'not_found' ); // an older Backend without the endpoint
		} elseif ( 402 === $code ) {
			$result = AICC_Setup_Wizard_State::normalize_backend( 'not_entitled' );
		} elseif ( 401 === $code || 403 === $code ) {
			$result = AICC_Setup_Wizard_State::normalize_backend( 'auth' );
		} else {
			$result = AICC_Setup_Wizard_State::normalize_backend( 'error' );
		}
		set_transient( $key, $result, $result['answered'] ? self::BACKEND_CACHE_OK : self::BACKEND_CACHE_FAIL );
		return $result;
	}

	/** Other installed copies of this plugin (another folder, another file, or the other edition: includes/aicc-identities.php), whether active or not. */
	public static function count_other_copies() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		require_once __DIR__ . '/class-aicc-identity.php';
		$mine = defined( 'AICC_PLUGIN_FILE' ) ? plugin_basename( AICC_PLUGIN_FILE ) : '';
		// the one shared decision (includes/aicc-other-copies.php): known editions by Name, and any listed folder that carries this product's files
		$folders = array();
		foreach ( array_keys( AICC_Identity::other_copies( get_plugins(), $mine, false ) ) as $file ) {
			$folders[ dirname( $file ) ] = true;
		}
		return count( $folders );
	}

	/** A newer version of this plugin that WordPress already knows about (from the update check it has already made; nothing is requested here), or ''. */
	public static function available_update_version() {
		$mine = defined( 'AICC_PLUGIN_FILE' ) ? plugin_basename( AICC_PLUGIN_FILE ) : '';
		$t    = get_site_transient( 'update_plugins' );
		if ( '' !== $mine && is_object( $t ) && isset( $t->response[ $mine ] ) && is_object( $t->response[ $mine ] ) && ! empty( $t->response[ $mine ]->new_version ) ) {
			return (string) $t->response[ $mine ]->new_version;
		}
		return '';
	}

	/** The derived model for the page and the AJAX status. */
	public static function model( $fetch_backend = true ) {
		$facts = self::collect_facts( $fetch_backend );
		$model = AICC_Setup_Wizard_State::derive( $facts );
		$model['facts'] = $facts;
		return $model;
	}

	/** A summary of the step statuses for the diagnostics bundle: codes and statuses only. */
	public static function diagnostics_summary() {
		$m   = self::guard( 'wizard:summary', function () {
			return self::model( false );
		}, null );
		if ( ! is_array( $m ) ) {
			return null;
		}
		$out = array( 'current' => $m['current'], 'complete' => $m['complete'], 'lifecycle' => $m['lifecycle'], 'backend_reason' => $m['backend']['reason'], 'store_refusal' => (string) ( isset( $m['facts']['store_refusal'] ) ? $m['facts']['store_refusal'] : '' ), 'steps' => array() );
		foreach ( $m['steps'] as $key => $s ) {
			$out['steps'][ $key ] = array( 'status' => $s['status'], 'code' => $s['code'], 'basis' => $s['basis'] );
		}
		return $out;
	}

	// -------------------------------------------------------------------------
	// Page
	// -------------------------------------------------------------------------

	public static function enqueue( $hook ) {
		if ( ! self::on_wizard_page() ) {
			return;
		}
		wp_enqueue_style( 'aicc-setup-wizard', AICC_PLUGIN_URL . 'assets/css/admin-setup-wizard.css', array(), AICC_VERSION );
		wp_enqueue_script( 'aicc-setup-wizard', AICC_PLUGIN_URL . 'assets/js/admin-setup-wizard.js', array(), AICC_VERSION, true );
		wp_localize_script( 'aicc-setup-wizard', 'aiccWizard', self::script_config() );
	}

	/** Strings and endpoints for the wizard script. No external URLs: every asset is local. */
	public static function script_config() {
		return array(
			'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
			'nonce'        => wp_create_nonce( self::NONCE_ACTION ),
			'adminNonce'   => wp_create_nonce( 'aicc_admin_nonce' ),
			'connectNonce' => class_exists( 'AICC_Connect_Ajax' ) ? wp_create_nonce( AICC_Connect_Ajax::NONCE_ACTION ) : '',
			'pageUrl'      => self::page_url(),
			'autoChecks'   => self::pending_auto_checks(),
			'strings'      => array(
				'working'          => __( 'Working...', 'copilt-recommendations-for-woocommerce' ),
				'requestFailed'    => __( 'The request failed. Check your connection and try again.', 'copilt-recommendations-for-woocommerce' ),
				'ackRequired'      => __( 'Please tick the box to confirm what Copilt receives, then try again.', 'copilt-recommendations-for-woocommerce' ),
				'sessionExpired'   => __( 'Your session has expired. Reload this page and try again.', 'copilt-recommendations-for-woocommerce' ),
				'connectStarted'   => __( 'Copilt opened in a new tab. Finish there and this page updates by itself.', 'copilt-recommendations-for-woocommerce' ),
				'connectOpenLink'  => __( 'Open Copilt to continue', 'copilt-recommendations-for-woocommerce' ),
				'connectWaiting'   => __( 'Waiting for approval...', 'copilt-recommendations-for-woocommerce' ),
				'connectPayment'   => __( 'A purchase is waiting for payment confirmation. This store connects automatically once it clears.', 'copilt-recommendations-for-woocommerce' ),
				'connectExpired'   => __( 'This connection attempt expired. You can start again.', 'copilt-recommendations-for-woocommerce' ),
				'connected'        => __( 'Connected.', 'copilt-recommendations-for-woocommerce' ),
				'syncRunning'      => __( 'Syncing your products...', 'copilt-recommendations-for-woocommerce' ),
				'syncProgress'     => /* translators: 1: products synced so far, 2: total products */ __( 'Synced %1$s of %2$s products.', 'copilt-recommendations-for-woocommerce' ),
				'syncDone'         => __( 'Products synced.', 'copilt-recommendations-for-woocommerce' ),
				'syncEmpty'        => __( 'No published products yet. Add one and syncing starts by itself.', 'copilt-recommendations-for-woocommerce' ),
				'syncBusy'         => __( 'A sync is already running for this store. This page updates when it finishes.', 'copilt-recommendations-for-woocommerce' ),
				'syncFailed'       => __( 'The sync did not finish. Press Retry sync.', 'copilt-recommendations-for-woocommerce' ),
				'importStarted'    => __( 'The import started. It runs in the background.', 'copilt-recommendations-for-woocommerce' ),
				'importSkipped'    => __( 'Skipped. You can import order history later from Store Operations.', 'copilt-recommendations-for-woocommerce' ),
				'siteCheckOk'      => __( 'Your site answered the REST API check.', 'copilt-recommendations-for-woocommerce' ),
				'siteCheckBlocked' => __( 'Your site did not allow the REST API request.', 'copilt-recommendations-for-woocommerce' ),
				'siteCheckUnknown' => __( 'This server could not test the REST API from the inside. That does not prove a problem.', 'copilt-recommendations-for-woocommerce' ),
				'autoChecking'     => __( 'Checking your site...', 'copilt-recommendations-for-woocommerce' ),
				'renderRendered'   => __( 'The widget was found on a product page of your store.', 'copilt-recommendations-for-woocommerce' ),
				'renderYes'        => /* translators: %s: when the check ran */ __( 'Yes. The widget was found on a product page of your store (checked %s).', 'copilt-recommendations-for-woocommerce' ),
				'renderNotFound'   => __( 'A product page of your store was opened and the widget was not found in it.', 'copilt-recommendations-for-woocommerce' ),
				'renderCouldNot'   => __( 'Could not check your product page from this server. That is not a pass.', 'copilt-recommendations-for-woocommerce' ),
				'planStillUnconfirmed' => __( 'Copilt has not confirmed your plan yet.', 'copilt-recommendations-for-woocommerce' ),
				'planConfirmed'    => __( 'Copilt confirmed your plan.', 'copilt-recommendations-for-woocommerce' ),
				'connectStale'     => __( 'This connection attempt is more than 5 minutes old. If you approved it in the Copilt tab, the approval may have expired. Press Start connect again.', 'copilt-recommendations-for-woocommerce' ),
				'verifyOk'         => __( 'The recommendation widget check passed.', 'copilt-recommendations-for-woocommerce' ),
				'verifyNotYet'     => __( 'The widget check did not complete yet. Try again in a minute.', 'copilt-recommendations-for-woocommerce' ),
				'previewNone'      => __( 'No recommendations came back for this product yet.', 'copilt-recommendations-for-woocommerce' ),
				'previewCoPurchase' => __( 'Based on products customers bought together in your orders.', 'copilt-recommendations-for-woocommerce' ),
				'previewRelated'   => __( 'Based on your catalog (category and fallback matches), not on purchases made together.', 'copilt-recommendations-for-woocommerce' ),
				'statusChanged'    => __( 'A step changed.', 'copilt-recommendations-for-woocommerce' ),
				'importDone'       => __( 'The order history import finished.', 'copilt-recommendations-for-woocommerce' ),
				'importStopped'    => __( 'The order history import stopped. See the step for details.', 'copilt-recommendations-for-woocommerce' ),
			),
		);
	}

	/**
	 * "Check again" after the Backend refused this store (store limit used up, address bound elsewhere): the merchant
	 * fixes that on the account site, so re-reading this page must try the connection again. Finishes the approved
	 * attempt the way the Settings lifecycle page does (throttled to one real attempt per 20 s, only while the plan
	 * is unconfirmed and an attempt's token is held); a still-refused answer is recorded again and the same code shows.
	 */
	public static function retry_refused_connection() {
		self::guard( 'wizard:retry_refused', function () {
			if ( null !== AICC_API_Client::get_store_refusal() ) {
				AICC_License_Client::resume_pending_completion();
			}
		} );
	}

	/**
	 * P41 E2E F2: a store that is registered but whose plan was never confirmed (a Backend outage while connecting) used to sit on "Waiting" until the scheduled
	 * refresh. Opening the page (and each status poll) now asks the Backend again, at most once every 30 seconds, and records when the wait began.
	 */
	public static function retry_unconfirmed_plan() {
		self::guard( 'wizard:retry_plan', function () {
			// A recorded definitive refusal (store limit, address in use) is the truth and is not hammered: it has its own Check again.
			if ( AICC_License_Client::STATE_BACKEND_PENDING === AICC_License_Client::resolve_state() && null === AICC_API_Client::get_store_refusal() ) {
				AICC_License_Client::ensure_pending_since();
				AICC_License_Client::refresh_entitlement_now( false );
			}
		} );
	}

	/** The Check again button of the connection steps: a real retry now (no throttle), then the page is re-read. Never starts a new connection. */
	public static function ajax_retry_plan() {
		self::ajax_guard();
		$active = (bool) self::guard( 'wizard:retry_plan_now', function () {
			AICC_License_Client::ensure_pending_since();
			return AICC_License_Client::refresh_entitlement_now( true );
		}, false );
		wp_send_json_success( array( 'active' => $active ) );
	}

	public static function render_page() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to open the setup guide.', 'copilt-recommendations-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		self::retry_refused_connection();
		self::retry_unconfirmed_plan();
		// The first time the guide is opened while the store is still being set up, remember it: from then on it stays in the menu until onboarding is done.
		if ( ! self::started() && ! self::established() ) {
			update_option( self::STARTED_OPTION, time(), false );
		}
		$model = self::guard( 'wizard:render_model', function () {
			return self::model( true );
		}, null );

		$requested = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( null === $model ) {
			AICC_Setup_Wizard_View::render_degraded();
			return;
		}
		// The cursor is a hint only: store what the merchant looked at; derive() never reads it.
		if ( '' !== $requested && in_array( $requested, AICC_Setup_Wizard_State::step_keys(), true ) ) {
			update_user_meta( get_current_user_id(), self::CURSOR_META, $requested );
			$cursor = $requested;
		} else {
			$cursor = (string) get_user_meta( get_current_user_id(), self::CURSOR_META, true );
		}
		$model['focus'] = AICC_Setup_Wizard_State::focus_step( $model, $cursor );
		// Rendered into a buffer: a failure half way shows the degraded notice instead of half a page.
		ob_start();
		try {
			AICC_Setup_Wizard_View::render( $model, self::view_context() );
			echo ob_get_clean(); // phpcs:ignore WordPress.Security.EscapeOutput -- markup escaped inside the view
		} catch ( \Throwable $e ) {
			ob_end_clean();
			if ( class_exists( 'AICC_Fail_Soft' ) ) {
				AICC_Fail_Soft::log( 'wizard:render', $e );
			}
			AICC_Setup_Wizard_View::render_degraded();
		}
	}

	/** URLs and flags the view needs (kept out of the pure view of the model). */
	public static function view_context() {
		$account = '';
		if ( class_exists( 'AICC_License_Client' ) ) {
			$account = (string) AICC_License_Client::plans_and_stores_url();
			if ( '' === $account ) {
				$account = (string) AICC_License_Client::get_my_account_url();
			}
		}
		return array(
			'account_url'     => $account,
			'permalinks_url'  => admin_url( 'options-permalink.php' ),
			'install_wc_url'  => admin_url( 'plugin-install.php?s=woocommerce&tab=search&type=term' ),
			'update_core_url' => admin_url( 'update-core.php' ),
			'plugins_url'     => admin_url( 'plugins.php' ),
			'add_product_url' => admin_url( 'post-new.php?post_type=product' ),
			'settings_url'    => class_exists( 'AICC_Settings' ) ? admin_url( 'admin.php?page=' . AICC_Settings::MENU_SLUG ) : '',
			'diagnostics_url' => class_exists( 'AICC_Settings' ) ? AICC_Diagnostics_Export::download_url() : '',
			'product_url'     => class_exists( 'AICC_Onboarding' ) ? AICC_Onboarding::representative_product_url() : '',
			'save_url'        => admin_url( 'admin-post.php' ),
			'saved'           => isset( $_GET['aicc_saved'] ) && '1' === $_GET['aicc_saved'], // phpcs:ignore WordPress.Security.NonceVerification
			'widget'          => self::current_widget_settings(),
			'docs'            => AICC_Setup_Wizard_Guidance::docs_links(),
			'pending_connect_url' => class_exists( 'AICC_License_Client' ) ? (string) AICC_License_Client::get_pending_connect_url() : '',
			'plan'            => class_exists( 'AICC_License_Client' ) ? (string) AICC_License_Client::get_plan() : '',
			'expires_at'      => class_exists( 'AICC_License_Client' ) ? (string) AICC_License_Client::get_expires_at() : '',
		);
	}

	/** The widget settings as stored (read directly, merged with the Settings page's defaults). */
	public static function current_widget_settings() {
		if ( ! class_exists( 'AICC_Settings' ) ) {
			return array( 'layout' => 'horizontal', 'language' => 'en', 'display' => 'ai_only' );
		}
		return self::guard( 'wizard:widget_settings', function () {
			$cur = array_merge( AICC_Settings::effective_defaults(), (array) get_option( AICC_Settings::OPTION_NAME, array() ) );
			return array( 'layout' => (string) $cur['widget_layout'], 'language' => (string) $cur['widget_language'], 'display' => (string) $cur['recommendation_display'] );
		}, array( 'layout' => 'horizontal', 'language' => 'en', 'display' => 'ai_only' ) );
	}

	/** A pointer on the main dashboard (above the Getting Started checklist). */
	public static function render_dashboard_pointer() {
		if ( ! self::surfaced() || ! current_user_can( self::capability() ) ) {
			return;
		}
		self::guard( 'wizard:pointer', function () {
			$m = self::model( false );
			if ( $m['complete'] ) {
				return;
			}
			echo '<p class="aicc-wizard-pointer"><a class="button button-secondary" href="' . esc_url( self::page_url() ) . '">'
				. esc_html__( 'Open the setup guide', 'copilt-recommendations-for-woocommerce' ) . '</a> '
				. '<span class="description">' . esc_html__( 'It shows what is done, what is verified and what to do next.', 'copilt-recommendations-for-woocommerce' ) . '</span></p>';
		} );
	}

	/** WooCommerce missing: point at the guide from the existing notice. */
	public static function render_standalone_notice() {
		if ( ! current_user_can( self::capability() ) || self::on_wizard_page() ) {
			return;
		}
		// Guideline 11: not on every admin screen. Only where the plugin itself is (the Plugins screen), and the merchant can dismiss it.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id ) {
			return;
		}
		echo '<div class="notice notice-info is-dismissible"><p><a href="' . esc_url( self::page_url() ) . '">'
			. esc_html__( 'Open the Copilt Recommendations for WooCommerce setup guide', 'copilt-recommendations-for-woocommerce' ) . '</a></p></div>';
	}

	// -------------------------------------------------------------------------
	// Widget configuration (the existing settings option, the existing sanitiser)
	// -------------------------------------------------------------------------

	/**
	 * Saves the three widget settings into the SAME option the Settings page uses and returns what was stored. Every
	 * other stored setting is carried over unchanged (the settings sanitiser rebuilds the whole option from its input),
	 * the three values are validated against the same lists (a value outside them leaves the stored one in place), and
	 * the change goes through update_option() so the registered sanitise callback applies as well. No second copy of
	 * these settings exists anywhere.
	 *
	 * @return array The option as stored.
	 */
	public static function save_widget_settings( $layout, $language, $display ) {
		// Read the stored option directly (AICC_Settings::get() caches it for the rest of the request) and fill what was never saved from the Settings page's own defaults (including the profile default of the storefront credit, which is OFF in the WordPress.org build).
		$current = array_merge( AICC_Settings::effective_defaults(), (array) get_option( AICC_Settings::OPTION_NAME, array() ) );
		// The complete option exactly as the Settings page's sanitiser would produce it (so it does not matter whether that
		// sanitiser is registered in this request: running it again on this array changes nothing).
		$input = array();
		foreach ( array( 'tracking_enabled', 'debug_mode', 'operational_logging_enabled' ) as $key ) {
			$input[ $key ] = ( isset( $current[ $key ] ) && '1' === (string) $current[ $key ] ) ? '1' : '0';
		}
		$input['widget_layout']            = in_array( $layout, self::WIDGET_LAYOUTS, true ) ? $layout : (string) $current['widget_layout'];
		$input['widget_language']          = in_array( $language, self::WIDGET_LANGUAGES, true ) ? $language : (string) $current['widget_language'];
		$input['recommendation_display']   = in_array( $display, self::WIDGET_DISPLAYS, true ) ? $display : (string) $current['recommendation_display'];
		$input['widget_branding_enabled']  = ( isset( $current['widget_branding_enabled'] ) && '1' === (string) $current['widget_branding_enabled'] ) ? '1' : '0';
		// WordPress.org profile: this save is not a choice about the credit or about shopper tracking. The legacy keys are written as 0 (they carry no consent there) and the
		// separate opt-in options are never touched by the guide, whatever the stored legacy values were (a private build may have saved 1).
		if ( AICC_Settings::explicit_credit_optin_required() ) {
			$input['widget_branding_enabled'] = '0';
		}
		if ( AICC_Settings::explicit_shopper_optin_required() ) {
			$input['tracking_enabled'] = '0';
		}
		update_option( AICC_Settings::OPTION_NAME, $input );
		return (array) get_option( AICC_Settings::OPTION_NAME, array() );
	}

	/** admin-post handler for the widget form: capability, nonce, save, verify (throttled), back to the step. */
	public static function handle_save_widget() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'copilt-recommendations-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::SAVE_ACTION );
		if ( ! class_exists( 'AICC_Settings' ) ) {
			wp_die( esc_html__( 'The plugin is not fully loaded.', 'copilt-recommendations-for-woocommerce' ), '', array( 'response' => 500 ) );
		}
		self::save_widget_settings(
			isset( $_POST['widget_layout'] ) ? sanitize_key( wp_unslash( $_POST['widget_layout'] ) ) : '',
			isset( $_POST['widget_language'] ) ? sanitize_key( wp_unslash( $_POST['widget_language'] ) ) : '',
			isset( $_POST['recommendation_display'] ) ? sanitize_key( wp_unslash( $_POST['recommendation_display'] ) ) : ''
		);

		// The plugin verifies the widget by itself after a sync; saving is a natural moment to try again (throttled, fail soft).
		self::guard( 'wizard:verify_after_save', function () {
			AICC_Onboarding::maybe_run_technical_verification();
		} );

		// Not the key `saved`: WordPress strips that one from the address bar before the page's own script can read it.
		wp_safe_redirect( add_query_arg( array( 'aicc_saved' => '1', 'aiccwiz' => '1', 'step' => 'widget' ), self::page_url() ) );
		exit;
	}

	// -------------------------------------------------------------------------
	// Diagnostics download
	// -------------------------------------------------------------------------

	public static function handle_diagnostics() {
		AICC_Diagnostics_Export::serve( self::diagnostics_summary() );
	}

	// -------------------------------------------------------------------------
	// AJAX
	// -------------------------------------------------------------------------

	private static function ajax_guard() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		if ( ! current_user_can( self::capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'copilt-recommendations-for-woocommerce' ) ), 403 );
		}
	}

	/** The current statuses, so the page can notice a change (a connect that finished in another tab, a sync that ended). */
	public static function ajax_status() {
		self::ajax_guard();
		self::retry_unconfirmed_plan();
		$m = self::guard( 'wizard:ajax_status', function () {
			return self::model( true );
		}, null );
		if ( null === $m ) {
			wp_send_json_error( array( 'message' => __( 'The status could not be read.', 'copilt-recommendations-for-woocommerce' ) ) );
		}
		$out = array( 'current' => $m['current'], 'complete' => $m['complete'], 'steps' => array() );
		foreach ( $m['steps'] as $key => $s ) {
			$out['steps'][ $key ] = $s['status'] . ':' . $s['code'];
		}
		wp_send_json_success( $out );
	}

	/**
	 * The REST API site check: ask this site's own REST index. A 2xx JSON answer is "ok"; 401, 403, 404 or a
	 * non-JSON body is "blocked"; a transport error (some hosts cannot call themselves) is "unknown" and changes
	 * nothing, because that does not prove the REST API is blocked for visitors.
	 */
	public static function ajax_site_check() {
		self::ajax_guard();
		wp_send_json_success( array( 'result' => self::run_site_check() ) );
	}

	/** Runs the REST check and stores a conclusive answer (ok | blocked); an inconclusive one (unknown) only records that it was tried. */
	public static function run_site_check() {
		$result = self::guard( 'wizard:site_check', function () {
			$res = wp_remote_get( rest_url(), array( 'timeout' => 6, 'redirection' => 2, 'headers' => array( 'Accept' => 'application/json' ) ) );
			if ( is_wp_error( $res ) ) {
				return 'unknown';
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$body = json_decode( wp_remote_retrieve_body( $res ), true );
			return ( $code >= 200 && $code < 300 && is_array( $body ) && isset( $body['namespaces'] ) ) ? 'ok' : 'blocked';
		}, 'unknown' );
		update_option( self::REST_TRIED_OPTION, time(), false );
		if ( 'ok' === $result || 'blocked' === $result ) {
			update_option( self::REST_PROBE_OPTION, array( 'result' => $result, 'at' => time() ), false );
		}
		return $result;
	}

	/**
	 * The loopback product-page check: fetch a published product page of this store and look for the widget (AICC_Widget_Loopback). The verdict is
	 * stored; the answer is the verdict, its reason code and the time.
	 */
	public static function ajax_render_check() {
		self::ajax_guard();
		$v = self::guard( 'wizard:render_check', array( 'AICC_Widget_Loopback', 'check' ), null );
		if ( ! is_array( $v ) ) {
			wp_send_json_success( array( 'result' => AICC_Widget_Loopback::COULD_NOT_CHECK, 'reason' => 'loopback_failed', 'at' => time() ) );
		}
		wp_send_json_success( array( 'result' => $v['result'], 'reason' => $v['reason'], 'at' => $v['at'] ) );
	}

	/**
	 * Which checks the page should run by itself when it loads (no button press): the REST reachability check while it has no recent conclusive
	 * answer, and the product-page check once the catalogue is synced and the plugin's own widget check has passed. An inconclusive attempt is
	 * not repeated for ten minutes.
	 *
	 * @return string[] 'site_check' and / or 'render_check'
	 */
	public static function pending_auto_checks() {
		$due = array();
		if ( ! self::enabled() ) {
			return $due;
		}
		$probe = get_option( self::REST_PROBE_OPTION, null );
		$conclusive = is_array( $probe ) && isset( $probe['result'], $probe['at'] ) && in_array( $probe['result'], array( 'ok', 'blocked' ), true ) && ( time() - (int) $probe['at'] ) < DAY_IN_SECONDS;
		$tried      = (int) get_option( self::REST_TRIED_OPTION, 0 );
		if ( ! $conclusive && ( time() - $tried ) > self::AUTO_RETRY_AFTER ) {
			$due[] = 'site_check';
		}
		if ( class_exists( 'AICC_Onboarding' ) && class_exists( 'AICC_Widget_Loopback' ) && AICC_Onboarding::has_synced_catalog() && AICC_Onboarding::has_technical_verification() && (int) get_option( 'aicc_widget_last_verified_at', 0 ) <= 0 ) {
			$v = AICC_Widget_Loopback::stored();
			$recent = null !== $v && ( time() - $v['at'] ) < ( AICC_Widget_Loopback::RENDERED === $v['result'] ? AICC_Widget_Loopback::FRESH_FOR : self::AUTO_RETRY_AFTER );
			if ( ! $recent ) {
				$due[] = 'render_check';
			}
		}
		return $due;
	}

	/** Run the plugin's own widget verification now (it is throttled to once a minute and fails soft). */
	public static function ajax_verify_widget() {
		self::ajax_guard();
		$verified = (bool) self::guard( 'wizard:verify_widget', function () {
			return AICC_Onboarding::maybe_run_technical_verification();
		}, false );
		wp_send_json_success( array( 'verified' => $verified ) );
	}

	/**
	 * A preview of what the widget would recommend for the newest product, labelled by its REAL evidence: the
	 * "bought together" label only when every product is backed by co-purchases (AICC_Setup_Wizard_State::
	 * co_purchase_backed(), the counterpart of the storefront widget's own rule); otherwise the neutral label.
	 * Nothing here is a claim about what has happened in the store.
	 */
	public static function ajax_preview() {
		self::ajax_guard();
		if ( ! class_exists( 'AICC_Commercial_Gate' ) || ! AICC_Commercial_Gate::merchant_data_reads_allowed() ) {
			wp_send_json_error( array( 'message' => __( 'Connect your Copilt account first. Nothing is sent to Copilt until your plan is active.', 'copilt-recommendations-for-woocommerce' ) ) );
		}
		$ids = function_exists( 'wc_get_products' ) ? wc_get_products( array( 'status' => 'publish', 'limit' => 1, 'orderby' => 'date', 'order' => 'DESC', 'return' => 'ids' ) ) : array();
		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => __( 'Add and publish a product first.', 'copilt-recommendations-for-woocommerce' ) ) );
		}
		$product_id = (int) $ids[0];
		$products   = self::guard( 'wizard:preview', function () use ( $product_id ) {
			$override = apply_filters( 'aicc_wizard_preview_result', null, $product_id );
			if ( null !== $override ) {
				return $override;
			}
			$widget = new AICC_Widget();
			$result = $widget->resolve_recommendations_response( $product_id, 4, 'product_page', array() );
			return isset( $result['engine'] ) ? ( isset( $result['products'] ) ? $result['products'] : array() ) : $result;
		}, null );
		if ( ! is_array( $products ) ) {
			wp_send_json_error( array( 'message' => __( 'The preview could not be loaded right now.', 'copilt-recommendations-for-woocommerce' ) ) );
		}
		$items = array();
		foreach ( array_slice( array_values( $products ), 0, 4 ) as $p ) {
			$pid     = is_array( $p ) && isset( $p['external_product_id'] ) ? (int) $p['external_product_id'] : 0;
			$items[] = array( 'name' => $pid > 0 ? wp_strip_all_tags( get_the_title( $pid ) ) : '', 'source' => is_array( $p ) && isset( $p['recommendation_source'] ) ? (string) $p['recommendation_source'] : '' );
		}
		wp_send_json_success( array(
			'count'       => count( $items ),
			'items'       => $items,
			'co_purchase' => AICC_Setup_Wizard_State::co_purchase_backed( $products ),
		) );
	}
}
