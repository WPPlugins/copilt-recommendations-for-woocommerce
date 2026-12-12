<?php
defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for whether AICC may perform visitor-level
 * tracking (the visitor cookie, impression/click events, bundle-add-to-cart
 * attribution, purchase attribution) on this request. Two independent
 * gates, both required:
 *
 *   1. The merchant's own "Enable Tracking" setting (tracking_enabled).
 *   2. The visitor's consent state, read through the generic, canonical
 *      WordPress ecosystem mechanism -- the WP Consent API
 *      (https://wordpress.org/plugins/wp-consent-api/, `wp_has_consent()`/
 *      `wp_get_consent_type()`). AICC never hard-codes Complianz-specific
 *      cookies/selectors; any consent-management plugin that itself
 *      integrates with the WP Consent API (Complianz, CookieYes, Cookiebot,
 *      etc.) works here automatically, with no AICC-side plugin-specific
 *      code.
 *
 * Does NOT gate: recommendation rendering (the FBT widget still shows
 * suggestions -- that's core commerce presentation, not visitor tracking),
 * the Add-to-Cart cart mutation itself (native WooCommerce, must keep
 * working regardless of consent), or AICC_Orders' order-sync (the
 * product/line-item data that powers the recommendation engine for ALL
 * shoppers -- a commerce/catalog data flow tied to processing the order
 * itself, a different legal basis than visitor behavioral tracking, and
 * not itself a visitor-identifying cookie).
 */
class AICC_Consent {

	// AICC's own visitor-level tracking (cookie + impression/click/bundle-
	// attribution/purchase-attribution events) is analytics/attribution,
	// not advertising or cross-site retargeting -- "statistics" is the
	// correct WP Consent API category, not "marketing". It is also not
	// "functional"/"preferences": WooCommerce's own cart/checkout session
	// already works independently of this cookie, so it is not strictly
	// necessary for the site to function.
	const CATEGORY = 'statistics';

	/**
	 * The one call site every tracking-relevant code path should use.
	 * Both conditions required: merchant setting AND visitor consent.
	 */
	public static function tracking_allowed() {
		if ( ! AICC_Settings::shopper_tracking_switch_on() ) {
			return false;
		}
		return self::visitor_consents( self::CATEGORY );
	}

	/**
	 * WordPress.org profile: the shopper's EXPLICIT "allow" for a category, read from the WP Consent API's own cookie ("<prefix>_<category>" = "allow",
	 * the prefix filter is the API's). Under an opt-out consent type wp_has_consent() is true before the shopper has done anything, so it cannot prove
	 * consent; only an affirmative choice recorded by the consent tool can.
	 */
	public static function shopper_explicitly_allowed( $category ) {
		$prefix = (string) apply_filters( 'wp_consent_cookie_prefix', 'wp_consent' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the WP Consent API's own filter.
		$name   = $prefix . '_' . $category;
		if ( ! isset( $_COOKIE[ $name ] ) ) {
			return false;
		}
		return 'allow' === sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) );
	}

	/**
	 * Privacy-safe wrapper around the generic WP Consent API -- deliberately
	 * does NOT blindly trust wp_has_consent()'s own literal return value.
	 *
	 * Read directly from the installed wp-consent-api plugin's own source
	 * (inc/api-functions.php): wp_has_consent() itself returns `true`
	 * (fail-OPEN) whenever wp_get_consent_type() is empty -- i.e. whenever
	 * NO consent-management plugin has registered a real consent type.
	 * That default is reasonable for the API's own general-purpose stance
	 * (most cookies aren't privacy-sensitive), but it is not an acceptable
	 * default for a non-essential visitor-tracking identifier: it would
	 * mean any merchant who installs AICC without ALSO installing a real
	 * consent-management plugin gets full tracking by default, silently.
	 *
	 * This override applies ONLY to that one case (no real consent
	 * framework in control at all). Everywhere a real consent-management
	 * plugin IS registered -- whether the region is opt-in or opt-out --
	 * this defers entirely to the API's own real, generic determination.
	 * AICC never implements its own jurisdiction/legal-geography logic;
	 * it consumes whatever the consent framework already exposes.
	 */
	public static function visitor_consents( $category ) {
		if ( ! function_exists( 'wp_has_consent' ) || ! function_exists( 'wp_get_consent_type' ) ) {
			// No WP Consent API plugin active at all -- privacy-safe default.
			return false;
		}
		if ( '' === wp_get_consent_type() ) {
			// Consent API present, but no consent-management plugin has
			// registered a real consent type (opt-in/opt-out) -- treat as
			// "consent state unknown", not "consent granted".
			return false;
		}
		if ( AICC_Settings::explicit_shopper_optin_required() ) {
			// Strict mode: the API's answer AND an explicit "allow" by the shopper. Opt-out without a choice, opt-in without a choice, and no consent tool all mean no.
			return (bool) wp_has_consent( $category ) && self::shopper_explicitly_allowed( $category );
		}
		return (bool) wp_has_consent( $category );
	}

	/**
	 * Bounded, non-PII status for the diagnostics bundle. Never a
	 * per-visitor consent choice, cookie value, or identifier -- only
	 * whether the integration is present and what the merchant configured.
	 */
	public static function integration_status() {
		return array(
			'consent_api_active' => function_exists( 'wp_has_consent' ),
			'consent_type'       => function_exists( 'wp_get_consent_type' ) ? (string) wp_get_consent_type() : '',
			'tracking_enabled'   => AICC_Settings::get( 'tracking_enabled' ) === '1',
		);
	}

	/**
	 * Pre-cutover merchant-truth patch (independent-review finding, both a
	 * merchant-data-truth reviewer and a privacy reviewer converged on this
	 * independently): SITE-LEVEL "is a real consent-management integration
	 * configured at all" -- deliberately distinct from tracking_allowed()/
	 * visitor_consents() above, which answer "is tracking allowed for THIS
	 * request's visitor" by reading wp_has_consent() (a per-request cookie
	 * check). That per-request check is exactly correct for its own real
	 * call sites (AICC_Visitor/AICC_Tracker/AICC_Widget gating an actual
	 * storefront visitor's own tracking in real time) but is meaningless
	 * when evaluated inside a wp-admin page load: AICC_Visitor::set_cookies()
	 * itself already skips consent evaluation entirely on
	 * is_admin()/wp_doing_ajax()/REST_REQUEST for exactly this reason
	 * (cookies only matter on the storefront). The merchant dashboard was
	 * calling tracking_allowed() anyway, which meant its "is attribution
	 * measurable" status reflected the ADMIN'S OWN wp-admin browser
	 * session's consent cookie -- not the real state of the site's consent
	 * configuration -- and could flip between "measurable"/"not collecting"
	 * moment to moment based on nothing the merchant actually controls.
	 *
	 * This method never calls wp_has_consent() at all, only
	 * wp_get_consent_type() -- a real consent-management plugin registers
	 * this as a fixed, site-wide operating mode (its configured legal
	 * region: opt-in or opt-out), not a per-visitor answer, so it gives the
	 * same result regardless of which browser/session asks, including the
	 * merchant's own. Empty means no real CMP has registered any type at
	 * all (the genuine "no consent tool" misconfiguration); ANY registered
	 * type (opt-in or opt-out) means the site is correctly configured for
	 * consent to be collectible, independent of what any single visitor
	 * (or the merchant's own admin session) happens to have answered.
	 */
	public static function has_configured_consent_integration() {
		if ( ! function_exists( 'wp_get_consent_type' ) ) {
			return false;
		}
		return '' !== (string) wp_get_consent_type();
	}

	/**
	 * Site-level "can tracking/attribution be measured in general right
	 * now" -- the merchant setting AND a real consent integration
	 * configured. Use this for dashboard/status SURFACES (what should a
	 * merchant be told about their site's overall measurability); use
	 * tracking_allowed() for actual per-request TRACKING DECISIONS (should
	 * THIS visitor be tracked right now). Conflating the two is exactly the
	 * bug this method exists to prevent.
	 */
	public static function tracking_configured() {
		if ( AICC_Settings::get( 'tracking_enabled' ) !== '1' ) {
			return false;
		}
		return self::has_configured_consent_integration();
	}

	// -------------------------------------------------------------------------
	// WordPress privacy tools (WordPress.org profile): suggested policy text, and an
	// exporter / eraser for the one kind of personal data the plugin keeps LOCALLY.
	// -------------------------------------------------------------------------

	const ORDER_IDENTIFIER_META = array( '_aicc_visitor_id', '_aicc_session_id' );

	public static function register_privacy_hooks() {
		// P47: both editions send the same order facts and gate shopper statistics the same way, so both register the policy text, the exporter and the eraser.
		add_action( 'admin_init', array( __CLASS__, 'add_privacy_policy_content' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/** Stable anchor of the in-plugin "Data & privacy" section of the settings page (links from Ask Reco, the setup guide and the notices use it). */
	const PRIVACY_ANCHOR = 'aicc-data-privacy';

	/** URL of the in-plugin "Data & privacy" section (no network). */
	public static function privacy_panel_url() {
		return admin_url( 'admin.php?page=ai-commerce-copilot' ) . '#' . self::PRIVACY_ANCHOR;
	}

	/**
	 * THE one source of the plain statements about data (P47). The settings panel, the setup guide's connect step, the acknowledgement list, the suggested policy text
	 * (Settings > Privacy > Policy Guide) and Ask Reco's privacy answer are all built from it, so they cannot drift apart. Every sentence here was checked against the
	 * code of this plugin and the Backend (docs and the evidence list in the release notes). No sentence claims that anything is anonymous, encrypted or compliant, and
	 * retention is stated only as far as it is verified: the plugin itself deletes nothing at the service.
	 *
	 * @return array{required:array,optional:array,local:array,retention:array} each: title, intro (string), items (list of strings)
	 */
	public static function privacy_facts() {
		$ack      = AICC_Settings::connect_acknowledgement_required();
		$required = array(
			__( 'When you connect the store: its address and name, and the plugin, WordPress and WooCommerce versions, go to the Copilt service; the store address and a one-time connection code go to the Copilt account site.', 'copilt-recommendations-for-woocommerce' ),
			__( 'Your product catalog: IDs, names, slugs, prices, SKUs, categories, stock status, stock management and backorder settings, publish status, catalog visibility, whether each product is purchasable and visible, cross-sell and upsell IDs, a translation group ID (only if WPML or Polylang is active), the product page address and the product image address. The image files themselves are not sent.', 'copilt-recommendations-for-woocommerce' ),
			__( 'Your orders: the order number, product lines (product, variation, name, quantity, line subtotal), order totals (net of refunds, plus the refunded amount), currency, status and dates. Not sent: customer names, email addresses (not even as a hash), phone numbers, addresses, WordPress user IDs and billing countries. Visitor and session IDs are added to an order only under the two permissions listed under shopper statistics.', 'copilt-recommendations-for-woocommerce' ),
			__( 'When an order changes status, is refunded or is deleted in WooCommerce, the updated order facts are sent (a "deleted" flag for a deletion). That does not erase what the service already holds.', 'copilt-recommendations-for-woocommerce' ),
			__( 'Orders from before the connection are sent only if you start the optional past-orders import.', 'copilt-recommendations-for-woocommerce' ),
			__( 'Once the store is connected, every product or cart page view makes your server ask the service for recommendations, whatever the shopper chose: the viewed product ID and the cart product IDs are sent. No visitor ID or session ID is sent with that request; a coarse network token is added only for a visitor who gave explicit consent to statistics while shopper tracking is on.', 'copilt-recommendations-for-woocommerce' ),
			__( 'The reports in the admin pages are requested from the service when you open them. Deleting a product in WooCommerce sends a delete request for that product. Generating the diagnostics file makes one request to the service\'s health check, which carries no store data.', 'copilt-recommendations-for-woocommerce' ),
		);
		$optional = array(
			__( 'Only if you turn on shopper statistics AND a shopper allows "statistics" in a consent tool that works with the WP Consent API, the plugin sends: product, category and search views, cart and checkout actions, purchases, recommendation impressions and clicks, a device class and a browser name class, the referring site (scheme and host only), and a random visitor ID and session ID. No choice, a refusal, or no consent tool means none of this happens.', 'copilt-recommendations-for-woocommerce' ),
			__( 'Search words are sent as typed, except that email addresses and phone-number-like digit runs are replaced. Other free text a shopper types is not filtered.', 'copilt-recommendations-for-woocommerce' ),
			__( 'With the same two permissions the plugin sets two cookies in the shopper\'s browser (aci_vid, one year; aci_sid, 30 minutes), saves both IDs on the shopper\'s orders placed after you turned statistics on and sends them with those orders (so the service can tell which orders followed a recommendation), and adds a coarse network token (a keyed hash of the first part of the shopper\'s IP address, with a secret kept on your site; the IP address itself is never sent) to its requests. These IDs are pseudonymous, not anonymous.', 'copilt-recommendations-for-woocommerce' ),
			__( 'The WordPress user ID and the billing country are never sent with shopper events.', 'copilt-recommendations-for-woocommerce' ),
			__( 'If you turn statistics off, events still waiting to be sent are dropped and the IDs saved on orders are no longer sent. If a shopper withdraws consent, nothing new is collected for that shopper and the plugin removes its two cookies on that browser\'s next storefront visit while the store is connected with an active plan. IDs already saved on an order stay on that order, but a later sync of it (a status change, a refund, a deletion, the past-orders import) is sent without them, because the plugin cannot know the shopper\'s current choice at that moment; only the order\'s own checkout, made with the shopper\'s consent, sends them. Data the service already holds is not recalled.', 'copilt-recommendations-for-woocommerce' ),
		);
		$local = array(
			__( 'Ask Reco runs in your WordPress admin and answers by fixed rules. The text of your questions and its answers are never sent to Copilt or to any AI provider; to answer, it may read reports from the service or ask it for recommendations (store and product IDs only).', 'copilt-recommendations-for-woocommerce' ),
			__( 'Market-trend tools are off unless this site enables them; when enabled, the topic text you type is sent to the service.', 'copilt-recommendations-for-woocommerce' ),
			__( 'The diagnostics file is created on your request and downloaded to you; the plugin sends the file nowhere.', 'copilt-recommendations-for-woocommerce' ),
			__( 'Short-lived rate-limit counters (about an hour), keyed by a keyed hash of the shopper\'s coarse network, are kept in this site\'s options table. A shopper\'s consent choice stays with your consent tool.', 'copilt-recommendations-for-woocommerce' ),
		);
		$retention = array(
			__( 'Disconnecting the store or deleting the plugin does not delete data at the service: the plugin sends no deletion request. How long the service keeps data, and how to ask for its deletion, are described in its Privacy Policy.', 'copilt-recommendations-for-woocommerce' ),
			AICC_Settings::directory_profile()
				? __( 'When the plugin is deleted, its settings and the connection data are removed from this site, and so are the visitor and session IDs saved on orders. Other order data stays.', 'copilt-recommendations-for-woocommerce' )
				: __( 'When the plugin is deleted, its settings and the connection data are removed from this site. The visitor and session IDs saved on orders stay on those orders; the WordPress personal data eraser removes them for one person on request.', 'copilt-recommendations-for-woocommerce' ),
		);
		return array(
			'required'  => array(
				'title' => __( 'Needed for the service to work', 'copilt-recommendations-for-woocommerce' ),
				'intro' => $ack
					? __( 'These requests need no shopper consent. They start only after you connect the store and confirm what Copilt receives.', 'copilt-recommendations-for-woocommerce' )
					: __( 'These requests need no shopper consent. They start only after you connect the store.', 'copilt-recommendations-for-woocommerce' ),
				'items' => $required,
			),
			'optional'  => array(
				'title' => __( 'Optional: shopper statistics (off until you turn them on)', 'copilt-recommendations-for-woocommerce' ),
				'intro' => __( 'Needs two separate permissions: yours (the switch under Tracking & Behavior) and the shopper\'s own consent. Recommendations work without it; without it the dashboard cannot show shopper activity or the share of orders that followed a recommendation. Visitor IDs travel only with the order\'s own checkout, made with the shopper\'s consent. An order you later change, refund or re-import is sent without them and can lose its earlier link to a recommendation at the service, so that share can fall and not only stop growing; turning statistics on later does not restore it.', 'copilt-recommendations-for-woocommerce' ),
				'items' => $optional,
			),
			'local'     => array(
				'title' => __( 'Stays on your site, or goes nowhere', 'copilt-recommendations-for-woocommerce' ),
				'intro' => '',
				'items' => $local,
			),
			'retention' => array(
				'title' => __( 'Retention and deletion', 'copilt-recommendations-for-woocommerce' ),
				'intro' => '',
				'items' => $retention,
			),
		);
	}

	/** The "Data & privacy" section of the settings page: static text built from privacy_facts(); no request, no state. Same in both editions. */
	public static function render_privacy_panel() {
		$urls  = AICC_Settings::service_legal_urls();
		$facts = self::privacy_facts();
		?>
		<section class="aicc-settings-card aicc-data-privacy" id="<?php echo esc_attr( self::PRIVACY_ANCHOR ); ?>" tabindex="-1" aria-labelledby="aicc-data-privacy-title">
			<h2 id="aicc-data-privacy-title" class="aicc-settings-title"><?php esc_html_e( 'Data & privacy', 'copilt-recommendations-for-woocommerce' ); ?></h2>
			<p class="aicc-settings-subtitle"><?php esc_html_e( 'What this plugin collects, what it sends to the Copilt service and when, and what needs whose permission. You remain responsible for your own consent banner and privacy policy.', 'copilt-recommendations-for-woocommerce' ); ?></p>
			<?php foreach ( $facts as $key => $group ) : ?>
				<h3 class="aicc-data-privacy__heading aicc-data-privacy__heading--<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $group['title'] ); ?></h3>
				<?php if ( '' !== $group['intro'] ) : ?>
					<p class="aicc-data-privacy__intro"><?php echo esc_html( $group['intro'] ); ?></p>
				<?php endif; ?>
				<ul class="aicc-data-privacy__list aicc-data-privacy__list--<?php echo esc_attr( $key ); ?>">
					<?php foreach ( $group['items'] as $line ) : ?>
						<li><?php echo esc_html( $line ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endforeach; ?>
			<p class="aicc-data-privacy__links">
				<a href="<?php echo esc_url( $urls['privacy'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy Policy', 'copilt-recommendations-for-woocommerce' ); ?></a>
				&middot;
				<a href="<?php echo esc_url( $urls['terms'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms of Use', 'copilt-recommendations-for-woocommerce' ); ?></a>
			</p>
		</section>
		<?php
	}

	/** The text shown under Settings > Privacy > Policy Guide. Built from privacy_facts(); describes what the plugin does; never claims that a hash or a pseudonym is anonymous. */
	public static function privacy_policy_text() {
		$urls  = AICC_Settings::service_legal_urls();
		$facts = self::privacy_facts();
		$html  = '<h2>' . esc_html__( 'Copilt Recommendations for WooCommerce', 'copilt-recommendations-for-woocommerce' ) . '</h2>';
		$html .= '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text. Review it and adapt it to how you use the plugin. It is not legal advice.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		$html .= '<p>' . esc_html__( 'This store uses the Copilt Recommendations for WooCommerce plugin. Once the site owner has connected the store, the plugin sends data to the Copilt service, which produces product recommendations and sales insights for the store.', 'copilt-recommendations-for-woocommerce' ) . '</p>';
		foreach ( $facts as $key => $group ) {
			if ( 'retention' === $key ) {
				continue; // below, with the links
			}
			$html .= '<p><strong>' . esc_html( $group['title'] ) . '</strong></p>';
			if ( '' !== $group['intro'] ) {
				$html .= '<p>' . esc_html( $group['intro'] ) . '</p>';
			}
			$html .= '<ul>';
			foreach ( $group['items'] as $line ) {
				$html .= '<li>' . esc_html( $line ) . '</li>';
			}
			$html .= '</ul>';
		}
		$html .= '<p><strong>' . esc_html( $facts['retention']['title'] ) . '</strong></p><ul>';
		foreach ( $facts['retention']['items'] as $line ) {
			$html .= '<li>' . esc_html( $line ) . '</li>';
		}
		$html .= '</ul>';
		$html .= '<p>' . sprintf(
			/* translators: 1: link to the service's Terms of Use, 2: link to the service's Privacy Policy */
			esc_html__( 'The service\'s own terms are in its %1$s and %2$s.', 'copilt-recommendations-for-woocommerce' ),
			'<a href="' . esc_url( $urls['terms'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Terms of Use', 'copilt-recommendations-for-woocommerce' ) . '</a>',
			'<a href="' . esc_url( $urls['privacy'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Privacy Policy', 'copilt-recommendations-for-woocommerce' ) . '</a>'
		) . '</p>';
		return $html;
	}

	public static function add_privacy_policy_content() {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( 'Copilt Recommendations for WooCommerce', wp_kses_post( self::privacy_policy_text() ) );
		}
	}

	public static function register_exporter( $exporters ) {
		$exporters['ai-commerce-copilot'] = array(
			'exporter_friendly_name' => __( 'Copilt Recommendations for WooCommerce order identifiers', 'copilt-recommendations-for-woocommerce' ),
			'callback'               => array( __CLASS__, 'export_personal_data' ),
		);
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['ai-commerce-copilot'] = array(
			'eraser_friendly_name' => __( 'Copilt Recommendations for WooCommerce order identifiers', 'copilt-recommendations-for-woocommerce' ),
			'callback'             => array( __CLASS__, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/**
	 * Orders of an email address, one page at a time. Local lookup only: the orders whose BILLING email is it, plus the orders of the registered user whose ACCOUNT email is it
	 * (their billing email may differ). Never anyone else's: the second query is an exact customer id. 'more' is true while either query may have a further page.
	 */
	private static function orders_for_email( $email, $page ) {
		if ( ! function_exists( 'wc_get_orders' ) || ! is_email( $email ) ) {
			return array( 'orders' => array(), 'more' => false );
		}
		$page   = max( 1, (int) $page );
		$orders = array();
		$more   = false;
		$by_billing = wc_get_orders( array( 'billing_email' => $email, 'limit' => 25, 'paged' => $page, 'return' => 'objects' ) );
		$more       = count( $by_billing ) >= 25;
		foreach ( $by_billing as $order ) {
			$orders[ $order->get_id() ] = $order;
		}
		$user = get_user_by( 'email', $email );
		if ( $user && $user->ID > 0 ) {
			$by_account = wc_get_orders( array( 'customer_id' => (int) $user->ID, 'limit' => 25, 'paged' => $page, 'return' => 'objects' ) );
			$more       = $more || count( $by_account ) >= 25;
			foreach ( $by_account as $order ) {
				$orders[ $order->get_id() ] = $order;
			}
		}
		return array( 'orders' => array_values( $orders ), 'more' => $more );
	}

	/** Exporter: the random visitor / session IDs saved on the person's orders by this plugin (nothing else is kept locally). */
	public static function export_personal_data( $email, $page = 1 ) {
		$items  = array();
		$found  = self::orders_for_email( $email, $page );
		$orders = $found['orders'];
		foreach ( $orders as $order ) {
			$data = array();
			foreach ( self::ORDER_IDENTIFIER_META as $key ) {
				$value = (string) $order->get_meta( $key );
				if ( '' !== $value ) {
					$data[] = array( 'name' => $key, 'value' => $value );
				}
			}
			if ( $data ) {
				$items[] = array( 'group_id' => 'aicc-order-identifiers', 'group_label' => __( 'Copilt Recommendations for WooCommerce order identifiers', 'copilt-recommendations-for-woocommerce' ), 'item_id' => 'aicc-order-' . $order->get_id(), 'data' => $data );
			}
		}
		return array( 'data' => $items, 'done' => ! $found['more'] );
	}

	/** Eraser: removes those identifiers from the person's orders on THIS site. It does not, and cannot, delete anything held by the AICC service. */
	public static function erase_personal_data( $email, $page = 1 ) {
		$removed  = false;
		$found    = self::orders_for_email( $email, $page );
		$orders   = $found['orders'];
		foreach ( $orders as $order ) {
			$changed = false;
			foreach ( self::ORDER_IDENTIFIER_META as $key ) {
				if ( '' !== (string) $order->get_meta( $key ) ) {
					$order->delete_meta_data( $key );
					$changed = true;
				}
			}
			if ( $changed ) {
				$order->save();
				$removed = true;
			}
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			// R7 (L-3): say what happened. Removed something: "removed". Found nothing: "found none" (the message used to claim a removal that did not take place).
			'messages'       => array( $removed
				? __( 'Copilt Recommendations for WooCommerce removed its visitor and session identifiers from this person\'s orders on this site. Data the Copilt service already holds is handled by the service operator, see its Privacy Policy.', 'copilt-recommendations-for-woocommerce' )
				: __( 'Copilt Recommendations for WooCommerce found no visitor or session identifiers on this person\'s orders on this site, so nothing was removed. Data the Copilt service already holds is handled by the service operator, see its Privacy Policy.', 'copilt-recommendations-for-woocommerce' ) ),
			'done'           => ! $found['more'],
		);
	}

}
