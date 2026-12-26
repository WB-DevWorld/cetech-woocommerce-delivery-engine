<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\DeliverySetup;

use CetechDeliveryEngine\Application\Pickup\PickupLocationAddressFormatter;
use CetechDeliveryEngine\Application\Selector\DeliveryEstimateFormatter;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldKey;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationScope;
use CetechDeliveryEngine\Domain\Configuration\ScopedConfiguration;
use CetechDeliveryEngine\Domain\Configuration\ScopedConfigurationRepositoryInterface;
use CetechDeliveryEngine\Domain\Coverage\CoverageGroupRepositoryInterface;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\ConfigurationScopeType;
use CetechDeliveryEngine\Domain\Enum\DestinationRuleType;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Domain\FulfilmentProfile\FulfilmentProfileRegistry;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\Pickup\PickupLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\RateCard\RateCardRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationRuleRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;

/**
 * What one setup offers in a country or a place, without a product: the question of a person who
 * prepares a listing for a market.
 *
 * A region or town is asked of the services that checkout asks. A whole country has no such
 * question, because checkout always knows more: there, an option counts when a Delivery Area that
 * reaches into the country has a price for it.
 */
final class DeliveryMarketReader {

	/** @var list<array{id: int, code: string, name: string, countries: list<string>|null}>|null */
	private ?array $areas = null;

	/**
	 * @param \Closure(MatchingLocation): bool      $complete    Whether the place is exact enough for the shop's Delivery Areas.
	 * @param \Closure(int, MatchingLocation): bool $delivers    Whether a Delivery Option has a price there, or a fee agreed after the order.
	 * @param \Closure(int, string): bool           $agreed_fee  Whether a Delivery Option without a price can be ordered in a country.
	 * @param \Closure(): string                    $currency    The shop's currency.
	 */
	public function __construct(
		private readonly ScopedConfigurationRepositoryInterface $scopes,
		private readonly DeliveryOfferRepositoryInterface $options,
		private readonly PickupLocationRepositoryInterface $pickups,
		private readonly DestinationZoneRepositoryInterface $zones,
		private readonly DestinationRuleRepositoryInterface $rules,
		private readonly CoverageGroupRepositoryInterface $coverage,
		private readonly CanonicalLocationRepositoryInterface $locations,
		private readonly RateCardRepositoryInterface $rates,
		private readonly \Closure $complete,
		private readonly \Closure $delivers,
		private readonly \Closure $agreed_fee,
		private readonly \Closure $currency
	) {
	}

	/**
	 * The active Delivery Areas. `countries` is null when an area is not limited to a country, and
	 * empty when it reaches nobody.
	 *
	 * @return list<array{id: int, code: string, name: string, countries: list<string>|null}>
	 */
	public function areas(): array {
		if ( null !== $this->areas ) {
			return $this->areas;
		}
		$rows  = [];
		$after = 0;
		do {
			$page = $this->zones->page_after( $after, 100, [ 'status' => RecordStatus::Active->value ] );
			foreach ( $page as $row ) {
				$after  = max( $after, (int) ( $row['id'] ?? 0 ) );
				$rows[] = $row;
			}
		} while ( 100 === count( $page ) );

		$groups      = [] === $rows ? [] : $this->coverage->list_by_zone_ids( array_map( static fn ( array $row ): int => (int) $row['id'], $rows ) );
		$this->areas = array_map(
			fn ( array $row ): array => [
				'id'        => (int) $row['id'],
				'code'      => (string) ( $row['internal_code'] ?? '' ),
				'name'      => self::text( $row['public_label'] ?? null ) ?? self::text( $row['internal_name'] ?? null ) ?? '',
				'countries' => $this->countries( $row, $groups[ (int) $row['id'] ] ?? [] ),
			],
			$rows
		);

		return $this->areas;
	}

	/**
	 * What a setup offers, everywhere or at a place. Only what staff have switched on.
	 *
	 * @return array{complete: bool, choices: list<array<string, mixed>>, area_reaches: bool}
	 */
	public function offers( string $setup, ?MatchingLocation $place ): array {
		$whole_country = null !== $place && '' === $place->state_identity . $place->city_identity . $place->postcode_identity;
		$here          = null === $place ? $this->areas() : $this->reaching( $place->country_identity );
		$complete      = null === $place || $whole_country || ( $this->complete )( $place );
		$scope         = $this->scopes->findByScopeAndSlice( ConfigurationScopeType::Global, ConfigurationScope::GLOBAL_SCOPE_ID, $setup );
		$profile       = FulfilmentProfileRegistry::get( $setup );
		$choices       = [];
		if ( ! $complete || null === $scope || null === $profile ) {
			return [ 'complete' => $complete, 'choices' => [], 'area_reaches' => [] !== $here ];
		}

		$members = $profile->delivery_allowed ? ( $scope->collections[ ConfigurationFieldKey::DELIVERY_OFFER_IDS ]->members ?? [] ) : [];
		foreach ( $members as $id ) {
			$id  = (int) $id;
			$row = $this->options->findById( $id );
			if ( ! is_array( $row ) || RecordStatus::Active->value !== (string) ( $row['status'] ?? '' ) ) {
				continue;
			}
			$areas = $this->priced_in( $id, $here );
			$there = match ( true ) {
				null === $place => true,
				$whole_country  => [] !== $areas || ( $this->agreed_fee )( $id, $place->country_identity ),
				default         => ( $this->delivers )( $id, $place ),
			};
			if ( $there ) {
				$choices[] = [
					'fulfilment_choice'  => FulfilmentChoice::Delivery->value,
					'delivery_option_id' => $id,
					'label'              => self::text( $row['public_label'] ?? null ),
					'description'        => self::text( $row['public_description'] ?? null ),
					'estimate'           => self::estimate( $scope ) ?? DeliveryEstimateFormatter::from_offer( $row ),
					'delivery_areas'     => null === $place || $whole_country ? $areas : [],
				];
			}
		}

		$pickup = $profile->pickup_allowed ? $this->pickups->findById( (int) ( $scope->scalars[ ConfigurationFieldKey::PICKUP_LOCATION_ID ]->value ?? 0 ) ) : null;
		if ( is_array( $pickup ) && RecordStatus::Active->value === (string) ( $pickup['status'] ?? '' ) ) {
			$choices[] = [
				'fulfilment_choice'  => FulfilmentChoice::StorePickup->value,
				'delivery_option_id' => null,
				'label'              => self::text( $pickup['location_name'] ?? null ),
				'description'        => self::text( PickupLocationAddressFormatter::format( $pickup['public_address'] ?? null ) ),
				'estimate'           => null,
				'delivery_areas'     => [],
			];
		}

		return [ 'complete' => true, 'choices' => $choices, 'area_reaches' => [] !== $here ];
	}

	/** Whether some Delivery Area reaches into the country of a place. */
	public function reaches( MatchingLocation $place ): bool {
		return [] !== $this->reaching( $place->country_identity );
	}

	/** @return list<array{id: int, code: string, name: string, countries: list<string>|null}> */
	private function reaching( string $country ): array {
		return array_values( array_filter( $this->areas(), static fn ( array $area ): bool => null === $area['countries'] || in_array( strtoupper( $country ), $area['countries'], true ) ) );
	}

	/**
	 * @param list<array{id: int, code: string, name: string, countries: list<string>|null}> $areas
	 *
	 * @return list<string> Codes of the areas that have a price for the option.
	 */
	private function priced_in( int $option_id, array $areas ): array {
		$currency = ( $this->currency )();

		return array_values( array_map(
			static fn ( array $area ): string => $area['code'],
			array_filter( $areas, fn ( array $area ): bool => [] !== $this->rates->listActiveForQuoteMatch( $option_id, $area['id'], $currency ) )
		) );
	}

	/**
	 * The same order as DestinationZoneMatcher: usable coverage groups, then location rules, then a
	 * fallback without either.
	 *
	 * @param array<string, mixed>                                   $row
	 * @param list<\CetechDeliveryEngine\Domain\Coverage\CoverageGroup> $groups
	 *
	 * @return list<string>|null
	 */
	private function countries( array $row, array $groups ): ?array {
		$found  = [];
		$usable = array_filter( $groups, static fn ( object $group ): bool => $group->isUsable() );
		foreach ( $usable as $group ) {
			$code = strtoupper( (string) $this->locations->find_by_id( $group->root_location_id )?->country_code );
			if ( '' !== $code ) {
				$found[] = $code;
			}
		}
		if ( [] !== $usable ) {
			return array_values( array_unique( $found ) );
		}

		$rules = $this->rules->listByZoneId( (int) $row['id'] );
		if ( [] === $rules ) {
			return empty( $row['is_fallback'] ) ? [] : null;
		}
		foreach ( $rules as $rule ) {
			$value = strtoupper( trim( (string) ( $rule['rule_value'] ?? '' ) ) );
			if ( DestinationRuleType::Country->value === (string) ( $rule['rule_type'] ?? '' ) && '' !== $value ) {
				$found[] = $value;
			}
		}
		$found = array_values( array_unique( $found ) );

		// Every rule of an area must match, so two countries match no address.
		return match ( count( $found ) ) {
			0       => null,
			1       => $found,
			default => [],
		};
	}

	private static function estimate( ScopedConfiguration $scope ): ?string {
		return self::text( $scope->scalars[ ConfigurationFieldKey::ESTIMATED_DELIVERY ]->value ?? null );
	}

	private static function text( mixed $value ): ?string {
		$value = is_string( $value ) ? trim( wp_strip_all_tags( $value ) ) : '';

		return '' === $value ? null : $value;
	}
}
