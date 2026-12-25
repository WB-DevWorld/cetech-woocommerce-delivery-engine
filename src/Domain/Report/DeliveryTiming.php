<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Report;

/** How a delivery stands against the last day promised when the order was placed. */
enum DeliveryTiming: string {

	case OnTime     = 'on_time';
	case Late       = 'late';
	/** The promised day is over and the goods are not delivered. This is late too. */
	case Overdue    = 'overdue';
	case NotDue     = 'not_due';
	case NoDay      = 'no_day';
	/** Delivered, but by a version that did not store when. */
	case DayUnknown = 'day_unknown';
	case Cancelled  = 'cancelled';

	public static function of( bool $delivered, bool $cancelled, ?string $promised_day, ?string $delivered_day, string $today ): self {
		return match ( true ) {
			$cancelled             => self::Cancelled,
			null === $promised_day => self::NoDay,
			! $delivered           => $promised_day < $today ? self::Overdue : self::NotDue,
			null === $delivered_day => self::DayUnknown,
			default                => $delivered_day > $promised_day ? self::Late : self::OnTime,
		};
	}

	public function is_late(): bool {
		return self::Late === $this || self::Overdue === $this;
	}
}
