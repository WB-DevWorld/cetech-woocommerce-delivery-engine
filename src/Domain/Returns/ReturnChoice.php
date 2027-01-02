<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Returns;

/** One entry of the shop's list of reasons, or of its list of ways goods come back. */
final class ReturnChoice {

	/**
	 * @param string $key            What a return stores. Never changes, and is never used again for another entry.
	 * @param string $kind           The ReturnReason or ReturnMethod it works like. For one of the plugin's own entries the same as the key.
	 * @param string $words          The shop's name for it, or '' for the plugin's own.
	 * @param string $customer_words A way back: what the customer reads while the shop waits for the goods. A reason: the words the customer chooses. '' for the plugin's own; a reason of the shop's own is then for staff only.
	 * @param bool   $offered        Whether staff can choose it for a new return.
	 */
	public function __construct(
		public readonly string $key,
		public readonly string $kind,
		public readonly string $words = '',
		public readonly string $customer_words = '',
		public readonly bool $offered = true
	) {
	}

	public function is_own(): bool {
		return $this->key !== $this->kind;
	}
}
