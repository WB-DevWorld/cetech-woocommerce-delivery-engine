<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

/**
 * Pure rules for the "Apply these rules to" step over the stored promise adoption configuration
 * (`cetech_de_service_promise_adoption`: site binding + Delivery Option registry).
 *
 * - Entries for Delivery Options the screen does not offer (pickup, inactive, or set in the
 *   technical editor for another purpose) are kept byte for byte.
 * - An offered option that is ticked keeps its existing entry unchanged; a newly ticked one gets
 *   the guided entry below; an unticked one loses its entry (its rule versions are kept).
 *
 * Guided entry convention (shared with whoever authors the rule policies for these keys; see
 * PromiseRuleKeys::for_delivery_option() on lane L2a's branch): merchant service
 * `delivery-option-<id>`, from the origin endpoint `store-origin` to the doorstep endpoint
 * `delivery-option-<id>-doorstep`. It never equals the reserved site-wide key.
 */
final class PromiseRulesSetupRegistry {

	/** Site key used when no promise site binding is stored yet. */
	public const DEFAULT_SITE_KEY = 'store';

	public const ORIGIN_ENDPOINT = 'store-origin';
	public const ORIGIN_KIND     = 'origin';

	/** @return array{native_service_id: int, service_kind: string, service_code: string, origin_endpoint: string, origin_kind: string, destination_endpoint: string, destination_kind: string} */
	public static function guided_entry( int $delivery_option_id ): array {
		if ( $delivery_option_id < 1 ) {
			throw new \InvalidArgumentException( 'A Delivery Option id must be positive.' );
		}

		return [
			'native_service_id'    => $delivery_option_id,
			'service_kind'         => 'merchant',
			'service_code'         => 'delivery-option-' . $delivery_option_id,
			'origin_endpoint'      => self::ORIGIN_ENDPOINT,
			'origin_kind'          => self::ORIGIN_KIND,
			'destination_endpoint' => 'delivery-option-' . $delivery_option_id . '-doorstep',
			'destination_kind'     => 'doorstep',
		];
	}

	/**
	 * @param list<array<string, mixed>> $entries Existing registry entries.
	 * @param list<int>                  $chosen  Ticked Delivery Options.
	 * @param list<int>                  $offered Delivery Options the screen offered.
	 * @return list<array<string, mixed>> Entries ordered by Delivery Option id.
	 */
	public static function merge( array $entries, array $chosen, array $offered ): array {
		$out = [];
		foreach ( $entries as $entry ) {
			$id = is_array( $entry ) ? ( $entry['native_service_id'] ?? null ) : null;
			if ( ! is_int( $id ) ) {
				throw new \InvalidArgumentException( 'Unreadable registry entry.' );
			}
			if ( ! in_array( $id, $offered, true ) || in_array( $id, $chosen, true ) ) {
				$out[ $id ] = $entry;
			}
		}
		foreach ( $chosen as $id ) {
			if ( ! in_array( $id, $offered, true ) ) {
				throw new \InvalidArgumentException( 'Only an offered Delivery Option can be chosen.' );
			}
			$out[ $id ] ??= self::guided_entry( $id );
		}
		ksort( $out, SORT_NUMERIC );

		return array_values( $out );
	}

	/**
	 * @param list<array<string, mixed>> $entries
	 * @return list<int>
	 */
	public static function covered_ids( array $entries ): array {
		$ids = [];
		foreach ( $entries as $entry ) {
			if ( is_array( $entry ) && is_int( $entry['native_service_id'] ?? null ) ) {
				$ids[] = $entry['native_service_id'];
			}
		}
		sort( $ids, SORT_NUMERIC );

		return array_values( array_unique( $ids ) );
	}

	public static function revision_token( int $revision ): string {
		return 'setup-' . max( 0, $revision );
	}

	public static function revision_from_token( string $token ): ?int {
		return 1 === preg_match( '/\Asetup-(0|[1-9][0-9]{0,17})\z/D', $token, $match ) ? (int) $match[1] : null;
	}

	/**
	 * Read the adoption status returned by PromiseConfigurationService::adoption_status().
	 *
	 * @param array<string, mixed> $status
	 */
	public static function from_status( array $status ): ?PromiseRulesSetup {
		if ( true !== ( $status['available'] ?? null ) || ! is_int( $status['revision'] ?? null ) ) {
			return null;
		}
		$entries = $status['registry']['entries'] ?? [];
		if ( ! is_array( $entries ) ) {
			return null;
		}

		return new PromiseRulesSetup(
			self::covered_ids( array_values( $entries ) ),
			self::revision_token( $status['revision'] ),
			is_array( $status['binding'] ?? null ),
			true === ( $status['enabled'] ?? false )
		);
	}
}
