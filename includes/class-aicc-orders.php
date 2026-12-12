<?php
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'AICC_Minimiser', false ) ) {
	require_once __DIR__ . '/class-aicc-minimiser.php';
}

/**
 * Order and purchase sync.
 *
 * Responsibilities:
 *   - Save visitor identity to order meta at checkout (while request cookies are present).
 *   - Sync the structured order record to the backend on creation and every status change.
 *   - Hash customer email: sha256( store_id + lowercase( trim( email ) ) ).
 *     Raw email never leaves WordPress.
 */
class AICC_Orders {

	public function __construct() {
		// Classic shortcode checkout — passes $order_id.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_checkout_processed' ), 10, 1 );

		// Blocks / Store API checkout (WC 8.3+) — passes $order object directly.
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_store_api_checkout' ), 10, 1 );

		// Fires on every order status change — covers admin completions, payment callbacks, etc.
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 10, 1 );

		// Compatibility Blocker Remediation §4B: a FULL refund changes the
		// order's status to 'refunded' (wc_create_refund() calls
		// $order->update_status(), which fires woocommerce_order_status_changed
		// above -- already correctly re-synced and, since 'refunded' is in the
		// Backend's EXCLUDED_STATUSES, excluded from revenue entirely). A
		// PARTIAL refund does NOT change the order's status at all -- WooCommerce
		// fires this hook instead (confirmed against wc_create_refund() in
		// wc-order-functions.php), which the Plugin never listened for, so a
		// partially-refunded order was never re-synced and kept counting at its
		// full pre-refund total forever. See docs/attribution.md's former
		// "Known Limitation" section (now closed) for the full history.
		add_action( 'woocommerce_order_partially_refunded', array( $this, 'on_partially_refunded' ), 10, 2 );

		// Order delete lifecycle (runtime reconciliation round, 2026-08-24):
		// WooCommerce orders can be trashed, restored, or permanently deleted
		// while the Backend's copy silently lived on forever, overstating
		// every merchant-facing revenue/order-count metric. These three
		// hooks are WooCommerce's own stable, storage-agnostic APIs -- fired
		// identically by both the HPOS data store
		// (OrdersTableDataStore::delete()/trash_order()) and the legacy CPT
		// one (Abstract_WC_Order_Data_Store_CPT::delete()), confirmed by
		// reading both classes directly rather than assumed. Do NOT use raw
		// WP post hooks alone (before_delete_post/wp_trash_post) -- HPOS
		// does not route order deletion through wp_delete_post() when the
		// orders table is authoritative and sync is disabled (see this
		// session's own earlier HPOS order-cleanup lesson: `wp post delete`
		// is a silent no-op for HPOS orders for the exact same reason).
		//
		// woocommerce_before_delete_order fires with the order STILL fully
		// readable (about to be permanently removed) -- see
		// on_before_permanent_delete()'s own docblock for the tombstone design.
		add_action( 'woocommerce_before_delete_order', array( $this, 'on_before_permanent_delete' ), 10, 2 );

		// woocommerce_trash_order fires AFTER the order's status column is
		// already persisted as 'trash' (OrdersTableDataStore::trash_order()
		// sets it via a direct $wpdb->update(), bypassing $order->save() and
		// therefore woocommerce_order_status_changed entirely -- confirmed
		// by reading that method directly, not assumed). A plain resync
		// through the existing sync_order() pipeline is sufficient: the
		// Backend now excludes status="trash" from every revenue/count query
		// exactly like cancelled/refunded/failed (see EXCLUDED_STATUSES).
		add_action( 'woocommerce_trash_order', array( $this, 'on_trash' ), 10, 1 );

		// Restore from trash. HPOS's untrash_order() restores via a genuine
		// $order->set_status($previous_status); $order->save() call, which
		// already fires woocommerce_order_status_changed through the normal
		// status_transition() flow -- on_status_changed() above already
		// re-syncs it for free, no new HPOS-specific listener needed. The
		// LEGACY CPT path is different: it restores via WordPress's own
		// wp_untrash_post() (WC's wp_untrash_post_status filter only
		// corrects which status it's restored TO), which never touches
		// WC_Order::save() and therefore never fires
		// woocommerce_order_status_changed at all -- confirmed by reading
		// class-wc-post-data.php directly. untrashed_post is WordPress's own
		// hook for this, firing AFTER the restore is fully persisted (unlike
		// woocommerce_untrash_order, which fires BEFORE -- reading the order
		// there would still see status='trash'), so wc_get_order() here is
		// safe to call immediately.
		add_action( 'untrashed_post', array( $this, 'on_untrashed_post' ), 10, 1 );

		// Deferred dispatch target for send_to_backend() -- see that method's
		// own docblock for why this exists.
		// 3 accepted args (was 2): the 3rd, $attempt, only ever arrives on a
		// SELF-SCHEDULED retry (see schedule_delete_tombstone_retry()) -- an
		// already-queued 2-arg job from before this change still dispatches
		// correctly, since PHP simply applies dispatch_order_sync()'s own
		// default value ($attempt = 1) for the missing 3rd parameter.
		add_action( 'aicc_dispatch_order_sync', array( $this, 'dispatch_order_sync' ), 10, 3 );
	}

	// -------------------------------------------------------------------------
	// Hooks
	// -------------------------------------------------------------------------

	/**
	 * Stage 6 fail-soft boundary: all three hooks below fire synchronously
	 * inside WooCommerce's own checkout/order-status-change flow (classic
	 * checkout, Store API/Blocks checkout, and every admin/gateway-driven
	 * status transition respectively). An uncaught PHP exception/error
	 * anywhere in this class's own call chain -- $order->save(), a
	 * third-party hook riding along on the same order object, random_bytes()
	 * in AICC_API_Client::get_credential() -- would otherwise propagate
	 * straight up through WooCommerce and abort the shopper's request. Each
	 * handler's entire body is wrapped in AICC_Fail_Soft::attempt() so that
	 * can never happen: on failure, a bounded diagnostic is logged and
	 * WooCommerce's own flow continues exactly as if this handler had done
	 * nothing at all.
	 */
	public function on_checkout_processed( $order_id ) {
		AICC_Fail_Soft::attempt( 'orders:on_checkout_processed', function () use ( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				return;
			}
			$this->attach_visitor_identity( $order );
			$this->sync_order( $order );
		} );
	}

	public function on_store_api_checkout( $order ) {
		AICC_Fail_Soft::attempt( 'orders:on_store_api_checkout', function () use ( $order ) {
			if ( ! $order instanceof WC_Order ) {
				return;
			}
			$this->attach_visitor_identity( $order );
			$this->sync_order( $order );
		} );
	}

	public function on_status_changed( $order_id ) {
		AICC_Fail_Soft::attempt( 'orders:on_status_changed', function () use ( $order_id ) {
			if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
				return;
			}
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				return;
			}
			$this->sync_order( $order );
		} );
	}

	/**
	 * $refund_id is unused -- re-syncing the parent order (which re-reads its
	 * own now-current get_total_refunded() fresh) is all that's needed;
	 * nothing about the refund object itself is sent separately.
	 *
	 * Independent-review finding (Compatibility Blocker Remediation §13):
	 * wc_create_refund() fires 'woocommerce_order_partially_refunded' BEFORE
	 * its own $order->set_date_modified(time()); $order->save() call (see
	 * wc-order-functions.php) -- the refund object itself is already saved
	 * by this point, so get_total_refunded() below is already correct, but
	 * $order->get_date_modified() is still the STALE pre-refund value. Since
	 * _upsert_order()'s freshness boundary accepts ties (>=, not >), sending
	 * that stale timestamp doesn't stop THIS sync from landing, but it does
	 * leave the stored row's freshness fingerprint no newer than before --
	 * an unrelated, coincidentally-reordered later-arriving event carrying
	 * that same or a later timestamp could then overwrite this correct net
	 * total with a stale gross one. Explicitly bumping date_modified here
	 * (matching the exact call wc_create_refund() itself makes moments
	 * later anyway -- not new semantics, just done from where this method
	 * can guarantee its own payload captures it) closes that race. Same
	 * established pattern as attach_visitor_identity() above, which already
	 * calls $order->save() before its own sync_order() call.
	 */
	public function on_partially_refunded( $order_id, $refund_id ) {
		AICC_Fail_Soft::attempt( 'orders:on_partially_refunded', function () use ( $order_id ) {
			if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
				return;
			}
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				return;
			}
			if ( ! AICC_Historical_Backfill::live_order_sync_allowed_for_order( $order ) ) {
				AICC_Historical_Backfill::note_live_sync_skipped( 'partial_refund' );
				return; // pre-connection order and no import opt-in: leave it (and its modified date) alone.
			}
			$order->set_date_modified( time() );
			$order->save();
			$this->sync_order( $order );
		} );
	}

	/**
	 * Order delete lifecycle: permanent deletion. Order data is still fully
	 * valid at this point (WooCommerce passes the live $order object; the
	 * physical delete happens after this hook returns) -- built into a
	 * tombstone payload (is_deleted=true) via the SAME sync_order()/
	 * build_order_payload() pipeline as every other sync, not a separate
	 * endpoint. date_modified is explicitly bumped to "now" (in memory only
	 * -- never saved, since the order is about to be gone) so this tombstone
	 * always wins the Backend's existing date_modified freshness comparison
	 * against any older, in-flight normal resync -- the same technique
	 * on_partially_refunded() above already uses, now closing the
	 * corresponding "stale sync resurrects a newer deletion" race for delete.
	 */
	public function on_before_permanent_delete( $order_id, $order ) {
		AICC_Fail_Soft::attempt( 'orders:on_before_permanent_delete', function () use ( $order ) {
			if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
				return;
			}
			if ( ! $order instanceof WC_Order ) {
				return;
			}
			if ( ! AICC_Historical_Backfill::live_order_sync_allowed_for_order( $order ) ) {
				AICC_Historical_Backfill::note_live_sync_skipped( 'order_delete' );
				return;
			}
			$order->set_date_modified( time() );
			$payload = self::build_order_payload( $order, true );
			$this->send_to_backend( '/v1/orders/sync', $payload );
		} );
	}

	/**
	 * Order delete lifecycle: trash. See this method's own registration
	 * comment in __construct() for why a plain resync (rather than a
	 * dedicated trash endpoint) is correct and sufficient here.
	 */
	public function on_trash( $order_id ) {
		AICC_Fail_Soft::attempt( 'orders:on_trash', function () use ( $order_id ) {
			if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
				return;
			}
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				return;
			}
			$this->sync_order( $order );
		} );
	}

	/**
	 * Order delete lifecycle: restore from trash, legacy CPT-storage path
	 * only. See this method's own registration comment in __construct() for
	 * why the HPOS path needs no separate listener here.
	 */
	public function on_untrashed_post( $post_id ) {
		AICC_Fail_Soft::attempt( 'orders:on_untrashed_post', function () use ( $post_id ) {
			if ( get_post_type( $post_id ) !== 'shop_order' ) {
				return;
			}
			if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
				return;
			}
			$order = wc_get_order( $post_id );
			if ( ! $order instanceof WC_Order ) {
				return;
			}
			$this->sync_order( $order );
		} );
	}

	// -------------------------------------------------------------------------
	// Visitor identity
	// -------------------------------------------------------------------------

	/**
	 * Read aci_vid / aci_sid directly from $_COOKIE and persist to order meta.
	 *
	 * Called during the checkout request while the browser cookies are still present.
	 * We bypass AICC_Visitor::get_visitor_id() here because the visitor class's
	 * set_cookies() skips AJAX and REST contexts, leaving $_COOKIE unpopulated on
	 * fresh sessions in those contexts. Reading $_COOKIE directly is authoritative:
	 * the browser always sends cookies it holds for the domain, regardless of context.
	 */
	private function attach_visitor_identity( WC_Order $order ) {
		// WordPress.org build (guidelines 7 and 9): the visitor and session ids are written to the order only when the merchant has switched shopper tracking
		// on AND this shopper explicitly allowed "statistics" (AICC_Consent::tracking_allowed() in strict mode). Otherwise the order carries no AICC identifier.
		if ( AICC_Settings::explicit_shopper_optin_required() && ! AICC_Consent::tracking_allowed() ) {
			return;
		}
		$visitor_cookie = AICC_Visitor::VISITOR_COOKIE; // 'aci_vid'
		$session_cookie = AICC_Visitor::SESSION_COOKIE; // 'aci_sid'

		$visitor_id = isset( $_COOKIE[ $visitor_cookie ] )
			? sanitize_text_field( wp_unslash( $_COOKIE[ $visitor_cookie ] ) )
			: '';

		$session_id = isset( $_COOKIE[ $session_cookie ] )
			? sanitize_text_field( wp_unslash( $_COOKIE[ $session_cookie ] ) )
			: '';

		// only an id with the format of one made by this plugin is stored (a tampered cookie is not).
		$visitor_id = AICC_Minimiser::valid_id( $visitor_id );
		$session_id = AICC_Minimiser::valid_id( $session_id );
		if ( $visitor_id ) {
			$order->update_meta_data( '_aicc_visitor_id', $visitor_id );
		}
		if ( $session_id ) {
			$order->update_meta_data( '_aicc_session_id', $session_id );
		}
		if ( $visitor_id || $session_id ) {
			$order->save();
		}
	}

	// -------------------------------------------------------------------------
	// Core sync
	// -------------------------------------------------------------------------

	private function sync_order( WC_Order $order ) {
		if ( ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
			return;
		}
		// Historical order data leaves the store only through the opted-in import: without that
		// opt-in, an order created before the commercial connection is never live-synced, whatever
		// changed about it. Orders created after the connection sync exactly as before.
		if ( ! AICC_Historical_Backfill::live_order_sync_allowed_for_order( $order ) ) {
			AICC_Historical_Backfill::note_live_sync_skipped( 'order_sync' );
			return;
		}

		$payload = self::build_order_payload( $order );
		$this->send_to_backend( '/v1/orders/sync', $payload );
	}

	// -------------------------------------------------------------------------
	// Payload builder
	// -------------------------------------------------------------------------

	/**
	 * Public + static (Stage 5): reused as-is by AICC_Historical_Backfill's job
	 * driver, so live sync and historical backfill can never drift into two
	 * different payload shapes. Uses no instance state — only the passed-in
	 * $order and AICC_API_Client's own static accessors — so making it static
	 * changes nothing about its existing behavior at this file's own call site.
	 */
	public static function build_order_payload( WC_Order $order, $is_deleted = false ) {
		$store_id = AICC_API_Client::get_store_id();

		// Email: sha256( store_id + lowercase( trim( email ) ) ) — raw email stays in WP.
		$email      = $order->get_billing_email();
		$email_hash = '';
		if ( ! empty( $email ) && ! empty( $store_id ) ) {
			$email_hash = hash( 'sha256', $store_id . strtolower( trim( $email ) ) );
		}

		// Visitor identity is read from order meta (saved during checkout POST).
		$visitor_id = $order->get_meta( '_aicc_visitor_id' ) ?: null;
		$session_id = $order->get_meta( '_aicc_session_id' ) ?: null;
		// WordPress.org build (guideline 9): data minimisation. The service needs none of the customer id, the email hash or the billing country to learn which products are
		// bought together, so none of them is sent (and no hash of anything personal replaces them). The visitor and session ids go only while shopper tracking is switched on.
		$minimise = AICC_Settings::minimise_order_payload();
		if ( $minimise ) {
			$email_hash = '';
			if ( ! AICC_Settings::shopper_tracking_switch_on() ) {
				$visitor_id = null;
				$session_id = null;
			} else {
				// Consent is the shopper's CURRENT choice, and only a request that carries the shopper's own cookies can show it (the checkout request). A resync, a status-change
				// sync, a queued retry, a cron job or the historical import has no such request, so it cannot prove current consent and sends no id (fail closed): an id stored at
				// checkout is never replayed after the shopper has withdrawn. An id is sent only when this request allows statistics now AND its own cookie is the stored id.
				$aicc_cookie_v = isset( $_COOKIE[ AICC_Visitor::VISITOR_COOKIE ] ) ? AICC_Minimiser::valid_id( sanitize_text_field( wp_unslash( $_COOKIE[ AICC_Visitor::VISITOR_COOKIE ] ) ) ) : '';
				$aicc_cookie_s = isset( $_COOKIE[ AICC_Visitor::SESSION_COOKIE ] ) ? AICC_Minimiser::valid_id( sanitize_text_field( wp_unslash( $_COOKIE[ AICC_Visitor::SESSION_COOKIE ] ) ) ) : '';
				$aicc_now_ok   = AICC_Consent::tracking_allowed();
				$visitor_id    = ( $aicc_now_ok && '' !== $aicc_cookie_v && $aicc_cookie_v === (string) $visitor_id ) ? $visitor_id : null;
				$session_id    = ( $aicc_now_ok && '' !== $aicc_cookie_s && $aicc_cookie_s === (string) $session_id ) ? $session_id : null;
			}
		}

		$items = array();
		foreach ( $order->get_items() as $item ) {
			/** @var WC_Order_Item_Product $item */
			$variation_id = $item->get_variation_id();
			$items[] = array(
				'external_product_id' => (string) $item->get_product_id(),
				'variation_id'        => $variation_id ? (string) $variation_id : null,
				'name'                => $item->get_name(),
				'quantity'            => (int) $item->get_quantity(),
				'subtotal'            => (float) $item->get_subtotal(),
			);
		}

		$date_created  = $order->get_date_created();
		$date_modified = $order->get_date_modified();
		$wp_user_id    = (int) $order->get_customer_id();

		// Compatibility Blocker Remediation §4A/§4B: `total` now always means
		// CURRENT NET revenue, not the original gross order total --
		// consistent with this doc's own opening principle ("the system
		// should never inflate merchant revenue impact") and with how a FULLY
		// refunded order was already treated (excluded from revenue entirely
		// -- net $0). get_total_refunded() is WooCommerce's own running sum
		// across every refund object linked to this order (0.0 for an order
		// that has never been refunded), so this is a no-op for the
		// overwhelming common case and only changes anything for an order
		// that actually has a refund on it. total_refunded is sent alongside
		// purely as an audit trail -- see Order.total_refunded's own comment
		// on the Backend side; nothing computes against it there.
		$total_refunded = (float) $order->get_total_refunded();

		$payload = array(
			'store_id'          => $store_id,
			'external_order_id' => (string) $order->get_id(),
			'visitor_id'        => $visitor_id,
			'session_id'        => $session_id,
			'wp_user_id'        => $wp_user_id > 0 ? $wp_user_id : null,
			'email_hash'        => $email_hash ?: null,
			'total'             => (float) $order->get_total() - $total_refunded,
			'total_refunded'    => $total_refunded,
			'currency'          => $order->get_currency(),
			'country'           => $order->get_billing_country(),
			'status'            => $order->get_status(),
			'ordered_at'        => $date_created ? $date_created->format( 'c' ) : gmdate( 'c' ),
			// WooCommerce's own get_date_modified() — the freshness signal the
			// Backend's canonical upsert boundary compares against (Stage 5:
			// alembic/versions/stage5_orders_date_modified.py). Sent on every
			// live sync from this point on, not just from the backfill job
			// driver, so the shared boundary works symmetrically for both.
			'date_modified'     => $date_modified ? $date_modified->format( 'c' ) : null,
			// Order delete lifecycle: true only for the permanent-delete
			// tombstone sync (on_before_permanent_delete() below); false
			// (the default) for every normal live sync, matching every other
			// existing caller of this method unchanged.
			'is_deleted'        => (bool) $is_deleted,
			'items'             => $items,
		);
		if ( $minimise ) {
			// Omitted (the Backend schema makes them optional / defaulted), not sent as null or as a stand-in value.
			unset( $payload['wp_user_id'], $payload['email_hash'], $payload['country'] );
			if ( null === $payload['visitor_id'] ) {
				unset( $payload['visitor_id'] );
			}
			if ( null === $payload['session_id'] ) {
				unset( $payload['session_id'] );
			}
		}
		return $payload;
	}

	// -------------------------------------------------------------------------
	// HTTP — deferred via Action Scheduler so checkout can never wait on it
	// -------------------------------------------------------------------------

	/**
	 * Stage 6 finding: this used to call wp_remote_post() directly with
	 * 'blocking' => false, on the theory that a non-blocking request adds no
	 * latency. Real-browser checkout testing with the Backend deliberately
	 * hung (TCP accepting the connection but never responding -- the
	 * realistic "Backend is slow/overloaded" failure mode, not just "Backend
	 * is down") proved that assumption wrong: WordPress's HTTP API still
	 * waits for the full configured timeout before wp_remote_post() returns,
	 * even with blocking => false -- it only skips reading the response
	 * body, not the connection/wait itself. That meant a hung Backend still
	 * added real, synchronous seconds to checkout, directly on the path this
	 * plugin's own contract says must never depend on it (see
	 * docs/compatibility-contract-and-risk-model.md §2.4).
	 *
	 * Deferring via Action Scheduler hands off to a cheap, durable job-queue
	 * write and returns immediately; the actual HTTP request happens in a
	 * separate, later Action Scheduler run, so no amount of Backend slowness
	 * can ever reach the checkout response. This is the SAME mechanism (not
	 * merely "mirrors") the Historical Backfill feature already uses
	 * (class-aicc-historical-backfill.php's schedule_next_tick()) -- an
	 * earlier version of this fix used raw wp_schedule_single_event()
	 * instead, which an independent review correctly flagged: raw WP-Cron
	 * single events (a) silently no-op if an identical hook+args pair is
	 * already scheduled within the same ~10-minute window, with no error
	 * returned, and (b) have no admin-visible queue or retry -- Action
	 * Scheduler (a hard dependency via WooCommerce) has neither problem and
	 * is the established precedent one file away, so this now uses that
	 * instead of introducing a second, weaker deferral primitive.
	 */
	private function send_to_backend( $path, $body ) {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'aicc_dispatch_order_sync', array( $path, $body ), 'ai-commerce-copilot' );
			return;
		}
		// Action Scheduler is bundled with WooCommerce (a hard dependency of
		// this plugin), so this should never be reached in practice -- kept
		// only as a fail-soft fallback, matching schedule_next_tick()'s own
		// defensive function_exists() guard.
		wp_schedule_single_event( time(), 'aicc_dispatch_order_sync', array( $path, $body ) );
	}

	/**
	 * Permanent-delete tombstone durability (runtime durability closure
	 * round, 2026-08-24). Root cause: this method's dispatch payload
	 * ($body) is ALREADY fully durable by the time it reaches here --
	 * as_enqueue_async_action() (send_to_backend() below) writes it into
	 * Action Scheduler's own persistent wp_actionscheduler_actions storage
	 * SYNCHRONOUSLY inside on_before_permanent_delete(), before the
	 * WooCommerce order is physically deleted. This method's own AS job
	 * NEVER needs to re-read the WooCommerce order -- it already doesn't
	 * (everything it needs is baked into $body). An earlier report of this
	 * project incorrectly concluded a Backend-outage-timed permanent-delete
	 * dispatch failure was unrecoverable "because the order can no longer
	 * be re-read from WordPress" -- that reasoning was wrong; the real gap
	 * was that a failed delivery was never retried at all, for an entirely
	 * different reason: AICC_Fail_Soft::attempt() below never re-throws, so
	 * Action Scheduler always sees this callback "complete" successfully
	 * (confirmed by reading ActionScheduler_Abstract_QueueRunner::
	 * process_action() directly -- mark_complete() runs whenever execute()
	 * returns without throwing), and even a thrown exception wouldn't help:
	 * ActionScheduler_DBStore::mark_failure() just sets status='failed'
	 * with no automatic re-scheduling of any kind (confirmed by reading it
	 * directly) -- Action Scheduler has no built-in retry-on-failure at
	 * all. AICC_Dispatch_Health (this file's own sibling) already
	 * documents this exact gap in its own class docblock for every dispatch
	 * call site in this plugin.
	 *
	 * Every OTHER sync type (status changes, refunds, trash, restore) is
	 * self-healing without any retry logic: a merchant's order keeps
	 * changing state, and each new state naturally re-triggers a fresh
	 * sync attempt, which is exactly what "Resync Recent Orders" (Historical
	 * Backfill) also recovers via rediscovery. A permanently deleted order
	 * is the ONE case with no natural future re-trigger and nothing left in
	 * WordPress to rediscover -- so it is the one case that specifically
	 * needs its own bounded, self-scheduled retry, added narrowly here
	 * rather than for every dispatch (deletes are rare; broadening this to
	 * every sync type would reintroduce the exact AS-queue-occupancy risk
	 * this file's own 5s-timeout comment above already found and fixed for
	 * a hung Backend).
	 */
	const DELETE_TOMBSTONE_MAX_ATTEMPTS = 5;
	// Growing backoff, index 0 unused (attempt 1 is the original, un-retried
	// dispatch) -- delay before attempt N+1 after attempt N fails. Spans
	// ~15h total across 4 retries, long enough to survive a real "temporary"
	// outage without retrying forever.
	const DELETE_TOMBSTONE_BACKOFF_SECONDS = array( 0, 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS, 2 * HOUR_IN_SECONDS, 12 * HOUR_IN_SECONDS );

	public function dispatch_order_sync( $path, $body, $attempt = 1 ) {
		AICC_Fail_Soft::attempt( 'orders:dispatch_order_sync', function () use ( $path, $body, $attempt ) {
			// Commercial dormancy, dispatcher layer: a job queued while the
			// store was entitled must not write after the entitlement is
			// lost, and this public hook must never become a way to post an
			// arbitrary path. Dropped silently (no dispatch-failure is
			// recorded -- this is not a Backend outage); the order is
			// re-sent by the next live sync or the historical backfill.
			if ( '/v1/orders/sync' !== $path || ! AICC_Commercial_Gate::merchant_data_writes_allowed() ) {
				return;
			}
			// Send-time check (the chokepoint every queued job passes through, including jobs queued
			// before this rule existed and tombstone retries): a pre-connection order without an
			// import opt-in is dropped here, whatever queued it.
			// Directory profile: a job queued by an older build is re-minimised here, whatever queued it (no customer id, email hash or country; ids only when allowed).
			$body       = AICC_Minimiser::order_body( $body );
			if ( null === $body ) {
				return; // a malformed queued job (directory profile) is cancelled: nothing is sent, nothing is recorded as an outage.
			}
			// Final outbound boundary (round 2): whatever queued this job and whatever the filter says, no optional id leaves unless this very request proves current consent.
			$body = AICC_Minimiser::final_order_body( $body );
			if ( null === $body ) {
				return;
			}
			$ordered_ts = is_array( $body ) ? AICC_Minimiser::timestamp( isset( $body['ordered_at'] ) ? $body['ordered_at'] : null ) : 0;
			if ( ! AICC_Historical_Backfill::live_order_sync_allowed( $ordered_ts ) ) {
				AICC_Historical_Backfill::note_live_sync_skipped( 'queued_job' );
				return;
			}
			$base_url = $this->get_backend_base_url();
			if ( empty( $base_url ) ) {
				return;
			}

			// Stage 6 correctness audit (independent-review-driven): this ran
			// entirely inside a separate Action Scheduler request, off the
			// checkout path, so a first pass reasoned "no shopper waits on
			// this, so timeout can be long" and set it to 30s, matching
			// Historical Backfill's own precedent. A real burst/outage
			// experiment against this exact site proved that reasoning
			// incomplete: Action Scheduler's own per-run processing budget
			// (ActionScheduler_Abstract_QueueRunner::get_time_limit(), 30s by
			// default) and its DEFAULT of exactly 1 concurrent batch
			// (get_allowed_concurrent_batches(), also confirmed by reading
			// that same source) mean a hung Backend's dispatch can occupy
			// Action Scheduler's *entire* shared, non-group-isolated queue
			// for the full timeout -- delaying unrelated native WooCommerce
			// background actions (verified: a burst of 8 hung dispatches took
			// ~241s to drain in one run, and each action's own log showed
			// real "PHP Fatal error: Maximum execution time of 30 seconds
			// exceeded" crashes from THIS SAME session's earlier real-browser
			// testing, wherever WP-Cron's own request happened to run under a
			// non-zero max_execution_time -- 30s being a common real-world
			// PHP default, this 30s timeout was racing that ceiling and
			// sometimes losing). Reduced to 5s: still 2.5x this plugin's
			// synchronous-path timeout (enough margin for a merely-slow, not
			// hung, real Backend), while bounding worst-case single-action
			// occupancy to a small fraction of Action Scheduler's own 30s
			// per-run budget and leaving a wide safety margin below common
			// PHP execution-time ceilings. See
			// docs/stage6-fail-soft-hard-gate-e2e-results.md for the
			// before/after burst-drain measurement.
			//
			// Stage 8 (final launch hardening): 'blocking' => false meant
			// this call site could never detect a genuine dispatch failure
			// at all -- not "swallowed by AICC_Fail_Soft", the response was
			// never read in the first place. A live order sync silently
			// dropped during a Backend outage permanently undercounts the
			// Backend's own merchant-facing dashboard (orders_count /
			// orders_revenue in GET /v1/dashboard/summary), with zero
			// signal to the merchant and no automatic recovery. Switched to
			// 'blocking' => true so the real response/WP_Error becomes
			// inspectable below -- re-verified, not merely assumed safe,
			// against the exact AS-queue-occupancy risk documented above:
			// a real burst test (see docs/stage8-dispatch-health-burst-test-results.md)
			// confirmed 'blocking' => false never actually returned early
			// under a hung Backend in the first place -- WordPress's HTTP
			// API waits out the connect/timeout regardless of the blocking
			// flag (the same finding already on record in Stage 6's own
			// doc, finding 2) -- so 'blocking' => true adds no new
			// AS-queue-occupancy risk beyond what this call site already
			// had. Timeout unchanged at 5s.
			$response = wp_remote_post( $base_url . $path, array(
				'timeout'  => 5,
				'blocking' => true,
				'headers'  => AICC_API_Client::get_auth_headers( array( 'Content-Type' => 'application/json' ) ),
				'body' => wp_json_encode( $body ),
			) );

			// Bounded, cheap failure counter (AICC_Dispatch_Health) -- never
			// an unbounded log, never PII. Feeds the "Resync Recent Orders"
			// notice on the Copilt admin page (class-aicc-settings.php).
			$failed = is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) >= 400;
			if ( $failed ) {
				AICC_Dispatch_Health::record_failure( 'order_sync' );

				// Permanent-delete tombstone durability: see this method's
				// own docblock. $body itself (not just its is_deleted flag)
				// is exactly what gets replayed, byte-for-byte, on a retry --
				// captured once, synchronously, before the order was
				// deleted, so no WordPress order re-read is ever needed here.
				if ( ! empty( $body['is_deleted'] ) && $attempt < self::DELETE_TOMBSTONE_MAX_ATTEMPTS ) {
					$this->schedule_delete_tombstone_retry( $path, $body, $attempt );
				}
			}

			if ( AICC_Settings::get( 'debug_mode' ) === '1' ) {
				wc_get_logger()->debug(
					sprintf(
						'[orders] %s sync | order #%s | status=%s | items=%d%s',
						$failed ? 'FAILED' : 'completed',
						$body['external_order_id'],
						$body['status'],
						count( $body['items'] ),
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

	/**
	 * Schedules exactly one future retry of an already-captured delete
	 * tombstone. Reuses the SAME hook ('aicc_dispatch_order_sync', the
	 * existing durable job type -- no new hook, no new endpoint, no new
	 * ordering system) via Action Scheduler's own single-action scheduling
	 * primitive (as_schedule_single_action() -- the same underlying
	 * mechanism as_enqueue_async_action() itself calls with delay=0), just
	 * with a future timestamp and an incremented $attempt. $path/$body are
	 * replayed byte-for-byte -- $body's own date_modified was already
	 * stamped once, synchronously, in on_before_permanent_delete(), before
	 * the order was deleted, so every retry (including this one) carries
	 * the exact same freshness fingerprint and is safely idempotent against
	 * the Backend's existing date_modified upsert comparison, no matter how
	 * many attempts it takes or how much time passes.
	 */
	private function schedule_delete_tombstone_retry( $path, $body, $attempt ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return; // Same defensive guard as send_to_backend() above.
		}
		$next_attempt  = $attempt + 1;
		$backoff_table = self::DELETE_TOMBSTONE_BACKOFF_SECONDS;
		$last_index    = count( $backoff_table ) - 1;
		$delay         = $backoff_table[ min( $next_attempt - 1, $last_index ) ];
		as_schedule_single_action(
			time() + $delay,
			'aicc_dispatch_order_sync',
			array( $path, $body, $next_attempt ),
			'ai-commerce-copilot'
		);
	}

	private function get_backend_base_url() {
		return AICC_API_Client::get_base_url();
	}
}
