<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\EmergencyPause;

use CetechDeliveryEngine\Application\EmergencyControl\EmergencyAdmissionControlInterface;
use CetechDeliveryEngine\Domain\Contracts\RequestContext;
use CetechDeliveryEngine\Domain\EmergencyControl\EmergencyControlReadResult;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseEndTime;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseInvalidInput;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseReason;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseRecord;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseRefusal;
use CetechDeliveryEngine\Support\Logger;

/**
 * Frank's decision 4: the portable emergency pause.
 *
 * - Reads come from the database on every call (checkout admission included), so a stale
 *   persistent object cache can never reopen or close checkout.
 * - Writes are a compare-and-swap on the stored value, which carries the revision, plus an audit
 *   row; staff writes run in one database transaction so a change is never left unrecorded.
 * - Only an authorized administrator may pause, resume or change the pause (checked here for
 *   every action, in addition to the form's own check).
 * - A pause whose end time has passed is open. The first observation records the automatic
 *   resume; until that succeeds the open state is used without being written.
 */
final class EmergencyPauseService implements EmergencyAdmissionControlInterface {

	/** @var \Closure(int): bool */
	private \Closure $authorize;

	/** @var \Closure(): int */
	private \Closure $clock;

	/** @var \Closure(callable): mixed */
	private \Closure $unit;

	/** @var \Closure(): int */
	private \Closure $site;

	/** @var \Closure(): \DateTimeZone */
	private \Closure $timezone;

	/** @var array<int, true> Revisions whose automatic resume already failed in this request. */
	private array $auto_resume_failed = [];

	/**
	 * @param callable(int): bool        $authorize Receives the acting user id; true only for an administrator acting as themself.
	 * @param callable(): int|null       $clock     Unix time.
	 * @param callable(callable): mixed|null $unit  Runs a staff write in one transaction.
	 * @param callable(): int|null       $site      The current site id.
	 * @param callable(): \DateTimeZone|null $timezone The site time zone.
	 */
	public function __construct(
		private EmergencyPauseStore $store,
		private EmergencyPauseAuditTrail $audit,
		callable $authorize,
		?callable $clock = null,
		?callable $unit = null,
		private bool $writer_enabled = true,
		?callable $site = null,
		?callable $timezone = null,
		private ?Logger $logger = null
	) {
		$this->authorize = \Closure::fromCallable( $authorize );
		$this->clock     = null === $clock ? static fn (): int => time() : \Closure::fromCallable( $clock );
		$this->unit      = null === $unit ? static fn ( callable $work ): mixed => $work() : \Closure::fromCallable( $unit );
		$this->site      = null === $site ? static fn (): int => function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1 : \Closure::fromCallable( $site );
		$this->timezone  = null === $timezone
			? static fn (): \DateTimeZone => function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' )
			: \Closure::fromCallable( $timezone );
	}

	public function writer_enabled(): bool {
		return $this->writer_enabled;
	}

	public function can_change( int $actor ): bool {
		return $this->writer_enabled && $this->authorized( $actor );
	}

	public function timezone(): \DateTimeZone {
		return ( $this->timezone )();
	}

	public function now(): int {
		return ( $this->clock )();
	}

	/**
	 * The effective state for staff screens.
	 *
	 * @throws \Throwable when the state cannot be read; callers show it as unknown.
	 */
	public function current(): EmergencyPauseSnapshot {
		return $this->observe();
	}

	/** @return list<EmergencyPauseHistoryEntry> */
	public function history( int $limit = EmergencyPauseAuditTrail::HISTORY_LIMIT ): array {
		return $this->audit->recent( ( $this->site )(), $limit );
	}

	public function read( int $site_id, ?RequestContext $request = null ): EmergencyControlReadResult {
		$request ??= RequestContext::create();
		if ( $site_id < 1 || $site_id !== ( $this->site )() ) {
			return EmergencyControlReadResult::unavailable( 'not_authorized', $request );
		}
		try {
			$now = $this->now();

			return EmergencyControlReadResult::ready( $this->observe( $now )->control_state( $now ) );
		} catch ( \Throwable ) {
			return EmergencyControlReadResult::unavailable( 'temporarily_unavailable', $request );
		}
	}

	/**
	 * The state is read before and after the request-local facts check. A pause committed while
	 * the facts were compared is seen by the second read, so no admission outlives it.
	 */
	public function confirm_enabled( int $site_id, int $expected_revision, ?callable $unchanged_facts = null, ?RequestContext $request = null ): EmergencyControlReadResult {
		$request ??= RequestContext::create();
		if ( $expected_revision < 1 ) {
			return EmergencyControlReadResult::unavailable( 'not_authorized', $request );
		}
		$first = $this->read( $site_id, $request );
		$check = $this->expect_open( $first, $expected_revision, $request );
		if ( null !== $check ) {
			return $check;
		}
		try {
			if ( null !== $unchanged_facts && true !== $unchanged_facts() ) {
				return EmergencyControlReadResult::unavailable( 'stale_revision', $request );
			}
		} catch ( \Throwable ) {
			return EmergencyControlReadResult::unavailable( 'stale_revision', $request );
		}
		$second = $this->read( $site_id, $request );

		return $this->expect_open( $second, $expected_revision, $request ) ?? $second;
	}

	public function pause( int $actor, int $expected_revision, mixed $reason, mixed $end_time ): EmergencyPauseOutcome {
		$gate = $this->gate( $actor );
		if ( null !== $gate ) {
			return $gate;
		}
		$now = $this->now();
		try {
			$parsed_reason = EmergencyPauseReason::parse( $reason );
			$ends_at       = EmergencyPauseEndTime::parse( $end_time, $this->timezone(), $now );
		} catch ( EmergencyPauseInvalidInput $invalid ) {
			return EmergencyPauseOutcome::invalid( $invalid->field_code );
		}

		return $this->change( 'pause', $actor, $expected_revision, $now, static fn ( EmergencyPauseRecord $record ): EmergencyPauseRecord => $record->pause( $actor, $now, $parsed_reason, $ends_at ) );
	}

	/** Change the reason or the end time of the current pause. An empty end time removes it. */
	public function update( int $actor, int $expected_revision, mixed $reason, mixed $end_time ): EmergencyPauseOutcome {
		$gate = $this->gate( $actor );
		if ( null !== $gate ) {
			return $gate;
		}
		$now = $this->now();
		try {
			$parsed_reason = EmergencyPauseReason::parse( $reason );
			$ends_at       = EmergencyPauseEndTime::parse( $end_time, $this->timezone(), $now );
		} catch ( EmergencyPauseInvalidInput $invalid ) {
			return EmergencyPauseOutcome::invalid( $invalid->field_code );
		}

		return $this->change( 'update', $actor, $expected_revision, $now, static fn ( EmergencyPauseRecord $record ): ?EmergencyPauseRecord => $record->update( $actor, $now, $parsed_reason, $ends_at ) );
	}

	public function resume( int $actor, int $expected_revision ): EmergencyPauseOutcome {
		$gate = $this->gate( $actor );
		if ( null !== $gate ) {
			return $gate;
		}
		$now = $this->now();

		return $this->change( 'resume', $actor, $expected_revision, $now, static fn ( EmergencyPauseRecord $record ): EmergencyPauseRecord => $record->resume( $actor, $now ) );
	}

	private function gate( int $actor ): ?EmergencyPauseOutcome {
		if ( ! $this->authorized( $actor ) ) {
			return EmergencyPauseOutcome::not_authorized();
		}

		return $this->writer_enabled ? null : EmergencyPauseOutcome::writer_disabled();
	}

	private function authorized( int $actor ): bool {
		try {
			return $actor > 0 && true === ( $this->authorize )( $actor );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * @param \Closure(EmergencyPauseRecord): ?EmergencyPauseRecord $transition
	 */
	private function change( string $action, int $actor, int $expected_revision, int $now, \Closure $transition ): EmergencyPauseOutcome {
		try {
			$current = $this->observe();
		} catch ( \Throwable ) {
			return EmergencyPauseOutcome::unavailable();
		}
		if ( ! $current->persisted ) {
			// The automatic resume is not recorded yet; a change on top of it would skip that record.
			return EmergencyPauseOutcome::unavailable();
		}
		if ( $current->record->revision !== $expected_revision ) {
			return EmergencyPauseOutcome::conflict( $current );
		}
		try {
			$after = $transition( $current->record );
		} catch ( EmergencyPauseRefusal $refusal ) {
			return EmergencyPauseOutcome::refused( $refusal->reason_code, $current );
		} catch ( EmergencyPauseInvalidInput $invalid ) {
			return EmergencyPauseOutcome::invalid( $invalid->field_code );
		}
		if ( null === $after ) {
			return EmergencyPauseOutcome::unchanged( $current );
		}
		try {
			$json = $after->to_json();
		} catch ( EmergencyPauseInvalidInput $invalid ) {
			return EmergencyPauseOutcome::invalid( $invalid->field_code );
		}
		// Authority is checked again immediately before the write.
		if ( ! $this->authorized( $actor ) ) {
			return EmergencyPauseOutcome::not_authorized();
		}
		$conflict = false;
		try {
			( $this->unit )(
				function () use ( $current, $after, $json, $action, $actor, $now, &$conflict ): void {
					$swapped = null === $current->stored ? $this->store->insert( $json ) : $this->store->compare_and_swap( $current->stored, $json );
					if ( ! $swapped ) {
						$conflict = true;
						throw new EmergencyPauseStorageException();
					}
					if ( ! $this->audit->record( $action, $actor, $current->record, $after, $now ) ) {
						throw new EmergencyPauseStorageException();
					}
				}
			);
		} catch ( \Throwable ) {
			$this->invalidate_quietly();
			if ( ! $conflict ) {
				$this->log( 'Emergency pause change could not be confirmed.', $action );

				return EmergencyPauseOutcome::unavailable();
			}
			try {
				return EmergencyPauseOutcome::conflict( $this->load() );
			} catch ( \Throwable ) {
				return EmergencyPauseOutcome::conflict( null );
			}
		}
		$this->invalidate_quietly();

		return EmergencyPauseOutcome::saved( $action, new EmergencyPauseSnapshot( $after, $json, $current->row_id ) );
	}

	private function load(): EmergencyPauseSnapshot {
		$site = ( $this->site )();
		$row  = $this->store->read();

		return null === $row ? EmergencyPauseSnapshot::absent( $site ) : EmergencyPauseSnapshot::stored( $site, $row );
	}

	private function observe( ?int $now = null ): EmergencyPauseSnapshot {
		$snapshot = $this->load();
		$now    ??= $this->now();
		if ( ! $snapshot->record->expired( $now ) ) {
			return $snapshot;
		}
		$resumed = $snapshot->record->auto_resume( $now );
		$json    = $resumed->to_json();
		if ( $this->writer_enabled && null !== $snapshot->stored && ! isset( $this->auto_resume_failed[ $snapshot->record->revision ] ) ) {
			try {
				// Autocommit statements only: this can run inside a customer's checkout request.
				if ( $this->store->compare_and_swap( $snapshot->stored, $json ) ) {
					$this->invalidate_quietly();
					if ( ! $this->audit->record( 'auto_resume', null, $snapshot->record, $resumed, $now ) ) {
						$this->log( 'Emergency pause automatic resume was saved but its audit row was not.', 'auto_resume' );
					}

					return new EmergencyPauseSnapshot( $resumed, $json, $snapshot->row_id );
				}
				// Another request changed the state first; use what it stored.
				$again = $this->load();
				if ( ! $again->record->expired( $now ) ) {
					return $again;
				}
				$snapshot = $again;
				$resumed  = $again->record->auto_resume( $now );
				$json     = $resumed->to_json();
			} catch ( \Throwable ) {
				$this->auto_resume_failed[ $snapshot->record->revision ] = true;
				$this->log( 'Emergency pause automatic resume could not be recorded.', 'auto_resume' );
			}
		}

		return new EmergencyPauseSnapshot( $resumed, $snapshot->stored, $snapshot->row_id, false, $json );
	}

	private function expect_open( EmergencyControlReadResult $read, int $expected_revision, RequestContext $request ): ?EmergencyControlReadResult {
		if ( ! $read->available || null === $read->state ) {
			return $read;
		}
		if ( ! $read->state->enabled() ) {
			return EmergencyControlReadResult::unavailable( 'checkout_suspended', $request );
		}

		return $read->state->revision === $expected_revision ? null : EmergencyControlReadResult::unavailable( 'stale_revision', $request );
	}

	private function invalidate_quietly(): void {
		try {
			$this->store->invalidate();
		} catch ( \Throwable ) {
			// Reads never use the object cache, so a missed deletion cannot change admission.
		}
	}

	private function log( string $message, string $action ): void {
		try {
			$this->logger?->error( $message, [ 'action' => $action ] );
		} catch ( \Throwable ) {
			// Logging never changes the outcome.
		}
	}
}
