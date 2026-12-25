<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Geography;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrder;
use CetechDeliveryEngine\Application\Destination\ServedPlaces;
use CetechDeliveryEngine\Application\Geography\CanonicalLocationResolver;
use CetechDeliveryEngine\Application\Geography\StorefrontGeographyEndpoint;
use CetechDeliveryEngine\Domain\Enum\GeographyLocationType;
use CetechDeliveryEngine\Domain\Enum\GeographyPackStatus;
use CetechDeliveryEngine\Domain\Enum\GeographyProvider;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocation;
use CetechDeliveryEngine\Tests\Support\GhanaGeographyFixture;
use CetechDeliveryEngine\Tests\Support\InMemoryCoverageGroupRepository;
use CetechDeliveryEngine\Tests\Support\InMemoryGeographyPackRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationRuleRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationZoneRepository;
use PHPUnit\Framework\TestCase;

final class ServedPlacesTest extends TestCase {

	private GhanaGeographyFixture $geo;

	private InMemoryDestinationZoneRepository $zones;

	private InMemoryDestinationRuleRepository $rules;

	private InMemoryCoverageGroupRepository $groups;

	protected function setUp(): void {
		parent::setUp();
		$this->geo    = new GhanaGeographyFixture();
		$this->zones  = new InMemoryDestinationZoneRepository();
		$this->rules  = new InMemoryDestinationRuleRepository();
		$this->groups = new InMemoryCoverageGroupRepository();
	}

	protected function tearDown(): void {
		FeeAfterOrder::install( null );
		unset( $GLOBALS['cetech_de_test_wc'] );
		parent::tearDown();
	}

	public function test_a_whole_region_and_one_town_list_only_what_they_cover(): void {
		$this->cover( $this->area(), $this->geo->greater_accra );
		$this->cover( $this->area(), $this->geo->ashanti, 'selected_descendants', [ [ $this->geo->kumasi, 'include' ] ] );
		$served = $this->served();

		self::assertSame( [ 'GH' ], $served->countries() );
		$scope = $served->scope( 'gh' );
		self::assertNotNull( $scope );
		self::assertTrue( $scope->contains( $this->geo->tema ) );
		self::assertTrue( $scope->contains( $this->geo->kumasi ) );
		self::assertFalse( $scope->contains( $this->geo->ejisu ) );
		self::assertTrue( $scope->touches( $this->geo->ashanti ), 'A region with one served town is listed.' );
		self::assertFalse( $scope->contains( $this->geo->ashanti ) );
	}

	public function test_an_excepted_town_is_not_listed(): void {
		$this->cover( $this->area(), $this->geo->greater_accra, 'entire_except', [ [ $this->geo->ada_foah, 'exclude' ] ] );
		$scope = $this->served()->scope( 'GH' );

		self::assertNotNull( $scope );
		self::assertTrue( $scope->contains( $this->geo->accra ) );
		self::assertFalse( $scope->contains( $this->geo->ada_foah ) );
	}

	public function test_a_whole_country_area_limits_no_region_or_town(): void {
		$this->cover( $this->area(), $this->geo->ghana );

		self::assertSame( [ 'GH' ], $this->served()->countries() );
		self::assertNull( $this->served()->scope( 'GH' ) );
	}

	public function test_an_area_by_country_code_lists_the_country_only(): void {
		$this->cover( $this->area(), $this->geo->greater_accra );
		$this->rule( $this->area(), 'country', 'GH' );

		self::assertSame( [ 'GH' ], $this->served()->countries() );
		self::assertNull( $this->served()->scope( 'GH' ), 'The text rule may match any town.' );
	}

	public function test_the_list_is_not_limited_when_an_area_can_match_anywhere(): void {
		$this->cover( $this->area(), $this->geo->greater_accra );
		self::assertSame( [ 'GH' ], $this->served()->countries() );

		$this->area( true );
		self::assertNull( $this->served()->countries() );
	}

	public function test_the_list_is_not_limited_without_a_country_or_an_area(): void {
		self::assertNull( $this->served()->countries() );

		$this->rule( $this->area(), 'city', 'Accra' );
		self::assertNull( $this->served()->countries() );
	}

	public function test_an_inactive_area_is_not_served(): void {
		$this->cover( $this->area(), $this->geo->greater_accra );
		$this->cover( $this->area( false, 'inactive' ), $this->geo->ashanti );
		$scope = $this->served()->scope( 'GH' );

		self::assertNotNull( $scope );
		self::assertFalse( $scope->touches( $this->geo->ashanti ) );
	}

	public function test_offered_and_default_country_follow_the_shop(): void {
		$this->cover( $this->area(), $this->geo->greater_accra );
		$this->shop( 'NG', [ 'GH', 'NG' ] );
		self::assertSame( [ 'GH' ], $this->served()->offered_countries() );
		self::assertSame( 'GH', $this->served()->default_country(), 'The only country offered is the default.' );

		$this->area( true );
		self::assertSame( [ 'GH', 'NG' ], $this->served()->offered_countries() );
		self::assertSame( 'NG', $this->served()->default_country() );

		$this->shop( 'US', [ 'GH', 'NG' ] );
		self::assertSame( '', $this->served()->default_country(), 'A country the shop does not ship to is never the default.' );
	}

	public function test_the_endpoint_filters_only_when_asked(): void {
		$this->cover( $this->area(), $this->geo->greater_accra );
		$this->cover( $this->area(), $this->geo->ashanti, 'selected_descendants', [ [ $this->geo->kumasi, 'include' ] ] );
		$endpoint = $this->endpoint();

		self::assertSame( [ 'Ejisu', 'Kumasi', 'Mampong' ], self::names( $endpoint->search_result( 'GH', 'loc-ah', '' ) ) );
		self::assertSame( [ 'Kumasi' ], self::names( $endpoint->search_result( 'GH', 'loc-ah', '', 1, '', true ) ) );
		self::assertSame( [], self::names( $endpoint->search_result( 'GH', '', 'Ejisu', 1, '', true ) ) );
	}

	public function test_every_place_stays_listed_where_the_fee_can_be_agreed_after_the_order(): void {
		$this->cover( $this->area(), $this->geo->greater_accra );
		FeeAfterOrder::install( static fn (): bool => true, static fn (): array => [ 'GH', 'TG' ] );

		self::assertSame( [ 'GH', 'TG' ], $this->served()->countries() );
		self::assertNull( $this->served()->scope( 'gh' ) );
		self::assertSame( [ 'Ejisu', 'Kumasi', 'Mampong' ], self::names( $this->endpoint()->search_result( 'GH', 'loc-ah', '', 1, '', true ) ) );

		FeeAfterOrder::install( static fn (): bool => true, static fn (): array => [ 'TG' ] );
		self::assertNotNull( $this->served()->scope( 'GH' ), 'Only the chosen countries.' );
	}

	public function test_a_town_found_without_a_region_names_its_region(): void {
		$this->cover( $this->area(), $this->geo->greater_accra );
		$town = $this->endpoint()->search_result( 'GH', '', 'Tema', 1, '', true )['items'][0] ?? [];

		self::assertSame( 'loc-tema', $town['key'] ?? '' );
		self::assertSame( 'loc-ga', $town['region']['key'] ?? '' );
		self::assertSame( 'AA', $town['region']['code'] ?? '' );
	}

	public function test_a_region_without_towns_is_left_out_when_others_have_towns(): void {
		$this->geo->locations->seed( 'GH', GeographyLocationType::Administrative, 'Brong-Ahafo', $this->geo->ghana->id, 1, 'loc-ba' );
		$this->cover( $this->area(), $this->geo->ghana );

		self::assertSame( [ 'Ashanti', 'Brong-Ahafo', 'Greater Accra' ], self::names( $this->endpoint()->children_result( 'GH' ) ) );
		$served = $this->endpoint()->children_result( 'GH', '', '', 1, true );
		self::assertSame( [ 'Ashanti', 'Greater Accra' ], self::names( $served ) );
		self::assertTrue( $served['has_pack'] );

		$without_pack = $this->endpoint( false )->children_result( 'GH', '', '', 1, true );
		self::assertContains( 'Brong-Ahafo', self::names( $without_pack ), 'Without a town list, regions are all there is.' );
		self::assertFalse( $without_pack['has_pack'] );
	}

	/**
	 * @param array<string, mixed> $result
	 *
	 * @return list<string>
	 */
	private static function names( array $result ): array {
		$names = array_column( $result['items'], 'name' );
		sort( $names );

		return $names;
	}

	private function served(): ServedPlaces {
		return new ServedPlaces( $this->zones, $this->rules, $this->groups, $this->geo->locations );
	}

	private function endpoint( bool $with_pack = true ): StorefrontGeographyEndpoint {
		$packs = new InMemoryGeographyPackRepository();
		if ( $with_pack ) {
			$packs->save(
				[
					'country_code' => 'GH',
					'provider'     => GeographyProvider::GeoNames->value,
					'dataset_name' => 'gazetteer',
					'status'       => GeographyPackStatus::Ready->value,
					'checksum'     => 'abc',
				]
			);
		}

		return new StorefrontGeographyEndpoint(
			$this->geo->locations,
			new CanonicalLocationResolver( $this->geo->locations, $this->geo->locations ),
			$packs,
			$this->geo->locations,
			served: $this->served()
		);
	}

	private function area( bool $fallback = false, string $status = 'active' ): int {
		return $this->zones->save(
			[
				'code'        => 'area-' . ( $this->zones->count_all() + 1 ),
				'status'      => $status,
				'is_fallback' => $fallback ? 1 : 0,
			]
		);
	}

	/**
	 * @param list<array{0: CanonicalLocation, 1: string}> $members
	 */
	private function cover( int $zone_id, CanonicalLocation $root, string $mode = 'entire_area', array $members = [] ): void {
		$this->groups->save_group(
			[
				'zone_id'          => $zone_id,
				'root_location_id' => $root->id,
				'coverage_mode'    => $mode,
				'members'          => array_map( static fn ( array $member ): array => [ 'location_id' => $member[0]->id, 'membership' => $member[1] ], $members ),
			]
		);
	}

	private function rule( int $zone_id, string $type, string $value ): void {
		$this->rules->replaceForZone( $zone_id, [ [ 'rule_type' => $type, 'operator' => 'equals', 'rule_value' => $value ] ] );
	}

	/**
	 * @param list<string> $ships_to
	 */
	private function shop( string $base, array $ships_to ): void {
		$countries                    = new class( $base, $ships_to ) {
			/** @param list<string> $ships_to */
			public function __construct( private string $base, private array $ships_to ) {
			}

			public function get_base_country(): string {
				return $this->base;
			}

			/** @return array<string, string> */
			public function get_shipping_countries(): array {
				return array_combine( $this->ships_to, $this->ships_to );
			}
		};
		$GLOBALS['cetech_de_test_wc'] = (object) [ 'countries' => $countries ];
	}
}
