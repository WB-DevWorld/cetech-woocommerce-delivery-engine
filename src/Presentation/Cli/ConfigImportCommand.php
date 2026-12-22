<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Cli;

use CetechDeliveryEngine\Application\Bulk\BulkJobEngine;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigImportConflictMode;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationPackage;
use CetechDeliveryEngine\Domain\Bulk\BulkJob;
use CetechDeliveryEngine\Domain\Enum\BulkJobStatus;
use CetechDeliveryEngine\Domain\Enum\BulkOperationType;
use CetechDeliveryEngine\Domain\Enum\BulkTargetScope;

/**
 * `wp cetech-de config import`: the import of the Bulk Tools screen, from check to finish.
 *
 * It uses the same bulk job, permission and private source rule as the screen. Nothing is stored
 * until the change is confirmed, and a package with a row that would fail is refused whole.
 * There is no undo: `bulk rollback` does not remove or restore imported configuration.
 */
final class ConfigImportCommand extends CliCommand {

	/** Seconds without progress, while another process may hold the job, before the command stops waiting. */
	private const PATIENCE = 60;

	public static function commands(): array {
		return [ 'config import' => 'import' ];
	}

	/**
	 * Imports a configuration package.
	 *
	 * An import cannot be undone. Save the current configuration with "config export" first.
	 *
	 * ## OPTIONS
	 *
	 * [<file>]
	 * : The package file made by "config export".
	 *
	 * [--file=<file>]
	 * : The same, as an option.
	 *
	 * [--mode=<mode>]
	 * : What to do with a record that exists already.
	 * ---
	 * default: skip_conflicts
	 * options:
	 *   - add_missing
	 *   - update_matching
	 *   - skip_conflicts
	 *   - replace
	 * ---
	 *
	 * [--dry-run]
	 * : Show what would change without importing.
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
	 *     wp cetech-de config import package.json --dry-run --user=ama
	 *     wp cetech-de config import package.json --mode=update_matching --user=ama
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function import( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format  = $input->format();
				$actor   = $this->actor_or_fail( 'import_delivery_data' );
				$modes   = array_map( static fn ( ConfigImportConflictMode $m ): string => $m->value, ConfigImportConflictMode::cases() );
				$mode    = ConfigImportConflictMode::from( $input->choice( 'mode', $modes ) ?? ConfigImportConflictMode::SkipConflicts->value );
				$private = current_user_can( 'manage_private_sources' );
				$package = ConfigPackageCheck::load( $input->given( 'file' ) ? $input->required_text( 'file' ) : $input->argument( 0, 'The package file' ) );
				if ( ! $private ) {
					$package = $package->without_private_sources();
				}
				self::refuse_lost_rules( $package, $mode );

				$check = ConfigPackageCheck::run( $this->services, $package, $mode, $private );
				$dry   = $input->flag( 'dry-run' );
				if ( $dry || 'table' === $format || $check->failed > 0 ) {
					$this->out->rows( $format, $check->rows, [ 'section', 'code', 'outcome', 'reason', 'detail' ] );
				}
				if ( $check->failed > 0 ) {
					throw new CliFailure( sprintf( 'Nothing was imported: %d rows would fail. Correct the package first.', $check->failed ) );
				}
				$this->out->note( $format, sprintf( 'Would change: %d. Would skip: %d.', $check->changed, $check->skipped ) );
				if ( $dry ) {
					$this->out->note( $format, 'Nothing was imported.' );
					return 0;
				}
				if ( 0 === $check->changed ) {
					$this->show( $format, null, $check->skipped );
					return 0;
				}
				$this->confirm_or_fail( $input, sprintf( 'Import %d changes with the mode "%s"?', $check->changed, $mode->value ) );

				$job = $this->finish( $this->jobs()->create_preview(
					BulkOperationType::ConfigImport,
					$actor,
					[ 'scope' => BulkTargetScope::SelectedIds->value ],
					[ 'package' => $package->to_array(), 'conflict_mode' => $mode->value, 'include_private_sources' => $private ]
				) );
				if ( BulkJobStatus::Ready !== $job->status ) {
					throw new CliFailure( sprintf( 'Nothing was imported: job %s stopped at its check (%s).', $job->job_code, $job->error_code ?? $job->status->value ) );
				}
				$job = $this->finish( $this->jobs()->apply( (int) $job->id, $actor ) );
				$this->show( $format, $job, $job->skipped_count );
				if ( BulkJobStatus::Completed !== $job->status ) {
					throw new CliFailure( sprintf( 'Job %s did not finish cleanly (%s). Some rows may be imported; open it in Bulk Tools.', $job->job_code, $job->error_code ?? $job->status->value ) );
				}

				return 0;
			}
		);
	}

	/** Works through the job here, in the same bounded batches the background queue uses. */
	private function finish( BulkJob $job ): BulkJob {
		$last  = null;
		$since = microtime( true );
		while ( $job->status->is_active_worker_state() ) {
			$job  = $this->jobs()->continue_job( (int) $job->id );
			$mark = [ $job->status, $job->enumerated_count, $job->processed_count, $job->checkpoint_cursor ];
			if ( $mark !== $last ) {
				$last  = $mark;
				$since = microtime( true );
				continue;
			}
			if ( microtime( true ) - $since > self::PATIENCE ) {
				throw new CliFailure( sprintf( 'Job %s is not moving. It may still finish in the background; check it with "wp cetech-de bulk status %d" before importing again.', $job->job_code, $job->id ) );
			}
			usleep( 500000 );
		}

		return $job;
	}

	/**
	 * In replace mode the importer replaces an area's whole rule list once for every rule row, so
	 * only the last rule of an area would remain.
	 */
	private static function refuse_lost_rules( ConfigurationPackage $package, ConfigImportConflictMode $mode ): void {
		if ( ConfigImportConflictMode::Replace !== $mode || ! is_array( $package->sections['delivery_area_rules'] ?? null ) ) {
			return;
		}
		$areas = array_map( static fn ( mixed $rule ): string => is_array( $rule ) ? (string) ( $rule['zone_code'] ?? '' ) : '', $package->sections['delivery_area_rules'] );
		foreach ( array_count_values( $areas ) as $area => $rules ) {
			if ( $rules > 1 ) {
				throw new CliFailure( sprintf( 'Nothing was imported: with --mode=replace, Delivery Area "%s" would keep only the last of its %d rules. Use --mode=update_matching.', $area, $rules ) );
			}
		}
	}

	private function show( string $format, ?BulkJob $job, int $skipped ): void {
		$this->out->record(
			$format,
			[
				'result'  => null === $job ? 'unchanged' : $job->status->value,
				'job_id'  => $job?->id,
				'job'     => $job?->job_code,
				'changed' => $job?->changed_count ?? 0,
				'skipped' => $skipped,
				'failed'  => $job?->failed_count ?? 0,
			]
		);
	}

	/** @return BulkJobEngine */
	private function jobs(): object {
		return $this->service( BulkJobEngine::class );
	}
}
