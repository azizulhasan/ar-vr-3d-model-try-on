/**
 * "Make with Claude" in the 3D Library: when the button shows, what it says and which page the
 * window opens on. Run: npm test. No dependencies: the shipped file runs in a vm context with a
 * small fake `wp` whose elements are plain objects, turned into text here.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const file = path.join(__dirname, '..', '..', 'admin/js/atlas-ar-claude.js');
const OPEN = { status: 'open', limit: 5, left: 4, credit_resets_at: '' };

function load({ offer = OPEN, job = null, answer = null, pro = false, canConnect = true } = {}) {
	const filters = {}, calls = [], notes = [], actions = [], timers = [];
	const sprintf = (fmt, ...args) => { let i = 0; return String(fmt).replace(/%(\d+\$)?[sd]/g, (m, pos) => String(pos ? args[parseInt(pos, 10) - 1] : args[i++])); };
	let mounted = null;
	const wp = {
		element: {
			createElement: (type, props, ...children) => ({ type, props: Object.assign({}, props, { children }) }), Fragment: 'Fragment',
			useState: (v) => [v, () => {}], useEffect: () => {}, useRef: (v) => ({ current: v }),
			createRoot: () => ({ render: (n) => { mounted = n; }, unmount: () => { mounted = null; } })
		},
		components: new Proxy({}, { get: (t, name) => 'C.' + String(name) }),
		i18n: { __: (s) => s, _n: (a, b, n) => (n === 1 ? a : b), sprintf },
		date: { getSettings: () => ({ formats: { date: 'DATE', datetime: 'DATETIME' } }), dateI18n: (f, iso) => f + ' ' + iso.slice(0, 10) },
		hooks: {
			addFilter: (name, ns, fn, priority) => { filters[name] = { fn, priority }; },
			applyFilters: (name, v) => (name === 'atlasAr.proNotes' && pro ? false : v),
			doAction: (name, what) => actions.push([name, what])
		},
		apiFetch: (req) => { calls.push(req); return answer ? Promise.resolve(answer) : new Promise(() => {}); }
	};
	const node = { remove() {} };
	const window = {
		wp, AtlasARAdminUI: { shell: { notify: (text, o) => notes.push([text, o && o.type]) } },
		atlasArLibrary: { canConnect, integrationsUrl: '#i', claude: { offer, job, maxBytes: 26214400, maxUpload: 8388608, privacyUrl: 'https://www.anthropic.com/legal/privacy', proUrl: '#pro' } }
	};
	vm.runInContext(fs.readFileSync(file, 'utf8'), vm.createContext({
		window, document: { createElement: () => node, body: { appendChild() {} } }, Object, Date, console, clearTimeout: () => {}, setTimeout: (fn, ms) => { timers.push([fn, ms]); return timers.length; }
	}));
	const list = (ctx) => filters['atlasAr.library.actions'].fn([{ id: 'other' }], ctx);
	return {
		calls, notes, actions, timers, priority: filters['atlasAr.library.actions'].priority,
		button: (ctx) => { const a = list(ctx).find((x) => x.id === 'claude'); return a ? text(a.label) : null; },
		window: () => { list().find((x) => x.id === 'claude').open({ done() {} }, null); return text(mounted); }
	};
}

/** Everything a person would read, with the modal's title and the fields' labels. */
function text(n) {
	if (n === null || n === undefined || typeof n === 'boolean') return '';
	if (Array.isArray(n)) return n.map(text).join('');
	if (typeof n !== 'object') return String(n);
	if (typeof n.type === 'function') return text(n.type(Object.assign({}, n.props, { children: n.props.children })));
	return [n.props.title, n.props.label, text(n.props.headerActions)].filter(Boolean).join(' ') + text(n.props.children);
}
const tick = () => new Promise((r) => setImmediate(r));
const JOB = { status: 'working', name: 'Mug', photo_url: '', text: '' };

test('the button shows how many are left, from the service', () => {
	assert.equal(load().button(), 'Make with Claude 4 of 5 left');
	assert.equal(load({ offer: { status: 'open', limit: 3, left: 2 } }).button(), 'Make with Claude 2 of 3 left');
	assert.equal(load().priority, 15);
});

test('no button when the offer is closed or not known, nor in the product picker', () => {
	for (const status of ['closed', 'unknown']) assert.equal(load({ offer: { status, limit: 5, left: 0 } }).button(), null, status);
	assert.equal(load().button({ picker: true }), null);
});

test('without an account the button says free, and the window asks to connect', () => {
	const p = load({ offer: { status: 'connect', limit: 5, left: 0 } });
	assert.equal(p.button(), 'Make with Claude free');
	const w = p.window();
	assert.match(w, /Connect AtlasAR Cloud first/);
	assert.match(w, /5 models in total, not per month/);
	assert.doesNotMatch(w, /Make the 3D model|0 of 5/);
	assert.match(load({ offer: { status: 'connect', limit: 5, left: 0 }, canConnect: false }).window(), /Ask an administrator/);
	assert.match(load({ offer: { status: 'pending', limit: 5, left: 0 } }).window(), /waiting for approval/);
});

test('the form says where the photo goes before anything can be sent', () => {
	const p = load(), w = p.window();
	assert.match(w, /sent through AtlasAR Cloud to Anthropic \(Claude\), which may keep it for up to 30 days/);
	assert.match(w, /Anthropic’s privacy policy/);
	assert.match(w, /Choose a photo to continue\./);
	assert.equal(p.calls.filter((c) => c.method === 'POST').length, 0);
});

test('all used: other ways, with AtlasAR Pro named only when Pro is not active', () => {
	const offer = { status: 'open', limit: 5, left: 0 };
	const free = load({ offer }).window(), pro = load({ offer, pro: true }).window();
	assert.match(free, /You have used all 5 models/);
	assert.match(free, /See AtlasAR Pro/);
	assert.match(pro, /Make with AI: uses your own/);
	assert.doesNotMatch(pro, /AtlasAR Pro/);
});

test('no credit: the date comes from the service, and is left out when there is none', () => {
	const w = load({ offer: { status: 'no_credit', limit: 5, left: 3, credit_resets_at: '2099-01-01T00:00:00+00:00' } }).window();
	assert.match(w, /again from DATE 2099-01-01\. Yours are kept: 3 of 5 left/);
	assert.doesNotMatch(load({ offer: { status: 'no_credit', limit: 5, left: 3, credit_resets_at: '' } }).window(), /again from/);
});

test('used all and no credit: a later date would be a false promise', () => {
	const w = load({ offer: { status: 'no_credit', limit: 5, left: 0, credit_resets_at: '2099-01-01T00:00:00+00:00' } }).window();
	assert.match(w, /You have used all 5 models/);
	assert.doesNotMatch(w, /again from/);
});

test('a running job is asked about again; its end is told and the library reloads', async () => {
	const p = load({ job: JOB, answer: { offer: OPEN, job: JOB } });
	assert.equal(p.button(), 'Make with Claude working…');
	assert.match(p.window(), /Claude is building “Mug”/);
	await tick();
	assert.equal(p.timers.length, 1);

	const ready = load({ job: JOB, answer: { offer: OPEN, job: { status: 'ready', name: 'Mug', photo_url: '', text: '', model: { id: 7, name: 'Mug', files: { glb: { url: '#g' } } } } } });
	await tick();
	assert.deepEqual(ready.notes, [['“Mug” is ready in the 3D Library.', undefined]]);
	assert.ok(ready.actions.some((a) => a[0] === 'atlasAr.library.refresh' && a[1] && a[1].reload));
	assert.match(ready.window(), /“Mug” is in your 3D Library/);
	assert.equal(ready.timers.length, 0);

	const failed = load({ job: JOB, answer: { offer: OPEN, job: { status: 'failed', name: 'Mug', photo_url: '', text: 'Try another photo.' } } });
	await tick();
	assert.deepEqual(failed.notes, [['“Mug” could not be made. It does not count.', 'error']]);
	assert.match(failed.window(), /This does not count: you still have 4 of 5 left\. Try another photo\./);
});

test('a result seen in an earlier visit is not announced again', async () => {
	const job = { status: 'failed', name: 'Mug', photo_url: '', text: 'x' };
	const p = load({ job, answer: { offer: OPEN, job } });
	await tick();
	assert.equal(p.notes.length, 0);
});

test('an offer that opens again is noticed on the next visit', async () => {
	const p = load({ offer: { status: 'closed', limit: 5, left: 0 }, answer: { offer: OPEN, job: null } });
	assert.equal(p.button(), null);
	await tick();
	assert.equal(p.button(), 'Make with Claude 4 of 5 left');
	assert.ok(p.actions.some((a) => a[0] === 'atlasAr.library.refresh'), 'the row is drawn again');
});

test('when the service does not answer, the count on the screen stays', async () => {
	const p = load({ answer: { offer: { status: 'unknown', limit: 5, left: 0 }, job: null } });
	await tick();
	assert.equal(p.button(), 'Make with Claude 4 of 5 left');
});
