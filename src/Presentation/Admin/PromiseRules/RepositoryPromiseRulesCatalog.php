<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\DeliveryRoute;
use CetechDeliveryEngine\Domain\Enum\FulfilmentAvailability;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;

/**
 * Reads the screen's choices from the existing Delivery Option and Delivery Area repositories.
 * Pickup options are left out: pickup keeps its M2 readiness text in M3.
 */
final class RepositoryPromiseRulesCatalog implements PromiseRulesCatalog {

	private const LIMIT = 200;

	/** @var array<int, string>|null */
	private ?array $options = null;

	/** @var array<int, string>|null */
	private ?array $areas = null;

	public function __construct(
		private DeliveryOfferRepositoryInterface $offers,
		private DestinationZoneRepositoryInterface $zones
	) {
	}

	public function delivery_options(): array {
		if ( null === $this->options ) {
			$this->options = [];
			foreach ( $this->rows( fn (): array => $this->offers->list( [ 'status' => RecordStatus::Active->value, 'limit' => self::LIMIT ] ) ) as $row ) {
				if ( DeliveryRoute::StorePickup->value === (string) ( $row['route'] ?? '' ) ) {
					continue;
				}
				$this->add( $this->options, $row );
			}
		}

		return $this->options;
	}

	public function delivery_areas(): array {
		if ( null === $this->areas ) {
			$this->areas = [];
			foreach ( $this->rows( fn (): array => $this->zones->list( [ 'status' => RecordStatus::Active->value, 'limit' => self::LIMIT ] ) ) as $row ) {
				$this->add( $this->areas, $row );
			}
		}

		return $this->areas;
	}

	public function fulfilment_profiles(): array {
		return [
			FulfilmentAvailability::InStore->value                 => __( 'In store', 'cetech-woocommerce-delivery-engine' ),
			FulfilmentAvailability::InWarehouse->value             => __( 'In warehouse', 'cetech-woocommerce-delivery-engine' ),
			FulfilmentAvailability::InternationalFulfilment->value => __( 'International fulfilment', 'cetech-woocommerce-delivery-engine' ),
		];
	}

	/**
	 * @param callable(): array<mixed> $read
	 * @return list<array<string, mixed>>
	 */
	private function rows( callable $read ): array {
		try {
			$rows = $read();
		} catch ( \Throwable ) {
			return [];
		}

		return array_values( array_filter( $rows, 'is_array' ) );
	}

	/**
	 * @param array<int, string>   $into
	 * @param array<string, mixed> $row
	 */
	private function add( array &$into, array $row ): void {
		$id = (int) ( $row['id'] ?? 0 );
		if ( $id < 1 ) {
			return;
		}
		foreach ( [ 'public_label', 'internal_name', 'internal_code' ] as $field ) {
			$label = trim( (string) ( $row[ $field ] ?? '' ) );
			if ( '' !== $label ) {
				$into[ $id ] = $label;

				return;
			}
		}
	}
}
