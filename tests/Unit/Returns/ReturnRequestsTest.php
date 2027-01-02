<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Returns;

use CetechDeliveryEngine\Application\Returns\ReturnChoices;
use CetechDeliveryEngine\Application\Returns\ReturnPolicy;
use CetechDeliveryEngine\Application\Returns\ReturnRefused;
use CetechDeliveryEngine\Application\Returns\ReturnRequests;
use CetechDeliveryEngine\Application\Returns\ReturnRequestWords;
use CetechDeliveryEngine\Application\Returns\ReturnService;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Returns\ReturnPayer;
use CetechDeliveryEngine\Domain\Returns\ReturnReason;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use WC_Order;

/** A customer asks for a return: when they may, and what staff can answer. */
final class ReturnRequestsTest extends ReturnTestCase {

	private ReturnRequests $requests;

	protected function setUp(): void {
		parent::setUp();
		$this->requests = new ReturnRequests( $this->service, $this->returns, $this->shipments, $this->policies, fn (): \DateTimeImmutable => $this->now );
	}

	/** @param array<string, mixed> $order */
	private function delivered( ReturnPolicy $policy = new ReturnPolicy( 7, true, ReturnPolicy::PAYER_BY_FAULT ), ShipmentStatus $status = ShipmentStatus::Delivered, array $order = [] ): Shipment {
		$this->policies->save( $policy, 1, 9 );

		return $this->shipment( $status, $order + [ 'date_created' => new \DateTimeImmutable( '2026-12-18' ) ] );
	}

	private function order(): WC_Order {
		return $GLOBALS['cetech_de_test_wc_orders'][7];
	}

	public function test_only_received_goods_within_the_days_of_the_policy(): void {
		$shipment = $this->delivered();
		self::assertSame( [ $shipment->id => [ self::DRILL => 2, self::LADDER => 1 ] ], array_map( static fn ( array $lines ): array => array_map( static fn ( array $line ): int => $line['left'], $lines ), $this->requests->open( $this->order() ) ) );
		$this->now = new \DateTimeImmutable( '2026-12-27 23:00:00', new \DateTimeZone( 'UTC' ) );
		self::assertNotSame( [], $this->requests->open( $this->order() ), 'The last day counts.' );
		$this->now = new \DateTimeImmutable( '2026-12-28 00:00:01', new \DateTimeZone( 'UTC' ) );
		self::assertSame( [], $this->requests->open( $this->order() ) );
		$this->assert_refused( ReturnRefused::NOT_POSSIBLE, fn () => $this->requests->ask( $this->order(), $shipment->id, 'faulty', [ self::DRILL => 1 ], '' ) );
	}

	/** @dataProvider closed */
	public function test_otherwise_the_customer_contacts_the_shop( ReturnPolicy $policy, ShipmentStatus $status, string $order_status ): void {
		$this->delivered( $policy, $status, [ 'status' => $order_status ] );
		self::assertSame( [], $this->requests->open( $this->order() ) );
	}

	/** @return iterable<string, array{ReturnPolicy, ShipmentStatus, string}> */
	public static function closed(): iterable {
		yield 'no policy' => [ new ReturnPolicy(), ShipmentStatus::Delivered, 'completed' ];
		yield 'on its way' => [ new ReturnPolicy( 7 ), ShipmentStatus::OutForDelivery, 'processing' ];
		yield 'refunded' => [ new ReturnPolicy( 7 ), ShipmentStatus::Delivered, 'refunded' ];
	}

	public function test_a_request_waits_and_staff_accept_it(): void {
		$shipment = $this->delivered();
		$return   = $this->requests->ask( $this->order(), $shipment->id, 'faulty', [ self::DRILL => 1 ], ' No sound ' );
		self::assertSame( [ ReturnStatus::Requested, ReturnReason::Faulty, ReturnPayer::Shop, '' ], [ $return->status, $return->reason, $return->payer, ( new ReturnChoices() )->method_name( $return ) ] );
		self::assertTrue( $return->is_from_customer() );
		self::assertSame( 'No sound', ReturnRequestWords::read( $this->order(), $return->id ) );
		self::assertSame( [], $this->requests->open( $this->order() ), 'One question at a time.' );
		$this->assert_refused( ReturnRefused::TOO_MANY, fn () => $this->service->ask( $this->order(), $shipment->id, 'faulty', ReturnPayer::Shop, [ self::DRILL => 1 ], '' ) );
		$this->assert_refused( ReturnRefused::NOT_POSSIBLE, fn () => $this->service->move( $return->id, 1, ReturnStatus::Expected ) );
		$this->assert_refused( ReturnRefused::INCOMPLETE, fn () => $this->service->accept( $return->id, 1, 'none', ReturnPayer::Shop, '', '' ) );

		$accepted = $this->service->accept( $return->id, 1, 'shop_collects', ReturnPayer::Shop, 'Monday', '' );
		self::assertSame( [ ReturnStatus::Expected, 'shop_collects', 'Monday' ], [ $accepted->status, $accepted->method_key, $accepted->customer_note ] );
		$this->assert_refused( ReturnRefused::NOT_POSSIBLE, fn () => $this->service->refuse( $return->id, 2, 'No', '' ) );
		self::assertSame( [ self::DRILL => 1, self::LADDER => 1 ], array_map( static fn ( array $line ): int => $line['left'], $this->requests->open( $this->order() )[ $shipment->id ] ) );
	}

	public function test_a_refused_request_frees_the_goods_and_five_are_enough(): void {
		$shipment = $this->delivered();
		for ( $try = 1; $try <= ReturnRequests::MAX_PER_ORDER; $try++ ) {
			$return = $this->requests->ask( $this->order(), $shipment->id, 'other', [ self::DRILL => 2 ], '' );
			$this->assert_refused( ReturnRefused::NEEDS_MESSAGE, fn () => $this->service->refuse( $return->id, 1, ' ', '' ) );
			self::assertTrue( $this->service->refuse( $return->id, 1, 'Used', '' )->was_refused() );
		}
		self::assertSame( [], $this->requests->open( $this->order() ) );
	}

	public function test_never_more_than_is_left_and_only_reasons_for_customers(): void {
		$shipment = $this->delivered( new ReturnPolicy( 7, false ) );
		$this->assert_refused( ReturnRefused::TOO_MANY, fn () => $this->requests->ask( $this->order(), $shipment->id, 'faulty', [ self::DRILL => 3 ], '' ) );
		$this->assert_refused( ReturnRefused::TOO_MANY, fn () => $this->requests->ask( $this->order(), $shipment->id, 'faulty', [ 999 => 1 ], '' ) );
		$this->assert_refused( ReturnRefused::NO_ITEMS, fn () => $this->requests->ask( $this->order(), $shipment->id, 'faulty', [], '' ) );
		foreach ( [ 'changed_mind', 'delivery_failed', 'fee_refused', 'nonsense' ] as $reason ) {
			$this->assert_refused( ReturnRefused::INCOMPLETE, fn () => $this->requests->ask( $this->order(), $shipment->id, $reason, [ self::DRILL => 1 ], '' ) );
		}
		self::assertSame( [ 'wrong_item', 'damaged', 'faulty', 'other' ], array_keys( $this->requests->reasons( $this->order() ) ) );
	}

	public function test_a_reason_of_the_shop_is_for_customers_only_with_words_for_them(): void {
		$choices = new ReturnChoices();
		$rows    = static fn ( string $words ): array => [
			ReturnChoices::REASONS => [ [ 'key' => '', 'kind' => 'faulty', 'words' => 'Recall 12', 'customer_words' => $words, 'offered' => true ] ],
			ReturnChoices::METHODS => [],
		];
		self::assertSame( '', $choices->save( $rows( '' ) ) );
		self::assertCount( 5, $choices->for_customers( true ) );
		$own = array_values( array_filter( $choices->reasons(), static fn ( $choice ): bool => $choice->is_own() ) )[0]->key;
		$all = $rows( 'You asked me to bring it back' );
		$all[ ReturnChoices::REASONS ][0]['key'] = $own;
		self::assertSame( '', $choices->save( $all ) );
		self::assertSame( 'You asked me to bring it back', $choices->for_customers( true )[ $own ] );
	}

	public function test_a_failing_email_never_stops_a_step(): void {
		$shipment = $this->delivered();
		add_action( ReturnService::STEP_ACTION, static function (): void { throw new \Error( 'mail' ); } );
		self::assertSame( ReturnStatus::Requested, $this->requests->ask( $this->order(), $shipment->id, 'faulty', [ self::DRILL => 1 ], '' )->status );
	}

	public function test_the_words_of_the_customer_go_when_their_details_are_erased(): void {
		$this->requests->ask( $this->order_with_goods(), $this->shipments->findByOrderId( 7 )[0]->id, 'faulty', [ self::DRILL => 1 ], 'Call my sister' );
		( new \CetechDeliveryEngine\Application\Privacy\DeliveryDetailsEraser( $this->createStub( \CetechDeliveryEngine\Application\Privacy\DeliveryRecordStore::class ), new \CetechDeliveryEngine\Application\Privacy\DeliveryDetailsRetention(), new \CetechDeliveryEngine\Support\Logger(), fn (): WC_Order => $this->order() ) )->erase( $this->order() );
		self::assertSame( '', ReturnRequestWords::read( $this->order(), 1 ) );
	}

	private function order_with_goods(): WC_Order {
		$this->delivered();

		return $this->order();
	}
}
