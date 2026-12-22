<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Cli;

use CetechDeliveryEngine\Application\Diagnostics\ConfigurationDiagnostic;
use CetechDeliveryEngine\Application\Diagnostics\ConfigurationHealthChecker;
use CetechDeliveryEngine\Application\Diagnostics\DiagnosticSeverity;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\PluginModules;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Core\Versioning\MigrationStatus;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Infrastructure\Persistence\ConfigurationTables;

/** `wp cetech-de status` and `wp cetech-de doctor` (DE-CLI-003). Read-only. */
final class StatusCommand extends CliCommand {

	public static function commands(): array {
		return [ 'status' => 'status', 'doctor' => 'doctor' ];
	}

	/**
	 * Shows versions, database state and which features are on.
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
	 *     wp cetech-de status
	 *     wp cetech-de status --format=json
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function status( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format    = $input->format();
				$switches  = $this->service( FeatureFlags::class )->all();
				$migration = MigrationStatus::get();

				$this->out->record(
					$format,
					[
						'plugin_version'      => defined( 'CETECH_DE_VERSION' ) ? CETECH_DE_VERSION : null,
						'php_version'         => PHP_VERSION,
						'wordpress_version'   => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : null,
						'woocommerce_active'  => $this->service( Requirements::class )->is_woocommerce_active(),
						'woocommerce_version' => defined( 'WC_VERSION' ) ? WC_VERSION : null,
						'schema_installed'    => SchemaVersion::get(),
						'schema_target'       => SchemaVersion::target(),
						'schema_up_to_date'   => SchemaVersion::is_up_to_date(),
						'missing_tables'      => ConfigurationTables::missing(),
						'last_migration_at'   => isset( $migration['recorded_at'] ) ? (string) $migration['recorded_at'] : null,
						'switches_on'         => array_keys( array_filter( $switches ) ),
						'failed_modules'      => array_keys( PluginModules::failures( $this->services )->all() ),
					]
				);

				return 0;
			}
		);
	}

	/**
	 * Checks the delivery configuration and reports problems.
	 *
	 * Runs the same checks as Technical diagnostic tools in wp-admin. It changes nothing. It exits
	 * with code 1 when there is an error, so a script or a deployment can stop on it.
	 *
	 * ## OPTIONS
	 *
	 * [--severity=<severity>]
	 * : Show this level and anything worse. The exit code always counts every result.
	 * ---
	 * default: warning
	 * options:
	 *   - error
	 *   - warning
	 *   - info
	 *   - ok
	 * ---
	 *
	 * [--strict]
	 * : Exit with code 1 for warnings too.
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
	 *     wp cetech-de doctor
	 *     wp cetech-de doctor --strict --format=json
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function doctor( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format  = $input->format();
				$levels  = array_map( static fn ( DiagnosticSeverity $s ): string => $s->value, [ DiagnosticSeverity::Error, DiagnosticSeverity::Warning, DiagnosticSeverity::Info, DiagnosticSeverity::Ok ] );
				$lowest  = array_search( $input->choice( 'severity', $levels ) ?? DiagnosticSeverity::Warning->value, $levels, true );
				$results = [ ...$this->module_failures(), ...$this->service( ConfigurationHealthChecker::class )->run()['diagnostics'] ];
				$counts  = array_fill_keys( $levels, 0 );
				$rows    = array_fill_keys( $levels, [] );
				foreach ( $results as $result ) {
					$level = $result->severity->value;
					++$counts[ $level ];
					if ( array_search( $level, $levels, true ) <= $lowest ) {
						$rows[ $level ][] = $result->to_array();
					}
				}
				// Worst first.
				$rows = array_merge( ...array_values( $rows ) );

				$this->out->rows( $format, $rows, [ 'severity', 'code', 'title', 'message', 'entity_type', 'entity_id' ] );
				$this->out->note( $format, sprintf( 'Errors: %d. Warnings: %d. Information: %d.', $counts['error'], $counts['warning'], $counts['info'] ) );

				return $counts['error'] > 0 || ( $input->flag( 'strict' ) && $counts['warning'] > 0 ) ? 1 : 0;
			}
		);
	}

	/** @return list<ConfigurationDiagnostic> */
	private function module_failures(): array {
		$results = [];
		foreach ( PluginModules::failures( $this->services )->all() as $module => $failure ) {
			$results[] = new ConfigurationDiagnostic(
				DiagnosticSeverity::Error,
				'module_failed',
				'A plugin module did not start',
				sprintf( 'The "%s" module failed during %s (%s) and is off for this request. See the PHP error log.', $module, $failure['phase'], $failure['error'] )
			);
		}

		return $results;
	}
}
