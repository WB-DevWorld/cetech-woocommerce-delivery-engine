<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\CustomerContext;

use CetechDeliveryEngine\Application\Cart\BasketPlace;
use CetechDeliveryEngine\Application\Cart\CartCustomerContextMutationService;
use CetechDeliveryEngine\Application\Coverage\CoverageGroupMatcher;
use CetechDeliveryEngine\Application\CustomerContext\LocationOfferQuoteProbe;
use CetechDeliveryEngine\Application\Destination\DestinationZoneMatcher;
use CetechDeliveryEngine\Application\Destination\PackageDestinationZoneResolver;
use CetechDeliveryEngine\Application\Order\OrderAreaLine;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Application\Selector\ProductDeliverySelectionIntent;
use CetechDeliveryEngine\Application\Selector\ProductDeliverySelectionValidationResult;
use CetechDeliveryEngine\Application\Selector\ProductDeliverySelectionValidatorInterface;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\CustomerContext\DeliveryAddress;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\Enum\CoverageMode;
use CetechDeliveryEngine\Domain\Enum\GeographyLocationType;
use CetechDeliveryEngine\Domain\Enum\RateCardChargeType;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocation;
use CetechDeliveryEngine\Domain\Geography\GeographyDistance;
use CetechDeliveryEngine\Tests\Support\ShopperLocationPrecisionFixture;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationRuleRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryQuoteRateCardRepository;
use PHPUnit\Framework\TestCase;

/** The area inside a town: identity, prices of its own, the basket and the order. */
final class DeliveryAreaTest extends TestCase {

	private const OFFER = 10;

	private const INTENT = [
		'contract_version'        => '1',
		'product_id'              => 101,
		'variation_id'            => 0,
		'target_type'             => 'product',
		'target_id'               => 101,
		'display_key'             => 'in_warehouse:delivery:10',
		'fulfilment_availability' => 'in_warehouse',
		'fulfilment_choice'       => 'delivery',
		'delivery_offer_id'       => self::OFFER,
		'rule_id'                 => 5,
		'issued_at'               => '2026-08-01T00:00:00+00:00',
	];

	private ShopperLocationPrecisionFixture $fx;

	protected function setUp(): void {
		$this->fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
	}

	public function test_an_area_tells_a_place_more_exactly_without_making_it_another(): void {
		$town = $this->fx->matching_accra();
		$osu  = $this->fx->whole( $town );

		self::assertSame( 'Osu, Accra', $osu->publicLocalityLabel() );
		self::assertTrue( $osu->isSamePlaceAs( $town ) );
		self::assertFalse( $osu->isSamePlaceAs( $this->fx->whole( $town, 'Labone' ) ) );
		self::assertArrayNotHasKey( 'area', $town->toArray(), 'a place without an area is stored as before' );
		self::assertSame( 'Osu', MatchingLocation::fromInput( $osu->toInput() )->area );
	}

	/** Prices per town and per area need Delivery Areas only, no change to the form. */
	public function test_a_town_and_an_area_can_each_have_their_own_price(): void {
		$osu = $this->fx->geo->locations->seed( 'GH', GeographyLocationType::Locality, 'Osu', $this->fx->geo->greater_accra->id, null, 'loc-osu' );
		$this->fx->add_greater_accra_entire_area();
		$this->fx->add_accra_selected_descendants();
		$this->fx->add_active_zone( 7, 'Osu' );
		$this->fx->groups->save_group(
			[
				'zone_id'          => 7,
				'root_location_id' => $this->fx->geo->greater_accra->id,
				'coverage_mode'    => CoverageMode::SelectedDescendants->value,
				'status'           => RecordStatus::Active->value,
				'members'          => [ [ 'location_id' => $osu->id, 'membership' => 'include' ] ],
			]
		);
		$zones = $this->zones();
		$first = static fn ( MatchingLocation $place ): ?int => $zones->resolve_zone_ids( $place->toWcPackageDestination() )[0] ?? null;

		self::assertSame( 7, $first( $this->fx->whole( $this->fx->matching_accra(), 'Osu' ) ), 'the area has its own price' );
		self::assertSame( 1, $first( $this->fx->whole( $this->fx->matching_accra(), 'Labone' ) ), 'another area takes the price of the town' );
		self::assertSame( 1, $first( $this->fx->whole( $this->fx->matching_accra(), 'Behind the blue kiosk' ) ), 'a typed area too' );
		self::assertSame( 3, $first( $this->fx->whole( $this->fx->matching_tema(), 'Community 1' ) ), 'another town takes the price of the region' );
	}

	public function test_an_area_far_from_its_town_is_another_place_with_the_same_name(): void {
		$place = static fn ( string $name, float $lat, float $long ): CanonicalLocation => CanonicalLocation::fromRow(
			[ 'id' => crc32( $name ), 'location_key' => $name, 'country_code' => 'GH', 'location_type' => 'locality', 'canonical_name' => $name, 'normalized_name' => strtolower( $name ), 'ascii_name' => strtolower( $name ), 'latitude' => $lat, 'longitude' => $long, 'status' => 'active', 'ancestry_path' => '/1/' ]
		);
		$accra = $place( 'Accra', 5.556, -0.1969 );

		self::assertTrue( GeographyDistance::is_area_of( $place( 'Osu', 5.55, -0.18 ), $accra ) );
		self::assertFalse( GeographyDistance::is_area_of( $place( 'Kumasi', 6.6885, -1.6244 ), $accra ) );
	}

	public function test_the_page_is_told_when_the_basket_goes_elsewhere(): void {
		$cart = [ 'a' => $this->line( PerItemContextFixtures::matchingKumasi() ), 'b' => $this->line( PerItemContextFixtures::matchingKumasi(), 102 ) ];

		self::assertSame( [ 'place' => 'Kumasi', 'items' => 2 ], BasketPlace::elsewhere( $this->fx->whole( $this->fx->matching_accra() ), $cart ) );
		self::assertNull( BasketPlace::elsewhere( PerItemContextFixtures::matchingKumasi()->withArea( 'Adum' ), $cart ) );
		self::assertNull( BasketPlace::elsewhere( $this->fx->whole( $this->fx->matching_accra() ), [] ) );
	}

	public function test_the_basket_moves_only_when_the_customer_asks(): void {
		$osu  = $this->fx->whole( $this->fx->matching_accra() );
		$cart = [ 'old' => $this->line( PerItemContextFixtures::matchingKumasi(), 102 ), 'new' => $this->line( $osu ) ];

		$asked   = $this->basket()->bring_along( $cart, 'new', $osu, true );
		$unasked = $this->basket()->bring_along( $cart, 'new', $osu, false );

		self::assertFalse( $unasked['changed'] );
		self::assertSame( $cart, $unasked['contents'] );
		self::assertTrue( $asked['changed'] );
		self::assertCount( 1, $asked['moved'] );
		self::assertSame( [ 'Osu, Accra', 'Osu, Accra' ], $this->places( $asked['contents'] ) );
	}

	public function test_an_item_of_the_same_town_takes_the_area_given_later(): void {
		$osu  = $this->fx->whole( $this->fx->matching_accra() );
		$cart = [ 'old' => $this->line( $this->fx->matching_accra(), 102 ), 'new' => $this->line( $osu ) ];

		$result = $this->basket()->bring_along( $cart, 'new', $osu, false );

		self::assertSame( [ 'Osu, Accra', 'Osu, Accra' ], $this->places( $result['contents'] ) );
		self::assertSame( [], $result['moved'], 'nothing the customer has to be told' );
	}

	public function test_an_item_that_cannot_go_there_stays_and_pickup_is_left_alone(): void {
		$lome   = MatchingLocation::fromInput( [ 'country' => 'TG', 'city' => 'Lome', 'area' => 'Kodjoviakope' ] );
		$pickup = PerItemContextFixtures::cartItem( self::INTENT, CustomerCartContext::pickup( 4 ) );
		$cart   = [ 'old' => $this->line( PerItemContextFixtures::matchingKumasi(), 102 ), 'pickup' => $pickup, 'new' => $this->line( $lome ) ];

		$result = $this->basket()->bring_along( $cart, 'new', $lome, true );

		self::assertFalse( $result['changed'] );
		self::assertSame( [ 1, 0 ], [ count( $result['stayed'] ), count( $result['moved'] ) ] );
		self::assertSame( $pickup, $result['contents']['pickup'] );
	}

	public function test_the_one_place_of_a_basket(): void {
		$osu    = $this->fx->whole( $this->fx->matching_accra() );
		$pickup = PerItemContextFixtures::cartItem( self::INTENT, CustomerCartContext::pickup( 4 ) );

		self::assertSame( 'Osu, Accra', BasketPlace::only( [ $this->line( $osu ), $pickup, $this->line( $osu, 102 ) ] )?->publicLocalityLabel() );
		self::assertNull( BasketPlace::only( [ $this->line( $osu ), $this->line( $osu->withArea( 'Labone' ) ) ] ) );
		self::assertNull( BasketPlace::only( [ $pickup ] ) );
		self::assertNull( BasketPlace::only( [] ) );
	}

	public function test_the_order_address_names_the_area_once(): void {
		$cart = [ $this->line( $this->fx->whole( $this->fx->matching_accra() ) ) ];

		self::assertSame( 'Osu', OrderAreaLine::second_line( $cart, 'Accra', '12 Oxford Street', '' ) );
		self::assertSame( 'Osu, Flat 3', OrderAreaLine::second_line( $cart, 'Accra', '12 Oxford Street', 'Flat 3' ) );
		self::assertNull( OrderAreaLine::second_line( $cart, 'Accra', '12 Oxford Street, OSU', '' ), 'the customer wrote it already' );
		self::assertSame( 'Osu', OrderAreaLine::second_line( $cart, 'Accra', '4 Kosumi Road', '' ), 'part of another word is not the area' );
		self::assertNull( OrderAreaLine::second_line( [ $this->line( $this->fx->matching_accra() ) ], 'Accra', '12 Oxford Street', '' ) );
		self::assertNull( OrderAreaLine::second_line( [ ...$cart, $this->line( $this->fx->whole( $this->fx->matching_accra(), 'Labone' ) ) ], 'Accra', '1 Road', '' ), 'two areas in one order' );
	}

	public function test_the_street_address_keeps_its_area(): void {
		$address = DeliveryAddress::fromInput( $this->fx->whole( $this->fx->matching_accra() )->toInput() + [ 'address_1' => '12 Oxford Street' ] );

		self::assertSame( 'Osu', $address->matching->area );
		self::assertSame( 'Osu', DeliveryAddress::fromArray( $address->toArray() )?->matching->area );
	}

	/** @return array<string, mixed> */
	private function line( MatchingLocation $place, int $product = 101 ): array {
		return PerItemContextFixtures::cartItem( [ 'product_id' => $product, 'target_id' => $product ] + self::INTENT, CustomerCartContext::delivery( self::OFFER, $place ), 1, [ 'product_id' => $product ] );
	}

	/** @return list<string> */
	private function places( array $contents ): array {
		return array_values( array_map( static fn ( array $item ): string => (string) CustomerCartContext::fromCartItem( $item )?->matching_location?->publicLocalityLabel(), $contents ) );
	}

	private function zones(): PackageDestinationZoneResolver {
		return new PackageDestinationZoneResolver( new DestinationZoneMatcher( $this->fx->zones, new InMemoryDestinationRuleRepository(), null, new CoverageGroupMatcher( $this->fx->groups, $this->fx->geo->locations ), $this->fx->resolver ) );
	}

	private function basket(): BasketPlace {
		$this->fx->add_greater_accra_entire_area();
		$validator = new class() implements ProductDeliverySelectionValidatorInterface {
			public function validate( int $product_id, ?int $variation_id, string $display_key ): ProductDeliverySelectionValidationResult {
				return ProductDeliverySelectionValidationResult::valid(
					new ProductDeliveryOption( $display_key, 'in_warehouse', 'Availability', 'delivery', 'Choice', 10, 'Next day', null, '2-4 days', true, null ),
					new ProductDeliverySelectionIntent( '1', $product_id, $variation_id, 'product', $product_id, $display_key, 'in_warehouse', 'delivery', 10, 1, '2026-09-02T00:00:00+00:00' )
				);
			}
		};
		$card = [ 'id' => 1, 'delivery_offer_id' => self::OFFER, 'destination_zone_id' => 3, 'logistics_profile_id' => null, 'supplier_id' => null, 'origin_id' => null, 'charge_type' => RateCardChargeType::FixedPerShipment->value, 'base_amount' => '30.00', 'base_currency' => 'GHS', 'priority' => 100, 'status' => 'active' ];

		return new BasketPlace( new CartCustomerContextMutationService(), $validator, new LocationOfferQuoteProbe( $this->zones(), new RateQuoteEngine( new InMemoryQuoteRateCardRepository( [ $card, [ 'id' => 2, 'base_currency' => 'USD' ] + $card ] ) ) ) );
	}
}
