<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Audit\AuditLogRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\ShipmentCreationErrorCode;
use CetechDeliveryEngine\Domain\Enum\ShipmentCreationOutcome;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventSource;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentAggregateWriteResult;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Support\Logger;
use WC_Order;

/**
 * Creates delivery shipments from historical paid-order snapshots.
 */
final class ShipmentService {

	/** @var list<string> */
	private const INELIGIBLE_STATUSES = [
		'cancelled',
		'refunded',
		'failed',
		'trash',
		'checkout-draft',
	];

	public function __construct(
		private readonly FeatureFlags $flags,
		private readonly HistoricalOrderShipmentContextFactory $context_factory,
		private readonly HistoricalShipmentPlanner $planner,
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly ShipmentCreationFailureStore $failures,
		private readonly AuditLogRepositoryInterface $audit,
		private readonly Logger $logger,
		private readonly ?CodAwaitingShipmentEvaluator $cod_awaiting = null,
		private readonly ?\CetechDeliveryEngine\Application\ServicePromise\Shipment\ShipmentPromisePort $promise_service = null
	) {
	}

	public function create_for_paid_order(
		WC_Order $order,
		ShipmentEventSource $source = ShipmentEventSource::System,
		bool $from_payment_complete_event = false
	): ShipmentCreationResult {
		if ( ! $this->flags->is_enabled( 'enable_shipment_records' ) ) {
			return ShipmentCreationResult::of( ShipmentCreationOutcome::FeatureDisabled );
		}

		if ( (int) $order->get_id() <= 0 ) {
			return ShipmentCreationResult::of( ShipmentCreationOutcome::NotPaid );
		}

		if ( ! $this->is_payment_confirmed( $order, $source, $from_payment_complete_event ) ) {
			$this->refresh_cod_awaiting( $order );

			return ShipmentCreationResult::of( ShipmentCreationOutcome::NotPaid );
		}

		if ( $this->is_ineligible( $order ) ) {
			$this->refresh_cod_awaiting( $order );

			return ShipmentCreationResult::of( ShipmentCreationOutcome::Ineligible );
		}

		$context = $this->context_factory->from_order( $order );

		if ( ! $context->has_delivery_engine_snapshot() ) {
			return ShipmentCreationResult::of( ShipmentCreationOutcome::NotDeliveryEngineOrder );
		}

		$plan_result = $this->planner->plan( $context );

		if ( ! $plan_result->ok ) {
			$error = $plan_result->error_code ?? ShipmentCreationErrorCode::MalformedGroupSnapshot;
			$this->record_failure( $order, $error, $source );

			return ShipmentCreationResult::of( ShipmentCreationOutcome::InvalidSnapshot, [], $error );
		}

		$plans = 'completed' === $this->order_status( $order )
			? $this->plans_of_completed_order( $plan_result->plans, $source, $from_payment_complete_event )
			: $plan_result->plans;

		if ( [] === $plans ) {
			$outcome = match ( true ) {
				[] !== array_filter( $plan_result->plans, static fn ( ShipmentPlan $plan ): bool => ! $plan->is_pickup() ) => ShipmentCreationOutcome::OrderAlreadyCompleted,
				$plan_result->groups_waiting_for_fee > 0 => ShipmentCreationOutcome::WaitingForDeliveryFee,
				default => ShipmentCreationOutcome::ZeroShipmentsPickupOnly,
			};

			$metadata_order = $this->metadata_order( $order );
			if ( null !== $metadata_order ) { $this->failures->mark_succeeded( $metadata_order ); }
			$this->refresh_cod_awaiting( $order );
			$this->audit_success( $order, $outcome, $source, [] );

			return ShipmentCreationResult::of( $outcome );
		}

		try {
			$shipments = [];
			$statuses  = [];

			foreach ( $plans as $plan ) {
				$write       = $this->persist_plan( $plan, $source, null, $order );
				$shipments[] = $write->shipment;
				$statuses[]  = $write->status;
			}

			$metadata_order = $this->metadata_order( $order );
			if ( null !== $metadata_order ) { $this->failures->mark_succeeded( $metadata_order ); }
			$this->refresh_cod_awaiting( $order );

			$outcome = $this->outcome_from_writes( $statuses );
			$this->audit_success( $order, $outcome, $source, $shipments );

			return ShipmentCreationResult::of( $outcome, $shipments );
		} catch ( \Throwable $exception ) {
			$this->logger->error(
				'Shipment creation failed.',
				[
					'order_id'   => (int) $order->get_id(),
					'error_code' => ShipmentCreationErrorCode::RepositoryWriteFailed->value,
				]
			);
			unset( $exception );
			$this->record_failure( $order, ShipmentCreationErrorCode::RepositoryWriteFailed, $source );

			return ShipmentCreationResult::of(
				ShipmentCreationOutcome::CreationFailed,
				[],
				ShipmentCreationErrorCode::RepositoryWriteFailed
			);
		}
	}

	/**
	 * An order that reaches "completed" is finished. A record that starts now would tell staff to
	 * prepare goods the customer already has.
	 *
	 * A delivery still gets its record when the payment itself completed the order (some shops skip
	 * "processing", and nothing was sent yet), when staff ask for it with a retry, and when a record
	 * exists already and may need repair.
	 *
	 * @param list<ShipmentPlan> $plans
	 *
	 * @return list<ShipmentPlan>
	 */
	private function plans_of_completed_order( array $plans, ShipmentEventSource $source, bool $from_payment_complete_event ): array {
		$may_start = $from_payment_complete_event || ShipmentEventSource::Retry === $source;

		return array_values(
			array_filter(
				$plans,
				fn ( ShipmentPlan $plan ): bool => ! $plan->is_pickup()
					&& ( $may_start || null !== $this->shipments->findByOrderAndGroup( $plan->order_id, $plan->delivery_group_id ) )
			)
		);
	}

	/**
	 * Staff-authorised creation from the historical order snapshot.
	 *
	 * Does not require payment confirmation. Does not use current product configuration.
	 */
	public function create_from_historical_order_for_staff( WC_Order $order, ?int $actor_user_id ): ShipmentCreationResult {
		if ( ! $this->flags->is_enabled( 'enable_shipment_records' ) ) {
			return ShipmentCreationResult::of( ShipmentCreationOutcome::FeatureDisabled );
		}

		if ( (int) $order->get_id() <= 0 ) {
			return ShipmentCreationResult::of( ShipmentCreationOutcome::NotDeliveryEngineOrder );
		}

		if ( $this->is_ineligible( $order ) ) {
			$this->refresh_cod_awaiting( $order );

			return ShipmentCreationResult::of( ShipmentCreationOutcome::Ineligible );
		}

		$context = $this->context_factory->from_order( $order );

		if ( ! $context->has_delivery_engine_snapshot() ) {
			return ShipmentCreationResult::of( ShipmentCreationOutcome::NotDeliveryEngineOrder );
		}

		$plan_result = $this->planner->plan( $context );

		if ( ! $plan_result->ok ) {
			$error = $plan_result->error_code ?? ShipmentCreationErrorCode::MalformedGroupSnapshot;
			$this->record_failure( $order, $error, ShipmentEventSource::Staff );

			return ShipmentCreationResult::of( ShipmentCreationOutcome::InvalidSnapshot, [], $error );
		}

		if ( [] === $plan_result->plans ) {
			$metadata_order = $this->metadata_order( $order );
			if ( null !== $metadata_order ) { $this->failures->mark_succeeded( $metadata_order ); }
			$this->refresh_cod_awaiting( $order );
			$outcome = $plan_result->groups_waiting_for_fee > 0 ? ShipmentCreationOutcome::WaitingForDeliveryFee : ShipmentCreationOutcome::ZeroShipmentsPickupOnly;
			$this->audit_success( $order, $outcome, ShipmentEventSource::Staff, [] );

			return ShipmentCreationResult::of( $outcome );
		}

		try {
			$shipments = [];
			$statuses  = [];

			foreach ( $plan_result->plans as $plan ) {
				$write       = $this->persist_plan( $plan, ShipmentEventSource::Staff, $actor_user_id, $order );
				$shipments[] = $write->shipment;
				$statuses[]  = $write->status;
			}

			$metadata_order = $this->metadata_order( $order );
			if ( null !== $metadata_order ) { $this->failures->mark_succeeded( $metadata_order ); }
			$this->refresh_cod_awaiting( $order );

			$outcome = $this->outcome_from_writes( $statuses );
			$this->audit_success( $order, $outcome, ShipmentEventSource::Staff, $shipments );

			return ShipmentCreationResult::of( $outcome, $shipments );
		} catch ( \Throwable $exception ) {
			$this->logger->error(
				'Manual shipment creation failed.',
				[
					'order_id'   => (int) $order->get_id(),
					'error_code' => ShipmentCreationErrorCode::RepositoryWriteFailed->value,
				]
			);
			unset( $exception );
			$this->record_failure( $order, ShipmentCreationErrorCode::RepositoryWriteFailed, ShipmentEventSource::Staff );

			return ShipmentCreationResult::of(
				ShipmentCreationOutcome::CreationFailed,
				[],
				ShipmentCreationErrorCode::RepositoryWriteFailed
			);
		}
	}

	private function persist_plan(
		ShipmentPlan $plan,
		ShipmentEventSource $source = ShipmentEventSource::System,
		?int $actor_user_id = null,
		?WC_Order $order = null
	): ShipmentAggregateWriteResult {
		$draft = Shipment::create(
			order_id: $plan->order_id,
			delivery_group_id: $plan->delivery_group_id,
			status: ShipmentStatus::AwaitingFulfilment,
			fulfilment_availability: $plan->fulfilment_availability,
			fulfilment_choice: $plan->fulfilment_choice,
			delivery_offer_id: $plan->delivery_offer_id,
			delivery_offer_public_label: $plan->delivery_offer_public_label,
			destination_zone_id: $plan->destination_zone_id,
			currency_code: $plan->currency_code,
			customer_paid_shipping_amount: $plan->customer_paid_shipping_amount,
			rate_card_id: $plan->rate_card_id,
			rate_card_code: $plan->rate_card_code,
			eta_original: $plan->eta_original,
			shipment_number: $plan->shipment_number
		);

		$items = $plan->shipment_items();

		$created_source = ShipmentEventSource::Staff === $source
			? ShipmentEventSource::Staff
			: ShipmentEventSource::System;
		$created_actor  = ShipmentEventSource::Staff === $source && null !== $actor_user_id && $actor_user_id > 0
			? $actor_user_id
			: null;

		// Service promises cover deliveries only, so a pickup record never goes through them.
		if ( $plan->is_pickup() ) {
			return $this->shipments->ensureCompleteAggregate( $draft, $items, $created_source, $created_actor );
		}

		if ( null !== $this->promise_service && null !== $order ) {
			$promise = $this->promise_service->create_aggregate( $order, $draft, $items, $created_source, $created_actor );
			if ( null !== $promise ) { return $promise; }
		}
		if ( null === $this->promise_service && null !== $order ) {
			$package=(new \CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader())->read_package($order);
			if ($package->delivery_quote?->envelope?->is_promise()) { throw new \RuntimeException('Shipment promise runtime unavailable.'); }
		}
		return $this->shipments->ensureCompleteAggregate( $draft, $items, $created_source, $created_actor );
	}

	/** Promise refusals never save incidental mutations on a caller-supplied native object. */
	private function metadata_order( WC_Order $order ): ?WC_Order {
		$package = ( new \CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader() )->read_package( $order );
		$declared = $package->delivery_quote?->envelope?->is_promise()
			|| '3' === (string) $order->get_meta( \CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot::META_ORDER_SNAPSHOT_VERSION, true )
			|| '2' === (string) $order->get_meta( \CetechDeliveryEngine\Application\Order\DeliveryQuoteSnapshotEnvelope::META_FORMAT, true );
		// Woo's order cache may return the supplied dirty instance. Loading by ID
		// creates an independent native data-store read instead of saving that object.
		try { $fresh = new WC_Order( $order->get_id() ); }
		catch ( \Throwable ) {
			$cached = function_exists( 'wc_get_order' ) ? wc_get_order( $order->get_id() ) : null;
			$cached_promise = $cached instanceof WC_Order && ( '3' === (string) $cached->get_meta( \CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot::META_ORDER_SNAPSHOT_VERSION, true ) || '2' === (string) $cached->get_meta( \CetechDeliveryEngine\Application\Order\DeliveryQuoteSnapshotEnvelope::META_FORMAT, true ) );
			return $declared || $cached_promise ? null : $order;
		}
		if ( $fresh->get_id() !== $order->get_id() ) { return $declared ? null : $order; }
		$fresh_package = ( new \CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader() )->read_package( $fresh );
		$persisted_promise = $fresh_package->delivery_quote?->envelope?->is_promise()
			|| '3' === (string) $fresh->get_meta( \CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot::META_ORDER_SNAPSHOT_VERSION, true )
			|| '2' === (string) $fresh->get_meta( \CetechDeliveryEngine\Application\Order\DeliveryQuoteSnapshotEnvelope::META_FORMAT, true );
		return $declared || $persisted_promise ? $fresh : $order;
	}

	private function refresh_cod_awaiting( WC_Order $order ): void {
		$order = $this->metadata_order( $order );
		if ( null === $order ) { return; }
		if ( $this->cod_awaiting instanceof CodAwaitingShipmentEvaluator ) {
			$this->cod_awaiting->sync( $order );
		}
	}

	/**
	 * @param list<string> $statuses
	 */
	private function outcome_from_writes( array $statuses ): ShipmentCreationOutcome {
		$created  = in_array( ShipmentAggregateWriteResult::CREATED, $statuses, true );
		$repaired = in_array( ShipmentAggregateWriteResult::REPAIRED, $statuses, true );

		if ( $repaired && ! $created ) {
			return ShipmentCreationOutcome::CompletedExistingIncomplete;
		}

		if ( $created ) {
			return ShipmentCreationOutcome::Created;
		}

		return ShipmentCreationOutcome::AlreadyExistsComplete;
	}

	/**
	 * Payment-complete is the authoritative WooCommerce signal.
	 * Status fallbacks require persisted paid-date evidence, not WC_Order::is_paid().
	 * A staff retry follows an attempt that was already allowed, so its paid date is enough.
	 */
	private function is_payment_confirmed( WC_Order $order, ShipmentEventSource $source, bool $from_payment_complete_event ): bool {
		if ( $from_payment_complete_event ) {
			return true;
		}

		if ( ShipmentEventSource::Retry !== $source && $this->cod_awaiting instanceof CodAwaitingShipmentEvaluator ) {
			return $this->cod_awaiting->has_payment_evidence( $order );
		}

		return $this->has_persisted_paid_date( $order );
	}

	private function has_persisted_paid_date( WC_Order $order ): bool {
		if ( ! method_exists( $order, 'get_date_paid' ) ) {
			return false;
		}

		$paid = $order->get_date_paid();

		if ( $paid instanceof \DateTimeInterface ) {
			return $paid->getTimestamp() > 0;
		}

		if ( is_numeric( $paid ) ) {
			return (int) $paid > 0;
		}

		if ( ! is_string( $paid ) ) {
			return false;
		}

		$trimmed = trim( $paid );

		if ( '' === $trimmed || '0' === $trimmed || '0000-00-00 00:00:00' === $trimmed ) {
			return false;
		}

		$timestamp = strtotime( $trimmed );

		return false !== $timestamp && $timestamp > 0;
	}

	private function is_ineligible( WC_Order $order ): bool {
		return in_array( $this->order_status( $order ), self::INELIGIBLE_STATUSES, true );
	}

	private function order_status( WC_Order $order ): string {
		$status = method_exists( $order, 'get_status' ) ? (string) $order->get_status() : '';

		return str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
	}

	private function record_failure( WC_Order $order, ShipmentCreationErrorCode $error, ShipmentEventSource $source ): void {
		$metadata_order = $this->metadata_order( $order );
		if ( null !== $metadata_order ) { $this->failures->mark_failed( $metadata_order, $error ); }
		$this->audit->append(
			[
				'action'       => 'shipment_creation_failed',
				'entity_type'  => 'order',
				'entity_id'    => (int) $order->get_id(),
				'new_value'    => [
					'error_code' => $error->value,
					'source'     => $source->value,
				],
			]
		);
		$this->logger->warning(
			'Shipment creation recorded as failed.',
			[
				'order_id'   => (int) $order->get_id(),
				'error_code' => $error->value,
			]
		);
	}

	/**
	 * @param list<Shipment> $shipments
	 */
	private function audit_success(
		WC_Order $order,
		ShipmentCreationOutcome $outcome,
		ShipmentEventSource $source,
		array $shipments
	): void {
		$ids = [];

		foreach ( $shipments as $shipment ) {
			$ids[] = $shipment->id;
		}

		$action = ShipmentEventSource::Retry === $source
			? 'shipment_creation_retry_succeeded'
			: 'shipment_creation_succeeded';

		if ( ShipmentCreationOutcome::Created !== $outcome && ShipmentCreationOutcome::CompletedExistingIncomplete !== $outcome && ShipmentCreationOutcome::ZeroShipmentsPickupOnly !== $outcome && ShipmentCreationOutcome::OrderAlreadyCompleted !== $outcome ) {
			$action = 'shipment_creation_idempotent';
		}

		$this->audit->append(
			[
				'action'      => $action,
				'entity_type' => 'order',
				'entity_id'   => (int) $order->get_id(),
				'new_value'   => [
					'outcome'      => $outcome->value,
					'source'       => $source->value,
					'shipment_ids' => $ids,
				],
			]
		);
	}
}
