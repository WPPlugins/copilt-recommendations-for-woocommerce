/* Copilt Recommendations for WooCommerce - Reco conversational Dashboard assistant (admin-only)
 *
 * Deterministic MVP (Active-Copilt round, 2026-07-30): no external LLM, no
 * API key, no network call other than this plugin's own admin-ajax action.
 * Architecture split matches includes/class-aicc-reco.php: this file owns
 * only rendering and interaction - intent classification, response
 * construction, and Store-context collection all live server-side. This
 * file renders only the validated JSON response object it receives; no
 * response field is ever injected as raw HTML (textContent throughout,
 * plus the same attr()/safeUrl() escaping convention assets/js/widget.js
 * already uses for anything that must become a link).
 *
 * Interaction model (from the dedicated Conversational UX + IA review this
 * round): a small, low-profile, docked launcher tab - never a floating
 * circular bubble, which would sit over the Dashboard's long scroll for the
 * entire session. Desktop: right-side push drawer. Mobile (<= 600px,
 * matching this plugin's own existing breakpoint): bottom sheet. Both are
 * the SAME markup; only CSS media queries change the presentation, so
 * there is no JS branching on viewport width to keep in sync.
 */
( function () {
	'use strict';

	// Stage 6 compatibility fix: guards against this whole script running
	// twice on one Dashboard page load -- without it, a second launcher/
	// panel instance would be built and both would race for the same
	// localStorage history key.
	if ( window.__aiccRecoLoaded ) {
		return;
	}
	window.__aiccRecoLoaded = true;

	var cfg = window.aiccReco;
	if ( ! cfg || ! cfg.ajaxUrl ) {
		return;
	}

	var t = cfg.strings || {};
	var HISTORY_KEY = 'aicc_reco_history_' + ( cfg.userId || '0' );

	// Stage 1B-R2L Ask Reco final closure (§2.3): card block labels (e.g.
	// "Why it matters") are rendered from this live `t` object, populated
	// once via wp_localize_script() at page load, keyed off the locale
	// active at THAT moment. Every renderCard()/renderRecoResponse() call
	// used to read `t` directly regardless of whether it was rendering a
	// brand-new response or REPLAYING an old one from `history` -- so a
	// real mid-session locale change (e.g. an admin toggling their own
	// Profile -> Language, which reloads this page with a new `t`) made
	// every historical card's chrome (labels) suddenly render in the NEW
	// locale while that same message's own prose (title/message/card
	// content, all server-composed strings stored verbatim in `history`)
	// stayed in whatever locale it was actually generated under --
	// producing a visibly mixed-locale card. Fixed by snapshotting the
	// exact label strings a card can reference, once, at the moment a
	// `reco` turn is pushed to `history` (see submitQuestion()'s success
	// handler) -- captured while `t` still reflects the locale that
	// response was genuinely created under, before any later switch could
	// change it. replayHistory() then passes each turn's OWN snapshot back
	// into renderRecoResponse()/renderCard(), instead of the live `t` --
	// each historical card keeps the chrome it was born with; only a
	// genuinely NEW response (which never received a snapshot at push time
	// until this exact call site creates one) follows the CURRENT locale,
	// via the plain `labels || t` fallback below staying live for that
	// one case. A `history` entry saved by an OLDER version of this file
	// (persisted in sessionStorage, no `labels` field at all) falls back
	// to the live `t` too -- the same "wrong locale until the tab is
	// closed" behavior this fix closes, not a new regression, and self-
	// heals the next time that entry's own turn is naturally replaced.
	function snapshotCardLabels() {
		return {
			whyItMatters: t.whyItMatters,
			nextAction: t.nextAction,
			likelyReason: t.likelyReason,
			recommendedAction: t.recommendedAction,
			whatIChecked: t.whatIChecked,
			whatsMissing: t.whatsMissing,
			howIKnow: t.howIKnow,
			viewEvidence: t.viewEvidence,
			genericError: t.genericError,
			// Response-Composition Card Semantics round (2026-09-02): for
			// the new priority_issue/action_plan card types.
			whyFirst: t.whyFirst,
			resolvedWhen: t.resolvedWhen
		};
	}
	var HISTORY_MAX = 20;
	var reduceMotion = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

	// Production Readiness Closure round (2026-07-30), Workstream F: fire-
	// and-forget usage telemetry -- event/category pairs are validated
	// server-side against a fixed allowlist (AICC_Reco::
	// USAGE_EVENT_CATEGORIES); this function never sends free text, never
	// awaits its own result, and never throws into the caller, so a
	// blocked/failed telemetry request can never break Reco itself.
	function trackUsage( event, category ) {
		try {
			var body = new window.URLSearchParams();
			body.set( 'action', 'aicc_reco_usage' );
			body.set( 'nonce', cfg.nonce );
			body.set( 'event', event );
			body.set( 'category', category );
			window.fetch( cfg.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body.toString()
			} ).catch( function () { /* telemetry failure is silent by design */ } );
		} catch ( e ) { /* never let a telemetry call throw into a real interaction handler */ }
	}

	function deviceClass() {
		return ( window.matchMedia && window.matchMedia( '(max-width: 600px)' ).matches ) ? 'mobile' : 'desktop';
	}

	var root, launcher, panel, closeBtn, messagesEl, formEl, inputEl, liveRegion, promptsEl;
	var history = [];
	var isOpen = false;
	var isSending = false;
	// Stage 1B-R2L Ask Reco final closure (AR5 accessibility review finding,
	// IMPORTANT): closePanel() used to always return focus to the fixed
	// launcher button, even when the panel had been opened from a different
	// entry point (a Signal Card trigger elsewhere on the page). That silently
	// teleported a keyboard/screen-reader user's focus away from the context
	// they were just working in. Track the actual element that triggered the
	// open, and return focus there on close -- falling back to the launcher
	// only if that element is no longer in the DOM (e.g. the Signal Card was
	// re-rendered while the panel was open).
	var lastFocusedTrigger = null;

	// ─── Escaping helpers (same convention as assets/js/widget.js) ─────────
	// Carry-over hardening (round 4, 2026-07-30): /^\//.test(value) alone
	// also matches protocol-relative URLs ("//evil.example.com"), since
	// those start with a single leading slash too, before the browser
	// expands them using the CURRENT page's protocol -- a real open-
	// redirect-style bypass, not a theoretical one (every response.cta.url
	// in this file's schema is meant to be either a full https:// URL this
	// plugin itself constructed via admin_url(), or a same-page "#anchor"
	// path; a bare "//" is neither). Rejected explicitly, before the
	// existing accept-checks run.
	function safeUrl( url ) {
		var value = String( url || '' ).trim();
		if ( '' === value ) return '';
		// Red-team finding (2026-07-30): WHATWG-compliant browsers treat a
		// backslash exactly like a forward slash while detecting a
		// protocol-relative authority, so "/\evil.com", "\/evil.com", and
		// "\\evil.com" all resolve to the same bypass as "//evil.com" even
		// though none of them match /^\/\//  literally. Not currently
		// reachable from this file's own schema (every cta.url this file
		// ever receives is a literal server-built string), but defense-in-
		// depth belongs in the guard itself, not in "nothing calls it
		// unsafely today." Normalizing backslashes to slashes before the
		// double-slash check closes all 3 variants with the one rule.
		if ( /^\/\//.test( value.replace( /\\/g, '/' ) ) ) return '';
		if ( /^https?:\/\//i.test( value ) || /^\//.test( value ) ) return value;
		return '';
	}

	function el( tag, className, text ) {
		var e = document.createElement( tag );
		if ( className ) e.className = className;
		if ( undefined !== text && null !== text ) e.textContent = text;
		return e;
	}

	// Owner feedback (2026-07-30, real screenshot): some assistant messages
	// rendered a blank/empty avatar. Root cause was two-fold: (1) the
	// 'neutral' state had no image at all by CSS design (only 3 real
	// illustrations exist -- see docs/reco-conversational-system.md -- so
	// 'neutral' rendered background-image: none, an empty circle), and (2)
	// CSS background-image has no built-in error handling at all if a
	// request for a real state image ever fails. This exact same static
	// SVG markup is the plugin's own existing logomark (identical to the
	// one rendered server-side in class-aicc-settings.php's page header --
	// same brand mark, not a new asset) -- used here as a zero-network-
	// dependency, cannot-404 guaranteed fallback. It is a fixed, developer-
	// authored string (never built from user/server data), so setting it
	// via innerHTML carries no injection risk.
	var LOGOMARK_SVG = '<svg viewBox="0 0 32 32" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">'
		+ '<defs><linearGradient id="aicc-reco-avatar-grad" x1="0" y1="0" x2="32" y2="32" gradientUnits="userSpaceOnUse">'
		+ '<stop stop-color="#2563eb"/><stop offset="1" stop-color="#10b981"/></linearGradient></defs>'
		+ '<rect width="32" height="32" rx="10" fill="url(#aicc-reco-avatar-grad)"/>'
		+ '<rect x="14" y="4.5" width="4" height="3" rx="1.5" fill="#ffffff" opacity="0.9"/>'
		+ '<rect x="6.5" y="9" width="19" height="15" rx="5" fill="#ffffff" opacity="0.95"/>'
		+ '<circle cx="12.5" cy="15" r="1.7" fill="#0b1220"/><circle cx="19.5" cy="15" r="1.7" fill="#0b1220"/>'
		+ '<path d="M12.5 18.8 Q16 21.4 19.5 18.8" stroke="#0b1220" stroke-width="1.6" stroke-linecap="round" fill="none"/>'
		+ '</svg>';

	// Owner feedback (2026-07-30): "Do NOT use the generic site/product
	// icon as Reco's face in the chat UI except as a purely technical
	// fallback if absolutely necessary - and even then, prefer a real
	// Reco-based fallback." All 3 defined states (neutral/concerned/
	// celebrate) now point at real, face-cropped stills of the actual
	// Reco character. The fallback chain below is ordered exactly per
	// that instruction: (1) the state's own real face, (2) if that fails
	// to load, the real NEUTRAL face (still genuinely Reco, just not the
	// specific expression), (3) only if even that fails, the generic
	// brand logomark as the last-resort technical fallback.
	function createAvatar( state ) {
		var wrap = el( 'div', 'aicc-reco-avatar aicc-reco-avatar--' + state );
		wrap.setAttribute( 'aria-hidden', 'true' );
		var neutralUrl = cfg.images && cfg.images.neutral;
		var imageUrl = ( cfg.images && cfg.images[ state ] ) || neutralUrl;

		if ( ! imageUrl ) {
			// No real Reco asset configured at all -- only reachable if
			// enqueue_reco_assets() itself failed to localize `images`.
			wrap.innerHTML = LOGOMARK_SVG;
			wrap.classList.add( 'aicc-reco-avatar--fallback' );
			return wrap;
		}

		// Critical-review finding (2026-07-30, prior round): loading
		// img.src with only an onerror handler left a real, if transient,
		// blank window on a slow connection. The neutral face is
		// rendered as an <img> FIRST (browsers serve it from cache
		// instantly after the first paint on the page, since it's
		// preloaded -- see enqueue_reco_assets()) and swapped for the
		// state-specific face only once that second image has actually,
		// successfully finished loading.
		var placeholder = document.createElement( 'img' );
		placeholder.className = 'aicc-reco-avatar__img';
		placeholder.alt = '';
		placeholder.src = neutralUrl || imageUrl;
		wrap.appendChild( placeholder );

		if ( imageUrl !== neutralUrl ) {
			var img = document.createElement( 'img' );
			img.className = 'aicc-reco-avatar__img';
			img.alt = '';
			img.style.display = 'none';
			img.onload = function () {
				wrap.innerHTML = '';
				img.style.display = '';
				wrap.appendChild( img );
			};
			img.onerror = function () {
				// Real neutral Reco face (the placeholder above) simply
				// stays in place -- still genuinely Reco, per the owner's
				// explicit fallback preference, never the generic mark.
			};
			img.src = imageUrl;
		}

		// Absolute last resort: even the neutral face itself failed to
		// load (e.g. the whole images/ directory is unreachable).
		placeholder.onerror = function () {
			wrap.innerHTML = LOGOMARK_SVG;
			wrap.classList.add( 'aicc-reco-avatar--fallback' );
		};

		return wrap;
	}

	// ─── Session history (client-side only, per §18 of this round's spec) ──
	// Keyed to the current WP user id so a different login in the same
	// browser tab never sees a prior user's transcript (independent
	// security-review finding, 2026-07-30) - sessionStorage itself already
	// clears when the tab/browser closes, no server-side storage at all.
	function loadHistory() {
		try {
			var raw = window.sessionStorage.getItem( HISTORY_KEY );
			var parsed = raw ? JSON.parse( raw ) : [];
			return Array.isArray( parsed ) ? parsed : [];
		} catch ( e ) {
			return [];
		}
	}

	function saveHistory() {
		try {
			var bounded = history.slice( -HISTORY_MAX );
			window.sessionStorage.setItem( HISTORY_KEY, JSON.stringify( bounded ) );
		} catch ( e ) { /* sessionStorage unavailable (private mode, quota) -- fail silently, history stays in-memory only for this page view */ }
	}

	function messageCountBucket( count ) {
		if ( count <= 1 ) return 'bucket_1';
		if ( count <= 3 ) return 'bucket_2_3';
		if ( count <= 9 ) return 'bucket_4_9';
		return 'bucket_10_plus';
	}

	function clearHistory() {
		trackUsage( 'reco_session_reset', messageCountBucket( history.length ) );
		history = [];
		try { window.sessionStorage.removeItem( HISTORY_KEY ); } catch ( e ) {}
		messagesEl.textContent = '';
		renderWelcome();
	}

	// ─── Rendering ───────────────────────────────────────────────────────
	function renderWelcome() {
		var wrap = el( 'div', 'aicc-reco-msg aicc-reco-msg--reco aicc-reco-msg--welcome' );
		var avatar = createAvatar( 'neutral' );
		var body = el( 'div', 'aicc-reco-msg__body' );
		body.appendChild( el( 'p', 'aicc-reco-msg__text', t.welcome || 'Choose a question below to check your store status, Widget, or recommendations.' ) );
		wrap.appendChild( avatar );
		wrap.appendChild( body );
		messagesEl.appendChild( wrap );
		renderPrompts( t.starterPrompts || [], true );
	}

	// isStarter distinguishes the welcome-screen starter chips (tracked as
	// starter_1/2/3 by position, a bounded, non-identifying category -- not
	// the prompt's own text) from a response's suggested_followups chips
	// (tracked simply as 'followup', regardless of which specific follow-up
	// was shown, since follow-up text varies per response and is not part
	// of the fixed telemetry category enum).
	//
	// Conversation-experience round (2026-07-31): non-starter chips are
	// always exactly 3, positioned DEEPEN/ACT/PIVOT (see class-aicc-
	// reco.php's build_followups() and docs/reco-conversation-experience-
	// rfc.md §6) -- tracked by position via 'reco_chip_selected' alongside
	// the existing 'reco_prompt_selected' event. A small, fixed "pivot
	// rotation" swaps the 3rd chip if the newly-received set is byte-
	// identical to the immediately preceding one (asking the same question
	// twice in a row would otherwise show the same 3 chips twice) --
	// disclosed client-side mitigation, not full conversational memory.
	//
	// Ask Reco Metric Picker round (2026-08-29), independent-review finding:
	// this comparison used to be chip-text-only. response_metric_detail()
	// deliberately returns the SAME 3 generic suggested_followups for every
	// metric (nothing wrong with that -- they're valid next actions
	// regardless of which metric was just explained), which meant
	// explaining metric A then metric B looked, to THIS heuristic, exactly
	// like asking the same question twice -- incorrectly swapping a real
	// chip on roughly every other metric picked in an explore-several-
	// metrics session. renderPrompts()'s optional contextKey argument
	// (its caller passes response.title, which for a metric-detail response
	// IS the metric's own distinct label) is now folded into this same
	// comparison, so the swap only fires when the underlying answer is
	// ALSO unchanged -- a real repeat, not a coincidental chip-text match.
	var lastChipSet = null;
	// Localization-closure round (2026-08-01): sourced from the localized
	// `t.pivotRotation` (real translated strings), never a hardcoded
	// English fallback array -- an untranslated English fallback here would
	// itself be exactly the "mixed-language fragment" bug this round exists
	// to fix, so this deliberately has NO literal-English `||` fallback
	// (unlike other `t.x || 'English'` spots in this file where the
	// English fallback is the intentional default language).
	var PIVOT_ROTATION = t.pivotRotation || [];
	var pivotRotationIndex = 0;

	function renderPrompts( prompts, isStarter, contextKey ) {
		promptsEl.textContent = '';
		if ( ! prompts || ! prompts.length ) {
			promptsEl.hidden = true;
			return;
		}

		if ( ! isStarter ) {
			var serialized = ( contextKey || '' ) + '' + prompts.join( '' );
			if ( lastChipSet === serialized && prompts.length > 2 ) {
				var candidate;
				var attempts = 0;
				do {
					candidate = PIVOT_ROTATION[ pivotRotationIndex % PIVOT_ROTATION.length ];
					pivotRotationIndex++;
					attempts++;
				} while ( prompts.indexOf( candidate ) !== -1 && attempts < PIVOT_ROTATION.length );
				prompts = prompts.slice( 0, prompts.length - 1 ).concat( [ candidate ] );
			}
			lastChipSet = prompts.join( '' );
		}

		promptsEl.hidden = false;
		var chipRoles = [ 'deepen', 'act', 'pivot' ];
		prompts.forEach( function ( p, idx ) {
			var btn = el( 'button', 'aicc-reco-prompt', p );
			btn.type = 'button';
			btn.addEventListener( 'click', function () {
				trackUsage( 'reco_prompt_selected', isStarter ? ( 'starter_' + Math.min( idx + 1, 3 ) ) : 'followup' );
				if ( ! isStarter && chipRoles[ idx ] ) {
					trackUsage( 'reco_chip_selected', chipRoles[ idx ] );
				}
				inputEl.value = p;
				submitQuestion();
			} );
			promptsEl.appendChild( btn );
		} );
	}

	function renderUserMessage( question ) {
		var wrap = el( 'div', 'aicc-reco-msg aicc-reco-msg--user' );
		var body = el( 'div', 'aicc-reco-msg__body' );
		body.appendChild( el( 'p', 'aicc-reco-msg__text', question ) );
		wrap.appendChild( body );
		messagesEl.appendChild( wrap );
	}

	function renderLoading() {
		var wrap = el( 'div', 'aicc-reco-msg aicc-reco-msg--reco aicc-reco-msg--loading' );
		wrap.id = 'aicc-reco-loading';
		// Personality review finding: reco-thinking.png depicts a COMPLETED
		// insight (a "Recommended" card already in hand), not in-progress
		// work -- using it for a loading spinner would visually claim an
		// answer exists before one does. The neutral logomark (with a
		// subtle CSS pulse, see .aicc-reco-msg--loading in reco.css) is the
		// honest "analyzing" treatment.
		var avatar = el( 'div', 'aicc-reco-avatar aicc-reco-avatar--neutral' );
		avatar.setAttribute( 'aria-hidden', 'true' );
		var body = el( 'div', 'aicc-reco-msg__body' );
		body.appendChild( el( 'p', 'aicc-reco-msg__text', t.thinking || 'One moment…' ) );
		wrap.appendChild( avatar );
		wrap.appendChild( body );
		messagesEl.appendChild( wrap );
		scrollToBottom();
	}

	function removeLoading() {
		var loadingEl = document.getElementById( 'aicc-reco-loading' );
		if ( loadingEl ) loadingEl.parentNode.removeChild( loadingEl );
	}

	// AR5 fix support: word form of a status-dot tone, for the decorative
	// dot's title attribute (see renderCard()'s 'status' branch below). Not
	// run through wp.i18n -- it only ever reaches a mouse-hover tooltip, and
	// row.label/row.value (the real localized strings) are what assistive
	// tech and sighted users actually read.
	function statusToneLabel( tone ) {
		if ( 'done' === tone ) return 'Done';
		if ( 'warning' === tone ) return 'Attention needed';
		return 'Pending';
	}

	// Response-Composition Card Semantics round (2026-09-02): a single
	// {label,value,tone} status row -- the exact same dot/label/value
	// markup the 'status' card type's own rows already use (extracted
	// here so recommended_action/priority_issue can show ONE genuinely
	// relevant row without duplicating this markup a second time).
	function renderStatusRow( row ) {
		var rowEl = el( 'div', 'aicc-reco-card__status-row' );
		var dot = el( 'span', 'aicc-reco-card__status-dot aicc-reco-card__status-dot--' + ( row.tone || 'pending' ), null );
		dot.setAttribute( 'aria-hidden', 'true' );
		dot.title = statusToneLabel( row.tone );
		rowEl.appendChild( dot );
		rowEl.appendChild( el( 'span', 'aicc-reco-card__status-label', row.label ) );
		rowEl.appendChild( el( 'span', 'aicc-reco-card__status-value', row.value ) );
		return rowEl;
	}

	// Round 3 (2026-07-30), owner feedback: "the chat needs richer
	// capabilities... display information in richer ways." Three card
	// types, each populated ONLY from real fields the PHP side already
	// computed (class-aicc-reco.php) -- never fabricated here. Returns
	// null for an unrecognized/missing card so callers can skip cleanly.
	function renderCard( card, labels ) {
		if ( ! card || ! card.type ) return null;
		// See snapshotCardLabels()'s own comment above -- `labels` is a
		// specific history turn's frozen label snapshot when replaying,
		// or omitted (falling back to the live `t`) when rendering a
		// genuinely new response.
		labels = labels || t;

		if ( 'insight' === card.type ) {
			// Restructured (conversation-experience round, 2026-07-31) to fix
			// the confirmed "Why linked" whitespace defect: the two product
			// names are now separate, distinct elements (never concatenated
			// into one prose sentence), stacked in a single column rather
			// than forced into a flex row whose label/value pair may not
			// fill the available width. See docs/reco-conversation-
			// experience-rfc.md §2 for the root-cause trace.
			var wrap = el( 'div', 'aicc-reco-card aicc-reco-card--insight' );
			wrap.appendChild( el( 'div', 'aicc-reco-card__eyebrow', card.eyebrow || '' ) );
			if ( card.intro ) {
				wrap.appendChild( el( 'p', 'aicc-reco-card__summary', card.intro ) );
			}
			var pair = el( 'div', 'aicc-reco-card__pair' );
			pair.appendChild( el( 'div', 'aicc-reco-card__product-name', card.anchor_name || '' ) );
			if ( card.relation_label ) {
				pair.appendChild( el( 'div', 'aicc-reco-card__relation-label', card.relation_label ) );
			}
			pair.appendChild( el( 'div', 'aicc-reco-card__product-name', card.partner_name || '' ) );
			wrap.appendChild( pair );
			if ( card.relation_basis ) {
				wrap.appendChild( el( 'p', 'aicc-reco-card__relation-basis', card.relation_basis ) );
			}
			if ( card.trust_tag ) {
				wrap.appendChild( renderTrustTag( card.trust_tag ) );
			}
			if ( card.why_it_matters ) {
				var whyBlock = el( 'div', 'aicc-reco-card__block' );
				whyBlock.appendChild( el( 'span', 'aicc-reco-card__block-label', labels.whyItMatters || 'Why it matters' ) );
				whyBlock.appendChild( el( 'p', 'aicc-reco-card__block-text', card.why_it_matters ) );
				wrap.appendChild( whyBlock );
			}
			if ( card.next_action ) {
				var nextBlock = el( 'div', 'aicc-reco-card__block' );
				nextBlock.appendChild( el( 'span', 'aicc-reco-card__block-label', labels.nextAction || 'Next action' ) );
				nextBlock.appendChild( el( 'p', 'aicc-reco-card__block-text', card.next_action ) );
				wrap.appendChild( nextBlock );
			}
			if ( card.caveat ) {
				wrap.appendChild( el( 'p', 'aicc-reco-card__caveat', card.caveat ) );
			}
			return wrap;
		}

		if ( 'status' === card.type && card.rows && card.rows.length ) {
			var statusWrap = el( 'div', 'aicc-reco-card aicc-reco-card--status' );
			card.rows.forEach( function ( row ) {
				statusWrap.appendChild( renderStatusRow( row ) );
			} );
			// Carry-over hardening (round 4, 2026-07-30): distinguishes this
			// checklist from the Dashboard Hero's separately-computed Store
			// Health percentage, so the two are never read as contradicting
			// each other without explanation (see AICC_Reco::
			// build_status_card() in class-aicc-reco.php for the full
			// rationale).
			if ( card.note ) {
				statusWrap.appendChild( el( 'p', 'aicc-reco-card__caveat', card.note ) );
			}
			return statusWrap;
		}

		// Response-Composition Card Semantics round (2026-09-02): next_best_
		// action's OWN dedicated card -- one concrete action, one real
		// reason, and optionally the single real status row that reason is
		// grounded in. Deliberately never the full aicc-reco-card--status
		// checklist (see AICC_Reco::build_recommended_action_card()'s own
		// docblock for the operator-reported root cause this closes).
		if ( 'recommended_action' === card.type ) {
			var raWrap = el( 'div', 'aicc-reco-card aicc-reco-card--recommended-action' );
			if ( card.action ) {
				raWrap.appendChild( el( 'p', 'aicc-reco-card__summary', card.action ) );
			}
			if ( card.why ) {
				var raWhyBlock = el( 'div', 'aicc-reco-card__block' );
				raWhyBlock.appendChild( el( 'span', 'aicc-reco-card__block-label', labels.whyItMatters || 'Why it matters' ) );
				raWhyBlock.appendChild( el( 'p', 'aicc-reco-card__block-text', card.why ) );
				raWrap.appendChild( raWhyBlock );
			}
			if ( card.supporting_status ) {
				raWrap.appendChild( renderStatusRow( card.supporting_status ) );
			}
			return raWrap;
		}

		// needs_attention_first's OWN dedicated card -- a single priority-
		// ranked issue, its one relevant real status row, why it outranks
		// anything else currently known, and the concrete next step.
		if ( 'priority_issue' === card.type ) {
			var piWrap = el( 'div', 'aicc-reco-card aicc-reco-card--priority-issue' );
			if ( card.issue ) {
				piWrap.appendChild( el( 'p', 'aicc-reco-card__summary', card.issue ) );
			}
			if ( card.status_row ) {
				piWrap.appendChild( renderStatusRow( card.status_row ) );
			}
			if ( card.why_first ) {
				var piWhyBlock = el( 'div', 'aicc-reco-card__block' );
				piWhyBlock.appendChild( el( 'span', 'aicc-reco-card__block-label', labels.whyFirst || 'Why this comes first' ) );
				piWhyBlock.appendChild( el( 'p', 'aicc-reco-card__block-text', card.why_first ) );
				piWrap.appendChild( piWhyBlock );
			}
			if ( card.next_step ) {
				var piNextBlock = el( 'div', 'aicc-reco-card__block' );
				piNextBlock.appendChild( el( 'span', 'aicc-reco-card__block-label', labels.nextAction || 'Next action' ) );
				piNextBlock.appendChild( el( 'p', 'aicc-reco-card__block-text', card.next_step ) );
				piWrap.appendChild( piNextBlock );
			}
			return piWrap;
		}

		// what_should_i_do's OWN dedicated card -- concrete step(s), plus
		// (when a real one exists) how the merchant will know the issue is
		// actually resolved. Deliberately never the full status checklist --
		// the operator's own contract singles this intent out as the one
		// where a generic diagnostic card is LEAST appropriate.
		if ( 'action_plan' === card.type && card.steps && card.steps.length ) {
			var apWrap = el( 'div', 'aicc-reco-card aicc-reco-card--action-plan' );
			var stepsList = document.createElement( card.steps.length > 1 ? 'ol' : 'ul' );
			stepsList.className = 'aicc-reco-card__action-plan-steps';
			card.steps.forEach( function ( step ) {
				stepsList.appendChild( el( 'li', null, step ) );
			} );
			apWrap.appendChild( stepsList );
			if ( card.resolution_check ) {
				var resBlock = el( 'div', 'aicc-reco-card__block' );
				resBlock.appendChild( el( 'span', 'aicc-reco-card__block-label', labels.resolvedWhen || "How you'll know it's resolved" ) );
				resBlock.appendChild( el( 'p', 'aicc-reco-card__block-text', card.resolution_check ) );
				apWrap.appendChild( resBlock );
			}
			return apWrap;
		}

		if ( 'checklist' === card.type && card.steps && card.steps.length ) {
			var checklistWrap = el( 'div', 'aicc-reco-card aicc-reco-card--checklist' );
			card.steps.forEach( function ( step ) {
				var stepEl = el( 'div', 'aicc-reco-card__checklist-row' + ( step.done ? ' aicc-reco-card__checklist-row--done' : '' ) );
				stepEl.appendChild( el( 'span', 'aicc-reco-card__checklist-mark', step.done ? '✓' : '' ) );
				var stepText = el( 'div', 'aicc-reco-card__checklist-text' );
				stepText.appendChild( el( 'span', 'aicc-reco-card__checklist-label', step.label ) );
				if ( step.hint && ! step.done ) {
					stepText.appendChild( el( 'span', 'aicc-reco-card__checklist-hint', step.hint ) );
				}
				stepEl.appendChild( stepText );
				checklistWrap.appendChild( stepEl );
			} );
			return checklistWrap;
		}

		// Round 4 (2026-07-30): Diagnostic Card -- situation / evidence /
		// likely_reason / next_step, for "why is this not working"
		// questions (currently only why_no_recommendations). Every field
		// is real text the PHP side already composed from real signals;
		// nothing here is computed or formatted client-side.
		if ( 'diagnostic' === card.type ) {
			var diagWrap = el( 'div', 'aicc-reco-card aicc-reco-card--diagnostic' );
			if ( card.situation ) {
				diagWrap.appendChild( el( 'p', 'aicc-reco-card__summary', card.situation ) );
			}
			if ( card.evidence && card.evidence.length ) {
				var evList = document.createElement( 'ul' );
				evList.className = 'aicc-reco-card__evidence-list';
				card.evidence.forEach( function ( item ) {
					evList.appendChild( el( 'li', null, item ) );
				} );
				diagWrap.appendChild( evList );
			}
			if ( card.likely_reason ) {
				var reasonBlock = el( 'div', 'aicc-reco-card__block' );
				reasonBlock.appendChild( el( 'span', 'aicc-reco-card__block-label', labels.likelyReason || 'Most likely reason' ) );
				reasonBlock.appendChild( el( 'p', 'aicc-reco-card__block-text', card.likely_reason ) );
				diagWrap.appendChild( reasonBlock );
			}
			if ( card.next_step ) {
				var nextStepBlock = el( 'div', 'aicc-reco-card__block' );
				nextStepBlock.appendChild( el( 'span', 'aicc-reco-card__block-label', labels.nextAction || 'Next action' ) );
				nextStepBlock.appendChild( el( 'p', 'aicc-reco-card__block-text', card.next_step ) );
				diagWrap.appendChild( nextStepBlock );
			}
			return diagWrap;
		}

		// Round 4 (2026-07-30): Performance Funnel Card -- 3 bounded, real
		// stages only (impressions -> clicks -> attributed orders). Never
		// computes or infers a rate/percentage that the Backend did not
		// itself provide.
		if ( 'funnel' === card.type && card.stages && card.stages.length ) {
			var funnelWrap = el( 'div', 'aicc-reco-card aicc-reco-card--funnel' );
			var stagesRow = el( 'div', 'aicc-reco-card__funnel-stages' );
			card.stages.forEach( function ( stage, idx ) {
				var stageEl = el( 'div', 'aicc-reco-card__funnel-stage' );
				stageEl.appendChild( el( 'span', 'aicc-reco-card__funnel-value', String( stage.value ) ) );
				stageEl.appendChild( el( 'span', 'aicc-reco-card__funnel-label', stage.label ) );
				stagesRow.appendChild( stageEl );
				if ( idx < card.stages.length - 1 ) {
					var arrow = el( 'span', 'aicc-reco-card__funnel-arrow', '→' );
					arrow.setAttribute( 'aria-hidden', 'true' );
					stagesRow.appendChild( arrow );
				}
			} );
			funnelWrap.appendChild( stagesRow );
			if ( card.interpretation ) {
				funnelWrap.appendChild( el( 'p', 'aicc-reco-card__summary', card.interpretation ) );
			}
			if ( card.next_step ) {
				var funnelNextBlock = el( 'div', 'aicc-reco-card__block' );
				funnelNextBlock.appendChild( el( 'span', 'aicc-reco-card__block-label', labels.nextAction || 'Next action' ) );
				funnelNextBlock.appendChild( el( 'p', 'aicc-reco-card__block-text', card.next_step ) );
				funnelWrap.appendChild( funnelNextBlock );
			}
			if ( card.caveat ) {
				funnelWrap.appendChild( el( 'p', 'aicc-reco-card__caveat', card.caveat ) );
			}
			return funnelWrap;
		}

		// Round 4 (2026-07-30): Metric Explanation Card -- purely
		// definitional, no live numbers rendered here.
		// Ask Reco Metric Picker round (2026-08-29): now also carries
		// card.current_value -- a fully-composed, already-localized,
		// already-formatted sentence class-aicc-reco.php computed from the
		// SAME canonical resolver the Dashboard's own KPI cards use
		// (AICC_Settings::resolve_metric_display()/
		// resolve_catalog_maturity_display()), e.g. "Your current AI
		// Revenue Share is 5.7%." Rendered in its own distinct, bolder
		// paragraph so the merchant's actual number reads as the
		// headline, not folded into the plain-language definition above it.
		if ( 'metric' === card.type ) {
			var metricWrap = el( 'div', 'aicc-reco-card aicc-reco-card--metric' );
			if ( card.name ) {
				metricWrap.appendChild( el( 'div', 'aicc-reco-card__eyebrow', card.name ) );
			}
			if ( card.meaning ) {
				metricWrap.appendChild( el( 'p', 'aicc-reco-card__block-text', card.meaning ) );
			}
			if ( card.current_value ) {
				metricWrap.appendChild( el( 'p', 'aicc-reco-card__current-value', card.current_value ) );
			}
			if ( card.interpretation ) {
				var interpBlock = el( 'div', 'aicc-reco-card__block' );
				interpBlock.appendChild( el( 'span', 'aicc-reco-card__block-label', labels.whyItMatters || 'Why it matters' ) );
				interpBlock.appendChild( el( 'p', 'aicc-reco-card__block-text', card.interpretation ) );
				metricWrap.appendChild( interpBlock );
			}
			if ( card.limitation ) {
				metricWrap.appendChild( el( 'p', 'aicc-reco-card__caveat', card.limitation ) );
			}
			return metricWrap;
		}

		// Ask Reco Metric Picker round (2026-08-29): Step 1 of the guided
		// "Explain a metric" flow -- a real, clickable list of every metric
		// in AICC_Settings::metric_registry(), grouped by Dashboard section.
		// Deliberately reuses the EXACT same chip mechanism/CSS classes as
		// the 'capability' card above (aicc-reco-card__capability-group /
		// -examples / aicc-reco-prompt--capability) -- this round's own spec
		// explicitly calls for reusing "the same safe interactive Ask Reco
		// action/chip mechanism used elsewhere," not a new one. The only
		// behavioral difference from a capability-card example: this click
		// handler passes the option's stable, non-merchant-visible `key`
		// through to submitQuestion() as metricKey, so the server resolves
		// the exact selected metric deterministically rather than re-
		// parsing the visible label text.
		if ( 'metric_picker' === card.type && card.groups && card.groups.length ) {
			var pickerWrap = el( 'div', 'aicc-reco-card aicc-reco-card--capability' );
			card.groups.forEach( function ( group ) {
				var groupBlock = el( 'div', 'aicc-reco-card__capability-group' );
				if ( group.label ) {
					groupBlock.appendChild( el( 'span', 'aicc-reco-card__block-label', group.label ) );
				}
				var optionRow = el( 'div', 'aicc-reco-card__capability-examples' );
				( group.options || [] ).forEach( function ( option ) {
					var optBtn = el( 'button', 'aicc-reco-prompt aicc-reco-prompt--capability', option.label );
					optBtn.type = 'button';
					optBtn.addEventListener( 'click', function () {
						// Independent-review finding: this used to fire a
						// brand-new 'reco_metric_picker_selected' event that
						// was never added to AICC_Reco::USAGE_EVENT_CATEGORIES
						// -- ajax_track_usage() silently discards any event
						// not in that whitelist, so every one of these was
						// recorded nowhere. Reuses the EXACT existing
						// 'reco_prompt_selected'/'followup' event the
						// capability-card's own, structurally identical
						// example-chip click handler already fires (see the
						// 'capability' card.type branch above) -- a metric-
						// picker option IS a followup-style chip selection,
						// not a new telemetry category.
						trackUsage( 'reco_prompt_selected', 'followup' );
						inputEl.value = option.label;
						submitQuestion( option.key );
					} );
					optionRow.appendChild( optBtn );
				} );
				groupBlock.appendChild( optionRow );
				pickerWrap.appendChild( groupBlock );
			} );
			return pickerWrap;
		}

		// Conversation-experience round (2026-07-31): 4 new response
		// component types (§7 of the RFC), each populated only from real
		// fields class-aicc-reco.php already computed.

		if ( 'recommendation' === card.type ) {
			var recWrap = el( 'div', 'aicc-reco-card aicc-reco-card--recommendation' );
			if ( card.headline ) {
				recWrap.appendChild( el( 'p', 'aicc-reco-card__summary', card.headline ) );
			}
			if ( card.detail ) {
				recWrap.appendChild( el( 'p', 'aicc-reco-card__block-text', card.detail ) );
			}
			if ( card.recommended_action ) {
				var actionBlock = el( 'div', 'aicc-reco-card__block' );
				actionBlock.appendChild( el( 'span', 'aicc-reco-card__block-label', labels.recommendedAction || 'Recommended action' ) );
				actionBlock.appendChild( el( 'p', 'aicc-reco-card__block-text', card.recommended_action ) );
				recWrap.appendChild( actionBlock );
			}
			if ( card.trust_tag ) {
				recWrap.appendChild( renderTrustTag( card.trust_tag ) );
			}
			if ( card.secondary_note ) {
				recWrap.appendChild( el( 'p', 'aicc-reco-card__caveat', card.secondary_note ) );
			}
			return recWrap;
		}

		if ( 'comparison' === card.type ) {
			var cmpWrap = el( 'div', 'aicc-reco-card aicc-reco-card--comparison' );
			var cols = el( 'div', 'aicc-reco-card__comparison-cols' );
			[ [ card.left_label, card.left_items ], [ card.right_label, card.right_items ] ].forEach( function ( pairData ) {
				var col = el( 'div', 'aicc-reco-card__comparison-col' );
				col.appendChild( el( 'span', 'aicc-reco-card__block-label', pairData[ 0 ] || '' ) );
				var list = document.createElement( 'ul' );
				list.className = 'aicc-reco-card__comparison-list';
				( pairData[ 1 ] || [] ).forEach( function ( item ) {
					list.appendChild( el( 'li', null, item ) );
				} );
				if ( ! ( pairData[ 1 ] || [] ).length ) {
					list.appendChild( el( 'li', 'aicc-reco-card__comparison-empty', '-' ) );
				}
				col.appendChild( list );
				cols.appendChild( col );
			} );
			cmpWrap.appendChild( cols );
			if ( card.note ) {
				cmpWrap.appendChild( el( 'p', 'aicc-reco-card__caveat', card.note ) );
			}
			return cmpWrap;
		}

		if ( 'confidence' === card.type ) {
			var confWrap = el( 'div', 'aicc-reco-card aicc-reco-card--confidence' );
			confWrap.appendChild( renderTrustTag( card.category_label || '' ) );
			if ( card.basis ) {
				confWrap.appendChild( el( 'p', 'aicc-reco-card__block-text', card.basis ) );
			}
			if ( card.explanation ) {
				confWrap.appendChild( el( 'p', 'aicc-reco-card__caveat', card.explanation ) );
			}
			return confWrap;
		}

		if ( 'limited_data' === card.type ) {
			var limWrap = el( 'div', 'aicc-reco-card aicc-reco-card--limited-data' );
			if ( card.checked ) {
				var checkedBlock = el( 'div', 'aicc-reco-card__block' );
				checkedBlock.appendChild( el( 'span', 'aicc-reco-card__block-label', labels.whatIChecked || 'What I checked' ) );
				checkedBlock.appendChild( el( 'p', 'aicc-reco-card__block-text', card.checked ) );
				limWrap.appendChild( checkedBlock );
			}
			if ( card.missing ) {
				var missingBlock = el( 'div', 'aicc-reco-card__block' );
				missingBlock.appendChild( el( 'span', 'aicc-reco-card__block-label', labels.whatsMissing || "What's missing" ) );
				missingBlock.appendChild( el( 'p', 'aicc-reco-card__block-text', card.missing ) );
				limWrap.appendChild( missingBlock );
			}
			if ( card.meanwhile ) {
				limWrap.appendChild( el( 'p', 'aicc-reco-card__caveat', card.meanwhile ) );
			}
			return limWrap;
		}

		if ( 'technical_failure' === card.type ) {
			var failWrap = el( 'div', 'aicc-reco-card aicc-reco-card--technical-failure' );
			if ( card.what_failed ) {
				failWrap.appendChild( el( 'p', 'aicc-reco-card__summary', card.what_failed ) );
			}
			if ( card.reassurance ) {
				failWrap.appendChild( el( 'p', 'aicc-reco-card__block-text', card.reassurance ) );
			}
			return failWrap;
		}

		if ( 'capability' === card.type && card.categories && card.categories.length ) {
			var capWrap = el( 'div', 'aicc-reco-card aicc-reco-card--capability' );
			card.categories.forEach( function ( cat ) {
				var catBlock = el( 'div', 'aicc-reco-card__capability-group' );
				catBlock.appendChild( el( 'span', 'aicc-reco-card__block-label', cat.label || '' ) );
				var exampleRow = el( 'div', 'aicc-reco-card__capability-examples' );
				( cat.examples || [] ).forEach( function ( example ) {
					var exBtn = el( 'button', 'aicc-reco-prompt aicc-reco-prompt--capability', example );
					exBtn.type = 'button';
					exBtn.addEventListener( 'click', function () {
						trackUsage( 'reco_prompt_selected', 'followup' );
						inputEl.value = example;
						submitQuestion();
					} );
					exampleRow.appendChild( exBtn );
				} );
				catBlock.appendChild( exampleRow );
				capWrap.appendChild( catBlock );
			} );
			return capWrap;
		}

		// RFC's original PR3 (Trend Intelligence, 2026-08-06): a real,
		// structured market-trend result. Deliberately reuses 100% EXISTING
		// card CSS classes (eyebrow/summary/block/block-text/relation-basis/
		// caveat, all already styled by reco.css for the cards above) -- no
		// new stylesheet changes needed for this card type at all.
		if ( 'trend_result' === card.type ) {
			var trendWrap = el( 'div', 'aicc-reco-card aicc-reco-card--trend-result' );
			if ( card.subject_label ) {
				trendWrap.appendChild( el( 'div', 'aicc-reco-card__eyebrow', card.subject_label ) );
			}
			var summaryParts = [];
			if ( null !== card.trend_score && undefined !== card.trend_score ) {
				summaryParts.push( String( card.trend_score ) + '/100' );
			}
			if ( card.trajectory_label ) summaryParts.push( card.trajectory_label );
			if ( card.signal_label ) summaryParts.push( card.signal_label );
			if ( summaryParts.length ) {
				trendWrap.appendChild( el( 'p', 'aicc-reco-card__summary', summaryParts.join( ' • ' ) ) );
			}
			( card.evidence_notes || [] ).forEach( function ( note ) {
				trendWrap.appendChild( el( 'p', 'aicc-reco-card__block-text', note ) );
			} );
			if ( card.freshness_label ) {
				trendWrap.appendChild( el( 'p', 'aicc-reco-card__relation-basis', card.freshness_label ) );
			}
			( card.caveats || [] ).forEach( function ( caveat ) {
				trendWrap.appendChild( el( 'p', 'aicc-reco-card__caveat', caveat ) );
			} );
			return trendWrap;
		}

		return null;
	}

	// Compact trust/data-confidence pattern (§8 of docs/reco-conversation-
	// experience-rfc.md) -- a single small pill, never a fabricated
	// confidence percentage, just the real category/basis string the PHP
	// side already composed.
	function renderTrustTag( text ) {
		return el( 'span', 'aicc-reco-trust-tag', text );
	}

	// Owner feedback (2026-07-30), the mobile "View the insight" bug: a
	// same-page anchor CTA (e.g. "#aicc-analytics") scrolled the page
	// behind the still-open chat sheet on mobile, leaving the merchant
	// unsure anything happened. For the one case this round's data
	// genuinely supports fully replacing (the consumption-insight
	// question), the Insight Card above now removes the need to navigate
	// at all. For every other same-page-anchor CTA that still requires a
	// real jump, the chat now closes itself first on mobile so the
	// merchant actually sees the section they just jumped to, instead of
	// it being hidden behind an open sheet.
	// Red-team finding (2026-07-30): exact string equality on the full
	// query string (url.split('#')[0] === location.href.split('#')[0])
	// broke the instant the current URL carried an extra param the CTA
	// URL didn't (e.g. WordPress's own post-save `&settings-updated=true`
	// redirect) -- a routine, common state, not an edge case. On a real
	// mismatch the browser can't do an in-page fragment jump either, so
	// the merchant got a harder disruption (a full page reload) than the
	// original "hidden behind the sheet" bug. Fixed by comparing only
	// pathname + the `page` query param (what actually identifies "this
	// same admin screen" for this plugin), via the real URL API instead
	// of brittle string comparison.
	function isSameAdminPage( url ) {
		try {
			var target  = new URL( url, window.location.href );
			var current = new URL( window.location.href );
			return target.pathname === current.pathname
				&& target.searchParams.get( 'page' ) === current.searchParams.get( 'page' );
		} catch ( e ) {
			return false;
		}
	}

	function wireCtaNavigation( anchorEl, url ) {
		if ( url.indexOf( '#' ) === -1 || ! isSameAdminPage( url ) ) return;
		anchorEl.addEventListener( 'click', function () {
			if ( window.matchMedia && window.matchMedia( '(max-width: 600px)' ).matches && isOpen ) {
				closePanel();
			}
		} );
	}

	function renderRecoResponse( response, announce, labels ) {
		// See snapshotCardLabels()'s own comment above -- omitted (falls
		// back to the live `t`) for a genuinely new response; a specific
		// history turn's frozen snapshot when replaying.
		labels = labels || t;
		var wrap = el( 'div', 'aicc-reco-msg aicc-reco-msg--reco' );
		var state = response.reco_state || 'neutral';
		// This was the exact reported bug: 'neutral' (the most common
		// state -- onboarding, explanations, routine status) previously
		// rendered as a bare div with no image at all. createAvatar() now
		// guarantees a real, on-brand visual for every state.
		var avatar = createAvatar( state );
		var body = el( 'div', 'aicc-reco-msg__body aicc-reco-msg__body--' + ( response.severity || 'info' ) );

		if ( response.title ) {
			body.appendChild( el( 'p', 'aicc-reco-msg__title', response.title ) );
		}
		if ( response.message ) {
			body.appendChild( el( 'p', 'aicc-reco-msg__text', response.message ) );
		}

		var card = renderCard( response.card, labels );
		if ( card ) {
			body.appendChild( card );
		}
		if ( response.card && 'capability' === response.card.type ) {
			trackUsage( 'reco_capability_explorer_opened', 'total' );
		}

		if ( response.evidence && response.evidence.length ) {
			var details = document.createElement( 'details' );
			details.className = 'aicc-reco-evidence';
			var summary = el( 'summary', null, labels.howIKnow || labels.viewEvidence || 'How I know' );
			details.appendChild( summary );
			var list = document.createElement( 'ul' );
			response.evidence.forEach( function ( item ) {
				list.appendChild( el( 'li', null, item ) );
			} );
			details.appendChild( list );
			body.appendChild( details );
		}

		if ( response.cta && response.cta.url ) {
			var url = safeUrl( response.cta.url );
			if ( url ) {
				var ctaBtn = document.createElement( 'a' );
				ctaBtn.className = 'aicc-reco-cta button button-primary';
				ctaBtn.href = url;
				ctaBtn.textContent = response.cta.label || '';
				ctaBtn.addEventListener( 'click', function () { trackUsage( 'reco_primary_cta_clicked', 'total' ); } );
				wireCtaNavigation( ctaBtn, url );
				body.appendChild( ctaBtn );
			}
		}

		// Chat-richness review finding (2026-07-30): the response schema
		// already defined secondary_cta, but no code anywhere rendered
		// it -- a real, already-designed second action slot was dead on
		// the client. Rendered as a lower-emphasis text link, never
		// competing visually with the primary CTA button above it.
		if ( response.secondary_cta && response.secondary_cta.url ) {
			var secUrl = safeUrl( response.secondary_cta.url );
			if ( secUrl ) {
				var secLink = document.createElement( 'a' );
				secLink.className = 'aicc-reco-secondary-cta';
				secLink.href = secUrl;
				secLink.textContent = response.secondary_cta.label || '';
				secLink.addEventListener( 'click', function () { trackUsage( 'reco_secondary_cta_clicked', 'total' ); } );
				wireCtaNavigation( secLink, secUrl );
				body.appendChild( secLink );
			}
		}

		wrap.appendChild( avatar );
		wrap.appendChild( body );
		messagesEl.appendChild( wrap );

		// response.title (e.g. a metric's own label -- "AI Revenue Share" vs
		// "Total Orders") is the extra distinguishing signal that keeps the
		// anti-repetition heuristic from misfiring when two DIFFERENT
		// answers happen to share the same generic follow-up chips -- see
		// renderPrompts()'s own comment above lastChipSet.
		renderPrompts( response.suggested_followups || [], false, response.title || '' );
		scrollToBottom();

		if ( announce && liveRegion ) {
			// Bounded live-region use: one announcement per Reco turn, never
			// per keystroke or per intermediate render (accessibility
			// guidance, this round's own instructions).
			liveRegion.textContent = '';
			window.setTimeout( function () {
				liveRegion.textContent = response.a11y_announcement || response.message || '';
			}, 50 );
		}
	}

	function renderError( message ) {
		var wrap = el( 'div', 'aicc-reco-msg aicc-reco-msg--reco aicc-reco-msg--error' );
		var avatar = createAvatar( 'concerned' );
		var body = el( 'div', 'aicc-reco-msg__body aicc-reco-msg__body--warning' );
		body.appendChild( el( 'p', 'aicc-reco-msg__text', message || t.genericError || 'Something went wrong. Please try again.' ) );
		wrap.appendChild( avatar );
		wrap.appendChild( body );
		messagesEl.appendChild( wrap );
		scrollToBottom();
	}

	function scrollToBottom() {
		messagesEl.scrollTop = messagesEl.scrollHeight;
	}

	function replayHistory() {
		history.forEach( function ( turn ) {
			if ( 'user' === turn.role ) {
				renderUserMessage( turn.question );
			} else if ( turn.response ) {
				// turn.labels is this exact turn's own frozen label
				// snapshot (undefined for a turn saved before this fix
				// shipped, or -- theoretically -- one created between two
				// renderRecoResponse() calls that happened not to save it;
				// renderRecoResponse()'s own `labels || t` fallback makes
				// that case degrade to the OLD (locale-follows-current-
				// session) behavior rather than throw).
				renderRecoResponse( turn.response, false, turn.labels );
			}
		} );
		if ( ! history.length ) {
			renderWelcome();
		} else {
			var last = history[ history.length - 1 ];
			// Same contextKey as renderRecoResponse()'s own call above --
			// keeps lastChipSet's dedup key consistent with what the loop
			// above already established, so the very next LIVE turn after
			// reopening a restored conversation compares against the real
			// last answer, not an empty contextKey.
			renderPrompts( ( last.response && last.response.suggested_followups ) || [], false, ( last.response && last.response.title ) || '' );
		}
		// Ask Reco Bilingual Conversation Quality Closure addendum (chat UX
		// polish finding): every other render path here (renderError(),
		// the normal send-message flow) ends with scrollToBottom() --
		// this one didn't, so reopening the panel after a real, long
		// conversation (session restored from sessionStorage, or simply
		// closing and reopening the panel mid-session) left the merchant
		// looking at the FIRST message instead of the most recent
		// exchange. Found live during this addendum's 15+ message long-
		// conversation test, not a hypothetical.
		scrollToBottom();
	}

	// ─── Networking ──────────────────────────────────────────────────────
	// Conversation-experience round (2026-07-31): the single previously-
	// resolved intent id and a plain turn counter -- both derived from the
	// existing client-side `history` array (never a new transcript store),
	// sent back to the server so classify_intent() can resolve short
	// contextual follow-ups ("Why?", "Can I trust that?") relative to the
	// prior turn's topic. See class-aicc-reco.php ajax_ask() for the
	// server-side contract.
	function priorIntent() {
		for ( var i = history.length - 1; i >= 0; i-- ) {
			if ( 'reco' === history[ i ].role && history[ i ].response && history[ i ].response.intent ) {
				return history[ i ].response.intent;
			}
		}
		return '';
	}

	// RFC's original PR3 (Trend Intelligence, 2026-08-06): the exact same
	// pattern as priorIntent() above, extended with two more small values a
	// merchant's next turn may need to act on a specific already-found trend
	// result (explain score/sources/freshness, refresh) or a specific saved
	// Product Idea (watch) -- still derived only from the existing
	// client-side `history` array, never a new transcript or server-side
	// session. Each scans back to the MOST RECENT reco turn that actually
	// carried that value (not necessarily the immediately-prior turn --
	// e.g. after "Why this score?" the trend_query_id from the ORIGINAL
	// check two turns back is still the right one to keep sending).
	function priorTrendQueryId() {
		for ( var i = history.length - 1; i >= 0; i-- ) {
			if ( 'reco' === history[ i ].role && history[ i ].response && history[ i ].response.trend_query_id ) {
				return history[ i ].response.trend_query_id;
			}
		}
		return '';
	}

	function priorProductIdeaId() {
		for ( var i = history.length - 1; i >= 0; i-- ) {
			if ( 'reco' === history[ i ].role && history[ i ].response && history[ i ].response.product_idea_id ) {
				return history[ i ].response.product_idea_id;
			}
		}
		return '';
	}

	// Minimal Contextual Follow-Up Contract round (2026-09-02): the exact
	// same priorTrendQueryId()/priorProductIdeaId() pattern above -- a
	// stable, opaque, internal identifier (never merchant-visible text)
	// the most recent Reco answer that actually addressed a specific real
	// issue emits as `focus_key`, so a referential follow-up like "What
	// should I do about that?"/"How do I fix that?" can be resolved
	// server-side against the SAME issue instead of the store's current
	// top-priority item (which may have changed between turns). Scans
	// back to the MOST RECENT reco turn that carried a focus_key, exactly
	// like priorTrendQueryId() -- not necessarily the immediately-prior
	// turn (e.g. an intervening metric-picker or capability-explorer turn,
	// which never sets focus_key, must not blank out an earlier real
	// focus). clearHistory() ("New conversation") resets `history` to an
	// empty array, which this naturally returns '' for -- no separate
	// "clear focus" step needed.
	function priorFocusKey() {
		for ( var i = history.length - 1; i >= 0; i-- ) {
			if ( 'reco' === history[ i ].role && history[ i ].response && history[ i ].response.focus_key ) {
				return history[ i ].response.focus_key;
			}
		}
		return '';
	}

	function turnIndex() {
		var count = 0;
		for ( var i = 0; i < history.length; i++ ) {
			if ( 'user' === history[ i ].role ) count++;
		}
		return count + 1;
	}

	function resetComposerHeight() {
		inputEl.style.height = 'auto';
	}

	// Auto-grow the composer textarea up to ~4 visible rows (matches
	// reco.css's own line-height assumption for this control). One shared
	// implementation used both by the live 'input' listener (build()) and
	// by submitQuestion()'s error-recovery path, which needs to re-grow the
	// textarea after restoring previously-typed text.
	function autoGrowComposer() {
		inputEl.style.height = 'auto';
		var maxHeight = 22 * 4 + 16;
		inputEl.style.height = Math.min( inputEl.scrollHeight, maxHeight ) + 'px';
	}

	// Ask Reco Metric Picker round (2026-08-29): metricKey is the SAME
	// pattern already established by prior_trend_query_id/
	// prior_product_idea_id below -- a stable, opaque internal identifier
	// round-tripped alongside the merchant-visible question text, so the
	// server can resolve an exact metric-picker selection deterministically
	// (see class-aicc-reco.php's ajax_ask_response()) instead of re-parsing
	// the chip's own localized label through the general keyword-matching
	// waterfall. Only ever set by the metric-picker chip click handler
	// below (renderCard()'s 'metric_picker' branch) -- a normal typed
	// question or any other chip leaves this undefined, identical to
	// today's behavior.
	function submitQuestion( metricKey ) {
		var question = ( inputEl.value || '' ).trim();
		if ( ! question || isSending ) return;

		isSending = true;
		var priorIntentValue = priorIntent();
		var turnIndexValue = turnIndex();
		inputEl.value = '';
		resetComposerHeight();
		inputEl.disabled = true;
		promptsEl.hidden = true;

		renderUserMessage( question );
		history.push( { role: 'user', question: question } );
		renderLoading();

		var body = new window.URLSearchParams();
		body.set( 'action', 'aicc_reco_ask' );
		body.set( 'nonce', cfg.nonce );
		body.set( 'question', question );
		body.set( 'prior_intent', priorIntentValue );
		body.set( 'turn_index', String( turnIndexValue ) );
		body.set( 'prior_trend_query_id', priorTrendQueryId() );
		body.set( 'prior_product_idea_id', priorProductIdeaId() );
		body.set( 'prior_focus_key', priorFocusKey() );
		if ( metricKey ) {
			body.set( 'metric_key', metricKey );
		}
		// Round 2B root-cause fix: Polylang's own public API
		// (`PLL::is_ajax_on_front()`, `@since 2.2`) treats ANY admin-ajax
		// request as front-end unless this exact parameter is present and
		// non-empty -- confirmed via direct trace that without it, Polylang
		// loads its front-end locale filters for this request (including
		// one that rewrites the .mo file path for EVERY textdomain being
		// loaded, not just its own), forcing this plugin's own response
		// text to the site's front-end default language regardless of the
		// requesting admin's own profile locale. This is Polylang's own
		// documented mechanism for exactly this case, not an AICC-invented
		// workaround -- harmless (and inert) on any install without
		// Polylang active.
		body.set( 'pll_ajax_backend', '1' );

		// AR10 review finding (IMPORTANT): this fetch previously had no
		// timeout -- if the request simply never resolved (a hung
		// connection, a silently swallowed server-side failure), isSending
		// stayed true and the composer stayed disabled forever, with no way
		// for the merchant to retry or cancel. AbortController gives the
		// request a hard ceiling; the .catch() below already handles a
		// rejected fetch (including an AbortError) the same way a real
		// network failure is handled, so this reuses an existing, already-
		// reviewed error path rather than adding a new one.
		var abortController = ( 'undefined' !== typeof window.AbortController ) ? new window.AbortController() : null;
		var timeoutId = window.setTimeout( function () {
			if ( abortController ) abortController.abort();
		}, 30000 );

		window.fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
			signal: abortController ? abortController.signal : undefined
		} )
			.then( function ( res ) { return res.json(); } )
			.then( function ( json ) {
				window.clearTimeout( timeoutId );
				removeLoading();
				if ( json && json.success && json.data ) {
					renderRecoResponse( json.data, true );
					// Snapshot labels NOW, while `t` still reflects the locale
					// this response was genuinely created under -- see
					// snapshotCardLabels()'s own comment above.
					history.push( { role: 'reco', response: json.data, labels: snapshotCardLabels() } );
					saveHistory();
				} else {
					// Preserve the typed text on a recoverable failure --
					// the merchant should not have to retype their question.
					var msg = ( json && json.data && json.data.message ) || t.genericError;
					renderError( msg );
					inputEl.value = question;
					autoGrowComposer();
				}
			} )
			.catch( function () {
				window.clearTimeout( timeoutId );
				removeLoading();
				renderError( t.networkError || 'Could not reach the server. Please check your connection and try again.' );
				inputEl.value = question;
				// Ask Reco Bilingual Conversation Quality Closure addendum
				// (found via independent security review): this called a
				// function named autoGrowNow(), which does not exist
				// anywhere in this file (only autoGrowComposer(), defined
				// above) -- every real network failure threw a
				// ReferenceError here, after the safe error message had
				// already rendered. Not a leak (renderError() already ran
				// with the generic fallback), but the composer never
				// regrew to fit the restored question text.
				autoGrowComposer();
			} )
			.finally( function () {
				isSending = false;
				inputEl.disabled = false;
				inputEl.focus();
			} );
	}


	// ─── Panel open/close + focus management ────────────────────────────
	function openPanel( entryPoint ) {
		trackUsage( 'reco_opened', ( entryPoint || 'launcher' ) + '_' + deviceClass() );
		isOpen = true;
		launcher.setAttribute( 'aria-expanded', 'true' );
		panel.hidden = false;
		// Ask Reco Bilingual Conversation Quality Closure addendum (chat UX
		// polish finding, root-caused during this addendum's own long-
		// conversation test): replayHistory()'s own scrollToBottom() call
		// (see that function) runs once at build() time, while the panel is
		// still [hidden] (display:none per the comment below) -- messagesEl.
		// scrollHeight reads as 0 at that point on every browser tested, so
		// that call was a silent no-op for any session restored from
		// sessionStorage. panel.hidden was JUST set to false above, which
		// forces a synchronous layout reflow on the next scrollHeight read
		// (no rAF/setTimeout needed), so THIS is the first point in the
		// panel's lifecycle where scrollHeight is actually reliable -- a
		// merchant reopening a real, long conversation now lands on the
		// most recent exchange instead of the first message.
		scrollToBottom();
		// Now that reco.css correctly maps [hidden] to display:none (a real
		// bug found by the second independent red-team pass, 2026-07-30),
		// removing `hidden` and adding the transform-triggering class in
		// the same tick would skip the slide-in transition entirely (the
		// browser has no "closed" frame to animate from once display was
		// just none). A double rAF lets one frame paint at the closed
		// transform position first, so the class toggle on the next frame
		// actually animates instead of popping open instantly.
		window.requestAnimationFrame( function () {
			window.requestAnimationFrame( function () {
				root.classList.add( 'aicc-reco--open' );
			} );
		} );
		window.setTimeout( function () { inputEl.focus(); }, reduceMotion ? 0 : 220 );
		document.addEventListener( 'keydown', onKeydown, true );
	}

	function closePanel() {
		trackUsage( 'reco_closed', 'total' );
		isOpen = false;
		root.classList.remove( 'aicc-reco--open' );
		launcher.setAttribute( 'aria-expanded', 'false' );
		window.setTimeout( function () { panel.hidden = true; }, reduceMotion ? 0 : 220 );
		document.removeEventListener( 'keydown', onKeydown, true );
		// AR5 fix (see lastFocusedTrigger declaration above): return focus to
		// wherever the panel was actually opened from, not unconditionally to
		// the launcher.
		var returnTo = ( lastFocusedTrigger && document.contains( lastFocusedTrigger ) )
			? lastFocusedTrigger
			: launcher;
		returnTo.focus();
	}

	// AR5 fix: a native <dialog role> alone doesn't trap Tab -- without this,
	// Tab/Shift+Tab can escape the open panel into the page behind it, which
	// axe-core and manual keyboard testing both flagged (panel claims
	// role="dialog" + aria-modal="true", so it must behave like one). Wraps
	// focus between the first and last focusable element inside the panel.
	function getPanelFocusable() {
		var nodes = panel.querySelectorAll(
			'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'
		);
		return Array.prototype.filter.call( nodes, function ( node ) {
			return ! node.disabled && null !== node.offsetParent;
		} );
	}

	function onKeydown( e ) {
		if ( 'Escape' === e.key && isOpen ) {
			closePanel();
			return;
		}
		if ( 'Tab' === e.key && isOpen ) {
			var focusable = getPanelFocusable();
			if ( ! focusable.length ) {
				return;
			}
			var first = focusable[ 0 ];
			var last = focusable[ focusable.length - 1 ];
			if ( e.shiftKey && document.activeElement === first ) {
				e.preventDefault();
				last.focus();
			} else if ( ! e.shiftKey && document.activeElement === last ) {
				e.preventDefault();
				first.focus();
			}
		}
	}

	// ─── Build DOM ───────────────────────────────────────────────────────
	function build() {
		root = el( 'div', 'aicc-reco' );
		// Deliberately NOT setting a dir attribute here. dir="auto" was
		// tried and found to be a real bug (live RTL test, 2026-07-30): it
		// makes the browser infer direction from this element's own text
		// content (mostly English button labels), which resolved to ltr
		// and silently broke every CSS logical property (inset-inline-end,
		// etc.) inside this subtree even on a real dir="rtl" document --
		// the panel rendered pinned to the physical right in RTL instead of
		// mirroring. Omitting dir here lets normal inheritance carry the
		// document's real <html dir="rtl"> down correctly, which is what
		// every logical property in reco.css depends on.
		launcher = document.createElement( 'button' );
		launcher.type = 'button';
		launcher.className = 'aicc-reco-launcher';
		launcher.setAttribute( 'aria-expanded', 'false' );
		launcher.setAttribute( 'aria-controls', 'aicc-reco-panel' );
		// Stage 1B-R2G: the visible label span below is the button's ONLY
		// text content, so it's currently also its sole source of
		// accessible name. Setting aria-label here directly makes that
		// name stable/independent of the visible label, which the R2G
		// cross-feature-overlap CSS fix needs to be able to safely hide
		// the label at a narrow-viewport breakpoint without leaving the
		// button unlabeled for assistive tech at that width.
		launcher.setAttribute( 'aria-label', t.launcherLabel || 'Ask Reco' );
		// Independent X2 reviewer finding: newConvoBtn/expandBtn elsewhere
		// in this same panel already pair aria-label with a native `title`
		// tooltip for their icon-only controls -- this button had neither
		// a title, so a sighted mouse user hovering it once the visible
		// label is hidden (narrow-viewport CSS rule) got no textual
		// confirmation at all before clicking. Matches that established
		// pattern instead of being the one icon-only control without it.
		launcher.title = t.launcherLabel || 'Ask Reco';
		// Owner feedback (2026-07-30): Reco's real character, not a
		// generic mark, should represent it everywhere in this UI --
		// the launcher previously showed a plain white dot. Reuses the
		// exact same createAvatar( 'neutral' ) real-face-first fallback
		// chain the chat messages use, so the launcher is never showing
		// something different from what the chat itself shows.
		var launcherAvatar = createAvatar( 'neutral' );
		launcherAvatar.classList.add( 'aicc-reco-launcher__icon' );
		launcher.appendChild( launcherAvatar );
		launcher.appendChild( el( 'span', 'aicc-reco-launcher__label', t.launcherLabel || 'Ask Reco' ) );
		launcher.addEventListener( 'click', function ( e ) {
			// R2I fix: last-moment synchronous safety check, see
			// findRealControlUnderneath()'s own comment above for the full
			// rationale (closes the IntersectionObserver delivery-timing
			// race). `e.detail` is the browser's own standard signal for
			// "was this click really a pointer click": a real mouse/touch
			// click always reports detail >= 1 (the click count), while a
			// keyboard-triggered synthetic click on a focused <button>
			// (Enter/Space) always reports detail === 0 -- so this check
			// is skipped entirely for keyboard activation, which keeps
			// working exactly as before, unconditionally.
			if ( e.detail > 0 ) {
				var underneath = findRealControlUnderneath( e.clientX, e.clientY );
				if ( underneath ) {
					e.preventDefault();
					e.stopPropagation();
					// The tap was genuinely meant for whatever's really
					// there -- forward it, rather than merely swallowing
					// it, so the merchant's first tap still does something
					// (matches the hard invariant's own "must not intercept
					// a tap intended for another control" wording: the
					// control should still receive it, not just silently
					// lose it to nothing). A plain .click() alone is NOT
					// enough for every real control found colliding this
					// round -- confirmed live that WooCommerce's own
					// Select2 product-search combobox (.select2-selection)
					// opens on 'mousedown', not 'click', so .click() alone
					// silently did nothing for it. Dispatching the same
					// mousedown -> mouseup -> click sequence a genuine tap
					// produces covers both cases: plain elements that only
					// listen for 'click' (buttons, links, <summary>)
					// simply ignore the harmless extra mousedown/mouseup,
					// while widgets like Select2 that key off 'mousedown'
					// now open correctly too.
					if ( 'function' === typeof underneath.focus ) {
						// I12 performance-review hardening: the target was
						// just returned by elementsFromPoint() at the exact
						// clicked coordinate, so it's already on-screen by
						// definition -- {preventScroll:true} is defensive
						// only (no observed scroll-jump today), guarding
						// against any future browser/element combination
						// where focus() might otherwise scroll it into view.
						underneath.focus( { preventScroll: true } );
					}
					var forwardOpts = { bubbles: true, cancelable: true, view: window, clientX: e.clientX, clientY: e.clientY };
					underneath.dispatchEvent( new MouseEvent( 'mousedown', forwardOpts ) );
					underneath.dispatchEvent( new MouseEvent( 'mouseup', forwardOpts ) );
					underneath.click();
					return;
				}
			}
			if ( ! isOpen ) {
				lastFocusedTrigger = launcher;
			}
			isOpen ? closePanel() : openPanel( 'launcher' );
		} );

		// Owner feedback (2026-07-30): the persistent launcher alone wasn't
		// discoverable enough. A second, contextual entry point now lives
		// inside Copilt Signal Card (server-rendered PHP, not built by
		// this script) -- delegated so it works regardless of DOM/script
		// load order and so ANY future entry point just needs this one
		// data attribute, not a new JS wiring. Unlike the launcher, these
		// secondary triggers only ever open (never toggle-close) -- they're
		// one-way "take me to Reco" affordances, not a chat open/close switch.
		document.addEventListener( 'click', function ( e ) {
			var trigger = e.target.closest && e.target.closest( '[data-aicc-reco-trigger]' );
			if ( ! trigger || trigger === launcher ) {
				return;
			}
			var wasOpen = isOpen;
			if ( ! isOpen ) {
				lastFocusedTrigger = trigger;
				openPanel( 'signal_card' );
			}
			// Critical-review finding (2026-07-30): this button previously
			// just opened a blank/generic chat -- "about this" promised
			// context the click didn't deliver. A seed question (set by
			// the server, e.g. the Signal Card's data-aicc-reco-seed)
			// is auto-submitted so the click itself produces a real,
			// grounded answer instead of an empty welcome screen. Only
			// auto-fires on the transition into an already-open panel with
			// no prior turns (or a freshly-opened one) -- never interrupts
			// an existing conversation the merchant is already having.
			var seed = trigger.getAttribute( 'data-aicc-reco-seed' );
			if ( seed && ! isSending && ( ! wasOpen || 0 === history.length ) ) {
				window.setTimeout( function () {
					inputEl.value = seed;
					submitQuestion();
				}, reduceMotion ? 0 : 240 );
			}
		} );

		panel = el( 'div', 'aicc-reco-panel' );
		panel.id = 'aicc-reco-panel';
		panel.setAttribute( 'role', 'dialog' );
		// AR5 fix: role="dialog" alone doesn't tell assistive tech the rest
		// of the page is inert while this is open -- aria-modal pairs with
		// the new focus trap in onKeydown() (see getPanelFocusable()) so the
		// panel's modal behavior is announced, not just visually implied.
		panel.setAttribute( 'aria-modal', 'true' );
		panel.setAttribute( 'aria-label', t.panelLabel || 'Ask Reco' );
		panel.hidden = true;

		// Conversation-experience round (2026-07-31): header now carries a
		// short role label (below the title, per this round's spec) plus
		// Expand/fullscreen and New-conversation actions, alongside the
		// existing Close button -- previously title+close only.
		var header = el( 'div', 'aicc-reco-panel__header' );
		var titleWrap = el( 'div', 'aicc-reco-panel__title-wrap' );
		titleWrap.appendChild( el( 'span', 'aicc-reco-panel__title', t.panelLabel || 'Ask Reco' ) );
		if ( t.roleLabel ) {
			titleWrap.appendChild( el( 'span', 'aicc-reco-panel__role', t.roleLabel ) );
		}
		header.appendChild( titleWrap );

		var headerActions = el( 'div', 'aicc-reco-panel__actions' );

		var newConvoBtn = document.createElement( 'button' );
		newConvoBtn.type = 'button';
		newConvoBtn.className = 'aicc-reco-panel__action';
		newConvoBtn.setAttribute( 'aria-label', t.newConversation || 'New conversation' );
		newConvoBtn.title = t.newConversation || 'New conversation';
		newConvoBtn.textContent = '+';
		newConvoBtn.addEventListener( 'click', clearHistory );
		headerActions.appendChild( newConvoBtn );

		var expandBtn = document.createElement( 'button' );
		expandBtn.type = 'button';
		expandBtn.className = 'aicc-reco-panel__action';
		expandBtn.setAttribute( 'aria-label', t.expand || 'Expand' );
		expandBtn.setAttribute( 'aria-pressed', 'false' );
		expandBtn.title = t.expand || 'Expand';
		expandBtn.textContent = '⤢';
		var isExpanded = false;
		expandBtn.addEventListener( 'click', function () {
			isExpanded = ! isExpanded;
			root.classList.toggle( 'aicc-reco--expanded', isExpanded );
			expandBtn.setAttribute( 'aria-pressed', isExpanded ? 'true' : 'false' );
			expandBtn.setAttribute( 'aria-label', isExpanded ? ( t.collapse || 'Collapse' ) : ( t.expand || 'Expand' ) );
			expandBtn.title = expandBtn.getAttribute( 'aria-label' );
			if ( isExpanded ) {
				trackUsage( 'reco_fullscreen_opened', 'total' );
			}
		} );
		headerActions.appendChild( expandBtn );

		closeBtn = document.createElement( 'button' );
		closeBtn.type = 'button';
		closeBtn.className = 'aicc-reco-panel__close';
		closeBtn.setAttribute( 'aria-label', t.close || 'Close' );
		closeBtn.textContent = '×';
		closeBtn.addEventListener( 'click', closePanel );
		headerActions.appendChild( closeBtn );

		header.appendChild( headerActions );

		messagesEl = el( 'div', 'aicc-reco-messages' );
		messagesEl.setAttribute( 'role', 'log' );
		// Round 4 (2026-07-30) axe-core finding (serious, scrollable-region-
		// focusable): this region's own overflow-y:auto only actually
		// scrolls once a conversation grows past the panel's fixed height
		// -- this round's richer cards (Funnel/Diagnostic) made that happen
		// for the first time in live testing, surfacing a real, pre-
		// existing gap: a scrollable region must itself be a keyboard
		// stop, or keyboard/screen-reader users can never scroll it (no
		// native control lets them reach content past the fold). tabindex
		// 0 makes it a real focus stop without adding it to the panel's
		// normal tab order ahead of the input/buttons (browser default tab
		// order still follows DOM order, so this sits before the prompts/
		// input as a natural "read this log" stop, not an out-of-place one).
		messagesEl.setAttribute( 'tabindex', '0' );

		liveRegion = el( 'div', 'aicc-reco-sr-live' );
		liveRegion.setAttribute( 'aria-live', 'polite' );
		liveRegion.setAttribute( 'role', 'status' );

		promptsEl = el( 'div', 'aicc-reco-prompts' );

		formEl = document.createElement( 'form' );
		formEl.className = 'aicc-reco-form';
		// Conversation-experience round (2026-07-31): a multiline auto-grow
		// textarea replaces the single-line <input> -- Enter sends, Shift+
		// Enter inserts a newline, capped at ~4 visible rows so it can
		// never crowd out the messages/composer above/below it.
		inputEl = document.createElement( 'textarea' );
		inputEl.rows = 1;
		inputEl.className = 'aicc-reco-input';
		inputEl.setAttribute( 'aria-label', t.inputLabel || 'Type a question for Reco' );
		inputEl.setAttribute( 'placeholder', t.inputPlaceholder || 'Choose a question above, or type a short one…' );
		inputEl.setAttribute( 'maxlength', '300' );
		inputEl.autocomplete = 'off';
		inputEl.addEventListener( 'input', autoGrowComposer );
		inputEl.addEventListener( 'keydown', function ( e ) {
			if ( 'Enter' === e.key && ! e.shiftKey ) {
				e.preventDefault();
				submitQuestion();
			}
		} );
		var sendBtn = document.createElement( 'button' );
		sendBtn.type = 'submit';
		sendBtn.className = 'aicc-reco-send button button-primary';
		sendBtn.textContent = t.send || 'Send';
		formEl.appendChild( inputEl );
		formEl.appendChild( sendBtn );
		formEl.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			submitQuestion();
		} );

		panel.appendChild( header );
		panel.appendChild( messagesEl );
		panel.appendChild( liveRegion );
		panel.appendChild( promptsEl );
		panel.appendChild( formEl );

		root.appendChild( launcher );
		root.appendChild( panel );

		var mount = document.getElementById( 'aicc-reco-mount' );
		( mount || document.body ).appendChild( root );

		setupLauncherCollisionGuard();

		history = loadHistory();
		replayHistory();
	}

	// R2I fix (pre-merge blocker, was disclosed as a fast-follow at R2H
	// closure): the launcher is `position: fixed` at a viewport corner
	// (reco.css), so ANY in-flow page content that scrolls into that same
	// on-screen rectangle -- not just the one previously-known sticky Save
	// Changes bar R2H's own fix already accounted for -- visually sits
	// under it, and because the launcher has a higher z-index and normal
	// pointer-events, wins the tap a merchant meant for that real control
	// instead. Confirmed empirically this round via elementFromPoint()
	// sweeps at 320/375/480/600/768/900px, LTR and RTL, at ~30 scroll
	// depths each (not just page-rest): the launcher won real taps
	// against, among others, a Merchant Override "Remove" link/"הסר", the
	// Save Scoring Configuration button, product-search comboboxes, and
	// an Advanced Details/Settings <summary> toggle. A fixed pixel offset
	// (R2H's fix for the Save bar specifically) cannot solve this in
	// general: the set of in-flow content that might scroll under a fixed
	// corner is unbounded and position-independent, so no single static
	// offset can ever cover every case -- confirmed exactly the "merely
	// move it a few pixels" failure mode this round's own task explicitly
	// rules out.
	//
	// Fix: one native IntersectionObserver, whose rootMargin is computed
	// from the launcher's own live getBoundingClientRect() to shrink the
	// observed root down to exactly the launcher's on-screen footprint,
	// watches every real interactive control on the page. Whenever at
	// least one of them currently overlaps that footprint, the launcher's
	// pointer-events are disabled for exactly that window: it keeps
	// rendering (still visible, still discoverable -- never hidden --
	// still keyboard-focusable and activatable via Tab+Enter/Space, since
	// pointer-events only ever affects pointer/touch hit-testing, never
	// keyboard) but simply stops being able to win the tap/click hit-test
	// there, so the real control underneath receives it instead. No
	// polling loop and no scroll/frame-driven getBoundingClientRect()
	// math of our own: this only recomputes when the browser's own
	// compositor detects a real intersection-state change, exactly the
	// native primitive this problem calls for. RTL-safe automatically,
	// since the margin is derived from the launcher's own live rect
	// rather than a hardcoded LTR-only offset.
	var COLLISION_TARGET_SELECTOR = '#wpbody-content button, #wpbody-content a[href], '
		+ '#wpbody-content input, #wpbody-content select, #wpbody-content textarea, '
		+ '#wpbody-content summary, #wpbody-content .select2-selection, '
		+ '#wpbody-content [role="combobox"], #wpbody-content [tabindex]:not([tabindex="-1"])';

	// R2I fix (post-scroll tap-race, upgraded from MINOR to a pre-merge
	// BLOCKER after a human review of I3's own finding): the
	// IntersectionObserver guard above is eventually correct, but
	// IntersectionObserver's own spec gives NO synchronous delivery
	// guarantee -- confirmed empirically this round via real scroll-then-
	// immediate-tap sweeps (0/16/32/50/100/150/250/300/400ms, single
	// instant scrollTo() AND a 15-step simulated-momentum scroll, at
	// multiple widths and RTL): at t=0ms immediately after landing on a
	// scroll position that overlaps a real control, pointer-events was
	// STILL 'auto' and the launcher STILL won the tap, every single time
	// -- confirming a real, non-zero, environment-dependent window exists
	// (measured 16-19ms in this environment; the task's own review
	// measured 300-400ms in another session; the spec provides no upper
	// bound either way, so no fixed delay could ever be treated as
	// "safe"). A delay-based "fix" would just be tuning a race that has
	// no guaranteed ceiling -- this closes it structurally instead with a
	// synchronous, zero-latency check at the moment of activation, so
	// correctness no longer depends on the observer having already fired.
	//
	// Same interactive-element vocabulary as COLLISION_TARGET_SELECTOR
	// above, kept as its own constant (rather than derived/reused as a
	// compound selector) because this one is matched via closest() against
	// a single element from elementsFromPoint(), not queried document-wide.
	var INTERACTIVE_ELEMENT_SELECTOR = 'button, a[href], input, select, textarea, summary, '
		+ '[role="combobox"], .select2-selection, [tabindex]:not([tabindex="-1"])';

	// Returns the real interactive control genuinely underneath the given
	// viewport point right now, if any -- excluding the launcher/panel
	// themselves -- using the same ground truth a browser's own hit-test
	// uses (elementsFromPoint() returns every element at that point, in
	// front-to-back paint order), rather than a bounding-rect approximation.
	// A single native call plus a short walk of a handful of stacked
	// elements: cheap enough to run on every real click (a human-paced
	// event), never on scroll/resize/frame ticks.
	function findRealControlUnderneath( x, y ) {
		if ( ! document.elementsFromPoint ) {
			return null; // no support: falls back to the IntersectionObserver guard's own behavior, never worse
		}
		var stack = document.elementsFromPoint( x, y );
		for ( var i = 0; i < stack.length; i++ ) {
			var candidate = stack[ i ];
			if ( candidate === launcher || launcher.contains( candidate ) || ( root && root.contains( candidate ) ) ) {
				continue;
			}
			if ( ! candidate.closest || ! candidate.closest( '#wpbody-content' ) ) {
				continue;
			}
			var interactive = candidate.closest( INTERACTIVE_ELEMENT_SELECTOR );
			if ( interactive ) {
				return interactive;
			}
		}
		return null;
	}

	function setupLauncherCollisionGuard() {
		// No IntersectionObserver support: launcher keeps its previous,
		// pre-R2I behaviour -- never worse than before this fix, just not
		// yet collision-guarded on that one hypothetical browser.
		if ( ! window.IntersectionObserver || ! window.MutationObserver ) {
			return;
		}

		var overlapping = new Set();
		var io = null;
		var rebuildScheduled = false;

		function applyState() {
			launcher.style.pointerEvents = overlapping.size > 0 ? 'none' : '';
		}

		function rootMarginForLauncher( rect ) {
			var vw = window.innerWidth;
			var vh = window.innerHeight;
			return ( -rect.top ) + 'px ' + ( -( vw - rect.right ) ) + 'px '
				+ ( -( vh - rect.bottom ) ) + 'px ' + ( -rect.left ) + 'px';
		}

		// Full reset rather than incremental add/remove: self-healing by
		// construction (a removed Merchant Override row, a Show More
		// reveal, an Advanced Details toggle can never leave a stale
		// "still overlapping" entry behind, since removed elements are
		// simply absent from the fresh query and observed set below).
		function rebuild() {
			rebuildScheduled = false;
			if ( io ) {
				io.disconnect();
			}
			overlapping.clear();
			applyState();

			var rect = launcher.getBoundingClientRect();
			if ( 0 === rect.width || 0 === rect.height ) {
				return; // launcher not currently rendered -- nothing to guard
			}

			io = new window.IntersectionObserver( function ( entries ) {
				entries.forEach( function ( entry ) {
					if ( entry.isIntersecting ) {
						overlapping.add( entry.target );
					} else {
						overlapping.delete( entry.target );
					}
				} );
				applyState();
			}, { root: null, rootMargin: rootMarginForLauncher( rect ), threshold: 0 } );

			var targets = document.querySelectorAll( COLLISION_TARGET_SELECTOR );
			for ( var i = 0; i < targets.length; i++ ) {
				if ( ! root.contains( targets[ i ] ) ) {
					io.observe( targets[ i ] );
				}
			}
		}

		function scheduleRebuild() {
			if ( rebuildScheduled ) {
				return;
			}
			rebuildScheduled = true;
			window.requestAnimationFrame( rebuild );
		}

		// Breakpoint changes, RTL flips, and 200%-zoom all change the
		// launcher's own footprint -- re-derive it. Real content changes
		// (Show More, override add/remove, Advanced Details open/close)
		// change WHICH controls exist -- re-scan for them. Both native,
		// event-driven observers; neither is a timer-based poll.
		window.addEventListener( 'resize', scheduleRebuild );
		var wpbodyContent = document.getElementById( 'wpbody-content' );
		if ( wpbodyContent ) {
			var mo = new window.MutationObserver( scheduleRebuild );
			mo.observe( wpbodyContent, { childList: true, subtree: true } );
		}

		rebuild();
	}

	function onReady( fn ) {
		if ( 'loading' === document.readyState ) {
			document.addEventListener( 'DOMContentLoaded', fn );
		} else {
			fn();
		}
	}

	onReady( build );
} )();
