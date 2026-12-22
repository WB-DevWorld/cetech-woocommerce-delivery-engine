<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Cli;

use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseAuditTrail;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseHistoryEntry;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseSnapshot;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStore;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\EmergencyPauseModule;
use CetechDeliveryEngine\Domain\Audit\AuditLogRepositoryInterface;

/**
 * Read-only `wp cetech-de pause` commands.
 *
 * The state comes straight from the pause store. EmergencyPauseService is not used, because its
 * reads record the automatic resume once an end time has passed, and these commands write nothing.
 * The store reads the same option as the earlier control, so the state is right with the pause
 * switch on or off.
 */
final class PauseReadCommand extends CliCommand {

	public static function commands(): array {
		return [ 'pause status' => 'status', 'pause history' => 'history' ];
	}

	/**
	 * Shows whether checkout is paused.
	 *
	 * With --exit-code the command exits with 1 while checkout is paused, for monitoring scripts.
	 *
	 * ## OPTIONS
	 *
	 * [--exit-code]
	 * : Exit with code 1 while checkout is paused.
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
	 *     wp cetech-de pause status
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function status( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format = $input->format();
				try {
					$row    = $this->service( EmergencyPauseStore::class )->read();
					$record = ( null === $row ? EmergencyPauseSnapshot::absent( self::site() ) : EmergencyPauseSnapshot::stored( self::site(), $row ) )->record;
				} catch ( \Throwable ) {
					throw new CliFailure( 'The pause state cannot be read, so it is unknown. Do not assume that checkout is open.' );
				}
				$ended  = $record->expired( time() );
				$paused = $record->paused() && ! $ended;
				$this->out->record(
					$format,
					[
						'checkout'           => $paused ? 'paused' : 'open',
						'reason'             => $paused ? ( '' !== $record->reason ? $record->reason : $record->legacy_reason_code ) : null,
						'paused_at'          => $paused ? self::time( $record->paused_at ) : null,
						'paused_by_user_id'  => $paused ? $record->paused_by : null,
						'ends_at'            => $paused ? self::time( $record->ends_at ) : null,
						'last_change_at'     => self::time( $record->changed_at ),
						'revision'           => $record->revision,
						'pause_switch_on'    => $this->service( FeatureFlags::class )->is_enabled( EmergencyPauseModule::SWITCH ),
						'changes_locked'     => EmergencyPauseModule::writer_disabled(),
					]
				);
				if ( $ended ) {
					$this->out->note( $format, sprintf( 'The last pause ended at %s. The automatic resume is not recorded yet.', (string) self::time( $record->ends_at ) ) );
				}

				return $paused && $input->flag( 'exit-code' ) ? 1 : 0;
			}
		);
	}

	/**
	 * Shows who paused and resumed checkout, newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : How many entries, at most 100.
	 * ---
	 * default: 20
	 * ---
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
	 *     wp cetech-de pause history --limit=5
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function history( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format  = $input->format();
				$entries = ( new EmergencyPauseAuditTrail( $this->service( AuditLogRepositoryInterface::class ) ) )->recent( self::site(), $input->number( 'limit', EmergencyPauseAuditTrail::HISTORY_LIMIT, 100 ) );
				$rows    = array_map(
					static fn ( EmergencyPauseHistoryEntry $entry ): array => [
						'at'       => self::time( $entry->at ),
						'action'   => $entry->action,
						'user_id'  => $entry->actor_user_id,
						'reason'   => '' !== $entry->reason ? $entry->reason : $entry->legacy_reason_code,
						'ends_at'  => self::time( $entry->ends_at ),
						'revision' => $entry->revision_after,
					],
					$entries
				);
				$this->out->rows( $format, $rows, [ 'at', 'action', 'user_id', 'reason', 'ends_at', 'revision' ] );

				return 0;
			}
		);
	}

	private static function site(): int {
		return function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
	}

	private static function time( ?int $epoch ): ?string {
		return null === $epoch ? null : gmdate( 'Y-m-d\TH:i:s\Z', $epoch );
	}
}
