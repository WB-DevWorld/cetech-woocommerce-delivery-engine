<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Email\FeeAfterOrder;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrderService;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangement;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeStatus;
use CetechDeliveryEngine\Presentation\Admin\FeeAfterOrder\DeliveryFeesPage;
use CetechDeliveryEngine\Presentation\Admin\FeeAfterOrder\FeeStatusText;
use WC_Order;

/** To the shop: the customer answered, or the fee was paid. Staff's own steps send nothing. */
final class FeeAnsweredEmail extends FeeEmail {

	public function __construct() {
		$this->id          = 'cetech_de_delivery_fee_answered';
		$this->title       = __( 'Delivery fee answered', 'cetech-woocommerce-delivery-engine' );
		$this->description = __( 'Sent to the shop when a customer accepts a delivery fee, pays it, chooses to collect, or wants neither.', 'cetech-woocommerce-delivery-engine' );

		add_action( FeeAfterOrderService::ANSWERED_ACTION . '_notification', [ $this, 'trigger' ], 10, 3 );

		parent::__construct();
		$this->recipient = $this->get_option( 'recipient', get_option( 'admin_email' ) );
	}

	public function get_default_subject(): string {
		return __( 'Order {order_number}: the customer answered about the delivery fee', 'cetech-woocommerce-delivery-engine' );
	}

	public function get_default_heading(): string {
		return __( 'Delivery fee answered', 'cetech-woocommerce-delivery-engine' );
	}

	public function init_form_fields(): void {
		parent::init_form_fields();
		$this->form_fields = array_slice( $this->form_fields, 0, 1, true ) + [
			'recipient' => [
				'title'       => __( 'Recipient(s)', 'cetech-woocommerce-delivery-engine' ),
				'type'        => 'text',
				'description' => __( 'Email addresses with commas between them. Left empty, it goes to the address of the site administrator.', 'cetech-woocommerce-delivery-engine' ),
				'placeholder' => (string) get_option( 'admin_email' ),
				'default'     => '',
			],
		] + $this->form_fields;
	}

	public function trigger( mixed $order_id = 0, mixed $status = '', mixed $by = '' ): void {
		if ( ! in_array( $by, [ FeeArrangement::BY_CUSTOMER, 'woocommerce' ], true ) || ! $this->prepare( (int) $order_id ) || $status !== $this->arrangement?->status->value ) {
			return;
		}

		$this->recipient = $this->get_option( 'recipient' ) ?: get_option( 'admin_email' );
		$this->deliver();
	}

	protected function message(): string {
		return null === $this->arrangement ? __( 'The customer answered about the delivery fee.', 'cetech-woocommerce-delivery-engine' ) : match ( $this->arrangement->status ) {
			FeeStatus::Accepted   => __( 'The customer accepted the delivery fee. Wait with the delivery until it is paid.', 'cetech-woocommerce-delivery-engine' ),
			FeeStatus::Settled    => __( 'The delivery fee is settled. The delivery can go out.', 'cetech-woocommerce-delivery-engine' ),
			FeeStatus::Collecting => __( 'The customer collects the order. There is no delivery.', 'cetech-woocommerce-delivery-engine' ),
			FeeStatus::Declined   => __( 'The customer wants neither the delivery nor to collect. Nothing was cancelled or refunded. Please decide and contact the customer.', 'cetech-woocommerce-delivery-engine' ),
			default               => FeeStatusText::label( $this->arrangement ),
		};
	}

	protected function rows(): array {
		return array_values(
			array_filter(
				[
					[
						'key'   => __( 'Order', 'cetech-woocommerce-delivery-engine' ),
						'value' => $this->object instanceof WC_Order ? (string) $this->object->get_order_number() : '',
					],
					[
						'key'   => __( 'Delivery fee', 'cetech-woocommerce-delivery-engine' ),
						'value' => FeeStatus::Collecting === $this->arrangement->status ? '' : $this->fee(),
					],
					[
						'key'   => __( 'Collected at', 'cetech-woocommerce-delivery-engine' ),
						'value' => (string) ( $this->arrangement->pickup['name'] ?? '' ),
					],
				],
				static fn ( array $row ): bool => '' !== $row['value']
			)
		);
	}

	protected function link(): array {
		return [
			'url'  => DeliveryFeesPage::order_url( $this->object instanceof WC_Order ? $this->object->get_id() : 0 ),
			'text' => __( 'Open the delivery fee of this order', 'cetech-woocommerce-delivery-engine' ),
		];
	}
}
