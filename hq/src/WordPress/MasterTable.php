<?php

declare(strict_types=1);

namespace CetechDeliveryHq\WordPress;

use CetechDeliveryHq\Contract\HqProblem;
use CetechDeliveryHq\Store\MasterStore;

final class MasterTable implements MasterStore {

	private const ROWS_AT_ONCE = 500;

	public function __construct( private readonly Database $database ) {
	}

	public function whole_set( string $kind ): ?array {
		$set = $this->database->rows( 'SELECT source, generated_at FROM ' . $this->database->table( 'master_sets' ) . ' WHERE kind = %s', $kind )[0] ?? null;
		if ( null === $set ) {
			return null;
		}
		$items = [];
		foreach ( $this->database->rows( 'SELECT item_key, item FROM ' . $this->database->table( 'masters' ) . ' WHERE kind = %s', $kind ) as $row ) {
			$items[ $row['item_key'] ] = Database::unpack( $row['item'] );
		}

		return $set + [ 'items' => $items ];
	}

	public function replace( string $kind, array $set ): void {
		$sets  = $this->database->table( 'master_sets' );
		$items = $this->database->table( 'masters' );
		$this->database->transaction(
			function () use ( $kind, $set, $sets, $items ): void {
				// The first statement takes the row, so two sends of one kind wait for each other.
				$this->database->run( "INSERT INTO $sets (kind, source, generated_at) VALUES (%s, %s, '') ON DUPLICATE KEY UPDATE kind = VALUES(kind)", $kind, $set['source'] );
				$known = $this->database->rows( "SELECT generated_at FROM $sets WHERE kind = %s FOR UPDATE", $kind )[0]['generated_at'];
				if ( $set['generated_at'] < $known ) {
					throw new HqProblem( 'stale_masters', 'HQ already has a newer set of this kind.' );
				}
				$this->database->run( "DELETE FROM $items WHERE kind = %s", $kind );
				foreach ( array_chunk( $set['items'], self::ROWS_AT_ONCE, true ) as $chunk ) {
					$values = [];
					foreach ( $chunk as $key => $item ) {
						array_push( $values, $kind, (string) $key, Database::pack( $item ) );
					}
					$this->database->run( "INSERT INTO $items (kind, item_key, item) VALUES " . implode( ', ', array_fill( 0, count( $chunk ), '(%s, %s, %s)' ) ), ...$values );
				}
				$this->database->run( "UPDATE $sets SET source = %s, generated_at = %s WHERE kind = %s", $set['source'], $set['generated_at'], $kind );
			}
		);
	}

	public function item( string $kind, string $key ): ?array {
		$row = $this->database->rows( 'SELECT item FROM ' . $this->database->table( 'masters' ) . ' WHERE kind = %s AND item_key = %s', $kind, $key )[0] ?? null;

		return null === $row ? null : Database::unpack( $row['item'] );
	}
}
