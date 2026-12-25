/**
 * AR-208: the AtlasAR cube moves: it lifts, turns half a round, lands, sends one ripple and rests
 * (2.2 seconds). Used by the WordPress menu icon and the logo in the dashboard and the wizard.
 *
 * The still logo is always the normal one (the menu icon WordPress paints, atlasar-logo.svg in the
 * boxes). The moving drawing lies over it only while it moves, so without this script, or when
 * something here fails, nothing is missing.
 *
 * When: once when an AtlasAR page opens and on mouse-over; on other WordPress pages only the menu
 * icon, on mouse-over. Never when the user asked for less motion.
 *
 * window.AtlasARCube: { play( element ), playOnce( element, name ), shape( seconds, small ) }
 */
(function () {
	'use strict';
	var SECONDS = 2.2, WAIT = 500;
	var SVG = 'http://www.w3.org/2000/svg';
	var RIGHT = [47, 191, 150], LEFT = [98, 226, 191]; // the two side colours of atlasar-logo.svg
	var FLOOR = 'M4.7 23.6a11.3 4 0 0 0 22.6 0h-1.7a9.6 2.4 0 0 1-19.2 0z'; // the menu icon's ring
	var played = {};

	function clamp(x) { return Math.max(0, Math.min(1, x)); }
	function ease(x) { x = clamp(x); return x * x * (3 - 2 * x); }

	/**
	 * The drawing at one moment. shape(0) and shape(2.2) are the still logo.
	 * small: the menu icon, which lifts less because it has no room above it.
	 * light: 0 = the logo's right side, 1 = its left side.
	 */
	function shape(t, small) {
		var up = (small ? 1.6 : 3) * (ease(t / 0.45) - ease((t - 1.1) / 0.35));
		var turn = 180 * ease((t - 0.1) / 1.25) % 90; // a quarter turn looks the same again
		var wave = clamp((t - 1.4) / 0.8);
		function corner(deg) {
			var a = deg * Math.PI / 180;
			return [16 + 7 * Math.cos(a), 10.5 - up + 4 * Math.sin(a)];
		}
		function xy(p, down) { return p[0].toFixed(2) + ' ' + (p[1] + (down || 0)).toFixed(2); }
		function side(from) {
			var p = corner(from), q = corner(from + 90);
			return {
				d: 'M' + xy(p) + 'L' + xy(q) + 'L' + xy(q, 8.2) + 'L' + xy(p, 8.2) + 'z',
				light: clamp((1 - Math.cos((from + 45) * Math.PI / 180) / Math.SQRT1_2) / 2)
			};
		}
		return {
			sides: [side(turn), side(turn < 45 ? turn + 90 : turn - 90)],
			top: 'M' + [0, 90, 180, 270].map(function (d) { return xy(corner(turn + d)); }).join('L') + 'z',
			ring: { rx: 10.5 - up * 0.5, ry: 3.2 - up * 0.152 },
			wave: wave > 0 && wave < 1 ? { rx: 10.5 + wave * 4, ry: 3.2 + wave * 1.22, width: 1.2 * (1 - wave), opacity: 0.7 * (1 - wave) } : null
		};
	}

	function add(parent, tag, attrs) {
		var node = document.createElementNS(SVG, tag);
		set(node, attrs);
		parent.appendChild(node);
		return node;
	}
	function set(node, attrs) {
		Object.keys(attrs).forEach(function (k) { node.setAttribute(k, attrs[k]); });
	}

	/** The colour WordPress painted the menu icon in right now (it changes on mouse-over), or ''. */
	function paint(icon) {
		var found = /base64,([A-Za-z0-9+/=]+)/.exec(window.getComputedStyle(icon).backgroundImage || '');
		if (!found) return '';
		try {
			return (/fill="(#[0-9a-f]{3,8})"/i.exec(window.atob(found[1])) || ['', ''])[1];
		} catch (e) {
			return '';
		}
	}

	/** Puts the moving drawing over the element; returns what draws one moment. */
	function overlay(el, small) {
		var svg = add(el, 'svg', { viewBox: small ? '4 5 24 24' : '0 0 32 32', 'aria-hidden': 'true', focusable: 'false' });
		svg.style.cssText = 'position:absolute;top:0;right:0;bottom:0;left:0;margin:auto;overflow:visible;pointer-events:none;' + (small ? 'width:20px;height:20px' : 'width:100%;height:100%');
		var line = { cx: 16, cy: 23.6, fill: 'none', stroke: '#7ff0cf' };
		var floor, ring, wave;
		if (small) {
			floor = add(svg, 'path', { d: FLOOR, 'fill-opacity': 0.75 });
		} else {
			add(svg, 'rect', { width: 32, height: 32, rx: 7, fill: '#0e6b5c' });
			ring = add(svg, 'ellipse', Object.assign({ 'stroke-width': 1.6, 'stroke-opacity': 0.7 }, line));
			wave = add(svg, 'ellipse', line);
		}
		var sides = [add(svg, 'path', {}), add(svg, 'path', {})];
		var top = add(svg, 'path', { fill: '#c8f8e8' });
		return {
			remove: function () { if (svg.parentNode) svg.parentNode.removeChild(svg); },
			draw: function (t) {
				var now = shape(t, small), color = small ? paint(el) : '';
				sides.forEach(function (node, i) {
					var s = now.sides[i];
					set(node, small ? { d: s.d, fill: color, 'fill-opacity': 0.4 + 0.3 * s.light } : {
						d: s.d,
						fill: 'rgb(' + RIGHT.map(function (c, n) { return Math.round(c + (LEFT[n] - c) * s.light); }).join(',') + ')'
					});
				});
				top.setAttribute('d', now.top);
				if (small) {
					top.setAttribute('fill', color);
					floor.setAttribute('fill', color);
					return;
				}
				set(ring, now.ring);
				set(wave, now.wave ? { rx: now.wave.rx, ry: now.wave.ry, 'stroke-width': now.wave.width, 'stroke-opacity': now.wave.opacity } : { 'stroke-opacity': 0 });
			}
		};
	}

	/** Moves the logo in this element once; does nothing while it still moves. */
	function play(el) {
		if (!el || el.atlasArMoving || !el.offsetWidth) return;
		if (!window.requestAnimationFrame || !window.matchMedia || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
		var small = el.classList.contains('wp-menu-image');
		if (small && !paint(el)) return; // another plugin changed the icon: leave it alone
		var cube = overlay(el, small), start = 0;
		el.atlasArMoving = true;
		window.requestAnimationFrame(function step(now) {
			start = start || now;
			var t = (now - start) / 1000;
			if (t >= SECONDS || !el.isConnected) {
				cube.remove();
				el.style.removeProperty('background-size');
				el.style.removeProperty('position');
				el.atlasArMoving = false;
				return;
			}
			// Every frame: WordPress replaces the menu icon's whole style when it repaints it.
			el.style.setProperty('background-size', '0 0', 'important');
			el.style.setProperty('position', 'relative');
			cube.draw(t);
			window.requestAnimationFrame(step);
		});
	}

	/** The movement when a page opens: once for each place, also when the screen draws it again. */
	function playOnce(el, name) {
		if (played[name]) return;
		played[name] = true;
		window.setTimeout(function () { play(el); }, WAIT);
	}

	function menu() {
		var item = document.getElementById('toplevel_page_ar-vr-3d-model-try-on');
		var icon = item && item.querySelector('.wp-menu-image.svg');
		if (!icon) return;
		item.addEventListener('mouseenter', function () { play(icon); });
		if (item.classList.contains('current') || item.classList.contains('wp-has-current-submenu')) playOnce(icon, 'menu');
	}

	window.AtlasARCube = { play: play, playOnce: playOnce, shape: shape };
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', menu); else menu();
})();
