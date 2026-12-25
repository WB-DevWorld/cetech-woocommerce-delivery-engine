<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseRules;

use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;
use CetechDeliveryEngine\Application\PromiseRules\SameDayArrival;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteRequest;
use CetechDeliveryEngine\Domain\ValueObject\CurrencyCode;
use CetechDeliveryEngine\Tests\Unit\PromiseDates\FakePromiseDateProvider;
use PHPUnit\Framework\TestCase;

final class SameDayArrivalTest extends TestCase {

	/** @dataProvider windows */
	public function test_it_compares_the_last_promised_day_with_the_day_of_the_order( ?string $from, ?string $to, ?bool $expected ): void {
		$promise = null === $from ? null : PromiseDisplay::window( $from, (string) $to, 'Pacific/Auckland', 'test-rule:v1' );
		$dates   = new FakePromiseDateProvider( $promise );
		$request = new RateQuoteRequest( 2, 3, 4, new CurrencyCode( 'GHS' ), 41, 42, fulfilment_availability: 'in_store' );

		// 20:00 UTC on Friday is Saturday the 16th in Auckland.
		self::assertSame( $expected, ( new SameDayArrival( $dates ) )( $request, new \DateTimeImmutable( '2027-01-15 20:00 UTC' ) ) );
		self::assertSame( [ 41, 42, 2, 3, 'in_store', 4 ], [ $dates->calls[0]->product_id, $dates->calls[0]->variation_id, $dates->calls[0]->delivery_offer_id, $dates->calls[0]->destination_zone_id, $dates->calls[0]->fulfilment_availability, $dates->calls[0]->quantity ] );
	}

	/** @return array<string, array{?string, ?string, ?bool}> */
	public static function windows(): array {
		return [
			'today'             => [ '2027-01-16', '2027-01-16', true ],
			'tomorrow'          => [ '2027-01-17', '2027-01-17', false ],
			'today or tomorrow' => [ '2027-01-16', '2027-01-17', false ],
			'no promised date'  => [ null, null, null ],
		];
	}

	public function test_a_fault_closes_nothing(): void {
		self::assertNull( ( new SameDayArrival( new FakePromiseDateProvider( null, true ) ) )( new RateQuoteRequest( 2, 3, 1, new CurrencyCode( 'GHS' ) ), new \DateTimeImmutable() ) );
	}
}
