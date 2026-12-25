/**
 * The order confirmation that a customer sends on WhatsApp.
 *
 * On the order page: keeps the link in step with the text field. Without this script the link still
 * holds the message and the note saved with the order.
 * On the Classic checkout: WooCommerce draws the part around the Place order button again after each
 * change of address or delivery, which empties the field. This puts the text back.
 */
(function () {
	'use strict';

	document.querySelectorAll('[data-cetech-de-whatsapp]').forEach(function (panel) {
		var message = panel.querySelector('[data-message]').getAttribute('data-message');
		var field = panel.querySelector('textarea');
		var link = panel.querySelector('a.cetech-de-whatsapp__button');

		function update() {
			var note = field.value.trim();
			link.href = 'https://wa.me/' + panel.getAttribute('data-number') + '?text=' + encodeURIComponent(note ? message + '\n\n' + note : message);
		}

		field.addEventListener('input', update);
		// A browser may put back an earlier text when the customer returns to the page.
		window.addEventListener('pageshow', update);
		update();
	});

	var FIELD = 'cetech_de_whatsapp_note';
	var typed = null;

	document.addEventListener('input', function (event) {
		if (event.target && event.target.id === FIELD) {
			typed = event.target.value;
		}
	});

	if (window.jQuery) {
		var hadFocus = false;
		window.jQuery(document.body).on('update_checkout', function () {
			hadFocus = !!document.activeElement && document.activeElement.id === FIELD;
		}).on('updated_checkout', function () {
			var field = document.getElementById(FIELD);
			if (!field || typed === null || field.value === typed) {
				return;
			}
			field.value = typed;
			if (hadFocus) {
				field.focus();
			}
		});
	}
})();
