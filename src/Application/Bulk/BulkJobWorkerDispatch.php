<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Bulk;

use CetechDeliveryEngine\Application\Bulk\Catalog\CatalogActionManifest;
use CetechDeliveryEngine\Application\Bulk\Catalog\CatalogScopeMutator;
use CetechDeliveryEngine\Application\Bulk\Catalog\CatalogTargetDefinition;
use CetechDeliveryEngine\Application\Bulk\ImportExport\CatalogCsvMapper;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigImportConflictMode;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationImporter;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationImportUndo;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationPackage;
use CetechDeliveryEngine\Domain\Bulk\BulkJob;
use CetechDeliveryEngine\Domain\Bulk\BulkJobItem;
use CetechDeliveryEngine\Domain\Enum\BulkJobStatus;
use CetechDeliveryEngine\Domain\Enum\BulkOperationType;
use CetechDeliveryEngine\Domain\RateCard\RateCardBulkMutator;

/**
 * Operation-type dispatch for the bulk worker. Catalog updates remain the default path.
 */
trait BulkJobWorkerDispatch {

	/**
	 * @return array<string, mixed>
	 */
	private function process_claimed_item( BulkJob $job, BulkJobItem $item, CatalogActionManifest $manifest, CatalogTargetDefinition $definition ): array {
		if ( BulkOperationType::RateCardUpdate === $job->operation_type ) {
			if ( ! $this->rate_mutator instanceof RateCardBulkMutator ) {
				return $this->missing_processor( 'rate_processor_unavailable', 'Rate Charge bulk processing is not available.' );
			}

			return $this->rate_mutator->process( $item->target_id, $job->action_manifest, $job->dry_run );
		}

		if ( BulkOperationType::ValidationScan === $job->operation_type ) {
			$target_id = $item->target_id;
			$parent    = $item->parent_target_id;
			if ( CatalogTargetDefinition::TARGET_VARIATION === $item->target_type && null === $parent ) {
				$parent = $this->targets->parent_product_id( $target_id );
			}

			return $this->mutator->scan( $item->target_type, $target_id, $parent );
		}

		if ( BulkOperationType::ConfigImport === $job->operation_type ) {
			if ( ! $this->importer instanceof ConfigurationImporter ) {
				return $this->missing_processor( 'importer_unavailable', 'Configuration import is not available.' );
			}
			$mode          = self::conflict_mode( $job );
			$allow_private = ! empty( $job->action_manifest['include_private_sources'] );
			$row           = is_array( $item->result['row'] ?? null ) ? $item->result['row'] : [];
			if ( ! $job->dry_run && isset( $item->before_snapshot[ ConfigurationImportUndo::SNAPSHOT_KEY ] ) ) {
				// An earlier attempt wrote this row and stopped before its result was stored.
				return $this->import_result( $item->result, $item->before_snapshot, $item->after_fingerprint );
			}
			if ( ConfigImportConflictMode::Replace === $mode && 'delivery_area_rules' === $item->target_type && $this->is_partial_rule_list( $job, $row ) ) {
				return $this->missing_processor( 'preview_outdated', 'This preview is from an older plugin version. Upload the package again to replace the rules of this Delivery Area.' );
			}
			$applied       = $this->importer->apply_item( $item->target_type, $row, $mode, $job->dry_run, $allow_private, isset( $item->result['fault'] ) ? (string) $item->result['fault'] : null );
			$presentation  = [
				'section'           => $item->target_type,
				'code'              => $item->external_key,
				'entity_type'       => (string) ( $applied['entity_type'] ?? $item->target_type ),
				'entity_label'      => (string) ( $applied['entity_label'] ?? $item->external_key ),
				'current_summary'   => (string) ( $applied['current_summary'] ?? '' ),
				'proposed_summary'  => (string) ( $applied['proposed_summary'] ?? ( $applied['error_summary'] ?? '' ) ),
				'action_label'      => (string) ( $applied['action_label'] ?? '' ),
			];

			if ( ! $job->dry_run && is_array( $applied['undo'] ?? null ) ) {
				$snapshot = $presentation + [ ConfigurationImportUndo::SNAPSHOT_KEY => $applied['undo'] ];
				$after    = (string) ( $applied['after_fingerprint'] ?? '' );
				// Stored in the same transaction as the write, so a written row can always be undone.
				$this->jobs->save_item(
					$item->with(
						[
							'before_snapshot'   => $snapshot,
							'after_fingerprint' => $after,
							'result'            => array_merge( $item->result, $presentation ),
						]
					)
				);

				return $this->import_result( $presentation, $snapshot, $after );
			}

			return [
				'outcome'                  => $applied['outcome'],
				'error_code'               => $applied['error_code'],
				'error_summary'            => $applied['error_summary'],
				'warning'                  => false,
				'before_snapshot'          => $presentation,
				'precondition_fingerprint' => '',
				'after_fingerprint'        => '',
				'result'                   => $presentation,
			];
		}

		$item_manifest = $manifest;
		$target_id     = $item->target_id;
		$parent        = $item->parent_target_id;
		$slice_key     = '';
		if ( BulkOperationType::CatalogCsvImport === $job->operation_type ) {
			if ( array_key_exists( 'ok', $item->result ) && true !== $item->result['ok'] ) {
				$errors = is_array( $item->result['errors'] ?? null ) ? $item->result['errors'] : [];
				return $this->missing_processor(
					'csv_row_invalid',
					implode( ' ', array_map( 'strval', $errors ) ) ?: 'CSV row is invalid.'
				);
			}
			$slice_key = sanitize_key( (string) ( $item->result['slice'] ?? '' ) );
			if ( CatalogScopeMutator::TARGET_GLOBAL === $item->target_type && empty( $job->action_manifest['allow_global'] ) ) {
				return $this->missing_processor(
					'site_wide_not_allowed',
					'Site-wide default rows need the site-wide defaults capability. The row was skipped.'
				);
			}
			$row_actions   = is_array( $item->result['actions'] ?? null ) ? $item->result['actions'] : [];
			$item_manifest = CatalogActionManifest::from_array( [ 'field_actions' => $row_actions ] );
			$sku_type      = CatalogTargetDefinition::TARGET_VARIATION === $item->target_type
				? CatalogTargetDefinition::TARGET_VARIATION
				: CatalogTargetDefinition::TARGET_PRODUCT;
			$sku = (string) ( $item->result['sku'] ?? '' );
			if ( $target_id <= 0 && '' !== $sku && CatalogScopeMutator::TARGET_GLOBAL !== $item->target_type ) {
				$resolved = $this->targets->find_id_by_sku( $sku, $sku_type );
				if ( null === $resolved ) {
					return $this->missing_processor( 'sku_not_found', 'No catalog item matches this SKU.' );
				}
				$target_id = $resolved;
			}
		}

		$dry_run = $job->dry_run;
		if ( CatalogTargetDefinition::TARGET_VARIATION === $item->target_type ) {
			$current_parent = $this->targets->parent_product_id( $target_id );
			if (
				! $dry_run
				&& null !== $item->parent_target_id
				&& $item->parent_target_id > 0
				&& $current_parent !== $item->parent_target_id
			) {
				return $this->stale_target( 'This variation no longer belongs to the approved parent.' );
			}
			if ( null !== $current_parent ) {
				$parent = $current_parent;
			}
		}

		if ( BulkOperationType::CatalogUpdate === $job->operation_type && ! $dry_run ) {
			$decision = $this->targets->membership( $definition, $target_id );
			if ( 'accepted' !== $decision ) {
				return $this->stale_target(
					'unavailable' === $decision
						? 'This product is no longer available.'
						: 'This product no longer matches the approved preview.'
				);
			}
		}

		$processed = $this->mutator->process(
			$item->target_type,
			$target_id,
			$parent,
			$item_manifest,
			$dry_run,
			( BulkOperationType::CatalogUpdate === $job->operation_type && ! $dry_run ) ? $item->precondition_fingerprint : null,
			$slice_key
		);
		if ( BulkOperationType::CatalogCsvImport === $job->operation_type ) {
			// A row found by SKU has no target id of its own. Rollback needs the one that was changed.
			$processed['result']['applied_target_id'] = $target_id;
		}

		return $processed;
	}

	private function enumerate_csv( BulkJob $job, float $started ): void {
		$csv = (string) ( $job->action_manifest['csv'] ?? '' );
		if ( ! $this->csv instanceof CatalogCsvMapper || '' === $csv ) {
			$job = $job->with_progress( $job->total_count, $job->enumerated_count, $job->processed_count, $job->changed_count, $job->skipped_count, $job->failed_count, $job->warning_count, true, $job->checkpoint_cursor, $job->summary );
			$this->jobs->save_job( $job );
			return;
		}
		$parsed = $this->csv->parse_csv( $csv );
		$rows   = $parsed['rows'];
		if ( [] === $rows && [] !== $parsed['errors'] ) {
			$this->jobs->save_job(
				$job->with_status( BulkJobStatus::Failed )->with_error( 'csv_unreadable', self::fit_reason( implode( ' ', $parsed['errors'] ) ) )
			);
			$this->queue->cancel_job_ticks( (int) $job->id );

			return;
		}
		$after  = (int) $job->checkpoint_cursor;
		$limit  = $job->batch_size;
		$slice  = array_slice( $rows, $after, $limit );
		$items  = [];
		$index  = $after;
		foreach ( $slice as $row ) {
			++$index;
			$variation_id = (int) ( $row['variation_id'] ?? 0 );
			$product_id   = (int) ( $row['product_id'] ?? 0 );
			$target_id    = $variation_id > 0 ? $variation_id : $product_id;
			$items[]      = BulkJobItem::pending(
				(int) $job->id,
				(string) ( $row['target_type'] ?? 'product' ),
				$target_id,
				// The line, not the SKU: several rows may change one product or the site-wide defaults.
				self::csv_line_label( (int) $row['line'] )
			)->with( [ 'result' => $row ] );
		}
		if ( [] !== $items ) {
			$this->jobs->insert_items( $items, false );
		}
		$complete = count( $slice ) < $limit;
		$job      = $job->with_progress(
			count( $rows ),
			$after + count( $slice ),
			$job->processed_count,
			$job->changed_count,
			$job->skipped_count,
			$job->failed_count,
			$job->warning_count,
			$complete,
			(string) $index,
			$job->summary
		);
		$this->jobs->save_job( $job );
		$this->requeue_if_needed( $job, $started, (string) $job->claim_token );
	}

	private static function csv_line_label( int $line ): string {
		return sprintf( 'Line %d', $line );
	}

	/**
	 * A reason for a CSV row starts with its line, so staff can find the row in their file.
	 *
	 * @param array<string, mixed> $outcome
	 * @return array<string, mixed>
	 */
	private static function name_csv_line( BulkJobItem $item, array $outcome ): array {
		$line   = (int) ( $item->result['line'] ?? 0 );
		$reason = (string) ( $outcome['error_summary'] ?? '' );
		$label  = self::csv_line_label( $line ) . ': ';
		if ( $line > 0 && '' !== $reason ) {
			$outcome['error_summary'] = self::fit_reason( str_starts_with( $reason, $label ) ? $reason : $label . $reason );
		}

		return $outcome;
	}

	/** A row can have many faults. The stored reason holds 500 characters, and a longer one stops the job. */
	private static function fit_reason( string $reason ): string {
		return mb_strlen( $reason ) > 500 ? mb_substr( $reason, 0, 497 ) . '...' : $reason;
	}

	private function enumerate_config( BulkJob $job, float $started ): void {
		if ( ! $this->importer instanceof ConfigurationImporter ) {
			$job = $job->with_progress( 0, 0, 0, 0, 0, 0, 0, true, '0', $job->summary );
			$this->jobs->save_job( $job );
			return;
		}
		$package_payload = $job->action_manifest['package'] ?? null;
		if ( ! is_array( $package_payload ) ) {
			$job = $job->with_progress( 0, 0, 0, 0, 0, 0, 0, true, '0', $job->summary );
			$this->jobs->save_job( $job );
			return;
		}
		$package = new ConfigurationPackage(
			is_array( $package_payload['manifest'] ?? null ) ? $package_payload['manifest'] : [],
			is_array( $package_payload['sections'] ?? null ) ? $package_payload['sections'] : []
		);
		$flat  = $this->importer->flatten( $package, self::conflict_mode( $job ) );
		$after = (int) $job->checkpoint_cursor;
		$limit = $job->batch_size;
		$slice = array_slice( $flat, $after, $limit );
		$items = [];
		$index = $after;
		foreach ( $slice as $row ) {
			++$index;
			$items[] = BulkJobItem::pending(
				(int) $job->id,
				(string) $row['section'],
				$index,
				(string) $row['code']
			)->with( [ 'result' => [ 'row' => $row['row'] ] + ( null !== $row['fault'] ? [ 'fault' => $row['fault'] ] : [] ) ] );
		}
		if ( [] !== $items ) {
			$this->jobs->insert_items( $items );
		}
		$complete = count( $slice ) < $limit;
		$job      = $job->with_progress(
			count( $flat ),
			$after + count( $slice ),
			$job->processed_count,
			$job->changed_count,
			$job->skipped_count,
			$job->failed_count,
			$job->warning_count,
			$complete,
			(string) $index,
			$job->summary
		);
		$this->jobs->save_job( $job );
		$this->requeue_if_needed( $job, $started, (string) $job->claim_token );
	}

	private function enumerate_selected_ids( BulkJob $job, float $started, string $target_type ): void {
		$definition = CatalogTargetDefinition::from_array( $job->target_definition );
		$after      = (int) $job->checkpoint_cursor;
		$limit      = $job->batch_size;
		$page       = CatalogTargetDefinition::page_sorted_ids( $definition->selected_ids, $after, $limit );
		$items      = [];
		$last       = $after;
		foreach ( $page as $id ) {
			$items[] = BulkJobItem::pending( (int) $job->id, $target_type, $id, (string) $id );
			$last    = $id;
		}
		if ( [] !== $items ) {
			$this->jobs->insert_items( $items );
		}
		$complete = count( $page ) < $limit;
		$job      = $job->with_progress(
			$definition->selected_count(),
			$job->enumerated_count + count( $items ),
			$job->processed_count,
			$job->changed_count,
			$job->skipped_count,
			$job->failed_count,
			$job->warning_count,
			$complete,
			(string) $last,
			$job->summary
		);
		if ( $complete ) {
			$job = $this->release_selection_manifest( $job );
		}
		$this->jobs->save_job( $job );
		$this->requeue_if_needed( $job, $started, (string) $job->claim_token );
	}

	private static function conflict_mode( BulkJob $job ): ConfigImportConflictMode {
		return ConfigImportConflictMode::tryFrom( (string) ( $job->action_manifest['conflict_mode'] ?? '' ) ) ?? ConfigImportConflictMode::SkipConflicts;
	}

	/**
	 * Previews made before rules were grouped hold one rule per item. Applying those in replace
	 * mode would leave only the last rule of the area.
	 *
	 * @param array<string, mixed> $row
	 */
	private function is_partial_rule_list( BulkJob $job, array $row ): bool {
		$rows = $job->action_manifest['package']['sections']['delivery_area_rules'] ?? null;
		if ( isset( $row['rules'] ) || ! is_array( $rows ) ) {
			return false;
		}

		return count( ConfigurationImporter::rules_by_area( $rows )[ (string) ( $row['zone_code'] ?? '' ) ] ?? [] ) > 1;
	}

	/**
	 * @param array<string, mixed> $result
	 * @param array<string, mixed> $before_snapshot
	 * @return array<string, mixed>
	 */
	private function import_result( array $result, array $before_snapshot, string $after_fingerprint ): array {
		return [
			'outcome'                  => 'changed',
			'error_code'               => null,
			'error_summary'            => null,
			'warning'                  => false,
			'before_snapshot'          => $before_snapshot,
			'precondition_fingerprint' => '',
			'after_fingerprint'        => $after_fingerprint,
			'result'                   => $result,
		];
	}

	/**
	 * Put one item back through the code that changed it. An item nothing here can put back is a
	 * failure, never a success.
	 *
	 * @return array{outcome: string, error_code: ?string, error_summary: ?string}
	 */
	private function rollback_claimed_item( BulkJobItem $item ): array {
		if ( 'rate_card' === $item->target_type ) {
			return $this->rate_mutator instanceof RateCardBulkMutator
				? $this->rate_mutator->rollback( $item->target_id, $item->before_snapshot, $item->after_fingerprint )
				: self::rollback_failed( 'rate_processor_unavailable', 'Delivery Charge rollback is not available.' );
		}
		if ( in_array( $item->target_type, ConfigurationImporter::SECTION_ORDER, true ) ) {
			return $this->importer instanceof ConfigurationImporter
				? $this->importer->rollback_item( $item->target_type, $item->before_snapshot, $item->after_fingerprint )
				: self::rollback_failed( 'importer_unavailable', 'Configuration import rollback is not available.' );
		}
		if ( ! in_array( $item->target_type, [ CatalogTargetDefinition::TARGET_PRODUCT, CatalogTargetDefinition::TARGET_VARIATION, CatalogScopeMutator::TARGET_GLOBAL ], true ) ) {
			return self::rollback_failed( 'unsupported_target', 'This kind of item cannot be rolled back.' );
		}

		$target_id = $item->target_id > 0 ? $item->target_id : (int) ( $item->result['applied_target_id'] ?? 0 );
		if ( $target_id <= 0 && CatalogScopeMutator::TARGET_GLOBAL !== $item->target_type ) {
			return self::rollback_failed( 'target_unknown', 'The job did not record which product this row changed, so nothing was restored.' );
		}
		$parent = $item->parent_target_id;
		if ( CatalogTargetDefinition::TARGET_VARIATION === $item->target_type && null === $parent ) {
			$parent = $this->targets->parent_product_id( $target_id );
		}

		return $this->mutator->rollback(
			$item->target_type,
			$target_id,
			$parent,
			$item->before_snapshot,
			$item->after_fingerprint,
			sanitize_key( (string) ( $item->result['slice'] ?? '' ) )
		);
	}

	/**
	 * An import row still carries its "Would add" preview texts. Show what the undo did instead.
	 *
	 * @param array<string, mixed> $outcome
	 * @return array<string, mixed>
	 */
	private function rollback_presentation( BulkJobItem $item, array $outcome ): array {
		if ( ! in_array( $item->target_type, ConfigurationImporter::SECTION_ORDER, true ) ) {
			return $item->result;
		}
		$text = (string) ( $outcome['error_summary'] ?? '' );

		return array_merge(
			$item->result,
			[
				'current_summary'  => 'Imported',
				'proposed_summary' => '' !== $text ? $text : 'Put back as it was before the import',
				'action_label'     => '' !== $text ? $text : 'Put back as it was before the import',
			]
		);
	}

	/** @return array{outcome: string, error_code: ?string, error_summary: ?string} */
	private static function rollback_failed( string $code, string $summary ): array {
		return [
			'outcome'       => 'rollback_failed',
			'error_code'    => $code,
			'error_summary' => $summary,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function stale_target( string $summary ): array {
		return [
			'outcome'                  => 'skipped',
			'error_code'               => 'stale_target',
			'error_summary'            => $summary,
			'warning'                  => false,
			'before_snapshot'          => [],
			'precondition_fingerprint' => '',
			'after_fingerprint'        => '',
			'result'                   => [ 'stale' => true ],
		];
	}

	private function missing_processor( string $code, string $summary ): array {
		return [
			'outcome'                  => 'failed',
			'error_code'               => $code,
			'error_summary'            => $summary,
			'warning'                  => false,
			'before_snapshot'          => [],
			'precondition_fingerprint' => '',
			'after_fingerprint'        => '',
			'result'                   => [],
		];
	}
}
