<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseDates;

use CetechDeliveryEngine\Application\PromiseDates\PromiseDateProvider;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRequest;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;

/**
 * Returns one window for every request it is asked and records each call.
 */
final class FakePromiseDateProvider implements PromiseDateProvider {

	/** @var list<PromiseDateRequest> */
	public array $calls = [];

	public function __construct( private ?PromiseDisplay $promise, private bool $throws = false ) {
	}

	public function promise_for( PromiseDateRequest $request ): ?PromiseDisplay {
		$this->calls[] = $request;
		if ( $this->throws ) {
			throw new \RuntimeException( 'PRIVATE-RULE-STORE-DETAIL' );
		}

		return $this->promise;
	}
}
