<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

/** A saved version opened for editing or review: its summary and its exact rule content. */
final readonly class PromiseRuleSnapshot {

	public function __construct(
		public PromiseRuleVersionSummary $summary,
		public PromiseRuleDraft $rule
	) {
	}
}
