<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Webhooks;

use CetechDeliveryEngine\Application\Webhooks\WebhookResponse;
use CetechDeliveryEngine\Application\Webhooks\WebhookTransport;

/** The WordPress HTTP API in its safe mode, which refuses private and loopback addresses. */
final class WpHttpWebhookTransport implements WebhookTransport {

	public function post( string $url, array $headers, string $body ): WebhookResponse {
		$response = wp_safe_remote_post(
			$url,
			[
				'timeout'             => self::TIMEOUT_SECONDS,
				'redirection'         => 0,
				'limit_response_size' => 1024,
				'user-agent'          => 'CETECH-Delivery-Engine-Webhooks/1',
				'headers'             => $headers + [ 'content-type' => 'application/json' ],
				'body'                => $body,
			]
		);
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 100 ) {
			return new WebhookResponse( null );
		}
		$retry_after = wp_remote_retrieve_header( $response, 'retry-after' );

		return new WebhookResponse( $code, is_string( $retry_after ) && 1 === preg_match( '/\A[0-9]{1,6}\z/', $retry_after ) ? (int) $retry_after : null );
	}
}
