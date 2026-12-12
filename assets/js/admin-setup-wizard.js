/*
 * Copilt Recommendations for WooCommerce: setup guide (admin only).
 *
 * Drives the buttons of the setup guide with the plugin's existing AJAX endpoints (connect, catalogue sync,
 * order import, recommendation preview) plus the guide's own (site check, widget verification, status).
 * Nothing here marks a step done: after an action the page is reloaded so every status is recomputed on the
 * server from verified facts. Results are announced in aria-live regions; no external request is made.
 */
( function () {
	'use strict';

	var cfg = window.aiccWizard;
	var root = document.getElementById( 'aicc-wiz' );
	if ( ! cfg || ! root ) { return; }
	var S = cfg.strings || {};
	var liveRegion = document.getElementById( 'aicc-wiz-live' );

	function announce( message ) {
		if ( ! liveRegion ) { return; }
		liveRegion.textContent = '';
		window.setTimeout( function () { liveRegion.textContent = message; }, 40 );
	}

	function fmt( template, a, b ) {
		return String( template ).replace( '%1$s', a ).replace( '%2$s', b );
	}

	// The result slot that belongs to a control: the first one after it in document order, looking at its own siblings first and then at
	// those of each ancestor, so a button always reports next to itself and never in another action's slot.
	function resultSlot( el ) {
		var problem = el.closest( '.aicc-wiz__problem' );
		var scope = problem || el.closest( '.aicc-wiz__body' ) || root;
		var node = el;
		while ( node && node !== scope.parentNode ) {
			var sib = node.nextElementSibling;
			while ( sib ) {
				if ( sib.hasAttribute( 'data-aicc-wiz-result' ) ) { return sib; }
				sib = sib.nextElementSibling;
			}
			node = node.parentNode;
		}
		return scope.querySelector( '[data-aicc-wiz-result]' );
	}

	function say( el, message ) {
		var slot = resultSlot( el );
		if ( slot ) { slot.textContent = message; }
		announce( message );
	}

	function post( action, params, nonce ) {
		var body = new URLSearchParams();
		body.set( 'action', action );
		body.set( 'nonce', nonce );
		Object.keys( params || {} ).forEach( function ( k ) { body.set( k, params[ k ] ); } );
		var ctl = ( typeof AbortController !== 'undefined' ) ? new AbortController() : null;
		var timer = ctl ? window.setTimeout( function () { ctl.abort(); }, 60000 ) : null;
		return fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body, signal: ctl ? ctl.signal : undefined } )
			.then( function ( r ) { return r.text(); } )
			.then( function ( text ) {
				var json = null;
				try { json = JSON.parse( text ); } catch ( e ) { json = null; }
				if ( ! json || typeof json !== 'object' ) { return { success: false, data: { message: S.sessionExpired } }; }
				return json;
			} )
			.then( function ( r ) { if ( timer ) { window.clearTimeout( timer ); } return r; }, function () {
				if ( timer ) { window.clearTimeout( timer ); }
				return { success: false, data: { message: S.requestFailed } };
			} );
	}

	function messageOf( res, fallback ) {
		if ( res && res.data ) {
			if ( typeof res.data === 'string' ) { return res.data; }
			if ( res.data.message ) { return res.data.message; }
		}
		return fallback;
	}

	// The result of the action is kept across the reload (session storage, best effort) so it is still announced and still on the page afterwards.
	// `slot` names the result region the message belongs to (data-aicc-wiz-result); without it the first region of the step in focus is used.
	function reload( message, slot ) {
		try {
			if ( message ) { window.sessionStorage.setItem( 'aiccWizMessage', message ); }
			if ( message && slot ) { window.sessionStorage.setItem( 'aiccWizSlot', slot ); } else { window.sessionStorage.removeItem( 'aiccWizSlot' ); }
		} catch ( e ) { /* storage may be blocked: the reload still happens */ }
		var url = new URL( window.location.href );
		url.searchParams.set( 'aiccwiz', '1' );
		window.location.assign( url.toString() );
	}

	function busy( btn, on ) {
		if ( ! btn ) { return; }
		btn.disabled = !! on;
		if ( on ) { btn.setAttribute( 'aria-busy', 'true' ); } else { btn.removeAttribute( 'aria-busy' ); }
	}

	// ---------------------------------------------------------------- connect

	var connectTimer = null;
	var connectStartedAt = 0;
	var staleSaid = false;

	function safeHttpUrl( url ) {
		return typeof url === 'string' && /^https?:\/\//i.test( url ) ? url : '';
	}

	function pollConnect( token, btn ) {
		connectTimer = null;
		post( 'aicc_connect_poll', { token: token }, cfg.connectNonce ).then( function ( res ) {
			var data = ( res && res.data ) || {};
			if ( res.success && 'connected' === data.status ) {
				say( btn, S.connected );
				reload( S.connected );
				return;
			}
			if ( res.success && 'payment_pending' === data.status ) {
				say( btn, S.connectPayment );
			} else if ( ( ! res.success && 'expired' === data.status ) || 'expired' === data.status ) {
				say( btn, S.connectExpired );
				return;
			}
			var sinceStart = Date.now() - connectStartedAt;
			// The Control Plane holds an approved result for five minutes: say so once, plainly, and keep listening until ten.
			if ( sinceStart > 5 * 60 * 1000 && S.connectStale && ! staleSaid ) {
				staleSaid = true;
				say( btn, S.connectStale );
			}
			if ( sinceStart < 10 * 60 * 1000 ) {
				var elapsed = Date.now() - connectStartedAt;
				connectTimer = window.setTimeout( function () { pollConnect( token, btn ); }, elapsed < 120000 ? 3000 : 8000 );
			}
		} );
	}

	function startConnect( btn ) {
		// WordPress.org build: the acknowledgement checkbox (printed before this button) must be ticked first; the tick travels with the request.
		var ack = document.getElementById( 'aicc-data-ack-wizard' );
		if ( ack && ! ack.checked ) {
			say( btn, S.ackRequired );
			ack.focus();
			return;
		}
		busy( btn, true );
		post( 'aicc_connect_start', ack ? { data_ack: '1' } : {}, cfg.connectNonce ).then( function ( res ) {
			busy( btn, false );
			if ( ! res.success || ! res.data || ! res.data.token ) {
				say( btn, messageOf( res, S.requestFailed ) );
				return;
			}
			var url = safeHttpUrl( res.data.connect_url );
			var slot = resultSlot( btn );
			if ( slot ) {
				slot.textContent = S.connectStarted + ' ';
				if ( url ) {
					var a = document.createElement( 'a' );
					a.className = 'button button-primary';
					a.href = url;
					a.target = '_blank';
					a.rel = 'noopener noreferrer';
					a.textContent = S.connectOpenLink;
					slot.appendChild( a );
				}
			}
			announce( S.connectStarted );
			if ( url ) { window.open( url, '_blank', 'noopener' ); }
			if ( connectTimer ) { window.clearTimeout( connectTimer ); }
			connectStartedAt = Date.now();
			staleSaid = false;
			connectTimer = window.setTimeout( function () { pollConnect( res.data.token, btn ); }, 3000 );
		} );
	}

	// ------------------------------------------------------------------- sync

	function syncPage( btn, page, lease ) {
		post( 'aicc_sync_products', { page: page, per_page: 50, mode: 'manual', lease: lease || '' }, cfg.adminNonce ).then( function ( res ) {
			if ( ! res.success ) {
				busy( btn, false );
				var d = res.data;
				if ( d && 'busy' === d.code ) { say( btn, S.syncBusy ); return; }
				say( btn, ( d && d.message ) ? d.message : S.syncFailed );
				return;
			}
			var d2 = res.data || {};
			if ( d2.empty_catalog ) { busy( btn, false ); say( btn, S.syncEmpty ); reload( S.syncEmpty ); return; }
			if ( d2.done ) { say( btn, S.syncDone ); reload( S.syncDone ); return; }
			var slot = resultSlot( btn );
			var text = fmt( S.syncProgress, String( d2.processed || 0 ), String( d2.total_products || 0 ) );
			if ( slot ) { slot.textContent = text; }
			syncPage( btn, page + 1, d2.lease || lease );
		} );
	}

	function startSync( btn ) {
		busy( btn, true );
		say( btn, S.syncRunning );
		syncPage( btn, 1, '' );
	}

	// ----------------------------------------------------------------- import

	function pollImport( btn, tries ) {
		post( 'aicc_backfill_status', {}, cfg.adminNonce ).then( function ( res ) {
			var st = res.success && res.data ? res.data.status : '';
			if ( 'completed' === st || 'failed' === st || 'cancelled' === st ) { reload( 'completed' === st ? S.importDone : S.importStopped ); return; }
			if ( tries < 120 ) { window.setTimeout( function () { pollImport( btn, tries + 1 ); }, 5000 ); }
		} );
	}

	function startImport( btn ) {
		busy( btn, true );
		post( 'aicc_backfill_start', {}, cfg.adminNonce ).then( function ( res ) {
			busy( btn, false );
			if ( ! res.success ) { say( btn, messageOf( res, S.requestFailed ) ); return; }
			say( btn, S.importStarted );
			pollImport( btn, 0 );
		} );
	}

	function skipImport( btn ) {
		busy( btn, true );
		post( 'aicc_backfill_decline', {}, cfg.adminNonce ).then( function ( res ) {
			busy( btn, false );
			if ( ! res.success ) { say( btn, messageOf( res, S.requestFailed ) ); return; }
			say( btn, S.importSkipped );
			reload( S.importSkipped );
		} );
	}

	// ----------------------------------------------------- site check, widget

	function siteCheck( btn ) {
		busy( btn, true );
		post( 'aicc_wizard_site_check', {}, cfg.nonce ).then( function ( res ) {
			busy( btn, false );
			var r = res.success && res.data ? res.data.result : '';
			if ( 'ok' === r ) { say( btn, S.siteCheckOk ); reload( S.siteCheckOk, 'install' ); return; }
			if ( 'blocked' === r ) { say( btn, S.siteCheckBlocked ); reload( S.siteCheckBlocked, 'install' ); return; }
			say( btn, 'unknown' === r ? S.siteCheckUnknown : messageOf( res, S.requestFailed ) );
		} );
	}

	function verifyWidget( btn ) {
		busy( btn, true );
		post( 'aicc_wizard_verify_widget', {}, cfg.nonce ).then( function ( res ) {
			busy( btn, false );
			if ( res.success && res.data && res.data.verified ) { say( btn, S.verifyOk ); reload( S.verifyOk, 'widget' ); return; }
			say( btn, res.success ? S.verifyNotYet : messageOf( res, S.requestFailed ) );
		} );
	}

	function renderMessage( r ) {
		if ( 'rendered_on_product_page' === r ) { return S.renderRendered; }
		if ( 'not_found' === r ) { return S.renderNotFound; }
		return S.renderCouldNot;
	}

	function utcStamp( at ) {
		var d = new Date( ( parseInt( at, 10 ) || 0 ) * 1000 );
		function two( n ) { return ( n < 10 ? '0' : '' ) + n; }
		return d.getUTCFullYear() + '-' + two( d.getUTCMonth() + 1 ) + '-' + two( d.getUTCDate() ) + ' ' + two( d.getUTCHours() ) + ':' + two( d.getUTCMinutes() ) + ' UTC';
	}

	// "Found on a product page" on a widget step that is already done changes one sentence and no status: write it in place. When it turns a waiting step done (the counters
	// and the last step change with it), or for any other verdict, the page reloads so every status is recomputed on the server.
	function showRendered( at ) {
		var li = root.querySelector( '[data-level="render"] .aicc-wiz__level-text' );
		var step = root.querySelector( '#aicc-wiz-step-widget' );
		if ( ! li || ! S.renderYes || ! step || 'done' !== step.getAttribute( 'data-status' ) ) { return false; }
		li.textContent = String( S.renderYes ).replace( '%s', utcStamp( at ) );
		li.parentNode.setAttribute( 'data-render', 'rendered' );
		return true;
	}

	function renderCheck( btn ) {
		busy( btn, true );
		say( btn, S.working );
		post( 'aicc_wizard_render_check', {}, cfg.nonce ).then( function ( res ) {
			busy( btn, false );
			var r = res.success && res.data ? res.data.result : '';
			if ( ! r ) { say( btn, messageOf( res, S.requestFailed ) ); return; }
			if ( 'rendered_on_product_page' === r && showRendered( res.data.at ) && root.querySelector( '[data-code="widget_not_found_on_page"], [data-code="widget_render_unchecked"]' ) === null ) {
				say( btn, renderMessage( r ) );
				return;
			}
			say( btn, renderMessage( r ) );
			reload( renderMessage( r ), 'render' );
		} );
	}

	// "Check again" on a connection that waits for its plan: a real retry now (the server asks AICC again), then the page is re-read.
	function retryPlan( btn ) {
		busy( btn, true );
		say( btn, S.working );
		post( 'aicc_wizard_retry_plan', {}, cfg.nonce ).then( function ( res ) {
			busy( btn, false );
			if ( ! res.success ) { say( btn, messageOf( res, S.requestFailed ) ); return; }
			var ok = !! ( res.data && res.data.active );
			say( btn, ok ? S.planConfirmed : S.planStillUnconfirmed );
			reload( ok ? S.planConfirmed : S.planStillUnconfirmed );
		} );
	}

	function preview( btn ) {
		busy( btn, true );
		post( 'aicc_wizard_preview', {}, cfg.nonce ).then( function ( res ) {
			busy( btn, false );
			var slot = resultSlot( btn );
			if ( ! slot ) { return; }
			slot.textContent = '';
			if ( ! res.success ) { say( btn, messageOf( res, S.requestFailed ) ); return; }
			var d = res.data || {};
			if ( ! d.count ) { say( btn, S.previewNone ); return; }
			var list = document.createElement( 'ul' );
			( d.items || [] ).forEach( function ( item ) {
				var li = document.createElement( 'li' );
				li.textContent = item.name || '';
				list.appendChild( li );
			} );
			var label = document.createElement( 'p' );
			label.textContent = d.co_purchase ? S.previewCoPurchase : S.previewRelated;
			slot.appendChild( list );
			slot.appendChild( label );
			announce( label.textContent );
		} );
	}

	// -------------------------------------------------------------- dispatch

	root.addEventListener( 'click', function ( ev ) {
		var btn = ev.target.closest ? ev.target.closest( '[data-aicc-wiz-action]' ) : null;
		if ( ! btn || btn.disabled ) { return; }
		var action = btn.getAttribute( 'data-aicc-wiz-action' );
		if ( 'recheck' === action ) { ev.preventDefault(); reload(); return; }
		if ( 'connect_start' === action ) { ev.preventDefault(); startConnect( btn ); return; }
		if ( 'sync_start' === action ) { ev.preventDefault(); startSync( btn ); return; }
		if ( 'import_start' === action ) { ev.preventDefault(); startImport( btn ); return; }
		if ( 'import_skip' === action ) { ev.preventDefault(); skipImport( btn ); return; }
		if ( 'site_check' === action ) { ev.preventDefault(); siteCheck( btn ); return; }
		if ( 'verify_widget' === action ) { ev.preventDefault(); verifyWidget( btn ); return; }
		if ( 'render_check' === action ) { ev.preventDefault(); renderCheck( btn ); return; }
		if ( 'retry_plan' === action ) { ev.preventDefault(); retryPlan( btn ); return; }
		if ( 'preview' === action ) { ev.preventDefault(); preview( btn ); return; }
	} );

	// ------------------------------------------- checks that run by themselves

	// No button press needed: when this page opens it checks, in the background, what it can check about this site (the REST API, then a product
	// page for the widget). The server says which checks are due (cfg.autoChecks) and never repeats an inconclusive one for ten minutes.
	// A passing answer only changes a sentence, so it is written in place. An answer that changes what the merchant has to do (REST blocked, the widget
	// not found on the page, the page could not be checked) reloads the page once so every status is recomputed on the server. The root element says
	// where the checks stand (data-auto-checks: none | running | reloading | done), so nothing has to guess when the page is quiet.
	( function autoChecks() {
		var due = Array.isArray( cfg.autoChecks ) ? cfg.autoChecks.slice() : [];
		if ( ! due.length ) { root.setAttribute( 'data-auto-checks', 'none' ); return; }
		root.setAttribute( 'data-auto-checks', 'running' );
		var installSlot = root.querySelector( '[data-aicc-wiz-result="install"]' );
		var reloadMessage = '', reloadSlot = '';
		if ( installSlot && due.indexOf( 'site_check' ) !== -1 ) { installSlot.textContent = S.autoChecking; }
		announce( S.autoChecking );
		function finish() {
			if ( reloadMessage ) { root.setAttribute( 'data-auto-checks', 'reloading' ); reload( reloadMessage, reloadSlot ); return; }
			if ( installSlot && installSlot.textContent === S.autoChecking ) { installSlot.textContent = ''; }
			root.setAttribute( 'data-auto-checks', 'done' );
		}
		function next() {
			var name = due.shift();
			if ( ! name ) { finish(); return; }
			if ( 'site_check' === name ) {
				post( 'aicc_wizard_site_check', {}, cfg.nonce ).then( function ( res ) {
					var r = res.success && res.data ? res.data.result : '';
					if ( 'ok' === r ) {
						var note = root.querySelector( '[data-aicc-rest-note]' );
						if ( note ) { note.textContent = S.siteCheckOk; }
						if ( installSlot ) { installSlot.textContent = ''; }
						announce( S.siteCheckOk );
					} else if ( 'blocked' === r ) {
						reloadMessage = S.siteCheckBlocked; reloadSlot = 'install';
					}
					next();
				} );
			} else if ( 'render_check' === name ) {
				post( 'aicc_wizard_render_check', {}, cfg.nonce ).then( function ( res ) {
					var r = res.success && res.data ? res.data.result : '';
					if ( 'rendered_on_product_page' === r && showRendered( res.data.at ) ) {
						announce( S.renderRendered );
					} else if ( r ) {
						reloadMessage = renderMessage( r ); reloadSlot = 'render';
					}
					next();
				} );
			} else {
				next();
			}
		}
		window.setTimeout( next, 300 );
	}() );

	// ----------------------------------------- notice changes made elsewhere

	// While a step is waiting on something outside this page (a connect finished in another tab, a background
	// import), look at the server's recomputed statuses now and then, and reload when they changed.
	if ( root.querySelector( '[data-status="waiting"]' ) ) {
		var tries = 0;
		var base = {};
		root.querySelectorAll( '[data-step]' ).forEach( function ( li ) { base[ li.getAttribute( 'data-step' ) ] = li.getAttribute( 'data-status' ); } );
		var tick = function () {
			tries++;
			post( 'aicc_wizard_status', {}, cfg.nonce ).then( function ( res ) {
				if ( res.success && res.data && res.data.steps ) {
					var changed = false;
					Object.keys( res.data.steps ).forEach( function ( k ) {
						var status = String( res.data.steps[ k ] ).split( ':' )[ 0 ];
						if ( base[ k ] && base[ k ] !== status ) { changed = true; }
					} );
					if ( changed ) { announce( S.statusChanged ); reload( S.statusChanged ); return; }
				}
				if ( tries < 100 ) { window.setTimeout( tick, tries < 12 ? 6000 : 15000 ); }
			} );
		};
		window.setTimeout( tick, 6000 );
	}

	// -------------------------------------------- message kept across a reload

	( function restoreMessage() {
		var message = '', slotName = '';
		try {
			message = window.sessionStorage.getItem( 'aiccWizMessage' ) || '';
			slotName = window.sessionStorage.getItem( 'aiccWizSlot' ) || '';
			window.sessionStorage.removeItem( 'aiccWizMessage' );
			window.sessionStorage.removeItem( 'aiccWizSlot' );
		} catch ( e ) { message = ''; }
		if ( ! message ) { return; }
		var step = root.getAttribute( 'data-focus-step' );
		var slot = /^[a-z-]+$/.test( slotName ) ? root.querySelector( '[data-aicc-wiz-result="' + slotName + '"]' ) : null;
		if ( ! slot ) { slot = step ? root.querySelector( '#aicc-wiz-step-' + step + ' [data-aicc-wiz-result]' ) : null; }
		if ( slot ) { slot.textContent = message; }
		announce( message );
	}() );

	// ----------------------------------------------------------------- focus

	( function focusOnLoad() {
		var url = new URL( window.location.href );
		if ( ! url.searchParams.get( 'aiccwiz' ) ) { return; }
		var step = root.getAttribute( 'data-focus-step' );
		var heading = step ? document.getElementById( 'aicc-wiz-step-' + step + '-title' ) : null;
		if ( heading ) {
			heading.focus();
		}
	}() );
}() );
