<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

/** The existing choices a guided promise rule can refer to. Read-only; staff labels only. */
interface PromiseRulesCatalog {

	/** @return array<int, string> Active delivery (not pickup) Delivery Options: id => label. */
	public function delivery_options(): array;

	/** @return array<int, string> Active Delivery Areas: id => label. */
	public function delivery_areas(): array;

	/** @return array<string, string> Fulfilment profiles: code => label, for example in store or in warehouse. */
	public function fulfilment_profiles(): array;
}
