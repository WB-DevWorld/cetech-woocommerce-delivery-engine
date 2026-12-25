/**
 * @vitest-environment jsdom
 */
import { expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');

it('sends the unsaved choices of the step along with an inline create form, once', () => {
	document.body.innerHTML = `
		<form id="cetech-de-wizard-defaults">
			<input type="hidden" name="cetech_de_action" value="save_step">
			<input type="hidden" name="defaults_form" value="1">
			<input type="checkbox" name="available_methods[]" value="delivery" checked>
			<input type="checkbox" name="available_methods[]" value="store_pickup">
			<input type="checkbox" name="delivery_option_ids[]" value="10" checked>
			<input type="checkbox" name="delivery_option_ids[]" value="11" checked>
			<input type="text" name="estimated_delivery" value="1–3 business days">
		</form>
		<details class="cetech-de-inline-create"><form id="create">
			<input type="hidden" name="cetech_de_action" value="create_pickup">
			<input type="text" name="pickup_name" value="Shop">
		</form></details>`;
	window.eval(readFileSync(resolve(root, 'assets/admin/delivery-engine-admin.js'), 'utf8'));
	const create = document.getElementById('create');
	const submit = () => create.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
	submit();
	submit();

	const data = new FormData(create);
	expect(data.getAll('cetech_de_action')).toEqual(['create_pickup']);
	expect(data.getAll('defaults_form')).toEqual(['1']);
	expect(data.getAll('available_methods[]')).toEqual(['delivery']);
	expect(data.getAll('delivery_option_ids[]')).toEqual(['10', '11']);
	expect(data.get('estimated_delivery')).toBe('1–3 business days');
	expect(data.get('pickup_name')).toBe('Shop');
});
