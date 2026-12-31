<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\PromiseRules;

use CetechDeliveryEngine\Domain\ServicePromise\Persistence\PromiseAssignmentCommand;
use CetechDeliveryEngine\Integrations\ServicePromise\PromiseNativeServiceRegistry;

/**
 * Where a promise rule is assigned, so the provider (lane L2a) and the staff rules screen (lane
 * L2b) use one convention over the existing assignment table (schema 10, no migration).
 *
 * - Delivery Option rule: the Delivery Option's registry entry names its service and destination
 *   endpoint; the rule is the site-wide (`global`) assignment for that service and endpoint.
 * - Site-wide rule: the `global` assignment of the reserved merchant service `site_wide` at the
 *   reserved endpoint `site-wide-doorstep`. It applies to any Delivery Option without its own rule.
 *
 * Order: the Delivery Option rule wins; otherwise the site-wide rule (authorization §4 defaults).
 * Pickup is not covered in M3: it keeps the M2 readiness text until lane L6.
 */
final class PromiseRuleKeys {

	/** Scope labels of the agreed rule reference `promise:<scope>:<version uuid>` (LANE-PLAN.md §3). */
	public const SCOPE_DELIVERY_OPTION = 'offer';
	public const SCOPE_SITE_WIDE = 'site';

	public const SITE_WIDE_SERVICE_KIND = 'merchant';
	public const SITE_WIDE_SERVICE_CODE = 'site_wide';
	public const SITE_WIDE_ENDPOINT = 'site-wide-doorstep';
	public const SITE_WIDE_ENDPOINT_KIND = 'doorstep';

	/** @return array{scope_kind: string, scope_id: int, service_kind: string, service_code: string, endpoint: string, endpoint_kind: string} */
	public static function site_wide(): array {
		return PromiseAssignmentCommand::key( [ 'scope_kind' => 'global', 'scope_id' => 0, 'service_kind' => self::SITE_WIDE_SERVICE_KIND, 'service_code' => self::SITE_WIDE_SERVICE_CODE, 'endpoint' => self::SITE_WIDE_ENDPOINT, 'endpoint_kind' => self::SITE_WIDE_ENDPOINT_KIND ] );
	}

	/**
	 * The Delivery Option's own rule key, or null when the option has no doorstep registry entry.
	 *
	 * @return array{scope_kind: string, scope_id: int, service_kind: string, service_code: string, endpoint: string, endpoint_kind: string}|null
	 */
	public static function for_delivery_option( PromiseNativeServiceRegistry $registry, int $delivery_offer_id ): ?array {
		foreach ( $registry->private_facts()['entries'] as $entry ) {
			if ( $delivery_offer_id !== $entry['native_service_id'] ) { continue; }
			if ( 'doorstep' !== $entry['destination_kind'] ) { return null; }
			$key = [ 'scope_kind' => 'global', 'scope_id' => 0, 'service_kind' => $entry['service_kind'], 'service_code' => $entry['service_code'], 'endpoint' => $entry['destination_endpoint'], 'endpoint_kind' => $entry['destination_kind'] ];
			return $key === self::site_wide() ? null : PromiseAssignmentCommand::key( $key );
		}

		return null;
	}

	/**
	 * Every key a request may need: each doorstep Delivery Option key in the registry, then the
	 * site-wide key; unique, at most 201 (the registry holds at most 200 entries).
	 *
	 * @return list<array>
	 */
	public static function all( PromiseNativeServiceRegistry $registry ): array {
		$out = [];
		foreach ( $registry->private_facts()['entries'] as $entry ) {
			$key = self::for_delivery_option( $registry, $entry['native_service_id'] );
			if ( null !== $key ) { $out[ json_encode( $key, JSON_THROW_ON_ERROR ) ] = $key; }
		}
		$site = self::site_wide(); $out[ json_encode( $site, JSON_THROW_ON_ERROR ) ] = $site;

		return array_values( $out );
	}

	/**
	 * The same for these Delivery Options only, and always the site-wide key.
	 *
	 * @param list<int> $delivery_offer_ids
	 * @return list<array>
	 */
	public static function in_use( PromiseNativeServiceRegistry $registry, array $delivery_offer_ids ): array {
		$out = [];
		foreach ( $delivery_offer_ids as $id ) {
			$key = self::for_delivery_option( $registry, $id );
			if ( null !== $key ) { $out[ json_encode( $key, JSON_THROW_ON_ERROR ) ] = $key; }
		}
		$site = self::site_wide(); $out[ json_encode( $site, JSON_THROW_ON_ERROR ) ] = $site;

		return array_values( $out );
	}

	/**
	 * Candidate keys, most specific first.
	 *
	 * @return list<array{scope: string, key: array}>
	 */
	public static function candidates( PromiseNativeServiceRegistry $registry, ?int $delivery_offer_id ): array {
		$out = [];
		$own = null === $delivery_offer_id ? null : self::for_delivery_option( $registry, $delivery_offer_id );
		if ( null !== $own ) { $out[] = [ 'scope' => self::SCOPE_DELIVERY_OPTION . '-' . $delivery_offer_id, 'key' => $own ]; }
		$out[] = [ 'scope' => self::SCOPE_SITE_WIDE, 'key' => self::site_wide() ];

		return $out;
	}
}
