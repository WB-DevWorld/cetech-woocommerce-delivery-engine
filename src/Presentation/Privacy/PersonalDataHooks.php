<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Privacy;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrderService;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeArrangementStore;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\Privacy\DeliveryDetailsEraser;
use CetechDeliveryEngine\Application\WhatsApp\OrderConfirmationNote;
use CetechDeliveryEngine\Application\WhatsApp\WhatsAppConsent;
use CetechDeliveryEngine\Application\Returns\ReturnChoices;
use CetechDeliveryEngine\Application\Returns\ReturnRequestWords;
use CetechDeliveryEngine\Domain\Returns\ReturnStore;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\Persistence\ReturnSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbReturnStore;

/**
 * Answers WooCommerce's personal data tools for orders and customers.
 *
 * WooCommerce decides which orders are erased: on request (its setting "Remove personal data from
 * orders on request") or by age (its own retention settings). This plugin follows that decision
 * instead of asking a second time. The saved shopping destination has its own exporter and eraser
 * (ShoppingDestinationPrivacy).
 */
final class PersonalDataHooks {

	private const OUR_KEYS = '"cetech_de_';

	public function __construct(
		private readonly DeliveryDetailsEraser $eraser,
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly OrderDeliverySnapshotReader $snapshots,
		private readonly ReturnStore $returns = new WpdbReturnStore()
	) {
	}

	public function register(): void {
		// Before WooCommerce: if ours fails, the order is still whole and the request can be repeated.
		add_action( 'woocommerce_privacy_before_remove_order_personal_data', [ $this, 'erase_order' ], 10, 1 );
		add_filter( 'woocommerce_privacy_export_order_personal_data', [ $this, 'export_order' ], 10, 2 );
		add_filter( 'woocommerce_privacy_erase_personal_data_customer', [ $this, 'erase_customer' ], 10, 2 );
		add_action( 'woocommerce_before_delete_order', [ $this, 'order_deleted' ], 10, 1 );
		// WooCommerce's daily clean-up of personal data.
		add_action( 'woocommerce_cleanup_personal_data', [ $this, 'erase_expired' ], 10, 0 );
	}

	public function erase_order( mixed $order ): void {
		if ( $order instanceof \WC_Order ) {
			$this->eraser->erase( $order );
		}
	}

	public function order_deleted( mixed $order_id ): void {
		$this->eraser->forget_deleted_order( (int) $order_id );
	}

	public function erase_expired(): void {
		$this->eraser->erase_expired();
	}

	/**
	 * A signed-in customer's cart is kept in the profile and in the visit, with the address chosen for
	 * each product. Both go whole: a cart without its delivery choice can't be ordered.
	 *
	 * @param mixed $response WooCommerce's answer so far.
	 */
	public function erase_customer( mixed $response, mixed $customer ): mixed {
		if ( ! is_array( $response ) || ! $customer instanceof \WC_Customer || $customer->get_id() < 1 ) {
			return $response;
		}
		$user_id = $customer->get_id();
		$removed = false;

		$cart_key = '_woocommerce_persistent_cart_' . get_current_blog_id();
		if ( self::holds_our_keys( get_user_meta( $user_id, $cart_key, true ) ) ) {
			$removed = (bool) delete_user_meta( $user_id, $cart_key );
			if ( ! $removed ) {
				$response['items_retained'] = true;
				$response['messages'][]     = __( 'The saved cart could not be removed. Please try again.', 'cetech-woocommerce-delivery-engine' );
			}
		}
		if ( class_exists( \WC_Session_Handler::class ) ) {
			$sessions = new \WC_Session_Handler();
			if ( self::holds_our_keys( $sessions->get_session( (string) $user_id, [] ) ) ) {
				$sessions->delete_session( (string) $user_id );
				$removed = true;
			}
		}
		if ( $removed ) {
			$response['items_removed'] = true;
			$response['messages'][]    = __( 'Removed the saved cart with its delivery address.', 'cetech-woocommerce-delivery-engine' );
		}

		return $response;
	}

	/**
	 * @param mixed $data Name and value pairs WooCommerce exports for the order.
	 */
	public function export_order( mixed $data, mixed $order ): mixed {
		if ( ! is_array( $data ) || ! $order instanceof \WC_Order ) {
			return $data;
		}
		foreach ( $this->addresses( $order ) as $address ) {
			$data[] = [
				'name'  => __( 'Delivery address and recipient', 'cetech-woocommerce-delivery-engine' ),
				'value' => $address,
			];
		}
		foreach ( $this->shipments->findByOrderId( $order->get_id() ) as $shipment ) {
			foreach ( [
				[ __( 'Shipment tracking number', 'cetech-woocommerce-delivery-engine' ), $shipment->tracking_number ],
				[ __( 'Shipment tracking link', 'cetech-woocommerce-delivery-engine' ), $shipment->tracking_url ],
				[ __( 'Shipment note', 'cetech-woocommerce-delivery-engine' ), $shipment->public_note ],
			] as [ $name, $value ] ) {
				if ( '' !== trim( (string) $value ) ) {
					$data[] = [
						'name'  => $name,
						'value' => (string) $value,
					];
				}
			}
		}

		$fee = FeeArrangementStore::read( $order );
		if ( null !== $fee ) {
			foreach ( [
				[ __( 'Delivery fee agreed after the order', 'cetech-woocommerce-delivery-engine' ), null === $fee->amount ? '' : FeeAfterOrderService::price( $order, $fee->amount ) ],
				[ __( 'Note about the delivery fee', 'cetech-woocommerce-delivery-engine' ), $fee->note ],
				[ __( 'Collected at', 'cetech-woocommerce-delivery-engine' ), implode( ', ', array_filter( [ $fee->pickup['name'] ?? '', $fee->pickup['address'] ?? '' ] ) ) ],
			] as [ $name, $value ] ) {
				if ( '' !== trim( $value ) ) {
					$data[] = [
						'name'  => $name,
						'value' => $value,
					];
				}
			}
		}

		$note = OrderConfirmationNote::read( $order );
		if ( '' !== $note ) {
			$data[] = [
				'name'  => __( 'Text for the order confirmation by WhatsApp', 'cetech-woocommerce-delivery-engine' ),
				'value' => $note,
			];
		}

		$consent = $order->get_meta( WhatsAppConsent::META_KEY );
		if ( is_array( $consent ) ) {
			$data[] = [
				'name'  => __( 'WhatsApp messages about this order', 'cetech-woocommerce-delivery-engine' ),
				'value' => sprintf(
					true === ( $consent['agreed'] ?? null )
						/* translators: %s: date and time (UTC) */
						? __( 'Asked for on %s (UTC)', 'cetech-woocommerce-delivery-engine' )
						/* translators: %s: date and time (UTC) */
						: __( 'Stopped on %s (UTC)', 'cetech-woocommerce-delivery-engine' ),
					(string) ( $consent['at'] ?? '' )
				),
			];
		}

		foreach ( ReturnSchema::is_ready() ? $this->returns->for_order( $order->get_id() ) : [] as $return ) {
			$data[] = [
				/* translators: %s: return number */
				'name'  => sprintf( __( 'Return %s', 'cetech-woocommerce-delivery-engine' ), $return->reference() ),
				'value' => implode( ', ', array_filter( [ ( new ReturnChoices() )->reason_name( $return ), $return->status->label(), $return->outcome?->label(), ReturnRequestWords::read( $order, $return->id ), $return->customer_note ] ) ),
			];
		}

		return $data;
	}

	/** @return list<string> Each different address once. */
	private function addresses( \WC_Order $order ): array {
		$found = [];
		foreach ( $order->get_items() as $item ) {
			$address = $item instanceof \WC_Order_Item_Product ? $this->snapshots->read_line( $item )->snapshot?->delivery_address : null;
			if ( null === $address ) {
				continue;
			}
			$person = $address['recipient'] ?? [];
			$parts  = [
				trim( ( $person['first_name'] ?? '' ) . ' ' . ( $person['last_name'] ?? '' ) ),
				$person['company'] ?? '',
				$person['phone'] ?? '',
				$address['address_1'] ?? '',
				$address['address_2'] ?? '',
				$address['city'] ?? '',
				$address['state'] ?? '',
				$address['postcode'] ?? '',
				$address['country'] ?? '',
			];
			$found[ implode( ', ', array_filter( $parts, static fn ( string $part ): bool => '' !== $part ) ) ] = true;
		}
		unset( $found[''] );

		return array_map( strval( ... ), array_keys( $found ) );
	}

	/** Session values are themselves serialized, so the whole is searched as text. */
	private static function holds_our_keys( mixed $stored ): bool {
		return ! empty( $stored ) && str_contains( serialize( $stored ), self::OUR_KEYS );
	}
}
