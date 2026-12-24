<?php

declare(strict_types=1);

namespace CetechDeliveryHq\WordPress;

/**
 * Locks the clients' signing secrets before they are stored, so a copy of the database alone cannot
 * sign a call. The site's own secret comes from `CETECH_HQ_SITE_SECRET` in wp-config.php.
 */
final class SecretBox {

	private readonly string $key;

	public function __construct( #[\SensitiveParameter] private readonly string $site_secret ) {
		$this->key = hash( 'sha256', 'cetech-hq-signing|' . $site_secret, true );
	}

	public static function from_site(): self {
		return new self( defined( 'CETECH_HQ_SITE_SECRET' ) ? (string) CETECH_HQ_SITE_SECRET : '' );
	}

	public function lock( #[\SensitiveParameter] string $secret ): string {
		$this->check();
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		return base64_encode( $nonce . sodium_crypto_secretbox( $secret, $nonce, $this->key ) );
	}

	public function open( string $locked ): string {
		$this->check();
		$bytes  = (string) base64_decode( $locked, true );
		$secret = strlen( $bytes ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ? false : sodium_crypto_secretbox_open( substr( $bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $this->key );

		return false === $secret ? throw new \RuntimeException( 'A signing secret cannot be read with this CETECH_HQ_SITE_SECRET.' ) : $secret;
	}

	private function check(): void {
		if ( strlen( $this->site_secret ) < 32 ) {
			throw new \RuntimeException( 'Set CETECH_HQ_SITE_SECRET in wp-config.php to at least 32 random characters.' );
		}
	}
}
