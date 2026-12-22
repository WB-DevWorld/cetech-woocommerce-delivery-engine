<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Cli;

/**
 * What a Delivery Engine command may do with the terminal (DE-CLI-007, DE-CLI-009).
 *
 * Data goes to standard output only, and warnings and errors go to standard error, so
 * `--format=json` output can always be piped to another program.
 */
interface CliOutput {

	public const FORMATS = [ 'table', 'csv', 'json', 'yaml' ];

	/**
	 * A list of records.
	 *
	 * @param string                     $format One of FORMATS.
	 * @param list<array<string, mixed>> $rows
	 * @param list<string>               $columns The columns of a table or CSV. JSON and YAML carry whole records.
	 */
	public function rows( string $format, array $rows, array $columns ): void;

	/**
	 * One record: field and value rows as a table or CSV, the whole object as JSON or YAML.
	 *
	 * @param array<string, mixed> $record
	 */
	public function record( string $format, array $record ): void;

	/** A line for people, never printed with a machine-readable format. */
	public function note( string $format, string $message ): void;

	/** To standard error. */
	public function warning( string $message ): void;

	/** To standard error, then ends the command with exit code 1. */
	public function error( string $message ): void;

	/** Whether a person is there to answer a question. */
	public function interactive(): bool;

	/** Asks on standard error and returns true only for an explicit yes. */
	public function ask( string $question ): bool;

	/** Ends the command with this exit code. */
	public function halt( int $exit_code ): void;
}
