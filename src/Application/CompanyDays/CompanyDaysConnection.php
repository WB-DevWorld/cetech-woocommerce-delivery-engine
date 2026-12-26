<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\CompanyDays;

use CetechDeliveryEngine\Application\Webhooks\WebhookSecretBox;

/**
 * Where the company's ERPNext is, and the shop's own key for it. The key is stored encrypted.
 *
 * The key belongs to the site address it was saved on, so a copy of the shop does not read with it.
 */
final class CompanyDaysConnection {

	public const OPTION = 'cetech_de_company_days_connection';

	/** Agreed on issue #285; nothing in it names a shop. */
	public const PATH = '/api/method/cetech_commerce_bridge.company_settings.for_shops.read';

	public function __construct( private readonly WebhookSecretBox $secrets = new WebhookSecretBox() ) {
	}

	/** Whether staff connected a company. True too when its key can't be used here any more. */
	public function exists(): bool {
		return '' !== $this->address();
	}

	/** The address of the ERPNext site, such as https://erp.example.com. */
	public function address(): string {
		$address = $this->stored()['address'] ?? '';

		return is_string( $address ) ? $address : '';
	}

	/** @return array{url: string, authorization: string}|null Null when the key has to be typed again. */
	public function request(): ?array {
		$stored = $this->stored();
		$sealed = is_string( $stored['key'] ?? null ) ? $stored['key'] : '';
		$key    = '' !== $sealed && self::site() === ( $stored['site'] ?? '' ) ? $this->secrets->open( $sealed ) : null;

		return null === $key || ! $this->exists() ? null : [ 'url' => $this->address() . self::PATH, 'authorization' => 'token ' . $key ];
	}

	/**
	 * Empty keys keep the saved ones, for the same address and site only.
	 *
	 * @return bool False when a value is not usable. What was saved then stays.
	 */
	public function save( string $address, string $key, string $secret ): bool {
		$address = strtolower( rtrim( trim( $address ), '/' ) );
		$key     = trim( $key );
		$secret  = trim( $secret );
		if ( 1 !== preg_match( '#\Ahttps?://[a-z0-9.-]+(?::\d{1,5})?\z#', $address ) || ( ! str_starts_with( $address, 'https://' ) && 'local' !== wp_get_environment_type() ) ) {
			return false;
		}
		if ( '' === $key && '' === $secret ) {
			if ( $address !== $this->address() || null === $this->request() ) {
				return false;
			}
			$sealed = (string) $this->stored()['key'];
		} else {
			foreach ( [ $key, $secret ] as $part ) {
				if ( 1 !== preg_match( '/\A[A-Za-z0-9_-]{8,200}\z/', $part ) ) {
					return false;
				}
			}
			$sealed = $this->secrets->seal( $key . ':' . $secret );
		}
		update_option( self::OPTION, [ 'address' => $address, 'key' => $sealed, 'site' => self::site() ], false );

		return true;
	}

	public function remove(): void {
		delete_option( self::OPTION );
	}

	/** @return array<string, mixed> */
	private function stored(): array {
		$stored = get_option( self::OPTION, [] );

		return is_array( $stored ) ? $stored : [];
	}

	private static function site(): string {
		return hash( 'sha256', untrailingslashit( strtolower( (string) home_url() ) ) );
	}
}
