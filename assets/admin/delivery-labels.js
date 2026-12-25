(function () {
	'use strict';

	var paper = document.querySelector('select[data-cookie]');
	var print = document.querySelector('[data-print]');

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
