/* SiteCourier admin: shared helpers and components (DOM builder, API, toasts, dialogs). Loaded before admin.js. */
(function () {
	'use strict';

	const SF = window.SiteCourier;
	const app = document.getElementById('sitecourier-app');
	if (!SF || !app || !window.wp || !window.wp.apiFetch || !window.wp.i18n) { return; } // admin.js reports the problem.
	const wrap = app.closest('.sitecourier-wrap') || app;
	const { __, _n, sprintf } = window.wp.i18n;

	/* ---------- DOM helper ---------- */
	const SAFE_ATTR = /^(id|class|type|name|placeholder|for|role|title|rows|cols|min|max|step|colspan|tabindex|autocomplete|rel|target|accept|aria-[a-z-]+|data-[a-z-]+)$/;
	const PROPS = ['value', 'disabled', 'checked', 'readOnly', 'selected', 'required', 'open'];

	/** Only http(s) URLs from `new URL()` are allowed as external hrefs; internal hash links start with "#/". */
	function safeUrl(u) {
		try {
			const x = new URL(String(u));
			return x.protocol === 'https:' || x.protocol === 'http:' ? x.href : null;
		} catch (e) { return null; }
	}

	/** Fill sequential (%s) or positional (%1$s) placeholders of a translated string with DOM nodes or text. */
	function frag(tpl, ...nodes) {
		const out = [];
		let last = 0, n = 0;
		tpl.replace(/%(?:(\d+)\$)?s/g, (m, pos, off) => { out.push(tpl.slice(last, off), nodes[pos ? pos - 1 : n++]); last = off + m.length; return m; });
		out.push(tpl.slice(last));
		return out;
	}

	function h(tag, attrs, ...kids) {
		const el = document.createElement(tag);
		for (const k in attrs || {}) {
			const v = attrs[k];
			if (v === null || v === undefined || v === false) { continue; }
			if (k === 'class') { el.className = v; }
			else if (k.slice(0, 2) === 'on') { if (typeof v === 'function') { el.addEventListener(k.slice(2), v); } }
			else if (k === 'href') {
				const u = String(v).slice(0, 2) === '#/' ? String(v) : safeUrl(v);
				if (u) { el.setAttribute('href', u); }
			}
			else if (PROPS.indexOf(k) !== -1) { el[k] = v; }
			else if (SAFE_ATTR.test(k)) { el.setAttribute(k, String(v)); }
		}
		add(el, kids);
		return el;
	}
	function add(el, kids) {
		for (const c of kids) {
			if (c === null || c === undefined || c === false) { continue; }
			if (Array.isArray(c)) { add(el, c); }
			else if (c instanceof Node) { el.appendChild(c); }
			else { el.appendChild(document.createTextNode(String(c))); }
		}
	}
	const clear = (el) => { while (el.firstChild) { el.removeChild(el.firstChild); } return el; };
	const mount = (el, ...kids) => { clear(el); add(el, kids); return el; };

	/* ---------- formatting ---------- */
	function bytes(n) {
		n = Number(n);
		if (!isFinite(n) || n < 0) { return '-'; }
		const u = ['B', 'KB', 'MB', 'GB', 'TB'];
		let i = 0;
		while (n >= 1024 && i < u.length - 1) { n /= 1024; i++; }
		return (i ? n.toFixed(n < 10 ? 1 : 0) : String(Math.round(n))) + ' ' + u[i];
	}
	function when(s) {
		if (!s) { return '-'; }
		const t = typeof s === 'number' ? s * 1000 : Date.parse(String(s).replace(' ', 'T') + 'Z');
		return isFinite(t) ? new Date(t).toLocaleString() : String(s);
	}
	function fmt(v) {
		if (v === null || v === undefined || v === '') { return '-'; }
		if (typeof v === 'boolean') { return v ? __('Yes', 'sitecourier') : __('No', 'sitecourier'); }
		if (Array.isArray(v)) { return v.map(fmt).join(Array.isArray(v[0]) ? ' ; ' : ' → '); }
		if (typeof v === 'object') { try { return JSON.stringify(v); } catch (e) { return '-'; } }
		return String(v);
	}
	const hostOf = (u) => { try { return new URL(u).hostname; } catch (e) { return ''; } };
	const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
	const lines = (s) => String(s || '').split('\n').map((x) => x.trim()).filter(Boolean);

	/* ---------- API ---------- */
	function api(method, path, data) {
		const o = { url: SF.root + path, method, headers: { 'X-WP-Nonce': SF.nonce } };
		if (data !== undefined) { o.data = data; }
		return window.wp.apiFetch(o).then((r) => { if (r && r.relogin && r.id) { try { sessionStorage.setItem('sf_relogin_' + r.id, r.relogin); } catch (e) { /* private mode */ } } return r; });
	}
	const errMsg = (e) => (e && e.message) || __('Something went wrong.', 'sitecourier');
	const errStatus = (e) => (e && e.data && e.data.status) || 0;

	/* ---------- toasts, busy buttons, modal ---------- */
	// Live regions exist before anything is put in them, so screen readers announce the change.
	const politeBox = h('div', { role: 'status' }), alertBox = h('div', { role: 'alert' });
	const toasts = h('div', { class: 'sf-toasts' }, alertBox, politeBox);
	const srStatus = h('div', { class: 'sf-sr', role: 'status' });
	const announce = (text) => { srStatus.textContent = ''; setTimeout(() => { srStatus.textContent = text; }, 50); };
	/** Info and success toasts fade after 4.5 s; errors stay until dismissed. */
	function toast(msg, kind) {
		const t = h('div', { class: 'sf-toast sf-toast--' + (kind || 'info') }, h('span', null, msg));
		const drop = () => { if (t.parentNode) { t.parentNode.removeChild(t); } };
		if (kind === 'error') { t.appendChild(h('button', { type: 'button', class: 'sf-toast__x', 'aria-label': __('Dismiss', 'sitecourier'), onclick: drop }, '×')); alertBox.appendChild(t); return; }
		politeBox.appendChild(t);
		setTimeout(drop, 4500);
	}
	const fail = (e) => toast(errMsg(e), 'error');

	/** Disable `btn` while fn runs; surface errors as toasts. */
	async function run(btn, fn) {
		if (btn) { btn.disabled = true; btn.setAttribute('aria-busy', 'true'); }
		try { return await fn(); }
		catch (e) { fail(e); }
		finally { if (btn) { btn.disabled = false; btn.removeAttribute('aria-busy'); } }
	}
	const onclickRun = (fn) => (ev) => { const b = ev.currentTarget; ev.preventDefault(); return run(b, fn); };

	function modal(title, body, buttons) {
		// A dialog opened from a row menu returns focus to the menu button: the menu item is hidden by then.
		const fromMenu = document.activeElement && document.activeElement.closest ? document.activeElement.closest('.sf-menu') : null;
		const prev = fromMenu ? fromMenu.querySelector('summary') : document.activeElement;
		const close = () => { if (ov.parentNode) { ov.parentNode.removeChild(ov); } document.removeEventListener('keydown', onKey, true); if (prev && prev.focus) { prev.focus(); } };
		const dlg = h('div', { class: 'sf-modal', role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
			h('h2', null, title), body, h('div', { class: 'sf-actions' }, buttons(close)));
		const ov = h('div', { class: 'sf-overlay' }, dlg);
		function onKey(e) {
			if (e.key === 'Escape') { e.stopPropagation(); close(); return; }
			if (e.key !== 'Tab') { return; }
			const f = dlg.querySelectorAll('button:not([disabled]),input:not([disabled]),select,textarea,a[href]');
			if (!f.length) { return; }
			const first = f[0], last = f[f.length - 1];
			if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
			else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
		}
		document.addEventListener('keydown', onKey, true);
		wrap.appendChild(ov);
		const f = dlg.querySelector('input,select,textarea,button');
		if (f) { f.focus(); }
		return close;
	}

	/** Dialog that enables the action button only when the typed text equals `expected` exactly. */
	function typedModal(o) {
		const input = h('input', { type: 'text', autocomplete: 'off', 'aria-label': sprintf(/* translators: %s: text the user must type */ __('Type %s to confirm', 'sitecourier'), o.expected), class: 'sf-input' });
		const go = h('button', { type: 'button', class: 'sf-btn ' + (o.danger === false ? 'sf-btn--primary' : 'sf-btn--danger'), disabled: true }, o.label);
		input.addEventListener('input', () => { go.disabled = input.value !== o.expected; });
		return modal(o.title, h('div', null, typeof o.text === 'string' ? h('p', null, o.text) : o.text, h('p', null, frag(/* translators: %s: text the user must type */ __('Type %s to confirm.', 'sitecourier'), h('strong', { class: 'sf-mono' }, o.expected))), input),
			(close) => [
				h('button', { type: 'button', class: 'sf-btn', onclick: close }, __('Cancel', 'sitecourier')),
				(go.addEventListener('click', () => { if (input.value !== o.expected) { return; } run(go, async () => { await o.onConfirm(input.value); close(); }); }), go),
			]);
	}

	/* ---------- small components ---------- */
	const KIND = {
		active: 'success', completed: 'success', ok: 'success', verified: 'success', available: 'success', info: 'info',
		running: 'info', pending: 'warn', awaiting_approval: 'warn', paused: 'warn', warning: 'warn',
		failed: 'danger', revoked: 'danger', error: 'danger', cancelled: 'neutral', rolling_back: 'warn',
	};
	/* Known server values get a translatable label; anything else is title-cased as before. */
	const LABELS = {
		pending: __('Pending', 'sitecourier'), running: __('Running', 'sitecourier'), paused: __('Paused', 'sitecourier'), awaiting_approval: __('Awaiting approval', 'sitecourier'),
		completed: __('Completed', 'sitecourier'), failed: __('Failed', 'sitecourier'), cancelled: __('Cancelled', 'sitecourier'), rolling_back: __('Rolling back', 'sitecourier'),
		active: __('Active', 'sitecourier'), revoked: __('Revoked', 'sitecourier'), verified: __('Verified', 'sitecourier'), available: __('Available', 'sitecourier'),
		warning: __('Warning', 'sitecourier'), error: __('Error', 'sitecourier'), ok: __('Ok', 'sitecourier'), info: __('Info', 'sitecourier'),
		preparing: __('Preparing', 'sitecourier'), exporting: __('Exporting', 'sitecourier'), transferring: __('Transferring', 'sitecourier'), backing_up: __('Backing up', 'sitecourier'),
		importing: __('Importing', 'sitecourier'), validating: __('Validating', 'sitecourier'),
		migrate: __('Migrate', 'sitecourier'), replace: __('Replace', 'sitecourier'), backup: __('Backup', 'sitecourier'), export: __('Export', 'sitecourier'), import: __('Import', 'sitecourier'), restore: __('Restore', 'sitecourier'), rollback: __('Rollback', 'sitecourier'),
		hourly: __('Hourly', 'sitecourier'), daily: __('Daily', 'sitecourier'), weekly: __('Weekly', 'sitecourier'),
		beginner: __('Beginner', 'sitecourier'), advanced: __('Advanced', 'sitecourier'),
		local: __('Local', 'sitecourier'), development: __('Development', 'sitecourier'), staging: __('Staging', 'sitecourier'), production: __('Production', 'sitecourier'), custom: __('Custom', 'sitecourier'),
		create: __('Create', 'sitecourier'), update: __('Update', 'sitecourier'), delete: __('Delete', 'sitecourier'), conflict: __('Conflict', 'sitecourier'),
		'not connected': __('Not connected', 'sitecourier'), connected: __('Connected', 'sitecourier'), configured: __('Configured', 'sitecourier'),
	};
	const label = (s) => (Object.prototype.hasOwnProperty.call(LABELS, s) ? LABELS[s] : String(s || '').replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase()));
	const badge = (text, kind) => h('span', { class: 'sf-badge sf-badge--' + (kind || KIND[text] || 'neutral') }, h('span', { class: 'sf-dot', 'aria-hidden': 'true' }), label(text));
	/* System check: `level` is ok|warning|error (older servers only send `ok`). */
	const checkLevel = (c) => c.level || (c.ok ? 'ok' : 'error');
	const checkBadge = (c) => badge({ ok: 'ok', warning: 'warning', error: 'failed' }[checkLevel(c)]);
	const typeBadge = (t) => h('span', { class: 'sf-badge sf-badge--type sf-badge--' + (t === 'production' ? 'danger' : t === 'staging' ? 'warn' : 'neutral') }, label(t || 'custom'));
	const btn = (text, o) => h('button', Object.assign({ type: 'button', class: 'sf-btn' + (o && o.kind ? ' sf-btn--' + o.kind : '') }, o && o.attrs), text);
	const link = (text, href, kind) => h('a', { class: 'sf-btn' + (kind ? ' sf-btn--' + kind : ''), href }, text);
	const card = (title, ...kids) => h('section', { class: 'sf-card' }, title ? h('h2', null, title) : null, kids);
	const empty = (text, action) => h('div', { class: 'sf-empty' }, h('p', null, text), action);
	const notice = (text, kind) => h('div', { class: 'sf-notice sf-notice--' + (kind || 'info'), role: kind === 'danger' ? 'alert' : null }, text);
	const loading = () => h('p', { class: 'sf-muted' }, __('Loading…', 'sitecourier'));
	const field = (lab, input, help) => h('label', { class: 'sf-field' }, h('span', { class: 'sf-label' }, lab), input, help ? h('span', { class: 'sf-help' }, help) : null);
	/** On small screens rows become stacked cards; each cell carries its column name for that layout. */
	const table = (head, rows) => {
		rows.forEach((r) => { if (r && r.cells) { Array.from(r.cells).forEach((c, i) => { if (typeof head[i] === 'string' && head[i]) { c.setAttribute('data-label', head[i]); } }); } });
		return h('div', { class: 'sf-tablewrap' }, h('table', { class: 'sf-table' }, h('thead', null, h('tr', null, head.map((x) => h('th', { scope: 'col' }, x)))), h('tbody', null, rows)));
	};
	const tr = (...cells) => h('tr', null, cells.map((c) => h('td', null, c)));
	const kv = (pairs) => h('dl', { class: 'sf-kv' }, pairs.filter((p) => p[1] !== undefined).map((p) => [h('dt', null, p[0]), h('dd', null, p[1] instanceof Node ? p[1] : fmt(p[1]))]));
	const check = (lab, checked, onchange, extra, help) => h('label', { class: 'sf-check' }, h('input', Object.assign({ type: 'checkbox', checked: !!checked, onchange }, extra)), h('span', null, lab, help ? h('span', { class: 'sf-help' }, help) : null));
	const select = (opts, val, onchange, lab) => h('select', { class: 'sf-input', onchange, 'aria-label': lab }, opts.map((o) => { const v = Array.isArray(o) ? o[0] : o; const t = Array.isArray(o) ? o[1] : label(o); const el = h('option', { value: v }, t); el.selected = v === val; return el; }));
	const page = (title, sub, ...kids) => [h('header', { class: 'sf-pagehead' }, h('h1', null, title), sub ? h('p', { class: 'sf-muted' }, sub) : null), kids];
	const go = (hash) => { window.location.hash = hash; };

	/** Row overflow menu: a native disclosure, so it works with the keyboard. Esc or a choice closes it. */
	function menu(text, items) {
		const list = items.filter(Boolean);
		if (!list.length) { return null; }
		const d = h('details', { class: 'sf-menu' }, h('summary', { class: 'sf-btn' }, text, h('span', { class: 'sf-menu__caret', 'aria-hidden': 'true' }, '▾')), h('div', { class: 'sf-menu__list' }, list));
		const shut = () => { if (d.open) { d.open = false; d.querySelector('summary').focus(); } };
		d.addEventListener('keydown', (e) => { if (e.key === 'Escape' && d.open) { e.stopPropagation(); shut(); } });
		d.addEventListener('click', (e) => { if (e.target.closest('.sf-menu__list button, .sf-menu__list a')) { d.open = false; } });
		// relatedTarget is null when Safari/Firefox (macOS) do not focus a clicked button: only close when focus really moved elsewhere.
		d.addEventListener('focusout', (e) => { if (d.open && e.relatedTarget && !d.contains(e.relatedTarget)) { d.open = false; } });
		return d;
	}
	document.addEventListener('pointerdown', (e) => { wrap.querySelectorAll('.sf-menu[open]').forEach((d) => { if (!d.contains(e.target)) { d.open = false; } }); });
	/** Table with 10 rows per page (`per`); the pager only shows when there is more than one page. */
	function paged(head, rows, per = 10) {
		const box = h('div');
		let at = 0;
		const pages = Math.ceil(rows.length / per);
		const draw = (focusNav) => {
			const nav = pages > 1 ? h('nav', { class: 'sf-pager', 'aria-label': __('Pages', 'sitecourier') },
				btn(__('Previous', 'sitecourier'), { attrs: { disabled: at === 0, onclick: () => { at--; draw(true); } } }),
				h('span', { class: 'sf-muted' }, sprintf(/* translators: 1: page number, 2: number of pages */ __('Page %1$d of %2$d', 'sitecourier'), at + 1, pages)),
				btn(__('Next', 'sitecourier'), { attrs: { disabled: at >= pages - 1, onclick: () => { at++; draw(true); } } })) : null;
			mount(box, table(head, rows.slice(at * per, at * per + per)), nav);
			if (focusNav && nav) { const b = nav.querySelector('button:not([disabled])'); if (b) { b.focus(); } announce(sprintf(/* translators: 1: page number, 2: number of pages */ __('Page %1$d of %2$d', 'sitecourier'), at + 1, pages)); }
		};
		draw(false);
		return box;
	}
	/**
	 * Source → destination: the organising picture of every overwrite.
	 * Each side is { name, host, type, overwrite }.
	 */
	const routeSide = (s, cap) => h('div', { class: 'sf-route__side' + (s.overwrite ? ' is-overwritten' : '') },
		h('span', { class: 'sf-label' }, cap), h('strong', { class: 'sf-break' }, s.name || s.host), s.host && s.name ? h('span', { class: 'sf-mono sf-muted sf-break' }, s.host) : null,
		h('span', { class: 'sf-route__meta' }, s.type ? typeBadge(s.type) : null, s.overwrite ? h('span', { class: 'sf-route__warn' }, __('Will be overwritten', 'sitecourier')) : null));
	const route = (from, to) => h('div', { class: 'sf-route', role: 'group', 'aria-label': __('Source and destination', 'sitecourier') },
		routeSide(from, __('From', 'sitecourier')), h('span', { class: 'sf-route__arrow', 'aria-hidden': 'true' }, '→'), routeSide(to, __('To', 'sitecourier')));
	const thisSite = (overwrite) => ({ name: sprintf(/* translators: %s: site name */ __('This site: %s', 'sitecourier'), SF.site.name || SF.site.host), host: SF.site.host, type: SF.site.env_type, overwrite });
	const envSide = (e, overwrite) => ({ name: e ? e.name : __('the other site', 'sitecourier'), host: e ? hostOf(e.url) : '', type: e ? e.env_type : '', overwrite });
	/** [from, to] sides for a push or pull with environment `e`. */
	const sidesFor = (e, dir) => (dir === 'push' ? [thisSite(false), envSide(e, true)] : [envSide(e, false), thisSite(true)]);

	window.SiteCourierUI = { safeUrl, frag, h, clear, mount, bytes, when, fmt, hostOf, sleep, lines, api, errMsg, errStatus, toasts, srStatus, announce, toast, fail, run, onclickRun, modal, typedModal, KIND, LABELS, label, badge, checkLevel, checkBadge, typeBadge, btn, link, card, empty, notice, loading, field, table, tr, kv, check, select, page, go, menu, paged, route, thisSite, envSide, sidesFor };
})();
