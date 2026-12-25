<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\FeeAfterOrder;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrderService;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeArrangementStore;
use CetechDeliveryEngine\Presentation\Email\FeeAfterOrder\FeeAnsweredEmail;
use CetechDeliveryEngine\Presentation\Email\FeeAfterOrder\FeeOfferedEmail;
use CetechDeliveryEngine\Support\Logger;
use WC_Order;

/** WooCommerce's order life and emails, for orders whose delivery fee is agreed after the order. */
final class FeeAfterOrderHooks {

	/** @param \Closure(): FeeAfterOrderService $service Made only when an order needs it. */
	public function __construct( private readonly \Closure $service, private readonly Logger $logger ) {
	}

	/** Always on: an order placed while the switch was on must still be finished after it is turned off. */
	public function register(): void {
		// After the delivery details are saved (10) and before shipments look at the order (20).
		add_action( 'woocommerce_checkout_order_created', [ $this, 'placed' ], 15, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'placed' ], 15, 1 );
		add_action( 'woocommerce_order_status_changed', [ $this, 'changed' ], 5, 1 );
		add_action( 'woocommerce_payment_complete', [ $this, 'changed' ], 5, 1 );
		add_filter( 'woocommerce_email_actions', [ $this, 'email_actions' ] );
		add_filter( 'woocommerce_email_classes', [ $this, 'email_classes' ] );
		// The customer has just agreed on our own page, and staff get our own email about it.
		add_filter( 'woocommerce_email_enabled_customer_on_hold_order', [ $this, 'is_not_fee_order' ], 10, 2 );
		add_filter( 'woocommerce_email_enabled_new_order', [ $this, 'is_not_fee_order' ], 10, 2 );
	}

	public function placed( mixed $order ): void {
		if ( $order instanceof WC_Order && ( FeeArrangementStore::applies_to( $order ) || null !== FeeArrangementStore::read( $order ) ) ) {
			( $this->service )()->start( $order );
		}
	}

	public function changed( mixed $order_id ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || ( FeeArrangementStore::main_order_id( $order ) < 1 && null === FeeArrangementStore::read( $order ) ) ) {
			return;
		}

		try {
			( $this->service )()->order_changed( $order );
		} catch ( \Throwable $error ) {
			// A payment must never fail because of us. The order page and the staff page catch up later.
			$this->logger->error( 'A delivery fee could not follow its order.', [ 'order_id' => $order->get_id(), 'error' => $error->getMessage() ] );
		}
	}

	public function is_not_fee_order( mixed $enabled, mixed $order = null ): mixed {
		return $order instanceof WC_Order && FeeArrangementStore::main_order_id( $order ) > 0 ? false : $enabled;
	}

	/** @return list<mixed> */
	public function email_actions( mixed $actions ): array {
		return [ ...array_values( (array) $actions ), FeeAfterOrderService::OFFERED_ACTION, FeeAfterOrderService::ANSWERED_ACTION ];
	}

	/** @return array<mixed> */
	public function email_classes( mixed $emails ): array {
		return (array) $emails + [
			'CETECH_DE_FeeOfferedEmail'  => new FeeOfferedEmail(),
			'CETECH_DE_FeeAnsweredEmail' => new FeeAnsweredEmail(),
		];
	}
}
