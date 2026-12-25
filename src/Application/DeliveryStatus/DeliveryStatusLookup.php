<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\DeliveryStatus;

use CetechDeliveryEngine\Application\Privacy\DeliveryDetailsEraser;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Support\ClientRequestBudget;
use WC_Order;

/**
 * Finds the order a visitor may follow: by its link, or by order number plus the email address or
 * phone number on the order. Every failure looks the same, so nobody learns which orders exist.
 */
final class DeliveryStatusLookup {

	/** Days an order can be followed after its last change. */
	public const OPEN_DAYS = 90;

	public const CLIENT_BUDGET_PREFIX = 'cetech_de_status_rl_';
	public const ORDER_BUDGET_PREFIX  = 'cetech_de_status_or_';

	/** Many phones share one mobile network address, so this fits a crowd. */
	private const PER_CLIENT = 30;

	/** Stops guessing the phone number of one order from many addresses. */
	private const PER_ORDER = 5;

	/** Local and international spellings of a phone number share at least these last digits. */
	private const PHONE_DIGITS = 9;

	private const HIDDEN_STATUSES = [ 'checkout-draft', 'auto-draft', 'draft', 'trash' ];

	public function __construct(
		private readonly DeliveryStatusLinks $links,
		private readonly ShipmentRepositoryInterface $shipments
	) {
	}

	public function by_link( int $order_id, string $secret ): ?WC_Order {
		$order = $this->open_order( $order_id );

		return null !== $order && $this->links->matches( $order, $secret ) ? $order : null;
	}

	/** Counts one try. Call it once before by_contact(). */
	public function may_try( string $client, string $number ): bool {
		$per_client = max( 1, (int) apply_filters( 'cetech_de_delivery_status_tries_per_minute', self::PER_CLIENT ) );

		return ( new ClientRequestBudget( self::CLIENT_BUDGET_PREFIX, $per_client ) )->allow( $client )
			&& ( new ClientRequestBudget( self::ORDER_BUDGET_PREFIX, self::PER_ORDER ) )->allow( self::plain_number( $number ) );
	}

	public function by_contact( string $number, string $contact ): ?WC_Order {
		// WooCommerce's own filter for this: order number plugins answer it with the order's id.
		$order_id = apply_filters( 'woocommerce_shortcode_order_tracking_order_id', self::plain_number( $number ) );
		$order    = is_scalar( $order_id ) && ctype_digit( (string) $order_id ) ? $this->open_order( (int) $order_id ) : null;

		return null !== $order && self::contact_matches( $order, trim( $contact ) ) ? $order : null;
	}

	private static function plain_number( string $number ): string {
		return strtolower( ltrim( trim( $number ), '# ' ) );
	}

	private static function contact_matches( WC_Order $order, string $contact ): bool {
		if ( str_contains( $contact, '@' ) ) {
			$email = strtolower( trim( $order->get_billing_email() ) );

			return '' !== $email && hash_equals( $email, strtolower( $contact ) );
		}

		$given = self::phone_end( $contact );
		$saved = self::phone_end( $order->get_billing_phone() );

		return '' !== $given && '' !== $saved && hash_equals( $saved, $given );
	}

	private static function phone_end( string $phone ): string {
		$digits = (string) preg_replace( '/\D/', '', $phone );

		return strlen( $digits ) < self::PHONE_DIGITS ? '' : substr( $digits, -self::PHONE_DIGITS );
	}

	private function open_order( int $order_id ): ?WC_Order {
		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;

		if ( ! $order instanceof WC_Order
			|| in_array( $order->get_status(), self::HIDDEN_STATUSES, true )
			// WooCommerce sets this when it removes a customer's personal data from the order.
			|| 'yes' === $order->get_meta( '_anonymized' )
			|| '' !== (string) $order->get_meta( DeliveryDetailsEraser::ERASED_META )
		) {
			return null;
		}

		return $this->last_change( $order ) >= time() - self::OPEN_DAYS * 86400 ? $order : null;
	}

	private function last_change( WC_Order $order ): int {
		$last = (int) ( $order->get_date_modified()?->getTimestamp() ?? 0 );

		foreach ( $this->shipments->findByOrderId( $order->get_id() ) as $shipment ) {
			$last = max( $last, (int) strtotime( $shipment->updated_at . ' UTC' ) );
		}

		return $last;
	}
}
