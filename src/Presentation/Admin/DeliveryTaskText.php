<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Shipment\DeliveryJourney;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;

/**
 * What staff read about a shipment's step: its name, the task, the button and who has the goods.
 *
 * One place for the words, so a list, the shipment and the order never name the same step differently.
 */
final class DeliveryTaskText {

	public static function step( string $step, bool $station = false ): string {
		return match ( $step ) {
			DeliveryJourney::CHECK   => __( 'Check the order', 'cetech-woocommerce-delivery-engine' ),
			DeliveryJourney::PACK    => __( 'Pack the goods', 'cetech-woocommerce-delivery-engine' ),
			DeliveryJourney::SEND    => __( 'Send it out', 'cetech-woocommerce-delivery-engine' ),
			DeliveryJourney::PREPARE => __( 'Set the goods aside', 'cetech-woocommerce-delivery-engine' ),
			DeliveryJourney::COLLECT => __( 'Hand over to the customer', 'cetech-woocommerce-delivery-engine' ),
			default                  => $station ? __( 'Deliver through the station', 'cetech-woocommerce-delivery-engine' ) : __( 'Deliver to the customer', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	public static function stage( string $stage ): string {
		return match ( $stage ) {
			DeliveryJourney::STAGE_NEW     => __( 'New', 'cetech-woocommerce-delivery-engine' ),
			DeliveryJourney::STAGE_PACK    => __( 'To pack', 'cetech-woocommerce-delivery-engine' ),
			DeliveryJourney::STAGE_SEND    => __( 'To send out', 'cetech-woocommerce-delivery-engine' ),
			DeliveryJourney::STAGE_ROAD    => __( 'On the way', 'cetech-woocommerce-delivery-engine' ),
			DeliveryJourney::STAGE_COLLECT => __( 'Waiting to be collected', 'cetech-woocommerce-delivery-engine' ),
			DeliveryJourney::STAGE_PROBLEM => __( 'Problem', 'cetech-woocommerce-delivery-engine' ),
			default                        => __( 'Finished', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	/** The heading of the task that is open now. */
	public static function title( DeliveryJourney $journey ): string {
		return match ( $journey->station ? $journey->status : null ) {
			ShipmentStatus::Dispatched     => __( 'Record when the station has the parcel', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::InTransit      => __( 'Wait until the customer has the goods', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::OutForDelivery => __( 'Wait until the customer has the goods', 'cetech-woocommerce-delivery-engine' ),
			default                        => self::ordinary_title( $journey ),
		};
	}

	private static function ordinary_title( DeliveryJourney $journey ): string {
		return match ( $journey->status ) {
			ShipmentStatus::Dispatched      => __( 'Say who is bringing it to the customer', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::InTransit       => __( 'Wait for the courier or station', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::OutForDelivery  => __( 'Wait for the rider, then record what happened', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::FailedAttempt   => __( 'Call the customer and agree what happens next', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::ReturnedToStore => __( 'Decide what happens to the goods', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Delayed         => __( 'Solve the problem, then continue', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Delivered       => __( 'Finished: the customer has the goods', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Collected       => __( 'Finished: the customer collected the goods', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Cancelled       => __( 'Cancelled: nothing more to do', 'cetech-woocommerce-delivery-engine' ),
			default                         => self::step( $journey->step, $journey->station ),
		};
	}

	public static function instruction( DeliveryJourney $journey ): string {
		return match ( $journey->station ? $journey->status : null ) {
			ShipmentStatus::AwaitingFulfilment => __( 'Read the order below. Check that the goods are in the shop, that the phone number is right, and that you know which station the customer wants.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Dispatched         => __( 'The goods have left the shop for the station. Record it when the station has taken the parcel.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::InTransit          => __( 'The station has the parcel. Come back when you know that the customer has the goods. Call the customer if you are not sure.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::OutForDelivery     => __( 'The parcel is on the way to the station. Come back when you know that the customer has the goods. Call the customer if you are not sure.', 'cetech-woocommerce-delivery-engine' ),
			default                            => DeliveryJourney::SEND === $journey->step && $journey->station && ShipmentStatus::Processing === $journey->status
				? __( 'Take the parcel to the station, or give it to a rider who takes it there. Record it when the goods leave the shop.', 'cetech-woocommerce-delivery-engine' )
				: self::ordinary_instruction( $journey ),
		};
	}

	private static function ordinary_instruction( DeliveryJourney $journey ): string {
		return match ( $journey->status ) {
			ShipmentStatus::AwaitingFulfilment => $journey->pickup
				? __( 'Read the order below. Check that the goods are in the shop and that you can reach the customer.', 'cetech-woocommerce-delivery-engine' )
				: __( 'Read the order below. Check that the goods are in the shop, and that the address and phone number are good enough to deliver to.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Processing => match ( $journey->step ) {
				DeliveryJourney::PREPARE => __( 'Put the goods below together and keep them at the pickup place. Then tell the system they are ready.', 'cetech-woocommerce-delivery-engine' ),
				DeliveryJourney::SEND    => __( 'Give the parcel to a rider, a courier or the bus station. Record it when the goods leave the shop.', 'cetech-woocommerce-delivery-engine' ),
				default                  => __( 'Put the goods below in the parcel and count them. Close the parcel, then record that it is packed.', 'cetech-woocommerce-delivery-engine' ),
			},
			ShipmentStatus::Dispatched      => __( 'The goods have left the shop. Record whether a rider is going straight to the customer, or a courier or bus station has the parcel.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::InTransit       => __( 'A courier or bus station has the parcel. Come back when you know the customer has it, or when a rider takes it for the last part.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::OutForDelivery  => __( 'A rider is on the way to the customer. Come back when you know whether the customer has the goods.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::FailedAttempt   => __( 'The customer did not get the goods. Call them. Then send the goods again, or bring them back to the shop.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::ReturnedToStore => __( 'The goods are back in the shop. If the customer still wants them, pack them again. If not, cancel this delivery and settle the refund on the order.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::ReadyForCollection => __( 'The goods wait for the customer. Ask for the order number when they come, and hand over exactly the goods below.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Delayed         => __( 'Someone recorded a delay or problem. Read the reason below. When it is solved, continue where it stopped.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Delivered, ShipmentStatus::Collected => __( 'There is nothing left to do here.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Cancelled       => $journey->pickup
				? __( 'These goods will not be handed over.', 'cetech-woocommerce-delivery-engine' )
				: __( 'These goods will not be sent.', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	/** The button that records the packing, which is not a status. */
	public static function packed_button(): string {
		return __( 'The goods are packed', 'cetech-woocommerce-delivery-engine' );
	}

	/** A button that records a status, named after what is then true. */
	public static function button( ShipmentStatus $from, ShipmentStatus $to, bool $pickup, bool $station = false ): string {
		if ( $station && in_array( $to, [ ShipmentStatus::InTransit, ShipmentStatus::OutForDelivery ], true ) ) {
			$solved = ShipmentStatus::Delayed === $from;

			return ShipmentStatus::InTransit === $to
				? ( $solved ? __( 'Solved: the station has the parcel', 'cetech-woocommerce-delivery-engine' ) : __( 'The station has the parcel', 'cetech-woocommerce-delivery-engine' ) )
				: ( $solved ? __( 'Solved: it is on the way to the station', 'cetech-woocommerce-delivery-engine' ) : __( 'Try again: it is on the way to the station', 'cetech-woocommerce-delivery-engine' ) );
		}

		if ( ShipmentStatus::Delayed === $from && ShipmentStatus::Cancelled !== $to ) {
			return match ( $to ) {
				ShipmentStatus::Processing         => $pickup ? __( 'Solved: set the goods aside', 'cetech-woocommerce-delivery-engine' ) : __( 'Solved: go back to packing', 'cetech-woocommerce-delivery-engine' ),
				ShipmentStatus::Dispatched         => __( 'Solved: it has left the shop', 'cetech-woocommerce-delivery-engine' ),
				ShipmentStatus::InTransit          => __( 'Solved: it is with the courier or station', 'cetech-woocommerce-delivery-engine' ),
				ShipmentStatus::OutForDelivery     => __( 'Solved: the rider is on the way', 'cetech-woocommerce-delivery-engine' ),
				ShipmentStatus::ReadyForCollection => __( 'Solved: it is ready to collect', 'cetech-woocommerce-delivery-engine' ),
				ShipmentStatus::ReturnedToStore    => __( 'The goods are back in the shop', 'cetech-woocommerce-delivery-engine' ),
				default                            => __( 'The customer has the goods', 'cetech-woocommerce-delivery-engine' ),
			};
		}

		return match ( $to ) {
			ShipmentStatus::Processing => ShipmentStatus::ReturnedToStore === $from
				? __( 'Pack it again', 'cetech-woocommerce-delivery-engine' )
				: ( $pickup ? __( 'The order is right: set the goods aside', 'cetech-woocommerce-delivery-engine' ) : __( 'The order is right: start packing', 'cetech-woocommerce-delivery-engine' ) ),
			ShipmentStatus::Dispatched         => __( 'It has left the shop', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::InTransit          => __( 'It is with a courier or bus station', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::OutForDelivery     => ShipmentStatus::FailedAttempt === $from
				? __( 'Try again: the rider is on the way', 'cetech-woocommerce-delivery-engine' )
				: __( 'The rider is on the way to the customer', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Delivered          => __( 'The customer has the goods', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::FailedAttempt      => __( 'It could not be delivered', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::ReturnedToStore    => __( 'The goods are back in the shop', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::ReadyForCollection => __( 'The goods are ready to collect', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Collected          => __( 'The customer has collected the goods', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Delayed            => __( 'Record a delay or problem', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Cancelled          => $pickup ? __( 'Cancel this pickup', 'cetech-woocommerce-delivery-engine' ) : __( 'Cancel this delivery', 'cetech-woocommerce-delivery-engine' ),
			default                            => $to->label(),
		};
	}

	/** The receipt after a status was saved. */
	public static function recorded( ShipmentStatus $to, bool $pickup, bool $station = false ): string {
		return match ( $station ? $to : null ) {
			ShipmentStatus::InTransit      => __( 'Saved: the station has the parcel.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::OutForDelivery => __( 'Saved: it is on the way to the station.', 'cetech-woocommerce-delivery-engine' ),
			default                        => self::ordinary_recorded( $to, $pickup ),
		};
	}

	private static function ordinary_recorded( ShipmentStatus $to, bool $pickup ): string {
		return match ( $to ) {
			ShipmentStatus::Processing         => $pickup ? __( 'Saved: the order is checked. Set the goods aside now.', 'cetech-woocommerce-delivery-engine' ) : __( 'Saved: the order is checked. Pack the goods now.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Dispatched         => __( 'Saved: it has left the shop.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::InTransit          => __( 'Saved: a courier or bus station has it.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::OutForDelivery     => __( 'Saved: the rider is on the way to the customer.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Delivered          => __( 'Saved: the customer has the goods. This delivery is finished.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Collected          => __( 'Saved: the customer has collected the goods. This pickup is finished.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::FailedAttempt      => __( 'Saved: it could not be delivered.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::ReturnedToStore    => __( 'Saved: the goods are back in the shop.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::ReadyForCollection => __( 'Saved: the goods are ready to collect.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Delayed            => __( 'Saved: a delay or problem is recorded.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Cancelled          => $pickup ? __( 'Saved: this pickup is cancelled.', 'cetech-woocommerce-delivery-engine' ) : __( 'Saved: this delivery is cancelled.', 'cetech-woocommerce-delivery-engine' ),
			default                            => __( 'Saved.', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	/** Where the goods are and whose turn it is. Somebody who may only look is not told that it is their turn. */
	public static function holder( DeliveryJourney $journey, string $rider = '', bool $may_act = true ): string {
		$station = match ( $journey->station ? $journey->status : null ) {
			ShipmentStatus::Dispatched, ShipmentStatus::OutForDelivery => $may_act
				? __( 'The goods are on the way to the station. You record what happens next.', 'cetech-woocommerce-delivery-engine' )
				: __( 'The goods are on the way to the station.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::InTransit => $may_act
				? __( 'The station has the goods. You record the result.', 'cetech-woocommerce-delivery-engine' )
				: __( 'The station has the goods.', 'cetech-woocommerce-delivery-engine' ),
			default => null,
		};
		if ( null !== $station ) {
			return $station;
		}

		if ( ! $may_act ) {
			$looking = match ( $journey->status ) {
				ShipmentStatus::AwaitingFulfilment, ShipmentStatus::Processing, ShipmentStatus::ReturnedToStore => __( 'The shop has the goods.', 'cetech-woocommerce-delivery-engine' ),
				ShipmentStatus::Dispatched     => __( 'The goods have left the shop.', 'cetech-woocommerce-delivery-engine' ),
				ShipmentStatus::InTransit      => __( 'A courier or bus station has the goods.', 'cetech-woocommerce-delivery-engine' ),
				ShipmentStatus::OutForDelivery => '' === $rider
					? __( 'The rider has the goods.', 'cetech-woocommerce-delivery-engine' )
					/* translators: %s: rider's name */
					: sprintf( __( '%s has the goods.', 'cetech-woocommerce-delivery-engine' ), $rider ),
				ShipmentStatus::FailedAttempt  => __( 'The goods did not reach the customer.', 'cetech-woocommerce-delivery-engine' ),
				ShipmentStatus::Delayed        => __( 'Staff have to solve a problem first.', 'cetech-woocommerce-delivery-engine' ),
				default                        => null,
			};
			if ( null !== $looking ) {
				return $looking;
			}
		}

		$with_rider = '' === $rider
			? __( 'The rider has the goods. You record the result.', 'cetech-woocommerce-delivery-engine' )
			/* translators: %s: rider's name */
			: sprintf( __( '%s has the goods. The rider or you record the result.', 'cetech-woocommerce-delivery-engine' ), $rider );

		return match ( $journey->status ) {
			ShipmentStatus::AwaitingFulfilment, ShipmentStatus::Processing, ShipmentStatus::ReturnedToStore => __( 'The shop has the goods. It is your turn.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Dispatched         => __( 'The goods have left the shop. It is your turn to say with whom.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::InTransit          => __( 'A courier or bus station has the goods. You record the result.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::OutForDelivery     => $with_rider,
			ShipmentStatus::FailedAttempt      => __( 'The goods did not reach the customer. It is your turn.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::ReadyForCollection => __( 'The shop has the goods. The customer comes to collect them.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Delayed            => __( 'It is your turn: solve the problem first.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Delivered, ShipmentStatus::Collected => __( 'The customer has the goods.', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Cancelled          => __( 'Nobody has to do anything.', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	/** The button in a list that opens the task. */
	public static function open_button( DeliveryJourney $journey ): string {
		return match ( $journey->status ) {
			ShipmentStatus::Dispatched => $journey->station ? __( 'Record the station', 'cetech-woocommerce-delivery-engine' ) : __( 'Say who has it', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::InTransit, ShipmentStatus::OutForDelivery => __( 'Record the result', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::FailedAttempt, ShipmentStatus::ReturnedToStore, ShipmentStatus::Delayed => __( 'Solve the problem', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::ReadyForCollection => __( 'Hand over', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Delivered, ShipmentStatus::Collected, ShipmentStatus::Cancelled => __( 'Look at it', 'cetech-woocommerce-delivery-engine' ),
			default => self::step( $journey->step, $journey->station ),
		};
	}

	/** "Step 2 of 4: Pack the goods". */
	public static function position( DeliveryJourney $journey ): string {
		if ( $journey->is_finished() ) {
			return $journey->is_cancelled() ? __( 'Cancelled', 'cetech-woocommerce-delivery-engine' ) : __( 'Finished', 'cetech-woocommerce-delivery-engine' );
		}

		/* translators: 1: number of the step, 2: number of steps, 3: name of the step */
		return sprintf( __( 'Step %1$d of %2$d: %3$s', 'cetech-woocommerce-delivery-engine' ), $journey->number(), count( $journey->steps() ), self::step( $journey->step, $journey->station ) );
	}

	public static function reason_label( ShipmentStatus $target ): string {
		return match ( $target ) {
			ShipmentStatus::Delayed         => __( 'Reason for delay or issue', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::FailedAttempt   => __( 'What happened at the delivery attempt', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::ReturnedToStore => __( 'Why the goods came back', 'cetech-woocommerce-delivery-engine' ),
			ShipmentStatus::Cancelled       => __( 'Reason for cancelling this shipment', 'cetech-woocommerce-delivery-engine' ),
			default                         => __( 'Reason for this status change', 'cetech-woocommerce-delivery-engine' ),
		};
	}
}
