/* global BR_CONFIG */
(function () {
	'use strict';

	var STAGE_TEXT = {
		queued: 'Ξεκινάμε…',
		body: 'Φτιάχνουμε το σώμα σου από τις διαστάσεις και τη φωτογραφία σου…',
		tryon: 'Σου φοράμε το νυφικό…',
		video: 'Ετοιμάζουμε την πασαρέλα σου. Μπορεί να πάρει 1–3 λεπτά, θα σου στείλουμε και email.'
	};
	var SHAPES = {
		hourglass: 'κλεψύδρα', pear: 'αχλάδι', inverted_triangle: 'ανεστραμμένο τρίγωνο',
		apple: 'μήλο', rectangle: 'ορθογώνιο'
	};
	var PARTS = { bust: 'το στήθος', waist: 'τη μέση', hips: 'τους γοφούς' };

	function api(path, opts) {
		opts = opts || {};
		opts.headers = Object.assign({ 'X-WP-Nonce': BR_CONFIG.nonce }, opts.headers || {});
		opts.credentials = 'same-origin';
		return fetch(BR_CONFIG.api + path, opts).then(function (r) {
			return r.json().then(function (body) {
				if (!r.ok) { throw new Error(body.message || 'Σφάλμα'); }
				return body;
			});
		});
	}

	function show(el, on) { if (el) { el.hidden = !on; } }

	function sizeText(p) {
		if (!p) { return ''; }
		var t = p.size ? 'Προτεινόμενο μέγεθος: EU ' + p.size + '.' : 'Για το μέγεθός σου θα σε βοηθήσουμε σε βιντεοκλήση.';
		if (p.deciding && PARTS[p.deciding]) { t += ' Το μέγεθος το καθορίζουν ' + PARTS[p.deciding] + ', τα υπόλοιπα προσαρμόζονται από τη μοδίστρα.'; }
		if (p.shape && SHAPES[p.shape]) { t += ' Σωματότυπος: ' + SHAPES[p.shape] + '.'; }
		return t;
	}

	function init(root) {
		var productId = parseInt(root.dataset.product, 10);
		var panel = root.querySelector('.br-panel');
		var form = root.querySelector('.br-form');
		var progress = root.querySelector('.br-progress');
		var result = root.querySelector('.br-result');
		var errorEl = root.querySelector('.br-error');
		var me = null;

		root.querySelector('.br-open').addEventListener('click', function () {
			show(panel, panel.hidden);
			if (!panel.hidden && BR_CONFIG.loggedIn && !me) { loadMe(); }
		});

		if (!form) { return; }

		function setError(msg) { errorEl.textContent = msg || ''; show(errorEl, !!msg); }

		function useSavedProfile(saved) {
			show(root.querySelector('.br-saved'), saved);
			show(root.querySelector('.br-new'), !saved);
			root.querySelectorAll('.br-new input').forEach(function (i) { i.required = !saved && i.name !== 'full_body'; });
		}

		function loadMe() {
			api('/me').then(function (data) {
				me = data;
				var rem = root.querySelector('.br-remaining');
				rem.textContent = data.remaining > 0
					? 'Σου απομένουν ' + data.remaining + ' δωρεάν πασαρέλες.'
					: 'Έχεις χρησιμοποιήσει τις δωρεάν πασαρέλες σου.';
				useSavedProfile(data.has_profile);
				var mine = (data.runs || []).filter(function (r) { return r.product_id === productId; })[0];
				if (mine && (mine.status === 'queued' || mine.status === 'running')) { poll(mine.id); }
				else if (mine && mine.status === 'done' && !mine.purged) { render(mine, data.profile); }
			}).catch(function (e) { setError(e.message); });
		}

		root.querySelector('.br-change').addEventListener('click', function () { useSavedProfile(false); });

		form.addEventListener('submit', function (ev) {
			ev.preventDefault();
			setError('');
			if (!form.reportValidity()) { return; }
			var faces = form.querySelector('input[name="faces[]"]');
			if (faces && faces.files.length > 3) { setError('Ανέβασε έως 3 φωτογραφίες προσώπου.'); return; }
			var btn = form.querySelector('.br-submit');
			btn.disabled = true;
			api('/runs', { method: 'POST', body: new FormData(form) })
				.then(function (run) { show(form, false); poll(run.id); })
				.catch(function (e) { setError(e.message); })
				.then(function () { btn.disabled = false; });
		});

		function poll(id) {
			show(progress, true);
			show(result, false);
			var tries = 0;
			(function tick() {
				api('/runs/' + id).then(function (run) {
					if (run.status === 'done') {
						show(progress, false);
						api('/me').then(function (d) { me = d; render(run, d.profile); });
						return;
					}
					if (run.status === 'failed') {
						show(progress, false);
						show(form, true);
						setError(run.error);
						return;
					}
					root.querySelector('.br-progress-text').textContent = STAGE_TEXT[run.status === 'queued' ? 'queued' : run.stage] || STAGE_TEXT.queued;
					tries += 1;
					setTimeout(tick, tries < 20 ? 4000 : 10000);
				}).catch(function () { setTimeout(tick, 10000); });
			})();
		}

		function render(run, profile) {
			var video = root.querySelector('.br-video');
			var img = root.querySelector('.br-image');
			if (run.video) { video.src = run.video; video.play().catch(function () {}); }
			show(video, !!run.video);
			if (run.image) { img.src = run.image; }
			show(img, !!run.image);
			root.querySelector('.br-size').textContent = sizeText(profile);
			show(result, true);
		}

		root.querySelector('.br-delete').addEventListener('click', function () {
			// No browser confirm(): a second click confirms instead.
			var btn = this;
			if (!btn.dataset.armed) {
				btn.dataset.armed = '1';
				btn.textContent = 'Πάτα ξανά για οριστική διαγραφή';
				return;
			}
			api('/me', { method: 'DELETE' }).then(function () {
				btn.textContent = 'Οι φωτογραφίες και τα βίντεό σου διαγράφηκαν.';
				btn.disabled = true;
				show(result, false);
				show(form, true);
				useSavedProfile(false);
			}).catch(function (e) { setError(e.message); });
		});
	}

	document.querySelectorAll('.br-runway').forEach(init);
})();
