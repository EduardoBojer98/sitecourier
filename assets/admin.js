/* SiteCourier admin dashboard. Vanilla ES2018, no build step. All DOM is built with h(); server data is only ever set as text. */
(function () {
	'use strict';

	const SF = window.SiteCourier;
	const app = document.getElementById('sitecourier-app');
	if (!SF || !app || !window.wp || !window.wp.apiFetch) {
		if (app) { app.textContent = 'SiteCourier could not start (missing scripts).'; }
		return;
	}
	const wrap = app.closest('.sitecourier-wrap') || app;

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
		if (typeof v === 'boolean') { return v ? 'Yes' : 'No'; }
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
	async function upload(path, file) {
		const fd = new FormData(); fd.append('file', file);
		return window.wp.apiFetch({ url: SF.root + path, method: 'POST', headers: { 'X-WP-Nonce': SF.nonce }, body: fd });
	}
	const errMsg = (e) => (e && e.message) || 'Something went wrong.';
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
		const input = h('input', { type: 'text', autocomplete: 'off', 'aria-label': 'Type ' + o.expected + ' to confirm', class: 'sf-input' });
		const go = h('button', { type: 'button', class: 'sf-btn ' + (o.danger === false ? 'sf-btn--primary' : 'sf-btn--danger'), disabled: true }, o.label);
		input.addEventListener('input', () => { go.disabled = input.value !== o.expected; });
		return modal(o.title, h('div', null, h('p', null, o.text), h('p', null, 'Type ', h('strong', { class: 'sf-mono' }, o.expected), ' to confirm.'), input),
			(close) => [
				h('button', { type: 'button', class: 'sf-btn', onclick: close }, 'Cancel'),
				(go.addEventListener('click', () => { if (input.value !== o.expected) { return; } run(go, async () => { await o.onConfirm(input.value); close(); }); }), go),
			]);
	}

	/* ---------- small components ---------- */
	const KIND = {
		active: 'success', completed: 'success', ok: 'success', verified: 'success', available: 'success', info: 'info',
		running: 'info', pending: 'warn', awaiting_approval: 'warn', paused: 'warn', warning: 'warn',
		failed: 'danger', revoked: 'danger', error: 'danger', cancelled: 'neutral', rolling_back: 'warn',
	};
	const label = (s) => String(s || '').replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase());
	const badge = (text, kind) => h('span', { class: 'sf-badge sf-badge--' + (kind || KIND[text] || 'neutral') }, h('span', { class: 'sf-dot', 'aria-hidden': 'true' }), label(text));
	const typeBadge = (t) => h('span', { class: 'sf-badge sf-badge--type sf-badge--' + (t === 'production' ? 'danger' : t === 'staging' ? 'warn' : 'neutral') }, label(t || 'custom'));
	const btn = (text, o) => h('button', Object.assign({ type: 'button', class: 'sf-btn' + (o && o.kind ? ' sf-btn--' + o.kind : '') }, o && o.attrs), text);
	const link = (text, href, kind) => h('a', { class: 'sf-btn' + (kind ? ' sf-btn--' + kind : ''), href }, text);
	const card = (title, ...kids) => h('section', { class: 'sf-card' }, title ? h('h2', null, title) : null, kids);
	const empty = (text, action) => h('div', { class: 'sf-empty' }, h('p', null, text), action);
	const notice = (text, kind) => h('div', { class: 'sf-notice sf-notice--' + (kind || 'info'), role: kind === 'danger' ? 'alert' : null }, text);
	const loading = () => h('p', { class: 'sf-muted' }, 'Loading…');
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
	const envName = (envs, id) => { const e = envs.find((x) => x.id === Number(id)); return e ? e.name : id ? '#' + id : 'This site'; };
	const destHost = (env, dir) => (dir === 'pull' ? SF.site.host : hostOf(env && env.url));

	/* ====================== router ====================== */
	const ROUTES = [
		['connect', 'Connect', 'Connect a website'], ['environments', 'Environments', 'Your sites'], ['migrate', 'Migrate', 'Copy a site'],
		['jobs', 'Jobs', 'Running and past jobs'], ['backups', 'Backups', 'Safety copies'], ['profiles', 'Profiles', 'Saved migrations'],
		['history', 'History', 'Everything that happened'], ['settings', 'Settings', 'Preferences'], ['diagnostics', 'Diagnostics', 'Health checks'],
	];
	const main = h('main', { class: 'sf-main', id: 'sf-main', tabindex: '-1' });
	const nav = h('nav', { class: 'sf-nav', 'aria-label': 'SiteCourier' });
	const modeBox = h('div', { class: 'sf-mode', role: 'group', 'aria-label': 'Interface mode' });

	function drawChrome(route) {
		mount(nav, h('a', { href: '#/', class: 'sf-nav__a', 'aria-current': route === '' ? 'page' : null }, 'Dashboard'),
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
		const views = { '': dashboard, connect, environments: (q, g) => (q.id ? envDetail(q, g) : environments(q, g)), migrate, jobs: (q, g) => (q.id ? jobPage(q, g) : jobsView(q, g)), backups, profiles, history, settings: settingsView, diagnostics };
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
		return page('Dashboard', 'Move WordPress sites safely between servers.',
			incoming.map((e) => h('div', { class: 'sf-notice sf-notice--warn sf-incoming', role: 'alert' },
				h('p', null, h('strong', null, e.name || 'A site'), ' (', e.url, ') wants to connect to this site and asked for: ', (e.scopes || []).join(', ') || 'no permissions', '.'),
				h('p', { class: 'sf-help' }, 'Name and address are what the other site says about itself. The request came from IP ' + (e.request_ip || 'unknown') + '. Approve only if you just created this key for it.'),
				h('div', { class: 'sf-actions' },
					btn('Approve', { kind: 'primary', attrs: { onclick: onclickRun(async () => { await api('POST', '/environments/' + e.id + '/approve'); toast('Connection approved.', 'success'); reload(); }) } }),
					btn('Reject', { kind: 'danger', attrs: { onclick: () => typedModal({ title: 'Reject connection', text: 'Reject the request from ' + e.name + '?', expected: 'reject', label: 'Reject', onConfirm: async () => { await api('POST', '/environments/' + e.id + '/reject'); reload(); } }) } })))),
			card('Quick actions', h('div', { class: 'sf-actions sf-actions--wrap' },
				link('Connect Website', '#/connect', 'primary'), link('New Migration', '#/migrate'), link('Clone Website', '#/migrate?preset=clone'),
				link('Push Changes', '#/migrate?dir=push'), link('Pull Changes', '#/migrate?dir=pull'), link('Manage Environments', '#/environments'), link('View History', '#/history'))),
			h('div', { class: 'sf-grid' },
				card('Connected environments', envs.length ? h('ul', { class: 'sf-list' }, envs.map((e) => h('li', null, badge(e.status), ' ', h('a', { href: '#/environments/' + e.id }, e.name), ' ', typeBadge(e.env_type), ' ', h('span', { class: 'sf-muted' }, e.direction === 'incoming' ? 'can access this site' : 'you can push/pull')))) : empty('No sites connected yet.', link('Connect a website', '#/connect', 'primary'))),
				card('Recent jobs', s.jobs.length ? h('ul', { class: 'sf-list' }, s.jobs.map((j) => h('li', null, badge(j.status), ' ', h('a', { href: '#/jobs/' + j.id }, '#' + j.id + ' ' + label(j.type)), j.dry_run ? ' (dry run)' : '', ' ', h('span', { class: 'sf-muted' }, when(j.created_at))))) : empty('No jobs yet.', link('Start a migration', '#/migrate', 'primary'))),
				card('Recent errors', s.errors.length ? h('ul', { class: 'sf-list' }, s.errors.map((l) => h('li', null, badge('error'), ' ', l.message, ' ', h('span', { class: 'sf-muted' }, when(l.created_at))))) : h('p', { class: 'sf-muted' }, 'No errors. Good.')),
				card('Backups', latest ? h('div', null, h('p', null, 'Latest: ', h('strong', null, latest.label || 'Backup #' + latest.id), ' ', when(latest.created_at), ' ', badge(latest.verified ? 'verified' : 'pending', latest.verified ? 'success' : 'warn')), link('All backups', '#/backups')) : empty('No backups yet.', link('Create backup', '#/backups', 'primary'))),
				card('Profiles', h('p', null, h('strong', null, String(s.profiles)), ' saved migration profile' + (s.profiles === 1 ? '' : 's') + '. '), link('Manage profiles', '#/profiles')),
				card('System checks', h('ul', { class: 'sf-list' }, s.checks.map((c) => h('li', null, badge(c.ok ? 'ok' : 'failed', c.ok ? 'success' : 'danger'), ' ', c.label, !c.ok && c.help ? h('div', { class: 'sf-help' }, c.help) : null))),
					h('p', { class: 'sf-muted' }, 'Free disk space: ', s.free_space === null ? 'not reported by host' : bytes(s.free_space)))));
	}

	/* ====================== Connect ====================== */
	const SCOPES = [['db:read', 'Read database'], ['db:write', 'Write database'], ['files:read', 'Read files'], ['files:write', 'Write files'], ['backup', 'Create backups']];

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
			const ta = h('textarea', { class: 'sf-input sf-mono', readOnly: true, rows: 4, 'aria-label': 'Connection key' });
			ta.value = r.connection;
			const cd = h('span', { class: 'sf-mono' });
			let t;
			const tick = () => { const left = Math.max(0, Math.round(r.expires - Date.now() / 1000)); cd.textContent = left ? 'Expires in ' + Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0') : 'Expired. Generate a new key.'; if (!left) { clearInterval(t); } };
			t = setInterval(tick, 1000); tick(); onLeave(() => clearInterval(t));
			mount(keyOut, h('p', null, 'Send this key to the other site. It works once and expires soon.'), ta,
				h('div', { class: 'sf-actions' },
					btn('Copy', { attrs: { onclick: onclickRun(async () => { await copyText(ta.value, ta); toast('Key copied.', 'success'); }) } }),
					btn('Cancel key', { kind: 'danger', attrs: { onclick: onclickRun(async () => { await api('DELETE', '/pairing-code'); clearInterval(t); clear(keyOut); toast('Key cancelled.'); }) } }), cd),
				h('p', { class: 'sf-help' }, 'Permissions: ', r.scopes.join(', ')));
		}
		if (st.pairing) { mount(keyOut, notice('A connection key is already active (until ' + when(st.pairing.expires) + '). For safety it cannot be shown again; cancel it or generate a new one.', 'warn'), btn('Cancel key', { kind: 'danger', attrs: { onclick: onclickRun(async () => { await api('DELETE', '/pairing-code'); clear(keyOut); }) } })); }

		const A = card('Let another site connect to this one',
			h('p', null, 'Choose what the other site may do here, then create a key.'), scopeBox,
			h('div', { class: 'sf-actions sf-actions--wrap' },
				btn('Full access', { attrs: { onclick: () => setScopes(SCOPES.map((x) => x[0])) } }),
				btn('Read-only (other site can only pull from here)', { attrs: { onclick: () => setScopes(['db:read', 'files:read']) } })),
			h('div', { class: 'sf-actions' }, btn('Create connection key', { kind: 'primary', attrs: { onclick: onclickRun(async () => { if (!sel.size) { throw new Error('Choose at least one permission.'); } showKey(await api('POST', '/pairing-code', { scopes: [...sel] })); }) } })), keyOut);

		const f = { connection: h('textarea', { class: 'sf-input sf-mono', rows: 3, required: true }), name: h('input', { class: 'sf-input', type: 'text' }), env_type: select(['local', 'development', 'staging', 'production', 'custom'], 'staging', null, 'Type'), client: h('input', { class: 'sf-input', type: 'text' }), project: h('input', { class: 'sf-input', type: 'text' }) };
		const after = h('div');
		const B = card('Connect to another site',
			h('p', null, 'Paste a key created on the other site.'),
			h('form', { onsubmit: (ev) => { ev.preventDefault(); const b = ev.target.querySelector('button[type=submit]'); run(b, async () => {
				const env = await api('POST', '/environments/connect', { connection: f.connection.value.trim(), name: f.name.value.trim(), env_type: f.env_type.value, client: f.client.value.trim(), project: f.project.value.trim() });
				f.connection.value = '';
				const st2 = h('span', null, badge(env.status));
				mount(after, notice('Request sent to ' + env.url + '. Approve it on the other site (SiteCourier > Dashboard), then check the status here.', 'info'), h('p', null, 'Status: ', st2),
					h('div', { class: 'sf-actions' }, btn('Check status', { kind: 'primary', attrs: { onclick: onclickRun(async () => { const r = await api('POST', '/environments/' + env.id + '/ping'); mount(st2, badge(r.status)); if (r.status === 'active') { toast('Connected.', 'success'); } else { toast(r.message || 'Still waiting for approval on the other site.'); } }) } }), link('Open environments', '#/environments')));
			}); } },
				field('Connection key', f.connection), field('Name', f.name, 'For example "Client staging".'), field('Type', f.env_type), field('Client (optional)', f.client), field('Project (optional)', f.project),
				h('div', { class: 'sf-actions' }, h('button', { type: 'submit', class: 'sf-btn sf-btn--primary' }, 'Connect'))), after);
		return page('Connect', 'Two sites connect with a one-time key. The other site must approve.', h('div', { class: 'sf-grid sf-grid--2' }, A, B));
	}

	async function copyText(text, el) {
		if (navigator.clipboard && window.isSecureContext) { await navigator.clipboard.writeText(text); return; }
		const ta = el || h('textarea', null); if (!el) { wrap.appendChild(ta); ta.value = text; }
		ta.select(); const ok = document.execCommand('copy'); if (!el) { ta.remove(); }
		if (!ok) { throw new Error('Copy failed. Select the text and copy it manually.'); }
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
				a.push(btn('Approve', { kind: 'primary', attrs: { onclick: onclickRun(async () => { await api('POST', '/environments/' + e.id + '/approve'); reload(); }) } }));
				a.push(btn('Reject', { kind: 'danger', attrs: { onclick: () => typedModal({ title: 'Reject connection', text: 'Reject the request from ' + e.name + '?', expected: 'reject', label: 'Reject', onConfirm: async () => { await api('POST', '/environments/' + e.id + '/reject'); reload(); } }) } }));
				return a;
			}
			if (e.direction === 'outgoing' && e.status !== 'revoked') { a.push(btn('Ping', { attrs: { onclick: onclickRun(async () => { const r = await api('POST', '/environments/' + e.id + '/ping'); toast(e.name + ': ' + (r.message || label(r.status)), r.status === 'active' ? 'success' : 'info'); reload(); }) } })); }
			if (e.direction === 'outgoing' && e.status === 'active') { a.push(link('Compare', '#/environments/' + e.id + '?compare=1')); }
			a.push(btn('Edit', { attrs: { onclick: () => editEnv(e, reload) } }));
			if (e.status !== 'revoked') { a.push(btn('Revoke', { kind: 'danger', attrs: { onclick: () => typedModal({ title: 'Revoke access', text: 'Revoking stops ' + e.name + ' from working with this site.', expected: 'revoke', label: 'Revoke', onConfirm: async () => { await api('POST', '/environments/' + e.id + '/revoke'); reload(); } }) } })); }
			a.push(btn('Delete', { kind: 'danger', attrs: { onclick: () => typedModal({ title: 'Delete environment', text: 'Delete ' + e.name + ' from this list? Active connections are revoked first.', expected: 'delete', label: 'Delete', onConfirm: async () => { await api('DELETE', '/environments/' + e.id); reload(); } }) } }));
			return a;
		};
		const row = (e) => h('tr', null,
			h('td', null, h('a', { href: '#/environments/' + e.id }, e.name || '(unnamed)')), h('td', null, h('span', { class: 'sf-mono sf-break' }, e.url)),
			h('td', null, typeBadge(e.env_type)), h('td', null, badge(e.status)), h('td', null, (e.scopes || []).join(', ') || '-'),
			h('td', null, when(e.last_seen)), h('td', null, when(e.last_migration)), h('td', null, h('div', { class: 'sf-actions sf-actions--wrap' }, actions(e))));
		const grouped = (list) => {
			if (!list.length) { return null; }
			const g = {};
			list.forEach((e) => { const c = e.client || 'No client', pr = e.project || 'No project'; ((g[c] = g[c] || {})[pr] = g[c][pr] || []).push(e); });
			return Object.keys(g).map((c) => h('div', { class: 'sf-group' }, h('h3', null, c), Object.keys(g[c]).map((pr) => h('div', null, h('h4', { class: 'sf-muted' }, pr), table(['Name', 'URL', 'Type', 'Status', 'Permissions', 'Last seen', 'Last migration', 'Actions'], g[c][pr].map(row))))));
		};
		return page('Environments', 'Sites connected to this one.',
			card('Sites you can push to or pull from', grouped(out) || empty('No outgoing connections yet.', link('Connect a website', '#/connect', 'primary'))),
			card('Sites that can access this site', grouped(inc) || empty('Nobody is connected to this site. Create a connection key to let another site in.', link('Create a key', '#/connect'))));
	}

	function editEnv(e, done) {
		const f = { name: h('input', { class: 'sf-input', type: 'text', value: e.name }), env_type: select(['local', 'development', 'staging', 'production', 'custom'], e.env_type, null, 'Type'), client: h('input', { class: 'sf-input', type: 'text', value: e.client || '' }), project: h('input', { class: 'sf-input', type: 'text', value: e.project || '' }), notes: h('textarea', { class: 'sf-input', rows: 3 }) };
		f.notes.value = e.notes || '';
		const sel = new Set(e.scopes || []);
		modal('Edit ' + (e.name || 'environment'), h('div', null, field('Name', f.name), field('Type', f.env_type), field('Client', f.client), field('Project', f.project), field('Notes', f.notes),
			e.direction === 'incoming' ? h('fieldset', { class: 'sf-fieldset' }, h('legend', null, 'What this site may do here'), SCOPES.map((x) => check(x[1], sel.has(x[0]), (ev) => { ev.target.checked ? sel.add(x[0]) : sel.delete(x[0]); }))) : null),
			(close) => { const save = btn('Save', { kind: 'primary' }); save.addEventListener('click', () => run(save, async () => { const d = { name: f.name.value, env_type: f.env_type.value, client: f.client.value, project: f.project.value, notes: f.notes.value }; if (e.direction === 'incoming') { d.scopes = [...sel]; } await api('PUT', '/environments/' + e.id, d); close(); done(); })); return [btn('Cancel', { attrs: { onclick: close } }), save]; });
	}

	async function envDetail(p, g) {
		const id = Number(p.id);
		const envs = await getEnvs();
		const e = envs.find((x) => x.id === id);
		if (!e) { return notice('Environment not found.', 'danger'); }
		const cmp = h('div');
		const loadCmp = (b) => run(b, async () => {
			const c = await api('GET', '/environments/' + id + '/compare');
			const v = c.versions;
			const list = (d) => h('div', { class: 'sf-grid sf-grid--2' }, [['Only on this site', d.only_local], ['Only on ' + e.name, d.only_remote]].map((x) => h('div', null, h('h4', null, x[0]), x[1].length ? h('ul', { class: 'sf-list sf-mono' }, x[1].map((i) => h('li', null, i))) : h('p', { class: 'sf-muted' }, 'None'))));
			mount(cmp, h('h3', null, 'Versions'), table(['', 'This site', e.name], Object.keys(v).map((k) => tr(label(k), fmt(v[k][0]), fmt(v[k][1])))),
				h('h3', null, 'Content'), table(['', 'This site', e.name], Object.keys(c.counts.local || {}).map((k) => tr(label(k), fmt(c.counts.local[k]), fmt((c.counts.remote || {})[k])))),
				h('h3', null, 'Database tables'), table(['Table', 'This site (rows, est.)', e.name + ' (rows, est.)'], c.tables.map((t) => tr(t.table, fmt(t.local), fmt(t.remote)))), h('p', { class: 'sf-help' }, c.note),
				h('h3', null, 'Plugins'), list(c.plugins), h('h3', null, 'Themes'), list(c.themes));
		});
		const canUse = e.direction === 'outgoing' && e.status === 'active';
		const cmpBtn = btn('Compare with this site', { attrs: { onclick: (ev) => loadCmp(ev.currentTarget) } });
		const view = page(e.name || 'Environment', null,
			link('← All environments', '#/environments'),
			card('Details', kv([['URL', e.url], ['Type', typeBadge(e.env_type)], ['Status', badge(e.status)], ['Direction', e.direction === 'incoming' ? 'Can access this site' : 'You can push/pull'], ['Permissions', (e.scopes || []).join(', ')], ['Client', e.client], ['Project', e.project], ['Last seen', when(e.last_seen)], ['Last migration', when(e.last_migration)], ['Notes', e.notes]]),
				canUse ? h('div', { class: 'sf-actions sf-actions--wrap' }, link('Copy this site to…', '#/migrate?env=' + id + '&dir=push', 'primary'), link('Bring this site here', '#/migrate?env=' + id + '&dir=pull')) : null),
			canUse ? card('Compare', cmpBtn, cmp) : null,
			canUse ? syncPanel(e) : null);
		if (canUse && p.query.get('compare')) { setTimeout(() => { if (live(g)) { loadCmp(cmpBtn); } }, 0); }
		return view;
	}

	/* ---------- content sync ---------- */
	function syncPanel(e) {
		const dir = select([['pull', 'Pull: ' + e.name + ' → this site'], ['push', 'Push: this site → ' + e.name]], 'pull', null, 'Direction');
		const types = { post: true, page: true };
		const extra = h('input', { class: 'sf-input', type: 'text', placeholder: 'More post types, comma separated' });
		const out = h('div');
		let scan = null;
		const choose = new Map();
		function drawItems() {
			if (!scan.items.length) { mount(out, empty('Everything is already in sync.')); return; }
			const rows = scan.items.map((it) => {
				const on = it.action === 'create' || it.action === 'update';
				choose.set(it.key, { on, resolve: 'use_source' });
				const cb = h('input', { type: 'checkbox', checked: on, 'aria-label': 'Include ' + it.title, onchange: (ev) => { choose.get(it.key).on = ev.target.checked; } });
				const res = it.action === 'conflict' ? select([['use_source', 'Use source'], ['keep', 'Keep destination']], 'use_source', (ev) => { const c = choose.get(it.key); c.resolve = ev.target.value; if (c.resolve === 'keep') { c.on = false; cb.checked = false; } }, 'Conflict choice') : null;
				return tr(cb, it.title || it.key, it.post_type, badge(it.action, it.action === 'conflict' ? 'danger' : it.action === 'delete' ? 'warn' : 'info'), when(it.source_modified), when(it.dest_modified), res);
			});
			const confirmIn = h('input', { class: 'sf-input', type: 'text', autocomplete: 'off', spellcheck: 'false', placeholder: scan.confirm_host });
			mount(out, table(['Include', 'Title', 'Type', 'Change', 'Source modified', 'Destination modified', 'If conflict'], rows),
				field('Type ' + scan.confirm_host + ' to confirm (destination posts are overwritten or moved to Trash)', confirmIn),
				h('div', { class: 'sf-actions' }, btn('Apply selected changes', { kind: 'primary', attrs: { onclick: onclickRun(async () => {
					const items = scan.items.filter((it) => choose.get(it.key).on).map((it) => ({ key: it.key, action: it.action === 'conflict' ? 'update' : it.action }));
					if (!items.length) { throw new Error('Nothing selected.'); }
					const r = await api('POST', '/sync/' + e.id + '/apply', { direction: dir.value, token: scan.token, items, confirm: confirmIn.value });
					toast('Sync applied (' + items.length + ' items).', 'success'); mount(out, kv(Object.keys(r || {}).filter((k) => typeof r[k] !== 'object').map((k) => [label(k), r[k]])));
				}) } })));
		}
		return card('Content sync', h('p', { class: 'sf-muted' }, 'Compare posts and pages, then choose what to copy. Needs the sync feature on both sites.'), field('Direction', dir),
			h('div', { class: 'sf-checks' }, check('Posts', true, (ev) => { types.post = ev.target.checked; }), check('Pages', true, (ev) => { types.page = ev.target.checked; })), field('Other post types', extra),
			h('div', { class: 'sf-actions' }, btn('Scan for changes', { attrs: { onclick: onclickRun(async () => {
				const pt = Object.keys(types).filter((k) => types[k]).concat(extra.value.split(',').map((x) => x.trim()).filter(Boolean));
				if (!pt.length) { throw new Error('Choose at least one post type.'); }
				scan = await api('POST', '/sync/' + e.id + '/scan', { direction: dir.value, post_types: pt }); drawItems();
			}) } })), out);
	}

	/* ====================== Migrate wizard ====================== */
	const ROOTS = [['uploads', 'Media (uploads)'], ['themes', 'Themes'], ['plugins', 'Plugins'], ['mu-plugins', 'Must-use plugins'], ['languages', 'Languages']];
	const PRESETS = [
		['everything', 'Everything', 'Database, media, themes, plugins, must-use plugins and languages.'],
		['db', 'Database only', 'Posts, pages, settings and users. No files.'],
		['media', 'Media only', 'The uploads folder (images, PDFs...).'],
		['themes_plugins', 'Themes & plugins', 'Code only. No content.'],
		['custom', 'Custom selection', 'Pick tables, the active theme or other themes, and active, inactive or specific plugins.'],
	];
	const ROOT_HELP = { uploads: 'Images, PDFs and other files from the Media Library.', themes: 'Theme folders in wp-content/themes.', plugins: 'Plugin folders in wp-content/plugins. Activation state comes with the database.', 'mu-plugins': 'Must-use plugins that load automatically (wp-content/mu-plugins).', languages: 'Translation files for WordPress, themes and plugins.' };
	let wiz = null;
	const newWiz = () => ({ step: 1, env_id: 0, direction: 'pull', preset: 'everything', db: true, tsel: null, roots: { uploads: true, themes: true, plugins: true, 'mu-plugins': true, languages: true }, sub: { themes: null, plugins: null }, pick: { themes: 'all', plugins: 'all' }, exclude: '', reps: [], rows: settings.rows_per_batch || 1000, chunkMb: Math.round((settings.chunk_bytes || 2097152) / 1048576 * 100) / 100, mirror: false, guids: false, profileId: 0, name: '', schedule: '', label: '' });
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
	const payload = (w) => ({
		env_id: w.env_id, direction: w.direction, components: components(w), exclude: lines(w.exclude), replacements: w.reps.filter((r) => r[0] !== ''),
		options: { rows: Number(w.rows) || 1000, chunk: Math.round((Number(w.chunkMb) || 2) * 1048576), mirror: !!w.mirror, replace_guids: !!w.guids },
	});
	function fromParams(pr) {
		const w = newWiz();
		const c = pr.components || {};
		w.env_id = Number(pr.env_id) || 0; w.direction = pr.direction === 'push' ? 'push' : 'pull'; w.preset = 'custom'; w.db = !!c.db;
		w.roots = {}; w.sub = { themes: null, plugins: null };
		ROOTS.forEach((r) => { const v = (c.files || {})[r[0]]; w.roots[r[0]] = !!v; if (Array.isArray(v)) { w.sub[r[0]] = new Set(v); w.pick[r[0]] = 'pick'; } });
		w.pendingTables = Array.isArray(c.tables) ? c.tables : null;
		w.exclude = (pr.exclude || []).join('\n'); w.reps = (pr.replacements || []).map((r) => [r[0], r[1]]);
		const o = pr.options || {};
		w.rows = o.rows || w.rows; w.chunkMb = o.chunk ? Math.round(o.chunk / 1048576 * 100) / 100 : w.chunkMb; w.mirror = !!o.mirror; w.guids = !!o.replace_guids;
		return w;
	}

	async function migrate(p, g) {
		const envs = (await getEnvs()).filter((e) => e.direction === 'outgoing' && e.status === 'active');
		if (!wiz || p.query.get('fresh')) { wiz = newWiz(); }
		const w = wiz;
		if (p.query.get('env')) { w.env_id = Number(p.query.get('env')); }
		if (p.query.get('dir')) { w.direction = p.query.get('dir') === 'push' ? 'push' : 'pull'; }
		if (p.query.get('preset') === 'clone') { w.preset = 'everything'; w.direction = 'pull'; }
		if (!envs.length) { return page('Migrate', null, empty('Connect a website first. You need an active connection to copy anything.', link('Connect a website', '#/connect', 'primary'))); }
		if (!envs.some((e) => e.id === w.env_id)) { w.env_id = envs[0].id; }
		const body = h('div');
		const stepper = h('ol', { class: 'sf-steps', 'aria-label': 'Wizard steps' });
		const NAMES = ['Source & destination', 'What to migrate', 'Review', 'Confirm'];
		const env = () => envs.find((e) => e.id === w.env_id);
		const draw = () => {
			mount(stepper, NAMES.map((n, i) => h('li', { class: 'sf-step' + (w.step === i + 1 ? ' is-current' : w.step > i + 1 ? ' is-done' : ''), 'aria-current': w.step === i + 1 ? 'step' : null }, h('span', { class: 'sf-step__n' }, String(i + 1)), ' ', n)));
			mount(body, [step1, step2, step3, step4][w.step - 1]());
			window.scrollTo(0, 0);
		};
		const nav2 = (back, next, nextLabel) => h('div', { class: 'sf-actions' }, back ? btn('Back', { attrs: { onclick: () => { w.step--; draw(); } } }) : null, next ? btn(nextLabel || 'Next', { kind: 'primary', attrs: { onclick: onclickRun(async () => { await next(); }) } }) : null);

		function sides() {
			const e = env(), nm = e ? e.name : 'the other site';
			return w.direction === 'push' ? { from: 'This site (' + SF.site.host + ')', to: nm + ' (' + hostOf(e && e.url) + ')' } : { from: nm + ' (' + hostOf(e && e.url) + ')', to: 'This site (' + SF.site.host + ')' };
		}
		function step1() {
			const s = sides();
			const dirs = h('div', { class: 'sf-radios', role: 'radiogroup', 'aria-label': 'Direction' }, [['push', 'Copy this site to… (Push)', 'Send this site to the other environment.'], ['pull', 'Bring a site here (Pull)', 'Copy the other environment onto this site.']].map((d) => h('label', { class: 'sf-radio' }, h('input', { type: 'radio', name: 'dir', checked: w.direction === d[0], onchange: () => { w.direction = d[0]; w.tsel = null; w.sub = { themes: null, plugins: null }; w.pick = { themes: 'all', plugins: 'all' }; draw(); } }), h('span', null, h('strong', null, d[1]), h('span', { class: 'sf-help' }, d[2])))));
			return card('1. Source & destination', field('Other environment', select(envs.map((e) => [String(e.id), e.name + ' (' + hostOf(e.url) + ')']), String(w.env_id), (ev) => { w.env_id = Number(ev.target.value); w.tsel = null; w.sub = { themes: null, plugins: null }; w.pick = { themes: 'all', plugins: 'all' }; draw(); }, 'Environment')), dirs,
				h('div', { class: 'sf-flow' }, h('div', null, h('span', { class: 'sf-label' }, 'From'), h('strong', null, s.from)), h('span', { 'aria-hidden': 'true' }, '→'), h('div', { class: 'sf-flow__to' }, h('span', { class: 'sf-label' }, 'Will be overwritten'), h('strong', null, s.to))),
				nav2(false, () => { w.step = 2; draw(); }));
		}

		function checklist(items, selSet, onChange, active) {
			return h('div', { class: 'sf-checklist' }, items.map((it) => check(active && active.includes(it) ? [it, ' ', h('span', { class: 'sf-tag sf-tag--ok' }, 'active')] : it, selSet.has(it), (ev) => { ev.target.checked ? selSet.add(it) : selSet.delete(it); onChange(); })));
		}
		function step2() {
			const simple = mode === 'beginner' && w.preset !== 'custom';
			if (simple) {
				return card('2. What to migrate', h('div', { class: 'sf-radios', role: 'radiogroup' }, PRESETS.map((x) => h('label', { class: 'sf-radio' }, h('input', { type: 'radio', name: 'preset', checked: w.preset === x[0], onchange: () => { w.preset = x[0]; if (x[0] === 'custom') { draw(); } } }), h('span', null, h('strong', null, x[1]), h('span', { class: 'sf-help' }, x[2]))))),
					nav2(true, () => { w.step = 3; draw(); }));
			}
			const adv = h('div');
			const extra = h('div');
			const loadInspect = async () => {
				if (!inspectCache[w.env_id]) { mount(adv, loading()); try { inspectCache[w.env_id] = await api('GET', '/environments/' + w.env_id + '/inspect'); } catch (e) { mount(adv, notice(errMsg(e), 'danger')); return; } }
				if (!live(g)) { return; }
				const ins = inspectCache[w.env_id], src = w.direction === 'push' ? ins.local : ins.remote;
				const tabs = Object.keys(src.tables || {});
				if (!w.tsel) { w.tsel = new Set(w.pendingTables || tabs); w.pendingTables = null; }
				const tbl = h('div');
				const drawTables = () => mount(tbl, h('div', { class: 'sf-actions' }, btn('Select all', { attrs: { onclick: () => { w.tsel = new Set(tabs); drawTables(); } } }), btn('Select none', { attrs: { onclick: () => { w.tsel = new Set(); drawTables(); } } }), h('span', { class: 'sf-muted' }, w.tsel.size + ' of ' + tabs.length + ' tables')), checklist(tabs, w.tsel, () => {}));
				drawTables();
				// Themes: all / active (+ parent) / pick. Plugins: all / active / inactive / pick. Lists come from the source site.
				const subset = (root, items, active, modes) => {
					const box = h('div');
					const set = (m) => { w.pick[root] = m; w.sub[root] = m === 'all' ? null : m === 'active' ? new Set(active) : m === 'inactive' ? new Set(items.filter((x) => !active.includes(x))) : new Set(w.sub[root] || active); d(); };
					const d = () => {
						const m = w.pick[root];
						mount(box, h('div', { class: 'sf-radios sf-radios--inline', role: 'radiogroup', 'aria-label': root }, modes.map((o) => h('label', { class: 'sf-radio' }, h('input', { type: 'radio', name: 'sub-' + root, checked: m === o[0], onchange: () => set(o[0]) }), h('span', null, o[1])))),
							m === 'pick' ? checklist(items, w.sub[root], () => {}, active) : m !== 'all' ? h('p', { class: 'sf-help' }, w.sub[root].size ? 'Will copy: ' + [...w.sub[root]].join(', ') : 'Nothing matches on the source site.') : null);
					};
					d(); return box;
				};
				const themes = src.themes || [];
				const plugins = [...new Set((src.plugins || []).map((x) => String(x).split('/')[0]))];
				const actThemes = [...new Set([src.stylesheet, src.template].filter(Boolean))];
				const actPlugins = [...new Set((src.active || []).map((x) => String(x).split('/')[0]))];
				mount(adv, h('fieldset', { class: 'sf-fieldset' }, h('legend', null, 'Database'), check('Include the database', w.db, (ev) => { w.db = ev.target.checked; tbl.hidden = !w.db; }, null, 'Posts, pages, users, settings and plugin data. Untick tables you want to keep as they are on the destination.'), (tbl.hidden = !w.db, tbl)),
					h('fieldset', { class: 'sf-fieldset' }, h('legend', null, 'Files'), ROOTS.map((r) => h('div', null, check(r[1], w.roots[r[0]], (ev) => { w.roots[r[0]] = ev.target.checked; }, null, ROOT_HELP[r[0]]), r[0] === 'themes' ? h('div', { class: 'sf-sub' }, subset('themes', themes, actThemes, [['all', 'All themes'], ['active', 'Active theme only'], ['pick', 'Choose themes']])) : r[0] === 'plugins' ? h('div', { class: 'sf-sub' }, subset('plugins', plugins, actPlugins, [['all', 'All plugins'], ['active', 'Active plugins'], ['inactive', 'Inactive plugins'], ['pick', 'Choose plugins']])) : null))));
			};
			const rep = h('div');
			const drawReps = () => mount(rep, w.reps.map((r, i) => h('div', { class: 'sf-row' }, h('input', { class: 'sf-input', type: 'text', placeholder: 'Find', 'aria-label': 'Replace from', value: r[0], oninput: (ev) => { r[0] = ev.target.value; } }), h('input', { class: 'sf-input', type: 'text', placeholder: 'Replace with', 'aria-label': 'Replace with', value: r[1], oninput: (ev) => { r[1] = ev.target.value; } }), btn('Remove', { attrs: { onclick: () => { w.reps.splice(i, 1); drawReps(); } } }))), btn('Add replacement', { attrs: { onclick: () => { w.reps.push(['', '']); drawReps(); } } }));
			drawReps();
			const ex = h('textarea', { class: 'sf-input sf-mono', rows: 3, placeholder: 'wp-content/uploads/cache/**\n*.log', oninput: (ev) => { w.exclude = ev.target.value; } }); ex.value = w.exclude;
			mount(extra, field('Exclude files (one pattern per line)', ex, 'Paths relative to the site root. * matches inside a folder, ** across folders. Caches, logs and other backups are always skipped.'), h('fieldset', { class: 'sf-fieldset' }, h('legend', null, 'Extra replacements (find and replace in the database)'), h('p', { class: 'sf-help' }, 'Site addresses (http/https, escaped and serialized forms) are replaced automatically. Add anything else here, e.g. an old email domain.'), rep),
				h('fieldset', { class: 'sf-fieldset' }, h('legend', null, 'Options'),
					field('Rows per batch', h('input', { class: 'sf-input', type: 'number', min: 10, max: 5000, value: w.rows, oninput: (ev) => { w.rows = ev.target.value; } }), 'Database rows sent per request. Higher is faster; lower it only if the other host times out or runs out of memory.'), field('Transfer chunk size (MB)', h('input', { class: 'sf-input', type: 'number', min: 0.0625, max: 4, step: 'any', value: w.chunkMb, oninput: (ev) => { w.chunkMb = ev.target.value; } }), 'Data per request, up to 4 MB. Small files are bundled together up to this size, big files are split into pieces of it. Lower it only if the host rejects large requests.'),
					check('Mirror deletions', w.mirror, (ev) => { w.mirror = ev.target.checked; }, null, 'Delete files on the destination that do not exist on the source. They are backed up first.'), check('Also replace GUIDs', w.guids, (ev) => { w.guids = ev.target.checked; }, null, 'Rewrite post GUIDs to the new address. Usually leave off: feed readers use GUIDs as permanent IDs.')));
			if (w.preset !== 'custom') { w.preset = 'custom'; }
			loadInspect();
			return card('2. What to migrate', mode === 'beginner' ? notice(w.profileId ? 'This profile uses custom settings, so the advanced options are shown.' : 'Custom selection: choose exactly what to copy.') : null, adv, extra, nav2(true, () => { const c = components(w); if (!c.db && !Object.keys(c.files).length) { throw new Error('Select at least one thing to migrate.'); } if (c.db && c.tables && !c.tables.length) { throw new Error('Select at least one table or turn the database off.'); } ['themes', 'plugins'].forEach((r) => { if (w.roots[r] && w.pick[r] !== 'all' && w.sub[r] && !w.sub[r].size) { throw new Error('No ' + r + ' selected. Choose at least one or untick ' + r + '.'); } }); w.step = 3; draw(); }));
		}

		function summary() {
			const c = components(w), s = sides(), o = payload(w).options;
			return kv([['From', s.from], ['To (overwritten)', s.to], ['Database', c.db ? (c.tables ? c.tables.length + ' selected tables' : 'All tables') : 'Not included'],
				['Files', Object.keys(c.files).map((k) => k + (Array.isArray(c.files[k]) ? ' (' + c.files[k].join(', ') + ')' : '')).join(', ') || 'Not included'], ['Exclusions', lines(w.exclude).join(', ') || 'None'],
				['Extra replacements', w.reps.filter((r) => r[0]).map((r) => r[0] + ' → ' + r[1]).join('; ') || 'None'], ['Rows per batch', o.rows], ['Chunk size', bytes(o.chunk)], ['Mirror deletions', o.mirror], ['Replace GUIDs', o.replace_guids]]);
		}
		function step3() {
			return card('3. Review', notice('Everything on ' + sides().to + ' that is part of this migration will be replaced. A backup is taken first.', 'warn'), summary(),
				h('p', { class: 'sf-help' }, 'A dry run checks everything and shows sample changes, but changes nothing.'),
				h('div', { class: 'sf-actions' }, btn('Back', { attrs: { onclick: () => { w.step = 2; draw(); } } }), btn('Run dry run', { attrs: { onclick: onclickRun(async () => { const j = await api('POST', '/jobs', Object.assign({ type: 'migrate', dry_run: true, label: w.label || 'Dry run' }, payload(w))); go('#/jobs/' + j.id); }) } }), btn('Next: confirm', { kind: 'primary', attrs: { onclick: () => { w.step = 4; draw(); } } })));
		}
		function step4() {
			const e = env(), host = destHost(e, w.direction);
			const typed = h('input', { class: 'sf-input', type: 'text', autocomplete: 'off', 'aria-label': 'Type the destination domain' });
			const start = h('button', { type: 'button', class: 'sf-btn sf-btn--danger', disabled: true }, 'Start migration');
			typed.addEventListener('input', () => { start.disabled = typed.value !== host; });
			start.addEventListener('click', () => run(start, async () => { const j = await api('POST', '/jobs', Object.assign({ type: 'migrate', confirm: typed.value, label: w.label }, payload(w))); wiz = null; go('#/jobs/' + j.id); }));
			const pn = h('input', { class: 'sf-input', type: 'text', value: w.name }); pn.addEventListener('input', () => { w.name = pn.value; });
			const sched = select([['', 'Not scheduled'], ['hourly', 'Hourly'], ['daily', 'Daily'], ['weekly', 'Weekly']], w.schedule, (ev) => { w.schedule = ev.target.value; }, 'Schedule');
			const lab = h('input', { class: 'sf-input', type: 'text', value: w.label, placeholder: 'Optional' }); lab.addEventListener('input', () => { w.label = lab.value; });
			const save = btn(w.profileId ? 'Update profile' : 'Save as profile', { attrs: { onclick: onclickRun(async () => {
				if (w.schedule && typed.value !== host) { throw new Error('To schedule unattended runs, type the destination domain above first.'); }
				const d = { name: w.name, schedule: w.schedule, confirm: typed.value, params: Object.assign({ label: w.label || undefined }, payload(w)) };
				const r = await api(w.profileId ? 'PUT' : 'POST', '/profiles' + (w.profileId ? '/' + w.profileId : ''), d);
				w.profileId = r.id; toast('Profile saved.', 'success');
			}) } });
			return card('4. Confirm', summary(), field('Label (optional)', lab),
				h('p', { class: 'sf-confirm' }, 'This overwrites ', h('strong', null, host), '. Type the domain to enable the button.'), typed,
				h('div', { class: 'sf-actions' }, btn('Back', { attrs: { onclick: () => { w.step = 3; draw(); } } }), start),
				h('hr'), h('h3', null, 'Save as profile'), h('p', { class: 'sf-help' }, 'Run the same migration again later, or on a schedule.'), field('Profile name', pn), field('Schedule', sched, 'Scheduled runs need the destination domain typed above.'), h('div', { class: 'sf-actions' }, save));
		}
		const steps = [step1, step2, step3, step4];
		const root = h('div', null, w.profileId ? notice('Editing a saved profile. "Update profile" on the last step saves your changes.') : null, stepper, body);
		draw();
		return page('Migrate', 'Copy a site to another environment, or bring one here.', root);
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
			const defs = [['Tables', pr.tables_done, pr.tables_total, String], ['Rows', pr.rows_done, pr.rows_total, (n) => Number(n).toLocaleString()], ['Files', pr.files_done, pr.files_total, (n) => Number(n).toLocaleString()], ['Data', pr.bytes_done, pr.bytes_total, bytes]];
			const nodes = defs.map((d) => { const n = bar(d[0], Number(d[1]) || 0, Number(d[2]) || 0, d[3]); if (n) { setFill(n, Math.min(100, Math.floor((Number(d[1]) || 0) / Number(d[2]) * 100))); } return n; }).filter(Boolean);
			mount(bars, nodes.length ? nodes : h('p', { class: 'sf-muted' }, job.status === 'pending' ? 'Waiting to start…' : 'No measurable progress for this step yet.'));
			const sp = speed(), extra = [];
			if (sp && sp.speed > 0 && pr.bytes_total > 0 && pr.bytes_done < pr.bytes_total) {
				extra.push('Speed: ' + bytes(sp.speed) + '/s');
				if (sp.stable) { const s = Math.round((pr.bytes_total - pr.bytes_done) / sp.speed); extra.push('About ' + (s > 90 ? Math.round(s / 60) + ' min' : s + ' s') + ' left'); }
			}
			if (extra.length) { bars.appendChild(h('p', { class: 'sf-muted' }, extra.join(' · '))); }
		}
		function drawHead() {
			const idx = STAGES.indexOf(job.stage), failed = job.status === 'failed';
			mount(head,
				h('h2', null, label(job.type) + ' job #' + job.id, job.params && job.params.label ? ': ' + job.params.label : ''),
				job.dry_run ? notice('Dry run — nothing was changed', 'info') : null,
				h('p', null, badge(job.status), ' ', h('span', { class: 'sf-muted' }, 'Stage: ' + label(job.stage) + (job.params && job.params.direction ? ' · ' + (job.params.direction === 'push' ? 'Push' : 'Pull') + ' · ' + envName(envs, job.env_id) : '') + ' · Started ' + when(job.created_at))),
				job.type === 'migrate' ? h('ol', { class: 'sf-steps sf-steps--stage', 'aria-label': 'Stages' }, (job.dry_run ? STAGES.slice(0, 3) : STAGES).map((s, i) => h('li', { class: 'sf-step' + ((job.status === 'completed' && !job.dry_run) || (idx > i) || (job.dry_run && job.status === 'completed') ? ' is-done' : idx === i ? (failed ? ' is-failed' : ' is-current') : ''), 'aria-current': idx === i && !FINAL.includes(job.status) ? 'step' : null }, h('span', { class: 'sf-step__n' }, String(i + 1)), ' ', label(s)))) : null,
				job.stage === 'rolling_back' ? notice('Rolling back to the pre-migration backup…', 'warn') : null,
				job.status === 'awaiting_approval' ? notice('This job targets production and needs another administrator to approve it. You cannot approve your own job.', 'warn') : null,
				job.status === 'paused' ? notice('Paused. Resume to continue where it stopped.', 'warn') : null,
				job.error ? notice(job.error, 'danger') : null);
			if (job.status === 'completed' && !job.dry_run && job.params && job.params.direction === 'pull') { head.appendChild(notice('If you get logged out, log in again with an account from the source site.', 'info')); }
		}
		function drawActions() {
			const key = job.status + '|' + job.stage + '|' + (job.report && job.report.backup_id);
			if (key === actKey) { return; }
			actKey = key;
			const a = [], st = job.status, written = ['importing', 'validating', 'completed'].includes(job.stage) && !job.dry_run;
			const act = (name, text, kind) => btn(text, { kind, attrs: { onclick: onclickRun(async () => { job = Object.assign(job, await api('POST', '/jobs/' + id + '/' + name)); actKey = ''; refresh(); if (['pending', 'running'].includes(job.status)) { startLoop(); } }) } });
			if (['pending', 'running'].includes(st)) { a.push(act('pause', 'Pause')); }
			if (['paused', 'failed'].includes(st)) { a.push(act('resume', 'Resume', 'primary')); }
			if (st === 'awaiting_approval') { a.push(act('approve', 'Approve', 'primary')); }
			if (!FINAL.includes(st) && !written) { a.push(btn('Cancel job', { kind: 'danger', attrs: { onclick: () => typedModal({ title: 'Cancel job', text: 'Stop this job and clean up temporary files?', expected: 'cancel', label: 'Cancel job', onConfirm: async () => { job = Object.assign(job, await api('POST', '/jobs/' + id + '/cancel')); actKey = ''; refresh(); } }) } })); }
			if (job.type === 'export' && st === 'completed' && !(job.params && job.params.remove_zip)) { a.push(link('Download zip', SF.root + '/jobs/' + id + '/download?_wpnonce=' + encodeURIComponent(SF.nonce), 'primary')); }
			if (job.type === 'import' && st === 'completed' && job.report && job.report.backup_id) { a.push(link('Go to backups', '#/backups', 'primary')); }
			if (job.type === 'migrate' && job.report && job.report.backup_id && !job.dry_run) {
				const env = envs.find((e) => e.id === Number(job.env_id)), host = destHost(env, job.params.direction);
				a.push(btn('Roll back', { kind: 'danger', attrs: { onclick: () => typedModal({ title: 'Roll back', text: 'Restore ' + host + ' to the backup taken before this job. Newer changes there are lost.', expected: host, label: 'Roll back', onConfirm: async (v) => { const j = await api('POST', '/jobs/' + id + '/rollback', { confirm: v }); go('#/jobs/' + j.id); } }) } }));
			}
			mount(actions, a);
		}
		function row(name, v) { return v === undefined || v === null || v === '' ? null : [name, v]; }
		function drawDetail() {
			const r = job.report || {}, out = [];
			if (r.source) { out.push(kv([row('Source', r.source), row('Destination', r.destination)].filter(Boolean))); }
			const pairs = [row('Backup taken', r.backup_id ? '#' + r.backup_id + (r.backup_verified || r.verified ? ' (verified)' : ' (not verified)') : null), row('Replacements made', r.replacements_made), row('Files installed', r.files_installed), row('Files replaced', r.files_replaced), row('Files deleted', r.files_deleted), r.files ? row('Files to transfer', r.files.to_transfer + ' (' + bytes(r.files.bytes) + ')' + (r.files.to_delete ? ', ' + (Array.isArray(r.files.to_delete) ? r.files.to_delete.length : r.files.to_delete) + ' to delete' : '')) : null, row('Estimated database size', r.db_bytes_estimated ? bytes(r.db_bytes_estimated) : null), row('Zip size', r.zip_bytes ? bytes(r.zip_bytes) : null), row('Copied to', (r.uploaded || []).join(', ')), row('Skipped serialized values', r.serialized_skipped)].filter(Boolean);
			if (pairs.length) { out.push(kv(pairs)); }
			if (r.warnings && r.warnings.length) { out.push(h('h3', null, 'Warnings'), h('ul', { class: 'sf-list' }, r.warnings.map((x) => h('li', null, badge('warning'), ' ', x)))); }
			if (r.validation && r.validation.length) { out.push(h('h3', null, 'Validation'), h('ul', { class: 'sf-list' }, r.validation.map((x) => h('li', null, x)))); }
			if (Array.isArray(r.tables) && r.tables.length) { out.push(h('h3', null, 'Tables'), table(['Table', 'Rows'], r.tables.map((t) => tr(t.table, fmt(t.rows))))); } else if (r.db_counts && typeof r.db_counts === 'object') { out.push(h('h3', null, 'Tables'), table(['Table', 'Rows'], Object.keys(r.db_counts).map((k) => tr(k, fmt(r.db_counts[k]))))); }
			if (r.replacements && r.replacements.length) { out.push(h('h3', null, 'Address replacements'), h('ul', { class: 'sf-list sf-mono' }, r.replacements.map((x) => h('li', { class: 'sf-break' }, fmt(x))))); }
			if (r.files_skipped && r.files_skipped.length) { out.push(h('h3', null, 'Files skipped'), h('ul', { class: 'sf-list sf-mono' }, r.files_skipped.slice(0, 50).map((x) => h('li', { class: 'sf-break' }, x)))); }
			if (r.replacement_preview && r.replacement_preview.length) {
				out.push(h('h3', null, 'Replacement preview'), h('p', { class: 'sf-help' }, 'Sample only: taken from the first rows of a few tables. Nothing was changed.'),
					r.replacement_preview.map((t) => h('div', { class: 'sf-sample' }, h('h4', null, t.table + ': ' + t.replacements + ' replacement(s) in ' + t.rows_sampled + ' sampled rows'), (t.examples || []).map((x) => h('div', { class: 'sf-diff' }, h('div', { class: 'sf-mono sf-break' }, h('span', { class: 'sf-tag' }, 'Sample before'), ' ', x.before), h('div', { class: 'sf-mono sf-break' }, h('span', { class: 'sf-tag' }, 'Sample after'), ' ', x.after), h('div', { class: 'sf-help' }, 'Column: ' + x.column))))));
			}
			mount(detail, out.length ? card('Report', out) : null);
			mount(logBox, card('Job log', (job.log || []).length ? table(['Time', 'Level', 'Message'], job.log.map((l) => tr(when(l.created_at), badge(l.level), l.message))) : h('p', { class: 'sf-muted' }, 'No log entries yet.')));
		}
		function refresh() {
			drawHead(); drawBars(); drawActions(); drawDetail();
			const pr = job.progress || {};
			mount(prog, label(job.status) + ' — ' + label(job.stage) + (pr.bytes_total > 0 && !job.dry_run ? ', ' + Math.floor(pr.bytes_done / pr.bytes_total * 100) + '% of data' : ''), pr.current && !FINAL.includes(job.status) ? h('span', { class: 'sf-help sf-mono sf-break' }, 'Now: ' + pr.current) : null);
		}
		function authLost(e) {
			const s = errStatus(e);
			if ((s === 401 || s === 403) && job.params && job.params.direction === 'pull') {
				let tok = null; try { tok = sessionStorage.getItem('sf_relogin_' + id); sessionStorage.removeItem('sf_relogin_' + id); } catch (x) { /* private mode */ }
				if (tok) {
					mount(msg, notice('The database was replaced. Signing you back in…', 'info'));
					const fd = new FormData(); fd.append('action', 'sitecourier_relogin'); fd.append('token', tok);
					fetch(SF.ajax, { method: 'POST', body: fd, credentials: 'same-origin' }).then((r) => r.json()).then((r) => { if (r && r.success) { location.reload(); } else { mount(msg, notice((r && r.data && r.data.message) || 'Please log in again.', 'warn'), h('p', null, h('a', { class: 'sf-btn sf-btn--primary', href: SF.site.home.replace(/\/$/, '') + '/wp-login.php' }, 'Go to login'))); } }).catch(() => {});
					return true;
				}
				const lg = safeUrl(SF.site.home.replace(/\/$/, '') + '/wp-login.php');
				mount(msg, notice("This site's database was replaced. Log in again with an account from the source site.", 'info'), lg ? h('p', null, h('a', { class: 'sf-btn sf-btn--primary', href: lg }, 'Go to login')) : null);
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
		const view = page('Job', null, link('← All jobs', '#/jobs'), msg, card(null, head, prog, bars, actions), detail, logBox);
		refresh();
		if (['pending', 'running'].includes(job.status)) { setTimeout(startLoop, 0); }
		return view;
	}

	/* ====================== Jobs / History ====================== */
	async function jobsTable(limit) {
		const [jobs, envs] = await Promise.all([api('GET', '/jobs?limit=' + (limit || 100)), getEnvs().catch(() => [])]);
		const box = h('div');
		let f = '';
		const draw = () => {
			const list = jobs.filter((j) => !f || j.status === f);
			mount(box, list.length ? table(['Job', 'Type', 'Environment', 'Status', 'Stage', 'Started', ''], list.map((j) => tr(h('a', { href: '#/jobs/' + j.id }, '#' + j.id + (j.params && j.params.label ? ' ' + j.params.label : '')), label(j.type) + (j.dry_run ? ' (dry run)' : '') + (j.params && j.params.direction ? ' · ' + j.params.direction : ''), j.env_id ? envName(envs, j.env_id) : 'This site', badge(j.status), label(j.stage), when(j.created_at), link('Open', '#/jobs/' + j.id)))) : empty('No jobs match.', link('New migration', '#/migrate', 'primary')));
		};
		draw();
		return card('Jobs', field('Status', select([['', 'All'], 'pending', 'running', 'paused', 'awaiting_approval', 'completed', 'failed', 'cancelled'], '', (ev) => { f = ev.target.value; draw(); }, 'Filter by status')), box);
	}
	async function jobsView() { return page('Jobs', null, await jobsTable()); }

	async function history() {
		const box = h('div');
		const load = async (lv) => { mount(box, loading()); const rows = await api('GET', '/log?limit=200' + (lv ? '&level=' + encodeURIComponent(lv) : '')); mount(box, rows.length ? table(['Time', 'Level', 'User', 'Event', 'Message', 'Job'], rows.map((l) => tr(when(l.created_at), badge(l.level), l.user_login || '-', l.event, l.message, l.job_id ? h('a', { href: '#/jobs/' + Number(l.job_id) }, '#' + Number(l.job_id)) : '-'))) : empty('Nothing logged yet.')); };
		const view = page('History', 'Jobs and the audit log.', await jobsTable(50), card('Audit log', field('Level', select([['', 'All'], 'info', 'warning', 'error'], '', (ev) => load(ev.target.value).catch(fail), 'Filter by level')), box));
		await load('');
		return view;
	}

	/* ====================== Backups ====================== */
	function pickTargets(targets, onPick) {
		const sel = new Set(targets.filter((t) => t.connected).map((t) => t.id));
		modal('Copy to offsite storage', h('div', null, h('p', null, 'Choose where to upload the backup zip.'), targets.map((t) => check(t.name + ' (' + (OFFSITE[t.type] ? OFFSITE[t.type][0] : t.type) + ')', sel.has(t.id), (ev) => { ev.target.checked ? sel.add(t.id) : sel.delete(t.id); }, t.connected ? null : { disabled: true }, t.connected ? null : 'Not connected yet (Settings → Offsite storage).'))),
			(close) => { const ok = h('button', { type: 'button', class: 'sf-btn sf-btn--primary' }, 'Upload'); ok.addEventListener('click', () => run(ok, async () => { if (!sel.size) { throw new Error('Choose at least one storage.'); } await onPick([...sel]); close(); })); return [h('button', { type: 'button', class: 'sf-btn', onclick: close }, 'Cancel'), ok]; });
	}
	function offsiteFiles(t) {
		const box = h('div', null, h('p', { class: 'sf-muted' }, 'Loading…'));
		api('GET', '/offsite/' + t.id + '/files').then((files) => mount(box, files.length ? table(['File', 'Size', 'Uploaded', ''], files.map((f) => tr(h('span', { class: 'sf-break' }, f.name), bytes(f.size), when(f.modified), btn('Import', { attrs: { title: 'Download this zip and add it to the backup list. Nothing is restored until you click Restore.', onclick: onclickRun(async () => { const j = await api('POST', '/jobs', { type: 'import', from: { target: t.id, id: f.id } }); go('#/jobs/' + j.id); }) } })))) : h('p', { class: 'sf-muted' }, 'No backup zips there yet.'))).catch((e) => mount(box, notice(errMsg(e), 'danger')));
		return box;
	}
	async function backups() {
		const [list, targets] = await Promise.all([api('GET', '/backups'), api('GET', '/offsite').catch(() => [])]);
		const reload = () => render();
		const rootSel = new Set(['themes', 'plugins', 'mu-plugins']);
		let db = true;
		const create = card('Create a backup', h('p', { class: 'sf-muted' }, 'A safety copy of this site, kept on this server.'), check('Database', true, (ev) => { db = ev.target.checked; }),
			h('div', { class: 'sf-checks' }, [...ROOTS, ['content', 'Whole wp-content']].map((r) => check(r[1], rootSel.has(r[0]), (ev) => { ev.target.checked ? rootSel.add(r[0]) : rootSel.delete(r[0]); }))),
			h('div', { class: 'sf-actions' }, btn('Create backup', { kind: 'primary', attrs: { onclick: onclickRun(async () => { if (!db && !rootSel.size) { throw new Error('Choose something to back up.'); } const j = await api('POST', '/jobs', { type: 'backup', db, roots: [...rootSel] }); go('#/jobs/' + j.id); }) } })));
		const rows = list.map((b) => tr('#' + b.id, label(b.kind), b.label || '-', when(b.created_at), badge(b.verified ? 'verified' : 'pending', b.verified ? 'success' : 'warn'), String((b.tables || []).length), b.files ? Number(b.files.files || 0).toLocaleString() + ' (' + bytes(b.files.bytes) + ')' : '0', badge(b.status),
			h('div', { class: 'sf-actions sf-actions--wrap' },
				b.status === 'available' ? btn('Download zip', { attrs: { title: 'Build a portable zip of this backup (database + files) to download or import on another site.', onclick: onclickRun(async () => { const j = await api('POST', '/jobs', { type: 'export', backup_id: b.id }); go('#/jobs/' + j.id); }) } }) : null,
				b.status === 'available' && targets.length ? btn('Copy offsite', { attrs: { title: 'Upload this backup to your offsite storage.', onclick: () => pickTargets(targets, async (ids) => { const j = await api('POST', '/jobs', { type: 'export', backup_id: b.id, upload_to: ids, remove_zip: true }); go('#/jobs/' + j.id); }) } }) : null,
				btn('Verify', { attrs: { onclick: onclickRun(async () => { const r = await api('POST', '/backups/' + b.id + '/verify'); toast('Backup #' + b.id + (r.verified ? ' is verified.' : ' failed verification.'), r.verified ? 'success' : 'error'); reload(); }) } }),
				btn('Restore', { kind: 'danger', attrs: { onclick: () => typedModal({ title: 'Restore backup #' + b.id, text: 'This replaces the current database and files of this site with the backup.', expected: SF.site.host, label: 'Restore', onConfirm: async (v) => { const j = await api('POST', '/jobs', { type: 'restore', backup_id: b.id, confirm: v }); go('#/jobs/' + j.id); } }) } }),
				btn('Delete', { kind: 'danger', attrs: { onclick: () => typedModal({ title: 'Delete backup #' + b.id, text: 'This permanently deletes the backup.', expected: 'delete', label: 'Delete', onConfirm: async () => { await api('DELETE', '/backups/' + b.id, { confirm: 'delete' }); reload(); } }) } }))));
		const file = h('input', { type: 'file', accept: '.zip,application/zip', class: 'sf-input' });
		const imp = card('Import a backup', h('p', { class: 'sf-muted' }, 'Upload a SiteCourier backup zip (from "Download zip" on any site). It is added to the list below; nothing changes until you click Restore.'),
			field('Backup zip', file, 'Max upload size on this server: ' + bytes(SF.max_upload) + '. For bigger files, copy them to offsite storage and import from there.'),
			h('div', { class: 'sf-actions' }, btn('Upload and import', { kind: 'primary', attrs: { onclick: onclickRun(async () => { if (!file.files[0]) { throw new Error('Choose a zip file first.'); } const j = await upload('/backups/import', file.files[0]); go('#/jobs/' + j.id); }) } })));
		const remote = targets.filter((t) => t.connected).map((t) => card('In ' + t.name, offsiteFiles(t)));
		return page('Backups', 'SiteCourier takes one automatically before every migration.', create, imp, card('Your backups', list.length ? table(['ID', 'Kind', 'Label', 'Created', 'Verified', 'Tables', 'Files', 'Status', 'Actions'], rows) : empty('No backups yet. Create one above.')), remote);
	}

	/* ====================== Profiles ====================== */
	async function profiles() {
		const [list, envs] = await Promise.all([api('GET', '/profiles'), getEnvs()]);
		const reload = () => render();
		const rows = list.map((pr) => {
			const env = envs.find((e) => e.id === pr.env_id), dir = pr.params && pr.params.direction === 'pull' ? 'pull' : 'push', host = destHost(env, dir);
			return tr(h('strong', null, pr.name), (dir === 'push' ? 'Push to ' : 'Pull from ') + envName(envs, pr.env_id), pr.schedule ? label(pr.schedule) : 'Manual', when(pr.last_run),
				h('div', { class: 'sf-actions sf-actions--wrap' },
					btn('Run', { kind: 'primary', attrs: { onclick: () => typedModal({ title: 'Run "' + pr.name + '"', text: 'This overwrites ' + host + '.', expected: host, label: 'Run now', onConfirm: async (v) => { const j = await api('POST', '/profiles/' + pr.id + '/run', { confirm: v }); go('#/jobs/' + j.id); } }) } }),
					btn('Edit', { attrs: { onclick: () => { wiz = fromParams(pr.params || {}); wiz.profileId = pr.id; wiz.name = pr.name; wiz.schedule = pr.schedule || ''; wiz.label = (pr.params || {}).label || ''; wiz.step = 2; go('#/migrate'); } } }),
					btn('Duplicate', { attrs: { onclick: onclickRun(async () => { await api('POST', '/profiles/' + pr.id + '/duplicate'); reload(); }) } }),
					btn('Rename', { attrs: { onclick: () => renameProfile(pr, reload) } }),
					btn('Delete', { kind: 'danger', attrs: { onclick: () => typedModal({ title: 'Delete profile', text: 'Delete "' + pr.name + '"?', expected: 'delete', label: 'Delete', onConfirm: async () => { await api('DELETE', '/profiles/' + pr.id); reload(); } }) } })));
		});
		return page('Profiles', 'Saved migrations you can run again or schedule.', card(null, list.length ? table(['Name', 'Target', 'Schedule', 'Last run', 'Actions'], rows) : empty('No profiles yet. Set up a migration and choose "Save as profile".', link('New migration', '#/migrate?fresh=1', 'primary'))));
	}
	function renameProfile(pr, done) {
		const name = h('input', { class: 'sf-input', type: 'text', value: pr.name });
		const sched = pr.schedule || '', need = (pr.params || {}).scheduled_confirm || '';
		const typed = h('input', { class: 'sf-input', type: 'text', autocomplete: 'off', 'aria-label': 'Type the destination domain' });
		modal('Rename profile', h('div', null, field('Name', name), sched ? field('Type ' + need + ' to keep the ' + sched + ' schedule', typed) : null),
			(close) => { const ok = btn('Save', { kind: 'primary' }); ok.addEventListener('click', () => run(ok, async () => {
				if (sched && typed.value !== need) { throw new Error('Type the destination domain (' + need + ') to keep the schedule.'); }
				const params = Object.assign({}, pr.params); delete params.scheduled_confirm;
				await api('PUT', '/profiles/' + pr.id, { name: name.value, params, schedule: sched, confirm: typed.value }); close(); done();
			})); return [btn('Cancel', { attrs: { onclick: close } }), ok]; });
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
		const lbl = (c, t, help) => h('label', { class: 'sf-check sf-check--block' }, c, h('span', null, t, help ? h('span', { class: 'sf-help' }, help) : null));
		return page('Settings', null, card(null, h('form', { onsubmit: (ev) => { ev.preventDefault(); run(ev.target.querySelector('button[type=submit]'), async () => {
			settings = await api('POST', '/settings', { backup_retention: Number(f.backup_retention.value), production_approval: f.production_approval.checked, notify_email: f.notify_email.value.trim(), notify_success: f.notify_success.checked, notify_failure: f.notify_failure.checked, rows_per_batch: Number(f.rows_per_batch.value), chunk_bytes: Math.round(Number(f.chunk_mb.value) * 1048576), time_budget: Number(f.time_budget.value) });
			toast('Settings saved.', 'success'); render();
		}); } },
			field('Backups to keep', f.backup_retention, 'Older automatic backups are removed.'), lbl(f.production_approval, 'Production approval', 'Jobs that change a production site need approval from a second administrator.'),
			field('Notification email', f.notify_email), lbl(f.notify_success, 'Email me when a job finishes'), lbl(f.notify_failure, 'Email me when a job fails'),
			mode === 'advanced' ? [field('Rows per batch', f.rows_per_batch, 'Max 5000.'), field('Upload chunk size (MB)', f.chunk_mb), field('Time budget per step (seconds)', f.time_budget, 'Between 5 and 60. Lower it on slow hosts.')] : h('p', { class: 'sf-help' }, 'Switch to Advanced mode to change batch size, chunk size and time budget.'),
			h('div', { class: 'sf-actions' }, h('button', { type: 'submit', class: 'sf-btn sf-btn--primary' }, 'Save settings'))),
			h('p', { class: 'sf-privacy' }, 'SiteCourier sends no telemetry. It only talks to sites you connect.')), await offsiteCard(s));
	}

	const OFFSITE = {
		gdrive: ['Google Drive', 'In Google Cloud Console create an OAuth client (type "Web application"), enable the Google Drive API and add the redirect URI below. SiteCourier only sees files it created.', [['client_id', 'Client ID'], ['client_secret', 'Client secret', true]]],
		dropbox: ['Dropbox', 'In the Dropbox App Console create an app ("App folder" access, files.content.write + files.content.read) and add the redirect URI below.', [['client_id', 'App key'], ['client_secret', 'App secret', true]]],
		s3: ['S3-compatible', 'Amazon S3, Backblaze B2, Cloudflare R2, Wasabi, DigitalOcean Spaces or MinIO. Use a key that can only access this bucket.', [['endpoint', 'Endpoint (leave empty for Amazon S3)', false, 'e.g. https://s3.eu-central-003.backblazeb2.com or https://<account>.r2.cloudflarestorage.com'], ['region', 'Region', false, 'e.g. eu-central-1. R2: auto.'], ['bucket', 'Bucket'], ['access_key', 'Access key ID'], ['secret_key', 'Secret access key', true], ['prefix', 'Folder in the bucket', false, 'Optional, e.g. backups/mysite']]],
		webdav: ['WebDAV', 'Nextcloud, ownCloud, Synology/QNAP NAS or any WebDAV server. Nextcloud: use an app password.', [['url', 'Folder address', false, 'e.g. https://cloud.example.com/remote.php/dav/files/me/Backups'], ['username', 'Username'], ['password', 'Password', true]]],
	};
	async function offsiteCard(s) {
		const list = await api('GET', '/offsite').catch(() => []);
		const q = parseHash().query;
		const auto = new Set(s.offsite_auto || []);
		const form = h('div');
		const drawForm = (t) => {
			const type = t ? t.type : (form.dataset.type || 'gdrive'), def = OFFSITE[type], vals = {};
			const name = h('input', { class: 'sf-input', type: 'text', value: t ? t.name : def[0] });
			mount(form, h('fieldset', { class: 'sf-fieldset' }, h('legend', null, t ? 'Edit ' + t.name : 'Add storage'),
				t ? null : field('Type', select(Object.keys(OFFSITE).map((k) => [k, OFFSITE[k][0]]), type, (ev) => { form.dataset.type = ev.target.value; drawForm(null); }, 'Storage type')),
				h('p', { class: 'sf-help' }, def[1]),
				['gdrive', 'dropbox'].includes(type) ? field('Redirect URI', h('input', { class: 'sf-input sf-mono', type: 'text', readOnly: true, value: SF.admin_page }), 'Paste this into the app settings at ' + def[0] + '.') : null,
				field('Name', name, 'Shown in SiteCourier only.'),
				def[2].map((d) => { const i = h('input', { class: 'sf-input', type: d[2] ? 'password' : 'text', autocomplete: 'off', value: t ? (t.fields[d[0]] || '') : '' }); vals[d[0]] = i; return field(d[1], i, d[3] || (d[2] && t ? 'Leave as is to keep the saved value.' : null)); }),
				h('div', { class: 'sf-actions' }, btn(t ? 'Save' : 'Add storage', { kind: 'primary', attrs: { onclick: onclickRun(async () => { const fields = {}; Object.keys(vals).forEach((k) => { fields[k] = vals[k].value; }); await api('POST', '/offsite', { id: t ? t.id : '', type, name: name.value, fields }); toast('Storage saved.', 'success'); render(); }) } }), t ? btn('Cancel', { attrs: { onclick: () => drawForm(null) } }) : null)));
		};
		drawForm(null);
		const rows = list.map((t) => tr(h('strong', null, t.name), OFFSITE[t.type] ? OFFSITE[t.type][0] : t.type, badge(!t.connected ? 'not connected' : ['gdrive', 'dropbox'].includes(t.type) ? 'connected' : 'configured', t.connected ? 'success' : 'warn'),
			check('Auto', auto.has(t.id), (ev) => { ev.target.checked ? auto.add(t.id) : auto.delete(t.id); run(null, async () => { settings = await api('POST', '/settings', { offsite_auto: [...auto] }); toast('Saved.', 'success'); }); }, { 'aria-label': 'Copy every new backup to ' + t.name }),
			h('div', { class: 'sf-actions sf-actions--wrap' },
				['gdrive', 'dropbox'].includes(t.type) ? btn(t.connected ? 'Reconnect' : 'Connect', { kind: t.connected ? null : 'primary', attrs: { onclick: onclickRun(async () => { const r = await api('POST', '/offsite/' + t.id + '/authorize'); const u = safeUrl(r.url); if (u) { location.href = u; } }) } }) : null,
				t.connected ? btn('Test', { attrs: { onclick: onclickRun(async () => { const f = await api('GET', '/offsite/' + t.id + '/files'); toast(t.name + ' works (' + f.length + ' backup zip(s) there).', 'success'); }) } }) : null,
				btn('Edit', { attrs: { onclick: () => drawForm(t) } }),
				btn('Delete', { kind: 'danger', attrs: { onclick: () => typedModal({ title: 'Remove ' + t.name, text: 'SiteCourier forgets this storage. Files already uploaded stay there.', expected: 'delete', label: 'Remove', onConfirm: async () => { await api('DELETE', '/offsite/' + t.id); render(); } }) } }))));
		return card('Offsite storage', h('p', { class: 'sf-muted' }, 'Keep copies of your backups somewhere other than this server. Tick "Auto" to upload every new backup automatically.'),
			q.get('offsite') === '1' ? notice('Storage connected.', 'success') : q.get('offsite') === '0' ? notice('Connecting failed. Check the client ID, secret and redirect URI, then try again (details in History).', 'danger') : null,
			list.length ? table(['Name', 'Type', 'Status', 'Copy new backups', 'Actions'], rows) : h('p', { class: 'sf-muted' }, 'No offsite storage yet.'), form);
	}

	/* ====================== Diagnostics ====================== */
	async function diagnostics() {
		const d = await api('GET', '/diagnostics');
		const rowsOf = (o) => Object.keys(o || {}).map((k) => tr(k, h('span', { class: 'sf-break' }, fmt(o[k]))));
		return page('Diagnostics', 'Share this report with support. It contains no secrets.',
			h('div', { class: 'sf-actions' }, btn('Copy report', { kind: 'primary', attrs: { onclick: onclickRun(async () => { await copyText(JSON.stringify(d, null, 2)); toast('Report copied.', 'success'); }) } })),
			card('Checks', table(['Check', 'Result', 'Notes'], d.checks.map((c) => tr(c.label, badge(c.ok ? 'ok' : 'failed', c.ok ? 'success' : 'danger'), c.help || '')))),
			card('Environment', table(['Key', 'Value'], rowsOf(d.info))), card('Job runner', table(['Key', 'Value'], rowsOf(d.budget).concat([tr('Next cron tick', when(d.cron_next)), tr('Storage folder', d.storage)]))),
			card('Allowed insecure hosts', (d.allowed_hosts || []).length ? h('ul', { class: 'sf-list sf-mono' }, d.allowed_hosts.map((x) => h('li', null, x))) : h('p', { class: 'sf-muted' }, 'None. Only HTTPS peers are allowed.')));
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
