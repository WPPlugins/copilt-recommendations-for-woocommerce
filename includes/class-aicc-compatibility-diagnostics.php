<?php
defined( 'ABSPATH' ) || exit;

/**
 * Stage 6 compatibility diagnostics bundle.
 *
 * Deliberately narrow: this assembles exactly the facts a support agent
 * needs to triage a compatibility report ("AICC isn't showing on my
 * product page", "checkout seems slow") -- environment/version/
 * configuration facts, never customer or order data. Not a general
 * observability platform: no request logging, no error aggregation, no
 * historical trend storage. If a future need for that arises it is a
 * separate, explicitly-scoped feature, not an expansion of this class.
 *
 * Every value here is either a version string, a boolean, or an explicitly
 * allow-listed setting name -- there is no code path that could leak an API
 * credential, a customer email, or order content, because none of that is
 * ever read by generate().
 */
class AICC_Compatibility_Diagnostics {

	/**
	 * Fields deliberately EXCLUDED from this bundle, and why -- kept here
	 * as a explicit, reviewable allow-list boundary rather than an
	 * implicit "whatever generate() happens not to read" guarantee:
	 *   - API credential / store_id (AICC_API_Client) -- a secret and a
	 *     cross-store identifier respectively; never useful for compat
	 *     triage, always a security/privacy risk to display.
	 *   - Any customer PII (name, email, address) -- never read.
	 *   - Any order content (items, totals) -- never read.
	 *   - Visitor/session identifiers -- never read.
	 *   - Backend response bodies -- never read; a raw Backend error could
	 *     itself contain data this bundle has no business re-displaying.
	 */
	const EXCLUDED_NOTE = 'api_key, store_id, customer PII, order content, visitor/session IDs, Backend response bodies';

	public static function generate() {
		global $wp_version;

		return array(
			'generated_at'      => gmdate( 'c' ),
			'plugin_version'    => defined( 'AICC_VERSION' ) ? AICC_VERSION : null,
			'wordpress_version' => $wp_version,
			'php_version'       => PHP_VERSION,
			'active_theme'      => self::theme_info(),
			'woocommerce'       => self::woocommerce_info(),
			'aicc_settings'     => self::redacted_settings(),
			'consent_integration' => self::consent_info(),
			'permalink_structure_is_plain' => '' === get_option( 'permalink_structure' ),
			'product_sync'      => self::product_sync_info(),
			'historical_learning' => self::historical_learning_info(),
			'dispatch_health'   => self::dispatch_health_info(),
			'backend_build'     => self::backend_build_info(),
			// Pre-cutover provider-neutral endpoint patch: reveals which
			// HOST/CATEGORY the backend endpoint resolved to (or why it
			// didn't resolve at all) -- never the credential, which is a
			// wholly separate call site (AICC_API_Client::get_credential())
			// this never touches. See AICC_API_Client::get_endpoint_diagnostics().
			'endpoint_diagnostics' => AICC_API_Client::get_endpoint_diagnostics(),
			'excluded_from_this_bundle'    => self::EXCLUDED_NOTE,
		);
	}

	/**
	 * Stage 8 final pre-commit correction (RC build-identity finding): the
	 * one deliberate exception to this class's own "no fresh network call"
	 * default -- `generate()` is called ONLY from the explicit,
	 * on-demand `wp aicc diagnostics` CLI command (confirmed: no other
	 * caller exists), never a hot path or a page-load, so a human already
	 * chose to run this and wait for it. Without this, support had no way
	 * to tell WHICH Backend build a merchant's plugin was actually talking
	 * to -- `/health`'s own `version` string is bumped only occasionally,
	 * so "AICC isn't working" reports couldn't be correlated to a specific
	 * deploy. Bounded (3s timeout) and fail-soft: a slow/unreachable
	 * Backend degrades this ONE field to 'unreachable', never the rest of
	 * the diagnostics bundle.
	 */
	private static function backend_build_info() {
		$base_url = AICC_API_Client::get_base_url();
		if ( empty( $base_url ) ) {
			return array( 'reachable' => false, 'reason' => 'not_configured' );
		}

		// WordPress.org profile: not even this anonymous probe leaves the site before the merchant has acknowledged what AICC receives.
		if ( class_exists( 'AICC_Commercial_Gate' ) && ! AICC_Commercial_Gate::outbound_acknowledged() ) {
			return array( 'reachable' => false, 'reason' => 'not_checked_until_acknowledged' );
		}

		$response = wp_remote_get( $base_url . '/health', array( 'timeout' => 3 ) );
		if ( is_wp_error( $response ) ) {
			return array( 'reachable' => false, 'reason' => 'request_failed' );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return array( 'reachable' => false, 'reason' => 'http_' . $code );
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return array( 'reachable' => false, 'reason' => 'malformed_response' );
		}

		return array(
			'reachable' => true,
			'status'    => $data['status'] ?? null,
			'version'   => $data['version'] ?? null,
			'build'     => $data['build'] ?? null,
		);
	}

	/**
	 * Stage 8 (final launch hardening) -- surfaces AICC_Onboarding's already-
	 * computed, already-locally-stored catalog-sync facts (never a fresh
	 * network call, never product content -- just the same bounded
	 * timestamp/count this Store's own Dashboard "Getting Started" checklist
	 * already reads). synced_count is a plain integer (how many products
	 * have ever been synced), not product data.
	 */
	private static function product_sync_info() {
		return array(
			'synced'       => AICC_Onboarding::has_synced_catalog(),
			'synced_at'    => AICC_Onboarding::get_catalog_synced_at() ?: null,
			'synced_count' => AICC_Onboarding::get_catalog_synced_count(),
		);
	}

	/**
	 * Stage 8 (final launch hardening) -- surfaces AICC_Historical_Backfill's
	 * already-computed, already-merchant-facing status summary (the exact
	 * same bounded shape its own ajax_status() returns to the admin UI --
	 * status/percent/failed count, never raw order data or unbounded error
	 * text; see AICC_Historical_Backfill::get_diagnostic_status() /
	 * public_state() for why that shape is already diagnostics-safe).
	 */
	private static function historical_learning_info() {
		if ( ! class_exists( 'AICC_Historical_Backfill' ) ) {
			return array( 'status' => 'unavailable' );
		}
		$state = AICC_Historical_Backfill::get_diagnostic_status();
		return array(
			'status'   => $state['status'],
			'percent'  => $state['percent'],
			'failed'   => $state['failed'],
		);
	}

	/**
	 * Stage 8 (final launch hardening) -- surfaces AICC_Dispatch_Health's
	 * already-computed, already-bounded window-decayed failure summary for
	 * this Store's own real-time Backend dispatch call sites (order sync,
	 * purchase tracking, bundle add-to-cart). Already merchant-facing
	 * elsewhere (the "Resync Recent Orders" Dashboard notice reads this
	 * exact same get_summary()) -- this is the closest already-computed
	 * signal this Plugin has to "is the Backend actually reachable from
	 * real usage" without this diagnostics bundle making a fresh network
	 * call of its own (see this class's own docblock: deliberately no
	 * request logging / no live calls here). By design, get_summary() is
	 * already bounded to a fixed shape and a closed-set `by_source` --
	 * never an unbounded log, never response bodies (see
	 * AICC_Dispatch_Health's own docblock).
	 */
	private static function dispatch_health_info() {
		if ( ! class_exists( 'AICC_Dispatch_Health' ) ) {
			return array( 'status' => 'unavailable' );
		}
		return AICC_Dispatch_Health::get_summary();
	}

	/**
	 * Bounded, non-PII consent-integration status -- whether the generic
	 * WP Consent API is present and whether a real consent-management
	 * plugin has registered a consent type, plus the merchant's own
	 * tracking setting. Never a per-visitor consent choice, cookie value,
	 * or identifier (see EXCLUDED_NOTE above) -- this is support-triage
	 * signal only ("is consent integration even wired up on this site"),
	 * not analytics.
	 */
	private static function consent_info() {
		return AICC_Consent::integration_status();
	}

	private static function theme_info() {
		$theme = wp_get_theme();
		return array(
			'name'          => $theme->get( 'Name' ),
			'version'       => $theme->get( 'Version' ),
			'is_block_theme' => function_exists( 'wp_is_block_theme' ) ? wp_is_block_theme() : null,
		);
	}

	private static function woocommerce_info() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return array( 'active' => false );
		}

		$hpos_enabled = null;
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) ) {
			$hpos_enabled = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		}

		return array(
			'active'                    => true,
			'version'                   => defined( 'WC_VERSION' ) ? WC_VERSION : null,
			'hpos_enabled'              => $hpos_enabled,
			'checkout_page_uses_blocks' => self::page_uses_block( wc_get_page_id( 'checkout' ), 'woocommerce/checkout' ),
			'cart_page_uses_blocks'     => self::page_uses_block( wc_get_page_id( 'cart' ), 'woocommerce/cart' ),
		);
	}

	/**
	 * True/false/null (page missing or content unreadable) rather than
	 * throwing -- this bundle must never itself become another thing that
	 * can break on an unusual site, which would defeat its own purpose.
	 */
	private static function page_uses_block( $page_id, $block_name ) {
		if ( ! $page_id || $page_id <= 0 ) {
			return null;
		}
		$page = get_post( $page_id );
		if ( ! $page ) {
			return null;
		}
		return false !== strpos( (string) $page->post_content, $block_name );
	}

	/**
	 * Only the boolean/enum settings relevant to compatibility triage.
	 * Explicitly NOT the full AICC_Settings::DEFAULTS list -- widget copy
	 * text, layout choices, and similar merchant-content settings have no
	 * diagnostic value and are left out on purpose, not by omission.
	 */
	private static function redacted_settings() {
		return array(
			'store_registered'  => AICC_API_Client::is_registered(),
			'tracking_enabled'  => AICC_Settings::get( 'tracking_enabled' ) === '1',
			'debug_mode'        => AICC_Settings::get( 'debug_mode' ) === '1',
		);
	}
}

/**
 * A merchant admin page for this is deliberately NOT built this stage --
 * that's a UI/UX design decision belonging to a separate, focused pass, not
 * an incidental add-on here. This WP-CLI command is the one real, minimal
 * consumer this stage does add, so the class above is reachable and
 * testable rather than shipping as unreferenced code (an independent
 * review correctly flagged the class as otherwise dead).
 */
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'aicc diagnostics', function () {
		WP_CLI::log( wp_json_encode( AICC_Compatibility_Diagnostics::generate(), JSON_PRETTY_PRINT ) );
	} );
}
