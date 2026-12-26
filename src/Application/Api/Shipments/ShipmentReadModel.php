<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\Shipments;

use CetechDeliveryEngine\Application\Api\ApiCollectionPage;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;

/**
 * Read model for `GET /shipments` and `GET /shipments/{id}`.
 *
 * The changed-since list lets a pull reader see dispatch and delivery without the WooCommerce order
 * changing (Commerce Bridge note §2, "Shipments"). The next cursor is built from the positions the
 * feed ordered by, never from a record loaded afterwards, so a record changed in between cannot make
 * the cursor skip ahead.
 */
final class ShipmentReadModel {

	public function __construct(
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly ShipmentChangeFeed $feed,
		private readonly ShipmentPublicView $view
	) {
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function get( int $id ): ?array {
		$shipment = $id > 0 ? $this->shipments->findById( $id ) : null;

		return null === $shipment ? null : $this->view->detail( $shipment, $this->shipments->findItems( $shipment->id ), $this->shipments->findEvents( $shipment->id ) );
	}

	public function changes( ShipmentChangeRequest $request ): ApiCollectionPage {
		$offset    = ( $request->page - 1 ) * $request->per_page;
		$positions = $this->feed->positions( $request->since, $request->cursor, $offset, $request->per_page + 1 );
		$has_more  = count( $positions ) > $request->per_page;
		$positions = array_slice( $positions, 0, $request->per_page );

		$records = $this->shipments->findByIds( array_map( static fn ( array $p ): int => $p['id'], $positions ) );
		$items   = [];
		foreach ( $positions as $position ) {
			// A record removed between the two reads is skipped; the cursor still moves past it.
			if ( isset( $records[ $position['id'] ] ) ) {
				$items[] = $this->view->summary( $records[ $position['id'] ] );
			}
		}

		$last = [] === $positions ? null : $positions[ count( $positions ) - 1 ];
		$next = $has_more && null !== $last ? ( new ShipmentChangeCursor( $last['updated_at'], $last['id'] ) )->encode() : null;

		return new ApiCollectionPage( $items, $this->feed->count( $request->since ), $request->page, $request->per_page, $next );
	}
}
