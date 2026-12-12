<?php
defined( 'ABSPATH' ) || exit;

/**
 * Semantic Catalog Cold-Start Provider — WordPress-local durable cache
 * (docs/semantic-catalog-cold-start-rfc.md).
 *
 * Owns a dedicated table, `{$wpdb->prefix}aicc_recommendations`, storing
 * the last successfully pulled, schema-validated recommendation result per
 * (anchor product, placement) — NOT a Transient (a Transient is explicitly
 * disallowed as the durable source of truth by this round's own RFC: it is
 * an optional performance layer only, and this plugin uses none here). A
 * dedicated table survives object-cache flushes/restarts and gives this
 * plugin an explicit, versioned schema it controls directly (dbDelta).
 *
 * **Pull, not push:** this class never receives an inbound webhook from
 * the Backend. It PULLS the EXISTING, already-authenticated
 * `/v2/recommendations/{external_product_id}` relay endpoint (the exact
 * same one `AICC_Widget::call_v2_recommendations()` already calls on a
 * live shopper request) on a bounded WooCommerce Action Scheduler
 * schedule, rotating through this Store's own products a bounded batch at
 * a time — never a new inbound route, never one request per shopper page
 * load, never a request storm.
 *
 * **Known, disclosed simplification (not silently invented as full parity
 * with the RFC's own "generation" concept):** the Backend's
 * `recommendation_result_envelopes.materialization_generation` (a
 * Postgres-side sequence value) is NOT surfaced in the existing
 * `/v2/recommendations/{id}` response contract, and this round does not
 * modify that Backend route to add it (out of this round's own bounded
 * scope — see the RFC's "known limitations" section). This class instead
 * achieves monotonic, safe local staleness handling using its own local
 * `updated_at` timestamp plus always-atomic full-row replacement (an
 * UPSERT never partially overwrites a row) — every successful pull is,
 * by construction, this Plugin's own most-recently-confirmed state for
 * that anchor. This is a real, working safety property (never regress to
 * stale local data, never serve a half-written row), just not a
 * cross-system generation comparison against the Backend's own counter.
 *
 * **Revalidation at serving time (mirrors
 * `AICC_Widget::enrich_and_revalidate_v2_products()`'s exact 4-check
 * gate):** a cached row is never trusted blindly — every cached product id
 * is re-checked against the LIVE local WooCommerce catalog
 * (publish/visible/purchasable/in-stock-or-backorderable) immediately
 * before being served, and cart-excluded/invalid products are removed.
 * WooCommerce state is always the authority over cached metadata.
 */
class AICC_Recommendation_Cache {

	const TABLE_SUFFIX     = 'aicc_recommendations';
	const SCHEMA_VERSION_OPTION = 'aicc_recommendation_cache_schema_version';
	// Integration Closure Round §8: bumped 1 -> 2 for the new
	// generation_id/materialized_at columns (generation-aware freshness).
	const SCHEMA_VERSION        = 2;

	// Action Scheduler hook name for the recurring, bounded pull refresh.
	const REFRESH_HOOK = 'aicc_refresh_recommendation_cache';
	// Every 15 minutes -- frequent enough that a store's products cycle
	// through refresh reasonably often, infrequent enough to never approach
	// a request-storm concern for a single bounded batch per tick.
	const REFRESH_INTERVAL_SECONDS = 15 * MINUTE_IN_SECONDS;
	// Bounded batch size per tick -- mirrors the Backend's own
	// `embedding_batch_size` provisional-default reasoning (small, safe,
	// not claimed as tuned against real traffic).
	const REFRESH_BATCH_SIZE = 10;

	const CURSOR_OPTION = 'aicc_recommendation_cache_refresh_cursor';

	// A cached row older than this is never served, regardless of whether
	// a fresher refresh happens to be overdue -- bounded stale-while-
	// revalidate window, not indefinite trust in old data.
	const MAX_CACHE_AGE_SECONDS = 6 * HOUR_IN_SECONDS;

	public function __construct() {
		add_action( self::REFRESH_HOOK, array( $this, 'run_refresh_batch' ) );
		add_action( 'admin_init', array( $this, 'maybe_upgrade_schema' ) );
		add_action( 'init', array( $this, 'maybe_schedule_refresh' ) );
	}

	/**
	 * Real, load-bearing kill switch — closes a red-team-confirmed gap
	 * (independent adversarial review, this round): an earlier version of
	 * this class gated the Action Scheduler pull loop and the Widget's
	 * cache-first serving preference ONLY on `AICC_API_Client::is_registered()`
	 * — i.e. "is this store already connected to the backend" — which has
	 * NO relationship to whether the Semantic Catalog Cold-Start feature
	 * itself is meant to be active. Since the pulled endpoint
	 * (`/v2/recommendations/{id}`) already serves real recommendations for
	 * ANY connected store regardless of the Backend's own semantic feature
	 * flags, that earlier version would have started scheduling recurring
	 * background pulls AND changing the Widget's serving order for every
	 * already-connected store (including, in a real deploy, Stage 1) the
	 * moment this plugin version was activated — with no flag standing
	 * between "code deployed" and "behavior active," violating this
	 * round's own "all feature flags must default to disabled" requirement.
	 *
	 * Mirrors `AICC_API_Client::get_base_url()`'s own established constant/
	 * filter override pattern. Defaults `false` — activating or updating
	 * this plugin build must not, by itself, start any of this class's
	 * active behavior for any store, connected or not. An owner must
	 * explicitly opt in via a wp-config.php constant or the filter.
	 */
	public static function is_enabled() {
		if ( defined( 'AICC_RECOMMENDATION_CACHE_ENABLED' ) ) {
			return (bool) AICC_RECOMMENDATION_CACHE_ENABLED;
		}
		return (bool) apply_filters( 'aicc_recommendation_cache_enabled', false );
	}

	// -------------------------------------------------------------------------
	// Activation / upgrade (dbDelta)
	// -------------------------------------------------------------------------

	/**
	 * Called from `register_activation_hook()` (copilt-recommendations-for-woocommerce.php).
	 * Safe to call repeatedly — dbDelta() itself is idempotent (diffs
	 * against the live schema), and this also records the schema version
	 * so `maybe_upgrade_schema()` can detect a future plugin upgrade that
	 * changes this table's shape without requiring deactivate/reactivate.
	 */
	public static function activate() {
		self::maybe_migrate_legacy_option_names();
		self::create_or_upgrade_table();
		update_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION, false );
	}

	/**
	 * Runs on every admin_init — cheap (a single get_option() comparison)
	 * except in the rare case the stored version is actually behind, which
	 * only happens once per real schema change. Covers the plugin-upgrade-
	 * without-reactivation path dbDelta's own activation-only convention
	 * would otherwise miss entirely.
	 */
	public function maybe_upgrade_schema() {
		self::maybe_migrate_legacy_option_names();
		$current = (int) get_option( self::SCHEMA_VERSION_OPTION, 0 );
		if ( $current >= self::SCHEMA_VERSION ) {
			return;
		}
		self::create_or_upgrade_table();
		update_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION, false );
	}

	/**
	 * Integration Closure Round §7 — one-time, idempotent migration from
	 * this class's PRE-rename option/hook names (Semantic Cold-Start round:
	 * `AICC_Semantic_Cache`, `aicc_semantic_cache_schema_version`,
	 * `aicc_semantic_cache_refresh_cursor`, `aicc_refresh_semantic_cache`)
	 * to its now-generalized names. Covers upgrading an already-active
	 * install (e.g. a real store's own site) that ran the pre-rename code, without
	 * requiring deactivate/reactivate. Cheap and safe to call on every
	 * activation/admin_init: `get_option()` on an already-migrated (missing)
	 * legacy key returns the `null` default immediately, and
	 * `delete_option()` on an already-missing key is a documented WordPress
	 * no-op — so every call after the first real migration is a fast no-op.
	 * Never destructive: a value is only copied to the new key if the new
	 * key doesn't already hold one (never overwrites a fresher value).
	 */
	private static function maybe_migrate_legacy_option_names() {
		$legacy_schema_version = get_option( 'aicc_semantic_cache_schema_version', null );
		if ( null !== $legacy_schema_version && false === get_option( self::SCHEMA_VERSION_OPTION, false ) ) {
			update_option( self::SCHEMA_VERSION_OPTION, $legacy_schema_version, false );
		}
		delete_option( 'aicc_semantic_cache_schema_version' );

		$legacy_cursor = get_option( 'aicc_semantic_cache_refresh_cursor', null );
		if ( null !== $legacy_cursor && false === get_option( self::CURSOR_OPTION, false ) ) {
			update_option( self::CURSOR_OPTION, $legacy_cursor, false );
		}
		delete_option( 'aicc_semantic_cache_refresh_cursor' );

		// Old Action Scheduler / wp-cron hook name -- unschedule
		// unconditionally under BOTH possible schedulers; the new hook name
		// is (re)scheduled by the normal maybe_schedule_refresh() flow that
		// always runs right after this, so nothing is left un-scheduled.
		$legacy_hook = 'aicc_refresh_semantic_cache';
		$legacy_timestamp = wp_next_scheduled( $legacy_hook );
		if ( $legacy_timestamp ) {
			wp_unschedule_event( $legacy_timestamp, $legacy_hook );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $legacy_hook );
		}
	}

	private static function create_or_upgrade_table() {
		global $wpdb;

		$table_name      = $wpdb->prefix . self::TABLE_SUFFIX;
		$charset_collate = $wpdb->get_charset_collate();

		// dbDelta requires a very specific formatting convention (two
		// spaces after PRIMARY KEY, no backticks around index names, etc.)
		// — followed exactly per the WordPress core convention this
		// function's own doc comments require.
		$sql = "CREATE TABLE {$table_name} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			anchor_product_id BIGINT UNSIGNED NOT NULL,
			placement VARCHAR(32) NOT NULL,
			scenario VARCHAR(32) NOT NULL DEFAULT 'standard',
			mode VARCHAR(32) NOT NULL,
			reason VARCHAR(64) NOT NULL DEFAULT '',
			recommended_product_ids LONGTEXT NOT NULL,
			payload_version SMALLINT UNSIGNED NOT NULL DEFAULT 1,
			generation_id BIGINT UNSIGNED NULL,
			backend_materialized_at DATETIME NULL,
			generated_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY aicc_anchor_placement_scenario (anchor_product_id, placement, scenario),
			KEY aicc_updated_at (updated_at)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Uninstall behavior (documented, RFC requirement): the table is
	 * dropped ONLY on plugin UNINSTALL (uninstall.php), never on plain
	 * deactivation — deactivating and reactivating the plugin must not
	 * silently discard a durable local cache a merchant may resume using.
	 * See uninstall.php for the actual DROP TABLE call.
	 */
	public static function uninstall() {
		global $wpdb;
		$table_name = $wpdb->prefix . self::TABLE_SUFFIX;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall drops the plugin's own table; the name is {$wpdb->prefix} plus a constant, no user input.
		$wpdb->query( "DROP TABLE IF EXISTS {$table_name}" );
		delete_option( self::SCHEMA_VERSION_OPTION );
		delete_option( self::CURSOR_OPTION );
		// Also clean up the PRE-rename (§7) legacy option/hook names
		// directly here -- an install uninstalled before ever running
		// maybe_migrate_legacy_option_names() (e.g. deactivated and
		// uninstalled immediately after upgrading, before any admin_init/
		// init request fired) would otherwise leave these orphaned.
		delete_option( 'aicc_semantic_cache_schema_version' );
		delete_option( 'aicc_semantic_cache_refresh_cursor' );
		$legacy_timestamp = wp_next_scheduled( 'aicc_refresh_semantic_cache' );
		if ( $legacy_timestamp ) {
			wp_unschedule_event( $legacy_timestamp, 'aicc_refresh_semantic_cache' );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'aicc_refresh_semantic_cache' );
		}
		$timestamp = wp_next_scheduled( self::REFRESH_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::REFRESH_HOOK );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::REFRESH_HOOK );
		}
	}

	// -------------------------------------------------------------------------
	// Action Scheduler wiring
	// -------------------------------------------------------------------------

	/**
	 * Uses WooCommerce's own bundled Action Scheduler (already a hard
	 * dependency of this plugin) rather than plain WP-Cron — Action
	 * Scheduler's own claim-locking prevents two overlapping ticks from
	 * running the same batch concurrently under real-world cron overlap,
	 * which plain `wp_schedule_event()` does not guard against on its own.
	 * `as_next_scheduled_action()` is itself the natural de-duplication
	 * check (no duplicate recurring registration is possible once one is
	 * already scheduled).
	 */
	public function maybe_schedule_refresh() {
		// Also run the legacy-option migration here (not only on
		// admin_init): a pure front-end request never fires admin_init, and
		// the OLD Action Scheduler hook name could otherwise keep firing in
		// the background indefinitely on an already-active install that
		// never happens to load an admin page. Idempotent/cheap, see that
		// method's own docstring.
		self::maybe_migrate_legacy_option_names();
		if ( ! self::is_enabled() ) {
			// Defense in depth against a stale schedule left over from a
			// previous enabled period (e.g. the filter/constant was
			// removed after being on) -- never let a disabled feature
			// keep ticking in the background.
			if ( function_exists( 'as_next_scheduled_action' ) && as_next_scheduled_action( self::REFRESH_HOOK ) && function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::REFRESH_HOOK );
			}
			return;
		}
		if ( ! AICC_API_Client::is_registered() ) {
			return;
		}
		if ( ! function_exists( 'as_next_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return; // Action Scheduler not available (should not happen once WooCommerce is active, but fail safe).
		}
		if ( as_next_scheduled_action( self::REFRESH_HOOK ) ) {
			return;
		}
		as_schedule_recurring_action( time() + self::REFRESH_INTERVAL_SECONDS, self::REFRESH_INTERVAL_SECONDS, self::REFRESH_HOOK, array(), 'ai-commerce-copilot' );
	}

	/**
	 * One bounded tick: pulls the EXISTING `/v2/recommendations/{id}` relay
	 * for up to REFRESH_BATCH_SIZE of this Store's own published products,
	 * rotating through the full catalog via a persisted cursor (never the
	 * same handful of products refreshed forever while the rest starve).
	 * Never called from a shopper-facing request path.
	 *
	 * Re-checks `is_enabled()` directly (not just at scheduling time) --
	 * an already-queued Action Scheduler action can still fire once even
	 * after the feature is disabled mid-flight; this is the same
	 * defense-in-depth re-check precedent the Backend's own job
	 * processors already use (e.g. `MerchantOverrideReindexProcessor`
	 * re-checking `materialization_enabled_for_store()`).
	 */
	/**
	 * Stage 6 fail-soft boundary: an Action Scheduler background handler,
	 * not on any WooCommerce-critical path itself -- but consistent with
	 * every other AS tick handler in the plugin (class-aicc-historical-backfill.php's
	 * run_tick() already does this), a stuck/throwing batch shouldn't be
	 * able to leave a confusing, unlogged AS failure with no diagnostic.
	 */
	public function run_refresh_batch() {
		AICC_Fail_Soft::attempt( 'recommendation_cache:run_refresh_batch', function () {
			if ( ! self::is_enabled() ) {
				return;
			}
			// Production 9: registered AND commercially connected (a lapsed store stops pulling paid recommendations; the rows already stored are not served either, see AICC_Widget::resolve_recommendations_response()).
			if ( ! AICC_Commercial_Gate::merchant_data_reads_allowed() ) {
				return;
			}

			$product_ids = $this->get_next_batch_of_product_ids();
			foreach ( $product_ids as $product_id ) {
				$this->pull_and_store( $product_id );
			}
		} );
	}

	private function get_next_batch_of_product_ids() {
		$cursor = (int) get_option( self::CURSOR_OPTION, 0 );

		// A plain keyset-paginated query (ID > cursor) -- WP_Query has no
		// native ">" cursor comparator, so a direct, prepared query is used
		// instead of forcing an awkward WP_Query workaround for this one
		// rotating-cursor need.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
			$cursor,
			self::REFRESH_BATCH_SIZE
		) );

		if ( empty( $ids ) ) {
			// Reached the end -- wrap back to the start next tick, so every
			// product eventually gets refreshed on a rotating basis.
			update_option( self::CURSOR_OPTION, 0, false );
			return array();
		}

		update_option( self::CURSOR_OPTION, (int) end( $ids ), false );
		return array_map( 'absint', $ids );
	}

	/**
	 * Pulls ONE product's recommendations via the exact same authenticated
	 * relay endpoint the live Widget already uses, validates the response
	 * shape, and UPSERTs a row. A failed/unreachable/malformed/
	 * technical_failure response leaves whatever cache row already existed
	 * completely untouched — the last known-good generation is never
	 * discarded merely because ONE refresh attempt failed.
	 */
	private function pull_and_store( $product_id ) {
		$base_url = AICC_API_Client::get_base_url();
		if ( empty( $base_url ) ) {
			return;
		}

		$url = $base_url . '/v2/recommendations/' . rawurlencode( (string) $product_id ) . '?' . http_build_query( array(
			'placement' => 'product_page',
			'limit'     => 8,
		) );

		$response = wp_remote_get( $url, array(
			'timeout' => 8,
			'headers' => AICC_API_Client::get_auth_headers(),
		) );

		if ( is_wp_error( $response ) ) {
			return; // network failure -- existing cached row (if any) stays as-is.
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data )
			|| ! isset( $data['schema_version'], $data['mode'], $data['reason'], $data['products'] )
			|| ! is_array( $data['products'] )
		) {
			return; // malformed -- never store a corrupt/partial payload.
		}

		$known_modes = array( 'recommendation', 'merchandising', 'discovery', 'commerce_cta' );
		if ( ! in_array( $data['mode'], $known_modes, true ) ) {
			return; // technical_failure or an unrecognized mode -- nothing durable to cache.
		}

		// commerce_cta legitimately has zero products; every other mode
		// must have at least one -- mirrors the Widget's own contract
		// validation exactly (never store a contract-violating shape).
		if ( 'commerce_cta' !== $data['mode'] && empty( $data['products'] ) ) {
			return;
		}

		$products = array();
		foreach ( $data['products'] as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['external_product_id'] ) || ! ctype_digit( (string) $entry['external_product_id'] ) ) {
				return; // one malformed entry invalidates the whole batch -- never store a partially-valid list.
			}
			$products[] = array(
				'id'          => (int) $entry['external_product_id'],
				// Red-team-confirmed fix: the TRUE per-product reason_code
				// (e.g. 'frequently_bought_together', 'bestseller') is
				// stored and threaded through to serving time — an
				// earlier version discarded this and hardcoded every
				// cached product's recommendation_source to
				// 'semantic_catalog_local_cache' regardless of the real
				// source, which mislabeled genuinely-behavioral data as
				// semantic the moment this cache served anything (the
				// Backend's semantic flags being off doesn't matter here
				// -- this cache pulls whatever the real v2 engine
				// returns, which today is FBT/bestseller/etc.).
				'reason_code' => isset( $entry['reason_code'] ) ? (string) $entry['reason_code'] : '',
			);
		}

		// Integration Closure Round §8 (generation-aware freshness): the v2
		// response contract now exposes `generation_id`/`materialized_at`,
		// reusing the Backend's own `materialization_generation` sequence —
		// never a second/invented generation concept, never a UUID compared
		// lexicographically. `generation_id` is legitimately `null` for a
		// live, read-only-served response (no materialization happened for
		// this request) -- that is NOT the same as "malformed"; a present
		// but non-integer value IS malformed and is coerced to null (treated
		// as "unknown generation") so it can never crash or silently corrupt
		// the acceptance check below.
		$incoming_generation_id = null;
		if ( array_key_exists( 'generation_id', $data ) && null !== $data['generation_id'] ) {
			if ( is_int( $data['generation_id'] ) || ( is_string( $data['generation_id'] ) && ctype_digit( $data['generation_id'] ) ) ) {
				$incoming_generation_id = (int) $data['generation_id'];
			}
			// else: present but not a real integer -- malformed, stays null.
		}
		$incoming_materialized_at = isset( $data['materialized_at'] ) && is_string( $data['materialized_at'] )
			? $data['materialized_at']
			: null;

		if ( ! $this->accepts_incoming_generation( $product_id, 'product_page', 'standard', $incoming_generation_id ) ) {
			// A real, valid local generation is newer than (or equal to,
			// already handled as idempotent-accept inside the check) this
			// incoming response -- the existing row is left completely
			// untouched. This is the "Plugin must not replace newer valid
			// local generation with older response" requirement, enforced
			// at the one place new data ever enters the local cache.
			return;
		}

		$this->upsert_row(
			$product_id,
			'product_page',
			'standard',
			(string) $data['mode'],
			(string) $data['reason'],
			$products,
			(int) $data['schema_version'],
			$incoming_generation_id,
			$incoming_materialized_at
		);
	}

	/**
	 * Generation-aware freshness gate (Integration Closure Round §8).
	 * Returns `true` when it is safe to write the incoming pull over
	 * whatever row (if any) currently exists:
	 *
	 * - No existing row, or the existing row has no stored generation_id
	 *   (NULL -- nothing meaningful to compare against yet): always accept.
	 * - Existing row HAS a real generation_id, incoming is NULL (either a
	 *   genuinely ungenerationed live response, or a malformed value already
	 *   coerced to null above): REJECT -- never let an unknown-generation
	 *   response silently downgrade an already-materialized row.
	 * - Both real integers: accept only if incoming >= existing (`>=`, not
	 *   `>`, so an equal-generation re-pull is an idempotent no-op accept,
	 *   never a rejection and never a spurious "newer" write either).
	 *
	 * Deterministic integer comparison only -- never a UUID, never wall-
	 * clock time, never dependent on this Plugin's own local clock skew.
	 */
	private function accepts_incoming_generation( $anchor_product_id, $placement, $scenario, $incoming_generation_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . self::TABLE_SUFFIX;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table name ({$wpdb->prefix} + a constant); all values are placeholders.
		$existing_generation_id = $wpdb->get_var( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table name ({$wpdb->prefix} + a constant); all values are placeholders.
			"SELECT generation_id FROM {$table_name} WHERE anchor_product_id = %d AND placement = %s AND scenario = %s",
			$anchor_product_id,
			$placement,
			$scenario
		) );

		if ( null === $existing_generation_id ) {
			return true; // no existing row, or existing row's generation_id is itself NULL.
		}
		if ( null === $incoming_generation_id ) {
			return false;
		}
		return (int) $incoming_generation_id >= (int) $existing_generation_id;
	}

	private function upsert_row( $anchor_product_id, $placement, $scenario, $mode, $reason, array $products, $payload_version, $generation_id = null, $materialized_at = null ) {
		global $wpdb;
		$table_name = $wpdb->prefix . self::TABLE_SUFFIX;
		$now        = current_time( 'mysql', true );

		// Bounded payload: product ids + their own reason_code only (no
		// customer data, no secrets, no arbitrary HTML).
		$encoded_ids = wp_json_encode( array_map(
			function ( $p ) {
				return array( 'id' => absint( $p['id'] ), 'reason_code' => sanitize_key( $p['reason_code'] ) );
			},
			$products
		) );

		// materialized_at is a Backend-supplied ISO-8601 timestamp; stored
		// as informational metadata only (never used for freshness
		// comparison -- generation_id is the sole authority for that, per
		// this round's own "do not compare timestamps/clocks for
		// precedence" requirement). A malformed/unparseable value is simply
		// not stored rather than crashing this write.
		$backend_materialized_at = null;
		if ( null !== $materialized_at ) {
			$parsed = strtotime( $materialized_at );
			if ( false !== $parsed ) {
				$backend_materialized_at = gmdate( 'Y-m-d H:i:s', $parsed );
			}
		}

		// Red-team-confirmed fix (Integration Closure Round §22): the
		// PREVIOUS design checked accepts_incoming_generation() (a plain
		// SELECT) and only THEN called this method with an unconditional
		// `ON DUPLICATE KEY UPDATE` -- two separate statements, no shared
		// lock/transaction between them. Two concurrent pulls for the SAME
		// anchor (e.g. an overlapping Action Scheduler tick) could both
		// read the same "old" generation_id, both decide their own
		// generation is acceptable, and then race at the UPDATE itself --
		// whichever commits LAST would win regardless of which generation
		// was actually higher. Fixed by making the generation comparison
		// part of THIS SAME atomic UPDATE (MySQL evaluates
		// `ON DUPLICATE KEY UPDATE` under the row's own lock, so no window
		// exists between "decide" and "write" anymore): a conditional
		// column keeps its OLD value entirely whenever the incoming
		// generation_id would not have been accepted, using the identical
		// three-way rule accepts_incoming_generation() implements in PHP
		// (existing NULL -> always accept; existing real, incoming NULL ->
		// reject; both real -> accept only if incoming >= existing).
		// accepts_incoming_generation() itself is kept as a cheap early-exit
		// optimization in pull_and_store() (skip a write attempt/HTTP
		// round-trip's worth of work when it's obviously stale), but this
		// SQL-level condition is now the sole real authority -- never
		// trusted to have been correctly pre-decided by that earlier check.
		$accept_condition = 'generation_id IS NULL OR (VALUES(generation_id) IS NOT NULL AND VALUES(generation_id) >= generation_id)';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table ({$wpdb->prefix} + a constant); $accept_condition is a constant SQL fragment; every value is a placeholder.
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO {$table_name}
				(anchor_product_id, placement, scenario, mode, reason, recommended_product_ids, payload_version, generation_id, backend_materialized_at, generated_at, updated_at)
			VALUES (%d, %s, %s, %s, %s, %s, %d, %s, %s, %s, %s)
			ON DUPLICATE KEY UPDATE
				mode = IF({$accept_condition}, VALUES(mode), mode),
				reason = IF({$accept_condition}, VALUES(reason), reason),
				recommended_product_ids = IF({$accept_condition}, VALUES(recommended_product_ids), recommended_product_ids),
				payload_version = IF({$accept_condition}, VALUES(payload_version), payload_version),
				generation_id = IF({$accept_condition}, VALUES(generation_id), generation_id),
				backend_materialized_at = IF({$accept_condition}, VALUES(backend_materialized_at), backend_materialized_at),
				generated_at = IF({$accept_condition}, VALUES(generated_at), generated_at),
				updated_at = IF({$accept_condition}, VALUES(updated_at), updated_at)",
			$anchor_product_id,
			$placement,
			$scenario,
			$mode,
			substr( $reason, 0, 64 ),
			$encoded_ids,
			$payload_version,
			$generation_id, // a PHP null here is rendered as SQL NULL by $wpdb->prepare() (WP core behavior since 4.8.3), regardless of placeholder type.
			$backend_materialized_at,
			$now,
			$now
		) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	// -------------------------------------------------------------------------
	// Serving (consumed by AICC_Widget)
	// -------------------------------------------------------------------------

	/**
	 * Returns a validated, revalidated response shape identical to
	 * `call_v2_recommendations()`'s own return contract
	 * (`['mode' => ..., 'reason' => ..., 'products' => [...]]`, WooCommerce
	 * product ids as `external_product_id`) — or `null` when no usable
	 * local cache entry exists (missing, too stale, or every cached
	 * product failed live revalidation), which the Widget treats exactly
	 * like any other "fall through to the next tier" signal.
	 *
	 * **Revalidation, not blind trust:** every cached product id is
	 * re-checked against LIVE WooCommerce state right now
	 * (publish/visible/purchasable/in-stock-or-backorderable) — mirrors
	 * `AICC_Widget::enrich_and_revalidate_v2_products()`'s exact 4-check
	 * gate. A deleted/unpublished/out-of-stock product is silently
	 * dropped, never served stale.
	 */
	public static function get_cached_recommendations( $anchor_product_id, $placement = 'product_page', $scenario = 'standard' ) {
		global $wpdb;
		$table_name = $wpdb->prefix . self::TABLE_SUFFIX;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table name ({$wpdb->prefix} + a constant); all values are placeholders.
		$row = $wpdb->get_row( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table name ({$wpdb->prefix} + a constant); all values are placeholders.
			"SELECT mode, reason, recommended_product_ids, updated_at, generation_id, backend_materialized_at FROM {$table_name}
			 WHERE anchor_product_id = %d AND placement = %s AND scenario = %s",
			absint( $anchor_product_id ),
			$placement,
			$scenario
		), ARRAY_A );

		if ( ! $row ) {
			return null;
		}

		$age_seconds = time() - strtotime( $row['updated_at'] . ' UTC' );
		if ( $age_seconds > self::MAX_CACHE_AGE_SECONDS ) {
			return null; // bounded staleness window -- never serve indefinitely-old cached data.
		}

		$cached_products = json_decode( $row['recommended_product_ids'], true );
		if ( ! is_array( $cached_products ) ) {
			return null; // corrupt row -- fail safe, never crash the Widget.
		}

		// Generation-aware freshness metadata (§8) -- informational for the
		// caller/telemetry/tests, never re-compared here: freshness
		// enforcement already happened once, at write time
		// (accepts_incoming_generation()); a row that made it into the
		// table is by definition the most recent one this Plugin ever
		// accepted.
		$generation_id = null !== $row['generation_id'] ? (int) $row['generation_id'] : null;

		if ( 'commerce_cta' === $row['mode'] ) {
			return array( 'mode' => 'commerce_cta', 'reason' => $row['reason'], 'products' => array(), 'generation_id' => $generation_id );
		}

		$revalidated = self::revalidate_product_ids( $cached_products );
		if ( empty( $revalidated ) ) {
			// Every cached product failed live revalidation (deleted, out of
			// stock, etc. since this row was last refreshed) -- the caller
			// must continue through its own existing fallback cascade.
			return null;
		}

		return array( 'mode' => $row['mode'], 'reason' => $row['reason'], 'products' => $revalidated, 'generation_id' => $generation_id );
	}

	/**
	 * Same 4-check gate as `AICC_Widget::enrich_and_revalidate_v2_products()`
	 * (publish/visible/purchasable/in-stock-or-backorderable), applied to a
	 * cached `[{id, reason_code}, ...]` list instead of a relay response
	 * array — kept as a separate, narrower method (rather than calling the
	 * Widget's own method directly) since this class must not depend on
	 * `AICC_Widget`'s internal, private method surface.
	 *
	 * `recommendation_source` is the cached product's own real
	 * `reason_code` (red-team-confirmed fix — see `pull_and_store()`'s own
	 * comment): this cache pulls whatever the real v2 engine currently
	 * returns for a product-page anchor, which may be genuinely-behavioral
	 * (FBT, bestseller) data whenever the Backend's semantic flags are
	 * off (the default) — hardcoding a semantic-sounding label here would
	 * misrepresent the true source of every cached recommendation.
	 */
	private static function revalidate_product_ids( array $cached_products ) {
		$enriched = array();
		foreach ( $cached_products as $cached ) {
			$product_id  = is_array( $cached ) ? ( $cached['id'] ?? 0 ) : $cached; // tolerate a bare-id entry defensively
			$reason_code = is_array( $cached ) ? ( $cached['reason_code'] ?? '' ) : '';

			$product = wc_get_product( absint( $product_id ) );
			if ( ! $product instanceof WC_Product ) {
				continue;
			}
			if ( ! AICC_Widget::is_publicly_visible_product( $product ) ) {
				continue; // not published, hidden, password-protected or a variation of such a parent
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
				'external_product_id'   => (string) $product_id,
				'name'                  => $product->get_name(),
				'price'                 => $product->get_price(),
				'image_url'             => $img_data ? $img_data[0] : '',
				'permalink'             => $product->get_permalink(),
				'pair_count'            => null,
				'recommendation_source' => $reason_code,
			);
		}
		return $enriched;
	}
}
