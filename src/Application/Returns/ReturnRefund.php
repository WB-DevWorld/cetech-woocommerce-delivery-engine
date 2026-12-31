<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Returns;

use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use CetechDeliveryEngine\Domain\Returns\ReturnItem;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;
use WC_Order;

/**
 * Makes the WooCommerce refund for goods that arrived, after a person confirmed the exact amount.
 *
 * WooCommerce does the refund itself, as on its order page. Whether money moves depends on the payment
 * method: some give it back by themselves, for the others the refund is a record and staff pay by hand.
 */
final class ReturnRefund {

	/** The right WooCommerce itself asks for on its order page. */
	public const CAPABILITY = 'edit_shop_orders';

	public function __construct( private readonly ReturnService $service ) {
	}

	/** False when WooCommerce knows of no payment, or when everything was given back. */
	public static function has_money( WC_Order $order ): bool {
		return null !== $order->get_date_paid() && (float) $order->get_remaining_refund_amount() > 0;
	}

	/** Whether the payment method can give the money back without a person paying it by hand. */
	public static function pays_back_itself( WC_Order $order ): bool {
		$gateway = wc_get_payment_gateway_by_order( $order );

		return $gateway instanceof \WC_Payment_Gateway && $gateway->can_refund_order( $order );
	}

	/** @return array<int, int> Order item id => how many arrived and were not refunded yet. */
	public function refundable( GoodsReturn $return, WC_Order $order ): array {
		$lines = $order->get_items();
		$out   = [];
		foreach ( $return->items as $item ) {
			$line = $lines[ $item->order_item_id ] ?? null;
			$left = $line instanceof \WC_Order_Item_Product ? min( (int) $item->received, (int) $line->get_quantity() - self::refunded_quantity( $order, $item ) ) : 0;
			if ( $left > 0 ) {
				$out[ $item->order_item_id ] = $left;
			}
		}

		return $out;
	}

	/** What is left of the delivery charge, tax included. */
	public function delivery( WC_Order $order ): float {
		return self::sum( $this->delivery_lines( $order ) );
	}

	/**
	 * Works out the refund and changes nothing.
	 *
	 * @param array<int, int> $quantities Order item id => how many to refund.
	 * @return array{amount: string, lines: array<int, array{qty: int, refund_total: float, refund_tax: array<int|string, float>}>}
	 */
	public function plan( GoodsReturn $return, WC_Order $order, array $quantities, bool $with_delivery ): array {
		$left  = $this->refundable( $return, $order );
		$items = $order->get_items();
		$lines = [];
		foreach ( array_filter( $quantities ) as $id => $quantity ) {
			$item = $items[ $id ] ?? null;
			if ( ! $item instanceof \WC_Order_Item_Product || $quantity < 0 || $quantity > ( $left[ $id ] ?? 0 ) ) {
				throw new ReturnRefused( ReturnRefused::REFUND_AMOUNT );
			}
			$lines[ $id ] = self::line( $order, $item, $id, 'line_item', $quantity );
		}
		if ( $with_delivery ) {
			$lines += $this->delivery_lines( $order );
		}
		$amount = self::sum( $lines );
		if ( $amount <= 0 || $amount > round( (float) $order->get_remaining_refund_amount(), wc_get_price_decimals() ) ) {
			throw new ReturnRefused( ReturnRefused::REFUND_AMOUNT );
		}

		return [ 'amount' => number_format( $amount, wc_get_price_decimals(), '.', '' ), 'lines' => $lines ];
	}

	/**
	 * Refunds and finishes the return.
	 *
	 * @param array<int, int> $quantities
	 * @param string          $confirmed  The amount on the button that was pressed.
	 * @param bool            $by_gateway Let the payment method give the money back. Otherwise staff pay it by hand.
	 */
	public function pay( int $id, int $revision, array $quantities, bool $with_delivery, string $confirmed, bool $by_gateway, bool $restock ): GoodsReturn {
		// From here on a second press, or another person's, holds an old revision and is refused.
		$return = $this->service->claim( $id, $revision, ReturnStatus::Received );
		$order  = ReturnService::order( $return ) ?? throw new ReturnRefused( ReturnRefused::NOT_FOUND );
		if ( ! self::has_money( $order ) || ( $by_gateway && ! self::pays_back_itself( $order ) ) ) {
			throw new ReturnRefused( ReturnRefused::REFUND_AMOUNT );
		}
		$plan = $this->plan( $return, $order, $quantities, $with_delivery );
		if ( $plan['amount'] !== $confirmed ) {
			throw new ReturnRefused( ReturnRefused::REFUND_AMOUNT );
		}
		$refund = wc_create_refund(
			[
				'amount'         => $plan['amount'],
				/* translators: %s: return number */
				'reason'         => sprintf( __( 'Return %s', 'cetech-woocommerce-delivery-engine' ), $return->reference() ),
				'order_id'       => $order->get_id(),
				'line_items'     => $plan['lines'],
				'refund_payment' => $by_gateway,
				'restock_items'  => $restock,
			]
		);
		if ( ! $refund instanceof \WC_Order_Refund ) {
			throw new ReturnRefused( ReturnRefused::REFUND_FAILED, is_wp_error( $refund ) ? wp_strip_all_tags( $refund->get_error_message() ) : '' );
		}

		try {
			return $this->service->finish_with( $return, $refund );
		} catch ( ReturnRefused ) {
			throw new ReturnRefused( ReturnRefused::REFUND_NOT_LINKED );
		}
	}

	/** @return array<int, array{qty: int, refund_total: float, refund_tax: array<int|string, float>}> */
	private function delivery_lines( WC_Order $order ): array {
		$out = [];
		foreach ( $order->get_items( 'shipping' ) as $id => $item ) {
			$line = $item instanceof \WC_Order_Item_Shipping ? self::line( $order, $item, (int) $id, 'shipping', 0 ) : null;
			if ( null !== $line && self::sum( [ $line ] ) > 0 ) {
				$out[ (int) $id ] = $line;
			}
		}

		return $out;
	}

	/**
	 * What the customer paid for these pieces, less what was given back for the line before.
	 *
	 * @param int $quantity 0 for a delivery line, which is taken whole.
	 * @return array{qty: int, refund_total: float, refund_tax: array<int|string, float>}
	 */
	private static function line( WC_Order $order, \WC_Order_Item_Product|\WC_Order_Item_Shipping $item, int $id, string $type, int $quantity ): array {
		$count = max( 1, (int) $item->get_quantity() );
		$all   = 0 === $quantity || $quantity === $count - abs( (int) $order->get_qty_refunded_for_item( $id, $type ) );
		$part  = static function ( float $paid, float $back ) use ( $all, $count, $quantity ): float {
			$left = max( 0.0, $paid - $back );

			return round( $all ? $left : min( $left, $paid / $count * $quantity ), wc_get_price_decimals() );
		};
		$tax   = [];
		foreach ( $item->get_taxes()['total'] ?? [] as $rate => $paid ) {
			$tax[ $rate ] = $part( (float) $paid, (float) $order->get_tax_refunded_for_item( $id, (int) $rate, $type ) );
		}

		return [ 'qty' => $quantity, 'refund_total' => $part( (float) $item->get_total(), (float) $order->get_total_refunded_for_item( $id, $type ) ), 'refund_tax' => $tax ];
	}

	/** @param array<int, array{qty: int, refund_total: float, refund_tax: array<int|string, float>}> $lines */
	private static function sum( array $lines ): float {
		$sum = 0.0;
		foreach ( $lines as $line ) {
			$sum += $line['refund_total'] + array_sum( $line['refund_tax'] );
		}

		return round( $sum, wc_get_price_decimals() );
	}

	private static function refunded_quantity( WC_Order $order, ReturnItem $item ): int {
		return abs( (int) $order->get_qty_refunded_for_item( $item->order_item_id ) );
	}
}
