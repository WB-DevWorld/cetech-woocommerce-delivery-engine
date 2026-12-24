<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Order;

use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;

/**
 * The frozen promise stored on a placed order in `_cetech_de_promise_snapshot` (lead's decision 2):
 *
 *     { "format": 1, "groups": { "<group id>": <PromiseDisplay::to_array()> }, "runtime": "<runtime_id>" }
 *
 * - `groups` is keyed by the delivery group id (the shipping line's `cetech_de_group_id`). A group
 *   with no promise is absent, and the object may be empty: the order was evaluated, nothing applied.
 * - `runtime` names the time-zone data and calendar arithmetic that produced it (PromiseRuntimeIdentity).
 * - An unknown format or a malformed value reads as "nothing frozen", never as an error.
 */
final class PromiseOrderFreezeSnapshot {

	public const FORMAT = 1;
	public const MAX_BYTES = 65536;
	public const MAX_GROUPS = 200;

	/** @param array<string, PromiseDisplay> $groups */
	public static function encode( array $groups, string $runtime_id ): string {
		if ( count( $groups ) > self::MAX_GROUPS || ! self::runtime_id( $runtime_id ) ) { throw new \InvalidArgumentException( 'Invalid frozen promise snapshot.' ); }
		$out = [];
		foreach ( $groups as $group => $display ) {
			if ( ! self::group_id( $group ) || ! $display instanceof PromiseDisplay ) { throw new \InvalidArgumentException( 'Invalid frozen promise snapshot.' ); }
			$out[ (string) $group ] = $display->to_array();
		}
		ksort( $out, SORT_STRING );
		$json = json_encode( [ 'format' => self::FORMAT, 'groups' => (object) $out, 'runtime' => $runtime_id ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
		if ( strlen( $json ) > self::MAX_BYTES ) { throw new \InvalidArgumentException( 'Frozen promise snapshot is too large.' ); }

		return $json;
	}

	/** @return array{groups: array<string, PromiseDisplay>, runtime: string}|null */
	public static function decode( mixed $raw ): ?array {
		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > self::MAX_BYTES ) { return null; }
		try {
			$data = json_decode( $raw, true, 8, JSON_THROW_ON_ERROR );
			if ( ! is_array( $data ) || array_keys( $data ) !== [ 'format', 'groups', 'runtime' ] || self::FORMAT !== $data['format'] || ! is_array( $data['groups'] ) || ! is_string( $data['runtime'] ) || ! self::runtime_id( $data['runtime'] ) || count( $data['groups'] ) > self::MAX_GROUPS ) { return null; }
			$groups = [];
			foreach ( $data['groups'] as $group => $display ) {
				if ( ! self::group_id( $group ) || ! is_array( $display ) ) { return null; }
				$groups[ (string) $group ] = PromiseDisplay::from_array( $display );
			}

			return [ 'groups' => $groups, 'runtime' => $data['runtime'] ];
		} catch ( \Throwable ) {
			return null;
		}
	}

	/** Real ids join their parts with "|": `in_warehouse|delivery|1|d82e40d783c5fcdd` (DeliveryGroupIdentity). */
	private static function group_id( mixed $group ): bool {
		$group = is_int( $group ) ? (string) $group : $group;
		return is_string( $group ) && 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9:._|\-]{0,190}\z/D', $group );
	}

	private static function runtime_id( string $runtime ): bool {
		return 1 === preg_match( '/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,63}\z/D', $runtime );
	}
}
