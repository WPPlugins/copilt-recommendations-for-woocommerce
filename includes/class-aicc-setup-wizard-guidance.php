<?php
/**
 * Setup wizard: troubleshooting guidance keyed by failure code.
 *
 * Every code the step model (AICC_Setup_Wizard_State) can emit has: what happened (cause), the exact next
 * action, and where that action lives (`action_type`, resolved to a URL or a button by the view). Codes that
 * the merchant fixes on the AICC account site (origin mismatch, activation limit, an expired / suspended /
 * revoked plan, a removed activation) use the action type `account`, which the view turns into a link to the
 * Control Plane /my-account/ page.
 *
 * Wording rules: plain ASCII punctuation (no em or en dash in customer text), no country or time-zone
 * references, no promise the Backend cannot keep (renewal is manual; nothing is charged automatically).
 *
 */

defined( 'ABSPATH' ) || exit;

class AICC_Setup_Wizard_Guidance {

	const SEV_INFO    = 'info';
	const SEV_WARNING = 'warning';
	const SEV_ERROR   = 'error';

	/**
	 * Action types the view knows how to resolve:
	 *   account          link to the Control Plane My Account page (plans and stores)
 *   account_recheck  the My Account link, the Check again button and Start again (the fix happens on the account site, then this page is re-read or Connect is run again)
	 *   permalinks       Settings > Permalinks
	 *   install_wc       the plugin installer, searching for WooCommerce
	 *   update_core      Dashboard > Updates
	 *   update_plugin    Plugins screen
	 *   add_product      new product screen
	 *   retry_connect    button: start Connect AICC again
	 *   recheck          button: recompute this page
	 *   site_check       button: run the REST API site check
	 *   retry_sync       button: run the catalog sync again
	 *   retry_import     button: retry the order import
	 *   verify_widget    button: run the widget verification
	 *   diagnostics      the redacted diagnostics download
	 *   render_check     button: fetch a product page of this store and look for the widget
 *   plan_recheck     button: ask AICC again now whether the plan is confirmed (a real retry, then the page is re-read)
 *   connect_again    buttons: Connect again (a fresh approval) and Check again
	 *   wp_docs_plugins  link: WordPress's own guide to installing, activating, updating and deleting a plugin
	 *   none             nothing to do but wait
	 */
	public static function action_types() {
		return array( 'account', 'account_recheck', 'permalinks', 'install_wc', 'update_core', 'update_plugin', 'add_product', 'retry_connect', 'recheck', 'site_check', 'retry_sync', 'retry_import', 'verify_widget', 'diagnostics', 'render_check', 'wp_docs_plugins', 'plan_recheck', 'connect_again', 'none' );
	}

	/**
	 * WordPress's own, public documentation for the steps a merchant may need (English pages; WordPress.org shows its own language switcher
	 * and translated pages where they exist). The plugin never asks for a WordPress password or any login: these are plain links.
	 *
	 * @return array<string,string>
	 */
	public static function docs_links() {
		return array(
			'manage_plugins' => 'https://wordpress.org/documentation/article/manage-plugins/',
			'permalinks'     => 'https://wordpress.org/documentation/article/settings-permalinks-screen/',
			'support'        => 'https://wordpress.org/support/',
		);
	}

	/** One sentence for why the product page could not be checked (the reason code is the loopback check's own). */
	public static function render_reason_text( $reason ) {
		switch ( $reason ) {
			case 'coming_soon':
				return __( 'Your store is in "coming soon" mode, so visitors and this check see a holding page instead of your products.', 'copilt-recommendations-for-woocommerce' );
			case 'no_product':
				return __( 'There is no published product to open yet.', 'copilt-recommendations-for-woocommerce' );
			case 'loopback_failed':
				return __( 'This server could not open a page of its own site. Some hosts do not allow that.', 'copilt-recommendations-for-woocommerce' );
			case 'http_error':
				return __( 'The product page answered with an error, a login request or a block instead of the page.', 'copilt-recommendations-for-woocommerce' );
			case 'redirected_away':
				return __( 'The product page sent the visitor to a different address, which this check does not follow.', 'copilt-recommendations-for-woocommerce' );
			case 'not_a_product_page':
				return __( 'The page that came back did not look like your product page (for example a security check, a holding page or a login page).', 'copilt-recommendations-for-woocommerce' );
			case 'timed_out':
				return __( 'Opening the page took longer than this check allows.', 'copilt-recommendations-for-woocommerce' );
			case 'not_html':
			case 'too_large':
				return __( 'The page that came back could not be read as an ordinary product page.', 'copilt-recommendations-for-woocommerce' );
		}
		return '';
	}

	/** Every code that has guidance. */
	public static function codes() {
		return array(
			'woocommerce_missing',
			'woocommerce_old',
			'rest_blocked',
			'permalinks_plain',
			'endpoint_not_configured',
			'endpoint_unreachable',
			'registration_failed',
			'origin_mismatch',
			'activation_limit_reached',
			'entitlement_expired',
			'entitlement_suspended',
			'plan_suspended',
			'store_limit_suspended',
			'entitlement_revoked',
			'activation_removed',
			'invalid_license',
			'entitlement_unknown',
			'backend_pending',
			'connection_unconfirmed',
			'store_allowance_exceeded',
			'origin_in_use',
			'payment_pending',
			'connect_in_progress',
			'connect_expired',
			'duplicate_copy',
			'update_available',
			'registering',
			'protocol_update_required',
			'connection_not_confirmed',
			'syncing',
			'sync_empty',
			'sync_needs_attention',
			'sync_unconfirmed',
			'import_running',
			'import_failed',
			'widget_verifying',
			'widget_not_verified',
			'widget_not_found_on_page',
			'widget_render_unchecked',
			'widget_render_pending',
			'catalog_too_small',
			'awaiting_first_view',
			'recs_not_ready',
		);
	}

	/**
	 * @param string $code
	 * @param array  $vars Optional: wc_version, wc_minimum.
	 * @return array|null { code, severity, title, cause, action_label, action_type, account }
	 */
	public static function for_code( $code, array $vars = array() ) {
		$g = null;
		switch ( $code ) {
			case 'woocommerce_missing':
				$g = array( self::SEV_ERROR, __( 'WooCommerce is not active', 'copilt-recommendations-for-woocommerce' ), __( 'Copilt Recommendations for WooCommerce works with WooCommerce and cannot start without it.', 'copilt-recommendations-for-woocommerce' ), __( 'Install and activate WooCommerce, then return to this guide.', 'copilt-recommendations-for-woocommerce' ), 'install_wc' );
				break;
			case 'woocommerce_old':
				$g = array(
					self::SEV_ERROR,
					__( 'WooCommerce is too old', 'copilt-recommendations-for-woocommerce' ),
					sprintf(
						/* translators: 1: the WooCommerce version installed, 2: the minimum version AICC needs */
						__( 'This store runs WooCommerce %1$s. Copilt needs WooCommerce %2$s or newer.', 'copilt-recommendations-for-woocommerce' ),
						isset( $vars['wc_version'] ) && '' !== $vars['wc_version'] ? $vars['wc_version'] : '?',
						isset( $vars['wc_minimum'] ) ? $vars['wc_minimum'] : AICC_Setup_Wizard_State::WC_MIN
					),
					__( 'Update WooCommerce from Dashboard > Updates, then check again.', 'copilt-recommendations-for-woocommerce' ),
					'update_core',
				);
				break;
			case 'rest_blocked':
				$g = array( self::SEV_ERROR, __( 'Your site blocks its REST API', 'copilt-recommendations-for-woocommerce' ), __( 'The recommendation widget reaches your store through the WordPress REST API. A security plugin, a firewall or a server rule is blocking it.', 'copilt-recommendations-for-woocommerce' ), __( 'Allow requests to /wp-json/ (or the rest_route parameter) in your security plugin or host settings, then run the site check again.', 'copilt-recommendations-for-woocommerce' ), 'site_check' );
				break;
			case 'permalinks_plain':
				$g = array( self::SEV_WARNING, __( 'Plain permalinks are in use', 'copilt-recommendations-for-woocommerce' ), __( 'With plain permalinks some hosts do not serve the REST API that the recommendation widget needs, and Copilt has not been able to confirm that yours does.', 'copilt-recommendations-for-woocommerce' ), __( 'Open Settings > Permalinks, choose the Post name option and save. Then run the site check again.', 'copilt-recommendations-for-woocommerce' ), 'permalinks' );
				break;
			case 'endpoint_not_configured':
				$g = array( self::SEV_ERROR, __( 'Copilt service address is not set', 'copilt-recommendations-for-woocommerce' ), __( 'This copy of the plugin does not know where the Copilt service is. The official download from your Copilt account has it built in.', 'copilt-recommendations-for-woocommerce' ), __( 'Download the plugin again from your Copilt account and install it over this copy.', 'copilt-recommendations-for-woocommerce' ), 'account' );
				break;
			case 'endpoint_unreachable':
				$g = array( self::SEV_ERROR, __( 'This store cannot reach Copilt', 'copilt-recommendations-for-woocommerce' ), __( 'The request to the Copilt service failed before an answer came back. A host firewall, a blocked outbound connection or a temporary network problem can cause this.', 'copilt-recommendations-for-woocommerce' ), __( 'Check that your host allows outbound HTTPS requests, then press Check again. If it keeps failing, download the diagnostics and send them to support.', 'copilt-recommendations-for-woocommerce' ), 'recheck' );
				break;
			case 'registration_failed':
				$g = array( self::SEV_ERROR, __( 'Copilt could not register this store', 'copilt-recommendations-for-woocommerce' ), __( 'The Copilt service answered, but it did not accept the registration of this store.', 'copilt-recommendations-for-woocommerce' ), __( 'Press Check again. If it keeps failing, download the diagnostics and send them to support.', 'copilt-recommendations-for-woocommerce' ), 'recheck' );
				break;
			case 'origin_mismatch':
				$g = array( self::SEV_ERROR, __( 'This store address does not match the activation', 'copilt-recommendations-for-woocommerce' ), __( 'Your plan is activated for a different website address, for example a staging copy or a domain that has changed.', 'copilt-recommendations-for-woocommerce' ), __( 'Open My Account, remove the activation for the old address, then connect this store again.', 'copilt-recommendations-for-woocommerce' ), 'account' );
				break;
			case 'activation_limit_reached':
				$g = array( self::SEV_ERROR, __( 'Your plan has no free store slot', 'copilt-recommendations-for-woocommerce' ), __( 'Every store your plan allows is already connected.', 'copilt-recommendations-for-woocommerce' ), __( 'Open My Account, remove a store you no longer use or choose a larger plan, then connect this store again.', 'copilt-recommendations-for-woocommerce' ), 'account' );
				break;
			case 'entitlement_expired':
				$g = array( self::SEV_ERROR, __( 'Your Copilt plan has expired', 'copilt-recommendations-for-woocommerce' ), __( 'Copilt is paused on this store. Your storefront, cart and checkout keep working as usual. Renewal is manual: nothing is charged automatically.', 'copilt-recommendations-for-woocommerce' ), __( 'Open My Account to renew the plan. Copilt resumes by itself once the renewal is confirmed, and this guide continues where you left off.', 'copilt-recommendations-for-woocommerce' ), 'account' );
				break;
			case 'entitlement_suspended':
				// Cause not known (the Control Plane could not be asked): only what is true either way.
				$g = array( self::SEV_ERROR, __( 'Copilt is paused on this store', 'copilt-recommendations-for-woocommerce' ), __( 'Copilt pauses a store when its plan is suspended, and also when the plan includes fewer stores than are connected. Nothing on this store is deleted, and your storefront, cart and checkout keep working as usual.', 'copilt-recommendations-for-woocommerce' ), __( 'Open My Account to see which one applies. If it is the store limit, choose which stores to keep or upgrade your plan: this store then resumes by itself, without reconnecting.', 'copilt-recommendations-for-woocommerce' ), 'account' );
				break;
			case 'plan_suspended':
				$g = array( self::SEV_ERROR, __( 'Your Copilt plan is suspended', 'copilt-recommendations-for-woocommerce' ), __( 'Copilt is paused on this store while the plan is suspended. Nothing on this store is deleted, and your storefront, cart and checkout keep working as usual.', 'copilt-recommendations-for-woocommerce' ), __( 'Open My Account to see why, or contact support.', 'copilt-recommendations-for-woocommerce' ), 'account' );
				break;
			case 'store_limit_suspended':
				$g = array( self::SEV_ERROR, __( 'This store is paused: your plan includes fewer stores than are connected', 'copilt-recommendations-for-woocommerce' ), __( 'Your Copilt plan is active, but it includes fewer stores than are connected, so Copilt is paused on this store. Nothing on this store is deleted, and your storefront, cart and checkout keep working as usual.', 'copilt-recommendations-for-woocommerce' ), __( 'Open My Account, then choose which stores to keep or upgrade your plan. This store resumes by itself, without reconnecting.', 'copilt-recommendations-for-woocommerce' ), 'account' );
				break;
			case 'entitlement_revoked':
				$g = array( self::SEV_ERROR, __( 'Your Copilt plan was revoked', 'copilt-recommendations-for-woocommerce' ), __( 'Copilt is paused on this store. Your storefront, cart and checkout keep working as usual.', 'copilt-recommendations-for-woocommerce' ), __( 'Open My Account for details or to choose a plan.', 'copilt-recommendations-for-woocommerce' ), 'account' );
				break;
			case 'activation_removed':
				$g = array( self::SEV_ERROR, __( 'This store was disconnected from your plan', 'copilt-recommendations-for-woocommerce' ), __( 'The activation for this store was removed on your Copilt account, so Copilt is paused here.', 'copilt-recommendations-for-woocommerce' ), __( 'Open My Account to check your store slots, then connect this store again.', 'copilt-recommendations-for-woocommerce' ), 'account' );
				break;
			case 'invalid_license':
				$g = array( self::SEV_ERROR, __( 'The license was not accepted', 'copilt-recommendations-for-woocommerce' ), __( 'Copilt did not recognize or accept the license for this store.', 'copilt-recommendations-for-woocommerce' ), __( 'Open My Account to check your plan, then connect this store again.', 'copilt-recommendations-for-woocommerce' ), 'account' );
				break;
			case 'entitlement_unknown':
				$g = array( self::SEV_WARNING, __( 'Your plan status could not be confirmed', 'copilt-recommendations-for-woocommerce' ), __( 'Copilt could not determine your plan status right now. Nothing has been changed.', 'copilt-recommendations-for-woocommerce' ), __( 'Press Check again. If this continues, open My Account or contact support.', 'copilt-recommendations-for-woocommerce' ), 'recheck' );
				break;
			case 'backend_pending':
				$g = array( self::SEV_INFO, __( 'Finishing your connection', 'copilt-recommendations-for-woocommerce' ), __( 'Your plan is approved and Copilt is waiting for the service to confirm it. This normally takes a minute or two.', 'copilt-recommendations-for-woocommerce' ), __( 'This page checks again by itself. If it is still not confirmed after 2 minutes, you are offered Connect again here.', 'copilt-recommendations-for-woocommerce' ), 'plan_recheck' );
				break;
			case 'connection_unconfirmed':
				$g = array( self::SEV_WARNING, __( 'Copilt could not confirm your plan for this store yet', 'copilt-recommendations-for-woocommerce' ), __( 'This store is registered with Copilt, but Copilt has not confirmed your plan for it. This can happen when the Copilt service was unreachable while you were connecting. Waiting longer does not usually fix it.', 'copilt-recommendations-for-woocommerce' ), __( 'Press Check again once. If it is still not confirmed, press Connect again: it opens Copilt in a new tab, you approve once more, and this store is confirmed.', 'copilt-recommendations-for-woocommerce' ), 'connect_again' );
				break;
			case 'store_allowance_exceeded':
				$g = array( self::SEV_ERROR, __( 'This plan\'s store limit is reached', 'copilt-recommendations-for-woocommerce' ), __( 'Your plan already connects the most stores it includes, so Copilt could not add this website.', 'copilt-recommendations-for-woocommerce' ), __( 'Remove a store you no longer use from your Copilt account, or upgrade your plan, then press Check again.', 'copilt-recommendations-for-woocommerce' ), 'account_recheck' );
				break;
			case 'origin_in_use':
				$g = array( self::SEV_ERROR, __( 'This website address is already connected to another Copilt store', 'copilt-recommendations-for-woocommerce' ), __( 'Copilt connects each website address to one plan at a time, and this address is already in use under a different plan.', 'copilt-recommendations-for-woocommerce' ), __( 'Remove this website from the Copilt account that holds it, then press Check again. If you are not sure which account that is, contact support.', 'copilt-recommendations-for-woocommerce' ), 'account_recheck' );
				break;
			case 'payment_pending':
				$g = array( self::SEV_INFO, __( 'Waiting for payment confirmation', 'copilt-recommendations-for-woocommerce' ), __( 'A purchase is waiting to be confirmed. This store connects automatically once it clears.', 'copilt-recommendations-for-woocommerce' ), __( 'No action needed. You can leave this page and come back.', 'copilt-recommendations-for-woocommerce' ), 'none' );
				break;
			case 'connect_in_progress':
				$g = array( self::SEV_INFO, __( 'Connection started', 'copilt-recommendations-for-woocommerce' ), __( 'A connection attempt is open in another tab. Finish it there and this page updates by itself.', 'copilt-recommendations-for-woocommerce' ), __( 'Continue in the Copilt tab, or start again if you closed it.', 'copilt-recommendations-for-woocommerce' ), 'retry_connect' );
				break;
			case 'connect_expired':
				$g = array( self::SEV_INFO, __( 'This connection attempt has timed out', 'copilt-recommendations-for-woocommerce' ), __( 'A connection was started more than 5 minutes ago and was not completed here. Copilt holds an approved connection for only 5 minutes, so if you approved it in the Copilt tab and then closed the browser or this page, the approval may have expired. Nothing is lost.', 'copilt-recommendations-for-woocommerce' ), __( 'Press Start connect again. It is safe: it connects this same store.', 'copilt-recommendations-for-woocommerce' ), 'retry_connect' );
				break;
			case 'duplicate_copy':
				$g = array( self::SEV_WARNING, __( 'Another copy of Copilt Recommendations for WooCommerce is installed', 'copilt-recommendations-for-woocommerce' ), __( 'Only one copy of the plugin can run at a time. A second copy, for example an older download kept next to this one, can stop the plugin from loading or from updating.', 'copilt-recommendations-for-woocommerce' ), __( 'On the Plugins screen, deactivate and delete the copy you do not need and keep this one. WordPress explains how in its guide to managing plugins.', 'copilt-recommendations-for-woocommerce' ), 'wp_docs_plugins' );
				break;
			case 'update_available':
				$v = isset( $vars['update_version'] ) ? (string) $vars['update_version'] : '';
				$g = array(
					self::SEV_INFO,
					__( 'A newer version is available', 'copilt-recommendations-for-woocommerce' ),
					'' !== $v
						? sprintf(
							/* translators: %s: the newer plugin version */
							__( 'WordPress reports version %s of Copilt Recommendations for WooCommerce. This store runs an older one.', 'copilt-recommendations-for-woocommerce' ),
							$v
						)
						: __( 'WordPress reports a newer version of Copilt Recommendations for WooCommerce than the one this store runs.', 'copilt-recommendations-for-woocommerce' ),
					__( 'Update it from the Plugins screen. If you downloaded a new ZIP instead, upload it under Plugins, Add New, Upload Plugin and choose Replace current with uploaded: your settings and connection are kept.', 'copilt-recommendations-for-woocommerce' ),
					'update_plugin',
				);
				break;
			case 'registering':
				$g = array( self::SEV_INFO, __( 'Registering this store', 'copilt-recommendations-for-woocommerce' ), __( 'Your plan is active and the store registration has not been recorded yet.', 'copilt-recommendations-for-woocommerce' ), __( 'Press Check again.', 'copilt-recommendations-for-woocommerce' ), 'recheck' );
				break;
			case 'protocol_update_required':
				$g = array( self::SEV_ERROR, __( 'This plugin version is too old', 'copilt-recommendations-for-woocommerce' ), __( 'The Copilt service now requires a newer version of the plugin. Nothing is lost: your connection resumes after the update.', 'copilt-recommendations-for-woocommerce' ), __( 'Update Copilt Recommendations for WooCommerce from the Plugins screen, then check again.', 'copilt-recommendations-for-woocommerce' ), 'update_plugin' );
				break;
			case 'connection_not_confirmed':
				$g = array( self::SEV_WARNING, __( 'Copilt has not confirmed the connection', 'copilt-recommendations-for-woocommerce' ), __( 'This store believes it is connected, but the Copilt service reports that it is not.', 'copilt-recommendations-for-woocommerce' ), __( 'Press Check again. If it persists, connect this store again from My Account.', 'copilt-recommendations-for-woocommerce' ), 'recheck' );
				break;
			case 'syncing':
				$g = array( self::SEV_INFO, __( 'Syncing your products', 'copilt-recommendations-for-woocommerce' ), __( 'Your products are being sent to Copilt. The first sync is driven from this admin screen, so keep it open until it finishes.', 'copilt-recommendations-for-woocommerce' ), __( 'No action needed.', 'copilt-recommendations-for-woocommerce' ), 'none' );
				break;
			case 'sync_empty':
				$g = array( self::SEV_INFO, __( 'No products to sync yet', 'copilt-recommendations-for-woocommerce' ), __( 'This store has no published products yet. Nothing is broken.', 'copilt-recommendations-for-woocommerce' ), __( 'Add and publish a product. Syncing starts by itself.', 'copilt-recommendations-for-woocommerce' ), 'add_product' );
				break;
			case 'sync_needs_attention':
				$g = array( self::SEV_ERROR, __( 'Syncing needs attention', 'copilt-recommendations-for-woocommerce' ), __( 'Copilt could not finish syncing after several automatic attempts. Nothing is lost.', 'copilt-recommendations-for-woocommerce' ), __( 'Press Retry sync. If it fails again, download the diagnostics and send them to support.', 'copilt-recommendations-for-woocommerce' ), 'retry_sync' );
				break;
			case 'sync_unconfirmed':
				$g = array( self::SEV_WARNING, __( 'Copilt has not confirmed your products yet', 'copilt-recommendations-for-woocommerce' ), __( 'This store recorded a finished sync, but the Copilt service does not report receiving the products yet. It can take a moment.', 'copilt-recommendations-for-woocommerce' ), __( 'Press Check again. If it stays like this, run the sync again.', 'copilt-recommendations-for-woocommerce' ), 'retry_sync' );
				break;
			case 'import_running':
				$g = array( self::SEV_INFO, __( 'Importing your order history', 'copilt-recommendations-for-woocommerce' ), __( 'The import runs in the background. Recommendations already work while it continues.', 'copilt-recommendations-for-woocommerce' ), __( 'No action needed.', 'copilt-recommendations-for-woocommerce' ), 'none' );
				break;
			case 'import_failed':
				$g = array( self::SEV_WARNING, __( 'The order import needs attention', 'copilt-recommendations-for-woocommerce' ), __( 'The import of your order history did not finish. Your connection and your product recommendations are not affected.', 'copilt-recommendations-for-woocommerce' ), __( 'Press Retry import, or skip it. Orders are not duplicated when you retry.', 'copilt-recommendations-for-woocommerce' ), 'retry_import' );
				break;
			case 'widget_verifying':
				$g = array( self::SEV_INFO, __( 'Checking the widget', 'copilt-recommendations-for-woocommerce' ), __( 'Copilt checks the recommendation widget by itself after your settings are saved.', 'copilt-recommendations-for-woocommerce' ), __( 'Press Verify if it does not finish within a minute.', 'copilt-recommendations-for-woocommerce' ), 'verify_widget' );
				break;
			case 'widget_not_verified':
				$g = array( self::SEV_WARNING, __( 'The automatic widget check did not finish', 'copilt-recommendations-for-woocommerce' ), __( 'Copilt tried several times to check the widget and did not get a confirmation.', 'copilt-recommendations-for-woocommerce' ), __( 'Press Verify, then open a product page in your storefront once. If it still does not finish, download the diagnostics and send them to support.', 'copilt-recommendations-for-woocommerce' ), 'verify_widget' );
				break;
			case 'widget_not_found_on_page':
				$g = array( self::SEV_WARNING, __( 'The widget was not found on your product page', 'copilt-recommendations-for-woocommerce' ), __( 'Copilt opened a product page of your store and did not find the recommendation widget in it. A theme that replaces the product page template, a cached copy of the page made before Copilt was set up, or a security or optimization plugin can cause this. Shoppers may not see recommendations yet.', 'copilt-recommendations-for-woocommerce' ), __( 'Clear your page cache, check that your theme shows the standard WooCommerce product page, then press Look for the widget on my product page. If it still is not found, download the diagnostics and send them to support.', 'copilt-recommendations-for-woocommerce' ), 'render_check' );
				break;
			case 'widget_render_pending':
				$g = array( self::SEV_INFO, __( 'Checking that the widget shows on your product page', 'copilt-recommendations-for-woocommerce' ), __( 'Copilt\'s own check passed. This step turns done when a product page of your store has been opened and the widget found in it, or when a visitor has been served recommendations.', 'copilt-recommendations-for-woocommerce' ), __( 'No action needed: this page checks by itself. You can also press Look for the widget on my product page.', 'copilt-recommendations-for-woocommerce' ), 'render_check' );
				break;
			case 'widget_render_unchecked':
				$reason = self::render_reason_text( isset( $vars['render_reason'] ) ? (string) $vars['render_reason'] : '' );
				$g      = array( self::SEV_INFO, __( 'Could not check your product page', 'copilt-recommendations-for-woocommerce' ), trim( __( 'Copilt could not open a product page of your store from this server, so it has not seen the widget on one. That is not a pass, and it is not a fault either.', 'copilt-recommendations-for-woocommerce' ) . ' ' . $reason ), __( 'Open a product page in your storefront to see the widget, or press Look for the widget on my product page to try again.', 'copilt-recommendations-for-woocommerce' ), 'render_check' );
				break;
			case 'catalog_too_small':
				$g = array( self::SEV_WARNING, __( 'Add one more product', 'copilt-recommendations-for-woocommerce' ), __( 'Copilt needs at least two published, in-stock products before it has anything to recommend alongside another.', 'copilt-recommendations-for-woocommerce' ), __( 'Add and publish another product. Syncing continues by itself.', 'copilt-recommendations-for-woocommerce' ), 'add_product' );
				break;
			case 'awaiting_first_view':
				$g = array( self::SEV_INFO, __( 'Waiting for a shopper to see it', 'copilt-recommendations-for-woocommerce' ), __( 'Recommendations are set up. They are confirmed as live only after a visitor has been served one, as confirmed by Copilt or recorded by this store.', 'copilt-recommendations-for-woocommerce' ), __( 'No action needed. You can open a product page in your storefront to check how it looks.', 'copilt-recommendations-for-woocommerce' ), 'none' );
				break;
			case 'recs_not_ready':
				$g = array( self::SEV_INFO, __( 'Copilt is preparing recommendations', 'copilt-recommendations-for-woocommerce' ), __( 'Your products are in Copilt and the first recommendations are still being prepared.', 'copilt-recommendations-for-woocommerce' ), __( 'No action needed. Press Check again in a few minutes.', 'copilt-recommendations-for-woocommerce' ), 'recheck' );
				break;
		}
		if ( null === $g ) {
			return null;
		}
		return array(
			'code'         => $code,
			'severity'     => $g[0],
			'title'        => $g[1],
			'cause'        => $g[2],
			'action_label' => $g[3],
			'action_type'  => $g[4],
			'account'      => 'account' === $g[4] || 'account_recheck' === $g[4],
		);
	}
}
