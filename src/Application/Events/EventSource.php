<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Events;

use CetechDeliveryEngine\Domain\Events\DomainEvent;

/**
 * An existing append-only log that events are read from.
 *
 * The writers of these logs are untouched: events are derived afterwards, so nothing here can slow
 * down or break a shipment change, a settings change or checkout.
 */
interface EventSource {

	/** Stable name, used in the cursor and in source keys. */
	public function name(): string;

	/** The newest row id, 0 when the log is empty. */
	public function latest_id(): int;

	/**
	 * Rows after `$after_id` in id order.
	 *
	 * @return list<array<string, mixed>> Each row has at least `id` and `created_at` (UTC).
	 */
	public function rows_after( int $after_id, int $limit ): array;

	/** The event a row stands for, or null when the row is not public. */
	public function event( array $row ): ?DomainEvent;
}
