<?php
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'AICC_Minimiser', false ) ) {
	require_once __DIR__ . '/class-aicc-minimiser.php';
}

/**
 * Event tracking orchestrator.
 *
 * Responsibilities:
 *   - Enqueue and localise the frontend JS tracker.
 *   - Build the page-context object that JS uses to fire view events.
 *   - Track purchase events server-side (woocommerce_thankyou hook) for
 *     reliability — avoids depending on the browser completing a JS request
 *     immediately after checkout redirect.
 */
class AICC_Tracker {

	public function __construct() {
		// WordPress.org build: tell the shopper-side scripts (widget.js impressions/clicks, tracker.js) that only an explicit "allow" counts as consent.
		// Registered before the merchant-switch return below: the widget's beacons must be strict even when tracker.js itself is not enqueued.
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'localize_consent_policy' ), 30 );

		// Deliberately gated on the merchant setting ALONE here, not the
		// full AICC_Consent::tracking_allowed() (which also requires
		// visitor consent) -- this controls whether the feature is active
		// on the site at all (enqueues tracker.js so it can listen for a
		// same-page consent change without a reload). If this were gated
		// on visitor consent too, tracker.js would never be enqueued for a
		// visitor who hasn't consented yet, and it would have no way to
		// react when they later do. tracker.js's own send() re-checks live
		// consent on every call.
		if ( AICC_Settings::get( 'tracking_enabled' ) !== '1' ) {
			return;
		}

		add_action( 'wp_enqueue_scripts',   array( $this, 'enqueue' ) );
		add_action( 'woocommerce_thankyou', array( $this, 'track_purchase' ), 10, 1 );

		// Deferred dispatch target for send_direct() -- see that method's
		// own docblock for why this exists.
		add_action( 'aicc_dispatch_purchase_event', array( $this, 'dispatch_purchase_event' ), 10, 1 );
	}

	// -------------------------------------------------------------------------
	// Frontend JS
	// -------------------------------------------------------------------------

	/** The consent policy of the shopper-side scripts (see AICC_Consent::visitor_consents()). Nothing is output in the private profile. */
	public static function localize_consent_policy() {
		if ( ! AICC_Settings::explicit_shopper_optin_required() ) {
			return;
		}
		$policy = array(
			'strict' => true,
			'prefix' => (string) apply_filters( 'wp_consent_cookie_prefix', 'wp_consent' ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the WP Consent API's own filter.
		);
		foreach ( array( 'aicc-widget', 'aicc-tracker' ) as $handle ) {
			if ( wp_script_is( $handle, 'enqueued' ) ) {
				wp_localize_script( $handle, 'aiccConsentPolicy', $policy );
			}
		}
	}

	public function enqueue() {
		// No shopper-side script (and no beacon traffic) for a store without an effective entitlement.
		if ( ! AICC_Commercial_Gate::storefront_enabled() ) {
			return;
		}
		wp_enqueue_script(
			'aicc-tracker',
			AICC_PLUGIN_URL . 'assets/js/tracker.js',
			array( 'jquery' ), // WooCommerce AJAX cart events are jQuery-based.
			(string) filemtime( AICC_PLUGIN_DIR . 'assets/js/tracker.js' ),
			true  // Load in footer — non-blocking.
		);

		wp_localize_script( 'aicc-tracker', 'aiccConfig', array(
			'restUrl'       => esc_url_raw( rest_url( 'aicc/v1/track' ) ),
			'nonce'         => wp_create_nonce( 'wp_rest' ),
			// WordPress.org build: the shopper's ids are NOT printed into the page (a full-page cache would serve one consenting shopper's id to everyone); tracker.js reads
			// them from the shopper's own cookies, and only after its strict consent check passed. The private build keeps printing them.
			'visitorId'     => AICC_Settings::explicit_shopper_optin_required() ? '' : AICC_Visitor::get_visitor_id(),
			'sessionId'     => AICC_Settings::explicit_shopper_optin_required() ? '' : AICC_Visitor::get_session_id(),
			// WordPress.org build: the WordPress user id is not sent with shopper events.
			'userId'        => AICC_Settings::minimise_order_payload() ? 0 : AICC_Visitor::get_user_id(),
			'cartUrl'       => esc_url_raw( rest_url( 'wc/store/v1/cart' ) ),
			'storeId'       => AICC_API_Client::get_store_id(),
			'schemaVersion' => 1,
			'pluginVersion' => AICC_VERSION,
			'debug'         => AICC_Settings::get( 'debug_mode' ) === '1',
			'pageContext'   => $this->build_page_context(),
		) );
	}

	// -------------------------------------------------------------------------
	// Page context
	// -------------------------------------------------------------------------

	private function build_page_context() {
		$ctx = array(
			'type'         => 'other',
			'product_id'   => null,
			'product_name' => null,
			'price'        => null,
			'sku'          => null,
			'category'     => null,
			'brand'        => null,
			'search_query' => null,
		);

		if ( is_product() ) {
			$product = wc_get_product( get_the_ID() );
			if ( $product instanceof WC_Product ) {
				$ctx['type']         = 'product';
				$ctx['product_id']   = $product->get_id();
				$ctx['product_name'] = $product->get_name();
				$ctx['price']        = (float) $product->get_price();
				$ctx['sku']          = $product->get_sku();

				$cats = wp_get_post_terms( $product->get_id(), 'product_cat', array( 'fields' => 'names' ) );
				$ctx['category'] = ! is_wp_error( $cats ) && ! empty( $cats )
					? implode( ', ', $cats )
					: '';

				// product_brand is registered by some themes/plugins; safe to attempt.
				$brands = wp_get_post_terms( $product->get_id(), 'product_brand', array( 'fields' => 'names' ) );
				$ctx['brand'] = ! is_wp_error( $brands ) && ! empty( $brands )
					? implode( ', ', $brands )
					: '';
			}
		} elseif ( is_product_category() ) {
			$ctx['type']     = 'category';
			$ctx['category'] = single_term_title( '', false );
		} elseif ( is_search() ) {
			$ctx['type']         = 'search';
			$ctx['search_query'] = get_search_query();
		} elseif ( is_cart() ) {
			$ctx['type'] = 'cart';
		} elseif ( is_checkout() ) {
			$ctx['type'] = 'checkout';
		} elseif ( is_front_page() || is_home() ) {
			$ctx['type'] = 'home';
		}

		return $ctx;
	}

	// -------------------------------------------------------------------------
	// Purchase — server-side (reliable, fires after payment confirmed by WC)
	// -------------------------------------------------------------------------

	/**
	 * Stage 6 fail-soft boundary: fires on woocommerce_thankyou, rendering
	 * the shopper's own order-confirmation page. The order itself already
	 * exists at this point (checkout already succeeded), but an uncaught
	 * exception here would still break the confirmation page render for a
	 * real customer -- wrapped so a tracking failure can never do that.
	 */
	public function track_purchase( $order_id ) {
		AICC_Fail_Soft::attempt( 'tracker:track_purchase', function () use ( $order_id ) {
			// Purchase-attribution tracking is visitor-level analytics
			// (linking an order to this visitor's prior recommendation
			// activity), gated the same as every other tracking event --
			// distinct from the WC order itself, which already exists and
			// is saved regardless of this check.
			if ( ! AICC_Consent::tracking_allowed() ) {
				return;
			}

			// Commercial dormancy: no shopper/purchase data to the Backend
			// before the commercial connection. Returns BEFORE the order is
			// marked tracked, so nothing is half-recorded.
			if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
				return;
			}

			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				return;
			}

			// Idempotency: the thank-you page can be refreshed; only track once.
			if ( $order->get_meta( '_aicc_purchase_tracked' ) ) {
				return;
			}

			// A purchase event carries the order's id, total and items: for an order created before
			// the commercial connection that is historical order data (e.g. an old thank-you link
			// opened again), which only the opted-in import may send.
			if ( ! AICC_Historical_Backfill::live_order_sync_allowed_for_order( $order ) ) {
				AICC_Historical_Backfill::note_live_sync_skipped( 'purchase_event' );
				return;
			}

			$items = array();
			foreach ( $order->get_items() as $item ) {
				/** @var WC_Order_Item_Product $item */
				$items[] = array(
					'product_id'   => $item->get_product_id(),
					'variation_id' => $item->get_variation_id() ?: null,
					'name'         => $item->get_name(),
					'quantity'     => $item->get_quantity(),
					'subtotal'     => (float) $item->get_subtotal(),
				);
			}

			$payload = array(
				'event'            => 'purchase',
				'event_id'         => wp_generate_uuid4(),
				'store_id'         => AICC_API_Client::get_store_id(),
				'schema_version'   => 1,
				'plugin_version'   => AICC_VERSION,
				'client_timestamp' => gmdate( 'c' ),
				'visitor'          => array(
					'visitor_id' => AICC_Visitor::get_visitor_id(),
					'session_id' => AICC_Visitor::get_session_id(),
					// WordPress.org build (guideline 9): no customer id and no billing country with the purchase event.
					'user_id'    => AICC_Settings::minimise_order_payload() ? 0 : (int) $order->get_customer_id(),
					'country'    => AICC_Settings::minimise_order_payload() ? '' : $order->get_billing_country(),
					'device'     => $this->detect_device(),
					'browser'    => $this->detect_browser(),
					'referrer'   => '',
				),
				'data' => array(
					'order_id'    => $order_id,
					'order_total' => (float) $order->get_total(),
					'currency'    => $order->get_currency(),
					'items'       => $items,
				),
			);

			$this->send_direct( $payload );

			// Mark tracked so page refreshes don't double-fire.
			$order->update_meta_data( '_aicc_purchase_tracked', '1' );
			$order->save();
		} );
	}

	// -------------------------------------------------------------------------
	// Direct outbound — bypasses the REST relay for server-originated events.
	// -------------------------------------------------------------------------

	/**
	 * Stage 6 finding (independent review, after this stage's own order-sync
	 * fix): this used to call wp_remote_post() directly here too, with the
	 * same 'blocking' => false assumption class-aicc-orders.php's send_to_backend()
	 * was found and fixed for -- a hung Backend still adds real synchronous
	 * seconds to this exact call, and this one fires on woocommerce_thankyou,
	 * the shopper's own order-confirmation page render. Deferred via Action
	 * Scheduler for the identical reason and the identical mechanism as
	 * class-aicc-orders.php's dispatch_order_sync().
	 */
	private function send_direct( array $payload ) {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'aicc_dispatch_purchase_event', array( $payload ), 'ai-commerce-copilot' );
			return;
		}
		wp_schedule_single_event( time(), 'aicc_dispatch_purchase_event', array( $payload ) );
	}

	public function dispatch_purchase_event( array $payload ) {
		AICC_Fail_Soft::attempt( 'tracker:dispatch_purchase_event', function () use ( $payload ) {
			// Dispatcher layer of the commercial boundary (see
			// AICC_Orders::dispatch_order_sync()).
			if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
				return;
			}
			// P47: the store owner turned shopper statistics off (or never opted in) after this job was queued: it is dropped, nothing is sent.
			if ( ! AICC_Settings::shopper_tracking_switch_on() ) {
				return;
			}
			// An event queued by an older build is re-minimised right before it is sent (user_id 0, country '', ids only when allowed).
			$payload = AICC_Minimiser::event( $payload );
			if ( null === $payload ) {
				return; // a malformed queued job is cancelled (nothing is sent).
			}
			// Final outbound boundary (round 3): whatever the profile or the filter say, no customer id or billing country, and no shopper id unless THIS request proves current consent and carries the same id in its own cookie.
			$payload = AICC_Minimiser::final_event_body( $payload );
			if ( null === $payload ) {
				return;
			}
			// Send-time check for jobs queued before the rule existed: the order is looked up again
			// (fail closed when it cannot be found) and a pre-connection order is dropped.
			if ( ! AICC_Historical_Backfill::is_opted_in() ) {
				$queued_order = wc_get_order( (int) ( $payload['data']['order_id'] ?? 0 ) );
				if ( ! $queued_order instanceof WC_Order || ! AICC_Historical_Backfill::live_order_sync_allowed_for_order( $queued_order ) ) {
					AICC_Historical_Backfill::note_live_sync_skipped( 'purchase_event_queued' );
					return;
				}
			}
			// Final-review finding: this call site concatenated
			// AICC_API_Client::get_base_url() . '/v1/events' directly, relying
			// incidentally on WP_Http rejecting the resulting schemeless/
			// hostless relative path when unconfigured -- the same "no
			// explicit guard" gap already found and fixed at
			// AICC_Widget::relay_recommendation_event() this round, present
			// here too despite that fix's own comment claiming it was the
			// sole exception. This fires on every completed WooCommerce
			// order via woocommerce_thankyou, so an unconfigured endpoint
			// must fail exactly as silently/safely as dispatch_order_sync()'s
			// own identical guard (class-aicc-orders.php) -- no outbound
			// request, no dispatch-health failure recorded (there was never
			// a real attempt to fail), native WooCommerce unaffected.
			$base_url = AICC_API_Client::get_base_url();
			if ( empty( $base_url ) ) {
				return;
			}
			$endpoint = $base_url . '/v1/events';

			// Runs inside a separate Action Scheduler request, off the
			// thank-you page render -- see dispatch_order_sync()'s own
			// comment (class-aicc-orders.php) for why this timeout is 5s,
			// not 30s: a real burst/outage experiment proved a 30s value
			// here can occupy Action Scheduler's entire shared,
			// non-group-isolated queue for its full duration and race a
			// common real-world PHP max_execution_time ceiling closely
			// enough to have actually crashed with a fatal error during this
			// stage's own testing.
			//
			// Stage 8 (final launch hardening): switched 'blocking' => false
			// to 'blocking' => true, same reasoning and same real
			// burst-test re-verification as dispatch_order_sync()'s own
			// Stage 8 comment (class-aicc-orders.php) -- 'blocking' => false
			// never actually returned early under a hung Backend anyway (see
			// docs/stage8-dispatch-health-burst-test-results.md), so this
			// adds no new AS-queue-occupancy risk, and it lets a genuine
			// failure be recorded via AICC_Dispatch_Health below instead of
			// never being observed at all.
			$response = wp_remote_post( $endpoint, array(
				'timeout'  => 5,
				'blocking' => true,
				'headers'  => AICC_API_Client::get_auth_headers( array(
					'Content-Type' => 'application/json',
					'X-Site-URL'   => get_site_url(),
				) ),
				'body' => wp_json_encode( $payload ),
			) );

			$failed = is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) >= 400;
			if ( $failed ) {
				AICC_Dispatch_Health::record_failure( 'purchase' );
			}

			if ( AICC_Settings::get( 'debug_mode' ) === '1' ) {
				wc_get_logger()->debug(
					sprintf(
						'[server] purchase %s | order #%d%s',
						$failed ? 'FAILED' : 'tracked',
						$payload['data']['order_id'],
						$failed
							? ( is_wp_error( $response )
								? ( ' | error=' . $response->get_error_message() )
								: ( ' | http=' . wp_remote_retrieve_response_code( $response ) ) )
							: ''
					),
					array( 'source' => 'ai-commerce-copilot' )
				);
			}
		} );
	}

	// -------------------------------------------------------------------------
	// UA helpers (server-side, used for purchase event only)
	// -------------------------------------------------------------------------

	private function detect_device() {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( preg_match( '/(tablet|ipad|playbook|silk)/i', $ua ) )               return 'tablet';
		if ( preg_match( '/(mobile|android|iphone|ipod|phone|blackberry|opera mini|windows phone)/i', $ua ) ) return 'mobile';
		return 'desktop';
	}

	private function detect_browser() {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( strpos( $ua, 'Firefox' ) !== false )                                 return 'Firefox';
		if ( strpos( $ua, 'Edg/' )    !== false )                                 return 'Edge';
		if ( strpos( $ua, 'OPR/' )    !== false || strpos( $ua, 'Opera' ) !== false ) return 'Opera';
		if ( strpos( $ua, 'Chrome' )  !== false )                                 return 'Chrome';
		if ( strpos( $ua, 'Safari' )  !== false )                                 return 'Safari';
		return 'Other';
	}
}
