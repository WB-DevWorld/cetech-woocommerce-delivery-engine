<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Cli;

use CetechDeliveryEngine\Application\Bulk\BulkJobEngine;
use CetechDeliveryEngine\Application\Bulk\BulkJobWorker;
use CetechDeliveryEngine\Application\Bulk\Catalog\CatalogScopeMutator;
use CetechDeliveryEngine\Application\Bulk\Catalog\InMemoryCatalogTargetQuery;
use CetechDeliveryEngine\Application\Bulk\Queue\InMemoryBoundedQueue;
use CetechDeliveryEngine\Application\Configuration\EffectiveConfigurationValidator;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Bulk\BulkJob;
use CetechDeliveryEngine\Domain\Enum\BulkJobStatus;
use CetechDeliveryEngine\Domain\Enum\BulkOperationType;
use CetechDeliveryEngine\Infrastructure\Persistence\InMemoryBulkJobRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\InMemoryScopedConfigurationRepository;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Cli\BulkCommand;
use CetechDeliveryEngine\Tests\Support\Cli\RecordingCliOutput;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class BulkCommandTest extends RestTestCase {

	private const ACTIONS = '[{"field_key":"fulfilment_availability","action":"set_override","value":"in_store"}]';

	private InMemoryBulkJobRepository $jobs;
	private RecordingCliOutput $out;
	private BulkCommand $command;

	protected function setUp(): void {
		parent::setUp();
		AdminPageAccess::bind( null );
		$GLOBALS['cetech_de_test_options'] = []; // Another suite may have left a switch on; the base class restores it.
		$GLOBALS['cetech_de_test_caps']    = [ 'manage_product_delivery_rules' => true ];
		$GLOBALS['cetech_de_test_user_id'] = 7;
		$this->jobs = new InMemoryBulkJobRepository();
		$queue      = new InMemoryBoundedQueue();
		$worker     = new BulkJobWorker(
			$this->jobs,
			new InMemoryCatalogTargetQuery(),
			new CatalogScopeMutator( new InMemoryScopedConfigurationRepository(), new EffectiveConfigurationValidator() ),
			$queue
		);
		$services = new ServiceContainer();
		$services->singleton( BulkJobEngine::class, fn (): BulkJobEngine => new BulkJobEngine( $this->jobs, $queue, $worker ) );
		$this->out     = new RecordingCliOutput();
		$this->command = new BulkCommand( $services, $this->out );
	}

	/** @return iterable<string, array{string, BulkJobStatus, BulkJobStatus}> */
	public static function changes(): iterable {
		yield 'apply' => [ 'apply', BulkJobStatus::Ready, BulkJobStatus::Queued ];
		yield 'cancel' => [ 'cancel', BulkJobStatus::Queued, BulkJobStatus::Cancelled ];
		yield 'rollback' => [ 'rollback', BulkJobStatus::Completed, BulkJobStatus::Completed ];
	}

	#[DataProvider( 'changes' )]
	public function test_a_change_needs_a_person_their_permission_and_a_yes( string $method, BulkJobStatus $before, BulkJobStatus $after ): void {
		$job = $this->job( BulkOperationType::CatalogUpdate, $before );

		$GLOBALS['cetech_de_test_user_id'] = 0;
		$this->command->$method( [ (string) $job ], [ 'yes' => true ] );
		$this->assert_refused( 'Add --user=<login>' );

		$GLOBALS['cetech_de_test_user_id'] = 7;
		$GLOBALS['cetech_de_test_caps']    = [ 'import_delivery_data' => true ];
		$this->command->$method( [ (string) $job ], [ 'yes' => true ] );
		$this->assert_refused( 'You do not have permission' );

		$GLOBALS['cetech_de_test_caps'] = [ 'manage_product_delivery_rules' => true ];
		$this->command->$method( [ (string) $job ], [] );
		$this->assert_refused( 'Nothing was changed. Add --yes to confirm.' );
		$this->out->answer = false;
		$this->command->$method( [ (string) $job ], [] );
		$this->assert_refused( 'Nothing was changed.' );
		self::assertCount( 1, $this->out->questions );
		self::assertSame( $before, $this->jobs->find_job( $job )->status );
		self::assertNull( $this->jobs->find_job( $job + 1 ) );

		$errors = count( $this->out->errors );
		$this->command->$method( [ (string) $job ], [ 'yes' => true ] );
		self::assertCount( $errors, $this->out->errors );
		self::assertSame( $after, $this->jobs->find_job( $job )->status );
		self::assertSame( 'rollback' === $method, null !== $this->jobs->find_job( $job + 1 ) );
	}

	public function test_continue_needs_a_person_and_the_permission_of_the_parent_job(): void {
		$parent = $this->job( BulkOperationType::ConfigImport, BulkJobStatus::Completed );
		$undo   = $this->job( BulkOperationType::Rollback, BulkJobStatus::PartiallyRolledBack, [ 'parent_job_id' => $parent, 'summary' => [ 'rollback_restored' => 2, 'rollback_skipped' => 1 ] ] );

		$GLOBALS['cetech_de_test_user_id'] = 0;
		$this->command->continue( [ (string) $undo ], [] );
		$this->assert_refused( 'Add --user=<login>' );
		$GLOBALS['cetech_de_test_user_id'] = 7;
		$this->command->continue( [ (string) $undo ], [] );
		$this->assert_refused( 'You do not have permission' );

		$GLOBALS['cetech_de_test_caps'] = [ 'import_delivery_data' => true ];
		$this->command->continue( [ (string) $undo ], [] );
		$this->assert_refused( 'The undo is not complete' );
		$shown = (array) $this->out->record;
		self::assertSame( [ 2, 1, 0 ], [ $shown['restored'], $shown['skipped'], $shown['failed'] ] );
	}

	public function test_a_job_applied_by_someone_else_during_the_question_is_not_applied_again(): void {
		$job                     = $this->job( BulkOperationType::CatalogUpdate, BulkJobStatus::Ready );
		$this->out->answer       = true;
		$this->out->while_asking = fn () => $this->jobs->save_job( $this->jobs->find_job( $job )->with_status( BulkJobStatus::Running ) );
		$this->command->apply( [ (string) $job ], [] );

		$this->assert_refused( 'This job is not ready to apply.' );
		self::assertSame( BulkJobStatus::Running, $this->jobs->find_job( $job )->status );
	}

	public function test_a_preview_records_the_person_and_prepares_only(): void {
		$this->command->preview( [], [ 'ids' => '10, 11,10', 'actions' => self::ACTIONS ] );

		self::assertSame( [], $this->out->errors );
		$job = $this->jobs->find_job( 1 );
		self::assertSame( [ 7, true, BulkJobStatus::Previewing ], [ $job->actor_user_id, $job->dry_run, $job->status ] );
		self::assertSame( [ 10, 11 ], $job->target_definition['selected_ids'] );
		self::assertSame( 'preserve_overrides', $job->target_definition['variation_policy'] );
	}

	/** @return iterable<string, array{array<string, string>, string}> */
	public static function bad_previews(): iterable {
		yield 'a word for an ID' => [ [ 'ids' => '10,all' ], '--ids must be' ];
		yield 'not JSON' => [ [ 'actions' => 'in_store' ], '--actions must be' ];
		yield 'no list' => [ [ 'actions' => '{"field_key":"supplier_id"}' ], '--actions must be' ];
		yield 'unknown field' => [ [ 'actions' => '[{"field_key":"colour","action":"set_override"}]' ], '--actions has an unknown field_key "colour"' ];
		yield 'unknown action' => [ [ 'actions' => '[{"field_key":"fulfilment_availability","action":"set"}]' ], 'The action for "fulfilment_availability" must be' ];
		yield 'private field' => [ [ 'actions' => '[{"field_key":"supplier_id","action":"set_override","value":3}]' ], 'This user may not change suppliers' ];
		yield 'unknown policy' => [ [ 'variation-policy' => 'everything' ], '--variation-policy' ];
	}

	/** @param array<string, string> $options */
	#[DataProvider( 'bad_previews' )]
	public function test_a_bad_preview_makes_no_job( array $options, string $message ): void {
		$this->command->preview( [], $options + [ 'ids' => '10', 'actions' => self::ACTIONS ] );

		$this->assert_refused( $message );
		self::assertNull( $this->jobs->find_job( 1 ) );
	}

	public function test_a_preview_needs_a_person_with_the_permission(): void {
		$GLOBALS['cetech_de_test_caps'] = [];
		$this->command->preview( [], [ 'ids' => '10', 'actions' => self::ACTIONS ] );
		$this->assert_refused( 'This user may not make this change. It needs the "manage_product_delivery_rules"' );
		self::assertNull( $this->jobs->find_job( 1 ) );
	}

	public function test_status_needs_no_person_and_an_unknown_job_is_refused(): void {
		$GLOBALS['cetech_de_test_user_id'] = 0;
		$this->command->status( [ (string) $this->job( BulkOperationType::CatalogUpdate, BulkJobStatus::Running ) ], [] );
		self::assertSame( [], $this->out->errors );

		$this->command->status( [ '99' ], [] );
		$this->assert_refused( 'Job 99 was not found.' );
	}

	/** @param array<string, mixed> $more */
	private function job( BulkOperationType $type, BulkJobStatus $status, array $more = [] ): int {
		return (int) $this->jobs->save_job( BulkJob::create( $type, 7, [], [], false )->with( [ 'status' => $status, 'changed_count' => 1 ] + $more ) )->id;
	}

	private function assert_refused( string $message ): void {
		self::assertSame( 1, $this->out->exit_code );
		self::assertStringStartsWith( $message, (string) end( $this->out->errors ) );
	}
}
