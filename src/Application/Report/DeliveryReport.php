<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Report;

use CetechDeliveryEngine\Domain\Report\DeliveryMoney;
use CetechDeliveryEngine\Domain\Report\DeliveryTiming;
use CetechDeliveryEngine\Domain\Report\ReportPeriod;

/** The figures of one period. Everything is about the orders placed in it. */
final class DeliveryReport {

	/** @var list<DeliveryReportLine> Orders that count. */
	public array $lines = [];

	public int $waiting_for_payment = 0;

	public int $payment_failed = 0;

	public int $cancelled_orders = 0;

	public int $with_delivery = 0;

	public int $with_pickup = 0;

	/** Orders that hold neither a delivery nor a pickup choice: older than this plugin, or for services. */
	public int $with_neither = 0;

	/** Orders with a delivery and no delivery shipment, so nothing is known about when. */
	public int $without_shipment = 0;

	public int $fee_not_agreed = 0;

	/** @var array<string, int> By DeliveryTiming value. */
	public array $timing = [];

	/** Deliveries that left the shop at least once. */
	public int $sent = 0;

	public int $failed = 0;

	public int $failed_then_delivered = 0;

	/** @var array<string, DeliveryMoney> By currency code. */
	public array $money = [];

	/** @var list<int> Orders with a delivery that is past its promised day and not delivered. */
	public array $overdue_orders = [];

	/** @var list<int> Orders behind $without_shipment. */
	public array $orders_without_shipment = [];

	/** @var list<int> Orders behind $fee_not_agreed. */
	public array $orders_without_fee = [];

	/** @param bool $too_many More orders than the report reads. No figure is filled in then. */
	public function __construct( public readonly ReportPeriod $period, public readonly bool $too_many = false ) {
		$this->timing = array_fill_keys( array_map( static fn ( DeliveryTiming $timing ): string => $timing->value, DeliveryTiming::cases() ), 0 );
	}

	public function orders(): int {
		return count( $this->lines );
	}

	/** Whether any order was placed, also one that does not count. */
	public function has_orders(): bool {
		return $this->orders() + $this->waiting_for_payment + $this->payment_failed + $this->cancelled_orders > 0;
	}

	public function timing( DeliveryTiming $timing ): int {
		return $this->timing[ $timing->value ];
	}

	public function late(): int {
		return $this->timing( DeliveryTiming::Late ) + $this->timing( DeliveryTiming::Overdue );
	}

	/** Deliveries that can be called on time or late by now. */
	public function judged(): int {
		return $this->late() + $this->timing( DeliveryTiming::OnTime );
	}
}
