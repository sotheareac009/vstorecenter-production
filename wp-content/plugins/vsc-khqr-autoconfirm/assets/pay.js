(function () {
	'use strict';
	var root = document.getElementById('vsc-khqr');
	if (!root) return;
	var cfg = JSON.parse(root.getAttribute('data-config') || '{}');
	var t = cfg.i18n || {};
	var $ = function (s) { return root.querySelector(s); };
	var timerEl = $('.vk-timer'), msgEl = $('.vk-msg'), notice = $('.vk-notice'), fileEl = $('.vk-file');
	var offset = (cfg.state && cfg.state.now ? cfg.state.now * 1000 - Date.now() : 0); // server clock
	var expiresAt = (cfg.state && cfg.state.expiresAt) || 0;
	var done = false, pollTimer = null, busy = false;

	function url(base) { return base + (base.indexOf('?') < 0 ? '?' : '&') + 'key=' + encodeURIComponent(cfg.key) + '&_=' + Date.now(); }
	function msg(text, kind) {
		msgEl.textContent = text || '';
		msgEl.className = 'vk-msg' + (kind ? ' is-' + kind : '');
		msgEl.hidden = !text;
	}

	/* Countdown */
	function tick() {
		var left = Math.max(0, Math.round((expiresAt * 1000 - (Date.now() + offset)) / 1000));
		var m = Math.floor(left / 60), s = left % 60;
		timerEl.textContent = (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
		if (left === 0 && !done && !root.classList.contains('is-expired')) {
			root.classList.add('is-expired');
			msg(t.expired);
		}
	}
	tick();
	var countdown = setInterval(tick, 1000);

	/* Status */
	function apply(st) {
		if (!st || done) return;
		notice.hidden = !st.slipNeeded;
		if (st.status === 'paid' && st.redirect) {
			done = true;
			clearInterval(countdown);
			root.classList.remove('is-expired');
			root.classList.add('is-paid');
			$('.vk-wait-text').textContent = t.paid;
			timerEl.textContent = '';
			msg('');
			setTimeout(function () { window.location.href = st.redirect; }, 2000);
		} else if (st.status === 'review' && st.redirect) {
			done = true;
			msg(t.slipOk, 'ok');
			setTimeout(function () { window.location.href = st.redirect; }, 1800);
		} else if (st.status === 'cancelled' || st.status === 'failed') {
			done = true;
			msg(t.cancelled);
			if (st.redirect) setTimeout(function () { window.location.href = st.redirect; }, 1200);
		}
	}
	function poll() {
		if (done || busy) return;
		busy = true;
		fetch(url(cfg.statusUrl), { credentials: 'same-origin', cache: 'no-store' })
			.then(function (r) { return r.ok ? r.json() : null; })
			.then(apply)
			.catch(function () {})
			.then(function () { busy = false; });
	}
	apply(cfg.state);
	pollTimer = setInterval(function () {
		// Keep polling a few minutes past expiry for late alerts, then stop.
		if (Date.now() + offset > (expiresAt + 300) * 1000) { clearInterval(pollTimer); return; }
		poll();
	}, 3000);
	document.addEventListener('visibilitychange', function () { if (!document.hidden) poll(); });

	/* Modals */
	function open(name) { var m = root.querySelector('[data-modal="' + name + '"]'); if (m) { m.hidden = false; var b = m.querySelector('button'); if (b) b.focus(); } }
	function closeAll() { root.querySelectorAll('.vk-modal').forEach(function (m) { m.hidden = true; }); }
	root.querySelectorAll('.vk-modal').forEach(function (m) {
		m.addEventListener('click', function (e) { if (e.target === m) closeAll(); });
	});
	document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeAll(); });

	/* Share */
	function share() {
		var src = $('.vk-qr-img').src;
		fetch(src).then(function (r) { return r.blob(); }).then(function (blob) {
			var file = new File([blob], cfg.fileName || 'khqr.png', { type: 'image/png' });
			if (navigator.canShare && navigator.canShare({ files: [file] })) {
				return navigator.share({ files: [file], title: t.shareTitle, text: t.shareText }).catch(function (e) {
					if (e && e.name !== 'AbortError') open('big');
				});
			}
			open('big');
		}).catch(function () { open('big'); });
	}

	/* Cancel */
	function cancel() {
		var btn = root.querySelector('[data-vk="cancel-yes"]');
		btn.disabled = true;
		fetch(url(cfg.cancelUrl), { method: 'POST', credentials: 'same-origin', cache: 'no-store' })
			.then(function (r) { return r.json(); })
			.then(function (st) { closeAll(); apply(st); })
			.catch(function () { closeAll(); msg(t.error, 'err'); })
			.then(function () { btn.disabled = false; });
	}

	/* Slip upload */
	fileEl.addEventListener('change', function () {
		var f = fileEl.files && fileEl.files[0];
		fileEl.value = '';
		if (!f) return;
		if (['image/jpeg', 'image/png', 'image/webp'].indexOf(f.type) < 0 || f.size > cfg.maxBytes) { msg(t.slipBad, 'err'); return; }
		var fd = new FormData();
		fd.append('slip', f);
		msg(t.uploading);
		fetch(url(cfg.slipUrl), { method: 'POST', body: fd, credentials: 'same-origin', cache: 'no-store' })
			.then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
			.then(function (res) {
				if (!res.ok) { msg((res.j && res.j.error) || t.error, 'err'); return; }
				if (res.j.status !== 'paid') msg(t.slipOk, 'ok');
				apply(res.j);
			})
			.catch(function () { msg(t.error, 'err'); });
	});

	root.addEventListener('click', function (e) {
		var el = e.target.closest('[data-vk]');
		if (!el) return;
		var a = el.getAttribute('data-vk');
		if (a === 'share') share();
		else if (a === 'slip') fileEl.click();
		else if (a === 'cancel') open('cancel');
		else if (a === 'cancel-yes') cancel();
		else if (a === 'close') closeAll();
	});
})();
