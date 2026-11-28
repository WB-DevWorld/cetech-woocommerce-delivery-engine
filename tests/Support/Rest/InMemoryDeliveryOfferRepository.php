<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Rest;

use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;

/**
 * Delivery Option rows in memory, with every private column a real row carries.
 */
final class InMemoryDeliveryOfferRepository implements DeliveryOfferRepositoryInterface {

	/** @var list<array<string, mixed>> */
	public array $list_calls = [];

	/**
	 * @param list<array<string, mixed>> $rows
	 */
	public function __construct( private array $rows = [] ) {
	}

	public function findById( int $id ): ?array {
		foreach ( $this->rows as $row ) {
			if ( (int) $row['id'] === $id ) {
				return $row;
			}
		}

		return null;
	}

	public function findByCode( string $code ): ?array {
		foreach ( $this->rows as $row ) {
			if ( ( $row['internal_code'] ?? '' ) === $code ) {
				return $row;
			}
		}

		return null;
	}

	public function save( array $data ): int {
		$this->rows[] = $data;

		return (int) ( $data['id'] ?? count( $this->rows ) );
	}

	public function list( array $criteria = [] ): array {
		$this->list_calls[] = $criteria;
		$rows = $this->rows;
		if ( isset( $criteria['status'] ) ) {
			$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => ( $row['status'] ?? '' ) === $criteria['status'] ) );
		}

		return $rows;
	}

	public function softDelete( int $id ): bool {
		return false;
	}

	public function hardDelete( int $id ): bool {
		return false;
	}

	public function count_all(): int {
		return count( $this->rows );
	}

	/**
	 * A row shaped like the delivery_offers table, private columns included.
	 *
	 * @return array<string, mixed>
	 */
	public static function row( int $id, string $label, ?string $description, int $priority = 100, string $status = 'active' ): array {
		return [
			'id'                     => $id,
			'internal_code'          => 'INTERNAL-CODE-' . $id,
			'internal_name'          => 'Internal name ' . $id,
			'public_label'           => $label,
			'public_description'     => $description,
			'route'                  => 'private-route-' . $id,
			'service_level'          => 'private-service-' . $id,
			'carrier_visibility'     => 'assigned_by_store',
			'carrier_name'           => 'Private Carrier ' . $id,
			'default_processing_min' => 1,
			'default_processing_max' => 2,
			'default_transit_min'    => 3,
			'default_transit_max'    => 4,
			'display_priority'       => $priority,
			'status'                 => $status,
			'tax_class'              => 'private-tax-class',
			'price_basis'            => 'manual',
		];
	}
}
