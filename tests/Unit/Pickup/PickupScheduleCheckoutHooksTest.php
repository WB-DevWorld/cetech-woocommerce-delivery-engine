<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Pickup;

use CetechDeliveryEngine\Application\Checkout\CheckoutRefusalAlerts;
use CetechDeliveryEngine\Application\Pickup\OrderCollectionDays;
use CetechDeliveryEngine\Domain\Pickup\PickupSchedule;
use CetechDeliveryEngine\Integrations\Pickup\PickupScheduleCheckoutHooks;
use CetechDeliveryEngine\Support\Logger;

/** Collection days through an order's life, on the hooks WooCommerce fires. */
final class PickupScheduleCheckoutHooksTest extends PickupScheduleTestCase {

	/** @var list<int> */
	private array $remembered = [];

	protected function setUp(): void {
		parent::setUp();
		$hooks = new PickupScheduleCheckoutHooks( $this->service, $this->texts, new Logger(), function ( int $order_id ): void {
			$this->remembered[] = $order_id;
		} );
		$hooks->register_checkout();
		$hooks->register_order_life();
	}

	private function place( PickupTestOrder $order ): ?string {
		try {
			do_action( 'woocommerce_checkout_order_processed', $order->get_id(), [], $order );
		} catch ( \Exception $refused ) {
			return $refused->getMessage();
		}

		return null;
	}

	private function move_to( PickupTestOrder $order, string $to ): void {
		$from = $order->get_status();
		$order->set_status( $to );
		do_action( 'woocommerce_order_status_changed', $order->get_id(), $from, $to, $order );
	}

	private static function day( PickupTestOrder $order ): ?string {
		return ( OrderCollectionDays::read( $order )[4] ?? null )?->date;
	}

	public function test_classic_checkout_holds_the_day_before_payment_and_refuses_when_full(): void {
		$first  = self::order( 1, [ 4 => 'Main showroom' ] );
		$second = self::order( 2, [ 4 => 'Main showroom' ] );
		$third  = self::order( 3, [ 4 => 'Main showroom' ] );

		self::assertNull( $this->place( $first ) );
		self::assertNull( $this->place( $second ) );
		self::assertSame( [ '2026-12-01', '2026-12-02' ], [ self::day( $first ), self::day( $second ) ] );
		self::assertSame( 'Every collection day at Main showroom is taken at the moment. Your order has not been placed. Choose another option in your cart.', $this->place( $third ) );
		self::assertFalse( OrderCollectionDays::has( $third ) );
		self::assertSame( 0, ( new CheckoutRefusalAlerts() )->count(), 'A full day is not a fault.' );
	}

	public function test_block_checkout_is_refused_the_same_way(): void {
		$this->fill();
		$this->expectExceptionMessage( 'Every collection day at Main showroom is taken' );

		do_action( 'woocommerce_store_api_checkout_order_processed', self::order( 3, [ 4 => 'Main showroom' ] ) );
	}

	public function test_a_day_taken_while_the_customer_was_deciding_must_be_accepted_again(): void {
		$this->texts->planned_for( 4 );
		self::assertSame( [ 4 => '2026-12-01' ], $this->shown );
		$this->new_service()->secure( 901, [ 4 ], [], new \DateTimeImmutable( '+1 hour' ) );
		$order = self::order( 1, [ 4 => 'Main showroom' ] );

		self::assertStringContainsString( 'has just been taken', (string) $this->place( $order ) );
		self::assertFalse( OrderCollectionDays::has( $order ) );
		self::assertNull( $this->place( $order ), 'Placing it again accepts the day it named.' );
		self::assertSame( '2026-12-02', self::day( $order ) );
	}

	public function test_a_changed_cart_after_a_refused_payment_keeps_the_day(): void {
		$first = self::order( 1, [ 4 => 'Main showroom' ] );
		$this->place( $first );
		$this->own_orders = $this->remembered;
		$this->texts->planned_for( 4 );
		$second = self::order( 2, [ 4 => 'Main showroom' ] );

		self::assertNull( $this->place( $second ) );
		self::assertSame( [ null, '2026-12-01' ], [ self::day( $first ), self::day( $second ) ], 'The earlier order no longer promises a day.' );
		self::assertStringContainsString( 'The customer placed a new order, 2, before paying this one.', $first->notes[0] );
		self::assertSame( [ [], [ 1, 2 ] ], [ $second->notes, $this->remembered ] );

		$this->move_to( $first, 'processing' );
		self::assertSame( [ '2026-12-02', '2026-12-01' ], [ self::day( $first ), self::day( $second ) ], 'Paid after all: the next day with room.' );
		self::assertStringContainsString( 'Please tell the customer.', $first->notes[1] );
	}

	public function test_a_refused_classic_order_makes_woocommerce_redraw_the_checkout(): void {
		$session = new class() {
			/** @var array<string, mixed> */
			public array $data = [];

			public function set( string $key, mixed $value ): void {
				$this->data[ $key ] = $value;
			}
		};
		$GLOBALS['cetech_de_test_wc'] = (object) [ 'session' => $session ];

		self::assertNull( $this->place( self::order( 1, [ 4 => 'Main showroom' ] ) ) );
		self::assertSame( [], $session->data, 'An accepted order needs no redraw.' );
		$this->new_service()->secure( 902, [ 4 ], [], new \DateTimeImmutable( '+1 hour' ) );
		self::assertNotNull( $this->place( self::order( 3, [ 4 => 'Main showroom' ] ) ) );
		self::assertSame( [ 'refresh_totals' => true ], $session->data );
	}

	public function test_orders_without_a_scheduled_location_are_left_alone(): void {
		$delivery = self::order( 1, [ 0 => '' ] );
		$pickup   = self::order( 2, [ 9 => 'Corner shop' ] );

		self::assertNull( $this->place( $delivery ) );
		self::assertNull( $this->place( $pickup ) );
		self::assertSame( [ false, false ], [ OrderCollectionDays::has( $delivery ), OrderCollectionDays::has( $pickup ) ] );
		self::assertSame( [], $this->store->reservations );
	}

	public function test_an_unreadable_database_refuses_the_order_without_details(): void {
		$this->store->broken = true;

		self::assertSame( 'We could not confirm your collection day. Your order has not been placed. Please try again.', $this->place( self::order( 1, [ 4 => 'Main showroom' ] ) ) );
		self::assertSame( [ CheckoutRefusalAlerts::PICKUP_DAY_FAILED ], array_keys( ( new CheckoutRefusalAlerts() )->all() ), 'Staff see the fault in Needs Attention.' );
	}

	public function test_paid_and_cash_orders_keep_the_day_and_a_waiting_order_does_not_yet(): void {
		foreach ( [ 'processing', 'on-hold', 'completed' ] as $offset => $status ) {
			$this->store->reservations = [];
			$order                     = self::order( 10 + $offset, [ 4 => 'Main showroom' ] );
			$this->place( $order );
			$this->move_to( $order, 'pending' );
			self::assertNotNull( $this->store->reservations( $order->get_id() )[4]->held_until );
			$this->move_to( $order, $status );
			self::assertNull( $this->store->reservations( $order->get_id() )[4]->held_until, $status );
			self::assertSame( [], $order->notes );
		}
	}

	/** @dataProvider ending_statuses */
	public function test_an_order_that_ends_gives_its_day_back_and_stops_showing_it( string $status ): void {
		$order = self::order( 1, [ 4 => 'Main showroom' ] );
		$this->place( $order );
		$this->move_to( $order, 'processing' );
		$this->move_to( $order, $status );

		self::assertNull( self::day( $order ) );
		self::assertArrayHasKey( 4, OrderCollectionDays::read( $order, true ), 'It stays on record.' );
		self::assertNull( $this->place( self::order( 2, [ 4 => 'Main showroom' ] ) ) );
		self::assertSame( '2026-12-01', $this->store->reservations( 2 )[4]->date );
	}

	/** @return array<string, array{string}> */
	public static function ending_statuses(): array {
		return [ 'cancelled' => [ 'cancelled' ], 'refunded' => [ 'refunded' ], 'failed' => [ 'failed' ] ];
	}

	public function test_a_deleted_order_gives_its_day_back_and_a_restored_one_takes_a_free_day(): void {
		$order = self::order( 1, [ 4 => 'Main showroom' ] );
		$this->place( $order );
		$this->move_to( $order, 'processing' );
		do_action( 'woocommerce_trash_order', 1 );
		self::assertFalse( $this->store->reservations( 1 )[4]->held );
		$this->place( self::order( 2, [ 4 => 'Main showroom' ] ) );
		do_action( 'woocommerce_untrash_order', 1, 'processing' );

		self::assertSame( '2026-12-02', self::day( $order ) );
		self::assertStringContainsString( 'Please tell the customer.', $order->notes[0] );
	}

	public function test_a_late_payment_without_room_is_kept_and_staff_are_told(): void {
		$order = self::order( 1, [ 4 => 'Main showroom' ] );
		$this->place( $order );
		$this->now = new \DateTimeImmutable( '+2 hours', new \DateTimeZone( 'UTC' ) );
		$this->store->save( new PickupSchedule( 4, closures: [ [ 'from' => '2026-01-01', 'to' => '2099-12-31', 'note' => '' ] ] ) );
		$this->move_to( $order, 'processing' );

		self::assertSame( '2026-12-01', self::day( $order ) );
		self::assertStringContainsString( 'over the daily limit or closed', $order->notes[0] );
	}

	public function test_paying_an_older_order_keeps_the_day_or_sends_the_customer_back(): void {
		$order = self::order( 1, [ 4 => 'Main showroom' ] );
		$this->place( $order );
		do_action( 'woocommerce_before_pay_action', $order );
		self::assertSame( [], $GLOBALS['cetech_de_test_notices'] );

		$this->move_to( $order, 'failed' );
		$this->new_service()->secure( 901, [ 4 ], [], new \DateTimeImmutable( '+1 hour' ) );
		try {
			do_action( 'woocommerce_before_pay_action', $order );
			self::fail( 'The customer should have been sent back to the pay page.' );
		} catch ( \RuntimeException $redirect ) {
			self::assertSame( 'cetech_de_test_redirect', $redirect->getMessage() );
		}
		self::assertStringContainsString( 'You have not been charged.', $GLOBALS['cetech_de_test_notices'][0]['message'] );
		self::assertSame( [ $order->get_checkout_payment_url() ], $GLOBALS['cetech_de_test_redirects'] );

		do_action( 'woocommerce_before_pay_action', $order );
		self::assertSame( '2026-12-02', self::day( $order ), 'The second attempt goes on to payment.' );
	}

	public function test_the_hold_lasts_as_long_as_woocommerce_holds_stock(): void {
		foreach ( [ '15' => 15, '' => 60, '0' => 60 ] as $setting => $minutes ) {
			$GLOBALS['cetech_de_test_options']['woocommerce_hold_stock_minutes'] = (string) $setting;
			$this->store->reservations = [];
			$this->place( self::order( 1, [ 4 => 'Main showroom' ] ) );
			$left = $this->store->reservations( 1 )[4]->held_until->getTimestamp() - time();
			self::assertEqualsWithDelta( $minutes * 60, $left, 5 );
		}
	}
}
