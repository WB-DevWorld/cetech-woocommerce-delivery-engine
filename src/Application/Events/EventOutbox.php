<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Events;

use CetechDeliveryEngine\Domain\Events\DomainEvent;

/** Durable, append-only record of domain events. */
interface EventOutbox {

	/**
	 * @param list<string> $source_keys
	 *
	 * @return list<string> The keys that are already recorded.
	 */
	public function recorded( array $source_keys ): array;

	/** True when the event was added, false when its source was already recorded. Throws on a storage failure. */
	public function record( DomainEvent $event ): bool;
}
