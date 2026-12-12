<?php
defined( 'ABSPATH' ) || exit;

/**
 * Backend connectivity: production endpoint resolution, per-store Bearer
 * credential, strict site-origin binding, and idempotent registration.
 *
 * Merchants never see or edit the backend API endpoint directly — it is an
 * operator/deployment concern, set via the AICC_API_ENDPOINT wp-config.php
 * constant or the aicc_api_endpoint filter. There is no dashboard input for
 * either.
 *
 * Pre-cutover provider-neutral rewrite: this plugin USED TO fall back to a
 * single hard-coded Render production URL (PRODUCTION_API_URL) whenever
 * neither override was set. That made sense while Render was the only
 * backend this plugin ever talked to, but it becomes actively dangerous the
 * moment Render is retired: any install that never explicitly configured an
 * endpoint (including every pre-existing deployed install upgrading in
 * place) would keep silently sending its real credential to a retired,
 * possibly-repurposed URL, with no error and no visibility. get_base_url()
 * now has NO default at all -- an explicit endpoint (constant or filter) is
 * required, or it returns '' and every caller already treats an empty base
 * URL as "not configured" (confirmed at every call site: an empty-prefixed
 * relative path fails wp_remote_*()'s own URL validation, so nothing is
 * silently sent anywhere). (The historical PRODUCTION_API_URL constant has
 * since been removed altogether so the retired URL does not ship.)
 *
 * Distribution builds: the release build adds includes/aicc-release-defaults.php
 * to the ZIP, which registers the production addresses as LOW-PRIORITY defaults
 * on the same aicc_api_endpoint / aicc_license_api_endpoint filters read below.
 * The constant and any other filter still win, and a development checkout has no
 * such file, so this class itself still has no compiled-in default.
 *
 * Phase B5.5 (RFC §14.1): identity is a 32-byte credential this plugin
 * generates and stores locally — never a merchant-entered API key, and
 * never a client-chosen store_id. The backend generates store_id and
 * returns it only on successful registration.
 */
class AICC_API_Client {

	// (Release hardening: the retired Render URL that used to be kept here as a
	// "historical reference" no longer ships. Production addresses reach a
	// distribution build through includes/aicc-release-defaults.php, which
	// the release build generates; nothing here is read as a default.)

	// Protocol version this plugin build speaks (RFC §14.1). Bumped only
	// when this plugin starts depending on a backend contract change that
	// an older backend deployment could not safely honour.
	const PROTOCOL_VERSION = '1';

	// Dedicated options (not part of the aicc_options settings array) so
	// registration bookkeeping never collides with a settings-form save.
	const STORE_ID_OPTION        = 'aicc_store_id';
	const CREDENTIAL_OPTION      = 'aicc_credential';
	// 'registered' | 'failed' | 'site_mismatch' | 'protocol_incompatible' | ''
	const REG_STATUS_OPTION      = 'aicc_registration_status';
	const REG_MESSAGE_OPTION     = 'aicc_registration_message';
	const REG_AT_OPTION          = 'aicc_registered_at';
	const REG_LAST_CHECK_OPTION  = 'aicc_last_registration_check';

	// P37 (e2e finding D1): the Backend's two definitive 409 refusals of a NEW store binding. Neither creates a
	// store row or a seat (raised before the transaction commits), and neither says anything about THIS store's
	// own credential. Recorded in their own small non-autoloaded option (code, short message, UTC time) so the
	// setup guide can say the truth on later page loads; never in REG_STATUS/REG_MESSAGE (those describe the
	// credential's registration, which a refusal does not change).
	const STORE_REFUSAL_OPTION = 'aicc_store_refusal';
	const STORE_REFUSAL_CODES  = array( 'store_allowance_exceeded', 'origin_in_use' );

	// CP2A-5: the backend's own last-reported commercial entitlement
	// projection, mirrored locally purely for merchant-facing display
	// (AICC_License_Client owns turning this into a merchant-facing
	// state) -- never consulted by this class itself to decide whether to
	// make a request; entitlement enforcement is entirely a backend-side
	// concern (shadow/enforced), not something this plugin evaluates.
	// '' means "no entitlement ever reported" (pre-licensing or never
	// registered), distinct from any real status value.
	const ENTITLEMENT_STATUS_OPTION      = 'aicc_entitlement_status';
	const ENTITLEMENT_PLAN_OPTION        = 'aicc_entitlement_plan';
	const ENTITLEMENT_EXPIRES_AT_OPTION  = 'aicc_entitlement_expires_at';

	// Passive re-registration (admin page load) is throttled to at most once
	// per day; explicit triggers (Sync Products preflight, 401 recovery,
	// manual retry) always pass force=true and bypass this.
	// (A store that holds an activation binding uses the much shorter
	// AICC_Entitlement_Refresh::interval() -- see that class.)
	const REFRESH_INTERVAL = DAY_IN_SECONDS;

	public function __construct() {
		// "First admin load": only on the plugin's own settings page, so this
		// never adds a backend request to unrelated wp-admin page loads.
		add_action( 'admin_init', array( $this, 'maybe_register_on_admin_load' ) );
	}

	public function maybe_register_on_admin_load() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads which admin screen is open (no state change); the throttled registration below requires the manage_options capability.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( AICC_Settings::MENU_SLUG !== $page ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// WordPress.org guideline 7: nothing is sent to the AICC servers until the merchant has started a connection. Opening this
		// page on a store that has never been connected, or never started to connect, therefore sends nothing. Once a connection was
		// started (Connect, a recovery key) or the store is registered, the throttled daily re-check below continues as before.
		if ( ! self::merchant_started_connection() ) {
			return;
		}
		// WordPress.org profile (guidelines 7 and 9): the passive re-check also needs the merchant's acknowledgement AND a real connection. A store a private build had registered
		// (status 'registered' without ever connecting) therefore does not re-register when this screen is opened.
		if ( AICC_Settings::connect_acknowledgement_required() && ( ! AICC_Settings::data_acknowledged() || ! AICC_License_Client::has_active_binding() ) ) {
			return;
		}

		// CP2A-5: entitlement sync now happens centrally inside
		// ensure_store_registered() itself (see its own end-of-function
		// comment) -- no separate licensing-status polling is added here,
		// this call rides the SAME existing throttled daily reconnect it
		// always has.
		self::ensure_store_registered();
	}

	/**
	 * True once the merchant has started a connection to AICC: a registration attempt exists (status or time), a Connect
	 * attempt is pending, or an activation is bound. The passive admin-load check never contacts the servers before that.
	 */
	public static function merchant_started_connection() {
		if ( '' !== (string) get_option( self::REG_STATUS_OPTION, '' ) || (int) get_option( self::REG_LAST_CHECK_OPTION, 0 ) > 0 ) {
			return true;
		}
		if ( class_exists( 'AICC_License_Client', false ) ) {
			if ( get_transient( AICC_License_Client::CONNECT_TOKEN_OPTION ) || AICC_License_Client::has_active_binding() ) {
				return true;
			}
		}
		return false;
	}

	// -------------------------------------------------------------------------
	// Endpoint resolution
	// -------------------------------------------------------------------------

	/**
	 * Resolution order — no default, provider-neutral:
	 *   1. AICC_API_ENDPOINT constant (wp-config.php) — operator override.
	 *   2. aicc_api_endpoint filter — programmatic override (e.g. a QA
	 *      mu-plugin, a hosting-provider config layer).
	 *   3. Not configured -> '' (empty string). Every call site already
	 *      treats an empty base URL as "not configured" (either an explicit
	 *      check, e.g. AICC_Compatibility_Diagnostics::backend_build_info(),
	 *      or implicitly: `'' . '/v1/foo'` is a bare relative path with no
	 *      scheme/host, which wp_remote_*() itself rejects as an invalid
	 *      URL -- so an unconfigured endpoint fails the request cleanly,
	 *      never silently resolves to an unintended host).
	 * Never reads the old (now removed) aicc_options['api_endpoint'] value —
	 * that is exactly how a stale saved local-development URL is ignored.
	 *
	 * HTTPS is mandatory for any resolved endpoint UNLESS the operator also
	 * explicitly opts in to plain HTTP via the AICC_API_ENDPOINT_ALLOW_INSECURE
	 * constant (or the aicc_api_endpoint_allow_insecure filter) -- the exact
	 * mechanism a QA/local deployment (e.g. a DigitalOcean droplet with no
	 * HTTPS hostname yet) uses to stay supported without weakening the
	 * default production contract. A malformed value (no parseable host) or
	 * a plain-HTTP value with insecure access NOT explicitly allowed is
	 * treated the same as "not configured" -- fails safe, never used as-is.
	 */
	public static function get_base_url() {
		$url = self::resolve_configured_endpoint();
		if ( '' === $url ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			// Malformed: no scheme or no host to connect to at all.
			return '';
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( 'https' !== $scheme ) {
			$insecure_allowed = defined( 'AICC_API_ENDPOINT_ALLOW_INSECURE' ) && AICC_API_ENDPOINT_ALLOW_INSECURE;
			$insecure_allowed = apply_filters( 'aicc_api_endpoint_allow_insecure', $insecure_allowed );
			if ( ! $insecure_allowed ) {
				return '';
			}
		}

		$pos = strpos( $url, '/v1/' );
		if ( false !== $pos ) {
			$url = substr( $url, 0, $pos );
		}

		return untrailingslashit( $url );
	}

	/**
	 * The raw, pre-validation configured value -- constant first, then the
	 * filter, no fallback. Split out from get_base_url() so
	 * get_endpoint_diagnostics() can report exactly what was configured and
	 * where it came from, even when validation below would reject it.
	 */
	private static function resolve_configured_endpoint() {
		if ( defined( 'AICC_API_ENDPOINT' ) && AICC_API_ENDPOINT ) {
			return trim( (string) AICC_API_ENDPOINT );
		}
		$filtered = apply_filters( 'aicc_api_endpoint', '' );
		return trim( (string) $filtered );
	}

	/**
	 * Bounded, non-PII endpoint status for support/diagnostics
	 * (AICC_Compatibility_Diagnostics) -- reveals the safe HOST and
	 * CATEGORY of the configured endpoint (or why none is in effect),
	 * never the credential (AICC_API_Client::get_credential() is a
	 * completely separate call site this method never touches).
	 */
	/**
	 * Whether the QA/local plain-HTTP opt-in is active, independent of
	 * whether an endpoint is even configured right now -- a stray opt-in
	 * left enabled is itself worth surfacing on its own (pre-cutover
	 * release-integrity fix: this used to only appear inside
	 * get_endpoint_diagnostics()'s one "valid HTTP endpoint" branch, so an
	 * operator checking diagnostics for any OTHER reason had no way to see
	 * this flag was on at all).
	 */
	public static function is_insecure_endpoint_opt_in_enabled() {
		$insecure_allowed = defined( 'AICC_API_ENDPOINT_ALLOW_INSECURE' ) && AICC_API_ENDPOINT_ALLOW_INSECURE;
		return (bool) apply_filters( 'aicc_api_endpoint_allow_insecure', $insecure_allowed );
	}

	public static function get_endpoint_diagnostics() {
		$insecure_allowed = self::is_insecure_endpoint_opt_in_enabled();
		$raw              = self::resolve_configured_endpoint();
		if ( '' === $raw ) {
			return array(
				'configured'       => false,
				'source'           => 'none',
				'host'             => null,
				'scheme'           => null,
				'insecure_allowed' => $insecure_allowed,
				'reason'           => 'no AICC_API_ENDPOINT constant or aicc_api_endpoint filter is set',
			);
		}

		$source = ( defined( 'AICC_API_ENDPOINT' ) && AICC_API_ENDPOINT ) ? 'constant' : 'filter';
		$parts  = wp_parse_url( $raw );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return array(
				'configured'       => false,
				'source'           => $source,
				'host'             => null,
				'scheme'           => null,
				'insecure_allowed' => $insecure_allowed,
				'reason'           => 'configured value is not a valid absolute URL (missing scheme or host)',
			);
		}

		$scheme    = strtolower( $parts['scheme'] );
		$in_effect = ( 'https' === $scheme ) || $insecure_allowed;

		return array(
			'configured'       => $in_effect,
			'source'           => $source,
			'host'             => $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ),
			'scheme'           => $scheme,
			'insecure_allowed' => $insecure_allowed,
			'reason'           => $in_effect ? '' : 'plain-HTTP endpoint configured without AICC_API_ENDPOINT_ALLOW_INSECURE',
		);
	}

	// -------------------------------------------------------------------------
	// Store identity (backend-assigned) and credential (plugin-generated)
	// -------------------------------------------------------------------------

	/**
	 * Returns the backend-assigned store_id, or '' if this installation has
	 * never completed a successful registration. Unlike the pre-B5.5
	 * version, this never generates a value locally — store_id is the
	 * backend's identity, not the plugin's, and only exists once the
	 * backend has actually issued one. Every call site that sends this to
	 * the backend already gates on is_registered() first, so an empty
	 * string here is never mistaken for a real, backend-known identity.
	 */
	public static function get_store_id() {
		return (string) get_option( self::STORE_ID_OPTION, '' );
	}

	/**
	 * Returns this installation's persistent credential, generating one
	 * only if none exists yet. Generated from a cryptographically secure
	 * source (random_bytes) and persisted via add_option() — which is a
	 * no-op if the option already exists — BEFORE any network call, so the
	 * credential exists locally even if the very first registration
	 * attempt never reaches the backend. Two near-simultaneous callers can
	 * never overwrite each other's value: whichever add_option() call wins,
	 * both callers re-read and return the same persisted credential.
	 */
	public static function get_credential() {
		$credential = get_option( self::CREDENTIAL_OPTION, '' );
		if ( self::is_valid_credential( $credential ) ) {
			return $credential;
		}

		// Autoload is deliberately 'no' -- unlike store_id (read on almost
		// every request via is_registered()), this is a secret. Autoloaded
		// options are loaded into memory unconditionally on every WP
		// request and are the first thing dumped by generic
		// options-inspection/caching/debug tooling; a credential has no
		// business being in that set.
		add_option( self::CREDENTIAL_OPTION, bin2hex( random_bytes( 32 ) ), '', 'no' );

		return (string) get_option( self::CREDENTIAL_OPTION, '' );
	}

	public static function is_valid_credential( $value ) {
		return is_string( $value ) && (bool) preg_match( '/^[0-9a-f]{64}$/', $value );
	}

	/**
	 * Discards the current credential and store_id and generates a brand
	 * new credential — the only way this plugin ever "forgets" an existing
	 * identity. Used exclusively by the explicit, merchant-initiated
	 * "Register as a separate store" action (see
	 * AICC_Settings::run_register_as_separate_store()); never called
	 * automatically, since silently replacing a bound credential is exactly
	 * what strict site binding exists to prevent.
	 */
	public static function reset_identity() {
		delete_option( self::CREDENTIAL_OPTION );
		delete_option( self::STORE_ID_OPTION );
		delete_option( self::REG_STATUS_OPTION );
		delete_option( self::REG_MESSAGE_OPTION );
		delete_option( self::REG_AT_OPTION );
		delete_option( self::REG_LAST_CHECK_OPTION );
		// The entitlement mirror describes the OLD store_id's binding --
		// meaningless (and potentially misleading) once a brand new
		// credential/store_id is about to be generated for this
		// installation. Licensing itself (AICC_License_Client's own
		// activation_ref etc.) is a deliberately separate, untouched
		// concern here -- this only clears the Backend-reported mirror.
		delete_option( self::ENTITLEMENT_STATUS_OPTION );
		delete_option( self::ENTITLEMENT_PLAN_OPTION );
		delete_option( self::ENTITLEMENT_EXPIRES_AT_OPTION );
	}

	public static function is_valid_uuid( $value ) {
		if ( function_exists( 'wp_is_uuid' ) ) {
			return wp_is_uuid( $value );
		}

		return is_string( $value ) && (bool) preg_match(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
			$value
		);
	}

	/**
	 * Whether the CURRENT credential has a confirmed-successful backend
	 * registration. A local credential now always exists (get_credential()
	 * generates one eagerly), so its mere presence no longer means
	 * "connected"; every call site that used to check `empty( store_id )`
	 * to decide whether to attempt a backend call must check this instead.
	 * Deliberately false for 'site_mismatch' (sync must stay stopped) and
	 * 'failed', not just for the empty/never-attempted state.
	 */
	public static function is_registered() {
		return 'registered' === get_option( self::REG_STATUS_OPTION, '' );
	}

	// Lowercase host, no trailing slash, no query/fragment — the
	// INFORMATIONAL site_url metadata sent in the registration body.
	// Deliberately looser than get_site_origin() below (which keeps no
	// path at all): this mirrors the backend's own `url` column, a
	// distinct, non-security-critical field.
	public static function normalize_site_url( $url ) {
		$url   = untrailingslashit( trim( (string) $url ) );
		$parts = wp_parse_url( $url );
		if ( ! $parts || empty( $parts['host'] ) ) {
			return $url;
		}

		$scheme = ! empty( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'https';
		$host   = strtolower( $parts['host'] );
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path   = isset( $parts['path'] ) ? untrailingslashit( $parts['path'] ) : '';

		return $scheme . '://' . $host . $port . $path;
	}

	/**
	 * Pure normalization function — scheme://host[:port], no userinfo, path,
	 * query, or fragment, host lowercased, default port omitted. Mirrors
	 * the backend's own app.security.origin.normalize_origin exactly (same
	 * scheme/host lowercasing, same default-port omission, same rejection
	 * of anything without an explicit http/https scheme and a host) so
	 * both sides agree byte-for-byte on what "the same site" means. Kept
	 * as a standalone, parameterized function (RFC §14.1 Phase B5.5 Part C
	 * parity check) rather than folded directly into get_site_origin() so
	 * a shared fixture of URL -> expected-origin test vectors can exercise
	 * this exact logic from both this repo and the Python backend repo.
	 *
	 * Returns null for anything that cannot be parsed into a definite
	 * http(s) scheme + host — callers must treat that as a hard rejection
	 * (fail closed), never as "no opinion"/pass-through.
	 */
	public static function normalize_origin_url( $url ) {
		if ( ! is_string( $url ) || '' === trim( $url ) ) {
			return null;
		}

		$parts = wp_parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return null;
		}

		$host = strtolower( $parts['host'] );

		$default_ports = array( 'http' => 80, 'https' => 443 );
		$port          = isset( $parts['port'] ) ? (int) $parts['port'] : null;
		$omit_port     = null === $port || $port === $default_ports[ $scheme ];

		return $scheme . '://' . $host . ( $omit_port ? '' : ':' . $port );
	}

	/**
	 * The strict site-origin binding value (RFC §14.1) actually sent on
	 * every authenticated request — always derived from this installation's
	 * own home_url(), normalized via normalize_origin_url() above.
	 */
	public static function get_site_origin() {
		return (string) self::normalize_origin_url( home_url( '/' ) );
	}

	/**
	 * The complete header set every store-authenticated backend request
	 * must send (RFC §14.1): Bearer credential, protocol version, and the
	 * strict site-origin binding. Centralized here so every call site in
	 * the plugin builds this identically — no call site should ever
	 * construct these three headers by hand.
	 */
	public static function get_auth_headers( $extra = array() ) {
		$headers = array(
			'Authorization'          => 'Bearer ' . self::get_credential(),
			'X-AICC-Protocol-Version' => self::PROTOCOL_VERSION,
			'X-AICC-Site-Origin'     => self::get_site_origin(),
			'X-Source'               => 'ai-commerce-copilot/' . AICC_VERSION,
		);

		return array_merge( $headers, $extra );
	}

	// -------------------------------------------------------------------------
	// Idempotent registration
	// -------------------------------------------------------------------------

	/**
	 * Safe to call on every admin load, before every product sync, and as a
	 * 401 recovery step. Only hits the network when $force is true or the
	 * last successful check is stale — never on every page load.
	 *
	 * $activation_proof (CP2A-5, optional): a freshly-issued Control Plane
	 * activation proof to bind on THIS call. Passing one always forces the
	 * network call regardless of $force/throttling — a proof is single-use
	 * and short-lived, so it would be pointless to let a cached "already
	 * registered today" skip silently discard it. Every call, proof or
	 * not, returns whatever entitlement the backend currently reports (see
	 * `entitlement` in the return array) and mirrors it locally via the
	 * ENTITLEMENT_*_OPTION constants -- this is the ONLY place those are
	 * ever written, so suspend/reactivate/revoke/expiry/renewal all
	 * surface automatically through this method's existing daily-reconnect
	 * cadence, with no separate licensing-service polling ever added.
	 *
	 * @return array{ ok: bool, store_id: string, created?: bool, skipped?: bool, message?: string, code?: int, site_mismatch?: bool, protocol_incompatible?: bool, entitlement?: array{status:string,plan:?string,expires_at:?string}|null }
	 */
	public static function ensure_store_registered( $force = false, $activation_proof = '' ) {
		$activation_proof = is_string( $activation_proof ) ? trim( $activation_proof ) : '';
		if ( '' !== $activation_proof ) {
			$force = true;
		}

		// WordPress.org profile: nothing is sent to the service before the merchant acknowledged what it receives. Local state is left exactly as it was.
		if ( ! AICC_Commercial_Gate::outbound_acknowledged() ) {
			return array( 'ok' => false, 'store_id' => self::get_store_id(), 'skipped' => true, 'message' => AICC_Settings::data_ack_required_message() );
		}

		if ( ! $force ) {
			$status     = get_option( self::REG_STATUS_OPTION, '' );
			$last_check = (int) get_option( self::REG_LAST_CHECK_OPTION, 0 );
			if ( 'registered' === $status && ( time() - $last_check ) < AICC_Entitlement_Refresh::interval() ) {
				return array( 'ok' => true, 'store_id' => self::get_store_id(), 'skipped' => true );
			}
		}

		// Generated/persisted BEFORE the network call — an interrupted first
		// attempt still leaves a stable credential in place for the retry.
		$credential = self::get_credential();

		$base_url  = self::get_base_url();
		$site_url  = self::normalize_site_url( home_url( '/' ) );
		$site_name = trim( (string) get_bloginfo( 'name' ) );
		if ( '' === $site_name ) {
			$site_name = (string) wp_parse_url( $site_url, PHP_URL_HOST );
		}

		$body = array(
			'site_url'            => $site_url,
			'store_name'          => $site_name,
			'platform'            => 'woocommerce',
			'plugin_version'      => AICC_VERSION,
			'wordpress_version'   => get_bloginfo( 'version' ),
			'woocommerce_version' => defined( 'WC_VERSION' ) ? WC_VERSION : '',
		);
		if ( '' !== $activation_proof ) {
			$body['activation_proof'] = $activation_proof;
		}

		$response = wp_remote_post( $base_url . '/v1/stores/register', array(
			'timeout' => 15,
			'headers' => self::get_auth_headers( array( 'Content-Type' => 'application/json' ) ),
			'body'    => wp_json_encode( $body ),
		) );

		update_option( self::REG_LAST_CHECK_OPTION, time(), false );

		if ( is_wp_error( $response ) ) {
			update_option( self::REG_STATUS_OPTION, 'failed', false );
			self::log_debug( sprintf( 'ensure_store_registered: network error: %s', $response->get_error_message() ) );
			return array( 'ok' => false, 'store_id' => self::get_store_id(), 'message' => $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		// Strict site binding (RFC §14.1 binding correction #2): a 409
		// WITH error code site_identity_mismatch means this credential is
		// already bound to a DIFFERENT site origin -- e.g. a staging
		// clone that copied production's stored credential. Sync must
		// stop, the existing credential/store_id must never be silently
		// overwritten, and the merchant must see a clear notice rather
		// than a generic failure. Recovery is manual (see
		// AICC_Settings::run_register_as_separate_store()), never automatic.
		//
		// CP2A-5 fix (independent-review finding): CP2A-4 added THREE
		// other 409 codes to this same endpoint for activation-proof
		// problems (activation_proof_origin_mismatch,
		// activation_proof_already_consumed, activation_ref_bound_to_another_store)
		// -- none of those mean this credential is bound to a different
		// site. Treating every 409 as site_identity_mismatch routed a
		// proof-specific failure into the destructive "register as a
		// separate store" recovery flow, which discards the existing
		// credential/store_id for no reason and does not even fix the
		// actual problem (a fresh registration attempt still carries the
		// same now-invalid proof). Only the actual site_identity_mismatch
		// code takes this branch now; any other 409 falls through to the
		// generic failure branch below, which leaves REG_STATUS/store_id/
		// credential completely untouched.
		if ( 409 === $code && 'site_identity_mismatch' === self::extract_error_code( $body ) ) {
			$message = self::extract_error_message( $body, $code );
			update_option( self::REG_STATUS_OPTION, 'site_mismatch', false );
			update_option( self::REG_MESSAGE_OPTION, $message, false );
			self::log_debug( sprintf( 'ensure_store_registered: site_identity_mismatch: %s', $message ) );
			return array(
				'ok'             => false,
				'store_id'       => self::get_store_id(),
				'code'           => $code,
				'message'        => $message,
				'site_mismatch'  => true,
			);
		}

		// CP2A-5 fix (independent-review finding): the three activation-
		// proof-specific 409s are always raised BEFORE the transaction
		// commits (see Backend's consume_activation_proof()), so the
		// Store-field updates earlier in this same request already rolled
		// back too -- nothing about this credential's Store registration
		// actually changed. Reported as its own failure, distinct from
		// 'failed', so it never touches REG_STATUS_OPTION/REG_MESSAGE_OPTION
		// at all: an already-working Store connection must not start
		// showing "Registration Failed" just because a licensing
		// activation attempt hit a proof problem.
		$proof_error_codes = array(
			'activation_proof_origin_mismatch',
			'activation_proof_already_consumed',
			'activation_ref_bound_to_another_store',
		);
		if ( 409 === $code && in_array( self::extract_error_code( $body ), $proof_error_codes, true ) ) {
			$message = self::extract_error_message( $body, $code );
			self::log_debug( sprintf( 'ensure_store_registered: activation proof rejected: %s', $message ) );
			return array(
				'ok'      => false,
				'store_id' => self::get_store_id(),
				'code'    => $code,
				'message' => $message,
			);
		}

		// P37 (e2e finding D1): store_allowance_exceeded (the licence's store allowance is used up) and
		// origin_in_use (this site origin is bound to another licence's store) are definitive refusals, raised
		// before the Backend transaction commits: no store row and no seat exist because of them. Like the
		// proof-specific 409s they say nothing about this credential, so REG_STATUS/REG_MESSAGE/store_id/the
		// credential stay untouched and the destructive "register as a separate store" recovery is never
		// offered. The refusal is recorded for the setup guide, and cleared by the next registration that
		// returns an entitlement (or by an active licence state).
		$refusal_code = 409 === $code ? self::extract_error_code( $body ) : '';
		if ( '' !== $refusal_code && in_array( $refusal_code, self::STORE_REFUSAL_CODES, true ) ) {
			$message = self::extract_error_message( $body, $code );
			self::record_store_refusal( $refusal_code, $message );
			self::log_debug( sprintf( 'ensure_store_registered: store refused (%s): %s', $refusal_code, $message ) );
			return array(
				'ok'            => false,
				'store_id'      => self::get_store_id(),
				'code'          => $code,
				'message'       => $message,
				'store_refusal' => $refusal_code,
			);
		}

		// Protocol version incompatibility (RFC §14.1 binding correction #6):
		// a 426 means THIS plugin build is too old for what the backend now
		// requires. Distinct from both 'failed' (a transient/unknown error)
		// and 'site_mismatch' (a valid-but-differently-bound credential) --
		// the fix here is "update the plugin," never "retry" or "re-pair."
		// The existing credential/store_id are never touched: once the
		// plugin is updated, the very next registration attempt (automatic,
		// on the next admin page load, exactly like the 'failed'/
		// 'site_mismatch' states already behave) will succeed with the SAME
		// credential -- there is nothing to replace.
		if ( 426 === $code ) {
			$message = self::extract_error_message( $body, $code );
			update_option( self::REG_STATUS_OPTION, 'protocol_incompatible', false );
			update_option( self::REG_MESSAGE_OPTION, $message, false );
			self::log_debug( sprintf( 'ensure_store_registered: protocol_version_unsupported: %s', $message ) );
			return array(
				'ok'                    => false,
				'store_id'              => self::get_store_id(),
				'code'                  => $code,
				'message'               => $message,
				'protocol_incompatible' => true,
			);
		}

		if ( $code < 200 || $code >= 300 ) {
			$message = self::extract_error_message( $body, $code );
			update_option( self::REG_STATUS_OPTION, 'failed', false );
			update_option( self::REG_MESSAGE_OPTION, $message, false );
			self::log_debug( sprintf( 'ensure_store_registered: HTTP %d: %s', $code, $body ) );
			return array(
				'ok'      => false,
				'store_id' => self::get_store_id(),
				'code'    => $code,
				'message' => $message,
			);
		}

		$data           = json_decode( $body, true );
		$new_store_id   = is_array( $data ) ? (string) ( $data['store']['store_id'] ?? '' ) : '';

		if ( '' === $new_store_id || ! self::is_valid_uuid( $new_store_id ) ) {
			// Defensive: a 2xx response without a usable store_id is treated
			// as a failure rather than silently proceeding with no identity.
			update_option( self::REG_STATUS_OPTION, 'failed', false );
			update_option( self::REG_MESSAGE_OPTION, 'Backend response did not include a valid store_id.', false );
			return array( 'ok' => false, 'store_id' => '', 'code' => $code, 'message' => 'Invalid registration response.' );
		}

		update_option( self::STORE_ID_OPTION, $new_store_id, false );
		update_option( self::REG_STATUS_OPTION, 'registered', false );
		update_option( self::REG_MESSAGE_OPTION, '', false );
		update_option( self::REG_AT_OPTION, time(), false );

		// CP2A-5: whatever entitlement the backend reports on THIS call
		// (bound just now via $activation_proof, already-bound from a
		// prior call, or none at all) is mirrored locally verbatim. Not
		// cleared on any failure branch above -- an unreachable backend
		// must never wipe out the last-known entitlement a merchant is
		// currently relying on (see AICC_License_Client, which is the
		// only consumer of these three options).
		$entitlement_raw = is_array( $data ) && isset( $data['entitlement'] ) && is_array( $data['entitlement'] )
			? $data['entitlement']
			: null;
		if ( null !== $entitlement_raw && ! empty( $entitlement_raw['status'] ) ) {
			// The Backend now holds an entitlement for this store: an earlier refusal is no longer true. (A 2xx
			// WITHOUT an entitlement, which a proof-less registration returns even after a refusal, does not clear it.)
			self::clear_store_refusal();
			// A value that is not text (an array from a malformed answer) is stored as '' rather than cast, which would raise a warning.
			update_option( self::ENTITLEMENT_STATUS_OPTION, is_scalar( $entitlement_raw['status'] ) ? (string) $entitlement_raw['status'] : '', false );
			update_option( self::ENTITLEMENT_PLAN_OPTION, isset( $entitlement_raw['plan'] ) && is_scalar( $entitlement_raw['plan'] ) ? (string) $entitlement_raw['plan'] : '', false );
			update_option( self::ENTITLEMENT_EXPIRES_AT_OPTION, isset( $entitlement_raw['expires_at'] ) && is_scalar( $entitlement_raw['expires_at'] ) ? (string) $entitlement_raw['expires_at'] : '', false );
		}

		self::log_debug( sprintf( 'ensure_store_registered: HTTP %d, created=%s', $code, ! empty( $data['created'] ) ? 'yes' : 'no' ) );

		$result = array(
			'ok'          => true,
			'store_id'    => $new_store_id,
			'created'     => ! empty( $data['created'] ),
			'entitlement' => $entitlement_raw,
		);
		// Independent-review finding: this used to be synced ONLY from
		// maybe_register_on_admin_load()'s own passive daily reconnect --
		// every OTHER caller (Sync Products preflight, the Connect Store
		// button, 401 recovery) also makes a real network call and gets
		// real entitlement data back here, but was silently discarding
		// it, which could extend the effective staleness window well
		// beyond the documented 24h for a merchant who keeps this fresh
		// via unrelated actions without ever hitting the daily reconnect
		// path. Centralized here so EVERY caller benefits automatically;
		// still a safe no-op for a Store that has never activated a
		// license at all (see that method's own has_active_binding() guard).
		AICC_License_Client::maybe_sync_from_backend_result( $result );
		return $result;
	}

	/**
	 * True only when a response's body specifically identifies invalid/
	 * unrecognized credentials — the one failure mode it is safe to recover
	 * from automatically by re-registering (e.g. the backend database was
	 * reset since the last successful registration, so this exact
	 * credential is no longer known there). Re-registering with the SAME
	 * credential and the SAME site origin recreates the store cleanly, with
	 * no ambiguity about identity. Any other error -- notably 409
	 * site_identity_mismatch -- must NEVER trigger this path.
	 */
	public static function is_recoverable_via_reregistration( $code, $body ) {
		if ( 401 !== (int) $code ) {
			return false;
		}

		return 'invalid_credentials' === self::extract_error_code( $body );
	}

	/**
	 * P37: records a definitive Backend refusal of a store binding (see STORE_REFUSAL_CODES). Not autoloaded.
	 * The message is the Backend's own human text, flattened to plain text and capped; it carries no secret.
	 */
	public static function record_store_refusal( $code, $message ) {
		if ( ! in_array( $code, self::STORE_REFUSAL_CODES, true ) ) {
			return;
		}
		$message = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $message ) ) );
		if ( strlen( $message ) > 240 ) {
			$message = rtrim( substr( $message, 0, 237 ) ) . '...';
		}
		update_option( self::STORE_REFUSAL_OPTION, array(
			'code'    => $code,
			'message' => $message,
			'at'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
		), false );
	}

	/** @return array{code:string,message:string,at:string}|null The recorded refusal, or null. */
	public static function get_store_refusal() {
		$r = get_option( self::STORE_REFUSAL_OPTION, null );
		if ( ! is_array( $r ) || ! isset( $r['code'] ) || ! in_array( $r['code'], self::STORE_REFUSAL_CODES, true ) ) {
			return null;
		}
		return array(
			'code'    => (string) $r['code'],
			'message' => isset( $r['message'] ) && is_string( $r['message'] ) ? $r['message'] : '',
			'at'      => isset( $r['at'] ) && is_string( $r['at'] ) ? $r['at'] : '',
		);
	}

	public static function clear_store_refusal() {
		if ( false !== get_option( self::STORE_REFUSAL_OPTION, false ) ) {
			delete_option( self::STORE_REFUSAL_OPTION );
		}
	}

	/**
	 * The machine-readable `detail.error` slug (e.g. "site_identity_mismatch",
	 * "activation_proof_already_consumed"), never the human message --
	 * callers that need to branch on WHICH error occurred use this;
	 * extract_error_message() above is for display/logging text only.
	 * Returns '' when the body doesn't have this shape.
	 */
	public static function extract_error_code( $body ) {
		$data = json_decode( (string) $body, true );
		return is_array( $data ) && isset( $data['detail']['error'] ) ? (string) $data['detail']['error'] : '';
	}

	/**
	 * Trend Intelligence round finding: the Backend's own FastAPI/Pydantic
	 * request-body validation errors use a THIRD `detail` shape this
	 * function never accounted for -- a LIST of Pydantic error objects
	 * (`[{"type":..., "loc":[...], "msg":..., "input":..., "ctx":...}, ...]`),
	 * not the `{"error":..., "message":...}` dict every application-level
	 * error here uses, and not a scalar either. Before this fix, that shape
	 * fell all the way through to the final `is_string( $body )` fallback,
	 * which returned the RAW, UNPARSED JSON BLOB verbatim -- exactly the
	 * kind of internal/framework diagnostic no caller should ever end up
	 * logging (or, worse, a future caller might be tempted to show
	 * directly). Fixed by extracting a short, human-readable summary from
	 * the FIRST validation error's own `loc`/`msg` fields specifically, the
	 * same two fields every Pydantic error object always carries. This is a
	 * general-purpose fix (benefits every existing/future caller of this
	 * function), not specific to Trend Intelligence, and callers still MUST
	 * treat this return value as an internal/debug-log string only, never
	 * merchant-facing prose -- see AICC_Reco's own trend-intelligence
	 * composers, which never pass this string through to a chat response.
	 */
	public static function extract_error_message( $body, $code ) {
		$data = json_decode( (string) $body, true );

		if ( is_array( $data ) && isset( $data['detail'] ) ) {
			if ( is_array( $data['detail'] ) && ! empty( $data['detail']['message'] ) ) {
				return (string) $data['detail']['message'];
			}
			if ( is_array( $data['detail'] ) && isset( $data['detail'][0] ) && is_array( $data['detail'][0] ) ) {
				$first = $data['detail'][0];
				if ( ! empty( $first['msg'] ) ) {
					$field = ( ! empty( $first['loc'] ) && is_array( $first['loc'] ) )
						? implode( '.', array_map( 'strval', $first['loc'] ) )
						: '';
					return '' !== $field
						? sprintf( '%s: %s', $field, (string) $first['msg'] )
						: (string) $first['msg'];
				}
			}
			if ( is_scalar( $data['detail'] ) && '' !== (string) $data['detail'] ) {
				return (string) $data['detail'];
			}
		}

		if ( is_array( $data ) ) {
			foreach ( array( 'message', 'error' ) as $key ) {
				if ( ! empty( $data[ $key ] ) && is_scalar( $data[ $key ] ) ) {
					return (string) $data[ $key ];
				}
			}
		}

		if ( is_string( $body ) && '' !== trim( $body ) ) {
			return trim( $body );
		}

		return sprintf( 'Backend returned HTTP %d.', $code );
	}

	private static function log_debug( $message ) {
		if ( AICC_Settings::get( 'debug_mode' ) !== '1' || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		wc_get_logger()->debug(
			'[api-client] ' . $message,
			array( 'source' => 'ai-commerce-copilot' )
		);
	}
}
