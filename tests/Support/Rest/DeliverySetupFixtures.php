<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Rest;

use CetechDeliveryEngine\Application\Api\DeliverySetup\DeliverySetupReadModel;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsPolicyInterface;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;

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
		$this->products = [
			10 => self::product( [ 'id' => 10, 'type' => 'simple' ] ),
			11 => self::product( [ 'id' => 11, 'type' => 'simple', 'virtual' => true ] ),
			20 => self::product( [ 'id' => 20, 'type' => 'variable' ], [ 21, 22 ] ),
			21 => self::product( [ 'id' => 21, 'type' => 'variation', 'parent_id' => 20 ] ),
			22 => self::product( [ 'id' => 22, 'type' => 'variation', 'parent_id' => 20 ] ),
			30 => self::product( [ 'id' => 30, 'type' => 'variable' ] ),
		];
	}

	public function model( FeatureFlags $flags, DestinationZoneRepositoryInterface $areas ): DeliverySetupReadModel {
		$flags->set( 'enable_product_delivery_selector', $this->selector );

		return new DeliverySetupReadModel(
			$flags,
			$this,
			$areas,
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
			static fn ( int $product_id, int $variation_id ): string => 'Missing for ' . ( $variation_id > 0 ? $variation_id : $product_id ),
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
