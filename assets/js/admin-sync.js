/* Copilt Recommendations for WooCommerce - Admin tools
 *
 * Production Readiness Closure round (2026-07-30), Workstream E: every
 * user-facing string below now reads from window.aiccAdmin.strings
 * (server-localized via wp_localize_script()+__() in
 * includes/class-aicc-catalog.php enqueue_admin_scripts()) with the
 * original English literal kept only as a `|| 'fallback'` -- the same
 * convention assets/js/reco.js already uses correctly. This file
 * previously had no translation path at all.
 */
( function ( $ ) {
	'use strict';

	var t = ( window.aiccAdmin && window.aiccAdmin.strings ) || {};

	// Minimal numbered-placeholder substitution (%1$s, %2$s, ... and a
	// bare %s for single-argument strings) -- just enough to consume the
	// sprintf()-style templates localized server-side, no full sprintf
	// implementation needed for this file's bounded set of strings.
	function fmt( template, args ) {
		// The templates are localized from PHP sprintf() strings, where a literal percent sign is written `%%`. Protect it before the numbered
		// placeholders are substituted (argument values may themselves contain '%') and restore it as a single '%' at the end.
		var out = String( template ).split( '%%' ).join( '\u0000' );
		for ( var i = 0; i < args.length; i++ ) {
			out = out.split( '%' + ( i + 1 ) + '$s' ).join( args[ i ] );
		}
		if ( args.length === 1 ) {
			out = out.split( '%s' ).join( args[ 0 ] );
		}
		return out.split( '\u0000' ).join( '%' );
	}

	// Stage 3 operator-found bug (Merchant Overrides QA blocker): every
	// jQuery $.post().fail() handler in this file used to collapse EVERY
	// AJAX-transport-level failure -- an expired/invalid nonce (403, from
	// check_ajax_referer()'s own default wp_die(-1, 403) on mismatch,
	// confirmed live by forging one), a PHP fatal error (500), a genuine
	// dropped connection (status 0), anything -- into one identical
	// "check your network connection" message. A merchant whose session
	// had simply gone stale (their Dashboard tab open long enough for the
	// nonce to expire) had no way to tell that from a real outage, and
	// "check your connection" is actively unhelpful advice for a stale
	// session (the fix is reloading the page, not checking Wi-Fi).
	// Bounded to a small, known set of merchant-safe messages -- no raw
	// jqXHR/response internals ever surface to the merchant.
	function aiccClassifyAjaxFailure( jqXHR ) {
		var status = jqXHR && jqXHR.status;
		if ( 0 === status ) {
			return t.requestFailedNetwork || 'Could not reach the server. Check your internet connection and try again.';
		}
		if ( 403 === status ) {
			return t.requestFailedSession || 'Your session has expired. Please reload this page and try again.';
		}
		if ( status >= 500 ) {
			return t.requestFailedServer || 'A server error occurred. Please try again in a moment.';
		}
		return t.requestFailed || 'Request failed. Check your network connection and try again.';
	}

	$( function () {

		// -----------------------------------------------------------------------
		// Product catalog sync
		// -----------------------------------------------------------------------

		var $syncBtn    = $( '#aicc-sync-btn' );
		var $syncStatus = $( '#aicc-sync-status' );

		if ( $syncBtn.length ) {
			// Owner Acceptance blocker (8992, infinite auto-sync loop): the
			// driver must never decide on its own that "something changed,
			// reload and try again". It reports what the SERVER decided
			// (synced / empty / busy / suppressed / failed) and only reloads
			// when a sync actually stored products. `auto` marks a trigger
			// the page started by itself, which the server may suppress.
			var catalogPollTimer = null;
			var catalogPollChecks = 0;
			var catalogPollReloaded = false;
			var CATALOG_POLL_MS = 20000;   // local-only status check, no Backend call
			var CATALOG_POLL_MAX = 30;     // ~10 minutes, then it stops for good

			function startCatalogStatePoll( initialState ) {
				if ( catalogPollTimer || ! initialState ) { return; }
				function tick() {
					catalogPollTimer = null;
					if ( catalogPollReloaded || catalogPollChecks++ >= CATALOG_POLL_MAX ) { return; }
					$.post( aiccAdmin.ajaxUrl, { action: 'aicc_catalog_state', nonce: aiccAdmin.nonce }, function ( response ) {
						var state = response && response.success && response.data ? response.data.state : '';
						if ( state && state !== initialState ) {
							// Server truth changed (e.g. a product was
							// published and the background sync ran):
							// show it once, no manual refresh needed.
							catalogPollReloaded = true;
							window.location.reload();
							return;
						}
						catalogPollTimer = setTimeout( tick, CATALOG_POLL_MS );
					} ).fail( function () {
						catalogPollTimer = setTimeout( tick, CATALOG_POLL_MS );
					} );
				}
				catalogPollTimer = setTimeout( tick, CATALOG_POLL_MS );
			}

			$syncBtn.on( 'click', function ( event, auto ) {
				var isAuto    = true === auto;
				var lease     = '';
				var startedAt = Date.now();
				var page      = 1;
				var perPage   = 50;
				var totals    = { created: 0, updated: 0, failed: 0, total: 0 };

				$syncBtn.prop( 'disabled', true ).text( t.syncing || 'Syncing…' );
				$syncStatus
					.removeAttr( 'style' )
					.html(
						'<div class="aicc-sync-progress">' +
							'<div id="aicc-sync-progress-text" class="aicc-sync-progress__text">' + escHtml( t.connectingStore || 'Connecting store…' ) + '</div>' +
							'<div class="aicc-sync-progress__track">' +
								'<div id="aicc-sync-progress-bar" class="aicc-sync-progress__bar"></div>' +
							'</div>' +
						'</div>'
					);

				function updateProgress( d ) {
					var totalProducts = parseInt( d.total_products || 0, 10 );
					var processed     = parseInt( d.processed || Math.min( totalProducts, page * perPage ), 10 );
					var percent       = totalProducts > 0 ? Math.min( 100, Math.round( processed / totalProducts * 100 ) ) : 100;
					var elapsed       = Math.max( 1, ( Date.now() - startedAt ) / 1000 );
					var remaining     = totalProducts > processed && processed > 0
						? Math.round( elapsed / processed * ( totalProducts - processed ) )
						: 0;

					$( '#aicc-sync-progress-bar' ).css( 'width', percent + '%' );
					var progressText = fmt(
						t.syncingProgress || 'Syncing products %1$s / %2$s (%3$s%%) · Batch %4$s',
						[ processed.toLocaleString(), totalProducts.toLocaleString(), percent, page ]
					);
					if ( remaining > 0 ) {
						progressText += ' ' + fmt( t.aboutRemaining || '· About %ss remaining', [ remaining ] );
					}
					$( '#aicc-sync-progress-text' ).text( progressText );
				}

				// EMPTY CATALOG: connected and healthy, just nothing to sync
				// yet. A stable waiting message -- not "Failed", not a
				// reload, not a retry. The server records the state; adding a
				// product resumes everything automatically.
				function showEmpty() {
					$syncBtn.prop( 'disabled', false ).text( t.syncProducts || 'Sync Products' );
					$( '#aicc-sync-progress-bar' ).css( 'width', '0%' );
					$( '#aicc-sync-progress-text' )
						.css( 'color', '#334155' )
						.text( t.emptyCatalog || "No products found yet. Copilt is connected and ready to sync. Add and publish your first product and syncing will continue automatically." );
					startCatalogStatePoll( 'empty' );
				}

				function showBusy() {
					$syncBtn.prop( 'disabled', false ).text( t.syncProducts || 'Sync Products' );
					$( '#aicc-sync-progress-bar' ).css( 'width', '0%' );
					$( '#aicc-sync-progress-text' )
						.css( 'color', '#334155' )
						.text( t.syncBusy || 'A sync is already running for this store. This page will update when it finishes.' );
					startCatalogStatePoll( 'syncing' );
				}

				function finishSync() {
					$syncBtn.prop( 'disabled', false ).text( t.syncProducts || 'Sync Products' );
					$( '#aicc-sync-progress-bar' ).css( 'width', '100%' );
					$( '#aicc-sync-progress-text' )
						.css( 'color', '#059669' )
						.text(
							fmt(
								t.syncComplete || 'Sync complete. Created: %1$s  Updated: %2$s  Failed: %3$s  Total synced: %4$s',
								[ totals.created, totals.updated, totals.failed, totals.total ]
							)
						);

					// CP2A-13 (owner-observed friction, section 7): the sync
					// itself already persists server-side with no Save
					// Changes involved at all -- what was actually missing
					// was the Getting Started checklist and Technical
					// Readiness elsewhere on this SAME page ever reflecting
					// that completion without the merchant manually
					// reloading. A brief pause to let the summary above
					// register, then an automatic reload -- the same
					// established pattern Connect AICC's own "Connected!
					// Reloading…" already uses -- so the checklist advances
					// on its own, never requiring a manual refresh.
					// Only when products were actually stored: a reload that
					// finds nothing new must never be the thing that starts
					// the next attempt.
					if ( totals.total > 0 ) {
						setTimeout( function () {
							window.location.reload();
						}, 1500 );
					}
				}

				function failSync( message ) {
					$syncBtn.prop( 'disabled', false ).text( t.retrySyncProducts || 'Retry Sync Products' );
					$( '#aicc-sync-progress-text' )
						.css( 'color', '#dc2626' )
						.text( ( t.syncFailedPrefix || 'Sync failed. Retry.' ) + ' ' + ( message || t.unknownError || 'Unknown error.' ) );
				}

				function syncBatch() {
					$.post(
						aiccAdmin.ajaxUrl,
						{
							action:   'aicc_sync_products',
							nonce:    aiccAdmin.nonce,
							page:     page,
							per_page: perPage,
							mode:     isAuto ? 'auto' : 'manual',
							lease:    lease,
						},
						function ( response ) {
							if ( ! response.success ) {
								var info = ( response.data && 'object' === typeof response.data ) ? response.data : { message: response.data };
								if ( 'suppressed' === info.code ) {
									// The server declined an automatic start
									// (empty / needs attention / backoff). Not
									// an error: restore the button, say nothing.
									$syncBtn.prop( 'disabled', false ).text( t.syncProducts || 'Sync Products' );
									$syncStatus.empty();
									return;
								}
								if ( 'busy' === info.code ) {
									showBusy();
									return;
								}
								failSync( info.needs_attention ? ( t.syncNeedsAttention || 'Sync needs attention. Use Retry Sync Products when you are ready.' ) : info.message );
								return;
							}

							var d = response.data || {};
							if ( d.empty_catalog ) {
								showEmpty();
								return;
							}
							if ( d.lease ) { lease = d.lease; }
							totals.created += parseInt( d.created || 0, 10 );
							totals.updated += parseInt( d.updated || 0, 10 );
							totals.failed  += parseInt( d.failed  || 0, 10 );
							totals.total   += parseInt( d.total   || 0, 10 );

							updateProgress( d );

							if ( d.done ) {
								finishSync();
								return;
							}

							page++;
							syncBatch();
						}
					).fail( function ( jqXHR ) {
						failSync( aiccClassifyAjaxFailure( jqXHR ) );
					} );
				}

				syncBatch();
			} );

			// CP2A-13 (owner-observed friction, section 8): "connection
			// succeeds -> AICC automatically begins catalog/order
			// synchronization" -- the merchant watches progress rather
			// than having to find and click Sync Products themselves.
			// aiccAdmin.autoSync is only ever true the one time a
			// registered store has never synced at all (see
			// enqueue_admin_scripts() in class-aicc-catalog.php); this
			// triggers the EXACT same click handler above, never a second
			// sync code path.
			if ( aiccAdmin.autoSync && ! $syncBtn.prop( 'disabled' ) ) {
				$syncBtn.trigger( 'click', [ true ] );
			} else if ( 'empty' === aiccAdmin.catalogState || 'syncing' === aiccAdmin.catalogState ) {
				// A reload that lands in a stable waiting state keeps
				// watching (locally, bounded) for the catalog to change.
				startCatalogStatePoll( aiccAdmin.catalogState );
			}
		}

		// -----------------------------------------------------------------------
		// Recommendations preview
		// -----------------------------------------------------------------------

		var $recBtn     = $( '#aicc-rec-preview-btn' );
		var $recResults = $( '#aicc-rec-results' );

		if ( $recBtn.length ) {
			$recBtn.on( 'click', function () {
				var productId = $( '#aicc-rec-product' ).val();

				if ( ! productId ) {
					$recResults.html( '<p class="aicc-op-helper">' + escHtml( t.chooseProductHint || 'Choose a product to preview the recommendations that will appear in the widget.' ) + '</p>' );
					return;
				}

				$recBtn.prop( 'disabled', true ).text( t.loading || 'Loading…' );
				$recResults.html( '<p class="aicc-op-helper">' + escHtml( t.preparingPreview || 'Preparing recommendation preview…' ) + '</p>' );

				$.post(
					aiccAdmin.ajaxUrl,
					{
						action:     'aicc_preview_recommendations',
						nonce:      aiccAdmin.nonce,
						product_id: productId,
						limit:      10,
					},
					function ( response ) {
						$recBtn.prop( 'disabled', false ).text( t.previewRecommendations || 'Preview Recommendations' );

						if ( ! response.success ) {
							$recResults.html(
								'<p class="aicc-op-helper aicc-op-helper--error">' + escHtml( t.previewFailedPrefix || 'Preview failed.' ) + ' ' +
								escHtml( response.data || t.pleaseTryAgain || 'Please try again.' ) +
								'</p>'
							);
							return;
						}

						var items = response.data;

						if ( ! items || items.length === 0 ) {
							$recResults.html(
								'<p class="aicc-op-helper">' + escHtml( t.noRecommendationsYet || 'No recommendations found yet. As more shoppers place orders, preview results will appear here.' ) + '</p>'
							);
							return;
						}

						// R2H closure fix: the backend enforces a hard ceiling
						// of 50 results (app/routers/recommendations.py's
						// own `Query(10, ge=1, le=50)`), and this Plugin's
						// own server-side clamp allows the same ceiling --
						// confirmed NOT inherently/provably small (a
						// popular product's real pair-generation history is
						// itself unbounded; only the API's own LIMIT caps
						// the response). Desktop's existing max-height +
						// internal scroll (see the .aicc-preview-results
						// CSS rule) already handles that ceiling and is
						// UNCHANGED here. Mobile deliberately does not use
						// a nested scroll box (see that same rule's own
						// R2H comment) -- so on mobile specifically, a long
						// result set is bounded instead via an initial
						// N + "Show more" reveal, evaluated ONCE at render
						// time against the exact same breakpoint the CSS
						// bounding rule itself uses, so the two stay in
						// sync by construction rather than by two
						// independently-maintained numbers.
						var MOBILE_INITIAL_VISIBLE = 5; // ~110px/card + 10px gap at 375px (measured) -- 5 cards is the largest count that still leaves the "Show more" control on-screen without pre-scrolling on a common ~812px-tall phone viewport.
						var isMobileResultsView = window.matchMedia( '(max-width: 960px)' ).matches;

						var html = '<div class="aicc-preview-grid">';

						$.each( items, function ( i, item ) {
							var price = ( item.price !== null && item.price !== undefined )
								? '$' + parseFloat( item.price ).toFixed( 2 )
								: '-';
							var pairCount = parseInt( item.pair_count || 0, 10 );
							var meta = price;
							if ( pairCount > 0 ) {
								var boughtTemplate = pairCount === 1
									? ( t.boughtTogetherOne || 'Bought together %s time' )
									: ( t.boughtTogetherMany || 'Bought together %s times' );
								meta += ' · ' + fmt( boughtTemplate, [ pairCount.toLocaleString() ] );
							}

							var isExtra = isMobileResultsView && i >= MOBILE_INITIAL_VISIBLE;
							html += '<div class="aicc-preview-item' + ( isExtra ? ' aicc-preview-item--extra' : '' ) + '">';
							html += '<div class="aicc-preview-thumb">';
							if ( item.image_url ) {
								html += '<img src="' + escAttr( item.image_url ) + '" alt="' + escAttr( item.name || '' ) + '">';
							}
							html += '</div>';
							html += '<div>';
							html += '<div class="aicc-preview-name">' + escHtml( item.name || t.product || 'Product' ) + '</div>';
							html += '<div class="aicc-preview-meta">' + escHtml( meta ) + '</div>';
							html += '</div>';
							if ( item.permalink ) {
								html += '<a class="aicc-preview-link" href="' + escAttr( item.permalink ) + '" target="_blank" rel="noopener">' + escHtml( t.viewProduct || 'View' ) + '</a>';
							}
							html += '</div>';
						} );

						html += '</div>';

						var hiddenCount = isMobileResultsView ? Math.max( 0, items.length - MOBILE_INITIAL_VISIBLE ) : 0;
						if ( hiddenCount > 0 ) {
							html += '<button type="button" class="aicc-preview-show-more">' + escHtml( fmt( t.showMoreResults || 'Show %s more', [ hiddenCount.toLocaleString() ] ) ) + '</button>';
						}

						var returnedTemplate = items.length === 1
							? ( t.recommendationsReturnedOne || '%s recommendation returned.' )
							: ( t.recommendationsReturnedMany || '%s recommendations returned.' );
						html += '<p class="aicc-op-helper">' + escHtml( fmt( returnedTemplate, [ items.length ] ) ) + '</p>';

						// Full replace, same as before -- naturally resets
						// any previous expansion state (and its now-stale
						// click handler) to freshly-collapsed on every new
						// preview, including a product switch. No handler
						// leak: the old $recResults subtree (and any
						// listener bound to it) is discarded by .html(),
						// not reused.
						$recResults.html( html );

						if ( hiddenCount > 0 ) {
							$recResults.find( '.aicc-preview-show-more' ).on( 'click', function () {
								$recResults.find( '.aicc-preview-item--extra' ).removeClass( 'aicc-preview-item--extra' );
								$( this ).remove();
							} );
						}
					}
				).fail( function ( jqXHR ) {
					$recBtn.prop( 'disabled', false ).text( t.previewRecommendations || 'Preview Recommendations' );
					$recResults.html(
						'<p class="aicc-op-helper aicc-op-helper--error">' + escHtml( aiccClassifyAjaxFailure( jqXHR ) ) + '</p>'
					);
				} );
			} );
		}

		// -----------------------------------------------------------------------
		// Merchant Overrides -- live rule-summary sentence (R2H closure
		// addendum, Section J). Purely a readback of the form's own field
		// values, composed client-side -- never submitted itself, never a
		// second source of truth for what actually gets saved. Updates on
		// every relevant field change; clears itself (collapses via the
		// companion :empty CSS rule) whenever there isn't yet enough
		// information to say something both concrete AND accurate --
		// deliberately stays silent rather than guess.
		// -----------------------------------------------------------------------

		var $overrideForm = $( '#aicc-override-form' );

		if ( $overrideForm.length ) {
			var $overrideSource  = $( '#aicc-override-source' );
			var $overrideType    = $( '#aicc-override-type' );
			var $overrideTarget  = $( '#aicc-override-target' );
			var $overrideSummary = $( '#aicc-override-summary' );

			var overrideSummaryTemplates = {
				pin:          t.overrideSummaryPin || 'When shoppers view %1$s, %2$s will be kept pinned near the top of its recommendations.',
				exclude:      t.overrideSummaryExclude || 'When shoppers view %1$s, %2$s will never appear in its recommendations.',
				prefer:       t.overrideSummaryPrefer || 'When shoppers view %1$s, %2$s will get extra priority in its recommendations.',
				// Stage 3 merchant-semantics review finding: "shown less
				// often" implied an occasional/probabilistic suppression
				// that doesn't exist -- the real mechanic is a rank
				// adjustment applied on every single request (never a
				// frequency/sampling effect), and the item can still
				// appear in the top spot when there aren't enough
				// alternatives. Reworded to describe rank, with that
				// caveat stated plainly rather than left implicit.
				deprioritize: t.overrideSummaryDeprioritize || 'When shoppers view %1$s, %2$s will rank lower in its recommendations when better alternatives exist. It may still appear if there aren’t enough of those.'
			};
			// Stage 3 merchant-semantics review finding: a "general" rule
			// (no target product chosen) does NOT affect the SOURCE
			// product's own recommendation list -- it makes the source
			// product itself the one being pinned/excluded/preferred/
			// deprioritized on every OTHER product's list, store-wide.
			// The single shared template this used to route through described
			// the opposite ("apply broadly to %1$s's recommendations"),
			// which a merchant would reasonably read as "control what shows
			// on %1$s's own page." Replaced with one accurate template per
			// action, mirroring the pair-specific set above instead of a
			// single generic sentence that hid which direction the rule
			// actually runs.
			var overrideSummaryGeneralTemplates = {
				pin:          t.overrideSummaryGeneralPin || '%1$s will be pinned near the top of recommendations across your whole store, for any product a shopper views - not just recommendations for %1$s itself.',
				exclude:      t.overrideSummaryGeneralExclude || '%1$s will never appear in recommendations anywhere in your store, no matter which product a shopper is viewing.',
				prefer:       t.overrideSummaryGeneralPrefer || '%1$s will get extra priority in recommendations across your whole store, for any product a shopper views.',
				deprioritize: t.overrideSummaryGeneralDeprioritize || '%1$s will rank lower in recommendations across your whole store when better alternatives exist. It may still appear if there aren’t enough of those.'
			};

			// SelectWoo keeps a real, matching <option> in the underlying
			// <select> for whatever item the AJAX dropdown selected (that
			// <select> IS what the form actually submits), so reading its
			// .text() here reads the same data the form itself will send --
			// not a second, independent guess at the product name.
			function selectedText( $select ) {
				var $opt = $select.find( 'option:selected' );
				return $opt.length ? $.trim( $opt.text() ) : '';
			}

			function updateOverrideSummary() {
				var sourceText = selectedText( $overrideSource );
				var targetText = selectedText( $overrideTarget );
				var actionKey  = $overrideType.val();

				if ( ! sourceText ) {
					$overrideSummary.empty();
					return;
				}

				if ( targetText ) {
					var template = overrideSummaryTemplates[ actionKey ];
					if ( ! template ) {
						$overrideSummary.empty();
						return;
					}
					$overrideSummary.text( fmt( template, [ sourceText, targetText ] ) );
				} else {
					var generalTemplate = overrideSummaryGeneralTemplates[ actionKey ];
					if ( ! generalTemplate ) {
						$overrideSummary.empty();
						return;
					}
					$overrideSummary.text( fmt( generalTemplate, [ sourceText ] ) );
				}
			}

			// SelectWoo fires a real 'change' event on the underlying
			// <select> for both an AJAX selection and the data-allow_clear
			// clear button -- one 'change' listener covers both, same as
			// the plain <select> (#aicc-override-type) below it.
			$overrideSource.on( 'change', updateOverrideSummary );
			$overrideTarget.on( 'change', updateOverrideSummary );
			$overrideType.on( 'change', updateOverrideSummary );
		}

		// -----------------------------------------------------------------------
		// Recommendation Strategy (Scoring Configuration redesign, R2I) --
		// preset <-> advanced-field sync, "Custom" detection, live
		// plain-language summary, price-guard field dimming, and reset to
		// recommended defaults. Every number here is read from the form's
		// own DOM (data attributes rendered server-side from verified
		// values) -- never a second, hardcoded copy of the presets or
		// defaults that could drift from includes/class-aicc-settings.php's
		// own scoring_config_presets()/scoring_config_recommended_defaults().
		// -----------------------------------------------------------------------

		var $scoringForm = $( '#aicc-scoring-form' );

		if ( $scoringForm.length ) {
			var $presetRadios   = $scoringForm.find( 'input[name="aicc_scoring_preset"]' );
			var $customNote     = $( '#aicc-scoring-preset-custom-note' );
			var $summaryText    = $( '#aicc-scoring-summary-text' );
			var $kFbt           = $( '#aicc-k-fbt' );
			var $kCategory      = $( '#aicc-k-category' );
			var $priceEnabled   = $( '#aicc-price-ranking-enabled' );
			var $priceGuardField = $( '#aicc-price-ratio-guard-field' );
			var $noSourcesWarning = $( '#aicc-scoring-no-sources-warning' );
			var $capabilityToggles = $scoringForm.find( '.aicc-source-grid input[type="checkbox"]' );

			// Loose float equality: values round-trip through an HTML
			// number input and PHP's numeric cast, so exact binary
			// equality isn't guaranteed even when nothing meaningfully
			// changed.
			function nearlyEqual( a, b ) {
				return Math.abs( parseFloat( a ) - parseFloat( b ) ) < 0.001;
			}

			function findMatchingPreset() {
				var kFbtVal = $kFbt.val();
				var kCategoryVal = $kCategory.val();
				var match = null;
				$presetRadios.each( function () {
					var $radio = $( this );
					if ( nearlyEqual( $radio.data( 'k-fbt' ), kFbtVal ) && nearlyEqual( $radio.data( 'k-category' ), kCategoryVal ) ) {
						match = $radio;
						return false;
					}
				} );
				return match;
			}

			function defaultSummary() {
				return t.scoringSummaryCustom || 'Your current settings are a custom mix of purchase-pattern and category-relationship weighting.';
			}

			function updatePriceGuardVisibility() {
				var guardOff = ! $priceEnabled.prop( 'checked' );
				// S8 accessibility finding: the CSS-only opacity dim communicated
				// this field's dependence on the toggle to sighted users only --
				// a screen reader user tabbing to it heard a perfectly normal,
				// fully-editable number field with no indication the toggle above
				// makes it currently inert. `readonly` (not `disabled`) gives that
				// a real semantic AND keeps the field's value in the form
				// submission -- a `disabled` field is omitted from POST entirely,
				// which would break the server-side validation that expects this
                                // field to always be present.
				$priceGuardField.toggleClass( 'aicc-field--dimmed', guardOff );
				$priceGuardField.find( 'input' ).prop( 'readonly', guardOff );
			}

			// AS2 review finding (non-technical-merchant comprehension check):
			// with every data source off, the section's own "your strategy
			// only works with the sources switched on here" copy reads as an
			// alarming, unexplained rule rather than a concrete consequence.
			// This states the practical effect plainly instead of leaving the
			// merchant to infer it.
			function updateNoSourcesWarning() {
				var anyOn = $capabilityToggles.filter( ':checked' ).length > 0;
				$noSourcesWarning.prop( 'hidden', anyOn );
			}

			// Re-reads current field state and reconciles the whole
			// section: which preset (if any) is selected, the custom
			// note, and the live summary sentence -- called after ANY
			// relevant change, not just preset clicks, so a manual edit
			// of an Advanced Settings number is reflected immediately.
			function reconcileScoringUI() {
				var match = findMatchingPreset();
				$presetRadios.prop( 'checked', false );
				if ( match ) {
					match.prop( 'checked', true );
					$customNote.prop( 'hidden', true );
					$summaryText.text( match.data( 'summary' ) || defaultSummary() );
				} else {
					$customNote.prop( 'hidden', false );
					$summaryText.text( defaultSummary() );
				}
				updatePriceGuardVisibility();
				updateNoSourcesWarning();
			}

			$presetRadios.on( 'change', function () {
				var $radio = $( this );
				$kFbt.val( $radio.data( 'k-fbt' ) );
				$kCategory.val( $radio.data( 'k-category' ) );
				reconcileScoringUI();
			} );

			// Any manual edit anywhere in Advanced Settings can change
			// which preset (if any) currently matches -- not just the two
			// weight fields, since the summary/preset-match check itself
			// only depends on k_fbt/k_category, but the price-guard
			// dimming depends on the toggle too.
			$scoringForm.find( '[data-scoring-field]' ).on( 'input change', reconcileScoringUI );
			$priceEnabled.on( 'change', reconcileScoringUI );
			$capabilityToggles.on( 'change', reconcileScoringUI );

			// Stage 1B-R2I Advanced Settings visual redesign (Section 12):
			// "Unsaved changes" indicator -- a merchant editing a preset, an
			// Advanced Settings number, the price toggle, or a data source
			// previously had no way to tell the form had changed until they
			// either saved or reloaded. Baseline snapshot is the form's
			// serialized state as rendered (i.e. the last saved state, since
			// this section is only ever re-rendered after a fresh load or a
			// save-triggered redirect).
			var $unsavedIndicator = $( '#aicc-scoring-unsaved-indicator' );
			var scoringInitialSnapshot = $scoringForm.serialize();
			function updateUnsavedIndicator() {
				$unsavedIndicator.prop( 'hidden', $scoringForm.serialize() === scoringInitialSnapshot );
			}
			$scoringForm.on( 'input change', updateUnsavedIndicator );

			$( '#aicc-scoring-reset-btn' ).on( 'click', function () {
				var $btn = $( this );
				if ( ! window.confirm( $btn.data( 'confirm' ) || 'Reset all Recommendation Strategy settings to their recommended defaults?' ) ) {
					return;
				}
				$kFbt.val( $btn.data( 'default-k-fbt' ) );
				$kCategory.val( $btn.data( 'default-k-category' ) );
				$( '#aicc-half-life' ).val( $btn.data( 'default-half-life' ) );
				$( '#aicc-price-ratio-guard' ).val( $btn.data( 'default-price-guard' ) );
				$priceEnabled.prop( 'checked', '1' === String( $btn.data( 'default-price-enabled' ) ) );
				// S1/S4 review finding: Reset previously left the capability
				// toggles untouched, even though scoring_config_recommended_defaults()
				// already defines a recommended value for each -- jQuery
				// auto-parses this data-* attribute's JSON content into a
				// plain object, matching the same convention used for every
				// other default value on this button.
				var defaultCapabilities = $btn.data( 'default-capabilities' );
				if ( defaultCapabilities && 'object' === typeof defaultCapabilities ) {
					$.each( defaultCapabilities, function ( capabilityKey, isEnabled ) {
						$( '#aicc-capability-' + capabilityKey ).prop( 'checked', !! isEnabled );
					} );
				}
				reconcileScoringUI();
				// .val()/.prop() above don't themselves fire 'input'/'change',
				// so the delegated listener that normally drives the unsaved
				// indicator never runs for a Reset click -- update it directly.
				updateUnsavedIndicator();
			} );

			// Stage 1B-R2I Advanced Settings visual redesign (Section 15):
			// server-side validation already rejects an out-of-range/
			// non-numeric value (run_update_scoring_config()) and the
			// page-top banner already names which field via its own message
			// text -- this renders that SAME message a second time, inline,
			// next to the actual field, and opens Advanced Settings if the
			// field lives inside that collapsed disclosure (a merchant
			// should never have to reverse-engineer a generic page-top
			// error back to a hidden field themselves).
			var $scoringErrorNotice = $( '#aicc-scoring-error-notice' );
			var scoringFieldPostKeyToId = {
				aicc_k_fbt: 'aicc-k-fbt',
				aicc_k_category: 'aicc-k-category',
				aicc_half_life_days: 'aicc-half-life',
				aicc_price_ratio_guard_multiple: 'aicc-price-ratio-guard'
			};
			if ( $scoringErrorNotice.length && $scoringErrorNotice.data( 'field' ) ) {
				var scoringFieldId = scoringFieldPostKeyToId[ $scoringErrorNotice.data( 'field' ) ];
				var $scoringErrorField = scoringFieldId ? $( '#' + scoringFieldId ) : $( [] );
				var $scoringErrorTarget = scoringFieldId ? $( '#' + scoringFieldId + '-error' ) : $( [] );
				var $noticeMessage = $scoringErrorNotice.find( 'p' ).clone();
				$noticeMessage.find( 'strong' ).remove();
				var scoringErrorText = $.trim( $noticeMessage.text() );
				if ( $scoringErrorField.length && $scoringErrorTarget.length && scoringErrorText ) {
					$scoringErrorTarget.text( scoringErrorText ).prop( 'hidden', false );
					var $scoringErrorDetails = $scoringErrorField.closest( '#aicc-advanced-details' );
					if ( $scoringErrorDetails.length ) {
						$scoringErrorDetails.prop( 'open', true );
					}
					$scoringErrorField.trigger( 'focus' );
					if ( $scoringErrorField[ 0 ] && $scoringErrorField[ 0 ].scrollIntoView ) {
						$scoringErrorField[ 0 ].scrollIntoView( { block: 'center' } );
					}
				}
			}

			reconcileScoringUI();
		}

		// -----------------------------------------------------------------------
		// Product Analytics CSV export (Stage 1B-R2K Phase D13-D15)
		// -----------------------------------------------------------------------

		// Deliberately NOT preventDefault()'d: the form submits natively as a
		// GET so the browser handles the Content-Disposition: attachment
		// response as a normal file download, matching Phase D15's "no fake
		// progress bars/no page-breaking navigation" requirement -- this
		// handler only disables the button briefly so a merchant waiting on a
		// large catalog's export can't double-click and trigger two exports.
		// A native form submit gives no JS completion callback, so the
		// button is simply re-enabled after a fixed delay rather than left
		// disabled indefinitely if something goes wrong.
		//
		// Phase E review finding: this delay must cover the REAL worst-case
		// request duration, not an arbitrary short guess -- run_export_products_csv()
		// on the PHP side uses a 60s wp_remote_get() timeout (sized against
		// the measured 20,000-product generation time), and that request is
		// fully blocking/buffered, so a legitimate large export can still be
		// in flight well past a too-short re-enable window, letting a
		// merchant's second click launch a real second full export. 65s
		// keeps the button disabled for the entire possible duration of one
		// request (60s timeout + margin) before allowing another.
		// Stage 1B-R2L (K1/K7 review findings, IMPORTANT). A native GET
		// form submit gives this page no JS completion callback for a
		// successful download -- but a `Content-Disposition: attachment`
		// response never navigates the page away either, so response
		// headers (including a Set-Cookie the PHP side sends the instant
		// it starts streaming the CSV) DO land in this same page's
		// document.cookie. Polling for that cookie is the standard
		// technique for detecting non-AJAX download completion (the same
		// approach jQuery.fileDownload popularized). A genuine sub-second
		// export now re-enables the button in well under a second instead
		// of always waiting the full worst-case window.
		var EXPORT_BUTTON_REENABLE_MS = 65000; // hard safety-net ceiling only, see below.
		var EXPORT_POLL_INTERVAL_MS   = 250;
		var EXPORT_COOKIE_NAME        = 'aicc_export_download_token';
		var $exportForm   = $( '#aicc-export-form' );
		var $exportBtn    = $( '#aicc-export-btn' );
		var $exportStatus = $( '#aicc-export-status' );
		var $exportToken  = $( '#aicc-export-download-token' );

		function readCookie( name ) {
			var match = document.cookie.match( new RegExp( '(?:^|; )' + name + '=([^;]*)' ) );
			return match ? decodeURIComponent( match[ 1 ] ) : null;
		}

		function clearCookie( name ) {
			document.cookie = name + '=; Max-Age=0; path=/';
		}

		if ( $exportForm.length && $exportBtn.length ) {
			$exportForm.on( 'submit', function () {
				var token = 'exp' + Date.now() + Math.random().toString( 36 ).slice( 2 );
				if ( $exportToken.length ) {
					$exportToken.val( token );
				}

				$exportBtn.prop( 'disabled', true ).text( t.exporting || 'Exporting…' );
				// K7 review finding (IMPORTANT): this used to also move
				// DOM focus into #aicc-export-status via
				// .attr('tabindex','-1').trigger('focus') -- that element
				// is permanently visually hidden (.screen-reader-text), so
				// a sighted keyboard user's visible focus ring vanished
				// entirely with no restore path. aria-live="polite" on
				// this element already announces text changes to screen
				// readers without needing focus moved onto it at all, so
				// the fix is simply to stop moving focus, not to move it
				// somewhere else.
				if ( $exportStatus.length ) {
					$exportStatus.text( t.exporting || 'Exporting…' );
				}

				var settled = false;
				var pollId  = window.setInterval( function () {
					if ( readCookie( EXPORT_COOKIE_NAME ) !== token ) {
						return;
					}
					settled = true;
					window.clearInterval( pollId );
					clearCookie( EXPORT_COOKIE_NAME );
					$exportBtn.prop( 'disabled', false ).text( t.exportProductData || 'Export product data' );
					if ( $exportStatus.length ) {
						// K7 review finding (IMPORTANT): success previously had
						// no distinct announcement at all -- the status text
						// just silently reverted to the button's own idle
						// label a minute later. Now a genuinely different,
						// honest completion message.
						$exportStatus.text( t.exportReady || 'Export ready: check your downloads' );
					}
				}, EXPORT_POLL_INTERVAL_MS );

				// Safety-net ceiling: covers the case the cookie is never
				// seen at all (e.g. cookies blocked) -- falls back to the
				// prior unconditional-reset behavior rather than leaving
				// the button disabled forever.
				window.setTimeout( function () {
					if ( settled ) {
						return;
					}
					window.clearInterval( pollId );
					$exportBtn.prop( 'disabled', false ).text( t.exportProductData || 'Export product data' );
					if ( $exportStatus.length ) {
						$exportStatus.text( t.exportProductData || 'Export product data' );
					}
				}, EXPORT_BUTTON_REENABLE_MS );
			} );
		}

	} );

	function escHtml( value ) {
		return String( value || '' )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' );
	}

	function escAttr( value ) {
		return escHtml( value ).replace( /"/g, '&quot;' );
	}

} )( jQuery );
