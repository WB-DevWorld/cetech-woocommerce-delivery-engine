<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\ProductMessage;

/**
 * How long a customer waits: a number of days or weeks, or the day from which the product is available.
 *
 * It is information only. Delivery estimates and promised dates are worked out without it.
 */
final readonly class ProductMessageWait {

	public const DAYS  = 'days';
	public const WEEKS = 'weeks';

	private const MAX = 730;

	private function __construct(
		public int $min,
		public int $max,
		public string $unit,
		public ?string $available_from
	) {
	}

	public static function between( int $min, int $max, string $unit ): self {
		if ( $min < 1 || $max < $min || $max > self::MAX || ! in_array( $unit, [ self::DAYS, self::WEEKS ], true ) ) {
			throw new \InvalidArgumentException( 'Invalid waiting time.' );
		}

		return new self( $min, $max, $unit, null );
	}

	/** @param string $day A day of the shop's calendar, as 2027-01-15. */
	public static function available_from( string $day ): self {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day );
		if ( false === $date || $day !== $date->format( 'Y-m-d' ) ) {
			throw new \InvalidArgumentException( 'Invalid day.' );
		}

		return new self( 0, 0, '', $day );
	}

	/** @return array<string, int|string> */
	public function to_array(): array {
		return null !== $this->available_from
			? [ 'available_from' => $this->available_from ]
			: [ 'min' => $this->min, 'max' => $this->max, 'unit' => $this->unit ];
	}

	public static function from_array( mixed $data ): ?self {
		if ( ! is_array( $data ) || [] === $data ) {
			return null;
		}

		return isset( $data['available_from'] )
			? self::available_from( (string) $data['available_from'] )
			: self::between( (int) ( $data['min'] ?? 0 ), (int) ( $data['max'] ?? 0 ), (string) ( $data['unit'] ?? '' ) );
	}
}
