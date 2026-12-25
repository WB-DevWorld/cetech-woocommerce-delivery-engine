<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\FeeAfterOrder;

use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangement;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangementRefused as Refused;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FeeArrangementTest extends TestCase {

	private const PLACE = [ 'id' => 4, 'name' => 'Example shop', 'address' => '1 Example Street' ];

	public function test_full_accept_case(): void {
		$paid = $this->offered()->accept( 1, 30, 'customer' )->with_fee_order( 77 )->settle( 40, 'woocommerce' );

		self::assertSame( FeeStatus::Settled, $paid->status );
		self::assertSame( '45.00', $paid->amount );
		self::assertSame( 77, $paid->fee_order_id );
		self::assertSame( [ 'started', 'offered', 'accepted', 'settled' ], array_column( $paid->history, 'event' ) );
		self::assertFalse( $paid->status->holds_delivery() );
	}

	public function test_full_refuse_case_collects_the_goods_without_a_fee_order(): void {
		$collecting = $this->offered()->accept( 1, 30, 'customer' )->with_fee_order( 77 )->collect( self::PLACE, 40, 'customer' );

		self::assertSame( FeeStatus::Collecting, $collecting->status );
		self::assertSame( self::PLACE, $collecting->pickup );
		self::assertSame( 0, $collecting->fee_order_id );
	}

	public function test_delivery_is_held_until_the_fee_is_settled(): void {
		$steps = [ FeeArrangement::start( 1 ), $this->offered(), $this->offered()->accept( 1, 30, 'customer' ), $this->offered()->decline( 30, 'customer' ), $this->offered()->close( 30, 'woocommerce' ) ];

		foreach ( $steps as $step ) {
			self::assertTrue( $step->status->holds_delivery(), $step->status->value );
		}
	}

	public function test_a_customer_cannot_accept_an_offer_that_was_replaced(): void {
		$second = $this->offered()->offer( '60', '', null, 25, 'user:1' );

		$this->refuses( Refused::OFFER_CHANGED, static fn () => $second->accept( 1, 30, 'customer' ) );
		self::assertSame( '60', $second->accept( 2, 30, 'customer' )->amount );
	}

	public function test_an_offer_ends_after_its_last_moment(): void {
		$offer = FeeArrangement::start( 10 )->offer( '45', '', 100, 20, 'user:1' );

		self::assertFalse( $offer->has_ended( 100 ) );
		self::assertTrue( $offer->has_ended( 101 ) );
		$this->refuses( Refused::OFFER_ENDED, static fn () => $offer->accept( 1, 101, 'customer' ) );
		self::assertSame( FeeStatus::Collecting, $offer->collect( self::PLACE, 101, 'customer' )->status );
	}

	public function test_steps_out_of_order_are_refused(): void {
		$settled = $this->offered()->accept( 1, 30, 'customer' )->settle( 40, 'woocommerce' );

		$this->refuses( Refused::WRONG_STEP, static fn () => FeeArrangement::start( 1 )->accept( 0, 2, 'customer' ) );
		$this->refuses( Refused::WRONG_STEP, static fn () => $settled->collect( self::PLACE, 50, 'customer' ) );
		$this->refuses( Refused::WRONG_STEP, static fn () => $settled->decline( 50, 'customer' ) );
		$this->refuses( Refused::WRONG_STEP, static fn () => $settled->offer( '1', '', null, 50, 'user:1' ) );
		$this->refuses( Refused::NO_PLACE, fn () => $this->offered()->collect( [ 'id' => 0, 'name' => '', 'address' => '' ], 50, 'customer' ) );
	}

	#[DataProvider( 'bad_amounts' )]
	public function test_an_amount_that_is_not_plain_money_is_refused( string $amount ): void {
		$this->refuses( Refused::BAD_AMOUNT, static fn () => FeeArrangement::start( 1 )->offer( $amount, '', null, 2, 'user:1' ) );
	}

	/** @return iterable<string, array{string}> */
	public static function bad_amounts(): iterable {
		foreach ( [ '', '-1', 'abc', '1e3', '12,50', '012', "5\n", '99999999999' ] as $amount ) {
			yield json_encode( $amount ) => [ $amount ];
		}
	}

	public function test_zero_is_a_free_delivery_and_no_offer_is_not(): void {
		self::assertTrue( FeeArrangement::start( 1 )->offer( '0.00', '', null, 2, 'user:1' )->is_free() );
		self::assertFalse( FeeArrangement::start( 1 )->is_free() );
	}

	public function test_a_payment_called_off_lets_the_customer_answer_again(): void {
		$again = $this->offered()->accept( 1, 30, 'customer' )->with_fee_order( 77 )->withdraw_acceptance( 40, 'woocommerce' );

		self::assertSame( FeeStatus::Offered, $again->status );
		self::assertSame( 0, $again->fee_order_id );
		self::assertSame( FeeStatus::Accepted, $again->accept( 1, 50, 'customer' )->status );
	}

	public function test_what_is_stored_comes_back_the_same(): void {
		$before = $this->offered()->collect( self::PLACE, 40, 'customer' );
		$after  = FeeArrangement::from_array( json_decode( (string) json_encode( $before->to_array() ), true ) );

		self::assertEquals( $before, $after );
	}

	public function test_unknown_stored_data_is_not_an_arrangement(): void {
		foreach ( [ null, '', [], [ 'format' => 2, 'status' => 'offered' ], [ 'format' => 1, 'status' => 'nonsense' ] ] as $data ) {
			self::assertNull( FeeArrangement::from_array( $data ) );
		}
	}

	private function offered(): FeeArrangement {
		return FeeArrangement::start( 10 )->offer( '45.00', 'By bus', null, 20, 'user:1' );
	}

	private function refuses( string $reason, callable $step ): void {
		try {
			$step();
		} catch ( Refused $refused ) {
			self::assertSame( $reason, $refused->reason );

			return;
		}

		self::fail( 'Expected a refusal: ' . $reason );
	}
}
