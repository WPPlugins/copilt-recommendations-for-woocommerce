<?php
/**
 * Uninstall handler.
 *
 * Removes everything this plugin keeps on the merchant's site:
 *
 *  1. The Semantic Catalog Cold-Start Provider's local `aicc_recommendations`
 *     table, its schema-version option, its refresh cursor and its Action
 *     Scheduler recurring action (docs/semantic-catalog-cold-start-rfc.md).
 *  2. Security review B (F-10): every `aicc_*` option (the Backend credential,
 *     store id, licence activation reference and state, settings, sync and
 *     import state, rate-limit counters), the matching transients, every
 *     scheduled `aicc_*` WP-Cron event and the plugin's Action Scheduler group.
 *     Before this, a deleted plugin left the live Backend bearer credential and
 *     the licence state in `wp_options` (and so in every database dump/backup).
 *
 * NOT done here (deliberately): the Backend store record and the licence
 * activation slot. They cannot be released from an uninstall request safely
 * (no merchant session, no way to retry), so the slot stays bound until the
 * merchant removes the site under Plans & Stores on their account page; the
 * Backend keeps the store's data per its published retention policy. See
 * docs/launch/security-residuals-B.md.
 *
 * Another installed copy of the plugin (either edition, see includes/aicc-identities.php) keeps everything: nothing is removed while one remains. The LAST copy to be deleted cleans up.
 *
 * Order metadata (`_aicc_purchase_tracked`, a done-marker on WooCommerce orders)
 * is the merchant's order data and is left alone. WordPress.org build only: the visitor and
 * session IDs saved on orders (`_aicc_visitor_id`, `_aicc_session_id`) are removed.
 */

// If uninstall is not called from WordPress, exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Another copy of this plugin (a second folder with the same plugin header, for example the old copy after a new ZIP was uploaded next to it, or the OTHER EDITION of the plugin:
// the private build and the WordPress.org build have different folders, names and text domains but share every `aicc_*` option) stays installed: its data is the same data
// (same option names, same store credential), so deleting this copy must not wipe it. Nothing is removed in that case; the last copy to be deleted cleans up.
// The editions that count as "a copy" are listed in includes/aicc-identities.php (data only; this file runs without the plugin loaded), and the DECISION itself is the one in
// includes/aicc-other-copies.php, the same that the Plugins-screen warning uses. When either file is missing or cannot be read (is_readable(), not file_exists(): `require` of an unreadable file is a fatal error), nothing is removed.
$aicc_identities = is_readable( __DIR__ . '/includes/aicc-identities.php' ) ? require __DIR__ . '/includes/aicc-identities.php' : null;
$aicc_detect     = is_readable( __DIR__ . '/includes/aicc-other-copies.php' ) ? require __DIR__ . '/includes/aicc-other-copies.php' : null;
if ( ! is_array( $aicc_identities ) || ! $aicc_identities || ! is_callable( $aicc_detect ) ) {
	return;
}
if ( ! function_exists( 'get_plugins' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
	if ( ! is_readable( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
		return; // R7: a WordPress file that exists but cannot be read: the other-copy check cannot run, so keep everything (a `require` would be fatal).
	}
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
}
if ( function_exists( 'get_plugins' ) ) {
	// delete_plugins() runs each plugin's uninstall.php and deletes its folder in ONE loop, without clearing get_plugins()' request cache, and uninstall_plugin() defines
	// WP_UNINSTALL_PLUGIN only once (it keeps naming the FIRST copy for the rest of the request). So when two copies are deleted in one request: rescan from disk, count a copy only
	// while its plugin file still exists, and recognise THIS copy by its folder (not by the constant). Otherwise the last copy would keep the data for ever.
	if ( function_exists( 'wp_clean_plugins_cache' ) ) {
		wp_clean_plugins_cache( false );
	}
	if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
		return; // the plugins folder is unknown: keep everything.
	}
	if ( array() !== $aicc_detect( get_plugins(), defined( 'WP_UNINSTALL_PLUGIN' ) ? (string) WP_UNINSTALL_PLUGIN : '', __DIR__, $aicc_identities, rtrim( str_replace( '\\', '/', WP_PLUGIN_DIR ), '/' ), true ) ) {
		return;
	}
}

// R7 (L-2): the cache cleanup lives in a file of the plugin too; when it cannot be read (is_readable(), a `require` of it would be a fatal error) nothing at all is removed, as with the edition list.
if ( ! is_readable( __DIR__ . '/includes/class-aicc-recommendation-cache.php' ) ) {
	return;
}
require_once __DIR__ . '/includes/class-aicc-recommendation-cache.php';
AICC_Recommendation_Cache::uninstall();

( function () {
	global $wpdb;

	// 1. Scheduled work: every aicc_* WP-Cron hook, and the plugin's whole Action Scheduler group.
	if ( function_exists( '_get_cron_array' ) && function_exists( 'wp_unschedule_hook' ) ) {
		$cron  = _get_cron_array();
		$hooks = array();
		if ( is_array( $cron ) ) {
			foreach ( $cron as $events ) {
				if ( is_array( $events ) ) {
					foreach ( array_keys( $events ) as $hook ) {
						if ( is_string( $hook ) && 0 === strpos( $hook, 'aicc_' ) ) {
							$hooks[ $hook ] = true;
						}
					}
				}
			}
		}
		foreach ( array_keys( $hooks ) as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		try {
			as_unschedule_all_actions( '', array(), 'ai-commerce-copilot' );
		} catch ( \Throwable $e ) {
			unset( $e ); // Action Scheduler not initialised in this request: nothing to cancel.
		}
	}

	// 2. The secrets and licence state first, through the API (keeps any object cache consistent).
	foreach ( array(
		'aicc_credential',
		'aicc_store_id',
		'aicc_license_activation_ref',
		'aicc_license_state',
		'aicc_license_plan',
		'aicc_license_key_masked',
		'aicc_connect_pending_token',
		'aicc_connect_active_purchase_token',
		'aicc_options',
	) as $option ) {
		delete_option( $option );
	}

	// 3. Everything else under the plugin's own namespace: options, transients, site transients,
	//    rate-limit counter rows. Anchored prefixes only, prepared.
	if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->options ) ) {
		$patterns = array(
			$wpdb->esc_like( 'aicc_' ) . '%',
			$wpdb->esc_like( '_transient_aicc_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_aicc_' ) . '%',
			$wpdb->esc_like( '_site_transient_aicc_' ) . '%',
			$wpdb->esc_like( '_site_transient_timeout_aicc_' ) . '%',
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$patterns[0],
			$patterns[1],
			$patterns[2],
			$patterns[3],
			$patterns[4]
		) );
	}
	// 4. The per-user flags of every notice this plugin adds (the setup guide's "last viewed step" hint, the "sending is paused" notice, the stand-down notice of a second copy): for all users.
	if ( function_exists( 'delete_metadata' ) ) {
		foreach ( array( 'aicc_wizard_cursor', 'aicc_ack_notice_dismissed', 'aicc_edition_notice_dismissed' ) as $aicc_user_meta_key ) {
			delete_metadata( 'user', 0, $aicc_user_meta_key, '', true );
		}
	}
	// 5. WordPress.org build: the random visitor and session IDs this plugin saved on orders (only ever written with shopper consent) are removed from both order stores
	//    (legacy post meta and the HPOS meta table). Other order data, including the `_aicc_purchase_tracked` done-marker, is the merchant's and stays. The private build keeps its earlier behaviour.
	$aicc_remove_identifiers = file_exists( __DIR__ . '/includes/aicc-endpoint-defaults.php' );
	if ( function_exists( 'apply_filters' ) ) {
		$aicc_remove_identifiers = (bool) apply_filters( 'aicc_uninstall_remove_order_identifiers', $aicc_remove_identifiers );
	}
	if ( $aicc_remove_identifiers && isset( $wpdb ) && is_object( $wpdb ) ) {
		$aicc_meta_keys = array( '_aicc_visitor_id', '_aicc_session_id' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s)", $aicc_meta_keys[0], $aicc_meta_keys[1] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- uninstall cleanup of this plugin's own meta keys; table name only.
		$aicc_hpos_meta = esc_sql( $wpdb->prefix . 'wc_orders_meta' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table-name check before cleaning the HPOS meta table.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $aicc_hpos_meta ) ) ) === $aicc_hpos_meta ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$aicc_hpos_meta} WHERE meta_key IN (%s, %s)", $aicc_meta_keys[0], $aicc_meta_keys[1] ) );
		}
	}
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
} )();
