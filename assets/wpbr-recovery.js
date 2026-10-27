/*
 * Retry restore on the batch screen (see includes/recovery-panel.php).
 * Every string shown comes from window.wpbrRecovery.labels or from the server's reply; nothing here
 * writes markup, so a file name or a message cannot become HTML.
 */
(function () {
	'use strict';
	var cfg = window.wpbrRecovery;
	var box = document.getElementById('wpbr-recovery');
	if (!cfg || !box) { return; }
	var L = cfg.labels;

	function post(f, data) {
		Object.keys(data).forEach(function (k) { f.append(k, data[k]); });
		f.append('nonce', cfg.nonce);
		f.append('batch_id', cfg.batch);
		return fetch(cfg.ajax, { method: 'POST', credentials: 'same-origin', body: f }).then(function (r) { return r.json(); });
	}
	function say(out, text) {
		var p = document.createElement('p');
		p.textContent = text;
		out.appendChild(p);
	}
	function button(label, fn) {
		var b = document.createElement('button');
		b.type = 'button';
		b.className = 'button';
		b.textContent = label;
		b.addEventListener('click', fn);
		return b;
	}
	function restore(row, extra) {
		var out = row.querySelector('.wpbr-recovery-out');
		out.textContent = L.working;
		var d = { item_id: row.dataset.item };
		Object.keys(extra || {}).forEach(function (k) { d[k] = extra[k]; });
		var f = new URLSearchParams();
		f.append('action', 'wpbr_retry_restore');
		post(f, d).then(function (j) {
			out.textContent = '';
			if (!j.success) { say(out, L.failed); return; }
			say(out, j.data.message);
			if (j.data.result === 'success') { setTimeout(function () { location.reload(); }, 1500); }
		}).catch(function () { out.textContent = L.failed; });
	}
	box.querySelectorAll('.wpbr-recovery-row').forEach(function (row) {
		row.querySelector('.wpbr-recovery-check').addEventListener('click', function () {
			var out = row.querySelector('.wpbr-recovery-out');
			out.textContent = L.working;
			var f = new URLSearchParams();
			f.append('action', 'wpbr_retry_inspect');
			post(f, { item_id: row.dataset.item }).then(function (j) {
				out.textContent = '';
				if (!j.success) { say(out, L.failed); return; }
				var s = j.data;
				if (!s.ok) { say(out, s.message); return; }
				if (s.needs_confirmation) {
					var fp = s.fingerprint || {};
					say(out, L.unexpected);
					say(out, L.size + ': ' + fp.size + ' · sha256 ' + fp.sha256);
					out.appendChild(button(L.confirm, function () { restore(row, { fp_sha256: fp.sha256, fp_size: fp.size, fp_mtime: fp.mtime }); }));
					return;
				}
				if (s.choice_required) {
					say(out, L.replacement);
					out.appendChild(button(L.keep, function () { restore(row, { choice: 'keep' }); }));
					out.appendChild(button(L.restoreit, function () { restore(row, { choice: 'restore' }); }));
					return;
				}
				restore(row, {});
			}).catch(function () { out.textContent = L.failed; });
		});
	});
})();
