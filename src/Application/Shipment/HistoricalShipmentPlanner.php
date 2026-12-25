<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Application\Order\OrderDeliveryGroupSnapshot;
use CetechDeliveryEngine\Application\PromiseRules\FrozenShipmentEstimate;
use CetechDeliveryEngine\Application\Shipping\DeliveryGroupIdentity;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Domain\Enum\ShipmentCreationErrorCode;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeStatus;

/**
 * Builds shipment plans from historical order snapshots only.
 *
 * Never calls the current resolver, Rate Cards, product configuration, or grouping engine.
 */
final class HistoricalShipmentPlanner {

	private const SELECTED_OFFER_METHOD_ID = 'delivery_engine_selected_offer';

	/**
	 * @param FrozenShipmentEstimate|null $frozen The M3 promise frozen on the order at placement
	 *                                            (historical order data, not current configuration).
	 *                                            When a group froze a promise, it becomes the
	 *                                            shipment's original estimate; otherwise the M2
	 *                                            snapshot estimate text is kept.
	 */
	public function __construct( private readonly ?FrozenShipmentEstimate $frozen = null ) {}

	public function plan( HistoricalOrderShipmentContext $context ): ShipmentPlanResult {
		if ( $context->package_unreadable ) {
			return ShipmentPlanResult::failure( ShipmentCreationErrorCode::MalformedGroupSnapshot );
		}

		foreach ( $context->lines as $line ) {
			if ( $line->snapshot_unreadable ) {
				return ShipmentPlanResult::failure( ShipmentCreationErrorCode::MalformedGroupSnapshot );
			}
		}

		$groups = $this->delivery_groups( $context );

		if ( null === $groups ) {
			return ShipmentPlanResult::failure( ShipmentCreationErrorCode::MalformedGroupSnapshot );
		}

		$pickup_skipped = 0;
		$pickup_number  = 0;
		$plans          = [];
		$pickup_plans   = [];
		$waiting_for_fee = 0;
		$fee_counted     = false;

		foreach ( $groups as $group_id => $group ) {
			$fee_after_order = ! $group['is_pickup'] && $context->is_fee_after_order( $group_id );
			$fee_status      = $fee_after_order ? ( $context->fee?->status ?? FeeStatus::WaitingForOffer ) : null;
			$collected       = FeeStatus::Collecting === $fee_status;

			if ( null !== $fee_status && ! $collected && $fee_status->holds_delivery() ) {
				++$waiting_for_fee;
				continue;
			}

			if ( ( $collected || $group['is_pickup'] ) && ! $context->record_pickups ) {
				++$pickup_skipped;
				continue;
			}

			// Saved pickup groups carry no usable display order of their own, so they are counted here.
			if ( $group['is_pickup'] ) {
				$group['display_index'] = ++$pickup_number;
			}

			$plan = $this->plan_group( $context, $group_id, $group );

			if ( $plan instanceof ShipmentPlanResult ) {
				return $plan;
			}

			if ( $collected ) {
				$pickup_plans[] = $this->collected_instead( $context, $plan, ++$pickup_number );
				continue;
			}

			// One fee covers the whole order, so it counts once.
			if ( $fee_after_order && ! $fee_counted ) {
				$plan        = $plan->with( [ 'customer_paid_shipping_amount' => $this->normalize_amount( $context->fee?->amount ) ?? '0.0000' ] );
				$fee_counted = true;
			}

			if ( $group['is_pickup'] ) {
				$pickup_plans[] = $plan;
			} else {
				$plans[] = $plan;
			}
		}

		return ShipmentPlanResult::success( array_merge( $plans, $pickup_plans ), $pickup_skipped, $waiting_for_fee );
	}

	/** The customer collects the goods of this delivery, so the record is a pickup at the place they chose. */
	private function collected_instead( HistoricalOrderShipmentContext $context, ShipmentPlan $plan, int $number ): ShipmentPlan {
		$pickup = $context->fee?->pickup ?? [ 'id' => 0, 'name' => '', 'address' => '' ];
		$place  = implode( ', ', array_filter( [ trim( $pickup['name'] ), trim( $pickup['address'] ) ] ) );

		return $plan->with(
			[
				'delivery_group_id'             => DeliveryGroupIdentity::collected_instead( $plan->delivery_group_id, $plan->fulfilment_availability, $pickup['id'] ),
				'shipment_number'               => sprintf( '%s-P%d', '' !== $context->order_number ? $context->order_number : (string) $context->order_id, $number ),
				'fulfilment_choice'             => FulfilmentChoice::StorePickup->value,
				'delivery_offer_id'             => null,
				'delivery_offer_public_label'   => '' === $place ? null : mb_substr( $place, 0, 190 ),
				'customer_paid_shipping_amount' => '0.0000',
				'eta_original'                  => null,
			]
		);
	}

	/**
	 * @return array<string, array{group_id: string, is_pickup: bool, display_index: int, package_amount: ?string, fulfilment_choice: string}>|null
	 */
	private function delivery_groups( HistoricalOrderShipmentContext $context ): ?array {
		$groups = [];

		if ( null !== $context->package ) {
			foreach ( $context->package->groups as $group ) {
				if ( ! $group instanceof OrderDeliveryGroupSnapshot || '' === $group->group_id ) {
					return null;
				}

				$groups[ $group->group_id ] = [
					'group_id'           => $group->group_id,
					'is_pickup'          => $group->is_pickup || DeliveryGroupIdentity::is_pickup_group( $group->group_id ),
					'display_index'      => $group->display_index,
					'package_amount'     => $group->package_total_delivery_amount,
					'fulfilment_choice'  => $group->fulfilment_choice,
				];
			}
		}

		foreach ( $context->lines as $line ) {
			if ( ! $line->has_snapshot || null === $line->snapshot ) {
				continue;
			}

			$group_id = (string) ( $line->snapshot->delivery_group_id ?? '' );

			if ( '' === $group_id ) {
				return null;
			}

			if ( isset( $groups[ $group_id ] ) ) {
				continue;
			}

			$is_pickup = DeliveryGroupIdentity::is_pickup_group( $group_id )
				|| FulfilmentChoice::StorePickup->value === $line->snapshot->fulfilment_choice;

			$groups[ $group_id ] = [
				'group_id'          => $group_id,
				'is_pickup'         => $is_pickup,
				'display_index'     => $is_pickup ? 0 : count( $groups ) + 1,
				'package_amount'    => null,
				'fulfilment_choice' => $line->snapshot->fulfilment_choice,
			];
		}

		return $groups;
	}

	/**
	 * @param array{group_id: string, is_pickup: bool, display_index: int, package_amount: ?string, fulfilment_choice: string} $group
	 */
	private function plan_group(
		HistoricalOrderShipmentContext $context,
		string $group_id,
		array $group
	): ShipmentPlan|ShipmentPlanResult {
		$parsed = DeliveryGroupIdentity::parse( $group_id );

		if ( ! is_array( $parsed ) || $parsed['reselect'] ) {
			return ShipmentPlanResult::failure( ShipmentCreationErrorCode::MalformedGroupSnapshot );
		}

		$availability = $parsed['availability'];
		$choice       = $parsed['choice'];
		$offer_id     = DeliveryGroupIdentity::offerIdFromSegment( $parsed['offer_segment'] );
		$is_pickup    = $group['is_pickup'];

		if ( ( $is_pickup ? FulfilmentChoice::StorePickup : FulfilmentChoice::Delivery )->value !== $choice ) {
			return ShipmentPlanResult::failure( ShipmentCreationErrorCode::MalformedGroupSnapshot );
		}

		$items      = [];
		$label      = null;
		$eta        = null;
		$zone_id    = $context->package?->destination_zone_id;
		$currency   = $context->package?->currency_code ?? '';
		$rate_id    = null;
		$rate_code  = null;
		$rate_ids   = [];
		$rate_codes = [];
		$labels     = [];
		$etas       = [];

		foreach ( $context->lines as $line ) {
			if ( ! $line->has_snapshot || null === $line->snapshot ) {
				continue;
			}

			if ( (string) $line->snapshot->delivery_group_id !== $group_id ) {
				continue;
			}

			if ( $line->order_item_id <= 0 ) {
				return ShipmentPlanResult::failure( ShipmentCreationErrorCode::MissingOrderItem );
			}

			if ( $line->snapshot->fulfilment_availability !== $availability
				|| $line->snapshot->fulfilment_choice !== $choice
			) {
				return ShipmentPlanResult::failure( ShipmentCreationErrorCode::GroupItemMismatch );
			}

			if ( null !== $line->snapshot->delivery_offer_id && $line->snapshot->delivery_offer_id !== $offer_id ) {
				return ShipmentPlanResult::failure( ShipmentCreationErrorCode::GroupItemMismatch );
			}

			$snapshot = $line->snapshot;

			if ( '' === $currency ) {
				$currency = $snapshot->currency_code;
			} elseif ( $snapshot->currency_code !== $currency ) {
				return ShipmentPlanResult::failure( ShipmentCreationErrorCode::MalformedGroupSnapshot );
			}

			if ( null === $zone_id ) {
				$zone_id = $snapshot->destination_zone_id;
			}

			$public_label = $is_pickup ? $snapshot->pickup_location_label : $snapshot->delivery_offer_public_label;

			if ( null !== $public_label && '' !== $public_label ) {
				$labels[ $public_label ] = true;
			}

			if ( null !== $snapshot->estimate_text ) {
				$etas[ $snapshot->estimate_text ] = true;
			}

			if ( null !== $snapshot->rate_card_id ) {
				$rate_ids[ $snapshot->rate_card_id ] = true;
			}

			if ( null !== $snapshot->rate_card_code ) {
				$rate_codes[ $snapshot->rate_card_code ] = true;
			}

			$items[] = new ShipmentPlanItem(
				$line->order_item_id,
				$context->order_id,
				$snapshot->product_id > 0 ? $snapshot->product_id : null,
				$snapshot->variation_id,
				$snapshot->quantity,
				$line->product_name
			);
		}

		if ( [] === $items ) {
			return ShipmentPlanResult::failure( ShipmentCreationErrorCode::MissingOrderItem );
		}

		// A delivery group has one option and one estimate. Products collected together may differ,
		// and then the record states neither instead of picking one.
		if ( ! $is_pickup && ( count( $labels ) > 1 || count( $etas ) > 1 ) ) {
			return ShipmentPlanResult::failure( ShipmentCreationErrorCode::MalformedGroupSnapshot );
		}

		$label     = 1 === count( $labels ) ? (string) array_key_first( $labels ) : null;
		$eta       = 1 === count( $etas ) ? (string) array_key_first( $etas ) : null;
		if ( ! $is_pickup && null !== $this->frozen ) {
			$eta = $this->frozen->original_text( $context->order_id, $group_id, $eta );
		}
		$rate_id   = 1 === count( $rate_ids ) ? (int) array_key_first( $rate_ids ) : null;
		$rate_code = 1 === count( $rate_codes ) ? (string) array_key_first( $rate_codes ) : null;

		$amount = $this->resolve_paid_amount( $context, $group_id, $group['package_amount'] );

		if ( null === $amount && $is_pickup && null === $this->normalize_amount( $group['package_amount'] ) ) {
			$amount = '0.0000'; // No pickup charge was saved on the order.
		}

		if ( null === $amount ) {
			return ShipmentPlanResult::failure( ShipmentCreationErrorCode::ShippingAmountMismatch );
		}

		$display = max( 1, $group['display_index'] );
		$number  = sprintf( $is_pickup ? '%s-P%d' : '%s-D%d', $context->order_number !== '' ? $context->order_number : (string) $context->order_id, $display );

		return new ShipmentPlan(
			$context->order_id,
			$group_id,
			$number,
			$availability,
			$choice,
			$offer_id,
			$label,
			$zone_id,
			strtoupper( $currency ),
			$amount,
			$rate_id,
			$rate_code,
			$eta,
			$items
		);
	}

	private function resolve_paid_amount(
		HistoricalOrderShipmentContext $context,
		string $group_id,
		?string $package_amount
	): ?string {
		$shipping_amount = null;

		foreach ( $context->shipping_lines as $shipping ) {
			if ( $shipping->group_id !== $group_id ) {
				continue;
			}

			if ( '' !== $shipping->method_id && self::SELECTED_OFFER_METHOD_ID !== $shipping->method_id ) {
				continue;
			}

			$shipping_amount = $this->normalize_amount( $shipping->total );
			break;
		}

		$group_amount = $this->normalize_amount( $package_amount );

		if ( null !== $group_amount && null !== $shipping_amount ) {
			return $group_amount === $shipping_amount ? $group_amount : null;
		}

		if ( null !== $group_amount ) {
			return $group_amount;
		}

		return $shipping_amount;
	}

	private function normalize_amount( ?string $amount ): ?string {
		if ( null === $amount || '' === trim( $amount ) ) {
			return null;
		}

		if ( function_exists( 'wc_format_decimal' ) ) {
			$formatted = wc_format_decimal( $amount, 4 );

			return is_string( $formatted ) && '' !== $formatted ? $formatted : null;
		}

		if ( ! is_numeric( $amount ) ) {
			return null;
		}

		return number_format( (float) $amount, 4, '.', '' );
	}
}
