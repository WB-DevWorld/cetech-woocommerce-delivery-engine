<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Cli;

use CetechDeliveryEngine\Presentation\Cli\CliOutput;

/** Records what a command sent to the terminal and how it ended. */
final class RecordingCliOutput implements CliOutput {

	/** @var list<array<string, mixed>>|null */
	public ?array $rows = null;
	/** @var list<string> */
	public array $columns = [];
	/** @var array<string, mixed>|null */
	public ?array $record = null;
	/** @var list<string> */
	public array $notes = [];
	/** @var list<string> */
	public array $errors = [];
	public int $exit_code = 0;
	/** What a person at the terminal answers; null when nobody is there. */
	public ?bool $answer = null;
	/** Runs while the question is open, for changes made meanwhile. */
	public ?\Closure $while_asking = null;
	/** @var list<string> */
	public array $questions = [];

	public function rows( string $format, array $rows, array $columns ): void {
		$this->rows    = $rows;
		$this->columns = $columns;
	}

	public function record( string $format, array $record ): void {
		$this->record = $record;
	}

	public function note( string $format, string $message ): void {
		$this->notes[] = $message;
	}

	public function warning( string $message ): void {
		$this->errors[] = $message;
	}

	public function error( string $message ): void {
		$this->errors[]  = $message;
		$this->exit_code = 1;
	}

	public function interactive(): bool {
		return null !== $this->answer;
	}

	public function ask( string $question ): bool {
		$this->questions[] = $question;
		if ( null !== $this->while_asking ) {
			( $this->while_asking )();
		}

		return true === $this->answer;
	}

	public function halt( int $exit_code ): void {
		$this->exit_code = $exit_code;
	}

	/** Everything printed, for privacy checks. */
	public function printed(): string {
		return (string) json_encode( [ $this->rows, $this->record, $this->notes, $this->errors ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
}
