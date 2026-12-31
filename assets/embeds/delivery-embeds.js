/**
 * Delivery Engine embeds on the storefront (DE-EMBED-001, DE-EMBED-002, DE-CTX-007).
 *
 * One page-level store holds the page's delivery context (the shopper's location) and makes the
 * network requests for every component: requests made in the same moment are sent together in
 * one call, and a request already on its way is shared. The server decides delivery, price and
 * eligibility; components only show what it returns.
 *
 * - Delivery information re-renders from the server's options when the location changes.
 * - The shopping destination ("Deliver to") is advisory: saving it seeds new choices on this page
 *   (a product-page selector the shopper has not edited) and never touches the cart.
 * - Page caching (Gate A 2.12): the server prints the same HTML for every visitor. Once per page this
 *   script reads the shopper's destination and starting location (AJAX, never page-cached), shows the
 *   destination, and seeds the components that hold no location yet.
 */
(function (window, document) {
	'use strict';

	function config() {
		return window.cetechDeEmbeds || {};
	}

	function i18n(name, fallback) {
		var c = config();
		return (c.i18n && c.i18n[name]) || fallback;
	}

	function escapeHtml(value) {
		return String(value === null || value === undefined ? '' : value)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	function normalizeLocation(location) {
		location = location || {};
		var normal = {
			country: String(location.country || ''),
			state: String(location.state || ''),
			city: String(location.city || ''),
			postcode: String(location.postcode || ''),
			canonical_location_key: String(location.canonical_location_key || location.location_key || ''),
			area: String(location.area || ''),
			area_key: String(location.area_key || '')
		};
		if (location.no_area_field) {
			normal.no_area_field = true; // A stored page from before the area field.
		}
		return normal;
	}

	function locationKey(location) {
		var l = normalizeLocation(location);
		return [l.country, l.state, l.city, l.postcode, l.canonical_location_key, l.area, l.area_key].join('|');
	}

	function positiveInt(value, fallback) {
		var n = parseInt(value, 10);
		return n > 0 ? n : fallback;
	}

	function itemKey(params) {
		return [
			positiveInt(params.productId, 0),
			positiveInt(params.variationId, 0),
			positiveInt(params.quantity, 1)
		].join(':');
	}

	function defaultTransport(batch) {
		var c = config();
		if (!c.ajaxUrl || !c.optionsAction || typeof window.fetch !== 'function') {
			return Promise.reject(new Error('unconfigured'));
		}
		var location = normalizeLocation(batch.location);
		var body = new window.URLSearchParams();
		body.set('action', c.optionsAction);
		body.set('nonce', c.optionsNonce || '');
		body.set('items', JSON.stringify(batch.items));
		body.set('country', location.country);
		body.set('state', location.state);
		body.set('city', location.city);
		body.set('postcode', location.postcode);
		body.set('location_key', location.canonical_location_key);
		if (!location.no_area_field) {
			body.set('area', location.area);
			body.set('area_key', location.area_key);
		}
		return window.fetch(c.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		}).then(function (response) {
			return response.json();
		}).then(function (payload) {
			if (!payload || payload.success === false) {
				throw new Error('rejected');
			}
			return payload.data || payload;
		});
	}

	/**
	 * @param {{transport?: function}} options
	 */
	function createStore(options) {
		options = options || {};
		var transport = typeof options.transport === 'function' ? options.transport : defaultTransport;
		var maxItems = positiveInt(options.maxItems || config().maxItems, 10);
		var listeners = [];
		var pending = {};
		var queue = [];
		var scheduled = false;
		var current = null;

		function schedule() {
			if (scheduled) {
				return;
			}
			scheduled = true;
			Promise.resolve().then(flush);
		}

		function send(group) {
			var items = [];
			var seen = {};
			group.entries.forEach(function (entry) {
				if (!seen[entry.itemKey]) {
					seen[entry.itemKey] = true;
					items.push(entry.item);
				}
			});
			var settle = function (fn) {
				group.entries.forEach(function (entry) {
					delete pending[entry.key];
					fn(entry);
				});
			};
			var request;
			try {
				request = Promise.resolve(transport({ items: items, location: group.location }));
			} catch (error) {
				request = Promise.reject(error);
			}
			request.then(function (data) {
				var results = (data && data.items) || {};
				settle(function (entry) {
					if (results[entry.itemKey]) {
						entry.resolve(results[entry.itemKey]);
					} else {
						entry.reject(new Error('missing'));
					}
				});
			}, function (error) {
				settle(function (entry) {
					entry.reject(error);
				});
			});
		}

		function flush() {
			scheduled = false;
			var keys = queue;
			queue = [];
			var groups = {};
			var order = [];
			keys.forEach(function (key) {
				var entry = pending[key];
				if (!entry) {
					return;
				}
				var lk = locationKey(entry.location);
				if (!groups[lk]) {
					groups[lk] = [];
					order.push(lk);
				}
				groups[lk].push(entry);
			});
			order.forEach(function (lk) {
				var entries = groups[lk];
				for (var i = 0; i < entries.length; i += maxItems) {
					var chunk = entries.slice(i, i + maxItems);
					send({ location: chunk[0].location, entries: chunk });
				}
			});
		}

		function request(params) {
			params = params || {};
			var location = normalizeLocation(params.location);
			var ik = itemKey(params);
			var key = ik + '@' + locationKey(location);
			if (pending[key]) {
				return pending[key].promise;
			}
			var parts = ik.split(':');
			var entry = {
				key: key,
				itemKey: ik,
				location: location,
				item: { product_id: parseInt(parts[0], 10), variation_id: parseInt(parts[1], 10), quantity: parseInt(parts[2], 10) }
			};
			entry.promise = new Promise(function (resolve, reject) {
				entry.resolve = resolve;
				entry.reject = reject;
			});
			pending[key] = entry;
			queue.push(key);
			schedule();
			return entry.promise;
		}

		function setLocation(location, meta) {
			current = normalizeLocation(location);
			var info = meta || {};
			listeners.slice().forEach(function (listener) {
				try {
					listener(current, info);
				} catch (error) {
					/* one component never stops the others */
				}
			});
		}

		function subscribe(listener) {
			listeners.push(listener);
			return function () {
				listeners = listeners.filter(function (fn) { return fn !== listener; });
			};
		}

		return {
			request: request,
			setLocation: setLocation,
			subscribe: subscribe,
			location: function () { return current; }
		};
	}

	/* ---------- Delivery information ---------- */

	function feeLine(price) {
		var text = String(price || '').trim();
		if (!text) {
			return '';
		}
		var free = i18n('free', 'Free');
		var label = i18n('deliveryFee', 'Delivery fee');
		if (text.toLowerCase() === free.toLowerCase() || text.toLowerCase().indexOf(label.toLowerCase()) === 0) {
			return text;
		}
		return label + ': ' + text;
	}

	function compactEstimate(option) {
		var raw = option.estimate_line ? String(option.estimate_line) : String(option.estimate_text || '');
		var line = raw.replace(/^Estimated(?:\s+delivery)?\s*:?\s+/i, '').trim();
		var label = i18n('estimated', '');
		if (label && line.toLowerCase().indexOf(label.toLowerCase()) === 0) {
			line = line.slice(label.length).replace(/^\s*:?\s+/, '').trim();
		}
		return line;
	}

	function infoItemHtml(option) {
		var isPickup = option.fulfilment_choice === 'store_pickup';
		var label;
		if (isPickup) {
			var place = String(option.pickup_location_label || option.delivery_offer_public_label || '').trim();
			label = place ? i18n('pickupAt', 'Store Pickup — %s').replace('%s', place) : i18n('storePickup', 'Store Pickup');
		} else {
			label = String(option.delivery_offer_public_label || '').trim();
		}
		if (!label) {
			return '';
		}
		var body = '<span class="cetech-de-delivery-option__label">' + escapeHtml(label) + '</span>';
		if (isPickup && option.pickup_address) {
			body += '<span class="cetech-de-delivery-option__meta">' + escapeHtml(option.pickup_address) + '</span>';
		}
		var estimate = compactEstimate(option);
		if (estimate) {
			body += '<span class="cetech-de-delivery-option__estimate">' + escapeHtml(estimate) + '</span>';
		}
		var price = String(option.price_text || '').trim();
		if (isPickup) {
			body += '<span class="cetech-de-delivery-option__price">' + escapeHtml(price || i18n('free', 'Free')) + '</span>';
		} else if (price) {
			body += '<span class="cetech-de-delivery-option__price" data-cetech-de-price="' + escapeHtml(price) + '">' + escapeHtml(feeLine(price)) + '</span>';
		}
		return '<li class="cetech-de-delivery-option' + (isPickup ? ' cetech-de-delivery-option--pickup' : '') + '" data-cetech-de-choice="' + escapeHtml(isPickup ? 'store_pickup' : 'delivery') + '">' +
			'<span class="cetech-de-delivery-option__body">' + body + '</span></li>';
	}

	function renderInfo(root, data) {
		if (!root) {
			return;
		}
		data = data || {};
		var delivery = [];
		var pickup = [];
		(data.options || []).forEach(function (option) {
			if (!option || !option.is_available) {
				return;
			}
			if (option.fulfilment_choice === 'store_pickup') {
				pickup.push(option);
			} else if (compactEstimate(option)) {
				delivery.push(option);
			}
		});
		var list = root.querySelector('[data-cetech-de-info-options]');
		if (list) {
			list.innerHTML = delivery.concat(pickup).map(infoItemHtml).join('');
		}
		var heading = root.querySelector('[data-cetech-de-info-heading]');
		if (heading) {
			var locality = String(data.locality || '').trim();
			heading.textContent = locality ? i18n('deliveryTo', 'Delivery to %s').replace('%s', locality) : '';
			heading.hidden = !locality;
		}
		var message = '';
		if (data.status === 'need_precision' || data.status === 'unavailable' || data.status === 'error') {
			message = String(data.message || '');
		} else if (data.status === 'ok' && data.requires_location && !delivery.length) {
			message = i18n('unavailableHere', '');
		}
		setInfoStatus(root, message);
	}

	function setInfoStatus(root, message) {
		var status = root.querySelector('[data-cetech-de-info-status]');
		if (status) {
			status.textContent = message || '';
		}
	}

	function cartFormFor(productId) {
		var id = String(productId || '');
		if (!id) {
			return null;
		}
		var forms = document.querySelectorAll('form.cart, form.variations_form');
		for (var i = 0; i < forms.length; i += 1) {
			var form = forms[i];
			if (String(form.getAttribute('data-product_id') || '') === id) {
				return form;
			}
			var field = form.querySelector('[name="add-to-cart"]');
			if (field && String(field.value || '') === id) {
				return form;
			}
		}
		return null;
	}

	function quantityFor(productId) {
		var form = cartFormFor(productId);
		var field = form ? form.querySelector('input.qty, input[name="quantity"]') : null;
		return positiveInt(field ? field.value : '1', 1);
	}

	function refreshInfo(store, root, location) {
		var productId = positiveInt(root.getAttribute('data-product-id'), 0);
		if (!productId) {
			return Promise.resolve();
		}
		root.setAttribute('data-cetech-de-info-loading', '1');
		setInfoStatus(root, i18n('loading', ''));
		return store.request({
			productId: productId,
			variationId: 0,
			quantity: quantityFor(productId),
			location: location
		}).then(function (data) {
			renderInfo(root, data);
		}, function () {
			setInfoStatus(root, i18n('error', ''));
		}).then(function () {
			root.setAttribute('data-cetech-de-info-loading', '0');
		});
	}

	/* ---------- Shopping destination ---------- */

	function control(root, field) {
		return root.querySelector('[data-cetech-de-destination-control="' + field + '"]');
	}

	function readDestination(root) {
		var value = function (field) {
			var el = control(root, field);
			return el ? String(el.value || '') : '';
		};
		var key = root.querySelector('[data-cetech-de-location-key]');
		var areaKey = root.querySelector('[data-cetech-de-area-key]');
		return {
			country: value('country'),
			state: value('region'),
			city: value('locality'),
			postcode: value('postcode'),
			canonical_location_key: key ? String(key.value || '') : '',
			area: value('area'),
			area_key: areaKey ? String(areaKey.value || '') : ''
		};
	}

	function setDestinationStatus(root, message, state) {
		var status = root.querySelector('[data-cetech-de-destination-status]');
		if (status) {
			status.textContent = message || '';
			if (state) {
				status.setAttribute('data-state', state);
			} else {
				status.removeAttribute('data-state');
			}
		}
	}

	function setPanelOpen(root, open) {
		var panel = root.querySelector('[data-cetech-de-destination-panel]');
		var toggle = root.querySelector('[data-cetech-de-destination-toggle]');
		if (panel) {
			panel.hidden = !open;
		}
		if (toggle) {
			toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
		}
	}

	function saveDestination(store, root) {
		var c = config();
		var location = readDestination(root);
		if (!location.country) {
			setDestinationStatus(root, i18n('needCountry', ''), 'error');
			return Promise.resolve(false);
		}
		if (!c.ajaxUrl || !c.destinationAction || typeof window.fetch !== 'function') {
			setDestinationStatus(root, i18n('saveFailed', ''), 'error');
			return Promise.resolve(false);
		}
		var body = new window.URLSearchParams();
		body.set('action', c.destinationAction);
		body.set('nonce', c.destinationNonce || '');
		body.set('country', location.country);
		body.set('state', location.state);
		body.set('city', location.city);
		body.set('postcode', location.postcode);
		body.set('location_key', location.canonical_location_key);
		body.set('area', location.area);
		body.set('area_key', location.area_key);
		root.setAttribute('data-cetech-de-destination-saving', '1');
		return window.fetch(c.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		}).then(function (response) {
			return response.json();
		}).then(function (payload) {
			if (!payload || !payload.success || !payload.data) {
				throw new Error((payload && payload.data && payload.data.message) || '');
			}
			var data = payload.data;
			var saved = normalizeLocation(data.location || location);
			Array.prototype.forEach.call(document.querySelectorAll('[data-cetech-de-destination]'), function (other) {
				var value = other.querySelector('[data-cetech-de-destination-value]');
				if (value && data.label) {
					value.textContent = data.label;
				}
				other.setAttribute('data-cetech-de-destination-set', '1');
			});
			setPanelOpen(root, false);
			setDestinationStatus(root, data.message || i18n('saved', ''), 'saved');
			store.setLocation(saved, { source: 'destination' });
			return true;
		}).catch(function (error) {
			setDestinationStatus(root, (error && error.message) || i18n('saveFailed', ''), 'error');
			return false;
		}).then(function (result) {
			root.setAttribute('data-cetech-de-destination-saving', '0');
			return result;
		});
	}

	function setControl(root, field, value) {
		var el = control(root, field);
		if (!el || !value) {
			return false;
		}
		if (el.tagName === 'SELECT' && !Array.prototype.some.call(el.options, function (option) { return option.value === value; })) {
			return false;
		}
		el.value = value;
		return true;
	}

	/**
	 * Shows the shopper's saved destination in a "Deliver to" component the server printed in its
	 * "Choose a location" state. A panel the shopper has opened is left alone.
	 */
	function showDestination(root, destination) {
		if (!root || !destination || !destination.label) {
			return false;
		}
		var value = root.querySelector('[data-cetech-de-destination-value]');
		if (value) {
			value.textContent = String(destination.label);
		}
		root.setAttribute('data-cetech-de-destination-set', '1');
		var panel = root.querySelector('[data-cetech-de-destination-panel]');
		if (panel && !panel.hidden) {
			return true;
		}
		// Pre-fill the picker where its choices allow; the place key only when every part was applied.
		var l = normalizeLocation(destination.location);
		if (!setControl(root, 'country', l.country)) {
			return true;
		}
		reveal(root, 'region', true);
		var complete = true;
		if (l.state) {
			complete = setControl(root, 'region', l.state);
		}
		if (complete && l.city) {
			reveal(root, 'locality', true);
			complete = setControl(root, 'locality', l.city);
		}
		if (l.postcode && setControl(root, 'postcode', l.postcode)) {
			reveal(root, 'postcode', true);
		}
		var key = root.querySelector('[data-cetech-de-location-key]');
		if (key && complete) {
			key.value = l.canonical_location_key;
		}
		if (complete && l.city && l.area && setControl(root, 'area', l.area)) {
			reveal(root, 'area', true);
			var areaKey = root.querySelector('[data-cetech-de-area-key]');
			if (areaKey) {
				areaKey.value = l.area_key;
			}
		}
		return true;
	}

	var pageContext = null;

	/** One read per page: the shopper's destination and the location new choices start from. */
	function readPageContext() {
		if (pageContext) {
			return pageContext;
		}
		var c = config();
		if (!c.ajaxUrl || !c.contextAction || typeof window.fetch !== 'function') {
			pageContext = Promise.resolve(null);
			return pageContext;
		}
		var body = new window.URLSearchParams();
		body.set('action', c.contextAction);
		body.set('nonce', c.contextNonce || '');
		pageContext = window.fetch(c.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		}).then(function (response) {
			return response.json();
		}).then(function (payload) {
			return payload && payload.success && payload.data ? payload.data : null;
		}).catch(function () {
			return null;
		});
		return pageContext;
	}

	/** Fills the page from the shopper's context: the destination, then components with no location yet. */
	function applyPageContext(store, context) {
		if (!context) {
			return;
		}
		if (context.destination) {
			Array.prototype.forEach.call(document.querySelectorAll('[data-cetech-de-destination]'), function (root) {
				showDestination(root, context.destination);
			});
		}
		var start = context.location ? normalizeLocation(context.location) : null;
		if (start && start.country && !store.location()) {
			store.setLocation(start, { source: 'page' });
		}
	}

	function bindPlacePicker(root) {
		var editor = window.CetechDeCartContextEditor;
		if (editor && typeof editor.bindDestination === 'function') {
			editor.bindDestination(root);
		}
	}

	function bindDestination(store, root) {
		if (!root || root.getAttribute('data-cetech-de-destination-bound') === '1') {
			return;
		}
		root.setAttribute('data-cetech-de-destination-bound', '1');
		root.addEventListener('click', function (event) {
			var target = event.target;
			if (!target || !target.closest) {
				return;
			}
			if (target.closest('[data-cetech-de-destination-toggle]')) {
				event.preventDefault();
				var panel = root.querySelector('[data-cetech-de-destination-panel]');
				setPanelOpen(root, !!(panel && panel.hidden));
				bindPlacePicker(root);
				return;
			}
			if (target.closest('[data-cetech-de-destination-save]')) {
				event.preventDefault();
				saveDestination(store, root);
			}
		});
		bindPlacePicker(root);
	}

	/* ---------- Product-page selector seeding ---------- */

	function setField(scope, name, value) {
		var field = scope.querySelector('[name="' + name + '"]');
		if (field) {
			field.value = value;
		}
		return field;
	}

	function reveal(scope, field, visible) {
		Array.prototype.forEach.call(scope.querySelectorAll('[data-cetech-de-reveal="' + field + '"]'), function (node) {
			node.hidden = !visible;
		});
	}

	function offersCountry(field, country) {
		if (field.tagName !== 'SELECT') {
			return field.type !== 'hidden' || field.value === country;
		}
		return Array.prototype.some.call(field.options, function (option) {
			return option.value === country;
		});
	}

	/**
	 * Seeds a selector the shopper has not edited with the new destination; its own script asks the
	 * server. With onlyEmpty, a selector that already holds a country (the product page's own
	 * browsing location) is left as it is; the shop's default country does not count as one. A
	 * country the selector does not offer is not seeded.
	 */
	function seedSelector(root, location, onlyEmpty) {
		if (!root || root.getAttribute('data-cetech-de-location-edited') === '1') {
			return false;
		}
		var locationRoot = root.querySelector('[data-cetech-de-matching-location]');
		if (!locationRoot) {
			return false;
		}
		var held = locationRoot.querySelector('[name="cetech_de_matching_country"]');
		var isDefault = locationRoot.getAttribute('data-cetech-de-default-place') === '1';
		if (onlyEmpty && held && held.value && !isDefault) {
			return false;
		}
		var l = normalizeLocation(location);
		if (held && l.country && !offersCountry(held, l.country)) {
			return false;
		}
		if (isDefault) {
			// Still in place, so the regions load when the fields first show, but no longer a default.
			locationRoot.setAttribute('data-cetech-de-default-place', '0');
		}
		setField(locationRoot, 'cetech_de_matching_country', l.country);
		setField(locationRoot, 'cetech_de_matching_state', l.state);
		setField(locationRoot, 'cetech_de_matching_city', l.city);
		setField(locationRoot, 'cetech_de_matching_postcode', l.postcode);
		setField(locationRoot, 'cetech_de_matching_location_key', l.canonical_location_key);
		setField(locationRoot, 'cetech_de_matching_area', l.area);
		setField(locationRoot, 'cetech_de_matching_area_key', l.area_key);
		reveal(locationRoot, 'area', !!l.area);
		reveal(locationRoot, 'region', !!l.country);
		reveal(locationRoot, 'locality', !!l.state || !!l.city);
		if (l.postcode) {
			reveal(locationRoot, 'postcode', true);
		}
		locationRoot.dispatchEvent(new window.Event('change', { bubbles: true }));
		return true;
	}

	function trackShopperEdits() {
		var mark = function (event) {
			if (!event.isTrusted || !event.target || !event.target.closest) {
				return;
			}
			if (!event.target.closest('[data-cetech-de-matching-location]')) {
				return;
			}
			var selector = event.target.closest('[data-cetech-de-selector]');
			if (selector) {
				selector.setAttribute('data-cetech-de-location-edited', '1');
			}
		};
		document.addEventListener('input', mark, true);
		document.addEventListener('change', mark, true);
	}

	/* ---------- Boot ---------- */

	function bindAll(store, scope) {
		var root = scope || document;
		Array.prototype.forEach.call(root.querySelectorAll('[data-cetech-de-destination]'), function (node) {
			bindDestination(store, node);
		});
	}

	function connect(store) {
		store.subscribe(function (location) {
			Array.prototype.forEach.call(document.querySelectorAll('[data-cetech-de-info]'), function (root) {
				refreshInfo(store, root, location);
			});
		});
		store.subscribe(function (location, meta) {
			if (!meta || (meta.source !== 'destination' && meta.source !== 'page')) {
				return;
			}
			Array.prototype.forEach.call(document.querySelectorAll('[data-cetech-de-selector]'), function (root) {
				seedSelector(root, location, meta.source === 'page');
			});
		});
	}

	var store = createStore();
	connect(store);
	trackShopperEdits();

	window.CetechDeDeliveryStore = store;
	window.CetechDeDeliveryEmbeds = {
		createStore: createStore,
		connect: connect,
		bindAll: bindAll,
		renderInfo: renderInfo,
		refreshInfo: refreshInfo,
		seedSelector: seedSelector,
		showDestination: showDestination,
		readPageContext: readPageContext,
		applyPageContext: applyPageContext,
		saveDestination: saveDestination,
		readDestination: readDestination,
		cartFormFor: cartFormFor,
		itemKey: itemKey,
		locationKey: locationKey
	};

	function boot() {
		bindAll(store, document);
		if (document.querySelector('[data-cetech-de-destination], [data-cetech-de-embed]')) {
			readPageContext().then(function (context) {
				applyPageContext(store, context);
			});
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
	// The place picker script may load after this one; bind it again once everything is in.
	window.addEventListener('load', function () {
		Array.prototype.forEach.call(document.querySelectorAll('[data-cetech-de-destination]'), bindPlacePicker);
	});
})(window, document);
