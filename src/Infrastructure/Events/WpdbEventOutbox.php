<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Events;

use CetechDeliveryEngine\Application\Api\PublicPayloadGuard;
use CetechDeliveryEngine\Application\Events\EventOutbox;
use CetechDeliveryEngine\Domain\Events\DomainEvent;
use CetechDeliveryEngine\Infrastructure\Persistence\EventOutboxSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\TableNames;

/**
 * The outbox table. The payload is stored as the exact JSON text that is later signed and sent, so
 * every attempt and every receiver gets the same bytes.
 */
final class WpdbEventOutbox implements EventOutbox {

	use WpdbReads;

	public function recorded( array $source_keys ): array {
		if ( [] === $source_keys ) {
			return [];
		}
		$table = TableNames::for( EventOutboxSchema::OUTBOX_SUFFIX );
		$in    = implode( ', ', array_fill( 0, count( $source_keys ), '%s' ) );

		return array_map( 'strval', array_column( $this->rows( "SELECT `source_key` FROM `{$table}` WHERE `source_key` IN ({$in})", ...$source_keys ), 'source_key' ) );
	}

	public function record( DomainEvent $event ): bool {
		$event_id = 'evt_' . bin2hex( random_bytes( 16 ) );
		$envelope = $event->envelope( $event_id );
		PublicPayloadGuard::assert_public( $envelope );
		$payload = wp_json_encode( $envelope, JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $payload ) ) {
			throw new \RuntimeException( 'An event could not be encoded.' );
		}
		$table = TableNames::for( EventOutboxSchema::OUTBOX_SUFFIX );

		// Two workers may read the same row; the unique source key keeps one event.
		return 1 === $this->write(
			"INSERT IGNORE INTO `{$table}` (`event_id`, `source_key`, `event_type`, `payload`, `fanned_out`, `occurred_at`, `created_at`) VALUES (%s, %s, %s, %s, 0, %s, %s)",
			$event_id,
			$event->source_key,
			$event->type->value,
			$payload,
			$event->occurred_at,
			self::utc( time() )
		);
	}
}
