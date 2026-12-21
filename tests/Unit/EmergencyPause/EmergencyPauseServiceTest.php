<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\EmergencyPause;

use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseOutcome;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseRecord;
use CetechDeliveryEngine\Tests\Support\EmergencyPause\EmergencyPauseFixture;
use CetechDeliveryEngine\Tests\Support\EmergencyPause\InMemoryEmergencyPauseStore;
use PHPUnit\Framework\TestCase;

/** Decision 4 through the portable service: authority, input, compare-and-swap, audit, end time. */
final class EmergencyPauseServiceTest extends TestCase {

	private EmergencyPauseFixture $f;

	protected function setUp(): void {
		$this->f = new EmergencyPauseFixture();
	}

	private function pause( ?string $end = null, string $reason = 'Courier strike', int $actor = EmergencyPauseFixture::ADMIN ): EmergencyPauseOutcome {
		$revision = $this->f->service()->current()->record->revision;

		return $this->f->service()->pause( $actor, $revision, $reason, $end );
	}

	private function record(): EmergencyPauseRecord {
		return $this->f->service()->current()->record;
	}

	public function test_an_administrator_pauses_and_the_change_is_stored_and_audited(): void {
		$outcome = $this->pause( $this->f->local( 3600 ) );
		self::assertSame( 'saved', $outcome->status );
		self::assertSame( 'pause', $outcome->code );
		$record = $this->record();
		self::assertTrue( $record->paused() );
		self::assertSame( 2, $record->revision );
		self::assertSame( 'Courier strike', $record->reason );
		self::assertSame( EmergencyPauseFixture::NOW + 3600, $record->ends_at );
		self::assertSame( EmergencyPauseFixture::ADMIN, $record->paused_by );
		self::assertSame( EmergencyPauseFixture::NOW, $record->paused_at );
		self::assertSame( 1, $this->f->store->writes );
		self::assertGreaterThanOrEqual( 1, $this->f->store->invalidations, 'Cache keys are deleted after the write.' );

		$entry = $this->f->entries()[0];
		self::assertSame( 'emergency_pause.pause', $entry['action'] );
		self::assertSame( 'emergency_pause', $entry['entity_type'] );
		self::assertSame( 1, $entry['entity_id'] );
		self::assertSame( EmergencyPauseFixture::ADMIN, $entry['actor_user_id'] );
		self::assertSame( 'enabled', $entry['previous_value']['state'] );
		self::assertSame( 1, $entry['previous_value']['revision'] );
		self::assertSame( 'checkout_suspended', $entry['new_value']['state'] );
		self::assertSame( 2, $entry['new_value']['revision'] );
		self::assertSame( 'Courier strike', $entry['new_value']['reason'] );
		self::assertSame( EmergencyPauseFixture::NOW + 3600, $entry['new_value']['ends_at'] );
		self::assertSame( EmergencyPauseFixture::NOW, $entry['new_value']['at'] );
		self::assertSame( 'pause', $entry['new_value']['action'] );
		self::assertSame( 'shop.example', $entry['site_context'] );
	}

	public function test_every_action_writes_its_own_audit_record_with_before_and_after(): void {
		$this->pause();
		$this->f->now += 60;
		$update = $this->f->service()->update( EmergencyPauseFixture::OTHER_ADMIN, 2, 'Courier strike, second day', $this->f->local( 7200 ) );
		self::assertSame( 'saved', $update->status );
		$this->f->now += 60;
		$resume = $this->f->service()->resume( EmergencyPauseFixture::ADMIN, 3 );
		self::assertSame( 'saved', $resume->status );
		self::assertSame( [ 'emergency_pause.pause', 'emergency_pause.update', 'emergency_pause.resume' ], $this->f->actions() );

		$update_row = $this->f->entries()[1];
		self::assertSame( EmergencyPauseFixture::OTHER_ADMIN, $update_row['actor_user_id'] );
		self::assertSame( 'Courier strike', $update_row['previous_value']['reason'] );
		self::assertNull( $update_row['previous_value']['ends_at'] );
		self::assertSame( 'Courier strike, second day', $update_row['new_value']['reason'] );
		self::assertSame( EmergencyPauseFixture::NOW + 60 + 7200, $update_row['new_value']['ends_at'] );
		self::assertSame( EmergencyPauseFixture::ADMIN, $update_row['new_value']['paused_by'], 'Who paused it is kept.' );

		$resume_row = $this->f->entries()[2];
		self::assertSame( 'checkout_suspended', $resume_row['previous_value']['state'] );
		self::assertSame( 'Courier strike, second day', $resume_row['previous_value']['reason'], 'The resume records the reason it ended.' );
		self::assertSame( 'enabled', $resume_row['new_value']['state'] );
		self::assertFalse( $this->record()->paused() );
		self::assertSame( 4, $this->record()->revision );

		$history = $this->f->service()->history();
		self::assertSame( [ 'resume', 'update', 'pause' ], array_map( static fn ( $e ) => $e->action, $history ), 'Newest first.' );
		self::assertSame( 'Courier strike, second day', $history[0]->reason );
	}

	public function test_an_unchanged_update_writes_and_audits_nothing(): void {
		$this->pause( $this->f->local( 3600 ) );
		$outcome = $this->f->service()->update( EmergencyPauseFixture::ADMIN, 2, '  Courier strike ', $this->f->local( 3600 ) );
		self::assertSame( 'unchanged', $outcome->status );
		self::assertSame( 1, $this->f->store->writes );
		self::assertCount( 1, $this->f->entries() );
	}

	public function test_non_administrators_are_refused_for_every_action_and_nothing_is_read_or_written(): void {
		$service = $this->f->service();
		foreach ( [ EmergencyPauseFixture::EDITOR, 0, -1 ] as $actor ) {
			self::assertSame( 'not_authorized', $service->pause( $actor, 1, 'Courier strike', null )->status );
			self::assertSame( 'not_authorized', $service->update( $actor, 1, 'Courier strike', null )->status );
			self::assertSame( 'not_authorized', $service->resume( $actor, 1 )->status );
			self::assertFalse( $service->can_change( $actor ) );
		}
		self::assertSame( 0, $this->f->store->reads );
		self::assertSame( 0, $this->f->store->writes );
		self::assertSame( [], $this->f->entries() );
	}

	public function test_authority_withdrawn_between_the_read_and_the_write_is_refused(): void {
		$service = $this->f->service();
		$calls   = 0;
		// The capability is granted at the start of the request and revoked before the write.
		( new \ReflectionProperty( $service, 'authorize' ) )->setValue( $service, static function ( int $actor ) use ( &$calls ): bool {
			return 1 === ++$calls;
		} );
		self::assertSame( 'not_authorized', $service->pause( EmergencyPauseFixture::ADMIN, 1, 'Courier strike', null )->status );
		self::assertSame( 0, $this->f->store->writes );
		self::assertSame( 2, $calls, 'Checked at the start and again just before the write.' );
	}

	public function test_a_throwing_or_truthy_authorizer_never_grants(): void {
		$service = $this->f->service();
		foreach ( [ static function (): bool { throw new \RuntimeException( 'capability lookup failed' ); }, static fn (): int => 1 ] as $authorizer ) {
			( new \ReflectionProperty( $service, 'authorize' ) )->setValue( $service, \Closure::fromCallable( $authorizer ) );
			self::assertSame( 'not_authorized', $service->pause( EmergencyPauseFixture::ADMIN, 1, 'Courier strike', null )->status );
		}
		self::assertSame( 0, $this->f->store->writes );
	}

	public function test_reason_and_end_time_are_validated_before_anything_is_written(): void {
		$cases = [
			[ '', null, 'reason_required' ],
			[ 'ab', null, 'reason_too_short' ],
			[ str_repeat( 'x', 501 ), null, 'reason_too_long' ],
			[ 'Paused <em>now</em>', null, 'reason_not_plain_text' ],
			[ 'Courier strike', $this->f->local( -60 ), 'end_time_past' ],
			[ 'Courier strike', $this->f->local( 0 ), 'end_time_past' ],
			[ 'Courier strike', 'next week', 'end_time_invalid' ],
			[ 'Courier strike', '2027-02-30T10:00', 'end_time_invalid' ],
		];
		foreach ( $cases as [ $reason, $end, $code ] ) {
			$outcome = $this->f->service()->pause( EmergencyPauseFixture::ADMIN, 1, $reason, $end );
			self::assertSame( 'invalid', $outcome->status, $code );
			self::assertSame( $code, $outcome->code );
		}
		self::assertSame( 0, $this->f->store->writes );
		self::assertSame( [], $this->f->entries() );
		$this->pause();
		$update = $this->f->service()->update( EmergencyPauseFixture::ADMIN, 2, 'Courier strike', $this->f->local( -60 ) );
		self::assertSame( 'invalid', $update->status );
		self::assertSame( 'end_time_past', $update->code );
		self::assertSame( 'invalid', $this->f->service()->update( EmergencyPauseFixture::ADMIN, 2, ' ', null )->status );
		self::assertSame( 1, $this->f->store->writes );
	}

	public function test_a_reason_too_large_for_the_option_is_refused_without_writing(): void {
		// 500 emoji are 500 characters but 2,000 bytes: the input rule names the size limit
		// before the record's own 2 KiB check is ever reached.
		$outcome = $this->f->service()->pause( EmergencyPauseFixture::ADMIN, 1, str_repeat( "\u{1F69A}", 500 ), null );
		self::assertSame( 'invalid', $outcome->status );
		self::assertSame( 'reason_too_large', $outcome->code );
		self::assertSame( 0, $this->f->store->writes );
		$screen = ( new \ReflectionClass( \CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseControlScreen::class ) )->newInstanceWithoutConstructor();
		self::assertStringContainsString( 'Emoji and some rare symbols take extra room', $screen->message( $outcome ) );
	}

	public function test_a_form_opened_before_another_change_is_a_conflict_and_saves_nothing(): void {
		$this->pause();
		$stale = $this->f->service()->pause( EmergencyPauseFixture::OTHER_ADMIN, 1, 'Second reason', null );
		self::assertSame( 'conflict', $stale->status );
		self::assertSame( 'Courier strike', $this->record()->reason );
		$resume_stale = $this->f->service()->resume( EmergencyPauseFixture::OTHER_ADMIN, 1 );
		self::assertSame( 'conflict', $resume_stale->status );
		self::assertTrue( $this->record()->paused() );
		self::assertCount( 1, $this->f->entries() );
	}

	public function test_two_administrators_racing_cannot_overwrite_each_other_silently(): void {
		$this->pause();
		$winner = null;
		// Both read revision 2; the other administrator's resume lands between this read and swap.
		$this->f->store->before_next_write = function ( InMemoryEmergencyPauseStore $store ) use ( &$winner ): void {
			$other  = new EmergencyPauseFixture();
			$other->store = $store;
			$winner = $other->service()->resume( EmergencyPauseFixture::OTHER_ADMIN, 2 );
		};
		$loser = $this->f->service()->update( EmergencyPauseFixture::ADMIN, 2, 'Courier strike, longer', null );
		self::assertSame( 'saved', $winner?->status );
		self::assertSame( 'conflict', $loser->status );
		self::assertNotNull( $loser->snapshot );
		self::assertFalse( $loser->snapshot->record->paused(), 'The conflict shows what the other administrator saved.' );
		self::assertFalse( $this->record()->paused() );
		self::assertSame( 3, $this->record()->revision );
		self::assertSame( [ 'emergency_pause.pause' ], $this->f->actions(), 'The loser wrote no audit row.' );
	}

	public function test_a_concurrent_first_write_on_the_absent_option_is_a_conflict(): void {
		$this->f->store->before_next_write = static function ( InMemoryEmergencyPauseStore $store ): void {
			$other = new EmergencyPauseFixture();
			$other->store = $store;
			$other->service()->pause( EmergencyPauseFixture::OTHER_ADMIN, 1, 'First writer', null );
		};
		$outcome = $this->f->service()->pause( EmergencyPauseFixture::ADMIN, 1, 'Second writer', null );
		self::assertSame( 'conflict', $outcome->status );
		self::assertSame( 'First writer', $this->record()->reason );
	}

	public function test_an_audit_failure_rolls_the_change_back(): void {
		$this->f->audit_fails = true;
		$outcome = $this->pause();
		self::assertSame( 'unavailable', $outcome->status );
		self::assertNull( $this->f->store->value, 'The unit of work undid the swap.' );
		self::assertFalse( $this->record()->paused() );
	}

	public function test_storage_failures_are_unavailable_not_guessed(): void {
		$this->f->store->fail_writes = true;
		self::assertSame( 'unavailable', $this->pause()->status );
		$this->f->store->fail_writes = false;
		$this->f->store->fail_reads  = true;
		self::assertSame( 'unavailable', $this->f->service()->resume( EmergencyPauseFixture::ADMIN, 1 )->status );
		self::assertFalse( $this->f->service()->read( 1 )->available );
		self::assertSame( 'temporarily_unavailable', $this->f->service()->read( 1 )->code );
	}

	public function test_a_closed_writer_refuses_every_change_but_still_reads(): void {
		$this->f->store->put( EmergencyPauseFixture::legacy( 'checkout_suspended', 3, 'incident_pause' ) );
		$this->f->writer = false;
		$service = $this->f->service();
		self::assertSame( 'writer_disabled', $service->resume( EmergencyPauseFixture::ADMIN, 3 )->status );
		self::assertSame( 'writer_disabled', $service->pause( EmergencyPauseFixture::ADMIN, 3, 'Courier strike', null )->status );
		self::assertFalse( $service->can_change( EmergencyPauseFixture::ADMIN ) );
		self::assertSame( 0, $this->f->store->writes );
		self::assertFalse( $service->read( 1 )->state?->enabled() );
	}

	public function test_old_state_formats_read_and_the_first_change_continues_their_revision(): void {
		$this->f->store->put( EmergencyPauseFixture::legacy( 'checkout_suspended', 6, 'maintenance_pause' ) );
		$read = $this->f->service()->read( 1 );
		self::assertTrue( $read->available );
		self::assertFalse( $read->state?->enabled() );
		self::assertSame( 6, $read->state?->revision );
		$outcome = $this->f->service()->update( EmergencyPauseFixture::ADMIN, 6, 'Planned maintenance window', $this->f->local( 900 ) );
		self::assertSame( 'saved', $outcome->status );
		self::assertSame( 7, $this->record()->revision );
		self::assertSame( 'maintenance_pause', $this->f->entries()[0]['previous_value']['legacy_reason_code'] );

		$open = new EmergencyPauseFixture();
		$open->store->put( EmergencyPauseFixture::legacy( 'enabled', 5, 'resume_verified' ) );
		self::assertTrue( $open->service()->read( 1 )->state?->enabled() );
		self::assertSame( 'saved', $open->service()->pause( EmergencyPauseFixture::ADMIN, 5, 'Courier strike', null )->status );
		self::assertSame( 6, $open->service()->current()->record->revision );
	}

	public function test_checkout_opens_at_the_end_time_and_the_automatic_resume_is_recorded_once(): void {
		$this->pause( $this->f->local( 600 ) );
		self::assertFalse( $this->f->service()->read( 1 )->state?->enabled() );
		$this->f->now += 600;
		$service = $this->f->service();
		$first   = $service->read( 1 );
		self::assertTrue( $first->state?->enabled(), 'Open from the end time on.' );
		self::assertSame( 3, $first->state?->revision );
		self::assertSame( [ 'emergency_pause.pause', 'emergency_pause.auto_resume' ], $this->f->actions() );
		$auto = $this->f->entries()[1];
		self::assertNull( $auto['actor_user_id'], 'No human actor.' );
		self::assertSame( 'checkout_suspended', $auto['previous_value']['state'] );
		self::assertSame( 'Courier strike', $auto['previous_value']['reason'] );
		self::assertSame( EmergencyPauseFixture::NOW + 600, $auto['previous_value']['ends_at'] );
		self::assertSame( 'enabled', $auto['new_value']['state'] );
		self::assertSame( EmergencyPauseFixture::NOW + 600, $auto['new_value']['at'] );

		$this->f->now += 60;
		self::assertTrue( $this->f->service()->read( 1 )->state?->enabled() );
		self::assertTrue( $this->f->service()->read( 1 )->state?->enabled() );
		self::assertCount( 2, $this->f->entries(), 'Later observations record nothing more.' );
		self::assertSame( 2, $this->f->store->writes );
		self::assertSame( 'auto_resume', $this->record()->last_action );
	}

	public function test_two_observers_of_a_passed_end_time_record_one_automatic_resume(): void {
		$this->pause( $this->f->local( 60 ) );
		$this->f->now += 120;
		$this->f->store->before_next_write = function ( InMemoryEmergencyPauseStore $store ): void {
			$other = new EmergencyPauseFixture();
			$other->store = $store;
			$other->audit = $this->f->audit;
			$other->now   = $this->f->now;
			$other->service()->read( 1 );
		};
		$read = $this->f->service()->read( 1 );
		self::assertTrue( $read->state?->enabled() );
		self::assertSame( [ 'emergency_pause.pause', 'emergency_pause.auto_resume' ], $this->f->actions() );
	}

	public function test_an_unrecorded_automatic_resume_still_opens_checkout_and_blocks_changes_until_recorded(): void {
		$this->pause( $this->f->local( 60 ) );
		$this->f->now += 61;
		$this->f->store->fail_writes = true;
		$service = $this->f->service();
		self::assertTrue( $service->read( 1 )->state?->enabled(), 'Customers are not kept out after the end time.' );
		self::assertFalse( $service->current()->persisted );
		self::assertSame( 'unavailable', $service->pause( EmergencyPauseFixture::ADMIN, 3, 'Courier strike again', null )->status );
		self::assertCount( 1, $this->f->entries() );
		$this->f->store->fail_writes = false;
		self::assertTrue( $this->f->service()->current()->persisted, 'The next observation records it.' );
		self::assertSame( [ 'emergency_pause.pause', 'emergency_pause.auto_resume' ], $this->f->actions() );
	}

	public function test_a_closed_writer_opens_checkout_at_the_end_time_without_recording(): void {
		$this->pause( $this->f->local( 60 ) );
		$this->f->now   += 61;
		$this->f->writer = false;
		self::assertTrue( $this->f->service()->read( 1 )->state?->enabled() );
		self::assertSame( 1, $this->f->store->writes );
		self::assertCount( 1, $this->f->entries() );
	}

	public function test_every_read_goes_to_the_store(): void {
		$service = $this->f->service();
		$service->read( 1 );
		$service->read( 1 );
		$service->confirm_enabled( 1, 1 );
		self::assertSame( 4, $this->f->store->reads, 'No request-level caching: confirm reads twice.' );
	}

	public function test_read_refuses_another_site(): void {
		self::assertSame( 'not_authorized', $this->f->service()->read( 2 )->code );
		self::assertSame( 'not_authorized', $this->f->service()->read( 0 )->code );
		self::assertSame( 0, $this->f->store->reads );
	}

	public function test_confirmation_sees_a_pause_committed_while_the_facts_were_compared(): void {
		$service = $this->f->service();
		self::assertTrue( $service->confirm_enabled( 1, 1, static fn (): bool => true )->available );
		self::assertSame( 'stale_revision', $service->confirm_enabled( 1, 1, static fn (): bool => false )->code );
		self::assertSame( 'stale_revision', $service->confirm_enabled( 1, 9 )->code );
		$during = $service->confirm_enabled( 1, 1, function (): bool {
			$this->f->service()->pause( EmergencyPauseFixture::OTHER_ADMIN, 1, 'Paused meanwhile', null );

			return true;
		} );
		self::assertFalse( $during->available );
		self::assertSame( 'checkout_suspended', $during->code );
		self::assertSame( 'checkout_suspended', $service->confirm_enabled( 1, 2 )->code );
	}
}
