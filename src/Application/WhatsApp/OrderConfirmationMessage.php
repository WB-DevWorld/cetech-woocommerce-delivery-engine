<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\WhatsApp;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\Order\CustomerOrderDeliverySummaryBuilder;
use CetechDeliveryEngine\Application\Shipment\CashOnDeliveryGateways;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use WC_Order;

/**
 * The text of the order confirmation a customer sends to the shop on WhatsApp.
 *
 * It holds what the customer sees on the same page. The phone number, email address and street are left
 * out: staff have them on the order. The customer can change the text before sending, so it never proves
 * a payment.
 */
final class OrderConfirmationMessage {

	public const PLACEHOLDERS = [ '{order_number}', '{name}', '{items}', '{total}', '{payment}', '{delivery}' ];

	/** WhatsApp gets the text in the link's address, which must not grow without limit. */
	private const MAX_ITEMS     = 10;
	private const MAX_ITEM_NAME = 80;

	public function __construct(
		private readonly ?CustomerOrderDeliverySummaryBuilder $deliveries = null,
		private readonly CashOnDeliveryGateways $cash = new CashOnDeliveryGateways()
	) {
	}

	/** A line whose placeholders are all empty is left out. */
	public function text( WC_Order $order, string $template ): string {
		$values = [
			'{order_number}' => (string) $order->get_order_number(),
			'{name}'         => self::plain( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'{items}'        => self::items( $order ),
			'{total}'        => self::plain( ShopCurrency::price_html( (float) $order->get_total(), $order->get_currency() ) ),
			'{payment}'      => $this->payment( $order ),
			'{delivery}'     => $this->delivery( $order ),
		];
		$lines  = [];

		foreach ( explode( "\n", $template ) as $line ) {
			$used = array_filter( $values, static fn ( string $name ): bool => str_contains( $line, $name ), ARRAY_FILTER_USE_KEY );

			if ( [] === $used || '' !== implode( '', $used ) ) {
				$lines[] = rtrim( (string) preg_replace( '/ +\n/', "\n", strtr( $line, $values ) ) );
			}
		}

		return trim( implode( "\n", $lines ) );
	}

	/** Opens WhatsApp with the text typed in, not sent. */
	public static function url( string $number, string $text ): string {
		return 'https://wa.me/' . $number . '?text=' . rawurlencode( $text );
	}

	public static function with_note( string $text, string $note ): string {
		$note = trim( $note );

		return '' === $note ? $text : $text . "\n\n" . $note;
	}

	private static function items( WC_Order $order ): string {
		$items = [];

		foreach ( $order->get_items() as $item ) {
			$name    = self::plain( (string) $item->get_name() );
			$items[] = $item->get_quantity() . ' × ' . ( mb_strlen( $name ) > self::MAX_ITEM_NAME ? mb_substr( $name, 0, self::MAX_ITEM_NAME - 1 ) . '…' : $name );
		}

		if ( count( $items ) > self::MAX_ITEMS ) {
			$more  = count( $items ) - self::MAX_ITEMS;
			$items = array_slice( $items, 0, self::MAX_ITEMS );
			/* translators: %d: number of products not listed */
			$items[] = sprintf( _n( 'and %d more product', 'and %d more products', $more, 'cetech-woocommerce-delivery-engine' ), $more );
		}

		return count( $items ) > 1 ? "\n- " . implode( "\n- ", $items ) : implode( '', $items );
	}

	/** Says "paid" only when the shop has recorded a payment. */
	private function payment( WC_Order $order ): string {
		$method = self::plain( (string) $order->get_payment_method_title() );

		if ( $this->cash->includes( (string) $order->get_payment_method() ) ) {
			return $method;
		}

		if ( (float) $order->get_total() <= 0 ) {
			return '';
		}

		$state = null !== $order->get_date_paid()
			? __( 'paid', 'cetech-woocommerce-delivery-engine' )
			: __( 'payment not confirmed yet', 'cetech-woocommerce-delivery-engine' );

		return '' === $method ? $state : $method . ' (' . $state . ')';
	}

	/** The delivery or pickup the customer chose, and the town. Never the street. */
	private function delivery( WC_Order $order ): string {
		$choices = [];
		$pickup  = false;

		foreach ( $this->deliveries?->build( $order )->lines ?? [] as $line ) {
			$is_pickup = FulfilmentChoice::StorePickup->value === $line->fulfilment_choice_slug();
			$pickup    = $pickup || $is_pickup;
			$details   = array_filter( [ $is_pickup ? self::plain( $line->fulfilment_choice_label ) : '', self::plain( $line->delivery_option_label ), $is_pickup ? self::plain( (string) $line->pickup_location_label ) : '', self::plain( (string) $line->estimate_text ) ] );
			$choices[] = implode( ', ', array_unique( $details ) );
		}

		$text = implode( '; ', array_unique( array_filter( $choices ) ) );
		$text = '' === $text ? self::plain( (string) $order->get_shipping_method() ) : $text;
		$town = $pickup || '' === $text ? '' : self::plain( (string) ( $order->get_shipping_city() ?: $order->get_billing_city() ) );

		return implode( ', ', array_filter( [ $text, $town ] ) );
	}

	/** One line, as a person reads it. */
	private static function plain( string $html ): string {
		return trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}
}
