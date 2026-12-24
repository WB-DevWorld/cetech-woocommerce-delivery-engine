<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Api;

/**
 * Signs a call that changes something. The method and path are part of what is signed, so a signed
 * body cannot be sent again to another quote or record.
 */
final class Signature {

	public const ALLOWED_SECONDS = 300;

	/** @param string $path From `/quotes`, `/records` or `/masters` on, without the base address. */
	public static function make( #[\SensitiveParameter] string $secret, int $timestamp, string $method, string $path, string $body ): string {
		return base64_encode( hash_hmac( 'sha256', $timestamp . "\n" . strtoupper( $method ) . "\n" . $path . "\n" . $body, $secret, true ) );
	}

	public static function is_fresh( int $timestamp, int $now ): bool {
		return abs( $now - $timestamp ) <= self::ALLOWED_SECONDS;
	}
}
