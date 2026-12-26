<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseRules;

use CetechDeliveryEngine\Application\PromiseRules\{PromiseRuleKeys, PromiseRuleWindowCalculator};
use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;
use CetechDeliveryEngine\Integrations\PromiseRules\GuidedPromiseRuleMapper;
use CetechDeliveryEngine\Integrations\ServicePromise\NativePromiseRuntimeCapture;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\{PromiseRuleClosure, PromiseRuleDraft, PromiseRuleLeadTime, PromiseRuleScope};
use CetechDeliveryEngine\Tests\Support\PromiseRules\PromiseRulesFixtures as R;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** "Every day, delivered on a working day": Monday to Saturday, cut-off 17:00, and the shop's holidays. */
final class DeliveryDayRuleTest extends TestCase {

	private const MON_TO_SAT = [ 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' ];

	/** @param list<PromiseRuleClosure> $closures */
	private static function draft( int $days = 1, string $unit = PromiseRuleDraft::UNIT_DELIVERY_DAYS, array $closures = [], ?string $cutoff = '17:00', array $variants = [] ): PromiseRuleDraft {
		return new PromiseRuleDraft( 'Next day', PromiseRuleScope::site(), self::MON_TO_SAT, null === $cutoff ? [] : array_fill_keys( self::MON_TO_SAT, $cutoff ), $closures, $unit, new PromiseRuleLeadTime( null, null, $days, $days ), $variants, '2026-11-01 00:00', null, 'Africa/Accra' );
	}

	/** @param list<string> $holidays */
	private static function day( PromiseRuleDraft $draft, string $at, array $holidays = [], ?int $area = null ): ?string {
		$engine = GuidedPromiseRuleMapper::to_engine( $draft, R::SITE_KEY, PromiseRuleKeys::site_wide(), 1 );
		$window = ( new PromiseRuleWindowCalculator( static fn (): array => $holidays ) )->window( R::binding(), $engine['policy']->for_destination( $area, null ), $engine['calendars'], RuleTime::parse( $at . ':00.000000' ), ( new NativePromiseRuntimeCapture() )->capture(), new \DateTimeZone( 'Africa/Accra' ) );
		self::assertSame( $window['from'] ?? null, $window['to'] ?? null );

		return $window['to'] ?? null;
	}

	/** @return iterable<string, array{string, string, list<string>}> */
	public static function next_day_orders(): iterable {
		$new_year = [ '2027-01-01' ];
		yield 'Wednesday 16:59' => [ '2026-12-09 16:59', '2026-12-10', [] ];
		yield 'Wednesday 17:00' => [ '2026-12-09 17:00', '2026-12-11', [] ];
		yield 'Friday 16:59' => [ '2026-12-11 16:59', '2026-12-12', [] ];
		yield 'Friday 17:00' => [ '2026-12-11 17:00', '2026-12-14', [] ];
		yield 'Saturday morning' => [ '2026-12-12 09:00', '2026-12-14', [] ];
		yield 'Saturday evening' => [ '2026-12-12 21:00', '2026-12-14', [] ];
		yield 'Sunday 16:59' => [ '2026-12-13 16:59', '2026-12-14', [] ];
		yield 'Sunday 17:00' => [ '2026-12-13 17:00', '2026-12-15', [] ];
		yield 'day before New Year’s Eve, 17:00' => [ '2026-12-30 17:00', '2027-01-02', $new_year ];
		yield 'New Year’s Eve, before the cut-off' => [ '2026-12-31 10:00', '2027-01-02', $new_year ];
		yield 'New Year’s Eve, after the cut-off' => [ '2026-12-31 18:00', '2027-01-02', $new_year ];
		yield 'New Year’s Day, before the cut-off' => [ '2027-01-01 12:00', '2027-01-02', $new_year ];
		yield 'New Year’s Day, after the cut-off' => [ '2027-01-01 18:00', '2027-01-04', $new_year ];
		yield 'New Year with deliveries' => [ '2026-12-31 10:00', '2027-01-01', [] ];
		yield 'a holiday on a Sunday changes nothing' => [ '2026-12-12 10:00', '2026-12-14', [ '2026-12-13' ] ];
	}

	/** @param list<string> $holidays */
	#[DataProvider( 'next_day_orders' )]
	public function test_next_day_moves_to_the_first_delivery_day( string $at, string $expected, array $holidays ): void {
		self::assertSame( $expected, self::day( self::draft(), $at, $holidays ) );
	}

	public function test_same_day_moves_off_sundays_and_holidays(): void {
		$same = self::draft( 0, cutoff: '15:00' );
		self::assertSame( '2026-12-12', self::day( $same, '2026-12-12 14:59' ) );
		self::assertSame( '2026-12-14', self::day( $same, '2026-12-13 10:00' ) );
		self::assertSame( '2027-01-02', self::day( $same, '2027-01-01 10:00', [ '2027-01-01' ] ) );
	}

	public function test_a_closure_on_the_rule_counts_without_and_beside_the_list(): void {
		$rule = self::draft( closures: [ new PromiseRuleClosure( '2027-01-01', '2027-01-01', '' ) ] );
		self::assertSame( '2027-01-02', self::day( $rule, '2026-12-31 10:00' ) );
		self::assertSame( '2027-01-04', self::day( $rule, '2026-12-31 10:00', [ '2027-01-01', '2027-01-02' ] ) );
	}

	public function test_without_a_cut_off_and_with_an_area_of_its_own(): void {
		self::assertSame( '2026-12-14', self::day( self::draft( cutoff: null ), '2026-12-13 23:59' ) );
		$rule = self::draft( variants: [ new PromiseRuleLeadTime( 5, null, 3, 3 ) ] );
		self::assertSame( '2026-12-14', self::day( $rule, '2026-12-13 10:00' ) );
		self::assertSame( '2026-12-16', self::day( $rule, '2026-12-13 10:00', [], 5 ) );
		self::assertSame( '2026-12-14', self::day( $rule, '2026-12-10 10:00', [], 5 ), 'Three days later is a Sunday.' );
	}

	public function test_the_other_ways_of_counting_keep_their_meaning_and_follow_the_list_too(): void {
		$working = self::draft( unit: PromiseRuleDraft::UNIT_WORKING_DAYS );
		self::assertSame( '2026-12-15', self::day( $working, '2026-12-13 10:00' ) );
		self::assertSame( '2027-01-02', self::day( $working, '2026-12-31 10:00', [ '2027-01-01' ] ) );
		self::assertSame( '2026-12-13', self::day( self::draft( unit: PromiseRuleDraft::UNIT_CALENDAR_DAYS ), '2026-12-12 10:00' ) );
	}

	public function test_a_very_long_holiday_list_never_loses_the_date(): void {
		$days = [];
		for ( $n = 0; $n < 900; ++$n ) {
			$days[] = gmdate( 'Y-m-d', (int) strtotime( '2027-03-01 UTC' ) + $n * 86400 );
		}
		self::assertSame( '2026-12-14', self::day( self::draft(), '2026-12-13 10:00', $days ) );
	}

	public function test_the_rule_reads_back_as_staff_entered_it(): void {
		$draft  = self::draft( closures: [ new PromiseRuleClosure( '2027-01-01', '2027-01-02', '' ) ], variants: [ new PromiseRuleLeadTime( 5, null, 3, 4 ) ] );
		$engine = GuidedPromiseRuleMapper::to_engine( $draft, R::SITE_KEY, PromiseRuleKeys::site_wide(), 1, 'abcdef01' );
		self::assertSame( $engine['calendars'][0]->reference()->calendar_id(), $engine['policy']->calendars()[0]->calendar_id(), 'The screen reads the rule’s own calendar from the first place.' );
		self::assertEquals( $draft, GuidedPromiseRuleMapper::from_engine( $engine['policy'], $engine['calendars'][0], PromiseRuleScope::site() ) );
	}
}
