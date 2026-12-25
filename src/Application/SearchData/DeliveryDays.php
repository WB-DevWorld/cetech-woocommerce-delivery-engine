<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\SearchData;

/**
 * The days of a Delivery Option, split in the two parts that search engines ask for: getting the
 * parcel ready, and bringing it. Together they are the days the product page shows.
 */
final class DeliveryDays {

	private const UNITS = [ 'business_days', 'days' ];

	public function __construct(
		public readonly int $ready_min,
		public readonly int $ready_max,
		public readonly int $travel_min,
		public readonly int $travel_max
	) {
	}

	/**
	 * @param array<string, mixed> $offer Delivery Option row.
	 *
	 * @return self|null Null when the row holds no usable number of days.
	 */
	public static function from_offer( array $offer ): ?self {
		if ( ! in_array( (string) ( $offer['duration_unit'] ?? 'business_days' ), self::UNITS, true ) ) {
			return null;
		}

		$min = [];
		$max = [];

		foreach ( [ 'default_processing', 'default_transit', 'default_final_mile' ] as $part ) {
			$min[] = max( 0, (int) ( $offer[ $part . '_min' ] ?? 0 ) );
			$max[] = max( 0, (int) ( $offer[ $part . '_max' ] ?? 0 ) );
		}

		// One total only is shown as an exact number of days, so it is both ends here too.
		if ( 0 === array_sum( $min ) ) {
			$min = $max;
		} elseif ( 0 === array_sum( $max ) ) {
			$max = $min;
		}

		$days = new self( $min[0], $max[0], $min[1] + $min[2], $max[1] + $max[2] );

		return $days->ready_max + $days->travel_max > 0 && $days->ready_min <= $days->ready_max && $days->travel_min <= $days->travel_max ? $days : null;
	}

	/** An order that misses today's order-by time can be placed tomorrow. */
	public function or_a_day_later(): self {
		return new self( $this->ready_min, $this->ready_max + 1, $this->travel_min, $this->travel_max );
	}

	public function widened_by( self $other ): self {
		return new self(
			min( $this->ready_min, $other->ready_min ),
			max( $this->ready_max, $other->ready_max ),
			min( $this->travel_min, $other->travel_min ),
			max( $this->travel_max, $other->travel_max )
		);
	}
}
