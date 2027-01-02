/**
 * Saved delivery places: a list to pick from on the product page and at checkout, and the whole
 * address once more before "Place order".
 *
 * Which place is chosen is never remembered here. It is read from the fields each time: when they no
 * longer say what was saved as "Home", the page stops calling it "Home".
 */
(function (window, document) {
	'use strict';

	var config = window.cetechDeSavedPlaces;
	if (!config) {
		return;
	}
	var i18n = config.i18n || {};
	var state = { places: [], basket: config.basket || {}, propose: '' };

	function fill(text) {
		var values = Array.prototype.slice.call(arguments, 1);
		var next = 0;
		return String(text || '').replace(/%(?:(\d)\$)?s/g, function (all, number) {
			var value = values[number ? Number(number) - 1 : next++];
			return value === undefined ? '' : String(value);
		});
	}

	function plain(value) {
		return String(value === null || value === undefined ? '' : value).replace(/\s+/g, ' ').trim();
	}

	function same(one, other) {
		return plain(one).toLowerCase() === plain(other).toLowerCase();
	}

	function make(tag, className, text) {
		var node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (text) {
			node.textContent = text;
		}
		return node;
	}

	function button(text, className, onClick) {
		var node = make('button', className, text);
		node.type = 'button';
		node.addEventListener('click', function (event) {
			event.preventDefault();
			event.stopPropagation();
			onClick();
		});
		return node;
	}

	function where(place) {
		return [place.area, place.city, place.region].map(plain).filter(Boolean).join(', ');
	}

	function wholeAddress(place) {
		return [plain(place.first_name + ' ' + place.last_name), plain(place.phone), plain(place.address_1), plain(place.address_2), where(place)].filter(Boolean).join(', ');
	}

	function ask(what, fields) {
		var body = new window.URLSearchParams();
		body.set('action', config.action);
		body.set('nonce', config.nonce);
		body.set('do', what);
		Object.keys(fields || {}).forEach(function (name) {
			body.set(name, plain(fields[name]));
		});
		return window.fetch(config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		}).then(function (response) {
			return response.json();
		}).then(function (answer) {
			var data = (answer && answer.data) || {};
			if (Array.isArray(data.places)) {
				state.places = data.places;
				state.basket = data.basket || state.basket;
				state.propose = data.propose || '';
			}
			if (!answer || !answer.success) {
				throw { message: data.message || i18n.failed };
			}
			return data;
		});
	}

	function messageOf(error) {
		return (error && error.message && !(error instanceof Error)) ? error.message : i18n.failed;
	}

	/** One row of the list. `chosen` is said in words, and the button is gone then. */
	function row(place, chosen, pick) {
		var item = make('li', 'cetech-de-saved-places__item' + (chosen ? ' is-chosen' : ''));
		item.setAttribute('data-cetech-de-saved-place', place.id);
		var text = make('div', 'cetech-de-saved-places__text');
		text.appendChild(make('strong', '', place.name));
		text.appendChild(make('span', 'cetech-de-saved-places__where', wholeAddress(place)));
		item.appendChild(text);
		if (chosen) {
			item.appendChild(make('span', 'cetech-de-saved-places__chosen', '✓ ' + i18n.chosen));
		} else if (!place.complete) {
			var link = make('a', 'cetech-de-saved-places__incomplete', i18n.incomplete);
			link.href = config.accountUrl;
			item.appendChild(link);
		} else {
			item.appendChild(button(fill(i18n.use, place.name), 'button cetech-de-saved-places__use', function () {
				pick(place);
			}));
		}
		return item;
	}

	function list(places, chosen, pick) {
		var nodes = make('ul', 'cetech-de-saved-places__list');
		places.forEach(function (place) {
			nodes.appendChild(row(place, !!chosen && chosen.id === place.id, pick));
		});
		return nodes;
	}

	/* ---------------------------------------------------------------- Product page */

	function startProduct() {
		Array.prototype.forEach.call(document.querySelectorAll('[data-cetech-de-selector]'), function (root) {
			var panel = root.querySelector('[data-cetech-de-location-panel]');
			if (!panel) {
				return;
			}
			var box = make('div', 'cetech-de-saved-places');
			var line = make('p', 'cetech-de-saved-places__status');
			var picked = '';
			var loaded = false;
			line.setAttribute('role', 'status');
			line.hidden = true;
			box.hidden = true;
			panel.insertBefore(box, panel.firstChild);
			// Outside the panel, because the panel closes once an option is chosen.
			panel.parentNode.insertBefore(line, panel);

			function value(name) {
				var field = panel.querySelector('[name="cetech_de_matching_' + name + '"]');
				return field ? field.value : '';
			}

			/** The place the customer picked here, as long as the fields still say so. */
			function current() {
				return state.places.filter(function (place) {
					return place.id === picked && same(value('country'), place.country) && same(value('state'), place.state) && same(value('city'), place.city) && same(value('area'), place.area);
				})[0] || null;
			}

			function draw() {
				var chosen = current();
				box.hidden = !state.places.length;
				box.textContent = '';
				box.appendChild(make('p', 'cetech-de-saved-places__title', i18n.title));
				box.appendChild(list(state.places, chosen, pick));
				var says = chosen ? fill(i18n.deliveringTo, chosen.name, wholeAddress(chosen)) : '';
				line.hidden = !says || panel.hidden;
				if (line.textContent !== says) {
					line.textContent = says;
				}
			}

			function pick(place) {
				var selector = window.CetechDeProductDeliverySelector;
				if (!selector || !selector.choosePlace || !selector.choosePlace(root, place)) {
					return;
				}
				picked = place.id;
				draw();
				ask('pick', { place: place.id }).catch(function () { /* The checkout then asks again. */ });
			}

			/** The list is asked for when it can be seen, so a shopper who only looks around costs no request. */
			function look() {
				if (panel.hidden) {
					line.hidden = true;
					return;
				}
				if (loaded) {
					draw();
					return;
				}
				loaded = true;
				ask('list').then(function () {
					var usual = state.places.filter(function (place) { return place.usual && place.complete; })[0];
					if (usual && !plain(value('city'))) {
						pick(usual);
					} else {
						draw();
					}
				}).catch(function () { loaded = false; });
			}

			root.addEventListener('change', function () { window.setTimeout(look, 0); });
			root.addEventListener('input', function () { if (loaded) { draw(); } });
			look();
		});
	}

	/* ---------------------------------------------------------------- Checkout */

	var ADDRESS = ['first_name', 'last_name', 'phone', 'country', 'state', 'city', 'postcode', 'address_1', 'address_2'];

	/** WooCommerce's classic form. The shipping fields count once "ship to a different address" is ticked. */
	function classicForm(form) {
		var $ = window.jQuery;

		function field(name) {
			var other = form.querySelector('#ship-to-different-address-checkbox, [name="ship_to_different_address"]');
			var shipping = other && (other.type === 'hidden' ? other.value === '1' : other.checked);
			return form.querySelector('[name="' + (shipping ? 'shipping_' : 'billing_') + name + '"]')
				|| (name === 'phone' ? form.querySelector('[name="billing_phone"]') : null);
		}

		function put(name, value) {
			var node = field(name);
			if (!node || node.value === value) {
				return;
			}
			node.value = value;
			if ($) {
				$(node).trigger('change');
			} else {
				node.dispatchEvent(new window.Event('change', { bubbles: true }));
			}
		}

		return {
			read: function () {
				var out = {};
				ADDRESS.forEach(function (name) {
					var node = field(name);
					out[name] = node ? node.value : '';
				});
				var region = field('state');
				out.region = region && region.options && region.selectedIndex > 0 ? region.options[region.selectedIndex].text : out.state;
				return out;
			},
			write: function (place) {
				put('country', place.country);
				// WooCommerce draws the region field again for another country.
				put('state', place.checkout_state);
				['first_name', 'last_name', 'phone', 'city', 'postcode', 'address_1', 'address_2'].forEach(function (name) {
					put(name, place[name] || '');
				});
				if ($) {
					$(document.body).trigger('update_checkout');
				}
				return Promise.resolve();
			},
			watch: function (changed) {
				form.addEventListener('input', changed);
				form.addEventListener('change', changed);
				if ($) {
					$(form).on('change', changed);
					$(document.body).on('updated_checkout country_to_state_changed', changed);
				}
			},
			mount: function (box) {
				form.insertBefore(box, form.firstChild);
			},
			mountSummary: function (box) {
				var press = form.querySelector('#place_order');
				if (press && !form.contains(box)) {
					press.parentNode.insertBefore(box, press);
				}
			},
			mountSave: function (box) {
				var after = form.querySelector('#customer_details') || form.querySelector('.woocommerce-billing-fields');
				if (after) {
					after.parentNode.insertBefore(box, after.nextSibling);
				}
			}
		};
	}

	/** The checkout block. React owns what is inside it, so our parts stand in front of it and after it. */
	function blockForm(block) {
		var data = window.wp.data;
		var CART = 'wc/store/cart';
		var CHECKOUT = 'wc/store/checkout';

		function address() {
			return (data.select(CART).getCustomerData() || {}).shippingAddress || {};
		}

		return {
			read: function () {
				var now = address();
				var out = {};
				ADDRESS.forEach(function (name) { out[name] = now[name] || ''; });
				var regions = ((window.wcSettings || {}).countryData || {})[out.country] || {};
				out.region = (regions.states || {})[out.state] || out.state;
				return out;
			},
			write: function (place) {
				var next = Object.assign({}, address(), { state: place.checkout_state, postcode: place.postcode || '' });
				['first_name', 'last_name', 'phone', 'country', 'city', 'address_1', 'address_2'].forEach(function (name) { next[name] = place[name] || ''; });
				var send = { shipping_address: next };
				data.dispatch(CART).setShippingAddress(next);
				var checkout = data.select(CHECKOUT);
				if (checkout && checkout.getUseShippingAsBilling && checkout.getUseShippingAsBilling()) {
					var billing = (data.select(CART).getCustomerData() || {}).billingAddress || {};
					send.billing_address = Object.assign({}, billing, next, { email: billing.email || '' });
					data.dispatch(CART).setBillingAddress(send.billing_address);
				}
				// One request for both: the shop gets the address, and the answer is the basket with its
				// new delivery price. Asking for the basket by itself would bring the old address back.
				return data.dispatch(CART).updateCustomerData(send);
			},
			watch: function (changed) {
				var last = '';
				data.subscribe(function () {
					var now = JSON.stringify(address());
					if (now !== last) {
						last = now;
						changed();
					}
				});
			},
			mount: function (box) { block.parentNode.insertBefore(box, block); },
			mountSummary: function (box) { block.parentNode.insertBefore(box, block.nextSibling); },
			mountSave: function (box) { block.parentNode.insertBefore(box, block.nextSibling); }
		};
	}

	function startCheckout() {
		var classic = document.querySelector('form.checkout');
		var block = document.querySelector('.wp-block-woocommerce-checkout');
		var ready = window.wp && window.wp.data && window.wp.data.select && window.wp.data.select('wc/store/cart');
		if (!classic && !(block && ready)) {
			return;
		}
		var page = classic ? classicForm(classic) : blockForm(block);
		var box = make('section', 'cetech-de-saved-places cetech-de-saved-places--checkout');
		var title = make('h3', 'cetech-de-saved-places__title', i18n.title);
		var body = make('div');
		var status = make('p', 'cetech-de-saved-places__status');
		var summary = make('div', 'cetech-de-delivering-to');
		var save = make('div', 'cetech-de-save-place');
		var question = null;
		var told = ''; // What happened last. It goes when the address changes.
		var toldOf = '';
		var drawn = '';
		var saving = false;
		box.setAttribute('aria-label', i18n.title);
		status.setAttribute('role', 'status');
		[title, status, body].forEach(function (node) { box.appendChild(node); });
		box.hidden = true;
		save.hidden = true;
		page.mount(box);
		page.mountSave(save);

		/** The saved place that the fields hold now, every word of it. */
		function current(now) {
			return state.places.filter(function (place) {
				return place.fits && same(now.country, place.country) && same(now.state, place.checkout_state)
					&& ['first_name', 'last_name', 'phone', 'address_1', 'address_2', 'postcode'].every(function (name) { return same(now[name], place[name]); })
					&& same(now.city, place.city);
			})[0] || null;
		}

		/** The saved place whose street this is, while the basket goes somewhere else. The shop refuses such an order too. */
		function elsewhere(now) {
			var street = state.places.filter(function (place) { return plain(now.address_1).length > 3 && same(now.address_1, place.address_1); });
			return state.basket.mode !== 'one' || street.some(function (place) { return place.fits; }) ? null : street[0] || null;
		}

		function draw(force) {
			var now = page.read();
			if (told && toldOf !== JSON.stringify(now)) {
				told = '';
			}
			var key = JSON.stringify([now, state, question && question.id, told]);
			drawSummary(now);
			if (!force && key === drawn) {
				return;
			}
			drawn = key;
			var chosen = current(now);
			var delivers = state.basket.mode === 'one' || state.basket.mode === 'several';
			box.hidden = !delivers || !state.places.length;
			var mixed = chosen || !delivers ? null : elsewhere(now);
			status.textContent = told || (chosen ? fill(i18n.deliveringTo, chosen.name, wholeAddress(chosen)) : '')
				|| (mixed ? fill(i18n.mixed, plain(now.address_1), mixed.name, where(mixed), state.basket.label) : '');
			status.classList.toggle('is-warning', !told && !!mixed);
			body.textContent = '';
			if (question) {
				body.appendChild(questionBox(question));
			} else {
				if (!told && (state.basket.mode === 'several' || state.places.some(function (place) { return !place.fits; }))) {
					body.appendChild(make('p', 'cetech-de-saved-places__note', fill(i18n.elsewhere, state.basket.label)));
				}
				// The places that the price on this page is for come first.
				body.appendChild(list(state.places.slice().sort(function (one, other) { return (other.fits ? 1 : 0) - (one.fits ? 1 : 0); }), chosen, pick));
				var manage = make('a', 'cetech-de-saved-places__manage', i18n.manage);
				manage.href = config.accountUrl;
				body.appendChild(manage);
			}
			drawSave(now, chosen);
		}

		function tell(text) {
			told = text;
			toldOf = JSON.stringify(page.read());
		}

		function pick(place) {
			told = '';
			if (!place.fits) {
				question = place;
				draw(true);
				var first = body.querySelector('button');
				if (first) {
					first.focus();
				}
				return;
			}
			page.write(place).catch(function () { /* WooCommerce says what is wrong with the address. */ });
			draw(true);
			status.scrollIntoView({ block: 'nearest' });
		}

		/** The goods have a price for one place, and the customer picked another: nothing moves before they say so. */
		function questionBox(place) {
			var wrap = make('div', 'cetech-de-saved-places__question');
			wrap.setAttribute('role', 'alert');
			wrap.appendChild(make('p', '', fill(i18n.question, place.name, where(place), state.basket.label)));
			wrap.appendChild(button(fill(i18n.move, place.name), 'button alt', function () {
				Array.prototype.forEach.call(wrap.querySelectorAll('button'), function (node) { node.disabled = true; });
				status.textContent = i18n.working;
				ask('move', { place: place.id }).then(function () {
					var moved = state.places.filter(function (other) { return other.id === place.id; })[0];
					question = null;
					return (moved ? page.write(moved) : Promise.reject()).catch(function () {
						throw { message: i18n.halfMoved };
					});
				}).then(function () {
					tell(fill(i18n.moved, place.name + ', ' + where(place)));
					draw(true);
				}).catch(function (error) {
					question = null;
					tell(messageOf(error));
					draw(true);
				});
			}));
			wrap.appendChild(button(fill(i18n.keep, state.basket.label), 'button', function () {
				question = null;
				draw(true);
			}));
			return wrap;
		}

		/** The whole address where the customer presses "Place order". */
		function drawSummary(now) {
			var show = state.basket.mode === 'one' && plain(now.address_1) && plain(now.city);
			summary.hidden = !show;
			if (!show) {
				return;
			}
			var chosen = current(now);
			var area = plain(state.basket.area);
			var lines = [
				plain(now.first_name + ' ' + now.last_name), plain(now.phone),
				[now.address_1, now.address_2].map(plain).filter(Boolean).join(', '),
				[same(area, now.city) ? '' : area, now.city, now.region].map(plain).filter(Boolean).join(', ')
			].filter(Boolean);
			var key = JSON.stringify([lines, chosen && chosen.name]);
			if (summary.getAttribute('data-key') !== key) {
				summary.setAttribute('data-key', key);
				summary.textContent = '';
				summary.appendChild(make('strong', '', i18n.summary + (chosen ? ': ' + chosen.name : '')));
				var address = make('address');
				lines.forEach(function (text) { address.appendChild(make('span', '', text)); });
				summary.appendChild(address);
				summary.appendChild(make('small', '', i18n.notYours));
			}
			page.mountSummary(summary);
		}

		function drawSave(now, chosen) {
			var complete = ['first_name', 'last_name', 'phone', 'city', 'address_1'].every(function (name) { return plain(now[name]); });
			save.hidden = !config.signedIn || state.basket.mode !== 'one' || (!saving && (!!chosen || !complete));
			if (save.firstChild) {
				return;
			}
			var says = make('p');
			says.setAttribute('role', 'status');
			var form = make('div', 'cetech-de-save-place__form');
			form.hidden = true;
			var label = make('label', '', i18n.saveName);
			var name = make('input', 'input-text');
			name.type = 'text';
			name.maxLength = 40;
			name.id = 'cetech-de-save-place-name';
			name.autocomplete = 'off';
			label.htmlFor = name.id;
			// Not part of the order, so Enter must not place it.
			name.addEventListener('keydown', function (event) {
				if (event.key === 'Enter') {
					event.preventDefault();
					keep.click();
				}
			});
			var offer = button(i18n.saveOffer, 'button', function () {
				form.hidden = false;
				offer.hidden = true;
				says.textContent = '';
				saving = true;
				name.focus();
			});
			var keep = button(i18n.save, 'button', function () {
				keep.disabled = true;
				says.textContent = i18n.working;
				ask('save', Object.assign({}, page.read(), { name: name.value })).then(function () {
					says.textContent = fill(i18n.saved, plain(name.value));
					form.hidden = true;
					offer.hidden = false;
					name.value = '';
					draw(true);
					saving = false;
					// The words "Saved as" stay until the address changes.
					save.hidden = false;
					offer.hidden = true;
				}).catch(function (error) {
					says.textContent = messageOf(error);
				}).then(function () { keep.disabled = false; });
			});
			[label, name, keep].forEach(function (node) { form.appendChild(node); });
			[offer, form, says].forEach(function (node) { save.appendChild(node); });
			save.cetechReset = function () {
				if (!saving) {
					offer.hidden = false;
					says.textContent = '';
				}
			};
		}

		var before = JSON.stringify(page.read());
		page.watch(function (event) {
			if (event && event.target && save.contains(event.target)) {
				return;
			}
			var now = JSON.stringify(page.read());
			if (now !== before) {
				before = now;
				if (save.cetechReset) {
					save.cetechReset();
				}
			}
			draw();
		});

		if (!config.signedIn) {
			draw();
			return;
		}
		ask('list', { on: 'checkout' }).then(function () {
			var byId = function (id) { return state.places.filter(function (place) { return place.id === id; })[0]; };
			// Picked on the product page, or the usual one when no address is there yet. The status line names it.
			var start = byId(state.propose) || (plain(page.read().address_1) ? null : state.places.filter(function (place) { return place.usual && place.complete && place.fits; })[0]);
			if (start) {
				page.write(start).catch(function () { /* WooCommerce says what is wrong with the address. */ });
			}
			draw(true);
		}).catch(function () { draw(); });
	}

	function start() {
		if (config.where === 'product') {
			startProduct();
		} else {
			startCheckout();
		}
	}

	window.CetechDeSavedPlaces = { start: start };
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start);
	} else {
		start();
	}
})(window, document);
