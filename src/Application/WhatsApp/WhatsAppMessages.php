<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\WhatsApp;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;

/**
 * The messages that may be sent, one per status, the same six as the status emails.
 *
 * WhatsApp sends only texts it approved beforehand, so these are the texts to submit, under these
 * names, in the category "Utility". Changing a text here changes nothing until it is approved again.
 * The guide for staff is docs/operations/WHATSAPP_MESSAGES.md.
 */
final class WhatsAppMessages {

	public const TEXTS = [
		'dispatched'           => 'Your order {{order_number}} has left our store. Follow it here: {{status_link}} You can stop these messages on that page.',
		'out_for_delivery'     => 'Your order {{order_number}} is with the rider and on the way to you. Please keep your phone close. Follow it here: {{status_link}} You can stop these messages on that page.',
		'delivered'            => 'We’ve recorded your order {{order_number}} as delivered. If you didn’t receive it, please contact us. Details: {{status_link}} You can stop these messages on that page.',
		'failed_attempt'       => 'We tried to deliver your order {{order_number}} but couldn’t. Please contact us to arrange another attempt. Details: {{status_link}} You can stop these messages on that page.',
		'delayed'              => 'Your order {{order_number}} is delayed. We’re sorry about the wait. You don’t need to do anything right now. Details: {{status_link}} You can stop these messages on that page.',
		'ready_for_collection' => 'Your order {{order_number}} is ready for you to collect. Please bring your order number and the name on the order. Details: {{status_link}} You can stop these messages on that page.',
	];

	private function __construct() {
	}

	/** The approved message's name at WhatsApp, or null when this status sends none. */
	public static function template( ShipmentStatus $status ): ?string {
		return isset( self::TEXTS[ $status->value ] ) ? 'cetech_delivery_' . $status->value : null;
	}

	/** The body of one "send message" call of the WhatsApp Cloud API. */
	public static function body( string $to, string $template, string $language, string $order_number, string $status_link ): string {
		return (string) wp_json_encode(
			[
				'messaging_product' => 'whatsapp',
				'recipient_type'    => 'individual',
				'to'                => $to,
				'type'              => 'template',
				'template'          => [
					'name'       => $template,
					'language'   => [ 'code' => $language ],
					'components' => [
						[
							'type'       => 'body',
							'parameters' => [
								[
									'type'           => 'text',
									'parameter_name' => 'order_number',
									'text'           => $order_number,
								],
								[
									'type'           => 'text',
									'parameter_name' => 'status_link',
									'text'           => $status_link,
								],
							],
						],
					],
				],
			],
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
	}
}
