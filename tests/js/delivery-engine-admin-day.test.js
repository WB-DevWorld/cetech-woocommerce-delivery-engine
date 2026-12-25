/**
 * @vitest-environment jsdom
 */
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const scriptSource = readFileSync(resolve(root, 'assets/admin/delivery-engine-admin.js'), 'utf8');

const all = () => document.querySelector('[data-cetech-de-tick-group]');
const boxes = () => Array.from(document.querySelectorAll('[data-cetech-de-tick]'));
const print = () => document.querySelector('[data-cetech-de-print-day]').click();

describe("Today's deliveries", () => {
	beforeAll(() => {
		// eslint-disable-next-line no-new-func
		new Function(scriptSource)();
	});

	beforeEach(() => {
		window.print = vi.fn();
		document.body.innerHTML = `
			<div class="cetech-de-day">
				<button type="button" data-cetech-de-print-day>Print list</button>
				<form data-cetech-de-labels><input type="hidden" name="shipments" value="7,8" /></form>
				<table>
					<thead><tr><td><input type="checkbox" data-cetech-de-tick-group /></td></tr></thead>
					<tbody>
						<tr><td><input type="checkbox" data-cetech-de-tick value="7" /></td></tr>
						<tr><td><input type="checkbox" data-cetech-de-tick value="8" /></td></tr>
					</tbody>
				</table>
			</div>`;
	});

	it('ticks a whole group, and the group box follows its rows', () => {
		all().click();
		expect(boxes().map((box) => box.checked)).toEqual([true, true]);
		boxes()[0].click();
		expect(all().checked).toBe(false);
		boxes()[0].click();
		expect(all().checked).toBe(true);
	});

	it('prints everything when nothing is ticked, and only the ticked rows otherwise', () => {
		const page = document.querySelector('.cetech-de-day');
		boxes()[1].click();
		print();
		expect(page.classList.contains('is-printing-ticked')).toBe(true);
		expect(boxes().map((box) => box.closest('tr').classList.contains('is-ticked'))).toEqual([false, true]);
		boxes()[1].click();
		print();
		expect(page.classList.contains('is-printing-ticked')).toBe(false);
		expect(window.print).toHaveBeenCalledTimes(2);
	});

	it('asks for labels of the ticked deliveries, or of all of them', () => {
		const form = document.querySelector('[data-cetech-de-labels]');
		const asked = () => {
			form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
			return form.elements.shipments.value;
		};
		boxes()[1].click();
		expect(asked()).toBe('8');
		boxes()[1].click();
		expect(asked()).toBe('7,8');
	});
});
