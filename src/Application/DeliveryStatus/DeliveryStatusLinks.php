<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\DeliveryStatus;

use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use WC_Order;

/**
 * Links to the delivery status page, one per order.
 *
 * A link opens that order's delivery steps without a password, so it carries its own secret. It is
 * not WooCommerce's order key, because that key also opens pages with the address and payment.
 */
final class DeliveryStatusLinks {

	public const FLAG         = 'enable_delivery_status_page';
	public const PAGE_OPTION  = 'cetech_de_delivery_status_page_id';
	public const SHORTCODE    = 'cetech_de_delivery_status';
	public const BLOCK        = 'cetech-de/delivery-status';
	public const ORDER_PARAM  = 'delivery_order';
	public const SECRET_PARAM = 'delivery_key';

	private const SECRET_LENGTH = 32;

	public function __construct( private readonly FeatureFlags $flags = new FeatureFlags() ) {
	}

	/** The chosen page's id, or 0 while the switch or shipment records are off or the page is not public. */
	public function page_id(): int {
		if ( ! $this->flags->is_enabled( self::FLAG ) || ! $this->flags->is_enabled( 'enable_shipment_records' ) ) {
			return 0;
		}

		$page = max( 0, (int) get_option( self::PAGE_OPTION, 0 ) );

		return $page > 0 && 'publish' === get_post_status( $page ) ? $page : 0;
	}

	/** Empty when there is no page to link to, or nothing in the order is sent or collected. */
	public function url_for( WC_Order $order ): string {
		$page   = $this->page_id();
		$secret = 0 === $page || ! self::has_goods( $order ) ? '' : $this->secret( $order );

		return '' === $secret ? '' : add_query_arg(
			[
				self::ORDER_PARAM  => $order->get_id(),
				self::SECRET_PARAM => $secret,
			],
			(string) get_permalink( $page )
		);
	}

	public function matches( WC_Order $order, string $given ): bool {
		$secret = $this->secret( $order );

		return '' !== $secret && hash_equals( $secret, $given );
	}

	public static function has_goods( WC_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			$product = is_object( $item ) && method_exists( $item, 'get_product' ) ? $item->get_product() : null;

			// A product deleted since the order may have been a real one.
			if ( ! is_object( $product ) || $product->needs_shipping() ) {
				return true;
			}
		}

		return false;
	}

	private function secret( WC_Order $order ): string {
		$key = $order->get_order_key();

		return $order->get_id() <= 0 || '' === $key
			? ''
			: substr( hash_hmac( 'sha256', 'cetech-de/delivery-status/v1|' . $order->get_id() . '|' . $key, wp_salt( 'auth' ) ), 0, self::SECRET_LENGTH );
	}
}
