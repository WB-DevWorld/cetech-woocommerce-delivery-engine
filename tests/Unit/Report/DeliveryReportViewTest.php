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
	}

	public function test_late_deliveries_are_shown_out_of_all_that_were_due_and_what_is_open_is_named(): void {
		$report                                          = self::report( new DeliveryMoney() );
		$report->timing[ DeliveryTiming::Overdue->value ] = 1;
		$report->timing[ DeliveryTiming::OnTime->value ]  = 3;
		$report->sent                                    = 4;
		$text = self::text( $report, false );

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

	private static function report( DeliveryMoney $money ): DeliveryReport {
		$period = ReportPeriod::between( '2026-12-01', '2026-12-31', new \DateTimeZone( 'UTC' ) );
		self::assertNotNull( $period );
		$report          = new DeliveryReport( $period );
		$report->lines[] = new DeliveryReportLine( 7, '2026-12-05', 'completed', 'GHS', $money );
		$report->money   = [ 'GHS' => $money ];

		return $report;
	}

	private static function text( DeliveryReport $report, bool $with_money ): string {
		ob_start();
		( new DeliveryReportView( new DeliveryReportFigures() ) )->render( $report, $with_money );

		return trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( strip_tags( str_replace( '<', ' <', (string) ob_get_clean() ) ), ENT_QUOTES, 'UTF-8' ) ) );
	}
}
