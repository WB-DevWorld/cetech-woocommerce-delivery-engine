<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Holiday;

use CetechDeliveryEngine\Domain\Holiday\Holiday;

/**
 * The shop's one list of holidays. Promised dates and pickup days both read it.
 *
 * A change counts for orders placed from then on: an order keeps the date it was promised.
 */
final class HolidayStore {

	public const OPTION = 'cetech_de_holidays';

	public const MAX = 200;

	/** Holidays older than this leave the list at the next save. */
	public const KEEP_DAYS = 400;

	/** @return array<string, Holiday> By date, earliest first. */
	public function all(): array {
		$saved = get_option( self::OPTION, [] );
		$out   = [];
		foreach ( is_array( $saved ) && is_array( $saved['holidays'] ?? null ) ? $saved['holidays'] : [] as $row ) {
			$holiday = Holiday::from_array( $row );
			if ( null !== $holiday ) {
				$out[ $holiday->date ] = $holiday;
			}
		}
		ksort( $out, SORT_STRING );

		return $out;
	}

	/** Grows by one with every save, so a page can tell that someone else saved in between. */
	public function revision(): int {
		$saved = get_option( self::OPTION, [] );

		return is_array( $saved ) ? max( 0, (int) ( $saved['revision'] ?? 0 ) ) : 0;
	}

	/** @return list<string> Dates (Y-m-d) without deliveries to an area: "no", and holidays without a choice yet. */
	public function days_without_delivery( ?int $delivery_area_id = null ): array {
		return array_keys( array_filter( $this->all(), static fn ( Holiday $holiday ): bool => ! $holiday->delivers( $delivery_area_id ) ) );
	}

	/** @return list<string> Dates (Y-m-d) on which customers cannot collect orders. */
	public function days_without_pickup(): array {
		return array_keys( array_filter( $this->all(), static fn ( Holiday $holiday ): bool => $holiday->closes_pickup ) );
	}

	/**
	 * Replaces the list. False when it changed since $revision, or nothing could be saved.
	 *
	 * @param list<Holiday> $holidays
	 */
	public function replace( array $holidays, int $revision ): bool {
		if ( $revision !== $this->revision() || count( $holidays ) > self::MAX ) {
			return false;
		}
		$rows = [];
		foreach ( $holidays as $holiday ) {
			$rows[ $holiday->date ] = $holiday->to_array();
		}
		ksort( $rows, SORT_STRING );

		return update_option( self::OPTION, [ 'revision' => $revision + 1, 'holidays' => array_values( $rows ) ], false );
	}
}
