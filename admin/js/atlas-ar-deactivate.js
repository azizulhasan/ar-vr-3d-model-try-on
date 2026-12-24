/**
 * AR-204: opens the deactivation form (AR_TRY_ON_Deactivation::render) from AtlasAR's "Deactivate"
 * link on the Plugins page. The browser's own <dialog> keeps the focus inside and closes on Escape.
 * Only "Send and deactivate" makes a request; every way out that deactivates follows the link.
 */
(function () {
	'use strict';

	var dialog = document.getElementById('atlas-ar-deactivate');
	// An old browser without <dialog>: the link simply deactivates the plugin.
	if (!dialog || typeof dialog.showModal !== 'function') return;

	var form = dialog.querySelector('form');
	var send = dialog.querySelector('[data-do="send"]');
	var link = null;

	function chosen() {
		var radio = form.querySelector('input[name="reason"]:checked');
		return radio ? radio.value : '';
	}

	/** Shows the chosen reason's question and says what "Send" would send. */
	function refresh() {
		var reason = chosen();
		var state = !reason ? 'none' : (form.elements.contact.checked ? 'contact' : 'answer');
		dialog.querySelectorAll('[data-for]').forEach(function (el) { el.hidden = el.dataset.for !== reason; });
		dialog.querySelectorAll('[data-sent]').forEach(function (el) { el.hidden = el.dataset.sent !== state; });
		send.disabled = !reason;
	}

	function leave() {
		window.location.href = link.href;
	}

	function submit() {
		var data = new URLSearchParams(new FormData(form));
		var note = dialog.querySelector('[data-for="' + chosen() + '"] textarea');
		if (note) data.set('note', note.value);
		dialog.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
		// Deactivating never waits long for, or fails because of, the answer.
		var wait = new Promise(function (resolve) { setTimeout(resolve, 5000); });
		var request = fetch(dialog.dataset.url, { method: 'POST', credentials: 'same-origin', body: data }).catch(function () {});
		Promise.race([request, wait]).then(leave);
	}

	document.addEventListener('click', function (e) {
		var a = e.target.closest('tr[data-plugin] .deactivate a');
		if (!a || a.closest('tr').dataset.plugin !== dialog.dataset.plugin) return;
		// Ctrl/Cmd-click and the like keep their meaning.
		if (e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
		e.preventDefault();
		link = a;
		form.reset();
		refresh();
		dialog.showModal();
	});

	form.addEventListener('change', refresh);
	// Enter in the form must not close the dialog as if something had happened.
	form.addEventListener('submit', function (e) { e.preventDefault(); });
	dialog.addEventListener('click', function (e) {
		var button = e.target.closest('[data-do]');
		if (!button) return;
		if (button.dataset.do === 'cancel') dialog.close();
		if (button.dataset.do === 'skip') leave();
		if (button.dataset.do === 'send') submit();
	});
})();
