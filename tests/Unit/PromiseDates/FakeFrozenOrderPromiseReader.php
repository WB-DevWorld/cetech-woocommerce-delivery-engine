<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseDates;

use CetechDeliveryEngine\Application\PromiseDates\FrozenOrderPromiseReader;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;

/**
 * Returns a fixed frozen map for every order and records which orders were read.
 */
final class FakeFrozenOrderPromiseReader implements FrozenOrderPromiseReader {

	/** @var list<int> */
	public array $orders = [];

	/**
	 * @param array<string, PromiseDisplay> $frozen
	 */
	public function __construct( private array $frozen ) {
	}

	public function for_order( int $order_id ): array {
		$this->orders[] = $order_id;

		return $this->frozen;
	}
}
