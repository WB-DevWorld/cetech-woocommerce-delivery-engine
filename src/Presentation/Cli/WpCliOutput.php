<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Cli;

/** The real terminal, through WP-CLI's own formatter and exit handling. */
final class WpCliOutput implements CliOutput {

	public function rows( string $format, array $rows, array $columns ): void {
		if ( self::for_machines( $format ) ) {
			$this->structured( $format, $rows );
			return;
		}
		if ( [] === $rows && 'table' === $format ) {
			\WP_CLI::log( 'Nothing found.' );
			return;
		}
		$flat = [];
		foreach ( $rows as $row ) {
			$line = [];
			foreach ( $columns as $column ) {
				$line[ $column ] = self::cell( $format, $row[ $column ] ?? null );
			}
			$flat[] = $line;
		}
		\WP_CLI\Utils\format_items( $format, $flat, $columns );
	}

	public function record( string $format, array $record ): void {
		if ( self::for_machines( $format ) ) {
			$this->structured( $format, $record );
			return;
		}
		$rows = [];
		foreach ( $record as $field => $value ) {
			$rows[] = [ 'field' => (string) $field, 'value' => self::cell( $format, $value ) ];
		}
		\WP_CLI\Utils\format_items( $format, $rows, [ 'field', 'value' ] );
	}

	public function note( string $format, string $message ): void {
		if ( 'table' === $format ) {
			\WP_CLI::log( $message );
		}
	}

	public function warning( string $message ): void {
		\WP_CLI::warning( $message );
	}

	public function error( string $message ): void {
		\WP_CLI::error( $message );
	}

	public function interactive(): bool {
		return defined( 'STDIN' ) && stream_isatty( STDIN );
	}

	public function ask( string $question ): bool {
		fwrite( STDERR, $question . ' [y/n] ' );

		return in_array( strtolower( trim( (string) fgets( STDIN ) ) ), [ 'y', 'yes' ], true );
	}

	public function halt( int $exit_code ): void {
		\WP_CLI::halt( $exit_code );
	}

	private static function for_machines( string $format ): bool {
		return in_array( $format, [ 'json', 'yaml' ], true );
	}

	/** @param array<mixed> $data */
	private function structured( string $format, array $data ): void {
		\WP_CLI::print_value( $data, [ 'format' => $format ] );
	}

	/** In a table, unknown stays visibly different from zero, no and empty. In CSV it is an empty cell. */
	private static function cell( string $format, mixed $value ): string {
		return match ( true ) {
			null === $value    => 'csv' === $format ? '' : '-',
			is_bool( $value )  => $value ? 'yes' : 'no',
			[] === $value      => 'csv' === $format ? '' : 'none',
			is_array( $value ) => (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
			default            => (string) $value,
		};
	}
}
