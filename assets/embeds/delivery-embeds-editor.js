/**
 * Block editor for the Delivery Engine embeds (DE-EMBED-001).
 *
 * Plain JavaScript on the wp.* globals: no build step and no npm dependency. Every block is
 * dynamic: the editor previews the server rendering (ServerSideRender) and saves nothing but the
 * block comment with its attributes (a product id and a layout hint), never a price or a date.
 */
(function (wp) {
	'use strict';

	if (!wp || !wp.blocks || !wp.element || typeof wp.blocks.registerBlockType !== 'function') {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var blockEditor = wp.blockEditor || wp.editor || {};
	var components = wp.components || {};
	var ServerSideRender = wp.serverSideRender;
	// Every call names the text domain, because the translation template is built by reading them.
	var __ = wp.i18n && typeof wp.i18n.__ === 'function'
		? wp.i18n.__
		: function (text) { return text; };

	var LAYOUTS = ['default', 'compact'];

	function layoutOptions() {
		return [
			{ value: 'default', label: __('Default', 'cetech-woocommerce-delivery-engine') },
			{ value: 'compact', label: __('Compact', 'cetech-woocommerce-delivery-engine') }
		];
	}

	function placeholderText(name) {
		if (name === 'cetech-de/shopping-destination') {
			return __('Shows "Deliver to" with the shopper\'s location.', 'cetech-woocommerce-delivery-engine');
		}
		return __('Shows delivery for the current product, or for the product ID set in the block settings.', 'cetech-woocommerce-delivery-engine');
	}

	function inspector(name, props) {
		if (!blockEditor.InspectorControls || !components.PanelBody) {
			return null;
		}
		var attributes = props.attributes || {};
		var controls = [];
		if (name !== 'cetech-de/shopping-destination' && components.TextControl) {
			controls.push(el(components.TextControl, {
				key: 'product',
				type: 'number',
				min: 0,
				label: __('Product ID', 'cetech-woocommerce-delivery-engine'),
				help: __('Leave at 0 to use the current product.', 'cetech-woocommerce-delivery-engine'),
				value: String(attributes.productId || 0),
				onChange: function (value) {
					var id = parseInt(value, 10);
					props.setAttributes({ productId: id > 0 ? id : 0 });
				}
			}));
		}
		if (components.SelectControl) {
			controls.push(el(components.SelectControl, {
				key: 'layout',
				label: __('Layout', 'cetech-woocommerce-delivery-engine'),
				value: LAYOUTS.indexOf(attributes.layout) !== -1 ? attributes.layout : 'default',
				options: layoutOptions(),
				onChange: function (value) {
					props.setAttributes({ layout: LAYOUTS.indexOf(value) !== -1 ? value : 'default' });
				}
			}));
		}
		return el(blockEditor.InspectorControls, { key: 'inspector' },
			el(components.PanelBody, { title: __('Delivery settings', 'cetech-woocommerce-delivery-engine'), initialOpen: true }, controls)
		);
	}

	function preview(name, props) {
		var attributes = props.attributes || {};
		var empty = function () {
			return el('p', { className: 'cetech-de-embed-editor__placeholder' }, placeholderText(name));
		};
		if (!ServerSideRender) {
			return empty();
		}
		return el(ServerSideRender, {
			block: name,
			attributes: attributes,
			EmptyResponsePlaceholder: empty
		});
	}

	function edit(name) {
		return function (props) {
			var blockProps = typeof blockEditor.useBlockProps === 'function' ? blockEditor.useBlockProps() : {};
			return el(Fragment, null,
				inspector(name, props),
				el('div', blockProps, preview(name, props))
			);
		};
	}

	['cetech-de/delivery-selector', 'cetech-de/delivery-info', 'cetech-de/shopping-destination'].forEach(function (name) {
		if (typeof wp.blocks.getBlockType === 'function' && wp.blocks.getBlockType(name)) {
			return;
		}
		wp.blocks.registerBlockType(name, {
			edit: edit(name),
			save: function () {
				return null;
			}
		});
	});
})(window.wp);
