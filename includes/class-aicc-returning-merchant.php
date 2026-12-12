<?php
defined( 'ABSPATH' ) || exit;

/**
 * Returning merchant: catching AICC up when a store with history regains an effective entitlement.
 *
 * Ending AICC access never deletes the merchant's data -- the Backend keeps the store's identity and
 * history (no automatic purge exists), and a store that reconnects from the same origin is adopted
 * under that same identity. What was missing is the GAP: while a store is not entitled the commercial
 * gate (AICC_Commercial_Gate) sends AICC nothing, so products created / edited / deleted and orders
 * placed / refunded in the meantime never reached the Backend, and nothing caught up on return.
 *
 * On a return -- the same license renewed, a reconnect after a disconnect, or a NEW license for the
 * same origin after a refund -- this class schedules ONE background reconcile that:
 *
 *   1. tombstones products that were deleted (or trashed) during the gap, from a small local ledger
 *      recorded only while dormant (the Backend has no "list my products" endpoint to diff against);
 *   2. resyncs the whole catalog through the existing, idempotent bulk-sync (creates, edits, price and
 *      stock changes, unpublishes all converge);
 *   3. ONLY if the merchant opted in to importing order history (or the store was grandfathered because
 *      its history was already imported): restarts the existing order-history backfill (idempotent
 *      upserts) over a window that covers the gap, so orders placed or refunded while away arrive. A
 *      store that is undecided or declined (or cancelled its import) gets NO order backfill; the
 *      dashboard offers the import instead.
 *
 * It NEVER fabricates shopper activity: no impression, click, conversion or attribution is created for
 * the inactive period -- orders are imported as orders, exactly as the first-time backfill does.
 * Every step is bounded (attempt budget with backoff), fail-soft (a Backend failure never reaches
 * WooCommerce), scoped to the current Backend store identity, and performs no network I/O at the
 * moment the entitlement is applied (it only schedules).
 */
class AICC_Returning_Merchant {

	const RECONCILE_HOOK = 'aicc_returning_reconcile';

	const STATE_OPTION   = 'aicc_returning_state';
	const LEDGER_OPTION  = 'aicc_returning_deleted';
	const DORMANT_OPTION = 'aicc_returning_dormant_since';

	/**
	 * Product ids remembered while dormant. Bounded. A bulk-sync only upserts, so it can NOT soft-delete a product that no longer exists
	 * in WooCommerce: ids beyond this cap are dropped and an `ledger_overflow` flag is recorded in the reconcile state so the gap is
	 * visible (closing it needs a Backend "snapshot and soft-delete the rest" operation, which does not exist yet).
	 */
	const LEDGER_MAX = 2000;
	const OVERFLOW_OPTION = 'aicc_returning_ledger_overflow';

	/** Consecutive tombstone failures (not 404) after which a pass stops hammering the Backend. */
	const TOMBSTONE_FAIL_LIMIT = 3;
	/** Pages one run may sync before it hands over to a follow-up run (resumable catalog cursor). */
	const CONTINUE_DELAY = 30;

	const MAX_ATTEMPTS    = 5;
	const BACKOFF_SECONDS = array( 60, 300, 900, 1800, 3600 );
	const START_DELAY     = 10;
	const STALE_RUN       = 600; // a 'running' reconcile older than this is a dead worker.
	const SYNC_PAGE_SIZE  = 50;
	const SYNC_PAGE_CAP   = 200;

	/** Lifecycle states in which AICC receives nothing (the store is, or may be, away). */
	const DORMANT_STATES = array(
		AICC_License_Client::STATE_REVOKED,
		AICC_License_Client::STATE_EXPIRED,
		AICC_License_Client::STATE_SUSPENDED,
		AICC_License_Client::STATE_ACTIVATION_REMOVED,
	);

	/** @var array|null What the entitlement looked like just before apply_entitlement() overwrote it. */
	private static $before = null;

	public static function init() {
		add_action( self::RECONCILE_HOOK, array( __CLASS__, 'run' ) );
		// Priority 5: ahead of AICC_Catalog::on_product_delete (10), which does nothing while dormant.
		add_action( 'before_delete_post', array( __CLASS__, 'on_before_delete_post' ), 5, 1 );
		add_action( 'trashed_post', array( __CLASS__, 'on_trashed_post' ), 5, 1 );
		add_action( 'untrashed_post', array( __CLASS__, 'on_untrashed_post' ), 5, 1 );
	}

	// -------------------------------------------------------------------------
	// Per-store storage (a different Backend store identity always starts clean)
	// -------------------------------------------------------------------------

	private static function store_id() {
		return class_exists( 'AICC_API_Client' ) ? (string) AICC_API_Client::get_store_id() : '';
	}

	private static function key( $base ) {
		return $base . '_' . self::store_id();
	}

	private static function has_history() {
		return '' !== self::store_id() && class_exists( 'AICC_Onboarding' ) && AICC_Onboarding::has_synced_catalog();
	}

	public static function get_reconcile_state() {
		if ( '' === self::store_id() ) {
			return array();
		}
		$raw = get_option( self::key( self::STATE_OPTION ), array() );
		return is_array( $raw ) ? $raw : array();
	}

	private static function save_state( array $state ) {
		update_option( self::key( self::STATE_OPTION ), $state, false );
	}

	/** True while a returning store's catch-up is queued or running (drives the dashboard's "welcome back" line). */
	public static function is_catching_up() {
		$st = self::get_reconcile_state();
		return in_array( $st['status'] ?? '', array( 'pending', 'running' ), true );
	}

	public static function get_deleted_ledger() {
		if ( '' === self::store_id() ) {
			return array();
		}
		$raw = get_option( self::key( self::LEDGER_OPTION ), array() );
		return is_array( $raw ) ? array_values( array_map( 'intval', $raw ) ) : array();
	}

	private static function save_ledger( array $ids ) {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( count( $ids ) > self::LEDGER_MAX ) {
			$ids = array_slice( $ids, -self::LEDGER_MAX );
			update_option( self::key( self::OVERFLOW_OPTION ), 1, false );
		}
		if ( empty( $ids ) ) {
			delete_option( self::key( self::LEDGER_OPTION ) );
			return;
		}
		update_option( self::key( self::LEDGER_OPTION ), $ids, false );
	}

	/** @internal For tests: wipes every option this class keeps for the CURRENT store identity. */
	public static function forget_everything_for_tests() {
		if ( '' !== self::store_id() ) {
			delete_option( self::key( self::STATE_OPTION ) );
			delete_option( self::key( self::LEDGER_OPTION ) );
			delete_option( self::key( self::DORMANT_OPTION ) );
			delete_option( self::key( self::OVERFLOW_OPTION ) );
		}
		self::$before = null;
	}

	// -------------------------------------------------------------------------
	// Noticing that the store went away / came back
	// -------------------------------------------------------------------------

	/** Remembers WHEN the store first stopped being entitled (never overwritten while it stays away). */
	public static function note_dormant( $reason ) {
		try {
			if ( '' === self::store_id() || is_array( get_option( self::key( self::DORMANT_OPTION ), null ) ) ) {
				return;
			}
			update_option( self::key( self::DORMANT_OPTION ), array( 'since' => time(), 'reason' => (string) $reason ), false );
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/** Called by AICC_License_Client::set_state() for every state it persists. */
	public static function on_state_set( $state ) {
		try {
			if ( in_array( $state, self::DORMANT_STATES, true ) ) {
				self::note_dormant( $state );
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/** Called by AICC_License_Client::apply_entitlement() BEFORE it overwrites the stored entitlement. */
	public static function capture_before() {
		try {
			self::$before = array(
				'state'   => (string) get_option( AICC_License_Client::STATE_OPTION, '' ),
				'updated' => (int) get_option( AICC_License_Client::STATE_UPDATED_OPTION, 0 ),
				'expires' => AICC_License_Client::get_expires_at(),
			);
		} catch ( \Throwable $e ) {
			self::$before = null;
		}
	}

	/**
	 * Called by apply_entitlement() AFTER the new state is persisted. Schedules (never runs) a reconcile
	 * when this application is a RETURN: the store is ACTIVE now and was previously not entitled.
	 */
	public static function after_entitlement_applied( $new_state ) {
		$before       = self::$before;
		self::$before = null;
		try {
			if ( AICC_License_Client::STATE_ACTIVE !== $new_state || '' === self::store_id() ) {
				return;
			}
			$gap = array();
			if ( is_array( $before ) ) {
				if ( in_array( $before['state'], self::DORMANT_STATES, true ) ) {
					$gap[] = $before['updated'] > 0 ? $before['updated'] : time();
				} elseif ( AICC_License_Client::STATE_ACTIVE === $before['state'] ) {
					// "Active" on paper, but its own expiry had passed: a renewal.
					$ts = AICC_License_Client::expires_at_timestamp( $before['expires'] );
					if ( null !== $ts && $ts <= time() ) {
						$gap[] = $ts;
					}
				}
			}
			$marker = get_option( self::key( self::DORMANT_OPTION ), null );
			if ( is_array( $marker ) && ! empty( $marker['since'] ) && in_array( $marker['reason'] ?? '', self::DORMANT_STATES, true ) ) {
				// Only a recorded lifecycle verdict counts; a lone Backend denial (propagation lag) never schedules a resync.
				$gap[] = (int) $marker['since'];
			}
			if ( empty( $gap ) && self::has_history() && ! empty( self::get_deleted_ledger() ) ) {
				// The gate was closed in a state outside the four above (a domain move, a pending confirmation ...): deletions were
				// recorded, so the store has a gap even though it did not pass through a dormant lifecycle state.
				$gap[] = time();
			}
			if ( empty( $gap ) ) {
				self::rearm_pending(); // a queued catch-up must never stay stranded just because this call was a routine refresh
				return; // first connect, or a routine refresh of a healthy store.
			}
			delete_option( self::key( self::DORMANT_OPTION ) );
			if ( ! self::has_history() ) {
				return; // nothing of this store is in AICC; the first-sync path owns it.
			}
			self::schedule( min( $gap ) );
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * R2 (directory profile): the merchant has just confirmed what AICC receives. A store that was upgraded over a connected build was PAUSED from the upgrade until now
	 * (nothing sent, catalogue and order events dropped), so everything that changed since $since (a UTC time, or a unix timestamp) is caught up exactly like a return after a
	 * lapse: ONE background reconcile (tombstones, whole-catalogue resync, and, only for a store that opted in to the order history import, a backfill over the gap).
	 * Idempotent (an already queued catch-up is kept), a no-op without a usable start time and for a store with nothing synced yet (the first-sync path owns that).
	 *
	 * @param string|int $since When the pause began.
	 */
	public static function after_ack( $since ) {
		try {
			$ts = is_numeric( $since ) ? (int) $since : (int) strtotime( (string) $since );
			if ( $ts <= 0 || '' === self::store_id() || ! self::has_history() ) {
				return;
			}
			self::schedule( $ts );
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/** Makes sure a queued (or dead 'running') catch-up has a cron event; never creates a second reconcile. */
	private static function rearm_pending() {
		$st = self::get_reconcile_state();
		if ( 'running' === ( $st['status'] ?? '' ) && ( time() - (int) ( $st['run_started_at'] ?? 0 ) ) >= self::STALE_RUN ) {
			wp_schedule_single_event( time() + self::START_DELAY, self::RECONCILE_HOOK ); // run() takes the dead worker's place and counts an attempt
			return;
		}
		if ( 'pending' === ( $st['status'] ?? '' ) && ! wp_next_scheduled( self::RECONCILE_HOOK ) ) {
			wp_schedule_single_event( time() + self::START_DELAY, self::RECONCILE_HOOK );
		}
	}

	private static function schedule( $gap_started_at ) {
		$st = self::get_reconcile_state();
		if ( in_array( $st['status'] ?? '', array( 'pending', 'running' ), true ) ) {
			// Already queued (or running): never a second one. Make sure it will actually fire.
			self::rearm_pending();
			return;
		}
		self::save_state( array(
			'status'         => 'pending',
			'gap_started_at' => (int) $gap_started_at,
			'scheduled_at'   => time(),
			'attempts'       => 0,
			'completed_at'   => null,
		) );
		if ( ! wp_next_scheduled( self::RECONCILE_HOOK ) ) {
			wp_schedule_single_event( time() + self::START_DELAY, self::RECONCILE_HOOK );
		}
	}

	// -------------------------------------------------------------------------
	// The deletion ledger (recorded only while dormant, only for a store with history)
	// -------------------------------------------------------------------------

	public static function on_before_delete_post( $post_id ) {
		try {
			if ( 'product' === get_post_type( $post_id ) ) {
				self::record_dormant_delete( $post_id );
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}

	public static function on_trashed_post( $post_id ) {
		self::on_before_delete_post( $post_id ); // a trashed product must not stay recommendable.
	}

	public static function on_untrashed_post( $post_id ) {
		try {
			if ( 'product' !== get_post_type( $post_id ) || '' === self::store_id() ) {
				return;
			}
			$ledger = self::get_deleted_ledger();
			$kept   = array_values( array_diff( $ledger, array( (int) $post_id ) ) );
			if ( count( $kept ) !== count( $ledger ) ) {
				self::save_ledger( $kept );
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}

	public static function record_dormant_delete( $product_id ) {
		if ( '' === self::store_id() || ! self::has_history() || AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return; // entitled: the normal hook sends the delete; no history: nothing to tombstone.
		}
		$ledger   = self::get_deleted_ledger();
		$ledger[] = (int) $product_id;
		self::save_ledger( $ledger );
	}

	// -------------------------------------------------------------------------
	// The reconcile (cron)
	// -------------------------------------------------------------------------

	public static function run() {
		try {
			$st = self::get_reconcile_state();
			if ( ! in_array( $st['status'] ?? '', array( 'pending', 'running' ), true ) ) {
				return;
			}
			if ( 'running' === $st['status'] ) {
				if ( ( time() - (int) ( $st['run_started_at'] ?? 0 ) ) < self::STALE_RUN ) {
					return; // another worker is on it.
				}
				// The previous worker died (timeout / OOM / kill -- not catchable). That attempt counts.
				$st['attempts'] = (int) ( $st['attempts'] ?? 0 ) + 1;
				if ( $st['attempts'] >= self::MAX_ATTEMPTS ) {
					$st['status'] = 'failed';
					unset( $st['run_started_at'] );
					self::save_state( $st );
					return;
				}
			}
			if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
				return; // away again: wait. The next return re-arms it (schedule() above).
			}
			$st['status']         = 'running';
			$st['run_started_at'] = time();
			self::save_state( $st );
			// Watchdog: if this process is killed, this event finds a stale 'running' state and takes over.
			if ( ! wp_next_scheduled( self::RECONCILE_HOOK ) ) {
				wp_schedule_single_event( time() + self::STALE_RUN + 60, self::RECONCILE_HOOK );
			}
			@set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- cron context, bounded by the page cap.

			$result = self::reconcile_now( $st );

			$st = array_merge( self::get_reconcile_state(), $result['summary'] );
			unset( $st['run_started_at'] );
			if ( 'lapsed' === $result['outcome'] ) {
				$st['status'] = 'pending'; // entitlement lapsed mid-run: no attempt consumed.
			} elseif ( 'partial' === $result['outcome'] ) {
				$st['status'] = 'pending'; // a large catalog continues from its cursor in a follow-up run: no attempt consumed.
				wp_clear_scheduled_hook( self::RECONCILE_HOOK );
				wp_schedule_single_event( time() + self::CONTINUE_DELAY, self::RECONCILE_HOOK );
			} elseif ( 'ok' === $result['outcome'] ) {
				$st['status']       = 'done';
				$st['completed_at'] = time();
				unset( $st['catalog_page'] );
				wp_clear_scheduled_hook( self::RECONCILE_HOOK ); // the watchdog is no longer needed
				self::save_state( $st );
				do_action( 'aicc_returning_merchant_reconciled', $st );
				return;
			} else {
				$st['attempts'] = (int) ( $st['attempts'] ?? 0 ) + 1;
				if ( $st['attempts'] >= self::MAX_ATTEMPTS ) {
					$st['status'] = 'failed';
				} else {
					$st['status'] = 'pending';
					$backoff      = self::BACKOFF_SECONDS[ min( $st['attempts'], count( self::BACKOFF_SECONDS ) ) - 1 ];
					if ( ! wp_next_scheduled( self::RECONCILE_HOOK ) ) {
						wp_schedule_single_event( time() + $backoff, self::RECONCILE_HOOK );
					}
				}
			}
			self::save_state( $st );
		} catch ( \Throwable $e ) {
			// Fail-soft: nothing here may ever reach WooCommerce. The attempt budget bounds retries.
			$st = self::get_reconcile_state();
			if ( 'running' === ( $st['status'] ?? '' ) ) {
				$st['attempts'] = (int) ( $st['attempts'] ?? 0 ) + 1;
				$st['status']   = $st['attempts'] >= self::MAX_ATTEMPTS ? 'failed' : 'pending';
				unset( $st['run_started_at'] );
				self::save_state( $st );
				if ( 'pending' === $st['status'] && ! wp_next_scheduled( self::RECONCILE_HOOK ) ) {
					wp_schedule_single_event( time() + 300, self::RECONCILE_HOOK );
				}
			}
		}
	}

	/** @return array{outcome:string, summary:array} outcome: ok | failed | lapsed */
	private static function reconcile_now( array $st ) {
		$catalog = AICC_Catalog::instance();
		$summary = array( 'tombstones_sent' => 0, 'tombstones_failed' => 0 );
		if ( get_option( self::key( self::OVERFLOW_OPTION ), 0 ) ) {
			$summary['ledger_overflow'] = true; // some deletions could not be remembered; see LEDGER_MAX
		}
		$failed  = false;

		// 1. Products deleted (or trashed) while away.
		$initial   = self::get_deleted_ledger();
		$remaining = array();
		$streak    = 0;
		foreach ( $initial as $product_id ) {
			$r = $catalog->send_tombstone( $product_id );
			if ( ! empty( $r['ok'] ) || 404 === (int) ( $r['code'] ?? 0 ) ) {
				$summary['tombstones_sent']++; // 404: the Backend never had it, or already dropped it.
				$streak = 0;
				continue;
			}
			$remaining[] = $product_id;
			$summary['tombstones_failed']++;
			if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
				break;
			}
			if ( ++$streak >= self::TOMBSTONE_FAIL_LIMIT ) {
				break; // the Backend is failing or denying: stop, keep the rest for the retry
			}
		}
		// Keep what could not be sent, plus anything recorded while this pass ran.
		$unprocessed = array_slice( $initial, $summary['tombstones_sent'] + $summary['tombstones_failed'] );
		self::save_ledger( array_merge( $remaining, $unprocessed, array_diff( self::get_deleted_ledger(), $initial ) ) );
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return array( 'outcome' => 'lapsed', 'summary' => $summary );
		}
		if ( ! empty( $remaining ) ) {
			$failed = true;
		}

		// 2. The whole catalog, through the existing idempotent bulk-sync, resumable by page cursor.
		$page_size = max( 1, (int) apply_filters( 'aicc_returning_merchant_page_size', self::SYNC_PAGE_SIZE ) );
		$page_cap  = max( 1, (int) apply_filters( 'aicc_returning_merchant_page_cap', self::SYNC_PAGE_CAP ) );
		$start     = max( 1, (int) ( $st['catalog_page'] ?? 1 ) );
		$lease = '';
		if ( $start > 1 ) {
			$lease = AICC_Sync_State::acquire_lease(); // continuation pages must present a lease
			if ( false === $lease ) {
				return array( 'outcome' => 'failed', 'summary' => $summary );
			}
		}
		$done_catalog = false;
		$last_page    = $start;
		for ( $page = $start; $page < $start + $page_cap; $page++ ) {
			$last_page = $page;
			$r         = $catalog->run_sync_page( $page, $page_size, 'manual', $lease );
			if ( 'not_connected' === $r['status'] ) {
				return array( 'outcome' => 'lapsed', 'summary' => $summary );
			}
			if ( 'empty' === $r['status'] ) {
				$done_catalog = true; // an empty catalog is a legitimate state, not a failure.
				break;
			}
			if ( 'ok' !== $r['status'] ) {
				$failed = true;
				break;
			}
			$summary['catalog_pages'] = $page;
			if ( ! empty( $r['data']['done'] ) ) {
				$done_catalog = true;
				break;
			}
			$lease = (string) ( $r['lease'] ?? '' );
		}
		if ( ! $failed && ! $done_catalog ) {
			// More products remain than one run covers: hand over to a follow-up run from the next page.
			if ( '' !== $lease ) {
				AICC_Sync_State::release_lease( $lease );
			}
			self::save_state( array_merge( self::get_reconcile_state(), array( 'catalog_page' => $last_page + 1 ) ) );
			return array( 'outcome' => 'partial', 'summary' => $summary );
		}
		if ( $failed && '' !== $lease ) {
			AICC_Sync_State::release_lease( $lease );
		}
		if ( $failed ) {
			unset( $st['catalog_page'] );
		}

		// 3. Orders placed / refunded while away: the existing order-history backfill, idempotent --
		//    but ONLY for a store that opted in to importing order history.
		if ( ! $failed && ! AICC_Historical_Backfill::is_opted_in( self::store_id() ) ) {
			$summary['backfill_status'] = 'skipped_not_opted_in';
		}
		if ( ! $failed && AICC_Historical_Backfill::is_opted_in( self::store_id() ) ) {
			$store_id = self::store_id();
			$gap_days = max( 0, (int) ceil( ( time() - (int) ( $st['gap_started_at'] ?? time() ) ) / DAY_IN_SECONDS ) );
			$months   = max( AICC_Historical_Backfill::DEFAULT_WINDOW_MONTHS, (int) ceil( $gap_days / 30 ) + 1 );
			$widen    = function ( $default ) use ( $months ) {
				return max( (int) $default, $months );
			};
			add_filter( 'aicc_historical_backfill_window_months', $widen );
			try {
				// Restart explicitly: a catalog sync that just finished may have RESUMED a run cancelled when the plan lapsed, with its old reference time.
				$started = AICC_Historical_Backfill::start( $store_id, true );
			} finally {
				remove_filter( 'aicc_historical_backfill_window_months', $widen );
			}
			$summary['backfill_status'] = (string) ( $started['status'] ?? '' );
			if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
				return array( 'outcome' => 'lapsed', 'summary' => $summary );
			}
		}

		return array( 'outcome' => $failed ? 'failed' : 'ok', 'summary' => $summary );
	}
}
