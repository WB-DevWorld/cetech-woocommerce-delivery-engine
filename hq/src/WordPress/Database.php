<?php

declare(strict_types=1);

namespace CetechDeliveryHq\WordPress;

/** Runs HQ's queries through `$wpdb`. A failed query is an exception, never an empty answer. */
final class Database {

	public function table( string $name ): string {
		global $wpdb;

		return $wpdb->prefix . 'cetech_hq_' . $name;
	}

	/** @return int Rows changed. */
	public function run( string $sql, string|int ...$values ): int {
		global $wpdb;
		$shown  = $wpdb->suppress_errors( true );
		$result = $wpdb->query( [] === $values ? $sql : $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $shown );
		if ( false === $result ) {
			throw new \RuntimeException( 'A Delivery HQ query failed: ' . $wpdb->last_error );
		}

		return true === $result ? 0 : (int) $result;
	}

	/**
	 * @return list<array<string, string|null>>
	 */
	public function rows( string $sql, string|int ...$values ): array {
		global $wpdb;
		$this->run( $sql, ...$values );

		return array_map( static fn ( object $row ): array => (array) $row, $wpdb->last_result );
	}

	public function transaction( callable $work ): mixed {
		$this->run( 'START TRANSACTION' );
		try {
			$result = $work();
			$this->run( 'COMMIT' );

			return $result;
		} catch ( \Throwable $error ) {
			$this->run( 'ROLLBACK' );
			throw $error;
		}
	}

	/**
	 * @param array<mixed> $data
	 */
	public static function pack( array $data ): string {
		return json_encode( $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
	}

	/**
	 * @return array<mixed>
	 */
	public static function unpack( string $text ): array {
		return json_decode( $text, true, 64, JSON_THROW_ON_ERROR );
	}
}
