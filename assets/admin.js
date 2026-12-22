/* SiteCourier admin dashboard. Vanilla ES2018, no build step. All DOM is built with h(); server data is only ever set as text. */
(function () {
	'use strict';

	const SF = window.SiteCourier;
	const app = document.getElementById('sitecourier-app');
	if (!SF || !app || !window.wp || !window.wp.apiFetch || !window.wp.i18n) {
		if (app) { app.textContent = 'SiteCourier could not start (missing scripts).'; } // wp.i18n may be the missing script.
		return;
	}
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

	/* ---------- app state ---------- */
	let mode = 'beginner';
	let settings = {};
	let gen = 0; // bumped on every navigation; async loops compare against it
	let cleanups = [];
	const onLeave = (fn) => cleanups.push(fn);
	const live = (g) => g === gen;

	/* ---------- toasts, busy buttons, modal ---------- */
	const toasts = h('div', { class: 'sf-toasts', role: 'status', 'aria-live': 'polite' });
	function toast(msg, kind) {
		const t = h('div', { class: 'sf-toast sf-toast--' + (kind || 'info') }, msg);
		toasts.appendChild(t);
		setTimeout(() => { if (t.parentNode) { t.parentNode.removeChild(t); } }, kind === 'error' ? 9000 : 4500);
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
		const prev = document.activeElement;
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
		return modal(o.title, h('div', null, h('p', null, o.text), h('p', null, frag(/* translators: %s: text the user must type */ __('Type %s to confirm.', 'sitecourier'), h('strong', { class: 'sf-mono' }, o.expected))), input),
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
	const table = (head, rows) => h('div', { class: 'sf-tablewrap' }, h('table', { class: 'sf-table' }, h('thead', null, h('tr', null, head.map((x) => h('th', { scope: 'col' }, x)))), h('tbody', null, rows)));
	const tr = (...cells) => h('tr', null, cells.map((c) => h('td', null, c)));
	const kv = (pairs) => h('dl', { class: 'sf-kv' }, pairs.filter((p) => p[1] !== undefined).map((p) => [h('dt', null, p[0]), h('dd', null, p[1] instanceof Node ? p[1] : fmt(p[1]))]));
	const check = (lab, checked, onchange, extra, help) => h('label', { class: 'sf-check' }, h('input', Object.assign({ type: 'checkbox', checked: !!checked, onchange }, extra)), h('span', null, lab, help ? h('span', { class: 'sf-help' }, help) : null));
	const select = (opts, val, onchange, lab) => h('select', { class: 'sf-input', onchange, 'aria-label': lab }, opts.map((o) => { const v = Array.isArray(o) ? o[0] : o; const t = Array.isArray(o) ? o[1] : label(o); const el = h('option', { value: v }, t); el.selected = v === val; return el; }));
	const page = (title, sub, ...kids) => [h('header', { class: 'sf-pagehead' }, h('h1', null, title), sub ? h('p', { class: 'sf-muted' }, sub) : null), kids];
	const go = (hash) => { window.location.hash = hash; };

	/* ---------- shared data ---------- */
	const getEnvs = () => api('GET', '/environments');
	const envName = (envs, id) => { const e = envs.find((x) => x.id === Number(id)); return e ? e.name : id ? '#' + id : __('This site', 'sitecourier'); };
	const destHost = (env, dir) => (dir === 'pull' ? SF.site.host : hostOf(env && env.url));

	/* ====================== router ====================== */
	const ROUTES = [
		['connect', __('Connect', 'sitecourier'), __('Connect a website', 'sitecourier')], ['environments', __('Environments', 'sitecourier'), __('Your sites', 'sitecourier')], ['migrate', __('Migrate', 'sitecourier'), __('Copy a site', 'sitecourier')], ['replace', __('Find & replace', 'sitecourier'), __('Change text in this site', 'sitecourier')],
		['jobs', __('Jobs', 'sitecourier'), __('Running and past jobs', 'sitecourier')], ['backups', __('Backups', 'sitecourier'), __('Safety copies', 'sitecourier')], ['profiles', __('Profiles', 'sitecourier'), __('Saved migrations', 'sitecourier')],
		['history', __('History', 'sitecourier'), __('Everything that happened', 'sitecourier')], ['settings', __('Settings', 'sitecourier'), __('Preferences', 'sitecourier')], ['diagnostics', __('Diagnostics', 'sitecourier'), __('Health checks', 'sitecourier')],
	];
	const main = h('main', { class: 'sf-main', id: 'sf-main', tabindex: '-1' });
	const nav = h('nav', { class: 'sf-nav', 'aria-label': 'SiteCourier' });
	const modeBox = h('div', { class: 'sf-mode', role: 'group', 'aria-label': __('Interface mode', 'sitecourier') });

	function drawChrome(route) {
		mount(nav, h('a', { href: '#/', class: 'sf-nav__a', 'aria-current': route === '' ? 'page' : null }, __('Dashboard', 'sitecourier')),
			ROUTES.map((r) => h('a', { href: '#/' + r[0], class: 'sf-nav__a', 'aria-current': route === r[0] ? 'page' : null }, r[1])));
		mount(modeBox, ['beginner', 'advanced'].map((m) => h('button', { type: 'button', class: 'sf-seg', 'aria-pressed': String(mode === m), onclick: (ev) => setMode(m, ev.currentTarget) }, label(m))));
	}
	async function setMode(m, b) {
		if (m === mode) { return; }
		await run(b, async () => { const s = await api('POST', '/settings', { mode: m }); settings = s; mode = s.mode; render(); });
	}

	function parseHash() {
		const raw = (window.location.hash || '#/').replace(/^#\/?/, '');
		const q = raw.split('?');
		const parts = q[0].split('/').filter(Boolean);
		return { route: parts[0] || '', id: parts[1] || '', query: new URLSearchParams(q[1] || '') };
	}

	function render() {
		gen++;
		cleanups.forEach((f) => { try { f(); } catch (e) { /* ignore */ } });
		cleanups = [];
		const p = parseHash();
		drawChrome(p.route);
		const g = gen;
		const views = { '': dashboard, connect, environments: (q, g) => (q.id ? envDetail(q, g) : environments(q, g)), migrate, replace: findReplace, jobs: (q, g) => (q.id ? jobPage(q, g) : jobsView(q, g)), backups, profiles, history, settings: settingsView, diagnostics };
		const v = views[p.route] || dashboard;
		mount(main, loading());
		Promise.resolve().then(() => v(p, g)).then((node) => { if (live(g) && node) { mount(main, node); } }).catch((e) => { if (live(g)) { mount(main, notice(errMsg(e), 'danger')); } });
	}

	/* ====================== Dashboard ====================== */
	async function dashboard() {
		const s = await api('GET', '/status');
		const incoming = s.environments.filter((e) => e.direction === 'incoming' && e.status === 'pending');
		const envs = s.environments.filter((e) => e.status !== 'pending' || e.direction === 'outgoing');
		const reload = () => render();
		const latest = s.backups[0];
		return page(__('Dashboard', 'sitecourier'), __('Move WordPress sites safely between servers.', 'sitecourier'),
			incoming.map((e) => h('div', { class: 'sf-notice sf-notice--warn sf-incoming', role: 'alert' },
				h('p', null, frag(/* translators: 1: site name, 2: site URL, 3: list of permissions */ __('%1$s (%2$s) wants to connect to this site and asked for: %3$s.', 'sitecourier'), h('strong', null, e.name || __('A site', 'sitecourier')), e.url, (e.scopes || []).join(', ') || __('no permissions', 'sitecourier'))),
				h('p', { class: 'sf-help' }, sprintf(/* translators: %s: IP address */ __('Name and address are what the other site says about itself. The request came from IP %s. Approve only if you just created this key for it.', 'sitecourier'), e.request_ip || __('unknown', 'sitecourier'))),
				h('div', { class: 'sf-actions' },
					btn(__('Approve', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(async () => { await api('POST', '/environments/' + e.id + '/approve'); toast(__('Connection approved.', 'sitecourier'), 'success'); reload(); }) } }),
					btn(__('Reject', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: __('Reject connection', 'sitecourier'), text: sprintf(/* translators: %s: site name */ __('Reject the request from %s?', 'sitecourier'), e.name), expected: 'reject', label: __('Reject', 'sitecourier'), onConfirm: async () => { await api('POST', '/environments/' + e.id + '/reject'); reload(); } }) } })))),
			card(__('Quick actions', 'sitecourier'), h('div', { class: 'sf-actions sf-actions--wrap' },
				link(__('Connect Website', 'sitecourier'), '#/connect', 'primary'), link(__('New Migration', 'sitecourier'), '#/migrate?fresh=1'), link(__('Clone Website', 'sitecourier'), '#/migrate?preset=clone'),
				link(__('Push Changes', 'sitecourier'), '#/migrate?dir=push'), link(__('Pull Changes', 'sitecourier'), '#/migrate?dir=pull'), link(__('Manage Environments', 'sitecourier'), '#/environments'), link(__('View History', 'sitecourier'), '#/history'))),
			h('div', { class: 'sf-grid' },
				card(__('Connected environments', 'sitecourier'), envs.length ? h('ul', { class: 'sf-list' }, envs.map((e) => h('li', null, badge(e.status), ' ', h('a', { href: '#/environments/' + e.id }, e.name), ' ', typeBadge(e.env_type), ' ', h('span', { class: 'sf-muted' }, e.direction === 'incoming' ? __('can access this site', 'sitecourier') : __('you can push/pull', 'sitecourier'))))) : empty(__('No sites connected yet.', 'sitecourier'), link(__('Connect a website', 'sitecourier'), '#/connect', 'primary'))),
				card(__('Recent jobs', 'sitecourier'), s.jobs.length ? h('ul', { class: 'sf-list' }, s.jobs.map((j) => h('li', null, badge(j.status), ' ', h('a', { href: '#/jobs/' + j.id }, '#' + j.id + ' ' + label(j.type)), j.dry_run ? ' ' + __('(dry run)', 'sitecourier') : '', ' ', h('span', { class: 'sf-muted' }, when(j.created_at))))) : empty(__('No jobs yet.', 'sitecourier'), link(__('Start a migration', 'sitecourier'), '#/migrate?fresh=1', 'primary'))),
				card(__('Recent errors', 'sitecourier'), s.errors.length ? h('ul', { class: 'sf-list' }, s.errors.map((l) => h('li', null, badge('error'), ' ', l.message, ' ', h('span', { class: 'sf-muted' }, when(l.created_at))))) : h('p', { class: 'sf-muted' }, __('No errors. Good.', 'sitecourier'))),
				card(__('Backups', 'sitecourier'), latest ? h('div', null, h('p', null, __('Latest: ', 'sitecourier'), h('strong', null, latest.label || sprintf(/* translators: %s: backup ID */ __('Backup #%s', 'sitecourier'), latest.id)), ' ', when(latest.created_at), ' ', badge(latest.verified ? 'verified' : 'pending', latest.verified ? 'success' : 'warn')), link(__('All backups', 'sitecourier'), '#/backups')) : empty(__('No backups yet.', 'sitecourier'), link(__('Create backup', 'sitecourier'), '#/backups', 'primary'))),
				card(__('Profiles', 'sitecourier'), h('p', null, frag(/* translators: %s: number of profiles */ _n('%s saved migration profile.', '%s saved migration profiles.', s.profiles, 'sitecourier'), h('strong', null, String(s.profiles))), ' '), link(__('Manage profiles', 'sitecourier'), '#/profiles')),
				card(__('System checks', 'sitecourier'), h('ul', { class: 'sf-list' }, s.checks.map((c) => h('li', null, checkBadge(c), ' ', c.label, checkLevel(c) !== 'ok' && c.help ? h('div', { class: 'sf-help' }, c.help) : null))),
					h('p', { class: 'sf-muted' }, __('Free disk space: ', 'sitecourier'), s.free_space === null ? __('not reported by host', 'sitecourier') : bytes(s.free_space)))));
	}

	/* ====================== Connect ====================== */
	const SCOPES = [['db:read', __('Read database', 'sitecourier')], ['db:write', __('Write database', 'sitecourier')], ['files:read', __('Read files', 'sitecourier')], ['files:write', __('Write files', 'sitecourier')], ['backup', __('Create backups', 'sitecourier')]];

	async function connect(p, g) {
		const st = await api('GET', '/status');
		const sel = new Set(SCOPES.map((x) => x[0]));
		const boxes = {};
		const keyOut = h('div');
		const setScopes = (list) => { sel.clear(); list.forEach((x) => sel.add(x)); Object.keys(boxes).forEach((k) => { boxes[k].checked = sel.has(k); }); };
		const scopeBox = h('div', { class: 'sf-checks' }, SCOPES.map((x) => {
			const c = check(x[1] + ' (' + x[0] + ')', true, (e) => { e.target.checked ? sel.add(x[0]) : sel.delete(x[0]); });
			boxes[x[0]] = c.querySelector('input');
			return c;
		}));

		function showKey(r) {
			const ta = h('textarea', { class: 'sf-input sf-mono', readOnly: true, rows: 4, 'aria-label': __('Connection key', 'sitecourier') });
			ta.value = r.connection;
			const cd = h('span', { class: 'sf-mono' });
			let t;
			const tick = () => { const left = Math.max(0, Math.round(r.expires - Date.now() / 1000)); cd.textContent = left ? sprintf(/* translators: %s: remaining time as minutes:seconds */ __('Expires in %s', 'sitecourier'), Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0')) : __('Expired. Generate a new key.', 'sitecourier'); if (!left) { clearInterval(t); } };
			t = setInterval(tick, 1000); tick(); onLeave(() => clearInterval(t));
			mount(keyOut, h('p', null, __('Send this key to the other site. It works once and expires soon.', 'sitecourier')), ta,
				h('div', { class: 'sf-actions' },
					btn(__('Copy', 'sitecourier'), { attrs: { onclick: onclickRun(async () => { await copyText(ta.value, ta); toast(__('Key copied.', 'sitecourier'), 'success'); }) } }),
					btn(__('Cancel key', 'sitecourier'), { kind: 'danger', attrs: { onclick: onclickRun(async () => { await api('DELETE', '/pairing-code'); clearInterval(t); clear(keyOut); toast(__('Key cancelled.', 'sitecourier')); }) } }), cd),
				h('p', { class: 'sf-help' }, __('Permissions: ', 'sitecourier'), r.scopes.join(', ')));
		}
		if (st.pairing) { mount(keyOut, notice(sprintf(/* translators: %s: date and time */ __('A connection key is already active (until %s). For safety it cannot be shown again; cancel it or generate a new one.', 'sitecourier'), when(st.pairing.expires)), 'warn'), btn(__('Cancel key', 'sitecourier'), { kind: 'danger', attrs: { onclick: onclickRun(async () => { await api('DELETE', '/pairing-code'); clear(keyOut); }) } })); }

		const A = card(__('Let another site connect to this one', 'sitecourier'),
			h('p', null, __('Choose what the other site may do here, then create a key.', 'sitecourier')), scopeBox,
			h('div', { class: 'sf-actions sf-actions--wrap' },
				btn(__('Full access', 'sitecourier'), { attrs: { onclick: () => setScopes(SCOPES.map((x) => x[0])) } }),
				btn(__('Read-only (other site can only pull from here)', 'sitecourier'), { attrs: { onclick: () => setScopes(['db:read', 'files:read']) } })),
			h('div', { class: 'sf-actions' }, btn(__('Create connection key', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(async () => { if (!sel.size) { throw new Error(__('Choose at least one permission.', 'sitecourier')); } showKey(await api('POST', '/pairing-code', { scopes: [...sel] })); }) } })), keyOut);

		const f = { connection: h('textarea', { class: 'sf-input sf-mono', rows: 3, required: true }), name: h('input', { class: 'sf-input', type: 'text' }), env_type: select(['local', 'development', 'staging', 'production', 'custom'], 'staging', null, __('Type', 'sitecourier')), client: h('input', { class: 'sf-input', type: 'text' }), project: h('input', { class: 'sf-input', type: 'text' }) };
		const after = h('div');
		const B = card(__('Connect to another site', 'sitecourier'),
			h('p', null, __('Paste a key created on the other site.', 'sitecourier')),
			h('form', { onsubmit: (ev) => { ev.preventDefault(); const b = ev.target.querySelector('button[type=submit]'); run(b, async () => {
				const env = await api('POST', '/environments/connect', { connection: f.connection.value.trim(), name: f.name.value.trim(), env_type: f.env_type.value, client: f.client.value.trim(), project: f.project.value.trim() });
				f.connection.value = '';
				const st2 = h('span', null, badge(env.status));
				mount(after, notice(sprintf(/* translators: %s: site URL */ __('Request sent to %s. Approve it on the other site (SiteCourier > Dashboard), then check the status here.', 'sitecourier'), env.url), 'info'), h('p', null, __('Status: ', 'sitecourier'), st2),
					h('div', { class: 'sf-actions' }, btn(__('Check status', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(async () => { const r = await api('POST', '/environments/' + env.id + '/ping'); mount(st2, badge(r.status)); if (r.status === 'active') { toast(__('Connected.', 'sitecourier'), 'success'); } else { toast(r.message || __('Still waiting for approval on the other site.', 'sitecourier')); } }) } }), link(__('Open environments', 'sitecourier'), '#/environments')));
			}); } },
				field(__('Connection key', 'sitecourier'), f.connection), field(__('Name', 'sitecourier'), f.name, __('For example "Client staging".', 'sitecourier')), field(__('Type', 'sitecourier'), f.env_type), field(__('Client (optional)', 'sitecourier'), f.client), field(__('Project (optional)', 'sitecourier'), f.project),
				h('div', { class: 'sf-actions' }, h('button', { type: 'submit', class: 'sf-btn sf-btn--primary' }, __('Connect', 'sitecourier')))), after);
		return page(__('Connect', 'sitecourier'), __('Two sites connect with a one-time key. The other site must approve.', 'sitecourier'), h('div', { class: 'sf-grid sf-grid--2' }, A, B));
	}

	async function copyText(text, el) {
		if (navigator.clipboard && window.isSecureContext) { await navigator.clipboard.writeText(text); return; }
		const ta = el || h('textarea', null); if (!el) { wrap.appendChild(ta); ta.value = text; }
		ta.select(); const ok = document.execCommand('copy'); if (!el) { ta.remove(); }
		if (!ok) { throw new Error(__('Copy failed. Select the text and copy it manually.', 'sitecourier')); }
	}

	/* ====================== Environments ====================== */
	async function environments() {
		const envs = await getEnvs();
		const reload = () => render();
		const out = envs.filter((e) => e.direction === 'outgoing');
		const inc = envs.filter((e) => e.direction === 'incoming');

		const actions = (e) => {
			const a = [];
			if (e.direction === 'incoming' && e.status === 'pending') {
				a.push(btn(__('Approve', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(async () => { await api('POST', '/environments/' + e.id + '/approve'); reload(); }) } }));
				a.push(btn(__('Reject', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: __('Reject connection', 'sitecourier'), text: sprintf(/* translators: %s: site name */ __('Reject the request from %s?', 'sitecourier'), e.name), expected: 'reject', label: __('Reject', 'sitecourier'), onConfirm: async () => { await api('POST', '/environments/' + e.id + '/reject'); reload(); } }) } }));
				return a;
			}
			if (e.direction === 'outgoing' && e.status !== 'revoked') { a.push(btn(__('Ping', 'sitecourier'), { attrs: { onclick: onclickRun(async () => { const r = await api('POST', '/environments/' + e.id + '/ping'); toast(e.name + ': ' + (r.message || label(r.status)), r.status === 'active' ? 'success' : 'info'); reload(); }) } })); }
			if (e.direction === 'outgoing' && e.status === 'active') { a.push(link(__('Compare', 'sitecourier'), '#/environments/' + e.id + '?compare=1')); }
			a.push(btn(__('Edit', 'sitecourier'), { attrs: { onclick: () => editEnv(e, reload) } }));
			if (e.status !== 'revoked') { a.push(btn(__('Revoke', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: __('Revoke access', 'sitecourier'), text: sprintf(/* translators: %s: site name */ __('Revoking stops %s from working with this site.', 'sitecourier'), e.name), expected: 'revoke', label: __('Revoke', 'sitecourier'), onConfirm: async () => { await api('POST', '/environments/' + e.id + '/revoke'); reload(); } }) } })); }
			a.push(btn(__('Delete', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: __('Delete environment', 'sitecourier'), text: sprintf(/* translators: %s: site name */ __('Delete %s from this list? Active connections are revoked first.', 'sitecourier'), e.name), expected: 'delete', label: __('Delete', 'sitecourier'), onConfirm: async () => { await api('DELETE', '/environments/' + e.id); reload(); } }) } }));
			return a;
		};
		const row = (e) => h('tr', null,
			h('td', null, h('a', { href: '#/environments/' + e.id }, e.name || __('(unnamed)', 'sitecourier'))), h('td', null, h('span', { class: 'sf-mono sf-break' }, e.url)),
			h('td', null, typeBadge(e.env_type)), h('td', null, badge(e.status)), h('td', null, (e.scopes || []).join(', ') || '-'),
			h('td', null, when(e.last_seen)), h('td', null, when(e.last_migration)), h('td', null, h('div', { class: 'sf-actions sf-actions--wrap' }, actions(e))));
		const grouped = (list) => {
			if (!list.length) { return null; }
			const g = {};
			list.forEach((e) => { const c = e.client || __('No client', 'sitecourier'), pr = e.project || __('No project', 'sitecourier'); ((g[c] = g[c] || {})[pr] = g[c][pr] || []).push(e); });
			return Object.keys(g).map((c) => h('div', { class: 'sf-group' }, h('h3', null, c), Object.keys(g[c]).map((pr) => h('div', null, h('h4', { class: 'sf-muted' }, pr), table([__('Name', 'sitecourier'), __('URL', 'sitecourier'), __('Type', 'sitecourier'), __('Status', 'sitecourier'), __('Permissions', 'sitecourier'), __('Last seen', 'sitecourier'), __('Last migration', 'sitecourier'), __('Actions', 'sitecourier')], g[c][pr].map(row))))));
		};
		return page(__('Environments', 'sitecourier'), __('Sites connected to this one.', 'sitecourier'),
			card(__('Sites you can push to or pull from', 'sitecourier'), grouped(out) || empty(__('No outgoing connections yet.', 'sitecourier'), link(__('Connect a website', 'sitecourier'), '#/connect', 'primary'))),
			card(__('Sites that can access this site', 'sitecourier'), grouped(inc) || empty(__('Nobody is connected to this site. Create a connection key to let another site in.', 'sitecourier'), link(__('Create a key', 'sitecourier'), '#/connect'))));
	}

	function editEnv(e, done) {
		const f = { name: h('input', { class: 'sf-input', type: 'text', value: e.name }), env_type: select(['local', 'development', 'staging', 'production', 'custom'], e.env_type, null, __('Type', 'sitecourier')), client: h('input', { class: 'sf-input', type: 'text', value: e.client || '' }), project: h('input', { class: 'sf-input', type: 'text', value: e.project || '' }), notes: h('textarea', { class: 'sf-input', rows: 3 }) };
		f.notes.value = e.notes || '';
		const sel = new Set(e.scopes || []);
		modal(sprintf(/* translators: %s: environment or storage name */ __('Edit %s', 'sitecourier'), e.name || __('environment', 'sitecourier')), h('div', null, field(__('Name', 'sitecourier'), f.name), field(__('Type', 'sitecourier'), f.env_type), field(__('Client', 'sitecourier'), f.client), field(__('Project', 'sitecourier'), f.project), field(__('Notes', 'sitecourier'), f.notes),
			e.direction === 'incoming' ? h('fieldset', { class: 'sf-fieldset' }, h('legend', null, __('What this site may do here', 'sitecourier')), SCOPES.map((x) => check(x[1], sel.has(x[0]), (ev) => { ev.target.checked ? sel.add(x[0]) : sel.delete(x[0]); }))) : null),
			(close) => { const save = btn(__('Save', 'sitecourier'), { kind: 'primary' }); save.addEventListener('click', () => run(save, async () => { const d = { name: f.name.value, env_type: f.env_type.value, client: f.client.value, project: f.project.value, notes: f.notes.value }; if (e.direction === 'incoming') { d.scopes = [...sel]; } await api('PUT', '/environments/' + e.id, d); close(); done(); })); return [btn(__('Cancel', 'sitecourier'), { attrs: { onclick: close } }), save]; });
	}

	async function envDetail(p, g) {
		const id = Number(p.id);
		const envs = await getEnvs();
		const e = envs.find((x) => x.id === id);
		if (!e) { return notice(__('Environment not found.', 'sitecourier'), 'danger'); }
		const cmp = h('div');
		const loadCmp = (b) => run(b, async () => {
			const c = await api('GET', '/environments/' + id + '/compare');
			const v = c.versions;
			const list = (d) => h('div', { class: 'sf-grid sf-grid--2' }, [[__('Only on this site', 'sitecourier'), d.only_local], [sprintf(/* translators: %s: site name */ __('Only on %s', 'sitecourier'), e.name), d.only_remote]].map((x) => h('div', null, h('h4', null, x[0]), x[1].length ? h('ul', { class: 'sf-list sf-mono' }, x[1].map((i) => h('li', null, i))) : h('p', { class: 'sf-muted' }, __('None', 'sitecourier')))));
			mount(cmp, h('h3', null, __('Versions', 'sitecourier')), table(['', __('This site', 'sitecourier'), e.name], Object.keys(v).map((k) => tr(label(k), fmt(v[k][0]), fmt(v[k][1])))),
				h('h3', null, __('Content', 'sitecourier')), table(['', __('This site', 'sitecourier'), e.name], Object.keys(c.counts.local || {}).map((k) => tr(label(k), fmt(c.counts.local[k]), fmt((c.counts.remote || {})[k])))),
				h('h3', null, __('Database tables', 'sitecourier')), table([__('Table', 'sitecourier'), __('This site (rows, est.)', 'sitecourier'), sprintf(/* translators: %s: site name */ __('%s (rows, est.)', 'sitecourier'), e.name)], c.tables.map((t) => tr(t.table, fmt(t.local), fmt(t.remote)))), h('p', { class: 'sf-help' }, c.note),
				h('h3', null, __('Plugins', 'sitecourier')), list(c.plugins), h('h3', null, __('Themes', 'sitecourier')), list(c.themes));
		});
		const canUse = e.direction === 'outgoing' && e.status === 'active';
		const cmpBtn = btn(__('Compare with this site', 'sitecourier'), { attrs: { onclick: (ev) => loadCmp(ev.currentTarget) } });
		const view = page(e.name || __('Environment', 'sitecourier'), null,
			link(__('← All environments', 'sitecourier'), '#/environments'),
			card(__('Details', 'sitecourier'), kv([[__('URL', 'sitecourier'), e.url], [__('Type', 'sitecourier'), typeBadge(e.env_type)], [__('Status', 'sitecourier'), badge(e.status)], [__('Direction', 'sitecourier'), e.direction === 'incoming' ? __('Can access this site', 'sitecourier') : __('You can push/pull', 'sitecourier')], [__('Permissions', 'sitecourier'), (e.scopes || []).join(', ')], [__('Client', 'sitecourier'), e.client], [__('Project', 'sitecourier'), e.project], [__('Last seen', 'sitecourier'), when(e.last_seen)], [__('Last migration', 'sitecourier'), when(e.last_migration)], [__('Notes', 'sitecourier'), e.notes]]),
				canUse ? h('div', { class: 'sf-actions sf-actions--wrap' }, link(__('Copy this site to…', 'sitecourier'), '#/migrate?env=' + id + '&dir=push', 'primary'), link(__('Bring this site here', 'sitecourier'), '#/migrate?env=' + id + '&dir=pull')) : null),
			canUse ? card(__('Compare', 'sitecourier'), cmpBtn, cmp) : null,
			canUse ? syncPanel(e) : null);
		if (canUse && p.query.get('compare')) { setTimeout(() => { if (live(g)) { loadCmp(cmpBtn); } }, 0); }
		return view;
	}

	/* ---------- content sync ---------- */
	function syncPanel(e) {
		const dir = select([['pull', sprintf(/* translators: %s: site name */ __('Pull: %s → this site', 'sitecourier'), e.name)], ['push', sprintf(/* translators: %s: site name */ __('Push: this site → %s', 'sitecourier'), e.name)]], 'pull', null, __('Direction', 'sitecourier'));
		const types = { post: true, page: true };
		const extra = h('input', { class: 'sf-input', type: 'text', placeholder: __('More post types, comma separated', 'sitecourier') });
		const out = h('div');
		let scan = null;
		const choose = new Map();
		function drawItems() {
			const warns = (scan.warnings || []).map((w) => notice(w, 'warn'));
			if (!scan.items.length) { mount(out, ...warns, empty(__('Everything is already in sync.', 'sitecourier'))); return; }
			const rows = scan.items.map((it) => {
				const un = it.unmapped || [];
				const stuck = it.action === 'ambiguous' || !!it.blocked;
				const on = !stuck && !un.length && (it.action === 'create' || it.action === 'update');
				choose.set(it.key, { on, resolve: 'use_source', ack: un.length > 0 });
				const cb = h('input', { type: 'checkbox', checked: on, disabled: stuck, 'aria-label': sprintf(/* translators: %s: post title */ __('Include %s', 'sitecourier'), it.title), onchange: (ev) => { choose.get(it.key).on = ev.target.checked; } });
				const notes = [
					stuck ? h('div', { class: 'sf-muted' }, it.blocked || it.reason) : null,
					un.length ? h('div', { class: 'sf-muted' }, sprintf(/* translators: %s: list of fields or posts */ __('Needs attention: no match on the destination for %s. Including it clears these references.', 'sitecourier'), un.join(', '))) : null,
					(it.objects || []).length ? h('div', { class: 'sf-muted' }, sprintf(/* translators: %s: list of custom field names */ __('Not copied (contain PHP objects): %s', 'sitecourier'), it.objects.join(', '))) : null,
				];
				const res = it.action === 'conflict' ? select([['use_source', __('Use source', 'sitecourier')], ['keep', __('Keep destination', 'sitecourier')]], 'use_source', (ev) => { const c = choose.get(it.key); c.resolve = ev.target.value; if (c.resolve === 'keep') { c.on = false; cb.checked = false; } }, __('Conflict choice', 'sitecourier')) : null;
				return tr(cb, h('div', null, it.title || it.key, ...notes), it.post_type, badge(it.action, it.action === 'conflict' || it.action === 'ambiguous' ? 'danger' : it.action === 'delete' ? 'warn' : 'info'), when(it.source_modified), when(it.dest_modified), res);
			});
			const confirmIn = h('input', { class: 'sf-input', type: 'text', autocomplete: 'off', spellcheck: 'false', placeholder: scan.confirm_host });
			mount(out, ...warns, table([__('Include', 'sitecourier'), __('Title', 'sitecourier'), __('Type', 'sitecourier'), __('Change', 'sitecourier'), __('Source modified', 'sitecourier'), __('Destination modified', 'sitecourier'), __('If conflict', 'sitecourier')], rows),
				field(sprintf(/* translators: %s: domain name the user must type */ __('Type %s to confirm (destination posts are overwritten or moved to Trash)', 'sitecourier'), scan.confirm_host), confirmIn),
				h('div', { class: 'sf-actions' }, btn(__('Apply selected changes', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(async () => {
					const items = scan.items.filter((it) => choose.get(it.key).on).map((it) => ({ key: it.key, action: it.action === 'conflict' ? 'update' : it.action, ack: choose.get(it.key).ack }));
					if (!items.length) { throw new Error(__('Nothing selected.', 'sitecourier')); }
					const r = await api('POST', '/sync/' + e.id + '/apply', { direction: dir.value, token: scan.token, items, confirm: confirmIn.value }) || {};
					const lines = (o, fmt) => Object.keys(o || {}).map((k) => h('li', null, k + ': ' + fmt(o[k])));
					const join = (v) => (Array.isArray(v) ? v.join(', ') : String(v));
					toast(sprintf(/* translators: %d: number of items */ _n('Sync applied (%d item).', 'Sync applied (%d items).', items.length, 'sitecourier'), items.length), 'success');
					mount(out, kv([[__('Created', 'sitecourier'), r.created], [__('Updated', 'sitecourier'), r.updated], [__('Moved to Trash', 'sitecourier'), r.trashed], [__('Backup on the destination', 'sitecourier'), r.backup ? '#' + r.backup : '-']]),
						Object.keys(r.skipped || {}).length ? h('div', null, notice(__('Skipped:', 'sitecourier'), 'warn'), h('ul', null, ...lines(r.skipped, join))) : null,
						Object.keys(r.cleared || {}).length ? h('div', null, notice(__('References cleared (no match on the destination):', 'sitecourier'), 'warn'), h('ul', null, ...lines(r.cleared, join))) : null,
						Object.keys(r.objects || {}).length ? h('div', null, notice(__('Custom fields not copied (contain PHP objects):', 'sitecourier'), 'warn'), h('ul', null, ...lines(r.objects, join))) : null);
				}) } })));
		}
		return card(__('Content sync', 'sitecourier'), h('p', { class: 'sf-muted' }, __('Compare posts and pages, then choose what to copy. Needs the sync feature on both sites.', 'sitecourier')), field(__('Direction', 'sitecourier'), dir),
			h('div', { class: 'sf-checks' }, check(__('Posts', 'sitecourier'), true, (ev) => { types.post = ev.target.checked; }), check(__('Pages', 'sitecourier'), true, (ev) => { types.page = ev.target.checked; })), field(__('Other post types', 'sitecourier'), extra),
			h('div', { class: 'sf-actions' }, btn(__('Scan for changes', 'sitecourier'), { attrs: { onclick: onclickRun(async () => {
				const pt = Object.keys(types).filter((k) => types[k]).concat(extra.value.split(',').map((x) => x.trim()).filter(Boolean));
				if (!pt.length) { throw new Error(__('Choose at least one post type.', 'sitecourier')); }
				scan = await api('POST', '/sync/' + e.id + '/scan', { direction: dir.value, post_types: pt }); drawItems();
			}) } })), out);
	}

	/* ====================== Migrate wizard ====================== */
	const ROOTS = [['uploads', __('Media (uploads)', 'sitecourier')], ['themes', __('Themes', 'sitecourier')], ['plugins', __('Plugins', 'sitecourier')], ['mu-plugins', __('Must-use plugins', 'sitecourier')], ['languages', __('Languages', 'sitecourier')]];
	const PRESETS = [
		['everything', __('Everything', 'sitecourier'), __('Database, media, themes, plugins, must-use plugins and languages.', 'sitecourier')],
		['db', __('Database only', 'sitecourier'), __('Posts, pages, settings and users. No files.', 'sitecourier')],
		['media', __('Media only', 'sitecourier'), __('The uploads folder (images, PDFs...).', 'sitecourier')],
		['themes_plugins', __('Themes & plugins', 'sitecourier'), __('Code only. No content.', 'sitecourier')],
		['custom', __('Custom selection', 'sitecourier'), __('Pick tables, the active theme or other themes, and active, inactive or specific plugins.', 'sitecourier')],
	];
	const ROOT_HELP = { uploads: __('Images, PDFs and other files from the Media Library.', 'sitecourier'), themes: __('Theme folders in wp-content/themes.', 'sitecourier'), plugins: __('Plugin folders in wp-content/plugins. Activation state comes with the database.', 'sitecourier'), 'mu-plugins': __('Must-use plugins that load automatically (wp-content/mu-plugins).', 'sitecourier'), languages: __('Translation files for WordPress, themes and plugins.', 'sitecourier') };
	let wiz = null;
	const newWiz = () => ({ step: 1, env_id: 0, direction: 'pull', preset: mode === 'advanced' ? 'custom' : 'everything', db: true, tsel: null, roots: { uploads: true, themes: true, plugins: true, 'mu-plugins': true, languages: true }, sub: { themes: null, plugins: null }, pick: { themes: 'all', plugins: 'all' }, exclude: '', reps: [], rows: settings.rows_per_batch || 1000, chunkMb: Math.round((settings.chunk_bytes || 2097152) / 1048576 * 100) / 100, mirror: false, guids: false, skipSpam: false, skipRev: false, emptyT: new Set(), profileId: 0, name: '', schedule: '', label: '' });
	const inspectCache = {};

	function components(w) {
		const files = {};
		if (w.preset === 'everything') { ROOTS.forEach((r) => { files[r[0]] = true; }); return { db: true, tables: null, files }; }
		if (w.preset === 'db') { return { db: true, tables: null, files }; }
		if (w.preset === 'media') { return { db: false, tables: null, files: { uploads: true } }; }
		if (w.preset === 'themes_plugins') { return { db: false, tables: null, files: { themes: true, plugins: true } }; }
		const ins = inspectCache[w.env_id];
		const all = ins ? Object.keys(w.direction === 'push' ? ins.local.tables : ins.remote.tables) : null;
		ROOTS.forEach((r) => { if (w.roots[r[0]]) { files[r[0]] = w.sub[r[0]] && w.sub[r[0]].size ? [...w.sub[r[0]]] : true; } });
		return { db: w.db, tables: w.db && w.tsel && all && w.tsel.size !== all.length ? [...w.tsel] : null, files };
	}
	const payload = (w, custom = w.preset === 'custom') => ({
		env_id: w.env_id, direction: w.direction, components: components(w), exclude: lines(w.exclude), replacements: w.reps.filter((r) => r[0] !== ''),
		options: { rows: Number(w.rows) || 1000, chunk: Math.round((Number(w.chunkMb) || 2) * 1048576), mirror: !!w.mirror, replace_guids: !!w.guids, skip_spam: custom && w.db && !!w.skipSpam, skip_revisions: custom && w.db && !!w.skipRev, empty_tables: custom && w.db ? [...w.emptyT] : [] },
	});
	const leftOut = (o) => [o.skip_spam ? __('spam comments', 'sitecourier') : '', o.skip_revisions ? __('post revisions', 'sitecourier') : '', (o.empty_tables || []).length ? sprintf(/* translators: %s: list of table names */ __('tables copied empty: %s', 'sitecourier'), o.empty_tables.join(', ')) : ''].filter(Boolean).join('; ') || __('Nothing', 'sitecourier');
	function fromParams(pr) {
		const w = newWiz();
		const c = pr.components || {};
		w.env_id = Number(pr.env_id) || 0; w.direction = pr.direction === 'push' ? 'push' : 'pull'; w.preset = 'custom'; w.db = !!c.db;
		w.roots = {}; w.sub = { themes: null, plugins: null };
		ROOTS.forEach((r) => { const v = (c.files || {})[r[0]]; w.roots[r[0]] = !!v; if (Array.isArray(v)) { w.sub[r[0]] = new Set(v); w.pick[r[0]] = 'pick'; } });
		w.pendingTables = Array.isArray(c.tables) ? c.tables : null;
		w.exclude = (pr.exclude || []).join('\n'); w.reps = (pr.replacements || []).map((r) => [r[0], r[1]]);
		const o = pr.options || {};
		w.rows = o.rows || w.rows; w.chunkMb = o.chunk ? Math.round(o.chunk / 1048576 * 100) / 100 : w.chunkMb; w.mirror = !!o.mirror; w.guids = !!o.replace_guids; w.skipSpam = !!o.skip_spam; w.skipRev = !!o.skip_revisions; w.emptyT = new Set(o.empty_tables || []);
		return w;
	}

	const nTables = (a, b) => sprintf(/* translators: 1: number selected, 2: total number */ _n('%1$d of %2$d table selected', '%1$d of %2$d tables selected', b, 'sitecourier'), a, b);
	const nTablesEmpty = (a, b) => sprintf(/* translators: 1: number selected, 2: total number */ _n('%1$d of %2$d table to copy empty selected', '%1$d of %2$d tables to copy empty selected', b, 'sitecourier'), a, b);
	const nThemes = (a, b) => sprintf(/* translators: 1: number selected, 2: total number */ _n('%1$d of %2$d theme selected', '%1$d of %2$d themes selected', b, 'sitecourier'), a, b);
	const nPlugins = (a, b) => sprintf(/* translators: 1: number selected, 2: total number */ _n('%1$d of %2$d plugin selected', '%1$d of %2$d plugins selected', b, 'sitecourier'), a, b);
	function checklist(items, selSet, active, countText) {
		const count = h('span', { class: 'sf-muted', 'aria-live': 'polite' });
		const upd = () => { count.textContent = countText(selSet.size, items.length); };
		const boxes = items.map((it) => check(active && active.includes(it) ? [it, ' ', h('span', { class: 'sf-tag sf-tag--ok' }, __('active', 'sitecourier'))] : it, selSet.has(it), (ev) => { ev.target.checked ? selSet.add(it) : selSet.delete(it); upd(); }));
		const all = (on) => { items.forEach((it, i) => { on ? selSet.add(it) : selSet.delete(it); boxes[i].querySelector('input').checked = on; }); upd(); };
		upd();
		return h('div', null, h('div', { class: 'sf-actions sf-actions--wrap sf-actions--tight' }, btn(__('Select all', 'sitecourier'), { attrs: { onclick: () => all(true) } }), btn(__('Select none', 'sitecourier'), { attrs: { onclick: () => all(false) } }), count), h('div', { class: 'sf-checklist' }, boxes));
	}

	async function migrate(p, g) {
		const envs = (await getEnvs()).filter((e) => e.direction === 'outgoing' && e.status === 'active');
		if (!wiz || p.query.toString()) { wiz = newWiz(); }
		const w = wiz;
		if (p.query.get('env')) { w.env_id = Number(p.query.get('env')); }
		if (p.query.get('dir')) { w.direction = p.query.get('dir') === 'push' ? 'push' : 'pull'; }
		if (p.query.get('preset') === 'clone') { w.preset = 'everything'; w.direction = 'pull'; }
		if (!envs.length) { return page(__('Migrate', 'sitecourier'), null, empty(__('Connect a website first. You need an active connection to copy anything.', 'sitecourier'), link(__('Connect a website', 'sitecourier'), '#/connect', 'primary'))); }
		if (!envs.some((e) => e.id === w.env_id)) { w.env_id = envs[0].id; }
		const body = h('div');
		const stepper = h('ol', { class: 'sf-steps', 'aria-label': __('Wizard steps', 'sitecourier') });
		const NAMES = [__('Source & destination', 'sitecourier'), __('What to migrate', 'sitecourier'), __('Review', 'sitecourier'), __('Confirm', 'sitecourier')];
		const env = () => envs.find((e) => e.id === w.env_id);
		const draw = () => {
			mount(stepper, NAMES.map((n, i) => h('li', { class: 'sf-step' + (w.step === i + 1 ? ' is-current' : w.step > i + 1 ? ' is-done' : ''), 'aria-current': w.step === i + 1 ? 'step' : null }, w.step > i + 1 ? h('button', { type: 'button', class: 'sf-step__btn', title: sprintf(/* translators: %s: step name */ __('Go back to %s', 'sitecourier'), n), onclick: () => { w.step = i + 1; draw(); } }, h('span', { class: 'sf-step__n' }, String(i + 1)), ' ', n) : [h('span', { class: 'sf-step__n' }, String(i + 1)), ' ', n])));
			mount(body, [step1, step2, step3, step4][w.step - 1]());
			window.scrollTo(0, 0);
		};
		const nav2 = (back, next, nextLabel) => h('div', { class: 'sf-actions' }, back ? btn(__('Back', 'sitecourier'), { attrs: { onclick: () => { w.step--; draw(); } } }) : null, next ? btn(nextLabel || __('Next', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(async () => { await next(); }) } }) : null);

		function sides() {
			const e = env(), nm = e ? e.name : __('the other site', 'sitecourier');
			const me = sprintf(/* translators: %s: host name of this site */ __('This site (%s)', 'sitecourier'), SF.site.host);
			return w.direction === 'push' ? { from: me, to: nm + ' (' + hostOf(e && e.url) + ')' } : { from: nm + ' (' + hostOf(e && e.url) + ')', to: me };
		}
		function step1() {
			const s = sides();
			const dirs = h('div', { class: 'sf-radios', role: 'radiogroup', 'aria-label': __('Direction', 'sitecourier') }, [['push', __('Copy this site to… (Push)', 'sitecourier'), __('Send this site to the other environment.', 'sitecourier')], ['pull', __('Bring a site here (Pull)', 'sitecourier'), __('Copy the other environment onto this site.', 'sitecourier')]].map((d) => h('label', { class: 'sf-radio' }, h('input', { type: 'radio', name: 'dir', checked: w.direction === d[0], onchange: () => { w.direction = d[0]; w.tsel = null; w.sub = { themes: null, plugins: null }; w.pick = { themes: 'all', plugins: 'all' }; draw(); } }), h('span', null, h('strong', null, d[1]), h('span', { class: 'sf-help' }, d[2])))));
			return card(__('1. Source & destination', 'sitecourier'), field(__('Other environment', 'sitecourier'), select(envs.map((e) => [String(e.id), e.name + ' (' + hostOf(e.url) + ')']), String(w.env_id), (ev) => { w.env_id = Number(ev.target.value); w.tsel = null; w.sub = { themes: null, plugins: null }; w.pick = { themes: 'all', plugins: 'all' }; draw(); }, __('Environment', 'sitecourier'))), dirs,
				h('div', { class: 'sf-flow' }, h('div', null, h('span', { class: 'sf-label' }, __('From', 'sitecourier')), h('strong', null, s.from)), h('span', { 'aria-hidden': 'true' }, '→'), h('div', { class: 'sf-flow__to' }, h('span', { class: 'sf-label' }, __('Will be overwritten', 'sitecourier')), h('strong', null, s.to))),
				nav2(false, () => { w.step = 2; draw(); }));
		}

		function step2() {
			const presets = h('div', { class: 'sf-radios sf-radios--presets', role: 'radiogroup', 'aria-label': __('What to migrate', 'sitecourier') }, PRESETS.map((x) => h('label', { class: 'sf-radio' }, h('input', { type: 'radio', name: 'preset', checked: w.preset === x[0], onchange: () => { const redraw = w.preset === 'custom' || x[0] === 'custom'; w.preset = x[0]; if (redraw) { draw(); } } }), h('span', null, h('strong', null, x[1]), h('span', { class: 'sf-help' }, x[2])))));
			if (w.preset !== 'custom') { return card(__('2. What to migrate', 'sitecourier'), presets, nav2(true, () => { w.step = 3; draw(); })); }
			const adv = h('div');
			const extra = h('div');
			const loadInspect = async () => {
				if (!inspectCache[w.env_id]) { mount(adv, loading()); try { inspectCache[w.env_id] = await api('GET', '/environments/' + w.env_id + '/inspect'); } catch (e) { mount(adv, notice(errMsg(e), 'danger')); return; } }
				if (!live(g)) { return; }
				const ins = inspectCache[w.env_id], src = w.direction === 'push' ? ins.local : ins.remote;
				const tabs = Object.keys(src.tables || {});
				if (!w.tsel) { w.tsel = new Set(w.pendingTables || tabs); w.pendingTables = null; }
				const tbl = h('div');
				mount(tbl, checklist(tabs, w.tsel, null, nTables));
				// Themes: all / active (+ parent) / pick. Plugins: all / active / inactive / pick. Lists come from the source site.
				const subset = (root, items, active, modes) => {
					const box = h('div');
					const set = (m) => { w.pick[root] = m; w.sub[root] = m === 'all' ? null : m === 'active' ? new Set(active) : m === 'inactive' ? new Set(items.filter((x) => !active.includes(x))) : new Set(w.sub[root] || active); d(); };
					const d = () => {
						const m = w.pick[root];
						mount(box, h('div', { class: 'sf-radios sf-radios--inline', role: 'radiogroup', 'aria-label': root }, modes.map((o) => h('label', { class: 'sf-radio' }, h('input', { type: 'radio', name: 'sub-' + root, checked: m === o[0], onchange: () => set(o[0]) }), h('span', null, o[1])))),
							m === 'pick' ? checklist(items, w.sub[root], active, root === 'themes' ? nThemes : nPlugins) : m !== 'all' ? h('p', { class: 'sf-help' }, w.sub[root].size ? sprintf(/* translators: %s: list of names */ __('Will copy: %s', 'sitecourier'), [...w.sub[root]].join(', ')) : __('Nothing matches on the source site.', 'sitecourier')) : null);
					};
					d(); return box;
				};
				const themes = src.themes || [];
				const plugins = [...new Set((src.plugins || []).map((x) => String(x).split('/')[0]))];
				const actThemes = themes.filter((x) => x === src.stylesheet || x === src.template);
				const actPlugins = plugins.filter((x) => (src.active || []).some((a) => String(a).split('/')[0] === x)); // active_plugins can list removed plugins
				const lo = h('div', null, check(__('Leave out spam comments', 'sitecourier'), w.skipSpam, (ev) => { w.skipSpam = ev.target.checked; }, null, __('Spam comments and their metadata are not copied.', 'sitecourier')), check(__('Leave out post revisions', 'sitecourier'), w.skipRev, (ev) => { w.skipRev = ev.target.checked; }, null, __('Old saved versions of posts and their metadata are not copied.', 'sitecourier')),
					h('details', null, h('summary', null, __('Copy some tables empty (structure only)', 'sitecourier')), h('p', { class: 'sf-help' }, __('For logs, sessions and caches: the table is created on the destination without its rows.', 'sitecourier')), checklist(tabs, w.emptyT, null, nTablesEmpty)));
				mount(adv, h('fieldset', { class: 'sf-fieldset' }, h('legend', null, __('Database', 'sitecourier')), check(__('Include the database', 'sitecourier'), w.db, (ev) => { w.db = ev.target.checked; tbl.hidden = lo.hidden = !w.db; }, null, __('Posts, pages, users, settings and plugin data. Untick tables you want to keep as they are on the destination.', 'sitecourier')), (tbl.hidden = lo.hidden = !w.db, tbl), lo),
					h('fieldset', { class: 'sf-fieldset' }, h('legend', null, __('Files', 'sitecourier')), ROOTS.map((r) => {
						const sub = r[0] === 'themes' ? subset('themes', themes, actThemes, [['all', __('All themes', 'sitecourier')], ['active', __('Active theme only', 'sitecourier')], ['pick', __('Choose themes', 'sitecourier')]]) : r[0] === 'plugins' ? subset('plugins', plugins, actPlugins, [['all', __('All plugins', 'sitecourier')], ['active', __('Active plugins', 'sitecourier')], ['inactive', __('Inactive plugins', 'sitecourier')], ['pick', __('Choose plugins', 'sitecourier')]]) : null;
						const subBox = sub ? h('div', { class: 'sf-sub' }, sub) : null;
						if (subBox) { subBox.hidden = !w.roots[r[0]]; }
						return h('div', null, check(r[1], w.roots[r[0]], (ev) => { w.roots[r[0]] = ev.target.checked; if (subBox) { subBox.hidden = !ev.target.checked; } }, null, ROOT_HELP[r[0]]), subBox);
					})));
			};
			const rep = h('div');
			const drawReps = () => mount(rep, w.reps.map((r, i) => h('div', { class: 'sf-row' }, h('input', { class: 'sf-input', type: 'text', placeholder: __('Find', 'sitecourier'), 'aria-label': __('Replace from', 'sitecourier'), value: r[0], oninput: (ev) => { r[0] = ev.target.value; } }), h('input', { class: 'sf-input', type: 'text', placeholder: __('Replace with', 'sitecourier'), 'aria-label': __('Replace with', 'sitecourier'), value: r[1], oninput: (ev) => { r[1] = ev.target.value; } }), btn(__('Remove', 'sitecourier'), { attrs: { onclick: () => { w.reps.splice(i, 1); drawReps(); } } }))), btn(__('Add replacement', 'sitecourier'), { attrs: { onclick: () => { w.reps.push(['', '']); drawReps(); } } }));
			drawReps();
			const ex = h('textarea', { class: 'sf-input sf-mono', rows: 3, placeholder: 'wp-content/uploads/cache/**\n*.log', oninput: (ev) => { w.exclude = ev.target.value; } }); ex.value = w.exclude;
			mount(extra, field(__('Exclude files (one pattern per line)', 'sitecourier'), ex, __('Paths relative to the site root. * matches inside a folder, ** across folders. Caches, logs and other backups are always skipped.', 'sitecourier')), h('fieldset', { class: 'sf-fieldset' }, h('legend', null, __('Extra replacements (find and replace in the database)', 'sitecourier')), h('p', { class: 'sf-help' }, __('Site addresses (http/https, escaped and serialized forms) are replaced automatically. Add anything else here, e.g. an old email domain.', 'sitecourier')), rep),
				h('fieldset', { class: 'sf-fieldset' }, h('legend', null, __('Options', 'sitecourier')),
					field(__('Rows per batch', 'sitecourier'), h('input', { class: 'sf-input', type: 'number', min: 10, max: 5000, value: w.rows, oninput: (ev) => { w.rows = ev.target.value; } }), __('Database rows sent per request. Higher is faster; lower it only if the other host times out or runs out of memory.', 'sitecourier')), field(__('Transfer chunk size (MB)', 'sitecourier'), h('input', { class: 'sf-input', type: 'number', min: 0.0625, max: 4, step: 'any', value: w.chunkMb, oninput: (ev) => { w.chunkMb = ev.target.value; } }), __('Data per request, up to 4 MB. Small files are bundled together up to this size, big files are split into pieces of it. Lower it only if the host rejects large requests.', 'sitecourier')),
					check(__('Mirror deletions', 'sitecourier'), w.mirror, (ev) => { w.mirror = ev.target.checked; }, null, __('Delete files on the destination that do not exist on the source. They are backed up first.', 'sitecourier')), check(__('Also replace GUIDs', 'sitecourier'), w.guids, (ev) => { w.guids = ev.target.checked; }, null, __('Rewrite post GUIDs to the new address. Usually leave off: feed readers use GUIDs as permanent IDs.', 'sitecourier'))));
			loadInspect();
			return card(__('2. What to migrate', 'sitecourier'), presets, adv, extra, nav2(true, () => { const c = components(w); if (!c.db && !Object.keys(c.files).length) { throw new Error(__('Select at least one thing to migrate.', 'sitecourier')); } if (c.db && c.tables && !c.tables.length) { throw new Error(__('Select at least one table or turn the database off.', 'sitecourier')); } ['themes', 'plugins'].forEach((r) => { if (w.roots[r] && w.pick[r] !== 'all' && w.sub[r] && !w.sub[r].size) { throw new Error((r === 'themes' ? __('No themes selected. Choose at least one or untick themes.', 'sitecourier') : __('No plugins selected. Choose at least one or untick plugins.', 'sitecourier'))); } }); w.step = 3; draw(); }));
		}

		function summary() {
			const c = components(w), s = sides(), o = payload(w).options;
			return kv([[__('From', 'sitecourier'), s.from], [__('To (overwritten)', 'sitecourier'), s.to], [__('Database', 'sitecourier'), c.db ? (c.tables ? sprintf(/* translators: %d: number of tables */ _n('%d selected table', '%d selected tables', c.tables.length, 'sitecourier'), c.tables.length) : __('All tables', 'sitecourier')) : __('Not included', 'sitecourier')],
				[__('Files', 'sitecourier'), Object.keys(c.files).map((k) => k + (Array.isArray(c.files[k]) ? ' (' + c.files[k].join(', ') + ')' : '')).join(', ') || __('Not included', 'sitecourier')], [__('Exclusions', 'sitecourier'), lines(w.exclude).join(', ') || __('None', 'sitecourier')],
				[__('Extra replacements', 'sitecourier'), w.reps.filter((r) => r[0]).map((r) => r[0] + ' → ' + r[1]).join('; ') || __('None', 'sitecourier')], [__('Rows per batch', 'sitecourier'), o.rows], [__('Chunk size', 'sitecourier'), bytes(o.chunk)], [__('Mirror deletions', 'sitecourier'), o.mirror], [__('Replace GUIDs', 'sitecourier'), o.replace_guids], [__('Left out', 'sitecourier'), leftOut(o)]]);
		}
		function step3() {
			return card(__('3. Review', 'sitecourier'), notice(sprintf(/* translators: %s: destination site */ __('Everything on %s that is part of this migration will be replaced. A backup is taken first.', 'sitecourier'), sides().to), 'warn'), summary(),
				h('p', { class: 'sf-help' }, __('A dry run checks everything and shows sample changes, but changes nothing.', 'sitecourier')),
				h('div', { class: 'sf-actions' }, btn(__('Back', 'sitecourier'), { attrs: { onclick: () => { w.step = 2; draw(); } } }), btn(__('Run dry run', 'sitecourier'), { attrs: { onclick: onclickRun(async () => { const j = await api('POST', '/jobs', Object.assign({ type: 'migrate', dry_run: true, label: w.label || 'Dry run' }, payload(w))); go('#/jobs/' + j.id); }) } }), btn(__('Next: confirm', 'sitecourier'), { kind: 'primary', attrs: { onclick: () => { w.step = 4; draw(); } } })));
		}
		function step4() {
			const e = env(), host = destHost(e, w.direction);
			const typed = h('input', { class: 'sf-input', type: 'text', autocomplete: 'off', 'aria-label': __('Type the destination domain', 'sitecourier') });
			const start = h('button', { type: 'button', class: 'sf-btn sf-btn--danger', disabled: true }, __('Start migration', 'sitecourier'));
			typed.addEventListener('input', () => { start.disabled = typed.value !== host; });
			start.addEventListener('click', () => run(start, async () => { const j = await api('POST', '/jobs', Object.assign({ type: 'migrate', confirm: typed.value, label: w.label }, payload(w))); wiz = null; go('#/jobs/' + j.id); }));
			const pn = h('input', { class: 'sf-input', type: 'text', value: w.name }); pn.addEventListener('input', () => { w.name = pn.value; });
			const sched = select([['', __('Not scheduled', 'sitecourier')], ['hourly', __('Hourly', 'sitecourier')], ['daily', __('Daily', 'sitecourier')], ['weekly', __('Weekly', 'sitecourier')]], w.schedule, (ev) => { w.schedule = ev.target.value; }, __('Schedule', 'sitecourier'));
			const lab = h('input', { class: 'sf-input', type: 'text', value: w.label, placeholder: __('Optional', 'sitecourier') }); lab.addEventListener('input', () => { w.label = lab.value; });
			const save = btn(w.profileId ? __('Update profile', 'sitecourier') : __('Save as profile', 'sitecourier'), { attrs: { onclick: onclickRun(async () => {
				if (w.schedule && typed.value !== host) { throw new Error(__('To schedule unattended runs, type the destination domain above first.', 'sitecourier')); }
				const d = { name: w.name, schedule: w.schedule, confirm: typed.value, params: Object.assign({ label: w.label || undefined }, payload(w)) };
				const r = await api(w.profileId ? 'PUT' : 'POST', '/profiles' + (w.profileId ? '/' + w.profileId : ''), d);
				w.profileId = r.id; toast(__('Profile saved.', 'sitecourier'), 'success');
			}) } });
			return card(__('4. Confirm', 'sitecourier'), summary(), field(__('Label (optional)', 'sitecourier'), lab),
				h('p', { class: 'sf-confirm' }, frag(/* translators: %s: domain name */ __('This overwrites %s. Type the domain to enable the button.', 'sitecourier'), h('strong', null, host))), typed,
				h('div', { class: 'sf-actions' }, btn(__('Back', 'sitecourier'), { attrs: { onclick: () => { w.step = 3; draw(); } } }), start),
				h('hr'), h('h3', null, __('Save as profile', 'sitecourier')), h('p', { class: 'sf-help' }, __('Run the same migration again later, or on a schedule.', 'sitecourier')), field(__('Profile name', 'sitecourier'), pn), field(__('Schedule', 'sitecourier'), sched, __('Scheduled runs need the destination domain typed above.', 'sitecourier')), h('div', { class: 'sf-actions' }, save));
		}
		const steps = [step1, step2, step3, step4];
		const root = h('div', null, w.profileId ? notice(__('Editing a saved profile. "Update profile" on the last step saves your changes.', 'sitecourier')) : null, stepper, body);
		draw();
		return page(__('Migrate', 'sitecourier'), __('Copy a site to another environment, or bring one here.', 'sitecourier'), root);
	}

	/* ====================== Job page ====================== */
	const STAGES = ['preparing', 'exporting', 'transferring', 'backing_up', 'importing', 'validating', 'completed'];
	const FINAL = ['completed', 'failed', 'cancelled'];
	const SPEED_WINDOW = 12;

	async function jobPage(p, g) {
		const id = Number(p.id);
		let job = await api('GET', '/jobs/' + id);
		const envs = await getEnvs().catch(() => []);
		const head = h('div'), prog = h('div', { role: 'status', 'aria-live': 'polite', class: 'sf-live' }), bars = h('div'), actions = h('div', { class: 'sf-actions sf-actions--wrap' }), detail = h('div'), logBox = h('div'), msg = h('div');
		const samples = [];
		let actKey = '', looping = false;

		function speed() {
			if (samples.length < 4) { return null; }
			const a = samples[0], b = samples[samples.length - 1], dt = (b.t - a.t) / 1000;
			if (dt < 5) { return null; }
			const mid = samples[Math.floor(samples.length / 2)];
			const s1 = (mid.b - a.b) / ((mid.t - a.t) / 1000 || 1), s2 = (b.b - mid.b) / ((b.t - mid.t) / 1000 || 1), all = (b.b - a.b) / dt;
			if (all <= 0) { return { speed: 0, stable: false }; }
			return { speed: all, stable: s1 > 0 && s2 > 0 && Math.abs(s1 - s2) / all < 0.5 };
		}
		const bar = (name, done, total, fmtv) => (total > 0 ? h('div', { class: 'sf-bar' }, h('div', { class: 'sf-bar__head' }, h('span', null, name), h('span', { class: 'sf-mono' }, fmtv(done) + ' / ' + fmtv(total) + ' (' + Math.min(100, Math.floor(done / total * 100)) + '%)')),
			h('div', { class: 'sf-bar__track', role: 'progressbar', 'aria-label': name, 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String(Math.min(100, Math.floor(done / total * 100))) }, h('div', { class: 'sf-bar__fill', style: null }))) : null);

		function setFill(node, pct) { const f = node.querySelector('.sf-bar__fill'); if (f) { f.style.width = pct + '%'; } }
		function drawBars() {
			const pr = job.progress || {};
			const defs = [[__('Tables', 'sitecourier'), pr.tables_done, pr.tables_total, String], [__('Rows', 'sitecourier'), pr.rows_done, pr.rows_total, (n) => Number(n).toLocaleString()], [__('Files', 'sitecourier'), pr.files_done, pr.files_total, (n) => Number(n).toLocaleString()], [__('Data', 'sitecourier'), pr.bytes_done, pr.bytes_total, bytes]];
			const nodes = defs.map((d) => { const n = bar(d[0], Number(d[1]) || 0, Number(d[2]) || 0, d[3]); if (n) { setFill(n, Math.min(100, Math.floor((Number(d[1]) || 0) / Number(d[2]) * 100))); } return n; }).filter(Boolean);
			mount(bars, nodes.length ? nodes : h('p', { class: 'sf-muted' }, job.status === 'pending' ? __('Waiting to start…', 'sitecourier') : __('No measurable progress for this step yet.', 'sitecourier')));
			const sp = speed(), extra = [];
			if (sp && sp.speed > 0 && pr.bytes_total > 0 && pr.bytes_done < pr.bytes_total) {
				extra.push(sprintf(/* translators: %s: transfer speed such as 2.5 MB */ __('Speed: %s/s', 'sitecourier'), bytes(sp.speed)));
				if (sp.stable) { const s = Math.round((pr.bytes_total - pr.bytes_done) / sp.speed); extra.push((s > 90 ? sprintf(/* translators: %d: minutes */ __('About %d min left', 'sitecourier'), Math.round(s / 60)) : sprintf(/* translators: %d: seconds */ __('About %d s left', 'sitecourier'), s))); }
			}
			if (extra.length) { bars.appendChild(h('p', { class: 'sf-muted' }, extra.join(' · '))); }
		}
		function drawHead() {
			const idx = STAGES.indexOf(job.stage), failed = job.status === 'failed';
			mount(head,
				h('h2', null, sprintf(/* translators: 1: job type, 2: job ID */ __('%1$s job #%2$s', 'sitecourier'), label(job.type), job.id), job.params && job.params.label ? ': ' + job.params.label : ''),
				job.dry_run ? notice(__('Dry run — nothing was changed', 'sitecourier'), 'info') : null,
				h('p', null, badge(job.status), ' ', h('span', { class: 'sf-muted' }, sprintf(/* translators: %s: job stage */ __('Stage: %s', 'sitecourier'), label(job.stage)) + (job.params && job.params.direction ? ' · ' + (job.params.direction === 'push' ? __('Push', 'sitecourier') : __('Pull', 'sitecourier')) + ' · ' + envName(envs, job.env_id) : '') + ' · ' + sprintf(/* translators: %s: date and time */ __('Started %s', 'sitecourier'), when(job.created_at)))),
				job.type === 'migrate' ? h('ol', { class: 'sf-steps sf-steps--stage', 'aria-label': __('Stages', 'sitecourier') }, (job.dry_run ? STAGES.slice(0, 3) : STAGES).map((s, i) => h('li', { class: 'sf-step' + ((job.status === 'completed' && !job.dry_run) || (idx > i) || (job.dry_run && job.status === 'completed') ? ' is-done' : idx === i ? (failed ? ' is-failed' : ' is-current') : ''), 'aria-current': idx === i && !FINAL.includes(job.status) ? 'step' : null }, h('span', { class: 'sf-step__n' }, String(i + 1)), ' ', label(s)))) : null,
				job.stage === 'rolling_back' ? notice(__('Rolling back to the pre-migration backup…', 'sitecourier'), 'warn') : null,
				job.status === 'awaiting_approval' ? notice(__('This job targets production and needs another administrator to approve it. You cannot approve your own job.', 'sitecourier'), 'warn') : null,
				job.status === 'paused' ? notice(__('Paused. Resume to continue where it stopped.', 'sitecourier'), 'warn') : null,
				job.error ? notice(job.error, 'danger') : null);
			if (job.status === 'completed' && !job.dry_run && job.params && job.params.direction === 'pull') { head.appendChild(notice(__('If you get logged out, log in again with an account from the source site.', 'sitecourier'), 'info')); }
		}
		function drawActions() {
			const key = job.status + '|' + job.stage + '|' + (job.report && job.report.backup_id);
			if (key === actKey) { return; }
			actKey = key;
			const a = [], st = job.status, written = ['importing', 'validating', 'completed'].includes(job.stage) && !job.dry_run;
			const act = (name, text, kind) => btn(text, { kind, attrs: { onclick: onclickRun(async () => { job = Object.assign(job, await api('POST', '/jobs/' + id + '/' + name)); actKey = ''; refresh(); if (['pending', 'running'].includes(job.status)) { startLoop(); } }) } });
			if (['pending', 'running'].includes(st)) { a.push(act('pause', __('Pause', 'sitecourier'))); }
			if (['paused', 'failed'].includes(st)) { a.push(act('resume', __('Resume', 'sitecourier'), 'primary')); }
			if (st === 'awaiting_approval') { a.push(act('approve', __('Approve', 'sitecourier'), 'primary')); }
			if (!FINAL.includes(st) && !written) { a.push(btn(__('Cancel job', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: __('Cancel job', 'sitecourier'), text: __('Stop this job and clean up temporary files?', 'sitecourier'), expected: 'cancel', label: __('Cancel job', 'sitecourier'), onConfirm: async () => { job = Object.assign(job, await api('POST', '/jobs/' + id + '/cancel')); actKey = ''; refresh(); } }) } })); }
			if (job.type === 'export' && st === 'completed' && !(job.params && job.params.remove_zip)) { a.push(link(__('Download zip', 'sitecourier'), SF.root + '/jobs/' + id + '/download?_wpnonce=' + encodeURIComponent(SF.nonce), 'primary')); }
			if (job.type === 'import' && st === 'completed' && job.report && job.report.backup_id) { a.push(link(__('Go to backups', 'sitecourier'), '#/backups', 'primary')); }
			if (['migrate', 'replace'].includes(job.type) && job.report && job.report.backup_id && !job.dry_run) {
				const env = envs.find((e) => e.id === Number(job.env_id)), host = job.type === 'replace' ? SF.site.host : destHost(env, job.params.direction);
				a.push(btn(__('Roll back', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: __('Roll back', 'sitecourier'), text: sprintf(/* translators: %s: domain name */ __('Restore %s to the backup taken before this job. Newer changes there are lost.', 'sitecourier'), host), expected: host, label: __('Roll back', 'sitecourier'), onConfirm: async (v) => { const j = await api('POST', '/jobs/' + id + '/rollback', { confirm: v }); go('#/jobs/' + j.id); } }) } }));
			}
			mount(actions, a);
		}
		function row(name, v) { return v === undefined || v === null || v === '' ? null : [name, v]; }
		function drawDetail() {
			const r = job.report || {}, out = [];
			if (r.source) { out.push(kv([row(__('Source', 'sitecourier'), r.source), row(__('Destination', 'sitecourier'), r.destination)].filter(Boolean))); }
			const pairs = [row(__('Backup taken', 'sitecourier'), r.backup_id ? '#' + r.backup_id + ' ' + (r.backup_verified || r.verified ? __('(verified)', 'sitecourier') : __('(not verified)', 'sitecourier')) : null), row(__('Replacements made', 'sitecourier'), r.replacements_made), row(__('Rows changed', 'sitecourier'), r.rows_changed), row(__('Files installed', 'sitecourier'), r.files_installed), row(__('Files replaced', 'sitecourier'), r.files_replaced), row(__('Files deleted', 'sitecourier'), r.files_deleted), r.files ? row(__('Files to transfer', 'sitecourier'), r.files.to_transfer + ' (' + bytes(r.files.bytes) + ')' + (r.files.to_delete ? ', ' + sprintf(/* translators: %s: number of files */ __('%s to delete', 'sitecourier'), Array.isArray(r.files.to_delete) ? r.files.to_delete.length : r.files.to_delete) : '')) : null, r.left_out && Object.keys(r.left_out).length ? row(__('Left out', 'sitecourier'), leftOut({ skip_spam: r.left_out.skip_spam, skip_revisions: r.left_out.skip_revisions, empty_tables: r.left_out.empty })) : null, row(__('Estimated database size', 'sitecourier'), r.db_bytes_estimated ? bytes(r.db_bytes_estimated) : null), row(__('Zip size', 'sitecourier'), r.zip_bytes ? bytes(r.zip_bytes) : null), row(__('Copied to', 'sitecourier'), (r.uploaded || []).join(', ')), row(__('Skipped serialized values', 'sitecourier'), r.serialized_skipped)].filter(Boolean);
			if (pairs.length) { out.push(kv(pairs)); }
			if (r.warnings && r.warnings.length) { out.push(h('h3', null, __('Warnings', 'sitecourier')), h('ul', { class: 'sf-list' }, r.warnings.map((x) => h('li', null, badge('warning'), ' ', x)))); }
			if (r.validation && r.validation.length) { out.push(h('h3', null, __('Validation', 'sitecourier')), h('ul', { class: 'sf-list' }, r.validation.map((x) => h('li', null, x)))); }
			if (Array.isArray(r.tables) && r.tables.length) { out.push(h('h3', null, __('Tables', 'sitecourier')), table([__('Table', 'sitecourier'), __('Rows', 'sitecourier')], r.tables.map((t) => tr(t.table, fmt(t.rows))))); } else if (r.db_counts && typeof r.db_counts === 'object') { out.push(h('h3', null, __('Tables', 'sitecourier')), table([__('Table', 'sitecourier'), __('Rows', 'sitecourier')], Object.keys(r.db_counts).map((k) => tr(k, fmt(r.db_counts[k]))))); }
			if (r.replacements && r.replacements.length) { out.push(h('h3', null, __('Address replacements', 'sitecourier')), h('ul', { class: 'sf-list sf-mono' }, r.replacements.map((x) => h('li', { class: 'sf-break' }, fmt(x))))); }
			if (r.files_skipped && r.files_skipped.length) { out.push(h('h3', null, __('Files skipped', 'sitecourier')), h('ul', { class: 'sf-list sf-mono' }, r.files_skipped.slice(0, 50).map((x) => h('li', { class: 'sf-break' }, x)))); }
			if (r.replacement_preview && r.replacement_preview.length) {
				out.push(h('h3', null, __('Replacement preview', 'sitecourier')), h('p', { class: 'sf-help' }, job.type === 'replace' ? (job.dry_run ? __('Every table was searched. Nothing was changed; these are examples of what would change.', 'sitecourier') : __('Examples of what changed.', 'sitecourier')) : __('Sample only: taken from the first rows of a few tables. Nothing was changed.', 'sitecourier')),
					r.replacement_preview.map((t) => h('div', { class: 'sf-sample' }, h('h4', null, job.type === 'replace' ? sprintf(/* translators: 1: table name, 2: number of replacements, 3: number of cells, 4: rows changed, 5: rows checked */ __('%1$s: %2$s replacement(s) in %3$s cell(s), %4$s of %5$s rows', 'sitecourier'), t.table, t.replacements, t.cells, t.rows_changed, t.rows_sampled) : sprintf(/* translators: 1: table name, 2: number of replacements, 3: number of rows */ __('%1$s: %2$s replacement(s) in %3$s sampled rows', 'sitecourier'), t.table, t.replacements, t.rows_sampled)), (t.examples || []).map((x) => h('div', { class: 'sf-diff' }, h('div', { class: 'sf-mono sf-break' }, h('span', { class: 'sf-tag' }, __('Sample before', 'sitecourier')), ' ', x.before), h('div', { class: 'sf-mono sf-break' }, h('span', { class: 'sf-tag' }, __('Sample after', 'sitecourier')), ' ', x.after), h('div', { class: 'sf-help' }, sprintf(/* translators: %s: database column name */ __('Column: %s', 'sitecourier'), x.column)))))));
			}
			mount(detail, out.length ? card(__('Report', 'sitecourier'), out) : null);
			mount(logBox, card(__('Job log', 'sitecourier'), (job.log || []).length ? table([__('Time', 'sitecourier'), __('Level', 'sitecourier'), __('Message', 'sitecourier')], job.log.map((l) => tr(when(l.created_at), badge(l.level), l.message))) : h('p', { class: 'sf-muted' }, __('No log entries yet.', 'sitecourier'))));
		}
		function refresh() {
			drawHead(); drawBars(); drawActions(); drawDetail();
			const pr = job.progress || {};
			mount(prog, label(job.status) + ' — ' + label(job.stage) + (pr.bytes_total > 0 && !job.dry_run ? ', ' + sprintf(/* translators: %d: percentage */ __('%d%% of data', 'sitecourier'), Math.floor(pr.bytes_done / pr.bytes_total * 100)) : ''), pr.current && !FINAL.includes(job.status) ? h('span', { class: 'sf-help sf-mono sf-break' }, sprintf(/* translators: %s: current file or table */ __('Now: %s', 'sitecourier'), pr.current)) : null);
		}
		function authLost(e) {
			const s = errStatus(e);
			if ((s === 401 || s === 403) && job.params && job.params.direction === 'pull') {
				let tok = null; try { tok = sessionStorage.getItem('sf_relogin_' + id); sessionStorage.removeItem('sf_relogin_' + id); } catch (x) { /* private mode */ }
				if (tok) {
					mount(msg, notice(__('The database was replaced. Signing you back in…', 'sitecourier'), 'info'));
					const fd = new FormData(); fd.append('action', 'sitecourier_relogin'); fd.append('token', tok);
					fetch(SF.ajax, { method: 'POST', body: fd, credentials: 'same-origin' }).then((r) => r.json()).then((r) => { if (r && r.success) { location.reload(); } else { mount(msg, notice((r && r.data && r.data.message) || __('Please log in again.', 'sitecourier'), 'warn'), h('p', null, h('a', { class: 'sf-btn sf-btn--primary', href: SF.site.home.replace(/\/$/, '') + '/wp-login.php' }, __('Go to login', 'sitecourier')))); } }).catch(() => {});
					return true;
				}
				const lg = safeUrl(SF.site.home.replace(/\/$/, '') + '/wp-login.php');
				mount(msg, notice(__("This site's database was replaced. Log in again with an account from the source site.", 'sitecourier'), 'info'), lg ? h('p', null, h('a', { class: 'sf-btn sf-btn--primary', href: lg }, __('Go to login', 'sitecourier'))) : null);
				return true;
			}
			return false;
		}
		async function startLoop() {
			if (looping) { return; }
			looping = true;
			try {
				while (live(g) && ['pending', 'running'].includes(job.status)) {
					try {
						const j = await api('POST', '/jobs/' + id + '/step');
						if (!live(g)) { return; }
						job = j;
						const pr = j.progress || {};
						if (pr.bytes_total > 0) { samples.push({ t: Date.now(), b: Number(pr.bytes_done) || 0 }); if (samples.length > SPEED_WINDOW) { samples.shift(); } }
						refresh(); clear(msg);
					} catch (e) { if (live(g)) { if (!authLost(e)) { mount(msg, notice(errMsg(e), 'danger')); } } return; }
					await sleep(1000);
				}
			} finally { looping = false; }
		}
		const view = page(__('Job', 'sitecourier'), null, link(__('← All jobs', 'sitecourier'), '#/jobs'), msg, card(null, head, prog, bars, actions), detail, logBox);
		refresh();
		if (['pending', 'running'].includes(job.status)) { setTimeout(startLoop, 0); }
		return view;
	}

	/* ====================== Find & replace (this site) ====================== */
	async function findReplace() {
		const tabs = await api('GET', '/replace/tables');
		const reps = [['', '']], sel = new Set(tabs);
		let scoped = false;
		const rep = h('div'), tbox = h('div');
		const drawReps = () => mount(rep, reps.map((r, i) => h('div', { class: 'sf-row' }, h('input', { class: 'sf-input', type: 'text', placeholder: __('Find', 'sitecourier'), 'aria-label': __('Find', 'sitecourier'), value: r[0], oninput: (ev) => { r[0] = ev.target.value; } }), h('input', { class: 'sf-input', type: 'text', placeholder: __('Replace with', 'sitecourier'), 'aria-label': __('Replace with', 'sitecourier'), value: r[1], oninput: (ev) => { r[1] = ev.target.value; } }), reps.length > 1 ? btn(__('Remove', 'sitecourier'), { attrs: { onclick: () => { reps.splice(i, 1); drawReps(); } } }) : null)), reps.length < 20 ? btn(__('Add another', 'sitecourier'), { attrs: { onclick: () => { reps.push(['', '']); drawReps(); } } }) : null);
		drawReps();
		tbox.hidden = true;
		mount(tbox, checklist(tabs, sel, null, nTables));
		const body = () => {
			const pairs = reps.filter((r) => r[0] !== '');
			if (!pairs.length) { throw new Error(__('Enter the text to find.', 'sitecourier')); }
			if (scoped && !sel.size) { throw new Error(__('Select at least one table.', 'sitecourier')); }
			return { type: 'replace', pairs, tables: scoped ? [...sel] : undefined };
		};
		return page(__('Find & replace', 'sitecourier'), __('Change text in this site\'s database. Serialized and JSON data stay valid.', 'sitecourier'),
			card(null, h('fieldset', { class: 'sf-fieldset' }, h('legend', null, __('Replace', 'sitecourier')), h('p', { class: 'sf-help' }, __('Matched literally, also inside serialized, JSON and URL-encoded values. A match directly followed by a letter, digit, "_" or "-" is left alone, so "old.com" does not change "old.company".', 'sitecourier')), rep),
				h('fieldset', { class: 'sf-fieldset' }, h('legend', null, __('Tables', 'sitecourier')), check(__('Only some tables', 'sitecourier'), false, (ev) => { scoped = ev.target.checked; tbox.hidden = !scoped; }, null, __('Otherwise every table of this site is searched. SiteCourier\'s own data is never touched.', 'sitecourier')), tbox),
				h('div', { class: 'sf-actions' },
					btn(__('Run dry run', 'sitecourier'), { attrs: { onclick: onclickRun(async () => { const j = await api('POST', '/jobs', Object.assign(body(), { dry_run: true, label: 'Find & replace dry run' })); go('#/jobs/' + j.id); }) } }),
					btn(__('Replace…', 'sitecourier'), { kind: 'danger', attrs: { onclick: onclickRun(async () => { body(); typedModal({ title: __('Replace text in the database', 'sitecourier'), text: sprintf(/* translators: %s: domain name */ __('This changes %s. A verified backup of the affected tables is taken first and you can roll back from the job page.', 'sitecourier'), SF.site.host), expected: SF.site.host, label: __('Replace', 'sitecourier'), onConfirm: async (v) => { const j = await api('POST', '/jobs', Object.assign(body(), { confirm: v, label: __('Find & replace', 'sitecourier') })); go('#/jobs/' + j.id); } }); }) } }))));
	}

	/* ====================== Jobs / History ====================== */
	async function jobsTable(limit) {
		const [jobs, envs] = await Promise.all([api('GET', '/jobs?limit=' + (limit || 100)), getEnvs().catch(() => [])]);
		const box = h('div');
		let f = '';
		const draw = () => {
			const list = jobs.filter((j) => !f || j.status === f);
			mount(box, list.length ? table([__('Job', 'sitecourier'), __('Type', 'sitecourier'), __('Environment', 'sitecourier'), __('Status', 'sitecourier'), __('Stage', 'sitecourier'), __('Started', 'sitecourier'), ''], list.map((j) => tr(h('a', { href: '#/jobs/' + j.id }, '#' + j.id + (j.params && j.params.label ? ' ' + j.params.label : '')), label(j.type) + (j.dry_run ? ' ' + __('(dry run)', 'sitecourier') : '') + (j.params && j.params.direction ? ' · ' + j.params.direction : ''), j.env_id ? envName(envs, j.env_id) : __('This site', 'sitecourier'), badge(j.status), label(j.stage), when(j.created_at), link(__('Open', 'sitecourier'), '#/jobs/' + j.id)))) : empty(__('No jobs match.', 'sitecourier'), link(__('New migration', 'sitecourier'), '#/migrate?fresh=1', 'primary')));
		};
		draw();
		return card(__('Jobs', 'sitecourier'), field(__('Status', 'sitecourier'), select([['', __('All', 'sitecourier')], 'pending', 'running', 'paused', 'awaiting_approval', 'completed', 'failed', 'cancelled'], '', (ev) => { f = ev.target.value; draw(); }, __('Filter by status', 'sitecourier'))), box);
	}
	async function jobsView() { return page(__('Jobs', 'sitecourier'), null, await jobsTable()); }

	async function history() {
		const box = h('div');
		const load = async (lv) => { mount(box, loading()); const rows = await api('GET', '/log?limit=200' + (lv ? '&level=' + encodeURIComponent(lv) : '')); mount(box, rows.length ? table([__('Time', 'sitecourier'), __('Level', 'sitecourier'), __('User', 'sitecourier'), __('Event', 'sitecourier'), __('Message', 'sitecourier'), __('Job', 'sitecourier')], rows.map((l) => tr(when(l.created_at), badge(l.level), l.user_login || '-', l.event, l.message, l.job_id ? h('a', { href: '#/jobs/' + Number(l.job_id) }, '#' + Number(l.job_id)) : '-'))) : empty(__('Nothing logged yet.', 'sitecourier'))); };
		const view = page(__('History', 'sitecourier'), __('Jobs and the audit log.', 'sitecourier'), await jobsTable(50), card(__('Audit log', 'sitecourier'), field(__('Level', 'sitecourier'), select([['', __('All', 'sitecourier')], 'info', 'warning', 'error'], '', (ev) => load(ev.target.value).catch(fail), __('Filter by level', 'sitecourier'))), box));
		await load('');
		return view;
	}

	/* ====================== Backups ====================== */
	function pickTargets(targets, onPick) {
		const sel = new Set(targets.filter((t) => t.connected).map((t) => t.id));
		modal(__('Copy to offsite storage', 'sitecourier'), h('div', null, h('p', null, __('Choose where to upload the backup zip.', 'sitecourier')), targets.map((t) => check(t.name + ' (' + (OFFSITE[t.type] ? OFFSITE[t.type][0] : t.type) + ')', sel.has(t.id), (ev) => { ev.target.checked ? sel.add(t.id) : sel.delete(t.id); }, t.connected ? null : { disabled: true }, t.connected ? null : __('Not connected yet (Settings → Offsite storage).', 'sitecourier')))),
			(close) => { const ok = h('button', { type: 'button', class: 'sf-btn sf-btn--primary' }, __('Upload', 'sitecourier')); ok.addEventListener('click', () => run(ok, async () => { if (!sel.size) { throw new Error(__('Choose at least one storage.', 'sitecourier')); } await onPick([...sel]); close(); })); return [h('button', { type: 'button', class: 'sf-btn', onclick: close }, __('Cancel', 'sitecourier')), ok]; });
	}
	function offsiteFiles(t) {
		const box = h('div', null, h('p', { class: 'sf-muted' }, __('Loading…', 'sitecourier')));
		const pw = h('input', { class: 'sf-input', type: 'password', autocomplete: 'new-password' });
		api('GET', '/offsite/' + t.id + '/files').then((files) => mount(box, files.length ? h('div', null, field(__('Zip password (only if the backup is encrypted)', 'sitecourier'), pw), table([__('File', 'sitecourier'), __('Size', 'sitecourier'), __('Uploaded', 'sitecourier'), ''], files.map((f) => tr(h('span', { class: 'sf-break' }, f.name), bytes(f.size), when(f.modified), btn(__('Import', 'sitecourier'), { attrs: { title: __('Download this zip and add it to the backup list. Nothing is restored until you click Restore.', 'sitecourier'), onclick: onclickRun(async () => { const j = await api('POST', '/jobs', { type: 'import', from: { target: t.id, id: f.id }, password: pw.value }); go('#/jobs/' + j.id); }) } }))))) : h('p', { class: 'sf-muted' }, __('No backup zips there yet.', 'sitecourier')))).catch((e) => mount(box, notice(errMsg(e), 'danger')));
		return box;
	}
	/** Resumable upload: start, raw chunks (retry 3x, resume from the server's count on 409), finish. */
	async function chunkedImport(f, password, ctl, onProgress) {
		const send = async (url, blob) => {
			const r = await fetch(url, { method: 'POST', body: blob, headers: { 'X-WP-Nonce': SF.nonce, 'Content-Type': 'application/octet-stream' }, credentials: 'same-origin', signal: ctl.ac.signal });
			const d = await r.json().catch(() => ({}));
			if (!r.ok) { const e = new Error(d.message || sprintf(/* translators: %s: HTTP status code */ __('Upload failed (%s).', 'sitecourier'), r.status)); e.data = Object.assign({}, d.data, { status: r.status }); throw e; }
			return d;
		};
		const s = await api('POST', '/backups/import/start', { size: f.size, name: f.name });
		ctl.key = s.upload;
		const base = SF.root + '/backups/import/chunk';
		let got = s.received || 0, tries = 0;
		try {
			while (got < f.size && !ctl.stop) {
				try {
					got = (await send(base + (base.includes('?') ? '&' : '?') + 'upload=' + s.upload + '&offset=' + got, f.slice(got, Math.min(f.size, got + s.chunk)))).received;
					tries = 0;
				} catch (e) {
					if (ctl.stop) { break; }
					if (errStatus(e) === 409 && e.data && Number.isFinite(e.data.received)) { got = e.data.received; }
					if (errStatus(e) === 413 || ++tries > 3) { throw e; }
					await sleep(1000 * tries);
				}
				onProgress(got);
			}
			if (ctl.stop) { return null; }
			return await api('POST', '/backups/import/finish', { upload: s.upload, password });
		} catch (e) {
			api('DELETE', '/backups/import/' + s.upload).catch(() => {}); // Free the partial file.
			throw e;
		}
	}
	async function backups() {
		const [list, targets] = await Promise.all([api('GET', '/backups'), api('GET', '/offsite').catch(() => [])]);
		const reload = () => render();
		const rootSel = new Set(['themes', 'plugins', 'mu-plugins']);
		let db = true;
		const create = card(__('Create a backup', 'sitecourier'), h('p', { class: 'sf-muted' }, __('A safety copy of this site, kept on this server.', 'sitecourier')), check(__('Database', 'sitecourier'), true, (ev) => { db = ev.target.checked; }),
			h('div', { class: 'sf-checks' }, [...ROOTS, ['content', __('Whole wp-content', 'sitecourier')]].map((r) => check(r[1], rootSel.has(r[0]), (ev) => { ev.target.checked ? rootSel.add(r[0]) : rootSel.delete(r[0]); }))),
			h('div', { class: 'sf-actions' }, btn(__('Create backup', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(async () => { if (!db && !rootSel.size) { throw new Error(__('Choose something to back up.', 'sitecourier')); } const j = await api('POST', '/jobs', { type: 'backup', db, roots: [...rootSel] }); go('#/jobs/' + j.id); }) } })));
		const rows = list.map((b) => tr('#' + b.id, label(b.kind), b.label || '-', when(b.created_at), badge(b.verified ? 'verified' : 'pending', b.verified ? 'success' : 'warn'), String(Object.keys(b.tables || {}).length), b.files ? Number(b.files.files || 0).toLocaleString() + ' (' + bytes(b.files.bytes) + ')' : '0', badge(b.status),
			h('div', { class: 'sf-actions sf-actions--wrap' },
				b.status === 'available' ? btn(__('Download zip', 'sitecourier'), { attrs: { title: __('Build a portable zip of this backup (database + files) to download or import on another site.', 'sitecourier'), onclick: onclickRun(async () => { const j = await api('POST', '/jobs', { type: 'export', backup_id: b.id }); go('#/jobs/' + j.id); }) } }) : null,
				b.status === 'available' && targets.length ? btn(__('Copy offsite', 'sitecourier'), { attrs: { title: __('Upload this backup to your offsite storage.', 'sitecourier'), onclick: () => pickTargets(targets, async (ids) => { const j = await api('POST', '/jobs', { type: 'export', backup_id: b.id, upload_to: ids, remove_zip: true }); go('#/jobs/' + j.id); }) } }) : null,
				btn(__('Verify', 'sitecourier'), { attrs: { onclick: onclickRun(async () => { const r = await api('POST', '/backups/' + b.id + '/verify'); toast((r.verified ? sprintf(/* translators: %s: backup ID */ __('Backup #%s is verified.', 'sitecourier'), b.id) : sprintf(/* translators: %s: backup ID */ __('Backup #%s failed verification.', 'sitecourier'), b.id)), r.verified ? 'success' : 'error'); reload(); }) } }),
				btn(__('Restore', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: sprintf(/* translators: %s: backup ID */ __('Restore backup #%s', 'sitecourier'), b.id), text: __('This replaces the current database and files of this site with the backup.', 'sitecourier'), expected: SF.site.host, label: __('Restore', 'sitecourier'), onConfirm: async (v) => { const j = await api('POST', '/jobs', { type: 'restore', backup_id: b.id, confirm: v }); go('#/jobs/' + j.id); } }) } }),
				btn(__('Delete', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: sprintf(/* translators: %s: backup ID */ __('Delete backup #%s', 'sitecourier'), b.id), text: __('This permanently deletes the backup.', 'sitecourier'), expected: 'delete', label: __('Delete', 'sitecourier'), onConfirm: async () => { await api('DELETE', '/backups/' + b.id, { confirm: 'delete' }); reload(); } }) } }))));
		const file = h('input', { type: 'file', accept: '.zip,application/zip', class: 'sf-input' });
		const ipw = h('input', { class: 'sf-input', type: 'password', autocomplete: 'new-password' });
		const prog = h('div'), ctl = { ac: null, key: null, stop: false };
		const cancelUp = () => { ctl.stop = true; if (ctl.ac) { ctl.ac.abort(); } if (ctl.key) { api('DELETE', '/backups/import/' + ctl.key).catch(() => {}); } };
		onLeave(cancelUp);
		const startUp = async () => {
			const f = file.files[0];
			if (!f) { throw new Error(__('Choose a zip file first.', 'sitecourier')); }
			if (!f.size) { throw new Error(__('That file is empty.', 'sitecourier')); }
			ctl.ac = new AbortController(); ctl.key = null; ctl.stop = false;
			const fill = h('div', { class: 'sf-bar__fill' }), txt = h('span', { class: 'sf-mono' }), track = h('div', { class: 'sf-bar__track', role: 'progressbar', 'aria-label': __('Upload', 'sitecourier'), 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': '0' }, fill);
			const show = (n) => { const pct = Math.min(100, Math.floor(n / f.size * 100)); fill.style.width = pct + '%'; track.setAttribute('aria-valuenow', String(pct)); txt.textContent = bytes(n) + ' / ' + bytes(f.size) + ' (' + pct + '%)'; };
			show(0);
			mount(prog, h('div', { class: 'sf-bar' }, h('div', { class: 'sf-bar__head' }, h('span', null, __('Uploading', 'sitecourier')), txt), track), h('div', { class: 'sf-actions' }, btn(__('Cancel upload', 'sitecourier'), { attrs: { onclick: cancelUp } })));
			try {
				const j = await chunkedImport(f, ipw.value, ctl, show);
				if (j) { go('#/jobs/' + j.id); } else { toast(__('Upload cancelled.', 'sitecourier')); }
			} finally { ctl.key = null; clear(prog); }
		};
		const imp = card(__('Import a backup', 'sitecourier'), h('p', { class: 'sf-muted' }, __('Upload a SiteCourier backup zip (from "Download zip" on any site). It is added to the list below; nothing changes until you click Restore.', 'sitecourier')),
			field(__('Zip password (only if the backup is encrypted)', 'sitecourier'), ipw), field(__('Backup zip', 'sitecourier'), file, __('Big files are uploaded in pieces, so the server upload limit does not apply.', 'sitecourier')),
			h('div', { class: 'sf-actions' }, btn(__('Upload and import', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(startUp) } })), prog);
		const remote = targets.filter((t) => t.connected).map((t) => card(sprintf(/* translators: %s: storage name */ __('In %s', 'sitecourier'), t.name), offsiteFiles(t)));
		return page(__('Backups', 'sitecourier'), __('SiteCourier takes one automatically before every migration.', 'sitecourier'), create, imp, card(__('Your backups', 'sitecourier'), list.length ? table([__('ID', 'sitecourier'), __('Kind', 'sitecourier'), __('Label', 'sitecourier'), __('Created', 'sitecourier'), __('Verified', 'sitecourier'), __('Tables', 'sitecourier'), __('Files', 'sitecourier'), __('Status', 'sitecourier'), __('Actions', 'sitecourier')], rows) : empty(__('No backups yet. Create one above.', 'sitecourier'))), remote);
	}

	/* ====================== Profiles ====================== */
	async function profiles() {
		const [list, envs] = await Promise.all([api('GET', '/profiles'), getEnvs()]);
		const reload = () => render();
		const rows = list.map((pr) => {
			const env = envs.find((e) => e.id === pr.env_id), dir = pr.params && pr.params.direction === 'pull' ? 'pull' : 'push', host = destHost(env, dir);
			return tr(h('strong', null, pr.name), sprintf(dir === 'push' ? /* translators: %s: site name */ __('Push to %s', 'sitecourier') : /* translators: %s: site name */ __('Pull from %s', 'sitecourier'), envName(envs, pr.env_id)), pr.schedule ? label(pr.schedule) : __('Manual', 'sitecourier'), when(pr.last_run),
				h('div', { class: 'sf-actions sf-actions--wrap' },
					btn(__('Run', 'sitecourier'), { kind: 'primary', attrs: { onclick: () => typedModal({ title: sprintf(/* translators: %s: profile name */ __('Run "%s"', 'sitecourier'), pr.name), text: sprintf(/* translators: %s: domain name */ __('This overwrites %s.', 'sitecourier'), host), expected: host, label: __('Run now', 'sitecourier'), onConfirm: async (v) => { const j = await api('POST', '/profiles/' + pr.id + '/run', { confirm: v }); go('#/jobs/' + j.id); } }) } }),
					btn(__('Edit', 'sitecourier'), { attrs: { onclick: () => { wiz = fromParams(pr.params || {}); wiz.profileId = pr.id; wiz.name = pr.name; wiz.schedule = pr.schedule || ''; wiz.label = (pr.params || {}).label || ''; wiz.step = 2; go('#/migrate'); } } }),
					btn(__('Duplicate', 'sitecourier'), { attrs: { onclick: onclickRun(async () => { await api('POST', '/profiles/' + pr.id + '/duplicate'); reload(); }) } }),
					btn(__('Rename', 'sitecourier'), { attrs: { onclick: () => renameProfile(pr, reload) } }),
					btn(__('Delete', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: __('Delete profile', 'sitecourier'), text: sprintf(/* translators: %s: profile name */ __('Delete "%s"?', 'sitecourier'), pr.name), expected: 'delete', label: __('Delete', 'sitecourier'), onConfirm: async () => { await api('DELETE', '/profiles/' + pr.id); reload(); } }) } })));
		});
		return page(__('Profiles', 'sitecourier'), __('Saved migrations you can run again or schedule.', 'sitecourier'), card(null, list.length ? table([__('Name', 'sitecourier'), __('Target', 'sitecourier'), __('Schedule', 'sitecourier'), __('Last run', 'sitecourier'), __('Actions', 'sitecourier')], rows) : empty(__('No profiles yet. Set up a migration and choose "Save as profile".', 'sitecourier'), link(__('New migration', 'sitecourier'), '#/migrate?fresh=1', 'primary'))));
	}
	function renameProfile(pr, done) {
		const name = h('input', { class: 'sf-input', type: 'text', value: pr.name });
		const sched = pr.schedule || '', need = (pr.params || {}).scheduled_confirm || '';
		const typed = h('input', { class: 'sf-input', type: 'text', autocomplete: 'off', 'aria-label': __('Type the destination domain', 'sitecourier') });
		modal(__('Rename profile', 'sitecourier'), h('div', null, field(__('Name', 'sitecourier'), name), sched ? field(sprintf(/* translators: 1: domain name, 2: schedule such as hourly */ __('Type %1$s to keep the %2$s schedule', 'sitecourier'), need, sched), typed) : null),
			(close) => { const ok = btn(__('Save', 'sitecourier'), { kind: 'primary' }); ok.addEventListener('click', () => run(ok, async () => {
				if (sched && typed.value !== need) { throw new Error(sprintf(/* translators: %s: domain name */ __('Type the destination domain (%s) to keep the schedule.', 'sitecourier'), need)); }
				const params = Object.assign({}, pr.params); delete params.scheduled_confirm;
				await api('PUT', '/profiles/' + pr.id, { name: name.value, params, schedule: sched, confirm: typed.value }); close(); done();
			})); return [btn(__('Cancel', 'sitecourier'), { attrs: { onclick: close } }), ok]; });
	}

	/* ====================== Settings ====================== */
	async function settingsView() {
		const s = await api('GET', '/settings');
		const f = {
			backup_retention: h('input', { class: 'sf-input', type: 'number', min: 1, value: s.backup_retention }),
			production_approval: h('input', { type: 'checkbox', checked: !!s.production_approval }), notify_email: h('input', { class: 'sf-input', type: 'email', value: s.notify_email || '', autocomplete: 'off' }),
			notify_success: h('input', { type: 'checkbox', checked: !!s.notify_success }), notify_failure: h('input', { type: 'checkbox', checked: !!s.notify_failure }),
			rows_per_batch: h('input', { class: 'sf-input', type: 'number', min: 1, max: 5000, value: s.rows_per_batch }),
			chunk_mb: h('input', { class: 'sf-input', type: 'number', min: 0.0625, max: 64, step: 'any', value: Math.round(s.chunk_bytes / 1048576 * 100) / 100 }),
			time_budget: h('input', { class: 'sf-input', type: 'number', min: 5, max: 60, value: s.time_budget }),
		};
		f.backup_password = h('input', { class: 'sf-input', type: 'password', autocomplete: 'new-password', placeholder: s.backup_password_set ? __('Saved. Type a new one to change it.', 'sitecourier') : '' });
		const lbl = (c, t, help) => h('label', { class: 'sf-check sf-check--block' }, c, h('span', null, t, help ? h('span', { class: 'sf-help' }, help) : null));
		return page(__('Settings', 'sitecourier'), null, card(null, h('form', { onsubmit: (ev) => { ev.preventDefault(); run(ev.target.querySelector('button[type=submit]'), async () => {
			settings = await api('POST', '/settings', { backup_retention: Number(f.backup_retention.value), production_approval: f.production_approval.checked, notify_email: f.notify_email.value.trim(), notify_success: f.notify_success.checked, notify_failure: f.notify_failure.checked, rows_per_batch: Number(f.rows_per_batch.value), chunk_bytes: Math.round(Number(f.chunk_mb.value) * 1048576), time_budget: Number(f.time_budget.value), backup_password: f.backup_password.value });
			toast(__('Settings saved.', 'sitecourier'), 'success'); render();
		}); } },
			field(__('Backups to keep', 'sitecourier'), f.backup_retention, __('Older automatic backups are removed.', 'sitecourier')), lbl(f.production_approval, __('Production approval', 'sitecourier'), __('Jobs that change a production site need approval from a second administrator.', 'sitecourier')),
			field(__('Backup zip password', 'sitecourier'), h('div', { class: 'sf-actions' }, f.backup_password, badge(s.backup_password_set ? __('Saved', 'sitecourier') : __('Not set', 'sitecourier'), s.backup_password_set ? 'success' : 'neutral'), s.backup_password_set ? btn(__('Clear', 'sitecourier'), { attrs: { onclick: onclickRun(async () => { settings = await api('POST', '/settings', { backup_password_clear: true }); toast(__('Backup password cleared.', 'sitecourier'), 'success'); render(); }) } }) : null), __('Optional. Zips are encrypted with AES-256. Keep this password: without it the zip cannot be restored.', 'sitecourier')),
			field(__('Notification email', 'sitecourier'), f.notify_email), lbl(f.notify_success, __('Email me when a job finishes', 'sitecourier')), lbl(f.notify_failure, __('Email me when a job fails', 'sitecourier')),
			mode === 'advanced' ? [field(__('Rows per batch', 'sitecourier'), f.rows_per_batch, __('Max 5000.', 'sitecourier')), field(__('Upload chunk size (MB)', 'sitecourier'), f.chunk_mb), field(__('Time budget per step (seconds)', 'sitecourier'), f.time_budget, __('Between 5 and 60. Lower it on slow hosts.', 'sitecourier'))] : h('p', { class: 'sf-help' }, __('Switch to Advanced mode to change batch size, chunk size and time budget.', 'sitecourier')),
			h('div', { class: 'sf-actions' }, h('button', { type: 'submit', class: 'sf-btn sf-btn--primary' }, __('Save settings', 'sitecourier')))),
			h('p', { class: 'sf-privacy' }, __('SiteCourier sends no telemetry. It only talks to sites you connect.', 'sitecourier'))), await offsiteCard(s));
	}

	const OFFSITE = {
		gdrive: ['Google Drive', __('In Google Cloud Console create an OAuth client (type "Web application"), enable the Google Drive API and add the redirect URI below. SiteCourier only sees files it created.', 'sitecourier'), [['client_id', __('Client ID', 'sitecourier')], ['client_secret', __('Client secret', 'sitecourier'), true]]],
		dropbox: ['Dropbox', __('In the Dropbox App Console create an app ("App folder" access, files.content.write + files.content.read) and add the redirect URI below.', 'sitecourier'), [['client_id', __('App key', 'sitecourier')], ['client_secret', __('App secret', 'sitecourier'), true]]],
		s3: ['S3-compatible', __('Amazon S3, Backblaze B2, Cloudflare R2, Wasabi, DigitalOcean Spaces or MinIO. Use a key that can only access this bucket.', 'sitecourier'), [['endpoint', __('Endpoint (leave empty for Amazon S3)', 'sitecourier'), false, __('e.g. https://s3.eu-central-003.backblazeb2.com or https://<account>.r2.cloudflarestorage.com', 'sitecourier')], ['region', __('Region', 'sitecourier'), false, __('e.g. eu-central-1. R2: auto.', 'sitecourier')], ['bucket', __('Bucket', 'sitecourier')], ['access_key', __('Access key ID', 'sitecourier')], ['secret_key', __('Secret access key', 'sitecourier'), true], ['prefix', __('Folder in the bucket', 'sitecourier'), false, __('Optional, e.g. backups/mysite', 'sitecourier')]]],
		webdav: ['WebDAV', __('Nextcloud, ownCloud, Synology/QNAP NAS or any WebDAV server. Nextcloud: use an app password.', 'sitecourier'), [['url', __('Folder address', 'sitecourier'), false, __('e.g. https://cloud.example.com/remote.php/dav/files/me/Backups', 'sitecourier')], ['username', __('Username', 'sitecourier')], ['password', __('Password', 'sitecourier'), true]]],
	};
	async function offsiteCard(s) {
		const list = await api('GET', '/offsite').catch(() => []);
		const q = parseHash().query;
		const auto = new Set(s.offsite_auto || []);
		const form = h('div');
		const drawForm = (t) => {
			const type = t ? t.type : (form.dataset.type || 'gdrive'), def = OFFSITE[type], vals = {};
			const name = h('input', { class: 'sf-input', type: 'text', value: t ? t.name : def[0] });
			mount(form, h('fieldset', { class: 'sf-fieldset' }, h('legend', null, t ? sprintf(/* translators: %s: environment or storage name */ __('Edit %s', 'sitecourier'), t.name) : __('Add storage', 'sitecourier')),
				t ? null : field(__('Type', 'sitecourier'), select(Object.keys(OFFSITE).map((k) => [k, OFFSITE[k][0]]), type, (ev) => { form.dataset.type = ev.target.value; drawForm(null); }, __('Storage type', 'sitecourier'))),
				h('p', { class: 'sf-help' }, def[1]),
				['gdrive', 'dropbox'].includes(type) ? field(__('Redirect URI', 'sitecourier'), h('input', { class: 'sf-input sf-mono', type: 'text', readOnly: true, value: SF.admin_page }), sprintf(/* translators: %s: provider name */ __('Paste this into the app settings at %s.', 'sitecourier'), def[0])) : null,
				field(__('Name', 'sitecourier'), name, __('Shown in SiteCourier only.', 'sitecourier')),
				def[2].map((d) => { const i = h('input', { class: 'sf-input', type: d[2] ? 'password' : 'text', autocomplete: 'off', value: t ? (t.fields[d[0]] || '') : '' }); vals[d[0]] = i; return field(d[1], i, d[3] || (d[2] && t ? __('Leave as is to keep the saved value.', 'sitecourier') : null)); }),
				h('div', { class: 'sf-actions' }, btn(t ? __('Save', 'sitecourier') : __('Add storage', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(async () => { const fields = {}; Object.keys(vals).forEach((k) => { fields[k] = vals[k].value; }); await api('POST', '/offsite', { id: t ? t.id : '', type, name: name.value, fields }); toast(__('Storage saved.', 'sitecourier'), 'success'); render(); }) } }), t ? btn(__('Cancel', 'sitecourier'), { attrs: { onclick: () => drawForm(null) } }) : null)));
		};
		drawForm(null);
		const rows = list.map((t) => tr(h('strong', null, t.name), OFFSITE[t.type] ? OFFSITE[t.type][0] : t.type, badge(!t.connected ? 'not connected' : ['gdrive', 'dropbox'].includes(t.type) ? 'connected' : 'configured', t.connected ? 'success' : 'warn'),
			check(__('Auto', 'sitecourier'), auto.has(t.id), (ev) => { ev.target.checked ? auto.add(t.id) : auto.delete(t.id); run(null, async () => { settings = await api('POST', '/settings', { offsite_auto: [...auto] }); toast(__('Saved.', 'sitecourier'), 'success'); }); }, { 'aria-label': sprintf(/* translators: %s: storage name */ __('Copy every new backup to %s', 'sitecourier'), t.name) }),
			h('div', { class: 'sf-actions sf-actions--wrap' },
				['gdrive', 'dropbox'].includes(t.type) ? btn(t.connected ? __('Reconnect', 'sitecourier') : __('Connect', 'sitecourier'), { kind: t.connected ? null : 'primary', attrs: { onclick: onclickRun(async () => { const r = await api('POST', '/offsite/' + t.id + '/authorize'); const u = safeUrl(r.url); if (u) { location.href = u; } }) } }) : null,
				t.connected ? btn(__('Test', 'sitecourier'), { attrs: { onclick: onclickRun(async () => { const f = await api('GET', '/offsite/' + t.id + '/files'); toast(sprintf(/* translators: 1: storage name, 2: number of backup zips */ __('%1$s works (%2$s backup zip(s) there).', 'sitecourier'), t.name, f.length), 'success'); }) } }) : null,
				btn(__('Edit', 'sitecourier'), { attrs: { onclick: () => drawForm(t) } }),
				btn(__('Delete', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: sprintf(/* translators: %s: storage name */ __('Remove %s', 'sitecourier'), t.name), text: __('SiteCourier forgets this storage. Files already uploaded stay there.', 'sitecourier'), expected: 'delete', label: __('Remove', 'sitecourier'), onConfirm: async () => { await api('DELETE', '/offsite/' + t.id); render(); } }) } }))));
		return card(__('Offsite storage', 'sitecourier'), h('p', { class: 'sf-muted' }, __('Keep copies of your backups somewhere other than this server. Tick "Auto" to upload every new backup automatically.', 'sitecourier')),
			q.get('offsite') === '1' ? notice(__('Storage connected.', 'sitecourier'), 'success') : q.get('offsite') === '0' ? notice(__('Connecting failed. Check the client ID, secret and redirect URI, then try again (details in History).', 'sitecourier'), 'danger') : null,
			list.length ? table([__('Name', 'sitecourier'), __('Type', 'sitecourier'), __('Status', 'sitecourier'), __('Copy new backups', 'sitecourier'), __('Actions', 'sitecourier')], rows) : h('p', { class: 'sf-muted' }, __('No offsite storage yet.', 'sitecourier')), form);
	}

	/* ====================== Diagnostics ====================== */
	async function diagnostics() {
		const d = await api('GET', '/diagnostics');
		const rowsOf = (o) => Object.keys(o || {}).map((k) => tr(k, h('span', { class: 'sf-break' }, fmt(o[k]))));
		return page(__('Diagnostics', 'sitecourier'), __('Share this report with support. It contains no secrets.', 'sitecourier'),
			h('div', { class: 'sf-actions' }, btn(__('Copy report', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(async () => { await copyText(JSON.stringify(d, null, 2)); toast(__('Report copied.', 'sitecourier'), 'success'); }) } })),
			card(__('Checks', 'sitecourier'), table([__('Check', 'sitecourier'), __('Result', 'sitecourier'), __('Notes', 'sitecourier')], d.checks.map((c) => tr(c.label, checkBadge(c), c.help || '')))),
			card(__('Environment', 'sitecourier'), table([__('Key', 'sitecourier'), __('Value', 'sitecourier')], rowsOf(d.info))), card(__('Job runner', 'sitecourier'), table([__('Key', 'sitecourier'), __('Value', 'sitecourier')], rowsOf(d.budget).concat([tr(__('Next cron tick', 'sitecourier'), when(d.cron_next)), tr(__('Storage folder', 'sitecourier'), d.storage)]))),
			card(__('Allowed insecure hosts', 'sitecourier'), (d.allowed_hosts || []).length ? h('ul', { class: 'sf-list sf-mono' }, d.allowed_hosts.map((x) => h('li', null, x))) : h('p', { class: 'sf-muted' }, __('None. Only HTTPS peers are allowed.', 'sitecourier'))));
	}

	/* ====================== boot ====================== */
	mount(app,
		h('header', { class: 'sf-top' }, h('a', { class: 'sf-brand', href: '#/' }, 'SiteCourier'), h('span', { class: 'sf-site' }, SF.site.name || SF.site.host), h('span', { class: 'sf-spacer' }), modeBox),
		h('div', { class: 'sf-body' }, nav, main), toasts);

	api('GET', '/settings').then((s) => { settings = s; mode = s.mode === 'advanced' ? 'advanced' : 'beginner'; }).catch(fail).then(() => {
		window.addEventListener('hashchange', render);
		render();
	});
})();
