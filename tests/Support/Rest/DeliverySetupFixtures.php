<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Rest;

use CetechDeliveryEngine\Application\Api\DeliverySetup\DeliveryMarketReader;
use CetechDeliveryEngine\Application\Api\DeliverySetup\DeliverySetupReadModel;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsPolicyInterface;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Configuration\CollectionFieldInstruction;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldKey;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationScope;
use CetechDeliveryEngine\Domain\Configuration\ScalarFieldInstruction;
use CetechDeliveryEngine\Domain\Configuration\ScopedConfiguration;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\ConfigurationScopeType;
use CetechDeliveryEngine\Domain\Enum\ConfigurationSource;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\Persistence\InMemoryScopedConfigurationRepository;
use CetechDeliveryEngine\Presentation\Admin\DeliveryFixLinks;
use CetechDeliveryEngine\Tests\Support\InMemoryCanonicalLocationRepository;
use CetechDeliveryEngine\Tests\Support\InMemoryCoverageGroupRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationRuleRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryPickupLocationRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryQuoteRateCardRepository;

/**
 * A shop with one filled-in default setup, for the delivery setup routes: a simple product 10, a
 * service 11, and a variable product 20 with the variations 21 and 22. Each answer of the services
 * behind the read model can be changed by the test.
 */
final class DeliverySetupFixtures implements SiteWideDefaultsPolicyInterface {

	public bool $selector = true;

	public ?string $primary = 'in_warehouse';

	public bool $complete = true;

	/** @var list<string> */
	public array $configured = [ 'in_warehouse' ];

	/** @var array<int, string> Requirement by product or variation id; 'required' when not named. */
	public array $requirements = [];

	/** @var array<int, string> Where the settings come from, by variation or product id. */
	public array $settings_from = [];

	/** @var array<int, string> The setup of a product or variation; the default when not named. */
	public array $setup_of = [];

	public bool $place_complete = true;

	/** Whether shoppers can also collect. */
	public bool $pickup = false;

	/** The delivery price at every place but Kumasi, which is not served. */
	public string $price = '50.0000';

	/** @var list<array{string, int, int, int}> Town, product, variation and quantity of each price question. */
	public array $asked = [];

	/** @var array<int, \WC_Product> */
	private array $products;

	public function __construct() {
		$this->rules     = new InMemoryDestinationRuleRepository();
		$this->coverage  = new InMemoryCoverageGroupRepository();
		$this->locations = new InMemoryCanonicalLocationRepository();
		$this->rules->replaceForZone( 4, [ [ 'rule_type' => 'country', 'rule_value' => 'GH' ], [ 'rule_type' => 'city', 'rule_value' => 'Accra' ] ] );
		$this->products = [
			10 => self::product( [ 'id' => 10, 'type' => 'simple' ] ),
			11 => self::product( [ 'id' => 11, 'type' => 'simple', 'virtual' => true ] ),
			20 => self::product( [ 'id' => 20, 'type' => 'variable' ], [ 21, 22 ] ),
			21 => self::product( [ 'id' => 21, 'type' => 'variation', 'parent_id' => 20 ] ),
			22 => self::product( [ 'id' => 22, 'type' => 'variation', 'parent_id' => 20 ] ),
			30 => self::product( [ 'id' => 30, 'type' => 'variable' ] ),
		];
	}

	/** Delivery Areas by id: the location rules of each. */
	public InMemoryDestinationRuleRepository $rules;

	public InMemoryCoverageGroupRepository $coverage;

	public InMemoryCanonicalLocationRepository $locations;

	/** @var list<array<string, mixed>> */
	public array $charges = [ [ 'id' => 1, 'delivery_offer_id' => 2, 'destination_zone_id' => 4, 'base_currency' => 'GHS', 'status' => 'active' ] ];

	public bool $agreed_fee = false;

	/** What the default setup really offers: Delivery Option 2, and the pickup location when shoppers can collect. */
	private function market( DestinationZoneRepositoryInterface $areas, DeliveryOfferRepositoryInterface $options ): DeliveryMarketReader {
		$scopes = new InMemoryScopedConfigurationRepository();
		$scopes->saveScopedConfiguration(
			new ScopedConfiguration(
				new ConfigurationScope( null, ConfigurationScopeType::Global, ConfigurationScope::GLOBAL_SCOPE_ID, (string) $this->primary, null, RecordStatus::Active, 1, ConfigurationSource::Native, null ),
				[ ConfigurationFieldKey::PICKUP_LOCATION_ID => ScalarFieldInstruction::override( ConfigurationFieldKey::PICKUP_LOCATION_ID, 3 ) ],
				[ ConfigurationFieldKey::DELIVERY_OFFER_IDS => CollectionFieldInstruction::replace( ConfigurationFieldKey::DELIVERY_OFFER_IDS, [ 2, 99 ] ) ]
			)
		);
		$pickups = new InMemoryPickupLocationRepository();
		$pickups->seed( 3, [ 'location_name' => 'Main shop', 'public_address' => '{"line1":"Sample Street","city":"Accra","country_code":""}', 'status' => $this->pickup ? 'active' : 'archived' ] );

		return new DeliveryMarketReader(
			$scopes,
			$options,
			$pickups,
			$areas,
			$this->rules,
			$this->coverage,
			$this->locations,
			new RateQuoteEngine( new InMemoryQuoteRateCardRepository( $this->charges ) ),
			fn ( MatchingLocation $place ): bool => $this->place_complete,
			static fn ( int $option, MatchingLocation $place ): bool => 'Kumasi' !== $place->city,
			fn ( int $option, string $country ): bool => $this->agreed_fee,
			static fn (): string => 'GHS'
		);
	}

	public function model( FeatureFlags $flags, DestinationZoneRepositoryInterface $areas, DeliveryOfferRepositoryInterface $options ): DeliverySetupReadModel {
		$flags->set( 'enable_product_delivery_selector', $this->selector );

		return new DeliverySetupReadModel(
			$flags,
			$this,
			fn (): DeliveryMarketReader => $this->market( $areas, $options ),
			fn ( string $key ): array => [
				'label'              => ucfirst( str_replace( '_', ' ', $key ) ),
				'configured'         => in_array( $key, $this->configured, true ),
				'delivery_method'    => 'Delivery and Store Pickup',
				'delivery_options'   => 'Next Day',
				'estimated_delivery' => '',
				'rate_summary'       => 'INTERNAL-CODE',
			],
			fn ( string $key ): ?string => in_array( $key, $this->configured, true ) ? 'revision-of-' . $key : null,
			function ( int $product_id, int $variation_id ): array {
				$requirement = $this->requirements[ $variation_id > 0 ? $variation_id : $product_id ] ?? 'required';

				return [ 'requirement' => $requirement, 'options' => 'none' === $requirement ? [] : self::options( 'required' === $requirement ) ];
			},
			function ( array $options, MatchingLocation $place, int $product_id, int $variation_id, int $quantity ): array {
				$this->asked[] = [ $place->city, $product_id, $variation_id, $quantity ];
				$served        = $this->place_complete && 'Kumasi' !== $place->city;

				return [ 'complete' => $this->place_complete, 'options' => [ ...( $served ? array_map( $this->priced( ... ), $options ) : [] ), ...( $this->pickup ? [ self::collect() ] : [] ) ] ];
			},
			fn ( int $product_id, int $variation_id ): string => $this->settings_from[ $variation_id ] ?? $this->settings_from[ $product_id ] ?? 'shop',
			fn ( int $product_id, int $variation_id ): ?string => $this->setup_of[ $variation_id > 0 ? $variation_id : $product_id ] ?? $this->primary,
			static fn ( int $product_id, int $variation_id ): string => 'Missing for ' . ( $variation_id > 0 ? $variation_id : $product_id ),
			DeliveryFixLinks::fix( ... ),
			fn ( int $id ): mixed => $this->products[ $id ] ?? false
		);
	}

	public function primary_profile_key(): ?string {
		return $this->primary;
	}

	public function is_setup_complete(): bool {
		return $this->complete;
	}

	public function active_profile_keys(): array {
		return [ 'in_warehouse', 'in_store' ];
	}

	public function is_active_profile( string $key ): bool {
		return in_array( $key, $this->active_profile_keys(), true );
	}

	private function priced( ProductDeliveryOption $option ): ProductDeliveryOption {
		return self::option( true, $this->price );
	}

	private static function collect(): ProductDeliveryOption {
		return new ProductDeliveryOption( 'in_warehouse|store_pickup|1', 'in_warehouse', 'In warehouse', 'store_pickup', 'Store Pickup', null, null, null, null, true, null );
	}

	/** @return list<ProductDeliveryOption> */
	private static function options( bool $available ): array {
		return [ self::option( $available ) ];
	}

	private static function option( bool $available, ?string $price = null ): ProductDeliveryOption {
		return new ProductDeliveryOption(
			'in_warehouse|delivery|2',
			'in_warehouse',
			'In warehouse',
			'delivery',
			'Delivery',
			2,
			'Next <b>Day</b>',
			null,
			'Tomorrow',
			$available,
			$available ? null : 'private reason',
			is_default: true,
			price_amount: $price,
			price_currency: null === $price ? null : 'GHS',
			price_text: null === $price ? null : ( '' === $price ? 'Agreed after the order' : 'GH₵ 50.00' ),
			price_basis: null === $price ? null : ( '' === $price ? 'after_order' : 'per_shipment' )
		);
	}

	/**
	 * @param array<string, mixed> $data
	 * @param list<int>            $children
	 */
	private static function product( array $data, array $children = [] ): \WC_Product {
		return new class( $data, $children ) extends \WC_Product {
			/**
			 * @param array<string, mixed> $data
			 * @param list<int>            $children
			 */
			public function __construct( array $data, private array $children ) {
				parent::__construct( $data );
			}

			/** @return list<int> */
			public function get_children(): array {
				return $this->children;
			}
		};
	}
}
