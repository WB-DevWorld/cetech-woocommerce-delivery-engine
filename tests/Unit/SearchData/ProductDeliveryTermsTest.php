<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\SearchData;

use CetechDeliveryEngine\Application\Destination\PackageDestinationZoneResolverInterface;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryEngine\Application\SearchData\CountryDeliveryAreas;
use CetechDeliveryEngine\Application\SearchData\CountryDeliveryTerms;
use CetechDeliveryEngine\Application\SearchData\ProductDeliveryTerms;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Application\Selector\ProductDeliverySelectionValidationResult;
use CetechDeliveryEngine\Application\Selector\ProductDeliverySelectionValidatorInterface;
use CetechDeliveryEngine\Application\Shipping\CartLineShippingAssessorInterface;
use CetechDeliveryEngine\Application\Shipping\SelectedOfferShippingRateCalculator;
use CetechDeliveryEngine\Application\Shipping\ShippingRateCalculationGate;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\ProductRule\ProductDeliveryRuleRepositoryInterface;
use CetechDeliveryEngine\Support\Logger;
use CetechDeliveryEngine\Tests\Support\GhanaGeographyFixture;
use CetechDeliveryEngine\Tests\Support\InMemoryCoverageGroupRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDeliveryOfferRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationRuleRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationZoneRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryQuoteRateCardRepository;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Only what every shopper in the country can get is published. The fixture's Ghana has two regions. */
final class ProductDeliveryTermsTest extends TestCase {

	private const NEXT_DAY = 1;

	private const STATION = 2;

	private GhanaGeographyFixture $places;

	private InMemoryDestinationZoneRepository $zones;

	private InMemoryDestinationRuleRepository $rules;

	private InMemoryCoverageGroupRepository $coverage;

	/** @var list<array<string, mixed>> */
	private array $cards = [];

	/** @var list<ProductDeliveryOption> */
	private array $options = [];

	protected function setUp(): void {
		$this->places   = new GhanaGeographyFixture();
		$this->zones    = new InMemoryDestinationZoneRepository();
		$this->rules    = new InMemoryDestinationRuleRepository();
		$this->coverage = new InMemoryCoverageGroupRepository();
		$this->options  = [ $this->option( self::NEXT_DAY, '1 business day' ), $this->option( self::STATION, '1–4 business days' ) ];
	}

	public function test_areas_that_fill_the_country_together_give_the_dearest_of_their_cheapest_prices(): void {
		$this->accra_and_the_rest();
		$this->card( self::NEXT_DAY, 1, '80' );
		$this->card( self::STATION, 1, '50' );
		$this->card( self::STATION, 2, '30' );

		self::assertSame( [ 'GH 50.0000 at most, ready 0-1, travel 1-3' ], $this->terms() );
	}

	public function test_one_price_everywhere_is_an_exact_price(): void {
		$this->accra_and_the_rest();
		$this->card( self::STATION, 1, '30' );
		$this->card( self::STATION, 2, '30' );

		self::assertSame( [ 'GH 30.0000, ready 0-1, travel 1-3' ], $this->terms() );
	}

	public function test_a_country_with_a_place_left_out_is_not_listed(): void {
		$this->accra_and_the_rest();
		$this->card( self::STATION, 2, '30' );

		self::assertSame( [], $this->terms() );
	}

	public function test_every_region_with_its_own_area_fills_the_country(): void {
		$this->area( 1, $this->places->greater_accra->id );
		$this->area( 2, $this->places->ashanti->id );
		$this->card( self::STATION, 1, '20' );
		$this->card( self::STATION, 2, '30' );

		self::assertSame( [ 'GH 30.0000 at most, ready 0-1, travel 1-3' ], $this->terms() );
	}

	public function test_an_area_limited_to_postcodes_does_not_fill_a_place(): void {
		$this->zones->save( [ 'id' => 1, 'status' => 'active' ] );
		$this->coverage->save_group( [ 'zone_id' => 1, 'root_location_id' => $this->places->ghana->id, 'postcodes' => [ [ 'postcode_value' => 'GA', 'match_mode' => 'prefix', 'status' => 'active' ] ] ] );
		$this->card( self::STATION, 1, '20' );

		self::assertSame( [], $this->terms() );
	}

	public function test_an_area_that_never_wins_sets_no_price(): void {
		$this->area( 1, $this->places->ghana->id, 10 );
		$this->area( 2, $this->places->ashanti->id, 20 );
		$this->card( self::STATION, 1, '20' );
		$this->card( self::STATION, 2, '90' );

		self::assertSame( [ 'GH 20.0000, ready 0-1, travel 1-3' ], $this->terms() );
	}

	public function test_an_older_area_with_a_country_rule_covers_it_and_one_with_a_town_does_not(): void {
		$this->zones->save( [ 'id' => 1, 'status' => 'active' ] );
		$this->rules->replaceForZone( 1, [ [ 'rule_type' => 'country', 'rule_value' => 'GH' ] ] );
		$this->card( self::STATION, 1, '20' );
		self::assertSame( [ 'GH 20.0000, ready 0-1, travel 1-3' ], $this->terms() );

		$this->rules->replaceForZone( 1, [ [ 'rule_type' => 'country', 'rule_value' => 'GH' ], [ 'rule_type' => 'city', 'rule_value' => 'Accra' ] ] );
		self::assertSame( [], $this->terms() );
	}

	public function test_everywhere_else_speaks_for_the_shops_own_country_only(): void {
		$this->zones->save( [ 'id' => 1, 'status' => 'active', 'is_fallback' => 1 ] );
		$this->card( self::STATION, 1, '20' );

		self::assertSame( [ 'GH 20.0000, ready 0-1, travel 1-3' ], $this->terms() );
	}

	public function test_a_country_the_shop_does_not_deliver_to_is_not_listed(): void {
		$this->area( 1, $this->places->ghana->id );
		$this->card( self::STATION, 1, '20' );

		self::assertSame( [], $this->terms( countries: [ 'NG' ] ) );
	}

	public function test_price_rules_count_for_one_piece_at_any_hour(): void {
		$this->area( 1, $this->places->ghana->id );
		$card = function ( array $rules ): void {
			$this->cards = [];
			$this->card( self::STATION, 1, '50', $rules );
		};

		$card( [ 'order_by_time' => '17:00' ] );
		self::assertSame( [ 'GH 50.0000, ready 0-2, travel 1-3' ], $this->terms(), 'after the limit the order waits a day' );

		$card( [ 'order_by_time' => '17:00', 'late_amount' => '70' ] );
		self::assertSame( [ 'GH 70.0000, ready 0-1, travel 1-3' ], $this->terms(), 'the evening price' );

		$card( [ 'same_day_only' => '1' ] );
		self::assertSame( [ 'GH 50.0000, ready 0-2, travel 1-3' ], $this->terms(), 'closed on days without delivery' );

		$card( [ 'free_from_amount' => '100' ] );
		self::assertSame( [ 'GH 0.0000, ready 0-1, travel 1-3' ], $this->terms( '100.00' ) );
		self::assertSame( [ 'GH 50.0000, ready 0-1, travel 1-3' ], $this->terms( '99.99' ) );

		$card( [ 'free_from_amount' => '100', 'free_until_time' => '13:00' ] );
		self::assertSame( [ 'GH 50.0000, ready 0-1, travel 1-3' ], $this->terms( '100.00' ), 'free in the morning only' );

		$card( [ 'minimum_amount' => '100' ] );
		self::assertSame( [ 'GH 50.0000, ready 0-1, travel 1-3' ], $this->terms( '100.00' ) );
		self::assertSame( [], $this->terms( '99.99' ), 'one piece is not enough' );
	}

	public function test_an_estimate_typed_as_text_is_not_turned_into_days(): void {
		$this->area( 1, $this->places->ghana->id );
		$this->card( self::STATION, 1, '20' );
		$this->options = [ $this->option( self::STATION, 'Within a week' ) ];

		self::assertSame( [], $this->terms() );
	}

	public function test_a_product_that_can_only_be_collected_differs_from_one_the_plugin_does_not_sell(): void {
		$this->options = [ new ProductDeliveryOption( 'in_store:store_pickup:pickup', 'in_store', 'In store', 'store_pickup', 'Store pickup', null, 'Shop', null, null, true, null ) ];
		self::assertNull( $this->terms() );

		$this->options = [];
		self::assertSame( [], $this->terms() );
	}

	private function accra_and_the_rest(): void {
		$this->area( 1, $this->places->greater_accra->id );
		$this->zones->save( [ 'id' => 2, 'status' => 'active' ] );
		$this->coverage->save_group(
			[
				'zone_id'          => 2,
				'root_location_id' => $this->places->ghana->id,
				'coverage_mode'    => 'entire_except',
				'members'          => [ [ 'location_id' => $this->places->greater_accra->id, 'membership' => 'exclude' ] ],
			]
		);
	}

	private function area( int $id, int $place_id, int $priority = 100 ): void {
		$this->zones->save( [ 'id' => $id, 'status' => 'active', 'priority' => $priority ] );
		$this->coverage->save_group( [ 'zone_id' => $id, 'root_location_id' => $place_id ] );
	}

	/** @param array<string, string> $price_rules */
	private function card( int $offer_id, int $area_id, string $amount, array $price_rules = [] ): void {
		$this->cards[] = [
			'id'                  => count( $this->cards ) + 1,
			'delivery_offer_id'   => $offer_id,
			'destination_zone_id' => $area_id,
			'charge_type'         => 'fixed_per_shipment',
			'base_amount'         => $amount,
			'base_currency'       => 'GHS',
			'status'              => 'active',
			'price_rules'         => $price_rules,
		];
	}

	private function option( int $offer_id, string $estimate ): ProductDeliveryOption {
		return new ProductDeliveryOption( 'in_store:delivery:' . $offer_id, 'in_store', 'In store', 'delivery', 'Delivery', $offer_id, 'Delivery', null, $estimate, true, null );
	}

	/**
	 * @param list<string> $countries
	 *
	 * @return list<string>|null
	 */
	private function terms( string $item_price = '10.00', array $countries = [ 'GH' ] ): ?array {
		$offers = new InMemoryDeliveryOfferRepository();
		$offers->save( [ 'id' => self::NEXT_DAY, 'default_transit_max' => 1 ] );
		$offers->save( [ 'id' => self::STATION, 'default_processing_min' => 0, 'default_processing_max' => 1, 'default_transit_min' => 1, 'default_transit_max' => 3 ] );

		$validator = new class() implements ProductDeliverySelectionValidatorInterface {
			public function validate( int $product_id, ?int $variation_id, string $display_key ): ProductDeliverySelectionValidationResult {
				$intent = [ 'delivery_offer_id' => (int) substr( $display_key, -1 ), 'fulfilment_choice' => 'delivery' ];

				return new ProductDeliverySelectionValidationResult( true, null, null, [], $intent, [] );
			}
		};
		$quotes    = new RateQuoteEngine( new InMemoryQuoteRateCardRepository( $this->cards ), static fn (): bool => false );
		$found     = ( new ProductDeliveryTerms(
			fn (): array => $this->options,
			$validator,
			$offers,
			new SelectedOfferShippingRateCalculator(
				new ShippingRateCalculationGate( new FeatureFlags(), new Requirements() ),
				$this->createMock( PackageDestinationZoneResolverInterface::class ),
				$this->createMock( CartLineShippingAssessorInterface::class ),
				$quotes,
				$this->createMock( ProductDeliveryRuleRepositoryInterface::class ),
				( new ReflectionClass( Logger::class ) )->newInstanceWithoutConstructor()
			),
			$quotes,
			new CountryDeliveryAreas( $this->zones, $this->rules, $this->coverage, $this->places->locations )
		) )->for_product( 7, 0, $item_price, 'GHS', $countries, 'GH', new \DateTimeZone( 'Africa/Accra' ) );

		return null === $found ? null : array_map(
			static fn ( CountryDeliveryTerms $terms ): string => sprintf( '%s %s%s, ready %d-%d, travel %d-%d', $terms->country, $terms->highest_amount, $terms->same_everywhere ? '' : ' at most', $terms->days->ready_min, $terms->days->ready_max, $terms->days->travel_min, $terms->days->travel_max ),
			$found
		);
	}
}
