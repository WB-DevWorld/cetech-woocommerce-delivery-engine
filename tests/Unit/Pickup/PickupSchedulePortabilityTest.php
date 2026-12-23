<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Pickup;

use CetechDeliveryEngine\Application\Bulk\Portability\ConfigImportConflictMode;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationExporter;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationImporter;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationPackage;
use CetechDeliveryEngine\Domain\Pickup\PickupSchedule;
use CetechDeliveryEngine\Tests\Support\ImportStores\ImportLogisticsStore;
use CetechDeliveryEngine\Tests\Support\ImportStores\ImportOfferStore;
use CetechDeliveryEngine\Tests\Support\ImportStores\ImportOriginStore;
use CetechDeliveryEngine\Tests\Support\ImportStores\ImportPickupStore;
use CetechDeliveryEngine\Tests\Support\ImportStores\ImportRateCardStore;
use CetechDeliveryEngine\Tests\Support\ImportStores\ImportSupplierStore;
use CetechDeliveryEngine\Tests\Support\Pickup\InMemoryPickupScheduleStore;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationRuleRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationZoneRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/Support/ImportStores.php';

/** Pickup schedules in a configuration package. Undo is covered by ConfigurationImportRollbackTest. */
final class PickupSchedulePortabilityTest extends TestCase {

	private const HOURS = [ 'mon' => [ '09:00', '17:00' ], 'tue' => [ '09:00', '17:00' ], 'wed' => null, 'thu' => [ '09:00', '17:00' ], 'fri' => [ '09:00', '17:00' ], 'sat' => [ '10:00', '13:00' ], 'sun' => null ];

	private ImportPickupStore $pickups;
	private InMemoryPickupScheduleStore $schedules;

	protected function setUp(): void {
		$this->pickups = new ImportPickupStore();
		$this->pickups->save( [ 'internal_code' => 'OTHER' ] );
		$this->pickups->save( [ 'internal_code' => 'SHOP' ] );
		$this->schedules = new InMemoryPickupScheduleStore();
	}

	public function test_a_schedule_arrives_unchanged_at_a_shop_where_the_location_has_another_id(): void {
		$source = new ImportPickupStore();
		$source->save( [ 'internal_code' => 'SHOP' ] );
		$sent    = new PickupSchedule( 1, 'Africa/Accra', self::HOURS, [ [ 'from' => '2026-12-25', 'to' => '2026-12-26', 'note' => 'Holiday' ] ], 4, 1, 30 );
		$package = ConfigurationPackage::from_json( $this->exporter( $source, new InMemoryPickupScheduleStore( $sent ) )->export( [], false, false )->to_json() );

		$row = $package->sections['pickup_schedules'][0];
		self::assertSame( 'SHOP', $row['pickup_location_code'] );
		self::assertArrayNotHasKey( 'location_id', $row );
		self::assertSame( 'changed', $this->apply( $row )['outcome'] );
		self::assertSame( [ 2 ], array_keys( $this->schedules->schedules ) );
		self::assertSame( [ 'location_id' => 2 ] + get_object_vars( $sent ), get_object_vars( $this->schedules->schedules[2] ) );
	}

	public function test_not_set_stays_not_set(): void {
		$this->apply( [ 'pickup_location_code' => 'SHOP', 'timezone' => null, 'weekly_hours' => null, 'closures' => [], 'daily_capacity' => null, 'preparation_days' => 0, 'booking_window_days' => null ] );

		self::assertEquals( new PickupSchedule( 2, preparation_days: 0 ), $this->schedules->schedules[2] );
	}

	public function test_without_the_tables_nothing_is_exported_or_imported(): void {
		self::assertArrayNotHasKey( 'pickup_schedules', $this->exporter( $this->pickups, null )->export( [], false, false )->sections );
		self::assertSame( 'pickup_schedules_unavailable', $this->apply( $this->row(), schedules: null )['error_code'] );
	}

	/** @param array<string, mixed> $wrong */
	#[DataProvider( 'wrong_rows' )]
	public function test_a_wrong_row_is_refused_and_changes_nothing( array $wrong ): void {
		$this->schedules->save( $before = new PickupSchedule( 2, daily_capacity: 1, preparation_days: 0 ) );
		foreach ( [ true, false ] as $dry_run ) {
			$result = $this->apply( $wrong + $this->row(), dry_run: $dry_run );
			self::assertSame( 'failed', $result['outcome'] );
			self::assertNotSame( '', (string) $result['error_summary'] );
		}
		self::assertSame( [ 2 => $before ], $this->schedules->schedules );
	}

	/** @return iterable<string, array{0: array<string, mixed>}> */
	public static function wrong_rows(): iterable {
		yield 'unknown location' => [ [ 'pickup_location_code' => 'GONE' ] ];
		yield 'no location' => [ [ 'pickup_location_code' => '' ] ];
		yield 'six days' => [ [ 'weekly_hours' => array_slice( self::HOURS, 0, 6 ) ] ];
		yield 'hours as text' => [ [ 'weekly_hours' => [ 'mon' => '09:00-17:00' ] + self::HOURS ] ];
		yield 'closes before it opens' => [ [ 'weekly_hours' => [ 'mon' => [ '17:00', '09:00' ] ] + self::HOURS ] ];
		yield 'three times in a day' => [ [ 'weekly_hours' => [ 'mon' => [ '09:00', '12:00', '17:00' ] ] + self::HOURS ] ];
		yield 'closure as text' => [ [ 'closures' => [ '2026-12-25' ] ] ];
		yield 'closure note is a list' => [ [ 'closures' => [ [ 'from' => '2026-12-25', 'to' => '2026-12-25', 'note' => [ 'x' ] ] ] ] ];
		yield 'impossible date' => [ [ 'closures' => [ [ 'from' => '2026-02-30', 'to' => '2026-03-01' ] ] ] ];
		yield 'capacity zero' => [ [ 'daily_capacity' => 0 ] ];
		yield 'capacity as text' => [ [ 'daily_capacity' => '5' ] ];
		yield 'capacity without preparation' => [ [ 'preparation_days' => null ] ];
		yield 'unknown time zone' => [ [ 'timezone' => 'Africa/Nowhere' ] ];
		yield 'time zone is a list' => [ [ 'timezone' => [ 'Africa/Accra' ] ] ];
	}

	public function test_a_row_that_sets_nothing_never_clears_a_schedule(): void {
		$this->schedules->save( $before = new PickupSchedule( 2, daily_capacity: 1, preparation_days: 0 ) );

		self::assertSame( 'nothing_set', $this->apply( [ 'pickup_location_code' => 'SHOP' ] )['error_code'] );
		self::assertSame( [ 2 => $before ], $this->schedules->schedules );
	}

	public function test_existing_hours_are_replaced_only_when_the_mode_says_so(): void {
		foreach ( [ 'skip_conflicts' => 1, 'add_missing' => 1, 'update_matching' => 5, 'replace' => 5 ] as $mode => $capacity ) {
			$this->schedules->save( new PickupSchedule( 2, daily_capacity: 1, preparation_days: 0 ) );
			$this->apply( $this->row(), ConfigImportConflictMode::from( $mode ) );
			self::assertSame( $capacity, $this->schedules->schedules[2]->daily_capacity, $mode );
		}
	}

	public function test_a_preview_writes_nothing(): void {
		self::assertSame( 'changed', $this->apply( $this->row(), dry_run: true )['outcome'] );
		self::assertSame( [], $this->schedules->schedules );
	}

	/** @return array<string, mixed> */
	private function row(): array {
		return [ 'pickup_location_code' => 'SHOP', 'daily_capacity' => 5, 'preparation_days' => 0 ];
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function apply( array $row, ConfigImportConflictMode $mode = ConfigImportConflictMode::Replace, bool $dry_run = false, InMemoryPickupScheduleStore|null|false $schedules = false ): array {
		$importer = new ConfigurationImporter( new ImportOfferStore(), new InMemoryDestinationZoneRepository(), new InMemoryDestinationRuleRepository(), new ImportRateCardStore(), new ImportLogisticsStore(), $this->pickups, new ImportSupplierStore(), new ImportOriginStore(), schedules: false === $schedules ? $this->schedules : $schedules );

		return $importer->apply_item( 'pickup_schedules', $row, $mode, $dry_run, false );
	}

	private function exporter( ImportPickupStore $pickups, ?InMemoryPickupScheduleStore $schedules ): ConfigurationExporter {
		return new ConfigurationExporter( new ImportOfferStore(), new InMemoryDestinationZoneRepository(), new InMemoryDestinationRuleRepository(), new ImportRateCardStore(), new ImportLogisticsStore(), $pickups, new ImportSupplierStore(), new ImportOriginStore(), null, null, $schedules );
	}
}
