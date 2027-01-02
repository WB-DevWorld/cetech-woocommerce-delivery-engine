<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Privacy;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeArrangementStore;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot;
use CetechDeliveryEngine\Application\Order\QuoteNativeOrderFacts;
use CetechDeliveryEngine\Application\Returns\ReturnRequestWords;
use CetechDeliveryEngine\Application\WhatsApp\OrderConfirmationNote;
use CetechDeliveryEngine\Application\WhatsApp\WhatsAppConsent;
use CetechDeliveryEngine\Support\Logger;

/**
 * Removes the customer details this plugin keeps about an order: its own copy of the address and
 * contact, tracking details and notes. What was delivered, when, and at what price stays, as in the
 * order. The order's own address belongs to WooCommerce and is not touched here.
 */
final class DeliveryDetailsEraser {

	/** Order field that says when the details were removed (UTC). */
	public const ERASED_META = '_cetech_de_delivery_details_erased';

	private const BATCH = 50;

	/** One daily run stops here; the next one goes on. */
	private const SECONDS_PER_RUN = 20;

	/** @var \Closure(int): mixed */
	private \Closure $load_order;

	/** @var \Closure(): int */
	private \Closure $clock;

	/**
	 * @param (callable(int): mixed)|null $load_order Production uses wc_get_order().
	 * @param (callable(): int)|null      $clock      Production uses time().
	 */
	public function __construct(
		private readonly DeliveryRecordStore $records,
		private readonly DeliveryDetailsRetention $retention,
		private readonly Logger $logger,
		?callable $load_order = null,
		?callable $clock = null
	) {
		$this->load_order = \Closure::fromCallable( $load_order ?? static fn ( int $id ): mixed => wc_get_order( $id ) );
		$this->clock      = \Closure::fromCallable( $clock ?? time( ... ) );
	}

	/** Safe to repeat. Throws when something could not be removed, so nobody is told that it was. */
	public function erase( \WC_Order $order ): void {
		$this->records->erase_order( $order->get_id() );

		foreach ( $order->get_items() as $item ) {
			$raw = $item->get_meta( OrderDeliverySnapshot::META_LINE_SNAPSHOT, true );
			if ( '' === $raw || null === $raw ) {
				continue;
			}
			$clean = is_string( $raw ) ? DeliverySnapshotScrubber::scrub( $raw ) : null;
			if ( null === $clean ) {
				$item->delete_meta_data( OrderDeliverySnapshot::META_LINE_SNAPSHOT );
			} else {
				$item->update_meta_data( OrderDeliverySnapshot::META_LINE_SNAPSHOT, $clean );
			}
			$item->save_meta_data();
		}

		FeeArrangementStore::erase_customer_details( $order );
		OrderConfirmationNote::erase( $order );
		ReturnRequestWords::erase( $order );
		$order->delete_meta_data( QuoteNativeOrderFacts::META_DRAFT );
		$order->delete_meta_data( WhatsAppConsent::META_KEY );
		$order->update_meta_data( self::ERASED_META, gmdate( 'Y-m-d\TH:i:s\Z', ( $this->clock )() ) );
		$order->save_meta_data();
	}

	/** Before an order is deleted for good, so its details are gone even if DeletedOrderHooks can't remove the rows afterwards. */
	public function forget_deleted_order( int $order_id ): void {
		if ( $order_id < 1 ) {
			return;
		}
		try {
			$this->records->erase_order( $order_id );
		} catch ( \Throwable $error ) {
			$this->logger->error( 'Delivery details of a deleted order could not be removed.', [ 'order_id' => $order_id, 'error' => get_class( $error ) ] );
		}
	}

	/** @return int Orders whose details were removed because their keep time is over. */
	public function erase_expired(): int {
		$started = ( $this->clock )();
		$cutoff  = $this->retention->cutoff( new \DateTimeImmutable( '@' . $started ) );
		if ( null === $cutoff ) {
			return 0;
		}

		$erased = 0;
		$last   = 0;
		do {
			$ids = $this->records->finished_orders( $cutoff->format( 'Y-m-d H:i:s' ), $last, self::BATCH );
			foreach ( $ids as $id ) {
				$last = $id;
				try {
					$order = ( $this->load_order )( $id );
					if ( $order instanceof \WC_Order ) {
						$this->erase( $order );
						++$erased;
					}
				} catch ( \Throwable $error ) {
					$this->logger->error( 'Delivery details could not be removed after their keep time.', [ 'order_id' => $id, 'error' => get_class( $error ) ] );
				}
				if ( ( $this->clock )() - $started >= self::SECONDS_PER_RUN ) {
					break 2;
				}
			}
		} while ( count( $ids ) >= self::BATCH );

		if ( $erased > 0 ) {
			$this->logger->info( 'Delivery details removed after their keep time.', [ 'orders' => $erased ] );
		}

		return $erased;
	}
}
