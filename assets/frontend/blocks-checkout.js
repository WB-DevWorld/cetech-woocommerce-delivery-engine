/**
 * Cart / Checkout Blocks presentation for CETECH Delivery Engine.
 *
 * Reads customer-safe Store API extensions and keeps Store Pickup from looking
 * like a shipment to the customer's address. Does not calculate prices.
 */
(function (window, document) {
	'use strict';

	var NAMESPACE = (window.cetechDeBlocks && window.cetechDeBlocks.namespace) || 'cetech-delivery-engine';
	var lastDomUiSignature = '';
	var applyTimer = null;
	var deepLinkApplied = false;
	var lastDeepLinkHash = '';

	function getCartData() {
		try {
			if (window.wp && window.wp.data && typeof window.wp.data.select === 'function') {
				var store = window.wp.data.select('wc/store/cart');
				if (store && typeof store.getCartData === 'function') {
					return store.getCartData();
				}
			}
		} catch (e) {
			return null;
		}
		return null;
	}

	function getExtensions(cart) {
		if (!cart || !cart.extensions) {
			return {};
		}
		return cart.extensions[NAMESPACE] || {};
	}

	function pickupPackages(extensions) {
		var packages = extensions.packages || [];
		return packages.filter(function (pkg) {
			return pkg && pkg.is_pickup;
		});
	}

	function textOf(el) {
		return (el && el.textContent ? el.textContent : '').replace(/\s+/g, ' ').trim();
	}

	function replaceShippingToCopy(pkg) {
		if (!pkg || !pkg.is_pickup) {
			return;
		}

		var address = pkg.pickup_address || pkg.destination_label || '';
		var heading = pkg.heading || '';
		var nodes = document.querySelectorAll(
			'.wc-block-components-shipping-rates-control__package, .wc-block-components-shipping-rates-control'
		);

		nodes.forEach(function (node) {
			var content = textOf(node);
			if (heading && content.indexOf(heading) === -1 && pkg.offer_label && content.indexOf(pkg.offer_label) === -1) {
				return;
			}

			node.querySelectorAll('a, button').forEach(function (control) {
				var label = textOf(control).toLowerCase();
				if (label.indexOf('change address') !== -1) {
					control.style.display = 'none';
				}
			});

			var destination = node.querySelector(
				'.wc-block-components-shipping-rates-control__package-destination, .wc-block-components-address-card, .wc-block-components-shipping-address'
			);

			if (destination && address) {
				destination.textContent = address;
			}

			node.querySelectorAll('p, span, div').forEach(function (el) {
				var copy = textOf(el);
				if (/^shipping to\b/i.test(copy) && address) {
					el.textContent = 'Pickup address: ' + address;
				}
			});
		});
	}

	function apply() {
		var cart = getCartData();
		var extensions = getExtensions(cart);
		pickupPackages(extensions).forEach(replaceShippingToCopy);
		renderDomUi();
	}

	function escapeHtml(value) {
		return String(value == null ? '' : value)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;');
	}

	function fieldId(cartItemKey, suffix) {
		var safe = String(cartItemKey == null ? '' : cartItemKey).replace(/[^a-zA-Z0-9]/g, '').slice(0, 20);
		if (!safe) {
			safe = 'x';
		}
		return 'cetech-de-b-' + safe + '-' + suffix;
	}

	function fieldInput(id, name, label, value, extra) {
		return '<label class="cetech-de-blocks-editor__field" for="' + escapeHtml(id) + '">' + escapeHtml(label) +
			'<input type="text" id="' + escapeHtml(id) + '" name="' + escapeHtml(name) + '" value="' +
			escapeHtml(value || '') + '"' + (extra || '') + ' /></label>';
	}

	/**
	 * WooCommerce's own country list for this page, limited to where the shop ships. Null when it, or
	 * the classic cart editor's picker script, is not on the page: then the location stays free text.
	 */
	function pickerCountries() {
		var settings = (window.wc && window.wc.wcSettings) || {};
		var picker = window.CetechDeCartContextEditor || {};
		if (typeof settings.getSetting !== 'function' || typeof picker.bindDestination !== 'function') {
			return null;
		}
		var names = settings.getSetting('countries', null);
		var data = settings.getSetting('countryData', null);
		if (!names || !data) {
			return null;
		}
		var countries = Object.keys(names).filter(function (code) {
			return data[code] && data[code].allowShipping;
		}).map(function (code) {
			return { code: code, name: names[code], states: data[code].states || {} };
		});
		return countries.length ? countries : null;
	}

	function pickerSelect(id, name, label, choices, value, control, i18n) {
		var known = choices.some(function (choice) { return choice.code === value; });
		var html = '<label class="cetech-de-blocks-editor__field" for="' + escapeHtml(id) + '">' + escapeHtml(label) +
			'<select id="' + escapeHtml(id) + '" name="' + escapeHtml(name) + '" data-cetech-de-destination-control="' + control + '">' +
			'<option value="">' + escapeHtml(i18n.select || 'Select…') + '</option>';
		// Keep a saved value that is not on the list, so saving the editor cannot silently drop it.
		(value && !known ? [{ code: value, name: value }] : []).concat(choices).forEach(function (choice) {
			html += '<option value="' + escapeHtml(choice.code) + '"' + (choice.code === value ? ' selected' : '') + '>' +
				escapeHtml(choice.name) + '</option>';
		});
		return html + '</select></label>';
	}

	/** Same pickers as the classic cart editor, whose script binds them (region list, town suggestions). */
	function locationPickers(item, matching, i18n, countries) {
		var country = countries.filter(function (row) { return row.code === matching.country; })[0];
		var states = country ? country.states : {};
		var regions = Object.keys(states).map(function (code) { return { code: code, name: states[code] }; });
		var hasRegion = regions.length > 0 || !!matching.state;
		var listId = fieldId(item.key, 'city-list');
		return '<div class="cetech-de-blocks-editor__location" data-cetech-de-matching-location="1">' +
			'<input type="hidden" name="cetech_de_matching_location_key" value="" data-cetech-de-location-key="1" />' +
			pickerSelect(fieldId(item.key, 'country'), 'cetech_de_matching_country', i18n.country || 'Country', countries, matching.country || '', 'country', i18n) +
			'<div data-cetech-de-reveal="region"' + (hasRegion ? '' : ' hidden') + '>' +
			pickerSelect(fieldId(item.key, 'state'), 'cetech_de_matching_state', i18n.state || 'Region / State', regions, matching.state || '', 'region', i18n) + '</div>' +
			'<div data-cetech-de-reveal="locality"' + (matching.state || matching.city || (country && !hasRegion) ? '' : ' hidden') + '>' +
			fieldInput(fieldId(item.key, 'city'), 'cetech_de_matching_city', i18n.city || 'City', matching.city,
				' data-cetech-de-destination-control="locality" role="combobox" aria-autocomplete="list" aria-expanded="false" autocomplete="off" aria-controls="' + escapeHtml(listId) + '"') +
			'<ul id="' + escapeHtml(listId) + '" class="cetech-de-locality-results" role="listbox" hidden></ul></div>' +
			'<div data-cetech-de-reveal="area"' + (matching.city ? '' : ' hidden') + '>' +
			fieldInput(fieldId(item.key, 'area'), 'cetech_de_matching_area', i18n.area || 'Area / Neighbourhood', matching.area,
				' data-cetech-de-destination-control="area" role="combobox" aria-autocomplete="list" aria-expanded="false" autocomplete="off" aria-controls="' + escapeHtml(fieldId(item.key, 'area-list')) + '"') +
			'<input type="hidden" name="cetech_de_matching_area_key" value="" data-cetech-de-area-key="1" />' +
			'<ul id="' + escapeHtml(fieldId(item.key, 'area-list')) + '" class="cetech-de-area-results" role="listbox" hidden></ul></div>' +
			fieldInput(fieldId(item.key, 'postcode'), 'cetech_de_matching_postcode', i18n.postcode || 'Postcode', matching.postcode, ' data-cetech-de-destination-control="postcode"') +
			'</div>';
	}

	function bindLocationPickers(editor) {
		var pickers = editor.querySelector('[data-cetech-de-matching-location]');
		if (!pickers) {
			return;
		}
		var reveals = pickers.querySelectorAll('[data-cetech-de-reveal]');
		var rendered = Array.prototype.map.call(reveals, function (node) { return node.hidden; });
		window.CetechDeCartContextEditor.bindDestination(editor);
		// The shared script shows the region field for every country; not all of them have regions.
		Array.prototype.forEach.call(reveals, function (node, index) {
			node.hidden = rendered[index];
			node.setAttribute('data-cetech-de-initial-hidden', rendered[index] ? '1' : '0');
		});
		var region = pickers.querySelector('[data-cetech-de-destination-control="region"]');
		editor.cetechDeRegionOptions = region.innerHTML;
	}

	/** Cancel after another country was chosen: bring back the first country's regions. */
	function resetLocationPickers(editor) {
		var pickers = editor.querySelector('[data-cetech-de-matching-location]');
		if (!pickers) {
			return;
		}
		pickers.querySelector('[data-cetech-de-destination-control="region"]').innerHTML = editor.cetechDeRegionOptions;
		pickers.querySelector('.cetech-de-locality-results').hidden = true;
		pickers.querySelectorAll('[data-cetech-de-reveal]').forEach(function (node) {
			node.hidden = node.getAttribute('data-cetech-de-initial-hidden') === '1';
		});
	}

	function isDisplayed(el) {
		for (var node = el; node && node.nodeType === 1; node = node.parentElement) {
			if (window.getComputedStyle(node).display === 'none') {
				return false;
			}
		}
		return true;
	}

	/**
	 * WooCommerce prints the order summary twice, for the sidebar and for small screens, and hides
	 * one of them. The panel goes into the first host the shopper can see.
	 */
	function findDomUiHost() {
		var hosts = [
			'.wp-block-woocommerce-checkout-order-summary-block',
			'.wp-block-woocommerce-cart-order-summary-block',
			'.wc-block-components-sidebar',
			'.wp-block-woocommerce-filled-cart-block',
			'.wp-block-woocommerce-checkout',
			'.wc-block-cart',
			'.wc-block-checkout',
			'.wp-block-woocommerce-checkout-fields-block'
		].reduce(function (found, selector) {
			return found.concat(Array.prototype.slice.call(document.querySelectorAll(selector)));
		}, []);
		return hosts.filter(isDisplayed)[0] || hosts[0] || null;
	}

	/** "Use my checkout address" that changed nothing: say why, or the button seems dead. */
	function unappliedAddressRows(extensions) {
		var result = extensions.mutation_result || {};
		if (result.action !== 'apply_checkout_address' || (result.updated || []).length) {
			return [];
		}
		return result.unchanged || [];
	}

	function uiSignature(cart) {
		var extensions = getExtensions(cart);
		var items = editableItems(cart);
		return JSON.stringify({
			pickers: !!pickerCountries(),
			items: items.map(function (item) {
				var ext = item.ext || {};
				return [
					item.key,
					item.quantity,
					ext.locality,
					ext.can_split,
					ext.address_complete,
					ext.address_needed,
					ext.ui_anchor,
					ext.needs_reselection,
					ext.is_pickup,
					ext.pickup_location_label,
					ext.summary_line,
					(ext.available_options || []).map(function (option) {
						return String(option.display_key || '') + (option.selected ? '*' : '');
					})
				];
			}),
			notices: extensions.notices || [],
			// A refused order can come back with another collection day or price for the same items.
			plan: extensions.delivery_plan || [],
			apply: !!extensions.can_apply_checkout_address,
			incomplete: extensions.incomplete_delivery || 0,
			anchor: extensions.first_incomplete_anchor || '',
			skipped: ((extensions.mutation_result || {}).skipped) || [],
			failed: ((extensions.mutation_result || {}).failed) || [],
			unapplied: unappliedAddressRows(extensions)
		});
	}

	function bindDomUiOnce(mount) {
		if (mount.getAttribute('data-cetech-de-bound') === '1') {
			return;
		}
		mount.setAttribute('data-cetech-de-bound', '1');
		mount.addEventListener('click', function (event) {
			var target = event.target;
			if (!target || !target.closest) {
				return;
			}
			if (target.closest('.cetech-de-blocks-editor__cancel')) {
				event.preventDefault();
				var cancelEditor = target.closest('.cetech-de-blocks-editor');
				if (cancelEditor) {
					resetEditor(cancelEditor);
					cancelEditor.open = false;
					var summary = cancelEditor.querySelector('summary');
					if (summary && typeof summary.focus === 'function') {
						summary.focus();
					}
				}
				return;
			}
			if (target.closest('.cetech-de-blocks-editor__update')) {
				var editor = target.closest('.cetech-de-blocks-editor');
				if (editor) {
					submitCommand(readEditor(editor));
				}
				return;
			}
			if (target.closest('.cetech-de-blocks-editor__use-for-all')) {
				var allEditor = target.closest('.cetech-de-blocks-editor');
				if (allEditor) {
					var data = readEditor(allEditor);
					data.action = 'use_for_all';
					submitCommand(data);
				}
				return;
			}
			if (target.closest('.cetech-de-blocks-apply-checkout-address')) {
				submitCommand({ action: 'apply_checkout_address' });
			}
		});
	}

	function snapshotEditor(editor) {
		editor.querySelectorAll('input, select, textarea').forEach(function (el) {
			if (el.type === 'checkbox' || el.type === 'radio') {
				el.setAttribute('data-cetech-de-initial', el.checked ? '1' : '0');
			} else {
				el.setAttribute('data-cetech-de-initial', el.value);
			}
		});
	}

	function resetEditor(editor) {
		resetLocationPickers(editor);
		editor.querySelectorAll('input, select, textarea').forEach(function (el) {
			if (!el.hasAttribute('data-cetech-de-initial')) {
				return;
			}
			var initial = el.getAttribute('data-cetech-de-initial');
			if (el.type === 'checkbox' || el.type === 'radio') {
				el.checked = initial === '1';
			} else {
				el.value = initial;
			}
		});
		syncMethodState(editor);
	}

	function readEditor(editor) {
		function val(name) {
			var el = editor.querySelector('[name="' + name + '"]');
			return el ? String(el.value || '') : '';
		}
		var selected = (editor.querySelector('select[name="cetech_de_delivery_option_key"]')
			|| editor.querySelector('input[name="cetech_de_delivery_option_key"]')
			|| {}).value || '';
		var split = !!(editor.querySelector('input[name="cetech_de_apply_mode"]') || {}).checked;
		return {
			action: split ? 'split_item_context' : 'set_item_context',
			cart_item_key: editor.getAttribute('data-cart-item-key') || '',
			display_key: selected,
			matching_location: {
				country: val('cetech_de_matching_country'),
				state: val('cetech_de_matching_state'),
				city: val('cetech_de_matching_city'),
				postcode: val('cetech_de_matching_postcode'),
				canonical_location_key: val('cetech_de_matching_location_key'),
				area: val('cetech_de_matching_area'),
				area_key: val('cetech_de_matching_area_key')
			},
			delivery_address: {
				address_1: val('cetech_de_address_1'),
				address_2: val('cetech_de_address_2'),
				first_name: val('cetech_de_first_name'),
				last_name: val('cetech_de_last_name'),
				phone: val('cetech_de_phone'),
				company: val('cetech_de_company')
			},
			quantity: parseInt(val('cetech_de_split_qty'), 10) || 1
		};
	}

	function applyAllLabel(i18n, qty) {
		var template = i18n.applyToAllN || i18n.applyAllN || 'Apply to all %d items';
		return template.replace('%d', String(qty || 1));
	}

	// D2: one control per line, always "Change". The Address needed badge says what is missing.
	function actionLabel(ext, i18n) {
		return i18n.change || 'Change';
	}

	function optionChoice(option) {
		return option.fulfilment_choice || (option.is_pickup ? 'store_pickup' : 'delivery');
	}

	function renderLineEditor(item, i18n) {
		var ext = item.ext || {};
		var matching = ext.matching_location || {};
		var address = ext.delivery_address || {};
		var selected = '';
		var optionsList = ext.available_options || [];
		optionsList.forEach(function (option) {
			if (option.selected) {
				selected = option.display_key;
			}
		});
		if (!selected && optionsList[0]) {
			selected = optionsList[0].display_key;
		}
		var isPickup = !!ext.is_pickup;
		var uiAnchor = ext.ui_anchor || '';
		var pickupHidden = isPickup ? ' hidden' : '';
		var html = '<div class="cetech-de-blocks-line" data-cetech-de-address-complete="' +
			(ext.address_complete ? '1' : '0') + '" data-cetech-de-address-required="' +
			(ext.address_needed ? '1' : '0') + '">';
		html += '<div class="cetech-de-blocks-line__summary">';
		if (ext.address_needed) {
			html += '<p class="cetech-de-blocks-line__status" data-cetech-de-address-needed="1">' +
				escapeHtml(i18n.addressNeeded || 'Address needed') + '</p>';
		}
		if (ext.summary_line) {
			html += '<p class="cetech-de-blocks-line__line" data-cetech-de-selection-line="1">' + escapeHtml(ext.summary_line) + '</p>';
		} else {
			if (ext.summary_kicker) {
				html += '<p class="cetech-de-blocks-line__kicker">' + escapeHtml(ext.summary_kicker) + '</p>';
			}
			if (ext.summary_title) {
				html += '<p class="cetech-de-blocks-line__title">' + escapeHtml(ext.summary_title) + '</p>';
			}
			if (ext.summary_meta) {
				html += '<p class="cetech-de-blocks-line__meta">' + escapeHtml(ext.summary_meta) + '</p>';
			}
		}
		html += '</div>';
		html += '<details class="cetech-de-blocks-editor" id="' + escapeHtml(uiAnchor) +
			'" data-cetech-de-ui-anchor="' + escapeHtml(uiAnchor) +
			'" data-cetech-de-has-matching-location="' + (ext.has_matching_location ? '1' : '0') +
			'" data-cart-item-key="' + escapeHtml(item.key) + '">';
		html += '<summary>' + escapeHtml(actionLabel(ext, i18n)) + '</summary>';
		html += '<div class="cetech-de-blocks-editor__body">';

		html += '<section class="cetech-de-blocks-editor__section" data-cetech-de-editor-location="1"' + pickupHidden + '>';
		html += '<h3 class="cetech-de-blocks-editor__section-title">' + escapeHtml(i18n.destination || 'Destination') + '</h3>';
		if (ext.destination_summary) {
			html += '<p class="cetech-de-blocks-editor__destination-summary">' + escapeHtml(ext.destination_summary) + '</p>';
		}
		html += '<details class="cetech-de-blocks-editor__disclosure"' + (ext.has_matching_location ? '' : ' open') + '>';
		html += '<summary>' + escapeHtml(i18n.changeDestination || 'Change destination') + '</summary>';
		var countries = pickerCountries();
		if (countries) {
			html += locationPickers(item, matching, i18n, countries);
		} else {
			html += fieldInput(fieldId(item.key, 'country'), 'cetech_de_matching_country', i18n.country || 'Country', matching.country, ' data-cetech-de-destination-control="country" data-cetech-de-field="country"');
			html += fieldInput(fieldId(item.key, 'state'), 'cetech_de_matching_state', i18n.state || 'Region / State', matching.state, ' data-cetech-de-destination-control="region" data-cetech-de-field="region"');
			html += fieldInput(fieldId(item.key, 'city'), 'cetech_de_matching_city', i18n.city || 'City', matching.city, ' data-cetech-de-destination-control="locality" data-cetech-de-field="locality"');
			html += fieldInput(fieldId(item.key, 'area'), 'cetech_de_matching_area', i18n.area || 'Area / Neighbourhood', matching.area, ' data-cetech-de-destination-control="area" data-cetech-de-field="area"');
			html += fieldInput(fieldId(item.key, 'postcode'), 'cetech_de_matching_postcode', i18n.postcode || 'Postcode', matching.postcode, ' data-cetech-de-destination-control="postcode" data-cetech-de-field="postcode"');
		}
		html += '</details></section>';

		html += '<section class="cetech-de-blocks-editor__section">';
		html += '<h3 class="cetech-de-blocks-editor__section-title">' + escapeHtml(i18n.deliveryMethod || i18n.optionLegend || 'Delivery method') + '</h3>';
		if (optionsList.length === 1) {
			var only = optionsList[0];
			html += '<p class="cetech-de-blocks-editor__method-summary">' +
				escapeHtml(only.estimate_text ? only.label + ' — ' + only.estimate_text : only.label) + '</p>';
			html += '<input type="hidden" name="cetech_de_delivery_option_key" value="' +
				escapeHtml(only.display_key) + '" data-cetech-de-choice="' + escapeHtml(optionChoice(only)) + '" />';
		} else {
			var optionId = fieldId(item.key, 'option');
			html += '<label class="cetech-de-blocks-editor__field" for="' + escapeHtml(optionId) + '">' +
				escapeHtml(i18n.choose || 'Choose a delivery option') +
				'<select id="' + escapeHtml(optionId) + '" name="cetech_de_delivery_option_key">';
			optionsList.forEach(function (option) {
				html += '<option value="' + escapeHtml(option.display_key) + '" data-cetech-de-choice="' +
					escapeHtml(optionChoice(option)) + '"' + (option.display_key === selected ? ' selected' : '') + '>' +
					escapeHtml(option.estimate_text ? option.label + ' — ' + option.estimate_text : option.label) +
					'</option>';
			});
			html += '</select></label>';
		}
		html += '</section>';

		var hasLine2 = !!(address.address_2 && String(address.address_2).trim());
		var hasRecipient = !!(address.first_name || address.last_name || address.phone || address.company);
		html += '<div data-cetech-de-editor-address="1"' + pickupHidden + '>';
		html += '<section class="cetech-de-blocks-editor__section">';
		html += '<h3 class="cetech-de-blocks-editor__section-title">' + escapeHtml(i18n.deliveryAddress || 'Delivery address') + '</h3>';
		html += fieldInput(
			fieldId(item.key, 'address-1'),
			'cetech_de_address_1',
			i18n.address1 || 'Address line 1',
			address.address_1,
			' data-cetech-de-required-address="1" autocomplete="address-line1"'
		);
		html += '<details class="cetech-de-blocks-editor__disclosure"' + (hasLine2 ? ' open' : '') + '>';
		html += '<summary>' + escapeHtml(i18n.addressLine2Optional || i18n.address2 || 'Address line 2 (optional)') + '</summary>';
		html += fieldInput(fieldId(item.key, 'address-2'), 'cetech_de_address_2', i18n.address2 || 'Address line 2 (optional)', address.address_2);
		html += '</details></section></div>';
		html += '<div data-cetech-de-editor-recipient="1"' + pickupHidden + '>';
		html += '<details class="cetech-de-blocks-editor__disclosure cetech-de-blocks-editor__recipient"' + (hasRecipient ? ' open' : '') + '>';
		html += '<summary>' + escapeHtml(i18n.recipientOptional || 'Recipient details (optional)') + '</summary>';
		html += '<div class="cetech-de-blocks-editor__grid">';
		html += fieldInput(fieldId(item.key, 'first-name'), 'cetech_de_first_name', i18n.firstName || 'First name', address.first_name);
		html += fieldInput(fieldId(item.key, 'last-name'), 'cetech_de_last_name', i18n.lastName || 'Last name', address.last_name);
		html += fieldInput(fieldId(item.key, 'phone'), 'cetech_de_phone', i18n.phone || 'Phone', address.phone);
		html += fieldInput(fieldId(item.key, 'company'), 'cetech_de_company', i18n.company || 'Company', address.company);
		html += '</div></details></div>';

		if (ext.can_split) {
			var splitId = fieldId(item.key, 'split');
			html += '<details class="cetech-de-blocks-editor__disclosure" data-cetech-de-qty-split="1">';
			html += '<summary>' + escapeHtml(i18n.applyToQuantity || 'Apply to quantity') + '</summary>';
			html += '<p>' + escapeHtml(applyAllLabel(i18n, ext.quantity || item.quantity || 1)) + '</p>';
			html += '<label class="cetech-de-blocks-editor__field" for="' + escapeHtml(splitId) + '"><input type="checkbox" id="' +
				escapeHtml(splitId) + '" name="cetech_de_apply_mode" /> ' +
				escapeHtml(i18n.split || 'Move some quantity') + '</label>';
			html += fieldInput(fieldId(item.key, 'split-qty'), 'cetech_de_split_qty', i18n.splitQty || 'Quantity to move', '1');
			html += '</details>';
		}

		html += '<p class="cetech-de-blocks-editor__actions">';
		html += '<button type="button" class="wc-block-components-button cetech-de-blocks-editor__update">' +
			escapeHtml(i18n.saveDeliveryDetails || i18n.updateDetails || 'Save delivery details') + '</button>';
		html += '<button type="button" class="cetech-de-blocks-editor__cancel">' +
			escapeHtml(i18n.cancel || 'Cancel') + '</button>';
		html += '<button type="button" class="cetech-de-blocks-editor__use-for-all"' + (isPickup ? ' hidden' : '') + '>' +
			escapeHtml(i18n.useForAll || 'Use this address for all delivery items') + '</button>';
		html += '</p></div></details></div>';
		return html;
	}

	function selectedMethodChoice(editor) {
		var select = editor.querySelector('select[name="cetech_de_delivery_option_key"]');
		if (select && select.options && select.selectedIndex >= 0) {
			var opt = select.options[select.selectedIndex];
			return opt ? String(opt.getAttribute('data-cetech-de-choice') || '') : '';
		}
		var hidden = editor.querySelector('input[name="cetech_de_delivery_option_key"]');
		return hidden ? String(hidden.getAttribute('data-cetech-de-choice') || '') : '';
	}

	function syncMethodState(editor) {
		var pickup = selectedMethodChoice(editor) === 'store_pickup';
		var location = editor.querySelector('[data-cetech-de-editor-location]');
		var address = editor.querySelector('[data-cetech-de-editor-address]');
		var recipient = editor.querySelector('[data-cetech-de-editor-recipient]');
		var useForAll = editor.querySelector('.cetech-de-blocks-editor__use-for-all');
		var qtySplit = editor.querySelector('[data-cetech-de-qty-split]');
		if (location) {
			location.hidden = pickup;
		}
		if (address) {
			address.hidden = pickup;
		}
		if (recipient) {
			recipient.hidden = pickup;
		}
		if (useForAll) {
			useForAll.hidden = pickup;
			useForAll.disabled = pickup;
		}
		if (qtySplit) {
			qtySplit.hidden = pickup;
		}
	}

	function bindMethodToggles(mount) {
		mount.querySelectorAll('.cetech-de-blocks-editor').forEach(function (editor) {
			var select = editor.querySelector('select[name="cetech_de_delivery_option_key"]');
			if (select) {
				select.addEventListener('change', function () {
					syncMethodState(editor);
				});
			}
			syncMethodState(editor);
			bindLocationPickers(editor);
			snapshotEditor(editor);
		});
	}

	function isVisuallyHidden(el) {
		if (!el) {
			return true;
		}
		if (el.hidden) {
			return true;
		}
		if (el.closest && el.closest('[hidden]')) {
			return true;
		}
		return false;
	}

	function firstMissingDestinationControl(root) {
		var order = ['country', 'region', 'locality', 'area', 'postcode'];
		var i;
		for (i = 0; i < order.length; i += 1) {
			var key = order[i];
			var control = root.querySelector('[data-cetech-de-destination-control="' + key + '"]');
			if (!control || isVisuallyHidden(control)) {
				continue;
			}
			if (String(control.value || '').trim() === '') {
				return control;
			}
		}
		return null;
	}

	function focusDeepLinkField(details) {
		var hasMatching = details.getAttribute('data-cetech-de-has-matching-location') === '1';
		var destDisclosure = details.querySelector('[data-cetech-de-editor-location] details');
		if (!hasMatching && destDisclosure) {
			destDisclosure.open = true;
		}
		if (!hasMatching) {
			var dest = firstMissingDestinationControl(details);
			if (dest && typeof dest.focus === 'function') {
				dest.focus();
				return;
			}
		}
		var required = details.querySelector('[data-cetech-de-required-address]');
		if (required && !isVisuallyHidden(required) && typeof required.focus === 'function') {
			required.focus();
		}
	}

	function fragmentAnchor() {
		var hash = String(window.location.hash || '').replace(/^#/, '');
		if (hash.indexOf('cetech-de-delivery-') !== 0) {
			return '';
		}
		return hash;
	}

	function prefersReducedMotion() {
		return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
	}

	function applyDeepLink(mount) {
		var anchor = fragmentAnchor();
		if (!anchor) {
			return false;
		}
		if (deepLinkApplied && lastDeepLinkHash === anchor) {
			return false;
		}
		var details = (mount && mount.querySelector) ? mount.querySelector('#' + anchor) : null;
		if (!details) {
			details = document.getElementById(anchor);
		}
		if (!details) {
			return false;
		}
		details.open = true;
		deepLinkApplied = true;
		lastDeepLinkHash = anchor;
		if (typeof details.scrollIntoView === 'function') {
			details.scrollIntoView({
				behavior: prefersReducedMotion() ? 'auto' : 'smooth',
				block: 'center'
			});
		}
		focusDeepLinkField(details);
		return true;
	}

	function addAddressHref(extensions, i18n) {
		var href = String(i18n.cartUrl || '').split('#')[0];
		if (!href) {
			return '';
		}
		if (extensions.first_incomplete_anchor) {
			href += '#' + extensions.first_incomplete_anchor;
		}
		return href;
	}

	function renderDomUi() {
		var cart = getCartData();
		if (!cart) {
			return;
		}
		var host = findDomUiHost();
		if (!host) {
			return;
		}
		var i18n = (window.cetechDeBlocks && window.cetechDeBlocks.i18n) || {};
		var extensions = getExtensions(cart);
		var items = editableItems(cart);
		var notices = extensions.notices || [];
		var skipped = ((extensions.mutation_result || {}).skipped) || [];
		var failed = ((extensions.mutation_result || {}).failed) || [];
		if (
			!items.length &&
			!notices.length &&
			!skipped.length &&
			!failed.length &&
			!extensions.can_apply_checkout_address &&
			!(extensions.incomplete_delivery > 0)
		) {
			var existingEmpty = document.getElementById('cetech-de-blocks-dom-ui');
			if (existingEmpty) {
				existingEmpty.remove();
			}
			lastDomUiSignature = '';
			return;
		}
		var signature = uiSignature(cart);
		var mount = document.getElementById('cetech-de-blocks-dom-ui');
		if (!mount) {
			mount = document.createElement('div');
			mount.id = 'cetech-de-blocks-dom-ui';
			mount.className = 'cetech-de-blocks-customer-context';
			host.insertBefore(mount, host.firstChild);
		} else if (!isDisplayed(mount.parentElement) && isDisplayed(host)) {
			// The layout changed, for example when a phone is turned.
			host.insertBefore(mount, host.firstChild);
		}
		bindDomUiOnce(mount);
		if (signature === lastDomUiSignature && mount.childNodes.length) {
			applyDeepLink(mount);
			return;
		}
		if (mount.contains(document.activeElement) && document.activeElement && /^(INPUT|SELECT|TEXTAREA)$/.test(document.activeElement.tagName)) {
			return;
		}
		var openKeys = [];
		mount.querySelectorAll('details.cetech-de-blocks-editor[open]').forEach(function (node) {
			openKeys.push(node.getAttribute('data-cart-item-key') || '');
		});
		var html = '<div class="cetech-de-blocks-notices" aria-live="polite">';
		notices.forEach(function (notice) {
			html += '<p class="cetech-de-blocks-notice cetech-de-blocks-notice--' + escapeHtml(notice.code || 'info') + '" role="' + (notice.code === 'incomplete_delivery' ? 'alert' : 'status') + '">' + escapeHtml(notice.message || '') + '</p>';
		});
		skipped.concat(failed, unappliedAddressRows(extensions)).forEach(function (row) {
			html += '<p class="cetech-de-blocks-notice cetech-de-blocks-notice--failure" role="alert">' + escapeHtml((row.name ? row.name + ' — ' : '') + (row.reason || '')) + '</p>';
		});
		html += '</div>';
		var onCheckout = !!(document.body && (
			document.body.classList.contains('woocommerce-checkout') ||
			document.querySelector('.wc-block-checkout')
		));
		if (onCheckout && extensions.delivery_plan && extensions.delivery_plan.length) {
			html += '<section class="cetech-de-delivery-plan"><h2 class="cetech-de-delivery-plan__title">' +
				escapeHtml(i18n.yourDeliveries || 'Your deliveries') + '</h2>';
			extensions.delivery_plan.forEach(function (group) {
				html += '<div class="cetech-de-delivery-plan__group"><h3 class="cetech-de-delivery-plan__heading">' +
					escapeHtml(group.heading || '') + '</h3>';
				(group.lines || []).forEach(function (line) {
					html += '<p class="cetech-de-delivery-plan__line">';
					if (line.product) {
						html += '<span class="cetech-de-delivery-plan__product">' + escapeHtml(line.product) + '</span> ';
					}
					html += '<span class="cetech-de-delivery-plan__offer">' + escapeHtml(line.line || line.estimate || line.offer || '') + '</span>';
					if (line.change_url) {
						html += ' <a class="cetech-de-delivery-plan__change" href="' + escapeHtml(line.change_url) + '">' + escapeHtml(i18n.change || 'Change') + '</a>';
					}
					html += '</p>';
				});
				html += '</div>';
			});
			html += '</section>';
		}
		if (extensions.keep_address_note) {
			html += '<p class="cetech-de-checkout-keep-address">' + escapeHtml(extensions.keep_address_note) + '</p>';
		}
		if ((extensions.incomplete_delivery > 0) || extensions.can_apply_checkout_address) {
			html += '<p class="cetech-de-blocks-incomplete-actions">';
			if (extensions.incomplete_delivery > 0 && i18n.cartUrl) {
				html += '<a class="cetech-de-blocks-add-delivery-address" href="' + escapeHtml(addAddressHref(extensions, i18n)) + '">' +
					escapeHtml(i18n.addDeliveryAddress || 'Add delivery address') + '</a> ';
			}
			if (extensions.can_apply_checkout_address) {
				html += '<button type="button" class="cetech-de-blocks-apply-checkout-address cetech-de-blocks-apply-checkout-address--secondary">' +
					escapeHtml(i18n.applyCheckoutAddress || 'Use my checkout address') + '</button>';
			}
			html += '</p>';
		}
		if (!onCheckout) {
			items.forEach(function (item) {
				html += renderLineEditor(item, i18n);
			});
		}
		mount.innerHTML = html;
		openKeys.forEach(function (key) {
			if (!key) {
				return;
			}
			var details = mount.querySelector('details[data-cart-item-key="' + String(key).replace(/"/g, '') + '"]');
			if (details) {
				details.open = true;
			}
		});
		bindMethodToggles(mount);
		lastDomUiSignature = signature;
		applyDeepLink(mount);
	}

	function scheduleApply() {
		if (applyTimer) {
			return;
		}
		applyTimer = window.setTimeout(function () {
			applyTimer = null;
			apply();
		}, 120);
	}

	function subscribe() {
		if (window.wp && window.wp.data && typeof window.wp.data.subscribe === 'function') {
			window.wp.data.subscribe(function () {
				scheduleApply();
			});
		}
	}

	function registerSlotFill() {
		var wp = window.wp || {};
		var wc = window.wc || {};
		var plugins = wp.plugins || {};
		var element = wp.element || {};
		var blocksCheckout = (wc.blocksCheckout || {});
		var ExperimentalOrderShippingPackages = blocksCheckout.ExperimentalOrderShippingPackages;
		var createElement = element.createElement;
		var registerPlugin = plugins.registerPlugin;

		if (!registerPlugin || !createElement || !ExperimentalOrderShippingPackages) {
			return;
		}

		function PickupNotes() {
			return null;
		}

		['woocommerce-checkout', 'woocommerce-cart'].forEach(function (scope) {
			registerPlugin('cetech-de-blocks-pickup-' + scope, {
				render: function () {
					return createElement(ExperimentalOrderShippingPackages, {}, createElement(PickupNotes));
				},
				scope: scope
			});
		});
	}

	function itemExtension(item) {
		if (!item || !item.extensions) {
			return {};
		}
		return item.extensions[NAMESPACE] || {};
	}

	function itemsNeedingReselection(cart) {
		var items = (cart && cart.items) || [];
		return items
			.filter(function (item) {
				return itemExtension(item).needs_reselection;
			})
			.map(function (item) {
				var ext = itemExtension(item);
				return {
					key: ext.cart_item_key || item.key,
					name: ext.product_name || item.name || '',
					message: ext.reselection_message || '',
					options: ext.reselection_options || []
				};
			});
	}

	var updatesInFlight = 0;

	/**
	 * A line's cart key depends on its delivery details, so changing them gives the line a new key.
	 * WooCommerce reads the vanished key as a removal and tells the shopper the product is gone.
	 */
	function trackUpdate(request) {
		if (!request || typeof request.then !== 'function') {
			return request;
		}
		updatesInFlight += 1;
		function done() {
			updatesInFlight -= 1;
		}
		request.then(done, done);
		return request;
	}

	function showRemovedNotice(show, item) {
		// The checkout block has no way to remove a line, and typing the address changes the details too.
		var changing = updatesInFlight > 0 || !!document.querySelector('.wp-block-woocommerce-checkout');
		return changing && itemExtension(item).cart_item_key ? false : show;
	}

	function registerNoticeFilter() {
		var hooks = (window.wp && window.wp.hooks) || {};
		if (typeof hooks.addFilter === 'function') {
			hooks.addFilter('woocommerce_show_cart_item_removed_notice', NAMESPACE + '/delivery-details-changed', showRemovedNotice);
		}
	}

	function submitReselection(cartItemKey, displayKey) {
		var blocksCheckout = (window.wc && window.wc.blocksCheckout) || {};
		if (typeof blocksCheckout.extensionCartUpdate !== 'function' || !cartItemKey || !displayKey) {
			return;
		}
		trackUpdate(blocksCheckout.extensionCartUpdate({
			namespace: NAMESPACE,
			data: {
				action: 'reselect_option',
				cart_item_key: cartItemKey,
				display_key: displayKey
			}
		}));
	}

	function registerReselectionPanel() {
		var wp = window.wp || {};
		var plugins = wp.plugins || {};
		var element = wp.element || {};
		var createElement = element.createElement;
		var registerPlugin = plugins.registerPlugin;
		var i18n = (window.cetechDeBlocks && window.cetechDeBlocks.i18n) || {};

		if (!registerPlugin || !createElement) {
			return;
		}

		function ReselectionPanel() {
			var needing = itemsNeedingReselection(getCartData());
			if (!needing.length) {
				return null;
			}

			return createElement(
				'div',
				{ className: 'cetech-de-blocks-reselection' },
				needing.map(function (item) {
					return createElement(
						'div',
						{ key: item.key, className: 'cetech-de-blocks-reselection__item' },
						createElement('p', { className: 'cetech-de-blocks-reselection__message' }, item.message),
						createElement(
							'label',
							null,
							i18n.choose || 'Choose a delivery option',
							createElement(
								'select',
								{
									defaultValue: '',
									onChange: function (event) {
										item._selected = event.target.value;
									}
								},
								createElement('option', { value: '' }, i18n.choose || 'Choose a delivery option'),
								item.options.map(function (option) {
									return createElement(
										'option',
										{ key: option.display_key, value: option.display_key },
										option.estimate_text
											? option.label + ' — ' + option.estimate_text
											: option.label
									);
								})
							)
						),
						createElement(
							'button',
							{
								type: 'button',
								className: 'wc-block-components-button',
								onClick: function () {
									submitReselection(item.key, item._selected || '');
								}
							},
							i18n.update || 'Update delivery option'
						)
					);
				})
			);
		}

		['woocommerce-checkout', 'woocommerce-cart'].forEach(function (scope) {
			registerPlugin('cetech-de-blocks-reselection-' + scope, {
				render: ReselectionPanel,
				scope: scope
			});
		});
	}

	function submitCommand(data) {
		var blocksCheckout = (window.wc && window.wc.blocksCheckout) || {};
		if (typeof blocksCheckout.extensionCartUpdate !== 'function') {
			return;
		}
		return trackUpdate(blocksCheckout.extensionCartUpdate({
			namespace: NAMESPACE,
			data: data
		}));
	}

	function editableItems(cart) {
		var items = (cart && cart.items) || [];
		return items
			.filter(function (item) {
				var ext = itemExtension(item);
				return ext.can_edit_context && !ext.needs_reselection;
			})
			.map(function (item) {
				var ext = itemExtension(item);
				return {
					key: ext.cart_item_key || item.key,
					name: ext.product_name || item.name || '',
					ext: ext,
					quantity: ext.quantity || item.quantity || 1
				};
			});
	}

	function registerContextEditors() {
		// Store API DOM editor (#cetech-de-blocks-dom-ui) is the qualified mount.
		// PluginArea slot-fills are not required and must not duplicate Change delivery controls.
	}

	window.addEventListener('hashchange', function () {
		deepLinkApplied = false;
		lastDeepLinkHash = '';
		var mount = document.getElementById('cetech-de-blocks-dom-ui');
		if (mount) {
			applyDeepLink(mount);
		}
	});

	window.CetechDeBlocksCheckout = {
		apply: apply,
		getExtensions: getExtensions,
		pickupPackages: pickupPackages,
		itemsNeedingReselection: itemsNeedingReselection,
		submitReselection: submitReselection,
		submitCommand: submitCommand,
		showRemovedNotice: showRemovedNotice,
		editableItems: editableItems,
		renderDomUi: renderDomUi,
		uiSignature: uiSignature,
		fieldId: fieldId,
		readEditor: readEditor,
		resetEditor: resetEditor,
		syncMethodState: syncMethodState,
		applyDeepLink: applyDeepLink,
		resetDeepLink: function () {
			deepLinkApplied = false;
			lastDeepLinkHash = '';
		},
		namespace: NAMESPACE
	};

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () {
			registerNoticeFilter();
			registerSlotFill();
			registerReselectionPanel();
			registerContextEditors();
			subscribe();
			apply();
			setTimeout(apply, 400);
		});
	} else {
		registerNoticeFilter();
		registerSlotFill();
		registerReselectionPanel();
		registerContextEditors();
		subscribe();
		apply();
		setTimeout(apply, 400);
	}
})(window, document);
