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
use CetechDeliveryEngine\Domain\Enum\BulkJobItemStatus;
use CetechDeliveryEngine\Domain\Enum\BulkJobStatus;
use CetechDeliveryEngine\Domain\Enum\BulkOperationType;
use CetechDeliveryEngine\Infrastructure\Persistence\InMemoryBulkJobRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\InMemoryScopedConfigurationRepository;
use CetechDeliveryEngine\Tests\Support\ImportStores\ImportLogisticsStore;
use CetechDeliveryEngine\Tests\Support\ImportStores\ImportOfferStore;
use CetechDeliveryEngine\Tests\Support\ImportStores\ImportOriginStore;
use CetechDeliveryEngine\Tests\Support\ImportStores\ImportPickupStore;
use CetechDeliveryEngine\Tests\Support\ImportStores\ImportRateCardStore;
use CetechDeliveryEngine\Tests\Support\ImportStores\ImportSupplierStore;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationRuleRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationZoneRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/Support/ImportStores.php';

/** Delivery Area rules that would never work are refused with the reason, through the real engine and worker. */
final class ConfigurationImportRuleCheckTest extends TestCase {

	private ImportOfferStore $offers;
	private InMemoryDestinationZoneRepository $zones;
	private InMemoryDestinationRuleRepository $rules;
	private ImportRateCardStore $rates;
	private ImportLogisticsStore $logistics;
	private ImportPickupStore $pickups;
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

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function bad_rules(): array {
		return [
			'unknown type'       => [ [ 'rule_type' => 'state', 'rule_value' => 'Ashanti' ], 'unknown rule type "state"; use country, region, city, postcode.' ],
			'type in capitals'   => [ [ 'rule_type' => 'City', 'rule_value' => 'Kumasi' ], 'unknown rule type "City"; use country, region, city, postcode.' ],
			'no type'            => [ [ 'rule_value' => 'Kumasi' ], 'unknown rule type ""; use country, region, city, postcode.' ],
			'no value'           => [ [ 'rule_type' => 'city', 'rule_value' => ' ' ], 'the rule has no value.' ],
			'unknown match mode' => [ [ 'rule_type' => 'postcode', 'rule_value' => 'AK', 'match_mode' => 'starts' ], 'unknown match mode "starts"; use exact, prefix.' ],
			'country by name'    => [ [ 'rule_type' => 'country', 'rule_value' => 'Ghana' ], '"Ghana" is not a two-letter country code.' ],
		];
	}

	/** @param array<string, mixed> $bad */
	#[DataProvider( 'bad_rules' )]
	public function test_a_rule_that_would_never_work_is_refused_with_its_place_and_reason( array $bad, string $reason ): void {
		foreach ( [ ConfigImportConflictMode::AddMissing, ConfigImportConflictMode::UpdateMatching, ConfigImportConflictMode::Replace ] as $mode ) {
			$this->setUp();
			$package = $this->rules_package( [ [ 'zone_code' => 'accra' ] + $this->rule( 'Accra' ), [ 'zone_code' => 'kumasi' ] + $bad ] );

			$preview = $this->preview( $package, $mode );
			self::assertContains( "Rule 2 in the file: {$reason} None of the rules of this Delivery Area were imported.", $this->reasons( $preview ) );

			$job = $this->import( $package, $mode );
			self::assertSame( BulkJobStatus::CompletedWithErrors, $job->status );
			self::assertSame( [ "Rule 2 in the file: {$reason} None of the rules of this Delivery Area were imported." ], $this->reasons( $job ) );
			self::assertSame( [ 'Accra' ], $this->rule_values( 'accra' ) );
			self::assertSame( [], $this->rule_values( 'kumasi' ) );
		}
	}

	public function test_one_bad_rule_refuses_every_rule_of_its_area_and_keeps_the_rules_already_there(): void {
		$rows = [ [ 'zone_code' => 'accra', 'rule_type' => 'country', 'rule_value' => 'GH' ], [ 'zone_code' => 'accra', 'rule_type' => 'state', 'rule_value' => 'Ashanti' ] ];
		foreach ( [ ConfigImportConflictMode::AddMissing, ConfigImportConflictMode::UpdateMatching, ConfigImportConflictMode::Replace ] as $mode ) {
			$this->setUp();
			$this->zones->save( [ 'internal_code' => 'accra', 'internal_name' => 'Accra' ] );
			$this->rules->replaceForZone( 1, [ $this->rule( 'Osu' ) ] );

			$job = $this->import( $this->rules_package( $rows ), $mode );

			self::assertSame( [ 'Osu' ], $this->rule_values( 'accra' ) );
			self::assertCount( ConfigImportConflictMode::Replace === $mode ? 1 : 2, $this->reasons( $job ) );
			self::assertStringStartsWith( 'Rule 2 in the file: unknown rule type "state"', $this->reasons( $job )[0] );
		}
	}

	public function test_a_fallback_area_is_not_imported_without_its_refused_rules(): void {
		$job = $this->import( $this->rules_package( [ [ 'zone_code' => 'accra', 'rule_type' => 'state', 'rule_value' => 'X' ] ], true ), ConfigImportConflictMode::AddMissing );

		self::assertNull( $this->zones->findByCode( 'accra' ) );
		self::assertNotNull( $this->zones->findByCode( 'kumasi' ) );
		self::assertStringEndsWith( 'so it was not imported either.', $this->reasons( $job )[0] );
	}

	public function test_a_preview_from_an_older_version_still_refuses_the_rule(): void {
		$job = $this->preview( $this->rules_package( [ [ 'zone_code' => 'accra', 'rule_type' => 'state', 'rule_value' => 'X' ] ] ), ConfigImportConflictMode::AddMissing );
		foreach ( $this->jobs->list_items( (int) $job->id ) as $item ) {
			$this->jobs->save_item( $item->with( [ 'result' => [ 'row' => $item->result['row'] ] ] ) );
		}
		$this->engine->apply( (int) $job->id, 1 );
		$this->drain();

		self::assertSame( [], $this->rule_values( 'accra' ) );
		self::assertStringContainsString( 'unknown rule type "state"', $this->reasons( $job )[0] );
	}

	public function test_a_long_list_of_faults_fits_the_database(): void {
		$rows = array_fill( 0, 40, [ 'zone_code' => 'accra', 'rule_type' => str_repeat( 'x', 900 ), 'rule_value' => 'X' ] );
		$job  = $this->import( $this->rules_package( $rows, true ), ConfigImportConflictMode::Replace );

		foreach ( $this->reasons( $job ) as $reason ) {
			self::assertLessThanOrEqual( 500, mb_strlen( $reason ) );
			self::assertStringContainsString( '38 more rules', $reason );
		}
	}

	/** @param list<array<string, mixed>> $rules */
	private function rules_package( array $rules, bool $fallback = false ): ConfigurationPackage {
		return ConfigurationPackage::create(
			'1',
			'1',
			[
				'delivery_areas'      => [ [ 'internal_code' => 'accra', 'internal_name' => 'Accra', 'is_fallback' => $fallback ? 1 : 0 ], [ 'internal_code' => 'kumasi', 'internal_name' => 'Kumasi' ] ],
				'delivery_area_rules' => $rules,
			],
			true
		);
	}

	/** @return list<string> */
	private function reasons( BulkJob $job ): array {
		$failed = array_filter( $this->jobs->list_items( (int) $job->id ), static fn ( BulkJobItem $item ): bool => BulkJobItemStatus::Failed === $item->status );

		return array_values( array_map( static fn ( BulkJobItem $item ): string => (string) $item->error_summary, $failed ) );
	}

	private function worker(): BulkJobWorker {
		return new BulkJobWorker(
			$this->jobs,
			new InMemoryCatalogTargetQuery(),
			new CatalogScopeMutator( $this->scopes, new EffectiveConfigurationValidator() ),
			$this->queue,
			30,
			null,
			new ConfigurationImporter( $this->offers, $this->zones, $this->rules, $this->rates, $this->logistics, $this->pickups, $this->suppliers, $this->origins, $this->scopes, new SiteWideDefaultsSettings() )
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
	private function drain(): void {
		$ticks = 0;
		while ( null !== ( $id = $this->queue->next_job_id() ) ) {
			self::assertLessThan( 500, ++$ticks, 'The job did not finish.' );
			$this->engine->run_next_tick( $id );
		}
	}
	/** @return array<string, mixed> */
	private function rule( string $value ): array {
		return [ 'rule_type' => 'city', 'rule_value' => $value, 'match_mode' => 'exact', 'priority' => 10 ];
	}
	/** @return list<string> */
	private function rule_values( string $zone_code ): array {
		return array_column( $this->rules->listByZoneId( (int) $this->zones->findByCode( $zone_code )['id'] ), 'rule_value' );
	}}
