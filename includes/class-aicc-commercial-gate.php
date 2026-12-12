<?php
/**
 * Commercial dormancy: the ONE boundary between a store that is not commercially connected and the
 * AICC Backend, in BOTH directions: merchant data leaving WordPress, and merchant data coming back.
 *
 * Product decision: before AICC_License_Client::has_commercial_connection()
 * is true (resolve_state() === STATE_ACTIVE), a store is COMMERCIALLY
 * DORMANT. Backend TECHNICAL registration may still happen (who is this
 * store), but no merchant business data may be written to the Backend:
 * products/catalog, orders, historical backfill, shopper/purchase/bundle/
 * tracker/impression/click events, merchant overrides, scoring and
 * recommendation configuration, recalculation triggers, trend-intelligence
 * state -- anything store-specific. Registration is a different fact and is
 * deliberately NOT part of this predicate.
 *
 * Enforced in three layers (defense in depth):
 *   1. TRIGGER: each writer asks merchant_data_writes_allowed() before it
 *      even builds a payload or queues a job, so a dormant store does no
 *      work and queues nothing.
 *   2. DISPATCHER: every deferred job (Action Scheduler / WP-Cron) asks
 *      again at execution time -- a job queued while entitled must not
 *      write after the entitlement is lost.
 *   3. WIRE: enforce() below, a `pre_http_request` backstop. Any request to
 *      the configured Backend, read or write, that is not an allowlisted
 *      TECHNICAL one is refused before it leaves the server, whatever
 *      called it -- including a writer added in the future or a direct
 *      AJAX/hook invocation that skipped layers 1-2. It is scoped to the
 *      Backend's own base URL, so licensing/Control Plane traffic, store
 *      registration and every third-party request are untouched.
 *
 * READS (production 9). The Backend is the authoritative enforcement point (get_entitled_store on every merchant-data route),
 * but only in ENFORCED mode; its default is "shadow", which never denies, and a recommendation cached locally never touches
 * the Backend at all. So the Plugin refuses by itself: enforce() also refuses every GET/HEAD to the Backend from a store that
 * is not commercially connected, except the allowlisted TECHNICAL reads (the /health probe diagnostics use). The user-facing
 * entry points that would otherwise fire such a read (recommendation preview, products CSV export, Trend Intelligence
 * lookups, the recommendation-cache refresh job) also ask merchant_data_reads_allowed() first, so the merchant gets a plain
 * answer and nothing is attempted. Recovery stays open: technical registration, /health, licensing / Control Plane traffic.
 * The full entry-point inventory and decision matrix: docs/entitlement-surface.md.
 *
 * Gating DELAYS ingestion, it never loses it: nothing pre-purchase is
 * queued or marked as sent, so the first catalog sync and the historical
 * order backfill after connecting import the existing state.
 *
 * WooCommerce must never notice any of this: every gate here simply
 * returns/skips; none throws.
 */

defined( 'ABSPATH' ) || exit;

class AICC_Commercial_Gate {

	/**
	 * Backend paths that are TECHNICAL (carry no merchant business data) and
	 * therefore remain allowed while dormant, for POST only. Anything not listed here (and not a TECHNICAL_READ_PATHS read)
	 * is merchant data.
	 */
	const TECHNICAL_WRITE_PATHS = array(
		'/v1/stores/register', // store registration / credential bootstrap
	);

	/**
	 * Backend paths that are TECHNICAL READS (no merchant data in the answer) and therefore remain allowed while the store is
	 * not commercially connected. Exact match after normalization; anything else is merchant data.
	 */
	const TECHNICAL_READ_PATHS = array(
		'/health', // reachability probe (AICC_Compatibility_Diagnostics): service status and build info, no store data
	);

	public static function init() {
		// Priority 5: before any other interceptor, so a blocked request
		// never reaches the network (or a test double) at all.
		add_filter( 'pre_http_request', array( __CLASS__, 'enforce' ), 5, 3 );
		// WordPress.org profile: before the merchant has acknowledged what AICC receives, NOTHING goes to either AICC service (the recommendation API or the account site),
		// not even registration or the /health probe. Priority 4: ahead of the dormancy backstop above, which allows those two.
		add_filter( 'pre_http_request', array( __CLASS__, 'enforce_acknowledgement' ), 4, 3 );
	}

	/** Has the merchant acknowledged the data categories (always true outside the WordPress.org profile)? */
	public static function outbound_acknowledged() {
		return ! class_exists( 'AICC_Settings' ) || AICC_Settings::data_acknowledged();
	}

	/** Is this URL one of AICC's two services: the recommendation API (Backend) or the account site / licensing service? */
	public static function is_aicc_service_url( $url ) {
		if ( self::is_backend_url( $url ) ) {
			return true;
		}
		if ( class_exists( 'AICC_License_Client' ) && AICC_License_Client::is_license_service_url( $url ) ) {
			return true;
		}
		// The acknowledgement gate must not depend on scheme or port: the same HOST over plain http, a scheme-relative //host/... URL or an odd port is still AICC.
		$host = self::normalized_host( $url );
		if ( '' === $host ) {
			return false;
		}
		$bases = array();
		if ( class_exists( 'AICC_API_Client' ) ) {
			$bases[] = AICC_API_Client::get_base_url();
		}
		if ( class_exists( 'AICC_License_Client' ) ) {
			$bases[] = AICC_License_Client::get_base_url();
		}
		foreach ( $bases as $base ) {
			if ( '' !== (string) $base && self::normalized_host( $base ) === $host ) {
				return true;
			}
		}
		return false;
	}

	/** Lower-cased host without a trailing dot ('' when the URL has none). */
	private static function normalized_host( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		return rtrim( strtolower( (string) $parts['host'] ), '.' );
	}

	/** Wire backstop of the acknowledgement: refuses every request to an AICC service until acknowledged. */
	public static function enforce_acknowledgement( $preempt, $args, $url ) {
		if ( false !== $preempt || self::outbound_acknowledged() ) {
			return $preempt;
		}
		if ( ! self::is_aicc_service_url( $url ) ) {
			return $preempt;
		}
		do_action( 'aicc_commercial_gate_blocked', strtoupper( (string) ( $args['method'] ?? 'GET' ) ), 'acknowledgement_pending' );
		return new WP_Error( 'aicc_acknowledgement_pending', 'Copilt has not been acknowledged by the store owner yet; nothing is sent to or requested from the Copilt services.' );
	}

	/** The established commercial predicate (never a weaker copy of it). */
	public static function commercially_connected() {
		return class_exists( 'AICC_License_Client' ) && AICC_License_Client::has_commercial_connection();
	}

	/**
	 * May merchant business data be written to the Backend right now?
	 * Registration is a prerequisite for there being a store to write to,
	 * but it is NOT sufficient -- the commercial connection is the gate.
	 */
	public static function merchant_data_writes_allowed() {
		return class_exists( 'AICC_API_Client' ) && AICC_API_Client::is_registered() && self::commercially_connected() && self::outbound_acknowledged();
	}

	/**
	 * May merchant data be READ from the Backend (or served from a copy of it kept in WordPress) right now? The same predicate as
	 * the writes: registered AND commercially connected. A lapsed store must not keep receiving recommendations, analytics or
	 * insights, whatever the Backend's own enforcement mode is, and whether or not the answer would come from a local cache.
	 */
	public static function merchant_data_reads_allowed() {
		return self::merchant_data_writes_allowed();
	}

	/**
	 * May ANYTHING of AICC appear on the storefront right now?
	 *
	 * The one predicate behind the shopper-facing zero-footprint contract: the recommendation
	 * widget (markup, CSS, JS), the tracker script, and the suppression of WooCommerce's native
	 * Related Products / Cross-sells. Technical registration alone is NOT enough -- a store whose
	 * activation was removed, or whose plan is revoked / expired / suspended, is still registered,
	 * and gating on registration made the widget render, boot, call the relay, get nothing and hide
	 * itself (a visible flash), while the native recommendations were hidden and then revealed.
	 * Render-time, so it also closes the moment a derived expiry passes. Never throws.
	 */
	public static function storefront_enabled() {
		return self::merchant_data_writes_allowed();
	}

	/** Decode, collapse slashes and resolve dot segments, so a path cannot dress itself up. */
	private static function normalize_path( $path ) {
		$p   = preg_replace( '#/+#', '/', rawurldecode( (string) $path ) );
		$out = array();
		foreach ( explode( '/', (string) $p ) as $seg ) {
			if ( '' === $seg || '.' === $seg ) {
				continue;
			}
			if ( '..' === $seg ) {
				array_pop( $out );
				continue;
			}
			$out[] = $seg;
		}
		return '/' . implode( '/', $out );
	}

	/**
	 * The request path relative to the configured Backend base path
	 * (normalized), or null when the URL is not the Backend's origin or is
	 * the licensing server's own /wp-json/ traffic.
	 *
	 * FAIL-CLOSED by design: everything on the Backend's origin counts as
	 * Backend traffic EXCEPT the licensing namespace under /wp-json/ (the
	 * Control Plane is a WordPress site and could share a host). There is no
	 * "must look like /v1/" test to slip past: dot segments, double slashes,
	 * percent-encoding, odd casing and unversioned routes are all treated as
	 * Backend paths and therefore blocked unless they are an allowlisted
	 * technical write.
	 */
	public static function relative_path( $url ) {
		if ( ! class_exists( 'AICC_API_Client' ) ) {
			return null;
		}
		$base = AICC_API_Client::get_base_url();
		if ( '' === $base ) {
			return null;
		}
		$b = wp_parse_url( $base );
		$u = wp_parse_url( (string) $url );
		if ( empty( $b['host'] ) || empty( $u['host'] ) ) {
			return null;
		}
		$port = function ( $p ) {
			if ( ! empty( $p['port'] ) ) {
				return (int) $p['port'];
			}
			return ( isset( $p['scheme'] ) && 'https' === strtolower( $p['scheme'] ) ) ? 443 : 80;
		};
		// A trailing dot names the same host (an absolute DNS name): it must not read as a different origin.
		if ( rtrim( strtolower( $b['host'] ), '.' ) !== rtrim( strtolower( $u['host'] ), '.' ) || $port( $b ) !== $port( $u ) ) {
			return null;
		}
		$path      = self::normalize_path( $u['path'] ?? '/' );
		$base_path = '/' === ( $bp = self::normalize_path( $b['path'] ?? '/' ) ) ? '' : $bp;
		if ( '' !== $base_path && ( $path === $base_path || 0 === strpos( $path, $base_path . '/' ) ) ) {
			$path = substr( $path, strlen( $base_path ) );
			$path = '' === $path ? '/' : $path;
		}
		if ( 0 === strpos( $path, '/wp-json/' ) ) {
			return null; // Licensing / Control Plane on a shared origin.
		}
		return $path;
	}

	/** Is this URL one of the configured AICC Backend's own? */
	public static function is_backend_url( $url ) {
		return null !== self::relative_path( $url );
	}

	/**
	 * Wire backstop. Returns a WP_Error (short-circuiting the request) for a
	 * dormant store's Backend request, read or write, unless it is an allowlisted technical one;
	 * otherwise leaves the request exactly as it was.
	 */
	public static function enforce( $preempt, $args, $url ) {
		if ( false !== $preempt ) {
			return $preempt; // Someone else already answered; not ours to judge.
		}
		$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$path   = self::relative_path( $url );
		if ( null === $path ) {
			return $preempt; // Licensing, third parties, everything else.
		}
		$is_read = ( 'GET' === $method || 'HEAD' === $method );
		if ( $is_read ? in_array( rtrim( $path, '/' ), self::TECHNICAL_READ_PATHS, true ) : ( 'POST' === $method && in_array( rtrim( $path, '/' ), self::TECHNICAL_WRITE_PATHS, true ) ) ) {
			return $preempt;
		}
		if ( self::commercially_connected() ) {
			return $preempt;
		}
		/**
		 * Observability: a refused write is not an error to the merchant,
		 * but it is useful to support/diagnostics.
		 */
		do_action( 'aicc_commercial_gate_blocked', $method, $path );
		return new WP_Error( 'aicc_commercial_dormant', 'Copilt is not commercially connected; merchant data is neither sent to nor requested from the Backend.' );
	}
}
