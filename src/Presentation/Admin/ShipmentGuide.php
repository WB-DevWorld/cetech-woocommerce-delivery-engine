<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Shipment\CollectionHold;
use CetechDeliveryEngine\Application\Shipment\DeliveryJourney;
use CetechDeliveryEngine\Application\Shipment\DeliveryWorkQuery;
use CetechDeliveryEngine\Application\Shipment\DeliveryWorkRow;
use CetechDeliveryEngine\Application\Shipment\ShipmentDispatchDate;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusTransitionPolicy;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceDetail;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Application\Shipment\StationDeliveryOptions;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentEvent;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;

/**
 * The guided part of a shipment's page: where this order is, what to do now, how to go on, how to go
 * back, and who has the goods. ShipmentsPage handles what its forms send.
 *
 * Opening a step never changes anything. Only a button in a form does.
 */
final class ShipmentGuide {

	/** Fires inside the open task, for tools this step needs: ( Shipment $shipment, DeliveryJourney $journey ). */
	public const TASK_TOOLS_ACTION = 'cetech_de_shipment_task_tools';

	private const TASK_ID    = 'cetech-de-task';
	private const RECEIPT_ID = 'cetech-de-receipt';

	/** Order statuses that mean the goods should not go out. */
	private const STOPPED_ORDERS = [ 'cancelled', 'refunded', 'failed', 'trash' ];

	public function __construct(
		private readonly FeatureFlags $flags,
		private readonly ShipmentWorkspaceQuery $workspace,
		private readonly ?DeliveryWorkQuery $work = null
	) {
	}

	/**
	 * @param array{type: string, message: string}|null $receipt    What the last button did.
	 * @param string                                    $viewed     A finished step the person opened, or empty.
	 * @param string                                    $came_from  The list this order was in before the last button, or empty.
	 */
	public function render( ShipmentWorkspaceDetail $detail, StaffReturn $back, ?array $receipt, string $viewed, string $came_from, bool $can_change ): void {
		$journey = DeliveryJourney::from_history( $detail->shipment, $detail->events );
		$viewed  = $journey->is_done( $viewed ) ? $viewed : '';

		$this->render_header( $detail, $back );
		$this->render_steps( $detail->shipment, $journey, $back, $viewed );

		if ( '' !== $viewed ) {
			$this->render_done_step( $detail, $journey, $back, $viewed, $can_change );
			return;
		}

		$this->render_task( $detail, $journey, $back, $receipt, $came_from, $can_change );
		$this->render_other_parts( $detail->shipment, $back );
	}

	private function render_header( ShipmentWorkspaceDetail $detail, StaffReturn $back ): void {
		/* translators: %s: order number */
		$order = sprintf( __( 'Order %s', 'cetech-woocommerce-delivery-engine' ), $detail->order_number );

		echo '<header class="cetech-de-guide-header">';
		echo '<p class="cetech-de-guide-back"><a href="' . esc_url( $back->url( $detail->shipment->id ) ) . '"><span aria-hidden="true">←</span> ' . esc_html( $back->label() ) . '</a></p>';
		/* translators: 1: Delivery or Pickup, 2: shipment reference, 3: customer */
		echo '<h1>' . esc_html( sprintf( __( '%1$s %2$s for %3$s', 'cetech-woocommerce-delivery-engine' ), $detail->shipment->isPickup() ? __( 'Pickup', 'cetech-woocommerce-delivery-engine' ) : __( 'Delivery', 'cetech-woocommerce-delivery-engine' ), ShipmentPresentation::staff_reference( $detail->shipment ), $detail->customer_label ) ) . '</h1>';
		echo '<p class="cetech-de-guide-sub">';
		echo null !== $detail->order_edit_url && '' !== $detail->order_edit_url ? '<a href="' . esc_url( $detail->order_edit_url ) . '">' . esc_html( $order ) . '</a>' : esc_html( $order );
		echo ' <span class="' . esc_attr( ShipmentPresentation::status_badge_class( $detail->shipment->status ) ) . '">' . esc_html( StationDeliveryOptions::status_label( $detail->shipment ) ) . '</span>';
		echo '</p></header>';
	}

	private function render_steps( Shipment $shipment, DeliveryJourney $journey, StaffReturn $back, string $viewed ): void {
		echo '<nav aria-label="' . esc_attr__( 'Steps of this order', 'cetech-woocommerce-delivery-engine' ) . '"><ol class="cetech-de-guide-steps">';

		foreach ( $journey->steps() as $step ) {
			$done = $journey->is_done( $step );
			$here = ! $done && ! $journey->is_finished() && $step === $journey->step;

			[ $class, $state ] = match ( true ) {
				$done => [ 'is-done', __( 'Done', 'cetech-woocommerce-delivery-engine' ) ],
				$journey->is_cancelled() => [ 'is-later', __( 'Cancelled', 'cetech-woocommerce-delivery-engine' ) ],
				$here && DeliveryJourney::STAGE_PROBLEM === $journey->stage => [ 'is-problem', __( 'Problem here', 'cetech-woocommerce-delivery-engine' ) ],
				$here && $journey->is_waiting() => [ 'is-here', __( 'Waiting', 'cetech-woocommerce-delivery-engine' ) ],
				$here => [ 'is-here', __( 'You are here', 'cetech-woocommerce-delivery-engine' ) ],
				default => [ 'is-later', __( 'Later', 'cetech-woocommerce-delivery-engine' ) ],
			};

			$name = '<span class="cetech-de-guide-step-name">' . esc_html( DeliveryTaskText::step( $step, $journey->station ) ) . '</span>';
			$url  = $done && $step !== $viewed ? $back->shipment_url( $shipment->id, [ 'step' => $step ] ) : ( $here && '' !== $viewed ? $back->shipment_url( $shipment->id ) : '' );

			echo '<li class="' . esc_attr( $class . ( $step === $viewed ? ' is-viewed' : '' ) ) . '"' . ( $here ? ' aria-current="step"' : '' ) . '>';
			echo '<span class="cetech-de-guide-step-mark" aria-hidden="true">' . ( $done ? '✓' : esc_html( (string) $journey->number( $step ) ) ) . '</span><span class="cetech-de-guide-step-text">';
			echo '' === $url ? $name : '<a href="' . esc_url( $url ) . '">' . $name . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			echo '<span class="cetech-de-guide-step-state">' . esc_html( $step === $viewed ? __( 'Done. You are looking at it', 'cetech-woocommerce-delivery-engine' ) : $state ) . '</span></span></li>';
		}

		echo '</ol></nav>';
	}

	/**
	 * The steps of an order that has no record yet. The first one is open, nothing can be looked back at.
	 *
	 * @param list<string> $steps
	 */
	public static function render_new_order_steps( array $steps, bool $station = false ): void {
		echo '<nav aria-label="' . esc_attr__( 'Steps of this order', 'cetech-woocommerce-delivery-engine' ) . '"><ol class="cetech-de-guide-steps">';
		foreach ( $steps as $index => $step ) {
			echo ( 0 === $index ? '<li class="is-here" aria-current="step">' : '<li class="is-later">' ) . '<span class="cetech-de-guide-step-mark" aria-hidden="true">' . esc_html( (string) ( $index + 1 ) ) . '</span><span class="cetech-de-guide-step-text"><span class="cetech-de-guide-step-name">' . esc_html( DeliveryTaskText::step( $step, $station ) ) . '</span><span class="cetech-de-guide-step-state">' . esc_html( 0 === $index ? __( 'You are here', 'cetech-woocommerce-delivery-engine' ) : __( 'Later', 'cetech-woocommerce-delivery-engine' ) ) . '</span></span></li>';
		}
		echo '</ol></nav>';
	}

	/**
	 * @param array{type: string, message: string}|null $receipt
	 */
	private function render_task( ShipmentWorkspaceDetail $detail, DeliveryJourney $journey, StaffReturn $back, ?array $receipt, string $came_from, bool $can_change ): void {
		$shipment = $detail->shipment;
		$rider    = $this->rider_name( $shipment );
		$next     = $this->next_order( $shipment, $journey, $back, $came_from );

		echo '<section class="cetech-de-task" aria-labelledby="' . esc_attr( self::TASK_ID ) . '">';

		if ( null !== $receipt ) {
			$good = 'error' !== $receipt['type'];
			echo '<p id="' . esc_attr( self::RECEIPT_ID ) . '" class="cetech-de-receipt cetech-de-receipt--' . ( $good ? 'good' : 'bad' ) . '" role="' . ( $good ? 'status' : 'alert' ) . '">' . esc_html( $receipt['message'] ) . '</p>';
		}

		if ( ! $journey->is_finished() ) {
			/* translators: 1: number of the step, 2: number of steps */
			echo '<p class="cetech-de-task-position">' . esc_html( sprintf( __( 'Step %1$d of %2$d', 'cetech-woocommerce-delivery-engine' ), $journey->number(), count( $journey->steps() ) ) ) . '</p>';
		}
		echo '<h2 id="' . esc_attr( self::TASK_ID ) . '" tabindex="-1"' . ( null === $receipt ? '' : ' data-cetech-de-focus aria-describedby="' . esc_attr( self::RECEIPT_ID ) . '"' ) . '>' . esc_html( DeliveryTaskText::title( $journey ) ) . '</h2>';
		echo '<p class="cetech-de-task-help">' . esc_html( DeliveryTaskText::instruction( $journey ) ) . '</p>';
		echo '<p class="cetech-de-task-holder"><strong>' . esc_html__( 'Who has it now', 'cetech-woocommerce-delivery-engine' ) . ':</strong> ' . esc_html( DeliveryTaskText::holder( $journey, $rider, $can_change ) ) . '</p>';

		$this->render_reason( $detail );
		$this->render_warnings( $detail, $journey );
		$this->render_facts( $detail, $journey );

		do_action( self::TASK_TOOLS_ACTION, $shipment, $journey );

		if ( ! $journey->is_finished() ) {
			$can_change
				? $this->render_actions( $detail, $journey, $back, null !== $next && $journey->is_waiting() )
				: AdminPageLayout::render_info_notice( __( 'You can look at this order. Somebody with the right "Update shipment status" has to record the next step.', 'cetech-woocommerce-delivery-engine' ), 'warning' );
		} elseif ( $journey->is_cancelled() && $can_change ) {
			$this->render_return_form( $shipment, $journey, $back, DeliveryJourney::CHECK, __( 'Open it again', 'cetech-woocommerce-delivery-engine' ) );
		}

		$this->render_onward( $journey, $back, $shipment, $came_from, $next );
		echo '</section>';
	}

	/** Why it is in trouble, in the words of whoever recorded it. */
	private function render_reason( ShipmentWorkspaceDetail $detail ): void {
		if ( ! in_array( $detail->shipment->status, [ ...ShipmentStatusTransitionPolicy::attention_statuses(), ShipmentStatus::Cancelled ], true ) ) {
			return;
		}

		foreach ( array_reverse( $detail->events ) as $event ) {
			if ( $event->event_type->is( ShipmentEventType::StatusChanged ) && $event->to_status === $detail->shipment->status ) {
				$note = trim( (string) $event->internal_note );

				if ( '' !== $note ) {
					echo '<blockquote class="cetech-de-task-reason"><p>' . esc_html( ShipmentPresentation::operational_reason_label( $note ) ) . '</p><footer>' . esc_html( self::who_and_when( $event ) ) . '</footer></blockquote>';
				}

				return;
			}
		}
	}

	private function render_warnings( ShipmentWorkspaceDetail $detail, DeliveryJourney $journey ): void {
		$order_url = (string) $detail->order_edit_url;
		$open      = __( 'Open the order', 'cetech-woocommerce-delivery-engine' );
		$pickup    = $detail->shipment->isPickup();

		if ( $journey->is_finished() ) {
			if ( ! $journey->is_cancelled() && null !== $detail->unpaid_amount ) {
				AdminPageLayout::render_warning(
					/* translators: %s: amount of money */
					sprintf( __( 'Not recorded as paid: %s', 'cetech-woocommerce-delivery-engine' ), ShipmentPresentation::amount( $detail->unpaid_amount, $detail->shipment->currency_code ) ),
					__( 'When you have the money, record it on the order: set the order to Completed or Processing there.', 'cetech-woocommerce-delivery-engine' ),
					$open,
					$order_url
				);
			}

			return;
		}

		if ( '' === $detail->order_status || in_array( $detail->order_status, self::STOPPED_ORDERS, true ) ) {
			AdminPageLayout::render_warning(
				'' === $detail->order_status ? __( 'The order is gone', 'cetech-woocommerce-delivery-engine' ) : __( 'The order was cancelled or refunded', 'cetech-woocommerce-delivery-engine' ),
				__( 'Do not hand over the goods before you have checked this. If nothing goes out, cancel it below under "Something else happened".', 'cetech-woocommerce-delivery-engine' ),
				$open,
				$order_url
			);
		} elseif ( null !== $detail->unpaid_amount && ! $detail->cash_on_delivery ) {
			AdminPageLayout::render_warning(
				/* translators: %s: amount of money */
				sprintf( __( 'Not paid yet: %s', 'cetech-woocommerce-delivery-engine' ), ShipmentPresentation::amount( $detail->unpaid_amount, $detail->shipment->currency_code ) ),
				__( 'Do not hand over the goods before the payment is confirmed on the order.', 'cetech-woocommerce-delivery-engine' ),
				$open,
				$order_url
			);
		}

		$this->render_changed_goods( $detail, $open, $order_url );

		if ( null !== $detail->contact ) {
			$missing = [];

			if ( ! $pickup && [] === $detail->contact->address_lines ) {
				$missing[] = __( 'There is no address on the order.', 'cetech-woocommerce-delivery-engine' );
			}

			if ( $journey->station && ShipmentStatus::InTransit !== $detail->shipment->status && '' === $detail->contact->customer_note ) {
				$missing[] = __( 'The customer did not write which station.', 'cetech-woocommerce-delivery-engine' );
			}

			if ( '' === $detail->contact->phone ) {
				$missing[] = __( 'There is no phone number on the order.', 'cetech-woocommerce-delivery-engine' );
			}

			if ( [] !== $missing ) {
				AdminPageLayout::render_warning( implode( ' ', $missing ), __( 'Ask the customer and write it on the order. This page then shows it.', 'cetech-woocommerce-delivery-engine' ), $open, $order_url );
			}
		}

		$last = ShipmentStatus::ReadyForCollection === $detail->shipment->status ? CollectionHold::last_date( $detail->events ) : null;

		if ( null !== $last && $last < ( new \DateTimeImmutable( 'now', ShipmentDispatchDate::site_timezone() ) )->format( 'Y-m-d' ) ) {
			AdminPageLayout::render_warning(
				/* translators: %s: date */
				sprintf( __( 'The customer should have come by %s', 'cetech-woocommerce-delivery-engine' ), CollectionHold::last_day( $detail->events ) ),
				__( 'Call them. Then keep the goods longer, or cancel the pickup, both below.', 'cetech-woocommerce-delivery-engine' )
			);
		}
	}

	/** The order was refunded in part, or edited, after this shipment was made. */
	private function render_changed_goods( ShipmentWorkspaceDetail $detail, string $open, string $order_url ): void {
		// A stopped order has its own warning, and nothing should go out at all.
		if ( '' === $detail->order_status || in_array( $detail->order_status, self::STOPPED_ORDERS, true ) ) {
			return;
		}

		if ( [] !== $detail->quantities_now ) {
			AdminPageLayout::render_warning(
				__( 'The order has changed: part of it was refunded or edited', 'cetech-woocommerce-delivery-engine' ),
				__( 'Under "Goods" you see what the order has now. Pack that, not the earlier number.', 'cetech-woocommerce-delivery-engine' ),
				$open,
				$order_url
			);
		}

		if ( [] !== $detail->not_on_a_shipment ) {
			AdminPageLayout::render_warning(
				/* translators: %s: goods, such as "1 × Tape, 2 × Drill" */
				sprintf( __( 'On the order, but on none of its shipments: %s', 'cetech-woocommerce-delivery-engine' ), implode( ', ', $detail->not_on_a_shipment ) ),
				__( 'Nobody is asked to send this. Ask whoever changed the order whether it goes with this delivery.', 'cetech-woocommerce-delivery-engine' ),
				$open,
				$order_url
			);
		}
	}

	private function render_facts( ShipmentWorkspaceDetail $detail, DeliveryJourney $journey ): void {
		$shipment = $detail->shipment;

		echo '<div class="cetech-de-task-facts"><div><h3>' . esc_html__( 'Goods', 'cetech-woocommerce-delivery-engine' ) . '</h3>';

		if ( [] === $detail->items ) {
			echo '<p>' . esc_html__( 'No items were recorded on this shipment.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		} else {
			echo '<ul class="cetech-de-task-goods">';
			foreach ( $detail->items as $item ) {
				$facts = $detail->order_item_facts[ $item->order_item_id ] ?? [ 'name' => '', 'sku' => '', 'variation_id' => null ];
				$now   = $detail->quantities_now[ $item->order_item_id ] ?? null;
				echo '<li><strong>' . esc_html( ( $now ?? $item->quantity ) . ' ×' ) . '</strong> ' . esc_html( self::item_name( $item, $facts['name'] ) );
				if ( null !== $now ) {
					/* translators: %d: number of pieces */
					echo ' <em>' . esc_html( sprintf( __( '(was %d)', 'cetech-woocommerce-delivery-engine' ), $item->quantity ) ) . '</em>';
				}
				if ( '' !== $facts['sku'] ) {
					/* translators: %s: product code */
					echo ' <span class="description">' . esc_html( sprintf( __( 'SKU %s', 'cetech-woocommerce-delivery-engine' ), $facts['sku'] ) ) . '</span>';
				}
				echo '</li>';
			}
			echo '</ul>';
		}

		echo '</div><div><h3>' . esc_html__( 'Customer', 'cetech-woocommerce-delivery-engine' ) . '</h3><dl>';
		self::fact( __( 'Name', 'cetech-woocommerce-delivery-engine' ), esc_html( $detail->customer_label ) );

		if ( ! $shipment->isPickup() ) {
			self::fact( __( 'Delivery address', 'cetech-woocommerce-delivery-engine' ), ShipmentPresentation::address_html( $detail->contact ) );
		}

		self::fact( __( 'Phone', 'cetech-woocommerce-delivery-engine' ), ShipmentPresentation::phone_html( $detail->contact, $detail->order_number ) );

		[ $note_label, $note_html ] = ShipmentPresentation::customer_note( $detail->contact, $journey->station );

		if ( '' !== $note_html ) {
			self::fact( $note_label, $note_html );
		}

		echo '</dl></div><div><h3>' . esc_html( $shipment->isPickup() ? __( 'Pickup', 'cetech-woocommerce-delivery-engine' ) : __( 'Delivery', 'cetech-woocommerce-delivery-engine' ) ) . '</h3><dl>';
		self::fact( __( 'Delivery Option', 'cetech-woocommerce-delivery-engine' ), esc_html( ShipmentPresentation::delivery_option_label( $shipment ) ) );

		if ( ShipmentPresentation::eta_original_and_current_differ( $shipment ) ) {
			self::fact( __( 'Original estimate', 'cetech-woocommerce-delivery-engine' ), esc_html( (string) $shipment->eta_original ) );
			self::fact( __( 'Current estimate', 'cetech-woocommerce-delivery-engine' ), esc_html( (string) $shipment->eta_current ) );
		} else {
			self::fact( $shipment->isPickup() ? __( 'Estimated time to prepare', 'cetech-woocommerce-delivery-engine' ) : ( $journey->station ? __( 'Estimated arrival at the station', 'cetech-woocommerce-delivery-engine' ) : __( 'Estimated delivery', 'cetech-woocommerce-delivery-engine' ) ), esc_html( ShipmentPresentation::list_eta_label( $shipment ) ) );
		}

		$last_day = ShipmentStatus::ReadyForCollection === $shipment->status ? CollectionHold::last_day( $detail->events ) : '';

		if ( '' !== $last_day ) {
			self::fact( __( 'Keep for the customer until', 'cetech-woocommerce-delivery-engine' ), esc_html( $last_day ) );
		}

		if ( ShipmentPresentation::has_tracking( $shipment ) ) {
			self::fact( __( 'Tracking number', 'cetech-woocommerce-delivery-engine' ), esc_html( trim( (string) $shipment->tracking_carrier_display . ' ' . (string) $shipment->tracking_number ) ) );
		}

		if ( '' !== $detail->order_status && ! $journey->is_cancelled() ) {
			self::fact( __( 'Payment', 'cetech-woocommerce-delivery-engine' ), $this->payment_html( $detail, $journey ) );
		}

		echo '</dl></div></div>';
	}

	private function payment_html( ShipmentWorkspaceDetail $detail, DeliveryJourney $journey ): string {
		if ( null === $detail->unpaid_amount ) {
			return esc_html__( 'Nothing to collect', 'cetech-woocommerce-delivery-engine' );
		}

		$amount = ShipmentPresentation::amount( $detail->unpaid_amount, $detail->shipment->currency_code );

		return '<strong>' . esc_html(
			$detail->cash_on_delivery && ! $journey->is_finished()
				/* translators: %s: amount of money */
				? sprintf( __( 'Collect %s from the customer, for the whole order', 'cetech-woocommerce-delivery-engine' ), $amount )
				/* translators: %s: amount of money */
				: sprintf( __( 'Not paid yet: %s for the whole order', 'cetech-woocommerce-delivery-engine' ), $amount )
		) . '</strong>';
	}

	/**
	 * One main button, then the other things that really happen at this step, then the exceptions.
	 */
	private function render_actions( ShipmentWorkspaceDetail $detail, DeliveryJourney $journey, StaffReturn $back, bool $quiet ): void {
		$shipment = $detail->shipment;
		$from     = $shipment->status;
		$next     = $journey->next_status( DeliveryJourney::before_delay( $shipment, $detail->events ) );
		$others   = array_filter( ShipmentStatusTransitionPolicy::normal_targets( $from, $shipment->fulfilment_choice ), static fn ( ShipmentStatus $target ): bool => $target !== $next && $journey->offers( $target ) );
		$rare     = array_filter( $others, static fn ( ShipmentStatus $target ): bool => ShipmentStatus::Delayed === $from || in_array( $target, [ ShipmentStatus::Delayed, ShipmentStatus::Cancelled ], true ) );
		$common   = array_diff_key( $others, $rare );

		// Goods that came back are often not wanted any more, so cancelling is an ordinary answer there.
		if ( ShipmentStatus::ReturnedToStore === $from ) {
			$common = $rare;
			$rare   = [];
		}

		echo '<div class="cetech-de-task-actions">';

		if ( null === $next && DeliveryJourney::PACK !== $journey->step ) {
			AdminPageLayout::render_info_notice( __( 'This status does not fit a pickup. Choose the right one under "Correct status" below.', 'cetech-woocommerce-delivery-engine' ), 'warning' );
		} elseif ( null === $next ) {
			// Packing is recorded before anything can leave the shop.
			$common = [];
			$this->open_form( ShipmentsPage::ACTION_PACKED, $shipment, $journey, $back );
			$this->button( DeliveryTaskText::packed_button(), true );
			echo '</form>';
		} else {
			$this->render_status_form( $detail, $journey, $back, $next, ! $quiet );
		}

		foreach ( $common as $target ) {
			$this->render_status_form( $detail, $journey, $back, $target, false );
		}

		echo '</div>';

		if ( [] === $rare && ShipmentStatus::ReadyForCollection !== $from ) {
			return;
		}

		echo '<details class="cetech-de-task-else"><summary>' . esc_html__( 'Something else happened', 'cetech-woocommerce-delivery-engine' ) . '</summary>';

		if ( ShipmentStatus::ReadyForCollection === $from ) {
			$this->render_keep_longer( $shipment, $journey, $back );
		}

		foreach ( $rare as $target ) {
			$this->render_status_form( $detail, $journey, $back, $target, false );
		}

		echo '</details>';
	}

	private function render_status_form( ShipmentWorkspaceDetail $detail, DeliveryJourney $journey, StaffReturn $back, ShipmentStatus $target, bool $primary ): void {
		$shipment = $detail->shipment;
		$label    = DeliveryTaskText::button( $shipment->status, $target, $shipment->isPickup(), $journey->station );
		$reason   = ShipmentStatusTransitionPolicy::requires_reason( $shipment->status, $target, false );
		$folded   = $reason && ! $primary;

		if ( $folded ) {
			echo '<details class="cetech-de-task-choice"><summary class="button">' . esc_html( $label ) . '</summary>';
		}

		$this->open_form( ShipmentsPage::ACTION_CHANGE_STATUS, $shipment, $journey, $back );
		echo '<input type="hidden" name="target_status" value="' . esc_attr( $target->value ) . '" />';

		if ( $reason ) {
			$id = 'status_reason_' . $target->value;
			echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( ShipmentStatus::Delayed === $shipment->status && ! in_array( $target, [ ShipmentStatus::Cancelled, ShipmentStatus::ReturnedToStore ], true ) ? __( 'How it was solved', 'cetech-woocommerce-delivery-engine' ) : DeliveryTaskText::reason_label( $target ) ) . ' <span class="description">' . esc_html__( '(required, for staff only)', 'cetech-woocommerce-delivery-engine' ) . '</span></label><br />';
			echo '<textarea class="large-text" id="' . esc_attr( $id ) . '" name="status_reason" rows="2" required></textarea></p>';
		}

		$this->button( $folded ? __( 'Save', 'cetech-woocommerce-delivery-engine' ) . ': ' . $label : $label, $primary, ShipmentStatus::Cancelled === $target );

		if ( $detail->has_email && $this->sends_email( $target ) ) {
			echo '<p class="description">' . esc_html__( 'The customer gets an email about this straight away.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}

		echo '</form>';

		if ( $folded ) {
			echo '</details>';
		}
	}

	private function render_keep_longer( Shipment $shipment, DeliveryJourney $journey, StaffReturn $back ): void {
		/* translators: %d: number of days */
		$label = sprintf( __( 'Keep for %d days from today', 'cetech-woocommerce-delivery-engine' ), CollectionHold::DAYS );

		echo '<details class="cetech-de-task-choice"><summary class="button">' . esc_html__( 'Keep longer', 'cetech-woocommerce-delivery-engine' ) . '</summary>';
		$this->open_form( ShipmentsPage::ACTION_KEEP_LONGER, $shipment, $journey, $back );
		echo '<p class="description">' . esc_html__( 'Use this when the customer asks for more time. The customer gets no email about it.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<p><label for="cetech-de-keep-note">' . esc_html__( 'Internal note (optional)', 'cetech-woocommerce-delivery-engine' ) . '</label><br /><input type="text" class="regular-text" id="cetech-de-keep-note" name="keep_note" /></p>';
		$this->button( $label, false );
		echo '</form></details>';
	}

	/**
	 * A finished step, to look at. Going back is a button with a reason, never a side effect of looking.
	 */
	private function render_done_step( ShipmentWorkspaceDetail $detail, DeliveryJourney $journey, StaffReturn $back, string $step, bool $can_change ): void {
		$event = self::finishing_event( $detail->events, $step );
		$here  = $journey->is_finished()
			? __( 'Return to the result', 'cetech-woocommerce-delivery-engine' )
			/* translators: %s: name of the step */
			: sprintf( __( 'Continue: %s', 'cetech-woocommerce-delivery-engine' ), DeliveryTaskText::step( $journey->step, $journey->station ) );

		echo '<section class="cetech-de-task" aria-labelledby="' . esc_attr( self::TASK_ID ) . '">';
		/* translators: 1: number of the step, 2: number of steps */
		echo '<p class="cetech-de-task-position">' . esc_html( sprintf( __( 'Step %1$d of %2$d, done', 'cetech-woocommerce-delivery-engine' ), $journey->number( $step ), count( $journey->steps() ) ) ) . '</p>';
		echo '<h2 id="' . esc_attr( self::TASK_ID ) . '" tabindex="-1" data-cetech-de-focus>' . esc_html( DeliveryTaskText::step( $step, $journey->station ) ) . '</h2>';
		echo '<p class="cetech-de-task-help">' . esc_html( null === $event ? __( 'This step is done.', 'cetech-woocommerce-delivery-engine' ) : self::who_and_when( $event ) ) . ' ' . esc_html__( 'You are only looking. Nothing changes.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		$this->render_facts( $detail, $journey );
		echo '<p><a class="button button-primary button-hero" href="' . esc_url( $back->shipment_url( $detail->shipment->id ) ) . '">' . esc_html( $here ) . '</a></p>';

		if ( $can_change ) {
			$this->render_return_form( $detail->shipment, $journey, $back, $step, __( 'This was a mistake: do this step again', 'cetech-woocommerce-delivery-engine' ) );
		}

		echo '</section>';
	}

	private function render_return_form( Shipment $shipment, DeliveryJourney $journey, StaffReturn $back, string $step, string $title ): void {
		/* translators: %s: name of the step */
		$label = sprintf( __( 'Go back to: %s', 'cetech-woocommerce-delivery-engine' ), DeliveryTaskText::step( $step, $journey->station ) );

		echo '<details class="cetech-de-task-choice"><summary class="button">' . esc_html( $title ) . '</summary>';
		$this->open_form( ShipmentsPage::ACTION_RETURN_TO_STEP, $shipment, $journey, $back );
		echo '<input type="hidden" name="step" value="' . esc_attr( $step ) . '" />';
		echo '<p class="description">' . esc_html__( 'The customer gets no email about this. An email that was already sent stays sent, and the WooCommerce order itself is not changed.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		// Taking back "packed" is a note of its own and needs no explanation.
		if ( DeliveryJourney::status_at( $step, $journey->station ) !== $shipment->status ) {
			echo '<p><label for="cetech-de-return-reason">' . esc_html__( 'What was wrong', 'cetech-woocommerce-delivery-engine' ) . ' <span class="description">' . esc_html__( '(required, for staff only)', 'cetech-woocommerce-delivery-engine' ) . '</span></label><br /><textarea class="large-text" id="cetech-de-return-reason" name="status_reason" rows="2" required></textarea></p>';
		}
		$this->button( $label, false );
		echo '</form></details>';
	}

	/**
	 * Where to go when this order needs nothing more now.
	 *
	 * @param DeliveryWorkRow|null $next
	 */
	private function render_onward( DeliveryJourney $journey, StaffReturn $back, Shipment $shipment, string $came_from, ?DeliveryWorkRow $next ): void {
		$rest = $journey->is_waiting() || $journey->is_finished();

		if ( null !== $next ) {
			echo '<div class="cetech-de-task-next"><p>' . esc_html(
				$rest
					? __( 'You are done with this order for now. The next one is waiting:', 'cetech-woocommerce-delivery-engine' )
					/* translators: %s: name of a list, such as To pack */
					: sprintf( __( 'Or first do the next one under "%s":', 'cetech-woocommerce-delivery-engine' ), DeliveryTaskText::stage( $came_from ) )
			) . '</p>';
			echo '<p><a class="button' . ( $rest ? ' button-primary button-hero' : '' ) . '" href="' . esc_url( $back->shipment_url( $next->shipment->id ) ) . '">' . esc_html( DeliveryTaskText::open_button( $next->journey ) . ': ' . ShipmentPresentation::staff_reference( $next->shipment ) . ', ' . $next->customer_label ) . '</a></p></div>';
			return;
		}

		if ( $journey->is_finished() || ( $rest && '' !== $came_from ) ) {
			echo '<p class="cetech-de-task-next"><a class="button' . ( $journey->is_finished() ? ' button-primary' : '' ) . '" href="' . esc_url( $back->url( $shipment->id ) ) . '">' . esc_html( $back->label() ) . '</a></p>';
		}
	}

	/** Only after this order left its list, so a person working through a list keeps going without going back. */
	private function next_order( Shipment $shipment, DeliveryJourney $journey, StaffReturn $back, string $came_from ): ?DeliveryWorkRow {
		if ( null === $this->work || StaffReturn::WORK !== $back->place || $came_from === $journey->stage || ! in_array( $came_from, DeliveryJourney::OPEN_STAGES, true ) ) {
			return null;
		}

		$next = $this->work->next( [ $came_from ], $shipment->id );

		// Its list is empty now, so go on with whatever else waits for the shop.
		return null === $next && ( $journey->is_waiting() || $journey->is_finished() ) ? $this->work->next( DeliveryJourney::SHOP_STAGES, $shipment->id ) : $next;
	}

	private function render_other_parts( Shipment $shipment, StaffReturn $back ): void {
		$others = $this->workspace->siblings( $shipment );

		if ( [] === $others ) {
			return;
		}

		$journeys = $this->work?->journeys( $others ) ?? [];

		echo '<section class="cetech-de-guide-parts"><h2>' . esc_html__( 'This order has more parts', 'cetech-woocommerce-delivery-engine' ) . '</h2><ul>';
		foreach ( $others as $other ) {
			$journey = $journeys[ $other->id ] ?? DeliveryJourney::of( $other );
			echo '<li><a href="' . esc_url( $back->shipment_url( $other->id ) ) . '">' . esc_html( ( $other->isPickup() ? __( 'Pickup', 'cetech-woocommerce-delivery-engine' ) : __( 'Delivery', 'cetech-woocommerce-delivery-engine' ) ) . ' ' . ShipmentPresentation::staff_reference( $other ) ) . '</a> ' . esc_html( DeliveryTaskText::position( $journey ) ) . '</li>';
		}
		echo '</ul></section>';
	}

	private function open_form( string $action, Shipment $shipment, DeliveryJourney $journey, StaffReturn $back ): void {
		echo '<form method="post" class="cetech-de-task-form" data-cetech-de-once action="' . esc_url( add_query_arg( 'page', ShipmentsPage::SLUG, admin_url( 'admin.php' ) ) ) . '">';
		AdminFormHelper::nonce_field( $action );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( $action ) . '" />';
		echo '<input type="hidden" name="shipment_id" value="' . esc_attr( (string) $shipment->id ) . '" />';
		echo '<input type="hidden" name="expected_status" value="' . esc_attr( $shipment->status->value ) . '" />';
		echo '<input type="hidden" name="from_stage" value="' . esc_attr( $journey->stage ) . '" />';
		echo $back->field_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped there.
	}

	private function button( string $label, bool $primary, bool $destructive = false ): void {
		echo '<p class="cetech-de-task-submit"><button type="submit" class="button' . ( $primary ? ' button-primary button-hero' : '' ) . ( $destructive ? ' cetech-de-delete-link' : '' ) . '">' . esc_html( $label ) . '</button></p>';
	}

	private function rider_name( Shipment $shipment ): string {
		$names = apply_filters( DeliveryWorkPage::RIDERS_FILTER, [], [ $shipment->id ] );

		return is_array( $names ) ? (string) ( $names[ $shipment->id ] ?? '' ) : '';
	}

	/** Whether WooCommerce sends the customer an email for this status in this shop. */
	private function sends_email( ShipmentStatus $status ): bool {
		if ( ! $this->flags->is_enabled( 'enable_shipment_status_emails' ) || ! in_array( $status, [ ShipmentStatus::Dispatched, ShipmentStatus::OutForDelivery, ShipmentStatus::Delivered, ShipmentStatus::FailedAttempt, ShipmentStatus::Delayed, ShipmentStatus::ReadyForCollection ], true ) ) {
			return false;
		}

		$settings = get_option( 'woocommerce_cetech_de_shipment_' . $status->value . '_settings', [] );

		return 'no' !== ( is_array( $settings ) ? ( $settings['enabled'] ?? 'yes' ) : 'yes' );
	}

	/**
	 * @param list<ShipmentEvent> $events Oldest first.
	 */
	private static function finishing_event( array $events, string $step ): ?ShipmentEvent {
		foreach ( array_reverse( $events ) as $event ) {
			$found = DeliveryJourney::PACK === $step
				? DeliveryJourney::is_packing_note( $event ) && DeliveryJourney::NOTE_PACKED === $event->internal_note
				: $event->event_type->is( ShipmentEventType::StatusChanged ) && in_array(
					$event->to_status,
					match ( $step ) {
						DeliveryJourney::CHECK   => [ ShipmentStatus::Processing ],
						DeliveryJourney::PREPARE => [ ShipmentStatus::ReadyForCollection ],
						DeliveryJourney::SEND    => [ ShipmentStatus::Dispatched ],
						DeliveryJourney::COLLECT => [ ShipmentStatus::Collected ],
						default                  => [ ShipmentStatus::Delivered ],
					},
					true
				);

			if ( $found ) {
				return $event;
			}
		}

		return null;
	}

	private static function who_and_when( ShipmentEvent $event ): string {
		/* translators: 1: member of staff, 2: date and time */
		return sprintf( __( 'Recorded by %1$s on %2$s.', 'cetech-woocommerce-delivery-engine' ), ShipmentPresentation::actor_name( $event ), ShipmentDispatchDate::to_display_with_time( $event->event_at ) );
	}

	private static function item_name( ShipmentItem $item, string $order_name ): string {
		foreach ( [ $item->product_name_snapshot, $order_name ] as $name ) {
			if ( '' !== trim( $name ) ) {
				return $name;
			}
		}

		return __( 'Item unavailable', 'cetech-woocommerce-delivery-engine' );
	}

	private static function fact( string $label, string $html ): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every caller escapes the value.
		echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . $html . '</dd></div>';
	}
}
