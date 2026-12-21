<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\PromiseRules;

use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\{PromiseEffectiveAssignment, PromiseSiteBinding};
use CetechDeliveryEngine\Integrations\ServicePromise\PromiseNativeServiceRegistry;

/**
 * Read-only access to the published promise rules, for promised dates. Implementations read the
 * existing promise tables through PromiseVersionReadService; they never write and never need quote
 * adoption. Any storage failure is thrown; the provider turns it into "no promise".
 */
interface PromiseRuleSource {

	/** @return array{binding: PromiseSiteBinding, registry: PromiseNativeServiceRegistry}|null Null when promise rules are not configured for this site. */
	public function configuration(): ?array;

	/**
	 * The exact assignments for several keys at one instant, with their published policies and
	 * calendars when assigned, read in ONE storage session (lead's decision 3).
	 *
	 * @param list<array> $keys
	 * @return list<PromiseEffectiveAssignment> In the order of $keys.
	 */
	public function capture_all( PromiseSiteBinding $binding, array $keys, RuleTime $at ): array;
}
