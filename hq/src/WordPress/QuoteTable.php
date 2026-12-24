<?php

declare(strict_types=1);

namespace CetechDeliveryHq\WordPress;

use CetechDeliveryHq\Store\QuoteStore;

final class QuoteTable implements QuoteStore {

	public function __construct( private readonly Database $database ) {
	}

	public function save( string $quote_id, array $entry ): void {
		$this->database->run( 'INSERT INTO ' . $this->database->table( 'quotes' ) . ' (quote_id, entry, created_at) VALUES (%s, %s, UTC_TIMESTAMP())', $quote_id, Database::pack( $entry ) );
	}

	public function find( string $quote_id ): ?array {
		$row = $this->database->rows( 'SELECT entry FROM ' . $this->database->table( 'quotes' ) . ' WHERE quote_id = %s', $quote_id )[0] ?? null;

		return null === $row ? null : Database::unpack( $row['entry'] );
	}

	/** Every look at a cart makes a quote. The old ones that no order used are of no value to anyone. */
	public function remove_unused( \DateTimeImmutable $before ): int {
		return $this->database->run(
			'DELETE q FROM ' . $this->database->table( 'quotes' ) . ' q LEFT JOIN ' . $this->database->table( 'records' ) . ' r ON r.quote_id = q.quote_id WHERE r.quote_id IS NULL AND q.created_at < %s',
			$before->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' )
		);
	}
}
