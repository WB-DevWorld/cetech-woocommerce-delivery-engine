/**
 * Stage 6A — Variable product delivery selector (standard WooCommerce variation events).
 *
 * Theme-independent: listens to found_variation / reset_data on .variations_form.
 * Does not resolve delivery rules client-side. Server remains authoritative.
 * Compact product selector: public label + estimated delivery; no option descriptions.
 */
(function (window, document, $) {
	'use strict';

	var config = window.cetechDeVariableDelivery || {};
	var Controller = {
		requestToken: 0,
		currentVariationId: 0,
		xhr: null,
		root: null,
		statusEl: null,
		optionsEl: null,
		variationInput: null,
		cache: Object.create(null),

		init: function () {
			this.root = document.querySelector('[data-cetech-de-variable-selector]');
			if (!this.root) {
				return;
			}

			this.statusEl = this.root.querySelector('[data-cetech-de-status]');
			this.optionsEl = this.root.querySelector('[data-cetech-de-options]');
			this.variationInput = this.root.querySelector('[data-cetech-de-variation-id]');

			this.showSelectOptions();
			this.bindWooCommerceEvents();
			this.bindMatchingLocation();
			this.bindQuantity();
		},

		bindWooCommerceEvents: function () {
			if (!$ || typeof $.fn === 'undefined') {
				return;
			}

			var self = this;
			var $form = $(this.root).closest('form.cart, .variations_form').filter('.variations_form');
			if (!$form.length) {
				$form = $('form.variations_form').first();
			}

			$form.on('found_variation.cetechDe', function (_event, variation) {
				self.onFoundVariation(variation);
			});

			$form.on('reset_data.cetechDe hide_variation.cetechDe', function () {
				self.onReset();
			});

			this.watchBlockForm($form[0]);
		},

		/**
		 * WooCommerce's "Add to Cart + Options" block sends no variation events. It writes the
		 * chosen variation into a hidden field.
		 */
		watchBlockForm: function (form) {
			var field = form && form.getAttribute('data-block-name') === 'woocommerce/add-to-cart-with-options'
				? form.querySelector('input[name="variation_id"]')
				: null;
			if (!field || typeof window.MutationObserver !== 'function') {
				return;
			}
			var self = this;
			function follow() {
				var id = parseInt(field.value, 10) || 0;
				if (id === self.currentVariationId) {
					return;
				}
				if (id > 0) {
					self.onFoundVariation({ variation_id: id });
				} else {
					self.onReset();
				}
			}
			new window.MutationObserver(follow).observe(field, { attributes: true, attributeFilter: ['value'] });
			follow();
		},

		onFoundVariation: function (variation) {
			var variationId = this.extractVariationId(variation);
			if (!variationId) {
				this.onReset();
				return;
			}

			this.invalidateSelection();
			this.currentVariationId = variationId;
			this.fetchOptions(variationId);
		},

		onReset: function () {
			this.abortRequest();
			this.requestToken += 1;
			this.currentVariationId = 0;
			this.invalidateSelection();
			this.showSelectOptions();
			this.setLoading(false, false);
		},

		bindMatchingLocation: function () {
			if (!this.root) {
				return;
			}

			var self = this;
			var locationRoot = this.root.querySelector('[data-cetech-de-matching-location]');
			if (!locationRoot || locationRoot.getAttribute('data-cetech-de-variable-location-bound') === '1') {
				return;
			}
			locationRoot.setAttribute('data-cetech-de-variable-location-bound', '1');
			var timer = null;
			/** Region, town and area first; until then there is nothing to ask the server. */
			function incomplete() {
				var selector = window.CetechDeProductDeliverySelector;
				if (!self.currentVariationId || !selector || !selector.askForRest || !selector.askForRest(self.root)) {
					return false;
				}
				window.clearTimeout(timer);
				self.abortRequest();
				self.requestToken += 1;
				return true;
			}
			function schedule() {
				if (incomplete()) {
					return;
				}
				window.clearTimeout(timer);
				timer = window.setTimeout(function () {
					if (self.currentVariationId) {
						self.fetchOptions(self.currentVariationId);
					}
				}, 280);
			}
			locationRoot.addEventListener('change', function () {
				if (incomplete()) {
					return;
				}
				window.clearTimeout(timer);
				self.cache = Object.create(null);
				self.invalidateSelection();
				if (self.currentVariationId) {
					self.fetchOptions(self.currentVariationId);
				}
			});
			locationRoot.addEventListener('input', schedule);
			locationRoot.addEventListener('cetech-de-place-restored', function () {
				if (self.currentVariationId && !self.xhr && !self.optionsEl.innerHTML) {
					self.fetchOptions(self.currentVariationId);
				}
			});
		},

		bindQuantity: function () {
			if (!this.root) {
				return;
			}
			var self = this;
			var form = this.root.closest ? this.root.closest('form.cart, .variations_form') : null;
			if (!form) {
				// M7 embeds: a shell outside the form is bridged to it (data-cetech-de-form-owner).
				var owner = this.root.getAttribute('data-cetech-de-form-owner');
				form = owner ? document.getElementById(owner) : null;
			}
			if (!form || form.getAttribute('data-cetech-de-variable-qty-bound') === '1') {
				return;
			}
			form.setAttribute('data-cetech-de-variable-qty-bound', '1');
			function maybeRefresh(event) {
				var target = event.target;
				if (!target || (target.name !== 'quantity' && !(target.classList && target.classList.contains('qty')))) {
					return;
				}
				if (self.currentVariationId) {
					self.fetchOptions(self.currentVariationId);
				}
			}
			form.addEventListener('change', maybeRefresh);
			form.addEventListener('input', maybeRefresh);
		},

		readMatchingLocation: function () {
			var loc = this.root ? this.root.querySelector('[data-cetech-de-matching-location]') : null;
			function value(name) {
				var field = loc ? loc.querySelector('[name="' + name + '"]') : null;
				return field ? String(field.value || '') : '';
			}
			var place = {
				country: value('cetech_de_matching_country'),
				state: value('cetech_de_matching_state'),
				city: value('cetech_de_matching_city'),
				postcode: value('cetech_de_matching_postcode'),
				location_key: value('cetech_de_matching_location_key')
			};
			// A stored page from before the area field: the server must not ask for it.
			if (loc && loc.querySelector('[name="cetech_de_matching_area"]')) {
				place.area = value('cetech_de_matching_area');
				place.area_key = value('cetech_de_matching_area_key');
			}
			return place;
		},

		extractVariationId: function (variation) {
			if (!variation || typeof variation !== 'object') {
				return 0;
			}
			var id = parseInt(variation.variation_id, 10);
			return id > 0 ? id : 0;
		},

		/** "Add to cart" waits while options load (product-delivery-selector.js). */
		setLoading: function (loading, answered) {
			var selector = window.CetechDeProductDeliverySelector;
			if (this.root && selector && selector.setOptionsLoading) {
				selector.setOptionsLoading(this.root, loading, answered);
			}
		},

		fetchOptions: function (variationId) {
			this.abortRequest();
			var token = ++this.requestToken;
			var productId = parseInt(config.productId || (this.root && this.root.getAttribute('data-product-id')) || 0, 10);
			var location = this.readMatchingLocation();
			var quantity = (window.CetechDeProductDeliverySelector && window.CetechDeProductDeliverySelector.productQuantity)
				? window.CetechDeProductDeliverySelector.productQuantity(this.root)
				: 1;

			this.showLoading();
			this.setLoading(true);

			var cacheKey = productId + ':' + variationId + ':' + location.country + ':' + location.state + ':' + location.city + ':' + location.postcode + ':' + (location.location_key || '') + ':' + (location.area || '') + ':' + (location.area_key || '') + ':' + quantity;
			if (this.cache[cacheKey]) {
				if (token === this.requestToken && variationId === this.currentVariationId) {
					this.renderResponse(this.cache[cacheKey], variationId);
					this.setLoading(false, true);
				}
				return;
			}

			if (!$ || !$.ajax) {
				this.showError();
				this.setLoading(false, false);
				return;
			}

			var self = this;
			this.xhr = $.ajax({
				url: config.ajaxUrl,
				method: 'POST',
				dataType: 'json',
				data: Object.assign({
					action: config.action,
					nonce: config.nonce,
					product_id: productId,
					variation_id: variationId,
					country: location.country,
					state: location.state,
					city: location.city,
					postcode: location.postcode,
					location_key: location.location_key,
					quantity: quantity
				}, 'area' in location ? { area: location.area, area_key: location.area_key } : {})
			});

			this.xhr
				.done(function (response) {
					if (token !== self.requestToken || variationId !== self.currentVariationId) {
						return;
					}

					var payload = self.normalizePayload(response);
					if (payload && payload.status === 'ok') {
						self.cache[cacheKey] = payload;
					}
					self.renderResponse(payload, variationId);
					self.setLoading(false, !!payload && payload.status !== 'error');
				})
				.fail(function (_xhr, textStatus) {
					if (token !== self.requestToken || variationId !== self.currentVariationId) {
						return;
					}
					if (textStatus === 'abort') {
						return;
					}
					self.showError();
					self.setLoading(false, false);
				})
				.always(function () {
					if (token === self.requestToken) {
						self.xhr = null;
					}
				});
		},

		normalizePayload: function (response) {
			if (!response || typeof response !== 'object') {
				return null;
			}
			if (response.success && response.data) {
				return response.data;
			}
			if (response.data && response.data.message) {
				return {
					status: 'error',
					message: response.data.message,
					options: []
				};
			}
			return {
				status: 'error',
				message: (config.i18n && config.i18n.error) || '',
				options: []
			};
		},

		/** A variation that is not shipped (a download, a service) has no use for the location fields. */
		setNeedsDelivery: function (needed) {
			if (!this.root) {
				return;
			}
			if (needed) {
				this.root.removeAttribute('data-cetech-de-no-delivery');
			} else {
				this.root.setAttribute('data-cetech-de-no-delivery', '1');
			}
		},

		/** With no option left, the line that names the earlier choice must go, or it hides the message. */
		syncSelectionLine: function () {
			var selector = window.CetechDeProductDeliverySelector;
			if (this.root && selector && selector.syncSelectionLine) {
				selector.syncSelectionLine(this.root);
			}
		},

		/** Remembering the place and the note about the basket are the same as for simple products. */
		placeAnswered: function (payload) {
			var selector = window.CetechDeProductDeliverySelector;
			if (this.root && selector && selector.placeAnswered) {
				selector.placeAnswered(this.root, payload);
				selector.writePayload(this.root);
				selector.syncSelectionLine(this.root);
			}
		},

		renderResponse: function (payload, variationId) {
			this.setNeedsDelivery(!payload || payload.needs_delivery !== false);
			if (!payload) {
				this.showError();
				return;
			}

			if (payload.status === 'need_location' || payload.status === 'need_precision') {
				this.setStatus(payload.message || (payload.status === 'need_precision' && config.i18n && config.i18n.needPrecision) || '', payload.status === 'need_precision' ? 'need-precision' : 'need-location');
				this.renderOptions(Array.isArray(payload.options) ? payload.options : [], variationId, payload);
				this.setVariationBinding(variationId);
				this.placeAnswered(payload);
				return;
			}

			if (payload.status !== 'ok') {
				if (payload.status === 'unavailable') {
					this.showUnavailable(payload.message);
				} else {
					this.showError(payload.message);
				}
				return;
			}

			var options = Array.isArray(payload.options) ? payload.options : [];
			var available = options.filter(function (option) {
				return option && option.is_available && option.delivery_offer_public_label;
			});

			if (!available.length) {
				this.showUnavailable(payload.message);
				return;
			}

			this.setStatus('', '');
			this.renderOptions(available, variationId, payload);
			this.setVariationBinding(variationId);
			this.placeAnswered(payload);
		},

		renderOptions: function (options, variationId, payload) {
			if (!this.optionsEl) {
				return;
			}

			this.optionsEl.innerHTML = '';
			if (this.root) {
				this.root.removeAttribute('data-cetech-de-switch-bound');
			}
			var fieldName = config.postField || 'cetech_de_delivery_option_key';
			var fragment = document.createDocumentFragment();
			var estimatePrefix = (config.i18n && config.i18n.estimatedDelivery) || 'Estimated delivery';
			var i18n = config.i18n || {};
			var groups = { delivery: [], store_pickup: [] };

			options.forEach(function (option) {
				if (!option || !option.display_key) {
					return;
				}
				if (String(option.fulfilment_choice || '') === 'store_pickup') {
					groups.store_pickup.push(option);
				} else if (option.estimate_text || option.estimate_line) {
					groups.delivery.push(option);
				}
			});

			var caps = window.CetechDeProductDeliverySelector && window.CetechDeProductDeliverySelector.fulfilmentCapabilities
				? window.CetechDeProductDeliverySelector.fulfilmentCapabilities(this.root, payload || {})
				: { hasDelivery: groups.delivery.length > 0, hasPickup: groups.store_pickup.length > 0 };
			var hasDelivery = caps.hasDelivery || groups.delivery.length > 0;
			var hasPickup = caps.hasPickup || groups.store_pickup.length > 0;
			var needPrecision = payload && payload.status === 'need_precision';
			// D2 gate: keep the customer's earlier choice across variation changes; otherwise only a lone valid choice is pre-selected.
			var previous = this.root ? this.root.querySelector('[data-cetech-de-choice-switch]:checked') : null;
			var previousChoice = previous
				? String(previous.value || '')
				: String((this.root && this.root.getAttribute('data-cetech-de-active-choice')) || '');
			var activeChoice = '';
			if (previousChoice === 'store_pickup' && hasPickup) {
				activeChoice = 'store_pickup';
			} else if (previousChoice === 'delivery' && hasDelivery) {
				activeChoice = 'delivery';
			} else if (hasDelivery && !hasPickup) {
				activeChoice = 'delivery';
			} else if (hasPickup && !hasDelivery) {
				activeChoice = 'store_pickup';
			}
			var defaultKey = '';
			if (!needPrecision && activeChoice !== '') {
				var pool = activeChoice === 'store_pickup' ? groups.store_pickup : groups.delivery;
				pool.forEach(function (option) {
					if (option && option.is_default && option.display_key) {
						defaultKey = String(option.display_key);
					}
				});
				if (!defaultKey && pool.length === 1) {
					defaultKey = String(pool[0].display_key || '');
				}
			}

			if (hasDelivery || hasPickup) {
				fragment.appendChild(this.renderChoiceSwitch(activeChoice, i18n, { hasDelivery: hasDelivery, hasPickup: hasPickup }));
			}

			if (hasDelivery) {
				fragment.appendChild(
					this.renderChoicePanel('delivery', groups.delivery, variationId, fieldName, defaultKey, activeChoice !== 'delivery', estimatePrefix, i18n)
				);
			}
			if (hasPickup) {
				fragment.appendChild(
					this.renderChoicePanel('store_pickup', groups.store_pickup, variationId, fieldName, defaultKey, activeChoice !== 'store_pickup', estimatePrefix, i18n)
				);
			}

			this.optionsEl.appendChild(fragment);
			if (window.CetechDeProductDeliverySelector && this.root) {
				window.CetechDeProductDeliverySelector.bind(this.root);
			}
		},

		renderChoiceSwitch: function (activeChoice, i18n, caps) {
			caps = caps || { hasDelivery: true, hasPickup: true };
			var holder = document.createDocumentFragment();
			var wrap = document.createElement('div');
			wrap.className = 'cetech-de-fulfilment-choice';
			wrap.setAttribute('role', 'radiogroup');
			wrap.setAttribute('aria-label', i18n.fulfilment || 'Fulfilment');
			var notes = [];
			[
				{ value: 'delivery', label: i18n.delivery || 'Delivery', enabled: !!caps.hasDelivery, note: i18n.deliveryNotAvailable || 'Delivery is not available for this product' },
				{ value: 'store_pickup', label: i18n.storePickup || 'Store pickup', enabled: !!caps.hasPickup, note: i18n.pickupNotAvailable || 'Store pickup is not available for this product' },
			].forEach(function (choice) {
				var id = 'cetech-de-fulfilment-ui-' + choice.value;
				var p = document.createElement('p');
				p.className = 'cetech-de-fulfilment-choice__option' + (choice.enabled ? '' : ' cetech-de-fulfilment-choice__option--unavailable');
				var label = document.createElement('label');
				label.setAttribute('for', id);
				var input = document.createElement('input');
				input.type = 'radio';
				input.name = 'cetech_de_fulfilment_ui';
				input.id = id;
				input.value = choice.value;
				input.setAttribute('data-cetech-de-choice-switch', '1');
				if (choice.enabled && activeChoice === choice.value) {
					input.checked = true;
				}
				if (!choice.enabled) {
					input.disabled = true;
					input.setAttribute('aria-describedby', id + '-note');
					var note = document.createElement('p');
					note.className = 'cetech-de-fulfilment-choice__note';
					note.id = id + '-note';
					note.setAttribute('data-cetech-de-choice-note', '1');
					note.textContent = choice.note;
					notes.push(note);
				}
				label.appendChild(input);
				label.appendChild(document.createTextNode(' ' + choice.label));
				p.appendChild(label);
				wrap.appendChild(p);
			});
			holder.appendChild(wrap);
			notes.forEach(function (note) {
				holder.appendChild(note);
			});
			return holder;
		},

		renderChoicePanel: function (choice, options, variationId, fieldName, defaultKey, hidden, estimatePrefix, i18n) {
			var panel = document.createElement('div');
			panel.className = 'cetech-de-delivery-option-group';
			if (choice === 'store_pickup') {
				panel.className += ' cetech-de-delivery-option-group--pickup';
			}
			panel.setAttribute('data-cetech-de-choice-panel', choice);
			if (choice === 'delivery') {
				var place = this.readMatchingLocation();
				panel.setAttribute('data-cetech-de-locality', [place.area, place.city].filter(Boolean).join(', '));
			}
			if (hidden) {
				panel.hidden = true;
			}

			var self = this;
			options.forEach(function (option) {
				panel.appendChild(self.renderOptionRadio(option, variationId, fieldName, defaultKey, hidden, estimatePrefix, i18n));
				if (choice === 'store_pickup') {
					var details = self.renderPickupDetails(option, i18n);
					if (details) {
						panel.appendChild(details);
					}
				}
			});
			return panel;
		},

		renderOptionRadio: function (option, variationId, fieldName, defaultKey, hidden, estimatePrefix, i18n) {
			var displayKey = String(option.display_key || '');
			var p = document.createElement('p');
			p.className = 'cetech-de-delivery-option cetech-de-delivery-option--radio';
			p.setAttribute('data-cetech-de-choice', String(option.fulfilment_choice || ''));

			var inputId = 'cetech-de-delivery-option-' + displayKey.replace(/[^a-zA-Z0-9_-]/g, '-');
			var label = document.createElement('label');
			label.className = 'cetech-de-delivery-option__label-wrap';
			label.setAttribute('for', inputId);

			var input = document.createElement('input');
			input.type = 'radio';
			input.name = fieldName;
			input.id = inputId;
			input.value = displayKey;
			input.required = !hidden;
			input.disabled = !!hidden;
			input.checked = defaultKey !== '' && defaultKey === displayKey;
			input.setAttribute('data-cetech-de-variation-bound', String(variationId));

			var body = document.createElement('span');
			body.className = 'cetech-de-delivery-option__body';

			var labelText = document.createElement('span');
			labelText.className = 'cetech-de-delivery-option__label';
			labelText.textContent = String(option.delivery_offer_public_label || '');
			body.appendChild(labelText);

			if (option.estimate_text && String(option.fulfilment_choice || '') !== 'store_pickup') {
				var estimateLine = option.estimate_line
					? String(option.estimate_line)
					: (window.CetechDeProductDeliverySelector && window.CetechDeProductDeliverySelector.formatEstimateLine
						? window.CetechDeProductDeliverySelector.formatEstimateLine(option, { i18n: { estimated: estimatePrefix } })
						: estimatePrefix + ': ' + String(option.estimate_text).replace(/^Estimated(?:\s+delivery)?\s*:?\s+/i, '').trim());
				if (estimateLine) {
					var eta = document.createElement('span');
					eta.className = 'cetech-de-delivery-option__estimate';
					eta.textContent = estimateLine;
					body.appendChild(eta);
				}
			}

			var priceText = window.CetechDeProductDeliverySelector && window.CetechDeProductDeliverySelector.formatPriceText
				? window.CetechDeProductDeliverySelector.formatPriceText(option, { i18n: i18n })
				: String(option.price_text || '');
			if (priceText) {
				var price = document.createElement('span');
				price.className = 'cetech-de-delivery-option__price';
				price.setAttribute('data-cetech-de-price', option.price_text ? String(option.price_text) : (String(option.fulfilment_choice || '') === 'store_pickup' ? (i18n.free || 'Free') : ''));
				price.textContent = priceText;
				body.appendChild(price);
			}

			label.appendChild(input);
			label.appendChild(body);
			p.appendChild(label);
			return p;
		},

		renderPickupDetails: function (option, i18n) {
			var rows = [];
			if (option.pickup_location_label) {
				rows.push([i18n.pickupLocation || 'Pickup location', option.pickup_location_label]);
			}
			if (option.pickup_address) {
				rows.push([i18n.pickupAddress || 'Pickup address', option.pickup_address]);
			}
			if (option.estimate_text) {
				rows.push([option.estimate_label || i18n.readyForPickup || 'Ready for pickup', String(option.estimate_text).replace(/^Estimated\s+/i, '').trim()]);
			}
			if (option.pickup_instructions) {
				rows.push([i18n.pickupInstructions || 'Pickup instructions', option.pickup_instructions]);
			}
			if (!rows.length) {
				return null;
			}
			var wrap = document.createElement('div');
			wrap.className = 'cetech-de-pickup-details';
			rows.forEach(function (row) {
				if (!row[1]) {
					return;
				}
				var p = document.createElement('p');
				p.className = 'cetech-de-pickup-details__row';
				var label = document.createElement('span');
				label.className = 'cetech-de-pickup-details__label';
				label.textContent = row[0];
				var value = document.createElement('span');
				value.className = 'cetech-de-pickup-details__value';
				value.textContent = ' ' + row[1];
				p.appendChild(label);
				p.appendChild(value);
				wrap.appendChild(p);
			});
			return wrap;
		},

		setVariationBinding: function (variationId) {
			if (!this.variationInput) {
				return;
			}
			this.variationInput.disabled = false;
			this.variationInput.value = String(variationId);
		},

		/** While new options load the switch stays, so the location fields and the customer's place on the page do too. */
		clearOptions: function (keepChoice) {
			if (this.optionsEl) {
				this.optionsEl.innerHTML = '';
			}
			var slot = !keepChoice && this.root ? this.root.querySelector('[data-cetech-de-choice-slot]') : null;
			if (slot) {
				slot.innerHTML = '';
			}
		},

		invalidateSelection: function () {
			this.clearOptions(true);
			if (this.variationInput) {
				this.variationInput.value = '';
				this.variationInput.disabled = true;
			}
		},

		abortRequest: function () {
			if (this.xhr && typeof this.xhr.abort === 'function') {
				this.xhr.abort();
			}
			this.xhr = null;
		},

		showSelectOptions: function () {
			this.setNeedsDelivery(true);
			this.setStatus((config.i18n && config.i18n.selectOptions) || '', 'select');
			this.clearOptions(false);
			this.syncSelectionLine();
		},

		showLoading: function () {
			this.setStatus((config.i18n && config.i18n.loading) || '', 'loading');
			this.clearOptions(true);
		},

		showUnavailable: function (message) {
			if (this.root) {
				this.root.removeAttribute('data-cetech-de-restoring');
			}
			this.setStatus(message || ((config.i18n && config.i18n.unavailable) || ''), 'unavailable');
			this.clearOptions(false);
			this.syncSelectionLine();
			if (this.variationInput) {
				this.variationInput.value = '';
				this.variationInput.disabled = true;
			}
		},

		showError: function (message) {
			if (this.root) {
				this.root.removeAttribute('data-cetech-de-restoring');
			}
			this.setNeedsDelivery(true);
			this.setStatus(message || ((config.i18n && config.i18n.error) || ''), 'error');
			this.clearOptions(false);
			this.syncSelectionLine();
			if (this.variationInput) {
				this.variationInput.value = '';
				this.variationInput.disabled = true;
			}
		},

		setStatus: function (message, state) {
			if (!this.statusEl) {
				return;
			}
			this.statusEl.textContent = message || '';
			if (state) {
				this.statusEl.setAttribute('data-state', state);
			} else {
				this.statusEl.removeAttribute('data-state');
			}
		}
	};

	window.CetechDeVariableDeliveryController = Controller;

	function boot() {
		Controller.init();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})(window, document, window.jQuery);
