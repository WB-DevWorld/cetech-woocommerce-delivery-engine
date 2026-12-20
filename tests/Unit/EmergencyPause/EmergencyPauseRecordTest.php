<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\EmergencyPause;

use CetechDeliveryEngine\Domain\EmergencyControl\EmergencyControlState;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseInvalidInput;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseRecord;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseRefusal;
use CetechDeliveryEngine\Tests\Support\EmergencyPause\EmergencyPauseFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The versioned option format: format 2 round trip, old states still read, 2 KiB limit. */
final class EmergencyPauseRecordTest extends TestCase {

	private const AT = 1800000000;

	private function paused( ?int $ends_at = null ): EmergencyPauseRecord {
		return EmergencyPauseRecord::absent( 1 )->pause( 7, self::AT, 'Courier strike', $ends_at );
	}

	public function test_absent_option_is_open_revision_one_and_unrecorded(): void {
		$record = EmergencyPauseRecord::absent( 1 );
		self::assertFalse( $record->paused() );
		self::assertFalse( $record->initialized() );
		self::assertSame( 1, $record->revision );
		self::assertNull( $record->last_action );
	}

	public function test_format_two_round_trips_exactly_and_names_every_field(): void {
		$record = $this->paused( self::AT + 3600 );
		$json   = $record->to_json();
		self::assertSame( '{"format_version":2,"site_id":1,"state":"checkout_suspended","revision":2,"reason":"Courier strike","ends_at":1800003600,"paused_by":7,"paused_at":1800000000,"changed_by":7,"changed_at":1800000000,"last_action":"pause"}', $json );
		$read = EmergencyPauseRecord::from_stored( 1, $json );
		self::assertEquals( $record, $read );
		self::assertSame( $json, $read->to_json() );
	}

	public function test_old_format_one_states_still_read_with_their_meaning(): void {
		$paused = EmergencyPauseRecord::from_stored( 1, EmergencyPauseFixture::legacy( 'checkout_suspended', 4, 'maintenance_pause', 4, 1790000000 ) );
		self::assertSame( 1, $paused->format );
		self::assertTrue( $paused->paused() );
		self::assertSame( 4, $paused->revision );
		self::assertSame( 'maintenance_pause', $paused->legacy_reason_code );
		self::assertSame( '', $paused->reason );
		self::assertSame( 4, $paused->paused_by );
		self::assertSame( 1790000000, $paused->paused_at );
		self::assertNull( $paused->ends_at, 'Format 1 has no end time, so it never resumes by itself.' );
		self::assertFalse( $paused->expired( PHP_INT_MAX ) );

		$open = EmergencyPauseRecord::from_stored( 1, EmergencyPauseFixture::legacy( 'enabled', 5, 'resume_verified' ) );
		self::assertFalse( $open->paused() );
		self::assertSame( 5, $open->revision );
		self::assertSame( 'resume', $open->last_action );

		// Non-canonical whitespace the earlier store accepted still reads.
		$spaced = " \n" . EmergencyPauseFixture::legacy( 'checkout_suspended', 2, 'incident_pause' ) . "\t";
		self::assertTrue( EmergencyPauseRecord::from_stored( 1, $spaced )->paused() );
	}

	public function test_a_change_on_top_of_a_format_one_state_continues_its_revision(): void {
		$legacy  = EmergencyPauseRecord::from_stored( 1, EmergencyPauseFixture::legacy( 'checkout_suspended', 9, 'incident_pause' ) );
		$changed = $legacy->update( 7, self::AT, 'Incident review', null );
		self::assertNotNull( $changed );
		self::assertSame( 10, $changed->revision );
		self::assertSame( 2, $changed->format );
		self::assertSame( 4, $changed->paused_by, 'Who paused it is kept.' );
		self::assertNull( $changed->legacy_reason_code );
		$resumed = $legacy->resume( 7, self::AT );
		self::assertSame( 10, $resumed->revision );
		self::assertFalse( $resumed->paused() );
	}

	public function test_the_earlier_readers_understand_format_two(): void {
		$paused = $this->paused( self::AT + 60 );
		$state  = EmergencyControlState::from_physical( 1, 41, $paused->to_json() );
		self::assertFalse( $state->enabled() );
		self::assertSame( 2, $state->revision );
		self::assertSame( 41, $state->row_id );
		self::assertSame( 'operator_pause', $state->reason_code );
		self::assertSame( $paused->to_json(), $state->original_bytes() );
		self::assertSame( [ 'state' => 'checkout_suspended', 'revision' => 2 ], $state->epoch() );

		$open = EmergencyControlState::from_physical( 1, 41, $paused->auto_resume( self::AT + 60 )->to_json() );
		self::assertTrue( $open->enabled() );
		self::assertSame( 3, $open->revision );
		self::assertNull( $open->actor_user_id, 'An automatic resume has no human actor.' );
		self::assertEquals( EmergencyPauseRecord::from_control_state( $open ), EmergencyPauseRecord::from_stored( 1, $open->original_bytes() ) );
	}

	public function test_transitions_move_the_revision_by_one_and_refuse_the_wrong_state(): void {
		$paused = $this->paused();
		$this->assert_refused( 'already_paused', static fn () => $paused->pause( 7, self::AT, 'Again', null ) );
		$updated = $paused->update( 8, self::AT + 10, 'Courier strike, day two', self::AT + 7200 );
		self::assertNotNull( $updated );
		self::assertSame( 3, $updated->revision );
		self::assertSame( 7, $updated->paused_by );
		self::assertSame( 8, $updated->changed_by );
		self::assertSame( 'update', $updated->last_action );
		self::assertNull( $updated->update( 8, self::AT + 20, 'Courier strike, day two', self::AT + 7200 ), 'The same terms change nothing.' );
		$resumed = $updated->resume( 7, self::AT + 30 );
		self::assertSame( 4, $resumed->revision );
		self::assertSame( '', $resumed->reason );
		self::assertNull( $resumed->ends_at );
		$this->assert_refused( 'not_paused', static fn () => $resumed->resume( 7, self::AT ) );
		$this->assert_refused( 'not_paused', static fn () => $resumed->update( 7, self::AT, 'Nothing to change', null ) );
		$this->assert_refused( 'not_expired', static fn () => $paused->auto_resume( self::AT ) );
	}

	public function test_an_end_time_must_be_after_the_change(): void {
		$this->expectException( EmergencyPauseInvalidInput::class );
		EmergencyPauseRecord::absent( 1 )->pause( 7, self::AT, 'Courier strike', self::AT );
	}

	public function test_expiry_starts_exactly_at_the_end_time(): void {
		$paused = $this->paused( self::AT + 600 );
		self::assertFalse( $paused->expired( self::AT + 599 ) );
		self::assertTrue( $paused->expired( self::AT + 600 ) );
		$resumed = $paused->auto_resume( self::AT + 900 );
		self::assertSame( 'auto_resume', $resumed->last_action );
		self::assertNull( $resumed->changed_by );
		self::assertSame( self::AT + 900, $resumed->changed_at );
	}

	public function test_every_state_fits_the_two_kilobyte_option_limit_or_is_refused(): void {
		$three_byte = EmergencyPauseRecord::absent( 1 )->pause( PHP_INT_MAX, self::AT, str_repeat( '€', 500 ), PHP_INT_MAX );
		self::assertLessThanOrEqual( EmergencyControlState::MAX_BYTES, strlen( $three_byte->to_json() ), '500 three-byte characters fit.' );
		$four_byte = EmergencyPauseRecord::absent( 1 )->pause( 7, self::AT, str_repeat( "\u{1F69A}", 500 ), null );
		try {
			$four_byte->to_json();
			self::fail( '2000 bytes of reason cannot fit with the other fields.' );
		} catch ( EmergencyPauseInvalidInput $error ) {
			self::assertSame( 'state_too_large', $error->field_code );
		}
	}

	#[DataProvider( 'malformed' )]
	public function test_malformed_format_two_states_are_refused_by_every_reader( string $json ): void {
		try {
			EmergencyPauseRecord::from_stored( 1, $json );
			self::fail( 'The pause record must be refused.' );
		} catch ( \InvalidArgumentException ) {
			self::addToAssertionCount( 1 );
		}
		$this->expectException( \InvalidArgumentException::class );
		EmergencyControlState::from_physical( 1, 1, $json );
	}

	/** @return array<string, array{0: string}> */
	public static function malformed(): array {
		$valid = [ 'format_version' => 2, 'site_id' => 1, 'state' => 'checkout_suspended', 'revision' => 2, 'reason' => 'Courier strike', 'ends_at' => null, 'paused_by' => 7, 'paused_at' => 1800000000, 'changed_by' => 7, 'changed_at' => 1800000000, 'last_action' => 'pause' ];
		$open  = [ 'state' => 'enabled', 'reason' => '', 'paused_by' => null, 'paused_at' => null, 'last_action' => 'resume' ];
		$cases = [
			'other site'               => [ 'site_id' => 2 ],
			'revision one'             => [ 'revision' => 1 ],
			'string revision'          => [ 'revision' => '2' ],
			'unknown state'            => [ 'state' => 'half_open' ],
			'paused without reason'    => [ 'reason' => '' ],
			'paused reason too long'   => [ 'reason' => str_repeat( 'x', 501 ) ],
			'paused reason with html'  => [ 'reason' => '<b>x</b>' ],
			'paused without actor'     => [ 'paused_by' => null ],
			'paused as auto resume'    => [ 'last_action' => 'auto_resume' ],
			'string end time'          => [ 'ends_at' => '1800000000' ],
			'unknown action'           => [ 'last_action' => 'delete' ],
			'open with reason'         => array_replace( $open, [ 'reason' => 'Left over' ] ),
			'open with end time'       => array_replace( $open, [ 'ends_at' => 1800003600 ] ),
			'automatic with an actor'  => array_replace( $open, [ 'last_action' => 'auto_resume' ] ),
			'resume without an actor'  => array_replace( $open, [ 'changed_by' => null ] ),
		];
		$out = [];
		foreach ( $cases as $name => $change ) {
			$out[ $name ] = [ json_encode( array_replace( $valid, $change ), JSON_THROW_ON_ERROR ) ];
		}
		$out['extra field']   = [ json_encode( $valid + [ 'note' => 'private' ], JSON_THROW_ON_ERROR ) ];
		$missing              = $valid;
		unset( $missing['ends_at'] );
		$out['missing field'] = [ json_encode( $missing, JSON_THROW_ON_ERROR ) ];
		$json                 = json_encode( $valid, JSON_THROW_ON_ERROR );
		$out['duplicate key'] = [ str_replace( '"revision":2', '"revision":2,"revision":3', $json ) ];
		$out['too large']     = [ $json . str_repeat( ' ', 2049 - strlen( $json ) ) ];

		return $out;
	}

	private function assert_refused( string $code, \Closure $transition ): void {
		try {
			$transition();
			self::fail( 'The transition must be refused.' );
		} catch ( EmergencyPauseRefusal $refusal ) {
			self::assertSame( $code, $refusal->reason_code );
		}
	}
}
