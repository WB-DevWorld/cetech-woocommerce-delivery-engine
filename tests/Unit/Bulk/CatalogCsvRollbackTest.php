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
use PHPUnit\Framework\TestCase;

/** Undo of a catalog CSV import reaches the record each row changed, through the real engine and worker. */
final class CatalogCsvRollbackTest extends TestCase {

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

	public function test_rows_found_by_sku_are_restored(): void {
		$this->save( ConfigurationScopeType::Product, 101, '', null, 'Old' );
		$this->save( ConfigurationScopeType::Variation, 202, '', 201, 'Old' );
		$job = $this->import( "de_scope,sku,variation_sku,de_eta_mode,de_eta_value\nproduct,LAMP,,override,New\nvariation,CHAIR,CHAIR-OAK,override,New\n" );
		self::assertSame( 'New', $this->eta( ConfigurationScopeType::Product, 101 ) );
		self::assertSame( 'New', $this->eta( ConfigurationScopeType::Variation, 202 ) );

		$undo = $this->undo( $job );

		self::assertSame( 'Old', $this->eta( ConfigurationScopeType::Product, 101 ) );
		self::assertSame( 'Old', $this->eta( ConfigurationScopeType::Variation, 202 ) );
		self::assertSame( BulkJobStatus::RolledBack, $undo->status );
		self::assertSame( 2, $undo->summary['rollback_restored'] );
	}

	public function test_a_fulfilment_type_default_the_import_added_is_removed(): void {
		$job = $this->import( "de_scope,de_slice,de_eta_mode,de_eta_value\nglobal,in_store,override,New\n" );
		self::assertSame( 'New', $this->eta( ConfigurationScopeType::Global, 0, 'in_store' ) );

		$undo = $this->undo( $job );

		self::assertNull( $this->scopes->findByScopeAndSlice( ConfigurationScopeType::Global, 0, 'in_store' ) );
		self::assertSame( BulkJobStatus::RolledBack, $undo->status );
	}

	public function test_a_fulfilment_type_default_the_import_changed_is_restored(): void {
		$this->save( ConfigurationScopeType::Global, 0, 'in_store', null, 'Old' );
		$job = $this->import( "de_scope,de_slice,de_eta_mode,de_eta_value\nglobal,in_store,override,New\n" );
		self::assertSame( 'New', $this->eta( ConfigurationScopeType::Global, 0, 'in_store' ) );

		$undo = $this->undo( $job );

		self::assertSame( 'Old', $this->eta( ConfigurationScopeType::Global, 0, 'in_store' ) );
		self::assertSame( BulkJobStatus::RolledBack, $undo->status );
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

	private function import( string $csv ): BulkJob {
		$job = $this->engine->create_preview(
			BulkOperationType::CatalogCsvImport,
			1,
			[ 'scope' => 'selected_ids', 'selected_ids' => [ 1 ], 'variation_policy' => 'preserve_overrides' ],
			[ 'csv' => $csv, 'allow_global' => true ]
		);
		$this->drain();
		$this->engine->apply( (int) $job->id, 1 );
		$this->drain();
		$job = $this->jobs->find_job( (int) $job->id );
		self::assertSame( BulkJobStatus::Completed, $job?->status );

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
