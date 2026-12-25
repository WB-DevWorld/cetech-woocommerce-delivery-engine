<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\WhatsApp;

use CetechDeliveryEngine\Application\Webhooks\WebhookSecretBox;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;

/**
 * The switch and the shop's WhatsApp Business connection. The access key is stored encrypted.
 *
 * The connection belongs to the site address it was saved on. A copy of the shop, such as a test
 * site, is therefore not connected and cannot message real customers.
 */
final class WhatsAppSettings {

	public const FLAG             = 'enable_whatsapp_updates';
	public const OPTION_NAME      = 'cetech_de_whatsapp_connection';
	public const DEFAULT_LANGUAGE = 'en';

	public function __construct(
		private readonly FeatureFlags $flags = new FeatureFlags(),
		private readonly WebhookSecretBox $secrets = new WebhookSecretBox()
	) {
	}

	/** Whether messages may be offered to customers and sent. */
	public function is_ready(): bool {
		return $this->flags->is_enabled( self::FLAG ) && $this->is_connected();
	}

	public function is_connected(): bool {
		return '' !== $this->sender_id() && null !== $this->access_key() && self::site() === ( $this->stored()['site'] ?? '' );
	}

	/** WhatsApp's id of the shop's sending number. It is not the phone number itself. */
	public function sender_id(): string {
		return (string) ( $this->stored()['sender_id'] ?? '' );
	}

	public function language(): string {
		return (string) ( $this->stored()['language'] ?? self::DEFAULT_LANGUAGE );
	}

	public function access_key(): ?string {
		$sealed = (string) ( $this->stored()['access_key'] ?? '' );

		return '' === $sealed ? null : $this->secrets->open( $sealed );
	}

	/**
	 * An empty key keeps the saved one. An empty sender id removes the connection, the key included.
	 *
	 * @return bool False when a value is not usable. What was saved then stays.
	 */
	public function save( string $sender_id, string $access_key, string $language ): bool {
		$sender_id  = trim( $sender_id );
		$access_key = trim( $access_key );
		$language   = '' === trim( $language ) ? self::DEFAULT_LANGUAGE : trim( $language );

		if ( '' === $sender_id ) {
			delete_option( self::OPTION_NAME );

			return '' === $access_key;
		}

		if ( 1 !== preg_match( '/\A[0-9]{5,30}\z/', $sender_id )
			|| 1 !== preg_match( '/\A[a-z]{2,3}(_[A-Z]{2})?\z/', $language )
			|| ( '' !== $access_key && 1 !== preg_match( '/\A[\x21-\x7e]{20,1000}\z/', $access_key ) )
		) {
			return false;
		}

		$stored = $this->stored();

		if ( '' === $access_key && ( $sender_id !== ( $stored['sender_id'] ?? '' ) || self::site() !== ( $stored['site'] ?? '' ) ) ) {
			// A saved key is for the saved number and site only.
			return false;
		}

		update_option(
			self::OPTION_NAME,
			[
				'sender_id'  => $sender_id,
				'language'   => $language,
				'access_key' => '' === $access_key ? (string) ( $stored['access_key'] ?? '' ) : $this->secrets->seal( $access_key ),
				'site'       => self::site(),
			],
			false
		);

		return true;
	}

	/** @return array<string, mixed> */
	private function stored(): array {
		$stored = get_option( self::OPTION_NAME, [] );

		return is_array( $stored ) ? $stored : [];
	}

	private static function site(): string {
		return hash( 'sha256', untrailingslashit( strtolower( (string) home_url() ) ) );
	}
}
