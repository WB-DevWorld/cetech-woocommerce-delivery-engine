<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Cli;

use CetechDeliveryEngine\Application\Bulk\BulkJobEngine;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationExporter;

/**
 * `wp cetech-de config export`. The `bulk` commands are in BulkCommand.
 */
final class BulkJobCliCommand {

	public function __construct(
		BulkJobEngine $engine,
		private readonly ConfigurationExporter $exporter
	) {
	}

	public function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( '\WP_CLI' ) ) {
			return;
		}
		$exporter = $this->exporter;
		\WP_CLI::add_command(
			'cetech-de config',
			new class( $exporter ) {
				public function __construct( private ConfigurationExporter $exporter ) {
				}
				/**
				 * @param list<string>          $args
				 * @param array<string, string> $assoc
				 */
				public function export( array $args, array $assoc ): void {
					$private = ! empty( $assoc['include-private'] ) && current_user_can( 'manage_private_sources' );
					$package = $this->exporter->export( [], $private, $private );
					$file    = (string) ( $assoc['file'] ?? '' );
					$json    = $package->to_json();
					if ( '' !== $file ) {
						if ( false === file_put_contents( $file, $json ) ) {
							\WP_CLI::error( 'Unable to write export file.' );
						}
						\WP_CLI::success( $file );
						return;
					}
					\WP_CLI::log( $json );
				}
			}
		);
	}
}
