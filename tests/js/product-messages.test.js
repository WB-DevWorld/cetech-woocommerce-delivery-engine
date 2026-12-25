/**
 * @vitest-environment jsdom
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const source = readFileSync(resolve(root, 'assets/frontend/product-messages.js'), 'utf8');

const NOW = Date.UTC(2027, 0, 10, 12) / 1000;

const message = (text, ends) => `<li class="cetech-de-product-message"${ends ? ` data-cetech-de-ends="${ends}"` : ''}>${text}</li>`;

function page(messages, variations, form = '') {
	document.body.innerHTML = `<div class="cetech-de-product-messages"><ul>${messages}</ul></div>${form}`;
	if (variations) {
		const box = document.querySelector('.cetech-de-product-messages');
		box.setAttribute('data-cetech-de-product', '12');
		box.setAttribute('data-cetech-de-variations', JSON.stringify(variations));
	}
	eval(source);
}

const shown = () => [...document.querySelectorAll('li')].filter((li) => !li.hidden && !li.closest('ul').hidden).map((li) => li.textContent);
const settle = () => vi.advanceTimersByTimeAsync(0);

beforeEach(() => {
	vi.useFakeTimers({ now: NOW * 1000, toFake: ['setTimeout', 'clearTimeout', 'Date'] });
});

afterEach(() => {
	vi.useRealTimers();
	delete window.jQuery;
	document.body.innerHTML = '';
});

describe('product messages on a page from a cache', () => {
	it('hides a message whose time has passed and keeps the others', () => {
		page(message('Over', NOW - 1) + message('Later', NOW + 60) + message('Always'));
		expect(shown()).toEqual(['Later', 'Always']);
	});

	it('hides a message at the moment it ends while the page is open', async () => {
		page(message('Soon over', NOW + 60));
		expect(shown()).toEqual(['Soon over']);
		await vi.advanceTimersByTimeAsync(60_000);
		expect(shown()).toEqual([]);
		expect(document.querySelector('ul').hidden).toBe(true);
	});
});

describe('product messages of the chosen variation', () => {
	const blockForm = (product = 12) => `<form class="variations_form cart"><input type="hidden" name="product_id" value="${product}"><input type="hidden" name="variation_id" value=""></form>`;

	it('follows the hidden field of the Add to Cart + Options block, and back', async () => {
		page(message('Product'), { 14: message('Large') + message('Over', NOW - 5), 15: '' }, blockForm());
		const field = document.querySelector('[name=variation_id]');
		const seen = [];
		for (const id of ['14', '15', '13', '14', '']) {
			field.setAttribute('value', id);
			await settle();
			seen.push(shown());
		}
		expect(seen).toEqual([['Large'], [], ['Product'], ['Large'], ['Product']]);
	});

	it('does not follow the form of another product', async () => {
		page(message('Product'), { 14: message('Large') }, blockForm(99));
		document.querySelector('[name=variation_id]').setAttribute('value', '14');
		await settle();
		expect(shown()).toEqual(['Product']);
	});

	it('follows the events of the classic form', () => {
		const listeners = {};
		const chain = { on: (event, selector, listener) => ((listeners[event.split('.')[0]] = listener), chain) };
		window.jQuery = () => chain;
		page(message('Product'), { 14: message('Large') }, '<form class="variations_form" data-product_id="12"></form>');
		const form = document.querySelector('form');
		listeners.found_variation.call(form, {}, { variation_id: 14 });
		expect(shown()).toEqual(['Large']);
		listeners.reset_data.call(form);
		expect(shown()).toEqual(['Product']);
	});
});
