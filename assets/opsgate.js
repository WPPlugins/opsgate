/* OpsGate screen. It shows the views WordPress returns and sends an action only when the administrator uses a control. */
(function () {
	'use strict';
	var set = window.opsgateScreen, view = document.getElementById('opsgate-view'), say = document.getElementById('opsgate-say');
	if (!set || !view) { return; }
	var timer = 0, turn = 0;

	function ask(action, data) {
		var body = new URLSearchParams(data || {});
		body.set('action', 'opsgate_' + action);
		body.set('nonce', set.nonce);
		return fetch(set.url, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) {
			return r.json().catch(function () { return null; }).then(function (j) {
				if (j && j.success) { return j.data; }
				var d = j && j.data;
				throw new Error(d && d.text ? d.text : (r.status === 403 || r.status === 400 ? set.ended : set.offline));
			});
		}, function () { throw new Error(set.offline); });
	}

	function show(data) {
		var open = view.querySelector('dialog[open]');
		if (open) { open.close(); }
		var had = view.contains(document.activeElement);
		view.innerHTML = data.html;
		say.textContent = data.say || '';
		if (had || data.say) {
			var h = view.querySelector('.og-sheet h2') || view.querySelector('h2');
			if (h) { h.tabIndex = -1; h.focus({ preventScroll: true }); }
		}
		later(data.poll);
	}

	function later(seconds) {
		clearTimeout(timer);
		if (seconds) { timer = setTimeout(function () { state(true); }, seconds * 1000); }
	}

	/* A background refresh never replaces the page under a person who is typing or reading a dialog. */
	function state(quiet) {
		var mine = ++turn;
		ask('state').then(function (data) {
			if (mine !== turn) { return; }
			if (quiet && view.querySelector('dialog[open]')) { later(5); return; }
			if (quiet && data.poll && !data.say && view.dataset.last === data.html) { later(data.poll); return; }
			view.dataset.last = data.html;
			show(data);
		}, function (e) {
			if (mine !== turn) { return; }
			if (quiet) { later(15); return; }
			fail(view, e.message);
		});
	}

	function fail(area, text) {
		var box = area.querySelector('.og-error');
		if (!box) {
			box = document.createElement('p');
			box.className = 'og-error';
			box.setAttribute('role', 'alert');
			(view.querySelector('.og-sheet') || view).appendChild(box);
		}
		box.hidden = false;
		box.textContent = text;
	}

	function run(action, data, button, area) {
		if (button.getAttribute('aria-disabled') === 'true') { return; }
		var text = button.textContent, box = area.querySelector('.og-error');
		clearTimeout(timer);
		turn++;
		if (box) { box.hidden = true; }
		button.setAttribute('aria-disabled', 'true');
		if (button.dataset.busy) { button.textContent = button.dataset.busy; }
		ask(action, data).then(function (d) {
			if (d.html) { view.dataset.last = ''; show(d); return; }
			button.removeAttribute('aria-disabled');
			area.querySelector('[role=status]').textContent = d.text;
		}, function (e) {
			button.removeAttribute('aria-disabled');
			button.textContent = text;
			fail(area, e.message);
			var field = area.querySelector('input');
			if (field) { field.setAttribute('aria-invalid', 'true'); field.focus(); }
		});
	}

	view.addEventListener('click', function (e) {
		var b = e.target.closest('button[data-do]'), dialog;
		if (!b) { return; }
		if (b.dataset.do === 'open-pair') {
			dialog = document.getElementById('og-pair');
			dialog.showModal();
			dialog.querySelector('input').focus();
		} else if (b.dataset.do === 'close') {
			b.closest('dialog').close();
		} else {
			run(b.dataset.do, {}, b, b.closest('.og-sheet'));
		}
	});

	view.addEventListener('submit', function (e) {
		var f = e.target, field = f.querySelector('input,select'), data = {};
		e.preventDefault();
		if (!field.value.trim() && f.dataset.do === 'pair') { fail(f, set.empty); field.focus(); return; }
		data[field.name] = field.value.trim();
		run(f.dataset.do, data, f.querySelector('[type=submit]'), f);
	});

	if (view.dataset.wait === '1') { state(false); }
}());
