<?php
defined( 'ABSPATH' ) || exit;

/**
 * Stage 8 (final launch hardening) — bounded, cheap failure visibility for
 * the plugin's three "fire-and-forget" Backend dispatch call sites:
 *
 *   - AICC_Orders::dispatch_order_sync()          (class-aicc-orders.php)
 *   - AICC_Tracker::dispatch_purchase_event()      (class-aicc-tracker.php)
 *   - AICC_Widget::dispatch_bundle_event()         (class-aicc-widget.php)
 *
 * Background: all three used to call wp_remote_post() with 'blocking' =>
 * false, which means the real HTTP response (or WP_Error) was NEVER
 * inspected at the call site -- not "swallowed by AICC_Fail_Soft", the
 * response body/status literally was never read. Combined with Action
 * Scheduler's own native failure-tracking being structurally blind to this
 * (the handler always "completes" successfully from Action Scheduler's own
 * point of view, since it never threw), a Backend outage during checkout
 * caused silent, permanent, completely undetected data loss -- most
 * seriously for order-sync, since the Backend's own merchant-facing
 * dashboard (`GET /v1/dashboard/summary`) computes orders_count/
 * orders_revenue directly from its own `orders` table, so a dropped sync
 * permanently undercounts a merchant's real numbers with zero signal.
 *
 * This class is deliberately NOT a general-purpose monitoring/logging
 * facility -- one small, fixed-shape wp_option, never an unbounded log:
 *
 *   array(
 *       'count'             => int,              // total in the current window
 *       'window_started_at' => int|null,          // unix ts the window began
 *       'last_failure_at'   => int|null,          // unix ts of the most recent failure
 *       'by_source'         => array(              // bounded to SOURCES below
 *           'order_sync'          => int,
 *           'purchase'            => int,
 *           'bundle_add_to_cart'  => int,
 *       ),
 *   )
 *
 * The window decays purely by comparing `last_failure_at` against
 * `time()` at READ time -- no cron, no write-on-read -- so a healthy store
 * that never fails never touches this option at all, and one that fails
 * once and then recovers stops showing a merchant-facing notice the moment
 * WINDOW_SECONDS elapses, without anything needing to run to make that
 * happen.
 */
class AICC_Dispatch_Health {

	const OPTION = 'aicc_dispatch_health_state';

	// "Reset/decayed after some bounded window like 24h" per this stage's
	// own design brief -- long enough that a merchant checking in once a
	// day still sees a real recent problem, short enough that a single
	// blip from months ago can never resurface as a false "current" alarm.
	const WINDOW_SECONDS = DAY_IN_SECONDS;

	// Fixed, closed set -- an unrecognised $source is dropped (see
	// record_failure()) rather than silently growing this array with an
	// arbitrary caller-supplied key, which is what would turn this from a
	// bounded counter into an unbounded log keyed by attacker/bug-supplied
	// strings.
	const SOURCES = array( 'order_sync', 'purchase', 'bundle_add_to_cart' );

	/**
	 * Call this from a dispatch call site the moment it observes a genuine
	 * failure (is_wp_error($response) or an HTTP status >= 400) -- never
	 * for a healthy 2xx response, and never speculatively "just in case".
	 * $source must be one of self::SOURCES; anything else is a no-op
	 * (fail-soft on a programming error here, not a fatal one).
	 */
	public static function record_failure( $source ) {
		if ( ! in_array( $source, self::SOURCES, true ) ) {
			return;
		}

		$now   = time();
		$state = self::raw_state();

		// Start a fresh window if there is no previous failure, or the
		// previous one has already fully decayed -- this is the ONLY place
		// the window resets, and it happens lazily on the next real
		// failure, never on a timer.
		if ( empty( $state['last_failure_at'] ) || ( $now - (int) $state['last_failure_at'] ) > self::WINDOW_SECONDS ) {
			$state = self::empty_state();
			$state['window_started_at'] = $now;
		}

		$state['count']++;
		$state['last_failure_at']            = $now;
		$state['by_source'][ $source ]       = (int) ( $state['by_source'][ $source ] ?? 0 ) + 1;

		update_option( self::OPTION, $state, false );
	}

	/**
	 * Read-only, side-effect-free (never writes) -- safe to call on every
	 * admin page load to decide whether to render the merchant-facing
	 * notice. Returns a window-decayed view: once WINDOW_SECONDS has
	 * elapsed since the last real failure, this reports zero regardless of
	 * what the stored option still says (the stored option itself is only
	 * ever cleaned up lazily, by the next record_failure() or reset()).
	 */
	public static function get_summary() {
		$state = self::raw_state();

		if ( empty( $state['last_failure_at'] ) ) {
			return self::empty_state();
		}

		if ( ( time() - (int) $state['last_failure_at'] ) > self::WINDOW_SECONDS ) {
			return self::empty_state();
		}

		return $state;
	}

	/**
	 * Merchant-visible failure count within the current (undecayed) window.
	 * Convenience wrapper around get_summary() for call sites that only
	 * care about the number, not the full breakdown.
	 */
	public static function get_recent_failure_count() {
		$summary = self::get_summary();
		return (int) $summary['count'];
	}

	/**
	 * Explicit acknowledgement/recovery point: called by
	 * AICC_Historical_Backfill::start() whenever a genuine new (or
	 * re-started) historical sync run actually begins -- the merchant has
	 * just triggered a real re-sync of recent order data (whether via the
	 * "Resync Recent Orders" notice action this class exists to support,
	 * or the pre-existing "Import Order History" / "Re-import Order
	 * History" / "Retry Import" button), so whatever the live dispatch
	 * failure counter was tracking is, at minimum, being actively caught up
	 * on right now. A NEW live-dispatch failure after this point starts a
	 * fresh window from zero, independent of this reset -- this is an
	 * immediate, optimistic clear (matching every other admin-action
	 * success notice in this codebase, e.g. "Attribution recalculated."),
	 * not a wait for the backfill run's own eventual 'completed' status.
	 */
	public static function reset() {
		update_option( self::OPTION, self::empty_state(), false );
	}

	// -------------------------------------------------------------------------
	// Internal state helpers
	// -------------------------------------------------------------------------

	private static function empty_state() {
		return array(
			'count'             => 0,
			'window_started_at' => null,
			'last_failure_at'   => null,
			'by_source'         => array_fill_keys( self::SOURCES, 0 ),
		);
	}

	private static function raw_state() {
		$raw = get_option( self::OPTION, null );
		if ( ! is_array( $raw ) ) {
			return self::empty_state();
		}
		$state = array_merge( self::empty_state(), $raw );
		// Defensive: never trust a stored by_source shape beyond the fixed
		// SOURCES set (e.g. an option row left over from a future/rolled-
		// back version of this class) -- keeps this bounded no matter what
		// is already sitting in wp_options.
		$state['by_source'] = array_merge(
			array_fill_keys( self::SOURCES, 0 ),
			array_intersect_key( (array) $state['by_source'], array_fill_keys( self::SOURCES, 0 ) )
		);
		return $state;
	}
}
