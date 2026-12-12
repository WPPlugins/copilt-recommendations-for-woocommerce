<?php
/**
 * Bounded entitlement freshness.
 *
 * The plugin only learns that a license was revoked / suspended / expired
 * (or reinstated) from the Backend's registration response, and the commercial
 * dormancy gate trusts the resulting LOCAL state (AICC_License_Client::
 * has_commercial_connection). If that local state were refreshed rarely, a
 * merchant refunded on the Control Plane would stay "Active" here --
 * writing data and showing a green status -- until somebody happened to
 * open the AICC admin page after a day had passed.
 *
 * Three triggers keep it bounded; all of them feed the ONE existing path
 * (AICC_API_Client::ensure_store_registered -> AICC_License_Client::
 * apply_entitlement), so there is a single status mapping:
 *
 *   1. PASSIVE interval: while the store holds an activation binding the
 *      throttle on that call is INTERVAL (15 min), not a day. An unbound
 *      store has nothing to learn and keeps the daily throttle.
 *   2. CRON: a recurring event refreshes a due store with no admin on the
 *      page (storefront traffic spawns WP-Cron).
 *   3. REACTIVE: a Backend 402 `entitlement_required` means the Backend has
 *      already decided; schedule one refresh (rate-limited, deferred --
 *      never inline in a shopper's request) so the UI/gate catch up in
 *      seconds rather than at the next interval.
 *
 * Nothing here throws or blocks WooCommerce. If the Backend is
 * unreachable the last-known state is kept (apply_entitlement is only
 * reached with a successful response) and the next interval tries again.
 */

defined( 'ABSPATH' ) || exit;

class AICC_Entitlement_Refresh {

	const INTERVAL      = 15 * MINUTE_IN_SECONDS;
	const SCHEDULE      = 'aicc_fifteen_minutes';
	const HOOK          = 'aicc_entitlement_refresh';
	const NOW_HOOK      = 'aicc_entitlement_refresh_now';
	const REACTIVE_LOCK = 'aicc_entitlement_refresh_lock';
	const REACTIVE_GAP  = 60; // seconds between reactive refreshes

	/** True once THIS request has seen the Backend answer 402 entitlement_required. */
	private static $denied_this_request = false;

	public static function entitlement_denied_this_request() {
		return self::$denied_this_request;
	}

	/** Called at the start of each relay lookup so the flag always describes THAT lookup. */
	public static function begin_denial_observation() {
		self::$denied_this_request = false;
	}

	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'register_schedule' ) );
		add_action( self::HOOK, array( __CLASS__, 'run_scheduled' ) );
		add_action( self::NOW_HOOK, array( __CLASS__, 'run_now' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ), 20 );
		add_action( 'init', array( __CLASS__, 'maybe_refresh_for_derived_expiry' ), 21 );
		add_filter( 'http_response', array( __CLASS__, 'observe_response' ), 10, 3 );
	}

	public static function register_schedule( $schedules ) {
		$schedules[ self::SCHEDULE ] = array(
			'interval' => self::INTERVAL,
			'display'  => __( 'Every 15 minutes (Copilt entitlement check)', 'copilt-recommendations-for-woocommerce' ),
		);
		return $schedules;
	}

	/** True when this store holds an activation binding (it has an entitlement to keep fresh). */
	private static function is_bound() {
		return class_exists( 'AICC_License_Client' ) && AICC_License_Client::has_active_binding();
	}

	/** Passive refresh throttle in seconds. */
	public static function interval() {
		$interval = self::is_bound() ? self::INTERVAL : AICC_API_Client::REFRESH_INTERVAL;
		// An expired or suspended bound store is dormant and can be restored by the owner (a renewal,
		// an operator reinstating it): re-check at most once a minute so the page stops saying
		// "expired" soon after they pay. A revoked / removed store cannot be restored by a purchase
		// on this binding, so it keeps the slow interval.
		if ( self::is_bound() && in_array( AICC_License_Client::resolve_state(), array( AICC_License_Client::STATE_EXPIRED, AICC_License_Client::STATE_SUSPENDED, AICC_License_Client::STATE_ACTIVATION_REMOVED, AICC_License_Client::STATE_INVALID_LICENSE ), true ) ) {
			$interval = MINUTE_IN_SECONDS;
		}
		/**
		 * Filters the passive entitlement refresh interval. Never allowed
		 * above the daily default or below one minute.
		 */
		$interval = (int) apply_filters( 'aicc_entitlement_refresh_interval', $interval );
		return max( MINUTE_IN_SECONDS, min( AICC_API_Client::REFRESH_INTERVAL, $interval ) );
	}

	public static function ensure_scheduled() {
		if ( ! self::is_bound() ) {
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + self::INTERVAL, self::SCHEDULE, self::HOOK );
		}
	}

	/** Recurring cron: refresh when due. */
	public static function run_scheduled() {
		// Bound is the only requirement: a transient 'failed' registration status must not silence the
		// one request that would learn the plan was revoked or expired.
		if ( ! self::is_bound() ) {
			return;
		}
		$last = (int) get_option( AICC_API_Client::REG_LAST_CHECK_OPTION, 0 );
		// A minute of tolerance so cron jitter cannot skip a whole cycle.
		if ( ( time() - $last ) < ( self::interval() - MINUTE_IN_SECONDS ) ) {
			return;
		}
		self::refresh();
	}

	/**
	 * The shutdown entry point: hand the response back to the browser FIRST (where the SAPI can --
	 * PHP-FPM / LiteSpeed), then refresh, so the shopper's widget request never waits on the
	 * registration call. On other SAPIs the refresh simply runs at the end of the request.
	 */
	public static function run_now_after_response() {
		ignore_user_abort( true );
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
		self::run_now();
	}

	/** Deferred reactive refresh: the Backend already said "not entitled". */
	public static function run_now() {
		if ( ! self::is_bound() ) {
			return;
		}
		self::refresh();
	}

	private static function refresh() {
		static $running = false;
		if ( $running ) {
			return;
		}
		$running = true;
		try {
			AICC_API_Client::ensure_store_registered( true );
		} catch ( \Throwable $e ) {
			// A failed check must never surface to WooCommerce; the last-known state stands.
			unset( $e );
		}
		$running = false;
	}

	/**
	 * `http_response` observer. Always returns the response untouched.
	 */
	public static function observe_response( $response, $args = array(), $url = '' ) {
		if ( ! self::is_bound() || is_wp_error( $response ) || ! is_array( $response ) ) {
			return $response;
		}
		if ( 402 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return $response;
		}
		if ( ! class_exists( 'AICC_Commercial_Gate' ) || ! AICC_Commercial_Gate::is_backend_url( $url ) ) {
			return $response;
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		// FastAPI wraps an HTTPException's detail: {"detail":{"error":...,"reason":...}}.
		// A flat {"error":...} is accepted too, so a proxy/gateway reshaping cannot silence this.
		$error = is_array( $body ) ? ( is_array( $body['detail'] ?? null ) ? ( $body['detail']['error'] ?? '' ) : ( $body['error'] ?? '' ) ) : '';
		if ( 'entitlement_required' !== $error ) {
			return $response;
		}
		self::$denied_this_request = true;
		if ( false === get_transient( self::REACTIVE_LOCK ) ) {
			set_transient( self::REACTIVE_LOCK, 1, self::REACTIVE_GAP );
			if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
				// The shopper's widget XHR: refresh once, at the end of THIS request (the response is
				// already built, nothing the shopper sees waits on it), so the very next page load is
				// clean instead of waiting for a WP-Cron spawn. Bounded by the lock above; never on a
				// page request and never a loop.
				if ( false === has_action( 'shutdown', array( __CLASS__, 'run_now_after_response' ) ) ) {
					add_action( 'shutdown', array( __CLASS__, 'run_now_after_response' ), 1 );
				}
			} elseif ( ! wp_next_scheduled( self::NOW_HOOK ) ) {
				wp_schedule_single_event( time(), self::NOW_HOOK );
			}
		}
		return $response;
	}

	/**
	 * A store whose stored state is ACTIVE but whose known expiry has passed reads EXPIRED, and one whose
	 * stored expiry is not a date at all reads UNKNOWN (see AICC_License_Client::resolve_state()). A
	 * customer who renewed EARLY has a stale local expiry; make sure the refresh that would learn the
	 * renewal (or a usable date) is queued (cron, bounded by the lock) rather than waiting for the next
	 * 15-minute tick.
	 */
	public static function maybe_refresh_for_derived_expiry() {
		if ( ! self::is_bound() || AICC_License_Client::STATE_ACTIVE !== get_option( AICC_License_Client::STATE_OPTION, '' ) ) {
			return;
		}
		// EXPIRED by the clock, or UNKNOWN because the stored date is unusable: either way the next answer
		// from the Backend carries the date that settles it.
		if ( ! in_array( AICC_License_Client::resolve_state(), array( AICC_License_Client::STATE_EXPIRED, AICC_License_Client::STATE_UNKNOWN ), true ) ) {
			return;
		}
		if ( false === get_transient( self::REACTIVE_LOCK ) ) {
			set_transient( self::REACTIVE_LOCK, 1, self::REACTIVE_GAP );
			if ( ! wp_next_scheduled( self::NOW_HOOK ) ) {
				wp_schedule_single_event( time(), self::NOW_HOOK );
			}
		}
	}
}
