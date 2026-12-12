<?php
defined( 'ABSPATH' ) || exit;

/**
 * CP2A-5: commercial license activation and the merchant-facing connection
 * state machine.
 *
 * Product model (never violate): the Backend credential
 * (AICC_API_Client::get_credential()) answers "WHO is this store" and is
 * never merchant-entered or merchant-visible. The commercial license
 * answers "IS this store entitled" and is never used as, or exchanged for,
 * a Backend credential. Activation binds the two via a Control-Plane-
 * issued, single-use activation proof (see docs/activation-proof-contract.md,
 * Control Plane repo) -- this class only ever sees that proof for the
 * single request that consumes it; it is never persisted.
 *
 * Storage minimization (CP2A-5 §2): the plaintext license key exists only
 * as a local variable for the duration of activate() -- never written to
 * an option, transient, log, or notice, in either the success or failure
 * path. What IS persisted (all non-autoloaded, dedicated options, same
 * convention as AICC_API_Client's credential/registration bookkeeping):
 * a masked display value, the activation_ref, and the resolved
 * merchant-facing state. No plaintext-key encryption scheme is used or
 * needed, because the plaintext is simply never stored.
 *
 * State machine (CP2A-5 §6): exactly one persisted STATE_OPTION value,
 * written explicitly at every transition point below -- never re-derived
 * from scattered facts on the fly, so there is one unambiguous source of
 * truth for what the admin UI renders.
 */
class AICC_License_Client {

	// -------------------------------------------------------------------
	// Merchant-facing states
	// -------------------------------------------------------------------
	const STATE_LICENSE_REQUIRED          = 'license_required';
	const STATE_ACTIVE                    = 'active';
	const STATE_INVALID_LICENSE           = 'invalid_license';
	const STATE_EXPIRED                   = 'expired';
	const STATE_SUSPENDED                 = 'suspended';
	const STATE_REVOKED                   = 'revoked';
	const STATE_ACTIVATION_LIMIT_REACHED  = 'activation_limit_reached';
	const STATE_ACTIVATION_REMOVED        = 'activation_removed';
	const STATE_ORIGIN_MISMATCH           = 'origin_mismatch';
	// Independent-review finding: an entitlement status the Backend
	// reports that this Plugin build doesn't recognize (e.g. a future
	// Control-Plane status value not yet mapped here) used to collapse
	// into STATE_INVALID_LICENSE, wrongly implying the merchant's OWN key
	// was the problem. This is a distinct, neutral "we don't know" state.
	const STATE_UNKNOWN                   = 'unknown';
	// Control Plane accepted the activation but Backend has not confirmed
	// the binding yet (CP2A-5 §5/§10) -- a recoverable, non-alarming state,
	// never surfaced as an outright failure.
	const STATE_BACKEND_PENDING           = 'backend_pending';

	// Dedicated, non-autoloaded options -- deliberately never inside
	// AICC_Settings::OPTION_NAME (see class docblock: same rationale as
	// AICC_API_Client's credential/store_id split).
	const STATE_OPTION          = 'aicc_license_state';
	const STATE_MESSAGE_OPTION  = 'aicc_license_state_message';
	const STATE_UPDATED_OPTION  = 'aicc_license_state_updated_at';
	const ACTIVATION_REF_OPTION = 'aicc_license_activation_ref';
	const KEY_MASKED_OPTION     = 'aicc_license_key_masked';
	const PLAN_OPTION           = 'aicc_license_plan';
	// Independent-review finding: this value was mirrored by
	// AICC_API_Client but never actually read by anything here, so a
	// renewal was invisible to the merchant and a stale "active" status
	// (e.g. from a Control-Plane-side bookkeeping gap that never
	// dispatched an expiry event) could display forever. Now read back in
	// apply_entitlement() below to independently confirm a status of
	// "active"/"grandfathered" against the expiry this Plugin already has
	// in hand -- the same "local expiry always wins" precedence the
	// Backend itself applies in evaluate_entitlement(), applied
	// client-side too as defense in depth.
	const EXPIRES_AT_OPTION     = 'aicc_license_expires_at';
	// CP2A-9: when the license was actually PURCHASED (Control Plane's own
	// license.issued_at), as opposed to EXPIRES_AT_OPTION's plan-expiry
	// date or STATE_UPDATED_OPTION's last-state-change time -- see
	// AICC_Onboarding::get_value_report_anchor_at()'s own docblock for why
	// this exists: a merchant who connects days after purchasing must get
	// a 14-day guarantee window anchored to the purchase, not the
	// connection.
	const LICENSE_ISSUED_AT_OPTION = 'aicc_license_issued_at';

	// States that represent a currently-meaningful, real commercial
	// relationship worth protecting from being silently overwritten by a
	// different key pasted into the same field (CP2A-5 §16). Every OTHER
	// state -- including a stuck/never-really-bound one -- allows
	// activate() to run again; see its own guard below for why.
	const PROTECTED_STATES = array( self::STATE_ACTIVE, self::STATE_EXPIRED, self::STATE_SUSPENDED );

	// Live-E2E finding: a freshly-consumed activation proof always gets
	// entitlement.plan=null back SYNCHRONOUSLY (Backend's stores.py
	// bootstraps the entitlement row inline; the real plan/expiry only
	// arrive once the Control Plane's outbox cron delivers its signed
	// webhook, up to a few minutes later) -- and AICC_API_Client's own
	// daily-reconnect throttle means nothing would otherwise re-check for
	// up to 24h, leaving "Plan" blank right when a merchant is actually
	// watching the page they just activated on. This ONE-SHOT follow-up
	// (Action Scheduler, matching AICC_Historical_Backfill's own
	// as_schedule_single_action usage) does exactly one extra forced
	// resync a few minutes after activation and never reschedules itself
	// -- it does not change the steady-state once-daily policy Section 9
	// requires (no per-request/synchronous licensing validation).
	const FOLLOWUP_SYNC_HOOK   = 'aicc_license_followup_sync';
	const FOLLOWUP_SYNC_DELAY  = 6 * MINUTE_IN_SECONDS;

	/**
	 * Merchant-facing current state. Always one of the STATE_* constants
	 * above -- defaults to STATE_LICENSE_REQUIRED only because no
	 * transition has ever occurred yet (fresh install), never because of
	 * some derived absence-of-evidence check.
	 */
	public static function resolve_state() {
		$state = get_option( self::STATE_OPTION, '' );
		if ( '' === $state ) {
			return self::STATE_LICENSE_REQUIRED;
		}
		// Expiry is derived at READ time too: a store that last heard "active until <date>" must not
		// keep reading ACTIVE once that instant has passed just because the next refresh is late
		// (stalled cron, unreachable Backend). Only an ACTIVE state is ever re-derived -- a stored
		// revoked/suspended/removed verdict is never rewritten to "expired". Inclusive boundary,
		// matching the Backend (`now >= expires_at`).
		//
		// Three kinds of stored expiry (see expiry_kind()): ABSENT keeps the state (the Backend's first
		// activation answer carries none; the real date arrives with the next registration answer), a
		// VALID date is compared with the clock, and a MALFORMED value -- text that is not a date the
		// Backend could have sent -- can no longer be compared with anything, so the entitlement is
		// indeterminate: it reads UNKNOWN (closed, never "expired": the merchant is not asked to renew)
		// until the next refresh stores a usable date.
		if ( self::STATE_ACTIVE === $state ) {
			$raw_expiry = get_option( self::EXPIRES_AT_OPTION, '' );
			$kind       = self::expiry_kind( $raw_expiry );
			if ( self::EXPIRY_MALFORMED === $kind ) {
				return self::STATE_UNKNOWN;
			}
			if ( self::EXPIRY_VALID === $kind && self::expires_at_timestamp( $raw_expiry ) <= time() ) {
				return self::STATE_EXPIRED;
			}
		}
		return $state;
	}

	const EXPIRY_ABSENT    = 'absent';
	const EXPIRY_VALID     = 'valid';
	const EXPIRY_MALFORMED = 'malformed';

	/**
	 * What kind of expiry value is this? The three answers are deliberately different:
	 *
	 *  - ABSENT (null or an empty string): no date was reported. The Backend's `expires_at` column is
	 *    never null; the one answer that carries none is the registration answer that binds a fresh
	 *    activation proof, and a date arrives with the next answer (the follow-up sync about 6 minutes
	 *    later: the real one once the Control Plane's webhook has landed, until then the Backend's
	 *    bounded bootstrap date; then every refresh). Not an error, so the state is left as reported.
	 *  - VALID: an ISO 8601 date-time the Backend (or a MySQL DATETIME in UTC) could have sent, with a real
	 *    calendar date and clock time.
	 *  - MALFORMED: anything else (text that is not a date, an impossible date such as 2026-02-31 or the
	 *    zero date, a relative phrase such as "tomorrow", a bare number, an array). It cannot be compared
	 *    with the clock, so it must never keep an entitlement alive.
	 *
	 * Takes the stored/reported value as it is (never pre-cast to a string, which would turn an array
	 * into the word "Array" and a failed `false` into "").
	 */
	public static function expiry_kind( $raw ) {
		if ( null === $raw ) {
			return self::EXPIRY_ABSENT;
		}
		if ( ! is_string( $raw ) ) {
			return self::EXPIRY_MALFORMED;
		}
		$raw = trim( $raw, " \t\r\n" ); // not trim()'s default: it would also drop a NUL byte, which is corruption, not padding
		if ( '' === $raw ) {
			return self::EXPIRY_ABSENT;
		}
		return null === self::parse_expiry( $raw ) ? self::EXPIRY_MALFORMED : self::EXPIRY_VALID;
	}

	/**
	 * Unix timestamp for a VALID expiry, or null when it is absent or malformed (use expiry_kind() to
	 * tell those two apart). A string with no timezone designator ("2026-10-14 12:00:00") is UTC --
	 * never whatever timezone PHP happens to default to on this server.
	 */
	public static function expires_at_timestamp( $raw ) {
		return is_string( $raw ) ? self::parse_expiry( trim( $raw, " \t\r\n" ) ) : null;
	}

	/**
	 * Strict parser: YYYY-MM-DD, optionally followed by T or a space and HH:MM[:SS[.fraction]] and then, only
	 * after a time, optionally Z, +HH[:MM], -HH[:MM], UTC or GMT (a bare date is midnight UTC and takes
	 * no zone). Deliberately not strtotime(), which also accepts relative phrases ("tomorrow", "+10 years"), rolls an impossible date over to a real one and reads
	 * a bare number as a time of day -- all of which are corrupt data here, not dates. The result is
	 * computed with gmmktime(), so it does not depend on the server's timezone.
	 */
	private static function parse_expiry( $s ) {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,9})?)?(Z|[+-]\d{2}(?::?\d{2})?| ?UTC| ?GMT)?)?$/iD', $s, $m ) ) {
			return null;
		}
		$year  = (int) $m[1];
		$month = (int) $m[2];
		$day   = (int) $m[3];
		$hour  = isset( $m[4] ) && '' !== $m[4] ? (int) $m[4] : 0;
		$min   = isset( $m[5] ) && '' !== $m[5] ? (int) $m[5] : 0;
		$sec   = isset( $m[6] ) && '' !== $m[6] ? (int) $m[6] : 0;
		if ( $year < 1970 || ! checkdate( $month, $day, $year ) || $hour > 23 || $min > 59 || $sec > 59 ) {
			return null;
		}
		$offset = 0;
		$zone   = isset( $m[7] ) ? $m[7] : '';
		if ( '' !== $zone && preg_match( '/^([+-])(\d{2})(?::?(\d{2}))?$/', $zone, $z ) ) {
			$zh = (int) $z[2];
			$zm = isset( $z[3] ) && '' !== $z[3] ? (int) $z[3] : 0;
			if ( $zh > 23 || $zm > 59 ) {
				return null;
			}
			$offset = ( '-' === $z[1] ? -1 : 1 ) * ( $zh * HOUR_IN_SECONDS + $zm * MINUTE_IN_SECONDS );
		}
		$ts = gmmktime( $hour, $min, $sec, $month, $day, $year );
		return false === $ts ? null : $ts - $offset;
	}

	/**
	 * CP2A-16/17 (owner-identified gating defect, then owner-caught
	 * semantic-breadth correction): the ONE canonical predicate for "does
	 * this site actually hold a current, confirmed, paid entitlement right
	 * now" -- reused everywhere a gate needs to tell technical Backend
	 * registration (AICC_API_Client::is_registered() -- answers "WHO is
	 * this store," can become true via the automatic admin_init shadow
	 * re-registration with no commercial action at all) apart from real
	 * entitlement (answers "IS this store entitled right now" -- this
	 * class's own docblock).
	 *
	 * CP2A-17 correction: the first version of this method returned true
	 * for ANY state other than STATE_LICENSE_REQUIRED -- wrong. Enumerating
	 * every resolve_state() value against this plugin's own real state-
	 * transition code (apply_entitlement(), complete_activation(),
	 * handle_activation_error()) shows only STATE_ACTIVE represents a
	 * CURRENT, valid entitlement:
	 *
	 *   STATE_LICENSE_REQUIRED          -- never purchased (or payment
	 *                                      still pending -- that has no
	 *                                      distinct resolve_state() value
	 *                                      of its own; it IS this state).
	 *   STATE_ACTIVE                    -- the only real "yes." Backend
	 *                                      entitlement status 'active' or
	 *                                      'grandfathered', with this
	 *                                      plugin's own local expiry check
	 *                                      re-applied on top (apply_
	 *                                      entitlement() demotes a stale-
	 *                                      looking "active" back to
	 *                                      STATE_EXPIRED itself).
	 *   STATE_BACKEND_PENDING           -- a real purchase/activation WAS
	 *                                      accepted by the Control Plane,
	 *                                      but this site's own entitlement
	 *                                      confirmation from the Backend is
	 *                                      still in flight or came back
	 *                                      empty ("Waiting for license
	 *                                      confirmation"). Genuinely
	 *                                      unconfirmed -- never treated as
	 *                                      entitled. The real happy-path
	 *                                      post-payment flow does NOT
	 *                                      normally pass through this state
	 *                                      at all (complete_activation()'s
	 *                                      success path calls apply_
	 *                                      entitlement() with the real
	 *                                      entitlement block already in
	 *                                      hand, landing directly on
	 *                                      STATE_ACTIVE); this state exists
	 *                                      for the transient/degraded case,
	 *                                      and resolves to STATE_ACTIVE on
	 *                                      its own via the SAME throttled
	 *                                      daily reconnect (or an explicit
	 *                                      Retry Connection) the moment the
	 *                                      Backend actually confirms it --
	 *                                      no extra merchant click needed
	 *                                      once it does.
	 *   STATE_EXPIRED/SUSPENDED/REVOKED/
	 *   ACTIVATION_LIMIT_REACHED/
	 *   ACTIVATION_REMOVED              -- a real commercial relationship
	 *                                      existed (or exists elsewhere)
	 *                                      but this site does not currently
	 *                                      hold a usable entitlement.
	 *   STATE_INVALID_LICENSE           -- an activation attempt was made
	 *                                      and rejected; no entitlement was
	 *                                      ever established.
	 *   STATE_ORIGIN_MISMATCH           -- activate() could not even
	 *                                      determine this site's own
	 *                                      address; no entitlement
	 *                                      resulted.
	 *   STATE_UNKNOWN                   -- the Backend reported a status
	 *                                      this plugin build does not
	 *                                      recognize. Genuinely
	 *                                      indeterminate -- fails closed,
	 *                                      never assumed entitled.
	 *
	 * None of the above except STATE_ACTIVE authorizes real access. Mirrors
	 * exactly the check render_value_report_section() already used (STATE_
	 * ACTIVE === resolve_state()) since CP2A-9 -- this method simply
	 * extends that same, already-correct standard to the two other gates
	 * (AICC_Onboarding::should_auto_sync()/AICC_Catalog::ajax_bulk_sync(),
	 * AICC_Reco::is_onboarding_incomplete()) that were using the broader,
	 * wrong check. Does not affect AICC_Settings::render_page()'s own
	 * top-level UI gate (STATE_LICENSE_REQUIRED === resolve_state()), which
	 * intentionally shows the License card's own recovery UI -- not the
	 * pure onboarding hero -- for expired/suspended/revoked/backend_pending
	 * too; that is a UI-routing decision, deliberately untouched here, not
	 * an access-grant decision.
	 */
	public static function has_commercial_connection() {
		return self::STATE_ACTIVE === self::resolve_state();
	}

	/**
	 * The denying entitlement state this store is in (revoked / suspended /
	 * expired / activation_removed), or '' when there is nothing to warn
	 * about. Only a store that actually HELD a binding qualifies: a denying
	 * value with no binding means nothing was ever entitled here, and the
	 * never-purchased/onboarding flow owns that messaging. Used so the
	 * dashboard never shows a green "Active" over a lost entitlement.
	 */
	public static function entitlement_problem_state() {
		if ( ! self::has_active_binding() ) {
			return '';
		}
		$state = self::resolve_state();
		return in_array( $state, array( self::STATE_REVOKED, self::STATE_SUSPENDED, self::STATE_EXPIRED, self::STATE_ACTIVATION_REMOVED ), true ) ? $state : '';
	}

	/**
	 * The "how to get started" page on the AICC account site (derived from the configured account-site address, so a QA site
	 * points at its own). '' when no account site is configured. Only a link: nothing is requested from it.
	 */
	public static function get_started_url() {
		$base = self::get_base_url();
		return '' === $base ? '' : untrailingslashit( $base ) . '/get-started/';
	}

	/** Plans & Stores on the account site (where a plan is renewed or a store disconnected). */
	public static function plans_and_stores_url() {
		$base = self::get_base_url();
		return '' === $base ? '' : untrailingslashit( $base ) . '/my-account/aicc-licenses/';
	}

	const STORE_OPTIONS_TRANSIENT = 'aicc_license_store_options';
	// Short on purpose: an owner who frees a slot in Plans & Stores and comes straight back must see
	// "Reconnect" on the next reload, not a minute later. This only absorbs reload spam.
	const STORE_OPTIONS_TTL       = 10;
	const STORE_OPTIONS_FAIL_TTL  = 15;

	/**
	 * What can this DISCONNECTED store do next? Asked of the Control Plane (the owner's plan is its
	 * data, not ours) so the admin page can lead with an action that can actually succeed:
	 * reconnect (a free slot), manage stores / upgrade (the plan is full), renew (only an expired plan),
	 * or choose a plan. Sends only this store's own activation ref and origin. Admin-page only --
	 * never called from a storefront request. Cached briefly (and cleared whenever the state changes);
	 * a failure is cached even more briefly and returns null, so the page falls back to a neutral action
	 * instead of hammering an unreachable Control Plane or promising a reconnect it cannot verify.
	 *
	 * @return array|null { option, plan, plan_code, used, limit, upgrade_plan, manage_url, renew_url } or null.
	 */
	public static function get_store_options() {
		// WordPress.org profile: no request to the account site before the merchant has acknowledged what AICC receives.
		if ( ! AICC_Commercial_Gate::outbound_acknowledged() ) {
			return null;
		}
		$cached = get_transient( self::STORE_OPTIONS_TRANSIENT );
		if ( is_array( $cached ) ) {
			return ! empty( $cached['unavailable'] ) ? null : $cached;
		}
		$ref  = self::get_activation_ref();
		$base = self::get_base_url();
		if ( '' === $ref || '' === $base ) {
			return null;
		}
		$response = wp_remote_post( untrailingslashit( $base ) . '/wp-json/aicc-license/v1/store-options', array(
			'timeout' => 6, // admin page only; a slow answer degrades to the neutral action, never to a wrong one
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array(
				'activation_ref' => $ref,
				'site_origin'    => untrailingslashit( AICC_API_Client::get_site_origin() ),
			) ),
		) );
		$data = is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response )
			? null
			: json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || ! isset( $data['option'] ) || ! in_array( $data['option'], array( 'none', 'reconnect', 'full', 'renew', 'choose_plan' ), true ) ) {
			set_transient( self::STORE_OPTIONS_TRANSIENT, array( 'unavailable' => true ), self::STORE_OPTIONS_FAIL_TTL );
			return null;
		}
		// Links are only ever rendered when they point at the Control Plane this store is configured
		// against: a spoofed or compromised answer must not be able to put a foreign link on the page.
		$cp_host   = strtolower( (string) wp_parse_url( $base, PHP_URL_HOST ) );
		$own_host  = function ( $url ) use ( $cp_host ) {
			$url = esc_url_raw( (string) $url, array( 'http', 'https' ) );
			return ( '' !== $url && '' !== $cp_host && strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === $cp_host ) ? $url : '';
		};
		$clean = array(
			'option'       => $data['option'],
			'plan'         => isset( $data['plan'] ) ? sanitize_text_field( (string) $data['plan'] ) : '',
			'plan_code'    => isset( $data['plan_code'] ) ? sanitize_key( (string) $data['plan_code'] ) : '',
			'used'         => isset( $data['used'] ) ? max( 0, (int) $data['used'] ) : 0,
			'limit'        => isset( $data['limit'] ) ? max( 0, (int) $data['limit'] ) : 0,
			'upgrade_plan' => ! empty( $data['upgrade_plan'] ) ? sanitize_text_field( (string) $data['upgrade_plan'] ) : '',
			'manage_url'   => isset( $data['manage_url'] ) ? $own_host( $data['manage_url'] ) : '',
			'renew_url'    => isset( $data['renew_url'] ) ? $own_host( $data['renew_url'] ) : '',
			'inactive_status' => ( isset( $data['inactive_status'] ) && in_array( $data['inactive_status'], array( 'revoked', 'suspended' ), true ) ) ? $data['inactive_status'] : '',
			// P37 policy A: what the account says about THIS store (an activation), apart from the plan. 'suspended' = the plan allows fewer stores than were connected; the store keeps its data and is restored later.
			'store_state'     => ( isset( $data['store_state'] ) && in_array( $data['store_state'], array( 'active', 'suspended', 'removed' ), true ) ) ? $data['store_state'] : '',
		);
		set_transient( self::STORE_OPTIONS_TRANSIENT, $clean, self::STORE_OPTIONS_TTL );
		return $clean;
	}

	/**
	 * Why is this store suspended? Two different causes carry the same Backend verdict (`suspended`):
	 *  - 'plan'   the customer's PLAN itself is suspended (the Control Plane reports a suspended plan);
	 *  - 'stores' the plan is active but includes fewer stores than were connected, so the Control Plane suspended THIS store
	 *             (P37 policy: a downgrade never deletes a store; it is restored without reconnecting);
	 *  - ''       cannot be told (not suspended, no binding, or the Control Plane could not be asked): callers then say only what is true in both cases.
	 * The answer comes from the Control Plane's /store-options (the same single, cached, admin-side question a disconnected store already
	 * asks; nothing new is sent). The Backend's own answers (402 `suspended`, registration status) do not distinguish the two.
	 */
	public static function suspension_cause() {
		if ( self::STATE_SUSPENDED !== self::resolve_state() || ! self::has_active_binding() ) {
			return '';
		}
		$opts = self::get_store_options();
		if ( ! $opts ) {
			return '';
		}
		if ( '' !== $opts['inactive_status'] ) {
			return 'suspended' === $opts['inactive_status'] ? 'plan' : ''; // a suspended plan, or (revoked) something this page does not explain: never the store-limit text
		}
		return 'suspended' === $opts['store_state'] ? 'stores' : '';
	}

	/** The neutral wording shared by every route into STATE_UNKNOWN: it does not blame the merchant's key. */
	private static function unknown_state_message() {
		return __( 'Your Copilt license status could not be determined right now. Please contact support if this continues.', 'copilt-recommendations-for-woocommerce' );
	}

	public static function get_state_message() {
		// The stored message belongs to the STORED state. When the state is derived to EXPIRED at read
		// time (see resolve_state) the stored text still says "active" -- never show that.
		if ( self::STATE_EXPIRED === self::resolve_state() && self::STATE_EXPIRED !== get_option( self::STATE_OPTION, '' ) ) {
			return __( 'Your Copilt license has expired. Renew it to restore access.', 'copilt-recommendations-for-woocommerce' );
		}
		if ( self::STATE_UNKNOWN === self::resolve_state() && self::STATE_UNKNOWN !== get_option( self::STATE_OPTION, '' ) ) {
			return self::unknown_state_message(); // derived from an unusable stored expiry (see resolve_state)
		}
		return (string) get_option( self::STATE_MESSAGE_OPTION, '' );
	}

	public static function get_masked_key() {
		return (string) get_option( self::KEY_MASKED_OPTION, '' );
	}

	public static function get_plan() {
		return (string) get_option( self::PLAN_OPTION, '' );
	}

	public static function get_activation_ref() {
		return (string) get_option( self::ACTIVATION_REF_OPTION, '' );
	}

	/**
	 * Raw ISO-ish expiry string as last reported by the Backend, or ''
	 * when never known. Merchant-facing display only -- Backend remains
	 * the sole source of truth for actually gating anything.
	 */
	public static function get_expires_at() {
		$stored = get_option( self::EXPIRES_AT_OPTION, '' );
		return is_string( $stored ) ? $stored : ''; // a corrupt non-text row is never displayed
	}

	/**
	 * CP2A-9: raw MySQL datetime (UTC) string, or '' if never reported --
	 * either because this site activated against a Control Plane HEAD from
	 * before this field existed, or because it has never activated at all.
	 * Callers must treat '' as "unknown," not "activated at the Unix
	 * epoch."
	 */
	public static function get_license_issued_at() {
		return (string) get_option( self::LICENSE_ISSUED_AT_OPTION, '' );
	}

	/**
	 * CP2A-5 §16 (change-license safety): true once this site has ever
	 * obtained an activation_ref, regardless of its CURRENT entitlement
	 * status -- even a suspended/expired/removed binding must go through
	 * an explicit deactivate-elsewhere-first flow, never a silent
	 * overwrite just because a different key was pasted into the same
	 * field.
	 */
	public static function has_active_binding() {
		return '' !== self::get_activation_ref();
	}

	/** @var bool|null Effective-ACTIVE flag captured at the start of apply_entitlement() (before its options are overwritten). */
	private static $connected_before = null;

	private static function set_state( $state, $message = '' ) {
		delete_transient( self::STORE_OPTIONS_TRANSIENT ); // a state change makes any cached "what can this store do" stale
		$was_active = self::STATE_ACTIVE === get_option( self::STATE_OPTION, '' );
		$was_effective = null !== self::$connected_before ? self::$connected_before : ( self::STATE_ACTIVE === self::resolve_state() );
		self::$connected_before = null;
		$previous_state = (string) get_option( self::STATE_OPTION, '' );
		update_option( self::STATE_OPTION, $state, false );
		if ( self::STATE_BACKEND_PENDING === $state ) {
			if ( self::STATE_BACKEND_PENDING !== $previous_state || (int) get_option( self::PENDING_SINCE_OPTION, 0 ) <= 0 ) {
				update_option( self::PENDING_SINCE_OPTION, time(), false );
			}
		} elseif ( false !== get_option( self::PENDING_SINCE_OPTION, false ) ) {
			delete_option( self::PENDING_SINCE_OPTION );
		}
		if ( self::STATE_ACTIVE === $state && ! $was_effective && class_exists( 'AICC_Historical_Backfill' ) ) {
			// (Re)connection: the boundary between orders live sync may send and historical orders.
			AICC_Historical_Backfill::record_connection_time( time(), 'connected' );
		}
		if ( class_exists( 'AICC_Returning_Merchant' ) ) {
			AICC_Returning_Merchant::on_state_set( $state );
		} // remembers when the store went away
		if ( $was_active !== ( self::STATE_ACTIVE === $state ) ) {
			// The storefront's footprint just flipped: cached pages are now wrong either way.
			do_action( 'aicc_storefront_state_changed', $state );
		}
		update_option( self::STATE_MESSAGE_OPTION, $message, false );
		update_option( self::STATE_UPDATED_OPTION, time(), false );
	}

	/**
	 * Fixed-width cosmetic mask -- never reveals the key's real length
	 * (unlike a proportional mask), shows only the last 4 real characters,
	 * exactly the amount needed for a merchant to recognize "yes, that's
	 * my key" without reconstructing it.
	 *
	 * Live-E2E finding: the license key's own formatted groups (see the
	 * Control Plane's class-aicc-lm-key.php GROUP_SIZES) end with a
	 * single-character final group, e.g. "...9XGC1-NJCAP-W" -- taking the
	 * last 4 characters of the FORMATTED string (hyphens included) would
	 * show only 2 real characters plus a hyphen, not 4 real characters.
	 * Hyphens (or any non-alphanumeric formatting) are stripped first so
	 * the tail is always 4 real key characters regardless of grouping.
	 */
	public static function mask_key( $plaintext ) {
		$clean = preg_replace( '/[^A-Za-z0-9]/', '', (string) $plaintext );
		if ( '' === $clean ) {
			return '';
		}
		$tail = strtoupper( substr( $clean, -4 ) );
		return '•••• •••• •••• ' . $tail;
	}

	// -------------------------------------------------------------------
	// Control Plane endpoint resolution -- mirrors AICC_API_Client::
	// get_base_url() exactly in spirit (operator-only, no merchant-facing
	// setting, HTTPS-mandatory unless explicitly opted out for QA/local).
	// A deliberately SEPARATE constant/filter from the Backend's, since
	// the Control Plane and Backend are two different services.
	// -------------------------------------------------------------------

	public static function get_base_url() {
		$url = self::resolve_configured_endpoint();
		if ( '' === $url ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( 'https' !== $scheme ) {
			$insecure_allowed = defined( 'AICC_LICENSE_API_ENDPOINT_ALLOW_INSECURE' ) && AICC_LICENSE_API_ENDPOINT_ALLOW_INSECURE;
			$insecure_allowed = apply_filters( 'aicc_license_api_endpoint_allow_insecure', $insecure_allowed );
			if ( ! $insecure_allowed ) {
				return '';
			}
		}

		return untrailingslashit( $url );
	}

	/** Is this URL on the configured account site / licensing service's own origin (host and port)? */
	public static function is_license_service_url( $url ) {
		$base = self::get_base_url();
		if ( '' === $base ) {
			return false;
		}
		$b = wp_parse_url( $base );
		$u = wp_parse_url( (string) $url );
		if ( empty( $b['host'] ) || empty( $u['host'] ) ) {
			return false;
		}
		$port = function ( $p ) {
			if ( ! empty( $p['port'] ) ) {
				return (int) $p['port'];
			}
			return ( isset( $p['scheme'] ) && 'https' === strtolower( $p['scheme'] ) ) ? 443 : 80;
		};
		return rtrim( strtolower( $b['host'] ), '.' ) === rtrim( strtolower( $u['host'] ), '.' ) && $port( $b ) === $port( $u );
	}

	private static function resolve_configured_endpoint() {
		if ( defined( 'AICC_LICENSE_API_ENDPOINT' ) && AICC_LICENSE_API_ENDPOINT ) {
			return trim( (string) AICC_LICENSE_API_ENDPOINT );
		}
		$filtered = apply_filters( 'aicc_license_api_endpoint', '' );
		return trim( (string) $filtered );
	}

	/**
	 * Independent-review finding: AICC_API_Client::is_insecure_endpoint_opt_in_enabled()
	 * exists specifically so an operator who copy-pasted a QA wp-config.php
	 * into production gets a visible admin warning -- this licensing
	 * endpoint carries the one request that puts the PLAINTEXT license key
	 * in a body (see activate()) and had no equivalent accessor/warning at
	 * all. Mirrors the Backend one exactly.
	 */
	public static function is_insecure_endpoint_opt_in_enabled() {
		$insecure_allowed = defined( 'AICC_LICENSE_API_ENDPOINT_ALLOW_INSECURE' ) && AICC_LICENSE_API_ENDPOINT_ALLOW_INSECURE;
		return (bool) apply_filters( 'aicc_license_api_endpoint_allow_insecure', $insecure_allowed );
	}

	/**
	 * Merchant-facing URL for the Control Plane's own My Account area
	 * (activation removal, plan/renewal management) -- surfaced as a link
	 * only, this plugin never calls it. Falls back to '' (link hidden)
	 * when not configured, same fail-safe posture as every other
	 * operator-only endpoint here.
	 */
	public static function get_my_account_url() {
		if ( defined( 'AICC_LICENSE_MY_ACCOUNT_URL' ) && AICC_LICENSE_MY_ACCOUNT_URL ) {
			return trim( (string) AICC_LICENSE_MY_ACCOUNT_URL );
		}
		return trim( (string) apply_filters( 'aicc_license_my_account_url', '' ) );
	}

	// -------------------------------------------------------------------
	// Activation
	// -------------------------------------------------------------------

	/**
	 * Activates a license key against this site's own canonical origin
	 * and, on success, immediately binds the resulting proof to this
	 * installation's EXISTING Backend credential (CP2A-5 §1: the merchant
	 * never handles the proof or the Backend credential directly).
	 *
	 * $plaintext_key never leaves this function's local scope persisted
	 * anywhere -- only a masked display value survives past this call.
	 *
	 * @return array{ ok: bool, message: string, state?: string }
	 */
	public static function activate( $plaintext_key ) {
		if ( ! AICC_Commercial_Gate::outbound_acknowledged() ) {
			return array( 'ok' => false, 'message' => AICC_Settings::data_ack_required_message() );
		}
		$plaintext_key = trim( (string) $plaintext_key );
		if ( '' === $plaintext_key ) {
			return array( 'ok' => false, 'message' => __( 'Please enter a license key.', 'copilt-recommendations-for-woocommerce' ) );
		}

		// CP2A-5 §16: never silently overwrite a WORKING existing binding
		// just because a different key was submitted through the same
		// field -- but "working" means one of PROTECTED_STATES
		// (active/expired/suspended: a real, currently-or-recently-paid
		// commercial relationship), not merely "has_active_binding() is
		// true". Independent-review finding: the original version of this
		// guard blocked EVERY state once an activation_ref existed,
		// including states that represent NO working entitlement at all
		// (revoked, activation_removed, invalid_license, origin_mismatch,
		// activation_limit_reached, backend_pending) -- for which this
		// guard's own rejection message points the merchant at a recovery
		// step (remove the activation at Control Plane, or just retry)
		// that, once followed, produced a permanently inert card with no
		// way to ever activate again. None of those states have anything
		// live to protect: re-running activate() from any of them is
		// exactly the intended recovery, not an accidental overwrite.
		// Control Plane's /activate is idempotent for the SAME license+
		// origin, so re-submitting the SAME key is always safe and
		// consumes no additional seat; submitting a genuinely DIFFERENT
		// key while recovering is a deliberate, unusual merchant action
		// (not the common path) and is accepted as a known v1 trade-off
		// rather than built out further.
		if ( self::has_active_binding() && in_array( self::resolve_state(), self::PROTECTED_STATES, true ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'This site already has an active Copilt license. To use a different license key, first remove this site\'s activation from your Copilt account (My Account → Manage Activations), then activate the new key here.', 'copilt-recommendations-for-woocommerce' ),
			);
		}

		// Same normalization contract already proven between the Control
		// Plane and the Backend (AICC_API_Client::normalize_origin_url()) --
		// reused verbatim, never re-derived, so all three services agree
		// byte-for-byte on what "this site" means.
		$origin = AICC_API_Client::get_site_origin();
		if ( '' === $origin ) {
			self::set_state(
				self::STATE_ORIGIN_MISMATCH,
				__( 'Could not determine this site\'s address. Check Settings → General → Site Address and try again.', 'copilt-recommendations-for-woocommerce' )
			);
			return array( 'ok' => false, 'message' => self::get_state_message() );
		}

		$base_url = self::get_base_url();
		if ( '' === $base_url ) {
			return array( 'ok' => false, 'message' => __( 'Copilt licensing service is not configured. Please contact support.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$response = wp_remote_post( $base_url . '/wp-json/aicc-license/v1/activate', array(
			'timeout' => 15,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array(
				'license_key' => $plaintext_key,
				'site_origin' => $origin,
			) ),
		) );

		if ( is_wp_error( $response ) ) {
			// Transient (CP2A-5 §9): never persisted as the ongoing state --
			// there is no existing binding on this path (has_active_binding()
			// already returned above), so nothing here regresses an
			// already-working connection either way.
			return array( 'ok' => false, 'message' => __( 'Could not reach the Copilt licensing service. Please try again in a moment.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();

		if ( $code < 200 || $code >= 300 ) {
			return self::handle_activation_error( $data );
		}

		$activation_ref = isset( $data['activation_ref'] ) ? (string) $data['activation_ref'] : '';
		$proof          = isset( $data['activation_proof'] ) ? (string) $data['activation_proof'] : '';

		if ( '' === $proof ) {
			// Control Plane's own fail-soft branch: the activation is
			// already committed and idempotent (see AICC_LM_REST::activate()),
			// so simply asking the merchant to press Activate again is a
			// safe, complete recovery -- no seat is wasted by a repeat
			// attempt with the same key.
			return array( 'ok' => false, 'message' => __( 'License activated, but the connection could not be completed. Please try Activate again.', 'copilt-recommendations-for-woocommerce' ) );
		}

		// Computed BEFORE $plaintext_key goes out of scope -- the only
		// trace of the key that ever persists.
		$masked = self::mask_key( $plaintext_key );

		$issued_at = isset( $data['issued_at'] ) ? (string) $data['issued_at'] : '';

		return self::complete_activation( $activation_ref, $proof, $masked, $issued_at );
	}

	/**
	 * CP2A-8: the shared tail of every activation path, regardless of how
	 * the (activation_ref, proof) pair was obtained -- the manual-key
	 * form above, or a Connect AICC approval (see poll_connect() below).
	 * Backend has never known or cared how a proof was obtained; this is
	 * the one place that consumes one.
	 *
	 * $masked_key_display is null for a Connect AICC completion -- no
	 * plaintext key ever passes through that flow at all, so there is
	 * nothing to mask. KEY_MASKED_OPTION is left at whatever it already
	 * was (empty for a store's first-ever connection) rather than forced
	 * to some fabricated placeholder; the merchant-facing UI's own
	 * "License Key" status row already renders "Not shown" for an empty
	 * value, which is the honest state for a store that has never had a
	 * raw key pass through it.
	 */
	private static function complete_activation( $activation_ref, $proof, $masked_key_display, $issued_at = '' ) {
		$backend_result = AICC_API_Client::ensure_store_registered( true, $proof );

		update_option( self::ACTIVATION_REF_OPTION, $activation_ref, false );
		if ( null !== $masked_key_display ) {
			update_option( self::KEY_MASKED_OPTION, $masked_key_display, false );
		}
		// CP2A-9: only ever set once (add_option-style guard below), never
		// overwritten by a later reissue/reactivation/reconnect of the SAME
		// underlying license -- issued_at is a fact about when the license
		// was purchased, not about this particular activation call.
		// Keyed to the activation it was recorded for: a NEW plan on the same site (for example after a
		// refund) must carry its own purchase date, not the old plan's.
		if ( '' !== $issued_at && ( ! get_option( self::LICENSE_ISSUED_AT_OPTION ) || (string) get_option( 'aicc_license_issued_for', '' ) !== (string) $activation_ref ) ) {
			update_option( self::LICENSE_ISSUED_AT_OPTION, $issued_at, false );
			update_option( 'aicc_license_issued_for', (string) $activation_ref, false );
		}

		if ( empty( $backend_result['ok'] ) ) {
			// CP2A-5 §5/§10: Control Plane already committed the
			// activation -- must not be reported as unrecoverable or
			// leak the seat. The proof itself is single-use and short-
			// lived, so it is never persisted for a later retry; recovery
			// instead relies on Backend's own idempotent existing-store
			// handling (see the Backend's stores.py case A/B) the next
			// time retry_backend_connection() reconnects with no proof
			// at all -- if this attempt actually landed despite a lost
			// response, that reconnect will already find the entitlement
			// bound.
			self::set_state(
				self::STATE_BACKEND_PENDING,
				__( 'Your license was activated. We\'re having trouble completing the connection to Copilt. This usually resolves shortly. You can retry the connection below.', 'copilt-recommendations-for-woocommerce' )
			);
			return array( 'ok' => true, 'message' => self::get_state_message(), 'state' => self::STATE_BACKEND_PENDING );
		}

		self::apply_entitlement( $backend_result['entitlement'] ?? null );
		self::maybe_schedule_followup_sync();

		return array( 'ok' => true, 'message' => self::get_state_message(), 'state' => self::resolve_state() );
	}

	// -------------------------------------------------------------------
	// Connect AICC -- owner decision: raw license keys are not the normal
	// activation workflow. The customer never sees or enters a key; the
	// Control Plane's own authenticated "Connect AICC" page selects and
	// approves a license on the customer's behalf, and this Plugin only
	// ever polls for the resulting (activation_ref, proof) pair -- the
	// SAME pair the manual flow above already produces and consumes.
	// -------------------------------------------------------------------

	const CONNECT_TOKEN_OPTION = 'aicc_connect_pending_token';
	// A bank-transfer purchase can complete days later; the Control Plane rebuilds the result for
	// up to the same 7 days (AICC_LM_Connect::REBUILD_MAX_AGE).
	const CONNECT_TOKEN_TTL    = 7 * DAY_IN_SECONDS;
	const CONNECT_STARTED_AT_OPTION = 'aicc_connect_pending_started_at';
	// P41 E2E F2: when the store first entered backend_pending (kept while it stays there, removed on any other state), so "registered, plan never confirmed" can be told
	// from "confirmation is a minute away". Written only by a state change, never by an upgrade.
	const PENDING_SINCE_OPTION      = 'aicc_license_pending_since';
	const PLAN_CONFIRM_SECONDS      = 120;   // how long a store may wait for its plan to be confirmed before the merchant is offered Connect again
	const PLAN_RETRY_THROTTLE       = 'aicc_plan_retry_throttle';
	const CONNECT_TOKEN_BYTES  = 24; // 192 bits hex-encoded -- comfortably over Control Plane's own AICC_LM_Connect::TOKEN_MIN_LENGTH (24 hex chars / 96 bits).

	/**
	 * CP2A-12 (owner-observed defect): an owner placed a real BACS order
	 * from a Connect AICC attempt, then -- with no indication anything had
	 * happened -- triggered a fresh attempt, which silently overwrote
	 * CONNECT_TOKEN_OPTION's single transient slot. The real order kept
	 * existing server-side, but the Plugin had permanently lost the only
	 * token that could ever poll its way to it: had that order later been
	 * completed, the license would issue correctly on the Control Plane,
	 * but this installation would never learn about it.
	 *
	 * A plain option (no expiry, unlike CONNECT_TOKEN_OPTION's 2-day
	 * transient) set the FIRST time a poll confirms a real order exists for
	 * a token (see poll_connect()'s 'payment_pending' branch) -- once set,
	 * initiate_connect() refuses to start a competing attempt until this
	 * one reaches a terminal outcome (connected, or the order itself is
	 * cancelled/refunded/failed). get_pending_connect_token() prefers this
	 * over the plain transient, so a real purchase's tracking also survives
	 * arbitrarily long past that transient's own 2-day window -- a BACS
	 * order can legitimately sit on-hold far longer.
	 */
	const ACTIVE_PURCHASE_TOKEN_OPTION = 'aicc_connect_active_purchase_token';

	/**
	 * Starts a new connect attempt: a fresh, unguessable token (never
	 * derived from anything guessable -- random_bytes(), not wp_rand()),
	 * stored locally only long enough for this Plugin's own poll to
	 * recognize its own pending request, and the Control Plane URL to
	 * open in a new tab. Guarded by the same PROTECTED_STATES check the
	 * manual form already uses -- an already-connected store is not
	 * silently re-pointed at a different license by a stray click.
	 *
	 * @return array{ ok: bool, message?: string, connect_url?: string }
	 */
	/**
	 * CP2A-10: lets the Settings page decide, on every load (not just
	 * immediately after a button click), whether to auto-resume polling
	 * for an in-flight connect attempt -- e.g. a merchant who bought a
	 * plan, closed the tab, and comes back later after their BACS payment
	 * clears must never need to click "Connect AICC" again to pick up the
	 * result (see render_connect_aicc_panel()'s own auto-resume script).
	 */
	/**
	 * P41: seconds since the pending Connect attempt started (the plain pending state only: a real purchase is tracked server side for much longer),
	 * or null when there is no such attempt or its start was not recorded (an attempt begun by an older version of the plugin).
	 */
	public static function pending_connect_age() {
		if ( '' === self::get_pending_connect_token() || self::has_active_purchase() ) {
			return null;
		}
		$at = (int) get_option( self::CONNECT_STARTED_AT_OPTION, 0 );
		return $at > 0 ? max( 0, time() - $at ) : null;
	}

	/**
	 * P41 E2E F2: seconds the store has been waiting for its plan to be confirmed (backend_pending), or null when it is not waiting or the start was not recorded
	 * (a store that entered the state under an older version; ensure_pending_since() records it the first time the setup guide or the lifecycle page sees it).
	 */
	public static function plan_pending_age() {
		if ( self::STATE_BACKEND_PENDING !== self::resolve_state() ) {
			return null;
		}
		$at = (int) get_option( self::PENDING_SINCE_OPTION, 0 );
		return $at > 0 ? max( 0, time() - $at ) : null;
	}

	/** Records when the store was first seen waiting (only when it is waiting and nothing was recorded); returns the age. */
	public static function ensure_pending_since() {
		if ( self::STATE_BACKEND_PENDING === self::resolve_state() && (int) get_option( self::PENDING_SINCE_OPTION, 0 ) <= 0 ) {
			update_option( self::PENDING_SINCE_OPTION, time(), false );
		}
		return self::plan_pending_age();
	}

	/** Registered with the Backend, holding a binding, plan not confirmed: the state where "connected" must not be claimed. */
	public static function is_registered_but_unconfirmed() {
		return class_exists( 'AICC_API_Client' ) && AICC_API_Client::is_registered() && self::has_active_binding() && self::STATE_BACKEND_PENDING === self::resolve_state();
	}

	/**
	 * P41 E2E F2: really retry now. A Backend outage during the connection can leave the store registered with NO entitlement (the Backend recorded the Control Plane's
	 * event before the store existed and does not re-apply it, and registering without a proof confirms nothing). This asks the Backend again (forced), applies what it says,
	 * and finishes an approved attempt the Control Plane still holds. It never starts a new connection: that is the merchant's explicit "Connect again".
	 *
	 * @param bool $force Ignore the 30 second throttle (a button press).
	 * @return bool True when the store is ACTIVE afterwards.
	 */
	public static function refresh_entitlement_now( $force = true ) {
		if ( self::STATE_BACKEND_PENDING !== self::resolve_state() || ! self::has_active_binding() ) {
			return self::STATE_ACTIVE === self::resolve_state();
		}
		if ( ! $force ) {
			if ( get_transient( self::PLAN_RETRY_THROTTLE ) ) {
				return false;
			}
			set_transient( self::PLAN_RETRY_THROTTLE, 1, 30 );
		}
		$result = AICC_API_Client::ensure_store_registered( true );
		if ( ! empty( $result['ok'] ) ) {
			self::apply_entitlement( $result['entitlement'] ?? null );
		}
		if ( self::STATE_BACKEND_PENDING === self::resolve_state() ) {
			self::resume_pending_completion( true );
		}
		return self::STATE_ACTIVE === self::resolve_state();
	}

	public static function get_pending_connect_token() {
		$active = (string) get_option( self::ACTIVE_PURCHASE_TOKEN_OPTION, '' );
		if ( '' !== $active ) {
			return $active;
		}
		$token = get_transient( self::CONNECT_TOKEN_OPTION );
		return $token ? (string) $token : '';
	}

	/**
	 * True once a poll has confirmed a real, unresolved order exists for
	 * the current connect attempt -- see ACTIVE_PURCHASE_TOKEN_OPTION.
	 */
	public static function has_active_purchase() {
		return '' !== (string) get_option( self::ACTIVE_PURCHASE_TOKEN_OPTION, '' );
	}

	/**
	 * CP2A-11: recovery for an interrupted Connect flow. The connect_url
	 * built by initiate_connect() is otherwise only ever handed to the
	 * browser once, in that same AJAX response -- if the customer closes
	 * that tab and reloads the Settings page, there was previously no way
	 * to get back to it short of starting an entirely new attempt. The
	 * connect page's own state (login, plan chooser, in-progress checkout)
	 * is derived fresh from CURRENT server-side auth/order state every time
	 * it loads -- nothing about the URL itself is single-use -- so
	 * reconstructing the exact same URL from the still-pending token is a
	 * safe, correct way to "reopen" the SAME connect attempt.
	 */
	public static function get_pending_connect_url() {
		$token = self::get_pending_connect_token();
		if ( '' === $token ) {
			return '';
		}
		$origin   = AICC_API_Client::get_site_origin();
		$base_url = self::get_base_url();
		if ( '' === $origin || '' === $base_url ) {
			return '';
		}
		return self::build_connect_url( $base_url, $token, $origin, get_bloginfo( 'name' ) );
	}

	private static function build_connect_url( $base_url, $token, $origin, $store_name ) {
		return add_query_arg(
			array(
				'token'      => $token,
				'origin'     => rawurlencode( $origin ),
				// CP2A-9 (item 11): DISPLAY ONLY -- "Connect Self Beauty to
				// AICC?" reads better than a bare domain. The Control Plane
				// must never use this for any security decision (binding
				// stays on `origin` alone, unforgeable by this site since it
				// is independently re-derived server-side by the activation
				// call itself) -- this is purely the merchant's own
				// WordPress site title, which they control anyway, exactly
				// like `origin`'s own domain is already merchant-controlled.
				'store_name' => rawurlencode( $store_name ),
			),
			untrailingslashit( $base_url ) . '/my-account/connect-aicc/'
		);
	}

	const PLAN_SUMMARY_CACHE = 'aicc_plan_summary_cache';

	/** Whether the plugin may show plan prices and the guarantee line (private build: yes; the WordPress.org defaults file switches it off). */
	public static function plan_pricing_enabled() {
		return (bool) apply_filters( 'aicc_show_plan_pricing', true );
	}

	/**
	 * CP2A-11: the first-time onboarding screen shows a compact plan/price
	 * summary (Solo/Studio/Agency). Fetched live from the Control Plane's
	 * canonical WooCommerce catalog -- never hardcoded here, where it could
	 * silently drift from whatever the operator actually charges (the same
	 * principle CP2A-10's checkout pricing already follows). Only a
	 * successful, non-empty result is cached -- a transient network hiccup
	 * must never freeze a stale/empty summary in place for a full hour.
	 *
	 * @return array List of array{plan_code,name,price,currency,activation_limit}, or empty on failure.
	 */
	public static function get_plan_summary() {
		// The WordPress.org build shows no price, plan list or guarantee (purchases are not open; Plugin Directory guidelines 5 and 6): no request either.
		if ( ! self::plan_pricing_enabled() ) {
			return array();
		}
		// Nor before the merchant has acknowledged what AICC receives (WordPress.org profile).
		if ( ! AICC_Commercial_Gate::outbound_acknowledged() ) {
			return array();
		}
		$cached = get_transient( self::PLAN_SUMMARY_CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$base_url = self::get_base_url();
		if ( '' === $base_url ) {
			return array();
		}

		$response = wp_remote_get( untrailingslashit( $base_url ) . '/wp-json/aicc-license/v1/plans', array( 'timeout' => 5 ) );
		if ( is_wp_error( $response ) ) {
			return array();
		}

		$data  = json_decode( wp_remote_retrieve_body( $response ), true );
		$plans = ( is_array( $data ) && ! empty( $data['plans'] ) && is_array( $data['plans'] ) ) ? $data['plans'] : array();
		if ( ! empty( $plans ) ) {
			set_transient( self::PLAN_SUMMARY_CACHE, $plans, HOUR_IN_SECONDS );
		}
		return $plans;
	}

	public static function initiate_connect() {
		if ( ! AICC_Commercial_Gate::outbound_acknowledged() ) {
			return array( 'ok' => false, 'message' => AICC_Settings::data_ack_required_message() );
		}
		if ( self::has_active_binding() && in_array( self::resolve_state(), self::PROTECTED_STATES, true ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'This site already has an active Copilt license. To connect a different license, first remove this site\'s activation from your Copilt account (My Account → Connected stores).', 'copilt-recommendations-for-woocommerce' ),
			);
		}

		// CP2A-12 (independent-review finding -- a real gap in the first
		// version of this fix, found by review rather than assumed safe):
		// ACTIVE_PURCHASE_TOKEN_OPTION is only ever SET as a side effect of
		// an actual poll_connect() call succeeding against a live order.
		// The browser's own background polling loop has a budget (~5
		// minutes per page load, see MAX_POLL_ATTEMPTS in render_connect_
		// aicc_script()) and simply stops if nothing resolves in time --
		// which a slower checkout (BACS in particular: filling in billing
		// details, reading transfer instructions) can easily outlast. If
		// the customer places that order AFTER polling has already given
		// up, and returns to that same, never-reloaded tab, NO poll has
		// run since the order started existing -- the marker was never
		// set, and a "Start over" click here would silently reproduce the
		// exact defect this whole mechanism exists to close.
		//
		// Fix: whenever a token is currently pending but not yet marked
		// active, check its LIVE status right now, synchronously, before
		// deciding whether a new attempt may start at all -- correctness
		// here must never depend on whether background polling happened
		// to still be running.
		$existing_token = get_transient( self::CONNECT_TOKEN_OPTION );
		if ( $existing_token && ! self::has_active_purchase() ) {
			$live_check = self::poll_connect( (string) $existing_token );
			if ( ! empty( $live_check['ok'] ) && 'connected' === $live_check['status'] ) {
				// Rare race: the customer's own prior attempt finished
				// completing in the instant before this click -- nothing
				// new to start, just reflect what already happened.
				return array(
					'ok'      => false,
					'message' => __( 'Copilt just finished connecting this store. Reload this page to see it.', 'copilt-recommendations-for-woocommerce' ),
				);
			}
			// A 'payment_pending' result above already promoted the
			// marker as poll_connect()'s own side effect; 'payment_failed'
			// already cleared it (nothing to protect); 'pending'/'expired'
			// leave it unset (nothing existed to protect in the first
			// place) -- the check immediately below now reflects reality
			// either way, not what background polling last happened to see.
		}

		// CP2A-12 (owner-observed defect, see ACTIVE_PURCHASE_TOKEN_OPTION's
		// own docblock): a real, unresolved purchase must never be silently
		// discarded by a fresh "Get started"/"Start over" click. The panel
		// does not normally offer either button while this is set (it shows
		// the Payment Pending state instead, see render_connect_aicc_panel())
		// -- this is the server-side backstop against a stale second tab or
		// a duplicate request racing an in-flight page load.
		if ( self::has_active_purchase() ) {
			return array(
				'ok'      => false,
				'message' => __( 'You have a purchase awaiting payment confirmation. Copilt will connect this store automatically once it clears. Reload this page to see its status.', 'copilt-recommendations-for-woocommerce' ),
			);
		}

		$origin = AICC_API_Client::get_site_origin();
		if ( '' === $origin ) {
			return array( 'ok' => false, 'message' => __( 'Could not determine this site\'s address. Check Settings → General → Site Address and try again.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$base_url = self::get_base_url();
		if ( '' === $base_url ) {
			return array( 'ok' => false, 'message' => __( 'Copilt licensing service is not configured. Please contact support.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$token = bin2hex( random_bytes( self::CONNECT_TOKEN_BYTES ) );
		// CP2A-10: extended from 10 minutes -- a "no eligible license yet"
		// connect attempt can now resolve via a real WooCommerce purchase,
		// including a BACS/bank-transfer order that sits on-hold for days
		// awaiting manual admin confirmation (see AICC_LM_Connect's own
		// PURCHASE_PENDING_TTL comment on the Control Plane side for the
		// full reasoning). Deliberately longer than that server-side
		// window (2 days vs. the Control Plane's 24 hours) so this
		// installation's own "I have a pending attempt" memory outlives
		// the server-side payload, rather than the reverse -- if this
		// expired FIRST, a genuinely-completed purchase's result could
		// arrive with nothing here left to recognize it.
		// CP2A-11: overwriting CONNECT_TOKEN_OPTION here is the entire
		// "abandon the old pending attempt, start a fresh one" mechanism --
		// calling this while a DIFFERENT token is already pending (the
		// "Start over" action, see render_connect_aicc_script()) discards
		// it intentionally: this single-value transient can only ever
		// track one in-flight attempt per site, and there is no legitimate
		// reason to keep watching an attempt the merchant explicitly chose
		// to abandon.
		set_transient( self::CONNECT_TOKEN_OPTION, $token, self::CONNECT_TOKEN_TTL );
		// P41: when this attempt started, so the setup guide can say plainly that it is older than the Control Plane's five-minute hold of an approved result.
		update_option( self::CONNECT_STARTED_AT_OPTION, time(), false );

		$connect_url = self::build_connect_url( $base_url, $token, $origin, get_bloginfo( 'name' ) );

		return array( 'ok' => true, 'connect_url' => $connect_url, 'token' => $token );
	}

	/**
	 * Polls Control Plane once for the outcome of a pending connect
	 * attempt. Returns 'pending' for anything short of a genuine
	 * approval -- including a token this installation never issued
	 * (nothing here trusts a client-supplied token beyond matching it
	 * against CONNECT_TOKEN_OPTION first), so a stale/forged poll can
	 * never trigger completion.
	 *
	 * @return array{ ok: bool, status: string, message?: string, state?: string }
	 */
	public static function poll_connect( $token ) {
		if ( ! AICC_Commercial_Gate::outbound_acknowledged() ) {
			return array( 'ok' => false, 'status' => 'error', 'message' => AICC_Settings::data_ack_required_message() );
		}
		// CP2A-12: a real, order-confirmed attempt is tracked in the
		// durable ACTIVE_PURCHASE_TOKEN_OPTION (no expiry), which takes
		// precedence over the plain 2-day transient -- see its own
		// docblock. A poll for either one, while it's the currently known
		// token, is legitimate.
		$active_token  = (string) get_option( self::ACTIVE_PURCHASE_TOKEN_OPTION, '' );
		$pending_token = get_transient( self::CONNECT_TOKEN_OPTION );
		$known_token   = '' !== $active_token ? $active_token : ( $pending_token ? (string) $pending_token : '' );
		if ( '' === $known_token || ! hash_equals( $known_token, (string) $token ) ) {
			if ( '' === $known_token && self::STATE_ACTIVE === self::resolve_state() ) {
				// A second browser tab whose poll lands after the first one completed the
				// connection: the store IS connected -- say so instead of "expired".
				return array( 'ok' => true, 'status' => 'connected', 'message' => self::get_state_message(), 'state' => self::STATE_ACTIVE );
			}
			return array( 'ok' => false, 'status' => 'expired', 'message' => __( 'This connection attempt has expired. Please try Connect Copilt again.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$base_url = self::get_base_url();
		if ( '' === $base_url ) {
			return array( 'ok' => false, 'status' => 'error', 'message' => __( 'Copilt licensing service is not configured.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$response = wp_remote_get( add_query_arg( 'token', $token, untrailingslashit( $base_url ) . '/wp-json/aicc-license/v1/connect/poll' ), array( 'timeout' => 10 ) );
		if ( is_wp_error( $response ) ) {
			return array( 'ok' => true, 'status' => 'pending' ); // Transient network hiccup -- the browser's own poll loop will simply try again.
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();
		$status = isset( $data['status'] ) ? (string) $data['status'] : 'pending';

		if ( 'payment_pending' === $status ) {
			// CP2A-12: the first confirmation that a real order exists for
			// this token -- promote it to the durable, non-overwritable
			// marker (see ACTIVE_PURCHASE_TOKEN_OPTION's own docblock).
			if ( '' === $active_token ) {
				update_option( self::ACTIVE_PURCHASE_TOKEN_OPTION, (string) $token, false );
			}
			return array(
				'ok'        => true,
				'status'    => 'payment_pending',
				'plan_code' => isset( $data['plan_code'] ) ? (string) $data['plan_code'] : '',
				'order_id'  => isset( $data['order_id'] ) ? (int) $data['order_id'] : 0,
			);
		}

		if ( 'expired' === $status ) {
			// CP2A-19: the Control Plane reports this attempt abandoned or
			// superseded (e.g. an abandon whose response was lost, or one
			// made from another tab). Nothing here can ever complete, so
			// release both markers and let the panel return to Get started
			// instead of polling "Waiting for approval" forever.
			delete_option( self::ACTIVE_PURCHASE_TOKEN_OPTION );
			delete_transient( self::CONNECT_TOKEN_OPTION );
			return array( 'ok' => false, 'status' => 'expired', 'message' => __( 'This setup was canceled. You can start again.', 'copilt-recommendations-for-woocommerce' ) );
		}

		if ( 'payment_failed' === $status ) {
			// CP2A-12: the order reached a terminal negative status
			// (cancelled/refunded/failed) -- nothing left to protect;
			// clear both markers so a fresh attempt is possible again.
			delete_option( self::ACTIVE_PURCHASE_TOKEN_OPTION );
			delete_transient( self::CONNECT_TOKEN_OPTION );
			return array(
				'ok'        => true,
				'status'    => 'payment_failed',
				'plan_code' => isset( $data['plan_code'] ) ? (string) $data['plan_code'] : '',
			);
		}

		if ( 'approved' !== $status ) {
			// CP2A-10: plain "nothing has happened yet" -- the Settings
			// page shows different, honest copy per branch above.
			return array( 'ok' => true, 'status' => 'pending' );
		}

		$activation_ref = isset( $data['activation_ref'] ) ? (string) $data['activation_ref'] : '';
		$proof          = isset( $data['activation_proof'] ) ? (string) $data['activation_proof'] : '';
		if ( '' === $proof || '' === $activation_ref ) {
			return array( 'ok' => true, 'status' => 'pending' ); // Malformed/incomplete -- do not consume the token on a partial result.
		}

		// COMPLETION. The Control Plane no longer destroys the result by delivering it (a poll whose
		// response is lost on a busy server must be recoverable), so this side must be safe to run
		// more than once and from more than one request:
		//  - a completion lock (a stale one, from a request that died, is taken over);
		//  - a store that is already connected to THIS activation is not registered again (the
		//    proof may already be consumed -- that would turn a good connection into backend_pending);
		//  - the local markers are cleared, and the Control Plane told the connection was taken
		//    (/connect/ack, which retires its copy), ONLY once the store is really ACTIVE. If the
		//    Backend could not be reached, the attempt stays recoverable: the markers are kept and the
		//    next poll receives the same proof again. That is bounded by TIME (COMPLETION_WINDOW), after
		//    which the attempt is handed over to "Retry connection" instead of polling for ever.
		if ( ! self::acquire_completion_lock() ) {
			return array( 'ok' => true, 'status' => 'pending' ); // Another request is completing it; the next poll sees the outcome.
		}
		try {
			// Retries after a failed completion are spaced out (a struggling Backend is not hammered
			// every poll) and bounded by TIME, keyed to THIS token (a previous attempt's state never
			// shortens a new one).
			$retry = get_option( self::COMPLETION_STATE_OPTION, array() );
			$retry = ( is_array( $retry ) && ( $retry['token'] ?? '' ) === (string) $token ) ? $retry : array();
			if ( ! empty( $retry['last'] ) && ( time() - (int) $retry['last'] ) < self::COMPLETION_RETRY_SPACING ) {
				return array( 'ok' => true, 'status' => 'pending' );
			}
			if ( self::STATE_ACTIVE === self::resolve_state() && hash_equals( self::get_activation_ref(), $activation_ref ) ) {
				$result = array( 'ok' => true, 'message' => self::get_state_message(), 'state' => self::STATE_ACTIVE );
			} else {
				$issued_at = isset( $data['issued_at'] ) ? (string) $data['issued_at'] : '';
				$result    = self::complete_activation( $activation_ref, $proof, null, $issued_at );
			}
			if ( self::STATE_ACTIVE !== self::resolve_state() ) {
				$first = isset( $retry['first'] ) ? (int) $retry['first'] : time();
				if ( ( time() - $first ) <= self::COMPLETION_WINDOW ) {
					update_option( self::COMPLETION_STATE_OPTION, array( 'token' => (string) $token, 'first' => $first, 'last' => time() ), false );
					return array( 'ok' => true, 'status' => 'pending' );
				}
				// The window is over: hand over to the "Retry connection" action (state is backend_pending).
				delete_option( self::COMPLETION_STATE_OPTION );
				self::clear_connect_markers( $token );
				return array_merge( array( 'ok' => true, 'status' => 'connected' ), $result );
			}
			delete_option( self::COMPLETION_STATE_OPTION );
			self::acknowledge_connect( $token, $activation_ref );
			self::clear_connect_markers( $token );
		} finally {
			delete_option( self::COMPLETION_LOCK_OPTION );
		}
		return array_merge( array( 'ok' => true, 'status' => 'connected' ), $result );
	}

	/** Clears the pending markers -- but only the ones that belong to THIS attempt (a newer attempt keeps its own). */
	private static function clear_connect_markers( $token ) {
		$pending = get_transient( self::CONNECT_TOKEN_OPTION );
		if ( $pending && hash_equals( (string) $pending, (string) $token ) ) {
			delete_transient( self::CONNECT_TOKEN_OPTION );
		}
		$active = (string) get_option( self::ACTIVE_PURCHASE_TOKEN_OPTION, '' );
		if ( '' !== $active && hash_equals( $active, (string) $token ) ) {
			delete_option( self::ACTIVE_PURCHASE_TOKEN_OPTION );
		}
	}

	const COMPLETION_STATE_OPTION    = 'aicc_connect_completion_state';
	const COMPLETION_RETRY_SPACING   = 15;  // seconds between completion attempts after a failure
	const COMPLETION_WINDOW          = 600; // seconds to keep retrying before handing over to Retry connection
	const ACK_RETRY_HOOK             = 'aicc_connect_ack_retry';
	const COMPLETION_LOCK_OPTION = 'aicc_connect_completing';
	const COMPLETION_LOCK_TTL    = 60; // A lock older than this belongs to a request that died.

	private static function acquire_completion_lock() {
		if ( add_option( self::COMPLETION_LOCK_OPTION, time(), '', false ) ) {
			return true;
		}
		$held_since = (int) get_option( self::COMPLETION_LOCK_OPTION, 0 );
		if ( ( time() - $held_since ) > self::COMPLETION_LOCK_TTL ) {
			update_option( self::COMPLETION_LOCK_OPTION, time(), false );
			return true;
		}
		return false;
	}

	/**
	 * Best-effort: tell the Control Plane this connection was taken, naming the activation_ref it
	 * delivered (proof of receipt) so it retires its copy. A failed ack is retried a few times via
	 * WP-Cron; leaving it unacked is harmless (the result simply expires).
	 */
	private static function acknowledge_connect( $token, $activation_ref, $attempt = 1 ) {
		$base_url = self::get_base_url();
		if ( '' === $base_url ) {
			return;
		}
		$response = wp_remote_post( untrailingslashit( $base_url ) . '/wp-json/aicc-license/v1/connect/ack', array(
			'timeout' => 5,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'token' => (string) $token, 'activation_ref' => (string) $activation_ref ) ),
		) );
		$ok = ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response );
		if ( ! $ok && $attempt < 4 ) {
			wp_schedule_single_event( time() + ( 120 * $attempt ), self::ACK_RETRY_HOOK, array( (string) $token, (string) $activation_ref, $attempt + 1 ) );
		}
	}

	/** WP-Cron callback for a retried acknowledgement. */
	public static function run_ack_retry( $token, $activation_ref, $attempt = 2 ) {
		self::acknowledge_connect( $token, $activation_ref, (int) $attempt );
	}

	/**
	 * CP2A-19 (owner-observed defect): the server side of the Payment
	 * awaiting confirmation screen's "Start over" action. Calls the SAME
	 * Control Plane this plugin already talks to for poll_connect(), at
	 * its new /connect/abandon route -- that route owns the actual safety
	 * decision (refusing to abandon an order that already has a real,
	 * active entitlement bound to it; see its own docblock) and, on
	 * success, cancels the underlying WooCommerce order through its own
	 * normal status transition (never deleting it) and marks the token
	 * itself abandoned so a later webhook/operator action/payment
	 * confirmation for that SAME order can never bind an entitlement
	 * afterward.
	 *
	 * Clears both local markers immediately on success -- the identical
	 * cleanup poll_connect() already performs for a 'payment_failed'
	 * result, reused here rather than waiting for the next poll to
	 * naturally discover the same outcome.
	 */
	public static function abandon_connect( $token, $unpurchased_only = false ) {
		if ( ! AICC_Commercial_Gate::outbound_acknowledged() ) {
			return array( 'ok' => false, 'message' => AICC_Settings::data_ack_required_message() );
		}
		if ( ! is_string( $token ) || '' === $token ) {
			return array( 'ok' => false, 'message' => __( 'Missing connect token.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$base_url = self::get_base_url();
		if ( '' === $base_url ) {
			return array( 'ok' => false, 'message' => __( 'Copilt licensing service is not configured.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$response = wp_remote_post( untrailingslashit( $base_url ) . '/wp-json/aicc-license/v1/connect/abandon', array(
			'timeout' => 10,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $unpurchased_only ? array( 'token' => $token, 'only_if_no_order' => true ) : array( 'token' => $token ) ),
		) );
		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'message' => __( 'Could not reach Copilt. Please try again in a moment.', 'copilt-recommendations-for-woocommerce' ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();

		if ( $code < 200 || $code >= 300 ) {
			// CP2A-19: the one real failure mode this round's own safety
			// check produces -- a real entitlement already exists for this
			// attempt (see connect_abandon()'s own docblock). Surfaced
			// verbatim: it is already written as a plain, merchant-safe
			// sentence, never a raw code/internal id.
			return array(
				'ok'      => false,
				'code'    => isset( $data['error'] ) ? (string) $data['error'] : '',
				'message' => isset( $data['message'] ) ? (string) $data['message'] : __( 'Could not start over right now. Please try again.', 'copilt-recommendations-for-woocommerce' ),
			);
		}

		// Mirrors poll_connect()'s own 'payment_failed' cleanup -- but ONLY
		// for the attempt this site currently tracks. A stale tab abandoning
		// an OLD token (the merchant already started a newer attempt
		// elsewhere) has retired that old token server-side above, and must
		// leave the current attempt's markers untouched: wiping them would
		// orphan a live purchase the plugin would never poll again.
		$active_token  = (string) get_option( self::ACTIVE_PURCHASE_TOKEN_OPTION, '' );
		$pending_token = get_transient( self::CONNECT_TOKEN_OPTION );
		$known_token   = '' !== $active_token ? $active_token : ( $pending_token ? (string) $pending_token : '' );
		if ( '' === $known_token || hash_equals( $known_token, $token ) ) {
			delete_option( self::ACTIVE_PURCHASE_TOKEN_OPTION );
			delete_transient( self::CONNECT_TOKEN_OPTION );
		}

		return array( 'ok' => true );
	}

	/**
	 * Schedules the one-shot follow-up described above, only when there is
	 * actually something to gain from it (plan not yet known) and only
	 * once (never stacks duplicate pending events).
	 */
	private static function maybe_schedule_followup_sync() {
		if ( '' !== self::get_plan() ) {
			return;
		}
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_next_scheduled_action' ) ) {
			return;
		}
		if ( as_next_scheduled_action( self::FOLLOWUP_SYNC_HOOK, array(), 'ai-commerce-copilot' ) ) {
			return;
		}
		as_schedule_single_action( time() + self::FOLLOWUP_SYNC_DELAY, self::FOLLOWUP_SYNC_HOOK, array(), 'ai-commerce-copilot' );
	}

	/**
	 * The follow-up action's own callback -- exactly one forced resync,
	 * never reschedules itself regardless of outcome (if the plan is
	 * STILL unknown after this, the merchant sees it on the next real
	 * event that happens to trigger a sync -- e.g. suspend/reactivate/
	 * revoke/expiry/renewal all already flow through the same daily
	 * reconnect once it actually runs).
	 */
	public static function run_followup_sync() {
		if ( ! self::has_active_binding() ) {
			return;
		}
		$result = AICC_API_Client::ensure_store_registered( true );
		if ( ! empty( $result['ok'] ) ) {
			self::apply_entitlement( $result['entitlement'] ?? null );
		}
	}

	/**
	 * CP2A-5 §5/§10 recovery action: re-attempts Backend registration with
	 * NO proof (none is ever retained) -- safe and idempotent whether or
	 * not the original attempt actually landed server-side.
	 */
	public static function retry_backend_connection( $fresh = false ) {
		if ( '' === self::get_activation_ref() ) {
			return array( 'ok' => false, 'message' => __( 'There is no pending Copilt connection to retry.', 'copilt-recommendations-for-woocommerce' ) );
		}
		// P41 E2E F2 "Connect again": drop a stale pending attempt so a fresh approval (and proof) is started, unless a real purchase is awaiting payment.
		if ( $fresh && ! self::has_active_purchase() ) {
			delete_transient( self::CONNECT_TOKEN_OPTION );
			delete_option( self::CONNECT_STARTED_AT_OPTION );
		}

		$result = AICC_API_Client::ensure_store_registered( true );

		if ( empty( $result['ok'] ) ) {
			return array( 'ok' => false, 'message' => __( 'Still unable to reach Copilt. Please try again shortly.', 'copilt-recommendations-for-woocommerce' ) );
		}

		self::apply_entitlement( $result['entitlement'] ?? null );

		if ( self::STATE_BACKEND_PENDING === self::resolve_state() ) {
			// Launch fix (e2e WS8): registering with NO proof can never confirm a plan, so "Check again" used
			// to be a dead end after a Backend outage during the first connection. Recover the way the first
			// attempt would have: finish the pending connect attempt (the Control Plane still holds its
			// result until we acknowledge it), or, when no attempt is in flight any more, start a fresh one
			// (the Control Plane recognises this store/plan and issues a new proof; it does not use a slot).
			if ( self::resume_pending_completion( true ) ) {
				return array( 'ok' => true, 'message' => self::get_state_message() );
			}
			if ( '' === self::get_pending_connect_token() ) {
				$started = self::initiate_connect();
				if ( ! empty( $started['ok'] ) && ! empty( $started['connect_url'] ) ) {
					return array( 'ok' => true, 'message' => '', 'redirect' => (string) $started['connect_url'] );
				}
			}
			return array(
				'ok'      => true,
				'message' => __( 'Still connecting. If this persists, activate your license again to obtain a fresh connection.', 'copilt-recommendations-for-woocommerce' ),
			);
		}

		return array( 'ok' => true, 'message' => self::get_state_message() );
	}

	const RESUME_THROTTLE_TRANSIENT = 'aicc_resume_completion_throttle';

	/**
	 * Launch fix (e2e WS8): a connection that the Control Plane approved but whose completion failed (the
	 * Backend was unreachable, the tab that was polling was closed) leaves the store in backend_pending, and
	 * that lifecycle page runs no poll of its own. This finishes the attempt from the server side: while the
	 * store is backend_pending and an attempt's token is still held, poll once (poll_connect is idempotent
	 * and takes the result through the same completion lock/ack path as the browser poll).
	 * Throttled (one real attempt per 20 s) unless $force; never runs in any other state.
	 *
	 * @return bool True when the store is ACTIVE afterwards.
	 */
	public static function resume_pending_completion( $force = false ) {
		if ( ! AICC_Commercial_Gate::outbound_acknowledged() ) {
			return false;
		}
		if ( self::STATE_BACKEND_PENDING !== self::resolve_state() ) {
			return false;
		}
		$token = self::get_pending_connect_token();
		if ( '' === $token ) {
			return false;
		}
		if ( ! $force ) {
			if ( get_transient( self::RESUME_THROTTLE_TRANSIENT ) ) {
				return false;
			}
			set_transient( self::RESUME_THROTTLE_TRANSIENT, 1, 20 );
		}
		self::poll_connect( $token );
		return self::STATE_ACTIVE === self::resolve_state();
	}

	/**
	 * CP2A-5: called from AICC_API_Client's existing daily passive
	 * reconnect (maybe_register_on_admin_load()) so suspend/reactivate/
	 * revoke/expiry/renewal all surface automatically with zero new
	 * network calls of their own. Guarded on has_active_binding() --
	 * unlike activate()/retry_backend_connection(), this path runs for
	 * EVERY store on EVERY admin load, including ones that have never
	 * touched licensing at all, and a bare `entitlement: null` from the
	 * backend must stay STATE_LICENSE_REQUIRED for those, never get
	 * reinterpreted as STATE_BACKEND_PENDING.
	 */
	public static function maybe_sync_from_backend_result( $result ) {
		// A throttled cache-hit ('skipped') made no real network call this
		// time and carries no 'entitlement' key at all -- must be a no-op
		// here, not reinterpreted as "backend confirmed no entitlement,"
		// or an already-active license would flip to backend_pending on
		// every admin page load between real daily refreshes.
		if ( ! self::has_active_binding() || empty( $result['ok'] ) || ! empty( $result['skipped'] ) ) {
			return;
		}
		self::apply_entitlement( $result['entitlement'] ?? null );
	}

	/**
	 * Turns a Backend-reported entitlement block (or null) into this
	 * plugin's own merchant-facing state -- the ONLY place STATE_ACTIVE /
	 * STATE_EXPIRED / STATE_SUSPENDED / STATE_REVOKED / STATE_ACTIVATION_REMOVED
	 * are ever set, so suspend/reactivate/revoke/expiry/renewal all
	 * resolve correctly through whichever call site (activate(),
	 * retry_backend_connection(), or the plugin's own existing daily
	 * reconnect in AICC_API_Client) happened to trigger it.
	 */
	public static function apply_entitlement( $entitlement ) {
		self::$connected_before = self::STATE_ACTIVE === self::resolve_state(); // before this verdict overwrites expiry/state
		if ( class_exists( 'AICC_Returning_Merchant' ) ) {
			AICC_Returning_Merchant::capture_before();
		} // what the store looked like before this verdict (a return is detected against it)
		if ( empty( $entitlement ) || empty( $entitlement['status'] ) ) {
			self::set_state(
				self::STATE_BACKEND_PENDING,
				__( 'Connected to Copilt. Waiting for license confirmation.', 'copilt-recommendations-for-woocommerce' )
			);
			return;
		}

		// Text only: an array status reads as '' (no map entry, so UNKNOWN) and an array plan as '', instead of a cast warning.
		$status = is_scalar( $entitlement['status'] ) ? (string) $entitlement['status'] : '';
		update_option( self::PLAN_OPTION, isset( $entitlement['plan'] ) && is_scalar( $entitlement['plan'] ) ? (string) $entitlement['plan'] : '', false );
		// Stored as text exactly as reported. A value that is not text at all (an array, a number) is
		// stored as a marker that is itself malformed, so it can never read back as "absent".
		$reported_expiry = $entitlement['expires_at'] ?? null;
		$expires_at_raw  = is_string( $reported_expiry ) ? $reported_expiry : ( null === $reported_expiry ? '' : '(not a date)' );
		$expiry_kind     = self::expiry_kind( $expires_at_raw );
		update_option( self::EXPIRES_AT_OPTION, $expires_at_raw, false );

		// CP2A-5 cross-repo fix companion: 'removed' (a merchant's own
		// voluntary single-activation removal) is a DIFFERENT wire value
		// than 'revoked' (an operator revoke) -- see the Control Plane's
		// class-aicc-lm-activation.php and the Backend's
		// app/security/entitlement.py DENYING_STATUSES for the matching
		// fixes this mapping depends on.
		$map = array(
			'active'        => array( self::STATE_ACTIVE, __( 'Your Copilt license is active.', 'copilt-recommendations-for-woocommerce' ) ),
			'grandfathered' => array( self::STATE_ACTIVE, __( 'Your Copilt license is active.', 'copilt-recommendations-for-woocommerce' ) ),
			'expired'       => array( self::STATE_EXPIRED, __( 'Your Copilt license has expired. Renew it to restore access.', 'copilt-recommendations-for-woocommerce' ) ),
			// 'suspended' is the Backend's verdict for two causes (a suspended plan, or a plan with fewer stores than are connected), so the stored text claims neither.
			'suspended'     => array( self::STATE_SUSPENDED, __( 'Copilt is paused on this store: either your plan is suspended or your plan includes fewer stores than are connected. Nothing on this store is deleted. Open Plans & Stores to see which.', 'copilt-recommendations-for-woocommerce' ) ),
			'revoked'       => array( self::STATE_REVOKED, __( 'Your Copilt license has been revoked.', 'copilt-recommendations-for-woocommerce' ) ),
			'removed'       => array( self::STATE_ACTIVATION_REMOVED, __( 'This site\'s activation was removed from your Copilt account. Reactivate it from your account if you have an available activation.', 'copilt-recommendations-for-woocommerce' ) ),
		);

		if ( isset( $map[ $status ] ) ) {
			list( $state, $message ) = $map[ $status ];
		} else {
			// Independent-review finding: an entitlement status this
			// Plugin build doesn't recognize used to collapse into
			// STATE_INVALID_LICENSE, wrongly implying the merchant's OWN
			// key was the problem for what is actually a server-side
			// value this build has no mapping for yet (e.g. a future
			// Control-Plane status). Neutral, does not blame the key.
			$state   = self::STATE_UNKNOWN;
			$message = self::unknown_state_message();
		}

		// Independent-review finding ("local expiry always wins"): applied
		// client-side too, as defense in depth against a Control-Plane-side
		// bookkeeping gap that can leave the Backend's raw `status` column
		// reading "active" long after the real expiry has passed (no
		// entitlement webhook event ever fired to update it -- evaluate_entitlement()
		// on the Backend already denies correctly from expires_at alone
		// regardless, but this Plugin's OWN displayed state should not
		// keep claiming "active" once the expiry it already has in hand
		// has clearly passed). Only overrides an otherwise-ACTIVE-looking
		// state -- never overrides a status the Backend already reported
		// as revoked/suspended/removed/etc., which take precedence as-is.
		if ( self::STATE_ACTIVE === $state ) {
			if ( self::EXPIRY_MALFORMED === $expiry_kind ) {
				// The Backend said "active" but with a date nobody can read: the entitlement is
				// indeterminate, not granted. Closed until a refresh brings a usable date (the next
				// answer replaces this value; nothing else is needed to recover).
				$state   = self::STATE_UNKNOWN;
				$message = self::unknown_state_message();
			} elseif ( self::EXPIRY_VALID === $expiry_kind && self::expires_at_timestamp( $expires_at_raw ) <= time() ) {
				$state   = self::STATE_EXPIRED;
				$message = __( 'Your Copilt license has expired. Renew it to restore access.', 'copilt-recommendations-for-woocommerce' );
			}
		}

		self::set_state( $state, $message );
		if ( self::STATE_ACTIVE === $state ) {
			AICC_API_Client::clear_store_refusal(); // P37: an active plan on this store settles any earlier store-limit refusal
		}
		if ( class_exists( 'AICC_Returning_Merchant' ) ) {
			AICC_Returning_Merchant::after_entitlement_applied( $state );
		} // schedules (never runs) a catch-up when this is a RETURN
	}

	/**
	 * Maps the Control Plane's machine-readable /activate error codes to
	 * a stable merchant-facing state -- CP2A-5 §18: the raw backend error
	 * payload is never shown to the merchant.
	 */
	private static function handle_activation_error( $data ) {
		$error = isset( $data['error'] ) ? (string) $data['error'] : '';

		if ( 'invalid_license' === $error ) {
			self::set_state( self::STATE_INVALID_LICENSE, __( 'This license key was not recognized. Please check it and try again.', 'copilt-recommendations-for-woocommerce' ) );
			return array( 'ok' => false, 'message' => self::get_state_message() );
		}

		if ( 'license_not_active' === $error ) {
			$license_status = isset( $data['status'] ) ? (string) $data['status'] : '';
			$map = array(
				'expired'   => array( self::STATE_EXPIRED, __( 'This license has expired. Renew it, then try again.', 'copilt-recommendations-for-woocommerce' ) ),
				'suspended' => array( self::STATE_SUSPENDED, __( 'This license is currently suspended. Please contact support.', 'copilt-recommendations-for-woocommerce' ) ),
				'revoked'   => array( self::STATE_REVOKED, __( 'This license has been revoked.', 'copilt-recommendations-for-woocommerce' ) ),
			);
			list( $state, $message ) = isset( $map[ $license_status ] )
				? $map[ $license_status ]
				: array( self::STATE_INVALID_LICENSE, __( 'This license is not currently active.', 'copilt-recommendations-for-woocommerce' ) );
			self::set_state( $state, $message );
			return array( 'ok' => false, 'message' => $message );
		}

		if ( 'aicc_lm_activation_limit_reached' === $error ) {
			$plan  = isset( $data['plan'] ) ? (string) $data['plan'] : '';
			$limit = isset( $data['activation_limit'] ) ? (int) $data['activation_limit'] : 0;

			if ( '' !== $plan && $limit > 0 ) {
				$message = sprintf(
					/* translators: 1: plan name, 2: number of active sites the plan allows */
					_n(
						'Your %1$s plan allows %2$d active site. You\'re already using it. Remove another site\'s activation first, then try again.',
						'Your %1$s plan allows %2$d active sites. You\'re already using all of them. Remove another site\'s activation first, then try again.',
						$limit,
						'copilt-recommendations-for-woocommerce'
					),
					$plan,
					$limit
				);
			} else {
				$message = __( 'This license has reached its activation limit. Remove another site\'s activation first, then try again.', 'copilt-recommendations-for-woocommerce' );
			}

			self::set_state( self::STATE_ACTIVATION_LIMIT_REACHED, $message );
			return array( 'ok' => false, 'message' => $message );
		}

		if ( 'rate_limited' === $error ) {
			return array( 'ok' => false, 'message' => __( 'Too many attempts. Please wait a moment and try again.', 'copilt-recommendations-for-woocommerce' ) );
		}

		// Anything else (missing_site_origin, aicc_lm_invalid_origin,
		// aicc_lm_not_activatable, a malformed response, a 5xx) -- a
		// generic, safe, retryable message; the raw error/message string
		// is never surfaced to the merchant.
		return array( 'ok' => false, 'message' => __( 'Could not activate this license right now. Please try again in a moment.', 'copilt-recommendations-for-woocommerce' ) );
	}
}
