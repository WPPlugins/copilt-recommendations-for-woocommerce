<?php
defined( 'ABSPATH' ) || exit;

/**
 * Product catalog sync.
 *
 * Responsibilities:
 *   - Incremental sync: push a product to the backend whenever it is
 *     created or updated in WooCommerce (fire-and-forget, non-blocking).
 *   - Deletion sync: soft-delete the backend record when a WooCommerce
 *     product post is permanently deleted.
 *   - Manual bulk sync: AJAX handler invoked by the admin "Sync Products"
 *     button; collects all published products and POSTs them in one request.
 *   - Enqueues admin-only JS on the Copilt settings page.
 */
class AICC_Catalog {

	/** @var AICC_Catalog|null The one instance that owns the hooks below (see instance()). */
	private static $instance = null;

	/**
	 * The hook-owning instance, for callers that need the blocking sync / tombstone primitives
	 * (AICC_Returning_Merchant). Never registers the hooks twice: constructing records itself here.
	 */
	public static function instance() {
		return self::$instance ? self::$instance : new self();
	}

	public function __construct() {
		if ( null === self::$instance ) {
			self::$instance = $this;
		}
		// Incremental sync hooks.
		add_action( 'woocommerce_new_product',    array( $this, 'on_product_save' ), 10, 1 );
		add_action( 'woocommerce_update_product', array( $this, 'on_product_save' ), 10, 1 );
		add_action( 'before_delete_post',         array( $this, 'on_product_delete' ), 10, 1 );

		// Event-driven recovery for a store that has not completed its first
		// catalog sync yet (most importantly an EMPTY store waiting for its
		// first product): any product lifecycle event that can change the
		// catalog re-evaluates it, instead of the page re-trying on a timer.
		// Cheap no-op once the first sync has completed.
		add_action( 'woocommerce_new_product',            array( $this, 'on_catalog_event' ), 20, 0 );
		add_action( 'woocommerce_update_product',         array( $this, 'on_catalog_event' ), 20, 0 );
		add_action( 'woocommerce_new_product_variation',  array( $this, 'on_catalog_event' ), 20, 0 );
		add_action( 'woocommerce_update_product_variation', array( $this, 'on_catalog_event' ), 20, 0 );
		add_action( 'transition_post_status',             array( $this, 'on_product_status_transition' ), 20, 3 );
		add_action( 'trashed_post',                       array( $this, 'on_product_post_event' ), 20, 1 );
		add_action( 'untrashed_post',                     array( $this, 'on_product_post_event' ), 20, 1 );
		add_action( AICC_Sync_State::CRON_HOOK,           array( $this, 'reconcile' ) );

		// Admin.
		add_action( 'admin_enqueue_scripts',                  array( $this, 'enqueue_admin_scripts' ) );
		add_action( 'wp_ajax_aicc_sync_products',             array( $this, 'ajax_bulk_sync' ) );
		add_action( 'wp_ajax_aicc_catalog_state',             array( $this, 'ajax_catalog_state' ) );
		add_action( 'wp_ajax_aicc_preview_recommendations',   array( $this, 'ajax_preview_recommendations' ) );
	}

	// -------------------------------------------------------------------------
	// Admin JS
	// -------------------------------------------------------------------------

	public function enqueue_admin_scripts( $hook ) {
		if ( 'toplevel_page_ai-commerce-copilot' !== $hook ) {
			return;
		}

		// R2H fix: WooCommerce core registers 'wc-enhanced-select' (the
		// Select2/SelectWoo-backed searchable-product picker, see
		// woocommerce/assets/js/admin/wc-enhanced-select.js) and localizes
		// its nonces (wc_enhanced_select_params, including
		// search_products_nonce) unconditionally on 'admin_init' -- which
		// always completes before ANY 'admin_enqueue_scripts' callback runs
		// -- so it's safely registered by the time this method fires;
		// enqueuing the already-registered handle here is enough, no new
		// script registration, no re-implementing nonce/localization
		// plumbing WooCommerce already did correctly.
		//
		// 'woocommerce_admin_styles' (the matching Select2 CSS) is
		// different: WooCommerce registers THAT one lazily, inside its own
		// 'admin_enqueue_scripts' callback (WC_Admin_Assets::admin_styles()),
		// not on 'admin_init' -- so whether it's "registered yet" at this
		// exact point depends on hook-execution order between two
		// different plugins' 'admin_enqueue_scripts' callbacks, which
		// WordPress does not guarantee. A wp_style_is(...,'registered')
		// guard here was found (via live rendering -- the picker rendered
		// completely unstyled, not caught by source review) to be racy and
		// silently skip enqueuing whenever this callback happened to run
		// before WooCommerce's own. wp_enqueue_style() doesn't need the
		// handle to be registered yet: it just queues the handle name, and
		// WordPress resolves the actual src/deps at wp_print_styles() time,
		// long after every plugin's admin_enqueue_scripts callback (mine
		// and WooCommerce's, in either order) has already run.
		wp_enqueue_script( 'wc-enhanced-select' );
		wp_enqueue_style( 'woocommerce_admin_styles' );

		wp_enqueue_script(
			'aicc-admin-sync',
			AICC_PLUGIN_URL . 'assets/js/admin-sync.js',
			array( 'jquery', 'wc-enhanced-select' ),
			AICC_VERSION,
			true
		);

		// Production Readiness Closure round (2026-07-30), Workstream E: a
		// real i18n audit found admin-sync.js was 100% hardcoded English
		// with no translation mechanism at all -- every UI string it
		// builds is now server-localized here, matching the exact
		// wp_localize_script()+__() convention already used correctly for
		// Reco (see enqueue_reco_assets() in class-aicc-settings.php).
		wp_localize_script( 'aicc-admin-sync', 'aiccAdmin', array(
			'nonce'   => wp_create_nonce( 'aicc_admin_nonce' ),
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			// CP2A-13 (owner-observed friction, section 8): "connection
			// succeeds -> AICC automatically begins catalog/order
			// synchronization" -- true only the first time a registered
			// store has never synced at all, so this never re-fires sync
			// automatically on every later page load, only the one moment
			// it's actually needed. admin-sync.js triggers the EXACT same
			// click handler a manual click would -- no second code path.
			'autoSync' => AICC_Onboarding::should_auto_sync(),
			// Server truth about the catalog sync (synced | syncing | empty |
			// needs_attention | idle) so a reload always reconstructs it.
			'catalogState' => AICC_Sync_State::catalog_state(),
			'strings' => array(
				'syncing'            => __( 'Syncing…', 'copilt-recommendations-for-woocommerce' ),
				'emptyCatalog'       => __( "No products found yet. Copilt is connected and ready to sync. Add and publish your first product and syncing will continue automatically.", 'copilt-recommendations-for-woocommerce' ),
				'syncBusy'           => __( 'A sync is already running for this store. This page will update when it finishes.', 'copilt-recommendations-for-woocommerce' ),
				'syncNeedsAttention' => __( "Sync needs attention. Copilt couldn't finish syncing after several automatic attempts. Nothing is lost. Use Retry Sync Products when you're ready.", 'copilt-recommendations-for-woocommerce' ),
				'connectingStore'    => __( 'Connecting store…', 'copilt-recommendations-for-woocommerce' ),
				'syncProducts'       => __( 'Sync Products', 'copilt-recommendations-for-woocommerce' ),
				'retrySyncProducts'  => __( 'Retry Sync Products', 'copilt-recommendations-for-woocommerce' ),
				'syncFailedPrefix'   => __( 'Sync failed. Retry.', 'copilt-recommendations-for-woocommerce' ),
				'unknownError'       => __( 'Unknown error.', 'copilt-recommendations-for-woocommerce' ),
				'requestFailed'      => __( 'Request failed. Check your network connection and try again.', 'copilt-recommendations-for-woocommerce' ),
				// Stage 3 fix: bounded, merchant-safe classification of WHY
				// an AJAX request failed (see aiccClassifyAjaxFailure() in
				// admin-sync.js) -- shared by both Product Sync and
				// Recommendation Preview's own .fail() handlers.
				'requestFailedNetwork' => __( 'Could not reach the server. Check your internet connection and try again.', 'copilt-recommendations-for-woocommerce' ),
				'requestFailedSession' => __( 'Your session has expired. Please reload this page and try again.', 'copilt-recommendations-for-woocommerce' ),
				'requestFailedServer'  => __( 'A server error occurred. Please try again in a moment.', 'copilt-recommendations-for-woocommerce' ),
				/* translators: 1: processed count, 2: total count, 3: percent complete, 4: batch number */
				'syncingProgress'    => __( 'Syncing products %1$s / %2$s (%3$s%%) · Batch %4$s', 'copilt-recommendations-for-woocommerce' ),
				/* translators: %s: seconds remaining */
				'aboutRemaining'     => __( '· About %ss remaining', 'copilt-recommendations-for-woocommerce' ),
				/* translators: 1: created count, 2: updated count, 3: failed count, 4: total synced count */
				'syncComplete'       => __( 'Sync complete. Created: %1$s  Updated: %2$s  Failed: %3$s  Total synced: %4$s', 'copilt-recommendations-for-woocommerce' ),
				'chooseProductHint'  => __( 'Choose a product to preview the recommendations that will appear in the widget.', 'copilt-recommendations-for-woocommerce' ),
				'loading'            => __( 'Loading…', 'copilt-recommendations-for-woocommerce' ),
				'preparingPreview'   => __( 'Preparing recommendation preview…', 'copilt-recommendations-for-woocommerce' ),
				'previewRecommendations' => __( 'Preview Recommendations', 'copilt-recommendations-for-woocommerce' ),
				'previewFailedPrefix'    => __( 'Preview failed.', 'copilt-recommendations-for-woocommerce' ),
				'pleaseTryAgain'         => __( 'Please try again.', 'copilt-recommendations-for-woocommerce' ),
				'noRecommendationsYet'   => __( 'No recommendations found yet. As more shoppers place orders, preview results will appear here.', 'copilt-recommendations-for-woocommerce' ),
				'viewProduct'            => __( 'View', 'copilt-recommendations-for-woocommerce' ),
				'product'                => __( 'Product', 'copilt-recommendations-for-woocommerce' ),
				// This vanilla-JS file has no @wordpress/i18n runtime (no
				// build step, matching reco.js's own plain-string
				// convention) to pick a plural form client-side from a
				// single msgid the way _n() does server-side -- singular
				// and plural are localized as two separate, complete
				// strings instead, and the JS picks between them with a
				// plain count === 1 check (same pattern the pre-existing
				// code already used inline for "time"/"times").
				/* translators: %s: number of times bought together (singular) */
				'boughtTogetherOne'      => __( 'Bought together %s time', 'copilt-recommendations-for-woocommerce' ),
				/* translators: %s: number of times bought together (plural) */
				'boughtTogetherMany'     => __( 'Bought together %s times', 'copilt-recommendations-for-woocommerce' ),
				/* translators: %s: number of recommendations returned (singular) */
				'recommendationsReturnedOne'  => __( '%s recommendation returned.', 'copilt-recommendations-for-woocommerce' ),
				/* translators: %s: number of recommendations returned (plural) */
				'recommendationsReturnedMany' => __( '%s recommendations returned.', 'copilt-recommendations-for-woocommerce' ),
				// R2H closure fix: the backend can return up to 50 results
				// (app/routers/recommendations.py's own `Query(10, ge=1,
				// le=50)`) and this Plugin's own PHP clamp allows the same
				// ceiling -- confirmed NOT inherently small, so unbounded
				// mobile page growth is a real, reachable failure mode, not
				// a hypothetical one. `%s`: number of additional results
				// still hidden.
				/* translators: %s: number of additional recommendations not yet shown */
				'showMoreResults'        => __( 'Show %s more', 'copilt-recommendations-for-woocommerce' ),
				// R2H closure addendum: live rule-summary sentence for the
				// Merchant Overrides rule builder (Section J). Verified
				// against the actual ranking-engine semantics
				// (decision_layer.py) before writing these, not guessed --
				// see render_merchant_overrides()'s own comment for the
				// full verification trail. Four distinct templates (one
				// per action) for the common case where a target product
				// IS selected, since "pin"/"exclude"/"prefer"/
				// "deprioritize" don't share one generic verb; one shared,
				// deliberately more conservative template for the "no
				// target" (general) case, since this Plugin has no
				// independently-verified claim about that case's specific
				// mechanics beyond "applies broadly."
				/* translators: 1: source product name, 2: target product name */
				'overrideSummaryPin'          => __( 'When shoppers view %1$s, %2$s will be kept pinned near the top of its recommendations.', 'copilt-recommendations-for-woocommerce' ),
				/* translators: 1: source product name, 2: target product name */
				'overrideSummaryExclude'      => __( 'When shoppers view %1$s, %2$s will never appear in its recommendations.', 'copilt-recommendations-for-woocommerce' ),
				/* translators: 1: source product name, 2: target product name */
				'overrideSummaryPrefer'       => __( 'When shoppers view %1$s, %2$s will get extra priority in its recommendations.', 'copilt-recommendations-for-woocommerce' ),
				// §36 follow-up: this string used to read "will be shown less
				// often" -- the same "implies frequency, not rank" defect the
				// JS-side fallback (assets/js/admin-sync.js) was already
				// corrected for during Stage 3, but this PHP-localized string
				// (the one actually served to the browser via
				// wp_localize_script(), since PHP's __() never returns an
				// empty string, so the JS `||` fallback to its own corrected
				// text never fires) was never updated to match. Fixed here so
				// the two sides agree.
				/* translators: 1: source product name, 2: target product name */
				'overrideSummaryDeprioritize' => __( 'When shoppers view %1$s, %2$s will rank lower in its recommendations when better alternatives exist. It may still appear if there aren’t enough of those.', 'copilt-recommendations-for-woocommerce' ),
				// §36 follow-up: the general-rule (no target product) case
				// used to route through this single, direction-wrong shared
				// string ("apply broadly to %1$s's recommendations", which
				// reads as controlling %1$s's OWN list rather than what it
				// actually does -- makes %1$s itself pinned/excluded/etc. on
				// every OTHER product's list, store-wide). The JS side was
				// already corrected to four per-action templates during
				// Stage 3, but the matching PHP keys were never added, so
				// those corrected templates existed only as untranslatable,
				// hardcoded-English JS fallbacks in every locale. Replaced
				// this orphaned key with the four real, localized keys the
				// JS already looks for.
				/* translators: %1$s: source product name (appears twice in this string) */
				'overrideSummaryGeneralPin'          => __( '%1$s will be pinned near the top of recommendations across your whole store, for any product a shopper views - not just recommendations for %1$s itself.', 'copilt-recommendations-for-woocommerce' ),
				/* translators: %1$s: source product name */
				'overrideSummaryGeneralExclude'      => __( '%1$s will never appear in recommendations anywhere in your store, no matter which product a shopper is viewing.', 'copilt-recommendations-for-woocommerce' ),
				/* translators: %1$s: source product name */
				'overrideSummaryGeneralPrefer'       => __( '%1$s will get extra priority in recommendations across your whole store, for any product a shopper views.', 'copilt-recommendations-for-woocommerce' ),
				/* translators: %1$s: source product name */
				'overrideSummaryGeneralDeprioritize' => __( '%1$s will rank lower in recommendations across your whole store when better alternatives exist. It may still appear if there aren’t enough of those.', 'copilt-recommendations-for-woocommerce' ),
				'overrideActionPin'           => __( 'Pin', 'copilt-recommendations-for-woocommerce' ),
				'overrideActionExclude'       => __( 'Exclude', 'copilt-recommendations-for-woocommerce' ),
				'overrideActionPrefer'        => __( 'Prefer', 'copilt-recommendations-for-woocommerce' ),
				'overrideActionDeprioritize'  => __( 'Deprioritize', 'copilt-recommendations-for-woocommerce' ),
				// R2I redesign: Recommendation Strategy's live summary
				// sentence falls back to this ONLY when the current
				// k_fbt/k_category values don't match any known preset
				// (a merchant manually edited Advanced Settings) -- the
				// matched-preset case instead reads its own already-
				// translated 'summary' string straight from the
				// server-rendered radio's own data-summary attribute
				// (see scoring_config_presets() in class-aicc-settings.php),
				// so this is the one Scoring Config summary string that
				// genuinely has no PHP-side context to read from.
				'scoringSummaryCustom'        => __( 'Your current settings are a custom mix of purchase-pattern and category-relationship weighting.', 'copilt-recommendations-for-woocommerce' ),
				// Stage 1B-R2K Phase D: Product Analytics CSV export button
				// label while the (native, non-AJAX) GET form submit is in
				// flight (see admin-sync.js).
				//
				// Stage 1B-R2L (K1/K7 review findings, IMPORTANT): a native
				// form submit gives the page no JS completion callback, so
				// this used to just re-enable the button unconditionally
				// after a fixed 65s -- a real, honest, sub-second export
				// left the button reading "Exporting…" for over a minute
				// with zero completion feedback. admin-sync.js now polls a
				// short-lived cookie the PHP side sets the moment the CSV
				// response is actually received (a standard download-
				// completion-detection technique for non-AJAX file
				// downloads), so this string is shown as soon as that's
				// detected -- the 65s figure is now only the safety-net
				// ceiling for the rare case the cookie is never seen.
				'exporting'                   => __( 'Exporting…', 'copilt-recommendations-for-woocommerce' ),
				'exportProductData'           => __( 'Export product data', 'copilt-recommendations-for-woocommerce' ),
				'exportReady'                 => __( 'Export ready: check your downloads', 'copilt-recommendations-for-woocommerce' ),
			),
		) );
	}

	// -------------------------------------------------------------------------
	// Incremental sync
	// -------------------------------------------------------------------------

	/**
	 * THE commercial boundary for merchant catalog data.
	 *
	 * Backend technical registration answers "WHO is this store" and may
	 * happen before any purchase; commercial entitlement answers "IS this
	 * store entitled" (see AICC_License_Client's class docblock). Product/
	 * catalog data may reach the Backend only when BOTH hold, and the
	 * entitlement half is exactly the established predicate
	 * AICC_License_Client::has_commercial_connection() -- never a weaker
	 * copy of it. A registered-but-unlicensed store stays commercially
	 * dormant: every product edit remains local to WooCommerce.
	 *
	 * Applied at every event handler (so no payload is even built) AND at
	 * send_to_backend() itself, the single choke point every catalog write
	 * passes through, so no current or future trigger can bypass it.
	 */
	public static function catalog_writes_allowed() {
		return AICC_Commercial_Gate::merchant_data_writes_allowed();
	}

	public function on_product_save( $product_id ) {
		if ( ! self::catalog_writes_allowed() ) {
			return;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$payload = $this->build_product_payload( $product );
		$this->send_to_backend( 'POST', '/v1/catalog/products/sync', $payload );
	}

	public function on_product_delete( $post_id ) {
		if ( get_post_type( $post_id ) !== 'product' ) {
			return;
		}

		if ( ! self::catalog_writes_allowed() ) {
			return;
		}

		$path = '/v1/catalog/products/' . rawurlencode( (string) $post_id )
			. '?store_id=' . rawurlencode( AICC_API_Client::get_store_id() );

		$this->send_to_backend( 'DELETE', $path );
	}

	/**
	 * Blocking soft-delete of one product in the Backend (the same call on_product_delete() makes,
	 * but the caller learns the outcome). Passes through the commercial gate like every catalog write.
	 *
	 * @return array{ ok: bool, code: int, body: string }
	 */
	public function send_tombstone( $product_id ) {
		$path = '/v1/catalog/products/' . rawurlencode( (string) (int) $product_id )
			. '?store_id=' . rawurlencode( AICC_API_Client::get_store_id() );
		return $this->send_to_backend( 'DELETE', $path, null, true );
	}

	// -------------------------------------------------------------------------
	// Manual bulk sync (AJAX)
	// -------------------------------------------------------------------------

	public function ajax_bulk_sync() {
		check_ajax_referer( 'aicc_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Insufficient permissions.' );
		}

		$page     = max( 1, absint( $_POST['page'] ?? 1 ) );
		$per_page = max( 1, min( 100, absint( $_POST['per_page'] ?? 50 ) ) );
		// 'auto' = the page triggered this by itself (connection just
		// succeeded); the server may suppress it. 'manual' = the merchant
		// clicked Sync/Retry; never suppressed.
		$mode  = ( isset( $_POST['mode'] ) && 'auto' === $_POST['mode'] ) ? 'auto' : 'manual';
		$lease = isset( $_POST['lease'] ) ? sanitize_text_field( wp_unslash( $_POST['lease'] ) ) : '';

		$result = $this->run_sync_page( $page, $per_page, $mode, $lease );

		switch ( $result['status'] ) {
			case 'ok':
				wp_send_json_success( array_merge( $result['data'], array( 'lease' => $result['lease'] ?? '' ) ) );
				break;
			case 'empty':
				// A legitimate merchant state, NOT a failure: the driver
				// shows a stable waiting message and does not retry.
				wp_send_json_success( array(
					'created'        => 0,
					'updated'        => 0,
					'failed'         => 0,
					'total'          => 0,
					'total_products' => 0,
					'page'           => $page,
					'per_page'       => $per_page,
					'done'           => true,
					'empty_catalog'  => true,
				) );
				break;
			default:
				wp_send_json_error( array(
					'code'            => $result['code'] ?? $result['status'],
					'message'         => $result['message'] ?? '',
					'needs_attention' => AICC_Sync_State::is_needs_attention(),
				) );
		}
	}

	/**
	 * The one bulk-sync implementation, shared by the admin AJAX driver and
	 * the background reconciliation. Never sends JSON itself.
	 *
	 * @param int    $page
	 * @param int    $per_page
	 * @param string $mode  'auto' | 'manual'
	 * @param string $lease Lease token from the first page (continuation batches).
	 * @return array status: ok | empty | error | busy | suppressed | not_connected
	 */
	public function run_sync_page( $page, $per_page, $mode = 'manual', $lease = '' ) {
		// CP2A-16 (owner-identified gating defect): this endpoint's only
		// previous precondition was a successful Backend registration --
		// which answers "WHO is this store," not "IS this store entitled"
		// (see AICC_License_Client's own class docblock). Checked
		// explicitly here, server-side, regardless of how the request
		// arrived (auto-trigger, a real click, cron, or a direct call),
		// mirroring AICC_Onboarding::should_auto_sync()'s predicate.
		if ( ! class_exists( 'AICC_License_Client' ) || ! AICC_License_Client::has_commercial_connection() ) {
			return array( 'status' => 'not_connected', 'code' => 'not_connected', 'message' => __( 'Connect your Copilt account before syncing products.', 'copilt-recommendations-for-woocommerce' ) );
		}

		// Concurrency: one bulk sync per store. The first page takes the
		// lease; continuation pages must present it. A second tab, a
		// reload mid-sync, cron, or a product hook racing an active sync
		// gets 'busy' and does nothing.
		$holding = false;
		if ( $page <= 1 && '' === $lease ) {
			// Automatic starts are subject to the stable-state / backoff
			// rules; a merchant's explicit click never is.
			if ( 'auto' === $mode && ! AICC_Sync_State::auto_sync_allowed() ) {
				return array( 'status' => 'suppressed', 'code' => 'suppressed', 'message' => '' );
			}
			$lease = AICC_Sync_State::acquire_lease();
			if ( false === $lease ) {
				return array( 'status' => 'busy', 'code' => 'busy', 'message' => __( 'A sync is already running for this store.', 'copilt-recommendations-for-woocommerce' ) );
			}
			$holding = true;
		} elseif ( ! AICC_Sync_State::renew_lease( $lease ) ) {
			return array( 'status' => 'busy', 'code' => 'busy', 'message' => __( 'A sync is already running for this store.', 'copilt-recommendations-for-woocommerce' ) );
		} else {
			$holding = true;
		}

		// Preflight: Sync Products must always confirm the store is
		// registered before sending product data — this is what prevents the
		// "store_id is not registered" 403 from ever being the merchant's
		// first-install experience. Cheap on repeat clicks: throttled
		// internally, only hits the network when actually needed.
		$registration = AICC_API_Client::ensure_store_registered();
		if ( ! $registration['ok'] ) {
			AICC_Sync_State::record_failure( 'registration' );
			AICC_Sync_State::release_lease( $lease );
			return array( 'status' => 'error', 'code' => 'registration', 'message' => 'Could not connect to Copilt. Please retry in a moment.' );
		}

		$store_id = $registration['store_id'];

		$total    = $this->count_products();
		$products = $this->collect_products_batch( $page, $per_page );

		if ( empty( $products ) ) {
			if ( $page <= 1 && 0 === $total ) {
				// EMPTY CATALOG: a legitimate merchant state, deliberately
				// distinct from every error class. Recorded as a stable
				// waiting state; left only when a product lifecycle event
				// reports the catalog changed.
				AICC_Sync_State::record_empty();
			}
			AICC_Sync_State::release_lease( $lease );
			if ( $page <= 1 && 0 === $total ) {
				return array( 'status' => 'empty' );
			}
			return array( 'status' => 'ok', 'lease' => '', 'data' => array(
				'created' => 0, 'updated' => 0, 'failed' => 0, 'total' => 0,
				'total_products' => $total, 'page' => $page, 'per_page' => $per_page, 'done' => true,
			) );
		}

		$payload = array(
			'store_id' => $store_id,
			'products' => $products,
		);

		$result = $this->send_to_backend( 'POST', '/v1/catalog/products/bulk-sync', $payload, true );

		// Backend recovery: only when the response specifically identifies
		// the credential as invalid/unrecognized (e.g. the backend database
		// was reset since the last successful registration) — one
		// re-registration attempt, one retry, never more.
		if ( ! $result['ok'] && AICC_API_Client::is_recoverable_via_reregistration( $result['code'], $result['body'] ) ) {
			$recovery = AICC_API_Client::ensure_store_registered( true );
			if ( $recovery['ok'] ) {
				$payload['store_id'] = $recovery['store_id'];
				$result              = $this->send_to_backend( 'POST', '/v1/catalog/products/bulk-sync', $payload, true );
			}
		}

		if ( ! $result['ok'] && ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			// The entitlement lapsed DURING this sync (the commercial gate
			// refused the write). That is not a Backend failure: it must not
			// be counted toward a false "needs attention", it just stops.
			AICC_Sync_State::release_lease( $lease );
			return array( 'status' => 'not_connected', 'code' => 'not_connected', 'message' => __( 'Connect your Copilt account before syncing products.', 'copilt-recommendations-for-woocommerce' ) );
		}

		if ( ! $result['ok'] ) {
			if ( AICC_Settings::get( 'debug_mode' ) === '1' && function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->debug(
					sprintf( '[catalog] bulk-sync failed: HTTP %d: %s', $result['code'], $result['body'] ),
					array( 'source' => 'ai-commerce-copilot' )
				);
			}
			// Classified so the failure is observable, and counted so the
			// retries are bounded (see AICC_Sync_State).
			$class = ( 0 === (int) $result['code'] ) ? 'network' : ( (int) $result['code'] >= 500 ? 'backend_error' : 'rejected' );
			AICC_Sync_State::record_failure( $class );
			AICC_Sync_State::release_lease( $lease );
			return array( 'status' => 'error', 'code' => $class, 'message' => 'Product sync failed. Please retry, then check Debug Mode logs for details.' );
		}

		$data = json_decode( $result['body'], true );
		// Contract (app/schemas.py BulkSyncResponse): {created, updated,
		// failed, total} -- all integers. Anything else is malformed, and a
		// malformed "success" must never be recorded as a sync.
		if ( ! is_array( $data ) || ! isset( $data['created'], $data['updated'], $data['failed'] ) ) {
			AICC_Sync_State::record_failure( 'malformed' );
			AICC_Sync_State::release_lease( $lease );
			return array( 'status' => 'error', 'code' => 'malformed', 'message' => 'Product sync failed. Please retry, then check Debug Mode logs for details.' );
		}
		$stored = (int) $data['created'] + (int) $data['updated'];
		if ( 0 === $stored ) {
			// 2xx, but nothing was stored (every product rejected): not a
			// sync. Counted as a failure so it can neither fake readiness
			// nor loop.
			AICC_Sync_State::record_failure( 'rejected' );
			AICC_Sync_State::release_lease( $lease );
			return array( 'status' => 'error', 'code' => 'rejected', 'message' => 'Product sync failed. Please retry, then check Debug Mode logs for details.' );
		}

		$processed = min( $total, $page * $per_page );
		$done      = $processed >= $total;

		// Onboarding: this is a CONFIRMED (blocking response, HTTP 2xx) sync
		// result that stored products, not an assumption — the correct
		// moment to record "Sync Products" as done. Fires on the first
		// successful batch, not just the last page, so an interrupted
		// multi-page sync still leaves accurate progress behind.
		// Launch fix (fresh-merchant review S2): the count recorded is the CUMULATIVE number of products synchronized in this run (every
		// earlier page plus what this page stored), not this batch alone. Recording the batch size left a 150-product catalog showing
		// "50 of 150 products synchronized" after everything had synced. Earlier pages are assumed stored in full (a page that stored
		// fewer is rare and only makes the figure slightly high for a moment); the figure never exceeds the catalog size.
		$already = ( $page > 1 ) ? min( $total, ( $page - 1 ) * $per_page ) : 0;
		AICC_Onboarding::mark_catalog_synced( min( $total, $already + $stored ) );
		AICC_Sync_State::record_success();

		// CP2A-14 (owner-observed defect): "After payment confirmed ->
		// store connected -> sync completed, AICC should automatically
		// perform a safe technical storefront verification". Cheap/safe to
		// call unconditionally (short-circuits instantly once verified).
		if ( $done ) {
			AICC_Onboarding::maybe_run_technical_verification();
			AICC_Sync_State::release_lease( $lease );
			// The catalog is now in AICC. Importing past orders is an explicit
			// merchant opt-in (dashboard onboarding card / Store Operations):
			// finishing a catalog sync NEVER starts it. The only thing done here
			// is resuming a run that an entitlement lapse paused for a store that
			// already opted in.
			AICC_Historical_Backfill::maybe_resume_after_lapse();
		}

		return array(
			'status' => 'ok',
			'lease'  => $done ? '' : $lease,
			'data'   => array_merge(
				array(
					'created' => 0,
					'updated' => 0,
					'failed'  => 0,
					'total'   => count( $products ),
				),
				$data,
				array(
					'total_products' => $total,
					'processed'      => $processed,
					'page'           => $page,
					'per_page'       => $per_page,
					'done'           => $done,
				)
			),
		);
	}

	// -------------------------------------------------------------------------
	// Event-driven recovery + background reconciliation
	// -------------------------------------------------------------------------

	public function on_product_status_transition( $new_status, $old_status, $post ) {
		if ( $post instanceof WP_Post && 'product' === $post->post_type && $new_status !== $old_status ) {
			$this->on_catalog_event();
		}
	}

	public function on_product_post_event( $post_id ) {
		if ( 'product' === get_post_type( $post_id ) ) {
			$this->on_catalog_event();
		}
	}

	/**
	 * A product lifecycle event that can change the catalog. Only relevant
	 * until the FIRST successful sync (afterwards the incremental hooks
	 * above keep the Backend current). Clears the empty state and schedules
	 * ONE deduplicated background reconciliation -- no Save, no refresh, no
	 * manual Sync on the recovery path, and no polling timer.
	 */
	public function on_catalog_event() {
		if ( ! class_exists( 'AICC_Onboarding' ) || AICC_Onboarding::has_synced_catalog() ) {
			return;
		}
		if ( ! class_exists( 'AICC_License_Client' ) || ! AICC_License_Client::has_commercial_connection() || ! AICC_API_Client::is_registered() ) {
			return;
		}
		AICC_Sync_State::catalog_changed();
		if ( AICC_Sync_State::is_needs_attention() ) {
			return; // Stable: only the merchant's explicit Retry leaves it.
		}
		$this->schedule_reconcile( 15 );
	}

	private function schedule_reconcile( $delay ) {
		if ( ! wp_next_scheduled( AICC_Sync_State::CRON_HOOK ) ) {
			wp_schedule_single_event( AICC_Sync_State::now() + (int) $delay, AICC_Sync_State::CRON_HOOK );
		}
	}

	/**
	 * Background first-sync, run from wp-cron. Obeys exactly the same rules
	 * as the page-driven path (state, backoff, lease) -- it is another
	 * trigger, never a second, unbounded retry mechanism.
	 */
	public function reconcile() {
		if ( ! class_exists( 'AICC_License_Client' ) || ! AICC_License_Client::has_commercial_connection() || ! AICC_API_Client::is_registered() ) {
			return;
		}
		if ( AICC_Onboarding::has_synced_catalog() || AICC_Sync_State::is_empty() || AICC_Sync_State::is_needs_attention() ) {
			// Stable states: no further automatic work. Drop any event an
			// earlier failure scheduled so nothing is left pending.
			if ( AICC_Sync_State::is_needs_attention() ) {
				wp_clear_scheduled_hook( AICC_Sync_State::CRON_HOOK );
			}
			return;
		}
		if ( ! AICC_Sync_State::auto_sync_allowed() ) {
			// Inside a backoff window: try again exactly when it ends. An
			// active lease means a sync is already running -- nothing to do.
			$next = AICC_Sync_State::next_allowed_at();
			if ( $next > AICC_Sync_State::now() && ! AICC_Sync_State::lease_active() ) {
				$this->schedule_reconcile( $next - AICC_Sync_State::now() );
			}
			return;
		}

		$lease = AICC_Sync_State::acquire_lease();
		if ( false === $lease ) {
			return;
		}
		@set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- cron context, bounded by the page cap below; set_time_limit() is disabled on some hosts and warns there.

		$page = 1;
		$max  = 200; // 10,000 products per run; a hard ceiling, not a loop.
		while ( $page <= $max ) {
			$r = $this->run_sync_page( $page, 50, 'auto', $lease );
			if ( 'ok' !== $r['status'] ) {
				break;
			}
			if ( ! empty( $r['data']['done'] ) ) {
				return; // run_sync_page released the lease.
			}
			$page++;
		}
		AICC_Sync_State::release_lease( $lease );

		// A failed run: retry once the backoff elapses -- but only while
		// retries remain (needs_attention schedules nothing).
		if ( AICC_Sync_State::is_needs_attention() ) {
			wp_clear_scheduled_hook( AICC_Sync_State::CRON_HOOK );
		} elseif ( ! AICC_Sync_State::is_empty() && ! AICC_Onboarding::has_synced_catalog() ) {
			$next = AICC_Sync_State::next_allowed_at();
			$this->schedule_reconcile( max( 30, $next - AICC_Sync_State::now() ) );
		}
	}

	/**
	 * Local-only, cheap (no Backend call): lets an open Dashboard tab notice
	 * that the catalog state changed (e.g. the background sync finished
	 * after the merchant published a product) without a manual refresh.
	 */
	public function ajax_catalog_state() {
		check_ajax_referer( 'aicc_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Insufficient permissions.' );
		}
		wp_send_json_success( array( 'state' => AICC_Sync_State::catalog_state() ) );
	}

	// -------------------------------------------------------------------------
	// Recommendations preview (AJAX)
	// -------------------------------------------------------------------------

	// Stage 3 (Merchant Overrides Shopper Enforcement) -- Preview Parity:
	// this used to hardcode a direct call to the legacy
	// `/v1/recommendations/frequently-bought-together` endpoint,
	// unconditionally, regardless of whether the store's v2 engine
	// (where Merchant Overrides are actually enforced) was active. That
	// meant Preview could never show a Pin/Exclude/Prefer/Deprioritize
	// effect even after real shopper enforcement went live for a store --
	// silently misrepresenting "what shoppers will see." Now calls
	// AICC_Widget::resolve_recommendations_response() -- the exact same
	// v2-first-with-legacy-fallback cascade a real Widget request uses --
	// so Preview and the real Widget can never structurally drift apart.
	// No direct backend HTTP call remains in this method; the shared
	// dispatcher owns that entirely.
	public function ajax_preview_recommendations() {
		check_ajax_referer( 'aicc_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Insufficient permissions.' );
		}

		$product_id = sanitize_text_field( wp_unslash( $_POST['product_id'] ?? '' ) );
		$limit      = max( 1, min( 50, absint( wp_unslash( $_POST['limit'] ?? 10 ) ) ) );

		if ( empty( $product_id ) || ! ctype_digit( $product_id ) ) {
			wp_send_json_error( 'No product selected.' );
		}
		if ( ! AICC_API_Client::is_registered() ) {
			wp_send_json_error( 'Connect your store before previewing recommendations.' );
		}
		// Production 9: recommendations are a commercial feature. Without this a lapsed store could preview from the local cache (no Backend request at all) or from the Backend itself.
		if ( ! AICC_Commercial_Gate::merchant_data_reads_allowed() ) {
			wp_send_json_error( 'Connect your Copilt account first. Nothing is sent to Copilt until your plan is active.' );
		}

		$base_url = $this->get_backend_base_url();
		if ( empty( $base_url ) ) {
			wp_send_json_error( 'API Endpoint is not configured in Copilt settings.' );
		}

		$widget = new AICC_Widget();
		// Preview simulates the ordinary product-page placement (the
		// common case a merchant wants to check) with an empty cart --
		// there is no real shopper cart to exclude from here.
		$result = $widget->resolve_recommendations_response( (int) $product_id, $limit, 'product_page', array() );

		// resolve_recommendations_response() returns either an
		// {engine, mode, reason, products} array (v2 / local-cta outcome)
		// or a BARE products array (legacy-success outcome) -- the exact
		// same polymorphic shape the Widget's own REST relay
		// (relay_get_recommendations()) already disambiguates via
		// `isset($result['engine'])`, reused identically here rather than
		// re-invented.
		$products = isset( $result['engine'] ) ? $result['products'] : $result;

		if ( AICC_Settings::get( 'debug_mode' ) === '1' ) {
			wc_get_logger()->debug(
				sprintf(
					'[recommendations preview] engine=%s mode=%s product_count=%d',
					isset( $result['engine'] ) ? $result['engine'] : 'legacy',
					isset( $result['mode'] ) ? $result['mode'] : 'n/a',
					is_array( $products ) ? count( $products ) : 0
				),
				array( 'source' => 'ai-commerce-copilot' )
			);
		}

		// Onboarding: a confirmed, valid response — regardless of whether
		// any recommendations were returned — proves the merchant has used
		// the preview tool at least once.
		AICC_Onboarding::mark_preview_used();

		wp_send_json_success( $products );
	}

	// -------------------------------------------------------------------------
	// Product collection (used by bulk sync)
	// -------------------------------------------------------------------------

	private function collect_all_products() {
		$collected = array();
		$page      = 1;
		$per_page  = 100;

		do {
			$batch = wc_get_products( array(
				'status'  => 'publish',
				'limit'   => $per_page,
				'page'    => $page,
				'orderby' => 'ID', // A unique, stable key: the default (post_date alone) ties for bulk-created products and skips/duplicates rows between pages.
				'order'   => 'ASC',
				'return'  => 'objects',
			) );

			foreach ( $batch as $product ) {
				$collected[] = $this->build_product_payload( $product, false );
			}

			$page++;
		} while ( count( $batch ) === $per_page );

		return array_filter( $collected ); // remove any nulls
	}

	/**
	 * Recommendation Engine v2 (B6.5): statuses the bulk "Sync Products"
	 * resync must cover. NOT just 'publish' -- draft/private/pending
	 * products must reach the backend too, so B7's hard-eligibility filter
	 * can reject them using authoritative synced facts rather than treating
	 * them as unknown. This does not make them recommendable: a product's
	 * own `status` field, synced as part of the payload, is exactly what
	 * lets B7 reject non-publish products; syncing the row is what makes
	 * that rejection possible, not what confers eligibility.
	 *
	 * Deliberately excludes `trash`: a trashed/deleted product is governed
	 * by the existing, separate deletion contract (`on_product_delete()` /
	 * `before_delete_post`, soft-deleting the backend row), not by this
	 * resync path. Also excludes `future` and `auto-draft`: WooCommerce's
	 * own default `WC_Product_Query` status list (see
	 * `WC_Product_Query::$default_args`, this install's real source) is
	 * exactly `array( 'draft', 'pending', 'private', 'publish' )` --
	 * matching that native default rather than inventing a custom list.
	 */
	private const ELIGIBILITY_RESYNC_STATUSES = array( 'publish', 'draft', 'private', 'pending' );

	private function collect_products_batch( $page, $per_page ) {
		$products = wc_get_products( array(
			'status'  => self::ELIGIBILITY_RESYNC_STATUSES,
			'limit'   => $per_page,
			'page'    => $page,
			'orderby' => 'ID', // Unique and stable across pages (post_date alone ties for bulk-created products: rows were skipped and sent twice).
			'order'   => 'ASC',
			'return'  => 'objects',
		) );

		$collected = array();
		foreach ( $products as $product ) {
			$collected[] = $this->build_product_payload( $product, false );
		}

		return array_filter( $collected );
	}

	private function count_products() {
		$result = wc_get_products( array(
			'status'   => self::ELIGIBILITY_RESYNC_STATUSES,
			'limit'    => 1,
			'page'     => 1,
			'return'   => 'ids',
			'paginate' => true,
		) );

		if ( is_object( $result ) && isset( $result->total ) ) {
			return (int) $result->total;
		}

		return 0;
	}

	// -------------------------------------------------------------------------
	// Payload builder
	// -------------------------------------------------------------------------

	/**
	 * @param WC_Product $product
	 * @param bool       $include_store_id  True for single-sync; false for bulk-sync
	 *                                       (store_id lives at the top level of the bulk payload).
	 * @return array
	 */
	private function build_product_payload( WC_Product $product, $include_store_id = true ) {
		$image_url = '';
		$image_id  = $product->get_image_id();
		if ( $image_id ) {
			$image_url = (string) wp_get_attachment_url( $image_id );
		}

		$categories = array();
		$terms      = wp_get_post_terms( $product->get_id(), 'product_cat' );
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$categories[] = array(
					'external_id' => (string) $term->term_id,
					'name'        => $term->name,
					'slug'        => $term->slug,
				);
			}
		}

		$regular_price_raw = $product->get_regular_price();
		$sale_price_raw    = $product->get_sale_price();

		// Recommendation Engine v2 (B6.5 round 2, fixed after live LocalWP
		// testing surfaced a real defect): WooCommerce's own
		// is_purchasable()/is_visible_core() deliberately return true for a
		// draft/private/pending product when the CURRENT user can edit_post
		// on it (confirmed against this install's real source in
		// abstract-wc-product.php -- it lets an editor preview their own
		// unpublished product). Every real call site that reaches this
		// method runs as an authenticated merchant/admin -- the incremental
		// save hook fires while the merchant who just edited the product is
		// logged in, and the bulk "Sync Products" action requires
		// manage_woocommerce, which implies edit_post -- so without this
		// guard, these two fields would ALWAYS evaluate true for exactly the
		// non-published population Part 2's widened resync exists to catch,
		// silently reintroducing the "optimistic default" this whole phase
		// exists to prevent. B7's question is "would a real, unauthenticated
		// shopper see this as purchasable/visible," not "can the person who
		// just saved it edit it" -- so both calls are evaluated with
		// edit_post denied for this exact product id, via a narrowly-scoped
		// map_meta_cap filter (removed immediately after), rather than
		// swapping the global current user (which would fire
		// 'set_current_user' and could have unpredictable side effects on
		// whatever other plugins are active on a given merchant's site).
		// backorders_allowed() has no such capability dependence (confirmed
		// against its real source below) and needs no guard.
		$deny_edit_post_for_this_product = function ( $caps, $cap, $user_id, $args ) use ( $product ) {
			if ( 'edit_post' === $cap && isset( $args[0] ) && (int) $args[0] === $product->get_id() ) {
				return array( 'do_not_allow' );
			}
			return $caps;
		};
		add_filter( 'map_meta_cap', $deny_edit_post_for_this_product, 999, 4 );
		$is_purchasable = $product->is_purchasable();
		$is_visible     = $product->is_visible();
		remove_filter( 'map_meta_cap', $deny_edit_post_for_this_product, 999 );

		$payload = array(
			'external_id'          => (string) $product->get_id(),
			'name'                 => $product->get_name(),
			'slug'                 => $product->get_slug(),
			'price'                => '' !== $product->get_price() ? (float) $product->get_price() : null,
			'regular_price'        => '' !== $regular_price_raw ? (float) $regular_price_raw : null,
			'sale_price'           => '' !== $sale_price_raw    ? (float) $sale_price_raw    : null,
			'sku'                  => (string) $product->get_sku(),
			'stock_status'         => $product->get_stock_status(),
			'image_url'            => $image_url,
			'permalink'            => (string) get_permalink( $product->get_id() ),
			'categories'           => $categories,
			// Recommendation Engine v2 (B6): native WooCommerce cross-sell/upsell
			// relationships, never read by this plugin before this phase.
			// get_cross_sell_ids()/get_upsell_ids() always return an array (never
			// null) -- an empty array here means "merchant configured none," which
			// the backend must be able to tell apart from "this field is absent"
			// (an older plugin version). Cast to string: the backend's own id
			// space for these is WooCommerce's post-id-as-string, matching
			// external_id's own type.
			'cross_sell_ids'       => array_map( 'strval', $product->get_cross_sell_ids() ),
			'upsell_ids'           => array_map( 'strval', $product->get_upsell_ids() ),
			'translation_group_id' => $this->resolve_translation_group_id( $product->get_id() ),
			// Recommendation Engine v2 (B6.5): raw WooCommerce policy/status
			// fields -- diagnostics and future policy, not themselves the
			// eligibility answer (see is_purchasable/is_visible/
			// backorders_allowed below for that). backorders is deliberately
			// the raw no/notify/yes string, not collapsed to a boolean -- see
			// the B6.5 note in models.py for why 'notify' vs 'yes' is
			// preserved.
			'status'               => $product->get_status(),
			'catalog_visibility'   => $product->get_catalog_visibility(),
			'backorders'           => $product->get_backorders(),
			'manage_stock'         => $product->get_manage_stock(),
			// Recommendation Engine v2 (B6.5 round 2): synchronized evaluated
			// eligibility snapshots -- the authoritative booleans B7's
			// eligibility validator actually consumes. Each is WooCommerce's
			// own already-filtered result (folds in status, catalog
			// visibility, the store-level woocommerce_hide_out_of_stock_items
			// / woocommerce_manage_stock options, and any third-party filter
			// hooks a store may have active) -- deliberately NOT
			// reimplemented from the raw fields above in Python, which would
			// silently diverge from a store's real, currently-filtered
			// behavior the moment such a hook or option exists.
			'is_purchasable'       => $is_purchasable,
			'is_visible'           => $is_visible,
			'backorders_allowed'   => $product->backorders_allowed(),
		);

		if ( $include_store_id ) {
			$payload['store_id'] = AICC_API_Client::get_store_id();
		}

		return $payload;
	}

	/**
	 * Recommendation Engine v2 (B6, RFC §12.4): auto-resolve a translation-
	 * group identifier from whichever multilingual plugin's own native API is
	 * actually active -- never inferred from title/SKU matching here (that
	 * remains the backend's own same-SKU fallback for stores with neither
	 * plugin active, RFC §12.4's "explicit, honestly-scoped last resort").
	 *
	 * WPML: `wpml_element_trid` is the documented filter for "the translation
	 * group id (trid) this post belongs to" -- an integer, prefixed here so it
	 * can never collide with Polylang's own id space if a site somehow had
	 * remnants of both.
	 *
	 * Polylang has no equivalent single "group id" concept -- its own native
	 * API (`pll_get_post_translations()`) returns every translation's post id
	 * keyed by language. The lowest post id among them is used as a stable,
	 * deterministic representative for the whole group (the same value
	 * regardless of which translation triggers the sync).
	 *
	 * Returns null when neither plugin is active/detected, or the product has
	 * no translation-group membership yet -- the backend treats null as "no
	 * grouping known," never as an error.
	 */
	private function resolve_translation_group_id( $product_id ) {
		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own filter.
			$trid = apply_filters( 'wpml_element_trid', null, $product_id, 'post_product' );
			return $trid ? 'wpml-' . (string) $trid : null;
		}

		if ( function_exists( 'pll_get_post_translations' ) ) {
			$translations = pll_get_post_translations( $product_id );
			if ( is_array( $translations ) && ! empty( $translations ) ) {
				return 'pll-' . (string) min( array_values( $translations ) );
			}
			return null;
		}

		return null;
	}

	// -------------------------------------------------------------------------
	// HTTP helper
	// -------------------------------------------------------------------------

	/**
	 * @param string     $method    HTTP verb.
	 * @param string     $path      Path + optional query string (e.g. '/v1/catalog/products/sync').
	 * @param array|null $body      JSON body (null for DELETE with no body).
	 * @param bool       $blocking  True when the caller needs the response (e.g. AJAX bulk sync).
	 *                              False for fire-and-forget incremental hooks.
	 * @return array{ ok: bool, code: int, body: string }
	 */
	private function send_to_backend( $method, $path, $body = null, $blocking = false ) {
		// Defense in depth for the commercial boundary (see
		// catalog_writes_allowed()): this is the one place every catalog
		// write passes through, so a path under /v1/catalog/ is refused
		// outright for a store that is not commercially connected,
		// whichever trigger reached here.
		if ( 0 === strpos( $path, '/v1/catalog/' ) && ! self::catalog_writes_allowed() ) {
			return array( 'ok' => false, 'code' => 0, 'body' => 'Commercial connection required before catalog data is sent.' );
		}

		$base_url = $this->get_backend_base_url();

		if ( empty( $base_url ) ) {
			return array( 'ok' => false, 'code' => 0, 'body' => 'No endpoint configured.' );
		}

		$args = array(
			'method'   => $method,
			'timeout'  => 30,
			'blocking' => $blocking,
			'headers'  => AICC_API_Client::get_auth_headers( array( 'Content-Type' => 'application/json' ) ),
		);

		if ( $body !== null ) {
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

	private function get_backend_base_url() {
		return AICC_API_Client::get_base_url();
	}
}
