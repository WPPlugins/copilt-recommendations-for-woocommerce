/**
 * Copilt Recommendations for WooCommerce: behaviour of the plugin's own admin page (floating tooltip, Insights/Overrides expand-collapse, confirm prompts).
 * Enqueued by AICC_Settings::enqueue_admin_page_assets(); moved from the inline block this page used to print. No server data is needed.
 */
(function () {
	/* Floating tooltip - position:fixed so it is never clipped by card
	   stacking contexts (opacity animation, transform, overflow, etc.). */
	var tip = document.createElement('div');
	tip.id = 'aicc-float-tip';
	tip.setAttribute('aria-hidden', 'true');
	var ts = tip.style;
	ts.position      = 'fixed';
	ts.zIndex        = '999999';
	ts.maxWidth      = '240px';
	ts.background    = '#2c3338';
	ts.color         = '#f0f1f2';
	ts.fontSize      = '11px';
	ts.fontWeight    = '400';
	ts.lineHeight    = '1.55';
	ts.padding       = '9px 12px';
	ts.borderRadius  = '6px';
	ts.pointerEvents = 'none';
	ts.whiteSpace    = 'normal';
	ts.wordWrap      = 'break-word';
	ts.boxShadow     = '0 4px 16px rgba(0,0,0,.2)';
	ts.display       = 'none';
	ts.textTransform = 'none';
	ts.letterSpacing = '0';
	document.body.appendChild(tip);

	function showTip(el) {
		var text = el.getAttribute('data-tip');
		if (!text) return;
		tip.textContent = text;
		tip.style.display = 'block';
		placeTip(el);
	}

	function placeTip(el) {
		var r  = el.getBoundingClientRect();
		var tw = tip.offsetWidth;
		var th = tip.offsetHeight;
		var vw = window.innerWidth;
		/* Centre above the icon; flip below if too close to the top edge. */
		var left = Math.round(r.left + r.width / 2 - tw / 2);
		var top  = r.top - th - 8;
		if (top < 8) { top = r.bottom + 8; }
		/* Clamp to viewport with 8px margin. */
		if (left < 8) { left = 8; }
		if (left + tw > vw - 8) { left = vw - tw - 8; }
		tip.style.left = left + 'px';
		tip.style.top  = top  + 'px';
	}

	function hideTip() { tip.style.display = 'none'; }

	/* K4 review finding (IMPORTANT): the only handlers below this
	   comment used to be mouseover/mouseout/focusin/focusout --
	   real hover, not tap. Touch access depended entirely on the
	   browser choosing to focus a tabindex'd <span> on tap, which
	   is not consistent across mobile browsers. A dedicated click
	   handler (fires for a real mouse click AND a touch tap in
	   every browser, unlike focus) guarantees touch access.
	   Deliberately idempotent with showTip() rather than a
	   toggle-to-hide: a tap's own event order is typically
	   focus -> click, so a toggle here would show-then-instantly-
	   hide on a single tap if focusin's showTip() already ran.
	   Hiding stays owned by focusout/mouseout/outside interaction. */
	document.addEventListener('click', function (e) {
		var el = e.target && e.target.closest && e.target.closest('.aicc-tip[data-tip]');
		if (el) { showTip(el); }
	});

	/* Event delegation - works for all .aicc-tip[data-tip] on the page. */
	document.addEventListener('mouseover', function (e) {
		var el = e.target && e.target.closest && e.target.closest('.aicc-tip[data-tip]');
		if (el) { showTip(el); }
	});
	document.addEventListener('mouseout', function (e) {
		var el = e.target && e.target.closest && e.target.closest('.aicc-tip[data-tip]');
		if (el) { hideTip(); }
	});
	document.addEventListener('focusin', function (e) {
		if (e.target && e.target.matches && e.target.matches('.aicc-tip[data-tip]')) {
			showTip(e.target);
		}
	});
	document.addEventListener('focusout', function (e) {
		if (e.target && e.target.matches && e.target.matches('.aicc-tip[data-tip]')) {
			hideTip();
		}
	});

	document.addEventListener('click', function (e) {
		// R2I addendum: the Merchant Overrides list reuses this
		// EXACT same expand/collapse mechanism (rather than a
		// second, near-identical handler) for its own "Show N More
		// Recommendation Overrides" reveal -- the handler already
		// only depends on generic aria-controls/data-show-text/
		// data-hide-text attributes, never anything Insights-
		// specific, so the one-selector extension below is the
		// whole change needed to support it.
		var btn = e.target && e.target.closest && e.target.closest('.aicc-insights-toggle, .aicc-overrides-toggle');
		if (!btn) { return; }

		var panelId = btn.getAttribute('aria-controls');
		var panel = panelId ? document.getElementById(panelId) : null;
		if (!panel) { return; }

		var expanded = btn.getAttribute('aria-expanded') === 'true';
		var showText = btn.getAttribute('data-show-text') || btn.textContent;
		var hideText = btn.getAttribute('data-hide-text') || 'Hide Insights';

		if (expanded) {
			btn.setAttribute('aria-expanded', 'false');
			btn.textContent = showText;
			panel.classList.remove('is-expanded');
			panel.setAttribute('aria-hidden', 'true');
			window.setTimeout(function () {
				if (btn.getAttribute('aria-expanded') === 'false') {
					panel.hidden = true;
				}
			}, 260);
			return;
		}

		panel.hidden = false;
		panel.setAttribute('aria-hidden', 'false');
		window.requestAnimationFrame(function () {
			panel.classList.add('is-expanded');
		});
		btn.setAttribute('aria-expanded', 'true');
		btn.textContent = hideText;
	});
}());

/* Confirm prompts. A link or button that carries data-aicc-confirm asks first and is cancelled when the merchant declines.
   One delegated handler instead of an inline onclick attribute; keyboard activation (Enter on a link, Space/Enter on a button) fires the same click event. */
(function () {
	document.addEventListener('click', function (event) {
		var target = event.target;
		if (!target || !target.closest) { return; }
		var el = target.closest('[data-aicc-confirm]');
		if (!el) { return; }
		var message = el.getAttribute('data-aicc-confirm') || '';
		if (message && !window.confirm(message)) {
			event.preventDefault();
			event.stopPropagation();
		}
	}, true);
}());
