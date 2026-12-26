<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\DeliverySetup;

use CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldKey;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationScope;
use CetechDeliveryEngine\Domain\Configuration\ScopedConfiguration;
use CetechDeliveryEngine\Domain\Configuration\ScopedConfigurationRepositoryInterface;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\ConfigurationScopeType;
use CetechDeliveryEngine\Domain\Pickup\PickupLocationRepositoryInterface;

/**
 * A text that changes when one of the shop's default setups changes: its own settings, or the
 * Delivery Options and the pickup location it uses. Saving without a change keeps it.
 *
 * Prices and Delivery Areas are left out: whoever keeps this text checks the choices, and a new
 * price would take that check back for nothing.
 */
final class DeliverySetupRevision {

	private const LENGTH = 16;

	/** Written by every save, also when nothing else changed, or of no meaning to a shopper. */
	private const IGNORED = [ 'created_at', 'updated_at', 'display_priority', 'internal_code' ];

	public function __construct(
		private readonly ScopedConfigurationRepositoryInterface $scopes,
		private readonly DeliveryOfferRepositoryInterface $options,
		private readonly PickupLocationRepositoryInterface $pickups
	) {
	}

	/** Null while the setup was never saved. */
	public function of( string $setup ): ?string {
		$scope = $this->scopes->findByScopeAndSlice( ConfigurationScopeType::Global, ConfigurationScope::GLOBAL_SCOPE_ID, $setup );
		if ( ! $scope instanceof ScopedConfiguration ) {
			return null;
		}
		$parts = [ $scope->fingerprint() ];
		foreach ( $scope->collections[ ConfigurationFieldKey::DELIVERY_OFFER_IDS ]->members ?? [] as $id ) {
			$parts[] = self::content( $this->options->findById( (int) $id ) );
		}
		$pickup = (int) ( $scope->scalars[ ConfigurationFieldKey::PICKUP_LOCATION_ID ]->value ?? 0 );
		if ( $pickup > 0 ) {
			$parts[] = self::content( $this->pickups->findById( $pickup ) );
		}

		return substr( hash( 'sha256', json_encode( $parts, JSON_THROW_ON_ERROR ) ), 0, self::LENGTH );
	}

	/**
	 * @param array<string, mixed>|null $row
	 *
	 * @return array<string, string>|null
	 */
	private static function content( ?array $row ): ?array {
		if ( null === $row ) {
			return null;
		}
		$row = array_map( static fn ( mixed $value ): string => is_scalar( $value ) ? (string) $value : '', array_diff_key( $row, array_flip( self::IGNORED ) ) );
		ksort( $row );

		return $row;
	}
}
