<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Geography;

/** How far apart two places of the town list are. Close enough for "is this area near that town". */
final class GeographyDistance {

	/** An area further from its town than this is another place with the same name. */
	public const AREA_LIMIT_KM = 40.0;

	/** Null when the list doesn't know where one of them lies. */
	public static function km( CanonicalLocation $from, CanonicalLocation $to ): ?float {
		if ( null === $from->latitude || null === $from->longitude || null === $to->latitude || null === $to->longitude ) {
			return null;
		}
		$north = ( $to->latitude - $from->latitude ) * 111.2;
		$east  = ( $to->longitude - $from->longitude ) * 111.2 * cos( deg2rad( ( $from->latitude + $to->latitude ) / 2 ) );

		return sqrt( $north * $north + $east * $east );
	}

	public static function is_area_of( CanonicalLocation $area, CanonicalLocation $town ): bool {
		$km = self::km( $area, $town );

		return null === $km || $km <= self::AREA_LIMIT_KM;
	}
}
