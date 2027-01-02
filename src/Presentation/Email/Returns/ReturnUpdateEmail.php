<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Email\Returns;

use CetechDeliveryEngine\Application\DeliveryStatus\DeliveryStatusLinks;
use CetechDeliveryEngine\Application\Returns\ReturnService;
use CetechDeliveryEngine\Application\Returns\ReturnWording;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\ReturnsModule;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;
use CetechDeliveryEngine\Domain\Returns\ReturnStore;
use WC_Order;

/** To the customer, at each step of a return. Not for goods that never reached them, which the delivery emails are about. */
final class ReturnUpdateEmail extends ReturnEmail {

	/** What each step leaves the return in. WooCommerce may send later, and an old step is no news. */
	private const STATUS_AFTER = [
		ReturnStatus::Requested->value => ReturnStatus::Requested,
		ReturnService::STEP_RECORDED   => ReturnStatus::Expected,
		ReturnService::STEP_ACCEPTED   => ReturnStatus::Expected,
		ReturnService::STEP_REFUSED    => ReturnStatus::Cancelled,
		ReturnStatus::OnTheWay->value  => ReturnStatus::OnTheWay,
		ReturnStatus::Received->value  => ReturnStatus::Received,
		ReturnStatus::Completed->value => ReturnStatus::Completed,
		ReturnStatus::Cancelled->value => ReturnStatus::Cancelled,
	];

	private string $step = '';

	public function __construct(
		ReturnStore $returns,
		private readonly FeatureFlags $flags,
		private readonly DeliveryStatusLinks $links,
		private readonly ReturnWording $wording = new ReturnWording()
	) {
		$this->id             = 'cetech_de_return_update';
		$this->customer_email = true;
		$this->title          = __( 'Return: news for the customer', 'cetech-woocommerce-delivery-engine' );
		$this->description    = __( 'Sent to the customer at each step of a return: request received, accepted or refused, goods on the way, arrived, finished. Only while customers can ask for returns online, or for a return that a customer asked for.', 'cetech-woocommerce-delivery-engine' );
		$this->placeholders   = [ '{return_news}' => '' ];

		parent::__construct( $returns );
	}

	public function get_default_subject(): string {
		return __( 'Return {return_number} for order {order_number}: {return_news}', 'cetech-woocommerce-delivery-engine' );
	}

	public function get_default_heading(): string {
		return __( 'Your return', 'cetech-woocommerce-delivery-engine' );
	}

	public function trigger( mixed $return_id = 0, mixed $step = '' ): void {
		$this->setup_locale();

		try {
			$this->step = is_string( $step ) ? $step : '';

			if ( ! $this->prepare( (int) $return_id ) || $this->return?->status !== ( self::STATUS_AFTER[ $this->step ] ?? null ) || $this->return->reason->is_undelivered() ) {
				return;
			}

			if ( ( $this->return->is_from_customer() || $this->flags->is_enabled( ReturnsModule::REQUESTS_SWITCH ) ) && $this->object instanceof WC_Order ) {
				$this->recipient                     = $this->object->get_billing_email();
				$this->placeholders['{return_news}'] = $this->news();
				$this->deliver();
			}
		} finally {
			$this->restore_locale();
		}
	}

	/** A few words for the subject. */
	private function news(): string {
		return match ( $this->step ) {
			ReturnStatus::Requested->value => __( 'we have your request', 'cetech-woocommerce-delivery-engine' ),
			ReturnService::STEP_RECORDED   => __( 'noted', 'cetech-woocommerce-delivery-engine' ),
			ReturnService::STEP_ACCEPTED   => __( 'accepted', 'cetech-woocommerce-delivery-engine' ),
			ReturnService::STEP_REFUSED    => __( 'not accepted', 'cetech-woocommerce-delivery-engine' ),
			ReturnStatus::OnTheWay->value  => __( 'on its way back', 'cetech-woocommerce-delivery-engine' ),
			ReturnStatus::Received->value  => __( 'the goods arrived', 'cetech-woocommerce-delivery-engine' ),
			ReturnStatus::Completed->value => __( 'finished', 'cetech-woocommerce-delivery-engine' ),
			default                        => __( 'cancelled', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	protected function message(): string {
		$name = $this->object instanceof WC_Order ? trim( (string) $this->object->get_billing_first_name() ) : '';
		$text = match ( $this->step ) {
			ReturnStatus::Requested->value => __( 'We got your request to return goods, and are looking at it.', 'cetech-woocommerce-delivery-engine' ),
			ReturnService::STEP_RECORDED   => __( 'We noted your return.', 'cetech-woocommerce-delivery-engine' ),
			ReturnService::STEP_ACCEPTED   => __( 'We accept your return.', 'cetech-woocommerce-delivery-engine' ),
			ReturnService::STEP_REFUSED    => __( 'We can’t accept your return.', 'cetech-woocommerce-delivery-engine' ),
			ReturnStatus::Completed->value => __( 'Your return is finished.', 'cetech-woocommerce-delivery-engine' ),
			ReturnStatus::Cancelled->value => __( 'Your return was cancelled.', 'cetech-woocommerce-delivery-engine' ),
			ReturnStatus::OnTheWay->value, ReturnStatus::Received->value => '',
			// WooCommerce's preview.
			default                        => __( 'Here is the news about your return.', 'cetech-woocommerce-delivery-engine' ),
		};

		return ( '' === $name
			? __( 'Hi,', 'cetech-woocommerce-delivery-engine' )
			/* translators: %s: customer first name */
			: sprintf( __( 'Hi %s,', 'cetech-woocommerce-delivery-engine' ), $name ) )
			. "\n\n" . trim( $text . ' ' . ( null === $this->return ? '' : $this->wording->meaning( $this->return ) ) );
	}

	protected function rows(): array {
		return null === $this->return || ! $this->object instanceof WC_Order ? [] : self::facts(
			[
				__( 'Order', 'cetech-woocommerce-delivery-engine' ) => (string) $this->object->get_order_number(),
				__( 'Goods', 'cetech-woocommerce-delivery-engine' ) => ReturnWording::goods( $this->return ),
				__( 'Cost of the return', 'cetech-woocommerce-delivery-engine' ) => $this->wording->cost( $this->return ),
				__( 'Our message', 'cetech-woocommerce-delivery-engine' ) => $this->return->customer_note,
			]
		);
	}

	protected function link(): array {
		$order = $this->object instanceof WC_Order ? $this->object : null;
		$url   = null === $order ? '' : $this->links->url_for( $order );

		return [
			'url'  => '' === $url && null !== $order && $order->get_customer_id() > 0 ? $order->get_view_order_url() : $url,
			'text' => __( 'See your return', 'cetech-woocommerce-delivery-engine' ),
		];
	}
}
