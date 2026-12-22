<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Events;

use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Domain\Events\DomainEvent;
use CetechDeliveryEngine\Domain\Events\DomainEventType;
use CetechDeliveryEngine\Support\Logger;

/**
 * Records `order.delivery_frozen` once an order holds a readable delivery snapshot.
 *
 * During checkout it only remembers the order id. The order is read back and the event recorded at
 * the end of the request, so nothing here can fail or delay a checkout. The event says that the
 * delivery terms are fixed on the order; it says nothing about payment.
 */
final class OrderFreezeCapture {

	public const SOURCE = 'order_frozen';

	/** @var array<int, true> */
	private array $order_ids = [];

	/** @var \Closure(int): mixed */
	private \Closure $load_order;

	public function __construct(
		private readonly EventOutbox $outbox,
		private readonly OrderDeliverySnapshotReader $snapshots,
		private readonly Logger $logger,
		?callable $load_order = null
	) {
		$this->load_order = null === $load_order ? static fn ( int $id ): mixed => wc_get_order( $id ) : \Closure::fromCallable( $load_order );
	}

	public function register(): void {
		// After OrderDeliverySnapshotPersister, which writes the snapshot at priority 10.
		add_action( 'woocommerce_checkout_order_created', [ $this, 'remember' ], 100, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'remember' ], 100, 1 );
		add_action( 'shutdown', [ $this, 'flush' ], 100, 0 );
	}

	public function remember( mixed $order ): void {
		if ( $order instanceof \WC_Order && $order->get_id() > 0 ) {
			$this->order_ids[ $order->get_id() ] = true;
		}
	}

	public function flush(): void {
		$ids             = array_keys( $this->order_ids );
		$this->order_ids = [];
		foreach ( $ids as $id ) {
			try {
				$order    = ( $this->load_order )( $id );
				$snapshot = $order instanceof \WC_Order ? $this->snapshots->read_package( $order )->snapshot : null;
				if ( null !== $snapshot ) {
					$this->outbox->record(
						new DomainEvent(
							DomainEventType::OrderDeliveryFrozen,
							EventCollector::source_key( self::SOURCE, $id ),
							'order:' . $id,
							1,
							gmdate( 'Y-m-d H:i:s' ),
							[
								'order_id'        => $id,
								'order_number'    => (string) $order->get_order_number(),
								'delivery_groups' => count( $snapshot->groups ),
							]
						)
					);
				}
			} catch ( \Throwable $error ) {
				$this->logger->error( 'An order delivery event could not be recorded.', [ 'order_id' => $id, 'error' => get_class( $error ) ] );
			}
		}
	}
}
