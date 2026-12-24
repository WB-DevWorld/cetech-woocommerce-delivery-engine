<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Cli;

use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseService;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseSnapshot;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStore;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\EmergencyPauseModule;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseEndTime;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseInvalidInput;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseReason;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseRecord;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseRefusal;
use CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseControlScreen;

/**
 * `wp cetech-de pause start|change|resume`: the same pause as the wp-admin screen, through the
 * same service, for an administrator named with `--user`.
 *
 * The revision that was shown is passed to the service, so a change another administrator made
 * while this one was being confirmed is never overwritten.
 */
final class PauseWriteCommand extends CliCommand {

	/** The pause service for WP-CLI, bound by CliModule; the wp-admin one accepts wp-admin requests only. */
	public const SERVICE = 'cetech_de.cli.emergency_pause';

	public static function commands(): array {
		return [ 'pause start' => 'start', 'pause change' => 'change', 'pause resume' => 'resume' ];
	}

	/**
	 * Pauses checkout for every customer.
	 *
	 * ## OPTIONS
	 *
	 * --reason=<text>
	 * : Why checkout is paused, 3 to 500 characters. Staff see it; customers do not.
	 *
	 * [--ends-at=<time>]
	 * : When checkout opens again by itself, in the shop's time zone, as "YYYY-MM-DD HH:MM".
	 *
	 * [--dry-run]
	 * : Show the change without making it.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp cetech-de pause start --reason="Flooding in Accra" --ends-at="2027-01-18 14:00" --user=ama
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function start( array $args, array $assoc ): void {
		$this->change_state(
			$args,
			$assoc,
			'Pause checkout for every customer?',
			static fn ( CliArguments $input ): array => [ $input->required_text( 'reason' ), $input->text( 'ends-at' ) ],
			static fn ( EmergencyPauseRecord $record, int $actor, int $now, string $reason, ?int $ends_at ): EmergencyPauseRecord => $record->pause( $actor, $now, $reason, $ends_at ),
			'pause'
		);
	}

	/**
	 * Changes the reason or the end time of the current pause.
	 *
	 * ## OPTIONS
	 *
	 * [--reason=<text>]
	 * : New reason. The current one is kept when this is left out.
	 *
	 * [--ends-at=<time>]
	 * : New end time in the shop's time zone, as "YYYY-MM-DD HH:MM". The current one is kept when this is left out.
	 *
	 * [--clear-end]
	 * : Remove the end time, so checkout stays paused until someone resumes it.
	 *
	 * [--dry-run]
	 * : Show the change without making it.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp cetech-de pause change --ends-at="2027-01-18 18:00" --user=ama
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function change( array $args, array $assoc ): void {
		$this->change_state(
			$args,
			$assoc,
			'Change the current pause? Checkout stays paused.',
			static function ( CliArguments $input, EmergencyPauseRecord $record, \DateTimeZone $timezone ): array {
				$clear = $input->flag( 'clear-end' );
				if ( $clear && $input->given( 'ends-at' ) ) {
					throw new CliFailure( 'Use --ends-at or --clear-end, not both.' );
				}
				if ( ! $clear && ! $input->given( 'ends-at' ) && ! $input->given( 'reason' ) ) {
					throw new CliFailure( 'Give --reason, --ends-at or --clear-end.' );
				}
				$ends = match ( true ) {
					$clear || ( ! $input->given( 'ends-at' ) && null === $record->ends_at ) => '',
					$input->given( 'ends-at' ) => $input->required_text( 'ends-at' ),
					default                    => ( new \DateTimeImmutable( '@' . $record->ends_at ) )->setTimezone( $timezone )->format( 'Y-m-d H:i:s' ),
				};

				return [ $input->given( 'reason' ) ? $input->required_text( 'reason' ) : $record->reason, $ends ];
			},
			static fn ( EmergencyPauseRecord $record, int $actor, int $now, string $reason, ?int $ends_at ): ?EmergencyPauseRecord => $record->update( $actor, $now, $reason, $ends_at ),
			'update'
		);
	}

	/**
	 * Opens checkout again.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Show the change without making it.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp cetech-de pause resume --user=ama
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function resume( array $args, array $assoc ): void {
		$this->change_state(
			$args,
			$assoc,
			'Open checkout for every customer?',
			null,
			static fn ( EmergencyPauseRecord $record, int $actor, int $now ): EmergencyPauseRecord => $record->resume( $actor, $now ),
			'resume'
		);
	}

	/**
	 * @param list<string>                   $args
	 * @param array<string, string|int|bool> $assoc
	 * @param (\Closure(CliArguments, EmergencyPauseRecord, \DateTimeZone): array{string, string})|null $terms Reason and end time; null when the change has none.
	 * @param \Closure                       $preview The record after the change, computed without saving.
	 */
	private function change_state( array $args, array $assoc, string $question, ?\Closure $terms, \Closure $preview, string $action ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ) use ( $question, $terms, $preview, $action ): int {
				$format = $input->format();
				if ( ! $this->service( FeatureFlags::class )->is_enabled( EmergencyPauseModule::SWITCH ) ) {
					throw new CliFailure( 'The emergency pause is switched off (' . EmergencyPauseModule::SWITCH . '). Use the checkout control on the Delivery Engine Settings page.' );
				}
				$service = $this->pauses();
				if ( ! $service->writer_enabled() ) {
					throw new CliFailure( 'Pause changes are locked by ' . EmergencyPauseModule::WRITER_DISABLED_CONSTANT . ' in wp-config.php.' );
				}
				$actor = $this->actor_or_fail( EmergencyPauseControlScreen::CAPABILITY );
				$now   = $service->now();
				$shown = $this->shown( $now );
				try {
					$given = null === $terms ? [] : $terms( $input, $shown, $service->timezone() );
					$check = [] === $given ? [] : [ EmergencyPauseReason::parse( $given[0] ), EmergencyPauseEndTime::parse( $given[1], $service->timezone(), $now ) ];
					$after = $preview( $shown, $actor, $now, ...$check );
				} catch ( EmergencyPauseInvalidInput $invalid ) {
					throw new CliFailure( self::explain( $invalid->field_code ) );
				} catch ( EmergencyPauseRefusal $refusal ) {
					throw new CliFailure( self::explain( $refusal->reason_code ) );
				}
				if ( null === $after ) {
					$this->show( $format, $shown, 'unchanged' );
					return 0;
				}
				if ( $input->flag( 'dry-run' ) ) {
					$this->show( $format, $after, 'not saved' );
					return 0;
				}
				$this->confirm_or_fail( $input, $question );

				$outcome = $service->$action( $actor, $shown->revision, ...$given );
				if ( ! $outcome->saved_change() && 'unchanged' !== $outcome->status ) {
					throw new CliFailure( self::explain( $outcome->code ) );
				}
				$this->show( $format, $outcome->snapshot->record, $outcome->saved_change() ? 'saved' : 'unchanged' );

				return 0;
			}
		);
	}

	/** The state a person sees: a pause whose end time has passed is open, and reading it writes nothing. */
	private function shown( int $now ): EmergencyPauseRecord {
		try {
			$site   = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
			$row    = $this->service( EmergencyPauseStore::class )->read();
			$record = ( null === $row ? EmergencyPauseSnapshot::absent( $site ) : EmergencyPauseSnapshot::stored( $site, $row ) )->record;
		} catch ( \Throwable ) {
			throw new CliFailure( 'The pause state cannot be read, so nothing was changed. Do not assume that checkout is open.' );
		}

		return $record->expired( $now ) ? $record->auto_resume( $now ) : $record;
	}

	private function show( string $format, EmergencyPauseRecord $record, string $result ): void {
		$this->out->record(
			$format,
			[
				'result'   => $result,
				'checkout' => $record->paused() ? 'paused' : 'open',
				'reason'   => $record->paused() ? $record->reason : null,
				'ends_at'  => null === $record->ends_at ? null : gmdate( 'Y-m-d\TH:i:s\Z', $record->ends_at ),
				'revision' => $record->revision,
			]
		);
	}

	private static function explain( string $code ): string {
		return match ( $code ) {
			'already_paused'        => 'Checkout is already paused. Use "wp cetech-de pause change" to change the reason or end time.',
			'not_paused'            => 'Checkout is not paused.',
			'stale_revision'        => 'Someone else changed the pause in the meantime. Nothing was changed here; run "wp cetech-de pause status" and try again.',
			'reason_required'       => 'Give a reason with --reason.',
			'reason_too_short',
			'reason_too_long',
			'reason_too_large'      => 'The reason must be 3 to 500 characters.',
			'reason_not_plain_text' => 'The reason must be one line of plain text.',
			'end_time_invalid'      => '--ends-at must be a real time in the shop\'s time zone, as "YYYY-MM-DD HH:MM".',
			'end_time_past'         => '--ends-at must be in the future.',
			'not_authorized'        => 'This user may not change the pause.',
			'outcome_unknown'       => 'The change could not be confirmed. Run "wp cetech-de pause status" to see whether checkout is paused.',
			default                 => 'The pause was not changed (' . $code . ').',
		};
	}

	private function pauses(): EmergencyPauseService {
		return $this->services->get( self::SERVICE );
	}
}
