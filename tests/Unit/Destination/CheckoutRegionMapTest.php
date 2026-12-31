<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Destination;

use CetechDeliveryEngine\Application\Checkout\CheckoutAddressCanonicalizer;
use CetechDeliveryEngine\Application\Checkout\CheckoutAddressPolicy;
use CetechDeliveryEngine\Application\Destination\CheckoutRegionMap;
use CetechDeliveryEngine\Application\Destination\KnownTowns;
use CetechDeliveryEngine\Application\Geography\CanonicalLocationResolver;
use CetechDeliveryEngine\Application\Geography\GeographyAdminLabels;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\CustomerContext\DeliveryAddress;
use CetechDeliveryEngine\Domain\CustomerContext\LocationNormalizer;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\CustomerContext\WooCommerceRegions;
use CetechDeliveryEngine\Infrastructure\WooCommerce\Destination\WooCommerceStateCatalog;
use CetechDeliveryEngine\Tests\Support\GhanaGeographyFixture;
use CetechDeliveryEngine\Tests\Support\InMemoryGeographyPackRepository;
use CetechDeliveryEngine\Tests\Unit\CustomerContext\PerItemContextFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A checkout whose region field another plugin filled with cities. */
final class CheckoutRegionMapTest extends TestCase {

	private const CITIES = [
		'GHACCRA'       => 'Accra',
		'GHTEMA'        => 'Tema',
		'GHADENTA_EAST' => 'Adenta East',
		'GHKUMASI'      => 'Kumasi',
		'GHMAMPONG'     => 'Mampong',
		'GHASHANTI'     => 'Ashanti Region',
	];

	private GhanaGeographyFixture $geo;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_options']    = [];
		$GLOBALS['cetech_de_test_transients'] = [];
		$this->geo                            = new GhanaGeographyFixture();
		$this->geo->locations->add_alias( $this->geo->adenta->id, 'Adenta East', 'adenta east' );
		$this->checkout_offers( self::CITIES );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['cetech_de_test_wc'] );
		parent::tearDown();
	}

	public function test_a_shop_with_its_own_regions_has_nothing_to_translate(): void {
		foreach ( [ [ 'AA' => 'Greater Accra', 'AH' => 'Ashanti', 'EP' => 'Eastern' ], [ 'AA' => 'Greater Accra' ], [ 'AA' => 'Greater Accra', 'XX' => 'Our own region' ] ] as $states ) {
			$this->checkout_offers( $states );
			$address = [ 'country' => 'GH', 'state' => 'AA', 'city' => 'Accra' ];

			self::assertSame( [], $this->map()->entries( 'GH' ) );
			self::assertSame( [], $this->map()->countries() );
			self::assertSame( $address, $this->map()->translate( $address ) );
			self::assertSame( $states, WooCommerceRegions::native( 'GH' ) );
		}
	}

	public function test_a_list_for_a_country_without_regions_is_no_replacement(): void {
		$this->checkout_offers( [ 'KE01' => 'Nairobi' ], 'KE' );

		self::assertSame( [], $this->map()->entries( 'KE' ) );
		self::assertSame( [ 'KE01' => 'Nairobi' ], WooCommerceRegions::native( 'KE' ) );
	}

	public function test_only_certain_matches_are_suggested(): void {
		$entries = $this->map()->entries( 'GH' );

		self::assertSame( [ 'label' => 'Kumasi', 'region' => 'AH', 'town' => 'Kumasi', 'source' => 'suggested' ], $entries['GHKUMASI'] );
		self::assertSame( [ 'label' => 'Ashanti Region', 'region' => 'AH', 'town' => '', 'source' => 'suggested' ], $entries['GHASHANTI'] );
		self::assertSame( [ 'label' => 'Mampong', 'region' => '', 'town' => 'Mampong', 'source' => '' ], $entries['GHMAMPONG'], 'Two regions have a Mampong.' );
		self::assertSame( [ 'GH' ], $this->map()->countries() );
	}

	public function test_no_known_town_stands_in_two_regions(): void {
		$towns = array_merge( ...array_values( KnownTowns::regions( 'GH' ) ) );

		self::assertSame( array_unique( $towns ), $towns );
		self::assertSame( [], array_intersect( [ 'Akropong', 'Mampong', 'Tafo' ], $towns ) );
	}

	public function test_the_code_wins_over_a_hidden_town_field(): void {
		$out = $this->canonicalizer()->canonicalize( [ 'country' => 'GH', 'state' => 'GHACCRA', 'city' => 'Kumasi', 'address_1' => '12 Ring Road' ] );

		self::assertSame( [ 'AA', 'Accra', 'loc-accra' ], [ $out['state'], $out['city'], $out['canonical_location_key'] ] );
	}

	public function test_an_order_that_kept_only_the_city_name_gets_its_region_back(): void {
		self::assertSame( 'AH', $this->map()->translate( [ 'country' => 'GH', 'state' => '', 'city' => 'kumasi' ] )['state'] );
		self::assertSame( '', $this->map()->translate( [ 'country' => 'GH', 'state' => '', 'city' => 'Elsewhere' ] )['state'] );
		self::assertSame( 'AA', $this->map()->translate( [ 'country' => 'GH', 'state' => 'AA', 'city' => 'Kumasi' ] )['state'] );
	}

	public function test_a_town_without_a_region_gets_no_key_from_a_namesake(): void {
		$out = $this->canonicalizer()->canonicalize( [ 'country' => 'GH', 'state' => 'GHMAMPONG', 'city' => '', 'address_1' => '1 High Street' ] );

		self::assertSame( [ '', 'Mampong', '' ], [ $out['state'], $out['city'], $out['canonical_location_key'] ] );
	}

	/** @return array<string, array{string, string, string, ?string}> */
	public static function choices(): array {
		return [
			'the same town'                       => [ 'AA', 'Accra', 'GHACCRA', 'Accra' ],
			'the same town by another name'       => [ 'AA', 'Adenta', 'GHADENTA_EAST', 'Adenta' ],
			'a region, and a town in it'          => [ 'AA', '', 'GHTEMA', 'Tema' ],
			'a small place, and a town near it'   => [ 'AA', 'Prampram', 'GHTEMA', 'Prampram' ],
			'an unmatched city of the same name'  => [ 'AH', 'Mampong', 'GHMAMPONG', 'Mampong' ],
			'another listed town in the region'   => [ 'AA', 'Accra', 'GHTEMA', null ],
			'that town by another name'           => [ 'AA', 'Adenta', 'GHTEMA', null ],
			'a town in another region'            => [ 'AA', 'Accra', 'GHKUMASI', null ],
			'a small place, and another region'   => [ 'AA', 'Prampram', 'GHKUMASI', null ],
			'a region, and a town outside it'     => [ 'AA', '', 'GHKUMASI', null ],
			'an unmatched city of another name'   => [ 'AH', 'Kumasi', 'GHMAMPONG', null ],
		];
	}

	#[DataProvider( 'choices' )]
	public function test_which_checkout_city_fits_the_chosen_place( string $region, string $town, string $code, ?string $delivered_to ): void {
		$chosen  = MatchingLocation::fromInput( [ 'country' => 'GH', 'state' => $region, 'city' => $town ] );
		$address = MatchingLocation::fromInput( $this->canonicalizer()->canonicalize( [ 'country' => 'GH', 'state' => $code, 'city' => 'left over', 'address_1' => '1 High Street' ] ) );

		self::assertSame( $delivered_to, $chosen->narrowedTo( $this->map()->settle( $chosen, $address ) )?->city );
	}

	public function test_staff_corrections_win_and_can_be_taken_back(): void {
		$map = $this->map();
		$map->save( 'GH', [ 'GHMAMPONG' => [ 'region' => 'EP', 'town' => ' Mampong  Akuapem ' ], 'UNKNOWN' => [ 'region' => 'EP', 'town' => 'x' ], 'GHTEMA' => [ 'region' => 'nowhere', 'town' => 'Tema' ] ] );

		self::assertSame( [ 'label' => 'Mampong', 'region' => 'EP', 'town' => 'Mampong Akuapem', 'source' => 'staff' ], $map->entries( 'GH' )['GHMAMPONG'] );
		self::assertSame( [ 'GH' => [ 'GHMAMPONG' => [ 'region' => 'EP', 'town' => 'Mampong Akuapem' ] ] ], get_option( CheckoutRegionMap::OPTION ) );

		$map->save( 'GH', [ 'GHMAMPONG' => [ 'region' => '', 'town' => 'Mampong' ] ] );
		self::assertSame( '', $map->entries( 'GH' )['GHMAMPONG']['source'] );
	}

	public function test_the_form_gets_a_code_it_can_accept(): void {
		$posted = function ( string $region, string $town ): array {
			$policy  = new CheckoutAddressPolicy( new FeatureFlags(), new Requirements(), null, $this->map() );
			$address = DeliveryAddress::fromInput( [ 'country' => 'GH', 'state' => $region, 'city' => $town, 'address_1' => '1 High Street' ] );
			$line    = PerItemContextFixtures::cartItem( [ 'product_id' => 9, 'variation_id' => 0, 'fulfilment_choice' => 'delivery', 'fulfilment_availability' => 'in_store', 'delivery_offer_id' => 1, 'contract_version' => '1', 'display_key' => 'in_store:delivery:1' ], CustomerCartContext::delivery( 1, $address->matching, $address ) );

			return $policy->align_posted_shipping( [ 'shipping_state' => 'GHTEMA' ], [ 'a' => $line ] );
		};

		self::assertSame( 'GHACCRA', $posted( 'AA', 'Accra' )['shipping_state'] );
		self::assertSame( 'GHTEMA', $posted( 'AA', 'Prampram' )['shipping_state'], 'The customer\'s own pick stays where the list has no entry for the place.' );

		$this->checkout_offers( [ 'AA' => 'Greater Accra', 'AH' => 'Ashanti' ] );
		self::assertSame( 'AA', $posted( 'AA', 'Accra' )['shipping_state'] );
	}

	public function test_everything_else_keeps_working_with_real_regions(): void {
		self::assertSame( 'Greater Accra', ( new WooCommerceStateCatalog() )->states_for_country( 'GH' )['AA'] );
		self::assertSame( 'Greater Accra', LocationNormalizer::stateLabel( 'GH', 'AA' ) );
		self::assertSame( 'Kumasi', LocationNormalizer::stateLabel( 'GH', 'GHKUMASI' ), 'An order may hold the code itself.' );
		self::assertSame( 'AH', LocationNormalizer::state( 'GH', 'Ashanti' ) );
		self::assertSame( 'Region', GeographyAdminLabels::administrative_area_label( 'GH' ), 'The other plugin calls the field "City".' );
	}

	/** @param array<string, string> $states */
	#[DataProvider( 'towns' )]
	public function test_a_town_is_only_called_misplaced_when_there_is_no_doubt( string $town, string $state, string $region ): void {
		$listed = [
			'accra'       => [ 'greater accra', 'western north' ],
			'kumasi'      => [ 'ashanti', 'central', 'western' ],
			'obuasi'      => [ 'ashanti', 'greater accra' ],
			'mampong'     => [ 'ashanti', 'eastern' ],
			'nyanyano'    => [ 'central' ],
			'ningo'       => [ 'eastern' ],
			'sunyani'     => [ 'bono' ],
			'damongo'     => [ 'savannah' ],
		];
		$this->checkout_offers( [ 'AA' => 'Greater Accra', 'AH' => 'Ashanti', 'BA' => 'Brong-Ahafo', 'BO' => 'Bono', 'CP' => 'Central', 'EP' => 'Eastern', 'NP' => 'Northern', 'SV' => 'Savannah', 'WP' => 'Western' ] );
		$map = new CheckoutRegionMap( null, static fn ( string $country, string $name, bool $within ): array => match ( true ) {
			'GH' !== $country => [],
			$within => in_array( $name, [ 'ningo', 'kumasi' ], true ) ? [ 'greater accra' ] : [],
			default => $listed[ $name ] ?? [],
		} );

		self::assertSame( $region, $map->town_elsewhere( MatchingLocation::fromInput( [ 'country' => 'GH', 'state' => $state, 'city' => $town ] ) ) );
	}

	/** @return iterable<string, array{string, string, string}> */
	public static function towns(): iterable {
		yield 'Kumasi in Greater Accra' => [ 'Kumasi', 'AA', 'Ashanti' ];
		yield 'capitals and spaces' => [ '  KUMASI ', 'AA', 'Ashanti' ];
		yield 'Accra in Ashanti' => [ 'Accra', 'AH', 'Greater Accra' ];
		yield 'a small town that one other region has' => [ 'Nyanyano', 'AA', 'Central' ];
		yield 'right' => [ 'Kumasi', 'AH', '' ];
		yield 'the region of the address has a place of that name' => [ 'Kumasi', 'CP', '' ];
		yield 'the same with a city elsewhere' => [ 'Obuasi', 'AA', '' ];
		yield 'a small name that two others share' => [ 'Mampong', 'AA', '' ];
		yield 'a small name that is part of a longer one there' => [ 'Ningo', 'AA', '' ];
		yield 'not on the list' => [ 'School Junction', 'AA', '' ];
		yield 'a spelling that nobody listed' => [ 'Kumassi', 'AA', '' ];
		yield 'the old name of a divided region' => [ 'Sunyani', 'BA', '' ];
		yield 'a region that was part of the other' => [ 'Damongo', 'NP', '' ];
		yield 'no region' => [ 'Kumasi', '', '' ];
		yield 'no town' => [ '', 'AA', '' ];
	}

	private function checkout_offers( array $states, string $country = 'GH' ): void {
		$countries = new class( $country, $states ) {
			/** @param array<string, string> $states */
			public function __construct( private string $country, private array $states ) {
			}

			/** @return array<string, string> */
			public function get_states( string $country ): array {
				return $country === $this->country ? $this->states : [];
			}

			/** @return array<string, string> */
			public function get_shipping_countries(): array {
				return [ 'GH' => 'Ghana', 'KE' => 'Kenya' ];
			}

			/** @return array<string, array<string, array<string, string>>> */
			public function get_country_locale(): array {
				return [ 'GH' => [ 'state' => [ 'label' => 'City' ] ] ];
			}
		};
		$GLOBALS['cetech_de_test_wc'] = new class( $countries ) {
			public function __construct( public object $countries ) {
			}

			public function plugin_path(): string {
				return dirname( __DIR__, 2 ) . '/Fixtures/woocommerce';
			}
		};
	}

	private function resolver(): CanonicalLocationResolver {
		$packs = new InMemoryGeographyPackRepository();
		$packs->save( [ 'country_code' => 'GH', 'provider' => 'geonames', 'dataset_name' => 'gazetteer', 'status' => 'ready', 'checksum' => 'x' ] );

		return new CanonicalLocationResolver( $this->geo->locations, $this->geo->locations, $packs );
	}

	private function map(): CheckoutRegionMap {
		return new CheckoutRegionMap( $this->resolver() );
	}

	private function canonicalizer(): CheckoutAddressCanonicalizer {
		return new CheckoutAddressCanonicalizer( $this->resolver(), new WooCommerceStateCatalog(), $this->map() );
	}
}
