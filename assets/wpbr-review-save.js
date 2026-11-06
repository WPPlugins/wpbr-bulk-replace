/*
 * Review screen: save only the rows that changed, a few dozen at a time.
 *
 * WHY: the old Save posted every row's fields in one form, so a big batch crossed PHP's max_input_vars and PHP quietly dropped the tail.
 * The server refused the partial save (nothing was lost) but a large batch could not be saved at all. This script sends changed rows only,
 * in small sequential requests.
 *
 * THE RULE THIS FILE KEEPS: a row that is not sent is UNCHANGED. It never means cleared, reset, deleted or skipped. Every row that is sent
 * carries all of its editable fields (match, status, rename, notes), including empty ones the person emptied on purpose, because the server
 * saves exactly what it is given for a row it is given.
 *
 * It never falls back to submitting the whole form. If a request fails, the edits stay on the page, the message says how far it got, and a
 * Retry button sends the rest.
 */
(function () {
	'use strict';

	var cfg = window.wpbrReviewSave;
	var form = document.getElementById('wpbr_review_form');
	if (!cfg || !form) { return; }

	var L = cfg.labels || {};
	var statusEl = document.getElementById('wpbr_save_status');
	var picksField = document.getElementById('wpbr_manual_picks_json');
	var busy = false;
	var successes = 0;
	var seed = Math.random().toString(36).slice(2, 8);
	var snap = {};

	function fmt(s) {
		var args = Array.prototype.slice.call(arguments, 1);
		return String(s || '').replace(/\{(\d+)\}/g, function (m, i) { return args[+i] === undefined ? m : args[+i]; });
	}

	function parts(tr) {
		return {
			post: tr.querySelector('.wpbr-combo-hidden'),
			status: tr.querySelector('.wpbr-status-select'),
			rename: tr.querySelector('.wpbr-rename-input'),
			notes: tr.querySelector('input[name^="notes["]')
		};
	}

	function values(tr) {
		var p = parts(tr);
		return {
			post: p.post ? p.post.value : '',
			status: p.status ? p.status.value : '',
			rename: p.rename ? p.rename.value : '',
			notes: p.notes ? p.notes.value : ''
		};
	}

	function rowsInForm() {
		return Array.prototype.slice.call(form.querySelectorAll('tr[data-item-id]'));
	}

	// The starting state of EVERY row, taken once from the page as it was drawn - not only the rows on the current page of the table.
	function takeSnapshot() {
		snap = {};
		rowsInForm().forEach(function (tr) {
			var p = parts(tr);
			snap[tr.dataset.itemId] = {
				v: values(tr),
				held: tr.dataset.status === 'needs_attention',
				// A rename the screen suggested but the batch never stored: saving must store it (the replace step reads the stored name).
				suggested: !!(p.rename && p.rename.dataset.suggested === '1')
			};
		});
	}

	function picks() {
		var out = {};
		try {
			var list = picksField && picksField.value ? JSON.parse(picksField.value) : [];
			(list || []).forEach(function (id) { out[String(id)] = true; });
		} catch (e) { /* an unreadable list is no picks */ }
		return out;
	}

	function writePicks(map) {
		if (picksField) { picksField.value = JSON.stringify(Object.keys(map)); }
	}

	// Rows whose editable values differ from the starting state, or that were placed by hand. Changed then changed back is not a change.
	// skipId: a row that is about to be removed; its edits are not worth saving.
	function collectDirty(skipId) {
		var chosen = picks();
		var out = [];
		rowsInForm().forEach(function (tr) {
			var id = tr.dataset.itemId;
			var s = snap[id];
			if (!s || s.held || (skipId && String(skipId) === String(id))) { return; }
			var v = values(tr);
			var changed = v.post !== s.v.post || v.status !== s.v.status || v.rename !== s.v.rename || v.notes !== s.v.notes;
			if (!changed && !chosen[id] && !s.suggested) { return; }
			out.push({
				id: parseInt(id, 10),
				post_id: v.post,
				status: v.status,
				rename_to: v.rename,
				notes: v.notes,
				manual_pick: !!chosen[id],
				touched: changed || !!chosen[id],   // edited or picked by the person; false when the row is only here because a suggested file name was shown
				base_rev: tr.dataset.rev || ''
			});
		});
		return out;
	}

	function say(text, kind, withRetry) {
		if (!statusEl) { return; }
		statusEl.textContent = '';
		statusEl.className = 'wpbr-save-status' + (kind ? ' is-' + kind : '');
		var span = document.createElement('span');
		span.textContent = text;
		statusEl.appendChild(span);
		if (withRetry) {
			var b = document.createElement('button');
			b.type = 'button';
			b.className = 'button button-small';
			b.textContent = withRetry.label;
			b.style.marginLeft = '8px';
			b.addEventListener('click', withRetry.fn);
			statusEl.appendChild(b);
			b.focus();
		}
	}

	function lock(on) {
		busy = on;
		form.setAttribute('aria-busy', on ? 'true' : 'false');
		Array.prototype.slice.call(form.querySelectorAll('[data-wpbr-save-lock]')).forEach(function (b) { b.disabled = on; });
	}

	function hash(str) {
		var h = 5381, i = str.length;
		while (i) { h = (h * 33) ^ str.charCodeAt(--i); }
		return (h >>> 0).toString(36);
	}

	// One literal per endpoint, so a rename on either side is caught by the AJAX wiring test.
	var ACTION = {
		chunk: function (b) { b.append('action', 'wpbr_save_review_chunk'); },
		template: function (b) { b.append('action', 'wpbr_review_apply_template'); },
		rematch: function (b) { b.append('action', 'wpbr_review_rematch'); }
	};

	function post(setAction, params) {
		var body = new URLSearchParams();
		setAction(body);
		Object.keys(params).forEach(function (k) { body.append(k, params[k]); });
		body.append('nonce', cfg.nonce);
		body.append('batch_id', cfg.batch);
		body.append('client_version', cfg.version);
		return fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) {
			return r.text().then(function (t) {
				var j = null;
				try { j = JSON.parse(t); } catch (e) { /* not JSON: handled below */ }
				if (!j) { throw new Error('bad-response'); }
				return j;
			});
		});
	}

	function applyRow(id, rowState) {
		var tr = form.querySelector('tr[data-item-id="' + id + '"]');
		if (!tr || !rowState) { return; }
		var p = parts(tr);
		if (p.status) {
			var has = Array.prototype.some.call(p.status.options, function (o) { return o.value === rowState.status; });
			if (has) { p.status.value = rowState.status; }
		}
		if (p.rename && p.rename.value !== rowState.rename_to) { p.rename.value = rowState.rename_to; }
		if (p.notes && p.notes.value !== rowState.notes) { p.notes.value = rowState.notes; }
		tr.dataset.status = rowState.status;
		tr.dataset.postId = rowState.post_id;
		tr.dataset.rev = rowState.rev;
		if (p.rename) { p.rename.removeAttribute('data-suggested'); }
		snap[id] = { v: values(tr), held: rowState.status === 'needs_attention', suggested: false };
	}

	// Saves every changed row. Resolves {ok, saved, total, problems, failedAt}. Never sends an unchanged row.
	async function saveDirty(skipId) {
		var dirty = collectDirty(skipId);
		if (!dirty.length) { return { ok: true, saved: 0, total: 0, problems: [] }; }
		var size = Math.max(1, cfg.chunk || 50);
		var total = dirty.length, done = 0, saved = 0, problems = [], chosen = picks();
		var runId = 'r' + seed + Date.now().toString(36);   // names this whole press of Save for the Activity Log
		for (var i = 0; i < dirty.length; i += size) {
			var part = dirty.slice(i, i + size);
			say(fmt(L.saving, done, total), 'working');
			var payload = JSON.stringify({ rows: part });
			var res;
			try {
				res = await post(ACTION.chunk, { chunk_id: 'c' + seed + successes + '-' + hash(cfg.batch + payload), run_id: runId, payload: payload });
			} catch (err) {
				return { ok: false, saved: saved, total: total, problems: problems, failedAt: done, reason: L.network };
			}
			if (!res.success) {
				var d = res.data || {};
				return { ok: false, saved: saved, total: total, problems: problems, failedAt: done, reason: d.message || L.failed, stale: d.code === 'stale_page' };
			}
			successes++;
			(res.data.results || []).forEach(function (r) {
				if (r.result === 'saved' || r.result === 'unchanged') {
					applyRow(r.id, r.row);
					delete chosen[String(r.id)];
					saved++;
				} else {
					problems.push(r);
				}
			});
			writePicks(chosen);
			done += part.length;
		}
		if (window.wpbrAfterSave) { window.wpbrAfterSave(); }   // the page may be showing one conflict group that this save resolved
		return { ok: true, saved: saved, total: total, problems: problems };
	}

	function problemText(problems) {
		var by = { held: 0, changed_elsewhere: 0, other: 0 };
		problems.forEach(function (p) {
			if (p.reason === 'held') { by.held++; } else if (p.reason === 'changed_elsewhere') { by.changed_elsewhere++; } else { by.other++; }
		});
		var bits = [];
		if (by.changed_elsewhere) { bits.push(fmt(L.changedElsewhere, by.changed_elsewhere)); }
		if (by.held) { bits.push(fmt(L.held, by.held)); }
		if (by.other) { bits.push(fmt(L.other, by.other)); }
		return bits.join(' ');
	}

	function reportFailure(r, again) {
		var text = fmt(L.partial, r.saved, r.total) + ' ' + (r.reason || L.failed);
		if (r.stale) {
			say(text, 'error', { label: L.reload, fn: function () { window.location.reload(); } });
		} else {
			say(text, 'error', { label: L.retry, fn: again });
		}
	}

	function reportProblems(r) {
		say(fmt(L.partial, r.saved, r.total) + ' ' + problemText(r.problems), 'error', { label: L.reload, fn: function () { window.location.reload(); } });
	}

	function flashAndReload(text) {
		try { window.sessionStorage.setItem('wpbrReviewFlash', text); } catch (e) { /* storage blocked: the page just reloads */ }
		window.location.reload();
	}

	async function clickSave() {
		if (busy) { return; }
		lock(true);
		var r = await saveDirty();
		lock(false);
		if (!r.ok) { return reportFailure(r, clickSave); }
		if (r.problems.length) { return reportProblems(r); }
		say(r.total === 0 ? L.nothing : (r.saved === 1 ? L.savedOne : fmt(L.savedMany, r.saved)), 'ok');
	}

	async function clickRematch() {
		if (busy) { return; }
		lock(true);
		var r = await saveDirty();
		if (!r.ok) { lock(false); return reportFailure(r, clickRematch); }
		if (r.problems.length) { lock(false); return reportProblems(r); }
		say(L.rematching, 'working');
		try {
			var res = await post(ACTION.rematch, { confirmed: 'rerun_matching' });
			if (!res.success) { lock(false); return say((res.data && res.data.message) || L.failed, 'error', { label: L.retry, fn: clickRematch }); }
			flashAndReload((r.saved ? (r.saved === 1 ? L.savedOne : fmt(L.savedMany, r.saved)) + ' ' : '') + res.data.message);
		} catch (err) {
			lock(false);
			say(L.network, 'error', { label: L.retry, fn: clickRematch });
		}
	}

	async function clickTemplate(template) {
		if (busy) { return; }
		lock(true);
		var r = await saveDirty();
		if (!r.ok) { lock(false); return reportFailure(r, function () { clickTemplate(template); }); }
		if (r.problems.length) { lock(false); return reportProblems(r); }
		var after = 0, applied = 0;
		try {
			for (;;) {
				say(fmt(L.templating, applied), 'working');
				var res = await post(ACTION.template, { template: template, after: after });
				if (!res.success) { lock(false); return say((res.data && res.data.message) || L.failed, 'error', { label: L.retry, fn: function () { clickTemplate(template); } }); }
				applied += res.data.applied;
				after = res.data.next_after;
				if (res.data.done) { break; }
			}
		} catch (err) {
			lock(false);
			return say(L.network, 'error', { label: L.retry, fn: function () { clickTemplate(template); } });
		}
		flashAndReload(fmt(L.templated, applied));
	}

	function submitterValue(e) {
		var s = e.submitter || document.activeElement;
		if (s && s.form === form && s.name === 'wpbr_sub') { return s.value; }
		return '';
	}

	form.addEventListener('submit', function (e) {
		var sub = submitterValue(e);
		if (sub === '') {
			e.preventDefault();
			clickSave();
			return;
		}
		if (sub === 'rerun_matching') {
			e.preventDefault();
			// The dialog's Confirm names the action it confirmed; read now, before anything asynchronous.
			var mark = form.querySelector('input[name="wpbr_confirmed"]');
			if (!mark || mark.value !== 'rerun_matching') { return say(L.notConfirmed, 'error'); }
			clickRematch();
			return;
		}
		if (sub === 'apply_template') {
			e.preventDefault();
			var t = document.getElementById('wpbr_rename_template');
			var template = t ? t.value.trim() : '';
			if (!template) { say(L.needTemplate, 'error'); if (t) { t.focus(); } return; }
			clickTemplate(template);
			return;
		}
		if (e.submitter && e.submitter.id === 'wpbr_row_delete_proxy') {
			// A trash button on a row: it pressed the hidden Delete button, and the dialog's Confirm has just submitted. Save the other pending edits first
			// (and stop if they cannot be saved), then post ONLY this row to the same Delete the toolbar uses.
			if (e.submitter.dataset.saved !== '1') {
				e.preventDefault();
				var ok = form.querySelector('input[name="wpbr_confirmed"]');
				if (!ok || ok.value !== 'delete_selected') { return say(L.rowDeleteNoConf, 'error'); }
				removeRowAfterSaving(e.submitter);
				return;
			}
			e.submitter.dataset.saved = '';
			prepareSelectionPost([e.submitter.dataset.rowId]);
			return;
		}
		prepareSelectionPost();
	});

	async function removeRowAfterSaving(proxy) {
		if (busy) { return; }
		var rowId = proxy.dataset.rowId;
		lock(true);
		var r = await saveDirty(rowId);
		lock(false);
		if (!r.ok || r.problems.length) {
			say(L.rowDeleteStop, 'error');
			return;
		}
		// The dialog clears its confirmation as soon as it submits; this submit is the continuation of the same confirmed click.
		var mark = form.querySelector('input[name="wpbr_confirmed"]');
		if (!mark) { mark = document.createElement('input'); mark.type = 'hidden'; mark.name = 'wpbr_confirmed'; form.appendChild(mark); }
		mark.value = 'delete_selected';
		proxy.dataset.saved = '1';
		form.requestSubmit(proxy);
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest ? e.target.closest('.wpbr-row-delete') : null;
		if (!btn || btn.disabled || busy) { return; }
		e.preventDefault();
		var proxy = document.getElementById('wpbr_row_delete_proxy');
		if (!proxy) { return; }
		if (!form.requestSubmit) { say(L.rowDeleteOld, 'error'); return; }   // a browser from before 2022: use the tick box and Delete
		proxy.wpbrOpener = btn;
		proxy.dataset.rowId = btn.dataset.itemId;
		proxy.dataset.saved = '';
		proxy.setAttribute('data-wpbr-confirm-title', String(L.rowDeleteTitle || '').replace('%s', btn.dataset.filename));
		proxy.setAttribute('data-wpbr-confirm', L.rowDeleteBody || '');
		proxy.click();
	});

	// Selection actions (skip, confirm new, delete, combine) need only the ticked rows. Posting one field per row and one per ticked box is
	// what ran into max_input_vars, and a truncated list of ticked boxes would act on part of the selection. So the ticked ids travel as ONE
	// comma-separated field plus their count; the server refuses the action if the two disagree. Disabled fields are not submitted; they are
	// enabled again before anything can be seen (the page reloads, or the submit is cancelled).
	function prepareSelectionPost(onlyIds) {
		var checks = Array.prototype.slice.call(form.querySelectorAll('input[name="item_ids[]"]:checked'));
		var ids = onlyIds || checks.map(function (c) { return c.value; });
		['wpbr_item_ids_csv', 'wpbr_selected_count'].forEach(function (n) {
			var old = form.querySelector('input[name="' + n + '"]');
			if (old) { old.parentNode.removeChild(old); }
		});
		var add = function (n, v) {
			var h = document.createElement('input');
			h.type = 'hidden'; h.name = n; h.value = v;
			form.appendChild(h);
		};
		add('wpbr_item_ids_csv', ids.join(','));
		add('wpbr_selected_count', String(ids.length));
		var fields = Array.prototype.slice.call(form.querySelectorAll('input[name^="post_id["], input[name^="rename_to["], input[name^="notes["], select[name^="status["], input[name="expected_rows"], input[name="item_ids[]"]'));
		fields.forEach(function (f) { f.disabled = true; });
		window.setTimeout(function () { fields.forEach(function (f) { f.disabled = false; }); }, 0);
	}
	cfg.prepareSelectionPost = prepareSelectionPost;

	// Enter inside a text box would submit with the first submit button in the form (a toolbar action). Enter means "save what I typed".
	form.addEventListener('keydown', function (e) {
		var t = e.target;
		if (e.key === 'Enter' && t && t.tagName === 'INPUT' && t.type === 'text') {
			e.preventDefault();
			clickSave();
		}
	});

	try {
		var flash = window.sessionStorage.getItem('wpbrReviewFlash');
		if (flash) {
			window.sessionStorage.removeItem('wpbrReviewFlash');
			say(flash, 'ok');
		}
	} catch (e) { /* storage blocked */ }

	takeSnapshot();
}());
