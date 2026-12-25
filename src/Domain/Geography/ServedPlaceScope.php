<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Geography;

/**
 * The places of one country that the active Delivery Areas cover, for listing only.
 *
 * Each part is one coverage rule: the places it includes, and the places it takes out again. A place
 * is served when at least one part includes it. The matcher still decides every order.
 */
final class ServedPlaceScope {

	/**
	 * @param list<array{include: list<CanonicalLocation>, exclude: list<CanonicalLocation>}> $parts
	 */
	public function __construct( public readonly array $parts ) {
	}

	/** The place itself is covered. */
	public function contains( CanonicalLocation $place ): bool {
		foreach ( $this->parts as $part ) {
			if ( self::within_any( $place, $part['include'] ) && ! self::within_any( $place, $part['exclude'] ) ) {
				return true;
			}
		}

		return false;
	}

	/** The place is covered, or something inside it is: a region with one served town is listed. */
	public function touches( CanonicalLocation $place ): bool {
		if ( $this->contains( $place ) ) {
			return true;
		}

		foreach ( $this->parts as $part ) {
			foreach ( $part['include'] as $included ) {
				if ( LocationAncestry::is_self_or_descendant( $included, $place ) && ! self::within_any( $included, $part['exclude'] ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param list<CanonicalLocation> $roots
	 */
	private static function within_any( CanonicalLocation $place, array $roots ): bool {
		foreach ( $roots as $root ) {
			if ( LocationAncestry::is_self_or_descendant( $place, $root ) ) {
				return true;
			}
		}

		return false;
	}
}
