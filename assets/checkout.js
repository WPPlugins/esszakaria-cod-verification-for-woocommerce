/* Esszakaria COD Verification: capture checkout contact for abandoned cart recovery. */
(function () {
	'use strict';
	if (typeof codwcData === 'undefined') {
		return;
	}
	var timer = null;
	function fieldValue(selectors) {
		for (var i = 0; i < selectors.length; i++) {
			var el = document.querySelector(selectors[i]);
			if (el && el.value) {
				return el.value.trim();
			}
		}
		return '';
	}
	function capture() {
		var email = fieldValue(['#billing_email', 'input[name="billing_email"]', 'input[type="email"]']);
		var phone = fieldValue(['#billing_phone', 'input[name="billing_phone"]', 'input[type="tel"]']);
		if (!email && !phone) {
			return;
		}
		var body = new URLSearchParams();
		body.append('action', 'codwc_capture_cart');
		body.append('nonce', codwcData.nonce);
		body.append('email', email);
		body.append('phone', phone);
		fetch(codwcData.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		}).catch(function () { /* Silent: recovery capture must never break checkout. */ });
	}
	function schedule() {
		clearTimeout(timer);
		timer = setTimeout(capture, 1200);
	}
	document.addEventListener('change', function (event) {
		if (event.target && /billing_(email|phone)/.test(event.target.id + ' ' + event.target.name)) {
			schedule();
		}
	});
	document.addEventListener('blur', function (event) {
		if (event.target && /billing_(email|phone)/.test(event.target.id + ' ' + event.target.name)) {
			schedule();
		}
	}, true);
})();
