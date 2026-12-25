<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Returns;

use CetechDeliveryEngine\Application\Returns\ReturnPolicy;
use CetechDeliveryEngine\Application\Returns\ReturnPolicyHistory;
use CetechDeliveryEngine\Domain\Returns\ReturnPayer;
use CetechDeliveryEngine\Domain\Returns\ReturnReason;

final class ReturnPolicyTest extends ReturnTestCase {

	public function test_as_shipped_nothing_is_promised(): void {
		$policy = $this->policies->current();
		self::assertSame( [], $policy->sentences() );
		self::assertNull( $policy->last_day( $this->now ) );
		foreach ( ReturnReason::cases() as $reason ) {
			self::assertSame( ReturnPayer::Undecided, $policy->payer_for( $reason ) );
		}
		self::assertSame( [], ( new ReturnPolicy( payer: 'shop', change_of_mind: true, refund_all_if_fee_refused: true ) )->sentences(), 'Without days there is no promise to pay either.' );
	}

	public function test_customers_read_what_the_shop_chose(): void {
		$policy = new ReturnPolicy( 7, true, ReturnPolicy::PAYER_BY_FAULT, 'cut cable', 'Keep the box.' );
		self::assertSame( [ 'You can return goods within 7 days after you receive them.', 'We pay for the return when the goods are wrong, damaged or faulty. Otherwise you pay for it.', 'These goods can’t be returned: cut cable', 'Keep the box.' ], $policy->sentences() );
		self::assertSame( [ 'You can return goods that are wrong, damaged or faulty within 14 days after you receive them.', 'We pay for the return.' ], ( new ReturnPolicy( 14, false, ReturnPolicy::PAYER_BY_FAULT ) )->sentences() );
		self::assertSame( '2027-01-01', $policy->last_day( $this->now )?->format( 'Y-m-d' ) );
	}

	public function test_who_pays_follows_the_reason(): void {
		$policy = new ReturnPolicy( 7, true, ReturnPolicy::PAYER_BY_FAULT );
		self::assertSame( [ ReturnPayer::Shop, ReturnPayer::Customer, ReturnPayer::Undecided, ReturnPayer::Undecided ], array_map( $policy->payer_for( ... ), [ ReturnReason::Faulty, ReturnReason::ChangedMind, ReturnReason::Other, ReturnReason::DeliveryFailed ] ) );
	}

	public function test_an_order_keeps_the_policy_it_was_placed_under(): void {
		self::assertTrue( $this->policies->save( new ReturnPolicy( 14 ), 1000, 9 ) );
		self::assertFalse( $this->policies->save( new ReturnPolicy( 14 ), 1500, 9 ), 'Saving the same again adds nothing.' );
		self::assertTrue( $this->policies->save( new ReturnPolicy( 7 ), 2000, 9 ) );

		self::assertSame( [ 0, 14, 14, 7 ], array_map( fn ( int $time ): int => $this->policies->at( $time )->days, [ 999, 1000, 1999, 2000 ] ) );
		self::assertSame( [ 1000, 2000 ], array_column( $this->policies->versions(), 'from' ) );
	}

	public function test_a_damaged_setting_promises_nothing(): void {
		foreach ( [ 'x', [ 'x' ], [ [ 'from' => 'soon', 'days' => 7 ] ], [ [ 'from' => 1, 'days' => -4, 'payer' => 'nobody', 'text' => [ 'x' ] ] ] ] as $stored ) {
			update_option( ReturnPolicyHistory::OPTION, $stored );
			self::assertSame( [], $this->policies->current()->sentences() );
		}
	}
}
