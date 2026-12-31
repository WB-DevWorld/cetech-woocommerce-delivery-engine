/**
 * @vitest-environment jsdom
 */
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const embedsSource = readFileSync(resolve(root, 'assets/embeds/delivery-embeds.js'), 'utf8');
const selectorSource = readFileSync(resolve(root, 'assets/frontend/product-delivery-selector.js'), 'utf8');

function loadEmbeds() {
	delete window.CetechDeDeliveryStore;
	delete window.CetechDeDeliveryEmbeds;
	eval(embedsSource);
	return window.CetechDeDeliveryEmbeds;
}

function loadSelector() {
	delete window.CetechDeProductDeliverySelector;
	eval(selectorSource);
	return window.CetechDeProductDeliverySelector;
}

const tick = () => new Promise((r) => setTimeout(r, 0));

function okPayload(productId, overrides = {}) {
	return {
		status: 'ok',
		message: '',
		requires_location: true,
		locality: 'Accra',
		has_delivery: true,
		has_pickup: true,
		default_key: 'in_store:delivery:10',
		options: [
			{ display_key: 'in_store:delivery:10', fulfilment_choice: 'delivery', delivery_offer_public_label: 'Standard Delivery', estimate_text: 'Estimated delivery: 2–4 business days', estimate_line: '2–4 business days', price_text: '₵50.00', is_available: true },
			{ display_key: 'in_store:store_pickup:pickup', fulfilment_choice: 'store_pickup', pickup_location_label: 'Accra showroom', pickup_address: 'Independence Avenue', estimate_text: '', is_available: true },
		],
		product: productId,
		...overrides,
	};
}

/** fetch double for the batch endpoint: answers every item it is asked for. */
function batchFetch(calls) {
	return async (url, init) => {
		const body = new URLSearchParams(String(init.body || ''));
		calls.push(body);
		const items = {};
		JSON.parse(body.get('items') || '[]').forEach((item) => {
			items[`${item.product_id}:${item.variation_id}:${item.quantity}`] = okPayload(item.product_id);
		});
		return { json: async () => ({ success: true, data: { items } }) };
	};
}

const locationFields = (prefix = 'cetech_de_matching_') => `
	<div class="cetech-de-matching-location" data-cetech-de-matching-location="1">
		<p data-cetech-de-field="country"><select name="${prefix}country" data-cetech-de-destination-control="country"><option value="">Select…</option><option value="GH">Ghana</option></select></p>
		<p data-cetech-de-reveal="region" hidden><select name="${prefix}state" data-cetech-de-destination-control="region"><option value="">Select…</option><option value="AA">Greater Accra</option></select></p>
		<p data-cetech-de-reveal="locality" hidden><input name="${prefix}city" value="" data-cetech-de-destination-control="locality" /><ul class="cetech-de-locality-results" hidden></ul></p>
		<p data-cetech-de-reveal="postcode" hidden><input name="${prefix}postcode" value="" data-cetech-de-destination-control="postcode" /></p>
		<input type="hidden" name="${prefix}location_key" data-cetech-de-location-key="1" value="" />
	</div>`;

function embeddedSelector(productId = 101) {
	return `
		<div class="cetech-de-embed" data-cetech-de-embed="delivery_selector" data-cetech-de-embed-mode="selector" data-product-id="${productId}" data-cetech-de-form-bridge="${productId}">
			<fieldset class="cetech-de-product-delivery-selector" data-cetech-de-selector="1" data-product-id="${productId}" data-cetech-de-active-choice="delivery">
				<div data-cetech-de-location-panel="1">${locationFields()}</div>
				<input type="hidden" name="cetech_de_pdp_context" value="" data-cetech-de-pdp-context="1" autocomplete="off" />
				<div data-cetech-de-status></div>
				<div data-cetech-de-options>
					<div data-cetech-de-choice-panel="delivery">
						<p class="cetech-de-delivery-option"><label><input type="radio" name="cetech_de_delivery_option_key" value="in_store:delivery:10" checked required /> <span class="cetech-de-delivery-option__label">Standard Delivery</span></label></p>
					</div>
				</div>
			</fieldset>
		</div>`;
}

function infoBlock(productId = 101) {
	return `
		<div class="cetech-de-embed" data-cetech-de-embed="delivery_info" data-cetech-de-embed-mode="info" data-product-id="${productId}">
			<div class="cetech-de-product-delivery-info" data-cetech-de-info="1" data-product-id="${productId}">
				<p data-cetech-de-info-heading="1" hidden></p>
				<p role="status" data-cetech-de-info-status="1"></p>
				<ul data-cetech-de-info-options="1"><li>Server rendered</li></ul>
			</div>
		</div>`;
}

function destinationBlock() {
	return `
		<div class="cetech-de-embed" data-cetech-de-embed="shopping_destination">
			<div class="cetech-de-shopping-destination" data-cetech-de-destination="1" data-cetech-de-destination-set="0">
				<p><span>Deliver to</span> <span data-cetech-de-destination-value="1">Choose a location</span>
				<button type="button" aria-expanded="false" data-cetech-de-destination-toggle="1">Change</button></p>
				<div data-cetech-de-destination-panel="1" hidden>
					${locationFields('cetech_de_destination_')}
					<button type="button" data-cetech-de-destination-save="1">Save</button>
					<p role="status" data-cetech-de-destination-status="1"></p>
				</div>
			</div>
		</div>`;
}

const cartForm = (productId = 101) => `
	<form class="cart" method="post">
		<input class="qty" name="quantity" value="1" />
		<button type="submit" name="add-to-cart" value="${productId}">Add to cart</button>
	</form>`;

beforeEach(() => {
	document.body.innerHTML = '';
	window.cetechDeEmbeds = {
		ajaxUrl: '/wp-admin/admin-ajax.php',
		optionsAction: 'cetech_de_embed_delivery_options',
		optionsNonce: 'n-options',
		destinationAction: 'cetech_de_shopping_destination_save',
		destinationNonce: 'n-destination',
		maxItems: 10,
		i18n: {
			deliveryTo: 'Delivery to %s',
			deliveryFee: 'Delivery fee',
			free: 'Free',
			pickupAt: 'Store Pickup — %s',
			storePickup: 'Store Pickup',
			loading: 'Updating delivery options…',
			error: 'Delivery options are temporarily unavailable. Please try again.',
			saved: 'Saved.',
			saveFailed: 'Your location could not be saved. Please try again.',
			needCountry: 'Choose a country first.',
		},
	};
	window.cetechDeMatchingLocation = { ajaxUrl: '/wp-admin/admin-ajax.php', action: 'cetech_de_matching_location_options', nonce: 'n', productId: 101, geography: {}, i18n: { loading: 'Loading' } };
});

afterEach(() => {
	delete window.CetechDeDeliveryStore;
	delete window.CetechDeDeliveryEmbeds;
	delete window.CetechDeProductDeliverySelector;
	delete window.cetechDeEmbeds;
	delete window.cetechDeMatchingLocation;
});

describe('page store (DE-EMBED-002)', () => {
	it('two instances asking for the same product context share one request', async () => {
		const api = loadEmbeds();
		const batches = [];
		const store = api.createStore({ transport: async (batch) => { batches.push(batch); return { items: { '101:0:1': okPayload(101) } }; } });
		const location = { country: 'GH', state: 'AA', city: 'Accra' };

		const [a, b] = await Promise.all([
			store.request({ productId: 101, quantity: 1, location }),
			store.request({ productId: '101', variationId: '0', quantity: '1', location }),
		]);

		expect(batches).toHaveLength(1);
		expect(batches[0].items).toEqual([{ product_id: 101, variation_id: 0, quantity: 1 }]);
		expect(a).toBe(b);
		expect(a.product).toBe(101);
	});

	it('different products asked for in the same moment travel in one request', async () => {
		const api = loadEmbeds();
		const batches = [];
		const store = api.createStore({ transport: async (batch) => { batches.push(batch); return { items: { '101:0:1': okPayload(101), '202:0:2': okPayload(202) } }; } });

		const results = await Promise.all([
			store.request({ productId: 101, location: { country: 'GH' } }),
			store.request({ productId: 202, quantity: 2, location: { country: 'GH' } }),
		]);

		expect(batches).toHaveLength(1);
		expect(batches[0].items.map((i) => i.product_id)).toEqual([101, 202]);
		expect(results.map((r) => r.product)).toEqual([101, 202]);
	});

	it('different locations are separate requests, and a settled request is asked again', async () => {
		const api = loadEmbeds();
		const batches = [];
		const store = api.createStore({ transport: async (batch) => { batches.push(batch); return { items: { '101:0:1': okPayload(101) } }; } });

		await Promise.all([
			store.request({ productId: 101, location: { country: 'GH', city: 'Accra' } }),
			store.request({ productId: 101, location: { country: 'GH', city: 'Tema' } }),
		]);
		await store.request({ productId: 101, location: { country: 'GH', city: 'Accra' } });

		expect(batches).toHaveLength(3);
	});

	it('a failed request rejects every waiting component', async () => {
		const api = loadEmbeds();
		const store = api.createStore({ transport: async () => { throw new Error('offline'); } });

		const outcomes = await Promise.allSettled([
			store.request({ productId: 101, location: {} }),
			store.request({ productId: 202, location: {} }),
		]);

		expect(outcomes.map((o) => o.status)).toEqual(['rejected', 'rejected']);
	});

	it('a selector location change and the delivery information share one network request', async () => {
		document.body.innerHTML = cartForm() + embeddedSelector() + infoBlock();
		const calls = [];
		window.fetch = batchFetch(calls);
		loadEmbeds();
		loadSelector();

		const country = document.querySelector('[name="cetech_de_matching_country"]');
		country.value = 'GH';
		document.querySelector('[data-cetech-de-matching-location]').dispatchEvent(new Event('change', { bubbles: true }));
		await tick();
		await tick();

		expect(calls).toHaveLength(1);
		expect(calls[0].get('action')).toBe('cetech_de_embed_delivery_options');
		expect(calls[0].get('nonce')).toBe('n-options');
		expect(calls[0].get('country')).toBe('GH');
		expect(JSON.parse(calls[0].get('items'))).toEqual([{ product_id: 101, variation_id: 0, quantity: 1 }]);
		const info = document.querySelector('[data-cetech-de-info]');
		expect(info.querySelector('[data-cetech-de-info-heading]').textContent).toBe('Delivery to Accra');
		expect(info.textContent).toContain('Delivery fee: ₵50.00');
		expect(info.textContent).not.toContain('Server rendered');
	});

	it('the shared request leaves the area out only for a page without the field', async () => {
		const calls = [];
		window.fetch = batchFetch(calls);
		const store = loadEmbeds().createStore();
		await store.request({ productId: 101, location: { country: 'GH', city: 'Accra', no_area_field: true } });
		await store.request({ productId: 202, location: { country: 'GH', city: 'Accra' } });
		expect(calls.map((c) => c.get('area'))).toEqual([null, '']);
	});

	it('without the embeds store the selector keeps its own product-page endpoint', async () => {
		document.body.innerHTML = cartForm() + embeddedSelector();
		const bodies = [];
		window.fetch = async (_url, init) => {
			bodies.push(new URLSearchParams(String(init.body || '')));
			return { json: async () => ({ success: true, data: okPayload(101) }) };
		};
		loadSelector();

		document.querySelector('[name="cetech_de_matching_country"]').value = 'GH';
		document.querySelector('[data-cetech-de-matching-location]').dispatchEvent(new Event('change', { bubbles: true }));
		await tick();

		expect(bodies).toHaveLength(1);
		expect(bodies[0].get('action')).toBe('cetech_de_matching_location_options');
	});
});

describe('form bridge (DE-EMBED-002)', () => {
	it('associates every selector control with the product add-to-cart form, including later ones', async () => {
		document.body.innerHTML = cartForm() + embeddedSelector();
		loadSelector();

		const form = document.querySelector('form.cart');
		expect(form.id).toBe('cetech-de-cart-form-101');
		expect(document.querySelector('[data-cetech-de-embed]').getAttribute('data-cetech-de-form-bridge-state')).toBe('bridged');
		const controls = document.querySelectorAll('[data-cetech-de-selector] input, [data-cetech-de-selector] select');
		expect(controls.length).toBeGreaterThan(3);
		controls.forEach((control) => expect(control.getAttribute('form')).toBe('cetech-de-cart-form-101'));
		expect(form.elements.namedItem('cetech_de_delivery_option_key')).not.toBeNull();
		expect(form.querySelector('form')).toBeNull();

		const later = document.createElement('input');
		later.type = 'radio';
		later.name = 'cetech_de_delivery_option_key';
		later.value = 'in_store:store_pickup:pickup';
		document.querySelector('[data-cetech-de-options]').appendChild(later);
		await tick();
		expect(later.getAttribute('form')).toBe('cetech-de-cart-form-101');
	});

	it('keeps an existing form id and writes the payload when the form is submitted', () => {
		document.body.innerHTML = cartForm().replace('<form class="cart"', '<form class="cart" id="theme-form"') + embeddedSelector();
		loadSelector();

		const form = document.getElementById('theme-form');
		const payload = document.querySelector('[data-cetech-de-pdp-context]');
		payload.value = '';
		form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));

		expect(payload.getAttribute('form')).toBe('theme-form');
		expect(JSON.parse(payload.value).display_key).toBe('in_store:delivery:10');
		const data = new FormData(form);
		expect(data.get('cetech_de_delivery_option_key')).toBe('in_store:delivery:10');
	});

	it('finds a variable product form by its product id and leaves a selector inside a form alone', () => {
		document.body.innerHTML = '<form class="variations_form cart" data-product_id="101"></form>' + embeddedSelector();
		loadSelector();
		expect(document.querySelector('form.variations_form').id).toBe('cetech-de-cart-form-101');

		document.body.innerHTML = '<form class="cart"><button name="add-to-cart" value="101"></button>' + embeddedSelector() + '</form>';
		loadSelector();
		expect(document.querySelector('form.cart').id).toBe('');
		expect(document.querySelector('[name="cetech_de_delivery_option_key"]').hasAttribute('form')).toBe(false);
	});

	it('marks the bridge as unused when the page has no form for the product', () => {
		document.body.innerHTML = cartForm(202) + embeddedSelector(101);
		loadSelector();

		expect(document.querySelector('[data-cetech-de-embed]').getAttribute('data-cetech-de-form-bridge-state')).toBe('none');
		expect(document.querySelector('form.cart').id).toBe('');
	});
});

describe('delivery information', () => {
	it('renders only what the server returned, escaped', () => {
		document.body.innerHTML = infoBlock();
		const api = loadEmbeds();
		const info = document.querySelector('[data-cetech-de-info]');

		api.renderInfo(info, okPayload(101, {
			locality: '<b>Accra</b>',
			options: [
				{ fulfilment_choice: 'delivery', delivery_offer_public_label: '<img src=x onerror=alert(1)>', estimate_line: '2 days', price_text: '₵50.00', is_available: true },
				{ fulfilment_choice: 'delivery', delivery_offer_public_label: 'No estimate', estimate_text: '', is_available: true },
				{ fulfilment_choice: 'delivery', delivery_offer_public_label: 'Unavailable', estimate_line: '1 day', is_available: false },
				{ fulfilment_choice: 'store_pickup', pickup_location_label: 'Accra showroom', is_available: true },
			],
		}));

		expect(info.querySelector('img')).toBeNull();
		expect(info.querySelector('b')).toBeNull();
		expect(info.querySelector('[data-cetech-de-info-heading]').textContent).toBe('Delivery to <b>Accra</b>');
		const items = info.querySelectorAll('[data-cetech-de-info-options] li');
		expect(items).toHaveLength(2);
		expect(items[0].textContent).toContain('Delivery fee: ₵50.00');
		expect(items[1].textContent).toBe('Store Pickup — Accra showroomFree');
		expect(info.textContent).not.toContain('No estimate');
		expect(info.textContent).not.toContain('Unavailable');
	});

	it('shows the server message when delivery needs a more precise place', () => {
		document.body.innerHTML = infoBlock();
		const api = loadEmbeds();
		const info = document.querySelector('[data-cetech-de-info]');

		api.renderInfo(info, { status: 'need_precision', message: 'Select your City / Town to see the exact delivery fee.', options: [], locality: '' });

		expect(info.querySelector('[data-cetech-de-info-status]').textContent).toBe('Select your City / Town to see the exact delivery fee.');
		expect(info.querySelector('[data-cetech-de-info-heading]').hidden).toBe(true);
	});
});

describe('shopping destination (DE-CTX-007, advisory)', () => {
	function destinationFetch(calls, response) {
		return async (url, init) => {
			const body = new URLSearchParams(String(init.body || ''));
			calls.push(body);
			if (body.get('action') === 'cetech_de_shopping_destination_save') {
				return { json: async () => response };
			}
			const items = {};
			JSON.parse(body.get('items') || '[]').forEach((item) => {
				items[`${item.product_id}:${item.variation_id}:${item.quantity}`] = okPayload(item.product_id);
			});
			return { json: async () => ({ success: true, data: { items } }) };
		};
	}

	it('saves, shows the place, and seeds a product-page selector the shopper has not edited', async () => {
		document.body.innerHTML = destinationBlock() + cartForm() + embeddedSelector() + infoBlock();
		const calls = [];
		window.fetch = destinationFetch(calls, { success: true, data: { label: 'Accra', message: 'Saved.', location: { country: 'GH', state: 'AA', city: 'Accra', postcode: '', canonical_location_key: 'gh-accra' } } });
		loadEmbeds();
		loadSelector();

		document.querySelector('[data-cetech-de-destination-toggle]').click();
		expect(document.querySelector('[data-cetech-de-destination-panel]').hidden).toBe(false);
		document.querySelector('[name="cetech_de_destination_country"]').value = 'GH';
		document.querySelector('[data-cetech-de-destination-save]').click();
		await tick();
		await tick();
		await tick();

		const save = calls.find((c) => c.get('action') === 'cetech_de_shopping_destination_save');
		expect(save.get('nonce')).toBe('n-destination');
		expect(save.get('country')).toBe('GH');
		expect(document.querySelector('[data-cetech-de-destination-value]').textContent).toBe('Accra');
		expect(document.querySelector('[data-cetech-de-destination-panel]').hidden).toBe(true);
		expect(document.querySelector('[data-cetech-de-destination-status]').textContent).toBe('Saved.');

		const selector = document.querySelector('[data-cetech-de-selector]');
		expect(selector.querySelector('[name="cetech_de_matching_city"]').value).toBe('Accra');
		expect(selector.querySelector('[name="cetech_de_matching_location_key"]').value).toBe('gh-accra');
		const options = calls.filter((c) => c.get('action') === 'cetech_de_embed_delivery_options');
		expect(options).toHaveLength(1);
		expect(options[0].get('city')).toBe('Accra');
		expect(document.querySelector('[data-cetech-de-info] [data-cetech-de-info-heading]').textContent).toBe('Delivery to Accra');
	});

	it('does not overwrite a location the shopper typed on this page', async () => {
		document.body.innerHTML = cartForm() + embeddedSelector();
		window.fetch = batchFetch([]);
		const api = loadEmbeds();
		loadSelector();
		const selector = document.querySelector('[data-cetech-de-selector]');
		selector.querySelector('[name="cetech_de_matching_city"]').value = 'Tema';
		selector.setAttribute('data-cetech-de-location-edited', '1');

		window.CetechDeDeliveryStore.setLocation({ country: 'GH', city: 'Accra' }, { source: 'destination' });

		expect(selector.querySelector('[name="cetech_de_matching_city"]').value).toBe('Tema');
		expect(api.seedSelector(selector, { country: 'GH', city: 'Accra' })).toBe(false);
	});

	it('replaces the default country, and never seeds a country the product does not offer', () => {
		document.body.innerHTML = `
			<fieldset data-cetech-de-selector="1">
				<fieldset data-cetech-de-matching-location="1" data-cetech-de-default-place="1">
					<input type="hidden" name="cetech_de_matching_country" value="GH" />
					<input type="text" name="cetech_de_matching_state" value="" />
					<input type="text" name="cetech_de_matching_city" value="" />
				</fieldset>
			</fieldset>`;
		window.fetch = batchFetch([]);
		const api = loadEmbeds();
		const selector = document.querySelector('[data-cetech-de-selector]');
		const city = selector.querySelector('[name="cetech_de_matching_city"]');

		expect(api.seedSelector(selector, { country: 'NG', city: 'Lagos' }, true)).toBe(false);
		expect(city.value).toBe('');
		expect(api.seedSelector(selector, { country: 'GH', state: 'AA', city: 'Accra' }, true)).not.toBe(false);
		expect(city.value).toBe('Accra');
		expect(api.seedSelector(selector, { country: 'GH', city: 'Tema' }, true)).toBe(false);
	});

	it('asks for a country first and reports a refused save', async () => {
		document.body.innerHTML = destinationBlock();
		const calls = [];
		window.fetch = destinationFetch(calls, { success: false, data: { message: 'Your location could not be saved. Please try again.' } });
		loadEmbeds();

		document.querySelector('[data-cetech-de-destination-save]').click();
		await tick();
		expect(calls).toHaveLength(0);
		expect(document.querySelector('[data-cetech-de-destination-status]').textContent).toBe('Choose a country first.');

		document.querySelector('[name="cetech_de_destination_country"]').value = 'GH';
		document.querySelector('[data-cetech-de-destination-save]').click();
		await tick();
		await tick();
		expect(calls).toHaveLength(1);
		expect(document.querySelector('[data-cetech-de-destination-status]').textContent).toBe('Your location could not be saved. Please try again.');
		expect(document.querySelector('[data-cetech-de-destination-value]').textContent).toBe('Choose a location');
	});

	it('uses the cart editor place picker when it is loaded', () => {
		document.body.innerHTML = destinationBlock();
		const bound = [];
		window.CetechDeCartContextEditor = { bindDestination: (node) => bound.push(node) };
		loadEmbeds();

		expect(bound).toHaveLength(1);
		expect(bound[0].hasAttribute('data-cetech-de-destination')).toBe(true);
		delete window.CetechDeCartContextEditor;
	});
});

describe('Gate A 2.12: the shopper context is read in the browser, not printed in page HTML', () => {
	const accra = { country: 'GH', state: 'AA', city: 'Accra', postcode: '', canonical_location_key: 'gh-accra' };

	function contextFetch(calls, context) {
		return async (_url, init) => {
			const body = new URLSearchParams(String(init.body || ''));
			calls.push(body);
			if (body.get('action') === 'cetech_de_shopping_context') {
				if (context instanceof Error) {
					throw context;
				}
				return { json: async () => context };
			}
			const items = {};
			JSON.parse(body.get('items') || '[]').forEach((item) => {
				items[`${item.product_id}:${item.variation_id}:${item.quantity}`] = okPayload(item.product_id);
			});
			return { json: async () => ({ success: true, data: { items } }) };
		};
	}

	const byAction = (calls, action) => calls.filter((c) => c.get('action') === action);

	function hookSelector(country) {
		return `
			<form class="cart" method="post">
				<input class="qty" name="quantity" value="1" />
				<fieldset class="cetech-de-product-delivery-selector" data-cetech-de-selector="1" data-product-id="101" data-cetech-de-active-choice="delivery">
					<div data-cetech-de-location-panel="1">${locationFields()}</div>
					<div data-cetech-de-status></div>
					<div data-cetech-de-options></div>
				</fieldset>
				<button type="submit" name="add-to-cart" value="101">Add to cart</button>
			</form>`.replace('<option value="GH">', country ? '<option value="GH" selected>' : '<option value="GH">');
	}

	beforeEach(() => {
		window.cetechDeEmbeds.contextAction = 'cetech_de_shopping_context';
		window.cetechDeEmbeds.contextNonce = 'n-context';
	});

	it('reads once per page, shows the saved destination and seeds the components with no location', async () => {
		document.body.innerHTML = destinationBlock() + destinationBlock() + cartForm() + embeddedSelector() + infoBlock();
		const calls = [];
		window.fetch = contextFetch(calls, { success: true, data: { destination: { label: 'Accra', location: accra }, location: accra } });
		loadEmbeds();
		loadSelector();
		await tick();
		await tick();
		await tick();

		const reads = byAction(calls, 'cetech_de_shopping_context');
		expect(reads).toHaveLength(1);
		expect(reads[0].get('nonce')).toBe('n-context');
		document.querySelectorAll('[data-cetech-de-destination]').forEach((root) => {
			expect(root.querySelector('[data-cetech-de-destination-value]').textContent).toBe('Accra');
			expect(root.getAttribute('data-cetech-de-destination-set')).toBe('1');
			expect(root.querySelector('[name="cetech_de_destination_country"]').value).toBe('GH');
			expect(root.querySelector('[name="cetech_de_destination_state"]').value).toBe('AA');
			expect(root.querySelector('[name="cetech_de_destination_city"]').value).toBe('Accra');
			expect(root.querySelector('[name="cetech_de_destination_location_key"]').value).toBe('gh-accra');
		});

		const selector = document.querySelector('[data-cetech-de-selector]');
		expect(selector.querySelector('[name="cetech_de_matching_city"]').value).toBe('Accra');
		expect(selector.querySelector('[name="cetech_de_matching_location_key"]').value).toBe('gh-accra');
		const options = byAction(calls, 'cetech_de_embed_delivery_options');
		expect(options).toHaveLength(1);
		expect(options[0].get('city')).toBe('Accra');
		const info = document.querySelector('[data-cetech-de-info]');
		expect(info.querySelector('[data-cetech-de-info-heading]').textContent).toBe('Delivery to Accra');
		expect(info.textContent).toContain('Delivery fee: ₵50.00');
	});

	it('keeps the product page\'s own browsing location and still refreshes the information', async () => {
		document.body.innerHTML = destinationBlock() + hookSelector(true) + infoBlock();
		const tema = { country: 'GH', state: 'AA', city: 'Tema', postcode: '', canonical_location_key: 'gh-tema' };
		const calls = [];
		window.fetch = contextFetch(calls, { success: true, data: { destination: { label: 'Accra', location: accra }, location: tema } });
		const selector = document.querySelector('[data-cetech-de-selector]');
		selector.querySelector('[name="cetech_de_matching_city"]').value = 'Tema';
		loadEmbeds();
		loadSelector();
		await tick();
		await tick();
		await tick();

		expect(selector.querySelector('[name="cetech_de_matching_city"]').value).toBe('Tema');
		const options = byAction(calls, 'cetech_de_embed_delivery_options');
		expect(options).toHaveLength(1);
		expect(options[0].get('city')).toBe('Tema');
		expect(document.querySelector('[data-cetech-de-destination-value]').textContent).toBe('Accra');
	});

	it('does not overwrite a location the selector already asked for before the context arrives', async () => {
		// With promised dates on, the selector asks at load, so its location is in the store first.
		window.cetechDeMatchingLocation.refreshOnLoad = true;
		document.body.innerHTML = hookSelector(true) + infoBlock();
		const calls = [];
		window.fetch = contextFetch(calls, { success: true, data: { destination: null, location: accra } });
		const selector = document.querySelector('[data-cetech-de-selector]');
		selector.querySelector('[name="cetech_de_matching_city"]').value = 'Tema';
		loadEmbeds();
		loadSelector();
		await tick();
		await tick();
		await tick();

		expect(byAction(calls, 'cetech_de_shopping_context')).toHaveLength(1);
		expect(selector.querySelector('[name="cetech_de_matching_city"]').value).toBe('Tema');
		expect(selector.querySelector('[name="cetech_de_matching_location_key"]').value).toBe('');
		const options = byAction(calls, 'cetech_de_embed_delivery_options');
		expect(options.map((c) => c.get('city'))).toEqual(['Tema']);
	});

	it('with nothing saved, or a failed read, the page stays as the server printed it', async () => {
		for (const context of [{ success: true, data: { destination: null, location: null } }, { success: false, data: { message: '' } }, new Error('offline')]) {
			document.body.innerHTML = destinationBlock() + cartForm() + embeddedSelector() + infoBlock();
			const before = document.body.innerHTML;
			const calls = [];
			window.fetch = contextFetch(calls, context);
			loadEmbeds();
			loadSelector();
			await tick();
			await tick();

			expect(byAction(calls, 'cetech_de_shopping_context')).toHaveLength(1);
			expect(byAction(calls, 'cetech_de_embed_delivery_options')).toHaveLength(0);
			expect(document.querySelector('[data-cetech-de-destination-value]').textContent).toBe('Choose a location');
			expect(document.querySelector('[data-cetech-de-destination]').getAttribute('data-cetech-de-destination-set')).toBe('0');
			expect(document.querySelector('[data-cetech-de-info-options]').textContent).toContain('Server rendered');
			expect(before).toContain('Choose a location');
		}
	});

	it('does not read on a page without an embed', async () => {
		document.body.innerHTML = hookSelector(false);
		const calls = [];
		window.fetch = contextFetch(calls, { success: true, data: { destination: null, location: accra } });
		loadEmbeds();
		await tick();

		expect(calls).toHaveLength(0);
	});

	it('leaves a destination panel the shopper already opened, and shows the label only', () => {
		document.body.innerHTML = destinationBlock();
		const api = loadEmbeds();
		const root = document.querySelector('[data-cetech-de-destination]');
		root.querySelector('[data-cetech-de-destination-panel]').hidden = false;
		root.querySelector('[name="cetech_de_destination_city"]').value = 'Tema';

		expect(api.showDestination(root, { label: 'Accra', location: accra })).toBe(true);
		expect(root.querySelector('[data-cetech-de-destination-value]').textContent).toBe('Accra');
		expect(root.querySelector('[name="cetech_de_destination_city"]').value).toBe('Tema');
	});

	it('never sets a place key for a region the picker cannot show', () => {
		document.body.innerHTML = destinationBlock();
		const api = loadEmbeds();
		const root = document.querySelector('[data-cetech-de-destination]');

		api.showDestination(root, { label: 'Kumasi', location: { country: 'GH', state: 'AH', city: 'Kumasi', canonical_location_key: 'gh-kumasi' } });

		expect(root.querySelector('[name="cetech_de_destination_country"]').value).toBe('GH');
		expect(root.querySelector('[name="cetech_de_destination_state"]').value).toBe('');
		expect(root.querySelector('[name="cetech_de_destination_location_key"]').value).toBe('');
		expect(root.querySelector('[data-cetech-de-destination-value]').textContent).toBe('Kumasi');
	});

	it('the label is text, never markup', () => {
		document.body.innerHTML = destinationBlock();
		const api = loadEmbeds();
		const root = document.querySelector('[data-cetech-de-destination]');

		api.showDestination(root, { label: '<img src=x onerror="window.__pwned=1">', location: {} });

		expect(root.querySelector('img')).toBeNull();
		expect(window.__pwned).toBeUndefined();
	});
});
