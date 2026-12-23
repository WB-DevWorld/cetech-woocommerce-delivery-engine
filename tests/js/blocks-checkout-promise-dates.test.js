/**
 * @vitest-environment jsdom
 *
 * DE-PROMISE (lane L1): the Blocks cart and checkout print the promised window exactly as the
 * server's PromiseDateRangeFormatter wrote it. The script never builds, prefixes or reformats a
 * delivery date; with no promise it prints the M2 text the payload carries, as before.
 */
import { afterEach, describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const scriptSource = readFileSync(resolve(root, 'assets/frontend/blocks-checkout.js'), 'utf8');

const PROMISE = 'Delivery between Tue 1 Dec and Thu 3 Dec';
const ONE_DAY = 'Delivery on Wed 2 Dec';
const M2 = '3–6 business days';

function loadScript() {
	delete window.CetechDeBlocksCheckout;
	eval(scriptSource);
	return window.CetechDeBlocksCheckout;
}

function line(estimate, extras = {}) {
	const ext = {
		can_edit_context: true,
		needs_reselection: false,
		cart_item_key: 'abcd1234abcd1234',
		product_name: 'Promise QA Lamp',
		quantity: 1,
		locality: 'Accra',
		can_split: false,
		is_pickup: false,
		address_complete: true,
		address_needed: false,
		ui_anchor: 'cetech-de-delivery-abcd1234abcd1234',
		has_matching_location: true,
		destination_summary: 'Accra, Greater Accra',
		matching_location: { country: 'GH', state: 'AA', city: 'Accra', postcode: 'GA-123' },
		delivery_address: { address_1: '4 Harbour', address_2: '', first_name: '', last_name: '', company: '', phone: '' },
		estimate_text: estimate,
		estimate_line: estimate,
		summary_title: 'Standard Delivery',
		summary_meta: 'Accra · ' + estimate,
		summary_line: 'Standard Delivery · Accra · ' + estimate + ' · ₵30.00',
		available_options: [
			{ display_key: 'in_warehouse:delivery:7', label: 'Standard Delivery', estimate_text: M2, selected: true, fulfilment_choice: 'delivery' }
		],
		...extras
	};
	return { key: 'abcd1234abcd1234', name: 'Promise QA Lamp', quantity: 1, extensions: { 'cetech-delivery-engine': ext } };
}

function install(items, extensions = {}, checkout = false) {
	window.cetechDeBlocks = { namespace: 'cetech-delivery-engine', i18n: { change: 'Change', yourDeliveries: 'Your deliveries' } };
	const cart = { items, extensions: { 'cetech-delivery-engine': { notices: [], ...extensions } } };
	window.wp = {
		data: { select: () => ({ getCartData: () => cart }), subscribe: () => {} },
		plugins: { registerPlugin: () => {} }
	};
	document.body.className = checkout ? 'woocommerce-checkout' : '';
	document.body.innerHTML = checkout
		? '<div class="wc-block-checkout"></div>'
		: '<div class="wp-block-woocommerce-filled-cart-block"></div>';
}

function plan(estimate) {
	return [{ heading: 'Accra', is_pickup: false, lines: [{ product: 'Promise QA Lamp', offer: 'Standard Delivery', estimate: 'Standard Delivery · ' + estimate, line: 'Standard Delivery · Accra · ' + estimate, price: '', change_url: '' }] }];
}

afterEach(() => {
	document.body.innerHTML = '';
	document.body.className = '';
	delete window.wp;
	delete window.cetechDeBlocks;
});

describe('Blocks promised dates display', () => {
	it('prints the server promise text verbatim in the cart line', () => {
		install([line(PROMISE)]);
		loadScript().renderDomUi();

		const text = document.querySelector('.cetech-de-blocks-line__line').textContent;
		expect(text).toBe('Standard Delivery · Accra · ' + PROMISE + ' · ₵30.00');
		expect(text.split(' · ')[2]).toBe(PROMISE);
		expect(document.body.textContent).not.toContain('Estimated delivery: ' + PROMISE);
	});

	it('prints a one-day promise verbatim too', () => {
		install([line(ONE_DAY)]);
		loadScript().renderDomUi();

		expect(document.querySelector('.cetech-de-blocks-line__line').textContent.split(' · ')[2]).toBe(ONE_DAY);
	});

	it('uses the compact meta verbatim when the payload has no selection line', () => {
		install([line(PROMISE, { summary_line: null })]);
		loadScript().renderDomUi();

		expect(document.querySelector('.cetech-de-blocks-line__meta').textContent).toBe('Accra · ' + PROMISE);
	});

	it('keeps the M2 text unchanged when the payload carries no promise', () => {
		install([line(M2)]);
		loadScript().renderDomUi();

		expect(document.querySelector('.cetech-de-blocks-line__line').textContent).toBe('Standard Delivery · Accra · ' + M2 + ' · ₵30.00');
		expect(document.body.textContent).not.toContain('Delivery between');
	});

	it('prints the promise verbatim in the checkout delivery plan', () => {
		install([line(PROMISE)], { delivery_plan: plan(PROMISE) }, true);
		loadScript().renderDomUi();

		const offer = document.querySelector('.cetech-de-delivery-plan__offer');
		expect(offer).toBeTruthy();
		expect(offer.textContent).toBe('Standard Delivery · Accra · ' + PROMISE);
	});

	it('redraws the checkout delivery plan when only its day changed', () => {
		install([line('Planned for Tue 1 Dec')], { delivery_plan: plan('Planned for Tue 1 Dec') }, true);
		const api = loadScript();
		api.renderDomUi();
		window.wp.data.select().getCartData().extensions['cetech-delivery-engine'].delivery_plan = plan('Planned for Wed 2 Dec');
		api.renderDomUi();

		expect(document.querySelector('.cetech-de-delivery-plan').textContent).toContain('Planned for Wed 2 Dec');
		expect(document.querySelector('.cetech-de-delivery-plan').textContent).not.toContain('Tue 1 Dec');
	});

	it('prints each Change panel alternative with its server promise text verbatim', () => {
		install([line(PROMISE, {
			available_options: [
				{ display_key: 'in_warehouse:delivery:7', label: 'Standard Delivery', estimate_text: PROMISE, estimate_line: PROMISE, selected: true, fulfilment_choice: 'delivery' },
				{ display_key: 'in_warehouse:delivery:8', label: 'Express Delivery', estimate_text: ONE_DAY, estimate_line: ONE_DAY, selected: false, fulfilment_choice: 'delivery' },
				{ display_key: 'in_warehouse:delivery:9', label: 'Economy Delivery', estimate_text: M2, estimate_line: 'Estimated delivery: ' + M2, selected: false, fulfilment_choice: 'delivery' }
			]
		})]);
		loadScript().renderDomUi();

		const options = Array.from(document.querySelectorAll('select[name="cetech_de_delivery_option_key"] option')).map((o) => o.textContent);
		expect(options).toEqual([
			'Standard Delivery — ' + PROMISE,
			'Express Delivery — ' + ONE_DAY,
			'Economy Delivery — ' + M2
		]);
		expect(document.body.textContent).not.toContain('Estimated delivery: ' + PROMISE);
	});

	it('prints a single Change panel option with its server promise text verbatim', () => {
		install([line(PROMISE, {
			available_options: [
				{ display_key: 'in_warehouse:delivery:7', label: 'Standard Delivery', estimate_text: PROMISE, estimate_line: PROMISE, selected: true, fulfilment_choice: 'delivery' }
			]
		})]);
		loadScript().renderDomUi();

		expect(document.querySelector('.cetech-de-blocks-editor__method-summary').textContent).toBe('Standard Delivery — ' + PROMISE);
	});

	it('escapes the server text instead of interpreting it as markup', () => {
		const hostile = 'Delivery on <img src=x onerror=alert(1)>';
		install([line(hostile)]);
		loadScript().renderDomUi();

		expect(document.querySelector('.cetech-de-blocks-line__line img')).toBeNull();
		expect(document.querySelector('.cetech-de-blocks-line__line').textContent).toContain(hostile);
	});
});
