<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api;

/**
 * The opaque public reference of one delivery group of one order (`group_ref`, DE-API-009).
 *
 * The internal group id encodes logistics-profile, supplier and origin ids (DeliveryGroupIdentity),
 * so it never leaves the server. The reference is a keyed hash of the order id and the group id:
 * - stable for the order while the site's authentication salt is unchanged;
 * - unique within the order, and not linkable across orders (the order id is part of the input);
 * - not reversible without the site key, even though the group id's id space is small.
 *
 * The shipments routes and the order delivery block derive it the same way, so a reader can join
 * a shipment to its group.
 */
final class PublicGroupReference {

	public const PREFIX = 'grp_';

	/** Hex characters kept from the HMAC (96 bits). */
	public const LENGTH = 24;

	private const CONTEXT = 'cetech-de/v1/group-ref';

	/** @var \Closure(): string */
	private \Closure $key_source;

	private ?string $key = null;

	/**
	 * @param (callable(): string)|null $key_source The site secret. Production uses wp_salt( 'auth' ).
	 */
	public function __construct( ?callable $key_source = null ) {
		$this->key_source = null === $key_source
			? static function (): string {
				if ( ! function_exists( 'wp_salt' ) ) {
					throw new \RuntimeException( 'The site key is unavailable.' );
				}

				return (string) wp_salt( 'auth' );
			}
			: \Closure::fromCallable( $key_source );
	}

	/** The reference of a delivery group, from the shipping line's `cetech_de_group_id`. */
	public function for_group( int $order_id, string $group_id ): string {
		if ( $order_id <= 0 || '' === $group_id ) {
			throw new \InvalidArgumentException( 'A group reference needs an order and a group.' );
		}

		return $this->reference( 'g|' . $order_id . '|' . $group_id );
	}

	/** The reference of a Delivery Engine shipping line that carries no group id (legacy orders). */
	public function for_shipping_line( int $order_id, int $shipping_line_id ): string {
		if ( $order_id <= 0 || $shipping_line_id <= 0 ) {
			throw new \InvalidArgumentException( 'A line reference needs an order and a shipping line.' );
		}

		return $this->reference( 'l|' . $order_id . '|' . $shipping_line_id );
	}

	public static function is_reference( string $value ): bool {
		return 1 === preg_match( '/\A' . self::PREFIX . '[a-f0-9]{' . self::LENGTH . '}\z/', $value );
	}

	private function reference( string $input ): string {
		return self::PREFIX . substr( hash_hmac( 'sha256', $input, $this->key() ), 0, self::LENGTH );
	}

	private function key(): string {
		if ( null === $this->key ) {
			$secret = ( $this->key_source )();
			if ( strlen( $secret ) < 16 ) {
				throw new \RuntimeException( 'The site key is unavailable.' );
			}
			// Domain separation: this key is used for nothing else.
			$this->key = hash_hmac( 'sha256', self::CONTEXT, $secret );
		}

		return $this->key;
	}
}
