<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Webhooks;

/**
 * Encrypts signing secrets at rest with a key derived from the site's authentication salt, so a
 * database backup alone does not reveal them. If the site's salts are changed the stored secrets
 * become unreadable, and each webhook needs a new one (`cetech-de webhook rotate-secret`).
 */
final class WebhookSecretBox {

	private const CONTEXT = 'cetech-de/webhook-secret/v1';

	/** @var \Closure(): string */
	private \Closure $key_source;

	public function __construct( ?callable $key_source = null ) {
		$this->key_source = null === $key_source ? static fn (): string => (string) wp_salt( 'auth' ) : \Closure::fromCallable( $key_source );
	}

	public function seal( string $secret ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		return base64_encode( $nonce . sodium_crypto_secretbox( $secret, $nonce, $this->key() ) );
	}

	/** Null when the value cannot be opened with this site's key. */
	public function open( string $sealed ): ?string {
		$raw = base64_decode( $sealed, true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}
		$secret = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			$this->key()
		);

		return false === $secret ? null : $secret;
	}

	private function key(): string {
		$salt = ( $this->key_source )();
		if ( strlen( $salt ) < 16 ) {
			throw new \RuntimeException( 'The site key is unavailable.' );
		}

		return hash_hmac( 'sha256', self::CONTEXT, $salt, true );
	}
}
