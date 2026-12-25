(function () {
	'use strict';

	var paper = document.querySelector('select[data-cookie]');
	var print = document.querySelector('[data-print]');

	// Make the text of a full label smaller first, and warn when that is not enough.
	document.querySelectorAll('.label').forEach(function (label) {
		var more = label.querySelector('.more');
		var full = function () {
			return more.scrollHeight > more.clientHeight + 1;
		};
		['is-long', 'is-very-long'].forEach(function (size) {
			if (full()) {
				label.classList.add(size);
			}
		});
		if (full()) {
			document.querySelector('[data-cut]').hidden = false;
		}
	});

	if (paper) {
		paper.form.addEventListener('submit', function () {
			document.cookie = paper.dataset.cookie + '=' + encodeURIComponent(paper.value) + ';path=/;max-age=31536000;samesite=lax' + (location.protocol === 'https:' ? ';secure' : '');
		});
		// Printing must match what the form says, so a change is applied at once.
		paper.form.addEventListener('change', function () {
			if (paper.form.reportValidity()) {
				paper.form.requestSubmit();
			}
		});
	}

	if (print) {
		print.addEventListener('click', function () {
			window.print();
		});
	}
})();
