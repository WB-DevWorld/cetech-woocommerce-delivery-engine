<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\ImportStores;

use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\LogisticsProfile\LogisticsProfileRepositoryInterface;
use CetechDeliveryEngine\Domain\Pickup\PickupLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\RateCard\RateCardRepositoryInterface;
use CetechDeliveryEngine\Domain\Supplier\OriginRepositoryInterface;
use CetechDeliveryEngine\Domain\Supplier\SupplierRepositoryInterface;
use CetechDeliveryEngine\Tests\Support\RateCardActiveListingTrait;

/** Working in-memory rows for configuration import tests. */
trait ImportRows {

	public bool $refuse_delete = false;

	/** @var array<int, array<string, mixed>> */
	private array $rows = [];

	public function findById( int $id ): ?array {
		return $this->rows[ $id ] ?? null;
	}

	public function findByCode( string $code ): ?array {
		foreach ( $this->rows as $row ) {
			if ( $code === (string) ( $row['internal_code'] ?? '' ) ) {
				return $row;
			}
		}

		return null;
	}

	public function save( array $data ): int {
		$id                = (int) ( $data['id'] ?? 0 );
		$id                = $id > 0 ? $id : ( [] === $this->rows ? 1 : max( array_keys( $this->rows ) ) + 1 );
		$data['id']        = $id;
		$this->rows[ $id ] = $data;

		return $id;
	}

	public function list( array $criteria = [] ): array {
		return array_values( $this->rows );
	}

	public function softDelete( int $id ): bool {
		if ( ! isset( $this->rows[ $id ] ) ) {
			return false;
		}
		$this->rows[ $id ]['status'] = 'inactive';

		return true;
	}

	public function deactivate( int $id ): bool {
		return $this->softDelete( $id );
	}

	public function hardDelete( int $id ): bool {
		if ( $this->refuse_delete || ! isset( $this->rows[ $id ] ) ) {
			return false;
		}
		unset( $this->rows[ $id ] );

		return true;
	}

	public function count_all(): int {
		return count( $this->rows );
	}

	private function count_by( string $column, int $value ): int {
		return count( array_filter( $this->rows, static fn ( array $row ): bool => $value === (int) ( $row[ $column ] ?? 0 ) ) );
	}
}

final class ImportOfferStore implements DeliveryOfferRepositoryInterface {
	use ImportRows;
}

final class ImportLogisticsStore implements LogisticsProfileRepositoryInterface {
	use ImportRows;
}

final class ImportPickupStore implements PickupLocationRepositoryInterface {
	use ImportRows;
}

final class ImportSupplierStore implements SupplierRepositoryInterface {
	use ImportRows;
}

final class ImportOriginStore implements OriginRepositoryInterface {
	use ImportRows;

	public function countBySupplierId( int $supplier_id ): int {
		return $this->count_by( 'supplier_id', $supplier_id );
	}
}

final class ImportRateCardStore implements RateCardRepositoryInterface {
	use ImportRows;
	use RateCardActiveListingTrait;

	public int $order_references = 0;

	public function countByDeliveryOfferId( int $delivery_offer_id ): int {
		return $this->count_by( 'delivery_offer_id', $delivery_offer_id );
	}

	public function countByDestinationZoneId( int $destination_zone_id ): int {
		return $this->count_by( 'destination_zone_id', $destination_zone_id );
	}

	public function countByLogisticsProfileId( int $logistics_profile_id ): int {
		return $this->count_by( 'logistics_profile_id', $logistics_profile_id );
	}

	public function countOrderSnapshotReferences( int $rate_card_id ): int {
		return $this->order_references;
	}

	public function listActiveForQuoteMatch( int $delivery_offer_id, int $destination_zone_id, string $currency_code ): array {
		return [];
	}
}
