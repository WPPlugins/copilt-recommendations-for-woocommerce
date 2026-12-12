<?php
/**
 * In-admin diagnostics download: a redacted JSON bundle for support.
 *
 * Built from AICC_Compatibility_Diagnostics::generate() (which is deliberately narrow and reads no
 * credential), plus a summary of the setup-wizard step statuses, and then passed through an independent
 * redaction pass. The pass is defence in depth: it does not trust that generate() (or anything added to it
 * later) can never carry a secret.
 *
 * What is removed, wherever it appears in the bundle (a key, or inside a string value):
 *   - every VALUE the plugin holds as a secret: the Backend credential, the store identifier, the activation
 *     reference, the pending / active Connect AICC tokens, the masked license key, and the value of any
 *     aicc_* option or transient whose name says it is a secret, token, credential, proof, key or reference;
 *   - the licensed site origin and host (the value bound into the activation);
 *   - any array key that names a secret (credential, secret, token, password, api key, license key,
 *     activation ref, authorization, proof, nonce, signature);
 *   - by pattern: Bearer tokens, JSON web tokens, UUIDs and long hex / base64-looking runs.
 *
 * Request handling: capability (manage_woocommerce, or manage_options when WooCommerce is missing), a nonce,
 * and a rate limit per user. prepare_download() is the whole decision and returns the response without
 * sending it, so it is testable; serve() sends it.
 *
 */

defined( 'ABSPATH' ) || exit;

class AICC_Diagnostics_Export {

	const ACTION       = 'aicc_wizard_diagnostics';
	const NONCE_ACTION = 'aicc_wizard_diagnostics';
	const RATE_LIMIT   = 3;               // downloads ...
	const RATE_WINDOW  = 300;             // ... per this many seconds, per user
	const REDACTED     = '[redacted]';

	/** Option / transient names whose VALUES are treated as secrets. */
	const SECRET_NAME_PATTERN = '/(secret|token|credential|proof|api_?key|license_?key|activation_ref|key_masked|nonce|signature|salt|password)/i';

	/** Array keys that are always replaced. */
	const SECRET_KEY_PATTERN = '/(credential|secret|token|password|passwd|api_?key|license_?key|licence_?key|activation_ref|authorization|proof|nonce|signature|bearer)/i';

	/** Clock seam for the rate limit. */
	public static function now() {
		return (int) apply_filters( 'aicc_diagnostics_export_now', time() );
	}

	private static function required_capability() {
		return class_exists( 'WooCommerce' ) ? 'manage_woocommerce' : 'manage_options';
	}

	public static function download_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::NONCE_ACTION, '_wpnonce' );
	}

	/**
	 * The values this site holds as secrets (strings of at least 6 characters), so any of them found inside the
	 * bundle can be removed.
	 *
	 * @return string[]
	 */
	public static function secret_values() {
		$values = array();
		$add    = function ( $v ) use ( &$values ) {
			if ( is_array( $v ) ) {
				array_walk_recursive( $v, function ( $leaf ) use ( &$values ) {
					if ( is_scalar( $leaf ) && strlen( (string) $leaf ) >= 6 ) {
						$values[] = (string) $leaf;
					}
				} );
			} elseif ( is_scalar( $v ) && strlen( (string) $v ) >= 6 ) {
				$values[] = (string) $v;
			}
		};

		// The named ones, read WITHOUT the accessors that would generate a missing value.
		foreach ( array( 'aicc_credential', 'aicc_store_id', 'aicc_license_activation_ref', 'aicc_license_key', 'aicc_license_key_masked', 'aicc_connect_active_purchase_token' ) as $name ) {
			$add( get_option( $name, '' ) );
		}
		$add( get_transient( 'aicc_connect_pending_token' ) );

		// Any aicc_* option or transient whose name says it is a secret.
		global $wpdb;
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_results' ) ) {
			$like = $wpdb->esc_like( 'aicc_' ) . '%';
			$tlike = $wpdb->esc_like( '_transient_aicc_' ) . '%';
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s LIMIT 500", $like, $tlike ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					if ( preg_match( self::SECRET_NAME_PATTERN, (string) $row['option_name'] ) ) {
						$add( maybe_unserialize( $row['option_value'] ) );
					}
				}
			}
		}

		// The licensed origin and host: the value bound into the activation.
		$origin = class_exists( 'AICC_API_Client' ) ? (string) AICC_API_Client::get_site_origin() : '';
		if ( '' !== $origin ) {
			$values[] = untrailingslashit( $origin );
			$host     = wp_parse_url( $origin, PHP_URL_HOST );
			if ( is_string( $host ) && strlen( $host ) >= 4 ) {
				$values[] = $host;
			}
		}
		$home = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		if ( is_string( $home ) && strlen( $home ) >= 4 ) {
			$values[] = $home;
		}

		// Longest first, so a long value is removed whole before a shorter one inside it.
		$values = array_values( array_unique( $values ) );
		usort( $values, function ( $a, $b ) {
			return strlen( $b ) - strlen( $a );
		} );
		return $values;
	}

	/** Removes only the values this site holds as secrets. */
	private static function redact_known_only( $s, array $secrets ) {
		foreach ( $secrets as $secret ) {
			if ( '' !== $secret && false !== stripos( $s, $secret ) ) {
				$s = str_ireplace( $secret, self::REDACTED, $s );
			}
		}
		return $s;
	}

	/** Redacts one string: known secret values first, then patterns. */
	public static function redact_string( $s, array $secrets ) {
		$s = (string) $s;
		foreach ( $secrets as $secret ) {
			if ( '' !== $secret && false !== stripos( $s, $secret ) ) {
				$s = str_ireplace( $secret, self::REDACTED, $s );
			}
		}
		$patterns = array(
			'/Bearer\s+[A-Za-z0-9._~+\/=-]{8,}/i'                                  => 'Bearer ' . self::REDACTED,
			'/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{4,}/'      => self::REDACTED,
			'/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i'  => self::REDACTED,
			'/\b[0-9a-f]{32,}\b/i'                                                  => self::REDACTED,
			'/\b[A-Za-z0-9+\/_-]{40,}={0,2}/'                                       => self::REDACTED,
		);
		foreach ( $patterns as $re => $repl ) {
			$s = preg_replace( $re, $repl, $s );
		}
		return $s;
	}

	/**
	 * Redacts a whole structure. Keys that name a secret lose their value; every string value is redacted.
	 *
	 * @param mixed    $data
	 * @param string[] $secrets
	 * @return mixed
	 */
	public static function redact( $data, array $secrets ) {
		if ( is_array( $data ) ) {
			$out = array();
			foreach ( $data as $k => $v ) {
				if ( is_string( $k ) && preg_match( self::SECRET_KEY_PATTERN, $k ) ) {
					$out[ $k ] = self::REDACTED;
					continue;
				}
				// A build identifier (a short git hash from the Backend health answer) is not a secret and is what support
				// correlates a report with: keep it unless it is a known secret value. Every other string takes the full pass.
				if ( 'build' === $k && is_string( $v ) && preg_match( '/^[0-9a-f]{7,64}$/i', $v ) ) {
					$out[ $k ] = self::redact_known_only( $v, $secrets );
					continue;
				}
				$out[ is_string( $k ) ? self::redact_string( $k, $secrets ) : $k ] = self::redact( $v, $secrets );
			}
			return $out;
		}
		if ( is_string( $data ) ) {
			return self::redact_string( $data, $secrets );
		}
		return $data;
	}

	/**
	 * The redacted bundle.
	 *
	 * @param array|null $wizard_summary Step statuses (codes only), or null.
	 * @return array
	 */
	public static function build( $wizard_summary = null ) {
		$bundle = AICC_Compatibility_Diagnostics::generate();
		if ( is_array( $wizard_summary ) ) {
			$bundle['setup_wizard'] = $wizard_summary;
		}
		$bundle['redaction'] = array(
			'applied' => true,
			'note'    => 'Credentials, tokens, license data, the store identifier and the site origin are removed from this file.',
		);
		return self::redact( $bundle, self::secret_values() );
	}

	/**
	 * Decides the request and builds the response; sends nothing.
	 *
	 * @param array|null $wizard_summary
	 * @param string     $nonce          The request's nonce.
	 * @return array { status int, message string, headers array, body string }
	 */
	public static function prepare_download( $nonce, $wizard_summary = null ) {
		if ( ! is_user_logged_in() || ! current_user_can( self::required_capability() ) ) {
			return array( 'status' => 403, 'message' => __( 'You are not allowed to download diagnostics.', 'copilt-recommendations-for-woocommerce' ), 'headers' => array(), 'body' => '' );
		}
		if ( ! wp_verify_nonce( (string) $nonce, self::NONCE_ACTION ) ) {
			return array( 'status' => 403, 'message' => __( 'This download link has expired. Go back to the setup guide and try again.', 'copilt-recommendations-for-woocommerce' ), 'headers' => array(), 'body' => '' );
		}
		$uid = get_current_user_id();
		$key = 'aicc_diag_rl_' . $uid;
		$now = self::now();
		$log = get_transient( $key );
		$log = is_array( $log ) ? array_values( array_filter( $log, function ( $t ) use ( $now ) {
			return is_int( $t ) && ( $now - $t ) < self::RATE_WINDOW;
		} ) ) : array();
		if ( count( $log ) >= self::RATE_LIMIT ) {
			return array( 'status' => 429, 'message' => __( 'Too many downloads. Please wait a few minutes and try again.', 'copilt-recommendations-for-woocommerce' ), 'headers' => array( 'Retry-After' => (string) self::RATE_WINDOW ), 'body' => '' );
		}
		$log[] = $now;
		set_transient( $key, $log, self::RATE_WINDOW );

		$json = wp_json_encode( self::build( $wizard_summary ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) {
			return array( 'status' => 500, 'message' => __( 'The diagnostics could not be prepared.', 'copilt-recommendations-for-woocommerce' ), 'headers' => array(), 'body' => '' );
		}
		return array(
			'status'  => 200,
			'message' => '',
			'headers' => array(
				'Content-Type'           => 'application/json; charset=utf-8',
				'Content-Disposition'    => 'attachment; filename="aicc-diagnostics-' . gmdate( 'Ymd-His', $now ) . '.json"',
				'Cache-Control'          => 'no-store, no-cache, must-revalidate',
				'Pragma'                 => 'no-cache',
				'X-Content-Type-Options' => 'nosniff',
			),
			'body'    => $json,
		);
	}

	/** admin-post handler: sends the decision of prepare_download(). */
	public static function serve( $wizard_summary = null ) {
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- verified in prepare_download()
		$r     = self::prepare_download( $nonce, $wizard_summary );
		if ( 200 !== $r['status'] ) {
			wp_die( esc_html( $r['message'] ), '', array( 'response' => (int) $r['status'] ) );
		}
		nocache_headers();
		foreach ( $r['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		echo $r['body']; // phpcs:ignore WordPress.Security.EscapeOutput -- a JSON file download
		exit;
	}
}
