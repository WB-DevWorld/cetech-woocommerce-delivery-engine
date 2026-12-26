<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\PromiseRules;

use CetechDeliveryEngine\Application\PromiseDates\PromiseDateProvider;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRequest;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;

/**
 * No promise names today once the "Order before" time of the Delivery Charge has passed.
 *
 * Staff set that time on the charge and the cut-off in the date rules. When only the charge knows
 * it, an order placed later counts as one placed at the start of the next day.
 */
final class OrderByPromiseDates implements PromiseDateProvider {

	private \Closure $passed;

	/** @param callable(PromiseDateRequest): bool $passed Whether the "Order before" time closes the option at the time of the request. */
	public function __construct( private PromiseDateProvider $dates, callable $passed ) {
		$this->passed = \Closure::fromCallable( $passed );
	}

	public function promise_for( PromiseDateRequest $request ): ?PromiseDisplay {
		$promise = $this->dates->promise_for( $request );

		try {
			$local = null === $promise ? null : $request->at->setTimezone( new \DateTimeZone( $promise->timezone ) );

			if ( null === $local || $promise->from_date !== $local->format( 'Y-m-d' ) || ! ( $this->passed )( $request ) ) {
				return $promise;
			}
		} catch ( \Throwable ) {
			return $promise;
		}

		return $this->dates->promise_for( new PromiseDateRequest( ...array_merge( get_object_vars( $request ), [ 'at' => $local->modify( 'tomorrow' ) ] ) ) );
	}
}
