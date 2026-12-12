<?php
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'AICC_Minimiser', false ) ) {
	require_once __DIR__ . '/class-aicc-minimiser.php';
}

/**
 * Storefront Frequently Bought Together widget.
 *
 * Responsibilities:
 *   - Register WP REST relay endpoints (recommendations GET, impression POST, click POST).
 *   - Enqueue widget CSS/JS on single product pages only.
 *   - Render the widget placeholder on single product pages.
 *
 * API key is never exposed to the browser — all backend calls are made server-side.
 */
class AICC_Widget {
	private $product_widget_rendered = false;
	private $cart_widget_rendered    = false;
	// Only one widget renders per page today (product XOR cart, each its
	// own render-guard above) — but element ids must be unique HTML, and
	// the roadmap includes additional widget locations/shortcodes where a
	// future page could legitimately contain more than one instance. A
	// per-instance suffix keeps the markup valid now and safe later; the
	// frontend JS also no longer depends on these ids (it selects by class
	// and scopes queries to each instance's own root), so they exist purely
	// for markup validity and any external CSS/debugging hooks.
	private static $instance_counter = 0;

	// Phase B5.5 (RFC §14.1 binding correction #3): a first-line, best-effort
	// throttle on the public (permission_callback = __return_true)
	// recommendations relay -- WP transients, not a strict/authoritative
	// limit (the backend's own Postgres-backed fbt_read_by_store limit is
	// authoritative; this exists only to absorb obvious abuse before it
	// even reaches the backend, and to protect this WordPress install's own
	// resources under a request flood).
	const FBT_RATE_LIMIT_MAX    = 60;
	const FBT_RATE_LIMIT_WINDOW = 60; // seconds

	public function __construct() {
		add_action( 'rest_api_init',                           array( $this, 'register_routes' ) );
		add_action( 'wp_enqueue_scripts',                      array( $this, 'enqueue' ) );
		// Adaptive Widget Integration Phase 2: priority proven, not assumed --
		// but a FIXED priority alone isn't enough (pre-manual-acceptance
		// hardening gate, Part 3 finding): a theme/plugin that reorders
		// WooCommerce's own default callback priorities on this action (found
		// live via the adversarial theme's reordered_callbacks preset, which
		// moves woocommerce_output_product_data_tabs to priority 25) would
		// still see AICC land at a hardcoded 12, BEFORE the now-later-firing
		// tabs/description -- breaking the same semantic contract this fix
		// exists to prove. register_product_summary_hook() (deferred to 'wp',
		// see below) computes the actual priority against whatever is REALLY
		// registered at that moment, instead of assuming WC core's own
		// defaults hold.
		//
		// Priority 999 here (not the 'wp' hook's default 10) is itself a
		// second, real finding from the same gate: a theme's own
		// functions.php-registered 'wp' callback (which is where a real
		// theme would plausibly do its own hook reordering, exactly like the
		// adversarial fixture's reordered_callbacks preset) was empirically
		// confirmed, by directly inspecting $wp_filter['wp'], to run AFTER
		// AICC's plugins_loaded-registered 'wp' callback at the SAME default
		// priority -- the opposite of what "themes load before plugins_loaded
		// fires" would suggest. Running this deliberately late instead
		// removes the dependency on that ordering entirely.
		add_action( 'wp', array( $this, 'register_product_summary_hook' ), 999 );
		// B9.5 closure round 2 (§3): Block Theme product pages render via
		// WooCommerce's own Single Product block template, which never fires
		// the classic 'woocommerce_after_single_product_summary' action --
		// so render_widget() above never runs on those pages at all. This
		// mirrors the EXISTING wp_footer fallback pattern already proven safe
		// for the cart widget below (render_cart_widget_footer_fallback()).
		// render_widget()'s own $product_widget_rendered guard (unchanged)
		// is what actually prevents a duplicate: on a classic theme, the
		// summary hook fires first and sets that flag, so by the time
		// wp_footer runs here, render_widget() is already a no-op.
		add_action( 'wp_footer', array( $this, 'render_product_widget_footer_fallback' ), 5 );
		// Classic cart: fires once the complete cart layout (form + cart_totals) has
		// already been output, so the widget never lands inside the two-column row.
		// (woocommerce_after_cart_table / woocommerce_cart_collaterals were removed —
		// both fire *before* .cart_totals is rendered and caused the widget to be
		// inserted between the cart form and the totals column.)
		add_action( 'woocommerce_after_cart',                   array( $this, 'render_cart_widget' ), 20 );
		// Block cart (no PHP template hooks fire) and any theme whose custom cart
		// template doesn't call woocommerce_after_cart in the expected place.
		add_action( 'wp_footer',                                array( $this, 'render_cart_widget_footer_fallback' ), 5 );
		// Recommendation Display setting: hide WooCommerce's native Related
		// Products / Cross-Sells when the merchant chose "Copilt Recommendations for WooCommerce
		// recommendations only" — but only where the AICC widget will actually
		// render, so there is always at least one recommendation system.
		// Runs on 'wp' (after the main query, after WooCommerce has registered
		// its default template hooks) so is_product()/is_cart() and
		// remove_action() both work correctly.
		add_action( 'wp',                                       array( $this, 'maybe_hide_native_recommendations' ) );

		// Stage 8 (final launch hardening): deferred dispatch target for
		// relay_bundle_event() -- see that method's own docblock for why
		// this exists (mirrors class-aicc-orders.php's
		// 'aicc_dispatch_order_sync' / class-aicc-tracker.php's
		// 'aicc_dispatch_purchase_event').
		add_action( 'aicc_dispatch_bundle_event', array( $this, 'dispatch_bundle_event' ), 10, 1 );
	}

	const RECOMMENDATIONS_CACHE_CONTROL = 'private, no-store, no-cache, max-age=0, must-revalidate';

	private static function is_recommendations_route( $request ) {
		return $request instanceof WP_REST_Request && 0 === strpos( (string) $request->get_route(), '/aicc/v1/recommendations/' );
	}

	/** rest_post_dispatch: the headers of every answer of the recommendations route, including an error answer (WP_Error is already a response here). */
	public static function recommendations_cache_headers( $response, $server = null, $request = null ) {
		if ( $response instanceof WP_HTTP_Response && self::is_recommendations_route( $request ) ) {
			$response->header( 'Cache-Control', self::RECOMMENDATIONS_CACHE_CONTROL, true );
			$response->header( 'Pragma', 'no-cache', true );
			$response->header( 'Expires', 'Wed, 11 Jan 1984 05:00:00 GMT', true );
			$response->header( 'Vary', 'Cookie', false );
		}
		return $response;
	}

	/** rest_pre_serve_request: last chance before the body is sent; re-asserts the headers if something else changed them after the response object was built. */
	public static function recommendations_serve_headers( $served, $result = null, $request = null, $server = null ) {
		if ( self::is_recommendations_route( $request ) && ! headers_sent() ) {
			header( 'Cache-Control: ' . self::RECOMMENDATIONS_CACHE_CONTROL, true );
			header( 'Pragma: no-cache', true );
			header( 'Vary: Cookie', false );
		}
		return $served;
	}

	// Adaptive Widget Integration Phase 2 (pre-manual-acceptance hardening
	// gate, Part 3): computes the ACTUAL priority to register render_widget()
	// at, rather than assuming WooCommerce core's own default callback
	// priorities (tabs@10 / upsells@15 / related@20) still hold. Deferred to
	// 'wp' — fires after every plugin's own template-hook registration is
	// complete (confirmed by this file's own pre-existing comment on
	// maybe_hide_native_recommendations() above), well before
	// woocommerce_after_single_product_summary itself fires during template
	// rendering, so has_action()'s returned priority reflects the real,
	// final hook state for this request, not registration-order guesswork.
	public function register_product_summary_hook() {
		AICC_Fail_Soft::attempt( 'widget:register_product_summary_hook', function () {
			$priority = 12; // proven default: strictly between WC core's own tabs@10 and upsells@15
			// has_action() returns the INTEGER PRIORITY when a callback is
			// registered (not merely a boolean) — exploited here directly,
			// not just used as a yes/no check.
			$tabs_priority = has_action( 'woocommerce_after_single_product_summary', 'woocommerce_output_product_data_tabs' );
			if ( false !== $tabs_priority && $tabs_priority >= $priority ) {
				// A theme/plugin moved the description/tabs callback to fire
				// at or after AICC's own default priority — push AICC to
				// immediately after it instead of guessing WC core's
				// defaults still apply.
				$priority = $tabs_priority + 1;
			}
			add_action( 'woocommerce_after_single_product_summary', array( $this, 'render_widget' ), $priority );
		} );
	}

	// ─────────────────────────────────────────────────────────────────────────
	// REST route registration
	// ─────────────────────────────────────────────────────────────────────────

	public function register_routes() {
		// The public recommendations answer depends on the caller (a password cookie, a login): it must never be stored by a shared cache. Applied as late as possible, to the
		// response object (normal, empty and error answers) and again just before the response is served, so another filter that sets cacheable headers earlier loses.
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'recommendations_cache_headers' ), PHP_INT_MAX, 3 );
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'recommendations_serve_headers' ), PHP_INT_MAX, 4 );
		// Relay: fetch recommendations for a product (public, read-only).
		register_rest_route( 'aicc/v1', '/recommendations/(?P<product_id>[\d]+)', array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => array( $this, 'relay_get_recommendations' ),
			'permission_callback' => '__return_true',
			'args'                => array(
				'product_id' => array(
					'required'          => true,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				),
				// B9.5: which placement this call is for -- the browser knows
				// (cfg.context), the server cannot infer it from this REST
				// request's own routing context (it is a fresh /wp-json/ hit,
				// not the original page's is_product()/is_cart() state).
				// Unsupported/missing values fail safely to 'product', never
				// an error -- this route's original behavior never depended
				// on placement at all.
				'context'    => array(
					'required'          => false,
					'type'              => 'string',
					'sanitize_callback' => function ( $value ) {
						return in_array( $value, array( 'product', 'cart' ), true ) ? $value : 'product';
					},
				),
				// B9.5: current cart contents, for v2's own cart-exclusion
				// candidate filtering (RFC §8.2). Bounded and sanitized here
				// as defense in depth -- the backend independently bounds
				// and validates the same list, but this route must not rely
				// on that alone (this file's own public-hop-validation
				// convention, matching the FBT throttle's own reasoning).
				'cart_product_ids' => array(
					'required'          => false,
					'type'              => 'array',
					'items'             => array( 'type' => 'string' ),
					'sanitize_callback' => array( $this, 'sanitize_cart_product_ids' ),
				),
			),
		) );

		// Relay: record a recommendation impression.
		register_rest_route( 'aicc/v1', '/recommendation-impression', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'relay_impression' ),
			'permission_callback' => array( $this, 'check_nonce' ),
		) );

		// Relay: record a recommendation click.
		register_rest_route( 'aicc/v1', '/recommendation-click', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'relay_click' ),
			'permission_callback' => array( $this, 'check_nonce' ),
		) );

		// Relay: add a FBT bundle to the WooCommerce cart and record the event.
		register_rest_route( 'aicc/v1', '/bundle-add-to-cart', array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'relay_bundle_add_to_cart' ),
			'permission_callback' => array( $this, 'check_nonce' ),
		) );
	}

	public function check_nonce( WP_REST_Request $request ) {
		// Priority 1: _wpnonce URL query param — used by sendBeacon (can't set headers).
		// WordPress's own rest_cookie_check_errors middleware also reads this param,
		// so it handles the CSRF check for logged-in users before we even get here.
		$nonce  = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		$source = '_wpnonce query param';

		// Priority 2: X-WP-Nonce header — used by the fetch() fallback path.
		if ( ! $nonce ) {
			$nonce  = (string) $request->get_header( 'X-WP-Nonce' );
			$source = 'X-WP-Nonce header';
		}

		// Priority 3: JSON body field — kept as last-resort backup.
		if ( ! $nonce ) {
			$params = $request->get_json_params();
			$nonce  = ! empty( $params['nonce'] ) ? sanitize_text_field( $params['nonce'] ) : '';
			$source = 'JSON body nonce field';
		}

		$valid = $nonce && wp_verify_nonce( $nonce, 'wp_rest' );

		if ( AICC_Settings::get( 'debug_mode' ) === '1' ) {
			wc_get_logger()->debug(
				sprintf(
					'[widget] check_nonce: source=%s nonce_length=%d valid=%s user=%d',
					$source,
					strlen( $nonce ),
					$valid ? 'yes' : 'no',
					get_current_user_id()
				),
				array( 'source' => 'ai-commerce-copilot' )
			);
		}

		if ( ! $valid ) {
			return new WP_Error(
				'aicc_invalid_nonce',
				sprintf(
					/* translators: %s: where the nonce was looked for */
					__( 'Invalid or missing nonce (checked: %s).', 'copilt-recommendations-for-woocommerce' ),
					$source
				),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	// ─────────────────────────────────────────────────────────────────────────
	// REST callbacks
	// ─────────────────────────────────────────────────────────────────────────

	// B9.5: WP-side transient cache TTL for the relay response (§AR-BP-7).
	// Kept deliberately short: the plugin has no proactive way to learn a
	// backend-side recommendation_engine_v2_enabled flag flip (no webhook,
	// no push channel), so a bounded, short TTL is the only real mechanism
	// B9.5 closure round 2 (§2): NO response cache. A 60s transient cache
	// was tried and rejected -- it let a stale v2 payload keep rendering for
	// up to 60s after a merchant flipped `recommendation_engine_v2_enabled`
	// off, which live verification correctly identified as unacceptable for
	// the staged-rollout rollback contract (rollback must be the *next*
	// request, not "eventually"). The backend's own per-store flag is the
	// single source of truth, checked fresh on every request; there is no
	// second, locally-cached copy of it to go stale. A future WordPress-side
	// response cache remains possible but is deliberately deferred to a
	// later, explicitly-scoped optimization phase that must define its own
	// invalidation story (see the RFC/Blueprint amendment this round) --
	// not invented here just to keep this cache's shape.

	public function relay_get_recommendations( WP_REST_Request $request ) {
		if ( $this->is_fbt_request_rate_limited() ) {
			return new WP_Error(
				'aicc_rate_limited',
				__( 'Too many requests. Please try again shortly.', 'copilt-recommendations-for-woocommerce' ),
				array( 'status' => 429 )
			);
		}

		// AICC-relay-chaos gap-closure round (P1, independent review
		// finding): everything downstream in do_relay_get_recommendations()
		// (v2/legacy Backend calls, local WooCommerce revalidation via
		// wc_get_product(), any third-party filter hooked into that path)
		// had NO exception boundary at all, unlike this file's own
		// relay_bundle_add_to_cart() sibling just below, which already
		// wraps itself in AICC_Fail_Soft::attempt_or(). Confirmed against
		// the actual bundled WordPress core
		// (wp-includes/rest-api/class-wp-rest-server.php's own dispatch()/
		// respond_to_request()) that WP_REST_Server has no try/catch of its
		// own around a route's callback -- an uncaught Throwable anywhere
		// in this chain would reach WP_Fatal_Error_Handler as a real PHP
		// fatal (HTTP 500, HTML body), not this plugin's own JSON fail-soft
		// contract. None of the 5 chaos_backend.py scenarios can trigger
		// this specific path (they only vary the mock Backend's HTTP
		// behavior, never local WooCommerce/PHP state) -- which is exactly
		// why this was found by source review, not by run_fail_soft_gate.php's
		// own Phase 6. Fallback mirrors resolve_recommendations_response()'s
		// own real terminal "local commerce_cta" shape, so a genuine fatal
		// degrades to the exact same shopper-visible outcome as "both
		// engines came up empty" -- never a broken page.
		return AICC_Fail_Soft::attempt_or(
			'widget:relay_get_recommendations',
			function () use ( $request ) {
				return $this->do_relay_get_recommendations( $request );
			},
			rest_ensure_response( array(
				'engine'   => 'local',
				'mode'     => 'commerce_cta',
				'reason'   => 'internal_error',
				'products' => array(),
			) )
		);
	}

	private function do_relay_get_recommendations( WP_REST_Request $request ) {
		$product_id = (int) $request->get_param( 'product_id' );

		// Commercial dormancy: this public route sends the shopper's cart
		// product ids to the Backend, so it is merchant/shopper data leaving
		// the store and waits for the commercial connection too (an
		// unentitled store has no recommendations to serve anyway).
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return rest_ensure_response( array() );
		}

		// The source product must itself be something this caller may see in the storefront. A missing, draft, private, trashed, password-protected (for a caller without the
		// password cookie), catalog-hidden or orphaned-variation product gets the same empty answer as an unknown id, so the route can neither be used to enumerate protected ids
		// nor to read recommendations derived from a restricted product. The route stays public: the check is on the data, not on the caller's role.
		if ( ! self::is_publicly_accessible_product( function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null ) ) {
			return rest_ensure_response( array() );
		}

		$limit = (int) $request->get_param( 'limit' );
		if ( $limit < 1 ) {
			$limit = 5;
		}
		$limit = min( 5, $limit );

		$context          = (string) $request->get_param( 'context' );
		$cart_external_ids = (array) ( $request->get_param( 'cart_product_ids' ) ?: array() );

		if ( class_exists( 'AICC_Entitlement_Refresh' ) ) {
			AICC_Entitlement_Refresh::begin_denial_observation();
		}
		$result = $this->resolve_recommendations_response( $product_id, $limit, $context, $cart_external_ids );

		// The Backend just said this store is not entitled (a stale local state: it was disconnected,
		// revoked or expired remotely). Answer with NOTHING -- not the "explore more products" call to
		// action, which would be a visible AICC panel for a store that has no right to show one. The
		// widget then hides itself and native recommendations stay; the refresh queued by the 402
		// observer makes the next page load footprint-free.
		if ( class_exists( 'AICC_Entitlement_Refresh' ) && AICC_Entitlement_Refresh::entitlement_denied_this_request() ) {
			return rest_ensure_response( array() );
		}

		// First-view render model: AICC becomes visible only after a SUCCESSFUL, entitled response. The
		// synthetic LOCAL commerce CTA (both engines produced nothing: a 5xx, a timeout, a 401/429, a
		// malformed body, ...) is not one -- it is a fallback invented here, and showing it for a store
		// that may have just lost its entitlement is a visible AICC panel that no Backend ever approved.
		// Answer with nothing: the widget stays collapsed and native recommendations are kept. (The
		// Backend's own v2 commerce_cta -- a real, entitled "nothing to recommend" decision -- is unchanged.)
		if ( is_array( $result ) && 'local' === ( $result['engine'] ?? '' ) && 'commerce_cta' === ( $result['mode'] ?? '' ) ) {
			return rest_ensure_response( array() );
		}

		// Bounded, privacy-safe per-request routing log (RFC §13 precedent,
		// this file's own existing debug-log convention) -- never logs
		// credentials, cart contents, or full product payloads, only the
		// routing outcome itself.
		if ( AICC_Settings::get( 'debug_mode' ) === '1' ) {
			wc_get_logger()->debug(
				sprintf(
					'[widget] recommendations routed: engine=%s mode=%s product_count=%d',
					isset( $result['engine'] ) ? $result['engine'] : 'legacy',
					isset( $result['mode'] ) ? $result['mode'] : 'n/a',
					isset( $result['products'] ) ? count( $result['products'] ) : count( $result )
				),
				array( 'source' => 'ai-commerce-copilot' )
			);
		}

		// Active-Copilt UX round: the Dashboard's "Widget Live" status used
		// to be a pure local-options computation (is_connected &&
		// tracking_enabled) that could read "Ready" while the real
		// storefront widget was silently broken (proven live during the
		// independent red-team pass, see docs/ux-refinement-audit-2026-07-29.md
		// §11). This records that a real, product-bearing relay response
		// actually left this server just now -- observational only, never
		// changes what is returned to this request or any other.
		//
		// Two real bugs in this check were found by a SECOND independent
		// red-team pass (same doc, §12) and fixed here, not by the round
		// that introduced them:
		//
		// 1. The "local" double-empty give-up fallback (engine=local,
		//    mode=commerce_cta, zero products -- see the terminal branch of
		//    resolve_recommendations_response()) was being counted as
		//    "verified" purely because it shares mode=commerce_cta with a
		//    REAL v2 commerce decision. It must not be: it is the "neither
		//    engine had anything" case, the opposite of verification
		//    evidence. Only engine=v2's own commerce_cta counts.
		// 2. The Dashboard's own consumption-insight card (class-aicc-
		//    settings.php compute_consumption_insight_uncached()) calls this
		//    exact route internally via rest_do_request() to build its
		//    prototype card -- an admin-page server-side self-probe, not a
		//    real shopper's browser hitting the storefront. Counting that as
		//    "storefront rendering verified" is circular and was proven live
		//    on the sandbox (the verified-at timestamp exactly matched the
		//    consumption-insight cache's own creation time). A request-level
		//    marker (set only by that internal call, never reachable from a
		//    real external HTTP request) excludes it explicitly.
		$is_internal_self_probe = (bool) $request->get_param( '_aicc_internal_probe' );
		$has_v2_products        = ! empty( $result['products'] ) && 'v2' === ( $result['engine'] ?? '' );
		$has_v2_commerce_cta    = 'v2' === ( $result['engine'] ?? '' ) && 'commerce_cta' === ( $result['mode'] ?? '' );
		$has_bare_legacy_products = ! isset( $result['engine'] ) && is_array( $result ) && ! empty( $result );
		if ( ! $is_internal_self_probe && ( $has_v2_products || $has_v2_commerce_cta || $has_bare_legacy_products ) && self::is_countable_visit() ) {
			update_option( 'aicc_widget_last_verified_at', time(), false );
		}

		// Tell the widget what each product really needs (one-click add, choose options, unavailable) so it never
		// offers a bundle selection that cannot be added. Additive only.
		if ( is_array( $result ) ) {
			if ( isset( $result['products'] ) && is_array( $result['products'] ) ) {
				$result['products'] = $this->annotate_bundle_items( $result['products'] );
			} elseif ( ! isset( $result['engine'] ) && ! empty( $result ) ) {
				$result = $this->annotate_bundle_items( $result );
			}
		}

		return rest_ensure_response( $result );
	}

	/**
	 * P41 review fix: whether the request that was just answered looks like a visitor's browser. The public relay route answers anybody (a monitor, curl, a crawler, the
	 * merchant), and the setup guide takes this record as evidence that recommendations were served to a visitor, so a request from a signed-in administrator or from an
	 * obvious non-browser client (no User-Agent, curl, wget, python, a crawler or uptime monitor) is not counted. It cannot tell a shopper from another kind of visitor.
	 */
	public static function is_countable_visit() {
		if ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() && current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( '' === trim( $ua ) ) {
			return false;
		}
		return 1 !== preg_match( '/bot\b|crawl|spider|slurp|curl\/|wget|python|java\/|go-http|libwww|okhttp|httpie|postman|monitor|uptime|pingdom|statuscake|lighthouse|facebookexternalhit|preview|AICC-Setup-Check/i', $ua );
	}

	// B9.5: engine-selection dispatcher. Always attempts v2 first (the
	// backend remains the sole source of truth for
	// recommendation_engine_v2_enabled -- this plugin never locally caches
	// or guesses that flag's value, so there is no local flag state that
	// could itself go stale). Any non-actionable v2 outcome (disabled,
	// unauthenticated, incompatible, rate-limited, unreachable, malformed,
	// technical_failure, or every locally-revalidated product removed)
	// falls through to the unchanged legacy call -- exactly one legacy
	// call implementation exists (call_legacy_recommendations()), reused
	// here and never duplicated.
	//
	// Stage 3 (Merchant Overrides Shopper Enforcement): made `public` so
	// AICC_Catalog::ajax_preview_recommendations() (the admin-only
	// "Recommendation Preview" tool) can call the exact same cascade a
	// real shopper's Widget request uses, instead of the hardcoded
	// legacy-only call it used before -- "what I preview is what shoppers
	// are eligible to receive" requires reusing this one canonical
	// dispatcher, not maintaining a second, divergence-prone copy of it.
	public function resolve_recommendations_response( $product_id, $limit, $context, array $cart_external_ids ) {
		$placement    = ( 'cart' === $context ) ? 'cart' : 'product_page';
		$relay_start  = microtime( true );
		$rollback_test = $this->is_rollback_verification_probe();

		// Semantic Catalog Cold-Start Provider (docs/semantic-catalog-cold-start-rfc.md)
		// -- serving hierarchy step 1: a valid, already-revalidated LOCAL
		// materialized generation, when available, is preferred over a
		// live relay round-trip. The Widget NEVER waits on embeddings or
		// any Backend computation here -- this is a single, fast local
		// database read (AICC_Recommendation_Cache::get_cached_recommendations()),
		// already gated on a bounded staleness window and already
		// revalidated against live WooCommerce state. Cart exclusion is
		// applied here (the cache layer has no notion of "this shopper's
		// current cart"). A cache miss/stale/all-invalid result returns
		// null and this function falls through to the existing v2 relay
		// unchanged -- the local cache is a PREFERRED fast path, never a
		// replacement for the existing fallback cascade's own correctness.
		//
		// Gated on AICC_Recommendation_Cache::is_enabled() -- a real, load-bearing
		// kill switch (red-team-confirmed fix, this round): defaults to
		// disabled, independent of AICC_API_Client::is_registered(). See
		// that method's own docstring for the gap this closes.
		// Production 9: a copy of the Backend's answer kept in WordPress is still the Backend's paid answer: served only while the store is commercially connected.
		if ( 'product_page' === $placement && AICC_Recommendation_Cache::is_enabled() && AICC_Commercial_Gate::merchant_data_reads_allowed() ) {
			$cached = AICC_Recommendation_Cache::get_cached_recommendations( $product_id, $placement );
			if ( null !== $cached ) {
				$products = $this->apply_cart_exclusion( $cached['products'], $cart_external_ids );
				if ( 'commerce_cta' === $cached['mode'] || ! empty( $products ) ) {
					$this->log_operational_event( 'local_recommendation_cache_served', array( 'mode' => $cached['mode'] ) );
					return array(
						'engine'   => 'local_recommendation_cache',
						'mode'     => $cached['mode'],
						'reason'   => $cached['reason'],
						'products' => $products,
					);
				}
				// Every cached product was excluded by the current cart
				// contents -- fall through to the live cascade below
				// rather than serving a hollowed-out candidate-bearing
				// mode with zero actual products.
			}
		}

		$this->log_operational_event( 'v2_relay_attempted', array( 'placement' => $placement, 'rollback_test' => $rollback_test ) );
		$v2 = $this->call_v2_recommendations( $product_id, $limit, $placement, $cart_external_ids );

		if ( null !== $v2 ) {
			if ( 'commerce_cta' === $v2['mode'] ) {
				// A successful v2 commerce decision, not a failure -- never
				// replaced by legacy product recommendations (canonical
				// policy: commerce_cta is never a substitute-eligible outcome).
				$this->log_operational_event( 'v2_successful_mode', array( 'mode' => 'commerce_cta' ) );
				$this->log_operational_event( 'relay_latency', array( 'ms' => (int) round( ( microtime( true ) - $relay_start ) * 1000 ) ) );
				return array(
					'engine'  => 'v2',
					'mode'    => 'commerce_cta',
					'reason'  => $v2['reason'],
					'products' => array(),
				);
			}

			$products = $this->enrich_and_revalidate_v2_products( $v2['products'] );

			if ( ! empty( $products ) ) {
				$removed = count( $v2['products'] ) - count( $products );
				if ( $removed > 0 ) {
					$this->log_operational_event( 'products_removed_locally', array( 'count' => $removed ) );
				}
				$this->log_operational_event( 'v2_successful_mode', array( 'mode' => $v2['mode'] ) );
				$this->log_operational_event( 'relay_latency', array( 'ms' => (int) round( ( microtime( true ) - $relay_start ) * 1000 ) ) );
				return array(
					'engine'   => 'v2',
					'mode'     => $v2['mode'],
					'reason'   => $v2['reason'],
					'products' => $products,
				);
			}

			// Every returned product failed local WooCommerce revalidation
			// (deleted/unpublished/unpurchasable/out-of-stock since the
			// backend's own last sync) -- this v2 answer is not usable;
			// fall through to legacy exactly like any other v2 failure,
			// never rendered as an empty "recommendation" mode (that would
			// violate the candidate-mode-must-have-products contract) and
			// never silently hidden either.
			$this->log_operational_event( 'products_removed_locally', array( 'count' => count( $v2['products'] ) ) );
			if ( AICC_Settings::get( 'debug_mode' ) === '1' ) {
				wc_get_logger()->debug(
					'[widget] v2 recommendations: all products removed by local revalidation, falling back to legacy',
					array( 'source' => 'ai-commerce-copilot' )
				);
			}
		}

		$this->log_operational_event( 'legacy_fallback_used', array( 'rollback_test' => $rollback_test ) );
		$legacy = $this->call_legacy_recommendations( $product_id, $limit );
		if ( ! empty( $legacy ) ) {
			$this->log_operational_event( 'relay_latency', array( 'ms' => (int) round( ( microtime( true ) - $relay_start ) * 1000 ) ) );
			return $legacy; // bare array -- unchanged legacy shape
		}

		// B9.5 closure round 2 (§4): the double-empty case. Neither engine
		// produced a usable product (v2 unavailable/failed/malformed/
		// technical_failure/all-locally-rejected, AND legacy returned
		// nothing or failed too) -- the widget must not disappear merely
		// because both product engines came up empty (RFC §21.2's absolute
		// non-empty-widget contract). Render an honest, local commerce_cta.
		// Never fabricates a product, never re-calls legacy again (this IS
		// the terminal step of the fallback chain), never calls v2 again.
		$this->log_operational_event( 'local_commerce_cta_used', array() );
		$this->log_operational_event( 'relay_latency', array( 'ms' => (int) round( ( microtime( true ) - $relay_start ) * 1000 ) ) );
		return array(
			'engine'   => 'local',
			'mode'     => 'commerce_cta',
			'reason'   => 'no_usable_products_from_either_engine',
			'products' => array(),
		);
	}

	// Returns a decoded, schema-validated v2 body (engine array shape:
	// mode/reason/products only -- 'engine'/'schema_version' stripped here,
	// since only THIS method needs to know the wire schema), or null for
	// every non-actionable outcome (disabled, unauthenticated, incompatible,
	// rate-limited, unreachable, malformed, unsupported schema_version, or
	// mode=technical_failure). null always means "the caller should fall
	// back to legacy" -- never a distinct error state the caller must
	// itself interpret.
	private function call_v2_recommendations( $product_id, $limit, $placement, array $cart_external_ids ) {
		$base_url = $this->get_backend_base_url();
		if ( empty( $base_url ) ) {
			return null;
		}

		$query = array(
			'placement' => $placement,
			'limit'     => $limit,
		);
		$url = $base_url . '/v2/recommendations/' . rawurlencode( (string) $product_id ) . '?' . http_build_query( $query );
		foreach ( $cart_external_ids as $cart_id ) {
			$url .= '&cart_product_ids=' . rawurlencode( (string) $cart_id );
		}

		$response = wp_remote_get( $url, array(
			'timeout' => 2,
			'headers' => AICC_API_Client::get_auth_headers( AICC_Public_Guard::bucket_headers() ),
		) );

		$debug = AICC_Settings::get( 'debug_mode' ) === '1';

		if ( is_wp_error( $response ) ) {
			// Bounded classification only -- the error message itself is
			// inspected here to detect a timeout specifically (WordPress's
			// HTTP API reports a timed-out request this way), but the raw
			// message is never logged to the operational event, only used to
			// decide this one boolean-shaped signal.
			if ( false !== strpos( $response->get_error_message(), 'timed out' ) ) {
				$this->log_operational_event( 'relay_timeout', array( 'placement' => $placement ) );
			}
			if ( $debug ) {
				wc_get_logger()->debug(
					'[widget] v2 recommendations fetch error: ' . $response->get_error_message(),
					array( 'source' => 'ai-commerce-copilot' )
				);
			}
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		if ( $debug ) {
			// Never logs the Authorization header or credential -- only the
			// URL (no query param here carries a secret) and response body.
			// Stage 8 launch-hardening fix (logging audit): body truncated
			// to 500 chars, matching the precedent already established in
			// class-aicc-historical-backfill.php's own failure logging --
			// this and the other 3 response-body logs in this file
			// previously logged the full, unbounded Backend response.
			wc_get_logger()->debug(
				sprintf( '[widget] GET %s → HTTP %d | body=%s', $url, $code, substr( (string) $body, 0, 500 ) ),
				array( 'source' => 'ai-commerce-copilot' )
			);
		}

		// Every non-200 (401/403/404/409/422/426/429/5xx) is a fall-back-
		// eligible outcome, never surfaced to the shopper or re-thrown --
		// this route has no business exposing backend internals, and the
		// unchanged legacy path is always a safe, understood fallback.
		$this->log_operational_event( 'backend_status_category', array(
			'category' => $code >= 200 && $code < 300 ? '2xx' : ( $code >= 400 && $code < 500 ? '4xx' : '5xx' ),
		) );
		if ( 200 !== $code ) {
			return null;
		}

		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			$this->log_operational_event( 'schema_rejection', array( 'reason' => 'malformed_json' ) );
			return null;
		}

		// Strict schema validation (never loose truthiness): required
		// fields present with the right shape, schema_version supported,
		// mode one of the five canonical values, and the candidate-bearing-
		// mode-must-have-products / commerce_cta-must-be-empty invariants
		// both hold. Anything else is treated exactly like a backend
		// failure -- fall back, never render a malformed payload.
		//
		// Stage 3 (Merchant Overrides Shopper Enforcement) bug fix, found
		// during real-browser E2E testing, unrelated to this stage's own
		// feature work: this used to require `1 === (int)
		// $data['schema_version']` exactly. The backend's own
		// `V2_RECOMMENDATION_SCHEMA_VERSION` was bumped 1 -> 2 in an
		// earlier, separate round (Semantic Cold-Start Integration Closure
		// Round, app/schemas.py's own comment there), which documents its
		// change as "purely additive" and explicitly states: "Callers must
		// accept schema versions 1 AND 2 (never a strict equality check
		// against a single value)." This plugin never got that memo --
		// every real v2 response was schema_version=2, so this check
		// silently rejected every one of them as "unsupported," and the
		// Widget fell back to legacy on 100% of requests regardless of
		// whether v2 was enabled for a store. Confirmed live: a direct
		// backend call for this exact store/anchor returned a valid
		// schema_version=2, mode=discovery response with real products,
		// while call_v2_recommendations() returned null for the identical
		// request. Fixed as a minimum-version floor (>= 1), matching the
		// backend's own documented forward-compatibility contract, not a
		// second hardcoded allowlist that would need updating again next
		// time the backend adds a purely-additive field.
		if ( ! isset( $data['schema_version'], $data['mode'], $data['reason'], $data['products'] )
			|| (int) $data['schema_version'] < 1
			|| ! is_array( $data['products'] )
		) {
			$this->log_operational_event( 'schema_rejection', array( 'reason' => 'invalid_shape_or_version' ) );
			return null;
		}

		$known_modes = array( 'recommendation', 'merchandising', 'discovery', 'commerce_cta', 'technical_failure' );
		if ( ! in_array( $data['mode'], $known_modes, true ) ) {
			$this->log_operational_event( 'schema_rejection', array( 'reason' => 'unknown_mode' ) );
			return null;
		}

		// technical_failure is not a successful commerce mode -- the
		// canonical legacy fallback is always allowed here (never exposed
		// as its own shopper-facing state).
		if ( 'technical_failure' === $data['mode'] ) {
			return null;
		}

		if ( 'commerce_cta' === $data['mode'] && ! empty( $data['products'] ) ) {
			return null; // contract violation -- never trust/render it
		}
		if ( 'commerce_cta' !== $data['mode'] && empty( $data['products'] ) ) {
			return null; // candidate-bearing mode with no products -- also invalid, fall back
		}

		foreach ( $data['products'] as $product ) {
			if ( ! is_array( $product ) || empty( $product['external_product_id'] ) || ! isset( $product['rank'] ) ) {
				return null; // malformed product entry -- fail safely, never render a broken card
			}
		}

		return array(
			'mode'     => $data['mode'],
			'reason'   => (string) $data['reason'],
			'products' => $data['products'],
		);
	}

	// Resolves each v2 product against the LOCAL WooCommerce catalog --
	// the backend's own `products` table can lag behind the live store
	// (RFC §6.2's own sync-latency framing), and the backend never returns
	// display data (name/price/image) for v2 at all, only identifiers and
	// scores (deliberately -- WooCommerce is the one authoritative source
	// for shopper-facing display data, matching the RFC's own
	// currency-formatting principle). An unsafe/removed product is
	// dropped, never rendered. Output shape matches the legacy item shape
	// exactly (external_product_id/name/price/image_url/permalink/
	// pair_count/recommendation_source) so the existing render()/itemRow()
	// pipeline renders v2 candidates with zero changes of its own.
	private function enrich_and_revalidate_v2_products( array $v2_products ) {
		$enriched = array();

		foreach ( $v2_products as $entry ) {
			$external_id = isset( $entry['external_product_id'] ) ? (string) $entry['external_product_id'] : '';
			if ( '' === $external_id || ! ctype_digit( $external_id ) ) {
				continue; // this plugin's own product identifiers are numeric WC ids
			}

			$product = wc_get_product( (int) $external_id );
			if ( ! $product instanceof WC_Product ) {
				continue; // deleted, or never existed locally
			}
			if ( ! self::is_publicly_visible_product( $product ) ) {
				continue; // not published, hidden, password-protected or a variation of such a parent: never serialised
			}
			if ( ! $product->is_purchasable() ) {
				continue;
			}
			if ( ! $product->is_in_stock() && ! $product->backorders_allowed() ) {
				continue;
			}

			$img_id   = $product->get_image_id();
			$img_data = $img_id ? wp_get_attachment_image_src( $img_id, 'woocommerce_thumbnail' ) : false;

			$enriched[] = array(
				'external_product_id'   => $external_id,
				'name'                  => $product->get_name(),
				'price'                 => $product->get_price(),
				'image_url'             => $img_data ? $img_data[0] : '',
				'permalink'             => $product->get_permalink(),
				'pair_count'            => null,
				'recommendation_source' => isset( $entry['reason_code'] ) ? (string) $entry['reason_code'] : '',
			);
		}

		return $enriched;
	}

	// Semantic Catalog Cold-Start Provider (docs/semantic-catalog-cold-start-rfc.md)
	// -- the locally-cached generation was pulled by a background Action
	// Scheduler tick with no notion of any particular shopper's current
	// cart, so cart exclusion (unlike the v2/legacy paths, which pass
	// cart_product_ids to the backend for server-side exclusion) must be
	// applied here, locally, before this cached result is ever returned.
	private function apply_cart_exclusion( array $products, array $cart_external_ids ) {
		if ( empty( $cart_external_ids ) ) {
			return $products;
		}
		$excluded = array_map( 'strval', $cart_external_ids );
		return array_values( array_filter( $products, function ( $product ) use ( $excluded ) {
			return ! in_array( (string) $product['external_product_id'], $excluded, true );
		} ) );
	}

	// Exact pre-B9.5 legacy call, extracted into its own method purely so it
	// can be reused as a fallback target from resolve_recommendations_response()
	// without a second, drifting copy of this logic ever existing.
	//
	// AICC-relay-chaos gap-closure round: response-shape validation added.
	// Before this, `is_array( $data ) ? $data : array()` trusted ANY valid-
	// JSON 200 response verbatim -- a tracking-style body like
	// `{"ok":true,"status":"recorded"}` (a real, legitimate shape for this
	// plugin's OWN dispatch endpoints, and exactly what the shared chaos
	// test fixture's "healthy" stub returns by default) is a valid PHP
	// array too, and would have been forwarded straight to the shopper's
	// browser as if it were a product list -- caught by extending the
	// canonical chaos gate to actually exercise this endpoint (previously
	// untested under chaos anywhere in this repo) and finding it accepted
	// exactly that. Now matches call_v2_recommendations()'s own defensive
	// posture: an empty list is still a valid "zero recommendations"
	// answer, but anything present must actually look like product rows.
	// See tests/b95/run_relay_unit_tests.php for the live pre/post proof.
	private function call_legacy_recommendations( $product_id, $limit ) {
		$store_id = AICC_API_Client::get_store_id();

		$base_url = $this->get_backend_base_url();
		if ( empty( $base_url ) ) {
			return array();
		}

		$url = $base_url . '/v1/recommendations/frequently-bought-together/'
			. rawurlencode( (string) $product_id )
			. '?store_id=' . rawurlencode( $store_id )
			. '&limit=' . $limit;

		$response = wp_remote_get( $url, array(
			'timeout' => 2,
			'headers' => AICC_API_Client::get_auth_headers( AICC_Public_Guard::bucket_headers() ),
		) );

		if ( is_wp_error( $response ) ) {
			if ( AICC_Settings::get( 'debug_mode' ) === '1' ) {
				wc_get_logger()->debug(
					'[widget] recommendations fetch error: ' . $response->get_error_message(),
					array( 'source' => 'ai-commerce-copilot' )
				);
			}
			return array();
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		if ( AICC_Settings::get( 'debug_mode' ) === '1' ) {
			wc_get_logger()->debug(
				sprintf( '[widget] GET %s → HTTP %d | body=%s', $url, $code, substr( (string) $body, 0, 500 ) ),
				array( 'source' => 'ai-commerce-copilot' )
			);
		}

		if ( $code !== 200 ) {
			return array();
		}

		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		if ( empty( $data ) ) {
			return array(); // a genuine, real "zero recommendations" answer -- valid, not malformed.
		}

		// Must be a genuine LIST of product-shaped rows (sequential integer
		// keys from 0), never an associative object -- array_is_list() isn't
		// available until PHP 8.1, and this plugin's own declared minimum is
		// PHP 7.4 (see copilt-recommendations-for-woocommerce.php's own header), so this is the
		// equivalent manual check rather than a version-gated call.
		if ( array_keys( $data ) !== range( 0, count( $data ) - 1 ) ) {
			return array();
		}
		foreach ( $data as $item ) {
			if ( ! is_array( $item ) || empty( $item['external_product_id'] ) || ! isset( $item['name'] ) ) {
				return array(); // one malformed row invalidates the whole response -- never render a partially-broken list.
			}
		}

		return $this->revalidate_legacy_rows( $data );
	}

	/**
	 * The Backend's legacy rows carry a name and a price of its own. Neither is trusted: a row whose product is not publicly visible HERE is dropped, and every kept row is
	 * rebuilt from the local product (name, price, image, link), so a stale or protected product's backend copy is never served.
	 */
	private function revalidate_legacy_rows( array $rows ) {
		$kept = array();
		foreach ( $rows as $row ) {
			$external = (string) $row['external_product_id'];
			if ( '' === $external || ! ctype_digit( $external ) || ! function_exists( 'wc_get_product' ) ) {
				continue;
			}
			$product = wc_get_product( (int) $external );
			if ( ! self::is_publicly_visible_product( $product ) ) {
				continue;
			}
			$img_id   = $product->get_image_id();
			$img_data = $img_id ? wp_get_attachment_image_src( $img_id, 'woocommerce_thumbnail' ) : false;
			// Explicit response schema (the only fields the storefront widget reads): every value comes from the LOCAL product, except the two harmless labels below. Any other key the
			// Backend row carries is dropped, never passed through.
			$source = isset( $row['recommendation_source'] ) && is_scalar( $row['recommendation_source'] ) ? sanitize_key( (string) $row['recommendation_source'] ) : '';
			$kept[] = array(
				'external_product_id'   => $external,
				'name'                  => $product->get_name(),
				'price'                 => $product->get_price(),
				'image_url'             => $img_data ? $img_data[0] : '',
				'permalink'             => $product->get_permalink(),
				'pair_count'            => isset( $row['pair_count'] ) && is_numeric( $row['pair_count'] ) ? (int) $row['pair_count'] : null,
				'recommendation_source' => $source,
			);
		}
		return $kept;
	}

	// Bounded, deduped, malformed-id-safe sanitizer for the browser-
	// supplied cart_product_ids param -- defense in depth (the backend
	// independently bounds/validates the same list at 100 entries), never
	// relied on alone.
	public function sanitize_cart_product_ids( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$ids = array();
		foreach ( $value as $raw ) {
			$candidate = sanitize_text_field( (string) $raw );
			if ( '' !== $candidate ) {
				$ids[] = $candidate;
			}
		}
		$ids = array_values( array_unique( $ids ) );
		if ( count( $ids ) > 100 ) {
			$ids = array_slice( $ids, 0, 100 );
		}
		return $ids;
	}

	// Widget display no longer depends on tracking_enabled (see render_widget()),
	// so this is now the actual place that setting -- AND the visitor's own
	// consent state, via AICC_Consent -- pauses event collection: the relay
	// simply no-ops (still returns ok:true so the browser UX is unaffected)
	// instead of forwarding the event to the backend. Defense-in-depth only:
	// widget.js itself already checks consent client-side before sending
	// this request at all (so a real DENY produces zero network requests,
	// not just a server-side no-op) -- this server-side check exists for a
	// stale cached copy of widget.js, or a direct, hand-crafted request.
	//
	// Security review B (F-01/F-02): both relays are public (the nonce is
	// printed on every storefront page), so each applies a per-client budget
	// (atomic counter, separate budgets for impressions and clicks) and a
	// body-size cap before anything is parsed, and forwards an allow-listed
	// payload (relay_recommendation_event()).
	public function relay_impression( WP_REST_Request $request ) {
		if ( AICC_Consent::tracking_allowed() ) {
			if ( AICC_Public_Guard::rate_limited( 'imp', AICC_Public_Guard::IMPRESSION_MAX ) ) {
				return AICC_Public_Guard::too_many_requests();
			}
			if ( AICC_Public_Guard::body_too_large( $request, AICC_Public_Guard::EVENT_BODY_MAX ) ) {
				return AICC_Public_Guard::payload_too_large();
			}
			$this->relay_recommendation_event( '/v1/recommendations/impression', $request );
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}

	public function relay_click( WP_REST_Request $request ) {
		if ( AICC_Consent::tracking_allowed() ) {
			if ( AICC_Public_Guard::rate_limited( 'clk', AICC_Public_Guard::CLICK_MAX ) ) {
				return AICC_Public_Guard::too_many_requests();
			}
			if ( AICC_Public_Guard::body_too_large( $request, AICC_Public_Guard::EVENT_BODY_MAX ) ) {
				return AICC_Public_Guard::payload_too_large();
			}
			$this->relay_recommendation_event( '/v1/recommendations/click', $request );
		}
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * Stage 6 fail-soft boundary: a public (nonce-gated, no login required)
	 * REST endpoint that directly mutates WC()->cart.
	 *
	 * AICC-relay-chaos gap-closure round correction: this comment used to
	 * claim "WordPress's own REST dispatcher already converts an uncaught
	 * exception into a generic 500," implying an uncaught Throwable here
	 * couldn't fatal the whole PHP process anyway. Verified false against
	 * the actual bundled WordPress core
	 * (wp-includes/rest-api/class-wp-rest-server.php's dispatch()/
	 * respond_to_request()): there is no try/catch anywhere around a
	 * route's own callback. An uncaught Throwable reaches
	 * WP_Fatal_Error_Handler as a real PHP fatal (HTTP 500, HTML body),
	 * not a clean REST error response. This wrap is load-bearing for
	 * exactly that reason, not a redundant safety net on top of one WP
	 * core already provides -- and a partial cart mutation (some products
	 * added via add_to_cart() before a later throw) would otherwise also
	 * leave a stale, half-applied cart state with no bounded diagnostic.
	 * Wrapped so a failure here always returns the same shape the caller
	 * already handles (ok:false), with a bounded log entry.
	 */
	public function relay_bundle_add_to_cart( WP_REST_Request $request ) {
		return AICC_Fail_Soft::attempt_or(
			'widget:relay_bundle_add_to_cart',
			function () use ( $request ) {
				return $this->do_relay_bundle_add_to_cart( $request );
			},
			new WP_Error(
				'aicc_internal_error',
				__( 'Could not add these items to your cart. Please try adding them individually.', 'copilt-recommendations-for-woocommerce' ),
				array( 'status' => 500 )
			)
		);
	}

	private function do_relay_bundle_add_to_cart( WP_REST_Request $request ) {
		// Security review B (F-02/F-04): a per-client budget and a body-size cap before any
		// cart or product work -- this public route loads the WooCommerce cart/session and
		// writes an option row plus a 2-minute transient per request_id.
		if ( AICC_Public_Guard::rate_limited( 'bundle', AICC_Public_Guard::BUNDLE_MAX ) ) {
			return AICC_Public_Guard::too_many_requests();
		}
		if ( AICC_Public_Guard::body_too_large( $request, AICC_Public_Guard::BUNDLE_BODY_MAX ) ) {
			return AICC_Public_Guard::payload_too_large();
		}

		if ( ! function_exists( 'wc_load_cart' ) || ! function_exists( 'WC' ) ) {
			return new WP_Error(
				'aicc_wc_missing',
				__( 'WooCommerce is not available.', 'copilt-recommendations-for-woocommerce' ),
				array( 'status' => 500 )
			);
		}

		$params = $request->get_json_params();
		$wanted = self::parse_bundle_request_items( $params );
		if ( empty( $wanted ) ) {
			return new WP_Error(
				'aicc_empty',
				__( 'product_ids is required.', 'copilt-recommendations-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		// Initialise cart and session for the REST API context.
		wc_load_cart();

		// wc_load_cart() only constructs WC()->cart — it does NOT load the
		// shopper's existing cart contents from the session. WC_Cart::get_cart()
		// is the only place that does that lazy hydration, gated on whether
		// woocommerce_load_cart_from_session has already fired this request.
		// WC_Cart::add_to_cart() never calls get_cart() itself (it reads
		// $cart_contents directly via find_product_in_cart()), so without this
		// call it would add the new item into an EMPTY in-memory cart. The
		// first later call to get_cart_contents_count() (below, and in the
		// REST response) would then trigger that same lazy hydration for the
		// first time, overwriting cart_contents with the stale pre-add session
		// snapshot and silently discarding the item that was just added.
		// Forcing hydration up front, before any add_to_cart() calls, is what
		// prevents that.
		WC()->cart->get_cart();

		// IDEMPOTENCY: the browser sends one request_id per bundle attempt and re-uses it when it has to
		// retry (a lost response, a double submit that got past the button). A repeat of an attempt that
		// already ran gets the SAME result back and adds nothing again; two overlapping copies are refused
		// while the first is still running. A deliberate second bundle uses a new id.
		$request_id = self::sanitize_request_id( isset( $params['request_id'] ) ? $params['request_id'] : '' );
		$replay_key = '';
		$lock_key   = '';
		if ( '' !== $request_id ) {
			$customer   = ( WC()->session && method_exists( WC()->session, 'get_customer_id' ) ) ? (string) WC()->session->get_customer_id() : '';
			$hash       = md5( $customer . '|' . $request_id );
			$replay_key = 'aicc_bundle_' . $hash;
			$lock_key   = 'aicc_bundle_lock_' . $hash;
			$stored     = get_transient( $replay_key );
			if ( is_array( $stored ) ) {
				$stored['replayed']   = true;
				$stored['cart_count'] = WC()->cart->get_cart_contents_count();
				return rest_ensure_response( $stored );
			}
			// Atomic claim (the options table's unique key). A stale claim (a request that died) expires.
			$claimed = add_option( $lock_key, time(), '', 'no' );
			if ( ! $claimed ) {
				$since = (int) get_option( $lock_key, 0 );
				if ( $since && ( time() - $since ) < 60 ) {
					return rest_ensure_response( array(
						'ok'          => false,
						'in_progress' => true,
						'added'       => array(),
						'failed'      => array(),
						'failed_items' => array(),
						'cart_count'  => WC()->cart->get_cart_contents_count(),
						'cart_url'    => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '',
					) );
				}
				update_option( $lock_key, time(), false );
			}
		}

		// WooCommerce records its own refusals ("Please choose product options...") as session notices that
		// would then surface as red banners on the shopper's next page. Whatever notices existed before this
		// request are kept exactly; the ones this batch produces are dropped (the result is reported to the
		// widget instead).
		$notices_before = function_exists( 'wc_get_notices' ) ? wc_get_notices() : array();

		$added        = array(); // parent product ids (the plugin's external product id space), as before
		$added_items  = array();
		$failed       = array();
		$failed_items = array();
		$added_value  = 0.0;

		foreach ( $wanted as $want ) {
			$pid     = $want['product_id'];
			$product = wc_get_product( $pid );
			// Re-validate server-side, whatever the browser believed: the same classification the widget was
			// given when it rendered, evaluated now.
			$cls = self::classify_bundle_product( $product, (int) $want['variation_id'] );
			if ( 'addable' !== $cls['state'] ) {
				$failed[]       = (string) $pid;
				$failed_items[] = self::failed_item( $pid, (int) $want['variation_id'], $cls['state'], $product );
				continue;
			}
			$variation_id = (int) $cls['variation_id'];
			$variation    = $cls['variation'];

			// WooCommerce's own form handler runs this filter before every one-click add (minimum/maximum
			// quantities, sold-individually, merchant rules ...); WC_Cart::add_to_cart() does not. Honoring it keeps
			// this relay from adding what the store's own product form would refuse.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, so a validation another plugin applies to the add-to-cart also applies to a bundle.
			if ( ! apply_filters( 'woocommerce_add_to_cart_validation', true, $pid, 1, $variation_id, $variation ) ) {
				$failed[]       = (string) $pid;
				$failed_items[] = self::failed_item( $pid, $variation_id, 'unavailable', $product );
				continue;
			}

			// Per-item boundary: a third-party hook on `woocommerce_add_to_cart`
			// (fired synchronously inside add_to_cart(), AFTER $cart_contents is
			// already mutated) can throw. WC_Cart::add_to_cart() itself only
			// catches \Exception (class-wc-cart.php) -- a plain Exception is
			// swallowed there (add_to_cart() just returns false, item stays in
			// the cart), while a non-Exception \Throwable (Error/TypeError)
			// propagates all the way out here. Either way this item can be
			// left sitting in the cart even though this call reports failure,
			// and without this per-item catch, the propagating case would also
			// abort the whole loop -- the outer AICC_Fail_Soft::attempt_or()
			// catch (class-aicc-fail-soft.php) would then discard $added/
			// $failed entirely, reporting total failure while earlier
			// iterations' items are already in the cart.
			$rollback_key    = WC()->cart->generate_cart_id( $pid, $variation_id, $variation );
			$existing_before = WC()->cart->get_cart_item( $rollback_key );
			$qty_before      = isset( $existing_before['quantity'] ) ? (int) $existing_before['quantity'] : 0;

			try {
				$key = WC()->cart->add_to_cart( $pid, 1, $variation_id, $variation );
			} catch ( \Throwable $e ) {
				AICC_Fail_Soft::log( 'widget:relay_bundle_add_to_cart:item', $e );
				$key = false;
			}

			if ( ! $key ) {
				// Restore exactly what was true before this call: remove the
				// item if it wasn't there, or restore its prior quantity if it
				// was (never simply remove -- that would also erase a
				// pre-existing cart entry unrelated to this batch).
				$now = WC()->cart->get_cart_item( $rollback_key );
				if ( ! empty( $now ) ) {
					WC()->cart->set_quantity( $rollback_key, $qty_before );
				}
			}

			if ( $key ) {
				$added[]       = (string) $pid;
				$added_items[] = array( 'product_id' => (string) $pid, 'variation_id' => (string) $variation_id );
				$priced        = $variation_id ? wc_get_product( $variation_id ) : $product;
				$added_value  += $priced ? (float) $priced->get_price() : 0.0;
			} else {
				// Passed validation a moment ago but WooCommerce refused it now (stock taken by someone else, a
				// hook, a purchase limit): reported as not added, never as success.
				$failed[]       = (string) $pid;
				$failed_items[] = self::failed_item( $pid, $variation_id, 'unavailable', $product );
			}
		}

		if ( function_exists( 'wc_set_notices' ) ) {
			wc_set_notices( $notices_before );
		}

		// Add-to-cart itself always works regardless of tracking_enabled or
		// visitor consent — only the analytics event (relay_bundle_event,
		// this batch's attribution for FBT-effectiveness measurement)
		// respects both the merchant's tracking pause and visitor consent.
		// Wrapped in its own fail-soft boundary (found by independent
		// review): without this, a throw from AICC_Consent::tracking_allowed()
		// or relay_bundle_event() would propagate to the OUTER
		// attempt_or() wrapper around this whole method, discarding the
		// already-correct $added/$failed state and returning the generic
		// "could not add to cart" error to a shopper whose items are
		// genuinely sitting in their cart.
		// The event carries ONLY what was actually added (and nothing at all when nothing was), with the value
		// computed here from those products -- never the browser's figure for what it had selected.
		AICC_Fail_Soft::attempt( 'widget:relay_bundle_add_to_cart:analytics', function () use ( $params, $added, $added_value ) {
			if ( ! empty( $added ) && AICC_Consent::tracking_allowed() ) {
				$params['total_value'] = round( $added_value, 2 );
				$this->relay_bundle_event( $params, $added );
			}
		} );

		if ( AICC_Settings::get( 'debug_mode' ) === '1' ) {
			wc_get_logger()->debug(
				sprintf(
					'[widget] bundle-add-to-cart: added=%s failed=%s cart_count=%d',
					implode( ',', $added ),
					implode( ',', $failed ),
					WC()->cart->get_cart_contents_count()
				),
				array( 'source' => 'ai-commerce-copilot' )
			);
		}

		// Bounded counts only -- never the product ids themselves.
		if ( ! empty( $added ) ) {
			$this->log_operational_event( 'add_to_cart_success', array( 'added_count' => count( $added ), 'failed_count' => count( $failed ) ) );
		} else {
			$this->log_operational_event( 'add_to_cart_failure', array( 'failed_count' => count( $failed ) ) );
		}

		// `ok` now means the WHOLE selection was added. A partial outcome is ok:false + partial:true with exactly
		// what was and was not added, so no caller (including a stale cached widget script) can mistake it for
		// success.
		$response = array(
			'ok'           => ! empty( $added ) && empty( $failed ),
			'partial'      => ! empty( $added ) && ! empty( $failed ),
			'added'        => $added,
			'added_items'  => $added_items,
			'failed'       => $failed,
			'failed_items' => $failed_items,
			'cart_count'   => WC()->cart->get_cart_contents_count(),
			'cart_url'     => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '',
		);
		if ( '' !== $replay_key ) {
			set_transient( $replay_key, $response, 2 * MINUTE_IN_SECONDS );
			delete_option( $lock_key );
		}
		return rest_ensure_response( $response );
	}

	// -------------------------------------------------------------------------
	// Bundle item classification: what can really be added to the cart in one click
	// -------------------------------------------------------------------------

	/**
	 * Normalizes the browser's selection: `items` ([{product_id, variation_id}]) when present, else the
	 * legacy `product_ids` list. Deduplicated, bounded, ids only.
	 *
	 * @return array<int, array{product_id:int, variation_id:int}>
	 */
	public static function parse_bundle_request_items( $params ) {
		$out  = array();
		$seen = array();
		$push = function ( $pid, $vid ) use ( &$out, &$seen ) {
			$pid = absint( $pid );
			$vid = absint( $vid );
			if ( ! $pid || isset( $seen[ $pid . ':' . $vid ] ) || count( $out ) >= 10 ) {
				return;
			}
			$seen[ $pid . ':' . $vid ] = true;
			$out[] = array( 'product_id' => $pid, 'variation_id' => $vid );
		};
		if ( is_array( $params ) && ! empty( $params['items'] ) && is_array( $params['items'] ) ) {
			foreach ( $params['items'] as $it ) {
				if ( is_array( $it ) ) {
					$push( $it['product_id'] ?? 0, $it['variation_id'] ?? 0 );
				}
			}
		} elseif ( is_array( $params ) && ! empty( $params['product_ids'] ) ) {
			foreach ( (array) $params['product_ids'] as $raw ) {
				$push( $raw, 0 );
			}
		}
		return $out;
	}

	public static function sanitize_request_id( $raw ) {
		$id = preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $raw );
		return substr( $id, 0, 64 );
	}

	/**
	 * One entry of the add-to-cart response's `failed_items`.
	 *
	 * Security review B (F-04): name, permalink and product type are disclosed ONLY for a
	 * product that is published, publicly visible and not password protected -- what any
	 * visitor can already see in the catalog. A non-existent id, a draft, a pending or
	 * private product, a catalog-hidden or password-protected one all return the SAME
	 * generic entry (empty name/url/type, reason "unavailable"), so this public route is
	 * neither an information leak nor an id-existence oracle.
	 */
	private static function failed_item( $product_id, $variation_id, $state, $product ) {
		$public = self::is_publicly_visible_product( $product );
		return array(
			'product_id'   => (string) $product_id,
			'variation_id' => (string) $variation_id,
			'reason'       => ( $public && 'options' === $state ) ? 'options' : 'unavailable',
			'name'         => $public ? $product->get_name() : '',
			'url'          => $public ? (string) get_permalink( $product->get_id() ) : '',
			'type'         => $public ? $product->get_type() : '',
		);
	}

	/**
	 * True when an anonymous visitor could already see this product in the storefront.
	 */
	public static function is_publicly_visible_product( $product ) {
		if ( ! self::is_publicly_accessible_product( $product ) || ! $product->is_visible() ) {
			return false;
		}
		// A variation is only listed when its parent is (the rule this helper had before it was shared).
		if ( method_exists( $product, 'get_parent_id' ) && $product->get_parent_id() ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( ! $parent instanceof WC_Product || ! $parent->is_visible() ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Accessible, not necessarily listed: published, not behind a password the caller has not entered, and (for a variation) with an equally accessible parent. A product hidden from
	 * the catalog and search is still a normal page for anybody holding its link, so it counts as accessible; it is simply not offered as a recommendation (is_publicly_visible_product).
	 */
	public static function is_publicly_accessible_product( $product ) {
		if ( ! $product instanceof WC_Product || 'publish' !== $product->get_status() ) {
			return false;
		}
		if ( function_exists( 'post_password_required' ) && post_password_required( $product->get_id() ) ) {
			return false;
		}
		// A variation is only as public as its parent product.
		if ( method_exists( $product, 'get_parent_id' ) && $product->get_parent_id() && function_exists( 'wc_get_product' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( ! $parent instanceof WC_Product || 'publish' !== $parent->get_status() ) {
				return false;
			}
			if ( function_exists( 'post_password_required' ) && post_password_required( $parent->get_id() ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The single place that decides whether a recommended product can be added to the cart in one click.
	 * Used BOTH to annotate what the widget renders and to re-validate what the relay is asked to add, so the
	 * two can never disagree.
	 *
	 *  - 'addable'     one click is enough: a simple (or other one-click) product that is published, purchasable and
	 *                  in stock; or a variable product that resolves to exactly ONE concrete purchasable variation
	 *                  whose attributes are all fixed (then `variation_id` + `variation` identify it exactly);
	 *  - 'options'     the shopper has to choose: a variable product with more than one purchasable variation (or a
	 *                  variation left on "any"), a grouped product, an external product, or another type that
	 *                  needs its own form;
	 *  - 'unavailable' missing, unpublished, not purchasable, out of stock, or a variable product with no
	 *                  purchasable variation left.
	 *
	 * @param WC_Product|false|null $product
	 * @param int                   $variation_id A variation the caller says it resolved (must be the same one this method resolves).
	 * @return array{state:string, type:string, product_id:int, variation_id:int, variation:array, price:?float, price_min:?float, price_max:?float}
	 */
	public static function classify_bundle_product( $product, $variation_id = 0 ) {
		$out = array(
			'state' => 'unavailable', 'type' => 'other', 'product_id' => 0, 'variation_id' => 0,
			'variation' => array(), 'price' => null, 'price_min' => null, 'price_max' => null,
		);
		if ( ! $product instanceof WC_Product ) {
			return $out;
		}
		$out['product_id'] = $product->get_id();
		$type              = $product->get_type();
		$out['type']       = in_array( $type, array( 'simple', 'variable', 'grouped', 'external' ), true ) ? $type : 'other';
		if ( '' !== (string) $product->get_price() ) {
			$out['price'] = (float) $product->get_price();
		}
		if ( 'publish' !== $product->get_status() ) {
			return $out;
		}

		if ( 'external' === $type || 'grouped' === $type ) {
			$out['state'] = 'options';
			return $out;
		}

		if ( 'variable' === $type ) {
			$children = $product->get_children();
			if ( empty( $children ) ) {
				return $out;
			}
			if ( method_exists( $product, 'get_variation_price' ) ) {
				$min = $product->get_variation_price( 'min' );
				$max = $product->get_variation_price( 'max' );
				$out['price_min'] = '' !== (string) $min ? (float) $min : null;
				$out['price_max'] = '' !== (string) $max ? (float) $max : null;
			}
			$buyable = array();
			if ( count( $children ) <= 60 ) {
				foreach ( $children as $child_id ) {
					$var = wc_get_product( $child_id );
					if ( $var instanceof WC_Product_Variation && $var->variation_is_visible() && $var->is_purchasable() && $var->is_in_stock() ) {
						$buyable[] = $var;
						if ( count( $buyable ) > 1 ) {
							break;
						}
					}
				}
			} else {
				$buyable = array( 1, 2 ); // too many to resolve cheaply: the shopper chooses.
			}
			if ( empty( $buyable ) ) {
				return $out; // every variation is out of stock / unpurchasable
			}
			if ( 1 === count( $buyable ) && $buyable[0] instanceof WC_Product_Variation ) {
				$only  = $buyable[0];
				$attrs = array();
				$fixed = true;
				foreach ( $only->get_variation_attributes() as $name => $value ) {
					if ( '' === (string) $value ) {
						$fixed = false; // "any <attribute>": the shopper must pick the value
						break;
					}
					$attrs[ $name ] = $value;
				}
				if ( $fixed && ( ! $variation_id || (int) $variation_id === (int) $only->get_id() ) ) {
					$out['state']        = 'addable';
					$out['variation_id'] = (int) $only->get_id();
					$out['variation']    = $attrs;
					$out['price']        = '' !== (string) $only->get_price() ? (float) $only->get_price() : $out['price'];
					return $out;
				}
			}
			$out['state'] = 'options';
			return $out;
		}

		// simple and every other one-click type
		if ( ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return $out;
		}
		if ( 'simple' !== $type && ! $product->supports( 'ajax_add_to_cart' ) ) {
			$out['state'] = 'options'; // a type that needs its own form (bundles, subscriptions with options, ...)
			return $out;
		}
		$out['state'] = 'addable';
		return $out;
	}

	/**
	 * Adds the facts the widget needs to render each recommended product truthfully. Purely additive: no
	 * item is removed or reordered, and no field the Backend sent is changed except `price`, which becomes
	 * the resolved variation's price when a variable product resolves to one concrete variation.
	 */
	public function annotate_bundle_items( array $items ) {
		foreach ( $items as $i => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$external = isset( $item['external_product_id'] ) ? (string) $item['external_product_id'] : '';
			$product  = ( '' !== $external && ctype_digit( $external ) ) ? wc_get_product( (int) $external ) : null;
			$cls      = self::classify_bundle_product( $product );
			$items[ $i ]['add_state']    = $cls['state'];
			$items[ $i ]['product_type'] = $cls['type'];
			if ( $cls['variation_id'] ) {
				$items[ $i ]['variation_id'] = (string) $cls['variation_id'];
			}
			if ( null !== $cls['price'] && ( 'addable' === $cls['state'] && $cls['variation_id'] ) ) {
				$items[ $i ]['price'] = $cls['price'];
			}
			if ( null !== $cls['price_min'] && null !== $cls['price_max'] && $cls['price_max'] > $cls['price_min'] ) {
				$items[ $i ]['price_min'] = $cls['price_min'];
				$items[ $i ]['price_max'] = $cls['price_max'];
			}
			if ( $product instanceof WC_Product && empty( $items[ $i ]['permalink'] ) ) {
				$items[ $i ]['permalink'] = (string) get_permalink( $product->get_id() );
			}
		}
		return $items;
	}

	/**
	 * Stage 8 (final launch hardening) finding: this used to call
	 * wp_remote_post() directly, synchronously, from inside
	 * do_relay_bundle_add_to_cart() -- the handler for the shopper-facing
	 * REST route POST /aicc/v1/bundle-add-to-cart, which the storefront
	 * widget's "Add bundle to cart" button waits on for its own
	 * added/failed/cart_count response. 'blocking' => $debug (false outside
	 * debug mode) looked equivalent to fire-and-forget, but per this same
	 * stage's real burst-test finding (docs/stage8-dispatch-health-burst-test-results.md,
	 * itself re-confirming Stage 6's own finding 2 in
	 * docs/stage6-fail-soft-hard-gate-e2e-results.md), 'blocking' => false
	 * does NOT return early under a hung Backend -- wp_remote_post() still
	 * waits out the full configured timeout before returning either way. So
	 * this call site was ALREADY adding real, undocumented shopper-facing
	 * latency (up to the old 2s timeout) to every bundle add-to-cart click
	 * whenever the Backend was hung -- on exactly the kind of synchronous
	 * storefront path this plugin's compatibility contract says must never
	 * depend on the Backend (docs/compatibility-contract-and-risk-model.md
	 * §2.4), the same class of bug already found and fixed for order-sync
	 * and purchase-tracking in Stage 6.
	 *
	 * This is also why this call site could NOT simply flip to
	 * 'blocking' => true the way class-aicc-orders.php's
	 * dispatch_order_sync() / class-aicc-tracker.php's
	 * dispatch_purchase_event() safely could: those two already run fully
	 * decoupled from any shopper-facing request (deferred via Action
	 * Scheduler), so making the deferred call itself blocking only affects
	 * Action Scheduler queue occupancy (re-verified safe by this stage's
	 * burst test). This one was still running INSIDE the shopper-facing
	 * request. Fixed the same way Stage 6 fixed the identical shape of bug
	 * for the other two call sites: deferred via Action Scheduler
	 * (dispatch_bundle_event(), below) so the REST response returns without
	 * ever touching the network, and the actual outbound call -- now
	 * off-path -- can safely use 'blocking' => true (so a genuine failure
	 * becomes observable via AICC_Dispatch_Health) with the same 5s timeout
	 * as the other two deferred dispatch call sites (raised from the old
	 * 2s, which only made sense while this ran synchronously).
	 */
	private function relay_bundle_event( array $params, array $added_ids ) {
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return;
		}

		$store_id = AICC_API_Client::get_store_id();

		$event_payload = array(
			'event'            => 'bundle_add_to_cart',
			'event_id'         => 'bundle_' . wp_generate_uuid4(),
			'store_id'         => $store_id,
			'schema_version'   => 1,
			'plugin_version'   => AICC_VERSION,
			'client_timestamp' => gmdate( 'c' ),
			'visitor'          => array(
				// Round 3: an id from the browser body is queued only when this request's own cookie carries the same id under current consent (a forged id is dropped, the event itself is still queued).
				'visitor_id' => isset( $params['visitor_id'] ) && is_scalar( $params['visitor_id'] ) && AICC_Minimiser::request_proves_id( sanitize_text_field( (string) $params['visitor_id'] ), AICC_Visitor::VISITOR_COOKIE ) ? sanitize_text_field( (string) $params['visitor_id'] ) : '',
				'session_id' => isset( $params['session_id'] ) && is_scalar( $params['session_id'] ) && AICC_Minimiser::request_proves_id( sanitize_text_field( (string) $params['session_id'] ), AICC_Visitor::SESSION_COOKIE ) ? sanitize_text_field( (string) $params['session_id'] ) : null,
			),
			'data'             => array(
				'recommendation_id'             => isset( $params['recommendation_id'] )             ? sanitize_text_field( (string) $params['recommendation_id'] )             : '',
				'source_external_product_id'    => isset( $params['source_external_product_id'] )    ? sanitize_text_field( (string) $params['source_external_product_id'] )    : '',
				'selected_external_product_ids' => $added_ids,
				'total_value'                   => isset( $params['total_value'] )                   ? round( (float) $params['total_value'], 2 )                              : 0.0,
			),
		);

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'aicc_dispatch_bundle_event', array( $event_payload ), 'ai-commerce-copilot' );
			return;
		}
		// Action Scheduler is bundled with WooCommerce (a hard dependency of
		// this plugin) -- kept only as a fail-soft fallback, matching this
		// plugin's other two deferred dispatch call sites.
		wp_schedule_single_event( time(), 'aicc_dispatch_bundle_event', array( $event_payload ) );
	}

	/**
	 * Deferred dispatch target for relay_bundle_event() above -- runs in a
	 * separate Action Scheduler request, off the shopper-facing
	 * bundle-add-to-cart REST request. See relay_bundle_event()'s own
	 * docblock for why this is deferred at all, and
	 * class-aicc-orders.php's dispatch_order_sync() for why 'blocking' =>
	 * true + a 5s timeout is safe here (re-verified for this call site too,
	 * not merely assumed to transfer -- see
	 * docs/stage8-dispatch-health-burst-test-results.md).
	 */
	public function dispatch_bundle_event( array $event_payload ) {
		AICC_Fail_Soft::attempt( 'widget:dispatch_bundle_event', function () use ( $event_payload ) {
			// Dispatcher layer of the commercial boundary.
			if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
				return;
			}
			$base_url = $this->get_backend_base_url();
			if ( empty( $base_url ) ) {
				return;
			}
			// P47: the store owner turned shopper statistics off (or never opted in) after this job was queued: it is dropped, nothing is sent.
			if ( ! AICC_Settings::shopper_tracking_switch_on() ) {
				return;
			}
			// An event queued by an older build is re-minimised right before it is sent.
			$event_payload = AICC_Minimiser::event( $event_payload );
			if ( null === $event_payload ) {
				return; // a malformed queued job is cancelled (nothing is sent).
			}
			// Final outbound boundary (round 3): the same rule as for the purchase event and for orders.
			$event_payload = AICC_Minimiser::final_event_body( $event_payload );
			if ( null === $event_payload ) {
				return;
			}

			$response = wp_remote_post( $base_url . '/v1/events', array(
				'timeout'  => 5,
				'blocking' => true,
				'headers'  => AICC_API_Client::get_auth_headers( array( 'Content-Type' => 'application/json' ) ),
				'body' => wp_json_encode( $event_payload ),
			) );

			$failed = is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) >= 400;
			if ( $failed ) {
				AICC_Dispatch_Health::record_failure( 'bundle_add_to_cart' );
			}

			if ( AICC_Settings::get( 'debug_mode' ) === '1' ) {
				if ( is_wp_error( $response ) ) {
					wc_get_logger()->debug(
						'[widget] bundle_add_to_cart relay error: ' . $response->get_error_message(),
						array( 'source' => 'ai-commerce-copilot' )
					);
				} else {
					$code = (int) wp_remote_retrieve_response_code( $response );
					$body = wp_remote_retrieve_body( $response );
					wc_get_logger()->debug(
						sprintf( '[widget] bundle_add_to_cart → HTTP %d | body=%s', $code, substr( (string) $body, 0, 500 ) ),
						array( 'source' => 'ai-commerce-copilot' )
					);
				}
			}
		} );
	}

	private function relay_recommendation_event( $path, WP_REST_Request $request ) {
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return;
		}

		$base_url = $this->get_backend_base_url();
		// Pre-cutover release-integrity fix: the one call site in this file
		// that was relying incidentally on WP_Http's own URL validation to
		// reject an empty base ($base_url . $path resolving to a bare
		// relative path with no scheme/host) instead of an explicit guard,
		// unlike every sibling call site (e.g. call_v2_recommendations()
		// above). Same fail-safe contract as everywhere else: no endpoint
		// configured means no outbound request at all -- not a request
		// that happens to fail downstream, and never a fallback to any
		// other host. The cart mutation this event merely reports on
		// already completed by the time this runs either way (see
		// is_cart_context()) -- native WooCommerce is unaffected.
		if ( empty( $base_url ) ) {
			return;
		}
		$store_id = AICC_API_Client::get_store_id();

		$params = $request->get_json_params();
		if ( empty( $params ) ) {
			return;
		}

		// Security review B (F-01): the forwarded body is built from an allow-list
		// of the six fields the Backend's impression/click schema defines, each
		// length-bounded; store_id is the server's own (never the browser's) and the
		// WP nonce field is not among them.
		$payload = array( 'store_id' => $store_id );
		foreach ( array( 'visitor_id', 'session_id', 'recommendation_id', 'source_external_product_id', 'recommended_external_product_id' ) as $field ) {
			if ( isset( $params[ $field ] ) && is_scalar( $params[ $field ] ) ) {
				$payload[ $field ] = AICC_Public_Guard::text( $params[ $field ], 128 );
				// a visitor or session id that does not have the format of one made by this plugin is not forwarded.
				if ( in_array( $field, array( 'visitor_id', 'session_id' ), true ) && ! AICC_Minimiser::request_proves_id( $payload[ $field ], 'visitor_id' === $field ? AICC_Visitor::VISITOR_COOKIE : AICC_Visitor::SESSION_COOKIE ) ) {
					unset( $payload[ $field ] ); // round 3: forwarded only when this request's own cookie carries the same id under current consent
				}
			}
		}

		$debug    = AICC_Settings::get( 'debug_mode' ) === '1';
		$response = wp_remote_post( $base_url . $path, array(
			'timeout'  => 2,
			'blocking' => $debug, // blocking only in debug so we can log the response
			// X-AICC-Client-Bucket: coarse salted client hash (F-02), see AICC_Public_Guard.
			'headers'  => AICC_API_Client::get_auth_headers( array_merge(
				array( 'Content-Type' => 'application/json' ),
				AICC_Public_Guard::bucket_headers()
			) ),
			'body' => wp_json_encode( $payload ),
		) );

		if ( $debug ) {
			if ( is_wp_error( $response ) ) {
				wc_get_logger()->debug(
					'[widget] POST ' . $path . ' relay error: ' . $response->get_error_message(),
					array( 'source' => 'ai-commerce-copilot' )
				);
			} else {
				$code = (int) wp_remote_retrieve_response_code( $response );
				$body = wp_remote_retrieve_body( $response );
				wc_get_logger()->debug(
					sprintf( '[widget] POST %s → HTTP %d | body=%s', $path, $code, substr( (string) $body, 0, 500 ) ),
					array( 'source' => 'ai-commerce-copilot' )
				);
			}
		}
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Enqueue
	// ─────────────────────────────────────────────────────────────────────────

	public function enqueue() {
		// Ecosystem-compatibility campaign finding (independent reviewer):
		// every checkout/order/cart-mutation hook in this plugin is wrapped in
		// AICC_Fail_Soft -- this plain template hook (wp_enqueue_scripts) was
		// not, unlike maybe_hide_native_recommendations() below it in this
		// same file, whose own docblock claims "every other checkout/order/
		// cart hook already is" wrapped. Low probability of a real throw here
		// (mostly settings reads and WC accessor calls), but an uncaught
		// \Throwable in a plain template hook is a real fatal on the
		// product/cart page itself -- there is no REST-dispatcher safety net
		// for this hook the way there is for relay_get_recommendations().
		AICC_Fail_Soft::attempt( 'widget:enqueue', function () {
			if ( ! is_product() && ! $this->is_cart_context() ) {
				return;
			}

			// tracking_enabled only pauses analytics event collection (see
			// relay_impression()/relay_click()/relay_bundle_add_to_cart() below) —
			// it must not gate whether the recommendation widget itself displays.
			// A registered store is the widget's actual hard requirement (it needs
			// a backend-confirmed store_id to fetch recommendations), matching
			// render_widget() and render_cart_widget() below. A local store_id
			// always exists (AICC_API_Client::get_store_id() generates one
			// eagerly), so its mere presence is no longer a valid "connected"
			// signal — only confirmed registration is.
			if ( ! AICC_API_Client::is_registered() ) {
				return;
			}
			// Zero storefront footprint without an effective entitlement: not even the assets.
			if ( ! AICC_Commercial_Gate::storefront_enabled() ) {
				return;
			}

			// Use filemtime as the cache-busting version so any file edit
			// immediately invalidates the browser's cached copy.
			$js_ver  = (string) filemtime( AICC_PLUGIN_DIR . 'assets/js/widget.js' );
			$css_ver = (string) filemtime( AICC_PLUGIN_DIR . 'assets/css/widget.css' );

			wp_enqueue_style(
				'aicc-widget',
				AICC_PLUGIN_URL . 'assets/css/widget.css',
				array(),
				$css_ver
			);

			wp_enqueue_script(
				'aicc-widget',
				AICC_PLUGIN_URL . 'assets/js/widget.js',
				array(),
				$js_ver,
				true // load in footer
			);

			$currency_symbol = function_exists( 'get_woocommerce_currency_symbol' )
				? html_entity_decode( get_woocommerce_currency_symbol(), ENT_COMPAT | ENT_HTML5, 'UTF-8' )
				: '$';

			$context          = $this->is_cart_context() ? 'cart' : 'product';
			$source_product   = 'cart' === $context ? $this->get_cart_source_product() : wc_get_product( get_the_ID() );
			$source_product_id = $source_product ? $source_product->get_id() : 0;
			$source_name      = $source_product ? $source_product->get_name() : '';
			$source_price_raw = $source_product ? $source_product->get_price() : null;
			$source_price     = $source_price_raw !== null && $source_price_raw !== '' ? (float) $source_price_raw : null;
			$source_img       = '';
			if ( $source_product ) {
				$img_id   = $source_product->get_image_id();
				$img_data = $img_id ? wp_get_attachment_image_src( $img_id, 'woocommerce_thumbnail' ) : false;
				$source_img = $img_data ? $img_data[0] : '';
			}

			// The page's own product is part of the bundle too (checked and locked): say whether it can really be
			// added in one click, so a variable product page does not claim to add something it cannot.
			$source_cls = self::classify_bundle_product( $source_product );

			$strings = $this->get_widget_strings();

			wp_localize_script( 'aicc-widget', 'aiccWidget', array(
				'apiBase'           => esc_url_raw( rest_url( 'aicc/v1' ) ),
				'nonce'             => wp_create_nonce( 'wp_rest' ),
				'productId'         => (string) $source_product_id,
				'context'           => $context,
				'includeSource'     => 'product' === $context,
				'excludeProductIds' => $this->get_cart_product_ids(),
				'maxVisibleItems'   => 5,
				'sourceName'        => $source_name,
				'sourceImageUrl'    => $source_img,
				'sourceAddState'    => $source_cls['state'],
				'sourceType'        => $source_cls['type'],
				'sourceVariationId' => $source_cls['variation_id'] ? (string) $source_cls['variation_id'] : '',
				'sourcePrice'       => ( 'addable' === $source_cls['state'] && $source_cls['variation_id'] && null !== $source_cls['price'] ) ? $source_cls['price'] : $source_price,
				'sourcePriceMin'    => ( null !== $source_cls['price_min'] && null !== $source_cls['price_max'] && $source_cls['price_max'] > $source_cls['price_min'] ) ? $source_cls['price_min'] : null,
				'sourcePriceMax'    => ( null !== $source_cls['price_min'] && null !== $source_cls['price_max'] && $source_cls['price_max'] > $source_cls['price_min'] ) ? $source_cls['price_max'] : null,
				'cartUrl'           => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '',
				// B9.5 commerce_cta target -- a real, always-available navigation
				// action (never a fabricated product, never a hidden widget).
				'shopUrl'           => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' ),
				'pluginVersion'     => AICC_VERSION,
				'currencySymbol'    => $currency_symbol,
				'debug'             => AICC_Settings::get( 'debug_mode' ) === '1',
				'layout'            => AICC_Settings::get( 'widget_layout', 'horizontal' ),
				'language'          => AICC_Settings::get( 'widget_language', 'en' ),
				'isRtl'             => $this->is_widget_rtl(),
				'strings'           => $strings,
			) );
		} );
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Widget placeholder
	// ─────────────────────────────────────────────────────────────────────────

	// Note: tracking_enabled deliberately does NOT gate this. It only pauses
	// analytics event collection (see relay_impression()/relay_click()/
	// relay_bundle_add_to_cart()) — whether the widget displays is controlled
	// solely by having a registered store, which is the widget's actual hard
	// requirement (it needs a backend-confirmed store_id to fetch
	// recommendations). A local store_id always exists, so only confirmed
	// registration is a valid "connected" signal.
	// Ecosystem-compatibility campaign finding (independent reviewer): wrapped
	// in AICC_Fail_Soft for the same reason as enqueue() above -- a plain
	// template hook, no REST-dispatcher safety net.
	public function render_widget() {
		AICC_Fail_Soft::attempt( 'widget:render_widget', function () {
			if ( $this->product_widget_rendered ) {
				return;
			}
			if ( ! AICC_API_Client::is_registered() || ! AICC_Commercial_Gate::storefront_enabled() ) {
				return;
			}
			$this->product_widget_rendered = true;
			$this->render_widget_markup( 'product', current_filter() );
		} );
	}

	// Same note as render_widget() above — tracking_enabled does not gate this.
	public function render_cart_widget() {
		AICC_Fail_Soft::attempt( 'widget:render_cart_widget', function () {
			$hook = current_filter();
			$this->debug_cart_hook( $hook );

			if ( $this->cart_widget_rendered ) {
				$this->log_cart_debug( sprintf( 'hook "%s" fired but widget was already rendered - duplicate render prevented.', $hook ) );
				return;
			}
			if ( ! AICC_API_Client::is_registered() || ! AICC_Commercial_Gate::storefront_enabled() || ! $this->cart_has_products() ) {
				return;
			}
			$this->cart_widget_rendered = true;
			$this->log_cart_debug( sprintf( 'hook "%s" rendered the cart widget.', $hook ) );
			$this->render_widget_markup( 'cart', $hook );
		} );
	}

	public function render_cart_widget_footer_fallback() {
		AICC_Fail_Soft::attempt( 'widget:render_cart_widget_footer_fallback', function () {
			if ( ! $this->is_cart_context() ) {
				return;
			}

			$this->render_cart_widget();
		} );
	}

	// B9.5 closure round 2 (§3): Block Theme product-page fallback. Guarded
	// identically to the cart fallback above -- is_product() uses the same
	// queried-object resolution regardless of which template system rendered
	// the page, so it stays correct under both classic and block themes.
	// render_widget() itself is reused verbatim (same render-once guard,
	// same markup, same registration/store check) -- there is no second,
	// parallel render path to keep in sync.
	public function render_product_widget_footer_fallback() {
		AICC_Fail_Soft::attempt( 'widget:render_product_widget_footer_fallback', function () {
			if ( ! is_product() ) {
				return;
			}

			$this->render_widget();
		} );
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Recommendation Display setting — hide WooCommerce's native Related
	// Products / Cross-Sells when the merchant chose AI-only. This never
	// touches recommendation generation, tracking, attribution, or widget
	// placement — it only removes WooCommerce's own output hooks, and only
	// on a page where the AICC widget will actually take their place.
	//
	// IMPORTANT: eligibility is based on whether the AICC widget is capable
	// of rendering — a connected store — NOT on tracking_enabled. Tracking
	// only pauses analytics event collection (see relay_impression() etc. in
	// the REST callbacks above); it has never controlled whether the FBT
	// widget displays, and coupling native-recommendation suppression to it
	// was the bug being fixed here. Product-page and cart-page eligibility
	// are evaluated as two independent conditions (there is currently no
	// separate per-context enable setting beyond the shared store connection
	// requirement, but the two are still computed and logged separately so
	// a future per-context toggle would only need to change one branch).
	// ─────────────────────────────────────────────────────────────────────────

	// Collection identifiers this request should strip from
	// woocommerce/product-collection blocks. Populated by
	// suppress_product_collection_recommendations(); read by
	// strip_product_collection_block(). See that method for why a plain
	// array (rather than parameters) is needed here — render_block is a
	// generic core filter and can't be called with extra bound context.
	private $product_collection_targets = array();

	// ─────────────────────────────────────────────────────────────────────────
	// Public entry point. Kept intentionally thin: it only computes *whether*
	// native output should be hidden on this page, then hands off to one
	// suppression method per WooCommerce rendering engine. Each engine method
	// is a no-op when its target isn't present, so it is always safe to run
	// all three regardless of which engine the active theme/template uses.
	// ─────────────────────────────────────────────────────────────────────────

	/**
	 * Stage 8 launch-hardening fix (native-WooCommerce-safety review
	 * finding): this runs directly on the `wp` action, on every product/
	 * cart page load, and was the one synchronous storefront hook in this
	 * file NOT wrapped in AICC_Fail_Soft -- every other checkout/order/cart
	 * hook already is (see class-aicc-orders.php, class-aicc-tracker.php,
	 * and this file's own relay_bundle_add_to_cart). Thin wrapper around
	 * the renamed real logic, matching the exact pattern already
	 * established for AICC_Visitor::set_cookies()/do_set_cookies() in
	 * Stage 7 -- an uncaught \Throwable here (e.g. from a third-party
	 * filter riding along on `is_product()`/`is_cart()`) must never break
	 * the product or cart page it runs on.
	 */
	public function maybe_hide_native_recommendations() {
		AICC_Fail_Soft::attempt( 'widget:maybe_hide_native_recommendations', function () {
			$this->do_maybe_hide_native_recommendations();
		} );
	}

	private function do_maybe_hide_native_recommendations() {
		$page_type = is_product() ? 'product' : ( $this->is_cart_context() ? 'cart' : 'other' );
		if ( 'other' === $page_type ) {
			return;
		}

		$recommendation_display = AICC_Settings::get( 'recommendation_display', 'ai_only' );
		$tracking_enabled       = AICC_Settings::get( 'tracking_enabled' ) === '1';
		// Mirrors the widget's own gate exactly (registered AND entitled): native recommendations
		// are only ever replaced on a page where the AICC widget will really appear.
		$store_connected        = AICC_API_Client::is_registered() && AICC_Commercial_Gate::storefront_enabled();

		// The widget's own render gate (render_widget() / render_cart_widget())
		// requires a registered store — mirror that exactly so we never
		// hide native output on a page where the AICC widget won't show.
		$product_widget_enabled = $store_connected;
		$cart_widget_enabled    = $store_connected;

		$hide_related_products = 'product' === $page_type
			&& 'ai_only' === $recommendation_display
			&& $product_widget_enabled;

		$hide_cross_sells = 'cart' === $page_type
			&& 'ai_only' === $recommendation_display
			&& $cart_widget_enabled;

		$this->log_recommendation_display_debug( sprintf(
			'recommendation_display=%s page_type=%s product_widget_enabled=%s cart_widget_enabled=%s tracking_enabled=%s store_connected=%s hide_related_products=%s hide_cross_sells=%s',
			$recommendation_display,
			$page_type,
			$product_widget_enabled ? 'yes' : 'no',
			$cart_widget_enabled ? 'yes' : 'no',
			$tracking_enabled ? 'yes' : 'no',
			$store_connected ? 'yes' : 'no',
			$hide_related_products ? 'yes' : 'no',
			$hide_cross_sells ? 'yes' : 'no'
		) );

		if ( ! $hide_related_products && ! $hide_cross_sells ) {
			$this->log_recommendation_display_debug( sprintf( '%s page: native recommendations left untouched.', $page_type ) );
			return;
		}

		$this->suppress_classic_recommendations( $page_type, $hide_related_products, $hide_cross_sells );
		$this->suppress_legacy_query_recommendations( $page_type, $hide_related_products, $hide_cross_sells );
		$this->suppress_product_collection_recommendations( $page_type, $hide_related_products, $hide_cross_sells );
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Engine 1: Classic WooCommerce — PHP template action hooks
	// (wc-template-hooks.php), with a page-scoped CSS compatibility fallback
	// for themes that keep the same markup but swap in their own callback.
	// ─────────────────────────────────────────────────────────────────────────

	// Adaptive Widget Integration — native-recommendation fail-open (blocker
	// fix): this used to call remove_action(), which PREVENTS WooCommerce
	// from ever rendering the native markup at all -- irreversible once the
	// response streams to the browser. That made the mandatory invariant
	// ("IF AICC CANNOT SAFELY RENDER THEN NATIVE RECOMMENDATIONS REMAIN
	// AVAILABLE") impossible to satisfy for the classic engine: by the time
	// client-side JS discovers AICC has no safe placement (Tier D) or the
	// recommendation fetch failed/returned empty, there is nothing left in
	// the DOM to reveal. Native markup is now ALWAYS rendered normally and
	// only visually hidden by a stylesheet rule that is keyed on a body class
	// (a reversible class, not a removed hook, and no inline tag) -- widget.js's
	// revealNativeRecommendationsOnFailure() removes that class the moment it
	// determines AICC cannot safely replace it, and the native markup that
	// was there all along simply becomes visible. Trade-off, disclosed: the
	// native related-products/cross-sells query and template now always run
	// (a modest, bounded cost) even when the CSS keeps them hidden in the
	// success case -- required for the hide to be reversible at all.
	private function suppress_classic_recommendations( $page_type, $hide_related_products, $hide_cross_sells ) {
		if ( 'product' === $page_type && $hide_related_products ) {
			$this->log_recommendation_display_debug( 'classic suppression: product page - native related-products markup left intact, hidden via a body class and a stylesheet rule only (fail-open contract)' );
			add_filter( 'body_class', array( $this, 'add_hide_native_related_body_class' ) );
		} elseif ( 'cart' === $page_type && $hide_cross_sells ) {
			$this->log_recommendation_display_debug( 'classic suppression: cart page - native cross-sells markup left intact, hidden via a body class and a stylesheet rule only (fail-open contract)' );
			add_filter( 'body_class', array( $this, 'add_hide_native_cross_sells_body_class' ) );
		}
	}

	// WordPress.org review (inline CSS/JS, 2026-11): the native Related Products / Cross-sells
	// are hidden by a rule in the enqueued assets/css/widget.css (inside
	// `@media (scripting: enabled)`), keyed on one of these two body classes. PHP prints no
	// inline style, script or noscript element. With scripting off the rule does not apply, so a
	// visitor without JavaScript always sees the native block (the reveal on failure is done
	// by widget.js, which cannot run then); the former noscript counter-rule is not needed.
	// The class is in the server HTML and the rule is in a stylesheet printed in the head, so
	// there is no flash of the native block. A theme that never calls body_class() simply
	// hides nothing (fail-open).
	public function add_hide_native_related_body_class( $classes ) {
		return AICC_Fail_Soft::attempt_or( 'widget:add_hide_native_related_body_class', function () use ( $classes ) {
			$classes   = is_array( $classes ) ? $classes : array();
			$classes[] = 'aicc-hide-native-related';
			return $classes;
		}, $classes );
	}

	public function add_hide_native_cross_sells_body_class( $classes ) {
		return AICC_Fail_Soft::attempt_or( 'widget:add_hide_native_cross_sells_body_class', function () use ( $classes ) {
			$classes   = is_array( $classes ) ? $classes : array();
			$classes[] = 'aicc-hide-native-cross-sells';
			return $classes;
		}, $classes );
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Engine 2: Legacy Block Query — a core/query block variation namespaced
	// woocommerce/related-products (Automattic\WooCommerce\Blocks\BlockTypes\
	// RelatedProducts). Predates the Product Collection block; still shipped
	// by WooCommerce, so still supported here. No action hook exists for it,
	// so render_block is the only way to intercept it. No cart/cross-sells
	// equivalent of this mechanism exists in WooCommerce.
	// ─────────────────────────────────────────────────────────────────────────

	private function suppress_legacy_query_recommendations( $page_type, $hide_related_products, $hide_cross_sells ) {
		if ( 'product' !== $page_type || ! $hide_related_products ) {
			return;
		}

		add_filter( 'render_block', array( $this, 'strip_legacy_query_related_products_block' ), 10, 2 );
		$this->log_recommendation_display_debug( 'legacy query suppression executed: render_block filter applied (core/query + namespace=woocommerce/related-products)' );
	}

	// Narrowly targets only the exact core/query variation WooCommerce's own
	// RelatedProducts block type produces — never any other core/query block
	// (e.g. Featured Products, Best Sellers, category grids, or a merchant's
	// own Query Loop).
	//
	// Compatibility Blocker Remediation §13 (independent reviewer): the
	// registration of this render_block filter is wrapped (see
	// do_maybe_hide_native_recommendations()'s own caller), but render_block
	// fires for EVERY block on the page -- an uncaught \Throwable here would
	// have broken the WHOLE page's block rendering, not just this one
	// suppression, and this path is reachable in production any time a
	// merchant has the real recommendation_display=ai_only setting active.
	// attempt_or() with $content as the fallback is the correct boundary
	// for a content filter: on failure, this behaves exactly as if AICC had
	// never hooked in at all -- the block renders normally, native
	// WooCommerce output is preserved, matching this whole plugin's fail-
	// soft contract (never null, which would blank the block instead).
	// Adaptive Widget Integration — native-recommendation fail-open (blocker
	// fix): returning '' here permanently discards the block's real HTML
	// before it ever reaches the browser — irreversible, same problem as
	// remove_action() above. Wraps it in a reversibly-hidden container
	// instead (a class with a plugin-prefixed name that the plugin's own stylesheet
	// hides while scripting is enabled) so widget.js's
	// revealNativeRecommendationsOnFailure() can un-hide the REAL,
	// already-rendered block the moment it determines AICC has no safe
	// replacement — never a class-name check for this render_block filter
	// itself, no different from before.
	public function strip_legacy_query_related_products_block( $content, $block ) {
		return AICC_Fail_Soft::attempt_or( 'widget:strip_legacy_query_related_products_block', function () use ( $content, $block ) {
			if ( 'core/query' !== ( $block['blockName'] ?? '' ) ) {
				return $content;
			}
			if ( ( $block['attrs']['namespace'] ?? '' ) !== 'woocommerce/related-products' ) {
				return $content;
			}
			return $this->wrap_native_reco_hidden( $content, 'product' );
		}, $content );
	}

	// Shared by both block-suppression engines. The block is wrapped in a div with a class
	// (no inline style attribute, no noscript element): the hide is the `.aicc-native-reco-suppressed` rule in
	// the enqueued assets/css/widget.css (inside `@media (scripting: enabled)`, so with
	// scripting off the native block stays visible), and widget.js's reveal is a single class
	// removal. `data-aicc-native-reco-context` tells widget.js which surface this belongs to,
	// so a product-page failure never reveals cart markup or vice versa.
	private function wrap_native_reco_hidden( $content, $context ) {
		return '<div class="aicc-native-reco-suppressed" data-aicc-native-reco-context="' . esc_attr( $context ) . '">' . $content . '</div>';
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Engine 3: Modern Product Collection — woocommerce/product-collection,
	// WooCommerce's current block for Related Products / Cross-Sells (and
	// also Featured, Best Sellers, Hand-picked, Category, On Sale, New
	// Arrivals, Upsells, Recently Viewed, and merchant-built collections).
	// It is a self-contained dynamic block, NOT a core/query variation, so
	// Engine 2 above never matches it — this is why a third, separate engine
	// is required rather than broadening Engine 2's check. Distinguished
	// from every other Product Collection use purely by its exact
	// attrs.collection value; every other collection value (or none) is
	// left completely untouched.
	// ─────────────────────────────────────────────────────────────────────────

	private function suppress_product_collection_recommendations( $page_type, $hide_related_products, $hide_cross_sells ) {
		$this->product_collection_targets = array();

		if ( 'product' === $page_type && $hide_related_products ) {
			$this->product_collection_targets[] = 'woocommerce/product-collection/related';
		} elseif ( 'cart' === $page_type && $hide_cross_sells ) {
			$this->product_collection_targets[] = 'woocommerce/product-collection/cross-sells';
		}

		if ( empty( $this->product_collection_targets ) ) {
			return;
		}

		add_filter( 'render_block', array( $this, 'strip_product_collection_block' ), 10, 2 );
		$this->log_recommendation_display_debug( sprintf(
			'product collection suppression executed: render_block filter applied for collection(s)=%s',
			implode( ',', $this->product_collection_targets )
		) );
	}

	// Exact match only against attrs.collection — deliberately no contains()/
	// stripos()/prefix matching, so Featured Products, Best Sellers,
	// Hand-picked Products, Category Products, On Sale, New Arrivals,
	// Upsells, Recently Viewed, and merchant-created Product Collection
	// blocks are never affected, even though they share the same blockName.
	//
	// Compatibility Blocker Remediation §13 (independent reviewer): same
	// reasoning as strip_legacy_query_related_products_block() above --
	// render_block fires for every block on the page, this path is reachable
	// in production (recommendation_display=ai_only), and it calls
	// log_recommendation_display_debug() -> AICC_Settings::get() +
	// wc_get_logger(), both independently confirmed (this session's own
	// behavioral fail-soft tests) to be able to throw under a real
	// WordPress-core get_option() fault. attempt_or() with $content as the
	// fallback preserves native block rendering on any failure.
	public function strip_product_collection_block( $content, $block ) {
		return AICC_Fail_Soft::attempt_or( 'widget:strip_product_collection_block', function () use ( $content, $block ) {
			$block_name = $block['blockName'] ?? '';
			if ( 'woocommerce/product-collection' !== $block_name ) {
				return $content;
			}

			$collection = $block['attrs']['collection'] ?? '';
			$suppressed = in_array( $collection, $this->product_collection_targets, true );

			$this->log_recommendation_display_debug( sprintf(
				'product collection block encountered: blockName=%s collection=%s suppressed=%s',
				$block_name,
				$collection ?: '(none)',
				$suppressed ? 'yes' : 'no'
			) );

			if ( ! $suppressed ) {
				return $content;
			}

			// Fail-open (see wrap_native_reco_hidden() docblock above): reversibly
			// hidden, never destroyed. Context is derived from WHICH target
			// matched -- 'related' only ever appears in $product_collection_targets
			// for a product page, 'cross-sells' only for cart (see
			// suppress_product_collection_recommendations() above).
			$context = ( false !== strpos( $collection, 'cross-sells' ) ) ? 'cart' : 'product';
			return $this->wrap_native_reco_hidden( $content, $context );
		}, $content );
	}

	private function log_recommendation_display_debug( $message ) {
		if ( AICC_Settings::get( 'debug_mode' ) !== '1' || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		wc_get_logger()->debug(
			'[widget] recommendation display: ' . $message,
			array( 'source' => 'ai-commerce-copilot' )
		);
	}

	private function render_widget_markup( $context, $hook = '' ) {
		$layout       = AICC_Settings::get( 'widget_layout', 'horizontal' );
		$layout_class = 'horizontal' === $layout ? 'aicc-fbt--horizontal' : 'aicc-fbt--vertical';
		$strings      = $this->get_widget_strings();
		$dir          = $this->is_widget_rtl() ? 'rtl' : 'ltr';
		$context_class = 'cart' === $context ? 'aicc-fbt--cart' : 'aicc-fbt--product-fullwidth';

		// Adaptive Widget Integration Phase 2 (§12 diagnostics): 'wp_footer'
		// is the ONLY hook shared by both surfaces' fallback path (see
		// render_product_widget_footer_fallback() / render_cart_widget_footer_fallback()),
		// so it is the one reliable signal that this render happened because
		// the theme never fired the real semantic hook -- everything else
		// (woocommerce_after_single_product_summary, woocommerce_after_cart)
		// means PHP already placed the markup in a semantically correct
		// in-flow position (see the priority-12 proof above) and widget.js
		// must not move it. 'pending' tells widget.js's Tiered placement
		// engine to run Tiers B/C/D itself. Non-merchant-facing, low-
		// cardinality values only -- never exposes store/internal data.
		$initial_strategy = ( 'wp_footer' === $hook ) ? 'pending' : 'native-hook';

		self::$instance_counter++;
		$widget_id   = 'aicc-fbt-widget-' . self::$instance_counter;
		$products_id = 'aicc-fbt-products-' . self::$instance_counter;
		?>
		<div class="aicc-fbt-wrap aicc-fbt-wrap--<?php echo esc_attr( $context ); ?>"
			data-aicc-state="pending"
			data-aicc-surface="<?php echo esc_attr( $context ); ?>"
			data-aicc-placement-strategy="<?php echo esc_attr( $initial_strategy ); ?>"
			data-aicc-placement-confidence="<?php echo esc_attr( 'native-hook' === $initial_strategy ? 'high' : 'pending' ); ?>"
			data-aicc-layout="pending"
		>
			<?php if ( 'cart' === $context && $this->should_show_debug_marker() ) : ?>
				<!-- Copilt cart hook fired: <?php echo esc_html( $hook ?: 'unknown' ); ?> -->
				<div class="aicc-fbt-debug-note">Copilt cart hook fired: <?php echo esc_html( $hook ?: 'unknown' ); ?></div>
			<?php endif; ?>
			<section id="<?php echo esc_attr( $widget_id ); ?>" class="aicc-fbt <?php echo esc_attr( $layout_class ); ?> <?php echo esc_attr( $context_class ); ?>" aria-label="<?php echo esc_attr( $strings['title'] ); ?>" dir="<?php echo esc_attr( $dir ); ?>" hidden>
				<h2 class="aicc-fbt__title"><?php echo esc_html( $strings['title'] ); ?></h2>
				<p class="aicc-fbt__subtitle"><?php echo esc_html( $strings['subtitle'] ); ?></p>
				<?php
				// Independent-review finding: the horizontally-scrollable rail
				// (assets/css/widget.css, "Horizontal card layout") had no ARIA
				// scroll-region semantics and wasn't reachable by keyboard
				// scrolling directly (only by tabbing card-by-card). role="region"
				// + aria-label (reusing the existing, already-translated title
				// string rather than adding a new one) and tabindex="0" address
				// both without any new translatable string.
				?>
				<div id="<?php echo esc_attr( $products_id ); ?>" class="aicc-fbt__products" aria-live="polite" aria-busy="true" role="region" aria-label="<?php echo esc_attr( $strings['title'] ); ?>" tabindex="0"></div>
				<?php $this->render_brand_signature(); ?>
			</section>
		</div>
		<?php
	}

	// Static part of the widget shell (present from first paint, in the
	// skeleton/loading state as well as the populated state — never rebuilt
	// by widget.js). widget.js re-appends it after the dynamic actions/message
	// rows on each render() so it always stays visually last.
	private function render_brand_signature() {
		// Guideline 10: the visible credit and its accessible label render ONLY through this one decision (an explicit opt-in in the WordPress.org build).
		if ( ! AICC_Settings::credit_opted_in() ) {
			return;
		}

		$label     = __( 'Powered by Copilt', 'copilt-recommendations-for-woocommerce' );
		$brand_url = $this->get_brand_url();
		$tag       = $brand_url ? 'a' : 'span';
		?>
		<div class="aicc-fbt__brand">
			<<?php echo esc_html( tag_escape( $tag ) ); ?> class="aicc-fbt__brand-link"
				<?php if ( $brand_url ) : ?>
					href="<?php echo esc_url( $brand_url ); ?>" target="_blank" rel="noopener noreferrer nofollow"
				<?php endif; ?>
				aria-label="<?php echo esc_attr( $label ); ?>"
			>
				<svg class="aicc-fbt__brand-icon" viewBox="0 0 32 32" width="16" height="16" aria-hidden="true" focusable="false">
					<rect x="14" y="4.5" width="4" height="3" rx="1.5" fill="currentColor" />
					<rect x="6.5" y="9" width="19" height="15" rx="5" fill="none" stroke="currentColor" stroke-width="1.6" />
					<circle cx="12.5" cy="15" r="1.7" fill="currentColor" />
					<circle cx="19.5" cy="15" r="1.7" fill="currentColor" />
					<path d="M12.5 18.8 Q16 21.4 19.5 18.8" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" fill="none" />
				</svg>
				<span class="aicc-fbt__brand-text" aria-hidden="true"><span class="aicc-fbt__brand-prefix"><?php esc_html_e( 'Powered by', 'copilt-recommendations-for-woocommerce' ); ?></span> <span class="aicc-fbt__brand-name"><?php esc_html_e( 'Copilt', 'copilt-recommendations-for-woocommerce' ); ?></span></span>
			</<?php echo esc_html( tag_escape( $tag ) ); ?>>
		</div>
		<?php
	}

	// Uses the plugin's own registered "Plugin URI" header — never invents a URL.
	private function get_brand_url() {
		if ( ! function_exists( 'get_file_data' ) || ! defined( 'AICC_PLUGIN_FILE' ) ) {
			return '';
		}
		$data = get_file_data( AICC_PLUGIN_FILE, array( 'plugin_uri' => 'Plugin URI' ) );
		return ! empty( $data['plugin_uri'] ) ? esc_url_raw( $data['plugin_uri'] ) : '';
	}

	// ─────────────────────────────────────────────────────────────────────────
	// Helpers
	// ─────────────────────────────────────────────────────────────────────────

	private function get_backend_base_url() {
		return AICC_API_Client::get_base_url();
	}

	// First-line throttle for the public FBT relay route -- see the
	// FBT_RATE_LIMIT_* constants above for why this is deliberately only a
	// best-effort optimization, not the authoritative limit. REMOTE_ADDR is
	// whatever the hosting layer/web server sets; unlike the backend's own
	// trusted-proxy-aware extraction, there is no attempt here to unwind
	// X-Forwarded-For, since this check only ever narrows traffic (a false
	// negative just means the authoritative backend limit is reached sooner).
	//
	// Security review B (F-02): now counted by AICC_Public_Guard (atomic
	// increment) instead of a read-then-write transient that lost increments
	// under parallel requests, keyed by the client's coarse network.
	private function is_fbt_request_rate_limited() {
		return AICC_Public_Guard::rate_limited( 'fbt', self::FBT_RATE_LIMIT_MAX, self::FBT_RATE_LIMIT_WINDOW );
	}

	private function get_cart_source_product() {
		if ( ! $this->ensure_cart_loaded() ) {
			return null;
		}

		foreach ( WC()->cart->get_cart() as $cart_item ) {
			$product = wc_get_product( $cart_item['product_id'] ?? 0 );
			if ( $product instanceof WC_Product ) {
				return $product;
			}
		}

		return null;
	}

	private function cart_has_products() {
		return ! empty( $this->get_cart_product_ids() );
	}

	private function get_cart_product_ids() {
		$ids = array();
		if ( ! $this->ensure_cart_loaded() ) {
			return $ids;
		}

		foreach ( WC()->cart->get_cart() as $cart_item ) {
			if ( ! empty( $cart_item['product_id'] ) ) {
				$ids[] = (string) absint( $cart_item['product_id'] );
			}
			if ( ! empty( $cart_item['variation_id'] ) ) {
				$ids[] = (string) absint( $cart_item['variation_id'] );
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	private function ensure_cart_loaded() {
		if ( ! function_exists( 'WC' ) ) {
			return false;
		}

		if ( WC()->cart ) {
			return true;
		}

		if ( function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}

		return (bool) WC()->cart;
	}

	private function debug_cart_hook( $hook ) {
		if ( ! $this->should_show_debug_marker() || ! $this->is_cart_context() ) {
			return;
		}

		printf(
			"\n<!-- Copilt cart hook fired: %s -->\n",
			esc_html( $hook ?: 'unknown' )
		);
	}

	// Server-side debug log for cart placement decisions (WooCommerce > Status > Logs).
	// Gated only by the debug_mode setting — same gate as the JS console logging.
	private function log_cart_debug( $message ) {
		if ( AICC_Settings::get( 'debug_mode' ) !== '1' || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		wc_get_logger()->debug(
			'[widget] cart placement: ' . $message,
			array( 'source' => 'ai-commerce-copilot' )
		);
	}

	// B9.5 Stage 1 Readiness Closure (§5) -- a bounded, closed-set structured
	// event log, deliberately SEPARATE from debug_mode (never depends on it
	// being globally enabled in production; gated on its own
	// operational_logging_enabled option instead). Only the named event
	// types below are ever accepted; anything else is dropped rather than
	// logged as a free-form string, so this method itself cannot become a
	// path for an unbounded/sensitive value to reach the log file.
	const OPERATIONAL_EVENT_NAMES = array(
		'v2_relay_attempted',
		'v2_successful_mode',
		'backend_status_category',
		'schema_rejection',
		'legacy_fallback_used',
		'local_commerce_cta_used',
		'products_removed_locally',
		'add_to_cart_success',
		'add_to_cart_failure',
		'relay_latency',
		// B9.5 Stage 1 Owner-Acceptance & Connection-Budget Closure -- the
		// v2 relay's own bounded 5-second `wp_remote_get()` timeout,
		// distinguished from any other connection failure, so the metrics
		// evaluator's new `timeout_rate` has a real signal to count.
		'relay_timeout',
		// Integration Closure Round §18 -- the local recommendation cache's
		// own served-response event (AICC_Recommendation_Cache, formerly
		// AICC_Semantic_Cache). Was already emitted via log_operational_event()
		// but silently discarded (this allowlist is a closed vocabulary and
		// did not yet contain it) -- a real gap, now closed. Only the
		// bounded `mode` field is ever passed at the call site -- never a
		// product id, generation payload, or customer data.
		'local_recommendation_cache_served',
	);

	// $fields must contain only bounded, non-sensitive values (mode names,
	// counts, booleans, integer milliseconds) -- never a product id, cart
	// content, credential, or raw backend body. Callers are the only thing
	// enforcing that today (there is no generic redaction filter here,
	// mirroring the backend's own explicit-parameter-list approach) --
	// every call site in this file passes a small, hand-picked field list.
	private function log_operational_event( $event_name, array $fields = array() ) {
		if ( ! in_array( $event_name, self::OPERATIONAL_EVENT_NAMES, true ) ) {
			return;
		}
		if ( AICC_Settings::get( 'operational_logging_enabled' ) !== '1' || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		$event = array_merge( array( 'event' => $event_name ), $fields );
		wc_get_logger()->info(
			'[aicc-ops] ' . wp_json_encode( $event ),
			array( 'source' => 'ai-commerce-copilot-ops' )
		);
	}

	// B9.5 Stage 1 Owner-Acceptance & Connection-Budget Closure (§5) --
	// `legacy_fallback_rate` must exclude deliberately-scheduled rollback-
	// verification traffic from its ordinary denominator/numerator while
	// still recording it (§4's rollback success contract needs real widget
	// requests to observe, not a separate code path that could itself drift
	// from production behavior). False by default for every real shopper
	// request -- there is no scheduler here, only a hook a manual or future
	// verification script can set immediately before making its own,
	// otherwise perfectly ordinary, relay request.
	private function is_rollback_verification_probe() {
		return (bool) apply_filters( 'aicc_rollback_verification_probe', false );
	}

	private function should_show_debug_marker() {
		return AICC_Settings::get( 'debug_mode' ) === '1'
			&& is_user_logged_in()
			&& current_user_can( 'manage_options' );
	}

	private function is_widget_rtl() {
		// UX Refinement Program (RTL finding): this previously consulted
		// only the widget's own text-language setting, so a genuinely RTL
		// site (WordPress's own is_rtl(), driven by the site's locale)
		// whose merchant never touched widget_language away from its 'en'
		// default rendered the widget LTR regardless. Direction and widget
		// text language are related but distinct signals -- either one
		// triggers RTL layout now; an explicit widget_language of he/ar
		// still forces RTL even on an otherwise-LTR site (e.g. an
		// English-locale store deliberately serving Hebrew widget copy).
		return is_rtl() || in_array( AICC_Settings::get( 'widget_language', 'en' ), array( 'he', 'ar' ), true );
	}

	private function is_cart_context() {
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			return true;
		}

		if ( function_exists( 'wc_get_page_id' ) && is_page( wc_get_page_id( 'cart' ) ) ) {
			return true;
		}

		return false;
	}

	private function get_widget_strings() {
		$language = AICC_Settings::get( 'widget_language', 'en' );
		$strings  = array(
			'en' => array(
				'title'               => 'Frequently Bought Together',
				'subtitle'            => 'Customers often purchase these products together.',
				// Shown instead of the two above when the recommendations are not all backed by real co-purchases (category matches, merchant pins, cross-sells): the heading never claims more than the evidence.
				'relatedTitle'        => 'You might also like',
				'relatedSubtitle'     => 'Related products from this store.',
				'bundleTotal'         => 'Bundle total',
				'addOne'              => 'Add 1 product to cart',
				'addMany'             => 'Add {count} products to cart',
				'added'               => 'Added to cart',
				'viewCart'            => 'View cart',
				'selectAtLeastOne'    => 'Select at least one product',
				'failedAdd'           => 'Failed to add products to cart',
				'noRecommendations'   => 'No recommendations found',
				'adding'              => 'Adding...',
				'addToCart'           => 'Add to cart',
				// Variable / grouped / external / unavailable products and partial add-to-cart results: the widget
				// never claims more than the cart really holds.
				'chooseOptions'       => 'Choose options',
				'chooseOptionsFor'    => 'Choose options for {name}',
				'viewProduct'         => 'View product',
				'viewProductFor'      => 'View {name}',
				'optionsHint'         => 'Not part of the bundle: choose options on its page',
				'viewHint'            => 'Not part of the bundle: view it on its page',
				'optionsHere'         => 'Choose options in the product form above',
				'unavailable'         => 'Currently unavailable',
				'priceFrom'           => 'From {price}',
				'inCart'              => 'In your cart',
				'addedPartial'        => 'Added {added} of {total} to cart',
				'addedNone'           => 'Nothing was added to your cart',
				'needsOptions'        => '{name} needs options',
				'isUnavailable'       => '{name} is unavailable',
				// B9.5 mode-aware copy (RFC §21.2) -- deliberately distinct
				// per mode so copy never implies more evidence than the
				// Decision Layer actually returned (Mode and Copy Contract).
				'merchandisingTitle'    => 'You might also like',
				'merchandisingSubtitle' => 'Handpicked picks from this store.',
				'discoveryTitle'        => 'Discover more',
				'discoverySubtitle'     => 'New and popular products from this store.',
				'commerceCtaTitle'      => 'Explore more products',
				'commerceCtaSubtitle'   => 'Take a look at everything this store has to offer.',
				'commerceCtaButton'     => 'Browse products',
			),
			'he' => array(
				'title'               => 'נרכשים לעיתים קרובות יחד',
				'subtitle'            => 'לקוחות רוכשים לעיתים קרובות את המוצרים האלה יחד.',
				// Shown instead of the two above when the recommendations are not all backed by real co-purchases (category matches, merchant pins, cross-sells): the heading never claims more than the evidence.
				'relatedTitle'        => 'אולי יעניין אותך גם',
				'relatedSubtitle'     => 'מוצרים קשורים מהחנות הזו.',
				'bundleTotal'         => 'סך הכל בחבילה',
				'addOne'              => 'הוספת מוצר אחד לעגלה',
				'addMany'             => 'הוספת {count} מוצרים לעגלה',
				'added'               => 'נוסף לעגלה',
				'viewCart'            => 'צפייה בעגלה',
				'selectAtLeastOne'    => 'יש לבחור לפחות מוצר אחד',
				'failedAdd'           => 'הוספת המוצרים לעגלה נכשלה',
				'noRecommendations'   => 'לא נמצאו המלצות',
				'adding'              => 'מוסיף...',
				'addToCart'           => 'הוספה לעגלה',
				'chooseOptions'       => 'בחירת אפשרויות',
				'chooseOptionsFor'    => 'בחירת אפשרויות עבור {name}',
				'viewProduct'         => 'לצפייה במוצר',
				'viewProductFor'      => 'לצפייה ב{name}',
				'optionsHint'         => 'לא חלק מהחבילה: יש לבחור אפשרויות בעמוד המוצר',
				'viewHint'            => 'לא חלק מהחבילה: לצפייה בעמוד המוצר',
				'optionsHere'         => 'יש לבחור אפשרויות בטופס המוצר שלמעלה',
				'unavailable'         => 'לא זמין כרגע',
				'priceFrom'           => 'החל מ-{price}',
				'inCart'              => 'בעגלה',
				'addedPartial'        => 'נוספו {added} מתוך {total} לעגלה',
				'addedNone'           => 'לא נוסף דבר לעגלה',
				'needsOptions'        => '{name} דורש בחירת אפשרויות',
				'isUnavailable'       => '{name} אינו זמין',
				'merchandisingTitle'    => 'אולי יעניין אותך גם',
				'merchandisingSubtitle' => 'מוצרים נבחרים מהחנות הזו.',
				'discoveryTitle'        => 'גלו עוד מוצרים',
				'discoverySubtitle'     => 'מוצרים חדשים ופופולריים מהחנות הזו.',
				'commerceCtaTitle'      => 'גלו עוד מוצרים בחנות',
				'commerceCtaSubtitle'   => 'הציצו בכל מה שיש לחנות הזו להציע.',
				'commerceCtaButton'     => 'לכל המוצרים',
			),
			'es' => array(
				'title'               => 'Comprados juntos con frecuencia',
				'subtitle'            => 'Los clientes suelen comprar estos productos juntos.',
				// Shown instead of the two above when the recommendations are not all backed by real co-purchases (category matches, merchant pins, cross-sells): the heading never claims more than the evidence.
				'relatedTitle'        => 'También te puede interesar',
				'relatedSubtitle'     => 'Productos relacionados de esta tienda.',
				'bundleTotal'         => 'Total del paquete',
				'addOne'              => 'Añadir 1 producto al carrito',
				'addMany'             => 'Añadir {count} productos al carrito',
				'added'               => 'Añadido al carrito',
				'viewCart'            => 'Ver carrito',
				'selectAtLeastOne'    => 'Selecciona al menos un producto',
				'failedAdd'           => 'No se pudieron añadir productos al carrito',
				'noRecommendations'   => 'No se encontraron recomendaciones',
				'adding'              => 'Añadiendo...',
				'addToCart'           => 'Añadir al carrito',
				'chooseOptions'       => 'Seleccionar opciones',
				'chooseOptionsFor'    => 'Seleccionar opciones de {name}',
				'viewProduct'         => 'Ver producto',
				'viewProductFor'      => 'Ver {name}',
				'optionsHint'         => 'No forma parte del paquete: elige las opciones en su página',
				'viewHint'            => 'No forma parte del paquete: míralo en su página',
				'optionsHere'         => 'Elige las opciones en el formulario del producto de arriba',
				'unavailable'         => 'No disponible por ahora',
				'priceFrom'           => 'Desde {price}',
				'inCart'              => 'En tu carrito',
				'addedPartial'        => 'Productos añadidos al carrito: {added} de {total}',
				'addedNone'           => 'No se añadió nada al carrito',
				'needsOptions'        => '{name} requiere elegir opciones',
				'isUnavailable'       => '{name} no está disponible',
			),
			'ru' => array(
				'title'               => 'Часто покупают вместе',
				'subtitle'            => 'Покупатели часто приобретают эти товары вместе.',
				// Shown instead of the two above when the recommendations are not all backed by real co-purchases (category matches, merchant pins, cross-sells): the heading never claims more than the evidence.
				'relatedTitle'        => 'Вам также может понравиться',
				'relatedSubtitle'     => 'Рекомендуемые товары этого магазина.',
				'bundleTotal'         => 'Итого за набор',
				'addOne'              => 'Добавить 1 товар в корзину',
				'addMany'             => 'Добавить {count} товаров в корзину',
				'addMany_one'         => 'Добавить {count} товар в корзину',
				'addMany_few'         => 'Добавить {count} товара в корзину',
				'added'               => 'Добавлено в корзину',
				'viewCart'            => 'Перейти в корзину',
				'selectAtLeastOne'    => 'Выберите хотя бы один товар',
				'failedAdd'           => 'Не удалось добавить товары в корзину',
				'noRecommendations'   => 'Рекомендации не найдены',
				'adding'              => 'Добавление...',
				'addToCart'           => 'Добавить в корзину',
				'chooseOptions'       => 'Выбрать опции',
				'chooseOptionsFor'    => 'Выбрать опции: {name}',
				'viewProduct'         => 'Посмотреть товар',
				'viewProductFor'      => 'Посмотреть: {name}',
				'optionsHint'         => 'Не входит в набор: выберите опции на странице товара',
				'viewHint'            => 'Не входит в набор: посмотрите на странице товара',
				'optionsHere'         => 'Выберите опции в форме товара выше',
				'unavailable'         => 'Сейчас недоступен',
				'priceFrom'           => 'от {price}',
				'inCart'              => 'В вашей корзине',
				'addedPartial'        => 'Добавлено в корзину: {added} из {total}',
				'addedNone'           => 'В корзину ничего не добавлено',
				'needsOptions'        => '{name}: нужно выбрать опции',
				'isUnavailable'       => '{name}: товар недоступен',
			),
			'fr' => array(
				'title'               => 'Fréquemment achetés ensemble',
				'subtitle'            => 'Les clients achètent souvent ces produits ensemble.',
				// Shown instead of the two above when the recommendations are not all backed by real co-purchases (category matches, merchant pins, cross-sells): the heading never claims more than the evidence.
				'relatedTitle'        => 'Vous aimerez aussi',
				'relatedSubtitle'     => 'Produits associés de cette boutique.',
				'bundleTotal'         => 'Total du lot',
				'addOne'              => 'Ajouter 1 produit au panier',
				'addMany'             => 'Ajouter {count} produits au panier',
				'added'               => 'Ajouté au panier',
				'viewCart'            => 'Voir le panier',
				'selectAtLeastOne'    => 'Sélectionnez au moins un produit',
				'failedAdd'           => 'Impossible d’ajouter les produits au panier',
				'noRecommendations'   => 'Aucune recommandation trouvée',
				'adding'              => 'Ajout...',
				'addToCart'           => 'Ajouter au panier',
				'chooseOptions'       => 'Choisir les options',
				'chooseOptionsFor'    => 'Choisir les options de {name}',
				'viewProduct'         => 'Voir le produit',
				'viewProductFor'      => 'Voir {name}',
				'optionsHint'         => 'Ne fait pas partie du lot : choisissez les options sur sa page',
				'viewHint'            => 'Ne fait pas partie du lot : consultez-le sur sa page',
				'optionsHere'         => 'Choisissez les options dans le formulaire du produit ci-dessus',
				'unavailable'         => 'Actuellement indisponible',
				'priceFrom'           => 'À partir de {price}',
				'inCart'              => 'Dans votre panier',
				'addedPartial'        => 'Produits ajoutés au panier : {added} sur {total}',
				'addedNone'           => 'Rien n’a été ajouté au panier',
				'needsOptions'        => '{name} : choix des options requis',
				'isUnavailable'       => '{name} : indisponible',
			),
			'ar' => array(
				'title'               => 'يتم شراؤها معًا كثيرًا',
				'subtitle'            => 'غالبًا ما يشتري العملاء هذه المنتجات معًا.',
				// Shown instead of the two above when the recommendations are not all backed by real co-purchases (category matches, merchant pins, cross-sells): the heading never claims more than the evidence.
				'relatedTitle'        => 'قد يعجبك أيضًا',
				'relatedSubtitle'     => 'منتجات ذات صلة من هذا المتجر.',
				'bundleTotal'         => 'إجمالي الحزمة',
				'addOne'              => 'إضافة منتج واحد إلى السلة',
				'addMany'             => 'إضافة {count} منتجات إلى السلة',
				'added'               => 'تمت الإضافة إلى السلة',
				'viewCart'            => 'عرض السلة',
				'selectAtLeastOne'    => 'اختر منتجًا واحدًا على الأقل',
				'failedAdd'           => 'تعذرت إضافة المنتجات إلى السلة',
				'noRecommendations'   => 'لم يتم العثور على توصيات',
				'adding'              => 'جارٍ الإضافة...',
				'addToCart'           => 'أضف إلى السلة',
				'chooseOptions'       => 'اختيار الخيارات',
				'chooseOptionsFor'    => 'اختيار الخيارات: {name}',
				'viewProduct'         => 'عرض المنتج',
				'viewProductFor'      => 'عرض {name}',
				'optionsHint'         => 'ليس جزءًا من الحزمة: اختر الخيارات في صفحة المنتج',
				'viewHint'            => 'ليس جزءًا من الحزمة: اعرضه في صفحة المنتج',
				'optionsHere'         => 'اختر الخيارات من نموذج المنتج أعلاه',
				'unavailable'         => 'غير متوفر حاليًا',
				'priceFrom'           => 'ابتداءً من {price}',
				'inCart'              => 'في سلتك',
				'addedPartial'        => 'تمت إضافة {added} من {total} إلى السلة',
				'addedNone'           => 'لم تتم إضافة أي شيء إلى السلة',
				'needsOptions'        => '{name}: يلزم اختيار الخيارات',
				'isUnavailable'       => '{name}: غير متوفر',
			),
			'de' => array(
				'title'               => 'Häufig zusammen gekauft',
				'subtitle'            => 'Kunden kaufen diese Produkte oft zusammen.',
				// Shown instead of the two above when the recommendations are not all backed by real co-purchases (category matches, merchant pins, cross-sells): the heading never claims more than the evidence.
				'relatedTitle'        => 'Das könnte dir auch gefallen',
				'relatedSubtitle'     => 'Ähnliche Produkte aus diesem Shop.',
				'bundleTotal'         => 'Paketgesamtpreis',
				'addOne'              => '1 Produkt in den Warenkorb legen',
				'addMany'             => '{count} Produkte in den Warenkorb legen',
				'added'               => 'In den Warenkorb gelegt',
				'viewCart'            => 'Warenkorb ansehen',
				'selectAtLeastOne'    => 'Wähle mindestens ein Produkt aus',
				'failedAdd'           => 'Produkte konnten nicht in den Warenkorb gelegt werden',
				'noRecommendations'   => 'Keine Empfehlungen gefunden',
				'adding'              => 'Wird hinzugefügt...',
				'addToCart'           => 'In den Warenkorb',
				'chooseOptions'       => 'Optionen wählen',
				'chooseOptionsFor'    => 'Optionen wählen für {name}',
				'viewProduct'         => 'Produkt ansehen',
				'viewProductFor'      => '{name} ansehen',
				'optionsHint'         => 'Nicht Teil des Pakets: Wähle die Optionen auf der Produktseite',
				'viewHint'            => 'Nicht Teil des Pakets: Sieh es dir auf der Produktseite an',
				'optionsHere'         => 'Wähle die Optionen im Produktformular oben',
				'unavailable'         => 'Derzeit nicht verfügbar',
				'priceFrom'           => 'Ab {price}',
				'inCart'              => 'In deinem Warenkorb',
				'addedPartial'        => 'In den Warenkorb gelegt: {added} von {total}',
				'addedNone'           => 'Es wurde nichts in den Warenkorb gelegt',
				'needsOptions'        => '{name}: Optionen müssen gewählt werden',
				'isUnavailable'       => '{name} ist nicht verfügbar',
			),
		);

		return $strings[ $language ] ?? $strings['en'];
	}
}
