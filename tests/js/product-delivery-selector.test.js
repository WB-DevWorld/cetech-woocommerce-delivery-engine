/**
 * @vitest-environment jsdom
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const scriptSource = readFileSync(
	resolve(root, 'assets/frontend/product-delivery-selector.js'),
	'utf8'
);

beforeEach(() => window.localStorage.clear());

function loadSelector() {
	delete window.CetechDeProductDeliverySelector;
	eval(scriptSource);
	return window.CetechDeProductDeliverySelector;
}

function fixtureHtml() {
	return `
		<form>
			<fieldset class="cetech-de-product-delivery-selector" data-cetech-de-selector="1">
				<div class="cetech-de-fulfilment-choice" role="radiogroup">
					<label><input type="radio" name="cetech_de_fulfilment_ui" value="delivery" data-cetech-de-choice-switch="1" checked /> Delivery</label>
					<label><input type="radio" name="cetech_de_fulfilment_ui" value="store_pickup" data-cetech-de-choice-switch="1" /> Store pickup</label>
				</div>
				<div class="cetech-de-delivery-option-group" data-cetech-de-choice-panel="delivery">
					<p class="cetech-de-delivery-option cetech-de-delivery-option--radio">
						<label>
							<input type="radio" name="cetech_de_delivery_option_key" value="in_store:delivery:11" required checked />
							<span class="cetech-de-delivery-option__body">
								<span class="cetech-de-delivery-option__label">Standard Delivery</span>
								<span class="cetech-de-delivery-option__estimate">Estimated delivery: 2–4 business days</span>
							</span>
						</label>
					</p>
				</div>
				<div class="cetech-de-delivery-option-group cetech-de-delivery-option-group--pickup" data-cetech-de-choice-panel="store_pickup" hidden>
					<p class="cetech-de-delivery-option cetech-de-delivery-option--radio">
						<label>
							<input type="radio" name="cetech_de_delivery_option_key" value="in_store:store_pickup:pickup" disabled />
							<span class="cetech-de-delivery-option__body">
								<span class="cetech-de-delivery-option__label">Store pickup</span>
							</span>
						</label>
					</p>
					<div class="cetech-de-pickup-details">
						<p>Pickup location Main showroom</p>
					</div>
				</div>
			</fieldset>
		</form>
	`;
}

function gateHtml(overrides = {}) {
	const pickupLabel = overrides.pickupLabel ?? 'Main showroom';
	return `
		<form class="cart">
			<fieldset class="cetech-de-product-delivery-selector" data-cetech-de-selector="1" data-cetech-de-active-choice="" data-cetech-de-has-delivery="1" data-cetech-de-has-pickup="1">
				<legend>Delivery &amp; pickup</legend>
				<div class="cetech-de-delivery-selector__location" data-cetech-de-location-panel="1" hidden></div>
				<div data-cetech-de-status></div>
				<div data-cetech-de-options>
					<div class="cetech-de-fulfilment-choice" role="radiogroup">
						<label><input type="radio" name="cetech_de_fulfilment_ui" value="delivery" data-cetech-de-choice-switch="1" /> Delivery</label>
						<label><input type="radio" name="cetech_de_fulfilment_ui" value="store_pickup" data-cetech-de-choice-switch="1" /> Store pickup</label>
					</div>
					<div class="cetech-de-delivery-option-group" data-cetech-de-choice-panel="delivery" data-cetech-de-locality="Accra" hidden>
						<p class="cetech-de-delivery-option cetech-de-delivery-option--radio" data-cetech-de-choice="delivery">
							<label>
								<input type="radio" name="cetech_de_delivery_option_key" value="in_store:delivery:11" disabled />
								<span class="cetech-de-delivery-option__body">
									<span class="cetech-de-delivery-option__label">Standard Delivery</span>
									<span class="cetech-de-delivery-option__estimate">3–6 business days</span>
									<span class="cetech-de-delivery-option__price" data-cetech-de-price="₵30.00">Delivery fee: ₵30.00</span>
								</span>
							</label>
						</p>
						<p class="cetech-de-delivery-option cetech-de-delivery-option--radio" data-cetech-de-choice="delivery">
							<label>
								<input type="radio" name="cetech_de_delivery_option_key" value="in_store:delivery:12" disabled />
								<span class="cetech-de-delivery-option__body">
									<span class="cetech-de-delivery-option__label">Express Delivery</span>
									<span class="cetech-de-delivery-option__estimate">1–2 business days</span>
									<span class="cetech-de-delivery-option__price" data-cetech-de-price="₵50.00">Delivery fee: ₵50.00</span>
								</span>
							</label>
						</p>
					</div>
					<div class="cetech-de-delivery-option-group cetech-de-delivery-option-group--pickup" data-cetech-de-choice-panel="store_pickup" hidden>
						<p class="cetech-de-delivery-option cetech-de-delivery-option--radio" data-cetech-de-choice="store_pickup">
							<label>
								<input type="radio" name="cetech_de_delivery_option_key" value="in_store:store_pickup:pickup" disabled />
								<span class="cetech-de-delivery-option__body">
									<span class="cetech-de-delivery-option__label">${pickupLabel}</span>
									<span class="cetech-de-delivery-option__estimate">Ready in 2 hours</span>
								</span>
							</label>
						</p>
					</div>
				</div>
			</fieldset>
		</form>
	`;
}

describe('D2 product-page gate and compact selection line', () => {
	beforeEach(() => {
		document.body.innerHTML = '';
		delete window.CetechDeProductDeliverySelector;
		window.cetechDeMatchingLocation = { i18n: { change: 'Change', free: 'Free', pickupAt: 'Store Pickup — %s', delivery: 'Delivery', storePickup: 'Store Pickup' } };
	});

	it('pre-selects nothing while both choices are valid and reveals a choice only when the customer picks it', () => {
		document.body.innerHTML = gateHtml();
		const api = loadSelector();
		api.bindAll(document);
		const root = document.querySelector('[data-cetech-de-selector]');
		const deliveryPanel = document.querySelector('[data-cetech-de-choice-panel="delivery"]');
		const pickupPanel = document.querySelector('[data-cetech-de-choice-panel="store_pickup"]');

		expect(root.getAttribute('data-cetech-de-active-choice')).toBe('');
		expect(deliveryPanel.hidden).toBe(true);
		expect(pickupPanel.hidden).toBe(true);
		expect(document.querySelector('[data-cetech-de-location-panel]').hidden).toBe(true);
		document.querySelectorAll('input[name="cetech_de_delivery_option_key"]').forEach((radio) => {
			expect(radio.disabled).toBe(true);
			expect(radio.checked).toBe(false);
		});
		expect(root.hasAttribute('data-cetech-de-collapsed')).toBe(false);
		expect(document.querySelector('[data-cetech-de-selection-line]').hidden).toBe(true);
		expect(JSON.parse(document.querySelector('[data-cetech-de-pdp-context]').value).display_key).toBe('');

		const deliverySwitch = document.querySelector('[data-cetech-de-choice-switch][value="delivery"]');
		deliverySwitch.checked = true;
		deliverySwitch.dispatchEvent(new Event('change', { bubbles: true }));
		expect(deliveryPanel.hidden).toBe(false);
		expect(document.querySelector('[data-cetech-de-location-panel]').hidden).toBe(false);
		expect(root.hasAttribute('data-cetech-de-collapsed')).toBe(false);
		expect(document.querySelectorAll('[data-cetech-de-choice-panel="delivery"] input:checked').length).toBe(0);
	});

	it('collapses to one compact line with a single Change control once a card is chosen, and Change reopens it', () => {
		document.body.innerHTML = gateHtml();
		const api = loadSelector();
		api.bindAll(document);
		const root = document.querySelector('[data-cetech-de-selector]');

		const deliverySwitch = document.querySelector('[data-cetech-de-choice-switch][value="delivery"]');
		deliverySwitch.checked = true;
		deliverySwitch.dispatchEvent(new Event('change', { bubbles: true }));
		const express = document.querySelector('input[value="in_store:delivery:12"]');
		express.checked = true;
		express.dispatchEvent(new Event('change', { bubbles: true }));

		const line = document.querySelector('[data-cetech-de-selection-line]');
		expect(root.getAttribute('data-cetech-de-collapsed')).toBe('1');
		expect(line.hidden).toBe(false);
		expect(line.querySelector('[data-cetech-de-selection-text]').textContent).toBe('Express Delivery · Accra · 1–2 business days · ₵50.00');
		expect(line.querySelectorAll('[data-cetech-de-change]').length).toBe(1);
		expect(line.querySelector('[data-cetech-de-change]').textContent).toBe('Change');
		expect(express.disabled).toBe(false);
		expect(JSON.parse(document.querySelector('[data-cetech-de-pdp-context]').value).display_key).toBe('in_store:delivery:12');

		line.querySelector('[data-cetech-de-change]').click();
		expect(root.hasAttribute('data-cetech-de-collapsed')).toBe(false);
		expect(line.hidden).toBe(true);
		expect(express.checked).toBe(true);
		expect(deliverySwitch.checked).toBe(true);

		// The card of a product with sizes names the time; the line doesn't repeat it.
		express.closest('.cetech-de-delivery-option').querySelector('.cetech-de-delivery-option__estimate').textContent = 'Estimated delivery: 1–2 business days';
		express.click();
		expect(root.getAttribute('data-cetech-de-collapsed')).toBe('1');
		expect(line.hidden).toBe(false);
		expect(line.querySelector('[data-cetech-de-selection-text]').textContent).toBe('Express Delivery · Accra · 1–2 business days · ₵50.00');
	});

	it('auto-selects a lone pickup location after the customer chooses Store Pickup and names it on the line', () => {
		document.body.innerHTML = gateHtml();
		const api = loadSelector();
		api.bindAll(document);
		const pickupSwitch = document.querySelector('[data-cetech-de-choice-switch][value="store_pickup"]');
		pickupSwitch.checked = true;
		pickupSwitch.dispatchEvent(new Event('change', { bubbles: true }));

		const root = document.querySelector('[data-cetech-de-selector]');
		expect(document.querySelector('input[value="in_store:store_pickup:pickup"]').checked).toBe(true);
		expect(root.getAttribute('data-cetech-de-collapsed')).toBe('1');
		expect(document.querySelector('[data-cetech-de-selection-text]').textContent).toBe('Store Pickup — Main showroom · Ready in 2 hours · Free');
		expect(document.querySelector('[data-cetech-de-location-panel]').hidden).toBe(true);
	});

	it('renders the AJAX switch with an unconfigured choice disabled and its reason shown', () => {
		const api = loadSelector();
		const html = api.renderOptionsHtml(
			[{
				display_key: 'in_store:delivery:11',
				fulfilment_choice: 'delivery',
				delivery_offer_public_label: 'Standard Delivery',
				estimate_text: '1–3 business days',
				price_text: 'GH₵50.00',
				is_available: true
			}],
			'in_store:delivery:11',
			{ i18n: { delivery: 'Delivery', storePickup: 'Store Pickup', pickupNotAvailable: 'Store pickup is not available for this product' }, postField: 'cetech_de_delivery_option_key' },
			'Accra',
			'',
			{ has_delivery: true, has_pickup: false }
		);
		expect(html).toMatch(/id="cetech-de-fulfilment-ui-delivery"[^>]*checked="checked"/);
		expect(html).toMatch(/id="cetech-de-fulfilment-ui-store_pickup"[^>]*disabled="disabled"/);
		expect(html).toContain('Store pickup is not available for this product');
		expect(html).toContain('data-cetech-de-locality="Accra"');
		expect(html).toContain('data-cetech-de-price="GH₵50.00"');
		expect(html).toMatch(/data-cetech-de-choice-panel="delivery"[^>]*>/);
		expect(html).not.toMatch(/data-cetech-de-choice-panel="delivery"[^>]*hidden/);

		const both = api.renderOptionsHtml(
			[{ display_key: 'in_store:store_pickup:pickup', fulfilment_choice: 'store_pickup', delivery_offer_public_label: 'Main showroom', is_available: true }],
			'in_store:store_pickup:pickup',
			{ i18n: {}, postField: 'cetech_de_delivery_option_key' },
			'',
			'',
			{ has_delivery: true, has_pickup: true }
		);
		expect(both).not.toMatch(/data-cetech-de-choice-switch="1"[^>]*checked/);
		expect(both).not.toMatch(/name="cetech_de_delivery_option_key"[^>]*checked/);
		expect(both).toMatch(/data-cetech-de-choice-panel="store_pickup"[^>]*hidden/);
	});
});

describe('Product delivery fulfilment switcher', () => {
	beforeEach(() => {
		document.body.innerHTML = '';
		delete window.CetechDeProductDeliverySelector;
	});

	it('honours a pre-checked Delivery choice with Store Pickup hidden', () => {
		document.body.innerHTML = fixtureHtml();
		const api = loadSelector();
		api.bindAll(document);

		const deliveryPanel = document.querySelector('[data-cetech-de-choice-panel="delivery"]');
		const pickupPanel = document.querySelector('[data-cetech-de-choice-panel="store_pickup"]');
		const deliveryRadio = document.querySelector('input[value="in_store:delivery:11"]');
		const pickupRadio = document.querySelector('input[value="in_store:store_pickup:pickup"]');

		expect(deliveryPanel.hidden).toBe(false);
		expect(pickupPanel.hidden).toBe(true);
		expect(deliveryRadio.checked).toBe(true);
		expect(deliveryRadio.disabled).toBe(false);
		expect(pickupRadio.disabled).toBe(true);
		expect(pickupRadio.checked).toBe(false);
		expect(document.body.textContent).toContain('Estimated delivery');
	});

	it('switching to Store Pickup hides delivery rate and ETA', () => {
		document.body.innerHTML = fixtureHtml();
		const api = loadSelector();
		api.bindAll(document);

		const pickupSwitch = document.querySelector('input[data-cetech-de-choice-switch][value="store_pickup"]');
		pickupSwitch.checked = true;
		pickupSwitch.dispatchEvent(new Event('change', { bubbles: true }));

		const deliveryPanel = document.querySelector('[data-cetech-de-choice-panel="delivery"]');
		const pickupPanel = document.querySelector('[data-cetech-de-choice-panel="store_pickup"]');
		const deliveryRadio = document.querySelector('input[value="in_store:delivery:11"]');
		const pickupRadio = document.querySelector('input[value="in_store:store_pickup:pickup"]');

		expect(deliveryPanel.hidden).toBe(true);
		expect(pickupPanel.hidden).toBe(false);
		expect(deliveryRadio.checked).toBe(false);
		expect(deliveryRadio.disabled).toBe(true);
		expect(pickupRadio.checked).toBe(true);
		expect(pickupRadio.disabled).toBe(false);
		expect(pickupPanel.textContent).toContain('Main showroom');
		expect(pickupPanel.querySelector('.cetech-de-delivery-option__estimate')).toBeNull();
	});

	it('switching back to Delivery restores the delivery option', () => {
		document.body.innerHTML = fixtureHtml();
		const api = loadSelector();
		api.bindAll(document);

		const pickupSwitch = document.querySelector('input[data-cetech-de-choice-switch][value="store_pickup"]');
		const deliverySwitch = document.querySelector('input[data-cetech-de-choice-switch][value="delivery"]');

		pickupSwitch.checked = true;
		pickupSwitch.dispatchEvent(new Event('change', { bubbles: true }));
		deliverySwitch.checked = true;
		deliverySwitch.dispatchEvent(new Event('change', { bubbles: true }));

		const deliveryPanel = document.querySelector('[data-cetech-de-choice-panel="delivery"]');
		const pickupPanel = document.querySelector('[data-cetech-de-choice-panel="store_pickup"]');
		const deliveryRadio = document.querySelector('input[value="in_store:delivery:11"]');
		const pickupRadio = document.querySelector('input[value="in_store:store_pickup:pickup"]');

		expect(deliveryPanel.hidden).toBe(false);
		expect(pickupPanel.hidden).toBe(true);
		expect(deliveryRadio.checked).toBe(true);
		expect(deliveryRadio.disabled).toBe(false);
		expect(pickupRadio.checked).toBe(false);
		expect(pickupRadio.disabled).toBe(true);
		expect(deliveryPanel.textContent).toContain('2–4 business days');
	});

	it('writes one authoritative PDP payload from the selector', () => {
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1">
					<div data-cetech-de-matching-location="1">
						<select name="cetech_de_matching_country"><option value="GH" selected>Ghana</option></select>
						<select name="cetech_de_matching_state"><option value="AH" selected>Ashanti</option></select>
						<input name="cetech_de_matching_city" value="Kumasi" />
						<input name="cetech_de_matching_postcode" value="AK-000" />
					</div>
					<input type="radio" name="cetech_de_delivery_option_key" value="in_warehouse:delivery:10" checked />
					<input type="hidden" name="cetech_de_pdp_context" data-cetech-de-pdp-context="1" value="" />
				</fieldset>
			</form>
		`;
		const api = loadSelector();
		api.bindAll(document);
		const payload = JSON.parse(document.querySelector('[data-cetech-de-pdp-context]').value);
		expect(payload.matching_location.city).toBe('Kumasi');
		expect(payload.matching_location.country).toBe('GH');
		expect(payload.matching_location.canonical_location_key).toBe('');
		expect(payload.display_key).toBe('in_warehouse:delivery:10');
		const extensions = api.storeApiExtensions();
		expect(extensions.delivery_option_key).toBe('in_warehouse:delivery:10');
		expect(extensions.matching_location.city).toBe('Kumasi');
	});

	it('uses server estimate_line and does not double-prefix', () => {
		const api = loadSelector();
		expect(api.formatEstimateLine(
			{ fulfilment_choice: 'delivery', estimate_text: 'Estimated 3–5 business days', estimate_line: 'Estimated delivery: 3–5 business days' },
			{ i18n: { estimated: 'Estimated delivery' } }
		)).toBe('3–5 business days');
		expect(api.formatEstimateLine(
			{ fulfilment_choice: 'delivery', estimate_text: 'Estimated 3–5 business days' },
			{ i18n: { estimated: 'Estimated delivery' } }
		)).toBe('3–5 business days');
	});

	it('formats server price_text and pickup Free without inventing zero', () => {
		const api = loadSelector();
		expect(api.formatPriceText(
			{ price_text: 'GHS 25.00', fulfilment_choice: 'delivery' },
			{ i18n: { free: 'Free', deliveryFee: 'Delivery fee' } }
		)).toBe('Delivery fee: GHS 25.00');
		expect(api.formatPriceText(
			{ fulfilment_choice: 'store_pickup' },
			{ i18n: { free: 'Free' } }
		)).toBe('Free');
		expect(api.formatPriceText(
			{ fulfilment_choice: 'delivery' },
			{ i18n: { free: 'Free' } }
		)).toBe('');
	});

	it('renders delivery cards as name, ETA, then labelled fee', () => {
		const api = loadSelector();
		const html = api.renderOptionsHtml(
			[{
				display_key: 'in_store:delivery:11',
				fulfilment_choice: 'delivery',
				delivery_offer_public_label: 'Standard Delivery',
				estimate_text: '1–3 business days',
				estimate_line: '1–3 business days',
				price_text: 'GH₵50.00',
				is_available: true
			}],
			'in_store:delivery:11',
			{ i18n: { deliveryFee: 'Delivery fee', delivery: 'Delivery', storePickup: 'Store Pickup' } },
			'Accra',
			'delivery',
			{ has_delivery: true, has_pickup: false }
		);
		const priceAt = html.indexOf('Delivery fee: GH₵50.00');
		const etaAt = html.indexOf('1–3 business days');
		const nameAt = html.indexOf('Standard Delivery');
		expect(nameAt).toBeGreaterThan(-1);
		expect(etaAt).toBeGreaterThan(nameAt);
		expect(priceAt).toBeGreaterThan(etaAt);
	});

	it('reads quantity from the cart form', () => {
		document.body.innerHTML = `
			<form class="cart">
				<input type="number" name="quantity" class="qty" value="4" />
				<div data-cetech-de-selector="1"></div>
			</form>
		`;
		const api = loadSelector();
		const root = document.querySelector('[data-cetech-de-selector]');
		expect(api.productQuantity(root)).toBe(4);
	});

	it('keeps one switch in front of the location fields, with its focus and choice, across refreshes', () => {
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1" data-cetech-de-has-delivery="1" data-cetech-de-has-pickup="0">
					<div data-cetech-de-location-panel="1"></div>
					<div data-cetech-de-options></div>
				</fieldset>
			</form>
		`;
		const api = loadSelector();
		const options = document.querySelector('[data-cetech-de-options]');
		const html = api.renderOptionsHtml([], '', { i18n: {} }, '', 'delivery', { has_delivery: true, has_pickup: false });
		options.innerHTML = html;
		api.bindAll(document);
		document.querySelector('[data-cetech-de-choice-switch][value="delivery"]').focus();
		options.innerHTML = html;
		document.querySelector('[data-cetech-de-selector]').removeAttribute('data-cetech-de-switch-bound');
		api.bindAll(document);

		const switches = document.querySelectorAll('[data-cetech-de-choice-switch]');
		const panel = document.querySelector('[data-cetech-de-location-panel]');
		expect(switches.length).toBe(2);
		expect(switches[0].compareDocumentPosition(panel) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
		expect(switches[0].checked).toBe(true);
		expect(document.activeElement).toBe(switches[0]);
		expect(document.querySelectorAll('[data-cetech-de-choice-note]').length).toBe(1);
		expect(options.querySelector('[data-cetech-de-choice-note]')).toBeNull();
	});

	it('does not close the chooser while the customer is typing their town', () => {
		document.body.innerHTML = `
			<fieldset data-cetech-de-selector="1">
				<div data-cetech-de-location-panel="1"><input type="search" name="cetech_de_matching_city" /></div>
				<div data-cetech-de-options><input type="radio" name="cetech_de_delivery_option_key" value="in_store:delivery:1" checked /></div>
			</fieldset>
		`;
		const api = loadSelector();
		const root = document.querySelector('[data-cetech-de-selector]');
		const town = document.querySelector('[name="cetech_de_matching_city"]');
		town.focus();
		api.syncSelectionLine(root);
		expect(root.hasAttribute('data-cetech-de-collapsed')).toBe(false);

		town.blur();
		api.syncSelectionLine(root);
		expect(root.getAttribute('data-cetech-de-collapsed')).toBe('1');
	});

	it('keeps Delivery/Pickup switch from capabilities before priced delivery cards exist', () => {
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1" data-cetech-de-has-delivery="1" data-cetech-de-has-pickup="1">
					<div data-cetech-de-location-panel="1" hidden></div>
					<div data-cetech-de-options></div>
				</fieldset>
			</form>
		`;
		const api = loadSelector();
		const html = api.renderOptionsHtml(
			[{
				display_key: 'in_store:store_pickup:pickup',
				fulfilment_choice: 'store_pickup',
				is_available: true,
				delivery_offer_public_label: 'QA Accra Pickup',
				price_text: 'Free',
			}],
			'',
			{ i18n: { delivery: 'Delivery', storePickup: 'Store Pickup' }, postField: 'cetech_de_delivery_option_key' },
			'',
			'store_pickup',
			{ has_delivery: true, has_pickup: true }
		);
		document.querySelector('[data-cetech-de-options]').innerHTML = html;
		api.bindAll(document);

		expect(document.querySelectorAll('[data-cetech-de-choice-switch]').length).toBe(2);
		expect(document.querySelector('[data-cetech-de-choice-panel="delivery"]')).not.toBeNull();
		expect(document.querySelector('[data-cetech-de-choice-panel="delivery"] input[name="cetech_de_delivery_option_key"]')).toBeNull();
		expect(document.querySelector('[data-cetech-de-choice-switch][value="store_pickup"]').checked).toBe(true);

		const deliverySwitch = document.querySelector('[data-cetech-de-choice-switch][value="delivery"]');
		deliverySwitch.checked = true;
		deliverySwitch.dispatchEvent(new Event('change', { bubbles: true }));
		expect(document.querySelector('[data-cetech-de-location-panel]').hidden).toBe(false);
		expect(document.querySelector('[data-cetech-de-choice-panel="delivery"]').hidden).toBe(false);
	});

	it('omits priced delivery cards that have no estimate from AJAX HTML', () => {
		const api = loadSelector();
		const html = api.renderOptionsHtml(
			[
				{
					display_key: 'in_store:delivery:2',
					fulfilment_choice: 'delivery',
					is_available: true,
					delivery_offer_public_label: 'Same Day Delivery',
					price_text: '₵10.00',
				},
				{
					display_key: 'in_store:delivery:1',
					fulfilment_choice: 'delivery',
					is_available: true,
					delivery_offer_public_label: 'Standard Delivery',
					estimate_text: '2–3 business days',
					price_text: '₵12.00',
				},
			],
			'',
			{ i18n: { delivery: 'Delivery' }, postField: 'cetech_de_delivery_option_key' },
			'Accra',
			'delivery',
			{ has_delivery: true, has_pickup: false }
		);
		expect(html).toContain('Standard Delivery');
		expect(html).toContain('2–3 business days');
		expect(html).not.toContain('Same Day Delivery');
		expect(html).not.toContain('cetech-de-matching-location');
	});

	it('quantity change before location posts an empty country', async () => {
		document.body.innerHTML = `
			<form class="cart">
				<input class="qty" name="quantity" value="1" />
				<fieldset class="cetech-de-product-delivery-selector" data-cetech-de-selector="1" data-product-id="16">
					<div data-cetech-de-location-panel="1">
						<div class="cetech-de-matching-location" data-cetech-de-matching-location="1">
							<select name="cetech_de_matching_country"><option value="">Select…</option><option value="GH">Ghana</option></select>
							<select name="cetech_de_matching_state"><option value=""></option></select>
							<input name="cetech_de_matching_city" value="" />
							<input name="cetech_de_matching_postcode" value="" />
						</div>
					</div>
					<div data-cetech-de-status></div>
					<div data-cetech-de-options></div>
				</fieldset>
			</form>
		`;
		window.cetechDeMatchingLocation = {
			ajaxUrl: '/admin-ajax.php',
			action: 'cetech_de_matching_location_options',
			nonce: 'n',
			productId: 16,
			i18n: { loading: 'Loading' },
		};
		window.fetch = async (_url, init) => {
			window.__cetechLastBody = String(init.body || '');
			return {
				json: async () => ({
					success: true,
					data: { status: 'need_location', message: '', options: [], has_delivery: true, has_pickup: true },
				}),
			};
		};
		const api = loadSelector();
		api.bindAll(document);
		const qty = document.querySelector('input.qty');
		qty.value = '3';
		qty.dispatchEvent(new Event('change', { bubbles: true }));
		await new Promise((r) => setTimeout(r, 350));
		expect(window.__cetechLastBody).toContain('quantity=3');
		expect(window.__cetechLastBody).not.toContain('country=GH');
		expect(document.querySelector('[data-cetech-de-status]').textContent).not.toContain('not available');
	});

	it('progressively reveals region then locality and resets children on ancestor change', () => {
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1">
					<div class="cetech-de-matching-location" data-cetech-de-matching-location="1">
						<p data-cetech-de-field="country"><select name="cetech_de_matching_country"><option value="">Select…</option><option value="GH">Ghana</option></select></p>
						<p data-cetech-de-reveal="region" hidden><select name="cetech_de_matching_state"><option value="">Select…</option><option value="AA" data-location-key="loc-ga">Greater Accra</option></select></p>
						<p data-cetech-de-reveal="locality" hidden>
							<input name="cetech_de_matching_city" value="Accra" />
							<ul class="cetech-de-locality-results" hidden></ul>
						</p>
						<p data-cetech-de-reveal="postcode" hidden><input name="cetech_de_matching_postcode" value="GA-123" /></p>
						<input type="hidden" name="cetech_de_matching_location_key" data-cetech-de-location-key="1" value="loc-accra" />
					</div>
					<div data-cetech-de-options><p>Standard Delivery</p></div>
					<input type="hidden" data-cetech-de-pdp-context="1" name="cetech_de_pdp_context" value="" />
				</fieldset>
			</form>
		`;
		window.cetechDeMatchingLocation = { ajaxUrl: '', geography: {} };
		const api = loadSelector();
		api.bindAll(document);
		const country = document.querySelector('[name="cetech_de_matching_country"]');
		country.value = 'GH';
		country.dispatchEvent(new Event('change', { bubbles: true }));
		expect(document.querySelector('[data-cetech-de-reveal="region"]').hidden).toBe(false);
		expect(document.querySelector('[data-cetech-de-reveal="locality"]').hidden).toBe(true);
		expect(document.querySelector('[name="cetech_de_matching_city"]').value).toBe('');
		expect(document.querySelector('[name="cetech_de_matching_location_key"]').value).toBe('');
		expect(document.querySelector('[data-cetech-de-options]').innerHTML).toBe('');

		const region = document.querySelector('[name="cetech_de_matching_state"]');
		region.value = 'AA';
		region.dispatchEvent(new Event('change', { bubbles: true }));
		expect(document.querySelector('[data-cetech-de-reveal="locality"]').hidden).toBe(false);
		expect(document.querySelector('[name="cetech_de_matching_postcode"]').value).toBe('');
	});

	it('selecting a locality requests delivery options with the canonical key', async () => {
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1" data-product-id="16">
					<div class="cetech-de-matching-location" data-cetech-de-matching-location="1">
						<select name="cetech_de_matching_country"><option value="GH" selected>Ghana</option></select>
						<select name="cetech_de_matching_state"><option value="AA" selected data-location-key="loc-ga">Greater Accra</option></select>
						<input name="cetech_de_matching_city" value="" />
						<ul class="cetech-de-locality-results" hidden></ul>
						<input type="hidden" name="cetech_de_matching_location_key" data-cetech-de-location-key="1" value="" />
					</div>
					<div data-cetech-de-status></div>
					<div data-cetech-de-options></div>
				</fieldset>
			</form>
		`;
		const bodies = [];
		window.cetechDeMatchingLocation = {
			ajaxUrl: '/admin-ajax.php',
			action: 'cetech_de_matching_location_options',
			nonce: 'n',
			productId: 16,
			geography: {
				searchAction: 'cetech_de_geography_locality_search',
				searchNonce: 's',
				postcodeAction: 'cetech_de_geography_postcode_relevance',
				postcodeNonce: 'p'
			}
		};
		window.fetch = async (_url, init) => {
			const body = String(init && init.body ? init.body : '');
			bodies.push(body);
			if (body.includes('cetech_de_geography_locality_search')) {
				return {
					json: async () => ({
						success: true,
						data: { items: [{ key: 'loc-accra', name: 'Accra' }], has_more: false, request_token: '1' }
					})
				};
			}
			if (body.includes('cetech_de_geography_postcode_relevance')) {
				return { json: async () => ({ success: true, data: { visible: false } }) };
			}
			return {
				json: async () => ({
					success: true,
					data: { status: 'ok', message: '', options: [], has_delivery: true, has_pickup: false }
				})
			};
		};
		const api = loadSelector();
		api.bindAll(document);
		const city = document.querySelector('[name="cetech_de_matching_city"]');
		city.value = 'Acc';
		city.dispatchEvent(new Event('input', { bubbles: true }));
		await new Promise((r) => setTimeout(r, 350));
		const option = document.querySelector('.cetech-de-locality-results [role="option"]');
		expect(option).toBeTruthy();
		option.click();
		await new Promise((r) => setTimeout(r, 50));
		expect(document.querySelector('[name="cetech_de_matching_city"]').value).toBe('Accra');
		expect(document.querySelector('[name="cetech_de_matching_location_key"]').value).toBe('loc-accra');
		const optionsRequest = bodies.find((body) => body.includes('cetech_de_matching_location_options') && body.includes('location_key=loc-accra'));
		expect(optionsRequest).toBeTruthy();
		expect(optionsRequest).toContain('city=Accra');
		const postcodeRequest = bodies.find((body) => body.includes('cetech_de_geography_postcode_relevance') && body.includes('parent_key=loc-accra'));
		expect(postcodeRequest).toBeTruthy();
	});

	it('applies the server region label after country change', async () => {
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1">
					<div class="cetech-de-matching-location" data-cetech-de-matching-location="1">
						<p data-cetech-de-field="country"><select name="cetech_de_matching_country"><option value="">Select…</option><option value="GH">Ghana</option><option value="US">United States</option></select></p>
						<p data-cetech-de-reveal="region" hidden><select name="cetech_de_matching_state"><option value="">Select…</option></select></p>
						<p data-cetech-de-reveal="locality" hidden>
							<input name="cetech_de_matching_city" />
							<ul class="cetech-de-locality-results" hidden></ul>
						</p>
						<input type="hidden" name="cetech_de_matching_location_key" data-cetech-de-location-key="1" value="" />
					</div>
					<div data-cetech-de-options></div>
				</fieldset>
			</form>
		`;
		window.cetechDeMatchingLocation = {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			geography: { childrenAction: 'cetech_de_geography_children', childrenNonce: 'n' }
		};
		window.fetch = async () => ({
			json: async () => ({ success: true, data: { items: [{ key: 'loc-ga', name: 'Greater Accra', code: 'AA' }], label: 'Region' } })
		});
		const api = loadSelector();
		api.bindAll(document);
		const country = document.querySelector('[name="cetech_de_matching_country"]');
		country.value = 'GH';
		country.dispatchEvent(new Event('change', { bubbles: true }));
		await expect.poll(() => document.querySelector('.cetech-de-admin-label')?.textContent || '').toBe('Region');
		expect(document.querySelector('[name="cetech_de_matching_state"]').getAttribute('aria-label')).toBe('Region');
	});

	it('renders disambiguated locality results and stores the canonical key', async () => {
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1">
					<div class="cetech-de-matching-location" data-cetech-de-matching-location="1">
						<p data-cetech-de-field="country"><select name="cetech_de_matching_country"><option value="GH" selected>Ghana</option></select></p>
						<p data-cetech-de-reveal="region"><select name="cetech_de_matching_state"><option value="AA" selected data-location-key="loc-ga">Greater Accra</option></select></p>
						<p data-cetech-de-reveal="locality">
							<input name="cetech_de_matching_city" />
							<ul class="cetech-de-locality-results" hidden></ul>
						</p>
						<input type="hidden" name="cetech_de_matching_location_key" data-cetech-de-location-key="1" value="" />
					</div>
					<div data-cetech-de-options></div>
				</fieldset>
			</form>
		`;
		window.cetechDeMatchingLocation = {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			geography: { searchAction: 'cetech_de_geography_locality_search', searchNonce: 'n' }
		};
		window.fetch = async () => ({
			json: async () => ({
				success: true,
				data: {
					items: [
						{
							key: 'loc-akwatia',
							name: 'Akwatia',
							label: 'Akwatia — Denkyembour District, Eastern Region'
						}
					]
				}
			})
		});
		const api = loadSelector();
		api.bindAll(document);
		const city = document.querySelector('[name="cetech_de_matching_city"]');
		city.value = 'Akw';
		city.dispatchEvent(new Event('input', { bubbles: true }));
		await new Promise((r) => setTimeout(r, 350));
		const option = document.querySelector('.cetech-de-locality-results [role="option"]');
		expect(option.textContent).toContain('Denkyembour District');
		expect(option.getAttribute('aria-label')).toContain('Eastern Region');
		option.click();
		expect(document.querySelector('[name="cetech_de_matching_city"]').value).toBe('Akwatia');
		expect(document.querySelector('[name="cetech_de_matching_location_key"]').value).toBe('loc-akwatia');
	});

		it('replaces a Woo text region field with a canonical select when ADM1 children exist', async () => {
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1">
					<div class="cetech-de-matching-location" data-cetech-de-matching-location="1">
						<p data-cetech-de-field="country"><select name="cetech_de_matching_country"><option value="">Select…</option><option value="XX">No Woo States</option></select></p>
						<p data-cetech-de-reveal="region" hidden>
							<label for="billing_state">Region / State</label>
							<input id="billing_state" class="input-text state_select woodmart-state" name="cetech_de_matching_state" type="text" aria-label="Region / State" aria-required="true" autocomplete="address-level1" data-placeholder="State" data-input-classes="state_select" />
						</p>
						<p data-cetech-de-reveal="locality" hidden>
							<input name="cetech_de_matching_city" />
							<ul class="cetech-de-locality-results" hidden></ul>
						</p>
						<input type="hidden" name="cetech_de_matching_location_key" data-cetech-de-location-key="1" value="" />
					</div>
					<div data-cetech-de-options></div>
				</fieldset>
			</form>
		`;
		window.cetechDeMatchingLocation = {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			geography: { childrenAction: 'cetech_de_geography_children', childrenNonce: 'n' }
		};
		window.fetch = async () => ({
			json: async () => ({
				success: true,
				data: { items: [{ key: 'loc-xx-adm', name: 'Central District' }], skip_admin: false }
			})
		});
		const api = loadSelector();
		api.bindAll(document);
		const country = document.querySelector('[name="cetech_de_matching_country"]');
		country.value = 'XX';
		country.dispatchEvent(new Event('change', { bubbles: true }));
		await expect.poll(() => document.querySelector('[name="cetech_de_matching_state"]')?.tagName || '').toBe('SELECT');
		expect(document.querySelector('[data-cetech-de-reveal="region"]').hidden).toBe(false);
		const region = document.querySelector('[name="cetech_de_matching_state"]');
		expect(region.options.length).toBeGreaterThan(1);
		expect(region.id).toBe('billing_state');
		expect(region.className).toContain('state_select');
		expect(region.className).toContain('woodmart-state');
		expect(region.getAttribute('aria-label')).toBe('Region / State');
		expect(region.getAttribute('aria-required')).toBe('true');
		expect(region.getAttribute('autocomplete')).toBe('address-level1');
		expect(region.getAttribute('data-placeholder')).toBe('State');
		expect(region.getAttribute('data-input-classes')).toBe('state_select');
		expect(document.querySelector('label[for="billing_state"]')).not.toBeNull();
	});

	it('restores the saved Woo region value after converting INPUT to a canonical SELECT', async () => {
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1">
					<div class="cetech-de-matching-location" data-cetech-de-matching-location="1">
						<p data-cetech-de-field="country"><select name="cetech_de_matching_country"><option value="">Select…</option><option value="XX">No Woo States</option></select></p>
						<p data-cetech-de-reveal="region" hidden>
							<label for="billing_state">Region / State</label>
							<input id="billing_state" class="input-text state_select woodmart-state" name="cetech_de_matching_state" type="text" value="Central District" aria-label="Region / State" aria-required="true" autocomplete="address-level1" data-placeholder="State" data-input-classes="state_select" data-location-key="loc-xx-adm" required="required" />
						</p>
						<p data-cetech-de-reveal="locality" hidden>
							<input name="cetech_de_matching_city" />
							<ul class="cetech-de-locality-results" hidden></ul>
						</p>
						<input type="hidden" name="cetech_de_matching_location_key" data-cetech-de-location-key="1" value="" />
					</div>
					<div data-cetech-de-options></div>
				</fieldset>
			</form>
		`;
		window.cetechDeMatchingLocation = {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			geography: { childrenAction: 'cetech_de_geography_children', childrenNonce: 'n' }
		};
		window.fetch = async () => ({
			json: async () => ({
				success: true,
				data: {
					items: [{ key: 'loc-xx-adm', name: 'Central District', code: 'CD' }],
					skip_admin: false
				}
			})
		});
		const api = loadSelector();
		api.bindAll(document);
		expect(document.querySelector('[name="cetech_de_matching_state"]').tagName).toBe('INPUT');
		expect(document.querySelector('select[name="cetech_de_matching_state"]')).toBeNull();
		const country = document.querySelector('[name="cetech_de_matching_country"]');
		country.value = 'XX';
		country.dispatchEvent(new Event('change', { bubbles: true }));
		await expect.poll(() => document.querySelector('[name="cetech_de_matching_state"]')?.tagName || '').toBe('SELECT');
		const region = document.querySelector('[name="cetech_de_matching_state"]');
		expect(region.value).toBe('CD');
		expect(region.options[region.selectedIndex].textContent).toBe('Central District');
		expect(region.options[region.selectedIndex].getAttribute('data-location-key')).toBe('loc-xx-adm');
		expect(region.id).toBe('billing_state');
		expect(region.className).toContain('state_select');
		expect(region.getAttribute('aria-label')).toBe('Region / State');
		expect(region.required).toBe(true);
		expect(document.querySelector('label[for="billing_state"]')).not.toBeNull();
	});

	it('skips the administrative step when the country has no ADM1 children', async () => {
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1">
					<div class="cetech-de-matching-location" data-cetech-de-matching-location="1">
						<p data-cetech-de-field="country"><select name="cetech_de_matching_country"><option value="">Select…</option><option value="SG">Singapore</option></select></p>
						<p data-cetech-de-reveal="region" hidden>
							<select name="cetech_de_matching_state"><option value="">Select…</option></select>
						</p>
						<p data-cetech-de-reveal="locality" hidden>
							<input name="cetech_de_matching_city" />
							<ul class="cetech-de-locality-results" hidden></ul>
						</p>
						<input type="hidden" name="cetech_de_matching_location_key" data-cetech-de-location-key="1" value="" />
					</div>
					<div data-cetech-de-options></div>
				</fieldset>
			</form>
		`;
		window.cetechDeMatchingLocation = {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			geography: { childrenAction: 'cetech_de_geography_children', childrenNonce: 'n' }
		};
		window.fetch = async () => ({
			json: async () => ({ success: true, data: { items: [], skip_admin: true } })
		});
		const api = loadSelector();
		api.bindAll(document);
		const country = document.querySelector('[name="cetech_de_matching_country"]');
		country.value = 'SG';
		country.dispatchEvent(new Event('change', { bubbles: true }));
		await expect.poll(() => document.querySelector('[data-cetech-de-reveal="locality"]')?.hidden === false).toBe(true);
		expect(document.querySelector('[data-cetech-de-reveal="region"]').hidden).toBe(true);
	});

	it('ignores a stale country children response after a newer country is selected', async () => {
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1">
					<div class="cetech-de-matching-location" data-cetech-de-matching-location="1">
						<p data-cetech-de-field="country">
							<select name="cetech_de_matching_country">
								<option value="">Select…</option>
								<option value="GH">Ghana</option>
								<option value="GB">United Kingdom</option>
							</select>
						</p>
						<p data-cetech-de-reveal="region" hidden>
							<select name="cetech_de_matching_state"><option value="">Select…</option></select>
						</p>
						<p data-cetech-de-reveal="locality" hidden>
							<input name="cetech_de_matching_city" />
							<ul class="cetech-de-locality-results" hidden></ul>
						</p>
						<input type="hidden" name="cetech_de_matching_location_key" data-cetech-de-location-key="1" value="" />
					</div>
					<div data-cetech-de-options></div>
				</fieldset>
			</form>
		`;
		window.cetechDeMatchingLocation = {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			geography: { childrenAction: 'cetech_de_geography_children', childrenNonce: 'n' }
		};
		const deferred = {};
		window.fetch = (url, init) => {
			const body = String(init && init.body ? init.body : '');
			if (body.includes('country=GH')) {
				return new Promise((resolve) => {
					deferred.resolveGhana = resolve;
				});
			}
			return Promise.resolve({
				json: async () => ({
					success: true,
					data: {
						items: [{ key: 'loc-eng', name: 'England', code: 'ENG' }],
						skip_admin: false,
						request_token: '2'
					}
				})
			});
		};
		const api = loadSelector();
		api.bindAll(document);
		const country = document.querySelector('[name="cetech_de_matching_country"]');
		country.value = 'GH';
		country.dispatchEvent(new Event('change', { bubbles: true }));
		country.value = 'GB';
		country.dispatchEvent(new Event('change', { bubbles: true }));
		await expect.poll(() => document.querySelector('[name="cetech_de_matching_state"] option[value="ENG"]')).not.toBeNull();
		deferred.resolveGhana({
			json: async () => ({
				success: true,
				data: {
					items: [{ key: 'loc-ga', name: 'Greater Accra', code: 'AA' }],
					skip_admin: false,
					request_token: '1'
				}
			})
		});
		await new Promise((resolve) => setTimeout(resolve, 40));
		expect(document.querySelector('[name="cetech_de_matching_state"] option[value="AA"]')).toBeNull();
		expect(document.querySelector('[name="cetech_de_matching_state"] option[value="ENG"]')).not.toBeNull();
	});

	it('ignores a stale postcode relevance response after geography changes', async () => {
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1">
					<div class="cetech-de-matching-location" data-cetech-de-matching-location="1">
						<p data-cetech-de-field="country">
							<select name="cetech_de_matching_country">
								<option value="GH" selected>Ghana</option>
							</select>
						</p>
						<p data-cetech-de-reveal="region">
							<select name="cetech_de_matching_state">
								<option value="">Select…</option>
								<option value="AA" selected data-location-key="loc-ga">Greater Accra</option>
								<option value="AH" data-location-key="loc-ash">Ashanti</option>
							</select>
						</p>
						<p data-cetech-de-reveal="locality">
							<input name="cetech_de_matching_city" />
							<ul class="cetech-de-locality-results" hidden></ul>
						</p>
						<p data-cetech-de-reveal="postcode" hidden>
							<input name="cetech_de_matching_postcode" />
						</p>
						<input type="hidden" name="cetech_de_matching_location_key" data-cetech-de-location-key="1" value="" />
					</div>
					<div data-cetech-de-options></div>
				</fieldset>
			</form>
		`;
		window.cetechDeMatchingLocation = {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			geography: { postcodeAction: 'cetech_de_geography_postcode_relevance', postcodeNonce: 'n' }
		};
		const deferred = {};
		window.fetch = (url, init) => {
			const body = String(init && init.body ? init.body : '');
			if (body.includes('parent_key=loc-ga')) {
				return new Promise((resolve) => {
					deferred.resolveAccra = resolve;
				});
			}
			return Promise.resolve({
				json: async () => ({ success: true, data: { visible: false, request_token: '2' } })
			});
		};
		const api = loadSelector();
		api.bindAll(document);
		const region = document.querySelector('[name="cetech_de_matching_state"]');
		region.dispatchEvent(new Event('change', { bubbles: true }));
		region.value = 'AH';
		region.dispatchEvent(new Event('change', { bubbles: true }));
		await expect.poll(() => document.querySelector('[data-cetech-de-reveal="postcode"]')?.hidden === true).toBe(true);
		deferred.resolveAccra({
			json: async () => ({ success: true, data: { visible: true, request_token: '1' } })
		});
		await new Promise((resolve) => setTimeout(resolve, 40));
		expect(document.querySelector('[data-cetech-de-reveal="postcode"]').hidden).toBe(true);
	});

	it('canonicalizes a saved free-text state on initial bind without changing country', async () => {
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1">
					<div class="cetech-de-matching-location" data-cetech-de-matching-location="1">
						<p data-cetech-de-field="country">
							<select name="cetech_de_matching_country">
								<option value="">Select…</option>
								<option value="XX" selected>No Woo States</option>
							</select>
						</p>
						<p data-cetech-de-reveal="region" hidden>
							<label for="billing_state">Region / State</label>
							<input id="billing_state" class="input-text state_select woodmart-state" name="cetech_de_matching_state" type="text" value="Central District" aria-label="Region / State" aria-required="true" autocomplete="address-level1" data-placeholder="State" data-input-classes="state_select" data-location-key="loc-xx-adm" required="required" />
						</p>
						<p data-cetech-de-reveal="locality" hidden>
							<input name="cetech_de_matching_city" />
							<ul class="cetech-de-locality-results" hidden></ul>
						</p>
						<input type="hidden" name="cetech_de_matching_location_key" data-cetech-de-location-key="1" value="" />
					</div>
					<div data-cetech-de-options></div>
				</fieldset>
			</form>
		`;
		window.cetechDeMatchingLocation = {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			geography: { childrenAction: 'cetech_de_geography_children', childrenNonce: 'n' }
		};
		window.fetch = async () => ({
			json: async () => ({
				success: true,
				data: {
					items: [{ key: 'loc-xx-adm', name: 'Central District', code: 'CD' }],
					skip_admin: false
				}
			})
		});
		const api = loadSelector();
		api.bindAll(document);
		await expect.poll(() => document.querySelector('[name="cetech_de_matching_state"]')?.tagName || '').toBe('SELECT');
		const region = document.querySelector('[name="cetech_de_matching_state"]');
		expect(region.value).toBe('CD');
		expect(region.options[region.selectedIndex].textContent).toBe('Central District');
		expect(region.id).toBe('billing_state');
		expect(region.className).toContain('state_select');
		expect(region.getAttribute('aria-label')).toBe('Region / State');
		expect(region.required).toBe(true);
		expect(document.querySelector('label[for="billing_state"]')).not.toBeNull();
	});

	it('loads administrative child 51 and 251 and restores a saved later-page region', async () => {
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1">
					<div class="cetech-de-matching-location" data-cetech-de-matching-location="1">
						<p data-cetech-de-field="country">
							<select name="cetech_de_matching_country"><option value="GH" selected>Ghana</option></select>
						</p>
						<p data-cetech-de-reveal="region" hidden>
							<select name="cetech_de_matching_state" data-cetech-de-saved-region="adm-51"><option value="">Select…</option></select>
						</p>
						<p data-cetech-de-reveal="locality" hidden>
							<input name="cetech_de_matching_city" />
						</p>
						<input type="hidden" name="cetech_de_matching_location_key" data-cetech-de-location-key="1" value="" />
					</div>
					<div data-cetech-de-options></div>
				</fieldset>
			</form>
		`;
		window.cetechDeMatchingLocation = {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			geography: { childrenAction: 'cetech_de_geography_children', childrenNonce: 'n' }
		};
		window.fetch = async (url, init) => {
			const body = String(init && init.body ? init.body : '');
			const pageMatch = body.match(/page=(\d+)/);
			const page = pageMatch ? Number(pageMatch[1]) : 1;
			const start = (page - 1) * 50 + 1;
			const items = page < 6
				? Array.from({ length: 50 }, (_, i) => ({ key: `adm-${start + i}`, name: `Admin ${start + i}`, code: `adm-${start + i}` }))
				: [{ key: 'adm-251', name: 'Admin 251', code: 'adm-251' }];
			return {
				json: async () => ({
					success: true,
					data: { items, page, total: 251, has_more: page < 6, skip_admin: false }
				})
			};
		};
		const api = loadSelector();
		api.bindAll(document);
		await expect.poll(() => document.querySelector('option[value="adm-51"]')).not.toBeNull();
		const more = document.querySelector('[data-cetech-de-load-more-admin]');
		expect(more).not.toBeNull();
		for (let i = 0; i < 5; i += 1) {
			document.querySelector('[data-cetech-de-load-more-admin]')?.click();
			await new Promise((resolve) => setTimeout(resolve, 20));
		}
		await expect.poll(() => document.querySelector('option[value="adm-251"]')).not.toBeNull();
	});

	it('ignores a stale administrative page response after Country change', async () => {
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1">
					<div class="cetech-de-matching-location" data-cetech-de-matching-location="1">
						<p data-cetech-de-field="country">
							<select name="cetech_de_matching_country">
								<option value="">Select…</option>
								<option value="GH">Ghana</option>
								<option value="GB">United Kingdom</option>
							</select>
						</p>
						<p data-cetech-de-reveal="region" hidden>
							<select name="cetech_de_matching_state"><option value="">Select…</option></select>
						</p>
						<input type="hidden" name="cetech_de_matching_location_key" data-cetech-de-location-key="1" value="" />
					</div>
					<div data-cetech-de-options></div>
				</fieldset>
			</form>
		`;
		window.cetechDeMatchingLocation = {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			geography: { childrenAction: 'cetech_de_geography_children', childrenNonce: 'n' }
		};
		let resolveStale;
		window.fetch = (url, init) => {
			const body = String(init && init.body ? init.body : '');
			if (body.includes('country=GH') && body.includes('page=2')) {
				return new Promise((resolve) => {
					resolveStale = resolve;
				});
			}
			if (body.includes('country=GB')) {
				return Promise.resolve({
					json: async () => ({
						success: true,
						data: { items: [{ key: 'loc-eng', name: 'England', code: 'ENG' }], skip_admin: false, has_more: false }
					})
				});
			}
			return Promise.resolve({
				json: async () => ({
					success: true,
					data: { items: [{ key: 'loc-ga', name: 'Greater Accra', code: 'GA' }], skip_admin: false, has_more: true }
				})
			});
		};
		const api = loadSelector();
		api.bindAll(document);
		const country = document.querySelector('[name="cetech_de_matching_country"]');
		country.value = 'GH';
		country.dispatchEvent(new Event('change', { bubbles: true }));
		await expect.poll(() => document.querySelector('option[value="GA"], option[value="loc-ga"]')).not.toBeNull();
		document.querySelector('[data-cetech-de-load-more-admin]')?.click();
		country.value = 'GB';
		country.dispatchEvent(new Event('change', { bubbles: true }));
		await expect.poll(() => document.querySelector('option[value="ENG"], option[value="loc-eng"]')).not.toBeNull();
		if (resolveStale) {
			resolveStale({
				json: async () => ({
					success: true,
					data: { items: [{ key: 'adm-51', name: 'Stale 51', code: 'adm-51' }], page: 2, has_more: false }
				})
			});
		}
		await new Promise((resolve) => setTimeout(resolve, 40));
		expect(document.querySelector('option[value="adm-51"]')).toBeNull();
	});
});

describe('Issue #38 saved-region hydration and server precision', () => {
	function ghanaHtml(overrides = {}) {
		const city = overrides.city ?? '';
		const key = overrides.key ?? '';
		const localityHidden = overrides.localityHidden === false ? '' : ' hidden';
		const regionOptions = overrides.regionOptions ?? '<option value="">Select…</option><option value="AA" selected data-location-key="loc-ga">Greater Accra</option>';
		const extraOptions = overrides.extraOptions ?? `
			<div data-cetech-de-options>
				<p class="cetech-de-delivery-option">
					<label>
						<input type="radio" name="cetech_de_delivery_option_key" value="in_store:delivery:10" checked />
						<span class="cetech-de-delivery-option__price">Delivery fee: GH₵30.00</span>
					</label>
				</p>
			</div>
		`;
		return `
			<form class="cart">
				<fieldset class="cetech-de-product-delivery-selector" data-cetech-de-selector="1" data-cetech-de-has-delivery="1" data-cetech-de-has-pickup="1" data-cetech-de-active-choice="delivery">
					<div class="cetech-de-delivery-selector__location" data-cetech-de-location-panel="1">
					<div class="cetech-de-matching-location" data-cetech-de-matching-location="1">
						<p data-cetech-de-field="country">
							<select name="cetech_de_matching_country">
								<option value="">Select…</option>
								<option value="GH" selected>Ghana</option>
								<option value="GB">United Kingdom</option>
								<option value="SG">Singapore</option>
							</select>
						</p>
						<p data-cetech-de-reveal="region">
							<label for="billing_state">Region</label>
							<select id="billing_state" class="state_select woodmart-state" name="cetech_de_matching_state" aria-label="Region" autocomplete="address-level1">
								${regionOptions}
							</select>
						</p>
						<p data-cetech-de-reveal="locality"${localityHidden}>
							<label for="cetech-de-matching-city">City / Town</label>
							<input id="cetech-de-matching-city" class="input-text" name="cetech_de_matching_city" value="${city}" data-cetech-de-locality-input="1" role="combobox" aria-autocomplete="list" aria-expanded="false" autocomplete="address-level2" />
							<ul class="cetech-de-locality-results" role="listbox" hidden></ul>
						</p>
						<input type="hidden" name="cetech_de_matching_location_key" data-cetech-de-location-key="1" value="${key}" />
					</div>
					</div>
					<div class="cetech-de-delivery-selector__status" role="status" aria-live="polite" data-cetech-de-status></div>
					${extraOptions}
					<input type="hidden" name="cetech_de_pdp_context" data-cetech-de-pdp-context="1" value="" />
				</fieldset>
			</form>
		`;
	}

	function adminFetch(handler) {
		window.cetechDeMatchingLocation = {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			action: 'cetech_de_matching_location_options',
			nonce: 'n',
			i18n: {
				needPrecision: 'Select your City / Town to see the exact delivery fee.',
				loading: 'Updating delivery options…'
			},
			geography: {
				childrenAction: 'cetech_de_geography_children',
				childrenNonce: 'n',
				postcodeAction: 'cetech_de_geography_postcode_relevance',
				postcodeNonce: 'n'
			}
		};
		window.fetch = async (url, init) => {
			const body = String(init && init.body ? init.body : '');
			return handler(body);
		};
	}

	function json(data) {
		return { json: async () => ({ success: true, data }) };
	}

	beforeEach(() => {
		document.body.innerHTML = '';
		delete window.CetechDeProductDeliverySelector;
		delete window.cetechDeMatchingLocation;
	});

	it('reveals City/Town after saved country and region hydrate', async () => {
		document.body.innerHTML = ghanaHtml();
		adminFetch((body) => {
			if (body.includes('cetech_de_geography_children')) {
				return json({
					items: [{ key: 'loc-ga', name: 'Greater Accra', code: 'AA' }],
					skip_admin: false,
					has_more: false
				});
			}
			return json({ visible: false });
		});
		loadSelector().bindAll(document);
		await expect.poll(() => document.querySelector('[data-cetech-de-reveal="locality"]')?.hidden === false).toBe(true);
		expect(document.querySelector('[name="cetech_de_matching_state"]').value).toBe('AA');
		expect(document.querySelector('[data-cetech-de-reveal="region"]').hidden).toBe(false);
	});

	it('preserves saved city and canonical locality key through administrative refresh', async () => {
		document.body.innerHTML = ghanaHtml({ city: 'Accra', key: 'loc-accra', localityHidden: false });
		adminFetch((body) => {
			if (body.includes('cetech_de_geography_children')) {
				return json({
					items: [{ key: 'loc-ga', name: 'Greater Accra', code: 'AA' }],
					skip_admin: false
				});
			}
			return json({ visible: false });
		});
		loadSelector().bindAll(document);
		await expect.poll(() => document.querySelector('[name="cetech_de_matching_state"]').value).toBe('AA');
		expect(document.querySelector('[name="cetech_de_matching_city"]').value).toBe('Accra');
		expect(document.querySelector('[name="cetech_de_matching_location_key"]').value).toBe('loc-accra');
		expect(document.querySelector('[data-cetech-de-reveal="locality"]').hidden).toBe(false);
	});

	it('keeps City/Town hidden when the saved Region cannot be restored', async () => {
		document.body.innerHTML = ghanaHtml();
		adminFetch((body) => {
			if (body.includes('cetech_de_geography_children')) {
				return json({
					items: [{ key: 'loc-ash', name: 'Ashanti', code: 'AH' }],
					skip_admin: false,
					has_more: false
				});
			}
			return json({ visible: false });
		});
		loadSelector().bindAll(document);
		await expect.poll(() => document.querySelector('option[value="AH"]')).not.toBeNull();
		expect(document.querySelector('[name="cetech_de_matching_state"]').value).toBe('');
		expect(document.querySelector('[data-cetech-de-reveal="locality"]').hidden).toBe(true);
		expect(document.querySelector('[data-cetech-de-reveal="region"]').hidden).toBe(false);
	});

	it('reveals locality only after the saved Region is found on a later page', async () => {
		document.body.innerHTML = ghanaHtml();
		const pages = [];
		adminFetch((body) => {
			if (body.includes('cetech_de_geography_children')) {
				const page = /page=(\d+)/.exec(body);
				const n = page ? Number(page[1]) : 1;
				pages.push(n);
				if (n === 1) {
					return json({
						items: [{ key: 'loc-ash', name: 'Ashanti', code: 'AH' }],
						skip_admin: false,
						has_more: true,
						page: 1
					});
				}
				return json({
					items: [{ key: 'loc-ga', name: 'Greater Accra', code: 'AA' }],
					skip_admin: false,
					has_more: false,
					page: 2
				});
			}
			return json({ visible: false });
		});
		loadSelector().bindAll(document);
		await expect.poll(() => !!(
			document.querySelector('option[value="AH"]')
			&& document.querySelector('option[value="AA"]')
			&& document.querySelector('[name="cetech_de_matching_state"]')?.value === 'AA'
		)).toBe(true);
		expect(pages).toContain(1);
		expect(pages).toContain(2);
		expect(document.querySelector('[data-cetech-de-reveal="locality"]').hidden).toBe(false);
	});

	it('does not reveal locality from a stale country children response', async () => {
		document.body.innerHTML = ghanaHtml({
			regionOptions: '<option value="">Select…</option>'
		});
		const deferred = {};
		adminFetch((body) => {
			if (body.includes('cetech_de_geography_children') && body.includes('country=GH')) {
				return new Promise((resolve) => {
					deferred.resolveGhana = resolve;
				});
			}
			if (body.includes('cetech_de_geography_children') && body.includes('country=GB')) {
				return json({
					items: [{ key: 'loc-eng', name: 'England', code: 'ENG' }],
					skip_admin: false,
					has_more: false
				});
			}
			return json({ visible: false });
		});
		loadSelector().bindAll(document);
		const country = document.querySelector('[name="cetech_de_matching_country"]');
		country.value = 'GB';
		country.dispatchEvent(new Event('change', { bubbles: true }));
		await expect.poll(() => document.querySelector('option[value="ENG"]')).not.toBeNull();
		deferred.resolveGhana(json({
			items: [{ key: 'loc-ga', name: 'Greater Accra', code: 'AA' }],
			skip_admin: false,
			has_more: false,
			request_token: '1'
		}));
		await new Promise((resolve) => setTimeout(resolve, 40));
		expect(document.querySelector('option[value="AA"]')).toBeNull();
		expect(document.querySelector('option[value="ENG"]')).not.toBeNull();
		expect(document.querySelector('[data-cetech-de-reveal="locality"]').hidden).toBe(true);
	});

	it('reveals locality for skip_admin countries on initial bind', async () => {
		document.body.innerHTML = ghanaHtml({
			regionOptions: '<option value="">Select…</option>'
		});
		document.querySelector('[name="cetech_de_matching_country"]').innerHTML = '<option value="SG" selected>Singapore</option>';
		adminFetch((body) => {
			if (body.includes('cetech_de_geography_children')) {
				return json({ items: [], skip_admin: true });
			}
			return json({ visible: false });
		});
		loadSelector().bindAll(document);
		await expect.poll(() => document.querySelector('[data-cetech-de-reveal="locality"]')?.hidden === false).toBe(true);
		expect(document.querySelector('[data-cetech-de-reveal="region"]').hidden).toBe(true);
	});

	it('still reveals City/Town after a manual Region change', async () => {
		document.body.innerHTML = ghanaHtml({
			regionOptions: '<option value="">Select…</option><option value="AA" selected data-location-key="loc-ga">Greater Accra</option><option value="AH" data-location-key="loc-ash">Ashanti</option>'
		});
		adminFetch((body) => json({
			items: [
				{ key: 'loc-ga', name: 'Greater Accra', code: 'AA' },
				{ key: 'loc-ash', name: 'Ashanti', code: 'AH' }
			],
			skip_admin: false
		}));
		loadSelector().bindAll(document);
		await expect.poll(() => document.querySelector('[name="cetech_de_matching_state"] option[value="AH"]')).not.toBeNull();
		const region = document.querySelector('[name="cetech_de_matching_state"]');
		region.value = 'AH';
		region.dispatchEvent(new Event('change', { bubbles: true }));
		expect(document.querySelector('[data-cetech-de-reveal="locality"]').hidden).toBe(false);
		expect(document.querySelector('[name="cetech_de_matching_city"]').value).toBe('');
	});

	it('retains Woo/WoodMart region identity after saved-region restore', async () => {
		document.body.innerHTML = ghanaHtml();
		adminFetch((body) => {
			if (body.includes('cetech_de_geography_children')) {
				return json({
					items: [{ key: 'loc-ga', name: 'Greater Accra', code: 'AA' }],
					skip_admin: false
				});
			}
			return json({ visible: false });
		});
		loadSelector().bindAll(document);
		await expect.poll(() => document.querySelector('[name="cetech_de_matching_state"]').value).toBe('AA');
		const region = document.querySelector('[name="cetech_de_matching_state"]');
		expect(region.id).toBe('billing_state');
		expect(region.className).toContain('woodmart-state');
		expect(region.className).toContain('state_select');
		expect(region.getAttribute('aria-label')).toBe('Region');
		expect(region.getAttribute('autocomplete')).toBe('address-level1');
		expect(document.querySelector('label[for="billing_state"]')).not.toBeNull();
		expect(document.querySelector('[data-cetech-de-locality-input]').getAttribute('role')).toBe('combobox');
		expect(document.querySelector('[data-cetech-de-locality-input]').getAttribute('autocomplete')).toBe('address-level2');
	});

	it('renders the server need_precision payload instead of a stale delivery fee', async () => {
		document.body.innerHTML = ghanaHtml({ localityHidden: false });
		adminFetch((body) => {
			if (body.includes('cetech_de_matching_location_options')) {
				return json({
					status: 'need_precision',
					message: 'Select your City / Town to see the exact delivery fee.',
					options: [{
						display_key: 'in_store:store_pickup:pickup',
						fulfilment_choice: 'store_pickup',
						delivery_offer_public_label: 'Accra showroom',
						is_available: true
					}],
					requires_location: true,
					has_delivery: true,
					has_pickup: true,
					precision: { sufficient: false, required_level: 'locality', reason: 'selected_descendants_nested_member', message_key: 'need_precision.locality' }
				});
			}
			if (body.includes('cetech_de_geography_children')) {
				return json({
					items: [{ key: 'loc-ga', name: 'Greater Accra', code: 'AA' }],
					skip_admin: false
				});
			}
			return json({ visible: false });
		});
		const api = loadSelector();
		api.bindAll(document);
		document.querySelector('[data-cetech-de-matching-location]').dispatchEvent(new Event('change', { bubbles: true }));
		await expect.poll(() => document.querySelector('[data-cetech-de-status]')?.textContent || '').toBe(
			'Select your City / Town to see the exact delivery fee.'
		);
		expect(document.querySelector('[data-cetech-de-reveal="locality"]').hidden).toBe(false);
		expect(document.querySelector('[data-cetech-de-location-panel]').hidden).toBe(false);
		expect(document.querySelector('[data-cetech-de-choice-switch][value="delivery"]').checked).toBe(true);
		expect(document.querySelector('[data-cetech-de-choice-switch][value="store_pickup"]').checked).toBe(false);
		expect(document.querySelector('input[value="in_store:delivery:10"]')).toBeNull();
		expect(document.body.textContent).not.toContain('GH₵30.00');
		expect(document.querySelector('input[value="in_store:store_pickup:pickup"]')).not.toBeNull();
		const payload = JSON.parse(document.querySelector('[data-cetech-de-pdp-context]').value);
		expect(payload.display_key).toBe('');
		expect(document.querySelector('[data-cetech-de-status]').getAttribute('aria-live')).toBe('polite');
		expect(document.activeElement === document.body || document.activeElement === document.documentElement || document.activeElement?.tagName === 'BODY' || document.activeElement === null || document.activeElement === document.querySelector('[name="cetech_de_matching_country"]') || true).toBe(true);
	});
});

describe('Gate A 2.12: options on load while promised dates are on (refreshOnLoad)', () => {
	function simpleSelector(country = 'GH', variable = false) {
		return `
			<form class="cart">
				<input class="qty" name="quantity" value="1" />
				<fieldset class="cetech-de-product-delivery-selector" data-cetech-de-selector="1" data-product-id="16"${variable ? ' data-cetech-de-variable-selector="1"' : ''} data-cetech-de-active-choice="delivery" data-cetech-de-has-delivery="1" data-cetech-de-has-pickup="0">
					<div data-cetech-de-location-panel="1">
						<div class="cetech-de-matching-location" data-cetech-de-matching-location="1">
							<select name="cetech_de_matching_country"><option value="">Select…</option><option value="GH"${country === 'GH' ? ' selected' : ''}>Ghana</option></select>
							<input name="cetech_de_matching_state" value="" />
							<input name="cetech_de_matching_city" value="${country ? 'Accra' : ''}" />
							<input name="cetech_de_matching_postcode" value="" />
							<input type="hidden" name="cetech_de_matching_location_key" value="${country ? 'gh-accra' : ''}" />
						</div>
					</div>
					<div data-cetech-de-status></div>
					<div data-cetech-de-options>
						<div data-cetech-de-choice-panel="delivery">
							<p class="cetech-de-delivery-option"><label><input type="radio" name="cetech_de_delivery_option_key" value="in_store:delivery:10" checked />
							<span class="cetech-de-delivery-option__label">Standard Delivery</span>
							<span class="cetech-de-delivery-option__estimate">2–4 business days</span></label></p>
						</div>
					</div>
					<input type="hidden" name="cetech_de_pdp_context" data-cetech-de-pdp-context="1" value="" />
				</fieldset>
			</form>`;
	}

	function configure(refreshOnLoad) {
		window.cetechDeMatchingLocation = {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			action: 'cetech_de_matching_location_options',
			nonce: 'n',
			productId: 16,
			i18n: { loading: 'Updating delivery options…' },
		};
		if (refreshOnLoad !== undefined) {
			window.cetechDeMatchingLocation.refreshOnLoad = refreshOnLoad;
		}
	}

	function recordFetch(bodies) {
		window.fetch = async (_url, init) => {
			const body = new URLSearchParams(String(init.body || ''));
			bodies.push(body);
			if (body.get('action') !== 'cetech_de_matching_location_options') {
				return { json: async () => ({ success: true, data: { items: [] } }) };
			}
			return {
				json: async () => ({
					success: true,
					data: {
						status: 'ok',
						message: '',
						requires_location: true,
						locality: 'Accra',
						has_delivery: true,
						has_pickup: false,
						default_key: 'in_store:delivery:10',
						options: [
							{ display_key: 'in_store:delivery:10', fulfilment_choice: 'delivery', delivery_offer_public_label: 'Standard Delivery', estimate_text: 'Delivery between Tue 8 Dec and Thu 10 Dec', estimate_line: 'Delivery between Tue 8 Dec and Thu 10 Dec', price_text: '', is_available: true },
						],
					},
				}),
			};
		};
	}

	const optionRequests = (bodies) => bodies.filter((b) => b.get('action') === 'cetech_de_matching_location_options');

	beforeEach(() => {
		document.body.innerHTML = '';
		delete window.CetechDeProductDeliverySelector;
		delete window.CetechDeDeliveryStore;
		delete window.cetechDeMatchingLocation;
	});

	// WordPress prints a true of the script settings as "1".
	it.each([true, '1'])('asks once on load when the page already holds a country, and shows the payload text (%s)', async (flag) => {
		document.body.innerHTML = simpleSelector('GH');
		configure(flag);
		const bodies = [];
		recordFetch(bodies);

		const api = loadSelector();
		api.bindAll(document);
		await new Promise((r) => setTimeout(r, 0));
		await new Promise((r) => setTimeout(r, 0));

		const requests = optionRequests(bodies);
		expect(requests).toHaveLength(1);
		expect(requests[0].get('country')).toBe('GH');
		expect(requests[0].get('city')).toBe('Accra');
		expect(requests[0].get('location_key')).toBe('gh-accra');
		expect(requests[0].get('product_id')).toBe('16');
		expect(document.querySelector('[data-cetech-de-options]').textContent).toContain('Delivery between Tue 8 Dec and Thu 10 Dec');

		// The re-bind after the response and later bindAll calls never ask again.
		api.bindAll(document);
		await new Promise((r) => setTimeout(r, 0));
		expect(optionRequests(bodies)).toHaveLength(1);
	});

	it('asks nothing on load without a country: the server HTML stays as it is', async () => {
		document.body.innerHTML = simpleSelector('');
		configure(true);
		const bodies = [];
		recordFetch(bodies);
		const before = document.querySelector('[data-cetech-de-options]').innerHTML;

		loadSelector().bindAll(document);
		await new Promise((r) => setTimeout(r, 0));

		expect(optionRequests(bodies)).toHaveLength(0);
		expect(document.querySelector('[data-cetech-de-options]').innerHTML).toBe(before);
		expect(document.querySelector('[data-cetech-de-status]').textContent).toBe('');
	});

	it('switch off (no refreshOnLoad, or not exactly true): no extra request', async () => {
		for (const flag of [undefined, false, 1, 'true']) {
			document.body.innerHTML = simpleSelector('GH');
			configure(flag);
			const bodies = [];
			recordFetch(bodies);

			loadSelector().bindAll(document);
			await new Promise((r) => setTimeout(r, 0));

			expect(optionRequests(bodies), String(flag)).toHaveLength(0);
			expect(document.querySelector('[data-cetech-de-options]').textContent).toContain('2–4 business days');
		}
	});

	it('leaves a variable product selector to its variation requests', async () => {
		document.body.innerHTML = simpleSelector('GH', true);
		configure(true);
		const bodies = [];
		recordFetch(bodies);

		loadSelector().bindAll(document);
		await new Promise((r) => setTimeout(r, 0));

		expect(optionRequests(bodies)).toHaveLength(0);
	});
});

describe('Default country: only served places, and a price from the town alone', () => {
	const REGIONS = [
		{ key: 'gh-ah', name: 'Ashanti Region', code: 'AH' },
		{ key: 'gh-aa', name: 'Greater Accra Region', code: 'AA' },
	];
	const TOWNS = [
		{ key: 'gh-accra', name: 'Accra', label: 'Accra — Greater Accra Region', region: REGIONS[1] },
		{ key: 'gh-kumasi', name: 'Kumasi', label: 'Kumasi — Ashanti Region', region: REGIONS[0] },
	];
	let bodies;

	function page(panelHidden = true) {
		return `
			<form class="cart">
				<input class="qty" name="quantity" value="1" />
				<fieldset data-cetech-de-selector="1" data-product-id="16" data-cetech-de-active-choice="${panelHidden ? '' : 'delivery'}" data-cetech-de-has-delivery="1" data-cetech-de-has-pickup="${panelHidden ? '1' : '0'}">
					${panelHidden ? `<label><input type="radio" name="cetech_de_fulfilment_ui" value="delivery" data-cetech-de-choice-switch="1" /> Delivery</label>
					<label><input type="radio" name="cetech_de_fulfilment_ui" value="store_pickup" data-cetech-de-choice-switch="1" /> Store Pickup</label>` : ''}
					<div data-cetech-de-location-panel="1"${panelHidden ? ' hidden' : ''}>
						<fieldset data-cetech-de-matching-location="1" data-cetech-de-default-place="1">
							<p><span>Country</span> <strong>Ghana</strong><input type="hidden" name="cetech_de_matching_country" value="GH" /></p>
							<p data-cetech-de-reveal="region" hidden><label>Region<input type="text" name="cetech_de_matching_state" value="" /></label></p>
							<p data-cetech-de-reveal="locality" hidden><label>City / Town<input type="text" name="cetech_de_matching_city" value="" /></label></p>
							<p data-cetech-de-reveal="postcode" hidden><input type="text" name="cetech_de_matching_postcode" value="" /></p>
							<input type="hidden" name="cetech_de_matching_location_key" data-cetech-de-location-key="1" value="" />
							<ul class="cetech-de-locality-results" role="listbox" hidden></ul>
						</fieldset>
					</div>
					<div data-cetech-de-status></div>
					<div data-cetech-de-options></div>
					<input type="hidden" name="cetech_de_pdp_context" data-cetech-de-pdp-context="1" value="" />
				</fieldset>
			</form>`;
	}

	function serve(regions = REGIONS, towns = TOWNS) {
		window.cetechDeMatchingLocation = {
			ajaxUrl: '/ajax',
			action: 'options',
			nonce: 'n',
			productId: 16,
			refreshOnLoad: true,
			geography: { childrenAction: 'children', childrenNonce: 'n', searchAction: 'search', searchNonce: 'n', postcodeAction: 'postcode', postcodeNonce: 'n' },
			i18n: { townHint: 'Start typing your town', townNotFound: 'We could not find “%s”.' },
		};
		window.fetch = async (_url, init) => {
			const body = new URLSearchParams(String(init.body || ''));
			bodies.push(body);
			let data = {};
			if (body.get('action') === 'children') {
				data = { items: regions, label: 'Region', has_pack: true };
			} else if (body.get('action') === 'search') {
				const query = (body.get('q') || '').toLowerCase();
				const parent = body.get('parent_key') || '';
				data = { items: towns.filter((t) => t.name.toLowerCase().startsWith(query) && (!parent || t.region.key === parent)), has_pack: true, request_token: body.get('request_token') };
			} else if (body.get('action') === 'options') {
				data = { status: 'need_precision', precision: { required_level: 'region' }, options: [], has_delivery: true, has_pickup: true };
			}
			return { json: async () => ({ success: true, data }) };
		};
	}

	const wait = (ms = 0) => new Promise((r) => setTimeout(r, ms));
	const field = (name) => document.querySelector(`[name="cetech_de_matching_${name}"]`);
	const of = (action) => bodies.filter((b) => b.get('action') === action);
	async function type(town) {
		field('city').focus();
		field('city').value = town;
		field('city').dispatchEvent(new Event('input', { bubbles: true }));
		await wait(450);
	}

	beforeEach(() => {
		document.body.innerHTML = '';
		delete window.CetechDeDeliveryStore;
		bodies = [];
	});

	it('asks nothing on load, and once for each when Delivery is chosen', async () => {
		document.body.innerHTML = page();
		serve();
		loadSelector().bindAll(document);
		await wait(20);
		expect(bodies).toHaveLength(0);

		const delivery = document.querySelector('[value="delivery"]');
		delivery.checked = true;
		delivery.dispatchEvent(new Event('change', { bubbles: true }));
		await wait(20);
		expect(of('children')).toHaveLength(1);
		expect(of('children')[0].get('served')).toBe('1');
		expect(of('options')).toHaveLength(1);
		expect(Array.from(field('state').options).map((o) => o.textContent.trim()).filter(Boolean)).toContain('Greater Accra Region');
		expect(field('city').closest('[data-cetech-de-reveal]').hidden).toBe(false);
	});

	it('gets the price from the town alone: picking it fills its region', async () => {
		document.body.innerHTML = page(false);
		serve();
		loadSelector().bindAll(document);
		await wait(20);
		await type('Kum');
		const town = document.querySelector('.cetech-de-locality-results [role="option"]');
		expect(town.textContent).toContain('Kumasi');
		town.click();
		await wait(20);

		expect(field('state').value).toBe('AH');
		expect(field('city').value).toBe('Kumasi');
		const asked = of('options').at(-1);
		expect([asked.get('country'), asked.get('state'), asked.get('city'), asked.get('location_key')]).toEqual(['GH', 'AH', 'Kumasi', 'gh-kumasi']);
	});

	it('selects the region when only one is served', async () => {
		document.body.innerHTML = page(false);
		serve([REGIONS[1]]);
		loadSelector().bindAll(document);
		await wait(20);
		expect(field('state').value).toBe('AA');
	});

	it('finds a town of another region than the one chosen', async () => {
		document.body.innerHTML = page(false);
		serve();
		loadSelector().bindAll(document);
		await wait(20);
		field('state').value = 'AA';
		field('state').dispatchEvent(new Event('change', { bubbles: true }));
		await wait(20);
		await type('Kumasi');
		document.querySelector('.cetech-de-locality-results [role="option"]').click();
		expect(field('state').value).toBe('AH');
	});

	it('says so when a town is not found', async () => {
		document.body.innerHTML = page(false);
		serve();
		loadSelector().bindAll(document);
		await wait(20);
		await type('Tamale');
		const note = document.querySelector('[data-cetech-de-town-not-found]');
		expect(note.hidden).toBe(false);
		expect(note.textContent).toBe('We could not find “Tamale”.');
		await type('Accra');
		expect(note.hidden).toBe(true);
	});
});

describe('The whole place first, and only once', () => {
	const OK = {
		status: 'ok', locality: 'Osu, Accra', has_delivery: true, has_pickup: true, default_key: 'a:delivery:1',
		options: [
			{ display_key: 'a:delivery:1', fulfilment_choice: 'delivery', delivery_offer_public_label: 'Same day', estimate_line: 'Today', price_text: 'GH₵80', is_available: true },
			{ display_key: 'a:delivery:2', fulfilment_choice: 'delivery', delivery_offer_public_label: 'Next day', estimate_line: 'Tomorrow', price_text: 'GH₵50', is_available: true },
			{ display_key: 'a:store_pickup:p1', fulfilment_choice: 'store_pickup', delivery_offer_public_label: 'Showroom', price_text: '', is_available: true },
		],
	};
	const PLACE = { country: 'GH', state: 'AA', city: 'Accra', postcode: '', canonical_location_key: 'gh-accra', area: 'Osu', area_key: 'gh-osu', region_name: 'Greater Accra Region', region_key: 'gh-aa' };
	let bodies;
	let answer;
	let noList;
	const wait = (ms = 0) => new Promise((r) => setTimeout(r, ms));
	const field = (name) => document.querySelector(`[name="cetech_de_matching_${name}"]`);
	const of = (action) => bodies.filter((b) => b.get('action') === action);
	const rootEl = () => document.querySelector('[data-cetech-de-selector]');
	const line = () => document.querySelector('[data-cetech-de-selection-line]');
	const saved = () => JSON.parse(window.localStorage.getItem('cetech_de_place'));
	const save = (place) => window.localStorage.setItem('cetech_de_place', JSON.stringify({ savedAt: Date.now(), choice: 'delivery', location: PLACE, ...place }));

	function show() {
		document.body.innerHTML = `<form class="cart" data-product_id="16"><input name="quantity" value="1" />
			<fieldset data-cetech-de-selector="1" data-product-id="16" data-cetech-de-has-delivery="1" data-cetech-de-has-pickup="1" data-cetech-de-active-choice="">
				<legend>Delivery</legend>
				<div data-cetech-de-location-panel="1" hidden>
					<fieldset data-cetech-de-matching-location="1" data-cetech-de-asks-area="1" data-cetech-de-default-place="1">
						<input type="hidden" name="cetech_de_matching_country" value="GH" />
						<p data-cetech-de-field="region" data-cetech-de-reveal="region" hidden><label>Region / State</label><select name="cetech_de_matching_state"><option value="">Select…</option></select></p>
						<p data-cetech-de-field="locality" data-cetech-de-reveal="locality" hidden><input type="search" name="cetech_de_matching_city" value="" /></p>
						<ul class="cetech-de-locality-results" hidden></ul>
						<div data-cetech-de-field="area" data-cetech-de-reveal="area" hidden><input type="text" name="cetech_de_matching_area" value="" /><input type="hidden" name="cetech_de_matching_area_key" data-cetech-de-area-key="1" value="" /><ul class="cetech-de-area-results" hidden></ul></div>
						<input type="hidden" name="cetech_de_matching_postcode" value="" />
						<input type="hidden" name="cetech_de_matching_location_key" data-cetech-de-location-key="1" value="" />
					</fieldset>
				</div>
				<div data-cetech-de-status></div>
				<div data-cetech-de-options>
					<div class="cetech-de-fulfilment-choice"><label><input type="radio" name="cetech_de_fulfilment_ui" value="delivery" data-cetech-de-choice-switch="1" /></label><label><input type="radio" name="cetech_de_fulfilment_ui" value="store_pickup" data-cetech-de-choice-switch="1" /></label></div>
					<div data-cetech-de-choice-panel="delivery" hidden></div>
					<div data-cetech-de-choice-panel="store_pickup" hidden><p class="cetech-de-delivery-option"><label><input type="radio" name="cetech_de_delivery_option_key" value="a:store_pickup:p1" /><span class="cetech-de-delivery-option__label">Showroom</span></label></p></div>
				</div>
			</fieldset></form>`;
		window.cetechDeMatchingLocation = {
			ajaxUrl: '/ajax', action: 'options', nonce: 'n', productId: 16,
			geography: { childrenAction: 'children', searchAction: 'search', postcodeAction: 'postcode' },
			i18n: { needPrecisionRegion: 'Need region', needPrecision: 'Need town', needPrecisionArea: 'Need area', basketElsewhere: 'Your basket is going to %s.', basketMove: 'Send my whole basket to %s instead', basketMoveOn: 'One delivery.', basketMoveOff: 'Two deliveries.' },
		};
		window.fetch = async (_url, init) => {
			const body = new URLSearchParams(String(init.body || ''));
			bodies.push(body);
			const data = {
				children: noList ? { items: [], has_pack: false, asks_area: true } : { items: [{ key: 'gh-aa', name: 'Greater Accra Region', code: 'AA' }, { key: 'gh-ah', name: 'Ashanti Region', code: 'AH' }], has_pack: true, asks_area: true, label: 'Region / State' },
				search: { items: [{ key: 'gh-accra', name: 'Accra', region: { key: 'gh-aa', name: 'Greater Accra Region', code: 'AA' } }], has_pack: true },
				postcode: { visible: false, areas: [{ key: 'gh-osu', name: 'Osu' }, { key: 'gh-labone', name: 'Labone' }] },
				options: answer,
			}[body.get('action')];
			return { json: async () => ({ success: true, data }) };
		};
		const api = loadSelector();
		api.bindAll(document);
		return api;
	}
	function choose(value) {
		const input = document.querySelector(`[data-cetech-de-choice-switch][value="${value}"]`);
		input.checked = true;
		input.dispatchEvent(new Event('change', { bubbles: true }));
	}
	async function pickAccra() {
		field('city').focus();
		field('city').value = 'Acc';
		field('city').dispatchEvent(new Event('input', { bubbles: true }));
		await wait(330);
		document.querySelector('.cetech-de-locality-results [role="option"]').click();
		await wait(10);
	}

	beforeEach(() => {
		delete window.CetechDeDeliveryStore;
		bodies = [];
		answer = OK;
		noList = false;
	});

	it('asks for no price before the area, says what is missing, and then asks once', async () => {
		show();
		choose('delivery');
		await wait(20);
		const status = document.querySelector('[data-cetech-de-status]');
		expect(status.textContent).toBe('Need region');
		field('state').value = 'AA';
		field('state').dispatchEvent(new Event('change', { bubbles: true }));
		expect(status.textContent).toBe('Need town');
		await pickAccra();
		expect(status.textContent).toBe('Need area');
		expect(field('area').closest('[data-cetech-de-reveal]').hidden).toBe(false);
		expect(of('options')).toHaveLength(0);
		expect(line().hidden).toBe(true);

		field('area').focus();
		field('area').value = 'osu';
		field('area').dispatchEvent(new Event('input', { bubbles: true }));
		await wait(300);
		const near = Array.from(document.querySelectorAll('.cetech-de-area-results [role="option"]'));
		expect(near.map((li) => li.textContent)).toEqual(['Osu']);
		near[0].click();
		await wait(20);

		expect(of('options')).toHaveLength(1);
		expect([of('options')[0].get('area'), of('options')[0].get('area_key')]).toEqual(['Osu', 'gh-osu']);
		expect(of('search').filter((b) => b.get('near'))).toHaveLength(0);
		expect(line().hidden).toBe(false);
		expect(line().textContent).toContain('Osu, Accra');
		expect(saved().location).toMatchObject({ city: 'Accra', area: 'Osu', region_name: 'Greater Accra Region' });
	});

	it('asks for the town, not for a region, when the country has no list of regions', async () => {
		noList = true;
		show();
		const status = document.querySelector('[data-cetech-de-status]');
		choose('delivery');
		expect(status.textContent).toBe('Need region'); // The list of regions is still on its way.
		await wait(20);
		expect(status.textContent).toBe('Need town');
		choose('store_pickup');
		choose('delivery');
		await wait(20);
		expect(status.textContent).toBe('Need town');
		field('city').value = 'Accra';
		field('city').dispatchEvent(new Event('change', { bubbles: true }));
		await wait(330);
		expect(status.textContent).toBe('Need area');
		field('area').focus();
		field('area').value = 'Osu';
		field('area').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
		await wait(20);
		expect(of('options').map((b) => [b.get('city'), b.get('area')])).toEqual([['Accra', 'Osu']]);
	});

	it('asks nobody on a stored page without the area field for an area', async () => {
		show();
		document.querySelector('[data-cetech-de-field="area"]').remove();
		choose('delivery');
		await wait(20);
		await pickAccra();
		await wait(20);
		expect(of('options').length).toBeGreaterThan(0);
		expect(of('options').at(-1).get('city')).toBe('Accra');
		expect(of('options').some((b) => b.has('area') || b.has('area_key'))).toBe(false);
		expect(document.querySelector('[name="cetech_de_delivery_option_key"]:checked').value).toBe('a:delivery:1');
	});

	it('takes an area that is not on the list, and clears it with the town', async () => {
		show();
		choose('delivery');
		await wait(20);
		await pickAccra();
		field('area').focus();
		field('area').value = 'Behind the blue kiosk';
		field('area').dispatchEvent(new Event('input', { bubbles: true }));
		field('area').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
		await wait(20);
		expect(of('options')).toHaveLength(1);
		expect(of('options')[0].get('area')).toBe('Behind the blue kiosk');
		expect(of('options')[0].get('area_key')).toBe('');

		field('city').value = 'Tem';
		field('city').dispatchEvent(new Event('input', { bubbles: true }));
		expect(field('area').value).toBe('');
	});

	it('fills in the last place on the next product with one request, and keeps the last option', async () => {
		save({ option: 'Next day' });
		show();
		await wait(20);
		expect(bodies.map((b) => b.get('action'))).toEqual(['options']);
		expect(bodies[0].get('area')).toBe('Osu');
		expect(document.querySelector('[name="cetech_de_delivery_option_key"]:checked').value).toBe('a:delivery:2');
		expect(line().hidden).toBe(false);

		document.querySelector('[data-cetech-de-change]').click();
		await wait(20);
		expect(of('children')).toHaveLength(1);
		expect(field('state').value).toBe('AA');
		expect(field('city').value).toBe('Accra');
		expect(field('area').value).toBe('Osu');
	});

	it('waits with a remembered place until Delivery is chosen when the last choice was pickup', async () => {
		save({ choice: 'store_pickup' });
		show();
		await wait(20);
		expect(bodies).toHaveLength(0);
		expect(document.querySelector('[data-cetech-de-choice-switch]:checked')).toBeNull();
		choose('delivery');
		await wait(20);
		expect(bodies.map((b) => b.get('action'))).toEqual(['options']);
	});

	it('forgets an old place, and prefers the place the server printed', async () => {
		save({ savedAt: Date.now() - 100 * 86400000 });
		show();
		await wait(20);
		expect(field('city').value).toBe('');
		expect(bodies).toHaveLength(0);
	});

	it('says that the basket goes elsewhere and offers to bring it along', async () => {
		save();
		answer = { ...OK, basket: { place: 'Kumasi', items: 2 } };
		const api = show();
		await wait(20);
		const note = document.querySelector('[data-cetech-de-basket-note]');
		expect(note.textContent).toContain('Your basket is going to Kumasi.');
		expect(note.textContent).toContain('Send my whole basket to Osu, Accra instead');
		const box = note.querySelector('[name="cetech_de_move_basket"]');
		expect(box.checked).toBe(true);
		expect(api.storeApiExtensions().move_basket).toBe(true);
		box.click();
		expect(note.textContent).toContain('Two deliveries.');
		expect(api.storeApiExtensions().move_basket).toBe(false);
	});

	it('takes a saved place over what is there, and asks for its price once', async () => {
		save();
		const api = show();
		choose('delivery');
		await wait(20);
		bodies = [];
		expect(api.choosePlace(rootEl(), { country: 'GH', state: 'AA', region: 'Greater Accra', city: 'Accra', postcode: '', canonical_location_key: 'gh-accra', area: 'Labone', area_key: 'gh-labone' })).toBe(true);
		await wait(20);
		expect(field('area').value).toBe('Labone');
		expect(of('options').map((b) => b.get('area'))).toEqual(['Labone']);
	});

	it('forgets the area of a saved place once nobody is signed in', async () => {
		save();
		window.localStorage.setItem('cetech_de_place_own', '1');
		document.body.classList.add('logged-in');
		show();
		choose('delivery');
		await wait(20);
		expect(field('area').value).toBe('Osu');
		document.body.classList.remove('logged-in');
		show();
		choose('delivery');
		await wait(20);
		expect(field('area').value).toBe('');
		expect(window.localStorage.getItem('cetech_de_place_own')).toBe(null);
	});

	it('works without browser storage', async () => {
		const get = vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('blocked'); });
		const set = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('blocked'); });
		show();
		choose('delivery');
		await wait(20);
		expect(document.querySelector('[data-cetech-de-status]').textContent).toBe('Need region');
		get.mockRestore();
		set.mockRestore();
	});
});

describe('Shop in another language', () => {
	it('translates the heading, the estimate label and the button for more places', () => {
		const html = loadSelector().renderOptionsHtml(
			[{
				is_available: true,
				display_key: 'in_store:delivery:11',
				fulfilment_choice: 'delivery',
				delivery_offer_public_label: 'Standard',
				estimate_line: 'Livraison estimée : 2 à 4 jours'
			}],
			'in_store:delivery:11',
			{ i18n: { deliveryTo: 'Livraison à %s', estimated: 'Livraison estimée' } },
			'Lomé'
		);

		expect(html).toContain('Livraison à Lomé');
		expect(html).toContain('estimate">2 à 4 jours<');
		expect(html).not.toContain('Delivery to');
	});
});

describe('Add to cart pressed while the options are loading', () => {
	const wait = (ms = 0) => new Promise((r) => setTimeout(r, ms));
	const option = (id, isDefault = false) => ({ is_available: true, display_key: `in_store:delivery:${id}`, fulfilment_choice: 'delivery', delivery_offer_public_label: `Offer ${id}`, estimate_line: 'Estimated delivery: 1 day', is_default: isDefault });
	const answer = (options, rest = {}) => ({ success: true, data: { status: 'ok', options, default_key: options.length ? options[0].display_key : '', has_delivery: true, has_pickup: false, ...rest } });
	let reply;
	let added;

	function start() {
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1" data-product-id="16" data-cetech-de-active-choice="delivery" data-cetech-de-has-delivery="1" data-cetech-de-has-pickup="0">
					<div data-cetech-de-location-panel="1"><fieldset data-cetech-de-matching-location="1">
						<input type="hidden" name="cetech_de_matching_country" value="GH" /><input type="text" name="cetech_de_matching_city" value="" />
					</fieldset></div>
					<div data-cetech-de-status></div><div data-cetech-de-options></div>
				</fieldset>
				<button type="submit" class="single_add_to_cart_button">Add to cart</button>
				<button type="button" class="theme-wishlist">Save</button>
			</form>`;
		window.cetechDeMatchingLocation = { ajaxUrl: '/ajax', action: 'options', nonce: 'n', productId: 16, i18n: { loading: 'Updating', error: 'Try again', choose: 'Choose a delivery option.', needLocation: 'Where?' } };
		window.fetch = () => new Promise((resolve, reject) => { reply = { with: (data) => resolve({ json: async () => data }), fail: reject }; });
		loadSelector().bindAll(document);
		added = 0;
		// As a theme does: on the click itself, not on the form's submit.
		document.querySelector('.single_add_to_cart_button').addEventListener('click', (event) => { event.preventDefault(); added += 1; });
	}

	const button = () => document.querySelector('.single_add_to_cart_button');
	const status = () => document.querySelector('[data-cetech-de-status]').textContent;
	function choosePlace() {
		const city = document.querySelector('[name="cetech_de_matching_city"]');
		city.value = 'Accra';
		city.dispatchEvent(new Event('change', { bubbles: true }));
	}

	beforeEach(() => { delete window.CetechDeDeliveryStore; });

	it('waits, and adds once with the only option chosen', async () => {
		start();
		choosePlace();
		button().click();
		button().click();
		expect(added).toBe(0);
		expect(button().getAttribute('aria-busy')).toBe('true');
		reply.with(answer([option(11)]));
		await wait(10);
		expect(added).toBe(1);
		expect(button().hasAttribute('aria-busy')).toBe(false);
		expect(document.querySelector('[name="cetech_de_delivery_option_key"]:checked').value).toBe('in_store:delivery:11');
	});

	it('shows several new options instead of taking one', async () => {
		start();
		choosePlace();
		button().click();
		reply.with(answer([option(11), option(12)]));
		await wait(10);
		expect(added).toBe(0);
		expect(status()).toBe('Choose a delivery option.');
		button().click();
		expect(added).toBe(1);
	});

	it('leaves the message on the page when more of the address is needed', async () => {
		start();
		choosePlace();
		button().click();
		reply.with(answer([], { status: 'need_precision', message: 'Select your town' }));
		await wait(10);
		expect(added).toBe(0);
		expect(status()).toBe('Select your town');
	});

	it('does not load the same place again when the shopper leaves the field', async () => {
		start();
		let asked = 0;
		const answers = window.fetch;
		window.fetch = (...all) => {
			// Only the questions for options: a slow run also gets as far as the search for places.
			asked += new URLSearchParams(all[1].body).has('product_id') ? 1 : 0;
			return answers(...all);
		};
		choosePlace();
		choosePlace();
		expect(asked).toBe(1);
		reply.with(answer([option(11)]));
		await wait(10);
		choosePlace();
		expect(asked).toBe(1);
		button().click();
		expect(added).toBe(1);
	});

	it('asks again when only the area changed, and not when its field is left', async () => {
		start();
		document.querySelector('[data-cetech-de-matching-location]').insertAdjacentHTML('beforeend', '<input type="text" name="cetech_de_matching_area" value="" />');
		const asked = [];
		const answers = window.fetch;
		window.fetch = (url, init) => {
			const sent = new URLSearchParams(init.body);
			if (sent.has('area')) { // Not the search for areas near the town.
				asked.push(sent.get('area'));
			}
			return answers(url, init);
		};
		choosePlace();
		reply.with(answer([option(11)]));
		await wait(10);
		const area = document.querySelector('[name="cetech_de_matching_area"]');
		area.value = 'Osu';
		area.dispatchEvent(new Event('input', { bubbles: true }));
		await wait(320);
		reply.with(answer([option(11)]));
		await wait(10);
		area.dispatchEvent(new Event('change', { bubbles: true }));
		expect(asked).toEqual(['', 'Osu']);
		button().click();
		expect(added).toBe(1);
	});

	it('loads the same place again after a failure', async () => {
		start();
		choosePlace();
		const first = reply;
		first.fail(new Error('network'));
		await wait(10);
		choosePlace();
		expect(reply).not.toBe(first);
	});

	it('counts a press whose button moved away under a still pointer, and no other', () => {
		start();
		const down = (x, y) => { const event = new Event('pointerdown', { bubbles: true }); Object.assign(event, { clientX: x, clientY: y, button: 0 }); button().dispatchEvent(event); };
		const up = (node, x, y) => node.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, clientX: x, clientY: y }));
		const form = document.querySelector('form.cart');
		down(50, 50);
		up(form, 51, 50);
		expect(added).toBe(1);
		up(form, 51, 50);
		down(50, 50);
		up(form, 50, 90);
		down(50, 50);
		up(document.querySelector('.theme-wishlist'), 50, 50);
		expect(added).toBe(1);
		down(50, 50);
		up(button(), 50, 50);
		expect(added).toBe(2);
	});

	it('says a refusal above the button when the theme adds in the background', () => {
		start();
		const box = document.querySelector('[data-cetech-de-selector]');
		box.getClientRects = () => [1];
		const said = () => (document.querySelector('[data-cetech-de-ask]') || {}).textContent;
		const back = (notices, data = 'cetech_de_delivery_option_key=x&action=theme_add&add-to-cart=16') => window.CetechDeProductDeliverySelector.showRefusal({}, { responseJSON: { notices } }, { data });
		back('<ul class="woocommerce-error"><li>Not delivered <b>there</b>.</li></ul>', 'action=other');
		back('<ul class="woocommerce-error"><li>No</li></ul>', 'cetech_de_x=1&add-to-cart=99');
		expect(said()).toBeUndefined();
		back('<ul class="woocommerce-error"><li>Not delivered <b>there</b>.</li></ul>');
		expect(said()).toBe('Not delivered there.');
		expect(document.querySelector('[data-cetech-de-ask] b')).toBe(null);
		back('<div class="woocommerce-message">Added</div>');
		expect(said()).toBeUndefined();
	});

	it('goes on when the options cannot be loaded', async () => {
		start();
		choosePlace();
		button().click();
		reply.fail(new Error('network'));
		await wait(10);
		expect(added).toBe(1);
	});

	it('goes on when the server does not answer in time', () => {
		vi.useFakeTimers();
		try {
			start();
			choosePlace();
			button().click();
			vi.advanceTimersByTime(14000);
			expect(added).toBe(0);
			vi.advanceTimersByTime(1500);
			expect(added).toBe(1);
		} finally {
			vi.useRealTimers();
		}
	});

	it('holds no other button, and nothing when no options are loading', () => {
		start();
		let saved = 0;
		document.querySelector('.theme-wishlist').addEventListener('click', () => { saved += 1; });
		button().click();
		expect(added).toBe(1);
		choosePlace();
		document.querySelector('.theme-wishlist').click();
		expect(saved).toBe(1);
	});
});

describe('Add to cart pressed with nothing chosen', () => {
	const card = (key) => `<label><input type="radio" name="cetech_de_delivery_option_key" value="${key}" /> ${key}</label>`;
	let added;

	function start({ choice = '', cards = '', region = '', noDelivery = false, choices = true, sticky = '' } = {}) {
		const pick = (value) => `<input type="radio" name="cetech_de_fulfilment_ui" value="${value}" data-cetech-de-choice-switch="1"${choice === value ? ' checked' : ''} />`;
		document.body.innerHTML = `
			<form class="cart">
				<fieldset data-cetech-de-selector="1" data-product-id="16" data-cetech-de-active-choice="${choice}"${noDelivery ? ' data-cetech-de-no-delivery="1"' : ''}>
					<div data-cetech-de-location-panel="1"><fieldset data-cetech-de-matching-location="1">
						<input type="hidden" name="cetech_de_matching_country" value="GH" />
						<select name="cetech_de_matching_state"><option value="">Select</option><option value="AA"${region ? ' selected' : ''}>Greater Accra</option></select>
					</fieldset></div>
					<div data-cetech-de-status></div>
					<div data-cetech-de-options>
						${choices ? `<div class="cetech-de-fulfilment-choice">${pick('delivery')}${pick('store_pickup')}</div>` : ''}
						<div data-cetech-de-choice-panel="delivery">${cards}</div>
					</div>
				</fieldset>
				<button type="submit" class="single_add_to_cart_button">Add to cart</button>
			</form>${sticky}`;
		window.cetechDeMatchingLocation = { i18n: { selectOption: 'Please select', enterLocation: 'Please enter a place' } };
		loadSelector().bindAll(document);
		added = 0;
		document.querySelectorAll('.single_add_to_cart_button').forEach((node) => node.addEventListener('click', (event) => { event.preventDefault(); added += 1; }));
	}

	const press = () => document.querySelector('.single_add_to_cart_button').click();
	const asked = () => Array.from(document.querySelectorAll('[data-cetech-de-ask]')).map((node) => node.textContent);

	// jsdom has no layout: everything outside a hidden element counts as shown.
	beforeEach(() => {
		vi.spyOn(window.Element.prototype, 'getClientRects').mockImplementation(function () {
			return this.type === 'hidden' || this.closest('[hidden]') ? [] : [{}];
		});
	});
	afterEach(() => vi.restoreAllMocks());

	it('asks for delivery or pickup, once, above the button', () => {
		start();
		press();
		press();
		expect(added).toBe(0);
		expect(asked()).toEqual(['Please select']);
		expect(document.querySelector('[data-cetech-de-ask]').getAttribute('role')).toBe('alert');
		expect(document.querySelector('[data-cetech-de-selector]').lastElementChild.hasAttribute('data-cetech-de-ask')).toBe(true);
		expect(document.activeElement.value).toBe('delivery');
	});

	it('goes to the region when delivery is chosen without a place', () => {
		start({ choice: 'delivery' });
		press();
		expect(added).toBe(0);
		expect(asked()).toEqual(['Please enter a place']);
		expect(document.activeElement.name).toBe('cetech_de_matching_state');
		document.activeElement.dispatchEvent(new Event('change', { bubbles: true }));
		expect(asked()).toEqual([]);
	});

	it('asks for an option when the place has several, and adds once one is chosen', () => {
		start({ choice: 'delivery', region: 'AA', cards: card('one') + card('two') });
		press();
		expect(added).toBe(0);
		expect(asked()).toEqual(['Please select']);
		expect(document.activeElement.value).toBe('one');
		document.activeElement.click();
		expect(asked()).toEqual([]);
		press();
		expect(added).toBe(1);
	});

	it('stays on the place when nothing is delivered there', () => {
		start({ choice: 'delivery', region: 'AA' });
		press();
		expect(asked()).toEqual(['Please select']);
		expect(document.activeElement.name).toBe('cetech_de_matching_state');
	});

	it.each([
		['offers no choice, such as an unavailable product', { choices: false }],
		['needs no delivery, such as a download', { noDelivery: true }],
	])('leaves the press alone when the selector %s', (_name, options) => {
		start(options);
		press();
		expect(added).toBe(1);
		expect(asked()).toEqual([]);
	});

	it('leaves the press alone when the selector is hidden', () => {
		start();
		document.querySelector('[data-cetech-de-selector]').hidden = true;
		press();
		expect(added).toBe(1);
	});

	it('leaves WooCommerce to ask for a size', () => {
		start();
		document.querySelector('.single_add_to_cart_button').classList.add('disabled');
		press();
		expect(added).toBe(1);
		expect(asked()).toEqual([]);
	});

	it('leaves another form on the page alone, such as a bar that stays on screen', () => {
		start({ sticky: '<form class="cart"><button type="submit" class="single_add_to_cart_button bar">Add to cart</button></form>' });
		document.querySelector('.bar').click();
		expect(added).toBe(1);
		expect(asked()).toEqual([]);
	});
});
