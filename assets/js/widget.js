/* Copilt Recommendations for WooCommerce - Storefront FBT bundle widget
 *
 * Multi-instance safe: initWidget() is called once per `.aicc-fbt` section
 * found on the page (currently that's always exactly one - product XOR
 * cart, each individually render-guarded server-side - but the DOM lookup
 * itself no longer assumes a single instance, since duplicate ids are
 * invalid HTML and a future widget location/shortcode could legitimately
 * put more than one on a page). All per-instance state (the widget/products
 * elements, the recommendation id, impression-sent flag, event listeners)
 * lives inside initWidget()'s own closure - nothing is shared across
 * instances except the page-wide `cfg` object (there is still only one
 * localized config per page today) and the stateless utility functions
 * below.
 */
( function () {
	'use strict';

	var cfg = window.aiccWidget;
	if ( ! cfg || ! cfg.productId ) {
		// Part 11 (independent review, lens A, P0): the most severe fail-
		// open gap found this round. If `window.aiccWidget` never gets set
		// (an ad-blocker/CSP blocking the inline localize-script data, a
		// defer/combine optimization plugin breaking the association, or
		// any other reason this whole IIFE never gets this far), AICC's own
		// placeholder markup renders `hidden` by default server-side (only
		// unhidden further down this file) and native recommendations were
		// already unconditionally hidden server-side too -- with nothing
		// past this point ever running to reveal them again. `cfg` may be
		// entirely absent here, so its `context` can't be read; reveal both
		// known contexts explicitly rather than guessing which page this
		// is -- harmless/no-op for whichever context has nothing suppressed.
		if ( cfg && cfg.debug ) console.warn( '[Copilt widget] missing widget config or source product id', cfg );
		revealNativeRecommendationsOnFailure( 'product' );
		revealNativeRecommendationsOnFailure( 'cart' );
		return;
	}

	var t = cfg.strings || {};
	var maxVisibleItems = parseInt( cfg.maxVisibleItems || 5, 10 );
	if ( isNaN( maxVisibleItems ) || maxVisibleItems < 1 ) maxVisibleItems = 5;

	// ─── Confidence-tiered placement engine constants (Adaptive Widget
	// Integration Phase 2) - declared here, before onReady() is ever called,
	// deliberately: onReady() (defined further down) can invoke initWidget()
	// SYNCHRONOUSLY, during this same top-to-bottom script execution, if
	// document.readyState has already left "loading" by the time this script
	// runs. A `var` declared further down the file would still be `undefined`
	// at that point (hoisting only creates the binding, not the assignment) -
	// see onReady()'s own comment for why a footer-enqueued script is USUALLY
	// still mid-parse (readyState "loading") in a real browser, deferring
	// that call until DOMContentLoaded, but nothing here should depend on
	// that being true in every environment.
	var AICC_MAX_SCAN_NODES    = 60;   // bounded traversal - never walk an unbounded DOM (§7)
	var AICC_CONFIDENCE_HIGH   = 0.6;
	var AICC_CONFIDENCE_MEDIUM = 0.35;
	var AICC_MIN_WIDTH_FRACTION = 0.8; // a cart placement candidate must be >=80% as wide as the Woo content region to count as "full usable width"
	var AICC_LAYOUT_WIDE_PX    = 800;  // mirrors widget.css's @container breakpoints - diagnostic only, never drives layout itself
	var AICC_LAYOUT_MEDIUM_PX  = 480;
	var AICC_RELOCATE_DEBOUNCE_MS = 200;  // coalesce a burst of mutations into one trailing run
	var AICC_RELOCATE_MAX_WAIT_MS = 2000; // never let continuous churn defer relocation indefinitely
	var AICC_RELOCATE_MIN_GAP_MS  = 1000; // never re-run more often than this under sustained periodic churn

	// Documented scoring weights (Phase 2 §3): no single signal is a hard
	// gate, and price/currency text is deliberately worth less than
	// structural/Woo-specific signals - an unknown store may hide price, use
	// "request a quote", show zero-priced products, or lazy-load images.
	var AICC_SCORE_WEIGHTS = {
		wooKnownMarker:    3,
		repeatedPermalink: 3,
		eachHasLink:       1,
		eachHasImage:      1,
		priceLikeText:     2,
		precedingHeading:  1,
	};
	var AICC_SCORE_MAX = 11; // sum of AICC_SCORE_WEIGHTS

	// '.summary.entry-summary' (WooCommerce's own unconditional summary-box
	// wrapper - content-single-product.php) is last-resort: independent
	// review found an out-of-stock/unpurchasable simple product renders NO
	// form.cart and NO add-to-cart button at all (verified against WC core's
	// own add-to-cart/simple.php, which returns early when !is_purchasable()),
	// so the three add-to-cart-based selectors alone left every such page
	// with zero anchor candidates and an automatic Tier C/D fallback
	// regardless of theme quality.
	var PRODUCT_ANCHOR_SELECTORS = [ 'form.cart', 'form[class*="cart"]', '.single_add_to_cart_button', '[data-product_id]', '.summary.entry-summary' ];
	var PRODUCT_LANDMARK_FALLBACK_SELECTORS = [
		// Legacy Tier-C selectors, kept - still the best signal when present.
		'.woocommerce-tabs', '.product .woocommerce-tabs', '.wc-tabs-wrapper', '.woocommerce-Tabs-panel',
		// Underscores (_s) starter-theme lineage landmarks - shared by a very
		// large fraction of independently-built themes (including many that
		// never fire WooCommerce's own template hooks), so this is a
		// structural/ecosystem signal, not a theme-specific one.
		'main', '[role="main"]', '#primary', '#main', '.site-main', '.content-area',
	];

	var CART_ITEMS_SELECTORS  = [ 'table.cart', '.shop_table.cart', '.wc-block-cart-items', '.wc-block-cart__main' ];
	var CART_TOTALS_SELECTORS = [ '.cart_totals', '.wc-block-cart__totals', '.wc-block-cart__sidebar' ];
	// Plain class selectors, not [class*="..."] substring matches - verified
	// live necessary: Cart Block's own BEM sub-elements are literally named
	// `wc-block-cart__main` / `wc-block-cart__sidebar`, both of which contain
	// "wc-block-cart" as a SUBSTRING, so an attribute substring selector
	// matched the narrow totals sidebar itself instead of the real outer
	// wrapper. A class selector only matches a distinct class token, so
	// `.wc-block-cart` matches just the actual Cart Block root.
	var CART_SEMANTIC_REGION_SELECTORS = [ '.woocommerce', '.wc-block-cart' ];
	var CART_LANDMARK_FALLBACK_SELECTORS = [
		'.cart-content-wrapper', '.wc-block-cart', '.woocommerce-cart',
		'main', '[role="main"]', '#primary', '#main', '.site-main', '.content-area',
	];

	// ─── Consent gate (generic WP Consent API) ───────────────────────────────
	// Gates ONLY the impression/click analytics beacons (sendEvent/sendClick
	// below) -- never recommendation rendering or the Add-to-Cart mutation
	// itself, both of which must keep working regardless of visitor consent.
	// Duplicated from tracker.js rather than shared (this file has no build
	// step / shared-module system; each asset is a self-contained IIFE) --
	// same logic, same rationale: the API's own wp_has_consent() fails OPEN
	// when no consent-management plugin has registered a real consent type,
	// which is not a safe default for a non-essential tracking beacon.
	function aiccHasConsent( category ) {
		if ( typeof window.wp_has_consent !== 'function' ) {
			return false;
		}
		var consentType = ( typeof window.wp_consent_type !== 'undefined' )
			? window.wp_consent_type
			: window.wp_fallback_consent_type;
		if ( ! consentType ) {
			return false;
		}
		if ( ! window.wp_has_consent( category ) ) {
			return false;
		}
		// WordPress.org build (aiccConsentPolicy.strict, set by AICC_Tracker::localize_consent_policy()): wp_has_consent() is true under an opt-out consent type before
		// the shopper has done anything, so only the shopper's recorded "allow" (the WP Consent API cookie "<prefix>_<category>") counts. Elsewhere: no extra condition.
		var policy = window.aiccConsentPolicy;
		if ( policy && policy.strict ) {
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
		return true;
	}

	// ─── Product name link click tracking (global, instance-agnostic) ───────
	// Delegated once at the document level rather than per instance: every
	// piece of information it needs (recommendation id, target product id)
	// comes from data attributes on the clicked link itself, never from
	// per-instance closure state, so one listener safely covers any number
	// of widget instances. Fires in capture phase so the click is recorded
	// even if something else stops bubbling. sendBeacon is fire-and-forget
	// and survives page unload, so no e.preventDefault() delay is needed
	// for navigation.

	// Stage 6 compatibility fix: this document-level listener must only ever
	// be attached once per page, regardless of how many times this whole
	// script executes (a caching/optimization plugin duplicating the
	// enqueued script tag, or a theme/plugin conflict double-registering
	// the handle) -- attaching it twice would fire the click-tracking
	// payload twice per real click. Deliberately script-level (not
	// per-node) since this one listener already covers every widget
	// instance via delegation -- see initWidget()'s own per-node guard
	// below for why THAT one is scoped differently: a page-builder/AJAX
	// mechanism that re-executes this script to initialize a NEW widget
	// instance must still be able to do so, which a script-level guard on
	// the whole file would silently prevent (found by independent review).
	if ( ! window.__aiccWidgetClickListenerAttached ) {
		window.__aiccWidgetClickListenerAttached = true;
		document.addEventListener( 'click', function ( e ) {
			var link = e.target.closest( '.aicc-fbt__name-link' ) || e.target.closest( '.aicc-fbt__options-link' );
			if ( ! link ) return;

			var recIdAttr = link.getAttribute( 'data-recommendation-id' );
			var targetId  = link.getAttribute( 'data-recommended-external-product-id' );
			if ( ! recIdAttr || ! targetId ) return;

			var payload = {
				recommendation_id:               recIdAttr,
				visitor_id:                      getCookie( 'aci_vid' ),
				session_id:                      getCookie( 'aci_sid' ),
				source_external_product_id:      cfg.productId,
				recommended_external_product_id: targetId,
			};

			if ( cfg.debug ) {
				console.log( '[Copilt widget] name link clicked → product', targetId );
				console.log( '[Copilt widget] click payload', payload );
			}

			sendClick( cfg.apiBase + '/recommendation-click', payload );
			// Navigation proceeds naturally.
		}, true );
	}

	// ─── Instance bootstrap ───────────────────────────────────────────────────

	onReady( function () {
		var roots = document.querySelectorAll( '.aicc-fbt' );
		if ( ! roots.length ) {
			// Part 11 (independent review, lens A, P0): AICC's own markup can
			// be absent from the DOM it was server-rendered into (a caching/
			// optimization plugin stripping hidden elements, a theme/plugin
			// removing it, a template edge case) while native-recommendation
			// suppression was still applied server-side unconditionally on
			// the assumption AICC would render. With no `.aicc-fbt` root at
			// all, nothing below this point would ever run to reveal native
			// content again -- this was a real, undefended fail-open gap.
			if ( cfg.debug ) console.warn( '[Copilt widget] no widget placeholder found on page' );
			revealNativeRecommendationsOnFailure( cfg.context || 'product' );
			return;
		}
		roots.forEach( function ( root ) {
			// Fail-open invariant, last resort: initWidget() has no internal
			// try/catch of its own (a real, disclosed limitation - see
			// docs/adaptive-widget-integration-architecture.md §13). If it
			// throws for any reason before reaching its own failure paths
			// (Tier D, hideSkeleton()), native recommendations that were
			// hidden server-side under "AI-only" on the assumption AICC
			// would succeed must still not be left hidden with nothing shown
			// in their place.
			try {
				initWidget( root );
			} catch ( e ) {
				if ( cfg.debug ) console.error( '[Copilt widget] initWidget() failed unexpectedly:', e );
				revealNativeRecommendationsOnFailure( cfg.context || 'product' );
			}
		} );
	} );

	// ─── Back/forward cache ────────────────────────────────────────────────────
	// A page entering the BFCache is frozen exactly as the shopper last saw it. If AICC's widget were visible
	// then, Back would paint that stale snapshot -- recommendations and live bundle/cart controls for an
	// entitlement that may be gone -- with no validation at all. So: when the page is entering the BFCache
	// (pagehide, persisted) scrub everything the shopper could see or click and collapse the wrapper; on a
	// BFCache restore (pageshow, persisted) run the SAME hidden-until-success flow as a first load. Entitled
	// -> fresh successful response -> reveal; refused/failed -> nothing, and native recommendations return.
	// Neither disables the BFCache nor reloads the page, and a normal (non-persisted) unload is untouched.
	function suspendWidgetForBfcache( widget ) {
		widget.__aiccGen = ( widget.__aiccGen || 0 ) + 1; // invalidates any in-flight request of this page life
		if ( widget.__aiccAbort ) {
			try { widget.__aiccAbort.abort(); } catch ( e ) { /* nothing to abort */ }
			widget.__aiccAbort = null;
		}
		if ( widget.__aiccIO ) { widget.__aiccIO.disconnect(); widget.__aiccIO = null; }
		if ( widget.__aiccRO ) { widget.__aiccRO.disconnect(); widget.__aiccRO = null; }
		widget.hidden = true;
		widget.classList.remove( 'aicc-fbt--reveal' );
		widget.querySelectorAll( '.aicc-fbt__actions, .aicc-fbt__msg, .aicc-fbt__commerce-cta' ).forEach( function ( el ) {
			el.remove();
		} );
		var products = widget.querySelector( '.aicc-fbt__products' );
		if ( products && products.parentNode ) {
			// A shallow clone drops the product rows AND every listener wired to the old node.
			var fresh = products.cloneNode( false );
			fresh.setAttribute( 'aria-busy', 'true' );
			products.parentNode.replaceChild( fresh, products );
		}
		var wrap = widget.closest( '.aicc-fbt-wrap' );
		if ( wrap ) {
			wrap.setAttribute( 'data-aicc-state', 'pending' );
			wrap.removeAttribute( 'aria-hidden' ); // a Tier-D hide of the previous life must not hide a widget that now places fine
		}
		delete widget.dataset.aiccInitialized;
	}

	window.addEventListener( 'pagehide', function ( e ) {
		if ( ! e.persisted ) return;
		document.querySelectorAll( '.aicc-fbt' ).forEach( suspendWidgetForBfcache );
	} );

	window.addEventListener( 'pageshow', function ( e ) {
		if ( ! e.persisted ) return;
		document.querySelectorAll( '.aicc-fbt' ).forEach( function ( root ) {
			if ( root.dataset.aiccInitialized ) return; // only widgets that were scrubbed
			try {
				initWidget( root );
			} catch ( err ) {
				if ( cfg.debug ) console.error( '[Copilt widget] re-init after BFCache restore failed:', err );
				revealNativeRecommendationsOnFailure( cfg.context || 'product' );
			}
		} );
	} );

	function initWidget( widget ) {
		// Per-node guard (not script-level): lets a legitimate second script
		// execution correctly initialize a NEW .aicc-fbt instance inserted
		// later (e.g. by a page-builder/AJAX refresh) while still skipping
		// an instance this exact node already went through -- the failure
		// mode a page-global "whole script already ran" flag would silently
		// create (found by independent review of an earlier version of
		// this guard).
		if ( widget.dataset.aiccInitialized ) {
			if ( cfg.debug ) console.log( '[Copilt widget] instance already initialized, skipping', widget );
			return;
		}
		widget.dataset.aiccInitialized = '1';
		// First-view render model: the wrapper is born collapsed (data-aicc-state="pending") and stays that
		// way -- no gap, no skeleton, nothing visible -- until a SUCCESSFUL, entitled response has been
		// rendered into it (revealWidget). A refused (402), empty or failed response never shows anything.
		var wrapNode = widget.closest( '.aicc-fbt-wrap' );
		// Generation token: a BFCache scrub (suspendWidgetForBfcache) bumps it, so a request still in flight
		// from the page's previous life can never reveal or render into the freshly scrubbed widget.
		var initGen = ( widget.__aiccGen = ( widget.__aiccGen || 0 ) + 1 );
		function isCurrentInit() { return widget.__aiccGen === initGen; }

		var container = widget.querySelector( '.aicc-fbt__products' );
		if ( ! container ) {
			// Part 11 (independent review, lens A, P1): a plain `return` here
			// is not caught by the try/catch around this call (nothing
			// throws) -- without an explicit reveal, this silently left
			// native recommendations hidden with AICC rendering nothing in
			// their place.
			if ( cfg.debug ) console.warn( '[Copilt widget] widget instance missing its products container', widget );
			revealNativeRecommendationsOnFailure( cfg.context || 'product' );
			return;
		}

		if ( cfg.debug ) {
			console.log( '[Copilt widget] widget placeholder found', {
				context: cfg.context || 'product',
				productId: cfg.productId,
			} );
		}

		var recId          = 'fbt_' + aiccGenerateUUID();
		var impressionSent = false;

		detectTheme();
		var safelyPlaced = relocateWidget();
		if ( ! safelyPlaced ) {
			// Tier D fired - no safe placement exists anywhere on this page.
			// Don't fetch recommendations for a widget that will never be
			// shown (also avoids an unnecessary Backend call).
			return;
		}

		// Keep the diagnostic layout attribute (§12) live across viewport/
		// container resizes - this never drives layout itself (CSS container
		// queries do that; see widget.css), it only mirrors it for diagnosis.
		if ( typeof ResizeObserver === 'function' ) {
			var wrapEl = widget.closest( '.aicc-fbt-wrap' ) || widget;
			if ( widget.__aiccRO ) widget.__aiccRO.disconnect();
			widget.__aiccRO = new ResizeObserver( function () { updateLayoutDiagnostic( wrapEl ); } );
			widget.__aiccRO.observe( wrapEl );
		}

		// ─── Fetch recommendations ────────────────────────────────────────────

		container.setAttribute( 'aria-busy', 'true' ); // assistive tech only; nothing is visible while pending

		var fetchUrl = appendQueryParam(
			appendQueryParam(
				cfg.apiBase + '/recommendations/' + encodeURIComponent( cfg.productId ),
				'limit=' + encodeURIComponent( maxVisibleItems )
			),
			'context=' + encodeURIComponent( cfg.context || 'product' )
		);
		// Bracket notation is required here: PHP's own query-string parsing
		// (unlike the backend's FastAPI/Starlette layer, which accepts a
		// bare repeated key) only collects a repeated key into an array
		// when it ends in "[]" -- without it, PHP keeps just the LAST
		// value as a scalar, which this route's own array-typed arg
		// schema then correctly (but confusingly, if you don't know this)
		// treats as invalid input and drops entirely.
		( cfg.excludeProductIds || [] ).forEach( function ( id ) {
			fetchUrl += '&cart_product_ids[]=' + encodeURIComponent( id );
		} );

		// Bounded: a stalled request must not leave native recommendations hidden (and nothing in their
		// place) forever -- after the timeout this is exactly a failed response: nothing is shown and the
		// natives come back.
		var fetchCtl   = typeof AbortController === 'function' ? new AbortController() : null;
		var fetchTimer = fetchCtl ? setTimeout( function () { fetchCtl.abort(); }, 10000 ) : null;
		widget.__aiccAbort = fetchCtl;
		fetch( fetchUrl, {
			method:  'GET',
			headers: { 'X-WP-Nonce': cfg.nonce },
			signal:  fetchCtl ? fetchCtl.signal : undefined,
		} )
			.then( function ( res ) { if ( fetchTimer ) clearTimeout( fetchTimer ); return res.json(); } )
			.then( function ( payload ) {
				if ( ! isCurrentInit() ) return; // answered after a BFCache scrub: this page life is over
				if ( Array.isArray( payload ) ) {
					renderLegacyItems( payload );
					return;
				}

				if ( payload && typeof payload === 'object' && payload.mode ) {
					renderV2Response( payload );
					return;
				}

				if ( cfg.debug ) console.warn( '[Copilt widget] recommendations response was neither an array nor a mode payload', payload );
				hideSkeleton();
			} )
			.catch( function ( err ) {
				if ( fetchTimer ) clearTimeout( fetchTimer );
				if ( ! isCurrentInit() ) return;
				hideSkeleton();
				if ( cfg.debug ) console.warn( '[Copilt widget] fetch error:', err );
			} );

		// ─── Legacy (v1) response handling -- byte-for-byte unchanged ───────

		function renderLegacyItems( items ) {
			var excludeIds = ( cfg.excludeProductIds || [] ).map( function ( id ) { return String( id ); } );
			if ( cfg.includeSource ) {
				excludeIds.push( String( cfg.productId ) );
			}
			var filtered = items.filter( function ( item ) {
				return excludeIds.indexOf( String( item.external_product_id ) ) === -1;
			} );

			if ( cfg.debug && items.length !== filtered.length ) {
				console.warn( '[Copilt widget] removed ' + ( items.length - filtered.length ) + ' duplicate/source recommendation(s)' );
			}

			if ( filtered.length === 0 ) {
				if ( cfg.debug ) console.log( '[Copilt widget] no FBT items for product', cfg.productId );
				showEmptyState();
				return;
			}

			var slotsForRecommendations = cfg.includeSource ? maxVisibleItems - 1 : maxVisibleItems;
			var legacyShown = filtered.slice( 0, Math.max( 0, slotsForRecommendations ) );
			if ( allCoPurchaseBacked( legacyShown ) ) {
				setHeader( str( 'title', 'Frequently Bought Together' ), str( 'subtitle', 'Customers often purchase these products together.' ) );
			} else {
				setHeader( str( 'relatedTitle', 'You might also like' ), str( 'relatedSubtitle', 'Related products from this store.' ) );
			}
			render( legacyShown );
			// render() has already revealed the widget (revealWidget) now that it is fully built
			observeImpression();

			if ( cfg.debug ) {
				console.log( '[Copilt widget] bundle widget rendered with', Math.min( filtered.length, slotsForRecommendations ), 'recommended products' );
			}
		}

		// ─── v2 mode-aware response handling (B9.5, RFC §21.2) ──────────────
		// `payload.products` here has already been enriched and locally
		// revalidated server-side (PHP: enrich_and_revalidate_v2_products())
		// against the live WooCommerce catalog, and shaped identically to a
		// legacy item -- so the existing render()/itemRow()/wireBundle()
		// bundle-selection pipeline below renders it with no changes of its
		// own for the three candidate-bearing modes. Only the header copy
		// and (for commerce_cta) the markup itself differ per mode.
		function renderV2Response( payload ) {
			if ( 'commerce_cta' === payload.mode ) {
				renderCommerceCta();
				return;
			}

			// recommendation / merchandising / discovery -- all three are
			// guaranteed non-empty here (the PHP relay never forwards a
			// candidate-bearing mode with zero survivors; it falls back to
			// legacy instead), but this is asserted, not merely assumed.
			var items = payload.products || [];
			if ( items.length === 0 ) {
				if ( cfg.debug ) console.warn( '[Copilt widget] v2 payload had a candidate-bearing mode with no products -- hiding rather than rendering an empty state the contract forbids', payload );
				showEmptyState();
				return;
			}

			var slotsForRecommendations = cfg.includeSource ? maxVisibleItems - 1 : maxVisibleItems;
			var shown                   = items.slice( 0, Math.max( 0, slotsForRecommendations ) );

			// The recommendation tier also carries category matches, merchant pins and cross-sells, not only real
			// co-purchases: "Frequently Bought Together" is claimed only when every product shown is backed by one.
			var headerKey = 'recommendation' === payload.mode
				? ( allCoPurchaseBacked( shown ) ? { title: 'title', subtitle: 'subtitle' } : { title: 'relatedTitle', subtitle: 'relatedSubtitle' } )
				: 'merchandising' === payload.mode
					? { title: 'merchandisingTitle', subtitle: 'merchandisingSubtitle' }
					: { title: 'discoveryTitle', subtitle: 'discoverySubtitle' };

			setHeader(
				str( headerKey.title, 'relatedTitle' === headerKey.title ? 'You might also like' : 'Frequently Bought Together' ),
				str( headerKey.subtitle, 'relatedSubtitle' === headerKey.subtitle ? 'Related products from this store.' : 'Customers often purchase these products together.' )
			);

			render( shown );
			observeImpression();

			if ( cfg.debug ) {
				console.log( '[Copilt widget] v2 widget rendered, mode=' + payload.mode + ', products=' + items.length );
			}
		}

		// commerce_cta: a real, successful zero-product commerce decision
		// (RFC §21.2) -- never hidden, never a fabricated product, never
		// relabeled as a recommendation. No bundle/checkbox UI applies
		// (there is nothing to select), so this renders its own small,
		// honest panel with a single navigation action instead of calling
		// render()/wireBundle().
		function renderCommerceCta() {
			clearDynamicUi();
			setHeader( str( 'commerceCtaTitle', 'Explore more products' ), str( 'commerceCtaSubtitle', 'Take a look at everything this store has to offer.' ) );

			container.innerHTML = '';
			container.removeAttribute( 'aria-busy' );

			var ctaEl = document.createElement( 'div' );
			ctaEl.className = 'aicc-fbt__commerce-cta';
			ctaEl.innerHTML = '<a class="aicc-fbt__commerce-cta-btn button alt" href="' + attr( safeUrl( cfg.shopUrl ) || '/' ) + '">'
				+ html( str( 'commerceCtaButton', 'Browse products' ) ) + '</a>';
			widget.appendChild( ctaEl );

			var brandEl = widget.querySelector( '.aicc-fbt__brand' );
			if ( brandEl ) widget.appendChild( brandEl );

			revealWidget();

			if ( cfg.debug ) console.log( '[Copilt widget] commerce_cta rendered (zero products, honest navigation action)' );
		}

		// True only when EVERY product shown carries a real co-purchase source ('fbt' from the legacy engine,
		// 'fbt_high_confidence' from the v2 history provider). A missing or any other source (category_fallback,
		// merchant_pin, ...) is not evidence of co-purchase, so the "bought together" heading is not used.
		function allCoPurchaseBacked( list ) {
			if ( ! list.length ) return false;
			for ( var i = 0; i < list.length; i++ ) {
				var src = list[ i ] && list[ i ].recommendation_source;
				if ( 'fbt' !== src && 'fbt_high_confidence' !== src ) return false;
			}
			return true;
		}

		function setHeader( titleText, subtitleText ) {
			var titleEl    = widget.querySelector( '.aicc-fbt__title' );
			var subtitleEl = widget.querySelector( '.aicc-fbt__subtitle' );
			if ( titleEl )    titleEl.textContent    = titleText;
			if ( subtitleEl ) subtitleEl.textContent = subtitleText;
			// The server renders the accessible names from the default heading; keep them equal to what is visible,
			// so a screen reader never announces "Frequently Bought Together" over a neutral heading.
			widget.setAttribute( 'aria-label', titleText );
			var productsEl = widget.querySelector( '.aicc-fbt__products' );
			if ( productsEl ) productsEl.setAttribute( 'aria-label', titleText );
		}

		// ─── Render ───────────────────────────────────────────────────────────

		function render( items ) {
			clearDynamicUi();

			var frag = '';
			rowData = {};

			if ( cfg.includeSource ) {
				// Product-page source row: checked and locked by default.
				// A variable source product cannot be added without the shopper's choice (and may be
				// unavailable): the row says so instead of promising a one-click add.
				frag += rememberRow( {
					externalId:  cfg.productId,
					name:        cfg.sourceName     || '',
					price:       cfg.sourcePrice    !== undefined ? cfg.sourcePrice : null,
					priceMin:    cfg.sourcePriceMin !== undefined ? cfg.sourcePriceMin : null,
					priceMax:    cfg.sourcePriceMax !== undefined ? cfg.sourcePriceMax : null,
					imageUrl:    cfg.sourceImageUrl || '',
					permalink:   '',
					pairCount:   null,
					isSource:    true,
					addState:    cfg.sourceAddState || 'addable',
					productType: cfg.sourceType || '',
					variationId: cfg.sourceVariationId || '',
				} );
			}

			// Recommended products start unchecked; shopper opts in manually.
			items.forEach( function ( item ) {
				frag += rememberRow( {
					externalId:  item.external_product_id,
					name:        item.name,
					price:       item.price !== undefined ? item.price : null,
					priceMin:    item.price_min !== undefined ? item.price_min : null,
					priceMax:    item.price_max !== undefined ? item.price_max : null,
					imageUrl:    item.image_url  || '',
					permalink:   item.permalink  || '',
					pairCount:   item.pair_count,
					recSource:   item.recommendation_source || '',
					isSource:    false,
					checked:     false,
					addState:    item.add_state || 'addable',
					productType: item.product_type || '',
					variationId: item.variation_id || '',
				} );
			} );

			container.innerHTML = frag;

			// Actions row - appended directly to widget (outside the products list).
			var actionsEl = document.createElement( 'div' );
			actionsEl.className = 'aicc-fbt__actions';
			actionsEl.innerHTML =
				'<div class="aicc-fbt__total">'
				+   '<div class="aicc-fbt__total-label">' + html( str( 'bundleTotal', 'Bundle total' ) ) + '</div>'
				+   '<strong class="aicc-fbt__total-amount" aria-live="polite"></strong>'
				+ '</div>'
				+ '<button class="aicc-fbt__add-btn button alt" type="button">' + html( str( 'addToCart', 'Add to cart' ) ) + '</button>'
				+ '<span class="aicc-fbt__validation" role="status" hidden>' + html( str( 'selectAtLeastOne', 'Select at least one product' ) ) + '</span>';
			widget.appendChild( actionsEl );

			applyBtnTheme();

			var msgEl = document.createElement( 'div' );
			msgEl.className = 'aicc-fbt__msg';
			msgEl.setAttribute( 'role', 'status' );
			msgEl.hidden    = true;
			widget.appendChild( msgEl );

			// Brand signature is static PHP-rendered markup (present since first
			// paint, untouched by clearDynamicUi()) - re-append it last so it stays
			// after the actions/message rows we just (re)built above. appendChild
			// on an existing node moves it rather than duplicating it.
			var brandEl = widget.querySelector( '.aicc-fbt__brand' );
			if ( brandEl ) widget.appendChild( brandEl );

			container.removeAttribute( 'aria-busy' );
			updateTotal();
			wireBundle();
			revealWidget();
			restorePendingNotice();
		}

		// Row facts by external product id, so a row can be re-rendered in a new state after a partial result.
		var rowData = {};
		function rememberRow( o ) {
			rowData[ String( o.externalId ) ] = o;
			return itemRow( o );
		}

		function tpl( text, map ) {
			return String( text ).replace( /\{(\w+)\}/g, function ( m, k ) { return map && map[ k ] !== undefined ? map[ k ] : m; } );
		}

		function itemRow( o ) {
			// 'addable' = one click is enough; 'options' = the shopper has to choose on the product page (variable,
			// grouped, external ...); 'unavailable' = cannot be bought right now. Only 'addable' rows are part of
			// the bundle (checkbox, count, total, Add button).
			var state      = o.addState || 'addable';
			var selectable = 'addable' === state;
			var priceNum  = o.price !== null && o.price !== undefined ? parseFloat( o.price ) : null;
			var validPrice = priceNum !== null && ! isNaN( priceNum );
			var priceAttr  = validPrice && selectable ? ' data-price="' + priceNum + '"' : '';
			var isChecked  = selectable && ( o.isSource || o.checked );
			var itemClass  = 'aicc-fbt__item'
				+ ( o.isSource ? ' aicc-fbt__item--source' : '' )
				+ ( isChecked ? ' aicc-fbt__item--selected' : '' )
				+ ( o.inCart ? ' aicc-fbt__item--added' : '' )
				+ ( 'options' === state ? ' aicc-fbt__item--options' : '' )
				+ ( 'unavailable' === state ? ' aicc-fbt__item--unavailable' : '' );
			var hintId = 'aicc-fbt-hint-' + String( o.externalId ).replace( /[^A-Za-z0-9_-]/g, '' ) + ( o.isSource ? '-src' : '' );

			var s = '<div class="' + itemClass + '" data-external-product-id="' + attr( o.externalId ) + '" data-add-state="' + attr( state ) + '">';
			s += selectable ? '<label class="aicc-fbt__check-label">' : '<div class="aicc-fbt__check-label aicc-fbt__check-label--static">';

			// Checkbox - explicit aria-label so it stays named even without an image. Rows that are not part of
			// the bundle (needs options / unavailable) have no checkbox at all: nothing can be "selected" that
			// the Add button would then have to skip.
			if ( selectable ) {
				s += '<input type="checkbox" class="aicc-fbt__checkbox"'
					+ ' value="' + attr( o.externalId ) + '"'
					+ ' data-external-product-id="' + attr( o.externalId ) + '"'
					+ ( o.variationId ? ' data-variation-id="' + attr( o.variationId ) + '"' : '' )
					+ ' aria-label="' + attr( o.name ) + '"'
					+ priceAttr
					+ ( ! o.isSource ? ' data-recommendation-id="' + attr( recId ) + '"' : '' )
					+ ( o.isSource ? ' disabled aria-disabled="true"' : '' )
					+ ( isChecked ? ' checked' : '' ) + '>';
			}

			// Thumbnail -- safeUrl() rejects a dangerous scheme (e.g.
			// a script-scheme URL) before it ever reaches a src attribute, same as
			// the permalink href below. attr() alone only escapes HTML
			// special characters, never validates the scheme, so both
			// backend-and-legacy-sourced URLs go through this check.
			var imageUrl = safeUrl( o.imageUrl );
			s += '<div class="aicc-fbt__thumb' + ( ! imageUrl ? ' aicc-fbt__thumb--empty' : '' ) + '">';
			if ( imageUrl ) {
				s += '<img class="aicc-fbt__img" src="' + attr( imageUrl ) + '" alt="' + attr( o.name ) + '" loading="lazy" width="96" height="96">';
			}
			s += '</div>';

			// Label closes here - info is a sibling, NOT inside the label.
			// This prevents label-activation from firing when the name link is clicked.
			s += selectable ? '</label>' : '</div>';

			// Info (outside label - name link navigates without toggling the checkbox)
			s += '<div class="aicc-fbt__info">';
			var permalink = safeUrl( o.permalink );
			if ( permalink && ! o.isSource ) {
				s += '<a class="aicc-fbt__name-link"'
					+ ' href="' + attr( permalink ) + '"'
					+ ' data-recommendation-id="' + attr( recId ) + '"'
					+ ' data-recommended-external-product-id="' + attr( o.externalId ) + '"'
					+ '>' + html( o.name ) + '</a>';
			} else {
				s += '<span class="aicc-fbt__name">' + html( o.name ) + '</span>';
			}
			var rangeOk = o.priceMin !== null && o.priceMin !== undefined && o.priceMax !== null && o.priceMax !== undefined
				&& parseFloat( o.priceMax ) > parseFloat( o.priceMin );
			if ( rangeOk && ! selectable ) {
				s += '<span class="aicc-fbt__price">' + html( tpl( str( 'priceFrom', 'From {price}' ), { price: formatPrice( parseFloat( o.priceMin ) ) } ) ) + '</span>';
			} else if ( validPrice ) {
				s += '<span class="aicc-fbt__price">' + html( formatPrice( priceNum ) ) + '</span>';
			}
			if ( 'options' === state ) {
				s += '<span class="aicc-fbt__hint" id="' + attr( hintId ) + '">'
					+ html( o.isSource ? str( 'optionsHere', 'Choose options in the product form above' ) : ( 'external' === o.productType ? str( 'viewHint', 'Not part of the bundle: view it on its page' ) : str( 'optionsHint', 'Not part of the bundle: choose options on its page' ) ) )
					+ '</span>';
				var optLink = safeUrl( o.permalink );
				if ( optLink && ! o.isSource ) {
					var external = 'external' === o.productType;
					s += '<a class="aicc-fbt__options-link"'
						+ ' href="' + attr( optLink ) + '"'
						+ ' aria-describedby="' + attr( hintId ) + '"'
						+ ' aria-label="' + attr( tpl( external ? str( 'viewProductFor', 'View {name}' ) : str( 'chooseOptionsFor', 'Choose options for {name}' ), { name: o.name } ) ) + '"'
						+ ' data-recommendation-id="' + attr( recId ) + '"'
						+ ' data-recommended-external-product-id="' + attr( o.externalId ) + '"'
						+ '>' + html( external ? str( 'viewProduct', 'View product' ) : str( 'chooseOptions', 'Choose options' ) ) + '</a>';
				}
			} else if ( 'unavailable' === state ) {
				s += '<span class="aicc-fbt__hint aicc-fbt__hint--unavailable" id="' + attr( hintId ) + '">' + html( str( 'unavailable', 'Currently unavailable' ) ) + '</span>';
			}
			if ( o.inCart ) {
				s += '<span class="aicc-fbt__hint aicc-fbt__hint--added">' + html( str( 'inCart', 'In your cart' ) ) + '</span>';
			}
			// Debug info goes to console only - never shown to shoppers.
			if ( cfg.debug && ! o.isSource ) {
				console.log( '[Copilt widget] item:', o.name,
					'| source:', o.recSource || '-',
					'| pairs:', o.pairCount != null ? o.pairCount : '-' );
			}
			s += '</div>'; // .aicc-fbt__info

			s += '</div>'; // .aicc-fbt__item
			return s;
		}

		// ─── Price total ──────────────────────────────────────────────────────

		function updateTotal() {
			var el = widget.querySelector( '.aicc-fbt__total-amount' );
			if ( ! el ) return;
			var total = 0;
			container.querySelectorAll( '.aicc-fbt__checkbox' ).forEach( function ( cb ) {
				if ( cb.checked ) {
					var p = parseFloat( cb.getAttribute( 'data-price' ) || '0' );
					if ( ! isNaN( p ) ) total += p;
				}
			} );
			el.textContent = formatPrice( total );
		}

		// ─── Bundle interactions ──────────────────────────────────────────────

		function updateButtonState() {
			var btn    = widget.querySelector( '.aicc-fbt__add-btn' );
			var msgEl  = widget.querySelector( '.aicc-fbt__validation' );
			var count  = container.querySelectorAll( '.aicc-fbt__checkbox:checked' ).length;
			var hasAny = count > 0;
			if ( btn ) {
				btn.disabled = ! hasAny;
				if ( hasAny ) {
					btn.textContent = count === 1
						? str( 'addOne', 'Add 1 product to cart' )
						: strCount( 'addMany', 'Add {count} products to cart', count ).replace( '{count}', count );
				} else {
					btn.textContent = str( 'addToCart', 'Add to cart' );
				}
			}
			if ( msgEl ) msgEl.hidden = hasAny;
		}

		function wireBundle() {
			// Checkbox changes → reflect row selection, recalculate total and button state.
			container.addEventListener( 'change', function ( e ) {
				if ( e.target.classList.contains( 'aicc-fbt__checkbox' ) ) {
					var row = e.target.closest( '.aicc-fbt__item' );
					if ( row ) {
						row.classList.toggle( 'aicc-fbt__item--selected', e.target.checked );
					}
					updateTotal();
					updateButtonState();
					if ( cfg.debug ) {
						console.log( '[Copilt widget] selection changed → selected IDs:', selectedIds() );
					}
				}
			} );

			updateButtonState();

			var btn = widget.querySelector( '.aicc-fbt__add-btn' );
			if ( ! btn ) return;

			btn.addEventListener( 'click', function () {
				// The whole synchronous body is wrapped in try/catch on purpose:
				// an uncaught exception thrown here (before fetch() is ever
				// reached) would otherwise abort the click handler completely
				// silently - no request sent, no error shown, button possibly
				// left stuck disabled - which is indistinguishable from "nothing
				// happens" to the shopper. Any failure from this point on, sync
				// or async, is guaranteed to either add the products or show a
				// visible error; it must never do neither.
				try {
					var ids = selectedIds();
					if ( ids.length === 0 ) return;

					// Calculate total of selected products.
					var totalValue = 0;
					container.querySelectorAll( '.aicc-fbt__checkbox:checked' ).forEach( function ( cb ) {
						var p = parseFloat( cb.getAttribute( 'data-price' ) || '0' );
						if ( ! isNaN( p ) ) totalValue += p;
					} );
					totalValue = Math.round( totalValue * 100 ) / 100;

					// One id per bundle attempt, re-used if the same selection has to be retried (a lost
					// response): the server returns the first result instead of adding the products twice.
					var items = selectedItems();
					var sig   = JSON.stringify( items );
					if ( ! attemptId || sig !== attemptSig ) {
						attemptId  = aiccGenerateUUID();
						attemptSig = sig;
					}

					var payload = {
						request_id:                    attemptId,
						items:                         items,
						product_ids:                   ids,
						recommendation_id:             recId,
						source_external_product_id:    cfg.productId,
						selected_external_product_ids: ids,
						total_value:                   totalValue,
						visitor_id:                    getCookie( 'aci_vid' ),
						session_id:                    getCookie( 'aci_sid' ),
					};

					if ( cfg.debug ) {
						console.log( '[Copilt widget] bundle add-to-cart → payload:', payload );
					}

					btn.disabled    = true;
					btn.textContent = str( 'adding', 'Adding...' );

					fetch(
						appendQueryParam( cfg.apiBase + '/bundle-add-to-cart', '_wpnonce=' + encodeURIComponent( cfg.nonce ) ),
						{
							method:  'POST',
							headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
							body:    JSON.stringify( payload ),
						}
					)
						.then( function ( res ) {
							// Checked explicitly rather than relying on data.ok alone:
							// a non-2xx response (expired nonce, server error) can still
							// have a parseable JSON body (e.g. a WP_Error payload) with
							// no "ok" key at all - this branch makes that failure mode
							// explicit and logs the real HTTP status instead of silently
							// falling through to a generic "not ok" message.
							return res.json().then( function ( data ) {
								return { httpOk: res.ok, status: res.status, data: data };
							} );
						} )
						.then( function ( result ) {
							if ( cfg.debug ) console.log( '[Copilt widget] bundle-add-to-cart response:', result.status, result.data );

							var d = result.data || {};
							var addedCount  = Array.isArray( d.added )  ? d.added.length  : 0;
							var failedCount = Array.isArray( d.failed ) ? d.failed.length : 0;
							if ( result.httpOk && d.in_progress ) {
								// The same attempt is still running on the server: do not add anything again.
								updateButtonState();
								showMessage( str( 'adding', 'Adding...' ), 'info' );
							} else if ( result.httpOk && d.ok && addedCount > 0 && 0 === failedCount ) {
								attemptId = null;
								onAddSuccess( d );
							} else if ( result.httpOk && addedCount > 0 ) {
								attemptId = null;
								onAddPartial( d );
							} else if ( result.httpOk && Array.isArray( d.failed_items ) && d.failed_items.length ) {
								attemptId = null;
								onAddNone( d );
							} else {
								// Unknown outcome (server error, expired nonce ...): keep the attempt id so a retry
								// cannot add the products twice.
								updateButtonState();
								showMessage( str( 'failedAdd', 'Failed to add products to cart' ), 'error' );
								console.warn( '[Copilt widget] bundle add-to-cart failed - HTTP', result.status, result.data );
							}
						} )
						.catch( function ( err ) {
							console.error( '[Copilt widget] bundle-add-to-cart request error:', err );
							updateButtonState();
							showMessage( str( 'failedAdd', 'Failed to add products to cart' ), 'error' );
						} );
				} catch ( err ) {
					console.error( '[Copilt widget] bundle add-to-cart click handler threw before the request could be sent:', err );
					updateButtonState();
					showMessage( str( 'failedAdd', 'Failed to add products to cart' ), 'error' );
				}
			} );
		}

		var attemptId  = null;
		var attemptSig = '';

		function selectedItems() {
			var items = [];
			container.querySelectorAll( '.aicc-fbt__checkbox:checked' ).forEach( function ( cb ) {
				items.push( { product_id: cb.value, variation_id: cb.getAttribute( 'data-variation-id' ) || '0' } );
			} );
			return items;
		}

		function selectedIds() {
			var ids = [];
			container.querySelectorAll( '.aicc-fbt__checkbox:checked' ).forEach( function ( cb ) {
				ids.push( cb.value );
			} );
			return ids;
		}

		// ─── Partial and failed outcomes: say exactly what happened and make the widget match the cart ───

		function rowFor( id ) {
			var rows = container.querySelectorAll( '.aicc-fbt__item' );
			for ( var i = 0; i < rows.length; i++ ) {
				if ( rows[ i ].getAttribute( 'data-external-product-id' ) === String( id ) ) return rows[ i ];
			}
			return null;
		}

		function replaceRow( id, patch ) {
			var o = rowData[ String( id ) ];
			var row = rowFor( id );
			if ( ! o || ! row ) return;
			for ( var k in patch ) { if ( Object.prototype.hasOwnProperty.call( patch, k ) ) o[ k ] = patch[ k ]; }
			var holder = document.createElement( 'div' );
			holder.innerHTML = itemRow( o );
			if ( holder.firstChild ) row.parentNode.replaceChild( holder.firstChild, row );
		}

		// What the shopper has to be told, as DOM nodes (names come from the store, never HTML).
		function outcomeMessage( data, addedCount, totalCount ) {
			var frag = document.createDocumentFragment();
			var lead = addedCount > 0
				? tpl( str( 'addedPartial', 'Added {added} of {total} to cart' ), { added: addedCount, total: totalCount } )
				: str( 'addedNone', 'Nothing was added to your cart' );
			frag.appendChild( document.createTextNode( lead ) );
			( data.failed_items || [] ).forEach( function ( it, idx ) {
				frag.appendChild( document.createTextNode( ( 0 === idx ? ' - ' : '; ' ) + tpl( 'options' === it.reason ? str( 'needsOptions', '{name} needs options' ) : str( 'isUnavailable', '{name} is unavailable' ), { name: it.name || str( 'thisItem', 'This item' ) } ) ) );
				var url = safeUrl( it.url || '' );
				if ( 'options' === it.reason && url ) {
					frag.appendChild( document.createTextNode( '. ' ) );
					var a = document.createElement( 'a' );
					a.href = url;
					a.className = 'aicc-fbt__options-link aicc-fbt__options-link--inline';
					a.textContent = 'external' === it.type ? str( 'viewProduct', 'View product' ) : str( 'chooseOptions', 'Choose options' );
					a.setAttribute( 'aria-label', tpl( 'external' === it.type ? str( 'viewProductFor', 'View {name}' ) : str( 'chooseOptionsFor', 'Choose options for {name}' ), { name: it.name || '' } ) );
					frag.appendChild( a );
				}
			} );
			var cartHref = addedCount > 0 ? ( data.cart_url || cfg.cartUrl || '' ) : '';
			if ( cartHref ) {
				frag.appendChild( document.createTextNode( ' · ' ) );
				var c = document.createElement( 'a' );
				c.href = cartHref;
				c.textContent = str( 'viewCart', 'View cart' );
				frag.appendChild( c );
			}
			return frag;
		}

		function reconcileRows( data ) {
			( data.added || [] ).forEach( function ( id ) {
				// In the cart now: no longer a pending selection (so a second click cannot add it again).
				var cb = container.querySelector( '.aicc-fbt__checkbox[value="' + String( id ).replace( /"/g, '' ) + '"]' );
				if ( cb ) { cb.checked = false; }
				replaceRow( id, { inCart: true, addState: 'addable', checked: false, isSource: !! ( rowData[ String( id ) ] && rowData[ String( id ) ].isSource ) } );
				var row = rowFor( id );
				if ( row ) {
					var box = row.querySelector( '.aicc-fbt__checkbox' );
					if ( box ) { box.checked = false; box.disabled = true; box.setAttribute( 'aria-disabled', 'true' ); }
					row.classList.remove( 'aicc-fbt__item--selected' );
				}
			} );
			( data.failed_items || [] ).forEach( function ( it ) {
				replaceRow( it.product_id, { addState: 'options' === it.reason ? 'options' : 'unavailable', checked: false } );
			} );
			updateTotal();
			updateButtonState();
		}

		function showOutcome( data, addedCount, totalCount, type ) {
			var msgEl = widget.querySelector( '.aicc-fbt__msg' );
			if ( ! msgEl ) { showMessage( '', type ); msgEl = widget.querySelector( '.aicc-fbt__msg' ); }
			if ( ! msgEl ) return;
			while ( msgEl.firstChild ) { msgEl.removeChild( msgEl.firstChild ); }
			msgEl.appendChild( outcomeMessage( data, addedCount, totalCount ) );
			msgEl.className = 'aicc-fbt__msg aicc-fbt__msg--' + type;
			msgEl.hidden    = false;
		}

		function onAddPartial( data ) {
			var added = ( data.added || [] ).length;
			var total = added + ( data.failed || [] ).length;
			// Cart page: its table must be refreshed, which means a reload -- so the message is kept across it.
			if ( 'cart' === cfg.context ) {
				try {
					var tmp = document.createElement( 'div' );
					tmp.appendChild( outcomeMessage( data, added, total ) );
					window.sessionStorage.setItem( 'aiccBundleNotice', JSON.stringify( { html: tmp.innerHTML, ts: Date.now() } ) );
				} catch ( e ) { /* storage blocked: the reload still shows the true cart */ }
				window.location.reload();
				return;
			}
			reconcileRows( data );
			showOutcome( data, added, total, 'warning' );
			if ( typeof jQuery !== 'undefined' ) { jQuery( document.body ).trigger( 'wc_fragment_refresh' ); }
		}

		function onAddNone( data ) {
			reconcileRows( data );
			showOutcome( data, 0, ( data.failed || [] ).length, 'error' );
		}

		// After a cart-page reload caused by a partial result: show the same message once (it is only trusted
		// for a short time and is rebuilt from a sanitized fragment).
		function restorePendingNotice() {
			try {
				var raw = window.sessionStorage.getItem( 'aiccBundleNotice' );
				if ( ! raw ) return;
				window.sessionStorage.removeItem( 'aiccBundleNotice' );
				var saved = JSON.parse( raw );
				if ( ! saved || ! saved.html || Date.now() - saved.ts > 30000 ) return;
				var msgEl = widget.querySelector( '.aicc-fbt__msg' );
				if ( ! msgEl ) return;
				var holder = document.createElement( 'div' );
				holder.innerHTML = saved.html;
				holder.querySelectorAll( 'script,iframe,object,embed,style' ).forEach( function ( n ) { n.remove(); } );
				holder.querySelectorAll( '*' ).forEach( function ( n ) {
					[].slice.call( n.attributes ).forEach( function ( at ) {
						var name = at.name.toLowerCase();
						if ( 0 === name.indexOf( 'on' ) || ( 'href' === name && ! /^(https?:|\/)/i.test( at.value ) ) ) { n.removeAttribute( at.name ); }
					} );
				} );
				while ( msgEl.firstChild ) { msgEl.removeChild( msgEl.firstChild ); }
				while ( holder.firstChild ) { msgEl.appendChild( holder.firstChild ); }
				msgEl.className = 'aicc-fbt__msg aicc-fbt__msg--warning';
				msgEl.hidden    = false;
			} catch ( e ) { /* nothing to restore */ }
		}

		function onAddSuccess( data ) {
			var btn   = widget.querySelector( '.aicc-fbt__add-btn' );
			var msgEl = widget.querySelector( '.aicc-fbt__msg' );

			if ( btn ) btn.hidden = true;

			// Cart-page context: the shopper is already looking at WooCommerce's
			// own cart contents table and totals. wc_fragment_refresh (below)
			// only ever updates the mini-cart/header widget - WooCommerce does
			// not treat the cart page's own body as a refreshable fragment -
			// and our REST endpoint intentionally doesn't go through the Store
			// API, so the Cart block's client-side state has no way to learn
			// about the change either. A short reload is the one mechanism that
			// is guaranteed correct on BOTH the classic cart template and the
			// Cart block, regardless of theme or WooCommerce version - hand
			// -rebuilding WooCommerce's internal (and frequently changed)
			// cart-table refresh logic here would be exactly the kind of
			// version-fragile code this widget must avoid.
			if ( 'cart' === cfg.context ) {
				// No artificial delay here: relay_bundle_add_to_cart() calls
				// WC()->cart->add_to_cart() and returns the REST response in
				// the same synchronous PHP request, with no
				// fastcgi_finish_request() in between - so by the time this
				// fetch() resolves, WooCommerce's session save (on
				// 'shutdown') has already completed and the cart is durably
				// persisted. An immediate reload is guaranteed to read the
				// updated cart.
				window.location.reload();
				return;
			}

			if ( msgEl ) {
				var cartHref = data.cart_url || cfg.cartUrl || '';
				msgEl.innerHTML = html( str( 'added', 'Added to cart' ) )
					+ ( cartHref ? ' - <a href="' + attr( cartHref ) + '">' + html( str( 'viewCart', 'View cart' ) ) + '</a>' : '' );
				msgEl.className = 'aicc-fbt__msg aicc-fbt__msg--success';
				msgEl.hidden    = false;
			}

			// Trigger WooCommerce mini-cart fragment refresh so the header cart count updates.
			if ( typeof jQuery !== 'undefined' ) {
				jQuery( document.body ).trigger( 'wc_fragment_refresh' );
			}
		}

		// ─── Impression ───────────────────────────────────────────────────────

		function observeImpression() {
			if ( typeof IntersectionObserver === 'undefined' ) {
				sendImpression();
				return;
			}
			var obs = new IntersectionObserver( function ( entries ) {
				entries.forEach( function ( entry ) {
					if ( entry.isIntersecting && ! impressionSent ) {
						impressionSent = true;
						sendImpression();
						obs.disconnect();
					}
				} );
			}, { threshold: 0.5 } );
			widget.__aiccIO = obs; // so a BFCache scrub can disconnect it
			obs.observe( widget );
		}

		// One impression event per actually-rendered recommended product --
		// mirrors the click handler's per-product shape (recommended_external_
		// product_id) rather than the widget-level shape this used to send.
		// Root cause (Stage 1B-R2L operator-found blocker): the FBT widget can
		// display multiple recommended products in a single instance, but the
		// old payload carried no recommended-product identifier at all, so
		// every impression row was written with recommended_product_id=NULL --
		// invisible to any query that joins/groups on that column (the CSV
		// export's imp CTE among them), even though the backend endpoint and
		// schema already supported the field (used correctly by clicks).
		function sendImpression() {
			if ( ! isCurrentInit() ) return; // a stale observer from before a BFCache scrub must never report for rows that are gone
			var recommendedIds = [];
			container.querySelectorAll( '.aicc-fbt__item:not(.aicc-fbt__item--source)' ).forEach( function ( row ) {
				var id = row.getAttribute( 'data-external-product-id' );
				if ( id ) recommendedIds.push( id );
			} );

			if ( recommendedIds.length === 0 ) {
				if ( cfg.debug ) console.warn( '[Copilt widget] sendImpression() found no rendered recommended products to attribute' );
				return;
			}

			recommendedIds.forEach( function ( targetId ) {
				sendEvent( cfg.apiBase + '/recommendation-impression', {
					recommendation_id:               recId,
					visitor_id:                       getCookie( 'aci_vid' ),
					session_id:                       getCookie( 'aci_sid' ),
					source_external_product_id:      cfg.productId,
					recommended_external_product_id: targetId,
				} );
			} );

			if ( cfg.debug ) console.log( '[Copilt widget] impression tracked for', recommendedIds.length, 'product(s), rec_id:', recId );
		}

		// ─── Theme detection ─────────────────────────────────────────────────
		// Reads the store's existing button and injects CSS custom properties so
		// the widget's checkbox accent and thumbnail radius feel native to the
		// theme.

		function detectTheme() {
			var SKIP_BG = { 'rgba(0, 0, 0, 0)': 1, 'transparent': 1, 'rgb(255, 255, 255)': 1, 'rgba(255, 255, 255, 0)': 1 };

			var themeBtn = findThemeButton();
			if ( ! themeBtn ) return;

			var s  = getComputedStyle( themeBtn );
			var bg = s.backgroundColor;
			if ( bg && ! SKIP_BG[ bg ] ) {
				widget.style.setProperty( '--aicc-primary-color', bg );
			}

			var br = s.borderRadius;
			if ( br && br !== '0px' ) {
				widget.style.setProperty( '--aicc-border-radius', br );
				var brVal = parseFloat( br );
				if ( ! isNaN( brVal ) ) {
					widget.style.setProperty( '--aicc-border-radius-sm', Math.max( 2, Math.round( brVal * 0.6 ) ) + 'px' );
				}
			}
		}

		// Copy every visible property from the theme button directly onto our CTA.
		// Called after render() so the DOM is ready and the FBT button exists.
		function applyBtnTheme() {
			var aiccBtn = widget.querySelector( '.aicc-fbt__add-btn' );
			if ( ! aiccBtn ) return;

			var themeBtn = findThemeButton();
			if ( ! themeBtn ) return;

			var SKIP_BG = { 'rgba(0, 0, 0, 0)': 1, 'transparent': 1, 'rgb(255, 255, 255)': 1, 'rgba(255, 255, 255, 0)': 1 };
			var s = getComputedStyle( themeBtn );

			var bg = s.backgroundColor;
			if ( bg && ! SKIP_BG[ bg ] )               aiccBtn.style.backgroundColor = bg;
			if ( s.color )                              aiccBtn.style.color           = s.color;
			if ( s.border && s.border !== 'none' )      aiccBtn.style.border          = s.border;
			if ( s.borderRadius )                       aiccBtn.style.borderRadius    = s.borderRadius;
			if ( s.padding )                            aiccBtn.style.padding         = s.padding;
			if ( s.fontSize )                           aiccBtn.style.fontSize        = s.fontSize;
			if ( s.fontWeight )                         aiccBtn.style.fontWeight      = s.fontWeight;
			if ( s.fontFamily )                         aiccBtn.style.fontFamily      = s.fontFamily;
			if ( s.lineHeight )                         aiccBtn.style.lineHeight      = s.lineHeight;
			if ( s.minHeight && s.minHeight !== '0px' ) aiccBtn.style.minHeight       = s.minHeight;
			if ( s.textTransform )                      aiccBtn.style.textTransform   = s.textTransform;
			if ( s.letterSpacing )                      aiccBtn.style.letterSpacing   = s.letterSpacing;
			if ( s.boxShadow && s.boxShadow !== 'none' ) aiccBtn.style.boxShadow     = s.boxShadow;
			if ( s.height && s.height !== 'auto' && s.height !== '0px' ) aiccBtn.style.height = s.height;

			if ( cfg.debug ) {
				console.log( '[Copilt widget] button theme applied from', themeBtn.className,
					'| bg:', s.backgroundColor, '| color:', s.color, '| radius:', s.borderRadius );
			}

			// Simulate hover by darkening - we cannot read :hover computed styles directly.
			aiccBtn.addEventListener( 'mouseenter', function () { this.style.filter = 'brightness(0.88)'; } );
			aiccBtn.addEventListener( 'mouseleave', function () { this.style.filter = ''; } );
			aiccBtn.addEventListener( 'focus',      function () { this.style.filter = 'brightness(0.88)'; } );
			aiccBtn.addEventListener( 'blur',       function () { this.style.filter = ''; } );
		}

		// ─── DOM placement fallback ──────────────────────────────────────────
		// Adaptive Widget Integration Phase 2 - confidence-tiered placement.
		//
		// Tier A (native-hook): PHP already emitted the widget in-flow via the
		//   real WooCommerce hook, at a priority proven (class-aicc-widget.php)
		//   to sit inside the correct semantic position. Trust it, never move it.
		// Tier B (structural): a bounded, multi-signal confidence score over
		//   the content that actually follows the product's core info - never
		//   a single currency-regex condition (see scoreRecommendationCandidate).
		// Tier C (landmark fallback): a broadened static selector list, used
		//   only when Tier B's best candidate stays below AICC_CONFIDENCE_MEDIUM.
		// Tier D (fail closed): no safe placement exists - hide the widget
		//   rather than guess. Safe absence beats wrong placement, and this is
		//   also what makes "never after <footer>" an unconditional guarantee:
		//   a hidden widget can never visually appear after the footer no
		//   matter where wp_footer physically emitted its markup.
		var relocationObserver = null;
		var relocationDebounce = null;
		var isRelocating       = false;
		var cartRegionEl       = null;

		function relocateWidget() {
			var wrap = widget.closest( '.aicc-fbt-wrap' ) || widget;
			var context = cfg.context || 'product';
			var mountPath = wrap.getAttribute( 'data-aicc-placement-strategy' );

			var placed;
			// Independent-review finding: blindly trusting "native-hook" with
			// zero sanity check meant a theme firing the hook before any real
			// content (e.g. the very first node in its parent) was trusted
			// anyway. Cheap, bounded check - not a semantic verification, just
			// "is there anything before this at all" - with Tier B/C/D as the
			// real fallback if it looks wrong.
			if ( 'native-hook' === mountPath && looksLikeSaneNativePosition( wrap, context ) ) {
				// PHP-side proof (see class-aicc-widget.php priority-12 comment)
				// already guarantees the correct semantic position - nothing to do.
				setPlacementDiagnostics( wrap, 'native-hook', 'high' );
				placed = true;
			} else if ( 'cart' === context ) {
				placed = relocateCartWidget( wrap );
			} else {
				placed = relocateProductWidget( wrap );
			}

			updateLayoutDiagnostic( wrap );
			// Independent-review finding: a Tier-D (hidden) widget was still
			// wiring up a live MutationObserver/jQuery listener for the rest
			// of the page's life, for a widget that will never place again -
			// only set up the dynamic-relocation machinery for a widget that
			// actually placed.
			if ( placed ) {
				setupDynamicRelocation( wrap, context );
			}
			return placed;
		}

		// Cheap sanity check on Tier A trust (independent review finding): if
		// the widget is the very first child of its parent, the hook fired
		// before any real content - exactly the "trusted blindly" scenario
		// flagged. Does not attempt full semantic verification; Tier B/C
		// still run normally if this fails.
		function looksLikeSaneNativePosition( wrap, context ) {
			// Pre-manual-acceptance hardening gate, Part 6: bare sibling
			// PRESENCE is too weak on its own -- live-confirmed on the real
			// classic cart to flip between requests (native-hook -> Tier B
			// structural) with the SAME theme and SAME hook registration,
			// purely from an ordinary cart-content change shifting whether a
			// trivial/decorative node sat at the hook's fixed template
			// position. Requiring the sibling to carry real, substantial
			// content -- not merely exist -- rules out that false positive
			// without adding real traversal cost or destabilizing standard
			// WooCommerce (a genuine preceding section always has text or
			// child elements).
			var prev = wrap.previousElementSibling;
			if ( ! prev ) return false;
			// Part 11 (independent review, lens E, P1): a bare `children.length
			// > 0` check is satisfied just as happily by an empty wrapper
			// around an empty child (a leftover blockUI/loading-skeleton node,
			// an icon-font placeholder awaiting CSS `content:`) as by real
			// content -- the same failure class the fix above closes, one DOM
			// level deeper. Require at least one genuinely leaf-level element
			// (something that actually renders on its own) inside that child,
			// in addition to non-empty text anywhere in the subtree.
			var hasLeafContent = !! prev.querySelector( 'img, svg, picture, video, iframe, input, button, a' );
			if ( ! ( ( prev.textContent || '' ).trim().length > 0 || hasLeafContent ) ) return false;
			// Part 11 (independent review, lens E, P1): content presence alone
			// can't distinguish "real product/cart content" from real-but-
			// irrelevant content that happens to render right before the hook
			// fires (a cookie-consent banner, an ad, a footer fragment from a
			// plugin conflict) -- exactly the "canonical hook fires at a
			// nonsensical DOM location" threat model this check exists for.
			// Reuse the SAME semantic-region constants Tier B already trusts
			// for this exact purpose (CART_SEMANTIC_REGION_SELECTORS,
			// PRODUCT_ANCHOR_SELECTORS) as an additional gate: the wrap itself
			// must sit within a recognizable WooCommerce structural context,
			// not merely near some content. Accepted, disclosed trade-off
			// (same one already named in this file's own architecture doc):
			// a page-builder "Theme Builder" template that assembles hook
			// output with no .woocommerce/.product/.cart/form.cart ancestor
			// anywhere nearby will wrongly demote a genuinely-correct
			// native-hook placement -- safely, into the already-hardened
			// Tier B/C/D fallback, not into breakage.
			var semanticSelectors = 'cart' === context
				? CART_SEMANTIC_REGION_SELECTORS
				: PRODUCT_ANCHOR_SELECTORS.concat( [ '.woocommerce', '.product' ] );
			return !! wrap.closest( semanticSelectors.join( ',' ) );
		}

		function relocateProductWidget( wrap ) {
			var best = findProductRecommendationBoundary( wrap );
			if ( best && best.confidence >= AICC_CONFIDENCE_MEDIUM && hasStrongProductSignal( best.signals ) && isWideEnoughPlacement( best.node ) ) {
				relocateBeforeNode( wrap, best.node, 'structural product-grid boundary (Tier B)' );
				setPlacementDiagnostics( wrap, 'structural', best.confidence >= AICC_CONFIDENCE_HIGH ? 'high' : 'medium' );
				if ( cfg.debug ) console.log( '[Copilt widget] Tier B placement, confidence', best.confidence.toFixed( 2 ), best.signals, best.node );
				return true;
			}

			if ( appendToFirst( wrap, PRODUCT_LANDMARK_FALLBACK_SELECTORS, 'content landmark (Tier C)' ) ) {
				setPlacementDiagnostics( wrap, 'landmark', 'low' );
				return true;
			}

			hideWidgetPermanently( widget, wrap );
			setPlacementDiagnostics( wrap, 'hidden', 'none' );
			revealNativeRecommendationsOnFailure( 'product' );
			if ( cfg.debug ) console.warn( '[Copilt widget] Tier D - no safe product placement found, widget hidden' );
			return false;
		}

		// Independent-review finding: the raw score alone let purely generic
		// signals (eachHasLink=1 + eachHasImage=1 + priceLikeText=2 = 4,
		// crossing MEDIUM's 3.85 floor) relocate before a testimonial grid,
		// blog "related posts" section, or any other non-product repeated-card
		// content with zero product-specific evidence. Require at least one
		// of the two STRONG, Woo-specific signals before accepting Tier B -
		// generic signals alone can raise an already-qualifying candidate's
		// confidence label, but can never qualify it on their own.
		function hasStrongProductSignal( signals ) {
			return !! ( signals && ( signals.wooKnownMarker || signals.repeatedPermalink ) );
		}

		// Independent-review finding: Tier B had no width check at all (unlike
		// cart's AICC_MIN_WIDTH_FRACTION gate), so a common two-column theme
		// with a narrow sidebar "Related Products" widget could be selected as
		// the boundary - inserting AICC as a new sibling in whatever narrow
		// column that sidebar lives in, the same failure class Phase 2 fixed
		// for cart but left open on the product side. Compares the width the
		// candidate's OWN PARENT will give the newly-inserted sibling against
		// the viewport - a simple, always-available reference that directly
		// catches "this is a sidebar column," since a sidebar's width is
		// necessarily well under the viewport once a main content column also
		// shares that row.
		function isWideEnoughPlacement( node ) {
			try {
				// Measures the CANDIDATE's own width, not its parent's:
				// relocateBeforeNode() inserts wrap as node's immediate
				// sibling, in the same parent - a sidebar widget rendering
				// narrow (its parent flex/grid row allocates it a fixed
				// column width) is the direct, reliable signal that inserting
				// a new sibling right next to it lands in that same
				// constrained context, regardless of how wide the shared
				// parent itself measures overall.
				if ( typeof node.getBoundingClientRect !== 'function' ) return true;
				var candidateWidth = node.getBoundingClientRect().width;
				var referenceWidth = document.documentElement.clientWidth;
				return referenceWidth <= 0 || candidateWidth >= referenceWidth * AICC_MIN_WIDTH_FRACTION;
			} catch ( e ) {
				return true; // measurement failure must never block an otherwise-good placement
			}
		}

		function relocateCartWidget( wrap ) {
			if ( cfg.debug ) {
				console.log( '[Copilt widget] cart widget original parent:', describeEl( wrap.parentNode ) );
			}

			var itemsEl  = firstMatch( CART_ITEMS_SELECTORS );
			var totalsEl = firstMatch( CART_TOTALS_SELECTORS );
			// Deliberately NOT a page-wide firstMatch() here - `.woocommerce`
			// is a very common class WooCommerce puts on unrelated widgets
			// anywhere on the page (verified live: a sidebar "Product Search"
			// widget on a real store's Cart Block page also
			// carries `.woocommerce` and sits earlier in document order than
			// the actual cart content, so a page-wide first-match resolved to
			// the WRONG region and broke the containment check below).
			// closest() from the totals element instead guarantees the region
			// found is always an actual ancestor of the real cart content.
			//
			// Part 11 (independent review, lens D, P1): totalsEl is
			// momentarily absent for the ordinary, mainstream case of an
			// empty cart (no totals sidebar to render) -- previously that
			// unconditionally set cartRegionEl to null, which permanently
			// disarms observeCartRegion()'s MutationObserver for the rest of
			// the page view (by design -- see its own comment below -- no
			// document.body fallback). On the real Cart Block, which never
			// fires the jQuery events this file also listens for, that left
			// NO signal at all to notice the shopper adding an item back
			// without reloading. Falling back to itemsEl (if present) and
			// then to the widget's OWN current ancestor chain keeps the same
			// "always a real ancestor of real cart content" guarantee the
			// comment above requires (wrap was already correctly placed
			// inside that content by an earlier successful relocation pass -
			// this is never the initial, first-ever placement, since a fully
			// empty cart with no itemsEl/totalsEl at INITIAL load already
			// falls through to Tier C/D below, before setupDynamicRelocation
			// is ever called) - never a page-wide search, so it can't
			// resolve to the unrelated-sidebar-widget bug this function's
			// own comment above already fixed once.
			cartRegionEl = totalsEl ? totalsEl.closest( CART_SEMANTIC_REGION_SELECTORS.join( ',' ) )
				: itemsEl ? itemsEl.closest( CART_SEMANTIC_REGION_SELECTORS.join( ',' ) )
				: wrap.closest( CART_SEMANTIC_REGION_SELECTORS.join( ',' ) );

			if ( itemsEl && totalsEl ) {
				var target = findWideCommonAncestor( itemsEl, totalsEl, cartRegionEl, wrap );
				if ( target ) {
					relocateAfterNode( wrap, target, 'cart row common ancestor (Tier B)' );
					setPlacementDiagnostics( wrap, 'structural', 'high' );
					if ( cfg.debug ) console.log( '[Copilt widget] cart Tier B placement succeeded', target );
					return true;
				}
			}

			// Tier C: broadened static fallback. `.cart_totals` is deliberately
			// EXCLUDED from this list (Phase 2 §4 correction) - a sibling of the
			// narrow totals box inherits its fixed width regardless of insertion
			// order, which was the exact Baking Lab bug. Only genuinely
			// wide/full-content landmarks remain.
			if ( appendToFirst( wrap, CART_LANDMARK_FALLBACK_SELECTORS, 'cart content landmark (Tier C)' ) ) {
				setPlacementDiagnostics( wrap, 'landmark', 'low' );
				return true;
			}

			hideWidgetPermanently( widget, wrap );
			setPlacementDiagnostics( wrap, 'hidden', 'none' );
			revealNativeRecommendationsOnFailure( 'cart' );
			if ( cfg.debug ) console.warn( '[Copilt widget] Tier D - no safe cart placement found, widget hidden' );
			return false;
		}

		// ─── Dynamic cart lifecycle (§7) ──────────────────────────────────────
		// Cart-only: product pages are static after load, so the AJAX/fragment-
		// refresh/Cart-Block-rerender risk this exists for doesn't apply there.
		function setupDynamicRelocation( wrap, context ) {
			if ( 'cart' !== context || relocationObserver || widget.__aiccRelocSetup ) return; // one-time setup per widget (not per BFCache restore)
			widget.__aiccRelocSetup = true;

			// Independent-review finding: a plain 200ms trailing debounce has
			// two failure modes under REAL (not bursty) DOM churn elsewhere in
			// the observed region (a countdown timer, a chat widget, a
			// shipping-calculator toggle) - mutations arriving faster than
			// 200ms apart starve the callback indefinitely (every new mutation
			// cancels the pending timer before it fires), while mutations
			// arriving slower than 200ms apart each trigger their own full
			// relocation pass forever. AICC_RELOCATE_MAX_WAIT_MS bounds the
			// first case (never defer longer than this from the first
			// unhandled trigger); AICC_RELOCATE_MIN_GAP_MS bounds the second
			// (never actually re-run sooner than this after the last run).
			var pendingSince = 0;
			var lastRunAt = 0;

			var runRelocate = function () {
				if ( isRelocating ) return;
				if ( 'hidden' === wrap.getAttribute( 'data-aicc-placement-strategy' ) ) {
					return; // Tier D already gave up for this page load - don't retry forever on every mutation
				}
				var now = Date.now();
				if ( ! pendingSince ) pendingSince = now;
				clearTimeout( relocationDebounce );

				var floor   = lastRunAt ? lastRunAt + AICC_RELOCATE_MIN_GAP_MS : now;
				var ceiling = pendingSince + AICC_RELOCATE_MAX_WAIT_MS;
				var runAt   = Math.min( Math.max( now + AICC_RELOCATE_DEBOUNCE_MS, floor ), Math.max( ceiling, now ) );

				relocationDebounce = setTimeout( function () {
					pendingSince = 0;
					lastRunAt = Date.now();
					isRelocating = true;
					if ( relocationObserver ) relocationObserver.disconnect(); // never react to our own move
					try {
						relocateCartWidget( wrap );
						updateLayoutDiagnostic( wrap );
					} finally {
						isRelocating = false;
						if ( relocationObserver ) observeCartRegion();
					}
				}, Math.max( 0, runAt - now ) );
			};

			function observeCartRegion() {
				// Independent-review finding: falling back to document.body
				// turned a missing cart region into a page-wide observer for
				// the rest of the page's life, on exactly the non-standard
				// themes most likely to hit this fallback. Skip the
				// MutationObserver entirely in that case - the jQuery event
				// listener below still covers real cart-state changes; only
				// the React/Store-API defense-in-depth signal is lost, and
				// only when no cart region could be identified at all.
				if ( ! cartRegionEl ) {
					if ( cfg.debug ) console.warn( '[Copilt widget] no cart semantic region found - MutationObserver defense-in-depth skipped (jQuery events still active)' );
					return;
				}
				relocationObserver.observe( cartRegionEl, { childList: true, subtree: true } );
			}

			// Primary signal: WooCommerce's own real cart-state-change events.
			// These fire only on an actual cart mutation, never on AICC's own
			// DOM move, so they can never cause a duplicate fetch "merely
			// because the DOM moved" (§7) - no fetch is wired to them at all,
			// only re-placement.
			if ( typeof window.jQuery === 'function' ) {
				window.jQuery( document.body ).on( 'updated_cart_totals wc_fragment_refresh updated_checkout', runRelocate );
			}

			// Defense-in-depth for Cart Block/Store API re-renders, which
			// mutate real DOM without firing any jQuery event at all.
			relocationObserver = new MutationObserver( runRelocate );
			observeCartRegion();
		}

		function updateLayoutDiagnostic( wrap ) {
			// Purely a diagnostic mirror of the CSS container-query state
			// (§12) - the actual responsive layout is CSS-driven (see
			// widget.css's @container rules); this never affects layout
			// itself, so a failure here must never interrupt initWidget()'s
			// own flow (fetching/rendering the actual recommendations).
			if ( typeof wrap.getBoundingClientRect !== 'function' ) return;
			try {
				var width = wrap.getBoundingClientRect().width;
				var layout = width >= AICC_LAYOUT_WIDE_PX ? 'wide' : ( width >= AICC_LAYOUT_MEDIUM_PX ? 'medium' : 'narrow' );
				wrap.setAttribute( 'data-aicc-layout', layout );
			} catch ( e ) {
				if ( cfg.debug ) console.warn( '[Copilt widget] updateLayoutDiagnostic failed (non-fatal):', e );
			}
		}

		// ─── Skeleton helpers ─────────────────────────────────────────────────

		// The ONLY place the widget becomes visible: called after a successful, entitled response has been
		// fully rendered into it. A short fade (no reserved box, no skeleton); the CSS drops the animation
		// under prefers-reduced-motion.
		function revealWidget() {
			if ( wrapNode ) { wrapNode.setAttribute( 'data-aicc-state', 'shown' ); wrapNode.removeAttribute( 'aria-hidden' ); }
			widget.hidden = false;
			widget.classList.add( 'aicc-fbt--reveal' );
		}

		function hideSkeleton() {
			container.removeAttribute( 'aria-busy' );
			container.innerHTML = '';
			clearDynamicUi();
			widget.hidden = true;
			widget.classList.remove( 'aicc-fbt--reveal' );
			if ( wrapNode ) wrapNode.setAttribute( 'data-aicc-state', 'pending' ); // collapsed again: no gap left behind
			// Single convergence point for every "AICC ends up showing
			// nothing" path AFTER placement already succeeded - a failed/
			// malformed recommendation fetch, an unexpected payload shape, or
			// an empty recommendation set (showEmptyState() below always
			// routes through here). Tier D (before placement was even
			// attempted) calls this same fail-open reveal separately, from
			// relocateProductWidget()/relocateCartWidget().
			revealNativeRecommendationsOnFailure( cfg.context || 'product' );
		}

		// No recommendations → remove the widget entirely. A storefront block that
		// says "nothing found" only makes the store feel broken; shoppers should
		// simply never see the widget. (Debug details go to the console only.)
		function showEmptyState() {
			hideSkeleton();
			if ( cfg.debug ) {
				console.log( '[Copilt widget] empty state → widget hidden (no recommendations to show)' );
			}
		}

		function clearDynamicUi() {
			widget.querySelectorAll( '.aicc-fbt__actions, .aicc-fbt__msg' ).forEach( function ( el ) {
				el.remove();
			} );
		}

		function showMessage( text, type ) {
			var msgEl = widget.querySelector( '.aicc-fbt__msg' );
			if ( ! msgEl ) {
				msgEl = document.createElement( 'div' );
				msgEl.className = 'aicc-fbt__msg';
				widget.appendChild( msgEl );
			}
			msgEl.textContent = text;
			msgEl.className = 'aicc-fbt__msg aicc-fbt__msg--' + ( type || 'info' );
			msgEl.hidden = false;
		}
	}

	// ─── Stateless DOM utilities (shared across all instances) ──────────────

	// Returns the theme's primary add-to-cart button, or null. Excludes any
	// element inside ANY aicc widget instance - not just "the current one" -
	// since none of them are ever "the theme's real button".
	function findThemeButton() {
		var selectors = [
			'.single_add_to_cart_button',
			'.wc-block-components-button',
			'.button.alt',
			'button[type="submit"]',
			'button',
			'.button',
		];
		for ( var si = 0; si < selectors.length; si++ ) {
			var candidates = document.querySelectorAll( selectors[ si ] );
			for ( var ci = 0; ci < candidates.length; ci++ ) {
				if ( ! candidates[ ci ].closest( '.aicc-fbt' ) ) {
					return candidates[ ci ];
				}
			}
		}
		return null;
	}

	// ─── Confidence-tiered placement engine (Adaptive Widget Integration Phase 2) ──
	// Constants only here - see the top of the file (before onReady()) for
	// their declarations. Moved there deliberately: onReady() can call
	// initWidget() SYNCHRONOUSLY (see onReady()'s own doc comment) when the
	// script happens to execute after document.readyState has already left
	// "loading" - a `var` declared this far down the file would still be
	// `undefined` at that point (hoisting only creates the binding, not the
	// assignment), a real ordering hazard this repo's own existing test
	// convention (readyState left at its default, non-"loading" value)
	// exercises directly. Declaring these before onReady() is ever called
	// removes the hazard regardless of exactly when the script executes.

	function findProductAnchorElement() {
		for ( var i = 0; i < PRODUCT_ANCHOR_SELECTORS.length; i++ ) {
			var el = document.querySelector( PRODUCT_ANCHOR_SELECTORS[ i ] );
			if ( el ) return el;
		}
		return null;
	}

	function findProductRecommendationBoundary( wrap ) {
		var anchor = findProductAnchorElement();
		if ( ! anchor ) return null;

		var candidates = collectFollowingBlocks( anchor, wrap, AICC_MAX_SCAN_NODES );
		var best = null;
		for ( var i = 0; i < candidates.length; i++ ) {
			var score = scoreRecommendationCandidate( candidates[ i ] );
			if ( score.total > 0 && ( ! best || score.total > best.confidence ) ) {
				best = { node: candidates[ i ], confidence: score.total, signals: score.signals };
			}
		}
		return best;
	}

	// Walks forward through the DOM in document order starting just after
	// `anchor` (the add-to-cart form/button), climbing to each ancestor's own
	// next-sibling chain - so a candidate section that is a COUSIN of the
	// anchor (not just a direct sibling) is still reachable, matching how
	// real themes actually nest content (the anchor sits deep inside a
	// `.summary` box; a "Pairs with" section is a sibling of `.summary`'s own
	// parent). Bounded by `maxNodes` total candidates visited (§7 - bounded
	// DOM traversal); never includes `wrap` itself.
	function collectFollowingBlocks( anchor, wrap, maxNodes ) {
		var out = [];
		var node = anchor;
		var visited = 0;
		while ( node && node !== document.body && visited < maxNodes ) {
			var sibling = node.nextElementSibling;
			while ( sibling && visited < maxNodes ) {
				if ( sibling !== wrap && sibling.nodeType === 1 ) {
					out.push( sibling );
					visited++;
				}
				sibling = sibling.nextElementSibling;
			}
			node = node.parentElement;
		}
		return out;
	}

	// Bounded, multi-signal confidence score (Phase 2 §3) - replaces the
	// earlier "heading + repeated children + image + currency text + link"
	// hard condition, which was insufficient: no single signal here is a
	// hard gate, and the total is normalized to 0..1 against AICC_SCORE_MAX.
	//
	// Tries every plausible "repeated card" grouping inside the candidate
	// section (see collectRepeatedSets below) and keeps whichever one scores
	// highest, rather than committing to the first grouping found. Verified
	// live necessary on a real theme's markup: <section><div class="head">
	// heading+intro</div><div class="cards">card,card,card</div></section> -
	// the section's OWN direct children ("head" + "cards", both <div>s) look
	// like a valid 2-item repeated set on their own, but scoring THAT pairing
	// (one wrapper with no image/link/price, one with all three) incorrectly
	// suppressed every signal. Trying the nested grouping too - and keeping
	// the better-scoring one - fixes this generally, not just for this site.
	function scoreRecommendationCandidate( section ) {
		var sets = collectRepeatedSets( section );
		var headingBonus = hasPrecedingHeading( section ) ? AICC_SCORE_WEIGHTS.precedingHeading : 0;

		var bestRaw = 0;
		var bestSignals = {};
		for ( var i = 0; i < sets.length; i++ ) {
			var signals = scoreChildSet( sets[ i ] );
			signals.precedingHeading = headingBonus;
			var raw = 0;
			for ( var key in signals ) { raw += signals[ key ]; }
			if ( raw > bestRaw ) {
				bestRaw = raw;
				bestSignals = signals;
			}
		}
		return { total: bestRaw / AICC_SCORE_MAX, signals: bestSignals };
	}

	// Collects every plausible "repeated card" grouping inside `section`:
	// its own direct children, plus - bounded to one extra level - each
	// child's own children. Not unbounded recursion; a candidate section is
	// always one of a handful of top-level page blocks (already bounded by
	// AICC_MAX_SCAN_NODES upstream), so this stays cheap.
	function collectRepeatedSets( section ) {
		var sets = [];
		var direct = bestRepeatedSet( section.children );
		if ( direct.length >= 2 ) sets.push( direct );
		for ( var i = 0; i < section.children.length; i++ ) {
			var nested = bestRepeatedSet( section.children[ i ].children );
			if ( nested.length >= 2 ) sets.push( nested );
		}
		return sets;
	}

	// "Repeated card" shape: >=2 same-tag siblings with real content.
	// Deliberately does NOT require a link/image/price at this stage - those
	// are independent signals scored below, so no single one is a hard gate
	// (an unknown store may hide price, lazy-load images, or use
	// variable-product cards with no visible link).
	// Groups real children by tag name and returns the LARGEST group (>=2
	// members) - not "whichever tag the first child happens to be", which
	// broke on a real fixture verified live (a section shaped
	// <h2>heading</h2><div>card</div><div>card</div><div>card</div>: anchoring
	// on the first child's tag made "h2" the expected repeated tag, so the
	// three real card DIVs - outnumbering it 3-to-1 - were never counted at
	// all). Ties keep whichever group was found first (stable, deterministic).
	function bestRepeatedSet( children ) {
		if ( ! children || children.length < 2 ) return [];
		var real = [].filter.call( children, function ( c ) {
			return c.children.length > 0 || c.textContent.trim().length > 0;
		} );
		if ( real.length < 2 ) return [];
		var groups = {};
		var order = [];
		real.forEach( function ( c ) {
			if ( ! groups[ c.tagName ] ) { groups[ c.tagName ] = []; order.push( c.tagName ); }
			groups[ c.tagName ].push( c );
		} );
		var best = [];
		order.forEach( function ( tag ) {
			if ( groups[ tag ].length > best.length ) best = groups[ tag ];
		} );
		return best.length >= 2 ? best : [];
	}

	function scoreChildSet( children ) {
		return {
			wooKnownMarker:    children.some( hasWooKnownMarker ) ? AICC_SCORE_WEIGHTS.wooKnownMarker : 0,
			repeatedPermalink: sharesPermalinkPrefix( children ) ? AICC_SCORE_WEIGHTS.repeatedPermalink : 0,
			eachHasLink:       children.every( function ( c ) { return !! c.querySelector( 'a[href]' ); } ) ? AICC_SCORE_WEIGHTS.eachHasLink : 0,
			eachHasImage:      children.every( function ( c ) { return !! c.querySelector( 'img' ); } ) ? AICC_SCORE_WEIGHTS.eachHasImage : 0,
			priceLikeText:     children.some( hasPriceLikeText ) ? AICC_SCORE_WEIGHTS.priceLikeText : 0,
		};
	}

	function hasWooKnownMarker( el ) {
		var sel = '.product, .type-product, [data-product_id], [class*="add_to_cart_button"], [class*="wc-block-grid__product"]';
		return el.matches( sel ) || !! el.querySelector( sel );
	}

	// Generalizes "these look like the same kind of card repeated" without
	// any currency assumption: sibling cards whose first link shares a
	// common first path segment (whatever this merchant's own permalink
	// structure actually uses - /product/, /shop/, /store/, ...) are very
	// likely the same entity type repeated.
	function sharesPermalinkPrefix( children ) {
		var segments = children.map( function ( c ) {
			var a = c.querySelector( 'a[href]' );
			if ( ! a ) return null;
			try {
				var path = new URL( a.href, window.location.href ).pathname;
				var parts = path.split( '/' ).filter( Boolean );
				return parts.length ? parts[ 0 ] : null;
			} catch ( e ) {
				return null;
			}
		} ).filter( Boolean );
		if ( segments.length < 2 ) return false;
		return segments.every( function ( s ) { return s === segments[ 0 ]; } );
	}

	// One signal among several (AICC_SCORE_WEIGHTS) - deliberately not a hard
	// requirement, since price may be hidden, zero, or "request a quote" on
	// an unknown store. Excludes a bare "% off"/"save" badge, which isn't a
	// price by itself.
	function hasPriceLikeText( el ) {
		var text = el.textContent || '';
		if ( /^\s*[0-9][0-9.,]*\s*(%|off|save)/i.test( text.trim() ) ) return false;
		return /[$€£₪¥]|\d\s*[.,]\s*\d{2}\b/.test( text );
	}

	function hasPrecedingHeading( section ) {
		var prev = section.previousElementSibling;
		var hops = 0;
		while ( prev && hops < 3 ) {
			if ( /^H[1-6]$/.test( prev.tagName ) ) return true;
			prev = prev.previousElementSibling;
			hops++;
		}
		return !! section.querySelector( ':scope > h1, :scope > h2, :scope > h3, :scope > h4' );
	}

	// Walks up from `totalsEl` (the element AICC must never be a descendant
	// of) looking for the nearest ancestor that is ALSO an ancestor of
	// `itemsEl` - i.e. the row/container holding both cart items and totals.
	// Stops (returns null) the moment the walk would exit the Woo semantic
	// region, or if the candidate isn't meaningfully wider than that region
	// (i.e. it's just another narrow wrapper, not the real full-width row) -
	// both checks required by Phase 2 §4 so this can't repeat the old bug in
	// the opposite direction (escaping too far OUT instead of landing too far
	// IN). Bounded to 12 ancestor hops (§7 - bounded DOM traversal).
	function findWideCommonAncestor( itemsEl, totalsEl, region, wrap ) {
		// Defensive: a failure here must fall through to Tier C, never break
		// cart placement entirely (same fail-soft posture as the rest of the
		// engine - see updateLayoutDiagnostic's own comment).
		try {
			var referenceWidth = region ? region.getBoundingClientRect().width : document.documentElement.clientWidth;
			var node = totalsEl.parentElement;
			var hops = 0;
			while ( node && node !== document.body && hops < 12 ) {
				var stillInsideRegion = ! region || region === node || region.contains( node );
				if ( ! stillInsideRegion ) return null;

				if ( node.contains( itemsEl ) && node !== wrap && ! wrap.contains( node ) ) {
					var nodeWidth = node.getBoundingClientRect().width;
					if ( referenceWidth <= 0 || nodeWidth >= referenceWidth * AICC_MIN_WIDTH_FRACTION ) {
						return node;
					}
				}
				node = node.parentElement;
				hops++;
			}
			return null;
		} catch ( e ) {
			if ( cfg.debug ) console.warn( '[Copilt widget] findWideCommonAncestor failed (falling through to Tier C):', e );
			return null;
		}
	}

	function relocateBeforeNode( node, targetNode, label ) {
		if ( ! targetNode || targetNode === node || node.contains( targetNode ) ) return false;
		if ( targetNode.previousElementSibling === node ) return true; // already correct - idempotent, no-op
		targetNode.parentNode.insertBefore( node, targetNode );
		if ( cfg.debug ) console.log( '[Copilt widget] moved before', label, targetNode );
		return true;
	}

	function relocateAfterNode( node, targetNode, label ) {
		if ( ! targetNode || targetNode === node || node.contains( targetNode ) ) return false;
		if ( targetNode.nextElementSibling === node ) return true; // already correct - idempotent, no-op
		targetNode.parentNode.insertBefore( node, targetNode.nextSibling );
		if ( cfg.debug ) console.log( '[Copilt widget] moved after', label, targetNode );
		return true;
	}

	function setPlacementDiagnostics( wrap, strategy, confidence ) {
		wrap.setAttribute( 'data-aicc-placement-strategy', strategy );
		wrap.setAttribute( 'data-aicc-placement-confidence', confidence );
	}

	// Tier D: no safe placement exists anywhere on this page. Hides rather
	// than guesses ("safe absence is better than wrong placement", §3), and
	// is also what makes "never after <footer>" an unconditional guarantee
	// rather than best-effort: a hidden widget can never visually appear
	// after the footer, regardless of where wp_footer physically emitted its
	// markup. Does not remove the node - just makes it permanently inert.
	function hideWidgetPermanently( widgetSection, wrap ) {
		widgetSection.hidden = true;
		wrap.setAttribute( 'aria-hidden', 'true' );
		wrap.setAttribute( 'data-aicc-state', 'pending' ); // collapsed: no gap
	}

	// Native-recommendation fail-open invariant (mandatory): "IF AICC CANNOT
	// SAFELY RENDER THEN NATIVE RECOMMENDATIONS REMAIN AVAILABLE." PHP
	// (class-aicc-widget.php: suppress_classic_recommendations(),
	// strip_legacy_query_related_products_block(),
	// strip_product_collection_block()) hides native related-products/
	// cross-sells markup by default under the merchant's "AI-only" setting -
	// but always REVERSIBLY (a body class that a stylesheet rule keys on for classic
	// markup, a class on an intact wrapper for blocks), specifically so
	// this function can undo it the moment AICC turns out unable to safely
	// replace it - never by deleting or moving merchant DOM, only by
	// removing the hide.
	//
	// Called from every point where AICC ends up providing nothing to the
	// shopper: Tier D (no safe placement), a failed/malformed recommendation
	// fetch, an empty recommendation payload (see hideSkeleton()), and a
	// hard JS exception anywhere in initWidget() (see the top-level guard in
	// onReady() below) - the last of these is why this is a free, stateless
	// top-level function rather than something living inside initWidget()'s
	// own closure: it must still be reachable if that closure's own code
	// never finished setting up.
	function revealNativeRecommendationsOnFailure( context ) {
		// Pre-manual-acceptance hardening gate, Part 11 (independent review,
		// lens A finding, P0): this is deliberately callable BEFORE `cfg` is
		// known to be valid (see the top-of-file guard and onReady()'s
		// zero-roots branch below) -- `cfg` itself may be null/undefined at
		// that point, so every read of it here must be defensive, not just
		// the debug-logging convenience it originally was.
		try {
			// The classic-markup hide is a body class that a rule in widget.css keys on (see
			// class-aicc-widget.php: add_hide_native_*_body_class()); a block's hide is the class on its wrapper.
			var bodyClass = 'cart' === context ? 'aicc-hide-native-cross-sells' : 'aicc-hide-native-related';
			var hadBodyClass = !! ( document.body && document.body.classList.contains( bodyClass ) );
			if ( hadBodyClass ) document.body.classList.remove( bodyClass );

			var wrapped = document.querySelectorAll( '.aicc-native-reco-suppressed[data-aicc-native-reco-context="' + context + '"]' );
			wrapped.forEach( function ( el ) {
				el.classList.remove( 'aicc-native-reco-suppressed' );
			} );

			if ( cfg && cfg.debug && ( hadBodyClass || wrapped.length ) ) {
				console.log( '[Copilt widget] fail-open: native recommendations revealed for', context );
			}
		} catch ( e ) {
			if ( cfg && cfg.debug ) console.warn( '[Copilt widget] revealNativeRecommendationsOnFailure failed (non-fatal):', e );
		}
	}

	// Emergency fallback only (e.g. no recognizable cart wrapper on the page at all) -
	// appends as the last child of the target instead of relocating as a sibling.
	function appendToFirst( node, selectors, label ) {
		var target = firstMatch( selectors );
		if ( ! target || target === node ) {
			if ( cfg.debug ) console.warn( '[Copilt widget] placement target not found:', label, selectors );
			return false;
		}
		if ( target.lastElementChild === node ) {
			if ( cfg.debug ) console.log( '[Copilt widget] already appended to', label );
			return true;
		}
		target.appendChild( node );
		if ( cfg.debug ) console.log( '[Copilt widget] appended to', label, target );
		return true;
	}

	function firstMatch( selectors ) {
		for ( var i = 0; i < selectors.length; i++ ) {
			// Exclude <body>/<html> - WooCommerce adds "woocommerce-cart" as a BODY
			// class on the cart page, which would otherwise match ".woocommerce-cart"
			// and cause an invalid relocation target outside <body>.
			var el = document.querySelector( selectors[ i ] );
			if ( el && el !== document.body && el !== document.documentElement ) return el;
		}
		return null;
	}

	function describeEl( el ) {
		if ( ! el || el.nodeType !== 1 ) return String( el );
		var cls = el.className ? '.' + String( el.className ).trim().replace( /\s+/g, '.' ) : '';
		return el.tagName.toLowerCase() + cls;
	}

	// ─── Tracking relay ───────────────────────────────────────────────────────

	function sendEvent( endpoint, body ) {
		if ( ! aiccHasConsent( 'statistics' ) ) {
			if ( cfg.debug ) console.log( '[Copilt widget] event blocked -- no visitor consent:', endpoint );
			return;
		}
		fetch( endpoint, {
			method:    'POST',
			keepalive: true,
			headers:   { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body:      JSON.stringify( body ),
		} )
			.then( function ( res ) {
				if ( cfg.debug && ! res.ok ) {
					res.text().then( function ( t ) {
						console.warn( '[Copilt widget] impression HTTP ' + res.status + ':', t );
					} );
				}
			} )
			.catch( function ( err ) {
				if ( cfg.debug ) console.warn( '[Copilt widget] impression error:', err );
			} );
	}

	// sendBeacon for click tracking: queued synchronously and survives page unload.
	// Nonce is appended to the URL because sendBeacon cannot set custom headers.
	function sendClick( endpoint, body ) {
		if ( ! aiccHasConsent( 'statistics' ) ) {
			if ( cfg.debug ) console.log( '[Copilt widget] click blocked -- no visitor consent:', endpoint );
			return;
		}
		var beaconUrl = appendQueryParam( endpoint, '_wpnonce=' + encodeURIComponent( cfg.nonce ) );
		var payload   = JSON.stringify( body );
		var sent      = false;

		if ( navigator.sendBeacon ) {
			sent = navigator.sendBeacon( beaconUrl, new Blob( [ payload ], { type: 'application/json' } ) );
			if ( cfg.debug ) console.log( '[Copilt widget] sendBeacon queued:', sent );
		}

		if ( ! sent ) {
			fetch( endpoint, {
				method:    'POST',
				keepalive: true,
				headers:   { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
				body:      payload,
			} ).catch( function ( err ) {
				if ( cfg.debug ) console.warn( '[Copilt widget] click fetch error:', err );
			} );
		}
	}

	// ─── Generic utilities ────────────────────────────────────────────────────

	// Appends a query param to a REST URL that may or may not already have a
	// query string. cfg.apiBase comes from PHP's rest_url(), which under
	// WordPress's "Plain" permalink structure returns a URL that already
	// carries its own `?rest_route=...` query string (the pretty-permalink
	// case has none) -- blindly appending "?param=value" in that case
	// produces a second, literal "?" inside the query string itself, which
	// every one of this route's `[\d]+`-anchored path params then fails to
	// match, 404ing silently. Every call site that appends a query param to
	// an apiBase-derived URL must go through this, not string-concat "?".
	function appendQueryParam( url, param ) {
		return url + ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + param;
	}

	// UUID v4 - primary: crypto.randomUUID (requires secure context / HTTPS).
	// Fallback: Math.random()-based v4 for HTTP local dev or older browsers.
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

	function attr( str ) {
		return String( str || '' )
			.replace( /&/g, '&amp;' )
			.replace( /"/g, '&quot;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' );
	}

	function html( str ) {
		return String( str || '' )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' );
	}

	// esc_url()-equivalent scheme validation (B9.5) -- attr()/html() only
	// escape HTML special characters, never the URL scheme itself, so a
	// script-scheme, data: or vbscript: value would otherwise pass through
	// unescaped into a real href/src attribute and execute on click/load.
	// Only http(s) and root-relative paths are allowed; anything else
	// (including a bare script-scheme URL, which has no HTML special
	// characters at all) is rejected outright, from both the legacy and
	// v2 data sources equally.
	function safeUrl( url ) {
		var value = String( url || '' ).trim();
		if ( '' === value ) return '';
		if ( /^https?:\/\//i.test( value ) || /^\//.test( value ) ) return value;
		return '';
	}

	function formatPrice( price ) {
		return ( cfg.currencySymbol || '$' ) + parseFloat( price ).toFixed( 2 );
	}

	function str( key, fallback ) {
		return t[ key ] || fallback;
	}

	// Count-dependent text. Languages with more than two plural forms (Russian) ship `<key>_one` / `<key>_few`
	// next to the default (many) form; every other language ignores them and uses the single string.
	function strCount( key, fallback, n ) {
		var mod10  = n % 10;
		var mod100 = n % 100;
		if ( t[ key + '_one' ] && mod10 === 1 && mod100 !== 11 ) {
			return t[ key + '_one' ];
		}
		if ( t[ key + '_few' ] && mod10 >= 2 && mod10 <= 4 && ( mod100 < 12 || mod100 > 14 ) ) {
			return t[ key + '_few' ];
		}
		return str( key, fallback );
	}

	function onReady( fn ) {
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', fn );
			return;
		}
		fn();
	}

	function getCookie( name ) {
		var match = document.cookie.match(
			new RegExp( '(?:^|; )' + name.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' ) + '=([^;]*)' )
		);
		if ( ! match ) {
			return '';
		}
		// the cookies read here are the visitor and session ids; a value that is not an id of the format this plugin issues (letters, digits, - and _, 1 to 64 characters) counts as absent.
		try {
			var value = decodeURIComponent( match[ 1 ] );
			return /^[A-Za-z0-9_\-]{1,64}$/.test( value ) ? value : '';
		} catch ( e ) {
			return '';
		}
	}

}() );
