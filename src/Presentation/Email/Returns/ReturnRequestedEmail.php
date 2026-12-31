<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Email\Returns;

use CetechDeliveryEngine\Application\Returns\ReturnChoices;
use CetechDeliveryEngine\Application\Returns\ReturnRequestWords;
use CetechDeliveryEngine\Application\Returns\ReturnWording;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;
use CetechDeliveryEngine\Domain\Returns\ReturnStore;
use CetechDeliveryEngine\Presentation\Admin\Returns\ReturnsPage;
use WC_Order;

/** To the shop: a customer asked for a return and waits for an answer. */
final class ReturnRequestedEmail extends ReturnEmail {

	public function __construct( ReturnStore $returns, private readonly ReturnChoices $choices = new ReturnChoices() ) {
		$this->id          = 'cetech_de_return_requested';
		$this->title       = __( 'Return: a customer asks', 'cetech-woocommerce-delivery-engine' );
		$this->description = __( 'Sent to the shop when a customer asks for a return online. Staff accept or refuse it under Delivery Engine → Returns.', 'cetech-woocommerce-delivery-engine' );

		parent::__construct( $returns );
		$this->recipient = $this->get_option( 'recipient', get_option( 'admin_email' ) );
	}

	public function get_default_subject(): string {
		return __( 'Order {order_number}: the customer asks for return {return_number}', 'cetech-woocommerce-delivery-engine' );
	}

	public function get_default_heading(): string {
		return __( 'A customer asks for a return', 'cetech-woocommerce-delivery-engine' );
	}

	public function init_form_fields(): void {
		parent::init_form_fields();
		$this->add_recipient_field();
	}

	public function trigger( mixed $return_id = 0, mixed $step = '' ): void {
		if ( ReturnStatus::Requested->value === $step && $this->prepare( (int) $return_id ) && ReturnStatus::Requested === $this->return?->status ) {
			$this->recipient = $this->get_option( 'recipient' ) ?: get_option( 'admin_email' );
			$this->deliver();
		}
	}

	protected function message(): string {
		return __( 'The customer waits for your answer. Accept or refuse the request.', 'cetech-woocommerce-delivery-engine' );
	}

	protected function rows(): array {
		return null === $this->return || ! $this->object instanceof WC_Order ? [] : self::facts(
			[
				__( 'Order', 'cetech-woocommerce-delivery-engine' ) => (string) $this->object->get_order_number(),
				__( 'Goods', 'cetech-woocommerce-delivery-engine' ) => ReturnWording::goods( $this->return ),
				__( 'Reason', 'cetech-woocommerce-delivery-engine' ) => $this->choices->reason_name( $this->return ),
				__( 'The customer wrote', 'cetech-woocommerce-delivery-engine' ) => ReturnRequestWords::read( $this->object, $this->return->id ),
			]
		);
	}

	protected function link(): array {
		return [
			'url'  => ReturnsPage::url( [ 'return' => $this->return->id ?? 0 ] ),
			'text' => __( 'Answer the request', 'cetech-woocommerce-delivery-engine' ),
		];
	}
}
