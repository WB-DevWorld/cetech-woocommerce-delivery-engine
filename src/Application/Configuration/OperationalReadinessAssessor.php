<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Configuration;

use CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldKey;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationReasonCode;
use CetechDeliveryEngine\Domain\Configuration\EffectiveConfigurationRequest;
use CetechDeliveryEngine\Domain\Enum\EffectiveFieldState;

/**
 * Single authoritative assessment of whether a product/variation can offer delivery.
 *
 * Needs Attention and Delivery Preview must both use this result. Do not
 * reimplement readiness in presentation classes.
 */
final class OperationalReadinessAssessor {

	public function __construct(
		private readonly EffectiveConfigurationResolver $resolver
	) {
	}

	public function assess( int $product_id, ?int $variation_id = null, ?string $slice_key = null ): OperationalReadiness {
		$set = $this->resolver->resolveAll( $product_id, $variation_id );

		// null = catalog scan across discovered slices (ready if any operational slice is ready).
		// Explicit slice key — including DEFAULT_SLICE_KEY '' — assesses that slice, with
		// resolver bridging so Stage 6 profile scopes remain visible on the Stage 13 root.
		if ( null !== $slice_key ) {
			$configuration = $set->for_slice( $slice_key );
			if ( null === $configuration ) {
				$configuration = $this->resolver->resolve(
					new EffectiveConfigurationRequest(
						$product_id,
						$variation_id,
						$slice_key,
						null !== $variation_id ? $product_id : null
					)
				);
			}

			$reason = $this->reason_for_configuration( $configuration );

			return null === $reason
				? OperationalReadiness::ready()
				: OperationalReadiness::needs_attention( $reason );
		}

		$first_reason = null;
		$any_ready    = false;

		foreach ( $set->ordered_slice_keys as $key ) {
			$configuration = $set->for_slice( $key );
			if ( null === $configuration ) {
				continue;
			}

			$reason = $this->reason_for_configuration( $configuration );
			if ( null === $reason ) {
				$any_ready = true;
				break;
			}
			$first_reason ??= $reason;
		}

		if ( $any_ready ) {
			return OperationalReadiness::ready();
		}

		if ( null !== $first_reason ) {
			return OperationalReadiness::needs_attention( $first_reason );
		}

		// No discovered slices resolved — resolve the native root with Stage 6 bridging.
		$fallback = $this->resolver->resolve(
			new EffectiveConfigurationRequest( $product_id, $variation_id, '' )
		);
		$reason = $this->reason_for_configuration( $fallback );

		return null === $reason
			? OperationalReadiness::ready()
			: OperationalReadiness::needs_attention( $reason );
	}

	public function reason_for( int $product_id, ?int $variation_id = null, ?string $slice_key = null ): ?string {
		return $this->assess( $product_id, $variation_id, $slice_key )->reason;
	}

	/**
	 * Drop the resolver's per-request memo. Catalog scans call this between
	 * batches so memory stays bounded; results are unaffected.
	 */
	public function clear_memoization(): void {
		$this->resolver->clearMemoization();
	}

	public function assess_field_for( int $product_id, ?int $variation_id, string $field_key, ?string $slice_key = null ): OperationalReadiness {
		$resolved = $this->resolver->resolve(
			new EffectiveConfigurationRequest(
				$product_id,
				$variation_id,
				$slice_key ?? '',
				null !== $variation_id ? $product_id : null
			)
		);

		return $this->assess_field( $resolved, $field_key );
	}

	/**
	 * Field-level readiness used by Preview. Shares the same cause as Needs Attention.
	 */
	public function assess_field(
		\CetechDeliveryEngine\Domain\Configuration\EffectiveConfiguration $configuration,
		string $field_key
	): OperationalReadiness {
		if ( ConfigurationFieldKey::DELIVERY_OFFER_IDS === $field_key ) {
			return $this->offer_field_readiness( $configuration );
		}

		if ( ConfigurationFieldKey::FULFILMENT_AVAILABILITY === $field_key ) {
			$availability = $configuration->scalar( ConfigurationFieldKey::FULFILMENT_AVAILABILITY );
			if ( null === $availability || EffectiveFieldState::Valid !== $availability->state ) {
				return OperationalReadiness::needs_attention( __( 'Fulfilment type is incomplete.', 'cetech-woocommerce-delivery-engine' ) );
			}

			return OperationalReadiness::ready();
		}

		$overall = $this->reason_for_configuration( $configuration );
		if ( null !== $overall && ConfigurationFieldKey::FULFILMENT_CHOICE === $field_key && self::not_allowed_text() === $overall ) {
			return OperationalReadiness::needs_attention( $overall );
		}

		$field = $configuration->scalar( $field_key ) ?? $configuration->collection( $field_key );
		if ( null === $field ) {
			return OperationalReadiness::ready();
		}
		if ( EffectiveFieldState::Invalid === $field->state ) {
			return OperationalReadiness::needs_attention( self::not_allowed_text() );
		}
		if ( EffectiveFieldState::Unresolved === $field->state ) {
			return OperationalReadiness::needs_attention( __( 'Required delivery settings are still missing.', 'cetech-woocommerce-delivery-engine' ) );
		}

		return OperationalReadiness::ready();
	}

	/**
	 * Shared authority for bulk preview/apply and validation scans.
	 * Does not construct a second resolver; callers pass an already-resolved configuration.
	 */
	public static function reason_for_effective( \CetechDeliveryEngine\Domain\Configuration\EffectiveConfiguration $configuration ): ?string {
		$pickup_field = $configuration->scalar( ConfigurationFieldKey::PICKUP_LOCATION_ID );
		if (
			null !== $pickup_field
			&& EffectiveFieldState::Invalid === $pickup_field->state
			&& (
				in_array( ConfigurationReasonCode::CONSTRAINT_PICKUP_LOCATION_INVALID, $pickup_field->reason_codes, true )
				|| in_array( ConfigurationReasonCode::CONSTRAINT_PICKUP_LOCATION_INVALID, $configuration->reason_codes, true )
			)
		) {
			return __( 'Store Pickup is enabled but no valid Pickup Location is configured.', 'cetech-woocommerce-delivery-engine' );
		}

		if ( EffectiveFieldState::Invalid === $configuration->state ) {
			return self::not_allowed_text();
		}

		$availability = $configuration->scalar( ConfigurationFieldKey::FULFILMENT_AVAILABILITY );
		if ( null === $availability || EffectiveFieldState::Valid !== $availability->state ) {
			return __( 'Fulfilment type is incomplete.', 'cetech-woocommerce-delivery-engine' );
		}

		$offer_reason = self::offer_field_readiness_for( $configuration )->reason;
		$pickup_valid = null !== $pickup_field && EffectiveFieldState::Valid === $pickup_field->state && (int) $pickup_field->value > 0;

		if ( null !== $offer_reason && ! $pickup_valid ) {
			return $offer_reason;
		}

		$choice = $configuration->scalar( ConfigurationFieldKey::FULFILMENT_CHOICE );
		if ( null !== $choice && EffectiveFieldState::Invalid === $choice->state ) {
			return self::not_allowed_text();
		}
		if ( null === $choice || EffectiveFieldState::Unresolved === $choice->state ) {
			return __( 'Required delivery settings are still missing.', 'cetech-woocommerce-delivery-engine' );
		}

		// Private/technical unresolved fields (supplier, origin, logistics, priority)
		// must not create a false "no usable delivery option" finding when business
		// delivery fields are already valid.

		return null;
	}

	private static function not_allowed_text(): string {
		return __( 'This product has a fulfilment combination that is not allowed.', 'cetech-woocommerce-delivery-engine' );
	}

	private function reason_for_configuration( \CetechDeliveryEngine\Domain\Configuration\EffectiveConfiguration $configuration ): ?string {
		return self::reason_for_effective( $configuration );
	}

	private function offer_field_readiness(
		\CetechDeliveryEngine\Domain\Configuration\EffectiveConfiguration $configuration
	): OperationalReadiness {
		return self::offer_field_readiness_for( $configuration );
	}

	private static function offer_field_readiness_for(
		\CetechDeliveryEngine\Domain\Configuration\EffectiveConfiguration $configuration
	): OperationalReadiness {
		$offers = $configuration->collection( ConfigurationFieldKey::DELIVERY_OFFER_IDS );
		if ( null === $offers || EffectiveFieldState::Unresolved === $offers->state ) {
			return OperationalReadiness::needs_attention( __( 'Delivery options are still missing.', 'cetech-woocommerce-delivery-engine' ) );
		}
		if ( EffectiveFieldState::Invalid === $offers->state ) {
			return OperationalReadiness::needs_attention( __( 'Delivery options could not be applied with the current fulfilment settings.', 'cetech-woocommerce-delivery-engine' ) );
		}
		if ( EffectiveFieldState::Valid !== $offers->state || [] === $offers->members ) {
			return OperationalReadiness::needs_attention( __( 'No usable delivery option is configured.', 'cetech-woocommerce-delivery-engine' ) );
		}

		return OperationalReadiness::ready();
	}
}
