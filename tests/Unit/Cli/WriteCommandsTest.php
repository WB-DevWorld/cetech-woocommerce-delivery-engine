<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Cli;

use CetechDeliveryEngine\Application\Bulk\BulkJobEngine;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationImporter;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationPackage;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentEtaService;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentTrackingService;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\CliModule;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Bulk\BulkJob;
use CetechDeliveryEngine\Domain\Enum\BulkJobStatus;
use CetechDeliveryEngine\Domain\Enum\BulkOperationType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Domain\Audit\AuditLogRepositoryInterface;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Cli\BulkJobCliCommand;
use CetechDeliveryEngine\Presentation\Cli\ConfigImportCommand;
use CetechDeliveryEngine\Presentation\Cli\PauseWriteCommand;
use CetechDeliveryEngine\Presentation\Cli\ShipmentWriteCommand;
use CetechDeliveryEngine\Tests\Support\Cli\RecordingCliOutput;
use CetechDeliveryEngine\Tests\Support\EmergencyPause\EmergencyPauseFixture;
use CetechDeliveryEngine\Tests\Support\Rest\RestOrderFixtures;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;
use CetechDeliveryEngine\Tests\Unit\Shipment\ShipmentCreationFixtures;
use PHPUnit\Framework\Attributes\DataProvider;

final class WriteCommandsTest extends RestTestCase {

	private const CAPS = [ 'update_shipment_status' => true, 'manage_shipments' => true, 'manage_options' => true, 'import_delivery_data' => true ];

	private ServiceContainer $services;
	private RecordingCliOutput $out;
	private ShipmentRepositoryInterface $shipments;
	private int $shipment;

	protected function setUp(): void {
		parent::setUp();
		AdminPageAccess::bind( null );
		$GLOBALS['cetech_de_test_options'] = []; // Another suite may have left a switch on; the base class restores it.
		$GLOBALS['cetech_de_test_caps']    = self::CAPS;
		$GLOBALS['cetech_de_test_user_id'] = EmergencyPauseFixture::ADMIN;
		update_option( 'cetech_de_enable_shipment_records', 1 );
		update_option( 'cetech_de_enable_emergency_pause_control', 1 );
		$this->services  = new ServiceContainer();
		$this->out       = new RecordingCliOutput();
		$this->shipments = ShipmentCreationFixtures::repository();
		$this->shipment  = $this->shipments->create( RestOrderFixtures::shipment( 1042, RestOrderFixtures::first_group_id(), ShipmentStatus::Dispatched, 1 ) )->id;
		$this->bind( FeatureFlags::class, new FeatureFlags() );
		$this->bind( ShipmentRepositoryInterface::class, $this->shipments );
		$this->bind( ShipmentStatusService::class, new ShipmentStatusService( $this->shipments, new ShipmentOperationsIssueStore() ) );
		$this->bind( ShipmentTrackingService::class, new ShipmentTrackingService( $this->shipments ) );
		$this->bind( ShipmentEtaService::class, new ShipmentEtaService( $this->shipments ) );
	}

	public function test_a_status_change_is_saved_under_the_person_who_made_it(): void {
		$this->set_status( 'in_transit', [ 'yes' => true ] );

		self::assertSame( [], $this->out->errors );
		self::assertSame( ShipmentStatus::InTransit, $this->stored()->status );
		$events = $this->shipments->findEvents( $this->shipment );
		self::assertSame( EmergencyPauseFixture::ADMIN, end( $events )->actor_user_id );
	}

	/** @return iterable<string, array{string, array<string, string|bool>, string}> */
	public static function refused_status_changes(): iterable {
		yield 'nobody to confirm' => [ 'in_transit', [], 'Nothing was changed. Add --yes' ];
		yield 'outside the normal order' => [ 'processing', [ 'yes' => true ], 'A shipment cannot normally go from dispatched to processing' ];
		yield 'a correction needs a reason' => [ 'processing', [ 'yes' => true, 'correction' => true ], 'Add --reason' ];
		yield 'delayed needs a reason' => [ 'delayed', [ 'yes' => true ], 'Add --reason' ];
		yield 'unknown status' => [ 'lost', [ 'yes' => true ], 'The new status must be one of' ];
	}

	/** @param array<string, string|bool> $options */
	#[DataProvider( 'refused_status_changes' )]
	public function test_a_refused_status_change_writes_nothing( string $status, array $options, string $message ): void {
		$this->set_status( $status, $options );

		$this->assert_refused( $message );
		$this->assert_shipment_untouched();
	}

	public function test_a_correction_with_a_reason_is_saved(): void {
		$this->set_status( 'processing', [ 'yes' => true, 'correction' => true, 'reason' => 'Wrong parcel scanned' ] );

		self::assertSame( ShipmentStatus::Processing, $this->stored()->status );
	}

	public function test_changes_need_a_person_their_permission_and_the_switch(): void {
		$GLOBALS['cetech_de_test_user_id'] = 0;
		$this->set_status( 'in_transit', [ 'yes' => true ] );
		$this->assert_refused( 'Add --user=<login>' );

		$GLOBALS['cetech_de_test_user_id'] = 12;
		$GLOBALS['cetech_de_test_caps']    = [ 'manage_shipments' => true ];
		$this->set_status( 'in_transit', [ 'yes' => true ] );
		$this->assert_refused( 'This user may not make this change. It needs the "update_shipment_status"' );

		$GLOBALS['cetech_de_test_caps'] = self::CAPS;
		update_option( 'cetech_de_enable_shipment_records', 0 );
		$this->set_status( 'in_transit', [ 'yes' => true ] );
		$this->assert_refused( 'Shipment records are switched off' );
		$this->assert_shipment_untouched();
	}

	public function test_a_dry_run_and_a_no_write_nothing(): void {
		$this->set_status( 'in_transit', [ 'dry-run' => true ] );
		self::assertSame( 'not saved', $this->out->rows[0]['result'] ?? null );
		self::assertSame( 0, $this->out->exit_code );

		$this->out->answer = false;
		$this->set_status( 'in_transit', [] );
		self::assertSame( [ 'Shipment ' . $this->shipment . ': change status from "dispatched" to "in_transit"?' ], $this->out->questions );
		$this->assert_refused( 'Nothing was changed.' );
		$this->assert_shipment_untouched();
	}

	public function test_a_change_made_while_the_question_is_open_is_not_overwritten(): void {
		$this->out->answer       = true;
		$this->out->while_asking = function (): void {
			$this->shipments->updateFieldsWithEvent( $this->shipment, [ 'status' => 'delayed' ], [] );
		};
		$this->set_status( 'in_transit', [] );

		$this->assert_refused( 'The shipment changed in the meantime' );
		self::assertSame( ShipmentStatus::Delayed, $this->stored()->status );
	}

	public function test_tracking_changes_only_the_given_fields_and_an_empty_value_clears(): void {
		$command = new ShipmentWriteCommand( $this->services, $this->out );
		$id      = [ (string) $this->shipment ];
		$command->set_tracking( $id, [ 'yes' => true, 'carrier' => 'Own rider', 'tracking-number' => 'T-9', 'dispatch-date' => '2027-01-18', 'public-note' => 'Call first' ] );
		$command->set_tracking( $id, [ 'yes' => true, 'tracking-number' => '' ] );

		self::assertSame( [], $this->out->errors );
		$stored = $this->stored();
		self::assertSame( [ 'Own rider', '', 'Call first' ], [ $stored->tracking_carrier_display, (string) $stored->tracking_number, $stored->public_note ] );
		self::assertStringStartsWith( '2027-01-18', (string) $stored->dispatch_at );
		self::assertSame( ShipmentStatus::Dispatched, $stored->status );
	}

	/** @return iterable<string, array{array<string, string>, string}> */
	public static function bad_tracking(): iterable {
		yield 'nothing given' => [ [], 'Give at least one of' ];
		yield 'script address' => [ [ 'tracking-url' => 'javascript:alert(1)' ], '--tracking-url must be' ];
		yield 'impossible date' => [ [ 'dispatch-date' => '2027-02-30' ], '--dispatch-date must be' ];
		yield 'long number' => [ [ 'tracking-number' => str_repeat( '9', 192 ) ], '--tracking-number is too long' ];
	}

	/** @param array<string, string> $options */
	#[DataProvider( 'bad_tracking' )]
	public function test_a_dry_run_finds_bad_tracking( array $options, string $message ): void {
		( new ShipmentWriteCommand( $this->services, $this->out ) )->set_tracking( [ (string) $this->shipment ], $options + [ 'dry-run' => true ] );

		$this->assert_refused( $message );
	}

	public function test_an_estimate_is_refused_when_its_order_cannot_be_read(): void {
		( new ShipmentWriteCommand( $this->services, $this->out ) )->set_estimate( [ (string) $this->shipment, 'Tuesday' ], [ 'reason' => 'Rain', 'yes' => true ] );

		$this->assert_refused( 'This estimate cannot be changed here' );
		$this->assert_shipment_untouched();
	}

	public function test_pause_change_and_resume(): void {
		$pause   = $this->pause();
		$command = new PauseWriteCommand( $this->services, $this->out );

		$command->start( [], [ 'reason' => 'Flood', 'ends-at' => $this->at( $pause, 7200 ), 'yes' => true ] );
		self::assertSame( [ 'saved', 'paused', 'Flood' ], [ $this->out->record['result'], $this->out->record['checkout'], $this->out->record['reason'] ] );
		$end = $this->out->record['ends_at'];
		$command->change( [], [ 'reason' => 'Flood in Accra', 'yes' => true ] );
		self::assertSame( [ 'Flood in Accra', $end ], [ $this->out->record['reason'], $this->out->record['ends_at'] ] );
		$command->change( [], [ 'clear-end' => true, 'yes' => true ] );
		self::assertNull( $this->out->record['ends_at'] );
		$command->resume( [], [ 'yes' => true ] );
		self::assertSame( 'open', $this->out->record['checkout'] );

		self::assertSame( [], $this->out->errors );
		self::assertSame( [ EmergencyPauseFixture::ADMIN ], array_values( array_unique( array_column( $pause->entries(), 'actor_user_id' ) ) ) );
		self::assertCount( 4, $pause->entries() );
	}

	/** @return iterable<string, array{string, array<string, string|bool>, string}> */
	public static function refused_pauses(): iterable {
		yield 'nobody to confirm' => [ 'start', [ 'reason' => 'Flood' ], 'Nothing was changed. Add --yes' ];
		yield 'no reason' => [ 'start', [ 'yes' => true ], '--reason is required' ];
		yield 'short reason' => [ 'start', [ 'reason' => 'x', 'yes' => true ], 'The reason must be 3 to 500' ];
		yield 'past end' => [ 'start', [ 'reason' => 'Flood', 'ends-at' => '2020-01-01 10:00', 'yes' => true ], '--ends-at must be in the future' ];
		yield 'not a time' => [ 'start', [ 'reason' => 'Flood', 'ends-at' => 'tomorrow', 'yes' => true ], '--ends-at must be a real time' ];
		yield 'resume while open' => [ 'resume', [ 'yes' => true ], 'Checkout is not paused' ];
		yield 'change nothing' => [ 'change', [ 'yes' => true ], 'Give --reason, --ends-at or --clear-end' ];
	}

	/** @param array<string, string|bool> $options */
	#[DataProvider( 'refused_pauses' )]
	public function test_a_refused_pause_writes_nothing( string $method, array $options, string $message ): void {
		$pause = $this->pause();
		( new PauseWriteCommand( $this->services, $this->out ) )->$method( [], $options );

		$this->assert_refused( $message );
		self::assertSame( 0, $pause->store->writes );
	}

	public function test_a_pause_needs_an_administrator_the_switch_and_an_open_writer(): void {
		$pause   = $this->pause();
		$command = new PauseWriteCommand( $this->services, $this->out );
		$options = [ 'reason' => 'Flood', 'yes' => true ];

		$GLOBALS['cetech_de_test_caps'] = [ 'manage_shipments' => true ];
		$command->start( [], $options );
		$this->assert_refused( 'This user may not make this change. It needs the "manage_options"' );

		$GLOBALS['cetech_de_test_caps'] = self::CAPS;
		update_option( 'cetech_de_enable_emergency_pause_control', 0 );
		$command->start( [], $options );
		$this->assert_refused( 'The emergency pause is switched off' );

		update_option( 'cetech_de_enable_emergency_pause_control', 1 );
		$this->bind( PauseWriteCommand::SERVICE, ( new EmergencyPauseFixture( false ) )->service() );
		$command->start( [], $options );
		$this->assert_refused( 'Pause changes are locked' );
		self::assertSame( 0, $pause->store->writes );
	}

	public function test_a_pause_dry_run_and_an_unreadable_state_write_nothing(): void {
		$pause   = $this->pause();
		$command = new PauseWriteCommand( $this->services, $this->out );
		$command->start( [], [ 'reason' => 'Flood', 'dry-run' => true ] );
		self::assertSame( [ 'not saved', 'paused' ], [ $this->out->record['result'], $this->out->record['checkout'] ] );

		$pause->store->fail_reads = true;
		$command->start( [], [ 'reason' => 'Flood', 'yes' => true ] );
		$this->assert_refused( 'The pause state cannot be read' );
		self::assertSame( 0, $pause->store->writes );
	}

	public function test_another_administrators_pause_is_not_overwritten(): void {
		$pause                   = $this->pause();
		$this->out->answer       = true;
		$this->out->while_asking = static function () use ( $pause ): void {
			$pause->service()->pause( EmergencyPauseFixture::OTHER_ADMIN, 1, 'First', '' );
		};
		( new PauseWriteCommand( $this->services, $this->out ) )->start( [], [ 'reason' => 'Second' ] );

		$this->assert_refused( 'Someone else changed the pause' );
		self::assertStringContainsString( 'First', (string) $pause->store->value );
	}

	/** The module's own service: in WP-CLI there is no wp-admin request, and the user must still be an administrator. */
	public function test_the_module_wires_a_pause_service_that_checks_the_user(): void {
		$pause = $this->pause();
		( new CliModule( static fn (): bool => true ) )->register( $this->services );
		$service = $this->services->get( PauseWriteCommand::SERVICE );

		self::assertTrue( $service->can_change( EmergencyPauseFixture::ADMIN ) );
		self::assertFalse( $service->can_change( EmergencyPauseFixture::OTHER_ADMIN ), 'Only as the current user.' );
		$GLOBALS['cetech_de_test_caps'] = [];
		self::assertFalse( $service->can_change( EmergencyPauseFixture::ADMIN ) );
		self::assertSame( 0, $pause->store->writes );
	}

	public function test_an_import_previews_applies_and_reports(): void {
		$engine = $this->engine( BulkJobStatus::Completed );
		$this->import( [ 'yes' => true, 'mode' => 'update_matching' ] );

		self::assertSame( [], $this->out->errors );
		self::assertSame( [ 'preview', 'apply' ], $engine->calls );
		self::assertSame( [ EmergencyPauseFixture::ADMIN, 'update_matching', false ], [ $engine->actor, $engine->manifest['conflict_mode'], $engine->manifest['include_private_sources'] ] );
		self::assertArrayNotHasKey( 'suppliers', $engine->manifest['package']['sections'], 'No private sources without their permission.' );
		self::assertSame( 'completed', $this->out->record['result'] ?? null );
	}

	public function test_an_import_that_is_not_confirmed_creates_no_job(): void {
		$engine = $this->engine( BulkJobStatus::Completed );
		$this->import( [] );
		$this->assert_refused( 'Nothing was changed. Add --yes' );
		$this->import( [ 'dry-run' => true ] );
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_options' => true ];
		$this->import( [ 'yes' => true ] );
		$this->assert_refused( 'This user may not make this change. It needs the "import_delivery_data"' );

		self::assertSame( [], $engine->calls );
	}

	public function test_a_package_that_would_fail_is_refused_whole(): void {
		$engine = $this->engine( BulkJobStatus::Completed, 'failed' );
		$this->import( [ 'yes' => true ] );
		$this->assert_refused( 'Nothing was imported: 1 rows would fail' );

		self::assertSame( [], $engine->calls );
	}

	public function test_an_import_that_ends_with_errors_exits_with_one(): void {
		$this->engine( BulkJobStatus::CompletedWithErrors );
		$this->import( [ 'yes' => true ] );

		$this->assert_refused( 'Job BULK-1 did not finish cleanly' );
	}

	public function test_an_undo_says_what_it_put_back(): void {
		$undo = BulkJob::create( BulkOperationType::Rollback, 7, [], [], false )->with( [ 'job_code' => 'BULK-3', 'status' => BulkJobStatus::PartiallyRolledBack, 'summary' => [ 'rollback_restored' => 2, 'rollback_skipped' => 1 ] ] );

		self::assertSame( 'BULK-3 partially_rolled_back 0/0 (restored 2, skipped 1, failed 0)', BulkJobCliCommand::describe( $undo ) );
		self::assertStringNotContainsString( 'restored', BulkJobCliCommand::describe( $undo->with( [ 'operation_type' => BulkOperationType::ConfigImport ] ) ) );
	}

	/** @param array<string, string|bool> $options */
	private function set_status( string $status, array $options ): void {
		( new ShipmentWriteCommand( $this->services, $this->out ) )->set_status( [ (string) $this->shipment, $status ], $options );
	}

	private function stored(): Shipment {
		return $this->shipments->findById( $this->shipment );
	}

	private function assert_shipment_untouched(): void {
		self::assertSame( ShipmentStatus::Dispatched, $this->stored()->status );
		self::assertSame( [], $this->shipments->findEvents( $this->shipment ) );
	}

	private function assert_refused( string $message ): void {
		self::assertSame( 1, $this->out->exit_code );
		self::assertStringStartsWith( $message, (string) end( $this->out->errors ) );
	}

	private function pause(): EmergencyPauseFixture {
		$pause = new EmergencyPauseFixture();
		$this->bind( EmergencyPauseStore::class, $pause->store );
		$this->bind( AuditLogRepositoryInterface::class, $pause->audit );
		$this->bind( PauseWriteCommand::SERVICE, $pause->service() );

		return $pause;
	}

	private function at( EmergencyPauseFixture $pause, int $seconds ): string {
		return gmdate( 'Y-m-d H:i', $pause->now + $seconds );
	}

	/** An engine that finishes each stage at once, and an importer whose dry run gives one outcome. */
	private function engine( BulkJobStatus $end, string $outcome = 'changed' ): object {
		$engine = new class( $end ) {
			/** @var list<string> */
			public array $calls = [];
			public int $actor = 0;
			/** @var array<string, mixed> */
			public array $manifest = [];
			private ?BulkJob $job = null;
			public function __construct( private BulkJobStatus $end ) {}
			public function create_preview( BulkOperationType $type, int $actor, array $target, array $manifest ): BulkJob {
				$this->calls[]  = 'preview';
				$this->actor    = $actor;
				$this->manifest = $manifest;
				return $this->job = BulkJob::create( $type, $actor, $target, $manifest )->with( [ 'id' => 1, 'job_code' => 'BULK-1', 'status' => BulkJobStatus::Previewing ] );
			}
			public function apply( int $id, int $actor ): BulkJob {
				$this->calls[] = 'apply';
				return $this->job = $this->job->with( [ 'status' => BulkJobStatus::Queued ] );
			}
			public function continue_job( int $id ): BulkJob {
				return $this->job = $this->job->with( [ 'status' => BulkJobStatus::Previewing === $this->job->status ? BulkJobStatus::Ready : $this->end ] );
			}
		};
		$this->bind( BulkJobEngine::class, $engine );
		$this->bind( ConfigurationImporter::class, new class( $outcome ) {
			public function __construct( private string $outcome ) {}
			public function flatten( ConfigurationPackage $package ): array { return [ [ 'section' => 'delivery_options', 'code' => 'x', 'row' => [], 'fault' => null ] ]; }
			public function apply_item(): array { return [ 'outcome' => $this->outcome ]; }
		} );

		return $engine;
	}

	/**
	 * @param array<string, string|bool> $options
	 * @param array<string, mixed>       $sections
	 */
	private function import( array $options, array $sections = [] ): void {
		$file = (string) tempnam( sys_get_temp_dir(), 'cde' );
		file_put_contents( $file, ConfigurationPackage::create( '1', '12', $sections + [ 'suppliers' => [ [ 'internal_code' => 'S' ] ] ], true )->to_json() );
		try {
			( new ConfigImportCommand( $this->services, $this->out ) )->import( [ $file ], $options );
		} finally {
			unlink( $file );
		}
	}

	private function bind( string $id, object $service ): void {
		$this->services->bind( $id, static fn (): object => $service );
	}
}
