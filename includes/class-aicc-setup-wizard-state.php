<?php
/**
 * Setup wizard: the step model. PURE (no WordPress calls, no options, no HTTP, no clock), so every
 * combination of facts can be tested in a table.
 *
 * The wizard has seven steps. A step's status is RECOMPUTED from verified facts on every load; nothing in
 * this class reads a "done" flag a button could have set, and a stored step cursor (a hint about which step
 * the merchant last looked at) never reaches this class at all. The facts are collected by
 * AICC_Setup_Wizard::collect_facts() from the same sources the rest of the plugin trusts (license state,
 * registration status, the sync ledger, the order-import state, the widget probe) and, when the AICC Backend
 * answers, from GET /v1/stores/me/onboarding.
 *
 * Statuses
 *   done       verified complete
 *   current    the merchant's next action is here
 *   waiting    in progress or waiting on something outside the merchant's hands (a sync is running, a plan
 *              is being confirmed, no shopper has seen the widget yet); also used for informational states
 *              that are not a fault (an empty catalogue)
 *   attention  a failure with a code (see AICC_Setup_Wizard_Guidance) and an exact next action
 *   upcoming   an earlier required step is not done yet
 *   skipped    an optional step the merchant explicitly declined (a stored decision, never a click on "Done")
 *   optional   an optional step that is available and not decided yet
 *
 * Honesty about where a "done" comes from is carried in `basis`:
 *   backend            the AICC Backend confirmed it
 *   local              the plugin's own verified record (the Backend was asked and did not contradict it)
 *   local_unconfirmed  only the plugin's own record: the Backend could not be asked or did not answer
 *   none               not applicable
 *
 * Facts (all optional; a missing key means "not known", never "false"):
 *   plugin_version string
 *   wc_status      ok | missing | old
 *   wc_version     string
 *   rest_ok        true | false | null        (null = the site check has not been run)
 *   permalinks     pretty | plain
 *   endpoint_configured bool
 *   license_state  AICC_License_Client::STATE_* (license_required when never connected)
 *   has_binding    bool                        (an activation reference exists)
 *   connect_pending '' | setup | payment       (a Connect AICC attempt is in flight)
 *   registration   '' | registered | failed | site_mismatch | protocol_incompatible
 *   has_store_id   bool
 *   store_refusal  '' | store_allowance_exceeded | origin_in_use   (the Backend's recorded definitive 409 refusal of
 *                  this store's binding; read only while the plan is not confirmed, see derive())
 *   suspension_cause '' | plan | stores     (only meaningful while license_state is suspended: the Control Plane says whether the PLAN is
 *                  suspended or the plan is active but includes fewer stores than are connected; '' = could not be told)
 *   sync           array( local_synced bool, local_count int, catalog_state, last_error, recommendable int )
 *   backfill       array( choice, status, completed bool )
 *   widget         array( options_saved bool, verified bool, stuck bool, render '' | rendered | not_found | could_not_check, render_reason string, render_at int )
 *                  (`verified` is the plugin's own in-process check: "technically ready". `render` is the loopback fetch of a real product page: '' = never
 *                  checked, rendered = the widget's container was found in the page's HTML, not_found = a product page of this store was fetched and has no widget,
 *                  could_not_check = the page could not be fetched or did not look like a product page: that is NOT a pass.)
 *   live           array( shopper_seen_at int )   (the store's own server-side record that its recommendations were delivered to a shopper's browser; needs no tracking consent)
 *   connect_age    int | null                  (seconds since the pending Connect attempt started; null = not known)
 *   plan_pending_age int | null                (seconds the store has waited in backend_pending for its plan to be confirmed; null = not known)
 *   other_copies   int                         (other installed copies of this plugin)
 *   update_version string                      (a newer version WordPress already knows about, or '')
 *   backend        the normalised Backend answer, see normalize_backend()
 *
 */

defined( 'ABSPATH' ) || exit;

class AICC_Setup_Wizard_State {

	const STEP_DOWNLOAD = 'download';
	const STEP_INSTALL  = 'install';
	const STEP_CONNECT  = 'connect';
	const STEP_SYNC     = 'sync';
	const STEP_ORDERS   = 'orders';
	const STEP_WIDGET   = 'widget';
	const STEP_LIVE     = 'live';

	const ST_DONE      = 'done';
	const ST_CURRENT   = 'current';
	const ST_WAITING   = 'waiting';
	const ST_ATTENTION = 'attention';
	const ST_UPCOMING  = 'upcoming';
	const ST_SKIPPED   = 'skipped';
	const ST_OPTIONAL  = 'optional';

	/** The WooCommerce floor the plugin header declares ("WC requires at least"). */
	const WC_MIN = '7.0';

	/**
	 * How long the Control Plane holds the result of an approved Connect attempt for this store to collect (AICC_LM_Connect::PENDING_TTL,
	 * five minutes). A pending attempt older than this has either not been approved or been approved and not collected in time: the
	 * guide cannot tell which, so it says both and offers a fresh start.
	 */
	const CONNECT_HOLD_SECONDS = 300;

	/**
	 * How long a REGISTERED store may wait for its plan to be confirmed. A Backend outage during the connection can leave it registered with no entitlement (the Backend
	 * does not re-apply an event it recorded before the store existed): waiting longer does not fix that, so after this the connect step needs attention (P41 E2E F2).
	 */
	const PLAN_CONFIRM_SECONDS = 120;

	/** @return string[] The seven step keys in order. */
	public static function step_keys() {
		return array(
			self::STEP_DOWNLOAD,
			self::STEP_INSTALL,
			self::STEP_CONNECT,
			self::STEP_SYNC,
			self::STEP_ORDERS,
			self::STEP_WIDGET,
			self::STEP_LIVE,
		);
	}

	/** Steps that never block the others and never count toward "complete". */
	public static function is_optional_step( $key ) {
		return self::STEP_ORDERS === $key;
	}

	/**
	 * A tri-state read of a Backend value: true, false, or null for "absent / not a usable value".
	 *
	 * @param mixed $v
	 * @return bool|null
	 */
	private static function tri( $v ) {
		if ( is_bool( $v ) ) {
			return $v;
		}
		if ( is_int( $v ) || is_float( $v ) ) {
			return $v > 0;
		}
		if ( is_string( $v ) ) {
			$t = strtolower( trim( $v ) );
			if ( '' === $t || in_array( $t, array( '0', 'false', 'no', 'null' ), true ) ) {
				return false;
			}
			return true;
		}
		return null;
	}

	/**
	 * Turns the Backend's GET /v1/stores/me/onboarding answer (or the reason there is none) into the one shape
	 * derive() reads. Tolerant: a missing key is null ("unknown"), never false.
	 *
	 * Contract: { connected, products_synced, orders_imported, recs_ready, recs_visible: timestamp|null }.
	 * `recs_visible` is the moment a shopper first saw a recommendation: an integer Unix time (a numeric or
	 * ISO 8601 value is accepted) when visible, 0 when the key is present and null/false (known: not yet), and
	 * null when the key is absent (unknown).
	 *
	 * @param string     $reason ok | not_entitled | not_found | unreachable | error | malformed | auth | not_configured | skipped
	 * @param mixed|null $body   The decoded JSON body when reason is ok.
	 * @return array
	 */
	public static function normalize_backend( $reason, $body = null ) {
		$out = array(
			'answered'        => false,
			'reason'          => (string) $reason,
			'connected'       => null,
			'products_synced' => null,
			'orders_imported' => null,
			'recs_ready'      => null,
			'recs_visible'    => null,
		);
		if ( 'ok' !== $reason ) {
			return $out;
		}
		if ( ! is_array( $body ) ) {
			$out['reason'] = 'malformed';
			return $out;
		}
		$known = array_intersect( array_keys( $body ), array( 'connected', 'products_synced', 'orders_imported', 'recs_ready', 'recs_visible' ) );
		if ( empty( $known ) ) {
			$out['reason'] = 'malformed'; // a JSON object that carries none of the contract's fields is not this endpoint's answer
			return $out;
		}
		$out['answered'] = true;
		// The Backend answers each milestone as an object {state: done|pending|unavailable, at: ISO-8601|null, ...} (app/services/store_onboarding.py, schema 1).
		// Reduce that shape to the scalar contract below: done -> its timestamp (or true), pending -> false/0, unavailable -> unknown (null / key left absent).
		foreach ( array( 'connected', 'products_synced', 'orders_imported', 'recs_ready', 'recs_visible' ) as $k ) {
			if ( array_key_exists( $k, $body ) && is_array( $body[ $k ] ) && array_key_exists( 'state', $body[ $k ] ) ) {
				$m     = $body[ $k ];
				$state = is_string( $m['state'] ) ? strtolower( $m['state'] ) : '';
				if ( 'done' === $state ) {
					$body[ $k ] = ( isset( $m['at'] ) && is_string( $m['at'] ) && '' !== $m['at'] ) ? $m['at'] : true;
				} elseif ( 'pending' === $state ) {
					$body[ $k ] = false;
				} else {
					unset( $body[ $k ] );   // unavailable / unknown state: unknown, never "not yet"
				}
			}
		}
		foreach ( array( 'connected', 'products_synced', 'orders_imported', 'recs_ready' ) as $k ) {
			if ( array_key_exists( $k, $body ) ) {
				$out[ $k ] = self::tri( $body[ $k ] );
			}
		}
		if ( array_key_exists( 'recs_visible', $body ) ) {
			$v = $body['recs_visible'];
			if ( is_int( $v ) || is_float( $v ) ) {
				$out['recs_visible'] = $v > 0 ? (int) $v : 0;
			} elseif ( is_string( $v ) && '' !== trim( $v ) ) {
				if ( ctype_digit( trim( $v ) ) ) {
					$out['recs_visible'] = (int) $v > 0 ? (int) $v : 0;
				} else {
					$ts                  = strtotime( trim( $v ) . ( preg_match( '/(Z|[+-]\d{2}:?\d{2})$/i', trim( $v ) ) ? '' : ' UTC' ) );
					$out['recs_visible'] = $ts && $ts > 0 ? (int) $ts : 0;
				}
			} elseif ( true === $v ) {
				$out['recs_visible'] = 1; // visible, moment not reported
			} else {
				$out['recs_visible'] = 0; // null / false / '' : known, not yet seen
			}
		}
		return $out;
	}

	/** @return array The facts with every key present and typed. */
	public static function normalize_facts( array $facts ) {
		$sync     = isset( $facts['sync'] ) && is_array( $facts['sync'] ) ? $facts['sync'] : array();
		$backfill = isset( $facts['backfill'] ) && is_array( $facts['backfill'] ) ? $facts['backfill'] : array();
		$widget   = isset( $facts['widget'] ) && is_array( $facts['widget'] ) ? $facts['widget'] : array();
		$live     = isset( $facts['live'] ) && is_array( $facts['live'] ) ? $facts['live'] : array();
		$backend  = isset( $facts['backend'] ) && is_array( $facts['backend'] ) ? $facts['backend'] : array();

		return array(
			'plugin_version'      => isset( $facts['plugin_version'] ) ? (string) $facts['plugin_version'] : '',
			'wc_status'           => isset( $facts['wc_status'] ) && in_array( $facts['wc_status'], array( 'ok', 'missing', 'old' ), true ) ? $facts['wc_status'] : 'ok',
			'wc_version'          => isset( $facts['wc_version'] ) ? (string) $facts['wc_version'] : '',
			'rest_ok'             => array_key_exists( 'rest_ok', $facts ) && is_bool( $facts['rest_ok'] ) ? $facts['rest_ok'] : null,
			'permalinks'          => isset( $facts['permalinks'] ) && 'plain' === $facts['permalinks'] ? 'plain' : 'pretty',
			'endpoint_configured' => ! array_key_exists( 'endpoint_configured', $facts ) || (bool) $facts['endpoint_configured'],
			'license_state'       => isset( $facts['license_state'] ) && '' !== $facts['license_state'] ? (string) $facts['license_state'] : 'license_required',
			'has_binding'         => ! empty( $facts['has_binding'] ),
			'connect_pending'     => isset( $facts['connect_pending'] ) && in_array( $facts['connect_pending'], array( 'setup', 'payment' ), true ) ? $facts['connect_pending'] : '',
			'registration'        => isset( $facts['registration'] ) ? (string) $facts['registration'] : '',
			'has_store_id'        => ! empty( $facts['has_store_id'] ),
			'store_refusal'       => isset( $facts['store_refusal'] ) && in_array( $facts['store_refusal'], self::refusal_codes(), true ) ? $facts['store_refusal'] : '',
			'suspension_cause'    => isset( $facts['suspension_cause'] ) && in_array( $facts['suspension_cause'], array( 'plan', 'stores' ), true ) ? $facts['suspension_cause'] : '',
			'connect_age'         => isset( $facts['connect_age'] ) && is_numeric( $facts['connect_age'] ) ? max( 0, (int) $facts['connect_age'] ) : null,
			'plan_pending_age'    => isset( $facts['plan_pending_age'] ) && is_numeric( $facts['plan_pending_age'] ) ? max( 0, (int) $facts['plan_pending_age'] ) : null,
			'other_copies'        => isset( $facts['other_copies'] ) && is_numeric( $facts['other_copies'] ) ? max( 0, (int) $facts['other_copies'] ) : 0,
			'update_version'      => isset( $facts['update_version'] ) && is_string( $facts['update_version'] ) && 1 === preg_match( '/^\d+(\.\d+){1,3}([.-][0-9A-Za-z.-]+)?$/', $facts['update_version'] ) ? $facts['update_version'] : '',
			'sync'                => array(
				'local_synced'  => ! empty( $sync['local_synced'] ),
				'local_count'   => isset( $sync['local_count'] ) ? max( 0, (int) $sync['local_count'] ) : 0,
				'catalog_state' => isset( $sync['catalog_state'] ) ? (string) $sync['catalog_state'] : 'idle',
				'last_error'    => isset( $sync['last_error'] ) ? (string) $sync['last_error'] : '',
				'recommendable' => isset( $sync['recommendable'] ) ? max( 0, (int) $sync['recommendable'] ) : 2,
			),
			'backfill'            => array(
				'choice'    => isset( $backfill['choice'] ) ? (string) $backfill['choice'] : 'undecided',
				'status'    => isset( $backfill['status'] ) ? (string) $backfill['status'] : 'idle',
				'completed' => ! empty( $backfill['completed'] ),
			),
			'widget'              => array(
				'options_saved' => ! empty( $widget['options_saved'] ),
				'verified'      => ! empty( $widget['verified'] ),
				'stuck'         => ! empty( $widget['stuck'] ),
				'render'        => isset( $widget['render'] ) && in_array( $widget['render'], array( 'rendered', 'not_found', 'could_not_check' ), true ) ? $widget['render'] : '',
				'render_reason' => isset( $widget['render_reason'] ) && is_string( $widget['render_reason'] ) ? $widget['render_reason'] : '',
				'render_at'     => isset( $widget['render_at'] ) ? max( 0, (int) $widget['render_at'] ) : 0,
			),
			'live'                => array(
				'shopper_seen_at' => isset( $live['shopper_seen_at'] ) ? max( 0, (int) $live['shopper_seen_at'] ) : 0,
			),
			'backend'             => array_merge(
				array(
					'answered'        => false,
					'reason'          => 'skipped',
					'connected'       => null,
					'products_synced' => null,
					'orders_imported' => null,
					'recs_ready'      => null,
					'recs_visible'    => null,
				),
				$backend
			),
		);
	}

	private static function step( $key, $status, $code = '', $basis = 'none', array $detail = array(), $blocked_by = '' ) {
		return array(
			'key'        => $key,
			'status'     => $status,
			'code'       => $code,
			'basis'      => $basis,
			'detail'     => $detail,
			'optional'   => self::is_optional_step( $key ),
			'warnings'   => array(),
			'blocked_by' => $blocked_by,
		);
	}

	/** The Backend refusals (HTTP 409) of a store binding that have their own guidance; each is also its wizard failure code. */
	public static function refusal_codes() {
		return array( 'store_allowance_exceeded', 'origin_in_use' );
	}

	/**
	 * The lifecycle code for a license state that has lost (or never fully had) an effective entitlement, or ''.
	 */
	public static function lifecycle_for( $license_state, $has_binding ) {
		if ( ! $has_binding ) {
			return '';
		}
		$map = array(
			'expired'            => 'entitlement_expired',
			'suspended'          => 'entitlement_suspended',
			'revoked'            => 'entitlement_revoked',
			'activation_removed' => 'activation_removed',
			'backend_pending'    => 'backend_pending',
			'unknown'            => 'entitlement_unknown',
			'invalid_license'    => 'invalid_license',
		);
		return isset( $map[ $license_state ] ) ? $map[ $license_state ] : '';
	}

	/**
	 * @return array {
	 *   steps      array<string,array>  keyed by step key, in order
	 *   current    string               the step the merchant should look at ('' when everything required is done)
	 *   complete   bool                 connect, sync, widget and live are all done
	 *   lifecycle  string               a lifecycle failure code, or ''
	 *   backend    array                the normalised Backend answer
	 *   backend_unconfirmed bool        the store is connected but the Backend did not answer: every "done" is local only
	 * }
	 */
	public static function derive( array $raw_facts ) {
		$f     = self::normalize_facts( $raw_facts );
		$b     = $f['backend'];
		$steps = array();

		// 1. Download. The wizard runs inside the installed plugin, so the plugin is by definition downloaded; the
		// version is the verified fact.
		$steps[ self::STEP_DOWNLOAD ] = self::step( self::STEP_DOWNLOAD, self::ST_DONE, '', 'local', array( 'version' => $f['plugin_version'] ) );
		// P41: another installed copy, or a newer version WordPress already knows about. Information for the merchant; neither changes a status.
		if ( $f['other_copies'] > 0 ) {
			$steps[ self::STEP_DOWNLOAD ]['warnings'][] = 'duplicate_copy';
		}
		if ( '' !== $f['update_version'] && ( '' === $f['plugin_version'] || version_compare( $f['update_version'], $f['plugin_version'], '>' ) ) ) {
			$steps[ self::STEP_DOWNLOAD ]['warnings'][]               = 'update_available';
			$steps[ self::STEP_DOWNLOAD ]['detail']['update_version'] = $f['update_version'];
		}

		// 2. Install / activate: WooCommerce present and new enough, and the REST API not blocked.
		if ( 'missing' === $f['wc_status'] ) {
			$install = self::step( self::STEP_INSTALL, self::ST_ATTENTION, 'woocommerce_missing', 'local' );
		} elseif ( 'old' === $f['wc_status'] ) {
			$install = self::step( self::STEP_INSTALL, self::ST_ATTENTION, 'woocommerce_old', 'local', array( 'version' => $f['wc_version'], 'minimum' => self::WC_MIN ) );
		} elseif ( false === $f['rest_ok'] ) {
			$install = self::step( self::STEP_INSTALL, self::ST_ATTENTION, 'rest_blocked', 'local' );
		} elseif ( true !== $f['rest_ok'] && 'plain' === $f['permalinks'] ) {
			// Plain permalinks are only a fault if the REST API does not answer: unproven here, so say so.
			$install = self::step( self::STEP_INSTALL, self::ST_ATTENTION, 'permalinks_plain', 'local' );
		} else {
			$install = self::step( self::STEP_INSTALL, self::ST_DONE, '', 'local', array( 'rest_checked' => true === $f['rest_ok'], 'version' => $f['wc_version'] ) );
			if ( 'plain' === $f['permalinks'] ) {
				$install['warnings'][] = 'permalinks_plain';
			}
		}
		$steps[ self::STEP_INSTALL ] = $install;
		$install_done                = self::ST_DONE === $install['status'];

		// 3. Connect / pair.
		$lic        = $f['license_state'];
		$lifecycle  = self::lifecycle_for( $lic, $f['has_binding'] );
		// P37 (e2e finding D1): while the plan is still unconfirmed, a recorded definitive refusal of this store's
		// binding (store limit used up, address bound elsewhere) is the truth; "wait a minute or two" is not.
		// It has no effect once the plan is active or has any other lifecycle verdict.
		if ( 'backend_pending' === $lifecycle && '' !== $f['store_refusal'] ) {
			$lifecycle = $f['store_refusal'];
		}
		// P41 E2E F2: registered with the Backend, holding a binding, and still without a confirmed plan after the wait: say so (a refusal above keeps precedence).
		if ( 'backend_pending' === $lifecycle && $f['has_store_id'] && 'registered' === $f['registration'] && null !== $f['plan_pending_age'] && $f['plan_pending_age'] > self::PLAN_CONFIRM_SECONDS ) {
			$lifecycle = 'connection_unconfirmed';
		}
		// P37 (e2e2 finding P1): the Backend's `suspended` has two causes. The Control Plane tells them apart (suspension_cause); without
		// its answer the generic code stays, and its copy is true for both. No effect in any other state.
		if ( 'entitlement_suspended' === $lifecycle ) {
			if ( 'plan' === $f['suspension_cause'] ) {
				$lifecycle = 'plan_suspended';
			} elseif ( 'stores' === $f['suspension_cause'] ) {
				$lifecycle = 'store_limit_suspended';
			}
		}
		$connect    = null;
		if ( ! $install_done ) {
			$connect = self::step( self::STEP_CONNECT, self::ST_UPCOMING, '', 'none', array(), self::STEP_INSTALL );
		} elseif ( ! $f['endpoint_configured'] ) {
			$connect = self::step( self::STEP_CONNECT, self::ST_ATTENTION, 'endpoint_not_configured', 'local' );
		} elseif ( 'active' === $lic ) {
			$reg = $f['registration'];
			if ( 'registered' === $reg && $f['has_store_id'] ) {
				if ( false === $b['connected'] ) {
					$connect = self::step( self::STEP_CONNECT, self::ST_ATTENTION, 'connection_not_confirmed', 'backend' );
				} else {
					$connect = self::step( self::STEP_CONNECT, self::ST_DONE, '', true === $b['connected'] ? 'backend' : ( $b['answered'] ? 'local' : 'local_unconfirmed' ) );
				}
			} elseif ( 'site_mismatch' === $reg ) {
				$connect = self::step( self::STEP_CONNECT, self::ST_ATTENTION, 'origin_mismatch', 'local' );
			} elseif ( 'protocol_incompatible' === $reg ) {
				$connect = self::step( self::STEP_CONNECT, self::ST_ATTENTION, 'protocol_update_required', 'local' );
			} elseif ( 'failed' === $reg ) {
				$connect = self::step( self::STEP_CONNECT, self::ST_ATTENTION, 'unreachable' === $b['reason'] ? 'endpoint_unreachable' : 'registration_failed', 'local' );
			} else {
				$connect = self::step( self::STEP_CONNECT, self::ST_WAITING, 'registering', 'local' );
			}
		} elseif ( 'origin_mismatch' === $lic ) {
			$connect = self::step( self::STEP_CONNECT, self::ST_ATTENTION, 'origin_mismatch', 'local' );
		} elseif ( 'activation_limit_reached' === $lic ) {
			$connect = self::step( self::STEP_CONNECT, self::ST_ATTENTION, 'activation_limit_reached', 'local' );
		} elseif ( '' !== $lifecycle ) {
			$status  = ( 'backend_pending' === $lic && 'backend_pending' === $lifecycle ) ? self::ST_WAITING : self::ST_ATTENTION;
			$connect = self::step( self::STEP_CONNECT, $status, $lifecycle, 'local' );
		} elseif ( 'payment' === $f['connect_pending'] ) {
			$connect = self::step( self::STEP_CONNECT, self::ST_WAITING, 'payment_pending', 'local' );
		} elseif ( 'setup' === $f['connect_pending'] && null !== $f['connect_age'] && $f['connect_age'] > self::CONNECT_HOLD_SECONDS ) {
			// P41: older than the Control Plane's hold of an approved result. The merchant's next action is a fresh start, said plainly.
			$connect = self::step( self::STEP_CONNECT, self::ST_CURRENT, 'connect_expired', 'local', array( 'age' => $f['connect_age'] ) );
		} elseif ( 'setup' === $f['connect_pending'] ) {
			$connect = self::step( self::STEP_CONNECT, self::ST_WAITING, 'connect_in_progress', 'local' );
		} else {
			$connect = self::step( self::STEP_CONNECT, self::ST_CURRENT, '', 'none' );
		}
		$steps[ self::STEP_CONNECT ] = $connect;
		$connect_done                = self::ST_DONE === $connect['status'];

		// 4. Sync the catalogue.
		$s  = $f['sync'];
		$cs = $s['catalog_state'];
		if ( ! $connect_done ) {
			$sync = self::step( self::STEP_SYNC, self::ST_UPCOMING, '', 'none', array(), self::STEP_CONNECT );
		} elseif ( $s['local_synced'] ) {
			if ( $b['answered'] && false === $b['products_synced'] ) {
				$sync = self::step( self::STEP_SYNC, self::ST_WAITING, 'sync_unconfirmed', 'backend', array( 'count' => $s['local_count'] ) );
			} else {
				$basis = true === $b['products_synced'] ? 'backend' : ( $b['answered'] ? 'local' : 'local_unconfirmed' );
				$sync  = self::step( self::STEP_SYNC, self::ST_DONE, '', $basis, array( 'count' => $s['local_count'] ) );
			}
		} elseif ( $b['answered'] && true === $b['products_synced'] ) {
			// An existing store reconnecting (or a re-install of the same store): the Backend already holds the catalogue.
			$sync = self::step( self::STEP_SYNC, self::ST_DONE, '', 'backend', array( 'count' => 0, 'reinstall' => true ) );
		} elseif ( 'syncing' === $cs ) {
			$sync = self::step( self::STEP_SYNC, self::ST_WAITING, 'syncing', 'local' );
		} elseif ( 'empty' === $cs ) {
			$sync = self::step( self::STEP_SYNC, self::ST_WAITING, 'sync_empty', 'local' );
		} elseif ( 'needs_attention' === $cs ) {
			$sync = self::step( self::STEP_SYNC, self::ST_ATTENTION, 'sync_needs_attention', 'local', array( 'last_error' => $s['last_error'] ) );
		} else {
			$sync = self::step( self::STEP_SYNC, self::ST_CURRENT, '', 'none', array( 'last_error' => $s['last_error'] ) );
		}
		$steps[ self::STEP_SYNC ] = $sync;
		$sync_done                = self::ST_DONE === $sync['status'];

		// 5. Optional order-history import: only ever offered, never started for the merchant.
		$bf = $f['backfill'];
		if ( ! $sync_done ) {
			$orders = self::step( self::STEP_ORDERS, self::ST_UPCOMING, '', 'none', array(), $connect_done ? self::STEP_SYNC : self::STEP_CONNECT );
		} elseif ( true === $b['orders_imported'] || 'completed' === $bf['status'] || $bf['completed'] ) {
			$orders = self::step( self::STEP_ORDERS, self::ST_DONE, '', true === $b['orders_imported'] ? 'backend' : ( $b['answered'] ? 'local' : 'local_unconfirmed' ) );
		} elseif ( 'running' === $bf['status'] ) {
			$orders = self::step( self::STEP_ORDERS, self::ST_WAITING, 'import_running', 'local' );
		} elseif ( 'failed' === $bf['status'] ) {
			$orders = self::step( self::STEP_ORDERS, self::ST_ATTENTION, 'import_failed', 'local' );
		} elseif ( 'declined' === $bf['choice'] ) {
			$orders = self::step( self::STEP_ORDERS, self::ST_SKIPPED, '', 'local' );
		} else {
			$orders = self::step( self::STEP_ORDERS, self::ST_OPTIONAL, '', 'none', array( 'opted_in' => 'opted_in' === $bf['choice'] ) );
		}
		$steps[ self::STEP_ORDERS ] = $orders;

		// 6. Widget configuration. Saved settings are a stored fact; the probe is the plugin's own technical
		// verification (or a real shopper having been served, which proves the widget is live). P41: a loopback fetch of a
		// product page adds what the in-process check cannot see: whether the widget is really in the page. "Rendering on your
		// product pages" needs that fetch, or a recorded visit; a fetch that could not be made is never a pass.
		$w            = $f['widget'];
		$seen         = $f['live']['shopper_seen_at'] > 0;
		$visible_back = is_int( $b['recs_visible'] ) && $b['recs_visible'] > 0;
		$verified     = $w['verified'] || $seen || $visible_back;
		// A recorded visit is the store's own server-side record (any ordinary browser visit that was served recommendations: it cannot tell a shopper from another kind of
		// visitor), so it is evidence, but never against a page check that found the widget NOT in the page. The Backend's recs_visible (a consent-based impression) outweighs that too.
		$render_bad   = 'not_found' === $w['render'] && ! $visible_back;
		$evidence     = 'rendered' === $w['render'] || $visible_back || ( $seen && 'not_found' !== $w['render'] );
		$wdetail      = array( 'render' => $w['render'], 'render_reason' => $w['render_reason'], 'render_at' => $w['render_at'] );
		if ( ! $sync_done ) {
			$widget = self::step( self::STEP_WIDGET, self::ST_UPCOMING, '', 'none', array(), $connect_done ? self::STEP_SYNC : self::STEP_CONNECT );
		} elseif ( $verified && ( $w['options_saved'] || $seen || $visible_back ) ) {
			if ( $render_bad ) {
				$widget = self::step( self::STEP_WIDGET, self::ST_ATTENTION, 'widget_not_found_on_page', 'local', array_merge( $wdetail, array( 'customised' => $w['options_saved'] ) ) );
			} elseif ( $evidence ) {
				$widget = self::step( self::STEP_WIDGET, self::ST_DONE, '', 'local', array_merge( $wdetail, array( 'customised' => $w['options_saved'] ) ) );
			} else {
				// Technically ready is not yet "rendering on a product page": the step waits for the page check (or a visit), and the headline count does not include it.
				$widget = self::step( self::STEP_WIDGET, self::ST_WAITING, 'could_not_check' === $w['render'] ? 'widget_render_unchecked' : 'widget_render_pending', 'local', array_merge( $wdetail, array( 'customised' => $w['options_saved'] ) ) );
			}
		} elseif ( $w['options_saved'] && ! $verified ) {
			$widget = self::step( self::STEP_WIDGET, $w['stuck'] ? self::ST_ATTENTION : self::ST_WAITING, $w['stuck'] ? 'widget_not_verified' : 'widget_verifying', 'local', $wdetail );
		} else {
			// Not saved yet: the merchant reviews the settings and saves them (defaults are fine, but saving is the explicit choice).
			$widget = self::step( self::STEP_WIDGET, self::ST_CURRENT, '', 'none', array_merge( $wdetail, array( 'verified' => $verified ) ) );
		}
		$steps[ self::STEP_WIDGET ] = $widget;
		$widget_done                = self::ST_DONE === $widget['status'];

		// 7. Confirm recommendations are live. A Backend answer never unlocks a step whose prerequisite is not done.
		if ( $connect_done && $visible_back ) {
			$live = self::step( self::STEP_LIVE, self::ST_DONE, '', 'backend', array( 'first_seen_at' => (int) $b['recs_visible'] ) );
		} elseif ( ! $sync_done ) {
			$live = self::step( self::STEP_LIVE, self::ST_UPCOMING, '', 'none', array(), $connect_done ? self::STEP_SYNC : self::STEP_CONNECT );
		} elseif ( ! $widget_done ) {
			$live = self::step( self::STEP_LIVE, self::ST_UPCOMING, '', 'none', array(), self::STEP_WIDGET );
		} elseif ( $seen ) {
			// P41: the store's own server-side record that its recommendations were delivered to a shopper's browser. It needs no analytics
			// consent (a store without a WP Consent API plugin never sends impressions, so the Backend's recs_visible can never arrive there),
			// so it is evidence in its own right whether or not the Backend answered. The Backend's own timestamp, when present, wins above.
			$live = self::step( self::STEP_LIVE, self::ST_DONE, '', $b['answered'] ? 'local' : 'local_unconfirmed', array( 'first_seen_at' => $f['live']['shopper_seen_at'], 'evidence' => 'store_record' ) );
		} elseif ( $b['answered'] ) {
			if ( true === $b['recs_ready'] ) {
				$live = self::step( self::STEP_LIVE, self::ST_WAITING, 'awaiting_first_view', 'backend', array( 'served_locally' => false ) );
			} elseif ( $f['sync']['recommendable'] < 2 ) {
				$live = self::step( self::STEP_LIVE, self::ST_ATTENTION, 'catalog_too_small', 'backend' );
			} else {
				$live = self::step( self::STEP_LIVE, self::ST_WAITING, 'recs_not_ready', 'backend' );
			}
		} elseif ( $f['sync']['recommendable'] < 2 ) {
			$live = self::step( self::STEP_LIVE, self::ST_ATTENTION, 'catalog_too_small', 'local_unconfirmed' );
		} else {
			$live = self::step( self::STEP_LIVE, self::ST_WAITING, 'awaiting_first_view', 'local_unconfirmed' );
		}
		$steps[ self::STEP_LIVE ] = $live;

		$current = '';
		foreach ( self::step_keys() as $key ) {
			if ( in_array( $steps[ $key ]['status'], array( self::ST_CURRENT, self::ST_WAITING, self::ST_ATTENTION ), true ) && ! self::is_optional_step( $key ) ) {
				$current = $key;
				break;
			}
		}
		// An optional step that needs attention (a failed import) is surfaced only when nothing required is pending.
		if ( '' === $current && self::ST_ATTENTION === $steps[ self::STEP_ORDERS ]['status'] ) {
			$current = self::STEP_ORDERS;
		}

		$complete = true;
		foreach ( self::step_keys() as $key ) {
			if ( ! self::is_optional_step( $key ) && self::ST_DONE !== $steps[ $key ]['status'] ) {
				$complete = false;
			}
		}

		return array(
			'steps'               => $steps,
			'current'             => $current,
			'complete'            => $complete,
			'lifecycle'           => $lifecycle,
			'backend'             => $b,
			'backend_unconfirmed' => $connect_done && ! $b['answered'],
		);
	}

	/**
	 * Which step the merchant should see opened. The stored cursor is only a hint: it is honoured when it names
	 * a real step that is not AHEAD of the first step still needing the merchant (a cursor can revisit a finished
	 * step, never skip past an unfinished one), and ignored otherwise.
	 *
	 * @param string $current The derived current step ('' when everything is done).
	 * @param string $cursor  The stored hint (untrusted).
	 */
	public static function focus_step( array $model, $cursor ) {
		$keys    = self::step_keys();
		$current = $model['current'];
		if ( ! is_string( $cursor ) || ! in_array( $cursor, $keys, true ) ) {
			return '' === $current ? self::STEP_LIVE : $current;
		}
		if ( '' === $current ) {
			return $cursor;
		}
		return array_search( $cursor, $keys, true ) <= array_search( $current, $keys, true ) ? $cursor : $current;
	}

	/**
	 * Whether a set of recommended products is backed by REAL co-purchases, the only thing that allows the
	 * "bought together" wording. This is the PHP counterpart of allCoPurchaseBacked() in assets/js/widget.js and
	 * is kept equal to it by tests/run_setup_wizard_tests.php (the same vectors run through both): every product
	 * must carry a co-purchase source ('fbt' from the legacy engine, 'fbt_high_confidence' from the v2 history
	 * provider); a missing or any other source (category_fallback, merchant_pin, ...) is not evidence.
	 *
	 * @param array $items Items with a `recommendation_source`.
	 */
	public static function co_purchase_backed( $items ) {
		if ( ! is_array( $items ) || empty( $items ) ) {
			return false;
		}
		foreach ( $items as $item ) {
			$src = is_array( $item ) && isset( $item['recommendation_source'] ) ? $item['recommendation_source'] : null;
			if ( 'fbt' !== $src && 'fbt_high_confidence' !== $src ) {
				return false;
			}
		}
		return true;
	}
}
