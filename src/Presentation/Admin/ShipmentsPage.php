<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Shipment\DayDeliveriesQuery;
use CetechDeliveryEngine\Application\Shipment\DeliveryContact;
use CetechDeliveryEngine\Application\Shipment\DeliveryJourney;
use CetechDeliveryEngine\Application\Shipment\DeliveryWorkQuery;
use CetechDeliveryEngine\Application\Shipment\ManualShipmentCreationMessages;
use CetechDeliveryEngine\Application\Shipment\ManualShipmentCreationPreview;
use CetechDeliveryEngine\Application\Shipment\ManualShipmentCreationPreviewFactory;
use CetechDeliveryEngine\Application\Shipment\ManualShipmentPreviewGroup;
use CetechDeliveryEngine\Application\Shipment\ShipmentActivityCursor;
use CetechDeliveryEngine\Application\Shipment\ShipmentDispatchDate;
use CetechDeliveryEngine\Application\Shipment\ShipmentEtaService;
use CetechDeliveryEngine\Application\Shipment\ShipmentListRow;
use CetechDeliveryEngine\Application\Shipment\ShipmentService;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusChangeRequest;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusChangeResult;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentTrackingInput;
use CetechDeliveryEngine\Application\Shipment\ShipmentTrackingService;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceDetail;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Application\Shipment\StationDeliveryOptions;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentEvent;

/**
 * WordPress-native staff Shipments list and detail workspace.
 *
 * Tracking, status, and current ETA may be edited when shipment records are enabled.
 */
final class ShipmentsPage {

	public const SLUG = 'cetech-delivery-engine-shipments';

	/** Fires on a shipment's own page, under the open task: ( Shipment $shipment, DeliveryJourney $journey ). */
	public const DETAIL_PANELS_ACTION = 'cetech_de_shipment_detail_panels';

	public const ACTION_SAVE_TRACKING          = 'cetech_de_save_shipment_tracking';
	public const ACTION_CHANGE_STATUS          = 'cetech_de_change_shipment_status';
	public const ACTION_CORRECT_STATUS         = 'cetech_de_correct_shipment_status';
	public const ACTION_KEEP_LONGER            = 'cetech_de_keep_pickup_longer';
	public const ACTION_PACKED                 = 'cetech_de_record_goods_packed';
	public const ACTION_RETURN_TO_STEP         = 'cetech_de_return_shipment_to_step';
	public const ACTION_UPDATE_ETA             = 'cetech_de_update_shipment_eta';
	public const ACTION_CREATE_FROM_ORDER      = 'cetech_de_create_shipment_from_order';

	public function __construct(
		private readonly FeatureFlags $flags,
		private readonly ShipmentWorkspaceQuery $query,
		private readonly ?AdminActionHandler $actions = null,
		private readonly ?ShipmentTrackingService $tracking = null,
		private readonly ?ShipmentStatusService $status = null,
		private readonly ?ShipmentEtaService $eta = null,
		private readonly ?ShipmentActivityCursor $activity = null,
		private readonly ?ShipmentService $creation = null,
		private readonly ?ManualShipmentCreationPreviewFactory $preview = null,
		private readonly ?DeliveryWorkQuery $work = null
	) {
	}

	public static function create_from_order_url( int $order_id ): string {
		return add_query_arg(
			[
				'page' => self::SLUG,
				ManualShipmentCreationPreviewFactory::ORDER_ID_QUERY => (string) max( 0, $order_id ),
			],
			admin_url( 'admin.php' )
		);
	}

	/** Whether this request is about one order, not the list. */
	public static function is_one_order(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reads which page is open.
		return isset( $_GET['shipment'] ) || isset( $_GET[ ManualShipmentCreationPreviewFactory::ORDER_ID_QUERY ] );
	}

	public function handle_actions(): void {
		if ( ! $this->actions instanceof AdminActionHandler ) {
			return;
		}

		$this->handle_tracking_action();
		$this->handle_status_action();
		$this->handle_packed_action();
		$this->handle_return_to_step_action();
		$this->handle_correction_action();
		$this->handle_keep_longer_action();
		$this->handle_eta_action();
		$this->handle_create_from_order_action();
	}

	private function handle_tracking_action(): void {
		if ( ! $this->tracking instanceof ShipmentTrackingService ) {
			return;
		}

		if ( ! $this->actions->verify_post(
			self::ACTION_SAVE_TRACKING,
			self::ACTION_SAVE_TRACKING,
			'manage_shipments',
			self::SLUG
		) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$shipment_id = isset( $_POST['shipment_id'] ) ? absint( wp_unslash( (string) $_POST['shipment_id'] ) ) : 0;

		if ( ! $this->flags->is_enabled( 'enable_shipment_records' ) ) {
			$this->actions->notices()->flash_error(
				__( 'You do not have permission to perform this action.', 'cetech-woocommerce-delivery-engine' )
			);
			$this->actions->redirect( self::SLUG );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$result = $this->tracking->save(
			$shipment_id,
			ShipmentTrackingInput::from_post( $_POST ),
			function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : null
		);

		if ( $result->ok ) {
			$this->actions->notices()->flash_success( $result->message );
		} else {
			$this->actions->notices()->flash_error( $result->message );
		}

		$this->actions->redirect(
			self::SLUG,
			$this->return_args( $shipment_id )
		);
	}

	private function handle_status_action(): void {
		if ( ! $this->status instanceof ShipmentStatusService ) {
			return;
		}

		if ( ! $this->actions->verify_post(
			self::ACTION_CHANGE_STATUS,
			self::ACTION_CHANGE_STATUS,
			'update_shipment_status',
			self::SLUG
		) ) {
			return;
		}

		$this->apply_status_post( false );
	}

	private function handle_correction_action(): void {
		if ( ! $this->status instanceof ShipmentStatusService ) {
			return;
		}

		if ( ! $this->actions->verify_post(
			self::ACTION_CORRECT_STATUS,
			self::ACTION_CORRECT_STATUS,
			'update_shipment_status',
			self::SLUG
		) ) {
			return;
		}

		$this->apply_status_post( true );
	}

	private function handle_keep_longer_action(): void {
		if ( ! $this->status instanceof ShipmentStatusService ) {
			return;
		}

		if ( ! $this->actions->verify_post(
			self::ACTION_KEEP_LONGER,
			self::ACTION_KEEP_LONGER,
			'update_shipment_status',
			self::SLUG
		) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$shipment_id = isset( $_POST['shipment_id'] ) ? absint( wp_unslash( (string) $_POST['shipment_id'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$note = isset( $_POST['keep_note'] ) ? (string) wp_unslash( (string) $_POST['keep_note'] ) : '';

		if ( ! $this->flags->is_enabled( 'enable_shipment_records' ) ) {
			$this->actions->notices()->flash_error(
				__( 'You do not have permission to perform this action.', 'cetech-woocommerce-delivery-engine' )
			);
			$this->actions->redirect( self::SLUG, $this->return_args( $shipment_id ) );
		}

		$result = $this->status->keep_for_collection( $shipment_id, $note, $this->actor_id() );

		if ( $result->ok ) {
			$this->actions->notices()->flash_success( $result->message );
		} else {
			$this->actions->notices()->flash_error( $result->message );
		}

		$this->actions->redirect(
			self::SLUG,
			$this->return_args( $shipment_id )
		);
	}

	private function handle_packed_action(): void {
		if ( ! $this->status instanceof ShipmentStatusService || ! $this->actions->verify_post( self::ACTION_PACKED, self::ACTION_PACKED, 'update_shipment_status', self::SLUG ) ) {
			return;
		}

		$this->require_records();

		$shipment_id = $this->posted_shipment_id();
		$result      = $this->status->record_packed( $shipment_id, true, $this->actor_id() );

		if ( $result->ok ) {
			$this->actions->notices()->flash_success( __( 'Saved: the goods are packed.', 'cetech-woocommerce-delivery-engine' ) );
		} else {
			$this->flash_refusal( $result, $shipment_id, '' );
		}

		$this->actions->redirect( self::SLUG, $this->return_args( $shipment_id, $result->ok ) );
	}

	/** Staff go back to a finished step because it was recorded by mistake. It is a correction, so nobody gets an email. */
	private function handle_return_to_step_action(): void {
		if ( ! $this->status instanceof ShipmentStatusService || ! $this->actions->verify_post( self::ACTION_RETURN_TO_STEP, self::ACTION_RETURN_TO_STEP, 'update_shipment_status', self::SLUG ) ) {
			return;
		}

		$this->require_records();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$step   = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( (string) $_POST['step'] ) ) : '';
		$reason = isset( $_POST['status_reason'] ) ? (string) wp_unslash( (string) $_POST['status_reason'] ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$shipment_id = $this->posted_shipment_id();
		$detail      = $this->query->detail( $shipment_id );
		$journey     = null === $detail ? null : DeliveryJourney::from_history( $detail->shipment, $detail->events );
		$target      = DeliveryJourney::status_at( $step, true === $journey?->station );

		if ( null === $detail || null === $journey || null === $target || $this->changed_meanwhile( $detail->shipment ) || ! ( $journey->is_done( $step ) || ( $journey->is_cancelled() && DeliveryJourney::CHECK === $step ) ) ) {
			$this->flash_refusal( null, $shipment_id, $reason );
			$this->actions->redirect( self::SLUG, $this->return_args( $shipment_id ) );
		}

		$result = $target === $detail->shipment->status
			? $this->status->record_packed( $shipment_id, DeliveryJourney::SEND === $step, $this->actor_id() )
			: $this->status->change( $shipment_id, $target, ShipmentStatusChangeRequest::staff_correction( $reason, $this->actor_id() ) );

		if ( $result->ok && DeliveryJourney::SEND === $step ) {
			$this->status->record_packed( $shipment_id, true, $this->actor_id() );
		}

		if ( $result->ok ) {
			/* translators: %s: name of the step */
			$this->actions->notices()->flash_success( sprintf( __( 'Saved: this order is back at "%s". The customer got no email about it.', 'cetech-woocommerce-delivery-engine' ), DeliveryTaskText::step( $step, $journey->station ) ) );
		} else {
			$this->flash_refusal( $result, $shipment_id, $reason );
		}

		$this->actions->redirect( self::SLUG, $this->return_args( $shipment_id ) );
	}

	private function apply_status_post( bool $correction ): void {
		$shipment_id = $this->posted_shipment_id();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$target_raw = isset( $_POST['target_status'] ) ? sanitize_key( wp_unslash( (string) $_POST['target_status'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$reason = isset( $_POST['status_reason'] ) ? (string) wp_unslash( (string) $_POST['status_reason'] ) : '';

		$this->require_records();

		$target = $this->status->target_from_request( $target_raw );

		if ( ! $target instanceof ShipmentStatus ) {
			$this->actions->notices()->flash_error(
				__( 'That shipment status is not recognised.', 'cetech-woocommerce-delivery-engine' )
			);
			$this->actions->redirect( self::SLUG, $this->return_args( $shipment_id ) );
		}

		$current = $this->query->detail( $shipment_id )?->shipment;

		if ( null !== $current && $target !== $current->status && $this->changed_meanwhile( $current ) ) {
			$this->flash_refusal( null, $shipment_id, $reason );
			$this->actions->redirect( self::SLUG, $this->return_args( $shipment_id ) );
		}

		$request = $correction
			? ShipmentStatusChangeRequest::staff_correction( $reason, $this->actor_id() )
			: ShipmentStatusChangeRequest::staff_normal( $reason, $this->actor_id() );

		$result = $this->status->change( $shipment_id, $target, $request );

		if ( $result->ok ) {
			$this->actions->notices()->flash_success(
				null === $result->shipment || $correction ? $result->message : DeliveryTaskText::recorded( $target, $result->shipment->isPickup(), StationDeliveryOptions::serves( $result->shipment ) )
			);
		} else {
			$this->flash_refusal( $result, $shipment_id, $reason );
		}

		$this->actions->redirect( self::SLUG, $this->return_args( $shipment_id, $result->ok && ! $correction ) );
	}

	private function posted_shipment_id(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		return isset( $_POST['shipment_id'] ) ? absint( wp_unslash( (string) $_POST['shipment_id'] ) ) : 0;
	}

	private function require_records(): void {
		if ( ! $this->flags->is_enabled( 'enable_shipment_records' ) ) {
			$this->actions->notices()->flash_error(
				__( 'You do not have permission to perform this action.', 'cetech-woocommerce-delivery-engine' )
			);
			$this->actions->redirect( self::SLUG, $this->return_args( $this->posted_shipment_id() ) );
		}
	}

	/** Whether somebody else moved the shipment on while this person's page was open. */
	private function changed_meanwhile( Shipment $current ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$expected = isset( $_POST['expected_status'] ) ? sanitize_key( wp_unslash( (string) $_POST['expected_status'] ) ) : '';

		return '' !== $expected && $expected !== $current->status->value;
	}

	/**
	 * Says why nothing was saved, what the shipment is now, and gives back what the person typed.
	 *
	 * @param ShipmentStatusChangeResult|null $result Null when somebody else was faster.
	 */
	private function flash_refusal( ?ShipmentStatusChangeResult $result, int $shipment_id, string $typed ): void {
		$text = null === $result ? '' : $result->message;

		if ( null === $result || in_array( $result->code, [ 'concurrent_edit', 'transition_not_allowed' ], true ) ) {
			$shipment = $this->query->detail( $shipment_id )?->shipment;

			if ( null !== $shipment ) {
				/* translators: %s: shipment status */
				$text = sprintf( __( 'Nothing was saved. This order changed while your page was open. It is now "%s". Look at the step below before you go on.', 'cetech-woocommerce-delivery-engine' ), StationDeliveryOptions::status_label( $shipment ) );
			} elseif ( '' === $text ) {
				$text = __( 'That shipment could not be found.', 'cetech-woocommerce-delivery-engine' );
			}
		}

		$typed = trim( sanitize_textarea_field( $typed ) );

		if ( '' !== $typed ) {
			/* translators: %s: what the person typed */
			$text .= ' ' . sprintf( __( 'You had typed: "%s"', 'cetech-woocommerce-delivery-engine' ), $typed );
		}

		$this->actions->notices()->flash_error( $text );
	}

	/**
	 * Back to the same shipment, still knowing the list the person came from.
	 *
	 * @param bool $moved_on Whether the order just left a step, so the page can offer the next order of that list.
	 *
	 * @return array<string, string>
	 */
	private function return_args( int $shipment_id, bool $moved_on = false ): array {
		$args = [ 'shipment' => (string) max( 0, $shipment_id ) ] + StaffReturn::from_request()->args();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$from = $moved_on && isset( $_POST['from_stage'] ) ? sanitize_key( wp_unslash( (string) $_POST['from_stage'] ) ) : '';

		return in_array( $from, DeliveryJourney::OPEN_STAGES, true ) ? $args + [ 'from' => $from ] : $args;
	}

	private function handle_eta_action(): void {
		if ( ! $this->eta instanceof ShipmentEtaService ) {
			return;
		}

		if ( ! $this->actions->verify_post(
			self::ACTION_UPDATE_ETA,
			self::ACTION_UPDATE_ETA,
			'update_shipment_status',
			self::SLUG
		) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$shipment_id = isset( $_POST['shipment_id'] ) ? absint( wp_unslash( (string) $_POST['shipment_id'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$eta = isset( $_POST['eta_current'] ) ? (string) wp_unslash( (string) $_POST['eta_current'] ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$date = isset( $_POST['eta_date'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['eta_date'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$reason = isset( $_POST['eta_reason'] ) ? (string) wp_unslash( (string) $_POST['eta_reason'] ) : '';

		if ( ! $this->flags->is_enabled( 'enable_shipment_records' ) ) {
			$this->actions->notices()->flash_error(
				__( 'You do not have permission to perform this action.', 'cetech-woocommerce-delivery-engine' )
			);
			$this->actions->redirect( self::SLUG, $this->return_args( $shipment_id ) );
		}

		$detail = $this->query->detail( $shipment_id );
		if ( null === $detail || ! PromiseShipmentLegacyEtaGuard::allows_text_edit( $detail->shipment ) ) {
			$this->actions->notices()->flash_error( __( 'This shipment requires the protected current estimate editor under Service Promises.', 'cetech-woocommerce-delivery-engine' ) );
			$this->actions->redirect( self::SLUG, $this->return_args( $shipment_id ) );
		}

		if ( '' !== $date ) {
			$eta = ShipmentDispatchDate::to_day_with_date( $date );

			if ( '' === $eta ) {
				$this->actions->notices()->flash_error( __( 'That date is not valid. Pick it again.', 'cetech-woocommerce-delivery-engine' ) );
				$this->actions->redirect( self::SLUG, $this->return_args( $shipment_id ) );
			}
		}

		$result = $this->eta->update_current( $shipment_id, $eta, $reason, $this->actor_id() );

		if ( $result->ok ) {
			$now = trim( (string) $result->shipment?->eta_current );

			if ( '' !== $now && 1 !== preg_match( '/\d/', $now ) ) {
				/* translators: %s: the estimate as staff wrote it, such as "Monday" */
				$this->actions->notices()->flash_warning( sprintf( __( 'Saved, but the customer now reads "%s" without a date. Pick a date to make it clear.', 'cetech-woocommerce-delivery-engine' ), $now ) );
			} else {
				$this->actions->notices()->flash_success( $result->message );
			}
		} else {
			$this->actions->notices()->flash_error( $result->message );
		}

		$this->actions->redirect(
			self::SLUG,
			$this->return_args( $shipment_id )
		);
	}

	private function handle_create_from_order_action(): void {
		if ( ! $this->creation instanceof ShipmentService || ! $this->actions instanceof AdminActionHandler ) {
			return;
		}

		if ( ! $this->actions->verify_post(
			self::ACTION_CREATE_FROM_ORDER,
			self::ACTION_CREATE_FROM_ORDER,
			'manage_shipments',
			self::SLUG
		) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( (string) $_POST['order_id'] ) ) : 0;

		if ( ! $this->flags->is_enabled( 'enable_shipment_records' ) ) {
			$this->actions->notices()->flash_error(
				__( 'You do not have permission to perform this action.', 'cetech-woocommerce-delivery-engine' )
			);
			$this->actions->redirect( self::SLUG );
		}

		$order = ( $order_id > 0 && function_exists( 'wc_get_order' ) ) ? wc_get_order( $order_id ) : null;

		if ( ! $order instanceof \WC_Order ) {
			$this->actions->notices()->flash_error( ManualShipmentCreationMessages::for_preview_code( ManualShipmentCreationPreview::CODE_ORDER_NOT_FOUND ) );
			$this->actions->redirect( self::SLUG );
		}

		$result  = $this->creation->create_from_historical_order_for_staff( $order, $this->actor_id() );
		$outcome = $result->outcome;
		$first   = $result->shipments[0] ?? null;
		$redirect_args = null !== $first
			? [ 'shipment' => (string) $first->id ]
			: [ ManualShipmentCreationPreviewFactory::ORDER_ID_QUERY => (string) $order_id ];

		$redirect_args += StaffReturn::from_request()->args();

		if ( \CetechDeliveryEngine\Domain\Enum\ShipmentCreationOutcome::Created === $outcome ) {
			if ( $this->start_created( $result->shipments ) && null !== $first ) {
				$this->actions->notices()->flash_success( DeliveryTaskText::recorded( ShipmentStatus::Processing, $first->isPickup() ) );
				$this->actions->redirect( self::SLUG, $redirect_args + [ 'from' => DeliveryJourney::STAGE_NEW ] );
			}

			$this->actions->notices()->flash_success( ManualShipmentCreationMessages::created( [] !== array_filter( $result->shipments, static fn ( Shipment $shipment ): bool => $shipment->isPickup() ) ) );
			$this->actions->redirect( self::SLUG, $redirect_args );
		}

		if (
			\CetechDeliveryEngine\Domain\Enum\ShipmentCreationOutcome::AlreadyExistsComplete === $outcome
			|| \CetechDeliveryEngine\Domain\Enum\ShipmentCreationOutcome::CompletedExistingIncomplete === $outcome
		) {
			$this->actions->notices()->flash_success( ManualShipmentCreationMessages::already_exists() );
			$this->actions->redirect( self::SLUG, $redirect_args );
		}

		$message = match ( $outcome ) {
			\CetechDeliveryEngine\Domain\Enum\ShipmentCreationOutcome::ZeroShipmentsPickupOnly => ManualShipmentCreationMessages::for_preview_code( ManualShipmentCreationPreview::CODE_PICKUP_ONLY ),
			\CetechDeliveryEngine\Domain\Enum\ShipmentCreationOutcome::WaitingForDeliveryFee => ManualShipmentCreationMessages::for_preview_code( ManualShipmentCreationPreview::CODE_WAITING_FOR_FEE ),
			\CetechDeliveryEngine\Domain\Enum\ShipmentCreationOutcome::NotDeliveryEngineOrder => ManualShipmentCreationMessages::for_preview_code( ManualShipmentCreationPreview::CODE_NO_SNAPSHOT ),
			\CetechDeliveryEngine\Domain\Enum\ShipmentCreationOutcome::Ineligible => ManualShipmentCreationMessages::for_preview_code( ManualShipmentCreationPreview::CODE_INELIGIBLE ),
			\CetechDeliveryEngine\Domain\Enum\ShipmentCreationOutcome::FeatureDisabled => ManualShipmentCreationMessages::for_preview_code( ManualShipmentCreationPreview::CODE_FEATURE_DISABLED ),
			\CetechDeliveryEngine\Domain\Enum\ShipmentCreationOutcome::InvalidSnapshot => ManualShipmentCreationMessages::for_preview_code( ManualShipmentCreationPreview::CODE_INVALID_SNAPSHOT ),
			default => ManualShipmentCreationMessages::persistence_failed(),
		};

		$this->actions->notices()->flash_error( $message );
		$this->actions->redirect(
			self::SLUG,
			[ ManualShipmentCreationPreviewFactory::ORDER_ID_QUERY => (string) $order_id ] + StaffReturn::from_request()->args()
		);
	}

	/**
	 * The person has just checked the order, so its parts go straight on to packing.
	 *
	 * @param list<Shipment> $shipments
	 */
	private function start_created( array $shipments ): bool {
		if ( [] === $shipments || ! $this->can_change_status() ) {
			return false;
		}

		$started = true;

		foreach ( $shipments as $shipment ) {
			$started = $this->status->change( $shipment->id, ShipmentStatus::Processing, ShipmentStatusChangeRequest::staff_normal( '', $this->actor_id() ) )->ok && $started;
		}

		return $started;
	}

	private function actor_id(): ?int {
		return function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : null;
	}

	public function render(): void {
		AdminPageAccess::require_capability( 'manage_shipments' );

		if ( ! $this->flags->is_enabled( 'enable_shipment_records' ) ) {
			wp_die(
				esc_html__(
					'You do not have permission to access this page.',
					'cetech-woocommerce-delivery-engine'
				)
			);
		}

		if ( $this->activity instanceof ShipmentActivityCursor ) {
			$this->activity->mark_reviewed_for_current_user();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$shipment_id = isset( $_GET['shipment'] ) ? absint( wp_unslash( (string) $_GET['shipment'] ) ) : 0;

		if ( $shipment_id > 0 ) {
			$this->render_detail( $shipment_id );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order_id = isset( $_GET[ ManualShipmentCreationPreviewFactory::ORDER_ID_QUERY ] )
			? absint( wp_unslash( (string) $_GET[ ManualShipmentCreationPreviewFactory::ORDER_ID_QUERY ] ) )
			: 0;

		if ( $order_id > 0 && $this->preview instanceof ManualShipmentCreationPreviewFactory ) {
			$this->render_create_preview( $order_id );
			return;
		}

		$this->render_list();
	}

	private function render_list(): void {
		$search = $this->request_search();
		$status = $this->request_status();
		$page   = $this->request_page();
		$result = $this->query->list( $search, $status, $page );

		AdminPageLayout::open_page();
		if ( $this->actions instanceof AdminActionHandler ) {
			$this->actions->notices()->render_notices();
		}
		AdminPageLayout::render_page_header(
			__( 'Delivery Engine', 'cetech-woocommerce-delivery-engine' ),
			__( 'Shipments', 'cetech-woocommerce-delivery-engine' ),
			__( 'Every delivery and pickup, finished ones too. To see what has to be done now, open Delivery Work.', 'cetech-woocommerce-delivery-engine' ),
			null,
			[
				'label' => __( 'Delivery Work', 'cetech-woocommerce-delivery-engine' ),
				'url'   => DeliveryWorkPage::url(),
			]
		);

		$this->render_filters( $search, $status );

		if ( [] === $result->rows ) {
			if ( '' === $search && '' === $status ) {
				AdminPageLayout::render_empty_state(
					__( 'No shipments have been created yet.', 'cetech-woocommerce-delivery-engine' ),
					__( 'Paid Delivery Engine orders appear here automatically after payment is confirmed. Cash on Delivery orders need a shipment created from the order record.', 'cetech-woocommerce-delivery-engine' )
				);
			} else {
				AdminPageLayout::render_empty_state(
					__( 'No shipments match these filters.', 'cetech-woocommerce-delivery-engine' ),
					__( 'Try a different shipment reference, order number, tracking number, or status.', 'cetech-woocommerce-delivery-engine' )
				);
			}

			$this->render_create_from_order_lookup();
			AdminPageLayout::close_page();
			return;
		}

		$rows     = [];
		$back     = StaffReturn::to( StaffReturn::SHIPMENTS, [ 's' => $search, 'status' => $status, 'paged' => $page > 1 ? $page : '' ] );
		$journeys = $this->work?->journeys( array_map( static fn ( ShipmentListRow $row ): Shipment => $row->shipment, $result->rows ) ) ?? [];

		foreach ( $result->rows as $row ) {
			$rows[] = $this->list_row_cells( $row, $back, $journeys[ $row->shipment->id ] ?? DeliveryJourney::of( $row->shipment ) );
		}

		AdminPageRenderer::render_table(
			[
				__( 'Shipment', 'cetech-woocommerce-delivery-engine' ),
				__( 'Order', 'cetech-woocommerce-delivery-engine' ),
				__( 'Customer', 'cetech-woocommerce-delivery-engine' ),
				__( 'Delivery Option', 'cetech-woocommerce-delivery-engine' ),
				__( 'Items', 'cetech-woocommerce-delivery-engine' ),
				__( 'Status', 'cetech-woocommerce-delivery-engine' ),
				__( 'Estimated delivery', 'cetech-woocommerce-delivery-engine' ),
				__( 'Tracking', 'cetech-woocommerce-delivery-engine' ),
				__( 'Updated', 'cetech-woocommerce-delivery-engine' ),
			],
			$rows,
			true
		);

		$this->render_pagination( $result->page, $result->total_pages(), $search, $status );
		$this->render_create_from_order_lookup();

		AdminPageLayout::close_page();
	}

	private function render_detail( int $shipment_id ): void {
		$detail  = $this->query->detail( $shipment_id );
		$back    = StaffReturn::from_request();
		$receipt = $this->actions?->notices()->take_notice();

		AdminPageLayout::open_page( 'cetech-de-guide' );

		if ( null === $detail ) {
			AdminPageLayout::render_empty_state(
				__( 'Shipment not found.', 'cetech-woocommerce-delivery-engine' ),
				__( 'That shipment record is not available.', 'cetech-woocommerce-delivery-engine' ),
				$back->label(),
				$back->url()
			);
			AdminPageLayout::close_page();
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- chooses what to show, changes nothing.
		$viewed = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( (string) $_GET['step'] ) ) : '';
		$from   = isset( $_GET['from'] ) ? sanitize_key( wp_unslash( (string) $_GET['from'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$shipment = $detail->shipment;
		$journey  = DeliveryJourney::from_history( $shipment, $detail->events );

		( new ShipmentGuide( $this->flags, $this->query, $this->work ) )->render( $detail, $back, $receipt, $viewed, $from, $this->can_change_status() );

		do_action( self::DETAIL_PANELS_ACTION, $shipment, $journey );

		echo '<div class="cetech-de-guide-more"><h2>' . esc_html__( 'More about this order', 'cetech-woocommerce-delivery-engine' ) . '</h2>';

		AdminPageLayout::open_advanced( $shipment->isPickup() ? __( 'Note for the customer', 'cetech-woocommerce-delivery-engine' ) : __( 'Tracking and note for the customer', 'cetech-woocommerce-delivery-engine' ) );
		$this->can_edit_tracking() ? $this->render_tracking_form( $shipment ) : $this->render_definition_table( $this->tracking_rows( $shipment ) );
		AdminPageLayout::close_advanced();

		if ( $this->can_update_eta() ) {
			AdminPageLayout::open_advanced( __( 'Change the estimate', 'cetech-woocommerce-delivery-engine' ) );
			$this->render_eta_form( $shipment );
			AdminPageLayout::close_advanced();
		}

		AdminPageLayout::open_advanced( __( 'Charge and internal details', 'cetech-woocommerce-delivery-engine' ) );
		$this->render_definition_table( $this->record_rows( $detail ) );
		AdminPageLayout::close_advanced();

		AdminPageLayout::open_advanced( __( 'History: who did what', 'cetech-woocommerce-delivery-engine' ) );
		$this->render_history( $detail );
		AdminPageLayout::close_advanced();

		if ( $this->can_change_status() ) {
			AdminPageLayout::open_advanced( __( 'Correct status', 'cetech-woocommerce-delivery-engine' ) );
			$this->render_correction_form( $shipment );
			AdminPageLayout::close_advanced();
		}

		echo '</div>';
		AdminPageLayout::close_page();
	}

	private function render_create_from_order_lookup(): void {
		$requested = $this->requested_create_order_id();

		AdminPageLayout::open_advanced( __( 'Create shipment from order', 'cetech-woocommerce-delivery-engine' ) );
		echo '<div class="cetech-de-create-from-order">';
		echo '<p class="description">' . esc_html__( 'Only for an order that is missing. Paid orders come by themselves, and cash on delivery orders wait in Delivery Work.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		echo '<label for="cetech-de-create-order-id">' . esc_html__( 'WooCommerce Order ID', 'cetech-woocommerce-delivery-engine' ) . '</label> ';
		echo '<input id="cetech-de-create-order-id" type="number" min="1" step="1" name="' . esc_attr( ManualShipmentCreationPreviewFactory::ORDER_ID_QUERY ) . '" value="' . esc_attr( $requested > 0 ? (string) $requested : '' ) . '" /> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Find order', 'cetech-woocommerce-delivery-engine' ) . '</button>';
		echo '</form>';
		echo '</div>';
		AdminPageLayout::close_advanced();
	}

	/**
	 * The first step of a cash on delivery order: check it. The same frame as every other step.
	 */
	private function render_create_preview( int $order_id ): void {
		$preview = $this->preview->from_order_id( $order_id );
		$back    = StaffReturn::from_request();
		$receipt = $this->actions?->notices()->take_notice();
		$pickup  = [] === array_filter( $preview->groups, static fn ( $group ): bool => __( 'Store pickup', 'cetech-woocommerce-delivery-engine' ) !== $group->fulfilment_label );
		$steps   = $pickup ? [ DeliveryJourney::CHECK, DeliveryJourney::PREPARE, DeliveryJourney::COLLECT ] : [ DeliveryJourney::CHECK, DeliveryJourney::PACK, DeliveryJourney::SEND, DeliveryJourney::DELIVER ];

		$station = [] !== array_filter( $preview->groups, static fn ( ManualShipmentPreviewGroup $group ): bool => $group->to_station );

		AdminPageLayout::open_page( 'cetech-de-guide' );
		echo '<header class="cetech-de-guide-header"><p class="cetech-de-guide-back"><a href="' . esc_url( $back->url() ) . '"><span aria-hidden="true">←</span> ' . esc_html( $back->label() ) . '</a></p>';
		/* translators: %s: order number */
		echo '<h1>' . esc_html( sprintf( __( 'Order %s', 'cetech-woocommerce-delivery-engine' ), '' !== $preview->order_number ? $preview->order_number : (string) $order_id ) . ( '' !== $preview->customer_name ? ' · ' . $preview->customer_name : '' ) ) . '</h1></header>';

		if ( $preview->can_create() ) {
			ShipmentGuide::render_new_order_steps( $steps, $station );
		}

		echo '<section class="cetech-de-task" aria-labelledby="cetech-de-task">';

		if ( null !== $receipt ) {
			echo '<p class="cetech-de-receipt cetech-de-receipt--' . ( 'error' === $receipt['type'] ? 'bad' : 'good' ) . '" role="' . ( 'error' === $receipt['type'] ? 'alert' : 'status' ) . '">' . esc_html( $receipt['message'] ) . '</p>';
		}

		echo '<h2 id="cetech-de-task" tabindex="-1">' . esc_html( $preview->can_create() ? DeliveryTaskText::step( DeliveryJourney::CHECK ) : __( 'Nothing to start here', 'cetech-woocommerce-delivery-engine' ) ) . '</h2>';
		echo '<p class="cetech-de-task-help">' . esc_html( $preview->can_create() ? __( 'Read the order below. Check that the goods are in the shop and that you can reach the customer. Customer payment and totals stay in WooCommerce.', 'cetech-woocommerce-delivery-engine' ) : $preview->message ) . '</p>';

		if ( null !== $preview->order_id ) {
			$order_cell = esc_html( $preview->order_number );

			if ( '' !== $preview->order_url ) {
				$order_cell = '<a href="' . esc_url( $preview->order_url ) . '">' . $order_cell . '</a>';
			}

			$order   = function_exists( 'wc_get_order' ) ? wc_get_order( $preview->order_id ) : null;
			$contact = $order instanceof \WC_Order ? DeliveryContact::from_order( $order ) : null;
			$unpaid  = $order instanceof \WC_Order ? DayDeliveriesQuery::unpaid_amount( $order ) : null;
			$rows    = [
				[ __( 'WooCommerce order', 'cetech-woocommerce-delivery-engine' ), $order_cell ],
				[ __( 'Order date', 'cetech-woocommerce-delivery-engine' ), esc_html( $preview->order_date !== '' ? $preview->order_date : '—' ) ],
				[ __( 'Destination', 'cetech-woocommerce-delivery-engine' ), null === $contact || [] === $contact->address_lines ? esc_html( $preview->destination_summary !== '' ? $preview->destination_summary : '—' ) : ShipmentPresentation::address_html( $contact ) ],
				[ __( 'Phone', 'cetech-woocommerce-delivery-engine' ), ShipmentPresentation::phone_html( $contact, $preview->order_number ) ],
				[ __( 'Payment method', 'cetech-woocommerce-delivery-engine' ), esc_html( $preview->payment_method_label !== '' ? $preview->payment_method_label : '—' ) ],
			];

			$note = ShipmentPresentation::customer_note( $contact, $station );

			if ( '' !== $note[1] ) {
				$rows[] = $note;
			}

			if ( null !== $unpaid && $order instanceof \WC_Order ) {
				/* translators: %s: amount of money */
				$rows[] = [ __( 'Payment', 'cetech-woocommerce-delivery-engine' ), '<strong>' . esc_html( sprintf( __( 'Collect %s from the customer, for the whole order', 'cetech-woocommerce-delivery-engine' ), ShipmentPresentation::amount( $unpaid, (string) $order->get_currency() ) ) ) . '</strong>' ];
			}

			$this->render_definition_table( $rows );
		}

		if ( [] !== $preview->groups ) {
			AdminPageLayout::open_section( __( 'Delivery groups', 'cetech-woocommerce-delivery-engine' ) );
			$group_rows = [];

			foreach ( $preview->groups as $group ) {
				$state = esc_html__( 'Ready to create', 'cetech-woocommerce-delivery-engine' );

				if ( $group->is_pickup ) {
					$state = esc_html__( 'Store pickup — no delivery shipment', 'cetech-woocommerce-delivery-engine' );
				} elseif ( null !== $group->existing_shipment_number ) {
					$state = esc_html(
						sprintf(
							/* translators: %s: shipment reference */
							__( 'Shipment already exists: %s', 'cetech-woocommerce-delivery-engine' ),
							$group->existing_shipment_number
						)
					);

					if ( null !== $group->existing_shipment_id && $group->existing_shipment_id > 0 ) {
						$link  = add_query_arg(
							[
								'page'     => self::SLUG,
								'shipment' => (string) $group->existing_shipment_id,
							],
							admin_url( 'admin.php' )
						);
						$state = '<a href="' . esc_url( $link ) . '">' . $state . '</a>';
					}
				}

				$group_rows[] = [
					esc_html( $group->delivery_option_label ),
					esc_html( $group->fulfilment_label ),
					esc_html( '' !== $group->eta_original ? $group->eta_original : '—' ),
					$state,
				];
			}

			AdminPageRenderer::render_table(
				[
					__( 'Delivery option', 'cetech-woocommerce-delivery-engine' ),
					__( 'Fulfilment', 'cetech-woocommerce-delivery-engine' ),
					__( 'Original estimated delivery', 'cetech-woocommerce-delivery-engine' ),
					__( 'Shipment', 'cetech-woocommerce-delivery-engine' ),
				],
				$group_rows,
				true
			);
			AdminPageLayout::close_section();
		}

		if ( [] !== $preview->items ) {
			AdminPageLayout::open_section( __( 'Items', 'cetech-woocommerce-delivery-engine' ) );
			$item_rows = [];

			foreach ( $preview->items as $item ) {
				$item_rows[] = [
					esc_html( $item->name ),
					esc_html( (string) $item->quantity ),
					esc_html( $item->delivery_option_label ),
				];
			}

			AdminPageRenderer::render_table(
				[
					__( 'Item', 'cetech-woocommerce-delivery-engine' ),
					__( 'Quantity', 'cetech-woocommerce-delivery-engine' ),
					__( 'Delivery option', 'cetech-woocommerce-delivery-engine' ),
				],
				$item_rows,
				true
			);
			AdminPageLayout::close_section();
		}

		if ( $preview->can_create() && $this->creation instanceof ShipmentService ) {
			echo '<form method="post" action="" data-cetech-de-once>';
			echo AdminFormHelper::nonce_field_html( self::ACTION_CREATE_FROM_ORDER );
			echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_CREATE_FROM_ORDER ) . '" />';
			echo '<input type="hidden" name="order_id" value="' . esc_attr( (string) $preview->order_id ) . '" />';
			echo $back->field_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped there.
			echo '<p class="cetech-de-task-submit"><button type="submit" class="button button-primary button-hero">' . esc_html(
				$this->can_change_status()
					? DeliveryTaskText::button( ShipmentStatus::AwaitingFulfilment, ShipmentStatus::Processing, $pickup )
					: __( 'Create shipment', 'cetech-woocommerce-delivery-engine' )
			) . '</button></p>';
			echo '</form>';
		} else {
			echo '<p><a class="button button-primary" href="' . esc_url( $back->url() ) . '">' . esc_html( $back->label() ) . '</a></p>';
		}

		echo '</section>';
		AdminPageLayout::close_page();
	}

	private function requested_create_order_id(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_GET[ ManualShipmentCreationPreviewFactory::ORDER_ID_QUERY ] )
			? absint( wp_unslash( (string) $_GET[ ManualShipmentCreationPreviewFactory::ORDER_ID_QUERY ] ) )
			: 0;
	}

	private function render_filters( string $search, string $status ): void {
		echo '<form method="get" class="cetech-de-list-toolbar" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		echo '<label class="screen-reader-text" for="cetech-de-shipment-search">' . esc_html__( 'Search shipments', 'cetech-woocommerce-delivery-engine' ) . '</label>';
		echo '<input id="cetech-de-shipment-search" type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Search shipment, order, or tracking', 'cetech-woocommerce-delivery-engine' ) . '" />';
		echo '<label class="screen-reader-text" for="cetech-de-shipment-status">' . esc_html__( 'Filter by status', 'cetech-woocommerce-delivery-engine' ) . '</label>';
		echo '<select id="cetech-de-shipment-status" name="status">';

		foreach ( ShipmentPresentation::status_filter_options() as $option ) {
			echo '<option value="' . esc_attr( $option['value'] ) . '"' . selected( $status, $option['value'], false ) . '>' . esc_html( $option['label'] ) . '</option>';
		}

		echo '</select>';
		echo '<button type="submit" class="button">' . esc_html__( 'Filter', 'cetech-woocommerce-delivery-engine' ) . '</button>';
		echo '</form>';
	}

	/**
	 * @return list<string>
	 */
	private function list_row_cells( ShipmentListRow $row, StaffReturn $back, DeliveryJourney $journey ): array {
		$shipment  = $row->shipment;
		$reference = ShipmentPresentation::staff_reference( $shipment );
		$detail    = $back->shipment_url( $shipment->id );
		$eta       = esc_html( ShipmentPresentation::list_eta_label( $shipment ) );

		if ( ShipmentPresentation::eta_original_and_current_differ( $shipment ) ) {
			$eta .= '<br /><span class="description">' . esc_html__( 'Current estimate', 'cetech-woocommerce-delivery-engine' ) . '</span>';
		}

		return [
			'<a id="' . esc_attr( StaffReturn::row_id( $shipment->id ) ) . '" href="' . esc_url( $detail ) . '"><strong>' . esc_html( $reference ) . '</strong></a>',
			$this->order_html( $row->order_number, $row->order_edit_url ),
			esc_html( $row->customer_label ),
			esc_html( ShipmentPresentation::delivery_option_label( $shipment ) ),
			esc_html( ShipmentPresentation::item_count_label( $row->item_count ) ),
			$this->status_html( $shipment ) . ( $journey->is_finished() ? '' : '<br /><span class="description">' . esc_html( DeliveryTaskText::position( $journey ) ) . '</span>' ),
			$eta,
			esc_html( ShipmentPresentation::tracking_state_label( $shipment ) ),
			esc_html( ShipmentPresentation::timestamp( $shipment->updated_at ) ),
		];
	}

	private function status_html( Shipment $shipment ): string {
		$label = StationDeliveryOptions::status_label( $shipment );

		return '<span class="' . esc_attr( ShipmentPresentation::status_badge_class( $shipment->status ) ) . '">' . esc_html( $label ) . '</span>';
	}

	private function order_html( string $order_number, ?string $order_edit_url ): string {
		$label = sprintf(
			/* translators: %s: WooCommerce order number */
			__( 'Order %s', 'cetech-woocommerce-delivery-engine' ),
			$order_number
		);

		if ( null !== $order_edit_url && '' !== $order_edit_url ) {
			return '<a href="' . esc_url( $order_edit_url ) . '">' . esc_html( $label ) . '</a>';
		}

		return esc_html( $label );
	}

	/**
	 * @return list<array{0: string, 1: string}>
	 */
	private function record_rows( ShipmentWorkspaceDetail $detail ): array {
		$shipment = $detail->shipment;
		$rows     = [ [ __( 'Customer delivery charge', 'cetech-woocommerce-delivery-engine' ), ShipmentPresentation::customer_delivery_charge( $shipment ) ] ];

		if ( '' !== $shipment->currency_code ) {
			$rows[] = [ __( 'Currency', 'cetech-woocommerce-delivery-engine' ), esc_html( $shipment->currency_code ) ];
		}

		if ( null !== $shipment->public_note && '' !== $shipment->public_note && ! $this->can_edit_tracking() ) {
			$rows[] = [ __( 'Public note', 'cetech-woocommerce-delivery-engine' ), esc_html( $shipment->public_note ) ];
		}

		if ( ShipmentPresentation::can_view_private_notes() && null !== $shipment->private_note && '' !== $shipment->private_note ) {
			$rows[] = [ __( 'Private note', 'cetech-woocommerce-delivery-engine' ), esc_html( $shipment->private_note ) ];
		}

		$rows   = array_merge( $rows, $this->operations_rows( $shipment ) );
		$rows[] = [ __( 'Created', 'cetech-woocommerce-delivery-engine' ), esc_html( ShipmentDispatchDate::to_display_with_time( $shipment->created_at ) ) ];
		$rows[] = [ __( 'Updated', 'cetech-woocommerce-delivery-engine' ), esc_html( ShipmentDispatchDate::to_display_with_time( $shipment->updated_at ) ) ];

		return $rows;
	}

	/**
	 * @return list<array{0: string, 1: string}>
	 */
	private function tracking_rows( Shipment $shipment ): array {
		if ( ! ShipmentPresentation::has_tracking( $shipment ) && ( null === $shipment->dispatch_at || '' === $shipment->dispatch_at ) ) {
			return [
				[ __( 'Tracking', 'cetech-woocommerce-delivery-engine' ), esc_html__( 'Not added', 'cetech-woocommerce-delivery-engine' ) ],
			];
		}

		$rows = [
			[ __( 'Tracking', 'cetech-woocommerce-delivery-engine' ), esc_html( ShipmentPresentation::tracking_state_label( $shipment ) ) ],
		];

		if ( null !== $shipment->tracking_carrier_display && '' !== $shipment->tracking_carrier_display ) {
			$rows[] = [ __( 'Carrier', 'cetech-woocommerce-delivery-engine' ), esc_html( $shipment->tracking_carrier_display ) ];
		}

		if ( null !== $shipment->tracking_number && '' !== $shipment->tracking_number ) {
			$rows[] = [ __( 'Tracking number', 'cetech-woocommerce-delivery-engine' ), esc_html( $shipment->tracking_number ) ];
		}

		if ( null !== $shipment->tracking_url && '' !== $shipment->tracking_url ) {
			$rows[] = [
				__( 'Tracking URL', 'cetech-woocommerce-delivery-engine' ),
				'<a href="' . esc_url( $shipment->tracking_url ) . '" rel="noopener noreferrer">' . esc_html( $shipment->tracking_url ) . '</a>',
			];
		}

		if ( null !== $shipment->dispatch_at && '' !== $shipment->dispatch_at ) {
			$rows[] = [ __( 'Dispatch date', 'cetech-woocommerce-delivery-engine' ), esc_html( $shipment->dispatch_at ) ];
		}

		return $rows;
	}

	/**
	 * @return list<array{0: string, 1: string}>
	 */
	private function operations_rows( Shipment $shipment ): array {
		$rows = [];

		if ( ShipmentPresentation::can_view_private_origins() && null !== $shipment->supplier_id ) {
			$rows[] = [
				__( 'Supplier', 'cetech-woocommerce-delivery-engine' ),
				esc_html(
					sprintf(
						/* translators: %d: stored historical supplier id */
						__( 'ID %d (historical name not recorded)', 'cetech-woocommerce-delivery-engine' ),
						$shipment->supplier_id
					)
				),
			];
		}

		if ( ShipmentPresentation::can_view_private_origins() && null !== $shipment->origin_id ) {
			$rows[] = [
				__( 'Origin', 'cetech-woocommerce-delivery-engine' ),
				esc_html(
					sprintf(
						/* translators: %d: stored historical origin id */
						__( 'ID %d (historical name not recorded)', 'cetech-woocommerce-delivery-engine' ),
						$shipment->origin_id
					)
				),
			];
		}

		if ( ShipmentPresentation::can_view_private_costs() && null !== $shipment->internal_cost && '' !== $shipment->internal_cost ) {
			$rows[] = [ __( 'Internal cost', 'cetech-woocommerce-delivery-engine' ), esc_html( $shipment->internal_cost ) ];
		}

		return $rows;
	}

	private function render_history( ShipmentWorkspaceDetail $detail ): void {
		if ( [] === $detail->events ) {
			echo '<p>' . esc_html__( 'No shipment history has been recorded yet.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
			return;
		}

		$events = array_reverse( $detail->events );
		$rows   = [];

		foreach ( $events as $event ) {
			$note = $this->history_note_html( $event );

			$event_cell = esc_html( ShipmentPresentation::event_label( $event ) );
			$event_cell .= '<br /><span class="description">' . ShipmentPresentation::history_actor_html( $event ) . '</span>';

			$rows[] = [
				esc_html( ShipmentDispatchDate::to_display_with_time( $event->event_at ) ),
				$event_cell,
				'' !== $note ? $note : '—',
			];
		}

		AdminPageRenderer::render_table(
			[
				__( 'When', 'cetech-woocommerce-delivery-engine' ),
				__( 'Event', 'cetech-woocommerce-delivery-engine' ),
				__( 'Note', 'cetech-woocommerce-delivery-engine' ),
			],
			$rows,
			true
		);
	}

	/**
	 * @param list<array{0: string, 1: string}> $rows
	 */
	private function render_definition_table( array $rows ): void {
		echo '<table class="form-table cetech-de-form-table" role="presentation"><tbody>';

		foreach ( $rows as $row ) {
			echo '<tr>';
			echo '<th scope="row">' . esc_html( $row[0] ) . '</th>';
			echo '<td>' . wp_kses( $row[1], $this->allowed_detail_html() ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	private function render_pagination( int $page, int $total_pages, string $search, string $status ): void {
		if ( $total_pages <= 1 || ! function_exists( 'paginate_links' ) ) {
			return;
		}

		$links = paginate_links(
			[
				'base'      => esc_url( add_query_arg( 'paged', '%#%', $this->list_url( $search, $status ) ) ),
				'format'    => '',
				'current'   => $page,
				'total'     => $total_pages,
				'prev_text' => __( '&laquo; Previous', 'cetech-woocommerce-delivery-engine' ),
				'next_text' => __( 'Next &raquo;', 'cetech-woocommerce-delivery-engine' ),
				'type'      => 'plain',
			]
		);

		if ( ! is_string( $links ) || '' === $links ) {
			return;
		}

		echo '<nav class="tablenav bottom cetech-de-shipment-pagination" aria-label="' . esc_attr__( 'Shipment list pagination', 'cetech-woocommerce-delivery-engine' ) . '">';
		echo '<div class="tablenav-pages">' . wp_kses( $links, $this->allowed_detail_html() ) . '</div>';
		echo '</nav>';
	}

	private function can_edit_tracking(): bool {
		return $this->tracking instanceof ShipmentTrackingService;
	}

	private function can_change_status(): bool {
		return $this->status instanceof ShipmentStatusService
			&& current_user_can( 'update_shipment_status' );
	}

	private function can_update_eta(): bool {
		return $this->eta instanceof ShipmentEtaService
			&& current_user_can( 'update_shipment_status' );
	}

	private function history_note_html( ShipmentEvent $event ): string {
		$parts = [];

		if ( ! ShipmentPresentation::is_correction_event( $event ) && null !== $event->public_note && '' !== $event->public_note ) {
			$parts[] = esc_html( $event->public_note );
		}

		if ( null !== $event->internal_note && '' !== $event->internal_note && ! DeliveryJourney::is_packing_note( $event ) ) {
			$parts[] = esc_html( ShipmentPresentation::operational_reason_label( $event->internal_note ) );
		}

		return implode( '<br />', $parts );
	}

	private function render_correction_form( Shipment $shipment ): void {
		echo '<div class="cetech-de-shipment-correction">';
		echo '<p class="description">' . esc_html__( 'Use this only to fix a status that was recorded incorrectly. This is not a normal workflow action. The reason stays internal and is not shown to the customer.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="cetech-de-shipment-ops-form">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		echo '<input type="hidden" name="shipment_id" value="' . esc_attr( (string) $shipment->id ) . '" />';
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_CORRECT_STATUS ) . '" />';
		AdminFormHelper::nonce_field( self::ACTION_CORRECT_STATUS );
		echo StaffReturn::from_request()->field_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped there.

		echo '<p>';
		echo '<label for="cetech-de-correct-status">' . esc_html__( 'Corrected status', 'cetech-woocommerce-delivery-engine' ) . '</label><br />';
		echo '<select id="cetech-de-correct-status" name="target_status" required>';

		foreach ( ShipmentStatus::cases() as $status ) {
			if ( $status === $shipment->status || ! $status->applies_to( $shipment->fulfilment_choice ) ) {
				continue;
			}

			echo '<option value="' . esc_attr( $status->value ) . '">' . esc_html( $status->label() ) . '</option>';
		}

		echo '</select></p>';
		echo '<p>';
		echo '<label for="cetech-de-correct-reason">' . esc_html__( 'Correction reason', 'cetech-woocommerce-delivery-engine' );
		echo ' <span class="description">' . esc_html__( '(required)', 'cetech-woocommerce-delivery-engine' ) . '</span></label><br />';
		echo '<textarea class="large-text" id="cetech-de-correct-reason" name="status_reason" rows="3" required></textarea>';
		echo '</p>';
		echo '<p class="submit">';
		echo '<button type="submit" class="button">' . esc_html__( 'Save correction', 'cetech-woocommerce-delivery-engine' ) . '</button>';
		echo '</p>';
		echo '</form></div>';
	}

	private function render_eta_form( Shipment $shipment ): void {
		AdminPageLayout::open_section( $shipment->isPickup() ? __( 'Estimated time to prepare', 'cetech-woocommerce-delivery-engine' ) : ( StationDeliveryOptions::serves( $shipment ) ? __( 'Estimated arrival at the station', 'cetech-woocommerce-delivery-engine' ) : __( 'Estimated delivery', 'cetech-woocommerce-delivery-engine' ) ) );
		if ( ! PromiseShipmentLegacyEtaGuard::allows_text_edit( $shipment ) ) {
			echo '<p>' . esc_html__( 'Read the original recorded delivery estimate and update its separate current estimate in the protected Service Promises editor.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
			echo '<p><a class="button" href="' . esc_url( add_query_arg( [ 'page' => PromiseConfigurationPage::SLUG, 'shipment_id' => (string) $shipment->id ], admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Open protected shipment estimate editor', 'cetech-woocommerce-delivery-engine' ) . '</a></p>';
			AdminPageLayout::close_section();
			return;
		}
		echo '<p><strong>' . esc_html__( 'Original estimate', 'cetech-woocommerce-delivery-engine' ) . ':</strong> ';
		echo esc_html( '' !== trim( (string) $shipment->eta_original ) ? (string) $shipment->eta_original : '—' );
		echo '</p>';
		echo '<p class="description">' . esc_html__( 'The original checkout estimate cannot be changed. Update only the current operational estimate. The reason stays internal and is not shown to the customer.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="cetech-de-shipment-ops-form">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		echo '<input type="hidden" name="shipment_id" value="' . esc_attr( (string) $shipment->id ) . '" />';
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_UPDATE_ETA ) . '" />';
		AdminFormHelper::nonce_field( self::ACTION_UPDATE_ETA );
		echo StaffReturn::from_request()->field_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped there.

		echo '<table class="form-table cetech-de-form-table" role="presentation"><tbody>';
		AdminFormHelper::date_field(
			'eta_date',
			__( 'New date', 'cetech-woocommerce-delivery-engine' ),
			'',
			__( 'Pick a date, and the customer reads the day with its date. The words below are then replaced.', 'cetech-woocommerce-delivery-engine' )
		);
		AdminFormHelper::text_field(
			'eta_current',
			__( 'Or in your own words', 'cetech-woocommerce-delivery-engine' ),
			(string) $shipment->eta_current,
			false,
			__( 'For more than one day, for example "28 to 30 December". The customer reads exactly this. Always write the date: "Monday" alone is wrong a week later.', 'cetech-woocommerce-delivery-engine' )
		);
		AdminFormHelper::textarea_field(
			'eta_reason',
			__( 'Reason for updating the estimate', 'cetech-woocommerce-delivery-engine' ),
			'',
			3,
			__( 'Required when the current estimate actually changes. This is not the public shipment note.', 'cetech-woocommerce-delivery-engine' ),
			true
		);
		echo '</tbody></table>';
		echo '<p class="submit">';
		echo '<button type="submit" class="button">' . esc_html__( 'Update current estimate', 'cetech-woocommerce-delivery-engine' ) . '</button>';
		echo '</p>';
		echo '</form>';
		AdminPageLayout::close_section();
	}

	private function render_tracking_form( Shipment $shipment ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="cetech-de-shipment-tracking-form">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		echo '<input type="hidden" name="shipment_id" value="' . esc_attr( (string) $shipment->id ) . '" />';
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_SAVE_TRACKING ) . '" />';
		AdminFormHelper::nonce_field( self::ACTION_SAVE_TRACKING );
		echo StaffReturn::from_request()->field_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped there.

		if ( $shipment->isPickup() ) {
			AdminPageLayout::open_form_panel(
				__( 'Note for the customer', 'cetech-woocommerce-delivery-engine' ),
				__( 'Saving the note does not change the status.', 'cetech-woocommerce-delivery-engine' )
			);
			AdminFormHelper::textarea_field(
				'public_note',
				__( 'Public pickup note', 'cetech-woocommerce-delivery-engine' ),
				(string) $shipment->public_note,
				4,
				__( 'Visible to the customer.', 'cetech-woocommerce-delivery-engine' )
			);
			AdminPageLayout::close_form_panel();

			echo '<p class="submit">';
			echo '<button type="submit" class="button">' . esc_html__( 'Save note', 'cetech-woocommerce-delivery-engine' ) . '</button>';
			echo '</p>';
			echo '</form>';

			return;
		}

		AdminPageLayout::open_form_panel(
			__( 'Tracking details', 'cetech-woocommerce-delivery-engine' ),
			__( 'These details can be shown to the customer. Saving them does not change the shipment status.', 'cetech-woocommerce-delivery-engine' )
		);
		AdminFormHelper::text_field(
			'tracking_carrier',
			__( 'Carrier', 'cetech-woocommerce-delivery-engine' ),
			(string) $shipment->tracking_carrier_display,
			false,
			__( 'Public carrier name shown to the customer. Leave blank if no carrier has been recorded.', 'cetech-woocommerce-delivery-engine' )
		);
		AdminFormHelper::text_field(
			'tracking_number',
			__( 'Tracking number', 'cetech-woocommerce-delivery-engine' ),
			(string) $shipment->tracking_number,
			false,
			__( 'The tracking number from the carrier. This is not the shipment reference.', 'cetech-woocommerce-delivery-engine' )
		);
		AdminFormHelper::url_field(
			'tracking_url',
			__( 'Tracking URL', 'cetech-woocommerce-delivery-engine' ),
			(string) $shipment->tracking_url,
			__( 'Full web address starting with http or https. Leave blank if there is no tracking page.', 'cetech-woocommerce-delivery-engine' )
				. ( $this->flags->is_enabled( 'enable_tracking_links' ) ? '' : ' ' . __( 'Customers do not see this link now, only the carrier and the number. An administrator can change that under Delivery Engine → Settings, "Show tracking links to customers".', 'cetech-woocommerce-delivery-engine' ) )
		);
		AdminFormHelper::date_field(
			'dispatch_date',
			__( 'Dispatch date', 'cetech-woocommerce-delivery-engine' ),
			ShipmentDispatchDate::to_staff_date( $shipment->dispatch_at ),
			__( 'Filled in when the shipment is marked dispatched. A date you type here stays, and does not mark the shipment as dispatched.', 'cetech-woocommerce-delivery-engine' )
		);
		AdminFormHelper::textarea_field(
			'public_note',
			__( 'Public shipment note', 'cetech-woocommerce-delivery-engine' ),
			(string) $shipment->public_note,
			4,
			__( 'Visible to the customer. Private operational notes stay in the Delivery section and are never shown to customers.', 'cetech-woocommerce-delivery-engine' )
		);
		AdminPageLayout::close_form_panel();

		echo '<p class="submit">';
		echo '<button type="submit" class="button">' . esc_html__( 'Save tracking', 'cetech-woocommerce-delivery-engine' ) . '</button>';
		echo '</p>';
		echo '</form>';
	}

	private function list_url( ?string $search = null, ?string $status = null ): string {
		$args = [ 'page' => self::SLUG ];

		if ( null !== $search && '' !== $search ) {
			$args['s'] = $search;
		}

		if ( null !== $status && '' !== $status ) {
			$args['status'] = $status;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * @return array<string, array<string, bool|array<string, bool>>>
	 */
	private function allowed_detail_html(): array {
		return [
			'a'      => [
				'href'   => true,
				'rel'    => true,
				'class'  => true,
				'target' => true,
			],
			'span'   => [
				'class'        => true,
				'aria-current' => true,
			],
			'strong' => [],
			'br'     => [],
			'nav'    => [
				'class'      => true,
				'aria-label' => true,
			],
		];
	}

	private function request_search(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) : '';
	}

	private function request_status(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( (string) $_GET['status'] ) ) : '';

		return $status;
	}

	private function request_page(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( (string) $_GET['paged'] ) ) ) : 1;
	}
}
