<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\CompanyDays;

use CetechDeliveryEngine\Application\Holiday\HolidayStore;
use CetechDeliveryEngine\Domain\CompanyDays\CompanyDays;

/**
 * The shop's holidays together with the days its company decides. In a shop that follows its company,
 * the company has the final say; the shop's list and its Delivery Areas count for all other days.
 * Without a company this is the shop's own list.
 */
final class ShopDeliveryDays {

	private \Closure $company;

	/** @param (callable(): ?CompanyDays)|null $company Null, or an answer of null: the shop follows no company. */
	public function __construct( private readonly HolidayStore $holidays, ?callable $company = null ) {
		$this->company = \Closure::fromCallable( $company ?? static fn (): ?CompanyDays => null );
	}

	/** @return list<string> Dates (Y-m-d) without deliveries to an area. */
	public function closed( ?int $delivery_area_id = null ): array {
		$own     = $this->holidays->days_without_delivery( $delivery_area_id );
		$company = ( $this->company )();
		if ( ! $company instanceof CompanyDays ) {
			return $own;
		}
		$days = array_unique( [ ...$own, ...array_keys( $company->closed ?? [] ) ] );
		sort( $days, SORT_STRING );

		return array_values( array_filter( $days, static fn ( string $date ): bool => true !== $company->delivers( $date ) ) );
	}

	/** @return list<string> Dates (Y-m-d) with deliveries although the weekday or a rule says otherwise. */
	public function open(): array {
		$company = ( $this->company )();

		return $company instanceof CompanyDays ? array_keys( $company->open ?? [] ) : [];
	}
}
