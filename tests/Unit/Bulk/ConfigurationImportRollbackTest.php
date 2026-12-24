<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Bulk;

use CetechDeliveryEngine\Application\Bulk\BulkJobEngine;
use CetechDeliveryEngine\Application\Bulk\BulkJobWorker;
use CetechDeliveryEngine\Application\Bulk\Catalog\CatalogScopeMutator;
use CetechDeliveryEngine\Application\Bulk\Catalog\InMemoryCatalogTargetQuery;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigImportConflictMode;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationImporter;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationPackage;
use CetechDeliveryEngine\Application\Bulk\Queue\InMemoryBoundedQueue;
use CetechDeliveryEngine\Application\Configuration\EffectiveConfigurationValidator;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsSettings;
use CetechDeliveryEngine\Domain\Bulk\BulkJob;
use CetechDeliveryEngine\Domain\Bulk\BulkJobItem;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldKey;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationScope;
use CetechDeliveryEngine\Domain\Configuration\ScalarFieldInstruction;
use CetechDeliveryEngine\Domain\Configuration\ScopedConfiguration;
use CetechDeliveryEngine\Domain\Enum\BulkJobItemStatus;
use CetechDeliveryEngine\Domain\Enum\BulkJobStatus;
use CetechDeliveryEngine\Domain\Enum\BulkOperationType;
use CetechDeliveryEngine\Domain\Enum\ConfigurationScopeType;
use CetechDeliveryEngine\Domain\Pickup\PickupReservation;
use CetechDeliveryEngine\Domain\Pickup\PickupSchedule;
use CetechDeliveryEngine\Infrastructure\Persistence\InMemoryBulkJobRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\InMemoryScopedConfigurationRepository;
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

/** Undoing a configuration import, and replace mode for Delivery Area rules, through the real engine and worker. */
final class ConfigurationImportRollbackTest extends TestCase {

	private ImportOfferStore $offers;
	private InMemoryDestinationZoneRepository $zones;
	private InMemoryDestinationRuleRepository $rules;
	private ImportRateCardStore $rates;
	private ImportLogisticsStore $logistics;
	private ImportPickupStore $pickups;
	private InMemoryPickupScheduleStore $schedules;
	private ImportSupplierStore $suppliers;
	private ImportOriginStore $origins;
	private InMemoryScopedConfigurationRepository $scopes;
	private InMemoryBulkJobRepository $jobs;
	private InMemoryBoundedQueue $queue;
	private BulkJobEngine $engine;
	private mixed $options;

	protected function setUp(): void {
		parent::setUp();
		$this->options                     = $GLOBALS['cetech_de_test_options'] ?? null;
		$GLOBALS['cetech_de_test_options'] = [];
		$this->offers    = new ImportOfferStore();
		$this->zones     = new InMemoryDestinationZoneRepository();
		$this->rules     = new InMemoryDestinationRuleRepository();
		$this->rates     = new ImportRateCardStore();
		$this->logistics = new ImportLogisticsStore();
		$this->pickups   = new ImportPickupStore();
		$this->schedules = new InMemoryPickupScheduleStore();
		$this->suppliers = new ImportSupplierStore();
		$this->origins   = new ImportOriginStore();
		$this->scopes    = new InMemoryScopedConfigurationRepository();
		$this->jobs      = new InMemoryBulkJobRepository();
		$this->queue     = new InMemoryBoundedQueue();
		$this->engine    = new BulkJobEngine( $this->jobs, $this->queue, $this->worker() );
	}

	protected function tearDown(): void {
		$GLOBALS['cetech_de_test_options'] = $this->options;
		parent::tearDown();
	}

	public function test_undo_removes_everything_the_import_added(): void {
		$job = $this->import( $this->package(), ConfigImportConflictMode::AddMissing );
		self::assertSame( BulkJobStatus::Completed, $job->status );
		self::assertSame( 'active', $this->rates->findByCode( 'RATE-1' )['status'] ?? null );

		$undo = $this->undo( $job );

		self::assertNull( $this->rates->findByCode( 'RATE-1' ) );
		self::assertNull( $this->offers->findByCode( 'STD' ) );
		self::assertNull( $this->zones->findByCode( 'accra' ) );
		self::assertSame( 0, $this->rules->count_all() );
		self::assertNull( $this->logistics->findByCode( 'BULKY' ) );
		self::assertNull( $this->pickups->findByCode( 'SHOP' ) );
		self::assertSame( [], $this->schedules->schedules );
		self::assertNull( $this->suppliers->findByCode( 'SUP' ) );
		self::assertNull( $this->origins->findByCode( 'ORG' ) );
		self::assertNull( $this->profile( 'in_store' ) );
		self::assertSame( [], $this->settings()->active_profile_keys() );
		self::assertSame( BulkJobStatus::RolledBack, $undo->status );
		self::assertSame( $job->changed_count, $undo->summary['rollback_restored'] );
	}

	public function test_undo_keeps_edited_pickup_hours_and_their_location(): void {
		$job = $this->import( $this->package(), ConfigImportConflictMode::AddMissing );
		$this->schedules->save( new PickupSchedule( 1, daily_capacity: 9, preparation_days: 0 ) );

		$undo = $this->undo( $job );

		self::assertSame( 'edited_after_job', $this->undo_item( $undo, 'pickup_schedules' )->error_code );
		self::assertSame( 'still_in_use', $this->undo_item( $undo, 'pickup_locations' )->error_code );
		self::assertSame( 9, $this->schedules->schedules[1]->daily_capacity );
	}

	public function test_undo_keeps_a_location_where_an_order_is_still_to_be_collected(): void {
		$job = $this->import( $this->package(), ConfigImportConflictMode::AddMissing );
		$this->schedules->hold( new PickupReservation( 50, 1, gmdate( 'Y-m-d', time() + 5 * 86400 ) ) );

		$undo = $this->undo( $job );

		self::assertSame( 'still_in_use', $this->undo_item( $undo, 'pickup_locations' )->error_code );
		self::assertNotNull( $this->pickups->findByCode( 'SHOP' ) );
	}

	public function test_undo_restores_what_the_import_overwrote(): void {
		$this->seed_shop();
		$before = $this->state();

		$job = $this->import( $this->package(), ConfigImportConflictMode::UpdateMatching );
		self::assertSame( '99.0000', $this->rates->findByCode( 'RATE-1' )['base_amount'] );
		self::assertFalse( $this->settings()->is_setup_complete() );
		self::assertNotSame( $before, $this->state() );

		$undo = $this->undo( $job );

		self::assertSame( $before, $this->state() );
		self::assertSame( BulkJobStatus::RolledBack, $undo->status );
	}

	public function test_undo_of_a_replace_restores_the_whole_previous_rule_list(): void {
		$this->seed_shop();
		$before = $this->state();

		$job = $this->import( $this->package(), ConfigImportConflictMode::Replace );
		self::assertSame( [ 'Accra', 'Tema' ], $this->rule_values( 'accra' ) );
		$undo = $this->undo( $job );

		self::assertSame( $before, $this->state() );
		self::assertSame( BulkJobStatus::RolledBack, $undo->status );
	}

	/** @return array<string, array{int}> */
	public static function batch_sizes(): array {
		return [ 'one row per batch' => [ 1 ], 'whole import in one batch' => [ 25 ] ];
	}

	#[DataProvider( 'batch_sizes' )]
	public function test_replace_keeps_every_imported_rule_of_each_area( int $batch_size ): void {
		$this->zones->save( [ 'internal_code' => 'accra', 'internal_name' => 'Accra' ] );
		$this->zones->save( [ 'internal_code' => 'kumasi', 'internal_name' => 'Kumasi' ] );
		$this->rules->replaceForZone( 1, [ $this->rule( 'Old' ) ] );
		$this->rules->replaceForZone( 2, [ $this->rule( 'Old' ) ] );

		$job = $this->import(
			ConfigurationPackage::create(
				'1',
				'1',
				[
					'delivery_area_rules' => [
						[ 'zone_code' => 'accra' ] + $this->rule( 'Accra' ),
						[ 'zone_code' => 'kumasi' ] + $this->rule( 'Kumasi' ),
						[ 'zone_code' => 'accra' ] + $this->rule( 'Tema' ),
						[ 'zone_code' => 'accra' ] + $this->rule( 'Madina' ),
					],
				],
				false
			),
			ConfigImportConflictMode::Replace,
			$batch_size
		);

		self::assertSame( BulkJobStatus::Completed, $job->status );
		self::assertSame( [ 'Accra', 'Tema', 'Madina' ], $this->rule_values( 'accra' ) );
		self::assertSame( [ 'Kumasi' ], $this->rule_values( 'kumasi' ) );
	}

	public function test_a_replace_preview_from_an_older_version_is_refused_instead_of_losing_rules(): void {
		$this->zones->save( [ 'internal_code' => 'accra', 'internal_name' => 'Accra' ] );
		$this->rules->replaceForZone( 1, [ $this->rule( 'Old' ) ] );
		$job = $this->preview( $this->package(), ConfigImportConflictMode::Replace );
		foreach ( $this->jobs->list_items( (int) $job->id ) as $item ) {
			if ( 'delivery_area_rules' === $item->target_type ) {
				$this->jobs->save_item( $item->with( [ 'result' => [ 'row' => [ 'zone_code' => 'accra' ] + $this->rule( 'Accra' ) ] ] ) );
			}
		}
		$this->engine->apply( (int) $job->id, 1 );
		$this->drain();

		self::assertSame( [ 'Old' ], $this->rule_values( 'accra' ) );
		self::assertSame( BulkJobStatus::CompletedWithErrors, $this->jobs->find_job( (int) $job->id )?->status );
	}

	public function test_a_rate_card_edited_after_the_import_is_kept_and_so_is_what_it_uses(): void {
		$job  = $this->import( $this->package(), ConfigImportConflictMode::AddMissing );
		$card = $this->rates->findByCode( 'RATE-1' );
		$this->rates->save( [ 'base_amount' => '12.0000' ] + $card );

		$undo = $this->undo( $job );

		self::assertSame( '12.0000', $this->rates->findByCode( 'RATE-1' )['base_amount'] );
		self::assertNotNull( $this->offers->findByCode( 'STD' ) );
		self::assertNotNull( $this->zones->findByCode( 'accra' ) );
		self::assertSame( BulkJobStatus::PartiallyRolledBack, $undo->status );
		self::assertSame( 'edited_after_job', $this->undo_item( $undo, 'rate_cards' )->error_code );
		self::assertSame( 'still_in_use', $this->undo_item( $undo, 'delivery_options' )->error_code );
		self::assertSame( 'still_in_use', $this->undo_item( $undo, 'delivery_areas' )->error_code );
	}

	public function test_a_rate_card_used_by_an_order_is_switched_off_and_not_reported_as_undone(): void {
		$job = $this->import( $this->package(), ConfigImportConflictMode::AddMissing );
		$this->rates->order_references = 1;

		$undo = $this->undo( $job );

		self::assertSame( 'inactive', $this->rates->findByCode( 'RATE-1' )['status'] );
		$item = $this->undo_item( $undo, 'rate_cards' );
		self::assertSame( BulkJobItemStatus::RollbackSkipped, $item->status );
		self::assertSame( 'used_by_order', $item->error_code );
		self::assertSame( BulkJobStatus::PartiallyRolledBack, $undo->status );
	}

	public function test_an_import_without_undo_data_is_reported_as_failed(): void {
		$job = $this->import( $this->package(), ConfigImportConflictMode::AddMissing );
		foreach ( $this->jobs->list_items( (int) $job->id ) as $item ) {
			$this->jobs->save_item( $item->with( [ 'before_snapshot' => $item->result, 'after_fingerprint' => '' ] ) );
		}

		$undo = $this->undo( $job );

		self::assertNotNull( $this->rates->findByCode( 'RATE-1' ) );
		self::assertSame( 0, $undo->summary['rollback_restored'] );
		self::assertSame( $job->changed_count, $undo->summary['rollback_failed'] );
		self::assertNotSame( BulkJobStatus::RolledBack, $undo->status );
		self::assertSame( 'undo_data_missing', $this->undo_item( $undo, 'rate_cards' )->error_code );
	}

	public function test_a_failed_delete_is_not_reported_as_undone(): void {
		$job = $this->import( $this->package(), ConfigImportConflictMode::AddMissing );
		$this->rates->refuse_delete = true;

		$undo = $this->undo( $job );

		self::assertSame( BulkJobItemStatus::RollbackFailed, $this->undo_item( $undo, 'rate_cards' )->status );
		self::assertSame( BulkJobStatus::PartiallyRolledBack, $undo->status );
	}

	public function test_an_unknown_item_type_is_never_reported_as_undone(): void {
		$job = $this->import( $this->package(), ConfigImportConflictMode::AddMissing );
		$this->jobs->insert_items(
			[ BulkJobItem::pending( (int) $job->id, 'mystery', 900, 'x' )->with( [ 'status' => BulkJobItemStatus::Changed ] ) ]
		);

		self::assertSame( BulkJobItemStatus::RollbackFailed, $this->undo_item( $this->undo( $job ), 'mystery' )->status );
	}

	/** The write can commit and the worker stop before the item result is stored. The retry must keep the undo data. */
	public function test_a_retry_after_an_interrupted_import_can_still_be_undone(): void {
		$job    = $this->preview( $this->package(), ConfigImportConflictMode::AddMissing );
		$worker = $this->worker();
		$stops  = 0;
		$worker->set_qualification_boundary(
			static function ( string $phase ) use ( &$stops ): void {
				if ( 'after_result' === $phase && 0 === $stops++ ) {
					throw new \RuntimeException( 'worker stopped' );
				}
			}
		);
		$this->engine->apply( (int) $job->id, 1 );
		try {
			$worker->tick( (int) $job->id );
			self::fail( 'The worker should have stopped.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'worker stopped', $exception->getMessage() );
		}
		self::assertNotNull( $this->offers->findByCode( 'STD' ), 'The first row was written before the stop.' );
		foreach ( $this->jobs->list_items( (int) $job->id, 50, 0, BulkJobItemStatus::Claimed ) as $item ) {
			$this->jobs->save_item( $item->with( [ 'claimed_at' => '2000-01-01 00:00:00' ] ) );
		}
		$this->engine->run_next_tick( (int) $job->id );
		$job = $this->jobs->find_job( (int) $job->id );
		self::assertSame( BulkJobStatus::Completed, $job?->status );

		$undo = $this->undo( $job );

		self::assertNull( $this->offers->findByCode( 'STD' ) );
		self::assertSame( BulkJobStatus::RolledBack, $undo->status );
	}

	private function worker(): BulkJobWorker {
		return new BulkJobWorker(
			$this->jobs,
			new InMemoryCatalogTargetQuery(),
			new CatalogScopeMutator( $this->scopes, new EffectiveConfigurationValidator() ),
			$this->queue,
			30,
			null,
			new ConfigurationImporter( $this->offers, $this->zones, $this->rules, $this->rates, $this->logistics, $this->pickups, $this->suppliers, $this->origins, $this->scopes, $this->settings(), null, null, $this->schedules )
		);
	}

	private function preview( ConfigurationPackage $package, ConfigImportConflictMode $mode, int $batch_size = 25 ): BulkJob {
		$job = $this->engine->create_preview(
			BulkOperationType::ConfigImport,
			1,
			[ 'scope' => 'selected_ids', 'selected_ids' => [ 1 ], 'variation_policy' => 'preserve_overrides' ],
			[ 'package' => $package->to_array(), 'conflict_mode' => $mode->value, 'include_private_sources' => true ],
			$batch_size
		);
		$this->drain();
		$job = $this->jobs->find_job( (int) $job->id );
		self::assertSame( BulkJobStatus::Ready, $job?->status );

		return $job;
	}

	private function import( ConfigurationPackage $package, ConfigImportConflictMode $mode, int $batch_size = 25 ): BulkJob {
		$job = $this->preview( $package, $mode, $batch_size );
		$this->engine->apply( (int) $job->id, 1 );
		$this->drain();

		return $this->jobs->find_job( (int) $job->id );
	}

	private function undo( BulkJob $job ): BulkJob {
		$undo = $this->engine->rollback( (int) $job->id, 1 );
		$this->drain();

		return $this->jobs->find_job( (int) $undo->id );
	}

	private function undo_item( BulkJob $undo, string $type ): BulkJobItem {
		foreach ( $this->jobs->list_items( (int) $undo->id ) as $item ) {
			if ( $type === $item->target_type ) {
				return $item;
			}
		}
		self::fail( 'No undo item for ' . $type );
	}

	private function drain(): void {
		$ticks = 0;
		while ( null !== ( $id = $this->queue->next_job_id() ) ) {
			self::assertLessThan( 500, ++$ticks, 'The job did not finish.' );
			$this->engine->run_next_tick( $id );
		}
	}

	private function settings(): SiteWideDefaultsSettings {
		return new SiteWideDefaultsSettings();
	}

	private function profile( string $key ): ?ScopedConfiguration {
		return $this->scopes->findByScopeAndSlice( ConfigurationScopeType::Global, ConfigurationScope::GLOBAL_SCOPE_ID, $key );
	}

	/** @return array<string, mixed> */
	private function rule( string $value ): array {
		return [ 'rule_type' => 'city', 'rule_value' => $value, 'match_mode' => 'exact', 'priority' => 10 ];
	}

	/** @return list<string> */
	private function rule_values( string $zone_code ): array {
		return array_column( $this->rules->listByZoneId( (int) $this->zones->findByCode( $zone_code )['id'] ), 'rule_value' );
	}

	/** @return array<string, mixed> */
	private function state(): array {
		$state = [ 'rules' => $this->rules->list(), 'settings' => $this->settings()->read(), 'profile' => $this->profile( 'in_store' )?->fingerprint(), 'schedules' => array_map( 'get_object_vars', $this->schedules->schedules ) ];
		foreach ( [ 'offers', 'zones', 'rates', 'logistics', 'pickups', 'suppliers', 'origins' ] as $store ) {
			$rows = $this->{$store}->list();
			foreach ( $rows as &$row ) {
				ksort( $row );
			}
			unset( $row );
			$state[ $store ] = $rows;
		}

		return $state;
	}

	private function seed_shop(): void {
		$this->offers->save( [ 'internal_code' => 'STD', 'internal_name' => 'Old option' ] );
		$this->zones->save( [ 'internal_code' => 'accra', 'internal_name' => 'Old area' ] );
		$this->rules->replaceForZone( 1, [ $this->rule( 'Osu' ), array_merge( $this->rule( 'Accra' ), [ 'priority' => 50 ] ) ] );
		$this->logistics->save( [ 'internal_code' => 'BULKY', 'internal_name' => 'Old profile' ] );
		$this->pickups->save( [ 'internal_code' => 'SHOP', 'location_name' => 'Old shop' ] );
		$this->schedules->save( new PickupSchedule( 1, 'Africa/Accra', null, [ [ 'from' => '2026-12-25', 'to' => '2026-12-26', 'note' => 'Holiday' ] ], 2, 1 ) );
		$this->suppliers->save( [ 'internal_code' => 'SUP', 'internal_name' => 'Old supplier' ] );
		$this->origins->save( [ 'internal_code' => 'ORG', 'internal_name' => 'Old origin' ] );
		$this->rates->save( [ 'internal_code' => 'RATE-1', 'delivery_offer_id' => 1, 'destination_zone_id' => 1, 'base_amount' => '40.0000', 'base_currency' => 'GHS', 'status' => 'inactive' ] );
		$this->settings()->save( [ 'active_profiles' => [ 'in_warehouse' ], 'primary_profile' => 'in_warehouse', 'setup_completed' => true ] );
		$this->scopes->saveScopedConfiguration(
			new ScopedConfiguration(
				ConfigurationScope::profileDefault( 'in_store' ),
				[ ConfigurationFieldKey::PRIORITY => ScalarFieldInstruction::override( ConfigurationFieldKey::PRIORITY, 7 ) ]
			)
		);
	}

	private function package(): ConfigurationPackage {
		return ConfigurationPackage::create(
			'1',
			'1',
			[
				'delivery_options'    => [ [ 'internal_code' => 'STD', 'internal_name' => 'Standard' ] ],
				'delivery_areas'      => [ [ 'internal_code' => 'accra', 'internal_name' => 'Accra' ] ],
				'logistics_profiles'  => [ [ 'internal_code' => 'BULKY', 'internal_name' => 'Bulky' ] ],
				'pickup_locations'    => [ [ 'internal_code' => 'SHOP', 'location_name' => 'Shop' ] ],
				'pickup_schedules'    => [ [ 'pickup_location_code' => 'SHOP', 'daily_capacity' => 5, 'preparation_days' => 0 ] ],
				'suppliers'           => [ [ 'internal_code' => 'SUP', 'internal_name' => 'Supplier' ] ],
				'origins'             => [ [ 'internal_code' => 'ORG', 'internal_name' => 'Origin' ] ],
				'delivery_area_rules' => [
					[ 'zone_code' => 'accra' ] + $this->rule( 'Accra' ),
					[ 'zone_code' => 'accra' ] + $this->rule( 'Tema' ),
				],
				'rate_cards'          => [
					[
						'internal_code'          => 'RATE-1',
						'delivery_offer_code'    => 'STD',
						'destination_zone_code'  => 'accra',
						'logistics_profile_code' => 'BULKY',
						'supplier_code'          => 'SUP',
						'origin_code'            => 'ORG',
						'base_amount'            => '99.0000',
						'base_currency'          => 'GHS',
						'status'                 => 'active',
					],
				],
				'site_wide_defaults'  => [ 'active_profiles' => [ 'in_store' ], 'primary_profile' => 'in_store' ],
				'profile_defaults'    => [
					[
						'profile_key' => 'in_store',
						'scalars'     => [ ConfigurationFieldKey::PRIORITY => [ 'mode' => 'override', 'value' => 3, 'value_type' => 'int' ] ],
						'collections' => [ ConfigurationFieldKey::DELIVERY_OFFER_IDS => [ 'mode' => 'replace', 'member_codes' => [ 'STD' ] ] ],
					],
				],
			],
			true
		);
	}
}
