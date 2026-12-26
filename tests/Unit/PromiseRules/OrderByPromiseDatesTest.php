<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseRules;

use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRequest;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;
use CetechDeliveryEngine\Application\PromiseRules\OrderByPromiseDates;
use CetechDeliveryEngine\Tests\Unit\PromiseDates\FakePromiseDateProvider;
use PHPUnit\Framework\TestCase;

final class OrderByPromiseDatesTest extends TestCase {

	/** @dataProvider cases */
	public function test_a_passed_time_asks_again_from_the_next_day( string $from, bool $passed, array $asked ): void {
		$dates = new FakePromiseDateProvider( PromiseDisplay::window( $from, '2027-01-18', 'Pacific/Auckland', 'test-rule:v1' ) );

		( new OrderByPromiseDates( $dates, static fn (): bool => $passed ) )->promise_for( $this->request() );

		self::assertSame( $asked, array_map( static fn ( PromiseDateRequest $request ): string => $request->at->format( 'Y-m-d H:i T' ), $dates->calls ) );
		self::assertSame( [ 41, 2, 3 ], [ end( $dates->calls )->product_id, $dates->calls[0]->delivery_offer_id, end( $dates->calls )->destination_zone_id ] );
	}

	/** @return array<string, array{string, bool, list<string>}> */
	public static function cases(): array {
		// 20:00 UTC on Friday is 09:00 on Saturday the 16th in Auckland.
		return [
			'today, in time'    => [ '2027-01-16', false, [ '2027-01-15 20:00 UTC' ] ],
			'today, too late'   => [ '2027-01-16', true, [ '2027-01-15 20:00 UTC', '2027-01-17 00:00 NZDT' ] ],
			'later, whatever'   => [ '2027-01-17', true, [ '2027-01-15 20:00 UTC' ] ],
		];
	}

	public function test_no_date_and_a_fault_change_nothing(): void {
		$none = new FakePromiseDateProvider( null );
		self::assertNull( ( new OrderByPromiseDates( $none, static fn (): bool => true ) )->promise_for( $this->request() ) );

		$today = PromiseDisplay::window( '2027-01-15', '2027-01-15', 'UTC', 'test-rule:v1' );
		self::assertSame( $today, ( new OrderByPromiseDates( new FakePromiseDateProvider( $today ), static fn (): bool => throw new \RuntimeException( 'gone' ) ) )->promise_for( $this->request() ) );
	}

	private function request(): PromiseDateRequest {
		return new PromiseDateRequest( 41, 0, PromiseDateRequest::CHOICE_DELIVERY, 2, 3, null, 'in_store', new \DateTimeImmutable( '2027-01-15 20:00 UTC' ) );
	}
}
