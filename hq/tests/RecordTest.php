<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Tests;

use CetechDeliveryHq\Api\Response;
use CetechDeliveryHq\Tests\Support\HqTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class RecordTest extends HqTestCase {

	public function test_an_order_charged_as_quoted_matches_and_can_be_read_back(): void {
		$answer = $this->confirm( $this->quote() );
		self::assertTrue( $answer->body['match'] );
		self::assertSame( [], $answer->body['mismatches'] );

		$record = $this->call( 'GET', '/records/test_shop/1001', key: self::BRIDGE_KEY )->body;
		self::assertSame( $answer->body['record'], $record );
		// The two names the Bridge's own charge check reads.
		self::assertSame( '10.00', $record['snapshot']['package_total_delivery_amount'] );
		self::assertSame( 'XTS', $record['snapshot']['currency_code'] );
	}

	public function test_confirming_twice_gives_the_same_record(): void {
		$quote     = $this->quote();
		$first     = $this->confirm( $quote );
		$this->now = $this->now->modify( '+2 days' );

		self::assertEquals( $first, $this->confirm( $quote, key: self::BRIDGE_KEY ) );
		self::assertCount( 1, $this->stores->records );
	}

	public function test_two_confirms_at_the_same_moment_make_one_record(): void {
		$quote                       = $this->quote();
		$this->stores->before_insert = fn (): Response => $this->confirm( $quote );
		$answer                      = $this->confirm( $quote );

		self::assertTrue( $answer->body['match'] );
		self::assertCount( 1, $this->stores->records );
		self::assertSame( array_key_first( $this->stores->records ), $answer->body['record_id'] );
	}

	public function test_a_quote_serves_one_order_and_an_order_has_one_quote(): void {
		$quote = $this->quote();
		$this->confirm( $quote );

		self::assertProblem( 'already_confirmed', $this->confirm( $quote, [ 'store_order_id' => '1002' ] ) );
		self::assertProblem( 'already_confirmed', $this->confirm( $this->quote() ) );
		self::assertCount( 1, $this->stores->records );
	}

	public function test_a_late_order_is_recorded_and_flagged(): void {
		$quote     = $this->quote();
		$this->now = $this->now->modify( '+31 minutes' );

		self::assertSame( [ 'quote_expired' ], $this->confirm( $quote )->body['mismatches'] );
		self::assertCount( 1, $this->stores->records );
	}

	public function test_a_cart_changed_after_the_quote_is_noticed_from_its_lines(): void {
		$cart    = self::cart();
		$quote   = $this->quote();
		$changed = [ [ 'quantity' => 9 ] + $cart['lines'][0] ];

		self::assertSame( [ 'cart_changed' ], $this->confirm( $quote, [ 'destination' => $cart['destination'], 'lines' => $changed ] )->body['mismatches'] );
		self::assertTrue( $this->confirm( $quote, [ 'destination' => $cart['destination'], 'lines' => $cart['lines'] ] )->body['match'] );
		self::assertProblem( 'invalid_request', $this->confirm( $quote, [ 'lines' => $cart['lines'] ] ) );
	}

	public function test_a_goods_total_that_changed_after_the_quote_is_noticed(): void {
		$cart  = [ 'destination' => self::cart()['destination'], 'lines' => self::cart()['lines'] ];
		$goods = static fn ( string $amount ): array => [ 'cart_subtotal' => [ 'amount' => $amount, 'currency' => 'XTS' ] ];
		$quote = $this->quote( $goods( '500.00' ) );
		self::assertSame( '0.00', $quote['total']['amount'] );

		self::assertSame( [ 'cart_changed' ], $this->confirm( $quote, $goods( '499.00' ) + $cart )->body['mismatches'] );
		self::assertTrue( $this->confirm( $quote, $goods( '500.00' ) + $cart )->body['match'] );
		self::assertTrue( $this->confirm( $quote, $cart )->body['match'] );
		self::assertProblem( 'invalid_request', $this->confirm( $quote, $goods( '500.00' ) ) );
		self::assertSame( [ 'amount' => '500.00', 'currency' => 'XTS' ], $this->confirm( $quote )->body['record']['snapshot']['cart_subtotal'] );

		// A quote that never had the goods total did not use it.
		$plain = $this->quote();
		self::assertTrue( $this->confirm( $plain, [ 'store_order_id' => '1002' ] + $goods( '900.00' ) + $cart )->body['match'] );
	}

	public function test_the_record_names_each_seller_and_who_books_the_charge(): void {
		$cart   = self::cart();
		$quote  = $this->quote();
		$answer = $this->confirm( $quote, [ 'destination' => $cart['destination'], 'lines' => $cart['lines'] ] );
		self::assertTrue( $answer->body['match'] );
		self::assertSame( 'Test Company', $answer->body['record']['snapshot']['lines'][0]['seller'] );
		self::assertSame( 'Test Company', $answer->body['record']['snapshot']['groups'][0]['charged_by'] );

		$sold = [ [ 'seller' => 'Somebody Else' ] + $cart['lines'][0] ];
		self::assertSame( [ 'cart_changed' ], $this->confirm( $quote, [ 'destination' => $cart['destination'], 'lines' => $sold ] )->body['mismatches'] );
	}

	public function test_another_currency_is_never_compared_as_an_amount(): void {
		self::assertSame( [ 'currency_differs' ], $this->confirm( $this->quote(), [ 'charged_total' => [ 'amount' => '10.00', 'currency' => 'USD' ] ] )->body['mismatches'] );
	}

	public function test_an_order_with_nothing_priced_never_matches(): void {
		$quote = $this->quote( [ 'destination' => [ 'country' => 'GH', 'region' => 'Far Region' ] ] );

		self::assertSame( [ 'not_fully_priced' ], $this->confirm( $quote )->body['mismatches'] );
	}

	public function test_another_shops_quote_is_unknown_to_this_shop(): void {
		$quote = $this->quote();

		self::assertProblem( 'quote_unknown', $this->confirm( $quote, [ 'channel' => 'other_shop' ], self::OTHER_KEY ) );
		self::assertProblem( 'quote_unknown', $this->confirm( [ 'quote_id' => 'none' ] + $quote ) );
	}

	public function test_the_customers_details_are_not_kept(): void {
		$answer = $this->confirm( $this->quote(), [ 'recipient' => [ 'name' => 'Ama Example', 'phone' => '0200000000', 'address_lines' => [ '1 Test Street' ] ] ] );

		self::assertSame( 200, $answer->status );
		self::assertStringNotContainsString( 'Ama Example', serialize( $this->stores ) );
		self::assertStringNotContainsString( '0200000000', serialize( $this->stores ) );
	}

	public function test_a_repeated_status_counts_once(): void {
		$record = $this->order();

		self::assertSame( 'applied', $this->event( $record, 'e1', 'packed', '09:00' )->body['result'] );
		self::assertSame( 'repeat', $this->event( $record, 'e1', 'packed', '09:00' )->body['result'] );
		self::assertCount( 1, $this->stores->events[ $record['record_id'] ] );
	}

	public function test_a_status_that_arrives_late_does_not_move_the_delivery_back(): void {
		$record = $this->order();
		$this->event( $record, 'e2', 'out_for_delivery', '08:30' );
		$late = $this->event( $record, 'e1', 'packed', '08:00' );

		self::assertSame( 202, $late->status );
		self::assertSame( [ 'result' => 'kept_in_history', 'needs_attention' => false ], $late->body );
		self::assertSame( 'out_for_delivery', $this->group_status()['status'] );
	}

	public function test_a_status_after_the_end_is_kept_and_flagged(): void {
		$record = $this->order();
		$this->event( $record, 'e1', 'delivered', '08:00' );
		self::assertFalse( $this->event( $record, 'e2', 'delivered', '08:10' )->body['needs_attention'] );

		self::assertTrue( $this->event( $record, 'e3', 'returned_to_origin', '08:20' )->body['needs_attention'] );
		self::assertSame( 'delivered', $this->group_status()['status'] );
		self::assertTrue( $this->group_status()['needs_attention'] );
	}

	/**
	 * @return iterable<string, array{array<string, mixed>}>
	 */
	public static function refused_events(): iterable {
		yield 'a delivery that is collected' => [ [ 'status' => 'collected' ] ];
		yield 'a status nobody agreed' => [ [ 'status' => 'lost' ] ];
		yield 'a group of another order' => [ [ 'group_id' => 'g_other' ] ];
		yield 'a time in the future' => [ [ 'at' => '2027-01-05T00:00:00Z' ] ];
		yield 'a time without its offset' => [ [ 'at' => '2027-01-04T08:00:00' ] ];
		yield 'a script as a link' => [ [ 'tracking_url' => 'javascript:alert(1)' ] ];
	}

	/**
	 * @param array<string, mixed> $changes
	 */
	#[DataProvider( 'refused_events' )]
	public function test_a_status_that_makes_no_sense_is_refused( array $changes ): void {
		$record = $this->order();
		$event  = $changes + [ 'event_id' => 'e1', 'group_id' => $record['snapshot']['groups'][0]['group_id'], 'status' => 'delivered', 'at' => '2027-01-04T08:00:00Z' ];

		self::assertProblem( 'invalid_request', $this->call( 'POST', '/records/' . $record['record_id'] . '/events', $event, self::BRIDGE_KEY ) );
		self::assertSame( [], $this->stores->events );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function order(): array {
		return $this->confirm( $this->quote() )->body['record'];
	}

	/**
	 * @param array<string, mixed> $record
	 */
	private function event( array $record, string $id, string $status, string $time ): Response {
		return $this->call(
			'POST',
			'/records/' . $record['record_id'] . '/events',
			[ 'event_id' => $id, 'group_id' => $record['snapshot']['groups'][0]['group_id'], 'status' => $status, 'at' => "2027-01-04T$time:00Z" ],
			self::BRIDGE_KEY
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function group_status(): array {
		return $this->call( 'GET', '/records/test_shop/1001', key: self::BRIDGE_KEY )->body['groups_status'][0];
	}
}
