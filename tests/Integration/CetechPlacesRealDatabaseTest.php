<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Integration;

use CetechDeliveryEngine\Application\Geography\GeoNamesPackImporter;
use CetechDeliveryEngine\Application\Geography\GeographyPackService;
use CetechDeliveryEngine\Application\Geography\LocalPlaceNames;
use CetechDeliveryEngine\Application\Geography\WooCommerceGeographyBootstrap;
use CetechDeliveryEngine\Domain\Enum\CoverageMembership;
use CetechDeliveryEngine\Domain\Enum\CoverageMode;
use CetechDeliveryEngine\Domain\Enum\GeographyLocationType;
use CetechDeliveryEngine\Domain\Enum\GeographyPackStatus;
use CetechDeliveryEngine\Domain\Enum\GeographyProvider;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocation;
use CetechDeliveryEngine\Infrastructure\Persistence\CoverageSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\GeographySchema;
use CetechDeliveryEngine\Infrastructure\Persistence\TableNames;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbCanonicalLocationRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbCoverageGroupRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbGeographyPackRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbLocationAliasRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbLocationUseReader;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbProviderMappingRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbStaffPlaceNameStore;
use CetechDeliveryEngine\Tests\Support\CetechPlacesFile as File;
use CetechDeliveryEngine\Tests\Support\RealMysqliWpdb;
use PHPUnit\Framework\TestCase;

/**
 * CETECH's place list installed in a shop that already has GeoNames places and Delivery Areas.
 *
 * @group cetech-places-real-db
 */
final class CetechPlacesRealDatabaseTest extends TestCase {

	private WpdbCanonicalLocationRepository $locations;

	private WpdbLocationAliasRepository $aliases;

	private WpdbProviderMappingRepository $mappings;

	private WpdbGeographyPackRepository $packs;

	private WpdbCoverageGroupRepository $areas;

	private GeoNamesPackImporter $importer;

	private GeographyPackService $service;

	private LocalPlaceNames $names;

	/** @var list<string> */
	private array $files = [];

	protected function setUp(): void {
		parent::setUp();
		$wpdb = RealMysqliWpdb::try_connect();
		if ( ! $wpdb instanceof RealMysqliWpdb ) {
			self::fail( 'BLOCKED BY TEST DEPENDENCY: isolated MySQL/MariaDB is not reachable.' );
		}
		$GLOBALS['wpdb']                   = $wpdb;
		$GLOBALS['cetech_de_test_options'] = [];
		$GLOBALS['cetech_de_test_wc']      = (object) [
			'countries' => new class() {
				public function get_countries(): array {
					return [ 'GH' => 'Ghana' ];
				}
				public function get_states( string $country ): array {
					unset( $country );

					return [ 'AA' => 'Greater Accra', 'BA' => 'Brong-Ahafo', 'BE' => 'Bono East', 'EP' => 'Eastern' ];
				}
			},
		];
		foreach ( array_merge( GeographySchema::SUFFIXES, CoverageSchema::SUFFIXES ) as $suffix ) {
			$wpdb->query( 'DROP TABLE IF EXISTS `' . TableNames::for( $suffix ) . '`' );
		}
		foreach ( GeographySchema::create_table_statements( $wpdb->get_charset_collate() ) + CoverageSchema::create_table_statements( $wpdb->get_charset_collate() ) as $sql ) {
			self::assertNotFalse( $wpdb->query( $sql ), $wpdb->last_error );
		}

		$this->locations = new WpdbCanonicalLocationRepository();
		$this->aliases   = new WpdbLocationAliasRepository( $this->locations );
		$this->mappings  = new WpdbProviderMappingRepository();
		$this->packs     = new WpdbGeographyPackRepository();
		$this->areas     = new WpdbCoverageGroupRepository();
		$bootstrap       = new WooCommerceGeographyBootstrap( $this->locations, $this->aliases, $this->mappings );
		$this->importer  = new GeoNamesPackImporter( $this->locations, $this->aliases, $this->mappings, $this->packs, $bootstrap, location_uses: new WpdbLocationUseReader() );
		$this->service   = new GeographyPackService( $this->packs, $this->importer, $bootstrap );
		$this->names     = new LocalPlaceNames( $this->locations, $this->aliases, new WpdbStaffPlaceNameStore( $this->aliases, $this->locations ), $this->service );

		$this->import(
			GeographyProvider::GeoNames,
			[
				File::geonames( '1', 'Greater Accra Region', 'ADM1', '01' ),
				File::geonames( '2', 'Eastern Region', 'ADM1', '05' ),
				File::geonames( '3', 'Brong-Ahafo', 'ADM1', '03' ),
				File::geonames( '10', 'Accra Metropolitan', 'ADM2', '01', '001' ),
				File::geonames( '100', 'Bubiashie', 'PPL', '01', '001' ),
				File::geonames( '101', 'Oshiyie', 'PPL', '01' ),
				File::geonames( '200', 'Techiman', 'PPL', '03' ),
				File::geonames( '201', 'Kintampo', 'PPL', '03' ),
				File::geonames( '300', 'Koforidua', 'PPL', '05' ),
			]
		);
	}

	protected function tearDown(): void {
		array_map( 'unlink', array_filter( $this->files, 'is_file' ) );
		unset( $GLOBALS['wpdb'], $GLOBALS['cetech_de_test_wc'] );
		parent::tearDown();
	}

	public function test_places_are_corrected_and_keep_their_identity(): void {
		$bubuashie = $this->by_geonames( '100' );
		$techiman  = $this->by_geonames( '200' );
		$accra     = $this->region( 'AA' );
		$this->import_cetech();

		$after = $this->by_geonames( '100' );
		self::assertSame( [ $bubuashie->id, $bubuashie->location_key ], [ $after->id, $after->location_key ] );
		self::assertSame( 'Bubuashie', $after->canonical_name );
		self::assertSame( $after->id, $this->aliases->find_exact( 'GH', 'bubiashie', $accra->id )?->id );
		self::assertSame( 'Accra Metropolitan District, Greater Accra', $this->locations->display_breadcrumb( $after ) );
		self::assertSame( $after->id, $this->mappings->find_location_id( GeographyProvider::CetechPlaces, 'GH-AA-00001' ) );

		$after = $this->by_geonames( '200' );
		self::assertSame( [ $techiman->id, $techiman->location_key ], [ $after->id, $after->location_key ] );
		self::assertSame( 'Techiman Municipal District, Bono East', $this->locations->display_breadcrumb( $after ) );
	}

	public function test_regions_stay_one_each_after_a_pack_renamed_them(): void {
		self::assertSame( 'Greater Accra Region', $this->region( 'AA' )->canonical_name );
		$before = $this->region( 'AA' )->id;
		$this->import_cetech();
		$this->import_cetech( [ File::town( 'GH-AA-00009', 'Labone', 'AA', '7' ) ] );

		self::assertSame( [ $before, 'Greater Accra' ], [ $this->region( 'AA' )->id, $this->region( 'AA' )->canonical_name ] );
		$names = array_map( static fn ( CanonicalLocation $region ): string => $region->canonical_name, $this->regions() );
		sort( $names );
		self::assertSame( [ 'Bono East', 'Brong-Ahafo', 'Eastern', 'Greater Accra' ], $names );
	}

	public function test_a_town_never_leaves_a_region_that_a_delivery_area_uses(): void {
		$old = $this->region( 'BA' );
		$this->area( $old->id, CoverageMode::EntireArea );
		$this->import_cetech();

		$techiman = $this->by_geonames( '200' );
		self::assertTrue( str_starts_with( $techiman->ancestry_path, $old->ancestry_path ) );
		self::assertSame( $techiman->id, $this->mappings->find_location_id( GeographyProvider::CetechPlaces, 'GH-BE-00001' ) );
	}

	public function test_a_typed_name_still_finds_the_town_that_a_delivery_area_selects(): void {
		$koforidua = $this->by_geonames( '300' );
		$this->area( $this->region( 'EP' )->id, CoverageMode::SelectedDescendants, [ $koforidua->id ] );
		$this->import_cetech();

		self::assertSame( $koforidua->id, $this->locations->find_unique_exact_descendant( 'GH', $this->region( 'EP' )->id, 'koforidua', GeographyLocationType::Locality )?->id );
		self::assertNull( $this->mappings->find_location_id( GeographyProvider::CetechPlaces, 'GH-EP-00002' ) );
	}

	public function test_a_place_with_an_open_question_is_not_moved_or_renamed(): void {
		$before = $this->by_geonames( '201' );
		$this->import_cetech();
		$after = $this->by_geonames( '201' );

		self::assertSame( [ 'Kintampo', $before->ancestry_path ], [ $after->canonical_name, $after->ancestry_path ] );
		self::assertSame( $after->id, $this->mappings->find_location_id( GeographyProvider::CetechPlaces, 'GH-BE-00002' ) );
	}

	public function test_names_from_staff_survive_an_import_and_can_be_removed(): void {
		$place = $this->by_geonames( '100' );
		self::assertSame( '', $this->names->add( $place->id, '  Bubu   Junction ' ) );
		self::assertSame( '', $this->names->add( $place->id, 'Bubus' ) );
		self::assertStringContainsString( 'already has', $this->names->add( $place->id, 'BUBUS' ) );
		self::assertStringContainsString( 'Bubiashie', $this->names->add( $this->by_geonames( '101' )->id, 'bubu junction' ) );
		self::assertStringContainsString( 'letters', $this->names->add( $place->id, '123' ) );
		$this->import_cetech();

		$found = $this->names->search( 'GH', 'bubu j' );
		self::assertSame( [ $place->id ], array_column( $found, 'id' ) );
		self::assertSame( [ 'Bubu Junction', 'Bubus' ], $found[0]['staff_names'] );
		self::assertContains( 'Bubiashie', $found[0]['other_names'] );
		self::assertSame( $place->id, $this->aliases->find_exact( 'GH', 'bubu junction', $this->region( 'AA' )->id )?->id );

		self::assertFalse( $this->names->remove( $place->id, 'Bubiashie' ) );
		self::assertTrue( $this->names->remove( $place->id, 'Bubus' ) );
		self::assertSame( [ 'Bubu Junction' ], $this->names->search( 'GH', 'bubuashie' )[0]['staff_names'] );
	}

	public function test_geonames_cannot_undo_the_list(): void {
		self::assertSame( '', $this->service->source_problem( 'GH', GeographyProvider::CetechPlaces ) );
		$this->import_cetech();
		self::assertStringContainsString( 'CETECH place list', $this->service->source_problem( 'GH', GeographyProvider::GeoNames ) );
		self::assertSame( '', $this->service->source_problem( 'NG', GeographyProvider::GeoNames ) );
		self::assertSame( '', $this->service->source_problem( 'GH', GeographyProvider::CetechPlaces ) );
	}

	/**
	 * @param list<string> $more
	 */
	private function import_cetech( array $more = [] ): void {
		$this->import(
			GeographyProvider::CetechPlaces,
			array_merge(
				[
					File::region( 'AA', 'Greater Accra' ),
					File::region( 'BE', 'Bono East' ),
					File::region( 'EP', 'Eastern' ),
					File::district( 'AA', '7', 'Accra Metropolitan District' ),
					File::district( 'BE', '8', 'Techiman Municipal District' ),
					File::district( 'EP', '9', 'New Juaben South Municipal District' ),
					File::district( 'EP', '10', 'Suhum Municipal District' ),
					File::town( 'GH-AA-00001', 'Bubuashie', 'AA', '7', '100', 'confirmed', 'Bubus' ),
					File::town( 'GH-BE-00001', 'Techiman', 'BE', '8', '999,200' ),
					File::town( 'GH-EP-00001', 'Koforidua', 'EP', '9', '300' ),
					File::town( 'GH-EP-00002', 'Koforidua', 'EP', '10', '', 'draft' ),
					File::town( 'GH-BE-00002', 'Kintampo North', 'BE', '8', '201', 'needs_check' ),
				],
				$more
			)
		);
	}

	/**
	 * @param list<string> $lines
	 */
	private function import( GeographyProvider $provider, array $lines ): void {
		$file          = File::write( $lines );
		$this->files[] = $file;
		$pack          = $this->importer->ensure_pack( 'GH', $file, $provider );
		$pack          = $this->importer->begin_dataset( $pack, $file, (string) hash_file( 'sha256', $file ), 'test' );
		$status        = '';
		for ( $i = 0; $i < 40 && GeographyPackStatus::Ready->value !== $status; $i++ ) {
			$status = (string) $this->importer->import_batch( $pack, $file, 50 )['status'];
			$pack   = $this->packs->find_by_id( $pack->id );
			self::assertNotNull( $pack );
		}
		self::assertSame( GeographyPackStatus::Ready->value, $status, $pack->last_error );
	}

	private function by_geonames( string $id ): CanonicalLocation {
		$location = $this->locations->find_by_id( (int) $this->mappings->find_location_id( GeographyProvider::GeoNames, $id ) );
		self::assertNotNull( $location );

		return $location;
	}

	private function region( string $code ): CanonicalLocation {
		$location = $this->locations->find_by_id( (int) $this->mappings->find_location_id( GeographyProvider::WooCommerce, 'GH:' . $code ) );
		self::assertNotNull( $location );

		return $location;
	}

	/**
	 * @return list<CanonicalLocation>
	 */
	private function regions(): array {
		$country = $this->locations->find_country( 'GH' );
		self::assertNotNull( $country );

		return $this->locations->list_children( $country->id, GeographyLocationType::Administrative, 250 );
	}

	/**
	 * @param list<int> $selected
	 */
	private function area( int $root_id, CoverageMode $mode, array $selected = [] ): void {
		$this->areas->replace_for_zone(
			1,
			[
				[
					'root_location_id' => $root_id,
					'coverage_mode'    => $mode->value,
					'status'           => RecordStatus::Active->value,
					'members'          => array_map(
						static fn ( int $id ): array => [ 'location_id' => $id, 'membership' => CoverageMembership::Include->value ],
						$selected
					),
				],
			]
		);
	}
}
