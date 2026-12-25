<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Geography;

use CetechDeliveryEngine\Application\Geography\GeoNamesPackImporter;
use CetechDeliveryEngine\Application\Geography\GeoNamesPackPreflight;
use CetechDeliveryEngine\Application\Geography\GeographyPackService;
use CetechDeliveryEngine\Application\Geography\GeographyPackSource;
use CetechDeliveryEngine\Application\Geography\WooCommerceGeographyBootstrap;
use CetechDeliveryEngine\Domain\Enum\GeographyPackStatus;
use CetechDeliveryEngine\Domain\Enum\GeographyProvider;
use CetechDeliveryEngine\Tests\Support\CetechPlacesFile as File;
use CetechDeliveryEngine\Tests\Support\InMemoryCanonicalLocationRepository;
use CetechDeliveryEngine\Tests\Support\InMemoryGeographyPackRepository;
use PHPUnit\Framework\TestCase;

final class GeographyPackSourceTest extends TestCase {

	/** @var list<string> */
	private array $files = [];

	protected function tearDown(): void {
		array_map( 'unlink', array_filter( $this->files, 'is_file' ) );
		parent::tearDown();
	}

	public function test_an_uploaded_file_is_recognised_by_its_ids(): void {
		self::assertSame( GeographyProvider::CetechPlaces, GeographyPackSource::detect( $this->cetech_file() ) );
		self::assertSame( GeographyProvider::CetechPlaces, GeographyPackSource::detect( $this->file( [ File::town( 'GH-AA-00001', 'Osu', 'AA', '7' ) ] ) ) );
		self::assertSame( GeographyProvider::GeoNames, GeographyPackSource::detect( $this->file( [ File::geonames( '2306104', 'Accra', 'PPLC', '01' ) ] ) ) );
		self::assertSame( GeographyProvider::GeoNames, GeographyPackSource::detect( '/does/not/exist' ) );
	}

	public function test_the_cetech_file_passes_the_check_before_an_import(): void {
		self::assertTrue( ( new GeoNamesPackPreflight() )->validate( $this->cetech_file(), 'GH' )['ok'] );
		self::assertSame( 'wrong_country', ( new GeoNamesPackPreflight() )->validate( $this->cetech_file(), 'NG' )['error'] );
	}

	public function test_the_version_is_the_release_date_of_the_list(): void {
		[ $service ] = $this->service();

		self::assertSame( '2026-12-23.abcdefabcdef', $service->dataset_version( $this->cetech_file(), 'abcdefabcdef0123' ) );
	}

	public function test_file_cleanup_leaves_the_other_list_alone(): void {
		[ $service, $packs ] = $this->service();
		$dir                 = sys_get_temp_dir() . '/cetech-packs-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir );
		$pack = $packs->save( [ 'country_code' => 'GH', 'provider' => GeographyProvider::CetechPlaces->value, 'status' => GeographyPackStatus::Importing->value ] );
		foreach ( [ 'GH.geonames-GH-1-aa.111.txt', 'GH.cetech_places-GH-2-old.222.txt' ] as $name ) {
			$this->files[] = $dir . '/' . $name;
			touch( $dir . '/' . $name );
		}

		self::assertSame( 1, $service->cleanup_abandoned_generation_files( $pack, 'cetech_places:GH:2:old', $dir ) );
		self::assertFileExists( $dir . '/GH.geonames-GH-1-aa.111.txt' );
		self::assertFileDoesNotExist( $dir . '/GH.cetech_places-GH-2-old.222.txt' );
		unlink( $dir . '/GH.geonames-GH-1-aa.111.txt' );
		rmdir( $dir );
	}

	/**
	 * @return array{GeographyPackService,InMemoryGeographyPackRepository}
	 */
	private function service(): array {
		$locations = new InMemoryCanonicalLocationRepository();
		$packs     = new InMemoryGeographyPackRepository();
		$bootstrap = new WooCommerceGeographyBootstrap( $locations, $locations, $locations );

		return [ new GeographyPackService( $packs, new GeoNamesPackImporter( $locations, $locations, $locations, $packs, $bootstrap ), $bootstrap ), $packs ];
	}

	private function cetech_file(): string {
		return $this->file( [ File::region( 'AA', 'Greater Accra' ), File::town( 'GH-AA-00001', 'Osu', 'AA', '' ) ] );
	}

	/**
	 * @param list<string> $lines
	 */
	private function file( array $lines ): string {
		$file          = File::write( $lines );
		$this->files[] = $file;

		return $file;
	}
}
