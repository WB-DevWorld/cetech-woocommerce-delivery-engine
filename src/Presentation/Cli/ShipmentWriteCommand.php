<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Cli;

use CetechDeliveryEngine\Application\Shipment\ShipmentDispatchDate;
use CetechDeliveryEngine\Application\Shipment\ShipmentEtaService;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusChangeRequest;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusTransitionPolicy;
use CetechDeliveryEngine\Application\Shipment\ShipmentTrackingInput;
use CetechDeliveryEngine\Application\Shipment\ShipmentTrackingService;
use CetechDeliveryEngine\Application\Shipment\TrackingUrl;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Presentation\Admin\PromiseShipmentLegacyEtaGuard;

/**
 * `wp cetech-de shipment set-…`: the changes staff make on the Shipments screen, through the same
 * services, permissions and switch. Each change is confirmed against the values that were shown;
 * if the shipment changed meanwhile, nothing is written.
 */
final class ShipmentWriteCommand extends CliCommand {

	private const SWITCH = 'enable_shipment_records';

	/** Option => the tracking field it sets. */
	private const TRACKING = [
		'carrier'         => 'carrier',
		'tracking-number' => 'tracking_number',
		'tracking-url'    => 'tracking_url',
		'dispatch-date'   => 'dispatch_date',
		'public-note'     => 'public_note',
	];

	public static function commands(): array {
		return [ 'shipment set-status' => 'set_status', 'shipment set-tracking' => 'set_tracking', 'shipment set-estimate' => 'set_estimate' ];
	}

	/**
	 * Changes the status of one shipment.
	 *
	 * ## OPTIONS
	 *
	 * <shipment>
	 * : Shipment ID.
	 *
	 * <status>
	 * : The new status, for example processing, dispatched or delivered.
	 *
	 * [--reason=<text>]
	 * : Private reason. Required for delayed, failed_attempt, returned_to_store, cancelled, leaving delayed, and corrections.
	 *
	 * [--correction]
	 * : Allow a change outside the normal order, to correct a mistake.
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
	 *     wp cetech-de shipment set-status 15 dispatched --user=ama
	 *     wp cetech-de shipment set-status 15 delayed --reason="Road closed" --user=ama --yes
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function set_status( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format = $input->format();
				$actor  = $this->writer( 'update_shipment_status' );
				$target = ShipmentStatus::tryFrom( $input->argument( 1, 'The new status' ) );
				if ( null === $target ) {
					throw new CliFailure( sprintf( 'The new status must be one of: %s.', implode( ', ', ShipmentStatus::values() ) ) );
				}
				$reason     = $input->text( 'reason' );
				$correction = $input->flag( 'correction' );
				$before     = $this->find( $input );
				if ( $before->status !== $target ) {
					if ( ! $target->applies_to( $before->fulfilment_choice ) ) {
						throw new CliFailure( sprintf( 'The status %s does not fit this record. Pickups are collected, deliveries are delivered.', $target->value ) );
					}
					if ( ! $correction && ! ShipmentStatusTransitionPolicy::allows_normal( $before->status, $target, $before->fulfilment_choice ) ) {
						throw new CliFailure( sprintf( 'A shipment cannot normally go from %s to %s. Use --correction only to correct a mistake.', $before->status->value, $target->value ) );
					}
					if ( '' === $reason && ShipmentStatusTransitionPolicy::requires_reason( $before->status, $target, $correction ) ) {
						throw new CliFailure( 'Add --reason for this change.' );
					}
				}
				$plan = [ 'shipment' => $before->id, 'field' => 'status', 'from' => $before->status->value, 'to' => $target->value ];

				return $this->change(
					$input,
					$format,
					[ $plan ],
					static fn ( Shipment $shipment ): array => [ $shipment->status ],
					$before,
					fn (): object => $this->service( ShipmentStatusService::class )->change(
						$before->id,
						$target,
						$correction ? ShipmentStatusChangeRequest::staff_correction( $reason, $actor ) : ShipmentStatusChangeRequest::staff_normal( $reason, $actor )
					)
				);
			}
		);
	}

	/**
	 * Changes tracking details of one shipment. Customers can see them.
	 *
	 * Only the options you give are changed. An empty value, such as --carrier="", clears a field.
	 * The shipment status does not change.
	 *
	 * ## OPTIONS
	 *
	 * <shipment>
	 * : Shipment ID.
	 *
	 * [--carrier=<name>]
	 * : Carrier name.
	 *
	 * [--tracking-number=<number>]
	 * : Tracking number.
	 *
	 * [--tracking-url=<address>]
	 * : Tracking web address, starting with http or https.
	 *
	 * [--dispatch-date=<date>]
	 * : Dispatch date in the shop's time zone, as YYYY-MM-DD.
	 *
	 * [--public-note=<text>]
	 * : Note that the customer can read.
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
	 *     wp cetech-de shipment set-tracking 15 --carrier="Own rider" --dispatch-date=2027-01-18 --user=ama
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function set_tracking( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format = $input->format();
				$actor  = $this->writer( 'manage_shipments' );
				$before = $this->find( $input );
				$old    = self::tracking( $before );
				$new    = $old;
				foreach ( self::TRACKING as $option => $field ) {
					if ( $input->given( $option ) ) {
						$new[ $field ] = $input->text( $option );
					}
				}
				if ( [] === array_filter( array_keys( self::TRACKING ), $input->given( ... ) ) ) {
					throw new CliFailure( sprintf( 'Give at least one of: --%s.', implode( ', --', array_keys( self::TRACKING ) ) ) );
				}
				self::check_tracking( $new );
				$plan = [];
				foreach ( $new as $field => $value ) {
					if ( $value !== $old[ $field ] ) {
						$plan[] = [ 'shipment' => $before->id, 'field' => $field, 'from' => $old[ $field ], 'to' => $value ];
					}
				}

				return $this->change(
					$input,
					$format,
					$plan,
					self::tracking( ... ),
					$before,
					fn (): object => $this->service( ShipmentTrackingService::class )->save( $before->id, new ShipmentTrackingInput( ...$new ), $actor )
				);
			}
		);
	}

	/**
	 * Changes the current delivery estimate of one shipment. The original estimate is kept.
	 *
	 * Orders with a protected Service Promise are refused; use the Shipments screen for them.
	 *
	 * ## OPTIONS
	 *
	 * <shipment>
	 * : Shipment ID.
	 *
	 * <estimate>
	 * : The estimate as customers read it, for example "Tuesday 19 January".
	 *
	 * --reason=<text>
	 * : Private reason.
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
	 *     wp cetech-de shipment set-estimate 15 "Tuesday 19 January" --reason="Rider unwell" --user=ama
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function set_estimate( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format   = $input->format();
				$actor    = $this->writer( 'update_shipment_status' );
				$estimate = $input->argument( 1, 'The new estimate' );
				$reason   = $input->required_text( 'reason' );
				$before   = $this->find( $input );
				if ( strlen( $estimate ) > ShipmentEtaService::ETA_MAX ) {
					throw new CliFailure( 'The new estimate is too long.' );
				}
				if ( ! PromiseShipmentLegacyEtaGuard::allows_text_edit( $before ) ) {
					throw new CliFailure( 'This estimate cannot be changed here: its order cannot be read, or it has a protected Service Promise. Use the Shipments screen.' );
				}
				$old  = trim( (string) $before->eta_current );
				$plan = $old === $estimate ? [] : [ [ 'shipment' => $before->id, 'field' => 'current_estimate', 'from' => $old, 'to' => $estimate ] ];

				return $this->change(
					$input,
					$format,
					$plan,
					static fn ( Shipment $shipment ): array => [ $shipment->eta_current ],
					$before,
					fn (): object => $this->service( ShipmentEtaService::class )->update_current( $before->id, $estimate, $reason, $actor )
				);
			}
		);
	}

	/**
	 * @param list<array{shipment: int, field: string, from: string, to: string}> $plan
	 * @param callable(Shipment): array<mixed>                                    $facts What the person was shown.
	 * @param callable(): object                                                  $save  The service result (`ok`, `message`).
	 */
	private function change( CliArguments $input, string $format, array $plan, callable $facts, Shipment $before, callable $save ): int {
		$plan = array_values( array_filter( $plan, static fn ( array $row ): bool => $row['from'] !== $row['to'] ) );
		$show = fn ( string $result ) => $this->out->rows( $format, array_map( static fn ( array $row ): array => $row + [ 'result' => $result ], $plan ), [ 'shipment', 'field', 'from', 'to', 'result' ] );
		if ( [] === $plan ) {
			$show( 'unchanged' );
			$this->out->note( $format, 'The shipment already has these values. Nothing was changed.' );
			return 0;
		}
		if ( $input->flag( 'dry-run' ) ) {
			$show( 'not saved' );
			$this->out->note( $format, 'Nothing was changed.' );
			return 0;
		}
		$words = array_map( static fn ( array $row ): string => sprintf( '%s from "%s" to "%s"', $row['field'], $row['from'], $row['to'] ), $plan );
		$this->confirm_or_fail( $input, sprintf( 'Shipment %d: change %s?', $before->id, implode( ', ', $words ) ) );

		$now = $this->shipments()->findById( $before->id );
		if ( null === $now || $facts( $now ) !== $facts( $before ) ) {
			throw new CliFailure( 'The shipment changed in the meantime. Nothing was changed here; look at it and try again.' );
		}
		$result = $save();
		if ( ! $result->ok ) {
			throw new CliFailure( $result->message );
		}
		$show( 'saved' );

		return 0;
	}

	private function writer( string $capability ): int {
		if ( ! $this->service( FeatureFlags::class )->is_enabled( self::SWITCH ) ) {
			throw new CliFailure( 'Shipment records are switched off (' . self::SWITCH . '), so they cannot be changed.' );
		}

		return $this->actor_or_fail( $capability );
	}

	/** @return array{carrier: string, tracking_number: string, tracking_url: string, dispatch_date: string, public_note: string} */
	private static function tracking( Shipment $shipment ): array {
		return [
			'carrier'         => trim( (string) $shipment->tracking_carrier_display ),
			'tracking_number' => trim( (string) $shipment->tracking_number ),
			'tracking_url'    => trim( (string) $shipment->tracking_url ),
			'dispatch_date'   => ShipmentDispatchDate::to_staff_date( $shipment->dispatch_at ),
			'public_note'     => trim( (string) $shipment->public_note ),
		];
	}

	/**
	 * The service checks again when it saves; this lets a dry run find the same mistakes.
	 *
	 * @param array<string, string> $values
	 */
	private static function check_tracking( array $values ): void {
		try {
			TrackingUrl::normalize( $values['tracking_url'] );
		} catch ( \InvalidArgumentException ) {
			throw new CliFailure( '--tracking-url must be a valid web address that starts with http or https.' );
		}
		try {
			ShipmentDispatchDate::from_staff_date( $values['dispatch_date'] );
		} catch ( \InvalidArgumentException ) {
			throw new CliFailure( '--dispatch-date must be a real date, as YYYY-MM-DD.' );
		}
		foreach ( [ 'carrier' => ShipmentTrackingService::CARRIER_MAX, 'tracking_number' => ShipmentTrackingService::TRACKING_NUMBER_MAX, 'public_note' => ShipmentTrackingService::PUBLIC_NOTE_MAX ] as $field => $max ) {
			if ( strlen( $values[ $field ] ) > $max ) {
				throw new CliFailure( sprintf( '--%s is too long.', str_replace( '_', '-', $field ) ) );
			}
		}
	}

	private function find( CliArguments $input ): Shipment {
		$id       = $input->id_argument( 0, 'The shipment ID' );
		$shipment = $this->shipments()->findById( $id );
		if ( null === $shipment ) {
			throw new CliFailure( sprintf( 'Shipment %d was not found.', $id ) );
		}

		return $shipment;
	}

	private function shipments(): ShipmentRepositoryInterface {
		return $this->service( ShipmentRepositoryInterface::class );
	}
}
