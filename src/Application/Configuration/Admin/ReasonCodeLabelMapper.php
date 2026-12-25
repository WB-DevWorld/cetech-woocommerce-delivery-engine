<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Configuration\Admin;

use CetechDeliveryEngine\Domain\Configuration\ConfigurationReasonCode;
use CetechDeliveryEngine\Domain\Enum\EffectiveFieldState;

/**
 * Maps effective validation states and reason codes for administrators.
 */
final class ReasonCodeLabelMapper {

	public static function state_label( EffectiveFieldState $state ): string {
		return match ( $state ) {
			EffectiveFieldState::Valid => __( 'Ready', 'cetech-woocommerce-delivery-engine' ),
			EffectiveFieldState::Unresolved => __( 'Needs configuration', 'cetech-woocommerce-delivery-engine' ),
			EffectiveFieldState::Disabled => __( 'Disabled', 'cetech-woocommerce-delivery-engine' ),
			EffectiveFieldState::Invalid => __( 'Configuration problem', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	public static function state_tone( EffectiveFieldState $state ): string {
		return match ( $state ) {
			EffectiveFieldState::Valid => 'success',
			EffectiveFieldState::Unresolved => 'warning',
			EffectiveFieldState::Disabled => 'neutral',
			EffectiveFieldState::Invalid => 'error',
		};
	}

	/**
	 * @param list<string> $reason_codes
	 *
	 * @return list<string>
	 */
	public static function explain_codes( array $reason_codes ): array {
		$messages = [];

		foreach ( $reason_codes as $code ) {
			$messages[] = self::explain( $code );
		}

		return array_values( array_unique( $messages ) );
	}

	public static function explain( string $code ): string {
		return match ( $code ) {
			ConfigurationReasonCode::UNRESOLVED_GLOBAL_VALUE => __( 'No default value has been set, and this product does not provide its own value.', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationReasonCode::INVALID_COLLECTION_OPERATION => __( 'The level above has no delivery options to add to or remove from yet. Set the Site-wide Defaults first, or choose “Use only these options”.', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationReasonCode::INVALID_SCOPE_RELATIONSHIP => __( 'The variation does not belong to the selected parent product.', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationReasonCode::MISSING_REQUIRED_FIELD => __( 'A required setting is missing.', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationReasonCode::UNSUPPORTED_DISABLE => __( 'This setting cannot be turned off.', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationReasonCode::INVALID_REFERENCE => __( 'A selected supplier, origin, profile, or offer is not valid.', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationReasonCode::INVALID_REQUEST => __( 'This delivery settings request is not valid.', 'cetech-woocommerce-delivery-engine' ),
			ConfigurationReasonCode::CONSTRAINT_PICKUP_LOCATION_INVALID => __( 'Store Pickup is enabled but no valid active Pickup Location is configured.', 'cetech-woocommerce-delivery-engine' ),
			default => $code,
		};
	}
}
