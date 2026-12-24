<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support;

/**
 * Real database connection that carries out the CREATE TABLE statements given to the dbDelta stand-in
 * (tests/Integration/stubs) and can refuse one chosen statement, as a full or lost server would.
 *
 * Unlike WordPress's dbDelta it never alters an existing table: it creates what is missing.
 */
final class UpgradingWpdb {

	/** A statement that contains this text fails. Empty: nothing fails. */
	public string $refuse = '';

	/** Let this many matching statements pass before the refusal. */
	public int $refuse_after = 0;

	public int $refused = 0;

	public function __construct( private RealMysqliWpdb $inner ) {
	}

	public function register_table_definition( string $sql ): void {
		$this->query( (string) preg_replace( '/^\s*CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', $sql ) );
	}

	/** The spelling WordPress uses; the exact checks of schema 7 and later accept no other. */
	public function get_charset_collate(): string {
		return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
	}

	public function query( mixed $sql ): int|bool {
		return $this->refuses( (string) $sql ) ? false : $this->inner->query( $sql );
	}

	/** @param array<string, mixed> $data */
	public function insert( string $table, array $data, mixed $format = null ): int|false {
		return $this->refuses( 'INSERT INTO ' . $table ) ? false : $this->inner->insert( $table, $data, $format );
	}

	public function get_results( string $sql, mixed $output = 'ARRAY_A' ): array {
		return $this->refuses( $sql ) ? [] : $this->inner->get_results( $sql, $output );
	}

	public function __get( string $name ): mixed {
		return $this->inner->$name;
	}

	public function __isset( string $name ): bool {
		return isset( $this->inner->$name );
	}

	/** @param list<mixed> $arguments */
	public function __call( string $name, array $arguments ): mixed {
		return $this->inner->$name( ...$arguments );
	}

	private function refuses( string $sql ): bool {
		if ( '' === $this->refuse || ! str_contains( $sql, $this->refuse ) || $this->refuse_after-- > 0 ) {
			return false;
		}
		++$this->refused;
		$this->inner->query( 'REFUSED BY TEST' );

		return true;
	}
}
