<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\PromiseRules;

use CetechDeliveryEngine\Application\PromiseDates\PromiseDateProvider;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRequest;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteRequest;

/**
 * Whether an order placed at a moment arrives on that same day, by the shop's promise rules.
 *
 * It answers for the charges with "Only when it arrives the same day", so "Same day" is not sold on
 * a Sunday or a holiday with the date of the next delivery day.
 */
final class SameDayArrival {

	public function __construct( private PromiseDateProvider $dates ) {
	}

	/** @return bool|null Null when there is no promised date: the shop shows none, so nothing contradicts the option. */
	public function __invoke( RateQuoteRequest $request, \DateTimeImmutable $at ): ?bool {
		try {
			$promise = $this->dates->promise_for(
				new PromiseDateRequest(
					$request->product_id ?? 1,
					$request->variation_id ?? 0,
					PromiseDateRequest::CHOICE_DELIVERY,
					$request->delivery_offer_id,
					$request->destination_zone_id,
					$request->logistics_profile_id,
					'' === $request->fulfilment_availability ? null : $request->fulfilment_availability,
					$at,
					$request->quantity
				)
			);

			return null === $promise ? null : $promise->to_date === $at->setTimezone( new \DateTimeZone( $promise->timezone ) )->format( 'Y-m-d' );
		} catch ( \Throwable ) {
			return null;
		}
	}
}
