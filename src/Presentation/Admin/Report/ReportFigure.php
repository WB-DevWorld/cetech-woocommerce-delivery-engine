<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\Report;

/** One line of the report: what it is, the figure, and in plain words how it is counted. */
final class ReportFigure {

	/**
	 * @param string $shown The figure as people read it, or that it is not known.
	 * @param string $plain The figure for a spreadsheet, or an empty string when it is not known.
	 */
	public function __construct(
		public readonly string $label,
		public readonly string $shown,
		public readonly string $plain,
		public readonly string $counted,
		public readonly bool $main = false
	) {
	}
}
