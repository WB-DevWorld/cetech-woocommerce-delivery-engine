<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Holiday;

use CetechDeliveryEngine\Application\Holiday\HolidayStore;
use CetechDeliveryEngine\Domain\Holiday\GhanaHolidays;
use CetechDeliveryEngine\Domain\Holiday\Holiday;
use CetechDeliveryEngine\Presentation\Admin\Holidays\HolidaysPage;
use PHPUnit\Framework\TestCase;

final class HolidayTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['cetech_de_test_options'] = [];
	}

	public function test_no_and_not_chosen_both_mean_no_deliveries(): void {
		$store = new HolidayStore();
		self::assertTrue( $store->replace( [ new Holiday( '2027-03-06', 'Independence Day', true ), new Holiday( '2027-01-07', 'Constitution Day' ), new Holiday( '2027-01-01', 'New Year', false, true ) ], 0 ) );
		self::assertSame( [ '2027-01-01', '2027-01-07', '2027-03-06' ], array_keys( $store->all() ) );
		self::assertSame( [ '2027-01-01', '2027-01-07' ], $store->days_without_delivery() );
		self::assertSame( [ '2027-01-01' ], $store->days_without_pickup() );
		self::assertNull( $store->all()['2027-01-07']->deliveries, 'It stays visible as not chosen.' );
	}

	public function test_a_save_over_someone_elses_change_is_refused(): void {
		$store = new HolidayStore();
		self::assertTrue( $store->replace( [ new Holiday( '2027-01-01', 'New Year' ) ], 0 ) );
		self::assertFalse( $store->replace( [], 0 ) );
		self::assertCount( 1, $store->all() );
		self::assertTrue( $store->replace( [], 1 ) );
		self::assertSame( [], $store->all() );
	}

	public function test_damaged_rows_are_left_out(): void {
		update_option( HolidayStore::OPTION, [ 'revision' => 3, 'holidays' => [ [ 'date' => '2027-02-30', 'name' => 'x' ], 'text', [ 'date' => '2027-01-01', 'name' => 'New Year', 'deliveries' => 'yes' ] ] ] );
		self::assertSame( [ '2027-01-01' ], ( new HolidayStore() )->days_without_delivery(), 'Only true opens a day.' );
		update_option( HolidayStore::OPTION, 'broken' );
		self::assertSame( [], ( new HolidayStore() )->all() );
	}

	public function test_an_area_can_differ_from_the_shop_in_both_directions(): void {
		$store = new HolidayStore();
		self::assertTrue( $store->replace( [ new Holiday( '2027-01-01', 'New Year', false, false, [ 7 => true ] ), new Holiday( '2027-05-02', 'Tema festival', true, false, [ 9 => false ] ) ], 0 ) );

		self::assertSame( [ '2027-01-01' ], $store->days_without_delivery() );
		self::assertSame( [], $store->days_without_delivery( 7 ) );
		self::assertSame( [ '2027-01-01', '2027-05-02' ], $store->days_without_delivery( 9 ) );
		self::assertSame( [ '2027-01-01' ], $store->days_without_delivery( 8 ), 'An area without a choice follows the shop.' );
	}

	public function test_damaged_area_choices_follow_the_shop(): void {
		$holiday = Holiday::from_array( [ 'date' => '2027-01-01', 'name' => 'New Year', 'deliveries' => false, 'areas' => [ 7 => 'yes', 'x' => true, 0 => true, 8 => true ] ] );
		self::assertSame( [ 8 => true ], $holiday?->areas );
		self::assertArrayNotHasKey( 'areas', ( new Holiday( '2027-01-01', 'New Year' ) )->to_array(), 'A list without areas is saved as before.' );
	}

	public function test_typed_area_choices_are_read(): void {
		$read = HolidaysPage::read( [ [ 'date' => '2027-01-01', 'name' => 'New Year', 'deliveries' => 'no', 'pickup' => '', 'remove' => '', 'areas' => [ [ 'area' => '7', 'deliveries' => 'yes' ], [ 'area' => '8', 'deliveries' => '' ] ] ] ] );
		self::assertIsArray( $read );
		self::assertSame( [ 7 => true ], $read[0]->areas );
		self::assertStringContainsString( 'Choose the Delivery Area', (string) HolidaysPage::read( [ [ 'date' => '2027-01-01', 'name' => 'New Year', 'deliveries' => 'no', 'pickup' => '', 'remove' => '', 'areas' => [ [ 'area' => '', 'deliveries' => 'yes' ] ] ] ] ) );
	}

	public function test_ghana_list_has_the_moving_days_of_each_year(): void {
		$year = GhanaHolidays::between( '2026-01-01', '2026-12-31' );
		// The Ministry of the Interior's list for 2026, without the days it announces or moves.
		self::assertSame( [ '2026-01-01', '2026-01-07', '2026-03-06', '2026-04-03', '2026-04-06', '2026-05-01', '2026-07-01', '2026-09-21', '2026-12-04', '2026-12-25', '2026-12-26' ], array_keys( $year ) );
		$next = GhanaHolidays::between( '2026-12-26', '2027-12-25' );
		self::assertSame( [ '2026-12-26', '2027-01-01' ], array_slice( array_keys( $next ), 0, 2 ) );
		self::assertSame( 'Good Friday', $next['2027-03-26'] );
		self::assertSame( 'Farmer’s Day', $next['2027-12-03'] );
	}

	public function test_typed_rows_are_read_or_refused_as_a_whole(): void {
		$row  = static fn ( string $date, string $name, string $deliveries = '', string $pickup = '', string $remove = '' ): array => compact( 'date', 'name', 'deliveries', 'pickup', 'remove' );
		$read = HolidaysPage::read( [ $row( '2027-01-01', 'New Year', 'no', 'closed' ), $row( '2027-03-06', 'Independence Day', 'yes' ), $row( '2027-01-07', 'Constitution Day' ), $row( '', '' ), $row( '2027-05-01', 'Labour Day', 'no', '', '1' ) ] );
		self::assertIsArray( $read );
		self::assertSame( [ [ '2027-01-01', false, true ], [ '2027-03-06', true, false ], [ '2027-01-07', null, false ] ], array_map( static fn ( Holiday $h ): array => [ $h->date, $h->deliveries, $h->closes_pickup ], $read ) );
		self::assertStringContainsString( 'same date', (string) HolidaysPage::read( [ $row( '2027-01-01', 'A' ), $row( '2027-01-01', 'B' ) ] ) );
		self::assertStringContainsString( 'Type a name', (string) HolidaysPage::read( [ $row( '2027-01-01', '' ) ] ) );
		self::assertStringContainsString( 'real date', (string) HolidaysPage::read( [ $row( '', 'Eid-ul-Fitr' ) ] ) );
	}
}
