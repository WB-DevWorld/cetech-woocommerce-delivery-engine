<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Report;

use CetechDeliveryEngine\Application\Report\DeliveryReport;
use CetechDeliveryEngine\Application\Report\DeliveryReportLine;
use CetechDeliveryEngine\Domain\Report\DeliveryMoney;
use CetechDeliveryEngine\Domain\Report\DeliveryTiming;
use CetechDeliveryEngine\Domain\Report\ReportPeriod;
use CetechDeliveryEngine\Presentation\Admin\Report\DeliveryReportFigures;
use CetechDeliveryEngine\Presentation\Admin\Report\DeliveryReportView;
use PHPUnit\Framework\TestCase;

/**
 * What the page says first. In processes of its own, for the same reason as DeliveryReportSheetTest.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class DeliveryReportViewTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		require_once __DIR__ . '/report-function-stubs.php';
	}

	public function test_a_quiet_period_shows_what_is_not_known_and_nothing_to_do(): void {
		$text = self::text( self::report( new DeliveryMoney() ), true );

		self::assertStringContainsString( 'Late deliveries No data yet No delivery with a promised day was due yet.', $text );
		self::assertStringContainsString( 'Delivery income No data yet No payment is recorded yet.', $text );
		self::assertStringNotContainsString( 'Worth a look', $text );
		self::assertStringNotContainsString( 'without a delivery or a pickup', $text );
	}

	public function test_late_deliveries_are_shown_out_of_all_that_were_due_and_what_is_open_is_named(): void {
		$report                                          = self::report( new DeliveryMoney() );
		$report->timing[ DeliveryTiming::Overdue->value ] = 1;
		$report->timing[ DeliveryTiming::OnTime->value ]  = 3;
		$report->sent                                    = 4;
		$report->with_delivery                           = 4;
		$report->with_neither                            = 1;
		$text = self::text( $report, false );

		self::assertStringContainsString( '4 with a delivery 0 with a pickup 1 without a delivery or a pickup', $text );
		self::assertStringContainsString( 'Late deliveries 1 of 4 (25%) 3 on time', $text );
		self::assertStringContainsString( 'Failed deliveries 0 of 4 (0%) No failed attempt was recorded.', $text );
		self::assertStringContainsString( 'Worth a look 1 delivery is past its promised day', $text );
	}

	public function test_currencies_stand_apart_and_money_needs_the_right_to_see_it(): void {
		$cedis                  = new DeliveryMoney();
		$cedis->paid_orders     = 1;
		$cedis->charged         = 50.0;
		$cedis->unclear_refunds = 30.0;
		$dollars                = new DeliveryMoney();
		$dollars->paid_orders   = 1;
		$dollars->charged       = 4.37;
		$dollars->not_paid      = 2.5;
		$report                 = self::report( $cedis );
		$report->money['USD']   = $dollars;

		$text = self::text( $report, true );
		self::assertMatchesRegularExpression( '/What GHS USD Delivery income .*?50\.00 (USD )?\S*4\.37/', $text );
		self::assertMatchesRegularExpression( '/30\.00\S* was refunded without saying what for/', $text );
		self::assertMatchesRegularExpression( '/2\.50\S* not paid yet/', $text );
		self::assertStringNotContainsString( '54.37', $text );

		$without = self::text( $report, false );
		foreach ( [ '50.00', '4.37', '30.00', 'GHS' ] as $money ) {
			self::assertStringNotContainsString( $money, $without );
		}
	}

	public function test_the_verdict_says_better_or_worse_only_with_enough_deliveries(): void {
		$now    = self::judged( 6, 4 );
		$before = self::judged( 2, 8 );

		$text = self::text( $now, false, $before );
		self::assertStringStartsWith( 'More than half of the deliveries were late. That is worse than the period before. 1 point below is worth a look.', $text );
		self::assertStringContainsString( 'Period before: 2 of 10 (20%)', $text );
		self::assertStringContainsString( 'That is better than the period before.', self::text( $before, false, $now ) );
		self::assertStringContainsString( 'That is about the same as the period before.', self::text( $now, false, $now ) );
		self::assertStringNotContainsString( 'That is', self::text( $now, false, self::judged( 2, 7 ) ) );
		self::assertStringNotContainsString( 'Period before', self::text( $now, false ) );
	}

	public function test_the_verdict_never_calls_unknown_good(): void {
		self::assertStringStartsWith( 'It is not known yet whether these deliveries were on time. Nothing in this report is waiting for you.', self::text( self::judged( 0, 0 ), false ) );
		self::assertStringStartsWith( 'Every delivery that was due came on time.', self::text( self::judged( 0, 1 ), false ) );
		self::assertStringStartsWith( 'Every delivery that was due was late.', self::text( self::judged( 1, 0 ), false ) );
		self::assertStringStartsWith( 'Half of the deliveries were late.', self::text( self::judged( 1, 1 ), false ) );
		self::assertStringStartsWith( 'Most deliveries came on time.', self::text( self::judged( 1, 2 ), false ) );
	}

	public function test_the_orders_behind_a_point_are_named_and_a_long_list_is_cut(): void {
		$report                 = self::judged( 12, 0 );
		$report->overdue_orders = range( 101, 112 );
		$text                   = self::text( $report, false );

		self::assertStringContainsString( 'Order 101 ', $text );
		self::assertStringContainsString( 'Order 110 and 2 more', $text );
		self::assertStringNotContainsString( 'Order 111', $text );
	}

	private static function judged( int $overdue, int $on_time ): DeliveryReport {
		$report                                          = self::report( new DeliveryMoney() );
		$report->timing[ DeliveryTiming::Overdue->value ] = $overdue;
		$report->timing[ DeliveryTiming::OnTime->value ]  = $on_time;

		return $report;
	}

	private static function report( DeliveryMoney $money ): DeliveryReport {
		$period = ReportPeriod::between( '2026-12-01', '2026-12-31', new \DateTimeZone( 'UTC' ) );
		self::assertNotNull( $period );
		$report          = new DeliveryReport( $period );
		$report->lines[] = new DeliveryReportLine( 7, '2026-12-05', 'completed', 'GHS', $money );
		$report->money   = [ 'GHS' => $money ];

		return $report;
	}

	private static function text( DeliveryReport $report, bool $with_money, ?DeliveryReport $before = null ): string {
		ob_start();
		( new DeliveryReportView( new DeliveryReportFigures() ) )->render( $report, $with_money, $before );

		return trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( strip_tags( str_replace( '<', ' <', (string) ob_get_clean() ) ), ENT_QUOTES, 'UTF-8' ) ) );
	}
}
