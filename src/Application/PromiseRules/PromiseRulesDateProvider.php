<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\PromiseRules;

use CetechDeliveryEngine\Application\PromiseDates\{PromiseDateProvider, PromiseDateRequest, PromiseDisplay};
use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\{PromiseEffectiveAssignment, PromiseSiteBinding};
use CetechDeliveryEngine\Integrations\ServicePromise\PromiseNativeServiceRegistry;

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
 * - Lead time per Delivery Area and fulfilment availability: a format 2 rule's most specific
 *   variant applies (ServicePromisePolicy::for_destination()).
 * - Cached per request: one answer per Delivery Option, destination facts and minute, and ONE
 *   storage session per request (lead's decision 3). The first ask reads every key the request
 *   could need: the site-wide key and the doorstep key of every Delivery Option that is switched
 *   on. Later asks reuse that capture. An option that is switched off can still be asked for by an
 *   older cart or order; its rule is then read by itself. Eligibility (effective dates, publication) is judged at the
 *   exact instant of the first ask, not its minute; the window is calculated at each ask's minute.
 * - Customer reads take no row locks (PromiseVersionReadService::read_assignments()).
 * - A failed or unreadable read is remembered for the rest of the request: no other Delivery
 *   Option, fact or minute retries it.
 * - A process that lives longer than MAX_AGE_SECONDS (CLI, queue runner) reads the rules again, so
 *   it sees rules published after it started. The age is elapsed time, not the asked instant.
 */
final class PromiseRulesDateProvider implements PromiseDateProvider {

	public const REFERENCE_PREFIX = 'promise:';
	public const MAX_ANSWERS = 512;
	public const MAX_AGE_SECONDS = 60;

	/** @var array<string, PromiseDisplay|null> */
	private array $answers = [];
	/** @var array<string, PromiseEffectiveAssignment>|null Every candidate key, captured once. */
	private ?array $captures = null;
	private bool $captures_failed = false;
	private ?array $configuration = null;
	private bool $configuration_read = false;
	private ?float $read_at = null;
	private \Closure $enabled;
	private \Closure $site_timezone;
	private \Closure $runtime;
	private \Closure $elapsed;
	private ?\Closure $in_use;

	/**
	 * @param callable(): bool          $enabled       The `enable_promised_dates` switch.
	 * @param callable(): \DateTimeZone $site_timezone The WordPress site time zone.
	 * @param callable(): array         $runtime       The process runtime identity (NativePromiseRuntimeCapture).
	 * @param (callable(): float)|null  $elapsed       Only for tests; seconds on a clock that never goes back.
	 * @param (callable(): list<int>)|null $in_use     Delivery Options that are switched on; null reads every rule at once.
	 */
	public function __construct( private PromiseRuleSource $source, callable $enabled, callable $site_timezone, callable $runtime, private PromiseRuleWindowCalculator $calculator = new PromiseRuleWindowCalculator(), ?callable $elapsed = null, ?callable $in_use = null ) {
		$this->enabled = \Closure::fromCallable( $enabled );
		$this->site_timezone = \Closure::fromCallable( $site_timezone );
		$this->runtime = \Closure::fromCallable( $runtime );
		$this->elapsed = \Closure::fromCallable( $elapsed ?? static fn(): float => hrtime( true ) / 1e9 );
		$this->in_use = null === $in_use ? null : \Closure::fromCallable( $in_use );
	}

	public function promise_for( PromiseDateRequest $request ): ?PromiseDisplay {
		try {
			if ( true !== ( $this->enabled )() || $request->is_pickup() ) { return null; }
			// Cut-offs and openings are whole minutes, so the minute decides admission exactly.
			$exact = RuleTime::from_epoch_microseconds( self::epoch_microseconds( $request->at ) );
			$at = RuleTime::from_epoch_microseconds( intdiv( $exact->epoch_microseconds(), 60000000 ) * 60000000 );
			$memo = implode( '|', [ $request->delivery_offer_id ?? 0, $request->destination_zone_id ?? 0, $request->logistics_profile_id ?? 0, $request->fulfilment_availability ?? '', $at->sql() ] );
		} catch ( \Throwable ) {
			return null;
		}
		$this->forget_old_rules();
		if ( array_key_exists( $memo, $this->answers ) ) { return $this->answers[ $memo ]; }
		// A failed read is remembered too, so one page never retries an unreadable store.
		try { $answer = $this->resolve( $request, $at, $exact ); } catch ( \Throwable ) { $answer = null; }
		// Bounded for long-lived processes (CLI, queues); a web request never comes near it.
		if ( count( $this->answers ) >= self::MAX_ANSWERS ) { $this->answers = []; }

		return $this->answers[ $memo ] = $answer;
	}

	/** $at is the minute the window is calculated for; $exact is the instant rule eligibility is judged at. */
	private function resolve( PromiseDateRequest $request, RuleTime $at, RuleTime $exact ): ?PromiseDisplay {
		$configuration = $this->configuration();
		if ( null === $configuration ) { return null; }
		$binding = $configuration['binding'];

		foreach ( PromiseRuleKeys::candidates( $configuration['registry'], $request->delivery_offer_id ) as $candidate ) {
			$effective = $this->capture( $binding, $configuration['registry'], $candidate['key'], $exact );
			$state = $effective->state();
			// Nothing here (or not yet / no longer published): the next, wider rule may apply.
			if ( in_array( $state, [ 'absent', 'inherit', 'unavailable' ], true ) ) { continue; }
			// Staff switched promises off for this scope: no wider rule may override that.
			if ( 'assigned' !== $state ) { return null; }

			// The agreed reference names the exact published version: `promise:<scope>:<version uuid>`.
			$version = $effective->version_uuid();
			if ( null === $version ) { return null; }
			$zone = ( $this->site_timezone )();
			$policy = $effective->policy()->for_destination( $request->destination_zone_id, $request->fulfilment_availability );
			$days = $this->calculator->window( $binding, $policy, $effective->calendars(), $at, ( $this->runtime )(), $zone, $request->destination_zone_id );
			if ( null === $days ) { return null; }

			return PromiseDisplay::window( $days['from'], $days['to'], $zone->getName(), self::REFERENCE_PREFIX . $candidate['scope'] . ':' . $version );
		}

		return null;
	}

	private function forget_old_rules(): void {
		$now = ( $this->elapsed )();
		if ( null !== $this->read_at && $now - $this->read_at <= self::MAX_AGE_SECONDS ) { return; }
		$this->answers = []; $this->captures = null; $this->captures_failed = false; $this->configuration = null; $this->configuration_read = false;
		$this->read_at = $now;
	}

	private function configuration(): ?array {
		if ( ! $this->configuration_read ) { $this->configuration = $this->source->configuration(); $this->configuration_read = true; }

		return $this->configuration;
	}

	private function capture( PromiseSiteBinding $binding, PromiseNativeServiceRegistry $registry, array $key, RuleTime $at ): PromiseEffectiveAssignment {
		if ( null === $this->captures ) {
			if ( $this->captures_failed ) { throw new \RuntimeException( 'Promise rules are unreadable in this request.' ); }
			try {
				$map = $this->read( $binding, null === $this->in_use ? PromiseRuleKeys::all( $registry ) : PromiseRuleKeys::in_use( $registry, ( $this->in_use )() ), $at );
				$this->captures = $map;
			} catch ( \Throwable $error ) {
				$this->captures_failed = true;
				throw $error;
			}
		}

		$memo = self::key_memo( $key );
		if ( ! isset( $this->captures[ $memo ] ) ) {
			if ( $this->captures_failed ) { throw new \RuntimeException( 'Promise rules are unreadable in this request.' ); }
			try { $this->captures += $this->read( $binding, [ $key ], $at ); } catch ( \Throwable $error ) { $this->captures_failed = true; throw $error; }
		}

		return $this->captures[ $memo ];
	}

	/** @return array<string, PromiseEffectiveAssignment> */
	private function read( PromiseSiteBinding $binding, array $keys, RuleTime $at ): array {
		$results = $this->source->capture_all( $binding, $keys, $at );
		if ( ! array_is_list( $results ) || count( $results ) !== count( $keys ) ) { throw new \RuntimeException( 'Incomplete promise rule capture.' ); }
		$map = [];
		foreach ( $keys as $index => $candidate ) {
			if ( ! $results[ $index ] instanceof PromiseEffectiveAssignment ) { throw new \RuntimeException( 'Invalid promise rule capture.' ); }
			$map[ self::key_memo( $candidate ) ] = $results[ $index ];
		}

		return $map;
	}

	private static function key_memo( array $key ): string { return json_encode( $key, JSON_THROW_ON_ERROR ); }

	private static function epoch_microseconds( \DateTimeImmutable $at ): int {
		$utc = $at->setTimezone( new \DateTimeZone( 'UTC' ) );

		return ( (int) $utc->format( 'U' ) ) * 1000000 + (int) $utc->format( 'u' );
	}
}
