<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Report;

use CetechDeliveryEngine\Application\Report\DeliveryReport;
use CetechDeliveryEngine\Application\Report\DeliveryReportLine;
use CetechDeliveryEngine\Domain\Report\DeliveryMoney;
use CetechDeliveryEngine\Domain\Report\DeliveryTiming;
use CetechDeliveryEngine\Domain\Report\ReportPeriod;
use CetechDeliveryEngine\Presentation\Admin\Report\DeliveryReportFigures;
use CetechDeliveryEngine\Presentation\Admin\Report\DeliveryReportSheet;
use PHPUnit\Framework\TestCase;

/**
 * What staff read and download. In processes of its own, because its doubles of WordPress and
 * WooCommerce functions would change other tests.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class DeliveryReportSheetTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		require_once __DIR__ . '/report-function-stubs.php';
	}

	private static function report(): DeliveryReport {
		$period = ReportPeriod::between( '2026-12-01', '2026-12-31', new \DateTimeZone( 'UTC' ) );
		self::assertNotNull( $period );

		return new DeliveryReport( $period );
	}

	private static function with_an_order( float $charged, float $given_back, int $paid ): DeliveryReport {
		$report            = self::report();
		$money             = new DeliveryMoney();
		$money->paid_orders = $paid;
		$money->charged    = $charged;
		$money->given_back = $given_back;
		$report->lines[]   = new DeliveryReportLine( 7, '2026-12-05', '=evil', 'GHS', $money );
		$report->money     = [ 'GHS' => $money ];

		return $report;
	}

	public function test_what_is_not_known_is_never_shown_as_zero(): void {
		$figures = new DeliveryReportFigures();
		$empty   = self::report();
		$unpaid  = self::with_an_order( 0, 0, 0 );
		foreach ( [ $figures->orders( $empty ), $figures->late( $empty ), $figures->failed( $empty ), $figures->late( $unpaid ), $figures->income( $unpaid, 'GHS' ) ] as $list ) {
			self::assertSame( [ 'No data yet', '' ], [ $list[0]->shown, $list[0]->plain ] );
		}

		$unpaid->sent                                    = 3;
		$unpaid->timing[ DeliveryTiming::OnTime->value ] = 4;
		self::assertSame( [ '0 of 4 (0%)', '0 of 3 (0%)' ], [ $figures->late( $unpaid )[0]->shown, $figures->failed( $unpaid )[0]->shown ], 'A real zero stays a zero.' );
		self::assertSame( '0.00', $figures->income( self::with_an_order( 0, 0, 1 ), 'GHS' )[0]->plain );
	}

	public function test_each_currency_keeps_its_own_amounts(): void {
		$report               = self::with_an_order( 50, 0, 1 );
		$dollars              = new DeliveryMoney();
		$dollars->paid_orders = 1;
		$dollars->charged     = 4.37;
		$report->money['USD'] = $dollars;
		$figures              = new DeliveryReportFigures();
		$text                 = ( new DeliveryReportSheet( $figures ) )->text( DeliveryReportSheet::FIGURES, $report, true );

		self::assertSame( [ '50.00', '4.37' ], [ $figures->income( $report, 'GHS' )[0]->plain, $figures->income( $report, 'USD' )[0]->plain ] );
		self::assertStringContainsString( '50.00,,GHS', $text );
		self::assertStringContainsString( '4.37,,USD', $text );
		self::assertStringNotContainsString( '54.37', $text );
	}

	public function test_both_files_leave_money_out_without_the_right_to_see_it(): void {
		$sheet  = new DeliveryReportSheet( new DeliveryReportFigures() );
		$report = self::with_an_order( 80, 20.5, 1 );
		foreach ( [ DeliveryReportSheet::FIGURES, DeliveryReportSheet::ORDERS ] as $kind ) {
			$text = $sheet->text( $kind, $report, false );
			self::assertStringStartsWith( "\xEF\xBB\xBF", $text );
			foreach ( [ 'income', '80', '59.50', 'GHS' ] as $money ) {
				self::assertStringNotContainsString( $money, $text, $kind );
			}
			self::assertStringContainsString( '59.50', $sheet->text( $kind, $report, true ), $kind );
		}
	}

	public function test_numbers_stay_numbers_and_a_text_is_never_a_formula(): void {
		$text = ( new DeliveryReportSheet( new DeliveryReportFigures() ) )->text( DeliveryReportSheet::ORDERS, self::with_an_order( 10, 20, 1 ), true );
		self::assertStringContainsString( "7,2026-12-05,'=evil,0,0,0,GHS,10.00,0.00,20.00,-10.00,0.00,0.00,0.00", $text );
	}
}
