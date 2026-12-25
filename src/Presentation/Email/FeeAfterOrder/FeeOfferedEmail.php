<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Email\FeeAfterOrder;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrderService;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrderSettings;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeStatus;
use CetechDeliveryEngine\Presentation\Frontend\FeeAfterOrder\FeeAnswerPanel;
use WC_Order;

/** To the customer: this is your delivery fee, accept it or collect. */
final class FeeOfferedEmail extends FeeEmail {

	public function __construct() {
		$this->id             = 'cetech_de_delivery_fee_offered';
		$this->customer_email = true;
		$this->title          = __( 'Delivery fee for the customer', 'cetech-woocommerce-delivery-engine' );
		$this->description    = __( 'Sent when staff name the delivery fee of an order that had none at checkout. It holds the link to accept the fee or to collect.', 'cetech-woocommerce-delivery-engine' );

		add_action( FeeAfterOrderService::OFFERED_ACTION . '_notification', [ $this, 'trigger' ], 10, 2 );

		parent::__construct();
	}

	public function get_default_subject(): string {
		return __( 'The delivery fee for your order {order_number}: {delivery_fee}', 'cetech-woocommerce-delivery-engine' );
	}

	public function get_default_heading(): string {
		return __( 'Your delivery fee', 'cetech-woocommerce-delivery-engine' );
	}

	/** WooCommerce may send later than the offer, so it must still be the one the customer can answer. */
	public function trigger( mixed $order_id = 0, mixed $offer_number = 0 ): void {
		$this->setup_locale();

		try {
			if ( $this->prepare( (int) $order_id ) && $this->object instanceof WC_Order && FeeStatus::Offered === $this->arrangement?->status && (int) $offer_number === $this->arrangement->offer_number ) {
				$this->recipient = $this->object->get_billing_email();
				$this->deliver();
			}
		} finally {
			$this->restore_locale();
		}
	}

	protected function message(): string {
		$name = $this->object instanceof WC_Order ? trim( (string) $this->object->get_billing_first_name() ) : '';

		return ( '' === $name
			? __( 'Hi,', 'cetech-woocommerce-delivery-engine' )
			/* translators: %s: customer first name */
			: sprintf( __( 'Hi %s,', 'cetech-woocommerce-delivery-engine' ), $name ) )
			. "\n\n" . __( 'We have worked out what it costs to deliver your order. Open your order to accept this fee, or to collect your order instead. We wait for your answer before we send anything.', 'cetech-woocommerce-delivery-engine' );
	}

	protected function rows(): array {
		$rows = [
			[
				'key'   => __( 'Order', 'cetech-woocommerce-delivery-engine' ),
				'value' => $this->object instanceof WC_Order ? (string) $this->object->get_order_number() : '',
			],
			[
				'key'   => __( 'Delivery fee', 'cetech-woocommerce-delivery-engine' ),
				'value' => $this->fee(),
			],
		];

		if ( '' !== $this->arrangement->note ) {
			$rows[] = [
				'key'   => __( 'Note from us', 'cetech-woocommerce-delivery-engine' ),
				'value' => $this->arrangement->note,
			];
		}

		if ( null !== $this->arrangement->valid_until ) {
			$rows[] = [
				'key'   => __( 'You can accept it until', 'cetech-woocommerce-delivery-engine' ),
				'value' => FeeAnswerPanel::moment( $this->arrangement->valid_until ),
			];
		}

		$rows[] = [
			'key'   => __( 'Good to know', 'cetech-woocommerce-delivery-engine' ),
			'value' => FeeAfterOrderSettings::load()->decline_rule->customer_text(),
		];

		return $rows;
	}

	protected function link(): array {
		return [
			'url'  => FeeAnswerPanel::url( $this->object ),
			'text' => __( 'Accept the fee or collect your order', 'cetech-woocommerce-delivery-engine' ),
		];
	}
}
