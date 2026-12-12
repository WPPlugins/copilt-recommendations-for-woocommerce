<?php
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-aicc-minimiser.php'; // the one identifier validator

/**
 * Manages first-party visitor and session identification.
 *
 * visitor_id  — 1-year persistent cookie. Identifies the same browser across
 *               multiple sessions. Stored as `aci_vid`.
 *
 * session_id  — Rolling 30-minute cookie. A new session begins when the cookie
 *               expires or is absent. Stored as `aci_sid`.
 *
 * Both cookies are readable by JavaScript (httponly = false) so the frontend
 * tracker can include them in event payloads without an extra round-trip.
 */
class AICC_Visitor {

	const VISITOR_COOKIE  = 'aci_vid';
	const SESSION_COOKIE  = 'aci_sid';
	const VISITOR_EXPIRY  = YEAR_IN_SECONDS;
	const SESSION_EXPIRY  = 1800; // 30 minutes; renewed on every page load.

	public function __construct() {
		// Priority 1 — as early as possible, before any output is sent.
		add_action( 'init', array( $this, 'set_cookies' ), 1 );
	}

	/**
	 * Stage 6 fail-soft boundary: runs on 'init' priority 1 on EVERY
	 * storefront request, including cart/checkout, with no exclusion
	 * beyond admin/AJAX/REST -- exactly the class of hook the plugin's own
	 * fail-soft contract requires wrapping (class-aicc-fail-soft.php).
	 * AICC_Consent::tracking_allowed() calls third-party WP Consent API
	 * functions (wp_has_consent()/wp_get_consent_type()), which run
	 * apply_filters() any installed consent-management plugin can hook --
	 * an uncaught throw from a misbehaving one, with no wrapper here,
	 * would fatal the entire page request, checkout included. Found by
	 * independent review: every other AICC_Consent call site was already
	 * wrapped or non-critical; this was the one gap.
	 */
	public function set_cookies() {
		AICC_Fail_Soft::attempt( 'visitor:set_cookies', array( $this, 'do_set_cookies' ) );
	}

	public function do_set_cookies() {
		// Skip admin, REST API, AJAX, and wp-cron requests — cookies are only
		// needed on the storefront. wp-cron.php was found (Compatibility
		// Blocker Remediation §2B) to be the dominant real-world source of a
		// "headers already sent" warning here: WordPress core's own
		// wp-cron.php sends Expires/Cache-Control headers via header() near
		// the top of its bootstrap, BEFORE the 'init' hook (and therefore
		// this method) ever runs -- not a third-party plugin, and not
		// stray output from this plugin or any other. Since DISABLE_WP_CRON
		// is commonly unset, WordPress's default pseudo-cron spawns a
		// non-blocking wp-cron.php loopback on ordinary page loads whenever
		// a job is due; that loopback response is never seen by the
		// shopper's own browser (confirmed live: visitor identity stayed
		// stable across real navigation in every test), so this exclusion
		// doesn't change any shopper-facing behavior -- it only stops
		// pointless cookie-write attempts against a request that can never
		// deliver them to anyone, and the log noise that came with them.
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return;
		}

		// AICC_Consent::tracking_allowed() requires BOTH the merchant's
		// "Enable Tracking" setting AND the visitor's consent state (via
		// the generic WP Consent API, privacy-safe by default when no real
		// consent-management plugin is controlling consent) -- these
		// cookies must not be set unless both are true. Previously gated
		// on tracking_enabled alone (found during Stage 7 independent
		// review); then found to still fail-open with no consent-management
		// plugin installed (found via a real Complianz consent-rejection
		// test) -- see AICC_Consent's own docblock for the full rationale.
		// A store without an effective entitlement has no storefront footprint at all -- no AICC
		// identifier is set for its shoppers (existing ones are left alone, see below).
		// A store without an effective entitlement sets NO identifier. Existing ones are left alone (not
		// cleared): a short lapse -- a derived expiry before an early renewal is learned, a reconnect in
		// progress -- must not wipe returning shoppers' one-year attribution ids; nothing reads them while
		// the store is dormant (tracker script not loaded, data writes gated).
		if ( ! AICC_Commercial_Gate::storefront_enabled() ) {
			return;
		}
		if ( ! AICC_Consent::tracking_allowed() ) {
			// Actively remove any pre-existing identifier rather than merely
			// not creating a new one (found during independent review): a
			// merchant upgrading from a version of this plugin that set
			// these cookies unconditionally could have visitors already
			// carrying an aci_vid/aci_sid set before any consent check
			// existed. Leaving it in place would mean that never-actually-
			// gated identifier keeps being read by get_visitor_id()/
			// get_session_id() indefinitely, silently reused the first time
			// tracking_allowed() becomes true rather than a fresh one.
			$this->clear_cookies_if_present();
			return;
		}

		$this->ensure_visitor_id();
		$this->ensure_session_id();
	}

	private function clear_cookies_if_present() {
		if ( isset( $_COOKIE[ self::VISITOR_COOKIE ] ) ) {
			$this->set_cookie( self::VISITOR_COOKIE, '', time() - HOUR_IN_SECONDS );
			unset( $_COOKIE[ self::VISITOR_COOKIE ] );
		}
		if ( isset( $_COOKIE[ self::SESSION_COOKIE ] ) ) {
			$this->set_cookie( self::SESSION_COOKIE, '', time() - HOUR_IN_SECONDS );
			unset( $_COOKIE[ self::SESSION_COOKIE ] );
		}
	}

	private function ensure_visitor_id() {
		if ( '' !== self::get_visitor_id() ) {
			return; // Already set and well-formed; do not reset the expiry on every page load. A cookie that is not an id of ours is replaced below.
		}

		$vid = 'aci_' . $this->generate_id();
		$this->set_cookie( self::VISITOR_COOKIE, $vid, time() + self::VISITOR_EXPIRY );
		$_COOKIE[ self::VISITOR_COOKIE ] = $vid; // Make available for this request.
	}

	private function ensure_session_id() {
		// Always renew the session cookie to implement a rolling-expiry pattern.
		$sid = self::get_session_id();
		if ( '' === $sid ) { // absent, or not an id of ours: a new one is issued, a tampered value is never renewed
			$sid = 'aci_s_' . $this->generate_id();
		}

		$this->set_cookie( self::SESSION_COOKIE, $sid, time() + self::SESSION_EXPIRY );
		$_COOKIE[ self::SESSION_COOKIE ] = $sid;
	}

	private function set_cookie( $name, $value, $expires ) {
		setcookie( $name, $value, array(
			'expires'  => $expires,
			'path'     => '/',
			'domain'   => '',
			'secure'   => is_ssl(),
			'httponly' => false, // JS must be able to read these.
			'samesite' => 'Lax',
		) );
	}

	private function generate_id() {
		// wp_generate_uuid4() is available since WP 4.7.
		return wp_generate_uuid4();
	}

	// -------------------------------------------------------------------------
	// Static accessors — used by tracker and REST relay.
	// -------------------------------------------------------------------------

	/** The visitor id of the cookie, or '' when it is absent or not an id of this plugin's format (validated at READ, so a tampered cookie is never forwarded or renewed). */
	public static function get_visitor_id() {
		return self::read_id( self::VISITOR_COOKIE );
	}

	/** The session id of the cookie, or '' when it is absent or not an id of this plugin's format. */
	public static function get_session_id() {
		return self::read_id( self::SESSION_COOKIE );
	}

	private static function read_id( $cookie ) {
		if ( ! isset( $_COOKIE[ $cookie ] ) || ! is_string( $_COOKIE[ $cookie ] ) ) {
			return '';
		}
		return AICC_Minimiser::valid_id( wp_unslash( $_COOKIE[ $cookie ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- not stored or printed: only returned when it matches the strict allow-list pattern (letters, digits, - and _, 1 to 64 characters).
	}

	public static function get_user_id() {
		return is_user_logged_in() ? (int) get_current_user_id() : 0;
	}
}
