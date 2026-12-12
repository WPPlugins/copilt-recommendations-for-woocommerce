<?php
defined( 'ABSPATH' ) || exit;

/**
 * Shared hygiene for the PUBLIC (anonymous, nonce-only) REST relays:
 * /aicc/v1/track, /recommendation-impression, /recommendation-click,
 * /recommendations/{id} and /bundle-add-to-cart.
 *
 * Security review B (F-01, F-02, F-04). The wp_rest nonce those routes check is
 * public to every anonymous visitor (it is printed on every storefront page),
 * so it proves nothing about who is calling. This class gives each relay:
 *
 *  - a WordPress-side rate limit per client (coarse network, see client_ip())
 *    that is ATOMIC where the platform allows it (object-cache increment, or
 *    one INSERT ... ON DUPLICATE KEY UPDATE on wp_options) instead of the old
 *    read-then-write transient that lost increments under parallel requests;
 *  - a request-body size cap that is checked BEFORE the JSON is parsed;
 *  - client_bucket(): a coarse, salted hash of the shopper's network that the
 *    relay sends to the Backend (header X-AICC-Client-Bucket) so the Backend
 *    can meter shopper telemetry per client and keep it from starving the
 *    server-originated purchase/bundle events.
 *
 * Everything here is fail-soft: any internal problem means "not limited" (the
 * storefront and checkout never depend on this class).
 */
class AICC_Public_Guard {

	const CACHE_GROUP = 'aicc_rl';
	const OPTION_PREFIX = 'aicc_rl_';

	// Per-client budgets (requests per window). Deliberately generous: the
	// authoritative limits live on the Backend; these exist to stop a flood
	// from reaching it (and to protect this WordPress install's own resources).
	// A site behind a proxy/CDN that does not restore the real client IP sees
	// every shopper as one client: raise them with the filters below, or make
	// REMOTE_ADDR the real address (or use the `aicc_client_ip` filter).
	const TRACK_MAX      = 120;  // /track events per client per minute
	const TRACK_VISITOR_MAX = 60; // /track events per visitor token per minute
	const IMPRESSION_MAX = 240;  // impression rows per client per minute (one per rendered product)
	const CLICK_MAX      = 60;
	const BUNDLE_MAX     = 20;   // bundle add-to-cart attempts per client per minute
	const WINDOW         = 60;

	// Request-body caps (bytes), checked before parsing.
	const TRACK_BODY_MAX  = 8192;
	const EVENT_BODY_MAX  = 2048;
	const BUNDLE_BODY_MAX = 4096;

	/**
	 * The client's address as seen by PHP. REMOTE_ADDR only: X-Forwarded-For and
	 * friends are client-controlled and are NOT trusted here. A merchant behind
	 * a trusted proxy can return the real address through the `aicc_client_ip`
	 * filter. Returns '' when it cannot be determined.
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( function_exists( 'apply_filters' ) ) {
			$ip = (string) apply_filters( 'aicc_client_ip', $ip );
		}
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * IPv4 -> /24, IPv6 -> /48, as a string. Coarse on purpose: it is hashed
	 * with a site secret before it leaves this server, and it keeps one
	 * subscriber's address rotation inside one bucket.
	 */
	public static function coarse_network( $ip ) {
		if ( '' === $ip ) {
			return '';
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- inet_pton() warns on a malformed address; the return value is checked on the next line.
		$packed = @inet_pton( $ip );
		if ( false === $packed ) {
			return '';
		}
		if ( 4 === strlen( $packed ) ) {
			return implode( '.', array_slice( array_map( 'ord', str_split( $packed ) ), 0, 3 ) ) . '.0/24';
		}
		if ( 16 === strlen( $packed ) && "\0\0\0\0\0\0\0\0\0\0\xff\xff" === substr( $packed, 0, 12 ) ) {
			return implode( '.', array_slice( array_map( 'ord', str_split( substr( $packed, 12 ) ) ), 0, 3 ) ) . '.0/24';
		}
		return bin2hex( substr( $packed, 0, 6 ) ) . '::/48';
	}

	/**
	 * 16 lowercase hex characters: HMAC of the coarse network with this site's
	 * own secret salt. Not reversible by the Backend, stable per network.
	 * '' when the address is unknown.
	 */
	public static function client_bucket() {
		$network = self::coarse_network( self::client_ip() );
		if ( '' === $network ) {
			return '';
		}
		$salt = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'aicc';
		return substr( hash_hmac( 'sha256', $network, $salt ), 0, 16 );
	}

	/**
	 * Headers that tell the Backend which coarse client a RELAYED shopper
	 * request came from. Only the public relays add this (never the
	 * server-originated purchase/order dispatches, which run from cron),
	 * and only with the shopper's consent (see the check below).
	 */
	public static function bucket_headers() {
		// The bucket is derived from the shopper's IP address, so it leaves the site only for a shopper who consented to "statistics" (and with tracking on).
		// Without consent the header is omitted; the plugin's own local rate limit (rate_limited()) still protects the relays.
		if ( ! class_exists( 'AICC_Consent' ) || ! AICC_Consent::tracking_allowed() ) {
			return array();
		}
		$bucket = self::client_bucket();
		return '' === $bucket ? array() : array( 'X-AICC-Client-Bucket' => $bucket );
	}

	/**
	 * Counts one hit for ($scope, $subject) in the current window and reports
	 * whether the budget is exceeded. $subject defaults to the client's coarse
	 * network. Fail-soft: false (= not limited) on any error.
	 */
	public static function rate_limited( $scope, $max, $window = self::WINDOW, $subject = null ) {
		try {
			if ( null === $subject ) {
				$subject = self::coarse_network( self::client_ip() );
				if ( '' === $subject ) {
					$subject = 'unknown';
				}
			}
			$window = max( 1, min( 3600, (int) $window ) );
			if ( function_exists( 'apply_filters' ) ) {
				$max = (int) apply_filters( 'aicc_public_rate_limit_max', (int) $max, (string) $scope );
			}
			if ( $max <= 0 ) {
				return false; // a filter set 0 / negative = limiting off for this scope
			}
			$start = (int) ( floor( time() / $window ) * $window );
			$key   = preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $scope ) ) . '_' . self::subject_key( $subject ) . '_' . $start;
			return self::increment( $key, $window ) > $max;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * The part of a counter's option name that stands for the subject (the coarse network of the shopper, or a visitor token): 32 hex characters of an HMAC with this site's own
	 * secret salt. An unsalted md5 of an IPv4 /24 (only 2^24 possible values) could be reversed in seconds, so the stored option name would have disclosed the network.
	 */
	private static function subject_key( $subject ) {
		$salt = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'aicc';
		return substr( hash_hmac( 'sha256', 'aicc-rate-limit|' . (string) $subject, $salt ), 0, 32 );
	}

	/**
	 * Atomic increment of a windowed counter. Returns the new count.
	 */
	private static function increment( $key, $window ) {
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() && function_exists( 'wp_cache_incr' ) ) {
			wp_cache_add( $key, 0, self::CACHE_GROUP, $window + 5 );
			$n = wp_cache_incr( $key, 1, self::CACHE_GROUP );
			if ( false !== $n ) {
				return (int) $n;
			}
		}

		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) && method_exists( $wpdb, 'query' ) ) {
			$name = self::OPTION_PREFIX . $key;
			// One statement, one atomic increment (the options table's unique key).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one atomic increment on the options table's unique key (a rate-limit counter); caching it would defeat the counter.
			$wpdb->query( $wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = option_value + 1",
				$name,
				'1'
			) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the counter just incremented; must not be served from a cache.
			$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( 1 === self::rand( 1, 100 ) ) {
				self::prune();
			}
			return max( 1, $n );
		}

		// Last resort (no database handle): the legacy best-effort transient.
		$tkey  = 'aicc_rl_t_' . md5( $key );
		$count = (int) get_transient( $tkey ) + 1;
		set_transient( $tkey, $count, $window );
		return $count;
	}

	private static function rand( $min, $max ) {
		return function_exists( 'wp_rand' ) ? wp_rand( $min, $max ) : random_int( $min, $max );
	}

	/**
	 * Deletes counters whose window ended more than an hour ago (the window
	 * start epoch is the last `_` segment of the option name).
	 */
	public static function prune() {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return;
		}
		$cutoff = time() - 3600;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- housekeeping of the plugin's own expired rate-limit rows (prepared).
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(SUBSTRING_INDEX(option_name, '_', -1) AS UNSIGNED) < %d",
			$wpdb->esc_like( self::OPTION_PREFIX ) . '%',
			$cutoff
		) );
	}

	/**
	 * True when the raw request body is longer than $max bytes. Reads the raw
	 * body string (and the declared Content-Length), never the parsed JSON, so
	 * it can run before anything is decoded.
	 */
	public static function body_too_large( $request, $max ) {
		$length = (int) $request->get_header( 'content-length' );
		if ( $length > $max ) {
			return true;
		}
		return strlen( (string) $request->get_body() ) > $max;
	}

	/** Standard 429 for a limited relay. */
	public static function too_many_requests() {
		return new WP_Error(
			'aicc_rate_limited',
			__( 'Too many requests. Please try again shortly.', 'copilt-recommendations-for-woocommerce' ),
			array( 'status' => 429, 'headers' => array( 'Retry-After' => (string) self::WINDOW ) )
		);
	}

	/** Standard 413 for an oversized relay body. */
	public static function payload_too_large() {
		return new WP_Error(
			'aicc_payload_too_large',
			// Machine-readable relay error, never shown to a shopper (the widget/tracker ignore it): deliberately not a
			// translatable string, so it adds nothing to the merchant-copy catalog.
			'The request is too large.',
			array( 'status' => 413 )
		);
	}

	/**
	 * Bounded text: sanitized, NUL/control characters removed, cut to $max
	 * characters. Used when the server builds the forwarded payload.
	 */
	public static function text( $value, $max ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = (string) $value;
		$value = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value );
		if ( function_exists( 'sanitize_text_field' ) ) {
			$value = sanitize_text_field( $value );
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}
}
