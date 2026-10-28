/*
 * The tabs on the Settings screen (see wpbr_render_settings_page() in includes/admin-settings.php).
 *
 * The page is complete without this file: every panel is in the document, the active one chosen by the server from ?tab=, and every
 * control names the one settings form with form="wpbr-settings-form". All this adds is switching between panels, keeping the address
 * in step, and looking after the Save bar. It never removes a control from the page and never builds a request: Save is the browser
 * submitting that form, so what is posted is whatever the controls hold, hidden panels included.
 *
 * Nothing here writes markup; the few sentences it shows come from window.wpbrSettingsTabs.
 */
(function () {
	'use strict';

	var root = document.getElementById('wpbr-settings');
	var form = document.getElementById('wpbr-settings-form');
	if (!root || !form) { return; }
	var cfg = window.wpbrSettingsTabs || {};
	root.classList.add('wpbr-js');

	var list = root.querySelector('.wpbr-tabs__list');
	var strip = root.querySelector('.wpbr-tabs');
	var tabs = [].slice.call(root.querySelectorAll('[role="tab"]'));
	var bar = root.querySelector('[data-bar]');
	var stateText = bar && bar.querySelector('.wpbr-savebar__state');
	var discard = bar && bar.querySelector('[data-discard]');
	var saveButton = bar && bar.querySelector('button[type="submit"]');

	function slugOf(tab) { return tab.id.replace(/^wpbr-tab-/, ''); }
	function tabFor(slug) { return document.getElementById('wpbr-tab-' + slug); }
	function panelFor(slug) { return document.getElementById('wpbr-panel-' + slug); }
	function currentTab() {
		for (var i = 0; i < tabs.length; i++) {
			if (tabs[i].getAttribute('aria-selected') === 'true') { return tabs[i]; }
		}
		return tabs[0];
	}

	// ---- the strip ----------------------------------------------------------------------------------------------------------------

	function updateMore() {
		if (!list || !strip) { return; }
		strip.classList.toggle('wpbr-tabs--more', list.scrollWidth - list.clientWidth - list.scrollLeft > 1);
	}

	// Instant, not animated, so there is nothing to switch off for people who ask for less motion.
	function scrollTabIntoView(tab) {
		if (!list) { return; }
		var l = list.getBoundingClientRect();
		var t = tab.getBoundingClientRect();
		var room = 44; // The fade on the right edge.
		if (t.left < l.left) {
			list.scrollLeft -= (l.left - t.left) + 8;
		} else if (t.right > l.right - room) {
			list.scrollLeft += (t.right - l.right) + room;
		}
		updateMore();
	}

	function setAddress(slug, keepHash) {
		try {
			var url = new URL(window.location.href);
			url.searchParams.set('tab', slug);
			if (!keepHash) { url.hash = ''; }
			window.history.replaceState(window.history.state, '', url.toString());
		} catch (e) { /* An address that cannot be rewritten is still a working page. */ }
	}

	/**
	 * Show one panel and hide the rest. The others stay in the document, so their controls still belong to the form.
	 * opts.keepHash: leave the #fragment in the address (an element anchor is pending). opts.address: false to leave the address alone.
	 */
	function select(slug, opts) {
		opts = opts || {};
		var target = tabFor(slug);
		if (!target) { return null; }
		tabs.forEach(function (tab) {
			var on = (tab === target);
			tab.setAttribute('aria-selected', on ? 'true' : 'false');
			tab.setAttribute('tabindex', on ? '0' : '-1');
			var panel = panelFor(slugOf(tab));
			if (panel) { panel.hidden = !on; }
		});
		var shown = panelFor(slug);
		if (bar) { bar.hidden = !!(shown && shown.hasAttribute('data-no-bar')); }
		scrollTabIntoView(target);
		if (opts.address !== false) { setAddress(slug, opts.keepHash); }
		return shown;
	}

	list && list.addEventListener('click', function (e) {
		var tab = e.target.closest ? e.target.closest('[role="tab"]') : null;
		if (!tab || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
		e.preventDefault(); // A modified click is left alone so the link still opens in a new tab.
		select(slugOf(tab));
		tab.focus();
	});

	list && list.addEventListener('keydown', function (e) {
		var tab = e.target.closest ? e.target.closest('[role="tab"]') : null;
		if (!tab || e.altKey || e.ctrlKey || e.metaKey) { return; }
		var i = tabs.indexOf(tab);
		var next = -1;
		if (e.key === 'ArrowRight') { next = (i + 1) % tabs.length; }
		else if (e.key === 'ArrowLeft') { next = (i - 1 + tabs.length) % tabs.length; }
		else if (e.key === 'Home') { next = 0; }
		else if (e.key === 'End') { next = tabs.length - 1; }
		else if (e.key === ' ' || e.key === 'Spacebar') { e.preventDefault(); select(slugOf(tab)); return; }
		if (next < 0) { return; }
		e.preventDefault();
		tabs[next].focus();
		select(slugOf(tabs[next]));
	});

	list && list.addEventListener('scroll', updateMore);
	window.addEventListener('resize', updateMore);

	// ---- addresses that point inside the page ---------------------------------------------------------------------------------------

	/**
	 * A link to an element (#wpbr-storage, #wpbr_delete_data_help, #license ...) opens the panel that holds it. The browser cannot scroll
	 * to something inside a hidden panel, so this shows the panel first and then scrolls itself.
	 */
	function resolveHash(initial) {
		var id = '';
		try { id = decodeURIComponent(window.location.hash.replace(/^#/, '')); } catch (e) { id = ''; }
		if (!id) { return; }
		var el = document.getElementById(id);
		if (!el || !root.contains(el)) { return; }
		var own = el.getAttribute('role') === 'tab' ? el.id.replace(/^wpbr-tab-/, '')
			: (el.getAttribute('role') === 'tabpanel' ? el.getAttribute('data-tab') : '');
		if (own) {
			// The link was to a tab itself: show it and tidy the address; there is nothing further to scroll to.
			select(own);
			return;
		}
		var panel = el.closest('[role="tabpanel"]');
		if (!panel) { return; }
		select(panel.getAttribute('data-tab'), { keepHash: true });
		el.scrollIntoView();
		if (!initial) { panel.focus({ preventScroll: true }); }
	}

	window.addEventListener('hashchange', function () { resolveHash(false); });

	// ---- unsaved changes -------------------------------------------------------------------------------------------------------------

	function controls() {
		// form.elements includes the controls that name this form with form="", wherever they sit in the page.
		return [].slice.call(form.elements).filter(function (c) {
			return c.name && c.type !== 'hidden' && c.type !== 'submit' && c.type !== 'button' && !c.disabled;
		});
	}

	function isDirty(c) {
		if (c.type === 'checkbox' || c.type === 'radio') { return c.checked !== c.defaultChecked; }
		if (c.tagName === 'SELECT') {
			return [].some.call(c.options, function (o) { return o.selected !== o.defaultSelected; });
		}
		return c.value !== c.defaultValue;
	}

	function dirtySlugs() {
		var found = [];
		controls().forEach(function (c) {
			if (!isDirty(c)) { return; }
			var panel = c.closest('[role="tabpanel"]');
			var slug = panel && panel.getAttribute('data-tab');
			if (slug && found.indexOf(slug) < 0) { found.push(slug); }
		});
		return found;
	}

	var lastSaid = 0;
	var pending = null;
	var message = null; // A message that outranks the dirty text until the next change (a field that needs fixing).

	function say(text) { if (stateText) { stateText.textContent = text; } }

	function labelOf(slug) {
		var tab = tabFor(slug);
		var label = tab && tab.querySelector('.wpbr-tab__label');
		return label ? label.textContent : slug;
	}

	function sayState() {
		pending = null;
		lastSaid = Date.now();
		var slugs = dirtySlugs();
		if (message) { say(message); return; }
		say(slugs.length
			? String(cfg.dirty || '%s').replace('%s', slugs.map(labelOf).join(', '))
			: (cfg.clean || ''));
	}

	function refresh() {
		var slugs = dirtySlugs();
		tabs.forEach(function (tab) {
			var dot = tab.querySelector('.wpbr-tab__dot');
			if (dot) { dot.hidden = slugs.indexOf(slugOf(tab)) < 0; }
		});
		if (discard) { discard.hidden = !slugs.length; }
		// The live region changes at most once a second, so typing does not become a stream of announcements.
		var wait = 1000 - (Date.now() - lastSaid);
		if (wait <= 0) { sayState(); }
		else if (!pending) { pending = window.setTimeout(sayState, wait); }
	}

	function onEdit(e) {
		if (!e.target || e.target.form !== form) { return; }
		message = null;
		refresh();
	}
	root.addEventListener('input', onEdit);
	root.addEventListener('change', onEdit);

	discard && discard.addEventListener('click', function () {
		controls().forEach(function (c) {
			if (c.type === 'checkbox' || c.type === 'radio') { c.checked = c.defaultChecked; }
			else if (c.tagName === 'SELECT') { [].forEach.call(c.options, function (o) { o.selected = o.defaultSelected; }); }
			else { c.value = c.defaultValue; }
		});
		message = null;
		lastSaid = 0;
		refresh();
	});

	// Leaving with edits that were not saved. Saving is the one way out that does not ask; an action button elsewhere on the page does,
	// because it posts a different form and the edits would be lost.
	var submitting = false;
	window.addEventListener('beforeunload', function (e) {
		if (submitting || !dirtySlugs().length) { return; }
		e.preventDefault();
		e.returnValue = '';
	});

	// On the document, in the bubbling phase, so any other handler has had its chance to cancel the submit first.
	document.addEventListener('submit', function (e) {
		if (e.target !== form || e.defaultPrevented) { return; }
		submitting = true;
		say(cfg.saving || '');
		if (bar) { bar.setAttribute('aria-busy', 'true'); }
		// After the event, so the button is still there to submit with.
		window.setTimeout(function () { if (saveButton) { saveButton.disabled = true; } }, 0);
	});

	// Back to a page that was kept: it is as it was left, not mid-save.
	window.addEventListener('pageshow', function (e) {
		if (!e.persisted) { return; }
		submitting = false;
		if (bar) { bar.removeAttribute('aria-busy'); }
		if (saveButton) { saveButton.disabled = false; }
		lastSaid = 0;
		refresh();
	});

	// ---- a field that is wrong on a tab that is not showing ----------------------------------------------------------------------
	//
	// The browser checks every control, shown or not, before it submits. For a control inside a hidden panel it can neither focus nor
	// explain, so it logs "not focusable" and Save appears to do nothing. Show the panel the first bad field is in, put focus on it and
	// let the browser say what is wrong.
	var handling = false;
	document.addEventListener('invalid', function (e) {
		var c = e.target;
		if (!c || c.form !== form || handling) { return; }
		handling = true; // The rest of the bad fields report in this same pass; the first one wins.
		var panel = c.closest('[role="tabpanel"]');
		if (panel && panel.hidden) { select(panel.getAttribute('data-tab')); }
		var named = c.labels && c.labels[0] ? c.labels[0].textContent : (c.name || '');
		message = String(cfg.fix || '%s').replace('%s', named.replace(/\s+/g, ' ').trim());
		say(message);
		window.setTimeout(function () {
			c.focus();
			// reportValidity() fires `invalid` again, synchronously, on this same control. The guard stays up until it has returned, or
			// the handler would take that event for a new failed Save, queue another report and go round for ever.
			try {
				if (c.reportValidity) { c.reportValidity(); }
			} finally {
				handling = false;
			}
		}, 0);
	}, true);

	// ---- start ---------------------------------------------------------------------------------------------------------------------

	tabs.forEach(function (tab) {
		tab.setAttribute('tabindex', tab.getAttribute('aria-selected') === 'true' ? '0' : '-1');
	});
	var start = currentTab();
	if (start) { scrollTabIntoView(start); }
	updateMore();
	resolveHash(true);
}());
