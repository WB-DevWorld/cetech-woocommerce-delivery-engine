<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Privacy;

/** Customer details in the plugin's own tables, by order. */
interface DeliveryRecordStore {

	/**
	 * Remove tracking details and notes from the order's shipments, their history and stored API answers.
	 * Safe to repeat. Throws when the database refuses a step.
	 */
	public function erase_order( int $order_id ): void;

	/**
	 * Orders with delivery details that have not been removed yet, that need no more delivery work and
	 * were last changed before the given time.
	 *
	 * @param string $before UTC, `Y-m-d H:i:s`.
	 * @return list<int> In ascending order, all above $after_id.
	 */
	public function finished_orders( string $before, int $after_id, int $limit ): array;
}
