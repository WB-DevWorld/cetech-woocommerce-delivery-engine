<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\EmergencyPause;

use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseInvalidInput;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseReason;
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
			'invalid utf8'     => [ "Courier \xff strike", 'reason_not_plain_text' ],
		];
	}
}
