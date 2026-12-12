<?php
/**
 * Plugin Name:       Copilt Recommendations for WooCommerce
 * Plugin URI:        https://www.copilt.org/
 * Description:       Product recommendations and merchandising insight for WooCommerce: turn your store data into better product recommendations, merchant insight and practical control.
 * Version:           1.1.14
 * Author:            Copilt
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       copilt-recommendations-for-woocommerce
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.0
 * WC tested up to:   10.9
 */

defined( 'ABSPATH' ) || exit;

// A second copy of this plugin (an older download kept in another folder, a renamed upload) cannot run next to the first: the classes and constants would be declared twice and the
// site would stop with a fatal error. When another copy is already running, this one stands down with a notice and does nothing else; the copy that loaded first keeps running and
// nothing is changed or deleted. (The setup guide also says so, with the way to remove the extra copy.)
if ( defined( 'AICC_PLUGIN_FILE' ) && AICC_PLUGIN_FILE !== __FILE__ ) {
	// Dismissal (per user): a link with a nonce on the notice sets a user meta; nothing else is changed.
	add_action( 'admin_init', function () {
		if ( isset( $_GET['aicc_dismiss_edition_notice'] ) && current_user_can( 'activate_plugins' ) && isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'aicc_dismiss_edition_notice' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified in the same condition.
			update_user_meta( get_current_user_id(), 'aicc_edition_notice_dismissed', 1 );
		}
	} );
	add_action( 'admin_notices', function () {
		if ( ! current_user_can( 'activate_plugins' ) || get_user_meta( get_current_user_id(), 'aicc_edition_notice_dismissed', true ) ) {
			return;
		}
		// only on the Plugins screen and on the plugin's own page (not on every admin screen).
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen && isset( $screen->id ) ? (string) $screen->id : '';
		if ( 'plugins' !== $id && 'plugins-network' !== $id && false === strpos( $id, 'ai-commerce-copilot' ) ) {
			return;
		}
		$dismiss = wp_nonce_url( add_query_arg( 'aicc_dismiss_edition_notice', '1' ), 'aicc_dismiss_edition_notice' );
		// The other copy may be the OTHER EDITION of this plugin (the private build and the WordPress.org build have different folders and main file names but share every saved
		// option): then it is not an "extra download". The notice says so and never suggests deleting it (an older edition erases the shared data when it is deleted).
		if ( basename( AICC_PLUGIN_FILE ) !== basename( __FILE__ ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html(
				sprintf(
					/* translators: 1: the folder of the copy that did not start, 2: the folder of the other edition that is running */
					__( 'Copilt Recommendations for WooCommerce did not start: another edition of this plugin, in "%2$s", is already running and both use the same saved settings. Nothing was changed. To use the copy in "%1$s" instead, deactivate the other one on the Plugins screen and reload this page. While this edition is installed, do not delete the other one unless it is the WordPress.org edition 1.1.9 or newer or the private edition 1.1.8 or newer: older copies erase the shared settings and the store connection when they are deleted.', 'copilt-recommendations-for-woocommerce' ),
					basename( __DIR__ ),
					basename( dirname( AICC_PLUGIN_FILE ) )
				)
			) . ' <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'copilt-recommendations-for-woocommerce' ) . '</a></p></div>';
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html(
			sprintf(
				/* translators: 1: the folder of the copy that did not start, 2: the folder of the copy that is running */
				__( 'Copilt Recommendations for WooCommerce is installed twice. The copy in "%1$s" did not start because the copy in "%2$s" is already running. On the Plugins screen, deactivate and delete the copy you do not need.', 'copilt-recommendations-for-woocommerce' ),
				basename( __DIR__ ),
				basename( dirname( AICC_PLUGIN_FILE ) )
			)
		) . ' <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Dismiss', 'copilt-recommendations-for-woocommerce' ) . '</a></p></div>';
	} );
	return;
}

// Release version. The Version header above and this constant must be the same string (the release build refuses a build otherwise). The constant is also the
// cache-busting query parameter for the plugin's admin scripts and styles, so a change to an enqueued admin asset needs a new version; release procedure: docs/launch/plugin-distribution.md.
define( 'AICC_VERSION',    '1.1.14' );
define( 'AICC_PLUGIN_FILE', __FILE__ );
define( 'AICC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'AICC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// WordPress.org build only: bin/build-wporg-zip.sh adds includes/aicc-endpoint-defaults.php instead (the same low-priority address defaults, no update-signing keys, no updater).
if ( is_readable( AICC_PLUGIN_DIR . 'includes/aicc-endpoint-defaults.php' ) ) {
	require_once AICC_PLUGIN_DIR . 'includes/aicc-endpoint-defaults.php';
}

// Declare HPOS compatibility so WooCommerce doesn't show admin warnings.
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );

/**
 * Loads the setup wizard's own files (they depend on no other part of the plugin at load time, so this is safe
 * whether or not WooCommerce is active). The wizard is ON by default; AICC_SETUP_WIZARD = false switches it off.
 */
if ( ! function_exists( 'aicc_load_setup_wizard' ) ) {
	function aicc_load_setup_wizard() {
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-setup-wizard-state.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-setup-wizard-guidance.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-setup-wizard-view.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-widget-loopback.php';
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-setup-wizard.php';
	}
}

if ( ! function_exists( 'aicc_run' ) ) {
	function aicc_run() {
		// Which edition this copy is, and the Plugins-screen warning about an older edition next to it (includes/aicc-identities.php); registered whether or not WooCommerce is active.
		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-identity.php';
		AICC_Identity::init();

		// Require WooCommerce before initialising.
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', function () {
				// Directory build (it ships the generated defaults file): shown on the Plugins screen only and dismissible (guideline 11).
				$directory = is_readable( AICC_PLUGIN_DIR . 'includes/aicc-endpoint-defaults.php' );
				if ( $directory ) {
					$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
					if ( ! $screen || 'plugins' !== $screen->id ) {
						return;
					}
				}
				echo '<div class="notice notice-error' . ( $directory ? ' is-dismissible' : '' ) . '"><p>'
					. esc_html__( 'Copilt Recommendations for WooCommerce requires WooCommerce to be installed and active.', 'copilt-recommendations-for-woocommerce' )
					. '</p></div>';
			} );
			// Setup wizard (default ON): without WooCommerce it only explains how to fix that.
			aicc_load_setup_wizard();
			AICC_Setup_Wizard::init_standalone();
			return;
		}

		require_once AICC_PLUGIN_DIR . 'includes/class-aicc-plugin.php';
		AICC_Plugin::instance();
	}
}
add_action( 'plugins_loaded', 'aicc_run' );

// Semantic Catalog Cold-Start Provider (docs/semantic-catalog-cold-start-rfc.md)
// -- registered directly against this file (WordPress's own required
// convention: register_activation_hook() must be called from the main
// plugin file, not a dependency loaded later via plugins_loaded), so the
// local cache table exists immediately on activation regardless of
// whether WooCommerce happens to be active yet. The class file is
// required directly here rather than relying on aicc_run() having already
// executed, since activation can fire in an order independent of the
// plugins_loaded hook.
register_activation_hook( __FILE__, function () {
	require_once AICC_PLUGIN_DIR . 'includes/class-aicc-recommendation-cache.php';
	AICC_Recommendation_Cache::activate();
} );

// Setup wizard: arm the one-time first-run redirect (a no-op when the wizard is switched off, and never for a bulk or network
// activation, WP-CLI or AJAX). A second hook on the same event: the activation hook above is untouched.
register_activation_hook( __FILE__, function ( $network_wide = false ) {
	aicc_load_setup_wizard();
	AICC_Setup_Wizard::on_activation( (bool) $network_wide );
} );
