<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\Shipments;

use CetechDeliveryEngine\Application\Api\ApiRequestError;
use CetechDeliveryEngine\Application\Api\ApiWriteRefusal;
use CetechDeliveryEngine\Application\Api\ApiWriteResult;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentEvaluator;
use CetechDeliveryEngine\Application\Shipment\ShipmentService;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusChangeRequest;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentTrackingInput;
use CetechDeliveryEngine\Application\Shipment\ShipmentTrackingSaveResult;
use CetechDeliveryEngine\Application\Shipment\ShipmentTrackingService;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Enum\ShipmentCreationOutcome;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;

/**
 * The shipment writes of `cetech-de/v1`. It adds no rule of its own: the status rules are
 * ShipmentStatusService's, the tracking rules are ShipmentTrackingService's, creation is
 * the staff path of ShipmentService, and what counts as pay on
 * delivery is CodAwaitingShipmentEvaluator's answer. Corrections (moving a status backwards) stay
 * with staff in WordPress. The order's status, payment, prices
 * and totals are never changed.
 */
final class ShipmentWriteModel {

	/** How far ahead of ours a caller's clock may run. A time within it is recorded as now. */
	public const CLOCK_SKEW_SECONDS = 300;

	/** The oldest accepted report. An older time is far more likely a mistake than a late report. */
	public const MAX_REPORT_AGE_DAYS = 30;

	/** @var \Closure(int): mixed */
	private \Closure $order_loader;

	/**
	 * @param (callable(int): mixed)|null $order_loader Production uses wc_get_order().
	 */
	public function __construct(
		private readonly FeatureFlags $flags,
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly ShipmentStatusService $statuses,
		private readonly ShipmentTrackingService $tracking,
		private readonly ShipmentService $creation,
		private readonly CodAwaitingShipmentEvaluator $pay_on_delivery,
		private readonly OrderDeliverySnapshotReader $snapshots,
		private readonly ShipmentPublicView $view,
		?callable $order_loader = null
	) {
		$this->order_loader = null === $order_loader
			? ( static fn ( int $id ): mixed => ( function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : null ) )
			: \Closure::fromCallable( $order_loader );
	}

	/**
	 * @param string|null $expected    The status the caller believes the shipment has now.
	 * @param string|null $occurred_at RFC 3339 time of the dispatch or delivery; only with `dispatched` or `delivered`.
	 *
	 * @throws ApiWriteRefusal
	 */
	public function change_status( int $shipment_id, string $status, ?string $expected, string $reason, int $actor_user_id, ?string $occurred_at = null ): ApiWriteResult {
		$this->assert_enabled();
		$target = ShipmentStatus::tryFromMachineCode( $status );
		if ( null === $target || ( null !== $expected && null === ShipmentStatus::tryFromMachineCode( $expected ) ) ) {
			throw new ApiWriteRefusal( ApiWriteRefusal::INVALID_STATUS );
		}
		$happened = null === $occurred_at ? null : self::reported_time( $target, $occurred_at );
		$current  = $this->find( $shipment_id );
		// Already there: the caller's goal is met, whatever it expected to find.
		if ( null !== $expected && $current->status !== $target && $current->status->value !== $expected ) {
			throw new ApiWriteRefusal( ApiWriteRefusal::STATUS_CONFLICT, [ 'current_status' => $current->status->value ] );
		}

		$result = $this->statuses->change( $shipment_id, $target, ShipmentStatusChangeRequest::staff_normal( $reason, $actor_user_id, $happened ) );
		if ( ! $result->ok || null === $result->shipment ) {
			throw match ( $result->code ) {
				'shipment_not_found'     => new ApiWriteRefusal( ApiWriteRefusal::SHIPMENT_NOT_FOUND ),
				'reason_required'        => new ApiWriteRefusal( ApiWriteRefusal::REASON_REQUIRED ),
				'transition_not_allowed' => new ApiWriteRefusal( ApiWriteRefusal::STATUS_CHANGE_NOT_ALLOWED, [ 'current_status' => $this->find( $shipment_id )->status->value ] ),
				'concurrent_edit'        => new ApiWriteRefusal( ApiWriteRefusal::STATUS_CONFLICT, [ 'current_status' => $this->find( $shipment_id )->status->value ] ),
				default                  => new \RuntimeException( 'The shipment status was not changed.' ),
			};
		}

		return new ApiWriteResult( 200, $this->detail( $result->shipment ) );
	}

	/**
	 * Sets the carrier, tracking number and tracking link. The dispatch date and the public note stay
	 * as they are.
	 *
	 * @param ShipmentTrackingInput $input    A null field is left as it is.
	 * @param ShipmentTrackingInput $expected What the caller believes is stored; a null field is not checked.
	 *
	 * @throws ApiWriteRefusal
	 */
	public function set_tracking( int $shipment_id, ShipmentTrackingInput $input, ShipmentTrackingInput $expected, int $actor_user_id ): ApiWriteResult {
		$this->assert_enabled();
		if ( null === $input->carrier && null === $input->tracking_number && null === $input->tracking_url ) {
			throw new ApiWriteRefusal( ApiWriteRefusal::INVALID_TRACKING );
		}

		$result = $this->tracking->save( $shipment_id, $input, $actor_user_id, $expected );
		if ( ! $result->ok || null === $result->shipment ) {
			throw match ( $result->code ) {
				ShipmentTrackingSaveResult::NOT_FOUND => new ApiWriteRefusal( ApiWriteRefusal::SHIPMENT_NOT_FOUND ),
				ShipmentTrackingSaveResult::INVALID   => new ApiWriteRefusal( ApiWriteRefusal::INVALID_TRACKING ),
				ShipmentTrackingSaveResult::PICKUP    => new ApiWriteRefusal( ApiWriteRefusal::PICKUP_HAS_NO_TRACKING ),
				ShipmentTrackingSaveResult::CONFLICT  => new ApiWriteRefusal( ApiWriteRefusal::TRACKING_CONFLICT, $this->current_tracking( $shipment_id ) ),
				default                               => new \RuntimeException( 'The tracking details were not saved.' ),
			};
		}

		return new ApiWriteResult( 200, $this->detail( $result->shipment ) );
	}

	/**
	 * Creates the shipments of a pay-on-delivery order, one per delivery group. Shipments that
	 * already exist are returned as they are.
	 *
	 * @throws ApiWriteRefusal
	 */
	public function create_for_order( int $order_id, int $actor_user_id ): ApiWriteResult {
		$this->assert_enabled();
		$order = $order_id > 0 ? ( $this->order_loader )( $order_id ) : null;
		if ( ! $order instanceof \WC_Order || $order->get_id() !== $order_id ) {
			throw new ApiWriteRefusal( ApiWriteRefusal::ORDER_NOT_FOUND );
		}
		if ( ! $this->pay_on_delivery->is_cash_on_delivery( $order ) ) {
			throw new ApiWriteRefusal( ApiWriteRefusal::NOT_PAY_ON_DELIVERY );
		}
		// The Service Promise writer accepts staff creation from the admin screens only. Refusing here
		// avoids recording a failed attempt on the order.
		if ( true === $this->snapshots->read_package( $order )->delivery_quote?->envelope?->is_promise() ) {
			throw new ApiWriteRefusal( ApiWriteRefusal::STAFF_CREATION_REQUIRED );
		}

		$result = $this->creation->create_from_historical_order_for_staff( $order, $actor_user_id );

		return match ( $result->outcome ) {
			ShipmentCreationOutcome::Created                     => $this->created( 201, 'created', $order_id, $result->shipments ),
			ShipmentCreationOutcome::AlreadyExistsComplete,
			ShipmentCreationOutcome::CompletedExistingIncomplete => $this->created( 200, 'already_exists', $order_id, $result->shipments ),
			ShipmentCreationOutcome::ZeroShipmentsPickupOnly     => $this->created( 200, 'pickup_only', $order_id, [] ),
			ShipmentCreationOutcome::Ineligible                  => throw new ApiWriteRefusal( ApiWriteRefusal::ORDER_NOT_ELIGIBLE, [ 'order_status' => (string) $order->get_status() ] ),
			ShipmentCreationOutcome::WaitingForDeliveryFee       => throw new ApiWriteRefusal( ApiWriteRefusal::DELIVERY_FEE_NOT_AGREED ),
			ShipmentCreationOutcome::NotDeliveryEngineOrder,
			ShipmentCreationOutcome::InvalidSnapshot             => throw new ApiWriteRefusal( ApiWriteRefusal::NO_DELIVERY_RECORD ),
			ShipmentCreationOutcome::FeatureDisabled             => throw new ApiWriteRefusal( ApiWriteRefusal::SHIPMENTS_DISABLED ),
			default                                              => throw new \RuntimeException( 'The shipments were not created.' ),
		};
	}

	/**
	 * @param list<Shipment> $shipments
	 */
	private function created( int $status, string $outcome, int $order_id, array $shipments ): ApiWriteResult {
		return new ApiWriteResult(
			$status,
			[
				'order_id'  => $order_id,
				'outcome'   => $outcome,
				'shipments' => array_map( $this->detail( ... ), $shipments ),
			]
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function detail( Shipment $shipment ): array {
		return $this->view->detail( $shipment, $this->shipments->findItems( $shipment->id ), $this->shipments->findEvents( $shipment->id ) );
	}

	/**
	 * @return array{current_carrier: string|null, current_tracking_number: string|null, current_tracking_url: string|null}
	 */
	private function current_tracking( int $shipment_id ): array {
		$shown = $this->view->summary( $this->find( $shipment_id ) );

		return [
			'current_carrier'         => $shown['carrier'],
			'current_tracking_number' => $shown['tracking_number'],
			'current_tracking_url'    => $shown['tracking_url'],
		];
	}

	private static function reported_time( ShipmentStatus $target, string $occurred_at ): string {
		try {
			$time = ShipmentChangeRequest::utc( $occurred_at );
		} catch ( ApiRequestError ) {
			throw new ApiWriteRefusal( ApiWriteRefusal::INVALID_OCCURRED_AT );
		}
		$now = time();
		$at  = (int) strtotime( $time . ' UTC' );
		if ( ! in_array( $target, [ ShipmentStatus::Dispatched, ShipmentStatus::Delivered ], true ) || $at > $now + self::CLOCK_SKEW_SECONDS || $at < $now - self::MAX_REPORT_AGE_DAYS * 86400 ) {
			throw new ApiWriteRefusal( ApiWriteRefusal::INVALID_OCCURRED_AT );
		}

		return gmdate( 'Y-m-d H:i:s', min( $at, $now ) );
	}

	private function find( int $shipment_id ): Shipment {
		$shipment = $shipment_id > 0 ? $this->shipments->findById( $shipment_id ) : null;

		return $shipment ?? throw new ApiWriteRefusal( ApiWriteRefusal::SHIPMENT_NOT_FOUND );
	}

	private function assert_enabled(): void {
		if ( ! $this->flags->is_enabled( 'enable_shipment_records' ) ) {
			throw new ApiWriteRefusal( ApiWriteRefusal::SHIPMENTS_DISABLED );
		}
	}
}
