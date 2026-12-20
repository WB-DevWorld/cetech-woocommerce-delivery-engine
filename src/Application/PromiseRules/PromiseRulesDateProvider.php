<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\PromiseRules;

use CetechDeliveryEngine\Application\PromiseDates\{PromiseDateProvider, PromiseDateRequest, PromiseDisplay};
use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\{PromiseEffectiveAssignment, PromiseSiteBinding};

/**
 * Promised dates from the published staff promise rules (lane L2a, `DE-PROMISE-*`).
 *
 * - Behind `enable_promised_dates`; the module binds NullPromiseDateProvider while it is off.
 * - Independent of quote adoption: it reads only the stored site binding, the Delivery Option
 *   registry and the promise tables.
 * - Scope: the Delivery Option's own rule wins, otherwise the site-wide rule (PromiseRuleKeys).
 * - Dates are calendar days in the site time zone.
 * - Null, so the surface keeps the M2 duration (DE-PROMISE-009), when: the switch is off, the
 *   request is for pickup, no rule is configured or published, a rule is explicitly disabled, the
 *   rule needs capacity, the result is not an absolute window, or storage cannot be read.
 * - Never throws to a customer surface.
 * - Cached per request: one answer per Delivery Option, destination facts and minute; one storage
 *   read per assignment key and minute.
 */
final class PromiseRulesDateProvider implements PromiseDateProvider {

	public const REFERENCE_PREFIX = 'promise:';

	/** @var array<string, PromiseDisplay|null> */
	private array $answers = [];
	/** @var array<string, PromiseEffectiveAssignment> */
	private array $captures = [];
	private ?array $configuration = null;
	private bool $configuration_read = false;
	private \Closure $enabled;
	private \Closure $site_timezone;
	private \Closure $runtime;

	/**
	 * @param callable(): bool          $enabled       The `enable_promised_dates` switch.
	 * @param callable(): \DateTimeZone $site_timezone The WordPress site time zone.
	 * @param callable(): array         $runtime       The process runtime identity (NativePromiseRuntimeCapture).
	 */
	public function __construct( private PromiseRuleSource $source, callable $enabled, callable $site_timezone, callable $runtime, private PromiseRuleWindowCalculator $calculator = new PromiseRuleWindowCalculator() ) {
		$this->enabled = \Closure::fromCallable( $enabled );
		$this->site_timezone = \Closure::fromCallable( $site_timezone );
		$this->runtime = \Closure::fromCallable( $runtime );
	}

	public function promise_for( PromiseDateRequest $request ): ?PromiseDisplay {
		try {
			if ( true !== ( $this->enabled )() || $request->is_pickup() ) { return null; }
			// Cut-offs and openings are whole minutes, so the minute decides admission exactly.
			$at = RuleTime::from_epoch_microseconds( intdiv( self::epoch_microseconds( $request->at ), 60000000 ) * 60000000 );
			$memo = implode( '|', [ $request->delivery_offer_id ?? 0, $request->destination_zone_id ?? 0, $request->logistics_profile_id ?? 0, $request->fulfilment_availability ?? '', $at->sql() ] );
		} catch ( \Throwable ) {
			return null;
		}
		if ( array_key_exists( $memo, $this->answers ) ) { return $this->answers[ $memo ]; }
		// A failed read is remembered too, so one page never retries an unreadable store.
		try { $answer = $this->resolve( $request, $at ); } catch ( \Throwable ) { $answer = null; }

		return $this->answers[ $memo ] = $answer;
	}

	private function resolve( PromiseDateRequest $request, RuleTime $at ): ?PromiseDisplay {
		$configuration = $this->configuration();
		if ( null === $configuration ) { return null; }
		$binding = $configuration['binding'];

		foreach ( PromiseRuleKeys::candidates( $configuration['registry'], $request->delivery_offer_id ) as $candidate ) {
			$effective = $this->capture( $binding, $candidate['key'], $at );
			$state = $effective->state();
			// Nothing here (or not yet / no longer published): the next, wider rule may apply.
			if ( in_array( $state, [ 'absent', 'inherit', 'unavailable' ], true ) ) { continue; }
			// Staff switched promises off for this scope: no wider rule may override that.
			if ( 'assigned' !== $state ) { return null; }

			// The agreed reference names the exact published version: `promise:<scope>:<version uuid>`.
			$version = $effective->version_uuid();
			if ( null === $version ) { return null; }
			$zone = ( $this->site_timezone )();
			$days = $this->calculator->window( $binding, $effective->policy(), $effective->calendars(), $at, ( $this->runtime )(), $zone );
			if ( null === $days ) { return null; }

			return PromiseDisplay::window( $days['from'], $days['to'], $zone->getName(), self::REFERENCE_PREFIX . $candidate['scope'] . ':' . $version );
		}

		return null;
	}

	private function configuration(): ?array {
		if ( ! $this->configuration_read ) { $this->configuration = $this->source->configuration(); $this->configuration_read = true; }

		return $this->configuration;
	}

	private function capture( PromiseSiteBinding $binding, array $key, RuleTime $at ): PromiseEffectiveAssignment {
		$memo = json_encode( $key, JSON_THROW_ON_ERROR ) . '@' . $at->sql();

		return $this->captures[ $memo ] ??= $this->source->capture( $binding, $key, $at );
	}

	private static function epoch_microseconds( \DateTimeImmutable $at ): int {
		$utc = $at->setTimezone( new \DateTimeZone( 'UTC' ) );

		return ( (int) $utc->format( 'U' ) ) * 1000000 + (int) $utc->format( 'u' );
	}
}
