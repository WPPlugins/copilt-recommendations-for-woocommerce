<?php
/**
 * Widget loopback check: does a real product page of THIS store carry the recommendation widget?
 *
 * AICC_Onboarding::maybe_run_technical_verification() proves, inside one PHP process, that the widget attaches to WooCommerce, builds its
 * markup and gets an answer from the recommendation pipeline. That is "technically ready". It cannot see a theme that replaces the product
 * template, a cached copy of the page, or a security plugin that strips markup. This class closes that gap the only way it can be closed from
 * the server: it opens a published product page of the store over HTTP, like a visitor, and looks for the widget's container.
 *
 * Rules (each one is tested):
 *   - same origin only: the page address must be on the store's own host and port; a redirect is followed by hand, at most three times, and only
 *     to the same host and port (anything else is "could not check: redirected away");
 *   - no cookies and no credentials are sent, whatever the current admin session holds; the response size is capped; the timeout is short;
 *   - nothing from the page is stored: only the verdict, a reason code, a status code and the time;
 *   - the verdict has THREE values and an unproven check is never a pass:
 *       rendered_on_product_page   the widget's container was found in the page's HTML
 *       not_found                  a product page of this store was received and has no widget in it
 *       could_not_check            the page could not be fetched or did not look like a product page (see the reason code)
 *   - nothing here touches the storefront: it runs from wp-admin AJAX only.
 *
 */

defined( 'ABSPATH' ) || exit;

class AICC_Widget_Loopback {

	const OPTION = 'aicc_wizard_render_check';

	const RENDERED        = 'rendered_on_product_page';
	const NOT_FOUND       = 'not_found';
	const COULD_NOT_CHECK = 'could_not_check';

	const TIMEOUT       = 5;           // seconds per request
	const MAX_BYTES     = 786432;      // 768 KiB of HTML is read, no more
	const MAX_PAGES     = 3;           // product pages tried (newest first)
	const MAX_REDIRECTS = 3;
	const BUDGET        = 14;          // seconds in all, enforced before EVERY request (a page, a redirect hop): it is a wall-clock deadline, not a per-page allowance
	const MIN_SLICE     = 0.5;         // a request is not started with less than this left
	const FRESH_FOR     = DAY_IN_SECONDS;

	/** The widget container server-rendered by AICC_Widget::render_widget_markup() (data-aicc-surface="product"). */
	const MARKER_PATTERN = '/<[a-z][^>]*\bclass\s*=\s*"[^"]*\baicc-fbt-wrap\b[^"]*"[^>]*\bdata-aicc-surface\s*=\s*"product"|<[a-z][^>]*\bdata-aicc-surface\s*=\s*"product"[^>]*\bclass\s*=\s*"[^"]*\baicc-fbt-wrap\b/i';

	/** @return string[] The reason codes a could_not_check verdict can carry. */
	public static function reasons() {
		return array( 'coming_soon', 'no_product', 'loopback_failed', 'timed_out', 'http_error', 'redirected_away', 'not_a_product_page', 'not_html', 'too_large' );
	}

	// -------------------------------------------------------------------------
	// Stored verdict
	// -------------------------------------------------------------------------

	/** @return array|null { result, reason, status, pages, at } or null when never checked. */
	public static function stored() {
		$v = get_option( self::OPTION, null );
		if ( ! is_array( $v ) || ! isset( $v['result'], $v['at'] ) || ! in_array( $v['result'], array( self::RENDERED, self::NOT_FOUND, self::COULD_NOT_CHECK ), true ) ) {
			return null;
		}
		return array(
			'result' => (string) $v['result'],
			'reason' => isset( $v['reason'] ) ? (string) $v['reason'] : '',
			'status' => isset( $v['status'] ) ? (int) $v['status'] : 0,
			'pages'  => isset( $v['pages'] ) ? (int) $v['pages'] : 0,
			'at'     => (int) $v['at'],
		);
	}

	/** The stored verdict while it is recent enough to be believed (a day), else null. */
	public static function fresh() {
		$v = self::stored();
		return ( null !== $v && ( time() - $v['at'] ) < self::FRESH_FOR && $v['at'] <= time() + 300 ) ? $v : null;
	}

	/** The verdict in the step model's vocabulary ('' | rendered | not_found | could_not_check) with its reason and time. */
	public static function model_fact() {
		$v = self::fresh();
		if ( null === $v ) {
			return array( 'render' => '', 'render_reason' => '', 'render_at' => 0 );
		}
		$map = array( self::RENDERED => 'rendered', self::NOT_FOUND => 'not_found', self::COULD_NOT_CHECK => 'could_not_check' );
		return array( 'render' => $map[ $v['result'] ], 'render_reason' => $v['reason'], 'render_at' => $v['at'] );
	}

	// -------------------------------------------------------------------------
	// The check
	// -------------------------------------------------------------------------

	/** Runs the check, stores the verdict and returns it. */
	public static function check( $budget = self::BUDGET ) {
		$verdict = self::run( (float) $budget );
		$record  = array(
			'result' => $verdict['result'],
			'reason' => $verdict['reason'],
			'status' => (int) $verdict['status'],
			'pages'  => (int) $verdict['pages'],
			'at'     => time(),
		);
		update_option( self::OPTION, $record, false );
		return $record;
	}

	/** Newest published, public (not password protected) product pages of this store. */
	public static function candidates( $limit = self::MAX_PAGES ) {
		$ids = get_posts( array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => 12,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'fields'         => 'ids',
		) );
		$urls = array();
		foreach ( (array) $ids as $id ) {
			if ( post_password_required( $id ) ) {
				continue;
			}
			$url = get_permalink( $id );
			if ( is_string( $url ) && '' !== $url && self::same_origin( $url ) ) {
				$urls[] = $url;
			}
			if ( count( $urls ) >= $limit ) {
				break;
			}
		}
		return $urls;
	}

	private static function run( $budget = self::BUDGET ) {
		$out = array( 'result' => self::COULD_NOT_CHECK, 'reason' => '', 'status' => 0, 'pages' => 0 );
		// A WooCommerce "coming soon" store shows visitors (and this check) a holding page: there is nothing to look for, and that is not a fault of the widget.
		if ( 'yes' === get_option( 'woocommerce_coming_soon', 'no' ) ) {
			$out['reason'] = 'coming_soon';
			return $out;
		}
		$urls = self::candidates();
		if ( empty( $urls ) ) {
			$out['reason'] = 'no_product';
			return $out;
		}
		$deadline   = microtime( true ) + $budget;
		$first_fail = '';
		$first_stat = 0;
		$not_found  = false;
		$status_nf  = 0;
		foreach ( $urls as $url ) {
			if ( ( $deadline - microtime( true ) ) < self::MIN_SLICE ) {
				if ( '' === $first_fail && ! $not_found ) {
					$first_fail = 'timed_out';
				}
				break;
			}
			$out['pages']++;
			$page = self::fetch( $url, $deadline );
			if ( ! $page['ok'] ) {
				if ( '' === $first_fail ) {
					$first_fail = $page['reason'];
					$first_stat = $page['status'];
				}
				continue;
			}
			$kind = self::classify( $page['body'], $page['truncated'] );
			if ( 'rendered' === $kind ) {
				$out['result'] = self::RENDERED;
				$out['reason'] = '';
				$out['status'] = $page['status'];
				return $out;
			}
			if ( 'not_found' === $kind ) {
				$not_found = true;
				$status_nf = $page['status'];
				continue;
			}
			if ( '' === $first_fail ) {
				$first_fail = $kind; // not_a_product_page | too_large | not_html
				$first_stat = $page['status'];
			}
		}
		if ( $not_found ) {
			$out['result'] = self::NOT_FOUND;
			$out['reason'] = '';
			$out['status'] = $status_nf;
			return $out;
		}
		$out['reason'] = in_array( $first_fail, self::reasons(), true ) ? $first_fail : 'loopback_failed';
		$out['status'] = $first_stat;
		return $out;
	}

	// -------------------------------------------------------------------------
	// HTTP: same origin, no cookies, capped, redirects by hand
	// -------------------------------------------------------------------------

	/** Host and effective port of a URL, lower-cased, or null. */
	private static function origin_of( $url ) {
		$p = wp_parse_url( (string) $url );
		if ( ! is_array( $p ) || empty( $p['host'] ) || empty( $p['scheme'] ) || ! in_array( strtolower( $p['scheme'] ), array( 'http', 'https' ), true ) ) {
			return null;
		}
		$port = isset( $p['port'] ) ? (int) $p['port'] : ( 'https' === strtolower( $p['scheme'] ) ? 443 : 80 );
		return strtolower( $p['host'] ) . ':' . $port;
	}

	/**
	 * True when the URL is on this store's own host and port. The scheme may differ between http and https (a store that forces https answers its
	 * http address with a redirect), the host and the port may not.
	 */
	public static function same_origin( $url ) {
		// What a URL parser reads as the host is not always what an HTTP client connects to: a backslash, whitespace or a control character anywhere, or userinfo ("user@"),
		// is refused outright (a target such as "evil-host, backslash, at sign, shop-host" parses as the shop's host in one and as the other host in another).
		if ( ! is_string( $url ) || 1 === preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || 1 === preg_match( '#^[a-z][a-z0-9+.-]*://[^/?\#]*@#i', $url ) ) {
			return false;
		}
		$a = self::origin_of( $url );
		$b = self::origin_of( home_url( '/' ) );
		if ( null === $a || null === $b ) {
			return false;
		}
		if ( $a === $b ) {
			return true;
		}
		// http <-> https on the standard ports: the same host.
		$ha = explode( ':', $a );
		$hb = explode( ':', $b );
		return $ha[0] === $hb[0] && in_array( (int) $ha[1], array( 80, 443 ), true ) && in_array( (int) $hb[1], array( 80, 443 ), true );
	}

	/** The absolute URL for a Location value, rebuilt from parsed parts (scheme, host, port, path, query) rather than used as the raw string; '' when it is not acceptable. */
	public static function next_url( $current, $location ) {
		$location = (string) $location;
		if ( '' === $location || 1 === preg_match( '/[\x00-\x20\x7f\\\\]/', $location ) || false !== strpos( $location, '@' ) ) {
			return '';
		}
		$cur = wp_parse_url( $current );
		if ( ! is_array( $cur ) || empty( $cur['scheme'] ) || empty( $cur['host'] ) ) {
			return '';
		}
		if ( 0 === strpos( $location, '//' ) ) {
			$loc = wp_parse_url( $cur['scheme'] . ':' . $location );
		} elseif ( '/' === substr( $location, 0, 1 ) ) {
			$loc = wp_parse_url( $location );
			if ( is_array( $loc ) ) {
				$loc['scheme'] = $cur['scheme'];
				$loc['host']   = $cur['host'];
				if ( isset( $cur['port'] ) ) { $loc['port'] = $cur['port']; }
			}
		} elseif ( 1 === preg_match( '#^https?://#i', $location ) ) {
			$loc = wp_parse_url( $location );
		} else {
			return '';
		}
		if ( ! is_array( $loc ) || empty( $loc['scheme'] ) || empty( $loc['host'] ) || ! in_array( strtolower( $loc['scheme'] ), array( 'http', 'https' ), true ) || isset( $loc['user'] ) || isset( $loc['pass'] ) ) {
			return '';
		}
		$path = isset( $loc['path'] ) ? $loc['path'] : '/';
		if ( '' === $path || '/' !== $path[0] ) {
			$path = '/' . $path;
		}
		$url = strtolower( $loc['scheme'] ) . '://' . $loc['host'] . ( isset( $loc['port'] ) ? ':' . (int) $loc['port'] : '' ) . $path . ( isset( $loc['query'] ) && '' !== $loc['query'] ? '?' . $loc['query'] : '' );
		return self::same_origin( $url ) ? $url : '';
	}

	/**
	 * @param string $url      A same-origin page address.
	 * @param float  $deadline microtime() by which everything (every hop) must be finished; a request is not started without MIN_SLICE seconds left, and its timeout is what is left.
	 * @return array { ok bool, reason string, status int, body string, truncated bool }
	 */
	public static function fetch( $url, $deadline = null ) {
		$res = array( 'ok' => false, 'reason' => 'loopback_failed', 'status' => 0, 'body' => '', 'truncated' => false );
		if ( null === $deadline ) {
			$deadline = microtime( true ) + self::BUDGET;
		}
		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			if ( ! self::same_origin( $url ) ) {
				$res['reason'] = 'redirected_away';
				return $res;
			}
			$left = $deadline - microtime( true );
			if ( $left < self::MIN_SLICE ) {
				$res['reason'] = 'timed_out';
				return $res;
			}
			$response = wp_remote_get( $url, array(
				'timeout'             => min( (float) self::TIMEOUT, $left ),
				'redirection'         => 0,          // followed by hand below, same origin only
				'cookies'             => array(),    // none: this is a visitor with nothing, never the administrator's session
				'headers'             => array( 'Accept' => 'text/html,application/xhtml+xml' ),
				'user-agent'          => 'AICC-Setup-Check/' . ( defined( 'AICC_VERSION' ) ? AICC_VERSION : '1' ),
				'limit_response_size' => self::MAX_BYTES,
				'reject_unsafe_urls'  => false,
			) );
			if ( is_wp_error( $response ) ) {
				$res['reason'] = ( $deadline - microtime( true ) ) < self::MIN_SLICE ? 'timed_out' : 'loopback_failed';
				return $res;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			$res['status'] = $code;
			if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				$next = self::next_url( $url, (string) wp_remote_retrieve_header( $response, 'location' ) );
				if ( '' === $next ) {
					$res['reason'] = '' === (string) wp_remote_retrieve_header( $response, 'location' ) ? 'http_error' : 'redirected_away';
					return $res;
				}
				$url = $next;
				continue;
			}
			if ( $code < 200 || $code >= 300 ) {
				$res['reason'] = 'http_error';
				return $res;
			}
			$type = strtolower( (string) wp_remote_retrieve_header( $response, 'content-type' ) );
			if ( '' !== $type && false === strpos( $type, 'html' ) ) {
				$res['reason'] = 'not_html';
				return $res;
			}
			$body = (string) wp_remote_retrieve_body( $response );
			return array( 'ok' => true, 'reason' => '', 'status' => $code, 'body' => $body, 'truncated' => strlen( $body ) >= self::MAX_BYTES );
		}
		$res['reason'] = 'redirected_away'; // too many hops
		return $res;
	}

	// -------------------------------------------------------------------------
	// Reading the page
	// -------------------------------------------------------------------------

	/** Whether the HTML looks like a WooCommerce single product page (not a holding page, a login wall or a security challenge). */
	public static function looks_like_product_page( $html ) {
		return 1 === preg_match( '/<body[^>]*\bclass\s*=\s*"[^"]*\bsingle-product\b/i', $html )
			|| 1 === preg_match( '/\bclass\s*=\s*"[^"]*\btype-product\b/i', $html )
			|| false !== strpos( $html, 'woocommerce-product-gallery' )
			|| 1 === preg_match( '/"@type"\s*:\s*"Product"/', $html );
	}

	/**
	 * @return string rendered | not_found | not_a_product_page | too_large
	 *   rendered           the widget's container is in the page
	 *   not_found          a product page, read completely, with no widget in it
	 *   not_a_product_page the page does not look like a product page: nothing can be said about the widget
	 *   too_large          the page is longer than what is read and the container was not in the part read: nothing can be said
	 */
	public static function classify( $html, $truncated = false ) {
		if ( 1 === preg_match( self::MARKER_PATTERN, (string) $html ) ) {
			return 'rendered';
		}
		if ( $truncated ) {
			return 'too_large';
		}
		return self::looks_like_product_page( (string) $html ) ? 'not_found' : 'not_a_product_page';
	}
}
