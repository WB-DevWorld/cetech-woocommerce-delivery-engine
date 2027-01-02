/**
 * @vitest-environment jsdom
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const source = readFileSync(resolve(root, 'assets/frontend/saved-places.js'), 'utf8');

const HOME = { id: 'h', name: 'Home', usual: false, complete: true, fits: true, first_name: 'Ama', last_name: 'Mensah', phone: '0240000001', country: 'GH', state: 'AA', checkout_state: 'AA', region: 'Greater Accra', city: 'Accra', area: 'Osu', postcode: '', address_1: '12 Palm Street', address_2: '' };
const WORK = { ...HOME, id: 'w', name: 'Work', fits: false, area: 'Adenta', address_1: '3 Office Lane', address_2: 'Floor 2', first_name: 'Kofi' };
const OSU = { mode: 'one', label: 'Osu, Accra', area: 'Osu' };
const ADENTA = { mode: 'one', label: 'Adenta, Accra', area: 'Adenta' };

const i18n = {
	title: 'Your saved places', use: 'Deliver to %s', chosen: 'Chosen', deliveringTo: 'Delivering to %1$s: %2$s', incomplete: 'Something is missing', elsewhere: 'Your basket now goes to %s.',
	question: '%1$s is in %2$s, but the price is for %3$s.', move: 'Send everything to %s', keep: 'Keep %s', moved: 'Your basket now goes to %s. Check the price.', working: 'One moment', failed: 'Failed',
	mixed: '“%1$s” is your address “%2$s” in %3$s, but this order goes to %4$s.', halfMoved: 'Reload and check the address.', summary: 'We deliver to', notYours: 'Not right?', saveOffer: 'Save this address', saveName: 'Name', save: 'Save', saved: 'Saved as %s', manage: 'Manage',
};

let asked;
let answers;
const settle = () => new Promise((r) => setTimeout(r, 10));
const text = (selector) => document.querySelector(selector)?.textContent ?? '';
const status = () => text('.cetech-de-saved-places__status');
const press = (label) => {
	const button = [...document.querySelectorAll('button')].find((b) => b.textContent.startsWith(label));
	if (!button) {
		throw new Error(`no button "${label}"`);
	}
	button.click();
	return settle();
};

function run(config) {
	window.cetechDeSavedPlaces = { ajaxUrl: '/ajax', action: 'cetech_de_saved_places', nonce: 'n', signedIn: '1', accountUrl: '/account', basket: OSU, i18n, ...config };
	eval(source);
	return settle();
}

beforeEach(() => {
	asked = [];
	answers = { list: { places: [HOME, WORK], basket: OSU, propose: '' } };
	Element.prototype.scrollIntoView = () => {};
	window.fetch = async (_url, init) => {
		const body = new URLSearchParams(init.body);
		asked.push(body);
		const data = answers[body.get('do')];
		return { json: async () => ({ success: !data?.message, data }) };
	};
});

afterEach(() => {
	document.body.innerHTML = '';
	delete window.cetechDeSavedPlaces;
	delete window.wp;
	delete window.CetechDeProductDeliverySelector;
});

describe('at the classic checkout', () => {
	const NAMES = ['first_name', 'last_name', 'phone', 'country', 'city', 'postcode', 'address_1', 'address_2'];
	const field = (name) => document.querySelector(`[name="billing_${name}"]`);
	const type = (name, value) => {
		field(name).value = value;
		field(name).dispatchEvent(new Event('change', { bubbles: true }));
	};
	const open = (config = {}, values = {}) => {
		document.body.innerHTML = `<form class="checkout"><div id="customer_details">${NAMES.map((n) => `<input name="billing_${n}" value="${values[n] ?? ''}">`).join('')}
			<select name="billing_state"><option value="">-</option><option value="AA"${values.state ? ' selected' : ''}>Greater Accra</option></select></div><p><button id="place_order">Place order</button></p></form>`;
		return run({ where: 'checkout', ...config });
	};
	const filled = { ...HOME };

	it('says in words which saved place the fields hold, and stops when a word changes', async () => {
		await open({}, filled);
		expect(status()).toBe('Delivering to Home: Ama Mensah, 0240000001, 12 Palm Street, Osu, Accra, Greater Accra');
		expect(text('.cetech-de-delivering-to strong')).toBe('We deliver to: Home');
		type('address_1', '77 New Road');
		expect(status()).toBe('');
		expect(text('.cetech-de-delivering-to')).toContain('We deliver to');
		expect(text('.cetech-de-delivering-to')).not.toContain('Home');
		expect(text('.cetech-de-delivering-to address')).toContain('77 New Road');
	});

	it('proposes nothing by itself over an address that is there, and the usual place in an empty form', async () => {
		answers.list.places = [{ ...HOME, usual: true }, WORK];
		await open({}, { ...filled, address_1: '77 New Road' });
		expect(field('address_1').value).toBe('77 New Road');
		await open();
		expect(field('address_1').value).toBe('12 Palm Street');
		expect(status()).toContain('Delivering to Home');
	});

	it('asks before it moves the basket, and "Keep" changes nothing', async () => {
		await open({}, filled);
		await press('Deliver to Work');
		expect(text('[role="alert"]')).toContain('Work is in Adenta, Accra, Greater Accra, but the price is for Osu, Accra.');
		await press('Keep Osu, Accra');
		expect(field('address_1').value).toBe('12 Palm Street');
		expect(asked.map((b) => b.get('do'))).toEqual(['list']);
	});

	it('moves the basket and the whole address together', async () => {
		answers.move = { places: [{ ...HOME, fits: false }, { ...WORK, fits: true }], basket: ADENTA };
		await open({}, filled);
		await press('Deliver to Work');
		await press('Send everything to Work');
		expect(asked.at(-1).get('place')).toBe('w');
		expect(['first_name', 'address_1', 'address_2'].map((n) => field(n).value)).toEqual(['Kofi', '3 Office Lane', 'Floor 2']);
		expect(status()).toBe('Your basket now goes to Work, Adenta, Accra, Greater Accra. Check the price.');
		expect(text('.cetech-de-delivering-to')).toContain('Adenta, Accra, Greater Accra');
	});

	it('leaves the form alone when the basket cannot move', async () => {
		answers.move = { message: 'Blanket cannot go there.' };
		await open({}, filled);
		await press('Deliver to Work');
		await press('Send everything to Work');
		expect(status()).toBe('Blanket cannot go there.');
		expect(field('address_1').value).toBe('12 Palm Street');
	});

	it('warns when the street is that of a place somewhere else', async () => {
		answers.list = { places: [{ ...HOME, fits: false }, { ...WORK, fits: true }], basket: ADENTA, propose: '' };
		await open({ basket: ADENTA }, filled);
		expect(status()).toBe('“12 Palm Street” is your address “Home” in Osu, Accra, Greater Accra, but this order goes to Adenta, Accra.');
		expect(document.querySelector('.is-warning')).not.toBe(null);
		await press('Deliver to Work');
		expect(status()).toContain('Delivering to Work');
		expect(document.querySelector('.is-warning')).toBe(null);
	});

	it('has no button for a place with something missing', async () => {
		answers.list.places = [{ ...HOME, complete: false }];
		await open();
		expect(text('.cetech-de-saved-places__incomplete')).toBe('Something is missing');
		expect([...document.querySelectorAll('.cetech-de-saved-places button')]).toHaveLength(0);
	});

	it('saves the typed address under a name, and shows a refusal', async () => {
		await open({}, { ...filled, address_1: '77 New Road' });
		await press('Save this address');
		document.querySelector('#cetech-de-save-place-name').value = 'Aunt';
		answers.save = { message: 'That name is taken.' };
		await press('Save');
		document.querySelector('.cetech-de-save-place__form button').click();
		await settle();
		expect(text('.cetech-de-save-place')).toContain('That name is taken.');
		answers.save = { places: [HOME, { ...HOME, id: 'n', name: 'Aunt', address_1: '77 New Road' }], basket: OSU };
		document.querySelector('.cetech-de-save-place__form button').click();
		await settle();
		expect([asked.at(-1).get('name'), asked.at(-1).get('address_1')]).toEqual(['Aunt', '77 New Road']);
		expect(text('.cetech-de-save-place')).toContain('Saved as Aunt');
		expect(status()).toContain('Delivering to Aunt');
	});

	it('shows a guest the address again, without asking the shop anything', async () => {
		await open({ signedIn: '' }, filled);
		expect(text('.cetech-de-delivering-to')).toContain('12 Palm Street');
		expect(document.querySelector('.cetech-de-save-place').hidden).toBe(true);
		expect(asked).toHaveLength(0);
	});

	it('shows nothing for a basket that is collected', async () => {
		answers.list.basket = { mode: 'none', label: '', area: '' };
		await open({ basket: answers.list.basket }, filled);
		expect(document.querySelector('.cetech-de-saved-places').hidden).toBe(true);
		expect(document.querySelector('.cetech-de-delivering-to')?.isConnected ?? false).toBe(false);
	});
});

describe('at the checkout block', () => {
	let cart;
	let sent;
	let refuse;
	const open = () => {
		cart = { shippingAddress: { ...HOME }, billingAddress: { ...HOME, email: 'ama@example.com' } };
		sent = [];
		refuse = false;
		document.body.innerHTML = '<div><div class="wp-block-woocommerce-checkout"></div></div>';
		window.wp = { data: {
			select: (store) => (store === 'wc/store/cart' ? { getCustomerData: () => cart } : { getUseShippingAsBilling: () => true }),
			dispatch: () => ({
				setShippingAddress: (a) => { cart = { ...cart, shippingAddress: a }; },
				setBillingAddress: (a) => { cart = { ...cart, billingAddress: a }; },
				updateCustomerData: (data) => { sent.push(data); return refuse ? Promise.reject(new Error('network')) : Promise.resolve(); },
			}),
			subscribe: () => {},
		} };
		return run({ where: 'checkout' });
	};

	beforeEach(() => {
		answers.move = { places: [{ ...HOME, fits: false }, { ...WORK, fits: true }], basket: ADENTA };
	});

	// Order 20 of the trial went to Adenta with the street of Home: the old address came back with the new basket.
	it('sends the whole new address with the move', async () => {
		await open();
		await press('Deliver to Work');
		await press('Send everything to Work');
		expect(cart.shippingAddress).toMatchObject({ address_1: '3 Office Lane', address_2: 'Floor 2', first_name: 'Kofi' });
		expect(sent).toHaveLength(1);
		expect(sent[0].shipping_address).toMatchObject({ address_1: '3 Office Lane', state: 'AA' });
		expect(sent[0].billing_address).toMatchObject({ address_1: '3 Office Lane', email: 'ama@example.com' });
		expect(status()).toContain('Your basket now goes to Work');
	});

	it('does not say that all is well when the address did not arrive', async () => {
		await open();
		refuse = true;
		await press('Deliver to Work');
		await press('Send everything to Work');
		expect(status()).toBe('Reload and check the address.');
	});
});

describe('on a product', () => {
	let chosen;
	const open = (values = {}) => {
		chosen = vi.fn((_root, place) => {
			['country', 'state', 'city', 'area'].forEach((n) => { document.querySelector(`[name="cetech_de_matching_${n}"]`).value = place[n]; });
			return true;
		});
		window.CetechDeProductDeliverySelector = { choosePlace: chosen };
		document.body.innerHTML = `<div data-cetech-de-selector="1"><div data-cetech-de-location-panel="1">${['country', 'state', 'city', 'area'].map((n) => `<input name="cetech_de_matching_${n}" value="${values[n] ?? ''}">`).join('')}</div></div>`;
		return run({ where: 'product' });
	};

	it('starts with the usual place and names it', async () => {
		answers.list.places = [HOME, { ...WORK, usual: true }];
		answers.pick = { places: answers.list.places, basket: OSU };
		await open();
		expect(chosen).toHaveBeenCalledTimes(1);
		expect(status()).toContain('Delivering to Work: Kofi Mensah');
		expect(asked.map((b) => b.get('do'))).toEqual(['list', 'pick']);
	});

	it('leaves a town that is there, and waits for a pick', async () => {
		answers.list.places = [{ ...HOME, usual: true }, WORK];
		answers.pick = { places: answers.list.places, basket: OSU };
		await open({ country: 'GH', state: 'AA', city: 'Kumasi' });
		expect(chosen).not.toHaveBeenCalled();
		await press('Deliver to Work');
		expect(status()).toContain('Delivering to Work');
		const area = document.querySelector('[name="cetech_de_matching_area"]');
		area.value = 'Osu';
		area.dispatchEvent(new Event('input', { bubbles: true }));
		expect(status()).toBe('');
	});
});
