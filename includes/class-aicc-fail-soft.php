<?php
defined( 'ABSPATH' ) || exit;

/**
 * Stage 6 — Compatibility/Interoperability Foundation.
 *
 * The formal contract: AICC MAY FAIL. WOOCOMMERCE MUST CONTINUE WORKING.
 * Any AICC code that runs synchronously inside a WooCommerce-critical path
 * (order creation, checkout, thank-you page, cart mutation) must never let
 * a PHP exception/error propagate out and abort that path. This is the one
 * shared boundary every such call site wraps its own body in — swallow the
 * failure, record a bounded, merchant-safe diagnostic, let WooCommerce's
 * own flow continue exactly as if AICC were not installed.
 *
 * Deliberately not a blanket "never log anything" swallow (the project's
 * own instruction: "Do not swallow failures so completely that support
 * becomes impossible") -- every catch here writes one bounded WooCommerce
 * logger entry (admin-only, WooCommerce > Status > Logs), gated behind the
 * existing `debug_mode` setting so a healthy store's logs stay quiet.
 * Never echoes the exception message/trace to any shopper-facing surface.
 *
 * Disclosed limitation (found during independent review): `catch (\Throwable)`
 * covers every PHP Exception and Error subclass, but NOT a PHP fatal that
 * terminates the process directly -- an out-of-memory error or a
 * `max_execution_time` timeout still ends the request, regardless of this
 * wrapper. In practice every remaining synchronous call on a wrapped path is
 * now bounded at a small `wp_remote_post()` timeout (2s), well under a
 * typical execution-time limit, so this is a low-probability, not a
 * theoretical-only, residual gap -- not something this class can close by
 * construction.
 */
class AICC_Fail_Soft {

	/**
	 * Run $callback and guarantee it can never throw. Returns whatever
	 * $callback returns on success, or null if it threw. $context is a
	 * short, static label (e.g. "orders:on_checkout_processed") -- never
	 * include request-specific data in it; put that in the log message
	 * only, and only under debug_mode.
	 */
	public static function attempt( string $context, callable $callback ) {
		try {
			return $callback();
		} catch ( \Throwable $e ) {
			self::log( $context, $e );
			return null;
		}
	}

	/**
	 * For call sites that need a specific fallback return value on failure
	 * (e.g. a REST handler that must return a WP_Error, not null) rather
	 * than attempt()'s generic null. Same logging, explicit fallback.
	 */
	public static function attempt_or( string $context, callable $callback, $fallback ) {
		try {
			return $callback();
		} catch ( \Throwable $e ) {
			self::log( $context, $e );
			return $fallback;
		}
	}

	/** Public so a call site with its own try/catch (needing a fallback
	 * value computed from the caught exception itself) can still record
	 * through the same bounded, redacted logging path instead of rolling
	 * its own. */
	public static function log( string $context, \Throwable $e ) {
		if ( AICC_Settings::get( 'debug_mode' ) !== '1' || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		// Class + message only -- never the exception's ->getTrace(), which
		// can contain argument values (order data, credentials passed to a
		// call frame) that don't belong in a log file per this Stage's own
		// diagnostics-redaction principle (see
		// includes/class-aicc-compatibility-diagnostics.php).
		wc_get_logger()->error(
			sprintf(
				'[fail-soft] %s: %s: %s',
				$context,
				get_class( $e ),
				$e->getMessage()
			),
			array( 'source' => 'ai-commerce-copilot' )
		);
	}
}
