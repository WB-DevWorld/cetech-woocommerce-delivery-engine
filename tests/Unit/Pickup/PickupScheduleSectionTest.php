<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Pickup;

use CetechDeliveryEngine\Domain\Audit\AuditLogRepositoryInterface;
use CetechDeliveryEngine\Domain\Pickup\PickupSchedule;
use CetechDeliveryEngine\Presentation\Admin\ConfigurationAuditLogger;
use CetechDeliveryEngine\Presentation\Admin\Pickup\PickupScheduleSection;
use CetechDeliveryEngine\Support\Logger;

/** The staff form. An empty field is saved as "not set", never as closed, zero or full. */
final class PickupScheduleSectionTest extends PickupScheduleTestCase {

	/** @var list<array<string, mixed>> */
	private array $audit = [];

	private function section( bool $ready = true, bool $on = true ): PickupScheduleSection {
		return new PickupScheduleSection( $this->store, $this->new_service(), static fn (): bool => $ready, static fn (): bool => $on );
	}

	private function save( array $input, int $location_id = 7 ): ?string {
		$repository = $this->createStub( AuditLogRepositoryInterface::class );
		$repository->method( 'append' )->willReturnCallback( function ( array $row ): int {
			$this->audit[] = $row;

			return count( $this->audit );
		} );

		return $this->section()->save( $location_id, $input, new ConfigurationAuditLogger( $repository, new Logger() ) );
	}

	/** @return array<string, mixed> The form as a browser posts it with nothing filled in. */
	private static function blank( array $changes = [] ): array {
		return $changes + [
			'week'                => array_fill_keys( PickupSchedule::DAYS, [ 'state' => '', 'opens' => '', 'closes' => '' ] ),
			'closures'            => array_fill( 0, 3, [ 'from' => '', 'to' => '', 'note' => '' ] ),
			'daily_capacity'      => '',
			'preparation_days'    => '',
			'booking_window_days' => '',
			'timezone'            => '',
		];
	}

	private static function open_week(): array {
		return array_replace( array_fill_keys( PickupSchedule::DAYS, [ 'state' => 'open', 'opens' => '09:00', 'closes' => '17:00' ] ), [ 'sun' => [ 'state' => 'closed', 'opens' => '', 'closes' => '' ] ] );
	}

	private function render( int $location_id, ?array $draft = null, bool $on = true ): string {
		ob_start();
		$this->section( on: $on )->render( $location_id, $draft );

		return (string) ob_get_clean();
	}

	public function test_an_empty_form_saves_nothing(): void {
		self::assertSame( [], $this->section()->errors( self::blank() ) );
		self::assertNull( $this->save( self::blank() ) );
		self::assertArrayNotHasKey( 7, $this->store->schedules );
		self::assertSame( [], $this->audit );
	}

	public function test_a_filled_form_is_saved_logged_and_shown_again(): void {
		$input = self::blank( [ 'week' => self::open_week(), 'closures' => [ [ 'from' => '2026-12-25', 'to' => '', 'note' => 'Christmas' ] ], 'daily_capacity' => '20', 'preparation_days' => '1', 'timezone' => 'Africa/Accra' ] );
		self::assertSame( [], $this->section()->errors( $input ) );
		self::assertNull( $this->save( $input ) );

		$saved = $this->store->schedules[7];
		self::assertSame( [ [ '09:00', '17:00' ], null, 20, 1, null, 'Africa/Accra' ], [ $saved->weekly['mon'], $saved->weekly['sun'], $saved->daily_capacity, $saved->preparation_days, $saved->booking_window_days, $saved->timezone ] );
		self::assertSame( [ [ 'from' => '2026-12-25', 'to' => '2026-12-25', 'note' => 'Christmas' ] ], $saved->closures );
		self::assertCount( 1, $this->audit );
		self::assertNull( $this->save( $input ) );
		self::assertCount( 1, $this->audit, 'Saving the same values again logs nothing.' );
		self::assertSame( 'Open 6 days a week · 20 orders a day', $this->section()->summary( 7 ) );

		$html = $this->render( 7 );
		self::assertStringContainsString( 'value="2026-12-25"', $html );
		self::assertStringContainsString( 'value="20"', $html );
		self::assertStringContainsString( 'An order placed now is planned for', $html );
	}

	/** @dataProvider mistakes */
	public function test_mistakes_are_explained( array $changes, string $message ): void {
		self::assertStringContainsString( $message, implode( ' ', $this->section()->errors( self::blank( $changes ) ) ) );
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function mistakes(): array {
		$week = self::open_week();

		return [
			'one day left out'         => [ [ 'week' => [ 'mon' => [ 'state' => '' ] ] + $week ], 'every day of the week' ],
			'closes before it opens'   => [ [ 'week' => array_replace( $week, [ 'mon' => [ 'state' => 'open', 'opens' => '17:00', 'closes' => '09:00' ] ] ) ], 'Monday needs an opening time' ],
			'times on a day not set'   => [ [ 'week' => array_replace( $week, [ 'mon' => [ 'state' => '', 'opens' => '09:00', 'closes' => '' ] ] ) ], 'Monday has times' ],
			'capacity alone'           => [ [ 'daily_capacity' => '5' ], 'Fill in the preparation time as well' ],
			'zero capacity'            => [ [ 'daily_capacity' => '0', 'preparation_days' => '1' ], 'Orders per day must be a whole number from 1' ],
			'text for a number'        => [ [ 'preparation_days' => 'two' ], 'Preparation time must be a whole number' ],
			'closure without a start'  => [ [ 'closures' => [ [ 'from' => '', 'to' => '2026-12-25', 'note' => '' ] ] ], 'needs a first day' ],
			'closure that ends early'  => [ [ 'closures' => [ [ 'from' => '2026-12-25', 'to' => '2026-12-24', 'note' => '' ] ] ], 'cannot be earlier' ],
			'invented time zone'       => [ [ 'timezone' => 'Mars/Base' ], 'time zone from the list' ],
		];
	}

	public function test_closing_a_day_that_has_orders_tells_staff(): void {
		$this->fill();
		$message = $this->save( self::blank( [ 'closures' => [ [ 'from' => '2026-12-01', 'to' => '2026-12-02', 'note' => '' ] ], 'preparation_days' => '0' ] ), 4 );

		self::assertStringContainsString( '2 orders are already planned', (string) $message );
		self::assertSame( '2026-12-01', $this->store->reservations( 901 )[4]->date );
	}

	public function test_the_form_states_the_effect_and_warns_while_customers_do_not_see_it(): void {
		$this->fill();
		$html = $this->render( 4 );
		self::assertStringContainsString( 'Every collection day is taken', $html );
		self::assertStringContainsString( '1 of 1', $html );
		self::assertStringNotContainsString( 'Customers do not see this yet', $html );
		self::assertStringContainsString( 'Customers do not see this yet', $this->render( 4, on: false ) );
	}

	public function test_rejected_values_are_shown_again_and_escaped(): void {
		self::assertStringContainsString( 'value="&quot;&gt;x"', $this->render( 0, [ 'daily_capacity' => '">x' ] ) );
	}

	public function test_unreadable_schedules_leave_the_fields_out_so_nothing_is_overwritten(): void {
		$this->store->broken = true;
		$html                = $this->render( 4 );

		self::assertStringContainsString( 'could not be read', $html );
		self::assertStringNotContainsString( PickupScheduleSection::FIELD, $html );
		self::assertStringContainsString( 'collection days were not', (string) $this->save( self::blank( [ 'preparation_days' => '1' ] ) ) );
		self::assertNotNull( $this->section()->delete_blocker( 4 ) );
	}

	public function test_a_location_with_planned_orders_cannot_be_deleted(): void {
		self::assertNull( $this->section()->delete_blocker( 4 ) );
		$this->fill();
		self::assertStringContainsString( '2 orders are still planned', (string) $this->section()->delete_blocker( 4 ) );
	}

	public function test_before_the_database_update_the_form_and_the_list_say_nothing(): void {
		ob_start();
		$this->section( ready: false )->render( 4, null );
		self::assertSame( '', ob_get_clean() );
		self::assertNull( $this->section( ready: false )->summary( 4 ) );
		self::assertNull( $this->section( ready: false )->delete_blocker( 4 ) );
	}

	public function test_a_form_without_these_fields_changes_nothing(): void {
		$_POST = [ 'location_name' => 'Main showroom' ];
		self::assertNull( PickupScheduleSection::read_post() );
		$_POST = [ PickupScheduleSection::FIELD => [ 'week' => [ 'mon' => [ 'state' => ' open ' ] ] ] ];
		self::assertSame( 'open', trim( PickupScheduleSection::read_post()['week']['mon']['state'] ) );
		$_POST = [];
	}
}
