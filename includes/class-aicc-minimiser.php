<?php
/**
 * Data minimisation at the send boundary and identifier hygiene.
 *
 * In the WordPress.org (directory) profile, a job that an earlier build queued before the swap must not carry more than today's rules allow when it finally goes out:
 * the dispatchers call these helpers right before they send. Every helper that reduces data checks AICC_Settings::minimise_order_payload() (true by default in both editions since P47).
 * The id validator and the text redaction are the same in both editions.
 */
defined( 'ABSPATH' ) || exit;

class AICC_Minimiser {

	/** Visitor and session ids made by this plugin are `aci_` + a UUID or a short random string; anything else (length, characters) is not an id of ours. */
	const ID_RE = '/^[A-Za-z0-9_\-]{1,64}\z/';

	/** @return string the id when it has the format of an id made by this plugin, '' otherwise (never forwarded or stored). */
	public static function valid_id( $value ) {
		return ( is_string( $value ) && 1 === preg_match( self::ID_RE, $value ) ) ? $value : '';
	}

	/**
	 * May a shopper id that was captured at $timestamp still be sent? Only in the directory profile it can be refused: shopper tracking must be on, and the id must have been
	 * captured at or after the merchant's opt-in time (an id from an earlier build was captured under no consent rule of today).
	 */
	public static function ids_allowed_at( $timestamp ) {
		if ( ! AICC_Settings::minimise_order_payload() ) {
			return true;
		}
		$optin = AICC_Settings::shopper_tracking_optin_timestamp();
		return AICC_Settings::shopper_tracking_switch_on() && $optin > 0 && (int) $timestamp >= $optin;
	}

	/**
	 * FINAL OUTBOUND BOUNDARY for an order body (WordPress.org review, round 2). Independent of the `aicc_minimise_order_payload` filter, of the profile and of how the job was built or
	 * queued (this version, a 1.1.9 job queued before an upgrade, a delete tombstone replay, a retry, a historical batch row).
	 *  - no customer id, e-mail hash or billing country ever leaves (the same facts the directory profile never sends);
	 *  - the optional visitor and session ids leave only when THIS request itself proves the shopper's current consent (statistics allowed now) and carries the same id in its own cookie.
	 *    A previously granted consent proves nothing about now: cron, Action Scheduler, retries and every request without the shopper's cookies send no id.
	 * Required order facts (external id, store id, totals, items, status, dates) are untouched.
	 *
	 * @param mixed $body The order body about to be serialised.
	 * @return array|null null when it is not an array (nothing is sent).
	 */
	public static function final_order_body( $body ) {
		if ( ! is_array( $body ) ) {
			return null;
		}
		unset( $body['wp_user_id'], $body['email_hash'], $body['country'] );
		$map = array( 'visitor_id' => 'VISITOR_COOKIE', 'session_id' => 'SESSION_COOKIE' );
		foreach ( $map as $key => $cookie_const ) {
			if ( ! array_key_exists( $key, $body ) ) {
				continue;
			}
			if ( ! self::request_proves_id( $body[ $key ], constant( 'AICC_Visitor::' . $cookie_const ) ) ) {
				unset( $body[ $key ] );
			}
		}
		return $body;
	}

	/**
	 * FINAL OUTBOUND BOUNDARY for a shopper event body (purchase and bundle add-to-cart; WordPress.org review, round 3). Same rule as final_order_body(), independent of the profile, of the
	 * `aicc_minimise_order_payload` filter and of how the job was queued:
	 *  - user_id is 0 and country is '' (the Backend takes 0 and '' and refuses null);
	 *  - the optional visitor and session ids leave only when THIS request proves the shopper's current consent and carries the same id in its own cookie; otherwise visitor_id is ''
	 *    and session_id is omitted (the shape event() already produces). A consent given when the job was queued proves nothing about now: cron, Action Scheduler and retries send no id.
	 * The event and its required facts (event, event_id, store_id, data) are untouched; a body without `visitor` is returned as it is.
	 *
	 * @param mixed $payload The event body about to be serialised.
	 * @return array|null null when it is not an array (nothing is sent).
	 */
	public static function final_event_body( $payload ) {
		if ( ! is_array( $payload ) ) {
			return null;
		}
		if ( ! isset( $payload['visitor'] ) ) {
			return $payload;
		}
		if ( ! is_array( $payload['visitor'] ) ) {
			return null;
		}
		$v            = $payload['visitor'];
		$v['user_id'] = 0;
		if ( array_key_exists( 'country', $v ) ) {
			$v['country'] = '';
		}
		$map = array( 'visitor_id' => 'VISITOR_COOKIE', 'session_id' => 'SESSION_COOKIE' );
		foreach ( $map as $key => $cookie_const ) {
			$id = isset( $v[ $key ] ) ? $v[ $key ] : null;
			if ( ! self::request_proves_id( $id, constant( 'AICC_Visitor::' . $cookie_const ) ) ) {
				if ( 'visitor_id' === $key ) {
					$v[ $key ] = '';
				} else {
					unset( $v[ $key ] );
				}
			}
		}
		$payload['visitor'] = $v;
		return $payload;
	}

	/** True only when the current request allows statistics now AND its own cookie equals this id (and the id has the plugin's id format). */
	public static function request_proves_id( $id, $cookie_name ) {
		if ( '' === self::valid_id( $id ) || ! AICC_Consent::tracking_allowed() ) {
			return false;
		}
		$cookie = isset( $_COOKIE[ $cookie_name ] ) ? self::valid_id( sanitize_text_field( wp_unslash( $_COOKIE[ $cookie_name ] ) ) ) : '';
		return '' !== $cookie && $cookie === $id;
	}

	/** A unix time from a queued job's timestamp field: only a non-empty string counts (a job carries ISO-8601 text); anything else is 0 and never converted to a string. */
	public static function timestamp( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return 0;
		}
		$ts = strtotime( $value );
		return false === $ts ? 0 : (int) $ts;
	}

	/**
	 * A queued order body, re-minimised: no customer id, email hash or country; ids only when allowed; never a JSON null for country or currency. Private profile: unchanged.
	 *
	 * @return array|null|mixed null (directory profile) when the job is malformed (not an array, a timestamp or the items of the wrong type): the dispatcher cancels it, nothing is sent.
	 */
	public static function order_body( $body ) {
		if ( ! AICC_Settings::minimise_order_payload() ) {
			return $body;
		}
		if ( ! is_array( $body ) || ( array_key_exists( 'ordered_at', $body ) && ! is_string( $body['ordered_at'] ) ) || ( array_key_exists( 'items', $body ) && ! is_array( $body['items'] ) ) ) {
			return null;
		}
		unset( $body['wp_user_id'], $body['email_hash'], $body['country'] );
		$ts = self::timestamp( isset( $body['ordered_at'] ) ? $body['ordered_at'] : null );
		foreach ( array( 'visitor_id', 'session_id' ) as $key ) {
			if ( isset( $body[ $key ] ) && ( '' === self::valid_id( $body[ $key ] ) || ! self::ids_allowed_at( $ts ) ) ) {
				unset( $body[ $key ] );
			} elseif ( array_key_exists( $key, $body ) && null === $body[ $key ] ) {
				unset( $body[ $key ] );
			}
		}
		if ( array_key_exists( 'currency', $body ) && ( null === $body['currency'] || '' === $body['currency'] ) ) {
			unset( $body['currency'] );
		}
		return $body;
	}

	/**
	 * A queued shopper/purchase/bundle event, re-minimised the same way: user_id 0 and country '' (the Backend schema takes 0 and '', and refuses null), ids only when allowed.
	 *
	 * @return array|null|mixed null (directory profile) when the job is malformed (not an array, `visitor` or `data` of the wrong type, a timestamp that is not a string): cancelled.
	 */
	public static function event( $payload ) {
		if ( ! AICC_Settings::minimise_order_payload() ) {
			return $payload;
		}
		if ( ! is_array( $payload )
			|| ( array_key_exists( 'visitor', $payload ) && ! is_array( $payload['visitor'] ) )
			|| ( array_key_exists( 'data', $payload ) && ! is_array( $payload['data'] ) )
			|| ( array_key_exists( 'client_timestamp', $payload ) && ! is_string( $payload['client_timestamp'] ) ) ) {
			return null;
		}
		if ( isset( $payload['visitor'] ) ) {
			$ts = self::timestamp( isset( $payload['client_timestamp'] ) ? $payload['client_timestamp'] : null );
			$v  = $payload['visitor'];
			$v['user_id'] = 0;
			if ( array_key_exists( 'country', $v ) ) {
				$v['country'] = '';
			}
			$allowed = self::ids_allowed_at( $ts );
			foreach ( array( 'visitor_id', 'session_id' ) as $key ) {
				if ( ! $allowed || '' === self::valid_id( isset( $v[ $key ] ) ? $v[ $key ] : null ) ) {
					$v[ $key ] = ( 'visitor_id' === $key ) ? '' : null;
				}
			}
			if ( null === $v['session_id'] ) {
				unset( $v['session_id'] );
			}
			$payload['visitor'] = $v;
		}
		if ( isset( $payload['data'] ) && array_key_exists( 'currency', $payload['data'] ) && ( null === $payload['data']['currency'] || '' === $payload['data']['currency'] ) ) {
			unset( $payload['data']['currency'] );
		}
		return $payload;
	}

	/**
	 * Free text from a shopper (a search term): e-mail addresses and phone-number-like runs are replaced before the text leaves the site (directory profile; consenting shoppers
	 * only reach here). Unicode-aware (/u, \p{L} \p{N} \p{Nd}). It removes the COMMON forms, not every conceivable one: other free text can still hold personal details.
	 *
	 *  - e-mail: non-ASCII local parts and internationalised domains, quoted local parts, `[at]`/`(at)`/` at ` with `[dot]`/`(dot)`/` dot ` spellings, full-width `@` and ideographic full stop;
	 *  - numbers: seven or more digits of ANY script (Arabic-Indic, Devanagari, full-width ...), possibly separated by spaces, dots, dashes, brackets or no-break spaces.
	 *
	 * No pattern has nested open-ended repetition over overlapping classes and the digit loop is possessive, so the work grows linearly with the text (the callers cap the term at 256 characters).
	 */
	public static function redact_text( $text ) {
		$text = (string) $text;
		if ( ! AICC_Settings::minimise_order_payload() ) {
			return $text;
		}
		if ( function_exists( 'wp_check_invalid_utf8' ) ) {
			$text = wp_check_invalid_utf8( $text, true ); // bytes that are not UTF-8 are dropped (the /u patterns would otherwise refuse the whole text)
		}
		if ( '' === $text ) {
			return '';
		}
		$local = '[\p{L}\p{N}\p{M}\p{Cf}._%+\'\-]+';
		$label = '[\p{L}\p{N}\p{M}\p{Cf}\-]+';
		$dot   = '[.\x{3002}\x{FF0E}\x{FF61}]';
		$at    = '(?:\s*[\[(]\s*(?:at|@)\s*[\])]\s*|\s+at\s+|[@\x{FF20}])';
		$dotx  = '(?:\s*[\[(]\s*dot\s*[\])]\s*|\s+dot\s+|' . $dot . ')';
		$email = '~(?:"[^"\r\n]{1,64}"|(?<![\p{L}\p{N}\p{M}\p{Cf}._%+\'\-])' . $local . ')' . $at . $label . '(?:' . $dotx . $label . ')+~iu';
		$out   = preg_replace( $email, '[email]', $text );
		if ( ! is_string( $out ) ) {
			return ''; // the engine gave up (a backtrack or JIT limit): fail closed, the term is dropped
		}
		// seven or more digits of any script, possibly separated by spaces, dots, dashes, brackets or no-break spaces, optionally with a leading plus
		$number = '~(?<![\p{L}\p{N}_])[+\x{FF0B}]?\(?\p{Nd}(?:[\s().\-\x{00A0}\x{2010}-\x{2015}\x{2212}\x{FF0D}]*+\p{Nd}){6,}+(?!\p{Nd})~u';
		$out    = preg_replace( $number, '[number]', $out );
		return is_string( $out ) ? $out : '';
	}

	/**
	 * Referrer (directory profile only): scheme and host, nothing else. A path can carry an order number, an e-mail address or a password-reset key, so it is dropped with
	 * the user info, port, query and fragment. Anything that is not an http(s) URL with a plain host name (or an IPv6 literal) gives ''. Private profile: unchanged.
	 */
	public static function clean_referrer( $url ) {
		$url = (string) $url;
		if ( '' === $url || ! AICC_Settings::minimise_order_payload() ) {
			return $url;
		}
		if ( 1 !== preg_match( '#^(https?)://(?:[^/?\#@]*@)?([\p{L}\p{N}._\-]+|\[[0-9A-Fa-f:.]+\])(?::[0-9]*)?(?:[/?\#]|\z)#iu', $url, $m ) ) {
			return '';
		}
		$host = function_exists( 'mb_strtolower' ) ? mb_strtolower( $m[2], 'UTF-8' ) : strtolower( $m[2] );
		return strtolower( $m[1] ) . '://' . $host;
	}

	/**
	 * The store owner switched shopper statistics off (or withdrew the confirmation): event jobs that are still waiting (purchase and bundle events carry visitor and session ids) are
	 * cancelled. Order-sync jobs are NOT touched here (they are order facts, and they are re-minimised when sent). @return int number of hooks cleared
	 */
	public static function cancel_event_jobs() {
		$n = 0;
		foreach ( array( 'aicc_dispatch_purchase_event', 'aicc_dispatch_bundle_event' ) as $hook ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				try {
					as_unschedule_all_actions( $hook, null, 'ai-commerce-copilot' );
					as_unschedule_all_actions( $hook );
				} catch ( \Throwable $e ) {
					unset( $e ); // Action Scheduler is not initialised in this request: nothing to cancel.
				}
			}
			if ( function_exists( 'wp_unschedule_hook' ) ) {
				wp_unschedule_hook( $hook );
			}
			$n++;
		}
		return $n;
	}

	/** The queue of an older build: jobs of the three dispatch hooks in the plugin's group (and the WP-Cron fallbacks) are cancelled. Directory profile only. @return int number of hooks cleared */
	public static function cancel_legacy_jobs() {
		if ( ! AICC_Settings::minimise_order_payload() ) {
			return 0;
		}
		$n = 0;
		foreach ( array( 'aicc_dispatch_order_sync', 'aicc_dispatch_purchase_event', 'aicc_dispatch_bundle_event' ) as $hook ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				try {
					as_unschedule_all_actions( $hook, null, 'ai-commerce-copilot' );
					as_unschedule_all_actions( $hook );
				} catch ( \Throwable $e ) {
					unset( $e ); // Action Scheduler is not initialised in this request: nothing to cancel.
				}
			}
			if ( function_exists( 'wp_unschedule_hook' ) ) {
				wp_unschedule_hook( $hook );
			}
			$n++;
		}
		return $n;
	}
}
