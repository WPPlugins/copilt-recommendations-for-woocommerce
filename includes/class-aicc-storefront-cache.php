<?php
/**
 * Page-cache purge for storefront entitlement changes.
 *
 * A full-page cache (WP Rocket, LiteSpeed, W3 Total Cache, WP Super Cache, SiteGround, ...) stores the
 * product/cart HTML including AICC's widget markup, its localized data and the hide-native CSS. When a
 * store's entitlement is lost, the cached copy would keep booting a widget that can never be served --
 * the very flash the zero-footprint contract forbids -- and when it is regained, cached pages would keep
 * hiding it. AICC_License_Client fires `aicc_storefront_state_changed` whenever the state crosses the
 * ACTIVE boundary; this class answers it by purging whatever known cache plugin is present. Every call is
 * guarded and fail-soft: a missing/odd cache plugin must never affect WooCommerce.
 */

defined( 'ABSPATH' ) || exit;

class AICC_Storefront_Cache {

	public static function init() {
		add_action( 'aicc_storefront_state_changed', array( __CLASS__, 'purge' ) );
	}

	/** Purges known page caches. Returns nothing; never throws. */
	public static function purge() {
		try {
			if ( function_exists( 'rocket_clean_domain' ) ) {
				rocket_clean_domain();
			}
			if ( function_exists( 'w3tc_flush_all' ) ) {
				w3tc_flush_all();
			} elseif ( function_exists( 'w3tc_pgcache_flush' ) ) {
				w3tc_pgcache_flush();
			}
			if ( function_exists( 'wp_cache_clear_cache' ) ) {
				wp_cache_clear_cache(); // WP Super Cache
			}
			if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
				sg_cachepress_purge_cache();
			}
			if ( has_action( 'litespeed_purge_all' ) ) {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own action.
				do_action( 'litespeed_purge_all' );
			}
			/** Lets any other cache integration purge too. */
			do_action( 'aicc_storefront_cache_purge' );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}
}
