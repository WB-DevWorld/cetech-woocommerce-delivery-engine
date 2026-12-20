<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\PromiseRules;

use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesCatalog;

/** Fixed catalog for screen tests. The labels are fixture names, not business data. */
final class InMemoryPromiseRulesCatalog implements PromiseRulesCatalog {

	/**
	 * @param array<int, string>    $options
	 * @param array<int, string>    $areas
	 * @param array<string, string> $profiles
	 */
	public function __construct(
		private array $options = [ 4 => 'Standard Delivery', 9 => 'Express Delivery' ],
		private array $areas = [ 21 => 'Area North', 22 => 'Area South' ],
		private array $profiles = [ 'in_store' => 'In store', 'in_warehouse' => 'In warehouse' ]
	) {
	}

	public function delivery_options(): array {
		return $this->options;
	}

	public function delivery_areas(): array {
		return $this->areas;
	}

	public function fulfilment_profiles(): array {
		return $this->profiles;
	}
}
