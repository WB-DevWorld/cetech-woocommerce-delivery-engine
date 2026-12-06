<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\EmergencyPause;

/**
 * Frank's decision 4: a required free-text reason, trimmed, 3 to 500 characters, plain text only.
 *
 * "Plain text" means valid UTF-8 with no HTML tags, no control characters, no line or paragraph
 * separators (so the reason is one line) and no bidirectional override characters.
 *
 * The stored state must fit the option's 2 KiB limit, so the reason also has a size limit of
 * 1,500 bytes of UTF-8. Every character of the Basic Multilingual Plane (Latin, Greek, Cyrillic,
 * Arabic, Hebrew, Devanagari, Chinese, Japanese, Korean and the rest) takes at most 3 bytes, so
 * any 500 of them fit. Only characters outside it, mostly emoji and rare symbols, take 4 bytes,
 * so a reason made only of those must be shorter (at most 375 of them). With both limits the
 * encoded state stays under 2 KiB in the worst case; EmergencyPauseReasonTest proves it.
 */
final class EmergencyPauseReason {

	public const MIN_CHARACTERS = 3;
	public const MAX_CHARACTERS = 500;
	public const MAX_BYTES = 1500;

	/** @throws EmergencyPauseInvalidInput */
	public static function parse( mixed $input ): string {
		if ( ! is_string( $input ) ) {
			throw new EmergencyPauseInvalidInput( 'reason_required' );
		}
		$reason = trim( $input );
		if ( '' === $reason ) {
			throw new EmergencyPauseInvalidInput( 'reason_required' );
		}
		if ( ! self::is_plain_text( $reason, true ) ) {
			throw new EmergencyPauseInvalidInput( 'reason_not_plain_text' );
		}
		$length = self::length( $reason );
		if ( $length < self::MIN_CHARACTERS ) {
			throw new EmergencyPauseInvalidInput( 'reason_too_short' );
		}
		if ( $length > self::MAX_CHARACTERS ) {
			throw new EmergencyPauseInvalidInput( 'reason_too_long' );
		}
		if ( strlen( $reason ) > self::MAX_BYTES ) {
			throw new EmergencyPauseInvalidInput( 'reason_too_large' );
		}

		return $reason;
	}

	/**
	 * Structural check for a stored reason. It is deliberately looser than parse() (the first
	 * release's rule): a state saved under earlier input rules must stay readable, or checkout
	 * would be refused as unreadable.
	 */
	public static function is_storable( string $reason ): bool {
		return '' !== $reason && self::is_plain_text( $reason, false ) && self::length( $reason ) <= self::MAX_CHARACTERS;
	}

	public static function length( string $text ): int {
		$count = preg_match_all( '/./su', $text );

		return false === $count ? PHP_INT_MAX : $count;
	}

	private static function is_plain_text( string $text, bool $one_line ): bool {
		if ( 1 !== preg_match( '//u', $text ) ) {
			return false;
		}
		// Control characters (line feed, carriage return, tab, NEL and the rest) and bidirectional
		// overrides and isolates; new input also refuses the Unicode line and paragraph
		// separators U+2028 and U+2029.
		$pattern = $one_line
			? '/[\p{Cc}\p{Zl}\p{Zp}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u'
			: '/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';
		if ( 1 === preg_match( $pattern, $text ) ) {
			return false;
		}

		return strip_tags( $text ) === $text;
	}
}
