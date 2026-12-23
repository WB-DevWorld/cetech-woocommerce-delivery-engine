<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Cli;

use CetechDeliveryEngine\Application\Bulk\BulkJobEngine;
use CetechDeliveryEngine\Application\Bulk\Catalog\CatalogFieldAction;
use CetechDeliveryEngine\Domain\Bulk\BulkJob;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldKey;
use CetechDeliveryEngine\Domain\Enum\BulkJobStatus;
use CetechDeliveryEngine\Domain\Enum\BulkOperationType;
use CetechDeliveryEngine\Domain\Enum\BulkTargetScope;
use CetechDeliveryEngine\Domain\Enum\BulkVariationPolicy;
use CetechDeliveryEngine\Presentation\Admin\BulkJobAccess;

/**
 * `wp cetech-de bulk`: the background jobs of the Bulk Tools screen, with the same engine and the
 * same permission for each kind of job (BulkJobAccess).
 *
 * `preview` is the dry run: it changes no product. `apply`, `cancel` and `rollback` ask first.
 */
final class BulkCommand extends CliCommand {

	/** Fields that the Bulk Tools screen never offers, because they name private suppliers and origins. */
	private const PRIVATE_FIELDS = [ ConfigurationFieldKey::SUPPLIER_ID, ConfigurationFieldKey::ORIGIN_ID ];

	private const ACTIONS = [
		CatalogFieldAction::NO_CHANGE,
		CatalogFieldAction::SET_OVERRIDE,
		CatalogFieldAction::CLEAR_OVERRIDE,
		CatalogFieldAction::DISABLE,
		CatalogFieldAction::COLLECTION_ADD,
		CatalogFieldAction::COLLECTION_REMOVE,
		CatalogFieldAction::COLLECTION_REPLACE,
		CatalogFieldAction::COLLECTION_INHERIT,
	];

	public static function commands(): array {
		return [
			'bulk preview'  => 'preview',
			'bulk apply'    => 'apply',
			'bulk status'   => 'status',
			'bulk cancel'   => 'cancel',
			'bulk continue' => 'continue',
			'bulk rollback' => 'rollback',
		];
	}

	/**
	 * Prepares a product change as a job. No product changes until the job is applied.
	 *
	 * ## OPTIONS
	 *
	 * --ids=<ids>
	 * : Product IDs, separated by commas.
	 *
	 * --actions=<json>
	 * : JSON list of field actions, each with field_key, action, and value or members.
	 *
	 * [--variation-policy=<policy>]
	 * : What happens to variations with their own settings.
	 * ---
	 * default: preserve_overrides
	 * options:
	 *   - preserve_overrides
	 *   - parent_only
	 *   - parent_and_inheriting
	 *   - reset_variations_to_parent
	 *   - selected_variations
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp cetech-de bulk preview --ids=10,11 --actions='[{"field_key":"fulfilment_availability","action":"set_override","value":"in_store"}]' --user=ama
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function preview( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format = $input->format();
				$actor  = $this->actor_or_fail( 'manage_product_delivery_rules' );
				$policy = $input->choice( 'variation-policy', array_map( static fn ( BulkVariationPolicy $p ): string => $p->value, BulkVariationPolicy::cases() ) );
				$target = [
					'scope'            => BulkTargetScope::SelectedIds->value,
					'selected_ids'     => self::ids( $input->required_text( 'ids' ) ),
					'variation_policy' => $policy ?? BulkVariationPolicy::PreserveOverrides->value,
				];
				$work   = [ 'field_actions' => self::actions( $input->required_text( 'actions' ) ) ];
				$job    = $this->engine_call( fn (): BulkJob => $this->jobs()->create_preview( BulkOperationType::CatalogUpdate, $actor, $target, $work ) );

				return $this->finish( $format, $job, 'No product has changed. The preview runs in the background, or run it now: wp cetech-de bulk continue %d --user=<login>' );
			}
		);
	}

	/**
	 * Applies a job that is ready. This changes products, prices or settings.
	 *
	 * ## OPTIONS
	 *
	 * <job>
	 * : Job ID.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp cetech-de bulk apply 12 --user=ama
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function apply( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format = $input->format();
				$actor  = $this->user_or_fail();
				$job    = $this->accessible_job( $input );
				if ( ! $job->status->allows_apply() ) {
					throw new CliFailure( sprintf( 'Job %s is not ready to apply (%s).', $job->job_code, $job->status->value ) );
				}
				$this->confirm_or_fail( $input, sprintf( 'Apply job %s (%s, %d items: %d would change, %d would fail)?', $job->job_code, $job->operation_type->value, $job->total_count, $job->changed_count, $job->failed_count ), '' );

				return $this->finish( $format, $this->engine_call( fn (): BulkJob => $this->jobs()->apply( (int) $job->id, $actor ) ), 'It runs in the background, or run it now: wp cetech-de bulk continue %d --user=<login>' );
			}
		);
	}

	/**
	 * Shows how far a job is.
	 *
	 * ## OPTIONS
	 *
	 * <job>
	 * : Job ID.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp cetech-de bulk status 12
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function status( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format = $input->format();
				$this->show( $format, $this->find( $input ) );

				return 0;
			}
		);
	}

	/**
	 * Stops a job. Items that are already changed stay changed.
	 *
	 * ## OPTIONS
	 *
	 * <job>
	 * : Job ID.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp cetech-de bulk cancel 12 --user=ama
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function cancel( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format = $input->format();
				$this->user_or_fail();
				$job = $this->accessible_job( $input );
				if ( ! $job->status->allows_cancel() ) {
					throw new CliFailure( sprintf( 'Job %s cannot be cancelled (%s).', $job->job_code, $job->status->value ) );
				}
				$this->confirm_or_fail( $input, sprintf( 'Cancel job %s (%s, %d of %d items done)?', $job->job_code, $job->operation_type->value, $job->processed_count, $job->total_count ), '' );
				$this->show( $format, $this->engine_call( fn (): BulkJob => $this->jobs()->cancel( (int) $job->id ) ) );

				return 0;
			}
		);
	}

	/**
	 * Works on a started job now, one batch at a time. Run it again until the job is finished.
	 *
	 * It does not ask, because the job was confirmed when it was applied or undone.
	 *
	 * ## OPTIONS
	 *
	 * <job>
	 * : Job ID.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp cetech-de bulk continue 12 --user=ama
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function continue( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format = $input->format();
				$this->user_or_fail();
				$job = $this->accessible_job( $input );

				return $this->finish( $format, $this->engine_call( fn (): BulkJob => $this->jobs()->continue_job( (int) $job->id ) ), 'Not finished yet. Run it again: wp cetech-de bulk continue %d --user=<login>' );
			}
		);
	}

	/**
	 * Undoes a finished job, as a new job.
	 *
	 * Something that changed after the job may be left as it is; the undo job counts it.
	 *
	 * ## OPTIONS
	 *
	 * <job>
	 * : Job ID.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp cetech-de bulk rollback 12 --user=ama
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function rollback( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format = $input->format();
				$actor  = $this->user_or_fail();
				$job    = $this->accessible_job( $input );
				if ( BulkOperationType::ValidationScan === $job->operation_type || ! $job->status->allows_rollback() || $job->changed_count < 1 ) {
					throw new CliFailure( sprintf( 'Job %s cannot be undone (%s, %d changed).', $job->job_code, $job->status->value, $job->changed_count ) );
				}
				$this->confirm_or_fail( $input, sprintf( 'Undo job %s (%s, %d changed items)?', $job->job_code, $job->operation_type->value, $job->changed_count ), '' );

				return $this->finish( $format, $this->engine_call( fn (): BulkJob => $this->jobs()->rollback( (int) $job->id, $actor ) ), 'It runs in the background, or run it now: wp cetech-de bulk continue %d --user=<login>' );
			}
		);
	}

	/** Prints the job and says with the exit code whether it went wrong. The hint is for a job with work left. */
	private function finish( string $format, BulkJob $job, string $hint ): int {
		$this->show( $format, $job );
		if ( BulkJobStatus::PartiallyRolledBack === $job->status ) {
			throw new CliFailure( 'The undo is not complete. Open this job in Bulk Tools for the reasons.' );
		}
		if ( in_array( $job->status, [ BulkJobStatus::Failed, BulkJobStatus::CompletedWithErrors ], true ) ) {
			throw new CliFailure( sprintf( 'Job %s did not finish cleanly (%s). Open it in Bulk Tools for the reasons.', $job->job_code, $job->error_code ?? $job->status->value ) );
		}
		if ( ! $job->status->is_terminal() ) {
			$this->out->note( $format, sprintf( $job->status->allows_apply() ? 'It is ready: wp cetech-de bulk apply %d --user=<login>' : $hint, $job->id ) );
		}

		return 0;
	}

	private function show( string $format, BulkJob $job ): void {
		$record = [
			'job_id'    => $job->id,
			'job'       => $job->job_code,
			'type'      => $job->operation_type->value,
			'status'    => $job->status->value,
			'processed' => $job->processed_count,
			'total'     => $job->total_count,
			'changed'   => $job->changed_count,
			'skipped'   => $job->skipped_count,
			'failed'    => $job->failed_count,
		];
		if ( BulkOperationType::Rollback === $job->operation_type ) {
			// An undo can finish without putting everything back, so it has its own counts.
			unset( $record['changed'] );
			$record['restored'] = (int) ( $job->summary['rollback_restored'] ?? 0 );
			$record['skipped']  = (int) ( $job->summary['rollback_skipped'] ?? 0 );
			$record['failed']   = (int) ( $job->summary['rollback_failed'] ?? 0 );
		}
		$this->out->record( $format, $record );
	}

	private function find( CliArguments $input ): BulkJob {
		$id  = $input->id_argument( 0, 'The job ID' );
		$job = $this->jobs()->find( $id );
		if ( ! $job instanceof BulkJob ) {
			throw new CliFailure( sprintf( 'Job %d was not found.', $id ) );
		}

		return $job;
	}

	private function accessible_job( CliArguments $input ): BulkJob {
		$job = $this->find( $input );
		try {
			$this->access()->require_action_access( $job );
		} catch ( \RuntimeException $denied ) {
			throw new CliFailure( $denied->getMessage() );
		}

		return $job;
	}

	/**
	 * The engine refuses with an InvalidArgumentException whose message is written for staff, for
	 * example when someone else applied the job in the meantime.
	 *
	 * @param callable(): BulkJob $work
	 */
	private function engine_call( callable $work ): BulkJob {
		try {
			return $work();
		} catch ( \InvalidArgumentException $refused ) {
			throw new CliFailure( $refused->getMessage() );
		}
	}

	/** @return list<int> */
	private static function ids( string $list ): array {
		$ids = [];
		foreach ( explode( ',', $list ) as $id ) {
			if ( 1 !== preg_match( '/\A[1-9][0-9]{0,17}\z/', trim( $id ) ) ) {
				throw new CliFailure( '--ids must be product IDs separated by commas, for example 10,11.' );
			}
			$ids[] = (int) trim( $id );
		}

		return array_values( array_unique( $ids ) );
	}

	/** @return list<array<string, mixed>> */
	private static function actions( string $json ): array {
		$actions = json_decode( $json, true );
		if ( ! is_array( $actions ) || [] === $actions || ! array_is_list( $actions ) ) {
			throw new CliFailure( '--actions must be a JSON list with at least one action.' );
		}
		foreach ( $actions as $action ) {
			$field = is_array( $action ) && is_string( $action['field_key'] ?? null ) ? $action['field_key'] : '';
			if ( ! CatalogFieldAction::is_known_field( $field ) ) {
				throw new CliFailure( sprintf( '--actions has an unknown field_key "%s".', $field ) );
			}
			if ( ! in_array( $action['action'] ?? null, self::ACTIONS, true ) ) {
				throw new CliFailure( sprintf( 'The action for "%s" must be one of: %s.', $field, implode( ', ', self::ACTIONS ) ) );
			}
			if ( in_array( $field, self::PRIVATE_FIELDS, true ) && ! current_user_can( 'manage_private_sources' ) ) {
				throw new CliFailure( 'This user may not change suppliers or origins. It needs the "manage_private_sources" permission.' );
			}
		}

		return $actions;
	}

	private function access(): BulkJobAccess {
		return new BulkJobAccess( $this->jobs() );
	}

	private function jobs(): BulkJobEngine {
		return $this->service( BulkJobEngine::class );
	}
}
