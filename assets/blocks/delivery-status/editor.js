/**
 * Editor side of the Delivery status block. Plain JavaScript on the wp.* globals, no build step.
 * It shows a fixed note, because what customers see depends on their order.
 */
(function (wp) {
	'use strict';

	var el = wp.element.createElement;
	var __ = wp.i18n.__;

	wp.blocks.registerBlockType('cetech-de/delivery-status', {
		edit: function () {
			return el('div', wp.blockEditor.useBlockProps(),
				el(wp.components.Placeholder, {
					icon: 'location-alt',
					label: __('Delivery status', 'cetech-woocommerce-delivery-engine'),
					instructions: __('Customers look up their delivery here with their order number and email address or phone number. Choose this page as the delivery status page in the Delivery Engine settings.', 'cetech-woocommerce-delivery-engine')
				})
			);
		},
		save: function () {
			return null;
		}
	});
})(window.wp);
