/**
 * The text field for the WhatsApp order confirmation in WooCommerce's Checkout block. It sits in the
 * payment step, the last one before the Place order button, and is sent along with the order.
 */
(function () {
	'use strict';

	var blocks = (window.wc && window.wc.blocksCheckout) || {};
	var element = (window.wp && window.wp.element) || {};
	var config = window.cetechDeWhatsAppCheckout;

	if (typeof blocks.registerCheckoutBlock !== 'function' || !element.createElement || !config) {
		return;
	}

	var h = element.createElement;

	function WhatsAppNote(props) {
		var state = element.useState('');
		var extension = props.checkoutExtensionData;

		function change(event) {
			state[1](event.target.value);
			if (extension && typeof extension.setExtensionData === 'function') {
				extension.setExtensionData(config.namespace, 'note', event.target.value);
			}
		}

		return h(
			'div',
			{ className: 'cetech-de-whatsapp-checkout' },
			h('p', { className: 'cetech-de-whatsapp-checkout__title' }, config.title),
			h('p', { id: 'cetech-de-whatsapp-checkout-help' }, config.help),
			h('label', { htmlFor: 'cetech_de_whatsapp_note' }, config.label),
			h('textarea', {
				id: 'cetech_de_whatsapp_note',
				rows: 2,
				dir: 'auto',
				maxLength: config.maxLength,
				value: state[0],
				onChange: change,
				'aria-describedby': 'cetech-de-whatsapp-checkout-help'
			})
		);
	}

	blocks.registerCheckoutBlock({
		metadata: {
			name: 'cetech-de/whatsapp-order-note',
			parent: ['woocommerce/checkout-payment-block']
		},
		component: WhatsAppNote,
		force: true
	});
})();
