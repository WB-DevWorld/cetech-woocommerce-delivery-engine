<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Privacy;

use CetechDeliveryEngine\Application\Privacy\DeliveryRecordStore;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentCreationFailureStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueStore;
use CetechDeliveryEngine\Support\Logger;

/**
 * After an order is deleted for good, removes its shipments, returns and collection days. Without
 * this they stay on the staff pages as open work that nobody can finish. The trash changes nothing,
 * because an order can come back from there.
 */
final class DeletedOrderHooks {

	public function __construct(
		private readonly DeliveryRecordStore $records,
		private readonly Logger $logger,
		private readonly CodAwaitingShipmentStore $awaiting = new CodAwaitingShipmentStore(),
		private readonly ShipmentCreationFailureStore $failures = new ShipmentCreationFailureStore(),
		private readonly ShipmentOperationsIssueStore $issues = new ShipmentOperationsIssueStore()
	) {
	}

	public function register(): void {
		// Afterwards, so an order whose deletion was stopped halfway keeps its records.
		add_action( 'woocommerce_delete_order', [ $this, 'order_deleted' ], 10, 1 );
		// Where orders are posts, WordPress's own screens and trash clean-up delete them without WooCommerce's hook.
		add_action( 'deleted_post', [ $this, 'post_deleted' ], 10, 2 );
	}

	public function post_deleted( mixed $post_id, mixed $post = null ): void {
		if ( $post instanceof \WP_Post && 'shop_order' === $post->post_type ) {
			$this->order_deleted( $post_id );
		}
	}

	public function order_deleted( mixed $order_id ): void {
		$order_id = (int) $order_id;
		if ( $order_id < 1 ) {
			return;
		}
		try {
			if ( ! $this->records->remove_deleted_order( $order_id ) ) {
				return;
			}
			$listed = $this->awaiting->forget( $order_id );
			$listed = $this->failures->forget( $order_id ) && $listed;
			$listed = $this->issues->forget_order( $order_id ) && $listed;
			if ( ! $listed ) {
				$this->logger->error( 'A deleted order could not be taken off the lists of open work.', [ 'order_id' => $order_id ] );
			}
		} catch ( \Throwable $error ) {
			// The order is already gone, so whoever deleted it must not see a failure.
			$this->logger->error( 'Delivery records of a deleted order could not be removed.', [ 'order_id' => $order_id, 'error' => get_class( $error ) ] );
		}
	}
}
