<?php
defined( 'ABSPATH' ) || exit;

/**
 * 14-Day Value Report — lifecycle math (docs/product/14-day-value-report-spec.md).
 *
 * Deliberately a small, pure, static-only helper (no hooks, no
 * instantiation, no I/O) — every method here is a pure function of a
 * `$anchor_ts` (a UTC unix timestamp, from AICC_Onboarding::
 * get_value_report_anchor_at()) and an optional `$now_ts` override (unit
 * tests only; every real call site omits it and gets time()). This keeps
 * the day-boundary/refund-window arithmetic testable with plain `php`
 * (no WordPress bootstrap needed) and keeps AICC_Settings' own rendering
 * code free of date-math it would otherwise have to duplicate or inline.
 *
 * "Day X of 14" convention: Day 1 is the calendar day the anchor itself
 * falls on (an anchor of "just now" reads as Day 1, not Day 0). The
 * report stays in the 'value_report' phase for Day 1 through Day 14
 * inclusive (i.e. while fewer than 14 full days have elapsed since the
 * anchor) and switches to the ongoing 'ongoing_impact' phase the instant
 * 14 full days have elapsed — the exact same instant the refund window
 * (Section 2.4) closes, by construction (get_refund_window_end_ts() is
 * anchor + WINDOW_DAYS days, and that is exactly the boundary
 * get_lifecycle_phase() switches on).
 */
class AICC_Value_Report {

	const WINDOW_DAYS = 14;

	/**
	 * Day number for the "DAY X OF 14" indicator, or 0 if $anchor_ts is not
	 * a real anchor yet (store never activated — see
	 * AICC_Onboarding::get_value_report_anchor_at()). Never negative, and
	 * never fabricated for a future anchor (defensive floor at 1 for any
	 * anchor timestamp that is, for whatever reason, in the future relative
	 * to $now_ts).
	 */
	public static function get_day_number( $anchor_ts, $now_ts = null ) {
		$anchor_ts = (int) $anchor_ts;
		if ( $anchor_ts <= 0 ) {
			return 0;
		}
		$now_ts        = null === $now_ts ? time() : (int) $now_ts;
		$elapsed_days  = (int) floor( ( $now_ts - $anchor_ts ) / DAY_IN_SECONDS );
		$day_number    = $elapsed_days + 1;
		return max( 1, $day_number );
	}

	/**
	 * 'not_activated'    — no real anchor yet, nothing to show at all.
	 * 'value_report'     — Day 1–14 inclusive: the dedicated 14-day section.
	 * 'ongoing_impact'   — Day 15+: the retired 14-day framing is replaced
	 *                       by the ongoing "AICC Impact" surface (spec §4.7).
	 */
	public static function get_lifecycle_phase( $anchor_ts, $now_ts = null ) {
		$day = self::get_day_number( $anchor_ts, $now_ts );
		if ( $day <= 0 ) {
			return 'not_activated';
		}
		if ( $day <= self::WINDOW_DAYS ) {
			return 'value_report';
		}
		return 'ongoing_impact';
	}

	/** True only during Day 1–14 inclusive. */
	public static function is_within_window( $anchor_ts, $now_ts = null ) {
		return 'value_report' === self::get_lifecycle_phase( $anchor_ts, $now_ts );
	}

	/**
	 * NOT displayed anywhere (Production 21): no merchant-facing text prints
	 * this date, because the Plugin cannot tell a free promotional grant from
	 * a paid licence. Kept as pure date math with its tests; do not render it
	 * as a refund date (a source test fails if a dated refund sentence returns).
	 *
	 * UTC unix timestamp the first-14-days window (and the paid-purchase
	 * refund window of the Refund Policy §1) closes —
	 * always anchor + WINDOW_DAYS whole days, computed from the ORIGINAL
	 * activation anchor only. Never recomputed from "now" or from any
	 * later event, which is what makes it correctly un-resettable by a
	 * later renewal by construction, with no separate renewal-detection
	 * signal needed.
	 */
	public static function get_refund_window_end_ts( $anchor_ts ) {
		return (int) $anchor_ts + ( self::WINDOW_DAYS * DAY_IN_SECONDS );
	}
}
