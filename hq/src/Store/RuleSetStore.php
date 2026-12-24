<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Store;

use CetechDeliveryHq\Rules\RuleSet;

interface RuleSetStore {

	/** The last published set, or null when none has been published. */
	public function current(): ?RuleSet;
}
