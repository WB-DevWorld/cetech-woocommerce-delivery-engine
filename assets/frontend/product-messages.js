/**
 * Product messages on pages that a page cache may have kept for hours:
 * - hides a message whose time has passed;
 * - shows the messages of the size or colour the shopper chooses.
 */
(function () {
	'use strict';

	var LONGEST_WAIT = 24 * 60 * 60 * 1000;

	function hideEnded() {
		var now = Date.now();
		var next = LONGEST_WAIT;
		document.querySelectorAll('.cetech-de-product-messages ul').forEach(function (list) {
			var shown = 0;
			list.querySelectorAll('.cetech-de-product-message').forEach(function (item) {
				var ends = parseInt(item.getAttribute('data-cetech-de-ends') || '', 10) * 1000;
				if (ends && ends <= now) {
					item.hidden = true;
				} else {
					shown += 1;
					if (ends) {
						next = Math.min(next, ends - now);
					}
				}
			});
			list.hidden = shown === 0;
		});
		return next;
	}

	function keepHiding() {
		window.setTimeout(keepHiding, Math.max(1000, hideEnded()));
	}

	function followVariations(root) {
		var byVariation;
		try {
			byVariation = JSON.parse(root.getAttribute('data-cetech-de-variations') || '');
		} catch (error) {
			return;
		}
		var list = root.querySelector('ul');
		if (!list || !byVariation) {
			return;
		}
		var ofProduct = list.innerHTML;
		var current = 0;

		function show(id) {
			id = parseInt(id, 10) || 0;
			if (id === current) {
				return;
			}
			current = id;
			list.innerHTML = Object.prototype.hasOwnProperty.call(byVariation, String(id)) ? byVariation[String(id)] : ofProduct;
			hideEnded();
		}

		// Another product's form, such as a quick view or a related product, must not change this one.
		function isOurs(form) {
			var id = form.getAttribute('data-product_id') || (form.querySelector('[name="product_id"], [name="add-to-cart"]') || {}).value;
			return !id || !root.getAttribute('data-cetech-de-product') || id === root.getAttribute('data-cetech-de-product');
		}

		if (window.jQuery) {
			window.jQuery(document)
				.on('found_variation.cetechDeMessages', '.variations_form', function (event, variation) {
					if (isOurs(this)) {
						show(variation && variation.variation_id);
					}
				})
				.on('reset_data.cetechDeMessages', '.variations_form', function () {
					if (isOurs(this)) {
						show(0);
					}
				});
		}

		// WooCommerce's "Add to Cart + Options" block sends no events. It writes the variation into a hidden field.
		document.querySelectorAll('form').forEach(function (form) {
			var input = form.querySelector('input[name="variation_id"]');
			if (input && isOurs(form)) {
				new window.MutationObserver(function () {
					show(input.value);
				}).observe(input, { attributes: true, attributeFilter: ['value'] });
				show(input.value);
			}
		});
	}

	function start() {
		document.querySelectorAll('.cetech-de-product-messages[data-cetech-de-variations]').forEach(followVariations);
		keepHiding();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start);
	} else {
		start();
	}
})();
