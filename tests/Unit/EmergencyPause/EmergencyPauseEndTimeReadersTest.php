<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\EmergencyPause;

use CetechDeliveryEngine\Domain\EmergencyControl\EmergencyControlState;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseRecord;
use CetechDeliveryEngine\Domain\Operation\OperationSession;
use CetechDeliveryEngine\Infrastructure\Persistence\EmergencyControlStore;
use CetechDeliveryEngine\Tests\Support\EmergencyPause\EmergencyPauseFixture;
use PHPUnit\Framework\TestCase;

/**
 * Every reader of the option honours the end time at read time, including the quote and promise
 * operation readers that go through EmergencyControlState and EmergencyControlStore directly.
 * This matters most while CETECH_DE_EMERGENCY_WRITER_DISABLED keeps the automatic resume from
 * being written: checkout must still open at the end time on every path.
 */
final class EmergencyPauseEndTimeReadersTest extends TestCase {

	private const AT = 1800000000;

	private function paused_json( int $ends_at, int $at = self::AT ): string {
		return EmergencyPauseRecord::absent( 1 )->pause( 7, $at, 'Courier strike', $ends_at )->to_json();
	}

	public function test_the_state_is_open_from_the_end_time_on_and_one_revision_later(): void {
		$json   = $this->paused_json( self::AT + 600 );
		$before = EmergencyControlState::from_physical( 1, 41, $json, self::AT + 599 );
		self::assertFalse( $before->enabled() );
		self::assertSame( 2, $before->revision );

		$after = EmergencyControlState::from_physical( 1, 41, $json, self::AT + 600 );
		self::assertTrue( $after->enabled() );
		self::assertSame( 3, $after->revision, 'The same revision the pause service records for the automatic resume.' );
		self::assertSame( 'resume_verified', $after->reason_code );
		self::assertNull( $after->actor_user_id );
		self::assertSame( self::AT + 600, $after->changed_at_epoch );
		self::assertSame( $json, $after->original_bytes(), 'The stored bytes stay the compare-and-swap precondition.' );
		self::assertSame( [ 'state' => 'enabled', 'revision' => 3 ], $after->epoch() );
		self::assertFalse( EmergencyPauseRecord::from_control_state( $after )->paused(), 'The record view agrees with the state.' );
	}

	public function test_without_an_explicit_time_the_current_clock_decides(): void {
		$past   = EmergencyPauseRecord::absent( 1 )->pause( 7, 900, 'Courier strike', 1000 )->to_json();
		$future = EmergencyPauseRecord::absent( 1 )->pause( 7, 900, 'Courier strike', PHP_INT_MAX )->to_json();
		$none   = EmergencyPauseRecord::absent( 1 )->pause( 7, 900, 'Courier strike', null )->to_json();
		self::assertTrue( EmergencyControlState::from_physical( 1, 41, $past )->enabled() );
		self::assertFalse( EmergencyControlState::from_physical( 1, 41, $future )->enabled() );
		self::assertFalse( EmergencyControlState::from_physical( 1, 41, $none )->enabled(), 'No end time: paused until someone resumes.' );
	}

	public function test_the_operation_session_reader_used_by_quotes_and_promises_opens_at_the_end_time(): void {
		$json    = EmergencyPauseRecord::absent( 1 )->pause( 7, 900, 'Courier strike', 1000 )->to_json();
		$session = $this->createMock( OperationSession::class );
		$session->method( 'site_id' )->willReturn( 1 );
		$session->method( 'table_prefix' )->willReturn( 'op_' );
		$session->method( 'in_transaction' )->willReturn( true );
		$session->method( 'is_retired' )->willReturn( false );
		$session->method( 'prepare' )->willReturnCallback( static fn ( string $sql ): string => $sql );
		$session->method( 'get_row' )->willReturn( [ 'option_id' => '9', 'option_name' => EmergencyControlStore::OPTION_NAME, 'option_value' => $json, 'byte_length' => (string) strlen( $json ), 'autoload' => 'off' ] );
		$state = ( new EmergencyControlStore() )->current( $session );
		self::assertTrue( $state->enabled(), 'A quote or promise operation is not blocked after the end time.' );
		self::assertSame( 3, $state->revision );
		self::assertSame( 9, $state->row_id );
	}

	public function test_with_the_writer_closed_every_path_opens_at_the_end_time_and_nothing_is_written(): void {
		$f = new EmergencyPauseFixture();
		self::assertSame( 'saved', $f->service()->pause( EmergencyPauseFixture::ADMIN, 1, 'Courier strike', $f->local( 600 ) )->status );
		$stored = (string) $f->store->value;
		$f->writer = false;
		$f->now   += 600;

		$service_view = $f->service()->read( 1 );
		$direct_view  = EmergencyControlState::from_physical( 1, 41, $stored, $f->now );
		self::assertTrue( $service_view->state?->enabled() );
		self::assertTrue( $direct_view->enabled() );
		self::assertSame( $service_view->state?->revision, $direct_view->revision, 'Checkout admission and the quote and promise readers agree.' );
		self::assertSame( $stored, $f->store->value, 'The closed writer recorded nothing.' );
		self::assertSame( [ 'emergency_pause.pause' ], $f->actions() );

		// Once the constant is removed, the next observation records the automatic resume.
		$f->writer = true;
		self::assertTrue( $f->service()->read( 1 )->state?->enabled() );
		self::assertSame( [ 'emergency_pause.pause', 'emergency_pause.auto_resume' ], $f->actions() );
		self::assertSame( 3, EmergencyControlState::from_physical( 1, 41, (string) $f->store->value, $f->now )->revision, 'The written resume has the revision every reader already used.' );
	}

	public function test_the_service_judges_the_end_time_by_its_own_clock(): void {
		$f = new EmergencyPauseFixture();
		$f->service()->pause( EmergencyPauseFixture::ADMIN, 1, 'Courier strike', $f->local( 600 ) );
		$f->now += 599;
		self::assertFalse( $f->service()->read( 1 )->state?->enabled(), 'The fixture clock, not the machine clock, decides.' );
	}
}
