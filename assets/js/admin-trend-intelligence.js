/**
 * PR4a -- Trend Intelligence Dashboard Foundation (2026-08-13). NOT the
 * complete original RFC PR4 -- see includes/class-aicc-trend-intelligence.php's
 * own doc-comment for the full list of deferred capabilities.
 *
 * Vanilla jQuery, no build step -- matches assets/js/admin-sync.js's own
 * exact convention (this Plugin has no bundler/webpack anywhere). Handles
 * ONLY the 3 genuinely interactive AJAX flows (check trend / refresh /
 * save-as-idea); every other Trend Intelligence Dashboard action (Product
 * Idea watch/unwatch/transition, watchlist job enqueue/status) is a plain
 * nonce'd link or form handled entirely server-side (includes/class-aicc-
 * trend-intelligence.php's own admin_init dispatcher) -- no JS needed for
 * those at all.
 *
 * Safety: every Backend-derived value is passed through escHtml()/escAttr()
 * before being interpolated into an .html() string -- the SAME two safe,
 * manual-escaping helpers admin-sync.js already defines and uses for its
 * own recommendation-preview rendering (duplicated here rather than shared,
 * matching this codebase's own per-file, no-shared-utils-module convention
 * for its vanilla JS files). No raw HTML sink is ever fed an unescaped value.
 */
( function ( $ ) {
	'use strict';

	if ( 'undefined' === typeof aiccTrendIntelligence ) {
		return;
	}

	var t = aiccTrendIntelligence.strings || {};

	function escHtml( value ) {
		return String( value || '' )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' );
	}

	function escAttr( value ) {
		return escHtml( value ).replace( /"/g, '&quot;' );
	}

	function trajectoryLabel( code ) {
		if ( 'surging' === code ) return t.trajectorySurging || 'rising';
		if ( 'stable' === code ) return t.trajectoryStable || 'steady';
		if ( 'declining' === code ) return t.trajectoryDeclining || 'declining';
		return '';
	}

	function signalLabel( code ) {
		if ( 'strong' === code ) return t.signalStrong || 'strong signal';
		if ( 'moderate' === code ) return t.signalModerate || 'moderate signal';
		if ( 'weak' === code ) return t.signalWeak || 'early, weak signal';
		return '';
	}

	function sourceLabel( code ) {
		if ( 'google' === code ) return t.sourceGoogle || 'Google search interest';
		if ( 'amazon' === code ) return t.sourceAmazon || 'Amazon marketplace activity';
		if ( 'social' === code ) return t.sourceSocial || 'social media engagement';
		return '';
	}

	/**
	 * Maps the AJAX error `status` (mirrors AICC_Trend_Intelligence::
	 * safe_error_message()'s own server-side vocabulary exactly, so the
	 * merchant sees the identical wording whether the failure happened
	 * server-side or is being composed here) to a fixed, safe sentence.
	 * The PHP side already sends a ready-made `message` string for every
	 * error response -- this is only a client-side fallback for the rare
	 * transport-level (`.fail()`) case, which has no server-composed
	 * message to use at all.
	 */
	function genericErrorMessage() {
		return t.requestFailed || 'Request failed. Check your network connection and try again.';
	}

	function renderResult( $target, data ) {
		var parts = [];
		if ( null !== data.trend_score && undefined !== data.trend_score ) {
			var summary = data.trend_score + '/100';
			var traj = trajectoryLabel( data.trajectory_code );
			var sig = signalLabel( data.signal_strength_code );
			if ( traj ) summary += ' • ' + traj;
			if ( sig ) summary += ' • ' + sig;
			parts.push( '<div class="aicc-trend-result-card__score">' + escHtml( summary ) + '</div>' );
		}

		var src = sourceLabel( data.dominant_source );
		if ( src ) {
			var strongestTemplate = t.strongestSignal || 'Strongest contributing signal: %s';
			parts.push( '<p class="aicc-trend-result-card__note">' + escHtml( strongestTemplate.replace( '%s', src ) ) + '</p>' );
		}

		parts.push( '<p class="aicc-trend-result-card__note">' + escHtml( data.cache_hit ? ( t.cachedResult || 'This is a cached result from an earlier check.' ) : ( t.freshResult || 'This was just checked now.' ) ) + '</p>' );
		if ( data.partial_data ) {
			parts.push( '<p class="aicc-trend-result-card__note">' + escHtml( t.partialData || 'Based on limited market-source coverage for this check.' ) + '</p>' );
		}
		parts.push( '<p class="aicc-trend-result-card__note">' + escHtml( t.notGuarantee || 'This reflects market interest, not a guarantee of sales for your store.' ) + '</p>' );

		parts.push( '<div class="aicc-operation-card__actions aicc-mt-10">' );
		if ( data.trend_query_id ) {
			parts.push( '<button type="button" class="button button-secondary aicc-op-btn aicc-op-btn--secondary" id="aicc-trend-refresh-btn" data-trend-query-id="' + escAttr( data.trend_query_id ) + '">' + escHtml( t.refresh || 'Refresh' ) + '</button> ' );
			parts.push( '<button type="button" class="button button-secondary aicc-op-btn aicc-op-btn--secondary" id="aicc-trend-save-btn" data-trend-query-id="' + escAttr( data.trend_query_id ) + '">' + escHtml( t.saveAsIdea || 'Save as Product Idea' ) + '</button>' );
		}
		parts.push( '</div>' );
		parts.push( '<p class="aicc-op-helper aicc-mt-8" id="aicc-trend-save-status"></p>' );

		$target.html( '<div class="aicc-trend-result-card">' + parts.join( '' ) + '</div>' );
	}

	function renderError( $target, message ) {
		$target.html( '<p class="aicc-op-helper aicc-op-helper--error">' + escHtml( message || genericErrorMessage() ) + '</p>' );
	}

	$( function () {
		var $queryInput = $( '#aicc-trend-query' );
		var $geoSelect   = $( '#aicc-trend-geo' );
		var $tfSelect    = $( '#aicc-trend-timeframe' );
		var $checkBtn    = $( '#aicc-trend-query-btn' );
		var $result      = $( '#aicc-trend-result' );

		if ( ! $checkBtn.length ) {
			return;
		}

		function runQuery( extraData, onDone ) {
			var data = $.extend( {
				action: 'aicc_trend_query',
				nonce: aiccTrendIntelligence.nonce,
				query: $queryInput.val(),
				geo: $geoSelect.val(),
				timeframe: $tfSelect.val(),
			}, extraData || {} );

			$.post( aiccTrendIntelligence.ajaxUrl, data, function ( response ) {
				if ( ! response.success ) {
					renderError( $result, ( response.data && response.data.message ) || genericErrorMessage() );
					onDone();
					return;
				}
				renderResult( $result, response.data );
				onDone();
			} ).fail( function () {
				renderError( $result, genericErrorMessage() );
				onDone();
			} );
		}

		$checkBtn.on( 'click', function () {
			var query = ( $queryInput.val() || '' ).trim();
			if ( ! query ) {
				renderError( $result, t.enterQuery || 'Please enter a product or category to check.' );
				return;
			}
			$checkBtn.prop( 'disabled', true ).text( t.checking || 'Checking…' );
			$result.html( '<p class="aicc-op-helper">' + escHtml( t.checking || 'Checking…' ) + '</p>' );

			runQuery( {}, function () {
				$checkBtn.prop( 'disabled', false ).text( t.checkTrend || 'Check Market Trend' );
			} );
		} );

		// Delegated handlers -- the Refresh/Save buttons only exist once a
		// result has actually rendered.
		$result.on( 'click', '#aicc-trend-refresh-btn', function () {
			var $btn = $( this );
			var trendQueryId = $btn.data( 'trend-query-id' );
			$btn.prop( 'disabled', true ).text( t.refreshing || 'Refreshing…' );

			$.post( aiccTrendIntelligence.ajaxUrl, {
				action: 'aicc_trend_query_refresh',
				nonce: aiccTrendIntelligence.nonce,
				trend_query_id: trendQueryId,
			}, function ( response ) {
				if ( ! response.success ) {
					renderError( $result, ( response.data && response.data.message ) || genericErrorMessage() );
					return;
				}
				renderResult( $result, response.data );
			} ).fail( function () {
				renderError( $result, genericErrorMessage() );
			} );
		} );

		$result.on( 'click', '#aicc-trend-save-btn', function () {
			var $btn = $( this );
			var trendQueryId = $btn.data( 'trend-query-id' );
			var $status = $( '#aicc-trend-save-status' );
			$btn.prop( 'disabled', true ).text( t.saving || 'Saving…' );

			$.post( aiccTrendIntelligence.ajaxUrl, {
				action: 'aicc_trend_save_idea',
				nonce: aiccTrendIntelligence.nonce,
				trend_query_id: trendQueryId,
			}, function ( response ) {
				$btn.prop( 'disabled', false ).text( t.saveAsIdea || 'Save as Product Idea' );
				if ( ! response.success ) {
					$status.css( 'color', '#dc2626' ).text( ( response.data && response.data.message ) || genericErrorMessage() );
					return;
				}
				$status.css( 'color', '' ).text( ( t.savedAsIdea || 'Saved as a Product Idea.' ) + ' ' + ( t.reloadToSeeIdea || 'Reload this page to see it in your Product Ideas list.' ) );
			} ).fail( function () {
				$btn.prop( 'disabled', false ).text( t.saveAsIdea || 'Save as Product Idea' );
				$status.css( 'color', '#dc2626' ).text( genericErrorMessage() );
			} );
		} );
	} );

} )( jQuery );
