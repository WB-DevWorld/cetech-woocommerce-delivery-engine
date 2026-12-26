<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Application\Api\DeliverySetup\DeliverySetupRevision;
use CetechDeliveryEngine\Domain\Configuration\CollectionFieldInstruction;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldKey;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationScope;
use CetechDeliveryEngine\Domain\Configuration\ScalarFieldInstruction;
use CetechDeliveryEngine\Domain\Configuration\ScopedConfiguration;
use CetechDeliveryEngine\Domain\Enum\ConfigurationScopeType;
use CetechDeliveryEngine\Domain\Enum\ConfigurationSource;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Infrastructure\Persistence\InMemoryScopedConfigurationRepository;
use CetechDeliveryEngine\Tests\Support\Rest\InMemoryDeliveryOfferRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryPickupLocationRepository;
use PHPUnit\Framework\TestCase;

/** A person's check of a setup holds while its revision stays the same. */
final class DeliverySetupRevisionTest extends TestCase {

	private InMemoryScopedConfigurationRepository $scopes;

	protected function setUp(): void {
		$this->scopes = new InMemoryScopedConfigurationRepository();
		$this->scopes->saveScopedConfiguration( $this->store_setup( '1-3 days' ) );
	}

	public function test_it_changes_with_the_settings_an_option_or_the_pickup_location_only(): void {
		$before = $this->revision();
		self::assertMatchesRegularExpression( '/\A[a-f0-9]{16}\z/', (string) $before );
		self::assertSame( $before, $this->revision(), 'Asked twice.' );
		self::assertSame( $before, $this->revision( [ 'updated_at' => '2026-12-26 04:00:00' ] ), 'Saved without a change.' );
		self::assertNotSame( $before, $this->revision( [ 'public_label' => 'Next Day' ] ) );
		self::assertNotSame( $before, $this->revision( [ 'status' => 'archived' ] ) );
		self::assertNotSame( $before, $this->revision( [], 'Another street' ) );

		$this->scopes->saveScopedConfiguration( $this->store_setup( '2-4 days' ) );
		self::assertNotSame( $before, $this->revision() );
	}

	public function test_a_setup_that_was_never_saved_has_none(): void {
		self::assertNull( $this->revision( [], 'Sample Street', 'in_warehouse' ) );
	}

	/** @param array<string, mixed> $option */
	private function revision( array $option = [], string $address = 'Sample Street', string $setup = 'in_store' ): ?string {
		$pickups = new InMemoryPickupLocationRepository();
		$pickups->seed( 3, [ 'location_name' => 'Shop', 'public_address' => $address, 'status' => 'active' ] );

		return ( new DeliverySetupRevision( $this->scopes, new InMemoryDeliveryOfferRepository( [ $option + InMemoryDeliveryOfferRepository::row( 1, 'Standard', null, 10 ) ] ), $pickups ) )->of( $setup );
	}

	private function store_setup( string $estimate ): ScopedConfiguration {
		return new ScopedConfiguration(
			new ConfigurationScope( null, ConfigurationScopeType::Global, ConfigurationScope::GLOBAL_SCOPE_ID, 'in_store', null, RecordStatus::Active, 1, ConfigurationSource::cases()[0], null ),
			[
				ConfigurationFieldKey::ESTIMATED_DELIVERY => ScalarFieldInstruction::override( ConfigurationFieldKey::ESTIMATED_DELIVERY, $estimate ),
				ConfigurationFieldKey::PICKUP_LOCATION_ID => ScalarFieldInstruction::override( ConfigurationFieldKey::PICKUP_LOCATION_ID, 3 ),
			],
			[ ConfigurationFieldKey::DELIVERY_OFFER_IDS => CollectionFieldInstruction::replace( ConfigurationFieldKey::DELIVERY_OFFER_IDS, [ 1 ] ) ]
		);
	}
}
