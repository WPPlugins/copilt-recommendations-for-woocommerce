/**
 * Copilt Recommendations for WooCommerce: the Connect AICC state machine (start, poll and abandon through admin-ajax) of the plugin's own admin page.
 * Enqueued by AICC_Settings::enqueue_admin_page_assets(); moved from the inline block this page used to print.
 * Translated strings arrive through wp_localize_script() as the global aiccConnectI18n (see AICC_Settings::connect_script_strings()).
 */
(function () {
	var S = window.aiccConnectI18n || {};
	var app = document.getElementById('aicc-connect-aicc');
	if (!app) { return; }
	var freshState    = document.getElementById('aicc-connect-state-fresh');
	var pendingState  = document.getElementById('aicc-connect-state-pending');
	var paymentPendingState = document.getElementById('aicc-connect-state-payment-pending');
	var paymentFailedState  = document.getElementById('aicc-connect-state-payment-failed');
	var startButton   = document.getElementById('aicc-connect-start-button');
	var existingButton = document.getElementById('aicc-connect-existing-button');
	var continueButton = document.getElementById('aicc-connect-continue-button');
	var startOverButton = document.getElementById('aicc-connect-startover-button');
	var checkStatusButton = document.getElementById('aicc-connect-check-status-button');
	var pendingStartOverButton = document.getElementById('aicc-connect-pending-startover-button');
	var tryAgainButton = document.getElementById('aicc-connect-tryagain-button');
	var paymentPlanLine = document.getElementById('aicc-connect-payment-plan-line');
	var paymentFailedLine = document.getElementById('aicc-connect-payment-failed-line');
	var status = document.getElementById('aicc-connect-aicc-status');
	var pollTimer = null;
	var pollStartedAt = 0; // when this page's current polling session began (0 = not started)
	var inFlight = false;  // one poll request at a time per page
	var pollGeneration = 0; // bumped by stopPolling(): an in-flight request from an older attempt is ignored
	var recheckRequested = false; // a recheck asked for while a request was in flight runs right after it
	var isPolling = false;

	var planNames = {};
	try { planNames = JSON.parse(app.dataset.planNames || '{}'); } catch (e) { planNames = {}; }
	function planLabel(code) {
		if (!code) { return ''; }
		if (planNames[code]) { return planNames[code]; }
		return code.charAt(0).toUpperCase() + code.slice(1);
	}
	var PLAN_ORDER_TEMPLATE = S.planOrderTemplate;
	var PLAN_ONLY_TEMPLATE  = S.planOnlyTemplate;
	var PAYMENT_FAILED_WITH_PLAN = S.paymentFailedWithPlan;
	var PAYMENT_FAILED_GENERIC   = S.paymentFailedGeneric;
	function formatPlanLine(code, orderId) {
		var label = planLabel(code);
		if (!label) { return ''; }
		return orderId
			? PLAN_ORDER_TEMPLATE.replace('%1$s', label).replace('%2$d', orderId)
			: PLAN_ONLY_TEMPLATE.replace('%1$s', label);
	}
	// CP2A-10: a purchase-driven connect attempt can take far longer
	// than the original 5-minute polling budget to resolve (a BACS/
	// bank-transfer order can sit on-hold for days) -- the cap below
	// only bounds ONE page load's own polling session, not the
	// attempt overall. The attempt itself survives across page
	// loads via the server-side pending token (see PHP's own
	// data-pending-token attribute and AICC_License_Client::
	// CONNECT_TOKEN_OPTION's 2-day transient) -- every time this
	// script runs again (a fresh page load), it resumes polling
	// automatically below if a pending token is still there,
	// without the merchant ever needing to click Connect AICC
	// again.
	// Bounded, resilient polling (owner Studio walkthrough): a bank-transfer / manual
	// confirmation can take well over five minutes, and a busy server answers slowly, so the
	// budget is TIME (not an attempt count that slow responses silently stretch), the interval
	// backs off (3s for the first 2 min, 6s to 15 min, then 15s), the page never runs two poll
	// requests at once, and coming back to the tab (focus / visibility) re-checks immediately
	// and restarts the budget. Check status stays as a fallback only.
	var POLL_BUDGET_MS = 48 * 60 * 60 * 1000; // matches the 7-day pending purchase; a slow tail, not a cliff.
	function pollDelay() {
		var elapsed = Date.now() - pollStartedAt;
		if (elapsed < 120000) { return 3000; }
		if (elapsed < 900000) { return 6000; }
		return elapsed < 7200000 ? 15000 : 60000;
	}
	function schedulePoll(token) {
		if (!pollStartedAt) { pollStartedAt = Date.now(); }
		if (pollTimer) { clearTimeout(pollTimer); }
		pollTimer = setTimeout(function () {
			pollTimer = null;
			// A scheduled tick that finds a request still in flight just waits for the next one
			// (only focus / Check status ask for a queued recheck) -- otherwise a slow server turns
			// the queued recheck into back-to-back polling.
			if (inFlight) { return; }
			poll(token);
		}, pollDelay());
	}

	function post(action, extra) {
		var body = new URLSearchParams(Object.assign({ action: action, nonce: app.dataset.nonce }, extra || {}));
		// A hung request must never wedge the loop (inFlight would stay true for ever).
		var ctl = (typeof AbortController !== 'undefined') ? new AbortController() : null;
		var abortTimer = ctl ? setTimeout(function () { ctl.abort(); }, 45000) : null;
		return fetch(app.dataset.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body, signal: ctl ? ctl.signal : undefined })
			.then(function (r) { return r.json(); })
			.finally(function () { if (abortTimer) { clearTimeout(abortTimer); } });
	}

	function stopPolling() {
		if (pollTimer) { clearTimeout(pollTimer); pollTimer = null; }
		isPolling = false;
		pollStartedAt = 0;
		pollGeneration++;
		inFlight = false;
		recheckRequested = false;
	}

	function hideAllStates() {
		freshState.hidden = true;
		pendingState.hidden = true;
		paymentPendingState.hidden = true;
		paymentFailedState.hidden = true;
	}

	function showFresh() {
		stopPolling();
		app.dataset.pendingToken = '';
		app.dataset.pendingConnectUrl = '';
		hideAllStates();
		freshState.hidden = false;
	}

	function showPending(token, connectUrl) {
		app.dataset.pendingToken = token;
		app.dataset.pendingConnectUrl = connectUrl || '';
		hideAllStates();
		pendingState.hidden = false;
	}

	// CP2A-12 (owner-observed defect, Observation 3): once a real
	// order is confirmed, this is a VISIBLY DIFFERENT state from
	// "an attempt is pending, nothing purchased yet" -- never the
	// same generic "waiting" copy that let an owner believe no
	// purchase had happened.
	function showPaymentPending(token, planCode, orderId) {
		app.dataset.pendingToken = token;
		hideAllStates();
		paymentPendingState.hidden = false;
		paymentPlanLine.textContent = formatPlanLine(planCode, orderId);
	}

	function showPaymentFailed(planCode) {
		stopPolling();
		app.dataset.pendingToken = '';
		app.dataset.pendingConnectUrl = '';
		hideAllStates();
		paymentFailedState.hidden = false;
		paymentFailedLine.textContent = planCode ? PAYMENT_FAILED_WITH_PLAN.replace('%1$s', planLabel(planCode)) : PAYMENT_FAILED_GENERIC;
	}

	// CP2A-11: the only thing this ever disables is the button that
	// triggered its OWN in-flight request, for the duration of that
	// one request -- never the whole panel, and never for longer
	// than the single fetch() takes. There must always be a
	// clickable action on screen; see the state functions above,
	// which are the actual fix for the "disabled with no way out"
	// defect.
	function withBusy(btn, fn) {
		btn.disabled = true;
		return fn().finally(function () { btn.disabled = false; });
	}

	function poll(token) {
		if (inFlight) { recheckRequested = true; return; }
		if (!pollStartedAt) { pollStartedAt = Date.now(); }
		isPolling = true;
		if (Date.now() - pollStartedAt > POLL_BUDGET_MS) {
			// CP2A-10/11: no dead end -- this page load's own
			// polling budget ran out, but the attempt itself is
			// still alive server-side (up to 2 days), and Continue
			// setup / Start over are already visible and enabled
			// the whole time, not just after this point.
			isPolling = false;
			status.textContent = paymentPendingState.hidden
				? S.stillWaitingSetup
				: S.stillWaitingPayment;
			return;
		}
		inFlight = true;
		var gen = pollGeneration;
		post('aicc_connect_poll', { token: token }).then(function (result) {
			// A response for an attempt that has since been stopped/replaced must not touch the page.
			if (gen !== pollGeneration || token !== app.dataset.pendingToken) { return; }
			if (!result || typeof result !== 'object' || !('success' in result)) {
				// e.g. an expired admin session answering "0" / "-1": keep trying, never crash the loop.
				schedulePoll(token);
				return;
			}
			var data = (result && result.data) || {};
			if (!result.success) {
				if ('expired' === data.status) {
					showFresh();
					status.textContent = data.message || S.attemptExpired;
					return;
				}
				// A transient/generic failure (network hiccup,
				// temporary backend error) never abandons the
				// attempt itself -- Continue setup/Start over stay
				// available, and polling simply retries.
				status.textContent = data.message || S.statusCheckFailed;
				schedulePoll(token);
				return;
			}
			if ('connected' === data.status) {
				status.textContent = S.connectedReloading;
				window.location.reload();
				return;
			}
			if ('expired' === data.status || 'error' === data.status) {
				showFresh();
				status.textContent = data.message || S.attemptExpired;
				return;
			}
			if ('payment_pending' === data.status) {
				// CP2A-12: a real order is confirmed -- transitions
				// to its own distinct state (never the generic
				// "pending setup" screen) whether this page load
				// started there or already knew about the order.
				showPaymentPending(token, data.plan_code, data.order_id);
				status.textContent = '';
				schedulePoll(token);
				return;
			}
			if ('payment_failed' === data.status) {
				// Terminal -- nothing left to poll for.
				showPaymentFailed(data.plan_code);
				return;
			}
			status.textContent = S.waitingForApproval;
			schedulePoll(token);
		}).catch(function () {
			if (gen === pollGeneration && token === app.dataset.pendingToken) { schedulePoll(token); }
		}).then(function () {
			if (gen !== pollGeneration) { return; }
			inFlight = false;
			if (recheckRequested) {
				recheckRequested = false;
				if (pollTimer) { clearTimeout(pollTimer); pollTimer = null; }
				if (app.dataset.pendingToken) { poll(app.dataset.pendingToken); }
			}
		});
	}

	// WordPress.org build: the acknowledgement checkbox (printed by AICC_Settings::render_data_ack_fields()) must be ticked before anything starts.
	function ackBox() { return document.getElementById('aicc-data-ack-connect'); }
	function startAttempt(event) {
		var ack = ackBox();
		if (ack && !ack.checked) {
			status.textContent = S.ackRequired;
			ack.focus();
			return;
		}
		status.textContent = S.openingAicc;
		var btn = event.currentTarget;
		// CP2A-13 (independent-review finding): window.open() called
		// from inside an async AJAX .then() callback is no longer a
		// direct result of this click as far as several browsers are
		// concerned (confirmed: Safari in particular silently blocks
		// it), with nothing on screen explaining why nothing
		// happened -- the exact "customer has to guess" dead end
		// this whole round exists to remove. Opening a blank tab
		// SYNCHRONOUSLY, inside the click handler itself, before any
		// async work starts, keeps it inside the browser's user-
		// gesture window; only its destination is set once the real
		// URL comes back from the server.
		//
		// CP2A-18 (owner-observed defect, live-reproduced): the
		// original CP2A-13 version of this line passed 'noopener' --
		// which is the ONE thing that made this entire pattern
		// impossible. Per spec (confirmed live, in a real browser,
		// not just read): window.open() returns null whenever
		// 'noopener' (or 'noreferrer', which implies it) is passed,
		// specifically BECAUSE noopener's whole purpose is to sever
		// any handle the opener could use to control the new window
		// -- there is no "fix" that keeps noopener AND later sets
		// pendingTab.location.href; the two are mutually exclusive
		// by design, not a bug to patch around. The result: EVERY
		// call that reached this line got a real blank tab (which
		// genuinely opens) but pendingTab was always null, so
		// neither the success branch's pendingTab.location.href
		// assignment below NOR the failure branch's pendingTab.close()
		// ever ran -- a permanently orphaned about:blank tab on
		// every single attempt, success or failure, in every
		// browser (this is standard-defined behavior, not
		// Safari-specific).
		//
		// noopener exists to stop a potentially-malicious or
		// attacker-influenced destination from reaching back into
		// the page that opened it (classic "reverse tabnabbing").
		// That threat model does not apply here: result.data.
		// connect_url is built entirely server-side, in
		// AICC_License_Client::initiate_connect(), from this site's
		// own fixed, operator-configured AICC_LICENSE_API_ENDPOINT
		// -- never from request input, never attacker-influenceable.
		// Dropping 'noopener' for this one, first-party-destination
		// call keeps a real, usable window handle for the
		// success/failure handling below, without reintroducing the
		// risk noopener defends against (there is no untrusted
		// destination here to defend against).
		var pendingTab = window.open('', '_blank');
		if (pendingTab) { try { pendingTab.opener = null; } catch (e) { /* the opened tab gets no window.opener */ } }
		return beginAttempt(btn, pendingTab);
	}

	// The async half of startAttempt(), taking the clicked button and
	// the ALREADY-OPEN blank tab explicitly. Split out so "Start over"
	// can open its tab synchronously inside its own click gesture,
	// then do an awaited server-side abandon, and still start the new
	// attempt: calling startAttempt(event) after an await is broken
	// twice over (event.currentTarget is null by then, and the
	// popup would no longer count as user-initiated).
	function beginAttempt(btn, pendingTab) {
		return withBusy(btn, function () {
			var ack = ackBox();
			return post('aicc_connect_start', ack && ack.checked ? { data_ack: '1' } : {}).then(function (result) {
				if (!result.success) {
					if (pendingTab) { pendingTab.close(); }
					status.textContent = (result.data && result.data.message) || S.couldNotStart;
					return;
				}
				stopPolling();
				showPending(result.data.token, result.data.connect_url);
				if (pendingTab) {
					pendingTab.location.href = result.data.connect_url;
					status.textContent = S.waitingInNewTab;
				} else {
					// Rare: even the synchronous open was blocked
					// (e.g. an aggressive browser extension). Never a
					// dead end regardless -- the pending state's own
					// "Continue setup" button (shown by showPending()
					// above) opens the SAME URL from a direct click,
					// which no popup blocker treats as indirect.
					status.textContent = S.newTabBlocked;
				}
				poll(result.data.token);
			}).catch(function () {
				if (pendingTab) { pendingTab.close(); }
				status.textContent = S.adminUnreachable;
			});
		});
	}

	startButton.addEventListener('click', startAttempt);
	if (existingButton) { existingButton.addEventListener('click', startAttempt); }
	// CP2A-11 fix: "Start over" is the explicit recovery action a
	// stuck "Waiting for approval…" state had no equivalent of --
	// abandons whichever token is currently pending (initiate_
	// connect() overwriting CONNECT_TOKEN_OPTION IS the abandon
	// LOCALLY; see its own comment) and opens a genuinely fresh
	// attempt.
	//
	// CP2A-19 (owner-observed defect, "prevent late payment from
	// connecting an abandoned attempt"): overwriting the LOCAL
	// token alone left the OLD token still fully live on the
	// Control Plane -- a customer who still had that first tab
	// open (the exact scenario Start Over exists for) could
	// complete it later and connect this store under whichever
	// account/plan that stale tab was showing, silently
	// overwriting the new attempt. Abandoning the old token
	// server-side FIRST closes that race at its source, the same
	// way the new Payment-awaiting-confirmation recovery action
	// does; proceeds to start a genuinely fresh attempt regardless
	// of whether that abandon call itself succeeds (a network
	// hiccup abandoning a not-yet-purchased token is a residual,
	// low-stakes gap, never a reason to block the merchant here).
	startOverButton.addEventListener('click', function (event) {
		var oldToken = app.dataset.pendingToken;
		if (!oldToken) {
			return startAttempt(event);
		}
		// Capture everything that is only valid DURING the click:
		// the button, and a blank tab opened inside the user gesture.
		var startOverBtn = event.currentTarget;
		var startOverTab = window.open('', '_blank');
		if (startOverTab) { try { startOverTab.opener = null; } catch (e) { /* the opened tab gets no window.opener */ } }
		status.textContent = S.openingAicc;
		// unpurchased: the Control Plane refuses (rather than
		// cancels) if a real order turns out to exist for this
		// token -- e.g. one placed after this page's polling gave
		// up. That is an explicit refusal, NOT a transport
		// failure: stop and show the real state instead of
		// quietly cancelling a purchase or opening a second
		// attempt next to it.
		return post('aicc_connect_abandon', { token: oldToken, unpurchased: '1' }).then(function (result) {
			if (result && !result.success && result.data && result.data.code) {
				if (startOverTab) { startOverTab.close(); }
				status.textContent = result.data.message || S.purchaseInProgress;
				setTimeout(function () { window.location.reload(); }, 1500);
				return;
			}
			return beginAttempt(startOverBtn, startOverTab);
		}, function () {
			/* best-effort on a transport failure -- see comment above */
			return beginAttempt(startOverBtn, startOverTab);
		});
	});

	// CP2A-11 fix: reopens the SAME pending attempt -- the other
	// half of the recovery this panel previously had no way to
	// offer. Never disabled: reopening a tab is safe to click any
	// number of times.
	continueButton.addEventListener('click', function () {
		if (app.dataset.pendingConnectUrl) {
			window.open(app.dataset.pendingConnectUrl, '_blank', 'noopener');
		}
		if (!isPolling && app.dataset.pendingToken) {
			pollStartedAt = 0;
			poll(app.dataset.pendingToken);
		}
	});

	// CP2A-12: an immediate, on-demand check -- the background poll
	// already covers this automatically, but a customer who just
	// paid and wants to know right now should never have to wait
	// out the ~2s interval or reload the page. Reuses poll()'s own
	// branching for every outcome rather than a second, slightly
	// different copy of that logic; withBusy() only gives brief
	// visual feedback that the click registered.
	checkStatusButton.addEventListener('click', function () {
		return withBusy(checkStatusButton, function () {
			status.textContent = S.checking;
			if (inFlight) {
				// A request is already on its way: queue a recheck for right after it instead of
				// discarding it (mashing the button must not make every response get thrown away).
				recheckRequested = true;
				return Promise.resolve();
			}
			stopPolling();
			poll(app.dataset.pendingToken);
			return Promise.resolve();
		});
	});

	// CP2A-19 (owner-observed defect): the one recovery exit "Payment
	// awaiting confirmation" previously had none of. A real
	// confirmation dialog is the "clear warning that the current
	// unpaid setup will be abandoned" this round requires -- cheap,
	// unmissable, and never fires for a merchant who only meant to
	// click Check status next to it. The actual safety decision
	// (whether this attempt can be abandoned at all) is made
	// server-side, in AICC_License_Client::abandon_connect() /
	// the Control Plane's own connect_abandon() -- this handler
	// only asks for confirmation and reports whatever comes back.
	pendingStartOverButton.addEventListener('click', function () {
		var confirmed = window.confirm(S.confirmStartOver);
		if (!confirmed) { return; }
		return withBusy(pendingStartOverButton, function () {
			status.textContent = S.startingOver;
			return post('aicc_connect_abandon', { token: app.dataset.pendingToken }).then(function (result) {
				if (!result.success) {
					status.textContent = (result.data && result.data.message) || S.startOverFailed;
					return;
				}
				showFresh();
				status.textContent = '';
			}).catch(function () {
				status.textContent = S.adminUnreachable;
			});
		});
	});

	// CP2A-12: the underlying order failed/was cancelled/was
	// refunded -- nothing left to protect (initiate_connect()'s own
	// active-purchase guard was already cleared server-side the
	// moment poll_connect() saw payment_failed), so this is exactly
	// a fresh attempt.
	tryAgainButton.addEventListener('click', startAttempt);

	// CP2A-10: auto-resume -- if this install already has a pending
	// connect attempt (the merchant clicked Connect AICC on an
	// earlier page load, possibly went and bought a plan, and is
	// now revisiting this page), silently resume polling right
	// away in the background. The pending-state markup above is
	// already visible with both actions enabled from the very
	// first render -- CP2A-11 fix: polling never blocks or
	// disables it.
	if (app.dataset.pendingToken) {
		poll(app.dataset.pendingToken);
	}

	// Returning to the tab (browsers throttle background timers heavily) re-checks at once and
	// restarts the polling budget, so a merchant who switched away to pay never has to click.
	function recheckOnReturn() {
		if (document.hidden || !app.dataset.pendingToken) { return; }
		if (inFlight) { recheckRequested = true; return; } // runs right after the request in flight
		stopPolling();
		poll(app.dataset.pendingToken);
	}
	document.addEventListener('visibilitychange', recheckOnReturn);
	window.addEventListener('focus', recheckOnReturn);
})();
