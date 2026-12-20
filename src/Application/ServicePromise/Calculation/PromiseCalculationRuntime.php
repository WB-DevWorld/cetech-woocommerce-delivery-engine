<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\ServicePromise\Calculation;

use CetechDeliveryEngine\Domain\ServicePromise\PromiseShape;

/**
 * Independently captured host context supplied by composition, never inferred from a promise input.
 *
 * The context is a PromiseRuntimeIdentity: the time-zone data and calculation format that produce
 * a result. It is shared by every PHP process on one host, so an input captured by PHP-FPM matches
 * the same host's CLI or cron process, while different time-zone data never matches.
 */
final readonly class PromiseCalculationRuntime {
	private array $facts;
	public function __construct( array $captured_runtime ) {
		PromiseShape::fields( $captured_runtime, [ 'timezone_data_version', 'runtime_id', 'digest' ] );
		$this->facts = [ 'timezone_data_version' => PromiseShape::text( $captured_runtime['timezone_data_version'], 128 ), 'runtime_id' => PromiseShape::id( $captured_runtime['runtime_id'] ), 'digest' => PromiseShape::digest( $captured_runtime['digest'] ) ];
	}
	/**
	 * Exact identity equality, and the time-zone data this process actually loaded. Context
	 * equality is not an independent filesystem tzdata attestation. A malformed runtime never matches.
	 */
	public function matches( array $runtime ): bool {
		if ( 3 !== count( $runtime ) || ! is_string( $runtime['timezone_data_version'] ?? null ) || ! is_string( $runtime['runtime_id'] ?? null ) || ! is_string( $runtime['digest'] ?? null ) ) { return false; }
		return $this->facts['timezone_data_version'] === timezone_version_get() && $this->facts['timezone_data_version'] === $runtime['timezone_data_version'] && $this->facts['runtime_id'] === $runtime['runtime_id'] && hash_equals( $this->facts['digest'], $runtime['digest'] );
	}
}
