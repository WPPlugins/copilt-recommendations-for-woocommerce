<?php
/**
 * Catalog-sync state: the server-side truth that keeps automatic sync
 * bounded, observable and non-overlapping.
 *
 * Why this exists (Owner Acceptance blocker, merchant 8992): the auto-sync
 * decision used to depend on ONE fact -- "has a sync ever recorded a count
 * greater than zero" -- so any attempt that legitimately recorded nothing
 * (an empty catalog, or any 2xx response with created+updated == 0) left
 * the answer permanently "never synced", and the page driver reloaded and
 * re-synced forever. The cure is not another special case in the driver; it
 * is an explicit, durable record of what happened to the last attempts:
 *
 *   idle             nothing wrong; auto-sync allowed (subject to backoff)
 *   empty            the catalog has no sync-eligible products. A LEGITIMATE
 *                    merchant state, not an error. Auto-sync is off until a
 *                    product lifecycle event says the catalog changed.
 *   needs_attention  automatic attempts failed MAX_FAILURES times in a row.
 *                    Stable. Only an explicit merchant Retry (or later
 *                    success) leaves it; nothing hammers the Backend.
 *
 * plus a per-store LEASE so two admin tabs, a page reload mid-sync, a cron
 * run and a product hook can never run overlapping bulk syncs.
 *
 * Everything is keyed by the Store ID (exactly like AICC_Onboarding's own
 * markers) so a store that reconnects as a different Backend store starts
 * from a clean record automatically.
 */

defined( 'ABSPATH' ) || exit;

class AICC_Sync_State {

	const STATE_OPTION = 'aicc_sync_state';
	const LEASE_OPTION = 'aicc_sync_lease';
	const CRON_HOOK    = 'aicc_catalog_reconcile';

	const STATUS_IDLE            = 'idle';
	const STATUS_EMPTY           = 'empty';
	const STATUS_NEEDS_ATTENTION = 'needs_attention';

	/** Consecutive failed attempts after which automatic retries stop for good. */
	const MAX_FAILURES = 3;

	/**
	 * Seconds to wait before the next AUTOMATIC attempt, indexed by how many
	 * consecutive failures have happened so far (0 = no wait for the first
	 * attempt). Exponential-ish and short: this only ever covers a transient
	 * Backend problem, after which the state becomes needs_attention.
	 */
	const BACKOFF_SECONDS = array( 0, 60, 300 );

	/** A lease not renewed for this long is considered abandoned (crashed/closed tab). */
	const LEASE_TTL = 120;

	/** Clock seam: tests move time to exercise backoff and lease expiry. */
	public static function now() {
		return (int) apply_filters( 'aicc_sync_state_now', time() );
	}

	private static function key( $base ) {
		return $base . '_' . AICC_API_Client::get_store_id();
	}

	// -----------------------------------------------------------------------
	// State ledger
	// -----------------------------------------------------------------------

	public static function get() {
		$raw = get_option( self::key( self::STATE_OPTION ), array() );
		$raw = is_array( $raw ) ? $raw : array();
		return array_merge(
			array(
				'status'          => self::STATUS_IDLE,
				'failures'        => 0,
				'last_error'      => '',
				'last_attempt_at' => 0,
				'empty_since'     => 0,
			),
			$raw
		);
	}

	private static function save( array $state ) {
		update_option( self::key( self::STATE_OPTION ), $state, false );
	}

	public static function is_empty() {
		return self::STATUS_EMPTY === self::get()['status'];
	}

	public static function is_needs_attention() {
		return self::STATUS_NEEDS_ATTENTION === self::get()['status'];
	}

	/** An unchanged catalog with nothing to sync: a stable, non-error state. */
	public static function record_empty() {
		$state                    = self::get();
		$state['status']          = self::STATUS_EMPTY;
		$state['failures']        = 0;
		$state['last_error']      = '';
		$state['last_attempt_at'] = self::now();
		$state['empty_since']     = $state['empty_since'] ? $state['empty_since'] : self::now();
		self::save( $state );
	}

	public static function record_success() {
		self::save( array(
			'status'          => self::STATUS_IDLE,
			'failures'        => 0,
			'last_error'      => '',
			'last_attempt_at' => self::now(),
			'empty_since'     => 0,
		) );
	}

	/**
	 * @param string $code network | backend_error | rejected | malformed | registration
	 */
	public static function record_failure( $code ) {
		$state                    = self::get();
		$state['failures']        = (int) $state['failures'] + 1;
		$state['last_error']      = (string) $code;
		$state['last_attempt_at'] = self::now();
		$state['empty_since']     = 0;
		$state['status']          = $state['failures'] >= self::MAX_FAILURES ? self::STATUS_NEEDS_ATTENTION : self::STATUS_IDLE;
		self::save( $state );
	}

	/**
	 * Evidence the catalog changed (a product lifecycle event): the ONLY
	 * thing that leaves the empty state automatically. Deliberately does not
	 * touch failures/needs_attention -- a product edit says nothing about the
	 * Backend having recovered, and must never re-open an unbounded retry.
	 *
	 * @return bool True if the empty state was cleared.
	 */
	public static function catalog_changed() {
		$state = self::get();
		if ( self::STATUS_EMPTY !== $state['status'] ) {
			return false;
		}
		$state['status']      = self::STATUS_IDLE;
		$state['empty_since'] = 0;
		self::save( $state );
		return true;
	}

	/** Earliest time the next automatic attempt is allowed, or 0 if now. */
	public static function next_allowed_at() {
		$state    = self::get();
		$failures = (int) $state['failures'];
		if ( $failures <= 0 || $failures >= self::MAX_FAILURES ) {
			return 0;
		}
		return (int) $state['last_attempt_at'] + self::BACKOFF_SECONDS[ min( $failures, count( self::BACKOFF_SECONDS ) - 1 ) ];
	}

	/**
	 * May an AUTOMATIC sync start right now? False for the stable states
	 * (empty, needs attention), while another sync holds the lease, and
	 * inside a failure's backoff window. A merchant's explicit Sync/Retry
	 * click never consults this.
	 *
	 * @param bool $holding_lease The caller already holds the lease (cron
	 *                            reconciliation / a continuing page batch).
	 */
	public static function auto_sync_allowed( $holding_lease = false ) {
		$state = self::get();
		if ( self::STATUS_EMPTY === $state['status'] || self::STATUS_NEEDS_ATTENTION === $state['status'] ) {
			return false;
		}
		if ( (int) $state['failures'] >= self::MAX_FAILURES ) {
			return false;
		}
		if ( ! $holding_lease && self::lease_active() ) {
			return false;
		}
		return self::now() >= self::next_allowed_at();
	}

	/**
	 * Single merchant-facing summary, reconstructed purely from stored
	 * truth (so a reload always agrees with the server).
	 *
	 * @return string synced | syncing | needs_attention | empty | idle
	 */
	public static function catalog_state() {
		if ( class_exists( 'AICC_Onboarding' ) && AICC_Onboarding::has_synced_catalog() ) {
			return 'synced';
		}
		if ( self::lease_active() ) {
			return 'syncing';
		}
		$status = self::get()['status'];
		if ( self::STATUS_NEEDS_ATTENTION === $status ) {
			return 'needs_attention';
		}
		if ( self::STATUS_EMPTY === $status ) {
			return 'empty';
		}
		return 'idle';
	}

	// -----------------------------------------------------------------------
	// Per-store lease (one bulk sync at a time)
	// -----------------------------------------------------------------------

	private static function lease_row() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lease row is read fresh on purpose (compare-and-swap lease).
		$value = $wpdb->get_var( $wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
			self::key( self::LEASE_OPTION )
		) );
		return array( $value, is_string( $value ) ? json_decode( $value, true ) : null );
	}

	public static function lease_active() {
		list( , $lease ) = self::lease_row();
		return is_array( $lease ) && (int) ( $lease['expires'] ?? 0 ) > self::now();
	}

	public static function get_lease_token() {
		list( , $lease ) = self::lease_row();
		return is_array( $lease ) ? (string) ( $lease['token'] ?? '' ) : '';
	}

	/**
	 * Atomically take the lease. The INSERT relies on the options table's
	 * unique option_name index (two concurrent requests cannot both insert);
	 * taking over an EXPIRED lease is a compare-and-swap on the exact stale
	 * value, so two racers cannot both win it either.
	 *
	 * @return string|false The lease token, or false if another sync holds it.
	 */
	public static function acquire_lease() {
		global $wpdb;
		$key    = self::key( self::LEASE_OPTION );
		$now    = self::now();
		$token  = wp_generate_password( 20, false );
		$value  = wp_json_encode( array( 'token' => $token, 'expires' => $now + self::LEASE_TTL ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic INSERT IGNORE of the sync lease row (compare-and-swap); an option API call would not be atomic.
		$inserted = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			$key,
			$value
		) );
		if ( 1 === (int) $inserted ) {
			wp_cache_delete( $key, 'options' );
			return $token;
		}

		list( $current_raw, $current ) = self::lease_row();
		if ( is_array( $current ) && (int) ( $current['expires'] ?? 0 ) > $now ) {
			return false; // A live sync holds it.
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-swap of the sync lease row.
		$swapped = $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
			$value,
			$key,
			(string) $current_raw
		) );
		if ( 1 === (int) $swapped ) {
			wp_cache_delete( $key, 'options' );
			return $token;
		}
		return false;
	}

	/** Extend our own lease between batches. False if it is no longer ours. */
	public static function renew_lease( $token ) {
		global $wpdb;
		list( $current_raw, $current ) = self::lease_row();
		if ( ! is_array( $current ) || '' === (string) $token || ! hash_equals( (string) ( $current['token'] ?? '' ), (string) $token ) ) {
			return false;
		}
		// 'seq' guarantees the new value always DIFFERS from the stored one:
		// MySQL reports 0 affected rows for an UPDATE that changes nothing,
		// which would make a renewal within the same second look like a lost
		// lease (a sync reporting "busy" against itself).
		$value   = wp_json_encode( array( 'token' => $current['token'], 'expires' => self::now() + self::LEASE_TTL, 'seq' => (int) ( $current['seq'] ?? 0 ) + 1 ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-swap of the sync lease row.
		$swapped = $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
			$value,
			self::key( self::LEASE_OPTION ),
			(string) $current_raw
		) );
		wp_cache_delete( self::key( self::LEASE_OPTION ), 'options' );
		return 1 === (int) $swapped;
	}

	public static function release_lease( $token ) {
		global $wpdb;
		list( $current_raw, $current ) = self::lease_row();
		if ( ! is_array( $current ) || '' === (string) $token || ! hash_equals( (string) ( $current['token'] ?? '' ), (string) $token ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- releases the sync lease only if it is still ours (compare-and-delete).
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
			self::key( self::LEASE_OPTION ),
			(string) $current_raw
		) );
		wp_cache_delete( self::key( self::LEASE_OPTION ), 'options' );
		return true;
	}
}
