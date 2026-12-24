<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Tests;

use CetechDeliveryHq\Tests\Support\HqTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The cases every HQ and every client must pass (hq/tests/cases/README.md). */
final class AgreedCasesTest extends HqTestCase {

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function quote_cases(): iterable {
		foreach ( [ '01_one_line_standard', '02_mixed_delivery_and_pickup', '03_outside_area', '04_bulky_needs_staff_quote' ] as $case ) {
			yield $case => [ $case ];
		}
	}

	#[DataProvider( 'quote_cases' )]
	public function test_quote_case( string $case ): void {
		$case   = self::json_file( $case . '.json' );
		$answer = $this->call( 'POST', '/quotes', $case['request']['body'] );

		self::assertSame( 200, $answer->status );
		self::assertHolds( $case['expect'], $answer->body );
	}

	public function test_05_confirm_mismatch(): void {
		$case   = self::json_file( '05_confirm_mismatch.json' );
		$quote  = $this->quote();
		$body   = array_replace( $case['request']['body'], [ 'cart_hash' => $quote['cart_hash'] ] );
		$answer = $this->call( 'POST', '/quotes/' . $quote['quote_id'] . '/confirm', $body );

		self::assertSame( 200, $answer->status );
		self::assertHolds( $case['expect'], $answer->body );
	}

	/** The answer may say more than the case, but lists must have the same length and order. */
	private static function assertHolds( mixed $expected, mixed $actual, string $at = 'answer' ): void {
		if ( ! is_array( $expected ) ) {
			self::assertSame( $expected, $actual, $at );

			return;
		}
		self::assertIsArray( $actual, $at );
		if ( array_is_list( $expected ) ) {
			self::assertCount( count( $expected ), $actual, $at );
		}
		foreach ( $expected as $key => $value ) {
			self::assertArrayHasKey( $key, $actual, $at );
			self::assertHolds( $value, $actual[ $key ], $at . '.' . $key );
		}
	}
}
