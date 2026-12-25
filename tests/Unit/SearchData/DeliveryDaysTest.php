<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\SearchData;

use CetechDeliveryEngine\Application\SearchData\DeliveryDays;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeliveryDaysTest extends TestCase {

	/** @param array<string, mixed> $offer @param list<int>|null $expected */
	#[DataProvider( 'offers' )]
	public function test_days_add_up_to_what_the_page_shows( array $offer, ?array $expected ): void {
		$days = DeliveryDays::from_offer( $offer );

		self::assertSame( $expected, null === $days ? null : [ $days->ready_min, $days->ready_max, $days->travel_min, $days->travel_max ] );
	}

	/** @return iterable<string, array{array<string, mixed>, list<int>|null}> */
	public static function offers(): iterable {
		$row = static fn ( ?int $ready_min, ?int $ready_max, ?int $transit_min, ?int $transit_max, ?int $last_min = null, ?int $last_max = null, string $unit = 'days' ): array => [
			'default_processing_min' => $ready_min,
			'default_processing_max' => $ready_max,
			'default_transit_min'    => $transit_min,
			'default_transit_max'    => $transit_max,
			'default_final_mile_min' => $last_min,
			'default_final_mile_max' => $last_max,
			'duration_unit'          => $unit,
		];

		yield 'transit and last part are one trip' => [ $row( 0, 1, 1, 3, 1, 2 ), [ 0, 1, 2, 5 ] ];
		yield 'only the longest time is set, shown as an exact number' => [ $row( null, 1, null, 3 ), [ 1, 1, 3, 3 ] ];
		yield 'only the shortest time is set' => [ $row( null, null, 2, null ), [ 0, 0, 2, 2 ] ];
		yield 'nothing set' => [ $row( null, null, null, null ), null ];
		yield 'a part that ends before it starts' => [ $row( 3, 1, 1, 9 ), null ];
		yield 'a unit that is not days' => [ $row( 0, 1, 1, 3, unit: 'hours' ), null ];
	}
}
