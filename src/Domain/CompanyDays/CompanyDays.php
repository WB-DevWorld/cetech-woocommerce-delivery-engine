<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\CompanyDays;

use CetechDeliveryEngine\Domain\Pickup\PickupSchedule;

/**
 * The days on which the company has decided whether there are deliveries, as its ERPNext reports them
 * for this shop. `closed` and `open` are final there; a day in neither is left to the shop.
 *
 * The form was agreed with the ERPNext team on issue #285 (docs/operations/COMPANY_DAYS.md).
 */
final readonly class CompanyDays {

	public const VERSION = 1;

	/** Far more than the 61 days a document covers. */
	private const MAX_DAYS = 400;

	private const NAME_MAX = 140;

	/**
	 * @param string                     $as_of     When the company made the document, in UTC (Y-m-d\TH:i:s\Z).
	 * @param array<string, string>|null $closed    Date => name. Null: no list that can be read, so nothing is known.
	 * @param array<string, string>|null $open      Date => name.
	 * @param string                     $timezone  The company's time zone, or empty.
	 * @param bool                       $countries Whether some countries have days of their own, which are not read yet.
	 */
	public function __construct( public string $as_of, public ?array $closed, public ?array $open, public string $timezone = '', public bool $countries = false ) {
	}

	/** What ERPNext answered, or null when it is not a document for this shop. A single value that can't be read is passed over. */
	public static function from_answer( mixed $answer ): ?self {
		$document = is_array( $answer ) ? ( $answer['message'] ?? null ) : null;
		$shop     = is_array( $document ) ? ( $document['shop'] ?? null ) : null;
		if ( ! is_array( $document ) || self::VERSION !== ( $document['version'] ?? null ) || ! is_string( $shop ) || ! is_array( $document['channels'] ?? null ) ) {
			return null;
		}
		$entry = $document['channels'][ $shop ] ?? null;
		$as_of = self::instant( $document['as_of'] ?? null );
		if ( null === $as_of || ! is_array( $entry ) ) {
			return null;
		}

		return new self( $as_of, self::days( $entry['closed'] ?? null ), self::days( $entry['open'] ?? null ), is_string( $entry['timezone'] ?? null ) ? $entry['timezone'] : '', [] !== ( $entry['countries'] ?? [] ) );
	}

	public static function from_saved( mixed $saved ): ?self {
		if ( ! is_array( $saved ) || ! is_string( $saved['as_of'] ?? null ) ) {
			return null;
		}
		$days = static fn ( mixed $list ): ?array => is_array( $list ) ? array_filter( $list, static fn ( mixed $name, int|string $date ): bool => is_string( $name ) && PickupSchedule::is_date( (string) $date ), ARRAY_FILTER_USE_BOTH ) : null;

		return new self( $saved['as_of'], $days( $saved['closed'] ?? null ), $days( $saved['open'] ?? null ), is_string( $saved['timezone'] ?? null ) ? $saved['timezone'] : '', true === ( $saved['countries'] ?? false ) );
	}

	/** @return array<string, mixed> */
	public function to_array(): array {
		return get_object_vars( $this );
	}

	/** A list that is missing in the newer document stays as it was. */
	public function after( ?self $earlier ): self {
		return new self( $this->as_of, $this->closed ?? $earlier?->closed, $this->open ?? $earlier?->open, $this->timezone, $this->countries );
	}

	/** True: deliveries. False: none. Null: the company leaves this day to the shop. */
	public function delivers( string $date ): ?bool {
		return isset( $this->open[ $date ] ) ? true : ( isset( $this->closed[ $date ] ) ? false : null );
	}

	/** @return array<string, string>|null Date => name, earliest first. */
	private static function days( mixed $list ): ?array {
		if ( ! is_array( $list ) || ! array_is_list( $list ) || count( $list ) > self::MAX_DAYS ) {
			return null;
		}
		$out = [];
		foreach ( $list as $day ) {
			$date = is_array( $day ) ? ( $day['date'] ?? null ) : $day;
			$name = is_array( $day ) ? ( $day['name'] ?? '' ) : '';
			if ( is_string( $date ) && PickupSchedule::is_date( $date ) ) {
				$out[ $date ] = is_string( $name ) ? mb_substr( trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $name ) ), 0, self::NAME_MAX ) : '';
			}
		}
		ksort( $out, SORT_STRING );

		return $out;
	}

	private static function instant( mixed $text ): ?string {
		if ( ! is_string( $text ) || 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|\+00:00)\z/', $text ) ) {
			return null;
		}
		try {
			return ( new \DateTimeImmutable( $text ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
		} catch ( \Exception ) {
			return null;
		}
	}
}
