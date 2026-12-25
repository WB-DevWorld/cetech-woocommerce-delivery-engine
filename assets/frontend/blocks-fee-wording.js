/**
 * Replaces WooCommerce's "Free" in the Blocks cart and checkout while a delivery fee is still to be agreed.
 */
(function () {
	'use strict';

	var config = window.cetechDeFeeWording;

	if (!config || !window.wp || !window.wp.hooks || !window.wp.data) {
		return;
	}

	function isLater(rate) {
		return (rate.meta_data || []).some(function (meta) {
			return meta.key === config.metaKey;
		});
	}

	function wording() {
		var store = window.wp.data.select('wc/store/cart');
		var data = store && typeof store.getCartData === 'function' ? store.getCartData() : null;
		var rates = [];

		((data && data.shippingRates) || []).forEach(function (group) {
			rates = rates.concat(group.shipping_rates || []);
		});

		if (!rates.some(isLater)) {
			return null;
		}

		// A pickup in the same cart really is free. One word has to be true for both.
		return rates.some(function (rate) {
			return !isLater(rate) && Number(rate.price) === 0;
		}) ? config.mixed : config.later;
	}

	window.wp.hooks.addFilter('i18n.gettext_woocommerce', 'cetech-de/fee-after-order', function (translation, text) {
		return (text === 'Free' && wording()) || translation;
	});
}());
