<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Returns;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use CetechDeliveryEngine\Domain\Returns\ItemCondition;
use CetechDeliveryEngine\Domain\Returns\ReturnItem;
use CetechDeliveryEngine\Domain\Returns\ReturnOutcome;
use CetechDeliveryEngine\Domain\Returns\ReturnPayer;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;
use CetechDeliveryEngine\Domain\Returns\ReturnStore;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use WC_Order;

/**
 * What staff may do with a return. Every step also leaves a private note on the order, which says who
 * did it and when. No step changes the order's status or total, its payment, the stock or the shipment:
 * staff refund in WooCommerce, and the return only names that refund.
 */
final class ReturnService {

	/** The goods left the shop. Before that, staff cancel the shipment instead. */
	private const RETURNABLE = [
		ShipmentStatus::Dispatched, ShipmentStatus::InTransit, ShipmentStatus::OutForDelivery, ShipmentStatus::FailedAttempt,
		ShipmentStatus::ReturnedToStore, ShipmentStatus::Delivered, ShipmentStatus::Collected,
	];

	/** @param \Closure(): \DateTimeImmutable $clock */
	public function __construct(
		private readonly ReturnStore $returns,
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly \Closure $clock,
		private readonly ReturnChoices $choices = new ReturnChoices()
	) {
	}

	public static function may_return( Shipment $shipment ): bool {
		return in_array( $shipment->status, self::RETURNABLE, true );
	}

	/** @return array<int, array{name: string, left: int}> By order item id: what can still come back. */
	public function returnable( Shipment $shipment ): array {
		$taken = [];
		foreach ( $this->returns->for_shipment( $shipment->id ) as $return ) {
			foreach ( ReturnStatus::Cancelled === $return->status ? [] : $return->items as $item ) {
				$taken[ $item->order_item_id ] = ( $taken[ $item->order_item_id ] ?? 0 ) + $item->counted();
			}
		}
		$out = [];
		foreach ( $this->shipments->findItems( $shipment->id ) as $item ) {
			$left = $item->quantity - ( $taken[ $item->order_item_id ] ?? 0 );
			if ( $left > 0 ) {
				$out[ $item->order_item_id ] = [ 'name' => $item->product_name_snapshot, 'left' => $left ];
			}
		}

		return $out;
	}

	/**
	 * @param string          $reason     Key of a reason that is offered (ReturnChoices).
	 * @param string          $method     Key of a way back that is offered.
	 * @param array<int, int> $quantities Order item id => how many come back.
	 */
	public function record( int $shipment_id, string $reason, string $method, ReturnPayer $payer, array $quantities, string $customer_note, string $staff_note, int $user_id ): GoodsReturn {
		$shipment = $this->shipments->findById( $shipment_id ) ?? throw new ReturnRefused( ReturnRefused::NOT_FOUND );
		if ( ! self::may_return( $shipment ) ) {
			throw new ReturnRefused( ReturnRefused::NOT_SENT_YET );
		}
		if ( ! isset( $this->choices->offered( ReturnChoices::REASONS )[ $reason ], $this->choices->offered( ReturnChoices::METHODS )[ $method ] ) ) {
			throw new ReturnRefused( ReturnRefused::INCOMPLETE );
		}
		$quantities = array_filter( $quantities, static fn ( int $quantity ): bool => $quantity > 0 );
		$sent       = [];
		$items      = [];
		foreach ( $this->shipments->findItems( $shipment_id ) as $line ) {
			$sent[ $line->order_item_id ] = $line->quantity;
			if ( isset( $quantities[ $line->order_item_id ] ) ) {
				$items[] = self::item( $line, $quantities[ $line->order_item_id ] );
			}
		}
		if ( [] === $items || count( $items ) !== count( $quantities ) ) {
			throw new ReturnRefused( ReturnRefused::NO_ITEMS );
		}
		$draft = new GoodsReturn( 0, $shipment->order_id, $shipment->id, 1, ReturnStatus::Expected, $this->choices->reason_kind( $reason ), $this->choices->method_kind( $method ), $payer, null, null, self::note( $customer_note ), self::note( $staff_note ), $user_id > 0 ? $user_id : null, $this->now(), null, null, $items, $reason, $method );
		$id    = $this->returns->add( $draft, $sent ) ?? throw new ReturnRefused( ReturnRefused::TOO_MANY );
		$saved = $this->get( $id );
		/* translators: 1: return number, 2: reason */
		$this->log( $saved, sprintf( __( 'Return %1$s recorded: %2$s.', 'cetech-woocommerce-delivery-engine' ), $saved->reference(), $this->choices->reason_name( $saved ) ) );

		return $saved;
	}

	/** To on the way, cancelled, or back to waiting. Arrival and finish have their own methods, because they need more. */
	public function move( int $id, int $revision, ReturnStatus $next ): GoodsReturn {
		if ( in_array( $next, [ ReturnStatus::Received, ReturnStatus::Completed ], true ) ) {
			throw new ReturnRefused( ReturnRefused::NOT_POSSIBLE );
		}
		$return = $this->may_become( $id, $revision, $next );
		$items  = array_map( static fn ( ReturnItem $item ): ReturnItem => new ReturnItem( $item->order_item_id, $item->name, $item->quantity ), $return->items );
		$sent   = null;
		if ( ReturnStatus::Received === $return->status ) {
			// It counts in full again, and what had not arrived may be in another return by now.
			$sent = [];
			foreach ( $this->shipments->findItems( $return->shipment_id ) as $line ) {
				$sent[ $line->order_item_id ] = $line->quantity;
			}
		}

		return $this->save( $return, [ 'status' => $next, 'items' => $items, 'received_at' => null, 'closed_at' => ReturnStatus::Cancelled === $next ? $this->now() : null ], $next->label(), $sent );
	}

	/**
	 * @param array<int, int>           $quantities Order item id => how many arrived. Every item must be named; 0 means that it did not arrive.
	 * @param array<int, ItemCondition> $conditions Order item id => what staff saw. Needed for each item that arrived.
	 */
	public function arrived( int $id, int $revision, array $quantities, array $conditions ): GoodsReturn {
		$return = $this->may_become( $id, $revision, ReturnStatus::Received );
		$items  = [];
		$total  = 0;
		foreach ( $return->items as $item ) {
			$count     = $quantities[ $item->order_item_id ] ?? null;
			$condition = $conditions[ $item->order_item_id ] ?? null;
			if ( null === $count || $count < 0 || $count > $item->quantity || ( $count > 0 && null === $condition ) ) {
				throw new ReturnRefused( ReturnRefused::INCOMPLETE );
			}
			$total  += $count;
			$items[] = new ReturnItem( $item->order_item_id, $item->name, $item->quantity, $count, $count > 0 ? $condition : null );
		}
		if ( 0 === $total ) {
			throw new ReturnRefused( ReturnRefused::NO_ITEMS );
		}

		return $this->save( $return, [ 'status' => ReturnStatus::Received, 'items' => $items, 'received_at' => $this->now() ], ReturnStatus::Received->label() );
	}

	/** @param int $refund_id The WooCommerce refund, needed when money was given back and ignored otherwise. */
	public function finish( int $id, int $revision, ReturnOutcome $outcome, int $refund_id ): GoodsReturn {
		$return = $this->may_become( $id, $revision, ReturnStatus::Completed );
		if ( ReturnOutcome::Refunded !== $outcome ) {
			$refund_id = 0;
		} elseif ( ! isset( $this->refunds( $return )[ $refund_id ] ) ) {
			throw new ReturnRefused( ReturnRefused::REFUND_REQUIRED );
		}

		return $this->save( $return, [ 'status' => ReturnStatus::Completed, 'outcome' => $outcome, 'refund_id' => $refund_id > 0 ? $refund_id : null, 'closed_at' => $this->now() ], $outcome->label() );
	}

	/** Also possible after the end, so a wrong word can still be corrected. */
	public function write_notes( int $id, int $revision, ReturnPayer $payer, string $customer_note, string $staff_note ): GoodsReturn {
		$return = $this->get( $id );
		if ( $revision !== $return->revision ) {
			throw new ReturnRefused( ReturnRefused::CHANGED );
		}

		return $this->save( $return, [ 'payer' => $payer, 'customer_note' => self::note( $customer_note ), 'staff_note' => self::note( $staff_note ) ], '' );
	}

	/** @return array<int, \WC_Order_Refund> The refunds staff made for the order in WooCommerce, by id. */
	public function refunds( GoodsReturn $return ): array {
		$out = [];
		foreach ( self::order( $return )?->get_refunds() ?? [] as $refund ) {
			if ( $refund instanceof \WC_Order_Refund ) {
				$out[ (int) $refund->get_id() ] = $refund;
			}
		}

		return $out;
	}

	/** When the customer got the goods (UTC), or null while they have not. */
	public function customer_received_at( Shipment $shipment ): ?\DateTimeImmutable {
		$last = $shipment->delivered_at;
		if ( null === $last && in_array( $shipment->status, [ ShipmentStatus::Delivered, ShipmentStatus::Collected ], true ) ) {
			foreach ( $this->shipments->findEvents( $shipment->id ) as $event ) {
				$last = $event->to_status === $shipment->status ? $event->event_at : $last;
			}
		}

		return null === $last || '' === $last ? null : new \DateTimeImmutable( $last, new \DateTimeZone( 'UTC' ) );
	}

	public static function order( GoodsReturn $return ): ?WC_Order {
		$order = wc_get_order( $return->order_id );

		return $order instanceof WC_Order ? $order : null;
	}

	private function get( int $id ): GoodsReturn {
		return $this->returns->find( $id ) ?? throw new ReturnRefused( ReturnRefused::NOT_FOUND );
	}

	private function may_become( int $id, int $revision, ReturnStatus $next ): GoodsReturn {
		$return = $this->get( $id );
		if ( $revision !== $return->revision ) {
			throw new ReturnRefused( ReturnRefused::CHANGED );
		}

		return $return->status->may_become( $next ) ? $return : throw new ReturnRefused( ReturnRefused::NOT_POSSIBLE );
	}

	/**
	 * @param array<string, mixed> $changes Property => new value.
	 * @param array<int, int>|null $sent    See ReturnStore::save().
	 */
	private function save( GoodsReturn $return, array $changes, string $step, ?array $sent = null ): GoodsReturn {
		if ( ! $this->returns->save( new GoodsReturn( ...array_merge( get_object_vars( $return ), $changes ) ), $sent ) ) {
			throw new ReturnRefused( $return->revision === $this->get( $return->id )->revision ? ReturnRefused::TOO_MANY : ReturnRefused::CHANGED );
		}
		if ( '' !== $step ) {
			/* translators: 1: return number, 2: what happened */
			$this->log( $return, sprintf( __( 'Return %1$s: %2$s.', 'cetech-woocommerce-delivery-engine' ), $return->reference(), $step ) );
		}

		return $this->get( $return->id );
	}

	/** Holds no words of staff or customer, because WooCommerce keeps order notes after an erase request. */
	private function log( GoodsReturn $return, string $text ): void {
		self::order( $return )?->add_order_note( $text, 0, true );
	}

	private static function item( ShipmentItem $line, int $quantity ): ReturnItem {
		if ( $quantity > $line->quantity ) {
			throw new ReturnRefused( ReturnRefused::TOO_MANY );
		}

		return new ReturnItem( $line->order_item_id, $line->product_name_snapshot, $quantity );
	}

	private static function note( string $text ): string {
		return mb_substr( trim( $text ), 0, GoodsReturn::NOTE_MAX );
	}

	private function now(): string {
		return ( $this->clock )()->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
