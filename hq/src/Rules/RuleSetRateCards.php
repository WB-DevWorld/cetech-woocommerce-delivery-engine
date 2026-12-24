<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Rules;

use CetechDeliveryEngine\Domain\RateCard\RateCardRepositoryInterface;

/** The rule set's rate cards, as the engine's rate engine reads them. */
final class RuleSetRateCards implements RateCardRepositoryInterface {

	use ReadOnlyRows;

	public function __construct( private readonly RuleSet $rules ) {
	}

	public function listActiveForQuoteMatch( int $delivery_offer_id, int $destination_zone_id, string $currency_code ): array {
		return $this->where(
			static fn ( array $card ): bool => $card['delivery_offer_id'] === $delivery_offer_id
				&& $card['destination_zone_id'] === $destination_zone_id
				&& $card['base_currency'] === $currency_code
		);
	}

	public function findById( int $id ): ?array {
		return $this->where( static fn ( array $card ): bool => $card['id'] === $id )[0] ?? null;
	}

	public function findByCode( string $code ): ?array {
		return $this->where( static fn ( array $card ): bool => $card['internal_code'] === $code )[0] ?? null;
	}

	public function list( array $criteria = [] ): array {
		return $this->rules->rate_cards();
	}

	public function count_all(): int {
		return count( $this->rules->rate_cards() );
	}

	public function countByDeliveryOfferId( int $delivery_offer_id ): int {
		return count( $this->where( static fn ( array $card ): bool => $card['delivery_offer_id'] === $delivery_offer_id ) );
	}

	public function countByDestinationZoneId( int $destination_zone_id ): int {
		return count( $this->listActiveByDestinationZoneId( $destination_zone_id ) );
	}

	public function countActiveByDestinationZoneId( int $destination_zone_id ): int {
		return count( $this->listActiveByDestinationZoneId( $destination_zone_id ) );
	}

	public function listActiveByDestinationZoneId( int $destination_zone_id ): array {
		return $this->where( static fn ( array $card ): bool => $card['destination_zone_id'] === $destination_zone_id );
	}

	public function countActiveByDeliveryOfferId( int $delivery_offer_id ): int {
		return $this->countByDeliveryOfferId( $delivery_offer_id );
	}

	public function countByLogisticsProfileId( int $logistics_profile_id ): int {
		return count( $this->where( static fn ( array $card ): bool => $card['logistics_profile_id'] === $logistics_profile_id ) );
	}

	public function countOrderSnapshotReferences( int $rate_card_id ): int {
		throw self::refused();
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function where( callable $keep ): array {
		return array_values( array_filter( $this->rules->rate_cards(), $keep ) );
	}
}
