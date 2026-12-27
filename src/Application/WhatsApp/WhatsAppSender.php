<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\WhatsApp;

use CetechDeliveryEngine\Application\DeliveryStatus\DeliveryStatusLinks;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\Shipment\StationDeliveryOptions;
use CetechDeliveryEngine\Application\Webhooks\WebhookTransport;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\WordPress\ActionSchedulerReadiness;
use WC_Order;

/**
 * Sends one WhatsApp message when staff record a status and the customer asked for messages.
 *
 * The message goes out in the background, so a slow answer never holds up staff. Each message costs
 * money and an unclear answer may mean it arrived, so a failed message is not sent again. The email
 * goes out either way.
 */
final class WhatsAppSender {

	public const SEND_HOOK = 'cetech_de_whatsapp_send';
	public const GROUP     = 'cetech-delivery-engine-whatsapp';

	/** Meta keeps a version working for about two years. Version 26 came out in July 2026. */
	private const API = 'https://graph.facebook.com/v26.0/';

	public function __construct(
		private readonly WhatsAppSettings $settings,
		private readonly DeliveryStatusLinks $links,
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly WebhookTransport $transport
	) {
	}

	public function register(): void {
		add_action( ShipmentStatusService::STATUS_RECORDED_ACTION, [ $this, 'queue' ], 30, 2 );
		add_action( self::SEND_HOOK, [ $this, 'send' ], 10, 2 );
	}

	public static function clear(): void {
		ActionSchedulerReadiness::unschedule_all( self::SEND_HOOK, self::GROUP );
	}

	public function queue( mixed $shipment_id = 0, mixed $status = '' ): void {
		if ( null !== $this->message( (int) $shipment_id, (string) $status ) && ActionSchedulerReadiness::can_enqueue_async() ) {
			as_enqueue_async_action( self::SEND_HOOK, [ (int) $shipment_id, (string) $status ], self::GROUP );
		}
	}

	/** Everything is checked again, because time has passed: the customer may have stopped the messages. */
	public function send( mixed $shipment_id = 0, mixed $status = '' ): void {
		$message = $this->message( (int) $shipment_id, (string) $status );

		if ( null === $message ) {
			return;
		}

		[ $order, $label, $body ] = $message;

		$answer = $this->transport->post(
			self::API . rawurlencode( $this->settings->sender_id() ) . '/messages',
			[ 'authorization' => 'Bearer ' . $this->settings->access_key() ],
			$body
		);

		$order->add_order_note(
			$answer->accepted()
				/* translators: %s: shipment status, for example "Out for delivery" */
				? sprintf( __( 'WhatsApp accepted the “%s” message to the customer.', 'cetech-woocommerce-delivery-engine' ), $label )
				: sprintf(
					/* translators: 1: shipment status, 2: answer code from WhatsApp, or "no answer" */
					__( 'The “%1$s” WhatsApp message was not confirmed (%2$s) and is not sent again. Tell the customer another way if it matters.', 'cetech-woocommerce-delivery-engine' ),
					$label,
					null === $answer->code ? __( 'no answer', 'cetech-woocommerce-delivery-engine' ) : (string) $answer->code
				)
		);
	}

	/**
	 * Null when nothing may be sent.
	 *
	 * @return array{0: WC_Order, 1: string, 2: string}|null Order, status label, request body.
	 */
	private function message( int $shipment_id, string $status_code ): ?array {
		$status   = ShipmentStatus::tryFromMachineCode( $status_code );
		$template = null === $status ? null : WhatsAppMessages::template( $status );

		if ( null === $template || ! $this->settings->is_ready() ) {
			return null;
		}

		$shipment = $this->shipments->findById( $shipment_id );
		$order    = null !== $shipment && $status === $shipment->status ? wc_get_order( $shipment->order_id ) : null;

		// The approved text for this status says that a rider is on the way to the customer.
		if ( null !== $shipment && ShipmentStatus::OutForDelivery === $status && StationDeliveryOptions::serves( $shipment ) ) {
			return null;
		}

		if ( ! $order instanceof WC_Order || ! WhatsAppConsent::given( $order ) ) {
			return null;
		}

		$link = $this->links->url_for( $order );

		// Without the page the customer could not stop the messages.
		return '' === $link ? null : [
			$order,
			$status->label(),
			WhatsAppMessages::body( WhatsAppConsent::phone( $order ), $template, $this->settings->language(), $order->get_order_number(), $link ),
		];
	}
}
