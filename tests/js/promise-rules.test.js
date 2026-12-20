import { afterEach, describe, expect, it } from 'vitest';
import { JSDOM } from 'jsdom';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const source = readFileSync(resolve(root, 'assets/admin/promise-rules.js'), 'utf8');
let dom;

function closureRow(index, values = {}, error = false) {
	const id = (part) => `promise-rules-closure-${part}-${index}`;
	const invalid = error ? ` aria-invalid="true" aria-describedby="${id('first')}-error"` : '';
	return `<fieldset class="cetech-de-promise-rules-row" data-promise-rules-row="closure"><legend>Closure ${index + 1}</legend>
		<div class="cetech-de-promise-rules-field${error ? ' has-error' : ''}"><label for="${id('first')}">First closed day</label>
		${error ? `<p class="cetech-de-promise-rules-error" id="${id('first')}-error"><strong>Error:</strong> Enter a real date.</p>` : ''}
		<input type="date" id="${id('first')}" name="closure_first[]" value="${values.first || ''}"${invalid} /></div>
		<div class="cetech-de-promise-rules-field"><label for="${id('last')}">Last closed day (optional)</label><input type="date" id="${id('last')}" name="closure_last[]" value="${values.last || ''}" /></div>
		<div class="cetech-de-promise-rules-field"><label for="${id('note')}">Note for staff (optional)</label><input type="text" id="${id('note')}" name="closure_note[]" value="${values.note || ''}" /></div>
	</fieldset>`;
}

function leadRow(index) {
	const id = (part) => `promise-rules-lead-${part}-${index}`;
	return `<fieldset class="cetech-de-promise-rules-row" data-promise-rules-row="lead_time"><legend>Lead time ${index + 1}</legend>
		<div class="cetech-de-promise-rules-field"><label for="${id('area')}">Delivery Area</label><select id="${id('area')}" name="lead_area[]"><option value="any">Any Delivery Area</option><option value="21" selected>Area North</option></select></div>
		<div class="cetech-de-promise-rules-field"><label for="${id('min')}">Minimum days</label><input type="number" id="${id('min')}" name="lead_min[]" value="2" aria-describedby="promise-rules-lead-help" /></div>
	</fieldset>`;
}

function load(body) {
	dom = new JSDOM(`<!doctype html><html><body>${body}</body></html>`, { url: 'https://shop.example.invalid/wp-admin/admin.php?page=cetech-de-promises', runScripts: 'outside-only' });
	// Native submission is the no-script fallback; it is not part of what these tests exercise.
	dom.window.HTMLFormElement.prototype.requestSubmit = function () {};
	dom.window.eval(source);
	// The admin footer script runs while the page is still loading, so it initialises on DOMContentLoaded.
	dom.window.document.dispatchEvent(new dom.window.Event('DOMContentLoaded'));
	return dom.window;
}

function page(closures, max = 60, extra = '') {
	return `${extra}<form id="cetech-de-promise-rules-form">
		<div id="promise-rules-closures" data-promise-rules-rows="closure" data-max="${max}">${closures}</div>
		<button type="submit" name="rules_step" value="add_closure" data-promise-rules-add="closure">Add another closure</button>
		<div id="promise-rules-lead-times" data-promise-rules-rows="lead_time" data-max="60">${leadRow(0)}</div>
		<button type="submit" name="rules_step" value="add_lead_time" data-promise-rules-add="lead_time">Add another lead time</button>
	</form>`;
}

afterEach(() => {
	dom?.window.close();
});

describe('Promise rules screen enhancement', () => {
	it('adds an empty closure row with unique ids, matching labels and no copied error', () => {
		const window = load(page(closureRow(0, { first: '2026-12-25', note: 'Test closure' }, true)));
		const button = window.document.querySelector('[data-promise-rules-add="closure"]');
		const click = new window.MouseEvent('click', { bubbles: true, cancelable: true });
		button.dispatchEvent(click);

		expect(click.defaultPrevented).toBe(true);
		const rows = window.document.querySelectorAll('[data-promise-rules-row="closure"]');
		expect(rows).toHaveLength(2);
		const added = rows[1];
		expect(added.querySelector('legend').textContent).toBe('Closure 2');
		expect(added.querySelector('#promise-rules-closure-first-1')).not.toBeNull();
		expect(added.querySelector('label[for="promise-rules-closure-first-1"]')).not.toBeNull();
		expect(added.querySelector('label[for="promise-rules-closure-note-1"]')).not.toBeNull();
		added.querySelectorAll('input').forEach((input) => expect(input.value).toBe(''));
		expect(added.querySelector('.cetech-de-promise-rules-error')).toBeNull();
		expect(added.querySelector('.has-error')).toBeNull();
		expect(added.querySelector('[aria-invalid]')).toBeNull();
		expect(added.querySelector('#promise-rules-closure-first-1').hasAttribute('aria-describedby')).toBe(false);
		expect(window.document.activeElement).toBe(added.querySelector('#promise-rules-closure-first-1'));

		const ids = [...window.document.querySelectorAll('[id]')].map((node) => node.id);
		expect(new Set(ids).size).toBe(ids.length);
		expect(rows[0].querySelector('#promise-rules-closure-first-0').value).toBe('2026-12-25');
	});

	it('resets a cloned lead-time row to "any" and keeps its shared help reference', () => {
		const window = load(page(closureRow(0)));
		window.document.querySelector('[data-promise-rules-add="lead_time"]').click();
		const added = window.document.querySelectorAll('[data-promise-rules-row="lead_time"]')[1];
		expect(added.querySelector('select').id).toBe('promise-rules-lead-area-1');
		expect(added.querySelector('select').value).toBe('any');
		expect(added.querySelector('input').value).toBe('');
		expect(added.querySelector('input').getAttribute('aria-describedby')).toBe('promise-rules-lead-help');
		expect(added.querySelector('legend').textContent).toBe('Lead time 2');
	});

	it('lets the server add the row when the limit is reached', () => {
		const window = load(page(closureRow(0), 1));
		let submitted = false;
		window.document.querySelector('form').addEventListener('submit', (event) => { submitted = true; event.preventDefault(); });
		const click = new window.MouseEvent('click', { bubbles: true, cancelable: true });
		window.document.querySelector('[data-promise-rules-add="closure"]').dispatchEvent(click);
		expect(click.defaultPrevented).toBe(false);
		expect(submitted).toBe(true);
		expect(window.document.querySelectorAll('[data-promise-rules-row="closure"]')).toHaveLength(1);
	});

	it('moves focus to the error summary after a refused save', () => {
		const window = load(page(closureRow(0), 60, '<div id="promise-rules-error-summary" tabindex="-1"><h2>There is 1 problem to fix</h2></div>'));
		expect(window.document.activeElement.id).toBe('promise-rules-error-summary');
	});

	it('binds each button once when initialised again', () => {
		const window = load(page(closureRow(0)));
		window.CetechDePromiseRules.init(window.document);
		window.document.querySelector('[data-promise-rules-add="closure"]').click();
		expect(window.document.querySelectorAll('[data-promise-rules-row="closure"]')).toHaveLength(2);
	});
});
