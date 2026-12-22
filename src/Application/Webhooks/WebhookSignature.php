<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Webhooks;

/**
 * The Standard Webhooks symmetric scheme (`v1`): base64( HMAC-SHA256( "id.timestamp.body" ) ).
 *
 * The timestamp is the time of the attempt and is part of what is signed. A receiver refuses a
 * request whose timestamp is outside its tolerance and an id it has already processed; together
 * these stop a captured request from being replayed. verify() is the reference for receivers.
 */
final class WebhookSignature {

	public const HEADER_ID        = 'webhook-id';
	public const HEADER_TIMESTAMP = 'webhook-timestamp';
	public const HEADER_SIGNATURE = 'webhook-signature';

	public const TOLERANCE_SECONDS = 300;

	private const SECRET_PREFIX = 'whsec_';
	private const SECRET_BYTES  = 32;

	private function __construct() {
	}

	public static function new_secret(): string {
		return self::SECRET_PREFIX . base64_encode( random_bytes( self::SECRET_BYTES ) );
	}

	/**
	 * @param list<string> $secrets The current secret, then the previous one while it is still valid.
	 *
	 * @return array<string, string>
	 */
	public static function headers( string $id, int $timestamp, string $body, array $secrets ): array {
		return [
			self::HEADER_ID        => $id,
			self::HEADER_TIMESTAMP => (string) $timestamp,
			self::HEADER_SIGNATURE => implode( ' ', array_map( static fn ( string $secret ): string => self::sign( $id, $timestamp, $body, $secret ), $secrets ) ),
		];
	}

	/**
	 * @param array<string, string> $headers Lower-case names.
	 */
	public static function verify( array $headers, string $body, string $secret, int $now, int $tolerance = self::TOLERANCE_SECONDS ): bool {
		$id        = $headers[ self::HEADER_ID ] ?? '';
		$timestamp = $headers[ self::HEADER_TIMESTAMP ] ?? '';
		if ( '' === $id || 1 !== preg_match( '/\A[0-9]{1,12}\z/', $timestamp ) || abs( $now - (int) $timestamp ) > $tolerance ) {
			return false;
		}
		$expected = self::sign( $id, (int) $timestamp, $body, $secret );
		$valid    = false;
		foreach ( explode( ' ', $headers[ self::HEADER_SIGNATURE ] ?? '' ) as $signature ) {
			$valid = hash_equals( $expected, $signature ) || $valid;
		}

		return $valid;
	}

	private static function sign( string $id, int $timestamp, string $body, string $secret ): string {
		$key = str_starts_with( $secret, self::SECRET_PREFIX ) ? base64_decode( substr( $secret, strlen( self::SECRET_PREFIX ) ), true ) : false;
		if ( false === $key || strlen( $key ) < 24 ) {
			throw new \InvalidArgumentException( 'The webhook signing secret is not usable.' );
		}

		return 'v1,' . base64_encode( hash_hmac( 'sha256', $id . '.' . $timestamp . '.' . $body, $key, true ) );
	}
}
