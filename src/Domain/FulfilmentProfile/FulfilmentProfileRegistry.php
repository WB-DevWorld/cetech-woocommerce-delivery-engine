<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\FulfilmentProfile;

use CetechDeliveryEngine\Domain\Enum\DeliveryRoute;
use CetechDeliveryEngine\Domain\Enum\FulfilmentAvailability;

/**
 * Smallest extensible registry of supported fulfilment profiles.
 *
 * Built-ins boot on first read. Additional supported profiles call register().
 */
final class FulfilmentProfileRegistry {

	/** @var array<string, FulfilmentProfile> */
	private static array $profiles = [];

	private static bool $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}

		self::$booted = true;

		self::register(
			new FulfilmentProfile(
				FulfilmentAvailability::InWarehouse->value,
				__( 'In Warehouse', 'cetech-woocommerce-delivery-engine' ),
				__( 'Warehouse', 'cetech-woocommerce-delivery-engine' ),
				FulfilmentAvailability::InWarehouse->value,
				true,
				false,
				false,
				__( 'In Warehouse', 'cetech-woocommerce-delivery-engine' ),
				__( 'Local warehouse stock. Delivery only. No store pickup and no air or sea shipping.', 'cetech-woocommerce-delivery-engine' ),
				[ DeliveryRoute::LocalDelivery->value ]
			)
		);
		self::register(
			new FulfilmentProfile(
				FulfilmentAvailability::InStore->value,
				__( 'In Store', 'cetech-woocommerce-delivery-engine' ),
				__( 'Store', 'cetech-woocommerce-delivery-engine' ),
				FulfilmentAvailability::InStore->value,
				true,
				true,
				false,
				__( 'In Store', 'cetech-woocommerce-delivery-engine' ),
				__( 'Local store stock. Delivery and/or store pickup. No air or sea shipping.', 'cetech-woocommerce-delivery-engine' ),
				[ DeliveryRoute::LocalDelivery->value, DeliveryRoute::StorePickup->value ]
			)
		);
		self::register(
			new FulfilmentProfile(
				FulfilmentAvailability::InternationalFulfilment->value,
				__( 'International', 'cetech-woocommerce-delivery-engine' ),
				__( 'International', 'cetech-woocommerce-delivery-engine' ),
				FulfilmentAvailability::InternationalFulfilment->value,
				true,
				false,
				true,
				__( 'Delivery Only', 'cetech-woocommerce-delivery-engine' ),
				__( 'International fulfilment. Delivery only, using air and/or sea. Store pickup is not available.', 'cetech-woocommerce-delivery-engine' ),
				[ DeliveryRoute::Air->value, DeliveryRoute::Sea->value ]
			)
		);
	}

	public static function register( FulfilmentProfile $profile ): void {
		self::boot();
		self::$profiles[ $profile->key ] = $profile;
	}

	public static function has( string $key ): bool {
		self::boot();

		return isset( self::$profiles[ $key ] );
	}

	public static function get( string $key ): ?FulfilmentProfile {
		self::boot();

		return self::$profiles[ $key ] ?? null;
	}

	/**
	 * @return list<FulfilmentProfile>
	 */
	public static function all(): array {
		self::boot();

		return array_values( self::$profiles );
	}

	/**
	 * @return list<string>
	 */
	public static function keys(): array {
		self::boot();

		return array_keys( self::$profiles );
	}

	public static function reset_for_tests(): void {
		self::$profiles = [];
		self::$booted   = false;
	}
}
