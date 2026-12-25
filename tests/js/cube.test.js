/**
 * AR-208: admin/js/atlas-ar-cube.js, the moving logo: rests as the normal logo, cleans up after
 * itself, and stays still when asked. A small stand-in for the page, with a clock the test turns.
 */
const { test } = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../admin/js/atlas-ar-cube.js'), 'utf8');
const STILL_TOP = 'M23.00 10.50L16.00 14.50L9.00 10.50L16.00 6.50z';

class Node {
	constructor(tag) { this.tag = tag; this.attrs = {}; this.children = []; this.on = {}; }
	setAttribute(k, v) { this.attrs[k] = String(v); }
	appendChild(n) { n.parentNode = this; this.children.push(n); }
	removeChild(n) { this.children = this.children.filter((c) => c !== n); n.parentNode = null; }
	addEventListener(type, fn) { this.on[type] = fn; }
	get style() { return this.css || (this.css = { set: {}, setProperty(k, v) { this.set[k] = v; }, removeProperty(k) { delete this.set[k]; } }); }
}

function page({ color = '#a7aaad', ownPage = false, lessMotion = false } = {}) {
	const p = { frames: [], timers: [] };
	p.icon = Object.assign(new Node('div'), { offsetWidth: 36, isConnected: true, classList: { contains: (c) => c === 'wp-menu-image' } });
	p.box = Object.assign(new Node('span'), { offsetWidth: 32, isConnected: true, classList: { contains: () => false } });
	p.item = Object.assign(new Node('li'), { querySelector: () => p.icon, classList: { contains: (c) => ownPage && c === 'current' } });
	p.color = color;
	const window = {
		atob, matchMedia: () => ({ matches: lessMotion }),
		requestAnimationFrame: (fn) => p.frames.push(fn),
		setTimeout: (fn) => p.timers.push(fn),
		getComputedStyle: () => ({ backgroundImage: p.color ? `url("data:image/svg+xml;base64,${btoa(`<svg><path fill="${p.color}"/></svg>`)}")` : 'none' })
	};
	vm.runInNewContext(source, { window, Math, document: { readyState: 'complete', getElementById: () => p.item, createElementNS: (ns, tag) => new Node(tag) } });
	p.at = (ms) => p.frames.splice(0).forEach((fn) => fn(1000 + ms));
	p.cube = window.AtlasARCube;
	return p;
}

test('the first and the last moment are the still logo', () => {
	const { cube } = page();
	for (const small of [true, false]) for (const t of [0, 2.2]) {
		const s = cube.shape(t, small);
		assert.strictEqual(s.top, STILL_TOP);
		assert.deepStrictEqual(Array.from(s.sides, (x) => Math.round(x.light)), [0, 1]);
		assert.strictEqual(s.wave, null);
	}
	assert.notStrictEqual(cube.shape(0.7).top, STILL_TOP);
});

test('the lifted cube stays inside its box', () => {
	const { cube } = page();
	for (const [small, highest] of [[false, 0], [true, 4.8]]) for (let t = 0; t <= 2.2; t += 0.02) {
		const ys = cube.shape(t, small).top.match(/ [\d.]+/g).map(Number);
		assert.ok(Math.min(...ys) >= highest, `${small} ${t.toFixed(2)}: ${Math.min(...ys)}`);
	}
});

test('on mouse-over the menu icon moves in the colour WordPress painted, then is left as it was', () => {
	const p = page();
	assert.strictEqual(p.timers.length, 0, 'another WordPress page: nothing moves by itself');
	p.item.on.mouseenter();
	p.item.on.mouseenter();
	assert.strictEqual(p.icon.children.length, 1, 'one movement at a time');
	p.at(0);
	p.color = '#72aee6'; // WordPress repaints it for the mouse-over
	p.at(600);
	const paths = p.icon.children[0].children;
	assert.ok(paths.every((n) => n.attrs.fill === '#72aee6'));
	assert.strictEqual(p.icon.style.set['background-size'], '0 0');
	p.at(2300);
	assert.strictEqual(p.icon.children.length, 0);
	assert.deepStrictEqual(p.icon.style.set, {});
	assert.strictEqual(p.frames.length, 0);
	p.item.on.mouseenter();
	assert.strictEqual(p.icon.children.length, 1, 'it can move again');
});

test('on an AtlasAR page it moves once by itself; each place only once', () => {
	const p = page({ ownPage: true });
	assert.strictEqual(p.timers.length, 1);
	p.cube.playOnce(p.box, 'logo');
	p.cube.playOnce(p.box, 'logo');
	assert.strictEqual(p.timers.length, 2);
	p.timers.forEach((fn) => fn());
	assert.strictEqual(p.box.children.length, 1);
	p.at(0);
	p.at(5000);
	assert.strictEqual(p.box.children.length, 0);
});

test('it never moves for people who asked for less motion, or when the icon is not ours', () => {
	for (const p of [page({ lessMotion: true }), page({ color: '' })]) {
		p.item.on.mouseenter();
		assert.strictEqual(p.icon.children.length, 0);
	}
});
