<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Events;

/**
 * One recorded fact, ready for the outbox.
 *
 * `source_key` identifies the stored record the event was read from, so recording it twice is
 * harmless. `sequence` grows with every later event of the same subject; a receiver ignores an
 * event whose sequence is not above the last one it applied.
 */
final class DomainEvent {

	/** Version of the envelope and of every `data` shape. A breaking change raises it. */
	public const SCHEMA_VERSION = 1;

	/**
	 * @param string               $occurred_at UTC `Y-m-d H:i:s`.
	 * @param array<string, mixed> $data
	 */
	public function __construct(
		public readonly DomainEventType $type,
		public readonly string $source_key,
		public readonly string $subject,
		public readonly int $sequence,
		public readonly string $occurred_at,
		public readonly array $data
	) {
		if ( '' === $source_key || strlen( $source_key ) > 191 || '' === $subject || $sequence < 1 ) {
			throw new \InvalidArgumentException( 'A domain event needs a source key, a subject and a sequence.' );
		}
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $occurred_at, new \DateTimeZone( 'UTC' ) );
		if ( false === $time || $time->format( 'Y-m-d H:i:s' ) !== $occurred_at ) {
			throw new \InvalidArgumentException( 'A domain event needs a UTC time.' );
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function envelope( string $event_id ): array {
		return [
			'id'             => $event_id,
			'type'           => $this->type->value,
			'schema_version' => self::SCHEMA_VERSION,
			'timestamp'      => str_replace( ' ', 'T', $this->occurred_at ) . 'Z',
			'subject'        => $this->subject,
			'sequence'       => $this->sequence,
			'data'           => $this->data,
		];
	}
}
