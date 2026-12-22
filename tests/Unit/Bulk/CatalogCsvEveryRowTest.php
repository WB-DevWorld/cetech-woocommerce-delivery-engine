<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Bulk;

use CetechDeliveryEngine\Application\Bulk\BulkJobEngine;
use CetechDeliveryEngine\Application\Bulk\BulkJobWorker;
use CetechDeliveryEngine\Application\Bulk\Catalog\CatalogScopeMutator;
use CetechDeliveryEngine\Application\Bulk\Catalog\CatalogTarget;
use CetechDeliveryEngine\Application\Bulk\Catalog\CatalogTargetDefinition;
use CetechDeliveryEngine\Application\Bulk\Catalog\InMemoryCatalogTargetQuery;
use CetechDeliveryEngine\Application\Bulk\ImportExport\CatalogCsvMapper;
use CetechDeliveryEngine\Application\Bulk\Queue\InMemoryBoundedQueue;
use CetechDeliveryEngine\Application\Configuration\EffectiveConfigurationValidator;
use CetechDeliveryEngine\Domain\Bulk\BulkJob;
use CetechDeliveryEngine\Domain\Bulk\BulkJobItem;
use CetechDeliveryEngine\Domain\Configuration\CollectionFieldInstruction;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldKey;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationScope;
use CetechDeliveryEngine\Domain\Configuration\ScalarFieldInstruction;
use CetechDeliveryEngine\Domain\Configuration\ScopedConfiguration;
use CetechDeliveryEngine\Domain\Enum\BulkJobStatus;
use CetechDeliveryEngine\Domain\Enum\BulkOperationType;
use CetechDeliveryEngine\Domain\Enum\ConfigurationScopeType;
use CetechDeliveryEngine\Domain\Enum\ConfigurationSource;
use CetechDeliveryEngine\Domain\Enum\FulfilmentAvailability;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Infrastructure\Persistence\InMemoryBulkJobRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\InMemoryScopedConfigurationRepository;
use CetechDeliveryEngine\Presentation\Admin\BulkJobTargetLabelResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every data row of a catalog CSV is applied or reported with its line, through the real engine and worker. */
final class CatalogCsvEveryRowTest extends TestCase {

	private InMemoryScopedConfigurationRepository $scopes;
	private InMemoryBulkJobRepository $jobs;
	private InMemoryBoundedQueue $queue;
	private BulkJobEngine $engine;

	protected function setUp(): void {
		$targets = new InMemoryCatalogTargetQuery();
		$targets->add( new CatalogTarget( CatalogTargetDefinition::TARGET_PRODUCT, 101, 'LAMP' ) );
		$targets->add( new CatalogTarget( CatalogTargetDefinition::TARGET_PRODUCT, 201, 'CHAIR' ) );
		$targets->add( new CatalogTarget( CatalogTargetDefinition::TARGET_VARIATION, 202, 'CHAIR-OAK', 201 ) );
		$this->scopes = new InMemoryScopedConfigurationRepository();
		$this->jobs   = new InMemoryBulkJobRepository();
		$this->queue  = new InMemoryBoundedQueue();
		$this->engine = new BulkJobEngine(
			$this->jobs,
			$this->queue,
			new BulkJobWorker( $this->jobs, $targets, new CatalogScopeMutator( $this->scopes, new EffectiveConfigurationValidator() ), $this->queue, 30, null, null, new CatalogCsvMapper() )
		);
	}

	private const HEADER = "de_scope,product_id,sku,de_slice,de_eta_mode,de_eta_value\n";

	/** @return iterable<string, array{int}> */
	public static function batch_sizes(): iterable {
		yield 'one row per batch' => [ 1 ];
		yield 'all rows in one batch' => [ 25 ];
	}

	#[DataProvider( 'batch_sizes' )]
	public function test_every_site_wide_row_is_imported_and_undone( int $batch ): void {
		$this->save( ConfigurationScopeType::Global, 0, 'in_store', null, 'Old' );
		$this->save( ConfigurationScopeType::Global, 0, 'in_warehouse', null, 'Old' );

		$job = $this->import( self::HEADER . "global,,,in_store,override,A\nglobal,,,in_warehouse,override,B\n", $batch );

		self::assertSame( 'A', $this->eta( ConfigurationScopeType::Global, 0, 'in_store' ) );
		self::assertSame( 'B', $this->eta( ConfigurationScopeType::Global, 0, 'in_warehouse' ) );
		self::assertSame( [ 2, 2, 2 ], [ $job->total_count, $job->changed_count, $this->jobs->count_items( (int) $job->id ) ] );

		$undo = $this->undo( $job );
		self::assertSame( BulkJobStatus::RolledBack, $undo->status );
		self::assertSame( 2, $undo->summary['rollback_restored'] );
		self::assertSame( 'Old', $this->eta( ConfigurationScopeType::Global, 0, 'in_store' ) );
		self::assertSame( 'Old', $this->eta( ConfigurationScopeType::Global, 0, 'in_warehouse' ) );
	}

	/** @return iterable<string, array{string}> */
	public static function product_columns(): iterable {
		yield 'by product id' => [ '101,' ];
		yield 'by SKU' => [ ',LAMP' ];
		yield 'by both' => [ '101,LAMP' ];
	}

	#[DataProvider( 'product_columns' )]
	public function test_every_fulfilment_type_row_of_one_product_is_imported_and_undone( string $product ): void {
		foreach ( [ '', 'in_store', 'in_warehouse' ] as $slice ) {
			$this->save( ConfigurationScopeType::Product, 101, $slice, null, 'Old' );
		}

		$job = $this->import( self::HEADER . "product,{$product},,override,A\nproduct,{$product},in_store,override,B\nproduct,{$product},in_warehouse,override,C\n" );

		self::assertSame( [ 'A', 'B', 'C' ], $this->lamp() );
		self::assertSame( 3, $job->changed_count );

		$undo = $this->undo( $job );
		self::assertSame( BulkJobStatus::RolledBack, $undo->status );
		self::assertSame( [ 'Old', 'Old', 'Old' ], $this->lamp() );
	}

	#[DataProvider( 'batch_sizes' )]
	public function test_rows_for_the_same_setting_apply_in_file_order_and_undo_in_reverse( int $batch ): void {
		$this->save( ConfigurationScopeType::Product, 101, '', null, 'Old' );

		$job = $this->import( self::HEADER . "product,101,,,override,First\nproduct,,LAMP,,override,Second\nproduct,101,,,override,Third\n", $batch );

		self::assertSame( 'Third', $this->eta( ConfigurationScopeType::Product, 101 ) );
		self::assertSame( 3, $job->changed_count );

		$undo = $this->undo( $job );
		self::assertSame( BulkJobStatus::RolledBack, $undo->status );
		self::assertSame( 3, $undo->summary['rollback_restored'] );
		self::assertSame( 'Old', $this->eta( ConfigurationScopeType::Product, 101 ) );
	}

	public function test_each_row_that_cannot_be_applied_says_which_line_and_why(): void {
		$this->save( ConfigurationScopeType::Product, 101, '', null, 'Old' );

		$job = $this->import(
			self::HEADER
			. "product,,,,override,A\n"
			. "product,,GHOST,,override,B\n"
			. "\n"
			. "product,,,,override,C\n"
			. "product,101,,nowhere,override,D\n"
			. "product,101,,,override,New\n"
		);

		self::assertSame( 'New', $this->eta( ConfigurationScopeType::Product, 101 ) );
		self::assertSame( [ 1, 4 ], [ $job->changed_count, $job->failed_count + $job->skipped_count ] );
		$reasons = array_map( static fn ( BulkJobItem $item ): ?string => $item->error_summary, $this->jobs->list_items( (int) $job->id ) );
		self::assertSame(
			[
				'Line 2: SKU or product_id is required.',
				'Line 3: No catalog item matches this SKU.',
				'Line 5: SKU or product_id is required.',
				'Line 6: unknown de_slice "nowhere"; use a fulfilment type key or leave it blank.',
				null,
			],
			$reasons
		);
	}

	public function test_a_row_that_cannot_be_undone_says_which_line_and_why(): void {
		$this->save( ConfigurationScopeType::Product, 101, '', null, 'Old' );
		$this->save( ConfigurationScopeType::Product, 101, 'in_store', null, 'Old' );
		$this->save( ConfigurationScopeType::Product, 101, 'in_warehouse', null, 'Old' );
		$job = $this->import( self::HEADER . "product,101,,in_store,override,A\nproduct,101,,in_warehouse,override,B\n" );
		$this->save( ConfigurationScopeType::Product, 101, 'in_warehouse', null, 'Edited' );

		$undo = $this->undo( $job );

		self::assertSame( 'Old', $this->eta( ConfigurationScopeType::Product, 101, 'in_store' ) );
		self::assertSame( 'Edited', $this->eta( ConfigurationScopeType::Product, 101, 'in_warehouse' ) );
		$reasons = array_values( array_filter( array_map( static fn ( BulkJobItem $item ): ?string => $item->error_summary, $this->jobs->list_items( (int) $undo->id ) ) ) );
		self::assertCount( 1, $reasons );
		self::assertStringStartsWith( 'Line 3: ', $reasons[0] );
	}

	public function test_reading_the_file_again_after_an_interruption_adds_no_rows(): void {
		$job = $this->preview( self::HEADER . "global,,,in_store,override,A\nglobal,,,in_warehouse,override,B\nproduct,101,,in_store,override,C\nproduct,101,,in_warehouse,override,D\n" );
		self::assertSame( 4, $this->jobs->count_items( (int) $job->id ) );

		// The worker stopped after storing the rows and before storing how far it had read.
		$this->jobs->save_job( $job->with( [ 'status' => BulkJobStatus::Previewing, 'checkpoint_cursor' => '0', 'enumeration_complete' => false ] ) );
		$this->queue->enqueue_job_tick( (int) $job->id );
		$this->drain();

		self::assertSame( 4, $this->jobs->count_items( (int) $job->id ) );
	}

	public function test_a_row_with_very_many_faults_keeps_a_reason_that_fits_the_database(): void {
		$job  = $this->preview( self::HEADER . 'product,101,,' . str_repeat( 'x', 900 ) . ",wrong,A\n" );
		$item = $this->jobs->list_items( (int) $job->id )[0];

		self::assertStringStartsWith( 'Line 2: unknown de_slice', (string) $item->error_summary );
		self::assertSame( 500, mb_strlen( (string) $item->error_summary ) );
	}

	public function test_a_file_that_cannot_be_read_fails_with_the_reason(): void {
		$job = $this->preview( "de_format_version,de_scope,product_id,de_eta_mode,de_eta_value\n9,product,101,override,A\n" );

		self::assertSame( BulkJobStatus::Failed, $job->status );
		self::assertStringContainsString( 'Unsupported catalog CSV format version "9"', (string) $job->error_summary );
	}

	public function test_a_preview_from_an_older_version_that_left_rows_out_is_refused(): void {
		$job = $this->preview( self::HEADER . "global,,,in_store,override,A\n" );
		$job = $this->jobs->save_job( $job->with( [ 'total_count' => 2 ] ) );

		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Upload the CSV again' );
		$this->engine->apply( (int) $job->id, 1 );
	}

	public function test_the_job_page_shows_the_line_next_to_the_product(): void {
		$job    = $this->preview( self::HEADER . "product,101,LAMP,in_store,override,A\nproduct,,LAMP,,override,B\nglobal,,,in_warehouse,override,C\n" );
		$labels = new BulkJobTargetLabelResolver( [] );
		$shown  = array_map( static fn ( BulkJobItem $item ): array => $labels->display( $item ), $this->jobs->list_items( (int) $job->id ) );

		self::assertSame( [ 'LAMP', 'LAMP', 'Site-wide defaults' ], array_column( $shown, 'primary' ) );
		self::assertStringContainsString( 'Line 2', $shown[0]['secondary'] );
		self::assertStringContainsString( 'Line 3', $shown[1]['secondary'] );
		self::assertStringNotContainsString( '#0', $shown[1]['secondary'] );
		self::assertStringContainsString( 'Line 4', $shown[2]['secondary'] );
	}

	/** @return list<mixed> */
	private function lamp(): array {
		return array_map( fn ( string $slice ): mixed => $this->eta( ConfigurationScopeType::Product, 101, $slice ), [ '', 'in_store', 'in_warehouse' ] );
	}

	private function save( ConfigurationScopeType $type, int $id, string $slice, ?int $parent, string $eta ): void {
		$this->scopes->saveScopedConfiguration(
			new ScopedConfiguration(
				new ConfigurationScope( null, $type, $id, $slice, $parent, RecordStatus::Active, 1, ConfigurationSource::Native, null ),
				[
					ConfigurationFieldKey::FULFILMENT_AVAILABILITY => ScalarFieldInstruction::override( ConfigurationFieldKey::FULFILMENT_AVAILABILITY, FulfilmentAvailability::InStore->value ),
					ConfigurationFieldKey::FULFILMENT_CHOICE => ScalarFieldInstruction::override( ConfigurationFieldKey::FULFILMENT_CHOICE, FulfilmentChoice::Delivery->value ),
					ConfigurationFieldKey::PRIORITY => ScalarFieldInstruction::override( ConfigurationFieldKey::PRIORITY, 100 ),
					ConfigurationFieldKey::ESTIMATED_DELIVERY => ScalarFieldInstruction::override( ConfigurationFieldKey::ESTIMATED_DELIVERY, $eta ),
				],
				[ ConfigurationFieldKey::DELIVERY_OFFER_IDS => CollectionFieldInstruction::replace( ConfigurationFieldKey::DELIVERY_OFFER_IDS, [ 1 ] ) ]
			)
		);
	}

	private function eta( ConfigurationScopeType $type, int $id, string $slice = '' ): mixed {
		return $this->scopes->findByScopeAndSlice( $type, $id, $slice )?->scalars[ ConfigurationFieldKey::ESTIMATED_DELIVERY ]->value;
	}

	private function preview( string $csv, int $batch = 25 ): BulkJob {
		$job = $this->engine->create_preview(
			BulkOperationType::CatalogCsvImport,
			1,
			[ 'scope' => 'selected_ids', 'selected_ids' => [ 1 ], 'variation_policy' => 'preserve_overrides' ],
			[ 'csv' => $csv, 'allow_global' => true ],
			$batch
		);
		$this->drain();

		return $this->jobs->find_job( (int) $job->id );
	}

	private function import( string $csv, int $batch = 25 ): BulkJob {
		$job = $this->preview( $csv, $batch );
		$this->engine->apply( (int) $job->id, 1 );
		$this->drain();
		$job = $this->jobs->find_job( (int) $job->id );
		self::assertContains( $job?->status, [ BulkJobStatus::Completed, BulkJobStatus::CompletedWithErrors ] );

		return $job;
	}

	private function undo( BulkJob $job ): BulkJob {
		$undo = $this->engine->rollback( (int) $job->id, 1 );
		$this->drain();

		return $this->jobs->find_job( (int) $undo->id );
	}

	private function drain(): void {
		$ticks = 0;
		while ( null !== ( $id = $this->queue->next_job_id() ) ) {
			self::assertLessThan( 500, ++$ticks, 'The job did not finish.' );
			$this->engine->run_next_tick( $id );
		}
	}
}
