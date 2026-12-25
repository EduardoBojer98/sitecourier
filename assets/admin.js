/* SiteCourier admin dashboard. Vanilla ES2018, no build step. All DOM is built with h(); server data is only ever set as text. */
(function () {
	'use strict';

	const SF = window.SiteCourier;
	const app = document.getElementById('sitecourier-app');
	if (!SF || !app || !window.wp || !window.wp.apiFetch || !window.wp.i18n || !window.SiteCourierUI) {
		if (app) { app.textContent = 'SiteCourier could not start (missing scripts).'; } // wp.i18n may be the missing script.
		return;
	}
	const wrap = app.closest('.sitecourier-wrap') || app;
	const { __, _n, sprintf } = window.wp.i18n;
	const { safeUrl, frag, h, clear, mount, bytes, when, fmt, hostOf, sleep, lines, api, errMsg, errStatus, toasts, srStatus, announce, toast, fail, run, onclickRun, modal, typedModal, label, badge, checkLevel, checkBadge, typeBadge, btn, link, card, empty, notice, loading, field, table, tr, kv, check, select, page, go, menu, paged, route, sidesFor } = window.SiteCourierUI;


	/* ---------- app state ---------- */
	let mode = 'beginner';
	let settings = {};
	let gen = 0; // bumped on every navigation; async loops compare against it
	let cleanups = [];
	const onLeave = (fn) => cleanups.push(fn);
	const live = (g) => g === gen;

	/* ---------- shared data ---------- */
	const getEnvs = () => api('GET', '/environments');
	const envName = (envs, id) => { const e = envs.find((x) => x.id === Number(id)); return e ? e.name : id ? '#' + id : __('This site', 'sitecourier'); };
	const destHost = (env, dir) => (dir === 'pull' ? SF.site.host : hostOf(env && env.url));

	/* ====================== router ====================== */
	// [group title, [route, label, dashicon, other routes shown under it]]. Every old route still works.
	const NAV = [
		['', [['', __('Dashboard', 'sitecourier'), 'dashboard', []]]],
		[__('Move', 'sitecourier'), [['migrate', __('Copy a site', 'sitecourier'), 'migrate', []], ['replace', __('Find & replace', 'sitecourier'), 'search', []], ['profiles', __('Saved migrations', 'sitecourier'), 'saved', []]]],
		[__('Safety', 'sitecourier'), [['backups', __('Backups', 'sitecourier'), 'backup', []], ['jobs', __('Activity', 'sitecourier'), 'list-view', ['history']]]],
		[__('Setup', 'sitecourier'), [['environments', __('Your sites', 'sitecourier'), 'networking', ['connect']], ['settings', __('Settings', 'sitecourier'), 'admin-settings', []], ['diagnostics', __('System checks', 'sitecourier'), 'yes-alt', []]]],
	];
	const icon = (name) => h('span', { class: 'dashicons dashicons-' + name, 'aria-hidden': 'true' });
	const main = h('main', { class: 'sf-main', id: 'sf-main', tabindex: '-1' });
	const nav = h('nav', { class: 'sf-nav', 'aria-label': 'SiteCourier' });
	const modeBox = h('div', { class: 'sf-mode', role: 'group', 'aria-label': __('Interface mode', 'sitecourier') });

	function drawChrome(route) {
		const inside = (r) => r[0] === route || r[3].includes(route);
		const here = NAV.flatMap((g) => g[1]).find(inside);
		const toggle = h('button', { type: 'button', class: 'sf-btn sf-nav__toggle', 'aria-expanded': 'false', 'aria-controls': 'sf-nav-list', onclick: () => { toggle.setAttribute('aria-expanded', String(nav.classList.toggle('is-open'))); } }, icon('menu'), sprintf(/* translators: %s: name of the current screen */ __('Menu: %s', 'sitecourier'), here ? here[1] : 'SiteCourier'));
		nav.classList.remove('is-open');
		mount(nav, toggle, h('div', { class: 'sf-nav__list', id: 'sf-nav-list' }, NAV.map((g) => h('div', { class: 'sf-nav__group' }, g[0] ? h('span', { class: 'sf-nav__title' }, g[0]) : null,
			g[1].map((r) => h('a', { href: '#/' + r[0], class: 'sf-nav__a', 'aria-current': inside(r) ? 'page' : null }, icon(r[2]), r[1]))))));
		wrap.classList.toggle('is-advanced', mode === 'advanced');
		const shut = () => { nav.classList.remove('is-open'); toggle.setAttribute('aria-expanded', 'false'); };
		nav.onkeydown = (e) => { if (e.key === 'Escape' && nav.classList.contains('is-open')) { shut(); toggle.focus(); } };
		nav.onclick = (e) => { if (e.target.closest('a')) { shut(); } };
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

	const baseTitle = document.title;
	let navigated = false; // false on first load: focus stays where WordPress put it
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
		const moveFocus = navigated;
		navigated = true;
		Promise.resolve().then(() => v(p, g)).then((node) => { if (live(g) && node) { mount(main, node); } }).catch((e) => { if (live(g)) { mount(main, notice(errMsg(e), 'danger')); } }).then(() => {
			if (!live(g)) { return; }
			const h1 = main.querySelector('h1');
			if (h1) { document.title = h1.textContent + ' ‹ ' + baseTitle; }
			if (moveFocus) { if (h1) { h1.setAttribute('tabindex', '-1'); h1.focus(); } else { main.focus(); } }
		});
	}

	/* ====================== Dashboard ====================== */
	async function dashboard() {
		const s = await api('GET', '/status');
		const incoming = s.environments.filter((e) => e.direction === 'incoming' && e.status === 'pending');
		const reload = () => render();
		const latest = s.backups[0];
		const usable = s.environments.filter((e) => e.direction === 'outgoing' && e.status === 'active').sort((a, b) => String(b.last_migration || '').localeCompare(String(a.last_migration || '')));
		const last = usable[0];
		const canPush = last && (!(last.scopes || []).length || last.scopes.some((x) => x === 'db:write' || x === 'files:write'));
		const known = s.environments.filter((e) => e.status !== 'revoked');
		const reach = known.filter((e) => e.direction === 'incoming' && e.status === 'active');
		const open = s.jobs.filter((j) => ['pending', 'running', 'paused', 'awaiting_approval'].includes(j.status));
		const bad = s.checks.filter((c) => checkLevel(c) !== 'ok');
		const choice = (ic, title, text, href) => h('li', null, h('a', { class: 'sf-choice', href }, icon(ic), h('span', null, h('strong', null, title), h('span', { class: 'sf-help' }, text)), icon('arrow-right-alt')));
		const start = last ? card(__('What do you want to do?', 'sitecourier'), h('ul', { class: 'sf-choices' },
			choice('download', sprintf(/* translators: %s: site name */ __('Bring %s here', 'sitecourier'), last.name), __('Overwrites this site with what you choose. A backup is taken first.', 'sitecourier'), '#/migrate?env=' + last.id + '&dir=pull&fresh=1'),
			!canPush ? null : choice('upload', sprintf(/* translators: %s: site name */ __('Send this site to %s', 'sitecourier'), last.name), __('Overwrites the other site with what you choose. A backup is taken first.', 'sitecourier'), '#/migrate?env=' + last.id + '&dir=push&fresh=1'),
			choice('update', __('Copy only some posts or pages', 'sitecourier'), __('Compare both sites, then pick what to copy.', 'sitecourier'), '#/environments/' + last.id),
			choice('backup', __('Back up this site', 'sitecourier'), __('Make a safety copy, or go back to an earlier one.', 'sitecourier'), '#/backups')),
			usable.length > 1 ? h('p', { class: 'sf-more-sites' }, h('a', { href: '#/environments' }, sprintf(/* translators: %d: number of sites */ _n('Use another site (%d connected)', 'Use another site (%d connected)', usable.length, 'sitecourier'), usable.length))) : null)
			: known.length ? card(__('No site to copy with yet', 'sitecourier'), h('p', null, __('You can copy as soon as a connection made from this site is approved on the other one.', 'sitecourier')),
				h('div', { class: 'sf-actions sf-actions--wrap' }, link(__('Open your sites', 'sitecourier'), '#/environments', 'primary'), link(__('Connect a site', 'sitecourier'), '#/connect'), link(__('Back up this site', 'sitecourier'), '#/backups')))
			: card(__('Connect your first site', 'sitecourier'), h('p', null, __('SiteCourier copies between two WordPress sites. Connecting them takes three steps:', 'sitecourier')),
				h('ol', { class: 'sf-howto' }, h('li', null, __('Install SiteCourier on the other site too.', 'sitecourier')), h('li', null, __('Create a key on one site and paste it on the other.', 'sitecourier')), h('li', null, __('Approve the connection on the site that made the key.', 'sitecourier'))),
				h('div', { class: 'sf-actions sf-actions--wrap' }, link(__('Connect a site', 'sitecourier'), '#/connect', 'primary'), link(__('Back up this site', 'sitecourier'), '#/backups')));
		return page(__('Dashboard', 'sitecourier'), null,
			incoming.map((e) => h('div', { class: 'sf-notice sf-notice--warn sf-incoming', role: 'alert' },
				h('p', null, frag(/* translators: 1: site name, 2: site URL, 3: list of permissions */ __('%1$s (%2$s) wants to connect to this site and asked for: %3$s.', 'sitecourier'), h('strong', null, e.name || __('A site', 'sitecourier')), e.url, scopeText(e.scopes) || __('no permissions', 'sitecourier'))),
				h('p', { class: 'sf-help' }, sprintf(/* translators: %s: IP address */ __('Name and address are what the other site says about itself. The request came from IP %s. Approve only if you just created this key for it.', 'sitecourier'), e.request_ip || __('unknown', 'sitecourier'))),
				h('div', { class: 'sf-actions' },
					btn(__('Approve', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(async () => { await api('POST', '/environments/' + e.id + '/approve'); toast(__('Connection approved.', 'sitecourier'), 'success'); reload(); }) } }),
					btn(__('Reject', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: __('Reject connection', 'sitecourier'), text: sprintf(/* translators: %s: site name */ __('Reject the request from %s?', 'sitecourier'), e.name), expected: 'reject', label: __('Reject', 'sitecourier'), onConfirm: async () => { await api('POST', '/environments/' + e.id + '/reject'); reload(); } }) } })))),
			open.map((j) => h('div', { class: 'sf-notice sf-notice--row' + (j.status === 'running' || j.status === 'pending' ? '' : ' sf-notice--warn') }, h('span', null, badge(j.status), ' ', label(j.type) + ' #' + j.id), link(__('Open', 'sitecourier'), '#/jobs/' + j.id))),
			start,
			h('div', { class: 'sf-grid' },
				card(__('Recent activity', 'sitecourier'), s.jobs.length ? [h('ul', { class: 'sf-list' }, s.jobs.slice(0, 5).map((j) => h('li', { class: 'sf-list__row' }, h('span', null, h('a', { href: '#/jobs/' + j.id }, label(j.type) + ' #' + j.id), j.dry_run ? ' ' + __('(dry run)', 'sitecourier') : '', h('span', { class: 'sf-help' }, when(j.created_at))), badge(j.status)))), h('p', { class: 'sf-cardlink' }, h('a', { href: '#/jobs' }, __('All activity', 'sitecourier')))] : h('p', { class: 'sf-muted' }, __('Nothing has run yet. Copies, backups and restores show up here.', 'sitecourier'))),
				card(__('Safety and health', 'sitecourier'), h('ul', { class: 'sf-list' },
					h('li', { class: 'sf-list__row' }, h('span', null, h('a', { href: '#/backups' }, __('Latest backup', 'sitecourier')), h('span', { class: 'sf-help' }, latest ? (latest.label || sprintf(/* translators: %s: backup ID */ __('Backup #%s', 'sitecourier'), latest.id)) + ' · ' + when(latest.created_at) : __('None yet. SiteCourier takes one before every copy.', 'sitecourier'))), latest ? badge(latest.verified ? 'verified' : 'pending', latest.verified ? 'success' : 'warn') : null),
					h('li', { class: 'sf-list__row' }, h('span', null, h('a', { href: '#/diagnostics' }, __('System checks', 'sitecourier')), h('span', { class: 'sf-help' }, bad.length ? sprintf(/* translators: %d: number of checks */ _n('%d check needs attention', '%d checks need attention', bad.length, 'sitecourier'), bad.length) : __('This server is ready.', 'sitecourier'))), checkBadge({ level: bad.some((c) => checkLevel(c) === 'error') ? 'error' : bad.length ? 'warning' : 'ok' })),
					reach.length ? h('li', { class: 'sf-list__row' }, h('span', null, h('a', { href: '#/environments' }, __('Sites that can reach this one', 'sitecourier')), h('span', { class: 'sf-help' }, reach.map((e) => e.name || e.url).join(', '))), h('span', { class: 'sf-muted' }, String(reach.length))) : null,
					h('li', { class: 'sf-list__row' }, h('span', null, __('Free disk space', 'sitecourier')), h('span', { class: 'sf-muted' }, s.free_space === null ? __('not reported by host', 'sitecourier') : bytes(s.free_space))),
					s.errors.length ? h('li', { class: 'sf-list__row' }, h('span', null, h('a', { href: '#/history' }, __('Latest error', 'sitecourier')), h('span', { class: 'sf-help sf-clamp', title: s.errors[0].message }, s.errors[0].message), h('span', { class: 'sf-help' }, when(s.errors[0].created_at))), badge('error')) : null))));
	}

	/* ====================== Connect ====================== */
	const SCOPES = [['db:read', __('Read database', 'sitecourier')], ['db:write', __('Write database', 'sitecourier')], ['files:read', __('Read files', 'sitecourier')], ['files:write', __('Write files', 'sitecourier')], ['backup', __('Create backups', 'sitecourier')]];
	const scopeText = (list) => (list || []).map((x) => { const f = SCOPES.find((y) => y[0] === x); return f ? f[1] : x; }).join(', ');

	async function connect(p, g) {
		const st = await api('GET', '/status');
		const sel = new Set(SCOPES.map((x) => x[0]));
		const boxes = {};
		const keyOut = h('div');
		const setScopes = (list) => { sel.clear(); list.forEach((x) => sel.add(x)); Object.keys(boxes).forEach((k) => { boxes[k].checked = sel.has(k); }); };
		const scopeBox = h('div', { class: 'sf-checks' }, SCOPES.map((x) => {
			const c = check(x[1] + (mode === 'advanced' ? ' (' + x[0] + ')' : ''), true, (e) => { e.target.checked ? sel.add(x[0]) : sel.delete(x[0]); });
			boxes[x[0]] = c.querySelector('input');
			return c;
		}));

		scopeBox.hidden = true;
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
				h('p', { class: 'sf-help' }, __('Permissions: ', 'sitecourier'), scopeText(r.scopes)));
		}
		if (st.pairing) { mount(keyOut, notice(sprintf(/* translators: %s: date and time */ __('A connection key is already active (until %s). For safety it cannot be shown again; cancel it or generate a new one.', 'sitecourier'), when(st.pairing.expires)), 'warn'), btn(__('Cancel key', 'sitecourier'), { kind: 'danger', attrs: { onclick: onclickRun(async () => { await api('DELETE', '/pairing-code'); clear(keyOut); }) } })); }

		const A = card(__('Create a key on this site', 'sitecourier'),
			h('p', null, __('Create a key here, then paste it on the other site.', 'sitecourier')),
			h('div', { class: 'sf-radios', role: 'radiogroup', 'aria-label': __('What the other site may do here', 'sitecourier') }, [
				['full', __('Copy both ways', 'sitecourier'), __('The other site can copy from here and replace this site.', 'sitecourier'), SCOPES.map((x) => x[0])],
				['read', __('Only copy from here', 'sitecourier'), __('The other site can never change this one. Best for a live site.', 'sitecourier'), ['db:read', 'files:read']],
				['pick', __('Choose permissions', 'sitecourier'), __('Set database, files and backups one by one.', 'sitecourier'), null],
			].map((o) => h('label', { class: 'sf-radio' }, h('input', { type: 'radio', name: 'access', checked: o[0] === 'full', onchange: () => { if (o[3]) { setScopes(o[3]); } scopeBox.hidden = !!o[3]; } }), h('span', null, h('strong', null, o[1]), h('span', { class: 'sf-help' }, o[2]))))), scopeBox,
			h('div', { class: 'sf-actions' }, btn(__('Create connection key', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(async () => { if (!sel.size) { throw new Error(__('Choose at least one permission.', 'sitecourier')); } showKey(await api('POST', '/pairing-code', { scopes: [...sel] })); }) } })), keyOut);

		const f = { connection: h('textarea', { class: 'sf-input sf-mono', rows: 3, required: true }), name: h('input', { class: 'sf-input', type: 'text' }), env_type: select(['local', 'development', 'staging', 'production', 'custom'], 'staging', null, __('Type', 'sitecourier')), client: h('input', { class: 'sf-input', type: 'text' }), project: h('input', { class: 'sf-input', type: 'text' }) };
		const after = h('div');
		const B = card(__('I have a key from the other site', 'sitecourier'),
			h('p', null, __('Paste a key created on the other site.', 'sitecourier')),
			h('form', { onsubmit: (ev) => { ev.preventDefault(); const b = ev.target.querySelector('button[type=submit]'); run(b, async () => {
				const env = await api('POST', '/environments/connect', { connection: f.connection.value.trim(), name: f.name.value.trim(), env_type: f.env_type.value, client: f.client.value.trim(), project: f.project.value.trim() });
				f.connection.value = '';
				const st2 = h('span', null, badge(env.status));
				mount(after, notice(sprintf(/* translators: %s: site URL */ __('Request sent to %s. Approve it on the other site (SiteCourier > Dashboard), then check the status here.', 'sitecourier'), env.url), 'info'), h('p', null, __('Status: ', 'sitecourier'), st2),
					h('div', { class: 'sf-actions' }, btn(__('Check status', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(async () => { const r = await api('POST', '/environments/' + env.id + '/ping'); mount(st2, badge(r.status)); if (r.status === 'active') { toast(__('Connected.', 'sitecourier'), 'success'); } else { toast(r.message || __('Still waiting for approval on the other site.', 'sitecourier')); } }) } }), link(__('Open your sites', 'sitecourier'), '#/environments')));
			}); } },
				field(__('Connection key', 'sitecourier'), f.connection), field(__('Name', 'sitecourier'), f.name, __('For example "Client staging".', 'sitecourier')), field(__('Type', 'sitecourier'), f.env_type),
				h('details', { class: 'sf-more', open: mode === 'advanced' }, h('summary', null, __('Group by client or project (optional)', 'sitecourier')), field(__('Client (optional)', 'sitecourier'), f.client), field(__('Project (optional)', 'sitecourier'), f.project)),
				h('div', { class: 'sf-actions' }, h('button', { type: 'submit', class: 'sf-btn sf-btn--primary' }, __('Connect', 'sitecourier')))), after);
		return page(__('Connect a site', 'sitecourier'), __('Create a key on one site, paste it on the other, then approve the request on the site that made the key.', 'sitecourier'), h('div', { class: 'sf-grid sf-grid--2' }, A, B));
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
			if (e.direction === 'outgoing' && e.status !== 'revoked') { a.push(btn(__('Test', 'sitecourier'), { attrs: { onclick: onclickRun(async () => { const r = await api('POST', '/environments/' + e.id + '/ping'); toast(e.name + ': ' + (r.message || label(r.status)), r.status === 'active' ? 'success' : 'info'); reload(); }) } })); }
			if (e.direction === 'outgoing' && e.status === 'active') { a.push(link(__('Compare', 'sitecourier'), '#/environments/' + e.id + '?compare=1')); }
			const more = [btn(__('Edit', 'sitecourier'), { attrs: { onclick: () => editEnv(e, reload) } })];
			if (e.status !== 'revoked') { more.push(btn(__('Revoke', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: __('Revoke access', 'sitecourier'), text: sprintf(/* translators: %s: site name */ __('Revoking stops %s from working with this site.', 'sitecourier'), e.name), expected: 'revoke', label: __('Revoke', 'sitecourier'), onConfirm: async () => { await api('POST', '/environments/' + e.id + '/revoke'); reload(); } }) } })); }
			more.push(btn(__('Delete', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: __('Delete environment', 'sitecourier'), text: sprintf(/* translators: %s: site name */ __('Delete %s from this list? Active connections are revoked first.', 'sitecourier'), e.name), expected: 'delete', label: __('Delete', 'sitecourier'), onConfirm: async () => { await api('DELETE', '/environments/' + e.id); reload(); } }) } }));
			a.push(menu(__('More', 'sitecourier'), more));
			return a;
		};
		const row = (e) => h('tr', null,
			h('td', null, h('a', { href: '#/environments/' + e.id }, e.name || __('(unnamed)', 'sitecourier')), h('span', { class: 'sf-help sf-mono sf-break' }, e.url)),
			h('td', null, typeBadge(e.env_type)), h('td', null, badge(e.status), h('span', { class: 'sf-help' }, sprintf(/* translators: %s: date and time */ __('Last seen %s', 'sitecourier'), when(e.last_seen)))),
			h('td', null, when(e.last_migration)), h('td', null, h('div', { class: 'sf-actions sf-actions--row' }, actions(e))));
		const grouped = (list) => {
			if (!list.length) { return null; }
			const g = {};
			list.forEach((e) => { const c = e.client || __('No client', 'sitecourier'), pr = e.project || __('No project', 'sitecourier'); ((g[c] = g[c] || {})[pr] = g[c][pr] || []).push(e); });
			return Object.keys(g).map((c) => h('div', { class: 'sf-group' }, c === __('No client', 'sitecourier') && Object.keys(g).length === 1 ? null : h('h3', null, c), Object.keys(g[c]).map((pr) => h('div', null, pr === __('No project', 'sitecourier') && Object.keys(g[c]).length === 1 ? null : h('h4', { class: 'sf-muted' }, pr), table([__('Site', 'sitecourier'), __('Type', 'sitecourier'), __('Status', 'sitecourier'), __('Last migration', 'sitecourier'), __('Actions', 'sitecourier')], g[c][pr].map(row))))));
		};
		return page(__('Your sites', 'sitecourier'), __('Sites connected to this one.', 'sitecourier'),
			h('div', { class: 'sf-toolbar' }, link(__('Connect a site', 'sitecourier'), '#/connect', out.length ? 'primary' : null)),
			card(__('Sites you can copy to or from', 'sitecourier'), grouped(out) || empty(__('No outgoing connections yet.', 'sitecourier'), link(__('Connect a website', 'sitecourier'), '#/connect', 'primary'))),
			card(__('Sites that can reach this one', 'sitecourier'), grouped(inc) || empty(__('Nobody is connected to this site. Create a connection key to let another site in.', 'sitecourier'), link(__('Create a key', 'sitecourier'), '#/connect'))));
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
			h('p', null, h('a', { href: '#/environments' }, __('← Your sites', 'sitecourier'))),
			card(__('Details', 'sitecourier'), kv([[__('URL', 'sitecourier'), e.url], [__('Type', 'sitecourier'), typeBadge(e.env_type)], [__('Status', 'sitecourier'), badge(e.status)], [__('Direction', 'sitecourier'), e.direction === 'incoming' ? __('Can access this site', 'sitecourier') : __('You can push/pull', 'sitecourier')], [__('Permissions', 'sitecourier'), mode === 'advanced' ? (e.scopes || []).join(', ') : scopeText(e.scopes)], [__('Client', 'sitecourier'), e.client], [__('Project', 'sitecourier'), e.project], [__('Last seen', 'sitecourier'), when(e.last_seen)], [__('Last migration', 'sitecourier'), when(e.last_migration)], [__('Notes', 'sitecourier'), e.notes]]),
				canUse ? h('div', { class: 'sf-actions sf-actions--wrap' }, link(sprintf(/* translators: %s: site name */ __('Bring %s here', 'sitecourier'), e.name), '#/migrate?env=' + id + '&dir=pull'), link(sprintf(/* translators: %s: site name */ __('Send this site to %s', 'sitecourier'), e.name), '#/migrate?env=' + id + '&dir=push')) : null),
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
				route(...sidesFor(e, dir.value)),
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
		['live_store', __('Live store', 'sitecourier'), __('Themes and plugins only. Orders, customers and content stay as they are.', 'sitecourier')],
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
		if (w.preset === 'themes_plugins' || w.preset === 'live_store') { return { db: false, tables: null, files: { themes: true, plugins: true } }; }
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
		if (!envs.length) { return page(__('Copy a site', 'sitecourier'), null, empty(__('Connect a website first. You need an active connection to copy anything.', 'sitecourier'), link(__('Connect a website', 'sitecourier'), '#/connect', 'primary'))); }
		if (!envs.some((e) => e.id === w.env_id)) { w.env_id = envs[0].id; }
		const body = h('div'), routeBox = h('div');
		const stepper = h('ol', { class: 'sf-steps', 'aria-label': __('Wizard steps', 'sitecourier') });
		const NAMES = [__('Direction', 'sitecourier'), __('What to copy', 'sitecourier'), __('Review', 'sitecourier'), __('Confirm', 'sitecourier')];
		const env = () => envs.find((e) => e.id === w.env_id);
		const draw = () => {
			mount(stepper, NAMES.map((n, i) => h('li', { class: 'sf-step' + (w.step === i + 1 ? ' is-current' : w.step > i + 1 ? ' is-done' : ''), 'aria-current': w.step === i + 1 ? 'step' : null }, w.step > i + 1 ? h('button', { type: 'button', class: 'sf-step__btn', title: sprintf(/* translators: %s: step name */ __('Go back to %s', 'sitecourier'), n), onclick: () => { w.step = i + 1; draw(); } }, h('span', { class: 'sf-step__n' }, String(i + 1)), ' ', n) : [h('span', { class: 'sf-step__n' }, String(i + 1)), ' ', n])));
			mount(routeBox, route(...sidesFor(env(), w.direction)));
			mount(body, [step1, step2, step3, step4][w.step - 1]());
			announce(sprintf(/* translators: 1: step number, 2: number of steps, 3: step name */ __('Step %1$d of %2$d: %3$s', 'sitecourier'), w.step, NAMES.length, NAMES[w.step - 1]));
			window.scrollTo(0, 0);
		};
		const nav2 = (back, next, nextLabel) => h('div', { class: 'sf-actions' }, back ? btn(__('Back', 'sitecourier'), { attrs: { onclick: () => { w.step--; draw(); } } }) : null, next ? btn(nextLabel || __('Next', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(async () => { await next(); }) } }) : null);

		function sides() {
			const e = env(), nm = e ? e.name : __('the other site', 'sitecourier');
			const me = sprintf(/* translators: %s: host name of this site */ __('This site (%s)', 'sitecourier'), SF.site.host);
			return w.direction === 'push' ? { from: me, to: nm + ' (' + hostOf(e && e.url) + ')' } : { from: nm + ' (' + hostOf(e && e.url) + ')', to: me };
		}
		function step1() {
			const dirs = h('div', { class: 'sf-radios', role: 'radiogroup', 'aria-label': __('Direction', 'sitecourier') }, [['pull', sprintf(/* translators: %s: site name */ __('Bring %s here', 'sitecourier'), env().name), __('Pull: overwrites this site with what you choose next.', 'sitecourier')], ['push', sprintf(/* translators: %s: site name */ __('Send this site to %s', 'sitecourier'), env().name), __('Push: overwrites the other site with what you choose next.', 'sitecourier')]].map((d) => h('label', { class: 'sf-radio' }, h('input', { type: 'radio', name: 'dir', checked: w.direction === d[0], onchange: () => { w.direction = d[0]; w.tsel = null; w.sub = { themes: null, plugins: null }; w.pick = { themes: 'all', plugins: 'all' }; draw(); } }), h('span', null, h('strong', null, d[1]), h('span', { class: 'sf-help' }, d[2])))));
			return card(__('Which way do you want to copy?', 'sitecourier'), field(__('Other site', 'sitecourier'), select(envs.map((e) => [String(e.id), e.name + ' (' + hostOf(e.url) + ')']), String(w.env_id), (ev) => { w.env_id = Number(ev.target.value); w.tsel = null; w.sub = { themes: null, plugins: null }; w.pick = { themes: 'all', plugins: 'all' }; draw(); }, __('Environment', 'sitecourier'))), dirs,
				nav2(false, () => { w.step = 2; draw(); }));
		}

		function step2() {
			const hint = h('span', { class: 'sf-help', 'aria-live': 'polite' });
			const suggest = () => { // Never selects anything; without an answer from the other site there is just no hint.
				const ins = inspectCache[w.env_id], n = ins ? Number(((w.direction === 'push' ? ins.remote : ins.local).counts || {}).orders) || 0 : 0;
				if (n) { mount(hint, h('span', { class: 'sf-tag sf-tag--ok' }, __('Suggested', 'sitecourier')), ' ', sprintf(/* translators: %s: number of orders */ _n('The destination has %s order.', 'The destination has %s orders.', n, 'sitecourier'), fmt(n))); }
			};
			const presets = h('div', { class: 'sf-radios sf-radios--presets', role: 'radiogroup', 'aria-label': __('What to copy', 'sitecourier') }, PRESETS.map((x) => h('label', { class: 'sf-radio' }, h('input', { type: 'radio', name: 'preset', checked: w.preset === x[0], onchange: () => { const redraw = w.preset === 'custom' || x[0] === 'custom'; w.preset = x[0]; if (redraw) { draw(); } } }), h('span', null, h('strong', null, x[1]), h('span', { class: 'sf-help' }, x[2]), x[0] === 'live_store' ? hint : null))));
			if (inspectCache[w.env_id]) { suggest(); } else if (w.preset !== 'custom') { const id = w.env_id; api('GET', '/environments/' + id + '/inspect').then((r) => { inspectCache[id] = r; suggest(); }).catch(() => {}); }
			if (w.preset !== 'custom') { return card(__('What do you want to copy?', 'sitecourier'), presets, nav2(true, () => { w.step = 3; draw(); })); }
			const adv = h('div');
			const extra = h('div');
			const loadInspect = async () => {
				if (!inspectCache[w.env_id]) { mount(adv, loading()); try { inspectCache[w.env_id] = await api('GET', '/environments/' + w.env_id + '/inspect'); } catch (e) { mount(adv, notice(errMsg(e), 'danger')); return; } }
				if (!live(g)) { return; }
				suggest();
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
				h('details', { class: 'sf-more', open: mode === 'advanced' }, h('summary', null, __('Advanced options', 'sitecourier')),
					field(__('Rows per batch', 'sitecourier'), h('input', { class: 'sf-input', type: 'number', min: 10, max: 5000, value: w.rows, oninput: (ev) => { w.rows = ev.target.value; } }), __('Database rows sent per request. Higher is faster; lower it only if the other host times out or runs out of memory.', 'sitecourier')), field(__('Transfer chunk size (MB)', 'sitecourier'), h('input', { class: 'sf-input', type: 'number', min: 0.0625, max: 4, step: 'any', value: w.chunkMb, oninput: (ev) => { w.chunkMb = ev.target.value; } }), __('Data per request, up to 4 MB. Small files are bundled together up to this size, big files are split into pieces of it. Lower it only if the host rejects large requests.', 'sitecourier')),
					check(__('Mirror deletions', 'sitecourier'), w.mirror, (ev) => { w.mirror = ev.target.checked; }, null, __('Delete files on the destination that do not exist on the source. They are backed up first.', 'sitecourier')), check(__('Also replace GUIDs', 'sitecourier'), w.guids, (ev) => { w.guids = ev.target.checked; }, null, __('Rewrite post GUIDs to the new address. Usually leave off: feed readers use GUIDs as permanent IDs.', 'sitecourier'))));
			loadInspect();
			return card(__('What do you want to copy?', 'sitecourier'), presets, adv, extra, nav2(true, () => { const c = components(w); if (!c.db && !Object.keys(c.files).length) { throw new Error(__('Select at least one thing to migrate.', 'sitecourier')); } if (c.db && c.tables && !c.tables.length) { throw new Error(__('Select at least one table or turn the database off.', 'sitecourier')); } ['themes', 'plugins'].forEach((r) => { if (w.roots[r] && w.pick[r] !== 'all' && w.sub[r] && !w.sub[r].size) { throw new Error((r === 'themes' ? __('No themes selected. Choose at least one or untick themes.', 'sitecourier') : __('No plugins selected. Choose at least one or untick plugins.', 'sitecourier'))); } }); w.step = 3; draw(); }));
		}

		function summary() {
			const c = components(w), s = sides(), o = payload(w).options;
			const tuning = mode === 'advanced' ? [[__('Rows per batch', 'sitecourier'), o.rows], [__('Chunk size', 'sitecourier'), bytes(o.chunk)]] : [];
			return kv([[__('From', 'sitecourier'), s.from], [__('To (overwritten)', 'sitecourier'), s.to], [__('Database', 'sitecourier'), c.db ? (c.tables ? sprintf(/* translators: %d: number of tables */ _n('%d selected table', '%d selected tables', c.tables.length, 'sitecourier'), c.tables.length) : __('All tables', 'sitecourier')) : __('Not included', 'sitecourier')],
				[__('Files', 'sitecourier'), Object.keys(c.files).map((k) => k + (Array.isArray(c.files[k]) ? ' (' + c.files[k].join(', ') + ')' : '')).join(', ') || __('Not included', 'sitecourier')], [__('Exclusions', 'sitecourier'), lines(w.exclude).join(', ') || __('None', 'sitecourier')],
				[__('Extra replacements', 'sitecourier'), w.reps.filter((r) => r[0]).map((r) => r[0] + ' → ' + r[1]).join('; ') || __('None', 'sitecourier')], ...tuning, mode === 'advanced' || o.mirror ? [__('Mirror deletions', 'sitecourier'), o.mirror] : null, mode === 'advanced' || o.replace_guids ? [__('Replace GUIDs', 'sitecourier'), o.replace_guids] : null, [__('Left out', 'sitecourier'), leftOut(o)]].filter(Boolean));
		}
		/** What will happen, in plain sentences. */
		function plan() {
			const c = components(w), host = destHost(env(), w.direction), o = payload(w).options;
			const files = Object.keys(c.files).map((k) => (ROOTS.find((r) => r[0] === k) || [k, k])[1]);
			return h('ul', { class: 'sf-plan' },
				c.db ? h('li', null, c.tables ? sprintf(/* translators: 1: number of tables, 2: domain */ _n('Replace %1$d database table on %2$s.', 'Replace %1$d database tables on %2$s.', c.tables.length, 'sitecourier'), c.tables.length, host) : sprintf(/* translators: %s: domain */ __('Replace the whole database on %s.', 'sitecourier'), host)) : null,
				files.length ? h('li', null, sprintf(/* translators: 1: list of folders, 2: domain */ __('Copy %1$s to %2$s.', 'sitecourier'), files.join(', '), host) + (o.mirror ? ' ' + __('Files that only exist there are deleted.', 'sitecourier') : '')) : null,
				c.db ? h('li', null, __('Site addresses are rewritten to the destination address.', 'sitecourier')) : null,
				h('li', null, sprintf(/* translators: %s: domain */ __('A backup of %s is taken first. You can roll back from the job page or Backups.', 'sitecourier'), host)));
		}
		const details = () => h('details', { class: 'sf-more', open: mode === 'advanced' }, h('summary', null, __('Details', 'sitecourier')), summary());
		function step3() {
			return card(__('What will happen', 'sitecourier'), plan(), details(),
				h('p', null, __('Check first: SiteCourier compares both sites and lists problems. Nothing is changed.', 'sitecourier')),
				h('div', { class: 'sf-actions sf-actions--wrap' }, btn(__('Back', 'sitecourier'), { attrs: { onclick: () => { w.step = 2; draw(); } } }), btn(__('Check first (dry run)', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(async () => { const sent = payload(w); const j = await api('POST', '/jobs', Object.assign({ type: 'migrate', dry_run: true, label: w.label || 'Dry run' }, sent)); w.checked = [j.id, JSON.stringify(sent)]; go('#/jobs/' + j.id); }) } }), btn(__('Skip the check', 'sitecourier'), { attrs: { onclick: () => { w.step = 4; draw(); } } })));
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
			return card(__('Confirm and start', 'sitecourier'), plan(), details(),
				h('p', { class: 'sf-confirm' }, frag(/* translators: %s: domain name */ __('This overwrites %s. Type the domain to enable the button.', 'sitecourier'), h('strong', null, host))), typed,
				h('div', { class: 'sf-actions' }, btn(__('Back', 'sitecourier'), { attrs: { onclick: () => { w.step = 3; draw(); } } }), start),
				h('details', { class: 'sf-more sf-more--after', open: mode === 'advanced' || !!w.profileId }, h('summary', null, __('Label, save or schedule (optional)', 'sitecourier')), field(__('Label (optional)', 'sitecourier'), lab), field(__('Profile name', 'sitecourier'), pn), field(__('Schedule', 'sitecourier'), sched, __('Scheduled runs need the destination domain typed above.', 'sitecourier')), h('div', { class: 'sf-actions' }, save)));
		}
		const root = h('div', null, w.profileId ? notice(__('Editing a saved profile. "Update profile" on the last step saves your changes.', 'sitecourier')) : null, stepper, routeBox, body);
		draw();
		return page(__('Copy a site', 'sitecourier'), null, root);
	}

	/* ====================== Job page ====================== */
	const STAGES = ['preparing', 'exporting', 'transferring', 'backing_up', 'importing', 'validating', 'completed'];
	const FINAL = ['completed', 'failed', 'cancelled'];
	const SPEED_WINDOW = 12;

	async function jobPage(p, g) {
		const id = Number(p.id);
		let job = await api('GET', '/jobs/' + id);
		const envs = await getEnvs().catch(() => []);
		const head = h('div'), prog = h('div', { role: 'status', 'aria-live': 'polite', class: 'sf-live' }), bars = h('div'), actions = h('div', { class: 'sf-actions sf-actions--wrap' }), detail = h('div'), logBox = h('div'), warnBox = h('div'), msg = h('div');
		const samples = [], opened = {};
		// The page redraws every second while a job runs, so remember what the user opened.
		const more = (key, title, open, ...kids) => h('details', { class: 'sf-more', open: key in opened ? opened[key] : open, ontoggle: (ev) => { opened[key] = ev.currentTarget.open; } }, h('summary', { 'data-key': key }, title), kids);
		let drawn = '';
		const adv = mode === 'advanced';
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
				job.type === 'migrate' && job.params && job.params.direction ? route(...sidesFor(envs.find((e) => e.id === Number(job.env_id)), job.params.direction).map((x) => Object.assign(x, { overwrite: x.overwrite && !job.dry_run }))) : null,
				job.dry_run ? notice(__('Dry run — nothing was changed', 'sitecourier'), 'info') : null,
				h('p', null, badge(job.status), ' ', h('span', { class: 'sf-muted' }, (job.status === 'completed' ? '' : sprintf(/* translators: %s: job stage */ __('Stage: %s', 'sitecourier'), label(job.stage)) + ' · ') + (job.params && job.params.direction ? (job.params.direction === 'push' ? __('Push', 'sitecourier') : __('Pull', 'sitecourier')) + ' · ' + envName(envs, job.env_id) + ' · ' : '') + sprintf(/* translators: %s: date and time */ __('Started %s', 'sitecourier'), when(job.created_at)))),
				job.type === 'migrate' && job.status !== 'completed' ? h('ol', { class: 'sf-steps sf-steps--stage', 'aria-label': __('Stages', 'sitecourier') }, (job.dry_run ? STAGES.slice(0, 3) : STAGES).map((s, i) => h('li', { class: 'sf-step' + ((job.status === 'completed' && !job.dry_run) || (idx > i) || (job.dry_run && job.status === 'completed') ? ' is-done' : idx === i ? (failed ? ' is-failed' : ' is-current') : ''), 'aria-current': idx === i && !FINAL.includes(job.status) ? 'step' : null }, h('span', { class: 'sf-step__n' }, String(i + 1)), ' ', label(s)))) : null,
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
			// Straight from a finished check to the confirm step, as long as the selection is still the one that was checked.
			if (job.dry_run && job.type === 'migrate' && st === 'completed' && wiz && wiz.checked && wiz.checked[0] === id && wiz.checked[1] === JSON.stringify(payload(wiz))) {
				const back = (step) => () => { wiz.step = step; go('#/migrate'); };
				a.push(btn(__('Continue to confirm', 'sitecourier'), { kind: 'primary', attrs: { onclick: back(4) } }), btn(__('Change what to copy', 'sitecourier'), { attrs: { onclick: back(2) } }));
			}
			if (['pending', 'running'].includes(st)) { a.push(act('pause', __('Pause', 'sitecourier'))); }
			if (['paused', 'failed'].includes(st)) { a.push(act('resume', __('Resume', 'sitecourier'), 'primary')); }
			if (st === 'awaiting_approval') { a.push(act('approve', __('Approve', 'sitecourier'), 'primary')); }
			if (!FINAL.includes(st) && !written) { a.push(btn(__('Cancel job', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: __('Cancel job', 'sitecourier'), text: __('Stop this job and clean up temporary files?', 'sitecourier'), expected: 'cancel', label: __('Cancel job', 'sitecourier'), onConfirm: async () => { job = Object.assign(job, await api('POST', '/jobs/' + id + '/cancel')); actKey = ''; refresh(); } }) } })); }
			if (job.type === 'export' && st === 'completed' && !(job.params && job.params.remove_zip)) { a.push(link(__('Download zip', 'sitecourier'), SF.root + '/jobs/' + id + '/download?_wpnonce=' + encodeURIComponent(SF.nonce), 'primary')); }
			if (job.type === 'import' && st === 'completed' && job.report && job.report.backup_id) { a.push(link(__('Go to backups', 'sitecourier'), '#/backups', 'primary')); }
			if (['migrate', 'replace'].includes(job.type) && job.report && job.report.backup_id && !job.dry_run) {
				const env = envs.find((e) => e.id === Number(job.env_id)), host = job.type === 'replace' ? SF.site.host : destHost(env, job.params.direction);
				a.push(btn(__('Roll back', 'sitecourier'), { kind: 'warn', attrs: { onclick: () => typedModal({ title: __('Roll back', 'sitecourier'), text: sprintf(/* translators: %s: domain name */ __('Restore %s to the backup taken before this job. Newer changes there are lost.', 'sitecourier'), host), expected: host, label: __('Roll back', 'sitecourier'), onConfirm: async (v) => { const j = await api('POST', '/jobs/' + id + '/rollback', { confirm: v }); go('#/jobs/' + j.id); } }) } }));
			}
			mount(actions, a);
		}
		function row(name, v) { return v === undefined || v === null || v === '' ? null : [name, v]; }
		function drawDetail() {
			const now = JSON.stringify([job.status, job.report, job.log]);
			if (now === drawn) { return; } // Do not rebuild under a keyboard or screen reader user for nothing.
			drawn = now;
			const at = document.activeElement && (detail.contains(document.activeElement) || logBox.contains(document.activeElement)) ? document.activeElement.getAttribute('data-key') : null;
			const r = job.report || {}, out = [];
			if (r.source) { out.push(kv([row(__('Source', 'sitecourier'), r.source), row(__('Destination', 'sitecourier'), r.destination)].filter(Boolean))); }
			const pairs = [row(__('Backup taken', 'sitecourier'), r.backup_id ? '#' + r.backup_id + ' ' + (r.backup_verified || r.verified ? __('(verified)', 'sitecourier') : __('(not verified)', 'sitecourier')) : null), row(__('Replacements made', 'sitecourier'), r.replacements_made), row(__('Rows changed', 'sitecourier'), r.rows_changed), row(__('Files installed', 'sitecourier'), r.files_installed), row(__('Files replaced', 'sitecourier'), r.files_replaced), row(__('Files deleted', 'sitecourier'), r.files_deleted), r.files ? row(__('Files to transfer', 'sitecourier'), r.files.to_transfer + ' (' + bytes(r.files.bytes) + ')' + (r.files.to_delete ? ', ' + sprintf(/* translators: %s: number of files */ __('%s to delete', 'sitecourier'), Array.isArray(r.files.to_delete) ? r.files.to_delete.length : r.files.to_delete) : '')) : null, r.left_out && Object.keys(r.left_out).length ? row(__('Left out', 'sitecourier'), leftOut({ skip_spam: r.left_out.skip_spam, skip_revisions: r.left_out.skip_revisions, empty_tables: r.left_out.empty })) : null, row(__('Estimated database size', 'sitecourier'), r.db_bytes_estimated ? bytes(r.db_bytes_estimated) : null), row(__('Zip size', 'sitecourier'), r.zip_bytes ? bytes(r.zip_bytes) : null), row(__('Copied to', 'sitecourier'), (r.uploaded || []).join(', ')), row(__('Skipped serialized values', 'sitecourier'), r.serialized_skipped)].filter(Boolean);
			if (pairs.length) { out.push(kv(pairs)); }
			mount(warnBox, r.warnings && r.warnings.length ? [h('h3', null, job.dry_run ? __('Read this before you start', 'sitecourier') : __('Warnings', 'sitecourier')), h('ul', { class: 'sf-list sf-warnings' }, r.warnings.map((x) => h('li', null, icon('warning'), h('span', null, x))))] : null);
			if (r.validation && r.validation.length) { out.push(h('h3', null, __('Validation', 'sitecourier')), h('ul', { class: 'sf-list' }, r.validation.map((x) => h('li', null, x)))); }
			if (Array.isArray(r.tables) && r.tables.length) { out.push(more('tables', __('Tables', 'sitecourier'), adv, table([__('Table', 'sitecourier'), __('Rows', 'sitecourier')], r.tables.map((t) => tr(t.table, t.estimated ? sprintf(/* translators: %s: estimated number of rows */ __('about %s', 'sitecourier'), fmt(t.rows)) : fmt(t.rows)))))); } else if (r.db_counts && typeof r.db_counts === 'object') { out.push(more('tables', __('Tables', 'sitecourier'), adv, table([__('Table', 'sitecourier'), __('Rows', 'sitecourier')], Object.keys(r.db_counts).map((k) => tr(k, fmt(r.db_counts[k])))))); }
			if (r.replacements && r.replacements.length) { out.push(more('addresses', sprintf(/* translators: %d: number of address forms */ _n('Address replacements (%d)', 'Address replacements (%d)', r.replacements.length, 'sitecourier'), r.replacements.length), false, h('ul', { class: 'sf-list sf-mono' }, r.replacements.map((x) => h('li', { class: 'sf-break' }, fmt(x)))))); }
			if (r.files_skipped && r.files_skipped.length) { out.push(h('h3', null, __('Files skipped', 'sitecourier')), h('ul', { class: 'sf-list sf-mono' }, r.files_skipped.slice(0, 50).map((x) => h('li', { class: 'sf-break' }, x)))); }
			if (r.replacement_preview && r.replacement_preview.length) {
				out.push(more('preview', __('Replacement preview', 'sitecourier'), adv || job.type === 'replace', h('p', { class: 'sf-help' }, job.type === 'replace' ? (job.dry_run ? __('Every table was searched. Nothing was changed; these are examples of what would change.', 'sitecourier') : __('Examples of what changed.', 'sitecourier')) : __('Sample only: taken from the first rows of a few tables. Nothing was changed.', 'sitecourier')),
					r.replacement_preview.map((t) => h('div', { class: 'sf-sample' }, h('h4', null, job.type === 'replace' ? sprintf(/* translators: 1: table name, 2: number of replacements, 3: number of cells, 4: rows changed, 5: rows checked */ __('%1$s: %2$s replacement(s) in %3$s cell(s), %4$s of %5$s rows', 'sitecourier'), t.table, t.replacements, t.cells, t.rows_changed, t.rows_sampled) : sprintf(/* translators: 1: table name, 2: number of replacements, 3: number of rows */ __('%1$s: %2$s replacement(s) in %3$s sampled rows', 'sitecourier'), t.table, t.replacements, t.rows_sampled)), t.serialized ? h('p', { class: 'sf-help' }, sprintf(/* translators: 1: number of serialized values, 2: how many of them cannot be parsed */ __('Serialized values in the sample: %1$s. Cannot be parsed, so left unchanged: %2$s.', 'sitecourier'), fmt(t.serialized), fmt(t.unparsed || 0))) : null, (t.examples || []).map((x) => h('div', { class: 'sf-diff' }, h('div', { class: 'sf-mono sf-break' }, h('span', { class: 'sf-tag' }, __('Sample before', 'sitecourier')), ' ', x.before), h('div', { class: 'sf-mono sf-break' }, h('span', { class: 'sf-tag' }, __('Sample after', 'sitecourier')), ' ', x.after), h('div', { class: 'sf-help' }, sprintf(/* translators: %s: database column name */ __('Column: %s', 'sitecourier'), x.column), x.serialized ? [' ', h('span', { class: 'sf-tag' }, __('Serialized', 'sitecourier'))] : null)))))));
			}
			mount(detail, out.length ? card(__('Report', 'sitecourier'), out) : null);
			mount(logBox, card(null, more('log', __('Job log', 'sitecourier'), adv || job.status === 'failed', (job.log || []).length ? table([__('Time', 'sitecourier'), __('Level', 'sitecourier'), __('Message', 'sitecourier')], job.log.map((l) => tr(when(l.created_at), badge(l.level), l.message))) : h('p', { class: 'sf-muted' }, __('No log entries yet.', 'sitecourier')))));
			if (at) { const again = [...detail.querySelectorAll('summary'), ...logBox.querySelectorAll('summary')].find((x) => x.getAttribute('data-key') === at); if (again) { again.focus({ preventScroll: true }); } }
		}
		function refresh() {
			drawHead(); drawBars(); drawActions(); drawDetail();
			const done = job.status === 'completed';
			bars.hidden = done; // The report says what was done; a dry run would show 0%.
			prog.classList.toggle('sf-sr', done); // Still announced to screen readers.
			const pr = job.progress || {};
			mount(prog, label(job.status) + (done ? '' : ' — ' + label(job.stage)) + (pr.bytes_total > 0 && !job.dry_run ? ', ' + sprintf(/* translators: %d: percentage */ __('%d%% of data', 'sitecourier'), Math.floor(pr.bytes_done / pr.bytes_total * 100)) : ''), pr.current && !FINAL.includes(job.status) ? h('span', { class: 'sf-help sf-mono sf-break' }, sprintf(/* translators: %s: current file or table */ __('Now: %s', 'sitecourier'), pr.current)) : null);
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
		const view = page(__('Job', 'sitecourier'), null, h('p', null, h('a', { href: '#/jobs' }, __('← All activity', 'sitecourier'))), msg, card(null, head, prog, bars, warnBox, actions), detail, logBox);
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
					btn(__('Preview changes', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(async () => { const j = await api('POST', '/jobs', Object.assign(body(), { dry_run: true, label: 'Find & replace dry run' })); go('#/jobs/' + j.id); }) } }),
					btn(__('Replace…', 'sitecourier'), { kind: 'danger', attrs: { onclick: onclickRun(async () => { body(); typedModal({ title: __('Replace text in the database', 'sitecourier'), text: sprintf(/* translators: %s: domain name */ __('This changes %s. A verified backup of the affected tables is taken first and you can roll back from the job page.', 'sitecourier'), SF.site.host), expected: SF.site.host, label: __('Replace', 'sitecourier'), onConfirm: async (v) => { const j = await api('POST', '/jobs', Object.assign(body(), { confirm: v, label: __('Find & replace', 'sitecourier') })); go('#/jobs/' + j.id); } }); }) } }))));
	}

	/* ====================== Jobs / History ====================== */
	async function jobsTable() {
		const [jobs, envs] = await Promise.all([api('GET', '/jobs?limit=100'), getEnvs().catch(() => [])]);
		const box = h('div');
		let f = '';
		const draw = () => {
			const list = jobs.filter((j) => !f || j.status === f);
			mount(box, list.length ? paged([__('Job', 'sitecourier'), __('Type', 'sitecourier'), __('Environment', 'sitecourier'), __('Status', 'sitecourier'), __('Stage', 'sitecourier'), __('Started', 'sitecourier'), ''], list.map((j) => tr(h('a', { href: '#/jobs/' + j.id }, '#' + j.id + (j.params && j.params.label ? ' ' + j.params.label : '')), label(j.type) + (j.dry_run ? ' ' + __('(dry run)', 'sitecourier') : '') + (j.params && j.params.direction ? ' · ' + j.params.direction : ''), j.env_id ? envName(envs, j.env_id) : __('This site', 'sitecourier'), badge(j.status), label(j.stage), when(j.created_at), link(__('Open', 'sitecourier'), '#/jobs/' + j.id)))) : empty(__('No jobs match.', 'sitecourier'), link(__('New migration', 'sitecourier'), '#/migrate?fresh=1', 'primary')));
		};
		draw();
		return card(null, field(__('Status', 'sitecourier'), select([['', __('All', 'sitecourier')], 'pending', 'running', 'paused', 'awaiting_approval', 'completed', 'failed', 'cancelled'], '', (ev) => { f = ev.target.value; draw(); }, __('Filter by status', 'sitecourier'))), box);
	}
	const activityTabs = (at) => h('nav', { class: 'sf-tabs', 'aria-label': __('Activity', 'sitecourier') }, [['jobs', __('Jobs', 'sitecourier')], ['history', __('Event log', 'sitecourier')]].map((t) => h('a', { href: '#/' + t[0], 'aria-current': t[0] === at ? 'page' : null }, t[1])));
	async function jobsView() { return page(__('Activity', 'sitecourier'), __('Copies, backups and restores that ran or are running.', 'sitecourier'), activityTabs('jobs'), await jobsTable()); }

	async function history() {
		const box = h('div');
		const load = async (lv) => { mount(box, loading()); const rows = await api('GET', '/log?limit=200' + (lv ? '&level=' + encodeURIComponent(lv) : '')); mount(box, rows.length ? paged([__('Time', 'sitecourier'), __('Level', 'sitecourier'), __('User', 'sitecourier'), __('Event', 'sitecourier'), __('Message', 'sitecourier'), __('Job', 'sitecourier')], rows.map((l) => tr(when(l.created_at), badge(l.level), l.user_login || '-', l.event, l.message, l.job_id ? h('a', { href: '#/jobs/' + Number(l.job_id) }, '#' + Number(l.job_id)) : '-'))) : empty(__('Nothing logged yet.', 'sitecourier'))); };
		const view = page(__('Activity', 'sitecourier'), __('Who did what, and when.', 'sitecourier'), activityTabs('history'), card(null, field(__('Level', 'sitecourier'), select([['', __('All', 'sitecourier')], 'info', 'warning', 'error'], '', (ev) => load(ev.target.value).catch(fail), __('Filter by level', 'sitecourier'))), box));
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
		const contents = (b) => [sprintf(/* translators: %d: number of tables */ _n('%d table', '%d tables', Object.keys(b.tables || {}).length, 'sitecourier'), Object.keys(b.tables || {}).length), b.files ? sprintf(/* translators: 1: number of files, 2: size */ __('%1$s files (%2$s)', 'sitecourier'), Number(b.files.files || 0).toLocaleString(), bytes(b.files.bytes)) : __('no files', 'sitecourier')].join(', ');
		const rows = list.map((b) => tr('#' + b.id, h('div', null, b.label || label(b.kind), b.label ? h('span', { class: 'sf-help' }, label(b.kind)) : null), when(b.created_at), contents(b), h('span', null, badge(b.status), ' ', badge(b.verified ? 'verified' : 'pending', b.verified ? 'success' : 'warn')),
			h('div', { class: 'sf-actions sf-actions--row' },
				b.status === 'available' ? btn(__('Restore', 'sitecourier'), { kind: 'warn', attrs: { 'aria-label': sprintf(/* translators: %s: backup ID */ __('Restore backup #%s', 'sitecourier'), b.id), onclick: () => typedModal({ title: sprintf(/* translators: %s: backup ID */ __('Restore backup #%s', 'sitecourier'), b.id), text: [h('p', null, __('This replaces the current database and files of this site with the backup. Newer changes are lost.', 'sitecourier')), kv([[__('Taken', 'sitecourier'), when(b.created_at)], [__('Contains', 'sitecourier'), contents(b)], [__('Label', 'sitecourier'), b.label || label(b.kind)]])], expected: SF.site.host, label: __('Restore', 'sitecourier'), onConfirm: async (v) => { const j = await api('POST', '/jobs', { type: 'restore', backup_id: b.id, confirm: v }); go('#/jobs/' + j.id); } }) } }) : null,
				menu(__('More', 'sitecourier'), [
				b.status === 'available' ? btn(__('Download zip', 'sitecourier'), { attrs: { title: __('Build a portable zip of this backup (database + files) to download or import on another site.', 'sitecourier'), onclick: onclickRun(async () => { const j = await api('POST', '/jobs', { type: 'export', backup_id: b.id }); go('#/jobs/' + j.id); }) } }) : null,
				b.status === 'available' && targets.length ? btn(__('Copy offsite', 'sitecourier'), { attrs: { title: __('Upload this backup to your offsite storage.', 'sitecourier'), onclick: () => pickTargets(targets, async (ids) => { const j = await api('POST', '/jobs', { type: 'export', backup_id: b.id, upload_to: ids, remove_zip: true }); go('#/jobs/' + j.id); }) } }) : null,
				btn(__('Verify', 'sitecourier'), { attrs: { onclick: onclickRun(async () => { const r = await api('POST', '/backups/' + b.id + '/verify'); toast((r.verified ? sprintf(/* translators: %s: backup ID */ __('Backup #%s is verified.', 'sitecourier'), b.id) : sprintf(/* translators: %s: backup ID */ __('Backup #%s failed verification.', 'sitecourier'), b.id)), r.verified ? 'success' : 'error'); reload(); }) } }),
				btn(__('Delete', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: sprintf(/* translators: %s: backup ID */ __('Delete backup #%s', 'sitecourier'), b.id), text: __('This permanently deletes the backup.', 'sitecourier'), expected: 'delete', label: __('Delete', 'sitecourier'), onConfirm: async () => { await api('DELETE', '/backups/' + b.id, { confirm: 'delete' }); reload(); } }) } })]))));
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
		const imp = card(null, h('details', { class: 'sf-more sf-more--plain' }, h('summary', null, __('Import a backup', 'sitecourier')), h('p', { class: 'sf-muted' }, __('Upload a SiteCourier backup zip (from "Download zip" on any site). It is added to the list below; nothing changes until you click Restore.', 'sitecourier')),
			field(__('Zip password (only if the backup is encrypted)', 'sitecourier'), ipw), field(__('Backup zip', 'sitecourier'), file, __('Big files are uploaded in pieces, so the server upload limit does not apply.', 'sitecourier')),
			h('div', { class: 'sf-actions' }, btn(__('Upload and import', 'sitecourier'), { kind: 'primary', attrs: { onclick: onclickRun(startUp) } }))), prog);
		const remote = targets.filter((t) => t.connected).map((t) => card(sprintf(/* translators: %s: storage name */ __('In %s', 'sitecourier'), t.name), offsiteFiles(t)));
		return page(__('Backups', 'sitecourier'), __('SiteCourier takes one automatically before every migration.', 'sitecourier'), card(__('Your backups', 'sitecourier'), list.length ? paged([__('ID', 'sitecourier'), __('Backup', 'sitecourier'), __('Created', 'sitecourier'), __('Contains', 'sitecourier'), __('Status', 'sitecourier'), __('Actions', 'sitecourier')], rows) : empty(__('No backups yet. Create one below.', 'sitecourier'))), create, imp, remote);
	}

	/* ====================== Profiles ====================== */
	async function profiles() {
		const [list, envs] = await Promise.all([api('GET', '/profiles'), getEnvs()]);
		const reload = () => render();
		const rows = list.map((pr) => {
			const env = envs.find((e) => e.id === pr.env_id), dir = pr.params && pr.params.direction === 'pull' ? 'pull' : 'push', host = destHost(env, dir);
			return tr(h('strong', null, pr.name), sprintf(dir === 'push' ? /* translators: %s: site name */ __('Push to %s', 'sitecourier') : /* translators: %s: site name */ __('Pull from %s', 'sitecourier'), envName(envs, pr.env_id)), pr.schedule ? label(pr.schedule) : __('Manual', 'sitecourier'), when(pr.last_run),
				h('div', { class: 'sf-actions sf-actions--row' },
					btn(__('Run', 'sitecourier'), { kind: 'primary', attrs: { onclick: () => typedModal({ title: sprintf(/* translators: %s: profile name */ __('Run "%s"', 'sitecourier'), pr.name), text: sprintf(/* translators: %s: domain name */ __('This overwrites %s.', 'sitecourier'), host), expected: host, label: __('Run now', 'sitecourier'), onConfirm: async (v) => { const j = await api('POST', '/profiles/' + pr.id + '/run', { confirm: v }); go('#/jobs/' + j.id); } }) } }),
					btn(__('Edit', 'sitecourier'), { attrs: { onclick: () => { wiz = fromParams(pr.params || {}); wiz.profileId = pr.id; wiz.name = pr.name; wiz.schedule = pr.schedule || ''; wiz.label = (pr.params || {}).label || ''; wiz.step = 2; go('#/migrate'); } } }),
					menu(__('More', 'sitecourier'), [btn(__('Duplicate', 'sitecourier'), { attrs: { onclick: onclickRun(async () => { await api('POST', '/profiles/' + pr.id + '/duplicate'); reload(); }) } }),
					btn(__('Rename', 'sitecourier'), { attrs: { onclick: () => renameProfile(pr, reload) } }),
					btn(__('Delete', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: __('Delete profile', 'sitecourier'), text: sprintf(/* translators: %s: profile name */ __('Delete "%s"?', 'sitecourier'), pr.name), expected: 'delete', label: __('Delete', 'sitecourier'), onConfirm: async () => { await api('DELETE', '/profiles/' + pr.id); reload(); } }) } })])));
		});
		return page(__('Saved migrations', 'sitecourier'), __('Saved migrations you can run again or schedule.', 'sitecourier'), card(null, list.length ? paged([__('Name', 'sitecourier'), __('Target', 'sitecourier'), __('Schedule', 'sitecourier'), __('Last run', 'sitecourier'), __('Actions', 'sitecourier')], rows) : empty(__('Nothing saved yet. Set up a copy, then save it on the last step to run it again or on a schedule.', 'sitecourier'), link(__('Copy a site', 'sitecourier'), '#/migrate?fresh=1', 'primary'))));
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
			h('div', { class: 'sf-actions sf-actions--row' },
				['gdrive', 'dropbox'].includes(t.type) ? btn(t.connected ? __('Reconnect', 'sitecourier') : __('Connect', 'sitecourier'), { kind: t.connected ? null : 'primary', attrs: { onclick: onclickRun(async () => { const r = await api('POST', '/offsite/' + t.id + '/authorize'); const u = safeUrl(r.url); if (u) { location.href = u; } }) } }) : null,
				t.connected ? btn(__('Test', 'sitecourier'), { attrs: { onclick: onclickRun(async () => { const f = await api('GET', '/offsite/' + t.id + '/files'); toast(sprintf(/* translators: 1: storage name, 2: number of backup zips */ __('%1$s works (%2$s backup zip(s) there).', 'sitecourier'), t.name, f.length), 'success'); }) } }) : null,
				menu(__('More', 'sitecourier'), [btn(__('Edit', 'sitecourier'), { attrs: { onclick: () => drawForm(t) } }),
				btn(__('Delete', 'sitecourier'), { kind: 'danger', attrs: { onclick: () => typedModal({ title: sprintf(/* translators: %s: storage name */ __('Remove %s', 'sitecourier'), t.name), text: __('SiteCourier forgets this storage. Files already uploaded stay there.', 'sitecourier'), expected: 'delete', label: __('Remove', 'sitecourier'), onConfirm: async () => { await api('DELETE', '/offsite/' + t.id); render(); } }) } })]))));
		return card(__('Offsite storage', 'sitecourier'), h('p', { class: 'sf-muted' }, __('Keep copies of your backups somewhere other than this server. Tick "Auto" to upload every new backup automatically.', 'sitecourier')),
			q.get('offsite') === '1' ? notice(__('Storage connected.', 'sitecourier'), 'success') : q.get('offsite') === '0' ? notice(__('Connecting failed. Check the client ID, secret and redirect URI, then try again (details in Activity, Event log).', 'sitecourier'), 'danger') : null,
			list.length ? table([__('Name', 'sitecourier'), __('Type', 'sitecourier'), __('Status', 'sitecourier'), __('Copy new backups', 'sitecourier'), __('Actions', 'sitecourier')], rows) : h('p', { class: 'sf-muted' }, __('No offsite storage yet.', 'sitecourier')), form);
	}

	/* ====================== Diagnostics ====================== */
	async function diagnostics() {
		const d = await api('GET', '/diagnostics');
		const rowsOf = (o) => Object.keys(o || {}).map((k) => tr(k, h('span', { class: 'sf-break' }, fmt(o[k]))));
		const bad = d.checks.filter((c) => checkLevel(c) !== 'ok'), good = d.checks.filter((c) => checkLevel(c) === 'ok');
		const heads = [__('Key', 'sitecourier'), __('Value', 'sitecourier')];
		const more = (title, ...kids) => card(null, h('details', { class: 'sf-more sf-more--plain', open: mode === 'advanced' }, h('summary', null, title), kids));
		return page(__('System checks', 'sitecourier'), __('Is this server ready to copy, back up and restore?', 'sitecourier'),
			card(bad.length ? sprintf(/* translators: %d: number of checks */ _n('%d check needs attention', '%d checks need attention', bad.length, 'sitecourier'), bad.length) : __('Everything is ready', 'sitecourier'),
				bad.length ? h('ul', { class: 'sf-list' }, bad.map((c) => h('li', { class: 'sf-list__row' }, h('span', null, h('strong', null, c.label), c.help ? h('span', { class: 'sf-help' }, c.help) : null), checkBadge(c)))) : null,
				h('details', { class: 'sf-more', open: mode === 'advanced' }, h('summary', null, sprintf(/* translators: %d: number of checks */ _n('%d check passed', '%d checks passed', good.length, 'sitecourier'), good.length)), h('ul', { class: 'sf-list' }, good.map((c) => h('li', { class: 'sf-list__row' }, h('span', null, c.label), checkBadge(c)))))),
			card(__('Need help?', 'sitecourier'), h('p', null, __('Share this report with support. It contains no secrets.', 'sitecourier')), h('div', { class: 'sf-actions' }, btn(__('Copy report', 'sitecourier'), { attrs: { onclick: onclickRun(async () => { await copyText(JSON.stringify(d, null, 2)); toast(__('Report copied.', 'sitecourier'), 'success'); }) } }))),
			more(__('Server details', 'sitecourier'), table(heads, rowsOf(d.info))), more(__('Job runner', 'sitecourier'), table(heads, rowsOf(d.budget).concat([tr(__('Next cron tick', 'sitecourier'), when(d.cron_next)), tr(__('Storage folder', 'sitecourier'), d.storage)]))),
			more(__('Allowed insecure hosts', 'sitecourier'), (d.allowed_hosts || []).length ? h('ul', { class: 'sf-list sf-mono' }, d.allowed_hosts.map((x) => h('li', null, x))) : h('p', { class: 'sf-muted' }, __('None. Only HTTPS peers are allowed.', 'sitecourier'))));
	}

	/* ====================== boot ====================== */
	mount(app,
		h('a', { class: 'sf-skip', href: '#/', onclick: (e) => { e.preventDefault(); const t = main.querySelector('h1') || main; t.setAttribute('tabindex', '-1'); t.focus(); } }, __('Skip to SiteCourier content', 'sitecourier')),
		h('header', { class: 'sf-top' }, h('a', { class: 'sf-brand', href: '#/' }, 'SiteCourier'), h('span', { class: 'sf-site' }, SF.site.name || SF.site.host), h('span', { class: 'sf-spacer' }), modeBox),
		h('div', { class: 'sf-body' }, nav, main), toasts, srStatus);

	api('GET', '/settings').then((s) => { settings = s; mode = s.mode === 'advanced' ? 'advanced' : 'beginner'; }).catch(fail).then(() => {
		window.addEventListener('hashchange', render);
		render();
	});
})();
