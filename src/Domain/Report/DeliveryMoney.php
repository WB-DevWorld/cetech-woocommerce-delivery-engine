<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Report;

/** Delivery money of one or more orders in one currency. Amounts are without tax unless the name says tax. */
final class DeliveryMoney {

	public int $paid_orders = 0;

	public float $charged = 0.0;

	public float $charged_tax = 0.0;

	/** Delivery fees agreed after the order. */
	public float $fees = 0.0;

	public float $fees_tax = 0.0;

	public float $given_back = 0.0;

	public float $given_back_tax = 0.0;

	/** With tax. Not part of the income. */
	public float $not_paid = 0.0;

	/** With tax. Refunds that do not say whether delivery money is in them. Not taken off the income. */
	public float $unclear_refunds = 0.0;

	public function income(): float {
		return $this->charged + $this->fees - $this->given_back;
	}

	public function income_tax(): float {
		return $this->charged_tax + $this->fees_tax - $this->given_back_tax;
	}

	public function add( self $other ): void {
		foreach ( get_object_vars( $other ) as $name => $value ) {
			$this->$name += $value;
		}
	}
}
