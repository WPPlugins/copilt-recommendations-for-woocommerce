/**
 * Copilt Recommendations for WooCommerce - Frontend Tracker v1.0.0
 *
 * Architecture:
 *   Page load  →  detect page type from aiccConfig.pageContext  →  fire view event
 *   WC add     →  native 'wc-blocks_added_to_cart' event        →  fire add_to_cart
 *   WC add     →  non-AJAX 'form.cart' submit fallback          →  fire add_to_cart
 *   Cart page  →  click on a.remove                             →  fire remove_from_cart
 *   Checkout   →  pageContext.type === 'checkout'               →  fire checkout_start
 *
 *   All events are POSTed to the WP REST relay (/wp-json/aicc/v1/track).
 *   The relay adds the API key server-side and forwards to the external endpoint.
 *   fetch() is used with keepalive:true so requests survive page navigation.
 *
 *   purchase is NOT tracked here - it is handled server-side in class-aicc-tracker.php
 *   via the woocommerce_thankyou hook for reliability.
 *
 *   Stage 1B-R2L operator-found blocker (Final WooCommerce Add-to-Cart
 *   Instrumentation Closure): this used to listen ONLY for the classic
 *   jQuery 'added_to_cart' custom event, which WooCommerce's own AJAX
 *   add-to-cart handler triggers -- but WooCommerce Blocks' Interactivity-
 *   API-driven "Add to Cart" button (used by e.g. the Product Collection
 *   block on shop/archive listing pages on any modern block theme) talks
 *   to the Store API directly and NEVER fires that classic jQuery event,
 *   leaving every add-to-cart performed from a listing page completely
 *   untracked. Confirmed live: the item WAS genuinely added to the real
 *   WooCommerce cart; only the AICC tracking event was missing.
 *
 *   Root-caused (read directly from the installed WooCommerce plugin's
 *   own source, not assumed): WooCommerce Blocks dispatches a native DOM
 *   CustomEvent, 'wc-blocks_added_to_cart', on document.body after EVERY
 *   successful add-to-cart -- confirmed (by reading
 *   assets/client/blocks/@woocommerce/stores/woocommerce/cart.js) to fire
 *   directly from the Interactivity API's own addCartItem action for the
 *   modern Store-API flow, AND (by reading
 *   assets/client/blocks/product-button-frontend.js) to also fire as a
 *   side effect whenever the CLASSIC jQuery 'added_to_cart' event fires
 *   (WooCommerce's own built-in back-compat bridge) -- making this ONE
 *   native event a strict superset covering both flows. Its own `detail`
 *   payload carries no product identifier (only
 *   `{preserveCartData: bool}`), so product identity is instead read from
 *   the SAME `data-product_id` attribute WooCommerce itself renders on
 *   every `.add_to_cart_button` it outputs (classic or Blocks-rendered) --
 *   WooCommerce's own stable, documented convention for exactly this kind
 *   of third-party integration, not a theme-specific selector -- captured
 *   at click time into a short-lived FIFO queue.
 *
 *   Correlation follow-up: a FIFO-only match (oldest queued click <->
 *   next firing) was found insufficient on further review -- WooCommerce
 *   batches same-tick clicks into one request (safe), but does not
 *   guarantee genuinely separate requests complete in dispatch order.
 *   Each firing now VERIFIES its candidate against the Store API's own
 *   real `GET /wc/store/v1/cart` state before attributing, rather than
 *   trusting queue position alone -- see the full investigation and
 *   design rationale in the inline comment directly above
 *   aiccPendingAtcClicks below.
 *
 *   The classic jQuery 'added_to_cart' listener this file used to have is
 *   REMOVED, not kept alongside the new one: since 'wc-blocks_added_to_cart'
 *   already fires for that same classic flow too (via WooCommerce's own
 *   bridge above), keeping both would double-count every classic-AJAX
 *   add-to-cart action. The non-AJAX 'form.cart' submit fallback below is
 *   unaffected and stays as its own, non-overlapping path (a full-page
 *   postback never calls the Store API, so 'wc-blocks_added_to_cart'
 *   never fires for it).
 */
( function ( $, cfg ) {
	'use strict';

	// Stage 6 compatibility fix: guards against this whole script running
	// twice on one page load -- without it, every event listener below
	// would attach twice, duplicating page_view/add_to_cart/checkout_start
	// events sent to the Backend (inflated, incorrect analytics).
	if ( window.__aiccTrackerLoaded ) {
		return;
	}
	window.__aiccTrackerLoaded = true;

	if ( ! cfg || ! cfg.restUrl ) {
		return;
	}

	// ---------------------------------------------------------------------------
	// Consent gate (generic WP Consent API, https://wordpress.org/plugins/wp-consent-api/)
	//
	// Mirrors AICC_Consent::visitor_consents() on the PHP side exactly, for
	// the same reason: the API's own wp_has_consent()/window.wp_has_consent
	// fail-OPEN (return true) when no consent-management plugin has
	// registered a real consent type (window.wp_consent_type /
	// window.wp_fallback_consent_type both empty) -- confirmed directly
	// from the installed wp-consent-api plugin's own assets/js/wp-consent-
	// api.js. That default is fine for the API's own general-purpose
	// stance, but not for a non-essential visitor-tracking identifier, so
	// this overrides ONLY that one case (no real consent framework at all)
	// to a privacy-safe "no consent". Everywhere a real consent-management
	// plugin IS registered (opt-in or opt-out region), this defers
	// entirely to the API's own real determination -- never a Complianz-
	// specific check.
	// ---------------------------------------------------------------------------

	function aiccHasConsent( category ) {
		if ( typeof window.wp_has_consent !== 'function' ) {
			return false; // No WP Consent API plugin active at all.
		}
		var consentType = ( typeof window.wp_consent_type !== 'undefined' )
			? window.wp_consent_type
			: window.wp_fallback_consent_type;
		if ( ! consentType ) {
			return false; // No consent-management plugin has registered a real type.
		}
		if ( ! window.wp_has_consent( category ) ) {
			return false;
		}
		return aiccExplicitAllow( category );
	}

	// WordPress.org build (aiccConsentPolicy.strict): the API's wp_has_consent() is true under an opt-out consent type before the shopper has done anything, so it
	// cannot prove consent. Only the shopper's recorded "allow" for the category (the WP Consent API's own cookie, "<prefix>_<category>") counts. Elsewhere: no extra condition.
	function aiccExplicitAllow( category ) {
		var policy = window.aiccConsentPolicy;
		if ( ! policy || ! policy.strict ) {
			return true;
		}
		var prefix = ( window.consent_api && window.consent_api.cookie_prefix ) || policy.prefix || 'wp_consent';
		var wanted = prefix + '_' + category + '=';
		var parts = ( document.cookie || '' ).split( ';' );
		for ( var i = 0; i < parts.length; i++ ) {
			var part = parts[ i ].replace( /^\s+/, '' );
			if ( part.indexOf( wanted ) === 0 ) {
				try { return decodeURIComponent( part.substring( wanted.length ) ) === 'allow'; } catch ( e ) { return false; } // a malformed cookie value is not consent (review F-08)
			}
		}
		return false;
	}

	// Minimised event fields in the strict (WordPress.org) profile: no WordPress user id, and the referrer reduced to scheme and host (no path, user info, port, query or
	// fragment: a path can carry an order number, an e-mail address or a password-reset key).
	function aiccMinimise() {
		return !! ( window.aiccConsentPolicy && window.aiccConsentPolicy.strict );
	}

	function aiccReferrer() {
		var ref = document.referrer || '';
		if ( ! aiccMinimise() ) {
			return ref;
		}
		var m = /^(https?):\/\/(?:[^\/?#@]*@)?([A-Za-z0-9.\-]+|\[[0-9A-Fa-f:.]+\])(?::[0-9]*)?(?:[\/?#]|$)/i.exec( ref );
		return m ? m[ 1 ].toLowerCase() + '://' + m[ 2 ].toLowerCase() : '';
	}

	function aiccDeleteCookie( name ) {
		document.cookie = name + '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
	}

	// Reads one cookie (the shopper's own aci_vid / aci_sid). '' when absent, malformed or not an id of the format this plugin issues (letters, digits, - and _, 1 to 64 characters).
	function aiccReadCookie( name ) {
		var wanted = name + '=';
		var parts = ( document.cookie || '' ).split( ';' );
		for ( var i = 0; i < parts.length; i++ ) {
			var part = parts[ i ].replace( /^\s+/, '' );
			if ( part.indexOf( wanted ) === 0 ) {
				try {
					var value = decodeURIComponent( part.substring( wanted.length ) );
					return /^[A-Za-z0-9_\-]{1,64}$/.test( value ) ? value : '';
				} catch ( e ) { return ''; }
			}
		}
		return '';
	}

	function aiccSetCookie( name, value, maxAgeSeconds ) {
		var secure = ( window.location.protocol === 'https:' ) ? ';secure' : '';
		document.cookie = name + '=' + value + ';max-age=' + maxAgeSeconds + ';samesite=Lax;path=/' + secure;
	}

	// Real-time reaction to a same-page consent change (no reload required)
	// -- the generic WP Consent API's own event, fired by any consent-
	// management plugin that calls its wp_set_consent(category, value) JS
	// function (confirmed directly from wp-consent-api.js: this is exactly
	// what Complianz's own banner calls). On withdrawal (allow -> deny),
	// delete AICC's own visitor/session cookies immediately rather than
	// waiting for them to expire naturally.
	document.addEventListener( 'wp_listen_for_consent_change', function ( e ) {
		var changed = ( e && e.detail ) || {};
		if ( changed.hasOwnProperty( 'statistics' ) && changed.statistics === 'deny' ) {
			aiccDeleteCookie( 'aci_vid' );
			aiccDeleteCookie( 'aci_sid' );
			// Also clear the in-memory copies (found during independent
			// review): without this, a same-page re-Accept later would
			// still see cfg.visitorId/cfg.sessionId as truthy (unchanged
			// since page load), so send()'s "cookie missing -> issue a
			// fresh one" check would never fire -- silently reusing the
			// just-"deleted" identity instead of generating a new one.
			cfg.visitorId = '';
			cfg.sessionId = '';
		}
	} );

	// ---------------------------------------------------------------------------
	// UUID generation
	//
	// Primary: window.crypto.randomUUID() - available in all modern browsers on
	//   secure contexts (HTTPS).
	// Fallback: Math.random()-based v4 UUID - used on HTTP (local dev) or in
	//   browsers that do not implement randomUUID (Safari < 15.4, older Edge).
	//
	// This helper is called only when PHP did not supply a visitor_id or
	// session_id (e.g. the page was served from a full-page cache and the PHP
	// init hook never ran).
	// ---------------------------------------------------------------------------

	function aiccGenerateUUID() {
		if ( window.crypto && typeof window.crypto.randomUUID === 'function' ) {
			return window.crypto.randomUUID();
		}
		return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace( /[xy]/g, function ( c ) {
			var r = Math.random() * 16 | 0;
			var v = c === 'x' ? r : ( r & 0x3 | 0x8 );
			return v.toString( 16 );
		} );
	}

	// ---------------------------------------------------------------------------
	// Device / browser helpers (mirrors PHP-side detection for consistency)
	// ---------------------------------------------------------------------------

	function getDevice() {
		var ua = navigator.userAgent;
		if ( /tablet|ipad|playbook|silk/i.test( ua ) ) { return 'tablet'; }
		if ( /mobile|android|iphone|ipod|phone|blackberry|opera mini|windows phone/i.test( ua ) ) { return 'mobile'; }
		return 'desktop';
	}

	function getBrowser() {
		var ua = navigator.userAgent;
		if ( ua.indexOf( 'Firefox' ) > -1 )                                    { return 'Firefox'; }
		if ( ua.indexOf( 'Edg/' )    > -1 )                                    { return 'Edge'; }
		if ( ua.indexOf( 'OPR/' )    > -1 || ua.indexOf( 'Opera' ) > -1 )     { return 'Opera'; }
		if ( ua.indexOf( 'Chrome' )  > -1 )                                    { return 'Chrome'; }
		if ( ua.indexOf( 'Safari' )  > -1 )                                    { return 'Safari'; }
		return 'Other';
	}

	// ---------------------------------------------------------------------------
	// Visitor metadata
	// ---------------------------------------------------------------------------

	function buildVisitor() {
		// Strict (WordPress.org) profile: the page carries no ids (it may be served from a page cache to many shoppers); the ids are the shopper's own cookies. buildVisitor()
		// is only reached from send(), after the strict consent check passed.
		if ( aiccMinimise() ) {
			cfg.visitorId = cfg.visitorId || aiccReadCookie( 'aci_vid' );
			cfg.sessionId = cfg.sessionId || aiccReadCookie( 'aci_sid' );
		}
		return {
			visitor_id: cfg.visitorId || ( 'aci_' + aiccGenerateUUID() ),
			session_id: cfg.sessionId || ( 'aci_s_' + aiccGenerateUUID() ),
			user_id:    aiccMinimise() ? 0 : ( cfg.userId || 0 ),
			device:     getDevice(),
			browser:    getBrowser(),
			referrer:   aiccReferrer(),
		};
	}

	// ---------------------------------------------------------------------------
	// Event sender
	// ---------------------------------------------------------------------------

	function send( eventName, data ) {
		// Merchant setting is already implied by this script even being
		// enqueued (see class-aicc-tracker.php's constructor) -- this is
		// the live, per-call visitor-consent re-check, which is what makes
		// a same-page consent change (no reload) take effect immediately:
		// a DENY produces zero network requests, not a server-side no-op.
		if ( ! aiccHasConsent( 'statistics' ) ) {
			if ( cfg.debug ) {
				/* eslint-disable no-console */
				console.log( '[Copilt] ' + eventName + ' blocked -- no visitor consent' );
				/* eslint-enable no-console */
			}
			return;
		}

		// Normalize data: must always be a plain object. Reject arrays, null, undefined.
		var safeData = ( data !== null && data !== undefined && ! Array.isArray( data ) && typeof data === 'object' )
			? data
			: {};

		var visitor = buildVisitor();

		// The PHP-side cookie (AICC_Visitor::set_cookies()) only runs once,
		// at this page's own initial request -- if consent was denied then
		// but has since been granted (dynamic, same-page consent change),
		// cfg.visitorId/cfg.sessionId are empty and buildVisitor() already
		// generated fresh, real ids above. Persist them now as real cookies
		// so subsequent requests (this session, and future page loads once
		// the 1-year id is set) stay consistent instead of generating a new
		// random id every single call.
		if ( ! cfg.visitorId ) {
			aiccSetCookie( 'aci_vid', visitor.visitor_id, 31536000 ); // 1 year, matches AICC_Visitor::VISITOR_EXPIRY.
			cfg.visitorId = visitor.visitor_id;
		}
		if ( ! cfg.sessionId ) {
			aiccSetCookie( 'aci_sid', visitor.session_id, 1800 ); // 30 minutes, matches AICC_Visitor::SESSION_EXPIRY.
			cfg.sessionId = visitor.session_id;
		}

		var payload = {
			event:            eventName,
			event_id:         aiccGenerateUUID(),
			store_id:         cfg.storeId       || '',
			schema_version:   parseInt( cfg.schemaVersion, 10 ) || 1,
			plugin_version:   cfg.pluginVersion || '',
			client_timestamp: new Date().toISOString(),
			visitor:          visitor,
			data:             safeData,
			cart:             { cart_value: 0, cart_items: [] },
		};

		if ( cfg.debug ) {
			/* eslint-disable no-console */
			console.group( '[Copilt] ' + eventName );
			console.log( payload );
			console.groupEnd();
			/* eslint-enable no-console */
		}

		// keepalive:true - the browser keeps the request alive even if the user
		// navigates away immediately (e.g. clicking a product then pressing Back).
		fetch( cfg.restUrl, {
			method:    'POST',
			keepalive: true,
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce':   cfg.nonce,
			},
			body: JSON.stringify( payload ),
		} ).then( function ( response ) {
			if ( cfg.debug && ! response.ok ) {
				/* eslint-disable no-console */
				console.warn( '[Copilt] Relay returned HTTP ' + response.status );
				/* eslint-enable no-console */
			}
		} ).catch( function ( err ) {
			if ( cfg.debug ) {
				/* eslint-disable no-console */
				console.warn( '[Copilt] Network error:', err );
				/* eslint-enable no-console */
			}
		} );
	}

	// ---------------------------------------------------------------------------
	// Page-view events (fired once on DOMContentLoaded)
	// ---------------------------------------------------------------------------

	function trackPageView() {
		var ctx = cfg.pageContext;
		if ( ! ctx ) { return; }

		switch ( ctx.type ) {

			case 'product':
				send( 'product_view', {
					product_id:   ctx.product_id,
					product_name: ctx.product_name,
					price:        ctx.price,
					sku:          ctx.sku,
					category:     ctx.category,
					brand:        ctx.brand,
				} );
				break;

			case 'category':
				send( 'category_view', {
					category: ctx.category,
				} );
				break;

			case 'search':
				send( 'search', {
					query: ctx.search_query,
				} );
				break;

			case 'checkout':
				send( 'checkout_start', {} );
				break;

			// 'cart', 'home', 'other' - no view event in Phase 1.
		}
	}

	// ---------------------------------------------------------------------------
	// Add to cart - unified AJAX / Store API path
	//
	// See this file's own module docstring for the full investigation. Every
	// `.add_to_cart_button.ajax_add_to_cart` WooCommerce itself renders (classic
	// or Blocks; the `.ajax_add_to_cart` half of the selector excludes variable
	// products' "Select options" link, which also carries `.add_to_cart_button`
	// but only navigates -- confirmed live, it never calls actions.addCartItem
	// or fires wc-blocks_added_to_cart) carries a `data-product_id` attribute;
	// captured at CLICK time (product identity/quantity/count are certain only
	// then -- see the verification note below for why) into a short-lived FIFO
	// queue.
	//
	// Correlating a queued click to a 'wc-blocks_added_to_cart' firing by FIFO
	// order ALONE was found insufficient on further review: WooCommerce's own
	// Interactivity API cart store (assets/client/blocks/@woocommerce/stores/
	// woocommerce/cart.js) batches same-tick addCartItem calls into ONE
	// `POST /wc/store/v1/batch` request (confirmed live via network capture --
	// two rapid clicks on different products produced exactly one batch request
	// containing both as separate sub-operations, in click order) -- safe for
	// that common case, since the resulting events fire in the same order the
	// clicks were dispatched. But two clicks separated by enough real time to
	// leave that batching window become genuinely independent HTTP requests,
	// and nothing observed in WooCommerce's own architecture GUARANTEES their
	// success signals complete in dispatch order rather than network/server
	// completion order -- FIFO alone would misattribute if that ever happened.
	//
	// Fixed by VERIFYING each FIFO candidate against the Store API's own real,
	// stable `GET /wc/store/v1/cart` endpoint before attributing: on every
	// 'wc-blocks_added_to_cart' firing, fetch the live cart and find the
	// OLDEST queued entry whose product actually shows an increased quantity
	// since the last verified snapshot -- not necessarily the front of the
	// queue, so a genuinely out-of-order completion is still correctly
	// attributed to whichever product truly changed, never to whichever click
	// merely happened first. A cart-diff signal ALONE was tried and rejected:
	// two rapid same-PRODUCT clicks (verified live: WooCommerce keeps these as
	// two discrete +1 server mutations, cart quantity 0 -> 1 -> 2, not one +2
	// jump) would collapse into a single quantity-2 event under a diff-only
	// design, violating "one physical action = one event." Keeping the
	// click-time queue for count/quantity and using the cart diff only to pick
	// WHICH queued entry a given success signal really belongs to gets both
	// properties at once. Overlapping firings are processed strictly one at a
	// time (chained via aiccCartVerifyChain) so two near-simultaneous
	// 'wc-blocks_added_to_cart' events can never race each other's snapshot
	// read/update.
	// ---------------------------------------------------------------------------

	var AICC_ATC_QUEUE_MAX_AGE_MS = 10000;
	var aiccPendingAtcClicks       = [];
	var aiccLastVerifiedCartQty    = {};   // { productId: quantity } -- last known-true server state per product.
	var aiccCartVerifyChain        = null; // serializes overlapping wc-blocks_added_to_cart handlers.

	$( document ).on( 'click', '.add_to_cart_button.ajax_add_to_cart', function () {
		var $btn = $( this );
		var productId = parseInt( $btn.data( 'product_id' ) || $btn.val() || 0, 10 );
		if ( ! productId ) { return; }
		aiccPendingAtcClicks.push( {
			productId: productId,
			quantity:  parseInt( $btn.data( 'quantity' ) || 1, 10 ),
			clickedAt: Date.now(),
		} );
	} );

	function aiccFetchCartQtyByProduct() {
		return fetch( cfg.cartUrl || '/wp-json/wc/store/v1/cart', { credentials: 'same-origin' } )
			.then( function ( res ) { return res.json(); } )
			.then( function ( cart ) {
				var qtyByProduct = {};
				( ( cart && cart.items ) || [] ).forEach( function ( item ) {
					qtyByProduct[ item.id ] = ( qtyByProduct[ item.id ] || 0 ) + item.quantity;
				} );
				return qtyByProduct;
			} )
			.catch( function () { return null; } ); // network hiccup - verification below just finds no match and skips, never fabricates.
	}

	document.body.addEventListener( 'wc-blocks_added_to_cart', function () {
		aiccCartVerifyChain = ( aiccCartVerifyChain || Promise.resolve() ).then( function () {
			var now = Date.now();
			while ( aiccPendingAtcClicks.length && ( now - aiccPendingAtcClicks[ 0 ].clickedAt ) > AICC_ATC_QUEUE_MAX_AGE_MS ) {
				aiccPendingAtcClicks.shift();
			}
			if ( ! aiccPendingAtcClicks.length ) { return; }

			return aiccFetchCartQtyByProduct().then( function ( currentQty ) {
				if ( ! currentQty ) { return; }

				// Oldest queued entry whose product genuinely shows an
				// increased quantity wins - not necessarily index 0, so a
				// real out-of-order completion still attributes correctly.
				for ( var i = 0; i < aiccPendingAtcClicks.length; i++ ) {
					var entry = aiccPendingAtcClicks[ i ];
					var before = aiccLastVerifiedCartQty[ entry.productId ] || 0;
					var after  = currentQty[ entry.productId ] || 0;
					if ( after > before ) {
						aiccPendingAtcClicks.splice( i, 1 );
						aiccLastVerifiedCartQty[ entry.productId ] = after;
						send( 'add_to_cart', {
							product_id: entry.productId,
							quantity:   entry.quantity,
						} );
						return;
					}
				}
				// No queued entry's product shows a real increase - a stray
				// or unrelated cart-invalidation signal (e.g. quantity
				// stepper, coupon apply). Do nothing rather than guess.
			} );
		} );
	} );

	// ---------------------------------------------------------------------------
	// Add to cart - non-AJAX form submit (Simple products without AJAX enabled,
	// or themes that disable AJAX add-to-cart).
	//
	// We listen on the form submit rather than button click so we can read the
	// final quantity value after any user edits.
	// ---------------------------------------------------------------------------

	$( document ).on( 'submit', 'form.cart', function () {
		var $form     = $( this );
		var productId = parseInt(
			$form.find( '[name="product_id"]' ).val() ||
			$form.find( 'button[name="add-to-cart"]' ).val() ||
			$form.find( 'input[name="add-to-cart"]' ).val() ||
			0,
			10
		);
		var qty = parseInt( $form.find( '[name="quantity"]' ).val() || 1, 10 );

		if ( productId ) {
			send( 'add_to_cart', {
				product_id: productId,
				quantity:   qty,
			} );
		}
	} );

	// ---------------------------------------------------------------------------
	// Remove from cart
	//
	// WooCommerce cart table rows contain an <a class="remove" data-product_id="...">
	// for each item. We capture the click before the navigation happens.
	// ---------------------------------------------------------------------------

	$( document ).on( 'click', 'a.remove[data-product_id]', function () {
		var productId = parseInt( $( this ).data( 'product_id' ) || 0, 10 );
		send( 'remove_from_cart', {
			product_id: productId || null,
		} );
	} );

	// ---------------------------------------------------------------------------
	// Init
	// ---------------------------------------------------------------------------

	$( function () {
		trackPageView();
	} );

} )( jQuery, window.aiccConfig );
