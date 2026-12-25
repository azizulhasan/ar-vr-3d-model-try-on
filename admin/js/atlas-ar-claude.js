/**
 * "Make with Claude" in the 3D Library: one product photo → a 3D model built by Claude (Anthropic),
 * through AtlasAR Cloud, at the product's real size.
 *
 * Added with the atlasAr.library.actions filter, like the other ways to add models. The server
 * (ar_try_on/v1/library/claude) knows the offer and keeps the one running job, so this file only
 * shows them: closing the window, or the page, does not stop a model that is being made.
 */
(function (wp, config) {
	'use strict';
	var cfg = config && config.claude;
	if (!wp || !wp.hooks || !wp.element || !wp.components || !wp.apiFetch || !cfg) return;

	var el = wp.element.createElement, Fragment = wp.element.Fragment, useState = wp.element.useState, useEffect = wp.element.useEffect, useRef = wp.element.useRef;
	var C = wp.components, __ = wp.i18n.__, _n = wp.i18n._n, sprintf = wp.i18n.sprintf;
	var PATH = '/ar_try_on/v1/library/claude', POLL_MS = 5000, RETRY_MS = 15000;
	var TYPES = ['image/jpeg', 'image/png', 'image/webp'];
	var BIG = { variant: 'primary', __next40pxDefaultSize: true }, SECOND = { variant: 'secondary', __next40pxDefaultSize: true }, THIRD = { variant: 'tertiary', __next40pxDefaultSize: true };

	/* ------------------------------------------------------------------ state */

	/* Kept outside the window, so closing it does not lose the running job. photo: an uploaded photo's own address. */
	var state = { offer: cfg.offer, job: cfg.job, photo: '' };
	var listeners = [], timer = 0, windowOpen = false;

	function set(patch) {
		var before = shown();
		state = Object.assign({}, state, patch);
		listeners.slice().forEach(function (fn) { fn(state); });
		if (before !== shown()) wp.hooks.doAction('atlasAr.library.refresh'); // the button comes or goes
	}
	function useStore() {
		var _s = useState(state), setS = _s[1];
		useEffect(function () {
			listeners.push(setS); setS(state);
			return function () { listeners = listeners.filter(function (fn) { return fn !== setS; }); };
		}, []);
		return _s[0];
	}
	/** Is there anything to offer? Not when the offer has ended or is not known; a running or finished job always shows. */
	function shown() { return !!state.job || ['open', 'no_credit', 'connect', 'pending'].indexOf(state.offer.status) >= 0; }
	function counted(o) { return o.status === 'open' || o.status === 'no_credit'; }

	function take(r) {
		// The service did not answer: keep what is on the screen.
		set({ offer: r.offer.status === 'unknown' && state.offer.status !== 'unknown' ? state.offer : r.offer, job: r.job });
	}

	/** Ask how it stands; while a model is being made, ask again until it is done. */
	function check(fresh) {
		clearTimeout(timer);
		var was = state.job && state.job.status;
		return wp.apiFetch({ path: PATH + (fresh ? '?fresh=1' : '') }).then(function (r) {
			take(r);
			if (r.job && r.job.status === 'working') { timer = setTimeout(check, POLL_MS); return; }
			if (was === 'working' && r.job) finished(r.job);
		}, function () {
			if (was === 'working') timer = setTimeout(check, RETRY_MS); // a lost connection
		});
	}
	function finished(job) {
		if (job.status === 'ready') wp.hooks.doAction('atlasAr.library.refresh', { reload: true });
		var shell = window.AtlasARAdminUI && window.AtlasARAdminUI.shell;
		if (windowOpen || !shell || !shell.notify) return;
		if (job.status === 'ready') shell.notify(sprintf(__('“%s” is ready in the 3D Library.', 'ar-vr-3d-model-try-on'), job.name));
		else if (job.status === 'failed') shell.notify(sprintf(__('“%s” could not be made. It does not count.', 'ar-vr-3d-model-try-on'), job.name), { type: 'error' });
		else shell.notify(sprintf(__('“%s” is made, but could not be saved yet. Open “Make with Claude”.', 'ar-vr-3d-model-try-on'), job.name), { type: 'error' });
	}
	/** The result was seen: the next one starts with an empty form. */
	function dismiss() {
		set({ job: null, photo: '' });
		wp.apiFetch({ path: PATH, method: 'DELETE' }).then(null, function () {}); // shown once more next time, nothing is lost
	}

	/* ------------------------------------------------------------------ words */

	function message(e) { return (e && e.message) || __('Something went wrong. Please try again.', 'ar-vr-3d-model-try-on'); }
	/* translators: 1: models left, 2: models in total */
	function left(o) { return sprintf(__('%1$d of %2$d left', 'ar-vr-3d-model-try-on'), o.left, o.limit); }
	function out(href, text) {
		return el('a', { href: href, target: '_blank', rel: 'noopener noreferrer' }, text, el('span', { 'aria-hidden': 'true' }, ' ↗'),
			el('span', { className: 'screen-reader-text' }, ' ' + __('(opens in a new tab)', 'ar-vr-3d-model-try-on')));
	}
	/** The day making can start again; with the time when that is within a day. */
	function when(iso) {
		var d = wp.date, f = d && d.getSettings ? d.getSettings().formats : null;
		if (!iso || !f) return '';
		return d.dateI18n(new Date(iso) - Date.now() < 86400000 ? f.datetime : f.date, iso);
	}

	/** The button's words follow the count and the running job. */
	function Label() {
		var s = useStore();
		var note = s.job && s.job.status === 'working' ? __('working…', 'ar-vr-3d-model-try-on')
			: counted(s.offer) ? left(s.offer) : shown() && !s.job ? __('free', 'ar-vr-3d-model-try-on') : '';
		return el(Fragment, null, __('Make with Claude', 'ar-vr-3d-model-try-on'), note ? ' ' : '', note ? el('span', { className: 'atlas-ar-claude-count' }, note) : null);
	}

	/* ------------------------------------------------------------------ pages */

	/** What it is, who it is for, what counts, when it ends, where the photo goes. */
	function Facts(props) {
		var rows = [
			[__('What it is', 'ar-vr-3d-model-try-on'), __('Claude, the AI made by Anthropic, looks at your photo and builds a 3D model at the product’s real size.', 'ar-vr-3d-model-try-on')],
			[__('Who it is for', 'ar-vr-3d-model-try-on'), sprintf(_n('Every AtlasAR user, Free or Pro: up to %d model in total, not per month, while the credit lasts.', 'Every AtlasAR user, Free or Pro: up to %d models in total, not per month, while the credit lasts.', props.offer.limit, 'ar-vr-3d-model-try-on'), props.offer.limit)],
			[__('What to use it for', 'ar-vr-3d-model-try-on'), __('Products with a shape, such as a mug, a lamp or a stool. For posters and rugs, “3D model from a photo” has no limit.', 'ar-vr-3d-model-try-on')],
			[__('What counts', 'ar-vr-3d-model-try-on'), __('A finished model counts, even if you do not use it. A failed one does not.', 'ar-vr-3d-model-try-on')],
			[__('When it ends', 'ar-vr-3d-model-try-on'), __('There is no fixed end date. It runs only while its credit lasts, and it may be changed or stopped.', 'ar-vr-3d-model-try-on')],
			[__('Your photo', 'ar-vr-3d-model-try-on'), __('It goes to AtlasAR Cloud and Anthropic only when you click the button. Anthropic may keep it for up to 30 days.', 'ar-vr-3d-model-try-on')]
		];
		return el('dl', { className: 'atlas-ar-claude-facts' }, rows.map(function (r) { return el('div', { key: r[0] }, el('dt', null, r[0]), el('dd', null, r[1])); }));
	}

	function Form(props) {
		var o = props.offer;
		var _p = useState(null), photo = _p[0], setPhoto = _p[1]; // { url, id } from the Media Library or { url, file }
		var _name = useState(''), name = _name[0], setName = _name[1];
		var _h = useState(''), height = _h[0], setHeight = _h[1];
		var _ok = useState(false), agreed = _ok[0], setAgreed = _ok[1];
		var _b = useState(false), busy = _b[0], setBusy = _b[1];
		var _e = useState(''), err = _e[0], setErr = _e[1];
		var input = useRef(null), alive = useRef(true);
		useEffect(function () { return function () { alive.current = false; }; }, []);
		var h = parseFloat(height), heightOk = h >= 0.5 && h <= 1000;

		function choose(next, title) { setPhoto(next); setErr(''); setAgreed(false); if (!name) setName(String(title || '').slice(0, 100)); } // another photo: agree again
		function tooBig(bytes, max) {
			if (!bytes || bytes <= max) return false;
			/* translators: %s: size in MB */
			setErr(sprintf(__('This photo is larger than %s MB. Choose a smaller one.', 'ar-vr-3d-model-try-on'), Math.floor(max / 1048576)));
			return true;
		}
		function fromLibrary() {
			var frame = wp.media({ title: __('Choose a photo of the product', 'ar-vr-3d-model-try-on'), library: { type: TYPES }, multiple: false });
			frame.on('select', function () {
				var a = frame.state().get('selection').first().toJSON();
				if (TYPES.indexOf(a.mime) < 0) { setErr(__('Choose a JPEG, PNG or WebP photo.', 'ar-vr-3d-model-try-on')); return; }
				if (tooBig(a.filesizeInBytes, cfg.maxBytes)) return;
				choose({ id: a.id, url: a.sizes && a.sizes.large ? a.sizes.large.url : a.url }, a.title);
			});
			frame.open();
		}
		function fromComputer(e) {
			var f = e.target.files[0];
			e.target.value = ''; // the same file can be chosen again
			if (!f) return;
			if (TYPES.indexOf(f.type) < 0) { setErr(__('Choose a JPEG, PNG or WebP photo.', 'ar-vr-3d-model-try-on')); return; }
			if (tooBig(f.size, cfg.maxUpload)) return;
			choose({ file: f, url: URL.createObjectURL(f) }, f.name.replace(/\.[^.]+$/, '').replace(/[-_]+/g, ' '));
		}
		function start() {
			setBusy(true); setErr('');
			var body = new FormData();
			if (photo.file) body.append('photo', photo.file, photo.file.name); else body.append('photo_id', photo.id);
			body.append('name', name.trim());
			body.append('height_cm', h);
			body.append('consent', '1');
			wp.apiFetch({ path: PATH, method: 'POST', body: body }).then(function (r) {
				set({ photo: photo.url });
				take(r);
				if (r.job && r.job.status === 'working') timer = setTimeout(check, POLL_MS);
				else if (r.job) finished(r.job);
			}, function (e) {
				if (alive.current) { setBusy(false); setErr(message(e)); }
				check(true); // closed, no credit or used up in the meantime: show that
			});
		}
		var todo = !photo ? __('Choose a photo to continue.', 'ar-vr-3d-model-try-on') : !heightOk ? __('Enter the real height, from 0.5 to 1000 cm.', 'ar-vr-3d-model-try-on') : !agreed ? __('Tick the box to continue.', 'ar-vr-3d-model-try-on') : '';

		return el('div', { className: 'atlas-ar-claude-form' },
			el('div', { className: 'atlas-ar-claude-photo' },
				photo ? el('img', { src: photo.url, alt: __('The chosen photo', 'ar-vr-3d-model-try-on') }) : el('span', { className: 'atlas-ar-free-noimg', 'aria-hidden': 'true' }, __('Photo', 'ar-vr-3d-model-try-on')),
				el('div', null,
					el('p', { className: 'description' }, __('One product, all of it in the picture, on a plain background.', 'ar-vr-3d-model-try-on')),
					el('div', { className: 'atlas-ar-claude-row' },
						wp.media ? el(C.Button, Object.assign({}, SECOND, { disabled: busy, onClick: fromLibrary }), __('Choose from the Media Library', 'ar-vr-3d-model-try-on')) : null,
						el(C.Button, Object.assign({}, THIRD, { disabled: busy, onClick: function () { input.current.click(); } }), __('Upload from your computer', 'ar-vr-3d-model-try-on')),
						el('input', { ref: input, type: 'file', accept: TYPES.join(','), hidden: true, onChange: fromComputer })))),
			el('div', { className: 'atlas-ar-claude-fields' },
				el(C.TextControl, { label: __('Real height (cm)', 'ar-vr-3d-model-try-on'), type: 'number', min: 0.5, max: 1000, step: 0.1, value: height, disabled: busy, onChange: setHeight, help: __('The model gets exactly this height in AR.', 'ar-vr-3d-model-try-on'), __nextHasNoMarginBottom: true, __next40pxDefaultSize: true }),
				el(C.TextControl, { label: __('Name in the 3D Library', 'ar-vr-3d-model-try-on'), value: name, maxLength: 100, disabled: busy, onChange: setName, __nextHasNoMarginBottom: true, __next40pxDefaultSize: true })),
			el('div', { className: 'atlas-ar-claude-consent' },
				el(C.CheckboxControl, { checked: agreed, disabled: busy, onChange: setAgreed, __nextHasNoMarginBottom: true, label: __('I may use this photo, and I agree that it is sent through AtlasAR Cloud to Anthropic (Claude), which may keep it for up to 30 days.', 'ar-vr-3d-model-try-on') }),
				out(cfg.privacyUrl, __('Anthropic’s privacy policy', 'ar-vr-3d-model-try-on'))),
			err ? el(C.Notice, { status: 'error', isDismissible: false }, err) : null,
			el('div', { className: 'atlas-ar-claude-row atlas-ar-claude-go' },
				el(C.Button, Object.assign({}, BIG, { isBusy: busy, disabled: busy || !!todo, onClick: start }), __('Make the 3D model', 'ar-vr-3d-model-try-on')),
				el('span', { className: 'atlas-ar-muted', role: 'status' }, busy ? __('Sending the photo…', 'ar-vr-3d-model-try-on') : todo
					|| (o.left === 1 ? __('This uses your last model.', 'ar-vr-3d-model-try-on') : sprintf(__('Uses 1 of the %d you have left.', 'ar-vr-3d-model-try-on'), o.left)))));
	}

	function Title(props) { return el('h2', { tabIndex: -1, ref: props.focus }, props.children); }
	function Photo(props) {
		return props.src ? el('figure', null, el('img', { src: props.src, alt: '' }), el('figcaption', null, __('Your photo', 'ar-vr-3d-model-try-on'))) : null;
	}

	function Working(props) {
		return el('div', { className: 'atlas-ar-claude-pair' + (props.photo ? '' : ' is-single') },
			el(Photo, { src: props.photo }),
			el('div', { role: 'status' },
				el(Title, { focus: props.focus }, sprintf(__('Claude is building “%s”', 'ar-vr-3d-model-try-on'), props.job.name)),
				C.ProgressBar ? el(C.ProgressBar, { className: 'atlas-ar-claude-progress' }) : el(C.Spinner, null),
				el('p', null, __('This usually takes 2 to 5 minutes.', 'ar-vr-3d-model-try-on')),
				el('p', { className: 'description' }, __('You can close this window. The model appears in your 3D Library when it is ready.', 'ar-vr-3d-model-try-on')),
				el(C.Button, Object.assign({}, SECOND, { onClick: props.onClose }), __('Close and keep working', 'ar-vr-3d-model-try-on'))));
	}

	function Ready(props) {
		var m = props.job.model, o = props.offer;
		return el(Fragment, null,
			el(Title, { focus: props.focus }, sprintf(__('“%s” is in your 3D Library', 'ar-vr-3d-model-try-on'), props.job.name)),
			el('p', null, __('Turn it around and compare it with your photo before you show it to shoppers. AI can get details wrong.', 'ar-vr-3d-model-try-on')),
			el('div', { className: 'atlas-ar-claude-compare' + (props.photo ? '' : ' is-single') },
				el(Photo, { src: props.photo }),
				el('figure', null,
					el('atlasar-viewer', { src: m.files.glb.url, alt: m.name, load: 'immediate', qr: 'false', 'ar-button': 'none', width: '100%', height: '200px', 'auto-rotate': 'true' }),
					el('figcaption', null, __('The 3D model: drag to turn it', 'ar-vr-3d-model-try-on')))),
			el('div', { className: 'atlas-ar-claude-row' },
				el(C.Button, Object.assign({}, BIG, { onClick: function () { props.onShow(m.id); } }), __('Open it in the 3D Library', 'ar-vr-3d-model-try-on')),
				o.status === 'open' && o.left > 0 ? el(C.Button, Object.assign({}, SECOND, { onClick: dismiss }), __('Make another', 'ar-vr-3d-model-try-on')) : null,
				counted(o) ? el('span', { className: 'atlas-ar-muted' }, left(o)) : null));
	}

	/** Ways that do not use this offer. "AtlasAR Pro" only says what Pro really gives; with Pro active it names Pro's own button. */
	function Others() {
		var pro = wp.hooks.applyFilters('atlasAr.proNotes', true) === false;
		return el(Fragment, null,
			el('h3', null, __('Other ways to get a 3D model', 'ar-vr-3d-model-try-on')),
			el('ul', null,
				el('li', null, __('Free 3D models: ready-made models you can download into this library.', 'ar-vr-3d-model-try-on')),
				el('li', null, __('From a phone scan: scan the product with a phone app and upload it.', 'ar-vr-3d-model-try-on')),
				pro ? el('li', null, __('Make with AI: uses your own Meshy AI or Tripo3D account and credits.', 'ar-vr-3d-model-try-on'))
					: el('li', null, __('AtlasAR Pro adds “Make with AI”, which uses your own Meshy AI or Tripo3D account and credits.', 'ar-vr-3d-model-try-on'), ' ', out(cfg.proUrl, __('See AtlasAR Pro', 'ar-vr-3d-model-try-on')))));
	}

	function Limit(props) {
		var n = props.offer.limit;
		return el(Fragment, null,
			el(Title, { focus: props.focus }, sprintf(_n('You have used your %d model', 'You have used all %d models', n, 'ar-vr-3d-model-try-on'), n)),
			el('p', null, __('They stay in your 3D Library, and you can keep using them.', 'ar-vr-3d-model-try-on')),
			el(Others));
	}
	function NoCredit(props) {
		var day = when(props.offer.credit_resets_at);
		return el(Fragment, null,
			el(Title, { focus: props.focus }, __('The free credit is used up for now', 'ar-vr-3d-model-try-on')),
			el('p', null,
				/* translators: %s: a date, e.g. 1 January 2027 */
				day ? sprintf(__('You can make models again from %s.', 'ar-vr-3d-model-try-on'), day) + ' ' : '',
				/* translators: %s: e.g. "4 of 5 left" */
				sprintf(__('Yours are kept: %s.', 'ar-vr-3d-model-try-on'), left(props.offer))),
			el(Others));
	}
	function Failed(props) {
		var o = props.offer;
		return el(Fragment, null,
			el(Title, { focus: props.focus }, sprintf(__('“%s” could not be made', 'ar-vr-3d-model-try-on'), props.job.name)),
			el('p', null, counted(o) ? sprintf(__('This does not count: you still have %s.', 'ar-vr-3d-model-try-on'), left(o)) + ' ' : '', props.job.text),
			el(C.Button, Object.assign({}, BIG, { onClick: dismiss }), __('Try again', 'ar-vr-3d-model-try-on')));
	}
	/** Made, but this site could not store it (a full disk, a lost connection): the model is still on AtlasAR Cloud. */
	function Unsaved(props) {
		var _b = useState(false), busy = _b[0], setBusy = _b[1];
		return el(Fragment, null,
			el(Title, { focus: props.focus }, sprintf(__('“%s” is made, but could not be saved on this site', 'ar-vr-3d-model-try-on'), props.job.name)),
			el('p', null, props.job.text, ' ', __('It is kept on AtlasAR Cloud, so you can try to save it again.', 'ar-vr-3d-model-try-on')),
			el('div', { className: 'atlas-ar-claude-row' },
				el(C.Button, Object.assign({}, BIG, { isBusy: busy, disabled: busy, onClick: function () {
					setBusy(true);
					check().then(function () {
						if (state.job && state.job.status === 'ready') finished(state.job); else setBusy(false);
					});
				} }), __('Save it again', 'ar-vr-3d-model-try-on')),
				el(C.Button, Object.assign({}, THIRD, { disabled: busy, onClick: dismiss }), __('Leave it and start again', 'ar-vr-3d-model-try-on'))));
	}
	function Connect(props) {
		return props.pending
			? el('div', null, el(Title, { focus: props.focus }, __('Your AtlasAR Cloud account is waiting for approval', 'ar-vr-3d-model-try-on')), el('p', null, __('You can make models as soon as it is approved.', 'ar-vr-3d-model-try-on')))
			: el('div', null, el(Title, { focus: props.focus }, __('Connect AtlasAR Cloud first', 'ar-vr-3d-model-try-on')),
				el('p', null, __('The photo travels through AtlasAR Cloud, so this site needs an account. The free plan is enough.', 'ar-vr-3d-model-try-on')),
				config.canConnect ? el(C.Button, Object.assign({}, BIG, { href: config.integrationsUrl }), __('Connect in AtlasAR › Integrations', 'ar-vr-3d-model-try-on'))
					: el('p', null, __('Ask an administrator to connect it.', 'ar-vr-3d-model-try-on')));
	}
	function Closed(props) {
		return el(Title, { focus: props.focus }, __('Making models with Claude is not available right now', 'ar-vr-3d-model-try-on'));
	}

	/* ------------------------------------------------------------------ window */

	/** Which page the window shows: the job first, then what the offer allows. */
	function viewOf(s) {
		var o = s.offer;
		if (s.job) return s.job.status;
		if (!counted(o)) return o.status === 'connect' || o.status === 'pending' ? o.status : 'closed';
		return o.left < 1 ? 'limit' : o.status === 'no_credit' ? 'no_credit' : 'form';
	}

	function Window(props) {
		var s = useStore(), o = s.offer, view = viewOf(s), focus = useRef(null), first = useRef(true);
		var photo = s.photo || (s.job && s.job.photo_url) || '';
		// A new page: the keyboard and the screen reader go to its title (the window itself does that when it opens).
		useEffect(function () { if (first.current) first.current = false; else if (focus.current) focus.current.focus(); }, [view]);
		useEffect(function () {
			windowOpen = true;
			check(true); // the count may have changed in another browser
			return function () {
				windowOpen = false;
				if (state.job && (state.job.status === 'ready' || state.job.status === 'failed')) dismiss();
			};
		}, []);

		var page = { job: s.job, offer: o, photo: photo, focus: focus, onClose: props.onClose, onShow: props.onShow };
		var body;
		if (view === 'working') body = el(Working, page);
		else if (view === 'ready') body = el(Ready, page);
		else if (view === 'failed') body = el(Failed, page);
		else if (view === 'unsaved') body = el(Unsaved, page);
		else if (view === 'limit') body = el(Limit, page);
		else if (view === 'no_credit') body = el(NoCredit, page);
		else if (view === 'closed') body = el(Closed, page);
		else body = el('div', { className: 'atlas-ar-claude' }, view === 'form' ? el(Form, page) : el(Connect, { focus: focus, pending: view === 'pending' }), el(Facts, page));

		return el(C.Modal, {
			title: __('Make a 3D model with Claude', 'ar-vr-3d-model-try-on'), onRequestClose: props.onClose, className: 'atlas-ar-picker atlas-ar-claude-modal', size: 'large',
			headerActions: view === 'form' ? el('span', { className: 'atlas-ar-claude-count' }, left(o)) : null
		}, el('div', { className: 'atlas-ar-library' }, body));
	}

	function open(api, button) {
		var node = document.createElement('div'), unmount;
		document.body.appendChild(node);
		function close() {
			unmount(); node.remove();
			if (button && button.isConnected) button.focus();
		}
		var child = el(Window, { onClose: close, onShow: function (id) { close(); api.done([id]); } });
		if (wp.element.createRoot) {
			var root = wp.element.createRoot(node);
			root.render(child);
			unmount = function () { root.unmount(); };
		} else {
			wp.element.render(child, node);
			unmount = function () { wp.element.unmountComponentAtNode(node); };
		}
	}

	wp.hooks.addFilter('atlasAr.library.actions', 'atlas-ar/claude', function (actions, ctx) {
		if ((ctx && ctx.picker) || !shown()) return actions;
		return actions.concat([{ id: 'claude', label: el(Label), open: open }]);
	}, 15);

	// The page starts with what the site remembers; this brings it up to date without holding up the page.
	check();
})(window.wp, window.atlasArLibrary);
