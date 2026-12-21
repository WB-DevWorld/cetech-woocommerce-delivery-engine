<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Cli;

use CetechDeliveryEngine\Application\Bulk\Portability\ConfigImportConflictMode;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationImporter;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationPackage;
use CetechDeliveryEngine\Application\Bulk\Portability\ImportPackageGuard;
use CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationAdminService;
use CetechDeliveryEngine\Application\Configuration\OperationalReadinessAssessor;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldKey;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationScope;
use CetechDeliveryEngine\Presentation\Admin\FeatureFlagLabels;

/**
 * Read-only `wp cetech-de config` commands. `config export` and `config import` stay in
 * BulkJobCliCommand.
 */
final class ConfigReadCommand extends CliCommand {

	/** Internal sourcing facts, hidden here as they are on the Delivery Settings Preview screen. */
	private const HIDDEN_FIELDS = [
		ConfigurationFieldKey::LOGISTICS_PROFILE_ID,
		ConfigurationFieldKey::SUPPLIER_ID,
		ConfigurationFieldKey::ORIGIN_ID,
		ConfigurationFieldKey::PRIORITY,
	];

	public static function commands(): array {
		return [ 'config switches' => 'switches', 'config effective' => 'effective', 'config validate' => 'validate' ];
	}

	/**
	 * Lists every feature switch and whether it is on.
	 *
	 * ## OPTIONS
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
	 *     wp cetech-de config switches
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function switches( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$flags    = $this->service( FeatureFlags::class );
				$defaults = $flags->defaults();
				$rows     = [];
				foreach ( $flags->all() as $switch => $on ) {
					$rows[] = [ 'switch' => $switch, 'on' => $on, 'default' => $defaults[ $switch ], 'label' => FeatureFlagLabels::label( $switch ) ];
				}
				$this->out->rows( $input->format(), $rows, [ 'switch', 'on', 'default', 'label' ] );

				return 0;
			}
		);
	}

	/**
	 * Shows the delivery settings that apply to a product and where each one comes from.
	 *
	 * The same result as Delivery Settings Preview in wp-admin.
	 *
	 * ## OPTIONS
	 *
	 * <product>
	 * : Product ID.
	 *
	 * [--variation=<id>]
	 * : Variation ID.
	 *
	 * [--profile=<key>]
	 * : Fulfilment setup key. Default: the product's default setup.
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
	 *     wp cetech-de config effective 123
	 *     wp cetech-de config effective 123 --variation=130 --format=json
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function effective( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format    = $input->format();
				$product   = $input->id_argument( 0, 'The product ID' );
				$variation = $input->id( 'variation' );
				$slice     = $input->text( 'profile', ConfigurationScope::DEFAULT_SLICE_KEY );
				$this->product_or_fail( $product );

				$model     = $this->service( ScopedConfigurationAdminService::class )->preview( $product, $variation, $slice, null === $variation ? null : $product );
				$readiness = $this->service( OperationalReadinessAssessor::class )->assess( $product, $variation, $slice );
				$fields    = [];
				foreach ( $model->fields as $field ) {
					if ( in_array( $field['field_key'] ?? '', self::HIDDEN_FIELDS, true ) ) {
						continue;
					}
					$fields[] = [
						'field'  => $field['field_key'],
						'value'  => $field['is_collection'] ? $field['effective_member_labels'] : $field['effective_value_label'],
						'state'  => $field['effective_state'],
						'source' => $field['provenance_label'],
					];
				}

				if ( in_array( $format, [ 'json', 'yaml' ], true ) ) {
					$this->out->record(
						$format,
						[
							'product_id'   => $product,
							'variation_id' => $variation,
							'profile'      => $slice,
							'ready'        => $readiness->is_ready,
							'reason'       => $readiness->reason,
							'state'        => $model->overall_state,
							'problems'     => $model->overall_reasons,
							'fields'       => $fields,
						]
					);

					return 0;
				}
				$this->out->rows( $format, $fields, [ 'field', 'value', 'state', 'source' ] );
				$this->out->note( $format, $readiness->is_ready ? 'Ready.' : 'Needs attention: ' . (string) $readiness->reason );
				foreach ( $model->overall_reasons as $problem ) {
					$this->out->note( $format, '- ' . $problem );
				}

				return 0;
			}
		);
	}

	/**
	 * Checks a configuration package and shows what importing it would do.
	 *
	 * Nothing is imported and no job is created. It exits with code 1 when any row would fail.
	 * A row that needs a Delivery Option or Delivery Area from the same package fails here until
	 * that record is on this site, as it does in the import preview.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to a package made by `wp cetech-de config export`.
	 *
	 * [--mode=<mode>]
	 * : What to do with records that already exist.
	 * ---
	 * default: skip_conflicts
	 * options:
	 *   - skip_conflicts
	 *   - add_missing
	 *   - update_matching
	 *   - replace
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
	 *     wp cetech-de config validate package.json
	 *     wp cetech-de config validate package.json --mode=update_matching --format=json
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function validate( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format  = $input->format();
				$modes   = array_map( static fn ( ConfigImportConflictMode $m ): string => $m->value, ConfigImportConflictMode::cases() );
				$mode    = ConfigImportConflictMode::from( $input->choice( 'mode', $modes ) ?? ConfigImportConflictMode::SkipConflicts->value );
				$package = self::package( $input->argument( 0, 'The package file' ) )->without_private_sources();

				$importer = $this->service( ConfigurationImporter::class );
				$rows     = [];
				$counts   = [ 'changed' => 0, 'skipped' => 0, 'failed' => 0 ];
				foreach ( $importer->flatten( $package ) as $item ) {
					$result             = $importer->apply_item( $item['section'], $item['row'], $mode, true, false );
					$outcome            = (string) $result['outcome'];
					$counts[ $outcome ] = ( $counts[ $outcome ] ?? 0 ) + 1;
					$rows[]             = [
						'section' => $item['section'],
						'code'    => $item['code'],
						'outcome' => $outcome,
						'reason'  => $result['error_code'] ?? null,
						'detail'  => $result['error_summary'] ?? null,
					];
				}

				$this->out->rows( $format, $rows, [ 'section', 'code', 'outcome', 'reason', 'detail' ] );
				$this->out->note( $format, sprintf( 'Would change: %d. Would skip: %d. Would fail: %d. Nothing was imported.', $counts['changed'], $counts['skipped'], $counts['failed'] ) );

				return $counts['failed'] > 0 ? 1 : 0;
			}
		);
	}

	private static function package( string $file ): ConfigurationPackage {
		// Plain local files only: a wrapper such as http:// or phar:// is refused.
		if ( str_contains( $file, '://' ) || ! is_file( $file ) || ! is_readable( $file ) ) {
			throw new CliFailure( 'The package file cannot be read.' );
		}
		try {
			$json = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			ImportPackageGuard::assert_json_size( $json );

			return ConfigurationPackage::from_json( $json );
		} catch ( \InvalidArgumentException $invalid ) {
			throw new CliFailure( $invalid->getMessage() );
		}
	}
}
