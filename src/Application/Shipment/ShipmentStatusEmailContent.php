<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeArrangementStore;
use CetechDeliveryEngine\Application\DeliveryStatus\DeliveryStatusLinks;
use CetechDeliveryEngine\Application\Order\CustomerOrderDeliveryLineSummary;
use CetechDeliveryEngine\Application\Order\CustomerOrderDeliverySummaryBuilder;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use WC_Order;
use WC_Order_Item_Product;

/**
 * The facts a status email may show, read from the saved order and shipment record.
 *
 * Never returns the internal reason, the staff member, or a detail that was not recorded.
 */
final class ShipmentStatusEmailContent {

	public function __construct(
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly CustomerOrderDeliverySummaryBuilder $summaries,
		private readonly CashOnDeliveryGateways $cash_on_delivery,
		private readonly ContactNumber $contact = new ContactNumber(),
		private readonly DeliveryStatusLinks $links = new DeliveryStatusLinks()
	) {
	}

	/** The customer's link to the delivery status page, or empty while that page is off. */
	public function status_link( WC_Order $order ): string {
		return $this->links->url_for( $order );
	}

	/** The store's phone number, or empty. */
	public function contact_number(): string {
		return $this->contact->get();
	}

	/**
	 * The shipment, only while it still has the status the email is about.
	 */
	public function shipment_in_status( int $shipment_id, ShipmentStatus $status ): ?Shipment {
		$shipment = $shipment_id > 0 ? $this->shipments->findById( $shipment_id ) : null;

		return $shipment instanceof Shipment && $status === $shipment->status ? $shipment : null;
	}

	/**
	 * @return list<array{key: string, value: string}>
	 */
	public function rows( WC_Order $order, Shipment $shipment ): array {
		$items = $this->shipments->findItems( $shipment->id );
		$rows  = [
			[ __( 'Items', 'cetech-woocommerce-delivery-engine' ), $this->items_text( $items ) ],
			...match ( $shipment->status ) {
				ShipmentStatus::Dispatched => [
					[ StationDeliveryOptions::serves( $shipment ) ? __( 'Estimated arrival at the station', 'cetech-woocommerce-delivery-engine' ) : __( 'Estimated delivery', 'cetech-woocommerce-delivery-engine' ), $this->current_estimate( $shipment ) ],
					[ __( 'Carrier', 'cetech-woocommerce-delivery-engine' ), (string) $shipment->tracking_carrier_display ],
					[ __( 'Tracking number', 'cetech-woocommerce-delivery-engine' ), (string) $shipment->tracking_number ],
				],
				ShipmentStatus::OutForDelivery => [
					[ __( 'Amount to pay on delivery', 'cetech-woocommerce-delivery-engine' ), $this->amount_to_pay( $order, $items ) ],
				],
				ShipmentStatus::FailedAttempt => [
					[ __( 'Note from us', 'cetech-woocommerce-delivery-engine' ), (string) $shipment->public_note ],
				],
				ShipmentStatus::Delayed => [
					[ __( 'Original estimate', 'cetech-woocommerce-delivery-engine' ), (string) $shipment->eta_original ],
					[ __( 'Current estimate', 'cetech-woocommerce-delivery-engine' ), $this->changed_estimate( $shipment ) ],
					[ __( 'Note from us', 'cetech-woocommerce-delivery-engine' ), (string) $shipment->public_note ],
				],
				ShipmentStatus::ReadyForCollection => $this->collection_rows( $order, $shipment, $items ),
				default => [],
			},
		];

		$filled = [];

		foreach ( $rows as [ $key, $value ] ) {
			$value = trim( $value );

			if ( '' !== $value ) {
				$filled[] = [
					'key'   => $key,
					'value' => $value,
				];
			}
		}

		return $filled;
	}

	/**
	 * @param list<ShipmentItem> $items
	 */
	private function items_text( array $items ): string {
		return implode(
			', ',
			array_map(
				static fn ( ShipmentItem $item ): string => $item->quantity > 1
					? $item->product_name_snapshot . ' × ' . $item->quantity
					: $item->product_name_snapshot,
				$items
			)
		);
	}

	private function current_estimate( Shipment $shipment ): string {
		$current = trim( (string) $shipment->eta_current );

		return '' !== $current ? $current : (string) $shipment->eta_original;
	}

	private function changed_estimate( Shipment $shipment ): string {
		$current = trim( (string) $shipment->eta_current );

		return '' !== $current && $current !== trim( (string) $shipment->eta_original )
			? $current
			: __( 'We don’t have a new date yet.', 'cetech-woocommerce-delivery-engine' );
	}

	/**
	 * @param list<ShipmentItem> $items
	 * @return list<array{0: string, 1: string}>
	 */
	private function collection_rows( WC_Order $order, Shipment $shipment, array $items ): array {
		$line  = $this->pickup_line( $order, $items );
		// Goods ordered for delivery and collected after all: the place is on the shipment, not on the order line.
		$line  = FulfilmentChoice::Delivery->value === $line?->fulfilment_choice ? null : $line;
		$place = array_filter(
			[
				trim( (string) ( $line?->pickup_location_label ?? $shipment->delivery_offer_public_label ) ),
				trim( (string) $line?->pickup_address ),
			]
		);

		return [
			[ __( 'Collect from', 'cetech-woocommerce-delivery-engine' ), implode( ', ', $place ) ],
			[ __( 'We’ll keep them until', 'cetech-woocommerce-delivery-engine' ), CollectionHold::last_day( $this->shipments->findEvents( $shipment->id ) ) ],
			[ __( 'Instructions', 'cetech-woocommerce-delivery-engine' ), (string) $line?->pickup_instructions ],
			[ __( 'Amount to pay at collection', 'cetech-woocommerce-delivery-engine' ), $this->amount_to_pay( $order, $items ) ],
		];
	}

	/**
	 * @param list<ShipmentItem> $items
	 */
	private function pickup_line( WC_Order $order, array $items ): ?CustomerOrderDeliveryLineSummary {
		$ids = array_map( static fn ( ShipmentItem $item ): int => $item->order_item_id, $items );

		foreach ( $this->summaries->build( $order )?->lines ?? [] as $line ) {
			if ( in_array( $line->order_item_id, $ids, true ) ) {
				return $line;
			}
		}

		return null;
	}

	/**
	 * The unpaid order total, only for a pay-on-delivery order that this one record covers completely.
	 * An order split over several records would otherwise name the full amount more than once.
	 *
	 * @param list<ShipmentItem> $items
	 */
	private function amount_to_pay( WC_Order $order, array $items ): string {
		if ( null !== $order->get_date_paid() || ! $this->cash_on_delivery->includes( (string) $order->get_payment_method() ) ) {
			return '';
		}

		$covered = array_map( static fn ( ShipmentItem $item ): int => $item->order_item_id, $items );

		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof WC_Order_Item_Product && ! in_array( (int) $item->get_id(), $covered, true ) ) {
				return '';
			}
		}

		$amount = (float) $order->get_total() - (float) $order->get_total_refunded() + FeeArrangementStore::fee_to_collect( $order );

		if ( $amount <= 0 ) {
			return '';
		}

		return html_entity_decode(
			wp_strip_all_tags( ShopCurrency::price_html( $amount, $order->get_currency() ) ),
			ENT_QUOTES,
			'UTF-8'
		);
	}
}
