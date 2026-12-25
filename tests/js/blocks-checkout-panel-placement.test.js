/**
 * @vitest-environment jsdom
 *
 * WooCommerce prints the checkout order summary twice and hides one copy. The address panel must be
 * in the copy the shopper can see, or a delivery order cannot be completed.
 */
import { afterEach, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const scriptSource = readFileSync(resolve(root, 'assets/frontend/blocks-checkout.js'), 'utf8');
const SUMMARY = 'wp-block-woocommerce-checkout-order-summary-block';

function checkout(extra = {}) {
	window.cetechDeBlocks = { namespace: 'cetech-delivery-engine', i18n: {} };
	const cart = { items: [], extensions: { 'cetech-delivery-engine': { notices: [], incomplete_delivery: 1, can_apply_checkout_address: true, ...extra } } };
	window.wp = { data: { select: () => ({ getCartData: () => cart }), subscribe: () => {} }, plugins: { registerPlugin: () => {} } };
	document.body.className = 'woocommerce-checkout';
	document.body.innerHTML = '<div class="wc-block-checkout">' +
		'<div id="inline-parent"><div id="inline" class="' + SUMMARY + '"></div></div>' +
		'<div id="sidebar" class="' + SUMMARY + '"></div></div>';
	delete window.CetechDeBlocksCheckout;
	eval(scriptSource);
	return window.CetechDeBlocksCheckout;
}

const panelHost = () => document.querySelector('.cetech-de-blocks-apply-checkout-address').closest('.' + SUMMARY).id;

afterEach(() => {
	document.body.innerHTML = '';
	document.body.className = '';
	delete window.wp;
	delete window.cetechDeBlocks;
});

it('uses the first summary when it is visible', () => {
	checkout().renderDomUi();
	expect(panelHost()).toBe('inline');
});

it('skips a hidden summary, and one inside a hidden parent', () => {
	const script = checkout();
	document.getElementById('inline-parent').style.display = 'none';
	script.renderDomUi();
	expect(panelHost()).toBe('sidebar');
});

it('moves the panel when its summary becomes hidden', () => {
	const script = checkout();
	script.renderDomUi();
	document.getElementById('inline').style.display = 'none';
	script.renderDomUi();
	expect(panelHost()).toBe('sidebar');
	expect(document.querySelectorAll('#cetech-de-blocks-dom-ui')).toHaveLength(1);
});

it('says why the checkout address was not used', () => {
	const row = { key: 'a', name: 'Kettle', reason: 'This item is going to a different destination.' };
	const result = { action: 'apply_checkout_address', updated: [], failed: [], skipped: [], unchanged: [row] };
	checkout({ mutation_result: result }).renderDomUi();
	expect(document.querySelector('[role="alert"]').textContent).toBe('Kettle — ' + row.reason);

	checkout({ mutation_result: { ...result, updated: [{ key: 'b' }] } }).renderDomUi();
	expect(document.querySelector('[role="alert"]')).toBeNull();
});

it('hides the false "removed" notice only while delivery details are being saved', async () => {
	const script = checkout();
	const line = { extensions: { 'cetech-delivery-engine': { cart_item_key: 'a' } } };
	let finish;
	window.wc = { blocksCheckout: { extensionCartUpdate: () => new Promise((resolve) => { finish = resolve; }) } };

	expect(script.showRemovedNotice(true, line)).toBe(true);
	const saving = script.submitCommand({ action: 'apply_checkout_address' });
	expect(script.showRemovedNotice(true, line)).toBe(false);
	expect(script.showRemovedNotice(true, { extensions: {} })).toBe(true);
	finish();
	await saving;
	expect(script.showRemovedNotice(true, line)).toBe(true);
	delete window.wc;
});

it('hides the false "removed" notice while the address is typed in the checkout block', () => {
	const script = checkout();
	document.body.insertAdjacentHTML('beforeend', '<div class="wp-block-woocommerce-checkout"></div>');
	expect(script.showRemovedNotice(true, { extensions: { 'cetech-delivery-engine': { cart_item_key: 'a' } } })).toBe(false);
	expect(script.showRemovedNotice(true, { extensions: {} })).toBe(true);
});
