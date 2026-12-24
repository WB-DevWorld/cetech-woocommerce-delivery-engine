<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Bulk\Portability;

use CetechDeliveryEngine\Domain\Enum\DestinationRuleMatchMode;
use CetechDeliveryEngine\Domain\Enum\DestinationRuleType;

/**
 * Finds Delivery Area rules that would be stored but never work as written.
 *
 * An address must meet every rule of an area. Importing only the good rules of an area would
 * therefore make it cover more places than the file says, so one bad rule refuses them all.
 */
final class ImportedRuleCheck {

	/**
	 * @param array<string, mixed> $rule
	 */
	public static function fault( array $rule ): ?string {
		$type  = (string) ( $rule['rule_type'] ?? '' );
		$value = trim( (string) ( $rule['rule_value'] ?? '' ) );
		$mode  = (string) ( $rule['match_mode'] ?? DestinationRuleMatchMode::Exact->value );

		if ( null === DestinationRuleType::tryFrom( $type ) ) {
			return sprintf( 'unknown rule type "%s"; use %s.', self::shorten( $type ), self::options( DestinationRuleType::cases() ) );
		}
		if ( '' === $value ) {
			return 'the rule has no value.';
		}
		if ( null === DestinationRuleMatchMode::tryFrom( $mode ) ) {
			return sprintf( 'unknown match mode "%s"; use %s.', self::shorten( $mode ), self::options( DestinationRuleMatchMode::cases() ) );
		}
		if ( DestinationRuleType::Country->value === $type && 1 !== preg_match( '/^[A-Za-z]{2}$/', $value ) ) {
			return sprintf( '"%s" is not a two-letter country code.', self::shorten( $value ) );
		}

		return null;
	}

	/**
	 * Why each area's rules are refused. Rules are named by their position in the file's list.
	 *
	 * @param array<int|string, mixed> $rows The package's delivery_area_rules section.
	 * @return array<int|string, string> Reason keyed by Delivery Area code. Areas without a fault are absent.
	 */
	public static function faults_by_area( array $rows ): array {
		$faults   = [];
		$position = 0;
		foreach ( $rows as $row ) {
			++$position;
			$fault = is_array( $row ) ? self::fault( $row ) : null;
			if ( null !== $fault ) {
				$faults[ (string) ( $row['zone_code'] ?? '' ) ][] = sprintf( 'Rule %d in the file: %s', $position, $fault );
			}
		}

		return array_map(
			static function ( array $reasons ): string {
				$more = count( $reasons ) - 2;

				return implode( ' ', array_slice( $reasons, 0, 2 ) )
					. ( $more > 0 ? sprintf( ' %d more rules of this area are wrong too.', $more ) : '' )
					. ' None of the rules of this Delivery Area were imported.';
			},
			$faults
		);
	}

	/** @param list<\BackedEnum> $cases */
	private static function options( array $cases ): string {
		return implode( ', ', array_map( static fn ( \BackedEnum $case ): string => (string) $case->value, $cases ) );
	}

	private static function shorten( string $value ): string {
		return mb_strlen( $value ) > 40 ? mb_substr( $value, 0, 40 ) . '...' : $value;
	}
}
