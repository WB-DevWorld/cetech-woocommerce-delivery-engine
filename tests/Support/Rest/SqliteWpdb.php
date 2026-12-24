<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Rest;

/**
 * A `$wpdb` stand-in that runs the prepared SQL on an in-memory SQLite database, so ordering,
 * keyset and offset semantics are executed rather than mimicked. SQLite accepts the backtick
 * identifiers the queries use; MySQL's `INSERT IGNORE` is `INSERT OR IGNORE` there.
 */
final class SqliteWpdb {

	public string $prefix = 'wp_';

	public string $options = 'wp_options';

	public string $last_error = '';

	/** @var list<string> */
	public array $queries = [];

	public \PDO $pdo;

	public function __construct() {
		$this->pdo = new \PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	}

	public function exec( string $sql ): void {
		$this->pdo->exec( $sql );
	}

	public function prepare( string $query, mixed ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$index = 0;

		return (string) preg_replace_callback(
			'/%[dsf]/',
			function ( array $match ) use ( &$index, $args ): string {
				$value = $args[ $index++ ] ?? null;

				return match ( $match[0] ) {
					'%d' => (string) (int) $value,
					'%f' => (string) (float) $value,
					default => (string) $this->pdo->quote( (string) $value ),
				};
			},
			$query
		);
	}

	/** Affected rows, or false with `last_error` set, like `$wpdb`. */
	public function query( string $sql ): int|false {
		$this->queries[] = $sql;
		try {
			return (int) $this->pdo->exec( (string) preg_replace( '/\AINSERT IGNORE /', 'INSERT OR IGNORE ', $sql ) );
		} catch ( \PDOException $error ) {
			$this->last_error = $error->getMessage();

			return false;
		}
	}

	public function get_var( string $sql ): mixed {
		$this->queries[] = $sql;
		$value           = $this->pdo->query( $sql )->fetchColumn();

		return false === $value ? null : $value;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function get_results( string $sql, mixed $output = null ): array {
		unset( $output );
		$this->queries[] = $sql;

		return $this->pdo->query( $sql )->fetchAll( \PDO::FETCH_ASSOC );
	}
}
