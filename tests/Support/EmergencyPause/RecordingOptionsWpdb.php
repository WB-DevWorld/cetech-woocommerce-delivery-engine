<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\EmergencyPause;

/**
 * A `$wpdb` double holding one options table in memory. It records every SQL template and
 * answers only the statement shapes the portable pause store sends, with MySQL's affected-row
 * semantics (a matched but unchanged row counts as zero).
 */
final class RecordingOptionsWpdb {

	public string $options = 'wp_options';
	public string $last_error = '';
	public int $insert_id = 0;
	/** @var array<string, array{id: int, value: string}> */
	public array $rows = [];
	/** @var list<string> */
	public array $templates = [];
	public ?string $fail_next = null;
	private int $next_id = 100;
	/** @var array<string, array{0: string, 1: list<mixed>}> */
	private array $prepared = [];

	public function prepare( string $query, mixed ...$args ): string {
		$token                    = 'prepared#' . count( $this->prepared );
		$this->prepared[ $token ] = [ $query, $args ];

		return $token;
	}

	public function get_row( string $sql, mixed $output = 'ARRAY_A' ): ?array {
		[ $query, $args ] = $this->resolve( $sql );
		$this->last_error = '';
		if ( 'read' === $this->fail_next ) {
			$this->fail_next  = null;
			$this->last_error = 'Simulated read failure';

			return null;
		}
		if ( ! str_starts_with( $query, 'SELECT option_id, option_value FROM' ) ) {
			throw new \LogicException( 'Unexpected read: ' . $query );
		}
		$row = $this->rows[ (string) $args[0] ] ?? null;

		return null === $row ? null : [ 'option_id' => (string) $row['id'], 'option_value' => $row['value'] ];
	}

	public function query( string $sql ): int|bool {
		[ $query, $args ] = $this->resolve( $sql );
		$this->last_error = '';
		if ( 'write' === $this->fail_next ) {
			$this->fail_next  = null;
			$this->last_error = 'Simulated write failure';

			return false;
		}
		if ( str_starts_with( $query, 'INSERT IGNORE INTO' ) ) {
			[ $name, $value ] = $args;
			if ( isset( $this->rows[ $name ] ) ) {
				return 0;
			}
			$this->rows[ $name ] = [ 'id' => ++$this->next_id, 'value' => $value ];
			$this->insert_id     = $this->next_id;

			return 1;
		}
		if ( str_starts_with( $query, 'UPDATE' ) ) {
			[ $value, $name, $expected ] = $args;
			if ( ! isset( $this->rows[ $name ] ) || $this->rows[ $name ]['value'] !== $expected || $expected === $value ) {
				return 0;
			}
			$this->rows[ $name ]['value'] = $value;

			return 1;
		}
		throw new \LogicException( 'Unexpected statement: ' . $query );
	}

	/** @return array{0: string, 1: list<mixed>} */
	private function resolve( string $sql ): array {
		if ( ! isset( $this->prepared[ $sql ] ) ) {
			throw new \LogicException( 'Every statement must be prepared.' );
		}
		$this->templates[] = $this->prepared[ $sql ][0];

		return $this->prepared[ $sql ];
	}
}
