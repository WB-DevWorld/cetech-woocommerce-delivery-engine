<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\EmergencyPause;

use CetechDeliveryEngine\Domain\EmergencyControl\EmergencyControlState;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseInvalidInput;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseReason;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Decision 4: required free-text reason, trimmed, 3 to 500 characters, plain text only. */
final class EmergencyPauseReasonTest extends TestCase {

	public function test_reason_is_trimmed_and_kept_otherwise_exactly(): void {
		self::assertSame( 'Courier strike in Accra', EmergencyPauseReason::parse( "  Courier strike in Accra \t" ) );
		self::assertSame( 'a < b & "quotes" > c', EmergencyPauseReason::parse( 'a < b & "quotes" > c' ) );
	}

	public function test_limits_are_three_and_five_hundred_characters_counted_as_characters_not_bytes(): void {
		self::assertSame( 'abc', EmergencyPauseReason::parse( 'abc' ) );
		self::assertSame( str_repeat( 'x', 500 ), EmergencyPauseReason::parse( str_repeat( 'x', 500 ) ) );
		$accented = str_repeat( 'é', 500 );
		self::assertSame( $accented, EmergencyPauseReason::parse( $accented ), '500 two-byte characters are 500 characters.' );
		self::assertSame( 'ɛɔŋ', EmergencyPauseReason::parse( 'ɛɔŋ' ), 'Three characters even though six bytes.' );
	}

	public function test_any_500_characters_from_common_alphabets_fit_and_emoji_have_a_size_limit(): void {
		foreach ( [ 'é', 'ж', 'ع', '€', '中', 'ह', '한' ] as $character ) {
			$reason = str_repeat( $character, 500 );
			self::assertSame( $reason, EmergencyPauseReason::parse( $reason ), $character . ' x 500' );
		}
		$emoji = str_repeat( "\u{1F69A}", 375 );
		self::assertSame( $emoji, EmergencyPauseReason::parse( $emoji ), '375 four-byte characters are 1,500 bytes.' );
	}

	public function test_a_stored_reason_from_the_first_release_still_reads(): void {
		// The first release accepted U+2028 inside a reason; such a stored state must stay readable.
		self::assertTrue( EmergencyPauseReason::is_storable( "Courier\u{2028}strike" ) );
		self::assertFalse( EmergencyPauseReason::is_storable( "Courier\nstrike" ) );
	}

	/**
	 * Proof that every reason parse() accepts fits the option's 2 KiB limit with every other field
	 * at its largest: 19-digit ids, revision PHP_INT_MAX and the longest action name. The worst
	 * cases are the JSON escapes (a quote or backslash doubles) and four-byte characters.
	 */
	public function test_every_accepted_reason_fits_the_two_kilobyte_option_in_the_worst_case(): void {
		$base = EmergencyPauseRecord::from_json(
			PHP_INT_MAX,
			json_encode( [ 'format_version' => 2, 'site_id' => PHP_INT_MAX, 'state' => 'checkout_suspended', 'revision' => PHP_INT_MAX - 1, 'reason' => 'Courier strike', 'ends_at' => PHP_INT_MAX, 'paused_by' => PHP_INT_MAX, 'paused_at' => PHP_INT_MAX - 2, 'changed_by' => PHP_INT_MAX, 'changed_at' => PHP_INT_MAX - 2, 'last_action' => 'pause' ], JSON_THROW_ON_ERROR )
		);
		$emoji      = "\u{1F69A}";
		$backslash  = chr( 92 );
		$candidates = [
			str_repeat( '"', 500 ),
			str_repeat( $backslash, 500 ),
			str_repeat( $emoji, 375 ),
			str_repeat( '"', 167 ) . str_repeat( $emoji, 333 ),
			str_repeat( $backslash, 167 ) . str_repeat( $emoji, 333 ),
			str_repeat( '€', 500 ),
			str_repeat( '"€', 250 ),
		];
		mt_srand( 2026 );
		$alphabet = [ 'a', '"', $backslash, 'é', '€', $emoji, ' ' ];
		for ( $i = 0; $i < 300; $i++ ) {
			$text = 'x';
			for ( $n = mt_rand( 3, 500 ), $j = 2; $j < $n; $j++ ) {
				$text .= $alphabet[ mt_rand( 0, count( $alphabet ) - 1 ) ];
			}
			$candidates[] = $text . 'x';
		}
		$largest  = 0;
		$accepted = 0;
		foreach ( $candidates as $candidate ) {
			try {
				$reason = EmergencyPauseReason::parse( $candidate );
			} catch ( EmergencyPauseInvalidInput ) {
				continue;
			}
			++$accepted;
			$changed = $base->update( PHP_INT_MAX, PHP_INT_MAX - 1, $reason, PHP_INT_MAX );
			self::assertNotNull( $changed );
			self::assertSame( PHP_INT_MAX, $changed->revision );
			$largest = max( $largest, strlen( $changed->to_json() ) );
		}
		self::assertGreaterThan( 100, $accepted );
		self::assertGreaterThan( 1900, $largest, 'The worst cases were reached.' );
		self::assertLessThanOrEqual( EmergencyControlState::MAX_BYTES, $largest );
	}

	#[DataProvider( 'refused' )]
	public function test_invalid_reasons_are_refused_with_the_rule_that_failed( mixed $input, string $code ): void {
		try {
			EmergencyPauseReason::parse( $input );
			self::fail( 'The reason must be refused.' );
		} catch ( EmergencyPauseInvalidInput $error ) {
			self::assertSame( $code, $error->field_code );
		}
	}

	/** @return array<string, array{0: mixed, 1: string}> */
	public static function refused(): array {
		return [
			'missing'          => [ null, 'reason_required' ],
			'array'            => [ [ 'Courier strike' ], 'reason_required' ],
			'integer'          => [ 123, 'reason_required' ],
			'empty'            => [ '', 'reason_required' ],
			'only spaces'      => [ "   \t ", 'reason_required' ],
			'two characters'   => [ 'ab', 'reason_too_short' ],
			'two after trim'   => [ '  ab  ', 'reason_too_short' ],
			'501 characters'   => [ str_repeat( 'x', 501 ), 'reason_too_long' ],
			'501 multibyte'    => [ str_repeat( 'é', 501 ), 'reason_too_long' ],
			'html tag'         => [ 'Paused <b>now</b>', 'reason_not_plain_text' ],
			'script'           => [ '<script>alert(1)</script> x', 'reason_not_plain_text' ],
			'line break'       => [ "First line\nsecond line", 'reason_not_plain_text' ],
			'tab inside'       => [ "Courier\tstrike", 'reason_not_plain_text' ],
			'nul byte'         => [ "Courier\0strike", 'reason_not_plain_text' ],
			'bidi override'    => [ "Courier \u{202E}ekirts", 'reason_not_plain_text' ],
			'line separator'   => [ "Courier\u{2028}strike", 'reason_not_plain_text' ],
			'paragraph sep'    => [ "Courier\u{2029}strike", 'reason_not_plain_text' ],
			'next line (NEL)'  => [ "Courier\u{0085}strike", 'reason_not_plain_text' ],
			'vertical tab'     => [ "Courier\vstrike", 'reason_not_plain_text' ],
			'form feed'        => [ "Courier\fstrike", 'reason_not_plain_text' ],
			'carriage return'  => [ "Courier\rstrike", 'reason_not_plain_text' ],
			'376 emoji'        => [ str_repeat( "\u{1F69A}", 376 ), 'reason_too_large' ],
			'350 emoji 150 a'  => [ str_repeat( "\u{1F69A}", 350 ) . str_repeat( 'a', 150 ), 'reason_too_large' ],
			'invalid utf8'     => [ "Courier \xff strike", 'reason_not_plain_text' ],
		];
	}
}
