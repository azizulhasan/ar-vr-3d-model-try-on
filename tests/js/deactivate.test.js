/**
 * AR-204: admin/js/atlas-ar-deactivate.js makes a request only for "Send and deactivate".
 * A small stand-in for the page: just the parts the script uses.
 */
const { test } = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../admin/js/atlas-ar-deactivate.js'), 'utf8');
const PLUGIN = 'ar-vr-3d-model-try-on/ar-vr-3d-model-try-on.php';

function page({ dialogSupport = true, fetchImpl } = {}) {
	const p = { requests: [], reason: '', open: 0, closed: 0, on: {} };
	const contact = { checked: false };
	const buttons = ['send', 'skip', 'cancel'].map((name) => ({ dataset: { do: name }, disabled: false }));
	const more = [{ dataset: { for: 'other' }, hidden: true }];
	const sent = ['none', 'answer', 'contact'].map((s) => ({ dataset: { sent: s }, hidden: false }));
	const form = {
		elements: { contact },
		querySelector: () => (p.reason ? { value: p.reason } : null),
		reset() { p.reason = ''; contact.checked = false; },
		addEventListener(type, fn) { p.on['form:' + type] = fn; }
	};
	const dialog = {
		dataset: { plugin: PLUGIN, url: '/wp-admin/admin-ajax.php' },
		querySelector: (s) => (s === 'form' ? form : s === '[data-do="send"]' ? buttons[0] : { value: 'my note' }),
		querySelectorAll: (s) => (s === '[data-for]' ? more : s === '[data-sent]' ? sent : buttons),
		addEventListener(type, fn) { p.on['dialog:' + type] = fn; },
		close() { p.closed++; }
	};
	if (dialogSupport) dialog.showModal = () => { p.open++; };
	const window = { location: { href: 'plugins.php' } };
	vm.runInNewContext(source, {
		window, setTimeout: () => 0, Promise, URLSearchParams,
		FormData: function () { return [['reason', p.reason]].concat(contact.checked ? [['contact', '1']] : []); },
		fetch: (url, o) => { p.requests.push({ url, body: o.body }); return fetchImpl ? fetchImpl() : Promise.resolve(); },
		document: { getElementById: () => dialog, addEventListener(type, fn) { p.on['doc:' + type] = fn; } }
	});
	Object.assign(p, {
		window, contact, send: buttons[0],
		state: () => sent.find((s) => !s.hidden).dataset.sent,
		change: () => p.on['form:change'](),
		press: (name) => p.on['dialog:click']({ target: { closest: () => buttons.find((b) => b.dataset.do === name) } }),
		deactivate(plugin = PLUGIN, keys = {}) {
			const row = { dataset: { plugin } };
			const link = { href: 'plugins.php?action=deactivate&plugin=' + plugin, closest: () => row };
			const e = Object.assign({ target: { closest: () => link }, prevented: false, preventDefault() { this.prevented = true; } }, keys);
			p.on['doc:click'](e);
			return e;
		}
	});
	return p;
}
const settle = () => new Promise((r) => setImmediate(r));

test('skip deactivates and cancel stays; neither makes a request', async () => {
	const p = page();
	assert.ok(p.deactivate().prevented);
	assert.equal(p.open, 1);
	p.reason = 'other'; p.contact.checked = true; p.change();
	p.press('cancel');
	assert.equal(p.closed, 1);
	assert.equal(p.window.location.href, 'plugins.php');
	p.press('skip');
	await settle();
	assert.match(p.window.location.href, /action=deactivate/);
	assert.equal(p.requests.length, 0);
});

test('send needs a reason, says what goes, sends it once and deactivates', async () => {
	const p = page();
	p.deactivate();
	assert.equal(p.send.disabled, true);
	assert.equal(p.state(), 'none');
	p.reason = 'other'; p.change();
	assert.equal(p.send.disabled, false);
	assert.equal(p.state(), 'answer');
	p.contact.checked = true; p.change();
	assert.equal(p.state(), 'contact');
	p.press('send');
	assert.equal(p.send.disabled, true, 'no second press');
	await settle();
	assert.equal(p.requests.length, 1);
	assert.equal(p.requests[0].body.get('note'), 'my note');
	assert.match(p.window.location.href, /action=deactivate/);
});

test('a failed request never blocks deactivating', async () => {
	const p = page({ fetchImpl: () => Promise.reject(new Error('offline')) });
	p.deactivate(); p.reason = 'other'; p.change(); p.press('send');
	await settle(); await settle();
	assert.match(p.window.location.href, /action=deactivate/);
});

test('opening again starts empty and unticked', () => {
	const p = page();
	p.deactivate(); p.reason = 'other'; p.contact.checked = true; p.change(); p.press('cancel');
	p.deactivate();
	assert.equal(p.contact.checked, false);
	assert.equal(p.send.disabled, true);
});

test('other plugins, ctrl-click and browsers without dialog keep the normal link', () => {
	const p = page();
	assert.equal(p.deactivate('woocommerce/woocommerce.php').prevented, false);
	assert.equal(p.deactivate(PLUGIN, { ctrlKey: true }).prevented, false);
	assert.equal(p.open, 0);
	assert.equal(page({ dialogSupport: false }).on['doc:click'], undefined);
});
