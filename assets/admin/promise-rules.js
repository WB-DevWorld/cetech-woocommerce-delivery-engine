/**
 * Delivery promises: guided rule screen (lane L2b). Progressive enhancement only: without this
 * script the "Add another ..." buttons submit the form and the server adds the row.
 *
 * - Adds an empty closure or lead-time row in place, with unique ids and matching labels.
 * - Moves focus to the error summary after a refused save, so keyboard and screen-reader users
 *   hear the problems first.
 */
(function (window, document) {
	'use strict';

	var ROW_SELECTOR = '[data-promise-rules-row]';

	function lastNumber(text) {
		var match = String(text).match(/(\d+)(?!.*\d)/);
		return match ? parseInt(match[1], 10) : null;
	}

	function renumber(value, index) {
		return String(value).replace(/-(\d+)(-help|-error)?$/, function (whole, number, suffix) {
			return '-' + index + (suffix || '');
		});
	}

	function clearField(field) {
		if (field.tagName === 'SELECT') {
			var any = field.querySelector('option[value="any"]');
			field.value = any ? 'any' : (field.options.length ? field.options[0].value : '');
			return;
		}
		if (field.type === 'checkbox' || field.type === 'radio') {
			field.checked = false;
			return;
		}
		field.value = '';
	}

	function addRow(container) {
		if (!container) {
			return null;
		}
		var rows = container.querySelectorAll(ROW_SELECTOR);
		var max = parseInt(container.getAttribute('data-max') || '0', 10);
		if (!rows.length || (max > 0 && rows.length >= max)) {
			return null;
		}
		var index = rows.length;
		var row = rows[rows.length - 1].cloneNode(true);

		Array.prototype.forEach.call(row.querySelectorAll('.cetech-de-promise-rules-error'), function (node) {
			node.parentNode.removeChild(node);
		});
		Array.prototype.forEach.call(row.querySelectorAll('.has-error'), function (node) {
			node.classList.remove('has-error');
		});
		Array.prototype.forEach.call(row.querySelectorAll('[id]'), function (node) {
			node.id = renumber(node.id, index);
		});
		Array.prototype.forEach.call(row.querySelectorAll('label[for]'), function (label) {
			label.setAttribute('for', renumber(label.getAttribute('for'), index));
		});
		Array.prototype.forEach.call(row.querySelectorAll('input, select, textarea'), function (field) {
			field.removeAttribute('aria-invalid');
			var described = (field.getAttribute('aria-describedby') || '').split(/\s+/).filter(function (id) {
				return id && !/-error$/.test(id);
			}).map(function (id) {
				return /^promise-rules-(closure|lead)-/.test(id) ? renumber(id, index) : id;
			});
			if (described.length) {
				field.setAttribute('aria-describedby', described.join(' '));
			} else {
				field.removeAttribute('aria-describedby');
			}
			clearField(field);
		});
		var legend = row.querySelector('legend');
		if (legend && lastNumber(legend.textContent) !== null) {
			legend.textContent = legend.textContent.replace(/(\d+)(?!.*\d)/, String(index + 1));
		}

		container.appendChild(row);
		var first = row.querySelector('input, select');
		if (first && typeof first.focus === 'function') {
			first.focus();
		}
		return row;
	}

	function init(root) {
		var scope = root || document;
		Array.prototype.forEach.call(scope.querySelectorAll('[data-promise-rules-add]'), function (button) {
			if (button.getAttribute('data-promise-rules-bound') === '1') {
				return;
			}
			button.setAttribute('data-promise-rules-bound', '1');
			button.addEventListener('click', function (event) {
				var group = button.getAttribute('data-promise-rules-add');
				var container = scope.querySelector('[data-promise-rules-rows="' + group + '"]');
				if (addRow(container)) {
					event.preventDefault();
				}
			});
		});
		var summary = scope.querySelector('#promise-rules-error-summary');
		if (summary && typeof summary.focus === 'function') {
			summary.focus();
		}
	}

	window.CetechDePromiseRules = { addRow: addRow, init: init };

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () {
			init(document);
		});
	} else {
		init(document);
	}
}(window, document));
