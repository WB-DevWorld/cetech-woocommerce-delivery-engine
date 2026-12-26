<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use WC_Order;
use WC_Order_Item_Product;

/**
 * Staff workspace reads. List queries stay paginated in the repository.
 *
 * Does not consult current product configuration, EffectiveConfigurationResolver,
 * or Rate Cards. Historical shipment fields are the delivery truth.
 */
final class ShipmentWorkspaceQuery {

	public const PER_PAGE = 20;

	public function __construct(
		private readonly ShipmentRepositoryInterface $shipments
	) {
	}

	public function list( string $search = '', string $status = '', int $page = 1, int $per_page = self::PER_PAGE ): ShipmentWorkspaceListResult {
		$criteria = [];

		if ( '' !== $search ) {
			$criteria['search'] = $search;
		}

		if ( '' !== $status ) {
			if ( null === ShipmentStatus::tryFromMachineCode( $status ) ) {
				return new ShipmentWorkspaceListResult( [], 0, max( 1, $page ), max( 1, min( 100, $per_page ) ) );
			}

			$criteria['status'] = $status;
		}

		$result = $this->shipments->list( $criteria, $page, $per_page );
		$ids    = [];

		foreach ( $result->items as $shipment ) {
			$ids[] = $shipment->id;
		}

		$item_counts = $this->shipments->countItemsByShipmentIds( $ids );
		$orders      = $this->load_orders( $this->order_ids( $result->items ) );
		$rows        = [];

		foreach ( $result->items as $shipment ) {
			$order = $orders[ $shipment->order_id ] ?? null;
			$rows[] = new ShipmentListRow(
				$shipment,
				$item_counts[ $shipment->id ] ?? 0,
				$this->order_number( $shipment, $order ),
				$this->order_edit_url( $order ),
				$this->customer_label( $order )
			);
		}

		return new ShipmentWorkspaceListResult( $rows, $result->total, $result->page, $result->per_page );
	}

	/**
	 * The other shipments of the same order, oldest first.
	 *
	 * @return list<Shipment>
	 */
	public function siblings( Shipment $shipment ): array {
		return array_values( array_filter( $this->shipments->findByOrderId( $shipment->order_id ), static fn ( Shipment $other ): bool => $other->id !== $shipment->id ) );
	}

	public function detail( int $shipment_id ): ?ShipmentWorkspaceDetail {
		if ( $shipment_id <= 0 ) {
			return null;
		}

		$shipment = $this->shipments->findById( $shipment_id );

		if ( null === $shipment ) {
			return null;
		}

		$items  = $this->shipments->findItems( $shipment->id );
		$events = $this->shipments->findEvents( $shipment->id );
		$orders = $this->load_orders( [ $shipment->order_id ] );
		$order  = $orders[ $shipment->order_id ] ?? null;

		return new ShipmentWorkspaceDetail(
			$shipment,
			$items,
			$events,
			$this->order_number( $shipment, $order ),
			$this->order_edit_url( $order ),
			$this->customer_label( $order ),
			$this->order_item_facts( $order ),
			$order instanceof WC_Order ? DeliveryContact::from_order( $order ) : null,
			$order instanceof WC_Order ? DayDeliveriesQuery::unpaid_amount( $order ) : null,
			$order instanceof WC_Order ? (string) $order->get_status() : '',
			$order instanceof WC_Order && ( new CashOnDeliveryGateways() )->includes( (string) $order->get_payment_method() ),
			$order instanceof WC_Order && '' !== trim( (string) $order->get_billing_email() ),
			$order instanceof WC_Order ? self::quantities_now( $order, $items ) : [],
			$order instanceof WC_Order ? $this->not_on_a_shipment( $order ) : []
		);
	}

	/**
	 * A shipment keeps the goods it was made with. Refunds and changes on the order come later, and
	 * whoever packs must see them.
	 *
	 * @param list<ShipmentItem> $items
	 *
	 * @return array<int, int> Only the items whose quantity differs, keyed by order item.
	 */
	private static function quantities_now( WC_Order $order, array $items ): array {
		$lines   = self::goods_lines( $order );
		$changed = [];

		foreach ( $items as $item ) {
			$line = $lines[ $item->order_item_id ] ?? null;
			$now  = null === $line ? 0 : self::quantity_left( $order, $line );

			if ( $now !== $item->quantity ) {
				$changed[ $item->order_item_id ] = $now;
			}
		}

		return $changed;
	}

	/**
	 * @return list<string>
	 */
	private function not_on_a_shipment( WC_Order $order ): array {
		$ids   = array_map( static fn ( Shipment $shipment ): int => $shipment->id, $this->shipments->findByOrderId( (int) $order->get_id() ) );
		$lines = self::goods_lines( $order );

		foreach ( $this->shipments->findItemsByShipmentIds( $ids ) as $items ) {
			foreach ( $items as $item ) {
				unset( $lines[ $item->order_item_id ] );
			}
		}

		$missing = [];

		foreach ( $lines as $line ) {
			$product = $line->get_product();
			$left    = self::quantity_left( $order, $line );

			// Services and downloads never go on a shipment.
			if ( $left > 0 && ( ! is_object( $product ) || $product->needs_shipping() ) ) {
				$missing[] = $left . ' × ' . $line->get_name();
			}
		}

		return $missing;
	}

	/**
	 * @return array<int, WC_Order_Item_Product> Keyed by order item.
	 */
	private static function goods_lines( WC_Order $order ): array {
		$lines = [];

		foreach ( $order->get_items() as $line ) {
			if ( $line instanceof WC_Order_Item_Product ) {
				$lines[ (int) $line->get_id() ] = $line;
			}
		}

		return $lines;
	}

	private static function quantity_left( WC_Order $order, WC_Order_Item_Product $line ): int {
		return max( 0, (int) $line->get_quantity() - abs( (int) $order->get_qty_refunded_for_item( (int) $line->get_id() ) ) );
	}

	/**
	 * The orders behind these shipments, keyed by order id. Orders that no longer exist are absent.
	 *
	 * @param list<Shipment> $shipments
	 * @return array<int, WC_Order>
	 */
	public function orders_for( array $shipments ): array {
		return $this->load_orders( $this->order_ids( $shipments ) );
	}

	/**
	 * @param list<Shipment> $shipments
	 * @return list<int>
	 */
	private function order_ids( array $shipments ): array {
		$ids = [];

		foreach ( $shipments as $shipment ) {
			$ids[ $shipment->order_id ] = $shipment->order_id;
		}

		return array_values( $ids );
	}

	/**
	 * @param list<int> $order_ids
	 * @return array<int, WC_Order>
	 */
	private function load_orders( array $order_ids ): array {
		$ids = [];

		foreach ( $order_ids as $order_id ) {
			$order_id = (int) $order_id;

			if ( $order_id > 0 ) {
				$ids[ $order_id ] = $order_id;
			}
		}

		if ( [] === $ids ) {
			return [];
		}

		$ids    = array_values( $ids );
		$orders = [];

		if ( function_exists( 'wc_get_orders' ) ) {
			$found = wc_get_orders(
				[
					'include' => $ids,
					'limit'   => count( $ids ),
					'type'    => 'shop_order',
					'return'  => 'objects',
				]
			);

			if ( is_array( $found ) ) {
				foreach ( $found as $order ) {
					if ( $order instanceof WC_Order ) {
						$orders[ $order->get_id() ] = $order;
					}
				}
			}
		}

		if ( function_exists( 'wc_get_order' ) ) {
			foreach ( $ids as $order_id ) {
				if ( isset( $orders[ $order_id ] ) ) {
					continue;
				}

				$order = wc_get_order( $order_id );

				if ( $order instanceof WC_Order ) {
					$orders[ $order_id ] = $order;
				}
			}
		}

		return $orders;
	}

	public function order_number( Shipment $shipment, ?WC_Order $order ): string {
		if ( $order instanceof WC_Order && method_exists( $order, 'get_order_number' ) ) {
			$number = trim( (string) $order->get_order_number() );

			if ( '' !== $number ) {
				return $number;
			}
		}

		return (string) $shipment->order_id;
	}

	public function order_edit_url( ?WC_Order $order ): ?string {
		if ( ! $order instanceof WC_Order || ! method_exists( $order, 'get_edit_order_url' ) ) {
			return null;
		}

		$can_edit = current_user_can( 'edit_shop_orders' )
			|| current_user_can( 'edit_shop_order', $order->get_id() );

		if ( ! $can_edit ) {
			return null;
		}

		$url = (string) $order->get_edit_order_url();

		return '' !== $url ? $url : null;
	}

	public function customer_label( ?WC_Order $order ): string {
		if ( ! $order instanceof WC_Order ) {
			return __( 'Customer unavailable', 'cetech-woocommerce-delivery-engine' );
		}

		if ( method_exists( $order, 'get_formatted_billing_full_name' ) ) {
			$name = trim( (string) $order->get_formatted_billing_full_name() );

			if ( '' !== $name ) {
				return $name;
			}
		}

		$first = method_exists( $order, 'get_billing_first_name' ) ? trim( (string) $order->get_billing_first_name() ) : '';
		$last  = method_exists( $order, 'get_billing_last_name' ) ? trim( (string) $order->get_billing_last_name() ) : '';
		$name  = trim( $first . ' ' . $last );

		if ( '' !== $name ) {
			return $name;
		}

		if ( method_exists( $order, 'get_billing_company' ) ) {
			$company = trim( (string) $order->get_billing_company() );

			if ( '' !== $company ) {
				return $company;
			}
		}

		return __( 'Guest', 'cetech-woocommerce-delivery-engine' );
	}

	/**
	 * @return array<int, array{name: string, sku: string, variation_id: int|null}>
	 */
	private function order_item_facts( ?WC_Order $order ): array {
		if ( ! $order instanceof WC_Order || ! method_exists( $order, 'get_items' ) ) {
			return [];
		}

		$facts = [];

		foreach ( $order->get_items() as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_id' ) ) {
				continue;
			}

			$id = (int) $item->get_id();

			if ( $id <= 0 ) {
				continue;
			}

			$facts[ $id ] = [
				'name'         => method_exists( $item, 'get_name' ) ? (string) $item->get_name() : '',
				'sku'          => method_exists( $item, 'get_sku' ) ? (string) $item->get_sku() : '',
				'variation_id' => method_exists( $item, 'get_variation_id' ) ? (int) $item->get_variation_id() : null,
			];
		}

		return $facts;
	}
}
