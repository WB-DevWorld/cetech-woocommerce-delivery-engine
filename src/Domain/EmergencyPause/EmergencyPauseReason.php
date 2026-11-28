<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\EmergencyPause;

/**
 * Frank's decision 4: a required free-text reason, trimmed, 3 to 500 characters, plain text only.
 *
 * "Plain text" means valid UTF-8 with no HTML tags, no control characters (so no line breaks)
 * and no bidirectional override characters. The limits are counted in characters, not bytes.
 */
final class EmergencyPauseReason {

	public const MIN_CHARACTERS = 3;
	public const MAX_CHARACTERS = 500;

	/** @throws EmergencyPauseInvalidInput */
	public static function parse( mixed $input ): string {
		if ( ! is_string( $input ) ) {
			throw new EmergencyPauseInvalidInput( 'reason_required' );
		}
		$reason = trim( $input );
		if ( '' === $reason ) {
			throw new EmergencyPauseInvalidInput( 'reason_required' );
		}
		if ( ! self::is_plain_text( $reason ) ) {
			throw new EmergencyPauseInvalidInput( 'reason_not_plain_text' );
		}
		$length = self::length( $reason );
		if ( $length < self::MIN_CHARACTERS ) {
			throw new EmergencyPauseInvalidInput( 'reason_too_short' );
		}
		if ( $length > self::MAX_CHARACTERS ) {
			throw new EmergencyPauseInvalidInput( 'reason_too_long' );
		}

		return $reason;
	}

	/** Structural check for a stored reason: the input rules may tighten later without locking old states out. */
	public static function is_storable( string $reason ): bool {
		return '' !== $reason && self::is_plain_text( $reason ) && self::length( $reason ) <= self::MAX_CHARACTERS;
	}

	public static function length( string $text ): int {
		$count = preg_match_all( '/./su', $text );

		return false === $count ? PHP_INT_MAX : $count;
	}

	private static function is_plain_text( string $text ): bool {
		if ( 1 !== preg_match( '//u', $text ) ) {
			return false;
		}
		// Control characters (including line breaks and tabs) and bidirectional overrides.
		if ( 1 === preg_match( '/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $text ) ) {
			return false;
		}

		return strip_tags( $text ) === $text;
	}
}
