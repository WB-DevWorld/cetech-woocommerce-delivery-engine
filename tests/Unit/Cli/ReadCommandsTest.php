<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Cli;

use CetechDeliveryEngine\Application\Api\Shipments\ShipmentPublicView;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigImportConflictMode;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationImporter;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationPackage;
use CetechDeliveryEngine\Application\CustomerContext\MatchingLocationOptionsEndpoint;
use CetechDeliveryEngine\Application\Destination\DestinationZoneMatcher;
use CetechDeliveryEngine\Application\Diagnostics\ConfigurationDiagnostic;
use CetechDeliveryEngine\Application\Diagnostics\ConfigurationHealthChecker;
use CetechDeliveryEngine\Application\Diagnostics\DiagnosticSeverity;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStore;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateProvider;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRequest;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\PluginModules;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Audit\AuditLogRepositoryInterface;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventSource;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\LogisticsProfile\LogisticsProfileRepositoryInterface;
use CetechDeliveryEngine\Domain\Pickup\PickupLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\RateCard\RateCardRepositoryInterface;
use CetechDeliveryEngine\Domain\Shipment\ShipmentEvent;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Domain\Supplier\OriginRepositoryInterface;
use CetechDeliveryEngine\Domain\Supplier\SupplierRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationRuleRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;
use CetechDeliveryEngine\Presentation\Cli\ConfigReadCommand;
use CetechDeliveryEngine\Presentation\Cli\PauseReadCommand;
use CetechDeliveryEngine\Presentation\Cli\ShipmentReadCommand;
use CetechDeliveryEngine\Presentation\Cli\SimulateCommand;
use CetechDeliveryEngine\Presentation\Cli\StatusCommand;
use CetechDeliveryEngine\Tests\Support\Cli\RecordingCliOutput;
use CetechDeliveryEngine\Tests\Support\EmergencyPause\EmergencyPauseFixture;
use CetechDeliveryEngine\Tests\Support\Pickup\InMemoryPickupScheduleStore;
use CetechDeliveryEngine\Tests\Support\Rest\InMemoryDeliveryOfferRepository;
use CetechDeliveryEngine\Tests\Support\Rest\RestOrderFixtures;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;
use CetechDeliveryEngine\Tests\Unit\Shipment\ShipmentCreationFixtures;
use PHPUnit\Framework\Attributes\DataProvider;

final class ReadCommandsTest extends RestTestCase {

	private ServiceContainer $services;
	private RecordingCliOutput $out;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_options'] = []; // Another suite may have left a switch on; the base class restores it.
		$this->services = new ServiceContainer();
		$this->out      = new RecordingCliOutput();
		$this->bind( FeatureFlags::class, new FeatureFlags() );
		$this->bind( ShipmentPublicView::class, new ShipmentPublicView( self::references() ) );
	}

	/** @return iterable<string, array{list<DiagnosticSeverity>, array<string, string|bool>, int, list<string>}> */
	public static function doctor_results(): iterable {
		$warning = DiagnosticSeverity::Warning;
		yield 'clean' => [ [ DiagnosticSeverity::Ok ], [], 0, [] ];
		yield 'warnings pass' => [ [ $warning ], [], 0, [ 'warning' ] ];
		yield 'warnings fail when strict' => [ [ $warning ], [ 'strict' => true ], 1, [ 'warning' ] ];
		yield 'errors fail and come first' => [ [ $warning, DiagnosticSeverity::Error ], [], 1, [ 'error', 'warning' ] ];
		yield 'a hidden warning still counts' => [ [ $warning ], [ 'severity' => 'error', 'strict' => true ], 1, [] ];
	}

	/**
	 * @param list<DiagnosticSeverity>   $severities
	 * @param array<string, string|bool> $options
	 * @param list<string>               $shown
	 */
	#[DataProvider( 'doctor_results' )]
	public function test_doctor_exit_code_and_filter( array $severities, array $options, int $exit, array $shown ): void {
		$this->health( ...$severities );
		( new StatusCommand( $this->services, $this->out ) )->doctor( [], $options );

		self::assertSame( $exit, $this->out->exit_code );
		self::assertSame( $shown, array_column( (array) $this->out->rows, 'severity' ) );
	}

	public function test_doctor_reports_a_module_that_did_not_start(): void {
		$this->health();
		ini_set( 'error_log', '/dev/null' );
		PluginModules::failures( $this->services )->record( 'rest_api', 'register', new \RuntimeException( 'secret detail' ) );
		ini_restore( 'error_log' );
		( new StatusCommand( $this->services, $this->out ) )->doctor( [], [] );

		self::assertSame( 1, $this->out->exit_code );
		self::assertSame( [ 'module_failed' ], array_column( (array) $this->out->rows, 'code' ) );
		self::assertStringNotContainsString( 'secret detail', $this->out->printed() );
	}

	public function test_an_unexpected_failure_shows_its_class_and_never_its_message(): void {
		$previous = ini_set( 'error_log', '/dev/null' );
		$this->bind( ConfigurationHealthChecker::class, new class() {
			public function run(): array { throw new \DomainException( 'supplier Acme cost 9.99' ); }
		} );
		( new StatusCommand( $this->services, $this->out ) )->doctor( [], [] );
		ini_set( 'error_log', (string) $previous );

		self::assertSame( 1, $this->out->exit_code );
		self::assertStringContainsString( 'DomainException', $this->out->errors[0] );
		self::assertStringNotContainsString( 'Acme', $this->out->printed() );
	}

	public function test_switches_show_the_value_beside_the_shipped_default(): void {
		update_option( 'cetech_de_enable_rest_api', 1 );
		( new ConfigReadCommand( $this->services, $this->out ) )->switches( [], [] );

		$rows = array_column( (array) $this->out->rows, null, 'switch' );
		self::assertCount( count( ( new FeatureFlags() )->defaults() ), $rows );
		self::assertTrue( $rows['enable_rest_api']['on'] );
		self::assertFalse( $rows['enable_rest_api']['default'] );
	}

	public function test_validate_only_dry_runs_and_drops_private_sources(): void {
		$importer = new class() {
			/** @var list<array{string, ConfigImportConflictMode, bool, bool}> */
			public array $calls = [];
			public ?ConfigurationPackage $package = null;
			public function flatten( ConfigurationPackage $package ): array {
				$this->package = $package;
				return [ [ 'section' => 'rate_cards', 'code' => 'A', 'row' => [], 'fault' => null ], [ 'section' => 'rate_cards', 'code' => 'B', 'row' => [], 'fault' => null ] ];
			}
			public function apply_item( string $section, array $row, ConfigImportConflictMode $mode, bool $dry_run, bool $allow_private ): array {
				$this->calls[] = [ $section, $mode, $dry_run, $allow_private ];
				return 1 === count( $this->calls ) ? [ 'outcome' => 'changed', 'error_code' => null, 'error_summary' => null ] : [ 'outcome' => 'failed', 'error_code' => 'missing_reference', 'error_summary' => 'No.' ];
			}
		};
		$this->bind( ConfigurationImporter::class, $importer );
		$file = (string) tempnam( sys_get_temp_dir(), 'cde' );
		file_put_contents( $file, ConfigurationPackage::create( '1', '12', [ 'suppliers' => [ [ 'internal_code' => 'S' ] ], 'rate_cards' => [] ], true )->to_json() );
		try {
			( new ConfigReadCommand( $this->services, $this->out ) )->validate( [ $file ], [ 'mode' => 'replace' ] );
		} finally {
			unlink( $file );
		}

		self::assertSame( [ [ 'rate_cards', ConfigImportConflictMode::Replace, true, false ], [ 'rate_cards', ConfigImportConflictMode::Replace, true, false ] ], $importer->calls );
		self::assertArrayNotHasKey( 'suppliers', $importer->package->sections );
		self::assertSame( [ 'changed', 'failed' ], array_column( (array) $this->out->rows, 'outcome' ) );
		self::assertSame( 1, $this->out->exit_code );
	}

	public function test_validate_accepts_a_row_that_points_at_another_new_row_of_the_package(): void {
		$importer = new class() {
			public function flatten( ConfigurationPackage $package ): array {
				$card = static fn ( string $code, string $offer, string $area ): array => [ 'section' => 'rate_cards', 'code' => $code, 'row' => [ 'delivery_offer_code' => $offer, 'destination_zone_code' => $area ], 'fault' => null ];
				return [
					[ 'section' => 'delivery_areas', 'code' => 'new-area', 'row' => [], 'fault' => null ],
					[ 'section' => 'delivery_area_rules', 'code' => 'r', 'row' => [ 'zone_code' => 'new-area' ], 'fault' => null ],
					$card( 'both-known', 'stored-offer', 'new-area' ),
					$card( 'no-area', 'stored-offer', 'typo' ),
					$card( 'no-offer', 'typo', 'new-area' ),
				];
			}
			public function apply_item( string $section, array $row, ConfigImportConflictMode $mode, bool $dry_run, bool $allow_private ): array {
				return 'delivery_areas' === $section ? [ 'outcome' => 'changed' ] : [ 'outcome' => 'failed', 'error_code' => 'missing_reference', 'error_summary' => 'No.' ];
			}
		};
		$known = static fn ( string $stored ): object => new class( $stored ) {
			public function __construct( private string $stored ) {}
			public function findByCode( string $code ): ?array { return $code === $this->stored ? [ 'id' => 1 ] : null; }
		};
		$this->bind( ConfigurationImporter::class, $importer );
		$this->bind( DeliveryOfferRepositoryInterface::class, $known( 'stored-offer' ) );
		$this->bind( DestinationZoneRepositoryInterface::class, $known( 'stored-area' ) );
		$file = (string) tempnam( sys_get_temp_dir(), 'cde' );
		file_put_contents( $file, ConfigurationPackage::create( '1', '12', [], false )->to_json() );
		try {
			( new ConfigReadCommand( $this->services, $this->out ) )->validate( [ $file ], [] );
		} finally {
			unlink( $file );
		}

		self::assertSame( [ 'changed', 'changed', 'changed', 'failed', 'failed' ], array_column( (array) $this->out->rows, 'outcome' ) );
		self::assertSame( 'added_by_this_package', $this->out->rows[2]['reason'] );
	}

	/** The real importer: a new area with one rule that can never match must fail here, as it does in the import. */
	public function test_validate_fails_an_unusable_rule_of_an_area_the_package_adds(): void {
		$rules = [ [ 'zone_code' => 'new-area', 'rule_type' => 'country', 'rule_value' => 'GH' ], [ 'zone_code' => 'new-area', 'rule_type' => 'state', 'rule_value' => 'AH' ] ];
		foreach ( [ 'skip_conflicts' => [ 'changed', 'failed', 'failed' ], 'replace' => [ 'changed', 'failed' ] ] as $mode => $outcomes ) {
			$this->out = new RecordingCliOutput();
			$this->validate_with_the_real_importer( [ 'delivery_areas' => [ [ 'internal_code' => 'new-area' ] ], 'delivery_area_rules' => $rules ], $mode );
			self::assertSame( $outcomes, array_column( (array) $this->out->rows, 'outcome' ), $mode );
			self::assertSame( 'invalid_rule', $this->out->rows[1]['reason'], $mode );
			self::assertSame( 1, $this->out->exit_code, $mode );
		}

		$rules[1]['rule_type'] = 'region';
		$this->out             = new RecordingCliOutput();
		$this->validate_with_the_real_importer( [ 'delivery_areas' => [ [ 'internal_code' => 'new-area' ] ], 'delivery_area_rules' => $rules ], 'skip_conflicts' );
		self::assertSame( [ 'changed', 'changed', 'changed' ], array_column( (array) $this->out->rows, 'outcome' ) );
		self::assertSame( 0, $this->out->exit_code );
	}

	public function test_validate_refuses_stream_wrappers_and_missing_files(): void {
		foreach ( [ 'http://example.test/p.json', 'data://text/plain,{}', '/no/such/file.json' ] as $file ) {
			$this->out = new RecordingCliOutput();
			( new ConfigReadCommand( $this->services, $this->out ) )->validate( [ $file ], [] );
			self::assertSame( [ 'The package file cannot be read.' ], $this->out->errors, $file );
		}
	}

	public function test_shipment_commands_print_no_private_value(): void {
		$shipments = ShipmentCreationFixtures::repository();
		$this->bind( ShipmentRepositoryInterface::class, $shipments );
		$id = $shipments->create( RestOrderFixtures::shipment( 1042, RestOrderFixtures::first_group_id(), ShipmentStatus::Dispatched, 1 ) )->id;
		$shipments->appendEvent( ShipmentEvent::create( $id, ShipmentEventType::Created, ShipmentEventSource::System, null, ShipmentStatus::Dispatched, 'On its way', RestOrderFixtures::PRIVATE_NOTE, 7 ) );

		$command = new ShipmentReadCommand( $this->services, $this->out );
		$command->list( [], [ 'order' => '1042' ] );
		self::assertSame( [ $id ], array_column( (array) $this->out->rows, 'id' ) );
		$printed = $this->out->printed();
		$command->get( [ (string) $id ], [] );
		self::assertSame( 1042, $this->out->record['order_id'] ?? null );
		$command->history( [ (string) $id ], [] );
		self::assertTrue( $this->out->rows[0]['has_private_note'] );
		self::assertSame( 'On its way', $this->out->rows[0]['public_note'] );
		$printed .= $this->out->printed();

		foreach ( RestOrderFixtures::private_values() as $private ) {
			self::assertStringNotContainsString( $private, $printed );
		}
		self::assertSame( [], $this->out->errors );
	}

	/** @return iterable<string, array{string, list<string>, array<string, string|bool>, string}> */
	public static function bad_shipment_input(): iterable {
		yield 'unknown status' => [ 'list', [], [ 'status' => 'lost' ], '--status must be one of' ];
		yield 'order zero is not every order' => [ 'list', [], [ 'order' => '0' ], '--order must be a whole number' ];
		yield 'text page' => [ 'list', [], [ 'page' => '2x' ], '--page must be a whole number' ];
		yield 'too many' => [ 'list', [], [ 'per-page' => '101' ], '--per-page must be 100 or less' ];
		yield 'bad format' => [ 'list', [], [ 'format' => 'xml' ], '--format must be one of' ];
		yield 'missing shipment' => [ 'get', [ '999' ], [], 'Shipment 999 was not found.' ];
		yield 'id with text' => [ 'history', [ '1 or 1' ], [], 'The shipment ID must be a whole number' ];
	}

	/**
	 * @param list<string>               $args
	 * @param array<string, string|bool> $options
	 */
	#[DataProvider( 'bad_shipment_input' )]
	public function test_malformed_input_is_refused_and_never_widened( string $method, array $args, array $options, string $message ): void {
		$this->bind( ShipmentRepositoryInterface::class, ShipmentCreationFixtures::repository() );
		( new ShipmentReadCommand( $this->services, $this->out ) )->$method( $args, $options );

		self::assertSame( 1, $this->out->exit_code );
		self::assertStringStartsWith( $message, $this->out->errors[0] );
		self::assertNull( $this->out->rows );
	}

	public function test_a_numeric_default_from_the_help_text_is_accepted(): void {
		$this->bind( ShipmentRepositoryInterface::class, ShipmentCreationFixtures::repository() );
		( new ShipmentReadCommand( $this->services, $this->out ) )->list( [], [ 'page' => 1, 'per-page' => 20 ] );

		self::assertSame( [], $this->out->errors );
		self::assertSame( [], $this->out->rows );
	}

	public function test_pause_status_reads_every_state_and_writes_none(): void {
		$pause   = $this->pause();
		$command = new PauseReadCommand( $this->services, $this->out );

		$command->status( [], [ 'exit-code' => true ] );
		self::assertSame( 'open', $this->out->record['checkout'] ?? null );
		self::assertSame( 0, $this->out->exit_code );

		$pause->now = time();
		$pause->service()->pause( EmergencyPauseFixture::ADMIN, 1, 'Flood in Accra', $pause->local( 7200 ) );
		$writes = $pause->store->writes;
		$command->status( [], [] );
		self::assertSame( [ 'paused', 'Flood in Accra', EmergencyPauseFixture::ADMIN ], [ $this->out->record['checkout'], $this->out->record['reason'], $this->out->record['paused_by_user_id'] ] );
		self::assertSame( 0, $this->out->exit_code );
		$command->status( [], [ 'exit-code' => true ] );
		self::assertSame( 1, $this->out->exit_code );
		self::assertSame( $writes, $pause->store->writes );

		$command->history( [], [] );
		self::assertSame( [ 'pause' ], array_column( (array) $this->out->rows, 'action' ) );
	}

	public function test_an_ended_pause_is_open_and_the_automatic_resume_is_left_unwritten(): void {
		$pause      = $this->pause();
		$pause->now = time() - 86400;
		$pause->service()->pause( EmergencyPauseFixture::ADMIN, 1, 'Flood', $pause->local( 3600 ) );
		$stored = $pause->store->value;
		( new PauseReadCommand( $this->services, $this->out ) )->status( [], [ 'exit-code' => true ] );

		self::assertSame( 'open', $this->out->record['checkout'] ?? null );
		self::assertNull( $this->out->record['reason'] );
		self::assertSame( 0, $this->out->exit_code );
		self::assertStringContainsString( 'not recorded yet', $this->out->notes[0] );
		self::assertSame( $stored, $pause->store->value );
	}

	public function test_an_unreadable_pause_is_unknown_and_never_open(): void {
		foreach ( [ 'fails', 'garbage' ] as $case ) {
			$pause = $this->pause();
			if ( 'fails' === $case ) {
				$pause->store->fail_reads = true;
			} else {
				$pause->store->value = 'garbage';
			}
			$this->out = new RecordingCliOutput();
			( new PauseReadCommand( $this->services, $this->out ) )->status( [], [] );
			self::assertNull( $this->out->record, $case );
			self::assertSame( 1, $this->out->exit_code, $case );
			self::assertStringContainsString( 'unknown', $this->out->errors[0], $case );
		}
	}

	public function test_simulate_product_shows_the_storefront_payload(): void {
		$GLOBALS['cetech_de_test_wc_products'] = [ 10 => new \WC_Product( [ 'id' => 10, 'type' => 'simple' ] ), 11 => new \WC_Product( [ 'id' => 11, 'type' => 'variable' ] ) ];
		$shop = new class() {
			/** @var list<array<mixed>> */
			public array $calls = [];
			public function build_payload( int $product, int $variation, object $location, int $quantity ): array {
				$this->calls[] = [ $product, $variation, $location->country, $quantity ];
				return [ 'status' => 'need_precision', 'message' => 'Choose a town.', 'options' => [] ];
			}
		};
		$this->bind( MatchingLocationOptionsEndpoint::class, $shop );
		$command = new SimulateCommand( $this->services, $this->out );

		$command->product( [ '10' ], [ 'country' => 'GH' ] );
		self::assertStringContainsString( 'switched off', $this->out->errors[0] );

		update_option( 'cetech_de_enable_product_delivery_selector', 1 );
		$command->product( [ '10' ], [ 'country' => 'gh', 'quantity' => '3' ] );
		self::assertSame( [ [ 10, 0, 'GH', 3 ] ], $shop->calls );
		self::assertSame( [ 'Result: need_precision. Choose a town.' ], $this->out->notes );

		$command->product( [ '11' ], [ 'country' => 'GH' ] );
		self::assertStringContainsString( 'has variations', $this->out->errors[1] );
		self::assertCount( 1, $shop->calls );
	}

	public function test_simulate_area_keeps_the_order_of_use(): void {
		$this->bind( DestinationZoneMatcher::class, new class() {
			public function match_all( string $country, string $state, string $city, string $postcode ): array {
				return 'GH' === $country ? [ [ 'id' => 9, 'internal_code' => 'tema', 'internal_name' => 'Tema', 'priority' => 5 ], [ 'id' => 2, 'internal_code' => 'rest', 'internal_name' => 'Rest', 'priority' => 100, 'is_fallback' => 1 ] ] : [];
			}
		} );
		$command = new SimulateCommand( $this->services, $this->out );
		$command->area( [], [ 'country' => 'GH' ] );
		self::assertSame( [ [ 1, 'tema', false ], [ 2, 'rest', true ] ], array_map( static fn ( array $r ): array => [ $r['order'], $r['code'], $r['is_fallback'] ], (array) $this->out->rows ) );

		$command->area( [], [ 'country' => 'FR' ] );
		self::assertSame( [], $this->out->rows );
		$command->area( [], [ 'country' => 'Ghana' ] );
		self::assertStringContainsString( 'two-letter', $this->out->errors[0] );
	}

	public function test_simulate_date_asks_the_rules_for_the_shop_time(): void {
		$this->bind( DeliveryOfferRepositoryInterface::class, new InMemoryDeliveryOfferRepository( [ InMemoryDeliveryOfferRepository::row( 4, 'Standard', null ) ] ) );
		$rules = new class() implements PromiseDateProvider {
			public ?PromiseDateRequest $request = null;
			public function promise_for( PromiseDateRequest $request ): ?PromiseDisplay {
				$this->request = $request;
				return PromiseDisplay::window( '2027-01-18', '2027-01-20', 'UTC', 'promise:site:abc' );
			}
		};
		$this->bind( PromiseDateProvider::class, $rules );
		$command = new SimulateCommand( $this->services, $this->out );
		$options = [ 'option' => 'INTERNAL-CODE-4', 'availability' => 'in_store', 'at' => '2027-01-15 14:30' ];

		$command->date( [], $options );
		self::assertNull( $rules->request, 'Nothing is asked while the switch is off.' );

		update_option( 'cetech_de_enable_promised_dates', 1 );
		$command->date( [], $options );
		self::assertSame( [ 4, 'in_store', '2027-01-15 14:30' ], [ $rules->request?->delivery_offer_id, $rules->request?->fulfilment_availability, $rules->request?->at->format( 'Y-m-d H:i' ) ] );
		self::assertSame( [ true, '2027-01-18', '2027-01-20' ], [ $this->out->record['promised'], $this->out->record['from'], $this->out->record['to'] ] );

		$command->date( [], [ 'at' => '2027-02-30 10:00' ] + $options );
		self::assertStringStartsWith( '--at must look like', $this->out->errors[1] );
		$command->date( [], [ 'option' => '5' ] );
		self::assertSame( 'Delivery Option "5" was not found.', $this->out->errors[2] );
	}

	public function test_pickup_hours_for_a_location_in_the_same_package_are_not_a_missing_reference(): void {
		$hours = static fn ( string $code ): array => [ 'pickup_location_code' => $code, 'daily_capacity' => 5, 'preparation_days' => 0 ];
		$this->validate_with_the_real_importer( [ 'pickup_locations' => [ [ 'internal_code' => 'SHOP' ] ], 'pickup_schedules' => [ $hours( 'SHOP' ), $hours( 'GONE' ) ] ], 'skip_conflicts' );

		self::assertSame( [ null, 'added_by_this_package', 'missing_reference' ], array_column( $this->out->rows, 'reason' ) );
	}

	/** @param array<string, mixed> $sections */
	private function validate_with_the_real_importer( array $sections, string $mode ): void {
		$offers = $this->createStub( DeliveryOfferRepositoryInterface::class );
		$zones  = $this->createStub( DestinationZoneRepositoryInterface::class );
		$this->bind( DeliveryOfferRepositoryInterface::class, $offers );
		$pickups = $this->createStub( PickupLocationRepositoryInterface::class );
		$this->bind( DestinationZoneRepositoryInterface::class, $zones );
		$this->bind( PickupLocationRepositoryInterface::class, $pickups );
		$this->bind(
			ConfigurationImporter::class,
			new ConfigurationImporter(
				$offers,
				$zones,
				$this->createStub( DestinationRuleRepositoryInterface::class ),
				$this->createStub( RateCardRepositoryInterface::class ),
				$this->createStub( LogisticsProfileRepositoryInterface::class ),
				$pickups,
				$this->createStub( SupplierRepositoryInterface::class ),
				$this->createStub( OriginRepositoryInterface::class ),
				schedules: new InMemoryPickupScheduleStore()
			)
		);
		$file = (string) tempnam( sys_get_temp_dir(), 'cde' );
		file_put_contents( $file, ConfigurationPackage::create( '1', '12', $sections, false )->to_json() );
		try {
			( new ConfigReadCommand( $this->services, $this->out ) )->validate( [ $file ], [ 'mode' => $mode ] );
		} finally {
			unlink( $file );
		}
	}

	private function health( DiagnosticSeverity ...$severities ): void {
		$results = array_map( static fn ( DiagnosticSeverity $s ): ConfigurationDiagnostic => new ConfigurationDiagnostic( $s, 'code', 'Title', 'Message' ), $severities );
		$this->bind( ConfigurationHealthChecker::class, new class( $results ) {
			public function __construct( private array $results ) {}
			public function run(): array { return [ 'diagnostics' => $this->results ]; }
		} );
	}

	private function pause(): EmergencyPauseFixture {
		$pause = new EmergencyPauseFixture();
		$this->bind( EmergencyPauseStore::class, $pause->store );
		$this->bind( AuditLogRepositoryInterface::class, $pause->audit );

		return $pause;
	}

	private function bind( string $id, object $service ): void {
		$this->services->bind( $id, static fn (): object => $service );
	}
}
