<?php

declare(strict_types=1);

namespace CetechManualMomo\Tests;

use CetechManualMomo\Rules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/src/Rules.php';

final class RulesTest extends TestCase {

	#[DataProvider( 'transaction_ids' )]
	public function test_transaction_id( string $raw, ?string $expected ): void {
		self::assertSame( $expected, Rules::transaction_id( $raw ) );
	}

	/** @return array<string, array{string, ?string}> */
	public static function transaction_ids(): array {
		return [
			'digits'            => [ '12345678901', '12345678901' ],
			'spaces and case'   => [ ' ab12 3456.x-7 ', 'AB123456.X-7' ],
			'too short'         => [ '12345', null ],
			'words, no number'  => [ 'I have paid', null ],
			'other signs'       => [ '123456<b>', null ],
			'too long'          => [ str_repeat( '1', 41 ), null ],
			'nothing'           => [ '', null ],
		];
	}

	#[DataProvider( 'momo_numbers' )]
	public function test_momo_number( string $raw, ?string $expected ): void {
		self::assertSame( $expected, Rules::momo_number( $raw ) );
	}

	/** @return array<string, array{string, ?string}> */
	public static function momo_numbers(): array {
		return [
			'local'                 => [ '020 000 0000', '0200000000' ],
			'with country code'     => [ '+233 20 000 0000', '0200000000' ],
			'code and zero'         => [ '+233 (0)20 000 0000', '0200000000' ],
			'00 before the code'    => [ '00233200000000', '0200000000' ],
			'without the first 0'   => [ '200000000', null ],
			'too short'             => [ '020000000', null ],
			'another country'       => [ '+2348000000000', null ],
			'nothing'               => [ '', null ],
		];
	}

	#[DataProvider( 'whatsapp_numbers' )]
	public function test_whatsapp_number( string $raw, ?string $expected ): void {
		self::assertSame( $expected, Rules::whatsapp_number( $raw ) );
	}

	/** @return array<string, array{string, ?string}> */
	public static function whatsapp_numbers(): array {
		return [
			'Ghana, local'             => [ '0200000000', '233200000000' ],
			'Ghana, with code'         => [ '+233 20 000 0000', '233200000000' ],
			'another country'          => [ '+44 7700 900000', '447700900000' ],
			'another country with 00'  => [ '0044 7700 900000', '447700900000' ],
			'another country, no plus' => [ '7700900000', null ],
			'Ghana, wrong length'      => [ '+233 20 000', null ],
			'nothing'                  => [ '', null ],
		];
	}

	public function test_time_can_be_extended_once_and_only_near_the_end(): void {
		$payment = [ 'status' => 'awaiting', 'expires_at' => 10_000, 'extended' => false ];

		self::assertFalse( Rules::can_extend( $payment, 10_000 - 301 ) );
		self::assertTrue( Rules::can_extend( $payment, 10_000 - 300 ) );
		self::assertTrue( Rules::can_extend( $payment, 9_999 ) );
		self::assertFalse( Rules::can_extend( $payment, 10_000 ) );
		self::assertFalse( Rules::can_extend( [ 'extended' => true ] + $payment, 9_900 ) );
		self::assertFalse( Rules::can_extend( [ 'status' => 'submitted' ] + $payment, 9_900 ) );
		self::assertFalse( Rules::can_extend( [ 'expires_at' => 0 ] + $payment, 9_900 ) );
	}

	public function test_the_same_person(): void {
		self::assertTrue( Rules::same_person( 'A@example.com ', '', 'a@example.com', '020' ) );
		self::assertTrue( Rules::same_person( 'a@example.com', '+233 20 000 0001', 'b@example.com', '0200000001' ) );
		self::assertFalse( Rules::same_person( 'a@example.com', '0200000001', 'b@example.com', '0200000002' ) );
		self::assertFalse( Rules::same_person( '', '', '', '' ) );
		self::assertFalse( Rules::same_person( '', '123', '', '123' ) );
	}

	#[DataProvider( 'moments' )]
	public function test_when_staff_will_have_checked( string $sent, string $expected ): void {
		$when = Rules::checked_by( new \DateTimeImmutable( $sent, new \DateTimeZone( 'Africa/Accra' ) ), '08:30', '17:00', [ 1, 2, 3, 4, 5, 6 ] );
		self::assertSame( $expected, $when instanceof \DateTimeImmutable ? $when->format( 'Y-m-d H:i' ) : $when );
	}

	/** @return array<string, array{string, string}> */
	public static function moments(): array {
		return [
			'Monday morning, open'        => [ '2027-01-04 08:30', 'hour' ],
			'just before the last hour'   => [ '2027-01-04 15:59', 'hour' ],
			'in the last hour'            => [ '2027-01-04 16:00', '2027-01-05 09:30' ],
			'before opening'              => [ '2027-01-04 06:00', '2027-01-04 09:30' ],
			'Saturday evening'            => [ '2027-01-02 20:00', '2027-01-04 09:30' ],
			'Sunday'                      => [ '2027-01-03 12:00', '2027-01-04 09:30' ],
		];
	}

	public function test_no_day_is_no_promise_and_one_day_comes_back_next_week(): void {
		$monday_evening = new \DateTimeImmutable( '2027-01-04 20:00' );

		self::assertNull( Rules::checked_by( $monday_evening, '08:30', '17:00', [] ) );
		self::assertEquals( new \DateTimeImmutable( '2027-01-11 09:30' ), Rules::checked_by( $monday_evening, '08:30', '17:00', [ 1 ] ) );
	}

	public function test_only_customers_in_ghana(): void {
		self::assertTrue( Rules::from_ghana( 'GH' ) );
		self::assertTrue( Rules::from_ghana( '' ), 'no country chosen yet' );
		self::assertFalse( Rules::from_ghana( 'US' ) );
	}

	public function test_an_amount_is_always_in_cedis(): void {
		self::assertSame( '₵150.00', Rules::cedis( '150' ) );
		self::assertSame( '₵12,345.60', Rules::cedis( 12345.6 ) );
	}

	public function test_time(): void {
		self::assertSame( '08:30', Rules::time( '8:30' ) );
		self::assertSame( '17:00', Rules::time( ' 17:00 ' ) );
		self::assertNull( Rules::time( '24:00' ) );
		self::assertNull( Rules::time( 'noon' ) );
	}
}
