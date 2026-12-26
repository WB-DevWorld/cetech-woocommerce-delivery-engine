<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Cli;

use CetechDeliveryEngine\Application\Api\PublicGroupReference;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentPublicView;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentEvent;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;

/**
 * Read-only `wp cetech-de shipment` commands.
 *
 * Records use the API's allow-list (ShipmentPublicView), so a pasted terminal or a saved file
 * never holds a customer name, supplier, origin, cost, rate card or private note.
 */
final class ShipmentReadCommand extends CliCommand {

	private const MAX_PER_PAGE = 100;

	public static function commands(): array {
		return [ 'shipment list' => 'list', 'shipment get' => 'get', 'shipment history' => 'history' ];
	}

	/**
	 * Lists shipments, most recently changed first.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Only this status, for example awaiting_fulfilment, dispatched or delivered.
	 *
	 * [--order=<id>]
	 * : Only this order ID.
	 *
	 * [--search=<text>]
	 * : Start of a shipment or tracking number, or an exact shipment or order ID.
	 *
	 * [--page=<number>]
	 * : Page number.
	 * ---
	 * default: 1
	 * ---
	 *
	 * [--per-page=<number>]
	 * : Records per page, at most 100.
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
	 *     wp cetech-de shipment list --status=awaiting_fulfilment
	 *     wp cetech-de shipment list --order=1042 --format=json
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function list( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format   = $input->format();
				$criteria = array_filter(
					[
						'status'   => $input->choice( 'status', ShipmentStatus::values() ),
						'order_id' => $input->id( 'order' ),
						'search'   => $input->text( 'search' ),
					],
					static fn ( mixed $value ): bool => null !== $value && '' !== $value
				);
				$result   = $this->shipments()->list( $criteria, $input->number( 'page', 1, PHP_INT_MAX ), $input->number( 'per-page', 20, self::MAX_PER_PAGE ) );
				$view     = $this->view();
				$rows     = array_map( static fn ( Shipment $shipment ): array => $view->summary( $shipment ), $result->items );
				$pages    = (int) ceil( $result->total / max( 1, $result->per_page ) );

				$this->out->rows( $format, $rows, [ 'id', 'shipment_number', 'order_id', 'status', 'delivery_option', 'tracking_number', 'updated_at' ] );
				$this->out->note( $format, sprintf( 'Shipments: %d. Page %d of %d.', $result->total, $result->page, max( 1, $pages ) ) );

				return 0;
			}
		);
	}

	/**
	 * Shows one shipment and its items.
	 *
	 * ## OPTIONS
	 *
	 * <shipment>
	 * : Shipment ID.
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
	 *     wp cetech-de shipment get 15
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function get( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format   = $input->format();
				$shipment = $this->find( $input );
				$this->out->record( $format, $this->view()->detail( $shipment, $this->shipments()->findItems( $shipment->id ), $this->shipments()->findEvents( $shipment->id ) ) );

				return 0;
			}
		);
	}

	/**
	 * Shows what happened to one shipment, oldest first.
	 *
	 * Private notes are not printed. `has_private_note` says that one exists in wp-admin.
	 *
	 * ## OPTIONS
	 *
	 * <shipment>
	 * : Shipment ID.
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
	 *     wp cetech-de shipment history 15
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function history( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format = $input->format();
				$events = $this->shipments()->findEvents( $this->find( $input )->id );
				usort( $events, static fn ( ShipmentEvent $a, ShipmentEvent $b ): int => [ $a->event_at, $a->id ] <=> [ $b->event_at, $b->id ] );
				$rows = array_map(
					static fn ( ShipmentEvent $event ): array => [
						'at'               => ShipmentPublicView::datetime( $event->event_at ),
						'event'            => $event->event_type->value,
						'from_status'      => $event->from_status?->value,
						'to_status'        => $event->to_status?->value,
						'source'           => $event->source->value,
						'user_id'          => $event->actor_user_id,
						'public_note'      => $event->public_note,
						'has_private_note' => '' !== trim( (string) $event->internal_note ),
					],
					$events
				);
				$this->out->rows( $format, $rows, [ 'at', 'event', 'from_status', 'to_status', 'source', 'user_id', 'public_note', 'has_private_note' ] );

				return 0;
			}
		);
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

	private function view(): ShipmentPublicView {
		return $this->services->has( ShipmentPublicView::class ) ? $this->service( ShipmentPublicView::class ) : new ShipmentPublicView( new PublicGroupReference() );
	}
}
