/**
 * Stage 5 - Historical Order Backfill admin card.
 *
 * Deliberately NOT a client-driven recursive-AJAX loop (unlike
 * admin-sync.js's syncBatch(), the pattern this feature explicitly avoids
 * - see class-aicc-historical-backfill.php's own module docblock): this
 * script only ever fires ONE "start" request, then POLLS status. The
 * actual work happens server-side via Action Scheduler regardless of
 * whether this tab stays open - closing the browser must never stop the
 * import.
 */
/* global jQuery, aiccBackfill */
( function ( $ ) {
	'use strict';

	var t = ( aiccBackfill && aiccBackfill.strings ) || {};

	function escHtml( s ) {
		return $( '<div>' ).text( s == null ? '' : String( s ) ).html();
	}

	function fmt( template, args ) {
		var i = 0;
		return String( template ).replace( /%\d+\$s/g, function () {
			var v = args[ i++ ];
			return v == null ? '' : String( v );
		} );
	}

	$( function () {
		var $btn        = $( '#aicc-backfill-btn' );
		var $cancelBtn  = $( '#aicc-backfill-cancel-btn' );
		var $status     = $( '#aicc-backfill-status' );
		var $coverage   = $( '#aicc-backfill-coverage' );
		var pollTimer   = null;

		// Stage 8 (final launch hardening): the dispatch-health notice's
		// "Resync Recent Orders" action (class-aicc-settings.php) -- an
		// empty jQuery collection (safe no-op for .prop()/.text()/.on()/
		// .hide()) whenever no recent dispatch failures are being shown,
		// same convention as $cancelBtn above.
		var $resyncBtn      = $( '#aicc-dispatch-resync-btn' );
		var $resyncFeedback = $( '#aicc-dispatch-resync-feedback' );
		var $resyncNotice   = $( '#aicc-dispatch-health-notice' );
		var resyncBtnLabel  = $resyncBtn.text();

		// Order-history opt-in card ("Give AICC a head start with your past
		// orders"). Plain <button>s (keyboard operable); the result is announced
		// through the card's aria-live status. "Import order history" is the
		// opt-in (same nonce/capability-protected endpoint as the Store
		// Operations button); "Not now" records the decision and sends nothing.
		var $optin         = $( '#aicc-import-optin' );
		var $optinStart    = $( '#aicc-import-optin-start' );
		var $optinDecline  = $( '#aicc-import-optin-decline' );
		var $optinStatus   = $( '#aicc-import-optin-status' );
		var $optinProgress = $( '#aicc-import-optin-progress' );

		// Declared here, ABOVE the early `return` below: on the Dashboard (where the
		// Store Operations button is absent) poll() still runs for the opt-in card, and a
		// `var` assigned after a return would stay undefined (NaN counter, never notices).
		var consecutivePollFailures = 0;
		var POLL_FAILURES_BEFORE_NOTICE = 3;

		function optinSay( text, isError ) {
			$optinStatus.text( text ).css( 'color', isError ? '#dc2626' : '' ).trigger( 'focus' );
		}

		// Live state of an import started from the Dashboard card. The Store Operations
		// card (Order History) keeps its own richer view; this one is the quiet equivalent
		// so the merchant who clicked "Import order history" sees it happen without hunting.
		function renderOptinCard( d ) {
			if ( ! $optin.length || ! d ) {
				return;
			}
			var pct = Math.max( 0, Math.min( 100, parseInt( d.percent, 10 ) || 0 ) );
			if ( 'running' === d.status ) {
				$optinProgress.prop( 'hidden', false ).html(
					'<div class="aicc-sync-progress">' +
						'<div class="aicc-sync-progress__text">' +
							escHtml( fmt( t.progress || 'Importing orders: %1$s / %2$s (%3$s%)', [ d.processed || 0, d.discovered || 0, pct ] ) ) +
							( d.last_error ? ' <span class="aicc-op-helper">' + escHtml( t.retryingNote || '(retrying after a hiccup - no action needed)' ) + '</span>' : '' ) +
						'</div>' +
						'<div class="aicc-sync-progress__track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + pct + '" aria-label="' + escHtml( t.progressLabel || 'Order history import progress' ) + '">' +
							'<div class="aicc-sync-progress__bar" style="width:' + pct + '%"></div>' +
						'</div>' +
					'</div>'
				);
			} else if ( 'completed' === d.status ) {
				stopPolling();
				$optinProgress.prop( 'hidden', true ).empty();
				optinStatusOnly( fmt( t.complete || 'Import complete. %1$s orders imported, %2$s failed.', [ d.succeeded || 0, d.failed || 0 ] ), ( d.failed || 0 ) > 0 ? '#b45309' : '' );
			} else if ( 'failed' === d.status ) {
				stopPolling();
				$optinProgress.prop( 'hidden', true ).empty();
				optinStatusOnly( t.failed || 'Import failed: click Retry Import to try again.', '#b45309' ); // "needs attention" amber, same as Store Operations: calm, not an error
				optinBusy( false );
				$optinStart.text( t.retryImport || 'Retry Import' );
				$optinDecline.hide();
				$optin.find( '.aicc-import-optin__actions' ).show();
			}
		}

		// Status text WITHOUT stealing focus (used by polling; clicks use optinSay()).
		function optinStatusOnly( text, color ) {
			$optinStatus.text( text ).css( 'color', color || '' );
		}

		function optinBusy( busy ) {
			$optinStart.add( $optinDecline ).prop( 'disabled', busy );
		}

		$optinStart.on( 'click', function () {
			optinBusy( true );
			$optinStart.text( t.starting || 'Starting…' );
			$.post( aiccBackfill.ajaxUrl, {
				action: 'aicc_backfill_start',
				nonce:  aiccBackfill.nonce,
			} ).done( function ( response ) {
				if ( ! response.success ) {
					optinBusy( false );
					$optinStart.text( $optinStart.data( 'label' ) );
					optinSay( ( t.failedPrefix || 'Import failed:' ) + ' ' + ( response.data || t.unknownError || 'Unknown error.' ), true );
					return;
				}
				$optin.addClass( 'aicc-import-optin--started' ).find( '.aicc-import-optin__actions' ).hide();
				optinSay( t.optinStarted || 'Import started. It runs in the background, so you can leave this page. You can also follow it under Order History in Store Operations.', false );
				render( response.data );
				if ( 'running' === response.data.status ) {
					pollTimer = setTimeout( poll, aiccBackfill.pollIntervalMs || 4000 );
				}
			} ).fail( function () {
				optinBusy( false );
				$optinStart.text( $optinStart.data( 'label' ) );
				optinSay( t.requestFailed || 'Request failed. Check your network connection and try again.', true );
			} );
		} );
		$optinStart.data( 'label', $optinStart.text() );

		$optinDecline.on( 'click', function () {
			optinBusy( true );
			$.post( aiccBackfill.ajaxUrl, {
				action: 'aicc_backfill_decline',
				nonce:  aiccBackfill.nonce,
			} ).done( function ( response ) {
				if ( ! response.success ) {
					optinBusy( false );
					optinSay( ( t.failedPrefix || 'Import failed:' ) + ' ' + ( response.data || t.unknownError || 'Unknown error.' ), true );
					return;
				}
				// Collapse to the one calm confirmation line (no leftover invitation, no accent).
				$optin.addClass( 'aicc-import-optin--declined' ).find( '.aicc-import-optin__actions' ).hide();
				optinSay( t.optinDeclined || 'No problem. You can import your order history any time from Order History in Store Operations.', false );
			} ).fail( function () {
				optinBusy( false );
				optinSay( t.requestFailed || 'Request failed. Check your network connection and try again.', true );
			} );
		} );

		if ( ! $btn.length ) {
			return;
		}

		function stopPolling() {
			if ( pollTimer ) {
				clearTimeout( pollTimer );
				pollTimer = null;
			}
		}

		// The server-rendered helper line under the status describes the state at page load
		// ("Optional: import...", "You chose not to import..."); keep it truthful as the state changes.
		function setHelper( text ) {
			var $h = $status.nextAll( '.aicc-op-helper' ).first();
			if ( ! $h.length ) {
				return;
			}
			if ( text ) {
				$h.text( text ).show();
			} else {
				$h.hide();
			}
		}

		function renderRunning( d ) {
			setHelper( null );
			$btn.prop( 'disabled', true ).text( t.importing || 'Importing…' );
			$cancelBtn.show();
			// A retryable hiccup (network blip, a single bad tick) does NOT
			// change `status` away from 'running' -- only the bounded
			// consecutive-failure counter, surfaced here to `last_error`
			// being truthy. Without this, a merchant watching a frozen
			// percentage during a retry backoff window (up to ~1 hour
			// between attempts) has no way to tell "still working, just
			// hit a snag" apart from "silently stuck." Never echoes the
			// raw internal error text -- a fixed, translated note only.
			var retryingNote = d.last_error
				? ' <span class="aicc-op-helper">' + escHtml( t.retryingNote || '(retrying after a hiccup - no action needed)' ) + '</span>'
				: '';
			$status
				.removeAttr( 'style' )
				.html(
					'<div class="aicc-sync-progress">' +
						'<div class="aicc-sync-progress__text">' +
							escHtml( fmt( t.progress || 'Importing orders: %1$s / %2$s (%3$s%)', [ d.processed || 0, d.discovered || 0, d.percent || 0 ] ) ) +
							retryingNote +
						'</div>' +
						'<div class="aicc-sync-progress__track">' +
							'<div class="aicc-sync-progress__bar" style="width:' + ( d.percent || 0 ) + '%"></div>' +
						'</div>' +
						// Secondary to the progress numbers above (which
						// stay the primary state information) -- no ETA,
						// deliberately, since none can be computed
						// reliably from order count alone.
						'<p class="aicc-op-helper">' + escHtml( t.backgroundNote || "This can take a while, especially for stores with a large order history. It's safe to leave this page. The import keeps running in the background." ) + '</p>' +
					'</div>'
				);
		}

		function renderCompleted( d ) {
			stopPolling();
			setHelper( t.rerunHelper );
			$btn.prop( 'disabled', false ).text( t.reimportOrderHistory || 'Re-import Order History' );
			$cancelBtn.hide();
			// Failures within an otherwise-completed run must not read as
			// a clean, all-green success -- same color logic as the
			// server-rendered version of this same state.
			var color = ( d.failed || 0 ) > 0 ? '#b45309' : '#059669';
			$status.css( 'color', color ).text(
				fmt( t.complete || 'Import complete. %1$s orders imported, %2$s failed.', [ d.succeeded || 0, d.failed || 0 ] )
			);
			// The server-rendered "Historical Learning Coverage" label
			// (aicc-operation-card__status) is only ever painted at page
			// load -- a merchant watching a run finish live (no reload)
			// otherwise sees a correct "Import complete" line sitting
			// right next to a stale "Not started" coverage label. The
			// COVERAGE_OPTION ratchet is a one-way flip that always lands
			// server-side in the same request that writes 'completed', so
			// this is safe to set unconditionally the moment status is
			// observed as 'completed', not just on the run that literally
			// finished it.
			$coverage.text( t.coverageComplete || 'Historical Learning Coverage: Complete' );
		}

		function renderCancelled( d ) {
			stopPolling();
			$btn.prop( 'disabled', false ).text( t.retryImport || 'Retry Import' );
			$cancelBtn.hide();
			$status.removeAttr( 'style' ).text( t.cancelled || 'Import canceled.' );
			// The server-rendered helper under the status was written for the pre-run state
			// ("Optional: import ..."); after a merchant Cancel it must say what Cancel means.
			if ( t.cancelledHelper && ( ! d || 'commercial_connection_required' !== d.last_error ) ) {
				setHelper( t.cancelledHelper );
			}
		}

		function renderFailed() {
			stopPolling();
			setHelper( t.rerunHelper );
			$btn.prop( 'disabled', false ).text( t.retryImport || 'Retry Import' );
			$cancelBtn.hide();
			// Never echoes the raw internal `last_error` value -- a fixed,
			// translated, merchant-safe message only (an adversarial
			// review found this previously spliced up to 200 characters
			// of a raw backend response body directly into the page).
			$status.css( 'color', '#dc2626' ).text(
				t.failed || 'Import failed: click Retry Import to try again.'
			);
		}

		function render( d ) {
			if ( ! d ) {
				return;
			}
			renderOptinCard( d );
			if ( 'running' === d.status ) {
				renderRunning( d );
			} else if ( 'completed' === d.status ) {
				renderCompleted( d );
			} else if ( 'cancelled' === d.status ) {
				renderCancelled( d );
			} else if ( 'failed' === d.status ) {
				renderFailed( d );
			}
		}

		// A merchant leaving this tab open for a long background run (the
		// exact workflow this feature invites) is a realistic way to hit
		// an expired admin session partway through -- polling would
		// otherwise fail silently forever with zero visible signal an
		// adversarial review flagged this exact gap.

		function poll() {
			$.post( aiccBackfill.ajaxUrl, {
				action: 'aicc_backfill_status',
				nonce:  aiccBackfill.nonce,
			} ).done( function ( response ) {
				consecutivePollFailures = 0;
				if ( ! response.success ) {
					return;
				}
				render( response.data );
				if ( 'running' === response.data.status ) {
					pollTimer = setTimeout( poll, aiccBackfill.pollIntervalMs || 4000 );
				}
			} ).fail( function ( jqXHR ) {
				consecutivePollFailures++;
				// The Backend's own server-side job is unaffected by this
				// TAB's connectivity either way -- this only affects
				// whether the browser can keep SHOWING progress. A 403
				// here is check_ajax_referer()'s own expired-nonce
				// signature (WordPress admin sessions/nonces expire after
				// a bounded window) -- reloading refreshes it; nothing
				// else will.
				if ( consecutivePollFailures >= POLL_FAILURES_BEFORE_NOTICE ) {
					stopPolling();
					var msg = ( jqXHR && 403 === jqXHR.status )
						? ( t.sessionExpired || 'Your session has expired. Reload this page to keep watching progress (the import itself keeps running).' )
						: ( t.pollingStalled || 'Lost the connection to check progress. Reload this page (the import itself keeps running).' );
					$status.css( 'color', '#b45309' ).text( msg );
					return;
				}
				pollTimer = setTimeout( poll, aiccBackfill.pollIntervalMs || 4000 );
			} );
		}

		/**
		 * Stage 8 (final launch hardening): shared "start a (re)import"
		 * request -- used by BOTH the Order History card's own button
		 * (unchanged trigger) AND the dispatch-health notice's "Resync
		 * Recent Orders" action. There is only ever one such job per
		 * store (AICC_Historical_Backfill::start()), so either trigger
		 * starts/resumes the identical run; both buttons are disabled
		 * together (never two competing start requests) and the SAME
		 * status elements below reflect whichever one fired.
		 */
		function startImport() {
			$btn.prop( 'disabled', true ).text( t.starting || 'Starting…' );
			$status.removeAttr( 'style' ).text( '' );
			$resyncBtn.prop( 'disabled', true ).text( t.starting || 'Starting…' );
			$resyncFeedback.removeAttr( 'style' ).text( '' );

			$.post( aiccBackfill.ajaxUrl, {
				action: 'aicc_backfill_start',
				nonce:  aiccBackfill.nonce,
			} ).done( function ( response ) {
				if ( ! response.success ) {
					var errMsg = ( t.failedPrefix || 'Import failed:' ) + ' ' + ( response.data || t.unknownError || 'Unknown error.' );
					$btn.prop( 'disabled', false ).text( t.retryImport || 'Retry Import' );
					$status.css( 'color', '#dc2626' ).text( errMsg );
					$resyncBtn.prop( 'disabled', false ).text( resyncBtnLabel );
					$resyncFeedback.css( 'color', '#dc2626' ).text( errMsg );
					return;
				}
				render( response.data );
				$resyncBtn.prop( 'disabled', false ).text( resyncBtnLabel );
				// A fresh (re)sync just started successfully --
				// AICC_Historical_Backfill::start() already reset the
				// dispatch-failure counter this notice is based on
				// server-side, so hide it immediately here rather than
				// waiting for the next full page load to reflect that.
				$resyncNotice.hide();
				if ( 'running' === response.data.status ) {
					pollTimer = setTimeout( poll, aiccBackfill.pollIntervalMs || 4000 );
				}
			} ).fail( function () {
				$btn.prop( 'disabled', false ).text( t.retryImport || 'Retry Import' );
				$status.css( 'color', '#dc2626' ).text( t.requestFailed || 'Request failed. Check your network connection and try again.' );
				$resyncBtn.prop( 'disabled', false ).text( resyncBtnLabel );
				$resyncFeedback.css( 'color', '#dc2626' ).text( t.requestFailed || 'Request failed. Check your network connection and try again.' );
			} );
		}

		$btn.on( 'click', startImport );
		$resyncBtn.on( 'click', startImport );

		// $cancelBtn is an empty jQuery collection (safe no-op for
		// .show()/.hide()/.on()) whenever the button isn't in the DOM yet
		// (status wasn't 'running' at page load) - no fallback needed.
		$cancelBtn.on( 'click', function () {
			$cancelBtn.prop( 'disabled', true );
			$.post( aiccBackfill.ajaxUrl, {
				action: 'aicc_backfill_cancel',
				nonce:  aiccBackfill.nonce,
			} ).done( function ( response ) {
				$cancelBtn.prop( 'disabled', false );
				if ( response.success ) {
					render( response.data );
				}
			} ).fail( function () {
				$cancelBtn.prop( 'disabled', false );
			} );
		} );

		// If a run is already in progress on page load (e.g. the merchant
		// navigated away and came back), resume polling immediately rather
		// than waiting for a click.
		if ( '1' === $btn.data( 'running' ) ) {
			poll();
		}
	} );
}( jQuery ) );
