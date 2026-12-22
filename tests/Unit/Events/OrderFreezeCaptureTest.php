<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Events;

use CetechDeliveryEngine\Application\Events\OrderFreezeCapture;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Support\Logger;
use CetechDeliveryEngine\Tests\Support\Events\InMemoryEventLog;
use CetechDeliveryEngine\Tests\Support\Rest\RestOrderFixtures;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;

final class OrderFreezeCaptureTest extends RestTestCase {

	private InMemoryEventLog $outbox;

	/** @var \Closure(int): mixed */
	private \Closure $load;

	protected function setUp(): void {
		parent::setUp();
		$this->outbox = new InMemoryEventLog();
		$this->load   = static fn ( int $id ): mixed => RestOrderFixtures::order( true, $id );
	}

	private function capture(): OrderFreezeCapture {
		return new OrderFreezeCapture( $this->outbox, new OrderDeliverySnapshotReader(), new Logger(), fn ( int $id ): mixed => ( $this->load )( $id ) );
	}

	public function test_checkout_only_remembers_and_the_event_follows_at_the_end(): void {
		$capture = $this->capture();
		$order   = RestOrderFixtures::order( true, 88 );
		$capture->remember( $order );
		$capture->remember( $order );
		self::assertSame( [], $this->outbox->events );

		$capture->flush();
		$capture->flush();
		self::assertSame( [ 'order_frozen:88' ], array_keys( $this->outbox->events ) );
		$event = $this->outbox->events['order_frozen:88'];
		self::assertSame( 'order.delivery_frozen', $event->type->value );
		self::assertSame( [ 'order_id' => 88, 'order_number' => '88', 'delivery_groups' => 3 ], $event->data, 'Nothing about payment, prices, addresses or status.' );
	}

	public function test_an_order_without_delivery_terms_has_no_event(): void {
		$this->load = static fn ( int $id ): mixed => new \WC_Order( [ 'id' => $id ] );
		$capture    = $this->capture();
		$capture->remember( new \WC_Order( [ 'id' => 5 ] ) );
		$capture->remember( new \WC_Order( [ 'id' => 0 ] ) );
		$capture->remember( 'not an order' );
		$capture->flush();

		self::assertSame( [], $this->outbox->events );
	}

	public function test_a_failure_never_leaves_the_capture(): void {
		$capture                   = $this->capture();
		$this->outbox->fail_writes = true;
		$capture->remember( RestOrderFixtures::order( true, 88 ) );
		$capture->flush();

		$this->load = static fn (): mixed => throw new \Error( 'broken order' );
		$capture->remember( RestOrderFixtures::order( true, 89 ) );
		$capture->flush();

		$this->load = static fn (): mixed => false;
		$capture->remember( RestOrderFixtures::order( true, 90 ) );
		$capture->flush();
		self::assertSame( [], $this->outbox->events );
	}
}
