<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Configuration\Admin;

use CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldKey;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldRegistry;
use CetechDeliveryEngine\Domain\Enum\FulfilmentAvailability;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;

/**
 * Admin-facing field metadata derived from the authoritative registry.
 */
final class ConfigurationFieldCatalog {

	/**
	 * @return array{
	 *   key: string,
	 *   label: string,
	 *   description: string,
	 *   is_collection: bool,
	 *   value_type: string,
	 *   allows_disable: bool,
	 *   allowed_modes: list<string>,
	 *   entity_kind: string|null,
	 *   enum_options: array<string, string>|null
	 * }
	 */
	public static function describe( string $field_key ): array {
		$definition = ConfigurationFieldRegistry::get( $field_key );

		return [
			'key'            => $field_key,
			'label'          => self::label( $field_key ),
			'description'    => self::description( $field_key ),
			'is_collection'  => $definition->is_collection,
			'value_type'     => $definition->value_type->value,
			'allows_disable' => $definition->allows_disable,
			'allowed_modes'  => array_map(
				static fn ( object $mode ): string => $mode->value,
				$definition->allowed_modes
			),
			'entity_kind'    => self::entity_kind( $field_key ),
			'enum_options'   => self::enum_options( $field_key ),
		];
	}

	/**
	 * @return list<array{
	 *   key: string,
	 *   label: string,
	 *   description: string,
	 *   is_collection: bool,
	 *   value_type: string,
	 *   allows_disable: bool,
	 *   allowed_modes: list<string>,
	 *   entity_kind: string|null,
	 *   enum_options: array<string, string>|null
	 * }>
	 */
	public static function all(): array {
		$fields = [];

		foreach ( ConfigurationFieldRegistry::all() as $key => $_definition ) {
			$fields[] = self::describe( $key );
		}

		return $fields;
	}

	public static function label( string $field_key ): string {
		return match ( $field_key ) {
			ConfigurationFieldKey::FULFILMENT_AVAILABILITY => __( 'Fulfilment', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationFieldKey::FULFILMENT_CHOICE => __( 'Default customer choice', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationFieldKey::LOGISTICS_PROFILE_ID => __( 'Logistics profile', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationFieldKey::SUPPLIER_ID => __( 'Supplier', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationFieldKey::ORIGIN_ID => __( 'Origin', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationFieldKey::PICKUP_LOCATION_ID => __( 'Pickup Location', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationFieldKey::PRIORITY => __( 'Priority', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationFieldKey::ESTIMATED_DELIVERY => __( 'Estimated delivery', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationFieldKey::DELIVERY_OFFER_IDS => __( 'Delivery options', 'cetech-woocommerce-delivery-engine' ),
			default => $field_key,
		};
	}

	/**
	 * Business-facing fields shown on normal Product Exceptions / product summaries.
	 *
	 * @return list<string>
	 */
	public static function business_field_keys(): array {
		return [
			ConfigurationFieldKey::FULFILMENT_AVAILABILITY,
			ConfigurationFieldKey::FULFILMENT_CHOICE,
			ConfigurationFieldKey::DELIVERY_OFFER_IDS,
			ConfigurationFieldKey::PICKUP_LOCATION_ID,
			ConfigurationFieldKey::ESTIMATED_DELIVERY,
		];
	}

	/**
	 * Private / technical fields — never list individually on normal staff tables.
	 *
	 * @return list<string>
	 */
	public static function private_field_keys(): array {
		return [
			ConfigurationFieldKey::LOGISTICS_PROFILE_ID,
			ConfigurationFieldKey::SUPPLIER_ID,
			ConfigurationFieldKey::ORIGIN_ID,
			ConfigurationFieldKey::PRIORITY,
		];
	}

	public static function technical_delivery_details_label(): string {
		return __( 'Technical delivery details', 'cetech-woocommerce-delivery-engine' );
	}

	public static function is_business_field( string $field_key ): bool {
		return in_array( $field_key, self::business_field_keys(), true );
	}

	public static function is_private_field( string $field_key ): bool {
		return in_array( $field_key, self::private_field_keys(), true );
	}

	public static function description( string $field_key ): string {
		return match ( $field_key ) {
			ConfigurationFieldKey::FULFILMENT_AVAILABILITY => __( 'Choose where this item is fulfilled from, such as In Store, In Warehouse, or International. This affects which delivery methods can be offered.', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationFieldKey::FULFILMENT_CHOICE => __( 'What is selected first for the customer. They can still choose the other one.', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationFieldKey::LOGISTICS_PROFILE_ID => __( 'A logistics profile groups the delivery handling rules used to fulfil an item, such as how it is dispatched or which delivery services can be used. Choose “Turn off” if this item should not use a profile.', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationFieldKey::SUPPLIER_ID => __( 'Private supplier reference. Choose “Turn off” if this item should not use a supplier.', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationFieldKey::ORIGIN_ID => __( 'Private origin reference. Choose “Turn off” if this item should not use an origin.', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationFieldKey::PICKUP_LOCATION_ID => __( 'Where customers collect the item when Store Pickup is on. Use the site-wide default, choose another location, or turn Store Pickup off for this product.', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationFieldKey::PRIORITY => __( 'If more than one delivery setup fits, the one with the lowest number is used. Most products can leave this unchanged. Zero is allowed.', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationFieldKey::ESTIMATED_DELIVERY => __( 'The delivery time customers see, such as 3–5 days, for every delivery option of this product. Leave it unchanged to use the site-wide default. A different time here does not change the delivery option or its price.', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationFieldKey::DELIVERY_OFFER_IDS => __( 'Choose whether this product uses the delivery options of the level above, adds more, removes some, or uses only the ones you tick. If you tick nothing, this setup has no delivery options.', 'cetech-woocommerce-delivery-engine' ),
			default => '',
		};
	}

	public static function entity_kind( string $field_key ): ?string {
		return match ( $field_key ) {
			ConfigurationFieldKey::LOGISTICS_PROFILE_ID => 'logistics_profile',
			ConfigurationFieldKey::SUPPLIER_ID => 'supplier',
			ConfigurationFieldKey::ORIGIN_ID => 'origin',
			ConfigurationFieldKey::PICKUP_LOCATION_ID => 'pickup_location',
			ConfigurationFieldKey::DELIVERY_OFFER_IDS => 'delivery_offer',
			default => null,
		};
	}

	/**
	 * @return array<string, string>|null
	 */
	public static function enum_options( string $field_key ): ?array {
		return match ( $field_key ) {
			ConfigurationFieldKey::FULFILMENT_AVAILABILITY => [
				FulfilmentAvailability::InternationalFulfilment->value => __( 'International', 'cetech-woocommerce-delivery-engine' ),
				FulfilmentAvailability::InStore->value => __( 'In Store', 'cetech-woocommerce-delivery-engine' ),
				FulfilmentAvailability::InWarehouse->value => __( 'In Warehouse', 'cetech-woocommerce-delivery-engine' ),
			],
			ConfigurationFieldKey::FULFILMENT_CHOICE => [
				FulfilmentChoice::Delivery->value => __( 'Delivery', 'cetech-woocommerce-delivery-engine' ),
				FulfilmentChoice::StorePickup->value => __( 'Store Pickup', 'cetech-woocommerce-delivery-engine' ),
			],
			default => null,
		};
	}

	public static function slice_label( string $slice_key ): string {
		if ( '' === $slice_key ) {
			return __( 'Default delivery setup', 'cetech-woocommerce-delivery-engine' );
		}

		$options = self::enum_options( ConfigurationFieldKey::FULFILMENT_AVAILABILITY );

		return $options[ $slice_key ] ?? $slice_key;
	}
}
