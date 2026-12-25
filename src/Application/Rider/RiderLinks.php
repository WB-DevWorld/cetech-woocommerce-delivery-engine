<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Rider;

use CetechDeliveryEngine\Domain\Rider\Rider;
use CetechDeliveryEngine\Domain\Rider\RiderStore;

/**
 * The signed links riders open instead of logging in.
 *
 * A link is `rider.version.expiry.signature`. The signature is keyed from the site's own secret, so
 * nobody can make a link or change one, and a copy of the database holds nothing that opens the page.
 * The version and expiry must also equal the rider's row: a new link, "stop link" or an inactive rider
 * ends every earlier link at once.
 */
final class RiderLinks {

	/** Query argument on the shop's front page. */
	public const QUERY = 'cetech_de_rider';

	/** Days a new link can last; the first is the default. */
	public const DAYS = [ 1, 7, 30 ];

	private const CONTEXT = 'cetech-de/rider-link/v1';

	private const FORMAT = '/\A([1-9][0-9]{0,18})\.([1-9][0-9]{0,9})\.([1-9][0-9]{9})\.([A-Za-z0-9_-]{43})\z/D';

	/** @var \Closure(): \DateTimeImmutable */
	private \Closure $clock;

	/** @var \Closure(): string */
	private \Closure $secret;

	/**
	 * @param (callable(): \DateTimeImmutable)|null $clock  Only for tests; production uses now.
	 * @param (callable(): string)|null             $secret Only for tests; production uses wp_salt( 'auth' ).
	 */
	public function __construct( private readonly RiderStore $riders, ?callable $clock = null, ?callable $secret = null ) {
		$this->clock  = \Closure::fromCallable( $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) );
		$this->secret = \Closure::fromCallable( $secret ?? static fn (): string => (string) wp_salt( 'auth' ) );
	}

	/** Makes a new link and ends the rider's earlier one. Null for an unknown or inactive rider. */
	public function start( int $rider_id, int $days ): ?string {
		if ( ! in_array( $days, self::DAYS, true ) || true !== $this->riders->rider( $rider_id )?->active ) {
			return null;
		}
		$this->riders->renew_link( $rider_id, $this->now()->modify( "+{$days} days" ) );
		$rider = $this->riders->rider( $rider_id );

		return null === $rider ? null : $this->url( $rider );
	}

	public function stop( int $rider_id ): void {
		$this->riders->renew_link( $rider_id, null );
	}

	/** The rider's working link, or null when they have none. */
	public function url( Rider $rider ): ?string {
		return $rider->has_link( $this->now() ) ? add_query_arg( self::QUERY, $this->token( $rider ), home_url( '/' ) ) : null;
	}

	/** The rider a link belongs to, or null when it is wrong, expired or stopped. */
	public function open( string $token ): ?Rider {
		if ( 1 !== preg_match( self::FORMAT, $token, $part ) || ! hash_equals( $this->sign( "{$part[1]}.{$part[2]}.{$part[3]}" ), $part[4] ) ) {
			return null;
		}
		$rider = $this->riders->rider( (int) $part[1] );

		return null !== $rider
			&& $rider->has_link( $this->now() )
			&& $rider->link_version === (int) $part[2]
			&& $rider->link_expires_at?->getTimestamp() === (int) $part[3] ? $rider : null;
	}

	public function now(): \DateTimeImmutable {
		return ( $this->clock )();
	}

	private function token( Rider $rider ): string {
		$facts = $rider->id . '.' . $rider->link_version . '.' . (int) $rider->link_expires_at?->getTimestamp();

		return $facts . '.' . $this->sign( $facts );
	}

	private function sign( string $facts ): string {
		$secret = ( $this->secret )();
		if ( strlen( $secret ) < 16 ) {
			throw new \RuntimeException( 'The site key is unavailable.' );
		}

		return rtrim( strtr( base64_encode( hash_hmac( 'sha256', self::CONTEXT . '|' . $facts, $secret, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL form of a signature.
	}
}
