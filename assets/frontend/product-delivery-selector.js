/**
 * Product-page fulfilment switcher (Delivery vs Store Pickup) plus matching-location refresh.
 *
 * Does not calculate prices or invent options. Toggles visible display_key radios
 * so only the active fulfilment choice is submitted. Location AJAX asks the server
 * for valid options. One hidden JSON payload is the authoritative customer context.
 *
 * M2 D2: nothing is pre-selected while both choices are valid; the customer picks
 * Delivery or Store Pickup first. Once a card is selected the chooser collapses to
 * one compact line ("<option> · <destination> · <estimate> · <fee>") with a single
 * "Change" control that reopens it.
 *
 * The Delivery / Store Pickup switch is kept above the location fields (placeChoiceFirst), so the
 * fields open below the control the customer has just tapped instead of pushing it down the screen.
 */
(function (window, document) {
	'use strict';

	function panelRadios(panel) {
		return panel ? Array.prototype.slice.call(panel.querySelectorAll('input[type="radio"][name]')) : [];
	}

	function closestSelector(node) {
		return node && node.closest ? node.closest('[data-cetech-de-selector]') : null;
	}

	/* M7 form bridge (DE-EMBED-002): an embedded selector outside the add-to-cart form. */

	function bridgedForm(root) {
		var owner = root && root.getAttribute ? root.getAttribute('data-cetech-de-form-owner') : '';
		var form = owner ? document.getElementById(owner) : null;
		return form && String(form.tagName || '').toUpperCase() === 'FORM' ? form : null;
	}

	function cartFormFor(productId) {
		var id = String(productId || '');
		if (!id) {
			return null;
		}
		var forms = document.querySelectorAll('form.cart, form.variations_form');
		for (var i = 0; i < forms.length; i += 1) {
			if (String(forms[i].getAttribute('data-product_id') || '') === id) {
				return forms[i];
			}
			var field = forms[i].querySelector('[name="add-to-cart"]');
			if (field && String(field.value || '') === id) {
				return forms[i];
			}
		}
		return null;
	}

	function applyFormOwner(root, formId) {
		Array.prototype.forEach.call(root.querySelectorAll('input, select, textarea, button'), function (control) {
			if (control.getAttribute('form') !== formId) {
				control.setAttribute('form', formId);
			}
		});
	}

	/**
	 * Associates every control of an embedded selector with its product's add-to-cart form through
	 * the HTML form attribute (no nested forms), including controls rendered later.
	 */
	function bridgeForm(root) {
		if (!root || !root.closest || root.getAttribute('data-cetech-de-form-owner')) {
			return bridgedForm(root);
		}
		var embed = root.closest('[data-cetech-de-form-bridge]');
		if (!embed || root.closest('form')) {
			return null;
		}
		var productId = String(embed.getAttribute('data-cetech-de-form-bridge') || '');
		var form = cartFormFor(productId);
		if (!form) {
			embed.setAttribute('data-cetech-de-form-bridge-state', 'none');
			return null;
		}
		if (!form.id) {
			form.id = 'cetech-de-cart-form-' + productId.replace(/[^0-9]/g, '');
		}
		root.setAttribute('data-cetech-de-form-owner', form.id);
		embed.setAttribute('data-cetech-de-form-bridge-state', 'bridged');
		applyFormOwner(root, form.id);
		if (typeof window.MutationObserver === 'function') {
			new window.MutationObserver(function () {
				applyFormOwner(root, form.id);
			}).observe(root, { childList: true, subtree: true });
		}
		return form;
	}

	function fieldValue(scope, name) {
		var field = scope ? scope.querySelector('[name="' + name + '"]') : null;
		return field ? String(field.value || '') : '';
	}

	/** The area for a request. Left out when the page is older than its field, so that the server doesn't ask for it. */
	function withArea(scope, fields) {
		if (scope && scope.querySelector('[name="cetech_de_matching_area"]')) {
			fields.area = fieldValue(scope, 'cetech_de_matching_area');
			fields.area_key = fieldValue(scope, 'cetech_de_matching_area_key');
		}
		return fields;
	}

	/** Takes the label off an estimate, in English (older saved texts) and in the shop's language. */
	function withoutEstimateLabel(text, config) {
		var line = String(text || '').replace(/^Estimated(?:\s+delivery)?\s*:?\s+/i, '').trim();
		var label = (config && config.i18n && config.i18n.estimated) || '';
		if (label && line.toLowerCase().indexOf(label.toLowerCase()) === 0) {
			line = line.slice(label.length).replace(/^\s*:?\s+/, '').trim();
		}
		return line;
	}

	function formatEstimateLine(option, config) {
		if (!option || option.fulfilment_choice === 'store_pickup') {
			return '';
		}
		return withoutEstimateLabel(option.estimate_line || option.estimate_text, config);
	}

	function formatPriceText(option, config) {
		if (!option) {
			return '';
		}
		var raw = option.price_text ? String(option.price_text) : '';
		if (!raw && option.fulfilment_choice === 'store_pickup') {
			return (config && config.i18n && config.i18n.free) || 'Free';
		}
		if (!raw) {
			return '';
		}
		if (option.fulfilment_choice === 'store_pickup') {
			return raw;
		}
		var label = (config && config.i18n && config.i18n.deliveryFee) || 'Delivery fee';
		if (raw.toLowerCase().indexOf(label.toLowerCase()) === 0) {
			return raw;
		}
		return label + ': ' + raw;
	}

	function productQuantity(root) {
		var form = (root && root.closest ? root.closest('form.cart, .variations_form, form.variations_form') : null) || bridgedForm(root);
		var field = form ? form.querySelector('input.qty, input[name="quantity"]') : null;
		if (!field && document.querySelector) {
			field = document.querySelector('form.cart input.qty, form.cart input[name="quantity"]');
		}
		var n = parseInt(field && field.value ? field.value : '1', 10);
		return n > 0 ? n : 1;
	}

	function bindQuantityRefresh(root, schedule) {
		var form = (root && root.closest ? root.closest('form.cart, .variations_form') : null) || bridgedForm(root);
		if (!form || form.getAttribute('data-cetech-de-qty-bound') === '1') {
			return;
		}
		form.setAttribute('data-cetech-de-qty-bound', '1');
		form.addEventListener('change', function (event) {
			var target = event.target;
			if (!target || !target.name) {
				return;
			}
			if (target.name === 'quantity' || (target.classList && target.classList.contains('qty'))) {
				schedule();
			}
		});
		form.addEventListener('input', function (event) {
			var target = event.target;
			if (!target || !target.name) {
				return;
			}
			if (target.name === 'quantity' || (target.classList && target.classList.contains('qty'))) {
				schedule();
			}
		});
	}

	function currentPayload(root) {
		var loc = root.querySelector('[data-cetech-de-matching-location]') || root;
		var checked = root.querySelector('input[name="cetech_de_delivery_option_key"]:checked:not([disabled])');
		var choiceSwitch = root.querySelector('[data-cetech-de-choice-switch]:checked');
		return {
			matching_location: withArea(loc, {
				country: fieldValue(loc, 'cetech_de_matching_country'),
				state: fieldValue(loc, 'cetech_de_matching_state'),
				city: fieldValue(loc, 'cetech_de_matching_city'),
				postcode: fieldValue(loc, 'cetech_de_matching_postcode'),
				canonical_location_key: fieldValue(loc, 'cetech_de_matching_location_key')
			}),
			display_key: checked ? String(checked.value || '') : '',
			fulfilment_choice: choiceSwitch
				? String(choiceSwitch.value || '')
				: (checked && checked.closest('[data-cetech-de-choice-panel]')
					? String(checked.closest('[data-cetech-de-choice-panel]').getAttribute('data-cetech-de-choice-panel') || '')
					: '')
		};
	}

	function ensurePayloadInput(root) {
		var input = root.querySelector('[data-cetech-de-pdp-context]');
		if (input) {
			return input;
		}
		var config = window.cetechDeMatchingLocation || {};
		input = document.createElement('input');
		input.type = 'hidden';
		input.name = config.contextField || 'cetech_de_pdp_context';
		input.setAttribute('data-cetech-de-pdp-context', '1');
		input.autocomplete = 'off';
		root.appendChild(input);
		return input;
	}

	function writePayload(root) {
		if (!root) {
			return;
		}
		ensurePayloadInput(root).value = JSON.stringify(currentPayload(root));
	}

	function prepareSubmit(root) {
		var checked = root.querySelector('input[name="cetech_de_delivery_option_key"]:checked');
		if (checked) {
			checked.disabled = false;
		}
		writePayload(root);
	}

	function setPanelActive(root, choice) {
		var panels = root.querySelectorAll('[data-cetech-de-choice-panel]');
		Array.prototype.forEach.call(panels, function (panel) {
			var active = panel.getAttribute('data-cetech-de-choice-panel') === choice;
			var radios = panelRadios(panel).filter(function (input) {
				return input.getAttribute('data-cetech-de-choice-switch') !== '1';
			});

			if (active) {
				panel.hidden = false;
				radios.forEach(function (input) {
					input.disabled = false;
					input.required = true;
				});
				if (!radios.some(function (input) { return input.checked; })) {
					if (radios.length === 1) {
						radios[0].checked = true;
						root.removeAttribute('data-cetech-de-changing');
					}
				}
			} else {
				panel.hidden = true;
				radios.forEach(function (input) {
					input.checked = false;
					input.disabled = true;
					input.required = false;
				});
			}
		});
		writePayload(root);
		toggleLocationPanel(root, choice);
		dismissStaleSelectionNotices(root);
		syncSelectionLine(root);
	}

	function toggleLocationPanel(root, choice) {
		root.setAttribute('data-cetech-de-active-choice', choice || '');
		var locationPanel = root.querySelector('[data-cetech-de-location-panel]');
		if (locationPanel) {
			locationPanel.hidden = choice !== 'delivery';
		}
		startDefaultPlace(root);
	}

	/** The fields hold the shop's default country, not a place this shopper has chosen or saved. */
	function holdsDefaultPlace(locationRoot) {
		return locationRoot.getAttribute('data-cetech-de-default-place') === '1';
	}

	/**
	 * The page opens with the shop's country already chosen. Its regions and prices are asked for once,
	 * when the location fields first show, so that a shopper who only looks around costs no request.
	 */
	function startDefaultPlace(root) {
		var locationRoot = root.querySelector('[data-cetech-de-default-place]');
		var panel = root.querySelector('[data-cetech-de-location-panel]');
		if (!locationRoot || !panel || panel.hidden) {
			return;
		}
		if (locationRoot.getAttribute('data-cetech-de-cascade') !== '1' || locationRoot.getAttribute('data-cetech-de-place-started') === '1') {
			return;
		}
		if (locationRoot.getAttribute('data-cetech-de-restored')) {
			// A remembered place asks for its prices once. Its region list waits until "Change".
			if (locationRoot.getAttribute('data-cetech-de-restored') === '1') {
				locationRoot.setAttribute('data-cetech-de-restored', 'used');
				locationRoot.dispatchEvent(new window.Event('cetech-de-place-restored'));
			}
			return;
		}
		locationRoot.setAttribute('data-cetech-de-place-started', '1');
		locationRoot.dispatchEvent(new window.Event('cetech-de-place-start'));
	}

	/** The fields of a remembered place are about to be used, so their lists are loaded now. */
	function openRestoredPlace(root) {
		var locationRoot = root.querySelector('[data-cetech-de-restored]');
		if (locationRoot) {
			locationRoot.removeAttribute('data-cetech-de-restored');
			startDefaultPlace(root);
		}
	}

	/*
	 * The last place, kept in this browser for the next product. Product pages can come from a page
	 * cache, which is the same for everybody, so the server cannot always print it. Region, town and
	 * area only, never a street or a name. A place the server did print is the newer one and wins.
	 */

	var PLACE_STORE = 'cetech_de_place';
	var PLACE_DAYS = 90;
	var heldPlace = null;

	/*
	 * A saved place belongs to an account. Once nobody is signed in on this device, the area it left
	 * here is forgotten, so that the next person doesn't start with it.
	 */
	var OWN_PLACE = 'cetech_de_place_own';

	function markOwnPlace() {
		try {
			window.localStorage.setItem(OWN_PLACE, '1');
		} catch (e) {
			/* nothing is kept then */
		}
	}

	function forgetOwnPlace() {
		try {
			if (window.localStorage.getItem(OWN_PLACE) && !document.body.classList.contains('logged-in')) {
				window.localStorage.removeItem(OWN_PLACE);
				window.localStorage.removeItem(PLACE_STORE);
			}
		} catch (e) {
			/* nothing was kept */
		}
	}

	function rememberedPlace() {
		forgetOwnPlace();
		var place = heldPlace;
		try {
			place = JSON.parse(window.localStorage.getItem(PLACE_STORE) || 'null') || place;
		} catch (e) {
			/* storage is switched off: this page's own memory is all there is */
		}
		if (!place || typeof place !== 'object' || !place.savedAt || Date.now() - place.savedAt > PLACE_DAYS * 86400000) {
			return {};
		}
		return place;
	}

	function keepPlace(changes) {
		var place = Object.assign({}, rememberedPlace(), changes, { savedAt: Date.now() });
		heldPlace = place;
		try {
			window.localStorage.setItem(PLACE_STORE, JSON.stringify(place));
		} catch (e) {
			/* full or switched off */
		}
	}

	/** Called when the server has given prices for the place in the fields. */
	function rememberPlace(root) {
		var place = currentPayload(root).matching_location;
		if (!place.country || !place.city) {
			return;
		}
		var region = root.querySelector('[name="cetech_de_matching_state"]');
		var chosen = region && region.options && region.selectedIndex >= 0 ? region.options[region.selectedIndex] : null;
		place.region_name = chosen && chosen.value ? textOf(chosen) : '';
		place.region_key = chosen ? chosen.getAttribute('data-location-key') || '' : '';
		keepPlace({ location: place });
	}

	function fillPlace(locationRoot, place) {
		var country = locationRoot.querySelector('[name="cetech_de_matching_country"]');
		if (!country) {
			return false;
		}
		if (country.tagName === 'SELECT') {
			if (!Array.prototype.some.call(country.options, function (option) { return option.value === place.country; })) {
				return false;
			}
			country.value = place.country;
		} else if (country.value !== place.country) {
			return false;
		}
		var region = locationRoot.querySelector('[name="cetech_de_matching_state"]');
		if (region && place.state) {
			if (region.tagName === 'SELECT' && !Array.prototype.some.call(region.options, function (option) { return option.value === place.state; })) {
				var option = document.createElement('option');
				option.value = place.state;
				option.setAttribute('data-location-key', place.region_key || '');
				option.textContent = place.region_name || place.state;
				region.appendChild(option);
			}
			region.value = place.state;
			if (region.tagName !== 'SELECT') {
				region.setAttribute('data-location-key', place.region_key || '');
			}
		}
		[['city', 'city'], ['postcode', 'postcode'], ['location_key', 'canonical_location_key'], ['area', 'area'], ['area_key', 'area_key']].forEach(function (pair) {
			var field = locationRoot.querySelector('[name="cetech_de_matching_' + pair[0] + '"]');
			if (field) {
				field.value = String(place[pair[1]] || '');
			}
		});
		return true;
	}

	/** Once per page: the last place, and Delivery when that is what the shopper chose last. */
	function restorePlace(root) {
		var locationRoot = root.querySelector('[data-cetech-de-matching-location]');
		if (!locationRoot || root.getAttribute('data-cetech-de-remembered') === '1') {
			return;
		}
		root.setAttribute('data-cetech-de-remembered', '1');
		var last = rememberedPlace();
		if (holdsDefaultPlace(locationRoot) && last.location && fillPlace(locationRoot, last.location)) {
			locationRoot.setAttribute('data-cetech-de-default-place', '0');
			locationRoot.setAttribute('data-cetech-de-restored', '1');
			Array.prototype.forEach.call(locationRoot.querySelectorAll('[data-cetech-de-reveal]'), function (node) {
				var control = node.querySelector('select, input:not([type="hidden"])');
				node.hidden = !(control && control.value);
			});
			if (last.choice === 'delivery') {
				root.setAttribute('data-cetech-de-restoring', '1');
			}
		}
		if (last.choice !== 'delivery' || holdsDefaultPlace(locationRoot) || !fieldValue(locationRoot, 'cetech_de_matching_city')) {
			return;
		}
		if (!root.getAttribute('data-cetech-de-active-choice')) {
			root.setAttribute('data-cetech-de-active-choice', 'delivery');
		}
		var delivery = root.querySelector('[data-cetech-de-choice-switch][value="delivery"]:not([disabled])');
		if (delivery && !root.querySelector('[data-cetech-de-choice-switch]:checked')) {
			delivery.checked = true;
		} else if (!delivery) {
			root.removeAttribute('data-cetech-de-restoring');
		}
		preferLastOption(root);
	}

	/**
	 * Puts a saved place of the customer into the fields and asks for its prices. Words the customer
	 * typed are replaced, so this is only for a place they picked themselves.
	 */
	function choosePlace(root, place) {
		var locationRoot = root.querySelector('[data-cetech-de-matching-location]');
		if (!locationRoot || !fillPlace(locationRoot, Object.assign({ region_name: place.region }, place))) {
			return false;
		}
		if (holdsDefaultPlace(locationRoot)) {
			locationRoot.setAttribute('data-cetech-de-default-place', '0');
			if (locationRoot.getAttribute('data-cetech-de-place-started') !== '1') {
				locationRoot.setAttribute('data-cetech-de-restored', 'used');
			}
		}
		Array.prototype.forEach.call(locationRoot.querySelectorAll('[data-cetech-de-reveal]'), function (node) {
			var control = node.querySelector('select, input:not([type="hidden"])');
			node.hidden = !(control && control.value);
		});
		markOwnPlace();
		root.removeAttribute('data-cetech-de-changing');
		locationRoot.dispatchEvent(new window.Event('change'));
		return true;
	}

	function optionLabel(input) {
		var card = input.closest('.cetech-de-delivery-option');
		return textOf(card ? card.querySelector('.cetech-de-delivery-option__label') : null);
	}

	/** The option chosen last ("Next day") stays the chosen one where this product has it too. */
	function preferLastOption(root) {
		var label = rememberedPlace().option;
		var panel = label ? root.querySelector('[data-cetech-de-choice-panel="delivery"]') : null;
		if (!panel || panel.hidden) {
			return;
		}
		var same = Array.prototype.filter.call(panel.querySelectorAll('input[name="cetech_de_delivery_option_key"]'), function (input) {
			return optionLabel(input) === label;
		});
		if (same.length === 1) {
			same[0].checked = true;
		}
	}

	/** What the page does with every answer about a place, for products with and without options. */
	function placeAnswered(root, data) {
		root.removeAttribute('data-cetech-de-restoring');
		var locationRoot = root.querySelector('[data-cetech-de-matching-location]');
		if (!locationRoot) {
			return;
		}
		var level = data.status === 'need_precision' && data.precision ? String(data.precision.required_level || '') : '';
		if (level === 'region' || level === 'locality' || level === 'area') {
			setReveal(locationRoot, level, true);
		}
		if (data.status === 'ok') {
			preferLastOption(root);
			rememberPlace(root);
		} else {
			openRestoredPlace(root);
		}
		showBasketNote(root, data.basket || null, data.locality || '');
	}

	/** Says that the basket goes elsewhere, and offers to bring it along. */
	function showBasketNote(root, basket, place) {
		var note = root.querySelector('[data-cetech-de-basket-note]');
		var i18n = (window.cetechDeMatchingLocation || {}).i18n || {};
		if (!basket || !basket.place || !i18n.basketElsewhere) {
			if (note) {
				note.parentNode.removeChild(note);
			}
			return;
		}
		var key = basket.place + '|' + place;
		if (note && note.getAttribute('data-cetech-de-basket-note') === key) {
			return;
		}
		if (note) {
			note.parentNode.removeChild(note);
		}
		note = document.createElement('div');
		note.className = 'cetech-de-basket-note';
		note.setAttribute('data-cetech-de-basket-note', key);
		var says = document.createElement('p');
		says.setAttribute('role', 'status');
		says.textContent = String(i18n.basketElsewhere).replace('%s', function () { return basket.place; });
		var label = document.createElement('label');
		var box = document.createElement('input');
		box.type = 'checkbox';
		box.name = 'cetech_de_move_basket';
		box.value = '1';
		box.checked = true;
		label.appendChild(box);
		label.appendChild(document.createTextNode(' ' + String(i18n.basketMove || '').replace('%s', function () { return place; })));
		var effect = document.createElement('p');
		effect.className = 'cetech-de-basket-note__effect';
		function explain() {
			effect.textContent = (box.checked ? i18n.basketMoveOn : i18n.basketMoveOff) || '';
		}
		box.addEventListener('change', function (event) {
			event.stopPropagation();
			explain();
		});
		explain();
		note.appendChild(says);
		note.appendChild(label);
		note.appendChild(effect);
		root.appendChild(note);
	}

	/** Takes the prices of the earlier place away. The pickup choices stay: they need no place. */
	function dropDeliveryOptions(root) {
		var optionsEl = root.querySelector('[data-cetech-de-options]');
		var panel = optionsEl ? optionsEl.querySelector('[data-cetech-de-choice-panel="delivery"]') : null;
		if (!panel) {
			if (optionsEl && !optionsEl.querySelector('[data-cetech-de-choice-panel]')) {
				optionsEl.innerHTML = '';
			}
			return;
		}
		panel.setAttribute('data-cetech-de-locality', '');
		Array.prototype.forEach.call(panel.querySelectorAll('.cetech-de-delivery-option, .cetech-de-delivery-option-group__heading'), function (node) {
			node.parentNode.removeChild(node);
		});
	}

	/** What is still missing of the place, as far as the page can tell: '' when it is complete or unknown. */
	function missingPart(locationRoot) {
		// A stored page from before the area field can't ask for an area; the server knows that too.
		if (locationRoot.getAttribute('data-cetech-de-asks-area') !== '1' || !locationRoot.querySelector('[name="cetech_de_matching_area"]')) {
			return '';
		}
		var region = locationRoot.querySelector('[data-cetech-de-reveal="region"]');
		var hasRegion = !region || region.hidden || !!fieldValue(locationRoot, 'cetech_de_matching_state');
		if (!fieldValue(locationRoot, 'cetech_de_matching_city').trim()) {
			// Without a region field on screen, the town is next only when it's on screen: before that, the list of regions is still on its way.
			var town = locationRoot.querySelector('[data-cetech-de-reveal="locality"]');
			return region && region.hidden ? (town && !town.hidden ? 'locality' : 'region') : (hasRegion ? 'locality' : 'region');
		}
		if (!hasRegion) {
			return 'region';
		}
		return fieldValue(locationRoot, 'cetech_de_matching_area').trim() ? '' : 'area';
	}

	/**
	 * Half a place has no price, and the server would only say so. The page says it itself, which
	 * saves a request at every step. False when the server has to be asked.
	 */
	function askForRest(root) {
		var locationRoot = root.querySelector('[data-cetech-de-matching-location]');
		var missing = locationRoot && root.querySelector('[data-cetech-de-choice-switch]') ? missingPart(locationRoot) : '';
		if (!missing) {
			return false;
		}
		var i18n = (window.cetechDeMatchingLocation || {}).i18n || {};
		var status = root.querySelector('[data-cetech-de-status]');
		if (status) {
			status.textContent = { region: i18n.needPrecisionRegion, locality: i18n.needPrecision, area: i18n.needPrecisionArea }[missing] || '';
		}
		if (missing === 'area') {
			setReveal(locationRoot, 'area', true);
		}
		root.removeAttribute('data-cetech-de-restoring');
		dropDeliveryOptions(root);
		showBasketNote(root, null, '');
		writePayload(root);
		syncSelectionLine(root);
		setOptionsLoading(root, false, true);
		return true;
	}

	function moveBasket(root) {
		var box = root.querySelector('input[name="cetech_de_move_basket"]');
		return !!(box && box.checked && root.getAttribute('data-cetech-de-active-choice') === 'delivery');
	}

	function textOf(node) {
		return node ? String(node.textContent || '').replace(/\s+/g, ' ').trim() : '';
	}

	function selectionLineText(root, radio, config) {
		var i18n = (config && config.i18n) || {};
		var card = radio.closest ? radio.closest('.cetech-de-delivery-option') : null;
		var panel = radio.closest ? radio.closest('[data-cetech-de-choice-panel]') : null;
		var choice = panel
			? String(panel.getAttribute('data-cetech-de-choice-panel') || '')
			: (card ? String(card.getAttribute('data-cetech-de-choice') || '') : '');
		var label = textOf(card ? card.querySelector('.cetech-de-delivery-option__label') : null);
		var estimate = textOf(card ? card.querySelector('.cetech-de-delivery-option__estimate') : null);
		var priceEl = card ? card.querySelector('.cetech-de-delivery-option__price') : null;
		var price = priceEl ? String(priceEl.getAttribute('data-cetech-de-price') || textOf(priceEl)) : '';
		var parts = [];
		if (choice === 'store_pickup') {
			parts.push(label ? String(i18n.pickupAt || 'Store Pickup — %s').replace('%s', label) : (i18n.storePickup || 'Store Pickup'));
			if (estimate) {
				parts.push(estimate);
			}
			parts.push(price || i18n.free || 'Free');
		} else {
			parts.push(label || i18n.delivery || 'Delivery');
			var locality = panel ? String(panel.getAttribute('data-cetech-de-locality') || '') : '';
			if (locality) {
				parts.push(locality);
			}
			if (estimate) {
				// The card of a product with sizes says "Estimated delivery:" first; the short line never does.
				parts.push(withoutEstimateLabel(estimate, config));
			}
			if (price) {
				parts.push(price);
			}
		}
		return parts.join(' · ');
	}

	function ensureSelectionLine(root) {
		var line = root.querySelector('[data-cetech-de-selection-line]');
		if (line) {
			return line;
		}
		var config = window.cetechDeMatchingLocation || {};
		line = document.createElement('div');
		line.className = 'cetech-de-delivery-selection';
		line.setAttribute('data-cetech-de-selection-line', '1');
		line.hidden = true;
		var text = document.createElement('span');
		text.className = 'cetech-de-delivery-selection__text';
		text.setAttribute('data-cetech-de-selection-text', '1');
		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'cetech-de-delivery-selection__change';
		button.setAttribute('data-cetech-de-change', '1');
		button.textContent = (config.i18n && config.i18n.change) || 'Change';
		line.appendChild(text);
		line.appendChild(document.createTextNode(' '));
		line.appendChild(button);
		var legend = root.querySelector('legend');
		// On products with options the title sits in a fieldset inside the root.
		if (legend && (legend.parentNode === root || legend.classList.contains('cetech-de-delivery-selector__title'))) {
			legend.parentNode.insertBefore(line, legend.nextSibling);
		} else {
			root.insertBefore(line, root.firstChild);
		}
		return line;
	}

	/** The customer is typing a town or postcode; closing the chooser now would take the field away. */
	function typingLocation(root) {
		var panel = root.querySelector('[data-cetech-de-location-panel]');
		var active = document.activeElement;
		return !!(panel && active && active.tagName === 'INPUT' && panel.contains(active));
	}

	function syncSelectionLine(root) {
		if (!root) {
			return;
		}
		var config = window.cetechDeMatchingLocation || {};
		var checked = root.querySelector('input[name="cetech_de_delivery_option_key"]:checked:not([disabled])');
		var line = ensureSelectionLine(root);
		var text = line.querySelector('[data-cetech-de-selection-text]');
		if (!checked || root.getAttribute('data-cetech-de-changing') === '1' || typingLocation(root)) {
			root.removeAttribute('data-cetech-de-collapsed');
			line.hidden = true;
			if (text && !checked) {
				text.textContent = '';
			}
			return;
		}
		if (text) {
			text.textContent = selectionLineText(root, checked, config);
		}
		line.hidden = false;
		root.setAttribute('data-cetech-de-collapsed', '1');
	}

	function expandChooser(root) {
		openRestoredPlace(root);
		root.setAttribute('data-cetech-de-changing', '1');
		root.removeAttribute('data-cetech-de-collapsed');
		var line = root.querySelector('[data-cetech-de-selection-line]');
		if (line) {
			line.hidden = true;
		}
		var focusTarget = root.querySelector('[data-cetech-de-choice-switch]:checked') ||
			root.querySelector('[data-cetech-de-choice-switch]:not([disabled])') ||
			root.querySelector('input[name="cetech_de_delivery_option_key"]:checked');
		if (focusTarget && typeof focusTarget.focus === 'function') {
			focusTarget.focus();
		}
	}

	function bindSelectionLine(root) {
		if (root.getAttribute('data-cetech-de-line-bound') === '1') {
			return;
		}
		root.setAttribute('data-cetech-de-line-bound', '1');
		function onOptionInteraction(event) {
			var target = event.target;
			if (!target || target.name !== 'cetech_de_delivery_option_key') {
				return;
			}
			if (target.disabled || !target.checked) {
				return;
			}
			root.removeAttribute('data-cetech-de-changing');
			if (event.type === 'change' && root.getAttribute('data-cetech-de-active-choice') === 'delivery') {
				keepPlace({ option: optionLabel(target) });
			}
			writePayload(root);
			syncSelectionLine(root);
		}
		root.addEventListener('change', onOptionInteraction);
		root.addEventListener('change', function () { clearAsk(root); });
		root.addEventListener('click', function (event) {
			var change = event.target && event.target.closest ? event.target.closest('[data-cetech-de-change]') : null;
			if (change && root.contains(change)) {
				event.preventDefault();
				expandChooser(root);
				return;
			}
			onOptionInteraction(event);
		});
	}

	function dismissStaleSelectionNotices(root) {
		var checked = root.querySelector('input[name="cetech_de_delivery_option_key"]:checked:not([disabled])');
		if (!checked) {
			return;
		}
		var notices = document.querySelectorAll('.woocommerce-error, .woocommerce-NoticeGroup .wc-block-components-notice-banner.is-error');
		Array.prototype.forEach.call(notices, function (notice) {
			var text = (notice.textContent || '').toLowerCase();
			if (
				text.indexOf('please select a delivery option') !== -1 ||
				text.indexOf('please enter a delivery location') !== -1
			) {
				notice.hidden = true;
			}
		});
	}

	/**
	 * Moves the freshly rendered switch, with its notes, in front of the location fields. It replaces
	 * the switch placed there earlier and keeps keyboard focus on it. Without location fields the
	 * switch stays where it was rendered.
	 */
	function placeChoiceFirst(root) {
		var panel = root.querySelector('[data-cetech-de-location-panel]');
		var optionsEl = root.querySelector('[data-cetech-de-options]');
		var fresh = optionsEl ? optionsEl.querySelector('.cetech-de-fulfilment-choice') : null;
		if (!panel || !panel.parentNode || !fresh) {
			return;
		}
		var slot = root.querySelector('[data-cetech-de-choice-slot]');
		if (!slot) {
			slot = document.createElement('div');
			slot.className = 'cetech-de-fulfilment-choice-slot';
			slot.setAttribute('data-cetech-de-choice-slot', '1');
			panel.parentNode.insertBefore(slot, panel);
		}
		var active = document.activeElement;
		var focused = active && slot.contains(active) ? String(active.value || '') : '';
		var notes = optionsEl.querySelectorAll('[data-cetech-de-choice-note]');
		slot.innerHTML = '';
		slot.appendChild(fresh);
		Array.prototype.forEach.call(notes, function (note) {
			slot.appendChild(note);
		});
		if (focused) {
			Array.prototype.forEach.call(slot.querySelectorAll('[data-cetech-de-choice-switch]'), function (input) {
				if (input.value === focused && !input.disabled) {
					input.focus();
				}
			});
		}
	}

	function bind(root) {
		if (!root) {
			return;
		}

		bridgeForm(root);
		placeChoiceFirst(root);
		restorePlace(root);

		var switches = root.querySelectorAll('[data-cetech-de-choice-switch]');
		if (switches.length && root.getAttribute('data-cetech-de-switch-bound') !== '1') {
			Array.prototype.forEach.call(switches, function (input) {
				input.addEventListener('change', function () {
					if (!input.checked) {
						return;
					}
					keepPlace({ choice: String(input.value || '') });
					setPanelActive(root, input.value);
				});
			});

			var current = root.querySelector('[data-cetech-de-choice-switch]:checked');
			setPanelActive(root, current ? current.value : '');
			root.setAttribute('data-cetech-de-switch-bound', '1');
		}

		bindSelectionLine(root);
		bindLocation(root);
		bindCascade(root);
		bindFormSubmit(root);
		writePayload(root);
		dismissStaleSelectionNotices(root);
		syncSelectionLine(root);
		startDefaultPlace(root);
	}

	function bindAll(scope) {
		var root = scope || document;
		var nodes = root.querySelectorAll ? root.querySelectorAll('[data-cetech-de-selector]') : [];
		Array.prototype.forEach.call(nodes, bind);
		if (root.getAttribute && root.getAttribute('data-cetech-de-selector')) {
			bind(root);
		}
	}

	function bindFormSubmit(root) {
		var form = (root.closest ? root.closest('form.cart, form.variations_form, form') : null) || bridgedForm(root);
		if (!form || form.getAttribute('data-cetech-de-pdp-submit') === '1') {
			return;
		}
		form.addEventListener('submit', function () {
			var selector = closestSelector(root) || root;
			prepareSubmit(selector);
		});
		form.setAttribute('data-cetech-de-pdp-submit', '1');
	}

	/*
	 * "Add to cart" pressed while the options for a new place, size or quantity are still loading.
	 * The server would refuse it and the page would come back without the place, so the press waits.
	 */

	var HOLD_LIMIT = 15000;
	var heldPress = null;
	var releasing = false;

	function setOptionsLoading(root, loading, answered) {
		if (!root) {
			return;
		}
		root.setAttribute('data-cetech-de-options-loading', loading ? '1' : '0');
		if (!loading && heldPress && heldPress.root === root) {
			settlePress(!!answered);
		}
	}

	function selectorsOf(form) {
		var roots = Array.prototype.slice.call(form.querySelectorAll('[data-cetech-de-selector]'));
		if (form.id) {
			roots = roots.concat(Array.prototype.filter.call(document.querySelectorAll('[data-cetech-de-form-owner]'), function (root) {
				return root.getAttribute('data-cetech-de-form-owner') === form.id;
			}));
		}
		return roots;
	}

	function loadingSelectorOf(form) {
		return selectorsOf(form).filter(function (root) {
			return root.getAttribute('data-cetech-de-options-loading') === '1';
		})[0] || null;
	}

	function checkedOption(root) {
		return root.querySelector('input[name="cetech_de_delivery_option_key"]:checked:not([disabled])');
	}

	/*
	 * The button can move between pressing and letting go: the options reload when the shopper leaves a
	 * field to press it. The browser then gives the click to what holds the button, and nothing happens.
	 */

	var STILL = 10; // Pixels a finger or mouse may move and still mean a press.
	var pointedAt = null;

	function rememberPointer(event) {
		var button = event.target && event.target.closest ? event.target.closest('.single_add_to_cart_button') : null;
		pointedAt = button && event.isPrimary !== false && !event.button ? { button: button, x: event.clientX, y: event.clientY } : null;
	}

	/** The button the shopper pressed, when it moved away before they let go. */
	function movedButton(event) {
		var pointed = pointedAt;
		pointedAt = null;
		if (!pointed || !event.target || event.target === pointed.button || !event.target.contains || !event.target.contains(pointed.button)) {
			return null;
		}
		return Math.abs(event.clientX - pointed.x) <= STILL && Math.abs(event.clientY - pointed.y) <= STILL ? pointed.button : null;
	}

	function holdPress(event) {
		var moved = movedButton(event);
		if (moved) {
			event.preventDefault();
			event.stopImmediatePropagation();
			moved.click();
			return;
		}
		var button = !releasing && event.target && event.target.closest
			? event.target.closest('button, input[type="submit"], .single_add_to_cart_button')
			: null;
		var form = button ? button.form || button.closest('form') : null;
		if (!form || button.disabled || button.classList.contains('disabled') || button.closest('[data-cetech-de-selector]')) {
			return;
		}
		if (button.type !== 'submit' && !button.classList.contains('single_add_to_cart_button')) {
			return;
		}
		var root = loadingSelectorOf(form);
		if (!root) {
			root = selectorsOf(form).filter(needsChoice)[0];
			if (root) {
				event.preventDefault();
				event.stopImmediatePropagation();
				askForChoice(root);
			}
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation();
		if (heldPress) {
			return;
		}
		var checked = checkedOption(root);
		button.setAttribute('aria-busy', 'true');
		button.classList.add('loading');
		heldPress = {
			root: root,
			button: button,
			before: checked ? checked.value : '',
			// A server that never answers must not block the purchase.
			timer: window.setTimeout(function () { settlePress(false); }, HOLD_LIMIT)
		};
	}

	/** Goes on with the held press, unless the shopper has something to read or choose first. */
	function settlePress(answered) {
		var held = heldPress;
		if (!held) {
			return;
		}
		heldPress = null;
		window.clearTimeout(held.timer);
		held.button.removeAttribute('aria-busy');
		held.button.classList.remove('loading');

		if (answered && !readyToAdd(held)) {
			return;
		}
		if (!document.contains(held.button)) {
			return;
		}
		releasing = true;
		try {
			held.button.click();
		} finally {
			releasing = false;
		}
	}

	function readyToAdd(held) {
		var root = held.root;
		var status = root.querySelector('[data-cetech-de-status]');
		var checked = checkedOption(root);
		var offered = root.querySelectorAll('input[name="cetech_de_delivery_option_key"]:not([disabled])').length;
		var asks = !!root.querySelector('[data-cetech-de-choice-switch]') || !!(status && status.textContent);
		if (checked ? offered < 2 || checked.value === held.before : !asks) {
			return true;
		}
		if (status && !status.textContent) {
			var i18n = (window.cetechDeMatchingLocation || {}).i18n || {};
			var needsPlace = !offered && root.getAttribute('data-cetech-de-active-choice') === 'delivery';
			status.textContent = (needsPlace ? i18n.needLocation : i18n.choose) || ((window.cetechDeVariableDelivery || {}).i18n || {}).choose || '';
		}
		if (checked) {
			expandChooser(root);
		} else if (needsChoice(root)) {
			askForChoice(root);
			return false;
		}
		if (root.scrollIntoView) {
			root.scrollIntoView({ block: 'nearest' });
		}
		return false;
	}

	/*
	 * "Add to cart" pressed with nothing chosen. The server refuses it, but its message stands at the
	 * top of the page, out of sight of the button. So the page says it above the button and goes to the
	 * field that is missing. Only when this selector offers a choice the shopper can see and make;
	 * in every other case the server answers, as it does without JavaScript.
	 */

	function isShown(node) {
		return !!node && node.getClientRects().length > 0;
	}

	function needsChoice(root) {
		if (checkedOption(root) || root.getAttribute('data-cetech-de-no-delivery') === '1' || !isShown(root)) {
			return false;
		}
		return !!root.querySelector('[data-cetech-de-choice-switch]:not([disabled])');
	}

	function askForChoice(root) {
		var i18n = (window.cetechDeMatchingLocation || {}).i18n || {};
		var choice = root.querySelector('[data-cetech-de-choice-switch]:checked');
		var target = choice
			? root.querySelector('input[name="cetech_de_delivery_option_key"]:not([disabled])')
			: root.querySelector('[data-cetech-de-choice-switch]:not([disabled])');
		var needsPlace = false;
		if (!target) {
			var fields = ['country', 'state', 'city', 'area'].map(function (name) {
				return root.querySelector('[name="cetech_de_matching_' + name + '"]');
			}).filter(isShown);
			var empty = fields.filter(function (field) { return !field.value; })[0];
			needsPlace = !!empty;
			target = empty || fields[fields.length - 1] || choice;
		}

		sayAboveButton(root, (needsPlace ? i18n.enterLocation : i18n.selectOption) || '');

		if (target.scrollIntoView) {
			// Not under a theme's fixed header or bar.
			target.scrollIntoView({ block: 'center' });
		}
		target.focus({ preventScroll: true });
	}

	function sayAboveButton(root, text) {
		clearAsk(root);
		var message = document.createElement('p');
		message.className = 'cetech-de-delivery-selector__ask';
		message.setAttribute('data-cetech-de-ask', '1');
		message.setAttribute('role', 'alert');
		message.textContent = text;
		root.appendChild(message);
		return message;
	}

	/*
	 * A theme can add to the cart in the background. A refusal then comes without a new page, and the
	 * theme puts it at the top, often out of sight of the button. So it is said above the button too.
	 */

	function isOnScreen(node) {
		var box = node.getBoundingClientRect();
		return isShown(node) && box.bottom > 0 && box.top < (window.innerHeight || 0);
	}

	function showRefusal(event, xhr, settings) {
		var sent = settings && typeof settings.data === 'string' ? settings.data : '';
		var notices = xhr && xhr.responseJSON ? xhr.responseJSON.notices : '';
		var product = /(?:^|&)add-to-cart=(\d+)/.exec(sent);
		if (!product || sent.indexOf('cetech_de_') < 0 || typeof notices !== 'string') {
			return;
		}
		var root = Array.prototype.filter.call(document.querySelectorAll('[data-cetech-de-selector]'), function (one) {
			return one.getAttribute('data-product-id') === product[1] && isShown(one);
		})[0];
		if (!root) {
			return;
		}
		clearAsk(root);
		var errors = '.woocommerce-error, .is-error';
		var error = new window.DOMParser().parseFromString(notices, 'text/html').querySelector(errors);
		var text = error ? error.textContent.replace(/\s+/g, ' ').trim() : '';
		var seen = Array.prototype.some.call(document.querySelectorAll(errors), function (one) {
			return isOnScreen(one) && one.textContent.replace(/\s+/g, ' ').trim() === text;
		});
		if (!text || seen) {
			return;
		}
		var message = sayAboveButton(root, text);
		if (message.scrollIntoView && !isOnScreen(message)) {
			message.scrollIntoView({ block: 'center' });
		}
	}

	function clearAsk(root) {
		var message = root.querySelector('[data-cetech-de-ask]');
		if (message) {
			message.parentNode.removeChild(message);
		}
	}

	function bindLocation(root) {
		if (!root || root.getAttribute('data-cetech-de-location-bound') === '1') {
			return;
		}

		if (root.getAttribute('data-cetech-de-variable-selector')) {
			root.setAttribute('data-cetech-de-location-bound', '1');
			return;
		}

		var locationRoot = root.querySelector('[data-cetech-de-matching-location]');
		var config = window.cetechDeMatchingLocation;
		if (!locationRoot || !config || !config.ajaxUrl) {
			if (locationRoot) {
				root.setAttribute('data-cetech-de-location-bound', '1');
			}
			return;
		}

		var timer = null;
		var requestToken = 0;
		var askedFor = null; // The last question, while its answer is on the way or on the page.
		root.setAttribute('data-cetech-de-options-loading', '0');

		function schedule() {
			window.clearTimeout(timer);
			timer = window.setTimeout(fetchOptions, 280);
		}

		// Leaving a field also says "change", often because the shopper presses "Add to cart". The answer
		// for that place is there already, and loading it again would move the button under the pointer.
		locationRoot.addEventListener('change', function () {
			if (question().toString() !== askedFor) {
				fetchOptions();
			}
		});
		locationRoot.addEventListener('input', schedule);
		locationRoot.addEventListener('cetech-de-place-start', function () {
			if (holdsDefaultPlace(locationRoot)) {
				fetchOptions();
			}
		});
		locationRoot.addEventListener('cetech-de-place-restored', fetchOptions);
		bindQuantityRefresh(root, schedule);
		root.setAttribute('data-cetech-de-location-bound', '1');

		// Gate A 2.12: product HTML may be page-cached, so it keeps the M2 card. With promised dates on
		// (config.refreshOnLoad), ask once now when the page already holds a country; the AJAX payload
		// carries the promised window. With no location the server HTML stays as it is.
		// The default country alone waits for startDefaultPlace.
		// WordPress prints a true of the script settings as "1".
		if ((config.refreshOnLoad === true || config.refreshOnLoad === '1') && !holdsDefaultPlace(locationRoot) && !locationRoot.getAttribute('data-cetech-de-restored') && fieldValue(locationRoot, 'cetech_de_matching_country')) {
			fetchOptions();
		}

		function question() {
			var body = new window.URLSearchParams();
			body.set('action', config.action);
			body.set('nonce', config.nonce);
			body.set('product_id', String(config.productId || root.getAttribute('data-product-id') || '0'));
			body.set('variation_id', fieldValue(root, 'cetech_de_delivery_variation_id') || '0');
			body.set('country', fieldValue(locationRoot, 'cetech_de_matching_country'));
			body.set('state', fieldValue(locationRoot, 'cetech_de_matching_state'));
			body.set('city', fieldValue(locationRoot, 'cetech_de_matching_city'));
			body.set('postcode', fieldValue(locationRoot, 'cetech_de_matching_postcode'));
			body.set('location_key', fieldValue(locationRoot, 'cetech_de_matching_location_key'));
			var area = withArea(locationRoot, {});
			Object.keys(area).forEach(function (name) { body.set(name, area[name]); });
			body.set('quantity', String(productQuantity(root)));
			return body;
		}

		function fetchOptions() {
			window.clearTimeout(timer);
			var status = root.querySelector('[data-cetech-de-status]');
			var optionsEl = root.querySelector('[data-cetech-de-options]');
			var token = ++requestToken;
			if (askForRest(root)) {
				askedFor = null;
				return;
			}
			setOptionsLoading(root, true);
			if (status) {
				status.textContent = (config.i18n && config.i18n.loading) || '';
			}

			var body = question();
			askedFor = body.toString();

			requestOptions(config, body).then(function (payload) {
				if (token !== requestToken) {
					return;
				}
				var data = payload && payload.data ? payload.data : payload;
				if (!data) {
					throw new Error('empty');
				}
				if (status) {
					if (data.status === 'need_location') {
						status.textContent = '';
					} else {
						status.textContent = data.message || (data.status === 'need_precision' && config.i18n && config.i18n.needPrecision) || '';
					}
				}
				if (optionsEl) {
					// D2: the customer's choice survives an options refresh (switch, else the root's active choice).
					var previousChoice = '';
					var choiceSwitch = root.querySelector('[data-cetech-de-choice-switch]:checked');
					if (choiceSwitch) {
						previousChoice = String(choiceSwitch.value || '');
					} else {
						previousChoice = String(root.getAttribute('data-cetech-de-active-choice') || '');
					}
					var defaultKey = data.status === 'need_precision' ? '' : (data.default_key || '');
					optionsEl.innerHTML = renderOptionsHtml(data.options || [], defaultKey, config, data.locality || '', previousChoice, data);
					root.removeAttribute('data-cetech-de-switch-bound');
					bind(root);
					var radios = optionsEl.querySelectorAll('input[name="cetech_de_delivery_option_key"]:not([disabled])');
					if (data.status === 'need_precision') {
						Array.prototype.forEach.call(optionsEl.querySelectorAll('input[name="cetech_de_delivery_option_key"]'), function (input) {
							var panel = input.closest('[data-cetech-de-choice-panel]');
							if (panel && panel.getAttribute('data-cetech-de-choice-panel') === 'delivery') {
								input.checked = false;
							}
						});
					} else if (radios.length && !Array.prototype.some.call(radios, function (input) { return input.checked; })) {
						radios[0].checked = true;
						root.removeAttribute('data-cetech-de-changing');
					}
				}
				placeAnswered(root, data);
				writePayload(root);
				syncSelectionLine(root);
				setOptionsLoading(root, false, true);
			}).catch(function () {
				if (token !== requestToken) {
					return;
				}
				root.removeAttribute('data-cetech-de-restoring');
				openRestoredPlace(root);
				if (status) {
					status.textContent = (config.i18n && config.i18n.error) || '';
				}
				askedFor = null;
				setOptionsLoading(root, false, false);
			});
		}
	}

	/**
	 * Asks the server for this selector's options. With the embeds page store present (switch
	 * `enable_delivery_embeds`), the request is shared with the page's other delivery components and
	 * the new location is published to them; otherwise the product page's own endpoint is called.
	 */
	function requestOptions(config, body) {
		var store = window.CetechDeDeliveryStore;
		if (store && typeof store.request === 'function') {
			var location = {
				country: body.get('country') || '',
				state: body.get('state') || '',
				city: body.get('city') || '',
				postcode: body.get('postcode') || '',
				canonical_location_key: body.get('location_key') || '',
				area: body.get('area') || '',
				area_key: body.get('area_key') || ''
			};
			if (!body.has('area')) {
				location.no_area_field = true;
			}
			var params = {
				productId: body.get('product_id'),
				variationId: body.get('variation_id'),
				quantity: body.get('quantity'),
				location: location
			};
			var pending = store.request(params).then(function (data) {
				return { success: true, data: data };
			});
			if (typeof store.setLocation === 'function') {
				store.setLocation(location, { source: 'selector', productId: params.productId });
			}
			return pending;
		}
		return window.fetch(config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		}).then(function (response) {
			return response.json();
		});
	}

	function escapeHtml(value) {
		return String(value || '')
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;');
	}

	function fulfilmentCapabilities(root, data) {
		var hasDelivery = data && typeof data.has_delivery === 'boolean'
			? !!data.has_delivery
			: (root && root.getAttribute('data-cetech-de-has-delivery') === '1');
		var hasPickup = data && typeof data.has_pickup === 'boolean'
			? !!data.has_pickup
			: (root && root.getAttribute('data-cetech-de-has-pickup') === '1');
		if (root && data) {
			root.setAttribute('data-cetech-de-has-delivery', hasDelivery ? '1' : '0');
			root.setAttribute('data-cetech-de-has-pickup', hasPickup ? '1' : '0');
		}
		return { hasDelivery: !!hasDelivery, hasPickup: !!hasPickup };
	}

	function renderOptionsHtml(options, defaultKey, config, locality, preferredChoice, payload) {
		var delivery = [];
		var pickup = [];
		var i18n = (config && config.i18n) || {};
		var root = document.querySelector('[data-cetech-de-selector]');
		options.forEach(function (option) {
			if (!option || !option.is_available) {
				return;
			}
			if (option.fulfilment_choice === 'store_pickup') {
				pickup.push(option);
			} else if (option.estimate_text || option.estimate_line) {
				delivery.push(option);
			}
		});

		var caps = fulfilmentCapabilities(root, payload || {});
		var hasDelivery = caps.hasDelivery || delivery.length > 0;
		var hasPickup = caps.hasPickup || pickup.length > 0;
		var html = '';
		// D2 gate: the customer's own choice wins; otherwise only a lone valid choice is pre-selected.
		var active = '';
		if (preferredChoice === 'store_pickup' && hasPickup) {
			active = 'store_pickup';
		} else if (preferredChoice === 'delivery' && hasDelivery) {
			active = 'delivery';
		} else if (hasDelivery && !hasPickup) {
			active = 'delivery';
		} else if (hasPickup && !hasDelivery) {
			active = 'store_pickup';
		}
		if (hasDelivery || hasPickup) {
			html += '<div class="cetech-de-fulfilment-choice" role="radiogroup">';
			html += optionSwitch('delivery', i18n.delivery || 'Delivery', active === 'delivery', !hasDelivery);
			html += optionSwitch('store_pickup', i18n.storePickup || 'Store Pickup', active === 'store_pickup', !hasPickup);
			html += '</div>';
			if (!hasDelivery) {
				html += choiceNote('delivery', i18n.deliveryNotAvailable || 'Delivery is not available for this product');
			}
			if (!hasPickup) {
				html += choiceNote('store_pickup', i18n.pickupNotAvailable || 'Store pickup is not available for this product');
			}
		}

		if (hasDelivery) {
			html += '<div class="cetech-de-delivery-option-group" data-cetech-de-choice-panel="delivery" data-cetech-de-locality="' + escapeHtml(locality || '') + '"' + (active !== 'delivery' ? ' hidden' : '') + '>';
			html += '<p class="cetech-de-delivery-option-group__heading">' + escapeHtml(locality ? String(i18n.deliveryTo || 'Delivery to %s').replace('%s', function () { return locality; }) : (i18n.delivery || 'Delivery')) + '</p>';
			delivery.forEach(function (option) {
				html += radioOption(option, active === 'delivery' ? defaultKey : '', config);
			});
			html += '</div>';
		}

		if (hasPickup) {
			html += '<div class="cetech-de-delivery-option-group cetech-de-delivery-option-group--pickup" data-cetech-de-choice-panel="store_pickup"' + (active !== 'store_pickup' ? ' hidden' : '') + '>';
			html += '<p class="cetech-de-delivery-option-group__heading">' + escapeHtml(i18n.storePickup || 'Store Pickup') + '</p>';
			pickup.forEach(function (option) {
				html += radioOption(option, active === 'store_pickup' ? defaultKey : '', config);
			});
			html += '</div>';
		}

		return html;
	}

	function optionSwitch(value, label, checked, disabled) {
		var id = 'cetech-de-fulfilment-ui-' + value;
		return '<p class="cetech-de-fulfilment-choice__option' + (disabled ? ' cetech-de-fulfilment-choice__option--unavailable' : '') + '"><label for="' + id + '">' +
			'<input type="radio" name="cetech_de_fulfilment_ui" id="' + id + '" value="' + escapeHtml(value) + '" data-cetech-de-choice-switch="1"' +
			(checked && !disabled ? ' checked="checked"' : '') +
			(disabled ? ' disabled="disabled" aria-describedby="' + id + '-note"' : '') + ' /> ' +
			escapeHtml(label) + '</label></p>';
	}

	function choiceNote(value, text) {
		return '<p class="cetech-de-fulfilment-choice__note" id="cetech-de-fulfilment-ui-' + value + '-note" data-cetech-de-choice-note="1">' + escapeHtml(text) + '</p>';
	}

	function radioOption(option, defaultKey, config) {
		var checked = defaultKey !== '' && (option.display_key === defaultKey || option.is_default);
		var isPickup = option.fulfilment_choice === 'store_pickup';
		var title = option.delivery_offer_public_label || option.pickup_location_label || '';
		var price = formatPriceText(option, config);
		var rawPrice = option.price_text ? String(option.price_text) : (isPickup ? ((config && config.i18n && config.i18n.free) || 'Free') : '');
		var bodyHtml = '<span class="cetech-de-delivery-option__label">' + escapeHtml(title) + '</span>';
		if (isPickup) {
			if (option.pickup_location_label && option.pickup_location_label !== title) {
				bodyHtml += '<span class="cetech-de-delivery-option__meta">' + escapeHtml(option.pickup_location_label) + '</span>';
			}
			if (option.pickup_address) {
				bodyHtml += '<span class="cetech-de-delivery-option__meta">' + escapeHtml(option.pickup_address) + '</span>';
			}
			var ready = withoutEstimateLabel(option.estimate_text, config);
			if (ready) {
				bodyHtml += '<span class="cetech-de-delivery-option__estimate">' + escapeHtml(ready) + '</span>';
			}
		} else {
			var estimateLine = formatEstimateLine(option, config);
			if (estimateLine) {
				bodyHtml += '<span class="cetech-de-delivery-option__estimate">' + escapeHtml(estimateLine) + '</span>';
			}
		}
		if (price) {
			bodyHtml += '<span class="cetech-de-delivery-option__price" data-cetech-de-price="' + escapeHtml(rawPrice) + '">' + escapeHtml(price) + '</span>';
		}
		return '<p class="cetech-de-delivery-option cetech-de-delivery-option--radio cetech-de-delivery-option--card" data-cetech-de-choice="' + escapeHtml(option.fulfilment_choice || '') + '"><label>' +
			'<input type="radio" name="' + escapeHtml((config && config.postField) || 'cetech_de_delivery_option_key') + '" value="' + escapeHtml(option.display_key) + '"' + (checked ? ' checked="checked"' : '') + ' required="required" />' +
			'<span class="cetech-de-delivery-option__body">' + bodyHtml + '</span></label></p>';
	}

	function setReveal(locationRoot, field, visible) {
		var nodes = locationRoot.querySelectorAll('[data-cetech-de-reveal="' + field + '"]');
		Array.prototype.forEach.call(nodes, function (node) {
			node.hidden = !visible;
		});
	}

	function clearField(locationRoot, name) {
		var field = locationRoot.querySelector('[name="' + name + '"]');
		if (field) {
			field.value = '';
		}
	}

	function bindCascade(root) {
		var locationRoot = root.querySelector('[data-cetech-de-matching-location]');
		var config = window.cetechDeMatchingLocation || {};
		if (!locationRoot || locationRoot.getAttribute('data-cetech-de-cascade') === '1') {
			return;
		}
		locationRoot.setAttribute('data-cetech-de-cascade', '1');
		var geo = config.geography || {};
		var searchToken = 0;
		var childrenToken = 0;
		var postcodeToken = 0;
		var areaToken = 0;
		var areaSent = fieldValue(locationRoot, 'cetech_de_matching_area');
		var foundTowns = [];
		var nearTown = '';
		var nearAreas = [];

		function areaField() {
			return locationRoot.querySelector('[name="cetech_de_matching_area"]');
		}

		function areaList() {
			return locationRoot.querySelector('.cetech-de-area-results');
		}

		function closeAreaList() {
			var list = areaList();
			var area = areaField();
			++areaToken;
			if (list) {
				list.hidden = true;
			}
			if (area) {
				area.setAttribute('aria-expanded', 'false');
			}
		}

		/** The area belongs to a town: another town, region or country starts it again. */
		function clearArea() {
			clearField(locationRoot, 'cetech_de_matching_area');
			clearField(locationRoot, 'cetech_de_matching_area_key');
			areaSent = '';
			closeAreaList();
		}

		function revealArea() {
			var city = cityField();
			setReveal(locationRoot, 'area', locationRoot.getAttribute('data-cetech-de-asks-area') !== '0' && !!(city && city.value.trim()));
		}

		/** Asks for the prices once the area is complete, not at every letter. */
		function sendArea() {
			var area = areaField();
			var value = area ? area.value.trim() : '';
			window.clearTimeout(areaPause);
			writePayload(root);
			if (value === areaSent) {
				syncSelectionLine(root);
				return;
			}
			areaSent = value;
			// The place is complete again, so the chooser may close on the new price.
			root.removeAttribute('data-cetech-de-changing');
			locationRoot.dispatchEvent(new window.Event('change', { bubbles: true }));
		}
		var areaPause = null;

		function chooseArea(item) {
			var area = areaField();
			var key = locationRoot.querySelector('[data-cetech-de-area-key]');
			area.value = item.name || '';
			if (key) {
				key.value = item.key || '';
			}
			closeAreaList();
			areaSent = null;
			// Leaving the field lets the chooser close on the price.
			area.blur();
			sendArea();
		}

		function listAreas(items) {
			var list = areaList();
			var area = areaField();
			list.innerHTML = '';
			items.forEach(function (item) {
				var li = document.createElement('li');
				li.setAttribute('role', 'option');
				li.tabIndex = -1;
				li.textContent = item.name || '';
				li.addEventListener('click', function () { chooseArea(item); });
				li.addEventListener('keydown', function (event) {
					if (event.key === 'Enter' || event.key === ' ') {
						event.preventDefault();
						chooseArea(item);
					}
				});
				list.appendChild(li);
			});
			list.hidden = !items.length;
			area.setAttribute('aria-expanded', items.length ? 'true' : 'false');
		}

		/** The areas nearest to the town came with the town; only a name not among them is looked up. */
		function searchAreas(query) {
			var list = areaList();
			var town = keyField();
			var country = countryField();
			var area = areaField();
			if (list && town && town.value && nearTown === town.value) {
				var wanted = query.toLowerCase();
				var near = nearAreas.filter(function (item) { return String(item.name || '').toLowerCase().indexOf(wanted) !== -1; });
				if (near.length || query.length < 3) {
					++areaToken;
					listAreas(near);
					return;
				}
			}
			if (!list || !config.ajaxUrl || !geo.searchAction || !town || !town.value || (!query && nearTown !== town.value)) {
				return;
			}
			var token = ++areaToken;
			var body = new window.URLSearchParams();
			body.set('action', geo.searchAction);
			body.set('nonce', geo.searchNonce || '');
			body.set('country', country ? country.value : '');
			body.set('near', town.value);
			body.set('q', query || '');
			body.set('request_token', String(token));
			window.fetch(config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			}).then(function (response) { return response.json(); }).then(function (payload) {
				if (token !== areaToken || document.activeElement !== area) {
					return;
				}
				listAreas((payload && payload.data && payload.data.items) || []);
			}).catch(function () { /* the area can always be typed */ });
		}

		function bindArea() {
			var area = areaField();
			var list = areaList();
			var wrap = locationRoot.querySelector('[data-cetech-de-field="area"]');
			var listPause = null;
			if (!area || !wrap) {
				return;
			}
			area.addEventListener('focus', function () {
				searchAreas(area.value.trim());
			});
			area.addEventListener('input', function (event) {
				// The other fields ask for prices at every pause; half an area name is not a place yet.
				event.stopPropagation();
				clearField(locationRoot, 'cetech_de_matching_area_key');
				writePayload(root);
				window.clearTimeout(listPause);
				window.clearTimeout(areaPause);
				listPause = window.setTimeout(function () { searchAreas(area.value.trim()); }, 250);
				areaPause = window.setTimeout(function () {
					if (area.value.trim().length >= 3) {
						sendArea();
					}
				}, 1500);
			});
			area.addEventListener('change', function (event) {
				event.stopPropagation();
				sendArea();
			});
			area.addEventListener('keydown', function (event) {
				var first = list && !list.hidden ? list.querySelector('[role="option"]') : null;
				if (event.key === 'ArrowDown' && first) {
					event.preventDefault();
					first.focus();
				} else if (event.key === 'Enter') {
					event.preventDefault();
					closeAreaList();
					area.blur();
					sendArea();
				} else if (event.key === 'Escape') {
					closeAreaList();
				}
			});
			if (list) {
				// Keeps the focus in the field, so that a half-typed name is not sent before the click.
				list.addEventListener('mousedown', function (event) { event.preventDefault(); });
				list.addEventListener('keydown', function (event) {
					var next = event.key === 'ArrowDown' ? 'nextSibling' : (event.key === 'ArrowUp' ? 'previousSibling' : '');
					if (next) {
						event.preventDefault();
						(event.target[next] || area).focus();
					}
				});
			}
			wrap.addEventListener('focusout', function () {
				window.setTimeout(function () {
					if (!wrap.contains(document.activeElement)) {
						closeAreaList();
						syncSelectionLine(root);
					}
				}, 200);
			});
		}

		/** A town typed out in full counts as chosen from the list when only one has that name. */
		function settleTown() {
			var city = cityField();
			var key = keyField();
			var typed = city ? city.value.trim().toLowerCase() : '';
			if (!typed || !key || key.value || document.activeElement === city) {
				return;
			}
			var same = foundTowns.filter(function (item) { return String(item.name || '').trim().toLowerCase() === typed; });
			if (same.length === 1) {
				selectLocality(same[0], true);
			}
		}

		function applyRegionLabel(rootEl, label) {
			if (!rootEl || !label) {
				return;
			}
			var wrap = rootEl.querySelector('[data-cetech-de-field="region"], [data-cetech-de-reveal="region"]');
			if (!wrap) {
				return;
			}
			var select = wrap.querySelector('select');
			if (select) {
				select.setAttribute('aria-label', label);
			}
			var lab = wrap.querySelector('label');
			if (lab) {
				var text = lab.childNodes[0];
				if (text && text.nodeType === 3) {
					text.textContent = label;
					return;
				}
			}
			var span = wrap.querySelector('.cetech-de-admin-label');
			if (!span) {
				span = document.createElement('span');
				span.className = 'cetech-de-admin-label';
				wrap.insertBefore(span, wrap.firstChild);
			}
			span.textContent = label;
		}

		function countryField() {
			return locationRoot.querySelector('[name="cetech_de_matching_country"]');
		}
		function regionField() {
			return locationRoot.querySelector('[name="cetech_de_matching_state"]');
		}
		function cityField() {
			return locationRoot.querySelector('[name="cetech_de_matching_city"]');
		}
		function keyField() {
			return locationRoot.querySelector('[data-cetech-de-location-key]');
		}

		function clearOptions() {
			dropDeliveryOptions(root);
			writePayload(root);
		}

		/** The country's towns can be searched, so a shopper may start with the town. */
		function townSearch() {
			return locationRoot.getAttribute('data-cetech-de-town-search') === '1';
		}

		function setTownSearch(available) {
			locationRoot.setAttribute('data-cetech-de-town-search', available ? '1' : '0');
			var city = cityField();
			if (city && available && !city.placeholder && config.i18n && config.i18n.townHint) {
				city.placeholder = config.i18n.townHint;
			}
		}

		function closeTownList() {
			settleTown();
			var list = locationRoot.querySelector('.cetech-de-locality-results');
			var city = cityField();
			if (list) {
				list.hidden = true;
			}
			if (city) {
				city.setAttribute('aria-expanded', 'false');
			}
		}

		/** Says that a typed town was not found, instead of showing nothing. */
		function showTownNotFound(query) {
			var note = locationRoot.querySelector('[data-cetech-de-town-not-found]');
			var text = query && config.i18n && config.i18n.townNotFound ? String(config.i18n.townNotFound).replace('%s', query) : '';
			if (!note) {
				var city = cityField();
				if (!text || !city || !city.parentNode) {
					return;
				}
				note = document.createElement('span');
				note.className = 'cetech-de-locality-not-found';
				note.setAttribute('role', 'status');
				note.setAttribute('data-cetech-de-town-not-found', '1');
				city.parentNode.appendChild(note);
			}
			note.textContent = text;
			note.hidden = !text;
		}

		/** The town's own region goes into the region field, so the shopper never has to choose both. */
		function selectRegionOf(item) {
			var region = regionField();
			if (!region || !item.region) {
				return;
			}
			var value = item.region.code || item.region.key || item.region.name || '';
			if (region.tagName === 'SELECT' && !Array.prototype.some.call(region.options, function (option) { return option.value === value; })) {
				var option = document.createElement('option');
				option.value = value;
				option.setAttribute('data-location-key', item.region.key || '');
				option.textContent = item.region.name || value;
				region.appendChild(option);
			}
			region.value = value;
			setReveal(locationRoot, 'region', true);
		}

		function onCountryChange() {
			setTownSearch(false);
			showTownNotFound('');
			clearArea();
			setReveal(locationRoot, 'area', false);
			clearField(locationRoot, 'cetech_de_matching_state');
			clearField(locationRoot, 'cetech_de_matching_city');
			clearField(locationRoot, 'cetech_de_matching_postcode');
			clearField(locationRoot, 'cetech_de_matching_location_key');
			var country = countryField();
			if (config.ajaxUrl && geo.childrenAction && country && country.value) {
				setReveal(locationRoot, 'region', false);
				setReveal(locationRoot, 'locality', false);
			} else {
				setReveal(locationRoot, 'region', !!(country && country.value));
				setReveal(locationRoot, 'locality', false);
			}
			setReveal(locationRoot, 'postcode', false);
			clearOptions();
			loadChildren('administrative', '');
		}

		function onRegionChange() {
			clearArea();
			setReveal(locationRoot, 'area', false);
			clearField(locationRoot, 'cetech_de_matching_city');
			clearField(locationRoot, 'cetech_de_matching_postcode');
			clearField(locationRoot, 'cetech_de_matching_location_key');
			var region = regionField();
			showTownNotFound('');
			setReveal(locationRoot, 'locality', townSearch() || !!(region && region.value));
			setReveal(locationRoot, 'postcode', false);
			clearOptions();
			refreshPostcode();
		}

		function copyFieldIdentity(from, to) {
			if (!from || !to) {
				return;
			}
			if (from.id) {
				to.id = from.id;
			}
			if (from.className) {
				to.className = from.className;
			}
			['aria-label', 'aria-labelledby', 'aria-describedby', 'aria-required', 'aria-invalid', 'aria-controls', 'aria-expanded', 'role', 'title', 'required'].forEach(function (name) {
				var value = from.getAttribute(name);
				if (value !== null) {
					to.setAttribute(name, value);
				}
			});
			if (from.required) {
				to.required = true;
			}
			var autocomplete = from.getAttribute('autocomplete');
			to.setAttribute('autocomplete', autocomplete || 'address-level1');
			Array.prototype.forEach.call(from.attributes || [], function (attr) {
				if (attr && attr.name && attr.name.indexOf('data-') === 0) {
					to.setAttribute(attr.name, attr.value);
				}
			});
		}

		function captureSavedRegion(current) {
			if (!current) {
				return { value: '', key: '', code: '' };
			}
			var selected = current.tagName === 'SELECT' && current.selectedIndex >= 0 ? current.options[current.selectedIndex] : null;
			return {
				value: String(current.value || ''),
				key: (selected && selected.getAttribute('data-location-key')) || current.getAttribute('data-location-key') || current.getAttribute('data-cetech-de-location-key') || '',
				code: current.getAttribute('data-state') || current.getAttribute('data-code') || ''
			};
		}

		function persistSavedRegion(region, saved) {
			if (!region || !saved) {
				return;
			}
			if (saved.value) {
				region.setAttribute('data-cetech-de-saved-region', saved.value);
			}
			if (saved.key) {
				region.setAttribute('data-cetech-de-saved-region-key', saved.key);
			}
			if (saved.code) {
				region.setAttribute('data-cetech-de-saved-region-code', saved.code);
			}
		}

		function ensureRegionSelect() {
			var current = regionField();
			if (current && current.tagName === 'SELECT') {
				persistSavedRegion(current, captureSavedRegion(current));
				return current;
			}
			var wrap = locationRoot.querySelector('[data-cetech-de-field="region"], [data-cetech-de-reveal="region"]');
			if (!wrap) {
				return current;
			}
			var saved = captureSavedRegion(current);
			var select = document.createElement('select');
			select.name = current && current.name ? current.name : 'cetech_de_matching_state';
			copyFieldIdentity(current, select);
			if (!select.getAttribute('autocomplete')) {
				select.setAttribute('autocomplete', 'address-level1');
			}
			if (saved.value) {
				select.setAttribute('data-cetech-de-saved-region', saved.value);
			}
			if (saved.key) {
				select.setAttribute('data-cetech-de-saved-region-key', saved.key);
			}
			if (saved.code) {
				select.setAttribute('data-cetech-de-saved-region-code', saved.code);
			}
			if (current && current.parentNode) {
				current.parentNode.replaceChild(select, current);
			} else {
				wrap.appendChild(select);
			}
			select.addEventListener('change', onRegionChange);
			return select;
		}

		function regionMatchesSaved(saved, item, option) {
			if (!saved) {
				return false;
			}
			var current = saved.value || '';
			if (current && (current === option.value || current === item.name || current === item.key || current === item.code)) {
				return true;
			}
			if (saved.key && saved.key === item.key) {
				return true;
			}
			if (saved.code && (saved.code === item.code || saved.code === option.value)) {
				return true;
			}
			return false;
		}

		/** This country has no regions to choose from, so a message that asked for one asks for the town. */
		function startWithTown() {
			setReveal(locationRoot, 'region', false);
			setReveal(locationRoot, 'locality', true);
			var status = root.querySelector('[data-cetech-de-status]');
			var i18n = config.i18n || {};
			if (status && i18n.needPrecision && status.textContent === i18n.needPrecisionRegion) {
				status.textContent = i18n.needPrecision;
			}
		}

		function loadChildren(type, parentKey, page, append) {
			if (!config.ajaxUrl || !geo.childrenAction) {
				return;
			}
			page = page || 1;
			var token = append ? childrenToken : ++childrenToken;
			if (append) {
				token = childrenToken;
			}
			var country = countryField();
			var body = new window.URLSearchParams();
			body.set('action', geo.childrenAction);
			body.set('nonce', geo.childrenNonce || '');
			body.set('country', country ? country.value : '');
			body.set('parent_key', parentKey || '');
			body.set('type', type);
			body.set('served', '1');
			body.set('page', String(page));
			body.set('request_token', String(token));
			window.fetch(config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			}).then(function (response) { return response.json(); }).then(function (payload) {
				if (token !== childrenToken) {
					return;
				}
				var data = payload && payload.data ? payload.data : payload;
				var items = data && data.items ? data.items : [];
				if (data && data.label) {
					applyRegionLabel(locationRoot, data.label);
				}
				if (type !== 'administrative') {
					return;
				}
				setTownSearch(!!(data && data.has_pack));
				if (data && typeof data.asks_area === 'boolean') {
					locationRoot.setAttribute('data-cetech-de-asks-area', data.asks_area ? '1' : '0');
				}
				revealArea();
				if ((!items.length && !append) || data.skip_admin) {
					startWithTown();
					return;
				}
				var region = ensureRegionSelect();
				if (!region || region.tagName !== 'SELECT') {
					startWithTown();
					return;
				}
				setReveal(locationRoot, 'region', true);
				setReveal(locationRoot, 'locality', townSearch());
				var selected = region.selectedIndex >= 0 ? region.options[region.selectedIndex] : null;
				var saved = {
					value: region.value || region.getAttribute('data-cetech-de-saved-region') || '',
					key: (selected && selected.getAttribute('data-location-key')) || region.getAttribute('data-cetech-de-saved-region-key') || '',
					code: region.getAttribute('data-cetech-de-saved-region-code') || ''
				};
				persistSavedRegion(region, saved);
				if (!append) {
					region.innerHTML = '<option value="">' + escapeHtml('Select…') + '</option>';
				}
				items.forEach(function (item) {
					var option = document.createElement('option');
					option.value = item.code || item.key || item.name || '';
					option.setAttribute('data-location-key', item.key || '');
					option.textContent = item.name || '';
					if (regionMatchesSaved(saved, item, option)) {
						option.selected = true;
						region.value = option.value;
					}
					region.appendChild(option);
				});
				var foundSaved = !!(saved.value || saved.key || saved.code) && !!region.value;
				if (!foundSaved && (saved.value || saved.key || saved.code)) {
					Array.prototype.forEach.call(region.options, function (opt) {
						if (opt.value && (opt.value === saved.value || opt.getAttribute('data-location-key') === saved.key || (saved.code && opt.value === saved.code))) {
							opt.selected = true;
							region.value = opt.value;
							foundSaved = true;
						}
					});
				}
				if (!foundSaved && data && data.has_more) {
					loadChildren(type, parentKey, page + 1, true);
					return;
				}
				var more = locationRoot.querySelector('[data-cetech-de-load-more-admin]');
				if (data && data.has_more) {
					if (!more) {
						more = document.createElement('button');
						more.type = 'button';
						more.className = 'button-link';
						more.setAttribute('data-cetech-de-load-more-admin', '1');
						more.textContent = (config.i18n && config.i18n.loadMore) || 'Load more';
						region.parentNode.appendChild(more);
					}
					more.setAttribute('data-page', String(page + 1));
					more.setAttribute('data-parent', parentKey || '');
					more.hidden = false;
				} else if (more) {
					more.hidden = true;
				}
				if (foundSaved && region.value) {
					setReveal(locationRoot, 'locality', true);
					refreshPostcode();
				} else {
					setReveal(locationRoot, 'locality', townSearch());
					if (!append && items.length === 1 && data && data.has_pack && !data.has_more && !saved.value && !saved.key && !saved.code) {
						// One region is served, so there is nothing to choose.
						region.selectedIndex = 1;
						region.dispatchEvent(new window.Event('change', { bubbles: true }));
					}
				}
			}).catch(function () {
				// Keep the existing options, and show them where they were waiting for this answer.
				if (locationRoot.getAttribute('data-cetech-de-place-started') === '1') {
					setReveal(locationRoot, 'region', true);
				}
			});
		}

		function currentParentKey() {
			var key = keyField();
			if (key && key.value) {
				return key.value;
			}
			var region = regionField();
			if (region && region.options && region.selectedIndex >= 0) {
				var selected = region.options[region.selectedIndex];
				return (selected && selected.getAttribute('data-location-key')) || '';
			}
			return '';
		}

		function searchLocalities(query, page, append, everywhere) {
			if (!config.ajaxUrl || !geo.searchAction) {
				return;
			}
			page = page || 1;
			var list = locationRoot.querySelector('.cetech-de-locality-results');
			var token = append ? parseInt(list && list.getAttribute('data-token') ? list.getAttribute('data-token') : '0', 10) : ++searchToken;
			var country = countryField();
			var parentKey = everywhere ? '' : currentParentKey();
			if (!parentKey && !everywhere) {
				var region = regionField();
				var selectedRegion = region && region.options && region.selectedIndex >= 0 ? region.options[region.selectedIndex] : null;
				parentKey = selectedRegion ? (selectedRegion.getAttribute('data-location-key') || '') : '';
				if (!parentKey && region && region.value && region.value.indexOf('-') !== -1 && region.value.length > 8) {
					parentKey = region.value;
				}
			}
			var body = new window.URLSearchParams();
			body.set('action', geo.searchAction);
			body.set('nonce', geo.searchNonce || '');
			body.set('country', country ? country.value : '');
			body.set('parent_key', parentKey);
			body.set('q', query || '');
			body.set('served', '1');
			body.set('page', String(page));
			body.set('request_token', String(token));
			if (list) {
				list.setAttribute('data-token', String(token));
			}
			window.fetch(config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			}).then(function (response) { return response.json(); }).then(function (payload) {
				if (token !== searchToken && !append) {
					return;
				}
				if (list && String(list.getAttribute('data-token') || '') !== String(token)) {
					return;
				}
				var data = payload && payload.data ? payload.data : payload;
				if (!list) {
					return;
				}
				if (!append) {
					list.innerHTML = '';
				}
				var seen = {};
				Array.prototype.forEach.call(list.querySelectorAll('[role="option"]'), function (option) {
					seen[option.getAttribute('data-key') || ''] = true;
				});
				var items = data && data.items ? data.items : [];
				foundTowns = append ? foundTowns.concat(items) : items;
				if (!items.length && !append && query && parentKey && data && data.has_pack && !everywhere) {
					// The town may be in another region than the one chosen; picking it corrects the region.
					searchLocalities(query, 1, false, true);
					return;
				}
				items.forEach(function (item) {
					if (seen[item.key || '']) {
						return;
					}
					seen[item.key || ''] = true;
					var li = document.createElement('li');
					li.setAttribute('role', 'option');
					li.tabIndex = 0;
					var resultLabel = item.label || item.name || '';
					li.textContent = resultLabel;
					li.setAttribute('aria-label', resultLabel);
					li.setAttribute('data-key', item.key || '');
					li.addEventListener('click', function () { selectLocality(item); });
					li.addEventListener('keydown', function (event) {
						if (event.key === 'Enter' || event.key === ' ') {
							event.preventDefault();
							selectLocality(item);
						}
					});
					list.appendChild(li);
				});
				var more = list.querySelector('[data-cetech-de-locality-more]');
				if (more) {
					more.remove();
				}
				if (data && data.has_more) {
					var button = document.createElement('button');
					button.type = 'button';
					button.className = 'button-link';
					button.setAttribute('data-cetech-de-locality-more', '1');
					button.setAttribute('data-page', String(page + 1));
					button.textContent = (config.i18n && config.i18n.loadMore) || 'Load more';
					button.addEventListener('click', function (event) {
						event.preventDefault();
						var city = cityField();
						searchLocalities(city ? city.value : query, page + 1, true, everywhere);
					});
					list.appendChild(button);
				}
				list.hidden = list.querySelectorAll('[role="option"]').length === 0;
				showTownNotFound(data && data.has_pack && list.hidden ? String(query || '').trim() : '');
				var city = cityField();
				if (city) {
					city.setAttribute('aria-expanded', list.hidden ? 'false' : 'true');
					if (townSearch() && document.activeElement !== city && !locationRoot.querySelector('.cetech-de-locality-results').contains(document.activeElement)) {
						// The answer came after the shopper had gone on to the next field.
						closeTownList();
					}
				}
			}).catch(function () { /* keep */ });
		}

		function selectLocality(item, settled) {
			var city = cityField();
			var key = keyField();
			if (!settled) {
				clearArea();
			}
			if (city) {
				city.value = item.name || '';
			}
			if (key) {
				key.value = item.key || '';
			}
			selectRegionOf(item);
			showTownNotFound('');
			var list = locationRoot.querySelector('.cetech-de-locality-results');
			if (list) {
				list.hidden = true;
				list.innerHTML = '';
			}
			clearOptions();
			refreshPostcode();
			locationRoot.dispatchEvent(new Event('change', { bubbles: true }));
			revealArea();
			var area = areaField();
			if (!settled && isShown(area)) {
				area.focus();
			} else if (area && document.activeElement === area) {
				searchAreas(area.value.trim());
			}
		}

		function refreshPostcode() {
			if (!config.ajaxUrl || !geo.postcodeAction) {
				return;
			}
			var token = ++postcodeToken;
			var country = countryField();
			var body = new window.URLSearchParams();
			body.set('action', geo.postcodeAction);
			body.set('nonce', geo.postcodeNonce || '');
			body.set('country', country ? country.value : '');
			var parentKey = currentParentKey();
			var town = keyField();
			var askAreas = !!(areaList() && town && town.value);
			body.set('parent_key', parentKey);
			if (askAreas) {
				body.set('areas', '1');
			}
			body.set('request_token', String(token));
			window.fetch(config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			}).then(function (response) { return response.json(); }).then(function (payload) {
				if (token !== postcodeToken) {
					return;
				}
				var data = payload && payload.data ? payload.data : payload;
				setReveal(locationRoot, 'postcode', !!(data && data.visible));
				if (askAreas && data && data.areas && town.value === parentKey) {
					nearTown = parentKey;
					nearAreas = data.areas;
					if (document.activeElement === areaField()) {
						searchAreas(areaField().value.trim());
					}
				}
			}).catch(function () { /* keep */ });
		}

		var country = countryField();
		var region = regionField();
		var city = cityField();
		if (city) {
			var listbox = locationRoot.querySelector('.cetech-de-locality-results');
			if (listbox) {
				if (!listbox.id) {
					listbox.id = (city.id || 'cetech-de-city') + '-list';
				}
				city.setAttribute('aria-controls', listbox.id);
				if (!city.getAttribute('role')) {
					city.setAttribute('role', 'combobox');
				}
			}
		}
		if (country) {
			country.addEventListener('change', onCountryChange);
		}
		if (region) {
			region.addEventListener('change', onRegionChange);
		}
		locationRoot.addEventListener('click', function (event) {
			var more = event.target.closest('[data-cetech-de-load-more-admin]');
			if (!more) {
				return;
			}
			event.preventDefault();
			loadChildren('administrative', more.getAttribute('data-parent') || '', parseInt(more.getAttribute('data-page') || '2', 10), true);
		});
		if (city) {
			var timer = null;
			// The served towns are worth showing before anything is typed; the list closes when focus leaves.
			city.addEventListener('focus', function () {
				if (townSearch() && !city.value) {
					searchLocalities('');
				}
			});
			locationRoot.addEventListener('focusout', function () {
				window.setTimeout(function () {
					var wrap = locationRoot.querySelector('[data-cetech-de-field="locality"]');
					var list = locationRoot.querySelector('.cetech-de-locality-results');
					if (townSearch() && wrap && !wrap.contains(document.activeElement) && !(list && list.contains(document.activeElement))) {
						closeTownList();
					}
				}, 200);
			});
			city.addEventListener('change', revealArea);
			city.addEventListener('input', function () {
				clearArea();
				foundTowns = [];
				clearField(locationRoot, 'cetech_de_matching_location_key');
				clearOptions();
				writePayload(root);
				window.clearTimeout(timer);
				timer = window.setTimeout(function () {
					searchLocalities(city.value);
				}, 280);
			});
			city.addEventListener('keydown', function (event) {
				var list = locationRoot.querySelector('.cetech-de-locality-results');
				if (!list || list.hidden) {
					return;
				}
				var options = list.querySelectorAll('[role="option"]');
				if (!options.length) {
					return;
				}
				var current = parseInt(list.getAttribute('data-active') || '0', 10);
				if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
					event.preventDefault();
					current = event.key === 'ArrowDown' ? current + 1 : current - 1;
					if (current < 0) {
						current = options.length - 1;
					}
					if (current >= options.length) {
						current = 0;
					}
					list.setAttribute('data-active', String(current));
					Array.prototype.forEach.call(options, function (option, idx) {
						option.setAttribute('aria-selected', idx === current ? 'true' : 'false');
					});
					options[current].focus();
				} else if (event.key === 'Enter') { // Not the space bar: "Cape Coast" has a space of its own.
					var active = options[current] || options[0];
					if (active) {
						event.preventDefault();
						active.click();
					}
				}
			});
		}
		bindArea();
		locationRoot.addEventListener('cetech-de-place-start', function () {
			loadChildren('administrative', '');
		});
		if (country && country.value && !holdsDefaultPlace(locationRoot) && !locationRoot.getAttribute('data-cetech-de-restored')) {
			setReveal(locationRoot, 'region', true);
			if (region && region.value) {
				setReveal(locationRoot, 'locality', true);
			}
			loadChildren('administrative', '');
		}
	}

	window.CetechDeProductDeliverySelector = {
		bind: bind,
		bindAll: bindAll,
		setPanelActive: setPanelActive,
		writePayload: writePayload,
		currentPayload: currentPayload,
		formatEstimateLine: formatEstimateLine,
		formatPriceText: formatPriceText,
		productQuantity: productQuantity,
		dismissStaleSelectionNotices: dismissStaleSelectionNotices,
		storeApiExtensions: storeApiExtensions,
		renderOptionsHtml: renderOptionsHtml,
		fulfilmentCapabilities: fulfilmentCapabilities,
		syncSelectionLine: syncSelectionLine,
		selectionLineText: selectionLineText,
		expandChooser: expandChooser,
		placeChoiceFirst: placeChoiceFirst,
		bridgeForm: bridgeForm,
		bridgedForm: bridgedForm,
		cartFormFor: cartFormFor,
		setOptionsLoading: setOptionsLoading,
		placeAnswered: placeAnswered,
		askForRest: askForRest,
		choosePlace: choosePlace,
		holdPress: holdPress,
		rememberPointer: rememberPointer,
		showRefusal: showRefusal
	};

	function storeApiExtensions() {
		var root = document.querySelector('[data-cetech-de-selector]');
		if (root && typeof writePayload === 'function') {
			writePayload(root);
		}
		var payload = root ? currentPayload(root) : null;
		if (!payload) {
			return {};
		}
		return {
			delivery_option_key: payload.display_key || '',
			matching_location: payload.matching_location || {},
			move_basket: moveBasket(root),
			pdp_context: payload
		};
	}

	function attachStoreApiAddItem() {
		var namespace = (window.cetechDeMatchingLocation && window.cetechDeMatchingLocation.storeNamespace) || 'cetech-delivery-engine';
		function merge(data) {
			data = data || {};
			data.extensions = data.extensions || {};
			data.extensions[namespace] = Object.assign({}, data.extensions[namespace] || {}, storeApiExtensions());
			return data;
		}
		if (window.wp && window.wp.apiFetch && typeof window.wp.apiFetch.use === 'function') {
			window.wp.apiFetch.use(function (options, next) {
				var path = String(options.path || options.url || '');
				if (options.data && /\/wc\/store(?:\/v1)?\/cart\/add-item/.test(path)) {
					options.data = merge(options.data);
				}
				return next(options);
			});
		}
		if (typeof window.fetch === 'function') {
			var original = window.fetch;
			window.fetch = function (input, init) {
				var url = typeof input === 'string' ? input : (input && input.url) || '';
				if (/\/wc\/store(?:\/v1)?\/cart\/add-item/.test(String(url))) {
					init = init || {};
					if (init.body && typeof init.body === 'string') {
						try {
							var parsed = JSON.parse(init.body);
							init = Object.assign({}, init, { body: JSON.stringify(merge(parsed)) });
						} catch (e) {
							/* keep original body */
						}
					}
				}
				return original.call(this, input, init);
			};
		}
	}

	function boot() {
		bindAll(document);
		if (!window.cetechDeHoldsPress) {
			// Before every other listener: a theme may add to the cart on the click itself.
			window.cetechDeHoldsPress = true;
			window.addEventListener('pointerdown', function (event) {
				var selector = window.CetechDeProductDeliverySelector;
				if (selector && selector.rememberPointer) {
					selector.rememberPointer(event);
				}
			}, true);
			if (window.jQuery) {
				window.jQuery(document).on('ajaxSuccess', function (event, xhr, settings) {
					var selector = window.CetechDeProductDeliverySelector;
					if (selector && selector.showRefusal) {
						selector.showRefusal(event, xhr, settings);
					}
				});
			}
			window.addEventListener('click', function (event) {
				var selector = window.CetechDeProductDeliverySelector;
				if (selector) {
					selector.holdPress(event);
				}
			}, true);
		}
		attachStoreApiAddItem();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})(window, document);
