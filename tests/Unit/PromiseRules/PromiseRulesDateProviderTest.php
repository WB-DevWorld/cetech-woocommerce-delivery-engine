<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseRules;

use CetechDeliveryEngine\Application\PromiseDates\{PromiseDateRangeFormatter, PromiseDateRequest, PromiseDisplay};
use CetechDeliveryEngine\Application\PromiseRules\{PromiseRuleKeys, PromiseRuleSource, PromiseRulesDateProvider, PromiseRuleWindowCalculator};
use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\{PromiseEffectiveAssignment, PromiseSiteBinding};
use CetechDeliveryEngine\Integrations\ServicePromise\NativePromiseRuntimeCapture;
use CetechDeliveryEngine\Tests\Support\PromiseRules\PromiseRulesFixtures as R;
use PHPUnit\Framework\TestCase;

/** PromiseRulesDateProvider (lane L2a deliverable 2, DE-PROMISE-*). */
final class PromiseRulesDateProviderTest extends TestCase {
	/** @param array<string, PromiseEffectiveAssignment|\Throwable> $by_scope keyed `site-wide` / `offer` */
	private function source( array $by_scope, ?array $configuration = null, bool $configured = true ): PromiseRuleSource {
		return new class( $by_scope, $configured ? ( $configuration ?? [ 'binding' => R::binding(), 'registry' => R::registry() ] ) : null ) implements PromiseRuleSource {
			public int $configuration_reads = 0;
			/** @var list<string> */
			public array $captures = [];
			public int $sessions = 0;
			public function __construct( public array $by_scope, private ?array $configuration ) {}
			public function configuration(): ?array { ++$this->configuration_reads; return $this->configuration; }
			public function capture_all( PromiseSiteBinding $binding, array $keys, RuleTime $at ): array {
				++$this->sessions; $out = [];
				foreach ( $keys as $key ) {
					$scope = PromiseRuleKeys::site_wide() === $key ? 'site-wide' : 'offer'; $this->captures[] = $scope . '@' . $at->sql();
					$answer = $this->by_scope[ $scope ] ?? R::state( $key, 'absent', $at->sql() );
					if ( $answer instanceof \Throwable ) { throw $answer; }
					$out[] = $answer;
				}
				return $out;
			}
		};
	}

	private function provider( PromiseRuleSource $source, bool $enabled = true, string $zone = 'Europe/London' ): PromiseRulesDateProvider {
		return new PromiseRulesDateProvider( $source, static fn(): bool => $enabled, static fn(): \DateTimeZone => new \DateTimeZone( $zone ), static fn(): array => ( new NativePromiseRuntimeCapture() )->capture() );
	}

	private static function request( ?int $offer = R::OFFER, string $at = R::MONDAY_MORNING, string $choice = PromiseDateRequest::CHOICE_DELIVERY ): PromiseDateRequest {
		return new PromiseDateRequest( 41, 0, $choice, $offer, 5, 8, 'in_warehouse', new \DateTimeImmutable( $at, new \DateTimeZone( 'UTC' ) ) );
	}

	private static function site_wide( int $min = 2, int $max = 4 ): PromiseEffectiveAssignment {
		return R::assigned( PromiseRuleKeys::site_wide(), R::policy( PromiseRuleKeys::site_wide(), $min, $max ) );
	}

	public function test_switch_off_reads_nothing_and_keeps_the_m2_duration(): void {
		$source = $this->source( [ 'site-wide' => self::site_wide() ] );
		self::assertNull( $this->provider( $source, false )->promise_for( self::request() ) );
		self::assertSame( 0, $source->configuration_reads ); self::assertSame( [], $source->captures );
	}

	public function test_site_wide_rule_gives_dates_in_the_site_time_zone(): void {
		$source = $this->source( [ 'site-wide' => self::site_wide() ] );
		$promise = $this->provider( $source )->promise_for( self::request( R::UNMAPPED_OFFER ) );
		self::assertInstanceOf( PromiseDisplay::class, $promise );
		// Monday 30 November before the 14:00 cut-off, 2-4 working days.
		self::assertSame( [ '2026-12-02', '2026-12-04', 'Europe/London' ], [ $promise->from_date, $promise->to_date, $promise->timezone ] );
		self::assertSame( 'promise:site:' . R::version_uuid( R::policy( PromiseRuleKeys::site_wide(), 2, 4 ) ), $promise->rule_reference );
		self::assertMatchesRegularExpression( '/\Apromise:site:[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-8[0-9a-f]{3}-[0-9a-f]{12}\z/', $promise->rule_reference );
		self::assertSame( 'Delivery between Wed 2 Dec and Fri 4 Dec', ( new PromiseDateRangeFormatter( static fn(): \DateTimeImmutable => new \DateTimeImmutable( '2026-11-30' ) ) )->format( $promise ) );
		self::assertSame( [ 'offer@2026-11-30 10:00:00.000000', 'site-wide@2026-11-30 10:00:00.000000' ], $source->captures ); self::assertSame( 1, $source->sessions );
	}

	public function test_cut_off_weekends_and_closed_days_come_from_the_rule_calendar(): void {
		$provider = $this->provider( $this->source( [ 'site-wide' => self::site_wide() ] ) );
		$after = $provider->promise_for( self::request( null, R::MONDAY_AFTER_CUTOFF ) );
		self::assertSame( [ '2026-12-03', '2026-12-07' ], [ $after->from_date, $after->to_date ] );
		$christmas = $provider->promise_for( self::request( null, '2026-12-22 10:00:00.000000' ) );
		self::assertSame( [ '2026-12-24', '2026-12-29' ], [ $christmas->from_date, $christmas->to_date ] );
	}

	public function test_the_delivery_option_rule_wins_over_the_site_wide_rule(): void {
		$own = R::assigned( R::offer_key(), R::policy( R::offer_key(), 1, 1 ) );
		$source = $this->source( [ 'offer' => $own, 'site-wide' => self::site_wide() ] );
		$promise = $this->provider( $source )->promise_for( self::request() );
		self::assertSame( [ '2026-12-01', '2026-12-01' ], [ $promise->from_date, $promise->to_date ] ); self::assertTrue( $promise->is_single_day() );
		self::assertSame( 'promise:offer-12:' . R::version_uuid( R::policy( R::offer_key(), 1, 1 ) ), $promise->rule_reference );
		self::assertSame( 1, $source->sessions );
	}

	public function test_absent_inherited_or_not_yet_published_option_rule_falls_back_to_site_wide(): void {
		foreach ( [ 'absent', 'inherit', 'unavailable' ] as $state ) {
			$source = $this->source( [ 'offer' => R::state( R::offer_key(), $state ), 'site-wide' => self::site_wide() ] );
			$promise = $this->provider( $source )->promise_for( self::request() );
			self::assertSame( '2026-12-04', $promise?->to_date, $state ); self::assertSame( [ 'offer@2026-11-30 10:00:00.000000', 'site-wide@2026-11-30 10:00:00.000000' ], $source->captures, $state );
		}
	}

	public function test_a_disabled_option_rule_is_not_overridden_by_the_site_wide_rule(): void {
		$source = $this->source( [ 'offer' => R::state( R::offer_key(), 'disabled' ), 'site-wide' => self::site_wide() ] );
		self::assertNull( $this->provider( $source )->promise_for( self::request() ) ); self::assertSame( 1, $source->sessions );
	}

	public function test_no_rule_no_configuration_or_pickup_returns_null(): void {
		self::assertNull( $this->provider( $this->source( [] ) )->promise_for( self::request() ) );
		$unconfigured = $this->source( [ 'site-wide' => self::site_wide() ], null, false );
		self::assertNull( $this->provider( $unconfigured )->promise_for( self::request() ) ); self::assertSame( [], $unconfigured->captures );
		$pickup = $this->source( [ 'site-wide' => self::site_wide() ] );
		self::assertNull( $this->provider( $pickup )->promise_for( self::request( R::PICKUP_OFFER, R::MONDAY_MORNING, PromiseDateRequest::CHOICE_STORE_PICKUP ) ) ); self::assertSame( 0, $pickup->configuration_reads );
	}

	public function test_capacity_payment_relative_or_ineligible_rules_return_null(): void {
		$key = PromiseRuleKeys::site_wide();
		$capacity = R::policy( $key, 2, 4, [ 'capacity_mode' => 'required', 'capacity_source' => [ 'format_version' => 1, 'site_id' => R::SITE_KEY, 'source_id' => 'test-capacity', 'version' => 1, 'digest' => hash( 'sha256', 'test-capacity' ) ] ] );
		$relative = R::policy( $key, 2, 4, [ 'anchor' => 'payment_confirmed', 'cutoff' => null, 'late_payment_rule' => 'relative_after_payment' ] );
		$rejecting = R::policy( $key, 2, 4, [ 'cutoff' => [ 'kind' => 'local_time', 'calendar' => R::calendar()->reference()->private_facts(), 'time' => '14:00', 'missed_window_rule' => 'reject' ] ] );
		foreach ( [ 'capacity' => [ $capacity, R::MONDAY_MORNING ], 'payment' => [ $relative, R::MONDAY_MORNING ], 'rejected after cut-off' => [ $rejecting, R::MONDAY_AFTER_CUTOFF ] ] as $label => [ $policy, $at ] ) {
			self::assertNull( $this->provider( $this->source( [ 'site-wide' => R::assigned( $key, $policy, null, $at ) ] ) )->promise_for( self::request( null, $at ) ), $label );
		}
		// The calendar's time-zone data must be the runtime's: other data is a changed source.
		$stale = R::policy( $key, 2, 4 );
		$calendar = \CetechDeliveryEngine\Domain\ServicePromise\BusinessCalendarVersion::from_array( [ 'tzdata_version' => 'older-data' ] + R::calendar()->private_facts() );
		$current = new PromiseEffectiveAssignment( 'assigned', R::assigned( $key, $stale )->assignment(), $stale, [ R::calendar() ], RuleTime::parse( R::MONDAY_MORNING ), R::version_uuid( $stale ) );
		self::assertNotNull( $this->provider( $this->source( [ 'site-wide' => $current ] ) )->promise_for( self::request( null ) ), 'control' );
		self::assertNull( $this->provider( $this->source( [ 'site-wide' => new PromiseEffectiveAssignment( 'assigned', R::assigned( $key, $stale )->assignment(), $stale, [ $calendar ], RuleTime::parse( R::MONDAY_MORNING ), R::version_uuid( $stale ) ) ] ) )->promise_for( self::request( null ) ) );
	}

	public function test_an_assigned_rule_without_its_version_identity_gives_no_promise(): void {
		$key = PromiseRuleKeys::site_wide(); $policy = R::policy( $key, 2, 4 );
		$anonymous = new PromiseEffectiveAssignment( 'assigned', R::assigned( $key, $policy )->assignment(), $policy, [ R::calendar() ], RuleTime::parse( R::MONDAY_MORNING ) );
		self::assertNull( $this->provider( $this->source( [ 'site-wide' => $anonymous ] ) )->promise_for( self::request( null ) ) );
		$this->expectException( \InvalidArgumentException::class ); new PromiseEffectiveAssignment( 'assigned', R::assigned( $key, $policy )->assignment(), $policy, [], RuleTime::parse( R::MONDAY_MORNING ), 'not-a-uuid' );
	}

	public function test_unreadable_storage_never_throws_and_is_not_retried_in_the_same_request(): void {
		$source = $this->source( [ 'offer' => new \RuntimeException( 'storage down' ) ] ); $provider = $this->provider( $source );
		self::assertNull( $provider->promise_for( self::request() ) ); self::assertNull( $provider->promise_for( self::request() ) );
		self::assertSame( 1, $source->sessions );
		// Other Delivery Options, other facts and later minutes in the same request never retry it.
		foreach ( [ self::request( R::UNMAPPED_OFFER ), self::request( null ), self::request( R::OFFER, '2026-11-30 11:30:00.000000' ), new PromiseDateRequest( 41, 0, PromiseDateRequest::CHOICE_DELIVERY, R::OFFER, 9, 8, 'in_store', new \DateTimeImmutable( R::MONDAY_MORNING, new \DateTimeZone( 'UTC' ) ) ) ] as $request ) {
			self::assertNull( $provider->promise_for( $request ) );
		}
		self::assertSame( 1, $source->sessions ); self::assertSame( 1, $source->configuration_reads );
		$throwing = $this->provider( $this->source( [ 'site-wide' => self::site_wide() ] ), true, 'Not/AZone' );
		self::assertNull( $throwing->promise_for( self::request() ) );
	}

	public function test_one_storage_session_per_request_shared_by_every_offer_and_minute(): void {
		$source = $this->source( [ 'site-wide' => self::site_wide() ] ); $provider = $this->provider( $source );
		$first = $provider->promise_for( self::request( R::OFFER, '2026-11-30 10:00:05.000000' ) );
		for ( $i = 0; $i < 20; ++$i ) { self::assertSame( $first, $provider->promise_for( self::request( R::OFFER, '2026-11-30 10:00:59.999999' ) ) ); }
		$provider->promise_for( self::request( R::UNMAPPED_OFFER, '2026-11-30 10:00:30.000000' ) );
		// Eligibility is judged at the first ask's exact instant, not its minute.
		self::assertSame( [ 'offer@2026-11-30 10:00:05.000000', 'site-wide@2026-11-30 10:00:05.000000' ], $source->captures );
		self::assertSame( 1, $source->configuration_reads );
		$later = $provider->promise_for( self::request( R::OFFER, '2026-11-30 15:01:00.000000' ) );
		self::assertSame( 1, $source->sessions, 'A later minute reuses the request capture.' ); self::assertSame( '2026-12-03', $later?->from_date, 'Each ask still calculates at its own minute.' );
	}

	public function test_minute_truncation_never_moves_a_cut_off_decision(): void {
		$provider = $this->provider( $this->source( [ 'site-wide' => self::site_wide() ] ) );
		self::assertSame( '2026-12-02', $provider->promise_for( self::request( null, '2026-11-30 13:59:59.999999' ) )?->from_date );
		self::assertSame( '2026-12-03', $provider->promise_for( self::request( null, '2026-11-30 14:00:00.000000' ) )?->from_date );
		self::assertSame( '2026-12-03', $provider->promise_for( self::request( null, '2026-11-30 14:00:59.000000' ) )?->from_date );
	}

	public function test_days_are_site_time_zone_calendar_days_and_midnight_starts_its_day(): void {
		self::assertSame( '2026-12-02', PromiseRuleWindowCalculator::day( RuleTime::parse( '2026-12-02 10:00:00.000000' ), new \DateTimeZone( 'Europe/London' ) ) );
		self::assertSame( '2026-12-03', PromiseRuleWindowCalculator::day( RuleTime::parse( '2026-12-02 10:30:00.000000' ), new \DateTimeZone( 'Pacific/Kiritimati' ) ) );
		self::assertSame( '2026-12-03', PromiseRuleWindowCalculator::day( RuleTime::parse( '2026-12-02 10:00:00.000000' ), new \DateTimeZone( 'Pacific/Kiritimati' ) ) );
		self::assertSame( '2026-12-02', PromiseRuleWindowCalculator::day( RuleTime::parse( '2026-12-02 00:00:00.000000' ), new \DateTimeZone( 'UTC' ) ) );
		self::assertSame( '2026-12-01', PromiseRuleWindowCalculator::day( RuleTime::parse( '2026-12-01 23:59:59.999999' ), new \DateTimeZone( 'UTC' ) ) );
		self::assertSame( '2026-12-02', PromiseRuleWindowCalculator::day( RuleTime::parse( '2026-12-02 00:00:00.000001' ), new \DateTimeZone( 'UTC' ) ) );
		self::assertSame( '2026-12-01', PromiseRuleWindowCalculator::day( RuleTime::parse( '2026-12-01 23:00:00.000000' ), new \DateTimeZone( '+00:00' ) ) );
		$promise = $this->provider( $this->source( [ 'site-wide' => self::site_wide() ] ), true, '+00:00' )->promise_for( self::request( null ) );
		self::assertSame( '+00:00', $promise?->timezone );
	}

	public function test_minute_rules_end_at_midnight_on_the_day_the_work_ends(): void {
		self::assertSame( '2026-12-01', PromiseRuleWindowCalculator::day( RuleTime::parse( '2026-12-02 00:00:00.000000' ), new \DateTimeZone( 'UTC' ), true ) );
		self::assertSame( '2026-12-02', PromiseRuleWindowCalculator::day( RuleTime::parse( '2026-12-02 00:00:00.000001' ), new \DateTimeZone( 'UTC' ), true ) );
		$key = PromiseRuleKeys::site_wide(); $zone = new \DateTimeZone( 'Europe/London' ); $runtime = ( new NativePromiseRuntimeCapture() )->capture();
		$minutes = static function ( array $openings, int $amount ) use ( $key ): array {
			$weekly = []; foreach ( \CetechDeliveryEngine\Domain\ServicePromise\BusinessCalendarVersion::WEEKDAYS as $day ) { $weekly[ $day ] = in_array( $day, [ 'sat', 'sun' ], true ) ? [] : $openings; }
			$calendar = \CetechDeliveryEngine\Domain\ServicePromise\BusinessCalendarVersion::from_array( [ 'weekly_openings' => $weekly ] + R::calendar()->private_facts() );
			$facts = R::policy( $key, $amount, $amount, [ 'cutoff' => null ], $calendar )->private_facts(); $facts['graph']['components'][0]['duration']['unit'] = 'business_minutes';
			return [ \CetechDeliveryEngine\Domain\ServicePromise\ServicePromisePolicy::from_array( $facts ), $calendar ];
		};
		// An evening shift to 24:00: work from Monday 20:00 for 240 minutes ends at Monday's close, so the
		// window starts on Monday. (It ends on Tuesday: an order a few minutes later, still within the
		// calculation's admission window, finishes in Tuesday's shift.)
		[ $policy, $calendar ] = $minutes( [ [ 'open' => '18:00', 'close' => '24:00' ] ], 240 );
		self::assertSame( [ 'from' => '2026-11-30', 'to' => '2026-12-01' ], ( new PromiseRuleWindowCalculator() )->window( R::binding(), $policy, [ $calendar ], RuleTime::parse( '2026-11-30 20:00:00.000000' ), $runtime, $zone ) );
		// Whole-day openings: Friday 12:00 plus 720 minutes ends at Friday 24:00, a Friday, never the closed
		// Saturday; a few minutes later it runs past the weekend into Monday.
		[ $policy, $calendar ] = $minutes( [ [ 'open' => '00:00', 'close' => '24:00' ] ], 720 );
		self::assertSame( [ 'from' => '2026-12-04', 'to' => '2026-12-07' ], ( new PromiseRuleWindowCalculator() )->window( R::binding(), $policy, [ $calendar ], RuleTime::parse( '2026-12-04 12:00:00.000000' ), $runtime, $zone ) );
	}

	public function test_a_long_lived_process_reads_the_rules_again_after_a_minute(): void {
		$source = $this->source( [ 'site-wide' => self::site_wide() ] ); $now = 1000.0;
		$provider = new PromiseRulesDateProvider( $source, static fn(): bool => true, static fn(): \DateTimeZone => new \DateTimeZone( 'Europe/London' ), static fn(): array => ( new NativePromiseRuntimeCapture() )->capture(), new PromiseRuleWindowCalculator(), static function () use ( &$now ): float { return $now; } );
		self::assertSame( '2026-12-04', $provider->promise_for( self::request() )?->to_date );
		$source->by_scope = [ 'site-wide' => self::site_wide( 1, 1 ) ]; $now += PromiseRulesDateProvider::MAX_AGE_SECONDS;
		self::assertSame( '2026-12-04', $provider->promise_for( self::request() )?->to_date ); self::assertSame( 1, $source->sessions );
		$now += 0.5;
		self::assertSame( '2026-12-01', $provider->promise_for( self::request() )?->to_date ); self::assertSame( [ 2, 2 ], [ $source->sessions, $source->configuration_reads ] );
		// A failed read is retried after the same time, not remembered for the life of the process.
		$source->by_scope = [ 'offer' => new \RuntimeException( 'storage down' ) ]; $now += 61;
		self::assertNull( $provider->promise_for( self::request() ) ); self::assertNull( $provider->promise_for( self::request() ) ); self::assertSame( 3, $source->sessions );
		$source->by_scope = [ 'site-wide' => self::site_wide() ]; $now += 61;
		self::assertSame( '2026-12-04', $provider->promise_for( self::request() )?->to_date );
	}

	public function test_the_snapshot_shape_round_trips_for_the_order_freeze(): void {
		$promise = $this->provider( $this->source( [ 'site-wide' => self::site_wide() ] ) )->promise_for( self::request( null ) );
		self::assertEquals( $promise, PromiseDisplay::from_array( $promise->to_array() ) );
		self::assertSame( [ 'format', 'from', 'to', 'timezone', 'rule' ], array_keys( $promise->to_array() ) );
		self::assertStringNotContainsString( 'origin', json_encode( $promise->to_array(), JSON_THROW_ON_ERROR ) );
	}

	public function test_only_rules_of_options_in_use_are_read_at_first_and_another_one_when_it_is_asked_for(): void {
		$own = R::assigned( R::offer_key(), R::policy( R::offer_key(), 1, 1 ) );
		$source = $this->source( [ 'offer' => $own, 'site-wide' => self::site_wide() ] );
		$provider = new PromiseRulesDateProvider( $source, static fn(): bool => true, static fn(): \DateTimeZone => new \DateTimeZone( 'Europe/London' ), static fn(): array => ( new NativePromiseRuntimeCapture() )->capture(), in_use: static fn(): array => [] );
		self::assertSame( '2026-12-02', $provider->promise_for( self::request( R::UNMAPPED_OFFER ) )->from_date );
		self::assertSame( [ 'site-wide@2026-11-30 10:00:00.000000' ], $source->captures );
		self::assertSame( '2026-12-01', $provider->promise_for( self::request() )->from_date, 'An older cart keeps the date of an option that is switched off.' );
		self::assertCount( 2, $source->captures );
	}
}
