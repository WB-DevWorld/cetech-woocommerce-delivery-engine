<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api;

/**
 * Fail-closed key check on every `cetech-de/v1` payload and on the WooCommerce order block
 * (DE-API-009, DE-SEC-004, constitution §15).
 *
 * The read models build payloads from an allow-list of fields. This guard is the second line: a
 * key that names a supplier, origin, logistics profile, cost, rate card, note, internal group id,
 * customer address or matching location blocks the whole response instead of leaking it.
 */
final class PublicPayloadGuard {

	/** @var list<string> */
	public const FORBIDDEN_KEY_FRAGMENTS = [
		'supplier',
		'origin',
		'logistics',
		'profile',
		'cost',
		'margin',
		'rate_card',
		'internal',
		'private',
		'note',
		'group_id',
		'idempotency',
		'matching',
		'recipient',
		'phone',
		'email',
		'postcode',
		'address_1',
		'address_2',
		'delivery_address',
		'shipping_address',
		'billing',
		'zone_id',
		'destination_zone',
		'rule',
		'fingerprint',
		'identity',
		'secret',
		'token',
		'salt',
	];

	private function __construct() {
	}

	/**
	 * @param array<mixed> $payload
	 *
	 * @throws \LogicException When a forbidden key is present.
	 */
	public static function assert_public( array $payload ): void {
		$violations = self::violations( $payload );
		if ( [] !== $violations ) {
			throw new \LogicException( 'A public payload carried a private field.' );
		}
	}

	/**
	 * @param array<mixed> $payload
	 *
	 * @return list<string> Dotted paths of the forbidden keys.
	 */
	public static function violations( array $payload, string $path = '' ): array {
		$found = [];
		foreach ( $payload as $key => $value ) {
			$here = '' === $path ? (string) $key : $path . '.' . $key;
			if ( is_string( $key ) && self::forbidden_key( $key ) ) {
				$found[] = $here;
			}
			if ( is_array( $value ) ) {
				array_push( $found, ...self::violations( $value, $here ) );
			}
		}

		return $found;
	}

	public static function forbidden_key( string $key ): bool {
		$key = strtolower( $key );
		foreach ( self::FORBIDDEN_KEY_FRAGMENTS as $fragment ) {
			if ( str_contains( $key, $fragment ) ) {
				return true;
			}
		}

		return false;
	}
}
