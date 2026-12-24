<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\Idempotency;

use CetechDeliveryEngine\Application\Api\ApiWriteRefusal;
use CetechDeliveryEngine\Application\Api\ApiWriteResult;

/**
 * Runs a write once per caller and idempotency key (DE-API-005).
 *
 * - The first request claims the key, runs, and stores its accepted answer.
 * - A repeat with the same key and the same request gets that stored answer; nothing runs again.
 * - The same key with a different request is refused.
 * - A repeat that arrives while the first is still running is refused with a retry time.
 * - A refused or failed write stores nothing and frees the key, because nothing was accepted.
 *
 * A claim whose process died is taken over after LEASE_SECONDS and the write runs again. That is safe
 * because every write converges: a shipment is unique per order and group, and a status or tracking
 * details that are already set are accepted as they are.
 *
 * Only a hash of the key is stored, and it is scoped to the user, so one caller can never see
 * another caller's answer.
 */
final class IdempotentWrites {

	public const RETENTION_SECONDS = 604800;

	public const LEASE_SECONDS = 300;

	private const KEY = '/\A[A-Za-z0-9][A-Za-z0-9._:\-]{7,127}\z/D';

	private const PURGE_LIMIT = 20;

	/** @var \Closure(): int */
	private \Closure $clock;

	/**
	 * @param (callable(): int)|null $clock Production uses time().
	 */
	public function __construct( private readonly IdempotencyStore $store, ?callable $clock = null ) {
		$this->clock = null === $clock ? time( ... ) : \Closure::fromCallable( $clock );
	}

	/**
	 * @param array<string, mixed>       $input The request as the write will use it.
	 * @param callable(): ApiWriteResult $write
	 *
	 * @throws ApiWriteRefusal
	 */
	public function run( int $user_id, string $operation, ?string $key, array $input, callable $write ): ApiWriteResult {
		if ( null === $key || 1 !== preg_match( self::KEY, $key ) ) {
			throw new ApiWriteRefusal( ApiWriteRefusal::INVALID_IDEMPOTENCY_KEY );
		}
		ksort( $input );
		$name    = hash( 'sha256', 'cetech-de-api-key-v1|' . $user_id . '|' . $key );
		$request = hash( 'sha256', (string) json_encode( [ $operation, $input ], JSON_THROW_ON_ERROR ) );
		$now     = ( $this->clock )();

		$pending = self::encode( $now + self::RETENTION_SECONDS, [ 'request' => $request, 'claim' => bin2hex( random_bytes( 8 ) ), 'at' => $now ] );
		if ( ! $this->store->claim( $name, $pending ) ) {
			$replay = $this->existing( $name, $request, $pending, $now );
			if ( null !== $replay ) {
				return $replay;
			}
		}

		try {
			$result = $write();
		} catch ( \Throwable $error ) {
			$this->quietly( fn () => $this->store->release( $name, $pending ) );
			throw $error;
		}

		// The write is done. If its answer cannot be stored, the caller still gets it, and a repeat
		// after the lease converges on the same state.
		$this->quietly(
			function () use ( $name, $pending, $request, $result, $now ): void {
				$this->store->swap( $name, $pending, self::encode( $now + self::RETENTION_SECONDS, [ 'request' => $request, 'status' => $result->status, 'body' => $result->body ] ) );
				$this->store->purge( self::stamp( $now ), self::PURGE_LIMIT );
			}
		);

		return $result;
	}

	/**
	 * The stored answer, or null when this request now holds the key.
	 */
	private function existing( string $name, string $request, string $pending, int $now ): ?ApiWriteResult {
		$stored = $this->store->read( $name );
		if ( null === $stored ) {
			// Freed between the two statements: one more try decides it.
			if ( $this->store->claim( $name, $pending ) ) {
				return null;
			}
			throw self::in_progress();
		}
		[ $expires, $record ] = self::decode( $stored );
		if ( $expires <= $now ) {
			return $this->take_over( $name, $stored, $pending );
		}
		if ( ! hash_equals( (string) ( $record['request'] ?? '' ), $request ) ) {
			throw new ApiWriteRefusal( ApiWriteRefusal::IDEMPOTENCY_KEY_REUSED );
		}
		if ( isset( $record['status'], $record['body'] ) && is_array( $record['body'] ) ) {
			return new ApiWriteResult( (int) $record['status'], $record['body'], true );
		}
		if ( (int) ( $record['at'] ?? 0 ) + self::LEASE_SECONDS > $now ) {
			throw self::in_progress();
		}

		return $this->take_over( $name, $stored, $pending );
	}

	private function take_over( string $name, string $stored, string $pending ): null {
		if ( ! $this->store->swap( $name, $stored, $pending ) ) {
			throw self::in_progress();
		}

		return null;
	}

	private static function in_progress(): ApiWriteRefusal {
		return new ApiWriteRefusal( ApiWriteRefusal::REQUEST_IN_PROGRESS, [ 'retry_after' => 5 ] );
	}

	/** Fixed width, so stored values sort by expiry. */
	private static function stamp( int $time ): string {
		return sprintf( '%012d', $time );
	}

	/**
	 * @param array<string, mixed> $record
	 */
	private static function encode( int $expires, array $record ): string {
		return self::stamp( $expires ) . '|' . json_encode( $record, JSON_THROW_ON_ERROR );
	}

	/**
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private static function decode( string $stored ): array {
		$record = json_decode( substr( $stored, 13 ), true );
		if ( 1 !== preg_match( '/\A[0-9]{12}\|/', $stored ) || ! is_array( $record ) ) {
			throw new \RuntimeException( 'An idempotency record is not readable.' );
		}

		return [ (int) substr( $stored, 0, 12 ), $record ];
	}

	private function quietly( callable $step ): void {
		try {
			$step();
		} catch ( \Throwable ) {
			return;
		}
	}
}
