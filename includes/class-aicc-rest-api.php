<?php
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'AICC_Minimiser', false ) ) {
	require_once __DIR__ . '/class-aicc-minimiser.php';
}

/**
 * WP REST API relay: POST /wp-json/aicc/v1/track
 *
 * The frontend JS posts events here. This handler:
 *   1. Validates the WP nonce (prevents third-party abuse). The nonce is public
 *      to every anonymous visitor, so it is NOT an authentication of the caller:
 *      steps 2-3 are what bound what an anonymous caller can do.
 *   2. Applies a WordPress-side per-client and per-visitor-token rate limit and
 *      a request-size cap BEFORE the body is parsed (security review B, F-01/F-02).
 *   3. Builds the forwarded payload ON THE SERVER from an allow-list
 *      (build_payload()): the browser body is never forwarded as is, so it
 *      cannot carry arbitrary data into the shared Backend database.
 *   4. Forwards it to the external AI platform with the API key in an
 *      Authorization header — the key never reaches the browser.
 *   5. Logs to the WooCommerce logger when debug mode is on.
 *
 * The outbound request is fire-and-forget (blocking: false) so it does not
 * add latency to the storefront page load.
 */
class AICC_REST_API {

	const NAMESPACE = 'aicc/v1';
	const ROUTE     = '/track';

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {
		register_rest_route( self::NAMESPACE, self::ROUTE, array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'handle' ),
			'permission_callback' => array( $this, 'check_permission' ),
			'args'                => array(
				'event' => array(
					'required'          => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_key',
					'validate_callback' => array( $this, 'validate_event_name' ),
				),
			),
		) );
	}

	// -------------------------------------------------------------------------
	// Permission — valid WP nonce required (set via wp_create_nonce('wp_rest'))
	// -------------------------------------------------------------------------

	public function check_permission( WP_REST_Request $request ) {
		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( ! $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_Error(
				'aicc_invalid_nonce',
				__( 'Invalid or missing nonce.', 'copilt-recommendations-for-woocommerce' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * The six events tracker.js really sends. `purchase` is deliberately NOT
	 * accepted here any more: it is built server-side from the real order on
	 * woocommerce_thankyou (class-aicc-tracker.php), so a public caller could
	 * only ever forge one.
	 */
	public function validate_event_name( $value ) {
		$allowed = array(
			'product_view',
			'category_view',
			'search',
			'add_to_cart',
			'remove_from_cart',
			'checkout_start',
		);
		return in_array( $value, $allowed, true );
	}

	/**
	 * Server-built, allow-listed payload for POST /v1/events (security review B,
	 * F-01). Nothing from the browser body is copied except the fields named
	 * here, each cut to a bounded length; identity fields come from the server.
	 *
	 * @param array $in  The decoded browser JSON.
	 * @return array|null null when the event is not one the public relay accepts.
	 */
	public static function build_payload( array $in ) {
		$event = isset( $in['event'] ) && is_string( $in['event'] ) ? sanitize_key( $in['event'] ) : '';
		$allowed = array( 'product_view', 'category_view', 'search', 'add_to_cart', 'remove_from_cart', 'checkout_start' );
		if ( ! in_array( $event, $allowed, true ) ) {
			return null;
		}

		$event_id = isset( $in['event_id'] ) && is_string( $in['event_id'] ) && 1 === preg_match( '/^[A-Za-z0-9_\-]{8,64}\z/', $in['event_id'] )
			? $in['event_id']
			: wp_generate_uuid4();

		$v_in = isset( $in['visitor'] ) && is_array( $in['visitor'] ) ? $in['visitor'] : array();
		// Round 3: a body id is used only when this request's own cookie carries the same id under current consent; otherwise the cookie's own id (or none) is used.
		$visitor_id = AICC_Minimiser::request_proves_id( $v_in['visitor_id'] ?? null, AICC_Visitor::VISITOR_COOKIE ) ? $v_in['visitor_id'] : (string) AICC_Visitor::get_visitor_id();
		$session_id = AICC_Minimiser::request_proves_id( $v_in['session_id'] ?? null, AICC_Visitor::SESSION_COOKIE ) ? $v_in['session_id'] : (string) AICC_Visitor::get_session_id();
		$device     = isset( $v_in['device'] ) && in_array( $v_in['device'], array( 'desktop', 'mobile', 'tablet' ), true ) ? $v_in['device'] : 'desktop';
		$browser    = isset( $v_in['browser'] ) && in_array( $v_in['browser'], array( 'Chrome', 'Firefox', 'Safari', 'Edge', 'Opera', 'Other' ), true ) ? $v_in['browser'] : 'Other';
		$referrer   = isset( $v_in['referrer'] ) && is_string( $v_in['referrer'] ) ? AICC_Public_Guard::text( $v_in['referrer'], 2048 ) : '';
		// WordPress.org build (guideline 9): data minimisation. The referrer is reduced to scheme and host; the WordPress user id is not sent.
		$minimise = AICC_Settings::minimise_order_payload();
		$referrer = AICC_Minimiser::clean_referrer( $referrer );

		$d_in = isset( $in['data'] ) && is_array( $in['data'] ) ? $in['data'] : array();
		$num  = function ( $v ) {
			return ( is_int( $v ) || ( is_string( $v ) && ctype_digit( $v ) ) ) && (int) $v > 0 ? (int) $v : null;
		};
		$txt  = function ( $key, $max ) use ( $d_in ) {
			return isset( $d_in[ $key ] ) ? AICC_Public_Guard::text( $d_in[ $key ], $max ) : null;
		};
		switch ( $event ) {
			case 'product_view':
				$data = array(
					'product_id'   => $num( $d_in['product_id'] ?? null ),
					'product_name' => $txt( 'product_name', 512 ),
					'price'        => $txt( 'price', 32 ),
					'sku'          => $txt( 'sku', 128 ),
					'category'     => $txt( 'category', 256 ),
					'brand'        => $txt( 'brand', 256 ),
				);
				break;
			case 'category_view':
				$data = array( 'category' => $txt( 'category', 256 ) );
				break;
			case 'search':
				// Directory profile: e-mail addresses and phone-number-like runs in a shopper's search text are replaced before the text leaves the site.
				$data = array( 'query' => ( null === ( $aicc_q = $txt( 'query', 256 ) ) ? null : AICC_Minimiser::redact_text( $aicc_q ) ) );
				break;
			case 'add_to_cart':
				$qty  = $num( $d_in['quantity'] ?? null );
				$data = array(
					'product_id' => $num( $d_in['product_id'] ?? null ),
					'quantity'   => null === $qty ? 1 : min( $qty, 1000 ),
				);
				break;
			case 'remove_from_cart':
				$data = array( 'product_id' => $num( $d_in['product_id'] ?? null ) );
				break;
			default: // checkout_start
				$data = array();
		}

		return array(
			'event'            => $event,
			'event_id'         => $event_id,
			'store_id'         => AICC_API_Client::get_store_id(),
			'schema_version'   => 1,
			'plugin_version'   => AICC_VERSION,
			'client_timestamp' => gmdate( 'c' ),
			'visitor'          => array(
				'visitor_id' => $visitor_id,
				'session_id' => $session_id,
				'user_id'    => $minimise ? 0 : (int) AICC_Visitor::get_user_id(),
				'device'     => $device,
				'browser'    => $browser,
				'referrer'   => $referrer,
			),
			// PHP's json_encode turns an empty array into [] -- an object is required.
			'data'             => (object) $data,
			'cart'             => array( 'cart_value' => 0, 'cart_items' => array() ),
		);
	}

	// -------------------------------------------------------------------------
	// Handler
	// -------------------------------------------------------------------------

	public function handle( WP_REST_Request $request ) {
		// Defense-in-depth: tracker.js already checks consent client-side
		// before sending this request at all (zero network requests on a
		// real DENY, not just a server-side no-op) -- this covers a stale
		// cached copy of tracker.js, or a direct, hand-crafted request.
		if ( ! AICC_Consent::tracking_allowed() ) {
			return rest_ensure_response( array( 'ok' => true, 'skipped' => true ) );
		}

		// Commercial dormancy: shopper behavior is merchant data. Same quiet
		// success the consent skip returns, so the storefront is unaffected.
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return rest_ensure_response( array( 'ok' => true, 'skipped' => true ) );
		}

		// Security review B (F-02): per-client budget, counted atomically, BEFORE any parsing.
		if ( AICC_Public_Guard::rate_limited( 'track', AICC_Public_Guard::TRACK_MAX ) ) {
			return AICC_Public_Guard::too_many_requests();
		}

		// Security review B (F-01): size cap on the RAW body, before it is decoded.
		if ( AICC_Public_Guard::body_too_large( $request, AICC_Public_Guard::TRACK_BODY_MAX ) ) {
			return AICC_Public_Guard::payload_too_large();
		}

		$in = $request->get_json_params();

		if ( empty( $in ) || ! is_array( $in ) || ! isset( $in['event'] ) ) {
			return new WP_Error(
				'aicc_empty_payload',
				__( 'Payload is empty or missing the event field.', 'copilt-recommendations-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		// Security review B (F-01): the forwarded body is BUILT here from an allow-list;
		// nothing else in the browser JSON reaches the Backend.
		$payload = self::build_payload( $in );
		if ( null === $payload ) {
			return new WP_Error(
				'aicc_invalid_event',
				'This event type is not accepted.', // machine-readable relay error (see AICC_Public_Guard::payload_too_large())
				array( 'status' => 400 )
			);
		}

		// Security review B (F-02): per visitor token as well (an abusive script that keeps one
		// cookie). A rotating token is bounded by the per-client limit above.
		if ( AICC_Public_Guard::rate_limited( 'trackv', AICC_Public_Guard::TRACK_VISITOR_MAX, AICC_Public_Guard::WINDOW, '' !== $payload['visitor']['visitor_id'] ? $payload['visitor']['visitor_id'] : null ) ) { // no cookie id: the per-client bucket (never one shared bucket for every cookieless request)
			return AICC_Public_Guard::too_many_requests();
		}

		$debug  = AICC_Settings::get( 'debug_mode' ) === '1';
		$result = $this->forward( $payload, $debug );

		if ( $debug ) {
			$this->log( $payload, $result );
		}

		// Stage 6 compatibility fix: outside of debug mode this relay is
		// fire-and-forget (see forward()) -- $result['ok'] is always true in
		// that case, so this 502 only ever reaches a real merchant-facing
		// client when debug_mode is deliberately on. Previously this request
		// was ALWAYS blocking, so a slow/unreachable Backend added several
		// real seconds of synchronous latency to every tracked shopper
		// interaction (confirmed via real-browser checkout testing with the
		// Backend deliberately hung) -- exactly the "no synchronous external
		// dependency" contract this plugin's every OTHER Backend relay call
		// already follows (class-aicc-orders.php, class-aicc-tracker.php,
		// class-aicc-widget.php all use blocking => false or => $debug).
		if ( ! $result['ok'] ) {
			return new WP_Error(
				'aicc_forward_failed',
				sprintf(
					/* translators: 1: HTTP status code, 2: backend response body */
					__( 'Backend returned HTTP %1$d: %2$s', 'copilt-recommendations-for-woocommerce' ),
					$result['code'],
					$result['body']
				),
				array( 'status' => 502 )
			);
		}

		return rest_ensure_response( array(
			'ok'     => true,
			'status' => $result['code'],
		) );
	}

	// -------------------------------------------------------------------------
	// Forward to external API (fire-and-forget outside of debug mode)
	// -------------------------------------------------------------------------

	private function forward( array $payload, $debug = false ) {
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'ok' => true, 'code' => 0, 'body' => '' ); // Commercial dormancy (defense in depth; see handle()).
		}
		// Final-review finding: this call site concatenated
		// AICC_API_Client::get_base_url() . '/v1/events' directly, relying
		// incidentally on WP_Http's own URL validation to reject the
		// resulting schemeless/hostless path when unconfigured -- the same
		// gap already found and fixed at AICC_Widget::relay_recommendation_event()
		// this round. Explicit guard: no endpoint configured means no
		// outbound request attempted at all, never a request that merely
		// happens to fail validation downstream. Outside debug mode this
		// relay is already fire-and-forget and must never surface as a
		// shopper-facing error (see this class's own docblock); in debug
		// mode, report the real reason instead of an opaque zero-code/
		// empty-body "backend failure".
		$base_url = AICC_API_Client::get_base_url();
		if ( empty( $base_url ) ) {
			return $debug
				? array( 'ok' => false, 'code' => 0, 'body' => 'no backend endpoint configured' )
				: array( 'ok' => true, 'code' => 0, 'body' => '' );
		}
		$endpoint = $base_url . '/v1/events';

		// Final outbound boundary (round 4): whatever the profile or the `aicc_minimise_order_payload` filter say, the WordPress user id and any country never leave, and a visitor or
		// session id leaves only when this request proves current consent and carries the same id in its own cookie (the same rule as the purchase and bundle events).
		$payload = AICC_Minimiser::final_event_body( $payload );
		if ( null === $payload ) {
			return array( 'ok' => true, 'code' => 0, 'body' => '' );
		}

		$response = wp_remote_post( $endpoint, array(
			'timeout'  => 2,
			'blocking' => $debug,
			// X-AICC-Client-Bucket (security review B, F-02): a coarse salted hash of the
			// shopper's network, so the Backend meters shopper telemetry per client.
			'headers'  => AICC_API_Client::get_auth_headers( array_merge(
				array(
					'Content-Type' => 'application/json',
					'X-Site-URL'   => get_site_url(),
				),
				AICC_Public_Guard::bucket_headers()
			) ),
			'body' => wp_json_encode( $payload ),
		) );

		if ( ! $debug ) {
			// Non-blocking dispatch: wp_remote_post() has already returned
			// without waiting on the Backend, so there is no real response
			// to inspect. Always report success -- the shopper-facing relay
			// must never surface a Backend outage as an error.
			return array( 'ok' => true, 'code' => 0, 'body' => '' );
		}

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'code' => 0, 'body' => $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$ok   = $code >= 200 && $code < 300;

		return array( 'ok' => $ok, 'code' => $code, 'body' => $body );
	}

	// -------------------------------------------------------------------------
	// Debug logging
	// -------------------------------------------------------------------------

	private function log( array $payload, array $result ) {
		$logger  = wc_get_logger();
		$context = array( 'source' => 'ai-commerce-copilot' );

		// Stage 8 launch-hardening fix (logging audit): both the payload and
		// the Backend response body were logged in full, unbounded -- this
		// fires on POST /wp-json/aicc/v1/track, the single highest-frequency
		// shopper-facing endpoint in the plugin (every product_view/
		// category_view/search/add_to_cart/remove_from_cart/checkout_start/
		// purchase). Debug-gated (not a production-default risk), but a
		// merchant enabling Debug Mode to troubleshoot would otherwise log
		// every tracked interaction site-wide in full. Truncated to match
		// the existing precedent (class-aicc-historical-backfill.php's own
		// backfill-finalize failure log, substr(..., 0, 500)).
		$logger->debug(
			sprintf(
				'[relay] event=%s | forward_ok=%s | backend_status=%d | backend_body=%s | payload=%s',
				$payload['event'] ?? 'unknown',
				$result['ok'] ? 'true' : 'false',
				$result['code'],
				substr( (string) $result['body'], 0, 500 ),
				substr( (string) wp_json_encode( $payload ), 0, 500 )
			),
			$context
		);
	}
}
